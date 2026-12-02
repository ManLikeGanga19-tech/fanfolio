<?php

declare(strict_types=1);

use App\Modules\Media\Actions\ScanMedia;
use App\Modules\Media\Contracts\Data\Classification;
use App\Modules\Media\Contracts\Data\ClassifierVerdict;
use App\Modules\Media\Enums\MediaKind;
use App\Modules\Media\Enums\MediaPurpose;
use App\Modules\Media\Enums\MediaStatus;
use App\Modules\Media\Events\MediaNeedsReview;
use App\Modules\Media\Events\MediaQuarantined;
use App\Modules\Media\Events\MediaScanned;
use App\Modules\Media\Events\MediaUploaded;
use App\Modules\Media\Filament\Studio\UploadPage;
use App\Modules\Media\Gateways\Fake\FakeMalwareScanner;
use App\Modules\Media\Jobs\ProcessPostMedia;
use App\Modules\Media\Jobs\PublishImage;
use App\Modules\Media\Jobs\ScanUpload;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Support\PerceptualHash;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\RecordingAuditLog;

// M4 PR 2a: the safety scan (spec "Upload to publish" step 3, rule 5, SEC-09, D-28). Object
// storage is in memory and FFmpeg is faked; MediaProbeTest runs the real FFmpeg. The cases
// Trust & Safety opens from these events are tested in TrustSafety's MediaCasesTest.

const INGEST = 'fanfolio-ingest';
const QUARANTINE = 'fanfolio-quarantine';

beforeEach(function (): void {
    $this->storage = fakeMediaStorage();
    $this->audit = RecordingAuditLog::swap();
    $this->creator = signedInFanWithMfa();
    creatorsWhoMayPublish([$this->creator->id => true]);
    $this->frame = str_repeat("\x40\xC0", 512);
    probeSees(MediaKind::Video, $this->frame);
    Event::fake([MediaScanned::class, MediaQuarantined::class, MediaNeedsReview::class]);
});

/** FFmpeg, faked: what ffprobe says the file is, and the frame ffmpeg samples. */
function probeSees(MediaKind $kind, string $frame = ''): void
{
    $format = match ($kind) {
        MediaKind::Video => ['format_name' => 'mov,mp4', 'duration' => '42.5'],
        MediaKind::Image => ['format_name' => 'png_pipe'],
        MediaKind::Audio => ['format_name' => 'mp3', 'duration' => '61'],
    };
    $streams = $kind === MediaKind::Audio ? [['codec_type' => 'audio']] : [['codec_type' => 'video', 'width' => 1280, 'height' => 720]];

    Process::fake([
        '*ffprobe*' => Process::result((string) json_encode(['format' => $format, 'streams' => $streams])),
        '*ffmpeg*' => Process::result($frame),
    ]);
}

/** An upload that finished, with real bytes in the ingest bucket. */
function uploadedFile(string $ownerId, string $bytes = 'test video bytes'): MediaAsset
{
    $asset = new MediaAsset;
    $id = strtolower((string) Str::ulid());
    $asset->forceFill([
        'id' => $id,
        'owner_id' => $ownerId,
        'kind' => MediaKind::Video,
        'status' => MediaStatus::Uploaded,
        'filename' => 'clip.mp4',
        'mime' => 'video/mp4',
        'size_bytes' => strlen($bytes),
        'part_bytes' => 64 * 1024 * 1024,
        'part_count' => 1,
        'original_key' => MediaAsset::originalKeyFor($id),
        'uploaded_at' => now(),
    ])->save();
    test()->storage->put(INGEST, $asset->original_key, $bytes);

    return $asset;
}

function scan(MediaAsset $asset): MediaAsset
{
    app(ScanMedia::class)->handle($asset->id);

    return $asset->refresh();
}

it('queues every finished upload for the scan on the media worker pool', function (): void {
    Queue::fake();

    MediaUploaded::dispatch('01jmedia', $this->creator->id, 'video', 'post');

    Queue::assertPushedOn('scan', ScanUpload::class, fn (ScanUpload $job): bool => $job->mediaId === '01jmedia');
});

