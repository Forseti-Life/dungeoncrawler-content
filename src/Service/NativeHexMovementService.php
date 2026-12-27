<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Resolves movement against the actor's loaded native hexes.
 */
class NativeHexMovementService {

  private const LAYER_SWITCH_THRESHOLD_FT = 10;

  public function __construct(
    private readonly Connection $database,
    private readonly NativeRoomPositionResolver $positions,
    private readonly NativeH3ScopeService $scopes,
    private readonly MovementResolverService $movement,
    private readonly ?ConnectorDefinitionService $connectors = NULL,
  ) {}

  /**
   * Plan an authorized actor's movement using current campaign hex state.
   */
  public function planMove(
    int $campaign_id,
    string $actor_id,
    string $target_h3,
    int $max_distance,
    array $actor_position,
    string $movement_type = 'land',
    int $diagonal_count = 0,
    ?array $participant = NULL,
  ): array {
    $this->expandNativeH3MemoryBudget();
    $stage_started = hrtime(TRUE);
    $stage_timings = [];
    $mark = static function (string $stage) use (&$stage_started, &$stage_timings): void {
      $now = hrtime(TRUE);
      $stage_timings[$stage . '_ms'] = round(($now - $stage_started) / 1_000_000, 3);
      $stage_started = $now;
    };
    if ($campaign_id <= 0 || $actor_id === '' || $target_h3 === '') {
      throw new \InvalidArgumentException('Native hex movement requires campaign, actor and target identities.');
    }
    $target_h3 = strtolower(trim($target_h3));
    if (!isset(
      $actor_position['id'],
      $actor_position['instance_id'],
      $actor_position['h3_index'],
      $actor_position['dungeon_id'],
      $actor_position['world_id'],
      $actor_position['level_id'],
      $actor_position['level_q'],
      $actor_position['level_r']
    )) {
      throw new \InvalidArgumentException('Native hex movement requires the controller-resolved actor position.');
    }
    $occupants = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['position_h3'])
      ->condition('campaign_id', $campaign_id)
      ->condition('id', (int) $actor_position['id'], '<>')
      ->condition('is_active', 1)
      ->condition('position_world_id', (string) $actor_position['world_id'])
      ->condition('position_level_id', (int) $actor_position['level_id'])
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $mark('occupancy_load');
    $authoritative_position = $actor_position;
    $scope_actor = $authoritative_position + [
      'instance_id' => $actor_id,
      'world_id' => (string) ($authoritative_position['world_id'] ?? ''),
      'level_id' => (int) ($authoritative_position['level_id'] ?? 0),
    ];
    $native_scope = $this->scopes->forResolvedActor(
      $campaign_id,
      $scope_actor,
      additional_h3_cells: [$target_h3],
    );
    $mark('native_scope');
    if ($native_scope === NULL) {
      throw new \RuntimeException('Native movement scope does not match the actor hex.');
    }
    $room_ids = array_keys($native_scope['cells_by_room']);
    sort($room_ids, SORT_STRING);
    if ($room_ids === []) {
      throw new \RuntimeException('Native movement scope has no loaded hexes.');
    }
    $rooms = $this->loadDistrictRooms($campaign_id, $room_ids, $native_scope);
    $mark('district_load_decode');
    $scope = $this->movement->buildNativeH3MovementScope($native_scope, array_values($rooms), TRUE);
    $mark('movement_scope_build');
    unset($rooms);
    if ($participant !== NULL) {
      $scope['participant'] = $participant;
    }
    $target_h3 = strtolower($target_h3);
    $target = NULL;
    $needed_cells = [$authoritative_position['h3_index'] => TRUE, $target_h3 => TRUE];
    foreach ($occupants as $occupant) {
      $needed_cells[strtolower((string) ($occupant['position_h3'] ?? ''))] = TRUE;
    }
    $positions_by_h3 = [];
    foreach ($scope['indexed_owners'] as $key => $owner) {
      if (!isset($needed_cells[$owner['h3_index_res14']])) {
        continue;
      }
      [$q, $r] = array_map('intval', explode(':', $key, 2));
      $positions_by_h3[$owner['h3_index_res14']] = ['q' => $q, 'r' => $r];
      if ($owner['h3_index_res14'] === $target_h3) {
        $target = ['q' => $q, 'r' => $r];
      }
    }
    if (($positions_by_h3[$authoritative_position['h3_index']] ?? NULL) !== ['q' => 0, 'r' => 0]) {
      throw new \RuntimeException('Native movement scope is missing the actor hex.');
    }
    $mark('indexed_position_lookup');
    if ($target === NULL) {
      $district = $this->classifyTargetDistrict($campaign_id, $native_scope, $authoritative_position, $target_h3);
      $status = (string) ($district['status'] ?? '');
      if ($status === 'not_applicable') {
        $vertical = !empty($district['vertical']);
        return [
          'error' => (string) ($district['message'] ?? 'The destination is outside the active neighborhood.'),
          'code' => $vertical ? 'district_not_applicable_vertical' : 'district_not_applicable',
          'retryable' => FALSE,
          'retryAfter' => NULL,
          'district' => $district,
        ];
      }
      if ($status !== '' && $status !== 'ready') {
        return $this->districtStatusFailure($district);
      }
      $actor_level = (int) (($native_scope['level_id'] ?? 0));
      $reload = TRUE;
      try {
        $this->scopes->materializeTargetDistrict(
          $campaign_id,
          (string) ($authoritative_position['world_id'] ?? ''),
          $actor_level,
          $target_h3,
        );
      }
      catch (\Throwable $materialize_error) {
        return $this->districtStatusFailure([
          'status' => 'failed',
          'retryable' => TRUE,
          'retryAfter' => NULL,
          'message' => $materialize_error->getMessage(),
        ]);
      }
    }
    else {
      $reload = FALSE;
    }
    if (!empty($reload)) {
      $reloaded_scope = $this->scopes->forResolvedActor(
        $campaign_id,
        $scope_actor,
        additional_h3_cells: [$target_h3],
      );
      if ($reloaded_scope === NULL) {
        throw new \RuntimeException('Native movement scope does not match the actor hex.');
      }
      $room_ids = array_keys($reloaded_scope['cells_by_room']);
      sort($room_ids, SORT_STRING);
      $rooms = $room_ids === [] ? [] : $this->loadDistrictRooms($campaign_id, $room_ids, $reloaded_scope);
      $scope = $this->movement->buildNativeH3MovementScope($reloaded_scope, array_values($rooms), TRUE);
      if ($participant !== NULL) {
        $scope['participant'] = $participant;
      }
      $positions_by_h3 = [];
      foreach ($scope['indexed_owners'] as $key => $owner) {
        if (!isset($needed_cells[$owner['h3_index_res14']])) {
          continue;
        }
        [$q, $r] = array_map('intval', explode(':', $key, 2));
        $positions_by_h3[$owner['h3_index_res14']] = ['q' => $q, 'r' => $r];
        if ($owner['h3_index_res14'] === $target_h3) {
          $target = ['q' => $q, 'r' => $r];
        }
      }
      if ($target === NULL) {
        return ['error' => 'The destination hex is not loaded.'];
      }
    }
    $target_owner = $scope['indexed_owners'][$target['q'] . ':' . $target['r']] ?? NULL;
    $occupied = [];
    foreach ($occupants as $occupant) {
      $cell = strtolower((string) ($occupant['position_h3'] ?? ''));
      if ($cell === '') {
        throw new \RuntimeException('An active actor in the movement scope has no hex position.');
      }
      if (isset($positions_by_h3[$cell])) {
        $occupied[] = $positions_by_h3[$cell];
      }
    }
    $scope['block_elevation_threshold_cells'] = TRUE;
    $scope['allow_target_elevation_transition'] = FALSE;
    $h3_path = NULL;
    if (abs((float) ($target_owner['elevation_ft'] ?? 0)) >= self::LAYER_SWITCH_THRESHOLD_FT) {
      $transition_plan = $this->planElevationTransitionRoute(
        $campaign_id,
        $target_h3,
        $scope,
        $native_scope,
        $max_distance,
        $occupied,
        $diagonal_count,
        $movement_type,
        $actor_position,
      );
      $mark('pathfinding');
      if (isset($transition_plan['error'])) {
        return $transition_plan;
      }
      $route = $transition_plan['route'];
      $destination = $transition_plan['destination'];
      $h3_path = $transition_plan['h3_path'];
      $mark('elevation_transition');
    }
    else {
      $route = $this->movement->findMovementPath(
        ['q' => 0, 'r' => 0],
        $target,
        $scope,
        $max_distance,
        $occupied,
        $diagonal_count,
        $movement_type,
      );
      $mark('pathfinding');
      if (isset($route['error'])) {
        return $route;
      }
      foreach ((array) ($route['path'] ?? []) as $step) {
        $key = (int) ($step['q'] ?? 0) . ':' . (int) ($step['r'] ?? 0);
        if ($key !== '0:0' && $key !== $target['q'] . ':' . $target['r']
          && abs((float) ($scope['indexed_owners'][$key]['elevation_ft'] ?? 0)) >= self::LAYER_SWITCH_THRESHOLD_FT) {
          return ['error' => 'Movement must stop at a level-transition threshold.'];
        }
      }
      $destination = $this->movement->resolveLevelMovementDestination($target, $scope);
      if ($destination === NULL || !$destination['passable']) {
        throw new \RuntimeException('Native movement destination changed while planning.');
      }
      $destination['world_id'] = $native_scope['world_id'] ?? NULL;
      $destination['level_id'] = $native_scope['level_id'] ?? NULL;
      $destination = $this->resolveElevationLayerTransition($campaign_id, $target_h3, $destination, $scope, $native_scope);
      $mark('elevation_transition');
    }
    $blocked_rows = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['position_h3'])
      ->condition('campaign_id', $campaign_id)
      ->condition('id', (int) $actor_position['id'], '<>')
      ->condition('is_active', 1)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    foreach ($blocked_rows as $blocked_row) {
      if (strtolower(trim((string) ($blocked_row['position_h3'] ?? ''))) === $destination['h3_index_res14']) {
        return ['error' => 'The destination hex is occupied.'];
      }
    }
    if ($h3_path === NULL) {
      $h3_path = [];
      foreach ((array) ($route['path'] ?? []) as $step) {
        $key = (int) ($step['q'] ?? 0) . ':' . (int) ($step['r'] ?? 0);
        $owner = $scope['indexed_owners'][$key] ?? NULL;
        $h3 = is_array($owner) ? strtolower(trim((string) ($owner['h3_index_res14'] ?? ''))) : '';
        if ($h3 !== '') {
          $h3_path[] = [
            'h3_index_res14' => $h3,
            'q' => (int) ($step['q'] ?? 0),
            'r' => (int) ($step['r'] ?? 0),
          ];
        }
      }
    }
    $destination_h3 = strtolower(trim((string) (
      $destination['h3_index_res14'] ?? $destination['h3_index'] ?? ''
    )));
    $last_path_h3 = (string) ($h3_path[array_key_last($h3_path)]['h3_index_res14'] ?? '');
    if ($destination_h3 !== '' && $destination_h3 !== $last_path_h3) {
      $h3_path[] = ['h3_index_res14' => $destination_h3];
    }
    return $route + [
      'starting_h3' => (string) $authoritative_position['h3_index'],
      'h3_path' => $h3_path,
      'destination' => $destination,
      'stage_timings_ms' => $stage_timings,
    ];
  }

  /**
   * Resolve the target district against actor anchor scope and loader state.
   *
   * Unlike an anchor's own-request scope, movement trusts actor position and
   * accepts targets outside render scope only when inside the active
   * neighborhood (R10 + six same-level neighbors, reachable vertical ±1).
   *
   * @return array<string, mixed>
   */
  private function classifyTargetDistrict(
    int $campaign_id,
    array $native_scope,
    array $authoritative_position,
    string $target_h3,
  ): array {
    $actor_level = (int) ($native_scope['level_id'] ?? 0);
    $actor_world = (string) ($native_scope['world_id'] ?? '');
    $actor_h3 = strtolower((string) ($authoritative_position['h3_index'] ?? ''));
    if ($actor_h3 === '' || !preg_match('/^[0-9a-f]{1,16}$/', $actor_h3)) {
      return ['status' => 'ready'];
    }
    if (!preg_match('/^[0-9a-f]{1,16}$/', $target_h3)) {
      return ['status' => 'ready'];
    }
    $target_r10 = H3SpatialHelper::h3CellParent($target_h3, 10);
    $vertical_level = NULL;
    foreach ((array) ($native_scope['adjacent_dungeon_districts'] ?? []) as $level_id => $districts) {
      if ((int) $level_id !== $actor_level
        && in_array($target_r10, array_map('strval', (array) $districts), TRUE)) {
        $vertical_level = (int) $level_id;
        break;
      }
    }
    if ($vertical_level !== NULL) {
      return $this->scopes->resolveVerticalTargetH3DistrictForActor(
        $campaign_id, $actor_world, $actor_level, $vertical_level, $target_h3, $actor_h3,
      );
    }
    return $this->scopes->resolveTargetH3DistrictForActor(
      $campaign_id, $actor_world, $actor_level, $target_h3, $actor_h3,
    );
  }

  /**
   * Shape an explicit loader/ledger district failure for the movement planner.
   *
   * @return array<string, mixed>
   */
  private function districtStatusFailure(array $district): array {
    $status = (string) ($district['status'] ?? 'missing');
    $code_by_status = [
      'loading' => 'district_loading',
      'queued' => 'district_queued',
      'failed' => 'district_failed',
      'blocked' => 'district_blocked',
      'missing' => 'district_missing',
    ];
    $default_messages = [
      'loading' => 'The destination district is loading. Try this move again shortly.',
      'queued' => 'The destination district is queued. Try this move again shortly.',
      'failed' => 'The destination district failed to generate.',
      'blocked' => 'The destination district is blocked.',
      'missing' => 'No canonical district package exists for the destination.',
    ];
    $retryable = (bool) ($district['retryable'] ?? in_array($status, ['loading', 'queued', 'failed'], TRUE));
    $failure = [
      'error' => (string) ($district['message'] ?? ($default_messages[$status] ?? 'The destination district is unavailable.')),
      'code' => $code_by_status[$status] ?? 'invalid_route',
      'retryable' => $retryable,
      'retryAfter' => $district['retryAfter'] ?? NULL,
      'district' => $district,
    ];
    if (array_key_exists('retryCursor', $district)) {
      $failure['retryCursor'] = $district['retryCursor'];
    }
    return $failure;
  }

  private function expandNativeH3MemoryBudget(): void {
    $current = ini_get('memory_limit');
    if ($current === FALSE || $current === '-1') {
      return;
    }
    $unit = strtolower(substr(trim($current), -1));
    $number = (int) $current;
    $bytes = match ($unit) {
      'g' => $number * 1024 * 1024 * 1024,
      'm' => $number * 1024 * 1024,
      'k' => $number * 1024,
      default => $number,
    };
    if ($bytes < 768 * 1024 * 1024) {
      ini_set('memory_limit', '768M');
    }
  }

  /**
   * Load and decode district room state for movement.
   */
  private function loadDistrictRooms(int $campaign_id, array $room_ids, array $native_scope): array {
    $rows = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id', 'layout_data', 'contents_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('r.room_id', $room_ids, 'IN')
      ->orderBy('room_id')
      ->execute();
    $rooms = [];
    while (($row = $rows->fetchAssoc()) !== FALSE) {
      $room_id = (string) $row['room_id'];
      if (isset($rooms[$room_id]) || !isset($native_scope['cells_by_room'][$room_id])) {
        throw new \RuntimeException('Native movement scope has ambiguous room hex state.');
      }
      $layout = json_decode((string) $row['layout_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($layout) || !is_array($layout['hexes'] ?? NULL)) {
        throw new \RuntimeException(sprintf('Native movement room %s has invalid hex state.', $room_id));
      }
      $contents = json_decode((string) ($row['contents_data'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($contents) || (isset($contents['obstacles']) && !is_array($contents['obstacles']))) {
        throw new \RuntimeException(sprintf('Native movement room %s has invalid obstacle state.', $room_id));
      }
      $rooms[$room_id] = ['room_id' => $room_id, 'obstacles' => $contents['obstacles'] ?? []] + $layout;
    }
    unset($rows, $row, $layout, $contents);
    if (count($rooms) !== count($room_ids)) {
      throw new \RuntimeException('Native movement scope is missing room hex state.');
    }
    return $rooms;
  }

  /**
   * Plan a route into an elevation threshold using a canonical connector.
   */
  private function planElevationTransitionRoute(
    int $campaign_id,
    string $target_h3,
    array $scope,
    array $native_scope,
    int $max_distance,
    array $occupied,
    int $diagonal_count,
    string $movement_type,
    array $actor_position,
  ): array {
    $level_id = $native_scope['level_id'] ?? NULL;
    $world_id = $native_scope['world_id'] ?? NULL;
    if (!is_int($level_id) || !is_string($world_id) || $world_id === '' || $this->connectors === NULL) {
      return ['error' => 'Movement cannot cross a level-transition threshold without connector authority.'];
    }
    $candidates = [];
    foreach ($scope['indexed_owners'] as $key => $owner) {
      if (abs((float) ($owner['elevation_ft'] ?? 0)) < self::LAYER_SWITCH_THRESHOLD_FT) {
        continue;
      }
      $candidate_h3 = strtolower(trim((string) ($owner['h3_index_res14'] ?? '')));
      if ($candidate_h3 === '') {
        continue;
      }
      [$q, $r] = array_map('intval', explode(':', (string) $key, 2));
      $destination = $this->movement->resolveLevelMovementDestination(['q' => $q, 'r' => $r], $scope);
      if ($destination === NULL || !$destination['passable']) {
        continue;
      }
      $destination['world_id'] = $world_id;
      $destination['level_id'] = $level_id;
      try {
        $transition = $this->resolveElevationLayerTransition(
          $campaign_id,
          $candidate_h3,
          $destination,
          $scope,
          $native_scope,
        );
      }
      catch (\RuntimeException) {
        continue;
      }
      if (($transition['level_id'] ?? NULL) === $level_id) {
        continue;
      }
      $candidates[$candidate_h3] = [
        'position' => ['q' => $q, 'r' => $r],
        'transition' => $transition,
      ];
    }
    if ($candidates === []) {
      return ['error' => 'The destination is beyond a level-transition threshold with no usable connector.'];
    }
    $layer_cache = [];
    $best = NULL;
    foreach ($candidates as $candidate_h3 => $candidate) {
      $candidate_scope = $scope;
      $candidate_scope['allow_target_elevation_transition'] = TRUE;
      $first_route = $this->movement->findMovementPath(
        ['q' => 0, 'r' => 0],
        $candidate['position'],
        $candidate_scope,
        $max_distance,
        $occupied,
        $diagonal_count,
        $movement_type,
      );
      if (isset($first_route['error'])) {
        continue;
      }
      $first_cost = (int) ($first_route['cost'] ?? 0);
      $first_diagonal_count = (int) ($first_route['new_diagonal_count'] ?? $diagonal_count);
      if ($candidate_h3 === $target_h3) {
        $h3_path = [];
        $this->appendH3Path($h3_path, (array) ($first_route['path'] ?? []), $scope);
        $best_cost = $first_cost;
        if ($best === NULL || $best_cost < $best['cost']) {
          $best = [
            'cost' => $best_cost,
            'path' => (array) ($first_route['path'] ?? []),
            'new_diagonal_count' => $first_diagonal_count,
            'destination' => $candidate['transition'],
            'h3_path' => $h3_path,
          ];
        }
        continue;
      }
      $target_level = (int) $candidate['transition']['level_id'];
      $target_dungeon_ids = $native_scope['adjacent_dungeon_ids'][$target_level] ?? [];
      if ($target_dungeon_ids === []) {
        continue;
      }
      if (!array_key_exists($target_level, $layer_cache)) {
        $layer_cache[$target_level] = $this->loadAdjacentLayerScope(
          $campaign_id,
          $native_scope,
          $target_level,
          $target_dungeon_ids,
        );
      }
      $layer = $layer_cache[$target_level];
      if ($layer === NULL) {
        continue;
      }
      $target_position = $layer['positions_by_h3'][$target_h3] ?? NULL;
      if ($target_position === NULL) {
        continue;
      }
      $adjacent_occupants = $this->loadLayerOccupants(
        $campaign_id,
        (int) $actor_position['id'],
        $world_id,
        $target_level,
      );
      $adjacent_occupied = [];
      $entry_occupied = FALSE;
      foreach ($adjacent_occupants as $occupant) {
        $cell = strtolower((string) ($occupant['position_h3'] ?? ''));
        if ($cell === '') {
          throw new \RuntimeException('An active actor in the movement scope has no hex position.');
        }
        $position = $layer['positions_by_h3'][$cell] ?? NULL;
        if ($position === NULL) {
          continue;
        }
        $adjacent_occupied[] = $position;
        if ($position === $candidate['position']) {
          $entry_occupied = TRUE;
        }
      }
      if ($entry_occupied) {
        continue;
      }
      $continuation = $this->movement->findMovementPath(
        $candidate['position'],
        $target_position,
        $layer['scope'],
        $max_distance - $first_cost,
        $adjacent_occupied,
        $first_diagonal_count,
        $movement_type,
      );
      if (isset($continuation['error'])) {
        continue;
      }
      $total_cost = $first_cost + (int) ($continuation['cost'] ?? 0);
      $path = (array) ($first_route['path'] ?? []);
      $continuation_path = (array) ($continuation['path'] ?? []);
      if (count($continuation_path) > 1) {
        $path = array_merge($path, array_slice($continuation_path, 1));
      }
      $destination = $this->movement->resolveLevelMovementDestination($target_position, $layer['scope']);
      if ($destination === NULL || !$destination['passable']) {
        continue;
      }
      $destination['world_id'] = $world_id;
      $destination['level_id'] = $target_level;
      $h3_path = [];
      $this->appendH3Path($h3_path, (array) ($first_route['path'] ?? []), $scope);
      $this->appendH3Path($h3_path, array_slice($continuation_path, 1), $layer['scope']);
      if ($best === NULL || $total_cost < $best['cost']) {
        $best = [
          'cost' => $total_cost,
          'path' => $path,
          'new_diagonal_count' => (int) ($continuation['new_diagonal_count'] ?? $first_diagonal_count),
          'destination' => $destination,
          'h3_path' => $h3_path,
        ];
      }
    }
    if ($best === NULL) {
      return ['error' => 'No passable route to a level-transition threshold is available within the movement range.'];
    }
    return [
      'route' => [
        'path' => $best['path'],
        'cost' => $best['cost'],
        'new_diagonal_count' => $best['new_diagonal_count'],
      ],
      'destination' => $best['destination'],
      'h3_path' => $best['h3_path'],
    ];
  }

  /**
   * Append unique path H3 steps for a movement scope.
   */
  private function appendH3Path(array &$h3_path, array $steps, array $scope): void {
    foreach ($steps as $step) {
      $key = (int) ($step['q'] ?? 0) . ':' . (int) ($step['r'] ?? 0);
      $owner = $scope['indexed_owners'][$key] ?? NULL;
      $h3 = is_array($owner) ? strtolower(trim((string) ($owner['h3_index_res14'] ?? ''))) : '';
      if ($h3 === '') {
        continue;
      }
      $last_h3 = (string) ($h3_path[array_key_last($h3_path)]['h3_index_res14'] ?? '');
      if ($last_h3 === $h3) {
        continue;
      }
      $h3_path[] = [
        'h3_index_res14' => $h3,
        'q' => (int) ($step['q'] ?? 0),
        'r' => (int) ($step['r'] ?? 0),
      ];
    }
  }

  /**
   * Build movement scope for an adjacent layer in the actor's coordinate frame.
   */
  private function loadAdjacentLayerScope(
    int $campaign_id,
    array $native_scope,
    int $target_level,
    array $dungeon_ids,
  ): ?array {
    $actor_h3 = strtolower(trim((string) ($native_scope['h3_index_res14'] ?? '')));
    if ($actor_h3 === '' || $dungeon_ids === []) {
      return NULL;
    }
    $display_resolution = (int) ($native_scope['display_resolution'] ?? 14);
    $district_origin = $display_resolution === 9
      ? H3SpatialHelper::h3CellParent($actor_h3, 9)
      : '';
    $query = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['dungeon_id', 'room_id', 'h3_index', 'h3_chunk_res11', 'source_q', 'source_r'])
      ->condition('dungeon_id', $dungeon_ids, 'IN')
      ->condition('cell_role', 'room_hex')
      ->condition('h3_resolution', 14);
    if (empty($native_scope['full_district'])) {
      $chunks = (array) ($native_scope['chunks'] ?? []);
      if ($chunks !== []) {
        $query->condition('h3_chunk_res11', $chunks, 'IN');
      }
    }
    $rows = $query->execute();
    $cells = [];
    $room_dungeons = [];
    $district_positions = [];
    $district_r10 = (string) ($native_scope['district_r10'] ?? '');
    // Trusted graph: the adjacent layer's rooms are loaded for every active
    // vertical district at the actor's R10, not only the target's district.
    $vertical_districts = [];
    if ($district_r10 !== '') {
      $reachable = $this->scopes->reachableVerticalDistricts(
        $district_r10,
        (string) ($native_scope['world_id'] ?? ''),
        (int) ($native_scope['level_id'] ?? 0),
      );
      foreach (array_merge($reachable['up_districts'], $reachable['down_districts']) as $district_id => $district_level) {
        if (is_string($district_id) && (int) $district_level === $target_level) {
          $vertical_districts[$district_id] = TRUE;
        }
      }
    }
    while (($row = $rows->fetchAssoc()) !== FALSE) {
      $mapped_room = (string) $row['room_id'];
      $mapped_dungeon = (string) $row['dungeon_id'];
      $mapped_cell = strtolower(trim((string) $row['h3_index']));
      if ($mapped_cell === '') {
        continue;
      }
      if (!empty($native_scope['full_district']) && $district_r10 !== ''
        && !isset($vertical_districts[H3SpatialHelper::h3CellParent($mapped_cell, 10)])
        && H3SpatialHelper::h3CellParent($mapped_cell, 10) !== $district_r10) {
        continue;
      }
      if (isset($room_dungeons[$mapped_room]) && $room_dungeons[$mapped_room] !== $mapped_dungeon) {
        throw new \RuntimeException(sprintf('Campaign %d room %s belongs to multiple districts.', $campaign_id, $mapped_room));
      }
      $room_dungeons[$mapped_room] = $mapped_dungeon;
      if ($display_resolution === 9) {
        $district_cell = H3SpatialHelper::h3CellParent($mapped_cell, 9);
        $district_positions[$district_cell] ??= H3SpatialHelper::h3CellOffset($district_origin, $district_cell);
        $display_position = $district_positions[$district_cell];
      }
      else {
        $display_position = H3SpatialHelper::h3CellOffset($actor_h3, $mapped_cell);
      }
      $cells[$mapped_room][$mapped_cell] = implode(':', [
        (int) $row['source_q'],
        (int) $row['source_r'],
        $display_position['q'],
        $display_position['r'],
      ]);
    }
    if ($cells === []) {
      return NULL;
    }
    $room_ids = array_keys($cells);
    sort($room_ids, SORT_STRING);
    $adjacent_native_scope = $native_scope;
    $adjacent_native_scope['dungeon_ids'] = array_values($dungeon_ids);
    $adjacent_native_scope['cells_by_room'] = $cells;
    $adjacent_native_scope['room_dungeons'] = $room_dungeons;
    $adjacent_native_scope['level_id'] = $target_level;
    $adjacent_native_scope['adjacent_dungeon_ids'] = [];
    $rooms = $this->loadDistrictRooms($campaign_id, $room_ids, $adjacent_native_scope);
    $adjacent_scope = $this->movement->buildNativeH3MovementScope(
      $adjacent_native_scope,
      array_values($rooms),
      TRUE,
    );
    $adjacent_scope['block_elevation_threshold_cells'] = TRUE;
    $adjacent_scope['allow_target_elevation_transition'] = FALSE;
    $positions_by_h3 = [];
    foreach ($adjacent_scope['indexed_owners'] as $key => $owner) {
      [$q, $r] = array_map('intval', explode(':', (string) $key, 2));
      $positions_by_h3[$owner['h3_index_res14']] = ['q' => $q, 'r' => $r];
    }
    return [
      'scope' => $adjacent_scope,
      'positions_by_h3' => $positions_by_h3,
    ];
  }

  /**
   * Load active occupants on a campaign level.
   */
  private function loadLayerOccupants(int $campaign_id, int $actor_id, string $world_id, int $level_id): array {
    return $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['position_h3'])
      ->condition('campaign_id', $campaign_id)
      ->condition('id', $actor_id, '<>')
      ->condition('is_active', 1)
      ->condition('position_world_id', $world_id)
      ->condition('position_level_id', $level_id)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Transfer an elevated destination to its adjacent layer beyond threshold.
   */
  private function resolveElevationLayerTransition(
    int $campaign_id,
    string $target_h3,
    array $destination,
    array $movement_scope,
    array $native_scope,
  ): array {
    $level_id = $native_scope['level_id'] ?? NULL;
    $room_key = 'room:' . (string) $destination['room_id'];
    $local_hex = $movement_scope['rooms'][$room_key]['movement']['hex_lookup']
      [$destination['local_hex']['q'] . ':' . $destination['local_hex']['r']] ?? NULL;
    $elevation = $local_hex['elevation_ft'] ?? NULL;
    if (!is_numeric($elevation)) {
      return $destination;
    }

    $elevation = (float) $elevation;
    if ($elevation <= -self::LAYER_SWITCH_THRESHOLD_FT
      && is_int($level_id) && $level_id > PHP_INT_MIN) {
      $target_level = $level_id - 1;
    }
    elseif ($elevation >= self::LAYER_SWITCH_THRESHOLD_FT
      && is_int($level_id) && $level_id < PHP_INT_MAX) {
      $target_level = $level_id + 1;
    }
    else {
      return $destination;
    }
    if (($local_hex['terrain_type'] ?? NULL) !== 'stairs') {
      throw new \RuntimeException('Native level transition requires a stair threshold.');
    }

    $target_dungeon_ids = $native_scope['adjacent_dungeon_ids'][$target_level] ?? [];
    if ($target_dungeon_ids === []) {
      throw new \RuntimeException('Native level transition has no loaded destination district.');
    }

    $world_id = $native_scope['world_id'] ?? NULL;
    if (!is_string($world_id) || $world_id === '') {
      throw new \RuntimeException('Native layer transition is missing its world identity.');
    }
    if ($this->connectors === NULL) {
      throw new \RuntimeException('Native level transition requires canonical connector authority.');
    }
    $connection = $this->connectors->resolveCampaignLevelTransition(
      $campaign_id, $world_id, $level_id, $target_level, strtolower($target_h3),
      (array) ($native_scope['dungeon_ids'] ?? []), $target_dungeon_ids,
    );
    $destination_h3 = (string) $connection['h3_index_res14'];
    $target_position = $this->positions->findTuple(
      $campaign_id,
      $world_id,
      $target_level,
      $destination_h3,
    );
    if ($target_position === NULL || $target_position['dungeon_id'] !== $connection['dungeon_id']
      || $target_position['room_id'] !== $connection['room_id']
      || $target_position['q'] !== $connection['local_hex']['q']
      || $target_position['r'] !== $connection['local_hex']['r']) {
      throw new \RuntimeException(sprintf(
        'Level %d does not own target H3 %s.',
        $target_level,
        $destination_h3,
      ));
    }
    return [
      'room_id' => $target_position['room_id'],
      'local_hex' => ['q' => $target_position['q'], 'r' => $target_position['r']],
      'passable' => TRUE,
      'h3_index_res14' => $destination_h3,
      'dungeon_id' => $target_position['dungeon_id'],
      'level_id' => $target_level,
      'world_id' => $world_id,
    ];
  }

}
