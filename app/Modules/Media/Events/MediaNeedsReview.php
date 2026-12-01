<?php

declare(strict_types=1);

namespace App\Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A person must look before the file goes further: the classifier was unsure
 * (`classifier`), or the same file is already on FanFolio from another creator
 * (`duplicate`, D-28). Trust & Safety opens a moderation case.
 */
final readonly class MediaNeedsReview implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const string CLASSIFIER = 'classifier';

    public const string DUPLICATE = 'duplicate';

    public function __construct(
        public string $mediaId,
        public string $ownerId,
        public string $reason,
    ) {}
}
