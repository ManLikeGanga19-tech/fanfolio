<?php

declare(strict_types=1);

use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaNeedsReview;
use App\Modules\Media\Events\MediaQuarantined;
use App\Modules\Media\Events\MediaScanned;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Support\ReviewPreviews;
use App\Modules\TrustSafety\Actions\DecideCase;
use App\Modules\TrustSafety\Enums\CaseDecision;
use App\Modules\TrustSafety\Exceptions\TrustSafetyException;
use App\Modules\TrustSafety\Filament\Admin\ModerationBoard;
use App\Modules\TrustSafety\Models\ModerationCase;
use App\Modules\TrustSafety\Models\Strike;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\RecordingAuditLog;

// M4 PR 2c, canvas AdminModeration: files the scan sent to review get a blurred preview,
// "Reveal (logged)", and Approve / Remove / Remove + strike. Quarantined files never show.

const MEDIA = 'fanfolio-media';

beforeEach(function (): void {
    $this->audit = RecordingAuditLog::swap();
    $this->storage = fakeMediaStorage();
    Notification::fake();
    Filament::setCurrentPanel('admin');
    $this->creator = anAccount();
});

/** A file in review with its stills stored, and the case the scan opened for it. */
function fileInReview(string $ownerId, string $reason = MediaNeedsReview::CLASSIFIER, int $frames = 2): ModerationCase
{
    $id = strtolower((string) Str::ulid());
    $asset = new MediaAsset;
    $asset->forceFill([
        'id' => $id, 'owner_id' => $ownerId, 'kind' => MediaKind::Image, 'status' => MediaStatus::Review,
        'filename' => 'photo.jpg', 'mime' => 'image/jpeg', 'size_bytes' => 10, 'part_bytes' => 10, 'part_count' => 1,
        'original_key' => MediaAsset::originalKeyFor($id), 'failure' => $reason,
        'scan' => ['review_frames' => $frames, 'classifier' => ['verdict' => 'review', 'minor_bps' => 3_100, 'nudity_bps' => 6_400]],
    ])->save();
    test()->storage->put('fanfolio-ingest', $asset->original_key, 'original bytes');
    test()->storage->put(MEDIA, ReviewPreviews::key($id, 'blurred'), 'blurred jpeg');
    for ($i = 0; $i < $frames; $i++) {
        test()->storage->put(MEDIA, ReviewPreviews::key($id, 'frame-'.$i), 'clear jpeg '.$i);
    }

    event(new MediaNeedsReview($id, $ownerId, $reason));

    return ModerationCase::query()->where('target_media_id', $id)->sole();
}

function still(ModerationCase $case, string $still): TestResponse
{
    return test()->get('/admin/moderation/cases/'.$case->id.'/media/'.$still);
}

it('shows the blurred preview and the signal, and serves only the blurred still before a reveal', function (): void {
    $case = fileInReview($this->creator);
    signedInStaff('moderator');

    Livewire::test(ModerationBoard::class)
        ->set('selected', $case->id)
        ->assertSee('Blurred preview')
        ->assertSee('Reveal (logged)')
        ->assertSee('Classifier unsure · minor 31% · nudity 64%')
        ->assertSee('Approve')
        ->assertSee('Remove + strike')
        ->assertDontSee('Revealed stills');

    still($case, 'blurred')->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertContent('blurred jpeg');
    still($case, 'frame-0')->assertForbidden();
});

it('reveals the clear stills for 10 minutes, and logs who looked', function (): void {
    $case = fileInReview($this->creator);
    signedInStaff('moderator');

    Livewire::test(ModerationBoard::class)
        ->set('selected', $case->id)
        ->callAction('reveal')
        ->assertNotified('Revealed for 10 minutes. Logged.')
        ->assertSee('Revealed for you. Logged in the audit log.');

    expect($this->audit->has('media.revealed', $case->id))->toBeTrue();
    still($case, 'frame-1')->assertOk()->assertContent('clear jpeg 1');
    still($case, 'frame-2')->assertNotFound();

    $this->travel(11)->minutes();
    still($case, 'frame-0')->assertForbidden();
});

