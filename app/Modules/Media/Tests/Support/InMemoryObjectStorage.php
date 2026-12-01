<?php

declare(strict_types=1);

namespace App\Modules\Media\Tests\Support;

use App\Modules\Media\Storage\ObjectStorage;
use App\Modules\Media\Storage\StorageFailed;

/**
 * Object storage for tests. Parts are "uploaded" by calling putPart(), as the browser
 * would with a signed URL; complete() checks the ETags like S3 does.
 */
final class InMemoryObjectStorage implements ObjectStorage
{
    /** @var array<string, array{bucket: string, key: string, type: string, parts: array<int, int>}> */
    public array $uploads = [];

    /** @var array<string, int> "bucket/key" => size */
    public array $objects = [];

    /** @var list<array{bucket: string, key: string, upload: string, part: int, ttl: int}> */
    public array $signed = [];

    /** @var list<string> */
    public array $aborted = [];

    /** @var array<string, string> "bucket/key" => bytes, for objects a test put() */
    public array $contents = [];

    private int $next = 0;

    /** An object with real bytes, as if uploaded (for the scan). */
    public function put(string $bucket, string $key, string $bytes): void
    {
        $this->objects["{$bucket}/{$key}"] = strlen($bytes);
        $this->contents["{$bucket}/{$key}"] = $bytes;
    }

    public function has(string $bucket, string $key): bool
    {
        return isset($this->objects["{$bucket}/{$key}"]);
    }

    public function download(string $bucket, string $key, string $localPath): void
    {
        if (! $this->has($bucket, $key)) {
            throw StorageFailed::because('NoSuchKey');
        }

        file_put_contents($localPath, $this->contents["{$bucket}/{$key}"] ?? '');
    }

    public function copy(string $fromBucket, string $fromKey, string $toBucket, string $toKey): void
    {
        if (! $this->has($fromBucket, $fromKey)) {
            throw StorageFailed::because('NoSuchKey');
        }

        $this->objects["{$toBucket}/{$toKey}"] = $this->objects["{$fromBucket}/{$fromKey}"];

        if (isset($this->contents["{$fromBucket}/{$fromKey}"])) {
            $this->contents["{$toBucket}/{$toKey}"] = $this->contents["{$fromBucket}/{$fromKey}"];
        }
    }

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
        unset($this->objects["{$bucket}/{$key}"], $this->contents["{$bucket}/{$key}"]);
    }

    /** @var array<string, string> "bucket/key" => content type, for objects upload() stored */
    public array $types = [];

    public function upload(string $bucket, string $key, string $localPath, string $contentType): void
    {
        $this->put($bucket, $key, (string) file_get_contents($localPath));
        $this->types["{$bucket}/{$key}"] = $contentType;
    }

    public function read(string $bucket, string $key): ?string
    {
        return $this->has($bucket, $key) ? ($this->contents["{$bucket}/{$key}"] ?? '') : null;
    }

    /** @return list<string> keys in a bucket, for assertions */
    public function keysIn(string $bucket): array
    {
        $keys = [];

        foreach (array_keys($this->objects) as $path) {
            if (str_starts_with($path, $bucket.'/')) {
                $keys[] = substr($path, strlen($bucket) + 1);
            }
        }

        sort($keys);

        return $keys;
    }
}