it('passes a clean file on to processing, with its hashes and size', function (): void {
    $asset = scan(uploadedFile($this->creator->id, 'clean bytes'));

    expect($asset->status)->toBe(MediaStatus::Processing)
        ->and($asset->sha256)->toBe(hash('sha256', 'clean bytes'))
        ->and($asset->phash)->toBe(PerceptualHash::of($this->frame))
        ->and([$asset->width, $asset->height, $asset->duration_s])->toBe([1280, 720, 43])
        ->and($asset->scanned_at)->not->toBeNull()
        ->and($asset->scan)->toMatchArray(['malware' => 'clean', 'hash' => 'clear', 'classifier' => ['verdict' => 'allow', 'minor_bps' => 0, 'nudity_bps' => 0]])
        // Rule 5: the scan never writes anything to the media bucket.
        ->and(array_filter(array_keys($this->storage->objects), fn (string $k): bool => str_starts_with($k, 'fanfolio-media/')))->toBe([]);

    Event::assertDispatched(MediaScanned::class, fn (MediaScanned $e): bool => $e->mediaId === $asset->id && $e->kind === 'video');
    Event::assertNotDispatched(MediaQuarantined::class);
    Event::assertNotDispatched(MediaNeedsReview::class);
});

it('rejects and deletes a file that fails the malware scan, before anything parses it', function (): void {
    $asset = scan(uploadedFile($this->creator->id, 'X5O!P%@AP '.FakeMalwareScanner::EICAR_MARKER));

    expect($asset->status)->toBe(MediaStatus::Rejected)
        ->and($asset->failure)->toBe('malware')
        ->and($this->storage->has(INGEST, $asset->original_key))->toBeFalse()
        ->and($this->audit->has('media.rejected', $asset->id))->toBeTrue();
    Process::assertNothingRan();
    Event::assertNotDispatched(MediaScanned::class);
});

it('rejects files FFmpeg cannot read, and files that are not what their name says', function (): void {
    Process::fake(['*ffprobe*' => Process::result('', 'Invalid data', 1)]);
    expect(scan(uploadedFile($this->creator->id))->failure)->toBe('unreadable');

    probeSees(MediaKind::Audio);
    $asset = scan(uploadedFile($this->creator->id, 'actually audio'));
    expect($asset->status)->toBe(MediaStatus::Rejected)
        ->and($asset->failure)->toBe('type_mismatch')
        ->and($this->storage->has(INGEST, $asset->original_key))->toBeFalse();
    Event::assertNotDispatched(MediaScanned::class);
});

it('quarantines a child-abuse hash match: locked away and never processed (SEC-09)', function (string $matchOn): void {
    $bytes = 'known test bytes';
    fakeAbuseHashes()->addKnownHash($matchOn === 'sha256' ? hash('sha256', $bytes) : PerceptualHash::of($this->frame));

    $asset = scan(uploadedFile($this->creator->id, $bytes));

    expect($asset->status)->toBe(MediaStatus::Quarantined)
        ->and($asset->failure)->toBe('hash_match')
        ->and($this->storage->has(INGEST, $asset->original_key))->toBeFalse()
        ->and($this->storage->has(QUARANTINE, $asset->original_key))->toBeTrue()
        ->and($this->audit->has('media.quarantined', $asset->id))->toBeTrue();
    Event::assertDispatched(MediaQuarantined::class, fn (MediaQuarantined $e): bool => $e->mediaId === $asset->id
        && $e->ownerId === $this->creator->id && $e->reason === 'hash_match' && str_starts_with((string) $e->matchRef, 'fake_match_'));
    Event::assertNotDispatched(MediaScanned::class);
})->with(['sha256', 'perceptual hash' => 'phash']);

it('takes known-safe test hashes from config for local walk-throughs', function (): void {
    config(['fanfolio.fake.abuse_hashes' => [hash('sha256', 'configured test bytes')]]);

    expect(scan(uploadedFile($this->creator->id, 'configured test bytes'))->status)->toBe(MediaStatus::Quarantined);
});

