<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Idempotent asynchronous deletion with account/folder generation fences. */
final class ReconciliationDeletionRepository {
    public function __construct(private IDBConnection $db) {}

    public function byKey(string $user,string $key): ?array {
        $q=$this->db->getQueryBuilder();$q->select('*')->from('apc_recon_deletions')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('idempotency_key',$q->createNamedParameter($key)));
        return $this->fetch($q);
    }
    public function get(string $user,string $id): ?array {
        $q=$this->db->getQueryBuilder();$q->select('*')->from('apc_recon_deletions')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('deletion_id',$q->createNamedParameter($id)));
        return $this->fetch($q);
    }
    public function active(string $user,?int $folderId): ?array {
        $key=self::activeKey($user,$folderId);$q=$this->db->getQueryBuilder();$q->select('*')->from('apc_recon_deletions')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('active_key',$q->createNamedParameter($key)));
        return $this->fetch($q);
    }
    public static function activeKey(string $user,?int $folder): string{return hash('sha256',$user."\0".($folder===null?'all':$folder));}

    public function request(string $id,string $user,?int $folder,string $key,string $hash,int $accountGeneration,
        ?int $folderGeneration,string $now): void {
        $this->db->beginTransaction();
        try{
            if($folder===null){
                $a=$this->db->getQueryBuilder();$generation=$accountGeneration+1;
                $n=$a->update('apc_reconciliation_users')->set('generation',$a->createNamedParameter($generation,IQueryBuilder::PARAM_INT))
                    ->set('state',$a->createNamedParameter('deleting_all'))->set('updated_at',$a->createNamedParameter($now))
                    ->where($a->expr()->eq('user_id',$a->createNamedParameter($user)),
                        $a->expr()->eq('generation',$a->createNamedParameter($accountGeneration,IQueryBuilder::PARAM_INT)),
                        $a->expr()->eq('state',$a->createNamedParameter('active')))->executeStatement();
                if($n!==1){$this->db->rollBack();throw new \RuntimeException('deletion_scope_busy');}
                $read=$this->db->getQueryBuilder();$read->select('folder_id','scan_generation')->from('apc_reconciliation_folders')
                    ->where($read->expr()->eq('user_id',$read->createNamedParameter($user)));
                $rows=$read->executeQuery();try{$scopes=$rows->fetchAllAssociative();}finally{$rows->closeCursor();}
                foreach($scopes as $scope){$f=$this->db->getQueryBuilder();$f->update('apc_reconciliation_folders')
                    ->set('scan_generation',$f->createNamedParameter((int)$scope['scan_generation']+1,IQueryBuilder::PARAM_INT))
                    ->set('state',$f->createNamedParameter('deleting'))->set('coverage_state',$f->createNamedParameter('stale'))
                    ->set('active_scan_id',$f->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
                    ->set('active_deletion_id',$f->createNamedParameter($id))
                    ->where($f->expr()->eq('user_id',$f->createNamedParameter($user)),
                        $f->expr()->eq('folder_id',$f->createNamedParameter((int)$scope['folder_id'],IQueryBuilder::PARAM_INT)),
                        $f->expr()->eq('scan_generation',$f->createNamedParameter((int)$scope['scan_generation'],IQueryBuilder::PARAM_INT)))->executeStatement();}
                $this->terminalizeScans($user,null,$now);
                $accountGeneration=$generation;
            }else{
                $f=$this->db->getQueryBuilder();$n=$f->update('apc_reconciliation_folders')
                    ->set('scan_generation',$f->createNamedParameter((int)$folderGeneration+1,IQueryBuilder::PARAM_INT))
                    ->set('state',$f->createNamedParameter('deleting'))->set('coverage_state',$f->createNamedParameter('stale'))
                    ->set('active_scan_id',$f->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
                    ->set('active_deletion_id',$f->createNamedParameter($id))
                    ->where($f->expr()->eq('user_id',$f->createNamedParameter($user)),
                        $f->expr()->eq('folder_id',$f->createNamedParameter($folder,IQueryBuilder::PARAM_INT)),
                        $f->expr()->eq('scan_generation',$f->createNamedParameter($folderGeneration,IQueryBuilder::PARAM_INT)),
                        $f->expr()->eq('state',$f->createNamedParameter('active')))->executeStatement();
                if($n!==1){$this->db->rollBack();throw new \RuntimeException('deletion_scope_busy');}
                $this->terminalizeScans($user,$folder,$now);$folderGeneration++;
            }
            $q=$this->db->getQueryBuilder();$q->insert('apc_recon_deletions')->values([
                'deletion_id'=>$q->createNamedParameter($id),'user_id'=>$q->createNamedParameter($user),
                'scope_folder_id'=>$q->createNamedParameter($folder,$folder===null?IQueryBuilder::PARAM_NULL:IQueryBuilder::PARAM_INT),
                'account_generation'=>$q->createNamedParameter($accountGeneration,IQueryBuilder::PARAM_INT),
                'folder_generation'=>$q->createNamedParameter($folderGeneration??0,IQueryBuilder::PARAM_INT),
                'idempotency_key'=>$q->createNamedParameter($key),'request_hash'=>$q->createNamedParameter($hash),
                'active_key'=>$q->createNamedParameter(self::activeKey($user,$folder)),'state'=>$q->createNamedParameter('queued'),
                'cursor_id'=>$q->createNamedParameter(0,IQueryBuilder::PARAM_INT),
                'lease_until'=>$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL),
                'lease_generation'=>$q->createNamedParameter(0,IQueryBuilder::PARAM_INT),
                'attempts'=>$q->createNamedParameter(0,IQueryBuilder::PARAM_INT),
                'created_at'=>$q->createNamedParameter($now),'updated_at'=>$q->createNamedParameter($now),
                'completed_at'=>$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL),
                'error_code'=>$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL),
            ])->executeStatement();
            $this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    public function claim(string $id,string $now,string $until): ?array {
        $r=$this->getById($id);if($r===null||!in_array($r['state'],['queued','running'],true))return null;
        if($r['state']==='running'&&(string)($r['lease_until']??'')>$now)return null;
        $q=$this->db->getQueryBuilder();$n=$q->update('apc_recon_deletions')->set('state',$q->createNamedParameter('running'))
            ->set('lease_until',$q->createNamedParameter($until))
            ->set('lease_generation',$q->createNamedParameter((int)$r['lease_generation']+1,IQueryBuilder::PARAM_INT))
            ->set('attempts',$q->createNamedParameter((int)$r['attempts']+1,IQueryBuilder::PARAM_INT))
            ->set('updated_at',$q->createNamedParameter($now))->where($q->expr()->eq('deletion_id',$q->createNamedParameter($id)),
                $q->expr()->eq('state',$q->createNamedParameter((string)$r['state'])),
                $q->expr()->eq('lease_generation',$q->createNamedParameter((int)$r['lease_generation'],IQueryBuilder::PARAM_INT)))->executeStatement();
        return $n===1?$this->getById($id):null;
    }
    public function recoverable(string $now,int $limit=100): array {
        $q=$this->db->getQueryBuilder();$q->select('deletion_id')->from('apc_recon_deletions')->where($q->expr()->orX(
            $q->expr()->eq('state',$q->createNamedParameter('queued')),
            $q->expr()->andX($q->expr()->eq('state',$q->createNamedParameter('running')),
                $q->expr()->lt('lease_until',$q->createNamedParameter($now)))))->orderBy('updated_at','ASC')->setMaxResults(max(1,min(100,$limit)));
        $r=$q->executeQuery();try{return array_column($r->fetchAllAssociative(),'deletion_id');}finally{$r->closeCursor();}
    }

    /** Delete up to $limit rows and advance the cursor under the same fenced transaction. */
    public function deleteBatch(array $job,int $limit,string $now): bool {
        $this->db->beginTransaction();
        try{
            $l=$this->db->getQueryBuilder();$n=$l->update('apc_recon_deletions')
                ->set('lease_until',$l->createNamedParameter(gmdate('Y-m-d\\TH:i:s\\Z',time()+900)))
                ->where($l->expr()->eq('deletion_id',$l->createNamedParameter((string)$job['deletion_id'])),
                    $l->expr()->eq('state',$l->createNamedParameter('running')),
                    $l->expr()->eq('lease_generation',$l->createNamedParameter((int)$job['lease_generation'],IQueryBuilder::PARAM_INT)),
                    $l->expr()->gt('lease_until',$l->createNamedParameter($now)))->executeStatement();
            if($n!==1){$this->db->rollBack();return false;}
            $folder=$job['scope_folder_id']===null?null:(int)$job['scope_folder_id'];
            if($folder===null){
                $a=$this->db->getQueryBuilder();$n=$a->update('apc_reconciliation_users')->set('updated_at',$a->createNamedParameter($now))
                    ->where($a->expr()->eq('user_id',$a->createNamedParameter((string)$job['user_id'])),
                        $a->expr()->eq('generation',$a->createNamedParameter((int)$job['account_generation'],IQueryBuilder::PARAM_INT)),
                        $a->expr()->eq('state',$a->createNamedParameter('deleting_all')))->executeStatement();
            }else{
                $a=$this->db->getQueryBuilder();$n=$a->update('apc_reconciliation_folders')->set('coverage_state',$a->createNamedParameter('stale'))
                    ->where($a->expr()->eq('user_id',$a->createNamedParameter((string)$job['user_id'])),
                        $a->expr()->eq('folder_id',$a->createNamedParameter($folder,IQueryBuilder::PARAM_INT)),
                        $a->expr()->eq('scan_generation',$a->createNamedParameter((int)$job['folder_generation'],IQueryBuilder::PARAM_INT)),
                        $a->expr()->eq('state',$a->createNamedParameter('deleting')))->executeStatement();
            }
            if($n!==1){$this->db->rollBack();return false;}
            $phase=(string)($job['phase']??'fingerprints');
            $table=match($phase){'links'=>'apc_external_asset_links','requests'=>'apc_recon_requests',default=>'apc_recon_fingerprints'};
            $q=$this->db->getQueryBuilder();$q->select('id')->from($table);$where=[
                $q->expr()->eq('user_id',$q->createNamedParameter((string)$job['user_id'])),
                $q->expr()->gt('id',$q->createNamedParameter((int)$job['cursor_id'],IQueryBuilder::PARAM_INT))];
            if($folder!==null&&$phase!=='requests')$where[]=$q->expr()->eq('folder_id',$q->createNamedParameter($folder,IQueryBuilder::PARAM_INT));
            $q->where(...$where);
            $q->orderBy('id','ASC')->setMaxResults(max(1,min(500,$limit)));$r=$q->executeQuery();try{$ids=array_map('intval',array_column($r->fetchAllAssociative(),'id'));}finally{$r->closeCursor();}
            $cursor=$ids===[]?(int)$job['cursor_id']:max($ids);
            foreach($ids as $id){
                if($phase==='requests'){
                    $read=$this->db->getQueryBuilder();$read->select('folder_ids_json')->from('apc_recon_requests')->where($read->expr()->eq('id',$read->createNamedParameter($id,IQueryBuilder::PARAM_INT)),
                        $read->expr()->eq('user_id',$read->createNamedParameter((string)$job['user_id'])));$rr=$read->executeQuery();try{$json=$rr->fetchOne();}finally{$rr->closeCursor();}
                    $scopes=is_string($json)?(json_decode($json,true)?:[]):[];
                    if($folder===null||in_array($folder,array_map('intval',$scopes),true)){$d=$this->db->getQueryBuilder();$d->update('apc_recon_requests')
                        ->set('response_json',$d->createNamedParameter(null,IQueryBuilder::PARAM_NULL))->set('revoked',$d->createNamedParameter(true,IQueryBuilder::PARAM_BOOL))
                        ->where($d->expr()->eq('id',$d->createNamedParameter($id,IQueryBuilder::PARAM_INT)),$d->expr()->eq('user_id',$d->createNamedParameter((string)$job['user_id'])))->executeStatement();}
                }else{$d=$this->db->getQueryBuilder();$d->delete($table)->where($d->expr()->eq('id',$d->createNamedParameter($id,IQueryBuilder::PARAM_INT)),
                    $d->expr()->eq('user_id',$d->createNamedParameter((string)$job['user_id'])))->executeStatement();}
            }
            $done=count($ids)<$limit;
            if($done){
                $nextPhase=match($phase){'fingerprints'=>'links','links'=>'requests',default=>'done'};
                if($nextPhase!=='done'){
                    $u=$this->db->getQueryBuilder();$u->update('apc_recon_deletions')->set('phase',$u->createNamedParameter($nextPhase))
                        ->set('cursor_id',$u->createNamedParameter(0,IQueryBuilder::PARAM_INT))->set('lease_until',$u->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
                        ->set('updated_at',$u->createNamedParameter($now))->where($u->expr()->eq('deletion_id',$u->createNamedParameter((string)$job['deletion_id']))
                            ,$u->expr()->eq('lease_generation',$u->createNamedParameter((int)$job['lease_generation'],IQueryBuilder::PARAM_INT)))->executeStatement();
                    $this->db->commit();return true;
                }
                if($folder===null){
                    foreach(['apc_recon_fingerprints','apc_external_asset_links','apc_recon_scan_jobs'] as $table){$d=$this->db->getQueryBuilder();$d->delete($table)->where($d->expr()->eq('user_id',$d->createNamedParameter((string)$job['user_id'])))->executeStatement();}
                    $d=$this->db->getQueryBuilder();$d->delete('apc_reconciliation_folders')->where($d->expr()->eq('user_id',$d->createNamedParameter((string)$job['user_id'])))->executeStatement();
                    $a=$this->db->getQueryBuilder();$a->update('apc_reconciliation_users')->set('state',$a->createNamedParameter('active'))
                        ->set('updated_at',$a->createNamedParameter($now))->where($a->expr()->eq('user_id',$a->createNamedParameter((string)$job['user_id'])))->executeStatement();
                }else{
                    foreach(['apc_recon_scan_jobs'] as $table){$d=$this->db->getQueryBuilder();$d->delete($table)->where($d->expr()->eq('user_id',$d->createNamedParameter((string)$job['user_id'])),
                        $d->expr()->eq('folder_id',$d->createNamedParameter($folder,IQueryBuilder::PARAM_INT)))->executeStatement();}
                    $a=$this->db->getQueryBuilder();$a->update('apc_reconciliation_folders')->set('state',$a->createNamedParameter('active'))
                        ->set('coverage_state',$a->createNamedParameter('never'))->set('active_deletion_id',$a->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
                        ->set('active_scan_id',$a->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
                        ->where($a->expr()->eq('user_id',$a->createNamedParameter((string)$job['user_id'])),
                            $a->expr()->eq('folder_id',$a->createNamedParameter($folder,IQueryBuilder::PARAM_INT)),
                            $a->expr()->eq('scan_generation',$a->createNamedParameter((int)$job['folder_generation'],IQueryBuilder::PARAM_INT)))->executeStatement();
                }
                $f=$this->db->getQueryBuilder();$f->update('apc_recon_deletions')->set('state',$f->createNamedParameter('completed'))
                    ->set('active_key',$f->createNamedParameter(null,IQueryBuilder::PARAM_NULL))->set('lease_until',$f->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
                    ->set('updated_at',$f->createNamedParameter($now))->set('completed_at',$f->createNamedParameter($now))
                    ->where($f->expr()->eq('deletion_id',$f->createNamedParameter((string)$job['deletion_id'])),
                        $f->expr()->eq('lease_generation',$f->createNamedParameter((int)$job['lease_generation'],IQueryBuilder::PARAM_INT)))->executeStatement();
            }else{
                $u=$this->db->getQueryBuilder();$u->update('apc_recon_deletions')->set('cursor_id',$u->createNamedParameter($cursor,IQueryBuilder::PARAM_INT))
                    ->set('lease_until',$u->createNamedParameter(null,IQueryBuilder::PARAM_NULL))->set('updated_at',$u->createNamedParameter($now))
                    ->where($u->expr()->eq('deletion_id',$u->createNamedParameter((string)$job['deletion_id'])))->executeStatement();
            }
            $this->db->commit();return true;
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    private function terminalizeScans(string $user,?int $folder,string $now): void {
        $q=$this->db->getQueryBuilder();$q->update('apc_recon_scan_jobs')->set('state',$q->createNamedParameter('incomplete'))
            ->set('active_key',$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL))->set('lease_until',$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
            ->set('completed_at',$q->createNamedParameter($now))->set('error_code',$q->createNamedParameter('deletion_requested'));
        $where=[$q->expr()->eq('user_id',$q->createNamedParameter($user))];
        if($folder!==null)$where[]=$q->expr()->eq('folder_id',$q->createNamedParameter($folder,IQueryBuilder::PARAM_INT));
        $where[]=$q->expr()->orX($q->expr()->eq('state',$q->createNamedParameter('queued')),$q->expr()->eq('state',$q->createNamedParameter('running')));
        $q->where(...$where);
        $q->executeStatement();
    }
    private function getById(string $id): ?array {$q=$this->db->getQueryBuilder();$q->select('*')->from('apc_recon_deletions')->where($q->expr()->eq('deletion_id',$q->createNamedParameter($id)));return $this->fetch($q);}
    private function fetch(object $q): ?array {$r=$q->executeQuery();try{return $r->fetch()?:null;}finally{$r->closeCursor();}}
}
