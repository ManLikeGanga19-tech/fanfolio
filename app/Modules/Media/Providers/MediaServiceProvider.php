<?php

declare(strict_types=1);

namespace App\Modules\Media\Providers;

use App\Modules\Media\Actions\Library;
use App\Modules\Media\Actions\ReviewMedia;
use App\Modules\Media\Console\AbortStaleUploads;
use App\Modules\Media\Console\RequeueScans;
use App\Modules\Media\Contracts\AbuseHashMatcher;
use App\Modules\Media\Contracts\ContentClassifier;
use App\Modules\Media\Contracts\DrmLicenseService;
use App\Modules\Media\Contracts\ForensicMarker;
use App\Modules\Media\Contracts\MalwareScanner;
use App\Modules\Media\Contracts\MediaLibrary;
use App\Modules\Media\Contracts\MediaReview;
use App\Modules\Media\Events\MediaScanned;
use App\Modules\Media\Events\MediaUploaded;
use App\Modules\Media\Gateways\Fake\FakeAbuseHashMatcher;
use App\Modules\Media\Gateways\Fake\FakeContentClassifier;
use App\Modules\Media\Gateways\Fake\FakeDrmLicenseService;
use App\Modules\Media\Gateways\Fake\FakeForensicMarker;
use App\Modules\Media\Gateways\Fake\FakeMalwareScanner;
use App\Modules\Media\Jobs\ProcessPostMedia;
use App\Modules\Media\Jobs\PublishImage;
use App\Modules\Media\Jobs\ScanUpload;
use App\Modules\Media\Storage\ObjectStorage;
use App\Modules\Media\Storage\S3ObjectStorage;
use App\Support\Modules\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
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
        $this->bindDriver(ForensicMarker::class, 'forensic_marker', ['fake' => FakeForensicMarker::class]);
        $this->app->singleton(ObjectStorage::class, static fn (): ObjectStorage => S3ObjectStorage::fromConfig());
        $this->app->bind(MediaReview::class, ReviewMedia::class);
        $this->app->bind(MediaLibrary::class, Library::class);
    }

    public function boot(): void
    {
        parent::boot();

        // SEC-14: starting uploads, and the part and finish calls each upload makes
        // (a 20 GB video is 320 parts, signed ten at a time).
        RateLimiter::for('media-uploads', static fn (Request $request): Limit => Limit::perHour(200)->by('media-uploads:'.self::key($request)));
        RateLimiter::for('media-upload-parts', static fn (Request $request): Limit => Limit::perMinute(300)->by('media-upload-parts:'.self::key($request)));

        // Spec step 3: every finished upload is scanned on the media worker pool.
        Event::listen(MediaUploaded::class, ScanUpload::forUpload(...));
        // D-08: a scanned profile photo or cover becomes a public image.
        Event::listen(MediaScanned::class, PublishImage::forScanned(...));
        // Spec steps 4–7: scanned post media is transcoded, encrypted and stored (M4 PR 3).
        Event::listen(MediaScanned::class, ProcessPostMedia::forScanned(...));

        if ($this->app->runningInConsole()) {
            $this->commands([AbortStaleUploads::class, RequeueScans::class]);
        }

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('media:abort-stale-uploads')->hourly()->onOneServer()->withoutOverlapping();
            $schedule->command('media:requeue-scans')->everyTenMinutes()->onOneServer()->withoutOverlapping();
        });
    }

    private static function key(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_string($id) ? $id : (string) $request->ip();
    }
}
