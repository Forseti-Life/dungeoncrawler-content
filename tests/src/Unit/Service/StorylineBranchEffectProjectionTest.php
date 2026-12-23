<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestRecordBuilder;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies projected branch effects scope owned task targets.
 *
 * @group dungeoncrawler_content
 * @group quest_subsystem
 */
class StorylineBranchEffectProjectionTest extends UnitTestCase {

  public function testBranchEffectTaskTargetIsScopedToCanonicalQuestId(): void {
    $service = (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
    $tasks = [
      [
        'task_id' => 'task-return',
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-hall',
        'status' => 'active',
        'goal' => [
          'goal_id' => 'goal-return',
          'text' => 'Return the report.',
          'completion' => 'any_approach',
        ],
        'approaches' => [[
          'approach_id' => 'approach-report',
          'label' => 'Report',
          'visibility' => 'known',
          'outcome_label' => 'Reported.',
          'objective_ids' => ['objective-report'],
        ]],
        'unlocks_to' => [],
      ],
      [
        'task_id' => 'task-hear',
        'chapter_id' => 'chapter-1',
        'scene_id' => 'scene-hall',
        'status' => 'active',
        'goal' => [
          'goal_id' => 'goal-hear',
          'text' => 'Hear the answer.',
          'completion' => 'any_approach',
        ],
        'approaches' => [[
          'approach_id' => 'approach-hear',
          'label' => 'Hear',
          'visibility' => 'known',
          'outcome_label' => 'Heard.',
          'objective_ids' => ['objective-hear'],
        ]],
        'unlocks_to' => [],
      ],
    ];
    $branch_choices = [[
      'decision_id' => 'decision-report',
      'source_task_id' => 'task-return',
      'choice_id' => 'choice-report',
      'label' => 'Deliver the report',
      'trigger' => [
        'type' => 'player_choice',
        'condition' => 'Deliver the report.',
        'interaction' => 'other',
        'source_id' => 'captain',
      ],
      'effects' => [
        'summary' => 'The report unlocks the response.',
        'actors' => [],
        'environment' => [],
        'storyline' => [[
          'target_type' => 'task',
          'target_id' => 'task-hear',
          'source_actor_id' => 'captain',
          'operation' => 'unlock',
          'effect' => 'The captain answers.',
          'follow_up_required' => TRUE,
          'state_changes' => [],
        ]],
      ],
      'target_task_id' => 'task-hear',
    ]];
    $questline = (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'buildQuestlineFromTaskRows'))
      ->invoke($service, 'template-test', $tasks, $branch_choices, []);
    $expected_scoped = StorylineQuestRecordBuilder::scopedQuestId('template-test', 'task-hear');
    $this->assertNotSame('task-hear', $expected_scoped);
    $choices = array_values(array_filter(
      $questline['quest_nodes'][0]['choices'],
      static fn(array $choice): bool => ($choice['decision_id'] ?? '') === 'decision-report',
    ));
    $this->assertCount(1, $choices);
    $this->assertSame($expected_scoped, $choices[0]['effects']['storyline'][0]['target_id']);
  }

}
