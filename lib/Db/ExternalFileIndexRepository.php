<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** User-scoped cache of explicitly requested, readable Nextcloud files. */
final class ExternalFileIndexRepository {
    public function __construct(private IDBConnection $db) {}

    public function cached(string $user, int $fileId): ?array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from('apc_external_files')->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)),
            $qb->expr()->eq('file_id', $qb->createNamedParameter($fileId, IQueryBuilder::PARAM_INT))
        );
        $result = $qb->executeQuery();
        try { return $result->fetch() ?: null; }
        finally { $result->closeCursor(); }
    }

    /** @return list<array<string,mixed>> Exact user-scoped content candidates only. */
    public function sha256Candidates(string $user, int $bytes, string $sha256, int $limit = 20): array {
        if ($bytes < 0 || !preg_match('/^[0-9a-f]{64}$/D', $sha256)) { throw new \InvalidArgumentException('Invalid content identity'); }
        $qb = $this->db->getQueryBuilder();
        $qb->select('file_id', 'path', 'bytes', 'media_type', 'mtime', 'etag')->from('apc_external_files')->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)),
            $qb->expr()->eq('bytes', $qb->createNamedParameter($bytes, IQueryBuilder::PARAM_INT)),
            $qb->expr()->eq('sha256', $qb->createNamedParameter($sha256))
        )->orderBy('file_id', 'ASC')->setMaxResults(max(1, min(100, $limit)));
        $result = $qb->executeQuery();
        try { return $result->fetchAllAssociative(); }
        finally { $result->closeCursor(); }
    }

    public function save(string $user, array $file): void {
        $pathKey = hash('sha256', (string)$file['path']);
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')->from('apc_external_files')->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)),
            $qb->expr()->eq('file_id', $qb->createNamedParameter((int)$file['file_id'], IQueryBuilder::PARAM_INT)),
            $qb->expr()->eq('path_key', $qb->createNamedParameter($pathKey))
        );
        $result = $qb->executeQuery();
        try { $existing = $result->fetch() ?: null; }
        finally { $result->closeCursor(); }
        $values = [
            'user_id' => $user, 'file_id' => (int)$file['file_id'], 'path_key' => $pathKey, 'path' => $file['path'],
            'bytes' => (int)$file['bytes'], 'media_type' => $file['media_type'], 'mtime' => (int)$file['mtime'],
            'etag' => $file['etag'], 'sha256' => $file['sha256'], 'metadata_json' => $file['metadata_json'], 'indexed_at' => $file['indexed_at'],
        ];
        if ($existing === null) {
            $qb = $this->db->getQueryBuilder();
            $params = [];
            foreach ($values as $key => $value) {
                $params[$key] = $qb->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
            }
            $qb->insert('apc_external_files')->values($params)->executeStatement();
            return;
        }
        $qb = $this->db->getQueryBuilder();
        $qb->update('apc_external_files');
        foreach ($values as $key => $value) {
            if ($key === 'user_id' || $key === 'file_id' || $key === 'path_key') { continue; }
            $qb->set($key, $qb->createNamedParameter($value, $value === null ? IQueryBuilder::PARAM_NULL : (is_int($value) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
        }
        $qb->where(
            $qb->expr()->eq('user_id', $qb->createNamedParameter($user)),
            $qb->expr()->eq('file_id', $qb->createNamedParameter((int)$file['file_id'], IQueryBuilder::PARAM_INT)),
            $qb->expr()->eq('path_key', $qb->createNamedParameter($pathKey))
        )->executeStatement();
    }
}
