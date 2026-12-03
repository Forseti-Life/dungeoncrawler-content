<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Projects active canonical target effects over a target's durable base state.
 */
final class TargetEffectProjectionService {

  public function __construct(
    private readonly EffectLifecycleService $lifecycle
  ) {}

  /**
   * @param array<string, mixed> $base_state
   *
   * @return array<string, mixed>
   */
  public function project(
    string $scope,
    string $target_id,
    array $base_state
  ): array {
    $state = $base_state;
    $instances = $this->lifecycle->activeTargetEffects(
      $scope,
      $target_id
    );
    foreach ($instances as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      $kind = (string) ($payload['kind'] ?? '');
      if ($kind === 'damage') {
        $damage = array_sum(array_map(
          static fn(mixed $component): int => is_array($component)
            ? (int) ($component['amount'] ?? 0)
            : 0,
          (array) ($payload['components'] ?? [])
        ));
        $state = $this->applyDurabilityDelta($state, -$damage);
      }
      elseif ($kind === 'durability') {
        $state = $this->applyDurabilityDelta(
          $state,
          (int) ($payload['amount'] ?? 0)
        );
      }
      elseif ($kind === 'broken_state') {
        $state['broken'] = (bool) ($payload['broken'] ?? TRUE);
      }
      elseif (in_array($kind, ['object_state', 'hazard_state'], TRUE)) {
        $patch = is_array($payload['state'] ?? NULL)
          ? $payload['state']
          : [];
        $state = array_replace_recursive($state, $patch);
      }
      elseif (in_array(
        $kind,
        ['terrain_overlay', 'visibility', 'cover', 'light'],
        TRUE
      )) {
        $state['active_effects'][] = [
          'kind' => $kind,
          'definition_id' => (string) (
            $instance['definition_id'] ?? $kind
          ),
          'payload' => $payload,
          'source_id' => (string) ($instance['source_id'] ?? ''),
        ];
      }
      elseif (in_array($kind, [
        'zone_create',
        'zone_update',
        'zone_remove',
      ], TRUE)) {
        $state['zone_state'] = $kind === 'zone_remove'
          ? NULL
          : $payload;
      }
    }
    if (array_key_exists('hit_points', $state)
      && is_array($state['hit_points'])) {
      $state['hit_points']['current'] = max(
        0,
        (int) ($state['hit_points']['current'] ?? 0)
      );
      $threshold = (int) (
        $state['hit_points']['broken_threshold']
        ?? $state['broken_threshold']
        ?? 0
      );
      $state['broken'] = (bool) (
        $state['broken']
        ?? ((int) $state['hit_points']['current'] <= $threshold
          && (int) $state['hit_points']['current'] > 0)
      );
    }
    return $state;
  }

  /**
   * @param array<string, mixed> $state
   *
   * @return array<string, mixed>
   */
  private function applyDurabilityDelta(array $state, int $delta): array {
    if (is_array($state['hit_points'] ?? NULL)) {
      $maximum = (int) (
        $state['hit_points']['maximum']
        ?? $state['hit_points']['current']
        ?? 0
      );
      $state['hit_points']['current'] = max(
        0,
        min(
          $maximum,
          (int) ($state['hit_points']['current'] ?? 0) + $delta
        )
      );
      return $state;
    }
    if (array_key_exists('hp', $state)) {
      $state['hp'] = max(0, (int) $state['hp'] + $delta);
    }
    return $state;
  }

}
