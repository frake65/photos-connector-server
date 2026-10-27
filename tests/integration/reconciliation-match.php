<?php
declare(strict_types=1);

/** Run with `php occ`'s account/config context via `php -` inside the isolated NC 35 web container. */
define('OC_CONSOLE', 1);
require_once '/var/www/html/lib/base.php';

function rcheck(bool $ok,string $message):void{if(!$ok)throw new RuntimeException('FAIL: '.$message);echo 'PASS: '.$message.PHP_EOL;}
function ruuid():string{$b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);$h=bin2hex($b);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);}
function api(string $user,string $password,string $path,string $method='GET',?array $payload=null,?string $key=null):array{
    $headers=['Authorization: Basic '.base64_encode($user.':'.$password),'Accept: application/json','OCS-APIRequest: true'];
    if($payload!==null)$headers[]='Content-Type: application/json';if($key!==null)$headers[]='Idempotency-Key: '.$key;
    $context=stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$headers),
        'content'=>$payload===null?'':json_encode($payload,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),
        'ignore_errors'=>true,'timeout'=>30]]);
    $raw=@file_get_contents('http://localhost/index.php/apps/apple_photos_connector'.$path,false,$context);
    $responseHeaders=function_exists('http_get_last_response_headers')?http_get_last_response_headers():($http_response_header??[]);
    $status=0;if(isset($responseHeaders[0])&&preg_match('/\s([0-9]{3})\s/',$responseHeaders[0],$m))$status=(int)$m[1];
    $data=is_string($raw)?json_decode($raw,true):null;return [$status,is_array($data)?$data:[],is_string($raw)?$raw:''];
}
function ticket(string $user,string $sourceId,string $name):array{
    $inv=\OCP\Server::get(\OCA\ApplePhotosConnector\Service\InventoryService::class);
    $result=$inv->ingest($user,['sourceId'=>$sourceId,'name'=>'Synthetic reconciliation test'],[
        ['localIdentifier'=>$name,'filename'=>$name.'.jpg','mediaType'=>'image','creationDate'=>null]]);
    return ['runId'=>$result['runId']]+$result['assets'][0]['upload'];
}
function reconcileBody(string $sourceId,array $ticket,int $bytes,string $hash,int $folder):array{
    return ['protocol'=>1,'sourceId'=>$sourceId,'runId'=>$ticket['runId'],'mode'=>'skipExactMatches','folderIds'=>[$folder],
        'items'=>[['assetId'=>$ticket['assetId'],'uploadId'=>$ticket['uploadId'],'bytes'=>$bytes,'sha256'=>$hash]]];
}
function scanFolder(string $user,int $folderId,array $limits=[]):array{
    $service=\OCP\Server::get(\OCA\ApplePhotosConnector\Service\ReconciliationScanService::class);
    $scan=$service->start($user,$folderId,$limits);$id=$scan['scanId'];
    for($i=0;$i<100;$i++){$current=$service->get($user,$id);if(in_array($current['state'],['completed','incomplete','failed'],true))return $current;$service->process($id);}
    throw new RuntimeException('scan did not reach a terminal state');
}

