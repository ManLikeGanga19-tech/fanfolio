<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts\Data;

use SensitiveParameter;

/** One review still, for staff only. The caller streams it and never caches it. */
final readonly class MediaStill
{
    public function __construct(
        #[SensitiveParameter] public string $bytes,
        public string $contentType = 'image/jpeg',
    ) {}
}
