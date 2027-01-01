<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\Db\AlbumCheckRepository;
use OCP\App\IAppManager;
use Psr\Container\ContainerInterface;

/**
 * Compares transferred Apple albums with Nextcloud Photos. Checking only
 * reads: a missing album or photo may have been removed on purpose, so a
 * repair always needs an explicit selection of albums.
 */
class AlbumCheckService {
    public const OK = 'ok';
    /** Photos are missing from the album or an entry shows a replaced file. */
    public const INCOMPLETE = 'incomplete';
    /** The assigned Photos album is gone or belongs to another account. */
    public const MISSING = 'missing';
    /** Creating the Photos album was interrupted; the sync refuses to guess. */
    public const PENDING = 'pending';
    /** Transferred, but never synced: possibly not wanted in Nextcloud. */
    public const NOT_SYNCED = 'not_synced';
    public const PROBLEMS = 'problems';
    public const STATUSES = [self::OK, self::INCOMPLETE, self::MISSING, self::PENDING, self::NOT_SYNCED];
    public const REPAIRABLE = [self::INCOMPLETE, self::MISSING];
    public const MAX_ALBUMS = 500;
    private const CHUNK = 200;

    public function __construct(
        private AlbumCheckRepository $repository,
        private UploadedFileLocator $files,
        private IAppManager $apps,
        // The Photos services are resolved on demand: without the Photos app they cannot be constructed.
        private ContainerInterface $container,
    ) {}

    public function available(): bool {
        return $this->apps->isEnabledForAnyone('photos')
            && in_array($this->apps->getAppVersion('photos'), NextcloudAlbumAdapter::SUPPORTED_PHOTOS_VERSIONS, true);
    }

    /** @return list<array> every transferred album with its current state */
    public function albums(?string $user = null): array {
        if (!$this->available()) { throw new PhotosUnavailable('Nextcloud Photos 7.0.0 or 8.0.0 must be enabled'); }
        $maps = [];
        foreach ($this->repository->maps($user) as $map) { $maps[$map['user_id'] . "\0" . $map['source_id'] . "\0" . $map['source_album_key']] = $map; }
        $members = $this->repository->members();
        $present = $this->repository->entries(false);
        $replaced = $this->repository->entries(true);
        $albums = [];
        foreach ($this->repository->albums($user) as $row) {
            $id = (int)$row['id'];
            // The same key the sync uses, so a repair finds the same assignment.
            $map = $maps[$row['user_id'] . "\0" . $row['source_id'] . "\0" . AlbumIdentity::key($row['cloud_identifier'], (string)$row['local_identifier'])] ?? null;
            $count = $members[$id] ?? ['members' => 0, 'imported' => 0];
            $exists = $map !== null && $map['photos_id'] !== null && $map['photos_user'] === $row['user_id'];
            $missing = $count['imported'] - ($exists ? ($present[(int)$map['id']] ?? 0) : 0);
            $outdated = $exists ? ($replaced[(int)$map['id']] ?? 0) : 0;
            $albums[] = [
                'id' => $id, 'user' => $row['user_id'], 'source' => $row['source_id'], 'sourceName' => $row['source_name'],
                'name' => $row['name'], 'photosName' => $exists ? $map['photos_name'] : null, 'photosId' => $exists ? (int)$map['photos_id'] : null,
                'status' => match (true) {
                    $map === null => self::NOT_SYNCED,
                    $map['nextcloud_album_id'] === null => self::PENDING,
                    !$exists => self::MISSING,
                    $missing > 0 || $outdated > 0 => self::INCOMPLETE,
                    default => self::OK,
                },
                'photos' => $count['members'], 'notUploaded' => $count['members'] - $count['imported'],
                'missing' => $missing, 'outdated' => $outdated,
            ];
        }
        return $albums;
    }

    public static function summary(array $albums): array {
        return array_merge(array_fill_keys(self::STATUSES, 0), array_count_values(array_column($albums, 'status')));
    }

