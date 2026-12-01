<?php

declare(strict_types=1);

use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Support\ProbedMedia;
use App\Modules\Media\Support\ReviewPreviews;
use Illuminate\Support\Facades\Process;

// M4 PR 2c: the review stills, made with the real FFmpeg from generated test patterns
// (runs in CI and in the media worker image).

it('makes a blurred still and up to four clear ones from a video, one from a photo, none from audio', function (): void {
    $storage = fakeMediaStorage();
    $dir = sys_get_temp_dir().'/ff-prev-'.bin2hex(random_bytes(4));
    mkdir($dir);
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=duration=5:size=1280x720:rate=10', '-pix_fmt', 'yuv420p', "{$dir}/v.mp4"])->throw();
    Process::run(['ffmpeg', '-v', 'error', '-f', 'lavfi', '-i', 'smptebars=size=320x240', '-frames:v', '1', "{$dir}/p.png"])->throw();
    $previews = app(ReviewPreviews::class);

    expect($previews->make('01jvideo', "{$dir}/v.mp4", new ProbedMedia(MediaKind::Video, 1280, 720, 5000)))->toBe(4)
        ->and($previews->make('01jphoto', "{$dir}/p.png", new ProbedMedia(MediaKind::Image, 320, 240)))->toBe(1)
        ->and($previews->make('01jaudio', "{$dir}/v.mp4", new ProbedMedia(MediaKind::Audio, null, null, 5000)))->toBe(0)
        ->and($storage->keysIn('fanfolio-media'))->toBe([
            'review/01jphoto/blurred.jpg', 'review/01jphoto/frame-0.jpg',
            'review/01jvideo/blurred.jpg', 'review/01jvideo/frame-0.jpg', 'review/01jvideo/frame-1.jpg', 'review/01jvideo/frame-2.jpg', 'review/01jvideo/frame-3.jpg',
        ])
        ->and($storage->types['fanfolio-media/review/01jvideo/frame-0.jpg'])->toBe('image/jpeg');

    // At most 640 px.
    $frame = "{$dir}/check.jpg";
    file_put_contents($frame, (string) $storage->read('fanfolio-media', 'review/01jvideo/frame-0.jpg'));
    expect(getimagesize($frame)[0] ?? 0)->toBe(640);

    $previews->delete('01jvideo', 4);
    expect($storage->keysIn('fanfolio-media'))->toBe(['review/01jphoto/blurred.jpg', 'review/01jphoto/frame-0.jpg']);

    array_map(unlink(...), glob("{$dir}/*") ?: []);
    rmdir($dir);
})->skip(fn (): bool => ! Process::run(['which', 'ffmpeg'])->successful(), 'FFmpeg is not installed here (the media worker image and CI have it).');
