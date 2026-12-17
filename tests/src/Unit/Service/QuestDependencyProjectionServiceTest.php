<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\QuestDependencyProjectionService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 */
final class QuestDependencyProjectionServiceTest extends TestCase {

  public function testRocksFixtureProjectsOneMissingItemDefinitionForSevenRequired(): void {
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/quest_subsystem/rocks-shaped.json'), TRUE);
    $payload = $fixture['payload'];
    $service = new QuestDependencyProjectionService();

    $projection = $service->project($payload);
    $item_id = 'draft-11111111-1111-4111-8111-111111111111-item-a-collectible-rock';
    $requirement = $this->requirement($projection, 'item', $item_id);

    $this->assertSame('draft_spec_present', $requirement['state']);
    $this->assertTrue($requirement['states']['draft_spec_present']);
    $this->assertFalse($requirement['states']['missing_definition']);
    $this->assertFalse($requirement['states']['canonical_realization']);
    $this->assertSame(7, $requirement['states']['runtime_instances_required']);
    $this->assertSame(7, $requirement['runtime_instances_required']);
    $this->assertSame(7, $requirement['required_count']);
    $this->assertSame('items', $requirement['producer']);
    $this->assertSame('objects.items.generation_specs[0]', $requirement['draft_spec_path']);

    $objective_sources = array_values(array_filter(
      $requirement['sources'],
      static fn(array $source): bool => $source['source'] === 'objective',
    ));
    $this->assertCount(1, $objective_sources);
    $this->assertSame('available', $objective_sources[0]['task_id']);
    $this->assertSame('7', $objective_sources[0]['required']);
    $this->assertSame('process_flow.objective_completion_criteria[0]', $objective_sources[0]['path']);
    $this->assertSame(7, $objective_sources[0]['demand']);
    $this->assertTrue($objective_sources[0]['demand_valid']);
    $this->assertNull($objective_sources[0]['known_supply']);
    $this->assertSame('unknown', $objective_sources[0]['supply_status']);

    $this->requirement($projection, 'quest', 'available');
    $this->requirement($projection, 'scene', 'scene-collect-rocks');
    $this->assertSame([], $projection['findings']);

    $dependencies = $service->itemDependencies($payload);
    $this->assertArrayHasKey($item_id, $dependencies);
    $this->assertSame(7, $dependencies[$item_id]['required_count']);
    $by_source = [];
    foreach ($dependencies[$item_id]['required_by'] as $row) {
      $by_source[$row['source']] = $row;
    }
    $this->assertSame([
      'item' => $item_id,
      'task_id' => 'available',
      'objective_id' => 'draft-11111111-1111-4111-8111-111111111111-objective-collect-rocks',
      'required' => '7',
      'source' => 'objective',
    ], $by_source['objective']);
    $this->assertSame([
      'task_id' => 'available',
      'objective_id' => '',
      'required' => '',
      'source' => 'quest',
    ], $by_source['quest']);
  }

  public function testCanonicalAndMissingDefinitionsStayDistinctFromDraftSpecs(): void {
    $database = $this->databaseFixture([
      ['canonical-sword', 'item', 'Canonical Sword', '1.2.0'],
    ]);
    $definitions = new CanonicalDefinitionService($database, new DefinitionSchemaValidator());
    $service = new QuestDependencyProjectionService($definitions);
    $payload = $this->payload([
      'tasks' => [['task_id' => 'task-one', 'scene_id' => 'scene-one']],
      'objectives' => [
        [
          'objective_id' => 'obj-canonical',
          'task_id' => 'task-one',
          'type' => 'collect',
          'item_id' => 'canonical-sword',
          'required' => '2',
        ],
        [
          'objective_id' => 'obj-missing',
          'task_id' => 'task-one',
          'type' => 'collect',
          'item_id' => 'missing-relic',
          'required' => 3,
        ],
      ],
      'journal_entries' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
    ], [
      'items' => ['generation_specs' => [[
        'item_id' => 'canonical-sword',
        'purpose' => 'A canonical blade with a draft note.',
      ]]],
    ]);

    $projection = $service->project($payload);
    $canonical = $this->requirement($projection, 'item', 'canonical-sword');
    $this->assertSame('canonical_realization', $canonical['state']);
    $this->assertSame('1.2.0', $canonical['canonical_version']);
    $this->assertTrue($canonical['states']['canonical_realization']);
    $this->assertFalse($canonical['states']['draft_spec_present']);
    $this->assertTrue($canonical['draft_spec_present']);
    $this->assertFalse($canonical['states']['missing_definition']);
    $this->assertSame(2, $canonical['states']['runtime_instances_required']);

    $missing = $this->requirement($projection, 'item', 'missing-relic');
    $this->assertSame('missing_definition', $missing['state']);
    $this->assertTrue($missing['states']['missing_definition']);
    $this->assertFalse($missing['states']['draft_spec_present']);
    $this->assertFalse($missing['states']['canonical_realization']);
    $this->assertNull($missing['canonical_version']);
    $this->assertSame(3, $missing['runtime_instances_required']);
    $this->assertSame(3, $missing['required_count']);
    $this->assertSame('items', $missing['producer']);
  }

