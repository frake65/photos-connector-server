<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\BackgroundJob\ScanWorkerJob;
use OCA\ApplePhotosConnector\Db\ScanJobRepository;
use OCA\ApplePhotosConnector\Db\ScanProfileRepository;
use OCA\ApplePhotosConnector\Db\ScanResultRepository;
use OCA\ApplePhotosConnector\Db\ScanSeenRepository;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\Files\File;
use OCP\Files\IRootFolder;

/** Coordinates durable scans; each invocation handles one bounded inventory batch. */
final class ScanJobService {
    private const MAX_ATTEMPTS = 8;
    private const BATCH_SIZE = 25;

    public function __construct(private ScanJobRepository $jobs, private ScanProfileService $profiles,
        private ScanResultRepository $results, private ScanSeenRepository $seen,
        private ExternalFileInventoryService $inventory, private AssetConsistencyService $consistency,
        private ExifCandidateMetadata $exif, private IRootFolder $root, private IJobList $jobList, private IDBConnection $db) {}

    public function start(string $user,int $profileId): array {
        $profile=$this->profiles->get($user,$profileId);
        if($profile===null) throw new \OutOfBoundsException('profile_not_found');
        if(count($this->jobs->listActive($user))>=3) throw new \DomainException('active_scan_limit');
        // Validate current access before snapshotting the profile.
        $resolved=$this->profiles->resolveFolders($user,$profile['folderIds']);
        if(count($resolved)!==count($profile['folderIds'])) throw new \DomainException('folder_unavailable');
        $id=self::uuid(); $now=self::now();
        $snapshot=['folderIds'=>$profile['folderIds'],'includeSubfolders'=>$profile['includeSubfolders'],'methods'=>$profile['methods']];
        $this->jobs->create($id,$user,$profileId,$snapshot,$now);
        $this->queue($id);
        return $this->present($this->jobs->get($user,$id));
    }

    public function get(string $user,string $id): ?array { $row=$this->jobs->get($user,$id); return $row?$this->present($row):null; }
    public function active(string $user): array { return array_map(fn(array $r):array=>$this->present($r),$this->jobs->listActive($user)); }

    public function cancel(string $user,string $id): ?array {
        $row=$this->jobs->requestCancel($user,$id,self::now());
        if($row!==null&&in_array($row['state'],['queued','running'],true)) $this->queue($id);
        return $row?$this->present($row):null;
    }

    public function resume(string $user,string $id): ?array {
        if(count($this->jobs->listActive($user))>=3) throw new \DomainException('active_scan_limit');
        $row=$this->jobs->resume($user,$id,self::now());
        if($row!==null) $this->queue($id);
        return $row?$this->present($row):null;
    }

