<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Storyline;

use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\StorylineBuilderGmToolContext;

/** Selects linked rooms for validation by the Room Editor authority. */
final class RevalidateStorylineRoomsTool implements EditorGmToolInterface {

  public function definition(): EditorGmToolDefinition {
    return new EditorGmToolDefinition(
      'revalidate_child_rooms',
      EditorGmToolDefinition::FAMILY_VALIDATION,
      'Revalidate one linked room or all linked rooms using the Room Editor, including missing images.',
      FALSE,
      'RoomEditorService::validationStatus()',
      [
        EditorGmToolDefinition::argument('room_id', 'string', FALSE, 'One linked room ID; omit to validate all linked rooms.'),
        EditorGmToolDefinition::argument('profile', 'string', FALSE, 'editing or publication. Defaults to publication.'),
      ],
    );
  }

  public function execute(array $arguments, EditorGmToolContext $context): array {
    $context = StorylineBuilderGmToolContext::of($context);
    $profile = $arguments['profile'] ?? 'publication';
    if (!is_string($profile) || !in_array($profile, ['editing', 'publication'], TRUE)) {
      throw new \InvalidArgumentException('validation_profile_invalid');
    }
    $specs = (array) ($context->draft()['payload']['objects']['rooms']['generation_specs'] ?? []);
    $ids = array_values(array_unique(array_filter(array_map(
      static fn(array $room): string => trim((string) ($room['room_id'] ?? '')),
      array_filter($specs, 'is_array'),
    ))));
    if (isset($arguments['room_id'])) {
      $id = EditorGmToolContext::requireString($arguments, 'room_id');
      if (!in_array($id, $ids, TRUE)) {
        throw new \InvalidArgumentException('room_not_in_storyline');
      }
      $ids = [$id];
    }
    return ['profile' => $profile, 'room_ids' => $ids];
  }

}
