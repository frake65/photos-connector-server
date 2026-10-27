<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class ReconciliationFolderRepository {
    public function __construct(private IDBConnection $db) {}

    public function contains(string $user, int $folderId): bool {
        $q=$this->db->getQueryBuilder();
        $q->select('folder_id')->from('apc_reconciliation_folders')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('folder_id',$q->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)));
        $result=$q->executeQuery();
        try { return $result->fetchOne()!==false; } finally { $result->closeCursor(); }
    }

    public function listIds(string $user): array {
        $q=$this->db->getQueryBuilder();
        $q->select('folder_id')->from('apc_reconciliation_folders')
            ->where($q->expr()->eq('user_id',$q->createNamedParameter($user)))
            ->orderBy('folder_id','ASC');
        $result=$q->executeQuery();
        try { return array_map('intval',array_column($result->fetchAllAssociative(),'folder_id')); }
        finally { $result->closeCursor(); }
    }

    public function coverage(string $user,int $folderId): ?array {
        $q=$this->db->getQueryBuilder();$q->select('coverage_state','last_complete_scan_at','state','active_scan_id')
            ->from('apc_reconciliation_folders')->where(
                $q->expr()->eq('user_id',$q->createNamedParameter($user)),
                $q->expr()->eq('folder_id',$q->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)));
        $r=$q->executeQuery();try{return $r->fetch()?:null;}finally{$r->closeCursor();}
    }

    public function add(string $user, int $folderId,?int $accountGeneration=null): void {
        $this->db->beginTransaction();
        try {
            if($accountGeneration!==null){
                $account=$this->db->getQueryBuilder();$locked=$account->update('apc_reconciliation_users')
                    ->set('updated_at',$account->createNamedParameter(gmdate('Y-m-d\\TH:i:s\\Z')))
                    ->where($account->expr()->eq('user_id',$account->createNamedParameter($user)),
                        $account->expr()->eq('generation',$account->createNamedParameter($accountGeneration,IQueryBuilder::PARAM_INT)),
                        $account->expr()->eq('state',$account->createNamedParameter('active')))->executeStatement();
                if($locked!==1){$this->db->rollBack();throw new \DomainException('reconciliation_deletion_in_progress');}
            }
            if($this->contains($user,$folderId)){$this->db->commit();return;}
            $q=$this->db->getQueryBuilder();$q->insert('apc_reconciliation_folders')->values([
                'user_id'=>$q->createNamedParameter($user),
                'folder_id'=>$q->createNamedParameter($folderId,IQueryBuilder::PARAM_INT),
                'created_at'=>$q->createNamedParameter(gmdate('Y-m-d\\TH:i:s\\Z')),
            ])->executeStatement();
            $this->db->commit();
        } catch (\Throwable $e) {
            if($this->db->inTransaction())$this->db->rollBack();
            // Query after rollback so PostgreSQL is not left in an aborted transaction.
            if ($this->contains($user,$folderId)) return;
            throw $e;
        }
    }

    public function remove(string $user, int $folderId): void {
        $this->db->beginTransaction();
        try {
            $read=$this->getFolder($user,$folderId);
            if($read===null){$this->db->commit();return;}
            if(($read['active_deletion_id']??null)!==null){$this->db->rollBack();throw new \DomainException('reconciliation_deletion_in_progress');}
            $q=$this->db->getQueryBuilder();$changed=$q->update('apc_reconciliation_folders')
                ->set('scan_generation',$q->createNamedParameter((int)$read['scan_generation']+1,IQueryBuilder::PARAM_INT))
                ->set('state',$q->createNamedParameter('deleting'))
                ->where($q->expr()->eq('user_id',$q->createNamedParameter($user)),
                    $q->expr()->eq('folder_id',$q->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)),
                    $q->expr()->eq('scan_generation',$q->createNamedParameter((int)$read['scan_generation'],IQueryBuilder::PARAM_INT)))->executeStatement();
            if($changed!==1){$this->db->rollBack();return;}
            $jobs=$this->db->getQueryBuilder();$jobs->update('apc_recon_scan_jobs')
                ->set('state',$jobs->createNamedParameter('incomplete'))
                ->set('active_key',$jobs->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
                ->set('lease_until',$jobs->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
                ->set('completed_at',$jobs->createNamedParameter(gmdate('Y-m-d\\TH:i:s\\Z')))
                ->set('error_code',$jobs->createNamedParameter('folder_unselected'))
                ->where($jobs->expr()->eq('user_id',$jobs->createNamedParameter($user)),
                    $jobs->expr()->eq('folder_id',$jobs->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)),
                    $jobs->expr()->orX($jobs->expr()->eq('state',$jobs->createNamedParameter('queued')),
                        $jobs->expr()->eq('state',$jobs->createNamedParameter('running'))))->executeStatement();
            $del=$this->db->getQueryBuilder();$del->delete('apc_reconciliation_folders')->where(
                $del->expr()->eq('user_id',$del->createNamedParameter($user)),
                $del->expr()->eq('folder_id',$del->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)))->executeStatement();
            $this->db->commit();
        } catch(\Throwable $e) { if($this->db->inTransaction())$this->db->rollBack();throw $e; }
    }

    private function getFolder(string $user,int $folderId): ?array {
        $q=$this->db->getQueryBuilder();$q->select('*')->from('apc_reconciliation_folders')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('folder_id',$q->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)));
        $r=$q->executeQuery();try{return $r->fetch()?:null;}finally{$r->closeCursor();}
    }
}
