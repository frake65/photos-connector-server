<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\Db\ReconciliationFolderRepository;
use OCA\ApplePhotosConnector\Db\ReconciliationScanRepository;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

final class ReconciliationFolderService {
    public function __construct(private ReconciliationFolderRepository $folders, private ReconciliationScanRepository $scans, private IRootFolder $root) {}

    public function add(string $user,int $folderId): array {
        if ($user==='' || $folderId<1) throw new \InvalidArgumentException('invalid_folder');
        $folder=$this->resolve($user,$folderId);
        if ($folder===null) throw new \DomainException('folder_unavailable');
        $account=$this->scans->ensureAccount($user,gmdate('Y-m-d\\TH:i:s\\Z'));
        if($account['state']!=='active')throw new \DomainException('reconciliation_deletion_in_progress');
        $this->folders->add($user,$folderId,(int)$account['generation']);
        return $this->present($user,$folderId,$folder);
    }

    public function list(string $user): array {
        $out=[];
        foreach ($this->folders->listIds($user) as $folderId) $out[]=$this->present($user,$folderId,$this->resolve($user,$folderId));
        return $out;
    }

    public function remove(string $user,int $folderId): void {
        if ($user==='' || $folderId<1) throw new \InvalidArgumentException('invalid_folder');
        $this->folders->remove($user,$folderId);
    }

    private function resolve(string $user,int $folderId): ?Folder {
        try {
            $nodes=$this->root->getUserFolder($user)->getById($folderId);
            if (!is_array($nodes)) $nodes=$nodes===null?[]:[$nodes];
            foreach ($nodes as $node) {
                if (!$node instanceof Folder || !$node->isReadable()) continue;
                $owner=$node->getOwner();
                if ($owner!==null && $owner->getUID()===$user) return $node;
            }
        } catch (\Throwable) {}
        return null;
    }

    private function present(string $user,int $folderId,?Folder $folder): array {
        if ($folder===null) return ['folderId'=>$folderId,'state'=>'unavailable','reason'=>'folder_unavailable',
            'coverage'=>['state'=>'stale','lastCompleteScanAt'=>null]];
        try {
            $stored=$this->folders->coverage($user,$folderId)??[];
            return ['folderId'=>$folderId,'state'=>(string)($stored['state']??'active')==='deleting'?'deleting':'available',
                'displayName'=>(string)$folder->getName(),'coverage'=>[
                    'state'=>(string)($stored['coverage_state']??'never'),
                    'lastCompleteScanAt'=>$stored['last_complete_scan_at']??null,
                    'activeScanId'=>$stored['active_scan_id']??null]];
        } catch (\Throwable) { return ['folderId'=>$folderId,'state'=>'unavailable','reason'=>'folder_unavailable',
            'coverage'=>['state'=>'stale','lastCompleteScanAt'=>null]]; }
    }
}
