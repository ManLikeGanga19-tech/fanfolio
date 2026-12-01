<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts\Data;

/**
 * What a moderator sees about a file waiting for review (canvas AdminModeration
 * "Signal"): its kind, how many clear stills there are, and why it is in review.
 * Classifier scores are basis points (0 to 10,000), not floats.
 */
final readonly class ReviewDetails
{
    public function __construct(
        public string $mediaId,
        public string $kind,
        public int $frames,
        public string $reason,
        public ?int $apparentMinorBps = null,
        public ?int $nudityBps = null,
        public bool $copyOfAnotherCreator = false,
    ) {}
}
