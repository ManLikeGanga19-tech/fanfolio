<?php

declare(strict_types=1);

namespace App\Modules\Content\Enums;

enum PostStatus: string
{
    case Draft = 'draft';
    /** Waits for its time (or, with none, for its files), then publishes through the gate. */
    case Scheduled = 'scheduled';
    case Published = 'published';
    /** Deleted by its creator or taken down. Never shown again. */
    case Removed = 'removed';
}
