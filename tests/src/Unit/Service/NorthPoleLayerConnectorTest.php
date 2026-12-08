<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ConnectorDefinitionService;
use Drupal\dungeoncrawler_content\Service\NavigationService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * Tests a campaign connector between the North Pole H3 layers.
 *
 * @group dungeoncrawler_content
 * @group underworld
 */
final class NorthPoleLayerConnectorTest extends UnitTestCase {

  public function testBidirectionalStairConnectorRetainsTheSharedH3Landing(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, layout_data TEXT, contents_data TEXT)');
    $database->query('CREATE TABLE {dungeoncrawler_content_connections} (connection_id TEXT, dungeon_id TEXT)');
    $database->query('CREATE TABLE {dc_campaign_connections} (
      campaign_id INTEGER,
      connection_id TEXT,
      dungeon_id TEXT,
      to_dungeon_id TEXT,
      from_room_id TEXT,
      to_room_id TEXT,
      from_hex_q INTEGER,
      from_hex_r INTEGER,
      to_hex_q INTEGER,
      to_hex_r INTEGER,
      from_h3_index_res14 TEXT,
      to_h3_index_res14 TEXT,
      direction TEXT,
      kind TEXT,
      state TEXT,
      trap_data TEXT,
      lock_data TEXT,
      requirements_data TEXT,
      description TEXT,
      travel_cost INTEGER,
      is_discovered INTEGER,
      is_passable INTEGER,
      source_connection_id TEXT,
      created INTEGER,
      updated INTEGER
    )');

    $upper_dungeon_id = 'new-dungeon-fc96cdcf';
    $lower_dungeon_id = 'new-dungeon-79c43765';
    $upper_room_id = 'northpole_arrival';
    $lower_room_id = 'new-room-3a187b44';
    $upper_h3 = H3SpatialHelper::projectDungeonLevelCell(
      $upper_dungeon_id,
      2,
      0,
      'district',
      ['latitude' => 90.0, 'longitude' => 0.0],
    )['h3_index'];
    $lower_h3 = H3SpatialHelper::projectDungeonLevelCell(
      $lower_dungeon_id,
      -4,
      4,
      'district',
      ['latitude' => 89.9998615675076, 'longitude' => 96.38115555351274],
    )['h3_index'];
    $this->assertSame('8e0326233ab03a7', $upper_h3);
    $this->assertSame($upper_h3, $lower_h3);

    foreach ([
      [$upper_dungeon_id, $upper_room_id, 0],
      [$lower_dungeon_id, $lower_room_id, -1],
    ] as [$dungeon_id, $room_id, $level_id]) {
      $database->insert('dc_campaign_maps')->fields([
        'campaign_id' => 42,
        'dungeon_id' => $dungeon_id,
        'dungeon_data' => json_encode([
          'dungeon_id' => $dungeon_id,
          'rooms' => [['room_id' => $room_id]],
          'hex_map' => ['metadata' => ['canonical_metadata' => [
            'world_id' => 'Forseti',
            'level_id' => $level_id,
            'map_context_id' => 'northpole',
          ]]],
        ], JSON_THROW_ON_ERROR),
      ])->execute();
    }

    $connectors = new ConnectorDefinitionService($database);
    $connection_id = $connectors->saveCampaignConnector(42, [
      'connection_id' => 'north-pole-level-connector',
      'dungeon_id' => $upper_dungeon_id,
      'to_dungeon_id' => $lower_dungeon_id,
      'from_room_id' => $upper_room_id,
      'to_room_id' => $lower_room_id,
      'from_hex' => ['q' => 2, 'r' => 0],
      'to_hex' => ['q' => -4, 'r' => 4],
      'from_h3_index_res14' => $upper_h3,
      'to_h3_index_res14' => $lower_h3,
      'kind' => 'stairs',
      'direction' => 'bidirectional',
      'state' => 'open',
      'description' => 'North Pole stairs between levels 0 and -1.',
      'is_discovered_default' => 1,
    ]);
    $connection = $database->select('dc_campaign_connections', 'c')
      ->fields('c')
      ->condition('campaign_id', 42)
      ->condition('connection_id', $connection_id)
      ->execute()
      ->fetchAssoc();
    $this->assertIsArray($connection);

    $connector_source = $this->getMockBuilder(ConnectorDefinitionService::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['loadCampaignConnectorsForDungeon'])
      ->getMock();
    $connector_source->method('loadCampaignConnectorsForDungeon')
      ->willReturnCallback(static fn(int $campaign_id, string $dungeon_id): array =>
        $campaign_id === 42 && in_array($dungeon_id, [$upper_dungeon_id, $lower_dungeon_id], TRUE)
          ? [$connection]
          : []
      );
    $navigation = new NavigationService(NULL, $connector_source);
    $upper_capability = $navigation->buildNavigationCapabilities([
      'campaign_id' => 42,
      'dungeon_id' => $upper_dungeon_id,
    ], $upper_room_id)[0];
    $lower_capability = $navigation->buildNavigationCapabilities([
      'campaign_id' => 42,
      'dungeon_id' => $lower_dungeon_id,
    ], $lower_room_id)[0];

    $this->assertSame('north-pole-level-connector', $connection_id);
    $this->assertSame($upper_dungeon_id, $connection['dungeon_id']);
    $this->assertSame($lower_dungeon_id, $connection['to_dungeon_id']);
    $this->assertSame($upper_room_id, $connection['from_room_id']);
    $this->assertSame($lower_room_id, $connection['to_room_id']);
    $this->assertSame(2, (int) $connection['from_hex_q']);
    $this->assertSame(0, (int) $connection['from_hex_r']);
    $this->assertSame(-4, (int) $connection['to_hex_q']);
    $this->assertSame(4, (int) $connection['to_hex_r']);
    $this->assertSame($upper_h3, $connection['from_h3_index_res14']);
    $this->assertSame($lower_h3, $connection['to_h3_index_res14']);
    $this->assertSame('stairs', $connection['kind']);
    $this->assertSame('bidirectional', $connection['direction']);
    $this->assertSame($lower_dungeon_id, $upper_capability['dungeon_switch']['map_id']);
    $this->assertSame($lower_h3, $upper_capability['dungeon_switch']['target_h3_index_res14']);
    $this->assertSame($upper_dungeon_id, $lower_capability['dungeon_switch']['map_id']);
    $this->assertSame($upper_h3, $lower_capability['dungeon_switch']['target_h3_index_res14']);
  }

}
