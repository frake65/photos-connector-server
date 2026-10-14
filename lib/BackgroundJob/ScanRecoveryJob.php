<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\BackgroundJob;

use OCA\ApplePhotosConnector\Service\ScanJobService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Server;

/** Requeues scans whose worker leases expired after a process interruption. */
final class ScanRecoveryJob extends TimedJob {
    public function __construct(ITimeFactory $time) { parent::__construct($time); $this->setInterval(300); }
    protected function run($argument): void { Server::get(ScanJobService::class)->recoverExpired(); }
}
