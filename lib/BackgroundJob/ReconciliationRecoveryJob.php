<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\BackgroundJob;

use OCA\ApplePhotosConnector\Service\ReconciliationScanService;
use OCA\ApplePhotosConnector\Service\ReconciliationDeletionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Server;

/** Requeues durable scan jobs after a worker exits or loses its lease. */
final class ReconciliationRecoveryJob extends TimedJob {
    public function __construct(ITimeFactory $time){parent::__construct($time);$this->setInterval(300);}
    protected function run($argument): void {
        Server::get(ReconciliationScanService::class)->recover();
        Server::get(ReconciliationDeletionService::class)->recover();
    }
}
