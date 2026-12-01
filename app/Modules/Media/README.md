# Media module

Upload, scan, transcode, package, DRM keys, watermark and playback sessions.

- **Owns tables:** `media_assets`, `media_renditions`, `drm_keys`, `playback_sessions`
- **Publishes events:** `MediaScanned`, `MediaTranscoded`
- **Public surface:** `App\Modules\Media\Contracts\*` and `App\Modules\Media\Events\*`. Everything else is private to this module.

Other modules must not read or write these tables or use this module's models; architecture tests enforce this. Domain events implement `ShouldDispatchAfterCommit`.

## Uploads (M4 PR 1)

- `POST /studio/uploads` `{filename, size}` starts a multipart upload in the private ingest bucket and returns `{id, kind, part_bytes, part_count}`. Only creators who may publish (`CreatorEligibility::canPublish`) with MFA.
- `POST /studio/uploads/{id}/parts` `{parts: [1, 2, ...]}` signs up to 10 part URLs, each valid 15 minutes (D-29: signed only when needed, so long uploads never meet an expired URL).
- `POST /studio/uploads/{id}/complete` `{parts: [{part, etag}]}` joins the parts, checks the size, and fires `MediaUploaded` (the scan starts from it in PR 2).
- `DELETE /studio/uploads/{id}` stops an upload (its parts are deleted) or clears a failed one.
- Errors are problem+json with a stable `code`: `not_allowed`, `not_found`, `invalid_request`, `unsupported_type`, `too_large`, `too_many_uploads`, `upload_closed`, `upload_incomplete`. Another creator's upload is always `not_found` (SEC-06). Rate-limited per account (SEC-14).
- Limits (D-29, `fanfolio.media.limits`): 20 GB per video, 200 MB per photo, 2 GB per audio file, 50 files in flight. Parts are 64 MB.
- `media:abort-stale-uploads` (hourly) aborts uploads untouched for 24 hours; an R2 lifecycle rule (Terraform) catches anything left after 2 days.
- Storage: `Storage\MultipartUploads`, with `S3MultipartUploads` for R2 and MinIO. Locally the browser uploads to MinIO at `R2_BROWSER_ENDPOINT` (`http://localhost:9000`), and `minio-init` creates the buckets.

See `docs/backend-spec.md` for the module's rules.
