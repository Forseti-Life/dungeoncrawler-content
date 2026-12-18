<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Exception\StorylineQuestModelMigrationException;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * Verifies the read-time migration to the unified quest model.
 *
 * @group dungeoncrawler_content
 */
class StorylineQuestModelMigrationTest extends UnitTestCase {

  private function service(): StorylineAuthoringDraftService {
    return (new \ReflectionClass(StorylineAuthoringDraftService::class))->newInstanceWithoutConstructor();
  }

  private function migrate(array $payload): array {
    return (new \ReflectionMethod(StorylineAuthoringDraftService::class, 'migrateQuestModelPayload'))
      ->invoke($this->service(), $payload);
  }

  private function schema(): array {
    $path = dirname(__DIR__, 4) . '/config/schemas/storyline_authoring_draft.schema.json';
    return json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  private function assertSchemaValid(array $payload): void {
    $findings = (new DefinitionSchemaValidator())->validate($this->schema(), $payload);
    $this->assertSame([], $findings, json_encode($findings, JSON_PRETTY_PRINT));
  }

  private function basePayload(array $flow): array {
    $fixture = json_decode(
      (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/quest_subsystem/rocks-shaped.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $payload = $fixture['payload'];
    $payload['process_flow'] = $flow + $payload['process_flow'];
    return $payload;
  }

  public function testRocksShapeMigratesToUnifiedGoalAndPrimaryApproach(): void {
    $fixture = json_decode(
      (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/quest_subsystem/rocks-shaped.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $migrated = $this->migrate($fixture['payload']);
    $flow = $migrated['process_flow'];
    $this->assertSame('journal-model-v1', $migrated['schema_version']);
    $this->assertArrayNotHasKey('objective_completion_criteria', $flow);
    $this->assertCount(1, $flow['objectives']);
    $objective_id = 'draft-11111111-1111-4111-8111-111111111111-objective-collect-rocks';
    $this->assertSame($objective_id, $flow['objectives'][0]['objective_id']);
    $this->assertSame('task-available', $flow['objectives'][0]['task_id']);
    $task = $flow['tasks'][0];
    $this->assertSame([
      'goal_id' => 'goal-task-available',
      'text' => 'Collect all 7 rocks',
      'completion' => 'any_approach',
    ], $task['goal']);
    $this->assertArrayNotHasKey('goal_text', $task);
    $this->assertCount(1, $task['approaches']);
    $this->assertSame('approach-task-available-primary', $task['approaches'][0]['approach_id']);
    $this->assertSame('Collect all 7 rocks', $task['approaches'][0]['label']);
    $this->assertSame('known', $task['approaches'][0]['visibility']);
    $this->assertSame([$objective_id], $task['approaches'][0]['objective_ids']);
    $this->assertSame('Collect all 7 rocks', $task['approaches'][0]['outcome_label']);
    $this->assertSchemaValid($migrated);
  }

  public function testMigrationIsIdempotent(): void {
    $fixture = json_decode(
      (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/quest_subsystem/rocks-shaped.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $once = $this->migrate($fixture['payload']);
    $twice = $this->migrate($once);
    $this->assertSame(json_encode($once), json_encode($twice));
  }

  public function testLegacyChoiceApproachBecomesTaskApproachAndPreservesRewards(): void {
    $payload = $this->basePayload([
      'tasks' => [[
        'task_id' => 'available',
        'chapter_id' => 'storyline-chapter',
        'scene_id' => 'scene-collect-rocks',
        'status' => 'available',
        'goal_text' => 'Get the stones back',
      ]],
      'objective_completion_criteria' => [[
        'objective_id' => 'obj-1',
        'task_id' => 'available',
        'type' => 'collect',
        'description' => 'Collect the stones',
      ]],
      'branch_choices' => [[
        'decision_id' => 'dec-1',
        'choice_id' => 'choice-pay',
        'label' => 'Pay the ferryman',
        'source_task_id' => 'available',
        'trigger' => [
          'type' => 'player_choice',
          'condition' => 'chosen',
          'interaction' => 'other',
          'source_id' => 'choice-pay',
        ],
        'effects' => ['summary' => 'Pays fare', 'actors' => [], 'environment' => [], 'storyline' => []],
        'approach' => [
          'visibility' => 'known',
          'outcome_label' => 'Cross by paying',
          'objective_ids' => ['obj-1'],
          'rewards' => ['xp' => 25, 'items' => ['item-1'], 'reputation' => 1],
        ],
      ]],
    ]);
    $migrated = $this->migrate($payload);
    $flow = $migrated['process_flow'];
    $task = $flow['tasks'][0];
    $this->assertSame('Get the stones back', $task['goal']['text']);
    $this->assertArrayNotHasKey('goal_text', $task);
    $this->assertCount(1, $task['approaches']);
    $approach = $task['approaches'][0];
    $this->assertSame('choice-pay', $approach['approach_id']);
    $this->assertSame('Pay the ferryman', $approach['label']);
    $this->assertSame(['obj-1'], $approach['objective_ids']);
    $this->assertSame(
      ['xp' => 25, 'items' => ['item-1'], 'reputation' => 1],
      $approach['rewards']
    );
    $this->assertSame('choice-pay', $approach['decision_choice_id']);
    $this->assertArrayNotHasKey('approach', $flow['branch_choices'][0]);
    $this->assertSame('choice-pay', $flow['branch_choices'][0]['approach_id']);
    $this->assertSchemaValid($migrated);
    $this->assertSame(
      json_encode($migrated),
      json_encode($this->migrate($migrated))
    );
  }

  public function testNonApproachDecisionStaysDecisionAndUnclaimedObjectivesGetPrimaryApproach(): void {
    $payload = $this->basePayload([
      'tasks' => [[
        'task_id' => 'available',
        'chapter_id' => 'storyline-chapter',
        'scene_id' => 'scene-collect-rocks',
        'status' => 'available',
        'goal_text' => 'Collect all 7 rocks',
      ]],
      'objective_completion_criteria' => [[
        'objective_id' => 'obj-1',
        'task_id' => 'available',
        'type' => 'collect',
        'description' => 'Collect the stones',
      ]],
      'branch_choices' => [[
        'decision_id' => 'dec-1',
        'choice_id' => 'choice-leave',
        'label' => 'Leave the village',
        'source_task_id' => 'available',
        'trigger' => [
          'type' => 'player_choice',
          'condition' => 'chosen',
          'interaction' => 'other',
          'source_id' => 'choice-leave',
        ],
        'effects' => ['summary' => 'Leaves', 'actors' => [], 'environment' => [], 'storyline' => []],
      ]],
    ]);
    $migrated = $this->migrate($payload);
    $flow = $migrated['process_flow'];
    $this->assertSame('dec-1', $flow['branch_choices'][0]['decision_id']);
    $this->assertSame('choice-leave', $flow['branch_choices'][0]['choice_id']);
    $this->assertArrayNotHasKey('approach_id', $flow['branch_choices'][0]);
    $this->assertSame('approach-task-available-primary', $flow['tasks'][0]['approaches'][0]['approach_id']);
    $this->assertSchemaValid($migrated);
  }

  public function testConflictingObjectivesCollectionsAreRejectedWithFindings(): void {
    $payload = $this->basePayload([
      'tasks' => [[
        'task_id' => 'available',
        'chapter_id' => 'storyline-chapter',
        'scene_id' => 'scene-collect-rocks',
        'status' => 'available',
        'goal_text' => 'Collect all 7 rocks',
      ]],
      'objective_completion_criteria' => [[
        'objective_id' => 'obj-1',
        'task_id' => 'available',
        'type' => 'collect',
        'description' => 'Collect the stones',
      ]],
      'objectives' => [[
        'objective_id' => 'obj-2',
        'task_id' => 'available',
        'type' => 'collect',
        'description' => 'Different objective',
      ]],
    ]);
    try {
      $this->migrate($payload);
      $this->fail('Expected migration conflict.');
    }
    catch (StorylineQuestModelMigrationException $exception) {
      $codes = array_column($exception->getFindings(), 'code');
      $this->assertContains('quest_migration_objectives_conflict', $codes);
    }
  }

  public function testConflictingGoalAndGoalTextAreRejected(): void {
    $payload = $this->basePayload([
      'tasks' => [[
        'task_id' => 'available',
        'chapter_id' => 'storyline-chapter',
        'scene_id' => 'scene-collect-rocks',
        'status' => 'available',
        'goal_text' => 'Collect all 7 rocks',
        'goal' => [
          'goal_id' => 'goal-task-available',
          'text' => 'Something else entirely',
          'completion' => 'any_approach',
        ],
        'approaches' => [[
          'approach_id' => 'approach-available-primary',
          'label' => 'Main path',
          'visibility' => 'known',
          'outcome_label' => 'Finish',
          'objective_ids' => ['obj-1'],
        ]],
      ]],
      'objective_completion_criteria' => [[
        'objective_id' => 'obj-1',
        'task_id' => 'available',
        'type' => 'collect',
        'description' => 'Collect the stones',
      ]],
      'objectives' => [],
    ]);
    $this->expectException(StorylineQuestModelMigrationException::class);
    $this->expectExceptionMessage('quest_migration_goal_conflict');
    $this->migrate($payload);
  }

  public function testUnknownObjectiveReferenceIsRejected(): void {
    $payload = $this->basePayload([
      'tasks' => [[
        'task_id' => 'available',
        'chapter_id' => 'storyline-chapter',
        'scene_id' => 'scene-collect-rocks',
        'status' => 'available',
        'goal_text' => 'Collect all 7 rocks',
        'goal' => [
          'goal_id' => 'goal-task-available',
          'text' => 'Collect all 7 rocks',
          'completion' => 'any_approach',
        ],
        'approaches' => [[
          'approach_id' => 'approach-available-primary',
          'label' => 'Main path',
          'visibility' => 'known',
          'outcome_label' => 'Finish',
          'objective_ids' => ['obj-missing'],
        ]],
      ]],
      'objectives' => [[
        'objective_id' => 'obj-1',
        'task_id' => 'available',
        'type' => 'collect',
        'description' => 'Collect the stones',
      ]],
    ]);
    $this->expectException(StorylineQuestModelMigrationException::class);
    $this->expectExceptionMessage('quest_migration_objective_unknown');
    $this->migrate($payload);
  }

  public function testPlaceholderObjectiveReferenceResolvesToOwnedTaskObjective(): void {
    $fixture = json_decode(
      (string) file_get_contents(dirname(__DIR__, 3) . '/fixtures/quest_subsystem/rocks-shaped.json'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $payload = $fixture['payload'];
    $payload['process_flow']['tasks'][0]['approaches'][0]['approach_id'] = 'approach-task-available-primary';
    $payload['process_flow']['tasks'][0]['approaches'][0]['label'] = 'Collect all 7 rocks';
    $payload['process_flow']['tasks'][0]['approaches'][0]['visibility'] = 'known';
    $payload['process_flow']['tasks'][0]['approaches'][0]['outcome_label'] = 'Collect all 7 rocks';
    $payload['process_flow']['tasks'][0]['approaches'][0]['objective_ids'] = ['rock1.objective_id'];
    $migrated = $this->migrate($payload);
    $objective_id = (string) ($migrated['process_flow']['objectives'][0]['objective_id'] ?? '');
    $this->assertNotSame('', $objective_id);
    $this->assertSame(
      [$objective_id],
      $migrated['process_flow']['tasks'][0]['approaches'][0]['objective_ids']
    );
    $this->assertSchemaValid($migrated);
  }

  public function testMultipleApproachChoicesClaimTheirOwnObjectives(): void {
    $choice = static fn (string $id, string $label, array $objective_ids): array => [
      'decision_id' => 'dec-' . $id,
      'choice_id' => $id,
      'label' => $label,
      'source_task_id' => 'available',
      'trigger' => [
        'type' => 'player_choice',
        'condition' => 'chosen',
        'interaction' => 'other',
        'source_id' => $id,
      ],
      'effects' => ['summary' => $label, 'actors' => [], 'environment' => [], 'storyline' => []],
      'approach' => [
        'visibility' => 'known',
        'outcome_label' => $label,
        'objective_ids' => $objective_ids,
        'rewards' => ['xp' => 10],
      ],
    ];
    $payload = $this->basePayload([
      'tasks' => [[
        'task_id' => 'available',
        'chapter_id' => 'storyline-chapter',
        'scene_id' => 'scene-collect-rocks',
        'status' => 'available',
        'goal_text' => 'Get the stones back',
      ]],
      'objective_completion_criteria' => [
        [
          'objective_id' => 'obj-pay',
          'task_id' => 'available',
          'type' => 'collect',
          'description' => 'Pay the toll',
        ],
        [
          'objective_id' => 'obj-fight',
          'task_id' => 'available',
          'type' => 'collect',
          'description' => 'Take the stones',
        ],
      ],
      'branch_choices' => [
        $choice('choice-pay', 'Pay the ferryman', ['obj-pay']),
        $choice('choice-fight', 'Fight the ferryman', ['obj-fight']),
      ],
    ]);
    $migrated = $this->migrate($payload);
    $flow = $migrated['process_flow'];
    $approaches = $flow['tasks'][0]['approaches'];
    $this->assertSame(['choice-pay', 'choice-fight'], array_column($approaches, 'approach_id'));
    $this->assertSame(['obj-pay'], $approaches[0]['objective_ids']);
    $this->assertSame(['obj-fight'], $approaches[1]['objective_ids']);
    $this->assertSame(['xp' => 10], $approaches[0]['rewards']);
    $this->assertSame(['xp' => 10], $approaches[1]['rewards']);
    $this->assertSame(
      ['choice-pay', 'choice-fight'],
      array_column($flow['branch_choices'], 'approach_id')
    );
    foreach ($flow['branch_choices'] as $branch_choice) {
      $this->assertArrayNotHasKey('approach', $branch_choice);
    }
    $this->assertSchemaValid($migrated);
    $this->assertSame(
      json_encode($migrated),
      json_encode($this->migrate($migrated))
    );
  }

  public function testReservedLegacyTaskIdentifierRewritesEveryReference(): void {
    $payload = $this->basePayload([
      'tasks' => [[
        'task_id' => 'available',
        'chapter_id' => 'storyline-chapter',
        'scene_id' => 'scene-collect-rocks',
        'status' => 'available',
        'goal_text' => 'Collect the rocks',
        'unlocks_after' => ['available', 'task-other'],
        'unlocks_to' => 'available',
      ]],
      'objective_completion_criteria' => [[
        'objective_id' => 'obj-1',
        'task_id' => 'available',
        'type' => 'collect',
        'description' => 'Collect the rocks',
      ]],
      'branch_choices' => [[
        'decision_id' => 'dec-1',
        'choice_id' => 'choice-rock',
        'label' => 'Take rocks',
        'source_task_id' => 'available',
        'target_task_id' => 'available',
        'trigger' => [
          'type' => 'task_completed',
          'condition' => 'completed',
          'interaction' => 'other',
          'subject_type' => 'task',
          'subject_id' => 'available',
        ],
        'effects' => [
          'summary' => 'Marks the task',
          'actors' => [],
          'environment' => [],
          'storyline' => [[
            'target_type' => 'task',
            'target_id' => 'available',
          ]],
        ],
        'approach' => [
          'visibility' => 'known',
          'outcome_label' => 'Take rocks',
          'objective_ids' => ['obj-1'],
        ],
      ]],
      'objects' => [
        'items' => [
          'generation_specs' => [[
            'item_id' => 'item-rock',
            'quest_id' => 'available',
            'name' => 'Rock',
          ]],
        ],
      ],
    ]);
    $migrated = $this->migrate($payload);
    $flow = $migrated['process_flow'];
    $this->assertSame('task-available', $flow['tasks'][0]['task_id']);
    $this->assertSame('available', $flow['tasks'][0]['status']);
    $this->assertSame(['task-available', 'task-other'], $flow['tasks'][0]['unlocks_after']);
    $this->assertSame('task-available', $flow['tasks'][0]['unlocks_to']);
    $this->assertSame('task-available', $flow['objectives'][0]['task_id']);
    $choice = $flow['branch_choices'][0];
    $this->assertSame('task-available', $choice['source_task_id']);
    $this->assertSame('task-available', $choice['target_task_id']);
    $this->assertSame('task-available', $choice['trigger']['subject_id']);
    $this->assertSame('task-available', $choice['effects']['storyline'][0]['target_id']);
    $this->assertSame('task-available', $migrated['objects']['items']['generation_specs'][0]['quest_id']);
    $this->assertSame(json_encode($migrated), json_encode($this->migrate($migrated)));
  }

}
