<?php

declare(strict_types=1);

namespace App\Modules\Content\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** The post was deleted and is never shown again. Playback stops at the next renewal (M4 PR 5). */
final readonly class PostRemoved implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $postId,
        public string $creatorId,
    ) {}
}
