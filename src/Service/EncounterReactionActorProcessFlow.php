<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Plans one valid off-turn reaction or decline through the standard actor flow.
 */
final class EncounterReactionActorProcessFlow implements ActorProcessFlowInterface {

  public function id(): string {
    return 'encounter_reaction_window';
  }

  public function priority(): int {
    return 1;
  }

  public function supports(array $profile, array $snapshot, array $run_state, array $context = []): bool {
    $actor_id = trim((string) ($profile['actor_id'] ?? ''));
    $window = is_array($snapshot['reaction_window'] ?? NULL)
      ? $snapshot['reaction_window']
      : [];
    return $actor_id !== ''
      && ($window['status'] ?? '') === 'pending'
      && is_array($window['reaction_options'] ?? NULL)
      && $window['reaction_options'] !== [];
  }

  public function decide(array $profile, array $snapshot, array $run_state, array $context = []): ?array {
    $actor_id = trim((string) ($profile['actor_id'] ?? ''));
    $window = is_array($snapshot['reaction_window'] ?? NULL)
      ? $snapshot['reaction_window']
      : [];
    $options = array_values((array) ($window['reaction_options'] ?? []));
    usort($options, static function (array $left, array $right): int {
      $priority = ((int) ($left['priority'] ?? 0)) <=> ((int) ($right['priority'] ?? 0));
      return $priority !== 0
        ? $priority
        : strcasecmp((string) ($left['id'] ?? ''), (string) ($right['id'] ?? ''));
    });
    $choice = $options[0] ?? NULL;
    if (!is_array($choice)) {
      return NULL;
    }
    return [
      'type' => 'intent',
      'reason' => 'A context-valid off-turn reaction is available.',
      'intent' => [
        'type' => 'reaction',
        'actor' => $actor_id,
        'params' => [
          'window_id' => (string) ($window['window_id'] ?? ''),
          'choice_id' => (string) ($choice['id'] ?? ''),
          'decline' => FALSE,
        ],
      ],
    ];
  }

}
