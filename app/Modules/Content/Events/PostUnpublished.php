<?php

declare(strict_types=1);

namespace App\Modules\Content\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A live post went back to draft: its creator hid it, or edited what was confirmed for it
 * (D-32). Playback stops at the next renewal (M4 PR 5).
 */
final readonly class PostUnpublished implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $postId,
        public string $creatorId,
    ) {}
}
