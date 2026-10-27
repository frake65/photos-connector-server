<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\BackgroundJob\ReconciliationScanWorkerJob;
use OCA\ApplePhotosConnector\Db\ReconciliationFolderRepository;
use OCA\ApplePhotosConnector\Db\ReconciliationScanRepository;
use OCP\BackgroundJob\IJobList;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

/** Explicitly selected, user-scoped, resumable fingerprint indexing. */
final class ReconciliationScanService {
    private const MIN_BATCH=2,MAX_BATCH=25,MAX_FILES=50000,MAX_BYTES=107374182400,
        MAX_FILE_BYTES=10737418240,MAX_SECONDS=60,LEASE_SECONDS=900,MAX_ATTEMPTS=8,MAX_ETAG_RESTARTS=3;
    private const MIME=['image/jpeg','image/png','image/heic','image/heif','image/gif','image/tiff','image/webp','image/bmp',
        'video/quicktime','video/mp4','video/x-m4v','video/mpeg','video/3gpp','video/3gpp2','video/x-msvideo','video/x-matroska'];

    public function __construct(private ReconciliationScanRepository $jobs,private ReconciliationFolderRepository $selected,
        private IRootFolder $root,private IJobList $jobList,private CatalogFileFingerprint $hasher) {}

    public function start(string $user,int $folderId,array $requested=[],?string $requestKey=null): array {
        if($user===''||$folderId<1)throw new \InvalidArgumentException('invalid_folder');
        if(!$this->selected->contains($user,$folderId))throw new \DomainException('folder_not_selected');
        $folder=$this->resolveFolder($user,$folderId);if($folder===null)throw new \DomainException('folder_unavailable');
        $limits=['batchSize'=>$this->clamp($requested['batchSize']??25,self::MIN_BATCH,self::MAX_BATCH),
            'maxFiles'=>$this->clamp($requested['maxFiles']??5000,1,self::MAX_FILES),
            'maxBytes'=>$this->clamp($requested['maxBytes']??10737418240,1,self::MAX_BYTES),
            'maxFileBytes'=>$this->clamp($requested['maxFileBytes']??1073741824,1,self::MAX_FILE_BYTES),
            'maxSeconds'=>$this->clamp($requested['maxSeconds']??30,1,self::MAX_SECONDS)];
        if($requestKey!==null){
            if(!preg_match('/^[A-Za-z0-9._:-]{16,128}$/D',$requestKey))throw new \InvalidArgumentException('invalid_idempotency_key');
            $prior=$this->jobs->byRequestKey($user,$requestKey);
            if($prior!==null){
                if((int)$prior['folder_id']!==$folderId||
                    (int)$prior['batch_size']!==$limits['batchSize']||(int)$prior['max_files']!==$limits['maxFiles']||
                    (int)$prior['max_bytes']!==$limits['maxBytes']||(int)$prior['max_file_bytes']!==$limits['maxFileBytes']||
                    (int)$prior['max_seconds']!==$limits['maxSeconds'])throw new \DomainException('idempotency_conflict');
                return $this->present($prior);
            }
        }
        $account=$this->jobs->ensureAccount($user,self::now());
        if($account['state']!=='active')throw new \DomainException('reconciliation_deletion_in_progress');
        $existing=$this->jobs->activeScan($user,$folderId);if($existing!==null){$this->queue((string)$existing['scan_id']);return $this->present($existing);}
        $scope=$this->jobs->folder($user,$folderId);
        if($scope===null||$scope['state']!=='active')throw new \DomainException('reconciliation_deletion_in_progress');
        $id=self::uuid();$now=self::now();
        try{$this->jobs->create($id,$user,$folderId,(int)$account['generation'],(int)$scope['scan_generation'],(string)$folder->getEtag(),$limits,$now,$requestKey);}
        catch(\Throwable $e){$existing=$this->jobs->activeScan($user,$folderId);if($existing!==null){$this->queue((string)$existing['scan_id']);return $this->present($existing);}throw $e;}
        $this->queue($id);return $this->get($user,$id)??throw new \RuntimeException('scan_job_missing');
    }
    public function get(string $user,string $id): ?array {$row=$this->jobs->scan($user,$id);return $row===null?null:$this->present($row);}

