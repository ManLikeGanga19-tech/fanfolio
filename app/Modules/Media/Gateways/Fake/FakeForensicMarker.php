<?php

declare(strict_types=1);

namespace App\Modules\Media\Gateways\Fake;

use App\Modules\Media\Contracts\Data\ForensicVariant;
use App\Modules\Media\Contracts\ForensicMarker;
use App\Support\Gateways\FakeDriver;

/**
 * D-26 stand-in: variant A lightens the top-left corner a few per cent, variant B the
 * bottom-right one. Faint to the eye, easy for a machine that compares a leaked frame with
 * our own A and B frames (the trace in M4 PR 5). Not robust against cropping or
 * re-encoding; a vendor's invisible watermark replaces it.
 */
final readonly class FakeForensicMarker implements FakeDriver, ForensicMarker
{
    public function videoFilter(ForensicVariant $variant): string
    {
        $corner = $variant === ForensicVariant::A ? 'x=0:y=0' : 'x=iw*7/8:y=ih*7/8';

        return "drawbox={$corner}:w=iw/8:h=ih/8:color=white@0.04:t=fill";
    }
}
