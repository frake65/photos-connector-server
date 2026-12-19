# Isolated Nextcloud 35 + PostgreSQL integration test

This directory contains an isolated, local-only test environment for the Apple Photos Connector reconciliation API. It never references `sabine.kettenbeil.de` or another external Nextcloud server.

## Images and isolation

- Nextcloud: `nextcloud:35.0.1-apache`; the official image's current Nextcloud 35 Dockerfile uses PHP 8.5 with `pdo_pgsql` and the PHP EXIF extension. The app declares PHP 8.2 as its minimum.
- PostgreSQL: `postgres:16.10-alpine3.21`.
- Test HTTP is published only on `127.0.0.1:18835` by default. PostgreSQL has no host port. Both services share a Docker `internal` network, which blocks their direct external network access.
- On a host where Docker does not publish the configured loopback port, the API test URL can be overridden with `APC_IT_TEST_URL`; `APC_IT_HOST_HEADER` can provide a trusted HTTP host name while connecting to the web container's address on the same internal network. Keep the network internal when using this fallback.
- The test project and its resources have fixed, distinct names: containers `apc-nc35-it-*`, volumes `apc_nc35_it_pgdata`, `apc_nc35_it_html`, and `apc_nc35_it_data`, and project `apc-nc35-integration`.
- The application package is built into a marked directory below the system temporary directory. The package build does not use the repository's `.build/` directory.
- Default passwords are synthetic test-only values. They may be overridden with `APC_IT_DB_PASSWORD`, `APC_IT_ADMIN_PASSWORD`, `APC_IT_OWNER_PASSWORD`, and `APC_IT_SECOND_PASSWORD`. Never set these to production credentials.

The Nextcloud tag is pinned to 35.0.1 and PostgreSQL to 16.10. For a formal test record, save the image IDs shown by `run.sh status`; those IDs identify the exact platform-specific image digests pulled on the test host.

## Requirements

- Docker Engine with Docker Compose v2 and permission to use the Docker daemon.
- Python 3 (standard library only) and a POSIX shell. The smoke command runs PHP regression and syntax checks inside the Nextcloud test container; an initial package build still uses the host PHP CLI through `check-package.sh`.
- Enough disk space for Nextcloud/PostgreSQL plus 11,100 small synthetic performance fixtures. `large-file` uploads one sparse-generated 256 MiB + 1 byte file to the isolated Nextcloud volume.
- For resource results, leave Docker Desktop/container metrics enabled. The performance script samples the web container's peak memory and CPU once per second; this does not substitute for PHP's job-history peak-memory metric.

## Start and verify

From the repository root:

```sh
tests/integration/run.sh up
tests/integration/run.sh status
tests/integration/run.sh smoke
tests/integration/run.sh performance
tests/integration/run.sh large-file
```

`up` builds and stages the release-shaped app package, starts the fresh database and Nextcloud 35, enables the Connector (which applies pending app migrations), sets Nextcloud to cron mode, and prints the actual server, PHP, and PostgreSQL versions. The package is mounted only into this test instance. The first start provisions Nextcloud using synthetic local credentials.

`smoke` reruns the standalone SQLite suite and PHP syntax checks inside the Nextcloud test container, re-enables the app on the installed instance, checks the PostgreSQL tables/indexes/nullability, creates synthetic users, and makes real HTTP/WebDAV requests. It covers profile CRUD, invalid folder/method/list input, authenticated and unauthenticated requests, user isolation, exact byte matches, same-size different content, cache invalidation, deletion and rename, metadata catalog scope/migration, parallel duplicate catalog starts, nested-folder metadata enumeration, unsupported MIME filtering, worker execution, cancellation, resume, and expired-lease recovery. Two isolated PHP service processes race on one scan ID to exercise PostgreSQL lease compare-and-set. Two more PHP processes concurrently call the production external-index repository's `IDBConnection::setValues()` method for the same unique user/file/path key; the test checks that one row remains and both writes succeed. A queued scan and the timed recovery job are then executed through Nextcloud's actual `occ` worker/execute commands.

`performance` uploads and scans flat directories of 100, 1,000, 4,999, and 5,001 entries. It records upload time, scan time, counters, completion/incomplete state, sampled web-container peak memory, and sampled CPU. The 5,001-entry scan must finish as incomplete with a skipped directory; it must never claim a complete inventory.

`large-file` transfers 256 MiB + 1 byte through WebDAV, runs a scan, and asserts one `hashDeferred`, `incomplete: true`, and no exact identity result.

