<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\Db\ExternalFileIndexRepository;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Lock\ILockingProvider;

/** Batched index of explicitly selected folders in one user's visible Nextcloud tree. */
final class ExternalFileInventoryService {
    public const DEFAULT_BATCH_SIZE = 25;
    public const MAX_BATCH_SIZE = 100;
    public const MAX_DIRECTORY_CHILDREN = 5000;
    public const MAX_FILE_BYTES = 268435456; // avoid an unbounded single-file hash workload
    public const MAX_HASH_BYTES_PER_BATCH = 67108864;

    public function __construct(private IRootFolder $root, private ExternalFileIndexRepository $index,
        private ExifCandidateMetadata $exif, private AssetReconciliationSettings $settings) {}

    /**
     * Cursor shape: {root:string,folder:string,offset:int,queue:string[]}; opaque to callers and resumable.
     * A null SHA indicates hashing was deferred by the file-size or per-batch budget; no partial hash is stored.
     */
    public function scanBatch(string $user, string $approvedFolder, ?string $cursor = null, int $limit = self::DEFAULT_BATCH_SIZE): array {
        if ($user === '') { throw new \InvalidArgumentException('User required'); }
        if (!$this->settings->enabled($user, AssetReconciliationSettings::EXTERNAL_INVENTORY)) {
            throw new \DomainException('External file inventory is disabled');
        }
        $rootPath = UploadTargetService::validateFolder($approvedFolder);
        $limit = max(1, min(self::MAX_BATCH_SIZE, $limit));
        $state = $cursor === null ? ['root'=>$rootPath, 'folder'=>$rootPath, 'offset'=>0, 'queue'=>[]] : $this->decodeCursor($cursor, $rootPath);
        $userFolder = $this->root->getUserFolder($user);
        $processed = []; $visited = 0; $hashBytesRemaining = self::MAX_HASH_BYTES_PER_BATCH; $hashedInBatch = false;
        while (count($processed) < $limit && $visited < $limit * 4 && $state !== null) {
            $folderPath = $state['folder'];
            $folder = $userFolder->get($folderPath);
            if (!$folder instanceof Folder) { throw new \UnexpectedValueException('Selected inventory path is not a folder'); }
            $listing = $folder->getDirectoryListing();
            if (count($listing) > self::MAX_DIRECTORY_CHILDREN) {
                throw new \LengthException('Selected folder exceeds the supported entry-count limit');
            }
            $offset = $state['offset'];
            while ($offset < count($listing) && count($processed) < $limit && $visited < $limit * 4) {
                $node = $listing[$offset++]; $visited++;
                try {
                    $nodePath = ltrim(substr((string)$node->getPath(), strlen(rtrim((string)$userFolder->getPath(), '/') . '/')), '/');
                    if ($node instanceof Folder) { $state['queue'][] = $nodePath; continue; }
                    if (!$node instanceof File) { continue; }
                    $processed[] = $this->indexFile($user, $node, $nodePath, (string)$userFolder->getPath(), $hashBytesRemaining, $hashedInBatch);
                } catch (\Throwable) {
                    $fileId = null;
                    try { $fileId = $node instanceof File ? (int)$node->getId() : null; } catch (\Throwable) {}
                    $processed[] = ['fileId'=>$fileId, 'path'=>null, 'status'=>'failed', 'error'=>'file_index_failed'];
                }
            }
            if ($offset < count($listing)) { $state['offset'] = $offset; break; }
            $state = $state['queue'] === [] ? null : ['root'=>$rootPath, 'folder'=>array_shift($state['queue']), 'offset'=>0, 'queue'=>$state['queue']];
        }
        $next = $state === null ? null : $this->encodeCursor($state);
        return ['processed' => count($processed), 'visited' => $visited, 'complete' => $next === null,
            'cursor' => $next, 'files' => $processed];
    }

    /** Return exact-byte candidates only; this method never writes APC asset mappings. */
    public function findSha256Candidates(string $user, int $bytes, string $sha256, int $limit = 20): array {
        if ($user === '' || !$this->settings->enabled($user, AssetReconciliationSettings::SHA256_REUSE)) {
            throw new \DomainException('SHA-256 file reuse is disabled');
        }
        $userFolder = $this->root->getUserFolder($user);
        $candidates = [];
        foreach ($this->index->sha256Candidates($user, $bytes, $sha256, $limit) as $candidate) {
            try { $nodes = $userFolder->getById((int)$candidate['file_id']); }
            catch (\Throwable) { continue; }
            if (!is_array($nodes)) { $nodes = $nodes === null ? [] : [$nodes]; }
            foreach ($nodes as $node) {
                if (!$node instanceof File) { continue; }
                try {
                    $node->lock(ILockingProvider::LOCK_SHARED);
                    try {
                        if (!$node->isReadable() || (int)$node->getSize() !== (int)$candidate['bytes']
                            || (int)$node->getMTime() !== (int)$candidate['mtime']) { continue; }
                        $etag = method_exists($node, 'getEtag') ? (string)$node->getEtag() : '';
                        if ($etag !== (string)($candidate['etag'] ?? '')) { continue; }
                        $currentPath = self::relativePath((string)$userFolder->getPath(), (string)$node->getPath());
                        if ($currentPath !== (string)$candidate['path']) { continue; }
                        $candidates[] = $candidate;
                        break;
                    } finally { $node->unlock(ILockingProvider::LOCK_SHARED); }
                } catch (\Throwable) { continue; }
            }
        }
        return $candidates;
    }

