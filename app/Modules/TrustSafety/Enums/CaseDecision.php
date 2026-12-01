<?php

declare(strict_types=1);

namespace App\Modules\TrustSafety\Enums;

/**
 * Plan M8a use case 27: what a moderator or admin decides on an account case. Content
 * decisions on the canvas (approve, remove, remove + strike, escalate & report) arrive
 * with posts in M4.
 */
enum CaseDecision: string
{
    case NoAction = 'no_action';
    case Warn = 'warn';
    case Strike = 'strike';
    case Suspend = 'suspend';
    case Escalate = 'escalate';
    /** D-30: child abuse confirmed. Admins only; never lifted. */
    case PermanentBan = 'permanent_ban';
    /** M4 PR 2c, canvas AdminModeration: a file in review is fine after all. */
    case ApproveMedia = 'approve_media';
    /** The file is not allowed on FanFolio: rejected and deleted. */
    case RemoveMedia = 'remove_media';
    case RemoveMediaStrike = 'remove_media_strike';

    public function label(): string
    {
        return match ($this) {
            self::NoAction => 'No action',
            self::Warn => 'Warn',
            self::Strike => 'Strike',
            self::Suspend => 'Suspend',
            self::Escalate => 'Escalate to admin',
            self::PermanentBan => 'Permanent ban (child safety)',
            self::ApproveMedia => 'Approve',
            self::RemoveMedia => 'Remove',
            self::RemoveMediaStrike => 'Remove + strike',
        };
    }

    /** Decisions that act on the account need a reason category the user is told. */
    public function needsReason(): bool
    {
        return in_array($this, [self::Warn, self::Strike, self::Suspend, self::RemoveMediaStrike], true);
    }

    /** Decisions on the file a media-scan case is about. */
    public function isAboutMedia(): bool
    {
        return in_array($this, [self::ApproveMedia, self::RemoveMedia, self::RemoveMediaStrike], true);
    }
}
