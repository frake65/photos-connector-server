<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Controller;

use OCA\ApplePhotosConnector\AppInfo\Application;
use OCA\ApplePhotosConnector\Service\ReconciliationDeletionService;
use OCA\ApplePhotosConnector\Service\ReconciliationMatchService;
use OCA\ApplePhotosConnector\Service\ReconciliationScanService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Authenticated APIs for bounded fingerprint scans and user-requested deletion. */
final class ReconciliationController extends Controller {
    public function __construct(IRequest $request,private IUserSession $session,
        private ReconciliationScanService $scans,private ReconciliationDeletionService $deletions,
        private ?ReconciliationMatchService $matches=null){parent::__construct(Application::APP_ID,$request);}

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function reconcile(): JSONResponse {
        $user=$this->user();if($user===null)return $this->error(401,'authentication_required');
        if(!$this->json())return $this->error(415,'json_required');
        if($this->matches===null)return $this->error(501,'reconciliation_unavailable');
        try{return new JSONResponse($this->matches->reconcile($user,$this->request->getParams(),$this->request->getHeader('Idempotency-Key')));}
        catch(\InvalidArgumentException){return $this->error(400,'invalid_request');}
        catch(\DomainException $e){$code=$e->getMessage();return $this->error(match($code){'upload_ticket_not_found','folder_unavailable'=>404,'idempotency_conflict','deletion_in_progress'=>409,'reconciliation_data_deleted'=>410,default=>400},$code);}
        catch(\Throwable){return $this->error(500,'reconciliation_failed');}
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function startScan(): JSONResponse {
        $user=$this->user();if($user===null)return $this->error(401,'authentication_required');
        if(!$this->json())return $this->error(415,'json_required');$p=$this->request->getParams();$folder=$this->id($p['folderId']??null);
        if($folder===null)return $this->error(400,'invalid_folder_id');
        $limits=[];foreach(['batchSize','maxFiles','maxBytes','maxFileBytes','maxSeconds'] as $key)if(array_key_exists($key,$p))$limits[$key]=$p[$key];
        try{return new JSONResponse(['scan'=>$this->scans->start($user,$folder,$limits,$this->optionalKey())],202);}
        catch(\InvalidArgumentException){return $this->error(400,'invalid_scan_request');}
        catch(\DomainException $e){return $this->error($e->getMessage()==='idempotency_conflict'?409:404,$e->getMessage());}
        catch(\Throwable){return $this->error(500,'scan_start_failed');}
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function scanStatus(string $scanId): JSONResponse {
        $user=$this->user();if($user===null)return $this->error(401,'authentication_required');
        if(!preg_match('/^[0-9a-f-]{36}$/iD',$scanId))return $this->error(400,'invalid_scan_id');
        try{$scan=$this->scans->get($user,$scanId);return $scan===null?$this->error(404,'scan_not_found'):new JSONResponse(['scan'=>$scan]);}
        catch(\Throwable){return $this->error(500,'scan_status_failed');}
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function deleteData(): JSONResponse {
        $user=$this->user();if($user===null)return $this->error(401,'authentication_required');
        if(!$this->json())return $this->error(415,'json_required');$p=$this->request->getParams();
        $scope=$p['scope']??null;$folder=null;
        if($scope==='folder'){$folder=$this->id($p['folderId']??null);if($folder===null)return $this->error(400,'invalid_folder_id');}
        elseif($scope!=='all')return $this->error(400,'invalid_delete_scope');
        try{return new JSONResponse(['deletion'=>$this->deletions->start($user,$folder,$this->request->getHeader('Idempotency-Key'))],202);}
        catch(\InvalidArgumentException){return $this->error(400,'invalid_idempotency_key');}
        catch(\DomainException $e){return $this->error($e->getMessage()==='idempotency_conflict'?409:409,$e->getMessage());}
        catch(\Throwable){return $this->error(500,'deletion_start_failed');}
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function deletionStatus(string $deletionId): JSONResponse {
        $user=$this->user();if($user===null)return $this->error(401,'authentication_required');
        if(!preg_match('/^[0-9a-f-]{36}$/iD',$deletionId))return $this->error(400,'invalid_deletion_id');
        try{$job=$this->deletions->get($user,$deletionId);return $job===null?$this->error(404,'deletion_not_found'):new JSONResponse(['deletion'=>$job]);}
        catch(\Throwable){return $this->error(500,'deletion_status_failed');}
    }

    private function user(): ?string {$u=$this->session->getUser();if($u===null||!str_starts_with(strtolower($this->request->getHeader('Authorization')),'basic '))return null;return $u->getUID();}
    private function json(): bool{return strtolower(trim(explode(';',$this->request->getHeader('Content-Type'))[0]))==='application/json';}
    private function optionalKey(): ?string {$key=$this->request->getHeader('Idempotency-Key');return $key===''?null:$key;}
    private function id(mixed $v): ?int {if((!is_int($v)&&!is_string($v))||!preg_match('/^[0-9]+$/D',(string)$v))return null;$i=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);return $i===false?null:$i;}
    private function error(int $status,string $code): JSONResponse{return new JSONResponse(['error'=>['code'=>$code]],$status);}
}