    private function indexFile(string $user, File $file, string $path, string $userRoot,
        int &$hashBytesRemaining, bool &$hashedInBatch): array {
        $id = (int)$file->getId();
        $size = 0; $mtime = 0; $etag = ''; $sha = null; $hashDeferred = false;
        $file->lock(ILockingProvider::LOCK_SHARED);
        try {
            if (!$file->isReadable()) { return ['fileId'=>$id, 'path'=>$path, 'status'=>'inaccessible']; }
            $size = (int)$file->getSize(); $mtime = (int)$file->getMTime();
            $etag = method_exists($file, 'getEtag') ? (string)$file->getEtag() : '';
            $cached = $this->index->cached($user, $id);
            $hashDeferred = $size > self::MAX_FILE_BYTES;
            if ($size >= 0 && $size <= self::MAX_FILE_BYTES) {
                if ($cached && (int)$cached['bytes'] === $size && (int)$cached['mtime'] === $mtime
                    && (string)($cached['etag'] ?? '') === $etag && preg_match('/^[0-9a-f]{64}$/D', (string)$cached['sha256'])) {
                    $sha = $cached['sha256'];
                } elseif (!$hashedInBatch || $size <= $hashBytesRemaining) {
                    $bytesRead = 0;
                    $sha = $this->hashFile($file, $bytesRead);
                    $hashBytesRemaining = max(0, $hashBytesRemaining - $bytesRead);
                    $hashedInBatch = true;
                } else {
                    $hashDeferred = true;
                }
            } else {
                $hashDeferred = true;
            }
        } finally { $file->unlock(ILockingProvider::LOCK_SHARED); }

        // Hashing happens under a shared lock. Use a short exclusive lock for the final
        // fingerprint/path recheck and upsert, so parallel or delayed scans cannot publish
        // an observation that became stale after hashing.
        $file->lock(ILockingProvider::LOCK_EXCLUSIVE);
        try {
            if (!$file->isReadable()) { return ['fileId'=>$id, 'path'=>$path, 'status'=>'inaccessible']; }
            $currentEtag = method_exists($file, 'getEtag') ? (string)$file->getEtag() : '';
            $currentPath = self::relativePath($userRoot, (string)$file->getPath());
            if ((int)$file->getSize() !== $size || (int)$file->getMTime() !== $mtime
                || $currentEtag !== $etag || $currentPath !== $path) {
                return ['fileId'=>$id, 'path'=>$path, 'status'=>'changedDuringScan'];
            }
            $metadata = null;
            if ($this->settings->enabled($user, AssetReconciliationSettings::EXIF_CANDIDATES) && method_exists($file, 'getMetadata')) {
                try { $metadata = $this->exif->normalize($file->getMetadata()); }
                catch (\Throwable) { $metadata = null; }
            }
            $record = ['file_id'=>$id, 'path_key'=>hash('sha256', $path), 'path'=>$path, 'bytes'=>$size, 'media_type'=>(string)$file->getMimeType(),
                'mtime'=>$mtime, 'etag'=>$etag, 'sha256'=>$sha, 'metadata_json'=>$metadata === null ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
                'indexed_at'=>gmdate('Y-m-d\TH:i:s\Z')];
            $this->index->save($user, $record);
            return ['fileId'=>$id, 'path'=>$path, 'bytes'=>$size, 'mediaType'=>$record['media_type'], 'mtime'=>$mtime,
                'sha256'=>$sha, 'exif'=>$metadata, 'status'=>$hashDeferred ? 'hashDeferred' : 'indexed'];
        } finally { $file->unlock(ILockingProvider::LOCK_EXCLUSIVE); }
    }

    private function hashFile(File $file, int &$bytesRead): string {
        $stream = $file->fopen('rb');
        if (!is_resource($stream)) { throw new \RuntimeException('Unable to read selected file'); }
        $hash = hash_init('sha256');
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false || ($chunk === '' && !feof($stream))) { throw new \RuntimeException('Incomplete file read'); }
                $bytesRead += strlen($chunk);
                hash_update($hash, $chunk);
            }
        } finally { fclose($stream); }
        return hash_final($hash);
    }

    private static function relativePath(string $root, string $path): string {
        $prefix = rtrim($root, '/') . '/';
        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : ltrim($path, '/');
    }

    private function decodeCursor(string $cursor, string $root): array {
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $state = $json === false ? null : json_decode($json, true);
        if (!is_array($state) || ($state['root'] ?? null) !== $root || !is_string($state['folder'] ?? null)
            || !is_int($state['offset'] ?? null) || $state['offset'] < 0 || !is_array($state['queue'] ?? null)) {
            throw new \InvalidArgumentException('Invalid inventory cursor');
        }
        foreach (array_merge([$state['folder']], $state['queue']) as $path) {
            if (!is_string($path) || ($path !== $root && !str_starts_with($path, $root . '/'))) { throw new \InvalidArgumentException('Inventory cursor is outside selected folder'); }
        }
        return $state;
    }

    private function encodeCursor(array $state): string {
        return rtrim(strtr(base64_encode(json_encode($state, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
