<?php

declare(strict_types=1);

namespace App\Modules\Content\Livewire;

use App\Modules\Content\Actions\Posts;
use App\Modules\Content\Enums\PostStatus;
use App\Modules\Content\Enums\PostVisibility;
use App\Modules\Content\Exceptions\PostRefused;
use App\Modules\Content\Filament\Studio\LibraryPage;
use App\Modules\Content\Models\Post;
use App\Modules\Content\Support\PostDraft;
use App\Modules\Media\Contracts\Data\LibraryItem;
use App\Modules\Media\Contracts\MediaLibrary;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Throwable;

/**
 * Canvas StudioUpload, the post details (M4 PR 4b): the files in the post, caption, who
 * can see it (with the pay-per-view price), the 18+ switch, "People in this post" with the
 * creator's confirmation (D-27), and Publish, Schedule when ready, or Save draft. Files
 * the creator uploads on this page join the post as they finish. Shown beside Media's drop
 * zone on the Upload page; it reaches files only through `MediaLibrary`.
 */
final class PostForm extends Component
{
    #[Locked]
    public ?string $postId = null;

    /** @var list<string> */
    public array $mediaIds = [];

    public string $caption = '';

    public string $visibility = 'subscribers';

    public string $price = '';

    public bool $isAdult = true;

    public bool $attest = false;

    /** "YYYY-MM-DDTHH:MM" in the creator's own time zone (D-15); empty: as soon as ready. */
    public string $publishAt = '';

    public bool $choosing = false;

    public function mount(?string $post = null): void
    {
        if ($post === null) {
            return;
        }

        $existing = Post::query()->whereKey($post)->where('creator_id', $this->creatorId())->where('status', '!=', PostStatus::Removed)->first();

        if (! $existing instanceof Post) {
            return;
        }

        $this->postId = $existing->id;
        $this->mediaIds = $existing->mediaIds();
        $this->caption = (string) $existing->caption;
        $this->visibility = $existing->visibility->value;
        $this->price = $existing->ppv_price_credits === null ? '' : (string) $existing->ppv_price_credits;
        $this->isAdult = $existing->is_adult;
        $this->attest = $existing->attested();
        $this->publishAt = $existing->scheduled_for?->setTimezone($this->zone())->format('Y-m-d\TH:i') ?? '';
    }

    /** A file the creator just uploaded on this page joins the post. */
    #[On('media-upload-finished')]
    public function addUploaded(?string $id = null): void
    {
        if ($id !== null) {
            $this->addFile($id);
        }
    }

    public function addFile(string $id): void
    {
        $file = $this->library()->find([$id])[$id] ?? null;

        if ($file instanceof LibraryItem && $file->ownerId === $this->creatorId() && $file->usable() && ! in_array($id, $this->mediaIds, true)) {
            $this->mediaIds[] = $id;
        }
    }

    public function removeFile(string $id): void
    {
        $this->mediaIds = array_values(array_filter($this->mediaIds, static fn (string $mediaId): bool => $mediaId !== $id));
    }

    public function saveDraft(Posts $posts): void
    {
        if ($this->persist($posts) instanceof Post) {
            Notification::make()->title('Draft saved')->success()->send();
        }
    }

    public function publish(Posts $posts): void
    {
        $post = $this->persist($posts);

        if ($post instanceof Post && $this->attempt(fn (): \App\Modules\Content\Models\Post => $posts->publish($this->creatorId(), $post->id, $this->attest))) {
            Notification::make()->title('Your post is live')->success()->send();
            $this->redirect(LibraryPage::getUrl(panel: 'studio'));
        }
    }

    public function schedule(Posts $posts): void
    {
        try {
            $at = $this->publishAt === '' ? null : CarbonImmutable::createFromFormat('Y-m-d\TH:i', $this->publishAt, $this->zone());
        } catch (Throwable) {
            $at = false;
        }

        if ($at === false) {
            Notification::make()->title('Choose a date and time to publish.')->danger()->send();

            return;
        }

        $post = $this->persist($posts);

        if ($post instanceof Post && $this->attempt(fn (): \App\Modules\Content\Models\Post => $posts->schedule($this->creatorId(), $post->id, $at?->utc(), $this->attest))) {
            Notification::make()->title($at instanceof \Carbon\CarbonImmutable ? 'Scheduled' : 'It will publish as soon as every file is ready')->success()->send();
            $this->redirect(LibraryPage::getUrl(panel: 'studio'));
        }
    }

