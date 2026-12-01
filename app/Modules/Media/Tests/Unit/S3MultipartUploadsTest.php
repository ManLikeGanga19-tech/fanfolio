<?php

declare(strict_types=1);

use App\Modules\Media\Storage\S3MultipartUploads;
use App\Modules\Media\Storage\StorageFailed;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response;

// The S3-compatible storage used with R2 and MinIO, against the AWS SDK's mock handler:
// the right calls go out, and storage errors become StorageFailed.

function s3Client(string $endpoint, ?MockHandler $handler = null): S3Client
{
    return new S3Client([
        'version' => '2006-03-01',
        'region' => 'auto',
        'endpoint' => $endpoint,
        'use_path_style_endpoint' => true,
        'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
        'handler' => $handler ?? new MockHandler,
    ]);
}

function s3Error(string $code, int $status): Closure
{
    return static fn (CommandInterface $command): S3Exception => new S3Exception($code, $command, [
        'code' => $code,
        'response' => new Response($status),
    ]);
}

beforeEach(function (): void {
    $this->mock = new MockHandler;
    $this->storage = new S3MultipartUploads(s3Client('http://minio:9000', $this->mock), s3Client('http://localhost:9000'));
});

it('starts an upload with the content type and returns its id', function (): void {
    $this->mock->append(function (CommandInterface $command): Result {
        expect($command->getName())->toBe('CreateMultipartUpload')
            ->and($command['Bucket'])->toBe('fanfolio-ingest')
            ->and($command['Key'])->toBe('01jasset/original')
            ->and($command['ContentType'])->toBe('video/mp4');

        return new Result(['UploadId' => 'up-1']);
    });

    expect($this->storage->start('fanfolio-ingest', '01jasset/original', 'video/mp4'))->toBe('up-1');
});

it('fails when storage gives no upload id or refuses', function (): void {
    $this->mock->append(new Result([]));
    expect(fn () => $this->storage->start('b', 'k', 'video/mp4'))->toThrow(StorageFailed::class);

    $this->mock->append(s3Error('AccessDenied', 403));
    expect(fn () => $this->storage->start('b', 'k', 'video/mp4'))->toThrow(StorageFailed::class);
});

it('signs part URLs for the address the browser uses, expiring as asked', function (): void {
    $url = $this->storage->signPart('fanfolio-ingest', '01jasset/original', 'up-1', 3, 900);

    expect($url)->toStartWith('http://localhost:9000/fanfolio-ingest/01jasset/original?')
        ->toContain('partNumber=3')
        ->toContain('uploadId=up-1')
        ->toContain('X-Amz-Expires=900')
        ->toContain('X-Amz-Signature=');
});

it('joins the parts in order with their ETags', function (): void {
    $this->mock->append(function (CommandInterface $command): Result {
        expect($command->getName())->toBe('CompleteMultipartUpload')
            ->and($command['UploadId'])->toBe('up-1')
            ->and($command['MultipartUpload'])->toBe(['Parts' => [['PartNumber' => 1, 'ETag' => '"a"'], ['PartNumber' => 2, 'ETag' => '"b"']]]);

        return new Result([]);
    });

    $this->storage->complete('b', 'k', 'up-1', [['part' => 1, 'etag' => '"a"'], ['part' => 2, 'etag' => '"b"']]);
    expect($this->mock->count())->toBe(0);

    $this->mock->append(s3Error('InvalidPart', 400));
    expect(fn () => $this->storage->complete('b', 'k', 'up-1', [['part' => 1, 'etag' => '"x"']]))->toThrow(StorageFailed::class);
});

it('aborts an upload, and treats one already gone as done', function (): void {
    $this->mock->append(new Result([]), s3Error('NoSuchUpload', 404), s3Error('AccessDenied', 403));

    $this->storage->abort('b', 'k', 'up-1');
    $this->storage->abort('b', 'k', 'up-1');
    expect(fn () => $this->storage->abort('b', 'k', 'up-1'))->toThrow(StorageFailed::class);
});

it('reads an object size, null when missing', function (): void {
    $this->mock->append(new Result(['ContentLength' => 157286400]), s3Error('NotFound', 404), s3Error('AccessDenied', 403), new Result([]));

    expect($this->storage->size('b', 'k'))->toBe(157286400)
        ->and($this->storage->size('b', 'k'))->toBeNull();
    expect(fn () => $this->storage->size('b', 'k'))->toThrow(StorageFailed::class);
    expect($this->storage->size('b', 'k'))->toBeNull();
});

it('deletes objects', function (): void {
    $this->mock->append(function (CommandInterface $command): Result {
        expect($command->getName())->toBe('DeleteObject');

        return new Result([]);
    }, s3Error('AccessDenied', 403));

    $this->storage->delete('b', 'k');
    expect(fn () => $this->storage->delete('b', 'k'))->toThrow(StorageFailed::class);
});

it('builds both clients from config', function (): void {
    config([
        'fanfolio.media.storage.endpoint' => 'http://minio:9000',
        'fanfolio.media.storage.browser_endpoint' => 'http://localhost:9000',
    ]);

    $url = S3MultipartUploads::fromConfig()->signPart('fanfolio-ingest', 'k', 'up-1', 1, 60);
    expect($url)->toStartWith('http://localhost:9000/fanfolio-ingest/k?');

    config(['fanfolio.media.storage.browser_endpoint' => '']);
    expect(S3MultipartUploads::fromConfig()->signPart('fanfolio-ingest', 'k', 'up-1', 1, 60))->toStartWith('http://minio:9000/');
});
