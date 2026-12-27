<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Plans editor-authority terrain repairs for published district surfaces.
 *
 * Connects every passable surface cell to the authored start using ordinary
 * R14 H3 neighbors. Same-level border crossings have no special ingress.
 *
 * The planner never mutates storage; callers apply the emitted commands and
 * publish through DungeonEditorService.
 */
final class DistrictTraversalRepairService {

  public function __construct(
    private readonly Connection $database,
  ) {
  }

  /**
   * Computes the repair commands for a published district aggregate.
   *
   * @param array<string, mixed> $aggregate
   *   District aggregate (dungeon, room_placements, metadata including
   *   district_hex_overrides and level_id/world_id/dungeon_h3_origin).
   * @param array<string, mixed> $surface
   *   Compiled district surface (DistrictSurfaceCompiler::compile output).
   * @param array<string, mixed> $connections
   *   Canonical connection rows touching this district.
   *
   * @return array{
   *   commands: list<array{type: string, payload: array<string, mixed>}>,
   *   repairs: list<array<string, mixed>>,
   *   entry_h3: string,
   *   targets: list<string>,
   *   findings: list<string>,
   * }
   */
  public function plan(array $aggregate, array $surface, array $connections = []): array {
    $origin = H3SpatialHelper::districtOrigin($aggregate);
    if ($origin === NULL) {
      return ['commands' => [], 'repairs' => [], 'entry_h3' => '', 'targets' => [], 'findings' => ['district_h3_origin_missing']];
    }
    $cells = [];
    $by_qr = [];
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      if (!is_array($hex)) {
        continue;
      }
      $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? ($hex['h3_index'] ?? ''))));
      if ($h3 === '') {
        continue;
      }
      $cells[$h3] = [
        'q' => (int) ($hex['q'] ?? 0),
        'r' => (int) ($hex['r'] ?? 0),
        'terrain_type' => strtolower(trim((string) ($hex['terrain_type'] ?? ''))),
        'elevation_ft' => (float) ($hex['elevation_ft'] ?? 0),
      ];
      $by_qr[$cells[$h3]['q'] . ':' . $cells[$h3]['r']] = $h3;
    }
    if ($cells === []) {
      return ['commands' => [], 'repairs' => [], 'entry_h3' => '', 'targets' => [], 'findings' => ['district_surface_hexes_missing']];
    }

    $findings = [];
    $commands = [];
    $repairs = [];
    $overrides = is_array($aggregate['metadata']['district_hex_overrides'][''] ?? NULL)
      ? $aggregate['metadata']['district_hex_overrides']['']
      : [];
    $level_id = is_int($aggregate['metadata']['level_id'] ?? NULL)
      ? (int) $aggregate['metadata']['level_id']
      : (int) ($surface['metadata']['level_id'] ?? 0);
    $default_terrain = $level_id < 0 ? 'rough_stone' : 'dirt';

    $entry = $this->entryHex($aggregate, $surface, $by_qr);
    if ($entry === '') {
      return ['commands' => [], 'repairs' => [], 'entry_h3' => '', 'targets' => [], 'findings' => ['district_surface_entry_missing']];
    }
    if (!$this->isPassable($cells[$entry]['terrain_type'])) {
      $elevation = $this->overrideElevation($overrides, $cells[$entry]);
      $commands[] = $this->hexCommand($cells[$entry], $default_terrain, $elevation);
      $repairs[] = $this->repair('entry_blocked', $entry, $cells[$entry], $default_terrain, $elevation);
      $cells[$entry]['terrain_type'] = $default_terrain;
      if ($elevation !== NULL) {
        $cells[$entry]['elevation_ft'] = (float) $elevation;
      }
    }

    $targets = array_keys(array_filter($cells, fn(array $cell): bool => $this->isPassable($cell['terrain_type'])));
    sort($targets, SORT_STRING);
    $reachable = $this->reachable($cells, $entry);
    foreach ($targets as $target) {
      if (isset($reachable[$target])) {
        continue;
      }
      $route = $this->cheapestRoute($cells, $reachable, $target, $default_terrain);
      if ($route === NULL) {
        $findings[] = 'district_traversal_route_missing:' . $target;
        continue;
      }
      foreach ($route['commands'] as $command) {
        $commands[] = $command;
      }
      foreach ($route['repairs'] as $repair) {
        $repair['target'] = $target;
        $repairs[] = $repair;
      }
      foreach ($route['changed'] as $h3 => $state) {
        $cells[$h3] = $state;
      }
      $reachable = $this->reachable($cells, $entry);
      if (!isset($reachable[$target])) {
        $findings[] = 'district_traversal_route_unreachable:' . $target;
      }
    }

    $start = is_array($aggregate['metadata']['district_start_location'] ?? NULL)
      ? $aggregate['metadata']['district_start_location']
      : [];
    if (strtolower(trim((string) ($start['tactical_hex_id'] ?? ''))) === '') {
      $commands[] = [
        'type' => 'set_storyline_start_location',
        'payload' => [
          'placement_id' => '',
          'q' => (int) $cells[$entry]['q'],
          'r' => (int) $cells[$entry]['r'],
        ],
      ];
      $repairs[] = ['reason' => 'start_location_missing', 'h3' => $entry, 'q' => $cells[$entry]['q'], 'r' => $cells[$entry]['r']];
    }

    return [
      'commands' => $commands,
      'repairs' => $repairs,
      'entry_h3' => $entry,
      'targets' => array_values($targets),
      'findings' => array_values(array_unique($findings)),
    ];
  }

  private function repair(string $reason, string $h3, array $cell, string $terrain, ?int $elevation_ft): array {
    $repair = [
      'reason' => $reason,
      'h3' => $h3,
      'q' => $cell['q'],
      'r' => $cell['r'],
      'terrain_type' => $terrain,
    ];
    if ($elevation_ft !== NULL) {
      $repair['elevation_ft'] = $elevation_ft;
    }
    return $repair;
  }

  private function hexCommand(array $cell, string $terrain, ?int $elevation_ft): array {
    $changes = ['terrain_type' => $terrain];
    if ($elevation_ft !== NULL) {
      $changes['elevation_ft'] = $elevation_ft;
    }
    return [
      'type' => 'set_district_hex_properties',
      'payload' => [
        'placement_id' => '',
        'q' => (int) $cell['q'],
        'r' => (int) $cell['r'],
        'changes' => $changes,
      ],
    ];
  }

  /**
   * Elevation already applied to this cell by an R14 profile or explicit
   * override, or NULL when the cell is a plain base cell at elevation 0.
   */
  private function overrideElevation(array $overrides, array $cell): ?int {
    $override = $overrides[$cell['q'] . ':' . $cell['r']] ?? NULL;
    if (is_array($override) && array_key_exists('elevation_ft', $override) && is_int($override['elevation_ft'])) {
      return $override['elevation_ft'];
    }
    if (abs($cell['elevation_ft']) > 0.0001) {
      return (int) round($cell['elevation_ft']);
    }
    return NULL;
  }

  /**
   * Locates the compiled surface entry cell (entrance group default port,
   * else the first passable surface cell).
   */
  private function entryHex(array $aggregate, array $surface, array $by_qr): string {
    $start = strtolower(trim((string) ($aggregate['metadata']['district_start_location']['tactical_hex_id'] ?? '')));
    if ($start !== '') {
      return in_array($start, $by_qr, TRUE) ? $start : '';
    }
    $entrance_group_id = trim((string) ($surface['entrance_group_id'] ?? ''));
    foreach ((array) ($surface['groups'] ?? []) as $group) {
      if (!is_array($group) || (string) ($group['group_id'] ?? '') !== $entrance_group_id) {
        continue;
      }
      $entry = is_array($group['entry_hex'] ?? NULL) ? $group['entry_hex'] : NULL;
      if ($entry !== NULL) {
        $key = (int) ($entry['q'] ?? 0) . ':' . (int) ($entry['r'] ?? 0);
        if (isset($by_qr[$key])) {
          return $by_qr[$key];
        }
      }
      break;
    }
    foreach ($surface['hexes'] ?? [] as $hex) {
      if (is_array($hex) && $this->isPassable((string) ($hex['terrain_type'] ?? ''))) {
        return strtolower(trim((string) ($hex['h3_index_res14'] ?? ($hex['h3_index'] ?? ''))));
      }
    }
    return '';
  }

  private function isPassable(string $terrain): bool {
    return !in_array(strtolower(trim($terrain)), ['void', 'wall', 'solid_rock', 'chasm', 'pit', 'noplatform', 'open_air'], TRUE);
  }

  /**
   * Flood fill passable terrain across ordinary H3 neighbors.
   *
   * @return array<string, bool>
   *   Reachable R14 cells keyed by lowercase H3 index.
   */
  private function reachable(array $cells, string $entry): array {
    $reachable = [];
    if (!isset($cells[$entry]) || !$this->isPassable($cells[$entry]['terrain_type'])) {
      return $reachable;
    }
    $queue = [$entry];
    $reachable[$entry] = TRUE;
    while ($queue !== []) {
      $current = array_shift($queue);
      foreach ($this->neighbors($cells, $current) as $neighbor) {
        if (isset($reachable[$neighbor]) || !$this->isPassable($cells[$neighbor]['terrain_type'])) {
          continue;
        }
        $reachable[$neighbor] = TRUE;
        $queue[] = $neighbor;
      }
    }
    return $reachable;
  }

  /**
   * Inside-district H3 neighbors of a cell.
   *
   * @return list<string>
   */
  private function neighbors(array $cells, string $h3): array {
    $out = [];
    foreach (H3SpatialHelper::h3GridDisk($h3, 1) as $neighbor) {
      if ($neighbor !== $h3 && isset($cells[$neighbor])) {
        $out[] = $neighbor;
      }
    }
    return $out;
  }

  /**
   * Finds the cheapest 6-neighbor route from the reachable set to a target.
   *
   * Open ground costs 0 and blocked cells cost 1.
   *
   * @return array{commands: list<array<string,mixed>>, repairs: list<array<string,mixed>>, changed: array<string,array<string,mixed>>}|null
   */
  private function cheapestRoute(array $cells, array $reachable, string $target, string $default_terrain): ?array {
    if (!isset($cells[$target])) {
      return NULL;
    }
    $dist = [];
    $prev = [];
    $heap = new \SplMinHeap();
    foreach ($reachable as $h3 => $_) {
      $dist[$h3] = 0.0;
      $heap->insert([0.0, $h3]);
    }
    while (!$heap->isEmpty()) {
      [$d, $current] = $heap->extract();
      if (($dist[$current] ?? INF) < $d - 0.0001) {
        continue;
      }
      if ($current === $target) {
        break;
      }
      foreach ($this->neighbors($cells, $current) as $neighbor) {
        $step = $this->isPassable($cells[$neighbor]['terrain_type']) ? 0.0 : 1.0;
        $nd = $d + $step;
        if ($nd < ($dist[$neighbor] ?? INF) - 0.0001) {
          $dist[$neighbor] = $nd;
          $prev[$neighbor] = $current;
          $heap->insert([$nd, $neighbor]);
        }
      }
    }
    if (!array_key_exists($target, $dist)) {
      return NULL;
    }
    $path = [];
    $node = $target;
    while (isset($prev[$node])) {
      $path[] = $node;
      $node = $prev[$node];
    }
    $path = array_reverse($path);

    $commands = [];
    $repairs = [];
    $changed = [];
    foreach ($path as $h3) {
      $cell = $cells[$h3];
      if (!$this->isPassable($cell['terrain_type'])) {
        $commands[] = $this->hexCommand($cell, $default_terrain, NULL);
        $repairs[] = $this->repair('blocked_cell', $h3, $cell, $default_terrain, NULL);
        $cell['terrain_type'] = $default_terrain;
        $changed[$h3] = $cell;
      }
    }
    return ['commands' => $commands, 'repairs' => $repairs, 'changed' => $changed];
  }

}
