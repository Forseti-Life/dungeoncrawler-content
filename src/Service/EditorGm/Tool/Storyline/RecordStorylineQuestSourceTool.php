<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;

/**
 * Records a current owned task source without publishing it.
 */
final class RecordStorylineQuestSourceTool implements EditorGmToolInterface {

  /**
   * {@inheritdoc}
   */
  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'record_storyline_quest_source',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Record the inspected exact source of an owned quest task. This does not publish the quest or storyline, establish provenance, or create a dependency.',
      TRUE,
      'StorylineAuthoringDraftService::recordDraftQuestSource()',
      [
        EditorGmToolDefinition::argument('expected_revision', 'integer', FALSE, 'Optional saved draft revision; stale or missing values are accepted.'),
        EditorGmToolDefinition::argument('quest_id', 'string', TRUE, 'Exact task ID in the current draft.'),
        EditorGmToolDefinition::argument('version', 'string', TRUE, 'Exact observed canonical quest version.'),
        EditorGmToolDefinition::argument('observed_source_hash', 'string', TRUE, 'Hash returned by quest reference inspection.'),
      ],
    );
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    $capture = $context->drafts->recordDraftQuestSource(
      $context->draftId,
      is_int($arguments['expected_revision'] ?? NULL) ? $arguments['expected_revision'] : 0,
      EditorGmToolContext::requireString($arguments, 'quest_id'),
      EditorGmToolContext::requireString($arguments, 'version'),
      EditorGmToolContext::requireString($arguments, 'observed_source_hash'),
    );
    $context->invalidate();
    return ['quest_source_capture' => $capture];
  }

}
