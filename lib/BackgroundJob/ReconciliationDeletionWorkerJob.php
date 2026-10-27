<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\BackgroundJob;
use OCA\ApplePhotosConnector\Service\ReconciliationDeletionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Server;
/** Deletes at most 100 fingerprint rows in each transaction. */
final class ReconciliationDeletionWorkerJob extends QueuedJob {
    public function __construct(ITimeFactory $time){parent::__construct($time);$this->setAllowParallelRuns(true);}
    protected function run($argument): void {$id=is_array($argument)?($argument['deletionId']??null):null;
        if(!is_string($id)||!preg_match('/^[0-9a-f-]{36}$/iD',$id))return;Server::get(ReconciliationDeletionService::class)->process($id);}
}
