<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Geometry;

/**
 * Canonical rules for vertical transitions between adjacent district levels.
 *
 * Upper layers carry a descending stair run from 0 to -20 ft; lower layers
 * carry the matching ascending surface from +20 to 0 ft. The fifth cell is
 * the landing shared with the adjacent layer's threshold.
 */
final class DistrictTransitionRules {

  public const PATH_LENGTH = 5;

  public const ANCHOR_INDEX = 2;

  public const TERRAIN = 'stairs';

  public const UPPER_ELEVATIONS = [0, -5, -10, -15, -20];

  public const LOWER_ELEVATIONS = [20, 15, 10, 5, 0];

  public const ELEVATION_MIN = -20;

  public const ELEVATION_MAX = 20;

  public const MIN_PATH_LENGTH = 5;

  public const MAX_PATH_LENGTH = 20;

  public static function elevationProfileForLength(bool $upper, int $length): array {
    if ($length < self::MIN_PATH_LENGTH || $length > self::MAX_PATH_LENGTH) {
      throw new \InvalidArgumentException('district_transition_path_length_invalid');
    }
    $profile = [];
    for ($index = 0; $index < $length; $index++) {
      $upper_value = -(int) round($index * 20 / ($length - 1));
      $profile[] = $upper ? $upper_value : 20 + $upper_value;
    }
    $profile[0] = $upper ? 0 : 20;
    $profile[$length - 1] = $upper ? -20 : 0;
    return $profile;
  }

  public static function normalizeElevationFt(mixed $value): ?int {
    if (is_int($value) || is_float($value)) {
      $numeric = (float) $value;
    }
    elseif (is_string($value) && is_numeric($value)) {
      $numeric = (float) $value;
    }
    else {
      return NULL;
    }
    if (!is_finite($numeric)) {
      return NULL;
    }
    $rounded = (int) round($numeric);
    return max(self::ELEVATION_MIN, min(self::ELEVATION_MAX, $rounded));
  }

  /**
   * Expected elevation profile for a layer ordered from higher to lower level.
   *
   * @return list<int>
   */
  public static function elevationProfile(bool $upper): array {
    return $upper ? self::UPPER_ELEVATIONS : self::LOWER_ELEVATIONS;
  }

  public static function expectedElevation(bool $upper, int $index): int {
    $profile = self::elevationProfile($upper);
    return $profile[$index] ?? 0;
  }

  public static function canonicalConnectionId(
    string $world_id,
    int $from_level,
    string $from_h3,
    int $to_level,
    string $to_h3,
  ): string {
    return 'stair-level-' . substr(hash('sha256', implode('|', [
      $world_id,
      $from_level,
      $from_h3,
      $to_level,
      $to_h3,
    ])), 0, 32);
  }

  public static function connectorDescription(
    int $from_level,
    string $from_h3,
    int $to_level,
    string $to_h3,
  ): string {
    return sprintf(
      'Canonical level %d H3 %s to level %d H3 %s stair transition.',
      $from_level,
      $from_h3,
      $to_level,
      $to_h3,
    );
  }

  /**
   * Build the expected directional connector row data for one side.
   *
   * @return array<string,mixed>
   */
  public static function expectedConnector(
    string $world_id,
    string $from_dungeon_id,
    string $from_room_id,
    int $from_level,
    string $from_h3,
    string $to_dungeon_id,
    string $to_room_id,
    int $to_level,
    string $to_h3,
    array $from_hex,
    array $to_hex,
  ): array {
    return [
      'connection_id' => self::canonicalConnectionId($world_id, $from_level, $from_h3, $to_level, $to_h3),
      'world_id' => $world_id,
      'dungeon_id' => $from_dungeon_id,
      'to_dungeon_id' => $to_dungeon_id,
      'from_level_id' => $from_level,
      'to_level_id' => $to_level,
      'from_room_id' => $from_room_id,
      'to_room_id' => $to_room_id,
      'from_h3_index_res14' => $from_h3,
      'to_h3_index_res14' => $to_h3,
      'from_hex_q' => (int) $from_hex['q'],
      'from_hex_r' => (int) $from_hex['r'],
      'to_hex_q' => (int) $to_hex['q'],
      'to_hex_r' => (int) $to_hex['r'],
      'kind' => 'stairs',
      'direction' => 'one_way',
      'default_state' => 'open',
      'is_discovered_default' => 1,
      'description' => self::connectorDescription($from_level, $from_h3, $to_level, $to_h3),
    ];
  }

  /**
   * Compare a persisted connector row against canonical expectations.
   *
   * @return list<string>
   *   Names of mismatched fields (empty when canonical).
   */
  public static function connectorMismatches(array $row, array $expected): array {
    $mismatches = [];
    foreach ($expected as $field => $value) {
      $actual = $row[$field] ?? NULL;
      if (in_array($field, ['from_level_id', 'to_level_id', 'from_hex_q', 'from_hex_r', 'to_hex_q', 'to_hex_r', 'is_discovered_default'], TRUE)) {
        if ((int) $actual !== (int) $value) {
          $mismatches[] = $field;
        }
        continue;
      }
      if ((string) ($actual ?? '') !== (string) $value) {
        $mismatches[] = $field;
      }
    }
    return $mismatches;
  }

  /**
   * Return the first structural problem with an ordered transition path.
   *
   * @param list<array{q:int,r:int}> $cells
   *   Level-space q/r coordinates ordered higher to lower.
   *
   * @return array{code:string,message:string}|null
   */
  public static function pathProblem(array $cells): ?array {
    $length = count($cells);
    if ($length < self::MIN_PATH_LENGTH || $length > self::MAX_PATH_LENGTH) {
      return [
        'code' => 'count',
        'message' => sprintf('A level transition path must contain %d-%d cells; found %d.', self::MIN_PATH_LENGTH, self::MAX_PATH_LENGTH, $length),
      ];
    }
    $seen = [];
    foreach ($cells as $index => $cell) {
      $key = (int) $cell['q'] . ':' . (int) $cell['r'];
      if (isset($seen[$key])) {
        return [
          'code' => 'duplicate',
          'message' => sprintf('Level transition path repeats cell %s.', $key),
        ];
      }
      $seen[$key] = $index;
    }
    for ($index = 1; $index < $length; $index++) {
      $distance = RoomPortEdgePolicy::hexDistance(
        ['q' => (int) $cells[$index - 1]['q'], 'r' => (int) $cells[$index - 1]['r']],
        ['q' => (int) $cells[$index]['q'], 'r' => (int) $cells[$index]['r']],
      );
      if ($distance !== 1) {
        return [
          'code' => 'contiguous',
          'message' => sprintf('Level transition path cells %d and %d are not adjacent (distance %d).', $index - 1, $index, $distance),
        ];
      }
    }
    return NULL;
  }

  /**
   * Order cells uphill-to-downhill using their elevations.
   *
   * @param list<array<string,mixed>> $cells
   *   Marker data containing q, r and elevation_ft.
   *
   * @return list<array<string,mixed>>
   *   Cells sorted from highest elevation to lowest.
   */
  public static function orderByElevation(array $cells): array {
    $sorted = array_values($cells);
    usort($sorted, static fn(array $a, array $b): int =>
      [(int) ($b['elevation_ft'] ?? 0), (int) ($a['q'] ?? 0), (int) ($a['r'] ?? 0)]
      <=>
      [(int) ($a['elevation_ft'] ?? 0), (int) ($b['q'] ?? 0), (int) ($b['r'] ?? 0)]);
    return $sorted;
  }

}
