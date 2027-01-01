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
    check($target['state'] === 'present' && $target['path'] === 'New/2026/09/test.jpg' && $f->files->copies === [[$f->old['path'], 'New/2026/09/test.jpg']],
        'S5: the server copies the existing file into the chosen folder instead of asking for an upload');
    $f->ack($run, $target['path']);
    check($f->current()['path'] === 'New/2026/09/test.jpg' && isset($f->files->files[$f->old['path']]), 'S6: completion switches to the new copy and leaves the old file untouched');
    check($scan($f, 'New')['assets'][0]['state'] === 'known', 'S7: the next scoped inventory finds the new copy');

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
    check($reused['state'] === 'contentAlreadyPresent', 'S9: without scope identical content elsewhere is still reused');

    $c = new RetargetFixture();
    $c->files->copyFailure = true;
    $failed = $scan($c, 'New');
    check($c->reserve($failed, 'New/2026/09')['state'] === 'missing', 'S11: when the server cannot copy, the client uploads');

    $h = new RetargetFixture();
    rejects(fn () => $scan($h, '../escape'), 'S10: an invalid scope folder is rejected');
}
