<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Read-only comparison of the transferred Apple albums with the album tables
 * of Nextcloud Photos. Aggregated, so that all albums take a fixed number of
 * queries. Changes go through the Photos AlbumMapper, never through this class.
 */
class AlbumCheckRepository {
    public function __construct(private IDBConnection $db) {}

    /** Transferred albums without folders. */
    public function albums(?string $user): array {
        $qb = $this->db->getQueryBuilder();
        $e = $qb->expr();
        $qb->select('a.id', 'a.user_id', 'a.source_id', 'a.name', 'a.local_identifier', 'a.cloud_identifier')
            ->selectAlias('s.name', 'source_name')
            ->from('apc_source_albums', 'a')
            ->leftJoin('a', 'apc_sources', 's', $e->andX($e->eq('a.user_id', 's.user_id'), $e->eq('a.source_id', 's.source_id')));
        $where = [$e->eq('a.kind', $qb->createNamedParameter('album'))];
        if ($user !== null) { $where[] = $e->eq('a.user_id', $qb->createNamedParameter($user)); }
        return $this->fetch($qb->where(...$where)->orderBy('a.id', 'ASC'));
    }

    /** Assigned Photos albums; photos_id is null when the album no longer exists. */
    public function maps(?string $user): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('m.id', 'm.user_id', 'm.source_id', 'm.source_album_key', 'm.nextcloud_album_id')
            ->selectAlias('p.album_id', 'photos_id')->selectAlias('p.user', 'photos_user')->selectAlias('p.name', 'photos_name')
            ->from('apc_nextcloud_album_map', 'm')
            ->leftJoin('m', 'photos_albums', 'p', $qb->expr()->eq('m.nextcloud_album_id', 'p.album_id'));
        if ($user !== null) { $qb->where($qb->expr()->eq('m.user_id', $qb->createNamedParameter($user))); }
        return $this->fetch($qb);
    }

    /** Photos excluded from the import are not expected in any album. @return array<int, array{members: int, imported: int}> by transferred album */
    public function members(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('mb.album_id')
            ->selectAlias($qb->func()->count('mb.id'), 'members')
            ->selectAlias($qb->func()->count('a.nextcloud_file_id'), 'imported')
            ->from('apc_album_memberships', 'mb')
            ->innerJoin('mb', 'apc_assets', 'a', $qb->expr()->eq('mb.asset_id', 'a.id'))
            ->where($qb->expr()->isNull('a.excluded_at'))->groupBy('mb.album_id');
        $counts = [];
        foreach ($this->fetch($qb) as $row) { $counts[(int)$row['album_id']] = ['members' => (int)$row['members'], 'imported' => (int)$row['imported']]; }
        return $counts;
    }

    /**
     * Album entries of the assets' current files, or of the files they replaced.
     *
     * @return array<int, int> by assignment (map ID)
     */
    public function entries(bool $replaced): array {
        $column = $replaced ? 'a.superseded_file_id' : 'a.nextcloud_file_id';
        $qb = $this->db->getQueryBuilder();
        $e = $qb->expr();
        $qb->select('m.id')->selectAlias($qb->func()->count('mb.id'), 'amount')
            ->from('apc_album_memberships', 'mb')
            ->innerJoin('mb', 'apc_assets', 'a', $e->eq('mb.asset_id', 'a.id'))
            ->innerJoin('mb', 'apc_nextcloud_album_map', 'm', $e->eq('mb.album_id', 'm.source_album_id'))
            ->innerJoin('m', 'photos_albums_files', 'f', $e->andX($e->eq('m.nextcloud_album_id', 'f.album_id'), $e->eq($column, 'f.file_id')));
        $qb->where($e->isNull('a.excluded_at'));
        if ($replaced) { $qb->andWhere($e->neq('a.superseded_file_id', 'a.nextcloud_file_id')); }
        return array_map(intval(...), array_column($this->fetch($qb->groupBy('m.id')), 'amount', 'id'));
    }

    /** Photos of one album that lack an entry or still have one for a replaced file. */
    public function problems(int $albumId, int $photosAlbumId, int $afterAsset, int $limit, bool $importedOnly): array {
        $qb = $this->db->getQueryBuilder();
        $e = $qb->expr();
        $album = $qb->createNamedParameter($photosAlbumId, IQueryBuilder::PARAM_INT);
        $where = [
            $e->isNull('a.excluded_at'),
            $e->eq('mb.album_id', $qb->createNamedParameter($albumId, IQueryBuilder::PARAM_INT)),
            $e->gt('a.id', $qb->createNamedParameter($afterAsset, IQueryBuilder::PARAM_INT)),
            $e->orX($e->isNull('f.file_id'), $e->andX($e->isNotNull('r.file_id'), $e->neq('a.superseded_file_id', 'a.nextcloud_file_id'))),
        ];
        if ($importedOnly) { $where[] = $e->isNotNull('a.nextcloud_file_id'); }
        $qb->select('a.id', 'a.filename', 'a.nextcloud_path', 'a.nextcloud_file_id')
            ->selectAlias('f.file_id', 'entry_id')
            ->from('apc_album_memberships', 'mb')
            ->innerJoin('mb', 'apc_assets', 'a', $e->eq('mb.asset_id', 'a.id'))
            ->leftJoin('a', 'photos_albums_files', 'f', $e->andX($e->eq('f.album_id', $album), $e->eq('a.nextcloud_file_id', 'f.file_id')))
            ->leftJoin('a', 'photos_albums_files', 'r', $e->andX($e->eq('r.album_id', $album), $e->eq('a.superseded_file_id', 'r.file_id')))
            ->where(...$where)->orderBy('a.id', 'ASC')->setMaxResults($limit);
        return $this->fetch($qb);
    }

    private function fetch(mixed $qb): array {
        $result = $qb->executeQuery();
        try { return $result->fetchAllAssociative(); }
        finally { $result->closeCursor(); }
    }
}
