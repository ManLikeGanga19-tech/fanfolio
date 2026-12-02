<?php

declare(strict_types=1);

use App\Modules\Media\Actions\ProcessMedia;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaRendition;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

// M4 PR 3 with the real FFmpeg and Shaka Packager, on generated test patterns (never real
// faces or adult media). Runs in the media worker image and in CI, which have both tools.

const TOOLS_MEDIA = 'fanfolio-media';

beforeEach(function (): void {
    $this->storage = fakeMediaStorage();
    $this->creator = signedInFanWithMfa();
    config(['fanfolio.media.max_height' => 480]);
    $this->dir = sys_get_temp_dir().'/ff-tools-'.bin2hex(random_bytes(4));
    mkdir($this->dir);
});

afterEach(function (): void {
    array_map(unlink(...), glob("{$this->dir}/*") ?: []);
    rmdir($this->dir);
});

function realFile(MediaKind $kind, string $path): MediaAsset
{
    $asset = new MediaAsset;
    $id = strtolower((string) Str::ulid());
    $asset->forceFill([
        'id' => $id, 'owner_id' => test()->creator->id, 'kind' => $kind, 'status' => MediaStatus::Processing,
        'filename' => basename($path), 'mime' => 'application/octet-stream', 'size_bytes' => (int) filesize($path),
        'part_bytes' => 64 * 1024 * 1024, 'part_count' => 1, 'original_key' => MediaAsset::originalKeyFor($id),
    ])->save();
    test()->storage->put('fanfolio-ingest', $asset->original_key, (string) file_get_contents($path));
    app(ProcessMedia::class)->handle($asset->id);

    return $asset->refresh();
}

/** @return list<string> */
function segmentsIn(string $prefix): array
{
    return array_values(array_filter(test()->storage->keysIn(TOOLS_MEDIA), static fn (string $key): bool => str_starts_with($key, $prefix) && str_ends_with($key, '.m4s')));
}

it('transcodes, marks and encrypts a real video, with interchangeable A/B segments', function (): void {
    $source = "{$this->dir}/pattern.mp4";
    Process::run(['ffmpeg', '-nostdin', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=duration=9:size=1280x720:rate=24',
        '-f', 'lavfi', '-i', 'sine=frequency=440:duration=9', '-pix_fmt', 'yuv420p', '-shortest', $source])->throw();

    $asset = realFile(MediaKind::Video, $source);

    expect($asset->status)->toBe(MediaStatus::Ready)
        ->and(MediaRendition::query()->where('media_id', $asset->id)->where('variant', 'a')->where('stream', 'video')->orderBy('height')->get(['profile', 'width', 'height'])->toArray())->toBe([
            ['profile' => '240p', 'width' => 426, 'height' => 240],
            ['profile' => '360p', 'width' => 640, 'height' => 360],
            ['profile' => '480p', 'width' => 854, 'height' => 480],
        ]);

    // 9 s in 4 s segments: three per stream, the same count in both variants.
    foreach (['240p', '480p'] as $profile) {
        $a = segmentsIn("{$asset->id}/a/video/{$profile}/");
        $b = segmentsIn("{$asset->id}/b/video/{$profile}/");
        expect($a)->toHaveCount(3)->and(count($b))->toBe(count($a));
    }

    $read = fn (string $key): string => (string) $this->storage->read(TOOLS_MEDIA, "{$asset->id}/{$key}");

    // Encrypted with cbcs from the first segment; the playlists say so.
    expect($read('a/video/240p/init.mp4'))->toContain('encv', 'tenc', 'cbcs')
        ->and($read('a/audio/init.mp4'))->toContain('enca', 'cbcs')
        ->and($read('a/video/240p/stream.m3u8'))->toContain('METHOD=SAMPLE-AES')
        ->and($read('a/manifest.mpd'))->toContain('cenc:default_KID', 'value="cbcs"')
        ->and($read('a/master.m3u8'))->toContain('video/480p/stream.m3u8', 'audio/stream.m3u8');

    // One init segment serves both variants: they differ only in their creation times.
    $initA = $read('a/video/240p/init.mp4');
    $initB = $read('b/video/240p/init.mp4');
    $differences = 0;
    for ($i = 0, $n = strlen($initA); $i < $n; $i++) {
        $differences += (int) ($initA[$i] !== $initB[$i]);
    }

    expect(strlen($initB))->toBe(strlen($initA))
        ->and($differences)->toBeLessThanOrEqual(12)
        // The forensic mark makes the pictures differ; the sound is the same.
        ->and($read('a/video/240p/1.m4s'))->not->toBe($read('b/video/240p/1.m4s'))
        ->and($read('a/audio/1.m4s'))->toBe($read('b/audio/1.m4s'));

    // Poster and blurred preview, at most 1280 px.
    file_put_contents("{$this->dir}/poster.jpg", $read('poster.jpg'));
    file_put_contents("{$this->dir}/preview.jpg", $read('preview.jpg'));
    expect(getimagesize("{$this->dir}/poster.jpg")[0] ?? 0)->toBe(1280)
        ->and(getimagesize("{$this->dir}/preview.jpg")[0] ?? 0)->toBe(640);
})->skip(fn (): bool => ! Process::run(['which', 'ffmpeg'])->successful() || ! Process::run(['which', 'packager'])->successful(),
    'FFmpeg and Shaka Packager are not installed here (the media worker image and CI have them).');

it('makes a real photo a one-frame encrypted video, and real audio an encrypted AAC stream', function (): void {
    $photo = "{$this->dir}/bars.png";
    $sound = "{$this->dir}/tone.wav";
    Process::run(['ffmpeg', '-nostdin', '-v', 'error', '-f', 'lavfi', '-i', 'smptebars=size=1001x667', '-frames:v', '1', $photo])->throw();
    Process::run(['ffmpeg', '-nostdin', '-v', 'error', '-f', 'lavfi', '-i', 'sine=duration=5', $sound])->throw();

    $image = realFile(MediaKind::Image, $photo);
    $audio = realFile(MediaKind::Audio, $sound);

    expect($image->status)->toBe(MediaStatus::Ready)
        ->and(MediaRendition::query()->where('media_id', $image->id)->get(['profile', 'width', 'height', 'variant'])->toArray())->toBe([
            ['profile' => '480p', 'width' => 720, 'height' => 480, 'variant' => null],
        ])
        ->and(segmentsIn("{$image->id}/main/video/480p/"))->toHaveCount(1)
        ->and((string) $this->storage->read(TOOLS_MEDIA, "{$image->id}/main/video/480p/init.mp4"))->toContain('encv', 'cbcs')
        ->and($audio->status)->toBe(MediaStatus::Ready)
        ->and(segmentsIn("{$audio->id}/main/audio/"))->toHaveCount(2)
        ->and((string) $this->storage->read(TOOLS_MEDIA, "{$audio->id}/main/audio/init.mp4"))->toContain('enca', 'cbcs');
})->skip(fn (): bool => ! Process::run(['which', 'ffmpeg'])->successful() || ! Process::run(['which', 'packager'])->successful(),
    'FFmpeg and Shaka Packager are not installed here (the media worker image and CI have them).');
