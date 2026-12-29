<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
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
    $stored_payload = NULL;
    if ($stored !== FALSE) {
      if ((int) $stored['campaign_id'] !== $request['campaign_id']
        || !hash_equals((string) $stored['payload_hash'], hash('sha256', (string) $stored['source_payload']))) {
        throw new \RuntimeException('forest_cave_source_integrity_invalid');
      }
      $snapshot = json_decode((string) $stored['source_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (($snapshot['request'] ?? NULL) !== $request) {
        throw new \RuntimeException('forest_cave_source_request_mismatch');
      }
      $stored_payload = (string) $stored['source_payload'];
    }
    else {
      $snapshot = $this->generate($request, $source_id);
    }
    if (($snapshot['proposal']['stairs'] ?? []) !== [] && !$this->database->inTransaction()) {
      throw new \LogicException('forest_cave_stairs_transaction_required');
    }

    $own_canon = $this->copies->campaignDistrictSurfaceCanon(
      (int) $request['campaign_id'],
      (string) $request['world_id'],
      (int) $request['level_id'],
      [(string) $request['district_h3']],
    );
    if (!isset($own_canon['districts'][$request['district_h3']])) {
      if ($stored !== FALSE
        && (($snapshot['canonicalization']['elevation_contract'] ?? NULL) !== 'district-candidate-to-canon-v1')) {
        throw new \RuntimeException('forest_cave_source_stale:' . $source_id);
      }
      $finalized = $this->finalizeElevationContract($snapshot, $request);
      $snapshot = $finalized['snapshot'];
      $this->assertMovementContract($snapshot, $finalized['boundary']);
    }

    $published = $snapshot['canonical'];
    $surface = $published['aggregate']['metadata']['compiled_surface'];
    $encoded = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if ($stored === FALSE) {
      $this->database->insert('dc_forest_cave_district_sources')->fields([
        'source_id' => $source_id,
        'campaign_id' => $request['campaign_id'],
        'source_payload' => $encoded,
        'payload_hash' => hash('sha256', $encoded),
        'created' => time(),
      ])->execute();
    }
    elseif ($stored_payload !== $encoded && !isset($own_canon['districts'][$request['district_h3']])) {
      $this->database->update('dc_forest_cave_district_sources')
        ->fields([
          'source_payload' => $encoded,
          'payload_hash' => hash('sha256', $encoded),
        ])
        ->condition('source_id', $source_id)
        ->condition('campaign_id', $request['campaign_id'])
        ->execute();
    }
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
  private function assertMovementContract(array $snapshot, array $boundary): void {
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
    $elevations = [];
    $passable = [];
    $locked = [];
    foreach ((array) ($boundary['hexes'] ?? []) as $h3 => $hex) {
      if (!is_array($hex)) {
        throw new \RuntimeException('forest_cave_canon_boundary_hex_invalid:' . $h3);
      }
      $elevations[$h3] = $hex['elevation_ft'] ?? NULL;
      $passable[$h3] = $hex['passable'] ?? NULL;
      $locked[$h3] = $hex['locked'] ?? FALSE;
    }
    $validator = $this->validator ?? new DistrictCompileValidationService();
    $receipt = $validator->validate($aggregate, $rooms, [
      'neighbor_r14_elevations' => $elevations,
      'neighbor_r14_passable' => $passable,
      'neighbor_r14_locked' => $locked,
    ]);
    if (empty($receipt['valid'])) {
      $codes = array_values(array_unique(array_map(
        static fn(array $blocker): string => (string) ($blocker['code'] ?? 'district_compile_invalid'),
        (array) ($receipt['blockers'] ?? []),
      )));
      throw new \RuntimeException('forest_cave_district_contract_failed:' . implode(',', $codes));
    }
  }

  private function sourceId(array $request): string {
    return 'fc-' . substr(hash('sha256', json_encode([
      $request['campaign_id'], $request['world_id'], $request['level_id'], $request['district_h3'],
    ], JSON_THROW_ON_ERROR)), 0, 60);
  }

  /**
   * Reconcile the generated candidate to committed adjacent campaign canon.
   *
   * @return array{snapshot:array<string,mixed>,boundary:array<string,mixed>}
   */
  private function finalizeElevationContract(array $snapshot, array $request): array {
    $aggregate = $snapshot['canonical']['aggregate'] ?? NULL;
    $ground = $snapshot['ground'] ?? NULL;
    $surface_before = $aggregate['metadata']['compiled_surface'] ?? NULL;
    if (!is_array($aggregate) || !is_array($ground) || !is_array($surface_before)) {
      throw new \RuntimeException('forest_cave_candidate_surface_missing');
    }
    $contract_hash = $snapshot['canonicalization']['candidate_hash_after'] ?? NULL;
    if (is_string($contract_hash) && $contract_hash !== '') {
      $stored_recompile = DistrictSurfaceCompiler::compile(
        $aggregate,
        ['ground' => $ground],
        $this->sourceId($request),
      );
      $actual_hash = hash('sha256', json_encode(
        $stored_recompile,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
      ));
      if (!hash_equals($contract_hash, $actual_hash)) {
        throw new \RuntimeException('forest_cave_source_stale:' . $this->sourceId($request));
      }
    }
    $boundary = $this->adjacentCanonSurface($request);
    $candidate_hexes = [];
    $locked_cells = $this->lockedElevationCells($aggregate);
    foreach ((array) ($surface_before['hexes'] ?? []) as $hex) {
      if (!is_array($hex)) {
        throw new \RuntimeException('forest_cave_candidate_hex_invalid');
      }
      $h3 = strtolower(trim((string) ($hex['h3_index_res14'] ?? '')));
      if ($h3 === '' || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)
        || !is_int($hex['elevation_ft'] ?? NULL)) {
        throw new \RuntimeException('forest_cave_candidate_hex_invalid');
      }
      $candidate_hexes[$h3] = $hex + [
        'passable' => DistrictCompileValidationService::hexIsPassable($hex),
        'locked' => strtolower((string) ($hex['terrain_type'] ?? '')) === 'stairs'
          || isset($locked_cells[$hex['q'] . ':' . $hex['r']]),
        'lock_kind' => strtolower((string) ($hex['terrain_type'] ?? '')) === 'stairs'
          ? 'stairs'
          : (isset($locked_cells[$hex['q'] . ':' . $hex['r']]) ? 'authored_override' : NULL),
      ];
    }
    $plan = (new DistrictElevationEdgeReconciler())->reconcileCandidateToCanon(
      (string) $request['district_h3'],
      $candidate_hexes,
      (array) ($boundary['hexes'] ?? []),
    );
    if (($plan['conflicts'] ?? []) !== []) {
      $first = $plan['conflicts'][0];
      throw new \RuntimeException(
        'forest_cave_elevation_reconcile_conflict:'
        . (string) ($first['code'] ?? 'unknown')
        . ':' . (string) ($first['candidate_h3'] ?? ''),
      );
    }

    $surface_after = $surface_before;
    if (($plan['changes'] ?? []) !== []) {
      $profile = is_array($aggregate['metadata']['district_elevation_profile'] ?? NULL)
        ? $aggregate['metadata']['district_elevation_profile']
        : [
            'schema_version' => 'district-elevation-profile-v1',
            'units' => 'meters_and_feet',
            'source' => 'candidate_canon_reconciliation',
          ];
      $profile_values = is_array($profile['r14_elevations'] ?? NULL)
        ? $profile['r14_elevations']
        : [];
      foreach ((array) $plan['changes'] as $h3 => $change) {
        $candidate_hex = $candidate_hexes[$h3] ?? NULL;
        if (!is_array($candidate_hex)
          || !is_int($change['q'] ?? NULL)
          || !is_int($change['r'] ?? NULL)
          || $candidate_hex['q'] !== $change['q']
          || $candidate_hex['r'] !== $change['r']
          || !is_int($change['to_ft'] ?? NULL)
          || $change['to_ft'] % 5 !== 0) {
          throw new \RuntimeException('forest_cave_elevation_reconcile_plan_invalid:' . $h3);
        }
        $profile_values[$change['q'] . ':' . $change['r']] = $change['to_ft'];
      }
      $profile['r14_elevations'] = $profile_values;
      $aggregate['metadata']['district_elevation_profile'] = $profile;
      $surface_after = DistrictSurfaceCompiler::compile(
        $aggregate,
        ['ground' => $ground],
        $this->sourceId($request),
      );
      $aggregate['metadata']['compiled_surface'] = $surface_after;
    }
    $snapshot['canonical']['aggregate'] = $aggregate;
    $snapshot['canonicalization'] = [
      'elevation_contract' => 'district-candidate-to-canon-v1',
      'candidate_r10' => $request['district_h3'],
      'canon_districts' => array_values(array_keys((array) ($boundary['districts'] ?? []))),
      'candidate_hash_before' => hash('sha256', json_encode(
        $surface_before,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
      )),
      'candidate_hash_after' => hash('sha256', json_encode(
        $surface_after,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
      )),
      'plan' => $plan,
    ];
    return ['snapshot' => $snapshot, 'boundary' => $boundary];
  }

  /**
   * Read committed adjacent canon for the requested campaign/world/level.
   */
  private function adjacentCanonSurface(array $request): array {
    $ring = H3SpatialHelper::h3GridDisk((string) $request['district_h3'], 1);
    return $this->copies->campaignDistrictSurfaceCanon(
      (int) $request['campaign_id'],
      (string) $request['world_id'],
      (int) $request['level_id'],
      array_values(array_slice($ring, 1)),
    );
  }

  /**
   * @return array<string,true>
   */
  private function lockedElevationCells(array $aggregate): array {
    $result = [];
    $overrides = $aggregate['metadata']['district_hex_overrides'] ?? NULL;
    if (!is_array($overrides)) {
      return $result;
    }
    foreach ($overrides as $placement_overrides) {
      if (!is_array($placement_overrides)) {
        continue;
      }
      foreach ($placement_overrides as $key => $override) {
        if (is_array($override) && array_key_exists('elevation_ft', $override)) {
          $result[(string) $key] = TRUE;
        }
      }
    }
    return $result;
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
    $vertical_transitions = [];
    $pairs = ['down' => $request['level_id']];
    if ($request['level_id'] < PHP_INT_MAX) {
      $pairs['up'] = $request['level_id'] + 1;
    }
    foreach ($pairs as $direction => $upper_level) {
      $paired_below = ($request['vertical_rule'] ?? ForestCaveDistrictQueue::VERTICAL_RULE_PLANNER)
        === ForestCaveDistrictQueue::VERTICAL_RULE_PAIRED_BELOW
        && $upper_level === 0;
      $opening_profile = DistrictProfileRegistry::profileForLevel($upper_level);
      if (
        !$paired_below
        && !ForestCaveDistrictPlanner::proposesDownward(
          (string) $request['campaign_id'],
          $request['world_id'],
          $request['district_h3'],
          $upper_level,
          $opening_profile,
        )
      ) {
        continue;
      }
      $sign = abs($upper_level % 2) === 0 ? 1 : -1;
      $path_length = ForestCaveDistrictPlanner::transitionPathLength(
        (string) $request['campaign_id'],
        $request['world_id'],
        $request['district_h3'],
        $upper_level,
        $opening_profile,
      );
      $path = [];
      for ($i = 1; $i <= $path_length; $i++) {
        $cell = H3SpatialHelper::h3CellAtOffset($entry, $sign * $i, 0);
        if (!isset($footprint_set[$cell])) {
          throw new \RuntimeException('forest_cave_vertical_path_outside_district');
        }
        $path[] = $cell;
      }
      $stairs[$direction] = $path;
      $upper = $direction === 'down';
      $elevation_profile = DistrictTransitionRules::elevationProfileForLength($upper, $path_length);
      $vertical_transitions[] = [
        'transition_id' => 'generated-' . substr(hash('sha256', json_encode([
          $request['campaign_id'],
          $request['world_id'],
          $request['district_h3'],
          $upper_level,
          $opening_profile,
        ], JSON_THROW_ON_ERROR)), 0, 32),
        'kind' => 'elevation_transition',
        'direction' => $direction,
        'upper' => $upper,
        'from_level_id' => $request['level_id'],
        'to_level_id' => $direction === 'down' ? $request['level_id'] - 1 : $request['level_id'] + 1,
        'profile_id' => $opening_profile,
        'path_h3' => $path,
        'path_length' => $path_length,
        'transfer_h3' => $path[$path_length - 1],
        'elevations_ft' => $elevation_profile,
        'allowed_movement_modes' => ['land', 'climb'],
      ];
      $transition_cells = array_values(array_unique([...$transition_cells, ...$path]));
    }
    $proposal = ForestCaveDistrictPlanner::plan($footprint, $entry, $transition_cells, $seed, $request['level_id']);
    $proposal['stairs'] = $stairs;
    $proposal['vertical_transitions'] = $vertical_transitions;
    $elevations = [];
    $elevation_overrides = [];
    foreach ($vertical_transitions as $transition) {
      foreach ($transition['path_h3'] as $index => $cell) {
        $elevation = (int) $transition['elevations_ft'][$index];
        $elevations[$cell] = $elevation;
        $offset = H3SpatialHelper::h3CellOffset($entry, $cell);
        $elevation_overrides[$offset['q'] . ':' . $offset['r']] = [
          'elevation_ft' => $elevation,
          'vertical_transition_id' => $transition['transition_id'],
          'vertical_transition_index' => $index,
          'vertical_transition_role' => $index === count($transition['path_h3']) - 1 ? 'transfer' : 'path',
        ];
      }
    }
    $obstacles = array_column($proposal['obstacles'], NULL, 'h3_index');
    $hexes = [];
    foreach ($proposal['cells'] as $cell) {
      $hex = H3SpatialHelper::h3CellOffset($entry, $cell['h3_index']) + [
        'terrain_type' => $cell['terrain_type'],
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
        'district_hex_overrides' => ['' => $elevation_overrides],
        'vertical_transitions' => $vertical_transitions,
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
      'ground' => $ground,
      'canonical' => [
        'source' => ['dungeon_id' => $source_id, 'version_id' => $version_id],
        'version_row' => ['version_id' => $version_id, 'version' => '1.0.0'],
        'aggregate' => $aggregate,
        'entrance_placement' => $placement,
      ],
    ];
  }

}
