<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * D-08 (M4 PR 2d): a profile photo or cover passed the scan and is published as a public
 * image. `purpose` is `avatar` or `cover`; `url` is its public address. Creators shows it
 * on the creator page.
 */
final readonly class ProfileImageReady implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $mediaId,
        public string $ownerId,
        public string $purpose,
        public string $url,
    ) {}
}
