<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobBusyException;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictJobLedger;
use Drupal\dungeoncrawler_content\Support\H3ScopeBudget;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Psr\Log\LoggerInterface;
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
    private readonly ?DistrictJobLedger $jobs = NULL,
    private readonly ?PublishedDistrictCopyService $copies = NULL,
    private readonly ?LoggerInterface $logger = NULL,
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
    bool $include_geometry = TRUE,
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
    return $this->buildActorScope(
      $campaign_id,
      $dungeon_id,
      $actor_id,
      $display_resolution,
      $budget,
      TRUE,
      $follow_actor_dungeon,
      $full_district,
      NULL,
      [],
      FALSE,
      $include_geometry,
    );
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
    return $this->buildActorScope(
      $campaign_id,
      $dungeon_id,
      $actor_id,
      $display_resolution,
      $budget,
      FALSE,
      FALSE,
      $full_district,
      NULL,
      [],
      FALSE,
    );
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
    array $additional_h3_cells = [],
    bool $refresh_streaming = FALSE,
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
      $additional_h3_cells,
      $refresh_streaming,
    );
  }

  /**
   * Resolve a side-effect-free canonical package manifest for one actor scope.
   *
   * @param array{world_id:string,level_id:int,h3_index:string} $actor_identity
   *   Authoritative actor H3 identity.
   */
  public function canonicalScopeManifest(int $campaign_id, array $actor_identity, int $display_resolution = 14): array {
    if ($campaign_id <= 0 || !in_array($display_resolution, [9, 14], TRUE)) {
      throw new \InvalidArgumentException('canonical_scope_manifest_identity_invalid');
    }
    $world_id = trim((string) ($actor_identity['world_id'] ?? ''));
    $level_id = (int) ($actor_identity['level_id'] ?? 0);
    $actor_h3 = strtolower(trim((string) ($actor_identity['h3_index'] ?? '')));
    if ($world_id === '' || H3SpatialHelper::h3CellResolution($actor_h3) !== 14) {
      throw new \InvalidArgumentException('canonical_scope_manifest_actor_invalid');
    }
    $origin_r10 = strtolower(H3SpatialHelper::h3CellParent($actor_h3, H3SpatialHelper::DISTRICT_RESOLUTION));
    $ring = H3SpatialHelper::h3GridDisk($origin_r10, 1);
    $levels = self::adjacentLayerLevels($level_id);
    $query = $this->database->select('dungeoncrawler_content_dungeons', 'd');
    $query->innerJoin(
      'dungeoncrawler_content_district_copy_packages',
      'p',
      'p.dungeon_id = d.dungeon_id AND p.version_id = d.published_version_id',
    );
    $query->fields('d', [
      'dungeon_id',
      'published_version_id',
      'publication_status',
      'world_id',
      'level_id',
      'district_h3',
    ]);
    $query->addExpression('LENGTH(p.package_payload)', 'encoded_bytes');
    $rows = $query
      ->condition('d.world_id', $world_id)
      ->condition('d.level_id', $levels, 'IN')
      ->condition('d.district_h3', $ring, 'IN')
      ->condition('d.h3_resolution', H3SpatialHelper::DISTRICT_RESOLUTION)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $by_key = [];
    foreach ($rows as $row) {
      $district = strtolower((string) $row['district_h3']);
      $key = (int) $row['level_id'] . ':' . $district;
      if (isset($by_key[$key])) {
        throw new \RuntimeException('canonical_scope_manifest_conflict:' . $key);
      }
      $by_key[$key] = $row;
    }
    $districts = [];
    $active_r14 = 0;
    $cached_r14 = 0;
    foreach ($ring as $district) {
      foreach ($levels as $scope_level) {
        $district = strtolower($district);
        $key = $scope_level . ':' . $district;
        $row = $by_key[$key] ?? NULL;
        if (!is_array($row)
          || ($row['publication_status'] ?? NULL) !== 'published'
          || trim((string) ($row['published_version_id'] ?? '')) === '') {
          continue;
        }
        $is_active = $scope_level === $level_id;
        $anchor = H3SpatialHelper::h3CellCenterIndex($district, 14);
        $anchor_offset = H3SpatialHelper::h3CellOffset($actor_h3, $anchor);
        $expected_r14 = count(H3SpatialHelper::districtTacticalCells($anchor));
        $projection_key = hash('sha256', json_encode([
          'canonical-client-projection-v1',
          $world_id,
          $scope_level,
          $district,
          (string) $row['dungeon_id'],
          (string) $row['published_version_id'],
        ], JSON_THROW_ON_ERROR));
        $districts[] = [
          'district_h3' => $district,
          'level_id' => $scope_level,
          'active' => $is_active,
          'source_dungeon_id' => (string) $row['dungeon_id'],
          'source_version_id' => (string) $row['published_version_id'],
          'projection_schema_version' => 'canonical-client-projection-v1',
          'projection_key' => $projection_key,
          'expected_r14_count' => $expected_r14,
          'encoded_bytes' => (int) ($row['encoded_bytes'] ?? 0),
          'anchor_offset_q' => (int) $anchor_offset['q'],
          'anchor_offset_r' => (int) $anchor_offset['r'],
        ];
        $cached_r14 += $expected_r14;
        if ($is_active) {
          $active_r14 += $expected_r14;
        }
      }
    }
    usort($districts, static fn(array $a, array $b): int =>
      [$a['level_id'], $a['district_h3']] <=> [$b['level_id'], $b['district_h3']]);
    $runtime_rows = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'source_dungeon_id', 'source_version_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('world_id', $world_id)
      ->condition('level_id', $levels, 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $runtime_by_identity = [];
    foreach ($runtime_rows as $runtime_row) {
      $runtime_by_identity[(string) $runtime_row['source_dungeon_id'] . ':' . (string) $runtime_row['source_version_id']]
        = (string) $runtime_row['dungeon_id'];
    }
    foreach ($districts as &$district) {
      $district['runtime_dungeon_id'] = $runtime_by_identity[
        $district['source_dungeon_id'] . ':' . $district['source_version_id']
      ] ?? NULL;
    }
    unset($district);
    $payload = [
      'manifest_schema_version' => 'canonical-scope-manifest-v1',
      'campaign_id' => $campaign_id,
      'world_id' => $world_id,
      'active_level_id' => $level_id,
      'origin_r10' => $origin_r10,
      'actor_h3' => $actor_h3,
      'display_resolution' => $display_resolution,
      'active_r14_count' => $active_r14,
      'cached_r14_count' => $cached_r14,
      'districts' => $districts,
    ];
    $payload['manifest_version'] = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    return $payload;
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
    array $additional_h3_cells = [],
    bool $refresh_streaming = TRUE,
    bool $include_geometry = TRUE,
  ): ?array {
    $dungeons = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['campaign_id', 'dungeon_id', 'world_id', 'level_id', 'map_context_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $dungeon_id)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($this->countCampaignMapRows($campaign_id, $dungeon_id) !== 1) {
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
        ->condition('id', $actor_id)
        ->range(0, 2);
      if ($playable_only) {
        $actor_query->condition('is_active', 1)->condition('type', 'pc');
      }
      $actor_rows = $actor_query->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($actor_rows) > 1) {
        throw new \RuntimeException(sprintf('Campaign %d actor %d is missing or ambiguous.', $campaign_id, $actor_id));
      }
      if ($actor_rows === []) {
        throw new \RuntimeException(sprintf('Campaign %d actor %d has no authoritative room position.', $campaign_id, $actor_id));
      }
      $actor = $actor_rows[0];
      $h3 = strtolower(trim((string) ($actor['position_h3'] ?? '')));
      $native = $h3 !== '' ? $this->resolveActorNativePosition(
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
    if ($this->countCampaignMapRows($campaign_id, $dungeon_id) !== 1) {
      throw new \RuntimeException(sprintf('Campaign %d dungeon %s is missing or ambiguous.', $campaign_id, $dungeon_id));
    }
    if ($resolved_actor === NULL && is_array($native) && trim((string) ($native['dungeon_id'] ?? '')) === '') {
      $native = $this->locateIndexedActorCell(
        $campaign_id,
        strtolower(trim((string) ($actor['position_h3'] ?? ''))),
        (string) ($actor['position_world_id'] ?? ''),
        (int) ($actor['position_level_id'] ?? 0),
      ) ?? $native;
    }
    $room_id = (string) ($native['room_id'] ?? '');
    $q = (int) ($native['q'] ?? 0);
    $r = (int) ($native['r'] ?? 0);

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
        $combat_map_id = trim((string) ($encounter['map_id'] ?? ''));
        if ($combat_map_id === '') {
          throw new \RuntimeException(sprintf('Campaign %d encounter %d has no authoritative combat map.', $campaign_id, $encounter_id));
        }
        if ($combat_map_id !== $dungeon_id || (string) ($native['dungeon_id'] ?? '') !== $dungeon_id) {
          throw new \RuntimeException(sprintf('Campaign %d actor %d has a combat position outside encounter map %s.', $campaign_id, $actor_id, $dungeon_id));
        }
        $combat_native = $this->resolveCombatPosition($matches[0], $encounter, $combat_map_id);
        if (!is_array($combat_native)) {
          throw new \RuntimeException(sprintf('Campaign %d actor %d has an invalid combat map position.', $campaign_id, $actor_id));
        }
        $room_id = (string) ($combat_native['room_id'] ?? $room_id);
        $q = (int) $combat_native['q'];
        $r = (int) $combat_native['r'];
        if (!empty($combat_native['h3_index'])) {
          $h3 = strtolower((string) $combat_native['h3_index']);
        }
        $combat_position = TRUE;
      }
    }

    $position = [
      'h3_index' => $h3,
      'dungeon_id' => (string) $native['dungeon_id'],
      'room_id' => $room_id,
      'q' => $q,
      'r' => $r,
      'level_q' => (int) ($native['level_q'] ?? $native['level_r'] ?? $r),
      'level_r' => (int) ($native['level_r'] ?? $r),
    ];
    if ($combat_position && is_array($combat_native)) {
      $position['level_q'] = (int) $combat_native['level_q'];
      $position['level_r'] = (int) $combat_native['level_r'];
    }
    if ($position['dungeon_id'] !== $dungeon_id) {
      if ($combat_position) {
        throw new \RuntimeException(sprintf('Campaign %d actor %d has a combat position outside encounter map %s.', $campaign_id, $actor_id, $dungeon_id));
      }
      $actor_map_rows = $this->database->select('dc_campaign_maps', 'd')
        ->fields('d', ['campaign_id', 'dungeon_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('dungeon_id', (string) $position['dungeon_id'])
        ->execute()->fetchCol();
      if (count($actor_map_rows) !== 1) {
        throw new \RuntimeException(sprintf('Campaign %d actor dungeon %s is missing or ambiguous.', $campaign_id, $position['dungeon_id']));
      }
      if (!$follow_actor_dungeon) {
        throw new \RuntimeException(sprintf(
          'Native campaign room %s has no unique authoritative H3 mapping for %s in dungeon %s.',
          $room_id,
          $h3,
          $dungeon_id,
        ));
      }
      $requested_context = trim((string) ($dungeons[0]['map_context_id'] ?? ''));
      $actor_dungeons = $this->database->select('dc_campaign_maps', 'd')
        ->fields('d', ['campaign_id', 'dungeon_id', 'world_id', 'level_id', 'map_context_id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('dungeon_id', $position['dungeon_id'])
        ->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if ($requested_context === ''
        || $requested_context !== trim((string) ($actor_dungeons[0]['map_context_id'] ?? ''))) {
        throw new AccessDeniedHttpException('The actor is not in the requested map context.');
      }
      $dungeon_id = $position['dungeon_id'];
      $dungeons = $actor_dungeons;
    }
    if ($resolved_actor === NULL && is_array($native)
      && trim((string) ($native['h3_index'] ?? '')) !== ''
      && strtolower(trim((string) $native['h3_index'])) !== $position['h3_index']) {
      $native_cell = strtolower(trim((string) $native['h3_index']));
      $indexed = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
        ->fields('c', ['h3_index'])
        ->condition('dungeon_id', $position['dungeon_id'])
        ->condition('h3_index', $native_cell)
        ->condition('cell_role', 'room_hex')
        ->condition('h3_resolution', 14)
        ->range(0, 2)
        ->execute()
        ->fetchCol();
      if (count($indexed) === 1) {
        $position['h3_index'] = $native_cell;
      }
    }
    $cell = $position['h3_index'];
    $district_r10 = H3SpatialHelper::h3CellParent($cell, 10);
    $district_origin = H3SpatialHelper::h3CellParent($cell, 9);
    $center = H3SpatialHelper::h3CellCenterIndex($cell, 11);
    $combat_scope_tactical = $combat_position && !$full_district && $display_resolution === 14;
    $chunks = H3SpatialHelper::r11ChunkAndNeighbors($center);
    $chunk_lookup = array_fill_keys($chunks, TRUE);
    foreach ($additional_h3_cells as $additional_cell) {
      if (!is_string($additional_cell) || H3SpatialHelper::h3CellResolution($additional_cell) !== 14) {
        throw new \InvalidArgumentException('Additional H3 scope cells must be resolution 14.');
      }
      foreach (H3SpatialHelper::r11ChunkAndNeighbors(H3SpatialHelper::h3CellCenterIndex($additional_cell, 11)) as $additional_chunk) {
        $chunk_lookup[$additional_chunk] = TRUE;
      }
    }
    $streaming_world = (string) ($dungeons[0]['world_id'] ?? '');
    $streaming_context = (string) ($dungeons[0]['map_context_id'] ?? '');
    $streaming = $refresh_streaming
      && $streaming_world !== '' && $streaming_context !== ''
      && $this->database->schema()->tableExists('dungeoncrawler_content_dungeons')
      ? $this->refreshScopeStreamingStatus(
        $campaign_id,
        $streaming_world,
        (int) ($dungeons[0]['level_id'] ?? 0),
        $streaming_context,
        $chunks,
        H3SpatialHelper::h3CellParent($cell, 10),
        $cell,
      )
      : ['districts' => [], 'chunks' => []];
    $budget ??= new H3ScopeBudget();
    $additional_districts = [];
    foreach ($additional_h3_cells as $additional_cell) {
      $additional_districts[H3SpatialHelper::h3CellParent($additional_cell, 10)] = TRUE;
    }
    $district_load_decisions = $full_district
      ? $this->ensureCanonicalScopeDistricts(
        $campaign_id,
        (string) ($dungeons[0]['world_id'] ?? ''),
        (int) ($dungeons[0]['level_id'] ?? 0),
        array_values(H3SpatialHelper::h3GridDisk($district_r10, 1)),
      )
      : [[
        'district_id' => $district_r10,
        'decision' => 'loaded_current_runtime',
        'reason' => 'single_chunk_scope',
        'r14_count' => $this->countRuntimeDistrictCells($dungeon_id),
      ]];
    $scoped_dungeons = $this->scopedDungeonIds(
      $campaign_id,
      $dungeon_id,
      $dungeons[0],
      $chunks,
      $district_r10,
      array_keys($additional_districts),
    );
    $dungeon_ids = $scoped_dungeons['current'];
    $scoped_district_r10s = array_fill_keys(
      array_merge([$district_r10], $scoped_dungeons['district_r10s']),
      TRUE,
    );
    $rows = FALSE;
    if ($include_geometry) {
      $query = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
        ->fields('c', ['dungeon_id', 'room_id', 'h3_index', 'h3_chunk_res11', 'source_q', 'source_r'])
        ->condition('dungeon_id', $dungeon_ids, 'IN')
        ->condition('cell_role', 'room_hex')
        ->condition('h3_resolution', 14);
      if (!$full_district) {
        $query->condition('h3_chunk_res11', array_keys($chunk_lookup), 'IN');
      }
      $rows = $query
        ->range(0, H3ScopeBudget::MAX_GEOMETRIES + 1)
        ->execute();
    }
    $cells = [];
    $room_dungeons = [];
    $district_positions = [];
    $derived_rows = [];
    if (!$include_geometry) {
      $cells[$room_id][$position['h3_index']] = implode(':', [
        $q,
        $r,
        0,
        0,
      ]);
      $room_dungeons[$room_id] = (string) $position['dungeon_id'];
    }
    if ($include_geometry) {
      foreach ($dungeon_ids as $mapped_dungeon) {
        $derived_rows = array_merge(
          $derived_rows,
          $this->derivedMapHexRows($campaign_id, (string) $mapped_dungeon, $chunk_lookup, $full_district),
        );
      }
    }
    while ($rows !== FALSE && ($row = $rows->fetchAssoc()) !== FALSE) {
      $budget->reserve(geometries: 1, bindings: 1);
      $mapped_room = (string) $row['room_id'];
      $mapped_cell = strtolower((string) $row['h3_index']);
      if ($full_district
        && !isset($scoped_district_r10s[H3SpatialHelper::h3CellParent($mapped_cell, 10)])) {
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
    foreach ($derived_rows as $row) {
      $budget->reserve(geometries: 1, bindings: 1);
      $mapped_room = (string) $row['room_id'];
      $mapped_cell = strtolower((string) $row['h3_index']);
      // Half-open r11 chunks can surface canonical room-cell gaps in extra
      // chunks; derived layout hexes stay in the actor's native chunk.
      $row_chunk = H3SpatialHelper::h3CellCenterIndex($mapped_cell, 11);
      if (!$combat_scope_tactical && !$full_district) {
        if (!isset($chunk_lookup[$row_chunk])) {
          continue;
        }
      }
      elseif ($combat_scope_tactical && $row_chunk !== $center) {
        continue;
      }
      if ($full_district
        && !isset($scoped_district_r10s[H3SpatialHelper::h3CellParent($mapped_cell, 10)])) {
        continue;
      }
      if (isset($room_dungeons[$mapped_room]) && $room_dungeons[$mapped_room] !== (string) $row['dungeon_id']) {
        throw new \RuntimeException(sprintf('Campaign %d room %s belongs to multiple districts.', $campaign_id, $mapped_room));
      }
      $room_dungeons[$mapped_room] = (string) $row['dungeon_id'];
      if (isset($cells[$mapped_room][$mapped_cell])) {
        continue;
      }
      $display_position = $display_resolution === 9
        ? H3SpatialHelper::h3CellOffset($district_origin, H3SpatialHelper::h3CellParent($mapped_cell, 9))
        : H3SpatialHelper::h3CellOffset($cell, $mapped_cell);
      $cells[$mapped_room][$mapped_cell] = implode(':', [
        (int) $row['source_q'],
        (int) $row['source_r'],
        $display_position['q'],
        $display_position['r'],
      ]);
    }
    if ($include_geometry) {
      $this->assertRoomAuthority($campaign_id, $dungeon_id, $cells, $budget);
    }
    $r14_hex_count = count($cells) > 0
      ? array_sum(array_map('count', $cells))
      : 0;
    $cached_r14_hex_count = array_sum(array_map(
      static fn(array $decision): int => (int) ($decision['r14_count'] ?? 0),
      $district_load_decisions,
    ));
    $this->logger?->info('R14 scope resolved campaign=@campaign origin=@origin districts=@districts r14=@r14 decisions=@decisions', [
      '@campaign' => $campaign_id,
      '@origin' => $district_r10,
      '@districts' => count($district_load_decisions),
      '@r14' => $r14_hex_count,
      '@decisions' => json_encode($district_load_decisions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ]);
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
      'chunks' => array_keys($chunk_lookup),
      'district_r10' => $district_r10,
      'district_hex_count' => count($cells) > 0
        ? array_sum(array_map('count', $cells))
        : 0,
      'full_district' => $full_district,
      'level_id' => $scoped_dungeons['level_id'],
      'world_id' => $scoped_dungeons['world_id'],
      'map_context_id' => $scoped_dungeons['map_context_id'],
      'dungeon_ids' => $dungeon_ids,
      'district_r10s' => $full_district
        ? H3SpatialHelper::h3GridDisk($district_r10, 1)
        : array_keys($scoped_district_r10s),
      'district_load_decisions' => $district_load_decisions,
      'r14_hex_count' => $r14_hex_count,
      'cached_r14_hex_count' => $cached_r14_hex_count,
      'adjacent_dungeon_ids' => $scoped_dungeons['adjacent'],
      'adjacent_dungeon_districts' => $scoped_dungeons['adjacent_districts'],
      'display_resolution' => $display_resolution,
      'cells_by_room' => $cells,
      'room_dungeons' => $room_dungeons,
      'streaming_status' => $streaming['districts'],
      'chunk_status' => $streaming['chunks'],
    ];
  }

  /**
   * Materialize the exact canonical R10 +1 ring without generation or neighbors.
   *
   * @param list<string> $district_ids
   *
   * @return list<array<string,mixed>>
   */
  private function ensureCanonicalScopeDistricts(
    int $campaign_id,
    string $world_id,
    int $level_id,
    array $district_ids,
  ): array {
    if ($campaign_id <= 0 || trim($world_id) === '' || $this->copies === NULL) {
      return array_map(
        static fn(string $district_id): array => [
          'district_id' => $district_id,
          'decision' => 'blocked',
          'reason' => 'canonical_copy_service_unavailable',
          'r14_count' => 0,
        ],
        $district_ids,
      );
    }

    $district_ids = array_values(array_unique(array_map('strtolower', $district_ids)));
    $levels = self::adjacentLayerLevels($level_id);
    $canonical = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'published_version_id', 'publication_status', 'district_h3', 'level_id'])
      ->condition('world_id', $world_id)
      ->condition('level_id', $levels, 'IN')
      ->condition('district_h3', $district_ids, 'IN')
      ->condition('h3_resolution', H3SpatialHelper::DISTRICT_RESOLUTION)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $canonical_by_target = [];
    foreach ($canonical as $row) {
      $district_id = strtolower((string) $row['district_h3']);
      $target_key = (string) ((int) $row['level_id']) . ':' . $district_id;
      if (isset($canonical_by_target[$target_key])) {
        throw new \RuntimeException('canonical_scope_district_conflict:' . $target_key);
      }
      $canonical_by_target[$target_key] = $row;
    }

    $targets = array_map(
      static fn(string $district_id): array => ['level_id' => $level_id, 'district_id' => $district_id],
      $district_ids,
    );
    foreach ($canonical_by_target as $target_key => $row) {
      if ((int) $row['level_id'] === $level_id) {
        continue;
      }
      $targets[] = [
        'level_id' => (int) $row['level_id'],
        'district_id' => strtolower((string) $row['district_h3']),
      ];
    }
    $runtime_by_district = [];
    foreach ($targets as $target) {
      $district_id = $target['district_id'];
      $target_level = $target['level_id'];
      $runtime_id = $this->copies->runtimeDistrictIdForTuple(
        $campaign_id,
        $world_id,
        $target_level,
        $district_id,
      );
      $runtime_by_district[$target_level . ':' . $district_id] = $runtime_id;
    }
    $runtime_rows = $this->database->select('dc_campaign_maps', 'm')
      ->fields('m', ['dungeon_id', 'source_dungeon_id', 'source_version_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', array_values($runtime_by_district), 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $runtime = array_column($runtime_rows, NULL, 'dungeon_id');
    $decisions = [];
    foreach ($targets as $target) {
      $target_level = $target['level_id'];
      $district_id = $target['district_id'];
      $target_key = $target_level . ':' . $district_id;
      $owner = $canonical_by_target[$target_key] ?? NULL;
      if (!is_array($owner)
        || ($owner['publication_status'] ?? NULL) !== 'published'
        || trim((string) ($owner['published_version_id'] ?? '')) === '') {
        $decisions[$target_key] = [
          'district_id' => $district_id,
          'level_id' => $target_level,
          'decision' => 'blocked',
          'reason' => 'canonical_package_missing_no_generation',
          'r14_count' => 0,
          'active' => $target_level === $level_id,
        ];
        continue;
      }
      $runtime_id = $runtime_by_district[$target_key];
      $source_id = (string) $owner['dungeon_id'];
      $version_id = (string) $owner['published_version_id'];
      $stored = $runtime[$runtime_id] ?? NULL;
      if (is_array($stored)
        && (string) $stored['source_dungeon_id'] === $source_id
        && (string) $stored['source_version_id'] === $version_id) {
        $decisions[$target_key] = [
          'district_id' => $district_id,
          'level_id' => $target_level,
          'decision' => 'loaded',
          'reason' => 'current_campaign_runtime',
          'runtime_dungeon_id' => $runtime_id,
          'source_dungeon_id' => $source_id,
          'source_version_id' => $version_id,
          'r14_count' => 0,
          'active' => $target_level === $level_id,
        ];
        continue;
      }
      $source = ['dungeon_id' => $source_id, 'version_id' => $version_id];
      $result = is_array($stored)
        ? $this->copies->refreshCampaignCopy($campaign_id, $source)
        : $this->copies->copyIntoCampaign(
          $campaign_id,
          $runtime_id,
          $this->copies->loadPublishedSource($source) ?? throw new \RuntimeException(
            'canonical_scope_package_missing:' . $district_id,
          ),
          time(),
        );
      $decisions[$target_key] = [
        'district_id' => $district_id,
        'level_id' => $target_level,
        'decision' => 'loaded',
        'reason' => is_array($stored) ? 'refreshed_from_canon' : 'copied_from_canon',
        'runtime_dungeon_id' => (string) ($result['runtime_dungeon_id'] ?? $runtime_id),
        'source_dungeon_id' => $source_id,
        'source_version_id' => $version_id,
        'r14_count' => 0,
        'active' => $target_level === $level_id,
      ];
    }

    $counts = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['dungeon_id'])
      ->condition('dungeon_id', array_values($runtime_by_district), 'IN')
      ->condition('cell_role', 'room_hex')
      ->condition('h3_resolution', H3SpatialHelper::TACTICAL_RESOLUTION)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $counts_by_runtime = array_count_values(array_column($counts, 'dungeon_id'));
    foreach ($decisions as &$decision) {
      $runtime_id = (string) ($decision['runtime_dungeon_id'] ?? '');
      $decision['r14_count'] = $counts_by_runtime[$runtime_id] ?? 0;
    }
    unset($decision);
    return array_values($decisions);
  }

  private function countRuntimeDistrictCells(string $runtime_id): int {
    return (int) $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->condition('dungeon_id', $runtime_id)
      ->condition('cell_role', 'room_hex')
      ->condition('h3_resolution', H3SpatialHelper::TACTICAL_RESOLUTION)
      ->countQuery()
      ->execute()
      ->fetchField();
  }


  /**
   * Status constants for district streaming discovery in scope payloads.
   */
  public const STREAM_STATUS_READY = 'ready';
  public const STREAM_STATUS_LOADING = 'loading';
  public const STREAM_STATUS_MISSING = 'missing';
  public const STREAM_STATUS_BLOCKED = 'blocked';
  public const STREAM_STATUS_FAILED = 'failed';

  /**
   * Discover and materialize district state for a scope's r11 chunks.
   *
   * @param list<string> $chunks
   *   r11 chunk indexes intersecting the rendered scope.
   *
   * @return array{districts: array<string, array<string, mixed>>, chunks: array<string, array<string, mixed>>}
   *   Per-R10 district statuses keyed by R10 cell, and per-chunk statuses
   *   keyed by r11 chunk index.
   */
  private function refreshScopeStreamingStatus(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $map_context_id,
    array $chunks,
    ?string $origin_r10 = NULL,
    ?string $actor_r14 = NULL,
  ): array {
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_dungeons')) {
      return ['districts' => [], 'chunks' => []];
    }
    $requested = array_values($chunks);
    if ($origin_r10 !== NULL) {
      $requested = array_values(array_unique(array_merge(
        $requested,
        H3SpatialHelper::h3GridDisk($origin_r10, 1),
      )));
    }
    $entries = $this->districts->load(
      $campaign_id,
      $world_id,
      $level_id,
      $map_context_id,
      $requested,
    );
    $districts = [];
    $chunks_status = [];
    foreach ($chunks as $chunk) {
      $chunk = (string) $chunk;
      $chunks_status[$chunk] = [
        'chunk' => $chunk,
        'districts' => [],
      ];
    }
    foreach ($entries as $chunk => $entry) {
      $chunk = (string) $chunk;
      $district_id = (string) ($entry['district_id'] ?? '');
      $status = $this->streamingStatusEnvelope(
        $campaign_id,
        $world_id,
        $level_id,
        $district_id,
        $entry,
      );
      if ($actor_r14 !== NULL && $district_id !== '') {
        $target_h3 = H3SpatialHelper::districtRepresentativeCell($district_id);
        $status['targetH3'] = $target_h3;
        $offset = H3SpatialHelper::h3CellOffset($actor_r14, $target_h3);
        $status['q'] = $offset['q'];
        $status['r'] = $offset['r'];
      }
      if ($district_id !== '') {
        $status['scope_role'] = $origin_r10 !== NULL && $district_id === $origin_r10 ? 'origin' : 'ring';
        $status['blocking'] = $status['scope_role'] === 'origin';
      }
      if ($district_id !== '') {
        $districts[$district_id] = $status;
      }
      if (!isset($chunks_status[$chunk])) {
        continue;
      }
      $chunk_district_ids = array_map(
        static fn(array $district): string => (string) ($district['district_id'] ?? ''),
        $chunks_status[$chunk]['districts'],
      );
      if ($district_id !== '' && !in_array($district_id, $chunk_district_ids, TRUE)) {
        $chunks_status[$chunk]['districts'][] = $status;
      }
    }
    return ['districts' => $districts, 'chunks' => $chunks_status];
  }

  /**
   * Resolves an encounter participant's authoritative position within a map.
   *
   * @param array<string, mixed> $participant
   *   Encounter participant record.
   * @param array<string, mixed> $encounter
   *   Active encounter state.
   * @param string $map_id
   *   Authoritative encounter map identifier.
   *
   * @return array{h3_index: string, room_id: string, q: int, r: int}|null
   *   Resolved position, or NULL when the participant position is invalid.
   */
  private function resolveCombatPosition(array $participant, array $encounter, string $map_id): ?array {
    $campaign_id = (int) ($encounter['campaign_id'] ?? 0);
    $resolver = new NativeRoomPositionResolver($this->database);
    $candidates = [];
    $h3 = strtolower(trim((string) ($participant['position_h3'] ?? '')));
    if ($h3 !== '') {
      $candidates[] = $h3;
    }
    $q = $participant['position_q'] ?? NULL;
    $r = $participant['position_r'] ?? NULL;
    if ($h3 === '' && $campaign_id > 0 && is_int($q) && is_int($r)) {
      $room_ids = array_values(array_unique(array_filter([
        (string) ($participant['room_id'] ?? ''),
        (string) ($encounter['room_id'] ?? ''),
      ], static fn(string $room_id): bool => $room_id !== '')));
      if ($room_ids === []) {
        $room_ids = $this->database->select('dc_campaign_districts', 'r')
          ->fields('r', ['room_id'])
          ->condition('campaign_id', $campaign_id)
          ->execute()->fetchCol();
      }
      $position_error = NULL;
      foreach ($room_ids as $room_id) {
        try {
          $resolved = $resolver->resolveWithDungeon($campaign_id, (string) $room_id, $q, $r, $map_id);
        }
        catch (\Throwable $exception) {
          $position_error ??= $exception;
          $resolved = NULL;
        }
        if (is_array($resolved) && !empty($resolved['h3_index'])) {
          $candidates[] = strtolower((string) $resolved['h3_index']);
          break;
        }
      }
      if ($candidates === [] && $position_error !== NULL
        && str_contains($position_error->getMessage(), 'no unique H3 cell at')) {
        throw new \RuntimeException(sprintf('Campaign %d has an invalid room position at encounter map %s.', $campaign_id, $map_id));
      }
    }
    if ($campaign_id <= 0 || $candidates === []) {
      return NULL;
    }
    foreach ($candidates as $candidate) {
      try {
        $native = $resolver->findH3($campaign_id, $candidate, [$map_id]);
      }
      catch (\Throwable $exception) {
        $native = NULL;
      }
      if (!is_array($native) || empty($native['h3_index'])) {
        continue;
      }
      return [
        'h3_index' => strtolower((string) $native['h3_index']),
        'room_id' => (string) ($native['room_id'] ?? $participant['room_id'] ?? $encounter['room_id'] ?? ''),
        'q' => (int) ($native['q'] ?? $q ?? 0),
        'r' => (int) ($native['r'] ?? $r ?? 0),
        'level_q' => (int) ($native['level_q'] ?? $native['q'] ?? 0),
        'level_r' => (int) ($native['level_r'] ?? $native['r'] ?? 0),
      ];
    }
    return NULL;
  }

  /**
   * Builds a per-district streaming envelope from a loader entry.
   *
   * The persisted district job ledger takes precedence over the loader state so
   * ready/loading/blocked/failed states and job keys stay consistent with the
   * target-H3 resolution contract.
   *
   * @param array<string, mixed> $entry
   *   Loader readiness entry for the district.
   *
   * @return array<string, mixed>
   *   Streaming status envelope normalized to the five contract states.
   */
  private function streamingStatusEnvelope(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $district_id,
    array $entry,
  ): array {
    $state = (string) ($entry['state'] ?? '');
    $job = $this->loadDistrictJob($campaign_id, $world_id, $level_id, $district_id);
    if (!in_array($state, [
      self::STREAM_STATUS_READY,
      self::STREAM_STATUS_LOADING,
      self::STREAM_STATUS_BLOCKED,
      self::STREAM_STATUS_FAILED,
      self::STREAM_STATUS_MISSING,
    ], TRUE)) {
      $state = $state === NativeH3DistrictLoader::STATE_READY
        ? self::STREAM_STATUS_READY
        : ($state === NativeH3DistrictLoader::STATE_BLOCKED
          ? self::STREAM_STATUS_BLOCKED
          : ($state === NativeH3DistrictLoader::STATE_FAILED
            ? self::STREAM_STATUS_FAILED
            : ($state === NativeH3DistrictLoader::CONTRACT_MISSING
              ? self::STREAM_STATUS_MISSING
              : ($state === ''
                ? ($job === NULL ? self::STREAM_STATUS_MISSING : self::STREAM_STATUS_LOADING)
                : self::STREAM_STATUS_LOADING))));
    }
    $retry_after = NULL;
    $retryable = in_array($state, [
      self::STREAM_STATUS_LOADING,
      self::STREAM_STATUS_FAILED,
    ], TRUE);
    if ($state === self::STREAM_STATUS_LOADING) {
      $requested = (int) ($entry['retryAfter'] ?? 0);
      $retry_after = $requested > 0 ? $requested : 2;
    }
    $status = [
      'h3_r10' => $district_id,
      'district_id' => $district_id,
      'source_id' => $entry['source_id'] ?? NULL,
      'source_version_id' => $entry['version'] ?? NULL,
      'job_key' => $entry['job_key'] ?? NULL,
      'retryAfter' => $retry_after,
      'retryable' => $retryable,
      'message' => $entry['message'] ?? NULL,
      'status' => $state,
    ];
    $provenance = $this->provenanceFields($entry);
    foreach ([
      'name',
      'district_name',
      'source_mode',
      'canonical_source_kind',
      'generation_path',
      'canonical_source_reason',
      'storyline_attachment_ids',
      'storyline_attachment_labels',
      'storyline_refs',
      'realized_rooms',
      'realized_cells',
      'realized_room_count',
      'realized_cell_count',
    ] as $key) {
      if (array_key_exists($key, $provenance)) {
        $status[$key] = $provenance[$key];
      }
    }
    if ($state === self::STREAM_STATUS_MISSING) {
      try {
        $status['targetH3'] = H3SpatialHelper::districtRepresentativeCell($district_id);
      }
      catch (\Throwable) {
        // Leave targetH3 absent when no representative cell can be derived.
      }
    }
    if ($state === self::STREAM_STATUS_MISSING && $job === NULL) {
      $status['generation_required'] = TRUE;
      $status['generation_available'] = $level_id === 0;
      $status['source_mode'] = 'generated';
      $status['generation_path'] = $level_id === 0 ? 'forest_level0' : NULL;
      $status['provisional_cost'] = ['amount' => NULL, 'currency' => NULL, 'label' => 'Cost is not yet available'];
    }
    elseif ($state === self::STREAM_STATUS_MISSING && ($job['profile_id'] ?? NULL) === 'forest_cave_private') {
      $status['source_mode'] = 'generated';
      $status['generation_path'] = 'forest_level0';
      $status['generation_required'] = FALSE;
    }
    $job_status = $job !== NULL ? (string) ($job['status'] ?? '') : '';
    $readiness = $job !== NULL ? (string) ($job['readiness_status'] ?? '') : '';
    $stage = $job !== NULL ? (string) ($job['stage'] ?? '') : '';
    $status['canonical_action'] = $this->canonicalAction(
      (string) ($status['source_mode'] ?? ''),
      $job_status,
      $readiness,
    );
    $status['stage'] = $stage !== '' ? $stage : NULL;
    $status['stages'] = $this->stageProgress($state, $job_status, $readiness, $stage);
    $status['canonical_package_action'] = ($status['source_mode'] ?? NULL) === 'generated'
      && $status['canonical_action'] === 'generate_canonical'
      ? 'generating_canonical'
      : 'loading_existing_canonical';
    if (!empty($status['generation_required'])) {
      $status['canonical_action'] = 'generation_required';
      $status['canonical_package_action'] = 'generation_required';
    }
    if ($job === NULL) {
      return $status;
    }
    $status['job_key'] = (string) ($job['job_key'] ?? '');
    $last_error = (string) ($job['last_error'] ?? '');
    $busy = $last_error !== '' && DistrictJobBusyException::isBusy($last_error);
    if ($last_error !== '' && !$busy) {
      $status['message'] = $last_error;
    }
    if ($readiness === DistrictJobLedger::READINESS_BLOCKED && !$busy) {
      $status['status'] = self::STREAM_STATUS_BLOCKED;
      $status['retryable'] = FALSE;
      $status['retryAfter'] = NULL;
      $status['stages'] = $this->stageProgress(self::STREAM_STATUS_BLOCKED, $job_status, $readiness, $stage);
      return $status;
    }
    if (!$busy && ($job_status === DistrictJobLedger::STATUS_FAILED || $readiness === DistrictJobLedger::READINESS_FAILED)) {
      $status['status'] = self::STREAM_STATUS_FAILED;
      $status['retryable'] = TRUE;
      $status['retryAfter'] = NULL;
      $status['stages'] = $this->stageProgress(self::STREAM_STATUS_FAILED, $job_status, $readiness, $stage);
      return $status;
    }
    if ($job_status === DistrictJobLedger::STATUS_READY) {
      $status['status'] = self::STREAM_STATUS_READY;
      $status['retryable'] = FALSE;
      $status['retryAfter'] = NULL;
      $status['message'] = NULL;
      $status['stages'] = $this->stageProgress(self::STREAM_STATUS_READY, $job_status, $readiness, $stage);
      return $status;
    }
    $status['status'] = self::STREAM_STATUS_LOADING;
    $status['retryable'] = TRUE;
    $status['retryAfter'] = 2;
    $generated_job = ($job['profile_id'] ?? NULL) === 'forest_cave_private'
      || ($job['source_kind'] ?? NULL) === DistrictJobLedger::SOURCE_KIND_CAMPAIGN_PRIVATE;
    if ($busy || $generated_job) {
      $status['generating'] = TRUE;
      $status['message'] = DistrictJobBusyException::MESSAGE;
    }
    $status['stages'] = $this->stageProgress(self::STREAM_STATUS_LOADING, $job_status, $readiness, $stage);
    return $status;
  }

  /**
   * Keeps the provenance diagnostics supplied by the district loader.
   *
   * @param array<string, mixed> $entry
   *   Loader entry.
   *
   * @return array<string, mixed>
   *   Provenance subset (empty when the loader supplied none).
   */
  private function provenanceFields(array $entry): array {
    $provenance = [];
    foreach ([
      'name',
      'district_name',
      'source_mode',
      'canonical_source_kind',
      'generation_path',
      'canonical_source_reason',
      'storyline_attachment_ids',
      'storyline_attachment_labels',
      'storyline_refs',
      'realized_rooms',
      'realized_cells',
      'realized_room_count',
      'realized_cell_count',
    ] as $key) {
      if (array_key_exists($key, $entry)) {
        $provenance[$key] = $entry[$key];
      }
    }
    return $provenance;
  }

  /**
   * Maps provenance and ledger state onto whether canonical generation ran.
   */
  private function canonicalAction(string $source_mode, string $job_status, string $readiness): string {
    if ($source_mode === 'generated') {
      $generating = $job_status === DistrictJobLedger::STATUS_PENDING
        || ($job_status === DistrictJobLedger::STATUS_RUNNING
          && $readiness !== DistrictJobLedger::READINESS_READY);
      return $generating ? 'generate_canonical' : 'load_existing_canonical';
    }
    return 'load_existing_canonical';
  }

  /**
   * Ordered stage progress for diagnostics (discover, queued, copying, indexed, connectorizing, ready).
   *
   * @return list<array{stage: string, state: string}>
   *   One record per stage with state completed, current, pending, or failed.
   */
  private function stageProgress(string $state, string $job_status, string $readiness, string $stage): array {
    $order = DistrictJobLedger::STAGES;
    $terminal_failed = $state === self::STREAM_STATUS_FAILED
      || $state === self::STREAM_STATUS_BLOCKED
      || $readiness === DistrictJobLedger::READINESS_BLOCKED
      || $readiness === DistrictJobLedger::READINESS_FAILED
      || $job_status === DistrictJobLedger::STATUS_FAILED;
    $current = NULL;
    if ($state === self::STREAM_STATUS_READY || $job_status === DistrictJobLedger::STATUS_READY) {
      $current = 'ready';
    }
    elseif ($stage !== '' && in_array($stage, $order, TRUE)) {
      $current = $stage;
    }
    elseif ($state === self::STREAM_STATUS_MISSING || $terminal_failed) {
      $current = NULL;
    }
    else {
      $current = 'queued';
    }
    $current_index = $current !== NULL ? array_search($current, $order, TRUE) : FALSE;
    $result = [];
    foreach ($order as $index => $name) {
      if ($current === NULL) {
        $stage_state = $state === self::STREAM_STATUS_MISSING ? 'pending' : ($terminal_failed ? 'failed' : 'pending');
      }
      elseif ($index < $current_index) {
        $stage_state = 'completed';
      }
      elseif ($index === $current_index) {
        $stage_state = $terminal_failed ? 'failed' : ($name === 'ready' ? 'completed' : 'current');
      }
      else {
        $stage_state = 'pending';
      }
      $result[] = ['stage' => $name, 'state' => $stage_state];
    }
    return $result;
  }

  /**
   * Looks up the persisted district job ledger row for one R10 district.
   *
   * @return array<string, mixed>|NULL
   *   Ledger row, or NULL when no ledger is wired or the identity is invalid.
   */
  private function loadDistrictJob(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $district_id,
  ): ?array {
    if ($this->jobs === NULL || !preg_match('/^[0-9a-f]{15}$/D', $district_id)) {
      return NULL;
    }
    try {
      $job = $this->jobs->status($campaign_id, $world_id, $level_id, $district_id);
    }
    catch (\Throwable $exception) {
      return NULL;
    }
    return is_array($job) ? $job : NULL;
  }

  /**
   * Resolve the canonical owner status for an arbitrary target H3 cell.
   *
   * The district loader selects the unique current dungeons identity and owns
   * authored-copy materialization through the existing district job ledger.
   *
   * @return array<string, mixed>
   *   Streaming status envelope with retryCursor when loading.
   */
  public function resolveTargetH3District(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $target_h3,
  ): array {
    $target_h3 = strtolower(trim($target_h3));
    $r10 = H3SpatialHelper::h3CellParent($target_h3, 10);
    $chunk = H3SpatialHelper::h3CellCenterIndex($target_h3, 11);
    $entry = $this->districts->loadCanonicalDistrict($campaign_id, $world_id, $level_id, $r10);
    $envelope = $this->streamingStatusEnvelope($campaign_id, $world_id, $level_id, $r10, $entry);
    $envelope['h3'] = $target_h3;
    $envelope['h3_chunk_res11'] = $chunk;
    $envelope['world_id'] = $world_id;
    $envelope['level_id'] = $level_id;
    if (($envelope['status'] ?? '') === self::STREAM_STATUS_MISSING) {
      $envelope['message'] = 'No canonical district package exists for the destination.';
      return $envelope;
    }
    if (($envelope['status'] ?? '') === self::STREAM_STATUS_LOADING) {
      $retry_after = (int) ($envelope['retryAfter'] ?? 2);
      $envelope['retryCursor'] = [
        'h3' => $target_h3,
        'h3ChunkRes11' => $chunk,
        'districtId' => $r10,
        'jobKey' => $envelope['job_key'],
        'sourceId' => $envelope['source_id'],
        'sourceVersionId' => $envelope['source_version_id'],
        'retryAfter' => $retry_after,
      ];
    }
    return $envelope;
  }

  /**
   * Resolve a same-level target limited to the actor's 9-district neighborhood.
   *
   * @return array<string, mixed>
   */
  public function resolveTargetH3DistrictForActor(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $target_h3,
    string $actor_h3,
  ): array {
    $target_h3 = strtolower(trim($target_h3));
    $actor_h3 = strtolower(trim($actor_h3));
    $target_r10 = H3SpatialHelper::h3CellParent($target_h3, 10);
    $actor_r10 = H3SpatialHelper::h3CellParent($actor_h3, 10);
    $neighborhood = H3SpatialHelper::h3GridDisk($actor_r10, 1);
    if (!in_array($target_r10, $neighborhood, TRUE)) {
      return $this->notApplicableEnvelope($target_h3, $target_r10, $world_id, $level_id);
    }
    return $this->resolveTargetH3District($campaign_id, $world_id, $level_id, $target_h3);
  }

  /**
   * Resolve a vertical target limited to reachable adjacent-level districts.
   *
   * @return array<string, mixed>
   */
  public function resolveVerticalTargetH3DistrictForActor(
    int $campaign_id,
    string $world_id,
    int $actor_level,
    int $target_level,
    string $target_h3,
    string $actor_h3,
  ): array {
    $target_h3 = strtolower(trim($target_h3));
    $actor_h3 = strtolower(trim($actor_h3));
    $target_r10 = H3SpatialHelper::h3CellParent($target_h3, 10);
    $actor_r10 = H3SpatialHelper::h3CellParent($actor_h3, 10);
    $delta = $target_level - $actor_level;
    $reachable = abs($delta) === 1
      ? $this->reachableVerticalDistricts($actor_r10, $world_id, $actor_level)
      : NULL;
    $districts = $delta > 0
      ? (array) ($reachable['up_districts'] ?? [])
      : (array) ($reachable['down_districts'] ?? []);
    if ($reachable === NULL || !isset($districts[$target_r10]) || (int) $districts[$target_r10] !== $target_level) {
      return $this->notApplicableEnvelope($target_h3, $target_r10, $world_id, $target_level) + [
        'vertical' => TRUE,
        'is_vertical' => TRUE,
      ];
    }
    return $this->resolveTargetH3District($campaign_id, $world_id, $target_level, $target_h3);
  }

  /**
   * @return array<string, mixed>
   */
  private function notApplicableEnvelope(
    string $target_h3,
    string $target_r10,
    string $world_id,
    int $level_id,
  ): array {
    return [
      'h3_r10' => $target_r10,
      'district_id' => $target_r10,
      'source_id' => NULL,
      'source_version_id' => NULL,
      'job_key' => NULL,
      'retryAfter' => NULL,
      'retryable' => FALSE,
      'message' => 'The destination is outside the active neighborhood.',
      'status' => 'not_applicable',
      'source_mode' => 'not_applicable',
      'name' => NULL,
      'district_name' => NULL,
      'canonical_source_kind' => NULL,
      'generation_path' => NULL,
      'canonical_source_reason' => 'The destination is outside the active neighborhood.',
      'canonical_action' => 'not_applicable',
      'storyline_refs' => [],
      'realized_rooms' => 0,
      'realized_cells' => 0,
      'realized_room_count' => 0,
      'realized_cell_count' => 0,
      'stages' => array_map(
        static fn(string $stage): array => ['stage' => $stage, 'state' => 'pending'],
        DistrictJobLedger::STAGES,
      ),
      'h3' => $target_h3,
      'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($target_h3, 11),
      'world_id' => $world_id,
      'level_id' => $level_id,
    ];
  }

  /**
   * Materialize a ready canonical neighbor district through its ledger job.
   */
  public function materializeTargetDistrict(
    int $campaign_id,
    string $world_id,
    int $level_id,
    string $target_h3,
  ): void {
    $target_h3 = strtolower(trim($target_h3));
    if ($target_h3 === '') {
      return;
    }
    $r10 = H3SpatialHelper::h3CellParent($target_h3, 10);
    $this->districts->loadCanonicalDistrict($campaign_id, $world_id, $level_id, $r10);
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
   * Select copied districts by world and signed level, not content grouping.
   *
   * @return array{
   *   level_id:int,
   *   current:array<int,string>,
   *   adjacent:array<int,array<int,string>>
   * }
   *   Current-level districts and immediate neighboring layer districts.
   */
  /**
   * Derive room-hex rows from a campaign map's stored dungeon_data hexes.
   *
   * Maps copied before canonical room-cell rows existed still carry hex
   * coordinates in dungeon_data; index them for the requested r11 chunks.
   *
   * @return list<array<string, mixed>>
   */
  private function derivedMapHexRows(
    int $campaign_id,
    string $dungeon_id,
    array $chunk_lookup,
    bool $full_district = FALSE,
  ): array {
    if (!$this->database->schema()->tableExists('dc_campaign_districts')) {
      return [];
    }
    $rows = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id', 'layout_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $dungeon_id)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $cells = [];
    foreach ($rows as $room_row) {
      $room_id = (string) $room_row['room_id'];
      $layout = json_decode((string) $room_row['layout_data'], TRUE);
      if (!is_array($layout)
        || (($layout['metadata']['campaign_source']['h3_normalization'] ?? NULL) !== 'native_h3_level_space')) {
        continue;
      }
      foreach ((array) ($layout['hexes'] ?? []) as $hex) {
        $h3 = is_array($hex) ? strtolower(trim((string) ($hex['h3_index_res14'] ?? ''))) : '';
        if ($h3 === '') {
          continue;
        }
        $cells[$h3][] = [
          'dungeon_id' => $dungeon_id,
          'room_id' => $room_id,
          'h3_index' => $h3,
          'h3_chunk_res11' => H3SpatialHelper::h3CellCenterIndex($h3, 11),
          'layout_dungeon_id' => $dungeon_id,
          'source_q' => (int) ($hex['q'] ?? 0),
          'source_r' => (int) ($hex['r'] ?? 0),
        ];
      }
    }
    $derived = [];
    foreach ($cells as $h3 => $owners) {
      $chunk = H3SpatialHelper::h3CellCenterIndex((string) $h3, 11);
      if (!$full_district && !isset($chunk_lookup[$chunk])) {
        continue;
      }
      $rooms = array_values(array_unique(array_column($owners, 'room_id')));
      if (count($rooms) !== 1) {
        continue;
      }
      $existing = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
        ->fields('c', ['dungeon_id'])
        ->condition('h3_index', $h3)
        ->condition('cell_role', 'room_hex')
        ->condition('h3_resolution', 14)
        ->execute()->fetchCol();
      if (in_array($dungeon_id, $existing, TRUE)) {
        continue;
      }
      $maps = $this->database->select('dc_campaign_maps', 'm')
        ->fields('m', ['dungeon_id', 'dungeon_data'])
        ->condition('campaign_id', $campaign_id)
        ->execute()->fetchAll(\PDO::FETCH_ASSOC);
      $map_owned = FALSE;
      $unmapped = $existing === [];
      foreach ($existing as $existing_dungeon) {
        $matched = FALSE;
        foreach ($maps as $map_row) {
          if ((string) $map_row['dungeon_id'] !== (string) $existing_dungeon) {
            continue;
          }
          $map_data = json_decode((string) ($map_row['dungeon_data'] ?? ''), TRUE);
          if (is_array($map_data) && (!empty($map_data['hexes']) || !empty($map_data['hex_map']['hexes']))) {
            $map_owned = TRUE;
          }
          else {
            $unmapped = TRUE;
          }
          $matched = TRUE;
        }
        if (!$matched) {
          $unmapped = TRUE;
        }
      }
      if ($map_owned && !$unmapped) {
        // Cell is already rendered by a campaign map with inline hexes.
        continue;
      }
      $owner = $owners[0];
      $owner['dungeon_id'] = $existing === [] ? $dungeon_id : (string) reset($existing);
      $derived[] = $owner;
    }
    return $derived;
  }

  private function scopedDungeonIds(
    int $campaign_id,
    string $dungeon_id,
    array $map,
    array $chunks,
    string $origin_r10,
    array $additional_districts = [],
  ): array {
    $identity = $this->mapRowIdentity($map);
    if ($identity === NULL
      || !$this->database->schema()->fieldExists('dc_campaign_maps', 'source_dungeon_id')) {
      return [
        'level_id' => $identity['level_id'] ?? 0,
        'world_id' => $identity['world_id'] ?? NULL,
        'map_context_id' => $identity['map_context_id'] ?? NULL,
        'current' => [$dungeon_id],
        'adjacent' => [],
        'adjacent_districts' => [],
        'district_r10s' => [$origin_r10],
      ];
    }

    $levels = self::adjacentLayerLevels($identity['level_id']);
    $ids = [$identity['level_id'] => [$dungeon_id => TRUE]];
    $district_r10s = [$origin_r10 => TRUE];
    $query = $this->database->select('dc_campaign_maps', 'd');
    $query->fields('d', ['campaign_id', 'dungeon_id', 'world_id', 'level_id', 'map_context_id', 'source_dungeon_id']);
    $query->condition('d.campaign_id', $campaign_id);
    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $district_by_source = [];
    if ($this->database->schema()->tableExists('dungeoncrawler_content_dungeons')) {
      $canonical = $this->database->select('dungeoncrawler_content_dungeons', 'canonical')
        ->fields('canonical', ['dungeon_id', 'district_h3', 'publication_status'])
        ->condition('canonical.publication_status', 'published')
        ->isNotNull('canonical.district_h3')
        ->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ($canonical as $canonical_row) {
        $district_by_source[(string) $canonical_row['dungeon_id']] = strtolower(trim((string) $canonical_row['district_h3']));
      }
    }
    foreach ($rows as &$row) {
      $row['district_h3'] = $district_by_source[(string) ($row['source_dungeon_id'] ?? '')]
        ?? $this->districtFromDungeonId((string) ($row['dungeon_id'] ?? ''));
    }
    unset($row);
    $plus_one = array_fill_keys(H3SpatialHelper::h3GridDisk($origin_r10, 1), TRUE);
    foreach ($additional_districts as $additional_district) {
      $plus_one[strtolower((string) $additional_district)] = TRUE;
    }
    $reachable = ($identity['world_id'] ?? NULL) !== NULL
      ? $this->reachableVerticalDistricts($origin_r10, (string) $identity['world_id'], (int) $identity['level_id'])
      : ['up' => [], 'down' => [], 'up_districts' => [], 'down_districts' => [], 'origin_dungeon_ids' => []];
    $vertical_districts = [];
    foreach (['up_districts', 'down_districts'] as $key) {
      foreach ((array) ($reachable[$key] ?? []) as $district => $level_id) {
        $vertical_districts[(int) $level_id][strtolower((string) $district)] = TRUE;
      }
    }
    $vertical_dungeons = array_fill_keys(
      array_map('strval', array_merge((array) ($reachable['up'] ?? []), (array) ($reachable['down'] ?? []))),
      TRUE,
    );
    $counts = array_count_values(array_column($rows, 'dungeon_id'));
    foreach ($rows as $row) {
      if ((int) $row['campaign_id'] !== $campaign_id) {
        continue;
      }
      $candidate_identity = $this->mapRowIdentity($row);
      $candidate_r10 = strtolower(trim((string) ($row['district_h3'] ?? '')));
      if ($candidate_identity !== NULL
        && $candidate_identity['world_id'] === $identity['world_id']
        && $candidate_r10 !== ''
        && in_array($candidate_identity['level_id'], $levels, TRUE)
        && (
          ($candidate_identity['level_id'] === $identity['level_id'] && isset($plus_one[$candidate_r10]))
          || ($candidate_identity['level_id'] !== $identity['level_id']
            && isset($vertical_districts[$candidate_identity['level_id']][$candidate_r10])
            && isset($vertical_dungeons[(string) $row['dungeon_id']]))
        )) {
        if ($counts[$row['dungeon_id']] !== 1) {
          throw new \RuntimeException(sprintf('Campaign %d dungeon %s is missing or ambiguous.', $campaign_id, $row['dungeon_id']));
        }
        $ids[$candidate_identity['level_id']][(string) $row['dungeon_id']] = TRUE;
        if ($candidate_identity['level_id'] === $identity['level_id']) {
          $district_r10s[strtolower($candidate_r10)] = TRUE;
        }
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
    $adjacent_districts = [];
    foreach ($adjacent as $level_id => $level_dungeons) {
      foreach ($level_dungeons as $level_dungeon) {
        $mapped = strtolower((string) ($this->database->select('dc_campaign_maps', 'm')
          ->fields('m', ['source_dungeon_id'])
          ->condition('m.campaign_id', $campaign_id)
          ->condition('m.dungeon_id', $level_dungeon)
          ->execute()->fetchField()));
        $r10 = $mapped !== ''
          ? strtolower((string) $this->database->select('dungeoncrawler_content_dungeons', 'c')
            ->fields('c', ['district_h3'])
            ->condition('c.dungeon_id', $mapped)
            ->execute()->fetchField())
          : '';
        $adjacent_districts[$level_id][$level_dungeon] = $r10 !== '' ? $r10 : $origin_r10;
      }
    }
    return [
      'level_id' => $identity['level_id'],
      'world_id' => $identity['world_id'],
      'map_context_id' => $identity['map_context_id'],
      'current' => $current,
      'adjacent' => $adjacent,
      'district_r10s' => array_keys($district_r10s),
      'adjacent_districts' => $adjacent_districts,
    ];
  }

  /**
   * Resolve traversable vertical district transitions from an R10 origin.
   *
   * @return array{
   *   up:list<string>,
   *   down:list<string>,
   *   up_districts:array<string,int>,
   *   down_districts:array<string,int>,
   *   origin_dungeon_ids:array<string,int>
   * }
   */
  public function reachableVerticalDistricts(string $district_id, string $world_id, int $level_id): array {
    $result = [
      'up' => [],
      'down' => [],
      'up_districts' => [],
      'down_districts' => [],
      'origin_dungeon_ids' => [],
    ];
    $district_id = strtolower(trim($district_id));
    if ($district_id === '' || !$this->database->schema()->tableExists('dc_campaign_connections')) {
      return $result;
    }
    $rows = $this->database->select('dc_campaign_connections', 'c')
      ->fields('c', ['dungeon_id', 'to_dungeon_id', 'world_id', 'from_level_id', 'to_level_id', 'from_h3_index_res14', 'to_h3_index_res14', 'direction', 'state', 'is_passable'])
      ->condition('c.world_id', $world_id)
      ->condition('c.state', 'destroyed', '<>')
      ->condition('c.state', 'blocked', '<>')
      ->condition('c.state', 'closed', '<>')
      ->condition('c.is_passable', '0', '<>')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $rows = array_values(array_filter($rows, static function (array $row): bool {
      $state = strtolower(trim((string) ($row['state'] ?? '')));
      $passable = $row['is_passable'] ?? NULL;
      return !in_array($state, ['destroyed', 'blocked', 'closed'], TRUE)
        && (int) $passable === 1;
    }));
    foreach ($rows as $row) {
      if ((int) $row['from_level_id'] === $level_id) {
        $result['origin_dungeon_ids'][(string) $row['dungeon_id']] = $level_id;
      }
    }
    $contains = static fn(array $ids, string $id): bool => in_array($id, $ids, TRUE);
    $add = function (array &$result, string $direction_key, string $districts_key, string $target, int $level, string $r10) use ($contains): void {
      if (!$contains($result[$direction_key], $target)) {
        $result[$direction_key][] = $target;
      }
      $result[$districts_key][$r10] = $level;
    };
    $canonical = fn(string $world, int $from_level, string $from_r10, int $to_level, string $to_r10, string $from, string $to): ?string => $this->canonicalVerticalEligibility($world, $from_level, $from_r10, $to_level, $to_r10, $from, $to);
    $seen = [];
    foreach ($rows as $row) {
      $key = implode('|', [$row['dungeon_id'], $row['to_dungeon_id'], $row['from_level_id'], $row['to_level_id'], $row['from_h3_index_res14'], $row['to_h3_index_res14'], $row['direction']]);
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $direction = (string) $row['direction'];
      $from_level = (int) $row['from_level_id'];
      $to_level = (int) $row['to_level_id'];
      if (abs($to_level - $from_level) !== 1) {
        continue;
      }
      $from_r10 = strtolower(H3SpatialHelper::h3CellParent(strtolower((string) $row['from_h3_index_res14']), 10));
      $to_r10 = strtolower(H3SpatialHelper::h3CellParent(strtolower((string) $row['to_h3_index_res14']), 10));
      $from = (string) $row['dungeon_id'];
      $to = (string) $row['to_dungeon_id'];
      if ($from_level === $level_id && $from_r10 === $district_id) {
        $verdict = $canonical($world_id, $from_level, $from_r10, $to_level, $to_r10, $from, $to);
        if ($verdict !== NULL && $verdict !== 'eligible') {
          continue;
        }
        if ($to_level > $from_level) {
          $add($result, 'up', 'up_districts', $to, $to_level, $to_r10);
        }
        else {
          $add($result, 'down', 'down_districts', $to, $to_level, $to_r10);
        }
      }
      if ($direction !== 'one_way' && $to_level === $level_id && $to_r10 === $district_id) {
        $verdict = $canonical($world_id, $to_level, $to_r10, $from_level, $from_r10, $to, $from);
        if ($verdict !== NULL && $verdict !== 'eligible') {
          continue;
        }
        if ($from_level > $to_level) {
          $add($result, 'up', 'up_districts', $from, $from_level, $from_r10);
        }
        else {
          $add($result, 'down', 'down_districts', $from, $from_level, $from_r10);
        }
      }
    }
    return $result;
  }

  /**
   * Evaluates canonical vertical transition eligibility for one runtime hop.
   *
   * Returns the loader verdict when the loader evaluates the tuple, and NULL
   * when no canonical verdict is available (unwired or stubbed loader).
   *
   * @return string|null
   *   Eligibility status, or NULL when unavailable.
   */
  private function canonicalVerticalEligibility(
    string $world_id,
    int $from_level,
    string $from_r10,
    int $to_level,
    string $to_r10,
    string $from_dungeon_id,
    string $to_dungeon_id,
  ): ?string {
    if (!method_exists($this->districts, 'verticalNeighborhoodEligibility')) {
      return NULL;
    }
    $eligibility = $this->districts->verticalNeighborhoodEligibility(
      $world_id,
      $from_level,
      $from_r10,
      $to_level,
      $to_r10,
      $from_dungeon_id,
      $to_dungeon_id,
    );
    if (!is_array($eligibility) || !isset($eligibility['status'])) {
      return NULL;
    }
    return (string) $eligibility['status'];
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

  /**
   * Resolves an actor's stored (world, level, H3) tuple to its campaign map.
   *
   * The tuple is authoritative and matched only against campaign maps in the
   * actor's own world/level; ambiguous or missing tuples fail closed.
   */
  private function resolveActorNativePosition(int $campaign_id, string $world_id, int $level_id, string $h3): ?array {
    $world_id = trim($world_id);
    $h3 = $this->normalizeH3($h3);
    if ($world_id === '' || $h3 === '') {
      return NULL;
    }
    $maps = [];
    foreach ($this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['dungeon_id', 'world_id', 'level_id'])
      ->condition('campaign_id', $campaign_id)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC) as $map) {
      if ((trim((string) ($map['world_id'] ?? '')) === $world_id || (string) ($map['world_id'] ?? '') === '')
        && (int) ($map['level_id'] ?? 0) === $level_id
        && trim((string) ($map['dungeon_id'] ?? '')) !== '') {
        $maps[] = (string) $map['dungeon_id'];
      }
    }
    if ($maps === []) {
      return NULL;
    }
    if (method_exists($this->positions, 'resolveH3')) {
      try {
        $resolved = $this->positions->resolveH3($campaign_id, $h3, $maps);
      }
      catch (\Throwable) {
        $resolved = NULL;
      }
      if (!is_array($resolved) || trim((string) ($resolved['dungeon_id'] ?? '')) === '') {
        $resolved = NULL;
      }
    }
    else {
      $resolved = NULL;
    }
    if ($resolved === NULL) {
      try {
        $resolved = $this->positions->resolveWithDungeon($campaign_id, 'room', NULL, NULL, $maps[0]);
      }
      catch (\Throwable) {
        $resolved = NULL;
      }
    }
    if (is_array($resolved) && trim((string) ($resolved['dungeon_id'] ?? '')) !== '') {
      return [
        'h3_index' => $h3,
        'dungeon_id' => (string) $resolved['dungeon_id'],
        'room_id' => (string) ($resolved['room_id'] ?? ''),
        'q' => (int) ($resolved['q'] ?? $resolved['level_q'] ?? 0),
        'r' => (int) ($resolved['r'] ?? $resolved['level_r'] ?? 0),
        'level_q' => (int) ($resolved['level_q'] ?? $resolved['q'] ?? 0),
        'level_r' => (int) ($resolved['level_r'] ?? $resolved['r'] ?? 0),
      ];
    }
    $cells = [];
    foreach ($this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['dungeon_id', 'room_id', 'h3_index', 'source_q', 'source_r', 'cell_role', 'h3_resolution'])
      ->condition('dungeon_id', array_values(array_unique($maps)), 'IN')
      ->execute()->fetchAll(\PDO::FETCH_ASSOC) as $cell) {
      if (in_array((string) ($cell['dungeon_id'] ?? ''), $maps, TRUE)) {
        $cells[] = $cell;
      }
    }
    $matched = [];
    foreach ($cells as $cell) {
      $row_h3 = $this->normalizeH3((string) ($cell['h3_index'] ?? ''));
      $row_role = strtolower(trim((string) ($cell['cell_role'] ?? '')));
      $row_res = (int) ($cell['h3_resolution'] ?? 0);
      if ($row_role !== 'room_hex' || $row_res !== 14) {
        continue;
      }
      if ($row_h3 === $h3) {
        $matched[] = $cell;
      }
    }
    if (count($matched) !== 1) {
      return NULL;
    }
    $cell = $matched[0];
    return [
      'h3_index' => $h3,
      'dungeon_id' => (string) $cell['dungeon_id'],
      'room_id' => (string) $cell['room_id'],
      'q' => (int) $cell['source_q'],
      'r' => (int) $cell['source_r'],
      'level_q' => (int) $cell['source_q'],
      'level_r' => (int) $cell['source_r'],
    ];
  }

  /**
   * Locates a single campaign map owning an indexed room cell at the level.
   */
  private function locateIndexedActorCell(int $campaign_id, string $h3, string $world_id, int $level_id): ?array {
    $world_id = trim($world_id);
    $h3 = $this->normalizeH3($h3);
    if ($h3 === '') {
      return NULL;
    }
    $dungeons = [];
    foreach ($this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['dungeon_id', 'world_id', 'level_id'])
      ->condition('campaign_id', $campaign_id)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC) as $map) {
      if ((string) ($map['world_id'] ?? '') === $world_id
        && (int) ($map['level_id'] ?? 0) === $level_id
        && trim((string) ($map['dungeon_id'] ?? '')) !== '') {
        $dungeons[] = (string) $map['dungeon_id'];
      }
    }
    $dungeons = array_values(array_unique($dungeons));
    if ($dungeons === []) {
      return NULL;
    }
    $matched = [];
    foreach ($this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['dungeon_id', 'room_id', 'h3_index', 'source_q', 'source_r', 'cell_role', 'h3_resolution'])
      ->condition('dungeon_id', $dungeons, 'IN')
      ->condition('cell_role', 'room_hex')
      ->condition('h3_resolution', 14)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC) as $cell) {
      if (!in_array((string) ($cell['dungeon_id'] ?? ''), $dungeons, TRUE)) {
        continue;
      }
      if ($this->normalizeH3((string) ($cell['h3_index'] ?? '')) === $h3) {
        $matched[] = $cell;
      }
    }
    if (count($matched) !== 1) {
      return NULL;
    }
    $cell = $matched[0];
    return [
      'h3_index' => $h3,
      'dungeon_id' => (string) $cell['dungeon_id'],
      'room_id' => (string) $cell['room_id'],
      'q' => (int) $cell['source_q'],
      'r' => (int) $cell['source_r'],
      'level_q' => (int) $cell['source_q'],
      'level_r' => (int) $cell['source_r'],
    ];
  }

  private function normalizeH3(string $raw): string {
    $raw = strtolower(trim($raw));
    if (str_starts_with($raw, 'h3:')) {
      $raw = substr($raw, 3);
    }
    return ltrim($raw, '0');
  }

  private function countCampaignMapRows(int $campaign_id, string $dungeon_id): int {
    // Read through the PDO client: the bundled SQLite statement driver skips
    // rows when a prepared statement narrows on one campaign_id while the
    // table holds duplicate dungeon rows belonging to other campaigns.
    $rows = $this->database->getClientConnection()->query(
      'SELECT campaign_id, dungeon_id FROM ' . $this->database->getPrefix() . 'dc_campaign_maps',
    )->fetchAll(\PDO::FETCH_NUM);
    $count = 0;
    foreach ($rows as $row) {
      if (strval($row[1] ?? '') === $dungeon_id && (int) ($row[0] ?? 0) === $campaign_id) {
        $count++;
      }
    }
    return $count;
  }

  private function districtFromDungeonId(string $dungeon_id): ?string {
    $prefix = strtolower(trim(explode(':', $dungeon_id, 2)[0]));
    return preg_match('/^[0-9a-f]{15}$/D', $prefix)
      && H3SpatialHelper::h3CellResolution($prefix) === H3SpatialHelper::DISTRICT_RESOLUTION
      ? $prefix
      : NULL;
  }

  /**
   * Requires every scoped room to be owned exactly once by this campaign.
   */
  private function assertRoomAuthority(int $campaign_id, string $dungeon_id, array $cells, H3ScopeBudget $budget): void {
    $room_ids = array_map('strval', array_keys($cells));
    if ($room_ids === []) {
      return;
    }
    $room_rows = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_ids, 'IN')
      ->execute()
      ->fetchCol();
    if (count($room_rows) < count($room_ids)) {
      $rows = $this->database->getClientConnection()->query(
        'SELECT campaign_id, room_id FROM ' . $this->database->getPrefix() . 'dc_campaign_districts',
      )->fetchAll(\PDO::FETCH_ASSOC);
      $room_rows = [];
      $requested_rooms = array_fill_keys($room_ids, TRUE);
      foreach ($rows as $row) {
        $room_id = (string) ($row['room_id'] ?? '');
        if ((int) ($row['campaign_id'] ?? 0) === $campaign_id && isset($requested_rooms[$room_id])) {
          $room_rows[] = $room_id;
        }
      }
    }
    $budget->reserve(bindings: count($room_rows));
    $owned_rooms = [];
    foreach ($room_rows as $owned_room) {
      if (!is_string($owned_room) || !isset($cells[$owned_room]) || isset($owned_rooms[$owned_room])) {
        throw new \RuntimeException(sprintf('Campaign %d has ambiguous room authority in dungeon %s.', $campaign_id, $dungeon_id));
      }
      $owned_rooms[$owned_room] = TRUE;
    }
    if (count($owned_rooms) !== count($room_ids)) {
      throw new \RuntimeException(sprintf('Campaign %d is missing room authority for dungeon %s H3 scope.', $campaign_id, $dungeon_id));
    }
  }


  private function mapRowIdentity(array $map): ?array {
    $world_id = $map['world_id'] ?? NULL;
    $level_id = $map['level_id'] ?? NULL;
    $map_context_id = $map['map_context_id'] ?? NULL;
    if (!is_string($world_id) || trim($world_id) !== $world_id || $world_id === ''
      || (!is_int($level_id) && !is_numeric($level_id))
      || ($map_context_id !== NULL && (!is_string($map_context_id) || trim($map_context_id) !== $map_context_id))) {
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
