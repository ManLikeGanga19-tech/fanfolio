<?php

declare(strict_types=1);

use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaUploaded;
use App\Modules\Media\Filament\Studio\UploadPage;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Tests\Support\InMemoryObjectStorage;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

// M4 PR 1: direct multipart uploads to the private ingest bucket (spec "Direct upload",
// "API contracts" POST /studio/uploads), D-29 limits, SEC-06 and SEC-14. The Creators
// module is stood in for; object storage is in memory.

const MB = 1024 * 1024;
const GB = 1024 * MB;

beforeEach(function (): void {
    $this->storage = fakeMediaStorage();
    $this->creator = signedInFanWithMfa();
    creatorsWhoMayPublish([$this->creator->id => true]);
});

function startUpload(string $filename, int $size): TestResponse
{
    return test()->postJson('/studio/uploads', ['filename' => $filename, 'size' => $size]);
}

/** Sends every part as the browser would and returns the list for "complete". */
function sendAllParts(InMemoryObjectStorage $storage, MediaAsset $asset): array
{
    $parts = [];

    for ($part = 1; $part <= $asset->part_count; $part++) {
        $bytes = $part < $asset->part_count ? $asset->part_bytes : $asset->size_bytes - ($asset->part_count - 1) * $asset->part_bytes;
        $parts[] = ['part' => $part, 'etag' => $storage->putPart((string) $asset->multipart_upload_id, $part, $bytes)];
    }

    return $parts;
}

it('starts an upload in the private ingest bucket, named by id only', function (): void {
    $response = startUpload('Golden hour/../golden-hour-diani.MP4', 150 * MB)->assertCreated();

    $asset = MediaAsset::query()->findOrFail($response->json('id'));
    expect($asset->owner_id)->toBe($this->creator->id)
        ->and($asset->kind)->toBe(MediaKind::Video)
        ->and($asset->status)->toBe(MediaStatus::Uploading)
        ->and($asset->filename)->toBe('golden-hour-diani.MP4')
        ->and($asset->mime)->toBe('video/mp4')
        ->and($asset->part_count)->toBe(3)
        ->and($response->json())->toMatchArray(['kind' => 'video', 'part_bytes' => 64 * MB, 'part_count' => 3]);

    $upload = $this->storage->uploads[$asset->multipart_upload_id];
    expect($upload['bucket'])->toBe('fanfolio-ingest')
        ->and($upload['key'])->toBe($asset->id.'/original')
        ->and($upload['type'])->toBe('video/mp4');
});

it('takes the generous D-29 limits and refuses anything larger', function (string $file, int $size, bool $ok): void {
    $response = startUpload($file, $size);

    $ok ? $response->assertCreated() : $response->assertStatus(422)->assertJson(['code' => 'too_large']);
})->with([
    '20 GB video' => ['long-4k.mov', 20 * GB, true],
    'video over 20 GB' => ['huge.mkv', 20 * GB + 1, false],
    '200 MB photo' => ['raw-export.png', 200 * MB, true],
    'photo over 200 MB' => ['bigger.heic', 200 * MB + 1, false],
    '2 GB audio' => ['session.wav', 2 * GB, true],
    'audio over 2 GB' => ['session.flac', 2 * GB + 1, false],
]);

it('tells the creator the limit in words', function (): void {
    startUpload('huge.mp4', 21 * GB)->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['status' => 422, 'code' => 'too_large', 'title' => 'This video is larger than 20 GB.']);
});

it('refuses unsupported, empty and malformed requests', function (): void {
    startUpload('notes.pdf', 10 * MB)->assertStatus(422)->assertJson(['code' => 'unsupported_type']);
    startUpload('no-extension', 10 * MB)->assertStatus(422)->assertJson(['code' => 'unsupported_type']);
    startUpload('clip.mp4', 0)->assertStatus(422)->assertJson(['code' => 'invalid_request']);
    $this->postJson('/studio/uploads', ['filename' => 'clip.mp4'])->assertStatus(422)->assertJson(['code' => 'invalid_request']);

    expect(MediaAsset::query()->count())->toBe(0)->and($this->storage->uploads)->toBe([]);
});

it('lets only creators who may publish upload', function (): void {
    creatorsWhoMayPublish([$this->creator->id => false]);
    startUpload('clip.mp4', 10 * MB)->assertForbidden()->assertJson(['code' => 'not_allowed']);

    $this->postJson('/studio/uploads/01jaaaaaaaaaaaaaaaaaaaaaaa/parts', ['parts' => [1]])->assertForbidden();
    expect($this->storage->uploads)->toBe([]);
});

