<?php

declare(strict_types=1);

namespace App\Modules\Media\Enums;

/**
 * Post media is DRM-protected. Avatars and covers (D-08, M4 PR 2) become public images,
 * and only after their scan passes.
 */
enum MediaPurpose: string
{
    case Post = 'post';
    case Avatar = 'avatar';
    case Cover = 'cover';
}
