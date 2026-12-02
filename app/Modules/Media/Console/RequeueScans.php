<?php

declare(strict_types=1);

namespace App\Modules\Media\Console;

use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Jobs\ProcessPostMedia;
use App\Modules\Media\Jobs\PublishImage;
use App\Modules\Media\Jobs\ScanUpload;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Console\Command;

/**
 * A safety net for the media pipeline: a file that finished uploading but whose scan never
 * started, or a scanned file whose processing stalled (a lost queue message, a worker that
 * died), is queued again. The jobs are unique per file, so one already waiting or running
 * is never doubled.
 */
final class RequeueScans extends Command
{
    /** How long a finished upload may wait before it counts as missed. */
    public const int AFTER_MINUTES = 10;

    /** Processing writes its progress every few seconds; this long without any is a stall. */
    public const int STALLED_MINUTES = 60;

    protected $signature = 'media:requeue-scans';

    protected $description = 'Queue the safety scan or processing again for files that have waited too long';

    public function handle(): int
    {
        $count = 0;

        MediaAsset::query()
            ->where('status', MediaStatus::Uploaded)
            ->where('updated_at', '<', now()->subMinutes(self::AFTER_MINUTES))
            ->orderBy('id')
            ->each(function (MediaAsset $asset) use (&$count): void {
                ScanUpload::dispatch($asset->id);
                $count++;
            });

        MediaAsset::query()
            ->where('status', MediaStatus::Processing)
            ->where('updated_at', '<', now()->subMinutes(self::STALLED_MINUTES))
            ->orderBy('id')
            ->each(function (MediaAsset $asset) use (&$count): void {
                $asset->purpose === MediaPurpose::Post ? ProcessPostMedia::dispatch($asset->id) : PublishImage::dispatch($asset->id);
                $count++;
            });

        $this->info("Queued {$count} file(s) again.");

        return self::SUCCESS;
    }
}
