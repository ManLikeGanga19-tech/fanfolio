<?php

declare(strict_types=1);

namespace App\Modules\Creators\Listeners;

use App\Modules\Creators\Models\Creator;
use App\Modules\Creators\Models\CreatorKyc;
use App\Modules\Identity\Contracts\IdentityBlocklist;
use App\Modules\TrustSafety\Events\UserBanned;

/**
 * D-17, D-30: when an account is banned for good, the ID documents from its creator ID
 * checks join the blocklist, so the person can never pass an ID check again. Only the
 * provider references are kept here; Identity asks the provider and keeps a keyed hash.
 */
final readonly class BlocklistBannedCreator
{
    public function __construct(private IdentityBlocklist $blocklist) {}

    public function handle(UserBanned $event): void
    {
        if (! $event->permanent) {
            return;
        }

        $creator = Creator::query()->where('user_id', $event->userId)->first();

        if (! $creator instanceof Creator) {
            return;
        }

        $creator->kycChecks()->each(function (CreatorKyc $check) use ($event): void {
            $this->blocklist->blockVerification($check->provider_ref, $event->userId, $event->reason);
        });
    }
}