  public function testTypedDependenciesEffectsAffiliationsPrerequisitesAndRewards(): void {
    $service = new QuestDependencyProjectionService();
    $payload = $this->payload([
      'journal_entries' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
      'tasks' => [
        ['task_id' => 'task-one', 'scene_id' => 'scene-one'],
        [
          'task_id' => 'task-two',
          'scene_id' => 'scene-one',
          'unlocks_after' => ['task-one'],
          'approaches' => [
            [
              'approach_id' => 'approach-next',
              'target_task_id' => 'task-three',
              'rewards' => ['items' => [['item_id' => 'reward-item', 'quantity' => 2]]],
            ],
          ],
        ],
        ['task_id' => 'task-three', 'scene_id' => 'scene-one'],
      ],
      'objectives' => [
        ['objective_id' => 'obj-kill', 'task_id' => 'task-one', 'type' => 'kill', 'target' => 'npc-warden', 'required' => '1'],
        ['objective_id' => 'obj-room', 'task_id' => 'task-one', 'type' => 'investigate', 'location_id' => 'room-hall', 'required' => TRUE],
        ['objective_id' => 'obj-district', 'task_id' => 'task-one', 'type' => 'travel', 'location_id' => 'district-market', 'required' => TRUE],
      ],
      'branch_choices' => [[
        'decision_id' => 'decision-path',
        'source_task_id' => 'task-one',
        'choice_id' => 'choice-path',
        'label' => 'Take the path',
        'trigger' => 'on_complete',
        'approach_id' => 'approach-next',
        'effects' => [
          'environment' => [[
            'target_type' => 'room',
            'target_id' => 'room-hall',
            'effect' => 'reveal',
            'state_changes' => [],
          ]],
          'storyline' => [[
            'target_type' => 'scene',
            'target_id' => 'scene-one',
            'operation' => 'unlock',
            'effect' => 'reveal',
            'follow_up_required' => FALSE,
            'state_changes' => [],
          ]],
          'actors' => [[
            'actor_id' => 'npc-warden',
            'effect' => 'reveal',
            'state_changes' => [],
          ]],
        ],
      ]],
    ], [
      'items' => ['generation_specs' => [[
        'item_id' => 'reward-item',
        'purpose' => 'Reward: 25 gold and travel supplies.',
        'acquisition' => 'reward',
        'quest_id' => 'task-one',
      ]]],
      'actors' => ['generation_specs' => [[
        'actor_id' => 'npc-warden',
        'scene_id' => 'scene-one',
        'affiliations' => [['institution_id' => 'guild-one']],
      ]]],
      'rooms' => ['generation_specs' => [['room_id' => 'room-hall']]],
      'dungeons' => ['generation_specs' => [['dungeon_id' => 'district-market']]],
      'institutions' => [[
        'institution_id' => 'guild-one',
        'domain' => 'organization',
        'name' => 'Guild',
      ]],
    ]);

    $projection = $service->project($payload);
    $this->assertSame([], $projection['findings']);

    $actor = $this->requirement($projection, 'actor', 'npc-warden');
    $this->assertSame(1, $actor['runtime_instances_required']);
    $this->assertSame('actors', $actor['producer']);
    $sources = array_column($actor['sources'], NULL, 'source');
    $this->assertArrayHasKey('objective', $sources);
    $this->assertArrayHasKey('effect', $sources);
    $this->assertFalse($sources['effect']['runtime']);

    $room = $this->requirement($projection, 'room', 'room-hall');
    $this->assertSame(1, $room['runtime_instances_required']);
    $this->assertSame('rooms', $room['producer']);
    $district = $this->requirement($projection, 'district', 'district-market');
    $this->assertSame(1, $district['runtime_instances_required']);
    $this->assertSame('districts', $district['producer']);
    $scene = $this->requirement($projection, 'scene', 'scene-one');
    $this->assertSame('scenes', $scene['producer']);
    $this->assertCount(1, array_filter($scene['sources'], static fn(array $s): bool => $s['source'] === 'effect'));
    $institution = $this->requirement($projection, 'institution', 'guild-one');
    $this->assertSame('institutions', $institution['producer']);
    $this->assertFalse($institution['sources'][0]['runtime']);

    $reward = $this->requirement($projection, 'item', 'reward-item');
    $this->assertSame(3, $reward['runtime_instances_required']);
    $reward_sources = array_values(array_filter($reward['sources'], static fn(array $s): bool => $s['source'] === 'reward'));
    $this->assertCount(2, $reward_sources);
    $texts = array_values(array_filter(array_column($reward_sources, 'reward_text')));
    $this->assertCount(1, $texts);
    $this->assertSame('25 gold', trim(preg_replace('/^.*?(\d+\s+gold).*$/i', '$1', $texts[0])));

    $prereq_sources = array_values(array_filter(
      $this->requirement($projection, 'quest', 'task-one')['sources'],
      static fn(array $s): bool => $s['source'] === 'prerequisite',
    ));
    $this->assertCount(2, $prereq_sources);
    $predecessors = array_column($prereq_sources, 'task_id');
    sort($predecessors);
    $this->assertSame(['task-three', 'task-two'], $predecessors);
    $owners = array_column($prereq_sources, 'owner_id');
    sort($owners);
    $this->assertSame(['choice-path', 'task-two'], $owners);
    $approach_prereqs = array_values(array_filter(
      $this->requirement($projection, 'quest', 'task-two')['sources'],
      static fn(array $s): bool => $s['source'] === 'prerequisite',
    ));
    $this->assertCount(1, $approach_prereqs);
    $this->assertSame(['approach-next'], array_column($approach_prereqs, 'owner_id'));
    $this->assertSame(['task-three'], array_column($approach_prereqs, 'task_id'));

    $this->assertSame(['xp' => 60, 'gold' => 0, 'items' => []], $service->questRewards($payload, 'task-two'));
    $this->assertSame(['xp' => 60, 'gold' => 0, 'items' => [['item_id' => 'reward-item', 'quantity' => 1]]], $service->questRewards($payload, 'task-one'));
    $this->assertSame(
      ['completed_quests' => [
        StorylineQuestRecordBuilder::scopedQuestId('storyline-synthetic', 'task-one'),
        StorylineQuestRecordBuilder::scopedQuestId('storyline-synthetic', 'task-two'),
      ]],
      $service->questPrerequisites($payload, 'task-three', 'storyline-synthetic'),
    );
    $this->assertSame(
      ['completed_quests' => ['task-one', 'task-two']],
      $service->questPrerequisites($payload, 'task-three'),
    );
    $this->assertSame([], $service->questPrerequisites($payload, 'task-one', 'storyline-synthetic'));
  }

