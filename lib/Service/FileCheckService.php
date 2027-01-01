<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use OCA\ApplePhotosConnector\Db\ImportRun;
use OCA\ApplePhotosConnector\Db\InventoryRepository;
use OCP\Lock\LockedException;

/**
 * Compares the files recorded in the database with the files in Nextcloud.
 * Never writes, moves or deletes a file; only the app's own references are
 * corrected, and only for a file whose bytes match the imported original.
 */
class FileCheckService {
    public const OK = 'ok';
    /** The original still exists, but under another path or file ID than recorded. */
    public const OUTDATED = 'outdated';
    /** A file exists, but no longer holds the imported bytes. */
    public const CHANGED = 'changed';
    public const MISSING = 'missing';
    /** The check itself could not be completed. */
    public const ERROR = 'error';
    /** Detail of a missing file that can still be restored from the trash. */
    public const TRASH = 'trash';
    public const PROBLEMS = [self::OUTDATED, self::CHANGED, self::MISSING, self::ERROR];

    /** Presence and size, from Nextcloud's file index. */
    public const QUICK = 'quick';
    /** Additionally read and hash the file. */
    public const FULL = 'full';
    /** Refresh Nextcloud's file index from storage, hash, and correct outdated references. */
    public const RESCAN = 'rescan';
    public const MODES = [self::QUICK, self::FULL, self::RESCAN];

    private const CHUNK = 200;
    /** A client may still be working with upload tickets this young. */
    private const IMPORT_SECONDS = 3600;
    /** An asset that was never uploaded counts as abandoned after this time without an import. */
    public const ABANDONED_DAYS = 30;

    public function __construct(
        private FileCheckRepository $checks,
        private InventoryRepository $inventory,
        private UploadedFileLocator $files,
    ) {}

    /**
     * Check assets in ID order until the selection, the item limit or the time
     * budget is exhausted. At least one asset is processed per call.
     *
     * @param ?callable(array, array): void $onResult receives row and result
     * @return array{processed: int, repaired: int, counts: array<string, int>, next: ?int}
     */
    public function run(FileCheckFilter $filter, string $mode, int $after = 0, ?int $limit = null, ?float $seconds = null, ?callable $onResult = null): array {
        if (!in_array($mode, self::MODES, true)) { throw new \InvalidArgumentException('Unknown check mode'); }
        $started = microtime(true);
        $processed = $repaired = 0;
        $counts = array_fill_keys([self::OK, ...self::PROBLEMS, FileCheckFilter::EXCLUDED], 0);
        do {
            $rows = $this->checks->after($filter, $after, self::CHUNK);
            foreach ($rows as $row) {
                if ($processed > 0 && (($limit !== null && $processed >= $limit)
                    || ($seconds !== null && microtime(true) - $started >= $seconds))) {
                    return ['processed' => $processed, 'repaired' => $repaired, 'counts' => $counts, 'next' => $after];
                }
                $result = $this->check($row, $mode);
                // Known to be missing and meant to stay so: not a problem.
                if ($result['status'] === self::MISSING && $row['excluded_at'] !== null) { $result['status'] = FileCheckFilter::EXCLUDED; }
                $after = (int)$row['id'];
                $processed++;
                $repaired += (int)$result['repaired'];
                $counts[$result['status']]++;
                if ($onResult !== null) { $onResult($row, $result); }
            }
        } while (count($rows) === self::CHUNK);
        return ['processed' => $processed, 'repaired' => $repaired, 'counts' => $counts, 'next' => null];
    }

    /**
     * Remove the database entries of files that are really gone. Each file is
     * rescanned first; entries of files that turn up again, cannot be reached,
     * lie in the trash (unless included) or take part in a recent import stay.
     * Never touches a file.
     *
     * @param ?callable(array, string): void $onResult receives row and outcome
     * @return array{processed: int, removed: int, found: int, trash: int, unreachable: int, busy: int, next: ?int}
     */
    public function cleanup(FileCheckFilter $filter, bool $includeTrash = false, bool $dryRun = false, int $after = 0, ?float $seconds = null, ?callable $onResult = null): array {
        return $this->sweep($filter, 'removed', $includeTrash, $dryRun, $after, $seconds, $onResult, fn (array $row): bool =>
            $this->checks->forget($this->inventory, $row, self::IMPORT_SECONDS, fn (string $path): bool => $this->files->exists((string)$row['user_id'], $path)));
    }

    /**
     * Keep imports from uploading missing files again. Searches for each file
     * like cleanup(), but includes the trash: a deleted photo is meant to stay
     * deleted, and the mark is lifted by itself once a check finds the file.
     *
     * @param ?callable(array, string): void $onResult receives row and outcome
     * @return array{processed: int, excluded: int, found: int, trash: int, unreachable: int, busy: int, next: ?int}
     */
    public function exclude(FileCheckFilter $filter, bool $dryRun = false, int $after = 0, ?float $seconds = null, ?callable $onResult = null): array {
        return $this->sweep($filter, 'excluded', true, $dryRun, $after, $seconds, $onResult,
            fn (array $row): bool => $this->checks->exclude($this->inventory, $row, self::IMPORT_SECONDS));
    }

