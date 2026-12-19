<?php
declare(strict_types=1);

// Test-only driver for the production repository's Nextcloud IDBConnection::setValues path.
require_once '/var/www/html/lib/base.php';
require_once '/var/www/html/custom_apps/apple_photos_connector/lib/Db/ExternalFileIndexRepository.php';

$variant = getenv('APC_IT_UPSERT_VARIANT');
if (!in_array($variant, ['a', 'b'], true)) {
    fwrite(STDERR, "Missing test variant\n");
    exit(2);
}

try {
    $repository = new \OCA\ApplePhotosConnector\Db\ExternalFileIndexRepository(
        \OCP\Server::get(\OCP\IDBConnection::class)
    );
    $repository->save('apc_owner', [
        'file_id' => 900000000000,
        'path' => 'APC-Integration/ConcurrentUpsert/synthetic.bin',
        'bytes' => 64,
        'media_type' => 'application/octet-stream',
        'mtime' => 1791936000,
        'etag' => 'synthetic-' . $variant,
        'sha256' => hash('sha256', 'upsert-' . $variant),
        'metadata_json' => null,
        'indexed_at' => gmdate('Y-m-d\TH:i:s\Z'),
    ]);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . "\n");
    exit(1);
}
