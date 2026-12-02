<?php

declare(strict_types=1);

namespace App\Modules\Content\Actions;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Content\Enums\PostStatus;
use App\Modules\Content\Enums\PostVisibility;
use App\Modules\Content\Events\PostPublished;
use App\Modules\Content\Events\PostRemoved;
use App\Modules\Content\Events\PostUnpublished;
use App\Modules\Content\Exceptions\PostRefused;
use App\Modules\Content\Models\Post;
use App\Modules\Content\Support\PostDraft;
use App\Modules\Creators\Contracts\CreatorEligibility;
use App\Modules\Media\Contracts\Data\LibraryItem;
use App\Modules\Media\Contracts\MediaLibrary;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * M4 PR 4a (D-27): a creator's posts, from draft to published (canvas StudioUpload).
 *
 * The publish gate (rule 8) runs inside the publishing transaction, with the post row
 * locked: the creator may publish, every file is ready (rule 5: scanned, transcoded,
 * encrypted), and the creator has confirmed that only they appear and that everyone was 18
 * or older, for this exact version (D-27; M7 replaces the confirmation with every
 * participant's consent). Editing what was confirmed (D-32) takes a live post back to
 * draft. Every confirmation, publish, unpublish and delete is audited (rule 12).
 */
final readonly class Posts
{
    public const string ACTION_DRAFT = 'draft';

    public const string ACTION_PUBLISH = 'publish';

    public const string ACTION_SCHEDULE = 'schedule';

    public function __construct(
        private CreatorEligibility $eligibility,
        private MediaLibrary $media,
        private AuditLog $audit,
    ) {}

    /** @throws PostRefused */
    public function create(string $creatorId, PostDraft $draft): Post
    {
        $this->mayPost($creatorId);
        $draft = $this->checked($creatorId, $draft);

        return DB::transaction(function () use ($creatorId, $draft): Post {
            $post = new Post;
            $post->forceFill(['creator_id' => $creatorId] + $this->columns($draft))->save();
            $post->syncMedia($draft->mediaIds);

            return $post;
        });
    }

    /**
     * Spec "API contracts" POST /studio/posts: create, then publish or schedule, all or
     * nothing.
     *
     * @throws PostRefused
     */
    public function submit(string $creatorId, PostDraft $draft, string $action, ?CarbonImmutable $at, bool $attest): Post
    {
        return DB::transaction(function () use ($creatorId, $draft, $action, $at, $attest): Post {
            $post = $this->create($creatorId, $draft);

            return match ($action) {
                self::ACTION_PUBLISH => $this->publish($creatorId, $post->id, $attest),
                self::ACTION_SCHEDULE => $this->schedule($creatorId, $post->id, $at, $attest),
                default => $post,
            };
        });
    }

    /**
     * Changing the files, caption, visibility, price or adult flag makes a new version
     * (D-32): the confirmation no longer covers it, and a live or scheduled post goes back
     * to draft until it is confirmed and published again.
     *
     * @throws PostRefused
     */
    public function update(string $creatorId, string $postId, PostDraft $draft): Post
    {
        $this->mayPost($creatorId);
        $draft = $this->checked($creatorId, $draft);

        return DB::transaction(function () use ($creatorId, $postId, $draft): Post {
            $post = $this->locked($creatorId, $postId);

            if ($post->status === PostStatus::Removed) {
                throw PostRefused::closed();
            }

            $newVersion = ! hash_equals($post->version_hash, $draft->versionHash());
            $post->forceFill($this->columns($draft));

            if ($newVersion) {
                $post->forceFill(['attested_hash' => null, 'attested_at' => null]);

                if ($post->status === PostStatus::Published) {
                    $this->toDraft($post, 'edited');
                } elseif ($post->status === PostStatus::Scheduled) {
                    $post->forceFill(['status' => PostStatus::Draft, 'scheduled_for' => null]);
                }
            }

            $post->save();
            $post->syncMedia($draft->mediaIds);

            return $post;
        });
    }

    /**
     * Publishes now, through the gate. With `$attest`, the creator's confirmation is
     * recorded for this version first.
     *
     * @throws PostRefused
     */
    public function publish(string $creatorId, string $postId, bool $attest): Post
    {
        return DB::transaction(function () use ($creatorId, $postId, $attest): Post {
            $post = $this->locked($creatorId, $postId);

            if (! in_array($post->status, [PostStatus::Draft, PostStatus::Scheduled], true)) {
                throw PostRefused::closed();
            }

            if ($attest) {
                $this->attest($post);
            }

            $this->gate($post);
            $this->goLive($post, $creatorId);

            return $post;
        });
    }

    /**
     * Publishes at `$at`, or with none as soon as every file is ready. Nobody is there to
     * confirm at that moment, so the confirmation is required now.
     *
     * @throws PostRefused
     */
    public function schedule(string $creatorId, string $postId, ?CarbonImmutable $at, bool $attest): Post
    {
        if ($at instanceof CarbonImmutable && $at->isPast()) {
            throw PostRefused::invalid('Choose a time in the future.');
        }

        return DB::transaction(function () use ($creatorId, $postId, $at, $attest): Post {
            $post = $this->locked($creatorId, $postId);

            if (! in_array($post->status, [PostStatus::Draft, PostStatus::Scheduled], true)) {
                throw PostRefused::closed();
            }

            if ($attest) {
                $this->attest($post);
            }

            $this->mayPost($creatorId);
            $this->usableFiles($post);

            if (! $post->attested()) {
                throw PostRefused::notAttested();
            }

            $post->forceFill(['status' => PostStatus::Scheduled, 'scheduled_for' => $at, 'blocked_reason' => null])->save();
            $this->audit->record('post.scheduled', $creatorId, 'post', $post->id, ['at' => $at?->toIso8601String()]);

            return $post;
        });
    }

    /** Back to draft: hidden from fans, or no longer scheduled. */
    public function unpublish(string $creatorId, string $postId): Post
    {
        return DB::transaction(function () use ($creatorId, $postId): Post {
            $post = $this->locked($creatorId, $postId);

            match ($post->status) {
                PostStatus::Published => $this->toDraft($post, 'creator'),
                PostStatus::Scheduled => $post->forceFill(['status' => PostStatus::Draft, 'scheduled_for' => null]),
                default => throw PostRefused::closed(),
            };

            $post->save();

            return $post;
        });
    }

    /** Deleted for good: never shown again. */
    public function delete(string $creatorId, string $postId): void
    {
        DB::transaction(function () use ($creatorId, $postId): void {
            $post = $this->locked($creatorId, $postId);

            if ($post->status === PostStatus::Removed) {
                return;
            }

            $was = $post->status->value;
            $post->forceFill(['status' => PostStatus::Removed, 'scheduled_for' => null])->save();
            $this->audit->record('post.removed', $creatorId, 'post', $post->id, ['was' => $was]);
            PostRemoved::dispatch($post->id, $creatorId);
        });
    }

    /**
     * The scheduler, every minute: scheduled posts whose time has come publish through
     * the same gate. A post whose files are still processing waits; one that can no
     * longer publish (a file failed, the creator may not publish, or the version changed)
     * goes back to draft with the reason.
     *
     * @return array{published: int, waiting: int, blocked: int}
     */
    public function publishDue(): array
    {
        $counts = ['published' => 0, 'waiting' => 0, 'blocked' => 0];
        $due = Post::query()
            ->where('status', PostStatus::Scheduled)
            ->where(static fn ($q) => $q->whereNull('scheduled_for')->orWhere('scheduled_for', '<=', now()))
            ->orderBy('id')
            ->pluck('id');

        foreach ($due as $postId) {
            $outcome = DB::transaction(function () use ($postId): string {
                $post = Post::query()->whereKey($postId)->where('status', PostStatus::Scheduled)->lockForUpdate()->first();

                if (! $post instanceof Post) {
                    return 'waiting';
                }

                try {
                    $this->gate($post);
                } catch (PostRefused $e) {
                    if ($e->errorCode === 'media_not_ready') {
                        return 'waiting';
                    }

                    $post->forceFill(['status' => PostStatus::Draft, 'scheduled_for' => null, 'blocked_reason' => $e->errorCode])->save();
                    $this->audit->record('post.schedule_blocked', null, 'post', $post->id, ['reason' => $e->errorCode]);

                    return 'blocked';
                }

                $this->goLive($post, $post->creator_id);

                return 'published';
            });

            $counts[$outcome]++;
        }

        return $counts;
    }

    /**
     * Rule 8 / D-27, in the publishing transaction.
     *
     * @throws PostRefused
     */
    private function gate(Post $post): void
    {
        $this->mayPost($post->creator_id);
        $files = $this->usableFiles($post);

        foreach ($files as $file) {
            if (! $file->ready()) {
                throw PostRefused::mediaNotReady();
            }
        }

        if (! $post->attested()) {
            throw PostRefused::notAttested();
        }
    }

    /**
     * @return list<LibraryItem>
     *
     * @throws PostRefused
     */
    private function usableFiles(Post $post): array
    {
        $ids = $post->mediaIds();

        if ($ids === []) {
            throw PostRefused::invalid('Add at least one photo, video or audio file.');
        }

        $found = $this->media->find($ids);
        $files = [];

        foreach ($ids as $id) {
            $file = $found[$id] ?? null;

            if (! $file instanceof LibraryItem || $file->ownerId !== $post->creator_id || ! $file->usable()) {
                throw PostRefused::mediaUnusable();
            }

            $files[] = $file;
        }

        return $files;
    }

    /** D-27: the confirmation covers this version only, and is audited (rule 12). */
    private function attest(Post $post): void
    {
        $post->forceFill(['attested_hash' => $post->version_hash, 'attested_at' => now()])->save();
        $this->audit->record('post.attested', $post->creator_id, 'post', $post->id, ['version_hash' => $post->version_hash]);
    }

    private function goLive(Post $post, string $creatorId): void
    {
        $post->forceFill(['status' => PostStatus::Published, 'published_at' => now(), 'scheduled_for' => null, 'blocked_reason' => null])->save();
        $this->audit->record('post.published', $creatorId, 'post', $post->id, ['version_hash' => $post->version_hash]);
        PostPublished::dispatch($post->id, $creatorId);
    }

    private function toDraft(Post $post, string $reason): void
    {
        $post->forceFill(['status' => PostStatus::Draft, 'published_at' => null]);
        $this->audit->record('post.unpublished', $post->creator_id, 'post', $post->id, ['reason' => $reason]);
        PostUnpublished::dispatch($post->id, $post->creator_id);
    }

    /** @throws PostRefused */
    private function locked(string $creatorId, string $postId): Post
    {
        $post = Post::query()->whereKey($postId)->where('creator_id', $creatorId)->lockForUpdate()->first();

        // Another creator's post is "not found", never "forbidden" (SEC-06).
        return $post instanceof Post ? $post : throw PostRefused::notFound();
    }

    /** @throws PostRefused */
    private function mayPost(string $creatorId): void
    {
        if (! $this->eligibility->canPublish($creatorId)) {
            throw PostRefused::notAllowed();
        }
    }

    /**
     * The draft as stored: a trimmed caption, a price only on pay-per-view, and files the
     * creator owns that can still become ready.
     *
     * @throws PostRefused
     */
    private function checked(string $creatorId, PostDraft $draft): PostDraft
    {
        $caption = trim((string) $draft->caption);

        if (mb_strlen($caption) > config()->integer('fanfolio.content.caption_max_chars')) {
            throw PostRefused::invalid('Keep the caption under '.config()->integer('fanfolio.content.caption_max_chars').' characters.');
        }

        $price = $draft->visibility === PostVisibility::Ppv ? $draft->ppvPriceCredits : null;

        if ($draft->visibility === PostVisibility::Ppv && ($price === null || $price < 1 || $price > 2_147_483_647)) {
            throw PostRefused::invalid('Set a pay-per-view price of at least 1 credit.');
        }

        $ids = array_values(array_unique($draft->mediaIds));

        if (count($ids) > config()->integer('fanfolio.media.limits.files_per_post')) {
            throw PostRefused::invalid('A post can hold '.config()->integer('fanfolio.media.limits.files_per_post').' files at most.');
        }

        $found = $this->media->find($ids);

        foreach ($ids as $id) {
            $file = $found[$id] ?? null;

            // Someone else's file is treated as missing (SEC-06).
            if (! $file instanceof LibraryItem || $file->ownerId !== $creatorId || ! $file->usable()) {
                throw PostRefused::mediaUnusable();
            }
        }

        return new PostDraft($ids, $caption === '' ? null : $caption, $draft->visibility, $price, $draft->isAdult);
    }

    /** @return array<string, mixed> */
    private function columns(PostDraft $draft): array
    {
        return [
            'caption' => $draft->caption,
            'visibility' => $draft->visibility,
            'ppv_price_credits' => $draft->ppvPriceCredits,
            'is_adult' => $draft->isAdult,
            'version_hash' => $draft->versionHash(),
        ];
    }
}
