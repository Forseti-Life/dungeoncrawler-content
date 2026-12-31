<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Geometry\DistrictTransitionRules;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictPlanner;
use Drupal\dungeoncrawler_content\Service\Generation\DistrictProfileRegistry;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictSourceManifest;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * CRUD and sync for canonical dungeon connector definitions.
 *
 * Authority boundary:
 * - dungeoncrawler_content_connections = canonical template (source of truth)
 * - dc_campaign_connections = campaign-runtime instance (copied from canonical)
 *
 * Callers must never write connection data directly to dungeon_data JSON after
 * this service is initialized. The JSON blob is a legacy read path only.
 */
class ConnectorDefinitionService {

  /**
   * Valid connector kind values.
   */
  public const KINDS = [
    'hallway',
    'archway',
    'door',
    'hatch',
    'portcullis',
    'secret_door',
    'magical_barrier',
    'collapsed',
    'bridge',
    'stairs',
    'elevation_transition',
    'one_way_drop',
  ];
  private const VERTICAL_KINDS = ['stairs', 'elevation_transition'];

  /**
   * Valid direction values.
   */
  public const DIRECTIONS = ['bidirectional', 'one_way'];

  /**
   * Valid state values.
   */
  public const STATES = ['open', 'closed', 'locked', 'barred', 'trapped', 'triggered', 'destroyed'];

  public function __construct(
    protected readonly Connection $database,
  ) {}

  // ---------------------------------------------------------------------------
  // Canonical table: dungeoncrawler_content_connections
  // ---------------------------------------------------------------------------

