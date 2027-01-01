<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCA\ApplePhotosConnector\Service\FileCheckFilter;
use OCA\ApplePhotosConnector\Service\FileCheckService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Administrator view across all users: imported assets, their current file and its last check. */
class FileCheckRepository {
    public function __construct(private IDBConnection $db) {}

    /** @return array<string, int> number of assets per status, every status present */
    public function summary(FileCheckFilter $filter): array {
        $counts = array_fill_keys(FileCheckFilter::STATUSES, 0);
        $qb = $this->query($filter, true);
        $qb->select('c.status')->selectAlias($qb->func()->count('*'), 'amount')->groupBy('c.status');
        foreach ($this->fetch($qb) as $row) { $counts[$row['status'] ?? FileCheckFilter::UNCHECKED] = (int)$row['amount']; }
        $counts[FileCheckFilter::NOT_UPLOADED] = $this->count($filter) - $this->count($filter, true);
        return $counts;
    }

    /** @param bool $checkable only assets that have a current file mapping */
    public function count(FileCheckFilter $filter, bool $checkable = false): int {
        $qb = $this->query($filter, $checkable);
        $qb->selectAlias($qb->func()->count('*'), 'amount');
        return (int)($this->fetch($qb)[0]['amount'] ?? 0);
    }

    public function page(FileCheckFilter $filter, int $offset, int $limit): array {
        $qb = $this->columns($this->query($filter, false));
        $qb->orderBy('a.id', 'ASC')->setFirstResult($offset)->setMaxResults($limit);
        return $this->fetch($qb);
    }

    /** Next checkable assets after a cursor; stays correct while statuses change. */
    public function after(FileCheckFilter $filter, int $assetId, int $limit): array {
        $qb = $this->query($filter, true, $assetId);
        $this->columns($qb)->orderBy('a.id', 'ASC')->setMaxResults($limit);
        return $this->fetch($qb);
    }

    /** @return list<string> */
    public function users(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('user_id')->from('apc_sources')->groupBy('user_id')->orderBy('user_id', 'ASC');
        return array_map(strval(...), array_column($this->fetch($qb), 'user_id'));
    }

    public function record(int $assetId, int $targetId, string $status, ?string $detail, ?string $foundPath, string $checkedAt, ?string $contentCheckedAt): void {
        $values = ['upload_target_id' => $targetId, 'status' => $status, 'detail' => $detail, 'found_path' => $foundPath,
            'checked_at' => $checkedAt, 'content_checked_at' => $contentCheckedAt];
        if ($this->updateCheck($assetId, $values) > 0) { return; }
        try {
            $qb = $this->db->getQueryBuilder();
            $row = ['asset_id' => $this->parameter($qb, $assetId)];
            foreach ($values as $column => $value) { $row[$column] = $this->parameter($qb, $value); }
            $qb->insert('apc_file_checks')->values($row)->executeStatement();
        } catch (\Throwable $error) {
            // A concurrent check inserted the row first.
            if ($this->updateCheck($assetId, $values) === 0) { throw $error; }
        }
    }

