<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * A room command was refused because it introduces validation errors.
 */
final class RoomCommandRejectedException extends \DomainException implements DungeonEditorFindingsInterface {

  public function __construct(
    string $code,
    private readonly array $findings = [],
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($code, 0, $previous);
  }

  public function getFindings(): array {
    return $this->findings;
  }

}
