<?php

declare(strict_types=1);

namespace App\Modules\Media\Providers;

use App\Modules\Media\Console\AbortStaleUploads;
use App\Modules\Media\Contracts\AbuseHashMatcher;
use App\Modules\Media\Contracts\ContentClassifier;
use App\Modules\Media\Contracts\DrmLicenseService;
use App\Modules\Media\Contracts\MalwareScanner;
use App\Modules\Media\Gateways\Fake\FakeAbuseHashMatcher;
use App\Modules\Media\Gateways\Fake\FakeContentClassifier;
use App\Modules\Media\Gateways\Fake\FakeDrmLicenseService;
use App\Modules\Media\Gateways\Fake\FakeMalwareScanner;
use App\Modules\Media\Storage\MultipartUploads;
use App\Modules\Media\Storage\S3MultipartUploads;
use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class MediaServiceProvider extends ModuleServiceProvider
{
    public const array TABLES = [
        'media_assets',
        'media_renditions',
        'drm_keys',
        'playback_sessions',
    ];

    public static function moduleName(): string
    {
        return 'Media';
    }

    public function register(): void
    {
        $this->bindDriver(DrmLicenseService::class, 'drm', ['fake' => FakeDrmLicenseService::class]);
        $this->bindDriver(MalwareScanner::class, 'malware', ['fake' => FakeMalwareScanner::class]);
        $this->bindDriver(AbuseHashMatcher::class, 'abuse_hash', ['fake' => FakeAbuseHashMatcher::class]);
        $this->bindDriver(ContentClassifier::class, 'classifier', ['fake' => FakeContentClassifier::class]);
        $this->app->singleton(MultipartUploads::class, static fn (): MultipartUploads => S3MultipartUploads::fromConfig());
    }

    public function boot(): void
    {
        parent::boot();

        // SEC-14: starting uploads, and the part and finish calls each upload makes
        // (a 20 GB video is 320 parts, signed ten at a time).
        RateLimiter::for('media-uploads', static fn (Request $request): Limit => Limit::perHour(200)->by('media-uploads:'.self::key($request)));
        RateLimiter::for('media-upload-parts', static fn (Request $request): Limit => Limit::perMinute(300)->by('media-upload-parts:'.self::key($request)));

        if ($this->app->runningInConsole()) {
            $this->commands([AbortStaleUploads::class]);
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('media:abort-stale-uploads')->hourly()->onOneServer()->withoutOverlapping();
        });
    }

    private static function key(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : (string) $request->ip();
    }
}
