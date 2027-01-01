<?php
declare(strict_types=1);
/** @var \OCP\IL10N $l */
/** @var array $_ */
style('apple_photos_connector', 'admin');
script('apple_photos_connector', 'shared');
script('apple_photos_connector', 'admin');
script('apple_photos_connector', 'albums');
$statuses = [
    'ok' => $l->t('OK'),
    'outdated' => $l->t('Reference outdated'),
    'changed' => $l->t('Changed'),
    'missing' => $l->t('Missing'),
    'error' => $l->t('Not checkable'),
    'unchecked' => $l->t('Unchecked'),
    'not_uploaded' => $l->t('Not uploaded'),
    'excluded' => $l->t('Not imported again'),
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
        'not_reachable' => $l->t('The file still exists in Nextcloud, but the account cannot reach it, for example because a storage is not connected.'),
        'trash' => $l->t('The file is in the trash.'),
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
    'title' => [
        'cleanup' => $l->t('Clean up database entries'),
        'exclude' => $l->t('Do not import missing photos again'),
        'readmit' => $l->t('Allow import again'),
    ],
    'confirm' => [
        'cleanup' => $l->t('Remove entries'),
        'exclude' => $l->t('Do not import again'),
        'readmit' => $l->t('Allow import again'),
    ],
    'excludeSelected' => $l->t('Keep later imports from uploading the selected entries with status “Missing” ({count}) again?'),
    'excludeAll' => $l->t('Keep later imports from uploading all entries with status “Missing” in this list ({count}) again?'),
    'excludeDone' => $l->t('Done. Marked: {removed}, unchanged: {kept}'),
    'excludeStopped' => $l->t('Stopped. Marked: {removed}, unchanged: {kept}'),
    'excludeFailed' => $l->t('The request failed. Marked: {removed}, unchanged: {kept}'),
    'readmitSelected' => $l->t('Allow the import of the selected photos ({count}) again?'),
    'readmitAll' => $l->t('Allow the import of all photos in this list ({count}) again?'),
    'readmitDone' => $l->t('Done. Import allowed again: {removed}'),
    'readmitStopped' => $l->t('Stopped. Import allowed again: {removed}'),
    'readmitFailed' => $l->t('The request failed. Import allowed again: {removed}'),
    'cleanupSelected' => $l->t('Remove the selected entries with status “Missing” ({count}) from the database?'),
    'cleanupAll' => $l->t('Remove all entries with status “Missing” in this list ({count}) from the database?'),
    'cleanupAbandoned' => $l->t('Remove the entries in this list that were never uploaded and have not been part of an import for 30 days ({count}) from the database?'),
    'cleanupProgress' => $l->t('{done} of {total} entries processed'),
    'cleanupDone' => $l->t('Done. Removed: {removed}, kept: {kept}'),
    'cleanupStopped' => $l->t('Stopped. Removed: {removed}, kept: {kept}'),
    'cleanupFailed' => $l->t('The request failed. Removed: {removed}, kept: {kept}'),
    'kept' => [
        'found' => $l->t('file found again: {count}'),
        'trash' => $l->t('in the trash: {count}'),
        'unreachable' => $l->t('could not be checked: {count}'),
        'busy' => $l->t('part of an import within the last hour: {count}'),
    ],
    'loadFailed' => $l->t('The list could not be loaded.'),
    'empty' => $l->t('No files in this list.'),
    'page' => $l->t('{from}–{to} of {total}'),
    'select' => $l->t('Select {name}'),
];
$albumStatuses = [
    'ok' => $l->t('OK'),
    'incomplete' => $l->t('Incomplete'),
    'missing' => $l->t('Album missing'),
    'pending' => $l->t('Creation interrupted'),
    'not_synced' => $l->t('Never synced'),
];
$albumText = [
    'status' => $albumStatuses,
    'photo' => [
        'missing' => $l->t('Not in the album'),
        'outdated' => $l->t('The album shows a replaced file'),
        'file_problem' => $l->t('The file is missing or was moved. Rescan it under “Files” first.'),
        'not_uploaded' => $l->t('Not uploaded'),
    ],
    'empty' => $l->t('No albums in this list.'),
    'loadFailed' => $text['loadFailed'],
    'unavailable' => $l->t('Albums can only be checked when Nextcloud Photos 7.0.0 or 8.0.0 is enabled.'),
    'page' => $text['page'],
    'select' => $text['select'],
    'selection' => $text['scopeSelected'],
    'noSelection' => $l->t('Select the albums to repair'),
    'missingPhotos' => $l->t('{count} missing'),
    'outdatedPhotos' => $l->t('{count} outdated'),
    'notUploaded' => $l->t('{count} not uploaded'),
    'details' => $l->t('Show photos'),
    'photosName' => $l->t('In Nextcloud: {name}'),
    'more' => $l->t('Only the first {count} photos are shown.'),
    'running' => $l->t('Repairing … {added} photos added or corrected'),
    'finished' => $l->t('Done. Albums created: {created}, photos added or corrected: {added}, failed: {failed}'),
    'failed' => $l->t('The request failed. Photos added or corrected so far: {added}'),
];
?>
<div class="apc-tabs section" role="tablist" aria-label="Photos Connector">
    <button type="button" role="tab" class="apc-tab" id="apc-tab-files" aria-controls="apc-files" aria-selected="true"><?php p($l->t('Files')); ?></button>
    <button type="button" role="tab" class="apc-tab" id="apc-tab-albums" aria-controls="apc-albums" aria-selected="false" tabindex="-1"><?php p($l->t('Albums')); ?></button>
