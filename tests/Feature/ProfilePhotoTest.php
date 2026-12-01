<?php

declare(strict_types=1);

use App\Modules\Creators\Models\Creator;
use App\Modules\Media\Actions\PublishProfileImage;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaScanned;
use App\Modules\Media\Events\ProfileImageReady;
use App\Modules\Media\Jobs\PublishImage;
use App\Modules\Media\Models\MediaAsset;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\RecordingAuditLog;

// Decision D-08 (M4 PR 2d): the creator's profile photo is uploaded straight to private
// storage, scanned like everything else (rule 5), and only then published as a public image.

beforeEach(function (): void {
    $this->storage = fakeMediaStorage();
    $this->audit = RecordingAuditLog::swap();
});

/** A profile photo that passed the scan, its original in ingest. */
function scannedPhoto(string $ownerId, string $bytes): MediaAsset
{
    $id = strtolower((string) Str::ulid());
    $asset = new MediaAsset;
    $asset->forceFill([
        'id' => $id, 'owner_id' => $ownerId, 'kind' => MediaKind::Image, 'purpose' => MediaPurpose::Avatar,
        'status' => MediaStatus::Processing, 'filename' => 'me.png', 'mime' => 'image/png',
        'size_bytes' => strlen($bytes), 'part_bytes' => 64 * 1024 * 1024, 'part_count' => 1,
        'original_key' => MediaAsset::originalKeyFor($id),
    ])->save();
    test()->storage->put('fanfolio-ingest', $asset->original_key, $bytes);

    return $asset;
}

it('lets someone setting up a creator page upload a photo, but not post media', function (): void {
    $fan = signedInFan();

    $this->postJson('/studio/uploads', ['filename' => 'me.jpg', 'size' => 2_000_000, 'purpose' => 'avatar'])
        ->assertCreated()->assertJson(['kind' => 'image']);
    $this->postJson('/studio/uploads', ['filename' => 'clip.mp4', 'size' => 2_000_000, 'purpose' => 'avatar'])
        ->assertStatus(422)->assertJson(['title' => 'Choose a photo: JPG, PNG, WebP, HEIC or AVIF.']);
    $this->postJson('/studio/uploads', ['filename' => 'me.jpg', 'size' => 2_000_000])->assertForbidden();
    $this->postJson('/studio/uploads', ['filename' => 'me.jpg', 'size' => 2_000_000, 'purpose' => 'banner'])->assertStatus(422);

    $photo = MediaAsset::query()->where('owner_id', $fan->id)->sole();
    expect($photo->purpose)->toBe(MediaPurpose::Avatar);

    // The rest of the upload follows the photo's own rule.
    $this->postJson("/studio/uploads/{$photo->id}/parts", ['parts' => [1]])->assertOk();
});

it('publishes a scanned photo, and leaves post media to transcoding', function (): void {
    Queue::fake();

    event(new MediaScanned('01jphoto', anAccount(), 'image', 'avatar'));
    event(new MediaScanned('01jpost', anAccount(), 'video', 'post'));

    Queue::assertPushedOn('media', PublishImage::class, fn (PublishImage $job): bool => $job->mediaId === '01jphoto');
    Queue::assertPushed(PublishImage::class, 1);
});

it('crops, strips and publishes the photo, then shows it on the creator page', function (): void {
    $user = signedInFanWithMfa();
    $creator = Creator::factory()->create(['user_id' => $user->id]);
    $png = sys_get_temp_dir().'/ff-photo-'.bin2hex(random_bytes(4)).'.png';
    Process::run(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc=size=1200x800', '-frames:v', '1', $png])->throw();
    $asset = scannedPhoto($user->id, (string) file_get_contents($png));
    unlink($png);

    app(PublishProfileImage::class)->handle($asset->id);

    $key = 'avatars/'.$asset->id.'.jpg';
    expect($asset->refresh()->status)->toBe(MediaStatus::Ready)
        ->and($this->storage->has('fanfolio-public-images', $key))->toBeTrue()
        ->and($this->storage->has('fanfolio-ingest', $asset->original_key))->toBeFalse();

    $published = sys_get_temp_dir().'/ff-check-'.bin2hex(random_bytes(4)).'.jpg';
    file_put_contents($published, (string) $this->storage->read('fanfolio-public-images', $key));
    expect(array_slice(getimagesize($published) ?: [], 0, 2))->toBe([512, 512]);
    unlink($published);

    $url = 'http://localhost:9000/fanfolio-public-images/'.$key;
    expect($creator->refresh()->avatar_url)->toBe($url)
        ->and($this->audit->has('creator.photo_changed', $creator->id))->toBeTrue();
    $this->get('/creator/profile')->assertOk()->assertSee($url, false)->assertSee('Tap the photo to change it.');
})->skip(fn (): bool => ! Process::run(['which', 'ffmpeg'])->successful(), 'FFmpeg is not installed here (the media worker image and CI have it).');

it('marks the photo failed when FFmpeg cannot make the image, and publishes nothing', function (): void {
    Event::fake([ProfileImageReady::class]);
    Process::fake(['*ffmpeg*' => Process::result('', 'bad', 1)]);
    $asset = scannedPhoto(anAccount(), 'not really a photo');

    app(PublishProfileImage::class)->handle($asset->id);

    expect($asset->refresh()->status)->toBe(MediaStatus::Failed)
        ->and($asset->failure)->toBe('image_failed')
        ->and($this->storage->keysIn('fanfolio-public-images'))->toBe([]);
    Event::assertNotDispatched(ProfileImageReady::class);
});

it('never publishes post media or a file that is not ready to', function (): void {
    $asset = scannedPhoto(anAccount(), 'bytes');
    $asset->forceFill(['purpose' => MediaPurpose::Post])->save();
    app(PublishProfileImage::class)->handle($asset->id);

    $review = scannedPhoto(anAccount(), 'more bytes');
    $review->forceFill(['status' => MediaStatus::Review])->save();
    app(PublishProfileImage::class)->handle($review->id);

    expect($this->storage->keysIn('fanfolio-public-images'))->toBe([])
        ->and($asset->refresh()->status)->toBe(MediaStatus::Processing);
});

it('keeps a photo for an account with no creator page yet', function (): void {
    event(new ProfileImageReady('01jphoto', anAccount(), 'avatar', 'http://localhost:9000/x.jpg'));

    expect(Creator::query()->whereNotNull('avatar_url')->count())->toBe(0);
});

it('shows the camera circle and how to add a photo before there is one', function (): void {
    $user = signedInFanWithMfa();
    Creator::factory()->create(['user_id' => $user->id]);

    $this->get('/creator/profile')->assertOk()
        ->assertSee("Shown on your page and in fans' feeds. Tap the circle to add one.")
        ->assertSee('data-photo-upload', false)
        ->assertSee('aria-label="Add a profile photo"', false);
});

it('keeps profile photos out of the Studio post uploads', function (): void {
    $user = signedInFanWithMfa();
    creatorsWhoMayPublish([$user->id => true]);
    scannedPhoto($user->id, 'photo bytes')->forceFill(['filename' => 'my-face.png'])->save();

    $this->get('/studio/upload')->assertOk()->assertDontSee('my-face.png');
});
