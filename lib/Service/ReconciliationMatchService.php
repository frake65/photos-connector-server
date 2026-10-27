<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\Db\InventoryRepository;
use OCA\ApplePhotosConnector\Db\ReconciliationFolderRepository;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;

/** Exact, owner-scoped reconciliation. It reads only metadata for bounded candidates. */
final class ReconciliationMatchService {
    private const MAX_ITEMS=20,MAX_FOLDERS=20,MAX_CANDIDATES=200,FRESH_SECONDS=86400;
    public function __construct(private IDBConnection $db,private InventoryRepository $inventory,
        private ReconciliationFolderRepository $folders,private IRootFolder $root) {}

    public function reconcile(string $user,array $body,string $key): array {
        if($user===''||!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD',$key)||($body['protocol']??null)!==1
            ||($body['mode']??null)!=='skipExactMatches'||!is_string($body['sourceId']??null)||!is_string($body['runId']??null)
            ||!is_array($body['folderIds']??null)||!array_is_list($body['folderIds'])||count($body['folderIds'])<1
            ||count($body['folderIds'])>self::MAX_FOLDERS||!is_array($body['items']??null)||!array_is_list($body['items'])
            ||count($body['items'])<1||count($body['items'])>self::MAX_ITEMS)throw new \InvalidArgumentException('invalid_request');
        $source=(string)$body['sourceId'];$run=(string)$body['runId'];
        $uuid='/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD';
        if(!preg_match($uuid,$source)||!preg_match($uuid,$run))throw new \InvalidArgumentException('invalid_request');
        $scope=[];foreach($body['folderIds'] as $id){$n=$this->positiveInt($id);if($n===null||isset($scope[$n]))throw new \InvalidArgumentException('invalid_request');$scope[$n]=$n;}
        sort($scope,SORT_NUMERIC);$items=[];$seen=[];
        foreach($body['items'] as $item){
            if(!is_array($item)||!is_string($item['assetId']??null)||!preg_match('/^[1-9][0-9]*$/D',$item['assetId'])
                ||!is_string($item['uploadId']??null)||$item['uploadId']===''||strlen($item['uploadId'])>128
                ||!is_int($item['bytes']??null)||$item['bytes']<0||!is_string($item['sha256']??null)
                ||!preg_match('/^[0-9a-f]{64}$/D',$item['sha256']))throw new \InvalidArgumentException('invalid_request');
            $identity=$item['assetId'].'|'.$item['uploadId'];if(isset($seen[$identity]))throw new \InvalidArgumentException('invalid_request');$seen[$identity]=true;
            $entry=['assetId'=>$item['assetId'],'uploadId'=>$item['uploadId'],'bytes'=>$item['bytes'],'sha256'=>$item['sha256']];
            if(isset($item['hints'])){
                if(!is_array($item['hints'])||count($item['hints'])>4)throw new \InvalidArgumentException('invalid_request');
                foreach($item['hints'] as $hint=>$value){if(!in_array($hint,['mimeType','captureTime','width','height'],true))throw new \InvalidArgumentException('invalid_request');
                    if(in_array($hint,['mimeType','captureTime'],true)){if(!is_string($value)||strlen($value)>255)throw new \InvalidArgumentException('invalid_request');}
                    elseif(!is_int($value)||$value<1||$value>100000)throw new \InvalidArgumentException('invalid_request');}
                $entry['hints']=$item['hints'];
            }
            $items[]=$entry;
        }
        $normalized=['protocol'=>1,'sourceId'=>$source,'runId'=>$run,'items'=>$items,'mode'=>'skipExactMatches','folderIds'=>$scope];
        $requestHash=hash('sha256',json_encode($normalized,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        $now=self::now();
        try{return $this->inventory->transaction(function()use($user,$source,$run,$scope,$items,$key,$requestHash,$normalized,$now):array{
            $this->lockSource($user,$source);
            $prior=$this->request($user,$key);
            if($prior!==null){if(!hash_equals((string)$prior['request_hash'],$requestHash))throw new \DomainException('idempotency_conflict');
                if((bool)$prior['revoked'])throw new \DomainException('reconciliation_data_deleted');
                $decoded=json_decode((string)$prior['response_json'],true);if(!is_array($decoded))throw new \RuntimeException('reconciliation_replay_invalid');return $decoded;}
            $account=$this->row('apc_reconciliation_users',['user_id'=>$user]);
            if($account!==null&&$account['state']!=='active')throw new \DomainException('deletion_in_progress');
            $resolved=[];foreach($scope as $folderId){
                if(!$this->folders->contains($user,$folderId))throw new \DomainException('folder_unavailable');
                $f=$this->resolveFolder($user,$folderId);if($f===null)throw new \DomainException('folder_unavailable');
                $scopeRow=$this->row('apc_reconciliation_folders',['user_id'=>$user,'folder_id'=>$folderId]);
                if(($scopeRow['state']??null)!=='active')throw new \DomainException('deletion_in_progress');
                $resolved[$folderId]=['folder'=>$f,'coverage'=>$this->coverage($user,$folderId,$scopeRow,$f,$now),
                    'generation'=>(int)$scopeRow['scan_generation'],'rawState'=>(string)$scopeRow['coverage_state']];
            }
            if($account===null)throw new \DomainException('folder_unavailable');
            $results=[];
            foreach($items as $item){
                $context=$this->inventory->uploadContext($user,$source,$run,$item['uploadId'],UploadTicketPolicy::live());
                [$ticket,$asset]=$context;
                if((int)$ticket['asset_id']!==(int)$item['assetId']||$ticket['status']!=='pending'
                    ||(new UploadTicketPolicy(new \DateTimeImmutable($now,new \DateTimeZone('UTC'))))->expired((string)$ticket['created_at']))
                    throw new \DomainException('upload_ticket_not_found');
                $candidates=$this->candidates($user,$scope,$item['bytes'],$item['sha256']);
                if(count($candidates)>self::MAX_CANDIDATES){$results[]=['assetId'=>$item['assetId'],'decision'=>'unverified','reason'=>'candidate_limit','coverage'=>$this->coverageSummary($resolved)];continue;}
                $valid=[];$candidateChanged=false;
                foreach($candidates as $candidate){$match=$this->validateCandidate($user,$resolved[(int)$candidate['folder_id']]['folder'],$candidate,$item);
                    if($match===null){$candidateChanged=true;continue;}$valid[]=$match;}
                usort($valid,static function(array $a,array $b):int{return strcmp($a['sortPath'],$b['sortPath'])?:($a['folderId']<=>$b['folderId'])?:($a['fileId']<=>$b['fileId']);});
                if($valid!==[]){
                    $best=$valid[0];$this->storeLink($user,$source,(int)$asset['id'],$best,$item,$now);
                    $results[]=['assetId'=>$item['assetId'],'decision'=>'match','reason'=>'exact_match','linked'=>true,
                        'coverage'=>$this->coverageSummary($resolved)];continue;
                }
                $allCurrent=true;foreach($resolved as $data)if(!$data['coverage']['current']){$allCurrent=false;break;}
                if($allCurrent&&!$candidateChanged){$results[]=['assetId'=>$item['assetId'],'decision'=>'no_match','reason'=>'no_exact_match',
                    'coverage'=>$this->coverageSummary($resolved)];}
                else{$results[]=['assetId'=>$item['assetId'],'decision'=>'unverified','reason'=>$candidateChanged?'candidate_changed':$this->firstCoverageReason($resolved),
                    'coverage'=>$this->coverageSummary($resolved)];}
            }
            $response=['protocol'=>1,'results'=>$results];
            $this->fenceScopes($user,$account,$resolved,$now);
            $this->saveRequest($user,$key,$requestHash,$scope,$response,$now);
            return $response;
        });}catch(\Throwable $error){$prior=$this->request($user,$key);if($prior!==null){
            if(!hash_equals((string)$prior['request_hash'],$requestHash))throw new \DomainException('idempotency_conflict');
            if((bool)$prior['revoked'])throw new \DomainException('reconciliation_data_deleted');
            $decoded=json_decode((string)$prior['response_json'],true);if(is_array($decoded))return $decoded;
        }throw $error;}
    }

    private function candidates(string $user,array $folders,int $bytes,string $sha):array{
        $q=$this->db->getQueryBuilder();$folderWhere=[];foreach($folders as $folderId)$folderWhere[]=$q->expr()->eq('folder_id',$q->createNamedParameter((int)$folderId,IQueryBuilder::PARAM_INT));
        $q->select('*')->from('apc_recon_fingerprints')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('bytes',$q->createNamedParameter($bytes,IQueryBuilder::PARAM_INT)),
            $q->expr()->eq('sha256',$q->createNamedParameter($sha)),
            $q->expr()->orX(...$folderWhere))->setMaxResults(self::MAX_CANDIDATES+1);
        $r=$q->executeQuery();try{return $r->fetchAllAssociative();}finally{$r->closeCursor();}
    }
    private function validateCandidate(string $user,Folder $scope,array $row,array $item):?array{
        try{$nodes=$scope->getById((int)$row['file_id']);if(!is_array($nodes))$nodes=$nodes===null?[]:[$nodes];
            foreach($nodes as $node){if(!$node instanceof File||!$node->isReadable()||!$scope->isSubNode($node))continue;
                $owner=$node->getOwner();if($owner!==null&&$owner->getUID()!==$user)continue;
                $etag=(string)$node->getEtag();if((int)$node->getId()!==(int)$row['file_id']||(int)$node->getSize()!==$item['bytes']
                    ||$etag===''||!hash_equals((string)$row['etag'],$etag))continue;
                $full=(string)$node->getPath();$base=rtrim((string)$scope->getPath(),'/');if(!str_starts_with($full,$base.'/'))continue;
                $relative=substr($full,strlen($base)+1);if(class_exists(\Normalizer::class)){$relative=\Normalizer::normalize($relative,\Normalizer::FORM_C);if(!is_string($relative))return null;}
                else return null;
                return ['folderId'=>(int)$row['folder_id'],'fileId'=>(int)$node->getId(),'etag'=>$etag,'path'=>$full,'sortPath'=>$relative];
            }
        }catch(\Throwable){}return null;
    }
    private function coverage(string $user,int $folderId,array $scope,Folder $folder,string $now):array{
        $state=(string)$scope['coverage_state'];$complete=$state==='complete';$last=(string)($scope['last_complete_scan_at']??'');$scan=null;
        if($complete&&$last!==''){$q=$this->db->getQueryBuilder();$q->select('folder_etag')->from('apc_recon_scan_jobs')->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),$q->expr()->eq('folder_id',$q->createNamedParameter($folderId,IQueryBuilder::PARAM_INT)),
            $q->expr()->eq('state',$q->createNamedParameter('completed')))->orderBy('completed_at','DESC')->setMaxResults(1);$r=$q->executeQuery();try{$scan=$r->fetch()?:null;}finally{$r->closeCursor();}}
        $fresh=false;$reason='catalog_not_ready';
        try{$age=$last===''?PHP_INT_MAX:(new \DateTimeImmutable($now))->getTimestamp()-(new \DateTimeImmutable($last))->getTimestamp();
            $fresh=$complete&&$scan!==null&&(string)$scan['folder_etag']!==''&&(string)$scan['folder_etag']===(string)$folder->getEtag()&&$age>=0&&$age<self::FRESH_SECONDS;
            $reason=!$complete?match($state){'incomplete'=>'catalog_incomplete','failed'=>'catalog_failed','queued','running'=>'catalog_not_ready',default=>'catalog_not_ready'}:
                ($scan===null?'catalog_incomplete':($age<0||$age>=self::FRESH_SECONDS?'catalog_expired':((string)$scan['folder_etag']!==(string)$folder->getEtag()?'catalog_stale':'catalog_stale')));
        }catch(\Throwable){$fresh=false;$reason='catalog_stale';}
        return ['current'=>$fresh,'state'=>$fresh?'complete-current':$state,'reason'=>$reason,'lastCompleteAt'=>$last!==''?$last:null];
    }
    private function coverageSummary(array $resolved):array{$out=[];foreach($resolved as $id=>$d)$out[]=['folderId'=>(int)$id,'state'=>$d['coverage']['state'],'lastCompleteAt'=>$d['coverage']['lastCompleteAt']];return ['folders'=>$out];}
    private function firstCoverageReason(array $resolved):string{foreach($resolved as $d)if(!$d['coverage']['current'])return $d['coverage']['reason'];return 'catalog_stale';}
    private function storeLink(string $user,string $source,int $asset,array $candidate,array $item,string $now):void{
        $q=$this->db->getQueryBuilder();$q->update('apc_external_asset_links')->set('folder_id',$q->createNamedParameter($candidate['folderId'],IQueryBuilder::PARAM_INT))
            ->set('file_id',$q->createNamedParameter($candidate['fileId'],IQueryBuilder::PARAM_INT))->set('bytes',$q->createNamedParameter($item['bytes'],IQueryBuilder::PARAM_INT))
            ->set('sha256',$q->createNamedParameter($item['sha256']))->set('etag',$q->createNamedParameter($candidate['etag']))
            ->set('state',$q->createNamedParameter('active'))->set('updated_at',$q->createNamedParameter($now))->where(
                $q->expr()->eq('user_id',$q->createNamedParameter($user)),$q->expr()->eq('source_id',$q->createNamedParameter($source)),
                $q->expr()->eq('asset_id',$q->createNamedParameter($asset,IQueryBuilder::PARAM_INT)));
        if($q->executeStatement()===0){$i=$this->db->getQueryBuilder();$i->insert('apc_external_asset_links')->values([
            'user_id'=>$i->createNamedParameter($user),'source_id'=>$i->createNamedParameter($source),'asset_id'=>$i->createNamedParameter($asset,IQueryBuilder::PARAM_INT),
            'folder_id'=>$i->createNamedParameter($candidate['folderId'],IQueryBuilder::PARAM_INT),'file_id'=>$i->createNamedParameter($candidate['fileId'],IQueryBuilder::PARAM_INT),
            'bytes'=>$i->createNamedParameter($item['bytes'],IQueryBuilder::PARAM_INT),'sha256'=>$i->createNamedParameter($item['sha256']),
            'etag'=>$i->createNamedParameter($candidate['etag']),'state'=>$i->createNamedParameter('active'),
            'created_at'=>$i->createNamedParameter($now),'updated_at'=>$i->createNamedParameter($now)])->executeStatement();}
    }
    private function saveRequest(string $user,string $key,string $hash,array $scope,array $response,string $now):void{
        $q=$this->db->getQueryBuilder();$q->insert('apc_recon_requests')->values(['user_id'=>$q->createNamedParameter($user),
            'idempotency_key'=>$q->createNamedParameter($key),'request_hash'=>$q->createNamedParameter($hash),
            'folder_ids_json'=>$q->createNamedParameter(json_encode(array_values($scope),JSON_THROW_ON_ERROR)),
            'response_json'=>$q->createNamedParameter(json_encode($response,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)),
            'revoked'=>$q->createNamedParameter(false,IQueryBuilder::PARAM_BOOL),'created_at'=>$q->createNamedParameter($now)])->executeStatement();
    }
    private function fenceScopes(string $user,array $account,array $resolved,string $now):void{
        $a=$this->db->getQueryBuilder();$n=$a->update('apc_reconciliation_users')->set('updated_at',$a->createNamedParameter($now))->where(
            $a->expr()->eq('user_id',$a->createNamedParameter($user)),
            $a->expr()->eq('generation',$a->createNamedParameter((int)$account['generation'],IQueryBuilder::PARAM_INT)),
            $a->expr()->eq('state',$a->createNamedParameter('active')))->executeStatement();
        if($n!==1)throw new \DomainException('deletion_in_progress');
        foreach($resolved as $folderId=>$data){$q=$this->db->getQueryBuilder();$n=$q->update('apc_reconciliation_folders')->set('coverage_state',$q->createNamedParameter((string)$data['rawState']))->where(
            $q->expr()->eq('user_id',$q->createNamedParameter($user)),
            $q->expr()->eq('folder_id',$q->createNamedParameter((int)$folderId,IQueryBuilder::PARAM_INT)),
            $q->expr()->eq('scan_generation',$q->createNamedParameter((int)$data['generation'],IQueryBuilder::PARAM_INT)),
            $q->expr()->eq('state',$q->createNamedParameter('active')))->executeStatement();
            if($n!==1)throw new \DomainException('deletion_in_progress');}
    }
    private function request(string $user,string $key):?array{return $this->row('apc_recon_requests',['user_id'=>$user,'idempotency_key'=>$key]);}
    private function row(string $table,array $where):?array{$q=$this->db->getQueryBuilder();$q->select('*')->from($table);$conditions=[];foreach($where as $k=>$v)$conditions[]=$q->expr()->eq($k,$q->createNamedParameter($v,is_int($v)?IQueryBuilder::PARAM_INT:IQueryBuilder::PARAM_STR));$q->where($q->expr()->andX(...$conditions));$r=$q->executeQuery();try{return $r->fetch()?:null;}finally{$r->closeCursor();}}
    private function lockSource(string $user,string $source):void{$q=$this->db->getQueryBuilder();$q->update('apc_sources')->set('source_id',$q->createNamedParameter($source))->where($q->expr()->eq('user_id',$q->createNamedParameter($user)),$q->expr()->eq('source_id',$q->createNamedParameter($source)))->executeStatement();}
    private function resolveFolder(string $user,int $id):?Folder{try{$nodes=$this->root->getUserFolder($user)->getById($id);if(!is_array($nodes))$nodes=$nodes===null?[]:[$nodes];foreach($nodes as $node){if($node instanceof Folder&&$node->isReadable()){$owner=$node->getOwner();if($owner!==null&&$owner->getUID()===$user)return $node;}}}catch(\Throwable){}return null;}
    private function positiveInt(mixed $v):?int{if((!is_int($v)&&!is_string($v))||!preg_match('/^[1-9][0-9]*$/D',(string)$v))return null;$n=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);return $n===false?null:$n;}
    private static function now():string{return gmdate('Y-m-d\TH:i:s\Z');}
}
