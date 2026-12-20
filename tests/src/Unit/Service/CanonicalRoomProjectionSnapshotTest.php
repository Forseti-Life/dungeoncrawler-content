<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\dungeoncrawler_content\Commands\InitialGameContentCommands;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\CampaignItemDefinitionStorage;
use Drupal\dungeoncrawler_content\Service\DungeonPayloadStatePersistenceService;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\GraphVersionService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\MapVisualStateProjector;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\RuntimeGraphAssemblerService;
use Drupal\dungeoncrawler_content\Service\RoomRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\RoomStateService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Core\Session\AccountProxyInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Drush\Style\DrushStyle;

/**
 * Published room projection consumes embedded definition snapshots only.
 *
 * @group dungeoncrawler_content
 */
class CanonicalRoomProjectionSnapshotTest extends TestCase {

  public function testInitialContentReusesCampaignItemDefinitions(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_content_registry} (
      campaign_id INTEGER NOT NULL, content_type TEXT NOT NULL, content_id TEXT NOT NULL,
      name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT,
      source_content_id TEXT, source_version TEXT, created INTEGER, updated INTEGER,
      UNIQUE(campaign_id, content_type, content_id)
    )');
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (
      content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT,
      tags TEXT, schema_data TEXT, version TEXT, source_file TEXT
    )');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'lantern', 'name' => 'Lantern',
      'schema_data' => '{"name":"Lantern"}', 'version' => '1.0.0', 'source_file' => 'library',
    ])->execute();
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $command = new class($db, $logger, $this->createMock(DrushStyle::class)) extends InitialGameContentCommands {
      public function __construct($database, $logger, private readonly DrushStyle $testOutput) {
        parent::__construct($database, $logger);
      }
      protected function io(): DrushStyle {
        return $this->testOutput;
      }
      public function seed(int $campaign_id, array $items): void {
        $this->createContentObjects($campaign_id, ['contents_data' => ['items' => $items]]);
      }
    };
    $item = [['content_id' => 'lantern', 'name' => 'Placement name']];
    $command->seed(4, $item);
    $db->update('dc_campaign_content_registry')->fields(['name' => 'Campaign edit'])
      ->condition('campaign_id', 4)->condition('content_id', 'lantern')->execute();
    $command->seed(4, $item);
    $rows = $db->select('dc_campaign_content_registry', 'c')->fields('c')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $rows);
    $this->assertSame('Campaign edit', $rows[0]['name']);
    $this->assertSame('{"name":"Lantern"}', $rows[0]['schema_data']);
    $this->expectExceptionMessage('published_item_not_found:draft');
    $command->seed(4, [['content_id' => 'draft']]);
  }

  public function testInitialContentRollsBackItemsWhenRoomCreationFails(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER, name TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, updated INTEGER)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_content_id TEXT, source_version TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, content_type, content_id))');
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, version TEXT, source_file TEXT)');
    $db->insert('dc_campaigns')->fields(['id' => 4, 'name' => 'Campaign'])->execute();
    $db->insert('dungeoncrawler_content_rooms')->fields([
      'room_id' => 'tavern_entrance',
      'name' => 'Tavern',
      'contents_data' => '{"items":[{"content_id":"lantern"}]}',
      'updated' => 1,
    ])->execute();
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'lantern', 'name' => 'Lantern',
      'schema_data' => '{"name":"Lantern"}', 'version' => '1.0.0', 'source_file' => 'library',
    ])->execute();
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerChannelInterface::class));
    $command = new class($db, $logger, $this->createMock(DrushStyle::class)) extends InitialGameContentCommands {
      public function __construct($database, $logger, private readonly DrushStyle $testOutput) {
        parent::__construct($database, $logger);
      }
      protected function io(): DrushStyle {
        return $this->testOutput;
      }
      protected function createRoom(int $campaign_id, array $room_data, bool $force = FALSE): void {
        throw new \RuntimeException('room creation failed');
      }
      public function load(int $campaign_id): bool {
        return $this->loadContentForCampaign($campaign_id);
      }
    };
    $this->assertFalse($command->load(4));
    $this->assertSame(0, (int) $db->select('dc_campaign_content_registry', 'c')->countQuery()->execute()->fetchField());
  }

  public function testCampaignItemDefinitionsAreInsertedWithTheirCampaignIdentity(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_content_registry} (
      campaign_id INTEGER NOT NULL, content_type TEXT NOT NULL, content_id TEXT NOT NULL,
      name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT,
      source_content_id TEXT, source_version TEXT, created INTEGER, updated INTEGER,
      UNIQUE(campaign_id, content_type, content_id)
    )');
    $db->query('CREATE TABLE {dungeoncrawler_content_registry} (
      content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT,
      tags TEXT, schema_data TEXT, version TEXT, source_file TEXT
    )');
    $db->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'lantern', 'name' => 'Lantern',
      'schema_data' => '{"name":"Lantern"}', 'version' => '1.0.0', 'source_file' => 'library',
    ])->execute();
    $storage = new CampaignItemDefinitionStorage($db);
    $published = $storage->ensurePublished(4, 'lantern');
    $this->assertSame(4, (int) $published['campaign_id']);
    $this->assertSame('lantern', $published['content_id']);
    $db->update('dc_campaign_content_registry')->fields(['name' => 'Modified'])
      ->condition('campaign_id', 4)->condition('content_id', 'lantern')->execute();
    $this->assertSame('Modified', $storage->ensurePublished(4, 'lantern')['name']);
    $generated = $storage->ensureGenerated(4, 'custom', ['name' => 'Custom']);
    $this->assertSame('custom', $generated['content_id']);
    $this->assertNull($generated['source_content_id']);
    $this->assertSame('Custom', $storage->ensureGenerated(4, 'custom', ['name' => 'Ignored'])['name']);
    $this->expectExceptionMessage('published_item_not_found:draft');
    $storage->ensurePublished(4, 'draft');
  }

  /**
   * A published door is owned by the runtime hex, not obstacle contents.
   */
  public function testPublishedDoorMaterializesAsHexObject(): void {
    $definition = [
      'object_id' => 'oak_door',
      'label' => 'Oak door',
      'category' => 'door',
      'movable' => FALSE,
      'movement' => ['passable' => FALSE, 'blocks_movement' => TRUE, 'cost_multiplier' => 1],
    ];
    $snapshot = $this->snapshot($definition);
    $snapshot['family'] = $snapshot['placeable']['family'] = 'obstacle';
    $snapshot['definition_id'] = $snapshot['placeable']['definition_id'] = 'oak_door';
    $door = $this->entity($snapshot);
    $door['definition_ref'] = ['family' => 'obstacle', 'definition_id' => 'oak_door', 'version' => '1.0.0'];
    $room = [
      'room_id' => 'tavern',
      'hexes' => [['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor', 'h3_index_res14' => '8e754e64992d6df']],
      'placements' => [$door],
    ];
    $projection = new CanonicalRoomProjectionService();
    $resolved = ['room_id' => 'tavern', 'room_version_id' => 'version', 'room_payload' => $room];
    $runtime = $projection->buildRuntimeRoom($resolved);
    $hex = $runtime['_layout_data']['hexes'][0];
    $this->assertSame($door['instance_id'], $hex['objects'][0]['object_instance_id']);
    $this->assertFalse($hex['objects'][0]['passable']);
    $this->assertTrue($hex['objects'][0]['blocks_movement']);
    $this->assertSame([], $runtime['_contents_data']['obstacles']);
    $this->assertSame([], $runtime['_contents_data']['entities']);
    $scope = ['active_room_id' => 'tavern', 'rooms' => ['tavern' => $runtime]];
    $this->assertFalse((new MovementResolverService(new HexUtilityService()))->isPassable(['q' => 0, 'r' => 0], $scope));
    $visual = (new MapVisualStateProjector())->project($scope);
    $this->assertSame($door['instance_id'], $visual['topology']['rooms']['tavern']['hexes'][0]['objects'][0]['object_instance_id']);

    $resolved['room_payload']['placements'][0]['state_defaults']['passable'] = TRUE;
    $open = $projection->buildRuntimeRoom($resolved)['_layout_data']['hexes'][0]['objects'][0];
    $this->assertTrue($open['passable']);
    $this->assertFalse($open['blocks_movement']);

    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $db->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $db->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT)');
    $db->query("CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, instance_id TEXT, position_h3 TEXT, position_world_id TEXT DEFAULT '', position_level_id INTEGER DEFAULT 0, is_active INTEGER)");
    $db->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, cell_role TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER)');
    $db->insert('dc_campaign_maps')->fields(['campaign_id' => 1, 'dungeon_id' => 'district', 'dungeon_data' => '{}'])->execute();
    $db->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district', 'room_id' => 'tavern', 'h3_index' => '8e754e64992d6df',
      'cell_role' => 'room_hex', 'h3_resolution' => 14, 'source_q' => 0, 'source_r' => 0,
    ])->execute();
    $db->insert('dc_campaign_characters')->fields([
      'campaign_id' => 1, 'instance_id' => 'hero',
      'position_h3' => '8e754e64992d6df',
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
      'is_active' => 1,
    ])->execute();
    $runtime['_layout_data']['metadata']['campaign_source']['h3_normalization'] = 'native_h3_level_space';
    $store = new CanonicalRoomProjectionService($db);
    $store->persistProjectedRoom(1, $runtime);
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $room_state = new RoomStateService(
      $db,
      $logger,
      $this->createMock(EventDispatcherInterface::class),
      new StateValidationService($logger),
    );
    $transaction = $db->startTransaction();
    $this->assertTrue($room_state->toggleHexDoor(1, 'hero', 'tavern', ['q' => 0, 'r' => 0], '8e754e64992d6df', $door['instance_id'], FALSE));
    unset($transaction);
    $repeat = $store->persistProjectedRoom(1, $runtime);
    $this->assertTrue($repeat['room']['hexes'][0]['objects'][0]['passable']);
    $stored = json_decode((string) $db->select('dc_campaign_districts', 'r')->fields('r', ['layout_data'])
      ->condition('campaign_id', 1)->condition('room_id', 'tavern')->execute()->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertTrue($stored['hexes'][0]['objects'][0]['passable']);
  }

  public function testPublishedDoorOutsideHexFailsProjection(): void {
    $definition = ['object_id' => 'oak_door', 'category' => 'door', 'movement' => ['passable' => FALSE]];
    $snapshot = $this->snapshot($definition);
    $snapshot['family'] = $snapshot['placeable']['family'] = 'obstacle';
    $snapshot['definition_id'] = $snapshot['placeable']['definition_id'] = 'oak_door';
    $door = $this->entity($snapshot);
    $door['definition_ref'] = ['family' => 'obstacle', 'definition_id' => 'oak_door', 'version' => '1.0.0'];
    $door['anchor_hex'] = ['q' => 1, 'r' => 0];
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('one matching hex');
    (new CanonicalRoomProjectionService())->buildRuntimeRoom([
      'room_id' => 'tavern',
      'room_version_id' => 'version',
      'room_payload' => ['room_id' => 'tavern', 'hexes' => [['q' => 0, 'r' => 0]], 'placements' => [$door]],
    ]);
  }

  public function testPublishedActorPlacementUsesAuthorityOnceAndPreservesLocalPosition(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $db->insert('dc_campaigns')->fields(['id' => 1])->execute();
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $db->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $authority = $this->createMock(ActorCommandProcessor::class);
    $principal = $this->createMock(AccountProxyInterface::class);
    $authority->expects($this->once())->method('createPrepared')
      ->with('actor.campaign.instantiate', $this->callback(function (array $fields): bool {
        $state = json_decode($fields['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('keeper', $state['content_id']);
        $this->assertSame('actor-placement', $state['_spawn']['placement_instance_id']);
        $this->assertArrayNotHasKey('definition_version', $state['_spawn']);
        $this->assertArrayNotHasKey('definition_hash', $state['_spawn']);
        $this->assertSame('8e754e64b8ae8df', $fields['position_h3']);
        $this->assertSame(12, $fields['hp_current']);
        $this->assertSame(12, $state['hp_current']);
        $this->assertTrue($state['hidden']);
        $this->assertSame(3, $state['_spawn']['orientation']);
        return TRUE;
      }), $principal, TRUE)->willReturn(['actor_row_id' => 42]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_command_processor', $authority);
    $container->set('current_user', $principal);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    try {
      $source = ['placement_id' => 'room-placement', 'source_room_id' => 'room', 'room_version_id' => 'version'];
      $room = [
        'room_id' => 'room-placement',
        '_layout_data' => [
          'hexes' => [['q' => -3, 'r' => 2, 'h3_index_res14' => '8e754e64b8ae8df']],
          'metadata' => ['campaign_source' => $source],
        ],
        '_contents_data' => [
          '_source' => $source,
          'npcs' => [[
            'instance_id' => 'actor-placement',
            'content_id' => 'keeper',
            'version' => '1.0.0',
            'position' => ['q' => -3, 'r' => 2],
            'orientation' => 3,
            'state_defaults' => ['hp_current' => 12, 'hidden' => FALSE],
            'overrides' => ['hidden' => TRUE],
            'definition_snapshot' => [
              'payload_hash' => 'pinned-hash',
              'payload' => [
                'actor_type' => 'npc', 'display_name' => 'Keeper',
                'state_data' => ['name' => 'Keeper', 'level' => 1, 'hp_current' => 16, 'max_hp' => 16, 'ac' => 12],
              ],
            ],
          ]],
        ],
      ];
      $projection = new CanonicalRoomProjectionService($db);
      $projection->persistProjectedRoom(1, $room, 100);
      $projection->persistProjectedRoom(1, $room, 101);
    }

    finally {
      if ($previous === NULL) {
        \Drupal::unsetContainer();
      }
      else {
        \Drupal::setContainer($previous);
      }
    }
  }

  public function testDistrictActorAnchorsUsePinnedSnapshotsAndScopedH3(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER, uid INTEGER)');
    $db->insert('dc_campaigns')->fields(['id' => 4, 'uid' => 9])->execute();
    $payload = [
      'actor_id' => 'keeper', 'version' => '1.0.0', 'actor_type' => 'npc', 'display_name' => 'Keeper',
      'state_data' => ['name' => 'Keeper', 'level' => 1, 'hp_current' => 12, 'max_hp' => 12, 'ac' => 14],
    ];
    $snapshot = $this->snapshot($payload);
    $snapshot['family'] = $snapshot['placeable']['family'] = 'actor';
    $snapshot['definition_id'] = $snapshot['placeable']['definition_id'] = 'keeper';
    $actor = [
      'instance_id' => 'keeper-placement',
      'definition_ref' => ['family' => 'actor', 'definition_id' => 'keeper', 'version' => '1.0.0'],
      'anchor' => TRUE,
      'anchor_hex' => ['q' => 1, 'r' => 2, 'h3_index_res14' => '8e754e64b8ae8df'],
      'definition_snapshot' => $snapshot,
      'actor_quest_defaults_snapshot' => ['schema_version' => 'actor-quest-defaults-v1', 'actor_id' => 'keeper', 'quests' => []],
    ];
    $authority = $this->createMock(ActorCommandProcessor::class);
    $authority->expects($this->once())->method('createPrepared')
      ->with('actor.campaign.instantiate', $this->callback(function (array $fields): bool {
        $state = json_decode($fields['state_data'], TRUE, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('keeper', $state['content_id']);
        $this->assertSame('keeper-placement', $state['_spawn']['placement_instance_id']);
        $this->assertSame('8e754e64b8ae8df', $fields['position_h3']);
        $this->assertSame('world-a', $fields['position_world_id']);
        $this->assertSame(-1, $fields['position_level_id']);
        $this->assertSame(12, $fields['hp_current']);
        return TRUE;
      }), $this->callback(static fn($principal): bool => (int) $principal->id() === 9), TRUE)
      ->willReturn(['actor_row_id' => 42]);
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_command_processor', $authority);
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    $transaction = $db->startTransaction();
    try {
      $projection = new CanonicalRoomProjectionService($db);
      $district = [
        'district_id' => 'district-a', 'world_id' => 'world-a', 'level_id' => -1,
        'hexes' => [
          ['q' => 1, 'r' => 2, 'h3_index_res14' => '8e754e64b8ae8df', 'objects' => [$actor]],
          ['q' => 2, 'r' => 2, 'h3_index_res14' => '8e754e64b8ae8d7', 'objects' => [array_replace($actor, ['anchor' => FALSE])]],
        ],
      ];
      $projection->instantiateDistrictActors(4, $district);
      $district['hexes'][0]['objects'][0]['anchor'] = FALSE;
      try {
        $projection->instantiateDistrictActors(4, $district);
        $this->fail('Actor footprints require exactly one anchor.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('district_actor_anchor_missing:district-a', $exception->getMessage());
      }
    }
    finally {
      $transaction->rollBack();
      $previous ? \Drupal::setContainer($previous) : \Drupal::unsetContainer();
    }
  }

  public function testActorProjectionLocksCampaignBeforeWritingRoom(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT)');
    $source = ['placement_id' => 'room', 'source_room_id' => 'room', 'room_version_id' => 'version'];
    $runtime = [
      'room_id' => 'room',
      '_layout_data' => ['hexes' => [['q' => 0, 'r' => 0]], 'metadata' => ['campaign_source' => $source]],
      '_contents_data' => ['_source' => $source, 'npcs' => [['content_id' => 'guide']]],
    ];
    try {
      (new CanonicalRoomProjectionService($db))->persistProjectedRoom(1, $runtime);
      $this->fail('Actor projection must lock an existing campaign before touching its room.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('campaign_actor_identity_campaign_missing:1', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->select('dc_campaign_districts', 'r')->countQuery()->execute()->fetchField());
  }

  public function testInvalidPublishedActorPositionRollsBackRoom(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaigns} (id INTEGER PRIMARY KEY)');
    $db->insert('dc_campaigns')->fields(['id' => 1])->execute();
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $db->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $authority = $this->createMock(ActorCommandProcessor::class);
    $authority->expects($this->never())->method('createPrepared');
    $container = new ContainerBuilder();
    $container->set('dungeoncrawler_content.actor_command_processor', $authority);
    $container->set('current_user', $this->createMock(AccountProxyInterface::class));
    $previous = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    \Drupal::setContainer($container);
    try {
      $source = ['placement_id' => 'room-placement', 'source_room_id' => 'room', 'room_version_id' => 'version'];
      (new CanonicalRoomProjectionService($db))->persistProjectedRoom(1, [
        'room_id' => 'room-placement',
        '_layout_data' => ['hexes' => [['q' => 0, 'r' => 0]], 'metadata' => ['campaign_source' => $source]],
        '_contents_data' => ['_source' => $source, 'npcs' => [[
          'instance_id' => 'actor-placement', 'content_id' => 'keeper',
          'position' => ['q' => 1, 'r' => 1],
          'definition_snapshot' => ['payload' => [
            'actor_type' => 'npc', 'display_name' => 'Keeper',
            'state_data' => ['level' => 1, 'hp_current' => 16, 'max_hp' => 16, 'ac' => 12],
          ]],
        ]]],
      ]);
      $this->fail('Invalid actor position must fail.');
    }
    catch (\UnexpectedValueException $e) {
      $this->assertStringContainsString('campaign_room_actor_position_invalid', $e->getMessage());
    }
    finally {
      if ($previous === NULL) {
        \Drupal::unsetContainer();
      }
      else {
        \Drupal::setContainer($previous);
      }
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_districts}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_district_states}')->fetchField());
  }

  /**
   * Runtime state keeps the configured chat limit and numeric types.
   */
  public function testRoomRuntimeStatePreservesChatAndNumericTypes(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_room_runtime_state} (campaign_id INTEGER, room_id TEXT, room_state TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $store = new RoomRuntimeStateStore($db);
    $chat = array_map(static fn(int $i): array => ['message' => (string) $i], range(1, 502));
    $store->syncFromRooms(1, [
      [
        'room_id' => 'room',
        'gameplay_state' => ['ratio' => 1.0, 'count' => 1],
        'chat' => $chat,
      ],
    ]);
    $room = $store->loadRoomStates(1)['room'];
    $this->assertCount(500, $room['chat']);
    $this->assertSame('3', $room['chat'][0]['message']);
    $this->assertSame('502', $room['chat'][499]['message']);
    $this->assertSame(1.0, $room['gameplay_state']['ratio']);
    $this->assertSame(1, $room['gameplay_state']['count']);
  }

  /**
   * Invalid stored room state cannot masquerade as empty state.
   *
   * @dataProvider invalidRoomStates
   */
  public function testRoomRuntimeStateRejectsInvalidStoredData(string $encoded): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_room_runtime_state} (campaign_id INTEGER, room_id TEXT, room_state TEXT)');
    $db->insert('dc_campaign_room_runtime_state')->fields([
      'campaign_id' => 1,
      'room_id' => 'room',
      'room_state' => $encoded,
    ])->execute();
    $this->expectExceptionMessage('room_runtime_state_invalid:1:room');
    (new RoomRuntimeStateStore($db))->loadRoomStates(1);
  }

  /**
   * Invalid room-state encodings.
   */
  public static function invalidRoomStates(): array {
    return [['{'], ['null'], ['"scalar"']];
  }

  /**
   * Corrupt dungeon state is never passed to a mutator.
   *
   * @dataProvider invalidDungeonPayloads
   */
  public function testDungeonStatePersistenceRejectsCorruptStoredPayload(string $stored): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    $db->insert('dc_campaign_maps')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'dungeon_id' => 'dungeon',
      'dungeon_data' => $stored,
    ])->execute();
    $service = new DungeonPayloadStatePersistenceService($db, $this->createMock(RuntimeGraphAssemblerService::class));
    $mutated = FALSE;
    try {
      $service->mutateStateByRowId(1, 1, static function (array $payload) use (&$mutated): array {
        $mutated = TRUE;
        return $payload;
      });
      $this->fail('Invalid stored data must not be overwritten.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('dungeon_payload_state_invalid:1:1', $exception->getMessage());
    }
    $this->assertFalse($mutated);
    $this->assertSame($stored, $db->query('SELECT dungeon_data FROM {dc_campaign_maps}')->fetchField());
  }

  /**
   * Invalid dungeon-state encodings.
   */
  public static function invalidDungeonPayloads(): array {
    return [['{'], ['null'], ['[]'], [" \n []"], ['"scalar"'], ['']];
  }

  /**
   * A whitespace-prefixed empty JSON object is valid stored state.
   */
  public function testDungeonStatePersistenceAcceptsEmptyObject(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    $db->insert('dc_campaign_maps')->fields([
      'id' => 1, 'campaign_id' => 1, 'dungeon_id' => 'dungeon',
      'dungeon_data' => " \n {}",
    ])->execute();
    $service = new DungeonPayloadStatePersistenceService($db, $this->createMock(RuntimeGraphAssemblerService::class));
    $this->assertTrue($service->mutateStateByRowId(1, 1, static function (array $current): array {
      $current['room_ids'] = ['room'];
      $current['flag'] = TRUE;
      return $current;
    }));
    $saved = json_decode($db->query('SELECT dungeon_data FROM {dc_campaign_maps}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertTrue($saved['flag']);
  }

  /**
   * Trusted-copy district payloads use the compiled district as their room.
   */
  public function testDungeonStatePersistenceNormalizesDistrictPayloadMembership(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    $payload = [
      'campaign_id' => 1,
      'dungeon_id' => '8a2a134892cffff:398f70b782e317d95a88b933d02df91649d205d1ccafc8a72d9e6f196b109240',
      'district' => [
        'district_id' => '8a2a134892cffff:398f70b782e317d95a88b933d02df91649d205d1ccafc8a72d9e6f196b109240',
        'hexes' => [['h3_index_res14' => '8e2a134892cba6f']],
      ],
      'game_state' => ['phase' => 'encounter'],
    ];
    $db->insert('dc_campaign_maps')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'dungeon_id' => $payload['dungeon_id'],
      'dungeon_data' => json_encode($payload, JSON_THROW_ON_ERROR),
    ])->execute();
    $service = new DungeonPayloadStatePersistenceService($db, $this->createMock(RuntimeGraphAssemblerService::class));
    $this->assertTrue($service->mutateStateByRowId(1, 1, static function (array $current): array {
      $current['game_state']['encounter_context'] = ['mode' => 'room_scene', 'room_id' => $current['district']['district_id']];
      return $current;
    }));
    $saved = json_decode($db->query('SELECT dungeon_data FROM {dc_campaign_maps}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame([$payload['district']['district_id']], $saved['room_ids']);
    $this->assertSame([], $saved['connection_ids']);
    $this->assertSame($payload['district']['district_id'], $saved['game_state']['encounter_context']['room_id']);
    $this->assertSame($payload['district']['hexes'], $saved['district']['hexes']);
  }

  /**
   * Payloads without rooms or a compiled district still fail the membership contract.
   */
  public function testDungeonStatePersistenceRejectsPayloadWithoutRoomAuthority(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    $db->insert('dc_campaign_maps')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'dungeon_id' => 'dungeon',
      'dungeon_data' => '{}',
    ])->execute();
    $service = new DungeonPayloadStatePersistenceService($db, $this->createMock(RuntimeGraphAssemblerService::class));
    $this->expectExceptionMessage('Dungeon payload state persistence contract violation: room_ids cannot be empty.');
    $service->mutateStateByRowId(1, 1, static fn(array $current): array => $current);
  }

  /**
   * Dungeon state changes retain numeric types in embedded room references.
   */
  public function testDungeonStatePersistencePreservesSnapshotNumberTypes(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    $payload = [
      'room_ids' => ['room'],
      'hex_map' => ['rooms' => [[
        'room_id' => 'room',
        'definition_snapshot' => ['payload' => ['ratio' => 1.0, 'count' => 1]],
      ]]],
    ];
    $db->insert('dc_campaign_maps')->fields([
      'id' => 1, 'campaign_id' => 1, 'dungeon_id' => 'dungeon',
      'dungeon_data' => json_encode($payload, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
    ])->execute();
    $service = new DungeonPayloadStatePersistenceService($db, $this->createMock(RuntimeGraphAssemblerService::class));
    $this->assertTrue($service->mutateStateByRowId(1, 1, static function (array $current): array {
      $current['flag'] = TRUE;
      return $current;
    }));
    $saved = json_decode($db->query('SELECT dungeon_data FROM {dc_campaign_maps}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(1.0, $saved['hex_map']['rooms'][0]['definition_snapshot']['payload']['ratio']);
    $this->assertSame(1, $saved['hex_map']['rooms'][0]['definition_snapshot']['payload']['count']);
    $this->assertTrue($saved['flag']);
  }

  /**
   * Projected room persistence keeps captured numeric types intact.
   */
  public function testProjectedRoomPersistencePreservesSnapshotNumberTypes(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $db->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $source = ['placement_id' => 'placement', 'source_room_id' => 'room', 'room_version_id' => 'version'];
    $snapshot = $this->snapshot(['ratio' => 1.0, 'count' => 1]);
    $inventory = $this->createMock(InventoryManagementService::class);
    $inventory->expects($this->once())->method('initializeRoomItems')
      ->with(1, 'placement', $this->anything(), TRUE);
    $projection = new CanonicalRoomProjectionService($db, NULL, $inventory);
    $projection->persistProjectedRoom(1, [
      'room_id' => 'placement',
      '_layout_data' => ['hexes' => [['q' => 0, 'r' => 0]], 'metadata' => ['campaign_source' => $source]],
      '_contents_data' => [
        '_source' => $source,
        'items' => [['definition_snapshot' => $snapshot]],
      ],
    ], 100);
    $contents = json_decode($db->query('SELECT contents_data FROM {dc_campaign_districts}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $payload = $contents['items'][0]['definition_snapshot']['payload'];
    $this->assertSame(1.0, $payload['ratio']);
    $this->assertSame(1, $payload['count']);
    $this->assertTrue(CanonicalDefinitionService::placementSnapshotMatches(
      $contents['items'][0]['definition_snapshot'], 'item', 'ledger', '1.0.0',
    ));
  }

  public function testRoomItemInitializationFailureRollsBackNewRoom(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, source_room_id TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $db->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER, UNIQUE(campaign_id, room_id))');
    $inventory = $this->createMock(InventoryManagementService::class);
    $inventory->method('initializeRoomItems')->willThrowException(new \RuntimeException('seed failed'));
    $projection = new CanonicalRoomProjectionService($db, NULL, $inventory);
    $source = ['placement_id' => 'placement', 'source_room_id' => 'room', 'room_version_id' => 'version'];
    try {
      $projection->persistProjectedRoom(1, [
        'room_id' => 'placement',
        '_layout_data' => ['hexes' => [['q' => 0, 'r' => 0]], 'metadata' => ['campaign_source' => $source]],
        '_contents_data' => ['_source' => $source, 'items' => [['content_id' => 'item']]],
      ]);
      $this->fail('A failed item initialization must roll back room creation.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('seed failed', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_districts}')->fetchField());
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_district_states}')->fetchField());
  }

  public function testPublishedBuildingReachesRuntimeMovementAndVisualState(): void {
    $payload = ['category' => 'building', 'movable' => FALSE, 'movement' => ['blocks_movement' => TRUE]];
    $snapshot = $this->snapshot($payload);
    $snapshot['family'] = $snapshot['placeable']['family'] = 'obstacle';
    $snapshot['definition_id'] = $snapshot['placeable']['definition_id'] = 'building';
    $entity = $this->entity($snapshot);
    $entity['definition_ref'] = ['family' => 'obstacle', 'definition_id' => 'building', 'version' => '1.0.0'];
    $entity['facing'] = 1;
    $entity['footprint'] = [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]];
    $projection = new CanonicalRoomProjectionService();
    $contents = (new \ReflectionMethod($projection, 'buildCampaignRoomContents'))->invoke(
      $projection,
      ['placements' => [$entity]],
      ['placement_id' => 'placement-1', 'room_id' => 'street'],
      ['version_id' => 'version-1', 'version' => '1.0.0'],
      'published_room',
    );
    $hexes = [
      ['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor'],
      ['q' => 0, 'r' => 1, 'terrain_type' => 'stone_floor'],
      ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor'],
    ];
    $assembler = new RuntimeGraphAssemblerService($this->createMock(Connection::class), $this->createMock(GraphVersionService::class));
    $room = (new \ReflectionMethod($assembler, 'buildRoomPayload'))->invoke($assembler, [
      'room_id' => 'street',
      'layout_data' => json_encode(['hexes' => $hexes], JSON_THROW_ON_ERROR),
      'contents_data' => json_encode($contents, JSON_THROW_ON_ERROR),
    ]);
    $dungeon = ['active_room_id' => 'street', 'rooms' => ['street' => $room]];
    $movement = new MovementResolverService(new HexUtilityService());
    $this->assertFalse($movement->isPassable(['q' => 0, 'r' => 1], $dungeon));
    $this->assertTrue($movement->isPassable(['q' => 1, 'r' => 0], $dungeon));
    $visual = (new MapVisualStateProjector())->project($dungeon);
    $this->assertSame([TRUE, TRUE, FALSE], array_column($visual['topology']['rooms']['street']['hexes'], 'building_footprint'));
  }

  public function testProjectsItemMetadataFromEmbeddedHistoricalSnapshot(): void {
    $payload = [
      'item_id' => 'ledger',
      'name' => 'Original Ledger',
      'item_type' => 'quest_item',
      'description' => 'The ledger exactly as published.',
      'quest_association' => ' old-quest ',
    ];
    $entity = $this->entity($this->snapshot($payload));
    $entity['footprint'] = [['q' => 0, 'r' => 0], ['q' => 1, 'r' => 0]];
    $projection = new CanonicalRoomProjectionService();
    $method = new \ReflectionMethod($projection, 'buildCampaignRoomContents');

    $contents = $method->invoke(
      $projection,
      ['placements' => [$entity]],
      ['placement_id' => 'placement-1', 'room_id' => 'archive'],
      ['version_id' => 'version-1', 'version' => '1.0.0'],
      'published_room',
    );

    $this->assertSame('Original Ledger', $contents['items'][0]['name']);
    $this->assertSame('The ledger exactly as published.', $contents['items'][0]['description']);
    $this->assertSame('old-quest', $contents['items'][0]['quest_association']);
    $this->assertSame('published_room', $contents['_source']['kind']);
    $this->assertSame($entity['definition_snapshot'], $contents['items'][0]['definition_snapshot']);
    $this->assertSame($entity['footprint'], $contents['items'][0]['footprint']);
  }

  public function testLegacyPlacementWithoutExactSnapshotHardFails(): void {
    $projection = new CanonicalRoomProjectionService();
    $method = new \ReflectionMethod($projection, 'buildCampaignRoomContents');

    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('published_room_definition_snapshot_unavailable');

    $method->invoke(
      $projection,
      ['placements' => [$this->entity(NULL)]],
      ['placement_id' => 'placement-1', 'room_id' => 'legacy_archive'],
      ['version_id' => 'legacy-version', 'version' => '1.0.0'],
      'published_room',
    );
  }

  public function testInvalidItemQuestAssociationFailsInsteadOfBecomingAHint(): void {
    $this->expectExceptionMessage('room_item_quest_association_invalid');
    CanonicalRoomProjectionService::describeItemQuestAssociation(['quest_association' => ['quest']]);
  }

  private function entity(?array $snapshot): array {
    $entity = [
      'instance_id' => '22222222-2222-4222-8222-222222222222',
      'definition_ref' => [
        'family' => 'item',
        'definition_id' => 'ledger',
        'version' => '1.0.0',
      ],
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'facing' => 0,
      'elevation_ft' => 0,
      'state_defaults' => [],
      'overrides' => [],
    ];
    if ($snapshot !== NULL) {
      $entity['definition_snapshot'] = $snapshot;
    }
    return $entity;
  }

  private function snapshot(array $payload): array {
    return [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item',
      'definition_id' => 'ledger',
      'definition_version' => '1.0.0',
      'payload' => $payload,
      'placeable' => [
        'schema_version' => 'placeable-object-v1',
        'family' => 'item',
        'definition_id' => 'ledger',
        'definition_version' => '1.0.0',
      ],
      'payload_hash' => hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
    ];
  }

}
