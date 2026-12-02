<?php

declare(strict_types=1);

namespace App\Modules\Content\Providers;

use App\Modules\Content\Console\PublishScheduledPosts;
use App\Modules\Content\Livewire\PostForm;
use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

final class ContentServiceProvider extends ModuleServiceProvider
{
    public const array TABLES = [
        'posts',
        'media_items',
        'post_media',
        'vault_folders',
    ];

    public static function moduleName(): string
    {
        return 'Content';
    }

    public function boot(): void
    {
        parent::boot();

        // Canvas StudioUpload: the post details beside Media's drop zone (M4 PR 4b).
        Livewire::component('content.post-form', PostForm::class);

        // SEC-14: creating posts.
        RateLimiter::for('content-posts', static function (Request $request): Limit {
            $id = $request->user()?->getAuthIdentifier();

            return Limit::perHour(120)->by('content-posts:'.(is_string($id) ? $id : (string) $request->ip()));
        });

        if ($this->app->runningInConsole()) {
            $this->commands([PublishScheduledPosts::class]);
        }

        // Scheduled posts publish through the gate once they are due (M4 PR 4a).
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('content:publish-scheduled')->everyMinute()->onOneServer()->withoutOverlapping();
        });
    }
}
