<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Produces bounded, unpublished native-H3 district proposals.
 */
final class ForestCaveDistrictPlanner {

  public const SCHEMA_VERSION = 'forest-cave-district-proposal-v1';
  public const MAX_CELLS = 2401;

  /**
   * Plan a forest at level zero or a cave at any nonzero signed level.
   *
   * Footprint and transition cells are lists of distinct, canonical lowercase
   * R14 H3 indexes. The nonempty footprint has at most 2401 cells, must be
   * connected, and must contain the entrance and every transition. Level is
   * any signed integer. Seed is a nonblank, trimmed string of at most 256 bytes.
   * Inputs are sorted internally and never modified.
   *
   * Each returned cell has h3_index, terrain_type, passable and role. Cave
   * walls are nonpassable; chambers and corridors are physically connected
   * via R14 neighbors. Forest obstacle proposals occupy otherwise passable
   * ground and must be treated as blocking when evaluating traversal.
   * They are draft descriptions, not persisted canonical definitions.
   *
   * @param list<string> $footprint
   * @param list<string> $transition_cells
   * @return array<string, mixed>
   */
  public static function plan(array $footprint, string $entrance_cell, array $transition_cells, string $seed, int $level, array $options = []): array {
    self::assertIdentity($seed, 'seed');
    $cells = self::validateCells($footprint, 'footprint', FALSE);
    $transitions = self::validateCells($transition_cells, 'transition cells', TRUE);
    self::assertCell($entrance_cell);
    $set = array_fill_keys($cells, TRUE);
    foreach ([$entrance_cell, ...$transitions] as $required) {
      if (!isset($set[$required])) {
        throw new \InvalidArgumentException('Required cell is outside the footprint: ' . $required);
      }
    }

    $neighbors = [];
    foreach ($cells as $cell) {
      $neighbors[$cell] = array_values(array_filter(
        array_slice(H3SpatialHelper::h3GridDisk($cell, 1), 1),
        static fn(string $neighbor): bool => isset($set[$neighbor])
      ));
    }
    // A single native-neighbor BFS tree gives bounded, reproducible paths.
    $parents = [$entrance_cell => NULL];
    $queue = [$entrance_cell];
    for ($i = 0; $i < count($queue); $i++) {
      foreach ($neighbors[$queue[$i]] as $neighbor) {
        if (!array_key_exists($neighbor, $parents)) {
          $parents[$neighbor] = $queue[$i];
          $queue[] = $neighbor;
        }
      }
    }
    if (count($parents) !== count($cells)) {
      throw new \InvalidArgumentException('Footprint must be connected by native H3 neighbors.');
    }

    $protected = [$entrance_cell => TRUE];
    foreach ($transitions as $cell) {
      self::addPath($cell, $parents, $protected);
    }
    $obstacles = [];
    $chambers = [];
    if ($level !== 0) {
      $chambers[$entrance_cell] = TRUE;
      $centers = [$entrance_cell];
      foreach ($cells as $cell) {
        if ($cell !== $entrance_cell && count($centers) < 64 && self::bucket('chamber', [$seed, (string) $level, $cell], 35) === 0) {
          $centers[] = $cell;
        }
      }
      foreach ($centers as $center) {
        self::addPath($center, $parents, $protected);
        $chambers[$center] = TRUE;
        foreach ($neighbors[$center] as $neighbor) {
          $chambers[$neighbor] = TRUE;
        }
      }
    }

    $blocked = [];
    if ($level === 0) {
      $wall_percent = (float) ($options['wall_percent'] ?? 20);
      $grass_percent = (float) ($options['grass_percent'] ?? 40);
      $distribution = (string) ($options['distribution'] ?? 'clustered');
      if (!is_finite($wall_percent) || !is_finite($grass_percent)
        || $wall_percent < 0 || $grass_percent < 0
        || $wall_percent + $grass_percent > 100
        || !in_array($distribution, ['clustered', 'scattered'], TRUE)) {
        throw new \InvalidArgumentException('district_generation_profile_options_invalid');
      }
      $wall_target = max(0, (int) round(count($cells) * $wall_percent / 100));
      $wall_candidates = array_values(array_filter(
        $cells,
        static fn(string $cell): bool => !isset($protected[$cell]),
      ));
      if ($distribution === 'clustered') {
        $wall_centers = self::regionCenters($wall_candidates, $neighbors, $seed, 'forest-wall-centers');
        $wall_region_distance = self::regionDistances($neighbors, $wall_centers);
        usort($wall_candidates, static fn(string $left, string $right): int => [
          $wall_region_distance[$left] ?? PHP_INT_MAX,
          hash('sha256', $seed . ':forest-wall:' . $left),
        ] <=> [
          $wall_region_distance[$right] ?? PHP_INT_MAX,
          hash('sha256', $seed . ':forest-wall:' . $right),
        ]);
      }
      else {
        usort($wall_candidates, static fn(string $left, string $right): int =>
          strcmp(hash('sha256', $seed . ':forest-wall:' . $left), hash('sha256', $seed . ':forest-wall:' . $right))
        );
      }
      $types = ['old_growth_tree', 'fallen_log', 'thorn_thicket', 'mossy_boulder'];
      foreach ($wall_candidates as $cell) {
        if (count($blocked) >= $wall_target) {
          break;
        }
        $candidate_blocked = $blocked + [$cell => TRUE];
        if (!self::isConnected($neighbors, $entrance_cell, $candidate_blocked)) {
          continue;
        }
        $blocked = $candidate_blocked;
        $type = $types[self::bucket('forest-obstacle-type', [$seed, $cell], count($types))];
        $obstacles[] = [
          'h3_index' => $cell,
          'family' => 'obstacle',
          'category' => 'custom',
          'type' => $type,
          'description' => match ($type) {
            'old_growth_tree' => 'A broad old tree rises above the forest floor.',
            'fallen_log' => 'A fallen trunk lies across the mossy ground.',
            'thorn_thicket' => 'Dense thorny undergrowth blocks this patch of forest.',
            'mossy_boulder' => 'A weathered boulder is covered in damp moss.',
          },
          'passable' => FALSE,
        ];
      }
      $open_cells = array_values(array_filter($cells, static fn(string $cell): bool => !isset($blocked[$cell])));
      if ($distribution === 'clustered') {
        $grass_centers = self::regionCenters($open_cells, $neighbors, $seed, 'forest-grass-centers');
        $grass_region_distance = self::regionDistances($neighbors, $grass_centers);
        usort($open_cells, static fn(string $left, string $right): int => [
          $grass_region_distance[$left] ?? PHP_INT_MAX,
          hash('sha256', $seed . ':forest-grass:' . $left),
        ] <=> [
          $grass_region_distance[$right] ?? PHP_INT_MAX,
          hash('sha256', $seed . ':forest-grass:' . $right),
        ]);
      }
      else {
        usort($open_cells, static fn(string $left, string $right): int =>
          strcmp(hash('sha256', $seed . ':forest-grass:' . $left), hash('sha256', $seed . ':forest-grass:' . $right))
        );
      }
      $grass_target = min(count($open_cells), (int) round(count($cells) * $grass_percent / 100));
      $grass = array_fill_keys(array_slice($open_cells, 0, $grass_target), TRUE);
    }

    $result_cells = [];
    foreach ($cells as $cell) {
      if ($level === 0) {
        $terrain = isset($blocked[$cell])
          ? 'wall'
          : (isset($grass[$cell]) ? 'grass' : 'dirt');
        $result_cells[] = [
          'h3_index' => $cell,
          'terrain_type' => $terrain,
          'passable' => !isset($blocked[$cell]),
          'role' => 'ground',
        ];
      }
      else {
        $role = isset($chambers[$cell]) ? 'chamber' : (isset($protected[$cell]) ? 'corridor' : 'wall');
        $result_cells[] = [
          'h3_index' => $cell,
          'terrain_type' => $role === 'wall' ? 'wall' : 'rough_stone',
          'passable' => $role !== 'wall',
          'role' => $role,
        ];
      }
    }

    $protected_cells = array_keys($protected);
    sort($protected_cells, SORT_STRING);
    return [
      'schema_version' => self::SCHEMA_VERSION,
      'level' => $level,
      'profile' => $level === 0 ? 'forest' : 'cave',
      'seed' => $seed,
      'description' => $level === 0
        ? 'A forest of old trees and mossy ground, threaded by clear routes.'
        : 'A cave of rough stone with chambers joined by continuous passages.',
      'entrance_cell' => $entrance_cell,
      'transition_cells' => $transitions,
      'protected_cells' => $protected_cells,
      'generation_options' => [
        'distribution' => (string) ($distribution ?? 'clustered'),
        'wall_percent' => (float) ($wall_percent ?? 20),
        'grass_percent' => (float) ($grass_percent ?? 40),
      ],
      'cells' => $result_cells,
      'obstacles' => $obstacles,
    ];
  }

