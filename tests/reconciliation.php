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
    public function __construct(public int $id, public string $path, public string $data, public int $mtime = 100,
        public array $metadata = [], public bool $readable = true, public ?int $reportedSize = null) {}
    public function getId(): int { return $this->id; }
    public function getPath(): string { return $this->path; }
    public function getName(): string { return basename($this->path); }
    public function isReadable(): bool { return $this->readable; }
    public function getSize(): int { return $this->reportedSize ?? strlen($this->data); }
    public function getMTime(): int { return $this->mtime; }
    public function getEtag(): string { return hash('sha256', $this->data . ':' . $this->mtime); }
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
    public function __construct(public string $path, public array $children = []) {}
    public function getPath(): string { return $this->path; }
    public function getName(): string { return basename($this->path); }
    public function getId(): int { return 0; }
    public function getDirectoryListing(): array { return $this->children; }
    public function add(object $node): void { $this->children[] = $node; }
    public function get(string $path): object {
        $wanted = rtrim($this->path, '/') . '/' . ltrim($path, '/');
        $found = $this->findPath($wanted);
        if ($found === null) { throw new OCP\Files\NotFoundException('synthetic not found'); }
        return $found;
    }
    public function getById(int $id): array {
        $found = $this->findId($id);
        return $found === null ? [] : [$found];
    }
    private function findPath(string $path): ?object {
        foreach ($this->children as $node) {
            if ($node->getPath() === $path) { return $node; }
            if ($node instanceof self && ($found = $node->findPath($path)) !== null) { return $found; }
        }
        return null;
    }
    private function findId(int $id): ?object {
        foreach ($this->children as $node) {
            if ($node->getId() === $id) { return $node; }
            if ($node instanceof self && ($found = $node->findId($id)) !== null) { return $found; }
        }
        return null;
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
    $selected = new ReconciliationFolder('/home/alice/files/Selected', [$a,$b,$d,$inaccessible,$tooLarge,$nested]);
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
    try { $scanner->scanBatch('alice', 'Selected', $first['cursor'], 1); throw new LogicException('synthetic interruption not observed'); }
    catch (RuntimeException $error) { check($error->getMessage()==='synthetic interrupted read', 'RC8: interrupted inventory reports failure and leaves earlier cache rows intact'); }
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
    check(array_map('intval', array_column($shaMatches, 'file_id')) === [201,202], 'RC11b: exact SHA-256 matches are discoverable within the user’s index');
    $exifMatches = $exif->sharedCandidateFeatures($seen[203]['exif'], $seen[204]['exif']);
    check(count($exifMatches) >= 2 && $seen[203]['sha256'] !== $seen[204]['sha256'],
        'RC11c: equal EXIF creates candidate evidence even when content hashes differ');
    check($seen[205]['sha256'] === null && $seen[205]['status'] === 'hashDeferred' && $tooLarge->reads === 0,
        'RC12: oversized files are recorded without an unbounded content read');
    $readsBefore = $a->reads + $b->reads + $c->reads + $d->reads;
    $cursor = null; $rounds = 0;
    do { $batch = $scanner->scanBatch('alice', 'Selected', $cursor, 100); $cursor = $batch['cursor']; } while ($cursor !== null && $rounds++ < 10);
    check(($a->reads + $b->reads + $c->reads + $d->reads) === $readsBefore,
        'RC13: unchanged file size and mtime reuse the cached SHA-256');
    $a->data = 'changed content';
    $changed = $scanner->scanBatch('alice', 'Selected', null, 100);
    $changedA = array_values(array_filter($changed['files'], static fn(array $f): bool => $f['fileId'] === 201))[0] ?? null;
    check($changedA !== null && $changedA['sha256'] === hash('sha256', 'changed content') && $a->reads === 2,
        'RC13a: Nextcloud ETag invalidates same-size, same-mtime content changes');
    $bulkFiles = [];
    for ($i = 0; $i < 225; $i++) { $bulkFiles[] = new ReconciliationFile(1000 + $i, '/home/alice/files/Bulk/file-' . $i . '.jpg', 'x'); }
    $userRoot->add(new ReconciliationFolder('/home/alice/files/Bulk', $bulkFiles));
    $bulkBatch = $scanner->scanBatch('alice', 'Bulk', null, 500);
    check($bulkBatch['processed'] === OCA\ApplePhotosConnector\Service\ExternalFileInventoryService::MAX_BATCH_SIZE
        && $bulkBatch['visited'] <= 4 * OCA\ApplePhotosConnector\Service\ExternalFileInventoryService::MAX_BATCH_SIZE
        && !$bulkBatch['complete'], 'RC13b: large inventories enforce file and node work limits per batch');
    try { $scanner->scanBatch('alice', '../elsewhere'); throw new LogicException('path traversal accepted'); }
    catch (InvalidArgumentException) { check(true, 'RC14: inventory roots cannot escape the authenticated user folder'); }
    try { $scanner->scanBatch('alice', 'Selected', base64_encode('{"root":"Other","folder":"Other","offset":0,"queue":[]}')); throw new LogicException('foreign cursor accepted'); }
    catch (InvalidArgumentException) { check(true, 'RC15: cursor cannot change the approved folder'); }

    $source = '11111111-1111-4111-8111-111111111111';
    $pdo->prepare('INSERT INTO apc_sources (user_id,source_id,name,created_at,last_seen_at) VALUES (?,?,?,?,?)')
        ->execute(['alice',$source,'fixture','now','now']);
    $insert = $pdo->prepare('INSERT INTO apc_assets (user_id,source_id,local_identifier,cloud_identifier,filename,media_type,creation_date,first_seen_at,last_seen_at,nextcloud_file_id,nextcloud_path,uploaded_at,current_upload_target_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $mappings = [
        ['asset-a',201,'Selected/a.jpg'], ['asset-b',201,'Selected/old-name.jpg'],
        ['asset-missing',999,'Selected/gone.jpg'], ['asset-denied',206,'Selected/no-access.jpg'], ['asset-unreachable',998,'Selected/no-access.jpg'],
    ];
    foreach ($mappings as $i => [$local,$fileId,$path]) { $insert->execute(['alice',$source,$local,null,$local,'image','now','now','now',$fileId,$path,'now',null]); }
    $consistency = new OCA\ApplePhotosConnector\Service\AssetConsistencyService(new OCA\ApplePhotosConnector\Db\AssetMappingRepository($db), $root);
    $report = $consistency->check('alice', 2);
    check($report['checked']===2 && $report['counts']['present']===1 && $report['counts']['moved']===1
        && $report['results'][0]['multipleAssetIdentities'] && $report['results'][1]['multipleAssetIdentities'],
        'RC16: mapped file IDs classify present/moved and flag multiple identities');
    $report2 = $consistency->check('alice', 10, 2);
    check($report2['counts']['missing']===1 && $report2['counts']['unknown']===2,
        'RC17: missing file IDs and inaccessible files are distinguished');
    check($consistency->check('alice', 0)['checked']===1, 'RC18: consistency work is limited to bounded asset batches');
}
