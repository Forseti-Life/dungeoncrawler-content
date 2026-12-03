<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Owns interactive AOE candidate, confirmation, and resume state.
 */
final class AoeTargetSelectionService {

  public const STATE_KEY = 'effect_target_selections';

  public function __construct(
    private readonly EffectMutationContractService $contract
  ) {}

  /**
   * Open or replace an action's target-selection session in game state.
   *
   * @param array<string, mixed> $game_state
   * @param array<string, mixed> $session
   *
   * @return array<string, mixed>
   */
  public function open(array &$game_state, array $session): array {
    $session = $this->contract->validateSelectionSession($session);
    $session['expires_at'] = (int) (
      $session['expires_at'] ?? (time() + 300)
    );
    $game_state[self::STATE_KEY] = is_array(
      $game_state[self::STATE_KEY] ?? NULL
    ) ? $game_state[self::STATE_KEY] : [];
    $game_state[self::STATE_KEY][$session['selection_id']] = $session;
    return $session;
  }

  /**
   * Confirm the legal candidate subset and close the selection session.
   *
   * @param array<string, mixed> $game_state
   * @param array<string, mixed> $confirmation
   *
   * @return array<int, array<string, mixed>>
   */
  public function confirm(
    array &$game_state,
    array $confirmation
  ): array {
    $selection_id = trim((string) (
      $confirmation['selection_id'] ?? ''
    ));
    $session = $game_state[self::STATE_KEY][$selection_id] ?? NULL;
    if (!is_array($session)) {
      throw new \RuntimeException(
        "Target selection '{$selection_id}' is not active."
      );
    }
    if ((int) ($session['expires_at'] ?? 0) > 0
      && (int) $session['expires_at'] < time()) {
      throw new \RuntimeException(
        "Target selection '{$selection_id}' has expired."
      );
    }
    $expected_actor = (string) ($session['actor_id'] ?? '');
    $confirmed_actor = (string) ($confirmation['actor_id'] ?? '');
    if ($expected_actor !== '' && $confirmed_actor !== $expected_actor) {
      throw new \RuntimeException(
        "Target selection '{$selection_id}' belongs to another actor."
      );
    }
    $current_candidates = (array) (
      $confirmation['current_candidates'] ?? []
    );
    if ($current_candidates !== []) {
      $expected_keys = array_values(array_map(
        static fn(array $candidate): string =>
          $candidate['scope'] . ':' . $candidate['id'],
        (array) $session['candidate_targets']
      ));
      $current_keys = array_values(array_map(
        static fn(array $candidate): string =>
          strtolower((string) ($candidate['scope'] ?? ''))
          . ':' . trim((string) ($candidate['id'] ?? '')),
        array_filter($current_candidates, 'is_array')
      ));
      sort($expected_keys);
      sort($current_keys);
      if ($expected_keys !== $current_keys) {
        throw new \RuntimeException(
          "Target selection '{$selection_id}' area changed; refresh and select again."
        );
      }
    }
    $confirmed = $this->contract->validateSelectionConfirmation(
      $confirmation,
      $session
    );
    $game_state[self::STATE_KEY][$selection_id]['status'] = 'confirmed';
    return $confirmed;
  }

  /**
   * Cancel an active target selection.
   *
   * @param array<string, mixed> $game_state
   */
  public function cancel(array &$game_state, string $selection_id): void {
    if (!isset($game_state[self::STATE_KEY][$selection_id])) {
      throw new \RuntimeException(
        "Target selection '{$selection_id}' is not active."
      );
    }
    $game_state[self::STATE_KEY][$selection_id]['status'] = 'cancelled';
  }

}
