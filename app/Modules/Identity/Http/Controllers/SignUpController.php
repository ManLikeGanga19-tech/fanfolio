<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Actions\CompleteLogin;
use App\Modules\Identity\Actions\RecoveryCodes;
use App\Modules\Identity\Actions\RegisterFan;
use App\Modules\Identity\Actions\RegisterFanWithPasskey;
use App\Modules\Identity\Actions\SendEmailCode;
use App\Modules\Identity\Contracts\IdentityBlocklist;
use App\Modules\Identity\Events\SignUpFromFlaggedNetwork;
use App\Modules\Identity\Exceptions\IdentityException;
use App\Modules\Identity\Http\Requests\PasskeySignUpRequest;
use App\Modules\Identity\Http\Requests\SignUpRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\DeviceLabel;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class SignUpController
{
    use SignsIn;

    /** Session flag: the recovery codes page continues to the email step. */
    public const string CONTINUE_SIGNUP = 'identity.signup_continues';

    /** Session flag: chose "I'm a creator" at sign-up; the email step continues to Become a creator. */
    public const string JOINING_AS_CREATOR = 'identity.signup_as_creator';

    public function show(): View
    {
        return view('identity::auth.signup');
    }

    public function store(SignUpRequest $request, RegisterFan $register, CompleteLogin $complete, SendEmailCode $codes): RedirectResponse
    {
        try {
            $user = $register->handle(
                $request->string('email')->toString(),
                $request->string('username')->toString(),
                $request->string('password')->toString(),
                $this->phone($request),
            );
        } catch (IdentityException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }

        $this->signIn($request, $user, 'signup', $complete);
        $this->rememberJoiningAs($request);
        $this->sendFirstCode($user, $codes);
        $this->reviewIfFlaggedNetwork($request, $user);

        return redirect()->route('signup.email');
    }

    /**
     * D-30 (amended): an address a permanently banned account used never refuses a
     * sign-up (many people share one mobile IP); it asks a person to look.
     */
    private function reviewIfFlaggedNetwork(Request $request, User $user): void
    {
        if (app(IdentityBlocklist::class)->flagsNetwork((string) $request->ip())) {
            SignUpFromFlaggedNetwork::dispatch($user->id);
        }
    }

    /**
     * "Continue with a passkey", step one: check the account fields, then ask the
     * device to make a passkey.
     */
    public function passkeyOptions(PasskeySignUpRequest $request, RegisterFanWithPasskey $register): Responsable
    {
        $this->rememberJoiningAs($request);

        try {
            return $register->options(
                $request->session(),
                $request->string('email')->toString(),
                $request->string('username')->toString(),
                $this->phone($request),
            );
        } catch (IdentityException $e) {
            throw ValidationException::withMessages([$e->field => $e->getMessage()]);
        }
    }

    private function rememberJoiningAs(Request $request): void
    {
        if ($request->input('joining_as') === 'creator') {
            $request->session()->put(self::JOINING_AS_CREATOR, true);
        } else {
            $request->session()->forget(self::JOINING_AS_CREATOR);
        }
    }

    /** The optional phone number, already normalised by the request (null when left empty). */
    private function phone(Request $request): ?string
    {
        $phone = $request->input('phone');

        return is_string($phone) && $phone !== '' ? $phone : null;
    }

    /**
     * Step two: the device returns the new passkey. The account is created, signed in,
     * and shown its recovery codes before the email step, since it has no password.
     */
    public function storePasskey(Request $request, RegisterFanWithPasskey $register, RecoveryCodes $recoveryCodes, CompleteLogin $complete, SendEmailCode $emailCodes): JsonResponse
    {
        /** @var array<string, mixed> $attestation */
        $attestation = $request->validate([
            'id' => ['required', 'string'],
            'rawId' => ['required', 'string'],
            'response' => ['required', 'array'],
            'response.clientDataJSON' => ['required', 'string'],
            'response.attestationObject' => ['required', 'string'],
            'type' => ['required', 'string'],
        ]);

        try {
            $user = $register->complete($request->session(), $attestation, DeviceLabel::fromUserAgent($request->userAgent()));
        } catch (IdentityException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $codes = $recoveryCodes->issue($user);

        // A brand-new account has no other devices, so this always signs in.
        $this->signIn($request, $user, 'signup_passkey', $complete);
        $this->sendFirstCode($user, $emailCodes);
        $this->reviewIfFlaggedNetwork($request, $user);

        $request->session()->flash('recovery_codes', $codes);
        $request->session()->put(self::CONTINUE_SIGNUP, true);

        return response()->json(['redirect' => route('account.security.recovery-codes')]);
    }

    /** Step 2's code goes out with the sign-up, so it is waiting when the page opens. */
    private function sendFirstCode(User $user, SendEmailCode $codes): void
    {
        try {
            $codes->handle($user);
        } catch (IdentityException) {
            // Already verified or sent moments ago: the step 2 page offers a resend.
        }
    }
}
