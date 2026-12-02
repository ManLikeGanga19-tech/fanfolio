<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts\Data;

/**
 * D-26: every video is packaged twice. The edge serves variant A or B for each segment,
 * chosen from the bits of the viewer's watermark code, so a leaked copy names its session.
 */
enum ForensicVariant: string
{
    case A = 'a';
    case B = 'b';
}
