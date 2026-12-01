<?php

declare(strict_types=1);

use App\Modules\Creators\Contracts\CreatorEligibility;
use App\Modules\Media\Storage\MultipartUploads;
use App\Modules\Media\Tests\Support\InMemoryMultipartUploads;

/** Object storage for Media tests: nothing leaves the process. */
function fakeMediaStorage(): InMemoryMultipartUploads
{
    $storage = new InMemoryMultipartUploads;
    app()->instance(MultipartUploads::class, $storage);

    return $storage;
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
