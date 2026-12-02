<?php

declare(strict_types=1);

namespace App\Modules\Media\Jobs;

use App\Modules\Media\Actions\ProcessMedia;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaScanned;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Transcodes and packages post media that passed the scan (M4 PR 3), on the media worker
 * pool's "media" queue. Storage hiccups are retried; FFmpeg or Packager failing on the
 * file itself is not (ProcessMedia marks it failed at once).
 */
final class ProcessPostMedia implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [120];

    public int $timeout;

    public int $uniqueFor;

    public function __construct(public readonly string $mediaId)
    {
        $this->timeout = config()->integer('fanfolio.media.processing_timeout_seconds');
        $this->uniqueFor = $this->timeout + 600;
        $this->onConnection('media')->onQueue('media');
    }

    /** Profile photos and covers are published as images instead (PublishImage, D-08). */
    public static function forScanned(MediaScanned $event): void
    {
        if ($event->purpose === 'post') {
            self::dispatch($event->mediaId);
        }
    }

    public function uniqueId(): string
    {
        return $this->mediaId;
    }

    public function handle(ProcessMedia $process): void
    {
        $process->handle($this->mediaId);
    }

    /** Out of retries: the file stays unplayable and the creator sees it failed. */
    public function failed(?Throwable $e): void
    {
        MediaAsset::query()
            ->whereKey($this->mediaId)
            ->where('status', MediaStatus::Processing)
            ->update(['status' => MediaStatus::Failed, 'failure' => 'processing_failed', 'processing_stage' => null, 'processing_percent' => null, 'updated_at' => now()]);
    }
}
