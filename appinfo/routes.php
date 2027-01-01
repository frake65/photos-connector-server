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
    ['name' => 'file_check#index', 'url' => '/admin/files', 'verb' => 'GET'],
    ['name' => 'file_check#check', 'url' => '/admin/files/check', 'verb' => 'POST'],
    ['name' => 'file_check#cleanup', 'url' => '/admin/files/cleanup', 'verb' => 'POST'],
    ['name' => 'file_check#exclude', 'url' => '/admin/files/exclude', 'verb' => 'POST'],
    ['name' => 'file_check#readmit', 'url' => '/admin/files/readmit', 'verb' => 'POST'],
    ['name' => 'album_check#index', 'url' => '/admin/albums', 'verb' => 'GET'],
    ['name' => 'album_check#show', 'url' => '/admin/albums/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
    ['name' => 'album_check#repair', 'url' => '/admin/albums/repair', 'verb' => 'POST'],
]];
