<?php

declare(strict_types=1);

use App\Modules\Content\Actions\Posts;
use App\Modules\Content\Enums\PostStatus;
use App\Modules\Content\Enums\PostVisibility;
use App\Modules\Content\Filament\Studio\LibraryPage;
use App\Modules\Content\Livewire\PostForm;
use App\Modules\Content\Models\Post;
use App\Modules\Content\Support\PostDraft;
use App\Modules\Content\Tests\Support\FakeMediaLibrary;
use App\Modules\Media\Contracts\MediaLibrary;
use Livewire\Livewire;

// M4 PR 4b: the post form on StudioUpload and the StudioLibrary page. Media is faked
// through MediaLibrary; the Chrome walk-through and the browser test cover them for real.

beforeEach(function (): void {
    $this->creator = signedInFanWithMfa();
    creatorsWhoMayPublish([$this->creator->id => true]);
    $this->media = (new FakeMediaLibrary)
        ->add('01jvideo000000000000000001', $this->creator->id)
        ->add('01jphoto000000000000000001', $this->creator->id, kind: 'image')
        ->add('01jbusy0000000000000000001', $this->creator->id, 'processing')
        ->add('01jtheirs00000000000000001', '01jsomeoneelse000000000001');
    app()->instance(MediaLibrary::class, $this->media);
});

it('adds files as they finish uploading or from the uploads list, never someone else’s', function (): void {
    Livewire::test(PostForm::class)
        ->dispatch('media-upload-finished', id: '01jvideo000000000000000001')
        ->call('addUploaded', '01jtheirs00000000000000001')
        ->call('addUploaded', null)
        ->set('choosing', true)
        ->assertSee('01jphoto000000000000000001.mp4')
        ->call('addFile', '01jphoto000000000000000001')
        ->call('addFile', '01jphoto000000000000000001')
        ->assertSet('mediaIds', ['01jvideo000000000000000001', '01jphoto000000000000000001'])
        ->call('removeFile', '01jvideo000000000000000001')
        ->assertSet('mediaIds', ['01jphoto000000000000000001']);
});

it('keeps Publish off until every file is ready, and shows each file’s progress', function (): void {
    Livewire::test(PostForm::class)
        ->call('addFile', '01jbusy0000000000000000001')
        ->assertSee('Publish (waiting for files)')
        ->assertSee('Transcoding')
        ->call('removeFile', '01jbusy0000000000000000001')
        ->call('addFile', '01jvideo000000000000000001')
        ->assertSee('✓ Ready')
        ->assertDontSee('Publish (waiting for files)');
});

it('refuses to publish without the confirmation, keeps the work as a draft, then publishes', function (): void {
    $form = Livewire::test(PostForm::class)
        ->call('addFile', '01jvideo000000000000000001')
        ->set('caption', 'Studio session')
        ->set('visibility', 'ppv')
        ->set('price', '250')
        ->call('publish')
        ->assertNotified('Confirm that only you appear in this post and that you were 18 or older.');

    $post = Post::query()->sole();
    expect($post->status)->toBe(PostStatus::Draft)->and($post->ppv_price_credits)->toBe(250);

    $form->set('attest', true)->call('publish')->assertNotified('Your post is live')->assertRedirect(LibraryPage::getUrl(panel: 'studio'));

    expect($post->refresh()->status)->toBe(PostStatus::Published)->and($post->attested())->toBeTrue();
});

it('asks for a price on pay-per-view', function (): void {
    Livewire::test(PostForm::class)
        ->call('addFile', '01jvideo000000000000000001')
        ->set('visibility', 'ppv')
        ->set('price', 'lots')
        ->call('saveDraft')
        ->assertNotified('Set a pay-per-view price of at least 1 credit.');

    expect(Post::query()->count())->toBe(0);
});

it('schedules in the creator’s own time zone, or for when the files are ready', function (): void {
    $this->creator->forceFill(['timezone' => 'Africa/Nairobi'])->save();

    Livewire::test(PostForm::class)
        ->call('addFile', '01jbusy0000000000000000001')
        ->set('attest', true)
        ->set('publishAt', now()->addDay()->setTimezone('Africa/Nairobi')->format('Y-m-d').'T18:00')
        ->call('schedule')
        ->assertNotified('Scheduled');

    $post = Post::query()->sole();
    expect($post->status)->toBe(PostStatus::Scheduled)
        ->and($post->scheduled_for?->setTimezone('Africa/Nairobi')->format('H:i'))->toBe('18:00')
        ->and($post->scheduled_for?->format('H:i'))->toBe('15:00');

    Livewire::test(PostForm::class)->call('addFile', '01jbusy0000000000000000001')->set('attest', true)->call('schedule')
        ->assertNotified('It will publish as soon as every file is ready');
    Livewire::test(PostForm::class)->call('addFile', '01jbusy0000000000000000001')->set('attest', true)->set('publishAt', 'next week')->call('schedule')
        ->assertNotified('Choose a date and time to publish.');
});

