<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\PublishedDistrictCopyService;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Materializes private generated canonical districts through the copy owner.
 */
final class ForestCaveDistrictProvisioner implements ForestCaveDistrictProvisionerInterface {

  public function __construct(
    private readonly Connection $database,
    private readonly PublishedDistrictCopyService $copies,
    private readonly ?ForestCavePopulationInterface $population = NULL,
    private readonly ?ConnectorDefinitionService $connectors = NULL,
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
      if (!ForestCaveDistrictPlanner::proposesDownward((string) $request['campaign_id'], $request['world_id'], $request['district_h3'], $upper_level)) {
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
        'theme' => $proposal['profile'],
      ],
    ];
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
