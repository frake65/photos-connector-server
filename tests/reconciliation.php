<?php
declare(strict_types=1);

final class ReconciliationMemoryConfig implements OCP\IConfig {
    private array $values = [];
    public function getUserValue(string $user, string $app, string $key, string $default = ''): string { return $this->values[$user][$key] ?? $default; }
    public function setUserValue(string $user, string $app, string $key, string $value): void { $this->values[$user][$key] = $value; }
}

final class ReconciliationFile implements OCP\Files\File {
    public int $reads = 0;
    public bool $failRead = false;
    public int $locks = 0;
    public ?Closure $onExclusiveLock = null;
    private array $lockHandles = [];
    public function __construct(public int $id, public string $path, public string $data, public int $mtime = 100,
        public array $metadata = [], public bool $readable = true, public ?int $reportedSize = null, public ?string $lockFile = null) {}
    public function getId(): int { return $this->id; }
    public function getPath(): string { return $this->path; }
    public function getName(): string { return basename($this->path); }
    public function isReadable(): bool { return $this->readable; }
    public function getSize(): int { return $this->reportedSize ?? strlen($this->data); }
    public function getMTime(): int { return $this->mtime; }
    public function getEtag(): string { return hash('sha256', $this->data . ':' . $this->mtime); }
    public function lock(int $mode): void {
        if ($mode === OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE && $this->onExclusiveLock !== null) { ($this->onExclusiveLock)(); }
        if ($this->lockFile !== null) {
            $handle = fopen($this->lockFile, 'c');
            if ($handle === false || !flock($handle, $mode === OCP\Lock\ILockingProvider::LOCK_EXCLUSIVE ? LOCK_EX : LOCK_SH)) {
                throw new RuntimeException('synthetic file lock failed');
            }
            $this->lockHandles[] = $handle;
        }
        $this->locks++;
    }
    public function unlock(int $mode): void {
        $this->locks--;
        if ($this->lockFile !== null) { $handle = array_pop($this->lockHandles); if (is_resource($handle)) { flock($handle, LOCK_UN); fclose($handle); } }
    }
    public function getMimeType(): string { return 'image/jpeg'; }
    public function getMetadata(): array { return $this->metadata; }
    public function fopen(string $mode): mixed {
        $this->reads++;
        if ($this->failRead) { throw new RuntimeException('synthetic interrupted read'); }
        return fopen('data://text/plain,' . rawurlencode($this->data), 'rb');
    }
}

final class ReconciliationFolder implements OCP\Files\Folder {
    /** @param list<object> $children */
    public function __construct(public string $path, public array $children = [], public int $id = 0) {}
    public function getPath(): string { return $this->path; }
    public function getName(): string { return basename($this->path); }
    public function getId(): int { return $this->id; }
    public function getDirectoryListing(): array { return $this->children; }
    public function add(object $node): void { $this->children[] = $node; }
    public function remove(object $node): void { $this->children = array_values(array_filter($this->children, static fn(object $child): bool => $child !== $node)); }
    public function get(string $path): object {
        $wanted = rtrim($this->path, '/') . '/' . ltrim($path, '/');
        $found = $this->findPath($wanted);
        if ($found === null) { throw new OCP\Files\NotFoundException('synthetic not found'); }
        return $found;
    }
    public function getById(int $id): array {
        return $this->findAllIds($id);
    }
    private function findPath(string $path): ?object {
        foreach ($this->children as $node) {
            if ($node->getPath() === $path) { return $node; }
            if ($node instanceof self && ($found = $node->findPath($path)) !== null) { return $found; }
        }
        return null;
    }
    private function findAllIds(int $id): array {
        $found = [];
        foreach ($this->children as $node) {
            if ($node->getId() === $id) { $found[] = $node; }
            if ($node instanceof self) { array_push($found, ...$node->findAllIds($id)); }
        }
        return $found;
    }
}
final class ReconciliationRoot implements OCP\Files\IRootFolder {
    public function __construct(public ReconciliationFolder $folder) {}
    public function getUserFolder(string $user): ReconciliationFolder { if ($user !== 'alice') { throw new RuntimeException('unavailable'); } return $this->folder; }
}

