<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Resolves canonical placed effects when an actor enters one area hex.
 */
final class AreaEntryEffectService {

  public function __construct(
    private readonly EffectLifecycleService $effects,
    private readonly HexUtilityService $hexUtility,
  ) {}

  /**
   * @param array<string,mixed> $game_state
   *
   * @return array<int,array<string,mixed>>
   */
  public function resolveEntry(
    string $actor_id,
    string $room_id,
    array $to_hex,
    array $game_state
  ): array {
    $actor_id = trim($actor_id);
    $room_id = trim($room_id);
    if ($actor_id === '' || $room_id === '') {
      return [];
    }
    $actor = is_array($game_state['entities'][$actor_id] ?? NULL)
      ? $game_state['entities'][$actor_id]
      : [];
    $events = [];
    foreach ($this->effects->activeTargetEffectsByPayloadKind(
      'area_entry_effect'
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (trim((string) ($payload['room_id'] ?? $room_id)) !== $room_id) {
        continue;
      }
      $anchor = is_array($payload['anchor_hex'] ?? NULL)
        ? $payload['anchor_hex']
        : [];
      if (!array_key_exists('q', $anchor)
        || !array_key_exists('r', $anchor)) {
        throw new \UnexpectedValueException(
          'Area entry effect requires an anchor hex.'
        );
      }
      $radius_ft = max(0, (int) (
        $payload['radius_ft'] ?? $payload['size_ft'] ?? 0
      ));
      $distance_ft = $this->hexUtility->distance(
        ['q' => (int) $anchor['q'], 'r' => (int) $anchor['r']],
        ['q' => (int) ($to_hex['q'] ?? 0), 'r' => (int) ($to_hex['r'] ?? 0)]
      ) * 5;
      if ($distance_ft > $radius_ft) {
        continue;
      }
      $minimum_size = strtolower(trim((string) (
        $payload['minimum_size'] ?? ''
      )));
      $size = strtolower(trim((string) (
        $actor['size']
        ?? $actor['space']['size']
        ?? $actor['basicInfo']['size']
        ?? 'medium'
      )));
      if ($minimum_size !== '' && !$this->sizeAtLeast(
        $size,
        $minimum_size
      )) {
        continue;
      }
      if (!empty($payload['requires_corporeal'])) {
        $traits = array_map(
          'strtolower',
          array_map('strval', (array) ($actor['traits'] ?? []))
        );
        if (in_array('incorporeal', $traits, TRUE)) {
          continue;
        }
      }
      $password = (string) ($payload['password'] ?? '');
      $declared_password = (string) (
        $game_state['area_entry_passwords'][$actor_id] ?? ''
      );
      if ($password !== '' && hash_equals(
        strtolower($password),
        strtolower($declared_password)
      )) {
        continue;
      }
      $events[] = [
        'kind' => 'area_entry_trigger',
        'effect_instance_id' => (string) (
          $instance['effect_instance_id'] ?? $instance['id'] ?? ''
        ),
        'definition_id' => (string) (
          $instance['definition_id'] ?? ''
        ),
        'source_actor_id' => (string) (
          $instance['source_id'] ?? $payload['source_actor_id'] ?? ''
        ),
        'entered_actor_id' => $actor_id,
        'room_id' => $room_id,
        'anchor_hex' => [
          'q' => (int) $anchor['q'],
          'r' => (int) $anchor['r'],
        ],
        'entered_hex' => [
          'q' => (int) ($to_hex['q'] ?? 0),
          'r' => (int) ($to_hex['r'] ?? 0),
        ],
        'notification' => strtolower(trim((string) (
          $payload['notification'] ?? 'mental'
        ))),
        'message' => trim((string) (
          $payload['message'] ?? 'Your ward detected an intrusion.'
        )),
      ];
    }
    return $events;
  }

  private function sizeAtLeast(string $size, string $minimum): bool {
    $order = [
      'tiny' => 1,
      'small' => 2,
      'medium' => 3,
      'large' => 4,
      'huge' => 5,
      'gargantuan' => 6,
    ];
    return ($order[$size] ?? 0) >= ($order[$minimum] ?? PHP_INT_MAX);
  }

}
