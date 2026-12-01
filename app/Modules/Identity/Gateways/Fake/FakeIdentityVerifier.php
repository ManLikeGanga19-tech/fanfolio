<?php

declare(strict_types=1);

namespace App\Modules\Identity\Gateways\Fake;

use App\Modules\Identity\Contracts\Data\DocumentImage;
use App\Modules\Identity\Contracts\Data\DocumentSide;
use App\Modules\Identity\Contracts\Data\VerificationRequest;
use App\Modules\Identity\Contracts\Data\VerificationResult;
use App\Modules\Identity\Contracts\Data\VerificationSession;
use App\Modules\Identity\Contracts\Data\VerificationStatus;
use App\Modules\Identity\Contracts\IdentityVerifier;
use App\Support\DevMode;
use App\Support\Gateways\FakeDriver;
use DateTimeImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Local and test stand-in for the KYC provider.
 *
 * The outcome of each new session is the scripted one (willReturn) or else config
 * fanfolio.fake.kyc_outcome: pass, fail, review, underage or fraud.
 * In development mode (D-14) the session opens a stand-in capture page that accepts
 * any ID photo and any selfie, and lets the developer pick the outcome. Until that page
 * is submitted the result is pending, as a real provider's would be; otherwise it
 * returns straight to the return URL.
 * State lives in the cache so it survives across requests and Octane workers.
 */
final class FakeIdentityVerifier implements FakeDriver, IdentityVerifier
{
    public const array OUTCOMES = ['pass', 'fail', 'review', 'underage', 'fraud'];

    /** A 1x1 transparent PNG standing in for a document image. */
    private const string PLACEHOLDER_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private ?string $scripted = null;

    public function __construct(
        private readonly Cache $cache,
        private readonly Config $config,
    ) {}

    /**
     * Script the outcome of the next session started.
     */
    public function willReturn(string $outcome): self
    {
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new RuntimeException("Unknown fake KYC outcome [{$outcome}].");
        }

        $this->scripted = $outcome;

        return $this;
    }

    public function startSession(VerificationRequest $request): VerificationSession
    {
        $ref = 'fake_kyc_'.Str::ulid()->toBase32();
        $configured = $this->config->get('fanfolio.fake.kyc_outcome', 'pass');
        $outcome = $this->scripted ?? (is_string($configured) ? $configured : 'pass');
        $this->scripted = null;

        $return = $request->returnUrl.(str_contains($request->returnUrl, '?') ? '&' : '?').'ref='.$ref;
        // Who is being checked, so each test person gets their own document number.
        $this->cache->put($this->key($ref).':subject', $request->subjectId, now()->addDay());

        if (DevMode::enabled()) {
            // Nothing captured yet: pending until the stand-in capture page is submitted.
            $this->cache->put($this->key($ref), 'pending', now()->addDay());
            $this->cache->put($this->key($ref).':return', $return, now()->addDay());

            return new VerificationSession($ref, route('fake.kyc.capture', ['ref' => $ref]));
        }

        $this->cache->put($this->key($ref), $outcome, now()->addDay());

        return new VerificationSession($ref, $return);
    }

    /**
     * The stand-in capture page was submitted: record the chosen outcome and give back
     * where the real provider would send the user. Null for an unknown session.
     */
    public function finishCapture(string $providerRef, string $outcome): ?string
    {
        $return = $this->cache->get($this->key($providerRef).':return');

        if (! is_string($return) || ! in_array($outcome, self::OUTCOMES, true)) {
            return null;
        }

        $this->cache->put($this->key($providerRef), $outcome, now()->addDay());

        return $return;
    }

    public function hasCapture(string $providerRef): bool
    {
        return is_string($this->cache->get($this->key($providerRef).':return'));
    }

    public function result(string $providerRef): VerificationResult
    {
        $outcome = $this->cache->get($this->key($providerRef));

        if (! is_string($outcome)) {
            throw new RuntimeException("Unknown fake KYC session [{$providerRef}].");
        }

        $now = new DateTimeImmutable;
        $adultDob = $now->modify('-30 years');
        $document = $this->documentNumber($providerRef);

        return match ($outcome) {
            'pending' => new VerificationResult($providerRef, VerificationStatus::Pending, false, false, $now),
            'pass' => new VerificationResult($providerRef, VerificationStatus::Passed, true, true, $now, $adultDob, 'TEST PERSON', 'national_id', '0000', $now->modify('+5 years'), documentNumber: $document),
            'review' => new VerificationResult($providerRef, VerificationStatus::Review, true, true, $now, $adultDob, 'TEST PERSON', 'national_id', '0000', $now->modify('+5 years'), failureReason: 'name_mismatch', documentNumber: $document),
            'fail' => new VerificationResult($providerRef, VerificationStatus::Failed, false, false, $now, failureReason: 'document_unreadable'),
            'underage' => new VerificationResult($providerRef, VerificationStatus::Failed, true, false, $now, $now->modify('-17 years'), 'TEST PERSON', 'national_id', '0000', failureReason: 'under_18', documentNumber: $document),
            'fraud' => new VerificationResult($providerRef, VerificationStatus::Failed, false, false, $now, suspectedFraud: true, failureReason: 'document_fraud'),
            default => throw new RuntimeException("Unknown fake KYC outcome [{$outcome}]."),
        };
    }

    public function fetchDocumentImage(string $providerRef, DocumentSide $side): DocumentImage
    {
        $this->result($providerRef);

        return new DocumentImage('image/png', base64_decode(self::PLACEHOLDER_PNG, true));
    }

    /**
     * A test document number per person (from the account checked), so a ban in local
     * testing never blocks every later test creator. Config fanfolio.fake.kyc_document_number
     * gives everyone the same one, to test a banned person coming back (D-17, D-30).
     */
    private function documentNumber(string $providerRef): string
    {
        $configured = $this->config->get('fanfolio.fake.kyc_document_number');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $subject = $this->cache->get($this->key($providerRef).':subject');

        return 'TEST'.strtoupper(substr(hash('sha256', is_string($subject) ? $subject : $providerRef), 0, 8));
    }

    private function key(string $ref): string
    {
        return 'fake:kyc:'.$ref;
    }
}