function reconciliationScenarios(TestHarness\Connection $db, PDO $pdo): void {
    $exif = new OCA\ApplePhotosConnector\Service\ExifCandidateMetadata();
    $candidate = $exif->normalize(['photos-exif'=>[
        'DateTimeOriginal'=>['value'=>'2026:09:01 12:00:00'], 'SubSecTimeOriginal'=>'12',
        'OffsetTimeOriginal'=>'+02:00', 'Make'=>'Synthetic', 'Model'=>'Camera', 'ExifImageWidth'=>1200,
        'ExifImageHeight'=>800, 'GPSLatitude'=>[1, 2, 3], 'GPSLongitude'=>['value'=>[4, 5, 6]],
        'ImageUniqueID'=>'x-1', 'Ignored'=>str_repeat('x', 300),
    ]]);
    check($candidate['capture_time']==='2026:09:01 12:00:00' && $candidate['subsecond']==='12'
        && $candidate['timezone']==='+02:00' && $candidate['camera_make']==='Synthetic'
        && $candidate['width']===1200 && $candidate['height']===800 && $candidate['gps_latitude']==='1,2,3'
        && $candidate['gps_longitude']==='4,5,6' && !isset($candidate['Ignored']),
        'RC1: Photos EXIF fields normalize to bounded candidate metadata');
    check($exif->normalize([]) === null && $exif->normalize(['photos-gps'=>['GPSLatitude'=>new stdClass()]]) === null,
        'RC2: missing and incomplete EXIF metadata remains unknown');

    $settings = new OCA\ApplePhotosConnector\Service\AssetReconciliationSettings(new ReconciliationMemoryConfig());
    foreach ([OCA\ApplePhotosConnector\Service\AssetReconciliationSettings::EXTERNAL_INVENTORY,
        OCA\ApplePhotosConnector\Service\AssetReconciliationSettings::SHA256_REUSE,
        OCA\ApplePhotosConnector\Service\AssetReconciliationSettings::EXIF_CANDIDATES] as $flag) {
        check(!$settings->enabled('alice', $flag), 'RC3: reconciliation setting defaults off: ' . $flag);
        $settings->setEnabled('alice', $flag, true);
        check($settings->enabled('alice', $flag), 'RC4: user can opt in to prepared feature: ' . $flag);
    }
    check(!$settings->automaticNonIdenticalMappingEnabled('alice'), 'RC5: non-identical automatic mapping remains unavailable');
    try { $settings->setEnabled('alice', OCA\ApplePhotosConnector\Service\AssetReconciliationSettings::AUTO_MAP_NON_IDENTICAL, true); throw new LogicException('reserved setting accepted'); }
    catch (InvalidArgumentException) { check(true, 'RC6: reserved option has no user-facing setter'); }

    $exifA = ['DateTimeOriginal'=>'2026:09:01 12:00:00', 'Make'=>'Synthetic', 'Model'=>'Camera'];
    $a = new ReconciliationFile(201, '/home/alice/files/Selected/a.jpg', 'identical bytes', 100, $exifA);
    $b = new ReconciliationFile(202, '/home/alice/files/Selected/b.jpg', 'identical bytes', 100, $exifA);
    $c = new ReconciliationFile(203, '/home/alice/files/Selected/nested/c.jpg', 'different bytes one', 100, $exifA);
    $d = new ReconciliationFile(204, '/home/alice/files/Selected/d.jpg', 'different bytes two', 100, $exifA);
    $tooLarge = new ReconciliationFile(205, '/home/alice/files/Selected/large.mov', '', 100, [], true,
        OCA\ApplePhotosConnector\Service\ExternalFileInventoryService::MAX_FILE_BYTES + 1);
    $inaccessible = new ReconciliationFile(206, '/home/alice/files/Selected/no-access.jpg', 'private', 100, [], false);
    $nested = new ReconciliationFolder('/home/alice/files/Selected/nested', [$c]);
    $shareAlias = new ReconciliationFile(201, '/home/alice/files/Selected/shared-link/a.jpg', 'identical bytes', 100, $exifA);
    $sharedLinkFolder = new ReconciliationFolder('/home/alice/files/Selected/shared-link', [$shareAlias]);
    $selected = new ReconciliationFolder('/home/alice/files/Selected', [$a,$b,$d,$inaccessible,$tooLarge,$nested,$sharedLinkFolder]);
    $userRoot = new ReconciliationFolder('/home/alice/files', [$selected]);
    $root = new ReconciliationRoot($userRoot);
    $index = new OCA\ApplePhotosConnector\Db\ExternalFileIndexRepository($db);
    $scanSettings = new OCA\ApplePhotosConnector\Service\AssetReconciliationSettings(new ReconciliationMemoryConfig());
    $scanSettings->setEnabled('alice', OCA\ApplePhotosConnector\Service\AssetReconciliationSettings::EXTERNAL_INVENTORY, true);
    $scanSettings->setEnabled('alice', OCA\ApplePhotosConnector\Service\AssetReconciliationSettings::EXIF_CANDIDATES, true);
    $scanner = new OCA\ApplePhotosConnector\Service\ExternalFileInventoryService($root, $index, $exif, $scanSettings);
    try { $scanner->scanBatch('bob', 'Selected'); throw new LogicException('disabled inventory ran'); }
    catch (DomainException) { check(true, 'RC6a: external inventory is inaccessible while its user setting is off'); }

    $first = $scanner->scanBatch('alice', 'Selected', null, 1);
    check($first['processed'] === 1 && !$first['complete'] && is_string($first['cursor']), 'RC7: inventory emits a resumable bounded batch');
    $b->failRead = true;
    $failedBatch = $scanner->scanBatch('alice', 'Selected', $first['cursor'], 1);
    check($failedBatch['files'][0]['status'] === 'failed' && $failedBatch['files'][0]['error'] === 'file_index_failed'
        && $failedBatch['cursor'] !== null && $index->cached('alice', 202) === null,
        'RC8: a failed file is isolated, has no cache hash, and the batch can resume');
    $b->failRead = false;
    $cursor = $first['cursor']; $rounds = 0; $seen = [];
    foreach ($first['files'] as $file) { $seen[$file['fileId']] = $file; }
    while ($cursor !== null && $rounds++ < 20) {
        $batch = $scanner->scanBatch('alice', 'Selected', $cursor, 2);
        foreach ($batch['files'] as $file) { $seen[$file['fileId']] = $file; }
        $cursor = $batch['cursor'];
    }
    check($cursor === null && isset($seen[201],$seen[202],$seen[203],$seen[204],$seen[205])
        && ($seen[206]['status'] ?? null) === 'inaccessible' && $inaccessible->reads === 0, 'RC9: recursive inventory completes in small batches and reports inaccessible entries without reading content');
    check($seen[201]['sha256'] === $seen[202]['sha256'] && $seen[201]['path'] !== $seen[202]['path'],
        'RC10: identical bytes under different filenames share SHA-256 evidence');
    check($seen[203]['sha256'] !== $seen[204]['sha256'] && $seen[203]['exif'] === $seen[204]['exif'],
        'RC11: identical EXIF on different bytes remains candidate evidence only');
    try { $scanner->findSha256Candidates('alice', strlen('identical bytes'), hash('sha256', 'identical bytes')); throw new LogicException('disabled SHA reuse returned candidates'); }
    catch (DomainException) { check(true, 'RC11a: SHA-256 matching is disabled by default'); }
    $scanSettings->setEnabled('alice', OCA\ApplePhotosConnector\Service\AssetReconciliationSettings::SHA256_REUSE, true);
    $shaMatches = $scanner->findSha256Candidates('alice', strlen('identical bytes'), hash('sha256', 'identical bytes'));
    check(array_map('intval', array_column($shaMatches, 'file_id')) === [201,201,202], 'RC11b: exact SHA-256 matches are discoverable within the user’s index');
    $index->save('bob', ['file_id'=>201, 'path_key'=>hash('sha256','Bob/photo.jpg'), 'path'=>'Bob/photo.jpg',
        'bytes'=>strlen('identical bytes'), 'media_type'=>'image/jpeg', 'mtime'=>100, 'etag'=>$a->getEtag(),
        'sha256'=>hash('sha256','identical bytes'), 'metadata_json'=>null, 'indexed_at'=>'now']);
    check(count($index->sha256Candidates('bob', strlen('identical bytes'), hash('sha256','identical bytes'))) === 1
        && count($index->sha256Candidates('alice', strlen('identical bytes'), hash('sha256','identical bytes'))) === 3,
        'RC11e: identical file IDs and hashes remain isolated by Nextcloud user');
    check(count($scanner->findSha256Candidates('alice', OCA\ApplePhotosConnector\Service\ExternalFileInventoryService::MAX_FILE_BYTES + 1, hash('sha256', ''))) === 0, 'RC11d: hashDeferred rows cannot produce identity candidates');
    $exifMatches = $exif->sharedCandidateFeatures($seen[203]['exif'], $seen[204]['exif']);
    check(count($exifMatches) >= 2 && $seen[203]['sha256'] !== $seen[204]['sha256'],
        'RC11c: equal EXIF creates candidate evidence even when content hashes differ');
    check($seen[205]['sha256'] === null && $seen[205]['status'] === 'hashDeferred' && $tooLarge->reads === 0,
        'RC12: oversized files are recorded without an unbounded content read');
    $a->path = '/home/alice/files/Selected/renamed-a.jpg';
    $oldShaCandidates = $scanner->findSha256Candidates('alice', strlen('identical bytes'), hash('sha256', 'identical bytes'));
    check(array_map('intval', array_column($oldShaCandidates, 'file_id')) === [201,202]
        && !in_array('Selected/a.jpg', array_column($oldShaCandidates, 'path'), true),
        'RC12a: a moved file is excluded while its cached path is stale');
    $scanAfterMove = $scanner->scanBatch('alice', 'Selected', null, 100);
    $refreshedCandidates = $scanner->findSha256Candidates('alice', strlen('identical bytes'), hash('sha256', 'identical bytes'));
    check(array_map('intval', array_column($refreshedCandidates, 'file_id')) === [201,201,202]
        && in_array('Selected/renamed-a.jpg', array_column($refreshedCandidates, 'path'), true)
        && in_array('Selected/shared-link/a.jpg', array_column($refreshedCandidates, 'path'), true),
        'RC12b: a rescan records the moved file path without collapsing shared file-ID paths');
    $selected->remove($b);
    check(array_map('intval', array_column($scanner->findSha256Candidates('alice', strlen('identical bytes'), hash('sha256', 'identical bytes')), 'file_id')) === [201,201],
        'RC12c: a deleted file ID is excluded from exact-content candidates');
    $selected->add($b);
    check($a->locks === 0 && $b->locks === 0 && $c->locks === 0 && $d->locks === 0,
        'RC12d: shared read locks are always released');
    $readsBefore = $a->reads + $b->reads + $c->reads + $d->reads;
    $cursor = null; $rounds = 0;
    do { $batch = $scanner->scanBatch('alice', 'Selected', $cursor, 100); $cursor = $batch['cursor']; } while ($cursor !== null && $rounds++ < 10);
    check(($a->reads + $b->reads + $c->reads + $d->reads) === $readsBefore,
        'RC13: unchanged file size and mtime reuse the cached SHA-256');
    $a->data = 'changed content'; $shareAlias->data = 'changed content';
    $changed = $scanner->scanBatch('alice', 'Selected', null, 100);
    $changedA = array_values(array_filter($changed['files'], static fn(array $f): bool => $f['fileId'] === 201))[0] ?? null;
    check($changedA !== null && $changedA['sha256'] === hash('sha256', 'changed content') && $a->reads === 2 && $shareAlias->reads === 1,
        'RC13a: Nextcloud ETag invalidates changed content and reuses it across aliases of the same file ID');
    $oldContentCandidates = $scanner->findSha256Candidates('alice', strlen('identical bytes'), hash('sha256', 'identical bytes'));
    $newContentCandidates = $scanner->findSha256Candidates('alice', strlen('changed content'), hash('sha256', 'changed content'));
    check(array_map('intval', array_column($oldContentCandidates, 'file_id')) === [202]
        && array_map('intval', array_column($newContentCandidates, 'file_id')) === [201,201],
        'RC13d: changed content loses its old hash identity and gains the new hash for both visible paths');
    $bulkFiles = [];
    for ($i = 0; $i < 225; $i++) { $bulkFiles[] = new ReconciliationFile(1000 + $i, '/home/alice/files/Bulk/file-' . $i . '.jpg', 'x'); }
    $userRoot->add(new ReconciliationFolder('/home/alice/files/Bulk', $bulkFiles));
    $bulkBatch = $scanner->scanBatch('alice', 'Bulk', null, 500);
    check($bulkBatch['processed'] === OCA\ApplePhotosConnector\Service\ExternalFileInventoryService::MAX_BATCH_SIZE
        && $bulkBatch['visited'] <= 4 * OCA\ApplePhotosConnector\Service\ExternalFileInventoryService::MAX_BATCH_SIZE
        && !$bulkBatch['complete'], 'RC13b: large inventories enforce file and node work limits per batch');
    $batchRootFiles = [
        new ReconciliationFile(6100, '/home/alice/files/BatchRoot/one.jpg', 'one'),
        new ReconciliationFile(6101, '/home/alice/files/BatchRoot/two.jpg', 'two'),
    ];
    $batchRoot = new ReconciliationFolder('/home/alice/files/BatchRoot', $batchRootFiles, 6000);
    $userRoot->add($batchRoot);
    $rootSeen = [];
    $isRootSeen = static function (int $id) use (&$rootSeen): bool { return in_array($id, $rootSeen, true); };
    $markRootSeen = static function (int $id) use (&$rootSeen): void { $rootSeen[] = $id; };
    $rootPage1 = $scanner->scanBatch('alice', 'BatchRoot', null, 1, true, $isRootSeen, $markRootSeen);
    $rootPage2 = $scanner->scanBatch('alice', 'BatchRoot', $rootPage1['cursor'], 1, true, $isRootSeen, $markRootSeen);
    check($rootPage1['files'][0]['fileId'] === 6100 && $rootPage2['files'][0]['fileId'] === 6101
        && $rootPage2['complete'] && !in_array(6000, $rootSeen, true),
        'RC13f: resuming a root directory does not persist the root ID as an already-seen child');
    $nestedFiles = [
        new ReconciliationFile(6200, '/home/alice/files/ChildBatchRoot/nested/one.jpg', 'one'),
        new ReconciliationFile(6201, '/home/alice/files/ChildBatchRoot/nested/two.jpg', 'two'),
    ];
    $nestedFolder = new ReconciliationFolder('/home/alice/files/ChildBatchRoot/nested', $nestedFiles, 620);
    $childRoot = new ReconciliationFolder('/home/alice/files/ChildBatchRoot', [$nestedFolder], 621);
    $userRoot->add($childRoot);
    $childSeen = [];
    $isChildSeen = static function (int $id) use (&$childSeen): bool { return in_array($id, $childSeen, true); };
    $markChildSeen = static function (int $id) use (&$childSeen): void { $childSeen[] = $id; };
    $childPage1 = $scanner->scanBatch('alice', 'ChildBatchRoot', null, 1, true, $isChildSeen, $markChildSeen);
    $childPage2 = $scanner->scanBatch('alice', 'ChildBatchRoot', $childPage1['cursor'], 1, true, $isChildSeen, $markChildSeen);
    check(($childPage1['files'][0]['fileId'] ?? null) === 6200
        && ($childPage2['files'][0]['fileId'] ?? null) === 6201 && $childPage2['complete']
        && count(array_filter($childSeen, static fn(int $id): bool => $id === 620)) === 1,
        'RC13g: a nested directory is marked seen only after all of its batches are read');
    $hugeChildren = [];
    for ($i = 0; $i <= OCA\ApplePhotosConnector\Service\ExternalFileInventoryService::MAX_DIRECTORY_CHILDREN; $i++) {
        $hugeChildren[] = new ReconciliationFile(5000 + $i, '/home/alice/files/Huge/file-' . $i, 'x');
    }
    $userRoot->add(new ReconciliationFolder('/home/alice/files/Huge', $hugeChildren));
    $hugeBatch=$scanner->scanBatch('alice', 'Huge', null, 1);
    check($hugeBatch['files'][0]['status']==='directoryTooLarge'&&$hugeBatch['complete']&&$index->cached('alice',5000)===null,
        'RC13e: oversized direct listing is reported as skipped before file processing');

    $staleFile = new ReconciliationFile(1600, '/home/alice/files/Stale/photo.jpg', 'before');
    $userRoot->add(new ReconciliationFolder('/home/alice/files/Stale', [$staleFile]));
    $staleFile->onExclusiveLock = static function () use ($staleFile): void { $staleFile->data = 'after'; };
    $staleBatch = $scanner->scanBatch('alice', 'Stale', null, 1);
    check($staleBatch['files'][0]['status'] === 'changedDuringScan' && $index->cached('alice', 1600) === null,
        'RC13f: stale file observations are discarded after the exclusive-lock fingerprint recheck');
    $staleFile->onExclusiveLock = null;
    $freshBatch = $scanner->scanBatch('alice', 'Stale', null, 1);
    check($freshBatch['files'][0]['status'] === 'indexed'
        && $freshBatch['files'][0]['sha256'] === hash('sha256', 'after'),
        'RC13g: retry indexes the current content after a stale observation');
    $pdo->exec("CREATE TRIGGER synthetic_index_failure BEFORE INSERT ON apc_external_files WHEN NEW.file_id = 1601 BEGIN SELECT RAISE(ABORT, 'synthetic index failure'); END");
    $failedWrite = new ReconciliationFile(1601, '/home/alice/files/WriteErrors/failed.jpg', 'must not match');
    $successfulWrite = new ReconciliationFile(1602, '/home/alice/files/WriteErrors/success.jpg', 'subsequent file');
    $userRoot->add(new ReconciliationFolder('/home/alice/files/WriteErrors', [$failedWrite, $successfulWrite]));
    $writeBatch = $scanner->scanBatch('alice', 'WriteErrors', null, 2);
    $pdo->exec('DROP TRIGGER synthetic_index_failure');
    check($writeBatch['files'][0]['status'] === 'failed' && $writeBatch['files'][1]['status'] === 'indexed'
        && $index->cached('alice', 1601) === null
        && count($scanner->findSha256Candidates('alice', strlen('must not match'), hash('sha256', 'must not match'))) === 0,
        'RC13h: a database write failure is isolated and cannot expose its unpersisted hash');
    $budgetFiles = [
        new ReconciliationFile(1500, '/home/alice/files/Budget/a.bin', 'a', 100, [], true, OCA\ApplePhotosConnector\Service\ExternalFileInventoryService::MAX_HASH_BYTES_PER_BATCH + 1),
        new ReconciliationFile(1501, '/home/alice/files/Budget/b.bin', 'b', 100, [], true, OCA\ApplePhotosConnector\Service\ExternalFileInventoryService::MAX_HASH_BYTES_PER_BATCH + 1),
        new ReconciliationFile(1502, '/home/alice/files/Budget/c.bin', 'c'),
    ];
    $userRoot->add(new ReconciliationFolder('/home/alice/files/Budget', $budgetFiles));
    $budgetBatch = $scanner->scanBatch('alice', 'Budget', null, 10);
    check($budgetBatch['files'][0]['status'] === 'indexed' && $budgetBatch['files'][1]['status'] === 'hashDeferred'
        && $budgetBatch['files'][1]['sha256'] === null && $budgetBatch['files'][1]['fileId'] === 1501
        && $budgetBatch['files'][2]['status'] === 'indexed',
        'RC13c: batch hash budget defers excess work but continues with small files');
    try { $scanner->scanBatch('alice', '../elsewhere'); throw new LogicException('path traversal accepted'); }
    catch (InvalidArgumentException) { check(true, 'RC14: inventory roots cannot escape the authenticated user folder'); }
    try { $scanner->scanBatch('alice', 'Selected', base64_encode('{"root":"Other","folder":"Other","offset":0,"queue":[]}')); throw new LogicException('foreign cursor accepted'); }
    catch (InvalidArgumentException) { check(true, 'RC15: cursor cannot change the approved folder'); }

    $source = '11111111-1111-4111-8111-111111111111';
    $pdo->prepare('INSERT INTO apc_sources (user_id,source_id,name,created_at,last_seen_at) VALUES (?,?,?,?,?)')
        ->execute(['alice',$source,'fixture','now','now']);
    $insert = $pdo->prepare('INSERT INTO apc_assets (user_id,source_id,local_identifier,cloud_identifier,filename,media_type,creation_date,first_seen_at,last_seen_at,nextcloud_file_id,nextcloud_path,uploaded_at,current_upload_target_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $mappings = [
        ['asset-a',201,'Selected/renamed-a.jpg'], ['asset-b',201,'Selected/old-name.jpg'],
        ['asset-shared-alias',201,'Selected/shared-link/a.jpg'],
        ['asset-missing',999,'Selected/gone.jpg'], ['orphan-207162',207162,'Photos/orphan-207162.jpg'],
        ['orphan-207163',207163,'Photos/orphan-207163.jpg'], ['asset-denied',206,'Selected/no-access.jpg'], ['asset-unreachable',998,'Selected/no-access.jpg'],
    ];
    foreach ($mappings as $i => [$local,$fileId,$path]) { $insert->execute(['alice',$source,$local,null,$local,'image','now','now','now',$fileId,$path,'now',null]); }
    $consistency = new OCA\ApplePhotosConnector\Service\AssetConsistencyService(new OCA\ApplePhotosConnector\Db\AssetMappingRepository($db), $root);
    $report = $consistency->check('alice', 3);
    check($report['checked']===3 && $report['counts']['present']===2 && $report['counts']['moved']===1
        && $report['results'][0]['multipleAssetIdentities'] && $report['results'][1]['multipleAssetIdentities']
        && $report['results'][2]['status'] === 'present',
        'RC16: consistency prefers the stored readable path among shared aliases and flags multiple identities');
    $report2 = $consistency->check('alice', 10, 3);
    check($report2['counts']['missing']===3 && $report2['counts']['unknown']===2,
        'RC17: missing file IDs and inaccessible files are distinguished');
    $orphanResults = array_values(array_filter($report2['results'], static fn(array $row): bool => in_array($row['fileId'], [207162,207163], true)));
    check(count($orphanResults) === 2 && array_reduce($orphanResults, static fn(bool $ok, array $row): bool => $ok && $row['status'] === 'missing', true),
        'RC17a: known orphan IDs 207162 and 207163 are classified missing in synthetic fixtures');
    check($consistency->check('alice', 0)['checked']===1, 'RC18: consistency work is limited to bounded asset batches');
}

