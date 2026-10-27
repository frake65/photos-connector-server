<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Durable fingerprint scans. Every page and its cursor share one fenced transaction. */
final class ReconciliationScanRepository {
    public function __construct(private IDBConnection $db) {}

    public function ensureAccount(string $user,string $now): array {
        $row=$this->account($user); if($row!==null)return $row;
        $q=$this->db->getQueryBuilder();
        try{$q->insert('apc_reconciliation_users')->values(['user_id'=>$q->createNamedParameter($user),
            'generation'=>$q->createNamedParameter(0,IQueryBuilder::PARAM_INT),
            'state'=>$q->createNamedParameter('active'),'updated_at'=>$q->createNamedParameter($now)])->executeStatement();}
        catch(\Throwable){$row=$this->account($user);if($row!==null)return $row;throw new \RuntimeException('reconciliation_account_create_failed');}
        return $this->account($user)??throw new \RuntimeException('reconciliation_account_missing');
    }

    public function account(string $user): ?array {return $this->one('apc_reconciliation_users','user_id',$user);}
    public function folder(string $user,int $folderId): ?array {
        $q=$this->db->getQueryBuilder();$q->select('*')->from('apc_reconciliation_folders')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('folder_id',$q->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)));
        return $this->fetch($q);
    }
    public function scan(string $user,string $id): ?array {
        $q=$this->db->getQueryBuilder();$q->select('*')->from('apc_recon_scan_jobs')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('scan_id',$q->createNamedParameter($id)));
        return $this->fetch($q);
    }
    public function activeScan(string $user,int $folderId): ?array {
        $q=$this->db->getQueryBuilder();$q->select('*')->from('apc_recon_scan_jobs')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('folder_id',$q->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)),
            $q->expr()->eq('active_key',$q->createNamedParameter(self::activeKey($user,$folderId))));
        return $this->fetch($q);
    }
    public function byRequestKey(string $user,string $key): ?array {
        $q=$this->db->getQueryBuilder();$q->select('*')->from('apc_recon_scan_jobs')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('request_key',$q->createNamedParameter($key)));
        return $this->fetch($q);
    }
    public static function activeKey(string $user,int $folderId): string{return hash('sha256',$user."\0".$folderId);}

    public function create(string $id,string $user,int $folderId,int $accountGeneration,int $folderGeneration,
        string $etag,array $limits,string $now,?string $requestKey): void {
        $this->db->beginTransaction();
        try {
        $scope=$this->db->getQueryBuilder();$locked=$scope->update('apc_reconciliation_folders')
            ->set('coverage_state',$scope->createNamedParameter('queued'))
            ->set('active_scan_id',$scope->createNamedParameter($id))
            ->where($scope->expr()->eq('user_id',$scope->createNamedParameter($user)),
                $scope->expr()->eq('folder_id',$scope->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)),
                $scope->expr()->eq('scan_generation',$scope->createNamedParameter($folderGeneration,IQueryBuilder::PARAM_INT)),
                $scope->expr()->eq('state',$scope->createNamedParameter('active')))->executeStatement();
        $account=$this->db->getQueryBuilder();$accountLocked=$account->update('apc_reconciliation_users')
            ->set('updated_at',$account->createNamedParameter($now))
            ->where($account->expr()->eq('user_id',$account->createNamedParameter($user)),
                $account->expr()->eq('generation',$account->createNamedParameter($accountGeneration,IQueryBuilder::PARAM_INT)),
                $account->expr()->eq('state',$account->createNamedParameter('active')))->executeStatement();
        if($locked!==1||$accountLocked!==1){$this->db->rollBack();throw new \RuntimeException('scan_scope_fenced');}
        $q=$this->db->getQueryBuilder();$q->insert('apc_recon_scan_jobs')->values([
            'scan_id'=>$q->createNamedParameter($id),'user_id'=>$q->createNamedParameter($user),
            'folder_id'=>$q->createNamedParameter($folderId,IQueryBuilder::PARAM_INT),
            'account_generation'=>$q->createNamedParameter($accountGeneration,IQueryBuilder::PARAM_INT),
            'folder_generation'=>$q->createNamedParameter($folderGeneration,IQueryBuilder::PARAM_INT),
            'active_key'=>$q->createNamedParameter(self::activeKey($user,$folderId)),
            'request_key'=>$q->createNamedParameter($requestKey,$requestKey===null?IQueryBuilder::PARAM_NULL:IQueryBuilder::PARAM_STR),
            'state'=>$q->createNamedParameter('queued'),'offset_value'=>$q->createNamedParameter(0,IQueryBuilder::PARAM_INT),
            'folder_etag'=>$q->createNamedParameter($etag),'counters_json'=>$q->createNamedParameter(json_encode(self::emptyCounters(),JSON_THROW_ON_ERROR)),
            'batch_size'=>$q->createNamedParameter($limits['batchSize'],IQueryBuilder::PARAM_INT),
            'max_files'=>$q->createNamedParameter($limits['maxFiles'],IQueryBuilder::PARAM_INT),
            'max_bytes'=>$q->createNamedParameter($limits['maxBytes'],IQueryBuilder::PARAM_INT),
            'max_file_bytes'=>$q->createNamedParameter($limits['maxFileBytes'],IQueryBuilder::PARAM_INT),
            'max_seconds'=>$q->createNamedParameter($limits['maxSeconds'],IQueryBuilder::PARAM_INT),
            'created_at'=>$q->createNamedParameter($now),'updated_at'=>$q->createNamedParameter($now),
            'started_at'=>$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL),
            'completed_at'=>$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL),
            'lease_until'=>$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL),
            'lease_generation'=>$q->createNamedParameter(0,IQueryBuilder::PARAM_INT),
            'attempts'=>$q->createNamedParameter(0,IQueryBuilder::PARAM_INT),
            'error_code'=>$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL),
        ])->executeStatement();
        $this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    public function claim(string $id,string $now,string $leaseUntil): ?array {
        $row=$this->byId($id);if($row===null||!in_array($row['state'],['queued','running'],true))return null;
        if($row['state']==='running'&&(string)($row['lease_until']??'')>$now)return null;
        $q=$this->db->getQueryBuilder();$changed=$q->update('apc_recon_scan_jobs')
            ->set('state',$q->createNamedParameter('running'))->set('lease_until',$q->createNamedParameter($leaseUntil))
            ->set('lease_generation',$q->createNamedParameter((int)$row['lease_generation']+1,IQueryBuilder::PARAM_INT))
            ->set('attempts',$q->createNamedParameter((int)$row['attempts']+1,IQueryBuilder::PARAM_INT))
            ->set('started_at',$q->createNamedParameter($row['started_at']?:$now))
            ->set('updated_at',$q->createNamedParameter($now))
            ->where($q->expr()->eq('scan_id',$q->createNamedParameter($id)),
                $q->expr()->eq('state',$q->createNamedParameter((string)$row['state'])),
                $q->expr()->eq('lease_generation',$q->createNamedParameter((int)$row['lease_generation'],IQueryBuilder::PARAM_INT)));
        return $changed->executeStatement()===1?$this->byId($id):null;
    }

    /** @return bool false means the lease or scope generation was fenced out. */
    public function savePage(array $job,array $fingerprints,int $nextOffset,array $counters,string $state,
        ?string $errorCode,string $now): bool {
        $this->db->beginTransaction();
        try {
            $fence=$this->db->getQueryBuilder();$changed=$fence->update('apc_recon_scan_jobs')
                ->set('lease_until',$fence->createNamedParameter(gmdate('Y-m-d\\TH:i:s\\Z',time()+900)))
                ->where($fence->expr()->eq('scan_id',$fence->createNamedParameter((string)$job['scan_id'])),
                    $fence->expr()->eq('user_id',$fence->createNamedParameter((string)$job['user_id'])),
                    $fence->expr()->eq('state',$fence->createNamedParameter('running')),
                    $fence->expr()->eq('lease_generation',$fence->createNamedParameter((int)$job['lease_generation'],IQueryBuilder::PARAM_INT)),
                    $fence->expr()->gt('lease_until',$fence->createNamedParameter($now)))->executeStatement();
            if($changed!==1){$this->db->rollBack();return false;}
            $account=$this->db->getQueryBuilder();$accountChanged=$account->update('apc_reconciliation_users')
                ->set('updated_at',$account->createNamedParameter($now))
                ->where($account->expr()->eq('user_id',$account->createNamedParameter((string)$job['user_id'])),
                    $account->expr()->eq('generation',$account->createNamedParameter((int)$job['account_generation'],IQueryBuilder::PARAM_INT)),
                    $account->expr()->eq('state',$account->createNamedParameter('active')))->executeStatement();
            $scope=$this->db->getQueryBuilder();$scopeChanged=$scope->update('apc_reconciliation_folders')
                ->set('coverage_state',$scope->createNamedParameter('running'))
                ->where($scope->expr()->eq('user_id',$scope->createNamedParameter((string)$job['user_id'])),
                    $scope->expr()->eq('folder_id',$scope->createNamedParameter((int)$job['folder_id'],IQueryBuilder::PARAM_INT)),
                    $scope->expr()->eq('scan_generation',$scope->createNamedParameter((int)$job['folder_generation'],IQueryBuilder::PARAM_INT)),
                    $scope->expr()->eq('state',$scope->createNamedParameter('active')))->executeStatement();
            if($accountChanged!==1||$scopeChanged!==1){$this->db->rollBack();return false;}
            foreach($fingerprints as $fp)$this->upsertFingerprint($fp);
            $terminal=in_array($state,['completed','incomplete','failed'],true);
            $q=$this->db->getQueryBuilder();$q->update('apc_recon_scan_jobs')
                ->set('offset_value',$q->createNamedParameter($nextOffset,IQueryBuilder::PARAM_INT))
                ->set('counters_json',$q->createNamedParameter(json_encode($counters,JSON_THROW_ON_ERROR)))
                ->set('state',$q->createNamedParameter($state))
                ->set('updated_at',$q->createNamedParameter($now))
                ->set('completed_at',$q->createNamedParameter($terminal?$now:null,$terminal?IQueryBuilder::PARAM_STR:IQueryBuilder::PARAM_NULL))
                ->set('active_key',$q->createNamedParameter($terminal?null:self::activeKey((string)$job['user_id'],(int)$job['folder_id']),$terminal?IQueryBuilder::PARAM_NULL:IQueryBuilder::PARAM_STR))
                ->set('lease_until',$q->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
                ->set('error_code',$q->createNamedParameter($errorCode,$errorCode===null?IQueryBuilder::PARAM_NULL:IQueryBuilder::PARAM_STR))
                ->where($q->expr()->eq('scan_id',$q->createNamedParameter((string)$job['scan_id'])),
                    $q->expr()->eq('lease_generation',$q->createNamedParameter((int)$job['lease_generation'],IQueryBuilder::PARAM_INT)))->executeStatement();
            $folder=$this->db->getQueryBuilder();$folder->update('apc_reconciliation_folders')
                ->set('coverage_state',$folder->createNamedParameter(match($state){'completed'=>'complete','incomplete'=>'incomplete','failed'=>'failed',default=>'running'}))
                ->set('active_scan_id',$folder->createNamedParameter($terminal?null:(string)$job['scan_id'],$terminal?IQueryBuilder::PARAM_NULL:IQueryBuilder::PARAM_STR));
            if($state==='completed')$folder->set('last_complete_scan_at',$folder->createNamedParameter($now));
            $folder->where($folder->expr()->eq('user_id',$folder->createNamedParameter((string)$job['user_id'])),
                $folder->expr()->eq('folder_id',$folder->createNamedParameter((int)$job['folder_id'],IQueryBuilder::PARAM_INT)),
                $folder->expr()->eq('scan_generation',$folder->createNamedParameter((int)$job['folder_generation'],IQueryBuilder::PARAM_INT)),
                $folder->expr()->eq('state',$folder->createNamedParameter('active')));
            $folder->executeStatement();
            $this->db->commit();return true;
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    /** Atomically discard partial hashes and reset the cursor after folder ETag change. */
    public function restart(array $job,string $etag,array $counters,string $now): bool {
        $this->db->beginTransaction();
        try{
            $lease=$this->db->getQueryBuilder();$changed=$lease->update('apc_recon_scan_jobs')
                ->set('state',$lease->createNamedParameter('queued'))->set('offset_value',$lease->createNamedParameter(0,IQueryBuilder::PARAM_INT))
                ->set('folder_etag',$lease->createNamedParameter($etag))->set('counters_json',$lease->createNamedParameter(json_encode($counters,JSON_THROW_ON_ERROR)))
                ->set('lease_until',$lease->createNamedParameter(null,IQueryBuilder::PARAM_NULL))->set('updated_at',$lease->createNamedParameter($now))
                ->where($lease->expr()->eq('scan_id',$lease->createNamedParameter((string)$job['scan_id'])),
                    $lease->expr()->eq('state',$lease->createNamedParameter('running')),
                    $lease->expr()->eq('lease_generation',$lease->createNamedParameter((int)$job['lease_generation'],IQueryBuilder::PARAM_INT)),
                    $lease->expr()->gt('lease_until',$lease->createNamedParameter($now)))->executeStatement();
            if($changed!==1){$this->db->rollBack();return false;}
            $account=$this->db->getQueryBuilder();$a=$account->update('apc_reconciliation_users')->set('updated_at',$account->createNamedParameter($now))
                ->where($account->expr()->eq('user_id',$account->createNamedParameter((string)$job['user_id'])),
                    $account->expr()->eq('generation',$account->createNamedParameter((int)$job['account_generation'],IQueryBuilder::PARAM_INT)),
                    $account->expr()->eq('state',$account->createNamedParameter('active')))->executeStatement();
            $scope=$this->db->getQueryBuilder();$s=$scope->update('apc_reconciliation_folders')->set('coverage_state',$scope->createNamedParameter('queued'))
                ->where($scope->expr()->eq('user_id',$scope->createNamedParameter((string)$job['user_id'])),
                    $scope->expr()->eq('folder_id',$scope->createNamedParameter((int)$job['folder_id'],IQueryBuilder::PARAM_INT)),
                    $scope->expr()->eq('scan_generation',$scope->createNamedParameter((int)$job['folder_generation'],IQueryBuilder::PARAM_INT)),
                    $scope->expr()->eq('state',$scope->createNamedParameter('active')))->executeStatement();
            if($a!==1||$s!==1){$this->db->rollBack();return false;}
            $del=$this->db->getQueryBuilder();$del->delete('apc_recon_fingerprints')->where($del->expr()->eq('user_id',$del->createNamedParameter((string)$job['user_id'])),
                $del->expr()->eq('folder_id',$del->createNamedParameter((int)$job['folder_id'],IQueryBuilder::PARAM_INT)),
                $del->expr()->eq('scan_id',$del->createNamedParameter((string)$job['scan_id'])))->executeStatement();
            $this->db->commit();return true;
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }

    public function recoverable(string $now,int $limit=100): array {
        $q=$this->db->getQueryBuilder();$q->select('scan_id')->from('apc_recon_scan_jobs')->where($q->expr()->orX(
            $q->expr()->eq('state',$q->createNamedParameter('queued')),
            $q->expr()->andX($q->expr()->eq('state',$q->createNamedParameter('running')),
                $q->expr()->lt('lease_until',$q->createNamedParameter($now)))))->orderBy('updated_at','ASC')->setMaxResults(max(1,min(100,$limit)));
        $r=$q->executeQuery();try{return array_column($r->fetchAllAssociative(),'scan_id');}finally{$r->closeCursor();}
    }
    public function discardScanFingerprints(string $scanId): void {$q=$this->db->getQueryBuilder();$q->delete('apc_recon_fingerprints')->where($q->expr()->eq('scan_id',$q->createNamedParameter($scanId)))->executeStatement();}

    private function upsertFingerprint(array $fp): void {
        $keys=['user_id'=>$fp['userId'],'folder_id'=>$fp['folderId'],'file_id'=>$fp['fileId']];
        $values=['sha256'=>$fp['sha256'],'bytes'=>$fp['bytes'],'mime_type'=>$fp['mimeType'],'mtime'=>$fp['mtime'],
            'etag'=>$fp['etag'],'scan_id'=>$fp['scanId'],'fingerprinted_at'=>$fp['fingerprintedAt']];
        $q=$this->db->getQueryBuilder();$q->update('apc_recon_fingerprints');
        foreach($values as $k=>$v)$q->set($k,$q->createNamedParameter($v,is_int($v)?IQueryBuilder::PARAM_INT:IQueryBuilder::PARAM_STR));
        $where=[];foreach($keys as $k=>$v)$where[]=$q->expr()->eq($k,$q->createNamedParameter($v,$k==='user_id'?IQueryBuilder::PARAM_STR:IQueryBuilder::PARAM_INT));
        if($q->where($q->expr()->andX(...$where))->executeStatement()>0)return;
        $s=$this->db->getQueryBuilder();$s->select('id')->from('apc_recon_fingerprints')->where($s->expr()->andX(
            $s->expr()->eq('user_id',$s->createNamedParameter($keys['user_id'])),
            $s->expr()->eq('folder_id',$s->createNamedParameter($keys['folder_id'],IQueryBuilder::PARAM_INT)),
            $s->expr()->eq('file_id',$s->createNamedParameter($keys['file_id'],IQueryBuilder::PARAM_INT))));
        $r=$s->executeQuery();try{if($r->fetchOne()!==false)return;}finally{$r->closeCursor();}
        $i=$this->db->getQueryBuilder();$i->insert('apc_recon_fingerprints')->values(array_map(
            fn($v)=>$i->createNamedParameter($v,is_int($v)?IQueryBuilder::PARAM_INT:IQueryBuilder::PARAM_STR),$keys+$values))->executeStatement();
    }
    private function byId(string $id): ?array{return $this->one('apc_recon_scan_jobs','scan_id',$id);}
    private function one(string $table,string $key,string $value): ?array {
        $q=$this->db->getQueryBuilder();$q->select('*')->from($table)->where($q->expr()->eq($key,$q->createNamedParameter($value)));return $this->fetch($q);
    }
    private function fetch(object $q): ?array {$r=$q->executeQuery();try{return $r->fetch()?:null;}finally{$r->closeCursor();}}
    public static function emptyCounters(): array{return ['filesSeen'=>0,'filesProcessed'=>0,'fingerprinted'=>0,'unsupported'=>0,'unreadable'=>0,'changed'=>0,'tooLarge'=>0,'bytesHashed'=>0,'pages'=>0,'etagRestarts'=>0,'incomplete'=>false];}
}
