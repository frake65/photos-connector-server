<?php
declare(strict_types=1);

/** Inventory v2 with scopeFolder: only the chosen destination counts. */
function folderScopeScenarios(): void {
    $key = fn (): string => sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffffff));
    $scan = fn (RetargetFixture $f, ?string $scope, ?array $input = null, ?array $source = null): array =>
        $f->inventory->ingestIdempotent($f->user, $source ?? $f->source, $input ?? $f->input, $key(), $scope);

    $f = new RetargetFixture();
    check($scan($f, null)['assets'][0]['state'] === 'known', 'S1: unscoped inventory still finds the file in the old folder');
    check($scan($f, 'Old')['assets'][0]['state'] === 'known', 'S2: a file inside the scope counts as present');
    $run = $scan($f, 'New');
    check($run['assets'][0]['state'] === 'new' && $run['assets'][0]['upload'] !== null, 'S3: a file outside the scope is uploaded again');
    rejects(fn () => $f->reserve($run, 'Elsewhere/2026/09'), 'S4: a scoped ticket refuses a folder outside its scope');
    $target = $f->reserve($run, 'New/2026/09');
    check($target['state'] === 'present' && ($target['copiedOnServer'] ?? false) === true && $target['path'] === 'New/2026/09/test.jpg' && $f->files->copies === [[$f->old['path'], 'New/2026/09/test.jpg']],
        'S5: the server copies the existing file into the chosen folder instead of asking for an upload');
    $f->ack($run, $target['path']);
    check($f->current()['path'] === 'New/2026/09/test.jpg' && isset($f->files->files[$f->old['path']]), 'S6: completion switches to the new copy and leaves the old file untouched');
    check($scan($f, 'New')['assets'][0]['state'] === 'known', 'S7: the next scoped inventory finds the new copy');
    $row = $f->repo->asset($f->user, $f->source['sourceId'], (int)$f->old['asset_id']);
    check((int)$row['superseded_file_id'] === 100 && (int)$row['nextcloud_file_id'] === 101, 'S12: the replaced file is remembered so album entries can move to the copy');

    // Same content confirmed for another source elsewhere: reused only without scope.
    $other = ['sourceId' => 'c50e8400-e29b-41d4-a716-446655440000', 'name' => 'Other'];
    $input = [['localIdentifier' => 'two', 'filename' => 'copy.jpg', 'mediaType' => 'image']];
    $scoped = $scan($f, 'Fresh', $input, $other);
    $reserved = $f->prepare->prepare($f->user, $other['sourceId'], $scoped['runId'], $scoped['assets'][0]['upload']['uploadId'], 8, hash('sha256', 'ORIGINAL'), 'Fresh/2026/09');
    check($reserved['state'] === 'present' && str_starts_with($reserved['path'], 'Fresh/') && $f->files->copies[1][1] === $reserved['path'],
        'S8: identical content outside the scope is copied into it, not reused in place');

    $g = new RetargetFixture();
    $plain = $scan($g, null, $input, $other);
    $reused = $g->prepare->prepare($g->user, $other['sourceId'], $plain['runId'], $plain['assets'][0]['upload']['uploadId'], 8, hash('sha256', 'ORIGINAL'), 'Fresh/2026/09');
    check(!isset($reused['copiedOnServer']), 'S14: only server copies carry copiedOnServer');
    check($reused['state'] === 'contentAlreadyPresent', 'S9: without scope identical content elsewhere is still reused');

    $c = new RetargetFixture();
    $c->files->copyFailure = true;
    $failed = $scan($c, 'New');
    check($c->reserve($failed, 'New/2026/09')['state'] === 'missing', 'S11: when the server cannot copy, the client uploads');

    $h = new RetargetFixture();
    scopedCopyAlbumScenario($h->pdo);
    rejects(fn () => $scan($h, '../escape'), 'S10: an invalid scope folder is rejected');
}

/** An album entry of the replaced file moves to the copy; other files stay. */
function scopedCopyAlbumScenario(PDO $pdo): void {
    $db = new TestHarness\Connection($pdo);
    $user = 'scope-album-user'; $source = '550e8400-e29b-41d4-a716-'.bin2hex(random_bytes(6));
    $pdo->exec("INSERT INTO apc_sources(user_id,source_id,name,created_at,last_seen_at) VALUES ('$user','$source','Scope','now','now')");
    $pdo->exec("INSERT INTO apc_assets(user_id,source_id,local_identifier,cloud_identifier,filename,media_type,creation_date,first_seen_at,last_seen_at,nextcloud_file_id,nextcloud_path,uploaded_at,superseded_file_id) VALUES ('$user','$source','asset-x','asset-cloud-x','x.jpg','image',NULL,'now','now',77,'New/x.jpg','now',66)");
    $assetId = (int)$pdo->query("SELECT id FROM apc_assets WHERE user_id='$user' AND source_id='$source'")->fetchColumn();
    $pdo->exec("INSERT INTO apc_source_albums(user_id,source_id,name,created_at,last_seen_at,local_identifier,cloud_identifier,parent_local_identifier,kind) VALUES ('$user','$source','Album A','now','now','album-a',NULL,NULL,'album')");
    $albumId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO apc_album_memberships(user_id,source_id,album_id,asset_id,first_seen_at,last_seen_at) VALUES ('$user','$source',$albumId,$assetId,'now','now')");
    $maps = new \OCA\ApplePhotosConnector\Db\AlbumMapRepository($db);
    $mapper = new FakeAlbumMapper(); $mapper->albums[277] = new FakeAlbumInfo(277, $user); $mapper->next = 278;
    $mapper->memberships['277:66'] = true; $mapper->memberships['277:55'] = true;
    $maps->insert(['user_id'=>$user,'source_id'=>$source,'source_album_id'=>$albumId,'source_album_key'=>'local:album-a','nextcloud_album_id'=>277,'display_name'=>'Album A','created_at'=>'now','updated_at'=>'now']);
    $memberships = new \OCA\ApplePhotosConnector\Service\AlbumMembershipService($db, $maps, $mapper, new FakePhotosVersion(), new FakeAlbumRoot(77));
    $memberships->add($albumId, $assetId, $user);
    check(isset($mapper->memberships['277:77']) && !isset($mapper->memberships['277:66']) && isset($mapper->memberships['277:55']),
        'S13: the album shows the copy instead of the replaced file; unrelated entries stay');
}
