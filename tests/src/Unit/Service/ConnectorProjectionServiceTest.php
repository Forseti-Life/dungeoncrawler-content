<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\ConnectorProjectionService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
class ConnectorProjectionServiceTest extends UnitTestCase {

  public function testStreetlessDistrictDoesNotRequireStreetProjection(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options), $options,
    );
    $db->query('CREATE TABLE {dungeoncrawler_content_connections} (connection_id TEXT, dungeon_id TEXT, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT, room_payload TEXT, payload_hash TEXT)');
    $room = json_encode(['hexes' => [['q' => 0, 'r' => 0]], 'entry_ports' => [], 'exit_ports' => []], JSON_THROW_ON_ERROR);
    $db->insert('dungeoncrawler_content_room_versions')->fields([
      'version_id' => 'v1', 'room_payload' => $room, 'payload_hash' => hash('sha256', $room),
    ])->execute();
    $projector = new ConnectorProjectionService($db);
    $this->assertSame([], $projector->project('fixture', [
      'dungeon_id' => 'fixture', 'kind' => 'district',
      'room_placements' => [[
        'placement_id' => 'p1', 'room_id' => 'room', 'version_id' => 'v1',
        'origin' => ['q' => 0, 'r' => 0], 'rotation_steps' => 0,
      ]],
      'port_links' => [],
    ]));
  }

  public function testDistrictBuildingEntriesProjectBidirectionalStreetConnectors(): void {
    $projector = new ConnectorProjectionService($this->createMock(Connection::class));
    $project = new \ReflectionMethod($projector, 'districtStreetContactRows');
    $ports = [
      'building:on-street' => [
        'placement_id' => 'building',
        'room_id' => 'tavern',
        'port_id' => 'front',
        'kind' => 'entry',
        'q' => 2,
        'r' => -1,
        'h3_index_res14' => '8e754e64992c377',
      ],
      'building:off-street' => [
        'placement_id' => 'building',
        'room_id' => 'tavern',
        'port_id' => 'rear',
        'kind' => 'entry',
        'q' => 8,
        'r' => 8,
        'h3_index_res14' => '8e754e64992c37f',
      ],
      'building:out' => [
        'placement_id' => 'building',
        'room_id' => 'tavern',
        'port_id' => 'out',
        'kind' => 'exit',
        'q' => 2,
        'r' => -1,
        'h3_index_res14' => '8e754e64992c377',
      ],
    ];

    $rows = $project->invoke(
      $projector,
      'absalom',
      ['placement_id' => 'street-placement', 'room_id' => 'streets'],
      ['2:-1' => TRUE],
      $ports
    );

    $this->assertCount(1, $rows);
    $this->assertSame('streets', $rows[0]['from_room_id']);
    $this->assertSame('tavern', $rows[0]['to_room_id']);
    $this->assertSame('bidirectional', $rows[0]['direction']);
    $this->assertSame(2, $rows[0]['from_hex_q']);
    $this->assertSame(-1, $rows[0]['from_hex_r']);
  }

  public function testNestedRoomEntryProjectsBidirectionalContainerConnector(): void {
    $projector = new ConnectorProjectionService($this->createMock(Connection::class));
    $project = new \ReflectionMethod($projector, 'nestedRoomContactRows');
    $ports = [
      'inner:entry' => [
        'placement_id' => 'inner',
        'room_id' => 'inner-room',
        'port_id' => 'entry-1',
        'kind' => 'entry',
        'q' => 2,
        'r' => 0,
        'h3_index_res14' => '8e754e64992c377',
      ],
    ];
    $hexes = [
      'outer' => ['0:0' => TRUE, '1:0' => TRUE, '2:0' => TRUE, '0:1' => TRUE],
      'inner' => ['1:0' => TRUE, '2:0' => TRUE],
    ];

    $rows = $project->invoke(
      $projector,
      'fixture',
      $hexes,
      $ports,
      [
        'outer' => ['room_id' => 'outer-room'],
        'inner' => ['room_id' => 'inner-room'],
      ],
    );

    $this->assertCount(1, $rows);
    $this->assertSame('outer-room', $rows[0]['from_room_id']);
    $this->assertSame('inner-room', $rows[0]['to_room_id']);
    $this->assertSame('bidirectional', $rows[0]['direction']);
  }

  public function testDistrictNestedEntriesUseTheirParentAndRespectExplicitLinks(): void {
    $options = ['database' => ':memory:'];
    $db = new \Drupal\sqlite\Driver\Database\sqlite\Connection(
      \Drupal\sqlite\Driver\Database\sqlite\Connection::open($options), $options,
    );
    $db->query('CREATE TABLE {dungeoncrawler_content_connections} (connection_id TEXT, dungeon_id TEXT, from_room_id TEXT, to_room_id TEXT, from_hex_q INTEGER, from_hex_r INTEGER, to_hex_q INTEGER, to_hex_r INTEGER, from_h3_index_res14 TEXT, to_h3_index_res14 TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT, room_payload TEXT, payload_hash TEXT)');
    $port = static fn(string $id): array => ['port_id' => $id, 'hex' => ['q' => 0, 'r' => 0], 'edge' => 0];
    $rooms = [
      'street' => ['room_type' => 'street', 'hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0], ['q' => 2, 'r' => 0], ['q' => 3, 'r' => 0]]],
      'outer' => ['hexes' => [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0], ['q' => 2, 'r' => 0]], 'entry_ports' => [$port('in')], 'exit_ports' => [$port('out')]],
      'inner' => ['hexes' => [['q' => 0, 'r' => 0]], 'entry_ports' => [$port('in')]],
      'shop' => ['hexes' => [['q' => 0, 'r' => 0]], 'entry_ports' => [$port('in')]],
    ];
    $placements = [];
    foreach ($rooms as $id => $room) {
      $payload = json_encode($room, JSON_THROW_ON_ERROR);
      $db->insert('dungeoncrawler_content_room_versions')->fields([
        'version_id' => $id, 'room_payload' => $payload, 'payload_hash' => hash('sha256', $payload),
      ])->execute();
      $placements[] = [
        'placement_id' => $id, 'room_id' => $id, 'version_id' => $id,
        'origin' => ['q' => $id === 'shop' ? 3 : 0, 'r' => 0], 'rotation_steps' => 0,
      ];
    }
    $aggregate = ['dungeon_id' => 'fixture', 'kind' => 'district', 'room_placements' => $placements, 'port_links' => []];
    $projector = new ConnectorProjectionService($db);
    $rows = $projector->project('fixture', $aggregate);
    $this->assertSame(['street>outer', 'street>shop', 'outer>inner'], array_map(
      static fn(array $row): string => $row['from_room_id'] . '>' . $row['to_room_id'], $rows,
    ));

    $aggregate['port_links'][] = [
      'link_id' => 'locked-link',
      'from' => ['placement_id' => 'outer', 'port_id' => 'out'],
      'to' => ['placement_id' => 'inner', 'port_id' => 'in'],
      'direction' => 'one_way', 'kind' => 'door', 'default_state' => 'locked',
    ];
    $rows = $projector->project('fixture', $aggregate);
    $this->assertSame(['outer>inner', 'street>outer', 'street>shop'], array_map(
      static fn(array $row): string => $row['from_room_id'] . '>' . $row['to_room_id'], $rows,
    ));
    $this->assertSame('locked', $rows[0]['default_state']);
    $this->assertSame('one_way', $rows[0]['direction']);

    $aggregate['kind'] = 'dungeon';
    $aggregate['room_placements'] = array_values(array_filter($placements, static fn(array $p): bool => in_array($p['placement_id'], ['outer', 'inner'], TRUE)));
    $aggregate['port_links'] = [];
    $rows = $projector->project('fixture', $aggregate);
    $this->assertCount(1, $rows);
    $this->assertSame('outer', $rows[0]['from_room_id']);
    $this->assertSame('inner', $rows[0]['to_room_id']);
  }

}
