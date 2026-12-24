<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Map;

use Drupal\dungeoncrawler_content\Service\ObjectImageService;

/**
 * Resolves canonical map assets into map-scene-v1 asset records.
 */
final class MapAssetCatalog {

  public const TARGET_TYPES = [
    'room',
    'dungeon',
    'actor',
    'item',
    'obstacle',
    'trap',
    'hazard',
    'terrain',
    'institution',
    'storyline',
  ];

  public function __construct(
    private readonly ObjectImageService $images,
    private readonly MapSceneValidator $validator,
  ) {}

  public static function normalizeTerrainType(string $terrain_type): string {
    return strtolower(trim($terrain_type));
  }

  public static function terrainKey(string $terrain_type): string {
    return 'terrain:' . self::requireId(self::normalizeTerrainType($terrain_type), 'terrain_type');
  }

  public static function objectKey(string $target_type, string $object_id): string {
    $target_type = self::requireTargetType($target_type);
    $object_id = self::requireId($object_id, 'object_id');
    $kind = $target_type === 'actor' ? 'token' : 'object';
    return $kind . ':' . $target_type . ':' . $object_id;
  }

  public static function sourceMapKey(string $target_type, string $object_id): string {
    $target_type = self::requireTargetType($target_type);
    if (!in_array($target_type, ['room', 'dungeon'], TRUE)) {
      throw new \InvalidArgumentException('map_asset_source_map_type_invalid:' . $target_type);
    }
    return 'source_map:' . $target_type . ':' . self::requireId($object_id, 'source_map');
  }

  public static function refKey(string $object_ref): string {
    [$target_type, $object_id] = self::parseRef($object_ref);
    return self::objectKey($target_type, $object_id);
  }

  /**
   * Resolves a terrain asset by PF2 terrain type.
   *
   * @return array<string, mixed>
   */
  public function terrain(string $terrain_type, bool $allowed = TRUE): array {
    $terrain_type = self::requireId(self::normalizeTerrainType($terrain_type), 'terrain_type');
    $key = self::terrainKey($terrain_type);
    return $this->record($key, 'terrain', 'terrain', $terrain_type, self::canonicalVariant('terrain'), $allowed);
  }

  /**
   * Resolves an object_ref string (<target_type>:<object_id>).
   *
   * @return array<string, mixed>
   */
  public function objectRef(string $object_ref, bool $allowed = TRUE): array {
    [$target_type, $object_id] = self::parseRef($object_ref);
    $kind = $target_type === 'actor' ? 'token' : 'object';
    return $this->record(self::objectKey($target_type, $object_id), $kind, $target_type, $object_id, self::canonicalVariant($target_type), $allowed);
  }

  /**
   * Resolves a source-map asset. Bare ids are interpreted as room ids.
   *
   * @return array<string, mixed>
   */
  public function sourceMap(string $source_map, bool $allowed = TRUE): array {
    $source_map = trim($source_map);
    if ($source_map === '') {
      throw new \InvalidArgumentException('map_asset_source_map_empty');
    }
    if (str_contains($source_map, ':')) {
      [$target_type, $object_id] = explode(':', $source_map, 2);
    }
    else {
      $target_type = 'room';
      $object_id = $source_map;
    }
    $target_type = strtolower(trim($target_type));
    $object_id = self::requireId($object_id, 'source_map');
    $key = self::sourceMapKey($target_type, $object_id);
    return $this->record($key, 'source_map', $target_type, $object_id, self::canonicalVariant($target_type), $allowed);
  }

  /**
   * Resolves the assets requested by a map asset query.
   *
   * @param array<string, mixed> $query
   *   Query keys: terrain_types, object_refs, source_map.
   *
   * @return array<string, array<string, mixed>>
   *   Asset records keyed by asset_key.
   */
  public function resolveQuery(array $query, bool $allowed = TRUE): array {
    $records = [];
    foreach (($query['terrain_types'] ?? []) as $terrain_type) {
      $record = $this->terrain((string) $terrain_type, $allowed);
      $records[$record['asset_key']] = $record;
    }
    foreach (($query['object_refs'] ?? []) as $object_ref) {
      $record = $this->objectRef((string) $object_ref, $allowed);
      $records[$record['asset_key']] = $record;
    }
    if (isset($query['source_map']) && trim((string) $query['source_map']) !== '') {
      $record = $this->sourceMap((string) $query['source_map'], $allowed);
      $records[$record['asset_key']] = $record;
    }
    ksort($records);
    return $records;
  }

  private static function canonicalVariant(string $target_type): string {
    return $target_type === 'room' ? 'establishing' : 'original';
  }