  /**
   * Stable profile-aware vertical-pair proposal for any signed upper level.
   *
   * This selects a connection between $level and $level - 1, whether that lies
   * above or below level zero. It is a proposal only: callers must separately
   * validate and materialize both endpoints. Campaign and world identifiers
   * must be stable, nonblank, trimmed strings up to 256 bytes; the cell is a
   * canonical R10 district index and level is the upper level of the pair.
   * SHA-256 of length-prefixed identity components is bucketed by the
   * profile's configured percentage.
   */
  public static function proposesDownward(
    string $campaign_id,
    string $world_id,
    string $cell,
    int $level,
    ?string $profile = NULL,
  ): bool {
    self::assertIdentity($campaign_id, 'campaign id');
    self::assertIdentity($world_id, 'world id');
    $profile ??= DistrictProfileRegistry::profileForLevel($level);
    $probability = DistrictProfileRegistry::downwardOpeningProbability($profile);
    if (!preg_match('/^[0-9a-f]{15}$/D', $cell)
      || H3SpatialHelper::h3CellResolution($cell) !== H3SpatialHelper::DISTRICT_RESOLUTION) {
      throw new \InvalidArgumentException('Downward selection requires a canonical R10 district cell.');
    }
    if ($probability <= 0) {
      return FALSE;
    }
    if ($probability >= 100) {
      return TRUE;
    }
    return self::bucket(
      'downward',
      [$campaign_id, $world_id, $cell, (string) $level, DistrictProfileRegistry::canonicalize($profile)],
      100,
    ) < $probability;
  }

