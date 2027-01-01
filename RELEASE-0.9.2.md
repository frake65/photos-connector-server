# Photos Connector 0.9.2

This release updates the server-side Nextcloud app `apple_photos_connector`.
The matching setting in the iOS and macOS companion apps ships separately.

## Changes

- Optional "compare in the target folder only": inventory v2 accepts
  `scopeFolder`. With it, a photo or video counts as present only while its
  file lies inside the target folder. A file that lies only elsewhere in the
  Nextcloud is copied into the target folder on the server, so the client does
  not upload it again; only if the copy fails does the client upload it. The
  file at the old location is left untouched.
- In the synced Photos albums, the entry of a replaced file moves to its copy.
- `GET /api/v1/status` announces `features.inventoryScopeFolder`. Clients offer
  the setting only on servers that announce it.
- Requests without `scopeFolder` behave exactly as in 0.9.1.

## Compatibility

- App ID: `apple_photos_connector`
- PHP: 8.2 or newer
- Declared Nextcloud version: 35 only
- Declared Nextcloud Photos range: 7.0.0–8.0.0

## Upgrade notes

0.9.2 adds the database migration `Version009200Date20270101000000`, which
adds two nullable columns (`apc_uploads.scope_folder`,
`apc_assets.superseded_file_id`). Create a backup before updating, then install
over the existing app using the normal Nextcloud app update process.
