<?php

declare(strict_types=1);

namespace App\Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An ID check on this account matched a permanently banned person (D-17, D-30). The
 * check is refused; Trust & Safety bans this account permanently too.
 */
final readonly class BlockedPersonReturned implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $userId,
        public string $matchedUserId,
    ) {}
}
