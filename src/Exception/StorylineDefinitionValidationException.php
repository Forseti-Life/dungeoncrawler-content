<?php

namespace Drupal\dungeoncrawler_content\Exception;

use Drupal\dungeoncrawler_content\Service\DungeonEditorFindingsInterface;

/**
 * Raised when a storyline definition fails canonical validation.
 */
final class StorylineDefinitionValidationException extends \InvalidArgumentException implements DungeonEditorFindingsInterface {

  public function __construct(
    string $message,
    public readonly array $findings,
  ) {
    parent::__construct($message, 400);
  }

  public function getFindings(): array {
    return $this->findings;
  }

}
