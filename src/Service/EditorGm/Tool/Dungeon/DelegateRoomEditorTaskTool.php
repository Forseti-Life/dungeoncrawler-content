<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Defines a Dungeon GM request delegated to the Room Editor GM.
 */
final class DelegateRoomEditorTaskTool implements EditorGmToolInterface {

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'delegate_room_editor_task',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Delegate one authorized room creation, room edit, actor placement, item placement, obstacle placement, or publication to the Room Editor GM. Search the catalog first and pass exact definition IDs in the task. The District GM receives the published room result; it never mutates room contents directly.',
      TRUE,
      'EditorGmHarnessService cross-surface delegation to RoomEditorGmService',
      [
        EditorGmToolDefinition::argument('room_id', 'string', FALSE, 'Existing room ID or authoritative missing room ID. Omit for a newly named room; the Room Editor GM assigns its canonical identity.'),
        EditorGmToolDefinition::argument('name', 'string', TRUE, 'Human-readable room name used only if the room does not exist.'),
        EditorGmToolDefinition::argument('task', 'string', TRUE, 'Complete authorized creation/edit/publication request, including exact room IDs, catalog definition IDs, actor/item/object placement intent, predecessor room, and placement/link intent.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    DungeonEditorGmToolContext::of($context);
    throw new \LogicException('delegate_room_editor_task_must_run_through_editor_gm_harness');
  }

}
