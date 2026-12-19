<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Read-only access to the current user’s Connector mappings. */
final class AssetMappingRepository {
    public function __construct(private IDBConnection $db) {}

    /** @return list<array<string,mixed>> */
    public function mappedAssets(string $user, ?int $afterAssetId, int $limit): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id', 'source_id', 'local_identifier', 'cloud_identifier', 'nextcloud_file_id', 'nextcloud_path')
            ->from('apc_assets')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($user)), $qb->expr()->isNotNull('nextcloud_file_id'));
        if ($afterAssetId !== null) { $qb->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterAssetId, IQueryBuilder::PARAM_INT))); }
        $qb->orderBy('id', 'ASC')->setMaxResults($limit);
        $result = $qb->executeQuery();
        try { return $result->fetchAllAssociative(); }
        finally { $result->closeCursor(); }
    }

    public function hasMultipleAssetIdentities(string $user, int $fileId): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id', 'mapping_count'))->from('apc_assets')->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)),
            $qb->expr()->eq('nextcloud_file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT))
        );
        $result = $qb->executeQuery();
        try { return (int)($result->fetch()['mapping_count'] ?? 0) > 1; }
        finally { $result->closeCursor(); }
    }
}
