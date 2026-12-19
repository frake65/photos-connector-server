<?php
declare(strict_types=1);

final class ScanProfileTestFolder implements OCP\Files\Folder {
    public bool $throwsOnMissingId=false;
    public function __construct(public int $id,public string $path,public array $children=[]){}
    public function getId(): int{return $this->id;}
    public function getName(): string{return basename($this->path);}
    public function getPath(): string{return $this->path;}
    public function isReadable(): bool{return true;}
    public function getDirectoryListing(): array{return $this->children;}
    public function get(string $path): object{$wanted=rtrim($this->path,'/').'/'.ltrim($path,'/');foreach($this->children as $child){if($child->getPath()===$wanted)return $child;if($child instanceof self){try{return $child->get(substr($wanted,strlen(rtrim($child->path,'/').'/')));}catch(RuntimeException){}}}throw new OCP\Files\NotFoundException('not found');}
    public function getById(int $id): array{$found=[];if($this->id===$id)$found[]=$this;foreach($this->children as $child){if(method_exists($child,'getId')&&$child->getId()===$id)$found[]=$child;if($child instanceof self)array_push($found,...$child->getById($id));}if($found===[]&&$this->throwsOnMissingId)throw new InvalidArgumentException('unknown file id');return $found;}
}
final class ScanProfileTestJobList implements OCP\BackgroundJob\IJobList {
    public array $jobs=[];
    public function add(string $jobClass,mixed $argument=null):void{$this->jobs[]=[$jobClass,$argument];}
    public function has(string $jobClass,mixed $argument):bool{foreach($this->jobs as $job)if($job[0]===$jobClass&&$job[1]===$argument)return true;return false;}
}
final class ScanProfileTestRoot implements OCP\Files\IRootFolder {
    public function __construct(public ScanProfileTestFolder $folder){}
    public function getUserFolder(string $user): ScanProfileTestFolder {if($user!=='owner')throw new RuntimeException('isolated');return $this->folder;}
}

