<?php
declare(strict_types=1);

use OCA\ApplePhotosConnector\Db\{AlbumCheckRepository,AlbumMapRepository};
use OCA\ApplePhotosConnector\Service\{AlbumCheckService,AlbumMembershipService,AlbumResolutionService,PhotosUnavailable};

/** Photos mapper on the same database as the check, including its failure for entries of deleted files. */
final class DatabaseAlbumMapper implements \OCA\Photos\Album\AlbumMapper {
    public array $deletedFiles = [];
    public function __construct(private PDO $pdo) {}
    public function create(string $userId, string $name, string $location = '', ?string $filters = null): \OCA\Photos\Album\AlbumInfo {
        $this->pdo->prepare('INSERT INTO photos_albums (name, user) VALUES (?, ?)')->execute([$name, $userId]);
        return new \OCA\Photos\Album\AlbumInfo((int)$this->pdo->lastInsertId(), $userId);
    }
    public function get(int $id): ?\OCA\Photos\Album\AlbumInfo {
        $user = $this->pdo->query("SELECT user FROM photos_albums WHERE album_id=$id")->fetchColumn();
        return $user === false ? null : new \OCA\Photos\Album\AlbumInfo($id, $user);
    }
    public function getForAlbumIdAndFileId(int $albumId, int $fileId): ?\OCA\Photos\Album\AlbumFile {
        if (!in_array($fileId, $this->files($albumId), true)) { return null; }
        if (in_array($fileId, $this->deletedFiles, true)) { throw new TypeError('name must be string, null given'); }
        return new \OCA\Photos\Album\AlbumFile();
    }
    public function addFile(int $albumId, int $fileId, string $owner): void { $this->pdo->exec("INSERT INTO photos_albums_files VALUES ($albumId, $fileId)"); }
    public function removeFile(int $albumId, int $fileId): void { $this->pdo->exec("DELETE FROM photos_albums_files WHERE album_id=$albumId AND file_id=$fileId"); }
    public function files(int $albumId): array { return array_map(intval(...), $this->pdo->query("SELECT file_id FROM photos_albums_files WHERE album_id=$albumId ORDER BY file_id")->fetchAll(PDO::FETCH_COLUMN)); }
}

