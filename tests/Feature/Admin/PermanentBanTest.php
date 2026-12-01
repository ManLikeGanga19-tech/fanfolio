<?php

declare(strict_types=1);

use App\Modules\Creators\Enums\KycStatus;
use App\Modules\Creators\Models\Creator;
use App\Modules\Identity\Actions\AgeVerifications;
use App\Modules\Identity\Contracts\Data\VerificationMethod;
use App\Modules\Identity\Contracts\Data\VerificationStatus;
use App\Modules\Identity\Contracts\IdentityBlocklist;
use App\Modules\Identity\Enums\AccountStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserDevice;
use App\Modules\Media\Events\MediaQuarantined;
use App\Modules\TrustSafety\Actions\DecideCase;
use App\Modules\TrustSafety\Actions\LiftRestriction;
use App\Modules\TrustSafety\Actions\PermanentBan;
use App\Modules\TrustSafety\Enums\CaseDecision;
use App\Modules\TrustSafety\Enums\CaseSource;
use App\Modules\TrustSafety\Events\UserBanned;
use App\Modules\TrustSafety\Exceptions\TrustSafetyException;
use App\Modules\TrustSafety\Filament\Admin\ModerationBoard;
use App\Modules\TrustSafety\Filament\Admin\UsersBoard;
use App\Modules\TrustSafety\Models\ModerationCase;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\RecordingAuditLog;

// M4 PR 2b, decisions D-17 and D-30 (amended by the owner, 1 Dec 2026): any child abuse is
// a permanent ban; the person's email, phone and ID can never open an account again; the
// IPs their account used only flag a new sign-up for review.

beforeEach(function (): void {
    $this->audit = RecordingAuditLog::swap();
    Notification::fake();
    Filament::setCurrentPanel('admin');
    // Every fake ID check is the same person, so a banned person can come back.
    config(['fanfolio.fake.kyc_document_number' => 'TESTPERSON01']);
});

/** An account that passed the fan age check and signed in from an address. */
function bannedLater(string $email = 'gone@example.test', string $ip = '203.0.113.7'): User
{
    $user = User::factory()->create(['email' => $email]);
    $user->forceFill(['phone_e164' => '+254700000111'])->save();
    UserDevice::query()->forceCreate([
        'user_id' => $user->id,
        'device_fingerprint_hash' => str_repeat('a', 64),
        'label' => 'Chrome on Windows',
        'last_ip' => $ip,
        'last_seen_at' => now(),
    ]);
    passAgeCheck($user);

    return $user;
}

function passAgeCheck(User $user): VerificationStatus
{
    $checks = app(AgeVerifications::class);
    parse_str((string) parse_url($checks->start($user, VerificationMethod::Document, url('/signup/age/return')), PHP_URL_QUERY), $query);

    return $checks->complete($user->refresh(), (string) ($query['ref'] ?? ''));
}

function signUp(string $email, ?string $phone = null, string $ip = '198.51.100.20'): TestResponse
{
    auth()->logout();

    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->post('/signup', [
        'email' => $email,
        'username' => 'new_'.substr(md5($email.$ip), 0, 8),
        'password' => 'signup-password-for-tests-only',
        'password_confirmation' => 'signup-password-for-tests-only',
        'phone' => $phone,
        'adult_and_terms' => '1',
    ]);
}

it('bans the uploader of a known child-abuse hash match for good, at once', function (): void {
    Event::fake([UserBanned::class]);
    $user = bannedLater();

    event(new MediaQuarantined('01jmediahash', $user->id, MediaQuarantined::HASH_MATCH, 'fake_match_1'));

    expect($user->refresh()->status)->toBe(AccountStatus::Banned)
        ->and(app(IdentityBlocklist::class)->isPermanentlyBanned($user->id))->toBeTrue()
        ->and($this->audit->has('account.banned_permanently', $user->id))->toBeTrue();
    Event::assertDispatched(UserBanned::class, fn (UserBanned $e): bool => $e->userId === $user->id && $e->permanent && $e->staffId === null);
});

it('keeps only keyed hashes, and the blocklist can never be edited or emptied', function (): void {
    $user = bannedLater('keep.out@example.test');
    app(PermanentBan::class)->handle($user->id, null, PermanentBan::CHILD_SAFETY);

    $rows = DB::table('blocked_identities')->where('source_user_id', $user->id)->get();
    expect($rows->pluck('kind')->sort()->values()->all())->toBe(['document', 'email', 'ip', 'phone'])
        ->and($rows->firstWhere('kind', 'ip')->action)->toBe('review')
        ->and($rows->firstWhere('kind', 'email')->action)->toBe('block')
        ->and(json_encode($rows))->not->toContain('keep.out')->not->toContain('700000111')->not->toContain('203.0.113.7')->not->toContain('TESTPERSON01');

    expect(fn () => DB::table('blocked_identities')->update(['action' => 'review']))->toThrow(QueryException::class);
    expect(fn () => DB::table('blocked_identities')->delete())->toThrow(QueryException::class);
});

