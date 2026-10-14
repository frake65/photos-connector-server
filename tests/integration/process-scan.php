<?php
declare(strict_types=1);

// Test-only process entrypoint for simultaneous calls to the production scan service.
require_once '/var/www/html/lib/base.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'OCA\\ApplePhotosConnector\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = '/var/www/html/custom_apps/apple_photos_connector/lib/'
        . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

$scanId = getenv('APC_IT_SCAN_ID');
if (!is_string($scanId) || !preg_match('/^[0-9a-f-]{36}$/iD', $scanId)) {
    fwrite(STDERR, "Missing or invalid scan ID\n");
    exit(2);
}

try {
    \OCP\Server::get(\OCA\ApplePhotosConnector\Service\ScanJobService::class)->process($scanId);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . "\n");
    exit(1);
}
