<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A known child-abuse hash matched (`hash_match`) or the classifier found an apparent minor
 * (`apparent_minor`). The file is locked in the quarantine bucket, never processed and
 * never shown to anyone, moderators included (SEC-09). Trust & Safety opens an urgent case;
 * a hash match leads to the permanent ban (D-30).
 */
final readonly class MediaQuarantined implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const string HASH_MATCH = 'hash_match';

    public const string APPARENT_MINOR = 'apparent_minor';

    public function __construct(
        public string $mediaId,
        public string $ownerId,
        public string $reason,
        public ?string $matchRef = null,
    ) {}
}
