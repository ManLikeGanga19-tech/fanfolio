<?php

declare(strict_types=1);

namespace App\Modules\Media\Actions;

use App\Modules\Media\Contracts\Data\LibraryItem;
use App\Modules\Media\Contracts\MediaLibrary;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Models\MediaAsset;

/** `MediaLibrary` for the Content module (M4 PR 4). Read-only. */
final readonly class Library implements MediaLibrary
{
    public function find(array $mediaIds): array
    {
        if ($mediaIds === []) {
            return [];
        }

        $items = [];

        foreach (MediaAsset::query()->whereKey($mediaIds)->where('purpose', MediaPurpose::Post)->get() as $asset) {
            $items[$asset->id] = $this->item($asset);
        }

        return $items;
    }

    public function ownedBy(string $ownerId, int $limit = 200): array
    {
        $items = [];

        foreach (MediaAsset::query()
            ->where('owner_id', $ownerId)
            ->where('purpose', MediaPurpose::Post)
            ->whereIn('status', [MediaStatus::Uploaded, MediaStatus::Scanning, MediaStatus::Processing, MediaStatus::Review, MediaStatus::Ready])
            ->latest('created_at')
            ->limit($limit)
            ->get() as $asset) {
            $items[] = $this->item($asset);
        }

        return $items;
    }

    private function item(MediaAsset $asset): LibraryItem
    {
        return new LibraryItem(
            $asset->id,
            $asset->owner_id,
            $asset->kind->value,
            $asset->status->value,
            $asset->filename,
            $asset->size_bytes,
            $asset->duration_s,
            $asset->processing_stage,
            $asset->processing_percent,
            $asset->created_at,
        );
    }
}