it('refuses guests', function (): void {
    auth()->logout();

    startUpload('clip.mp4', 10 * MB)->assertUnauthorized();
});

it('signs part URLs only when asked, a batch at a time, valid 15 minutes', function (): void {
    $id = startUpload('clip.mp4', 700 * MB)->json('id');

    $this->postJson("/studio/uploads/{$id}/parts", ['parts' => [1, 2, 3]])
        ->assertOk()
        ->assertJsonCount(3, 'urls')
        ->assertJsonPath('urls.0.part', 1)
        ->assertJsonPath('expires_in', 900);

    expect($this->storage->signed)->toHaveCount(3)
        ->and(array_column($this->storage->signed, 'ttl'))->toBe([900, 900, 900]);

    $this->postJson("/studio/uploads/{$id}/parts", ['parts' => range(1, 11)])->assertStatus(422);
    $this->postJson("/studio/uploads/{$id}/parts", ['parts' => [12]])->assertStatus(422);
    $this->postJson("/studio/uploads/{$id}/parts", ['parts' => [0]])->assertStatus(422);
    $this->postJson("/studio/uploads/{$id}/parts", ['parts' => [2, 2]])->assertStatus(422);
    $this->postJson("/studio/uploads/{$id}/parts", ['parts' => []])->assertStatus(422);
    $this->postJson("/studio/uploads/{$id}/parts", ['parts' => 'all'])->assertStatus(422);
});

it('joins the parts, then announces the upload for the scan', function (): void {
    Event::fake([MediaUploaded::class]);
    $asset = MediaAsset::query()->findOrFail(startUpload('clip.mp4', 150 * MB)->json('id'));

    $this->postJson("/studio/uploads/{$asset->id}/complete", ['parts' => array_reverse(sendAllParts($this->storage, $asset))])
        ->assertOk()
        ->assertJson(['id' => $asset->id, 'status' => 'uploaded']);

    $asset->refresh();
    expect($asset->status)->toBe(MediaStatus::Uploaded)
        ->and($asset->uploaded_at)->not->toBeNull()
        ->and($asset->multipart_upload_id)->toBeNull()
        ->and($this->storage->objects["fanfolio-ingest/{$asset->id}/original"])->toBe(150 * MB);

    Event::assertDispatched(MediaUploaded::class, fn (MediaUploaded $e): bool => $e->mediaId === $asset->id && $e->ownerId === $this->creator->id && $e->kind === 'video' && $e->purpose === 'post');

    // Finished uploads take no more parts.
    $this->postJson("/studio/uploads/{$asset->id}/parts", ['parts' => [1]])->assertStatus(409)->assertJson(['code' => 'upload_closed']);
});

it('needs every part exactly once to finish', function (): void {
    $asset = MediaAsset::query()->findOrFail(startUpload('clip.mp4', 150 * MB)->json('id'));
    $parts = sendAllParts($this->storage, $asset);

    $this->postJson("/studio/uploads/{$asset->id}/complete", ['parts' => array_slice($parts, 0, 2)])->assertStatus(422);
    $this->postJson("/studio/uploads/{$asset->id}/complete", ['parts' => [...$parts, $parts[0]]])->assertStatus(422);
    $this->postJson("/studio/uploads/{$asset->id}/complete", ['parts' => [['part' => 1]]])->assertStatus(422);

    expect($asset->refresh()->status)->toBe(MediaStatus::Uploading);
});

it('fails the upload and deletes its parts when storage refuses them', function (): void {
    Event::fake([MediaUploaded::class]);
    $asset = MediaAsset::query()->findOrFail(startUpload('clip.mp4', 150 * MB)->json('id'));
    $parts = sendAllParts($this->storage, $asset);
    $parts[1]['etag'] = '"forged"';

    $this->postJson("/studio/uploads/{$asset->id}/complete", ['parts' => $parts])->assertStatus(409)->assertJson(['code' => 'upload_incomplete']);

    expect($asset->refresh()->status)->toBe(MediaStatus::Failed)
        ->and($asset->failure)->toBe('parts_rejected')
        ->and($this->storage->aborted)->toHaveCount(1);
    Event::assertNotDispatched(MediaUploaded::class);
});

