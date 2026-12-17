<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\QuestRewardContract;

/**
 * Plans a safe repair of an invalid authored choice reward.
 */
final class PlanStorylineChoiceRewardRepairTool implements EditorGmToolInterface {

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'plan_storyline_choice_reward_repair',
      EditorGmToolDefinition::FAMILY_PLANNING,
      'For an author-requested fix of approach_rewards_invalid, repair the saved task-approach reward without inventing items or changing explicit values. Use the saved task and approach IDs from the finding. Do not use for other edits.',
      FALSE,
      'StorylineAuthoringDraftService::planDraftOperations()',
      [
        EditorGmToolDefinition::argument('task_id', 'string', TRUE, 'Saved task ID from the invalid approach reward finding.'),
        EditorGmToolDefinition::argument('approach_id', 'string', TRUE, 'Saved approach ID from the invalid approach reward finding.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    $task_id = EditorGmToolContext::requireString($arguments, 'task_id');
    $approach_id = EditorGmToolContext::requireString($arguments, 'approach_id');
    $draft = $context->draft();
    $tasks = array_values(array_filter(
      (array) ($draft['payload']['process_flow']['tasks'] ?? []),
      static fn(mixed $task): bool => is_array($task) && ($task['task_id'] ?? NULL) === $task_id,
    ));
    $matches = count($tasks) === 1 ? array_values(array_filter(
      (array) ($tasks[0]['approaches'] ?? []),
      static fn(mixed $approach): bool => is_array($approach) && ($approach['approach_id'] ?? NULL) === $approach_id,
    )) : [];
    if (count($matches) !== 1 || !is_array($matches[0]['rewards'] ?? NULL)) {
      throw new \DomainException('storyline_choice_reward_not_found');
    }
    $approach = $matches[0];
    $reward = $approach['rewards'];
    try {
      QuestRewardContract::validate($reward, $approach_id);
    }
    catch (\RuntimeException) {
      $approach['rewards'] = QuestRewardContract::completeAuthoredReward($reward);
      QuestRewardContract::validate($approach['rewards'], $approach_id);
      $approaches = $tasks[0]['approaches'];
      foreach ($approaches as &$row) {
        if (($row['approach_id'] ?? NULL) === $approach_id) {
          $row = $approach;
        }
      }
      unset($row);
      return (new PlanStorylineDraftOperationsTool())->execute([
        'expected_revision' => (int) $draft['revision'],
        'operations' => [[
          'type' => 'patch',
          'path' => '/process_flow/tasks',
          'match' => ['fields' => ['task_id' => $task_id]],
          'value' => ['approaches' => $approaches],
        ]],
      ], $context);
    }
    throw new \DomainException('storyline_choice_reward_already_valid');
  }

}
