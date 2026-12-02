<?php

declare(strict_types=1);

use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Support\MediaProbe;
use App\Modules\Media\Support\ProbedMedia;
use App\Modules\Media\Support\UnreadableMedia;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

// What a file really is, from FFmpeg: faked processes first, then real FFmpeg on generated
// test patterns where it is installed (the media worker image and CI).

/** @param  array<string, mixed>  $data */
function ffprobeSays(array $data): void
{
    Process::fake(['*ffprobe*' => Process::result((string) json_encode($data))]);
}

it('reads a video: kind, size, duration in milliseconds and whether it has sound', function (): void {
    ffprobeSays(['format' => ['format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'duration' => '12.3456'], 'streams' => [
        ['codec_type' => 'video', 'width' => 1920, 'height' => 1080],
        ['codec_type' => 'audio'],
    ]]);

    $probed = (new MediaProbe)->probe('/tmp/x');

    expect($probed)->toEqual(new ProbedMedia(MediaKind::Video, 1920, 1080, 12345, true))
        ->and($probed->durationSeconds())->toBe(12);

    ffprobeSays(['format' => ['format_name' => 'mov,mp4', 'duration' => '3'], 'streams' => [['codec_type' => 'video', 'width' => 640, 'height' => 360]]]);
    expect((new MediaProbe)->probe('/tmp/x')->hasAudio)->toBeFalse();
});

it('reads a photo and an audio file, ignoring cover art', function (): void {
    ffprobeSays(['format' => ['format_name' => 'png_pipe'], 'streams' => [['codec_type' => 'video', 'width' => 4000, 'height' => 3000]]]);
    expect((new MediaProbe)->probe('/tmp/x'))->toEqual(new ProbedMedia(MediaKind::Image, 4000, 3000));

    ffprobeSays(['format' => ['format_name' => 'mp3', 'duration' => '65'], 'streams' => [
        ['codec_type' => 'audio'],
        ['codec_type' => 'video', 'width' => 500, 'height' => 500, 'disposition' => ['attached_pic' => 1]],
    ]]);
    $audio = (new MediaProbe)->probe('/tmp/x');
    expect($audio->kind)->toBe(MediaKind::Audio)->and($audio->durationMs)->toBe(65000)->and($audio->width)->toBeNull();
});

it('refuses files FFmpeg cannot read', function (array|string $output, int $exit): void {
    Process::fake(['*ffprobe*' => Process::result(is_array($output) ? (string) json_encode($output) : $output, '', $exit)]);

    (new MediaProbe)->probe('/tmp/x');
})->with([
    'ffprobe fails' => ['', 1],
    'not JSON' => ['garbage', 0],
    'no streams' => [['format' => ['format_name' => 'data'], 'streams' => []], 0],
])->throws(UnreadableMedia::class);

it('samples frames spread through a video, one from a photo, none from audio', function (): void {
    Process::fake(['*ffmpeg*' => Process::result(str_repeat("\x80", 1024))]);
    $probe = new MediaProbe;

    expect($probe->frames('/tmp/v', new ProbedMedia(MediaKind::Video, 10, 10, 60000), 5))->toHaveCount(5);
    Process::assertRan(fn (PendingProcess $p): bool => is_array($p->command) && in_array('10.000', $p->command, true));
    Process::assertRan(fn (PendingProcess $p): bool => is_array($p->command) && in_array('50.000', $p->command, true));

    expect($probe->frames('/tmp/i', new ProbedMedia(MediaKind::Image, 10, 10), 5))->toHaveCount(1)
        ->and($probe->frames('/tmp/a', new ProbedMedia(MediaKind::Audio, null, null, 1000), 5))->toBe([]);
});

it('skips frames FFmpeg could not produce', function (): void {
    Process::fake(['*ffmpeg*' => Process::result('short')]);

    expect((new MediaProbe)->frames('/tmp/v', new ProbedMedia(MediaKind::Video, 10, 10, 60000), 3))->toBe([]);
});

it('reads generated test patterns with the real FFmpeg', function (): void {
    $dir = sys_get_temp_dir().'/ff-probe-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $video = "{$dir}/pattern.mp4";
    $photo = "{$dir}/pattern.png";
    $sound = "{$dir}/tone.wav";

    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=duration=3:size=320x240:rate=10', '-pix_fmt', 'yuv420p', $video])->throw();
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=size=64x48', '-frames:v', '1', $photo])->throw();
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'sine=duration=2', $sound])->throw();

    $probe = new MediaProbe;
    $probedVideo = $probe->probe($video);

    expect($probedVideo->kind)->toBe(MediaKind::Video)
        ->and([$probedVideo->width, $probedVideo->height])->toBe([320, 240])
        ->and($probedVideo->durationSeconds())->toBe(3)
        ->and($probe->frames($video, $probedVideo, 3))->toHaveCount(3)
        ->and($probe->probe($photo)->kind)->toBe(MediaKind::Image)
        ->and($probe->frames($photo, $probe->probe($photo), 3))->toHaveCount(1)
        ->and($probe->probe($sound)->kind)->toBe(MediaKind::Audio);

    array_map(unlink(...), glob("{$dir}/*") ?: []);
    rmdir($dir);
})->skip(fn (): bool => ! Process::run(['which', 'ffmpeg'])->successful(), 'FFmpeg is not installed here (the media worker image and CI have it).');
