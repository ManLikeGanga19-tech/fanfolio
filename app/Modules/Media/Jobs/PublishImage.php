<?php

declare(strict_types=1);

namespace App\Modules\Media\Jobs;

use App\Modules\Media\Actions\PublishProfileImage;
use App\Modules\Media\Events\MediaScanned;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** D-08: publishes a scanned profile photo or cover, on the media worker pool. */
final class PublishImage implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public function __construct(public readonly string $mediaId)
    {
        $this->onConnection('media')->onQueue('media');
    }

    /** Post media goes to transcoding instead (M4 PR 3). */
    public static function forScanned(MediaScanned $event): void
    {
        if ($event->purpose !== 'post') {
            self::dispatch($event->mediaId);
        }
    }

    public function uniqueId(): string
    {
        return $this->mediaId;
    }

    public function handle(PublishProfileImage $publish): void
    {
        $publish->handle($this->mediaId);
    }
}
