<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;
use Drupal\dungeoncrawler_content\Service\ObjectVersionComparisonService;

/**
 * Compares two stored versions without applying changes.
 */
final class CompareObjectVersionsTool implements EditorGmToolInterface {

  public function __construct(private readonly ObjectVersionComparisonService $comparison) {}

  /**
   * {@inheritdoc}
   */
  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'compare_object_versions',
      EditorGmToolDefinition::FAMILY_CONTEXT,
      'Compare two stored versions of an actor, item, quest, storyline, storyline-local task or institution entry, room, room-local hex or placement, or dungeon. Quests, storylines, rooms, and dungeons require published versions. Report added, removed, and changed fields in plain language. This does not change or merge either version.',
      FALSE,
      'ObjectVersionComparisonService',
      [
        EditorGmToolDefinition::argument('type', 'string', TRUE, 'Object type: actor, item, quest, storyline, task, storyline_institution, room, hex, placement, or dungeon.'),
        EditorGmToolDefinition::argument('id', 'string', TRUE, 'Canonical object ID; for a hex or placement, its room ID; for a task or storyline_institution, its storyline ID.'),
        EditorGmToolDefinition::argument('before_version', 'string', TRUE, 'Earlier stored version; task and storyline_institution use a storyline version, and room, hex, placement, or dungeon use version IDs.'),
        EditorGmToolDefinition::argument('after_version', 'string', TRUE, 'Later stored version; task and storyline_institution use a storyline version, and room, hex, placement, or dungeon use version IDs.'),
        EditorGmToolDefinition::argument('task_id', 'string', FALSE, 'Required for a task: the task ID within the storyline.'),
        EditorGmToolDefinition::argument('institution_id', 'string', FALSE, 'Required for storyline_institution: the institution ID within the storyline. This compares the authored entry, not library versions.'),
        EditorGmToolDefinition::argument('placement_id', 'string', FALSE, 'Required for placement: the instance ID within the room. Compares its placement and embedded definition snapshot.'),
        EditorGmToolDefinition::argument('q', 'integer', FALSE, 'Required for a hex: room-local q coordinate.'),
        EditorGmToolDefinition::argument('r', 'integer', FALSE, 'Required for a hex: room-local r coordinate.'),
      ],
    );
  }

  /**
   * {@inheritdoc}
   */
  public function execute(array $arguments, EditorGmToolContext $context): array {
    StorylineBuilderGmToolContext::of($context)->draft();
    $type = EditorGmToolContext::requireString($arguments, 'type');
    $id = EditorGmToolContext::requireString($arguments, 'id');
    $before = EditorGmToolContext::requireString($arguments, 'before_version');
    $after = EditorGmToolContext::requireString($arguments, 'after_version');
    $changes = match ($type) {
      'actor' => $this->comparison->compareActor($id, $before, $after),
      'item' => $this->comparison->compareItem($id, $before, $after),
      'quest' => $this->comparison->compareQuest($id, $before, $after),
      'storyline' => $this->comparison->compareStoryline($id, $before, $after),
      'task' => $this->comparison->compareTask($id, EditorGmToolContext::requireString($arguments, 'task_id'), $before, $after),
      'storyline_institution' => $this->comparison->compareStorylineInstitution($id, EditorGmToolContext::requireString($arguments, 'institution_id'), $before, $after),
      'room' => $this->comparison->compareRoom($id, $before, $after),
      'hex' => $this->comparison->compareHex($id, $before, $after, EditorGmToolContext::requireInt($arguments, 'q'), EditorGmToolContext::requireInt($arguments, 'r')),
      'placement' => $this->comparison->comparePlacement($id, EditorGmToolContext::requireString($arguments, 'placement_id'), $before, $after),
      'dungeon' => $this->comparison->compareDungeon($id, $before, $after),
      default => throw new \InvalidArgumentException('object_version_type_unsupported:' . $type),
    };
    $result = [
      'type' => $type,
      'id' => $id,
      'before_version' => $before,
      'after_version' => $after,
      'changes' => $changes,
      'note' => 'Lists are compared by position. This comparison does not merge changes into a campaign.',
    ];
    if ($type === 'hex') {
      $result['coordinates'] = ['q' => $arguments['q'], 'r' => $arguments['r']];
    }
    if ($type === 'task') {
      $result['task_id'] = EditorGmToolContext::requireString($arguments, 'task_id');
    }
    if ($type === 'storyline_institution') {
      $result['institution_id'] = EditorGmToolContext::requireString($arguments, 'institution_id');
    }
    if ($type === 'placement') {
      $result['placement_id'] = EditorGmToolContext::requireString($arguments, 'placement_id');
    }
    return $result;
  }

}
