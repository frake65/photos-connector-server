<?php
declare(strict_types=1);

use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use OCA\ApplePhotosConnector\Service\{FileCheckFilter,FileCheckService,StorageUnavailable,UploadedFileLocator};

/** TestFiles with lookup by file ID, and an index that can lag behind the storage. */
final class CheckFiles extends TestFiles {
    public array $refreshed = [];
    public ?Throwable $failure = null;
    public array $remains = [];
    public function remains(int $fileId): ?string { return $this->remains[$fileId] ?? null; }
    public function refreshIndex(string $user, string $path, ?int $fileId): void { $this->refreshed[] = $path; }
    public function candidates(string $user, string $path, ?int $fileId): array {
        if ($this->failure) { throw $this->failure; }
        $paths = isset($this->files[$path]) ? [$path] : [];
        $moved = array_search($fileId, $this->files, true);
        if ($moved !== false && $moved !== $path) { $paths[] = $moved; }
        return array_map(fn (string $found): array => ['path' => $found, 'fileId' => $this->files[$found], 'bytes' => strlen($this->contents[$found] ?? 'ORIGINAL')], $paths);
    }
}

function fileCheckScenarios(): void {
    $make = function (): array {
        $f = new RetargetFixture();
        $files = new CheckFiles();
        $files->files = $f->files->files;
        $repo = new FileCheckRepository(new TestHarness\Connection($f->pdo));
        return [$f, $files, $repo, new FileCheckService($repo, $f->repo, $files)];
    };
    $all = new FileCheckFilter();
    $first = fn (FileCheckRepository $repo): array => $repo->page(new FileCheckFilter(), 0, 10)[0];

    [$f, $files, $repo, $service] = $make();
    check($repo->summary($all)['unchecked'] === 1 && $repo->users() === ['retarget'], 'FC1: imported files start unchecked');
    $f->inventory->ingest($f->user, $f->source, [['localIdentifier' => 'pending', 'filename' => 'pending.jpg', 'mediaType' => 'image']]);
    check($repo->summary($all)['not_uploaded'] === 1 && $repo->count($all) === 2 && $repo->count($all, true) === 1, 'FC2: assets without an upload are counted but not checkable');
    $result = $service->run($all, FileCheckService::QUICK);
    check($result['processed'] === 1 && $result['counts']['ok'] === 1 && $result['next'] === null && $first($repo)['content_checked_at'] === null, 'FC3: quick check records presence without claiming verified content');
    $service->run($all, FileCheckService::FULL);
    $verified = $first($repo)['content_checked_at'];
    $service->run($all, FileCheckService::QUICK);
    check($verified !== null && $first($repo)['content_checked_at'] === $verified, 'FC4: a later quick check keeps the time of the content check');

    $files->contents[$f->old['path']] = 'ORIGINA1';
    check($service->run($all, FileCheckService::FULL)['counts']['changed'] === 1, 'FC5: same-size content change is found by the full check');
    check($service->run($all, FileCheckService::QUICK)['counts']['changed'] === 1, 'FC6: a quick check does not hide a known content change');
    check($service->run($all, FileCheckService::RESCAN)['repaired'] === 0 && $f->current() === $f->old, 'FC7: changed content is reported, never accepted as the original');

    [$f, $files, $repo, $service] = $make();
    $files->files = ['Holiday/renamed.jpg' => 100];
    $result = $service->run($all, FileCheckService::FULL);
    check($result['counts']['outdated'] === 1 && $first($repo)['found_path'] === 'Holiday/renamed.jpg' && $f->current() === $f->old && $files->refreshed === [], 'FC8: checking reports a moved file without changing references');
    $result = $service->run(new FileCheckFilter(status: 'problems'), FileCheckService::RESCAN);
    $asset = $f->repo->asset($f->user, $f->source['sourceId'], (int)$f->old['asset_id']);
    check($result['repaired'] === 1 && $result['counts']['ok'] === 1 && $f->current()['path'] === 'Holiday/renamed.jpg' && (int)$f->current()['id'] === (int)$f->old['id']
        && $asset['nextcloud_path'] === 'Holiday/renamed.jpg' && $f->current()['path_key'] === hash('sha256', 'Holiday/renamed.jpg'), 'FC9: rescan follows a moved file');
    $f->files->files = $files->files;
    check($f->scan()['assets'][0]['state'] === 'known', 'FC10: after the rescan the next import does not upload the moved file again');

    $files->files['Holiday/renamed.jpg'] = 555;
    check($service->run($all, FileCheckService::QUICK)['counts']['outdated'] === 1 && $service->run($all, FileCheckService::RESCAN)['repaired'] === 1
        && (int)$first($repo)['nextcloud_file_id'] === 555
        && (int)$f->repo->asset($f->user, $f->source['sourceId'], (int)$f->old['asset_id'])['superseded_file_id'] === 100, 'FC11: a restored file gets its new file ID, and the dead ID is kept for its album entries');

    $files->files = ['Holiday/renamed.jpg' => 700, 'Elsewhere/original.jpg' => 555];
    $files->contents['Holiday/renamed.jpg'] = 'FOREIGN!';
    $service->run($all, FileCheckService::RESCAN);
    check($f->current()['path'] === 'Elsewhere/original.jpg', 'FC12: a foreign file at the old path does not hide the moved original');

    $files->files = ['Taken/spot.jpg' => 555];
    $f->repo->insertTarget(['user_id' => $f->user, 'source_id' => $f->source['sourceId'], 'asset_id' => $f->old['asset_id'], 'filename' => 'spot.jpg',
        'path' => 'Taken/spot.jpg', 'path_key' => hash('sha256', 'Taken/spot.jpg'), 'bytes' => 1, 'sha256' => str_repeat('0', 64), 'attempt' => 0]);
    $result = $service->run($all, FileCheckService::RESCAN);
    check($result['counts']['outdated'] === 1 && $first($repo)['detail'] === 'not_relinked' && $f->current()['path'] === 'Elsewhere/original.jpg', 'FC13: a path reserved by another target is never taken over');

    $files->files = [];
    check($service->run($all, FileCheckService::QUICK)['counts']['missing'] === 1 && $repo->summary($all)['missing'] === 1, 'FC14: missing file');
    foreach ([['locked', new OCP\Lock\LockedException('busy')], ['storage_unavailable', new StorageUnavailable('gone')], ['unreadable', new RuntimeException('secret path')]] as [$detail, $failure]) {
        $files->failure = $failure;
        $service->run($all, FileCheckService::FULL);
        check($first($repo)['status'] === 'error' && $first($repo)['detail'] === $detail, "FC15: a failed check is recorded as $detail, not as a missing file");
    }

    // A file used by two assets (same bytes from two libraries) is followed for both.
    [$f, $files, $repo, $service] = $make();
    $f->pdo->exec("INSERT INTO apc_assets (user_id,source_id,local_identifier,filename,media_type,first_seen_at,last_seen_at,current_upload_target_id,nextcloud_file_id,nextcloud_path) VALUES ('retarget','c50e8400-e29b-41d4-a716-446655440000','shared','50%_off.jpg','image','now','now',{$f->old['id']},100,'{$f->old['path']}')");
    $files->files = ['New place.jpg' => 100];
    $page = $service->run($all, FileCheckService::RESCAN, 0, 1);
    check($page['processed'] === 1 && $page['next'] !== null && $repo->summary($all)['ok'] === 2, 'FC16: one rescan updates every asset that shares the file');
    check($service->run($all, FileCheckService::RESCAN, $page['next'])['processed'] === 1, 'FC17: the cursor continues after the last processed asset');
    check($repo->count(FileCheckFilter::from(search: '50%_')) === 1 && $repo->count(FileCheckFilter::from(search: '%%')) === 0, 'FC18: search treats wildcards literally');
    check($repo->count(FileCheckFilter::from(user: 'nobody')) === 0 && $repo->count(FileCheckFilter::from(assetIds: ['1'])) === 1, 'FC19: account and selection filters');
    foreach ([['status' => 'bogus'], ['assetIds' => ['x']], ['assetIds' => 'x'], ['user' => []]] as $invalid) {
        rejects(fn () => FileCheckFilter::from(...$invalid), 'FC20: invalid filter rejected');
    }

    // A new upload makes the old result irrelevant.
    [$f, $files, $repo, $service] = $make();
    $service->run($all, FileCheckService::FULL);
    $f->missing(); $run = $f->scan(); $new = $f->reserve($run); $f->files->files[$new['path']] = 200; $f->ack($run, $new['path']);
    check($repo->summary($all)['unchecked'] === 1, 'FC21: a new upload resets the check result');
}

