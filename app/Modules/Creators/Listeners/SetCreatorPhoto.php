<?php

declare(strict_types=1);

namespace App\Modules\Creators\Listeners;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Creators\Models\Creator;
use App\Modules\Media\Events\ProfileImageReady;

/**
 * D-08 (M4 PR 2d): a profile photo that passed the scan becomes the creator page's photo.
 * An account without a creator page keeps it for later (fan profiles arrive with M5).
 */
final readonly class SetCreatorPhoto
{
    public function __construct(private AuditLog $audit) {}

    public function handle(ProfileImageReady $event): void
    {
        if ($event->purpose !== 'avatar') {
            return;
        }

        $creator = Creator::query()->where('user_id', $event->ownerId)->first();

        if (! $creator instanceof Creator) {
            return;
        }

        $creator->forceFill(['avatar_url' => $event->url])->save();
        $this->audit->record('creator.photo_changed', $event->ownerId, 'creator', $creator->id, ['media' => $event->mediaId]);
    }
}
