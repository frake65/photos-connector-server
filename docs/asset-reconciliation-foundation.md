# Asset reconciliation foundation

## Existing components reused

- `InventoryService` and `InventoryRepository` retain the PhotoKit identities and existing Nextcloud file ID/path on `apc_assets`.
- `UploadTargetService` and `UploadedFileLocator` already verify upload targets through the user-scoped Nextcloud filesystem API and calculate SHA-256 from locked file streams. Their behavior remains unchanged.
- `ContentIdentityRepository` stores confirmed Connector upload hashes by user and size. The new external-file cache does not feed this repository and cannot trigger reuse.
- Album inventory and synchronization remain independent and unchanged.
- The app has no existing background job for file indexing. The foundation exposes a bounded, resumable service method but does not register a job or add an endpoint.
- Protocol v1/v2 routes and response shapes are unchanged; no client upgrade is required.

## New pieces

- `AssetConsistencyService` reads mapped asset rows, resolves each file ID beneath the named user's visible file root, and reports `present`, `moved`, `missing`, or `unknown`. It does not update mapping rows. It also flags file IDs referenced by multiple asset identities.
- `ExternalFileInventoryService` starts only when that user's external-inventory setting is enabled. It only traverses the selected relative folder under `IRootFolder::getUserFolder($user)`. It returns bounded batches and an opaque resumable cursor. Each inspected file is read-only; inaccessible entries are reported without opening their contents. Exact SHA-256 plus byte-size candidates can be listed from the per-user index when the separate SHA option is enabled; this does not create or change an APC mapping. Before returning candidates, the service resolves each file ID again inside the same user's visible root and checks readability, size, mtime, ETag and current path.
- `ExternalFileIndexRepository` stores user/file-ID/path scoped size, MIME type, mtime, ETag, SHA-256 and normalized Nextcloud metadata. Matching file ID, size, mtime and Nextcloud ETag reuses the stored SHA-256, including for multiple visible paths to one shared file ID. Changed fingerprints trigger a new hash; candidate lookup excludes stale, moved, deleted, unreadable or inaccessible nodes. A rescan writes a new path entry for a move; stale rows are retained but cannot be returned as live candidates. Files above 256 MiB or deferred by the per-batch hashing budget have a null hash and cannot match SHA candidates.
- `ExifCandidateMetadata` extracts a bounded allowlist of capture time, subseconds, timezone, camera make/model, dimensions, GPS and image identifiers from Nextcloud file metadata. EXIF fields can be compared into shared candidate evidence only; they are not a content identity or mapping decision.
- `AssetReconciliationSettings` defines independent user-scoped, default-off settings for external indexing, future SHA-256 reuse and EXIF candidate discovery. Non-byte-identical automatic mapping is reserved, always false, has no setter, and has no UI entry.

## Persistence and compatibility

Migration `Version009000Date20261014000000` adds `apc_external_files` and a non-unique `(user_id, nextcloud_file_id)` lookup index on `apc_assets`; it does not update existing APC rows. A unique `(user_id, file_id, path_key)` key scopes cached data to a user's visible path while allowing the same shared file ID to appear under multiple paths. `(user_id, sha256, bytes)` supports exact-content lookup. `path_key` is a SHA-256 of the relative path, avoiding an index over an unbounded text column. The prior Connector tables and API endpoints are untouched. The migration uses Nextcloud/Doctrine schema APIs and standard BIGINT/STRING/TEXT columns and composite indexes. SQLite migration/index tests pass; no Nextcloud 35 or PostgreSQL runtime is available in this workspace, so those remain integration checks rather than runtime-verified compatibility.

## Operational limits and risks

- Batch size is clamped to 1–100 indexed files and directory-node traversal to four times that count. No more than 64 MiB of additional hashing is budgeted per batch after the first hashed file; one eligible first file can itself be as large as 256 MiB. Hashing streams in 1 MiB chunks. Larger or budget-deferred files keep metadata and size but have no hash until later processing; there is no resumable partial hash.
- A single Nextcloud directory listing is materialized by the Files API before the node budget applies. Therefore, an extremely large flat directory can still require memory proportional to all immediate children and must not be scanned on low-RAM ARM systems until runtime measurement or a paged traversal API is available. No whole-tree performance benchmark has been run.
- A file read, lock, metadata or database exception currently aborts that batch call rather than returning a per-file `failed` result. Successfully processed rows before the failure remain stored and the caller must resume from the last known cursor; the interrupted node is retried when that cursor is retried. The standalone fixture confirms earlier cache rows remain intact, but does not emulate Nextcloud DB failure/transaction behavior.
- Multiple concurrent scans can race on the unique `(user_id,file_id,path_key)` insert: file locks are shared because inventory is read-only and do not serialize database inserts. No concurrent index-writer test is available yet; a portable retry/upsert strategy should be decided before exposing scan execution to concurrent callers.
- The cursor is validated against the selected root path but is not signed. It is an internal service cursor and must not be exposed across users or trusted as an authorization token by a future controller.
- The cache is updated as files are processed. An interrupted scan keeps completed rows and does not mark unvisited files missing; stale external-index rows are not purged, so long-term cache growth needs a separate retention design.
- Nextcloud metadata availability depends on installed metadata providers and file type. Empty/incomplete EXIF stays null. No EXIF parser package or external service is added.
- The SHA-256 reuse and EXIF candidate flags are scaffolding only. No upload, inventory, album-sync or automatic mapping path reads these flags or the external cache yet.

## Later client integration questions

1. Which user-selected folder roots should be persistently authorized for scans, and how should revocation work?
2. Should large files be supported by resumable chunk hashing, and what per-user resource budget is acceptable?
3. Which Nextcloud Photos metadata provider keys and date/GPS conventions must be supported across deployed versions?
4. What evidence and user confirmation should be required before a byte-identical external file is reused during upload?
5. Should an explicit API endpoint or background job own scan lifecycle and cursor persistence?
6. How should concurrent index writes and stale cache retention be handled before user-visible scan access is added?
