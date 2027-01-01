# Changelog

Changes follow the Keep a Changelog categories. This package contains the server
app; companion macOS changes below are provided for context.

## [Unreleased]

### Added
- `uploads/prepare` marks a file the server just copied into the target folder
  with `copiedOnServer: true`, so the apps can count it apart from uploads.
- Administration page "Photos Connector" to check the imported files of all
  accounts: quick check (presence and size), content check (SHA-256) and
  rescan. Lists files by status, account and name, and shows the last result.
- Rescan refreshes Nextcloud's file index from storage and corrects outdated
  references: files that were moved, renamed or restored are recognized by
  their content instead of being uploaded again or failing the album sync.
  Files themselves are never written, moved or deleted.
- occ commands `apple-photos-connector:files:status`, `files:list`,
  `files:check` and `files:rescan`.
- "Albums" tab and the occ commands `apple-photos-connector:album:check` and
  `album:repair`: compare the transferred albums with Nextcloud Photos, show
  missing albums, missing photos and entries of replaced files, and repair the
  selected albums. Nothing is repaired without an explicit selection.
- Clean up missing files: removes their database entries after searching for
  each file again, from the administration page (with confirmation) or with
  `apple-photos-connector:files:cleanup` (`--dry-run`, `--include-trash`,
  `--force`). Files that turn up again, cannot be reached, lie in the trash or
  belong to an import of the last hour are kept (app version 0.9.4).
- The cleanup can also remove entries with status "Not uploaded" that have not
  been part of an import for 30 days and have no file in Nextcloud
  (`files:cleanup --not-uploaded`).
- "Do not import again" for missing files, from the administration page or with
  `apple-photos-connector:files:exclude` (`--undo`, `--dry-run`, `--force`):
  later imports skip the photo, for iCloud photos from every device of the
  account. The inventory answers `known` for it, so no client update is needed.
  The mark ends when it is undone or the file turns up again. Adds the nullable
  column `apc_assets.excluded_at` (app version 0.9.5).
- The check tells files in the trash, and files that exist but cannot be
  reached by the account, from deleted files.
- Migration adds the table `apc_file_checks` (app version 0.9.3).

### Fixed
- Album sync no longer fails on an album entry whose replaced file is gone.
- Without Nextcloud Photos, only `album:sync` is unavailable in occ instead of
  every command registered after it.

## [0.9.2] - 2027-01-01

### Added
- Optional `scopeFolder` on `POST /api/v2/inventory`. When set, an asset
  counts as present only while its current file lies inside that folder;
  otherwise it gets an upload ticket even if the file exists elsewhere.
  Prepare and completion of such a ticket stay inside the folder: no
  reservation outside it is reused. Identical content that lies elsewhere is
  copied into the reserved target on the server (prepare answers `present`),
  so the client does not upload it again; the file at the old location is
  left untouched. In the asset's synced Photos albums, the entry of the
  replaced file moves to the copy (`apc_assets.superseded_file_id`). Requests without `scopeFolder` behave as
  before. `GET /api/v1/status` announces the feature as
  `features.inventoryScopeFolder`, so clients offer the setting only on
  servers that support it. Adds the nullable column `apc_uploads.scope_folder` (app version
  0.9.2 so the migration runs).

### Deprecated
- `POST /api/v1/inventory`. Both companion clients (macOS and iOS) now use
  `POST /api/v2/inventory` with an `Idempotency-Key`. v1 keeps working for
  now and answers with `Deprecation: @1797811200` and a
  `Link: <…/api/v2/inventory>; rel="successor-version"` header; a later
  release removes it.

## [0.9.1] - 2026-10-10

### Fixed
- Reject malformed album sync identifiers and selection lists instead of
  accepting incomplete input as a successful sync.
- Validate album inventory membership arrays before writing and return a
  generic server error for unexpected inventory failures.
- Return generic album sync operation messages rather than underlying
  exception text.

### Added
- Report unknown album membership identities in the inventory response.
- Cover malformed album requests, rollback and sanitized error responses with
  controller scenarios.

### Compatibility
- Limit the declared Nextcloud version to 35 because a Nextcloud 34 test
  instance is no longer available.

## [0.9.0] - 2026-10-05

### Changed
- Continue the Inventory-v2 and user-scoped idempotency behavior introduced in
  0.8.8, with server-side replay protection and non-destructive imports.
- Keep the current companion-client behavior: selected assets are processed in
  bounded 100-asset tranches; known files are skipped by inventory and
  incomplete uploads are retried by a later import.

