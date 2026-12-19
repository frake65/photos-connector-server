<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Controller;

use OCA\ApplePhotosConnector\AppInfo\Application;
use OCA\ApplePhotosConnector\Service\ScanJobService;
use OCA\ApplePhotosConnector\Service\ScanProfileService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/** Authenticated v1 API for user-owned scan profiles and reconciliation jobs. */
class ReconciliationController extends Controller {
    public function __construct(IRequest $request,private IUserSession $session,
        private ScanProfileService $profiles,private ScanJobService $scans) {
        parent::__construct(Application::APP_ID,$request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function listProfiles(): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user;
        try{return new JSONResponse(['profiles'=>$this->profiles->list($user)]);}catch(\Throwable){return $this->failure(500,'profile_list_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function createProfile(): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user; if(($bad=$this->requireJson())!==null)return $bad;
        try{return new JSONResponse(['profile'=>$this->profiles->create($user,$this->profileInput())],201);}
        catch(\InvalidArgumentException){return $this->failure(400,'invalid_profile');}
        catch(\DomainException $e){return $this->failure(403,$e->getMessage()==='folder_unavailable'?'folder_unavailable':'profile_unavailable');}
        catch(\Throwable){return $this->failure(500,'profile_create_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function updateProfile(int $id): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user; if(($bad=$this->requireJson())!==null)return $bad;
        try{$profile=$this->profiles->update($user,$id,$this->profileInput(true));return $profile?new JSONResponse(['profile'=>$profile]):$this->failure(404,'profile_not_found');}
        catch(\InvalidArgumentException){return $this->failure(400,'invalid_profile');}
        catch(\DomainException){return $this->failure(403,'folder_unavailable');}
        catch(\Throwable){return $this->failure(500,'profile_update_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function deleteProfile(int $id): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user;
        try{return $this->profiles->delete($user,$id)?new JSONResponse(['deleted'=>true]):$this->failure(404,'profile_not_found');}
        catch(\Throwable){return $this->failure(500,'profile_delete_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function listFolders(): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user;
        $parent=$this->request->getParam('parentId');
        if($parent!==null&&((!is_string($parent)&&!is_int($parent))||!preg_match('/^[0-9]+$/D',(string)$parent)||(int)$parent<1))
            return $this->failure(400,'invalid_folder_id');
        $parentId=$parent===null?null:(int)$parent;
        $offset=$this->request->getParam('offset')??0; $limit=$this->request->getParam('limit')??100;
        if((!is_string($offset)&&!is_int($offset))||!preg_match('/^[0-9]+$/D',(string)$offset)
            ||(!is_string($limit)&&!is_int($limit))||!preg_match('/^[0-9]+$/D',(string)$limit)
            ||(int)$offset>5000||(int)$limit<1||(int)$limit>100)return $this->failure(400,'invalid_pagination');
        try{return new JSONResponse($this->profiles->visibleFolders($user,$parentId,(int)$offset,(int)$limit));}
        catch(\DomainException){return $this->failure(404,'folder_unavailable');}
        catch(\InvalidArgumentException){return $this->failure(400,'invalid_pagination');}
        catch(\Throwable){return $this->failure(500,'folder_list_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function startScan(): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user; if(($bad=$this->requireJson())!==null)return $bad;
        $profileId=$this->request->getParam('profileId'); if(!is_int($profileId)||$profileId<1)return $this->failure(400,'invalid_profile_id');
        try{return new JSONResponse(['scan'=>$this->scans->start($user,$profileId)],202);}
        catch(\OutOfBoundsException){return $this->failure(404,'profile_not_found');}
        catch(\DomainException $e){$code=$e->getMessage();return $this->failure($code==='folder_unavailable'?403:409,$code==='folder_unavailable'?'folder_unavailable':'active_scan_limit');}
        catch(\Throwable){return $this->failure(500,'scan_start_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function activeScans(): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user;
        try{return new JSONResponse(['scans'=>$this->scans->active($user)]);}catch(\Throwable){return $this->failure(500,'scan_list_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function scanStatus(string $scanId): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user;
        try{$scan=$this->scans->get($user,$scanId);return $scan?new JSONResponse(['scan'=>$scan]):$this->failure(404,'scan_not_found');}
        catch(\Throwable){return $this->failure(500,'scan_status_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function cancelScan(string $scanId): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user;
        try{$scan=$this->scans->cancel($user,$scanId);return $scan?new JSONResponse(['scan'=>$scan]):$this->failure(404,'scan_not_found');}
        catch(\Throwable){return $this->failure(500,'scan_cancel_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function resumeScan(string $scanId): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user;
        try{$scan=$this->scans->resume($user,$scanId);return $scan?new JSONResponse(['scan'=>$scan],202):$this->failure(409,'scan_not_resumable');}
        catch(\DomainException){return $this->failure(409,'active_scan_limit');}
        catch(\Throwable){return $this->failure(500,'scan_resume_failed');}
    }
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function scanResults(string $scanId): JSONResponse {
        $user=$this->user(); if($user instanceof JSONResponse)return $user;
        $after=$this->request->getParam('after'); $limit=$this->request->getParam('limit')??50; $category=$this->request->getParam('category');
        if(($after!==null&&(!is_string($after)&&!is_int($after)))||($after!==null&&(!preg_match('/^[0-9]+$/D',(string)$after)||(int)$after<1))
            ||(!is_string($limit)&&!is_int($limit))||!preg_match('/^[0-9]+$/D',(string)$limit)||(int)$limit<1||(int)$limit>100)
            return $this->failure(400,'invalid_pagination');
        if($category!==null&&(!is_string($category)||!in_array($category,['exact','exif'],true)))return $this->failure(400,'invalid_category');
        try{return new JSONResponse($this->scans->results($user,$scanId,$after===null?null:(int)$after,(int)$limit,$category));}
        catch(\OutOfBoundsException){return $this->failure(404,'scan_not_found');}
        catch(\InvalidArgumentException){return $this->failure(400,'invalid_category');}
        catch(\Throwable){return $this->failure(500,'scan_results_failed');}
    }

    private function user(): string|JSONResponse {
        $user=$this->session->getUser();
        if($user===null||!str_starts_with(strtolower($this->request->getHeader('Authorization')),'basic '))return $this->failure(401,'authentication_required');
        return $user->getUID();
    }
    private function requireJson(): ?JSONResponse {
        $contentType=strtolower(trim(explode(';',$this->request->getHeader('Content-Type'))[0]));
        return $contentType==='application/json'?null:$this->failure(415,'json_required');
    }
    private function profileInput(bool $hasRouteId = false): array {
        $params=$this->request->getParams();
        unset($params['_route']);
        if($hasRouteId) unset($params['id']);
        return $params;
    }
    private function failure(int $status,string $code): JSONResponse { return new JSONResponse(['error'=>['code'=>$code]],$status); }
}
