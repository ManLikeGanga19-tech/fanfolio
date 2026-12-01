<?php

declare(strict_types=1);

namespace App\Modules\TrustSafety\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The account was banned (plan M8a, use case 17). It is already signed out everywhere and
 * cannot sign in. Creators suspends the creator page; later modules stop subscriptions and
 * sales (rule 9).
 *
 * `permanent`: banned for good for child abuse (D-30). The person's email, phone and ID are
 * on the blocklist; Creators adds the ID from its creator checks. `staffId` is null when
 * the system banned the account (a known child-abuse hash match, or a banned person
 * returning).
 */
final readonly class UserBanned implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $userId,
        public ?string $staffId,
        public string $reason,
        public bool $permanent = false,
    ) {}
}
