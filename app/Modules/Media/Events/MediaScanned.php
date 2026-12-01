<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The file passed malware, child-abuse hash and classifier checks (spec step 3) and may be
 * processed. Transcoding starts from this (M4 PR 3). It is still not visible to anyone.
 */
final readonly class MediaScanned implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $mediaId,
        public string $ownerId,
        public string $kind,
    ) {}
}
