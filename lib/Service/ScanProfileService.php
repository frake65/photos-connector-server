<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\Db\ScanProfileRepository;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

/** Validates stable folder IDs against the caller's currently visible tree. */
final class ScanProfileService {
    private const METHODS = ['sha256','exif','consistency'];
    public function __construct(private ScanProfileRepository $profiles, private IRootFolder $root) {}

    public function list(string $user): array { return array_map([ScanProfileRepository::class,'present'], $this->profiles->list($user)); }
    public function get(string $user, int $id): ?array { $row=$this->profiles->get($user,$id); return $row ? ScanProfileRepository::present($row) : null; }
    public function create(string $user, array $input): array { $profile=$this->validate($user,$input); $id=$this->profiles->create($user,$profile); return $this->get($user,$id); }
    public function update(string $user,int $id,array $input): ?array { $profile=$this->validate($user,$input); return $this->profiles->update($user,$id,$profile) ? $this->get($user,$id) : null; }
    public function delete(string $user,int $id): bool { return $this->profiles->delete($user,$id); }

    public function visibleFolders(string $user, ?int $parentId = null,int $offset=0,int $limit=100): array {
        if($offset<0||$offset>5000||$limit<1||$limit>100)throw new \InvalidArgumentException('invalid_folder_page');
        $userFolder=$this->root->getUserFolder($user);
        $folder=$userFolder;
        if ($parentId !== null) {
            $nodes=$userFolder->getById($parentId); $nodes=is_array($nodes)?$nodes:($nodes===null?[]:[$nodes]);
            $folder=null;
            foreach($nodes as $node) if($node instanceof Folder){try{if(!$node->isReadable())continue;}catch(\Throwable){continue;}$folder=$node;break;}
            if(!$folder instanceof Folder) throw new \DomainException('folder_unavailable');
        }
        $listing=$folder->getDirectoryListing(); $tooMany=count($listing)>5000;
        $folders=[];
        foreach(array_slice($listing,0,5000) as $node) if($node instanceof Folder){try{if($node->isReadable())$folders[]=$node;}catch(\Throwable){}}
        $items=[]; $pageNodes=array_slice($folders,$offset,$limit);
        foreach($pageNodes as $node) {
            try { $path=(string)$node->getPath(); $base=rtrim((string)$userFolder->getPath(),'/').'/';
                if(!str_starts_with($path,$base)) continue;
                $items[]=['id'=>(int)$node->getId(),'name'=>(string)$node->getName(),
                    'relativePath'=>substr($path,strlen($base)),'hasChildren'=>true];
            } catch(\Throwable) { continue; }
        }
        $next=$offset+count($pageNodes);
        return ['folders'=>$items,'truncated'=>$tooMany,'nextCursor'=>$next<count($folders)?$next:null];
    }

    /** Stored folders are re-resolved at scan start; absolute paths are runtime-only. */
    public function resolveFolders(string $user, array $folderIds): array {
        $userFolder=$this->root->getUserFolder($user); $resolved=[]; $rootPath=rtrim((string)$userFolder->getPath(),'/');
        foreach($folderIds as $id) {
            try{$nodes=$userFolder->getById((int)$id);}
            catch(\InvalidArgumentException){$nodes=[];}
            $nodes=is_array($nodes)?$nodes:($nodes===null?[]:[$nodes]);
            foreach($nodes as $node) if($node instanceof Folder) {
                try{if(!$node->isReadable())continue;}catch(\Throwable){continue;}
                $base=rtrim((string)$userFolder->getPath(),'/').'/'; $path=(string)$node->getPath();
                if($path===$rootPath||!str_starts_with($path,$base)) break;
                $relative=ExternalFileInventoryService::relativePathForProfile((string)$userFolder->getPath(),$path);
                if($relative!=='') $resolved[]=['id'=>(int)$id,'path'=>$relative];
                break;
            }
        }
        return $resolved;
    }

    public function resolveFolder(string $user,int $folderId): ?array {
        $resolved=$this->resolveFolders($user,[$folderId]);
        return $resolved[0]??null;
    }

    private function validate(string $user,array $input): array {
        if(array_diff(array_keys($input),['name','folderIds','includeSubfolders','methods'])!==[]) throw new \InvalidArgumentException('invalid_profile');
        $name=$input['name']??null; $ids=$input['folderIds']??null; $methods=$input['methods']??null; $include=$input['includeSubfolders']??null;
        if($user===''||!is_string($name)||!preg_match('/^(?!\s*$)[^\x00-\x1f\x7f]{1,100}$/us',trim($name))||!is_array($ids)||!array_is_list($ids)||count($ids)<1||count($ids)>100
            ||!is_bool($include)||!is_array($methods)||!array_is_list($methods)) {
            throw new \InvalidArgumentException('invalid_profile');
        }
        $normalizedIds=[];
        foreach($ids as $id) { if(!is_int($id)||$id<1) throw new \InvalidArgumentException('invalid_profile'); $normalizedIds[$id]=$id; }
        $normalizedMethods=[];
        foreach($methods as $method) { if(!is_string($method)||!in_array($method,self::METHODS,true)) throw new \InvalidArgumentException('invalid_profile'); $normalizedMethods[$method]=$method; }
        if($normalizedMethods===[]) throw new \InvalidArgumentException('invalid_profile');
        $resolved=$this->resolveFolders($user,array_values($normalizedIds));
        if(count($resolved)!==count($normalizedIds)) throw new \DomainException('folder_unavailable');
        return ['name'=>trim($name),'folderIds'=>array_values($normalizedIds),'includeSubfolders'=>$include,
            'methods'=>array_values($normalizedMethods),'now'=>gmdate('Y-m-d\TH:i:s\Z')];
    }
}
