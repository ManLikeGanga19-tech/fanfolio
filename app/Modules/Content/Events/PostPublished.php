<?php

declare(strict_types=1);

namespace App\Modules\Content\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** The post is live (spec event). Access is still checked on every playback (rule 7). */
final readonly class PostPublished implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $postId,
        public string $creatorId,
    ) {}
}
