<?php

declare(strict_types=1);

use App\Modules\Media\Actions\ProcessMedia;
use App\Modules\Media\Contracts\Data\ContentKey;
use App\Modules\Media\Contracts\Data\DrmSystem;
use App\Modules\Media\Contracts\Data\Licence;
use App\Modules\Media\Contracts\Data\LicenceRequest;
use App\Modules\Media\Contracts\DrmLicenseService;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaReady;
use App\Modules\Media\Events\MediaScanned;
use App\Modules\Media\Events\MediaTranscoded;
use App\Modules\Media\Filament\Studio\UploadPage;
use App\Modules\Media\Jobs\ProcessPostMedia;
use App\Modules\Media\Jobs\PublishImage;
use App\Modules\Media\Models\DrmKey;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaRendition;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;

// M4 PR 3: transcoding and packaging (spec "Upload to publish" steps 4–7, D-26). Object
// storage is in memory, and FFmpeg and Shaka Packager are faked: they write stand-in files
// where the real tools would. TranscodeToolsTest runs the real tools.

const PROCESS_INGEST = 'fanfolio-ingest';
const PROCESS_MEDIA = 'fanfolio-media';
const PROCESS_COLD = 'fanfolio-cold';

beforeEach(function (): void {
    $this->storage = fakeMediaStorage();
    $this->creator = signedInFanWithMfa();
    creatorsWhoMayPublish([$this->creator->id => true]);
    config(['fanfolio.media.max_height' => 1080]);
    // Fixed keys, so the tests can look for them where they must never be.
    $this->keys = new FixedKeyDrm;
    app()->instance(DrmLicenseService::class, $this->keys);
    toolsSee(MediaKind::Video, 1280, 720);
    Event::fake([MediaTranscoded::class, MediaReady::class]);
});

/** A DRM service that hands out known keys, one after another. */
final class FixedKeyDrm implements DrmLicenseService
{
    public int $made = 0;

    public function supports(DrmSystem $system): bool
    {
        return false;
    }

    public function createContentKey(string $mediaAssetId): ContentKey
    {
        $this->made++;

        return new ContentKey(str_repeat((string) $this->made, 32), str_repeat(chr(ord('a') + $this->made), 32));
    }

    public function issueLicence(LicenceRequest $request): Licence
    {
        throw new LogicException('Not used here.');
    }
}

/**
 * FFmpeg and Shaka Packager, faked: ffprobe reports the source, FFmpeg writes a few bytes
 * to every output file, Packager writes manifests, init segments and two segments.
 *
 * @param  array<string, int>  $failing  tool => exit code
 */
function toolsSee(MediaKind $kind, ?int $width, ?int $height, bool $sound = true, array $failing = []): void
{
    $format = match ($kind) {
        MediaKind::Video => ['format_name' => 'mov,mp4', 'duration' => '10'],
        MediaKind::Image => ['format_name' => 'png_pipe'],
        MediaKind::Audio => ['format_name' => 'mp3', 'duration' => '61'],
    };
    $streams = $kind === MediaKind::Audio ? [] : [['codec_type' => 'video', 'width' => $width, 'height' => $height]];

    if ($sound && $kind !== MediaKind::Image) {
        $streams[] = ['codec_type' => 'audio'];
    }

    Process::fake(function (PendingProcess $process) use ($format, $streams, $failing) {
        $command = is_array($process->command) ? $process->command : [];
        $tool = $command[0] ?? '';

        if (isset($failing[$tool])) {
            return Process::result('', 'it broke --keys label=SD:key=secret', $failing[$tool]);
        }

        if ($tool === 'ffprobe') {
            return Process::result((string) json_encode(['format' => $format, 'streams' => $streams]));
        }

        if ($tool === 'ffmpeg') {
            foreach ($command as $i => $arg) {
                if (preg_match('/\.(mp4|jpg)$/', $arg) === 1 && ($command[$i - 1] ?? '') !== '-i') {
                    file_put_contents($arg, 'encoded');
                }
            }

            return Process::result("out_time_us=5000000\nprogress=continue\n");
        }

        // packager: run in the work folder, relative paths.
        $base = (string) $process->path;
        $option = static fn (string $name): string => (string) ($command[array_search($name, $command, true) + 1] ?? '');

        foreach ($command as $arg) {
            if (preg_match('/init_segment=([^,]+)/', $arg, $m) === 1) {
                $dir = dirname("{$base}/{$m[1]}");
                @mkdir($dir, 0o777, true);
                file_put_contents("{$dir}/init.mp4", 'init');
                file_put_contents("{$dir}/1.m4s", 'segment');
                file_put_contents("{$dir}/2.m4s", 'segment');
                file_put_contents("{$dir}/stream.m3u8", '#EXTM3U');
            }
        }

        file_put_contents("{$base}/".$option('--hls_master_playlist_output'), '#EXTM3U');
        file_put_contents("{$base}/".$option('--mpd_output'), '<MPD/>');

        return Process::result('Packaging completed successfully.');
    });
}