function externalFileIndexConcurrencyScenario(): void {
    if (!function_exists('pcntl_fork')) { check(true, 'RC19: concurrent index test skipped (pcntl unavailable)'); return; }
    $directory = sys_get_temp_dir() . '/apc-reconcile-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $databasePath = $directory . '/index.sqlite';
    $pdo = new PDO('sqlite:' . $databasePath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('CREATE TABLE apc_external_files (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT NOT NULL, file_id INTEGER NOT NULL, path_key TEXT NOT NULL, path TEXT NOT NULL, bytes INTEGER NOT NULL, media_type TEXT NOT NULL, mtime INTEGER NOT NULL, etag TEXT NULL, sha256 TEXT NULL, metadata_json TEXT NULL, indexed_at TEXT NOT NULL, UNIQUE(user_id,file_id,path_key))');
    $pdo = null;
    $barrier = $directory . '/start';
    $children = [];
    for ($worker = 0; $worker < 2; $worker++) {
        $pid = pcntl_fork();
        if ($pid === -1) { throw new RuntimeException('Unable to fork reconciliation worker'); }
        if ($pid === 0) {
            while (!file_exists($barrier)) { usleep(1000); }
            try {
                $childPdo = new PDO('sqlite:' . $databasePath);
                $childPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $childPdo->exec('PRAGMA busy_timeout=5000');
                $file = new ReconciliationFile(1700, '/home/alice/files/Concurrent/photo.jpg', 'same bytes', 100,
                    [], true, null, $directory . '/shared-file.lock');
                $folder = new ReconciliationFolder('/home/alice/files', [new ReconciliationFolder('/home/alice/files/Concurrent', [$file])]);
                $root = new ReconciliationRoot($folder);
                $settings = new OCA\ApplePhotosConnector\Service\AssetReconciliationSettings(new ReconciliationMemoryConfig());
                $settings->setEnabled('alice', OCA\ApplePhotosConnector\Service\AssetReconciliationSettings::EXTERNAL_INVENTORY, true);
                $scanner = new OCA\ApplePhotosConnector\Service\ExternalFileInventoryService($root,
                    new OCA\ApplePhotosConnector\Db\ExternalFileIndexRepository(new TestHarness\Connection($childPdo)),
                    new OCA\ApplePhotosConnector\Service\ExifCandidateMetadata(), $settings);
                $result = $scanner->scanBatch('alice', 'Concurrent', null, 1);
                file_put_contents($directory . '/result-' . $worker, json_encode($result['files'][0], JSON_THROW_ON_ERROR));
                exit(0);
            } catch (Throwable $error) {
                file_put_contents($directory . '/result-' . $worker, 'ERROR:' . get_class($error));
                exit(1);
            }
        }
        $children[] = $pid;
    }
    touch($barrier);
    $statuses = [];
    foreach ($children as $pid) { pcntl_waitpid($pid, $status); $statuses[] = pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0; }
    $results = [json_decode((string)file_get_contents($directory . '/result-0'), true),
        json_decode((string)file_get_contents($directory . '/result-1'), true)];
    $check = new PDO('sqlite:' . $databasePath);
    $count = $check->prepare('SELECT COUNT(*) FROM apc_external_files WHERE user_id = ? AND file_id = ? AND path_key = ?');
    $count->execute(['alice', 1700, hash('sha256', 'Concurrent/photo.jpg')]);
    check($statuses === [true, true] && array_reduce($results, static fn(bool $ok, mixed $row): bool => $ok
        && is_array($row) && $row['status'] === 'indexed' && $row['sha256'] === hash('sha256', 'same bytes'), true)
        && (int)$count->fetchColumn() === 1,
        'RC19: concurrent scans upsert one user/file/path row without duplicate or persistent conflict');
    foreach (glob($directory . '/*') ?: [] as $path) { unlink($path); }
    rmdir($directory);
}
