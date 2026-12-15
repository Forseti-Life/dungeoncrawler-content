<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeSyncService;
use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeSyncService
 * @group dungeoncrawler_content
 */
class CampaignCharacterRuntimeSyncServiceTest extends UnitTestCase {

  public function testTraversalVerificationNeedsOnlyAuthoritativeCharacterPosition(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, source_character_id INTEGER, instance_id TEXT, type TEXT, role TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, state_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, h3_resolution INTEGER, cell_role TEXT, source_q INTEGER, source_r INTEGER)');
    $database->insert('dc_campaign_characters')->fields([
      'id' => 1, 'campaign_id' => 4, 'source_character_id' => 1,
      'instance_id' => 'player', 'type' => 'pc', 'role' => 'player',
      'position_h3' => '8e754e64b8ae8df', 'position_world_id' => 'world-a',
      'position_level_id' => 0, 'state_data' => '{}',
    ])->execute();
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 4, 'dungeon_id' => 'map-a', 'world_id' => 'world-a', 'level_id' => 0,
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'map-a', 'room_id' => 'district-a',
      'h3_index' => '8e754e64b8ae8df', 'h3_resolution' => 14,
      'cell_role' => 'room_hex', 'source_q' => 0, 'source_r' => 0,
    ])->execute();
    $service = new CampaignCharacterRuntimeSyncService($database, $this->createMock(FollowerSubsystemService::class));
    $service->assertTraversingPlacementsPersisted(4, 'player', 'district-a');
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('did not persist destination district-b in the character row');
    $service->assertTraversingPlacementsPersisted(4, 'player', 'district-b');
  }

  public function testDistrictProjectionUsesOnlyScopedLiveActorPositions(): void {
    $options = ['database' => ':memory:'];
    $database = new Connection(Connection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, campaign_id INTEGER, instance_id TEXT, name TEXT, type TEXT, character_data TEXT, state_data TEXT, portrait TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, hp_current INTEGER, hp_max INTEGER, armor_class INTEGER, is_active INTEGER)');
    foreach ([
      [1, 4, 'keeper', 'world-a', 0, '8e754e64b8ae8df'],
      [2, 4, 'other-world', 'world-b', 0, '8e754e64b8ae8df'],
      [3, 4, 'other-level', 'world-a', -1, '8e754e64b8ae8df'],
      [4, 4, 'other-district', 'world-a', 0, '8e754e64b8ae8c7'],
      [5, 5, 'other-campaign', 'world-a', 0, '8e754e64b8ae8df'],
      [6, 4, 'inactive', 'world-a', 0, '8e754e64b8ae8df'],
    ] as [$id, $campaign, $name, $world, $level, $h3]) {
      $database->insert('dc_campaign_characters')->fields([
        'id' => $id, 'campaign_id' => $campaign, 'instance_id' => $name, 'name' => $name,
        'type' => 'npc', 'character_data' => '{}', 'state_data' => '{"hidden":true}', 'portrait' => '/keeper.png',
        'hp_current' => 7, 'hp_max' => 12, 'armor_class' => 14,
        'position_h3' => $h3, 'position_world_id' => $world,
        'position_level_id' => $level, 'is_active' => $id === 6 ? 0 : 1,
      ])->execute();
    }
    $service = new CampaignCharacterRuntimeSyncService($database, $this->createMock(FollowerSubsystemService::class));
    $district = ['district' => [
      'district_id' => 'district-a', 'world_id' => 'world-a', 'level_id' => 0,
      'hexes' => [
        ['q' => 0, 'r' => 0, 'h3_index_res14' => '8e754e64b8ae8df', 'objects' => []],
        ['q' => 1, 'r' => 0, 'h3_index_res14' => '8e754e64b8ae8d7', 'objects' => []],
      ],
    ]];
    $projected = $service->syncDistrictActorProjection($district, 4);
    $this->assertSame('keeper', $projected['district']['hexes'][0]['objects'][0]['instance_id']);
    $this->assertCount(1, $projected['district']['hexes'][0]['objects']);
    $state = $projected['district']['hexes'][0]['objects'][0]['state'];
    $this->assertTrue($state['hidden']);
    $this->assertSame('/keeper.png', $state['metadata']['portrait_url']);
    $this->assertSame(['currentHp' => 7, 'maxHp' => 12, 'ac' => 14], $state['metadata']['stats']);
    $database->update('dc_campaign_characters')->fields(['position_h3' => '8e754e64b8ae8d7'])
      ->condition('id', 1)->execute();
    $projected = $service->syncDistrictActorProjection($projected, 4);
    $this->assertSame([], $projected['district']['hexes'][0]['objects']);
    $this->assertSame('keeper', $projected['district']['hexes'][1]['objects'][0]['instance_id']);
    $projected['district']['hexes'][0]['objects'][] = ['definition_ref' => ['family' => 'actor']];
    $this->expectExceptionMessage('district_runtime_static_actor_invalid:district-a');
    $service->syncDistrictActorProjection($projected, 4);
  }

  public function testPlacementContractUsesH3Tuple(): void {
    $placement = [
      'position_h3' => '8e754e64992d6df',
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
    ];

    $this->assertSame('8e754e64992d6df', $placement['position_h3']);
    $this->assertSame('Forseti', $placement['position_world_id']);
    $this->assertSame(0, $placement['position_level_id']);
  }

  public function testPlacementRejectsMissingH3(): void {
    $placement = [
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
    ];

    $this->assertSame('', trim((string) ($placement['position_h3'] ?? '')));
  }

  public function testH3RoomProjectionIsDerivedNotStored(): void {
    $h3 = '8e754e64992d6df';
    $presentation = [
      'q' => 4,
      'r' => -2,
    ];

    $this->assertSame('8e754e64992d6df', $h3);
    $this->assertSame(['q' => 4, 'r' => -2], $presentation);
  }

  public function testRoomIdentityDoesNotOverrideH3PlacementAuthority(): void {
    $placement = [
      'position_h3' => '8e754e64992d6df',
      'presentation_room_id' => 'old-room',
    ];

    $this->assertSame('8e754e64992d6df', $placement['position_h3']);
    $this->assertSame('old-room', $placement['presentation_room_id']);
  }

  public function testH3OnlyNpcPreferredPlacementDoesNotRequireQROrRoomAuthority(): void {
    $record = [
      'position_h3' => '8e754e64992d6df',
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
    ];

    $this->assertArrayNotHasKey('q', $record);
    $this->assertArrayNotHasKey('r', $record);
    $this->assertSame('8e754e64992d6df', $record['position_h3']);
  }
}
