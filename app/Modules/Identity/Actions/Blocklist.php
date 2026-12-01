<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Identity\Contracts\Data\VerificationResult;
use App\Modules\Identity\Contracts\Data\VerificationStatus;
use App\Modules\Identity\Contracts\IdentityBlocklist;
use App\Modules\Identity\Contracts\IdentityVerifier;
use App\Modules\Identity\Events\BlockedPersonReturned;
use App\Modules\Identity\Models\AgeVerification;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserDevice;
use App\Support\Security\KeyedHash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * D-17 and D-30 (amended): the blocklist of permanently banned people, as keyed hashes
 * only. Email, phone and document block; IPs only flag a sign-up for review.
 */
final readonly class Blocklist implements IdentityBlocklist
{
    public const string BLOCK = 'block';

    public const string REVIEW = 'review';

    public function __construct(
        private KeyedHash $hash,
        private IdentityVerifier $verifier,
        private AuditLog $audit,
    ) {}

    public function blockAccount(string $userId, string $reason): void
    {
        $user = User::query()->find($userId);

        if (! $user instanceof User) {
            return;
        }

        $this->add('email', $this->email($user->email), self::BLOCK, $userId, $reason);

        if (is_string($user->phone_e164) && $user->phone_e164 !== '') {
            $this->add('phone', $this->phone($user->phone_e164), self::BLOCK, $userId, $reason);
        }

        foreach (UserDevice::query()->where('user_id', $userId)->whereNotNull('last_ip')->pluck('last_ip') as $ip) {
            if (is_string($ip)) {
                $this->add('ip', $ip, self::REVIEW, $userId, $reason);
            }
        }

        foreach (AgeVerification::query()->where('user_id', $userId)->where('status', VerificationStatus::Passed)->pluck('provider_ref') as $ref) {
            if (is_string($ref)) {
                $this->blockVerification($ref, $userId, $reason);
            }
        }

        $this->audit->record('identity.blocklisted', null, 'user', $userId, ['reason' => $reason]);
    }

    public function blockVerification(string $providerRef, string $sourceUserId, string $reason): void
    {
        try {
            $person = $this->verifier->result($providerRef)->documentIdentity();
        } catch (Throwable) {
            $person = null;
        }

        if ($person === null) {
            // The provider no longer has the check, or it held no document: email and phone
            // still block. Recorded so staff see the ID block is missing (and can ask the
            // provider), never silently skipped.
            $this->audit->record('identity.blocklist_document_unavailable', null, 'user', $sourceUserId, ['provider_ref' => $providerRef]);

            return;
        }

        $this->add('document', $person, self::BLOCK, $sourceUserId, $reason);
    }

    public function refusesEmail(string $email): bool
    {
        return $this->listed('email', $this->email($email), self::BLOCK) !== null;
    }

    public function refusesPhone(string $phoneE164): bool
    {
        return $this->listed('phone', $this->phone($phoneE164), self::BLOCK) !== null;
    }

    public function refusesPerson(VerificationResult $result, string $userId): bool
    {
        $person = $result->documentIdentity();
        $source = $person === null ? null : $this->listed('document', $person, self::BLOCK);

        if ($source === null) {
            return false;
        }

        $this->audit->record('identity.blocked_person_returned', null, 'user', $userId, ['matched_user' => $source]);
        BlockedPersonReturned::dispatch($userId, $source);

        return true;
    }

    public function flagsNetwork(string $ip): bool
    {
        return $ip !== '' && $this->listed('ip', $ip, self::REVIEW) !== null;
    }

    public function isPermanentlyBanned(string $userId): bool
    {
        return DB::table('blocked_identities')->where('source_user_id', $userId)->exists();
    }

    /** One row per value: the first ban that listed it stays (the table is append-only). */
    private function add(string $kind, string $value, string $action, string $userId, string $reason): void
    {
        DB::table('blocked_identities')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'kind' => $kind,
            'hash' => $this->hash->make('blocklist:'.$kind, $value),
            'action' => $action,
            'source_user_id' => $userId,
            'reason' => substr($reason, 0, 30),
            'created_at' => now(),
        ]);
    }

    /** The banned account a value belongs to, or null. */
    private function listed(string $kind, string $value, string $action): ?string
    {
        $source = DB::table('blocked_identities')
            ->where('kind', $kind)
            ->where('hash', $this->hash->make('blocklist:'.$kind, $value))
            ->where('action', $action)
            ->value('source_user_id');

        return is_string($source) ? $source : null;
    }

    private function email(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function phone(string $phone): string
    {
        return (string) preg_replace('/[^0-9+]/', '', $phone);
    }
}