    public function results(string $user,string $id,?int $afterId,int $limit,?string $category): array {
        $job=$this->jobs->get($user,$id); if($job===null) throw new \OutOfBoundsException('scan_not_found');
        if($category!==null&&!in_array($category,['exact','exif'],true)) throw new \InvalidArgumentException('invalid_category');
        $rows=$this->results->page($user,$id,$afterId,max(1,min(100,$limit)),$category);
        $userFolder=$this->root->getUserFolder($user); $items=[];
        foreach($rows as $row) {
            $ids=json_decode((string)$row['file_ids_json'],true); if(!is_array($ids)) continue;
            $files=[];
            $features=json_decode((string)$row['features_json'],true) ?: [];
            if($row['category']==='exact') {
                $sha=$features['sha256']??null; $bytes=$features['bytes']??null;
                if(!is_string($sha)||!preg_match('/^[0-9a-f]{64}$/D',$sha)||!is_numeric($bytes))continue;
                $live=$this->inventory->findSha256Candidates($user,(int)$bytes,$sha,101,true);
                $liveIds=array_map(static fn(array $item):int=>(int)$item['file_id'],$live);
                $ids=array_values(array_intersect(array_map('intval',$ids),$liveIds));
            }
            $filesTruncated=count($ids)>100;
            foreach(array_slice($ids,0,100) as $fileId) {
                try { $nodes=$userFolder->getById((int)$fileId); $nodes=is_array($nodes)?$nodes:($nodes===null?[]:[$nodes]); }
                catch(\Throwable) { continue; }
                $paths=[]; $name=null; $size=null;
                foreach($nodes as $node) if($node instanceof File) {
                    try { if(!$node->isReadable()) continue;
                        if($row['category']==='exif'&&method_exists($node,'getMetadata')) {
                            $current=$this->exif->normalize($node->getMetadata()); if(!is_array($current))continue;
                            foreach($features as $field=>$value) if(!array_key_exists($field,$current)||(string)$current[$field] !== (string)$value)continue 2;
                        } elseif($row['category']==='exif') { continue; }
                        $path=ExternalFileInventoryService::relativePathForProfile((string)$userFolder->getPath(),(string)$node->getPath());
                        if(!in_array($path,$paths,true))$paths[]=$path;
                        $name??=(string)$node->getName(); $size??=(int)$node->getSize();
                    } catch(\Throwable) { continue; }
                }
                if($paths!==[])$files[]=['fileId'=>(int)$fileId,'paths'=>$paths,'name'=>$name,'size'=>$size];
            }
            if(count($files)<2) continue;
            $items[]=['id'=>(int)$row['id'],'category'=>(string)$row['category'],
                'label'=>$row['category']==='exact'?'sha256_match':'exif_candidate',
                'files'=>$files,'filesTruncated'=>$filesTruncated,'features'=>$features,'checkedAt'=>(string)$row['checked_at']];
        }
        return ['items'=>$items,'nextCursor'=>count($rows)==max(1,min(100,$limit))?(int)end($rows)['id']:null];
    }

