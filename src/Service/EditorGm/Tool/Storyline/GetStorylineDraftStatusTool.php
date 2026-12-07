<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;

/**
 * Returns the canonical Storyline Builder completion and validity projection.
 */
final class GetStorylineDraftStatusTool implements EditorGmToolInterface {

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'get_storyline_draft_status',
      EditorGmToolDefinition::FAMILY_VALIDATION,
      'Read the latest persisted validation run and summarize current completion, linked-object findings, warnings, missing content, and next steps without revalidation.',
      FALSE,
      'StorylineAuthoringDraftService::persistedDraftStatus()',
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    $status = $context->drafts->persistedDraftStatus($context->draftId);
    $context->invalidate();
    return $status;
  }

}
