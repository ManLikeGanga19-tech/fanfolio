<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Spec "Upload to publish" step 7: the file is scanned, transcoded and encrypted, and the
 * creator can publish it (posts, M4 PR 4). The only status that can ever be played.
 */
final readonly class MediaReady implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $mediaId,
        public string $ownerId,
        public string $kind,
    ) {}
}
