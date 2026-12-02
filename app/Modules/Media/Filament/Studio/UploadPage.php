<?php

declare(strict_types=1);

namespace App\Modules\Media\Filament\Studio;

use App\Modules\Media\Actions\Uploads;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Exceptions\UploadRefused;
use App\Modules\Media\Models\MediaAsset;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * Canvas StudioUpload (M4 PR 1): the drop zone and each file's progress. Files go from
 * the browser straight to the private ingest bucket (resources/js/studio-upload.js); the
 * caption, who can see it, people in the post and Publish arrive with posts (M4 PR 4).
 */
final class UploadPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUpTray;

    protected static ?string $navigationLabel = 'Upload & schedule';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'New post';

    protected static ?string $slug = 'upload';

    protected string $view = 'media::studio.upload';

    /** An upload this recent is still being sent by the browser that started it. */
    public const int LIVE_SECONDS = 120;

    /** The post form beside the drop zone edits a post when the library links here with ?post=. */
    #[Url(as: 'post')]
    public ?string $editing = null;

    public function getTitle(): string
    {
        return $this->editing === null ? 'New post' : 'Edit post';
    }

    public function getSubheading(): string
    {
        return 'Media is scanned, encrypted and watermarked before anyone can see it.';
    }

    /**
     * The creator's files on their way through the pipeline, newest first. Uploads the
     * browser is still sending are drawn by the script, not here.
     *
     * @return Collection<int, MediaAsset>
     */
    public function files(): Collection
    {
        return MediaAsset::query()
            ->where('owner_id', $this->ownerId())
            // Profile photos and covers (D-08) are not post media.
            ->where('purpose', MediaPurpose::Post)
            ->where('status', '!=', MediaStatus::Cancelled)
            // A removed file shows only when it was a copy of one already uploaded (D-28).
            ->where(static function ($query): void {
                $query->where('status', '!=', MediaStatus::Removed)->orWhere('failure', 'duplicate');
            })
            ->where(static function ($query): void {
                $query->where('status', '!=', MediaStatus::Uploading)
                    ->orWhere('updated_at', '<', now()->subSeconds(self::LIVE_SECONDS));
            })
            ->latest('created_at')
            ->limit(20)
            ->get();
    }

    /** Keep refreshing while something is still moving through the pipeline. */
    public function shouldPoll(): bool
    {
        return $this->files()->contains(static fn (MediaAsset $asset): bool => $asset->status->inProgress());
    }

    /** The script finished an upload: show it in the list. */
    #[On('media-upload-finished')]
    public function refreshFiles(): void {}

    public function remove(string $mediaId, Uploads $uploads): void
    {
        try {
            $uploads->cancel($this->ownerId(), $mediaId);
        } catch (UploadRefused $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /** @return array<string, mixed> settings the upload script reads */
    public function uploadSettings(): array
    {
        $limits = [];

        foreach (MediaKind::cases() as $kind) {
            $limits[$kind->value] = ['bytes' => $kind->maxBytes(), 'label' => $kind->label(), 'size' => UploadRefused::size($kind->maxBytes())];
        }

        $types = [];

        foreach (MediaKind::cases() as $kind) {
            $map = config('fanfolio.media.types.'.$kind->value);

            foreach (is_array($map) ? array_keys($map) : [] as $extension) {
                $types[(string) $extension] = $kind->value;
            }
        }

        return [
            'start' => route('media.uploads.store'),
            'base' => url(config()->string('fanfolio.studio.path').'/uploads'),
            'types' => $types,
            'limits' => $limits,
            'partsPerRequest' => config()->integer('fanfolio.media.upload_parts_per_request'),
            'maxAtOnce' => config()->integer('fanfolio.media.limits.files_per_post'),
        ];
    }

    public static function sizeLabel(int $bytes): string
    {
        $units = ['bytes', 'KB', 'MB', 'GB'];
        $unit = 0;
        $divisor = 1;

        while ($unit < 3 && $bytes >= $divisor * 1024) {
            $divisor *= 1024;
            $unit++;
        }

        // Rounded to one decimal place, in integers.
        $tenths = intdiv($bytes * 10 + intdiv($divisor, 2), $divisor);

        $whole = intdiv($tenths, 10);
        $fraction = $tenths % 10;

        return ($unit === 0 || $whole >= 100 || $fraction === 0 ? (string) $whole : "{$whole}.{$fraction}").' '.$units[$unit];
    }

    private function ownerId(): string
    {
        return (string) auth()->id();
    }
}
