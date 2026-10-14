<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCA\ApplePhotosConnector\Db\AssetMappingRepository;
use OCP\Files\File;
use OCP\Files\IRootFolder;

/** Read-only consistency check. All ID resolution is rooted at that user’s visible files. */
final class AssetConsistencyService {
    public function __construct(private AssetMappingRepository $mappings, private IRootFolder $root) {}

    /** @return array{checked:int,counts:array<string,int>,results:list<array<string,mixed>>} */
    public function check(string $user, int $limit = 100, ?int $afterAssetId = null): array {
        $limit = max(1, min(500, $limit));
        $rows = $this->mappings->mappedAssets($user, $afterAssetId, $limit);
        $counts = ['present' => 0, 'moved' => 0, 'missing' => 0, 'unknown' => 0];
        $results = [];
        try { $folder = $this->root->getUserFolder($user); }
        catch (\Throwable) { return ['checked' => 0, 'counts' => ['present'=>0,'moved'=>0,'missing'=>0,'unknown'=>count($rows)], 'results' => array_map(fn(array $r): array => self::result($r, 'unknown', null, $this->mappings->hasMultipleAssetIdentities($user, (int)$r['nextcloud_file_id'])), $rows)]; }

        foreach ($rows as $row) {
            $status = 'unknown'; $actualPath = null;
            try {
                $nodes = $folder->getById((int)$row['nextcloud_file_id']);
                if (!is_array($nodes)) { $nodes = $nodes === null ? [] : [$nodes]; }
                $storedPath = ltrim((string)($row['nextcloud_path'] ?? ''), '/');
                $file = null; $fallbackFile = null;
                foreach ($nodes as $node) {
                    if (!$node instanceof File || !$node->isReadable()) { continue; }
                    $fallbackFile ??= $node;
                    if ($storedPath !== '' && self::relativePath((string)$folder->getPath(), (string)$node->getPath()) === $storedPath) {
                        $file = $node;
                        break;
                    }
                }
                $file ??= $fallbackFile;
                if ($nodes === []) {
                    $storedPath = ltrim((string)($row['nextcloud_path'] ?? ''), '/');
                    if ($storedPath === '') {
                        $status = 'missing';
                    } else {
                        try {
                            $storedNode = $folder->get($storedPath);
                            $status = $storedNode->isReadable() ? 'missing' : 'unknown';
                        } catch (\OCP\Files\NotPermittedException) {
                            $status = 'unknown';
                        } catch (\OCP\Files\NotFoundException) {
                            $status = 'missing';
                        } catch (\Throwable) {
                            $status = 'unknown';
                        }
                    }
                } elseif (!$file instanceof File) {
                    $status = 'unknown';
                } else {
                    $actualPath = self::relativePath((string)$folder->getPath(), (string)$file->getPath());
                    $storedPath = ltrim((string)($row['nextcloud_path'] ?? ''), '/');
                    $status = $storedPath !== '' && $actualPath === $storedPath ? 'present' : 'moved';
                }
            } catch (\OCP\Files\NotFoundException) {
                $storedPath = ltrim((string)($row['nextcloud_path'] ?? ''), '/');
                if ($storedPath === '') { $status = 'missing'; }
                else {
                    try { $status = $folder->get($storedPath)->isReadable() ? 'missing' : 'unknown'; }
                    catch (\OCP\Files\NotPermittedException) { $status = 'unknown'; }
                    catch (\OCP\Files\NotFoundException) { $status = 'missing'; }
                    catch (\Throwable) { $status = 'unknown'; }
                }
            } catch (\Throwable) {
                $status = 'unknown';
            }
            $counts[$status]++;
            $results[] = self::result($row, $status, $actualPath, $this->mappings->hasMultipleAssetIdentities($user, (int)$row['nextcloud_file_id']));
        }
        return ['checked' => count($results), 'counts' => $counts, 'results' => $results];
    }

    private static function result(array $row, string $status, ?string $actualPath, bool $sharedFileIdentity): array {
        return ['assetId' => (int)$row['id'], 'sourceId' => (string)$row['source_id'],
            'fileId' => (int)$row['nextcloud_file_id'], 'storedPath' => $row['nextcloud_path'],
            'actualPath' => $actualPath, 'status' => $status, 'multipleAssetIdentities' => $sharedFileIdentity];
    }

    private static function relativePath(string $root, string $path): string {
        $prefix = rtrim($root, '/') . '/';
        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : ltrim($path, '/');
    }
}
