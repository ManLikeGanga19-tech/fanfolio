<?php

declare(strict_types=1);

use App\Modules\Media\Events\MediaNeedsReview;
use App\Modules\Media\Events\MediaQuarantined;
use App\Modules\TrustSafety\Models\ModerationCase;
use Tests\Support\RecordingAuditLog;

// M4 PR 2a: the cases the media scan raises (plan M8a use case 29: anything that may
// involve a minor is urgent). Media's ScanTest covers when these events fire.

beforeEach(function (): void {
    $this->audit = RecordingAuditLog::swap();
    $this->owner = anAccount();
});

it('opens an urgent case for a child-abuse hash match, in the hash matches tab', function (): void {
    event(new MediaQuarantined('01jmediahash', $this->owner, MediaQuarantined::HASH_MATCH, 'fake_match_abc'));

    $case = ModerationCase::query()->where('target_media_id', '01jmediahash')->sole();
    expect($case->target_user_id)->toBe($this->owner)
        ->and($case->target_kind)->toBe(ModerationCase::ACCOUNT)
        ->and($case->source->value)->toBe('hash_match')
        ->and($case->reason->value)->toBe('minor')
        ->and($case->urgent)->toBeTrue()
        ->and($case->due_at?->diffInMinutes(now(), true))->toBeGreaterThan(59)
        ->and($case->isPending())->toBeTrue()
        ->and($this->audit->has('case.opened_by_scan', $case->id))->toBeTrue();
});

it('opens an urgent AI-flag case for an apparent minor', function (): void {
    event(new MediaQuarantined('01jmediaminor', $this->owner, MediaQuarantined::APPARENT_MINOR));

    $case = ModerationCase::query()->where('target_media_id', '01jmediaminor')->sole();
    expect($case->source->value)->toBe('ai_flag')->and($case->reason->value)->toBe('minor')->and($case->urgent)->toBeTrue();
});

it('opens a normal case for an unclear file and for another creator\'s copy (D-28)', function (): void {
    event(new MediaNeedsReview('01jmediaunsure', $this->owner, MediaNeedsReview::CLASSIFIER));
    event(new MediaNeedsReview('01jmediacopy', $this->owner, MediaNeedsReview::DUPLICATE));

    $unsure = ModerationCase::query()->where('target_media_id', '01jmediaunsure')->sole();
    $copy = ModerationCase::query()->where('target_media_id', '01jmediacopy')->sole();

    expect($unsure->source->value)->toBe('ai_flag')->and($unsure->reason->value)->toBe('other')->and($unsure->urgent)->toBeFalse()->and($unsure->due_at)->toBeNull()
        ->and($copy->reason->value)->toBe('leak')->and($copy->urgent)->toBeFalse();
});

it('keeps one case per file when an event is repeated', function (): void {
    event(new MediaQuarantined('01jmediatwice', $this->owner, MediaQuarantined::HASH_MATCH));
    event(new MediaQuarantined('01jmediatwice', $this->owner, MediaQuarantined::HASH_MATCH));

    expect(ModerationCase::query()->where('target_media_id', '01jmediatwice')->count())->toBe(1);
});