    public function unpublish(Posts $posts): void
    {
        if ($this->postId !== null && $this->attempt(fn (): \App\Modules\Content\Models\Post => $posts->unpublish($this->creatorId(), $this->postId))) {
            Notification::make()->title('Moved back to drafts')->success()->send();
        }
    }

    public function deletePost(Posts $posts): void
    {
        if ($this->postId !== null && $this->attempt(fn () => $posts->delete($this->creatorId(), $this->postId))) {
            Notification::make()->title('Post deleted')->success()->send();
            $this->redirect(LibraryPage::getUrl(panel: 'studio'));
        }
    }

    /** @return list<LibraryItem> the post's files, in order */
    public function files(): array
    {
        $found = $this->library()->find($this->mediaIds);

        return array_values(array_filter(array_map(static fn (string $id): ?LibraryItem => $found[$id] ?? null, $this->mediaIds)));
    }

    /** @return list<LibraryItem> the creator's other files that can go in the post */
    public function available(): array
    {
        return array_values(array_filter($this->library()->ownedBy($this->creatorId(), 48), fn (LibraryItem $item): bool => ! in_array($item->id, $this->mediaIds, true)));
    }

    public function status(): ?PostStatus
    {
        return $this->postId === null ? null : Post::query()->whereKey($this->postId)->first()?->status;
    }

    public function render(): View
    {
        $files = $this->files();

        return view('content::livewire.post-form', [
            'files' => $files,
            'allReady' => $files !== [] && array_filter($files, static fn (LibraryItem $f): bool => ! $f->ready()) === [],
            'processing' => array_filter($files, static fn (LibraryItem $f): bool => in_array($f->status, ['uploaded', 'scanning', 'processing'], true)) !== [],
            'state' => $this->status(),
            'available' => $this->choosing ? $this->available() : [],
        ]);
    }

    /** Saves what is on the form, as a new draft or over the post being edited. */
    private function persist(Posts $posts): ?Post
    {
        $visibility = PostVisibility::tryFrom($this->visibility) ?? PostVisibility::Subscribers;

        if ($visibility === PostVisibility::Ppv && preg_match('/^\d{1,9}$/', trim($this->price)) !== 1) {
            Notification::make()->title('Set a pay-per-view price of at least 1 credit.')->danger()->send();

            return null;
        }

        $draft = new PostDraft($this->mediaIds, $this->caption, $visibility, $visibility === PostVisibility::Ppv ? (int) trim($this->price) : null, $this->isAdult);
        $before = $this->postId === null ? null : Post::query()->whereKey($this->postId)->first();
        $saved = null;

        $this->attempt(function () use ($posts, $draft, &$saved): void {
            $saved = $this->postId === null
                ? $posts->create($this->creatorId(), $draft)
                : $posts->update($this->creatorId(), $this->postId, $draft);
        });

        if ($saved instanceof Post) {
            $this->postId = $saved->id;

            // D-32: a new version needs a new confirmation, given knowingly.
            if ($before instanceof Post && ! hash_equals($before->version_hash, $saved->version_hash)) {
                $this->attest = false;

                if ($before->status !== $saved->status) {
                    Notification::make()->title('This post went back to drafts')->body('You changed what was confirmed. Confirm who is in the post again to publish it.')->warning()->send();
                }
            }
        }

        return $saved;
    }

    /** @param  callable(): mixed  $action */
    private function attempt(callable $action): bool
    {
        try {
            $action();
        } catch (PostRefused $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return false;
        }

        return true;
    }

    private function library(): MediaLibrary
    {
        return app(MediaLibrary::class);
    }

    private function creatorId(): string
    {
        $id = auth()->id();

        return is_string($id) ? $id : '';
    }

    /** D-15: the creator's own time zone, saved from their browser. */
    private function zone(): DateTimeZone
    {
        $user = auth()->user();
        $zone = $user instanceof Model ? $user->getAttribute('timezone') : null;

        try {
            return new DateTimeZone(is_string($zone) && $zone !== '' ? $zone : config()->string('app.timezone'));
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }
}
