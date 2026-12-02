<?php

declare(strict_types=1);

use App\Modules\Content\Actions\Posts;
use App\Modules\Content\Enums\PostStatus;
use App\Modules\Content\Enums\PostVisibility;
use App\Modules\Content\Events\PostPublished;
use App\Modules\Content\Events\PostRemoved;
use App\Modules\Content\Events\PostUnpublished;
use App\Modules\Content\Exceptions\PostRefused;
use App\Modules\Content\Models\Post;
use App\Modules\Content\Support\PostDraft;
use App\Modules\Content\Tests\Support\FakeMediaLibrary;
use App\Modules\Media\Contracts\MediaLibrary;
use Illuminate\Support\Facades\Event;
use Tests\Support\RecordingAuditLog;

// M4 PR 4a: posts, the publish gate (rule 8, D-27), versions (D-32) and scheduling. The
// Media module is faked through its MediaLibrary contract.

beforeEach(function (): void {
    $this->audit = RecordingAuditLog::swap();
    $this->creator = signedInFanWithMfa();
    $this->other = '01jotheraccount0000000000a';
    creatorsWhoMayPublish([$this->creator->id => true, $this->other => true]);
    $this->media = (new FakeMediaLibrary)
        ->add('01jready000000000000000001', $this->creator->id)
        ->add('01jready000000000000000002', $this->creator->id, kind: 'image')
        ->add('01jprocessing0000000000001', $this->creator->id, 'processing')
        ->add('01jfailed00000000000000001', $this->creator->id, 'failed')
        ->add('01jtheirs00000000000000001', $this->other);
    app()->instance(MediaLibrary::class, $this->media);
    $this->posts = app(Posts::class);
    Event::fake([PostPublished::class, PostUnpublished::class, PostRemoved::class]);
});

/** @param  list<string>  $media */
function draft(array $media = ['01jready000000000000000001'], ?string $caption = 'Studio session', PostVisibility $visibility = PostVisibility::Free, ?int $price = null, bool $adult = true): PostDraft
{
    return new PostDraft($media, $caption, $visibility, $price, $adult);
}

function refusal(Closure $action): string
{
    try {
        $action();
    } catch (PostRefused $e) {
        return $e->errorCode;
    }

    return 'none';
}

