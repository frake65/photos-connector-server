<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCP\Files\File;
use OCP\Files\Folder;

/** A bounded single-file primitive; it does not queue work or persist an identity. */
final class CatalogFileFingerprint {
    private const CHUNK_BYTES=1048576;

    /**
     * @return array{status:string,sha256?:string,bytes?:int,etag?:string}
     * A caller must separately fence its database transaction against deletion and lease takeover.
     */
    public function hash(Folder $scope,File $file,int $maxBytes,int $maxSeconds): array {
        if($maxBytes<1||$maxSeconds<1)throw new \InvalidArgumentException('invalid_hash_limits');
        $stream=null;
        try {
            if(!$scope->isReadable()||!$file->isReadable()||!$scope->isSubNode($file))return ['status'=>'unavailable'];
            $before=$this->identity($file);
            if($before['etag']===''||$before['bytes']<0)return ['status'=>'unavailable'];
            if($before['bytes']>$maxBytes)return ['status'=>'too_large'];
            $stream=$file->fopen('rb');
            if(!is_resource($stream))return ['status'=>'unreadable'];
            $ctx=hash_init('sha256');$count=0;$deadline=hrtime(true)+$maxSeconds*1_000_000_000;
            while(!feof($stream)) {
                if(hrtime(true)>$deadline)return ['status'=>'timeout'];
                $chunk=fread($stream,self::CHUNK_BYTES);
                if($chunk===false||($chunk===''&&!feof($stream)))return ['status'=>'unreadable'];
                $count+=strlen($chunk);
                if($count>$maxBytes||$count>$before['bytes'])return ['status'=>'changed'];
                hash_update($ctx,$chunk);
            }
            if(hrtime(true)>$deadline)return ['status'=>'timeout'];
            if($count!==$before['bytes'])return ['status'=>'changed'];
            $nodes=$scope->getById($before['id']);
            if(!is_array($nodes))$nodes=$nodes===null?[]:[$nodes];
            $matching=false;
            foreach($nodes as $node) {
                if($node instanceof File&&$node->isReadable()&&$scope->isSubNode($node)&&$this->identity($node)===$before){$matching=true;break;}
            }
            if(!$matching||!$scope->isReadable())return ['status'=>'changed'];
            return ['status'=>'complete','sha256'=>hash_final($ctx),'bytes'=>$count,'etag'=>$before['etag']];
        } catch(\Throwable) { return ['status'=>'unreadable']; }
        finally { if(is_resource($stream))fclose($stream); }
    }

    private function identity(File $file): array {
        return ['id'=>(int)$file->getId(),'bytes'=>(int)$file->getSize(),'mtime'=>(int)$file->getMTime(),
            'etag'=>(string)$file->getEtag(),'mime'=>(string)$file->getMimeType()];
    }
}
