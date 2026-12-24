<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\dungeoncrawler_content\Geometry\DistrictLevelTransition;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Inspects and synchronizes stair transitions between vertically stacked districts.
 */
final class VerticalDistrictOverlapService {

  const SCHEMA_VERSION = 'vertical-district-overlap-v1';
  const PATH_LENGTH = 5;
  const STEP_ELEVATION_FT = 5;
  const MAX_BLOCKER_ROWS = 100;
  const MAX_CANDIDATE_PATHS = 64;
  const MAX_PATH_STEPS = 50000;

  public function __construct(
    private readonly CanonicalRoomBuildService $rooms,
    private readonly ConnectorDefinitionService $connectors,
    private readonly UuidInterface $uuid,
  ) {}

  /**
   * Builds a read-only overlap report and transition preview.
   */
  public function inspect(DungeonEditorGmToolContext $context, array $arguments): array {
    $analysis = $this->analyze($context, $arguments);
    $preview = $analysis['preview'];

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'selected_path' => $preview['selected_path'] ?? NULL,
      'preview_hash' => $preview['preview_hash'] ?? NULL,
      'upper_role' => $analysis['upper_role'],
      'current_revision' => $analysis['current_revision'],
      'other_revision' => $analysis['other_revision'],
      'connector_publishable' => $preview['connector_publishable'] ?? FALSE,
      'connector_errors' => $preview['connector_errors'] ?? [],
      'connector_previews' => $preview['connector_previews'] ?? [],
      'connector_ids' => $preview['connector_ids'] ?? [],
      'workflow' => $preview['workflow'] ?? $this->workflowNoPath(),
      'next_step' => $preview['next_step'] ?? 'Shape the primary district ground until at least one clear five-cell overlapping path exists in both vertically stacked districts.',
      'world_id' => $analysis['world_id'],
      'district_cell_r10' => $analysis['district_cell_r10'],
      'current' => $analysis['current_summary'],
      'other' => $analysis['other_summary'],
      'overlap_cell_count' => $analysis['overlap_cell_count'],
      'clear_overlap_cell_count' => $analysis['clear_overlap_cell_count'],
      'blocked_overlap_cell_count' => $analysis['blocked_overlap_cell_count'],
      'overlap_h3_cells' => $analysis['overlap_h3_cells'],
      'clear_overlap_h3_cells' => $analysis['clear_overlap_h3_cells'],
      'blockers' => $analysis['blockers'],
      'blockers_truncated' => $analysis['blockers_truncated'],
      'existing_transitions' => $analysis['existing_transitions'],
      'existing_connectors' => $analysis['existing_connectors'],
      'existing_connector_ids' => array_keys($analysis['existing_connector_ids']),
      'candidate_paths' => $analysis['candidate_paths'],
      'recommended_path' => $analysis['recommended_path'],
    ];
  }

  /**
   * Applies the confirmed vertical transition changes and connectors.
   */
  public function sync(DungeonEditorGmToolContext $context, array $arguments): array {
    if (($arguments['confirmed'] ?? FALSE) !== TRUE) {
      throw new \DomainException('vertical_sync_confirmation_required');
    }

    $preview_hash = $arguments['preview_hash'] ?? NULL;
    if (!is_string($preview_hash) || trim($preview_hash) === '') {
      throw new \DomainException('vertical_sync_preview_hash_required');
    }
    $preview_hash = trim($preview_hash);

    $current_revision_arg = $this->revisionArgument($arguments, 'current_revision');
    $other_revision_arg = $this->revisionArgument($arguments, 'other_revision');

    $analysis = $this->analyze($context, $arguments);
    if ($current_revision_arg !== $analysis['current_revision']
      || $other_revision_arg !== $analysis['other_revision']) {
      throw new \DomainException('vertical_sync_revision_stale');
    }

    $preview = $analysis['preview'];
    if ($preview === NULL) {
      throw new \DomainException('vertical_sync_preview_hash_mismatch');
    }

    if (!$preview['connector_publishable']) {
      $reason = $preview['connector_errors'] === []
        ? 'connector_endpoint_ineligible'
        : implode('; ', $preview['connector_errors']);
      throw new \DomainException('vertical_sync_connector_endpoint_ineligible:' . $reason);
    }

    if (!hash_equals((string) $preview['preview_hash'], $preview_hash)) {
      throw new \DomainException('vertical_sync_preview_hash_mismatch');
    }

    $existing_connectors = (array) ($analysis['existing_connectors_by_id'] ?? []);
    $pair_rows = $this->transitionPairConnectors($analysis, $existing_connectors);
    $stale_connector_ids = $this->staleTransitionConnectorIds($pair_rows, $preview['connector_payloads']);
    $connectors_canonical = $stale_connector_ids === []
      && count($pair_rows) === count($preview['connector_payloads'])
      && $this->hasCanonicalTransitionConnectors($pair_rows, $preview['connector_payloads']);

    if (!$analysis['upper_changed'] && !$analysis['lower_changed'] && $connectors_canonical) {
      return [
        'schema_version' => self::SCHEMA_VERSION,
        'state' => 'vertical_district_sync_unchanged',
        'h3_cells' => $preview['selected_path']['h3_cells'],
        'other_h3_cells' => $preview['selected_path']['other_h3_cells'],
        'upper' => $this->unchangedProfileResult($analysis['upper_layer']),
        'lower' => $this->unchangedProfileResult($analysis['lower_layer']),
        'connector_ids' => $preview['connector_ids'],
        'next_step' => 'No changes required; vertical district transitions are already synchronized.',
        'preview_hash' => $preview['preview_hash'],
      ];
    }

    $upper_layer = $analysis['upper_layer'];
    $lower_layer = $analysis['lower_layer'];
    $upper_profile = $preview['upper_profile'];
    $lower_profile = $preview['lower_profile'];

    if ($upper_layer['ground_mode'] === 'room' && $lower_layer['ground_mode'] === 'room'
      && ($analysis['upper_changed'] || $analysis['lower_changed'])) {
      $built = $this->rooms->createPairedSlopeSets(
        $upper_layer['room_id'],
        $upper_profile,
        $lower_layer['room_id'],
        $lower_profile,
        'Paired five-foot stairs between adjacent world levels.'
      );
      $upper_result = $this->repinPlan($upper_layer, $built['upper']);
      $upper_result['applied_command_plan'] = $this->applyRepinPlan($upper_layer, $upper_result);
      $lower_result = $this->repinPlan($lower_layer, $built['lower']);
      $lower_result['applied_command_plan'] = $this->applyRepinPlan($lower_layer, $lower_result);
    }
    else {
      $upper_result = $this->applyLayerProfile($upper_layer, $upper_profile, $analysis['upper_changed']);
      $lower_result = $this->applyLayerProfile($lower_layer, $lower_profile, $analysis['lower_changed']);
    }

    $context->invalidate();
    $other_context = $analysis['other_context'];
    $other_context->invalidate();

    foreach ($stale_connector_ids as $stale_connector_id) {
      $this->connectors->deleteCanonicalConnector($stale_connector_id);
    }
    $saved_connector_ids = $this->connectors->saveCanonicalConnectors($preview['connector_payloads']);
    $connector_ids = is_array($saved_connector_ids) && $saved_connector_ids !== []
      ? array_values($saved_connector_ids)
      : $preview['connector_ids'];

    return [
      'schema_version' => self::SCHEMA_VERSION,
      'state' => 'vertical_district_transitions_synced',
      'h3_cells' => $preview['selected_path']['h3_cells'],
      'other_h3_cells' => $preview['selected_path']['other_h3_cells'],
      'upper' => $upper_result,
      'lower' => $lower_result,
      'connector_ids' => $connector_ids,
      'next_step' => 'Validate both district drafts and their paired vertical level transition.',
      'preview_hash' => $preview['preview_hash'],
    ];
  }

  /**
   * Validates drafts, builds overlap layers, and optionally previews a path.
   */
  private function analyze(DungeonEditorGmToolContext $context, array $arguments): array {
    $other_draft_id = EditorGmToolContext::requireString($arguments, 'other_district_draft_id');
    if ($context->draftId === $other_draft_id) {
      throw new \InvalidArgumentException('vertical_overlap_district_drafts_required');
    }
    $other_context = new DungeonEditorGmToolContext(
      $other_draft_id,
      $context->validationProfile,
      $context->dungeonEditor,
      $context->definitions
    );

    $current_draft = $context->draft();
    $other_draft = $other_context->draft();
    $current_dungeon = $context->dungeon();
    $other_dungeon = $other_context->dungeon();

    if (($current_dungeon['kind'] ?? '') !== 'district' || ($other_dungeon['kind'] ?? '') !== 'district') {
      throw new \DomainException('vertical_overlap_district_identity_invalid');
    }
    $world_id = (string) ($current_dungeon['metadata']['world_id'] ?? '');
    $other_world_id = (string) ($other_dungeon['metadata']['world_id'] ?? '');
    if ($world_id === '' || $world_id !== $other_world_id) {
      throw new \DomainException('vertical_overlap_world_mismatch');
    }
    $current_level = $current_dungeon['metadata']['level_id'] ?? NULL;
    $other_level = $other_dungeon['metadata']['level_id'] ?? NULL;
    if (!is_int($current_level) || !is_int($other_level)) {
      throw new \DomainException('vertical_overlap_level_id_missing');
    }
    if (abs($current_level - $other_level) !== 1) {
      throw new \DomainException('vertical_overlap_levels_not_adjacent');
    }

    [$current_base_anchor, $current_district_cell] = $this->originAnchor($current_dungeon);
    [$other_base_anchor, $other_district_cell] = $this->originAnchor($other_dungeon);
    if ($current_district_cell !== $other_district_cell) {
      throw new \DomainException('vertical_overlap_district_cell_mismatch');
    }
    $district_cell = $current_district_cell;

    $current_layer = $this->prepareLayer(
      $context,
      $current_dungeon,
      $current_base_anchor,
      $district_cell,
      $arguments,
      'current',
      'current_ground_placement_id',
      'primary_shape_first'
    );
    $other_layer = $this->prepareLayer(
      $other_context,
      $other_dungeon,
      $other_base_anchor,
      $district_cell,
      $arguments,
      'other',
      'other_ground_placement_id',
      'target_connect_second'
    );

    $overlap = [];
    $overlap_cells = [];
    $clear_overlap = [];
    $blockers = [];
    $blocked_count = 0;
    foreach ($current_layer['cells'] as $h3 => $current_cell) {
      if (!isset($other_layer['cells'][$h3])) {
        continue;
      }
      $other_cell = $other_layer['cells'][$h3];
      $overlap[$h3] = TRUE;
      $overlap_cells[] = $h3;
      $reasons = [];
      if ($current_cell['blocked']) {
        $reasons[] = 'current:' . (string) $current_cell['blocked_reason'];
      }
      if ($other_cell['blocked']) {
        $reasons[] = 'other:' . (string) $other_cell['blocked_reason'];
      }
      if ($reasons === []) {
        $clear_overlap[$h3] = TRUE;
      }
      else {
        $blocked_count++;
        $blockers[] = [
          'h3_index_r14' => $h3,
          'reason' => implode('|', $reasons),
        ];
      }
    }
    sort($overlap_cells);
    $clear_cells = array_keys($clear_overlap);
    sort($clear_cells);
    usort($blockers, static fn(array $a, array $b): int => strcmp($a['h3_index_r14'], $b['h3_index_r14']));
    $blockers_truncated = count($blockers) > self::MAX_BLOCKER_ROWS;
    if ($blockers_truncated) {
      $blockers = array_slice($blockers, 0, self::MAX_BLOCKER_ROWS);
    }

    $candidate_paths = $this->candidatePaths($clear_overlap);
    $recommended_path = $this->recommendedPath($candidate_paths, $clear_cells);

    $existing_transitions = [];
    foreach (['current' => $current_layer, 'other' => $other_layer] as $side => $layer) {
      foreach ($layer['transition_map'] as $h3 => $transition) {
        $existing_transitions[] = ['side' => $side] + $transition;
      }
    }

    $existing_connectors = [];
    $existing_connector_ids = [];
    $current_dungeon_id = (string) ($current_dungeon['dungeon_id'] ?? '');
    $other_dungeon_id = (string) ($other_dungeon['dungeon_id'] ?? '');
    foreach (array_unique([$current_dungeon_id, $other_dungeon_id]) as $dungeon_id) {
      if ($dungeon_id === '') {
        continue;
      }
      foreach ((array) $this->connectors->loadCanonicalConnectorsForDungeon($dungeon_id) as $key => $connector) {
        if (!is_array($connector)) {
          continue;
        }
        $connection_id = (string) ($connector['connection_id'] ?? $key);
        if ($connection_id === '') {
          continue;
        }
        $existing_connectors[$connection_id] = $connector;
        $existing_connector_ids[$connection_id] = TRUE;
      }
    }

    $current_revision = (int) ($current_draft['revision'] ?? 0);
    $other_revision = (int) ($other_draft['revision'] ?? 0);
    $analysis = [
      'world_id' => $world_id,
      'district_cell_r10' => $district_cell,
      'current_revision' => $current_revision,
      'other_revision' => $other_revision,
      'other_context' => $other_context,
      'current_layer' => $current_layer,
      'other_layer' => $other_layer,
      'current_summary' => $this->layerSummary($context, $current_layer, $current_revision),
      'other_summary' => $this->layerSummary($other_context, $other_layer, $other_revision),
      'overlap_cell_count' => count($overlap_cells),
      'clear_overlap_cell_count' => count($clear_cells),
      'blocked_overlap_cell_count' => $blocked_count,
      'overlap_h3_cells' => $overlap_cells,
      'clear_overlap_h3_cells' => $clear_cells,
      'blockers' => $blockers,
      'blockers_truncated' => $blockers_truncated,
      'existing_transitions' => $existing_transitions,
      'existing_connectors' => array_values($existing_connectors),
      'existing_connectors_by_id' => $existing_connectors,
      'existing_connector_ids' => $existing_connector_ids,
      'candidate_paths' => $candidate_paths,
      'recommended_path' => $recommended_path,
      'preview' => NULL,
      'upper_role' => NULL,
      'upper_layer' => NULL,
      'lower_layer' => NULL,
      'upper_changed' => FALSE,
      'lower_changed' => FALSE,
    ];

    [$current_path, $other_path] = $this->selectPaths($arguments, $recommended_path, $district_cell, $current_layer, $other_layer);
    if ($current_path === NULL) {
      return $analysis;
    }

    $upper_role = $current_level > $other_level ? 'current' : 'other';
    $upper_layer = $upper_role === 'current' ? $current_layer : $other_layer;
    $lower_layer = $upper_role === 'current' ? $other_layer : $current_layer;
    $upper_h3 = $upper_role === 'current' ? $current_path : $other_path;
    $lower_h3 = $upper_role === 'current' ? $other_path : $current_path;

    $upper_local = [];
    foreach ($upper_h3 as $cell) {
      $local = $upper_layer['cells'][$cell]['local_hex'];
      $upper_local[] = ['q' => (int) $local['q'], 'r' => (int) $local['r']];
    }
    $lower_local = [];
    foreach ($lower_h3 as $cell) {
      $local = $lower_layer['cells'][$cell]['local_hex'];
      $lower_local[] = ['q' => (int) $local['q'], 'r' => (int) $local['r']];
    }

    $upper_profile = $this->profile($upper_local, 0, -self::STEP_ELEVATION_FT);
    $lower_profile = $this->profile($lower_local, 20, -self::STEP_ELEVATION_FT);
    $upper_changed = $this->profileNeedsChanges($upper_layer, $upper_profile, 'upper');
    $lower_changed = $this->profileNeedsChanges($lower_layer, $lower_profile, 'lower');

    $connector_payloads = [
      $this->transitionConnector($world_id, $upper_layer, $upper_layer['cells'][$upper_h3[2]], $lower_layer, $lower_layer['cells'][$lower_h3[2]]),
      $this->transitionConnector($world_id, $lower_layer, $lower_layer['cells'][$lower_h3[2]], $upper_layer, $upper_layer['cells'][$upper_h3[2]]),
    ];
    $connector_errors = [];
    foreach ($connector_payloads as $payload) {
      try {
        $this->connectors->assertInterDistrictH3Adjacency($payload);
      }
      catch (\Throwable $exception) {
        $connector_errors[] = $exception->getMessage();
      }
    }
    $connector_ids = array_map(static fn(array $payload): string => (string) $payload['connection_id'], $connector_payloads);
    $connector_publishable = $connector_errors === [];

    $hash_payload = [
      'schema_version' => self::SCHEMA_VERSION,
      'world_id' => $world_id,
      'district_cell_r10' => $district_cell,
      'current' => [
        'draft_id' => (string) $context->draftId,
        'dungeon_id' => $current_layer['dungeon_id'],
        'level_id' => $current_layer['level_id'],
        'revision' => $current_revision,
        'mode' => $current_layer['ground_mode'],
        'ground_placement_id' => $current_layer['ground_placement_id'],
        'anchor_h3_r14' => $current_layer['anchor_h3_r14'],
      ],
      'other' => [
        'draft_id' => $other_draft_id,
        'dungeon_id' => $other_layer['dungeon_id'],
        'level_id' => $other_layer['level_id'],
        'revision' => $other_revision,
        'mode' => $other_layer['ground_mode'],
        'ground_placement_id' => $other_layer['ground_placement_id'],
        'anchor_h3_r14' => $other_layer['anchor_h3_r14'],
      ],
      'h3_cells' => $current_path,
      'other_h3_cells' => $other_path,
      'upper_role' => $upper_role,
      'upper_profile' => $upper_profile,
      'lower_profile' => $lower_profile,
      'connector_ids' => $connector_ids,
    ];
    $preview_hash = hash('sha256', (string) json_encode($hash_payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    $workflow = [
      'steps' => [
        'Shape the primary district ground first; the target district ground must overlap the same clear hexes.',
        'Review the overlapping clear hexes, selected five-cell path, and reciprocal one-way stair preview with the author.',
        'Only after explicit author confirmation, call sync_vertical_district_transitions with both revisions, the preview_hash, and confirmed=true.',
      ],
      'requires_confirmation' => TRUE,
    ];
    $next_step = $connector_publishable
      ? 'Present the overlap, selected five-cell path, and reciprocal one-way stair preview to the author; call sync_vertical_district_transitions only after explicit confirmation.'
      : 'Resolve connector endpoint blockers before requesting confirmation: ' . implode('; ', $connector_errors);

    $analysis['upper_role'] = $upper_role;
    $analysis['upper_layer'] = $upper_layer;
    $analysis['lower_layer'] = $lower_layer;
    $analysis['upper_changed'] = $upper_changed;
    $analysis['lower_changed'] = $lower_changed;
    $analysis['preview'] = [
      'selected_path' => [
        'h3_cells' => $current_path,
        'other_h3_cells' => $other_path,
        'explicit' => array_key_exists('h3_cells', $arguments) && $arguments['h3_cells'] !== NULL,
        'upper_level_id' => $upper_layer['level_id'],
        'lower_level_id' => $lower_layer['level_id'],
        'upper_profile' => $upper_profile,
        'lower_profile' => $lower_profile,
        'step_elevation_ft' => self::STEP_ELEVATION_FT,
      ],
      'preview_hash' => $preview_hash,
      'current_revision' => $current_revision,
      'other_revision' => $other_revision,
      'connector_publishable' => $connector_publishable,
      'connector_errors' => $connector_errors,
      'connector_ids' => $connector_ids,
      'connector_payloads' => $connector_payloads,
      'connector_previews' => $connector_payloads,
      'upper_role' => $upper_role,
      'upper_profile' => $upper_profile,
      'lower_profile' => $lower_profile,
      'workflow' => $workflow,
      'next_step' => $next_step,
    ];

    return $analysis;
  }

  private function workflowNoPath(): array {
    return [
      'steps' => [
        'Shape the primary district ground where the vertical transition will land.',
        'Make sure the target district has at least five overlapping clear hexes along a contiguous path.',
        'Call inspect_vertical_district_overlap again to preview the path and preview_hash.',
      ],
      'requires_confirmation' => TRUE,
    ];
  }

  /**
   * Returns the district base anchor and its R10 parent cell.
   */
  private function originAnchor(array $dungeon): array {
    $origin = H3SpatialHelper::districtOrigin($dungeon);
    if ($origin === NULL) {
      throw new \DomainException('vertical_overlap_district_origin_missing');
    }
    try {
      $anchor = strtolower(trim(H3SpatialHelper::latLngToH3Index(
        (float) $origin['latitude'],
        (float) $origin['longitude'],
        H3SpatialHelper::TACTICAL_RESOLUTION
      )));
      $parent = strtolower(trim(H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION)));
    }
    catch (\Throwable) {
      throw new \DomainException('vertical_overlap_district_identity_invalid');
    }
    return [$anchor, $parent];
  }

  /**
   * Builds either the base-ground layer or a street-room ground layer.
   */
  private function prepareLayer(
    DungeonEditorGmToolContext $context,
    array $dungeon,
    string $base_anchor,
    string $district_cell,
    array $arguments,
    string $side,
    string $placement_argument,
    string $role
  ): array {
    $model = $context->model();
    $placement_id = NULL;
    if (array_key_exists($placement_argument, $arguments) && $arguments[$placement_argument] !== NULL) {
      if (!is_string($arguments[$placement_argument])) {
        throw new \DomainException('vertical_overlap_ground_placement_invalid');
      }
      $trimmed = trim($arguments[$placement_argument]);
      if ($trimmed !== '') {
        $placement_id = $trimmed;
      }
    }

    $placement = NULL;
    if ($placement_id !== NULL) {
      try {
        $placement = DungeonPlanSteps::placement($model, $placement_id);
      }
      catch (\OutOfBoundsException) {
        throw new \DomainException('vertical_overlap_ground_unresolved:' . $placement_id);
      }
      if (empty($placement['resolved'])) {
        throw new \DomainException('vertical_overlap_ground_unresolved:' . $placement_id);
      }
    }
    else {
      $street_placements = [];
      foreach ((array) ($model['placements'] ?? []) as $candidate) {
        if (!is_array($candidate)) {
          continue;
        }
        $version_id = $candidate['version_id'] ?? NULL;
        if (!is_string($version_id) || $version_id === '') {
          continue;
        }
        try {
          $candidate_room = $context->roomVersion($version_id);
        }
        catch (\Throwable) {
          continue;
        }
        if (($candidate_room['room_type'] ?? '') === 'street') {
          $street_placements[] = $candidate;
        }
      }
      if (count($street_placements) > 1) {
        throw new \DomainException('vertical_overlap_ground_ambiguous');
      }
      if (count($street_placements) === 1) {
        $placement = $street_placements[0];
        $placement_id = (string) ($placement['placement_id'] ?? '');
        if ($placement_id === '' || empty($placement['resolved'])) {
          throw new \DomainException('vertical_overlap_ground_unresolved:' . $placement_id);
        }
      }
    }

    if ($placement !== NULL) {
      $layer = $this->prepareRoomLayer($context, $dungeon, $placement, $district_cell, $role);
    }
    else {
      $layer = $this->prepareBaseLayer($context, $dungeon, $base_anchor, $district_cell, $role);
    }
    $layer['transition_map'] = $this->collectTransitions($context, $dungeon, $base_anchor, $layer);
    $transition_cells = array_keys($layer['transition_map']);
    sort($transition_cells);
    $layer['transition_h3_cells'] = $transition_cells;
    return $layer;
  }

  private function prepareBaseLayer(
    DungeonEditorGmToolContext $context,
    array $dungeon,
    string $base_anchor,
    string $district_cell,
    string $role
  ): array {
    $model = $context->model();
    $overrides = $dungeon['metadata']['district_hex_overrides'][''] ?? [];
    if (!is_array($overrides)) {
      $overrides = [];
    }
    $cells = [];
    try {
      $tactical_cells = H3SpatialHelper::districtTacticalCells($base_anchor);
    }
    catch (\Throwable) {
      throw new \DomainException('vertical_overlap_district_identity_invalid');
    }
    foreach ($tactical_cells as $raw_cell) {
      $h3 = strtolower(trim((string) $raw_cell));
      try {
        $offset = H3SpatialHelper::h3CellOffset($base_anchor, $h3);
      }
      catch (\Throwable) {
        continue;
      }
      $local = ['q' => (int) $offset['q'], 'r' => (int) $offset['r']];
      $key = $local['q'] . ':' . $local['r'];
      $override = is_array($overrides[$key] ?? NULL) ? $overrides[$key] : [];
      $terrain = (string) ($override['terrain_type'] ?? 'wall');
      $elevation = is_int($override['elevation_ft'] ?? NULL)
        ? $override['elevation_ft']
        : (int) ($override['elevation_ft'] ?? 0);
      $blocked = in_array($terrain, MovementResolverService::IMPASSABLE_TERRAIN_TYPES, TRUE);
      $cells[$h3] = [
        'h3_index_r14' => $h3,
        'local_hex' => $local,
        'level_hex' => $local,
        'terrain_type' => $terrain,
        'elevation_ft' => $elevation,
        'blocked' => $blocked,
        'blocked_reason' => $blocked ? 'blocked_terrain:' . $terrain : NULL,
      ];
    }
    ksort($cells);
    $clear = [];
    foreach ($cells as $h3 => $cell) {
      if (!$cell['blocked']) {
        $clear[] = $h3;
      }
    }
    sort($clear);
    return [
      'context' => $context,
      'role' => $role,
      'ground_mode' => 'base',
      'dungeon_id' => (string) ($dungeon['dungeon_id'] ?? ''),
      'level_id' => (int) ($dungeon['metadata']['level_id'] ?? 0),
      'room_id' => (string) ($dungeon['dungeon_id'] ?? ''),
      'ground_placement_id' => '',
      'version_id' => '',
      'placement' => NULL,
      'room' => NULL,
      'anchor_h3_r14' => $base_anchor,
      'cells' => $cells,
      'clear_h3_cells' => $clear,
    ];
  }

  private function prepareRoomLayer(
    DungeonEditorGmToolContext $context,
    array $dungeon,
    array $placement,
    string $district_cell,
    string $role
  ): array {
    $placement_id = (string) ($placement['placement_id'] ?? '');
    if ($placement_id === '') {
      throw new \DomainException('vertical_overlap_ground_placement_invalid');
    }
    try {
      $room = $context->roomVersion((string) ($placement['version_id'] ?? ''));
    }
    catch (\Throwable) {
      throw new \DomainException('vertical_overlap_ground_unresolved:' . $placement_id);
    }
    $anchor = $room['metadata']['district_footprint_anchor'] ?? NULL;
    if (!is_string($anchor) || trim($anchor) === '') {
      throw new \DomainException('vertical_overlap_ground_anchor_invalid:' . $placement_id);
    }
    $anchor = strtolower(trim($anchor));
    $resolution = NULL;
    try {
      $resolution = H3SpatialHelper::h3CellResolution($anchor);
    }
    catch (\Throwable) {
    }
    if ($resolution !== H3SpatialHelper::TACTICAL_RESOLUTION) {
      throw new \DomainException('vertical_overlap_ground_anchor_invalid:' . $placement_id);
    }
    $parent = strtolower(trim(H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION)));
    if ($parent !== $district_cell) {
      throw new \DomainException('vertical_overlap_ground_district_cell_mismatch:' . $placement_id);
    }

    $records = [];
    $level_hexes = [];
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if (!is_array($hex) || !isset($hex['q'], $hex['r']) || !is_int($hex['q']) || !is_int($hex['r'])) {
        continue;
      }
      $local = ['q' => $hex['q'], 'r' => $hex['r']];
      $level = RoomPlacementTransformer::toLevel($local, $placement);
      try {
        $h3 = strtolower(trim(H3SpatialHelper::h3CellAtOffset($anchor, $level['q'], $level['r'])));
      }
      catch (\Throwable) {
        continue;
      }
      $level_hexes[] = $level;
      $records[$h3] = [
        'h3_index_r14' => $h3,
        'local_hex' => $local,
        'level_hex' => $level,
        'terrain_type' => (string) ($hex['terrain_type'] ?? ''),
        'elevation_ft' => is_int($hex['elevation_ft'] ?? NULL)
          ? $hex['elevation_ft']
          : (int) ($hex['elevation_ft'] ?? 0),
      ];
    }
    $split = DistrictGround::split($context, $placement, $level_hexes, $room);
    $paint_keys = [];
    foreach ($split['paint'] as $paint_hex) {
      $paint_keys[RoomPlacementTransformer::hexKey($paint_hex)] = TRUE;
    }
    ksort($records);
    $clear = [];
    foreach ($records as $h3 => &$record) {
      $is_clear = isset($paint_keys[RoomPlacementTransformer::hexKey($record['local_hex'])]);
      $record['blocked'] = !$is_clear;
      $record['blocked_reason'] = $is_clear ? NULL : 'not_clear_district_ground';
      if ($is_clear) {
        $clear[] = $h3;
      }
    }
    unset($record);
    sort($clear);

    return [
      'context' => $context,
      'role' => $role,
      'ground_mode' => 'room',
      'dungeon_id' => (string) ($dungeon['dungeon_id'] ?? ''),
      'level_id' => (int) ($dungeon['metadata']['level_id'] ?? 0),
      'room_id' => (string) ($placement['room_id'] ?? ''),
      'ground_placement_id' => $placement_id,
      'version_id' => (string) ($placement['version_id'] ?? ''),
      'placement' => $placement,
      'room' => $room,
      'anchor_h3_r14' => $anchor,
      'cells' => $records,
      'clear_h3_cells' => $clear,
    ];
  }

  /**
   * Collects known transitions plus base-override stairs for a draft dungeon.
   */
  private function collectTransitions(
    DungeonEditorGmToolContext $context,
    array $dungeon,
    string $base_anchor,
    array $layer
  ): array {
    $transitions = [];
    try {
      $markers = DistrictLevelTransition::hexes($dungeon, static function (string $version_id) use ($context): ?array {
        try {
          return $context->roomVersion($version_id);
        }
        catch (\Throwable) {
          return NULL;
        }
      });
      foreach ($markers as $marker) {
        if (!is_array($marker) || !isset($marker['h3_index_res14'])) {
          continue;
        }
        $h3 = strtolower(trim((string) $marker['h3_index_res14']));
        if ($h3 === '') {
          continue;
        }
        $transitions[$h3] = $marker;
      }
    }
    catch (\Throwable) {
    }

    if (($layer['ground_mode'] ?? '') === 'room') {
      return $transitions;
    }
    $overrides = $dungeon['metadata']['district_hex_overrides'][''] ?? [];
    if (is_array($overrides)) {
      foreach ($overrides as $key => $override) {
        if (!is_array($override)) {
          continue;
        }
        if (strtolower(trim((string) ($override['terrain_type'] ?? ''))) !== 'stairs') {
          continue;
        }
        $parts = explode(':', (string) $key);
        if (count($parts) !== 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
          continue;
        }
        $q = (int) $parts[0];
        $r = (int) $parts[1];
        try {
          $h3 = strtolower(trim(H3SpatialHelper::h3CellAtOffset($base_anchor, $q, $r)));
        }
        catch (\Throwable) {
          continue;
        }
        $transitions[$h3] ??= [
          'h3_index_res14' => $h3,
          'q' => $q,
          'r' => $r,
          'level_id' => (int) $layer['level_id'],
          'source' => 'base_override',
          'terrain_type' => 'stairs',
          'elevation_ft' => is_int($override['elevation_ft'] ?? NULL)
            ? $override['elevation_ft']
            : (int) ($override['elevation_ft'] ?? 0),
        ];
      }
    }
    return $transitions;
  }

  private function layerSummary(DungeonEditorGmToolContext $context, array $layer, int $revision): array {
    return [
      'role' => $layer['role'],
      'draft_id' => (string) $context->draftId,
      'dungeon_id' => $layer['dungeon_id'],
      'level_id' => $layer['level_id'],
      'revision' => $revision,
      'ground_mode' => $layer['ground_mode'],
      'ground_placement_id' => $layer['ground_placement_id'],
      'room_id' => $layer['room_id'],
      'version_id' => $layer['version_id'],
      'anchor_h3_r14' => $layer['anchor_h3_r14'],
      'cell_count' => count($layer['cells']),
      'clear_cell_count' => count($layer['clear_h3_cells']),
      'transition_h3_cells' => $layer['transition_h3_cells'],
    ];
  }

  /**
   * Enumerates contiguous five-cell paths across clear overlap cells.
   */
  private function candidatePaths(array $clear_overlap): array {
    if (count($clear_overlap) < self::PATH_LENGTH) {
      return [];
    }
    $cells = array_keys($clear_overlap);
    sort($cells);
    $paths = [];
    $seen = [];
    $steps = 0;
    $walk = function (array $path, array $used) use (&$walk, &$paths, &$seen, &$steps, $clear_overlap): void {
      if ($steps >= self::MAX_PATH_STEPS || count($paths) >= self::MAX_CANDIDATE_PATHS) {
        return;
      }
      if (count($path) === self::PATH_LENGTH) {
        $key = implode('|', $path);
        if (!isset($seen[$key])) {
          $seen[$key] = TRUE;
          $paths[] = $path;
        }
        return;
      }
      $last = $path[count($path) - 1];
      try {
        $neighbors = H3SpatialHelper::h3GridDisk($last, 1);
      }
      catch (\Throwable) {
        return;
      }
      $neighbors = array_map(static fn(string $cell): string => strtolower(trim($cell)), $neighbors);
      sort($neighbors);
      foreach ($neighbors as $neighbor) {
        if ($neighbor === $last || isset($used[$neighbor]) || !isset($clear_overlap[$neighbor])) {
          continue;
        }
        $steps++;
        if ($steps >= self::MAX_PATH_STEPS || count($paths) >= self::MAX_CANDIDATE_PATHS) {
          return;
        }
        $used[$neighbor] = TRUE;
        $path[] = $neighbor;
        $walk($path, $used);
        array_pop($path);
        unset($used[$neighbor]);
      }
    };
    foreach ($cells as $cell) {
      if ($steps >= self::MAX_PATH_STEPS || count($paths) >= self::MAX_CANDIDATE_PATHS) {
        break;
      }
      $walk([$cell], [$cell => TRUE]);
    }
    return $paths;
  }

  /**
   * Picks the candidate path closest to the overlap centroid.
   */
  private function recommendedPath(array $candidate_paths, array $clear_cells): ?array {
    if ($candidate_paths === []) {
      return NULL;
    }
    if (count($candidate_paths) === 1 || $clear_cells === []) {
      return $candidate_paths[0];
    }
    $first = $clear_cells[0];
    $centroid_q = 0.0;
    $centroid_r = 0.0;
    $count = 0;
    foreach ($clear_cells as $cell) {
      try {
        $offset = H3SpatialHelper::h3CellOffset($first, $cell);
      }
      catch (\Throwable) {
        return $candidate_paths[0];
      }
      $centroid_q += (int) $offset['q'];
      $centroid_r += (int) $offset['r'];
      $count++;
    }
    if ($count === 0) {
      return $candidate_paths[0];
    }
    $centroid_q /= $count;
    $centroid_r /= $count;
    $best = $candidate_paths[0];
    $best_score = NULL;
    foreach ($candidate_paths as $path) {
      try {
        $offset = H3SpatialHelper::h3CellOffset($first, $path[2]);
      }
      catch (\Throwable) {
        return $candidate_paths[0];
      }
      $score = abs(((int) $offset['q']) - $centroid_q) + abs(((int) $offset['r']) - $centroid_r);
      if ($best_score === NULL || $score < $best_score) {
        $best_score = $score;
        $best = $path;
      }
    }
    return $best;
  }

  /**
   * Validates explicit or recommended current/other path selection.
   */
  private function selectPaths(
    array $arguments,
    ?array $recommended,
    string $district_cell,
    array $current_layer,
    array $other_layer
  ): array {
    $has_current = array_key_exists('h3_cells', $arguments) && $arguments['h3_cells'] !== NULL;
    $current_raw = $has_current ? $arguments['h3_cells'] : $recommended;
    if ($current_raw === NULL) {
      return [NULL, NULL];
    }
    $current_path = $this->normalizePathArgument($current_raw, 'current');
    $has_other = array_key_exists('other_h3_cells', $arguments) && $arguments['other_h3_cells'] !== NULL;
    $other_raw = $has_other ? $arguments['other_h3_cells'] : $current_path;
    $other_path = $this->normalizePathArgument($other_raw, 'other');

    $this->validatePathAgainstLayers($current_path, 'current', 'other', $district_cell, $current_layer, $other_layer);
    $this->validatePathAgainstLayers($other_path, 'other', 'current', $district_cell, $other_layer, $current_layer);
    return [$current_path, $other_path];
  }

  private function normalizePathArgument(mixed $value, string $side): array {
    if (!is_array($value) || !array_is_list($value) || count($value) !== self::PATH_LENGTH) {
      throw new \InvalidArgumentException('vertical_district_path_must_have_five_h3_cells:' . $side);
    }
    $normalized = [];
    $seen = [];
    foreach ($value as $index => $raw_cell) {
      if (!is_string($raw_cell)) {
        throw new \InvalidArgumentException(sprintf('vertical_district_h3_cell_invalid:%s:%d', $side, $index));
      }
      $cell = strtolower(trim($raw_cell));
      $resolution = NULL;
      try {
        $resolution = H3SpatialHelper::h3CellResolution($cell);
      }
      catch (\Throwable) {
      }
      if ($resolution !== H3SpatialHelper::TACTICAL_RESOLUTION) {
        throw new \InvalidArgumentException(sprintf('vertical_district_h3_cell_invalid:%s:%d', $side, $index));
      }
      if (isset($seen[$cell])) {
        throw new \InvalidArgumentException('vertical_district_path_duplicate_h3_cell:' . $side);
      }
      $seen[$cell] = TRUE;
      $normalized[] = $cell;
    }
    return $normalized;
  }

  private function validatePathAgainstLayers(
    array $path,
    string $side,
    string $opposite_side,
    string $district_cell,
    array $own_layer,
    array $other_layer
  ): void {
    $previous = NULL;
    foreach ($path as $cell) {
      try {
        $parent = strtolower(trim(H3SpatialHelper::h3CellParent($cell, H3SpatialHelper::DISTRICT_RESOLUTION)));
      }
      catch (\Throwable) {
        throw new \InvalidArgumentException('vertical_district_h3_cell_invalid:' . $side . ':0');
      }
      if ($parent !== $district_cell) {
        throw new \InvalidArgumentException('vertical_district_path_cell_outside_district:' . $side);
      }
      if ($previous !== NULL) {
        $neighbors = array_map(
          static fn(string $neighbor): string => strtolower(trim($neighbor)),
          H3SpatialHelper::h3GridDisk($previous, 1)
        );
        if (!in_array($cell, $neighbors, TRUE)) {
          throw new \InvalidArgumentException('vertical_district_path_must_be_contiguous:' . $side);
        }
      }
      if (!isset($own_layer['cells'][$cell])) {
        throw new \InvalidArgumentException('vertical_district_path_cell_missing:' . $side . ':' . $cell);
      }
      $own_cell = $own_layer['cells'][$cell];
      if ($own_cell['blocked']) {
        throw new \InvalidArgumentException('vertical_district_path_not_clear:' . $side . ':' . $cell . ':' . (string) $own_cell['blocked_reason']);
      }
      if (!isset($other_layer['cells'][$cell])) {
        throw new \InvalidArgumentException('vertical_district_path_cell_not_in_overlap:' . $side . ':' . $cell);
      }
      $opposite_cell = $other_layer['cells'][$cell];
      if ($opposite_cell['blocked']) {
        throw new \InvalidArgumentException('vertical_district_path_not_clear:' . $opposite_side . ':' . $cell . ':' . (string) $opposite_cell['blocked_reason']);
      }
      $previous = $cell;
    }
  }

  private function profile(array $hexes, int $first_elevation, int $step): array {
    $profile = [];
    foreach ($hexes as $index => $hex) {
      $profile[] = [
        'q' => (int) $hex['q'],
        'r' => (int) $hex['r'],
        'elevation_ft' => $first_elevation + ($step * $index),
      ];
    }
    return $profile;
  }

  private function profileNeedsChanges(array $layer, array $profile, string $role): bool {
    $by_key = [];
    if ($layer['ground_mode'] === 'base') {
      $hexes = (array) ($layer['context']->model()['base_hexes'] ?? []);
    }
    else {
      $hexes = (array) ($layer['room']['hexes'] ?? []);
    }
    foreach ($hexes as $hex) {
      if (!is_array($hex) || !isset($hex['q'], $hex['r']) || !is_int($hex['q']) || !is_int($hex['r'])) {
        continue;
      }
      $by_key[RoomPlacementTransformer::hexKey($hex)] = $hex;
    }
    foreach ($profile as $point) {
      $key = (int) $point['q'] . ':' . (int) $point['r'];
      if (!isset($by_key[$key])) {
        throw new \DomainException('vertical_district_path_cell_missing:' . $role);
      }
      $hex = $by_key[$key];
      if ((string) ($hex['terrain_type'] ?? '') !== 'stairs'
        || (int) ($hex['elevation_ft'] ?? 0) !== (int) $point['elevation_ft']) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function transitionConnector(
    string $world_id,
    array $from_layer,
    array $from_cell,
    array $to_layer,
    array $to_cell
  ): array {
    return DistrictTransitionRules::expectedConnector(
      $world_id,
      (string) $from_layer['dungeon_id'],
      (string) $from_layer['room_id'],
      (int) $from_layer['level_id'],
      (string) $from_cell['h3_index_r14'],
      (string) $to_layer['dungeon_id'],
      (string) $to_layer['room_id'],
      (int) $to_layer['level_id'],
      (string) $to_cell['h3_index_r14'],
      $from_cell['level_hex'],
      $to_cell['level_hex'],
    );
  }

  private function applyLayerProfile(array $layer, array $profile, bool $changed): array {
    if ($layer['ground_mode'] === 'base') {
      return $changed
        ? $this->applyBaseProfile($layer['context'], $layer, $profile)
        : $this->unchangedProfileResult($layer);
    }
    if (!$changed) {
      return $this->unchangedProfileResult($layer);
    }
    $built = $this->rooms->createSlopeSet(
      $layer['room_id'],
      $profile,
      'Paired five-foot stairs between adjacent world levels.'
    );
    $result = $this->repinPlan($layer, $built);
    $result['applied_command_plan'] = $this->applyRepinPlan($layer, $result);
    return $result;
  }

  private function applyBaseProfile(DungeonEditorGmToolContext $context, array $layer, array $profile): array {
    $revision = (int) ($context->model()['revision'] ?? 0);
    $receipts = [];
    foreach ($profile as $point) {
      $receipt = $context->dungeonEditor->applyCommand($context->draftId, [
        'command_id' => $this->uuid->generate(),
        'expected_revision' => $revision,
        'type' => 'set_district_hex_properties',
        'payload' => [
          'placement_id' => '',
          'q' => (int) $point['q'],
          'r' => (int) $point['r'],
          'changes' => [
            'terrain_type' => 'stairs',
            'elevation_ft' => (int) $point['elevation_ft'],
          ],
        ],
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $revision = (int) $receipt['result_revision'];
      $receipts[] = [
        'command_type' => 'set_district_hex_properties',
        'result_revision' => $revision,
      ];
    }
    $context->invalidate();
    return [
      'dungeon_id' => $layer['dungeon_id'],
      'level_id' => $layer['level_id'],
      'room_id' => $layer['room_id'],
      'version_id' => '',
      'applied_command_plan' => [
        'applied_count' => count($receipts),
        'final_revision' => $revision,
        'receipts' => $receipts,
      ],
    ];
  }

  private function repinPlan(array $layer, array $built): array {
    $version_id = (string) ($built['version_id'] ?? '');
    if ($version_id === '') {
      throw new \UnexpectedValueException('vertical_sync_published_version_id_missing');
    }
    $step = DungeonPlanSteps::step(
      1,
      'retarget_room_placement',
      [
        'placement_id' => $layer['placement']['placement_id'],
        'version_id' => $version_id,
      ],
      sprintf('Repin district ground to vertical stair version %s.', $version_id)
    );
    return [
      'dungeon_id' => $layer['dungeon_id'],
      'level_id' => $layer['level_id'],
      'room_id' => $layer['room_id'],
      'version_id' => $version_id,
      'command_plan' => DungeonPlanSteps::plan($layer['context'], [$step]),
    ];
  }

  private function applyRepinPlan(array $layer, array $result): array {
    $plan = $result['command_plan'];
    $steps = $plan['steps'];
    if ($steps === []) {
      throw new \LogicException('vertical_sync_repin_plan_empty');
    }
    $context = $layer['context'];
    $revision = (int) ($plan['base_revision'] ?? 0);
    $receipts = [];
    foreach ($steps as $step) {
      $receipt = $context->dungeonEditor->applyCommand($context->draftId, [
        'command_id' => $this->uuid->generate(),
        'expected_revision' => $revision,
        'type' => $step['command_type'],
        'payload' => $step['payload'],
        'issued_at' => gmdate(DATE_RFC3339),
      ]);
      $revision = (int) $receipt['result_revision'];
      $receipts[] = [
        'command_type' => $step['command_type'],
        'result_revision' => $revision,
      ];
    }
    $context->invalidate();
    return [
      'applied_count' => count($receipts),
      'final_revision' => $revision,
      'receipts' => $receipts,
    ];
  }

  private function unchangedProfileResult(array $layer): array {
    return [
      'dungeon_id' => $layer['dungeon_id'],
      'level_id' => $layer['level_id'],
      'room_id' => $layer['room_id'],
      'version_id' => (string) ($layer['placement']['version_id'] ?? ''),
      'applied_command_plan' => [
        'applied_count' => 0,
        'final_revision' => (int) ($layer['placement']['draft_revision'] ?? 0),
        'receipts' => [],
      ],
    ];
  }

  private function revisionArgument(array $arguments, string $key): int {
    if (!array_key_exists($key, $arguments) || $arguments[$key] === NULL) {
      throw new \DomainException('vertical_sync_revision_required');
    }
    if (!is_int($arguments[$key])) {
      throw new \DomainException('vertical_sync_revision_stale');
    }
    return $arguments[$key];
  }

  /**
   * Filters loaded connectors down to rows connecting the current/other pair.
   *
   * @param array<string,mixed> $analysis
   * @param array<string,array<string,mixed>> $connectors
   *
   * @return array<string,array<string,mixed>>
   */
  private function transitionPairConnectors(array $analysis, array $connectors): array {
    $world_id = (string) ($analysis['world_id'] ?? '');
    $current_layer = (array) ($analysis['upper_layer'] ?? []);
    $other_layer = (array) ($analysis['lower_layer'] ?? []);
    $current_dungeon_id = (string) ($current_layer['dungeon_id'] ?? '');
    $other_dungeon_id = (string) ($other_layer['dungeon_id'] ?? '');
    $current_level = (int) ($current_layer['level_id'] ?? 0);
    $other_level = (int) ($other_layer['level_id'] ?? 0);
    $dungeons = [$current_dungeon_id, $other_dungeon_id];
    $pair = [];
    foreach ($connectors as $connection_id => $row) {
      if (!is_array($row)
        || (string) ($row['connection_id'] ?? $connection_id) === ''
        || (string) ($row['world_id'] ?? '') !== $world_id
        || (string) ($row['kind'] ?? '') !== 'stairs') {
        continue;
      }
      if (!in_array((string) ($row['dungeon_id'] ?? ''), $dungeons, TRUE)
        || !in_array((string) ($row['to_dungeon_id'] ?? ''), $dungeons, TRUE)) {
        continue;
      }
      $from_level = (int) ($row['from_level_id'] ?? 0);
      $to_level = (int) ($row['to_level_id'] ?? 0);
      if (!(($from_level === $current_level && $to_level === $other_level)
        || ($from_level === $other_level && $to_level === $current_level))) {
        continue;
      }
      $pair[(string) ($row['connection_id'] ?? $connection_id)] = $row;
    }
    return $pair;
  }

  /**
   * Identifies pair connectors that are not exactly canonical expectations.
   *
   * @param array<string,array<string,mixed>> $pair_rows
   * @param list<array<string,mixed>> $expected_payloads
   *
   * @return list<string>
   */
  private function staleTransitionConnectorIds(array $pair_rows, array $expected_payloads): array {
    $expected_by_id = [];
    foreach ($expected_payloads as $payload) {
      if (is_array($payload) && isset($payload['connection_id'])) {
        $expected_by_id[(string) $payload['connection_id']] = $payload;
      }
    }
    $stale = [];
    foreach ($pair_rows as $connection_id => $row) {
      $expected = $expected_by_id[(string) $connection_id] ?? NULL;
      if ($expected === NULL
        || DistrictTransitionRules::connectorMismatches($row, $expected) !== []) {
        $stale[] = (string) $connection_id;
      }
    }
    return $stale;
  }

  private function hasCanonicalTransitionConnectors(array $pair_rows, array $expected_payloads): bool {
    foreach ($expected_payloads as $expected) {
      $connection_id = (string) ($expected['connection_id'] ?? '');
      $row = $pair_rows[$connection_id] ?? NULL;
      if (!is_array($row) || DistrictTransitionRules::connectorMismatches($row, $expected) !== []) {
        return FALSE;
      }
    }
    return $expected_payloads !== [];
  }

}