/** A file that passed the scan and waits for processing, its original in ingest. */
function scannedFile(string $ownerId, MediaKind $kind = MediaKind::Video, MediaPurpose $purpose = MediaPurpose::Post): MediaAsset
{
    $asset = new MediaAsset;
    $id = strtolower((string) Str::ulid());
    $asset->forceFill([
        'id' => $id,
        'owner_id' => $ownerId,
        'kind' => $kind,
        'purpose' => $purpose,
        'status' => MediaStatus::Processing,
        'filename' => 'clip',
        'mime' => 'video/mp4',
        'size_bytes' => 9,
        'part_bytes' => 64 * 1024 * 1024,
        'part_count' => 1,
        'original_key' => MediaAsset::originalKeyFor($id),
        'uploaded_at' => now(),
        'scanned_at' => now(),
    ])->save();
    test()->storage->put(PROCESS_INGEST, $asset->original_key, 'original');

    return $asset;
}

function process(MediaAsset $asset): MediaAsset
{
    app(ProcessMedia::class)->handle($asset->id);

    return $asset->refresh();
}

it('queues scanned post media for processing on the media worker pool, and only post media', function (): void {
    Queue::fake();

    MediaScanned::dispatch('01jpost', $this->creator->id, 'video', 'post');
    MediaScanned::dispatch('01javatar', $this->creator->id, 'image', 'avatar');

    Queue::assertPushedOn('media', ProcessPostMedia::class, fn (ProcessPostMedia $job): bool => $job->mediaId === '01jpost' && $job->connection === 'media');
    Queue::assertPushed(ProcessPostMedia::class, 1);
    Queue::assertPushed(PublishImage::class, fn (PublishImage $job): bool => $job->mediaId === '01javatar');
    expect(new ProcessPostMedia('01jpost')->uniqueId())->toBe('01jpost');
});