    /**
     * Follow a verified file: the target keeps its identity and content, only
     * its location changes. Every asset using this target is updated with it.
     *
     * @param ?int $replacedFileId former file that no longer exists; the album
     *   check and sync then replace its album entries
     * @return list<int>|null updated assets, or null when the mapping changed
     *   meanwhile or the new path already belongs to another target
     */
    public function relink(InventoryRepository $inventory, array $row, string $path, int $fileId, ?int $replacedFileId = null): ?array {
        $targetId = (int)$row['target_id'];
        $user = (string)$row['user_id'];
        return $inventory->transaction(function () use ($inventory, $row, $targetId, $user, $path, $fileId, $replacedFileId): ?array {
            // Same lock as inventories and uploads of these sources; fixed order avoids deadlocks.
            $sources = array_unique([(string)$row['source_id'], (string)$row['target_source_id']]);
            sort($sources);
            foreach ($sources as $source) { $inventory->lockSource($user, $source); }
            $qb = $this->db->getQueryBuilder();
            $qb->select('path')->from('apc_upload_targets')->where($qb->expr()->eq('id', $this->parameter($qb, $targetId)));
            $assets = $this->assetsOf($user, $targetId);
            if (($this->fetch($qb)[0]['path'] ?? null) !== $row['path'] || !in_array((int)$row['id'], $assets, true)) { return null; }
            if ($path !== $row['path']) {
                if ($inventory->targetPathReserved($user, $path)) { return null; }
                $inventory->updateOwned('apc_upload_targets', $user, 'id', $targetId, ['path' => $path, 'path_key' => hash('sha256', $path)]);
            }
            $inventory->updateOwned('apc_assets', $user, 'current_upload_target_id', $targetId, ['nextcloud_path' => $path, 'nextcloud_file_id' => $fileId]
                + ($replacedFileId === null ? [] : ['superseded_file_id' => $replacedFileId]));
            $qb = $this->db->getQueryBuilder();
            $qb->update('apc_content_targets')->set('nextcloud_file_id', $this->parameter($qb, $fileId))
                ->where($qb->expr()->eq('upload_target_id', $this->parameter($qb, $targetId)))->executeStatement();
            return $assets;
        });
    }

