<?php
declare(strict_types=1);
/** @var \OCP\IL10N $l */
/** @var array $_ */
style('apple_photos_connector', 'admin');
script('apple_photos_connector', 'admin');
$statuses = [
    'ok' => $l->t('OK'),
    'outdated' => $l->t('Reference outdated'),
    'changed' => $l->t('Changed'),
    'missing' => $l->t('Missing'),
    'error' => $l->t('Not checkable'),
    'unchecked' => $l->t('Unchecked'),
    'not_uploaded' => $l->t('Not uploaded'),
];
$text = [
    'status' => $statuses,
    'detail' => [
        'path' => $l->t('The file was moved or renamed.'),
        'file_id' => $l->t('The file is in place, but Nextcloud gave it a new ID.'),
        'not_relinked' => $l->t('The new location is already assigned to another entry.'),
        'locked' => $l->t('The file is in use. Please try again later.'),
        'user_missing' => $l->t('The account no longer exists.'),
        'storage_unavailable' => $l->t('The storage is not available.'),
        'unreadable' => $l->t('The file could not be read. See the Nextcloud log and server permissions.'),
    ],
    'all' => $l->t('All files'),
    'scopeAll' => $l->t('Applies to all {count} files in this list'),
    'scopeSelected' => $l->t('Applies to the selection ({count})'),
    'foundAt' => $l->t('Found at: {path}'),
    'never' => $l->t('Never'),
    'contentChecked' => $l->t('Content: {date}'),
    'progress' => $l->t('{done} of {total} files checked'),
    'finished' => $l->t('Done. Checked: {done}, references corrected: {repaired}, problems: {problems}'),
    'stopped' => $l->t('Stopped: {done} of {total} files checked. The results so far are saved.'),
    'failed' => $l->t('The request failed after {done} files. Results so far are saved. For very large files use the occ command instead.'),
    'loadFailed' => $l->t('The list could not be loaded.'),
    'empty' => $l->t('No files in this list.'),
    'page' => $l->t('{from}–{to} of {total}'),
    'select' => $l->t('Select {name}'),
];
?>
<div id="apc-files" class="section"
    data-list-url="<?php p($_['listUrl']); ?>"
    data-check-url="<?php p($_['checkUrl']); ?>"
    data-text="<?php p(json_encode($text, JSON_THROW_ON_ERROR)); ?>">
    <h2><?php p($l->t('Check imported files')); ?></h2>
    <p class="settings-hint"><?php p($l->t('Compares the files recorded by Photos Connector with the files that actually exist in Nextcloud. Your files are never changed, moved or deleted.')); ?></p>

    <div class="apc-tiles" role="group" aria-label="<?php p($l->t('Filter by status')); ?>">
        <?php foreach (['' => $l->t('All files')] + $statuses as $status => $label): ?>
        <button type="button" class="apc-tile" data-status="<?php p($status); ?>" aria-pressed="<?php p($status === '' ? 'true' : 'false'); ?>">
            <span class="apc-tile__count">–</span>
            <span class="apc-tile__label"><?php p($label); ?></span>
        </button>
        <?php endforeach; ?>
    </div>

    <div class="apc-filter">
        <label><?php p($l->t('Account')); ?>
            <select class="apc-user">
                <option value=""><?php p($l->t('All accounts')); ?></option>
                <?php foreach ($_['users'] as $user): ?>
                <option value="<?php p($user); ?>"><?php p($user); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label><?php p($l->t('File name or path')); ?>
            <input type="search" class="apc-search" autocomplete="off">
        </label>
    </div>

    <div class="apc-actions">
        <button type="button" class="apc-run" data-mode="quick" title="<?php p($l->t('Checks presence and size only.')); ?>"><?php p($l->t('Quick check')); ?></button>
        <button type="button" class="apc-run" data-mode="full" title="<?php p($l->t('Reads every file and compares its checksum with the original.')); ?>"><?php p($l->t('Check content')); ?></button>
        <button type="button" class="apc-run primary" data-mode="rescan" title="<?php p($l->t('Reads the files from storage again, checks their content and corrects outdated references.')); ?>"><?php p($l->t('Rescan')); ?></button>
        <button type="button" class="apc-stop" hidden><?php p($l->t('Stop')); ?></button>
        <span class="apc-scope"></span>
    </div>
    <progress class="apc-progress" max="1" value="0" hidden></progress>
    <p class="apc-message" role="status" aria-live="polite"></p>

    <div class="apc-table">
        <table>
            <thead><tr>
                <th><input type="checkbox" class="apc-all" aria-label="<?php p($l->t('Select all files on this page')); ?>"></th>
                <th><?php p($l->t('File')); ?></th>
                <th><?php p($l->t('Account')); ?></th>
                <th><?php p($l->t('Size')); ?></th>
                <th><?php p($l->t('Status')); ?></th>
                <th><?php p($l->t('Last checked')); ?></th>
            </tr></thead>
            <tbody></tbody>
        </table>
    </div>
    <div class="apc-pages">
        <button type="button" class="apc-prev" disabled><?php p($l->t('Previous')); ?></button>
        <span class="apc-range"></span>
        <button type="button" class="apc-next" disabled><?php p($l->t('Next')); ?></button>
    </div>

    <details class="apc-help">
        <summary><?php p($l->t('What do the checks and results mean?')); ?></summary>
        <ul>
            <li><strong><?php p($l->t('Quick check')); ?>:</strong> <?php p($l->t('Checks presence and size only.')); ?></li>
            <li><strong><?php p($l->t('Check content')); ?>:</strong> <?php p($l->t('Reads every file and compares its checksum with the original.')); ?></li>
            <li><strong><?php p($l->t('Rescan')); ?>:</strong> <?php p($l->t('Reads the files from storage again, checks their content and corrects outdated references.')); ?></li>
            <li><strong><?php p($statuses['outdated']); ?>:</strong> <?php p($l->t('The original still exists, but was moved, renamed or restored. Rescan corrects this.')); ?></li>
            <li><strong><?php p($statuses['changed']); ?>:</strong> <?php p($l->t('The file no longer matches the imported original, for example because it was edited. It is only reported.')); ?></li>
            <li><strong><?php p($statuses['missing']); ?>:</strong> <?php p($l->t('The file no longer exists. The next import uploads it again if it is still in the photo library.')); ?></li>
        </ul>
        <p><?php p($l->t('For large libraries, run this on the server instead:')); ?> <code>occ apple-photos-connector:files:rescan</code></p>
    </details>
</div>