  public static function transitionPathLength(
    string $campaign_id,
    string $world_id,
    string $cell,
    int $level,
    string $profile,
  ): int {
    self::assertIdentity($campaign_id, 'campaign id');
    self::assertIdentity($world_id, 'world id');
    return DistrictProfileRegistry::TRANSITION_PATH_MIN_LENGTH
      + self::bucket(
        'vertical-path-length',
        [$campaign_id, $world_id, $cell, (string) $level, DistrictProfileRegistry::canonicalize($profile)],
        DistrictProfileRegistry::TRANSITION_PATH_MAX_LENGTH
          - DistrictProfileRegistry::TRANSITION_PATH_MIN_LENGTH
          + 1,
      );
  }

  private static function assertIdentity(string $value, string $name): void {
    if ($value === '' || trim($value) !== $value || strlen($value) > 256) {
      throw new \InvalidArgumentException($name . ' must be nonblank, trimmed, and at most 256 bytes.');
    }
  }

  private static function assertCell(string $cell): void {
    if (!preg_match('/^8e[0-9a-f]{13}$/D', $cell) || H3SpatialHelper::h3CellResolution($cell) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
      throw new \InvalidArgumentException('Expected a canonical lowercase R14 H3 cell: ' . $cell);
    }
  }

  /**
   * @return list<string>
   */
  private static function validateCells(array $cells, string $name, bool $allow_empty): array {
    if (!array_is_list($cells) || (!$allow_empty && $cells === []) || count($cells) > self::MAX_CELLS) {
      throw new \InvalidArgumentException($name . ' must be a bounded list' . ($allow_empty ? '.' : ' with at least one cell.'));
    }
    $seen = [];
    foreach ($cells as $cell) {
      if (!is_string($cell)) {
        throw new \InvalidArgumentException($name . ' must contain only H3 strings.');
      }
      self::assertCell($cell);
      if (isset($seen[$cell])) {
        throw new \InvalidArgumentException($name . ' contains a duplicate cell: ' . $cell);
      }
      $seen[$cell] = TRUE;
    }
    sort($cells, SORT_STRING);
    return $cells;
  }

