<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\ProfileImageReady;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Storage\ObjectStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/**
 * D-08 (M4 PR 2d): a profile photo or cover that passed the scan becomes a public image
 * (rule 5: only now, never before). On the media worker: a 512 px square for a profile
 * photo, 1600 × 600 for a cover, JPEG with metadata stripped (no location or camera
 * data leaks). It goes to the public-images bucket; the original is deleted.
 */
final readonly class PublishProfileImage
{
    public function __construct(
        private ObjectStorage $storage,
        private AuditLog $audit,
    ) {}

    public static function key(string $mediaId, MediaPurpose $purpose): string
    {
        return ($purpose === MediaPurpose::Cover ? 'covers' : 'avatars')."/{$mediaId}.jpg";
    }

    public static function url(string $mediaId, MediaPurpose $purpose): string
    {
        return rtrim(config()->string('fanfolio.media.public_images_url'), '/').'/'.self::key($mediaId, $purpose);
    }

    public function handle(string $mediaId): void
    {
        $asset = MediaAsset::query()->whereKey($mediaId)->where('status', MediaStatus::Processing)->first();

        if (! $asset instanceof MediaAsset || $asset->purpose === MediaPurpose::Post) {
            return;
        }

        $ingest = config()->string('fanfolio.media.storage.buckets.ingest');
        $in = (string) tempnam(sys_get_temp_dir(), 'ff-img-in-');
        $out = $in.'.jpg';

        try {
            $this->storage->download($ingest, $asset->original_key, $in);

            $filter = $asset->purpose === MediaPurpose::Cover
                ? 'scale=1600:600:force_original_aspect_ratio=increase,crop=1600:600'
                : 'scale=512:512:force_original_aspect_ratio=increase,crop=512:512';

            $result = Process::timeout(120)->run(['ffmpeg', '-v', 'error', '-y', '-i', $in, '-frames:v', '1',
                '-vf', $filter, '-map_metadata', '-1', '-q:v', '3', $out]);

            if (! $result->successful() || ! is_file($out) || filesize($out) === 0) {
                $asset->forceFill(['status' => MediaStatus::Failed, 'failure' => 'image_failed'])->save();

                return;
            }

            $this->storage->upload(config()->string('fanfolio.media.storage.buckets.public_images'), self::key($asset->id, $asset->purpose), $out, 'image/jpeg');
            $this->storage->delete($ingest, $asset->original_key);

            DB::transaction(function () use ($asset): void {
                $asset->forceFill(['status' => MediaStatus::Ready, 'ready_at' => now()])->save();
                $this->audit->record('media.profile_image_published', $asset->owner_id, 'media_asset', $asset->id, ['purpose' => $asset->purpose->value]);
                ProfileImageReady::dispatch($asset->id, $asset->owner_id, $asset->purpose->value, self::url($asset->id, $asset->purpose));
            });
        } finally {
            foreach ([$in, $out] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
