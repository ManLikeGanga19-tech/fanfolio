<?php

declare(strict_types=1);

use App\Modules\Media\Contracts\Data\ForensicVariant;
use App\Modules\Media\Contracts\ForensicMarker;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Support\ProbedMedia;
use App\Modules\Media\Support\Rendition;
use App\Modules\Media\Support\RenditionPlan;

// M4 PR 3: which renditions a file gets (spec "Transcode").

beforeEach(fn () => config(['fanfolio.media.max_height' => 1080]));

/** @return list<string> profile:kbps:key label */
function planFor(ProbedMedia $media): array
{
    return array_map(static fn (Rendition $r): string => "{$r->profile}:{$r->kbps}:{$r->keyLabel()}", RenditionPlan::for($media));
}

it('builds the video ladder up to the source, by its short side', function (int $width, int $height, array $expected): void {
    expect(planFor(new ProbedMedia(MediaKind::Video, $width, $height, 10_000, true)))->toBe($expected);
})->with([
    '4K landscape' => [3840, 2160, ['240p:400:SD', '360p:800:SD', '480p:1400:SD', '720p:2800:HD', '1080p:5000:HD', 'audio:128:SD']],
    '1080p portrait phone video' => [1080, 1920, ['240p:400:SD', '360p:800:SD', '480p:1400:SD', '720p:2800:HD', '1080p:5000:HD', 'audio:128:SD']],
    '720p' => [1280, 720, ['240p:400:SD', '360p:800:SD', '480p:1400:SD', '720p:2800:HD', 'audio:128:SD']],
    'between rungs' => [1000, 562, ['240p:400:SD', '360p:800:SD', '480p:1400:SD', 'audio:128:SD']],
    'smaller than 240p, odd size' => [320, 181, ['180p:400:SD', 'audio:128:SD']],
]);

it('stops at the configured height and leaves out audio a video does not have', function (): void {
    config(['fanfolio.media.max_height' => 480]);

    expect(planFor(new ProbedMedia(MediaKind::Video, 1920, 1080, 10_000)))->toBe(['240p:400:SD', '360p:800:SD', '480p:1400:SD']);
});

it('makes photos one-frame videos in the photo sizes, and audio AAC only', function (): void {
    expect(planFor(new ProbedMedia(MediaKind::Image, 6000, 4000)))->toBe(['480p:2000:SD', '1080p:2000:HD'])
        ->and(planFor(new ProbedMedia(MediaKind::Image, 640, 400)))->toBe(['400p:2000:SD'])
        ->and(planFor(new ProbedMedia(MediaKind::Audio, null, null, 60_000, true)))->toBe(['audio:128:SD'])
        ->and(RenditionPlan::for(new ProbedMedia(MediaKind::Audio))[0]->folder())->toBe('audio')
        ->and(RenditionPlan::for(new ProbedMedia(MediaKind::Image, 640, 480))[0]->folder())->toBe('video/480p');
});

it('plans nothing for a picture with no size', function (): void {
    expect(RenditionPlan::for(new ProbedMedia(MediaKind::Video, null, null, 1000)))->toBe([])
        ->and(RenditionPlan::for(new ProbedMedia(MediaKind::Image, 1, 1)))->toBe([]);
});

it('marks forensic variants A and B in different corners (fake)', function (): void {
    $marker = app(ForensicMarker::class);

    expect($marker->videoFilter(ForensicVariant::A))->toStartWith('drawbox=x=0:y=0:')
        ->and($marker->videoFilter(ForensicVariant::B))->toStartWith('drawbox=x=iw*7/8:y=ih*7/8:')
        ->and($marker->videoFilter(ForensicVariant::A))->not->toBe($marker->videoFilter(ForensicVariant::B));
});