    /** @param list<int> $ids */
    public static function select(array $albums, ?string $status = null, ?string $search = null, ?string $source = null, array $ids = []): array {
        if ($status !== null && $status !== self::PROBLEMS && !in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown status; use ' . implode(', ', [...self::STATUSES, self::PROBLEMS]));
        }
        return array_values(array_filter($albums, static fn (array $album): bool =>
            ($status === null || $album['status'] === $status
                || ($status === self::PROBLEMS && in_array($album['status'], [self::INCOMPLETE, self::MISSING, self::PENDING], true)))
            && ($search === null || mb_stripos($album['name'], $search) !== false || mb_stripos((string)$album['photosName'], $search) !== false)
            && ($source === null || $album['source'] === $source)
            && ($ids === [] || in_array($album['id'], $ids, true))));
    }

    /** Photos of one album that need attention, with the reason. */
    public function photos(int $albumId, int $limit = 100): array {
        $album = self::select($this->albums(), ids: [$albumId])[0] ?? null;
        if ($album === null) { throw new \InvalidArgumentException('Album not found'); }
        $photos = [];
        foreach ($this->repository->problems($albumId, $album['photosId'] ?? 0, 0, $limit, false) as $row) {
            $photos[] = ['asset' => (int)$row['id'], 'filename' => $row['filename'], 'path' => $row['nextcloud_path'], 'state' => match (true) {
                $row['nextcloud_file_id'] === null => 'not_uploaded',
                !$this->fileMatches($album['user'], $row) => 'file_problem',
                $row['entry_id'] !== null => 'outdated',
                default => 'missing',
            }];
        }
        return ['album' => $album, 'photos' => $photos];
    }

    /**
     * Recreate missing albums and entries of the selected albums. Continues
     * after the cursor until done or the time budget is used up. Photos that
     * do not belong to the transferred album are left alone.
     *
     * @param list<int> $ids
     * @param array{0: int, 1: int} $after last processed album and asset
     * @return array{albums: int, created: int, added: int, failed: int, next: ?array}
     */
    public function repair(array $ids, array $after = [0, 0], ?float $seconds = null): array {
        if ($ids === [] || count($ids) > self::MAX_ALBUMS) { throw new \InvalidArgumentException('Select between 1 and ' . self::MAX_ALBUMS . ' albums'); }
        $started = microtime(true);
        $result = ['albums' => 0, 'created' => 0, 'added' => 0, 'failed' => 0, 'next' => null];
        [$lastAlbum, $lastAsset] = $after;
        foreach (self::select($this->albums(), ids: $ids) as $album) {
            if ($album['id'] < $lastAlbum || !in_array($album['status'], self::REPAIRABLE, true)) { continue; }
            $asset = $album['id'] === $lastAlbum ? $lastAsset : 0;
            try {
                $resolved = $this->container->get(AlbumResolutionService::class)->resolve($album['id'], $album['user']);
            } catch (\Throwable $error) {
                error_log('Apple Photos Connector: album repair failed album=' . $album['id'] . ' exception=' . get_class($error));
                $result['failed']++;
                continue;
            }
            $result['created'] += (int)($resolved['created_or_reused'] === 'created');
            $memberships = $this->container->get(AlbumMembershipService::class);
            do {
                $rows = $this->repository->problems($album['id'], (int)$resolved['nextcloud_album_id'], $asset, self::CHUNK, true);
                foreach ($rows as $row) {
                    try {
                        $memberships->add($album['id'], (int)$row['id'], $album['user']);
                        $result['added']++;
                    } catch (\Throwable) {
                        // The file itself is missing or moved: the file check reports and corrects that.
                        $result['failed']++;
                    }
                    $asset = (int)$row['id'];
                    if ($seconds !== null && microtime(true) - $started >= $seconds) {
                        $result['next'] = [$album['id'], $asset];
                        return $result;
                    }
                }
            } while (count($rows) === self::CHUNK);
            $result['albums']++;
        }
        return $result;
    }

    /** The precondition of adding a photo to an album: path and file ID agree. */
    private function fileMatches(string $user, array $row): bool {
        try { return $this->files->fileId($user, (string)$row['nextcloud_path']) === (int)$row['nextcloud_file_id']; }
        catch (\Throwable) { return false; }
    }
}