  /**
   * @return array<string, mixed>
   */
  private function record(string $asset_key, string $kind, string $target_type, string $object_id, ?string $variant, bool $allowed): array {
    if (strlen($asset_key) > 200) {
      throw new \UnexpectedValueException('map_asset_key_too_long:' . $asset_key);
    }
    if (!$allowed) {
      return $this->finalize([
        'asset_key' => $asset_key,
        'kind' => $kind,
        'variant' => $variant,
        'status' => 'missing',
        'url' => NULL,
        'missing_reason' => 'permission_denied',
        'source' => 'map_asset_catalog',
        'hash' => NULL,
        'width' => NULL,
        'height' => NULL,
        'mime_type' => NULL,
      ], 'asset:' . $asset_key);
    }

    try {
      $evaluation = $this->images->evaluate($target_type, $object_id);
    }
    catch (\OutOfBoundsException $exception) {
      return $this->finalize([
        'asset_key' => $asset_key,
        'kind' => $kind,
        'variant' => $variant,
        'status' => 'missing',
        'url' => NULL,
        'missing_reason' => 'unset',
        'source' => 'map_asset_catalog',
        'hash' => NULL,
        'width' => NULL,
        'height' => NULL,
        'mime_type' => NULL,
      ], 'asset:' . $asset_key);
    }

    $status = $evaluation['status'] ?? NULL;
    if ($status === 'available') {
      $mime_type = $evaluation['mime_type'] ?? NULL;
      if (!is_string($mime_type) || $mime_type === '' || strlen($mime_type) > 80) {
        throw new \UnexpectedValueException('map_asset_mime_invalid:' . $asset_key);
      }
      $evaluation_variant = $evaluation['variant'] ?? $variant;
      if ($evaluation_variant !== NULL && (!is_string($evaluation_variant) || strlen($evaluation_variant) > 80)) {
        throw new \UnexpectedValueException('map_asset_variant_invalid:' . $asset_key);
      }
      return $this->finalize([
        'asset_key' => $asset_key,
        'kind' => $kind,
        'variant' => $evaluation_variant,
        'status' => 'available',
        'url' => $evaluation['url'] ?? NULL,
        'missing_reason' => NULL,
        'source' => 'generated_image',
        'hash' => $evaluation['hash'] ?? NULL,
        'width' => $evaluation['width'] ?? NULL,
        'height' => $evaluation['height'] ?? NULL,
        'mime_type' => $mime_type,
      ], 'asset:' . $asset_key);
    }
    if ($status === 'missing') {
      $reason = $evaluation['missing_reason'] ?? NULL;
      if (!in_array($reason, ['unset', 'file_missing', 'permission_denied', 'load_failed', 'unsupported_type'], TRUE)) {
        throw new \UnexpectedValueException('map_asset_missing_reason_invalid:' . $asset_key);
      }
      $evaluation_variant = $evaluation['variant'] ?? $variant;
      if ($evaluation_variant !== NULL && (!is_string($evaluation_variant) || strlen($evaluation_variant) > 80)) {
        throw new \UnexpectedValueException('map_asset_variant_invalid:' . $asset_key);
      }
      return $this->finalize([
        'asset_key' => $asset_key,
        'kind' => $kind,
        'variant' => $evaluation_variant,
        'status' => 'missing',
        'url' => NULL,
        'missing_reason' => $reason,
        'source' => 'generated_image',
        'hash' => NULL,
        'width' => NULL,
        'height' => NULL,
        'mime_type' => NULL,
      ], 'asset:' . $asset_key);
    }
    throw new \UnexpectedValueException('map_asset_status_invalid:' . $asset_key);
  }

  /**
   * @param array<string, mixed> $record
   *
   * @return array<string, mixed>
   */
  private function finalize(array $record, string $path): array {
    $errors = $this->validator->validateAssetSemantic($record, $path);
    if ($errors !== []) {
      throw new \UnexpectedValueException('map_asset_invalid:' . implode(' | ', $errors));
    }
    return $record;
  }

  /**
   * @return array{0: string, 1: string}
   */
  private static function parseRef(string $object_ref): array {
    $object_ref = trim($object_ref);
    if ($object_ref === '' || !str_contains($object_ref, ':')) {
      throw new \InvalidArgumentException('map_asset_ref_invalid:' . $object_ref);
    }
    [$target_type, $object_id] = explode(':', $object_ref, 2);
    $target_type = strtolower(trim($target_type));
    return [$target_type = self::requireTargetType($target_type), self::requireId($object_id, 'object_ref')];
  }

  private static function requireTargetType(string $target_type): string {
    $target_type = strtolower(trim($target_type));
    if (!in_array($target_type, self::TARGET_TYPES, TRUE)) {
      throw new \InvalidArgumentException('map_asset_target_type_invalid:' . $target_type);
    }
    return $target_type;
  }

  private static function requireId(string $id, string $field): string {
    $id = trim($id);
    if ($id === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9:._-]*$/', $id) || strlen($id) > 191) {
      throw new \InvalidArgumentException('map_asset_id_invalid:' . $field . ':' . $id);
    }
    return $id;
  }

}
