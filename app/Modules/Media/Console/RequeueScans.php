<?php

declare(strict_types=1);

namespace App\Modules\Media\Console;

use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Jobs\ScanUpload;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Console\Command;

/**
 * A safety net for the scan: a file that finished uploading but whose scan never started
 * (a lost queue message, a worker restart) is queued again. The job is unique per file,
 * so a scan already waiting is never doubled.
 */
final class RequeueScans extends Command
{
    /** How long a finished upload may wait before it counts as missed. */
    public const int AFTER_MINUTES = 10;

    protected $signature = 'media:requeue-scans';

    protected $description = 'Queue the safety scan again for uploads that have waited too long';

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

        $this->info("Queued {$count} scan(s) again.");

        return self::SUCCESS;
    }
}
