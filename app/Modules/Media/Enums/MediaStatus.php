<?php

declare(strict_types=1);

namespace App\Modules\Media\Enums;

/**
 * Spec "Upload to publish": nothing is visible to anyone until it is scanned,
 * transcoded and encrypted (rule 5). Only `ready` media can ever be played.
 */
enum MediaStatus: string
{
    case Uploading = 'uploading';
    case Uploaded = 'uploaded';
    case Scanning = 'scanning';
    case Processing = 'processing';
    case Ready = 'ready';
    case Review = 'review';
    case Quarantined = 'quarantined';
    case Rejected = 'rejected';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Removed = 'removed';

    /** Still moving through the pipeline: the Studio page keeps refreshing. */
    public function inProgress(): bool
    {
        return in_array($this, [self::Uploading, self::Uploaded, self::Scanning, self::Processing], true);
    }
}
