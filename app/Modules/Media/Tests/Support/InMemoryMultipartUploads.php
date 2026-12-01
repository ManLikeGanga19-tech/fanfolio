<?php

declare(strict_types=1);

namespace App\Modules\Media\Tests\Support;

use App\Modules\Media\Storage\MultipartUploads;
use App\Modules\Media\Storage\StorageFailed;

/**
 * Object storage for tests. Parts are "uploaded" by calling putPart(), as the browser
 * would with a signed URL; complete() checks the ETags like S3 does.
 */
final class InMemoryMultipartUploads implements MultipartUploads
{
    /** @var array<string, array{bucket: string, key: string, type: string, parts: array<int, int>}> */
    public array $uploads = [];

    /** @var array<string, int> "bucket/key" => size */
    public array $objects = [];

    /** @var list<array{bucket: string, key: string, upload: string, part: int, ttl: int}> */
    public array $signed = [];

    /** @var list<string> */
    public array $aborted = [];

    private int $next = 0;

    public function start(string $bucket, string $key, string $contentType): string
    {
        $id = 'upload-'.++$this->next;
        $this->uploads[$id] = ['bucket' => $bucket, 'key' => $key, 'type' => $contentType, 'parts' => []];

        return $id;
    }

    public function signPart(string $bucket, string $key, string $uploadId, int $partNumber, int $ttlSeconds): string
    {
        $this->signed[] = ['bucket' => $bucket, 'key' => $key, 'upload' => $uploadId, 'part' => $partNumber, 'ttl' => $ttlSeconds];

        return "https://storage.test/{$bucket}/{$key}?uploadId={$uploadId}&partNumber={$partNumber}";
    }

    /** The browser sending one part; returns its ETag. */
    public function putPart(string $uploadId, int $partNumber, int $bytes): string
    {
        $this->uploads[$uploadId]['parts'][$partNumber] = $bytes;

        return self::etag($uploadId, $partNumber);
    }

    public static function etag(string $uploadId, int $partNumber): string
    {
        return '"'.md5($uploadId.':'.$partNumber).'"';
    }

    public function complete(string $bucket, string $key, string $uploadId, array $parts): void
    {
        $upload = $this->uploads[$uploadId] ?? throw StorageFailed::because('NoSuchUpload');
        $size = 0;

        foreach ($parts as $part) {
            if (! isset($upload['parts'][$part['part']]) || $part['etag'] !== self::etag($uploadId, $part['part'])) {
                throw StorageFailed::because('InvalidPart');
            }

            $size += $upload['parts'][$part['part']];
        }

        $this->objects["{$bucket}/{$key}"] = $size;
        unset($this->uploads[$uploadId]);
    }

    public function abort(string $bucket, string $key, string $uploadId): void
    {
        $this->aborted[] = $uploadId;
        unset($this->uploads[$uploadId]);
    }

    public function size(string $bucket, string $key): ?int
    {
        return $this->objects["{$bucket}/{$key}"] ?? null;
    }

    public function delete(string $bucket, string $key): void
    {
        unset($this->objects["{$bucket}/{$key}"]);
    }
}
