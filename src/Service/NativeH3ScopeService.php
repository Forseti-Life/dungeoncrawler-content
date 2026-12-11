<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Support\H3ScopeBudget;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Resolves the authenticated player's native r11 loading neighborhood.
 */
class NativeH3ScopeService {

  public function __construct(
    private readonly Connection $database,
    private readonly CampaignAuthorizationService $authorization,
    private readonly CampaignRuntimeStateStore $runtimeState,
    private readonly EncounterStateService $encounters,
    private readonly CanonicalProjectionService $projection,
    private readonly NativeRoomPositionResolver $positions,
    private readonly NativeH3DistrictLoader $districts,
  ) {}

  /**
   * Builds a scope for a playable campaign actor, or NULL for a legacy room.
   *
   * @return array<string, mixed>|null
   *   Native H3 neighborhood and mapped cells, not a visibility grant.
   */
  public function forActor(
    int $campaign_id,
    string $dungeon_id,
    int $actor_id,
    int $uid,
    int $display_resolution = 14,
    ?H3ScopeBudget $budget = NULL,
    bool $follow_actor_dungeon = FALSE,
    bool $full_district = FALSE,
  ): ?array {
    if ($campaign_id <= 0 || $actor_id <= 0 || trim($dungeon_id) === '' || $uid <= 0) {
      throw new \InvalidArgumentException('H3 scope requires campaign, dungeon, actor, and user identities.');
    }
    if (!in_array($display_resolution, [9, 14], TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unsupported H3 display resolution %d.', $display_resolution));
    }
    $access = $this->authorization->buildCampaignAccessContext($campaign_id, $uid);
    $mode = ($access['current_mode'] ?? '') === 'gm' ? 'gm' : 'player';
    $principals = $this->authorization->listPlayablePrincipals($campaign_id, $uid, $mode);
    $allowed = array_filter($principals, static fn(array $principal): bool => (int) ($principal['character_id'] ?? 0) === $actor_id);
    if (count($allowed) !== 1 || !$this->authorization->canPlayAsCharacter($campaign_id, $uid, $actor_id)) {
      throw new AccessDeniedHttpException('The selected actor is not an authorized campaign principal.');
    }
    return $this->buildActorScope($campaign_id, $dungeon_id, $actor_id, $display_resolution, $budget, TRUE, $follow_actor_dungeon, $full_district);
  }

  /**
   * Builds a scope after the caller has authorized control of the actor.
   *
   * This internal path also supports non-player actors. It does not grant
   * visibility or movement authority; callers must enforce both separately.
   */
  public function forAuthorizedActor(
    int $campaign_id,
    string $dungeon_id,
    int $actor_id,
    int $display_resolution = 14,
    ?H3ScopeBudget $budget = NULL,
    bool $full_district = FALSE,
  ): ?array {
    if ($campaign_id <= 0 || $actor_id <= 0 || trim($dungeon_id) === '') {
      throw new \InvalidArgumentException('H3 scope requires campaign, dungeon, and actor identities.');
    }
    if (!in_array($display_resolution, [9, 14], TRUE)) {
      throw new \InvalidArgumentException(sprintf('Unsupported H3 display resolution %d.', $display_resolution));
    }
    return $this->buildActorScope($campaign_id, $dungeon_id, $actor_id, $display_resolution, $budget, FALSE, FALSE, $full_district);
  }

  /**
   * Build movement scope from an actor position already resolved by the caller.
   */
  public function forResolvedActor(
    int $campaign_id,
    array $actor_position,
    int $display_resolution = 14,
    ?H3ScopeBudget $budget = NULL,
    bool $full_district = FALSE,
  ): ?array {
    $required = ['id', 'instance_id', 'h3_index', 'dungeon_id', 'room_id', 'q', 'r', 'level_q', 'level_r'];
    foreach ($required as $key) {
      if (!array_key_exists($key, $actor_position)) {
        throw new \InvalidArgumentException(sprintf('Resolved actor scope is missing %s.', $key));
      }
    }
    return $this->buildActorScope(
      $campaign_id,
      (string) $actor_position['dungeon_id'],
      (int) $actor_position['id'],
      $display_resolution,
      $budget,
      FALSE,
      FALSE,
      $full_district,
      $actor_position,
    );
  }

  /**
   * Build the actor-centered native H3 scope.
   */
  private function buildActorScope(
    int $campaign_id,
    string $dungeon_id,
    int $actor_id,
    int $display_resolution,
    ?H3ScopeBudget $budget,
    bool $playable_only,
    bool $follow_actor_dungeon,
    bool $full_district = FALSE,
    ?array $resolved_actor = NULL,
  ): ?array {
    $dungeons = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['campaign_id', 'dungeon_id', 'world_id', 'level_id', 'map_context_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $dungeon_id)
      ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($dungeons) !== 1 || ($dungeons[0]['dungeon_id'] ?? NULL) !== $dungeon_id
      || (int) ($dungeons[0]['campaign_id'] ?? 0) !== $campaign_id) {
      throw new \RuntimeException(sprintf('Campaign %d dungeon %s is missing or ambiguous.', $campaign_id, $dungeon_id));
    }
    if ($resolved_actor !== NULL) {
      $actor = [
        'id' => (int) $resolved_actor['id'],
        'instance_id' => (string) $resolved_actor['instance_id'],
        'position_h3' => strtolower((string) $resolved_actor['h3_index']),
        'position_world_id' => (string) ($resolved_actor['world_id'] ?? ''),
        'position_level_id' => (int) ($resolved_actor['level_id'] ?? 0),
      ];
      $native = $resolved_actor;
    }
    else {
      $actor_query = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['id', 'instance_id', 'position_h3', 'position_world_id', 'position_level_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('id', $actor_id);
      if ($playable_only) {
        $actor_query->condition('is_active', 1)->condition('type', 'pc');
      }
      $actor = $actor_query->execute()->fetchAssoc();
      $h3 = strtolower(trim((string) ($actor['position_h3'] ?? '')));
      $native = $h3 !== '' ? (new NativeRoomPositionResolver($this->database))->findTuple(
        $campaign_id,
        (string) ($actor['position_world_id'] ?? ''),
        (int) ($actor['position_level_id'] ?? 0),
        $h3,
      ) : NULL;
    }
    $h3 = strtolower(trim((string) ($actor['position_h3'] ?? '')));
    if (trim((string) $actor['instance_id']) === '' || $h3 === '') {
      throw new \RuntimeException(sprintf('Campaign %d actor %d has no authoritative H3 position.', $campaign_id, $actor_id));
    }
    if (!is_array($native)) {
      throw new \RuntimeException(sprintf('Campaign %d actor %d H3 %s is unavailable.', $campaign_id, $actor_id, $h3));
    }
    $room_id = (string) $native['room_id'];
    $q = (int) $native['q'];
    $r = (int) $native['r'];

    $combat_position = FALSE;
    $game = $this->runtimeState->loadGameState($campaign_id);
    if ($resolved_actor === NULL && is_array($game) && strtolower((string) ($game['phase'] ?? '')) === 'encounter'
      && ($game['encounter_context']['mode'] ?? '') !== 'room_scene') {
      $encounter_id = (int) ($game['encounter_id'] ?? 0);
      $encounter = $encounter_id > 0 ? $this->encounters->tryGetState($encounter_id) : NULL;
      if (!is_array($encounter) || (int) ($encounter['campaign_id'] ?? 0) !== $campaign_id
        || ($encounter['status'] ?? '') !== 'active') {
        throw new \RuntimeException(sprintf('Campaign %d has an invalid active combat encounter.', $campaign_id));
      }
      $matches = [];
      foreach ((array) ($encounter['participants'] ?? []) as $participant) {
        if (is_array($participant) && $this->projection->findEncounterParticipantByEntityId(['participants' => [$participant]], (string) $actor['instance_id']) !== NULL) {
          $matches[] = $participant;
        }
      }
      if (count($matches) > 1) {
        throw new \RuntimeException(sprintf('Campaign %d actor %d has ambiguous combat positions.', $campaign_id, $actor_id));
      }
      if ($matches !== []) {
        $combat_h3 = strtolower(trim((string) ($matches[0]['position_h3'] ?? '')));
        $combat_map_id = trim((string) ($encounter['map_id'] ?? ''));
        if ($combat_map_id === '') {
          throw new \RuntimeException(sprintf('Campaign %d encounter %d has no authoritative combat map.', $campaign_id, $encounter_id));
        }
        $combat_native = $combat_h3 !== '' ? (new NativeRoomPositionResolver($this->database))->findH3(
          $campaign_id,
          $combat_h3,
          [$combat_map_id],
        ) : NULL;
        if (($encounter['map_id'] ?? '') !== $dungeon_id
          || !is_array($combat_native)) {
          throw new \RuntimeException(sprintf('Campaign %d actor %d has an invalid combat map position.', $campaign_id, $actor_id));
        }
        $room_id = (string) $encounter['room_id'];
        $q = (int) $combat_native['q'];
        $r = (int) $combat_native['r'];
        $combat_position = TRUE;
      }
    }

    $position = [
      'h3_index' => $h3,
      'dungeon_id' => (string) $native['dungeon_id'],
      'room_id' => $room_id,
      'q' => $q,
      'r' => $r,
      'level_q' => (int) $native['level_q'],
      'level_r' => (int) $native['level_r'],
    ];
    if ($position['dungeon_id'] !== $dungeon_id) {
      if ($combat_position) {
        throw new \RuntimeException(sprintf('Campaign %d actor %d has a combat position outside encounter map %s.', $campaign_id, $actor_id, $dungeon_id));
      }
      $actor_dungeons = $this->database->select('dc_campaign_maps', 'd')
        ->fields('d', ['campaign_id', 'dungeon_id', 'world_id', 'level_id', 'map_context_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('dungeon_id', $position['dungeon_id'])
        ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($actor_dungeons) !== 1 || (int) $actor_dungeons[0]['campaign_id'] !== $campaign_id) {
        throw new \RuntimeException(sprintf('Campaign %d actor dungeon %s is missing or ambiguous.', $campaign_id, $position['dungeon_id']));
      }
      $requested_context = trim((string) ($dungeons[0]['map_context_id'] ?? ''));
      if ($requested_context === ''
        || $requested_context !== trim((string) ($actor_dungeons[0]['map_context_id'] ?? ''))) {
        throw new AccessDeniedHttpException('The actor is not in the requested map context.');
      }
      $dungeon_id = $position['dungeon_id'];
      $dungeons = $actor_dungeons;
    }
    $cell = $position['h3_index'];
    $district_origin = H3SpatialHelper::h3CellParent($cell, 9);
    $center = H3SpatialHelper::h3CellCenterIndex($cell, 11);
    $chunks = H3SpatialHelper::r11ChunkAndNeighbors($center);
    $budget ??= new H3ScopeBudget();
    $scoped_dungeons = $this->scopedDungeonIds(
      $campaign_id,
      $dungeon_id,
      $dungeons[0],
      $chunks,
    );
    $dungeon_ids = $scoped_dungeons['current'];
    $district_r10 = H3SpatialHelper::h3CellParent($cell, 10);
    $query = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['dungeon_id', 'room_id', 'h3_index', 'h3_chunk_res11', 'source_q', 'source_r'])
      ->condition('dungeon_id', $dungeon_ids, 'IN')
      ->condition('cell_role', 'room_hex')
      ->condition('h3_resolution', 14);
    if (!$full_district) {
      $query->condition('h3_chunk_res11', $chunks, 'IN');
    }
    $rows = $query
      ->range(0, H3ScopeBudget::MAX_GEOMETRIES + 1)
      ->execute();
    $cells = [];
    $room_dungeons = [];
    $district_positions = [];
    while (($row = $rows->fetchAssoc()) !== FALSE) {
      $budget->reserve(geometries: 1, bindings: 1);
      $mapped_room = (string) $row['room_id'];
      $mapped_cell = strtolower((string) $row['h3_index']);
      if ($full_district
        && H3SpatialHelper::h3CellParent($mapped_cell, 10) !== $district_r10) {
        continue;
      }
      if ($row['h3_chunk_res11'] !== H3SpatialHelper::h3CellCenterIndex($mapped_cell, 11)) {
        throw new \RuntimeException(sprintf('Campaign %d room %s has an invalid chunk for H3 cell %s.', $campaign_id, $mapped_room, $mapped_cell));
      }
      $mapped_dungeon = (string) $row['dungeon_id'];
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
        $display_position = H3SpatialHelper::h3CellOffset($cell, $mapped_cell);
      }
      $cells[$mapped_room][$mapped_cell] = implode(':', [
        (int) $row['source_q'],
        (int) $row['source_r'],
        $display_position['q'],
        $display_position['r'],
      ]);
    }
    return [
      'dungeon_id' => $dungeon_id,
      'room_id' => $room_id,
      'actor_instance_id' => (string) $actor['instance_id'],
      'q' => $q,
      'r' => $r,
      'level_q' => $position['level_q'],
      'level_r' => $position['level_r'],
      'h3_index_res14' => $cell,
      'h3_chunk_res11' => $center,
      'chunks' => $chunks,
      'district_r10' => $district_r10,
      'district_hex_count' => count($cells) > 0
        ? array_sum(array_map('count', $cells))
        : 0,
      'full_district' => $full_district,
      'level_id' => $scoped_dungeons['level_id'],
      'world_id' => $scoped_dungeons['world_id'],
      'map_context_id' => $scoped_dungeons['map_context_id'],
      'dungeon_ids' => $dungeon_ids,
      'adjacent_dungeon_ids' => $scoped_dungeons['adjacent'],
      'display_resolution' => $display_resolution,
      'cells_by_room' => $cells,
      'room_dungeons' => $room_dungeons,
    ];
  }

  /**
   * Decode the indexed level and display coordinates of a scoped cell.
   *
   * @return array{int, int, int, int}
   *   Level q/r followed by display q/r.
   */
  public static function cellCoordinates(string $mapping): array {
    if (!preg_match('/^-?\d+:-?\d+:-?\d+:-?\d+$/D', $mapping)) {
      throw new \UnexpectedValueException('Native H3 scoped cell has invalid coordinates.');
    }
    return array_map('intval', explode(':', $mapping));
  }

  /**
   * Select already-copied districts explicitly sharing this map identity.
   *
   * @return array{
   *   level_id:int,
   *   current:array<int,string>,
   *   adjacent:array<int,array<int,string>>
   * }
   *   Current-level districts and immediate neighboring layer districts.
   */
  private function scopedDungeonIds(int $campaign_id, string $dungeon_id, array $map, array $chunks): array {
    $identity = $this->mapRowIdentity($map);
    if ($identity === NULL) {
      return ['level_id' => 0, 'world_id' => NULL, 'map_context_id' => NULL, 'current' => [$dungeon_id], 'adjacent' => []];
    }

    $levels = self::adjacentLayerLevels($identity['level_id']);
    $ids = [$identity['level_id'] => [$dungeon_id => TRUE]];
    $rows = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['campaign_id', 'dungeon_id', 'world_id', 'level_id', 'map_context_id'])
      ->condition('campaign_id', $campaign_id)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $counts = array_count_values(array_column($rows, 'dungeon_id'));
    foreach ($rows as $row) {
      if ((int) $row['campaign_id'] !== $campaign_id) {
        continue;
      }
      $candidate_identity = $this->mapRowIdentity($row);
      if ($candidate_identity !== NULL
        && $candidate_identity['world_id'] === $identity['world_id']
        && in_array($candidate_identity['level_id'], $levels, TRUE)
        && $candidate_identity['map_context_id'] === $identity['map_context_id']) {
        if ($counts[$row['dungeon_id']] !== 1) {
          throw new \RuntimeException(sprintf('Campaign %d dungeon %s is missing or ambiguous.', $campaign_id, $row['dungeon_id']));
        }
        $ids[$candidate_identity['level_id']][(string) $row['dungeon_id']] = TRUE;
      }
    }
    $current = array_keys($ids[$identity['level_id']] ?? []);
    $adjacent = [];
    foreach ($ids as $level_id => $level_dungeons) {
      if ($level_id !== $identity['level_id']) {
        $adjacent[$level_id] = array_keys($level_dungeons);
      }
    }
    ksort($adjacent, SORT_NUMERIC);
    return [
      'level_id' => $identity['level_id'],
      'world_id' => $identity['world_id'],
      'map_context_id' => $identity['map_context_id'],
      'current' => $current,
      'adjacent' => $adjacent,
    ];
  }