it('edits a live post: a changed version goes back to drafts and needs a new confirmation (D-32)', function (): void {
    $posts = app(Posts::class);
    $post = $posts->create($this->creator->id, new PostDraft(['01jvideo000000000000000001'], 'Before', PostVisibility::Free, null, true));
    $posts->publish($this->creator->id, $post->id, true);

    Livewire::test(PostForm::class, ['post' => $post->id])
        ->assertSet('caption', 'Before')
        ->assertSet('attest', true)
        ->assertSee('This post is live.')
        ->assertSee('Unpublish')
        ->set('caption', 'After')
        ->call('saveDraft')
        ->assertSet('attest', false)
        ->assertNotified('This post went back to drafts');

    expect($post->refresh()->status)->toBe(PostStatus::Draft);
});

it('only opens the creator’s own posts for editing, and deletes from the form', function (): void {
    $theirs = new Post;
    $theirs->forceFill(['creator_id' => '01jsomeoneelse000000000001', 'visibility' => PostVisibility::Free, 'caption' => 'Not yours', 'version_hash' => str_repeat('0', 64)])->save();

    Livewire::test(PostForm::class, ['post' => $theirs->id])->assertSet('postId', null)->assertSet('caption', '');

    $mine = app(Posts::class)->create($this->creator->id, new PostDraft(['01jvideo000000000000000001'], 'Mine', PostVisibility::Free, null, false));
    Livewire::test(PostForm::class, ['post' => $mine->id])->call('deletePost')->assertRedirect(LibraryPage::getUrl(panel: 'studio'));

    expect($mine->refresh()->status)->toBe(PostStatus::Removed);
});

it('lists posts in the canvas tabs, with counts, search and the vault', function (): void {
    $posts = app(Posts::class);
    $live = $posts->publish($this->creator->id, $posts->create($this->creator->id, new PostDraft(['01jvideo000000000000000001'], 'Golden hour', PostVisibility::Ppv, 250, true))->id, true);
    $scheduled = $posts->schedule($this->creator->id, $posts->create($this->creator->id, new PostDraft(['01jvideo000000000000000001'], 'Acoustic version', PostVisibility::Subscribers, null, true))->id, now()->addDay()->toImmutable(), true);
    $posts->create($this->creator->id, new PostDraft([], null, PostVisibility::Free, null, false));
    $gone = $posts->create($this->creator->id, new PostDraft([], 'Deleted one', PostVisibility::Free, null, false));
    $posts->delete($this->creator->id, $gone->id);

    Livewire::test(LibraryPage::class)
        ->assertSee('3 posts · 1 scheduled · 1 draft')
        ->assertSee('All · 3')
        ->assertSee('Golden hour')
        ->assertSee('PPV · 250')
        ->assertSee('Video · 00:30')
        ->assertSee('Goes live')
        ->assertSee('Untitled draft')
        ->assertDontSee('Deleted one')
        // The file still processing is shown as a Processing card.
        ->assertSee('Processing')
        ->call('setTab', 'ppv')->assertSee('Golden hour')->assertDontSee('Acoustic version')
        ->call('setTab', 'scheduled')->assertSee('Acoustic version')->assertDontSee('Golden hour')
        ->call('setTab', 'drafts')->assertSee('Untitled draft')->assertDontSee('Acoustic version')
        ->call('setTab', 'nonsense')->assertSet('tab', 'all')
        ->set('search', 'golden')->assertSee('Golden hour')->assertDontSee('Acoustic version')
        ->set('search', '')
        // The vault: files in no post (the photo; the processing file is in no post either).
        ->call('setTab', 'vault')->assertSee('01jphoto000000000000000001.mp4')->assertDontSee('Golden hour');

    expect($live->status)->toBe(PostStatus::Published)->and($scheduled->status)->toBe(PostStatus::Scheduled);
});

it('never lists another creator’s posts', function (): void {
    $theirs = new Post;
    $theirs->forceFill(['creator_id' => '01jsomeoneelse000000000001', 'visibility' => PostVisibility::Free, 'caption' => 'Their secret post', 'version_hash' => str_repeat('0', 64)])->save();

    Livewire::test(LibraryPage::class)->assertDontSee('Their secret post')->assertSee('0 posts · 0 scheduled · 0 drafts');
});
