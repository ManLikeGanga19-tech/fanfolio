<?php

declare(strict_types=1);

use App\Modules\Creators\Contracts\CreatorEligibility;
use App\Modules\Media\Contracts\AbuseHashMatcher;
use App\Modules\Media\Contracts\ContentClassifier;
use App\Modules\Media\Gateways\Fake\FakeAbuseHashMatcher;
use App\Modules\Media\Gateways\Fake\FakeContentClassifier;
use App\Modules\Media\Storage\ObjectStorage;
use App\Modules\Media\Tests\Support\InMemoryObjectStorage;

/** Object storage for Media tests: nothing leaves the process. */
function fakeMediaStorage(): InMemoryObjectStorage
{
    $storage = new InMemoryObjectStorage;
    app()->instance(ObjectStorage::class, $storage);

    return $storage;
}

/** The fake child-abuse hash matcher the app uses, to register known-safe test hashes. */
function fakeAbuseHashes(): FakeAbuseHashMatcher
{
    $matcher = app(AbuseHashMatcher::class);
    assert($matcher instanceof FakeAbuseHashMatcher);

    return $matcher;
}

/** The fake classifier the app uses, to script a verdict for an object. */
function fakeClassifier(): FakeContentClassifier
{
    $classifier = app(ContentClassifier::class);
    assert($classifier instanceof FakeContentClassifier);

    return $classifier;
}

/**
 * Stands in for the Creators module: `$allowed` decides whether the account may publish.
 *
 * @param  array<string, bool>  $allowed  user id => may publish
 */
function creatorsWhoMayPublish(array $allowed): void
{
    app()->instance(CreatorEligibility::class, new readonly class($allowed) implements CreatorEligibility
    {
        /** @param  array<string, bool>  $allowed */
        public function __construct(private array $allowed) {}

        public function canPublish(string $userId): bool
        {
            return $this->allowed[$userId] ?? false;
        }

        public function canEarn(string $userId): bool
        {
            return $this->canPublish($userId);
        }

        public function canWithdraw(string $userId): bool
        {
            return $this->canPublish($userId);
        }
    });
}
