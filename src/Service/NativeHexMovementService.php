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
  ) {}

  /**
   * Lock active room actors in a consistent order for movement and occupancy.
   */
  public function lockActiveActors(int $campaign_id): array {
    return CampaignActorLock::acquire($this->database, $campaign_id);
  }

  /**
   * Plan an authorized actor's movement using locked campaign hex state.
   *
   * The caller owns the transaction and persists the resulting placement.
   */
  public function planMove(
    int $campaign_id,
    string $actor_id,
    string $target_h3,
    int $max_distance,
    string $movement_type = 'land',
    int $diagonal_count = 0,
    ?array $participant = NULL,
  ): array {
    $this->expandNativeH3MemoryBudget();
    if (!$this->database->inTransaction()) {
      throw new \LogicException('Native hex movement requires a transaction.');
    }
    if ($campaign_id <= 0 || $actor_id === '' || $target_h3 === '') {
      throw new \InvalidArgumentException('Native hex movement requires campaign, actor and target identities.');
    }
    $occupants = $this->lockActiveActors($campaign_id);
    $actors = array_values(array_filter($occupants, static fn(array $actor): bool => (string) $actor['instance_id'] === $actor_id));
    if (count($actors) !== 1
      || trim((string) ($actors[0]['position_h3'] ?? '')) === '') {
      throw new \DomainException('The actor has no valid hex position.');
    }
    $actor = $actors[0];
    $authoritative_position = $this->positions->findH3(
      $campaign_id,
      strtolower((string) $actor['position_h3']),
    );
    if ($authoritative_position === NULL) {
      throw new \DomainException('The actor has no valid hex position.');
    }
    $position = $this->positions->resolveWithDungeon(
      $campaign_id,
      (string) $authoritative_position['room_id'],
      (int) $authoritative_position['q'],
      (int) $authoritative_position['r'],
      (string) $authoritative_position['dungeon_id']
    );
    if ($position === NULL || strtolower((string) $actor['position_h3']) !== $position['h3_index']) {
      throw new \DomainException('The actor has no valid hex position.');
    }
    $native_scope = $this->scopes->forAuthorizedActor($campaign_id, $position['dungeon_id'], (int) $actor['id']);
    if ($native_scope === NULL
      || ($native_scope['h3_index_res14'] ?? NULL) !== $position['h3_index']
      || ($native_scope['level_q'] ?? NULL) !== $position['level_q']
      || ($native_scope['level_r'] ?? NULL) !== $position['level_r']) {
      throw new \RuntimeException('Native movement scope does not match the actor hex.');
    }
    if ((string) ($actor['position_world_id'] ?? '') !== (string) ($native_scope['world_id'] ?? '')
      || (int) ($actor['position_level_id'] ?? 0) !== (int) ($native_scope['level_id'] ?? 0)) {
      throw new \RuntimeException('Native movement actor layer does not match its H3 scope.');
    }
    $room_ids = array_keys($native_scope['cells_by_room']);
    sort($room_ids, SORT_STRING);
    if ($room_ids === []) {
      throw new \RuntimeException('Native movement scope has no loaded hexes.');
    }
    $rows = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id', 'layout_data', 'contents_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_ids, 'IN')
      ->orderBy('room_id')
      ->forUpdate()->execute();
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
    $scope = $this->movement->buildNativeH3MovementScope($native_scope, array_values($rooms), TRUE);
    unset($rooms);
    if ($participant !== NULL) {
      $scope['participant'] = $participant;
    }
    $target_h3 = strtolower($target_h3);
    $target = NULL;
    $needed_cells = [$position['h3_index'] => TRUE, $target_h3 => TRUE];
    foreach ($occupants as $occupant) {
      if ((string) $occupant['instance_id'] !== $actor_id) {
        $needed_cells[strtolower((string) ($occupant['position_h3'] ?? ''))] = TRUE;
      }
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
    if (($positions_by_h3[$position['h3_index']] ?? NULL) !== ['q' => 0, 'r' => 0]) {
      throw new \RuntimeException('Native movement scope is missing the actor hex.');
    }
    if ($target === NULL) {
      return ['error' => 'The destination hex is not loaded.'];
    }
    $occupied = [];
    foreach ($occupants as $occupant) {
      if ((string) $occupant['instance_id'] === $actor_id) {
        continue;
      }
      if ((string) ($occupant['position_world_id'] ?? '') !== (string) ($native_scope['world_id'] ?? '')
        || (int) ($occupant['position_level_id'] ?? 0) !== (int) ($native_scope['level_id'] ?? 0)) {
        continue;
      }
      $cell = strtolower((string) ($occupant['position_h3'] ?? ''));
      if ($cell === '' && isset($native_scope['cells_by_room'][$occupant['location_ref']])) {
        throw new \RuntimeException('An active actor in the movement scope has no hex position.');
      }
      if (isset($positions_by_h3[$cell])) {
        $occupied[] = $positions_by_h3[$cell];
      }
    }
    $from = ['q' => 0, 'r' => 0];
    $route = $this->movement->findMovementPath($from, $target, $scope, $max_distance, $occupied, $diagonal_count, $movement_type);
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
    return $route + ['destination' => $destination];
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
    if ($elevation < -self::LAYER_SWITCH_THRESHOLD_FT
      && is_int($level_id) && $level_id > PHP_INT_MIN) {
      $target_level = $level_id - 1;
    }
    elseif ($elevation > self::LAYER_SWITCH_THRESHOLD_FT
      && is_int($level_id) && $level_id < PHP_INT_MAX) {
      $target_level = $level_id + 1;
    }
    else {
      return $destination;
    }

    $target_dungeon_ids = $native_scope['adjacent_dungeon_ids'][$target_level] ?? [];
    if (!is_array($target_dungeon_ids) || $target_dungeon_ids === []) {
      throw new \RuntimeException(sprintf('Native layer transition to level %d has no loaded destination district.', $target_level));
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