it('keeps stills from anyone who is not working the queue, and from closed cases', function (): void {
    $case = fileInReview($this->creator);

    // A fan: the admin panel's guard turns them away before the controller.
    signedInFan();
    expect(still($case, 'blurred')->status())->toBeIn([302, 403]);

    signedInStaff('moderator');
    $case->forceFill(['status' => 'closed'])->save();
    still($case, 'blurred')->assertNotFound();
});

it('never shows a quarantined file: no preview, no stills', function (): void {
    event(new MediaQuarantined('01jmediaquarantined', $this->creator, MediaQuarantined::APPARENT_MINOR));
    $case = ModerationCase::query()->where('target_media_id', '01jmediaquarantined')->sole();
    signedInStaff();

    Livewire::test(ModerationBoard::class)->set('selected', $case->id)->assertDontSee('Blurred preview')->assertDontSee('Reveal (logged)');
    still($case, 'blurred')->assertNotFound();
});

it('approves a file: it goes on to processing and its stills are deleted', function (): void {
    Event::fake([MediaScanned::class]);
    $case = fileInReview($this->creator);
    signedInStaff('moderator');

    Livewire::test(ModerationBoard::class)
        ->set('selected', $case->id)
        ->set('note', 'Adult, consensual, fine')
        ->callAction('approveMedia')
        ->assertNotified('Decided: approve.');

    $asset = MediaAsset::query()->findOrFail($case->target_media_id);
    expect($asset->status)->toBe(MediaStatus::Processing)
        ->and($case->refresh()->decision)->toBe(CaseDecision::ApproveMedia)
        ->and($this->storage->keysIn(MEDIA))->toBe([])
        ->and($this->audit->has('media.review_approved', $asset->id))->toBeTrue();
    Event::assertDispatched(MediaScanned::class, fn (MediaScanned $e): bool => $e->mediaId === $asset->id);
});

it('removes a file, with or without a strike, and tells the creator in Studio', function (bool $strike): void {
    $case = fileInReview($this->creator, MediaNeedsReview::DUPLICATE);
    signedInStaff('moderator');

    Livewire::test(ModerationBoard::class)
        ->set('selected', $case->id)
        ->assertSee("Same file as another creator's upload", false)
        ->set('note', 'Copied from another creator')
        ->set('reason', 'leak')
        ->callAction($strike ? 'removeMediaStrike' : 'removeMedia');

    $asset = MediaAsset::query()->findOrFail($case->target_media_id);
    expect($asset->status)->toBe(MediaStatus::Rejected)
        ->and($asset->failure)->toBe('removed_by_moderator')
        ->and($this->storage->has('fanfolio-ingest', $asset->original_key))->toBeFalse()
        ->and($this->storage->keysIn(MEDIA))->toBe([])
        ->and(Strike::query()->where('user_id', $this->creator)->count())->toBe($strike ? 1 : 0);
})->with(['remove' => false, 'remove + strike' => true]);

it('refuses a file decision once the file is no longer in review', function (): void {
    $case = fileInReview($this->creator);
    MediaAsset::query()->whereKey($case->target_media_id)->update(['status' => MediaStatus::Processing]);
    signedInStaff('moderator');

    Livewire::test(ModerationBoard::class)
        ->set('selected', $case->id)
        ->assertDontSee('Blurred preview');

    expect(fn () => app(DecideCase::class)->handle($case->id, (string) auth()->id(), CaseDecision::RemoveMedia, 'Too late'))
        ->toThrow(TrustSafetyException::class, 'This file is no longer waiting for review.');
});

it('says when there is no picture to review', function (): void {
    $case = fileInReview($this->creator, frames: 0);
    MediaAsset::query()->whereKey($case->target_media_id)->update(['kind' => 'audio']);
    signedInStaff('moderator');

    Livewire::test(ModerationBoard::class)->set('selected', $case->id)->assertSee('Audio file: there is no picture to review.');
});
