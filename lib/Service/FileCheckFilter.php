<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

/** Validated selection of imported assets, shared by the admin page and the occ commands. */
final class FileCheckFilter {
    public const PROBLEMS = 'problems';
    public const UNCHECKED = 'unchecked';
    public const NOT_UPLOADED = 'not_uploaded';
    /** Missing, and an administrator keeps imports from uploading it again. */
    public const EXCLUDED = 'excluded';
    public const STATUSES = [
        FileCheckService::OK, FileCheckService::OUTDATED, FileCheckService::CHANGED, FileCheckService::MISSING,
        FileCheckService::ERROR, self::UNCHECKED, self::NOT_UPLOADED, self::EXCLUDED,
    ];
    public const MAX_ASSETS = 500;

    /** @param list<int> $assetIds */
    public function __construct(
        public readonly ?string $user = null,
        public readonly ?string $source = null,
        public readonly ?string $status = null,
        public readonly ?string $search = null,
        public readonly array $assetIds = [],
    ) {
        if ($status !== null && $status !== self::PROBLEMS && !in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('Unknown status; use ' . implode(', ', [...self::STATUSES, self::PROBLEMS]));
        }
        if (count($assetIds) > self::MAX_ASSETS) {
            throw new \InvalidArgumentException('At most ' . self::MAX_ASSETS . ' assets can be selected');
        }
    }

    public static function from(mixed $user = null, mixed $source = null, mixed $status = null, mixed $search = null, mixed $assetIds = null): self {
        $text = static function (mixed $value): ?string {
            if ($value !== null && !is_string($value)) { throw new \InvalidArgumentException('Invalid filter'); }
            $value = trim((string)$value);
            return $value === '' ? null : $value;
        };
        if ($assetIds !== null && !is_array($assetIds)) { throw new \InvalidArgumentException('Invalid asset selection'); }
        $ids = [];
        foreach ($assetIds ?? [] as $id) {
            if (!(is_int($id) || (is_string($id) && ctype_digit($id))) || (int)$id <= 0) {
                throw new \InvalidArgumentException('Invalid asset selection');
            }
            $ids[] = (int)$id;
        }
        return new self($text($user), $text($source), $text($status), $text($search), array_values(array_unique($ids)));
    }
}
