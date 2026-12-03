<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Resolves actor targets through their canonical encounter participant.
 */
final class ActorEffectTargetAdapter implements EffectTargetAdapterInterface {

  public function __construct(
    private readonly ParticipantEffectTargetAdapter $participantAdapter
  ) {}

  public function scope(): string {
    return 'actor';
  }

  public function capabilities(): array {
    return $this->participantAdapter->capabilities();
  }

  public function applyMutation(
    array $target,
    array $mutation,
    array $context
  ): array {
    if ((int) ($target['participant_id'] ?? 0) <= 0) {
      throw new \RuntimeException(
        "Actor effect target '{$target['id']}' must resolve to a participant."
      );
    }
    return $this->participantAdapter->applyMutation(
      $target,
      $mutation,
      $context
    );
  }

}
