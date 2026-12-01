<?php

declare(strict_types=1);

namespace App\Modules\TrustSafety\Providers;

use App\Modules\Identity\Events\BlockedPersonReturned;
use App\Modules\Identity\Events\SignUpFromFlaggedNetwork;
use App\Modules\Media\Events\MediaNeedsReview;
use App\Modules\Media\Events\MediaQuarantined;
use App\Modules\TrustSafety\Actions\ChildSafetyResponse;
use App\Modules\TrustSafety\Actions\ModerationQueue;
use App\Modules\TrustSafety\Actions\OpenMediaCase;
use App\Modules\TrustSafety\Contracts\LeakCrawler;
use App\Modules\TrustSafety\Contracts\ModerationStats;
use App\Modules\TrustSafety\Gateways\Fake\FakeLeakCrawler;
use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;

final class TrustSafetyServiceProvider extends ModuleServiceProvider
{
    public const array TABLES = [
        'reports',
        'moderation_cases',
        'strikes',
        'takedowns',
    ];

    public static function moduleName(): string
    {
        return 'TrustSafety';
    }

    public function register(): void
    {
        $this->bindDriver(LeakCrawler::class, 'leak_crawler', ['fake' => FakeLeakCrawler::class]);
        $this->app->bind(ModerationStats::class, ModerationQueue::class);
    }

    public function boot(): void
    {
        parent::boot();

        // SEC-14: reports are cheap to send and costly to review.
        RateLimiter::for('reports', static function (Request $request): Limit {
            $id = $request->user()?->getAuthIdentifier();

            return Limit::perHour(20)->by('reports:'.(is_string($id) ? $id : (string) $request->ip()));
        });

        // M4 PR 2a: the media scan raises cases (quarantines are urgent).
        Event::listen(MediaQuarantined::class, [OpenMediaCase::class, 'quarantined']);
        Event::listen(MediaNeedsReview::class, [OpenMediaCase::class, 'needsReview']);

        // D-30: the account side of child safety (bans, suspension for review, blocklist cases).
        Event::listen(MediaQuarantined::class, [ChildSafetyResponse::class, 'quarantined']);
        Event::listen(BlockedPersonReturned::class, [ChildSafetyResponse::class, 'returned']);
        Event::listen(SignUpFromFlaggedNetwork::class, [ChildSafetyResponse::class, 'flaggedNetwork']);
    }
}