/** The index is only cleaned while the storage itself is demonstrably there. */
function fileIndexRefreshScenarios(): void {
    $storage = new class {
        public bool $file = true, $root = true;
        public int $mtime = 5;
        public array $calls = [];
        public function getId(): string { return 'home::u'; }
        public function file_exists(string $path): bool { return $this->file; }
        public function is_dir(string $path): bool { return $this->root && $path === 'files'; }
        public function filesize(string $path): int { return 8; }
        public function filemtime(string $path): int { return $this->mtime; }
        public function getCache(): self { return $this; }
        public function getUpdater(): self { return $this; }
        public function get(string $path): object { return new class { public function getSize(): int { return 8; } public function getStorageMTime(): int { return 5; } }; }
        public function update(string $path): void { $this->calls[] = "update $path"; }
        public function remove(string $path): void { $this->calls[] = "remove $path"; }
    };
    $node = new class($storage) implements OCP\Files\File {
        public int $locks = 0;
        public function __construct(private object $storage) {}
        public function getId(): int { return 1; }
        public function getStorage(): object { return $this->storage; }
        public function getInternalPath(): string { return 'files/a.jpg'; }
        public function lock(int $mode): void { $this->locks++; }
        public function unlock(int $mode): void { $this->locks--; }
    };
    $root = new class($node, $storage) implements OCP\Files\IRootFolder {
        public function __construct(private object $node, private object $storage) {}
        public function getUserFolder(string $user): object { return $this; }
        public function getStorage(): object { return $this->storage; }
        public function getInternalPath(): string { return 'files'; }
        public function get(string $path): object { return $this->node; }
    };
    $locator = new UploadedFileLocator($root);
    $locator->refreshIndex('u', 'a.jpg', 1);
    check($storage->calls === [], 'FI1: an unchanged file leaves the index and its parent folders alone');
    $storage->mtime = 6;
    $locator->refreshIndex('u', 'a.jpg', 1);
    $storage->file = false;
    $locator->refreshIndex('u', 'a.jpg', 1);
    check($storage->calls === ['update files/a.jpg', 'remove files/a.jpg'], 'FI2: changed and deleted files update the index');
    $storage->root = false;
    try { $locator->refreshIndex('u', 'a.jpg', 1); throw new LogicException('Missing storage ignored'); } catch (StorageUnavailable) {}
    check(count($storage->calls) === 2 && $node->locks === 0, 'FI3: an unavailable storage never clears the index and releases the lock');
}