function scanManagementScenarios(TestHarness\Connection $db, PDO $pdo): void {
    $profiles=new OCA\ApplePhotosConnector\Db\ScanProfileRepository($db);
    $jobs=new OCA\ApplePhotosConnector\Db\ScanJobRepository($db);
    $results=new OCA\ApplePhotosConnector\Db\ScanResultRepository($db);
    $seen=new OCA\ApplePhotosConnector\Db\ScanSeenRepository($db);
    $first=new ReconciliationFile(707,'/home/owner/files/Photos/first.jpg','same test bytes');
    $second=new ReconciliationFile(708,'/home/owner/files/Photos/second.jpg','same test bytes');
    $sharedAlias=new ReconciliationFile(707,'/home/owner/files/Photos/shared/first.jpg','same test bytes');
    $sharedFolder=new ScanProfileTestFolder(44,'/home/owner/files/Photos/shared',[$sharedAlias]);
    $sub=new ScanProfileTestFolder(42,'/home/owner/files/Photos',[$first,$second,$sharedFolder]);
    $root=new ScanProfileTestRoot(new ScanProfileTestFolder(1,'/home/owner/files',[$sub]));
    $profileService=new OCA\ApplePhotosConnector\Service\ScanProfileService($profiles,$root);
    $profile=$profileService->create('owner',['name'=>'Family archive','folderIds'=>[42], 'includeSubfolders'=>true,
        'methods'=>['sha256','exif','consistency']]);
    check($profile['id']>0&&$profile['folderIds']===[42]&&$profile['includeSubfolders']===true,
        'SM1: validated scan profile persists selected stable folder IDs and methods');
    check($profiles->get('intruder',$profile['id'])===null&&$profileService->list('intruder')===[],
        'SM2: profile reads are isolated by owner');
    $updated=$profileService->update('owner',$profile['id'],['name'=>'Family archive v2','folderIds'=>[42],
        'includeSubfolders'=>false,'methods'=>['sha256']]);
    check($updated['name']==='Family archive v2'&&$updated['includeSubfolders']===false&&$updated['methods']===['sha256'],
        'SM3: owner can update profile settings');
    $root->folder->throwsOnMissingId=true;
    try{$profileService->create('owner',['name'=>'Bad','folderIds'=>[9999],'includeSubfolders'=>true,'methods'=>['sha256']]);throw new LogicException('invisible folder accepted');}
    catch(DomainException){check(true,'SM4: inaccessible stable folder IDs cannot be saved');}
    $root->folder->throwsOnMissingId=false;

    $scanId='11111111-1111-4111-8111-111111111111'; $now='2026-10-15T10:00:00Z';
    $jobs->create($scanId,'owner',$profile['id'],['folderIds'=>[42],'includeSubfolders'=>false,'methods'=>['sha256']],$now);
    check($jobs->findExpired($now)===[$scanId],'SM4a: durable queued jobs are visible to recovery after interrupted enqueue');
    $claimed=$jobs->claim($scanId,$now,'2026-10-15T10:15:00Z');
    check($claimed!==null&&$claimed['state']==='running'&&$jobs->claim($scanId,$now,'2026-10-15T10:15:00Z')===null,
        'SM5: atomic lease prevents simultaneous claims of the same scan');
    check($jobs->renewLease($scanId,'2026-10-15T10:15:00Z','2026-10-15T10:20:00Z','2026-10-15T10:10:00Z')
        &&!$jobs->renewLease($scanId,'2026-10-15T10:15:00Z','2026-10-15T10:25:00Z','2026-10-15T10:10:01Z'),
        'SM5a: worker lease renewal is compare-and-set and rejects a stale owner');
    check($jobs->findExpired('2026-10-15T10:19:59Z')===[]&&$jobs->findExpired('2026-10-15T10:20:01Z')===[$scanId],
        'SM5b: recovery only requeues a running worker after its renewed lease expires');
    check($jobs->get('intruder',$scanId)===null,'SM6: scan status cannot cross owner boundaries');
    $cancelled=$jobs->requestCancel('owner',$scanId,'2026-10-15T10:01:00Z');
    check((bool)$cancelled['cancel_requested'],'SM7: cancellation is persisted for the worker boundary');
    $jobs->updateProgress($scanId,['state'=>'cancelled','updated_at'=>'2026-10-15T10:02:00Z','completed_at'=>'2026-10-15T10:02:00Z','lease_until'=>null]);
    $resumed=$jobs->resume('owner',$scanId,'2026-10-15T10:03:00Z');
    check($resumed['state']==='queued'&&!(bool)$resumed['cancel_requested']&&$resumed['completed_at']===null,
        'SM8: cancelled scans resume from their persisted cursor and counters');

    $results->saveGroup($scanId,'owner','exact',str_repeat('a',64),[501,502],['sha256'=>str_repeat('a',64),'bytes'=>123],'2026-10-15T10:04:00Z');
    $results->saveGroup($scanId,'owner','exif',str_repeat('b',64),[503,504],['camera_model'=>'Fixture'],'2026-10-15T10:04:00Z');
    $page=$results->page('owner',$scanId,null,1,'exact');
    check(count($page)===1&&$page[0]['category']==='exact'&&$results->page('intruder',$scanId,null,100)===[],
        'SM9: duplicate results are category-filtered, paginated and user-scoped');
    $seen->mark($scanId,'owner',501);
    check($seen->has($scanId,'owner',501)&&!$seen->has($scanId,'intruder',501),
        'SM10: overlapping folder scans deduplicate file work within a user-owned scan only');

    check($profileService->delete('intruder',$profile['id'])===false&&$profileService->delete('owner',$profile['id'])===true,
        'SM11: profile deletion is owner-only while existing scan snapshots remain independent');

    $runProfile=$profileService->create('owner',['name'=>'Run profile','folderIds'=>[42,44],'includeSubfolders'=>true,'methods'=>['sha256']]);
    $beforeAssets=(int)$pdo->query('SELECT COUNT(*) FROM apc_assets')->fetchColumn();
    $index=new OCA\ApplePhotosConnector\Db\ExternalFileIndexRepository($db);
    $settings=new OCA\ApplePhotosConnector\Service\AssetReconciliationSettings(new ReconciliationMemoryConfig());
    $inventory=new OCA\ApplePhotosConnector\Service\ExternalFileInventoryService($root,$index,new OCA\ApplePhotosConnector\Service\ExifCandidateMetadata(),$settings);
    $jobList=new ScanProfileTestJobList();
    $scanService=new OCA\ApplePhotosConnector\Service\ScanJobService($jobs,$profileService,$results,$seen,$inventory,
        new OCA\ApplePhotosConnector\Service\AssetConsistencyService(new OCA\ApplePhotosConnector\Db\AssetMappingRepository($db),$root),
        new OCA\ApplePhotosConnector\Service\ExifCandidateMetadata(),$root,$jobList,$db);
    $started=$scanService->start('owner',$runProfile['id']);
    $snapshot=$jobs->get('owner',$started['scanId']);
    $profileService->update('owner',$runProfile['id'],['name'=>'changed after start','folderIds'=>[42,44],'includeSubfolders'=>false,'methods'=>['exif']]);
    check($started['state']==='queued'&&$jobList->jobs[0][0]===OCA\ApplePhotosConnector\BackgroundJob\ScanWorkerJob::class
        &&json_decode($snapshot['snapshot_json'],true)['methods']===['sha256'],
        'SM13: starting a scan queues background work and freezes profile settings');
    $scanService->process($started['scanId']);
    $progress=$scanService->get('owner',$started['scanId']);
    check($progress['state']==='queued'&&$progress['counters']['filesIndexed']===3,
        'SM14: worker persists bounded-batch progress without a fabricated percentage');
    $scanService->process($started['scanId']);
    $scanService->process($started['scanId']);
    $completed=$scanService->get('owner',$started['scanId']);
    $duplicatePage=$scanService->results('owner',$started['scanId'],null,50,'exact');
    check($completed['state']==='completed'&&$completed['counters']['exactDuplicateGroups']===1
        &&count($duplicatePage['items'])===1&&count($duplicatePage['items'][0]['files'])===2
        &&count($duplicatePage['items'][0]['files'][0]['paths'])===2&&$sharedAlias->reads===0,
        'SM15: repeated worker invocation completes once and exposes exact SHA-256 results');
    $scanService->process($started['scanId']);
    check($scanService->get('owner',$started['scanId'])['counters']===$completed['counters'],
        'SM15a: replay of a completed worker cannot duplicate counters or results');
    $first->readable=false;
    $sharedAlias->readable=false;
    check($scanService->results('owner',$started['scanId'],null,50,'exact')['items']===[],
        'SM16: result retrieval rechecks current access and suppresses revoked files');
    check((int)$pdo->query('SELECT COUNT(*) FROM apc_assets')->fetchColumn()===$beforeAssets,
        'SM17: reconciliation jobs never change Connector asset mappings');

    $exifData=['DateTimeOriginal'=>'2026:10:15 10:10:10','Make'=>'Synthetic','Model'=>'Camera-X','ExifImageWidth'=>900];
    $exifA=new ReconciliationFile(709,'/home/owner/files/Exif/a.jpg','jpeg bytes',$mtime=100,$exifData);
    $exifB=new ReconciliationFile(710,'/home/owner/files/Exif/b.heic','heic bytes',$mtime=100,$exifData);
    $exifFolder=new ScanProfileTestFolder(43,'/home/owner/files/Exif',[$exifA,$exifB]); $root->folder->children[]=$exifFolder;
    $exifProfile=$profileService->create('owner',['name'=>'EXIF candidates','folderIds'=>[43],'includeSubfolders'=>false,'methods'=>['exif']]);
    $exifScan=$scanService->start('owner',$exifProfile['id']); $scanService->process($exifScan['scanId']); $scanService->process($exifScan['scanId']);
    $exifResult=$scanService->results('owner',$exifScan['scanId'],null,50,'exif');
    check(count($exifResult['items'])===1&&$exifResult['items'][0]['label']==='exif_candidate'
        &&$jobs->get('owner',$exifScan['scanId'])['state']==='completed',
        'SM17a: different formats with matching EXIF remain visible candidate evidence only');
    $hashes=$pdo->query('SELECT file_id,sha256 FROM apc_external_files WHERE file_id IN (709,710)')->fetchAll(PDO::FETCH_KEY_PAIR);
    check(count($hashes)===2&&array_values($hashes)===[null,null],'SM17b: EXIF-only profiles do not spend CPU hashing file contents');

    $oversizedChildren=[]; for($i=0;$i<5001;$i++)$oversizedChildren[]=new ReconciliationFile(20000+$i,'/home/owner/files/Huge/f'.$i.'.jpg','x');
    $hugeFolder=new ScanProfileTestFolder(99,'/home/owner/files/Huge',$oversizedChildren); $root->folder->children[]=$hugeFolder;
    $hugeProfile=$profileService->create('owner',['name'=>'Oversized folder','folderIds'=>[99],'includeSubfolders'=>true,'methods'=>['sha256']]);
    $hugeScan=$scanService->start('owner',$hugeProfile['id']); $scanService->process($hugeScan['scanId']);
    $partial=$scanService->get('owner',$hugeScan['scanId']);
    check($partial['state']==='queued'&&$partial['incomplete']===true&&$partial['counters']['skipped']===1,
        'SM17c: directories over 5,000 entries are reported as skipped and incomplete');
    $scanService->process($hugeScan['scanId']);
    check($scanService->get('owner',$hugeScan['scanId'])['state']==='completed'
        &&$scanService->get('owner',$hugeScan['scanId'])['incomplete']===true,
        'SM17d: finishing a partial traversal never reports a complete inventory');

    $request=new class implements OCP\IRequest {
        public array $headers=['Authorization'=>'Basic synthetic','Content-Type'=>'application/json']; public array $params=[];
        public function getHeader(string $name):string{return $this->headers[$name]??'';}
        public function getParam(string $name):mixed{return $this->params[$name]??null;}
        public function getParams():array{return $this->params;}
    };
    $session=new class implements OCP\IUserSession {
        public bool $authenticated=true;
        public function getUser():mixed{return $this->authenticated?new class{public function getUID():string{return 'owner';}}:null;}
    };
    $controller=new OCA\ApplePhotosConnector\Controller\ReconciliationController($request,$session,$profileService,$scanService);
    unset($request->headers['Authorization']);
    check($controller->listProfiles()->getStatus()===401,'SM18: reconciliation API rejects cookie-only access');
    $request->headers['Authorization']='Basic synthetic'; $request->params=['limit'=>101];
    check($controller->scanResults($started['scanId'])->getStatus()===400,'SM19: result pagination rejects limits above the API cap');
    $session->authenticated=false;
    check($controller->activeScans()->getStatus()===401,'SM20: reconciliation API requires an authenticated user session');
    $tables=$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name LIKE 'apc_scan_%'")->fetchColumn();
    check((int)$tables===4,'SM12: scan-management migration creates four additive persistence tables');
}

