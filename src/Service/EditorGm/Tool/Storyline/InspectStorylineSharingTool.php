<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\StorylineSharedObjectInspector;

/**
 * Inspects shared direct references between two storyline drafts.
 */
final class InspectStorylineSharingTool implements EditorGmToolInterface {

  public function __construct(private readonly StorylineSharedObjectInspector $inspector) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'inspect_storyline_sharing',
      EditorGmToolDefinition::FAMILY_CONTEXT,
      'List available storyline drafts or compare this draft with another for shared direct object identities. This does not inspect indirect objects, establish ownership, pin versions, or create a dependency.',
      FALSE,
      'StorylineSharedObjectInspector::compare()',
      [EditorGmToolDefinition::argument('other_draft_id', 'string', FALSE, 'Draft ID to compare; omit to list available drafts.')],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    if (isset($arguments['other_draft_id']) && !is_string($arguments['other_draft_id'])) {
      throw new \InvalidArgumentException('storyline_sharing_other_draft_id_invalid');
    }
    $other_id = trim($arguments['other_draft_id'] ?? '');
    if ($other_id === '') {
      return [
        'drafts' => array_values(array_map(
          static fn(array $draft): array => array_intersect_key($draft, array_flip(['draft_id', 'storyline_id', 'title', 'revision', 'status'])),
          array_filter($context->drafts->listDrafts(), static fn(array $draft): bool => $draft['draft_id'] !== $context->draftId),
        )),
        'note' => 'These are draft candidates, not evidence of ownership or published versions. Archived drafts are not listed.',
      ];
    }
    $left = $context->drafts->getDraft($context->draftId);
    $right = $context->drafts->getDraft($other_id);
    $result = $this->inspector->compare(
      $context->drafts->previewTemplateDefinition($context->draftId),
      $context->drafts->previewTemplateDefinition($other_id),
    );
    if (
      (int) $left['revision'] !== (int) $context->drafts->getDraft($context->draftId)['revision']
      || (int) $right['revision'] !== (int) $context->drafts->getDraft($other_id)['revision']
    ) {
      throw new \RuntimeException('storyline_sharing_draft_revision_changed');
    }
    $result['drafts'] = [
      ['draft_id' => $context->draftId, 'revision' => (int) $left['revision'], 'status' => (string) $left['status']],
      ['draft_id' => $other_id, 'revision' => (int) $right['revision'], 'status' => (string) $right['status']],
    ];
    return $result;
  }

}
