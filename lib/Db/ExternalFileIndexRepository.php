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
        )->orderBy('file_id', 'ASC')->setMaxResults(max(1, min(101, $limit)));
        $result = $qb->executeQuery();
        try { return $result->fetchAllAssociative(); }
        finally { $result->closeCursor(); }
    }

    /** @return list<array<string,mixed>> Bounded candidate pool; callers still revalidate access before display. */
    public function exifCandidates(string $user, int $limit = 500): array {
        $qb=$this->db->getQueryBuilder();
        $qb->select('file_id','path','bytes','media_type','mtime','etag','metadata_json')->from('apc_external_files')->where(
            $qb->expr()->eq('user_id',$qb->createNamedParameter($user)),
            $qb->expr()->isNotNull('metadata_json')
        )->orderBy('file_id','ASC')->setMaxResults(max(1,min(1000,$limit)));
        $result=$qb->executeQuery(); try{return $result->fetchAllAssociative();}finally{$result->closeCursor();}
    }

    public function save(string $user, array $file): void {
        $pathKey = hash('sha256', (string)$file['path']);
        $keys = ['user_id' => $user, 'file_id' => (int)$file['file_id'], 'path_key' => $pathKey];
        $values = [
            'path' => $file['path'],
            'bytes' => (int)$file['bytes'], 'media_type' => $file['media_type'], 'mtime' => (int)$file['mtime'],
            'etag' => $file['etag'], 'sha256' => $file['sha256'], 'metadata_json' => $file['metadata_json'], 'indexed_at' => $file['indexed_at'],
        ];
        // Nextcloud implements this upsert for the configured database platform.
        // The file lock and live fingerprint check in the service prevent stale observations from winning.
        $this->db->setValues('apc_external_files', $keys, $values);
    }
}