    /** One bounded search page per invocation; a crash replays the page idempotently. */
    public function process(string $id): void {
        $now=self::now();$job=$this->jobs->claim($id,$now,self::after(self::LEASE_SECONDS));if($job===null)return;
        $counters=json_decode((string)$job['counters_json'],true)?:ReconciliationScanRepository::emptyCounters();
        if((int)$job['attempts']>self::MAX_ATTEMPTS){$counters['incomplete']=true;$this->save($job,[],(int)$job['offset_value'],$counters,'failed','worker_attempt_limit');return;}
        try{
            $folder=$this->resolveFolder((string)$job['user_id'],(int)$job['folder_id']);
            if($folder===null){$counters['incomplete']=true;$this->save($job,[],(int)$job['offset_value'],$counters,'failed','folder_unavailable');return;}
            $etag=(string)$folder->getEtag();
            if($etag!==(string)$job['folder_etag']){$this->restart($job,$etag);return;}
            $limit=max(self::MIN_BATCH,min(self::MAX_BATCH,(int)$job['batch_size']));$offset=(int)$job['offset_value'];
            $nodes=$folder->search(new CatalogSearchQuery($limit,$offset));if(!is_array($nodes))throw new \UnexpectedValueException('search_page_invalid');
            $fps=[];$counters['pages']++;$counters['filesSeen']+=count($nodes);$stop=false;
            foreach($nodes as $node){
                if(!$node instanceof File)continue;
                if((int)$counters['filesProcessed'] >= (int)$job['max_files'] || (int)$counters['bytesHashed'] >= (int)$job['max_bytes']){
                    $counters['incomplete']=true;$stop=true;break;
                }
                $counters['filesProcessed']++;
                try{
                    if(!$node->isReadable()||!$folder->isSubNode($node)){$counters['unreadable']++;$counters['incomplete']=true;continue;}
                    $mime=strtolower((string)$node->getMimeType());
                    if(!in_array($mime,self::MIME,true)){$counters['unsupported']++;$counters['incomplete']=true;continue;}
                    $size=(int)$node->getSize();$remaining=max(1,(int)$job['max_bytes']-(int)$counters['bytesHashed']);
                    $cap=min((int)$job['max_file_bytes'],$remaining);
                    if($size>$cap){$counters['tooLarge']++;$counters['incomplete']=true;continue;}
                    $result=$this->hasher->hash($folder,$node,$cap,min((int)$job['max_seconds'],30));
                    if($result['status']!=='complete'){
                        $counter=match($result['status']){'too_large'=>'tooLarge','changed'=>'changed',default=>'unreadable'};
                        $counters[$counter]++;$counters['incomplete']=true;continue;
                    }
                    $counters['fingerprinted']++;$counters['bytesHashed']+=(int)$result['bytes'];
                    $fps[]=['userId'=>(string)$job['user_id'],'folderId'=>(int)$job['folder_id'],'fileId'=>(int)$node->getId(),
                        'sha256'=>(string)$result['sha256'],'bytes'=>(int)$result['bytes'],'mimeType'=>(string)$node->getMimeType(),
                        'mtime'=>(int)$node->getMTime(),'etag'=>(string)$result['etag'],'scanId'=>(string)$job['scan_id'],
                        'fingerprintedAt'=>self::now()];
                }catch(\Throwable){$counters['unreadable']++;$counters['incomplete']=true;}
            }
            if((string)$folder->getEtag()!==(string)$job['folder_etag']){$this->restart($job,(string)$folder->getEtag());return;}
            $next=$offset+($nodes===[]?0:$limit);
            $terminal=$nodes===[]||$stop;
            $state=$terminal?(!empty($counters['incomplete'])?'incomplete':'completed'):'queued';
            if($this->save($job,$fps,$next,$counters,$state,$stop?'scan_limit_reached':null)&&!$terminal)$this->queue($id);
        }catch(\Throwable){$counters['incomplete']=true;$this->save($job,[],(int)$job['offset_value'],$counters,'failed','fingerprint_scan_failed');}
    }
    public function recover(): void {foreach($this->jobs->recoverable(self::now()) as $id)$this->queue((string)$id);}

    private function save(array $job,array $fps,int $offset,array $counters,string $state,?string $error): bool {
        return $this->jobs->savePage($job,$fps,$offset,$counters,$state,$error,self::now());
    }
    private function restart(array $job,string $etag): void {
        // ETag changes invalidate this scan's partial fingerprints; old historical rows are retained.
        $c=ReconciliationScanRepository::emptyCounters();$c['etagRestarts']=(int)(json_decode((string)$job['counters_json'],true)['etagRestarts']??0)+1;
        if($c['etagRestarts']>self::MAX_ETAG_RESTARTS){$c['incomplete']=true;$this->save($job,[],(int)$job['offset_value'],$c,'incomplete','folder_changed_too_often');return;}
        if($this->jobs->restart($job,$etag,$c,self::now()))$this->queue((string)$job['scan_id']);
    }
    private function resolveFolder(string $user,int $id): ?Folder {
        try{$nodes=$this->root->getUserFolder($user)->getById($id);}catch(\Throwable){return null;}
        if(!is_array($nodes))$nodes=$nodes===null?[]:[$nodes];foreach($nodes as $node){if($node instanceof Folder){try{
            $owner=$node->getOwner();if($node->isReadable()&&$owner!==null&&$owner->getUID()===$user)return $node;
        }catch(\Throwable){}}}return null;
    }
    private function queue(string $id): void {$arg=['scanId'=>$id];if(!$this->jobList->has(ReconciliationScanWorkerJob::class,$arg))$this->jobList->add(ReconciliationScanWorkerJob::class,$arg);}
    private function present(array $r): array {return ['scanId'=>(string)$r['scan_id'],'folderId'=>(int)$r['folder_id'],'state'=>(string)$r['state'],
        'offset'=>(int)$r['offset_value'],'createdAt'=>(string)$r['created_at'],'updatedAt'=>(string)$r['updated_at'],
        'startedAt'=>$r['started_at'],'completedAt'=>$r['completed_at'],'counters'=>json_decode((string)$r['counters_json'],true)?:[],
        'errorCode'=>$r['error_code'],'coverage'=>match((string)$r['state']){'completed'=>'complete','incomplete'=>'incomplete','failed'=>'failed',default=>'in_progress'}];}
    private function clamp(mixed $value,int $min,int $max): int {if(!is_int($value)&&!(is_string($value)&&preg_match('/^[0-9]+$/D',$value)))throw new \InvalidArgumentException('invalid_scan_limit');return max($min,min($max,(int)$value));}
    private static function now(): string{return gmdate('Y-m-d\TH:i:s\Z');}
    private static function after(int $s): string{return gmdate('Y-m-d\TH:i:s\Z',time()+$s);}
    private static function uuid(): string{$b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);$h=bin2hex($b);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);}
}