</div>
<div id="apc-files" class="section apc-panel" role="tabpanel" aria-labelledby="apc-tab-files"
    data-list-url="<?php p($_['listUrl']); ?>"
    data-cleanup-url="<?php p($_['cleanupUrl']); ?>"
    data-exclude-url="<?php p($_['excludeUrl']); ?>"
    data-readmit-url="<?php p($_['readmitUrl']); ?>"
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
        <button type="button" class="apc-cleanup" disabled title="<?php p($l->t('Removes the database entries of missing files, or in the list “Not uploaded” those of abandoned uploads.')); ?>"><?php p($l->t('Clean up')); ?></button>
        <button type="button" class="apc-exclude" disabled title="<?php p($l->t('Keeps later imports from uploading missing photos again.')); ?>"><?php p($l->t('Do not import again')); ?></button>
        <button type="button" class="apc-readmit" hidden><?php p($l->t('Allow import again')); ?></button>
        <button type="button" class="apc-stop" hidden><?php p($l->t('Stop')); ?></button>
        <span class="apc-scope"></span>
    </div>
    <dialog class="apc-dialog" aria-labelledby="apc-dialog-title">
        <h3 id="apc-dialog-title"></h3>
        <p class="apc-dialog__question"></p>
        <div data-action="cleanup">
            <p><?php p($l->t('Nextcloud is searched for each file again first. Only database entries are removed, including the album memberships stored for them. This cannot be undone.')); ?></p>
            <p><?php p($l->t('Photos that are still in the photo library are uploaded again when they are part of a later import.')); ?></p>
            <label class="apc-trash-option"><input type="checkbox" class="apc-trash"> <?php p($l->t('Also remove entries of files in the trash')); ?></label>
        </div>
        <div data-action="exclude">
            <p><?php p($l->t('Nextcloud is searched for each file again first. Entries of files that are really gone, or in the trash, are marked. Later imports then skip these photos, even if they are still in the photo library, and for iCloud Photos also from other devices of the account.')); ?></p>
            <p><?php p($l->t('You can undo this at any time in the list “Not imported again”.')); ?></p>
        </div>
        <div data-action="readmit">
            <p><?php p($l->t('The next import that includes these photos uploads them again.')); ?></p>
        </div>
        <div class="apc-actions">
            <button type="button" class="apc-cancel"><?php p($l->t('Cancel')); ?></button>
            <button type="button" class="apc-confirm primary"></button>
        </div>
    </dialog>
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
            <li><strong><?php p($l->t('Clean up')); ?>:</strong> <?php p($l->t('Removes the database entries of missing files, or in the list “Not uploaded” those of abandoned uploads.')); ?></li>
            <li><strong><?php p($statuses['outdated']); ?>:</strong> <?php p($l->t('The original still exists, but was moved, renamed or restored. Rescan corrects this.')); ?></li>
            <li><strong><?php p($statuses['changed']); ?>:</strong> <?php p($l->t('The file no longer matches the imported original, for example because it was edited. It is only reported.')); ?></li>
            <li><strong><?php p($statuses['missing']); ?>:</strong> <?php p($l->t('The file no longer exists. The next import uploads it again if it is still in the photo library.')); ?></li>
            <li><strong><?php p($statuses['excluded']); ?>:</strong> <?php p($l->t('The file no longer exists, and later imports skip the photo. This ends when you allow the import again or the file turns up again, for example from the trash.')); ?></li>
            <li><strong><?php p($statuses['not_uploaded']); ?>:</strong> <?php p($l->t('The app announced the photo, but its upload was never confirmed. The next import that includes it catches up. Entries without an import for 30 days can be cleaned up.')); ?></li>
        </ul>
        <p><?php p($l->t('For large libraries, run this on the server instead:')); ?> <code>occ apple-photos-connector:files:rescan</code></p>
    </details>