it('fails the upload when the joined file is not the size declared', function (): void {
    Event::fake([MediaUploaded::class]);
    $asset = MediaAsset::query()->findOrFail(startUpload('clip.mp4', 150 * MB)->json('id'));
    $upload = (string) $asset->multipart_upload_id;
    $parts = [];

    foreach ([1, 2, 3] as $part) {
        $parts[] = ['part' => $part, 'etag' => $this->storage->putPart($upload, $part, 64 * MB)];
    }

    $this->postJson("/studio/uploads/{$asset->id}/complete", ['parts' => $parts])->assertStatus(409);

    expect($asset->refresh()->status)->toBe(MediaStatus::Failed)
        ->and($asset->failure)->toBe('size_mismatch')
        ->and($this->storage->objects)->toBe([]);
    Event::assertNotDispatched(MediaUploaded::class);
});

it("hides another creator's uploads (SEC-06)", function (): void {
    $asset = MediaAsset::query()->findOrFail(startUpload('clip.mp4', 10 * MB)->json('id'));

    $other = signedInFanWithMfa();
    creatorsWhoMayPublish([$other->id => true]);

    $this->postJson("/studio/uploads/{$asset->id}/parts", ['parts' => [1]])->assertNotFound()->assertJson(['code' => 'not_found']);
    $this->postJson("/studio/uploads/{$asset->id}/complete", ['parts' => [['part' => 1, 'etag' => '"x"']]])->assertNotFound();
    $this->deleteJson("/studio/uploads/{$asset->id}")->assertNotFound();

    expect($asset->refresh()->status)->toBe(MediaStatus::Uploading);
});

it('cancels an upload and deletes its parts, and clears a failed one', function (): void {
    $asset = MediaAsset::query()->findOrFail(startUpload('clip.mp4', 10 * MB)->json('id'));
    $upload = $asset->multipart_upload_id;

    $this->deleteJson("/studio/uploads/{$asset->id}")->assertNoContent();
    expect($asset->refresh()->status)->toBe(MediaStatus::Cancelled)
        ->and($this->storage->aborted)->toBe([$upload]);

    $this->deleteJson("/studio/uploads/{$asset->id}")->assertStatus(409);

    $failed = MediaAsset::query()->findOrFail(startUpload('other.mp4', 10 * MB)->json('id'));
    $failed->forceFill(['status' => MediaStatus::Failed])->save();
    $this->deleteJson("/studio/uploads/{$failed->id}")->assertNoContent();
    expect($failed->refresh()->status)->toBe(MediaStatus::Cancelled);

    $done = MediaAsset::query()->findOrFail(startUpload('done.mp4', 10 * MB)->json('id'));
    $done->forceFill(['status' => MediaStatus::Uploaded])->save();
    $this->deleteJson("/studio/uploads/{$done->id}")->assertStatus(409)->assertJson(['code' => 'upload_closed']);
});

it('allows at most one post worth of uploads in flight', function (): void {
    config(['fanfolio.media.limits.files_per_post' => 2]);

    startUpload('a.mp4', MB)->assertCreated();
    startUpload('b.mp4', MB)->assertCreated();
    startUpload('c.mp4', MB)->assertStatus(429)->assertJson(['code' => 'too_many_uploads']);
});

it('rate-limits starting uploads (SEC-14)', function (): void {
    config(['fanfolio.media.limits.files_per_post' => 1000]);

    for ($i = 0; $i < 200; $i++) {
        startUpload("clip-{$i}.mp4", MB)->assertCreated();
    }

    startUpload('one-more.mp4', MB)->assertTooManyRequests();
});

it('aborts uploads nobody has touched for a day', function (): void {
    $stale = MediaAsset::query()->findOrFail(startUpload('stale.mp4', 10 * MB)->json('id'));
    $fresh = MediaAsset::query()->findOrFail(startUpload('fresh.mp4', 10 * MB)->json('id'));
    $stale->forceFill(['updated_at' => now()->subHours(25)])->saveQuietly();

    $this->artisan('media:abort-stale-uploads')->expectsOutput('Aborted 1 stale upload(s).')->assertSuccessful();

    expect($stale->refresh()->status)->toBe(MediaStatus::Failed)
        ->and($stale->failure)->toBe('abandoned')
        ->and($fresh->refresh()->status)->toBe(MediaStatus::Uploading);
});

