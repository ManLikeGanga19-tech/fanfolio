<?php

declare(strict_types=1);

namespace App\Modules\Media\Storage;

/**
 * The media buckets: multipart uploads straight from the browser (spec "Direct upload"),
 * so files never pass through the app servers, and the worker's reads, copies and deletes.
 * R2 in production, MinIO locally; tests use an in-memory copy. Private to the Media module.
 */
interface ObjectStorage
{
    /** Starts an upload and returns its upload id. */
    public function start(string $bucket, string $key, string $contentType): string;

    /** A URL the browser PUTs one part to, valid for $ttlSeconds. */
    public function signPart(string $bucket, string $key, string $uploadId, int $partNumber, int $ttlSeconds): string;

    /**
     * Joins the parts into one object.
     *
     * @param  list<array{part: int, etag: string}>  $parts  in part order
     *
     * @throws StorageFailed when storage refuses (a missing part or a wrong ETag)
     */
    public function complete(string $bucket, string $key, string $uploadId, array $parts): void;

    /** Deletes the parts of an unfinished upload. Safe to call twice. */
    public function abort(string $bucket, string $key, string $uploadId): void;

    /** The object's size in bytes, or null when it does not exist. */
    public function size(string $bucket, string $key): ?int;

    /** Deletes an object. Safe to call when it is already gone. */
    public function delete(string $bucket, string $key): void;

    /**
     * Streams an object to a local file (the media worker's scratch space).
     *
     * @throws StorageFailed when the object cannot be read
     */
    public function download(string $bucket, string $key, string $localPath): void;

    /**
     * Copies an object to another bucket, storage side (nothing passes through the app).
     *
     * @throws StorageFailed when storage refuses
     */
    public function copy(string $fromBucket, string $fromKey, string $toBucket, string $toKey): void;

    /**
     * Stores a local file the worker made (a preview, later a rendition).
     *
     * @throws StorageFailed when storage refuses
     */
    public function upload(string $bucket, string $key, string $localPath, string $contentType): void;

    /** A small object's bytes (a preview still), or null when it does not exist. */
    public function read(string $bucket, string $key): ?string;
}
