# Server fingerprint index foundation

This is an uncommitted implementation branch based on the verified PR #8 head
`768824921fb979ca67120253937c8c1b7e8a74a4`. It introduces server-side storage
and background indexing only. It does not implement a fingerprint lookup API,
client reconciliation, or automatic upload skipping. Do not treat stored hashes
as a match result yet.

## API surface

All endpoints require an authenticated Nextcloud user and HTTP Basic
authorization, following the app's existing API convention.

- `GET /api/v1/reconciliation-folders` lists the user's explicit folder
  registrations, current availability, coverage state, and last complete scan.
- `POST /api/v1/reconciliation-folders` registers `{ "folderId": 123 }` only
  when that folder is readable in the user's Files root and owned by that user.
- `DELETE /api/v1/reconciliation-folders/{folderId}` removes the selection and
  fences active scan workers. It does not remove Nextcloud files or fingerprint
  history; use the data-deletion API for that.
- `POST /api/v1/reconciliation-scans` starts/reuses an indexing job. Example:

  ```json
  { "folderId": 123, "batchSize": 25, "maxFiles": 5000,
    "maxBytes": 10737418240, "maxFileBytes": 1073741824,
    "maxSeconds": 30 }
  ```

  Each limit can be omitted. Server ceilings are 25 files per page, 50,000
  files, 100 GiB total bytes, 10 GiB per file, and 60 seconds for the configured
  per-file read limit. Batch size is clamped to 2–25, with a minimum of 2 for
  the Nextcloud 35 filtered-folder-row edge. The effective stream timeout is
  capped at 30 seconds per file even if `maxSeconds` is set higher; page size
  and cumulative file/byte limits bound each queued job. A running job for the
  same user and folder is returned instead of creating another.
- `GET /api/v1/reconciliation-scans/{scanId}` returns owner-scoped job and
  coverage status (`queued`, `running`, `completed`, `incomplete`, `failed`).
  Only `completed` means the folder enumeration and every supported readable
  file were fully fingerprinted.
- `POST /api/v1/reconciliation-data/deletions` requires `Idempotency-Key` and
  accepts `{ "scope": "folder", "folderId": 123 }` or `{ "scope": "all" }`.
  It returns a durable job ID. Poll
  `GET /api/v1/reconciliation-data/deletions/{deletionId}`; `confirmed: true`
  is returned only after the deletion transaction has committed.

Folder deletion clears that folder's fingerprints and scan history, leaves its
comparison-folder selection registered for a later rescan, and does not alter
normal uploads. All-data deletion clears the user's fingerprints, scan history,
and comparison-folder selections. Both operations are resumable in 100-row
transactions. Idempotent retries with the same key and request return the same
job; reusing a key for a different scope conflicts. Database records used to
recognize completed deletion retries are retained. Neither operation deletes
Nextcloud files or regular upload mappings. No external-file-link table exists
in this foundation, so there are no external links to remove yet.

## Persistence and fencing

Migration `009400` adds:

- `apc_reconciliation_folders` for explicit owner-scoped folder registrations,
  deletion/scan generation, current coverage, and the timestamp of the last
  complete scan;
- `apc_reconciliation_users` for account-wide generation and deletion state;
- `apc_recon_scan_jobs` for cursor, limits, counters, idempotency key, lease
  expiry and monotonic `lease_generation`;
- `apc_recon_fingerprints` for the user's folder/file IDs, SHA-256, byte count,
  MIME type, mtime, ETag, scan ID, and timestamp;
- `apc_recon_deletions` for idempotent deletion jobs and resumable row cursors.

The scanner reads via public Files `Folder::search`, `File::fopen`, and
`Folder::getById` APIs. Hashing is streamed in 1 MiB chunks. Unreadable,
unsupported, oversized, timed-out, and changed-during-read files are not stored
as fingerprints; those scans end `incomplete`. File ID, byte size, mtime, ETag,
MIME type, readability, and folder membership are rechecked after hashing.
Folder ETag changes discard partial hashes for the active scan and restart from
the beginning up to three times; repeated changes end `incomplete`.

Each worker claim increments a lease generation. A page write starts a
transaction, updates the job row using the current lease generation, then locks
and checks the account and folder generations/states before writing fingerprints
and advancing the cursor in that same transaction. Deletion first marks its
scope deleting and increments the relevant generation. A scan already holding
the row locks may commit first, after which deletion removes its rows; if
deletion commits first, the old worker's fence check fails. An interrupted
worker can be reclaimed after lease expiry; page writes are idempotent by
user/folder/file key.