    /** Called by the Nextcloud queued worker. */
    public function process(string $scanId): void {
        $now=self::now(); $claimed=$this->jobs->claim($scanId,$now,self::after(900));
        if($claimed===null) return;
        if((int)$claimed['attempts']>self::MAX_ATTEMPTS) { $this->finish($scanId,'failed','worker_attempt_limit'); return; }
        if((bool)$claimed['cancel_requested']) { $this->finish($scanId,'cancelled',null); return; }
        $snapshot=json_decode((string)$claimed['snapshot_json'],true); $cursor=json_decode((string)$claimed['cursor_json'],true);
        $counters=json_decode((string)$claimed['counters_json'],true) ?: ScanJobRepository::emptyCounters();
        if(!is_array($snapshot)||!is_array($cursor)) { $this->finish($scanId,'failed','invalid_scan_state'); return; }
        $user=(string)$claimed['user_id']; $folderIds=$snapshot['folderIds']??[]; $folderIndex=(int)($cursor['folderIndex']??0);
        try {
            $leaseUntil=(string)$claimed['lease_until']; $lastHeartbeat=time();
            $heartbeat=function()use($scanId,&$leaseUntil,&$lastHeartbeat):void {
                if(time()-$lastHeartbeat<60)return;
                $next=self::after(900);
                try{$renewed=$this->jobs->renewLease($scanId,$leaseUntil,$next,self::now());}
                catch(\Throwable){$renewed=false;}
                if(!$renewed)throw new ScanLeaseLost();
                $leaseUntil=$next; $lastHeartbeat=time();
            };
            if(in_array('consistency',$snapshot['methods']??[],true)&&!($cursor['consistencyDone']??false)) {
                $heartbeat();
                $page=$this->consistency->check($user,100,isset($cursor['consistencyAfter'])?(int)$cursor['consistencyAfter']:null);
                $heartbeat();
                foreach($page['counts'] as $key=>$value) $counters['consistency'][$key]+=(int)$value;
                $counters['consistencyChecked']+=(int)$page['checked'];
                foreach($page['results'] as $item) $cursor['consistencyAfter']=$item['assetId'];
                $cursor['consistencyDone']=$page['checked']<100;
                if(!$cursor['consistencyDone']) { $this->persistAndQueue($scanId,$cursor,$counters,(bool)$claimed['incomplete']); return; }
            } else { $cursor['consistencyDone']=true; }

            $scanMethods=$snapshot['methods']??[];
            $shouldIndex=in_array('sha256',$scanMethods,true)||in_array('exif',$scanMethods,true);
            if(!$shouldIndex) $folderIndex=count($folderIds);
            if($folderIndex>=count($folderIds)) { $this->finish($scanId,'completed',null,$cursor,$counters,(bool)$claimed['incomplete']); return; }
            $resolved=$this->profiles->resolveFolder($user,(int)$folderIds[$folderIndex]);
            if($resolved===null) {
                $counters['failed']++; $cursor['folderIndex']=$folderIndex+1; $cursor['cursor']=null; unset($cursor['folderPath']);
                $this->persistAndQueue($scanId,$cursor,$counters,true); return;
            }
            if(isset($cursor['folderPath'])&&$cursor['folderPath']!==$resolved['path'])$cursor['cursor']=null;
            $cursor['folderPath']=$resolved['path'];
            $pendingSeen=[]; $incomplete=(bool)$claimed['incomplete'];
            $scan=$this->inventory->scanBatch($user,$resolved['path'],$cursor['cursor']??null,self::BATCH_SIZE,
                (bool)($snapshot['includeSubfolders']??false),
                fn(int $fileId):bool=>$this->seen->has($scanId,$user,$fileId)||isset($pendingSeen[$fileId]),
                function(int $fileId)use(&$pendingSeen):void{$pendingSeen[$fileId]=true;},true,
                in_array('sha256',$scanMethods,true),in_array('exif',$scanMethods,true),$heartbeat);
            foreach($scan['files'] as $file) {
                if(in_array($file['status']??'', ['directoryUnavailable','directoryTooLarge','directoryQueueLimit'],true)) {
                    $counters['skipped']++; $incomplete=true; continue;
                }
                $counters['filesVisited']++;
            }
            foreach($scan['files'] as $file) {
                $heartbeat();
                if(in_array($file['status']??'', ['directoryUnavailable','directoryTooLarge','directoryQueueLimit'],true))continue;
                if(in_array($file['status']??'', ['indexed','hashDeferred'],true)) $counters['filesIndexed']++;
                elseif(($file['status']??'')==='duplicateVisibleSkipped') $counters['skipped']++;
                elseif(($file['status']??'')==='inaccessible'||($file['status']??'')==='changedDuringScan') { $counters['skipped']++; $incomplete=true; }
                elseif(($file['status']??'')==='failed') { $counters['failed']++; $incomplete=true; }
                if(($file['status']??'')==='hashDeferred') { $counters['hashDeferred']++; $incomplete=true; }
                if(($file['status']??'')!=='indexed'&&($file['status']??'')!=='hashDeferred') continue;
                $fileIds=[(int)$file['fileId']];
                if(in_array('sha256',$snapshot['methods']??[],true)&&is_string($file['sha256']??null)
                    &&preg_match('/^[0-9a-f]{64}$/D',$file['sha256'])) {
                    $matches=$this->inventory->findSha256Candidates($user,(int)$file['bytes'],$file['sha256'],101,true,$heartbeat);
                    if(count(array_unique(array_map('intval',array_column($matches,'file_id'))))>100)$incomplete=true;
                    foreach(array_slice($matches,0,100) as $match) $fileIds[]=(int)$match['file_id'];
                    $fileIds=array_values(array_unique($fileIds)); sort($fileIds);
                    if(count($fileIds)>1) {
                        $this->results->saveGroup($scanId,$user,'exact',$file['sha256'],$fileIds,['sha256'=>$file['sha256'],'bytes'=>(int)$file['bytes']],self::now());
                        $counters['exactDuplicateGroups']=$this->results->count($user,$scanId,'exact');
                    }
                }
                if(in_array('exif',$snapshot['methods']??[],true)&&is_array($file['exif']??null)) {
                    $exifSearch=$this->inventory->findExifCandidates($user,$file['exif'],20,true,$heartbeat);
                    if($exifSearch['truncated'])$incomplete=true;
                    foreach($exifSearch['matches'] as $candidate) {
                        $ids=array_values(array_unique([(int)$file['fileId'],(int)$candidate['file_id']])); sort($ids);
                        if(count($ids)<2) continue;
                        $group=hash('sha256',implode(':',$ids).':'.json_encode($candidate['features']));
                        $this->results->saveGroup($scanId,$user,'exif',$group,$ids,$candidate['features'],self::now());
                        $counters['possibleExifGroups']=$this->results->count($user,$scanId,'exif');
                    }
                }
            }
            if($scan['complete']) { $cursor['folderIndex']=$folderIndex+1; $cursor['cursor']=null; unset($cursor['folderPath']); }
            else { $cursor['cursor']=$scan['cursor']; }
            $counters['exactDuplicateGroups']=$this->results->count($user,$scanId,'exact');
            $counters['possibleExifGroups']=$this->results->count($user,$scanId,'exif');
            $heartbeat();
            $this->persistAndQueue($scanId,$cursor,$counters,$incomplete,array_keys($pendingSeen),$user);
        } catch(ScanLeaseLost) {
            return;
        } catch(\LengthException) {
            // Listing has already been materialized by Nextcloud; skip it and report an incomplete scan.
            $counters['skipped']++; $cursor['folderIndex']=$folderIndex+1; $cursor['cursor']=null;
            $this->persistAndQueue($scanId,$cursor,$counters,true);
        } catch(\Throwable) {
            $this->finish($scanId,'failed','scan_worker_failed', $cursor,$counters,(bool)$claimed['incomplete']);
        }
    }

