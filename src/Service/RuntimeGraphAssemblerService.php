<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Builds runtime dungeon graph payloads from campaign room and connector tables.
 *
 * This service is the first cutover step away from taking graph truth from
 * dc_campaign_maps.dungeon_data. It still accepts an existing server-side
 * snapshot as input so non-graph delivery state can remain compatible while the
 * graph is rebuilt from authoritative campaign tables.
 */
class RuntimeGraphAssemblerService {

  public function __construct(
    protected readonly Connection $database,
    protected readonly GraphVersionService $graphVersionService,
  ) {}

  /**
   * Build a runtime graph payload for one campaign dungeon.
   *
   * @param int $campaign_id
   *   Campaign identifier.
   * @param string $dungeon_id
   *   Campaign dungeon identifier.
   * @param array<string, mixed> $base_payload
   *   Existing server-side snapshot payload used only for non-graph fields.
   * @param array<string, mixed> $options
   *   Optional overrides such as active_room_id and requested_room_id.
   *
   * @return array<string, mixed>
   *   Payload whose graph structure comes from campaign authority tables.
   */
  public function buildRuntimeGraph(int $campaign_id, string $dungeon_id, array $base_payload = [], array $options = []): array {
    $assembly_started_at = microtime(TRUE);
    $dungeon_id = trim($dungeon_id);
    if ($campaign_id <= 0 || $dungeon_id === '') {
      throw new \InvalidArgumentException('Runtime graph assembly requires campaign_id and dungeon_id.');
    }

    $active_room_id = trim((string) ($options['active_room_id'] ?? $base_payload['active_room_id'] ?? ''));
    $requested_room_id = trim((string) ($options['requested_room_id'] ?? ''));
    if ($active_room_id === '') {
      $campaign_row = $this->database->select('dc_campaigns', 'c')
        ->fields('c', ['campaign_data'])
        ->condition('id', $campaign_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      $campaign_data = is_array($campaign_row)
        ? json_decode((string) ($campaign_row['campaign_data'] ?? '{}'), TRUE)
        : NULL;
      $campaign_data = is_array($campaign_data) ? $campaign_data : [];
      $active_room_id = trim((string) (
        $campaign_data['state']['active']['room_id']
        ?? $campaign_data['init']['runtime_active_room_id']
        ?? $campaign_data['init']['context']['runtime_active_room_id']
        ?? ''
      ));
      if ($active_room_id === '' && isset($campaign_data['profile']['launch_policy']['default_active_room_id'])) {
        $active_room_id = trim((string) $campaign_data['profile']['launch_policy']['default_active_room_id']);
      }
    }
    $scope_depth = array_key_exists('room_scope_depth', $options)
      ? max(0, (int) $options['room_scope_depth'])
      : -1;
    $native_scope = $options['h3_scope'] ?? NULL;

    // Unscoped rebuilds retain full room coverage; scoped callers may request a
    // bounded neighborhood via room_scope_depth.
    $room_ids = $native_scope !== NULL || $scope_depth >= 0
      ? []
      : $this->loadAllCampaignRoomIds($campaign_id);
    if ($native_scope !== NULL) {
      foreach (array_keys($native_scope['cells_by_room']) as $room_id) {
        $room_id = (string) $room_id;
        $room_ids[$room_id] = TRUE;
      }
    }
    elseif ($scope_depth >= 0) {
      if ($active_room_id !== '') {
        $room_ids[$active_room_id] = TRUE;
      }
      if ($requested_room_id !== '') {
        $room_ids[$requested_room_id] = TRUE;
      }
    }

    $connections = $this->loadCampaignConnections($campaign_id, $dungeon_id);
    if ($native_scope !== NULL) {
      $seen = array_fill_keys(array_column($connections, 'connection_id'), TRUE);
      foreach ((array) ($native_scope['dungeon_ids'] ?? []) as $scoped_dungeon_id) {
        if ($scoped_dungeon_id === $dungeon_id) {
          continue;
        }
        foreach ($this->loadCampaignConnections($campaign_id, $scoped_dungeon_id) as $connection) {
          if (!isset($seen[$connection['connection_id']])) {
            $connections[] = $connection;
            $seen[$connection['connection_id']] = TRUE;
          }
        }
      }
    }
    if ($native_scope !== NULL || $scope_depth >= 0) {
      $connections = $native_scope !== NULL
        ? $this->filterConnectionsByNativeScope($connections, $native_scope['cells_by_room'])
        : $this->filterConnectionsByRoomScope(
          $connections,
          array_values(array_filter([$active_room_id, $requested_room_id], static fn(string $room_id): bool => $room_id !== '')),
          $scope_depth
        );
      $connection_endpoint_room_ids = $this->collectConnectionEndpointRoomIds($connections);
      foreach ($connection_endpoint_room_ids as $connected_room_id) {
        $room_ids[$connected_room_id] = TRUE;
      }
    }

    $snapshot_rooms = $this->indexSnapshotRooms($base_payload);
    $room_id_list = array_values(array_unique(array_keys($room_ids)));
    $campaign_room_meta = $this->loadCampaignRoomMetadata($campaign_id, $room_id_list);
    if (($native_scope !== NULL || $scope_depth < 0) && count($campaign_room_meta) !== count($room_id_list)) {
      throw new \RuntimeException(sprintf(
        'Runtime graph assembly contract violation: expected full room authority set for campaign %d (expected=%d, loaded=%d).',
        $campaign_id,
        count($room_id_list),
        count($campaign_room_meta)
      ));
    }
    if ($active_room_id !== '' && !isset($campaign_room_meta[$active_room_id])) {
      throw new \RuntimeException(sprintf(
        'Runtime graph assembly contract violation: active room %s is missing from dc_campaign_districts for campaign %d.',
        $active_room_id,
        $campaign_id
      ));
    }

    $room_names = [];
    foreach ($campaign_room_meta as $room_id => $room_row) {
      $room_names[$room_id] = (string) ($room_row['name'] ?? $room_id);
    }
    $connection_endpoint_room_ids = $this->collectConnectionEndpointRoomIds($connections);
    $canonical_room_names = $this->loadCanonicalRoomNames(array_values(array_unique(array_merge($room_id_list, $connection_endpoint_room_ids))));
    $connection_payloads = [];
    foreach ($connections as $connection) {
      $connection_payloads[] = $this->buildConnectionPayload(
        $connection,
        $room_names,
        $canonical_room_names,
        $dungeon_id
      );
    }
    $connection_ids = array_values(array_filter(array_map(
      static fn(array $connection): string => trim((string) ($connection['connection_id'] ?? '')),
      $connection_payloads
    ), static fn(string $connection_id): bool => $connection_id !== ''));
    $room_exit_payloads = $this->buildRoomExitPayloadsByRoom($connection_payloads, $canonical_room_names);
    $room_payloads = [];
    $room_batch_size = $native_scope !== NULL
      ? 1
      : max(1, (int) ($options['room_batch_size'] ?? 8));
    $room_chunk_count = 0;
    foreach (array_chunk($room_id_list, $room_batch_size) as $room_id_batch) {
      $room_chunk_count++;
      $room_batch_rows = $this->loadCampaignRooms($campaign_id, $room_id_batch);
      foreach ($room_batch_rows as $room_id => $room_row) {
        $room_payload = $this->buildRoomPayload(
          $room_row,
          $snapshot_rooms[$room_id] ?? [],
          $room_exit_payloads[$room_id] ?? []
        );
        if ($native_scope !== NULL) {
          $scoped_cells = $native_scope['cells_by_room'][$room_id] ?? [];
          foreach ($connection_payloads as $connection) {
            foreach (['from', 'to'] as $side) {
              if ((string) ($connection[$side . '_room_id'] ?? '') === $room_id) {
                $cell = strtolower(trim((string) ($connection[$side . '_h3_index_res14'] ?? '')));
                if ($cell !== '') {
                  $scoped_cells[$cell] = TRUE;
                }
              }
            }
          }
          $room_payload['hexes'] = array_values(array_filter(
            $room_payload['hexes'],
            static function ($hex) use ($scoped_cells): bool {
              if (!is_array($hex)) {
                return FALSE;
              }
              $cell = strtolower(trim((string) (
                $hex['h3_index_res14']
                ?? $hex['h3_index']
                ?? $hex['hex_id']
                ?? ''
              )));
              return $cell !== '' && isset($scoped_cells[$cell]);
            },
          ));
        }
        $room_payloads[] = $room_payload;
      }
      unset($room_batch_rows);
    }

    $hex_map = is_array($base_payload['hex_map'] ?? NULL) ? $base_payload['hex_map'] : [];
    $hex_map['map_id'] = $dungeon_id;
    $hex_map['connections'] = $connection_payloads;

    $payload = $base_payload;
    $payload['schema_version'] = (string) ($base_payload['schema_version'] ?? '1.0.0');
    $payload['dungeon_id'] = $dungeon_id;
    $payload['map_id'] = (string) ($base_payload['map_id'] ?? $dungeon_id);
    $payload['active_room_id'] = $active_room_id;
    $payload['canonical_graph_version'] = $this->graphVersionService->resolveCanonicalGraphVersion($dungeon_id, array_keys($campaign_room_meta));
    $payload['campaign_graph_version'] = $this->graphVersionService->resolveCampaignGraphVersion($campaign_id, $dungeon_id, array_keys($campaign_room_meta));
    $payload['room_ids'] = array_values(array_filter(array_map(
      static fn(array $room_payload): string => trim((string) ($room_payload['room_id'] ?? '')),
      $room_payloads
    ), static fn(string $room_id): bool => $room_id !== ''));
    $payload['connection_ids'] = $connection_ids;
    $payload['rooms'] = $room_payloads;
    $payload['connections'] = $connection_payloads;
    $payload['hex_map'] = $hex_map;

    \Drupal::logger('dungeoncrawler_runtime_graph')->notice('RuntimeGraphAssembler build metrics: campaign_id=@campaign_id dungeon_id=@dungeon_id scope_depth=@scope_depth active_room_id=@active_room_id requested_room_id=@requested_room_id room_count=@room_count connection_count=@connection_count room_batch_size=@room_batch_size room_chunk_count=@room_chunk_count duration_ms=@duration_ms', [
      '@campaign_id' => $campaign_id,
      '@dungeon_id' => $dungeon_id,
      '@scope_depth' => $scope_depth,
      '@active_room_id' => $active_room_id,
      '@requested_room_id' => $requested_room_id,
      '@room_count' => count($payload['room_ids']),
      '@connection_count' => count($connection_payloads),
      '@room_batch_size' => $room_batch_size,
      '@room_chunk_count' => $room_chunk_count,
      '@duration_ms' => (int) round((microtime(TRUE) - $assembly_started_at) * 1000.0),
    ]);

    return $payload;
  }

  /**
   * Retain connectors with at least one endpoint in the native H3 scope.
   */
  protected function filterConnectionsByNativeScope(array $connections, array $cells_by_room): array {
    return array_values(array_filter($connections, static function (array $connection) use ($cells_by_room): bool {
      $in_scope = FALSE;
      foreach (['from', 'to'] as $side) {
        $room_id = trim((string) ($connection[$side . '_room_id'] ?? ''));
        if (!isset($cells_by_room[$room_id])) {
          continue;
        }
        $cell = strtolower(trim((string) ($connection[$side . '_h3_index_res14'] ?? '')));
        $in_scope = $in_scope || isset($cells_by_room[$room_id][$cell]);
      }
      return $in_scope;
    }));
  }

  /**
   * Filter connections to a bounded neighborhood around root room ids.
   *
   * @param array<int, array<string, mixed>> $connections
   *   Raw campaign connector rows.
   * @param array<int, string> $root_room_ids
   *   Starting room ids for scope expansion.
   * @param int $max_depth
   *   Maximum edge depth from root rooms.
   *
   * @return array<int, array<string, mixed>>
   *   Scope-filtered connector rows.
   */
  protected function filterConnectionsByRoomScope(array $connections, array $root_room_ids, int $max_depth): array {
    $root_room_ids = array_values(array_filter(array_map('trim', $root_room_ids), static fn(string $room_id): bool => $room_id !== ''));
    if ($connections === [] || $root_room_ids === [] || $max_depth < 0) {
      return $connections;
    }
    if ($max_depth === 0) {
      return [];
    }

    $adjacency = [];
    foreach ($connections as $connection) {
      if (!is_array($connection)) {
        continue;
      }
      $from_room_id = trim((string) ($connection['from_room_id'] ?? ''));
      $to_room_id = trim((string) ($connection['to_room_id'] ?? ''));
      if ($from_room_id === '' || $to_room_id === '' || $from_room_id === $to_room_id) {
        continue;
      }
      $adjacency[$from_room_id][$to_room_id] = TRUE;
      $adjacency[$to_room_id][$from_room_id] = TRUE;
    }

    $visited = [];
    $queue = [];
    foreach ($root_room_ids as $root_room_id) {
      $visited[$root_room_id] = 0;
      $queue[] = [$root_room_id, 0];
    }

    while ($queue !== []) {
      [$room_id, $depth] = array_shift($queue);
      if ($depth >= $max_depth) {
        continue;
      }
      foreach (array_keys($adjacency[$room_id] ?? []) as $neighbor_room_id) {
        if (isset($visited[$neighbor_room_id])) {
          continue;
        }
        $visited[$neighbor_room_id] = $depth + 1;
        $queue[] = [$neighbor_room_id, $depth + 1];
      }
    }

    return array_values(array_filter($connections, static function ($connection) use ($visited): bool {
      if (!is_array($connection)) {
        return FALSE;
      }
      $from_room_id = trim((string) ($connection['from_room_id'] ?? ''));
      $to_room_id = trim((string) ($connection['to_room_id'] ?? ''));
      return $from_room_id !== '' && $to_room_id !== ''
        && isset($visited[$from_room_id]) && isset($visited[$to_room_id]);
    }));
  }

  /**
   * @param array<string, mixed> $base_payload
   *
   * @return array<string, array<string, mixed>>
   *   Existing snapshot rooms keyed by room id.
   */
  protected function indexSnapshotRooms(array $base_payload): array {
    $indexed = [];
    foreach ((array) ($base_payload['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_id = trim((string) ($room['room_id'] ?? ''));
      if ($room_id !== '') {
        $indexed[$room_id] = $room;
      }
    }
    return $indexed;
  }

  /**
   * Load campaign room rows for the current materialized room scope.
   *
   * @param int $campaign_id
   *   Campaign identifier.
   * @param array<int, string> $room_ids
   *   Requested room ids.
   *
   * @return array<string, array<string, mixed>>
   *   Room rows keyed by room_id.
   */
  protected function loadCampaignRooms(int $campaign_id, array $room_ids): array {
    if ($campaign_id <= 0 || $room_ids === []) {
      return [];
    }

    $rows = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id', 'name', 'description', 'environment_tags', 'layout_data', 'contents_data', 'source_room_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', array_values(array_unique($room_ids)), 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $indexed = [];
    foreach ((array) $rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $room_id = trim((string) ($row['room_id'] ?? ''));
      if ($room_id !== '') {
        $indexed[$room_id] = $row;
      }
    }

    return $indexed;
  }

  /**
   * Load lightweight campaign room metadata for name/version contracts.
   *
   * @param int $campaign_id
   *   Campaign identifier.
   * @param array<int, string> $room_ids
   *   Requested room ids.
   *
   * @return array<string, array<string, mixed>>
   *   Metadata rows keyed by room id.
   */
  protected function loadCampaignRoomMetadata(int $campaign_id, array $room_ids): array {
    if ($campaign_id <= 0 || $room_ids === []) {
      return [];
    }

    $rows = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id', 'name'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', array_values(array_unique($room_ids)), 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $indexed = [];
    foreach ((array) $rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $room_id = trim((string) ($row['room_id'] ?? ''));
      if ($room_id !== '') {
        $indexed[$room_id] = $row;
      }
    }

    return $indexed;
  }

  /**
   * Load all campaign room ids for full graph assembly paths.
   *
   * @return array<string, bool>
   *   Campaign room ids keyed to TRUE.
   */
  protected function loadAllCampaignRoomIds(int $campaign_id): array {
    if ($campaign_id <= 0) {
      return [];
    }

    $rows = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id'])
      ->condition('campaign_id', $campaign_id)
      ->execute()
      ->fetchCol();

    $room_ids = [];
    foreach ((array) $rows as $room_id) {
      $room_id = trim((string) $room_id);
      if ($room_id !== '') {
        $room_ids[$room_id] = TRUE;
      }
    }
    return $room_ids;
  }

  /**
   * Build one raw room payload from a campaign room row.
   *
   * @param array<string, mixed> $room_row
   *   Room storage row.
   * @param array<string, mixed> $snapshot_room
   *   Existing snapshot room for non-graph compatibility fields.
   *
   * @return array<string, mixed>
   *   Raw room payload ready for HexMapController normalization.
   */
  protected function buildRoomPayload(array $room_row, array $snapshot_room = [], array $exit_payloads = []): array {
    $layout_data = json_decode((string) ($room_row['layout_data'] ?? '{}'), TRUE);
    if (!is_array($layout_data)) {
      $layout_data = [];
    }
    $contents_data = json_decode((string) ($room_row['contents_data'] ?? '{}'), TRUE);
    if (!is_array($contents_data)) {
      $contents_data = [];
    }
    $exit_payloads = $this->applyAuthoredExitMetadata($exit_payloads, $layout_data);

    $payload = [
      'room_id' => (string) ($room_row['room_id'] ?? ''),
      'name' => (string) ($room_row['name'] ?? ''),
      'description' => (string) ($room_row['description'] ?? ''),
      'hexes' => is_array($layout_data['hexes'] ?? NULL) ? $layout_data['hexes'] : [],
      'obstacles' => is_array($contents_data['obstacles'] ?? NULL) ? $contents_data['obstacles'] : [],
      'interactables' => is_array($contents_data['interactables'] ?? NULL) ? $contents_data['interactables'] : [],
      'metadata' => is_array($layout_data['metadata'] ?? NULL) ? $layout_data['metadata'] : [],
      'exits' => $exit_payloads,
      'entry_points' => is_array($layout_data['entry_points'] ?? NULL) ? $layout_data['entry_points'] : [],
      'exit_points' => is_array($layout_data['exit_points'] ?? NULL) ? $layout_data['exit_points'] : [],
      'terrain' => is_array($layout_data['terrain'] ?? NULL) ? $layout_data['terrain'] : [],
      'lighting' => $layout_data['lighting'] ?? 'normal',
      'room_type' => (string) ($layout_data['room_type'] ?? 'unknown'),
      'size_category' => (string) ($layout_data['size_category'] ?? 'medium'),
      'gameplay_state' => is_array($snapshot_room['gameplay_state'] ?? NULL) ? $snapshot_room['gameplay_state'] : [],
      'runtime_entity_hints' => $this->buildRuntimeEntityHints($contents_data),
    ];

    if (isset($snapshot_room['chat']) && is_array($snapshot_room['chat'])) {
      $payload['chat'] = $snapshot_room['chat'];
    }
    elseif (isset($payload['gameplay_state']['chat']) && is_array($payload['gameplay_state']['chat'])) {
      $payload['chat'] = $payload['gameplay_state']['chat'];
    }

    if (isset($snapshot_room['conversation_state']) && is_array($snapshot_room['conversation_state'])) {
      $payload['conversation_state'] = $snapshot_room['conversation_state'];
    }
    elseif (isset($payload['gameplay_state']['conversation_state']) && is_array($payload['gameplay_state']['conversation_state'])) {
      $payload['conversation_state'] = $payload['gameplay_state']['conversation_state'];
    }

    if (isset($snapshot_room['npc_response_consumption']) && is_array($snapshot_room['npc_response_consumption'])) {
      $payload['npc_response_consumption'] = $snapshot_room['npc_response_consumption'];
    }
    elseif (isset($payload['gameplay_state']['npc_response_consumption']) && is_array($payload['gameplay_state']['npc_response_consumption'])) {
      $payload['npc_response_consumption'] = $payload['gameplay_state']['npc_response_consumption'];
    }

    return $payload;
  }

  /**
   * Build lightweight runtime actor hints from canonical room contents data.
   *
   * @param array<string,mixed> $contents_data
   *   Canonical contents payload.
   *
   * @return array<string,mixed>
   *   Compatibility hint payload for hydration contracts.
   */
  protected function buildRuntimeEntityHints(array $contents_data): array {
    $npc_content_ids = [];
    foreach ((array) ($contents_data['npcs'] ?? []) as $npc) {
      if (!is_array($npc)) {
        continue;
      }
      $content_id = trim((string) (
        $npc['content_id']
        ?? $npc['entity_ref']['content_id']
        ?? ''
      ));
      if ($content_id !== '') {
        $npc_content_ids[$content_id] = TRUE;
      }
    }

    foreach ((array) ($contents_data['entities'] ?? []) as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $content_type = strtolower(trim((string) (
        $entity['entity_ref']['content_type']
        ?? $entity['content_type']
        ?? ''
      )));
      if (!in_array($content_type, ['npc', 'creature', 'monster', 'follower', 'companion'], TRUE)) {
        continue;
      }
      $content_id = trim((string) (
        $entity['content_id']
        ?? $entity['entity_ref']['content_id']
        ?? ''
      ));
      if ($content_id !== '') {
        $npc_content_ids[$content_id] = TRUE;
      }
    }

    foreach ((array) ($contents_data['creatures'] ?? []) as $creature) {
      if (!is_array($creature)) {
        continue;
      }
      $content_id = trim((string) (
        $creature['content_id']
        ?? $creature['entity_ref']['content_id']
        ?? ''
      ));
      if ($content_id !== '') {
        $npc_content_ids[$content_id] = TRUE;
      }
    }

    return [
      'npc_content_ids' => array_keys($npc_content_ids),
      'entity_count' => count((array) ($contents_data['npcs'] ?? []))
        + count((array) ($contents_data['entities'] ?? []))
        + count((array) ($contents_data['creatures'] ?? [])),
      'creature_count' => count((array) ($contents_data['creatures'] ?? [])),
    ];
  }

  /**
   * Overlay authored exit metadata from room layout onto runtime exits.
   *
   * @param array<int, array<string, mixed>> $exit_payloads
   *   Exit payloads assembled from connection authority.
   * @param array<string, mixed> $layout_data
   *   Decoded room layout data.
   *
   * @return array<int, array<string, mixed>>
   *   Exit payloads enriched with authored metadata when available.
   */
  protected function applyAuthoredExitMetadata(array $exit_payloads, array $layout_data): array {
    $authored_by_target = [];
    foreach ((array) ($layout_data['exits'] ?? []) as $exit) {
      if (!is_array($exit)) {
        continue;
      }
      $target_room_id = trim((string) ($exit['target_room_id'] ?? ''));
      if ($target_room_id === '') {
        continue;
      }
      $authored_by_target[$target_room_id] = $exit;
    }

    foreach ($exit_payloads as $index => $payload_exit) {
      if (!is_array($payload_exit)) {
        continue;
      }
      $target_room_id = trim((string) ($payload_exit['target_room_id'] ?? ''));
      if ($target_room_id === '' || !isset($authored_by_target[$target_room_id])) {
        continue;
      }
      $authored_exit = $authored_by_target[$target_room_id];
      $payload_exit['label'] = trim((string) ($authored_exit['label'] ?? ($payload_exit['label'] ?? '')));
      $payload_exit['link_type'] = trim((string) ($authored_exit['link_type'] ?? ($payload_exit['link_type'] ?? '')));
      $exit_payloads[$index] = $payload_exit;
    }

    return $exit_payloads;
  }

  /**
   * Build room-exit payloads from authoritative campaign connector rows.
   *
   * @param array<int, array<string, mixed>> $connection_payloads
   *   Payload-style connections built from campaign connector authority.
   * @param array<string, string> $canonical_room_names
   *   Canonical room names keyed by room id.
   *
   * @return array<string, array<int, array<string, mixed>>>
   *   Exit payloads keyed by owning room id.
   */
  protected function buildRoomExitPayloadsByRoom(array $connection_payloads, array $canonical_room_names): array {
    $indexed = [];

    foreach ($connection_payloads as $connection) {
      if (!is_array($connection)) {
        continue;
      }

      $from_room_id = trim((string) ($connection['from_room_id'] ?? ''));
      $to_room_id = trim((string) ($connection['to_room_id'] ?? ''));
      if ($from_room_id === '' || $to_room_id === '') {
        continue;
      }

      $indexed[$from_room_id][] = $this->buildExitPayloadForRoom(
        $connection,
        $from_room_id,
        $to_room_id,
        $canonical_room_names[$to_room_id] ?? $to_room_id,
        []
      );

      if (!empty($connection['bidirectional'])) {
        $indexed[$to_room_id][] = $this->buildExitPayloadForRoom(
          $connection,
          $to_room_id,
          $from_room_id,
          $canonical_room_names[$from_room_id] ?? $from_room_id,
          [],
          TRUE
        );
      }
    }

    return $indexed;
  }

  /**
   * Build one room-owned exit payload from a payload-style connection.
   *
   * @param array<string, mixed> $connection
   *   Payload-style connection.
   * @param string $source_room_id
   *   Owning room id.
   * @param string $target_room_id
   *   Destination room id.
   * @param string $target_room_name
   *   Human-readable destination room name.
   * @param array<string, mixed> $authored_exit
   *   Optional authored exit metadata.
   * @param bool $reverse
   *   TRUE when constructing the reverse side of a bidirectional edge.
   *
   * @return array<string, mixed>
   *   Exit payload.
   */
  protected function buildExitPayloadForRoom(array $connection, string $source_room_id, string $target_room_id, string $target_room_name, array $authored_exit = [], bool $reverse = FALSE): array {
    $origin_hex = !$reverse ? (array) ($connection['from_hex'] ?? []) : (array) ($connection['to_hex'] ?? []);
    $target_hex = !$reverse ? (array) ($connection['to_hex'] ?? []) : (array) ($connection['from_hex'] ?? []);
    $from_dungeon_id = trim((string) ($connection['from_dungeon_id'] ?? $connection['dungeon_id'] ?? ''));
    if ($from_dungeon_id === '') {
      throw new \RuntimeException(sprintf(
        'RuntimeGraphAssembler contract violation: connection %s (%s -> %s) is missing from_dungeon_id.',
        (string) ($connection['connection_id'] ?? ''),
        $source_room_id,
        $target_room_id
      ));
    }
    $to_dungeon_id = trim((string) ($connection['to_dungeon_id'] ?? ''));
    if ($to_dungeon_id === '') {
      $to_dungeon_id = $from_dungeon_id;
    }
    $origin_dungeon_id = !$reverse ? $from_dungeon_id : $to_dungeon_id;
    $destination_dungeon_id = !$reverse ? $to_dungeon_id : $from_dungeon_id;

    $payload = [
      'connection_id' => (string) ($connection['connection_id'] ?? ''),
      'type' => (string) ($connection['type'] ?? 'hallway'),
      'target_room_id' => $target_room_id,
      'target_room_name' => $target_room_name,
      'origin_hex' => [
        'q' => (int) ($origin_hex['q'] ?? 0),
        'r' => (int) ($origin_hex['r'] ?? 0),
      ],
      'target_hex' => [
        'q' => (int) ($target_hex['q'] ?? 0),
        'r' => (int) ($target_hex['r'] ?? 0),
      ],
      'is_passable' => !empty($connection['is_passable']),
      'is_discovered' => !empty($connection['is_discovered']),
      'bidirectional' => !empty($connection['bidirectional']),
      'label' => trim((string) ($authored_exit['label'] ?? '')),
      'link_type' => trim((string) ($authored_exit['link_type'] ?? '')),
    ];
    if ($destination_dungeon_id !== '' && $destination_dungeon_id !== $origin_dungeon_id) {
      $payload['destination_dungeon_id'] = $destination_dungeon_id;
      $payload['dungeon_switch'] = [
        'dungeon_id' => $destination_dungeon_id,
        'map_id' => $destination_dungeon_id,
        'room_id' => $target_room_id,
        'target_room_id' => $target_room_id,
        'next_room_id' => '',
      ];
    }
    return $payload;
  }

  /**
   * Load runtime campaign connector rows without canonical fallback.
   *
   * @return array<int, array<string, mixed>>
   *   Campaign connector rows.
   */
  protected function loadCampaignConnections(int $campaign_id, string $dungeon_id): array {
    if ($campaign_id <= 0 || $dungeon_id === '') {
      return [];
    }

    $query = $this->database->select('dc_campaign_connections', 'c')
      ->fields('c', [
        'connection_id',
        'dungeon_id',
        'to_dungeon_id',
        'world_id',
        'from_level_id',
        'to_level_id',
        'from_room_id',
        'to_room_id',
        'from_hex_q',
        'from_hex_r',
        'to_hex_q',
        'to_hex_r',
        'from_h3_index_res14',
        'to_h3_index_res14',
        'direction',
        'kind',
        'state',
        'travel_cost',
        'is_discovered',
        'is_passable',
      ])
      ->condition('campaign_id', $campaign_id);
    $query->condition(
      $query->orConditionGroup()
        ->condition('dungeon_id', $dungeon_id)
        ->condition('to_dungeon_id', $dungeon_id)
    );
    return $query
      ->orderBy('created', 'ASC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];
  }

  /**
   * @param array<int, array<string, mixed>> $connections
   *
   * @return array<int, string>
   *   Unique room ids referenced by connector endpoints.
   */
  protected function collectConnectionEndpointRoomIds(array $connections): array {
    $room_ids = [];
    foreach ($connections as $connection) {
      if (!is_array($connection)) {
        continue;
      }
      foreach (['from_room_id', 'to_room_id'] as $field) {
        $room_id = trim((string) ($connection[$field] ?? ''));
        if ($room_id !== '') {
          $room_ids[$room_id] = TRUE;
        }
      }
    }
    return array_keys($room_ids);
  }

  /**
   * @param array<int, string> $room_ids
   *
   * @return array<string, string>
   *   Canonical room names keyed by room id.
   */
  protected function loadCanonicalRoomNames(array $room_ids): array {
    if ($room_ids === []) {
      return [];
    }

    $rows = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['room_id', 'name'])
      ->condition('room_id', $room_ids, 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $names = [];
    foreach ((array) $rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $room_id = trim((string) ($row['room_id'] ?? ''));
      if ($room_id !== '') {
        $names[$room_id] = (string) ($row['name'] ?? $room_id);
      }
    }

    return $names;
  }

  /**
   * Build one payload-style connection from a campaign connector row.
   *
   * @param array<string, mixed> $connection_row
   *   Connector storage row.
   * @param array<string, string> $campaign_room_names
   *   Campaign room names keyed by room id.
   * @param array<string, string> $canonical_room_names
   *   Canonical room names keyed by room id.
   *
   * @return array<string, mixed>
   *   Connection payload.
   */
  protected function buildConnectionPayload(
    array $connection_row,
    array $campaign_room_names,
    array $canonical_room_names,
    string $current_dungeon_id,
  ): array {
    $from_room_id = trim((string) ($connection_row['from_room_id'] ?? ''));
    $to_room_id = trim((string) ($connection_row['to_room_id'] ?? ''));
    $state = trim((string) ($connection_row['state'] ?? 'open'));

    $from_dungeon_id = trim((string) ($connection_row['dungeon_id'] ?? ''));
    if ($from_dungeon_id === '') {
      throw new \RuntimeException(sprintf(
        'RuntimeGraphAssembler contract violation: dc_campaign_connections row %s is missing dungeon_id.',
        (string) ($connection_row['connection_id'] ?? $connection_row['id'] ?? 'unknown')
      ));
    }
    $raw_to_dungeon_id = trim((string) ($connection_row['to_dungeon_id'] ?? ''));
    $is_gateway = $raw_to_dungeon_id !== '' && $raw_to_dungeon_id !== $from_dungeon_id;
    $to_dungeon_id = $raw_to_dungeon_id !== '' ? $raw_to_dungeon_id : $from_dungeon_id;
    $payload = [
      'connection_id' => trim((string) ($connection_row['connection_id'] ?? '')),
      'from_room' => $from_room_id,
      'from_room_id' => $from_room_id,
      'to_room' => $to_room_id,
      'to_room_id' => $to_room_id,
      'from_room_name' => $campaign_room_names[$from_room_id] ?? $canonical_room_names[$from_room_id] ?? $from_room_id,
      'to_room_name' => $campaign_room_names[$to_room_id] ?? $canonical_room_names[$to_room_id] ?? $to_room_id,
      'type' => trim((string) ($connection_row['kind'] ?? 'hallway')) ?: 'hallway',
      'kind' => trim((string) ($connection_row['kind'] ?? 'hallway')) ?: 'hallway',
      'state' => $state !== '' ? $state : 'open',
      'bidirectional' => strtolower(trim((string) ($connection_row['direction'] ?? 'bidirectional'))) !== 'one_way',
      'is_discovered' => !empty($connection_row['is_discovered']),
      'is_passable' => !empty($connection_row['is_passable']),
      'travel_cost' => (int) ($connection_row['travel_cost'] ?? 0),
      'destination_type' => 'room',
      'destination_id' => $to_room_id,
      'from_dungeon_id' => $from_dungeon_id,
      'to_dungeon_id' => $to_dungeon_id,
      'world_id' => $connection_row['world_id'] ?? NULL,
      'from_level_id' => isset($connection_row['from_level_id']) ? (int) $connection_row['from_level_id'] : NULL,
      'to_level_id' => isset($connection_row['to_level_id']) ? (int) $connection_row['to_level_id'] : NULL,
      'from_hex' => [
        'q' => (int) ($connection_row['from_hex_q'] ?? 0),
        'r' => (int) ($connection_row['from_hex_r'] ?? 0),
      ],
      'to_hex' => [
        'q' => (int) ($connection_row['to_hex_q'] ?? 0),
        'r' => (int) ($connection_row['to_hex_r'] ?? 0),
      ],
      'from_h3_index_res14' => strtolower(trim((string) ($connection_row['from_h3_index_res14'] ?? ''))),
      'to_h3_index_res14' => strtolower(trim((string) ($connection_row['to_h3_index_res14'] ?? ''))),
    ];
    if ($is_gateway) {
      $payload['gateway'] = TRUE;
      $destination_dungeon_id = $current_dungeon_id === $to_dungeon_id
        ? $from_dungeon_id
        : $to_dungeon_id;
      $payload['destination_dungeon_id'] = $destination_dungeon_id;
    }
    return $payload;
  }

}
