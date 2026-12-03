<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Gunslinger Way, reload, ammunition, and Singular Expertise state.
 */
final class GunslingerRuntimeService {

  public const WAYS = [
    'drifter' => [
      'reload' => 'one-for-one',
      'bonus_feat' => 'sword-and-pistol',
    ],
    'vanguard' => [
      'reload' => 'running-reload',
      'bonus_feat' => NULL,
    ],
    'sniper' => [
      'reload' => 'alacritous-reload',
      'bonus_feat' => NULL,
    ],
    'pistolero' => [
      'reload' => 'pistol-twirl',
      'bonus_feat' => NULL,
    ],
    'reloading' => [
      'reload' => 'quick-draw',
      'bonus_feat' => NULL,
    ],
  ];

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $way = strtolower(trim((string) (
      $character_data['gunslinger_state']['way']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($way !== '' && !isset(self::WAYS[$way])) {
      throw new \RuntimeException("Unsupported Gunslinger Way '{$way}'.");
    }
    $character_data['gunslinger_state'] = array_replace_recursive([
      'way' => $way,
      'weapons' => [],
      'first_reload_round' => 0,
      'next_crossbow_crack_shot' => NULL,
    ], is_array($character_data['gunslinger_state'] ?? NULL)
      ? $character_data['gunslinger_state']
      : []);
    $character_data['class_proficiencies'] = is_array(
      $character_data['class_proficiencies'] ?? NULL
    ) ? $character_data['class_proficiencies'] : [];
    $character_data['weapon_group_proficiencies'] = is_array(
      $character_data['weapon_group_proficiencies'] ?? NULL
    ) ? $character_data['weapon_group_proficiencies'] : [];
    $level = $this->level($character_data);
    $gun_rank = $level >= 13 ? 'legendary' : ($level >= 5 ? 'master' : 'expert');
    foreach (['firearm', 'crossbow'] as $group) {
      $character_data['weapon_group_proficiencies'][$group] = $gun_rank;
    }
    return $character_data;
  }

  /**
   * Select the permanent Gunslinger Way and grant its initial deed.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectWay(array $character_data, string $way): array {
    $way = strtolower(trim($way));
    if (!isset(self::WAYS[$way])) {
      throw new \RuntimeException("Unsupported Gunslinger Way '{$way}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['gunslinger_state']['way'];
    if ($existing !== '' && $existing !== $way) {
      throw new \RuntimeException(
        "Gunslinger Way '{$existing}' is permanent and cannot be changed to '{$way}'."
      );
    }
    $character_data['gunslinger_state']['way'] = $way;
    $character_data['subclass'] = $way;
    $character_data['basicInfo']['subclass'] = $way;
    $bonus_feat = self::WAYS[$way]['bonus_feat'];
    if ($bonus_feat !== NULL) {
      $character_data['features']['feats'] = is_array(
        $character_data['features']['feats'] ?? NULL
      ) ? $character_data['features']['feats'] : [];
      $ids = array_column($character_data['features']['feats'], 'id');
      if (!in_array($bonus_feat, $ids, TRUE)) {
        $character_data['features']['feats'][] = [
          'id' => $bonus_feat,
          'name' => ucwords(str_replace('-', ' ', $bonus_feat)),
          'slot_type' => 'way',
          'gained_at_level' => 1,
        ];
      }
    }
    return $character_data;
  }

  /**
   * Reload one firearm/crossbow and project Crossbow Crack Shot.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $weapon
   *
   * @return array<string, mixed>
   */
  public function reload(
    array $character_data,
    array $weapon,
    int $round,
    bool $has_free_hand = TRUE
  ): array {
    $character_data = $this->initialize($character_data);
    $group = strtolower((string) ($weapon['group'] ?? ''));
    if (!in_array($group, ['firearm', 'crossbow'], TRUE)) {
      throw new \RuntimeException('Reload requires a firearm or crossbow.');
    }
    if (!$has_free_hand
      && empty(
        $character_data['features']['featEffects']['feat_overrides']['dual-weapon-reload-gunslinger']
      )) {
      throw new \RuntimeException('Reload requires a free hand.');
    }
    $key = $this->weaponKey($weapon);
    $character_data['gunslinger_state']['weapons'][$key] = [
      'loaded' => TRUE,
      'reloaded_round' => $round,
    ];
    if ($group === 'crossbow'
      && (int) $character_data['gunslinger_state']['first_reload_round'] !== $round
      && !empty(
        $character_data['features']['featEffects']['feat_overrides']['crossbow-crack-shot']
      )) {
      $character_data['gunslinger_state']['first_reload_round'] = $round;
      $character_data['gunslinger_state']['next_crossbow_crack_shot'] = $key;
    }
    return $character_data;
  }

  /**
   * Consume a loaded shot and any pending crossbow reload benefit.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $weapon
   *
   * @return array{character_data:array<string,mixed>,range_bonus:int,precision_per_die:int}
   */
  public function fire(array $character_data, array $weapon): array {
    $character_data = $this->initialize($character_data);
    $key = $this->weaponKey($weapon);
    if (empty($character_data['gunslinger_state']['weapons'][$key]['loaded'])) {
      throw new \RuntimeException("Weapon '{$key}' must be loaded before firing.");
    }
    $character_data['gunslinger_state']['weapons'][$key]['loaded'] = FALSE;
    $crack = (string) (
      $character_data['gunslinger_state']['next_crossbow_crack_shot'] ?? ''
    ) === $key;
    $character_data['gunslinger_state']['next_crossbow_crack_shot'] = $crack
      ? NULL
      : $character_data['gunslinger_state']['next_crossbow_crack_shot'];
    return [
      'character_data' => $character_data,
      'range_bonus' => $crack ? 10 : 0,
      'precision_per_die' => $crack
        ? (!empty($weapon['target_flat_footed'])
          && strtolower((string) ($weapon['weapon_id'] ?? '')) === 'backstabber-crossbow'
          ? 2 : 1)
        : 0,
    ];
  }

  /**
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $weapon
   */
  public function isLoaded(array $character_data, array $weapon): bool {
    $character_data = $this->initialize($character_data);
    return !empty(
      $character_data['gunslinger_state']['weapons'][$this->weaponKey($weapon)]['loaded']
    );
  }

  /**
   * Resolve the rank for a firearm or crossbow by level.
   *
   * @param array<string, mixed> $character_data
   */
  public function singularExpertiseRank(array $character_data): string {
    $level = $this->level($character_data);
    return $level >= 13 ? 'legendary' : ($level >= 5 ? 'master' : 'expert');
  }

  /**
   * @param array<string, mixed> $weapon
   */
  private function weaponKey(array $weapon): string {
    $key = trim((string) (
      $weapon['instance_id']
      ?? $weapon['weapon_instance_id']
      ?? $weapon['weapon_id']
      ?? $weapon['id']
      ?? ''
    ));
    if ($key === '') {
      throw new \RuntimeException('Reload and fire actions require a weapon identifier.');
    }
    return $key;
  }

  /**
   * @param array<string, mixed> $character_data
   */
  private function level(array $character_data): int {
    return max(1, (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    ));
  }

}
