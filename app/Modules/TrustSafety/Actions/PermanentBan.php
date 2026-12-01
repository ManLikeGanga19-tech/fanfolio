<?php

declare(strict_types=1);

namespace App\Modules\TrustSafety\Actions;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Identity\Contracts\AccountRestrictions;
use App\Modules\Identity\Contracts\Accounts;
use App\Modules\Identity\Contracts\IdentityBlocklist;
use App\Modules\Identity\Contracts\StaffAbility;
use App\Modules\TrustSafety\Contracts\RestrictionReason;
use App\Modules\TrustSafety\Events\UserBanned;
use App\Modules\TrustSafety\Exceptions\TrustSafetyException;
use App\Modules\TrustSafety\Notifications\AccountDecision;

/**
 * D-30 (owner, 1 Dec 2026, amended): any child abuse is a permanent ban. The account is
 * banned and signed out everywhere, and the person joins the blocklist (email, phone, ID
 * document), so they can never open a FanFolio account again. The ban is never lifted.
 *
 * Banned by the system for a known child-abuse hash match and for a banned person coming
 * back; by an admin (D-18) when a review confirms child abuse.
 */
final readonly class PermanentBan
{
    public const string CHILD_SAFETY = 'child_safety';

    public const string RETURNED = 'banned_person_returned';

    public function __construct(
        private Accounts $accounts,
        private AccountRestrictions $restrictions,
        private IdentityBlocklist $blocklist,
        private AuditLog $audit,
    ) {}

    /** Without a staff id, the system bans (a hash match or a returning banned person). */
    public function handle(string $userId, ?string $staffId, string $reason, string $note = ''): void
    {
        if ($staffId !== null) {
            if (! $this->accounts->can($staffId, StaffAbility::BanUser)) {
                throw new TrustSafetyException('Only an admin can ban an account.', 'staff');
            }

            if ($staffId === $userId) {
                throw new TrustSafetyException('You cannot act on your own account.', 'user');
            }
        }

        if ($this->blocklist->isPermanentlyBanned($userId)) {
            return;
        }

        $this->restrictions->ban($userId);
        $this->blocklist->blockAccount($userId, $reason);

        $this->audit->record('account.banned_permanently', $staffId, 'user', $userId, [
            'reason' => $reason,
            'note' => trim($note) === '' ? null : trim($note),
        ]);

        UserBanned::dispatch($userId, $staffId, $reason, true);
        $this->accounts->notify($userId, new AccountDecision(AccountDecision::BANNED, RestrictionReason::MinorSafety));
    }
}