    /** Whether a recent inventory asked the client to upload this asset and has no answer yet. */
    public function recentImport(array $row, int $seconds): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('created_at')->from('apc_uploads')->where(
            $qb->expr()->eq('asset_id', $this->parameter($qb, (int)$row['id'])),
            $qb->expr()->eq('status', $this->parameter($qb, 'pending'))
        );
        foreach ($this->fetch($qb) as $ticket) {
            if ((new \DateTimeImmutable((string)$ticket['created_at'], new \DateTimeZone('UTC')))->getTimestamp() > time() - $seconds) { return true; }
        }
        return false;
    }

    /**
     * Forget an asset whose file is gone, with its album memberships, tickets
     * and upload targets. Targets of files that still exist, and targets other
     * assets use, stay: they let a later import recognize identical content.
     *
     * @param callable(string): bool $exists
     * @return bool false when the mapping changed or an import started meanwhile
     */
    public function forget(InventoryRepository $inventory, array $row, int $importSeconds, callable $exists): bool {
        $assetId = (int)$row['id'];
        $targetId = (int)$row['target_id'];
        $user = (string)$row['user_id'];
        $source = (string)$row['source_id'];
        return $inventory->transaction(function () use ($inventory, $row, $importSeconds, $exists, $assetId, $targetId, $user, $source): bool {
            $sources = array_unique([$source, (string)$row['target_source_id']]);
            sort($sources);
            foreach ($sources as $locked) { $inventory->lockSource($user, $locked); }
            if (!in_array($assetId, $this->assetsOf($user, $targetId), true) || $this->recentImport($row, $importSeconds)) { return false; }
            $targets = array_column($inventory->getTargetsForAsset($user, $source, $assetId), 'path', 'id');
            $targets[$targetId] = (string)$row['path'];
            $this->delete('apc_assets', 'id', $assetId);
            foreach (['apc_file_checks', 'apc_album_memberships', 'apc_uploads'] as $table) { $this->delete($table, 'asset_id', $assetId); }
            foreach ($targets as $id => $path) {
                if ($this->assetsOf($user, (int)$id) !== [] || $exists((string)$path)) { continue; }
                $contents = $this->column('apc_content_targets', 'content_id', 'upload_target_id', (int)$id);
                $this->delete('apc_content_targets', 'upload_target_id', (int)$id);
                $this->delete('apc_upload_targets', 'id', (int)$id);
                foreach ($contents as $content) {
                    if ($this->column('apc_content_targets', 'id', 'content_id', $content) === []) { $this->delete('apc_content_identities', 'id', $content); }
                }
            }
            return true;
        });
    }

    private function delete(string $table, string $column, int $value): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($table)->where($qb->expr()->eq($column, $this->parameter($qb, $value)))->executeStatement();
    }

    /** @return list<int> */
    private function column(string $table, string $select, string $column, int $value): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select($select)->from($table)->where($qb->expr()->eq($column, $this->parameter($qb, $value)));
        return array_map(intval(...), array_column($this->fetch($qb), $select));
    }

    /** @return list<int> */
    private function assetsOf(string $user, int $targetId): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('apc_assets')->where(
            $qb->expr()->eq('user_id', $this->parameter($qb, $user)),
            $qb->expr()->eq('current_upload_target_id', $this->parameter($qb, $targetId))
        );
        return array_map(intval(...), array_column($this->fetch($qb), 'id'));
    }

    private function updateCheck(int $assetId, array $values): int {
        $qb = $this->db->getQueryBuilder();
        $qb->update('apc_file_checks');
        foreach ($values as $column => $value) { $qb->set($column, $this->parameter($qb, $value)); }
        return $qb->where($qb->expr()->eq('asset_id', $this->parameter($qb, $assetId)))->executeStatement();
    }

    private function query(FileCheckFilter $filter, bool $checkable, int $afterId = 0): mixed {
        $qb = $this->db->getQueryBuilder();
        $e = $qb->expr();
        $qb->from('apc_assets', 'a')
            ->leftJoin('a', 'apc_upload_targets', 't', $e->eq('a.current_upload_target_id', 't.id'))
            ->leftJoin('a', 'apc_sources', 's', $e->andX($e->eq('a.user_id', 's.user_id'), $e->eq('a.source_id', 's.source_id')))
            ->leftJoin('a', 'apc_file_checks', 'c', $e->andX($e->eq('a.id', 'c.asset_id'), $e->eq('a.current_upload_target_id', 'c.upload_target_id')));
        $where = [];
        if ($checkable) { $where[] = $e->isNotNull('t.id'); }
        if ($afterId > 0) { $where[] = $e->gt('a.id', $this->parameter($qb, $afterId)); }
        if ($filter->user !== null) { $where[] = $e->eq('a.user_id', $this->parameter($qb, $filter->user)); }
        if ($filter->source !== null) { $where[] = $e->eq('a.source_id', $this->parameter($qb, $filter->source)); }
        if ($filter->assetIds !== []) {
            $where[] = $e->in('a.id', $qb->createNamedParameter($filter->assetIds, IQueryBuilder::PARAM_INT_ARRAY));
        }
        if ($filter->search !== null) {
            $like = $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($filter->search) . '%');
            $where[] = $e->orX($e->iLike('a.filename', $like), $e->iLike('t.path', $like));
        }
        switch ($filter->status) {
            case null: break;
            case FileCheckFilter::NOT_UPLOADED: $where[] = $e->isNull('t.id'); break;
            case FileCheckFilter::UNCHECKED: $where[] = $e->isNotNull('t.id'); $where[] = $e->isNull('c.id'); break;
            case FileCheckFilter::PROBLEMS: $where[] = $e->in('c.status', $qb->createNamedParameter(FileCheckService::PROBLEMS, IQueryBuilder::PARAM_STR_ARRAY)); break;
            default: $where[] = $e->eq('c.status', $this->parameter($qb, $filter->status));
        }
        if ($where !== []) { $qb->where(...$where); }
        return $qb;
    }

    private function columns(mixed $qb): mixed {
        $qb->select('a.id', 'a.user_id', 'a.source_id', 'a.filename', 'a.nextcloud_file_id', 'a.nextcloud_path',
            't.path', 't.bytes', 't.sha256', 'c.status', 'c.detail', 'c.found_path', 'c.checked_at', 'c.content_checked_at');
        return $qb->selectAlias('t.id', 'target_id')->selectAlias('t.source_id', 'target_source_id')->selectAlias('s.name', 'source_name');
    }

    private function parameter(mixed $qb, mixed $value): mixed {
        return $qb->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
    }

    private function fetch(mixed $qb): array {
        $result = $qb->executeQuery();
        try { return $result->fetchAllAssociative(); }
        finally { $result->closeCursor(); }
    }
}