/** Cleanup removes what is provably gone, and nothing else. */
function fileCleanupScenarios(): void {
    $make = function (): array {
        $f = new RetargetFixture();
        $files = new CheckFiles();
        $repo = new FileCheckRepository(new TestHarness\Connection($f->pdo));
        $service = new FileCheckService($repo, $f->repo, $files);
        $service->run(new FileCheckFilter(), FileCheckService::QUICK);
        return [$f, $files, $repo, $service];
    };
    $all = new FileCheckFilter();
    $count = fn (RetargetFixture $f, string $table): int => (int)$f->pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    $tables = ['apc_assets', 'apc_uploads', 'apc_upload_targets', 'apc_content_targets', 'apc_content_identities', 'apc_file_checks', 'apc_album_memberships'];

    [$f, $files, $repo, $service] = $make();
    $f->pdo->exec("INSERT INTO apc_album_memberships (user_id,source_id,album_id,asset_id,first_seen_at,last_seen_at) VALUES ('retarget','{$f->source['sourceId']}',1,{$f->old['asset_id']},'now','now')");
    check($service->cleanup($all, dryRun: true)['removed'] === 1 && $count($f, 'apc_assets') === 1, 'FX1: a dry run removes nothing');
    check($service->cleanup($all)['removed'] === 1 && array_sum(array_map(fn (string $table): int => $count($f, $table), $tables)) === 0, 'FX2: every row of a deleted file is removed');
    check($count($f, 'apc_sources') === 1 && $count($f, 'apc_import_runs') > 0, 'FX3: the library and its import history stay');
    $f->files->files = [];
    $run = $f->scan();
    check($run['assets'][0]['state'] === 'new' && $f->reserve($run)['state'] === 'missing', 'FX4: a later import treats the photo as new');

    [$f, $files, $repo, $service] = $make();
    $files->files = ['Moved/away.jpg' => 100];
    $result = $service->cleanup($all);
    check($result['found'] === 1 && $result['removed'] === 0 && $f->current()['path'] === 'Moved/away.jpg', 'FX5: a file that turned up again is relinked, not removed');

    foreach ([['trash', 'trash'], ['elsewhere', 'unreachable']] as [$place, $outcome]) {
        [$f, $files, $repo, $service] = $make();
        $files->remains = [100 => $place];
        check($service->cleanup($all)[$outcome] === 1 && $count($f, 'apc_assets') === 1, "FX6: an entry is kept while its file is: $outcome");
        $result = $service->cleanup($all, includeTrash: true);
        check($result['removed'] === ($place === 'trash' ? 1 : 0), "FX7: only the trash can be included: $outcome");
    }
    [$f, $files, $repo, $service] = $make();
    $files->failure = new StorageUnavailable('gone');
    check($service->cleanup($all)['unreachable'] === 1 && $count($f, 'apc_assets') === 1, 'FX8: an unavailable storage keeps the entry');

    [$f, $files, $repo, $service] = $make();
    $f->missing();
    $f->scan();
    check($service->cleanup($all)['busy'] === 1 && $count($f, 'apc_assets') === 1, 'FX9: an entry of a running import is kept');
    $f->pdo->exec("UPDATE apc_uploads SET created_at='2026-01-01T00:00:00Z'");
    check($service->cleanup($all)['removed'] === 1, 'FX10: an abandoned import does not block the cleanup');

    // Shared target: the entry of the other library keeps its mapping until it is cleaned up itself.
    [$f, $files, $repo, $service] = $make();
    $f->pdo->exec("INSERT INTO apc_assets (user_id,source_id,local_identifier,filename,media_type,first_seen_at,last_seen_at,current_upload_target_id,nextcloud_file_id,nextcloud_path) VALUES ('retarget','c50e8400-e29b-41d4-a716-446655440000','shared','s.jpg','image','now','now',{$f->old['id']},100,'{$f->old['path']}')");
    $shared = (int)$f->pdo->lastInsertId();
    $service->cleanup(new FileCheckFilter(assetIds: [(int)$f->old['asset_id']]));
    check($count($f, 'apc_assets') === 1 && $count($f, 'apc_upload_targets') === 1 && $count($f, 'apc_content_targets') === 1, 'FX11: a target another entry uses stays');
    $service->run($all, FileCheckService::QUICK);
    $service->cleanup(new FileCheckFilter(assetIds: [$shared]));
    check($count($f, 'apc_assets') + $count($f, 'apc_upload_targets') + $count($f, 'apc_content_identities') === 0, 'FX12: the last user of a target removes it');

    // An older copy still exists: its evidence lets the next import reuse it.
    [$f, $files, $repo, $service] = $make();
    $f->missing(); $run = $f->scan(); $new = $f->reserve($run); $f->files->files[$new['path']] = 200; $f->ack($run, $new['path']);
    $files->files = [$f->old['path'] => 300];
    $service->run($all, FileCheckService::QUICK);
    check($service->cleanup($all)['removed'] === 1 && $count($f, 'apc_upload_targets') === 1, 'FX13: the target of a file that still exists stays');
    $f->files->files = $files->files;
    usleep(1000);
    $run = $f->scan();
    check($f->reserve($run)['state'] === 'contentAlreadyPresent', 'FX14: the next import reuses that file instead of uploading a duplicate');

    // Announced, reserved, never confirmed: only abandoned after 30 days without an import.
    $f = new RetargetFixture();
    $files = new CheckFiles();
    $files->files = $f->files->files;
    $repo = new FileCheckRepository(new TestHarness\Connection($f->pdo));
    $service = new FileCheckService($repo, $f->repo, $files);
    $uploaded = (int)$f->old['asset_id'];
    $run = $f->inventory->ingest($f->user, $f->source, [['localIdentifier' => 'late', 'filename' => 'late.jpg', 'mediaType' => 'image']]);
    $path = $f->prepare->prepare($f->user, $f->source['sourceId'], $run['runId'], $run['assets'][0]['upload']['uploadId'], 4, hash('sha256', 'late'))['path'];
    check($service->countAbandoned($all) === 0 && $service->cleanupAbandoned($all)['processed'] === 0, 'FA1: a recently imported entry is not abandoned');
    $seen = fn (string $age) => $f->pdo->exec("UPDATE apc_assets SET last_seen_at='" . gmdate('Y-m-d\TH:i:s.000000\Z', strtotime($age)) . "'");
    $seen('-29 days');
    check($service->countAbandoned($all) === 0, 'FA2: 29 days are not enough');
    $seen('-31 days');
    check($service->countAbandoned($all) === 1 && $service->cleanupAbandoned($all, true)['removed'] === 1 && $count($f, 'apc_assets') === 2, 'FA3: a dry run removes nothing');
    $files->files[$path] = 400;
    check($service->cleanupAbandoned($all)['found'] === 1 && $count($f, 'apc_assets') === 2, 'FA4: an unconfirmed but existing upload keeps its entry');
    unset($files->files[$path]);
    check($service->cleanup($all)['processed'] === 0 && $service->cleanupAbandoned($all)['removed'] === 1, 'FA5: only the cleanup of abandoned uploads removes the entry');
    check($repo->summary($all)['not_uploaded'] === 0 && $f->repo->asset($f->user, $f->source['sourceId'], $uploaded) !== null
        && $count($f, 'apc_upload_targets') === 1 && $count($f, 'apc_content_identities') === 1, 'FA6: its reservation is gone, uploaded photos stay however old they are');
}

