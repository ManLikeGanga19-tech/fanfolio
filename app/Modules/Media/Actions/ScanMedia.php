<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Media\Contracts\AbuseHashMatcher;
use App\Modules\Media\Contracts\ContentClassifier;
use App\Modules\Media\Contracts\Data\ClassifierVerdict;
use App\Modules\Media\Contracts\MalwareScanner;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaNeedsReview;
use App\Modules\Media\Events\MediaQuarantined;
use App\Modules\Media\Events\MediaScanned;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Storage\ObjectStorage;
use App\Modules\Media\Support\MediaProbe;
use App\Modules\Media\Support\PerceptualHash;
use App\Modules\Media\Support\ProbedMedia;
use App\Modules\Media\Support\ReviewPreviews;
use App\Modules\Media\Support\UnreadableMedia;
use Illuminate\Support\Facades\DB;

/**
 * Spec "Upload to publish" step 3, the safety scan (rule 5, SEC-09), on the media worker:
 *
 * 1. malware scan, before anything else reads the file;
 * 2. what the file really is (FFmpeg), which must match the kind its name claimed;
 * 3. SHA-256 and perceptual hashes, matched against known child-abuse hash lists: a match
 *    is quarantined, never processed, never shown to anyone (D-30 bans the uploader);
 * 4. the same file from another creator goes to review (D-28); from the same creator it is
 *    the file already in their library;
 * 5. the classifier: an apparent minor is quarantined, an unclear result goes to review.
 *
 * Only a file that passes every step moves on to processing. Runs once per upload; a
 * retry after a crash picks up where the claim left it.
 */
