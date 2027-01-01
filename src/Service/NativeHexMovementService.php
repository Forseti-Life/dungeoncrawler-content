<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Resolves movement against the actor's loaded native hexes.
 */
class NativeHexMovementService {

  public function __construct(
    private readonly Connection $database,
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
    ?array $client_h3_path = NULL,
    ?array $client_destination = NULL,
    ?array $client_path_steps = NULL,
  ): array {
    if ($client_h3_path !== NULL) {
      return $this->acceptClientPath(
        $campaign_id,
        $actor_id,
        $target_h3,
        $actor_position,
        $client_h3_path,
        $client_destination,
        $client_path_steps,
      );
    }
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
      full_district: TRUE,
      additional_h3_cells: [$target_h3],
      refresh_streaming: FALSE,
    );
    $mark('native_scope');
    if ($native_scope === NULL) {
      throw new \RuntimeException('Native movement scope does not match the actor hex.');
    }
    $vertical_transition = NULL;
    if ($this->connectors instanceof ConnectorDefinitionService) {
      foreach ((array) ($native_scope['adjacent_dungeon_ids'] ?? []) as $target_level => $target_dungeon_ids) {
        $target_level = (int) $target_level;
        if ($target_level === (int) $actor_position['level_id'] || $target_dungeon_ids === []) {
          continue;
        }
        $candidate = $this->connectors->resolveCampaignLevelTransition(
          $campaign_id,
          (string) $actor_position['world_id'],
          (int) $actor_position['level_id'],
          $target_level,
          strtolower($target_h3),
          array_values((array) ($native_scope['dungeon_ids'] ?? [])),
          array_values((array) $target_dungeon_ids),
          FALSE,
        );
        if ($candidate !== NULL) {
          $vertical_transition = $candidate;
          break;
        }
      }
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
      return [
        'error' => 'The destination hex is not available in the published gameplay scope.',
        'code' => 'destination_not_indexed',
        'retryable' => FALSE,
        'retryAfter' => NULL,
        'district' => $district,
      ];
    }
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
    $destination = $vertical_transition ?? $this->movement->resolveLevelMovementDestination($target, $scope);
    if ($destination === NULL) {
      throw new \RuntimeException('Native movement destination changed while planning.');
    }
    if ($vertical_transition !== NULL) {
      $allowed_modes = (array) ($vertical_transition['requirements_data']['allowed_movement_modes'] ?? []);
      if ($allowed_modes !== [] && !in_array($movement_type, array_map('strval', $allowed_modes), TRUE)) {
        return [
          'error' => sprintf(
            'The elevation transition requires %s movement.',
            implode(' or ', array_map('strval', $allowed_modes)),
          ),
          'code' => 'vertical_transition_capability_required',
          'retryable' => FALSE,
          'connector_id' => $vertical_transition['connection_id'] ?? NULL,
        ];
      }
      $destination['passable'] = TRUE;
    }
    elseif (!$destination['passable']) {
      throw new \RuntimeException('Native movement destination changed while planning.');
    }
    $destination['world_id'] = $native_scope['world_id'] ?? NULL;
    $destination['level_id'] = $vertical_transition['level_id']
      ?? $native_scope['level_id']
      ?? NULL;
    if ($vertical_transition !== NULL) {
      $destination['transition_kind'] = $vertical_transition['kind'] ?? NULL;
      $destination['connector_id'] = $vertical_transition['connection_id'] ?? NULL;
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
   * Accept the client-calculated path and resolve only its destination tuple.
   */
  private function acceptClientPath(
    int $campaign_id,
    string $actor_id,
    string $target_h3,
    array $actor_position,
    array $client_h3_path,
    ?array $client_destination,
    ?array $client_path_steps,
  ): array {
    $target_h3 = strtolower(trim($target_h3));
    $normalized_path = [];
    foreach ($client_h3_path as $step) {
      if (!is_string($step)) {
        throw new \InvalidArgumentException('Client movement path entries must be H3 strings.');
      }
      $h3 = strtolower(trim($step));
      if (!preg_match('/^[0-9a-f]{15}$/', $h3)) {
        throw new \InvalidArgumentException('Client movement path contains an invalid H3 cell.');
      }
      $normalized_path[] = $h3;
    }
    if ($normalized_path === [] || end($normalized_path) !== $target_h3) {
      throw new \InvalidArgumentException('Client movement path must end at targetH3.');
    }
    $structured_steps = NULL;
    if ($client_path_steps !== NULL) {
      $structured_steps = $this->normalizeClientPathSteps(
        $normalized_path,
        $client_path_steps,
      );
      $last_step = end($structured_steps);
      $destination_world_id = (string) ($last_step['worldId'] ?? '');
      $destination_level_id = (int) ($last_step['levelId'] ?? 0);
    }
    $destination_world_id ??= trim((string) ($client_destination['worldId'] ?? ($actor_position['world_id'] ?? '')));
    $destination_level_id ??= array_key_exists('levelId', (array) $client_destination)
      ? (int) $client_destination['levelId']
      : (int) ($actor_position['level_id'] ?? 0);
    $destination = $this->normalizeClientDestination(
      $target_h3,
      $destination_world_id,
      $destination_level_id,
      $client_destination,
    );
    if ($destination === NULL) {
      $destination = (new NativeRoomPositionResolver($this->database))->findTuple(
          $campaign_id,
          $destination_world_id,
          $destination_level_id,
          $target_h3,
        );
    }
    if ($destination === NULL) {
      return [
        'error' => 'The destination hex is not available in the authoritative position index.',
        'code' => 'destination_not_indexed',
        'retryable' => FALSE,
        'retryAfter' => NULL,
      ];
    }
    $destination['h3_index_res14'] = $target_h3;
    $destination['world_id'] = $destination_world_id;
    $destination['level_id'] = $destination_level_id;
    $destination['passable'] = TRUE;
    return [
      'path' => [],
      'h3_path' => array_map(
        static fn(string $h3): array => ['h3_index_res14' => $h3],
        $normalized_path,
      ),
      'path_steps' => $structured_steps,
      'destination' => $destination,
      'stage_timings_ms' => ['client_path_accept_ms' => 0.0],
    ];
  }

  /**
   * Use the loaded canonical tuple when the client provides it completely.
   */
  private function normalizeClientDestination(
    string $target_h3,
    string $world_id,
    int $level_id,
    ?array $destination,
  ): ?array {
    if (!is_array($destination)
      || !is_string($destination['dungeonId'] ?? NULL)
      || trim($destination['dungeonId']) === ''
      || !is_string($destination['roomId'] ?? NULL)
      || trim($destination['roomId']) === ''
      || !is_int($destination['q'] ?? NULL)
      || !is_int($destination['r'] ?? NULL)) {
      return NULL;
    }
    return [
      'h3_index' => $target_h3,
      'dungeon_id' => trim($destination['dungeonId']),
      'room_id' => trim($destination['roomId']),
      'q' => (int) $destination['q'],
      'r' => (int) $destination['r'],
      'level_q' => (int) $destination['q'],
      'level_r' => (int) $destination['r'],
      'world_id' => $world_id,
      'level_id' => $level_id,
    ];
  }

  /**
   * Validate a client-planned route without replacing it with a server route.
   */
  private function normalizeClientPathSteps(
    array $normalized_path,
    array $path_steps,
  ): array {
    if (!array_is_list($path_steps) || count($path_steps) !== count($normalized_path)) {
      throw new \InvalidArgumentException('Client movement path_steps must match path.');
    }
    $normalized = [];
    foreach ($path_steps as $index => $step) {
      if (!is_array($step)
        || strtolower(trim((string) ($step['h14'] ?? ''))) !== $normalized_path[$index]
        || !is_int($step['levelId'] ?? NULL)
        || !is_string($step['worldId'] ?? NULL)
        || trim($step['worldId']) === '') {
        throw new \InvalidArgumentException('Client movement path step does not match the requested path.');
      }
      $normalized[] = [
        'h14' => $normalized_path[$index],
        'levelId' => $step['levelId'],
        'worldId' => trim($step['worldId']),
      ];
    }
    return $normalized;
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
      'generating' => 'district_generating',
      'queued' => 'district_queued',
      'failed' => 'district_failed',
      'blocked' => 'district_blocked',
      'missing' => 'district_missing',
    ];
    $default_messages = [
      'loading' => 'The destination district is loading. Try this move again shortly.',
      'generating' => \Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException::MESSAGE,
      'queued' => 'The destination district is queued. Try this move again shortly.',
      'failed' => 'The destination district failed to generate.',
      'blocked' => 'The destination district is blocked.',
      'missing' => 'No canonical district package exists for the destination.',
    ];
    $retryable = (bool) ($district['retryable'] ?? in_array($status, ['loading', 'generating', 'queued', 'failed'], TRUE));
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

}