## Limits and safety boundary

The configured API limits are stored on each durable scan job and cannot be
raised beyond server ceilings. A worker handles one search page per run. The
scanner has no fingerprint query endpoint yet, so it cannot claim that a
Nextcloud file currently exists or trigger a skip. A future lookup must also
revalidate current user scope, file identity, size, and content; a historical
fingerprint alone is not sufficient.

SHA-256 plus byte count is a strong practical identity check, not a mathematical
proof of collision impossibility. Public Files metadata and app-database commits
cannot be atomic together. Real Nextcloud/PostgreSQL integration is required for
storage-cache freshness, mount behavior, schema compatibility, lease races,
migration indexes, and DELETE/scan lock interactions.

No automatic cleanup or expiry is implemented. Fingerprints remain until the
user requests deletion. Hashes and file content are not written to logs.

## Verification status

Standalone PHP/SQLite tests exercise synthetic folder registration, hashing,
changed-file rejection, scan status, lease takeover, interrupted-run resume,
user isolation, and scoped/all deletion fencing. These are not PostgreSQL
evidence.

On 2026-10-27, the implementation was also exercised against the dedicated
`apc-nc35-integration` test stack: Nextcloud `35.0.1.1`, PostgreSQL
`16.10-alpine3.21`, Docker `29.9.2`, app `0.9.1`, worktree basis
`768824921fb979ca67120253937c8c1b7e8a74a4`. Only the dedicated internal
network, database and web container were used; the proxy remained stopped. The
database and app/data snapshots were verified before installation. Migrations
`009300Date20261027000000` and `009400Date20261027000000` each appear once in
`oc_migrations`. Read-only PostgreSQL inspection confirmed the primary keys,
owner and idempotency unique indexes, active-job indexes, lease indexes, and
fingerprint hash/scope indexes.

Observed PostgreSQL integration results:

- A folder containing two synthetic 68-byte PNGs completed with 2 fingerprints,
  3 search pages (including the empty end-confirmation page), and 136 bytes
  hashed. The coverage timestamp was written only on completion.
- A separate synthetic 1-GiB file exercised two overlapping Nextcloud workers.
  The first lease was expired during hashing; a repeated active-scan request
  queued the second worker, which claimed generation 2. The old worker could
  not advance the cursor or write a second fingerprint. After the contested
  data page, PostgreSQL showed one 1-GiB fingerprint, `attempts=2`,
  `lease_generation=2`, and exactly 1 GiB in the page counters. The confirming
  empty page then completed the scan at `attempts=3`, `lease_generation=3`.
- An interrupted 2-file scan resumed after an expired lease through the
  registered recovery job, advanced from its persisted cursor with a newer
  generation, and completed after its empty confirmation page.
- For the change-during-hash case, a synthetic 1-GiB file was shortened in
  place while the worker streamed it. The scan recorded `changed=1`, stored no
  fingerprint for that pass, and finished `incomplete`; the previous complete
  timestamp was not advanced. The in-place mutation was test injection only;
  production hashing uses Nextcloud Files APIs.
- A different synthetic user received HTTP 404 when requesting the first
  user's scan. Removing a folder while its scan was queued made that scan
  `failed` with `folder_unavailable` and `coverage=failed`.
- Folder-scoped deletion during an active scan terminalized and fenced the old
  worker. Repeating the same idempotency key returned the same deletion ID;
  completion was reported only after commit. The folder selection remained,
  reconciliation fingerprints were cleared, and regular upload targets stayed
  at 101 rows. Account-wide deletion likewise returned the same ID on retry,
  removed the test user's 4 fingerprints, 6 scan rows, and 2 folder selections,
  and left the regular upload target count at 101. A selected folder removed
  before worker execution produced terminal `failed` / `folder_unavailable`
  coverage.

These tests used only synthetic local-storage files. Mounted-folder/alias
behavior, storage-cache behavior on external mounts, and a production-like
filesystem backend remain untested. No fingerprint lookup API, client
reconciliation, external-file link table, or automatic upload skipping is
implemented. Retention remains indefinite until user-requested deletion; there
is no automatic cleanup. These results validate this test path, not release
readiness or the complete reconciliation feature.
