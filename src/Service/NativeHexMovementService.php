<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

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
    private readonly ConnectorDefinitionService $connectors,
    private readonly ?PublishedDistrictCopyService $districtCopies = NULL,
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
    );
    $mark('native_scope');
    if ($native_scope === NULL
      || ($native_scope['h3_index_res14'] ?? NULL) !== (string) $authoritative_position['h3_index']
      || ($native_scope['level_q'] ?? NULL) !== (int) $authoritative_position['level_q']
      || ($native_scope['level_r'] ?? NULL) !== (int) $authoritative_position['level_r']) {
      throw new \RuntimeException('Native movement scope does not match the actor hex.');
    }
    $room_ids = array_keys($native_scope['cells_by_room']);
    sort($room_ids, SORT_STRING);
    if ($room_ids === []) {
      throw new \RuntimeException('Native movement scope has no loaded hexes.');
    }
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
      return ['error' => 'The destination hex is not loaded.'];
    }
    $target_owner = $scope['indexed_owners'][$target['q'] . ':' . $target['r']] ?? NULL;
    $scope['allow_target_elevation_transition'] = is_array($target_owner)
      && abs((float) ($target_owner['elevation_ft'] ?? 0)) >= self::LAYER_SWITCH_THRESHOLD_FT;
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
    $from = ['q' => 0, 'r' => 0];
    $route = $this->movement->findMovementPath($from, $target, $scope, $max_distance, $occupied, $diagonal_count, $movement_type);
    $mark('pathfinding');
    if (isset($route['error'])) {
      return $route;
    }
    $destination = $this->movement->resolveLevelMovementDestination($target, $scope);
    if ($destination === NULL || !$destination['passable']) {
      throw new \RuntimeException('Native movement destination changed while planning.');
    }
    $destination['world_id'] = $native_scope['world_id'] ?? NULL;
    $destination['level_id'] = $native_scope['level_id'] ?? NULL;
    $destination = $this->resolveElevationLayerTransition($campaign_id, $target_h3, $destination, $scope, $native_scope);
    $mark('elevation_transition');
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
   * Transfer an elevated destination to its adjacent layer beyond threshold.
   */
  private function findStairThresholdH3(
    array $target,
    array $movement_scope,
    int $campaign_id,
    string $world_id,
    int $from_level,
    int $to_level,
  ): ?string {
    $q = $target['q'] ?? NULL;
    $r = $target['r'] ?? NULL;
    if (!is_int($q) || !is_int($r)) {
      return NULL;
    }
    $owners = $movement_scope['indexed_owners'] ?? [];
    $rooms = $movement_scope['rooms'] ?? [];
    if (!is_array($owners) || !is_array($rooms)) {
      return NULL;
    }
    $directions = [[1,0],[1,-1],[0,-1],[-1,0],[-1,1],[0,1]];
    foreach ($directions as [$dq, $dr]) {
      $owner = $owners[($q + $dq) . ':' . ($r + $dr)] ?? NULL;
      if (!is_array($owner)) {
        continue;
      }
      $roomKey = (string) ($owner['room_key'] ?? '');
      $local = $owner['local_hex'] ?? NULL;
      if ($roomKey === '' || !is_array($local)) {
        continue;
      }
      $hexLookup = $rooms[$roomKey]['movement']['hex_lookup'] ?? [];
      $hex = $hexLookup[(int) $local['q'] . ':' . (int) $local['r']] ?? NULL;
      $elevation = is_array($hex) ? (float) ($hex['elevation_ft'] ?? 0) : NULL;
      $terrain = is_array($hex) ? strtolower((string) ($hex['terrain_type'] ?? '')) : '';
      if ($elevation !== NULL
        && $elevation <= -10
        && in_array($terrain, ['stairs', 'stairs_up', 'stairs_down'], TRUE)) {
        $h3 = strtolower(trim((string) ($owner['h3_index_res14'] ?? '')));
        if ($h3 !== '') {
          return $h3;
        }
      }
    }
    $owner = $this->database->select('dc_campaign_connections', 'c')
      ->fields('c', ['from_h3_index_res14'])
      ->condition('campaign_id', $campaign_id)
      ->condition('world_id', $world_id)
      ->condition('from_level_id', $from_level)
      ->condition('to_level_id', $to_level)
      ->condition('kind', 'stairs')
      ->condition('is_passable', 1)
      ->execute()
      ->fetchCol();
    $unique = [];
    foreach ($owner as $h3) {
      $h3 = strtolower(trim((string) $h3));
      if ($h3 !== '') {
        $unique[$h3] = TRUE;
      }
    }
    if (count($unique) === 1) {
      return (string) array_key_first($unique);
    }
    return NULL;
  }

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

    $target_dungeon_ids = $native_scope['adjacent_dungeon_ids'][$target_level] ?? [];
    if (!is_array($target_dungeon_ids) || $target_dungeon_ids === []) {
      if ($this->districtCopies !== NULL) {
        $this->districtCopies->queueAdjacentDistrictCopiesForRuntime(
          $campaign_id,
          (string) ($native_scope['dungeon_id'] ?? ''),
        );
      }
      throw new \RuntimeException(sprintf(
        'district_transition_loading: Native layer transition to level %d is loading its destination district.',
        $target_level,
      ));
    }

    $world_id = $native_scope['world_id'] ?? NULL;
    if (!is_string($world_id) || $world_id === '') {
      throw new \RuntimeException('Native layer transition is missing its world identity.');
    }
    $source_h3 = $target_h3;
    $transition = NULL;
    try {
      $transition = $this->connectors->resolveCampaignLevelTransition(
        $campaign_id,
        $world_id,
        $level_id,
        $target_level,
        $source_h3,
        array_values(array_filter((array) ($native_scope['dungeon_ids'] ?? []), 'is_string')),
        $target_dungeon_ids,
      );
    }
    catch (\RuntimeException $exception) {
      $source_h3 = $this->findStairThresholdH3(
        $destination['local_hex'] ?? [],
        $movement_scope,
        $campaign_id,
        $world_id,
        $level_id,
        $target_level,
      );
      if ($source_h3 === NULL) {
        throw $exception;
      }
      $transition = $this->connectors->resolveCampaignLevelTransition(
        $campaign_id,
        $world_id,
        $level_id,
        $target_level,
        $source_h3,
        array_values(array_filter((array) ($native_scope['dungeon_ids'] ?? []), 'is_string')),
        $target_dungeon_ids,
      );
    }
    $destination_h3 = (string) $transition['h3_index_res14'];
    $target_position = $this->positions->findH3($campaign_id, $destination_h3, $target_dungeon_ids);
    if ($target_position === NULL) {
      throw new \RuntimeException(sprintf(
        'Stair connector %s targets unloaded H3 floor %s.',
        $transition['connection_id'],
        $destination_h3,
      ));
    }
    if ($target_position['dungeon_id'] !== $transition['dungeon_id']) {
      throw new \RuntimeException(sprintf(
        'Stair connector %s destination dungeon does not own mapped H3 %s.',
        $transition['connection_id'],
        $destination_h3,
      ));
    }
    $target_hexes = $this->positions->nativeRoomHexes($campaign_id, $target_position['room_id']);
    if ($target_hexes === NULL) {
      throw new \RuntimeException(sprintf('Adjacent-layer room %s has no native H3 floor layout.', $target_position['room_id']));
    }
    $matching_hexes = array_values(array_filter($target_hexes, static fn($hex): bool =>
      is_array($hex)
      && is_int($hex['q'] ?? NULL)
      && is_int($hex['r'] ?? NULL)
      && strtolower((string) ($hex['h3_index_res14'] ?? '')) === $destination_h3
    ));
    if (count($matching_hexes) !== 1) {
      throw new \RuntimeException(sprintf('Adjacent-layer room %s has no unique local floor for H3 cell %s.', $target_position['room_id'], $destination_h3));
    }
    $target_hex = $matching_hexes[0];
    $target_room_scope = $this->movement->buildMovementScope([
      'active_room_id' => $target_position['room_id'],
      'rooms' => [$target_position['room_id'] => ['hexes' => $target_hexes]],
    ]);
    if (!$this->movement->isPassable(['q' => $target_hex['q'], 'r' => $target_hex['r']], $target_room_scope)) {
      throw new \RuntimeException(sprintf(
        'Stair connector %s targets impassable H3 floor %s.',
        $transition['connection_id'],
        $destination_h3,
      ));
    }

    return [
      'room_id' => $target_position['room_id'],
      'local_hex' => ['q' => $target_hex['q'], 'r' => $target_hex['r']],
      'passable' => TRUE,
      'h3_index_res14' => $destination_h3,
      'dungeon_id' => $target_position['dungeon_id'],
      'level_id' => $target_level,
      'world_id' => $world_id,
      'connection_id' => (string) $transition['connection_id'],
    ];
  }

}
