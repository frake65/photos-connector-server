<?php
declare(strict_types=1);

function reconciliationJobScenarios(TestHarness\Connection $db,PDO $pdo): void {
    $folders=new OCA\ApplePhotosConnector\Db\ReconciliationFolderRepository($db);
    $folders->add('scan-owner',520);
    $scans=new OCA\ApplePhotosConnector\Db\ReconciliationScanRepository($db);
    $account=$scans->ensureAccount('scan-owner','2026-10-27T12:00:00Z');
    $limits=['batchSize'=>2,'maxFiles'=>10,'maxBytes'=>1024,'maxFileBytes'=>512,'maxSeconds'=>10];
    $scans->create('11111111-1111-4111-8111-111111111111','scan-owner',520,(int)$account['generation'],0,
        'folder-etag',$limits,'2026-10-27T12:00:00Z',null);
    $first=$scans->claim('11111111-1111-4111-8111-111111111111','2026-10-27T12:00:01Z','2026-10-27T12:15:01Z');
    check($first!==null&&(int)$first['lease_generation']===1,'R1: fingerprint worker obtains first monotonic lease generation');
    $fp=['userId'=>'scan-owner','folderId'=>520,'fileId'=>99,'sha256'=>hash('sha256','fixture'),
        'bytes'=>7,'mimeType'=>'image/jpeg','mtime'=>123,'etag'=>'file-etag','scanId'=>$first['scan_id'],'fingerprintedAt'=>'2026-10-27T12:00:02Z'];
    $c=OCA\ApplePhotosConnector\Db\ReconciliationScanRepository::emptyCounters();$c['fingerprinted']=1;$c['filesSeen']=1;$c['bytesHashed']=7;
    $pdo->exec("UPDATE apc_recon_scan_jobs SET lease_until='2026-10-27T12:00:00Z' WHERE scan_id='11111111-1111-4111-8111-111111111111'");
    $second=$scans->claim('11111111-1111-4111-8111-111111111111','2026-10-27T12:00:03Z','2026-10-27T12:15:03Z');
    check($second!==null&&(int)$second['lease_generation']===2,'R2: takeover increases fingerprint worker generation');
    check(!$scans->savePage($first,[$fp],2,$c,'queued',null,'2026-10-27T12:00:04Z'),
        'R3: expired worker cannot persist a fingerprint after takeover');
    check((int)$pdo->query('SELECT COUNT(*) FROM apc_recon_fingerprints')->fetchColumn()===0,
        'R4: stale page transaction leaves no fingerprint rows');
    check($scans->savePage($second,[$fp],2,$c,'queued',null,'2026-10-27T12:00:05Z'),
        'R5: current lease can persist a complete fingerprint page');
    check((int)$pdo->query("SELECT COUNT(*) FROM apc_recon_fingerprints WHERE user_id='scan-owner'")->fetchColumn()===1,
        'R6: fingerprint row is scoped to its owning user');
    check($scans->scan('another-user',(string)$second['scan_id'])===null,
        'R7: another user cannot read the durable scan');
    $finalLease=$scans->claim('11111111-1111-4111-8111-111111111111','2026-10-27T12:00:06Z','2026-10-27T12:15:06Z');
    check($finalLease!==null&&$scans->savePage($finalLease,[],4,$c,'completed',null,'2026-10-27T12:00:07Z'),
        'R7a: only a current worker can mark complete coverage');

    // Request scoped deletion while a newer scan lease is running. It bumps the folder generation,
    // marks the scan terminal, and the late worker's transaction must be rejected.
    $scan2id='22222222-2222-4222-8222-222222222222';
    $scans->create($scan2id,'scan-owner',520,(int)$account['generation'],0,'folder-etag',$limits,'2026-10-27T12:01:00Z',null);
    $scan2=$scans->claim($scan2id,'2026-10-27T12:01:01Z','2026-10-27T12:16:01Z');
    $delRepo=new OCA\ApplePhotosConnector\Db\ReconciliationDeletionRepository($db);
    $delRepo->request('33333333-3333-4333-8333-333333333333','scan-owner',520,'delete-folder-520-0001',
        hash('sha256','folder:520'),(int)$account['generation'],0,'2026-10-27T12:01:02Z');
    check(!$scans->savePage($scan2,[$fp],2,$c,'queued',null,'2026-10-27T12:01:03Z'),
        'R8: folder deletion fences a concurrent scan before its write');
    $deletion=$delRepo->claim('33333333-3333-4333-8333-333333333333','2026-10-27T12:01:04Z','2026-10-27T12:16:04Z');
    check($deletion!==null,'R9: deletion worker claims its durable idempotent job');
    check(finishReconciliationDeletion($delRepo,$deletion,'2026-10-27T12:01:05Z'),'R10: bounded scoped deletion completes across fenced phases');
    check((int)$pdo->query('SELECT COUNT(*) FROM apc_recon_fingerprints')->fetchColumn()===0,
        'R11: scoped deletion clears only reconciliation fingerprints');
    check((int)$pdo->query("SELECT COUNT(*) FROM apc_reconciliation_folders WHERE user_id='scan-owner' AND folder_id=520 AND state='active'")->fetchColumn()===1,
        'R12: scoped deletion retains the selected folder after completion');
    check($delRepo->get('other-user','33333333-3333-4333-8333-333333333333')===null,
        'R13: deletion status is owner scoped');

    $folders->add('scan-owner',521);$folders->add('unrelated-user',620);
    $insertFp=$pdo->prepare('INSERT INTO apc_recon_fingerprints (user_id,folder_id,file_id,sha256,bytes,mime_type,mtime,etag,scan_id,fingerprinted_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
    $insertFp->execute(['scan-owner',521,101,hash('sha256','alice'),5,'image/jpeg',123,'etag-a','old-scan','2026-10-27T12:02:00Z']);
    $insertFp->execute(['unrelated-user',620,102,hash('sha256','bob'),3,'image/jpeg',123,'etag-b','bob-scan','2026-10-27T12:02:00Z']);
    $pdo->exec("INSERT INTO apc_upload_targets (user_id,source_id,asset_id,filename,path,path_key,bytes,sha256,attempt) VALUES ('scan-owner','source',1,'keep.jpg','Photos/keep.jpg','keep-path-key',4,'".hash('sha256','keep')."',0)");
    $beforeTargets=(int)$pdo->query('SELECT COUNT(*) FROM apc_upload_targets')->fetchColumn();
    $all=$delRepo->request('44444444-4444-4444-8444-444444444444','scan-owner',null,'delete-all-scan-owner-001',
        hash('sha256','all'),0,null,'2026-10-27T12:03:00Z');
    $allJob=$delRepo->claim('44444444-4444-4444-8444-444444444444','2026-10-27T12:03:01Z','2026-10-27T12:18:01Z');
    check($allJob!==null&&finishReconciliationDeletion($delRepo,$allJob,'2026-10-27T12:03:02Z'),
        'R14: all-data deletion is a durable, bounded operation');
    check((int)$pdo->query("SELECT COUNT(*) FROM apc_recon_fingerprints WHERE user_id='scan-owner'")->fetchColumn()===0
        &&(int)$pdo->query("SELECT COUNT(*) FROM apc_recon_fingerprints WHERE user_id='unrelated-user'")->fetchColumn()===1,
        'R15: all-data deletion clears only the requesting user’s fingerprints');
    check((int)$pdo->query("SELECT COUNT(*) FROM apc_reconciliation_folders WHERE user_id='scan-owner'")->fetchColumn()===0
        &&(int)$pdo->query("SELECT COUNT(*) FROM apc_upload_targets")->fetchColumn()===$beforeTargets,
        'R16: all-data deletion removes selections but preserves regular upload target mappings');
    check($delRepo->get('scan-owner','44444444-4444-4444-8444-444444444444')['state']==='completed',
        'R17: deletion completion is returned only after its transaction commits');

    $makeScan=static function(string $user,int $folderId,FingerprintTestFile $file,bool $fail=false) use ($db): array {
        $scope=new FingerprintTestFolder($folderId,'Fixture',[$file],$user);$scope->searchFails=$fail;
        $userRoot=new FingerprintTestFolder($folderId+10000,'root',[$scope],$user);
        $root=new FingerprintTestRoot([$user=>$userRoot]);$selection=new OCA\ApplePhotosConnector\Db\ReconciliationFolderRepository($db);
        $selection->add($user,$folderId);$repository=new OCA\ApplePhotosConnector\Db\ReconciliationScanRepository($db);
        $jobs=new MetadataCatalogTestJobList();$service=new OCA\ApplePhotosConnector\Service\ReconciliationScanService(
            $repository,$selection,$root,$jobs,new OCA\ApplePhotosConnector\Service\CatalogFileFingerprint());
        return [$service,$repository,$scope,$jobs];
    };
    [$completeService,$completeRepo,$completeFolder]=$makeScan('scan-complete',800,new FingerprintTestFile(801,'synthetic JPEG bytes'));
    $completeJob=$completeService->start('scan-complete',800);
    $completeService->process($completeJob['scanId']);$completeService->process($completeJob['scanId']);
    $completeStatus=$completeService->get('scan-complete',$completeJob['scanId']);
    $digest=$pdo->query("SELECT sha256 FROM apc_recon_fingerprints WHERE user_id='scan-complete' AND folder_id=800 AND file_id=801")->fetchColumn();
    check($completeStatus['state']==='completed'&&$completeStatus['coverage']==='complete'
        &&$digest===hash('sha256','synthetic JPEG bytes'),'R18: a fully read, unchanged scan stores SHA-256 and terminal complete coverage');
    check($completeRepo->folder('scan-complete',800)['coverage_state']==='complete'
        &&$completeRepo->folder('scan-complete',800)['last_complete_scan_at']!==null,
        'R19: per-folder coverage records only a successful full scan as complete');

    $changedFile=new FingerprintTestFile(811,'changing fixture');$changedFile->changeOnOpen=true;
    [$changedService]=$makeScan('scan-changed',810,$changedFile);
    $changedJob=$changedService->start('scan-changed',810);$changedService->process($changedJob['scanId']);$changedService->process($changedJob['scanId']);
    $changedStatus=$changedService->get('scan-changed',$changedJob['scanId']);
    check($changedStatus['state']==='incomplete'&&$changedStatus['coverage']==='incomplete'
        &&(int)$pdo->query("SELECT COUNT(*) FROM apc_recon_fingerprints WHERE user_id='scan-changed'")->fetchColumn()===0,
        'R20: a file changed while hashing cannot create a safe fingerprint or complete coverage');

    [$failedService]=$makeScan('scan-failed',820,new FingerprintTestFile(821,'unused'),true);
    $failedJob=$failedService->start('scan-failed',820);$failedService->process($failedJob['scanId']);
    check($failedService->get('scan-failed',$failedJob['scanId'])['state']==='failed',
        'R21: a search exception yields failed rather than complete or incomplete coverage');

    [$resumeService,$resumeRepo]=$makeScan('scan-resume',830,new FingerprintTestFile(831,'resume fixture'));
    $resumeJob=$resumeService->start('scan-resume',830);$firstLease=$resumeRepo->claim($resumeJob['scanId'],
        '2026-10-27T12:05:00Z','2026-10-27T12:05:01Z');
    $expire=$pdo->prepare("UPDATE apc_recon_scan_jobs SET lease_until='2000-01-01T00:00:00Z' WHERE scan_id=?");$expire->execute([$resumeJob['scanId']]);
    $resumeService->process($resumeJob['scanId']);$resumeService->process($resumeJob['scanId']);
    $resumeStatus=$resumeService->get('scan-resume',$resumeJob['scanId']);
    check($firstLease!==null&&$resumeStatus['state']==='completed'
        &&(int)$pdo->query("SELECT COUNT(*) FROM apc_recon_fingerprints WHERE user_id='scan-resume'")->fetchColumn()===1,
        'R22: an expired interrupted scan resumes under a newer worker lease and completes');
}

function finishReconciliationDeletion(OCA\ApplePhotosConnector\Db\ReconciliationDeletionRepository $repo,array $first,string $now):bool {
    $id=(string)$first['deletion_id'];$job=$first;
    for($i=0;$i<5;$i++){
        if($i>0)$job=$repo->claim($id,$now,gmdate('Y-m-d\\TH:i:s\\Z',strtotime($now)+900));
        if($job===null)return false;
        if(!$repo->deleteBatch($job,100,$now))return false;
        if(($repo->get((string)$job['user_id'],$id)['state']??null)==='completed')return true;
    }
    return false;
}
