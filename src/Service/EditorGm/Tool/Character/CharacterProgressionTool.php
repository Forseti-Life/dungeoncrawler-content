<?php

namespace Drupal\dungeoncrawler_content\Service\EditorGm\Tool\Character;

use Drupal\dungeoncrawler_content\Service\CharacterLevelingService;
use Drupal\dungeoncrawler_content\Service\EditorGm\CharacterCreationGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolContext;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolDefinition;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorGmToolInterface;

/**
 * Exposes canonical progression inspection and level-up start to the GM.
 */
final class CharacterProgressionTool implements EditorGmToolInterface {

  public function __construct(
    private readonly CharacterLevelingService $leveling,
    private readonly string $operation,
  ) {
    if (!in_array($operation, [
      'get_character_progression_status',
      'begin_character_level_up',
    ], TRUE)) {
      throw new \LogicException(
        'Unsupported character progression tool: ' . $operation
      );
    }
  }

  public function definition(): EditorGmToolDefinition {
    $mutating = $this->operation === 'begin_character_level_up';
    return new EditorGmToolDefinition(
      $this->operation,
      $mutating
        ? EditorGmToolDefinition::FAMILY_EXECUTION
        : EditorGmToolDefinition::FAMILY_CONTEXT,
      $mutating
        ? 'Start the next native level-up plan when the character has earned it. The sheet then presents the remaining authoritative choices; do not invent or bypass them.'
        : 'Inspect canonical level, XP, eligibility, active level-up plan, pending choices, and completed choices for this exact character instance.',
      $mutating,
      'CharacterLevelingService',
      [],
    );
  }

  public function execute(
    array $arguments,
    EditorGmToolContext $context
  ): array {
    $context = CharacterCreationGmToolContext::of($context);
    $character_id = (string) $context->draft()['character_id'];
    if ($this->operation === 'get_character_progression_status') {
      return $this->leveling->getStatus($character_id);
    }
    return $this->leveling->triggerLevelUp($character_id);
  }

}
