<?php
declare(strict_types=1);
return ['routes' => [
    ['name' => 'status#status', 'url' => '/api/v1/status', 'verb' => 'GET'],
    ['name' => 'inventory#create', 'url' => '/api/v1/inventory', 'verb' => 'POST'],
    ['name' => 'inventory#createV2', 'url' => '/api/v2/inventory', 'verb' => 'POST'],
    ['name' => 'upload#complete', 'url' => '/api/v1/uploads/complete', 'verb' => 'POST'],
    ['name' => 'upload#prepare', 'url' => '/api/v1/uploads/prepare', 'verb' => 'POST'],
    ['name' => 'album#inventory', 'url' => '/api/v1/albums/inventory', 'verb' => 'POST'],
    ['name' => 'album#sync', 'url' => '/api/v1/albums/sync', 'verb' => 'POST'],
    ['name' => 'reconciliation#listProfiles', 'url' => '/api/v1/reconciliation/profiles', 'verb' => 'GET'],
    ['name' => 'reconciliation#createProfile', 'url' => '/api/v1/reconciliation/profiles', 'verb' => 'POST'],
    ['name' => 'reconciliation#updateProfile', 'url' => '/api/v1/reconciliation/profiles/{id}', 'verb' => 'PUT'],
    ['name' => 'reconciliation#deleteProfile', 'url' => '/api/v1/reconciliation/profiles/{id}', 'verb' => 'DELETE'],
    ['name' => 'reconciliation#listFolders', 'url' => '/api/v1/reconciliation/folders', 'verb' => 'GET'],
    ['name' => 'reconciliation#startScan', 'url' => '/api/v1/reconciliation/scans', 'verb' => 'POST'],
    ['name' => 'reconciliation#activeScans', 'url' => '/api/v1/reconciliation/scans', 'verb' => 'GET'],
    ['name' => 'reconciliation#scanStatus', 'url' => '/api/v1/reconciliation/scans/{scanId}', 'verb' => 'GET'],
    ['name' => 'reconciliation#cancelScan', 'url' => '/api/v1/reconciliation/scans/{scanId}/cancel', 'verb' => 'POST'],
    ['name' => 'reconciliation#resumeScan', 'url' => '/api/v1/reconciliation/scans/{scanId}/resume', 'verb' => 'POST'],
    ['name' => 'reconciliation#scanResults', 'url' => '/api/v1/reconciliation/scans/{scanId}/results', 'verb' => 'GET'],
    ['name' => 'metadataCatalog#start', 'url' => '/api/v1/catalog/scans', 'verb' => 'POST'],
    ['name' => 'metadataCatalog#status', 'url' => '/api/v1/catalog/scans/{scanId}', 'verb' => 'GET'],
]];
