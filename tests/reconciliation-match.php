<?php
declare(strict_types=1);

function reconciliationMatchScenarios(TestHarness\Connection $db,PDO $pdo):void{
    $fileZ=new FingerprintTestFile(9901,'identical payload');$fileZ->path='/alice/files/Photos/z.jpg';
    $fileA=new FingerprintTestFile(9902,'identical payload');$fileA->path='/alice/files/Photos/a.jpg';
    $folder=new FingerprintTestFolder(9900,'Photos',[$fileZ,$fileA],'alice');$folder->etag='scope-etag-1';
    $root=new FingerprintTestRoot(['alice'=>new FingerprintTestFolder(1,'root',[$folder],'alice'),
        'bob'=>new FingerprintTestFolder(2,'root',[],'bob')]);
    $folderRepo=new OCA\ApplePhotosConnector\Db\ReconciliationFolderRepository($db);
    $folderRepo->add('alice',9900);$scans=new OCA\ApplePhotosConnector\Db\ReconciliationScanRepository($db);
    $jobs=new MetadataCatalogTestJobList();$scanner=new OCA\ApplePhotosConnector\Service\ReconciliationScanService($scans,$folderRepo,$root,$jobs,new OCA\ApplePhotosConnector\Service\CatalogFileFingerprint());
    $scan=$scanner->start('alice',9900);$scanner->process($scan['scanId']);$scanner->process($scan['scanId']);
    check($scanner->get('alice',$scan['scanId'])['state']==='completed','M1: exact reconciliation fixture has complete fingerprint coverage');

    $repo=new OCA\ApplePhotosConnector\Db\InventoryRepository($db);
    $inventory=new OCA\ApplePhotosConnector\Service\InventoryService($repo,new OCA\ApplePhotosConnector\Service\AssetIdentity(),new OCA\ApplePhotosConnector\Service\InventoryValidator(),testUploadedFileLocator());
    $source=['sourceId'=>'970e8400-e29b-41d4-a716-446655440000','name'=>'Synthetic reconciliation'];
    $payload=[['localIdentifier'=>'recon-local-1','filename'=>'phone.jpg','mediaType'=>'image']];
    $ticket=$inventory->ingest('alice',$source,$payload);$asset=$ticket['assets'][0]['upload'];
    $service=new OCA\ApplePhotosConnector\Service\ReconciliationMatchService(new TestHarness\Connection($pdo),$repo,$folderRepo,$root);
    $body=['protocol'=>1,'sourceId'=>$source['sourceId'],'runId'=>$ticket['runId'],'items'=>[['assetId'=>$asset['assetId'],
        'uploadId'=>$asset['uploadId'],'bytes'=>strlen('identical payload'),'sha256'=>hash('sha256','identical payload')]],
        'mode'=>'skipExactMatches','folderIds'=>[9900]];
    $key='970e8400-e29b-41d4-a716-446655440001';$result=$service->reconcile('alice',$body,$key);
    $linked=(int)$pdo->query("SELECT file_id FROM apc_external_asset_links WHERE user_id='alice' AND source_id='".$source['sourceId']."'")->fetchColumn();
    check($result['results'][0]['decision']==='match'&&$linked===9902
        &&(int)$pdo->query("SELECT COUNT(*) FROM apc_external_asset_links WHERE user_id='alice' AND source_id='".$source['sourceId']."'")->fetchColumn()===1,
        'M2: exact match links only the first file by stable relative-path sort, separately from uploads');
    check($service->reconcile('alice',$body,$key)===$result,'M3: identical retries replay the exact stored result');
    $conflict=$body;$conflict['items'][0]['bytes']++;
    try{$service->reconcile('alice',$conflict,$key);throw new LogicException('changed body reused a reconcile key');}
    catch(DomainException $e){check($e->getMessage()==='idempotency_conflict','M4: same key with changed body conflicts');}

    $noMatchRun=$inventory->ingest('alice',$source,[['localIdentifier'=>'recon-local-2','filename'=>'absent.jpg','mediaType'=>'image']]);
    $t=$noMatchRun['assets'][0]['upload'];$noMatch=$body;$noMatch['runId']=$noMatchRun['runId'];$noMatch['items']=[['assetId'=>$t['assetId'],'uploadId'=>$t['uploadId'],
        'bytes'=>3,'sha256'=>hash('sha256','abs')]];
    $noMatch=$service->reconcile('alice',$noMatch,'970e8400-e29b-41d4-a716-446655440002');
    check($noMatch['results'][0]['decision']==='no_match','M5: complete current coverage permits a negative result');

    $staleRun=$inventory->ingest('alice',$source,[['localIdentifier'=>'recon-local-3','filename'=>'stale.jpg','mediaType'=>'image']]);$t=$staleRun['assets'][0]['upload'];
    $pdo->exec("UPDATE apc_reconciliation_folders SET coverage_state='incomplete' WHERE user_id='alice' AND folder_id=9900");
    $stale=$body;$stale['runId']=$staleRun['runId'];$stale['items']=[['assetId'=>$t['assetId'],'uploadId'=>$t['uploadId'],'bytes'=>3,'sha256'=>hash('sha256','abs')]];
    $stale=$service->reconcile('alice',$stale,'970e8400-e29b-41d4-a716-446655440003');
    check($stale['results'][0]['decision']==='unverified'&&$stale['results'][0]['reason']==='catalog_incomplete',
        'M6: incomplete coverage can never produce no_match');

    $expiredRun=$inventory->ingest('alice',$source,[['localIdentifier'=>'recon-local-expired','filename'=>'expired.jpg','mediaType'=>'image']]);$t=$expiredRun['assets'][0]['upload'];
    $old=gmdate('Y-m-d\\TH:i:s\\Z',time()-90000);$pdo->prepare("UPDATE apc_reconciliation_folders SET coverage_state='complete',last_complete_scan_at=? WHERE user_id='alice' AND folder_id=9900")->execute([$old]);
    $pdo->prepare("UPDATE apc_recon_scan_jobs SET completed_at=? WHERE scan_id=?")->execute([$old,$scan['scanId']]);
    $expired=$body;$expired['runId']=$expiredRun['runId'];$expired['items']=[['assetId'=>$t['assetId'],'uploadId'=>$t['uploadId'],'bytes'=>3,'sha256'=>hash('sha256','abs')]];
    $expired=$service->reconcile('alice',$expired,'970e8400-e29b-41d4-a716-446655440006');
    check($expired['results'][0]['decision']==='unverified'&&$expired['results'][0]['reason']==='catalog_expired',
        'M6a: coverage older than 24 hours cannot produce no_match');

    $changedRun=$inventory->ingest('alice',$source,[['localIdentifier'=>'recon-local-4','filename'=>'changed.jpg','mediaType'=>'image']]);$t=$changedRun['assets'][0]['upload'];
    $fileA->etag='mutated-etag';$fileZ->etag='mutated-etag';
    $changed=$body;$changed['runId']=$changedRun['runId'];$changed['items']=[['assetId'=>$t['assetId'],'uploadId'=>$t['uploadId'],
        'bytes'=>strlen('identical payload'),'sha256'=>hash('sha256','identical payload')]];
    $changed=$service->reconcile('alice',$changed,'970e8400-e29b-41d4-a716-446655440004');
    check($changed['results'][0]['decision']==='unverified'&&$changed['results'][0]['reason']==='candidate_changed',
        'M7: changed file ID/ETag candidate is not linked or treated as absent '.json_encode($changed));

    $bob=$inventory->ingest('isolated-user',$source,[['localIdentifier'=>'isolated-recon','filename'=>'bob.jpg','mediaType'=>'image']]);$t=$bob['assets'][0]['upload'];
    $foreign=$body;$foreign['runId']=$bob['runId'];$foreign['items']=[['assetId'=>$t['assetId'],'uploadId'=>$t['uploadId'],'bytes'=>3,'sha256'=>hash('sha256','abs')]];
    try{$service->reconcile('isolated-user',$foreign,'970e8400-e29b-41d4-a716-446655440005');throw new LogicException('another user used Alice folder');}
    catch(DomainException $e){check($e->getMessage()==='folder_unavailable','M8: folder ownership is enforced during reconciliation');}
}
