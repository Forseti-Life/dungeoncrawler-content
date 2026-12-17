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
    $this->assertSame([[
      'code' => 'objective_item_quantity_unspecified',
      'severity' => 'warning',
      'message' => 'objective_item_quantity_unspecified:' . $item_id . ':process_flow.objective_completion_criteria[0]',
      'item_id' => $item_id,
      'path' => 'process_flow.objective_completion_criteria[0]',
      'task_id' => 'available',
      'objective_id' => 'draft-11111111-1111-4111-8111-111111111111-objective-collect-rocks',
      'demand' => 7,
      'identity' => 'interchangeable',
    ]], $projection['findings']);

    $dependencies = $service->itemDependencies($payload);
    $this->assertArrayHasKey($item_id, $dependencies);
    $this->assertSame(7, $dependencies[$item_id]['required_count']);
    $this->assertSame(7, $dependencies[$item_id]['demand']);
    $this->assertSame('interchangeable', $dependencies[$item_id]['identity']);
    $this->assertTrue($dependencies[$item_id]['runtime_spawn']);
    $this->assertSame('unknown', $dependencies[$item_id]['supply_status']);
    $this->assertSame([
      'process_flow.objective_completion_criteria[0]',
      'objects.items.generation_specs[0].quest_id',
    ], $dependencies[$item_id]['referring_paths']);
    $this->assertSame([
      'action' => 'create_item',
      'item_id' => $item_id,
      'identity' => 'interchangeable',
      'demand' => 7,
      'purpose' => '',
      'task_id' => 'available',
      'objective_id' => 'draft-11111111-1111-4111-8111-111111111111-objective-collect-rocks',
      'referring_path' => 'process_flow.objective_completion_criteria[0]',
      'required_by' => $dependencies[$item_id]['required_by'],
    ], $dependencies[$item_id]['create_action']);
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
      'scenes' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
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
      'scenes' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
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
      'scenes' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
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

  public function testSevenDistinctRocksProjectSevenIdentityRequirements(): void {
    $service = new QuestDependencyProjectionService();
    $rock_ids = [];
    for ($index = 1; $index <= 7; $index++) {
      $rock_ids[] = 'rock-' . $index;
    }
    $payload = $this->payload([
      'tasks' => [['task_id' => 'task-rocks', 'scene_id' => 'scene-rocks']],
      'objectives' => [[
        'objective_id' => 'obj-seven-distinct-rocks',
        'task_id' => 'task-rocks',
        'type' => 'collect',
        'identity' => 'distinct',
        'required' => '7',
        'items' => array_map(static fn(string $id): array => ['item_id' => $id, 'quantity' => 1], $rock_ids),
      ]],
      'scenes' => [['scene_id' => 'scene-rocks', 'chapter_id' => 'chapter-rocks']],
    ]);

    $projection = $service->project($payload);
    $dependencies = $service->itemDependencies($payload);
    foreach ($rock_ids as $rock_id) {
      $requirement = $this->requirement($projection, 'item', $rock_id);
      $this->assertSame('distinct', $requirement['identity']);
      $this->assertSame(1, $requirement['required_count']);
      $this->assertSame(1, $requirement['runtime_instances_required']);
      $this->assertSame(1, $dependencies[$rock_id]['demand']);
      $this->assertSame('distinct', $dependencies[$rock_id]['create_action']['identity']);
      $this->assertSame('obj-seven-distinct-rocks', $dependencies[$rock_id]['create_action']['objective_id']);
    }
    $this->assertCount(7, $dependencies);
    $this->assertNotContains('quest_dependency_distinct_identity_missing', array_column($projection['findings'], 'code'));
  }

  public function testDistinctIdentityMismatchReportsFindingAndZeroesDemand(): void {
    $service = new QuestDependencyProjectionService();
    $payload = $this->payload([
      'tasks' => [['task_id' => 'task-one', 'scene_id' => 'scene-one']],
      'objectives' => [
        [
          'objective_id' => 'obj-single-distinct',
          'task_id' => 'task-one',
          'type' => 'collect',
          'identity' => 'distinct',
          'item_id' => 'rock-a',
          'required' => '2',
        ],
        [
          'objective_id' => 'obj-list-mismatch',
          'task_id' => 'task-one',
          'type' => 'collect',
          'identity' => 'distinct',
          'required' => '4',
          'items' => ['rock-b', 'rock-c'],
        ],
      ],
      'scenes' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
    ]);

    $projection = $service->project($payload);
    $mismatch = array_values(array_filter(
      $projection['findings'],
      static fn(array $finding): bool => $finding['code'] === 'quest_dependency_distinct_identity_missing',
    ));
    $this->assertCount(2, $mismatch);
    $this->assertSame([2, 4], array_column($mismatch, 'demand'));
    $this->assertSame([1, 2], array_column($mismatch, 'identities'));
    foreach (['rock-a', 'rock-b', 'rock-c'] as $rock_id) {
      $requirement = $this->requirement($projection, 'item', $rock_id);
      $this->assertSame(0, $requirement['runtime_instances_required']);
      $this->assertSame(0, $requirement['required_count']);
    }
  }

  public function testSharedExclusiveAndSimultaneousDemandAggregation(): void {
    $service = new QuestDependencyProjectionService();
    $branch_payload = $this->payload([
      'tasks' => [
        ['task_id' => 'task-root', 'scene_id' => 'scene-one'],
        ['task_id' => 'task-left', 'scene_id' => 'scene-one'],
        ['task_id' => 'task-right', 'scene_id' => 'scene-one'],
      ],
      'branch_choices' => [
        [
          'decision_id' => 'decision-gate',
          'source_task_id' => 'task-root',
          'choice_id' => 'left',
          'target_task_id' => 'task-left',
        ],
        [
          'decision_id' => 'decision-gate',
          'source_task_id' => 'task-root',
          'choice_id' => 'right',
          'target_task_id' => 'task-right',
        ],
      ],
      'objectives' => [
        ['objective_id' => 'obj-left', 'task_id' => 'task-left', 'type' => 'collect', 'item_id' => 'rock-shared', 'required' => '3'],
        ['objective_id' => 'obj-right', 'task_id' => 'task-right', 'type' => 'collect', 'item_id' => 'rock-shared', 'required' => '5'],
        ['objective_id' => 'obj-sim-a', 'task_id' => 'task-root', 'type' => 'collect', 'item_id' => 'rope', 'required' => '2'],
        ['objective_id' => 'obj-sim-b', 'task_id' => 'task-root', 'type' => 'collect', 'item_id' => 'rope', 'required' => '4'],
        ['objective_id' => 'obj-exclusive-a', 'task_id' => 'task-root', 'type' => 'collect', 'item_id' => 'rope-alt', 'required' => '2', 'exclusive_group' => 'route-choice'],
        ['objective_id' => 'obj-exclusive-b', 'task_id' => 'task-root', 'type' => 'collect', 'item_id' => 'rope-alt', 'required' => '3', 'exclusive_group' => 'route-choice'],
      ],
      'scenes' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
    ]);

    $branch_projection = $service->project($branch_payload);
    $shared_branch = $this->requirement($branch_projection, 'item', 'rock-shared');
    $this->assertSame(5, $shared_branch['runtime_instances_required']);
    $this->assertSame(6, $this->requirement($branch_projection, 'item', 'rope')['runtime_instances_required']);
    $this->assertSame(3, $this->requirement($branch_projection, 'item', 'rope-alt')['runtime_instances_required']);

    $reusable_payload = $branch_payload;
    $reusable_payload['process_flow']['objectives'][0]['shares_supply'] = TRUE;
    $reusable_payload['process_flow']['objectives'][1]['shares_supply'] = TRUE;
    $reusable_projection = $service->project($reusable_payload);
    $reusable = $this->requirement($reusable_projection, 'item', 'rock-shared');
    $this->assertSame(5, $reusable['runtime_instances_required']);
    $this->assertTrue($reusable['shared']);
    $this->assertSame(5, $service->itemDependencies($reusable_payload)['rock-shared']['demand']);

    $reusable_payload['process_flow']['objectives'][2]['shares_supply'] = TRUE;
    $reusable_payload['process_flow']['objectives'][3]['shares_supply'] = TRUE;
    $reusable_rope = $service->project($reusable_payload);
    $this->assertSame(4, $this->requirement($reusable_rope, 'item', 'rope')['runtime_instances_required']);
  }

  public function testSupplyFindingsAndNonRuntimeSpawnDemand(): void {
    $service = new QuestDependencyProjectionService();
    $payload = $this->payload([
      'tasks' => [['task_id' => 'task-one', 'scene_id' => 'scene-one']],
      'objectives' => [
        ['objective_id' => 'obj-missing', 'task_id' => 'task-one', 'type' => 'collect', 'item_id' => 'missing-rock', 'required' => '2'],
        ['objective_id' => 'obj-short', 'task_id' => 'task-one', 'type' => 'collect', 'item_id' => 'short-rock', 'required' => '4'],
        ['objective_id' => 'obj-authored', 'task_id' => 'task-one', 'type' => 'collect', 'item_id' => 'authored-rock', 'required' => '3', 'supply_source' => 'authored'],
      ],
      'scenes' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
    ], [
      'items' => ['generation_specs' => [
        ['item_id' => 'short-rock', 'quantity' => 2],
        ['item_id' => 'authored-rock', 'quantity' => 3],
      ]],
    ]);

    $projection = $service->project($payload);
    $codes = array_column($projection['findings'], 'code');
    $this->assertContains('objective_item_spec_missing', $codes);
    $this->assertContains('objective_item_quantity_insufficient', $codes);

    $missing = array_values(array_filter(
      $projection['findings'],
      static fn(array $finding): bool => $finding['code'] === 'objective_item_spec_missing',
    ))[0];
    $this->assertSame('error', $missing['severity']);
    $this->assertSame('missing-rock', $missing['item_id']);
    $this->assertSame(2, $missing['demand']);
    $this->assertSame('create_item', $missing['create_action']['action']);
    $this->assertSame('obj-missing', $missing['create_action']['objective_id']);

    $short = array_values(array_filter(
      $projection['findings'],
      static fn(array $finding): bool => $finding['code'] === 'objective_item_quantity_insufficient',
    ))[0];
    $this->assertSame('short-rock', $short['item_id']);
    $this->assertSame(4, $short['demand']);
    $this->assertSame(2, $short['known_supply']);

    $authored = $this->requirement($projection, 'item', 'authored-rock');
    $this->assertFalse($authored['runtime_spawn']);
    $this->assertSame(0, $authored['runtime_instances_required']);
    $this->assertSame(['authored'], $authored['supply_sources']);
    $this->assertFalse((bool) array_filter(
      $projection['findings'],
      static fn(array $finding): bool => ($finding['item_id'] ?? '') === 'authored-rock',
    ));
  }

  public function testNestedCollectObjectivesProjectWithInheritedTaskAndPaths(): void {
    $service = new QuestDependencyProjectionService();
    $payload = $this->payload([
      'tasks' => [['task_id' => 'task-nested', 'scene_id' => 'scene-one']],
      'objectives' => [[
        'objective_id' => 'obj-root',
        'task_id' => 'task-nested',
        'type' => 'sequence',
        'children' => [[
          'objective_id' => 'obj-child-rock',
          'type' => 'collect',
          'item_id' => 'nested-rock',
          'required' => '2',
        ]],
        'sub_objectives' => [[
          'objective_id' => 'obj-sub-key',
          'type' => 'collect',
          'item_id' => 'nested-key',
          'required' => '1',
        ]],
      ]],
      'scenes' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
    ]);

    $projection = $service->project($payload);
    $rock = $this->requirement($projection, 'item', 'nested-rock');
    $rock_source = array_values(array_filter($rock['sources'], static fn(array $s): bool => $s['source'] === 'objective'))[0];
    $this->assertSame('task-nested', $rock_source['task_id']);
    $this->assertSame('obj-child-rock', $rock_source['objective_id']);
    $this->assertSame('process_flow.objectives[0].children[0]', $rock_source['path']);
    $this->assertSame(2, $rock['runtime_instances_required']);

    $key = $this->requirement($projection, 'item', 'nested-key');
    $key_source = array_values(array_filter($key['sources'], static fn(array $s): bool => $s['source'] === 'objective'))[0];
    $this->assertSame('task-nested', $key_source['task_id']);
    $this->assertSame('process_flow.objectives[0].sub_objectives[0]', $key_source['path']);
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
      'scenes' => [['scene_id' => 'scene-one', 'chapter_id' => 'chapter-one']],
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
        'scenes' => [],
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
