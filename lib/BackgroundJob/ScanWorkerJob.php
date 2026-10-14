<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\BackgroundJob;

use OCA\ApplePhotosConnector\Service\ScanJobService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use OCP\Server;

/** One bounded batch per queued job invocation. */
final class ScanWorkerJob extends QueuedJob {
    public function __construct(ITimeFactory $time) { parent::__construct($time); $this->setAllowParallelRuns(true); }
    protected function run($argument): void {
        $scanId=is_array($argument)?($argument['scanId']??null):null;
        if(!is_string($scanId)||!preg_match('/^[0-9a-f-]{36}$/iD',$scanId)) return;
        Server::get(ScanJobService::class)->process($scanId);
    }
}