</div>
<div id="apc-albums" class="section apc-panel" role="tabpanel" aria-labelledby="apc-tab-albums" hidden
    data-list-url="<?php p($_['albumsUrl']); ?>"
    data-repair-url="<?php p($_['repairUrl']); ?>"
    data-text="<?php p(json_encode($albumText, JSON_THROW_ON_ERROR)); ?>">
    <h2><?php p($l->t('Check albums')); ?></h2>
    <p class="settings-hint"><?php p($l->t('Compares the albums transferred from Apple Photos with the albums in Nextcloud Photos. Nothing is changed until you repair selected albums.')); ?></p>

    <div class="apc-tiles" role="group" aria-label="<?php p($l->t('Filter by status')); ?>">
        <?php foreach (['' => $l->t('All albums')] + $albumStatuses as $status => $label): ?>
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
        <label><?php p($l->t('Album name')); ?>
            <input type="search" class="apc-search" autocomplete="off">
        </label>
    </div>

    <div class="apc-actions">
        <button type="button" class="apc-reload"><?php p($l->t('Check again')); ?></button>
        <button type="button" class="apc-repair primary" disabled><?php p($l->t('Repair selected')); ?></button>
        <span class="apc-scope"></span>
    </div>
    <p class="apc-hint apc-sub"><?php p($l->t('Repairing recreates missing albums and adds missing photos again. Nextcloud does not record whether someone removed them on purpose, so select only albums you want back.')); ?></p>
    <p class="apc-message" role="status" aria-live="polite"></p>

    <div class="apc-table">
        <table>
            <thead><tr>
                <th><input type="checkbox" class="apc-all" aria-label="<?php p($l->t('Select all repairable albums on this page')); ?>"></th>
                <th><?php p($l->t('Album')); ?></th>
                <th><?php p($l->t('Account')); ?></th>
                <th><?php p($l->t('Photos')); ?></th>
                <th><?php p($l->t('Status')); ?></th>
                <th></th>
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
        <summary><?php p($l->t('What do the results mean?')); ?></summary>
        <ul>
            <li><strong><?php p($albumStatuses['incomplete']); ?>:</strong> <?php p($l->t('Imported photos are not in the Nextcloud album, or the album still shows a replaced file.')); ?></li>
            <li><strong><?php p($albumStatuses['missing']); ?>:</strong> <?php p($l->t('The assigned Nextcloud album no longer exists.')); ?></li>
            <li><strong><?php p($albumStatuses['pending']); ?>:</strong> <?php p($l->t('Creating the Nextcloud album was interrupted. This is only reported, because a repair could create a second album.')); ?></li>
            <li><strong><?php p($albumStatuses['not_synced']); ?>:</strong> <?php p($l->t('The album was transferred but never synced with Nextcloud. Sync it from the app.')); ?></li>
        </ul>
        <p><?php p($l->t('Rescan the files first if files were moved or restored. Photos removed from an album in Apple Photos are not detected.')); ?></p>
        <p><code>occ apple-photos-connector:album:check</code> · <code>occ apple-photos-connector:album:repair</code></p>
    </details>
</div>
