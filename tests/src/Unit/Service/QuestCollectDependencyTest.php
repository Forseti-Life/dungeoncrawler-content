<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\dungeoncrawler_content\Service\InventoryManagementService;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * Covers Q10 collectible identity, spawn, shared supply, and exact completion.
 *
 * @group dungeoncrawler_content
 */
final class QuestCollectDependencyTest extends UnitTestCase {

  /**
   * Creates an isolated tracker and in-memory storage.
   */
  private function fixture(?InventoryManagementService $inventory = NULL): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, uuid TEXT, instance_id TEXT, source_character_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_content_id TEXT, source_version TEXT, created INTEGER, updated INTEGER, UNIQUE (campaign_id, content_type, content_id))');
    $db->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER, UNIQUE (campaign_id, item_instance_id))');
    $db->query('CREATE TABLE {dc_campaign_log} (campaign_id INTEGER, log_type TEXT, message TEXT, context TEXT, encounter_instance_id TEXT, room_id TEXT, created INTEGER)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'uuid' => '11111111-1111-1111-1111-111111111111',
      'instance_id' => 'actor',
      'source_character_id' => 10,
      'state_data' => '{}',
    ])->execute();
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    $service = new class($db, $time, $this->createMock(LoggerChannelInterface::class), $inventory) extends QuestTrackerService {

      /**
       * Saved objective states captured by the fixture.
       */
      public array $saved = [];

      /**
       * Configured progress record.
       */
      public ?array $progress = NULL;

      /**
       * Configured quest record.
       */
      public ?array $quest = NULL;

      /**
       * Fixture constructor.
       */
      public function __construct(Connection $database, TimeInterface $time, LoggerChannelInterface $logger, ?InventoryManagementService $inventory) {
        $this->database = $database;
        $this->time = $time;
        $this->logger = $logger;
        $this->inventoryManagementService = $inventory;
      }

      /**
       * Exposes materialization to tests.
       */
      public function materializeForTest(int $campaign_id, array $quest): void {
        $this->materializeCollectQuestItemsForActivePhase($campaign_id, $quest);
      }

      /**
       * Exposes inventory transfer to tests.
       */
      public function transferForTest(int $campaign_id, array $quest, array $states, string $objective_id, int $character_id): void {
        $this->transferTurnInCollectiblesForCompletedObjective($campaign_id, $quest, $states, $objective_id, $character_id);
      }

      /**
       * {@inheritdoc}
       */
      protected function resolveTurnInTargetCharacterId(int $campaign_id, array $quest, array $completed_objective): ?int {
        return 2;
      }

      /**
       * {@inheritdoc}
       */
      protected function loadCampaignQuest(int $campaign_id, string $quest_id): ?array {
        return $this->quest;
      }

      /**
       * {@inheritdoc}
       */
      protected function loadProgress(int $campaign_id, string $quest_id, ?int $character_id): ?array {
        return $this->progress;
      }

      /**
       * {@inheritdoc}
       */
      protected function loadProgressByScope(int $campaign_id, string $quest_id, ?int $character_id, ?int $party_id): ?array {
        return $this->progress;
      }

      protected ?\Drupal\dungeoncrawler_content\Service\ObjectiveTypeService $objectiveTypeService = NULL;

      public function primeForTest(\Drupal\dungeoncrawler_content\Service\ObjectiveTypeService $objectiveTypeService, ?\Drupal\dungeoncrawler_content\Service\InventoryManagementService $inventory = NULL): void {
        $this->objectiveTypeService = $objectiveTypeService;
        $this->inventoryManagementService = $inventory;
      }

      /**
       * {@inheritdoc}
       */
      protected function saveProgressRecord(int $campaign_id, string $quest_id, ?int $character_id, ?int $party_id, array $objective_states, int $current_phase): void {
        $this->saved = $objective_states;
      }

      /**
       * {@inheritdoc}
       */
      protected function logQuestEvent(int $campaign_id, string $quest_id, string $event_type, array $event_data, ?string $narrative_text = NULL, ?int $character_id = NULL): void {
      }

      /**
       * {@inheritdoc}
       */
      protected function postQuestObjectiveCompletionNarratorNote(int $campaign_id, array $quest, string $objective_id, ?int $character_id, string $next_step = ''): string {
        return '';
      }

      /**
       * {@inheritdoc}
       */
      public function completeQuest(int $campaign_id, string $quest_id, ?int $character_id = NULL, string $outcome = 'success'): array {
        return [];
      }

      /**
       * {@inheritdoc}
       */
      protected function hasPhase(array $objective_states, int $phase): bool {
        return FALSE;
      }

    };
    $service->primeForTest(ObjectiveTypeTestFactory::service(), $inventory);
    return [$service, $db];
  }

  /**
   * Builds a quest fixture around one phase of objectives.
   */
  private function quest(array $objectives, ?array $goal = NULL): array {
    $quest = [
      'quest_id' => 'quest',
      'quest_name' => 'Quest',
      'source_template_id' => 'quest',
      'generated_objectives' => json_encode([['phase' => 1, 'objectives' => $objectives]]),
    ];
    if ($goal !== NULL) {
      $quest['quest_data'] = json_encode(['goal' => $goal]);
    }
    return $quest;
  }

  /**
   * Fetches all item instance rows.
   */
  private function rows(Connection $db): array {
    return $db->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Seven interchangeable rocks share one catalog id and materialize once.
   */
  public function testSevenInterchangeableRocks(): void {
    [$service, $db] = $this->fixture();
    $quest = $this->quest([[
      'objective_id' => 'rocks',
      'type' => 'collect',
      'item' => 'rock',
      'target_count' => 7,
      'location_id' => 'room',
    ]]);
    $service->materializeForTest(1, $quest);
    $service->materializeForTest(1, $quest);
    $rows = $this->rows($db);
    $this->assertCount(7, $rows);
    $this->assertCount(1, array_unique(array_column($rows, 'item_id')));
    foreach ($rows as $row) {
      $state = json_decode($row['state_data'], TRUE);
      $this->assertSame('rock', $state['collectible_identity']);
      $this->assertSame('rock', $state['_spawn']['identity']);
      $this->assertFalse($state['_spawn']['shared']);
    }
    $this->assertCount(7, array_unique(array_column($rows, 'item_instance_id')));
  }

  /**
   * Seven distinctly identified rocks get distinct catalog ids and identities.
   */
  public function testSevenDistinctRocks(): void {
    [$service, $db] = $this->fixture();
    $items = [];
    foreach (['granite', 'basalt', 'marble', 'slate', 'quartz', 'shale', 'obsidian'] as $name) {
      $items[] = ['item' => 'rock', 'name' => $name, 'quantity' => 1];
    }
    $quest = $this->quest([[
      'objective_id' => 'rocks',
      'type' => 'collect',
      'item' => 'rock',
      'identity' => 'distinct',
      'items' => $items,
      'location_id' => 'room',
    ]]);
    $service->materializeForTest(1, $quest);
    $service->materializeForTest(1, $quest);
    $rows = $this->rows($db);
    $this->assertCount(7, $rows);
    $this->assertCount(7, array_unique(array_column($rows, 'item_id')));
    $identities = [];
    foreach ($rows as $row) {
      $state = json_decode($row['state_data'], TRUE);
      $identities[] = $state['collectible_identity'];
    }
    sort($identities);
    $this->assertSame(['basalt', 'granite', 'marble', 'obsidian', 'quartz', 'shale', 'slate'], $identities);
  }

  /**
   * Mixed declaration materializes both distinct and interchangeable quantities.
   */
  public function testMixedCollectDeclaration(): void {
    [$service, $db] = $this->fixture();
    $quest = $this->quest([[
      'objective_id' => 'mixed',
      'type' => 'collect',
      'identity' => 'mixed',
      'location_id' => 'room',
      'items' => [
        ['item' => 'named-token', 'quantity' => 1],
        ['item' => 'pebbles', 'quantity' => 2],
      ],
    ]]);
    $service->materializeForTest(1, $quest);
    $rows = $this->rows($db);
    $this->assertCount(3, $rows);
    $by_identity = [];
    foreach ($rows as $row) {
      $state = json_decode($row['state_data'], TRUE);
      $by_identity[$state['collectible_identity']][] = $row;
    }
    $this->assertCount(1, $by_identity['named_token']);
    $this->assertCount(2, $by_identity['pebbles']);
    $this->assertSame($by_identity['pebbles'][0]['item_id'], $by_identity['pebbles'][1]['item_id']);
  }

  /**
   * Unrevealed hidden route collectibles are not materialized until revealed.
   */
  public function testHiddenRouteGating(): void {
    [$service, $db] = $this->fixture();
    $objective = [
      'objective_id' => 'secret_rocks',
      'type' => 'collect',
      'item' => 'rock',
      'target_count' => 2,
      'location_id' => 'room',
      'approach_id' => 'secret',
    ];
    $hidden_goal = [
      'approaches' => [['approach_id' => 'secret', 'visibility' => 'discoverable', 'objective_ids' => ['secret_rocks']]],
      'revealed' => [],
      'resolved' => NULL,
    ];
    $service->materializeForTest(1, $this->quest([$objective], $hidden_goal));
    $this->assertCount(0, $this->rows($db));

    $revealed_goal = $hidden_goal;
    $revealed_goal['revealed'] = ['secret'];
    $service->materializeForTest(1, $this->quest([$objective], $revealed_goal));
    $this->assertCount(2, $this->rows($db));
  }

  /**
   * Nested collect nodes under interact objectives materialize.
   */
  public function testNestedCollectNodeMaterializes(): void {
    [$service, $db] = $this->fixture();
    $quest = $this->quest([[
      'objective_id' => 'parent',
      'type' => 'interact',
      'location_id' => 'room',
      'children' => [[
        'objective_id' => 'nested_collect',
        'type' => 'collect',
        'item' => 'shard',
        'target_count' => 2,
      ]],
    ]]);
    $service->materializeForTest(1, $quest);
    $this->assertCount(2, $this->rows($db));
  }

  /**
   * Shared supply objectives pool spawned items; independent objectives seed each.
   */
  public function testSharedSupplyDoesNotDuplicateSpawn(): void {
    [$service, $db] = $this->fixture();
    $shared = $this->quest([
      ['objective_id' => 'a', 'type' => 'collect', 'item' => 'rock', 'target_count' => 2, 'shares_supply' => TRUE, 'location_id' => 'room'],
      ['objective_id' => 'b', 'type' => 'collect', 'item' => 'rock', 'target_count' => 2, 'shares_supply' => TRUE, 'location_id' => 'room'],
    ]);
    $service->materializeForTest(1, $shared);
    $this->assertCount(2, $this->rows($db));

    [$service2, $db2] = $this->fixture();
    $independent = $this->quest([
      ['objective_id' => 'a', 'type' => 'collect', 'item' => 'rock', 'target_count' => 2, 'location_id' => 'room'],
      ['objective_id' => 'b', 'type' => 'collect', 'item' => 'rock', 'target_count' => 2, 'location_id' => 'room'],
    ]);
    $service2->materializeForTest(1, $independent);
    $this->assertCount(4, $this->rows($db2));
  }

  /**
   * Distinct exact completion requires carried identities to match declarations.
   */
  public function testExactCompletionRequiresMatchingIdentities(): void {
    [$service, $db] = $this->fixture();
    $quest = $this->quest([[
      'objective_id' => 'rocks',
      'type' => 'collect',
      'identity' => 'distinct',
      'items' => [['item' => 'granite'], ['item' => 'basalt']],
      'target_count' => 2,
      'location_id' => 'room',
    ], [
      'objective_id' => 'other',
      'type' => 'interact',
    ]]);
    $service->quest = $quest;
    $states = [['phase' => 1, 'objectives' => json_decode($quest['generated_objectives'], TRUE)[0]['objectives']]];
    $service->progress = ['current_phase' => 1, 'character_id' => 1, 'objective_states' => json_encode($states)];
    $this->insertCarried($db, 'c1', 'quest_item_1_quest_rocks_01', 'ignored-id', 'granite', 'collectible_identity');
    $this->insertCarried($db, 'c2', 'quest_item_1_quest_rocks_02', 'ignored-id', 'granite', 'collectible_identity');

    $result = $service->updateObjectiveProgress(1, 'quest', 'rocks', 2, 1);
    $this->assertFalse($result['success']);
    $this->assertSame('quest_collect_requirements_incomplete:rocks', $result['error']);

    $db->update('dc_campaign_item_instances')->fields([
      'state_data' => json_encode(['collectible_identity' => 'basalt', 'quest_association' => 'quest', 'objective_id' => 'rocks']),
    ])->condition('item_instance_id', 'c2')->execute();
    $result = $service->updateObjectiveProgress(1, 'quest', 'rocks', 2, 1);
    $this->assertTrue($result['success']);
    $this->assertTrue($result['objective_completed']);
  }

  /**
   * Reconcile only credits matching requirement identities.
   */
  public function testReconcileCountsIdentityMatchesOnly(): void {
    [$service, $db] = $this->fixture();
    $objective = [
      'objective_id' => 'rocks',
      'type' => 'collect',
      'identity' => 'distinct',
      'items' => [['item' => 'granite'], ['item' => 'basalt']],
      'target_count' => 2,
      'location_id' => 'room',
    ];
    $quest = $this->quest([$objective, ['objective_id' => 'other', 'type' => 'interact']]);
    $service->quest = $quest;
    $service->progress = [
      'current_phase' => 1,
      'character_id' => 1,
      'objective_states' => json_encode([['phase' => 1, 'objectives' => [$objective, ['objective_id' => 'other', 'type' => 'interact']]]]),
    ];
    $this->insertCarried($db, 'c1', 'quest_item_1_quest_rocks_01', 'granite-id', 'granite', 'collectible_identity');
    $this->insertCarried($db, 'c2', 'quest_item_1_quest_rocks_02', 'granite-id', 'granite', 'collectible_identity');
    $service->reconcileCarriedCollectObjectivesForCharacter(1, $quest, 1);
    // Only one granite is credited; basalt is missing.
    $this->assertSame([], $service->saved);

    $this->insertCarried($db, 'c3', 'quest_item_1_quest_rocks_03', 'basalt-id', 'basalt', 'collectible_identity');
    $service->reconcileCarriedCollectObjectivesForCharacter(1, $quest, 1);
    $this->assertNotEmpty($service->saved);
    $updated = $service->saved[0]['objectives'][0];
    $this->assertSame(2, (int) $updated['current']);
    $this->assertTrue(!empty($updated['completed']));
  }

  /**
   * Interchangeable turn-in transfers only the required count, not extras.
   */
  public function testTurnInTransfersRequiredQuantityOnly(): void {
    $calls = [];
    $inventory = $this->createMock(InventoryManagementService::class);
    $inventory->method('removeItemFromInventory')->willReturnCallback(function (...$args) use (&$calls) {
      $calls[] = ['remove', $args];
      return [];
    });
    $inventory->method('addItemToInventory')->willReturnCallback(function (...$args) use (&$calls) {
      $calls[] = ['add', $args];
      return [];
    });
    [$service, $db] = $this->fixture($inventory);
    $collect = [
      'objective_id' => 'collect',
      'type' => 'collect',
      'item' => 'rock',
      'target_count' => 2,
      'location_id' => 'room',
      'status' => 'completed',
    ];
    $interact = [
      'objective_id' => 'handoff',
      'type' => 'interact',
      'depends_on' => ['collect'],
      'status' => 'completed',
    ];
    $quest = ['quest_id' => 'quest', 'source_template_id' => 'quest'];
    for ($i = 1; $i <= 3; $i++) {
      $db->insert('dc_campaign_item_instances')->fields([
        'campaign_id' => 1,
        'item_instance_id' => 'c' . $i,
        'item_id' => 'canonical-rock',
        'location_type' => 'carried',
        'location_ref' => '1',
        'quantity' => 1,
        'state_data' => json_encode([
          'id' => 'canonical-rock',
          'name' => 'rock',
          'type' => 'quest_collectible_item',
          'tags' => ['collectible', 'quest_item'],
          'quest_association' => 'quest',
          'objective_id' => 'collect',
          'collectible_identity' => 'rock',
        ]),
        'created' => 1,
        'updated' => 1,
      ])->execute();
    }
    $service->transferForTest(1, $quest, [['phase' => 1, 'objectives' => [$collect, $interact]]], 'handoff', 1);
    $removes = array_values(array_filter($calls, static fn($call) => $call[0] === 'remove'));
    $this->assertCount(2, $removes);
    $this->assertSame(2, array_sum(array_map(static fn($call) => (int) $call[1][3], $removes)));
  }

  /**
   * Inserts one carried quest row.
   */
  private function insertCarried(Connection $db, string $instance_id, string $item_id, string $state_item_id, string $identity, string $key): void {
    $db->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 1,
      'item_instance_id' => $instance_id,
      'item_id' => $item_id,
      'location_type' => 'carried',
      'location_ref' => '1',
      'quantity' => 1,
      'state_data' => json_encode([
        'id' => $state_item_id,
        'name' => $identity,
        'quest_association' => 'quest',
        'objective_id' => 'rocks',
        $key => $identity,
      ]),
      'created' => 1,
      'updated' => 1,
    ])->execute();
  }

}
