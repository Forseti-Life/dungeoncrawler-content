<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ActorPerceptionRepository;
use Drupal\dungeoncrawler_content\Service\RoomChatService;
use Drupal\dungeoncrawler_content\Service\SensoryPerceptionService;
use Drupal\dungeoncrawler_content\Service\ChatChannelManager;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group room_chat
 */
class RoomChatSensoryScopeTest extends UnitTestCase {

  public function testPlayerMessageIsStampedWithAudienceBeforePersistence(): void {
    [$service] = $this->service();
    $channel_manager = $this->createMock(ChatChannelManager::class);
    $channel_manager->method('parseChannelKey')->with('room')->willReturn([
      'type' => 'room',
      'target' => NULL,
      'spell_key' => NULL,
    ]);
    (new \ReflectionProperty(RoomChatService::class, 'channelManager'))
      ->setValue($service, $channel_manager);
    $dungeon = [
      'rooms' => [[
        'room_id' => 'room-1',
        'hexes' => [
          ['q' => 0, 'r' => 0],
          ['q' => 1, 'r' => 0],
          ['q' => 3, 'r' => 0],
        ],
        'obstacles' => [],
      ]],
      'entities' => [
        $this->actor('pc-1', 42, 0),
        $this->actor('npc-near', 0, 1),
        $this->actor('npc-far', 0, 3),
      ],
    ];

    $message = (new \ReflectionMethod(
      $service,
      'decorateMessageWithSensoryScope'
    ))->invoke($service, [
      'type' => 'player',
      'channel' => 'room',
      'character_id' => 42,
      'message' => 'Hello nearby.',
    ], $dungeon, 'room-1');

    $this->assertContains(
      'npc-near',
      $message['sensory_scope']['audience_actor_ids']
    );
    $this->assertNotContains(
      'npc-far',
      $message['sensory_scope']['audience_actor_ids']
    );
  }

  public function testHistoryAndPromptDungeonUsePersistedSensoryAudience(): void {
    [$service, $sensory] = $this->service();
    $actor = $this->actor('pc-1', 42, 0);
    $near = $this->actor('npc-near', 0, 1);
    $hidden = $this->actor('npc-hidden', 0, 1);
    $hidden['state']['hidden'] = TRUE;
    $dungeon = [
      'rooms' => [[
        'room_id' => 'room-1',
        'hexes' => [
          ['q' => 0, 'r' => 0],
          ['q' => 1, 'r' => 0],
        ],
        'obstacles' => [],
        'chat' => [],
      ]],
      'entities' => [$actor, $near, $hidden],
    ];
    $audible = $sensory->captureRoomChatScope(
      'pc-1',
      $actor,
      $dungeon['rooms'][0],
      $dungeon['entities']
    );
    $private = $sensory->captureRoomChatScope(
      'npc-hidden',
      $hidden,
      $dungeon['rooms'][0],
      $dungeon['entities'],
      [
        'delivery' => 'direct',
        'direct_actor_refs' => ['npc-hidden'],
      ]
    );
    $dungeon['rooms'][0]['chat'] = [
      ['message' => 'heard', 'sensory_scope' => $audible],
      ['message' => 'secret', 'sensory_scope' => $private],
    ];

    $history = (new \ReflectionMethod(
      $service,
      'filterRoomChatForObserver'
    ))->invoke($service, $dungeon['rooms'][0]['chat'], $dungeon, 42);
    $this->assertSame(['heard'], array_column($history, 'message'));

    $scoped = (new \ReflectionMethod(
      $service,
      'scopeRoomDungeonForObserver'
    ))->invoke($service, $dungeon, 'room-1', 42);
    $this->assertSame(
      ['npc-near', 'pc-1'],
      $this->sortedEntityRefs($scoped['entities'])
    );
    $this->assertSame(
      ['heard'],
      array_column($scoped['rooms'][0]['chat'], 'message')
    );
  }

  public function testUnscopedPlayerVisibleMessageHardFails(): void {
    [$service] = $this->service();
    $dungeon = [
      'rooms' => [[
        'room_id' => 'room-1',
        'hexes' => [['q' => 0, 'r' => 0]],
        'obstacles' => [],
        'chat' => [['message' => 'legacy', 'type' => 'player']],
      ]],
      'entities' => [$this->actor('pc-1', 42, 0)],
    ];

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('room_chat_sensory_scope_missing');
    (new \ReflectionMethod(
      $service,
      'filterRoomChatForObserver'
    ))->invoke($service, $dungeon['rooms'][0]['chat'], $dungeon, 42);
  }