it('keeps an upload alive while its parts are being signed', function (): void {
    $asset = MediaAsset::query()->findOrFail(startUpload('slow.mp4', 700 * MB)->json('id'));
    $asset->forceFill(['updated_at' => now()->subHours(23)])->saveQuietly();

    $this->postJson("/studio/uploads/{$asset->id}/parts", ['parts' => [5]])->assertOk();
    $this->artisan('media:abort-stale-uploads')->assertSuccessful();

    expect($asset->refresh()->status)->toBe(MediaStatus::Uploading);
});

it('shows the Studio upload screen with the drop zone and each file on its way', function (): void {
    $done = MediaAsset::query()->findOrFail(startUpload('golden-hour-diani.mp4', 1932735283)->json('id'));
    $done->forceFill(['status' => MediaStatus::Uploaded])->save();
    $stopped = MediaAsset::query()->findOrFail(startUpload('stopped.mov', 10 * MB)->json('id'));
    $stopped->forceFill(['updated_at' => now()->subMinutes(10)])->saveQuietly();
    $live = MediaAsset::query()->findOrFail(startUpload('still-sending.mp4', 10 * MB)->json('id'));
    $failed = MediaAsset::query()->findOrFail(startUpload('broken.mp4', 10 * MB)->json('id'));
    $failed->forceFill(['status' => MediaStatus::Failed])->save();

    $this->get('/studio/upload')
        ->assertOk()
        ->assertSee('New post')
        ->assertSee('Media is scanned, encrypted and watermarked before anyone can see it.')
        ->assertSee('Drop photos or videos here')
        ->assertSee('up to 20 GB per video, 200 MB per photo')
        ->assertSee('Uploads go straight to encrypted storage')
        ->assertSee('golden-hour-diani.mp4')
        ->assertSee('1.8 GB')
        ->assertSee('Waiting to scan')
        ->assertSee('Upload stopped. Choose the file again to upload it.')
        ->assertSee("The upload didn't finish. Remove it and try again.")
        ->assertDontSee('still-sending.mp4')
        ->assertSee('data-media-upload', false)
        ->assertSee('Upload &amp; schedule', false);

    expect($live->status)->toBe(MediaStatus::Uploading);
});

it('removes a stopped upload from the Studio screen', function (): void {
    $stopped = MediaAsset::query()->findOrFail(startUpload('stopped.mov', 10 * MB)->json('id'));
    $stopped->forceFill(['updated_at' => now()->subMinutes(10)])->saveQuietly();

    Livewire::test(UploadPage::class)
        ->assertSee('stopped.mov')
        ->call('remove', $stopped->id)
        ->assertDontSee('stopped.mov');

    expect($stopped->refresh()->status)->toBe(MediaStatus::Cancelled)
        ->and($this->storage->aborted)->toHaveCount(1);
});

it("cannot remove another creator's file from the Studio screen", function (): void {
    $asset = MediaAsset::query()->findOrFail(startUpload('mine.mp4', 10 * MB)->json('id'));

    $other = signedInFanWithMfa();
    creatorsWhoMayPublish([$other->id => true]);

    Livewire::test(UploadPage::class)->call('remove', $asset->id)->assertNotified('That upload was not found.');
    expect($asset->refresh()->status)->toBe(MediaStatus::Uploading);
});

it('writes sizes the way creators read them', function (int $bytes, string $label): void {
    expect(UploadPage::sizeLabel($bytes))->toBe($label);
})->with([
    [500, '500 bytes'],
    [1536, '1.5 KB'],
    [10 * MB, '10 MB'],
    [150 * MB, '150 MB'],
    [1932735283, '1.8 GB'],
    [20 * GB, '20 GB'],
]);

it('lets pages send upload parts to storage and show published images, and nothing else', function (): void {
    config([
        'fanfolio.media.storage.browser_endpoint' => 'https://storage.example:9000/some/path',
        'fanfolio.media.public_images_url' => 'https://images.example/fanfolio-public-images',
    ]);

    // Studio uploads, and the creator page set-up's profile photo (D-08) on a fan page.
    expect($this->get('/studio/upload')->headers->get('Content-Security-Policy'))->toContain("connect-src 'self' https://storage.example:9000;")
        ->and($this->get('/wallet')->headers->get('Content-Security-Policy'))
        ->toContain("connect-src 'self' https://storage.example:9000;")
        ->toContain("img-src 'self' data: blob: https://images.example;");

    config(['fanfolio.media.storage.browser_endpoint' => null]);
    expect($this->get('/studio/upload')->headers->get('Content-Security-Policy'))->toContain("connect-src 'self';");
});
