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
      'For an author-requested fix of choice_approach_rewards_invalid, repair the saved choice reward without inventing items or changing explicit values. Use the saved choice and decision IDs from the finding. Do not use for other edits.',
      FALSE,
      'StorylineAuthoringDraftService::planDraftOperations()',
      [
        EditorGmToolDefinition::argument('decision_id', 'string', TRUE, 'Saved decision ID from the invalid choice reward finding.'),
        EditorGmToolDefinition::argument('choice_id', 'string', TRUE, 'Saved choice ID from the invalid choice reward finding.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    $decision_id = EditorGmToolContext::requireString($arguments, 'decision_id');
    $choice_id = EditorGmToolContext::requireString($arguments, 'choice_id');
    $draft = $context->draft();
    $matches = array_values(array_filter(
      (array) ($draft['payload']['process_flow']['branch_choices'] ?? []),
      static fn(mixed $choice): bool => is_array($choice)
        && ($choice['decision_id'] ?? NULL) === $decision_id
        && ($choice['choice_id'] ?? NULL) === $choice_id,
    ));
    if (count($matches) !== 1 || !is_array($matches[0]['approach']['rewards'] ?? NULL)) {
      throw new \DomainException('storyline_choice_reward_not_found');
    }
    $approach = $matches[0]['approach'];
    $reward = $approach['rewards'];
    try {
      QuestRewardContract::validate($reward, $choice_id);
    }
    catch (\RuntimeException) {
      $approach['rewards'] = QuestRewardContract::completeAuthoredReward($reward);
      QuestRewardContract::validate($approach['rewards'], $choice_id);
      return (new PlanStorylineDraftOperationsTool())->execute([
        'expected_revision' => (int) $draft['revision'],
        'operations' => [[
          'type' => 'patch',
          'path' => '/process_flow/branch_choices',
          'match' => ['fields' => ['decision_id' => $decision_id, 'choice_id' => $choice_id]],
          'value' => ['approach' => $approach],
        ]],
      ], $context);
    }
    throw new \DomainException('storyline_choice_reward_already_valid');
  }

}
