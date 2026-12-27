<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\dungeoncrawler_content\Service\DistrictElevationService;

/**
 * Materializes private generated canonical districts through the copy owner.
 */
final class ForestCaveDistrictProvisioner implements ForestCaveDistrictProvisionerInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly PublishedDistrictCopyService $copies,
    private readonly ?ForestCavePopulationInterface $population = NULL,
    private readonly ?ConnectorDefinitionService $connectors = NULL,
    private readonly ?DistrictElevationService $elevations = NULL,
    private readonly ?DistrictCompileValidationService $validator = NULL,
  ) {}

  public function provision(array $request): string {
    $source_id = $this->sourceId($request);
    $stored = $this->database->select('dc_forest_cave_district_sources', 's')
      ->fields('s')->condition('source_id', $source_id)->execute()->fetchAssoc();
    if ($stored !== FALSE) {
      if ((int) $stored['campaign_id'] !== $request['campaign_id']
        || !hash_equals((string) $stored['payload_hash'], hash('sha256', (string) $stored['source_payload']))) {
        throw new \RuntimeException('forest_cave_source_integrity_invalid');
      }
      $snapshot = json_decode((string) $stored['source_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (($snapshot['request'] ?? NULL) !== $request) {
        throw new \RuntimeException('forest_cave_source_request_mismatch');
      }
    }
    else {
      $snapshot = $this->generate($request, $source_id);
      if (($snapshot['proposal']['stairs'] ?? []) !== [] && !$this->database->inTransaction()) {
        throw new \LogicException('forest_cave_stairs_transaction_required');
      }
      $encoded = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
      $this->database->insert('dc_forest_cave_district_sources')->fields([
        'source_id' => $source_id,
        'campaign_id' => $request['campaign_id'],
        'source_payload' => $encoded,
        'payload_hash' => hash('sha256', $encoded),
        'created' => time(),
      ])->execute();
    }
    if (($snapshot['proposal']['stairs'] ?? []) !== [] && !$this->database->inTransaction()) {
      throw new \LogicException('forest_cave_stairs_transaction_required');
    }
    $published = $snapshot['canonical'];
    $surface = $published['aggregate']['metadata']['compiled_surface'];
    $this->assertMovementContract($snapshot);
    $package = $this->copies->buildPackage($published, TRUE);
    $copy = $this->copies->copyIntoCampaign($request['campaign_id'], '', $package, time(), $surface);
    return (string) $copy['runtime_dungeon_id'];
  }

  public function linkStairs(int $campaign_id, string $upper_runtime_id, string $lower_runtime_id): void {
    if ($this->connectors === NULL) {
      throw new \RuntimeException('forest_cave_stair_authority_unavailable');
    }
    $this->connectors->saveCampaignCanonicalPairedStairs($campaign_id, $upper_runtime_id, $lower_runtime_id);
  }

  public function populate(array $request, string $runtime_district_id): void {
    if ($this->population === NULL) {
      throw new \RuntimeException('forest_cave_population_authority_unavailable');
    }
    $encoded = $this->database->select('dc_forest_cave_district_sources', 's')
      ->fields('s', ['source_payload'])
      ->condition('source_id', $this->sourceId($request))
      ->condition('campaign_id', $request['campaign_id'])
      ->execute()->fetchField();
    if (!is_string($encoded)) {
      throw new \RuntimeException('forest_cave_source_missing');
    }
    $snapshot = json_decode($encoded, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->population->populate($request, $runtime_district_id, $snapshot['proposal']);
  }

  /**
   * Hard-fails provision when the compiled district cannot be traversed.
   *
   * @param array<string, mixed> $snapshot
   *   Generated or stored source snapshot.
   */
  private function assertMovementContract(array $snapshot): void {
    $published = is_array($snapshot['canonical'] ?? NULL) ? $snapshot['canonical'] : [];
    $aggregate = is_array($published['aggregate'] ?? NULL) ? $published['aggregate'] : [];
    $surface = $aggregate['metadata']['compiled_surface'] ?? NULL;
    if (!is_array($surface) || $surface === []) {
      throw new \RuntimeException('forest_cave_district_surface_missing');
    }
    $rooms = [];
    $group_room_id = NULL;
    foreach ((array) ($surface['groups'] ?? []) as $group) {
      if (is_array($group) && (string) ($group['group_id'] ?? '') === (string) ($surface['entrance_group_id'] ?? '')) {
        $group_room_id = is_string($group['group_id'] ?? NULL) && $group['group_id'] !== ''
          ? $group['group_id']
          : (is_string($group['room_id'] ?? NULL) && $group['room_id'] !== '' ? $group['room_id'] : NULL);
        break;
      }
    }
    $hexes = [];
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      if (!is_array($hex) || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
        continue;
      }
      $hexes[] = $hex;
    }
    if ($group_room_id === NULL || $hexes === []) {
      throw new \RuntimeException('forest_cave_district_surface_invalid');
    }
    $rooms[$group_room_id] = [
      'room_id' => $group_room_id,
      'room_type' => 'street',
      'hexes' => $hexes,
      'entry_ports' => $surface['entry_ports'] ?? [],
    ];
    $validator = $this->validator ?? new DistrictCompileValidationService();
    $receipt = $validator->validate($aggregate, $rooms, [
      'neighbor_r14_elevations' => $this->neighborElevations($surface),
    ]);
    if (empty($receipt['valid'])) {
      $codes = array_values(array_unique(array_map(
        static fn(array $blocker): string => (string) ($blocker['code'] ?? 'district_compile_invalid'),
        (array) ($receipt['blockers'] ?? []),
      )));
      throw new \RuntimeException('forest_cave_district_contract_failed:' . implode(',', $codes));
    }
  }

  /**
   * Resolves external R14 neighbor elevations when elevation authority exists.
   *
   * @return array<string, int>
   *   Map of external R14 h3_index to relative feet.
   */
  private function neighborElevations(array $surface): array {
    if (!$this->elevations instanceof DistrictElevationService) {
      return [];
    }
    $district_r10 = NULL;
    $district_cells = [];
    foreach ((array) ($surface['hexes'] ?? []) as $hex) {
      $r14 = is_array($hex) ? ($hex['h3_index_res14'] ?? NULL) : NULL;
      if (!is_string($r14) || $r14 === '') {
        continue;
      }
      $district_cells[$r14] = TRUE;
      if ($district_r10 === NULL) {
        try {
          $district_r10 = H3SpatialHelper::h3CellParent($r14, H3SpatialHelper::DISTRICT_RESOLUTION);
        }
        catch (\Throwable) {
          return [];
        }
      }
    }
    if ($district_r10 === NULL) {
      return [];
    }
    $ring = [];
    try {
      $neighbors = H3SpatialHelper::h3GridDisk($district_r10, 1);
    }
    catch (\Throwable) {
      return [];
    }
    foreach (array_slice($neighbors, 1) as $neighbor_r10) {
      $neighbor_origin = H3SpatialHelper::h3CellCenter($neighbor_r10);
      $neighbor_anchor = H3SpatialHelper::latLngToH3Index(
        (float) $neighbor_origin['latitude'],
        (float) $neighbor_origin['longitude'],
        H3SpatialHelper::TACTICAL_RESOLUTION,
      );
      if (H3SpatialHelper::h3CellParent($neighbor_anchor, H3SpatialHelper::DISTRICT_RESOLUTION) !== $neighbor_r10) {
        throw new \RuntimeException('forest_cave_neighbor_anchor_mismatch:' . $neighbor_r10);
      }
      foreach (H3SpatialHelper::districtTacticalCells($neighbor_anchor) as $cell) {
        $ring[$cell] = TRUE;
      }
    }
    $external = [];
    foreach ($district_cells as $r14 => $_) {
      try {
        foreach (H3SpatialHelper::h3GridDisk((string) $r14, 1) as $neighbor) {
          if (!isset($district_cells[$neighbor]) && isset($ring[$neighbor])) {
            $external[$neighbor] = TRUE;
          }
        }
      }
      catch (\Throwable) {
        continue;
      }
    }
    if ($external === []) {
      return [];
    }
    try {
      $absolute = $this->elevations->resolveElevations(array_keys($external));
    }
    catch (\Throwable) {
      return [];
    }
    $meters = array_values(array_filter($absolute, 'is_numeric'));
    if ($meters === []) {
      return [];
    }
    sort($meters, SORT_NUMERIC);
    $count = count($meters);
    $middle = intdiv($count, 2);
    $baseline = $count % 2 === 0 ? ((float) $meters[$middle - 1] + (float) $meters[$middle]) / 2.0 : (float) $meters[$middle];
    $result = [];
    foreach ($external as $cell => $_) {
      $value = $absolute[$cell] ?? NULL;
      if (!is_numeric($value)) {
        continue;
      }
      $delta_ft = ((float) $value - $baseline) * 3.280839895;
      $result[$cell] = max(-20, min(20, (int) (round($delta_ft / 5.0) * 5)));
    }
    return $result;
  }

  private function sourceId(array $request): string {
    return 'fc-' . substr(hash('sha256', json_encode([
      $request['campaign_id'], $request['world_id'], $request['level_id'], $request['district_h3'],
    ], JSON_THROW_ON_ERROR)), 0, 60);
  }

  private function generate(array $request, string $source_id): array {
    $center = H3SpatialHelper::h3CellCenter($request['district_h3']);
    $entry = H3SpatialHelper::latLngToH3Index($center['latitude'], $center['longitude'], 14);
    if (H3SpatialHelper::h3CellParent($entry, 10) !== $request['district_h3']) {
      throw new \RuntimeException('forest_cave_district_center_invalid');
    }
    $footprint = H3SpatialHelper::districtTacticalCells($entry);
    $footprint_set = array_fill_keys($footprint, TRUE);
    $border = [];
    $neighbors = array_fill_keys(array_slice(H3SpatialHelper::h3GridDisk($request['district_h3'], 1), 1), TRUE);
    foreach ($footprint as $cell) {
      foreach (H3SpatialHelper::h3GridDisk($cell, 1) as $neighbor) {
        if (!isset($footprint_set[$neighbor])) {
          $other = H3SpatialHelper::h3CellParent($neighbor, 10);
          if (!isset($neighbors[$other])) {
            continue;
          }
          $pair = [$cell, $neighbor];
          sort($pair, SORT_STRING);
          $key = implode(':', $pair);
          if (!isset($border[$other]) || $key < $border[$other]['key']) {
            $border[$other] = ['key' => $key, 'cell' => $cell];
          }
        }
      }
    }
    if (count($border) !== count($neighbors)) {
      throw new \RuntimeException('forest_cave_native_border_unavailable');
    }
    $seed = hash('sha256', json_encode([$request['seed'], $source_id], JSON_THROW_ON_ERROR));
    $transition_cells = array_values(array_unique(array_column($border, 'cell')));
    $stairs = [];
    $pairs = ['down' => $request['level_id']];
    if ($request['level_id'] < PHP_INT_MAX) {
      $pairs['up'] = $request['level_id'] + 1;
    }
    foreach ($pairs as $direction => $upper_level) {
      $paired_below = ($request['vertical_rule'] ?? ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER)
        === ForestCaveDistrictQueue::VERTICAL_RULE_PAIRED_BELOW
        && $upper_level === 0;
      if (
        !$paired_below
        && !ForestCaveDistrictPlanner::proposesDownward(
          (string) $request['campaign_id'],
          $request['world_id'],
          $request['district_h3'],
          $upper_level,
        )
      ) {
        continue;
      }
      $sign = abs($upper_level % 2) === 0 ? 1 : -1;
      $path = [];
      for ($i = 1; $i <= 5; $i++) {
        $cell = H3SpatialHelper::h3CellAtOffset($entry, $sign * $i, 0);
        if (!isset($footprint_set[$cell])) {
          throw new \RuntimeException('forest_cave_stair_path_outside_district');
        }
        $path[] = $cell;
      }
      $stairs[$direction] = $path;
      $transition_cells = array_values(array_unique([...$transition_cells, ...$path]));
    }
    $proposal = ForestCaveDistrictPlanner::plan($footprint, $entry, $transition_cells, $seed, $request['level_id']);
    $proposal['stairs'] = $stairs;
    $elevations = [];
    foreach ($stairs as $direction => $path) {
      foreach ($path as $index => $cell) {
        $elevations[$cell] = ($direction === 'down' ? 0 : 20) - 5 * $index;
      }
    }
    $obstacles = array_column($proposal['obstacles'], NULL, 'h3_index');
    $hexes = [];
    foreach ($proposal['cells'] as $cell) {
      $hex = H3SpatialHelper::h3CellOffset($entry, $cell['h3_index']) + [
        'terrain_type' => isset($elevations[$cell['h3_index']]) ? 'stairs' : $cell['terrain_type'],
        'passable' => $cell['passable'],
        'elevation_ft' => $elevations[$cell['h3_index']] ?? 0,
        'lighting' => $request['level_id'] === 0 ? 'bright_light' : 'darkness',
      ];
      if (isset($obstacles[$cell['h3_index']])) {
        $obstacle = $obstacles[$cell['h3_index']];
        $hex['objects'] = [[
          'object_id' => $obstacle['type'],
          'category' => 'obstacle',
          'label' => str_replace('_', ' ', $obstacle['type']),
          'description' => $obstacle['description'],
          'passable' => FALSE,
          'blocks_movement' => TRUE,
        ]];
        $hex['passable'] = FALSE;
      }
      $hexes[] = $hex;
    }
    $version_id = DistrictSurfaceCompiler::stableUuid($source_id . ':v1');
    $placement = [
      'placement_id' => 'ground',
      'room_id' => $source_id,
      'version_id' => $version_id,
      'origin' => ['q' => 0, 'r' => 0],
      'rotation_steps' => 0,
      'is_level_entrance' => TRUE,
    ];
    $name = $request['level_id'] === 0 ? 'Forest district' : 'Cave district';
    $aggregate = [
      'schema_version' => '1.0.0',
      'kind' => 'district',
      'dungeon_id' => $source_id,
      'name' => $name,
      'description' => $proposal['description'],
      'room_placements' => [$placement],
      'metadata' => [
        'world_id' => $request['world_id'],
        'level_id' => $request['level_id'],
        'map_context_id' => 'generated-' . $request['campaign_id'],
        'generated_campaign_id' => $request['campaign_id'],
        'h3_origin' => H3SpatialHelper::h3CellCenter($entry),
        'district_start_location' => [
          'world_id' => $request['world_id'],
          'level_id' => $request['level_id'],
          'district_id' => $request['district_h3'],
          'tactical_hex_id' => $entry,
        ],
        'theme' => $proposal['profile'],
      ],
    ];
    if ($this->elevations instanceof DistrictElevationService) {
      $this->elevations->fillDistrictElevation($aggregate);
    }
    $ground = [
      'room_id' => $source_id,
      'name' => $name,
      'description' => $proposal['description'],
      'room_type' => 'street',
      'hexes' => $hexes,
      'entry_ports' => [['port_id' => 'entry', 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0, 'is_default' => TRUE]],
      'metadata' => ['tags' => [$proposal['profile']], 'runtime_generated' => TRUE],
    ];
    $aggregate['metadata']['compiled_surface'] = DistrictSurfaceCompiler::compile($aggregate, ['ground' => $ground], $source_id);
    return [
      'request' => $request,
      'proposal' => $proposal,
      'canonical' => [
        'source' => ['dungeon_id' => $source_id, 'version_id' => $version_id],
        'version_row' => ['version_id' => $version_id, 'version' => '1.0.0'],
        'aggregate' => $aggregate,
        'entrance_placement' => $placement,
      ],
    ];
  }

}