it('quarantines an apparent minor and sends an unclear file to review', function (): void {
    $minor = uploadedFile($this->creator->id, 'one');
    $unclear = uploadedFile($this->creator->id, 'two');
    fakeClassifier()
        ->willReturn($minor->original_key, new Classification(ClassifierVerdict::Block, 9_700, 0))
        ->willReturn($unclear->original_key, new Classification(ClassifierVerdict::Review, 3_000, 5_000));

    $minor = scan($minor);
    expect($minor->status)->toBe(MediaStatus::Quarantined)
        ->and($minor->failure)->toBe('apparent_minor')
        ->and($this->storage->has(QUARANTINE, $minor->original_key))->toBeTrue();
    Event::assertDispatched(MediaQuarantined::class, fn (MediaQuarantined $e): bool => $e->mediaId === $minor->id && $e->reason === 'apparent_minor');

    $unclear = scan($unclear);
    expect($unclear->status)->toBe(MediaStatus::Review)
        ->and($unclear->failure)->toBe('classifier')
        ->and($this->storage->has(INGEST, $unclear->original_key))->toBeTrue()
        ->and($this->audit->has('media.review', $unclear->id))->toBeTrue();
    Event::assertDispatched(MediaNeedsReview::class, fn (MediaNeedsReview $e): bool => $e->mediaId === $unclear->id && $e->reason === 'classifier');
});

it('keeps one copy when a creator uploads the same file again (D-28)', function (): void {
    $first = scan(uploadedFile($this->creator->id, 'same bytes'));
    $again = scan(uploadedFile($this->creator->id, 'same bytes'));

    expect($first->status)->toBe(MediaStatus::Processing)
        ->and($again->status)->toBe(MediaStatus::Removed)
        ->and($again->failure)->toBe('duplicate')
        ->and($again->scan['duplicate_of'] ?? null)->toBe($first->id)
        ->and($again->sha256)->toBeNull()
        ->and($this->storage->has(INGEST, $again->original_key))->toBeFalse();
    Event::assertNotDispatched(MediaNeedsReview::class);
});

it("sends another creator's identical file to review as possible stolen content (D-28)", function (): void {
    $original = scan(uploadedFile($this->creator->id, 'their bytes'));
    $other = signedInFanWithMfa();

    $copy = scan(uploadedFile($other->id, 'their bytes'));

    expect($copy->status)->toBe(MediaStatus::Review)
        ->and($copy->failure)->toBe('duplicate')
        ->and($copy->scan['duplicate_of'] ?? null)->toBe($original->id);
    Event::assertDispatched(MediaNeedsReview::class, fn (MediaNeedsReview $e): bool => $e->mediaId === $copy->id && $e->ownerId === $other->id && $e->reason === 'duplicate');
});

it('scans each upload once, however often the job runs', function (): void {
    fakeAbuseHashes()->addKnownHash(hash('sha256', 'repeat'));
    $asset = uploadedFile($this->creator->id, 'repeat');

    scan($asset);
    scan($asset);

    Event::assertDispatchedTimes(MediaQuarantined::class, 1);
});

it('leaves files alone that are not waiting for a scan', function (MediaStatus $status): void {
    $asset = uploadedFile($this->creator->id);
    $asset->forceFill(['status' => $status])->save();

    expect(scan($asset)->status)->toBe($status);
    Process::assertNothingRan();
})->with([MediaStatus::Uploading, MediaStatus::Cancelled, MediaStatus::Processing, MediaStatus::Quarantined]);

it('picks a scan back up after a crash, and marks it failed when retries run out', function (): void {
    $asset = uploadedFile($this->creator->id);
    $asset->forceFill(['status' => MediaStatus::Scanning])->save();
    expect(scan($asset)->status)->toBe(MediaStatus::Processing);

    $stuck = uploadedFile($this->creator->id, 'stuck');
    $stuck->forceFill(['status' => MediaStatus::Scanning])->save();
    new ScanUpload($stuck->id)->failed(new RuntimeException('storage down'));
    expect($stuck->refresh()->status)->toBe(MediaStatus::Failed)->and($stuck->failure)->toBe('scan_failed');
});