it('saves a draft with its files in order, a trimmed caption and a version hash', function (): void {
    $post = $this->posts->create($this->creator->id, draft(['01jready000000000000000002', '01jready000000000000000001'], "  Golden hour  \n"));

    expect($post->refresh()->status)->toBe(PostStatus::Draft)
        ->and($post->caption)->toBe('Golden hour')
        ->and($post->mediaIds())->toBe(['01jready000000000000000002', '01jready000000000000000001'])
        ->and($post->version_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($post->attested())->toBeFalse();
});

it('changes the version hash when files, order, caption, visibility, price or the adult flag change (D-32)', function (): void {
    $base = draft()->versionHash();

    expect(draft()->versionHash())->toBe($base)
        ->and(draft(['01jready000000000000000001', '01jready000000000000000002'])->versionHash())->not->toBe(draft(['01jready000000000000000002', '01jready000000000000000001'])->versionHash())
        ->and(draft(caption: 'Other')->versionHash())->not->toBe($base)
        ->and(draft(visibility: PostVisibility::Subscribers)->versionHash())->not->toBe($base)
        ->and(draft(visibility: PostVisibility::Ppv, price: 250)->versionHash())->not->toBe(draft(visibility: PostVisibility::Ppv, price: 251)->versionHash())
        ->and(draft(adult: false)->versionHash())->not->toBe($base);
});

it('refuses creators who may not publish, and files that are not theirs or cannot be used', function (): void {
    creatorsWhoMayPublish([$this->creator->id => false]);
    $this->posts = app(Posts::class);
    expect(refusal(fn () => $this->posts->create($this->creator->id, draft())))->toBe('not_allowed');

    creatorsWhoMayPublish([$this->creator->id => true]);
    $this->posts = app(Posts::class);
    expect(refusal(fn () => $this->posts->create($this->creator->id, draft(['01jtheirs00000000000000001']))))->toBe('media_unusable')
        ->and(refusal(fn () => $this->posts->create($this->creator->id, draft(['01jfailed00000000000000001']))))->toBe('media_unusable')
        ->and(refusal(fn () => $this->posts->create($this->creator->id, draft(['01jnosuchfile0000000000001']))))->toBe('media_unusable')
        ->and(refusal(fn () => $this->posts->create($this->creator->id, draft(caption: str_repeat('a', 2001)))))->toBe('invalid_request')
        ->and(refusal(fn () => $this->posts->create($this->creator->id, draft(visibility: PostVisibility::Ppv))))->toBe('invalid_request')
        ->and(refusal(fn () => $this->posts->create($this->creator->id, draft(visibility: PostVisibility::Ppv, price: 0))))->toBe('invalid_request');

    config(['fanfolio.media.limits.files_per_post' => 1]);
    expect(refusal(fn () => $this->posts->create($this->creator->id, draft(['01jready000000000000000001', '01jready000000000000000002']))))->toBe('invalid_request');
});

it('keeps a price only on pay-per-view posts', function (): void {
    $ppv = $this->posts->create($this->creator->id, draft(visibility: PostVisibility::Ppv, price: 250));
    $free = $this->posts->create($this->creator->id, draft(price: 250));

    expect($ppv->ppv_price_credits)->toBe(250)->and($free->ppv_price_credits)->toBeNull();
});

it('publishes only through the gate: confirmed, every file ready, creator allowed (rule 8)', function (): void {
    $post = $this->posts->create($this->creator->id, draft(['01jready000000000000000001', '01jprocessing0000000000001']));

    expect(refusal(fn () => $this->posts->publish($this->creator->id, $post->id, false)))->toBe('media_not_ready');

    $ready = $this->posts->create($this->creator->id, draft());
    expect(refusal(fn () => $this->posts->publish($this->creator->id, $ready->id, false)))->toBe('not_attested')
        ->and($ready->refresh()->status)->toBe(PostStatus::Draft);

    $published = $this->posts->publish($this->creator->id, $ready->id, true);

    expect($published->status)->toBe(PostStatus::Published)
        ->and($published->published_at)->not->toBeNull()
        ->and($published->attested_hash)->toBe($published->version_hash)
        ->and($this->audit->has('post.attested', $ready->id))->toBeTrue()
        ->and($this->audit->has('post.published', $ready->id))->toBeTrue();
    Event::assertDispatched(PostPublished::class, fn (PostPublished $e): bool => $e->postId === $ready->id && $e->creatorId === $this->creator->id);
});

it('refuses an empty post and a creator who lost the right to publish', function (): void {
    $empty = $this->posts->create($this->creator->id, draft([]));
    expect(refusal(fn () => $this->posts->publish($this->creator->id, $empty->id, true)))->toBe('invalid_request');

    $post = $this->posts->create($this->creator->id, draft());
    creatorsWhoMayPublish([$this->creator->id => false]);
    $this->posts = app(Posts::class);

    expect(refusal(fn () => $this->posts->publish($this->creator->id, $post->id, true)))->toBe('not_allowed')
        ->and($post->refresh()->status)->toBe(PostStatus::Draft);
    Event::assertNotDispatched(PostPublished::class);
});

it("treats another creator's post as not found (SEC-06)", function (): void {
    $theirs = $this->posts->create($this->other, draft(['01jtheirs00000000000000001']));

    expect(refusal(fn () => $this->posts->publish($this->creator->id, $theirs->id, true)))->toBe('not_found')
        ->and(refusal(fn () => $this->posts->update($this->creator->id, $theirs->id, draft())))->toBe('not_found')
        ->and(refusal(fn () => $this->posts->unpublish($this->creator->id, $theirs->id)))->toBe('not_found')
        ->and(refusal(fn () => $this->posts->delete($this->creator->id, $theirs->id)))->toBe('not_found')
        ->and($theirs->refresh()->status)->toBe(PostStatus::Draft);
});

it('takes a live post back to draft when what was confirmed changes, and keeps it live otherwise (D-32)', function (): void {
    $post = $this->posts->publish($this->creator->id, $this->posts->create($this->creator->id, draft())->id, true);

    // Same version: stays live.
    $same = $this->posts->update($this->creator->id, $post->id, draft(caption: '  Studio session '));
    expect($same->status)->toBe(PostStatus::Published)->and($same->attested())->toBeTrue();
    Event::assertNotDispatched(PostUnpublished::class);

    $edited = $this->posts->update($this->creator->id, $post->id, draft(caption: 'New caption'));

    expect($edited->status)->toBe(PostStatus::Draft)
        ->and($edited->published_at)->toBeNull()
        ->and($edited->attested())->toBeFalse()
        ->and($edited->attested_hash)->toBeNull()
        ->and($this->audit->of('post.unpublished')[0]['context'] ?? null)->toBe(['reason' => 'edited']);
    Event::assertDispatched(PostUnpublished::class, fn (PostUnpublished $e): bool => $e->postId === $post->id);
    expect(refusal(fn () => $this->posts->publish($this->creator->id, $post->id, false)))->toBe('not_attested');
});

it('schedules a confirmed post, at a time or as soon as its files are ready', function (): void {
    $post = $this->posts->create($this->creator->id, draft(['01jprocessing0000000000001']));

    expect(refusal(fn () => $this->posts->schedule($this->creator->id, $post->id, null, false)))->toBe('not_attested')
        ->and(refusal(fn () => $this->posts->schedule($this->creator->id, $post->id, now()->subMinute()->toImmutable(), true)))->toBe('invalid_request');

    $scheduled = $this->posts->schedule($this->creator->id, $post->id, now()->addHour()->toImmutable(), true);

    expect($scheduled->status)->toBe(PostStatus::Scheduled)
        ->and($scheduled->scheduled_for?->isFuture())->toBeTrue()
        ->and($this->audit->has('post.scheduled', $post->id))->toBeTrue();

    $failed = $this->posts->create($this->creator->id, draft(['01jready000000000000000001']));
    $this->media->add('01jready000000000000000001', $this->creator->id, 'failed');
    expect(refusal(fn () => $this->posts->schedule($this->creator->id, $failed->id, null, true)))->toBe('media_unusable');
});

it('publishes due scheduled posts, waits for processing files, and sends blocked ones back to draft', function (): void {
    $due = $this->posts->schedule($this->creator->id, $this->posts->create($this->creator->id, draft())->id, null, true);
    $later = $this->posts->schedule($this->creator->id, $this->posts->create($this->creator->id, draft())->id, now()->addHour()->toImmutable(), true);
    $processing = $this->posts->schedule($this->creator->id, $this->posts->create($this->creator->id, draft(['01jprocessing0000000000001']))->id, null, true);
    $willFail = $this->posts->schedule($this->creator->id, $this->posts->create($this->creator->id, draft(['01jready000000000000000002']))->id, null, true);
    $this->media->add('01jready000000000000000002', $this->creator->id, 'removed', 'image');

    $this->artisan('content:publish-scheduled')->expectsOutput('Published 1, waiting 1, sent back to draft 1.')->assertSuccessful();

    expect($due->refresh()->status)->toBe(PostStatus::Published)
        ->and($later->refresh()->status)->toBe(PostStatus::Scheduled)
        ->and($processing->refresh()->status)->toBe(PostStatus::Scheduled)
        ->and($willFail->refresh()->status)->toBe(PostStatus::Draft)
        ->and($willFail->blocked_reason)->toBe('media_unusable')
        ->and($this->audit->has('post.schedule_blocked', $willFail->id))->toBeTrue();

    // Its file finishes: it publishes on the next run. An hour later the timed one does too.
    $this->media->add('01jprocessing0000000000001', $this->creator->id, 'ready');
    $this->travel(61)->minutes();
    $this->artisan('content:publish-scheduled')->expectsOutput('Published 2, waiting 0, sent back to draft 0.');

    expect($processing->refresh()->status)->toBe(PostStatus::Published)->and($later->refresh()->status)->toBe(PostStatus::Published);
});

it('sends a scheduled post back to draft when its creator may no longer publish', function (): void {
    $post = $this->posts->schedule($this->creator->id, $this->posts->create($this->creator->id, draft())->id, null, true);
    creatorsWhoMayPublish([$this->creator->id => false]);

    $this->artisan('content:publish-scheduled')->assertSuccessful();

    expect($post->refresh()->status)->toBe(PostStatus::Draft)->and($post->blocked_reason)->toBe('not_allowed');
    Event::assertNotDispatched(PostPublished::class);
});

it('unpublishes, unschedules and deletes', function (): void {
    $live = $this->posts->publish($this->creator->id, $this->posts->create($this->creator->id, draft())->id, true);
    $scheduled = $this->posts->schedule($this->creator->id, $this->posts->create($this->creator->id, draft())->id, now()->addDay()->toImmutable(), true);

    expect($this->posts->unpublish($this->creator->id, $live->id)->status)->toBe(PostStatus::Draft)
        ->and($this->posts->unpublish($this->creator->id, $scheduled->id)->status)->toBe(PostStatus::Draft)
        ->and(refusal(fn () => $this->posts->unpublish($this->creator->id, $live->id)))->toBe('post_closed');
    Event::assertDispatched(PostUnpublished::class, 1);

    $this->posts->delete($this->creator->id, $live->id);
    $this->posts->delete($this->creator->id, $live->id);

    expect($live->refresh()->status)->toBe(PostStatus::Removed)
        ->and($this->audit->of('post.removed'))->toHaveCount(1)
        ->and(refusal(fn () => $this->posts->update($this->creator->id, $live->id, draft())))->toBe('post_closed')
        ->and(refusal(fn () => $this->posts->publish($this->creator->id, $live->id, true)))->toBe('post_closed')
        ->and(refusal(fn () => $this->posts->schedule($this->creator->id, $live->id, null, true)))->toBe('post_closed');
    Event::assertDispatched(PostRemoved::class, 1);
});

it('creates and publishes in one call through POST /studio/posts, all or nothing', function (): void {
    $this->postJson('/studio/posts', [
        'media_ids' => ['01jready000000000000000001'], 'caption' => 'Behind the scenes', 'visibility' => 'ppv',
        'ppv_price_credits' => 250, 'is_adult' => true, 'action' => 'publish', 'attest' => true,
    ])->assertCreated()->assertJson(['status' => 'published']);

    // Not confirmed: nothing is saved.
    $this->postJson('/studio/posts', [
        'media_ids' => ['01jready000000000000000001'], 'visibility' => 'free', 'is_adult' => false, 'action' => 'publish',
    ])->assertStatus(409)->assertJson(['code' => 'not_attested'])->assertHeader('Content-Type', 'application/problem+json');

    $this->postJson('/studio/posts', [
        'media_ids' => ['01jprocessing0000000000001'], 'visibility' => 'subscribers', 'is_adult' => true,
        'action' => 'schedule', 'publish_at' => now()->addDay()->toIso8601String(), 'attest' => true,
    ])->assertCreated()->assertJson(['status' => 'scheduled']);

    $this->postJson('/studio/posts', ['media_ids' => [], 'visibility' => 'free', 'is_adult' => false, 'action' => 'draft'])
        ->assertCreated()->assertJson(['status' => 'draft']);

    $this->postJson('/studio/posts', ['visibility' => 'everyone', 'action' => 'publish'])->assertStatus(422)->assertJson(['code' => 'invalid_request']);
    $this->postJson('/studio/posts', ['media_ids' => [], 'visibility' => 'free', 'is_adult' => false, 'action' => 'schedule', 'publish_at' => 'soon'])->assertStatus(422);

    expect(Post::query()->where('creator_id', $this->creator->id)->pluck('status')->map->value->sort()->values()->all())->toBe(['draft', 'published', 'scheduled']);
});

it('refuses POST /studio/posts to fans who may not post, and to guests', function (): void {
    creatorsWhoMayPublish([$this->creator->id => false]);

    $this->postJson('/studio/posts', ['media_ids' => [], 'visibility' => 'free', 'is_adult' => false, 'action' => 'draft'])
        ->assertForbidden()->assertJson(['code' => 'not_allowed']);

    auth()->logout();
    $this->postJson('/studio/posts', ['media_ids' => [], 'visibility' => 'free', 'is_adult' => false, 'action' => 'draft'])->assertUnauthorized();
});
