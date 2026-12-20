<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Tests\dungeoncrawler_content\Support\ObjectiveTypeTestFactory;
use Drupal\Core\Database\Connection;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalQuestTemplateService;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\dungeoncrawler_content\Service\H3ProjectionQueueService;
use Drupal\dungeoncrawler_content\Service\NavigationRuntimeService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ObjectiveTypeService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\QuestGoalContract;
use Drupal\dungeoncrawler_content\Service\QuestValidatorService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineActorSourceBindingStorage;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Covers canonical quest contract normalization.
 *
 * @group dungeoncrawler_content
 * @group quest
 */
class QuestGeneratorServiceTest extends UnitTestCase {

  private QuestGeneratorService $service;

  public function testObjectiveActorReferencesSurviveGenerationAndNormalization(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $this->createMock(StateValidationService::class),
      ObjectiveTypeTestFactory::service(),
    ) extends QuestGeneratorService {
      public function generateAndNormalize(array $objective): array {
        return $this->normalizeQuestObjective($this->generateObjectiveNode($objective, ['contact' => 'guide'], []));
      }
    };
    $objective = $service->generateAndNormalize([
      'objective_id' => 'meet-guide',
      'type' => 'interact',
      'target' => 'A display name',
      'entity_ref' => '{contact}',
      'npc_ref' => 'old-guide',
      'children' => [[
        'objective_id' => 'ask-guide',
        'type' => 'interact',
        'target' => 'A display name',
        'entity_ref' => '{contact}',
      ]],
    ]);
    $this->assertSame('guide', $objective['entity_ref']);
    $this->assertSame('old-guide', $objective['npc_ref']);
    $this->assertSame('guide', $objective['children'][0]['entity_ref']);
  }

  /**
   * Destination writes roll back when H3 readiness cannot be established.
   */
  public function testDestinationMaterializationIsAtomicWithH3Readiness(): void {
    foreach (['ready', 'missing_mapping', 'missing_dungeon', 'missing_room', 'missing_target_row'] as $scenario) {
      $fails = $scenario !== 'ready';
      $options = ['database' => ':memory:'];
      $db = new SqliteConnection(SqliteConnection::open($options), $options);
      $db->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT, source_room_id TEXT, name TEXT, description TEXT, environment_tags TEXT, layout_data TEXT, contents_data TEXT, updated INTEGER)');
      $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT)');
      $db->query('CREATE TABLE {dc_campaign_district_states} (campaign_id INTEGER, room_id TEXT, is_cleared INTEGER, fog_state TEXT, last_visited INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, room_id))');
      $db->query('CREATE TABLE {dc_campaign_maps} (id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
      $db->insert('dungeoncrawler_content_rooms')->fields([
        'room_id' => 'destination', 'source_room_id' => 'destination', 'name' => 'Destination',
        'description' => '', 'environment_tags' => '[]', 'layout_data' => '{}', 'contents_data' => '{}', 'updated' => 1,
      ])->execute();
      if ($scenario !== 'missing_dungeon') {
        $db->insert('dc_campaign_maps')->fields([
          'campaign_id' => 1, 'dungeon_id' => 'map', 'dungeon_data' => '{"rooms":[]}', 'updated' => 1,
        ])->execute();
      }
      $navigation = $this->createMock(NavigationRuntimeService::class);
      $navigation->method('materializeCanonicalRoomForCampaign')
        ->willReturnCallback(static function (int $campaign, array &$dungeon, string $room_id) use ($db, $scenario): bool {
          $db->insert('dc_campaign_districts')->fields(['campaign_id' => $campaign, 'room_id' => $room_id])->execute();
          $dungeon['rooms'][] = ['room_id' => $room_id];
          return $scenario !== 'missing_room';
        });
      $queue = $this->createMock(H3ProjectionQueueService::class);
      if (in_array($scenario, ['missing_dungeon', 'missing_room', 'missing_target_row'], TRUE)) {
        $queue->expects($this->never())->method('provisionLaunchSliceNow');
      }
      else {
        $provision = $queue->expects($this->once())->method('provisionLaunchSliceNow')
          ->with(1, 'map', ['destination']);
        if ($scenario === 'missing_mapping') {
          $provision->willThrowException(new \RuntimeException('missing target-dungeon mapping'));
        }
        else {
          $provision->willReturn(['ready' => TRUE]);
        }
      }
      $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
      $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
      $service = new QuestGeneratorService(
        $db, $logger_factory, $this->createMock(NumberGenerationService::class),
        $this->createMock(StateValidationService::class), NULL, NULL, NULL, $navigation,
      );
      $previous_container = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
      $container = new ContainerBuilder();
      $clock = $this->createMock(TimeInterface::class);
      $clock->method('getRequestTime')->willReturn(100);
      $container->set('datetime.time', $clock);
      $container->set('dungeoncrawler_content.h3_projection_queue', $queue);
      \Drupal::setContainer($container);
      $dungeon = $scenario === 'missing_dungeon' ? ['rooms' => []] : ['dungeon_id' => 'map', 'rooms' => []];
      $context = match ($scenario) {
        'missing_dungeon' => [],
        'missing_target_row' => ['map_id' => 'ghost'],
        default => ['map_id' => 'map'],
      };
      try {
        $method = new \ReflectionMethod($service, 'materializeCanonicalDestinationRoomsForObjectives');
        try {
          $method->invokeArgs($service, [1, $context, &$dungeon, [['destination' => 'destination']]]);
          if ($fails) {
            $this->fail('Missing target dungeon or H3 mappings must fail materialization.');
          }
        }
        catch (\RuntimeException $exception) {
          if (!$fails) {
            throw $exception;
          }
          $expected = match ($scenario) {
            'missing_mapping' => 'missing target-dungeon mapping',
            'missing_dungeon' => 'Quest destination materialization cannot persist campaign 1 rooms without a target dungeon.',
            'missing_room' => 'Quest destination materialization failed for campaign 1 room destination.',
            'missing_target_row' => 'Quest destination materialization could not update campaign 1 dungeon ghost.',
          };
          $this->assertSame($expected, $exception->getMessage());
        }
        $this->assertCount($fails ? 0 : 1, $db->select('dc_campaign_districts')->fields('dc_campaign_districts')->execute()->fetchAll());
        $this->assertCount($fails ? 0 : 1, $db->select('dc_campaign_district_states')->fields('dc_campaign_district_states')->execute()->fetchAll());
        $stored = $db->select('dc_campaign_maps', 'd')->fields('d', ['dungeon_data'])->execute()->fetchField();
        if ($scenario !== 'missing_dungeon') {
          $this->assertCount($fails ? 0 : 1, json_decode($stored, TRUE)['rooms']);
        }
        $this->assertCount($fails ? 0 : 1, $dungeon['rooms']);
      }
      finally {
        if ($previous_container !== NULL) {
          \Drupal::setContainer($previous_container);
        }
        else {
          \Drupal::unsetContainer();
        }
      }
    }
  }

  protected function setUp(): void {
    parent::setUp();

    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);
    $quest_templates = $this->createMock(CanonicalQuestTemplateService::class);
    $quest_templates->method('requireCanonicalQuestTemplateRow')->willReturn(['objectives_schema' => '[]']);

    $this->service = new QuestGeneratorService(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation,
      ObjectiveTypeTestFactory::service(),
      NULL, NULL, NULL, NULL, NULL, $quest_templates,
    );
  }

  public function testOptionalTemplateRewardsProduceCompleteQuestRewardContract(): void {
    $scale = new \ReflectionMethod($this->service, 'scaleRewards');

    $this->assertSame(
      ['xp' => 100, 'gold' => 0, 'items' => []],
      $scale->invoke($this->service, ['xp' => ['base' => 100, 'per_level' => 0]], 1, 'moderate')
    );
    $this->assertSame(
      ['xp' => 0, 'gold' => 0, 'items' => []],
      $scale->invoke($this->service, [], 1, 'moderate')
    );
  }

  public function testStorylineQuestLootSourceCapturesRuntimeEntriesAndRejectsTampering(): void {
    [$service, $db] = $this->storylineLootFixture();
    $first = $service->describeStorylineQuestLootTableSource('treasure');
    $db->update('dungeoncrawler_content_loot_tables')->fields([
      'entries' => '[{"item_id":"other","weight":1}]',
    ])->condition('table_id', 'treasure')->execute();
    $second = $service->describeStorylineQuestLootTableSource('treasure');
    $this->assertNotSame($first['snapshot_hash'], $second['snapshot_hash']);
    $this->assertSame([['item_id' => 'key', 'weight' => 2]], QuestGeneratorService::requireStorylineQuestLootTableSourcePin('treasure', $first));
    $first['snapshot']['entries'][0]['item_id'] = 'tampered';
    $this->expectExceptionMessage('storyline_quest_loot_source_pin_integrity_invalid:treasure');
    QuestGeneratorService::requireStorylineQuestLootTableSourcePin('treasure', $first);
  }

  public function testStorylineQuestLootSourceRejectsEntriesWithoutItemIdentity(): void {
    [$service, $db] = $this->storylineLootFixture();
    $db->update('dungeoncrawler_content_loot_tables')->fields([
      'entries' => '[{"weight":1}]',
    ])->condition('table_id', 'treasure')->execute();
    $this->expectExceptionMessage('storyline_quest_loot_table_entry_invalid:treasure:0');
    $service->describeStorylineQuestLootTableSource('treasure');
  }

  public function testQuestLootLookupRejectsCaseMismatchAndAmbiguity(): void {
    [$service, $db] = $this->storylineLootFixture();
    try {
      $service->describeStorylineQuestLootTableSource('Treasure');
      $this->fail('A differently spelled table identity must not be captured.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_loot_table_identity_invalid:Treasure', $exception->getMessage());
    }
    $db->insert('dungeoncrawler_content_loot_tables')->fields([
      'table_id' => 'Treasure', 'entries' => '[{"item_id":"other"}]',
    ])->execute();
    $this->expectExceptionMessage('storyline_quest_loot_table_identity_invalid:treasure');
    (new \ReflectionMethod($service, 'loadQuestRewardLootTableEntries'))->invoke($service, 'treasure');
  }

  public function testQuestRewardGenerationUsesExactlyIdentifiedLootTable(): void {
    [$service] = $this->storylineLootFixture();
    $rewards = (new \ReflectionMethod($service, 'buildScaledRewardItems'))
      ->invoke($service, ['loot_table' => 'treasure']);
    $this->assertSame([['item_id' => 'key', 'quantity' => 1]], $rewards);
  }

  /**
   * Pinned reward generation must not read the changed current loot table.
   */
  public function testQuestRewardScalingUsesCapturedLootSource(): void {
    [$service, $db] = $this->storylineLootFixture();
    $pin = $service->describeStorylineQuestLootTableSource('treasure');
    $db->delete('dungeoncrawler_content_loot_tables')->condition('table_id', 'treasure')->execute();
    $scale = new \ReflectionMethod($service, 'scaleRewards');

    $rewards = $scale->invoke($service, ['items' => ['loot_table' => 'treasure']], 1, 'moderate', ['treasure' => $pin]);
    $this->assertSame([['item_id' => 'key', 'quantity' => 1]], $rewards['items']);
    $this->expectExceptionMessage('storyline_quest_loot_source_pin_missing:treasure');
    $scale->invoke($service, ['items' => ['loot_table' => 'treasure']], 1, 'moderate', []);
  }

  /**
   * Pinned reward generation rejects changed source contents.
   */
  public function testQuestRewardScalingRejectsTamperedLootSource(): void {
    [$service] = $this->storylineLootFixture();
    $pin = $service->describeStorylineQuestLootTableSource('treasure');
    $pin['snapshot']['entries'][0]['item_id'] = 'changed';
    $this->expectExceptionMessage('storyline_quest_loot_source_pin_integrity_invalid:treasure');
    (new \ReflectionMethod($service, 'scaleRewards'))
      ->invoke($service, ['items' => ['loot_table' => 'treasure']], 1, 'moderate', ['treasure' => $pin]);
  }

  /**
   * Generation uses captured quest and loot rows rather than current rows.
   */
  public function testQuestGenerationUsesCapturedSources(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER, family TEXT, definition_id TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, objectives_schema TEXT, rewards_schema TEXT, prerequisites TEXT, story_impact TEXT, gm_notes TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_loot_tables} (table_id TEXT, entries TEXT)');
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER, uuid TEXT, campaign_id INTEGER, instance_id TEXT, source_character_id INTEGER, state_data TEXT, level INTEGER, character_data TEXT)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 264,
      'uuid' => '12345678-1234-1234-1234-123456789abc',
      'campaign_id' => 1,
      'instance_id' => 'npc_giver',
      'source_character_id' => 42,
      'state_data' => '{"content_id":"other"}',
    ])->execute();
    $giver_snapshot = [
      'schema_version' => 'storyline-actor-source-v1',
      'actor_id' => 'giver',
      'source' => ['id' => 42, 'state_data' => '{}'],
    ];
    $giver_pin = [
      'snapshot' => $giver_snapshot,
      'snapshot_hash' => hash('sha256', json_encode($giver_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
    $transaction = $db->startTransaction();
    (new StorylineActorSourceBindingStorage($db))->record(264, 1, 'npc_giver', 'giver', 42, $giver_pin['snapshot_hash']);
    unset($transaction);
    $db->insert('dc_canonical_quests')->fields([
      'template_id' => 'quest',
      'version' => '1.0.0',
      'name' => 'Original quest',
      'description' => 'Original description',
      'quest_type' => 'story',
      'objectives_schema' => '[]',
      'rewards_schema' => '{"items":{"loot_table":"treasure"}}',
      'prerequisites' => '{"level_min":2}',
      'story_impact' => '{}',
    ])->execute();
    $db->insert('dungeoncrawler_content_loot_tables')->fields([
      'table_id' => 'treasure',
      'entries' => '[{"item_id":"key","weight":1}]',
    ])->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $authority = new CanonicalQuestTemplateService($db);
    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateNpcQuestGiverPolicies')->willReturn(['valid' => TRUE, 'errors' => []]);
    $service = new QuestGeneratorService(
      $db,
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation,
      ObjectiveTypeTestFactory::service(),
      NULL, NULL, NULL, NULL, NULL, $authority,
    );
    $quest_pin = $authority->describeStorylineQuestSource('quest', '1.0.0');
    $loot_pin = $service->describeStorylineQuestLootTableSource('treasure');
    $db->update('dc_canonical_quests')->fields(['name' => 'Visit {room_name}'])->execute();
    $room_quest_pin = $authority->describeStorylineQuestSource('quest', '1.0.0');
    $db->update('dc_canonical_quests')->fields(['name' => 'Collect {item_name}'])->execute();
    $item_quest_pin = $authority->describeStorylineQuestSource('quest', '1.0.0');
    $item_payload = ['item_id' => 'key', 'name' => 'Old Key'];
    $item_snapshot = [
      'schema_version' => 'placeable-object-snapshot-v1',
      'family' => 'item',
      'definition_id' => 'key',
      'definition_version' => '1.0.0',
      'payload' => $item_payload,
      'placeable' => [
        'schema_version' => 'placeable-object-v1',
        'family' => 'item',
        'definition_id' => 'key',
        'definition_version' => '1.0.0',
      ],
      'payload_hash' => hash('sha256', json_encode($item_payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
    ];
    $room_payload = json_encode([
      'room_id' => 'room',
      'name' => 'Frozen Room',
      'placements' => [
        [
          'instance_id' => 'key-instance',
          'definition_ref' => ['family' => 'item', 'definition_id' => 'key', 'version' => '1.0.0'],
          'definition_snapshot' => $item_snapshot,
        ],
      ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $room_source = [
      'runtime_room_id' => 'placed-room',
      'room_id' => 'room',
      'version_id' => 'room-version',
      'published_at' => 1,
      'room_payload' => $room_payload,
      'payload_hash' => hash('sha256', $room_payload),
    ];
    $policy_snapshot = [
      'schema_version' => 'storyline-quest-giver-policy-source-v1',
      'registry' => [
        'schema_version' => 'npc-quest-giver-policies-v1',
        'policies' => [
          [
            'policy_id' => 'giver-policy',
            'giver_ids' => ['giver'],
            'allowed_quest_template_ids' => ['quest'],
            'allowed_storyline_template_ids' => [],
            'notes' => '',
          ],
        ],
      ],
    ];
    $policy_pin = [
      'snapshot' => $policy_snapshot,
      'snapshot_hash' => hash('sha256', json_encode($policy_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
    $db->delete('dc_canonical_quests')->execute();
    $db->delete('dungeoncrawler_content_loot_tables')->execute();

    $previous_container = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(100);
    $container->set('datetime.time', $clock);
    \Drupal::setContainer($container);
    try {
      $generated = $service->generateQuestFromTemplate('quest', 1, [], $quest_pin, ['treasure' => $loot_pin]);
      $this->assertSame('Original quest', $generated['quest_name']);
      $this->assertSame('1.0.0', $generated['template_version']);
      $objective_pin = $quest_pin;
      $objective_pin['snapshot']['source']['objectives_schema'] = '[{"phase":1,"objectives":[{"objective_id":"reach","type":"explore","description":"Find the room.","location":"room","completion_criteria":{"kind":"flag"}}]}]';
      $objective_pin['snapshot_hash'] = hash('sha256', json_encode($objective_pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
      try {
        $service->generateQuestFromTemplate('quest', 1, [], $objective_pin, ['treasure' => $loot_pin]);
        $this->fail('Pinned objectives must not use mutable destination composition.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_objective_composition_not_ready:quest', $exception->getMessage());
      }
      try {
        $service->generateQuestFromTemplate('quest', 1, ['storyline_id' => 'story'], $quest_pin, ['treasure' => $loot_pin]);
        $this->fail('Pinned storyline goals must not use mutable campaign storyline data.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_goal_composition_not_ready:quest', $exception->getMessage());
      }
      $story_definition = [
        'template_id' => 'story',
        'questline' => [
          'quest_nodes' => [
            [
              'quest_id' => 'quest',
              'goal' => ['goal_text' => 'Find a peaceful solution.', 'open_resolution' => TRUE, 'weight' => 1.0],
            ],
          ],
        ],
      ];
      $goal_source = [
        'definition' => $story_definition,
        'goal_pin' => QuestGoalContract::describeStorylineGoalSource($story_definition, 'quest', $quest_pin),
      ];
      $story_context = ['storyline_id' => 'runtime-story', 'storyline_template_id' => 'story'];
      $with_goal = $service->generateQuestFromTemplate('quest', 1, $story_context, $quest_pin, ['treasure' => $loot_pin], NULL, NULL, NULL, $goal_source);
      $this->assertSame('Find a peaceful solution.', json_decode($with_goal['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR)['goal']['goal_text']);
      $this->assertSame(1.0, json_decode($with_goal['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR)['goal']['weight']);
      $service->assertPinnedInitialQuestGoal(
        'quest', $quest_pin, $with_goal,
        QuestGoalContract::requireStorylineGoalSource($story_definition, 'quest', $quest_pin, $goal_source['goal_pin']),
      );
      $invalid_reward_pin = $quest_pin;
      $invalid_reward_pin['snapshot']['source']['story_impact'] = json_encode([
        'goal' => [
          'goal_text' => 'Resolve the situation.',
          'approaches' => [
            [
              'approach_id' => 'negotiate',
              'label' => 'Negotiate',
              'visibility' => 'known',
              'outcome_label' => 'Resolved',
              'objective_ids' => [],
              'rewards' => ['gold' => 0, 'items' => []],
            ],
          ],
        ],
      ], JSON_THROW_ON_ERROR);
      $invalid_reward_pin['snapshot_hash'] = hash('sha256', json_encode(
        $invalid_reward_pin['snapshot'],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
      ));
      try {
        $service->generateQuestFromTemplate('quest', 1, [], $invalid_reward_pin, ['treasure' => $loot_pin]);
        $this->fail('Quest generation must reject invalid approach rewards.');
      }
      catch (\DomainException $exception) {
        $this->assertStringContainsString('goal.approaches[0].rewards', $exception->getMessage());
        $this->assertStringContainsString('missing required key "xp"', $exception->getMessage());
      }
      $changed_goal = $goal_source;
      $changed_goal['definition']['questline']['quest_nodes'][0]['goal']['goal_text'] = 'Changed.';
      try {
        $service->generateQuestFromTemplate('quest', 1, $story_context, $quest_pin, ['treasure' => $loot_pin], NULL, NULL, NULL, $changed_goal);
        $this->fail('A goal must match its captured storyline definition.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_goal_source_mismatch:quest', $exception->getMessage());
      }
      try {
        $service->generateQuestFromTemplate('quest', 1, ['storyline_id' => 'runtime-story', 'storyline_template_id' => 'other'], $quest_pin, ['treasure' => $loot_pin], NULL, NULL, NULL, $goal_source);
        $this->fail('A different storyline template cannot supply the goal.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_goal_source_identity_invalid:quest', $exception->getMessage());
      }
      $story_quest_pin = $quest_pin;
      $story_quest_pin['snapshot']['source']['story_impact'] = '{"storyline_id":"story"}';
      $story_quest_pin['snapshot_hash'] = hash('sha256', json_encode($story_quest_pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
      try {
        $service->generateQuestFromTemplate('quest', 1, [], $story_quest_pin, ['treasure' => $loot_pin]);
        $this->fail('A storyline declared by a captured quest also requires pinned goal composition.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_goal_composition_not_ready:quest', $exception->getMessage());
      }
      $rewards = json_decode($generated['generated_rewards'], TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertSame([['item_id' => 'key', 'quantity' => 1]], $rewards['items']);
      $summary = $service->buildQuestSummaryEntry($generated, 'player', $quest_pin);
      $this->assertSame('Original quest', $summary['quest_name']);
      $this->assertSame($rewards, $summary['generated_rewards']);
      $from_giver = $service->generateQuestFromTemplate('quest', 1, ['giver_npc_id' => '264'], $quest_pin, ['treasure' => $loot_pin], $policy_pin, NULL, $giver_pin);
      $this->assertSame('Original quest', $from_giver['quest_name']);
      try {
        $service->generateQuestFromTemplate('quest', 1, ['giver_npc_id' => 'giver'], $quest_pin, ['treasure' => $loot_pin]);
        $this->fail('A pinned quest with a giver requires a captured policy.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_giver_policy_source_missing:quest', $exception->getMessage());
      }
      try {
        $service->generateQuestFromTemplate('quest', 1, ['giver_npc_id' => '264'], $quest_pin, ['treasure' => $loot_pin], $policy_pin);
        $this->fail('A pinned quest giver requires an actor source.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_giver_source_missing:quest', $exception->getMessage());
      }
      $changed_giver = $giver_pin;
      $changed_giver['snapshot']['actor_id'] = 'other';
      try {
        $service->generateQuestFromTemplate('quest', 1, ['giver_npc_id' => '264'], $quest_pin, ['treasure' => $loot_pin], $policy_pin, NULL, $changed_giver);
        $this->fail('A changed captured actor must fail.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertStringContainsString('storyline_actor_source_pin_', $exception->getMessage());
      }
      try {
        $service->generateQuestFromTemplate('quest', 2, ['giver_npc_id' => '264'], $quest_pin, ['treasure' => $loot_pin], $policy_pin, NULL, $giver_pin);
        $this->fail('A giver from another campaign must fail.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_giver_binding_invalid:quest', $exception->getMessage());
      }
      $different_source = $giver_pin;
      $different_source['snapshot']['source']['state_data'] = '{"changed":true}';
      $different_source['snapshot_hash'] = hash('sha256', json_encode($different_source['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
      foreach ([
        ['264', $different_source],
        ['999', $giver_pin],
        ['giver', $giver_pin],
      ] as [$giver_reference, $actor_pin]) {
        try {
          $service->generateQuestFromTemplate('quest', 1, ['giver_npc_id' => $giver_reference], $quest_pin, ['treasure' => $loot_pin], $policy_pin, NULL, $actor_pin);
          $this->fail('A giver without the matching runtime binding must fail.');
        }
        catch (\UnexpectedValueException $exception) {
          $this->assertSame('storyline_quest_giver_binding_invalid:quest', $exception->getMessage());
        }
      }
      $db->insert('dc_campaign_characters')->fields([
        'id' => 265,
        'uuid' => '87654321-4321-4321-4321-cba987654321',
        'campaign_id' => 1,
        'instance_id' => 'npc_impostor',
        'source_character_id' => 43,
        'state_data' => '{"content_id":"giver"}',
      ])->execute();
      $impostor_pin = $giver_pin;
      $impostor_pin['snapshot']['actor_id'] = 'impostor';
      $impostor_pin['snapshot']['source']['id'] = 43;
      $impostor_pin['snapshot_hash'] = hash('sha256', json_encode($impostor_pin['snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
      $transaction = $db->startTransaction();
      (new StorylineActorSourceBindingStorage($db))->record(265, 1, 'npc_impostor', 'impostor', 43, $impostor_pin['snapshot_hash']);
      unset($transaction);
      try {
        $service->generateQuestFromTemplate('quest', 1, ['giver_npc_id' => '265'], $quest_pin, ['treasure' => $loot_pin], $policy_pin, NULL, $impostor_pin);
        $this->fail('Mutable campaign state must not impersonate a permitted giver.');
      }
      catch (RuntimeGenerationException $exception) {
        $this->assertSame('runtime_selection_failed', $exception->getMessage());
      }
      try {
        $service->generateQuestFromTemplate('quest', 1, ['location' => 'room'], $quest_pin, ['treasure' => $loot_pin]);
        $this->fail('Pinned generation must not read mutable room hints.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_room_source_incomplete:quest', $exception->getMessage());
      }
      $from_room = $service->generateQuestFromTemplate('quest', 1, ['location' => 'placed-room'], $room_quest_pin, ['treasure' => $loot_pin], NULL, $room_source);
      $this->assertSame('Visit Frozen Room', $from_room['quest_name']);
      $associated_room = json_decode($room_payload, TRUE, 512, JSON_THROW_ON_ERROR);
      $associated_item = &$associated_room['placements'][0]['definition_snapshot'];
      $associated_item['payload']['quest_association'] = 'quest';
      $associated_item['payload_hash'] = hash('sha256', json_encode($associated_item['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
      unset($associated_item);
      $associated_source = $room_source;
      $associated_source['room_payload'] = json_encode($associated_room, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      $associated_source['payload_hash'] = hash('sha256', $associated_source['room_payload']);
      $from_item = $service->generateQuestFromTemplate('quest', 1, ['location' => 'placed-room'], $item_quest_pin, ['treasure' => $loot_pin], NULL, $associated_source);
      $this->assertSame('Collect Old Key', $from_item['quest_name']);
      $wrong_room = $room_source;
      $wrong_room['runtime_room_id'] = 'another-room';
      try {
        $service->generateQuestFromTemplate('quest', 1, ['location' => 'placed-room'], $room_quest_pin, ['treasure' => $loot_pin], NULL, $wrong_room);
        $this->fail('A different runtime room cannot supply hints.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_room_source_identity_invalid:quest', $exception->getMessage());
      }
      $bad_room = $room_source;
      $bad_room['room_payload'] = str_replace('Frozen Room', 'Changed Room', $bad_room['room_payload']);
      try {
        $service->generateQuestFromTemplate('quest', 1, ['location' => 'placed-room'], $room_quest_pin, ['treasure' => $loot_pin], NULL, $bad_room);
        $this->fail('A modified room source must fail.');
      }
      catch (\RuntimeException $exception) {
        $this->assertSame('published_room_payload_integrity_invalid:room-version', $exception->getMessage());
      }
      $legacy_room = json_decode($room_payload, TRUE, 512, JSON_THROW_ON_ERROR);
      $legacy_room['placements'][] = ['definition_ref' => ['family' => 'actor']];
      $legacy_source = $room_source;
      $legacy_source['room_payload'] = json_encode($legacy_room, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      $legacy_source['payload_hash'] = hash('sha256', $legacy_source['room_payload']);
      try {
        $service->generateQuestFromTemplate('quest', 1, ['location' => 'placed-room'], $room_quest_pin, ['treasure' => $loot_pin], NULL, $legacy_source);
        $this->fail('Legacy actor defaults are not frozen.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_room_actor_defaults_unresolved:room-version', $exception->getMessage());
      }
      $tampered_policy = $policy_pin;
      $tampered_policy['snapshot']['registry']['policies'][0]['giver_ids'] = ['different'];
      try {
        $service->generateQuestFromTemplate('quest', 1, ['giver_npc_id' => 'giver'], $quest_pin, ['treasure' => $loot_pin], $tampered_policy);
        $this->fail('A changed captured policy must fail.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_giver_policy_source_integrity_invalid', $exception->getMessage());
      }
      $db->query('CREATE TABLE {dc_campaign_quests} (campaign_id INTEGER, quest_id TEXT, source_template_id TEXT, template_version TEXT)');
      $db->insert('dc_campaign_quests')->fields([
        'campaign_id' => 1,
        'quest_id' => $generated['quest_id'],
        'source_template_id' => $generated['source_template_id'],
        'template_version' => $generated['template_version'],
      ])->execute();
      $db->insert('dc_campaign_characters')->fields([
        'id' => 1,
        'campaign_id' => 1,
        'instance_id' => 'hero',
        'level' => 1,
        'character_data' => '{}',
      ])->execute();
      $validator = new QuestValidatorService($db, $logger_factory, $authority);
      $this->assertSame(
        ['valid' => FALSE, 'missing' => ['Level 2+ required']],
        $validator->validatePrerequisites(1, $generated['quest_id'], 1, $quest_pin),
      );
      try {
        $service->generateQuestFromTemplate('quest', 1, [], $quest_pin, []);
        $this->fail('A missing captured loot source must fail.');
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_loot_source_pin_missing:treasure', $exception->getMessage());
      }
      try {
        $service->generateQuestFromTemplate('quest', 1, [], $quest_pin);
        $this->fail('A quest source without explicit loot sources must fail.');
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertSame('storyline_quest_generation_sources_incomplete:quest', $exception->getMessage());
      }
      $quest_pin['snapshot']['source']['name'] = 'Tampered';
      $this->expectExceptionMessage('storyline_quest_source_pin_integrity_invalid:quest');
      $service->generateQuestFromTemplate('quest', 1, [], $quest_pin, ['treasure' => $loot_pin]);
    }
    finally {
      if ($previous_container !== NULL) {
        \Drupal::setContainer($previous_container);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  public function testQuestSummarySelectsTheCampaignQuestVersion(): void {
    [$service, $db] = $this->questTemplateFixture();
    $quest = [
      'quest_id' => 'instance',
      'source_template_id' => 'quest',
      'template_version' => '2.0.0',
      'generated_objectives' => [['phase' => 1, 'objectives' => [[
        'objective_id' => 'find', 'type' => 'explore', 'description' => 'Find the place.',
      ]]]],
    ];
    $summary = $service->buildQuestSummaryEntry($quest);
    $this->assertSame('second-place', $summary['generated_objectives'][0]['objectives'][0]['location_id']);
    $this->assertSame('2.0.0', $summary['template_version']);
    $repeated = $service->buildQuestSummaryEntry($summary);
    $this->assertSame('second-place', $repeated['generated_objectives'][0]['objectives'][0]['location_id']);
    $quest['template_version'] = '1.0.0';
    $summary = $service->buildQuestSummaryEntry($quest);
    $this->assertSame('first-place', $summary['generated_objectives'][0]['objectives'][0]['location_id']);
    $db->delete('dc_canonical_quests')->condition('version', '2.0.0')->execute();
    unset($quest['template_version']);
    $summary = $service->buildQuestSummaryEntry($quest);
    $this->assertSame('first-place', $summary['generated_objectives'][0]['objectives'][0]['location_id']);
  }

  public function testQuestSummaryUsesPublishedObjectivesAfterCurrentQuestChanges(): void {
    [$service, $db] = $this->questTemplateFixture();
    $db->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
    $db->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
    $source = $db->select('dc_canonical_quests', 'q')->fields('q')->condition('version', '1.0.0')->execute()->fetchAssoc();
    $source['version'] = '1.0.1';
    $snapshot = ['schema_version' => 'storyline-quest-source-v1', 'template_id' => 'quest', 'version' => '1.0.1', 'source' => $source];
    $encoded = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $hash = hash('sha256', $encoded);
    $db->insert('dc_canonical_quest_source_versions')->fields([
      'source_hash' => $hash, 'template_id' => 'quest', 'version' => '1.0.1', 'source_data' => $encoded, 'captured_at' => 1,
    ])->execute();
    $db->insert('dc_canonical_quest_publications')->fields(['template_id' => 'quest', 'version' => '1.0.1', 'source_hash' => $hash])->execute();
    $db->update('dc_canonical_quests')->fields([
      'objectives_schema' => '[{"phase":1,"objectives":[{"objective_id":"find","location_id":"changed-place"}]}]',
    ])->condition('version', '1.0.0')->execute();
    $quest = [
      'quest_id' => 'instance', 'source_template_id' => 'quest', 'template_version' => '1.0.1',
      'generated_objectives' => [['phase' => 1, 'objectives' => [[
        'objective_id' => 'find', 'type' => 'explore', 'description' => 'Find the place.',
      ]]]],
    ];
    $summary = $service->buildQuestSummaryEntry($quest);
    $this->assertSame('first-place', $summary['generated_objectives'][0]['objectives'][0]['location_id']);
    $quest['template_version'] = '1.0.0';
    $summary = $service->buildQuestSummaryEntry($quest);
    $this->assertSame('changed-place', $summary['generated_objectives'][0]['objectives'][0]['location_id']);
  }

  /**
   * Pinned objective metadata survives changes to the mutable quest row.
   */
  public function testQuestSummaryUsesCapturedQuestSource(): void {
    [$service, $db, $objective_types] = $this->questTemplateFixture();
    $pin = (new CanonicalQuestTemplateService($db))->describeStorylineQuestSource('quest', '2.0.0');
    $objective_type_pin = $service->describeStorylineObjectiveTypeSource();
    $objective_types->replaceRegistry(['objective_options' => []]);
    $db->delete('dc_canonical_quests')->condition('version', '2.0.0')->execute();
    $db->query('CREATE TABLE {dc_campaign_districts} (campaign_id INTEGER, room_id TEXT, name TEXT, contents_data TEXT)');
    $db->insert('dc_campaign_districts')->fields([
      'campaign_id' => 1,
      'room_id' => 'second-place',
      'name' => 'Changed Room',
      'contents_data' => '{}',
    ])->execute();
    $quest = [
      'quest_id' => 'instance',
      'campaign_id' => 1,
      'source_template_id' => 'quest',
      'template_version' => '2.0.0',
      'generated_objectives' => [
        [
          'phase' => 1,
          'objectives' => [
            [
              'objective_id' => 'find',
              'type' => 'explore',
              'description' => 'Find second-place.',
            ],
          ],
        ],
      ],
    ];
    $label_snapshot = [
      'schema_version' => 'storyline-quest-label-source-v1',
      'template_id' => 'quest',
      'version' => '2.0.0',
      'quest_source_hash' => $pin['snapshot_hash'],
      'labels' => ['second-place' => 'Frozen Place'],
    ];
    $label_pin = [
      'snapshot' => $label_snapshot,
      'snapshot_hash' => hash('sha256', json_encode($label_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
    try {
      $service->buildQuestSummaryEntry($quest, 'player', $pin, $label_pin);
      $this->fail('A pinned summary must not read current objective types.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_summary_objective_types_missing:quest', $exception->getMessage());
    }
    $summary = $service->buildQuestSummaryEntry($quest, 'player', $pin, $label_pin, $objective_type_pin);
    $this->assertSame('second-place', $summary['generated_objectives'][0]['objectives'][0]['location_id']);
    $this->assertSame('second-place', $summary['objective_states'][0]['objectives'][0]['location_id']);
    $this->assertSame('Find Frozen Place.', $summary['objective_states'][0]['objectives'][0]['description']);
    $this->assertStringContainsString('Frozen Place', $summary['objective_states'][0]['objectives'][0]['next_step']);
    $this->assertSame('discovered', $summary['objective_states'][0]['objectives'][0]['completion_criteria']['metric']);
    $this->assertArrayNotHasKey('snapshot', $summary);
    $changed_types = $objective_type_pin;
    $changed_types['snapshot']['registry']['objective_options'][0]['type'] = 'changed';
    try {
      $service->buildQuestSummaryEntry($quest, 'player', $pin, $label_pin, $changed_types);
      $this->fail('A modified objective registry must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_objective_type_source_integrity_invalid', $exception->getMessage());
    }
    $tampered = $label_pin;
    $tampered['snapshot']['labels']['second-place'] = 'Changed';
    try {
      $service->buildQuestSummaryEntry($quest, 'player', $pin, $tampered, $objective_type_pin);
      $this->fail('A modified label source must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_summary_label_source_integrity_invalid:quest', $exception->getMessage());
    }
    $wrong_source = $label_pin;
    $wrong_source['snapshot']['quest_source_hash'] = str_repeat('a', 64);
    try {
      $service->buildQuestSummaryEntry($quest, 'player', $pin, $wrong_source, $objective_type_pin);
      $this->fail('Labels must match the captured quest source.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_summary_label_source_invalid:quest', $exception->getMessage());
    }
    $this->expectExceptionMessage('storyline_quest_summary_label_missing:second-place');
    $service->buildQuestSummaryEntry($quest, 'player', $pin, NULL, $objective_type_pin);
  }

  /**
   * Pinned summaries reject tampering and missing or different identities.
   */
  public function testQuestSummaryRejectsInvalidCapturedQuestSource(): void {
    foreach ([
      'missing_id', 'missing_version', 'wrong_id', 'wrong_version',
      'padded_id', 'padded_version', 'tampered', 'malformed_objectives', 'malformed_phase',
    ] as $case) {
      [$service, $db] = $this->questTemplateFixture();
      $pin = (new CanonicalQuestTemplateService($db))->describeStorylineQuestSource('quest', '2.0.0');
      $quest = ['source_template_id' => 'quest', 'template_version' => '2.0.0'];
      if ($case === 'missing_id') {
        unset($quest['source_template_id']);
      }
      elseif ($case === 'missing_version') {
        unset($quest['template_version']);
      }
      elseif ($case === 'wrong_id') {
        $quest['source_template_id'] = 'other';
      }
      elseif ($case === 'wrong_version') {
        $quest['template_version'] = '1.0.0';
      }
      elseif ($case === 'padded_id') {
        $quest['source_template_id'] = ' quest ';
      }
      elseif ($case === 'padded_version') {
        $quest['template_version'] = ' 2.0.0 ';
      }
      elseif ($case === 'tampered') {
        $pin['snapshot']['source']['objectives_schema'] = '[]';
      }
      else {
        $pin['snapshot']['source']['objectives_schema'] = $case === 'malformed_phase'
          ? '[{"objectives":{}}]'
          : '{}';
        $pin['snapshot_hash'] = hash('sha256', json_encode(
          $pin['snapshot'],
          JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        ));
      }
      try {
        $service->buildQuestSummaryEntry($quest, 'player', $pin);
        $this->fail("Expected {$case} to be rejected.");
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertStringStartsWith('storyline_quest_', $exception->getMessage(), $case);
      }
    }
  }

  /**
   * Invalid runtime objective trees cannot become empty pinned summaries.
   */
  public function testPinnedQuestSummaryRejectsMalformedRuntimeObjectives(): void {
    [$service, $db] = $this->questTemplateFixture();
    $quest_pin = (new CanonicalQuestTemplateService($db))->describeStorylineQuestSource('quest', '2.0.0');
    $objective_pin = $service->describeStorylineObjectiveTypeSource();
    foreach ([
      'invalid JSON' => '{"phase":',
      'object instead of list' => '{}',
      'object instead of phase objectives' => '[{"phase":1,"objectives":{}}]',
      'scalar objective' => '[{"phase":1,"objectives":[false]}]',
      'missing objective identity' => '[{"phase":1,"objectives":[{}]}]',
      'object instead of children' => '[{"phase":1,"objectives":[{"objective_id":"one","children":{}}]}]',
      'scalar child' => [['phase' => 1, 'objectives' => [['objective_id' => 'one', 'children' => ['bad']]]]],
    ] as $case => $objectives) {
      try {
        $service->buildQuestSummaryEntry([
          'source_template_id' => 'quest',
          'template_version' => '2.0.0',
          'generated_objectives' => $objectives,
        ], 'player', $quest_pin, NULL, $objective_pin);
        $this->fail("Expected {$case} to be rejected.");
      }
      catch (\UnexpectedValueException $exception) {
        $this->assertSame('storyline_quest_summary_objectives_invalid:quest:generated_objectives', $exception->getMessage(), $case);
      }
    }
    try {
      $service->buildQuestSummaryEntry([
        'source_template_id' => 'quest',
        'template_version' => '2.0.0',
        'generated_objectives' => [],
        'objective_states' => '{"phase":1}',
      ], 'player', $quest_pin, NULL, $objective_pin);
      $this->fail('Malformed persisted objective states must fail.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_quest_summary_objectives_invalid:quest:objective_states', $exception->getMessage());
    }
  }

  public function testQuestSummaryRejectsAmbiguousUnversionedSource(): void {
    [$service] = $this->questTemplateFixture();
    $this->expectExceptionMessage('quest_template_version_ambiguous:quest');
    $service->buildQuestSummaryEntry(['source_template_id' => 'quest']);
  }

  public function testQuestSummaryRejectsMissingVersion(): void {
    [$service] = $this->questTemplateFixture();
    $this->expectExceptionMessage('quest_template_missing:quest');
    $service->buildQuestSummaryEntry(['source_template_id' => 'quest', 'template_version' => '3.0.0']);
  }

  public function testQuestGenerationRejectsAmbiguousSource(): void {
    [$service] = $this->questTemplateFixture();
    try {
      $service->generateQuestFromTemplate('quest', 1, []);
      $this->fail('An unversioned generation source must be unique.');
    }
    catch (RuntimeGenerationException $exception) {
      $this->assertSame(422, $exception->httpStatus());
      $this->assertSame('quest_template_version_ambiguous:quest', $exception->getPrevious()->getMessage());
      $this->assertSame('quest_template_version_ambiguous:quest', $exception->getFindings()[0]['reason']);
    }
  }

  /**
   * Generation reads the selected published quest rather than the live row.
   */
  public function testQuestGenerationUsesPublishedVersion(): void {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT, version TEXT, name TEXT, description TEXT, quest_type TEXT, objectives_schema TEXT, rewards_schema TEXT, story_impact TEXT, gm_notes TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quest_source_versions} (source_hash TEXT PRIMARY KEY, template_id TEXT NOT NULL, version TEXT NOT NULL, source_data TEXT NOT NULL, captured_at INTEGER NOT NULL)');
    $db->query('CREATE TABLE {dc_canonical_quest_publications} (template_id TEXT NOT NULL, version TEXT NOT NULL, source_hash TEXT NOT NULL, PRIMARY KEY(template_id, version))');
    $source = [
      'template_id' => 'quest', 'version' => '1.0.1', 'name' => 'Original', 'description' => 'Original description',
      'quest_type' => 'story', 'objectives_schema' => '[]', 'rewards_schema' => '{}', 'story_impact' => '{}',
    ];
    $snapshot = ['schema_version' => 'storyline-quest-source-v1', 'template_id' => 'quest', 'version' => '1.0.1', 'source' => $source];
    $encoded = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    $hash = hash('sha256', $encoded);
    $db->insert('dc_canonical_quest_source_versions')->fields([
      'source_hash' => $hash, 'template_id' => 'quest', 'version' => '1.0.1', 'source_data' => $encoded, 'captured_at' => 1,
    ])->execute();
    $db->insert('dc_canonical_quest_publications')->fields(['template_id' => 'quest', 'version' => '1.0.1', 'source_hash' => $hash])->execute();
    $source['version'] = '1.0.0';
    $source['name'] = 'Updated';
    $db->insert('dc_canonical_quests')->fields($source)->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $service = new QuestGeneratorService(
      $db, $logger_factory, $this->createMock(NumberGenerationService::class),
      $this->createMock(StateValidationService::class), ObjectiveTypeTestFactory::service(),
      NULL, NULL, NULL, NULL, NULL, new CanonicalQuestTemplateService($db),
    );
    $previous_container = \Drupal::hasContainer() ? \Drupal::getContainer() : NULL;
    $container = new ContainerBuilder();
    $clock = $this->createMock(TimeInterface::class);
    $clock->method('getRequestTime')->willReturn(100);
    $container->set('datetime.time', $clock);
    \Drupal::setContainer($container);
    try {
      $generated = $service->generateQuestFromTemplate('quest', 1, ['quest_template_version' => '1.0.1']);
      $this->assertSame('Original', $generated['quest_name']);
      $this->assertSame('1.0.1', $generated['template_version']);
      $this->assertSame('Updated', $service->generateQuestFromTemplate('quest', 1, [])['quest_name']);
      try {
        $service->generateQuestFromTemplate('quest', 1, ['quest_template_version' => '1.0.9']);
        $this->fail('A missing published version must not use the current quest.');
      }
      catch (RuntimeGenerationException $exception) {
        $this->assertSame('quest_published_version_missing:quest:1.0.9', $exception->getPrevious()->getMessage());
      }
    }
    finally {
      if ($previous_container !== NULL) {
        \Drupal::setContainer($previous_container);
      }
      else {
        \Drupal::unsetContainer();
      }
    }
  }

  public function testQuestGenerationReportsMissingSourceAsSelectionFailure(): void {
    [$service] = $this->questTemplateFixture();
    try {
      $service->generateQuestFromTemplate('missing', 1, []);
      $this->fail('A missing source must fail selection.');
    }
    catch (RuntimeGenerationException $exception) {
      $this->assertSame(422, $exception->httpStatus());
      $this->assertSame('quest_template_missing:missing', $exception->getPrevious()->getMessage());
    }
  }

  public function testQuestSummaryRejectsQuarantinedSource(): void {
    [$service, $db] = $this->questTemplateFixture();
    $db->insert('dungeoncrawler_content_definition_quarantine')->fields([
      'id' => 1, 'family' => 'quest', 'definition_id' => 'quest',
    ])->execute();
    $this->expectExceptionMessage('quest_template_quarantined:quest');
    $service->buildQuestSummaryEntry(['source_template_id' => 'quest', 'template_version' => '1.0.0']);
  }

  private function questTemplateFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_definition_quarantine} (id INTEGER, family TEXT, definition_id TEXT)');
    $db->query('CREATE TABLE {dc_canonical_quests} (template_id TEXT, version TEXT, name TEXT, quest_type TEXT, objectives_schema TEXT, gm_notes TEXT)');
    foreach (['1.0.0' => 'first-place', '2.0.0' => 'second-place'] as $version => $location) {
      $db->insert('dc_canonical_quests')->fields([
        'template_id' => 'quest', 'version' => $version, 'name' => 'Quest', 'quest_type' => 'story',
        'objectives_schema' => json_encode([['phase' => 1, 'objectives' => [[
          'objective_id' => 'find', 'location_id' => $location,
        ]]]], JSON_THROW_ON_ERROR),
      ])->execute();
    }
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $validation = $this->createMock(StateValidationService::class);
    $validation->method('validateObjectiveTypeOptions')->willReturn(['valid' => TRUE]);
    $objective_types = new class(ObjectiveTypeTestFactory::catalog()) extends ObjectiveTypeService {

      /**
       * Simulates the registry changing after capture.
       */
      public function replaceRegistry(array $registry): void {
        $this->objectiveTypeRegistry = $registry;
      }

    };
    $service = new QuestGeneratorService(
      $db, $logger_factory, $this->createMock(NumberGenerationService::class),
      $validation, $objective_types,
      NULL, NULL, NULL, NULL, NULL, new CanonicalQuestTemplateService($db),
    );
    return [$service, $db, $objective_types];
  }

  private function storylineLootFixture(): array {
    $options = ['database' => ':memory:'];
    $db = new SqliteConnection(SqliteConnection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_loot_tables} (table_id TEXT COLLATE NOCASE, entries TEXT)');
    $db->insert('dungeoncrawler_content_loot_tables')->fields([
      'table_id' => 'treasure', 'entries' => '[{"item_id":"key","weight":2}]',
    ])->execute();
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    return [new QuestGeneratorService(
      $db,
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $this->createMock(StateValidationService::class),
    ), $db];
  }

  /**
   * Verifies quest rows normalize into the canonical summary entry contract.
   */
  public function testBuildQuestSummaryEntryNormalizesQuestRow(): void {
    $entry = $this->service->buildQuestSummaryEntry([
      'quest_id' => 'tok-find-the-missing-teacher_65_123',
      'source_template_id' => 'tok-find-the-missing-teacher',
      'quest_name' => 'Find the Missing Teacher',
      'status' => 'active',
      'current_phase' => '1',
      'generated_objectives' => json_encode([
        [
          'phase' => 1,
          'objectives' => [
            [
              'objective_id' => 'identify_last_known_location',
              'type' => 'investigate',
              'description' => 'Determine where the teacher disappeared.',
              'completed' => FALSE,
              'current' => 0,
              'target_count' => 1,
              'target' => 'Magaambya Campus',
              'children' => [
                [
                  'objective_id' => 'question_the_gate_wardens',
                  'type' => 'investigate',
                  'description' => 'Question the gate wardens.',
                  'completed' => FALSE,
                  'current' => 0,
                  'target_count' => 1,
                  'target' => 'Gate Wardens',
                ],
              ],
            ],
          ],
        ],
      ]),
      'generated_rewards' => json_encode(['xp' => 40]),
      'quest_data' => json_encode(['difficulty' => 'moderate']),
      'location_id' => 'tavern_entrance',
      'storyline_id' => 'threshold-of-knowledge',
      'storyline_chapter_id' => 'magaambya-campus',
      'storyline_scene_id' => 'missing-teacher',
    ]);

    $this->assertSame('tok-find-the-missing-teacher_65_123', $entry['quest_id']);
    $this->assertSame('tok-find-the-missing-teacher', $entry['quest_key']);
    $this->assertSame('Find the Missing Teacher', $entry['title']);
    $this->assertSame('Find the Missing Teacher', $entry['quest_name']);
    $this->assertSame('active', $entry['status']);
    $this->assertSame(1, $entry['current_phase']);
    $this->assertEquals($entry['generated_objectives'], $entry['objective_states']);
    $this->assertSame('tavern_entrance', $entry['location_id']);
    $this->assertSame('threshold-of-knowledge', $entry['storyline']['storyline_id']);
    $this->assertSame('all_children', $entry['generated_objectives'][0]['objectives'][0]['completion_criteria']['kind']);
    $this->assertSame('count', $entry['generated_objectives'][0]['objectives'][0]['children'][0]['completion_criteria']['kind']);
    $this->assertSame(
      'Investigate Magaambya Campus until the clue or lead is recorded.',
      $entry['generated_objectives'][0]['objectives'][0]['next_step']
    );
    $this->assertSame([], $entry['generated_objectives'][0]['objectives'][0]['depends_on']);
    $this->assertSame(
      ['identify_last_known_location'],
      $entry['generated_objectives'][0]['objectives'][0]['children'][0]['depends_on']
    );
  }

  /**
   * Verifies generated objectives read canonical contract fields only.
   */
  public function testGenerateObjectiveNodeUsesCanonicalLocationField(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $number_generation = $this->createMock(NumberGenerationService::class);
    $number_generation->method('rollRange')->willReturn(3);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $number_generation,
      $state_validation,
      ObjectiveTypeTestFactory::service(),
    ) extends QuestGeneratorService {
      public function exposedGenerateObjectiveNode(array $objective_schema, array $variables = [], array $context = []): array {
        return $this->generateObjectiveNode($objective_schema, $variables, $context);
      }
    };

    $objective = $service->exposedGenerateObjectiveNode([
      'objective_id' => 'reach-library',
      'type' => 'explore',
      'description' => 'Reach the library.',
      'location' => 'grandmas-house-library',
      'target' => 'legacy-target-should-not-win',
      'completion_criteria' => [
        'kind' => 'flag',
        'metric' => 'discovered',
        'required_value' => TRUE,
        'description' => 'Discover the required location.',
      ],
    ]);

    $this->assertSame('grandmas-house-library', $objective['location']);
    $this->assertArrayNotHasKey('search_narration', $objective);

    $clue = 'A loose stone hides a note.';
    $search_objective = $service->exposedGenerateObjectiveNode([
      'objective_id' => 'search-library',
      'type' => 'explore',
      'location' => 'grandmas-house-library',
      'next_step' => 'Use Search in the library.',
      'search_narration' => $clue,
    ]);
    $this->assertSame($clue, $search_objective['search_narration']);
    $phases = [['phase' => 1, 'objectives' => [$search_objective]]];
    $this->assertStringNotContainsString($clue, json_encode($service->buildQuestSummaryEntry(['generated_objectives' => $phases]), JSON_THROW_ON_ERROR));
    $projected = $service->projectObjectivePhases($phases, NULL, 'player');
    $this->assertArrayNotHasKey('search_narration', $projected[0]['objectives'][0]);
  }

  /**
   * Verifies generated interact objectives preserve explicit location ids.
   */
  public function testGenerateObjectiveNodePreservesInteractLocationId(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation,
      ObjectiveTypeTestFactory::service()
    ) extends QuestGeneratorService {
      public function exposedGenerateObjectiveNode(array $objective_schema, array $variables = [], array $context = []): array {
        return $this->generateObjectiveNode($objective_schema, $variables, $context);
      }
    };

    $objective = $service->exposedGenerateObjectiveNode([
      'objective_id' => 'return_books',
      'type' => 'interact',
      'target' => 'scholar_npc',
      'location_id' => '{location}',
      'description' => 'Return the books to the scholar.',
    ], [
      'location' => 'tavern_entrance',
    ]);

    $this->assertSame('scholar_npc', $objective['target']);
    $this->assertSame('tavern_entrance', $objective['location_id']);
    $this->assertArrayNotHasKey('item', $objective);

    $item_objective = $service->exposedGenerateObjectiveNode([
      'objective_id' => 'inspect_waymark',
      'type' => 'interact',
      'target' => 'original-waymark',
      'item' => 'original-waymark',
      'location_id' => '{location}',
      'description' => 'Inspect the original waymark.',
    ], ['location' => 'island-entrance']);
    $this->assertSame('original-waymark', $item_objective['item']);
    $this->assertSame('original-waymark', $item_objective['target']);
    $this->assertSame('island-entrance', $item_objective['location_id']);
  }

  /**
   * Verifies storyline contact targeting resolves against runtime instance ids.
   */
  public function testResolveStorylineContactForObjectiveUsesRuntimeEntityId(): void {
    $service = new class(
      $this->createMock(Connection::class),
      $this->createMock(LoggerChannelFactoryInterface::class),
      $this->createMock(NumberGenerationService::class),
      $this->createMock(StateValidationService::class)
    ) extends QuestGeneratorService {
      public function exposedResolveStorylineContactForObjective(array $objective, array $storyline_contacts): ?array {
        return $this->resolveStorylineContactForObjective($objective, $storyline_contacts);
      }
    };

    $contact = $service->exposedResolveStorylineContactForObjective([
      'target' => 'npc_storyline-broker',
    ], [
      [
        'entity_id' => 'storyline-broker',
        'runtime_entity_id' => 'npc_storyline-broker',
        'display_name' => 'Eldric',
      ],
    ]);

    $this->assertIsArray($contact);
    $this->assertSame('npc_storyline-broker', $contact['runtime_entity_id']);
  }

  /**
   * Verifies collect objectives use canonical generated counts and criteria.
   */
  public function testGenerateCollectObjectiveUsesTargetCountRangeForCriteria(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $number_generation = $this->createMock(NumberGenerationService::class);
    $number_generation->expects($this->once())
      ->method('rollRange')
      ->with(2, 4)
      ->willReturn(4);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $number_generation,
      $state_validation
    ) extends QuestGeneratorService {
      public function exposedGenerateObjectiveNode(array $objective_schema, array $variables = [], array $context = []): array {
        return $this->generateObjectiveNode($objective_schema, $variables, $context);
      }
    };

    $objective = $service->exposedGenerateObjectiveNode([
      'objective_id' => 'collect_books',
      'type' => 'collect',
      'item' => '{item_name}',
      'location_id' => '{location}',
      'target_count_range' => [2, 4],
      'description' => 'Find and collect {item_name} in {room_name}',
      'next_step' => 'Search {room_name} and pick up each {item_name} quest item.',
      'completion_criteria' => [
        'kind' => 'count',
        'metric' => 'current',
        'target_count' => 1,
        'description' => 'Collect {target_count} {item_name} in {room_name}.',
        ],
    ], [
        'item_name' => 'Spellbooks',
        'location' => 'tavern_entrance',
        'room_name' => 'The Gilded Tankard',
    ]);

    $this->assertSame('Spellbooks', $objective['item']);
    $this->assertSame('tavern_entrance', $objective['location_id']);
    $this->assertSame('Find and collect Spellbooks in The Gilded Tankard', $objective['description']);
    $this->assertSame('Search The Gilded Tankard and pick up each Spellbooks quest item.', $objective['next_step']);
    $this->assertSame([], $objective['depends_on']);
    $this->assertSame(4, $objective['target_count']);
    $this->assertSame(4, $objective['completion_criteria']['target_count']);
    $this->assertSame('Collect 4 Spellbooks in The Gilded Tankard.', $objective['completion_criteria']['description']);
  }

  /**
   * Verifies investigate objectives inherit a discoverable location target.
   */
  public function testGenerateObjectiveNodeMapsInvestigateTargetToLocation(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      public function exposedGenerateObjectiveNode(array $objective_schema, array $variables = [], array $context = []): array {
        return $this->generateObjectiveNode($objective_schema, $variables, $context);
      }
    };

    $objective = $service->exposedGenerateObjectiveNode([
      'objective_id' => 'investigate_sanctum',
      'type' => 'investigate',
      'target' => 'sanctum',
      'target_count' => 1,
      'description' => 'Investigate the sanctum.',
    ]);

    $this->assertSame('sanctum', $objective['target']);
    $this->assertSame('sanctum', $objective['location']);
    $this->assertFalse($objective['discovered']);
  }

  /**
   * Verifies escort objectives materialize path encounters into runtime steps.
   */
  public function testGenerateObjectiveNodeBuildsEscortPathEncounters(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $number_generation = $this->createMock(NumberGenerationService::class);
    $number_generation->expects($this->once())
      ->method('rollRange')
      ->with(1, 3)
      ->willReturn(3);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $number_generation,
      $state_validation
    ) extends QuestGeneratorService {
      public function exposedGenerateObjectiveNode(array $objective_schema, array $variables = [], array $context = []): array {
        return $this->generateObjectiveNode($objective_schema, $variables, $context);
      }
    };

    $objective = $service->exposedGenerateObjectiveNode([
      'objective_id' => 'escort_to_safety',
      'type' => 'escort',
      'target' => 'Eldric',
      'npc_ref' => 'merchant_npc',
      'destination' => 'Safehouse',
      'encounter_count_range' => [1, 3],
      'encounter_types' => ['social', 'problem_solving', 'combat'],
      'encounter_profiles' => ['negotiation_collapse', 'chase_transition', 'ambush'],
      'description' => 'Escort Eldric back to safety.',
    ]);

    $this->assertCount(3, $objective['path_encounters']);
    $this->assertSame('social', $objective['path_encounters'][0]['encounter_type']);
    $this->assertSame('problem_solving', $objective['path_encounters'][1]['encounter_type']);
    $this->assertSame('combat', $objective['path_encounters'][2]['encounter_type']);
    $this->assertSame('negotiation_collapse', $objective['path_encounters'][0]['setup_profile']);
    $this->assertSame('ambush', $objective['path_encounters'][2]['setup_profile']);
    $this->assertFalse($objective['path_encounters'][0]['resolved']);
    $this->assertSame('all_children', $objective['completion_criteria']['kind']);
    $this->assertCount(4, $objective['children']);
    $this->assertSame('escort_to_safety_runtime_1', $objective['children'][0]['objective_id']);
    $this->assertFalse($objective['children'][0]['hidden']);
    $this->assertTrue($objective['children'][1]['hidden']);
    $this->assertTrue($objective['children'][3]['hidden']);
    $this->assertTrue($objective['children'][3]['escort_arrival']);
    $this->assertSame('Safehouse', $objective['children'][3]['location']);
  }

  /**
   * Verifies quest summary objectives do not leak label-only helper fields.
   */
  public function testBuildQuestSummaryEntryOmitsObjectiveLabelHelperFields(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);
    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation,
      ObjectiveTypeTestFactory::service(),
    ) extends QuestGeneratorService {
      protected function resolveObjectiveReferenceLabel(array $quest_row, string $value, ?array $reference_labels = NULL): string {
        return match ($value) {
          'tavern_entrance' => 'Tavern Entrance',
          'scholar_npc' => 'Scholar',
          default => parent::resolveObjectiveReferenceLabel($quest_row, $value, $reference_labels),
        };
      }
    };

    $entry = $service->buildQuestSummaryEntry([
      'quest_id' => 'quest-123',
      'quest_name' => 'Speak to the Scholar',
      'generated_objectives' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'talk-to-scholar',
          'type' => 'interact',
          'description' => 'Talk to scholar_npc in tavern_entrance.',
          'target' => 'scholar_npc',
          'location' => 'tavern_entrance',
          'completed' => FALSE,
        ]],
      ]],
    ]);

    $objective = $entry['generated_objectives'][0]['objectives'][0];
    $this->assertArrayNotHasKey('target_label', $objective);
    $this->assertArrayNotHasKey('location_label', $objective);
    $this->assertSame('Talk to Scholar in Tavern Entrance.', $objective['description']);
  }

  /**
   * Verifies legacy LTBA objective anchors are repaired from template metadata.
   */
  public function testBuildQuestSummaryEntryBackfillsLegacyLtbaObjectiveAnchors(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);
    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation,
      ObjectiveTypeTestFactory::service()
    ) extends QuestGeneratorService {
      protected function loadCanonicalObjectiveMapForTemplate(?string $template_id, ?string $version = NULL): array {
        if ($template_id !== 'ltba-clear-the-tomb') {
          return [];
        }

        return [
          'clear_tomb_hazards' => [
            'target' => 'ltba-hookclaw-hazard-scout',
            'location_id' => 'ltba-tomb-hazard-room',
            'next_step' => 'Enter the hazard chamber and use skills, spells, or alternate routes to neutralize each hazard.',
            'completion_criteria' => [
              'kind' => 'flag',
              'metric' => 'completed',
              'required_value' => TRUE,
              'description' => 'Complete when the tomb hazards are disarmed, bypassed, or otherwise made safe.',
            ],
          ],
        ];
      }
    };

    $entry = $service->buildQuestSummaryEntry([
      'quest_id' => 'ltba-clear-the-tomb_297_legacy',
      'source_template_id' => 'ltba-clear-the-tomb',
      'quest_name' => 'Clear the Tomb Hazards',
      'generated_objectives' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'clear_tomb_hazards',
          'type' => 'interact',
          'description' => 'Disarm or bypass the chamber hazards.',
          'target' => 'ltba-tomb-hazard-room',
          'completed' => FALSE,
          'completion_criteria' => [
            'kind' => 'flag',
            'metric' => 'completed',
            'required_value' => TRUE,
            'description' => 'Complete this objective.',
          ],
        ]],
      ]],
    ]);

    $objective = $entry['generated_objectives'][0]['objectives'][0];
    $this->assertSame('ltba-hookclaw-hazard-scout', $objective['target']);
    $this->assertSame('ltba-tomb-hazard-room', $objective['location_id']);
    $this->assertSame(
      'Complete when the tomb hazards are disarmed, bypassed, or otherwise made safe.',
      $objective['completion_criteria']['description']
    );
    $this->assertStringContainsString('hazard chamber', (string) ($objective['next_step'] ?? ''));
  }

  /**
   * Verifies management-tree verification fails closed on invalid storyline data.
   */
  public function testBuildQuestManagementTreeRejectsInvalidStorylineRuntimeContract(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $storyline_manager = $this->createMock(StorylineManagerService::class);
    $storyline_manager->expects($this->once())
      ->method('validateRuntimeStorylineContract')
      ->willReturn([
        'valid' => FALSE,
        'errors' => ["Progression connector 'broken-handoff' points to unknown room 'missing-room'."],
      ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation,
      NULL,
      $storyline_manager
    ) extends QuestGeneratorService {
      protected function loadCampaignStorylineRows(int $campaign_id): array {
        return [[
          'storyline_id' => 'broken-storyline',
          'template_id' => 'broken-storyline',
          'name' => 'Broken Storyline',
          'status' => 'active',
          'priority' => 100,
          'current_chapter_id' => 'chapter-one',
          'current_scene_id' => 'scene-one',
          'storyline_data' => [
            'storyline_type' => 'questline',
            'metadata' => [
              'goal' => 'Follow the broken lead.',
            ],
            'chapters' => [[
              'chapter_id' => 'chapter-one',
              'name' => 'Chapter One',
              'scenes' => [[
                'scene_id' => 'scene-one',
                'name' => 'Scene One',
                'quest_ids' => ['broken-quest'],
              ]],
            ]],
            'linked_quests' => [
              'broken-quest' => [
                'quest_id' => 'broken-quest',
                'chapter_id' => 'chapter-one',
                'scene_id' => 'scene-one',
                'status' => 'active',
              ],
            ],
            'questline' => [
              'primary_quest_id' => 'broken-quest',
              'ordered_quest_ids' => ['broken-quest'],
              'quest_nodes' => [[
                'quest_id' => 'broken-quest',
                'chapter_id' => 'chapter-one',
                'scene_id' => 'scene-one',
                'status' => 'active',
                'unlocks_after' => [],
              ]],
            ],
            'asset_references' => [],
            'contacts' => [],
          ],
        ]];
      }

      protected function loadCampaignStorylineContactItems(int $campaign_id): array {
        return [];
      }
    };

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Storyline management contract failed validation for storyline broken-storyline');

    $service->buildQuestManagementTree(70, [[
      'quest_id' => 'broken-quest_70_abc',
      'quest_key' => 'broken-quest',
      'source_template_id' => 'broken-quest',
      'quest_name' => 'Broken Quest',
      'title' => 'Broken Quest',
      'status' => 'active',
      'current_phase' => 1,
      'generated_objectives' => [],
      'objective_states' => [],
      'generated_rewards' => [],
      'quest_data' => [],
      'location_id' => 'tavern_entrance',
      'storyline' => [
        'storyline_id' => 'broken-storyline',
        'chapter_id' => 'chapter-one',
        'scene_id' => 'scene-one',
      ],
    ]], [], 'tavern_entrance');
  }

  /**
   * Verifies quest summary payloads are emitted in the canonical schema shape.
   */
  public function testBuildQuestSummaryPayloadReturnsCanonicalEnvelope(): void {
    $payload = $this->service->buildQuestSummaryPayload('tavern_entrance', [], [[
      'quest_id' => 'ltba-enter-the-vault_65_123',
      'source_template_id' => 'ltba-enter-the-vault',
      'quest_name' => 'Enter the Vault',
      'status' => 'offered',
      'generated_objectives' => [
        [
          'phase' => 1,
          'objectives' => [
            [
              'objective_id' => 'reach_vault',
              'type' => 'explore',
              'description' => 'Reach the vault entrance.',
              'completed' => FALSE,
              'location' => 'Vault Entrance',
              'discovered' => FALSE,
              'completion_criteria' => [
                'kind' => 'flag',
                'metric' => 'discovered',
                'description' => 'Discover the required location.',
                'required_value' => TRUE,
              ],
            ],
          ],
        ],
      ],
      'generated_rewards' => ['xp' => 50],
      'quest_data' => ['difficulty' => 'moderate'],
      'location_id' => 'tavern_entrance',
    ]], [[
      'quest_id' => 'tok-find-the-missing-teacher_65_456',
      'source_template_id' => 'tok-find-the-missing-teacher',
      'quest_name' => 'Find the Missing Teacher',
      'status' => 'lead',
      'generated_objectives' => [],
      'generated_rewards' => ['xp' => 25],
      'quest_data' => ['difficulty' => 'moderate'],
      'location_id' => 'tavern_entrance',
    ]]);

    $this->assertSame(QuestGeneratorService::QUEST_SUMMARY_SCHEMA_VERSION, $payload['schema_version']);
    $this->assertSame('tavern_entrance', $payload['location_id']);
    $this->assertCount(0, $payload['active']);
    $this->assertCount(1, $payload['offers']);
    $this->assertCount(1, $payload['leads']);
    $this->assertCount(0, $payload['completed']);
    $this->assertSame([], $payload['management_tree']);
    $this->assertSame(0, $payload['counts']['active']);
    $this->assertSame(1, $payload['counts']['offers']);
    $this->assertSame(1, $payload['counts']['leads']);
    $this->assertSame(0, $payload['counts']['completed']);
    $this->assertArrayNotHasKey('available', $payload);
    $this->assertSame('Enter the Vault', $payload['offers'][0]['quest_name']);
    $this->assertSame('Find the Missing Teacher', $payload['leads'][0]['quest_name']);
  }

  /**
   * Verifies the management tree nests NPCs, storylines, quests, and objectives.
   */
  public function testBuildQuestManagementTreeNestsStorylinesUnderQuestGivers(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      protected function loadCampaignStorylineRows(int $campaign_id): array {
        return [[
          'storyline_id' => 'threshold-of-knowledge',
          'template_id' => 'threshold-of-knowledge',
          'name' => 'Threshold of Knowledge',
          'status' => 'lead',
          'priority' => 100,
          'current_chapter_id' => 'magaambya-campus',
          'current_scene_id' => 'missing-teacher',
          'storyline_data' => [
            'storyline_type' => 'questline',
            'metadata' => [
              'goal' => 'Find the missing teacher.',
              'generated_outline' => [
                'bootstrap_handoff' => [
                  'lead_text' => 'Speak to Venture-Captain Nhyira near the Magaambya gate.',
                ],
              ],
            ],
            'chapters' => [[
              'chapter_id' => 'magaambya-campus',
              'name' => 'Magaambya Campus',
              'summary' => 'Search the campus for clues.',
              'quest_ids' => [],
              'asset_references' => [],
              'gates' => [],
              'scenes' => [[
                'scene_id' => 'missing-teacher',
                'name' => 'Missing Teacher',
                'summary' => 'Determine where the teacher vanished.',
                'quest_ids' => ['tok-find-the-missing-teacher'],
                'asset_references' => [],
                'gates' => [],
              ]],
            ]],
            'linked_quests' => [
              'tok-find-the-missing-teacher' => [
                'quest_id' => 'tok-find-the-missing-teacher',
                'chapter_id' => 'magaambya-campus',
                'scene_id' => 'missing-teacher',
                'status' => 'available',
              ],
            ],
            'questline' => [
              'primary_quest_id' => 'tok-find-the-missing-teacher',
              'ordered_quest_ids' => ['tok-find-the-missing-teacher'],
              'quest_nodes' => [[
                'quest_id' => 'tok-find-the-missing-teacher',
                'chapter_id' => 'magaambya-campus',
                'scene_id' => 'missing-teacher',
                'status' => 'available',
                'unlocks_after' => [],
                'unlocks_to' => [],
                'unlock_condition' => 'initially_available',
              ]],
            ],
            'asset_references' => [],
            'contacts' => [],
          ],
        ]];
      }

      protected function loadCampaignStorylineContactItems(int $campaign_id): array {
        return [[
          'storyline_id' => 'threshold-of-knowledge',
          'name' => 'Threshold of Knowledge',
          'lead_location' => [
            'id' => 'magaambya_gate',
            'label' => 'Magaambya Gate',
          ],
          'broker' => [
            'entity_id' => 'npc_tavern_keeper',
            'display_name' => 'Eldric',
          ],
          'quest_giver' => [
            'entity_id' => 'venture-captain-nhyira',
            'display_name' => 'Venture-Captain Nhyira',
            'notes' => 'She keeps the campus watch roster.',
          ],
        ]];
      }
    };

    $tree = $service->buildQuestManagementTree(70, [[
      'quest_id' => 'tok-find-the-missing-teacher_70_abc',
      'quest_key' => 'tok-find-the-missing-teacher',
      'source_template_id' => 'tok-find-the-missing-teacher',
      'quest_name' => 'Find the Missing Teacher',
      'title' => 'Find the Missing Teacher',
      'status' => 'active',
      'current_phase' => 1,
      'generated_objectives' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'identify_last_known_location',
          'type' => 'investigate',
          'description' => 'Determine where the teacher disappeared.',
          'completed' => FALSE,
          'target' => 'Magaambya Campus',
          'children' => [[
            'objective_id' => 'question_the_gate_wardens',
            'type' => 'investigate',
            'description' => 'Question the gate wardens.',
            'completed' => FALSE,
            'target' => 'Gate Wardens',
          ]],
        ]],
      ]],
      'objective_states' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'identify_last_known_location',
          'type' => 'investigate',
          'description' => 'Determine where the teacher disappeared.',
          'completed' => FALSE,
          'target' => 'Magaambya Campus',
          'children' => [[
            'objective_id' => 'question_the_gate_wardens',
            'type' => 'investigate',
            'description' => 'Question the gate wardens.',
            'completed' => FALSE,
            'target' => 'Gate Wardens',
          ]],
        ]],
      ]],
      'generated_rewards' => ['xp' => 40],
      'quest_data' => ['difficulty' => 'moderate'],
      'location_id' => 'magaambya_gate',
      'storyline' => [
        'storyline_id' => 'threshold-of-knowledge',
        'chapter_id' => 'magaambya-campus',
        'scene_id' => 'missing-teacher',
      ],
    ]], [], 'magaambya_gate');

    $quest_giver_branch = array_values(array_filter($tree, static fn(array $npc): bool => ($npc['npc_id'] ?? '') === 'venture-captain-nhyira'));
    $this->assertCount(1, $quest_giver_branch);
    $this->assertSame('Venture-Captain Nhyira', $quest_giver_branch[0]['npc_name']);
    $this->assertSame('Magaambya Gate', $quest_giver_branch[0]['location']['label']);
    $this->assertCount(1, $quest_giver_branch[0]['storylines']);
    $this->assertSame('Threshold of Knowledge', $quest_giver_branch[0]['storylines'][0]['name']);
    $this->assertCount(1, $quest_giver_branch[0]['storylines'][0]['quests']);
    $this->assertSame('Find the Missing Teacher', $quest_giver_branch[0]['storylines'][0]['quests'][0]['quest_name']);
    $this->assertCount(1, $quest_giver_branch[0]['storylines'][0]['quests'][0]['objectives']);
    $this->assertSame(
      'Determine where the teacher disappeared.',
      $quest_giver_branch[0]['storylines'][0]['quests'][0]['objectives'][0]['description']
    );
    $this->assertCount(1, $quest_giver_branch[0]['storylines'][0]['quests'][0]['objectives'][0]['children']);
    $this->assertSame(
      'Complete all nested objectives.',
      $quest_giver_branch[0]['storylines'][0]['quests'][0]['objectives'][0]['completion_criteria']['description']
    );
  }

  /**
   * Verifies storyline quest journal guidance prefers the authored scene over a
   * generic quest-row location id.
   */
  public function testBuildQuestManagementTreePrefersStorylineSceneOverGenericLocationId(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      protected function loadCampaignStorylineRows(int $campaign_id): array {
        return [[
          'storyline_id' => 'torment-and-legacy',
          'template_id' => 'torment-and-legacy',
          'name' => 'Torment and Legacy',
          'status' => 'active',
          'priority' => 100,
          'current_chapter_id' => 'onboarding',
          'current_scene_id' => 'briefing',
          'storyline_data' => [
            'storyline_type' => 'questline',
            'metadata' => [
              'goal' => 'Accept the mission.',
            ],
            'chapters' => [[
              'chapter_id' => 'onboarding',
              'name' => 'Onboarding',
              'summary' => 'Introduce the opening mission.',
              'quest_ids' => [],
              'asset_references' => [],
              'gates' => [],
              'scenes' => [[
                'scene_id' => 'briefing',
                'name' => 'Adventure Briefing',
                'summary' => 'Meet Venture-Captain Celia Arvanxi for the mission briefing.',
                'quest_ids' => ['tal-accept-the-mission'],
                'asset_references' => [],
                'gates' => [],
              ]],
            ]],
            'linked_quests' => [
              'tal-accept-the-mission' => [
                'quest_id' => 'tal-accept-the-mission',
                'chapter_id' => 'onboarding',
                'scene_id' => 'briefing',
                'status' => 'active',
              ],
            ],
            'questline' => [
              'primary_quest_id' => 'tal-accept-the-mission',
              'ordered_quest_ids' => ['tal-accept-the-mission'],
              'quest_nodes' => [[
                'quest_id' => 'tal-accept-the-mission',
                'chapter_id' => 'onboarding',
                'scene_id' => 'briefing',
                'status' => 'active',
                'unlocks_after' => [],
                'unlocks_to' => [],
                'unlock_condition' => 'initially_available',
              ]],
            ],
            'asset_references' => [],
            'contacts' => [[
              'contact_id' => 'tal-mission-handler-contact',
              'entity_type' => 'npc_template',
              'entity_id' => 'tal-mission-handler',
              'role' => 'quest_giver',
              'display_name' => 'Venture-Captain Celia Arvanxi',
              'relationship_state' => [
                'chapter_id' => 'onboarding',
                'scene_id' => 'briefing',
              ],
            ]],
          ],
        ]];
      }

      protected function loadCampaignStorylineContactItems(int $campaign_id): array {
        return [[
          'storyline_id' => 'torment-and-legacy',
          'name' => 'Torment and Legacy',
          'lead_location' => [
            'id' => 'tavern_entrance',
            'label' => 'Tavern Entrance',
          ],
          'quest_giver' => [
            'entity_id' => 'tal-mission-handler',
            'display_name' => 'Venture-Captain Celia Arvanxi',
            'notes' => 'Celia briefs the party on the opening mission.',
          ],
        ]];
      }
    };

    $tree = $service->buildQuestManagementTree(82, [[
      'quest_id' => 'tal-accept-the-mission_82_314',
      'quest_key' => 'tal-accept-the-mission',
      'source_template_id' => 'tal-accept-the-mission',
      'quest_name' => 'Accept the Mission',
      'title' => 'Accept the Mission',
      'status' => 'active',
      'current_phase' => 1,
      'generated_objectives' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'accept_demo_briefing',
          'type' => 'interact',
          'description' => 'Hear the mission briefing and commit the party to the adventure.',
          'completed' => FALSE,
          'target' => 'tal-mission-handler',
          'completion_criteria' => [
            'kind' => 'flag',
            'metric' => 'completed',
            'description' => 'Mark this objective complete.',
            'required_value' => TRUE,
          ],
        ]],
      ]],
      'objective_states' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'accept_demo_briefing',
          'type' => 'interact',
          'description' => 'Hear the mission briefing and commit the party to the adventure.',
          'completed' => FALSE,
          'target' => 'tal-mission-handler',
          'completion_criteria' => [
            'kind' => 'flag',
            'metric' => 'completed',
            'description' => 'Mark this objective complete.',
            'required_value' => TRUE,
          ],
        ]],
      ]],
      'generated_rewards' => [],
      'quest_data' => [],
      'location_id' => 'tavern_entrance',
      'storyline' => [
        'storyline_id' => 'torment-and-legacy',
        'chapter_id' => 'onboarding',
        'scene_id' => 'briefing',
      ],
    ]], [], 'tavern_entrance');

    $quest_giver_branch = array_values(array_filter($tree, static fn(array $npc): bool => ($npc['npc_id'] ?? '') === 'tal-mission-handler'));
    $this->assertCount(1, $quest_giver_branch);
    $quest = $quest_giver_branch[0]['storylines'][0]['quests'][0] ?? [];
    $objective = $quest['objectives'][0] ?? [];

    $this->assertSame('Adventure Briefing', $quest['location']['label'] ?? NULL);
    $this->assertSame('Adventure Briefing', $objective['location']['label'] ?? NULL);
    $this->assertSame(
      'Speak with or interact with Venture-Captain Celia Arvanxi at Adventure Briefing.',
      $objective['next_step'] ?? NULL
    );
  }

  /**
   * Verifies interact objectives fail closed when a storyline contact has no
   * canonical location anchor instead of inheriting a generic fallback location.
   */
  public function testBuildQuestManagementObjectivesDoNotInventContactLocationFromFallback(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      public function exposedBuildQuestManagementObjectives(
        array $quest,
        array $fallback_location,
        bool $blocked,
        ?string $current_location_id,
        array $storyline_contacts
      ): array {
        return $this->buildQuestManagementObjectives($quest, $fallback_location, $blocked, $current_location_id, $storyline_contacts);
      }
    };

    $objectives = $service->exposedBuildQuestManagementObjectives([
      'quest_id' => 'mystery_briefing_82_314',
      'quest_name' => 'Mystery Briefing',
      'status' => 'active',
      'current_phase' => 1,
      'generated_objectives' => [],
      'objective_states' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'meet_mystery_contact',
          'type' => 'interact',
          'description' => 'Meet the hidden contact.',
          'target' => 'hidden-contact',
          'completed' => FALSE,
        ]],
      ]],
    ], [
      'id' => 'tavern_entrance',
      'label' => 'Tavern Entrance',
    ], FALSE, 'tavern_entrance', [[
      'entity_id' => 'hidden-contact',
      'display_name' => 'Hidden Contact',
      'relationship_state' => [],
    ]]);

    $this->assertCount(1, $objectives);
    $this->assertNull($objectives[0]['location']['id']);
    $this->assertNull($objectives[0]['location']['label']);
    $this->assertSame('Speak with or interact with Hidden Contact.', $objectives[0]['next_step']);
  }

  /**
   * Verifies numeric giver_npc_id values resolve to campaign character names.
   */
  public function testBuildQuestManagementTreeResolvesStandaloneQuestgiverIdsToNames(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      protected function loadCampaignStorylineRows(int $campaign_id): array {
        return [];
      }

      protected function loadCampaignStorylineContactItems(int $campaign_id): array {
        return [];
      }

      protected function loadCampaignCharacterReference(int $campaign_id, string $npc_reference): array {
        if ($campaign_id === 70 && $npc_reference === '264') {
          return [
            'id' => 264,
            'instance_id' => 'npc_tavern_keeper',
            'name' => 'Eldric',
            'location_type' => 'room',
            'location_ref' => 'tavern_entrance',
            'location_label' => 'Tavern Entrance',
          ];
        }

        return [];
      }
    };

    $tree = $service->buildQuestManagementTree(70, [], [[
      'quest_id' => 'tavern_storyline_leads_70_abc',
      'quest_key' => 'tavern_storyline_leads',
      'source_template_id' => 'tavern_storyline_leads',
      'quest_name' => 'Gather Storyline Leads in the Tavern',
      'title' => 'Gather Storyline Leads in the Tavern',
      'status' => 'available',
      'current_phase' => 1,
      'generated_objectives' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'speak_with_eldric',
          'type' => 'interact',
          'description' => 'Speak with Eldric to gather leads.',
          'completed' => FALSE,
          'target' => 'Eldric',
          'completion_criteria' => [
            'kind' => 'flag',
            'metric' => 'completed',
            'description' => 'Mark this objective complete.',
            'required_value' => TRUE,
          ],
        ]],
      ]],
      'objective_states' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'speak_with_eldric',
          'type' => 'interact',
          'description' => 'Speak with Eldric to gather leads.',
          'completed' => FALSE,
          'target' => 'Eldric',
          'completion_criteria' => [
            'kind' => 'flag',
            'metric' => 'completed',
            'description' => 'Mark this objective complete.',
            'required_value' => TRUE,
          ],
        ]],
      ]],
      'generated_rewards' => [],
      'quest_data' => [
        'variables' => [
          'giver_npc_id' => 264,
        ],
      ],
      'location_id' => 'tavern_entrance',
      'storyline' => [
        'storyline_id' => NULL,
        'chapter_id' => NULL,
        'scene_id' => NULL,
      ],
    ]], 'tavern_entrance');

    $eldric_branch = array_values(array_filter($tree, static fn(array $npc): bool => ($npc['npc_id'] ?? '') === '264'));
    $this->assertCount(1, $eldric_branch);
    $this->assertSame('Eldric', $eldric_branch[0]['npc_name']);
    $this->assertSame('Tavern Entrance', $eldric_branch[0]['location']['label']);
    $this->assertCount(1, $eldric_branch[0]['storylines']);
    $this->assertSame('Standalone Quests', $eldric_branch[0]['storylines'][0]['name']);
  }

  /**
   * Verifies undiscovered future storyline quest nodes stay hidden.
   */
  public function testBuildQuestManagementTreeHidesUndiscoveredStorylineQuestPlaceholders(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      protected function loadCampaignStorylineRows(int $campaign_id): array {
        return [[
          'storyline_id' => 'threshold-of-knowledge',
          'template_id' => 'threshold-of-knowledge',
          'name' => 'Threshold of Knowledge',
          'status' => 'active',
          'priority' => 100,
          'current_chapter_id' => 'magaambya-campus',
          'current_scene_id' => 'missing-teacher',
          'storyline_data' => [
            'storyline_type' => 'questline',
            'metadata' => [
              'goal' => 'Find the missing teacher.',
            ],
            'unlocked_chapter_ids' => ['magaambya-campus'],
            'unlocked_scene_ids' => ['missing-teacher'],
            'chapters' => [[
              'chapter_id' => 'magaambya-campus',
              'name' => 'Magaambya Campus',
              'summary' => 'Search the campus for clues.',
              'scenes' => [[
                'scene_id' => 'missing-teacher',
                'name' => 'Missing Teacher',
                'summary' => 'Determine where the teacher vanished.',
              ], [
                'scene_id' => 'forbidden-wing',
                'name' => 'Forbidden Wing',
                'summary' => 'Search the forbidden wing for evidence.',
              ]],
            ]],
            'linked_quests' => [
              'tok-find-the-missing-teacher' => [
                'quest_id' => 'tok-find-the-missing-teacher',
                'chapter_id' => 'magaambya-campus',
                'scene_id' => 'missing-teacher',
                'status' => 'active',
              ],
              'tok-search-the-wing' => [
                'quest_id' => 'tok-search-the-wing',
                'chapter_id' => 'magaambya-campus',
                'scene_id' => 'forbidden-wing',
                'status' => 'available',
              ],
            ],
            'questline' => [
              'primary_quest_id' => 'tok-find-the-missing-teacher',
              'ordered_quest_ids' => ['tok-find-the-missing-teacher', 'tok-search-the-wing'],
              'quest_nodes' => [[
                'quest_id' => 'tok-find-the-missing-teacher',
                'chapter_id' => 'magaambya-campus',
                'scene_id' => 'missing-teacher',
                'status' => 'active',
                'unlocks_after' => [],
              ], [
                'quest_id' => 'tok-search-the-wing',
                'chapter_id' => 'magaambya-campus',
                'scene_id' => 'forbidden-wing',
                'status' => 'available',
                'unlocks_after' => ['tok-find-the-missing-teacher'],
              ]],
            ],
            'asset_references' => [],
            'contacts' => [],
          ],
        ]];
      }

      protected function loadCampaignStorylineContactItems(int $campaign_id): array {
        return [[
          'storyline_id' => 'threshold-of-knowledge',
          'quest_giver' => [
            'entity_id' => 'venture-captain-nhyira',
            'display_name' => 'Venture-Captain Nhyira',
          ],
          'lead_location' => [
            'id' => 'magaambya_gate',
            'label' => 'Magaambya Gate',
          ],
        ]];
      }
    };

    $tree = $service->buildQuestManagementTree(70, [[
      'quest_id' => 'tok-find-the-missing-teacher_70_abc',
      'quest_key' => 'tok-find-the-missing-teacher',
      'source_template_id' => 'tok-find-the-missing-teacher',
      'quest_name' => 'Find the Missing Teacher',
      'title' => 'Find the Missing Teacher',
      'status' => 'active',
      'current_phase' => 1,
      'generated_objectives' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'identify_last_known_location',
          'type' => 'investigate',
          'description' => 'Determine where the teacher disappeared.',
          'completed' => FALSE,
          'revealed' => TRUE,
        ]],
      ]],
      'objective_states' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'identify_last_known_location',
          'type' => 'investigate',
          'description' => 'Determine where the teacher disappeared.',
          'completed' => FALSE,
          'revealed' => TRUE,
        ]],
      ]],
      'generated_rewards' => [],
      'quest_data' => [],
      'location_id' => 'magaambya_gate',
      'storyline' => [
        'storyline_id' => 'threshold-of-knowledge',
        'chapter_id' => 'magaambya-campus',
        'scene_id' => 'missing-teacher',
      ],
    ]], [], 'magaambya_gate');

    $quests = $tree[0]['storylines'][0]['quests'] ?? [];
    $this->assertCount(1, $quests);
    $this->assertSame('Find the Missing Teacher', $quests[0]['quest_name']);
  }

  /**
   * Verifies the player journal matches authored chapter/scene order and only
   * exposes quests in the current or unlocked scenes as scenes activate.
   */
  public function testBuildQuestManagementTreePreservesAuthoredSceneOrderAndVisibilityAcrossActivation(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      public array $storyline_row = [];

      protected function loadCampaignStorylineRows(int $campaign_id): array {
        return [$this->storyline_row];
      }

      protected function loadCampaignStorylineContactItems(int $campaign_id): array {
        return [[
          'storyline_id' => 'harbor-vault',
          'quest_giver' => [
            'entity_id' => 'harbor-master',
            'display_name' => 'Harbor Master',
          ],
          'lead_location' => [
            'id' => 'harbor_gate',
            'label' => 'Harbor Gate',
          ],
        ]];
      }
    };

    $service->storyline_row = [
      'storyline_id' => 'harbor-vault',
      'template_id' => 'harbor-vault',
      'name' => 'Harbor Vault',
      'status' => 'active',
      'priority' => 100,
      'current_chapter_id' => 'chapter-harbor',
      'current_scene_id' => 'scene-dock',
      'storyline_data' => [
        'storyline_type' => 'questline',
        'metadata' => ['goal' => 'Recover the harbor vault key.'],
        'unlocked_chapter_ids' => ['chapter-harbor'],
        'unlocked_scene_ids' => ['scene-dock'],
        'chapters' => [[
          'chapter_id' => 'chapter-harbor',
          'name' => 'The Harbor',
          'summary' => 'Search the docks and market.',
          'scenes' => [[
            'scene_id' => 'scene-dock',
            'name' => 'The Docks',
            'summary' => 'Question the dockworkers.',
            'gates' => [['trigger_type' => 'storyline_entry', 'progression_gate' => 'Begin the storyline']],
          ], [
            'scene_id' => 'scene-market',
            'name' => 'The Market',
            'summary' => 'Track the key seller.',
            'gates' => [['trigger_type' => 'previous_scene_complete', 'progression_gate' => 'Complete the previous scene']],
          ]],
        ], [
          'chapter_id' => 'chapter-vault',
          'name' => 'The Vault',
          'summary' => 'Open the buried vault.',
          'scenes' => [[
            'scene_id' => 'scene-vault',
            'name' => 'The Vault',
            'summary' => 'Enter the vault.',
            'gates' => [['trigger_type' => 'previous_scene_complete', 'progression_gate' => 'Complete the previous scene']],
          ]],
        ]],
        'linked_quests' => [
          'q-dock' => ['quest_id' => 'q-dock', 'chapter_id' => 'chapter-harbor', 'scene_id' => 'scene-dock', 'status' => 'active'],
          'q-market' => ['quest_id' => 'q-market', 'chapter_id' => 'chapter-harbor', 'scene_id' => 'scene-market', 'status' => 'available'],
          'q-vault' => ['quest_id' => 'q-vault', 'chapter_id' => 'chapter-vault', 'scene_id' => 'scene-vault', 'status' => 'available'],
        ],
        'questline' => [
          'primary_quest_id' => 'q-dock',
          'ordered_quest_ids' => ['q-dock', 'q-market', 'q-vault'],
          'quest_nodes' => [[
            'quest_id' => 'q-dock',
            'chapter_id' => 'chapter-harbor',
            'scene_id' => 'scene-dock',
            'status' => 'active',
            'unlocks_after' => [],
          ], [
            'quest_id' => 'q-market',
            'chapter_id' => 'chapter-harbor',
            'scene_id' => 'scene-market',
            'status' => 'available',
            'unlocks_after' => ['q-dock'],
          ], [
            'quest_id' => 'q-vault',
            'chapter_id' => 'chapter-vault',
            'scene_id' => 'scene-vault',
            'status' => 'available',
            'unlocks_after' => ['q-market'],
          ]],
        ],
        'asset_references' => [],
        'contacts' => [],
      ],
    ];

    $quest_entry = static function (string $key, string $runtime_id, string $name, string $chapter_id, string $scene_id, string $status): array {
      return [
        'quest_id' => $runtime_id,
        'quest_key' => $key,
        'source_template_id' => $key,
        'quest_name' => $name,
        'title' => $name,
        'status' => $status,
        'current_phase' => 1,
        'generated_objectives' => [],
        'objective_states' => [],
        'generated_rewards' => [],
        'quest_data' => [],
        'location_id' => 'harbor_gate',
        'storyline' => [
          'storyline_id' => 'harbor-vault',
          'chapter_id' => $chapter_id,
          'scene_id' => $scene_id,
        ],
      ];
    };

    $before = $service->buildQuestManagementTree(
      70,
      [$quest_entry('q-dock', 'q-dock_70_1', 'Secure the Docks', 'chapter-harbor', 'scene-dock', 'active')],
      [],
      'harbor_gate'
    );

    $storyline = $before[0]['storylines'][0] ?? [];
    $this->assertSame(['The Harbor', 'The Vault'], array_column($storyline['chapters'], 'name'));
    $this->assertSame(['The Docks', 'The Market'], array_column($storyline['chapters'][0]['scenes'], 'name'));
    $this->assertSame(['The Vault'], array_column($storyline['chapters'][1]['scenes'], 'name'));
    $this->assertSame(['Secure the Docks'], array_column($storyline['quests'], 'quest_name'));
    $this->assertSame('The Docks', $storyline['quests'][0]['location']['label'] ?? NULL);

    $service->storyline_row['current_scene_id'] = 'scene-market';
    $service->storyline_row['storyline_data']['unlocked_scene_ids'] = ['scene-dock', 'scene-market'];
    $service->storyline_row['storyline_data']['linked_quests']['q-dock']['status'] = 'completed';
    $service->storyline_row['storyline_data']['linked_quests']['q-market']['status'] = 'active';
    $service->storyline_row['storyline_data']['questline']['quest_nodes'][0]['status'] = 'completed';
    $service->storyline_row['storyline_data']['questline']['quest_nodes'][1]['status'] = 'active';

    $after = $service->buildQuestManagementTree(
      70,
      [$quest_entry('q-market', 'q-market_70_2', 'Track the Key Seller', 'chapter-harbor', 'scene-market', 'active')],
      [],
      'harbor_gate'
    );

    $storyline_after = $after[0]['storylines'][0] ?? [];
    $this->assertSame(['The Harbor', 'The Vault'], array_column($storyline_after['chapters'], 'name'));
    $this->assertSame(['The Docks', 'The Market'], array_column($storyline_after['chapters'][0]['scenes'], 'name'));
    $this->assertSame(['The Docks', 'Track the Key Seller'], array_column($storyline_after['quests'], 'quest_name'));
    $this->assertSame('The Market', $storyline_after['quests'][1]['location']['label'] ?? NULL);
    $this->assertNotContains('Enter the Vault', array_column($storyline_after['quests'], 'quest_name'));
  }

  /**
   * Verifies placeholder quest objectives include explicit dependency lists.
   */
  public function testBuildStorylineQuestPlaceholderEntryIncludesDependsOnField(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      public function exposedBuildStorylineQuestPlaceholderEntry(
        string $quest_node_id,
        array $quest_node,
        array $linked_quest,
        array $scene_index,
        array $lead_location,
        bool $blocked,
        ?string $current_location_id,
        array $storyline_contacts = []
      ): array {
        return $this->buildStorylineQuestPlaceholderEntry(
          $quest_node_id,
          $quest_node,
          $linked_quest,
          $scene_index,
          $lead_location,
          $blocked,
          $current_location_id,
          $storyline_contacts
        );
      }
    };

    $entry = $service->exposedBuildStorylineQuestPlaceholderEntry(
      'tok-search-the-wing',
      [
        'quest_id' => 'tok-search-the-wing',
        'chapter_id' => 'magaambya-campus',
        'scene_id' => 'forbidden-wing',
        'status' => 'available',
      ],
      [
        'quest_id' => 'tok-search-the-wing',
        'chapter_id' => 'magaambya-campus',
        'scene_id' => 'forbidden-wing',
      ],
      [
        'forbidden-wing' => [
          'chapter_id' => 'magaambya-campus',
          'scene_id' => 'forbidden-wing',
          'name' => 'Forbidden Wing',
          'summary' => 'Search the forbidden wing for evidence.',
        ],
      ],
      [
        'id' => 'magaambya_gate',
        'label' => 'Magaambya Gate',
      ],
      FALSE,
      'magaambya_gate'
    );

    $this->assertArrayHasKey('depends_on', $entry['objectives'][0]);
    $this->assertSame([], $entry['objectives'][0]['depends_on']);
  }

  /**
   * Verifies unrevealed future objectives stay hidden while completed discovered
   * objectives remain visible.
   */
  public function testBuildQuestManagementTreeShowsOnlyRevealedObjectives(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      protected function loadCampaignStorylineRows(int $campaign_id): array {
        return [];
      }

      protected function loadCampaignStorylineContactItems(int $campaign_id): array {
        return [];
      }

      protected function loadCampaignCharacterReference(int $campaign_id, string $npc_reference): array {
        return [];
      }
    };

    $tree = $service->buildQuestManagementTree(70, [[
      'quest_id' => 'library_mystery_70_abc',
      'quest_key' => 'library_mystery',
      'source_template_id' => 'library_mystery',
      'quest_name' => 'Library Mystery',
      'title' => 'Library Mystery',
      'status' => 'active',
      'current_phase' => 1,
      'generated_objectives' => [],
      'objective_states' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'question_the_warden',
          'type' => 'investigate',
          'description' => 'Question the library warden.',
          'completed' => TRUE,
          'revealed' => TRUE,
        ]],
      ], [
        'phase' => 2,
        'objectives' => [[
          'objective_id' => 'search_the_hidden_archive',
          'type' => 'explore',
          'description' => 'Search the hidden archive.',
          'completed' => FALSE,
          'revealed' => FALSE,
        ]],
      ]],
      'generated_rewards' => [],
      'quest_data' => [
        'variables' => [
          'giver_npc_id' => 'quest_giver',
          'giver_name' => 'Archivist Selene',
        ],
      ],
      'location_id' => 'grandmas_house_library',
      'storyline' => [
        'storyline_id' => NULL,
        'chapter_id' => NULL,
        'scene_id' => NULL,
      ],
    ]], [], 'grandmas_house_library');

    $objectives = $tree[0]['storylines'][0]['quests'][0]['objectives'] ?? [];
    $this->assertCount(1, $objectives);
    $this->assertSame('question_the_warden', $objectives[0]['objective_id']);
    $this->assertTrue($objectives[0]['completed']);
  }

  /**
   * Verifies NPC quest-giver policies deterministically allow and deny template
   * issuance.
   */
  public function testQuestGiverPoliciesGateTemplatesAndStorylines(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);
    $state_validation->method('validateNpcQuestGiverPolicies')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      public function isAllowed(int $campaign_id, string $template_id, array $context): bool {
        return $this->isQuestTemplateAllowedForGiver($campaign_id, $template_id, $context);
      }

      public function policies(): array {
        return $this->getQuestGiverPolicies();
      }

      /**
       * Applies the same policy decision to a captured registry.
       */
      public function isAllowedCaptured(int $campaign_id, string $template_id, array $context, array $pin): bool {
        return $this->isQuestTemplateAllowedForGiver(
          $campaign_id, $template_id, $context, $this->requireStorylineQuestGiverPolicySource($pin),
        );
      }

      /**
       * Simulates a changed current registry.
       */
      public function replacePolicies(array $registry): void {
        $this->questGiverPolicyRegistry = $registry;
      }
    };

    $this->assertNotSame([], $service->policies());
    $this->assertTrue($service->isAllowed(70, 'tok-find-the-missing-teacher', [
      'giver_npc_id' => 'npc_tavern_keeper',
      'storyline_template_id' => 'threshold-of-knowledge',
    ]));
    $this->assertFalse($service->isAllowed(70, 'collect_spellbooks', [
      'giver_npc_id' => 'npc_tavern_keeper',
    ]));
    $this->assertFalse($service->isAllowed(70, 'tok-find-the-missing-teacher', [
      'giver_npc_id' => 'scholar_npc',
      'storyline_template_id' => 'threshold-of-knowledge',
    ]));
    $this->assertTrue($service->isAllowed(70, 'collect_spellbooks', [
      'giver_npc_id' => 'scholar_npc',
    ]));
    $this->assertTrue($service->isAllowed(70, 'collect_spellbooks', [
      'giver_npc_id' => 'npc_scholar_npc',
    ]));
    $pin = $service->describeStorylineQuestGiverPolicySource();
    $service->replacePolicies(['policies' => []]);
    $this->assertNotSame($pin['snapshot_hash'], $service->describeStorylineQuestGiverPolicySource()['snapshot_hash']);
    $context = ['giver_npc_id' => 'npc_tavern_keeper', 'storyline_template_id' => 'threshold-of-knowledge'];
    $this->assertFalse($service->isAllowed(70, 'tok-find-the-missing-teacher', $context));
    $this->assertTrue($service->isAllowedCaptured(70, 'tok-find-the-missing-teacher', $context, $pin));
    $this->assertFalse($service->isAllowedCaptured(70, 'collect_spellbooks', $context, $pin));
  }

  /**
   * Verifies room quest-association hints can hydrate missing item variables.
   */
  public function testBuildVariablesHydratesItemNameFromQuestAssociationHints(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      public function exposedBuildVariables(array $template, array $context, int $campaign_id = 0): array {
        return $this->buildVariables($template, $context, $campaign_id);
      }

      public function exposedResolveVariables(string $text, array $variables): string {
        return $this->resolveVariables($text, $variables);
      }

      protected function loadQuestAssociationContextHints(int $campaign_id, string $location_id, string $template_id, array $template = []): array {
        return $campaign_id === 85 && $location_id === 'tavern_entrance' && $template_id === 'collect_spellbooks'
          ? ['item_name' => 'Spellbooks']
          : [];
      }
    };

    $variables = $service->exposedBuildVariables([
      'template_id' => 'collect_spellbooks',
      'name' => 'Collect Lost {item_name}',
    ], [
      'location' => 'tavern_entrance',
    ], 85);

    $this->assertSame('Spellbooks', $variables['item_name']);
    $this->assertSame('Collect Lost Spellbooks', $service->exposedResolveVariables('Collect Lost {item_name}', $variables));
  }

  /**
   * Verifies collect objectives do not inherit the quest giver room as fact.
   */
  public function testCollectObjectivesDoNotInheritFallbackQuestLocation(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      public function exposedBuildQuestManagementObjectives(
        array $quest,
        array $fallback_location,
        bool $blocked,
        ?string $current_location_id
      ): array {
        return $this->buildQuestManagementObjectives($quest, $fallback_location, $blocked, $current_location_id);
      }
    };

    $objectives = $service->exposedBuildQuestManagementObjectives([
      'quest_id' => 'collect_spellbooks_70_abc',
      'quest_name' => 'Recover Lost Spellbooks',
      'status' => 'active',
      'current_phase' => 2,
      'generated_objectives' => [],
      'objective_states' => [[
        'phase' => 1,
        'objectives' => [[
          'objective_id' => 'collect_books',
          'type' => 'collect',
          'description' => 'Find and collect spellbooks',
          'item' => 'spellbooks',
          'current' => 0,
          'target_count' => 3,
          'completed' => FALSE,
        ]],
      ], [
        'phase' => 2,
        'objectives' => [[
          'objective_id' => 'return_books',
          'type' => 'interact',
          'description' => 'Return the books to Marta',
          'target' => 'scholar_npc',
          'completed' => FALSE,
          'revealed' => TRUE,
        ]],
      ]],
    ], [
      'id' => 'tavern_entrance',
      'label' => 'Tavern Entrance',
    ], FALSE, 'tavern_entrance');

    $this->assertCount(2, $objectives);
    $this->assertNull($objectives[0]['location']['id']);
    $this->assertNull($objectives[0]['location']['label']);
    $this->assertSame('unclear', $objectives[0]['access']['sort_bucket']);
    $this->assertSame('tavern_entrance', $objectives[1]['location']['id']);
    $this->assertSame('current', $objectives[1]['access']['sort_bucket']);
  }

  /**
   * Verifies destination validation uses the dungeon row matching context location.
   */
  public function testGetDungeonDataForContextUsesLocationScopedDungeonRow(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      public function exposedGetDungeonDataForContext(int $campaign_id, array $context): array {
        return $this->getDungeonDataForContext($campaign_id, $context);
      }

      protected function loadCampaignDungeonRows(int $campaign_id, ?string $dungeon_id = NULL): array {
        $rows = [
          [
            'dungeon_id' => 'onboarding',
            'dungeon_data' => json_encode([
              'rooms' => [
                ['room_id' => 'briefing', 'name' => 'Adventure Briefing'],
              ],
            ]),
            'updated' => 100,
          ],
          [
            'dungeon_id' => 'starter-map',
            'dungeon_data' => json_encode([
              'rooms' => [
                ['room_id' => 'tavern_entrance', 'name' => 'The Gilded Tankard'],
              ],
            ]),
            'updated' => 90,
          ],
        ];

        if ($dungeon_id !== NULL && trim($dungeon_id) !== '') {
          return array_values(array_filter($rows, static fn(array $row): bool => (string) ($row['dungeon_id'] ?? '') === trim($dungeon_id)));
        }

        return $rows;
      }
    };

    $dungeon_data = $service->exposedGetDungeonDataForContext(298, [
      'location' => 'tavern_entrance',
    ]);

    $this->assertSame('tavern_entrance', $dungeon_data['rooms'][0]['room_id']);
  }

  /**
   * Management normalization must preserve the primary district entry anchor.
   */
  public function testManagementEntryPointNormalizationPreservesPrimaryDistrict(): void {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $this->createMock(StateValidationService::class),
    ) extends QuestGeneratorService {
      public function normalizeEntryPoint(array $storyline_data): array {
        return $this->normalizeManagementStorylineEntryPoint($storyline_data);
      }
    };

    $base = [
      'chapters' => [['chapter_id' => 'chapter-1', 'scenes' => [['scene_id' => 'scene-1']]]],
      'contacts' => [],
      'asset_references' => [],
    ];
    $with_entry_point = $service->normalizeEntryPoint($base + [
      'metadata' => ['generated_outline' => [
        'entry_point' => ['primary_district_id' => 'district-entry'],
        'entry_dungeon' => ['district_id' => 'district-outline'],
      ]],
    ]);
    $this->assertSame(
      'district-entry',
      $with_entry_point['metadata']['generated_outline']['entry_point']['primary_district_id']
    );

    $from_outline = $service->normalizeEntryPoint($base + [
      'metadata' => ['generated_outline' => [
        'entry_point' => ['primary_chapter_id' => 'chapter-1', 'primary_scene_id' => 'scene-1'],
        'entry_dungeon' => ['district_id' => 'district-outline'],
      ]],
    ]);
    $this->assertSame(
      'district-outline',
      $from_outline['metadata']['generated_outline']['entry_point']['primary_district_id']
    );

    $from_assets = $service->normalizeEntryPoint(array_replace($base, [
      'asset_references' => [[
        'asset_type' => 'district',
        'asset_id' => 'district-asset',
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-1',
      ]],
      'metadata' => ['generated_outline' => [
        'entry_point' => ['primary_chapter_id' => 'chapter-1', 'primary_scene_id' => 'scene-1'],
      ]],
    ]));
    $this->assertSame(
      'district-asset',
      $from_assets['metadata']['generated_outline']['entry_point']['primary_district_id']
    );
  }

  /**
   * Verifies location-scoped destination validation fails when no dungeon matches.
   */
  public function testGetDungeonDataForContextFailsWhenLocationMissingFromCampaignDungeons(): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $state_validation = $this->createMock(StateValidationService::class);
    $state_validation->method('validateQuestSummary')->willReturn([
      'valid' => TRUE,
      'errors' => [],
    ]);

    $service = new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(NumberGenerationService::class),
      $state_validation
    ) extends QuestGeneratorService {
      public function exposedGetDungeonDataForContext(int $campaign_id, array $context): array {
        return $this->getDungeonDataForContext($campaign_id, $context);
      }

      protected function loadCampaignDungeonRows(int $campaign_id, ?string $dungeon_id = NULL): array {
        return [[
          'dungeon_id' => 'starter-map',
          'dungeon_data' => json_encode([
            'rooms' => [
              ['room_id' => 'tavern_entrance', 'name' => 'The Gilded Tankard'],
            ],
          ]),
          'updated' => 90,
        ]];
      }
    };

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('location "ltba-vault-entry"');

    $service->exposedGetDungeonDataForContext(298, [
      'location' => 'ltba-vault-entry',
    ]);
  }

}