it("refuses a sign-up with a banned person's email or phone, without saying why", function (): void {
    $user = bannedLater('banned.person@example.test');
    app(PermanentBan::class)->handle($user->id, null, PermanentBan::CHILD_SAFETY);
    // The old account's email no longer holds the address (changed, or deleted on request:
    // SEC-18); the blocklist still refuses it.
    $user->forceFill(['email' => 'erased-'.$user->id.'@example.invalid'])->save();

    signUp('BANNED.Person@example.test')->assertSessionHasErrors(['email' => "We can't create an account with these details."]);
    signUp('fresh.start@example.test', '+254700000111')->assertSessionHasErrors(['email' => "We can't create an account with these details."]);
    expect(User::query()->where('email', 'fresh.start@example.test')->exists())->toBeFalse();

    signUp('someone.else@example.test')->assertRedirect(route('signup.email'));
});

it('lets a sign-up from a banned account\'s network through, and asks a person to look (D-30 amended)', function (): void {
    $user = bannedLater(ip: '203.0.113.7');
    app(PermanentBan::class)->handle($user->id, null, PermanentBan::CHILD_SAFETY);

    signUp('neighbour@example.test', ip: '203.0.113.7')->assertRedirect(route('signup.email'));

    $neighbour = User::query()->where('email', 'neighbour@example.test')->sole();
    expect($neighbour->status)->toBe(AccountStatus::Active);
    $case = ModerationCase::query()->where('target_user_id', $neighbour->id)->sole();
    expect($case->source)->toBe(CaseSource::Blocklist)->and($case->urgent)->toBeFalse();

    signUp('elsewhere@example.test', ip: '198.51.100.99')->assertRedirect(route('signup.email'));
    expect(ModerationCase::query()->where('source', CaseSource::Blocklist)->count())->toBe(1);
});

it('fails the age check of a banned person on a new account, and bans that account too', function (): void {
    $first = bannedLater('first@example.test');
    app(PermanentBan::class)->handle($first->id, null, PermanentBan::CHILD_SAFETY);

    $again = User::factory()->create(['email' => 'second.try@example.test']);
    expect(passAgeCheck($again))->toBe(VerificationStatus::Failed);

    expect($again->refresh()->status)->toBe(AccountStatus::Banned)
        ->and($again->age_verified_at)->toBeNull()
        ->and(app(IdentityBlocklist::class)->isPermanentlyBanned($again->id))->toBeTrue()
        ->and(ModerationCase::query()->where('target_user_id', $again->id)->where('source', CaseSource::Blocklist)->sole()->urgent)->toBeTrue();
});

it("refuses a banned creator's ID at a new creator ID check, and blocks the creator's own ID check", function (): void {
    // The banned person had only passed a creator ID check, not a fan age check.
    $old = signedInFanWithMfa();
    $oldCreator = Creator::factory()->create(['user_id' => $old->id]);
    $this->get((string) $this->post('/creator/kyc', ['device' => 'phone'])->headers->get('Location'));
    expect($oldCreator->refresh()->kyc_status)->toBe(KycStatus::Review);

    app(PermanentBan::class)->handle($old->id, null, PermanentBan::CHILD_SAFETY);
    expect(DB::table('blocked_identities')->where('source_user_id', $old->id)->where('kind', 'document')->exists())->toBeTrue();

    $new = signedInFanWithMfa();
    $creator = Creator::factory()->create(['user_id' => $new->id]);
    $this->get((string) $this->post('/creator/kyc', ['device' => 'phone'])->headers->get('Location'));

    expect($creator->refresh()->kyc_status)->toBe(KycStatus::Rejected)
        ->and($new->refresh()->status)->toBe(AccountStatus::Banned);
});

it('suspends the uploader of an apparent minor until an admin decides', function (): void {
    $user = bannedLater();

    event(new MediaQuarantined('01jmediaminor', $user->id, MediaQuarantined::APPARENT_MINOR));

    expect($user->refresh()->status)->toBe(AccountStatus::Suspended)
        ->and($user->suspended_until?->isAfter(now()->addDays(29)))->toBeTrue()
        ->and(app(IdentityBlocklist::class)->isPermanentlyBanned($user->id))->toBeFalse()
        ->and($this->audit->has('account.suspended_for_review', $user->id))->toBeTrue();
});