  public function testRuntimeActorsComeFromCampaignAuthorityWhenMapOmitsThem(): void {
    [$service] = $this->service();
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, name TEXT, type TEXT, role TEXT, instance_id TEXT, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, state_data TEXT, is_active INTEGER)');
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER, cell_role TEXT)');
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 7,
      'dungeon_id' => 'district-1',
      'world_id' => 'world-a',
      'level_id' => 0,
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district-1',
      'room_id' => 'room-1',
      'h3_index' => '8e754e64b8ae8df',
      'h3_resolution' => 14,
      'source_q' => 2,
      'source_r' => 1,
      'cell_role' => 'room_hex',
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 42,
      'campaign_id' => 7,
      'name' => 'Player',
      'type' => 'pc',
      'role' => 'player',
      'instance_id' => 'pc-42',
      'position_h3' => '8e754e64b8ae8df',
      'position_world_id' => 'world-a',
      'position_level_id' => 0,
      'state_data' => '{}',
      'is_active' => 1,
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 43,
      'campaign_id' => 7,
      'name' => 'Unpositioned',
      'type' => 'npc',
      'role' => 'npc',
      'instance_id' => 'npc-unpositioned',
      'position_h3' => '',
      'position_world_id' => 'world-a',
      'position_level_id' => 0,
      'state_data' => '{}',
      'is_active' => 1,
    ])->execute();
    (new \ReflectionProperty(RoomChatService::class, 'database'))
      ->setValue($service, $database);

    $entities = (new \ReflectionMethod(
      $service,
      'roomChatRuntimeEntities'
    ))->invoke($service, [
      'campaign_id' => 7,
      'rooms' => [['room_id' => 'room-1']],
      'entities' => [],
    ]);

    $this->assertSame('pc-42', $entities[0]['entity_instance_id']);
    $this->assertCount(1, $entities);
    $this->assertSame(42, $entities[0]['state']['metadata']['character_id']);
    $this->assertSame(
      ['q' => 2, 'r' => 1],
      $entities[0]['placement']['hex']
    );
  }

  public function testNormalizedMessagesUseSameStoredAudienceContract(): void {
    [$service] = $this->service();
    $messages = [
      [
        'id' => 1,
        'metadata' => [
          'sensory_scope' => [
            'schema_version' => 'room-chat-sensory-scope-v1',
            'delivery' => 'physical',
            'audience_actor_ids' => ['pc-a'],
            'audience_character_ids' => [42],
          ],
        ],
      ],
      [
        'id' => 2,
        'metadata' => [
          'sensory_scope' => [
            'schema_version' => 'room-chat-sensory-scope-v1',
            'delivery' => 'physical',
            'audience_actor_ids' => ['pc-b'],
            'audience_character_ids' => [43],
          ],
        ],
      ],
    ];

    $filtered = $service->filterNormalizedChatMessagesForCharacter(
      $messages,
      42
    );

    $this->assertSame([1], array_column($filtered, 'id'));
  }

  public function testHiddenRoomItemsAreRemovedFromPromptDungeon(): void {
    [$service] = $this->service();
    $actor = $this->actor('pc-1', 42, 0);
    $dungeon = [
      'rooms' => [[
        'room_id' => 'room-1',
        'hexes' => [
          ['q' => 0, 'r' => 0],
          ['q' => 1, 'r' => 0],
        ],
        'obstacles' => [],
        'items' => [
          [
            'content_id' => 'visible-item',
            'position' => ['q' => 1, 'r' => 0],
          ],
          [
            'content_id' => 'hidden-item',
            'position' => ['q' => 1, 'r' => 0],
            'state_defaults' => ['hidden' => TRUE],
          ],
        ],
        'chat' => [],
      ]],
      'entities' => [$actor],
    ];

    $scoped = (new \ReflectionMethod(
      $service,
      'scopeRoomDungeonForObserver'
    ))->invoke($service, $dungeon, 'room-1', 42);

    $this->assertSame(
      ['visible-item'],
      array_column($scoped['rooms'][0]['items'], 'content_id')
    );
  }

  public function testInvisibleNpcCannotSpeakFromDirectAddressUntilRevealed(): void {
    [$service] = $this->service();
    $message = [
      'sensory_scope' => [
        'schema_version' => 'room-chat-sensory-scope-v1',
        'delivery' => 'physical',
        'audience_actor_ids' => ['vex'],
      ],
    ];
    $npc = [
      'entity_ref' => 'vex',
      'entity' => [
        'state' => [
          'conditions' => [[
            'name' => 'Invisible',
            'condition_type' => 'invisible',
          ]],
        ],
      ],
    ];

    $scope = new \ReflectionMethod(
      $service,
      'scopeRoomNpcsByMessage'
    );
    $this->assertSame([], $scope->invoke($service, [$npc], $message));

    $npc['entity']['state']['conditions'] = [];
    $this->assertSame(
      [$npc],
      $scope->invoke($service, [$npc], $message)
    );
  }

  public function testPerceptionRoomDeliveryGateBoundsChatByLevelRangeAndWalls(): void {
    [$service, $sensory] = $this->service();
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->schema()->createTable('dc_campaign_characters', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'campaign_id' => ['type' => 'int', 'not null' => TRUE],
        'is_active' => ['type' => 'int', 'not null' => TRUE, 'default' => 1],
        'instance_id' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'type' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'role' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'name' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
        'state_data' => ['type' => 'text', 'not null' => FALSE],
        'position_world_id' => ['type' => 'varchar', 'length' => 128, 'not null' => FALSE],
        'position_level_id' => ['type' => 'int', 'not null' => FALSE],
        'position_h3' => ['type' => 'varchar', 'length' => 64, 'not null' => FALSE],
        'source_character_id' => ['type' => 'int', 'not null' => FALSE],
      ],
    ]);
    $database->schema()->createTable('dc_actor_perception_areas', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'campaign_id' => ['type' => 'int', 'not null' => TRUE],
        'perception_area_id' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
        'actor_ref' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'campaign_character_id' => ['type' => 'int', 'not null' => FALSE],
        'actor_type' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'h3_index' => ['type' => 'varchar', 'length' => 64, 'not null' => FALSE],
        'world_id' => ['type' => 'varchar', 'length' => 128, 'not null' => FALSE],
        'level_id' => ['type' => 'int', 'not null' => FALSE],
        'origin_q' => ['type' => 'int', 'not null' => FALSE],
        'origin_r' => ['type' => 'int', 'not null' => FALSE],
        'district_id' => ['type' => 'varchar', 'length' => 255, 'not null' => FALSE],
        'district_name' => ['type' => 'varchar', 'length' => 255, 'not null' => FALSE],
        'district_description' => ['type' => 'text', 'not null' => FALSE],
        'hex_keys' => ['type' => 'text', 'not null' => FALSE],
        'sensed_actors' => ['type' => 'text', 'not null' => FALSE],
        'sensed_objects' => ['type' => 'text', 'not null' => FALSE],
        'perception_narrative' => ['type' => 'text', 'not null' => FALSE],
        'sensory_config' => ['type' => 'text', 'not null' => FALSE],
        'state_data' => ['type' => 'text', 'not null' => FALSE],
        'revision' => ['type' => 'int', 'not null' => TRUE, 'default' => 1],
      ],
    ]);
    $database->insert('dc_campaign_characters')->fields([
      'id' => 10,
      'campaign_id' => 7,
      'is_active' => 1,
      'instance_id' => 'pc-10',
      'type' => 'pc',
      'role' => 'player',
      'name' => 'Burasco',
      'state_data' => '{}',
      'position_h3' => 'h3-recipient',
    ])->execute();
    $database->insert('dc_campaign_characters')->fields([
      'id' => 20,
      'campaign_id' => 7,
      'is_active' => 1,
      'instance_id' => 'npc-20',
      'type' => 'npc',
      'role' => 'npc',
      'name' => 'Kobold',
      'state_data' => '{}',
      'position_h3' => '',
    ])->execute();
    $database->insert('dc_actor_perception_areas')->fields([
      'campaign_id' => 7,
      'perception_area_id' => 'apa:7:pc-10',
      'actor_ref' => 'pc-10',
      'campaign_character_id' => 10,
      'actor_type' => 'pc',
      'h3_index' => 'h3-recipient',
      'world_id' => 'Forseti',
      'level_id' => 0,
      'origin_q' => 0,
      'origin_r' => 0,
      'district_id' => 'district-a',
      'district_name' => 'Rocks',
      'hex_keys' => json_encode(['0:0']),
      'sensed_actors' => '[]',
      'sensed_objects' => '[]',
      'sensory_config' => '{}',
      'state_data' => json_encode(['hearing_hex_keys' => ['0:0']]),
      'revision' => 1,
    ])->execute();

    (new \ReflectionProperty(RoomChatService::class, 'actorPerception'))
      ->setValue($service, new ActorPerceptionRepository($database, $sensory));

    $message = [
      'sensory_scope' => [
        'schema_version' => 'room-chat-sensory-scope-v1',
        'delivery' => 'physical',
        'speaker_ref' => 'npc-20',
        'speech_range_ft' => 25,
        'origin_hex' => ['q' => 20, 'r' => 0],
        'origin_world_id' => 'Forseti',
        'origin_level_id' => 0,
        'origin_district_id' => 'district-a',
        'location_scope_id' => 'district-a',
        'audience_actor_ids' => [],
        'audience_character_ids' => [],
      ],
    ];
    $reaches = new \ReflectionMethod($service, 'roomChatMessageReachesActor');

    // Out of range and outside sight (blocked wall) is dropped.
    $this->assertFalse($reaches->invoke($service, $message, [], 'pc-10', 7, 10));

    // Within hearing range on the same level is delivered.
    $message['sensory_scope']['origin_hex']['q'] = 1;
    $database->update('dc_actor_perception_areas')
      ->fields(['state_data' => json_encode(['hearing_hex_keys' => ['0:0', '1:0']])])
      ->condition('actor_ref', 'pc-10')
      ->execute();
    $this->assertTrue($reaches->invoke($service, $message, [], 'pc-10', 7, 10));

    // Same coordinate on another level is never delivered.
    $database->update('dc_actor_perception_areas')
      ->fields(['level_id' => -1])
      ->condition('actor_ref', 'pc-10')
      ->execute();
    $this->assertFalse($reaches->invoke($service, $message, [], 'pc-10', 7, 10));
  }

  public function testDecorateAudienceIncludesOnlyActorsWhosePerceptionAdmitsMessage(): void {
    [$service, $sensory] = $this->service();
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->schema()->createTable('dc_campaign_characters', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'campaign_id' => ['type' => 'int', 'not null' => TRUE],
        'is_active' => ['type' => 'int', 'not null' => TRUE, 'default' => 1],
        'instance_id' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'type' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'role' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'name' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
        'state_data' => ['type' => 'text', 'not null' => FALSE],
        'position_world_id' => ['type' => 'varchar', 'length' => 128, 'not null' => FALSE],
        'position_level_id' => ['type' => 'int', 'not null' => FALSE],
        'position_h3' => ['type' => 'varchar', 'length' => 64, 'not null' => FALSE],
        'source_character_id' => ['type' => 'int', 'not null' => FALSE],
      ],
    ]);
    $database->schema()->createTable('dc_actor_perception_areas', [
      'fields' => [
        'id' => ['type' => 'serial', 'not null' => TRUE],
        'campaign_id' => ['type' => 'int', 'not null' => TRUE],
        'perception_area_id' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
        'actor_ref' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE],
        'campaign_character_id' => ['type' => 'int', 'not null' => FALSE],
        'actor_type' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE],
        'h3_index' => ['type' => 'varchar', 'length' => 64, 'not null' => FALSE],
        'world_id' => ['type' => 'varchar', 'length' => 128, 'not null' => FALSE],
        'level_id' => ['type' => 'int', 'not null' => FALSE],
        'origin_q' => ['type' => 'int', 'not null' => FALSE],
        'origin_r' => ['type' => 'int', 'not null' => FALSE],
        'district_id' => ['type' => 'varchar', 'length' => 255, 'not null' => FALSE],
        'district_name' => ['type' => 'varchar', 'length' => 255, 'not null' => FALSE],
        'district_description' => ['type' => 'text', 'not null' => FALSE],
        'hex_keys' => ['type' => 'text', 'not null' => FALSE],
        'sensed_actors' => ['type' => 'text', 'not null' => FALSE],
        'sensed_objects' => ['type' => 'text', 'not null' => FALSE],
        'perception_narrative' => ['type' => 'text', 'not null' => FALSE],
        'sensory_config' => ['type' => 'text', 'not null' => FALSE],
        'state_data' => ['type' => 'text', 'not null' => FALSE],
        'revision' => ['type' => 'int', 'not null' => TRUE, 'default' => 1],
      ],
    ]);
    foreach ([
      [10, 'pc-10', 0],
      [11, 'pc-11', -1],
    ] as [$id, $ref, $level]) {
      $database->insert('dc_campaign_characters')->fields([
        'id' => $id,
        'campaign_id' => 7,
        'is_active' => 1,
        'instance_id' => $ref,
        'type' => 'pc',
        'role' => 'player',
        'name' => 'PC ' . $id,
        'state_data' => '{}',
        'position_world_id' => 'Forseti',
        'position_level_id' => $level,
        'position_h3' => 'h3-' . $id,
      ])->execute();
      $database->insert('dc_actor_perception_areas')->fields([
        'campaign_id' => 7,
        'perception_area_id' => 'apa:7:' . $ref,
        'actor_ref' => $ref,
        'campaign_character_id' => $id,
        'actor_type' => 'pc',
        'h3_index' => 'h3-' . $id,
        'world_id' => 'Forseti',
        'level_id' => $level,
        'origin_q' => 0,
        'origin_r' => 0,
        'district_id' => 'district-a',
        'district_name' => 'Rocks',
        'hex_keys' => json_encode(['0:0', '1:0']),
        'sensed_actors' => '[]',
        'sensed_objects' => '[]',
        'sensory_config' => '{}',
        'state_data' => json_encode(['hearing_hex_keys' => ['0:0', '1:0']]),
        'revision' => 1,
      ])->execute();
    }
    $database->insert('dc_campaign_characters')->fields([
      'id' => 20,
      'campaign_id' => 7,
      'is_active' => 1,
      'instance_id' => 'npc-20',
      'type' => 'npc',
      'role' => 'npc',
      'name' => 'Kobold',
      'state_data' => '{}',
      'position_h3' => '',
    ])->execute();
    (new \ReflectionProperty(RoomChatService::class, 'actorPerception'))
      ->setValue($service, new ActorPerceptionRepository($database, $sensory));

    $decorate = new \ReflectionMethod($service, 'decoratePerceptionRoomAudience');
    $message = [
      'sensory_scope' => [
        'schema_version' => 'room-chat-sensory-scope-v1',
        'delivery' => 'physical',
        'speaker_ref' => 'npc-20',
        'speech_range_ft' => 25,
        'origin_hex' => ['q' => 1, 'r' => 0],
        'origin_world_id' => 'Forseti',
        'origin_level_id' => 0,
        'origin_district_id' => 'district-a',
        'location_scope_id' => 'district-a',
        'audience_actor_ids' => [],
        'audience_character_ids' => [],
      ],
    ];
    $decorated = $decorate->invoke($service, $message, 7);
    $audience = $decorated['sensory_scope']['audience_actor_ids'];
    $this->assertContains('pc-10', $audience);
    $this->assertContains('npc-20', $audience);
    $this->assertNotContains('pc-11', $audience);
  }

  private function service(): array {
    $service = (new \ReflectionClass(RoomChatService::class))
      ->newInstanceWithoutConstructor();
    $sensory = new SensoryPerceptionService();
    (new \ReflectionProperty(RoomChatService::class, 'sensoryPerception'))
      ->setValue($service, $sensory);
    return [$service, $sensory];
  }

  private function actor(string $ref, int $character_id, int $q): array {
    $actor = [
      'entity_instance_id' => $ref,
      'entity_type' => $character_id > 0 ? 'pc' : 'npc',
      'placement' => [
        'room_id' => 'room-1',
        'hex' => ['q' => $q, 'r' => 0],
      ],
      'state' => [
        'metadata' => [],
      ],
    ];
    if ($character_id > 0) {
      $actor['state']['metadata']['character_id'] = $character_id;
    }
    return $actor;
  }

  private function sortedEntityRefs(array $entities): array {
    $refs = array_map(
      static fn(array $entity): string =>
        (string) ($entity['entity_instance_id'] ?? ''),
      $entities
    );
    sort($refs);
    return $refs;
  }

}