  public function testMalformedAndNonCountableDemandsProduceFindingsWithoutCounting(): void {
    $service = new QuestDependencyProjectionService();
    $payload = $this->payload([
      'tasks' => [['task_id' => 'task-one', 'scene_id' => 'scene-one']],
      'objectives' => [
        ['objective_id' => 'obj-malformed', 'task_id' => 'task-one', 'type' => 'collect', 'item_id' => 'item-malformed', 'required' => 'seven'],
        ['objective_id' => 'obj-zero', 'task_id' => 'task-one', 'type' => 'collect', 'item_id' => 'item-zero', 'required' => 0],
        ['objective_id' => 'obj-false', 'task_id' => 'task-one', 'type' => 'collect', 'item_id' => 'item-false', 'required' => FALSE],
        ['objective_id' => 'obj-talk-count', 'task_id' => 'task-one', 'type' => 'talk', 'target' => 'npc-talker', 'required' => '2'],
        ['objective_id' => 'obj-actor-count', 'task_id' => 'task-one', 'type' => 'kill', 'target' => 'npc-many', 'required' => '3'],
        ['objective_id' => 'obj-actor-count-declared', 'task_id' => 'task-one', 'type' => 'kill', 'target' => 'npc-squad', 'required' => '3'],
      ],
      'journal_entries' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
    ], [
      'actors' => ['generation_specs' => [
        ['actor_id' => 'npc-many'],
        ['actor_id' => 'npc-squad', 'quantity' => 3],
      ]],
    ]);

    $projection = $service->project($payload);
    $codes = array_column($projection['findings'], 'code');
    $this->assertContains('quest_dependency_demand_invalid', $codes);
    $this->assertTrue((bool) array_filter($codes, static fn(string $code): bool => $code === 'quest_dependency_demand_invalid'));
    $this->assertContains('quest_dependency_actor_count_metric_missing', $codes);
    $messages = implode('\n', array_column($projection['findings'], 'message'));
    $this->assertStringContainsString('quest_dependency_non_countable_quantity', $messages);

    foreach (['item-malformed', 'item-zero', 'item-false'] as $item_id) {
      $item = $this->requirement($projection, 'item', $item_id);
      $this->assertSame(0, $item['runtime_instances_required']);
      $this->assertSame(0, $item['required_count']);
      $this->assertFalse($item['sources'][0]['demand_valid']);
      $this->assertSame('invalid_demand', $item['sources'][0]['supply_status']);
    }
    $malformed_dependencies = $service->itemDependencies($payload);
    $this->assertSame(0, $malformed_dependencies['item-malformed']['required_count']);
    $this->assertSame('seven', $malformed_dependencies['item-malformed']['required_by'][0]['required']);
    $this->assertSame('false', $malformed_dependencies['item-false']['required_by'][0]['required']);

    $talker = $this->requirement($projection, 'actor', 'npc-talker');
    $this->assertSame(0, $talker['runtime_instances_required']);
    $many = $this->requirement($projection, 'actor', 'npc-many');
    $this->assertSame(0, $many['runtime_instances_required']);
    $squad = $this->requirement($projection, 'actor', 'npc-squad');
    $this->assertSame(3, $squad['runtime_instances_required']);
  }