it('transcodes a video into the ladder twice (A and B), encrypts it and makes it ready', function (): void {
    $asset = process(scannedFile($this->creator->id));

    expect($asset->status)->toBe(MediaStatus::Ready)
        ->and($asset->ready_at)->not->toBeNull()
        ->and($asset->processing_stage)->toBeNull()
        ->and($asset->processing_percent)->toBeNull()
        ->and($asset->poster_key)->toBe("{$asset->id}/poster.jpg")
        ->and($asset->preview_key)->toBe("{$asset->id}/preview.jpg");

    // 1280×720: 240p to 720p, never above the source; audio too.
    $renditions = MediaRendition::query()->where('media_id', $asset->id)->orderBy('variant')->orderBy('stream')->orderBy('bitrate_kbps')->get();
    $video = $renditions->where('stream', 'video');

    expect($video->pluck('profile')->unique()->values()->all())->toBe(['240p', '360p', '480p', '720p'])
        ->and($video->where('variant', 'a'))->toHaveCount(4)
        ->and($video->where('variant', 'b'))->toHaveCount(4)
        ->and($renditions->where('stream', 'audio')->pluck('variant')->all())->toBe(['a', 'b'])
        ->and($video->firstWhere('profile', '720p')?->manifest_key)->toBe("{$asset->id}/a/video/720p/stream.m3u8")
        ->and($video->firstWhere('profile', '720p')?->bitrate_kbps)->toBe(2800);

    // Above 480p: hardware DRM only, under the HD key; the rest under the SD key.
    $keys = DrmKey::query()->where('media_id', $asset->id)->pluck('label', 'key_id')->all();
    expect($keys)->toBe([str_repeat('1', 32) => 'SD', str_repeat('2', 32) => 'HD'])
        ->and($video->where('hardware_only', true)->pluck('profile')->unique()->values()->all())->toBe(['720p'])
        ->and($video->where('hardware_only', true)->pluck('drm_key_id')->unique()->all())->toBe([str_repeat('2', 32)])
        ->and($renditions->where('hardware_only', false)->pluck('drm_key_id')->unique()->values()->all())->toBe([str_repeat('1', 32)]);

    // Encrypted files in the private media bucket, the original in cold storage, ingest empty.
    expect($this->storage->keysIn(PROCESS_MEDIA))->toContain(
        "{$asset->id}/a/master.m3u8", "{$asset->id}/a/manifest.mpd", "{$asset->id}/b/master.m3u8",
        "{$asset->id}/a/video/720p/init.mp4", "{$asset->id}/b/video/240p/2.m4s", "{$asset->id}/a/audio/1.m4s",
        "{$asset->id}/poster.jpg", "{$asset->id}/preview.jpg",
    )
        ->and($this->storage->types[PROCESS_MEDIA."/{$asset->id}/a/master.m3u8"])->toBe('application/vnd.apple.mpegurl')
        ->and($this->storage->types[PROCESS_MEDIA."/{$asset->id}/a/manifest.mpd"])->toBe('application/dash+xml')
        ->and($this->storage->types[PROCESS_MEDIA."/{$asset->id}/a/audio/1.m4s"])->toBe('audio/mp4')
        ->and($this->storage->types[PROCESS_MEDIA."/{$asset->id}/a/video/240p/1.m4s"])->toBe('video/mp4')
        ->and($this->storage->has(PROCESS_COLD, $asset->original_key))->toBeTrue()
        ->and($this->storage->keysIn(PROCESS_INGEST))->toBe([]);

    Event::assertDispatched(MediaTranscoded::class, fn (MediaTranscoded $e): bool => $e->mediaId === $asset->id && $e->profiles === ['240p', '360p', '480p', '720p', 'audio']);
    Event::assertDispatched(MediaReady::class, fn (MediaReady $e): bool => $e->mediaId === $asset->id && $e->ownerId === $this->creator->id && $e->kind === 'video');
});

it('marks variants A and B differently, scales by the short side, and keeps keyframes on fixed times', function (): void {
    toolsSee(MediaKind::Video, 1080, 1920);
    process(scannedFile($this->creator->id));

    $encodes = [];
    Process::assertRan(function (PendingProcess $p) use (&$encodes): bool {
        if (is_array($p->command) && in_array('-filter_complex', $p->command, true)) {
            $encodes[] = $p->command;
        }

        return true;
    });

    expect($encodes)->toHaveCount(2);
    [$a, $b] = array_map(static fn (array $c): string => $c[array_search('-filter_complex', $c, true) + 1], $encodes);

    // A portrait 1080×1920 video gets the full ladder up to 1080p.
    expect($a)->toStartWith('[0:v]drawbox=x=0:y=0:')
        ->and($b)->toStartWith('[0:v]drawbox=x=iw*7/8:y=ih*7/8:')
        ->and($a)->toContain('split=5')
        ->and($a)->toContain("scale=w='if(gt(iw,ih),-2,1080)':h='if(gt(iw,ih),1080,-2)'")
        ->and($encodes[0])->toContain('expr:gte(t,n_forced*2)', '-sc_threshold', '-map_metadata', '-nostdin');
});

it('packages with CENC cbcs from the first segment, both variants with the same keys and IV', function (): void {
    process(scannedFile($this->creator->id));

    $runs = [];
    Process::assertRan(function (PendingProcess $p) use (&$runs): bool {
        if (is_array($p->command) && $p->command[0] === 'packager') {
            $runs[] = $p->command;
        }

        return true;
    });

    $option = static fn (array $c, string $name): string => $c[array_search($name, $c, true) + 1];

    expect($runs)->toHaveCount(2)
        ->and($option($runs[0], '--protection_scheme'))->toBe('cbcs')
        ->and($option($runs[0], '--clear_lead'))->toBe('0')
        ->and($option($runs[0], '--segment_duration'))->toBe('4')
        ->and($option($runs[0], '--keys'))->toBe($option($runs[1], '--keys'))
        ->and($option($runs[0], '--keys'))->toContain('label=SD:key_id='.str_repeat('1', 32), 'label=HD:key_id='.str_repeat('2', 32))
        ->and($option($runs[0], '--hls_master_playlist_output'))->toBe('out/a/master.m3u8')
        ->and($option($runs[1], '--hls_master_playlist_output'))->toBe('out/b/master.m3u8')
        ->and(implode(' ', $runs[0]))->toContain('stream=video,init_segment=out/a/video/720p/init.mp4', 'drm_label=HD', 'stream=audio');
});

