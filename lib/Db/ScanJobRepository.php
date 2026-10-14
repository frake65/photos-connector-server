<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Owner-scoped durable scan state and compare-and-set worker leases. */
final class ScanJobRepository {
    public function __construct(private IDBConnection $db) {}

    public function create(string $id, string $user, int $profileId, array $snapshot, string $now): void {
        $qb = $this->db->getQueryBuilder();
        $qb->insert('apc_scan_jobs')->values([
            'scan_id'=>$qb->createNamedParameter($id), 'user_id'=>$qb->createNamedParameter($user),
            'profile_id'=>$qb->createNamedParameter($profileId, IQueryBuilder::PARAM_INT),
            'snapshot_json'=>$qb->createNamedParameter(json_encode($snapshot, JSON_THROW_ON_ERROR)),
            'state'=>$qb->createNamedParameter('queued'), 'created_at'=>$qb->createNamedParameter($now),
            'updated_at'=>$qb->createNamedParameter($now), 'started_at'=>$qb->createNamedParameter(null),
            'completed_at'=>$qb->createNamedParameter(null), 'counters_json'=>$qb->createNamedParameter(json_encode(self::emptyCounters(), JSON_THROW_ON_ERROR)),
            'cursor_json'=>$qb->createNamedParameter(json_encode(['folderIndex'=>0, 'cursor'=>null, 'seenFileIds'=>[]], JSON_THROW_ON_ERROR)),
            'cancel_requested'=>$qb->createNamedParameter(0, IQueryBuilder::PARAM_INT), 'lease_until'=>$qb->createNamedParameter(null),
            'attempts'=>$qb->createNamedParameter(0, IQueryBuilder::PARAM_INT), 'error_code'=>$qb->createNamedParameter(null),
            'incomplete'=>$qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
        ])->executeStatement();
    }

    public static function emptyCounters(): array {
        return ['filesVisited'=>0, 'filesIndexed'=>0, 'hashDeferred'=>0, 'exactDuplicateGroups'=>0, 'possibleExifGroups'=>0,
            'skipped'=>0, 'failed'=>0, 'consistencyChecked'=>0, 'consistency'=>['present'=>0,'moved'=>0,'missing'=>0,'unknown'=>0]];
    }

