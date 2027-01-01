<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

/** The storage root is gone: absence of a single file must not be concluded from it. */
final class StorageUnavailable extends \RuntimeException {}