function albumCheckScenarios(): void {
    $pdo = freshDatabase();
    $pdo->exec('CREATE TABLE photos_albums (album_id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, user TEXT)');
    $pdo->exec('CREATE TABLE photos_albums_files (album_id INTEGER, file_id INTEGER, UNIQUE(album_id, file_id))');
    $db = new TestHarness\Connection($pdo);
    $source = '550e8400-e29b-41d4-a716-446655440123';
    $pdo->exec("INSERT INTO apc_sources (user_id,source_id,name,created_at,last_seen_at) VALUES ('u','$source','Mac','now','now')");
    // Assets 1-3 imported (file IDs 11-13), asset 4 not uploaded.
    $paths = [];
    foreach ([1, 2, 3, 4] as $id) {
        $file = $id === 4 ? 'NULL' : (string)(10 + $id);
        $pdo->exec("INSERT INTO apc_assets (user_id,source_id,local_identifier,filename,media_type,first_seen_at,last_seen_at,nextcloud_file_id,nextcloud_path) VALUES ('u','$source','a$id','$id.jpg','image','now','now',$file," . ($id === 4 ? 'NULL' : "'$id.jpg'") . ')');
        if ($id !== 4) { $paths["$id.jpg"] = 10 + $id; }
    }
    $album = function (string $name, array $assets, string $kind = 'album') use ($pdo, $source): int {
        $pdo->exec("INSERT INTO apc_source_albums (user_id,source_id,name,created_at,last_seen_at,local_identifier,kind) VALUES ('u','$source','$name','now','now','$name','$kind')");
        $id = (int)$pdo->lastInsertId();
        foreach ($assets as $asset) { $pdo->exec("INSERT INTO apc_album_memberships (user_id,source_id,album_id,asset_id,first_seen_at,last_seen_at) VALUES ('u','$source',$id,$asset,'now','now')"); }
        return $id;
    };
    $mapper = new DatabaseAlbumMapper($pdo);
    $files = new class extends TestFiles {};
    $files->files = $paths;
    $root = new class($files) implements \OCP\Files\IRootFolder {
        public function __construct(private TestFiles $files) {}
        public function getUserFolder(string $user): object { return $this; }
        public function get(string $path): object {
            return new class($this->files->fileId('u', $path)) { public function __construct(private int $id) {} public function getId(): int { return $this->id; } };
        }
    };
    $apps = new class implements \OCP\App\IAppManager {
        public bool $enabled = true;
        public string $version = '8.0.0';
        public function getAppVersion(string $app): string { return $this->version; }
        public function isEnabledForAnyone(string $app): bool { return $this->enabled; }
    };
    $maps = new AlbumMapRepository($db);
    $container = new class([
        AlbumResolutionService::class => new AlbumResolutionService($db, $maps, $mapper, $apps),
        AlbumMembershipService::class => new AlbumMembershipService($db, $maps, $mapper, $apps, $root),
    ]) implements \Psr\Container\ContainerInterface {
        public function __construct(private array $services) {}
        public function get(string $id): mixed { return $this->services[$id]; }
    };
    $service = new AlbumCheckService(new AlbumCheckRepository($db), $files, $apps, $container);
    $state = fn (int $id): array => AlbumCheckService::select($service->albums(), ids: [$id])[0];

    $holiday = $album('Holiday', [1, 2, 4]);
    $album('Folder', [], 'folder');
    check(count($service->albums()) === 1 && $state($holiday)['status'] === 'not_synced', 'AC1: folders are ignored and a never synced album is not a problem');
    check($service->repair([$holiday])['created'] === 0 && $pdo->query('SELECT COUNT(*) FROM photos_albums')->fetchColumn() == 0, 'AC2: a never synced album is not created by a repair');
    $container->get(AlbumResolutionService::class)->resolve($holiday, 'u');
    $photos = $state($holiday)['photosId'];
    check($state($holiday)['status'] === 'incomplete' && $state($holiday)['missing'] === 2 && $state($holiday)['notUploaded'] === 1, 'AC3: missing photos are counted separately from photos not uploaded');
    check(array_column($service->photos($holiday)['photos'], 'state', 'asset') === [1 => 'missing', 2 => 'missing', 4 => 'not_uploaded'], 'AC4: the affected photos are listed with their reason');
    $mapper->addFile($photos, 99, 'u');
    $step = $service->repair([$holiday], [0, 0], 0.0);
    check($step['added'] === 1 && $step['next'] === [$holiday, 1], 'AC5: a repair stops at its time budget with a cursor');
    $rest = $service->repair([$holiday], $step['next'], 60.0);
    check($rest['added'] === 1 && $rest['next'] === null && $mapper->files($photos) === [11, 12, 99] && $state($holiday)['status'] === 'ok', 'AC6: the repair continues and keeps photos added in Nextcloud');

    // File 12 was restored as 22; the album still holds the dead entry.
    $pdo->exec('UPDATE apc_assets SET nextcloud_file_id=22, superseded_file_id=12 WHERE id=2');
    $files->files['2.jpg'] = 22;
    $mapper->deletedFiles = [12];
    check($state($holiday)['outdated'] === 1 && $state($holiday)['status'] === 'incomplete', 'AC7: an entry of a replaced file is reported');
    $result = $service->repair([$holiday]);
    check($result['failed'] === 0 && $mapper->files($photos) === [11, 22, 99] && $state($holiday)['status'] === 'ok', 'AC8: the repair replaces the entry although its file is gone');

    unset($files->files['1.jpg']);
    $mapper->removeFile($photos, 11);
    check($service->photos($holiday)['photos'][0]['state'] === 'file_problem' && $service->repair([$holiday])['failed'] === 1 && $state($holiday)['missing'] === 1, 'AC9: a photo without its file is reported as failed, not added');
    $pdo->exec("UPDATE apc_assets SET excluded_at='now' WHERE id=1");
    check($state($holiday)['status'] === 'ok' && $state($holiday)['photos'] === 2 && array_column($service->photos($holiday)['photos'], 'asset') === [4], 'AC9b: a photo excluded from the import is not expected in the album');
    $pdo->exec('UPDATE apc_assets SET excluded_at=NULL');
    $files->files['1.jpg'] = 11;

    $pdo->exec("DELETE FROM photos_albums WHERE album_id=$photos");
    $pdo->exec("DELETE FROM photos_albums_files WHERE album_id=$photos");
    check($state($holiday)['status'] === 'missing' && $state($holiday)['missing'] === 2, 'AC10: a deleted Photos album is reported');
    $result = $service->repair([$holiday]);
    check($result['created'] === 1 && $state($holiday)['status'] === 'ok' && $mapper->files($state($holiday)['photosId']) === [11, 22], 'AC11: a selected missing album is recreated with its photos');
    $pdo->exec("UPDATE photos_albums SET user='other'");
    check($state($holiday)['status'] === 'missing' && $state($holiday)['photosName'] === null, 'AC12: an album of another account does not count and is not named');

    $pending = $album('Pending', [3]);
    $maps->insert(['user_id' => 'u', 'source_id' => $source, 'source_album_key' => 'local:Pending', 'display_name' => 'Pending', 'source_album_id' => $pending, 'nextcloud_album_id' => null, 'created_at' => 'now', 'updated_at' => 'now']);
    check($state($pending)['status'] === 'pending' && $service->repair([$pending])['created'] === 0, 'AC13: an interrupted creation is reported, not repeated');
    check(AlbumCheckService::summary($service->albums()) === ['ok' => 0, 'incomplete' => 0, 'missing' => 1, 'pending' => 1, 'not_synced' => 0]
        && count(AlbumCheckService::select($service->albums(), 'problems', 'PEND')) === 1 && $service->albums('nobody') === [], 'AC14: summary and filters');
    rejects(fn () => $service->repair([]), 'AC15: a repair needs a selection');
    rejects(fn () => AlbumCheckService::select([], 'bogus'), 'AC16: unknown status rejected');
    foreach ([[false, '8.0.0'], [true, '9.0.0']] as [$apps->enabled, $apps->version]) {
        try { $service->albums(); throw new LogicException('Unsupported Photos accepted'); } catch (PhotosUnavailable) {}
    }
    check(true, 'AC17: without a supported Photos app nothing is read or changed');
}
