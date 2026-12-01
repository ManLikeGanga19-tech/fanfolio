<?php

declare(strict_types=1);

namespace App\Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A new account signed up from an IP address a permanently banned account used (D-30,
 * amended). The sign-up is allowed; Trust & Safety opens a case for a person to look.
 */
final readonly class SignUpFromFlaggedNetwork implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $userId) {}
}