    public function get(string $user, string $id): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from('apc_scan_jobs')->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)), $qb->expr()->eq('scan_id', $qb->createNamedParameter($id))
        );
        $result = $qb->executeQuery();
        try { return $result->fetch() ?: null; } finally { $result->closeCursor(); }
    }

    public function listActive(string $user): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from('apc_scan_jobs')->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)),
            $qb->expr()->orX($qb->expr()->eq('state', $qb->createNamedParameter('queued')),
                $qb->expr()->eq('state', $qb->createNamedParameter('running')))
        )->orderBy('created_at', 'ASC')->setMaxResults(100);
        $result = $qb->executeQuery();
        try { return $result->fetchAllAssociative(); } finally { $result->closeCursor(); }
    }

    /** Atomic claim: only queued rows or expired running leases can be claimed. */
    public function claim(string $id, string $now, string $leaseUntil): ?array {
        $row = $this->getById($id);
        if ($row === null || !in_array($row['state'], ['queued','running'], true)) { return null; }
        if ($row['state'] === 'running' && (string)($row['lease_until'] ?? '') > $now) { return null; }
        $qb = $this->db->getQueryBuilder();
        $where = [$qb->expr()->eq('scan_id', $qb->createNamedParameter($id)),
            $qb->expr()->eq('state', $qb->createNamedParameter($row['state']))];
        $where[] = $row['state'] === 'queued'
            ? $qb->expr()->eq('updated_at', $qb->createNamedParameter((string)$row['updated_at']))
            : $qb->expr()->eq('lease_until', $qb->createNamedParameter((string)$row['lease_until']));
        $changed = $qb->update('apc_scan_jobs')->set('state', $qb->createNamedParameter('running'))
            ->set('lease_until', $qb->createNamedParameter($leaseUntil))
            ->set('started_at', $qb->createNamedParameter($row['started_at'] ?: $now))
            ->set('updated_at', $qb->createNamedParameter($now))
            ->set('attempts', $qb->createNamedParameter((int)$row['attempts'] + ($row['state'] === 'running' ? 1 : 0), IQueryBuilder::PARAM_INT))
            ->where(...$where)->executeStatement();
        return $changed === 1 ? $this->getById($id) : null;
    }

    public function updateProgress(string $id, array $fields): void {
        $allowed = ['state','updated_at','completed_at','counters_json','cursor_json','lease_until','error_code','incomplete'];
        $qb = $this->db->getQueryBuilder(); $qb->update('apc_scan_jobs');
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) { throw new \InvalidArgumentException('Invalid scan update'); }
            $qb->set($key, $qb->createNamedParameter($value, is_int($value) ? IQueryBuilder::PARAM_INT : ($value === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_STR)));
        }
        $qb->where($qb->expr()->eq('scan_id', $qb->createNamedParameter($id)))->executeStatement();
    }

    public function renewLease(string $id,string $expectedLease,string $newLease,string $now): bool {
        $qb=$this->db->getQueryBuilder();
        return $qb->update('apc_scan_jobs')->set('lease_until',$qb->createNamedParameter($newLease))
            ->set('updated_at',$qb->createNamedParameter($now))->where(
                $qb->expr()->eq('scan_id',$qb->createNamedParameter($id)),
                $qb->expr()->eq('state',$qb->createNamedParameter('running')),
                $qb->expr()->eq('lease_until',$qb->createNamedParameter($expectedLease))
            )->executeStatement()===1;
    }

    public function requestCancel(string $user, string $id, string $now): ?array {
        $row = $this->get($user, $id);
        if ($row === null || !in_array($row['state'], ['queued','running'], true)) { return $row; }
        $qb = $this->db->getQueryBuilder();
        $qb->update('apc_scan_jobs')->set('cancel_requested', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
            ->set('updated_at', $qb->createNamedParameter($now))->where(
                $qb->expr()->eq('user_id', $qb->createNamedParameter($user)), $qb->expr()->eq('scan_id', $qb->createNamedParameter($id))
            )->executeStatement();
        return $this->get($user, $id);
    }

    public function resume(string $user,string $id,string $now): ?array {
        $row=$this->get($user,$id);
        if($row===null||!in_array($row['state'],['failed','cancelled'],true)) return null;
        $qb=$this->db->getQueryBuilder();
        $qb->update('apc_scan_jobs')->set('state',$qb->createNamedParameter('queued'))
            ->set('cancel_requested',$qb->createNamedParameter(0,IQueryBuilder::PARAM_INT))
            ->set('lease_until',$qb->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
            ->set('completed_at',$qb->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
            ->set('attempts',$qb->createNamedParameter(0,IQueryBuilder::PARAM_INT))
            ->set('error_code',$qb->createNamedParameter(null,IQueryBuilder::PARAM_NULL))
            ->set('updated_at',$qb->createNamedParameter($now))
            ->where($qb->expr()->eq('user_id',$qb->createNamedParameter($user)),
                $qb->expr()->eq('scan_id',$qb->createNamedParameter($id)),
                $qb->expr()->eq('state',$qb->createNamedParameter((string)$row['state'])))->executeStatement();
        return $this->get($user,$id);
    }

    public function getById(string $id): ?array {
        $qb = $this->db->getQueryBuilder(); $qb->select('*')->from('apc_scan_jobs')->where($qb->expr()->eq('scan_id', $qb->createNamedParameter($id)));
        $result = $qb->executeQuery();
        try { return $result->fetch() ?: null; } finally { $result->closeCursor(); }
    }

    public function findExpired(string $now, int $limit = 50): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('scan_id')->from('apc_scan_jobs')->where(
            $qb->expr()->orX(
                $qb->expr()->eq('state', $qb->createNamedParameter('queued')),
                $qb->expr()->andX($qb->expr()->eq('state', $qb->createNamedParameter('running')),
                    $qb->expr()->lt('lease_until', $qb->createNamedParameter($now)))
            )
        )->orderBy('updated_at','ASC')->setMaxResults(max(1,min(100,$limit)));
        $result = $qb->executeQuery();
        try { return array_column($result->fetchAllAssociative(), 'scan_id'); } finally { $result->closeCursor(); }
    }
}
