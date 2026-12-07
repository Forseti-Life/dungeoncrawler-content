<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical state authority for Monk Ki and Path to Perfection choices.
 */
final class MonkRuntimeService {

  public const SAVES = ['fortitude', 'reflex', 'will'];

  public function __construct(
    private readonly FocusSpellRuntimeService $focus =
      new FocusSpellRuntimeService()
  ) {}

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $level = max(1, (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    ));
    $state = is_array($character_data['monk_state'] ?? NULL)
      ? $character_data['monk_state']
      : [];
    $state = array_replace_recursive([
      'focus_pool' => ['current' => 1, 'maximum' => 1],
      'ki_spells' => [],
      'save_paths' => [],
      'legendary_save_path' => NULL,
    ], $state);
    $state['level'] = $level;
    $character_data['monk_state'] = $state;
    return $this->focus->ensurePool(
      $character_data,
      1,
      'monk:base',
      FALSE
    );
  }

  /**
   * Grant one Ki spell and one Focus Point, capped at three.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function grantKiSpell(array $character_data, string $spell_id): array {
    $character_data = $this->initialize($character_data);
    $spell_id = strtolower(trim($spell_id));
    if ($spell_id === '') {
      throw new \RuntimeException('Ki spell ID is required.');
    }
    return $this->focus->grant(
      $character_data,
      [$spell_id],
      'monk',
      'monk:' . $spell_id,
      TRUE,
      TRUE
    );
  }

  /**
   * Choose a Master Path save or the selected save's Legendary upgrade.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectSavePath(
    array $character_data,
    string $save,
    bool $legendary = FALSE
  ): array {
    $character_data = $this->initialize($character_data);
    $save = strtolower(trim($save));
    if (!in_array($save, self::SAVES, TRUE)) {
      throw new \RuntimeException("Unsupported Monk save path '{$save}'.");
    }
    $paths = array_values((array) $character_data['monk_state']['save_paths']);
    if ($legendary) {
      if (!in_array($save, $paths, TRUE)) {
        throw new \RuntimeException('Legendary Path must upgrade a selected save path.');
      }
      $character_data['monk_state']['legendary_save_path'] = $save;
      return $character_data;
    }
    if (in_array($save, $paths, TRUE)) {
      throw new \RuntimeException("Save path '{$save}' is already selected.");
    }
    if (count($paths) >= 2) {
      throw new \RuntimeException('A Monk can select only two Master Path saves.');
    }
    $paths[] = $save;
    $character_data['monk_state']['save_paths'] = $paths;
    return $character_data;
  }

  /**
   * Spend one Focus Point for a known Ki spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function spendFocusPoint(array $character_data, string $spell_id): array {
    $character_data = $this->initialize($character_data);
    $spell_id = strtolower(trim($spell_id));
    return $this->focus->spend(
      $character_data,
      $spell_id
    )['state'];
  }

  /**
   * Refocus through meditation, respecting Domain-style 2/3 point feats.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function refocus(
    array $character_data,
    bool $meditative_focus = FALSE,
    bool $meditative_wellspring = FALSE
  ): array {
    $character_data = $this->initialize($character_data);
    $spent = (int) (
      $character_data['focus_state']['spent_since_refocus']
      ?? $character_data['monk_state']['focus_points_spent_since_refocus']
      ?? 0
    );
    $recovery = 1;
    if ($meditative_wellspring && $spent >= 3) {
      $recovery = 3;
    }
    elseif ($meditative_focus && $spent >= 2) {
      $recovery = 2;
    }
    return $this->focus->refocus($character_data, $recovery);
  }

  /**
   * Resolve the active stance attack profile from canonical effect state.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $action
   *
   * @return array<string, mixed>|null
   */
  public function resolveStanceAttack(array $character_data, array $action): ?array {
    $stance_id = strtolower((string) ($action['id'] ?? ''));
    $active = (array) (
      $character_data['stance_state']['active_stances'] ?? []
    );
    foreach ($active as $stance) {
      if (is_array($stance)
        && strtolower((string) ($stance['stance_id'] ?? '')) === $stance_id) {
        return is_array($action['stance_strike'] ?? NULL)
          ? $action['stance_strike']
          : NULL;
      }
    }
    return NULL;
  }

}
