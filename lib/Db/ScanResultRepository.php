<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Stores compact candidate groups; file paths are resolved at read time. */
final class ScanResultRepository {
    public function __construct(private IDBConnection $db) {}

    public function saveGroup(string $scanId, string $user, string $category, string $groupKey, array $fileIds, array $features, string $now): int {
        return $this->db->setValues('apc_scan_results', ['scan_id'=>$scanId,'user_id'=>$user,'category'=>$category,'group_key'=>$groupKey], [
            'file_ids_json'=>json_encode(array_values(array_unique(array_map('intval',$fileIds))), JSON_THROW_ON_ERROR),
            'features_json'=>json_encode($features, JSON_THROW_ON_ERROR),
            'checked_at'=>$now,
        ]);
    }

    public function page(string $user, string $scanId, ?int $afterId, int $limit, ?string $category = null): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from('apc_scan_results')->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)), $qb->expr()->eq('scan_id', $qb->createNamedParameter($scanId))
        );
        if ($afterId !== null) { $qb->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT))); }
        if ($category !== null) { $qb->andWhere($qb->expr()->eq('category', $qb->createNamedParameter($category))); }
        $qb->orderBy('id','ASC')->setMaxResults(max(1,min(100,$limit)));
        $result = $qb->executeQuery();
        try { return $result->fetchAllAssociative(); } finally { $result->closeCursor(); }
    }

    public function count(string $user,string $scanId,string $category): int {
        $qb=$this->db->getQueryBuilder();
        $qb->select($qb->func()->count('id', 'result_count'))->from('apc_scan_results')->where(
            $qb->expr()->eq('user_id',$qb->createNamedParameter($user)),
            $qb->expr()->eq('scan_id',$qb->createNamedParameter($scanId)),
            $qb->expr()->eq('category',$qb->createNamedParameter($category))
        );
        $result=$qb->executeQuery(); try{return (int)($result->fetch()['result_count']??0);}finally{$result->closeCursor();}
    }
}
