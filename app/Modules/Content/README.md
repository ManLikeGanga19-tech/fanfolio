# Content module

Posts, media items, vaults, scheduling, PPV prices, version hash and publish gate columns.

- **Owns tables:** `posts`, `post_media` (M4 PR 4a); `media_items`, `vault_folders` come with M6
- **Publishes events:** `PostPublished`, `PostUnpublished`, `PostRemoved` (`MediaReady` is fired by Media)
- **Public surface:** `App\Modules\Content\Contracts\*` and `App\Modules\Content\Events\*`. Everything else is private to this module.
- **Uses:** `Creators\Contracts\CreatorEligibility` (may publish), `Media\Contracts\MediaLibrary` (a creator's post files and their status), `Audit\Contracts\AuditLog`.

Other modules must not read or write these tables or use this module's models; architecture tests enforce this. Domain events implement `ShouldDispatchAfterCommit`.

## Posts (M4 PR 4a, D-27)

`Actions\Posts`:

- `create` / `update` take a `Support\PostDraft`: files in order (at most `fanfolio.media.limits.files_per_post`, each the creator's own and still usable), caption (trimmed, at most `fanfolio.content.caption_max_chars`), visibility (`free`, `subscribers`, `ppv`), the PPV price in credits (required and ≥ 1 on PPV, dropped otherwise) and the adult flag. A file may still be processing.
- **Version (D-32):** `version_hash` is SHA-256 of the media ids in order, caption, visibility, price and adult flag. Editing any of them clears the confirmation; a published post goes back to draft (`PostUnpublished`, audited `post.unpublished` with reason `edited`), a scheduled one too.
- **Publish gate (rule 8)**, inside the publishing transaction with the post row locked: the creator may publish; the post has at least one file and every file is the creator's, usable and **ready**; and the creator's confirmation ("only I appear, and everyone was 18 or older") covers the current version. Until M7 that confirmation stands in for consent; M7 adds participants to the same gate. `publish($attest)` records the confirmation first (audited `post.attested` with the hash).
- `schedule($at, $attest)`: a future time, or none to publish as soon as every file is ready. The confirmation is required when scheduling. `content:publish-scheduled` (every minute) publishes due posts through the gate; a post whose files are still processing waits; one that fails the gate otherwise goes back to draft with `blocked_reason` (`media_unusable`, `not_allowed`, `not_attested`), audited `post.schedule_blocked`.
- `unpublish` (published or scheduled → draft) and `delete` (→ `removed`, never shown again, `PostRemoved`).
- Another creator's post is always `not_found` (SEC-06).

`POST /studio/posts` `{media_ids, caption?, visibility, ppv_price_credits?, is_adult, action: draft|publish|schedule, publish_at?, attest?}` creates the post and publishes or schedules it, all or nothing; `201 {id, status, version_hash, scheduled_for, published_at}`. Errors are problem+json with a stable `code`: `not_allowed`, `not_found`, `invalid_request`, `post_closed`, `media_not_ready`, `media_unusable`, `not_attested`. Rate-limited per account (SEC-14).

## Studio screens (M4 PR 4b)

- **New post / Edit post** (canvas StudioUpload): `Livewire\PostForm` (`content.post-form`) sits beside Media's drop zone on `/studio/upload` (its root is `display: contents`, so "People in this post" lands under the drop zone and the form beside it, as on the canvas). Files join the post as they finish uploading (the upload script sends `media-upload-finished` with the file id) or from "+ Add from your uploads". Each file shows its progress; **Publish** stays off ("Publish (waiting for files)") until every file is ready. "Who can see it" shows the credits field on pay-per-view; the 18+ switch; the confirmation tick in "People in this post" (D-27). **Schedule when ready** uses the optional "Publish at" time in the creator's own time zone (D-15), or none. A refused publish keeps the work as a draft and says why. Editing a live post warns first; a change to what was confirmed takes it back to drafts and unticks the confirmation (D-32). `?post={id}` opens one of the creator's own posts.
- **Content library** (canvas StudioLibrary, `Filament\Studio\LibraryPage`, `/studio/library`): "N posts · N scheduled · N drafts", search captions, tabs All, Subscribers, Pay-per-view, Scheduled, Drafts and Vault (files in no post), cards with the files' kind and length, the visibility pill (PPV with its price), scheduled time, and Processing cards for files still in the pipeline. Likes, plays, unlocks and earnings arrive with M5 and M6; thumbnails come with playback (PR 5), since posters are private.

See `docs/backend-spec.md` for the module's rules.