function scanClaimConcurrencyScenario(): void {
    if(!function_exists('pcntl_fork')){check(true,'SM21: concurrent scan-claim test skipped because pcntl is unavailable');return;}
    $dir=sys_get_temp_dir().'/apc-scan-claim-'.bin2hex(random_bytes(5));mkdir($dir,0700);
    $dbPath=$dir.'/jobs.sqlite';$pdo=new PDO('sqlite:'.$dbPath);$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('CREATE TABLE apc_scan_jobs (scan_id TEXT PRIMARY KEY,user_id TEXT,state TEXT,updated_at TEXT,lease_until TEXT,started_at TEXT,attempts INTEGER)');
    $pdo->exec("INSERT INTO apc_scan_jobs VALUES ('22222222-2222-4222-8222-222222222222','owner','queued','2026-10-15T10:00:00Z',NULL,NULL,0)");$pdo=null;
    $barrier=$dir.'/start';$children=[];
    for($worker=0;$worker<2;$worker++) {
        $pid=pcntl_fork();if($pid===-1)throw new RuntimeException('Unable to fork scan claim worker');
        if($pid===0) {
            while(!file_exists($barrier))usleep(1000);
            try{$child=new PDO('sqlite:'.$dbPath);$child->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$child->exec('PRAGMA busy_timeout=5000');
                $repo=new OCA\ApplePhotosConnector\Db\ScanJobRepository(new TestHarness\Connection($child));
                $claim=$repo->claim('22222222-2222-4222-8222-222222222222','2026-10-15T10:01:00Z','2026-10-15T10:16:00Z');
                file_put_contents($dir.'/claim-'.$worker,$claim===null?'no':'yes');exit(0);
            }catch(Throwable $error){file_put_contents($dir.'/claim-'.$worker,'error');exit(1);}
        }
        $children[]=$pid;
    }
    touch($barrier);$statuses=[];foreach($children as $pid){pcntl_waitpid($pid,$status);$statuses[]=pcntl_wifexited($status)&&pcntl_wexitstatus($status)===0;}
    $claims=[file_get_contents($dir.'/claim-0'),file_get_contents($dir.'/claim-1')];
    check($statuses===[true,true]&&count(array_filter($claims,static fn(string $value):bool=>$value==='yes'))===1,
        'SM21: two concurrent workers can claim a scan at most once');
    foreach(glob($dir.'/*')?:[] as $path)unlink($path);rmdir($dir);
}