    /**
     * Let imports upload excluded photos again.
     *
     * @return array{processed: int, readmitted: int, next: ?int}
     */
    public function readmit(FileCheckFilter $filter, bool $dryRun = false, int $after = 0, ?float $seconds = null, ?callable $onResult = null): array {
        $filter = new FileCheckFilter($filter->user, $filter->source, FileCheckFilter::EXCLUDED, $filter->search, $filter->assetIds);
        $started = microtime(true);
        $processed = 0;
        do {
            $rows = $this->checks->after($filter, $after, self::CHUNK, false);
            foreach ($rows as $row) {
                if ($processed > 0 && $seconds !== null && microtime(true) - $started >= $seconds) {
                    return ['processed' => $processed, 'readmitted' => $processed, 'next' => $after];
                }
                if (!$dryRun) { $this->checks->readmit($this->inventory, $row); }
                $processed++;
                $after = (int)$row['id'];
                if ($onResult !== null) { $onResult($row, 'readmitted'); }
            }
        } while (count($rows) === self::CHUNK);
        return ['processed' => $processed, 'readmitted' => $processed, 'next' => null];
    }

    /**
     * Search again for every missing file of the selection and apply $action to those that are gone.
     *
     * @param callable(array): bool $action false when an import interfered
     */
    private function sweep(FileCheckFilter $filter, string $done, bool $includeTrash, bool $dryRun, int $after, ?float $seconds, ?callable $onResult, callable $action): array {
        $filter = new FileCheckFilter($filter->user, $filter->source, self::MISSING, $filter->search, $filter->assetIds);
        $started = microtime(true);
        $result = ['processed' => 0, $done => 0, 'found' => 0, 'trash' => 0, 'unreachable' => 0, 'busy' => 0, 'next' => null];
        do {
            $rows = $this->checks->after($filter, $after, self::CHUNK);
            foreach ($rows as $row) {
                if ($result['processed'] > 0 && $seconds !== null && microtime(true) - $started >= $seconds) {
                    return ['next' => $after] + $result;
                }
                // A dry run only reads, so it neither refreshes the index nor corrects references.
                $check = $this->check($row, $dryRun ? self::FULL : self::RESCAN);
                $outcome = match (true) {
                    $check['status'] === self::ERROR => 'unreachable',
                    $check['status'] !== self::MISSING => 'found',
                    $check['detail'] === self::TRASH && !$includeTrash => 'trash',
                    $this->checks->recentImport($row, self::IMPORT_SECONDS) => 'busy',
                    $dryRun => $done,
                    default => $action($row) ? $done : 'busy',
                };
                $result['processed']++;
                $result[$outcome]++;
                $after = (int)$row['id'];
                if ($onResult !== null) { $onResult($row, $outcome); }
            }
        } while (count($rows) === self::CHUNK);
        return $result;
    }

    /** Assets that cleanupAbandoned() would look at. */
    public function countAbandoned(FileCheckFilter $filter): int {
        return $this->checks->countAbandoned($filter, self::abandonedBefore());
    }

    /**
     * Remove entries that were announced by a client but never uploaded, and
     * that no import has included for ABANDONED_DAYS. An entry stays while a
     * file exists at a path reserved for it: its upload may have succeeded
     * without a confirmation. Never touches a file.
     *
     * @param ?callable(array, string): void $onResult receives row and outcome
     * @return array{processed: int, removed: int, found: int, trash: int, unreachable: int, busy: int, next: ?int}
     */
    public function cleanupAbandoned(FileCheckFilter $filter, bool $dryRun = false, int $after = 0, ?float $seconds = null, ?callable $onResult = null): array {
        $before = self::abandonedBefore();
        $started = microtime(true);
        $result = ['processed' => 0, 'removed' => 0, 'found' => 0, 'trash' => 0, 'unreachable' => 0, 'busy' => 0, 'next' => null];
        do {
            $rows = $this->checks->abandoned($filter, $before, $after, self::CHUNK);
            foreach ($rows as $row) {
                if ($result['processed'] > 0 && $seconds !== null && microtime(true) - $started >= $seconds) {
                    return ['next' => $after] + $result;
                }
                $user = (string)$row['user_id'];
                $exists = fn (string $path): bool => $this->files->exists($user, $path);
                try {
                    $paths = array_column($this->inventory->getTargetsForAsset($user, (string)$row['source_id'], (int)$row['id']), 'path');
                    $found = array_filter($paths, $exists) !== [];
                    $outcome = match (true) {
                        $found => 'found',
                        $dryRun => 'removed',
                        default => $this->checks->forgetAbandoned($this->inventory, $row, $before, $exists) ? 'removed' : 'busy',
                    };
                } catch (\OCP\DB\Exception $error) {
                    throw $error;
                } catch (\Throwable) {
                    $outcome = 'unreachable';
                }
                $result['processed']++;
                $result[$outcome]++;
                $after = (int)$row['id'];
                if ($onResult !== null) { $onResult($row, $outcome); }
            }
        } while (count($rows) === self::CHUNK);
        return $result;
    }

