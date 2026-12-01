<?php

declare(strict_types=1);

use App\Modules\Media\Contracts\Data\ClassifierVerdict;
use App\Modules\Media\Gateways\Fake\FakeContentClassifier;
use App\Modules\Media\Gateways\Fake\FakeMalwareScanner;
use App\Modules\Media\Support\PerceptualHash;

// D-28 and SEC-09: perceptual hashes of 32×32 greyscale frames, integers only.

/** A 32×32 frame from a function of (x, y) giving 0–255. */
function frameOf(callable $pixel): string
{
    $bytes = '';
    for ($y = 0; $y < 32; $y++) {
        for ($x = 0; $x < 32; $x++) {
            $bytes .= chr(max(0, min(255, $pixel($x, $y))));
        }
    }

    return $bytes;
}

it('hashes a frame to 64 bits as 16 hex characters, the same every time', function (): void {
    $frame = frameOf(fn (int $x, int $y): int => ($x * 7 + $y * 3) % 256);

    expect(PerceptualHash::of($frame))->toMatch('/^[0-9a-f]{16}$/')
        ->toBe(PerceptualHash::of($frame));
});

it('keeps near-identical pictures close and different pictures far apart', function (): void {
    // A soft blob off-centre: structure in both directions, like a real picture.
    $base = fn (int $x, int $y): int => 40 + intdiv(($x - 12) ** 2 + 2 * ($y - 20) ** 2, 6);
    $brighter = frameOf(fn (int $x, int $y): int => $base($x, $y) + 12);
    $noisy = frameOf(fn (int $x, int $y): int => $base($x, $y) + (($x * 31 + $y * 17) % 5) - 2);
    $mirrored = frameOf(fn (int $x, int $y): int => $base(31 - $x, $y));
    $checker = frameOf(fn (int $x, int $y): int => (intdiv($x, 4) + intdiv($y, 4)) % 2 === 0 ? 30 : 220);

    $hash = PerceptualHash::of(frameOf($base));

    expect(PerceptualHash::distance($hash, PerceptualHash::of($brighter)))->toBeLessThanOrEqual(2)
        ->and(PerceptualHash::distance($hash, PerceptualHash::of($noisy)))->toBeLessThanOrEqual(8)
        ->and(PerceptualHash::distance($hash, PerceptualHash::of($mirrored)))->toBeGreaterThan(12)
        ->and(PerceptualHash::distance($hash, PerceptualHash::of($checker)))->toBeGreaterThan(16)
        ->and(PerceptualHash::distance($hash, $hash))->toBe(0);
});

it('needs exactly a 32×32 frame', function (): void {
    PerceptualHash::of(str_repeat("\x80", 1023));
})->throws(InvalidArgumentException::class);

it('lets walk-throughs trigger each scan outcome with harmless files', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'fake-');

    file_put_contents($file, 'X5O!P%@AP[4\PZX54(P^)7CC)7}$'.FakeMalwareScanner::EICAR_MARKER.'!$H+H*');
    expect((new FakeMalwareScanner)->scan('k', $file)->clean)->toBeFalse();

    file_put_contents($file, 'jpeg bytes '.FakeContentClassifier::MARKER.'review');
    expect((new FakeContentClassifier)->classify('k', $file)->verdict)->toBe(ClassifierVerdict::Review);

    file_put_contents($file, 'jpeg bytes '.FakeContentClassifier::MARKER.'block');
    expect((new FakeContentClassifier)->classify('k', $file)->verdict)->toBe(ClassifierVerdict::Block);

    file_put_contents($file, 'plain bytes');
    expect((new FakeMalwareScanner)->scan('k', $file)->clean)->toBeTrue()
        ->and((new FakeContentClassifier)->classify('k', $file)->verdict)->toBe(ClassifierVerdict::Allow);

    unlink($file);
});
