<?php

declare(strict_types=1);

namespace App\Modules\Media\Storage;

use RuntimeException;
use Throwable;

final class StorageFailed extends RuntimeException
{
    public static function because(string $what, ?Throwable $previous = null): self
    {
        return new self('Object storage refused: '.$what, 0, $previous);
    }
}
