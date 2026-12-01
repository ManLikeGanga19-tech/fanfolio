<?php

declare(strict_types=1);

namespace App\Modules\TrustSafety\Actions;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Identity\Contracts\AccountDirectory;
use App\Modules\Identity\Contracts\AccountRestrictions;
use App\Modules\Identity\Contracts\Data\AccountSummary;
use App\Modules\Identity\Events\BlockedPersonReturned;
use App\Modules\Identity\Events\SignUpFromFlaggedNetwork;
use App\Modules\Media\Events\MediaQuarantined;
use App\Modules\TrustSafety\Enums\CaseSource;
use App\Modules\TrustSafety\Enums\ReportReason;
use App\Modules\TrustSafety\Models\ModerationCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What happens to the account, automatically, when child safety is at stake (D-30):
 *
 * - a known child-abuse hash match: permanent ban at once (the case stays open for the
 *   reporting steps, `[LEGAL TEXT]` until the legal entity is set);
 * - an apparent minor (classifier): suspended while an admin reviews the urgent case;
 *   the admin confirms (permanent ban) or clears it;
 * - a banned person passing an ID check on a new account: permanent ban;
 * - a sign-up from a network a banned account used: a case for a person to look,
 *   never a refusal (D-30 amended).
 */
final readonly class ChildSafetyResponse
{
    /** Long enough for the review; an admin decides well before it ends. */
    public const int REVIEW_SUSPENSION_DAYS = 30;

    public function __construct(
        private PermanentBan $ban,
        private AccountRestrictions $restrictions,
        private AccountDirectory $directory,
        private AuditLog $audit,
    ) {}

    public function quarantined(MediaQuarantined $event): void
    {
        if ($event->reason === MediaQuarantined::HASH_MATCH) {
            $this->ban->handle($event->ownerId, null, PermanentBan::CHILD_SAFETY);

            return;
        }

        $account = $this->directory->find($event->ownerId);

        if ($account instanceof AccountSummary && ! $account->isRestricted()) {
            $this->restrictions->suspend($event->ownerId, CarbonImmutable::now()->addDays(self::REVIEW_SUSPENSION_DAYS));
            $this->audit->record('account.suspended_for_review', null, 'user', $event->ownerId, [
                'reason' => $event->reason,
                'media' => $event->mediaId,
            ]);
        }
    }

    public function returned(BlockedPersonReturned $event): void
    {
        $this->ban->handle($event->userId, null, PermanentBan::RETURNED);
        $this->openCase($event->userId, CaseSource::Blocklist, ReportReason::Minor, urgent: true);
    }

    public function flaggedNetwork(SignUpFromFlaggedNetwork $event): void
    {
        $this->openCase($event->userId, CaseSource::Blocklist, ReportReason::Other, urgent: false);
    }

    private function openCase(string $userId, CaseSource $source, ReportReason $reason, bool $urgent): void
    {
        DB::transaction(function () use ($userId, $source, $reason, $urgent): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['moderation:'.$userId]);

            if (ModerationCase::query()->pending()->where('target_user_id', $userId)->where('source', $source)->exists()) {
                return;
            }

            $case = new ModerationCase;
            $case->forceFill([
                'target_user_id' => $userId,
                'target_kind' => ModerationCase::ACCOUNT,
                'source' => $source,
                'reason' => $reason,
                'urgent' => $urgent,
                'due_at' => $urgent ? CarbonImmutable::now()->addMinutes(FileReport::URGENT_MINUTES) : null,
            ])->save();

            $this->audit->record('case.opened_by_blocklist', null, 'moderation_case', $case->id, [
                'user' => $userId,
                'source' => $source->value,
            ]);
        });
    }
}
