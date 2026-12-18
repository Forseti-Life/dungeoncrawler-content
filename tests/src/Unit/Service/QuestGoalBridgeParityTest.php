<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\Actor\ActorDefinitionMirror;
use Drupal\dungeoncrawler_content\Service\QuestGoalContract;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\dungeoncrawler_content\Service\StorylineManagerService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Verifies the unified goal/approach model projects into the runtime shape.
 *
 * @group dungeoncrawler_content
 */
class QuestGoalBridgeParityTest extends UnitTestCase {

  private function service(): StorylineAuthoringDraftService {
    return (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
  }

  private function bridge(array $tasks, array $branch_choices = [], array $objectives = [], string $storyline_id = 'parity-story'): array {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'buildQuestlineFromTaskRows');
    return $method->invoke($this->service(), $storyline_id, $tasks, $branch_choices, $objectives);
  }

  private function findings(array $payload): array {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'authoredChoiceFindings');
    return $method->invoke($this->service(), ['process_flow' => $payload]);
  }

  private function phases(): array {
    return [['objectives' => [
      ['objective_id' => 'o1'],
      ['objective_id' => 'o2'],
      ['objective_id' => 'o3'],
    ]]];
  }

  public function testQuestNodesCarryHumanReadableNamesInsteadOfMachineIds(): void {
    $storyline_id = '12345678-1234-1234-1234-1234567890ab';
    $tasks = [
      ['task_id' => 'named', 'name' => 'Pick up rock', 'chapter_id' => 'c', 'scene_id' => 's', 'goal' => ['text' => 'Ignored goal']],
      ['task_id' => 'goal', 'chapter_id' => 'c', 'scene_id' => 's', 'goal' => ['text' => 'Find the lantern']],
      [
        'task_id' => 'approach',
        'chapter_id' => 'c',
        'scene_id' => 's',
        'approaches' => [['approach_id' => 'talk', 'label' => 'Negotiate with the guard']],
      ],
      ['task_id' => 'rock-1', 'chapter_id' => 'c', 'scene_id' => 's'],
    ];

    $questline = $this->bridge($tasks, [], [], $storyline_id);
    $nodes = array_column($questline['quest_nodes'], NULL, 'quest_id');

    $expected = [
      'named' => 'Pick up rock',
      'goal' => 'Find the lantern',
      'approach' => 'Negotiate with the guard',
      'rock-1' => 'Rock 1',
    ];
    foreach ($expected as $raw_task_id => $name) {
      $quest_id = StorylineQuestRecordBuilder::scopedQuestId($storyline_id, $raw_task_id);
      $this->assertArrayHasKey($quest_id, $nodes);
      $this->assertSame($name, $nodes[$quest_id]['name']);
      $this->assertNotSame($quest_id, $nodes[$quest_id]['name']);
    }
  }

  public function testLinkedApproachAndDecisionChoiceProjectAsOneChoice(): void {
    $tasks = [
      [
        'task_id' => 'a',
        'chapter_id' => 'c',
        'scene_id' => 's1',
        'goal' => ['goal_id' => 'goal-a', 'text' => 'Break the siege', 'completion' => 'any_approach'],
        'approaches' => [
          [
            'approach_id' => 'parley',
            'label' => 'Negotiate',
            'visibility' => 'known',
            'outcome_label' => 'Treaty signed',
            'objective_ids' => ['o1', 'o2'],
            'target_task_id' => 'b',
            'target_scene_id' => 's2',
            'terminal' => FALSE,
            'decision_choice_id' => 'treaty',
            'rewards' => ['xp' => 75, 'gold' => 10, 'items' => []],
          ],
          [
            'approach_id' => 'assault',
            'label' => 'Storm the gate',
            'visibility' => 'known',
            'outcome_label' => 'Gate broken',
            'objective_ids' => ['o3'],
            'target_task_id' => 'b',
            'target_scene_id' => 's2',
            'terminal' => TRUE,
            'decision_choice_id' => 'gate',
            'rewards' => ['xp' => 120, 'gold' => 0, 'items' => []],
          ],
        ],
      ],
      ['task_id' => 'b', 'chapter_id' => 'c', 'scene_id' => 's2'],
    ];
    $branch_choices = [[
      'decision_id' => 'war-council',
      'choice_id' => 'treaty',
      'label' => 'Negotiate',
      'source_task_id' => 'a',
      'target_task_id' => '',
      'target_scene_id' => '',
      'terminal' => FALSE,
      'approach_id' => 'parley',
      'trigger' => ['type' => 'gm_decision', 'condition' => 'c', 'source_id' => 's'],
      'effects' => ['summary' => 's', 'actors' => [], 'environment' => [], 'storyline' => []],
    ]];

    $questline = $this->bridge($tasks, $branch_choices);
    $nodes = array_column($questline['quest_nodes'], NULL, 'quest_id');
    $a = $nodes[StorylineQuestRecordBuilder::scopedQuestId('parity-story', 'a')];
    $b_id = StorylineQuestRecordBuilder::scopedQuestId('parity-story', 'b');

    $this->assertCount(2, $a['choices'], 'The linked decision choice and the unlinked approach each appear once.');
    $by_choice = array_column($a['choices'], NULL, 'choice_id');
    $this->assertSame('war-council', $by_choice['treaty']['decision_id']);
    $this->assertSame($b_id, $by_choice['treaty']['target_quest_id'], 'The branch takes its target from its linked approach.');
    $this->assertSame(['o1', 'o2'], $by_choice['treaty']['approach']['objective_ids']);
    $this->assertSame(75, $by_choice['treaty']['approach']['rewards']['xp']);
    $this->assertSame('choice-approach-a-assault', $by_choice['choice-approach-a-assault']['choice_id']);
    $this->assertSame('decision-approach-a-assault', $by_choice['choice-approach-a-assault']['decision_id']);
    $this->assertTrue($by_choice['choice-approach-a-assault']['terminal']);
    $this->assertSame([$b_id], $a['unlocks_to']);
    $this->assertSame('player_choice', $a['unlock_condition']);
    $this->assertSame(
      ['goal_text', 'gm_notes', 'open_resolution'],
      array_keys($a['goal']),
      'Published goal blocks carry only goal_text, gm_notes and open_resolution.'
    );
    $this->assertSame(
      ['visibility', 'outcome_label', 'objective_ids', 'rewards'],
      array_keys($by_choice['choice-approach-a-assault']['approach']),
      'Projection-only approach blocks carry only published approach keys.'
    );

    $goal = QuestGoalContract::fromStorylineNode($a);
    $this->assertSame([], QuestGoalContract::validate($goal, $this->phases()));
    $approaches = array_column($goal['approaches'], NULL, 'approach_id');
    $this->assertSame('o3', $approaches['choice-approach-a-assault']['objective_ids'][0]);
    $this->assertSame('war-council', $approaches['treaty']['branch']['decision_id']);
    $this->assertSame(120, $approaches['choice-approach-a-assault']['rewards']['xp']);
    $this->assertNull(QuestGoalContract::achievedByObjectives($goal, ['o1']), 'Every objective of an approach must complete.');
    $this->assertSame('treaty', QuestGoalContract::achievedByObjectives($goal, ['o1', 'o2']));
    $this->assertSame('choice-approach-a-assault', QuestGoalContract::achievedByObjectives($goal, ['o3']));
  }

  public function testPureApproachProjectsAndOverwritesMismatchedUnlocks(): void {
    $tasks = [
      [
        'task_id' => 'a',
        'chapter_id' => 'c',
        'scene_id' => 's1',
        'unlocks_to' => ['b', 'ghost'],
        'goal' => ['goal_id' => 'goal-a', 'text' => 'Choose a road', 'completion' => 'any_approach'],
        'approaches' => [[
          'approach_id' => 'north',
          'label' => 'Take the north road',
          'visibility' => 'known',
          'outcome_label' => 'North chosen',
          'objective_ids' => ['o1'],
          'decision_choice_id' => 'north-choice',
          'target_task_id' => 'b',
          'terminal' => FALSE,
        ]],
      ],
      ['task_id' => 'b', 'chapter_id' => 'c', 'scene_id' => 's2'],
    ];
    $questline = $this->bridge($tasks);
    $nodes = array_column($questline['quest_nodes'], NULL, 'quest_id');
    $a = $nodes[StorylineQuestRecordBuilder::scopedQuestId('parity-story', 'a')];
    $b_id = StorylineQuestRecordBuilder::scopedQuestId('parity-story', 'b');

    $this->assertCount(1, $a['choices']);
    $this->assertSame('decision-approach-a-north', $a['choices'][0]['decision_id']);
    $this->assertSame('choice-approach-a-north', $a['choices'][0]['choice_id']);
    $this->assertSame(
      ['visibility', 'outcome_label', 'objective_ids'],
      array_keys($a['choices'][0]['approach']),
      'An approach without rewards omits them from the published block.'
    );
    $this->assertSame([$b_id], $a['unlocks_to'], 'Runtime requires unlocks_to to match non-terminal choice targets exactly.');
    $this->assertSame([], QuestGoalContract::validate(QuestGoalContract::fromStorylineNode($a), $this->phases()));
  }

  public function testAutoCompleteChoiceProjectsOnRawTaskIdAndHydrationShape(): void {
    $tasks = [
      [
        'task_id' => 'a',
        'chapter_id' => 'c',
        'scene_id' => 's1',
        'goal' => ['goal_id' => 'goal-a', 'text' => 'Break the siege', 'completion' => 'any_approach'],
        'gm_notes' => 'Keep pressure on.',
        'open_resolution' => TRUE,
        'approaches' => [],
      ],
      ['task_id' => 'b', 'chapter_id' => 'c', 'scene_id' => 's2'],
    ];
    $objectives = [
      ['objective_id' => 'o1', 'task_id' => 'a'],
      ['objective_id' => 'o2', 'task_id' => 'a'],
    ];
    $questline = $this->bridge($tasks, [], $objectives);
    $nodes = array_column($questline['quest_nodes'], NULL, 'quest_id');
    $a = $nodes[StorylineQuestRecordBuilder::scopedQuestId('parity-story', 'a')];
    $b_id = StorylineQuestRecordBuilder::scopedQuestId('parity-story', 'b');

    $this->assertSame(['decision-complete-a', 'choice-complete-a'], [$a['choices'][0]['decision_id'], $a['choices'][0]['choice_id']]);
    $this->assertSame($b_id, $a['choices'][0]['target_quest_id']);
    $this->assertSame(
      ['visibility', 'outcome_label', 'objective_ids'],
      array_keys($a['choices'][0]['approach'])
    );
    $this->assertSame(['o1', 'o2'], $a['choices'][0]['approach']['objective_ids']);
    $this->assertSame(
      ['goal_text', 'gm_notes', 'open_resolution'],
      array_keys($a['goal'])
    );
    $this->assertSame('Break the siege', $a['goal']['goal_text']);
    $this->assertSame('Keep pressure on.', $a['goal']['gm_notes']);
    $this->assertTrue($a['goal']['open_resolution']);
    $this->assertSame([], QuestGoalContract::validate(QuestGoalContract::fromStorylineNode($a), $this->phases()));
  }

  public function testNormalizeChoiceApproachCompletesRewardsAndDropsDraftOnlyKeys(): void {
    $method = new \ReflectionMethod(StorylineAuthoringDraftService::class, 'normalizeChoiceApproach');
    $service = $this->service();
    $completed = $method->invoke($service, [
      'approach_id' => 'parley',
      'label' => 'Negotiate',
      'visibility' => 'Bogus',
      'outcome_label' => '',
      'objective_ids' => ['o1'],
      'rewards' => ['gold' => 5],
    ]);
    $this->assertSame([
      'visibility' => 'known',
      'outcome_label' => 'Negotiate',
      'objective_ids' => ['o1'],
      'rewards' => ['gold' => 5, 'xp' => 100, 'items' => []],
    ], $completed);

    $discoverable = $method->invoke($service, [
      'label' => 'Secret path',
      'visibility' => 'discoverable',
      'reveal_when' => ['objective_id' => 'o1'],
      'objective_ids' => ['o2'],
      'rewards' => ['xp' => 120, 'gold' => 0, 'items' => []],
    ]);
    $this->assertSame('discoverable', $discoverable['visibility']);
    $this->assertSame(['objective_id' => 'o1'], $discoverable['reveal_when']);
    $this->assertSame(['xp' => 120, 'gold' => 0, 'items' => []], $discoverable['rewards']);

    $hidden = $method->invoke($service, [
      'label' => 'Hidden',
      'visibility' => 'secret',
      'reveal_when' => ['objective_id' => 'o1'],
      'objective_ids' => ['o2'],
    ]);
    $this->assertArrayNotHasKey('reveal_when', $hidden, 'Only discoverable approaches publish reveal_when.');
  }

  public function testBridgePreservesAuthoredUnlockConditionAndTerminalUnlocks(): void {
    $tasks = [
      [
        'task_id' => 'a',
        'chapter_id' => 'c',
        'scene_id' => 's1',
        'unlock_condition' => 'objective_complete',
        'goal' => ['goal_id' => 'goal-a', 'text' => 'Hold the line', 'completion' => 'any_approach'],
        'approaches' => [[
          'approach_id' => 'stand',
          'label' => 'Stand firm',
          'visibility' => 'known',
          'outcome_label' => 'Held',
          'objective_ids' => ['o1'],
          'terminal' => TRUE,
        ]],
      ],
    ];
    $questline = $this->bridge($tasks);
    $a = $questline['quest_nodes'][0];
    $this->assertSame([], $a['unlocks_to']);
    $this->assertSame('objective_complete', $a['unlock_condition']);
  }

  public function testApproachDerivedTargetsCountForContinuationAndRepeatedOutcome(): void {
    $payload = [
      'tasks' => [
        [
          'task_id' => 'a',
          'unlocks_to' => ['b'],
          'goal' => ['goal_id' => 'goal-a', 'text' => 'Reach the keep', 'completion' => 'any_approach'],
          'approaches' => [[
            'approach_id' => 'march',
            'label' => 'March on the keep',
            'visibility' => 'known',
            'outcome_label' => 'Keep reached',
            'objective_ids' => ['o1'],
            'target_task_id' => 'b',
            'terminal' => FALSE,
          ]],
        ],
        ['task_id' => 'b'],
        ['task_id' => 'c'],
        ['task_id' => 'd'],
      ],
      'objectives' => [],
      'branch_choices' => [
        [
          'decision_id' => 'd1', 'choice_id' => 'c-to-b', 'label' => 'From c', 'source_task_id' => 'c',
          'target_task_id' => 'b', 'terminal' => FALSE,
          'trigger' => ['type' => 'gm_decision', 'condition' => 'c', 'source_id' => 's'],
          'effects' => ['summary' => 's', 'actors' => [], 'environment' => [], 'storyline' => []],
        ],
        [
          'decision_id' => 'd2', 'choice_id' => 'd-to-b', 'label' => 'From d', 'source_task_id' => 'd',
          'target_task_id' => 'b', 'terminal' => FALSE,
          'trigger' => ['type' => 'gm_decision', 'condition' => 'c', 'source_id' => 's'],
          'effects' => ['summary' => 's', 'actors' => [], 'environment' => [], 'storyline' => []],
        ],
      ],
    ];
    $findings = $this->findings($payload);
    $codes = array_column($findings, 'code');
    $this->assertNotContains('continuation_replaced_by_choices', $codes, 'An approach target is a real continuation.');
    $this->assertContains('choice_outcome_repeated', $codes);
    $repeated = array_values(array_filter($findings, static fn(array $finding): bool => $finding['code'] === 'choice_outcome_repeated'));
    $this->assertSame('b', $repeated[0]['target_task_id']);
  }

  private function roundTripStory(): array {
    $tasks = [
      [
        'task_id' => 'a',
        'chapter_id' => 'c1',
        'scene_id' => 's1',
        'goal' => ['goal_id' => 'goal-a', 'text' => 'Break the siege', 'completion' => 'any_approach'],
        'approaches' => [
          [
            'approach_id' => 'north',
            'label' => 'Ride north',
            'outcome_label' => 'North road held',
            'objective_ids' => ['o1'],
            'target_task_id' => 'b',
            'terminal' => FALSE,
          ],
          [
            'approach_id' => 'parley',
            'label' => 'Negotiate',
            'outcome_label' => 'Treaty signed',
            'objective_ids' => ['o1'],
            'target_task_id' => 'c',
            'terminal' => FALSE,
            'decision_choice_id' => 'treaty',
          ],
        ],
      ],
      [
        'task_id' => 'b',
        'chapter_id' => 'c1',
        'scene_id' => 's2',
        'goal' => ['goal_id' => 'goal-b', 'text' => 'Cross the marsh', 'completion' => 'any_approach'],
      ],
      ['task_id' => 'c', 'chapter_id' => 'c1', 'scene_id' => 's3', 'goal' => ['goal_id' => 'goal-c', 'text' => 'Rest', 'completion' => 'any_approach']],
    ];
    $branch_choices = [[
      'decision_id' => 'war-council',
      'choice_id' => 'treaty',
      'label' => 'Negotiate',
      'source_task_id' => 'a',
      'target_task_id' => 'c',
      'target_scene_id' => 's3',
      'terminal' => FALSE,
      'approach_id' => 'parley',
      'trigger' => ['type' => 'gm_decision', 'condition' => 'council agrees', 'source_id' => 'council'],
      'effects' => ['summary' => 'Treaty signed', 'actors' => [], 'environment' => [], 'storyline' => []],
    ]];
    $objectives = [
      ['objective_id' => 'o1', 'task_id' => 'a'],
      ['objective_id' => 'o2', 'task_id' => 'b'],
    ];
    return [$tasks, $branch_choices, $objectives];
  }

  public function testBridgeProjectionValidatesAgainstPublishedStorylineSchema(): void {
    [$tasks, $branch_choices, $objectives] = $this->roundTripStory();
    $questline = $this->bridge($tasks, $branch_choices, $objectives);
    $primary = $questline['primary_quest_id'];
    $definition = [
      'schema_version' => 'storyline-definition-v1',
      'template_id' => 'parity-story',
      'name' => 'Parity Story',
      'synopsis' => 'A minimal published envelope.',
      'level_range' => '1-3',
      'source' => 'unit-test',
      'tags' => ['test'],
      'storyline_type' => 'questline',
      'metadata' => [
        'goal' => 'Break the siege.',
        'generated_outline' => [
          'generation_phase' => 'expanded',
          'goal' => 'Break the siege.',
          'entry_point' => [
            'primary_quest_giver_id' => 'giver',
            'primary_quest_giver_name' => 'Giver',
            'primary_district_id' => 'district',
            'primary_chapter_id' => 'c1',
            'broker_id' => '',
            'broker_name' => '',
            'introduction_path' => 'direct',
            'detail_summary' => 'The giver opens the story.',
          ],
        ],
      ],
      'chapters' => [],
      'linked_quests' => [
        $primary => [
          'quest_id' => $primary,
          'chapter_id' => 'c1',
          'scene_id' => 's1',
          'status' => 'available',
        ],
      ],
      'questline' => $questline,
      'asset_references' => [],
      'contacts' => [],
    ];
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $result = (new StateValidationService($logger_factory))->validateStorylineDefinition($definition);
    $this->assertTrue($result['valid'], implode('; ', $result['errors'] ?? []));
  }

  public function testHydrationRoundTripsProjectedChoicesAndLinks(): void {
    [$tasks, $branch_choices, $objectives] = $this->roundTripStory();
    $questline = $this->bridge($tasks, $branch_choices, $objectives);
    $template_data = [
      'chapters' => [],
      'questline' => $questline,
      'linked_quests' => [],
      'metadata' => [
        'quest_id_map' => [
          'a' => StorylineQuestRecordBuilder::scopedQuestId('parity-story', 'a'),
          'b' => StorylineQuestRecordBuilder::scopedQuestId('parity-story', 'b'),
          'c' => StorylineQuestRecordBuilder::scopedQuestId('parity-story', 'c'),
        ],
        'storyline_builder' => [
          'tasks' => [['task_id' => 'a'], ['task_id' => 'b'], ['task_id' => 'c']],
        ],
      ],
    ];
    $service = $this->service();
    $reflect = new \ReflectionClass($service);
    $manager = $this->createMock(StorylineManagerService::class);
    $manager->method('resolveAuthoredRoomDungeonBindings')->willReturn(['rooms' => []]);
    $mirror = $this->createMock(ActorDefinitionMirror::class);
    $mirror->method('libraryRow')->willReturn(NULL);
    $reflect->getProperty('storylineManager')->setValue($service, $manager);
    $reflect->getProperty('actorMirror')->setValue($service, $mirror);
    $method = $reflect->getMethod('hydrateDraftRowsFromCanonicalTemplate');
    $draft = $method->invoke($service, ['process_flow' => []], $template_data);
    $rows = array_column($draft['process_flow']['tasks'], NULL, 'task_id');
    $approaches = array_column($rows['a']['approaches'], NULL, 'approach_id');
    $this->assertArrayHasKey('north', $approaches);
    $this->assertNull($approaches['north']['decision_choice_id']);
    $this->assertSame('treaty', $approaches['approach-a-2']['decision_choice_id']);
    $this->assertSame('b, c', $rows['a']['unlocks_to']);
    $branches = $draft['process_flow']['branch_choices'];
    $this->assertCount(1, $branches);
    $this->assertSame('war-council', $branches[0]['decision_id']);
    $this->assertSame('treaty', $branches[0]['choice_id']);
    $this->assertSame('approach-a-2', $branches[0]['approach_id']);
    $this->assertSame('a', $branches[0]['source_task_id']);
    $this->assertSame('c', $branches[0]['target_task_id']);
    $b_approaches = array_column($rows['b']['approaches'], NULL, 'approach_id');
    $this->assertArrayHasKey('complete', $b_approaches);
    $this->assertNull($b_approaches['complete']['decision_choice_id']);
  }

  public function testAuthoredChoiceFindingsReportProjectionWarnings(): void {
    $payload = [
      'tasks' => [
        [
          'task_id' => 'a',
          'approaches' => [
            ['approach_id' => 'orphan', 'label' => 'Wait', 'objective_ids' => []],
            ['approach_id' => 'parley', 'label' => 'Negotiate', 'objective_ids' => []],
          ],
          'unlocks_to' => [],
        ],
        ['task_id' => 'b', 'approaches' => [], 'unlocks_to' => []],
      ],
      'branch_choices' => [
        [
          'decision_id' => 'd1',
          'choice_id' => 'treaty',
          'label' => 'Negotiate',
          'source_task_id' => 'a',
          'target_task_id' => 'b',
          'terminal' => FALSE,
          'approach_id' => 'parley',
          'trigger' => ['type' => 'objective_result', 'condition' => 'completed', 'source_id' => 'o1', 'interaction' => 'complete'],
          'effects' => ['summary' => 'Treaty', 'actors' => [], 'environment' => [], 'storyline' => []],
        ],
        [
          'decision_id' => 'd2',
          'choice_id' => 'wait',
          'label' => 'Hold the line',
          'source_task_id' => 'b',
          'target_task_id' => 'a',
          'terminal' => FALSE,
          'trigger' => ['type' => 'objective_result', 'condition' => 'completed', 'source_id' => '', 'interaction' => 'complete'],
          'effects' => ['summary' => 'Hold', 'actors' => [], 'environment' => [], 'storyline' => []],
        ],
      ],
    ];
    $findings = $this->findings($payload);
    $trigger = array_values(array_filter($findings, static fn(array $f): bool => $f['code'] === 'choice_trigger_source_missing'));
    $this->assertCount(2, $trigger);
    $this->assertSame('task_approach', $trigger[0]['entity_type']);
    $this->assertSame('orphan', $trigger[0]['approach_id']);
    $this->assertSame('branch_choice', $trigger[1]['entity_type']);
    $this->assertSame('wait', $trigger[1]['choice_id']);
    $ids = array_column($trigger, 'approach_id');
    $this->assertNotContains('parley', $ids, 'A linked approach is reported once as its branch choice.');
  }

  public function testAuthoredChoiceFindingsReportCloneSignatureRisk(): void {
    $tasks = [];
    foreach (['a', 'b', 'c'] as $task_id) {
      $tasks[] = [
        'task_id' => $task_id,
        'approaches' => $task_id === 'c' ? [] : [[
          'approach_id' => 'retreat',
          'label' => 'Retreat',
          'outcome_label' => 'Fall back',
          'objective_ids' => ['o1'],
          'target_task_id' => 'c',
          'terminal' => FALSE,
        ]],
        'unlocks_to' => [],
      ];
    }
    $findings = $this->findings(['tasks' => $tasks, 'branch_choices' => []]);
    $clones = array_values(array_filter($findings, static fn(array $f): bool => $f['code'] === 'choice_clone_signature_risk'));
    $this->assertCount(1, $clones);
    $this->assertSame('Retreat', $clones[0]['label']);
    $this->assertSame(['a', 'b'], $clones[0]['task_ids']);
  }

}
