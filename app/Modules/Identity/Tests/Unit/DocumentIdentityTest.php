<?php

declare(strict_types=1);

use App\Modules\Identity\Contracts\Data\VerificationPurpose;
use App\Modules\Identity\Contracts\Data\VerificationRequest;
use App\Modules\Identity\Contracts\Data\VerificationResult;
use App\Modules\Identity\Contracts\Data\VerificationStatus;
use App\Modules\Identity\Contracts\IdentityVerifier;

// D-17: the person in an ID check, as the document number and date of birth, for the
// keyed hash only. Never stored as such (rule 10).

function resultWith(?string $number, ?string $dob): VerificationResult
{
    return new VerificationResult('ref', VerificationStatus::Passed, true, true, new DateTimeImmutable,
        dateOfBirth: $dob === null ? null : new DateTimeImmutable($dob), documentNumber: $number);
}

it('reads the person from the document number and date of birth, however the number is written', function (): void {
    expect(resultWith('ab-123 456', '1990-04-01')->documentIdentity())->toBe('AB123456|1990-04-01')
        ->and(resultWith('AB123456', '1990-04-01')->documentIdentity())->toBe('AB123456|1990-04-01');
});

it('has no person without both parts', function (?string $number, ?string $dob): void {
    expect(resultWith($number, $dob)->documentIdentity())->toBeNull();
})->with([
    'no number' => [null, '1990-04-01'],
    'no date of birth' => ['AB123456', null],
    'only punctuation' => ['--', '1990-04-01'],
]);

it('gives each fake test person their own document number, or one shared number when configured', function (): void {
    $verifier = app(IdentityVerifier::class);
    $start = fn (string $subject): string => $verifier->startSession(new VerificationRequest($subject, VerificationPurpose::FanAgeCheck, 'http://localhost/return'))->providerRef;

    $a = $verifier->result($start('01jpersona'))->documentNumber;
    $b = $verifier->result($start('01jpersonb'))->documentNumber;
    expect($a)->toStartWith('TEST')->not->toBe($b);

    config(['fanfolio.fake.kyc_document_number' => 'SAMEPERSON']);
    expect($verifier->result($start('01jpersonc'))->documentNumber)->toBe('SAMEPERSON');
});
