<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The file passed malware, child-abuse hash and classifier checks (spec step 3) and may be
 * processed. Post media is transcoded (M4 PR 3); a profile photo or cover is published as
 * a public image (D-08, M4 PR 2d). Until then it is not visible to anyone.
 */
final readonly class MediaScanned implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $mediaId,
        public string $ownerId,
        public string $kind,
        public string $purpose = 'post',
    ) {}
}
