<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline\PlanStorylineChoiceRewardRepairTool;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
final class PlanStorylineChoiceRewardRepairToolTest extends UnitTestCase {

  public function testRepairsUnifiedTaskApproachRewardViaTaskPatch(): void {
    $payload = ['process_flow' => ['tasks' => [[
      'task_id' => 'task',
      'approaches' => [[
        'approach_id' => 'negotiate',
        'rewards' => ['gold' => 3, 'items' => []],
      ]],
    ]]]];
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn([
      'draft_id' => 'draft-1',
      'revision' => 4,
      'payload' => $payload,
    ]);
    $drafts->expects($this->once())
      ->method('planDraftOperations')
      ->with('draft-1', 4, $this->callback(static function (array $operations): bool {
        $operation = $operations[0] ?? [];
        $approach = $operation['value']['approaches'][0] ?? [];
        return $operation['type'] === 'patch'
          && $operation['path'] === '/process_flow/tasks'
          && $operation['match'] === ['fields' => ['task_id' => 'task']]
          && ($approach['approach_id'] ?? '') === 'negotiate'
          && array_key_exists('xp', $approach['rewards'] ?? []);
      }))
      ->willReturn(['has_changes' => TRUE]);
    $context = new StorylineBuilderGmToolContext(
      'draft-1',
      'editing',
      $drafts,
      $this->createMock(CanonicalDefinitionService::class),
    );

    $result = (new PlanStorylineChoiceRewardRepairTool())->execute([
      'task_id' => 'task',
      'approach_id' => 'negotiate',
    ], $context);

    $this->assertTrue($result['has_changes']);
  }

  public function testRejectsLegacyChoiceApproachShape(): void {
    $drafts = $this->createMock(StorylineAuthoringDraftService::class);
    $drafts->method('getDraft')->willReturn([
      'draft_id' => 'draft-1',
      'revision' => 4,
      'payload' => ['process_flow' => ['branch_choices' => [[
        'decision_id' => 'decision',
        'choice_id' => 'negotiate',
        'approach' => ['rewards' => ['gold' => 3, 'items' => []]],
      ]]]],
    ]);
    $context = new StorylineBuilderGmToolContext(
      'draft-1',
      'editing',
      $drafts,
      $this->createMock(CanonicalDefinitionService::class),
    );
    $this->expectExceptionMessage('storyline_choice_reward_not_found');
    (new PlanStorylineChoiceRewardRepairTool())->execute([
      'task_id' => 'task',
      'approach_id' => 'negotiate',
    ], $context);
  }

}
