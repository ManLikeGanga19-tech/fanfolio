<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Media\Contracts\Data\ContentKey;
use App\Modules\Media\Contracts\Data\ForensicVariant;
use App\Modules\Media\Contracts\DrmLicenseService;
use App\Modules\Media\Contracts\ForensicMarker;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaReady;
use App\Modules\Media\Events\MediaTranscoded;
use App\Modules\Media\Models\DrmKey;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaRendition;
use App\Modules\Media\Storage\ObjectStorage;
use App\Modules\Media\Support\MediaProbe;
use App\Modules\Media\Support\Packager;
use App\Modules\Media\Support\ProbedMedia;
use App\Modules\Media\Support\ProcessingFailed;
use App\Modules\Media\Support\Rendition;
use App\Modules\Media\Support\RenditionPlan;
use App\Modules\Media\Support\Transcoder;
use App\Modules\Media\Support\UnreadableMedia;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Spec "Upload to publish" steps 4–7 (M4 PR 3), on the media worker, for post media that
 * passed the scan:
 *
 * 4. transcode: the ladder, the poster and the blurred preview; a photo becomes a one-frame
 *    video so it is DRM-protected too;
 * 5. package and encrypt: CMAF HLS + DASH with CENC `cbcs`, keys from the DRM service (only
 *    the key ids are stored); video twice, as forensic variants A and B (D-26);
 * 6. store: renditions to the private media bucket, the original to cold storage, the
 *    ingest copy deleted;
 * 7. ready: `MediaTranscoded` and `MediaReady`.
 *
 * Until the last step the file is unplayable (rule 5). A failure leaves it `failed`.
 */
