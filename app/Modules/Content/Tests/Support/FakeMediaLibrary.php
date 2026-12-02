<?php

declare(strict_types=1);

namespace App\Modules\Content\Tests\Support;

use App\Modules\Media\Contracts\Data\LibraryItem;
use App\Modules\Media\Contracts\MediaLibrary;
use Carbon\CarbonImmutable;

/** Stands in for the Media module in Content tests: files and their pipeline status. */
final class FakeMediaLibrary implements MediaLibrary
{
    /** @var array<string, LibraryItem> */
    private array $items = [];

    public function add(string $id, string $ownerId, string $status = 'ready', string $kind = 'video'): self
    {
        $this->items[$id] = new LibraryItem($id, $ownerId, $kind, $status, $id.'.mp4', 1000, 30, null, null, CarbonImmutable::now());

        return $this;
    }

    public function find(array $mediaIds): array
    {
        return array_intersect_key($this->items, array_flip($mediaIds));
    }

    public function ownedBy(string $ownerId, int $limit = 200): array
    {
        return array_values(array_filter($this->items, static fn (LibraryItem $item): bool => $item->ownerId === $ownerId));
    }
}
