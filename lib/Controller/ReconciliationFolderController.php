<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Controller;

use OCA\ApplePhotosConnector\AppInfo\Application;
use OCA\ApplePhotosConnector\Service\ReconciliationFolderService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

final class ReconciliationFolderController extends Controller {
    public function __construct(IRequest $request,private IUserSession $session,private ReconciliationFolderService $folders) {
        parent::__construct(Application::APP_ID,$request);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): JSONResponse {
        $user=$this->user(); if($user===null)return $this->error(401,'authentication_required');
        try{return new JSONResponse(['folders'=>$this->folders->list($user)]);}
        catch(\Throwable){return $this->error(500,'folder_list_failed');}
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function add(): JSONResponse {
        $user=$this->user(); if($user===null)return $this->error(401,'authentication_required');
        $type=strtolower(trim(explode(';',$this->request->getHeader('Content-Type'))[0]));
        if($type!=='application/json')return $this->error(415,'json_required');
        $id=$this->folderId($this->request->getParam('folderId'));
        if($id===null)return $this->error(400,'invalid_folder_id');
        try{return new JSONResponse(['folder'=>$this->folders->add($user,$id)],201);}
        catch(\DomainException){return $this->error(404,'folder_unavailable');}
        catch(\Throwable){return $this->error(500,'folder_add_failed');}
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function remove(string $folderId): JSONResponse {
        $user=$this->user(); if($user===null)return $this->error(401,'authentication_required');
        $id=$this->folderId($folderId);if($id===null)return $this->error(400,'invalid_folder_id');
        try{$this->folders->remove($user,$id);return new JSONResponse(null,204);}
        catch(\DomainException){return $this->error(409,'reconciliation_deletion_in_progress');}
        catch(\Throwable){return $this->error(500,'folder_remove_failed');}
    }

    private function user(): ?string {
        $user=$this->session->getUser();
        if($user===null||!str_starts_with(strtolower($this->request->getHeader('Authorization')),'basic '))return null;
        return $user->getUID();
    }
    private function folderId(mixed $value): ?int {
        if((!is_int($value)&&!is_string($value))||!preg_match('/^[0-9]+$/D',(string)$value))return null;
        $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        return $id===false?null:$id;
    }
    private function error(int $status,string $code): JSONResponse{return new JSONResponse(['error'=>['code'=>$code]],$status);}
}
