<?php

declare(strict_types=1);

namespace App\Modules\Content\Enums;

/** Canvas StudioUpload "Who can see it". */
enum PostVisibility: string
{
    /** Free teaser: a blurred preview for non-subscribers. */
    case Free = 'free';
    /** Included in the monthly subscription. */
    case Subscribers = 'subscribers';
    /** Everyone pays to unlock. */
    case Ppv = 'ppv';

    public function label(): string
    {
        return match ($this) {
            self::Free => 'Free teaser',
            self::Subscribers => 'Subscribers only',
            self::Ppv => 'Pay-per-view',
        };
    }
}