it('queues the scan again for uploads that waited too long, and only those', function (): void {
    Queue::fake();
    $missed = uploadedFile($this->creator->id, 'missed');
    $missed->forceFill(['updated_at' => now()->subMinutes(11)])->saveQuietly();
    uploadedFile($this->creator->id, 'just arrived');
    $processing = uploadedFile($this->creator->id, 'moving');
    $processing->forceFill(['status' => MediaStatus::Processing, 'updated_at' => now()->subMinutes(30)])->saveQuietly();

    $this->artisan('media:requeue-scans')->expectsOutput('Queued 1 file(s) again.')->assertSuccessful();

    Queue::assertPushedOn('scan', ScanUpload::class, fn (ScanUpload $job): bool => $job->mediaId === $missed->id);
    Queue::assertPushed(ScanUpload::class, 1);
    Queue::assertNotPushed(ProcessPostMedia::class);
});

it('queues processing again when it has written no progress for an hour', function (): void {
    Queue::fake();
    $post = uploadedFile($this->creator->id, 'stalled post');
    $post->forceFill(['status' => MediaStatus::Processing, 'updated_at' => now()->subMinutes(61)])->saveQuietly();
    $avatar = uploadedFile($this->creator->id, 'stalled avatar');
    $avatar->forceFill(['status' => MediaStatus::Processing, 'purpose' => MediaPurpose::Avatar, 'updated_at' => now()->subMinutes(61)])->saveQuietly();

    $this->artisan('media:requeue-scans')->expectsOutput('Queued 2 file(s) again.')->assertSuccessful();

    Queue::assertPushedOn('media', ProcessPostMedia::class, fn (ProcessPostMedia $job): bool => $job->mediaId === $post->id);
    Queue::assertPushedOn('media', PublishImage::class, fn (PublishImage $job): bool => $job->mediaId === $avatar->id);
});

it('runs the scan from the queued job', function (): void {
    $asset = uploadedFile($this->creator->id);

    app()->call([new ScanUpload($asset->id), 'handle']);

    expect($asset->refresh()->status)->toBe(MediaStatus::Processing)
        ->and(new ScanUpload($asset->id)->uniqueId())->toBe($asset->id);
});

it('tells the creator what the scan decided, and lets them clear what went nowhere', function (): void {
    $passed = scan(uploadedFile($this->creator->id, 'ok'));
    $malware = scan(uploadedFile($this->creator->id, FakeMalwareScanner::EICAR_MARKER));
    $duplicate = scan(uploadedFile($this->creator->id, 'ok'));
    fakeAbuseHashes()->addKnownHash(hash('sha256', 'matched'));
    $quarantined = scan(uploadedFile($this->creator->id, 'matched'));
    $review = uploadedFile($this->creator->id, 'unsure');
    fakeClassifier()->willReturn($review->original_key, new Classification(ClassifierVerdict::Review, 1, 1));
    scan($review);
    $failed = uploadedFile($this->creator->id, 'broken');
    $failed->forceFill(['status' => MediaStatus::Failed, 'failure' => 'scan_failed'])->save();

    Livewire::test(UploadPage::class)
        ->assertSee('✓ Scanned')
        ->assertSee('Transcoding')
        ->assertSee('This file failed the security scan and was deleted.')
        ->assertSee('Already uploaded')
        ->assertSee("This file can't be used on FanFolio.", false)
        ->assertSee('In review')
        ->assertSee("The safety scan didn't finish. Remove it and upload the file again.")
        ->call('remove', $malware->id)
        ->call('remove', $duplicate->id)
        ->assertDontSee('This file failed the security scan and was deleted.')
        ->assertDontSee('Already uploaded')
        ->call('remove', $quarantined->id)
        ->assertNotified('This upload has already finished or stopped.');

    expect($quarantined->refresh()->status)->toBe(MediaStatus::Quarantined)
        ->and($passed->refresh()->status)->toBe(MediaStatus::Processing);
});

it('explains files FFmpeg could not read, and files of the wrong type', function (): void {
    Process::fake(['*ffprobe*' => Process::result('', '', 1)]);
    scan(uploadedFile($this->creator->id, 'unreadable'));
    probeSees(MediaKind::Audio);
    scan(uploadedFile($this->creator->id, 'wrong type'));

    Livewire::test(UploadPage::class)
        ->assertSee("We couldn't read this file. Export it as MP4, JPG, PNG or MP3 and upload it again.")
        ->assertSee("This file isn't the type its name says. Export it again and upload it.");
});