  /**
   * Resolve the current and immediately neighboring signed layers.
   *
   * @return list<int>
   *   Current level plus its existing integer neighbors in ascending order.
   */
  private static function adjacentLayerLevels(int $level_id): array {
    $levels = [];
    if ($level_id > PHP_INT_MIN) {
      $levels[] = $level_id - 1;
    }
    $levels[] = $level_id;
    if ($level_id < PHP_INT_MAX) {
      $levels[] = $level_id + 1;
    }
    return $levels;
  }

  /**
   * Read the shared map identity from a campaign district.
   */
  public static function mapContextId(string $dungeon_data): ?string {
    $data = json_decode($dungeon_data, TRUE, 512, JSON_THROW_ON_ERROR);
    $context = $data['hex_map']['metadata']['canonical_metadata']['map_context_id'] ?? NULL;
    return is_string($context) && $context !== '' ? $context : NULL;
  }

  /**
   * Read and validate canonical district identity from a runtime dungeon.
   *
   * A missing context denotes an ungrouped map. World and level identity are
   * still validated when present, but only maps with a context are grouped.
   *
   * @return array{world_id:string,level_id:int,map_context_id:string}|null
   *   Canonical map identity, or NULL for a map without an authored context.
   */
  private static function mapIdentity(string $dungeon_data): ?array {
    $data = json_decode($dungeon_data, TRUE, 512, JSON_THROW_ON_ERROR);
    $metadata = $data['hex_map']['metadata']['canonical_metadata'] ?? NULL;
    if (!is_array($metadata)) {
      return NULL;
    }

    $has_world = array_key_exists('world_id', $metadata);
    $has_level = array_key_exists('level_id', $metadata);
    $has_context = array_key_exists('map_context_id', $metadata);
    if (!$has_world && !$has_level && !$has_context) {
      return NULL;
    }
    $world_id = $metadata['world_id'] ?? NULL;
    $level_id = $metadata['level_id'] ?? NULL;
    $context = $has_context ? $metadata['map_context_id'] : '';
    if (($has_world !== $has_level)
      || ($has_world && (!is_string($world_id) || trim($world_id) === '' || trim($world_id) !== $world_id))
      || ($has_level && !is_int($level_id))
      || ($has_context && (!is_string($context) || trim($context) !== $context))) {
      throw new \RuntimeException('Campaign district has an invalid canonical H3 world, signed integer level, or map context identity.');
    }
    if (!$has_world && $context !== '') {
      throw new \RuntimeException('Campaign district has a map context without its canonical H3 world and level identity.');
    }
    if (!$has_world || $context === '') {
      return NULL;
    }
    return [
      'world_id' => $world_id,
      'level_id' => $level_id,
      'map_context_id' => $context,
    ];
  }

  private function mapRowIdentity(array $map): ?array {
    $world_id = $map['world_id'] ?? NULL;
    $level_id = $map['level_id'] ?? NULL;
    $map_context_id = $map['map_context_id'] ?? NULL;
    if (!is_string($world_id) || trim($world_id) !== $world_id || $world_id === ''
      || (!is_int($level_id) && !is_numeric($level_id))
      || !is_string($map_context_id) || trim($map_context_id) !== $map_context_id || $map_context_id === '') {
      return NULL;
    }
    return [
      'world_id' => $world_id,
      'level_id' => (int) $level_id,
      'map_context_id' => $map_context_id,
    ];
  }

  /**
   * Accept database integers and integer strings without coercing other types.
   */
  private function integerCoordinate(mixed $value): int|false {
    return is_int($value) || is_string($value)
      ? filter_var($value, FILTER_VALIDATE_INT)
      : FALSE;
  }

}
