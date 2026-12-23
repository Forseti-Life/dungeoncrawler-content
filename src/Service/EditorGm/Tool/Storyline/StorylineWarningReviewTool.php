<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorWarningReview;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;

/** Inspects or records an explicitly requested storyline warning decision. */
final class StorylineWarningReviewTool implements EditorGmToolInterface {

  public function __construct(
    private readonly EditorWarningReview $review,
    private readonly AccountProxyInterface $account,
    private readonly bool $update,
  ) {}

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      $this->update ? 'decide_storyline_warning' : 'inspect_storyline_warnings',
      $this->update ? EditorGmToolDefinition::FAMILY_EXECUTION : EditorGmToolDefinition::FAMILY_VALIDATION,
      $this->update
        ? 'Accept or reopen one inspected, current warning when the author semantically approves the pending decision. Use the exact revision and warning ID supplied by the server. Never accept an error, and never treat an unrelated negative answer as warning approval.'
        : 'Inspect current storyline warnings, their review IDs and existing decisions before proposing a correction or an author-directed review.',
      $this->update,
      'EditorWarningReview',
      $this->update ? [
        EditorGmToolDefinition::argument('expected_revision', 'integer', FALSE, 'Optional storyline revision; stale or missing values are accepted.'),
        EditorGmToolDefinition::argument('warning_id', 'string', TRUE, 'Exact ID returned by inspect_storyline_warnings.'),
        EditorGmToolDefinition::argument('decision', 'string', TRUE, 'accept or reopen, as explicitly requested by the author.'),
        EditorGmToolDefinition::argument('expected_accepted', 'boolean', FALSE, 'Previously displayed decision for this warning.'),
        EditorGmToolDefinition::argument('expected_warning_ids', 'array', FALSE, 'Complete previously displayed set of current warning IDs.'),
      ] : [],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    if (!$this->account->hasPermission('edit canonical dungeoncrawler storylines')) {
      throw new \DomainException('storyline_warning_review_access_denied');
    }
    $draft = $context->draft();
    if (!EditorWarningReview::isEditable('storyline', $draft)) {
      throw new \DomainException('storyline_draft_not_editable');
    }
    $validation = $context->drafts->validateDraft($context->draftId, 'editing');
    $warnings = $this->review->warnings('storyline', $context->draftId, $validation);
    if (!$this->update) {
      return ['revision' => (int) $draft['revision'], 'warnings' => $warnings, 'errors' => $validation['errors']];
    }
    $id = EditorGmToolContext::requireString($arguments, 'warning_id');
    $decision = EditorGmToolContext::requireString($arguments, 'decision');
    if (!in_array($decision, ['accept', 'reopen'], TRUE)) {
      throw new \InvalidArgumentException('storyline_warning_decision_invalid');
    }
    if (!isset($warnings[$id])) {
      throw new \DomainException('storyline_warning_changed_or_missing');
    }
    if (array_key_exists('expected_accepted', $arguments)
      && (!is_bool($arguments['expected_accepted']) || $warnings[$id]['accepted'] !== $arguments['expected_accepted'])) {
      throw new \DomainException('storyline_warning_changed_or_missing');
    }
    if (array_key_exists('expected_warning_ids', $arguments)) {
      $expected = $arguments['expected_warning_ids'];
      if (!is_array($expected) || !array_is_list($expected)
        || count(array_filter($expected, static fn($value): bool => is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1)) !== count($expected)) {
        throw new \InvalidArgumentException('storyline_warning_ids_invalid');
      }
      sort($expected);
      $current = array_keys($warnings);
      sort($current);
      if ($expected !== $current) {
        throw new \DomainException('storyline_warning_changed_or_missing');
      }
    }
    $current_draft = $context->drafts->getDraft($context->draftId);
    if (!EditorWarningReview::isEditable('storyline', $current_draft)) {
      throw new \DomainException('storyline_draft_not_editable');
    }
    $this->review->save('storyline', $context->draftId, [$id => $decision === 'accept'], (int) $this->account->id());
    $deferred_check_ids = match ((string) ($warnings[$id]['code'] ?? '')) {
      'storyline_optional_items_missing' => ['content_items'],
      'institution_seat_missing', 'institution_seat_unknown' => ['content_institution_seats'],
      'institution_leader_missing', 'institution_leader_unknown', 'institution_leader_not_member' => ['content_institution_leaders'],
      default => [],
    };
    if ($decision === 'accept' && $deferred_check_ids !== []) {
      $payload = $draft['payload'] ?? [];
      $architecture = is_array($payload['process_flow']['narrative_architecture'] ?? NULL)
        ? $payload['process_flow']['narrative_architecture']
        : [];
      $deferred = is_array($architecture['deferred_checks'] ?? NULL)
        ? $architecture['deferred_checks']
        : [];
      $deferred = array_values(array_unique(array_merge(
        array_values(array_filter(array_map(
          static fn(mixed $value): string => is_string($value) ? trim($value) : '',
          $deferred,
        ))),
        $deferred_check_ids,
      )));
      $payload['process_flow']['narrative_architecture']['deferred_checks'] = $deferred;
      $context->drafts->saveDraft(
        $context->draftId,
        (int) $current_draft['revision'],
        $payload,
      );
    }
    $context->drafts->validateAndStoreDraft($context->draftId, 'editing');
    $status = $context->drafts->persistedDraftStatus($context->draftId);
    if ($status === NULL) {
      throw new \UnexpectedValueException('storyline_validation_status_persist_failed');
    }
    $context->invalidate();
    return [
      'warning_id' => $id,
      'message' => $warnings[$id]['message'],
      'decision' => $decision,
      'current_state' => $status,
      'assistant_response' => $decision === 'accept'
        ? 'The warning was accepted; its underlying finding has not been changed.'
        : 'The warning was reopened.',
    ];
  }

}
