<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Delegation;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Delegates an institution authoring request to the Institution Editor GM.
 */
final class DelegateInstitutionEditorTaskTool implements EditorGmToolInterface {

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'delegate_institution_editor_task',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Delegate one authorized institution creation, institution edit, stance, membership, or validation request to the Institution Editor GM. The Institution Editor GM plans and applies the revision-safe storyline draft operation and returns the saved draft result.',
      TRUE,
      'EditorGmHarnessService cross-surface delegation to Institution Editor GM',
      [
        EditorGmToolDefinition::argument('draft_id', 'string', FALSE, 'Storyline draft ID; defaults to the delegating surface draft.'),
        EditorGmToolDefinition::argument('institution_id', 'string', FALSE, 'Existing institution ID. Omit for a new institution; the Institution Editor GM derives identity from domain and name.'),
        EditorGmToolDefinition::argument('name', 'string', FALSE, 'Human-readable institution name used when creating a new institution.'),
        EditorGmToolDefinition::argument('task', 'string', TRUE, 'Complete authorized institution creation or edit request, including domain, narrative intent and any known institution references.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    throw new \LogicException('delegate_institution_editor_task_must_run_through_editor_gm_harness');
  }

}