    private static function abandonedBefore(): string {
        return (new \DateTimeImmutable('-' . self::ABANDONED_DAYS . ' days', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @return array{status: string, detail: ?string, foundPath: ?string, repaired: bool} */
    public function check(array $row, string $mode): array {
        $hash = $mode !== self::QUICK;
        $assets = [(int)$row['id']];
        $repaired = false;
        try {
            [$status, $detail, $found] = $this->inspect($row, $mode);
            if ($mode === self::RESCAN && $status === self::OUTDATED) {
                $updated = $this->checks->relink($this->inventory, $row, $found['path'], $found['fileId'], $found['replacedFileId'] ?? null);
                if ($updated === null) {
                    $detail = 'not_relinked';
                } else {
                    [$status, $detail, $found, $assets, $repaired] = [self::OK, null, null, $updated, true];
                }
            }
        } catch (\Throwable $error) {
            [$status, $detail, $found] = [self::ERROR, self::reason($error), null];
        }
        $now = ImportRun::now();
        $contentCheckedAt = $hash && in_array($status, [self::OK, self::OUTDATED, self::CHANGED], true) ? $now : null;
        if (!$hash && in_array($status, [self::OK, self::OUTDATED], true)) {
            // Equal size proves nothing about the bytes: keep what the last full check found.
            if ($row['status'] === self::CHANGED && $row['content_checked_at'] !== null) {
                [$status, $detail, $found] = [self::CHANGED, $row['detail'], $row['found_path'] === null ? null : ['path' => $row['found_path']]];
            }
            $contentCheckedAt = $row['content_checked_at'];
        }
        $path = $found['path'] ?? null;
        foreach ($assets as $assetId) {
            $this->checks->record($assetId, (int)$row['target_id'], $status, $detail, $path, $now, $contentCheckedAt);
        }
        if ($row['excluded_at'] !== null && in_array($status, [self::OK, self::OUTDATED, self::CHANGED], true)) { $this->checks->readmit($this->inventory, $row); }
        return ['status' => $status, 'detail' => $detail, 'foundPath' => $path, 'repaired' => $repaired];
    }

    /** @return array{0: string, 1: ?string, 2: ?array} status, detail and the file that was found elsewhere */
    private function inspect(array $row, string $mode): array {
        $user = (string)$row['user_id'];
        $path = (string)$row['path'];
        $fileId = $row['nextcloud_file_id'] === null ? null : (int)$row['nextcloud_file_id'];
        if ($mode === self::RESCAN) { $this->files->refreshIndex($user, $path, $fileId); }
        $candidates = $this->files->candidates($user, $path, $fileId);
        foreach ($candidates as $candidate) {
            if ($mode === self::QUICK) {
                $matches = $candidate['bytes'] === (int)$row['bytes'];
            } else {
                $actual = $this->files->identity($user, $candidate['path']);
                $matches = $actual['bytes'] === (int)$row['bytes'] && hash_equals((string)$row['sha256'], $actual['sha256']);
            }
            if (!$matches) { continue; }
            if ($fileId !== null && $candidate['fileId'] !== $fileId && !in_array($fileId, array_column($candidates, 'fileId'), true)) {
                $candidate['replacedFileId'] = $fileId;
            }
            if ($candidate['path'] !== $path) { return [self::OUTDATED, 'path', $candidate]; }
            if ($candidate['fileId'] !== $fileId || $row['nextcloud_path'] !== $path) { return [self::OUTDATED, 'file_id', $candidate]; }
            return [self::OK, null, null];
        }
        if ($candidates === []) {
            return match ($fileId === null ? null : $this->files->remains($fileId)) {
                null => [self::MISSING, null, null],
                'trash' => [self::MISSING, self::TRASH, null],
                // Known to Nextcloud but out of reach: not proof of a deletion.
                default => [self::ERROR, 'not_reachable', null],
            };
        }
        return [self::CHANGED, null, $candidates[0]['path'] === $path ? null : $candidates[0]];
    }

    private static function reason(\Throwable $error): string {
        return match (true) {
            $error instanceof LockedException => 'locked',
            $error instanceof \OC\User\NoUserException => 'user_missing',
            $error instanceof StorageUnavailable => 'storage_unavailable',
            default => 'unreadable',
        };
    }
}
