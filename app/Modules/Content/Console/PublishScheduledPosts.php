<?php

declare(strict_types=1);

namespace App\Modules\Content\Console;

use App\Modules\Content\Actions\Posts;
use Illuminate\Console\Command;

/** Every minute: scheduled posts whose time has come publish through the gate (M4 PR 4a). */
final class PublishScheduledPosts extends Command
{
    protected $signature = 'content:publish-scheduled';

    protected $description = 'Publish scheduled posts that are due and whose files are ready';

    public function handle(Posts $posts): int
    {
        $counts = $posts->publishDue();
        $this->info("Published {$counts['published']}, waiting {$counts['waiting']}, sent back to draft {$counts['blocked']}.");

        return self::SUCCESS;
    }
}
