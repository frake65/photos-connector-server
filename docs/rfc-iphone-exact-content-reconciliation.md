# RFC: Exact content reconciliation for iPhone Photos Connector

**Status:** Draft; server fingerprint foundation authorized, reconciliation and client skipping remain unimplemented
**Scope:** iOS client and Nextcloud server contract
**Server baseline:** `frake65/photos-connector-server` PR #8, `768824921fb979ca67120253937c8c1b7e8a74a4`
**iOS baseline inspected:** `frake65/nextcloud-apple-photos-connector` `main`, `e5e777476d4d41b90cceb0a25c57af6310c6733f`

## Decision summary

- Partial, stale, or in-progress indexing is uncertainty, not evidence of absence. The client explains that no missing-match inference will be used and offers **Warten/Wiederholen** or the explicit **Mit Upload fortfahren** choice. The latter uploads unresolved items normally; only a current, owner-scoped size-and-SHA-256 exact positive may skip.
- Fingerprints and external links have indefinite retention until targeted user deletion. Deletion is per-folder or explicitly all-scope, removes reconciliation fingerprints/links and related replay/job state, and never deletes Nextcloud files or normal upload records. The server reports success only after the primary database deletion is committed and stale jobs are fenced; backup erasure is a separate retention matter.
- The 24-hour limit for negative matches, the visible full-scan refresh path after expiry, server-managed per-user comparison folders, first-access privacy notice, two data-deletion choices, and deterministic first-match rule are accepted product decisions. Remaining choices are listed in the open-decisions section; technical safety requirements are release gates.

## 1. Problem and safety rule

Let an iPhone user compare selected Photos originals with files already in a user-selected Nextcloud folder, including files created outside Photos Connector. Offer two per-import choices: **upload all selected items** or **skip only exact matches**. The default is upload all. “Exact” means equal byte count and equal SHA-256 of the complete original byte stream. File name, size alone, MIME type, capture time, EXIF, dimensions, and visual similarity are never proof and never authorize a skip.

The option controls matches against the selected external-file catalog only. Existing Connector source-history behavior (`known`) and existing confirmed-Connector-content reconciliation remain distinct and retain their current semantics. The UI must explain this distinction before implementation ships. Fingerprints and external links are retained indefinitely until the user requests targeted deletion; deletion affects reconciliation data only and never deletes Nextcloud files or ordinary upload records.

## 2. Current state reviewed

### iOS client (separate review)