it('lets an admin, not a moderator, confirm child abuse with a permanent ban from the case', function (): void {
    $user = bannedLater();
    event(new MediaQuarantined('01jmediaminor', $user->id, MediaQuarantined::APPARENT_MINOR));
    $case = ModerationCase::query()->where('target_media_id', '01jmediaminor')->sole();

    $moderator = signedInStaff('moderator');
    Livewire::test(ModerationBoard::class)->set('selected', $case->id)->assertDontSee('Permanent ban (child safety)');
    expect(fn () => app(DecideCase::class)->handle($case->id, $moderator->id, CaseDecision::PermanentBan, 'Confirmed'))
        ->toThrow(TrustSafetyException::class);

    signedInStaff();
    Livewire::test(ModerationBoard::class)
        ->set('selected', $case->id)
        ->assertSee('Permanent ban (child safety)')
        ->set('note', 'Confirmed on review')
        ->callAction('permanentBan')
        ->assertNotified('Decided: permanent ban (child safety).');

    expect($user->refresh()->status)->toBe(AccountStatus::Banned)
        ->and(app(IdentityBlocklist::class)->isPermanentlyBanned($user->id))->toBeTrue()
        ->and($case->refresh()->decision)->toBe(CaseDecision::PermanentBan);
});

it('never lifts a permanent ban', function (): void {
    $user = bannedLater();
    app(PermanentBan::class)->handle($user->id, null, PermanentBan::CHILD_SAFETY);
    $admin = signedInStaff();

    expect(fn () => app(LiftRestriction::class)->handle($user->id, $admin->id, 'Appeal'))
        ->toThrow(TrustSafetyException::class, 'This ban is permanent (child safety) and can never be lifted.');
    expect($user->refresh()->status)->toBe(AccountStatus::Banned);
});

it('bans each person once, and only admins can ban by hand', function (): void {
    Event::fake([UserBanned::class]);
    $user = bannedLater();
    $moderator = signedInStaff('moderator');

    expect(fn () => app(PermanentBan::class)->handle($user->id, $moderator->id, PermanentBan::CHILD_SAFETY))
        ->toThrow(TrustSafetyException::class, 'Only an admin can ban an account.');

    $admin = signedInStaff();
    expect(fn () => app(PermanentBan::class)->handle($admin->id, $admin->id, PermanentBan::CHILD_SAFETY))
        ->toThrow(TrustSafetyException::class);

    app(PermanentBan::class)->handle($user->id, $admin->id, PermanentBan::CHILD_SAFETY, 'Confirmed');
    app(PermanentBan::class)->handle($user->id, null, PermanentBan::CHILD_SAFETY);

    Event::assertDispatchedTimes(UserBanned::class, 1);
});

it('offers only closing the case once the account is banned for good, with the reporting placeholder', function (): void {
    $user = bannedLater();
    event(new MediaQuarantined('01jmediahash2', $user->id, MediaQuarantined::HASH_MATCH));
    $case = ModerationCase::query()->where('target_media_id', '01jmediahash2')->sole();
    signedInStaff();

    Livewire::test(ModerationBoard::class)
        ->set('selected', $case->id)
        ->assertSee('This account is permanently banned (child safety).')
        ->assertSee('Reporting to the authorities: [LEGAL TEXT]')
        ->assertSee('No action')
        ->assertDontSee('Permanent ban (child safety)')
        ->assertDontSee('Suspend 1 day')
        ->set('note', 'Reported per [LEGAL TEXT]; nothing more to do')
        ->callAction('dismiss')
        ->assertNotified('Decided: no action.');

    expect($case->refresh()->isPending())->toBeFalse();
});

it('shows a permanently banned account on Users & bans with no decisions left to make', function (): void {
    $user = bannedLater();
    app(PermanentBan::class)->handle($user->id, null, PermanentBan::CHILD_SAFETY);
    signedInStaff();

    Livewire::test(UsersBoard::class)
        ->set('selected', $user->id)
        ->assertSee('Permanently banned (child safety).')
        ->assertSee('This ban can never be lifted.')
        ->assertDontSee('Lift restriction');
});

it('records when an ID document could not be added to the blocklist, instead of skipping it silently', function (): void {
    app(IdentityBlocklist::class)->blockVerification('fake_kyc_UNKNOWNREF', '01jbanneduser', PermanentBan::CHILD_SAFETY);

    expect($this->audit->has('identity.blocklist_document_unavailable', '01jbanneduser'))->toBeTrue()
        ->and(DB::table('blocked_identities')->count())->toBe(0);
});
