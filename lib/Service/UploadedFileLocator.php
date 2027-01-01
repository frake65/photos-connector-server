<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCP\Files\Cache\IFileAccess;
use OCP\Files\IRootFolder;
use OCP\Files\File;
use OCP\Files\NotFoundException;

/** Resolve through the authenticated user's filesystem, never trust a client-supplied file ID. */
class UploadedFileLocator {
    public function __construct(private IRootFolder $root, private ?IFileAccess $index = null) {}
    public function exists(string $user, string $path): bool {
        return $this->root->getUserFolder($user)->nodeExists($path);
    }

    /** Relative to the authenticated user's file root; never raw filesystem mkdir. */
    public function ensureFolder(string $user, string $folder): void {
        UploadTargetService::validateFolder($folder);
        $parent = $this->root->getUserFolder($user);
        foreach (explode('/', $folder) as $part) {
            $parent = $parent->getOrCreateFolder($part);
        }
    }

    /** Hold a shared lock on the same file node through verification and metadata writes. */
    public function withVerifiedFile(string $user, string $path, callable $work): mixed {
        $node = $this->root->getUserFolder($user)->get($path);
        if (!$node instanceof File || !$node->isReadable() || !$node->isUpdateable()) {
            throw new \InvalidArgumentException('Uploaded file is unavailable');
        }
        $node->lock(\OCP\Lock\ILockingProvider::LOCK_SHARED);
        try { return $work($this->readIdentity($node), (int)$node->getId()); }
        finally { $node->unlock(\OCP\Lock\ILockingProvider::LOCK_SHARED); }
    }

    /** Read the actual bytes, not ETags or unverified client-provided WebDAV checksums. */
    public function identity(string $user, string $path): array {
        $node = $this->root->getUserFolder($user)->get($path);
        if (!$node instanceof File) { return ['bytes' => -1, 'sha256' => str_repeat('0', 64)]; }
        if (!$node->isReadable()) { throw new \InvalidArgumentException('Cannot verify target contents'); }
        // Do not mistake a concurrent/incomplete write for a foreign file and select another path.
        $node->lock(\OCP\Lock\ILockingProvider::LOCK_SHARED);
        try { return $this->readIdentity($node); }
        finally { $node->unlock(\OCP\Lock\ILockingProvider::LOCK_SHARED); }
    }

    private function readIdentity(File $node): array {
        $stream = $node->fopen('rb');
        if (!is_resource($stream)) { throw new \RuntimeException('Cannot read target'); }
        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false || ($chunk === '' && !feof($stream))) { throw new \RuntimeException('Incomplete target read'); }
                $bytes += strlen($chunk);
                hash_update($hash, $chunk);
            }
        } finally { fclose($stream); }
        return ['bytes' => $bytes, 'sha256' => hash_final($hash)];
    }
    /** Server-side copy inside the user's files; the source stays untouched. */
    public function copy(string $user, string $from, string $to): void {
        $folder = $this->root->getUserFolder($user);
        $node = $folder->get($from);
        if (!$node instanceof File || !$node->isReadable()) {
            throw new \InvalidArgumentException('Copy source is unavailable');
        }
        if ($folder->nodeExists($to)) { throw new \InvalidArgumentException('Copy target exists'); }
        $node->copy($folder->getFullPath($to));
    }

    public function fileId(string $user, string $path): int {
        $node = $this->root->getUserFolder($user)->get($path);
        if (!$node instanceof File || !$node->isReadable() || !$node->isUpdateable()) {
            throw new \InvalidArgumentException('Uploaded file is unavailable');
        }
        return (int)$node->getId();
    }

    /**
     * Files that may be the recorded one: first at its path, then by file ID
     * in case it was moved or renamed inside the user's files.
     *
     * @return list<array{path: string, fileId: int, bytes: int}>
     */
    public function candidates(string $user, string $path, ?int $fileId): array {
        $folder = $this->root->getUserFolder($user);
        $found = [];
        foreach ($this->nodes($folder, $path, $fileId) as $node) {
            $found[] = ['path' => ltrim((string)$folder->getRelativePath($node->getPath()), '/'),
                'fileId' => (int)$node->getId(), 'bytes' => (int)$node->getSize()];
        }
        return $found;
    }

    /**
     * Where a file that the user cannot reach still exists, by file ID:
     * 'trash', 'elsewhere' (for example a storage that is not mounted), or null
     * when Nextcloud no longer knows it at all.
     */
    public function remains(int $fileId): ?string {
        if ($this->index === null) { throw new \LogicException('File index required'); }
        $entry = $this->index->getByFileId($fileId);
        if ($entry === null) { return null; }
        return str_starts_with($entry->getPath(), 'files_trashbin/') ? 'trash' : 'elsewhere';
    }

    /**
     * Bring Nextcloud's file index in line with the storage for one file. A
     * file that exists only on the storage is indexed by looking it up.
     */
    public function refreshIndex(string $user, string $path, ?int $fileId): void {
        $folder = $this->root->getUserFolder($user);
        foreach ($this->nodes($folder, $path, $fileId) as $node) {
            $storage = $node->getStorage();
            $internal = $node->getInternalPath();
            // Waits for no writer: an active upload raises LockedException instead.
            $node->lock(\OCP\Lock\ILockingProvider::LOCK_SHARED);
            try {
                if (!$storage->file_exists($internal)) {
                    // An unmounted disk looks like thousands of deleted files. Keep the index then.
                    $home = $folder->getStorage()->getId() === $storage->getId() ? $folder->getInternalPath() : '';
                    if (!$storage->is_dir($home)) { throw new StorageUnavailable('Storage is not available'); }
                    $storage->getUpdater()->remove($internal);
                    continue;
                }
                $indexed = $storage->getCache()->get($internal);
                // Update also touches the parent folders, so skip unchanged files.
                if (!$indexed || (int)$indexed->getSize() !== (int)$storage->filesize($internal)
                    || (int)$indexed->getStorageMTime() !== (int)$storage->filemtime($internal)) {
                    $storage->getUpdater()->update($internal);
                }
            } finally { $node->unlock(\OCP\Lock\ILockingProvider::LOCK_SHARED); }
        }
    }

    /** @return list<File> */
    private function nodes(object $folder, string $path, ?int $fileId): array {
        $nodes = [];
        try {
            $node = $folder->get($path);
            if ($node instanceof File) { $nodes[] = $node; }
        } catch (NotFoundException) {}
        if ($fileId !== null && ($nodes === [] || (int)$nodes[0]->getId() !== $fileId)) {
            $node = $folder->getFirstNodeById($fileId);
            if ($node instanceof File) { $nodes[] = $node; }
        }
        return $nodes;
    }
}
