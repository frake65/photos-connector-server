<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

use OCP\IConfig;

/** User-scoped, opt-in feature flags. No upload path consumes these settings yet. */
final class AssetReconciliationSettings {
    public const EXTERNAL_INVENTORY = 'external_inventory';
    public const SHA256_REUSE = 'sha256_reuse';
    public const EXIF_CANDIDATES = 'exif_candidates';
    public const AUTO_MAP_NON_IDENTICAL = 'auto_map_non_identical';
    private const ENABLED_KEYS = [self::EXTERNAL_INVENTORY, self::SHA256_REUSE, self::EXIF_CANDIDATES];

    public function __construct(private IConfig $config) {}

    public function enabled(string $user, string $feature): bool {
        if (!in_array($feature, self::ENABLED_KEYS, true)) { return false; }
        return $this->config->getUserValue($user, 'apple_photos_connector', $feature, '0') === '1';
    }

    public function setEnabled(string $user, string $feature, bool $enabled): void {
        if ($user === '' || !in_array($feature, self::ENABLED_KEYS, true)) { throw new \InvalidArgumentException('Unknown or unavailable feature'); }
        $this->config->setUserValue($user, 'apple_photos_connector', $feature, $enabled ? '1' : '0');
    }

    /** Reserved feature remains false and has no setter/UI entry. */
    public function automaticNonIdenticalMappingEnabled(string $user): bool { return false; }
}