  public function testParseDemandRejectsUnrecognizedValues(): void {
    $this->expectException(\UnexpectedValueException::class);
    QuestDependencyProjectionService::parseDemand('seven', 'task-one:obj-one');
  }

  public function testParseDemandRejectsNonCountableQuantity(): void {
    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('quest_dependency_non_countable_quantity');
    QuestDependencyProjectionService::parseDemand('3', 'task-one:obj-one', FALSE);
  }

  public function testInvalidApproachRewardQuantityReportsFindingWithoutSource(): void {
    $service = new QuestDependencyProjectionService();
    $payload = $this->payload([
      'tasks' => [[
        'task_id' => 'task-one',
        'scene_id' => 'scene-one',
        'approaches' => [[
          'approach_id' => 'approach-one',
          'rewards' => ['items' => [['item_id' => 'reward-item', 'quantity' => 'two']]],
        ]],
      ]],
      'journal_entries' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
    ]);
    $projection = $service->project($payload);
    $this->assertSame(['quest_dependency_reward_quantity_invalid'], array_column($projection['findings'], 'code'));
    $this->assertArrayNotHasKey('item:reward-item', $projection['requirements']);
  }

  private function requirement(array $projection, string $type, string $id): array {
    $key = $type . ':' . $id;
    $this->assertArrayHasKey($key, $projection['requirements'], 'Missing requirement ' . $key);
    return $projection['requirements'][$key];
  }

  private function payload(array $flow = [], array $objects = []): array {
    $base_objects = [
      'items' => ['generation_specs' => []],
      'actors' => ['generation_specs' => []],
      'rooms' => ['generation_specs' => []],
      'dungeons' => ['generation_specs' => []],
      'institutions' => [],
    ];
    return [
      'schema_version' => 'storyline-authoring-draft-v1',
      'storyline_id' => 'storyline-synthetic',
      'title' => 'Synthetic Quest',
      'process_flow' => $flow + [
        'tasks' => [],
        'objectives' => [],
        'branch_choices' => [],
        'journal_entries' => [],
      ],
      'objects' => array_replace_recursive($base_objects, $objects),
    ];
  }

  private function databaseFixture(array $registry_rows): SqliteConnection {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_id TEXT, content_type TEXT, name TEXT, version TEXT, schema_data TEXT)');
    foreach ($registry_rows as [$id, $type, $name, $version]) {
      $database->insert('dungeoncrawler_content_registry')->fields([
        'content_id' => $id,
        'content_type' => $type,
        'name' => $name,
        'version' => $version,
        'schema_data' => '{}',
      ])->execute();
    }
    return $database;
  }

}
