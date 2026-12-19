# Scan management API v1

All endpoints are under `/apps/apple_photos_connector/api/v1/reconciliation`. Requests require an authenticated Nextcloud user and HTTP Basic authorization with an app password, matching the existing connector API. Write requests with a JSON body require `Content-Type: application/json`; cookie-only requests are rejected. Error bodies use stable codes such as `{"error":{"code":"scan_not_found"}}` and never include exception messages.

## Profiles and folder selection

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/profiles` | List the caller's profiles |
| `POST` | `/profiles` | Create a profile |
| `PUT` | `/profiles/{id}` | Replace the caller's profile settings |
| `DELETE` | `/profiles/{id}` | Delete a profile; existing scan snapshots remain |
| `GET` | `/folders?parentId={id}&offset={n}&limit={n}` | List visible child folders for selection |

Create/update body:

```json
{
  "name": "Family photos",
  "folderIds": [123, 456],
  "includeSubfolders": true,
  "methods": ["sha256", "exif", "consistency"]
}
```

Folder IDs are stable Nextcloud file IDs. The server checks each ID at profile write and scan start, and resolves it again for every worker batch. Absolute paths are not stored in profiles. Folder listing pages up to 100 entries from a materialized directory; a directory with more than 5,000 direct children returns `truncated: true` and must not be represented as a complete list.

Malformed profile fields return `400 invalid_profile`. A positive folder ID that cannot be resolved to a currently readable folder returns `403 folder_unavailable`; failed profile writes do not persist a profile.

## Scan jobs

| Method | Path | Purpose |
| --- | --- | --- |
| `POST` | `/scans` | Queue a profile scan; body: `{"profileId": 4}` |
| `GET` | `/scans` | List up to 100 queued/running scans for the caller |
| `GET` | `/scans/{scanId}` | Read status, counters and summary |
| `POST` | `/scans/{scanId}/cancel` | Request cancellation at a batch boundary |
| `POST` | `/scans/{scanId}/resume` | Resume a failed or cancelled scan from its saved cursor |
| `GET` | `/scans/{scanId}/results?after={id}&limit={n}&category={exact\|exif}` | Read result groups by ID, at most 100 per page |

Status states are `queued`, `running`, `completed`, `failed`, and `cancelled`. `completed` can include `incomplete: true` when files were inaccessible, failed, changed during the scan, or deferred by hash limits, or when directories/candidate pools were skipped or truncated. There is no percentage because the total is unknown. `counters` includes visited/indexed files, `hashDeferred`, exact groups, EXIF candidate groups, skipped/failed files, and consistency counts.

Each result group has a category (`exact` or `exif`), a label (`sha256_match` or `exif_candidate`), current file IDs and their currently readable `paths`, comparison features, and `checkedAt`. A group shows at most 100 currently readable file IDs and includes `filesTruncated` when more were stored. Paths and access are resolved at read time; results whose current access is gone are omitted. Exact groups are revalidated against their saved SHA-256 and current file fingerprints. EXIF results are candidates only and are rechecked against current readable metadata.

## Errors

Common HTTP status/code pairs:

| Status | Code examples |
| --- | --- |
| 400 | `invalid_profile`, `invalid_profile_id`, `invalid_pagination`, `invalid_category` |
| 401 | `authentication_required` |
| 403 | `folder_unavailable` |
| 404 | `profile_not_found`, `scan_not_found` |
| 409 | `active_scan_limit`, `scan_not_resumable` |
| 415 | `json_required` |
| 500 | Stable operation-specific failure code |

## State and background behavior

Starting a scan snapshots folder IDs, recursion choice and methods. Later profile edits do not change it. One queued job processes one batch (25 files) and saves the cursor, counters and de-duplication IDs together. The database lease prevents two workers from claiming the same scan. The recovery job runs every five minutes, requeues queued work and expired leases, and stops requeueing a scan after repeated expired leases. A user can explicitly resume a failed/cancelled scan.

## Fields for a future UI

The UI can use profile IDs/names, visible folder IDs/names/relative paths, `nextCursor` offsets and `truncated`; scan ID/state/timestamps/counters; `incomplete`, `cancelRequested`, `errorCode`; and paged result groups. It should distinguish exact byte identity from possible EXIF similarity and display current paths only from result responses. It should not imply that `completed` means a full scan when `incomplete` is true.