final readonly class ProcessMedia
{
    /** Progress is written at most this often while FFmpeg runs. */
    public const int PROGRESS_EVERY_SECONDS = 3;

    public const string MAIN = 'main';

    public function __construct(
        private ObjectStorage $storage,
        private DrmLicenseService $drm,
        private ForensicMarker $marker,
        private MediaProbe $probe,
        private Transcoder $transcoder,
        private Packager $packager,
    ) {}

    /** The private media bucket's prefix for one variant of a file. */
    public static function prefix(string $mediaId, ?ForensicVariant $variant): string
    {
        return $mediaId.'/'.($variant->value ?? self::MAIN);
    }

    public function handle(string $mediaId): void
    {
        $asset = MediaAsset::query()
            ->whereKey($mediaId)
            ->where('status', MediaStatus::Processing)
            ->where('purpose', MediaPurpose::Post)
            ->first();

        if (! $asset instanceof MediaAsset) {
            return;
        }

        $dir = sys_get_temp_dir().'/ff-process-'.bin2hex(random_bytes(6));
        mkdir($dir);

        try {
            $this->process($asset, $dir);
        } catch (ProcessingFailed $e) {
            Log::warning('media.processing_failed', ['media' => $asset->id, 'step' => $e->step, 'exit' => $e->exitCode]);
            $this->fail($asset, $e->step === 'package' ? 'package_failed' : 'transcode_failed');
        } finally {
            $this->removeTree($dir);
        }
    }

    /** @throws ProcessingFailed */
    private function process(MediaAsset $asset, string $dir): void
    {
        $this->stage($asset, 'transcoding', 0);
        $source = "{$dir}/source";
        $this->storage->download(config()->string('fanfolio.media.storage.buckets.ingest'), $asset->original_key, $source);

        try {
            $probed = $this->probe->probe($source);
        } catch (UnreadableMedia) {
            throw new ProcessingFailed('probe', 0);
        }

        $plan = RenditionPlan::for($probed);
        $videos = array_values(array_filter($plan, static fn (Rendition $r): bool => $r->stream === Rendition::VIDEO));
        $audio = array_values(array_filter($plan, static fn (Rendition $r): bool => $r->stream === Rendition::AUDIO))[0] ?? null;

        if ($plan === [] || ($asset->kind !== MediaKind::Audio && $videos === [])) {
            throw new ProcessingFailed('plan', 0);
        }

        // D-26: only video gets the A/B variants; a photo is a single frame, audio has no picture.
        $variants = $asset->kind === MediaKind::Video ? ForensicVariant::cases() : [null];
        $this->transcode($asset, $probed, $source, $dir, $variants, $videos, $audio);

        $this->stage($asset, 'encrypting', null);
        $keys = ['SD' => $this->drm->createContentKey($asset->id)];

        if (array_filter($videos, static fn (Rendition $r): bool => $r->hardwareOnly) !== []) {
            $keys['HD'] = $this->drm->createContentKey($asset->id);
        }

        $iv = bin2hex(random_bytes(16));
        $rows = [];

        foreach ($variants as $variant) {
            $name = $variant->value ?? self::MAIN;
            $streams = array_map(static fn (Rendition $r): array => ['rendition' => $r, 'input' => "renditions/{$name}/{$r->profile}.mp4"], $videos);

            if ($audio instanceof Rendition) {
                $streams[] = ['rendition' => $audio, 'input' => 'renditions/audio.mp4'];
            }

            $this->packager->package($dir, $streams, $keys, $iv, "out/{$name}");
            $this->uploadTree("{$dir}/out/{$name}", self::prefix($asset->id, $variant), $asset);
            $rows = [...$rows, ...$this->rows($asset, $variant, $streams, $keys, $dir)];
        }

        $this->finish($asset, $keys, $rows, $plan);
    }

    /**
     * @param  list<ForensicVariant|null>  $variants
     * @param  list<Rendition>  $videos
     *
     * @throws ProcessingFailed
     */
    private function transcode(MediaAsset $asset, ProbedMedia $probed, string $source, string $dir, array $variants, array $videos, ?Rendition $audio): void
    {
        foreach ($variants as $variant) {
            mkdir("{$dir}/renditions/".($variant->value ?? self::MAIN), 0o700, true);
        }

        if ($audio instanceof Rendition) {
            $this->transcoder->audio($source, $audio, "{$dir}/renditions/audio.mp4");
        }

        if ($asset->kind === MediaKind::Image) {
            $this->transcoder->photo($source, $videos, "{$dir}/renditions/".self::MAIN);
        }

        if ($asset->kind === MediaKind::Video) {
            // Progress over both passes, from FFmpeg's position in the source.
            $total = max(1, ($probed->durationMs ?? 0) * 1000 * count($variants));
            $written = ['percent' => 0, 'at' => 0];

            foreach (array_values($variants) as $pass => $variant) {
                $done = ($probed->durationMs ?? 0) * 1000 * $pass;
                $this->transcoder->video($source, $videos, $variant === null ? null : $this->marker->videoFilter($variant),
                    "{$dir}/renditions/".($variant->value ?? self::MAIN),
                    function (int $microseconds) use ($asset, $done, $total, &$written): void {
                        $percent = min(99, intdiv(($done + $microseconds) * 100, $total));

                        if ($percent > $written['percent'] && time() - $written['at'] >= self::PROGRESS_EVERY_SECONDS) {
                            $this->stage($asset, 'transcoding', $percent);
                            $written = ['percent' => $percent, 'at' => time()];
                        }
                    });
            }
        }

        if ($asset->kind !== MediaKind::Audio) {
            $this->transcoder->stills($source, $asset->kind === MediaKind::Video ? $probed->durationMs : null, "{$dir}/poster.jpg", "{$dir}/preview.jpg");
            $bucket = config()->string('fanfolio.media.storage.buckets.media');
            $this->storage->upload($bucket, "{$asset->id}/poster.jpg", "{$dir}/poster.jpg", 'image/jpeg');
            $this->storage->upload($bucket, "{$asset->id}/preview.jpg", "{$dir}/preview.jpg", 'image/jpeg');
        }
    }

    /**
     * @param  list<array{rendition: Rendition, input: string}>  $streams
     * @param  array<string, ContentKey>  $keys
     * @return list<array<string, mixed>>
     */
    private function rows(MediaAsset $asset, ?ForensicVariant $variant, array $streams, array $keys, string $dir): array
    {
        $rows = [];

        foreach ($streams as ['rendition' => $rendition, 'input' => $input]) {
            $size = $rendition->stream === Rendition::VIDEO ? $this->probe->probe("{$dir}/{$input}") : null;

            $rows[] = [
                'media_id' => $asset->id,
                'stream' => $rendition->stream,
                'profile' => $rendition->profile,
                'variant' => $variant?->value,
                'manifest_key' => self::prefix($asset->id, $variant).'/'.$rendition->folder().'/stream.m3u8',
                'drm_key_id' => $keys[$rendition->keyLabel()]->keyId,
                'width' => $size?->width,
                'height' => $size?->height,
                'bitrate_kbps' => $rendition->kbps,
                'hardware_only' => $rendition->hardwareOnly,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, ContentKey>  $keys
     * @param  list<array<string, mixed>>  $rows
     * @param  list<Rendition>  $plan
     */
    private function finish(MediaAsset $asset, array $keys, array $rows, array $plan): void
    {
        // Originals move to cold storage (spec step 6), encrypted at rest by the bucket's key.
        $ingest = config()->string('fanfolio.media.storage.buckets.ingest');
        $this->storage->copy($ingest, $asset->original_key, config()->string('fanfolio.media.storage.buckets.cold'), $asset->original_key);

        DB::transaction(function () use ($asset, $keys, $rows, $plan): void {
            // A retry after a crash replaces what an earlier attempt wrote.
            MediaRendition::query()->where('media_id', $asset->id)->delete();
            DrmKey::query()->where('media_id', $asset->id)->delete();

            foreach ($keys as $label => $key) {
                (new DrmKey)->forceFill(['key_id' => $key->keyId, 'media_id' => $asset->id, 'label' => $label, 'provider' => config()->string('fanfolio.drivers.drm')])->save();
            }

            foreach ($rows as $row) {
                (new MediaRendition)->forceFill($row)->save();
            }

            // The stage and progress were written straight to the row; reload so they clear.
            $asset->refresh()->forceFill([
                'status' => MediaStatus::Ready,
                'processing_stage' => null,
                'processing_percent' => null,
                'poster_key' => $asset->kind === MediaKind::Audio ? null : "{$asset->id}/poster.jpg",
                'preview_key' => $asset->kind === MediaKind::Audio ? null : "{$asset->id}/preview.jpg",
                'failure' => null,
                'ready_at' => now(),
            ])->save();

            MediaTranscoded::dispatch($asset->id, $asset->owner_id, $asset->kind->value, array_map(static fn (Rendition $r): string => $r->profile, $plan));
            MediaReady::dispatch($asset->id, $asset->owner_id, $asset->kind->value);
        });

        $this->storage->delete($ingest, $asset->original_key);
    }

    /** Stores one variant's packaged files under its prefix in the private media bucket. */
    private function uploadTree(string $local, string $prefix, MediaAsset $asset): void
    {
        $bucket = config()->string('fanfolio.media.storage.buckets.media');
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($local, FilesystemIterator::SKIP_DOTS));
        $count = 0;

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile()) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($local) + 1));
            $this->storage->upload($bucket, "{$prefix}/{$relative}", $file->getPathname(), $this->contentType($relative));

            // A long upload still counts as alive for the requeue safety net.
            if (++$count % 200 === 0) {
                $this->stage($asset, 'encrypting', null);
            }
        }
    }

    private function contentType(string $path): string
    {
        return match (true) {
            str_ends_with($path, '.m3u8') => 'application/vnd.apple.mpegurl',
            str_ends_with($path, '.mpd') => 'application/dash+xml',
            str_starts_with($path, 'audio/') => 'audio/mp4',
            default => 'video/mp4',
        };
    }

    private function stage(MediaAsset $asset, string $stage, ?int $percent): void
    {
        MediaAsset::query()->whereKey($asset->id)->where('status', MediaStatus::Processing)
            ->update(['processing_stage' => $stage, 'processing_percent' => $percent, 'updated_at' => now()]);
    }

    private function fail(MediaAsset $asset, string $reason): void
    {
        MediaAsset::query()->whereKey($asset->id)->where('status', MediaStatus::Processing)
            ->update(['status' => MediaStatus::Failed, 'failure' => $reason, 'processing_stage' => null, 'processing_percent' => null, 'updated_at' => now()]);
    }

    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

        foreach ($items as $item) {
            if ($item instanceof SplFileInfo) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
        }

        rmdir($dir);
    }
}