### Compatibility and limitations
- Requires Nextcloud 34–35, PHP 8.2 or newer, Nextcloud Photos and the
  compatible Photos Connector companion app. Inventory protocol v2 is required.
- No new end-to-end or performance success is claimed. The controlled 100-asset
  client test remains open after `InventoryCore.UploadError code=8` before a
  verifiable inventory transport event. The previous 1,218-asset server run
  remains unchanged and is not a valid client-resume test.

## [0.8.8] - 2026-09-25

### Added
- Add Inventory protocol v2 capability negotiation and transactional,
  user-scoped idempotency-key replay for inventory requests. Inventory v1,
  upload endpoints, and album endpoints remain unchanged.

### Verified
- Prepare the 0.8.8 package with the repository-local lint, runtime and
  archive checks before signing.
- Keep the unsigned release archive free of `appinfo/signature.json`; add the
  official signature only during the controlled Nextcloud signing step.
- Move release, documentation, website and issue links to the dedicated server
  repository.

## [0.8.7] - 2026-09-24

### Changed
- Publish the Photos Connector product metadata in English and German.
- Document photo and video import, album transfer, additive delta imports and non-destructive overwrite protection.
- Publish the signed `apple_photos_connector-0.8.7-signed.tar.gz` release archive.

## [0.8.6] - 2026-09-18

### Fixed
- Recover deleted Nextcloud Photos albums selected through the memberships of
  already imported assets, including requests with no explicit album selection.
- Restore every already imported membership in each directly affected album;
  skip unimported assets, do not expand recovery into other albums, and do not
  upload known files again.
- Clear an earlier album-resolution error only when a later membership
  operation successfully resolves that same album. Count the actual Photos
  action in `albumsCreated` / `albumsReused` and preserve genuine membership
  failures in `summary.errors`.
- Keep repeated recovery runs idempotent.

### Changed
- Prepare 0.8.1 for the App Store: SPDX license, documentation and support links,
  full license text and validated app-ID archive layout.
- Declare Nextcloud 34–35 compatibility and accept Photos 8.0.0 alongside 7.0.0.
- Unregister the two development-only album OCC commands; retain administrator
  album sync and the development classes.

### Verified
- Manually verified album recovery and idempotence against Nextcloud 35 and
  Photos 8.0.0: selected imported assets restored affected albums and their
  imported memberships without duplicate uploads or false error results.

## [Unreleased]

## [0.8.5] - 2026-09-18

### Fixed
- Recover all previously imported asset memberships in affected albums without
  expanding selection transitively or uploading files again.
- Report newly created and reused Photos albums based on the actual Photos lookup.

### Tests
- Cover multi-album recovery, unselected imported memberships, unrelated albums,
  skipped unimported assets and idempotent recovery.

## [0.8.4] - 2026-09-18

### Fixed
- Use Nextcloud's supported query expression for selected-asset album membership lookup.
- Add DEBUG-only album recovery stage diagnostics and sanitized failure details without stack traces.

### Tests
- Match Photos 8.0.0 `AlbumMapper` method signatures in the SQLite harness and remove the unsupported `col()` test helper.

## [0.8.3] - 2026-09-18

### Fixed
- Recover albums related to selected imported assets even when the client sends
  an empty explicit album selection; match stable `local:` and `cloud:` asset IDs.
- Restrict asset-scoped recovery to albums containing selected imported assets.

## [0.8.2] - 2026-09-15

### Fixed
- Improve cancellation feedback and preserve completed upload results when an
  import is cancelled.
- Clarify that known media were already present before the current import run.
- Make the import-status detail list visibly scrollable and keep long messages readable.

## [0.8.1] - 2026-09-14

### Changed
- Remove obsolete retransferMissing behavior. Normal inventory of selected
  assets still recovers missing files; present files remain known. Legacy fields
  are tolerated.

### Fixed
- Companion macOS app: Login Flow v2 polling, credential handling, connection
  reset, Settings layout and localization of changed UI elements.
- Companion macOS app: central 20-second normal request timeout; the 1800-second
  upload timeout remains unchanged.
- Companion macOS app: per-item upload failure visibility, partial-run summaries,
  coordinated WebDAV folder creation and bounded retries for locked folders.

### Added
- Companion macOS app: separate debug window and library/selection summary.

## [0.8.0]

### Added
- Source-scoped identities, server-authoritative inventory and import runs.
- Original WebDAV uploads with reservations, collision protection, byte/hash
  verification and recovery after interrupted acknowledgements.
- Additive album inventory and Nextcloud Photos membership synchronization.
- Universal macOS companion app distributed separately from the server package.
