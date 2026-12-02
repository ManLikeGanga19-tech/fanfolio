<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

use RuntimeException;

/**
 * FFmpeg or Shaka Packager could not make the renditions. Trying again gives the same
 * result, so the file is marked failed at once instead of being retried.
 */
final class ProcessingFailed extends RuntimeException
{
    public function __construct(public readonly string $step, public readonly int $exitCode, string $detail = '')
    {
        parent::__construct("Media processing failed at {$step} (exit {$exitCode}). {$detail}");
    }
}
