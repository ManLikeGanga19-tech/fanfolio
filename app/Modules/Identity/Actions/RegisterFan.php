<?php

declare(strict_types=1);

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Identity\Contracts\IdentityBlocklist;
use App\Modules\Identity\Events\UserRegistered;
use App\Modules\Identity\Exceptions\IdentityException;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Sign up step 1. Input shape and uniqueness are validated by the request; this
 * enforces the password rules (SEC-03) and creates the fan account. The phone number
 * is optional and stays unverified (D-12): it is stored encrypted, without the keyed
 * hash, so an unverified number can never block its real owner from adding it.
 * A permanently banned person's email or phone is refused (D-30).
 */
final readonly class RegisterFan
{
    public function __construct(
        private PasswordPolicy $passwords,
        private AuditLog $audit,
        private IdentityBlocklist $blocklist,
    ) {}

    public function handle(string $email, string $username, string $password, ?string $phoneE164 = null): User
    {
        $this->passwords->assertAcceptable($password);
        self::assertNotBlocked($this->blocklist, $email, $phoneE164);

        return DB::transaction(function () use ($email, $username, $password, $phoneE164): User {
            $user = User::query()->create([
                'email' => $email,
                'username' => $username,
                'password' => $password,
            ]);

            if ($phoneE164 !== null) {
                $user->forceFill(['phone_e164' => $phoneE164])->save();
            }

            $this->audit->record('identity.registered', $user->id, 'user', $user->id, ['method' => 'password']);
            UserRegistered::dispatch($user->id);

            return $user;
        });
    }

    /**
     * D-30: a permanently banned person's email or phone never opens an account again.
     * The message says no more than that the details can't be used.
     */
    public static function assertNotBlocked(IdentityBlocklist $blocklist, string $email, ?string $phoneE164): void
    {
        if ($blocklist->refusesEmail($email) || ($phoneE164 !== null && $blocklist->refusesPhone($phoneE164))) {
            throw new IdentityException("We can't create an account with these details.", 'email');
        }
    }
}
