<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Idempotent per-scan set preventing duplicate work through overlapping visible folders. */
final class ScanSeenRepository {
    public function __construct(private IDBConnection $db) {}
    public function has(string $scanId, string $user, int $fileId): bool {
        $qb=$this->db->getQueryBuilder();
        $qb->select('file_id')->from('apc_scan_seen')->where(
            $qb->expr()->eq('scan_id',$qb->createNamedParameter($scanId)),
            $qb->expr()->eq('user_id',$qb->createNamedParameter($user)),
            $qb->expr()->eq('file_id',$qb->createNamedParameter($fileId,IQueryBuilder::PARAM_INT))
        )->setMaxResults(1);
        $result=$qb->executeQuery(); try{return (bool)$result->fetch();}finally{$result->closeCursor();}
    }
    public function mark(string $scanId,string $user,int $fileId): void {
        $this->db->setValues('apc_scan_seen',['scan_id'=>$scanId,'user_id'=>$user,'file_id'=>$fileId],['seen_at'=>gmdate('Y-m-d\TH:i:s\Z')]);
    }
    public function markMany(string $scanId,string $user,array $fileIds): void { foreach(array_unique($fileIds) as $fileId)$this->mark($scanId,$user,(int)$fileId); }
}
