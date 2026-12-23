<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorWarningReview;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;

/**
 * Marks authored institutions as background worldbuilding outside the flow.
 */
final class MarkStorylineInstitutionsBackgroundTool implements EditorGmToolInterface {

  public function __construct(
    private readonly AccountProxyInterface $account,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'mark_storyline_institutions_background',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'When the author states that institutions do not affect the story, mark them as background worldbuilding so they are no longer prompted for a story-flow tie. Without explicit IDs this targets the institutions currently prompting "How does this institution affect the story?". Pass background false to return them to the story flow.',
      TRUE,
      'EditorWarningReview',
      [
        EditorGmToolDefinition::argument('expected_revision', 'integer', FALSE, 'Optional storyline revision; stale or missing values are accepted.'),
        EditorGmToolDefinition::argument('institution_ids', 'array', FALSE, 'Institution IDs to mark. Omit to target every institution currently prompting for a story-flow tie.'),
        EditorGmToolDefinition::argument('background', 'boolean', FALSE, 'True marks institutions as background worldbuilding; false returns them to the story flow. Defaults to true.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    if (!$this->account->hasPermission('edit canonical dungeoncrawler storylines')) {
      throw new \DomainException('storyline_institution_background_access_denied');
    }
    $draft = $context->draft();
    if (!EditorWarningReview::isEditable('storyline', $draft)) {
      throw new \DomainException('storyline_draft_not_editable');
    }
    $background = TRUE;
    if (array_key_exists('background', $arguments)) {
      if (!is_bool($arguments['background'])) {
        throw new \InvalidArgumentException('argument_invalid:background');
      }
      $background = $arguments['background'];
    }
    $payload = is_array($draft['payload'] ?? NULL) ? $draft['payload'] : [];
    $institutions = is_array($payload['objects']['institutions'] ?? NULL)
      ? array_values($payload['objects']['institutions'])
      : [];
    $indexes = $this->indexById($institutions);
    $targets = $this->targetIds($arguments, $context, $indexes);
    $changed = [];
    foreach ($targets as $institution_id) {
      if (!isset($indexes[$institution_id])) {
        throw new \InvalidArgumentException('storyline_institution_unknown:' . $institution_id);
      }
      $current = $institutions[$indexes[$institution_id]];
      if ((($current['background'] ?? FALSE) === TRUE) !== $background) {
        $changed[] = $institution_id;
      }
    }
    if ($changed === []) {
      return [
        'institution_ids' => $targets,
        'background' => $background,
        'revision' => (int) $draft['revision'],
        'changed' => FALSE,
        'current_state' => $context->status(),
        'assistant_response' => $background
          ? 'No institutions changed; the selected institutions were already background worldbuilding.'
          : 'No institutions changed; the selected institutions were already part of the story flow.',
      ];
    }
    $current_draft = $context->drafts->getDraft($context->draftId);
    if (!EditorWarningReview::isEditable('storyline', $current_draft)) {
      throw new \DomainException('storyline_draft_not_editable');
    }
    $current_payload = is_array($current_draft['payload'] ?? NULL) ? $current_draft['payload'] : [];
    $current_institutions = is_array($current_payload['objects']['institutions'] ?? NULL)
      ? array_values($current_payload['objects']['institutions'])
      : [];
    $current_payload['objects']['institutions'] = $current_institutions;
    $current_indexes = $this->indexById($current_institutions);
    foreach ($changed as $institution_id) {
      if (!isset($current_indexes[$institution_id])) {
        throw new \InvalidArgumentException('storyline_institution_unknown:' . $institution_id);
      }
      $current_payload['objects']['institutions'][$current_indexes[$institution_id]]['background'] = $background;
    }
    $saved = $context->drafts->saveDraft(
      $context->draftId,
      (int) $current_draft['revision'],
      $current_payload,
    );
    $revision = (int) (is_array($saved) ? ($saved['revision'] ?? 0) : 0);
    $context->drafts->validateAndStoreDraft($context->draftId, 'editing');
    $status = $context->drafts->persistedDraftStatus($context->draftId);
    if ($status === NULL) {
      throw new \UnexpectedValueException('storyline_validation_status_persist_failed');
    }
    $context->invalidate();
    return [
      'institution_ids' => $changed,
      'background' => $background,
      'revision' => $revision,
      'changed' => TRUE,
      'current_state' => $status,
      'assistant_response' => $background
        ? sprintf('%d institution(s) marked as background worldbuilding; they are no longer part of the story flow.', count($changed))
        : sprintf('%d institution(s) returned to the story flow.', count($changed)),
    ];
  }

  /**
   * Maps institution IDs to their list indexes in the draft payload.
   *
   * @return array<string,int>
   */
  private function indexById(array $institutions): array {
    $indexes = [];
    foreach (array_values($institutions) as $index => $institution) {
      if (!is_array($institution)) {
        continue;
      }
      $institution_id = trim((string) ($institution['institution_id'] ?? ''));
      if ($institution_id !== '') {
        $indexes[$institution_id] = $index;
      }
    }
    return $indexes;
  }

  /**
   * Resolves the institution IDs to update.
   */
  private function targetIds(array $arguments, StorylineBuilderGmToolContext $context, array $indexes): array {
    if (array_key_exists('institution_ids', $arguments)) {
      $requested = $arguments['institution_ids'];
      if (!is_array($requested) || !array_is_list($requested)) {
        throw new \InvalidArgumentException('argument_invalid:institution_ids');
      }
      $ids = [];
      foreach ($requested as $value) {
        if (!is_string($value) || trim($value) === '') {
          throw new \InvalidArgumentException('argument_invalid:institution_ids');
        }
        $ids[] = trim($value);
      }
      return array_values(array_unique($ids));
    }
    $findings = $context->status()['hierarchy']['creative_findings'] ?? [];
    $ids = [];
    foreach ((array) $findings as $finding) {
      if (!is_array($finding)
        || ($finding['entity_type'] ?? '') !== 'institution'
        || ($finding['finding_code'] ?? $finding['code'] ?? '') !== 'storyline_institution_flow_unlinked') {
        continue;
      }
      $institution_id = trim((string) ($finding['entity_id'] ?? ''));
      if ($institution_id !== '' && isset($indexes[$institution_id])) {
        $ids[] = $institution_id;
      }
    }
    return array_values(array_unique($ids));
  }

}
