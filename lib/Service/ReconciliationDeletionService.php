<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\BackgroundJob\ReconciliationDeletionWorkerJob;
use OCA\ApplePhotosConnector\Db\ReconciliationDeletionRepository;
use OCA\ApplePhotosConnector\Db\ReconciliationFolderRepository;
use OCA\ApplePhotosConnector\Db\ReconciliationScanRepository;
use OCP\BackgroundJob\IJobList;

/** User-requested, resumable removal of fingerprinting data only. */
final class ReconciliationDeletionService {
    public function __construct(private ReconciliationDeletionRepository $deletions,
        private ReconciliationScanRepository $scans,private ReconciliationFolderRepository $folders,
        private IJobList $jobList) {}

    public function start(string $user,?int $folder,string $idempotencyKey): array {
        if($user===''||!preg_match('/^[A-Za-z0-9._:-]{16,128}$/D',$idempotencyKey))throw new \InvalidArgumentException('invalid_idempotency_key');
        $scope=$folder===null?'all':'folder:'.$folder;$hash=hash('sha256',$scope);
        $existing=$this->deletions->byKey($user,$idempotencyKey);
        if($existing!==null){if(!hash_equals((string)$existing['request_hash'],$hash))throw new \DomainException('idempotency_conflict');return $this->present($existing);}
        if($folder!==null){$f=$this->scans->folder($user,$folder);if($f===null||!$this->folders->contains($user,$folder))throw new \DomainException('folder_unavailable');
            if($f['state']!=='active')throw new \DomainException('deletion_in_progress');}
        $account=$this->scans->ensureAccount($user,self::now());if($account['state']!=='active')throw new \DomainException('deletion_in_progress');
        $active=$this->deletions->active($user,$folder);if($active!==null){$this->queue((string)$active['deletion_id']);return $this->present($active);}
        $f=$folder===null?null:$this->scans->folder($user,$folder);$id=self::uuid();
        try{$this->deletions->request($id,$user,$folder,$idempotencyKey,$hash,(int)$account['generation'],
            $f===null?null:(int)$f['scan_generation'],self::now());}
        catch(\Throwable $e){
            $existing=$this->deletions->byKey($user,$idempotencyKey);
            if($existing!==null){if(!hash_equals((string)$existing['request_hash'],$hash))throw new \DomainException('idempotency_conflict');return $this->present($existing);}
            $active=$this->deletions->active($user,$folder);if($active!==null){$this->queue((string)$active['deletion_id']);return $this->present($active);}
            throw $e;
        }
        $this->queue($id);return $this->get($user,$id)??throw new \RuntimeException('deletion_job_missing');
    }
    public function get(string $user,string $id): ?array {$r=$this->deletions->get($user,$id);return $r===null?null:$this->present($r);}
    public function process(string $id): void {$j=$this->deletions->claim($id,self::now(),self::after(900));if($j===null)return;
        $this->deletions->deleteBatch($j,100,self::now());$again=$this->deletions->get((string)$j['user_id'],$id);
        if($again!==null&&in_array($again['state'],['queued','running'],true))$this->queue($id);
    }
    public function recover(): void {foreach($this->deletions->recoverable(self::now()) as $id)$this->queue((string)$id);}
    private function queue(string $id): void {$a=['deletionId'=>$id];if(!$this->jobList->has(ReconciliationDeletionWorkerJob::class,$a))$this->jobList->add(ReconciliationDeletionWorkerJob::class,$a);}
    private function present(array $r): array{return ['deletionId'=>(string)$r['deletion_id'],'scope'=>$r['scope_folder_id']===null?['type'=>'all']:['type'=>'folder','folderId'=>(int)$r['scope_folder_id']],
        'state'=>(string)$r['state'],'cursor'=>(int)$r['cursor_id'],'createdAt'=>(string)$r['created_at'],'updatedAt'=>(string)$r['updated_at'],
        'completedAt'=>$r['completed_at'],'errorCode'=>$r['error_code'],'confirmed'=>$r['state']==='completed'];}
    private static function now(): string{return gmdate('Y-m-d\TH:i:s\Z');}
    private static function after(int $s): string{return gmdate('Y-m-d\TH:i:s\Z',time()+$s);}
    private static function uuid(): string{$b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);$h=bin2hex($b);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);}
}