The commands process Nextcloud's real queued scan class with `occ background-job:worker --once`. `run.sh` gives each worker invocation a 90-second timeout and each scan a bounded number of invocations. The container's configured memory limits are 1 GiB for PostgreSQL and 2 GiB for Nextcloud.

## Migration checks

The first `up` starts from an empty Nextcloud database, enables the current app and runs its migrations. `smoke` disables and re-enables the same app on the already installed instance, then executes read-only PostgreSQL assertions over all reconciliation tables, index definitions, primary/unique keys, foreign-key absence and nullable fields. `check-postgres.sh` uses only `DO` validation and `SELECT`; it does not alter the database.

This does not model upgrading an older installed app archive that has not yet seen migration 009100. For that path, prepare a disposable old-version app package from commit `d04d058`, install it into a newly created test volume, replace only that test app package with the current package, then run the normal Nextcloud app upgrade/migration flow and the same PostgreSQL assertions. Do not point this procedure at any existing Nextcloud data directory or database.

Both the old package at `d04d058` and the current package at `ae03d58` report app version `0.9.1`. Nextcloud's release guide says an app update must have a higher version number. That means this old-to-current package replacement is useful only as a migration-development fixture; it does not prove that an installed `0.9.1` instance will discover a same-version update. Before distributing the migration to existing `0.9.1` installations, the app version needs to advance in a separately authorized release change, then the upgrade scenario should be repeated through Nextcloud's normal updater. See the [Nextcloud 35 app release process](https://docs.nextcloud.com/server/stable/developer_manual/app_publishing_maintenance/release_process.html).

## Additional failure and access cases

The automated smoke suite does not yet provision Nextcloud shares or revoke their ACLs, kill a PHP process in the middle of a live PostgreSQL transaction, force a broken database connection, produce provider-dependent EXIF metadata, or test a browser session cookie without Basic authorization. These remain explicit integration cases. Run them only after `smoke` succeeds:

1. Create a second user-owned folder shared to `apc_owner`, scan it, revoke the share, and confirm a later result request omits the now-inaccessible file.
2. Start a scan over a large synthetic folder, stop one worker process while it is active, restart the worker, wait for the lease expiry/recovery tick, and verify counters and result groups do not repeat.
3. Stop PostgreSQL during a disposable scan, confirm the API exposes only a stable error code and the scan is not reported as complete, restart PostgreSQL, then explicitly resume.
4. Add small synthetic JPEGs with controlled EXIF metadata if Nextcloud's installed metadata providers expose the expected fields. Verify EXIF-only matches are categorized `exif` and never suppress or change an upload.
5. Review `background-job:history -c 'OCA\ApplePhotosConnector\BackgroundJob\ScanWorkerJob'` for per-job duration and PHP memory where available. Save the output with the image IDs and test log.

## ARM / Orange Pi Zero 3 assessment

No Orange Pi hardware measurement is produced by this setup. The image and Docker engine must run for the device architecture; the measured host/container results are not transferable as device measurements. `Folder::getDirectoryListing()` materializes all direct children before the app can apply its 5,000-entry cap. The 4,999-entry case also re-lists the directory for successive 25-file batches, so its runtime and peak memory need particular attention. The 5,001-entry case is deliberately skipped and marked incomplete. Treat Orange Pi suitability as unverified until measured on the actual board with its configured memory limit and storage.

## Stop and cleanup

```sh
tests/integration/run.sh down
```

`down` stops and removes only this project's containers/network while retaining the three named volumes and staged app package for a later run.

To remove the test dataset, use:

```sh
tests/integration/run.sh clean
```

The script checks Docker ownership labels on each named container/volume, checks that no foreign container uses a test volume, prints every target, and requires typing `apc-nc35-integration`. If any ownership check fails, it stops without removing anything. It then removes only those exact volumes and the repository-marked package staging directory. No other Docker volumes are pruned.

If repository code changes, run `tests/integration/run.sh down` and then `tests/integration/run.sh refresh-source` to rebuild only the marked staged package. It refuses to refresh while the web container still exists; persistent test volumes remain intact.

## Current execution status

On the machine where this configuration was prepared, Docker and Docker Compose are not installed or available on `PATH`, and there is no local PostgreSQL server. Therefore none of the Nextcloud/PostgreSQL, HTTP, background-job, file-fixture, or performance checks have run here. The current known local baseline is 412 passing SQLite assertions; the integration outcomes must be recorded after running these scripts on a Docker-enabled host.
