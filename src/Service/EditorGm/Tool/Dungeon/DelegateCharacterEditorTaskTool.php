<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Dungeon;

use Drupal\dungeoncrawler_content\Service\EditorGm\DungeonEditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Delegates character creation and canonical room placement to owning agents.
 */
final class DelegateCharacterEditorTaskTool implements EditorGmToolInterface {

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'delegate_character_editor_task',
      EditorGmToolDefinition::FAMILY_EXECUTION,
      'Ask the Character GM to generate a complete actor, promote it to a canonical actor definition, then ask the Room Editor GM to place it in the requested district room and terrain.',
      TRUE,
      'CharacterCreationService + Character Editor GM + ActorDefinitionMirror + Room Editor GM',
      [
        EditorGmToolDefinition::argument('task', 'string', TRUE, 'Complete author request, including appearance, behavior, room and terrain placement intent.'),
        EditorGmToolDefinition::argument('name', 'string', TRUE, 'Initial human-readable actor name.'),
        EditorGmToolDefinition::argument('ancestry', 'string', FALSE, 'Requested ancestry machine ID; defaults to human.'),
        EditorGmToolDefinition::argument('room_id', 'string', FALSE, 'Target district room ID; omit to use the district entrance room.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    DungeonEditorGmToolContext::of($context);
    throw new \LogicException('delegate_character_editor_task_must_run_through_editor_gm_harness');
  }

}
