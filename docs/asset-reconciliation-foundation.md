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
- `ExternalFileInventoryService` starts only when that user's external-inventory setting is enabled. It only traverses the selected relative folder under `IRootFolder::getUserFolder($user)`. It returns bounded batches and an opaque resumable cursor. Each inspected file is read-only; inaccessible entries are reported without opening their contents. Exact SHA-256 plus byte-size candidates can be listed from the per-user index when the separate SHA option is enabled; this does not create or change an APC mapping.
- `ExternalFileIndexRepository` stores user/file-ID scoped path, size, MIME type, mtime, SHA-256 and normalized Nextcloud metadata. A matching file ID, size, mtime and Nextcloud ETag reuses the stored SHA-256. Files above 256 MiB are recorded without hashing (`hashDeferred`) so one unusually large file cannot monopolize a batch.
- `ExifCandidateMetadata` extracts a bounded allowlist of capture time, subseconds, timezone, camera make/model, dimensions, GPS and image identifiers from Nextcloud file metadata. EXIF fields can be compared into shared candidate evidence only; they are not a content identity or mapping decision.
- `AssetReconciliationSettings` defines independent user-scoped, default-off settings for external indexing, future SHA-256 reuse and EXIF candidate discovery. Non-byte-identical automatic mapping is reserved, always false, has no setter, and has no UI entry.

## Persistence and compatibility

Migration `Version009000Date20261014000000` adds `apc_external_files` and a non-unique `(user_id, nextcloud_file_id)` lookup index; it does not update existing APC rows. The unique `(user_id, file_id)` key scopes cached data to a user's visible node identity. The prior Connector tables and API endpoints are untouched. Nextcloud user-folder and node APIs are used instead of direct disk paths or global file-cache queries.

## Operational limits and risks

- Batch size is clamped to 1–100 files and directory-node traversal to four times that count. A single Nextcloud directory listing is materialized by the Files API, so an extremely large flat directory can still require memory proportional to that directory's immediate children.
- Hashing streams in 1 MiB chunks. A single file is capped at 256 MiB for this initial inventory; larger files keep metadata and size but have no hash until a later design supports resumable hashing.
- The cursor is validated against the selected root path but is not signed. It is an internal service cursor and must not be exposed across users or trusted as an authorization token by a future controller.
- The cache is updated as files are processed. An interrupted scan keeps completed rows and does not mark unvisited files missing; no cleanup behavior exists.
- Nextcloud metadata availability depends on installed metadata providers and file type. Empty/incomplete EXIF stays null. No EXIF parser package or external service is added.
- The SHA-256 reuse and EXIF candidate flags are scaffolding only. No upload, inventory, album-sync or automatic mapping path reads these flags or the external cache yet.

## Later client integration questions

1. Which user-selected folder roots should be persistently authorized for scans, and how should revocation work?
2. Should large files be supported by resumable chunk hashing, and what per-user resource budget is acceptable?
3. Which Nextcloud Photos metadata provider keys and date/GPS conventions must be supported across deployed versions?
4. What evidence and user confirmation should be required before a byte-identical external file is reused during upload?
5. Should an explicit API endpoint or background job own scan lifecycle and cursor persistence?
