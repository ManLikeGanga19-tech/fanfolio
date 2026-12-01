<?php

declare(strict_types=1);

namespace App\Modules\Media\Console;

use App\Modules\Media\Actions\Uploads;
use Illuminate\Console\Command;

final class AbortStaleUploads extends Command
{
    protected $signature = 'media:abort-stale-uploads';

    protected $description = 'Abort uploads nobody has touched for a day and delete their parts';

    public function handle(Uploads $uploads): int
    {
        $count = $uploads->abortStale();
        $this->info("Aborted {$count} stale upload(s).");

        return self::SUCCESS;
    }
}
