<?php

declare(strict_types=1);

namespace App\Modules\TrustSafety\Actions;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Media\Events\MediaNeedsReview;
use App\Modules\Media\Events\MediaQuarantined;
use App\Modules\TrustSafety\Enums\CaseSource;
use App\Modules\TrustSafety\Enums\ReportReason;
use App\Modules\TrustSafety\Models\ModerationCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cases the media scan raises (M4 PR 2a), in the moderation queue's "Hash matches" and
 * "AI flags" tabs:
 *
 * - a child-abuse hash match or an apparent minor: urgent, 1-hour target (plan M8a use
 *   case 29), reason "minor". The file itself is locked in quarantine and is never shown.
 * - an unclear classifier result: a normal case for a person to look.
 * - the same file from another creator (D-28): a normal case, reason "leak".
 *
 * One case per file: a repeated event (a retried job) finds the case already open.
 */
final readonly class OpenMediaCase
{
    public function __construct(private AuditLog $audit) {}

    public function quarantined(MediaQuarantined $event): void
    {
        $this->open(
            $event->ownerId,
            $event->mediaId,
            $event->reason === MediaQuarantined::HASH_MATCH ? CaseSource::HashMatch : CaseSource::AiFlag,
            ReportReason::Minor,
        );
    }

    public function needsReview(MediaNeedsReview $event): void
    {
        $this->open(
            $event->ownerId,
            $event->mediaId,
            CaseSource::AiFlag,
            $event->reason === MediaNeedsReview::DUPLICATE ? ReportReason::Leak : ReportReason::Other,
        );
    }

    private function open(string $userId, string $mediaId, CaseSource $source, ReportReason $reason): void
    {
        DB::transaction(function () use ($userId, $mediaId, $source, $reason): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['moderation-media:'.$mediaId]);

            if (ModerationCase::query()->where('target_media_id', $mediaId)->exists()) {
                return;
            }

            $case = new ModerationCase;
            $case->forceFill([
                'target_user_id' => $userId,
                'target_kind' => ModerationCase::ACCOUNT,
                'target_media_id' => $mediaId,
                'source' => $source,
                'reason' => $reason,
                'urgent' => $reason->isUrgent(),
                'due_at' => $reason->isUrgent() ? CarbonImmutable::now()->addMinutes(FileReport::URGENT_MINUTES) : null,
            ])->save();

            $this->audit->record('case.opened_by_scan', null, 'moderation_case', $case->id, [
                'user' => $userId,
                'media' => $mediaId,
                'source' => $source->value,
                'reason' => $reason->value,
            ]);
        });
    }
}
