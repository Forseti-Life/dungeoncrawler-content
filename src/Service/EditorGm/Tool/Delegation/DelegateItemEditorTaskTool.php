<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Delegation;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Delegates an item authoring request to the Item Editor GM.
 */
final class DelegateItemEditorTaskTool implements EditorGmToolInterface {

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'delegate_item_editor_task',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Delegate one authorized canonical item creation, item edit, validation, or publication request to the Item Editor GM. The Item Editor GM owns the item definition lifecycle and returns the saved canonical item result.',
      TRUE,
      'EditorGmHarnessService cross-surface delegation to Item Editor GM',
      [
        EditorGmToolDefinition::argument('definition_id', 'string', FALSE, 'Existing canonical item definition ID. Omit for a newly named item; the Item Editor GM allocates its canonical identity.'),
        EditorGmToolDefinition::argument('name', 'string', FALSE, 'Human-readable item name used when creating a new item.'),
        EditorGmToolDefinition::argument('task', 'string', TRUE, 'Complete authorized item creation or edit request, including the requested fields and any exact item ID.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    throw new \LogicException('delegate_item_editor_task_must_run_through_editor_gm_harness');
  }

}
