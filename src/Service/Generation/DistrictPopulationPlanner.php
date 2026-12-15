<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Assigns an explicit creature count to unoccupied native district cells.
 */
final class DistrictPopulationPlanner {

  /**
   * Seeded district actor count, rounded up to a whole instance.
   */
  public static function target(int $party_level, string $seed): array {
    if ($party_level < 1 || $party_level > 30
      || $seed === '' || trim($seed) !== $seed || strlen($seed) > 256) {
      throw new \InvalidArgumentException('district_population_target_invalid');
    }
    $draw = hexdec(substr(self::rank($seed, 'population-multiplier', ''), 0, 8));
    $secondary = 0.75 + 4.25 * ($draw / 4294967295);
    return [
      'party_level' => $party_level,
      'base_multiplier' => 1.5,
      'secondary_multiplier' => $secondary,
      'rounding' => 'ceil',
      'actor_count' => (int) ceil($party_level * 1.5 * $secondary),
    ];
  }

  /**
   * @param list<array{actor_id:string, version:string, level:int, name:string, description:string, hex_footprint:int}> $candidates
   *   Resolved canonical creature versions eligible for this environment.
   * @param list<string> $available_cells
   *   Reachable, passable R14 cells excluding obstacles, actors and entrances.
   * @return array{actor_count:int, placements:list<array<string,mixed>>}
   */
  public static function plan(int $actor_count, array $candidates, array $available_cells, string $seed): array {
    if ($actor_count < 1 || $actor_count > ForestCaveDistrictPlanner::MAX_CELLS
      || !array_is_list($candidates) || $candidates === []
      || !array_is_list($available_cells)
      || count($available_cells) > ForestCaveDistrictPlanner::MAX_CELLS
      || $seed === '' || trim($seed) !== $seed || strlen($seed) > 256) {
      throw new \InvalidArgumentException('district_population_input_invalid');
    }
    $definitions = [];
    foreach ($candidates as $candidate) {
      if (!is_array($candidate)
        || !is_string($candidate['actor_id'] ?? NULL)
        || trim($candidate['actor_id']) === ''
        || !is_string($candidate['version'] ?? NULL)
        || trim($candidate['version']) === ''
        || !is_int($candidate['level'] ?? NULL)
        || $candidate['level'] < -1 || $candidate['level'] > 30
        || !is_string($candidate['name'] ?? NULL) || trim($candidate['name']) === ''
        || !is_string($candidate['description'] ?? NULL) || trim($candidate['description']) === '') {
        throw new \InvalidArgumentException('district_population_definition_invalid');
      }
      if (($candidate['hex_footprint'] ?? NULL) !== 1) {
        throw new \DomainException('district_population_multicell_actor_not_supported:' . $candidate['actor_id']);
      }
      $key = $candidate['actor_id'] . ':' . $candidate['version'];
      if (isset($definitions[$key])) {
        throw new \InvalidArgumentException('district_population_duplicate_definition:' . $key);
      }
      $definitions[$key] = $candidate;
    }
    ksort($definitions, SORT_STRING);
    $definitions = array_values($definitions);
    $cells = [];
    foreach ($available_cells as $cell) {
      if (!is_string($cell) || strtolower(trim($cell)) !== $cell
        || H3SpatialHelper::h3CellResolution($cell) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
        throw new \InvalidArgumentException('district_population_cell_invalid');
      }
      if (isset($cells[$cell])) {
        throw new \InvalidArgumentException('district_population_duplicate_cell:' . $cell);
      }
      $cells[$cell] = self::rank($seed, 'cell', $cell);
    }
    if ($actor_count > count($cells)) {
      throw new \DomainException('district_population_insufficient_legal_cells');
    }
    asort($cells, SORT_STRING);
    $placements = [];
    foreach (array_slice(array_keys($cells), 0, $actor_count) as $index => $cell) {
      $ranked = [];
      foreach ($definitions as $candidate) {
        $key = $candidate['actor_id'] . ':' . $candidate['version'];
        $ranked[$key] = self::rank($seed, 'actor:' . $index, $key);
      }
      asort($ranked, SORT_STRING);
      $selected = array_key_first($ranked);
      foreach ($definitions as $candidate) {
        if ($candidate['actor_id'] . ':' . $candidate['version'] === $selected) {
          $placements[] = [
            'instance_key' => self::rank($seed, 'instance', (string) $index),
            'actor_id' => $candidate['actor_id'],
            'version' => $candidate['version'],
            'level' => $candidate['level'],
            'name' => $candidate['name'],
            'description' => $candidate['description'],
            'h3_index' => $cell,
          ];
          break;
        }
      }
    }
    return ['actor_count' => $actor_count, 'placements' => $placements];
  }

  private static function rank(string $seed, string $domain, string $value): string {
    return hash('sha256', json_encode([$seed, $domain, $value], JSON_THROW_ON_ERROR));
  }

}