The inspected iOS `main` is commit `e5e777476d4d41b90cceb0a25c57af6310c6733f`. The client currently batches inventory in groups of at most 100 assets, runs at most two asset jobs concurrently, exports a PhotoKit resource to a per-asset temporary file, and calculates byte count plus SHA-256 by streaming that file in 1 MiB chunks. For a still image, inventory/export choose the first resource whose type is `.photo`; for a video they choose `.video`. The code does not select `.fullSizePhoto`, `.alternatePhoto`, `.pairedVideo`, or `.fullSizePairedVideo`. Apple describes `.photo`/`.video` as original data, `.fullSizePhoto` as a modified version, `.alternatePhoto` as a non-primary photo (RAW is an example), and paired-video resources separately ([PhotoKit resource types](https://developer.apple.com/documentation/photos/phassetresourcetype)).

`WebDAVUploader.uploadWithTarget` receives the same temporary file URL and already calculated identity; it does not transcode it. A missing target is sent as a WebDAV PUT from that file URL. The server's upload-complete path hashes the stored Nextcloud file and rejects completion unless its byte count and SHA-256 match the values supplied at prepare. Thus a successfully acknowledged upload has the same practical byte identity as the staged file. A Phase 1 integration run on an iPhone 18 Pro simulator with iOS 27.0 exercised the existing PhotoKit export, staging-file hash, and HTTPS WebDAV PUT with synthetic unedited JPEG, HEIC, and MOV fixtures. For each fixture, the received PUT body had the same byte count and SHA-256 as the hashed staging file. The observed selected resources were `.photo`, `.photo`, and `.video`, respectively. This verifies only the exercised export and upload path for those fixtures; it does not verify the complete reconciliation feature or server-side completion. A real iPhone, edited photos, RAW+JPEG, Live Photos, and iCloud-optimized assets remain untested. The test uses a capture server and a test upload-target provider, not Nextcloud upload preparation or completion. Implementation must retain server-side verification and add a regression proving that a local file mutation or copy mismatch cannot be acknowledged as the original payload.

Client-run generation cancels local tasks and ignores late callbacks. The README says import runs are not resumed between starts; legacy/persisted transfer types in source do not constitute a production import-resume contract. This feature needs explicit persisted match/import state rather than assuming resume already exists.

### Server contract (separate review)

At the specified PR head, `/api/v1/status` advertises `protocols.inventory=2`; `/api/v1/catalog/scans` and `/api/v1/catalog/scans/{scanId}` enumerate a selected readable folder asynchronously and persist metadata, cursor, and lease generation. The catalog currently records file ID, folder scope, MIME type, size, mtime, and ETag, but does not hash arbitrary files. The separate content identity tables contain evidence for confirmed Connector uploads only; they are not an external-file catalog. `/api/v1/uploads/prepare` already receives client SHA-256 and bytes and can reconcile confirmed Connector content, but its target-path contract assumes a Connector upload target. It must not be overloaded to return an external path outside the upload target root.

Therefore no current endpoint proves that an arbitrary file in Nextcloud is byte-identical to an iPhone selection. PR #8 remains unchanged by this RFC.

## 3. Proposed user flow

1. Upload-all remains the default and does not open the reconciliation flow. Only when the user explicitly selects **Sicher erkannte vorhandene Dateien überspringen** does first reconciliation access show the plain-language privacy notice covering full-byte hashing of eligible files in selected folders, possible iCloud downloads, temporary iPhone storage, indefinite fingerprint/link retention until targeted deletion, and backup-erasure limits. If the user declines, make no comparison-folder registration, scan, or reconciliation request and perform no matching hash; let them return to upload-all and retain deletion-only controls. On acceptance, show the user's saved comparison folders from the server; the user can add a readable personal Files folder or remove it from the saved list.
2. A fingerprint-enabled background catalog run enumerates metadata, then queues bounded SHA-256 work. Coverage is reported per folder and separately from positive matches. A current positive may be used even if an unrelated row made coverage partial; a missing match under partial, stale, or incomplete coverage is unverified and never proves absence. Negative coverage is current for 24 hours after the last completed, gap-free fingerprint scan. Show that timestamp and expiry in the client. When expired, visibly label the result stale and offer **Vollständigen Scan jetzt starten** (or wait/retry indexing) or **Mit Upload fortfahren**. Choosing refresh starts a new full scan regardless of folder ETag; an old/incomplete scan is never relabeled current. Until the new full scan completes, no uncertain result can skip. Show the uncertainty plainly (for example, “Some files could not be checked; none will be skipped based on a missing match”).
3. Before import, show **Alle ausgewählten Dateien hochladen** (default) and **Sicher erkannte vorhandene Dateien überspringen**. Upload-all follows the current path exactly: inventory and existing source-history handling, with no extra matching export/hash and no catalog query. The regular upload's existing export/hash remains as-is. Only explicit skip mode enables the new matching work. Existing `known` source-history entries keep their current behavior in both modes; the choice controls new external catalog matches, not re-uploading source items already imported.
4. In skip mode, inventory completes first and returns `uploadId` for each `new` asset. The client exports the selected PhotoKit resource once, hashes the staged file, then calls reconciliation before `WebDAVUploader` (which currently creates upload-root collections before it invokes upload prepare). A positive current exact match records an external link and removes the temporary original. A definitive non-match reuses the same staged file and identity in normal prepare/PUT/complete. An ambiguous timeout is retried idempotently; if still unresolved, pause that item for retry or explicit user-directed upload. Never infer skip from a timeout or error.
5. Progress separates `exporting/downloading`, `hashing`, `checking`, `exactly linked/skipped`, `uploading`, `uploaded`, and `needs attention`. For partial/stale indexing, show affected folder(s), last fully completed scan time and, when expired, the 24-hour expiry. Offer **Warten/Wiederholen** (leave unresolved items paused and retry indexing/checking), **Vollständigen Scan jetzt starten** after expiry (force a new full scan even if folder ETag is unchanged), or **Mit Upload fortfahren** (send unresolved items via normal upload; independently verified exact positives may remain skipped). An old/incomplete scan never becomes current through user override. If a request outcome itself is ambiguous, retry the same idempotent request first; if still unresolved, pause and require explicit user choice. Album sync may use a verified external link's Nextcloud file ID, but it is not a fabricated Connector upload target. The settings/scope UI offers exactly two reconciliation-data deletion choices: **Daten eines Ordners löschen** or **Alle Abgleichsdaten löschen**; it explains their scope and backup limitation.

### PhotoKit byte policy

For protocol v1 hash exactly one resource: `.photo` for `PHAsset.mediaType == .image` and `.video` for `.video`, matching current resource selection. Edited images compare the original `.photo`, not rendered edits or `.fullSizePhoto`; current upload follows the same original-resource rule. A RAW+JPEG asset is treated as its selected primary `.photo`; `.alternatePhoto` is neither hashed nor uploaded by this flow. For Live Photos, the selected image is the `.photo` still component; the paired video is not included or uploaded. A still match does not claim that a Live Photo pair as a whole exists in Nextcloud. Supporting edited renders, selecting alternate RAW, or treating Live Photo as two resources requires an explicit payload-policy/protocol change. Verify these resource selections on representative edited, RAW+JPEG, and Live Photo assets before shipping; if upload payload changes, hash source must change with it.

## 4. API and version negotiation

### Capabilities

Keep the existing status route and add a capability only when the full behavior is supported:

```json
{
  "status": "ok",
  "app": "apple_photos_connector",
  "version": "<installed app version>",
  "protocols": {
    "inventory": 2,
    "metadataCatalog": 1,
    "exactContentReconciliation": 1
  }
}
```

The iOS client enables the skip choice only when `exactContentReconciliation >= 1` is advertised. If absent, older server, unsupported response, or capability lookup failure, keep upload-all available and disable skip with a clear compatibility message. Do not infer capability from app version strings. Existing clients continue to use the current endpoints unchanged; a new server must preserve existing route and response behavior.

### Saved comparison folders

Persist comparison-folder registrations per authenticated Nextcloud user; the iOS client loads this list rather than treating a local-only selection as authoritative. Initial supported folders are readable personal Files folders. All routes use the authenticated Nextcloud user, never a client-supplied owner ID.

- `GET /api/v1/reconciliation-folders` lists only that user's registrations. Return folder ID, current display name, `available`/`unavailable` state, stable unavailability reason, and last complete fingerprint scan timestamp/coverage. Resolve the display name and access live through Nextcloud's public Files API; do not expose full paths for other folders.
- `POST /api/v1/reconciliation-folders` with `{"folderId":123}` (the ID selected through the Nextcloud folder picker) validates that the authenticated user can read the folder and that its mount type is supported, then upserts `(user_id, folder_id)`. Repeated add is idempotent. A client-supplied display name or owner is ignored.
- `DELETE /api/v1/reconciliation-folders/{folderId}` removes that folder from the user's saved picker list only (UI wording: **Aus Auswahl entfernen**). It does not erase fingerprints or external links; the separate **Daten eines Ordners löschen** action does. Re-adding a folder can restore it to the picker, subject to fresh access validation.
- `GET /api/v1/reconciliation-data/scopes` lists only this user's folders that still have fingerprints or external links, including unregistered/unavailable folders, so targeted deletion remains possible after removing a picker entry. Return folder ID, a live display name only when currently authorized (otherwise a generic unavailable label), availability/registration state, and aggregate record counts; never expose paths or individual assets.

Example list response:

```json
{"folders":[{"folderId":123,"displayName":"Photos","state":"available","lastCompleteAt":"2026-10-27T08:00:00Z","expiresAt":"2026-10-28T08:00:00Z","coverage":"complete-current"}]}
```

An unavailable row uses `state: "unavailable"` and a stable `reason`, without returning an old path. Removal returns `204 No Content` and is idempotent for an already-removed registration owned by that user.

The server revalidates ownership/readability at list, add, scan, and reconcile operations. If a saved folder was moved, deleted, unmounted, or access was revoked, list it as unavailable with a stable reason and no stale path; disable scan/reconcile and offer remove-from-list. Never treat an unavailable folder as an empty folder or complete coverage. Return `404 folder_unavailable` for scan/reconcile after revalidation fails. `DELETE` from the picker affects only that user's registration and is idempotent. Folder-data deletion is authorized against the authenticated user's stored folder/catalog ownership and does not require the original folder to remain readable, so inaccessible-folder data can still be erased. `GET /api/v1/reconciliation-data/scopes` preserves the targeted-delete UI for retained data after picker unregistration. Removing a picker registration does not delete data, while the distinct reconciliation-data deletion endpoint erases fingerprints and links.

### Asynchronous catalog hashing

Extend `POST /api/v1/catalog/scans` without changing its existing metadata-only default:

```http
POST /index.php/apps/apple_photos_connector/api/v1/catalog/scans
Content-Type: application/json
```

```json
{"folderId": 123, "fingerprint": "sha256-v1", "forceFullScan": false}
```

Return `202 Accepted` with the existing scan representation and a phase (`enumerating` or `hashing`). `GET /api/v1/catalog/scans/{scanId}` reports phase, overall state, cursor/page counters, hash queue counts, ready count, unsupported/too-large/unreadable counts, folder ETag, and last/max worker duration. States remain `queued`, `running`, `completed`, `incomplete`, or `failed`; `completed` means enumeration and every eligible fingerprint finished. Any unreadable, unsupported, too-large, failed, or changed file makes hash coverage partial for negative-result purposes. Hash work runs only in leased background jobs. No HTTP request traverses a folder or reads file contents.

Coverage is tracked per selected folder. The 24-hour freshness applies to negative conclusions only: `complete-current` for a missing-match result requires a completed fingerprint scan, no skipped/failed/changed nodes, a non-empty recorded folder ETag equal to the current ETag, and completion less than 24 hours ago. A positive can skip from a row only after independent current-file validation described below; an old folder scan is never relabeled current. Expiry is `lastCompleteAt + 24h` in UTC; at `serverTime >= expiresAt` the server considers negative coverage expired. The client shows `lastCompleteAt` and `expiresAt` in local time with a clear expired warning. On the user's explicit **Vollständigen Scan jetzt starten** choice, send `forceFullScan: true`; this creates a new full enumeration/hash generation even when the ETag is unchanged and marks negative coverage `indexing` until that generation completes. A metadata-only, partial, failed, expired, or older scan cannot be upgraded by changing its timestamp or reusing its completion. An already-running fingerprint scan counts only if it is a full scan for the requested scope and generation; otherwise start/attach a distinct full generation. While it runs, missing or uncertain results remain `unverified`; explicit **Mit Upload fortfahren** sends unresolved items normally. A row-specific positive may still skip only after independently resolving the file ID through Nextcloud's Files API and confirming current readability, selected-folder membership, size/ETag and stored fingerprint. ETags are change indicators, not snapshot isolation.

The existing `start()` returns an active job keyed only by user and folder and has no scan-mode field. A fingerprint request must not receive a metadata-only active job as though it includes hashing. Make requested capability and `forceFullScan` generation part of active-job identity, or attach/reuse only an active job that guarantees the requested full enumeration and hash phase. If neither can be done safely, return a separate fingerprint-job ID dependent on a fresh full scan. In every case the response identifies `fingerprint=sha256-v1`, full-vs-resume mode, `lastCompleteAt`, `expiresAt`, and the promised phase. If a new full scan races with terminal completion, create/attach the fresh generation; never return an old or metadata-only result as current. Plain metadata scan behavior stays unchanged.

### Per-asset exact check/link

Add a bounded batch route `POST /api/v1/uploads/reconcile` (Basic app-password authentication, JSON, same-origin Nextcloud user scope). A request contains at most 20 new inventory tickets; split larger selections. The iOS client sends at most one reconcile batch concurrently per import and retains its current maximum of two asset export/hash jobs. Confirm the initial item limit with measured PostgreSQL latency before release. The body carries fingerprints and hints, never media bytes.

```http
Idempotency-Key: 2e97b86b-8770-497a-9f42-76d3dfc3f512
```

```json
{
  "protocol": 1,
  "sourceId": "6a9bbd73-646d-4dc8-b56e-70dc1ea30372",
  "runId": "inventory-run-id",
  "items": [
    {"assetId": "481", "uploadId": "inventory-upload-ticket-id", "bytes": 7340032, "sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef", "hints": {"mimeType": "image/heic", "captureTime": "2024-07-18T11:42:00Z", "width": 4032, "height": 3024}}
  ],
  "mode": "skipExactMatches",
  "folderIds": [123, 456]
}
```

`folderIds` are explicit, unique, readable folder IDs registered to the authenticated user (maximum 20); IDs outside that user's Files root or saved list are rejected. Current `InventoryService::processWithinTransaction()` creates tickets before any `uploads/prepare` call and returns `uploadId` for each `new` asset. Each item must identify a live, not-yet-completed ticket in the same authenticated user, source, and run. `Idempotency-Key` is a UUID per batch; the stored request fingerprint covers the ordered items, scope IDs, source/run, and mode. SHA-256 is 64 lowercase hex characters; bytes is a non-negative integer. Matching is scoped by authenticated `user_id`, size, hash, and selected registered folders. Optional bounded hints may rank/describe candidates but never establish exactness.

Call reconciliation after inventory and hashing but before `WebDAVUploader.uploadWithTarget()`: that client currently creates upload-root collections before it calls `uploads/prepare`. This new endpoint therefore runs before `UploadTargetService::prepare()` creates an `apc_upload_targets` row. On a definitive non-match, continue to the existing prepare path. Upload-all must not call this route.

Exact positive batch response. If byte-identical candidates exist, choose the first by a stable total order: (1) candidate path relative to its registered folder, normalized to Unicode NFC and compared as case-sensitive UTF-8 bytes; (2) numeric folder ID ascending; (3) numeric Nextcloud file ID ascending. Do not use locale collation, request order, or database row order. Folder and file IDs break ties where paths are identical, including identical paths in different folders. Sort paths only server-side and never return them to the client:

```json
{"results":[{"assetId":"481","decision":"skipExact","evidence":{"algorithm":"sha256","bytes":7340032,"sha256":"0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"},"catalogCoverage":"complete-current","linked":true}]}
```

With complete-current coverage, no exact hit is a safe upload decision, never a skip:

```json
{"results":[{"assetId":"481","decision":"upload","reason":"no_exact_match","catalogCoverage":"complete-current"}]}
```

Other non-skip `reason` values include `catalog_not_ready`, `catalog_stale`, `catalog_expired`, `hash_pending`, `candidate_changed`, `candidate_unsupported`, and `candidate_too_large`. They never produce `skipExact`. `no_exact_match` under complete-current coverage is a definitive `upload`; stale/partial/indexing/expired reasons must be `unverified` and await the user's wait/retry, force-full-scan, or continue-upload choice. A transport error, malformed/unknown response, or unresolved idempotency outcome pauses the item; retry the same batch or let the user explicitly continue upload. Do not expose unrelated paths or EXIF. Multiple exact candidates use the stable sort above; only the first file ID is linked, so album sync adds that one file and leaves other identical copies untouched.

For stale, partial, or indexing coverage, return a distinct nonterminal result such as `decision=unverified, reason=catalog_stale` or `catalog_not_ready`, with `coverage` and per-folder status sufficient for the client to explain uncertainty without exposing file names. This is not a definitive `upload` decision: the client waits/retries or, after explicit **Mit Upload fortfahren**, sends the unresolved item through normal upload. The server must never turn these results into `skipExact`. For unknown transport outcomes, first replay the same idempotency key and body. If still unresolved, pause and ask whether to retry later or explicitly upload; do not assume the server did not link an exact match.

```json
{"results":[{"assetId":"481","decision":"unverified","reason":"catalog_stale","coverage":{"state":"partial","folders":[{"folderId":123,"state":"stale"}]}}]}
```

### Targeted deletion of reconciliation data

Add an owner-scoped asynchronous delete operation, for example `POST /api/v1/catalog/reconciliation-data/deletions`, accepting exactly one of `{"folderId":123}` or `{"allReconciliationData":true}` with an `Idempotency-Key`. Return `202` and a deletion job ID; `GET /api/v1/catalog/reconciliation-data/deletions/{deletionId}` reports progress and a terminal result. Do not provide an ambiguous empty-scope request that could accidentally mean “all.” These are the only two user-visible deletion choices: **Daten eines Ordners löschen** and **Alle Abgleichsdaten löschen**.

Example request and accepted response:

```http
POST /api/v1/catalog/reconciliation-data/deletions
Idempotency-Key: c315a3ac-4a2a-4f87-bb22-b67c0a3c5378
Content-Type: application/json
```

```json
{"folderId":123}
```

```http
202 Accepted
```

```json
{"deletionId":"delete-job-id","state":"deleting","folderId":123}
```

The terminal status may report counts only after commit, for example `{"deletionId":"delete-job-id","state":"completed","fingerprintsDeleted":1251,"linksDeleted":18,"replaysRevoked":6}`. These counts identify the reconciliation records removed; they are not a promise of backup-media erasure.

For **Daten eines Ordners löschen**, delete/null every catalog SHA-256 fingerprint and its hash ETag/completion and retry metadata for that folder; remove its queued hash jobs and invalidate its fingerprint scan phase; delete external-link rows whose recorded selected folder is that folder; and clear its `lastCompleteAt`/negative-coverage state. Keep the comparison-folder registration so the user can deliberately reindex it later. For **Alle Abgleichsdaten löschen**, apply the same operation to every folder and link owned by the authenticated user, including unregistered/unavailable folders, and remove the user's saved comparison-folder registrations. Keep ordinary metadata catalog rows and metadata-only scan history. Retain only minimal deletion-generation and revoked-idempotency tombstones needed to fence old workers and prevent replay; do not retain content fingerprints or response bodies. Do not delete or modify Nextcloud files, `apc_upload_targets`, confirmed content-target/source-history records, or normal upload/album assignments.

On accepting deletion, atomically mark the scoped data as `deleting` and increment a per-folder reconciliation generation. New scan/hash/reconcile work for that scope is rejected or queued until deletion completes. Workers and reconcile transactions must verify the captured generation before publishing hashes or links; older work is fenced out. The deletion worker cancels queued hash work, waits for/fences leased work, removes in-scope fingerprints and links, clears sensitive replay bodies, and commits a terminal result. The client pauses matching imports for those folders; already completed ordinary uploads continue unchanged. If deletion races an in-flight exact reconciliation, generation checks ensure either the link committed before the deletion transaction and is then deleted, or it cannot commit after the deletion generation advances. A completed per-folder deletion leaves that folder registered but with no current fingerprint coverage; delete-all leaves no saved folder registrations and requires the user to add scopes again.

Deletion requests are idempotent: retry the identical scope and key after timeout/network loss. The server returns the same deletion job/result; reuse of a key with a different scope returns `409 idempotency_conflict`. Until a terminal `completed` response is observed, the client says “Deletion pending” and does not claim removal; it may poll or replay the same request. The server confirms completion only after the primary application database commit has removed the scoped fingerprints, links, queued hash records and replay payloads, and fenced prior workers/requests. It does not claim that bytes have already expired from database backups; backup-retention erasure must be disclosed separately.

The server re-resolves each bounded exact candidate through Nextcloud's public Files API, confirms it remains readable inside the selected folder, and compares file ID, ETag, size, and stored hash ETag before linking. It reads no candidate file bytes in this HTTP request. If metadata no longer matches, invalidate the fingerprint, enqueue rehash, and return `upload` with `candidate_changed`. Store the verified ETag on the link and revalidate it before later album use; if the file changes after linking, mark the relation stale and require normal upload/reconciliation. A Nextcloud file mutation cannot be made transactionally atomic with an app database commit, so this post-link check is required.

### Errors and retries

| HTTP / code | Meaning | Client behavior |
|---|---|---|
| `400 invalid_request` | Malformed hash, scope, or protocol | Do not retry unchanged input; report the affected item. |
| `401 authentication_required` | App password/session invalid | Stop the run; request reauthentication. |
| `404 upload_ticket_not_found` | Ticket is unavailable or not owned by this user | Do not skip; refresh inventory or restart the item. |
| `404 folder_unavailable` | Folder is not registered to this user, deleted, inaccessible, or no longer supported | Mark it unavailable; never treat it as empty/current. Offer remove-from-list or another folder. |
| `200 decision=unverified, reason=catalog_expired` | Last complete fingerprint scan reached its 24-hour expiry | Show its completion time and stale warning; offer a new full scan or explicit continue-upload. Missing matches cannot skip. |
| `409 idempotency_conflict` | Same key reused for different request bytes/scope | Stop that item; never reinterpret as a match. |
| `413 request_too_large` | Request envelope or item-count limit exceeded | Split the batch; never interpret this as a file-match result. |
| `409 deletion_in_progress` | Reconciliation data for the requested folder is being deleted | Pause matching; poll the deletion job. Do not report a match or start replacement hash work. |
| `410 reconciliation_data_deleted` | Replayed reconciliation key was revoked by a completed deletion | Do not reuse the old result; start a fresh inventory/reconciliation only after explicit user action. |
| `429 rate_limited` | Bounded endpoint/queue capacity | Retry with `Retry-After` and jitter. |
| `5xx` / network timeout | Outcome may be ambiguous | Replay the identical body and idempotency key; server returns the stored result. |

Catalog job errors are owner-scoped and expose stable error codes, not file contents, hashes, names, or EXIF. Retry transient I/O and queue failures with bounded exponential backoff. Permission loss, unsupported file, oversize file, or repeated content change ends that fingerprint attempt without a usable hash and makes negative coverage partial. HTTP 413 is not appropriate for an unhashable catalog candidate: the JSON request can be valid and small. Return HTTP 200 with `decision=upload` and a reason such as `candidate_too_large` or `candidate_unsupported`; reserve 413 for an oversized request envelope.

Deletion API errors also expose no paths, hashes, or file contents. Retry timeout/network failures by replaying the original POST with the identical idempotency key and scope, then poll the returned deletion job. A terminal `failed` deletion remains visibly incomplete and must not be described as successful; after reading that state, the client may call `POST /api/v1/catalog/reconciliation-data/deletions/{deletionId}/retry`. The retry operation is idempotent per deletion-job attempt number, resumes the remaining work without narrowing/expanding the original scope, and cannot unlock the scope before completion. During `deleting`, new reconciliation attempts return `409 deletion_in_progress`; after completion, old request keys return the revoked outcome rather than resurrecting links.

There is currently no server scan/hash cancellation route. Protocol v1 does not claim server-side cancellation: cancelling the iOS import stops its local PhotoKit/network work and ignores late callbacks, but an already queued server scan continues under its lease/recovery rules. The UI must say that clearly. A future owner-scoped cancel API needs persisted `cancel_requested`, lease fencing, and tests for a cancellation racing a worker commit; it is not available in this proposal.

## 5. Data model and processing

### Catalog schema proposal

Add an additive migration (next migration number confirmed against the final branch at implementation time; likely `009400`). Extend `apc_metadata_catalog` with nullable `sha256`, `hash_status`, `hash_etag`, `hash_completed_at`, and bounded retry/error metadata. Store lowercase SHA-256 only when the full stream completed and the before/after identity is unchanged. Add an index beginning with `user_id`, then `bytes`, `sha256`, and `scope_folder_id` (validate actual query plan and index-size cost on supported PostgreSQL and MariaDB versions). Add a durable `apc_catalog_hash_jobs` queue keyed by `(user_id, folder_id, file_id, etag)` with lease generation, attempts, state, and timestamps so work can be resumed and old ETags cannot publish results.

Add `apc_reconciliation_folders`, unique by `(user_id, folder_id)`, with only registration and timestamps; resolve current display name and availability through the Files API rather than persisting stale paths. Removing this registration does not remove catalog data. Add `apc_external_asset_links`, unique by `(user_id, source_id, asset_id)`, containing selected folder ID, Nextcloud file ID, byte count, SHA-256, verified ETag, link state, and timestamps. It is separate from `apc_upload_targets` and `apc_content_targets`, which remain evidence only for confirmed Connector uploads. Add `apc_reconciliation_requests`, unique by `(user_id, idempotency_key)`, containing request fingerprint and compact replay response. Link creation, ticket validation, idempotency result, and import accounting commit in one PostgreSQL-safe transaction. Replays return the same result; same key with changed body returns 409. Add `apc_reconciliation_deletions` (or equivalent durable job state) plus per-folder reconciliation generation/state. On deletion, clear hash fields/status and queued hash jobs for the scope, delete scoped external links and fingerprint-bearing replay bodies, and preserve minimal revoked-key tombstones. Retain ordinary catalog metadata, normal upload targets and confirmed-upload mappings. Fingerprints and links are retained indefinitely unless the user requests targeted deletion; no automatic expiration or cleanup runs.

Later inventory must continue to distinguish `current_upload_target_id` from an external link. The existing inventory marks an asset `known` only when a current Connector upload target exists and its path still exists. Proposed behavior: do not let an external link silently turn the existing inventory `known` fast path into a skip; in a later skip-mode import revalidate/reconcile it under the user's selected scope, while upload-all retains its current processing path. A successful new Connector upload supersedes the active external link (mark it `replaced`, do not treat it as an upload target). A missing, changed, or inaccessible linked file marks the link stale and lets a future explicit skip-mode check either find a new exact candidate or continue as upload. A move out of the selected scope is not silently followed; it must be rediscovered in a newly selected/re-scanned folder. Exact status from a lost response is recovered by replaying the identical idempotency key/body and returning the persisted response, not by re-evaluating candidates.

Current album sync reads `apc_assets.nextcloud_file_id` and `nextcloud_path`, resolves the path in the user's Files root, and verifies its file ID. It has no external-link lookup. Implementation must adapt inventory/link persistence and album resolution to use a separate active external link, validate it against the current file ID/ETag/access, and feed the resolved path/file ID to album sync without fabricating an upload target. If the link is stale, album sync must not map the membership; it reports the asset as not currently imported/reconciled. File verification and SQL commit cannot be one atomic transaction: resolve/check the file before the DB transaction, store its ETag with the link, and revalidate at album use. A file can still change immediately after that check; the contract is point-in-time verification plus later invalidation, not a cross-system atomic guarantee. Reconciliation-data deletion only removes that separate external-link evidence; it must not delete a Nextcloud file or alter normal upload/album mappings. Existing Nextcloud album memberships are not deleted, but subsequent sync cannot resolve the deleted external relation until the user reconciles it again. After deletion, a later user-initiated scan may rebuild fingerprints and an explicit reconciliation may create a new link.

### Hash worker invariant

Use the user's selected `Folder`/`File` public API, never direct Nextcloud cache SQL or `data/` paths. Hash raw file bytes with streaming SHA-256 (constant memory, e.g. 1 MiB chunks). Before reading, record file ID, size, mtime, ETag, MIME and folder membership. Recheck all of these after EOF. Publish the hash only if the stream byte count equals the recorded size and all identity metadata still matches. Otherwise discard the digest and mark stale/changed; never publish partial digests.

Each queue invocation is leased/fenced and has a fixed maximum number of files, an explicit maximum bytes-per-file, wall-clock target, and bounded retries. Initial proposed policy: one file per invocation, hard `maxHashFileBytes` default 1 GiB, configurable by admin; files exceeding it get `too_large` and are never exact-skipped from this catalog. The worker reads no more than that cap and uses constant memory. Measure a slow-storage Nextcloud 35/PostgreSQL setup before finalizing the cap and queue timeouts. If one-file jobs do not meet operational time limits, defer resumable chunking to a separately designed staging/checkpoint mechanism rather than writing partial SHA state as if it were a full-file hash.

Hash only an explicit image/video MIME and extension allowlist to bound unintended reads. Include JPEG/PNG/TIFF and HEIC/HEIF, plus reviewed camera RAW MIME/extension variants (CR2/CR3, NEF, ARW, DNG, RAF, ORF, RW2, PEF) and common video types (MOV/MP4/M4V/MKV/3GP). The allowlist decides only eligibility for hashing, not whether a match is exact. MIME/extension mismatch can produce a conservative false negative; it cannot produce a skip. For videos, hash original container bytes; visually identical transcodes are not exact. HEIC and RAW are opaque bytes. Missing EXIF has no effect on SHA matching. Capture time, MIME, dimensions, and optional non-sensitive EXIF-derived fields may rank or describe candidates only; never store GPS, camera serial numbers, full EXIF blocks, or filenames in hash logs.

### Privacy, load, and limits

The first reconciliation access, entered only after the user explicitly selects skip mode, must show and obtain affirmative acknowledgement of a versioned client privacy notice before the client calls the comparison-folder, scope-list, scan, or reconcile APIs. Explain that the server reads full bytes of supported files in selected folders over time for SHA-256; this costs storage I/O/CPU and may cause remote-storage reads. Explain that iCloud-only PhotoKit originals may be downloaded and held temporarily on the iPhone for hashing, and that partial temp files are removed on failure. State that fingerprints/external links are kept indefinitely until the user chooses one of the two deletion actions, and that primary-database deletion does not mean immediate backup erasure. Store acknowledgement per Nextcloud server origin/user and notice version; show the notice again when its material wording/version changes. If declined, do not call registration/add, scan, or reconcile endpoints or hash files; keep upload-all and deletion-only controls available (scope listing is allowed only to select data for deletion). Do not log notice acceptance with asset details.

Fingerprints and external links are retained indefinitely until the user requests deletion through **Daten eines Ordners löschen** or **Alle Abgleichsdaten löschen**. Deletion completion means removal from the primary application database and fencing of active jobs; ordinary catalog metadata, normal upload mappings and Nextcloud files remain. Backup copies may persist until their independently documented backup-retention period expires, so the UI/privacy notice must not promise immediate backup erasure. Client hashing reads the selected PhotoKit original and may trigger an iCloud download even when WebDAV upload is later skipped. Today the client writes one temporary original under `FileManager.temporaryDirectory`; existing cleanup removes its per-asset directory on completion/error. Free disk space must therefore be checked/handled while exporting large originals: fail closed (do not skip) on insufficient space, remove partial files, and show a recoverable item error. Hash from that file with the existing 1 MiB streaming buffer; do not hold full media in memory. Do not make a second copy for reconciliation. Keep export/hash concurrency at two or lower, account for the simultaneous temporary files when estimating free space, and delete the original as soon as a definitive exact decision arrives. Non-matches reuse it for the ordinary upload path.

A catalog hash is a fingerprint of one exact byte version, not an image identity. SHA-256 plus byte count is a strong practical identity check; it is not a mathematical proof that collisions are impossible. Keep hashes owner-scoped, do not log them, and never compare across Nextcloud users. Reauthorize folder IDs on every job and reconcile call. Use queue concurrency limits, per-user fairness, progress, and a configurable maximum file size. Exact matching does not prove ownership, copyright, or that the file is the user's preferred copy.

## 6. iOS implementation plan

- Add a versioned first-access privacy notice when the user first chooses skip mode, before folder-list/scope/scan/reconcile calls; remember acceptance per server origin/user/notice version. Decline means no registration, scan, reconcile, or matching-hash requests; keep upload-all and deletion-only controls. Load the user's registered folders from the server, and persist chosen folder IDs per import with default `uploadAll`, capability version, stable import/run ID, and per-asset state. Never infer skip mode from a prior run.
- When coverage is uncertain, show its cause and affected folder(s), last complete scan time, and 24-hour expiry. When expired, offer **Vollständigen Scan jetzt starten** (new full scan, even if ETag is unchanged), **Warten/Wiederholen**, or **Mit Upload fortfahren**. The latter explicitly uploads unresolved items through the ordinary path; it does not reinterpret uncertain matches as absent or skip them. Keep ambiguous network outcomes paused until idempotent replay resolves them or the user explicitly chooses upload.
- Add a preflight UI for folder scope, scan readiness, and the two choices. Keep skip disabled on older/incompatible servers. Do not silently switch a selected skip run into an upload-all run if capability disappears; ask the user.
- Reuse the existing PhotoKit resource selection and streaming 1 MiB hash only in skip mode. Upload-all must not add export, hashing, or catalog reads. Do not load entire files into `Data`, create another original copy, or persist hashes in diagnostics. Limit export/hash jobs to two; show per-item and aggregate progress for iCloud download, export, and hash.
- Send the batch reconcile call before any remote upload-folder creation/copy. For a definitive exact response, increment a separate “safely skipped” count and remove the temporary original. For a definitive non-match, stale/partial coverage, or unsupported/oversized candidate, use the normal upload path and already computed identity. For unresolved network/protocol errors, pause and offer retry/explicit upload; never mark complete/skip.
- Persist choice, registered folder IDs, idempotency key, ordered batch, and per-item state before advancing. On app restart, resume the same import by stable PhotoKit/cloud identifier; if no staged original remains, refetch and rehash. If re-fetched bytes differ, do not reuse a previous decision or upload ticket; pause for explicit restart. Cancellation invalidates callbacks and stops local PhotoKit/network/hash tasks. Server scan cancellation is unavailable in v1. Preserve only non-secret state needed for resume and never persist Photos original bytes solely for matching.
- Provide exactly **Daten eines Ordners löschen** and **Alle Abgleichsdaten löschen** as data-deletion choices. The first clears that folder's reconciliation records but keeps its saved-folder registration; the second clears all owned scopes and registrations. While deletion is pending, pause matching imports for affected folders and display that deletion is not yet confirmed. Retry network failures using the same deletion key/scope and poll the same job. Report success only after the server confirms its durable delete commit; explain that backups may expire later. Never imply that deletion removes Nextcloud files or normal uploads.
- Do not store credentials outside the existing Keychain policy. Keep SHA values out of analytics and routine logs; redact request bodies from error reporting.

## 7. Acceptance and regression-test plan

### Server unit and PostgreSQL integration

- Known SHA-256 vectors; streams larger than memory buffer; zero-byte file; read exception and cancellation; no full-content materialization.
- Verify the PhotoKit resource rule with fixtures for original `.photo`, video `.video`, edited assets, RAW+JPEG `.alternatePhoto`, and Live Photo paired resources. Confirm the hashed staged file is the file passed to WebDAV; mutate/truncate the staged or transfer file after hashing and verify server completion rejects a different stored hash/size.
- Exact equal bytes + size in selected folder => `skipExact`; equal name/date/size but different bytes => `upload`; different users, folder IDs outside requested scope, or inaccessible files never match.
- Images, HEIC/HEIF, reviewed RAW variants, MOV/MP4, missing EXIF, and MIME mismatch. Unsupported/oversize formats stay unverified and never skip.
- Mutate, replace, rename, remove, or change ETag/size/mtime while worker hashes and between hash completion and reconciliation. Partial/old hashes are not published or used; no stale link is committed.
- Folder ETag restart, pagination, `incomplete` and `failed` scan states, resume after process death, lease takeover and delayed old worker; bounded page/byte/time limits.
- Start fingerprint scan while metadata-only scan is active; prove returned job will execute/await hash phase, including upgrade-vs-completion races. Confirm `completed`/coverage are not reported until all eligible hashes finish.
- Reconcile batch boundaries, per-asset outcomes, maximum candidate validations, and one-in-flight client behavior; idempotency replay after lost response; changed body with same key => 409; concurrent requests for one asset create one link; concurrent catalog update is safe under PostgreSQL transactions.
- Comparison-folder API lists/adds/removes only the authenticated user's registrations; cross-user IDs are denied, unavailable folders are never treated as empty, and removing a saved folder does not erase its indexed data. The data-scope list still exposes retained folder scopes for targeted deletion. All reconciliation calls require a currently readable registered folder.
- Multiple identical candidates are always resolved by NFC relative path UTF-8 byte order, then numeric folder ID, then numeric file ID; include equal paths/case/Unicode normalization tests and prove order is independent of locale, request order and DB row order. Only the first candidate is linked and album-mapped.
- Negative coverage expires exactly at 24 hours using server UTC. Test visible last-complete/expiry times, the stale warning, user-triggered forced full re-enumeration when ETag is unchanged, and that old/incomplete scans remain stale while refresh runs. No uncertain negative result may skip during refresh.
- Link stays separate from upload target; later inventory does not silently make external links source-history `known`; album sync resolves the external file ID through the explicit link; moved/changed/deleted linked file becomes stale and is never silently “uploaded” or mapped. No automatic catalog deletion.
- Targeted deletion removes scoped SHA fingerprints, hash-job state, external links and fingerprint-bearing replay bodies; fences active workers and reconciliation requests; retries are idempotent; ordinary uploads, upload targets, uploaded files and normal album mappings remain untouched. Test deletion races with hashing, reconciliation, imports and lost responses, and verify success is returned only after the database commit.
- Run migrations on isolated supported Nextcloud/PostgreSQL and MariaDB matrix. Inspect indexes/constraints; use synthetic files only. Verify no file operation/hash runs in the API request; verify worker ceilings and DB query/index performance.

### iOS unit, UI, and integration

- Default is upload-all; verify no new matching export/hash/catalog API call in that mode. Explicit skip choice is preserved per run. Old server or missing capability disables skip and leaves the existing path unchanged.
- PhotoKit edited, RAW+JPEG, and Live Photo resource-selection tests assert the documented single-resource policy; compare hash bytes and the bytes served by the upload URL, including after any staging copy. Verify server-side completion rejects mismatch.
- Exact result skips WebDAV PUT and does not create upload folders or a background transfer copy; temporary original is removed. All non-exact/unknown/error results never skip and use the same staged file for normal upload where available.
- Same size/filename/date with different content uploads. Missing EXIF and all supported original formats still use the raw-byte hash rule.
- 100+ selections show stable aggregate and per-stage progress; cancellation prevents late responses from changing the run; resume after termination replays identical idempotent requests; changed PhotoKit resource requires explicit restart.
- Network timeout after server commit safely replays. 401 pauses for reauthentication; 409 is shown as a conflict; 429 honors backoff; server 5xx never causes a silent skip.
- First reconciliation access shows the versioned privacy notice before any comparison-folder, scope-list, scan, or reconcile call; acceptance is remembered per server/user/notice version, decline makes no matching/hash request but leaves deletion-only controls available, and a material notice update prompts again.
- Saved comparison-folder UI is populated from the authenticated server list; add validates access, removal unregisters only, unavailable/moved/revoked folders show a safe status and cannot be treated as empty/current, and another user's folder IDs cannot be probed.
- Accessibility, localization, limited Photos access, iCloud-only originals, low-storage conditions, and slow-network tests. Verify no original bytes or hashes appear in logs/analytics and no persistent duplicate original remains after exact skip.
- Partial/stale/indexing coverage UI shows `lastCompleteAt` and `expiresAt`, labels results expired at 24 hours, and offers **Vollständigen Scan jetzt starten** or **Mit Upload fortfahren**. Force refresh even when ETag is unchanged; never make old/partial coverage current; no uncertain item skips until fresh coverage or a row-specific exact positive is independently revalidated.
- Delete one folder and all reconciliation data using exactly the two UI choices; verify per-folder deletion keeps registration, delete-all also removes registrations (including inaccessible/unregistered scopes), and retained scopes stay available for targeted deletion after picker removal. Verify exact fingerprint/link/job/replay scope is removed, ordinary upload mappings and Nextcloud files remain, active scans/imports are fenced or paused, timeout retries are idempotent, and the client reports success only after terminal server confirmation. Verify backup-retention wording does not promise immediate erasure from backups.

## 8. Recommended first implementation and decisions

The first release should favor a narrow, reviewable path: user-selected personal folders; original single-resource PhotoKit payloads; exact SHA-256 plus byte count; bounded background server hashing; and an explicit client opt-in to skip. Do not ship matching until the PhotoKit staging/payload equality checks in Section 7 pass. Any missing capability, stale or partial negative coverage, unsupported/oversized file, uncertain candidate, timeout, or server error must leave the item unskipped. The client can then continue with the existing upload flow only after a definitive `upload` result or explicit user choice; unresolved outcomes remain paused.

### Recommended defaults by open point

| Point | Recommended first-release default | Why / fallback |
|---|---|---|
| Folder scope and multi-folder limit | Let the user select one or more personal Files folders; cap a reconciliation request at the proposed 20 folders and a batch at 20 tickets. Initially disallow shared, group, and external mounts. | Keeps authorization and coverage understandable. Unsupported scope disables skip for that scope; upload-all remains available. |
| Scope identity / scan status | Store an explicit ordered folder-ID set for each import, sourced from the authenticated user's saved server-side comparison folders; report readiness/freshness per folder. | A saved named group of folders can be a later convenience. Changed scope invalidates negative decisions. |
| Upload-all wording and existing Connector-known assets | Label the choices to distinguish “Upload all newly selected items” from “Skip exact matches in indexed folders”; explain that existing Connector source-history behavior still applies. | Prevents implying that upload-all overrides existing `known` behavior. Do not add matching work or catalog reads to upload-all. |
| PhotoKit resources and byte equality | Keep `.photo` for image assets and `.video` for video assets. Gate release on fixture/device verification that the hashed staged file is exactly the upload source for edited photos, RAW+JPEG, and Live Photos. | If the same bytes cannot be proven, disable skip for that asset type until policy is changed and tested; never guess from metadata. |
| Supported formats / RAW | Start with JPEG, PNG, TIFF, HEIC/HEIF and common MOV/MP4/M4V video. Add each RAW variant only after fixtures confirm PhotoKit selection and server MIME/extension handling. | Unsupported formats return non-skipping `upload` reason; no broad “all image MIME” assumption. |
| Maximum file size | Treat 1 GiB as a provisional hard cap, not a committed product promise. Benchmark synthetic files from small photos through 1 GiB on local and remote storage; lower the initial cap if worker time, I/O, or resource limits exceed the gates below. | Over-cap catalog candidates get `decision=upload, reason=candidate_too_large`; they do not make the request 413 and never cause a skip. |
| Negative-coverage freshness | Enforce the accepted 24-hour limit plus matching non-empty folder ETag and a completed scan with no gaps. Display last-complete and expiry timestamps; expiry offers a forced full scan or explicit upload continuation. | This is the accepted product decision. Expired/partial coverage remains unknown until a new full scan completes; no age override alone can authorize a skip. |
| Positive match during partial aggregate coverage | Permit a row-specific positive only when its current file ID, user/folder membership, size, ETag and stored SHA-256/byte count all validate. | Aggregate partial coverage only blocks negative conclusions; if any row cannot be revalidated, return non-skipping uncertainty. |
| Worker limits and cancellation | Start with one file per fenced job, two concurrent hash workers per user at most, bounded retries, and no server-cancel feature in v1. | Local cancellation stops client work; disclose that queued indexing may continue. Add server cancel only with persisted cancel intent and lease-race tests. |
| Duplicate exact candidates | Choose the first by NFC-normalized relative path in case-sensitive UTF-8 byte order, then numeric folder ID, then numeric file ID; link and album-map only that file. | This is the accepted product decision. It is locale/request/DB-order independent and total even for equal paths; never link all copies. |
| External-link lifecycle / moved files | Store links separately from upload targets. Revalidate file ID, folder membership and ETag at album use. Missing, changed, inaccessible, or moved-out-of-scope files become stale; a later explicit scan/reconciliation may create a new link. | Do not follow moves by filename or silently retarget. Preserve idempotent replay of the original result after ambiguous timeout. |
| Catalog retention and cleanup | Retain fingerprints and external links indefinitely until user-requested targeted deletion; do not expire automatically. Offer only per-folder deletion and a separately confirmed delete-all action. | This is the accepted product decision. Preserve ordinary metadata and upload records; disclose that backup copies expire under a separate backup-retention policy. Measure row/index growth and review operational capacity. |
| Privacy notice | Show a versioned notice on first reconciliation access, before folder-list/scan/reconcile calls, describing server full-byte hashing, possible iCloud downloads, temporary iPhone files, indefinite retention, targeted deletion, and backup limits. | If user declines or the capability is unavailable, use upload-all and make no matching/hash request; keep deletion-only controls available. |
| Incomplete-coverage UX | Show “Some files could not be checked; none will be skipped based on a missing match” with **Warten/Wiederholen** or **Mit Upload fortfahren**. For expiry, show scan time and offer a forced full scan. | The choices and 24-hour refresh policy are accepted decisions. Continue uploads unresolved items only; independently verified exact positives may still be skipped. No “complete” wording for partial coverage. |

These are recommended defaults except for the accepted decisions stated in the summary and table. The remaining product choices are listed below; technical prerequisites are release gates and should not be waived by UX preference.

### Technical prerequisites and measurable release gates

1. **Payload identity (blocking):** prove on supported iOS versions and representative edited-photo, RAW+JPEG, and Live Photo libraries that the selected `.photo`/`.video` staged file is the byte stream passed to WebDAV and accepted by server-side completion verification. Test mutation/truncation between hashing and upload. If this cannot be proved for a class, disable skip for that class.
2. **Correctness and authorization (blocking):** PostgreSQL integration tests must cover owner/folder scoping, tickets before `uploads/prepare`, lease fencing, file changes during hashing, ETag restart, concurrent workers, idempotent timeout replay, album-link revalidation, and every non-skipping error state. No media hash or full content read occurs in a reconciliation HTTP request.
3. **Resource benchmark (blocking):** on synthetic files and isolated Nextcloud 35/PostgreSQL, record per-size and per-storage-class p50/p95/max hash duration, bytes/second, CPU, peak worker memory, temporary disk use, database query latency, queue wait, and rows/index bytes per 1,000 catalog files. Run at least 30 samples per size class and include at least 100 MiB and the provisional 1 GiB boundary. Initial gates: constant-memory streaming with worker RSS no more than 64 MiB above idle; max 1 GiB per job; no more than two active workers per user; each job has a configurable wall-clock deadline; if the p95 exceeds 10 minutes or a deadline is hit, mark coverage partial and stop/retry boundedly rather than report a hash. Revisit numeric gates from measured supported-host capacity before release.
4. **Client resource benchmark:** test iCloud-only originals, low-storage devices, cancellation and 100+ selected assets. At most two temporary originals may be present due to existing concurrency; estimate free space before each export when PhotoKit can provide a reliable size. If size/free-space cannot be established or export fails, keep the item unskipped, remove partial files and report a recoverable error. Do not persist originals or hashes for resume.
5. **Privacy and observability (blocking):** obtain explicit skip-mode opt-in and show the privacy notice before the first scan/hash. Log only aggregate counts, durations, stable error codes and bounded sizes; never hashes, media bytes, EXIF blocks, GPS/camera identifiers, or unnecessary file names. Redact request bodies. Add tests that inspect logs/analytics for forbidden fields.
6. **Safe fallback (blocking):** old server, absent capability, unsupported folder/type, stale or incomplete coverage, oversized candidate, failed hash, candidate race, malformed response, timeout with unresolved idempotency replay, or 5xx can never produce a skip. Keep the item paused for retry/user choice or use the ordinary upload only after a definitive `upload` outcome or explicit user direction. Upload-all stays unchanged.

### Decisions requiring product-owner input

- **Initial folder kinds:** confirm that version 1 supports personal Files folders only; shared/group/external mount support is deferred. Server-side per-user saved folder listing/add/remove is accepted.
- **Saved scopes UX:** choose whether to add named groups of folders later; recommendation is keep folder registration per user and select folder IDs per import in version 1.
- **Backup erasure communication:** choose/publish the backup retention period and wording. The app can confirm primary-database deletion only after commit; it cannot claim immediate erasure from backups unless backup lifecycle also guarantees it.
- **Privacy copy:** approve localized wording of the accepted notice for full-file server hashing, iCloud downloads, temporary storage, scope, indefinite retention, targeted deletion, and backup limits before the opt-in ships.
- **Scope expansion:** decide when shared/group/external mounts or additional RAW formats are worth the authorization and validation cost. Recommendation: defer until personal-folder metrics and fixtures are available.

### Delivery order

1. Resolve remaining product-owner decisions above and complete PhotoKit payload identity tests before enabling any UI.
2. Implement server schema and fenced background hashing with per-folder coverage, bounded resource use, metrics and PostgreSQL tests; metadata-only scans remain unchanged.
3. Add version negotiation and idempotent batch reconciliation/external links; retain current upload target and album semantics for existing imports.
4. Add iOS explicit opt-in, progress, local cancellation/resume state and safe fallback. A server job cancel API remains out of scope for v1.
5. Run isolated server/iOS acceptance gates, review measured limits, and seek separate approval before release or deployment.

## Source references reviewed

- iOS client source at the baseline commit: `PhotoLibraryModel.exportOriginal` selects `.photo`/`.video` and writes the selected resource to a temporary file; `InventoryCheck.runAssetJob` streams its SHA-256, then passes the same URL and identity to `WebDAVUploader`; `ContentIdentity.read` uses 1 MiB chunks; `InventoryCheckClient` posts inventory batches; `IOSClientRunGeneration` handles cancellation. The README describes foreground uploads and no import resume between starts.
- Server source at PR #8 head: `InventoryController` exposes v1/v2 inventory; `InventoryService` creates `uploadId` for `new` items before the client calls prepare; `UploadTargetService.prepare` creates/binds upload targets and currently reconciles only previously confirmed Connector content; `UploadService.acknowledge` verifies the stored file's size/SHA; `MetadataCatalogService.start/process` is metadata-only and returns an active user/folder job without a fingerprint mode; `MetadataCatalogRepository` persists catalog rows with user/folder/file identity and ETag fencing; `AlbumMembershipService`/`AlbumSyncOrchestrator` currently require `apc_assets.nextcloud_file_id` and `nextcloud_path` and verify that path's ID.
- Apple's [PHAssetResourceType](https://developer.apple.com/documentation/photos/phassetresourcetype) and [PHAssetResourceManager](https://developer.apple.com/documentation/photos/phassetresourcemanager) documentation was consulted for resource types and asynchronous file export. Runtime behavior for edited, RAW+JPEG, and Live Photo libraries remains an implementation test requirement.

Key risks are unbounded remote-storage latency, queue starvation by large videos, Nextcloud ETag implementations with weak change signaling, catalog index growth, and changed/deleted files after linking. The safe invariant is unchanged: **only a current, user-scoped, size-and-SHA-256 exact match may skip; uncertainty always follows the upload path or pauses for the user.**
