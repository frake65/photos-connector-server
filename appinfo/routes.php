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
    ['name' => 'metadataCatalog#start', 'url' => '/api/v1/catalog/scans', 'verb' => 'POST'],
    ['name' => 'metadataCatalog#status', 'url' => '/api/v1/catalog/scans/{scanId}', 'verb' => 'GET'],
    ['name' => 'reconciliationFolder#index', 'url' => '/api/v1/reconciliation-folders', 'verb' => 'GET'],
    ['name' => 'reconciliationFolder#add', 'url' => '/api/v1/reconciliation-folders', 'verb' => 'POST'],
    ['name' => 'reconciliationFolder#remove', 'url' => '/api/v1/reconciliation-folders/{folderId}', 'verb' => 'DELETE'],
    ['name' => 'reconciliation#startScan', 'url' => '/api/v1/reconciliation-scans', 'verb' => 'POST'],
    ['name' => 'reconciliation#scanStatus', 'url' => '/api/v1/reconciliation-scans/{scanId}', 'verb' => 'GET'],
    ['name' => 'reconciliation#deleteData', 'url' => '/api/v1/reconciliation-data/deletions', 'verb' => 'POST'],
    ['name' => 'reconciliation#deletionStatus', 'url' => '/api/v1/reconciliation-data/deletions/{deletionId}', 'verb' => 'GET'],
    ['name' => 'reconciliation#reconcile', 'url' => '/api/v1/uploads/reconcile', 'verb' => 'POST'],
]];
