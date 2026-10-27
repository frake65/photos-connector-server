<?php
declare(strict_types=1);

final class FingerprintTestFile implements OCP\Files\File {
    public string $etag='initial';
    public bool $readable=true;
    public bool $changeOnOpen=false;
    public string $path='/alice/files/Synthetic/file.jpg';
    public function __construct(public int $id, public string $content) {}
    public function getId(): int{return $this->id;}
    public function getSize(): int{return strlen($this->content);}
    public function getMTime(): int{return 123;}
    public function getEtag(): string{return $this->etag;}
    public function getMimeType(): string{return 'image/jpeg';}
    public function getPath(): string{return $this->path;}
    public function getOwner(): object{return new class {public function getUID(): string{return 'alice';}};}
    public function isReadable(): bool{return $this->readable;}
    public function fopen(string $mode): mixed {
        if($mode!=='rb')throw new LogicException('unexpected mode');
        $stream=fopen('php://temp','w+b');fwrite($stream,$this->content);rewind($stream);
        if($this->changeOnOpen)$this->etag='changed';
        return $stream;
    }
}
final class FingerprintTestFolder implements OCP\Files\Folder {
    public bool $readable=true;
    public bool $searchFails=false;
    public string $etag='folder-etag';
    public function __construct(public int $id,public string $name,public array $nodes=[],public string $owner='alice') {}
    public function isReadable(): bool{return $this->readable;}
    public function getEtag(): string{return $this->etag;}
    public function getName(): string{return $this->name;}
    public function getPath(): string{return $this->name==='root'?'/alice/files':'/alice/files/'.$this->name;}
    public function isSubNode(object $node): bool{return in_array($node,$this->nodes,true);}
    public function search(OCP\Files\Search\ISearchQuery $query): array {
        if($this->searchFails)throw new RuntimeException('synthetic search error');
        $nodes=$this->nodes;usort($nodes,static fn(object $a,object $b):int=>$a->getId()<=>$b->getId());
        return array_slice($nodes,$query->getOffset(),$query->getLimit());
    }
    public function getById(int $id): array {
        $out=$this->id===$id?[$this]:[];
        foreach($this->nodes as $node)if($node->getId()===$id)$out[]=$node;
        return $out;
    }
    public function getId(): int{return $this->id;}
    public function getOwner(): object{return new class($this->owner) {public function __construct(private string $id){} public function getUID(): string{return $this->id;}};}
}
final class FingerprintTestRoot implements OCP\Files\IRootFolder {
    public function __construct(private array $users) {}
    public function getUserFolder(string $user): FingerprintTestFolder {
        if(!isset($this->users[$user]))throw new RuntimeException('missing user');
        return $this->users[$user];
    }
}

function fingerprintFoundationScenarios(TestHarness\Connection $db): void {
    $aliceFolder=new FingerprintTestFolder(42,'Synthetic');
    $bobFolder=new FingerprintTestFolder(42,'Other',[],'bob');
    $root=new FingerprintTestRoot(['alice'=>new FingerprintTestFolder(1,'root',[$aliceFolder]),
        'bob'=>new FingerprintTestFolder(2,'root',[$bobFolder])]);
    $repo=new OCA\ApplePhotosConnector\Db\ReconciliationFolderRepository($db);
    $service=new OCA\ApplePhotosConnector\Service\ReconciliationFolderService($repo,new OCA\ApplePhotosConnector\Db\ReconciliationScanRepository($db),$root);
    $service->add('alice',42);$service->add('alice',42);$service->add('bob',42);
    check(count($service->list('alice'))===1&&$service->list('alice')[0]['displayName']==='Synthetic',
        'FP1: selected folders are idempotent and owner scoped');
    $aliceFolder->readable=false;
    check($service->list('alice')[0]['state']==='unavailable'&&!isset($service->list('alice')[0]['displayName']),
        'FP2: access loss hides stale folder name');
    try{$service->add('alice',999);throw new LogicException('inaccessible folder accepted');}catch(DomainException){}
    $service->remove('alice',42);$service->remove('alice',42);
    check($service->list('alice')===[]&&count($service->list('bob'))===1,'FP3: removal is idempotent and isolated by owner');
    $request=new class implements OCP\IRequest {
        public array $headers=['Authorization'=>'Basic test','Content-Type'=>'application/json'];
        public array $params=['folderId'=>42];
        public function getHeader(string $name): string{return $this->headers[$name]??'';}
        public function getParam(string $name): mixed{return $this->params[$name]??null;}
        public function getParams(): array{return $this->params;}
    };
    $session=new class implements OCP\IUserSession {
        public function getUser(): mixed{return new class {public function getUID(): string{return 'alice';}};}
    };
    $controller=new OCA\ApplePhotosConnector\Controller\ReconciliationFolderController($request,$session,$service);
    unset($request->headers['Authorization']);
    check($controller->index()->getStatus()===401,'FP3a: folder API requires authentication');
    $request->headers['Authorization']='Basic test';$aliceFolder->readable=true;
    check($controller->add()->getStatus()===201&&count($controller->index()->getData()['folders'])===1,
        'FP3b: owner can add and list an authorized folder');
    check($controller->remove('42')->getStatus()===204&&$controller->remove('42')->getStatus()===204,
        'FP3c: removing a picker entry is idempotent');
    $request->params['folderId']=999;
    check($controller->add()->getStatus()===404,'FP3d: API does not register a folder outside the user root');
    $foreign=new FingerprintTestFolder(43,'Shared',[],'bob');
    $otherRoot=new FingerprintTestRoot(['alice'=>new FingerprintTestFolder(1,'root',[$foreign])]);
    $personalService=new OCA\ApplePhotosConnector\Service\ReconciliationFolderService($repo,new OCA\ApplePhotosConnector\Db\ReconciliationScanRepository($db),$otherRoot);
    try{$personalService->add('alice',43);throw new LogicException('foreign folder accepted');}catch(DomainException){}
    check(true,'FP3e: accessible foreign-owned folders are not treated as personal folders');
    $file=new FingerprintTestFile(7,'synthetic data');$folder=new FingerprintTestFolder(12,'scope',[$file]);
    $hasher=new OCA\ApplePhotosConnector\Service\CatalogFileFingerprint();
    $result=$hasher->hash($folder,$file,1024,10);
    check($result['status']==='complete'&&$result['sha256']===hash('sha256','synthetic data')&&$result['bytes']===14,
        'FP4: streaming hash uses all bytes');
    $file->changeOnOpen=true;
    check($hasher->hash($folder,$file,1024,10)['status']==='changed','FP5: changed ETag discards digest');
    $file->changeOnOpen=false;$file->etag='initial';
    check($hasher->hash($folder,$file,5,10)['status']==='too_large','FP6: configured file cap is enforced');
    $file->readable=false;
    check($hasher->hash($folder,$file,1024,10)['status']==='unavailable','FP7: unreadable file cannot yield a fingerprint');
}