try{
    $user='apc_reconcile_'.bin2hex(random_bytes(5));$password=bin2hex(random_bytes(24));$second='apc_reconcile_'.bin2hex(random_bytes(5));$secondPassword=bin2hex(random_bytes(24));
    $users=\OCP\Server::get(\OCP\IUserManager::class);$users->createUser($user,$password);$users->createUser($second,$secondPassword);
    $root=\OCP\Server::get(\OCP\Files\IRootFolder::class)->getUserFolder($user);
    $folder=$root->newFolder('Synthetic-Reconciliation-'.bin2hex(random_bytes(4)));$folderId=(int)$folder->getId();
    $content='synthetic byte identity '.bin2hex(random_bytes(8));
    $a=$folder->newFile('a-identical.jpg');$a->putContent($content);
    $z=$folder->newFile('z-identical.jpg');$z->putContent($content);
    $sourceId=ruuid();

    [$status,$registered]=api($user,$password,'/api/v1/reconciliation-folders','POST',['folderId'=>$folderId]);
    rcheck($status===201,'authenticated API registers only the synthetic user-owned folder');
    [$status,$scanStart]=api($user,$password,'/api/v1/reconciliation-scans','POST',['folderId'=>$folderId,'batchSize'=>2,'maxFiles'=>100]);
    rcheck($status===202&&isset($scanStart['scan']['scanId']),'API queues full fingerprint scan');
    $full=scanFolder($user,$folderId);rcheck($full['state']==='completed','PostgreSQL scan reaches completed with complete synthetic coverage');
    [$status,$scanStatus]=api($user,$password,'/api/v1/reconciliation-scans/'.$full['scanId']);
    rcheck($status===200&&$scanStatus['scan']['state']==='completed','scan status API reports completed');

    $t=ticket($user,$sourceId,'match-1');$key=ruuid();$body=reconcileBody($sourceId,$t,strlen($content),hash('sha256',$content),$folderId);
    [$status,$match]=api($user,$password,'/api/v1/uploads/reconcile','POST',$body,$key);
    $r=$match['results'][0]??[];
    $links=\OCP\Server::get(\OCP\IDBConnection::class)->getQueryBuilder();$links->select('file_id')->from('apc_external_asset_links')->where(
        $links->expr()->eq('user_id',$links->createNamedParameter($user)),$links->expr()->eq('source_id',$links->createNamedParameter($sourceId)));
    $res=$links->executeQuery();try{$linkedId=(int)$res->fetchOne();}finally{$res->closeCursor();}
    rcheck($status===200&&($r['decision']??null)==='match'&&($r['linked']??false)===true&&$linkedId===(int)$a->getId(),
        'exact positive is persisted as a separate link using deterministic a-before-z path sort');
    [$retryStatus,$retry]=api($user,$password,'/api/v1/uploads/reconcile','POST',$body,$key);
    rcheck($retryStatus===200&&$retry===$match,'identical request replay returns same result without duplicate links');
    $conflict=$body;$conflict['items'][0]['bytes']++;
    [$conflictStatus]=api($user,$password,'/api/v1/uploads/reconcile','POST',$conflict,$key);
    rcheck($conflictStatus===409,'same idempotency key with changed request is rejected');

    $tNo=ticket($user,$sourceId,'no-match');$noBody=reconcileBody($sourceId,$tNo,11,hash('sha256','not-present'),$folderId);
    [$noStatus,$no]=api($user,$password,'/api/v1/uploads/reconcile','POST',$noBody,ruuid());
    rcheck($noStatus===200&&($no['results'][0]['decision']??null)==='no_match','complete, current, under-24-hour coverage permits no_match');

    $tPositive=ticket($user,$sourceId,'positive-partial');$partialBody=reconcileBody($sourceId,$tPositive,strlen($content),hash('sha256',$content),$folderId);
    $partial=scanFolder($user,$folderId,['batchSize'=>2,'maxFiles'=>1]);
    rcheck($partial['state']==='incomplete','scan limit creates incomplete rather than completed coverage');
    [$positiveStatus,$positive]=api($user,$password,'/api/v1/uploads/reconcile','POST',$partialBody,ruuid());
    rcheck($positiveStatus===200&&($positive['results'][0]['decision']??null)==='match','current row-specific exact positive remains usable with partial aggregate coverage');
    $tPartial=ticket($user,$sourceId,'no-match-partial');$partialNo=reconcileBody($sourceId,$tPartial,11,hash('sha256','not-present'),$folderId);
    [$partialStatus,$partialResult]=api($user,$password,'/api/v1/uploads/reconcile','POST',$partialNo,ruuid());
    rcheck($partialStatus===200&&($partialResult['results'][0]['decision']??null)==='unverified','incomplete coverage never returns no_match');

    $db=\OCP\Server::get(\OCP\IDBConnection::class);$old=gmdate('Y-m-d\\TH:i:s\\Z',time()-90000);
    $u=$db->getQueryBuilder();$u->update('apc_reconciliation_folders')->set('coverage_state',$u->createNamedParameter('complete'))
        ->set('last_complete_scan_at',$u->createNamedParameter($old))->where($u->expr()->eq('user_id',$u->createNamedParameter($user)),
            $u->expr()->eq('folder_id',$u->createNamedParameter($folderId)))->executeStatement();
    $u=$db->getQueryBuilder();$u->update('apc_recon_scan_jobs')->set('completed_at',$u->createNamedParameter($old))->where(
        $u->expr()->eq('user_id',$u->createNamedParameter($user)),$u->expr()->eq('scan_id',$u->createNamedParameter($full['scanId'])))->executeStatement();
    $tExpired=ticket($user,$sourceId,'expired-negative');$expiredBody=reconcileBody($sourceId,$tExpired,11,hash('sha256','not-present'),$folderId);
    [$expiredStatus,$expired]=api($user,$password,'/api/v1/uploads/reconcile','POST',$expiredBody,ruuid());
    rcheck($expiredStatus===200&&($expired['results'][0]['decision']??null)==='unverified'&&($expired['results'][0]['reason']??null)==='catalog_expired',
        '24-hour-expired completed scan returns unverified, not no_match');

    $a->putContent(str_repeat('x',strlen($content)));$z->putContent(str_repeat('y',strlen($content)));
    $tChanged=ticket($user,$sourceId,'changed-after-scan');$changedBody=reconcileBody($sourceId,$tChanged,strlen($content),hash('sha256',$content),$folderId);
    [$changedStatus,$changed]=api($user,$password,'/api/v1/uploads/reconcile','POST',$changedBody,ruuid());
    rcheck($changedStatus===200&&($changed['results'][0]['decision']??null)==='unverified'&&($changed['results'][0]['reason']??null)==='candidate_changed',
        'file ID/ETag change after scan cannot be linked or treated as a safe absence');

    $secondTicket=ticket($second,$sourceId,'foreign-folder');$foreignBody=reconcileBody($sourceId,$secondTicket,11,hash('sha256','not-present'),$folderId);
    [$foreignStatus,$foreign]=api($second,$secondPassword,'/api/v1/uploads/reconcile','POST',$foreignBody,ruuid());
    rcheck($foreignStatus===404&&($foreign['error']['code']??null)==='folder_unavailable',
        'another account cannot reconcile against the first account folder (HTTP '.$foreignStatus.', code '.($foreign['error']['code']??'none').')');

    $regular=$db->getQueryBuilder();$regular->select($regular->func()->count('id'))->from('apc_upload_targets');$rr=$regular->executeQuery();try{$before=(int)$rr->fetchOne();}finally{$rr->closeCursor();}
    $linksCount=$db->getQueryBuilder();$linksCount->select($linksCount->func()->count('id'))->from('apc_external_asset_links')->where($linksCount->expr()->eq('user_id',$linksCount->createNamedParameter($user)));
    $lr=$linksCount->executeQuery();try{$beforeLinks=(int)$lr->fetchOne();}finally{$lr->closeCursor();}
    $deletion=\OCP\Server::get(\OCA\ApplePhotosConnector\Service\ReconciliationDeletionService::class)->start($user,$folderId,ruuid());
    for($i=0;$i<10&&$deletion['state']!=='completed';$i++){
        \OCP\Server::get(\OCA\ApplePhotosConnector\Service\ReconciliationDeletionService::class)->process($deletion['deletionId']);
        $deletion=\OCP\Server::get(\OCA\ApplePhotosConnector\Service\ReconciliationDeletionService::class)->get($user,$deletion['deletionId']);
    }
    $remaining=$db->getQueryBuilder();$remaining->select($remaining->func()->count('id'))->from('apc_external_asset_links')->where($remaining->expr()->eq('user_id',$remaining->createNamedParameter($user)));
    $lr=$remaining->executeQuery();try{$afterLinks=(int)$lr->fetchOne();}finally{$lr->closeCursor();}
    $regularAfter=$db->getQueryBuilder();$regularAfter->select($regularAfter->func()->count('id'))->from('apc_upload_targets');$rr=$regularAfter->executeQuery();try{$after=(int)$rr->fetchOne();}finally{$rr->closeCursor();}
    rcheck($deletion['state']==='completed'&&$beforeLinks>=2&&$afterLinks===0&&$before===$after&&$after===101,
        'scoped deletion removes external links while preserving all 101 regular upload targets');
    [$revokedStatus]=api($user,$password,'/api/v1/uploads/reconcile','POST',$body,$key);
    rcheck($revokedStatus===410,'replay data is revoked after successful reconciliation-data deletion');
    rcheck($folder->get('a-identical.jpg') instanceof \OCP\Files\File&&$folder->get('z-identical.jpg') instanceof \OCP\Files\File,
        'reconciliation deletion leaves the synthetic Nextcloud files intact');
    echo "RESULT: reconciliation PostgreSQL integration passed; synthetic test account and files are disposable and will be removed by volume restore.\n";
}catch(Throwable $error){fwrite(STDERR,'FAIL: '.get_class($error).': '.$error->getMessage().PHP_EOL);exit(1);}
