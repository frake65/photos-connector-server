<?php
declare(strict_types=1);

// Register a small recovery tick so queued scans and expired worker leases are picked up
// after cron runs, including when a worker process was interrupted after dequeuing a job.
$jobList=\OC::$server->getJobList();
$recoveryJob=\OCA\ApplePhotosConnector\BackgroundJob\ScanRecoveryJob::class;
if(!$jobList->has($recoveryJob,null))$jobList->add($recoveryJob);
$catalogRecoveryJob=\OCA\ApplePhotosConnector\BackgroundJob\MetadataCatalogRecoveryJob::class;
if(!$jobList->has($catalogRecoveryJob,null))$jobList->add($catalogRecoveryJob);
