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
- Storage: `Storage\ObjectStorage`, with `S3ObjectStorage` for R2 and MinIO. Locally the browser uploads to MinIO at `R2_BROWSER_ENDPOINT` (`http://localhost:9000`), and `minio-init` creates the buckets.

## The safety scan (M4 PR 2a)

`MediaUploaded` queues `Jobs\ScanUpload` on the **`scan`** queue, worked by the `media-worker` container (the app plus FFmpeg; `queue:work redis --queue=scan,media`). `Actions\ScanMedia` then:

1. downloads the original from ingest and runs `MalwareScanner` before anything parses it: infected → `rejected` (`malware`), deleted;
2. reads what the file really is with `Support\MediaProbe` (ffprobe): unreadable → `rejected` (`unreadable`); a different kind from its name → `rejected` (`type_mismatch`);
3. hashes it: SHA-256, and perceptual hashes (`Support\PerceptualHash`, integer DCT) of up to 5 frames; `AbuseHashMatcher` on each: a match → `quarantined` (`hash_match`), copied to the quarantine bucket and deleted from ingest, `MediaQuarantined`;
4. D-28: the same SHA-256 from the same creator → `removed` (`duplicate`); from another creator → `review` (`duplicate`), `MediaNeedsReview`;
5. `ContentClassifier`: block → `quarantined` (`apparent_minor`); review → `review` (`classifier`); allow → `processing`, `MediaScanned`.

Every quarantine, review and rejection is audited. Trust & Safety opens a case for each quarantine (urgent) and review. The job is unique per file and safe to rerun; out of retries, the file is `failed` (`scan_failed`).

Fakes for local walk-throughs: `FakeMalwareScanner` flags files holding the EICAR test string; `FakeContentClassifier` reads `FANFOLIO-FAKE-CLASSIFIER:review` or `:block` in the file; `FANFOLIO_FAKE_ABUSE_HASHES` lists known-safe test hashes to treat as matches.

See `docs/backend-spec.md` for the module's rules.

## Review (M4 PR 2c)

When the scan sends a file to review, `Support\ReviewPreviews` (media worker, FFmpeg) stores `review/{id}/blurred.jpg` and up to four `review/{id}/frame-N.jpg` (at most 640 px) in the private media bucket. Quarantined files never get any. `Contracts\MediaReview` (`Actions\ReviewMedia`): `details()`, `still()` (only while in review), `approve()` (to processing, `MediaScanned`), `remove()` (rejected, `removed_by_moderator`, original deleted). Both delete the stills and are audited.

## Profile photos and covers (D-08, M4 PR 2d)

`POST /studio/uploads` with `purpose: avatar|cover` uploads a photo for any signed-in account (post media still needs a creator who may publish). The scan is the same; once it passes, `MediaScanned` (now with `purpose`) queues `Jobs\PublishImage` on the `media` queue: `Actions\PublishProfileImage` crops it (512 px square, or 1600 × 600 for a cover), strips metadata, stores it in the public-images bucket (`avatars/{id}.jpg`, `covers/{id}.jpg`, read through `fanfolio.media.public_images_url`), deletes the original and fires `ProfileImageReady`. A photo in review waits for a moderator like any file.
