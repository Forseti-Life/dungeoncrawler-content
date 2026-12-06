<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementContainment;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Projects published dungeon port links into canonical connector rows.
 */
final class ConnectorProjectionService {

  private const ID_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,99}$/';

  public function __construct(private readonly Connection $database) {}

  /**
   * Builds the stable ID used for a parent-to-contained-entry connector.
   */
  private static function implicitConnectionId(string $prefix, string $dungeon_id, string $parent_id, string $child_id, string $port_id): string {
    return $prefix . '-' . hash('sha256', implode('|', [$dungeon_id, $parent_id, $child_id, $port_id]));
  }

  /**
   * @return array<int, array<string, mixed>>
   *   Rows ready for dungeoncrawler_content_connections insertion.
   */
  public function project(string $dungeon_id, array $aggregate): array {
    $dungeon_id = trim($dungeon_id);
    if ($dungeon_id === '' || !preg_match(self::ID_PATTERN, $dungeon_id)) {
      throw new DungeonCommandRejectedException('connector_projection_failed', [$this->finding('dungeon_id_invalid', 'Projection requires a locked canonical dungeon_id.', [])]);
    }
    if (in_array($dungeon_id, ['runtime', 'campaign', 'campaign_runtime', 'generated'], TRUE)) {
      throw new DungeonCommandRejectedException('connector_projection_failed', [$this->finding('dungeon_id_reserved', sprintf('Projection scope %s is reserved for runtime data.', $dungeon_id), [])]);
    }
    if ((string) ($aggregate['dungeon_id'] ?? '') !== $dungeon_id) {
      throw new DungeonCommandRejectedException('connector_projection_failed', [$this->finding('dungeon_id_scope_mismatch', 'Aggregate dungeon_id must match the locked draft identity.', [['dungeon_id' => (string) ($aggregate['dungeon_id'] ?? '')]])]);
    }
    $this->assertConnectionSchema();

    $placements = [];
    $placement_hexes = [];
    $ports = [];
    $street_placement = NULL;
    $street_hexes = [];
    $district_origin = H3SpatialHelper::districtOrigin($aggregate);
    foreach ($aggregate['room_placements'] ?? [] as $placement) {
      $placement_id = (string) ($placement['placement_id'] ?? '');
      $room = $this->roomVersion((string) ($placement['version_id'] ?? ''));
      if ($placement_id === '' || $room === NULL) {
        throw new DungeonCommandRejectedException('connector_projection_failed', [$this->finding('placement_version_unresolved', sprintf('Placement %s has no resolvable published room version.', $placement_id !== '' ? $placement_id : 'unknown'), [['placement_id' => $placement_id]])]);
      }
      $placements[$placement_id] = $placement;
      $placement_hexes[$placement_id] = RoomPlacementContainment::hexes($room, $placement);
      if (($aggregate['kind'] ?? 'dungeon') === 'district' && ($room['room_type'] ?? '') === 'street') {
        if ($street_placement !== NULL) {
          throw new DungeonCommandRejectedException('connector_projection_failed', [$this->finding('district_street_ambiguous', 'District connector projection permits at most one street placement.', [])]);
        }
        $street_placement = [
          'placement_id' => $placement_id,
          'room_id' => (string) $placement['room_id'],
        ];
        foreach ($room['hexes'] ?? [] as $hex) {
          $street_hexes[RoomPlacementTransformer::hexKey(RoomPlacementTransformer::toLevel($hex, $placement))] = TRUE;
        }
      }
      foreach ($this->roomPorts($room) as $port) {
        $level = RoomPlacementTransformer::toLevelPort(['q' => $port['q'], 'r' => $port['r']], $port['edge'], $placement);
        $cell = H3SpatialHelper::projectDungeonLevelCell(
          $dungeon_id,
          $level['q'],
          $level['r'],
          (string) ($aggregate['kind'] ?? 'dungeon'),
          $district_origin,
        );
        $ports[$placement_id . ':' . $port['port_id']] = [
          'placement_id' => $placement_id,
          'room_id' => (string) $placement['room_id'],
          'version_id' => (string) $placement['version_id'],
          'port_id' => (string) $port['port_id'],
          'kind' => (string) $port['kind'],
          'local_q' => (int) $port['q'],
          'local_r' => (int) $port['r'],
          'edge' => $level['edge'],
          'q' => $level['q'],
          'r' => $level['r'],
          'h3_index_res14' => $cell['h3_index'],
        ];
      }
    }

    $rows = [];
    $seen_ids = [];
    foreach ($aggregate['port_links'] ?? [] as $link) {
      $link_id = (string) ($link['link_id'] ?? '');
      $from_key = (string) ($link['from']['placement_id'] ?? '') . ':' . (string) ($link['from']['port_id'] ?? '');
      $to_key = (string) ($link['to']['placement_id'] ?? '') . ':' . (string) ($link['to']['port_id'] ?? '');
      if ($link_id === '' || !isset($ports[$from_key], $ports[$to_key])) {
        throw new DungeonCommandRejectedException('connector_projection_failed', [$this->finding('port_link_endpoint_missing', sprintf('Link %s has an unresolved endpoint.', $link_id !== '' ? $link_id : 'unknown'), [['link_id' => $link_id]])]);
      }
      if (isset($seen_ids[$link_id])) {
        throw new DungeonCommandRejectedException('connector_projection_failed', [$this->finding('connection_id_duplicate_in_dungeon', sprintf('Duplicate link_id %s cannot project to unique connection rows.', $link_id), [['link_id' => $link_id]])]);
      }
      $seen_ids[$link_id] = TRUE;

      $from = $ports[$from_key];
      $to = $ports[$to_key];
      if ($from['kind'] !== 'exit' || $to['kind'] !== 'entry') {
        throw new DungeonCommandRejectedException('connector_projection_failed', [$this->finding('port_link_direction_invalid', sprintf('Link %s must project from exit to entry.', $link_id), [['link_id' => $link_id]])]);
      }
      if ($from['h3_index_res14'] === '' || $to['h3_index_res14'] === '') {
        throw new DungeonCommandRejectedException('connector_projection_failed', [$this->finding('connector_h3_endpoint_missing', sprintf('Link %s endpoint H3 indexes are unavailable.', $link_id), [['link_id' => $link_id]])]);
      }

      $conflict = $this->database->select('dungeoncrawler_content_connections', 'c')
        ->fields('c', ['dungeon_id'])
        ->condition('connection_id', $link_id)
        ->condition('dungeon_id', $dungeon_id, '<>')
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($conflict !== FALSE && $conflict !== NULL) {
        throw new \RuntimeException('connector_identity_conflict');
      }

      $rows[] = [
        'connection_id' => $link_id,
        'dungeon_id' => $dungeon_id,
        'from_room_id' => $from['room_id'],
        'to_room_id' => $to['room_id'],
        'from_hex_q' => $from['q'],
        'from_hex_r' => $from['r'],
        'to_hex_q' => $to['q'],
        'to_hex_r' => $to['r'],
        'from_h3_index_res14' => $from['h3_index_res14'],
        'to_h3_index_res14' => $to['h3_index_res14'],
        'direction' => (string) ($link['direction'] ?? 'bidirectional'),
        'kind' => (string) ($link['kind'] ?? 'hallway'),
        'default_state' => (string) ($link['default_state'] ?? 'open'),
        'trap_data' => isset($link['trap_data']) ? $this->encode($link['trap_data']) : NULL,
        'lock_data' => isset($link['lock_data']) ? $this->encode($link['lock_data']) : NULL,
        'requirements_data' => isset($link['requirements']) ? $this->encode($link['requirements']) : NULL,
        'description' => isset($link['description']) ? (string) $link['description'] : NULL,
        'travel_cost' => max(0, (int) ($link['travel_cost'] ?? 0)),
        'is_discovered_default' => 1,
      ];
    }

    $excluded_parents = $street_placement === NULL ? [] : [$street_placement['placement_id']];
    $parents = RoomPlacementContainment::immediateParents($placement_hexes, $excluded_parents);
    if ($street_placement !== NULL) {
      $rows = array_merge($rows, $this->districtStreetContactRows($dungeon_id, $street_placement, $street_hexes, $ports, array_keys($parents)));
    }
    $explicit_endpoints = [];
    foreach ($aggregate['port_links'] ?? [] as $link) {
      foreach (['from', 'to'] as $side) {
        $endpoint = $link[$side] ?? [];
        $explicit_endpoints[(string) ($endpoint['placement_id'] ?? '') . ':' . (string) ($endpoint['port_id'] ?? '')] = TRUE;
      }
    }
    $rows = array_merge($rows, $this->nestedRoomContactRows($dungeon_id, $placement_hexes, $ports, $placements, $excluded_parents, $explicit_endpoints));

    return $rows;
  }

  /**
   * Projects a smaller room placed wholly inside a larger room.
   *
   * @return array<int, array<string, mixed>>
   */
  private function nestedRoomContactRows(string $dungeon_id, array $placement_hexes, array $ports, array $placements, array $excluded_parents = [], array $explicit_endpoints = []): array {
    $rows = [];
    foreach ($ports as $port) {
      if (($port['kind'] ?? '') !== 'entry') {
        continue;
      }
      $child_id = (string) ($port['placement_id'] ?? '');
      if (in_array($child_id, $excluded_parents, TRUE) || isset($explicit_endpoints[$child_id . ':' . (string) ($port['port_id'] ?? '')])) {
        continue;
      }
      $parent_id = RoomPlacementContainment::immediateParent($placement_hexes, $child_id, $excluded_parents);
      if ($parent_id === NULL) {
        continue;
      }
      $rows[] = [
        'connection_id' => self::implicitConnectionId('contained-entry', $dungeon_id, $parent_id, $child_id, (string) $port['port_id']),
        'dungeon_id' => $dungeon_id,
        'from_room_id' => (string) ($placements[$parent_id]['room_id'] ?? ''),
        'to_room_id' => (string) $port['room_id'],
        'from_hex_q' => (int) $port['q'],
        'from_hex_r' => (int) $port['r'],
        'to_hex_q' => (int) $port['q'],
        'to_hex_r' => (int) $port['r'],
        'from_h3_index_res14' => (string) $port['h3_index_res14'],
        'to_h3_index_res14' => (string) $port['h3_index_res14'],
        'direction' => 'bidirectional',
        'kind' => 'door',
        'default_state' => 'open',
        'trap_data' => NULL,
        'lock_data' => NULL,
        'requirements_data' => NULL,
        'description' => 'Implicit entry from a containing room into a wholly nested room.',
        'travel_cost' => 0,
        'is_discovered_default' => 1,
      ];
    }
    return $rows;
  }

  /**
   * Projects district building entry ports on street hexes as real connectors.
   *
   * The district street is ground underneath building rooms, not a room with
   * authored door ports. Its building doors therefore create implicit,
   * bidirectional street-to-room connections.
   *
   * @return array<int, array<string, mixed>>
   *   Rows ready for dungeoncrawler_content_connections insertion.
   */
  private function districtStreetContactRows(string $dungeon_id, array $street, array $street_hexes, array $ports, array $nested_ids = []): array {
    $rows = [];
    foreach ($ports as $port) {
      if (($port['kind'] ?? '') !== 'entry' || ($port['placement_id'] ?? '') === ($street['placement_id'] ?? '')
        || in_array($port['placement_id'] ?? '', $nested_ids, TRUE)) {
        continue;
      }
      $hex_key = RoomPlacementTransformer::hexKey(['q' => (int) $port['q'], 'r' => (int) $port['r']]);
      if (!isset($street_hexes[$hex_key])) {
        continue;
      }
      $rows[] = [
        'connection_id' => self::implicitConnectionId('district-entry', $dungeon_id, (string) $street['placement_id'], (string) $port['placement_id'], (string) $port['port_id']),
        'dungeon_id' => $dungeon_id,
        'from_room_id' => (string) $street['room_id'],
        'to_room_id' => (string) $port['room_id'],
        'from_hex_q' => (int) $port['q'],
        'from_hex_r' => (int) $port['r'],
        'to_hex_q' => (int) $port['q'],
        'to_hex_r' => (int) $port['r'],
        'from_h3_index_res14' => (string) $port['h3_index_res14'],
        'to_h3_index_res14' => (string) $port['h3_index_res14'],
        'direction' => 'bidirectional',
        'kind' => 'door',
        'default_state' => 'open',
        'trap_data' => NULL,
        'lock_data' => NULL,
        'requirements_data' => NULL,
        'description' => 'Implicit district entry from the street ground into the placed room.',
        'travel_cost' => 0,
        'is_discovered_default' => 1,
      ];
    }
    return $rows;
  }

  private function assertConnectionSchema(): void {
    $schema = $this->database->schema();
    $table = 'dungeoncrawler_content_connections';
    if (!$schema->tableExists($table)) {
      throw new \RuntimeException('connector_projection_schema_missing:' . $table);
    }
    foreach (['connection_id', 'dungeon_id', 'from_room_id', 'to_room_id', 'from_hex_q', 'from_hex_r', 'to_hex_q', 'to_hex_r', 'from_h3_index_res14', 'to_h3_index_res14'] as $field) {
      if (!$schema->fieldExists($table, $field)) {
        throw new \RuntimeException('connector_projection_schema_missing:' . $field);
      }
    }
  }

  private function roomVersion(string $version_id): ?array {
    $row = $this->database->select('dungeoncrawler_content_room_versions', 'v')
      ->fields('v', ['room_payload', 'payload_hash'])
      ->condition('version_id', $version_id)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return NULL;
    }
    $payload = (string) $row['room_payload'];
    if (!hash_equals((string) $row['payload_hash'], hash('sha256', $payload))) {
      throw new \RuntimeException('published_room_payload_integrity_invalid:' . $version_id);
    }
    return json_decode($payload, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  private function roomPorts(array $room): array {
    $ports = [];
    foreach (['entry' => 'entry_ports', 'exit' => 'exit_ports'] as $kind => $key) {
      foreach ($room[$key] ?? [] as $port) {
        $ports[] = [
          'port_id' => (string) $port['port_id'],
          'kind' => $kind,
          'q' => (int) $port['hex']['q'],
          'r' => (int) $port['hex']['r'],
          'edge' => (int) $port['edge'],
        ];
      }
    }
    return $ports;
  }

  private function finding(string $code, string $message, array $subjects): array {
    return [
      'severity' => 'error',
      'code' => $code,
      'message' => $message,
      'subjects' => $subjects,
    ];
  }

  private function encode(array $value): string {
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  }

}