  private static function addPath(string $cell, array $parents, array &$path): void {
    while (!isset($path[$cell])) {
      $path[$cell] = TRUE;
      $cell = $parents[$cell];
    }
  }

  private static function isConnected(array $neighbors, string $entrance, array $blocked): bool {
    $seen = [$entrance => TRUE];
    $queue = [$entrance];
    for ($i = 0; $i < count($queue); $i++) {
      foreach ($neighbors[$queue[$i]] as $neighbor) {
        if (!isset($blocked[$neighbor]) && !isset($seen[$neighbor])) {
          $seen[$neighbor] = TRUE;
          $queue[] = $neighbor;
        }
      }
    }
    return count($seen) === count($neighbors) - count($blocked);
  }

  /**
   * Chooses dispersed centers so equal-seeded totals produce coherent regions.
   *
   * @param list<string> $candidates
   * @param array<string, list<string>> $neighbors
   * @return list<string>
   */
  private static function regionCenters(array $candidates, array $neighbors, string $seed, string $domain): array {
    if ($candidates === []) {
      return [];
    }
    $ranked = $candidates;
    usort($ranked, static fn(string $left, string $right): int =>
      strcmp(hash('sha256', $seed . ':' . $domain . ':' . $left), hash('sha256', $seed . ':' . $domain . ':' . $right))
    );
    $target = min(count($ranked), max(2, (int) round(sqrt(count($neighbors)) / 4)));
    $minimum_spacing = max(2, (int) floor(sqrt(count($neighbors) / max(1, $target)) / 2));
    $centers = [];
    $distances = [];
    foreach ($ranked as $candidate) {
      if (isset($distances[$candidate]) && $distances[$candidate] < $minimum_spacing) {
        continue;
      }
      $centers[] = $candidate;
      $distances = self::mergeRegionDistances($neighbors, [$candidate], $distances);
      if (count($centers) >= $target) {
        return $centers;
      }
    }
    foreach ($ranked as $candidate) {
      if (!in_array($candidate, $centers, TRUE)) {
        $centers[] = $candidate;
        if (count($centers) >= $target) {
          break;
        }
      }
    }
    return $centers;
  }

  /**
   * @param array<string, list<string>> $neighbors
   * @param list<string> $centers
   * @return array<string, int>
   */
  private static function regionDistances(array $neighbors, array $centers): array {
    return self::mergeRegionDistances($neighbors, $centers, []);
  }

  /**
   * @param array<string, list<string>> $neighbors
   * @param list<string> $centers
   * @param array<string, int> $existing
   * @return array<string, int>
   */
  private static function mergeRegionDistances(array $neighbors, array $centers, array $existing): array {
    $distances = $existing;
    $queue = [];
    foreach ($centers as $center) {
      if (!isset($neighbors[$center])) {
        continue;
      }
      $distances[$center] = 0;
      $queue[] = $center;
    }
    for ($index = 0; $index < count($queue); $index++) {
      $cell = $queue[$index];
      $next_distance = $distances[$cell] + 1;
      foreach ($neighbors[$cell] ?? [] as $neighbor) {
        if (isset($distances[$neighbor]) && $distances[$neighbor] <= $next_distance) {
          continue;
        }
        $distances[$neighbor] = $next_distance;
        $queue[] = $neighbor;
      }
    }
    return $distances;
  }

  /**
   * Domain-separated, unambiguous hash bucket without mutable random state.
   */
  private static function bucket(string $domain, array $parts, int $modulus): int {
    $input = '';
    foreach ([$domain, ...$parts] as $part) {
      $input .= strlen($part) . ':' . $part;
    }
    $hash = hash('sha256', $input);
    $value = 0;
    foreach (str_split($hash) as $digit) {
      $value = ($value * 16 + hexdec($digit)) % $modulus;
    }
    return $value;
  }

}
