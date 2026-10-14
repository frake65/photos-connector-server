<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Service;

/** Normalize Nextcloud/Photos metadata to candidate fields; never treats EXIF as identity proof. */
final class ExifCandidateMetadata {
    private const ALIASES = [
        'capture_time' => ['DateTimeOriginal', 'datetimeoriginal', 'photos-original_date_time', 'capture_time'],
        'subsecond' => ['SubSecTimeOriginal', 'subsectimeoriginal', 'subsecond'],
        'timezone' => ['OffsetTimeOriginal', 'offsettimeoriginal', 'timezone'],
        'camera_make' => ['Make', 'make', 'camera_make'],
        'camera_model' => ['Model', 'model', 'camera_model'],
        'width' => ['ExifImageWidth', 'PixelXDimension', 'width', 'image_width'],
        'height' => ['ExifImageHeight', 'PixelYDimension', 'height', 'image_height'],
        'gps_latitude' => ['GPSLatitude', 'gps_latitude'],
        'gps_latitude_ref' => ['GPSLatitudeRef', 'gps_latitude_ref'],
        'gps_longitude' => ['GPSLongitude', 'gps_longitude'],
        'gps_longitude_ref' => ['GPSLongitudeRef', 'gps_longitude_ref'],
        'image_identifier' => ['ImageUniqueID', 'DocumentID', 'image_identifier'],
    ];

    /** @return array<string,string|int|float>|null */
    public function normalize(mixed $metadata): ?array {
        if (!is_array($metadata)) { return null; }
        $flat = $metadata;
        foreach (['photos-exif', 'exif', 'photos-ifd0', 'photos-gps'] as $container) {
            if (isset($metadata[$container]) && is_array($metadata[$container])) { $flat = array_merge($flat, $metadata[$container]); }
        }
        $normalized = [];
        foreach (self::ALIASES as $field => $aliases) {
            foreach ($aliases as $alias) {
                if (!array_key_exists($alias, $flat)) { continue; }
                $value = $flat[$alias];
                if (is_array($value) && array_key_exists('value', $value)) { $value = $value['value']; }
                if (is_array($value) && in_array($field, ['gps_latitude', 'gps_longitude'], true)
                    && array_is_list($value) && count($value) <= 8
                    && array_reduce($value, static fn(bool $ok, mixed $part): bool => $ok && (is_int($part) || is_float($part) || is_string($part)), true)) {
                    $value = implode(',', array_map(static fn(mixed $part): string => trim((string)$part), $value));
                }
                if (!is_string($value) && !is_int($value) && !is_float($value)) { continue; }
                $value = is_string($value) ? trim($value) : $value;
                if ($value === '') { continue; }
                if (strlen((string)$value) > 256 || (is_string($value) && preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $value))) { continue; }
                $normalized[$field] = $value;
                break;
            }
        }
        return $normalized === [] ? null : $normalized;
    }

    /**
     * Return shared EXIF features for candidate ranking. A non-empty result is never proof of identity.
     * @return array<string,string|int|float>
     */
    public function sharedCandidateFeatures(array $left, array $right): array {
        $shared = [];
        foreach (self::ALIASES as $field => $_aliases) {
            if (!array_key_exists($field, $left) || !array_key_exists($field, $right)) { continue; }
            $a = $left[$field]; $b = $right[$field];
            if ((!is_string($a) && !is_int($a) && !is_float($a)) || (!is_string($b) && !is_int($b) && !is_float($b))) { continue; }
            if ((string)$a !== (string)$b || trim((string)$a) === '') { continue; }
            $shared[$field] = $a;
        }
        return $shared;
    }
}