  /**
   * Upsert one canonical connector. Returns the stable connection_id.
   *
   * @param array $data
   *   Keys: dungeon_id, from_room_id, to_room_id, kind, direction, default_state,
   *         trap_data, lock_data, requirements_data, description, travel_cost,
   *         is_discovered_default. connection_id is auto-derived when absent.
   *
   * @throws \InvalidArgumentException
   */
  public function saveCanonicalConnector(array $data): string {
    $this->validateConnectorData($data);
    $this->assertConnectorEndpointColumnsPresent('dungeoncrawler_content_connections');
    if (in_array((string) ($data['kind'] ?? ''), self::VERTICAL_KINDS, TRUE)) {
      $this->assertConnectorLayerFieldsPresent('dungeoncrawler_content_connections');
    }
    $endpoint_hexes = $this->requireConnectorEndpointHexes($data);
    $endpoint_h3 = $this->resolveConnectorEndpointH3Indexes($data, $endpoint_hexes);
    $this->assertInterDistrictH3Adjacency(array_replace($data, $endpoint_h3));
    $connection_id = $this->deriveConnectionId($data);
    $now = time();

    $fields = [
      'dungeon_id' => (string) $data['dungeon_id'],
      'to_dungeon_id' => trim((string) ($data['to_dungeon_id'] ?? '')) ?: NULL,
      'world_id' => $this->optionalString($data, 'world_id'),
      'from_level_id' => $this->optionalInteger($data, 'from_level_id'),
      'to_level_id' => $this->optionalInteger($data, 'to_level_id'),
      'from_room_id' => (string) $data['from_room_id'],
      'to_room_id' => (string) $data['to_room_id'],
      'from_hex_q' => $endpoint_hexes['from_hex']['q'],
      'from_hex_r' => $endpoint_hexes['from_hex']['r'],
      'to_hex_q' => $endpoint_hexes['to_hex']['q'],
      'to_hex_r' => $endpoint_hexes['to_hex']['r'],
      'from_h3_index_res14' => $endpoint_h3['from_h3_index_res14'],
      'to_h3_index_res14' => $endpoint_h3['to_h3_index_res14'],
      'direction' => (string) ($data['direction'] ?? 'bidirectional'),
      'kind' => (string) ($data['kind'] ?? 'hallway'),
      'default_state' => (string) ($data['default_state'] ?? 'open'),
      'trap_data' => isset($data['trap_data']) ? json_encode($data['trap_data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : NULL,
      'lock_data' => isset($data['lock_data']) ? json_encode($data['lock_data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : NULL,
      'requirements_data' => isset($data['requirements_data']) ? json_encode($data['requirements_data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : NULL,
      'description' => isset($data['description']) ? (string) $data['description'] : NULL,
      'travel_cost' => max(0, (int) ($data['travel_cost'] ?? 0)),
      'is_discovered_default' => empty($data['is_discovered_default']) ? 0 : 1,
      'updated' => $now,
    ];
    $updated_rows = $this->database->update('dungeoncrawler_content_connections')
      ->fields($fields)
      ->condition('connection_id', $connection_id)
      ->execute();
    if ((int) $updated_rows === 0) {
      $this->database->insert('dungeoncrawler_content_connections')
        ->fields($fields + [
          'connection_id' => $connection_id,
          'created' => $now,
        ])
        ->execute();
    }

    return $connection_id;
  }

  /**
   * Atomically save a connector edge set through the same canonical authority.
   *
   * @return list<string>
   */
  public function saveCanonicalConnectors(array $connectors): array {
    $transaction = $this->database->startTransaction();
    try {
      $ids = array_map(fn(array $connector): string => $this->saveCanonicalConnector($connector), $connectors);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return $ids;
  }

  /**
   * Require native cell adjacency and canonical membership for district edges.
   */
  public function assertInterDistrictH3Adjacency(array $data): void {
    if (empty($data['to_dungeon_id'])) {
      return;
    }
    $id = (string) ($data['connection_id'] ?? 'new');
    $from = strtolower(trim((string) ($data['from_h3_index_res14'] ?? '')));
    $to = strtolower(trim((string) ($data['to_h3_index_res14'] ?? '')));
    if ($from === '' || $to === '' || H3SpatialHelper::h3CellResolution($from) !== 14
      || H3SpatialHelper::h3CellResolution($to) !== 14) {
      throw new \RuntimeException("Connector $id requires native R14 endpoint cells.");
    }
    if (!in_array((string) ($data['kind'] ?? ''), self::VERTICAL_KINDS, TRUE)) {
      throw new \RuntimeException("Connector $id cannot authorize a horizontal district crossing; use native H3 movement.");
    }
    $levels = isset($data['from_level_id'], $data['to_level_id'])
      && abs((int) $data['from_level_id'] - (int) $data['to_level_id']) === 1;
    $neighbors = in_array($to, H3SpatialHelper::h3GridDisk($from, 1), TRUE);
    if (!$levels || !$neighbors) {
      throw new \RuntimeException("Connector $id has nonadjacent native H3/level endpoints: $from -> $to.");
    }
    foreach ([
      [(string) $data['dungeon_id'], $from, 'from_level_id'],
      [(string) $data['to_dungeon_id'], $to, 'to_level_id'],
    ] as [$district, $h3, $level_field]) {
      if ($this->activeDraftDistrictHasEndpoint(
        $district,
        $h3,
        (string) ($data['world_id'] ?? ''),
        (int) $data[$level_field],
      )) {
        continue;
      }
      $package = $this->database->select('dungeoncrawler_content_district_copy_packages', 'p')
        ->fields('p', ['world_id', 'level_id'])
        ->condition('dungeon_id', $district)
        ->orderBy('published_at', 'DESC')
        ->range(0, 1)->execute()->fetchAssoc();
      $exists = $this->database->select('dungeoncrawler_content_h3_room_cells', 'h')
        ->condition('dungeon_id', $district)
        ->condition('h3_index', $h3)
        ->condition('h3_resolution', 14)
        ->condition('cell_role', 'room_hex')
        ->countQuery()->execute()->fetchField();
      if (!is_array($package) || $package['world_id'] !== ($data['world_id'] ?? NULL)
        || (int) $package['level_id'] !== (int) $data[$level_field] || (int) $exists === 0) {
        throw new \RuntimeException("Connector $id endpoint $h3 is not in district $district at its declared world/level.");
      }
    }
  }

  private function activeDraftDistrictHasEndpoint(
    string $district_id,
    string $h3_index,
    string $world_id,
    int $level_id,
  ): bool {
    if (!$this->database->schema()->tableExists('dungeoncrawler_content_dungeon_editor_drafts')) {
      return FALSE;
    }
    $drafts = $this->database->select('dungeoncrawler_content_dungeon_editor_drafts', 'd')
      ->fields('d', ['dungeon_payload'])
      ->condition('dungeon_id', $district_id)
      ->condition('status', 'active')
      ->range(0, 2)
      ->execute()
      ->fetchCol();
    if (count($drafts) !== 1) {
      return FALSE;
    }
    try {
      $district = json_decode((string) $drafts[0], TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return FALSE;
    }
    if (!is_array($district)
      || ($district['metadata']['world_id'] ?? NULL) !== $world_id
      || (int) ($district['metadata']['level_id'] ?? PHP_INT_MIN) !== $level_id) {
      return FALSE;
    }
    $target = strtolower(trim($h3_index));
    $base_overrides = $district['metadata']['district_hex_overrides'][''] ?? [];
    if (is_array($base_overrides) && $base_overrides !== []) {
      try {
        $origin = H3SpatialHelper::districtOrigin($district);
        if ($origin !== NULL) {
          $anchor = H3SpatialHelper::latLngToH3Index(
            (float) $origin['latitude'],
            (float) $origin['longitude'],
            H3SpatialHelper::TACTICAL_RESOLUTION,
          );
          foreach ($base_overrides as $key => $override) {
            if (!is_array($override) || ($override['terrain_type'] ?? NULL) !== 'stairs') {
              continue;
            }
            if (!is_string($key) || !preg_match('/^(-?\d+):(-?\d+)$/', trim($key), $matches)) {
              continue;
            }
            $cell = H3SpatialHelper::h3CellAtOffset($anchor, (int) $matches[1], (int) $matches[2]);
            if ($cell === $target) {
              return TRUE;
            }
          }
        }
      }
      catch (\Throwable) {
        // Invalid or incomplete base metadata cannot match an endpoint.
      }
    }
    foreach ((array) ($district['room_placements'] ?? []) as $placement) {
      if (!is_array($placement)) {
        continue;
      }
      $version_id = trim((string) ($placement['version_id'] ?? ''));
      if ($version_id === '') {
        continue;
      }
      $room_payload = $this->database->select('dungeoncrawler_content_room_versions', 'v')
        ->fields('v', ['room_payload'])
        ->condition('version_id', $version_id)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if (!is_string($room_payload)) {
        continue;
      }
      try {
        $room = json_decode($room_payload, TRUE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException) {
        continue;
      }
      $anchor = (string) ($room['metadata']['district_footprint_anchor'] ?? '');
      if ($anchor === '') {
        continue;
      }
      foreach ((array) ($room['hexes'] ?? []) as $hex) {
        if (!is_array($hex)) {
          continue;
        }
        $level_hex = RoomPlacementTransformer::toLevel($hex, $placement);
        $cell = H3SpatialHelper::h3CellAtOffset(
          $anchor,
          (int) ($level_hex['q'] ?? 0),
          (int) ($level_hex['r'] ?? 0),
        );
        if ($cell === $target) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Load one canonical connector by connection_id. Returns null if not found.
   */
  public function loadCanonicalConnector(string $connection_id): ?array {
    $row = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c')
      ->condition('connection_id', $connection_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if (!$row) {
      return NULL;
    }
    $row = $this->decodeJsonFields($row, ['trap_data', 'lock_data', 'requirements_data']);
    return $this->hydrateEndpointHexes($row);
  }

  /**
   * Load all canonical connectors for a dungeon.
   *
   * @return array<int, array<string, mixed>>
   */
  public function loadCanonicalConnectorsForDungeon(string $dungeon_id): array {
    $rows = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c')
      ->condition('dungeon_id', $dungeon_id)
      ->execute()
      ->fetchAllAssoc('connection_id', \PDO::FETCH_ASSOC);

    return array_values(array_map(
      fn(array $row) => $this->hydrateEndpointHexes($this->decodeJsonFields($row, ['trap_data', 'lock_data', 'requirements_data'])),
      $rows
    ));
  }

  /**
   * Load all canonical connectors where a room is either endpoint.
   *
   * @return array<int, array<string, mixed>>
   */
  public function loadCanonicalConnectorsForRoom(string $room_id, string $dungeon_id = ''): array {
    $query = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c');
    $normalized_dungeon_id = trim($dungeon_id);
    if ($normalized_dungeon_id !== '') {
      $query->condition('dungeon_id', $normalized_dungeon_id);
    }
    $or = $query->orConditionGroup()
      ->condition('from_room_id', $room_id)
      ->condition('to_room_id', $room_id);
    $query->condition($or);

    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    return array_values(array_map(
      fn(array $row) => $this->hydrateEndpointHexes($this->decodeJsonFields($row, ['trap_data', 'lock_data', 'requirements_data'])),
      $rows
    ));
  }

  /**
   * Delete one canonical connector.
   */
  public function deleteCanonicalConnector(string $connection_id): void {
    $this->database->delete('dungeoncrawler_content_connections')
      ->condition('connection_id', $connection_id)
      ->execute();
  }

  // ---------------------------------------------------------------------------
  // Sync: import from legacy dungeon_data JSON blobs
  // ---------------------------------------------------------------------------

  /**
   * Sync canonical connectors from a dungeon's JSON blob.
   *
   * Reads dungeon_data.hex_map.connections and persists each to the canonical
   * table. Safe to run multiple times (upsert). Returns count of synced rows.
   *
   * @param string $dungeon_id
   * @param array $dungeon_data
   *   Decoded dungeon_data payload.
   */
  public function syncFromDungeonPayload(string $dungeon_id, array $dungeon_data): int {
    $raw_connections = [];
    if (is_array($dungeon_data['hex_map']['connections'] ?? NULL)) {
      $raw_connections = array_merge($raw_connections, $dungeon_data['hex_map']['connections']);
    }
    if (is_array($dungeon_data['connections'] ?? NULL)) {
      $raw_connections = array_merge($raw_connections, $dungeon_data['connections']);
    }

    $layout_map = $this->loadRoomLayoutMapForDungeonPayload($dungeon_data);
    $normalized_connectors = [];
    $count = 0;
    foreach ($raw_connections as $index => $raw) {
      if (!is_array($raw)) {
        throw new \InvalidArgumentException(sprintf(
          'Connector sync contract violation: %s connection[%d] must be an object payload.',
          $dungeon_id,
          (int) $index
        ));
      }

      $from = trim((string) ($raw['from_room_id'] ?? $raw['from_room'] ?? ''));
      $to = trim((string) ($raw['to_room_id'] ?? $raw['to_room'] ?? ''));
      if ($from === '' || $to === '') {
        throw new \InvalidArgumentException(sprintf(
          'Connector sync contract violation: %s connection[%d] missing from_room_id/to_room_id.',
          $dungeon_id,
          (int) $index
        ));
      }

      $normalized = ConnectorGenerationPolicy::normalizeFromRawJson($dungeon_id, $raw);
      $normalized = $this->enforceEndpointHexContract($normalized, $layout_map, $dungeon_id, 'json_connection');
      $connection_id = $this->deriveConnectionId($normalized);
      $normalized_connectors[$connection_id] = $normalized;
    }

    foreach ($this->synthesizeConnectorsFromRoomExitLayouts($dungeon_id, $dungeon_data) as $synthesized) {
      $synthesized = $this->enforceEndpointHexContract($synthesized, $layout_map, $dungeon_id, 'layout_exit');
      $connection_id = $this->deriveConnectionId($synthesized);
      if (!isset($normalized_connectors[$connection_id])) {
        $normalized_connectors[$connection_id] = $synthesized;
      }
    }

    foreach ($normalized_connectors as $normalized) {
      $this->saveCanonicalConnector($normalized);
      $count++;
    }

    return $count;
  }

  /**
   * Build canonical connector rows from room layout_data.exits when JSON
   * connection arrays are incomplete.
   *
   * All synthesized connectors default to bidirectional unless authoring
   * explicitly provides one-way edges through connector tables.
   *
   * @return array<int, array<string, mixed>>
   *   Canonical connector payload rows.
   */
  protected function synthesizeConnectorsFromRoomExitLayouts(string $dungeon_id, array $dungeon_data): array {
    $room_ids = [];
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room_entry) {
      $room_id = '';
      if (is_array($room_entry)) {
        $room_id = trim((string) ($room_entry['room_id'] ?? ''));
      }
      elseif (is_string($room_entry)) {
        $room_id = trim($room_entry);
      }
      if ($room_id !== '') {
        $room_ids[$room_id] = TRUE;
      }
    }
    if ($room_ids === []) {
      return [];
    }

    $rows = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['room_id', 'layout_data'])
      ->condition('room_id', array_keys($room_ids), 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (!is_array($rows) || $rows === []) {
      throw new \InvalidArgumentException(sprintf(
        'Connector sync contract violation: canonical room layout rows are missing for dungeon %s.',
        $dungeon_id
      ));
    }

    $connectors = [];
    $seen_pairs = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $from_room_id = trim((string) ($row['room_id'] ?? ''));
      if ($from_room_id === '') {
        continue;
      }

      $layout_data = json_decode((string) ($row['layout_data'] ?? ''), TRUE);
      if (!is_array($layout_data)) {
        throw new \InvalidArgumentException(sprintf(
          'Connector sync contract violation: room %s in dungeon %s has invalid layout_data JSON.',
          $from_room_id,
          $dungeon_id
        ));
      }
      $layout_hexes = is_array($layout_data['hexes'] ?? NULL) ? $layout_data['hexes'] : [];
      if ($layout_hexes === []) {
        throw new \InvalidArgumentException(sprintf(
          'Connector sync contract violation: room %s in dungeon %s has no layout_data.hexes.',
          $from_room_id,
          $dungeon_id
        ));
      }
      $exit_links = is_array($layout_data['exits'] ?? NULL) ? $layout_data['exits'] : [];
      foreach ($exit_links as $exit_link) {
        if (!is_array($exit_link)) {
          continue;
        }
        $to_room_id = trim((string) ($exit_link['target_room_id'] ?? ''));
        if ($to_room_id === '' || $to_room_id === $from_room_id) {
          continue;
        }

        $pair = [$from_room_id, $to_room_id];
        sort($pair, SORT_STRING);
        $pair_key = $pair[0] . '::' . $pair[1];
        if (isset($seen_pairs[$pair_key])) {
          continue;
        }
        $seen_pairs[$pair_key] = TRUE;

        $connectors[] = [
          'dungeon_id' => $dungeon_id,
          'from_room_id' => $from_room_id,
          'to_room_id' => $to_room_id,
          'kind' => 'hallway',
          'direction' => 'bidirectional',
          'default_state' => 'open',
          'trap_data' => NULL,
          'lock_data' => NULL,
          'requirements_data' => NULL,
          'description' => 'Synthesized from canonical layout_data.exits',
          'travel_cost' => 0,
          'is_discovered_default' => 1,
        ];
      }
    }

    return $connectors;
  }

  /**
   * Sync all 19 canonical dungeons from their JSON blobs.
   *
   * @return array<string, int>
   *   Map of dungeon_id => synced connector count.
   */
  public function syncAllCanonicalDungeons(): array {
    $rows = $this->database->select('dungeoncrawler_content_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'dungeon_data'])
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $summary = [];
    foreach ($rows as $row) {
      $dungeon_id = (string) $row['dungeon_id'];
      $dungeon_data = json_decode((string) $row['dungeon_data'], TRUE) ?? [];
      $summary[$dungeon_id] = $this->syncFromDungeonPayload($dungeon_id, $dungeon_data);
    }

    return $summary;
  }

  // ---------------------------------------------------------------------------
  // Campaign table: dc_campaign_connections
  // ---------------------------------------------------------------------------

  /**
   * Atomically project a pair of immutable campaign-private canonical stairs.
   *
   * Both source snapshots and both campaign district copies must already exist
   * in the caller's transaction. No shared-library definition is published.
   *
   * @return list<string>
   *   Directional connector IDs.
   */
  public function saveCampaignCanonicalPairedStairs(int $campaign_id, string $upper_runtime_id, string $lower_runtime_id): array {
    if (!$this->database->inTransaction() || $campaign_id <= 0
      || $upper_runtime_id === '' || $lower_runtime_id === '' || $upper_runtime_id === $lower_runtime_id) {
      throw new \InvalidArgumentException('campaign_canonical_stairs_transaction_or_identity_invalid');
    }
    $layers = [];
    foreach ([$upper_runtime_id, $lower_runtime_id] as $runtime_id) {
      $map = $this->database->select('dc_campaign_maps', 'm')
        ->fields('m', ['source_dungeon_id', 'world_id', 'level_id'])
        ->condition('campaign_id', $campaign_id)->condition('dungeon_id', $runtime_id)
        ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($map) !== 1) {
        throw new \RuntimeException('campaign_canonical_stairs_map_invalid');
      }
      $manifest_id = ForestCaveDistrictSourceManifest::id($campaign_id, (string) $map[0]['source_dungeon_id']);
      $source = $this->database->select('dc_forest_cave_district_sources', 's')
        ->fields('s')->condition('campaign_id', $campaign_id)
        ->condition('source_id', $manifest_id)->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
      if (count($source) !== 1 || !hash_equals((string) $source[0]['payload_hash'], hash('sha256', (string) $source[0]['source_payload']))) {
        throw new \RuntimeException('campaign_canonical_stairs_source_invalid');
      }
      $snapshot = json_decode((string) $source[0]['source_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
      $request = $snapshot['request'] ?? NULL;
      $aggregate = $snapshot['canonical']['aggregate'] ?? NULL;
      if (!is_array($request) || !is_array($aggregate)
        || ($request['campaign_id'] ?? NULL) !== $campaign_id
        || ($request['world_id'] ?? NULL) !== $map[0]['world_id']
        || ($request['level_id'] ?? NULL) !== (int) $map[0]['level_id']
        || ($snapshot['proposal']['level'] ?? NULL) !== (int) $map[0]['level_id']
        || ($aggregate['metadata']['world_id'] ?? NULL) !== $map[0]['world_id']
        || ($aggregate['metadata']['level_id'] ?? NULL) !== (int) $map[0]['level_id']
        || ($aggregate['metadata']['generated_campaign_id'] ?? NULL) !== $campaign_id) {
        throw new \RuntimeException('campaign_canonical_stairs_source_scope_invalid');
      }
      $layers[] = ['runtime' => $runtime_id, 'request' => $request, 'snapshot' => $snapshot];
    }
    [$upper, $lower] = $layers;
    if ($upper['request']['world_id'] !== $lower['request']['world_id']
      || $upper['request']['district_h3'] !== $lower['request']['district_h3']
      || $upper['request']['level_id'] - 1 !== $lower['request']['level_id']
      || $upper['request']['seed'] !== $lower['request']['seed']
      || $upper['request']['party_level'] !== $lower['request']['party_level']
      || $upper['request']['population_rule'] !== $lower['request']['population_rule']
      || ($upper['request']['vertical_rule'] ?? 'planner') !== ($lower['request']['vertical_rule'] ?? 'planner')) {
      throw new \RuntimeException('campaign_canonical_stairs_pair_identity_invalid');
    }
    $paired_below = ($upper['request']['vertical_rule'] ?? 'planner') === 'paired_below'
      && (int) $upper['request']['level_id'] === 0;
    if (
      !$paired_below
      && !ForestCaveDistrictPlanner::proposesDownward(
        (string) $campaign_id,
        $upper['request']['world_id'],
        $upper['request']['district_h3'],
        $upper['request']['level_id'],
        DistrictProfileRegistry::profileForLevel((int) $upper['request']['level_id']),
      )
    ) {
      throw new \RuntimeException('campaign_canonical_stairs_not_selected');
    }
    $upper_transition = $this->snapshotVerticalTransition($upper['snapshot'], 'down');
    $lower_transition = $this->snapshotVerticalTransition($lower['snapshot'], 'up');
    $generalized = $upper_transition !== NULL || $lower_transition !== NULL;
    if ($generalized) {
      if (!is_array($upper_transition) || !is_array($lower_transition)) {
        throw new \RuntimeException('campaign_canonical_transition_pair_invalid');
      }
      $path = $upper_transition['path_h3'] ?? NULL;
      if (!is_array($path) || !array_is_list($path)
        || count($path) < DistrictTransitionRules::MIN_PATH_LENGTH
        || count($path) > DistrictTransitionRules::MAX_PATH_LENGTH
        || $path !== ($lower_transition['path_h3'] ?? NULL)
        || count(array_unique($path)) !== count($path)) {
        throw new \RuntimeException('campaign_canonical_transition_path_invalid');
      }
      $expected_upper = DistrictTransitionRules::elevationProfileForLength(TRUE, count($path));
      $expected_lower = DistrictTransitionRules::elevationProfileForLength(FALSE, count($path));
      if (($upper_transition['elevations_ft'] ?? NULL) !== $expected_upper
        || ($lower_transition['elevations_ft'] ?? NULL) !== $expected_lower) {
        throw new \RuntimeException('campaign_canonical_transition_elevation_invalid');
      }
    }
    else {
      $path = $upper['snapshot']['proposal']['stairs']['down'] ?? NULL;
      if (!is_array($path) || !array_is_list($path) || count($path) !== 5
        || $path !== ($lower['snapshot']['proposal']['stairs']['up'] ?? NULL)
        || count(array_unique($path)) !== 5) {
        throw new \RuntimeException('campaign_canonical_stairs_path_invalid');
      }
    }
    $threshold_hexes = [];
    foreach ($layers as $index => $layer) {
      $proposal = $layer['snapshot']['proposal'];
      $hexes = array_column((array) ($layer['snapshot']['canonical']['aggregate']['metadata']['compiled_surface']['hexes'] ?? []), NULL, 'h3_index_res14');
      $layout_json = $this->database->select('dc_campaign_districts', 'd')->fields('d', ['layout_data'])
        ->condition('campaign_id', $campaign_id)->condition('room_id', $layer['runtime'])
        ->range(0, 1)->execute()->fetchField();
      $layout = is_string($layout_json) ? json_decode($layout_json, TRUE, 512, JSON_THROW_ON_ERROR) : NULL;
      $runtime_hexes = array_column((array) ($layout['hexes'] ?? []), NULL, 'h3_index_res14');
      $protected = array_fill_keys((array) ($proposal['protected_cells'] ?? []), TRUE);
      $blocked = array_fill_keys(array_column((array) ($proposal['obstacles'] ?? []), 'h3_index'), TRUE);
      foreach ($path as $step => $cell) {
        if (!is_string($cell) || H3SpatialHelper::h3CellResolution($cell) !== 14
          || H3SpatialHelper::h3CellParent($cell, 10) !== $upper['request']['district_h3']
          || ($step > 0 && !in_array($cell, H3SpatialHelper::h3GridDisk($path[$step - 1], 1), TRUE))
          || !isset($protected[$cell]) || isset($blocked[$cell])) {
          throw new \RuntimeException('campaign_canonical_stairs_path_not_protected');
        }
        $hex = $hexes[$cell] ?? NULL;
        $expected_elevation = $generalized
          ? (int) ($index === 0 ? $upper_transition : $lower_transition)['elevations_ft'][$step]
          : (($index === 0 ? 0 : 20) - 5 * $step);
        if (!is_array($hex)
          || (!$generalized && ($hex['terrain_type'] ?? NULL) !== 'stairs')
          || (!$generalized && empty($hex['passable']))
          || ($hex['elevation_ft'] ?? NULL) !== $expected_elevation
          || !is_int($hex['q'] ?? NULL) || !is_int($hex['r'] ?? NULL)) {
          throw new \RuntimeException(
            $generalized ? 'campaign_canonical_transition_profile_invalid' : 'campaign_canonical_stairs_profile_invalid'
          );
        }
        $runtime_hex = $runtime_hexes[$cell] ?? NULL;
        if (!is_array($runtime_hex)
          || (!$generalized && ($runtime_hex['terrain_type'] ?? NULL) !== 'stairs')
          || (!$generalized && empty($runtime_hex['passable']))
          || ($runtime_hex['elevation_ft'] ?? NULL) !== $hex['elevation_ft']
          || ($runtime_hex['q'] ?? NULL) !== $hex['q'] || ($runtime_hex['r'] ?? NULL) !== $hex['r']) {
          throw new \RuntimeException(
            $generalized ? 'campaign_canonical_transition_runtime_profile_invalid' : 'campaign_canonical_stairs_runtime_profile_invalid'
          );
        }
        $mapped = $this->database->select('dungeoncrawler_content_h3_room_cells', 'h')
          ->condition('dungeon_id', $layer['runtime'])->condition('room_id', $layer['runtime'])
          ->condition('h3_resolution', 14)->condition('cell_role', 'room_hex')->condition('h3_index', $cell)
          ->condition('source_q', $hex['q'])->condition('source_r', $hex['r'])->countQuery()->execute()->fetchField();
        if ((int) $mapped !== 1) {
          throw new \RuntimeException('campaign_canonical_stairs_runtime_mapping_invalid');
        }
        if ($step === count($path) - 1) {
          $threshold_hexes[$index] = ['q' => $hex['q'], 'r' => $hex['r']];
        }
      }
    }
    $ids = [];
    $transaction = $this->database->startTransaction();
    try {
      foreach ([[0, 1], [1, 0]] as [$from, $to]) {
        $transfer_h3 = $path[count($path) - 1];
        $id = ($generalized ? 'fc-transition-' : 'fc-stair-') . substr(hash('sha256', json_encode([
          $campaign_id, $layers[$from]['runtime'], $layers[$to]['runtime'], $transfer_h3,
        ], JSON_THROW_ON_ERROR)), 0, 48);
        $data = [
          'connection_id' => $id,
          'dungeon_id' => $layers[$from]['runtime'], 'to_dungeon_id' => $layers[$to]['runtime'],
          'world_id' => $upper['request']['world_id'],
          'from_level_id' => $layers[$from]['request']['level_id'], 'to_level_id' => $layers[$to]['request']['level_id'],
          'from_room_id' => $layers[$from]['runtime'], 'to_room_id' => $layers[$to]['runtime'],
          'from_hex' => $threshold_hexes[$from], 'to_hex' => $threshold_hexes[$to],
          'from_h3_index_res14' => $transfer_h3, 'to_h3_index_res14' => $transfer_h3,
          'kind' => $generalized ? 'elevation_transition' : 'stairs',
          'direction' => 'one_way', 'default_state' => 'open',
          'requirements_data' => $generalized ? [
            'allowed_movement_modes' => $upper_transition['allowed_movement_modes'] ?? ['land', 'climb'],
            'transition_id' => $upper_transition['transition_id'] ?? NULL,
          ] : NULL,
          'is_discovered_default' => 1, 'description' => 'Campaign-canonical paired district elevation transition.',
        ];
        $existing = $this->database->select('dc_campaign_connections', 'c')->fields('c')
          ->condition('campaign_id', $campaign_id)->condition('connection_id', $id)
          ->range(0, 2)->execute()->fetchAll(\PDO::FETCH_ASSOC);
        if (count($existing) > 1) {
          throw new \RuntimeException('campaign_canonical_stairs_connector_conflict');
        }
        if ($existing !== []) {
          $row = $existing[0];
          foreach (['dungeon_id', 'to_dungeon_id', 'world_id', 'from_level_id', 'to_level_id', 'from_room_id', 'to_room_id', 'from_h3_index_res14', 'to_h3_index_res14', 'kind', 'direction'] as $field) {
            if ((string) ($row[$field] ?? '') !== (string) $data[$field]) {
              throw new \RuntimeException('campaign_canonical_stairs_connector_conflict');
            }
          }
          foreach (['from', 'to'] as $endpoint) {
            foreach (['q', 'r'] as $coordinate) {
              if ((int) ($row[$endpoint . '_hex_' . $coordinate] ?? PHP_INT_MAX) !== $data[$endpoint . '_hex'][$coordinate]) {
                throw new \RuntimeException('campaign_canonical_stairs_connector_conflict');
              }
            }
          }
        }
        else {
          $this->saveCampaignConnector($campaign_id, $data);
        }
        $ids[] = $id;
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    return $ids;
  }

  /**
   * Upsert one campaign-scoped connector instance. Returns connection_id.
   */
  public function saveCampaignConnector(int $campaign_id, array $data): string {
    $this->validateConnectorData($data);
    $this->assertConnectorEndpointColumnsPresent('dc_campaign_connections');
    if (in_array((string) ($data['kind'] ?? ''), self::VERTICAL_KINDS, TRUE)) {
      $this->assertConnectorLayerFieldsPresent('dc_campaign_connections');
    }
    $to_dungeon_id = trim((string) ($data['to_dungeon_id'] ?? ''));
    $endpoint_hexes = $this->requireConnectorEndpointHexes($data);
    $endpoint_h3 = $this->resolveConnectorEndpointH3Indexes($data, $endpoint_hexes);
    $connection_id = $this->deriveConnectionId($data);
    $now = time();

    $fields = [
      'dungeon_id' => (string) $data['dungeon_id'],
      'to_dungeon_id' => $to_dungeon_id !== '' ? $to_dungeon_id : NULL,
      'world_id' => $this->optionalString($data, 'world_id'),
      'from_level_id' => $this->optionalInteger($data, 'from_level_id'),
      'to_level_id' => $this->optionalInteger($data, 'to_level_id'),
      'from_room_id' => (string) $data['from_room_id'],
      'to_room_id' => (string) $data['to_room_id'],
      'from_hex_q' => $endpoint_hexes['from_hex']['q'],
      'from_hex_r' => $endpoint_hexes['from_hex']['r'],
      'to_hex_q' => $endpoint_hexes['to_hex']['q'],
      'to_hex_r' => $endpoint_hexes['to_hex']['r'],
      'from_h3_index_res14' => $endpoint_h3['from_h3_index_res14'],
      'to_h3_index_res14' => $endpoint_h3['to_h3_index_res14'],
      'direction' => (string) ($data['direction'] ?? 'bidirectional'),
      'kind' => (string) ($data['kind'] ?? 'hallway'),
      'state' => (string) ($data['state'] ?? $data['default_state'] ?? 'open'),
      'trap_data' => isset($data['trap_data']) ? json_encode($data['trap_data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : NULL,
      'lock_data' => isset($data['lock_data']) ? json_encode($data['lock_data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : NULL,
      'requirements_data' => isset($data['requirements_data']) ? json_encode($data['requirements_data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : NULL,
      'description' => isset($data['description']) ? (string) $data['description'] : NULL,
      'travel_cost' => max(0, (int) ($data['travel_cost'] ?? 0)),
      'is_discovered' => empty($data['is_discovered_default']) && empty($data['is_discovered']) ? 0 : 1,
      'is_passable' => $this->computeIsPassable((string) ($data['state'] ?? $data['default_state'] ?? 'open')),
      'source_connection_id' => isset($data['connection_id']) ? (string) $data['connection_id'] : NULL,
      'updated' => $now,
    ];
    $updated_rows = $this->database->update('dc_campaign_connections')
      ->fields($fields)
      ->condition('campaign_id', $campaign_id)
      ->condition('connection_id', $connection_id)
      ->execute();
    if ((int) $updated_rows === 0) {
      $this->database->insert('dc_campaign_connections')
        ->fields($fields + [
          'campaign_id' => $campaign_id,
          'connection_id' => $connection_id,
          'created' => $now,
        ])
        ->execute();
    }

    return $connection_id;
  }

  /**
   * Resolve one directional generated transition from a source snapshot.
   */
  private function snapshotVerticalTransition(array $snapshot, string $direction): ?array {
    foreach ((array) ($snapshot['proposal']['vertical_transitions'] ?? []) as $transition) {
      if (is_array($transition) && ($transition['direction'] ?? NULL) === $direction) {
        return $transition;
      }
    }
    return NULL;
  }

  /**
   * Load one campaign connector by connection_id. Falls back to canonical.
   *
   * Lookup priority: dc_campaign_connections → dungeoncrawler_content_connections.
   */
  public function loadCampaignConnector(int $campaign_id, string $connection_id): ?array {
    $row = $this->database->select('dc_campaign_connections', 'c')
      ->fields('c')
      ->condition('campaign_id', $campaign_id)
      ->condition('connection_id', $connection_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    if ($row) {
      return $this->hydrateEndpointHexes($this->decodeJsonFields($row, ['trap_data', 'lock_data', 'requirements_data']));
    }

    return $this->loadCanonicalConnector($connection_id);
  }

  /**
   * Resolve one connector-authorized move between adjacent H3 layers.
   */
  public function resolveCampaignLevelTransition(
      int $campaign_id,
      string $world_id,
      int $from_level_id,
      int $to_level_id,
      string $from_h3,
      array $from_dungeon_ids,
      array $to_dungeon_ids,
      bool $required = TRUE,
    ): ?array {
      $from_h3 = strtolower(trim($from_h3));
      $world_id = trim($world_id);
      if ($campaign_id <= 0 || $world_id === '' || $from_h3 === ''
        || $from_dungeon_ids === [] || $to_dungeon_ids === []) {
        throw new \InvalidArgumentException('Level transition resolution requires campaign, world, cell, and dungeon scopes.');
      }
      $result = $this->database->select('dc_campaign_connections', 'c')
        ->fields('c')
        ->condition('campaign_id', $campaign_id)
        ->execute();
      $rows = [];
      while (($row = $result->fetchAssoc()) !== FALSE) {
        $rows[] = $row;
      }
      $matches = [];
      foreach ($rows as $row) {
        if ((string) ($row['world_id'] ?? '') !== $world_id) {
          continue;
        }
        if (!in_array((string) ($row['kind'] ?? ''), self::VERTICAL_KINDS, TRUE)
          || empty($row['is_passable'])
          || (string) ($row['state'] ?? 'open') === 'destroyed') {
          continue;
        }
        $bidirectional = strtolower(trim((string) ($row['direction'] ?? 'bidirectional'))) === 'bidirectional';
        if ((int) ($row['from_level_id'] ?? PHP_INT_MIN) === $from_level_id
          && (int) ($row['to_level_id'] ?? PHP_INT_MAX) === $to_level_id
          && strtolower(trim((string) ($row['from_h3_index_res14'] ?? ''))) === $from_h3
          && in_array((string) $row['dungeon_id'], $from_dungeon_ids, TRUE)
          && in_array((string) $row['to_dungeon_id'], $to_dungeon_ids, TRUE)) {
          $matches[] = [
            'connection_id' => (string) $row['connection_id'],
            'world_id' => $world_id,
            'level_id' => $to_level_id,
            'dungeon_id' => (string) $row['to_dungeon_id'],
            'room_id' => (string) $row['to_room_id'],
            'local_hex' => ['q' => (int) $row['to_hex_q'], 'r' => (int) $row['to_hex_r']],
            'h3_index_res14' => strtolower(trim((string) $row['to_h3_index_res14'])),
            'kind' => (string) ($row['kind'] ?? 'stairs'),
            'requirements_data' => $this->decodeJsonValue($row['requirements_data'] ?? NULL),
          ];
          continue;
        }
        if ($bidirectional
          && (int) ($row['to_level_id'] ?? PHP_INT_MIN) === $from_level_id
          && (int) ($row['from_level_id'] ?? PHP_INT_MAX) === $to_level_id
          && strtolower(trim((string) ($row['to_h3_index_res14'] ?? ''))) === $from_h3
          && in_array((string) $row['to_dungeon_id'], $from_dungeon_ids, TRUE)
          && in_array((string) $row['dungeon_id'], $to_dungeon_ids, TRUE)) {
          $matches[] = [
            'connection_id' => (string) $row['connection_id'],
            'world_id' => $world_id,
            'level_id' => $to_level_id,
            'dungeon_id' => (string) $row['dungeon_id'],
            'room_id' => (string) $row['from_room_id'],
            'local_hex' => ['q' => (int) $row['from_hex_q'], 'r' => (int) $row['from_hex_r']],
            'h3_index_res14' => strtolower(trim((string) $row['from_h3_index_res14'])),
            'kind' => (string) ($row['kind'] ?? 'stairs'),
            'requirements_data' => $this->decodeJsonValue($row['requirements_data'] ?? NULL),
          ];
        }
      }
      if (count($matches) === 0 && !$required) {
        return NULL;
      }
      if (count($matches) !== 1) {
        throw new \RuntimeException(sprintf(
          'Campaign %d has %d valid stair connectors for world %s level %d H3 %s to level %d; expected exactly one.',
          $campaign_id,
          count($matches),
          $world_id,
          $from_level_id,
          $from_h3,
          $to_level_id,
        ));
      }
      return $matches[0];
  }

  private function decodeJsonValue(mixed $value): array {
    if (!is_string($value) || trim($value) === '') {
      return [];
    }
    $decoded = json_decode($value, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * Load all campaign connectors for a dungeon. Falls back to canonical rows.
   *
   * @return array<int, array<string, mixed>>
   */
  public function loadCampaignConnectorsForDungeon(int $campaign_id, string $dungeon_id = ''): array {
    $campaign_query = $this->database->select('dc_campaign_connections', 'c')
      ->fields('c')
      ->condition('campaign_id', $campaign_id);
    if (trim($dungeon_id) !== '') {
      $campaign_query->condition(
        $campaign_query->orConditionGroup()
          ->condition('dungeon_id', $dungeon_id)
          ->condition('to_dungeon_id', $dungeon_id)
      );
    }
    $campaign_rows = $campaign_query->execute()
      ->fetchAllAssoc('connection_id', \PDO::FETCH_ASSOC);

    $canonical_query = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c');
    if (trim($dungeon_id) !== '') {
      $canonical_query->condition('dungeon_id', $dungeon_id);
    }
    $canonical_rows = $canonical_query->execute()
      ->fetchAllAssoc('connection_id', \PDO::FETCH_ASSOC);

    $merged_rows = $canonical_rows;
    foreach ($campaign_rows as $connection_id => $campaign_row) {
      $merged_rows[$connection_id] = $campaign_row;
    }
    $merged_rows = $this->augmentCampaignConnectorRowsFromCampaignRoomExits($campaign_id, $dungeon_id, $merged_rows);

    return array_values(array_map(
      fn(array $row) => $this->hydrateEndpointHexes($this->decodeJsonFields($row, ['trap_data', 'lock_data', 'requirements_data'])),
      $merged_rows
    ));
  }

  /**
   * Load all campaign connectors where a room is either endpoint.
   *
   * @return array<int, array<string, mixed>>
   */
  public function loadCampaignConnectorsForRoom(int $campaign_id, string $room_id): array {
    $query = $this->database->select('dc_campaign_connections', 'c')
      ->fields('c')
      ->condition('campaign_id', $campaign_id);
    $or = $query->orConditionGroup()
      ->condition('from_room_id', $room_id)
      ->condition('to_room_id', $room_id);
    $query->condition($or);

    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);

    $campaign_rows = [];
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $connection_id = trim((string) ($row['connection_id'] ?? ''));
      if ($connection_id === '') {
        continue;
      }
      $campaign_rows[$connection_id] = $row;
    }

    $canonical_query = $this->database->select('dungeoncrawler_content_connections', 'c')
      ->fields('c');
    $canonical_or = $canonical_query->orConditionGroup()
      ->condition('from_room_id', $room_id)
      ->condition('to_room_id', $room_id);
    $canonical_query->condition($canonical_or);
    $canonical_rows = $canonical_query->execute()->fetchAllAssoc('connection_id', \PDO::FETCH_ASSOC);

    $merged_rows = $canonical_rows;
    foreach ($campaign_rows as $connection_id => $campaign_row) {
      $merged_rows[$connection_id] = $campaign_row;
    }
    $merged_rows = $this->augmentCampaignConnectorRowsFromCampaignRoomExits($campaign_id, '', $merged_rows);

    return array_values(array_map(
      fn(array $row) => $this->hydrateEndpointHexes($this->decodeJsonFields($row, ['trap_data', 'lock_data', 'requirements_data'])),
      $merged_rows
    ));
  }

  /**
   * Backfill missing connector rows from authored campaign room exits.
   *
   * This keeps navigation authoritative to table rows while preventing
   * partially-copied campaign connector sets from hiding valid authored exits.
   *
   * @param array<string, array<string, mixed>> $rows_by_connection_id
   *   Existing connector rows keyed by connection_id.
   *
   * @return array<string, array<string, mixed>>
   *   Augmented connector rows keyed by connection_id.
   */
  protected function augmentCampaignConnectorRowsFromCampaignRoomExits(int $campaign_id, string $dungeon_id, array $rows_by_connection_id): array {
    if ($campaign_id <= 0) {
      return $rows_by_connection_id;
    }

    $room_rows = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id', 'name', 'layout_data', 'contents_data'])
      ->condition('campaign_id', $campaign_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (!is_array($room_rows) || $room_rows === []) {
      return $rows_by_connection_id;
    }

    $edge_keys = [];
    $candidate_room_ids = [];
    foreach ($rows_by_connection_id as $row) {
      if (!is_array($row)) {
        continue;
      }
      $from_room_id = trim((string) ($row['from_room_id'] ?? ''));
      $to_room_id = trim((string) ($row['to_room_id'] ?? ''));
      if ($from_room_id === '' || $to_room_id === '') {
        continue;
      }
      $edge_keys[$from_room_id . '>' . $to_room_id] = TRUE;
      $candidate_room_ids[$from_room_id] = TRUE;
      $candidate_room_ids[$to_room_id] = TRUE;
      $direction = strtolower(trim((string) ($row['direction'] ?? '')));
      if ($direction !== 'one_way') {
        $edge_keys[$to_room_id . '>' . $from_room_id] = TRUE;
      }
    }

    $authored_exits = [];
    $room_name_map = [];
    foreach ($room_rows as $room_row) {
      if (!is_array($room_row)) {
        continue;
      }
      $from_room_id = trim((string) ($room_row['room_id'] ?? ''));
      if ($from_room_id === '') {
        continue;
      }
      $from_room_name = trim((string) ($room_row['name'] ?? ''));
      if ($from_room_name !== '' && !isset($room_name_map[$from_room_id])) {
        $room_name_map[$from_room_id] = $from_room_name;
      }
      $contents_data = json_decode((string) $room_row['contents_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      if (($contents_data['_source']['kind'] ?? NULL) === 'published_dungeon') {
        continue;
      }
      $layout_data = json_decode((string) ($room_row['layout_data'] ?? '{}'), TRUE);
      if (!is_array($layout_data)) {
        continue;
      }
      foreach ((array) ($layout_data['exits'] ?? []) as $exit) {
        if (!is_array($exit)) {
          continue;
        }
        $to_room_id = trim((string) ($exit['target_room_id'] ?? ''));
        if ($to_room_id === '' || $to_room_id === $from_room_id) {
          continue;
        }
        $authored_exits[] = [
          'from_room_id' => $from_room_id,
          'to_room_id' => $to_room_id,
          'from_hex_q' => is_numeric($exit['q'] ?? NULL) ? (int) $exit['q'] : NULL,
          'from_hex_r' => is_numeric($exit['r'] ?? NULL) ? (int) $exit['r'] : NULL,
        ];
        $candidate_room_ids[$from_room_id] = TRUE;
        $candidate_room_ids[$to_room_id] = TRUE;
      }
    }
    if ($authored_exits === []) {
      return $rows_by_connection_id;
    }

    $canonical_by_edge = [];
    if ($candidate_room_ids !== []) {
      $missing_name_ids = array_values(array_filter(array_keys($candidate_room_ids), static function (string $room_id) use ($room_name_map): bool {
        return !isset($room_name_map[$room_id]);
      }));
      if ($missing_name_ids !== []) {
        $name_rows = $this->database->select('dungeoncrawler_content_rooms', 'r')
          ->fields('r', ['room_id', 'name'])
          ->condition('room_id', $missing_name_ids, 'IN')
          ->execute()
          ->fetchAll(\PDO::FETCH_ASSOC);
        foreach ((array) $name_rows as $name_row) {
          if (!is_array($name_row)) {
            continue;
          }
          $room_id = trim((string) ($name_row['room_id'] ?? ''));
          $room_name = trim((string) ($name_row['name'] ?? ''));
          if ($room_id !== '' && $room_name !== '' && !isset($room_name_map[$room_id])) {
            $room_name_map[$room_id] = $room_name;
          }
        }
      }

      $canonical_query = $this->database->select('dungeoncrawler_content_connections', 'c')
        ->fields('c');
      $canonical_query->condition(
        $canonical_query->orConditionGroup()
          ->condition('from_room_id', array_keys($candidate_room_ids), 'IN')
          ->condition('to_room_id', array_keys($candidate_room_ids), 'IN')
      );
      $canonical_rows = $canonical_query->execute()->fetchAll(\PDO::FETCH_ASSOC);
      foreach ((array) $canonical_rows as $canonical_row) {
        if (!is_array($canonical_row)) {
          continue;
        }
        $from_room_id = trim((string) ($canonical_row['from_room_id'] ?? ''));
        $to_room_id = trim((string) ($canonical_row['to_room_id'] ?? ''));
        if ($from_room_id === '' || $to_room_id === '') {
          continue;
        }
        $canonical_by_edge[$from_room_id . '>' . $to_room_id] = $canonical_row;
      }
    }

    foreach ($authored_exits as $authored_exit) {
      $from_room_id = (string) $authored_exit['from_room_id'];
      $to_room_id = (string) $authored_exit['to_room_id'];
      $edge_key = $from_room_id . '>' . $to_room_id;
      if (isset($edge_keys[$edge_key])) {
        continue;
      }

      $canonical_forward = $canonical_by_edge[$edge_key] ?? NULL;
      $canonical_reverse = $canonical_by_edge[$to_room_id . '>' . $from_room_id] ?? NULL;

      $template_row = NULL;
      $reverse = FALSE;
      if (is_array($canonical_forward)) {
        $template_row = $canonical_forward;
      }
      elseif (is_array($canonical_reverse)) {
        $reverse_direction = strtolower(trim((string) ($canonical_reverse['direction'] ?? 'bidirectional')));
        if ($reverse_direction !== 'one_way') {
          $template_row = $canonical_reverse;
          $reverse = TRUE;
        }
      }

      $from_hex_q = $authored_exit['from_hex_q'];
      $from_hex_r = $authored_exit['from_hex_r'];
      $to_hex_q = NULL;
      $to_hex_r = NULL;
      $from_h3_index_res14 = '';
      $to_h3_index_res14 = '';
      $direction = 'bidirectional';
      $kind = 'hallway';
      $state = 'open';
      $travel_cost = 0;
      $is_discovered = 1;
      $source_connection_id = NULL;

      if (is_array($template_row)) {
        $direction = (string) ($template_row['direction'] ?? $direction);
        $kind = (string) ($template_row['kind'] ?? $kind);
        $state = (string) ($template_row['default_state'] ?? $state);
        $travel_cost = max(0, (int) ($template_row['travel_cost'] ?? $travel_cost));
        $is_discovered = !empty($template_row['is_discovered_default']) ? 1 : 0;
        $source_connection_id = (string) ($template_row['connection_id'] ?? '');
        if (!$reverse) {
          $to_hex_q = is_numeric($template_row['to_hex_q'] ?? NULL) ? (int) $template_row['to_hex_q'] : NULL;
          $to_hex_r = is_numeric($template_row['to_hex_r'] ?? NULL) ? (int) $template_row['to_hex_r'] : NULL;
          $from_h3_index_res14 = strtolower(trim((string) ($template_row['from_h3_index_res14'] ?? '')));
          $to_h3_index_res14 = strtolower(trim((string) ($template_row['to_h3_index_res14'] ?? '')));
          if ($from_hex_q === NULL && is_numeric($template_row['from_hex_q'] ?? NULL)) {
            $from_hex_q = (int) $template_row['from_hex_q'];
          }
          if ($from_hex_r === NULL && is_numeric($template_row['from_hex_r'] ?? NULL)) {
            $from_hex_r = (int) $template_row['from_hex_r'];
          }
        }
        else {
          $to_hex_q = is_numeric($template_row['from_hex_q'] ?? NULL) ? (int) $template_row['from_hex_q'] : NULL;
          $to_hex_r = is_numeric($template_row['from_hex_r'] ?? NULL) ? (int) $template_row['from_hex_r'] : NULL;
          $from_h3_index_res14 = strtolower(trim((string) ($template_row['to_h3_index_res14'] ?? '')));
          $to_h3_index_res14 = strtolower(trim((string) ($template_row['from_h3_index_res14'] ?? '')));
          if ($from_hex_q === NULL && is_numeric($template_row['to_hex_q'] ?? NULL)) {
            $from_hex_q = (int) $template_row['to_hex_q'];
          }
          if ($from_hex_r === NULL && is_numeric($template_row['to_hex_r'] ?? NULL)) {
            $from_hex_r = (int) $template_row['to_hex_r'];
          }
        }
      }

      $synthesized = [
        'connection_id' => $this->deriveConnectionId([
          'dungeon_id' => $dungeon_id !== '' ? $dungeon_id : ($template_row['dungeon_id'] ?? 'unknown'),
          'from_room_id' => $from_room_id,
          'to_room_id' => $to_room_id,
          'kind' => $kind,
        ]),
        'campaign_id' => $campaign_id,
        'dungeon_id' => $dungeon_id !== '' ? $dungeon_id : (string) ($template_row['dungeon_id'] ?? ''),
        'from_room_id' => $from_room_id,
        'to_room_id' => $to_room_id,
        'from_room_name' => $room_name_map[$from_room_id] ?? '',
        'to_room_name' => $room_name_map[$to_room_id] ?? '',
        'from_hex_q' => $from_hex_q ?? 0,
        'from_hex_r' => $from_hex_r ?? 0,
        'to_hex_q' => $to_hex_q ?? 0,
        'to_hex_r' => $to_hex_r ?? 0,
        'from_h3_index_res14' => $from_h3_index_res14,
        'to_h3_index_res14' => $to_h3_index_res14,
        'direction' => $direction,
        'kind' => $kind,
        'state' => $state,
        'trap_data' => NULL,
        'lock_data' => NULL,
        'requirements_data' => NULL,
        'description' => 'Synthesized from campaign room layout_data.exits',
        'travel_cost' => $travel_cost,
        'is_discovered' => $is_discovered,
        'is_passable' => $this->computeIsPassable($state),
        'source_connection_id' => $source_connection_id,
      ];

      $rows_by_connection_id[(string) $synthesized['connection_id']] = $synthesized;
      $edge_keys[$edge_key] = TRUE;
      if (strtolower($direction) !== 'one_way') {
        $edge_keys[$to_room_id . '>' . $from_room_id] = TRUE;
      }
    }

    return $rows_by_connection_id;
  }

  // ---------------------------------------------------------------------------
  // Helpers
  // ---------------------------------------------------------------------------

  /**
   * Derive a stable connection_id slug from connector data.
   */
  public function deriveConnectionId(array $data): string {
    if (!empty($data['connection_id'])) {
      return trim((string) $data['connection_id']);
    }

    $dungeon = trim((string) ($data['dungeon_id'] ?? 'unknown'));
    $to_dungeon = trim((string) ($data['to_dungeon_id'] ?? ''));
    $from = trim((string) ($data['from_room_id'] ?? 'unknown'));
    $to = trim((string) ($data['to_room_id'] ?? 'unknown'));
    $kind = trim((string) ($data['kind'] ?? 'hallway'));

    return $dungeon . ($to_dungeon !== '' ? '::' . $to_dungeon : '') . '::' . $from . '::' . $to . '::' . $kind;
  }

  /**
   * Enforce the installed cross-dungeon gateway storage contract.
   */
  protected function assertCampaignGatewayColumnPresent(): void {
    if (!$this->database->schema()->fieldExists('dc_campaign_connections', 'to_dungeon_id')) {
      throw new \RuntimeException(
        'ConnectorDefinitionService: dc_campaign_connections.to_dungeon_id is required. Run update hook 10221.'
      );
    }
  }

  /**
   * Verify each gateway endpoint belongs to its declared campaign dungeon.
   */
  protected function assertCampaignGatewayEndpointMembership(int $campaign_id, array $data): void {
    $from_dungeon_id = trim((string) ($data['dungeon_id'] ?? ''));
    $to_dungeon_id = trim((string) ($data['to_dungeon_id'] ?? ''));
    $from_room_id = trim((string) ($data['from_room_id'] ?? ''));
    $to_room_id = trim((string) ($data['to_room_id'] ?? ''));
    if ($from_dungeon_id === '' || $to_dungeon_id === '' || $from_room_id === '' || $to_room_id === '') {
      throw new \InvalidArgumentException(
        'ConnectorDefinitionService: cross-dungeon gateways require both dungeon and room endpoints.'
      );
    }
    if ($from_dungeon_id === $to_dungeon_id) {
      throw new \InvalidArgumentException(
        'ConnectorDefinitionService: to_dungeon_id must differ from dungeon_id for a cross-dungeon gateway.'
      );
    }

    foreach ([
      [$from_dungeon_id, $from_room_id, 'source'],
      [$to_dungeon_id, $to_room_id, 'destination'],
    ] as [$dungeon_id, $room_id, $endpoint]) {
      $row = $this->database->select('dc_campaign_maps', 'd')
        ->fields('d', ['dungeon_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('dungeon_id', $dungeon_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (!is_array($row)) {
        throw new \InvalidArgumentException(sprintf(
          'ConnectorDefinitionService: gateway %s dungeon %s does not exist in campaign %d.',
          $endpoint,
          $dungeon_id,
          $campaign_id
        ));
      }
      $payload = json_decode((string) ($row['dungeon_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
      $room_ids = [];
      foreach ((array) ($payload['rooms'] ?? []) as $room) {
        if (!is_array($room)) {
          continue;
        }
        foreach (['room_id', 'placement_id'] as $field) {
          $candidate = trim((string) ($room[$field] ?? ''));
          if ($candidate !== '') {
            $room_ids[$candidate] = TRUE;
          }
        }
      }
      $native_query = $this->database->select('dungeoncrawler_content_h3_room_cells', 'h');
      $native_query->innerJoin('dc_campaign_maps', 'm', 'm.dungeon_id = h.dungeon_id');
      $native_owned = (int) $native_query
        ->condition('m.campaign_id', $campaign_id)
        ->condition('h.dungeon_id', $dungeon_id)
        ->condition('h.room_id', $room_id)
        ->condition('h.h3_resolution', 14)
        ->condition('h.cell_role', ['room_hex', 'exit_gateway'], 'IN')
        ->countQuery()
        ->execute()
        ->fetchField();
      if ($native_owned === 0 && !isset($room_ids[$room_id])) {
        throw new \InvalidArgumentException(sprintf(
          'ConnectorDefinitionService: gateway %s room %s is not owned by campaign dungeon %s.',
          $endpoint,
          $room_id,
          $dungeon_id
        ));
      }
    }
  }

  /**
   * Compute is_passable from a state string.
   */
  public function computeIsPassable(string $state): int {
    return in_array($state, ['locked', 'barred', 'collapsed', 'destroyed', 'trapped'], TRUE) ? 0 : 1;
  }

  /**
   * Validate required connector fields.
   *
   * @throws \InvalidArgumentException
   */
  protected function validateConnectorData(array $data): void {
    foreach (['dungeon_id'] as $required) {
      if (empty($data[$required])) {
        throw new \InvalidArgumentException("ConnectorDefinitionService: '{$required}' is required.");
      }
    }

    if (isset($data['kind']) && !in_array($data['kind'], self::KINDS, TRUE)) {
      throw new \InvalidArgumentException("ConnectorDefinitionService: invalid kind '{$data['kind']}'.");
    }

    if (isset($data['direction']) && !in_array($data['direction'], self::DIRECTIONS, TRUE)) {
      throw new \InvalidArgumentException("ConnectorDefinitionService: invalid direction '{$data['direction']}'.");
    }
    if (in_array((string) ($data['kind'] ?? ''), self::VERTICAL_KINDS, TRUE)
      && (($this->optionalString($data, 'world_id') === NULL)
        || !array_key_exists('from_level_id', $data)
        || !is_int($data['from_level_id'])
        || !array_key_exists('to_level_id', $data)
        || !is_int($data['to_level_id']))) {
      throw new \InvalidArgumentException('ConnectorDefinitionService: stairs require world_id and integer endpoint level ids.');
    }
    if (in_array((string) ($data['kind'] ?? ''), self::VERTICAL_KINDS, TRUE)
      && (trim((string) ($data['to_dungeon_id'] ?? '')) === ''
        || abs((int) $data['from_level_id'] - (int) $data['to_level_id']) !== 1)) {
      throw new \InvalidArgumentException('ConnectorDefinitionService: stairs require a destination dungeon and adjacent signed levels.');
    }

    $state_key = $data['state'] ?? $data['default_state'] ?? NULL;
    if ($state_key !== NULL && !in_array($state_key, self::STATES, TRUE)) {
      throw new \InvalidArgumentException("ConnectorDefinitionService: invalid state '{$state_key}'.");
    }
  }

  protected function optionalString(array $data, string $key): ?string {
    if (!array_key_exists($key, $data)) {
      return NULL;
    }
    $value = trim((string) $data[$key]);
    if ($value === '') {
      throw new \InvalidArgumentException(sprintf('ConnectorDefinitionService: "%s" must be non-empty when supplied.', $key));
    }
    return $value;
  }

  protected function optionalInteger(array $data, string $key): ?int {
    if (!array_key_exists($key, $data)) {
      return NULL;
    }
    if (!is_int($data[$key])) {
      throw new \InvalidArgumentException(sprintf('ConnectorDefinitionService: "%s" must be an integer when supplied.', $key));
    }
    return $data[$key];
  }

  /**
   * Decode JSON blob fields on a database row.
   */
  protected function decodeJsonFields(array $row, array $fields): array {
    foreach ($fields as $field) {
      if (isset($row[$field]) && is_string($row[$field])) {
        $row[$field] = json_decode($row[$field], TRUE);
      }
    }
    return $row;
  }

  /**
   * Ensure connector payload carries both endpoint hex anchors.
   *
   * @param array<string,mixed> $data
   *   Connector payload.
   *
   * @return array{from_hex: array{q:int,r:int}, to_hex: array{q:int,r:int}}
   *   Normalized endpoint hexes.
   */
  protected function requireConnectorEndpointHexes(array $data): array {
    $from_hex = $this->extractConnectorHex($data, 'from');
    $to_hex = $this->extractConnectorHex($data, 'to');
    if ($from_hex === NULL || $to_hex === NULL) {
      throw new \InvalidArgumentException('ConnectorDefinitionService: endpoint hexes are required (from_hex/to_hex).');
    }

    return ['from_hex' => $from_hex, 'to_hex' => $to_hex];
  }

  /**
   * Enforce endpoint-hex contract using explicit data or room layout derivation.
   *
   * @param array<string,mixed> $connector
   *   Connector payload.
   * @param array<string, array<string,mixed>> $layout_map
   *   Layout map keyed by room_id.
   * @param string $dungeon_id
   *   Dungeon id for errors.
   * @param string $source
   *   Contract source label.
   *
   * @return array<string,mixed>
   *   Connector with explicit from_hex/to_hex.
   */
  protected function enforceEndpointHexContract(array $connector, array $layout_map, string $dungeon_id, string $source): array {
    $from_room_id = trim((string) ($connector['from_room_id'] ?? ''));
    $to_room_id = trim((string) ($connector['to_room_id'] ?? ''));
    if ($from_room_id === '' || $to_room_id === '') {
      throw new \InvalidArgumentException(sprintf(
        'Connector endpoint contract violation (%s): %s missing from_room_id/to_room_id.',
        $source,
        $dungeon_id
      ));
    }

    $from_hex = $this->extractConnectorHex($connector, 'from');
    $to_hex = $this->extractConnectorHex($connector, 'to');
    $from_layout = $layout_map[$from_room_id] ?? [];
    $to_layout = $layout_map[$to_room_id] ?? [];

    if ($from_hex === NULL) {
      $from_hex = $this->extractExitHexForTarget($from_layout, $to_room_id);
    }
    if ($to_hex === NULL) {
      $to_hex = $this->extractExitHexForTarget($to_layout, $from_room_id);
    }
    if ($from_hex === NULL) {
      $from_hex = $this->resolveRoomAnchorHex($from_layout, TRUE);
    }
    if ($to_hex === NULL) {
      $to_hex = $this->resolveRoomAnchorHex($to_layout, FALSE);
    }

    if ($from_hex === NULL || $to_hex === NULL) {
      throw new \InvalidArgumentException(sprintf(
        'Connector endpoint contract violation (%s): %s %s -> %s missing resolvable endpoint hexes.',
        $source,
        $dungeon_id,
        $from_room_id,
        $to_room_id
      ));
    }

    $connector['from_hex'] = $from_hex;
    $connector['to_hex'] = $to_hex;
    return $connector;
  }

  /**
   * Load canonical room layout map for rooms present in one dungeon payload.
   *
   * @param array<string,mixed> $dungeon_data
   *   Dungeon payload.
   *
   * @return array<string, array<string,mixed>>
   *   Layout map keyed by room_id.
   */
  protected function loadRoomLayoutMapForDungeonPayload(array $dungeon_data): array {
    $room_ids = [];
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room_entry) {
      if (is_array($room_entry)) {
        $room_id = trim((string) ($room_entry['room_id'] ?? ''));
      }
      else {
        $room_id = trim((string) $room_entry);
      }
      if ($room_id !== '') {
        $room_ids[$room_id] = TRUE;
      }
    }
    if ($room_ids === []) {
      return [];
    }

    $rows = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['room_id', 'layout_data'])
      ->condition('room_id', array_keys($room_ids), 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if (!is_array($rows) || $rows === []) {
      throw new \InvalidArgumentException('Connector layout contract violation: no canonical room layout rows found for dungeon payload room IDs.');
    }
    $layout_map = [];
    $seen_room_ids = [];
    foreach ((array) $rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $room_id = trim((string) ($row['room_id'] ?? ''));
      if ($room_id === '') {
        continue;
      }
      $seen_room_ids[$room_id] = TRUE;
      $layout = json_decode((string) ($row['layout_data'] ?? ''), TRUE);
      if (!is_array($layout)) {
        throw new \InvalidArgumentException(sprintf(
          'Connector layout contract violation: canonical room %s has invalid layout_data JSON.',
          $room_id
        ));
      }
      $layout_hexes = is_array($layout['hexes'] ?? NULL) ? $layout['hexes'] : [];
      if ($layout_hexes === []) {
        throw new \InvalidArgumentException(sprintf(
          'Connector layout contract violation: canonical room %s has no layout_data.hexes.',
          $room_id
        ));
      }
      $layout_map[$room_id] = $layout;
    }
    $missing_room_ids = array_values(array_diff(array_keys($room_ids), array_keys($seen_room_ids)));
    if ($missing_room_ids !== []) {
      throw new \InvalidArgumentException(sprintf(
        'Connector layout contract violation: missing canonical room rows for room IDs: %s',
        implode(', ', $missing_room_ids)
      ));
    }

    return $layout_map;
  }

  /**
   * Extract endpoint hex from connector payload.
   *
   * Supports from_hex/to_hex arrays and q/r scalar columns.
   *
   * @param array<string,mixed> $connector
   *   Connector payload.
   * @param string $endpoint
   *   from|to
   *
   * @return array{q:int,r:int}|null
   *   Parsed coordinate.
   */
  protected function extractConnectorHex(array $connector, string $endpoint): ?array {
    $hex = $connector[$endpoint . '_hex'] ?? NULL;
    if (is_array($hex) && isset($hex['q'], $hex['r']) && is_numeric($hex['q']) && is_numeric($hex['r'])) {
      return ['q' => (int) $hex['q'], 'r' => (int) $hex['r']];
    }

    $q_key = $endpoint . '_hex_q';
    $r_key = $endpoint . '_hex_r';
    if (array_key_exists($q_key, $connector) && array_key_exists($r_key, $connector) && is_numeric($connector[$q_key]) && is_numeric($connector[$r_key])) {
      return ['q' => (int) $connector[$q_key], 'r' => (int) $connector[$r_key]];
    }

    return NULL;
  }

  /**
   * Extract explicit exit-link coordinate for one target room.
   *
   * @param array<string,mixed> $layout
   *   Room layout_data.
   * @param string $target_room_id
   *   Linked target room id.
   *
   * @return array{q:int,r:int}|null
   *   Exit coordinate.
   */
  protected function extractExitHexForTarget(array $layout, string $target_room_id): ?array {
    foreach ((array) ($layout['exits'] ?? []) as $link) {
      if (!is_array($link)) {
        continue;
      }
      if (trim((string) ($link['target_room_id'] ?? '')) !== $target_room_id) {
        continue;
      }

      if (isset($link['q'], $link['r']) && is_numeric($link['q']) && is_numeric($link['r'])) {
        return ['q' => (int) $link['q'], 'r' => (int) $link['r']];
      }
      if (
        is_array($link['hex'] ?? NULL)
        && isset($link['hex']['q'], $link['hex']['r'])
        && is_numeric($link['hex']['q'])
        && is_numeric($link['hex']['r'])
      ) {
        return ['q' => (int) $link['hex']['q'], 'r' => (int) $link['hex']['r']];
      }
    }

    return NULL;
  }

  /**
   * Resolve deterministic fallback room anchor.
   *
   * @param array<string,mixed> $layout
   *   Room layout_data.
   * @param bool $prefer_exit
   *   TRUE picks exit_points first; FALSE picks entry_points first.
   *
   * @return array{q:int,r:int}|null
   *   Anchor coordinate.
   */
  protected function resolveRoomAnchorHex(array $layout, bool $prefer_exit): ?array {
    $point_sets = $prefer_exit
      ? [(array) ($layout['exit_points'] ?? []), (array) ($layout['entry_points'] ?? [])]
      : [(array) ($layout['entry_points'] ?? []), (array) ($layout['exit_points'] ?? [])];
    foreach ($point_sets as $points) {
      foreach ($points as $point) {
        if (is_array($point) && isset($point['q'], $point['r']) && is_numeric($point['q']) && is_numeric($point['r'])) {
          return ['q' => (int) $point['q'], 'r' => (int) $point['r']];
        }
      }
    }

    foreach ((array) ($layout['hexes'] ?? []) as $hex) {
      if (is_array($hex) && isset($hex['q'], $hex['r']) && is_numeric($hex['q']) && is_numeric($hex['r'])) {
        return ['q' => (int) $hex['q'], 'r' => (int) $hex['r']];
      }
    }

    return NULL;
  }

  /**
   * Backward-compat hydrate endpoint hex arrays from scalar DB columns.
   *
   * @param array<string,mixed> $row
   *   DB row.
   *
   * @return array<string,mixed>
   *   Row with from_hex/to_hex arrays.
   */
  protected function hydrateEndpointHexes(array $row): array {
    $from_hex = $this->extractConnectorHex($row, 'from');
    $to_hex = $this->extractConnectorHex($row, 'to');
    if ($from_hex !== NULL) {
      $row['from_hex'] = $from_hex;
    }
    if ($to_hex !== NULL) {
      $row['to_hex'] = $to_hex;
    }

    return $row;
  }

  /**
   * Ensure connector table has endpoint-hex scalar columns before write paths.
   *
   * @throws \RuntimeException
   */
  protected function assertConnectorEndpointColumnsPresent(string $table_name): void {
    $schema = $this->database->schema();
    if (!$schema->tableExists($table_name)) {
      throw new \RuntimeException(sprintf('ConnectorDefinitionService: required table "%s" is missing.', $table_name));
    }

    foreach (['from_hex_q', 'from_hex_r', 'to_hex_q', 'to_hex_r', 'from_h3_index_res14', 'to_h3_index_res14'] as $field_name) {
      if (!$schema->fieldExists($table_name, $field_name)) {
        throw new \RuntimeException(sprintf(
          'ConnectorDefinitionService: table "%s" is missing required field "%s". Run update hooks 10159 and 10177.',
          $table_name,
          $field_name
        ));
      }
    }
  }

  protected function assertConnectorLayerFieldsPresent(string $table_name): void {
    $schema = $this->database->schema();
    foreach (['to_dungeon_id', 'world_id', 'from_level_id', 'to_level_id'] as $field_name) {
      if (!$schema->fieldExists($table_name, $field_name)) {
        throw new \RuntimeException(sprintf(
          'ConnectorDefinitionService: table "%s" is missing level endpoint field "%s". Run update hook 10281.',
          $table_name,
          $field_name,
        ));
      }
    }
  }

  /**
   * Resolve deterministic H3 endpoint indexes for one connector payload.
   *
   * @param array<string,mixed> $data
   *   Connector payload.
   * @param array{from_hex: array{q:int,r:int}, to_hex: array{q:int,r:int}} $endpoint_hexes
   *   Resolved endpoint q/r coordinates.
   *
   * @return array{from_h3_index_res14:string,to_h3_index_res14:string}
   *   Normalized endpoint H3 values.
   */
  protected function resolveConnectorEndpointH3Indexes(array $data, array $endpoint_hexes): array {
    $from_h3 = strtolower(trim((string) ($data['from_h3_index_res14'] ?? $data['from_h3_index'] ?? '')));
    $to_h3 = strtolower(trim((string) ($data['to_h3_index_res14'] ?? $data['to_h3_index'] ?? '')));
    $from_room_id = trim((string) ($data['from_room_id'] ?? ''));
    $to_room_id = trim((string) ($data['to_room_id'] ?? ''));
    $dungeon_id = trim((string) ($data['dungeon_id'] ?? ''));

    if ($from_h3 === '') {
      $from_h3 = $this->lookupRoomHexH3IndexRes14($from_room_id, (int) $endpoint_hexes['from_hex']['q'], (int) $endpoint_hexes['from_hex']['r']);
    }
    if ($to_h3 === '') {
      $to_h3 = $this->lookupRoomHexH3IndexRes14($to_room_id, (int) $endpoint_hexes['to_hex']['q'], (int) $endpoint_hexes['to_hex']['r']);
    }
    if ($from_h3 === '' || $to_h3 === '') {
      throw new \RuntimeException(sprintf(
        'ConnectorDefinitionService contract violation: missing endpoint H3 index for %s (%s -> %s).',
        $dungeon_id !== '' ? $dungeon_id : 'unknown_dungeon',
        $from_room_id !== '' ? $from_room_id : 'unknown_from',
        $to_room_id !== '' ? $to_room_id : 'unknown_to'
      ));
    }

    return [
      'from_h3_index_res14' => $from_h3,
      'to_h3_index_res14' => $to_h3,
    ];
  }

  /**
   * Resolve room-owned endpoint H3 index from canonical sparse room-cell authority.
   */
  protected function lookupRoomHexH3IndexRes14(string $room_id, int $q, int $r): string {
    $room_id = trim($room_id);
    if ($room_id === '') {
      return '';
    }
    $row = $this->database->select('dungeoncrawler_content_h3_room_cells', 'c')
      ->fields('c', ['h3_index', 'h3_resolution'])
      ->condition('room_id', $room_id)
      ->condition('source_q', $q)
      ->condition('source_r', $r)
      ->condition('cell_role', ['room_hex', 'exit_gateway'], 'IN')
      ->orderBy('h3_resolution', 'DESC')
      ->orderBy('id', 'ASC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return '';
    }
    return strtolower(trim((string) ($row['h3_index'] ?? '')));
  }

}