final readonly class ScanMedia
{
    /** Frames sampled from a video for perceptual hashes. */
    public const int FRAMES = 5;

    public function __construct(
        private ObjectStorage $storage,
        private MalwareScanner $malware,
        private AbuseHashMatcher $hashes,
        private ContentClassifier $classifier,
        private MediaProbe $probe,
        private AuditLog $audit,
        private ReviewPreviews $previews,
    ) {}

    public function handle(string $mediaId): void
    {
        $claimed = MediaAsset::query()
            ->whereKey($mediaId)
            ->whereIn('status', [MediaStatus::Uploaded, MediaStatus::Scanning])
            ->update(['status' => MediaStatus::Scanning, 'updated_at' => now()]);

        $asset = MediaAsset::query()->find($mediaId);

        if ($claimed === 0 || ! $asset instanceof MediaAsset) {
            return;
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'ff-scan-');

        try {
            $this->scan($asset, $path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function scan(MediaAsset $asset, string $path): void
    {
        $ingest = config()->string('fanfolio.media.storage.buckets.ingest');
        $this->storage->download($ingest, $asset->original_key, $path);
        $scan = [];

        // 1. Malware, before FFmpeg or anything else parses the file.
        $malware = $this->malware->scan($asset->original_key, $path);
        $scan['malware'] = $malware->clean ? 'clean' : 'infected';

        if (! $malware->clean) {
            $this->reject($asset, 'malware', $scan + ['signature' => $malware->signature]);

            return;
        }

        // 2. What the file really is.
        try {
            $probed = $this->probe->probe($path);
        } catch (UnreadableMedia) {
            $this->reject($asset, 'unreadable', $scan);

            return;
        }

        if ($probed->kind !== $asset->kind) {
            $this->reject($asset, 'type_mismatch', $scan + ['probed' => $probed->kind->value]);

            return;
        }

        // 3. Hashes, and the child-abuse hash lists.
        $sha256 = (string) hash_file('sha256', $path);
        $phashes = array_map(PerceptualHash::of(...), $this->probe->frames($path, $probed, self::FRAMES));

        foreach ($phashes === [] ? [''] : $phashes as $phash) {
            $match = $this->hashes->match($sha256, $phash);

            if ($match->matched) {
                $this->quarantine($asset, MediaQuarantined::HASH_MATCH, $scan + ['hash' => 'matched', 'list' => $match->list], $match->matchRef);

                return;
            }
        }

        $scan['hash'] = 'clear';
        $details = [
            'width' => $probed->width,
            'height' => $probed->height,
            'duration_s' => $probed->durationSeconds(),
        ];

        // 4. D-28: the same file already on FanFolio.
        $existing = MediaAsset::query()->where('sha256', $sha256)->whereKeyNot($asset->id)->first();

        if ($existing instanceof MediaAsset) {
            if ($existing->owner_id === $asset->owner_id) {
                $this->storage->delete($ingest, $asset->original_key);
                $this->finish($asset, MediaStatus::Removed, $details + ['failure' => 'duplicate', 'scan' => $scan + ['duplicate_of' => $existing->id]]);

                return;
            }

            $this->review($asset, MediaNeedsReview::DUPLICATE, $details + ['phash' => $phashes[0] ?? null, 'scan' => $scan + ['duplicate_of' => $existing->id]], $path, $probed);

            return;
        }

        $details += ['sha256' => $sha256, 'phash' => $phashes[0] ?? null];

        // 5. The classifier.
        $class = $this->classifier->classify($asset->original_key, $path);
        $scan['classifier'] = ['verdict' => $class->verdict->value, 'minor_bps' => $class->apparentMinorBps, 'nudity_bps' => $class->nudityBps];

        match ($class->verdict) {
            ClassifierVerdict::Block => $this->quarantine($asset, MediaQuarantined::APPARENT_MINOR, $scan, null, $details),
            ClassifierVerdict::Review => $this->review($asset, MediaNeedsReview::CLASSIFIER, $details + ['scan' => $scan], $path, $probed),
            ClassifierVerdict::Allow => $this->pass($asset, $details + ['scan' => $scan]),
        };
    }

    /** @param  array<string, mixed>  $attributes */
    private function pass(MediaAsset $asset, array $attributes): void
    {
        DB::transaction(function () use ($asset, $attributes): void {
            $this->finish($asset, MediaStatus::Processing, $attributes);
            MediaScanned::dispatch($asset->id, $asset->owner_id, $asset->kind->value, $asset->purpose->value);
        });
    }

    /**
     * A person must look: the stills they review from are made first (M4 PR 2c).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function review(MediaAsset $asset, string $reason, array $attributes, string $path, ProbedMedia $probed): void
    {
        $scan = is_array($attributes['scan'] ?? null) ? $attributes['scan'] : [];
        $attributes['scan'] = $scan + ['review_frames' => $this->previews->make($asset->id, $path, $probed)];

        DB::transaction(function () use ($asset, $reason, $attributes): void {
            $this->finish($asset, MediaStatus::Review, $attributes + ['failure' => $reason]);
            $this->audit->record('media.review', null, 'media_asset', $asset->id, ['owner' => $asset->owner_id, 'reason' => $reason]);
            MediaNeedsReview::dispatch($asset->id, $asset->owner_id, $reason);
        });
    }

    /**
     * Locked away: copied to the quarantine bucket, which no app role can read, and deleted
     * from ingest.
     *
     * @param  array<string, mixed>  $scan
     * @param  array<string, mixed>  $details
     */
    private function quarantine(MediaAsset $asset, string $reason, array $scan, ?string $matchRef, array $details = []): void
    {
        $this->storage->copy(
            config()->string('fanfolio.media.storage.buckets.ingest'), $asset->original_key,
            config()->string('fanfolio.media.storage.buckets.quarantine'), $asset->original_key,
        );
        $this->storage->delete(config()->string('fanfolio.media.storage.buckets.ingest'), $asset->original_key);

        DB::transaction(function () use ($asset, $reason, $scan, $matchRef, $details): void {
            $this->finish($asset, MediaStatus::Quarantined, $details + ['failure' => $reason, 'scan' => $scan]);
            $this->audit->record('media.quarantined', null, 'media_asset', $asset->id, ['owner' => $asset->owner_id, 'reason' => $reason, 'match_ref' => $matchRef]);
            MediaQuarantined::dispatch($asset->id, $asset->owner_id, $reason, $matchRef);
        });
    }

    /** @param  array<string, mixed>  $scan */
    private function reject(MediaAsset $asset, string $reason, array $scan): void
    {
        $this->storage->delete(config()->string('fanfolio.media.storage.buckets.ingest'), $asset->original_key);
        $this->finish($asset, MediaStatus::Rejected, ['failure' => $reason, 'scan' => $scan]);
        $this->audit->record('media.rejected', null, 'media_asset', $asset->id, ['owner' => $asset->owner_id, 'reason' => $reason]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function finish(MediaAsset $asset, MediaStatus $status, array $attributes): void
    {
        $asset->forceFill(['status' => $status, 'scanned_at' => now()] + $attributes)->save();
    }
}
