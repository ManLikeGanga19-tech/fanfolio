<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts\Data;

use DateTimeImmutable;
use SensitiveParameter;

/**
 * The provider's verdict. Personal fields (date of birth, legal name, document number)
 * must be stored only in encrypted columns and never sent to other users (SEC-10, SEC-22).
 *
 * The full document number is never stored at all (rule 10): it exists only in memory, to
 * compute the D-17 keyed hash that keeps a permanently banned person from returning.
 */
final readonly class VerificationResult
{
    public function __construct(
        public string $providerRef,
        public VerificationStatus $status,
        public bool $livenessPassed,
        public bool $ageOver18,
        public DateTimeImmutable $checkedAt,
        public ?DateTimeImmutable $dateOfBirth = null,
        public ?string $legalName = null,
        public ?string $documentType = null,
        public ?string $documentLast4 = null,
        public ?DateTimeImmutable $documentExpiresAt = null,
        public bool $suspectedFraud = false,
        public ?string $failureReason = null,
        #[SensitiveParameter] public ?string $documentNumber = null,
    ) {}

    /** The document number and date of birth, for the D-17 hash; null without both. */
    public function documentIdentity(): ?string
    {
        if ($this->documentNumber === null || ! $this->dateOfBirth instanceof DateTimeImmutable) {
            return null;
        }

        $number = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $this->documentNumber));

        return $number === '' ? null : $number.'|'.$this->dateOfBirth->format('Y-m-d');
    }

    public function isApprovedAdult(): bool
    {
        return $this->status === VerificationStatus::Passed && $this->ageOver18 && $this->livenessPassed;
    }
}