function fileExclusionScenarios(): void {
    $make = function (?string $cloud = null): array {
        $f = new RetargetFixture();
        $f->pdo->exec('UPDATE apc_assets SET cloud_identifier=' . ($cloud === null ? 'NULL' : "'$cloud'"));
        if ($cloud !== null) { $f->input[0]['cloudIdentifier'] = $cloud; }
        $f->files->files = [];
        $files = new CheckFiles();
        $repo = new FileCheckRepository(new TestHarness\Connection($f->pdo));
        $service = new FileCheckService($repo, $f->repo, $files);
        $service->run(new FileCheckFilter(), FileCheckService::QUICK);
        return [$f, $files, $repo, $service];
    };
    $all = new FileCheckFilter();
    $uploads = fn (RetargetFixture $f): int => (int)$f->pdo->query('SELECT COUNT(*) FROM apc_uploads')->fetchColumn();

    [$f, $files, $repo, $service] = $make();
    check($service->exclude($all, true)['excluded'] === 1 && $repo->summary($all)['excluded'] === 0, 'FE1: a dry run marks nothing');
    check($service->exclude($all)['excluded'] === 1 && $repo->summary($all) === array_merge(array_fill_keys(FileCheckFilter::STATUSES, 0), ['excluded' => 1]), 'FE2: a marked entry is counted only as excluded');
    $before = $uploads($f);
    $run = $f->scan();
    check($run['assets'][0]['state'] === 'known' && $run['assets'][0]['upload'] === null
        && $run['summary'] === ['seen' => 1, 'new' => 0, 'known' => 1] && $uploads($f) === $before, 'FE3: the next import skips the photo without a ticket');
    check($service->cleanup($all)['processed'] === 0 && $repo->count($all) === 1, 'FE4: the cleanup keeps the mark');
    $result = $service->run($all, FileCheckService::QUICK);
    check($result['counts']['excluded'] === 1 && $result['counts']['missing'] === 0 && $repo->summary($all)['excluded'] === 1
        && $repo->count(new FileCheckFilter(status: 'problems')) === 0, 'FE5: a check does not report it as a problem');
    check($service->readmit($all)['readmitted'] === 1 && $repo->summary($all)['missing'] === 1 && $f->scan()['assets'][0]['state'] === 'new', 'FE6: the mark can be lifted');
    check($service->exclude($all)['busy'] === 1, 'FE7: an entry of a running import is not marked');
    $f->pdo->exec("UPDATE apc_uploads SET created_at='2026-01-01T00:00:00Z'");
    check($service->exclude($all)['excluded'] === 1 && (int)$f->pdo->query("SELECT COUNT(*) FROM apc_uploads WHERE status='pending'")->fetchColumn() === 0, 'FE8: older announced uploads are no longer accepted');

    // The file came back: by a check, or noticed by the import itself.
    foreach (['check', 'import'] as $way) {
        [$f, $files, $repo, $service] = $make();
        $files->remains = [100 => 'trash'];
        check($service->exclude($all)['excluded'] === 1, "FE9: a file in the trash can be marked: $way");
        $files->files = $f->files->files = [$f->old['path'] => 100];
        $way === 'check' ? $service->run($all, FileCheckService::QUICK) : $f->scan();
        check($repo->summary($all)['excluded'] === 0, "FE10: a restored file lifts the mark: $way");
    }
    [$f, $files, $repo, $service] = $make();
    $files->failure = new StorageUnavailable('gone');
    check($service->exclude($all)['unreachable'] === 1 && $repo->summary($all)['excluded'] === 0, 'FE11: an unreachable file is not marked');

    // The same iCloud photo from the user's other device, and from another account.
    [$f, $files, $repo, $service] = $make('cloud-1');
    $service->exclude($all);
    $phone = ['sourceId' => 'c50e8400-e29b-41d4-a716-446655440000', 'name' => 'iPhone'];
    $photos = [['localIdentifier' => 'p1', 'cloudIdentifier' => 'cloud-1', 'filename' => 'test.jpg', 'mediaType' => 'image'],
        ['localIdentifier' => 'p2', 'cloudIdentifier' => 'cloud-2', 'filename' => 'other.jpg', 'mediaType' => 'image']];
    check(array_column($f->inventory->ingest($f->user, $phone, $photos)['assets'], 'state') === ['known', 'new'], 'FE12: another device skips the same iCloud photo only');
    check(array_column($f->inventory->ingest('someone', $phone, $photos)['assets'], 'state') === ['new', 'new'], 'FE13: other accounts are not affected');
    check($repo->summary($all)['excluded'] === 2, 'FE14: the skipped photo is listed for the other device too');
    $service->readmit(new FileCheckFilter(source: $phone['sourceId']));
    check($repo->summary($all)['excluded'] === 0 && $f->inventory->ingest($f->user, $phone, $photos)['assets'][0]['state'] === 'new', 'FE15: lifting the mark applies to every device');
}
