<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Media\Contracts\Data\MediaStill;
use App\Modules\Media\Contracts\Data\ReviewDetails;
use App\Modules\Media\Contracts\MediaReview;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaNeedsReview;
use App\Modules\Media\Events\MediaScanned;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Storage\ObjectStorage;
use App\Modules\Media\Support\ReviewPreviews;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * M4 PR 2c: the file side of a moderator's review. Approve sends it on to processing as if
 * the scan had passed it; Remove rejects it and deletes it. Either way the review stills
 * are deleted. Both are audited; Trust & Safety records the case decision.
 */
final readonly class ReviewMedia implements MediaReview
{
    public function __construct(
        private ObjectStorage $storage,
        private ReviewPreviews $previews,
        private AuditLog $audit,
    ) {}

    public function details(string $mediaId): ?ReviewDetails
    {
        $asset = $this->awaiting($mediaId);

        if (! $asset instanceof MediaAsset) {
            return null;
        }

        $scan = $asset->scan ?? [];
        $classifier = is_array($scan['classifier'] ?? null) ? $scan['classifier'] : [];

        return new ReviewDetails(
            $asset->id,
            $asset->kind->value,
            is_int($scan['review_frames'] ?? null) ? $scan['review_frames'] : 0,
            (string) $asset->failure,
            is_int($classifier['minor_bps'] ?? null) ? $classifier['minor_bps'] : null,
            is_int($classifier['nudity_bps'] ?? null) ? $classifier['nudity_bps'] : null,
            $asset->failure === MediaNeedsReview::DUPLICATE,
        );
    }

    public function still(string $mediaId, string $still): ?MediaStill
    {
        $details = $this->details($mediaId);

        if (! $details instanceof ReviewDetails || ! $this->isStill($still, $details->frames)) {
            return null;
        }

        $bytes = $this->storage->read(config()->string('fanfolio.media.storage.buckets.media'), ReviewPreviews::key($mediaId, $still));

        return $bytes === null ? null : new MediaStill($bytes);
    }

    public function approve(string $mediaId, string $staffId): void
    {
        DB::transaction(function () use ($mediaId, $staffId): void {
            $asset = $this->lockAwaiting($mediaId);
            $this->previews->delete($asset->id, $this->frames($asset));

            $asset->forceFill(['status' => MediaStatus::Processing, 'failure' => null])->save();
            $this->audit->record('media.review_approved', $staffId, 'media_asset', $asset->id, ['owner' => $asset->owner_id]);
            MediaScanned::dispatch($asset->id, $asset->owner_id, $asset->kind->value, $asset->purpose->value);
        });
    }

    public function remove(string $mediaId, string $staffId): void
    {
        DB::transaction(function () use ($mediaId, $staffId): void {
            $asset = $this->lockAwaiting($mediaId);
            $this->previews->delete($asset->id, $this->frames($asset));
            $this->storage->delete(config()->string('fanfolio.media.storage.buckets.ingest'), $asset->original_key);

            $asset->forceFill(['status' => MediaStatus::Rejected, 'failure' => 'removed_by_moderator'])->save();
            $this->audit->record('media.review_removed', $staffId, 'media_asset', $asset->id, ['owner' => $asset->owner_id]);
        });
    }

    private function awaiting(string $mediaId): ?MediaAsset
    {
        return MediaAsset::query()->whereKey($mediaId)->where('status', MediaStatus::Review)->first();
    }

    private function lockAwaiting(string $mediaId): MediaAsset
    {
        $asset = MediaAsset::query()->whereKey($mediaId)->where('status', MediaStatus::Review)->lockForUpdate()->first();

        return $asset ?? throw new RuntimeException('This file is no longer waiting for review.');
    }

    private function frames(MediaAsset $asset): int
    {
        $frames = ($asset->scan ?? [])['review_frames'] ?? 0;

        return is_int($frames) ? $frames : 0;
    }

    /** `blurred`, or `frame-N` for a still that exists. */
    private function isStill(string $still, int $frames): bool
    {
        if ($still === ReviewPreviews::BLURRED) {
            return $frames > 0;
        }

        return preg_match('/^frame-(\d)$/', $still, $m) === 1 && (int) $m[1] < $frames;
    }
}
