<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Contracts\Data\VerificationResult;

/**
 * D-17 and D-30 (amended by the owner, 1 Dec 2026): a person permanently banned for child
 * abuse never opens a FanFolio account again. Their email, phone and ID document block any
 * future sign-up, sign-in, creator ID check or age check; the IP addresses their account
 * used only flag a new sign-up for review, because many people share one mobile IP.
 * Only keyed hashes are kept.
 */
interface IdentityBlocklist
{
    /** Blocks the account's email, phone and ID documents (its age checks); flags its IPs. */
    public function blockAccount(string $userId, string $reason): void;

    /** Blocks the person in an ID check another module ran (a creator ID check). */
    public function blockVerification(string $providerRef, string $sourceUserId, string $reason): void;

    public function refusesEmail(string $email): bool;

    public function refusesPhone(string $phoneE164): bool;

    /**
     * Whether the person in an ID check is permanently banned. A match is reported
     * (BlockedPersonReturned), so the new account is banned too.
     */
    public function refusesPerson(VerificationResult $result, string $userId): bool;

    /** A sign-up from an address a permanently banned account used: review, never refuse. */
    public function flagsNetwork(string $ip): bool;

    /** Banned for good: the ban can never be lifted. */
    public function isPermanentlyBanned(string $userId): bool;
}
