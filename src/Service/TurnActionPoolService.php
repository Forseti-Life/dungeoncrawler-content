<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical owner for ordinary, restricted, and reaction turn action pools.
 */
final class TurnActionPoolService {

  /**
   * Build restricted pools from canonical feat overrides.
   *
   * @param array<int|string, array<string, mixed>> $overrides
   *
   * @return array<int, array<string, mixed>>
   */
  public static function buildRestrictedPools(array $overrides): array {
    $pools = [];
    foreach ($overrides as $override) {
      if (!is_array($override)
        || strtolower((string) ($override['modifies'] ?? '')) !== 'turn_actions') {
        continue;
      }
      $remaining = max(0, (int) ($override['extra_actions'] ?? 0));
      $scope = strtolower(trim((string) ($override['extra_action_scope'] ?? '')));
      if ($remaining === 0 || $scope === '') {
        continue;
      }
      $pools[] = [
        'source_id' => (string) ($override['source_feat'] ?? $override['id'] ?? 'restricted-actions'),
        'allowed_scope' => $scope,
        'allowed_scopes' => array_map(
          'strtolower',
          array_map('strval', (array) (
            $override['extra_action_scopes'] ?? []
          ))
        ),
        'remaining' => $remaining,
        'expires' => (string) ($override['expires'] ?? 'end_of_turn'),
      ];
    }
    return $pools;
  }

  /**
   * Check whether a restricted pool can pay an action cost.
   *
   * @param array<string, mixed> $turn
   */
  public static function canSpend(array $turn, string $scope, int $cost = 1): bool {
    $scope = strtolower(trim($scope));
    foreach ((array) ($turn['restricted_action_pools'] ?? []) as $pool) {
      if (is_array($pool)
        && self::poolAllowsScope($pool, $scope)
        && (int) ($pool['remaining'] ?? 0) >= $cost) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Consume ordinary actions first, then a compatible restricted pool.
   *
   * @param array<string, mixed> $turn
   */
  public static function spend(array &$turn, string $scope, int $cost = 1): bool {
    $cost = max(0, $cost);
    if ($cost === 0) {
      return TRUE;
    }
    if ((int) ($turn['actions_remaining'] ?? 0) >= $cost) {
      $turn['actions_remaining'] = (int) $turn['actions_remaining'] - $cost;
      return TRUE;
    }
    if (!self::consumeRestricted($turn, $scope, $cost)) {
      return FALSE;
    }
    $turn['actions_remaining'] = max(0, (int) ($turn['actions_remaining'] ?? 0));
    return TRUE;
  }

  /**
   * Consume only a compatible restricted pool.
   *
   * @param array<string, mixed> $turn
   */
  public static function consumeRestricted(array &$turn, string $scope, int $cost = 1): bool {
    $scope = strtolower(trim($scope));
    $pools = array_values((array) ($turn['restricted_action_pools'] ?? []));
    foreach ($pools as &$pool) {
      if (!is_array($pool)
        || !self::poolAllowsScope($pool, $scope)
        || (int) ($pool['remaining'] ?? 0) < $cost) {
        continue;
      }
      $pool['remaining'] = (int) $pool['remaining'] - $cost;
      $turn['restricted_action_pools'] = $pools;
      return TRUE;
    }
    unset($pool);
    return FALSE;
  }

  /**
   * Whether one restricted pool authorizes the requested action scope.
   *
   * @param array<string, mixed> $pool
   */
  private static function poolAllowsScope(
    array $pool,
    string $scope
  ): bool {
    $scope = strtolower(trim($scope));
    $allowed_scopes = array_map(
      'strtolower',
      array_map('strval', (array) ($pool['allowed_scopes'] ?? []))
    );
    return in_array($scope, $allowed_scopes, TRUE)
      || strtolower(trim((string) (
        $pool['allowed_scope'] ?? ''
      ))) === $scope;
  }
}
