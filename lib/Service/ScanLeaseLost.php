<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

/** Signals that another recovery worker owns this scan now. */
final class ScanLeaseLost extends \RuntimeException {}
