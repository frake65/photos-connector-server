<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\BackgroundJob;

use OCA\ApplePhotosConnector\Service\ReconciliationScanService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Server;

/** One bounded fingerprint page per run. */
final class ReconciliationScanWorkerJob extends QueuedJob {
    public function __construct(ITimeFactory $time){parent::__construct($time);$this->setAllowParallelRuns(true);}
    protected function run($argument): void {
        $id=is_array($argument)?($argument['scanId']??null):null;
        if(!is_string($id)||!preg_match('/^[0-9a-f-]{36}$/iD',$id))return;
        Server::get(ReconciliationScanService::class)->process($id);
    }
}
