<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts;

use App\Modules\Media\Contracts\Data\ForensicVariant;

/**
 * D-26: what makes variant A of a video differ from variant B, so the segments a leaked
 * copy was cut from can be told apart. The invisible-watermark vendor is not chosen (open
 * item); until then a Fake stamps a faint, machine-readable pattern.
 *
 * The mark is an FFmpeg video filter (FFmpeg is in the locked stack), applied to the
 * full-size picture before the ladder scales it, so every rendition of a variant carries it.
 */
interface ForensicMarker
{
    /** An FFmpeg filter chain, e.g. "drawbox=…". Never empty. */
    public function videoFilter(ForensicVariant $variant): string;
}