    public function recoverExpired(): void {
        foreach($this->jobs->findExpired(self::now()) as $id) $this->queue((string)$id);
    }

    private function persistAndQueue(string $id,array $cursor,array $counters,bool $incomplete,array $seenIds=[],string $user=''): void {
        $now=self::now();
        $this->db->beginTransaction();
        try {
            if($user!==''&&$seenIds!==[])$this->seen->markMany($id,$user,$seenIds);
            $this->jobs->updateProgress($id,['state'=>'queued','updated_at'=>$now,'lease_until'=>null,
                'cursor_json'=>json_encode($cursor,JSON_THROW_ON_ERROR),'counters_json'=>json_encode($counters,JSON_THROW_ON_ERROR),
                'incomplete'=>$incomplete?1:0]);
            $this->db->commit();
        } catch(\Throwable $error) {
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
        $this->queue($id);
    }

    private function queue(string $id): void {
        $argument=['scanId'=>$id];
        if(!$this->jobList->has(ScanWorkerJob::class,$argument))$this->jobList->add(ScanWorkerJob::class,$argument);
    }

    private function finish(string $id,string $state,?string $errorCode,?array $cursor=null,?array $counters=null,bool $incomplete=false): void {
        $fields=['state'=>$state,'updated_at'=>self::now(),'completed_at'=>self::now(),'lease_until'=>null,'error_code'=>$errorCode,'incomplete'=>$incomplete?1:0];
        if($cursor!==null)$fields['cursor_json']=json_encode($cursor,JSON_THROW_ON_ERROR);
        if($counters!==null)$fields['counters_json']=json_encode($counters,JSON_THROW_ON_ERROR);
        $this->jobs->updateProgress($id,$fields);
    }

    private function present(array $row): array {
        return ['scanId'=>(string)$row['scan_id'],'profileId'=>(int)$row['profile_id'],'state'=>(string)$row['state'],
            'createdAt'=>(string)$row['created_at'],'updatedAt'=>(string)$row['updated_at'],'startedAt'=>$row['started_at'],'completedAt'=>$row['completed_at'],
            'counters'=>json_decode((string)$row['counters_json'],true)?:ScanJobRepository::emptyCounters(),
            'cancelRequested'=>(bool)$row['cancel_requested'],'incomplete'=>(bool)$row['incomplete'],'errorCode'=>$row['error_code']];
    }
    private static function now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
    private static function after(int $seconds): string { return gmdate('Y-m-d\TH:i:s\Z',time()+$seconds); }
    private static function uuid(): string { $b=random_bytes(16); $b[6]=chr((ord($b[6])&0x0f)|0x40);$b[8]=chr((ord($b[8])&0x3f)|0x80);$h=bin2hex($b);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20); }
}
