<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

/** Albums cannot be checked because a supported Photos app is not enabled. */
final class PhotosUnavailable extends \RuntimeException {}