it('stores key ids only, never key material', function (): void {
    $asset = process(scannedFile($this->creator->id));
    $keyMaterial = [str_repeat('b', 32), str_repeat('c', 32)];

    expect(Schema::getColumnListing('drm_keys'))->toBe(['key_id', 'media_id', 'label', 'provider', 'created_at']);

    foreach ([DrmKey::query()->where('media_id', $asset->id)->get(), MediaRendition::query()->where('media_id', $asset->id)->get(), [$asset]] as $rows) {
        foreach ($rows as $row) {
            expect((string) json_encode($row->getAttributes()))->not->toContain(...$keyMaterial);
        }
    }

    foreach ($this->storage->keysIn(PROCESS_MEDIA) as $key) {
        expect((string) $this->storage->read(PROCESS_MEDIA, $key))->not->toContain(...$keyMaterial);
    }
});

it('stops the ladder at the configured height (480p locally) and uses the SD key only', function (): void {
    config(['fanfolio.media.max_height' => 480]);
    $asset = process(scannedFile($this->creator->id));

    expect(MediaRendition::query()->where('media_id', $asset->id)->where('stream', 'video')->pluck('profile')->unique()->sort()->values()->all())->toBe(['240p', '360p', '480p'])
        ->and(MediaRendition::query()->where('media_id', $asset->id)->where('hardware_only', true)->exists())->toBeFalse()
        ->and(DrmKey::query()->where('media_id', $asset->id)->pluck('label')->all())->toBe(['SD'])
        ->and($this->keys->made)->toBe(1);
});

it('keeps a video smaller than 240p at its own size, and leaves out audio it does not have', function (): void {
    toolsSee(MediaKind::Video, 200, 151, sound: false);
    $asset = process(scannedFile($this->creator->id));

    expect(MediaRendition::query()->where('media_id', $asset->id)->get(['stream', 'profile', 'variant'])->toArray())->toBe([
        ['stream' => 'video', 'profile' => '150p', 'variant' => 'a'],
        ['stream' => 'video', 'profile' => '150p', 'variant' => 'b'],
    ]);
});

it('makes a photo a one-frame video, packaged once (no A/B), with a poster and blurred preview', function (): void {
    toolsSee(MediaKind::Image, 4000, 3000);
    $asset = process(scannedFile($this->creator->id, MediaKind::Image));

    expect($asset->status)->toBe(MediaStatus::Ready)
        ->and(MediaRendition::query()->where('media_id', $asset->id)->orderBy('hardware_only')->get(['stream', 'profile', 'variant', 'hardware_only', 'bitrate_kbps'])->toArray())->toBe([
            ['stream' => 'video', 'profile' => '480p', 'variant' => null, 'hardware_only' => false, 'bitrate_kbps' => 2000],
            ['stream' => 'video', 'profile' => '1080p', 'variant' => null, 'hardware_only' => true, 'bitrate_kbps' => 2000],
        ])
        ->and($this->storage->keysIn(PROCESS_MEDIA))->toContain("{$asset->id}/main/master.m3u8", "{$asset->id}/poster.jpg", "{$asset->id}/preview.jpg");

    Process::assertRan(fn (PendingProcess $p): bool => is_array($p->command) && in_array('stillimage', $p->command, true) && in_array('-frames:v', $p->command, true));
    Process::assertNotRan(fn (PendingProcess $p): bool => is_array($p->command) && in_array('-filter_complex', $p->command, true));
});

it('makes audio an encrypted AAC stream, with no poster', function (): void {
    toolsSee(MediaKind::Audio, null, null);
    $asset = process(scannedFile($this->creator->id, MediaKind::Audio));

    expect($asset->status)->toBe(MediaStatus::Ready)
        ->and($asset->poster_key)->toBeNull()
        ->and($asset->preview_key)->toBeNull()
        ->and(MediaRendition::query()->where('media_id', $asset->id)->get(['stream', 'profile', 'variant', 'manifest_key'])->toArray())->toBe([
            ['stream' => 'audio', 'profile' => 'audio', 'variant' => null, 'manifest_key' => "{$asset->id}/main/audio/stream.m3u8"],
        ])
        ->and($this->storage->keysIn(PROCESS_MEDIA))->not->toContain("{$asset->id}/poster.jpg");
});

