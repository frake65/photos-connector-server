<?php
declare(strict_types=1);

use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use OCA\ApplePhotosConnector\Service\{FileCheckFilter,FileCheckService,StorageUnavailable,UploadedFileLocator};

/** TestFiles with lookup by file ID, and an index that can lag behind the storage. */
final class CheckFiles extends TestFiles {
    public array $refreshed = [];
    public ?Throwable $failure = null;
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
