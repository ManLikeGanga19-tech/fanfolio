<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Storage\ObjectStorage;
use Illuminate\Support\Facades\Process;

/**
 * Stills for a person to review a file in the moderation queue (canvas AdminModeration:
 * "Blurred preview", "Reveal (logged)"): one heavily blurred still, and up to four clear
 * stills spread through a video (one for a photo), at most 640 px. Made on the media worker
 * when a file goes to review, kept in the private media bucket, deleted once decided.
 * Quarantined files never get any.
 */
final readonly class ReviewPreviews
{
    public const int FRAMES = 4;

    public const string BLURRED = 'blurred';

    public function __construct(private ObjectStorage $storage) {}

    public static function key(string $mediaId, string $still): string
    {
        return "review/{$mediaId}/{$still}.jpg";
    }

    /** Makes and stores the stills; returns how many clear ones there are (0 for audio). */
    public function make(string $mediaId, string $path, ProbedMedia $probed): int
    {
        if ($probed->kind === MediaKind::Audio) {
            return 0;
        }

        $dir = sys_get_temp_dir().'/ff-review-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $bucket = config()->string('fanfolio.media.storage.buckets.media');
        $offsets = [null];

        if ($probed->kind === MediaKind::Video && ($probed->durationMs ?? 0) > 0) {
            $offsets = [];
            for ($i = 1; $i <= self::FRAMES; $i++) {
                $offsets[] = intdiv($probed->durationMs * $i, self::FRAMES + 1);
            }
        }

        $frames = 0;

        try {
            foreach ($offsets as $ms) {
                $out = "{$dir}/frame-{$frames}.jpg";
                $seek = $ms === null ? [] : ['-ss', sprintf('%d.%03d', intdiv($ms, 1000), $ms % 1000)];
                Process::timeout(120)->run(['ffmpeg', '-v', 'error', '-y', ...$seek, '-i', $path, '-frames:v', '1',
                    '-vf', 'scale=w=640:h=640:force_original_aspect_ratio=decrease', '-q:v', '4', $out]);

                if (is_file($out) && filesize($out) > 0) {
                    $this->storage->upload($bucket, self::key($mediaId, 'frame-'.$frames), $out, 'image/jpeg');
                    $frames++;
                }
            }

            $first = "{$dir}/frame-0.jpg";
            $blurred = "{$dir}/blurred.jpg";

            if ($frames > 0) {
                Process::timeout(120)->run(['ffmpeg', '-v', 'error', '-y', '-i', $first,
                    '-vf', 'scale=96:-2,gblur=sigma=6,scale=640:-2', '-q:v', '6', $blurred]);

                if (is_file($blurred) && filesize($blurred) > 0) {
                    $this->storage->upload($bucket, self::key($mediaId, self::BLURRED), $blurred, 'image/jpeg');
                }
            }
        } finally {
            array_map(unlink(...), glob("{$dir}/*") ?: []);
            rmdir($dir);
        }

        return $frames;
    }

    public function delete(string $mediaId, int $frames): void
    {
        $bucket = config()->string('fanfolio.media.storage.buckets.media');
        $this->storage->delete($bucket, self::key($mediaId, self::BLURRED));

        for ($i = 0; $i < $frames; $i++) {
            $this->storage->delete($bucket, self::key($mediaId, 'frame-'.$i));
        }
    }
}