it('fails the file when FFmpeg or Packager cannot make it, without logging any key', function (string $tool, string $reason): void {
    Log::spy();
    toolsSee(MediaKind::Video, 1280, 720, failing: [$tool => 1]);
    $asset = process(scannedFile($this->creator->id));

    expect($asset->status)->toBe(MediaStatus::Failed)
        ->and($asset->failure)->toBe($reason)
        ->and($asset->processing_stage)->toBeNull()
        ->and(MediaRendition::query()->where('media_id', $asset->id)->exists())->toBeFalse()
        ->and(DrmKey::query()->where('media_id', $asset->id)->exists())->toBeFalse()
        // The original stays where it was: nothing was made from it.
        ->and($this->storage->has(PROCESS_INGEST, $asset->original_key))->toBeTrue();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'media.processing_failed'
        && ! str_contains((string) json_encode($context), 'secret')
        && ! str_contains((string) json_encode($context), str_repeat('b', 32)));
})->with([
    'FFmpeg' => ['ffmpeg', 'transcode_failed'],
    'Packager' => ['packager', 'package_failed'],
    'ffprobe' => ['ffprobe', 'transcode_failed'],
]);

it('fails a picture with no size', function (): void {
    toolsSee(MediaKind::Video, null, null);

    expect(process(scannedFile($this->creator->id))->failure)->toBe('transcode_failed');
});

it('only processes post media that is waiting for it', function (MediaStatus $status, MediaPurpose $purpose): void {
    $asset = scannedFile($this->creator->id, MediaKind::Image, $purpose);
    $asset->forceFill(['status' => $status])->save();

    expect(process($asset)->status)->toBe($status)
        ->and($this->storage->keysIn(PROCESS_MEDIA))->toBe([]);
    Process::assertNothingRan();
})->with([
    'still scanning' => [MediaStatus::Scanning, MediaPurpose::Post],
    'in review' => [MediaStatus::Review, MediaPurpose::Post],
    'quarantined' => [MediaStatus::Quarantined, MediaPurpose::Post],
    'already ready' => [MediaStatus::Ready, MediaPurpose::Post],
    'a profile photo' => [MediaStatus::Processing, MediaPurpose::Avatar],
]);

it('replaces what an earlier, crashed attempt wrote', function (): void {
    $asset = scannedFile($this->creator->id);
    (new DrmKey)->forceFill(['key_id' => str_repeat('9', 32), 'media_id' => $asset->id, 'label' => 'SD', 'provider' => 'fake'])->save();

    process($asset);

    expect(DrmKey::query()->where('media_id', $asset->id)->pluck('key_id')->all())->not->toContain(str_repeat('9', 32))
        ->and(MediaRendition::query()->where('media_id', $asset->id)->count())->toBe(10);
});

it('marks the file failed when the job runs out of retries', function (): void {
    $asset = scannedFile($this->creator->id);

    new ProcessPostMedia($asset->id)->failed(new RuntimeException('storage down'));

    expect($asset->refresh()->status)->toBe(MediaStatus::Failed)->and($asset->failure)->toBe('processing_failed');
});

it('runs the processing from the queued job', function (): void {
    $asset = scannedFile($this->creator->id, MediaKind::Image);

    ProcessPostMedia::dispatch($asset->id);

    expect($asset->refresh()->status)->toBe(MediaStatus::Ready);
});

it('shows the creator each step: transcoding with its percentage, encrypting, ready', function (): void {
    $transcoding = scannedFile($this->creator->id);
    $transcoding->forceFill(['processing_stage' => 'transcoding', 'processing_percent' => 42])->save();
    $encrypting = scannedFile($this->creator->id);
    $encrypting->forceFill(['processing_stage' => 'encrypting'])->save();
    $failed = scannedFile($this->creator->id);
    $failed->forceFill(['status' => MediaStatus::Failed, 'failure' => 'transcode_failed'])->save();

    Livewire::test(UploadPage::class)
        ->assertSee('Transcoding 42%')
        ->assertSee('✓ Transcoded')
        ->assertSee('Encrypting')
        ->assertSee("We couldn't prepare this file for playback.");

    process($transcoding);
    process($encrypting);

    Livewire::test(UploadPage::class)->assertSee('✓ Ready')->assertSee('✓ Encrypted')->assertDontSee('Transcoding 42%');
});
