<?php

declare(strict_types=1);

namespace App\Modules\Media\Storage;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Psr\Http\Message\StreamInterface;

/**
 * S3-compatible storage: Cloudflare R2 in production, MinIO locally.
 *
 * Two clients, because a pre-signed URL is signed for the host it names: the server
 * talks to storage at its internal address, the browser at the one it can reach
 * (`browser_endpoint`). On R2 they are the same address.
 */
final readonly class S3ObjectStorage implements ObjectStorage
{
    public function __construct(
        private S3Client $server,
        private S3Client $browser,
    ) {}

    public static function fromConfig(): self
    {
        $text = static function (string $key): string {
            $value = config('fanfolio.media.storage.'.$key);

            return is_string($value) ? $value : '';
        };

        $client = static fn (string $endpoint): S3Client => new S3Client([
            'version' => '2006-03-01',
            'region' => config()->string('fanfolio.media.storage.region'),
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => config()->boolean('fanfolio.media.storage.path_style'),
            'credentials' => ['key' => $text('access_key_id'), 'secret' => $text('secret_access_key')],
        ]);

        $endpoint = $text('endpoint');
        $browser = $text('browser_endpoint');

        return new self($client($endpoint), $client($browser !== '' ? $browser : $endpoint));
    }

    public function start(string $bucket, string $key, string $contentType): string
    {
        try {
            $result = $this->server->createMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'ContentType' => $contentType]);
        } catch (S3Exception $e) {
            throw StorageFailed::because('could not start the upload', $e);
        }

        $id = $result->get('UploadId');

        if (! is_string($id) || $id === '') {
            throw StorageFailed::because('no upload id returned');
        }

        return $id;
    }

    public function signPart(string $bucket, string $key, string $uploadId, int $partNumber, int $ttlSeconds): string
    {
        $command = $this->browser->getCommand('UploadPart', [
            'Bucket' => $bucket,
            'Key' => $key,
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
        ]);

        return (string) $this->browser->createPresignedRequest($command, "+{$ttlSeconds} seconds")->getUri();
    }

    public function complete(string $bucket, string $key, string $uploadId, array $parts): void
    {
        try {
            $this->server->completeMultipartUpload([
                'Bucket' => $bucket,
                'Key' => $key,
                'UploadId' => $uploadId,
                'MultipartUpload' => [
                    'Parts' => array_map(static fn (array $part): array => ['PartNumber' => $part['part'], 'ETag' => $part['etag']], $parts),
                ],
            ]);
        } catch (S3Exception $e) {
            throw StorageFailed::because('could not join the parts', $e);
        }
    }

    public function abort(string $bucket, string $key, string $uploadId): void
    {
        try {
            $this->server->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $uploadId]);
        } catch (S3Exception $e) {
            if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                throw StorageFailed::because('could not abort the upload', $e);
            }
        }
    }

    public function size(string $bucket, string $key): ?int
    {
        try {
            $length = $this->server->headObject(['Bucket' => $bucket, 'Key' => $key])->get('ContentLength');
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404) {
                return null;
            }

            throw StorageFailed::because('could not read the object', $e);
        }

        return is_numeric($length) ? (int) $length : null;
    }

    public function delete(string $bucket, string $key): void
    {
        try {
            $this->server->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
        } catch (S3Exception $e) {
            throw StorageFailed::because('could not delete the object', $e);
        }
    }

    public function download(string $bucket, string $key, string $localPath): void
    {
        try {
            $this->server->getObject(['Bucket' => $bucket, 'Key' => $key, '@http' => ['sink' => $localPath]]);
        } catch (S3Exception $e) {
            throw StorageFailed::because('could not download the object', $e);
        }
    }

    public function copy(string $fromBucket, string $fromKey, string $toBucket, string $toKey): void
    {
        try {
            $this->server->copyObject([
                'Bucket' => $toBucket,
                'Key' => $toKey,
                'CopySource' => $fromBucket.'/'.rawurlencode($fromKey),
            ]);
        } catch (S3Exception $e) {
            throw StorageFailed::because('could not copy the object', $e);
        }
    }

    public function upload(string $bucket, string $key, string $localPath, string $contentType): void
    {
        try {
            $this->server->putObject(['Bucket' => $bucket, 'Key' => $key, 'SourceFile' => $localPath, 'ContentType' => $contentType]);
        } catch (S3Exception $e) {
            throw StorageFailed::because('could not store the object', $e);
        }
    }

    public function read(string $bucket, string $key): ?string
    {
        try {
            $body = $this->server->getObject(['Bucket' => $bucket, 'Key' => $key])->get('Body');

            return $body instanceof StreamInterface ? (string) $body : (is_string($body) ? $body : '');
        } catch (S3Exception $e) {
            if ($e->getStatusCode() === 404) {
                return null;
            }

            throw StorageFailed::because('could not read the object', $e);
        }
    }
}
