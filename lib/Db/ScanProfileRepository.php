<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** User-scoped persistence for reconciliation scan profiles. */
final class ScanProfileRepository {
    public function __construct(private IDBConnection $db) {}

    public function list(string $user): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from('apc_scan_profiles')->where($qb->expr()->eq('user_id', $qb->createNamedParameter($user)))
            ->orderBy('id', 'ASC');
        $result = $qb->executeQuery();
        try { return $result->fetchAllAssociative(); } finally { $result->closeCursor(); }
    }

    public function get(string $user, int $id): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from('apc_scan_profiles')->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)),
            $qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
        );
        $result = $qb->executeQuery();
        try { return $result->fetch() ?: null; } finally { $result->closeCursor(); }
    }

    public function create(string $user, array $profile): int {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('apc_scan_profiles')->values([
            'user_id'=>$qb->createNamedParameter($user), 'name'=>$qb->createNamedParameter($profile['name']),
            'folder_ids_json'=>$qb->createNamedParameter(json_encode($profile['folderIds'], JSON_THROW_ON_ERROR)),
            'include_subfolders'=>$qb->createNamedParameter($profile['includeSubfolders'] ? 1 : 0, IQueryBuilder::PARAM_INT),
            'methods_json'=>$qb->createNamedParameter(json_encode($profile['methods'], JSON_THROW_ON_ERROR)),
            'created_at'=>$qb->createNamedParameter($profile['now']), 'updated_at'=>$qb->createNamedParameter($profile['now']),
        ])->executeStatement();
        return (int)$this->db->lastInsertId('apc_scan_profiles');
    }

    public function update(string $user, int $id, array $profile): bool {
        if($this->get($user,$id)===null) return false;
        $qb = $this->db->getQueryBuilder();
        $qb->update('apc_scan_profiles')
            ->set('name', $qb->createNamedParameter($profile['name']))
            ->set('folder_ids_json', $qb->createNamedParameter(json_encode($profile['folderIds'], JSON_THROW_ON_ERROR)))
            ->set('include_subfolders', $qb->createNamedParameter($profile['includeSubfolders'] ? 1 : 0, IQueryBuilder::PARAM_INT))
            ->set('methods_json', $qb->createNamedParameter(json_encode($profile['methods'], JSON_THROW_ON_ERROR)))
            ->set('updated_at', $qb->createNamedParameter($profile['now']))
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($user)), $qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return true;
    }

    public function delete(string $user, int $id): bool {
        $qb = $this->db->getQueryBuilder();
        return $qb->delete('apc_scan_profiles')->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)),
            $qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT))
        )->executeStatement() > 0;
    }

    public static function present(array $row): array {
        return ['id'=>(int)$row['id'], 'name'=>(string)$row['name'],
            'folderIds'=>json_decode((string)$row['folder_ids_json'], true) ?: [],
            'includeSubfolders'=>(bool)$row['include_subfolders'], 'methods'=>json_decode((string)$row['methods_json'], true) ?: [],
            'createdAt'=>(string)$row['created_at'], 'updatedAt'=>(string)$row['updated_at']];
    }
}
