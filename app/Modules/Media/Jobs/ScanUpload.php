<?php

declare(strict_types=1);

namespace App\Modules\Media\Jobs;

use App\Modules\Media\Actions\ScanMedia;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaUploaded;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Runs the safety scan on the media worker pool's "scan" queue (spec "Uploads and
 * transcoding": a separate worker pool with FFmpeg). Large files take a while to
 * download and hash, so the timeout is long; storage hiccups are retried.
 */
final class ScanUpload implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 3600;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public readonly string $mediaId)
    {
        $this->onConnection('media')->onQueue('scan');
    }

    /** Queued by the listener for every finished upload. */
    public static function forUpload(MediaUploaded $event): void
    {
        self::dispatch($event->mediaId);
    }

    public function uniqueId(): string
    {
        return $this->mediaId;
    }

    public function handle(ScanMedia $scan): void
    {
        $scan->handle($this->mediaId);
    }

    /** Out of retries: the file stays unplayable and the creator sees it failed. */
    public function failed(?Throwable $e): void
    {
        MediaAsset::query()
            ->whereKey($this->mediaId)
            ->where('status', MediaStatus::Scanning)
            ->update(['status' => MediaStatus::Failed, 'failure' => 'scan_failed', 'updated_at' => now()]);
    }
}
