<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical runtime authority for Barbarian Rage state and policies.
 */
final class RageRuntimeService {

  public const DURATION_SECONDS = 60;
  public const COOLDOWN_SECONDS = 60;
  public const INSTINCTS = ['animal', 'dragon', 'fury', 'giant', 'spirit'];

  /**
   * Enter Rage in a normalized character-data payload.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $context
   *
   * @return array<string, mixed>
   */
  public function enterRage(array $character_data, array $context = []): array {
    $now = (int) ($context['now'] ?? time());
    $class_id = strtolower((string) ($context['class'] ?? $character_data['class'] ?? $character_data['basicInfo']['class'] ?? ''));
    if ($class_id !== '' && $class_id !== 'barbarian') {
      throw new \RuntimeException('Rage requires a Barbarian character.');
    }

    $state = is_array($character_data['rage_state'] ?? NULL)
      ? $character_data['rage_state']
      : [];
    if (!empty($state['active'])) {
      throw new \RuntimeException('Rage is already active.');
    }
    $cooldown_until = (int) ($state['cooldown_until'] ?? 0);
    $quick_rage = !empty($context['quick_rage']);
    $second_wind = !empty($context['second_wind']);
    $apex_of_fury = !empty($context['apex_of_fury']);
    $rage_count = max(0, (int) ($state['rage_count_since_long_rest'] ?? 0));
    if ($cooldown_until > $now
      && empty($context['ignore_cooldown'])
      && !$quick_rage
      && !$apex_of_fury
      && !($second_wind && $rage_count === 1)) {
      throw new \RuntimeException('Rage is still cooling down.');
    }
    if ($quick_rage
      && (int) ($context['round'] ?? 0) < (int) ($state['quick_rage_ready_round'] ?? 0)) {
      throw new \RuntimeException('Quick Rage requires a full turn outside Rage.');
    }

    $instinct = strtolower(trim((string) (
      $context['instinct']
      ?? $character_data['instinct']
      ?? $character_data['subclass']
      ?? ''
    )));
    if ($instinct !== '' && !in_array($instinct, self::INSTINCTS, TRUE)) {
      throw new \RuntimeException(sprintf("Unsupported Barbarian instinct '%s'.", $instinct));
    }
    $level = max(1, (int) ($context['level'] ?? $character_data['level'] ?? $character_data['basicInfo']['level'] ?? 1));
    $constitution_modifier = (int) (
      $context['constitution_modifier']
      ?? $this->abilityModifier($character_data, 'constitution')
    );
    $temp_hp_before = max(0, (int) (
      $context['temporary_hp']
      ?? $character_data['resources']['hitPoints']['temporary']
      ?? $character_data['temporary_hp']
      ?? 0
    ));
    $temp_hp_granted = max(0, $level + $constitution_modifier);

    $character_data['rage_state'] = [
      'active' => TRUE,
      'instinct' => $instinct,
      'dragon_type' => strtolower(trim((string) ($context['dragon_type'] ?? $character_data['dragon_type'] ?? ''))),
      'spirit_damage_type' => strtolower(trim((string) ($context['spirit_damage_type'] ?? $character_data['spirit_damage_type'] ?? ''))),
      'started_at' => $now,
      'started_round' => max(0, (int) ($context['round'] ?? 0)),
      'expires_round' => max(0, (int) ($context['round'] ?? 0)) > 0
        ? (int) $context['round'] + 10
        : 0,
      'expires_at' => $now + self::DURATION_SECONDS,
      'cooldown_until' => 0,
      'temp_hp_before' => $temp_hp_before,
      'temp_hp_granted' => $temp_hp_granted,
      'temp_hp_floor' => max($temp_hp_before, $temp_hp_granted),
      'source_id' => (string) ($context['source_id'] ?? 'rage'),
      'rage_count_since_long_rest' => $rage_count + 1,
      'fatigued_after_end' => $second_wind && $rage_count === 1,
      'can_voluntarily_end' => FALSE,
    ];
    return $character_data;
  }

  /**
   * End Rage while preserving higher non-Rage temporary HP.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $context
   *
   * @return array<string, mixed>
   */
  public function endRage(array $character_data, array $context = []): array {
    $state = is_array($character_data['rage_state'] ?? NULL)
      ? $character_data['rage_state']
      : [];
    if (empty($state['active'])) {
      throw new \RuntimeException('Rage is not active.');
    }
    $now = (int) ($context['now'] ?? time());
    $quick_rage = !empty($context['quick_rage']);
    $current_round = max(0, (int) ($context['round'] ?? 0));
    $previous_temp_hp = max(0, (int) ($state['temp_hp_before'] ?? 0));
    $current_temp_hp = max(0, (int) (
      $context['current_temporary_hp']
      ?? $state['temp_hp_floor']
      ?? $previous_temp_hp
    ));
    $character_data['rage_state'] = array_replace($state, [
      'active' => FALSE,
      'ended_at' => $now,
      'ended_round' => max(0, (int) ($context['round'] ?? 0)),
      'cooldown_until' => empty($context['skip_cooldown'])
        ? ($quick_rage ? $now : $now + self::COOLDOWN_SECONDS)
        : $now,
      'quick_rage_ready_round' => $quick_rage ? $current_round + 1 : 0,
      'temp_hp_after' => min($previous_temp_hp, $current_temp_hp),
      'fatigued_applied' => !empty($state['fatigued_after_end']),
    ]);
    return $character_data;
  }

  /**
   * Enter Rage when cooldown is already satisfied by a Quick Rage turn.
   *
   * @param array<string, mixed> $state
   */
  public function canEnter(array $state, int $now, int $round = 0, bool $quick_rage = FALSE): bool {
    if (!empty($state['active'])) {
      return FALSE;
    }
    if ((int) ($state['cooldown_until'] ?? 0) <= $now) {
      return TRUE;
    }
    return $quick_rage
      && $round > 0
      && $round >= (int) ($state['quick_rage_ready_round'] ?? 0);
  }

  /**
   * Expire Rage when its one-minute clock has elapsed.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function expireIfNeeded(
    array $character_data,
    int $now,
    int $round = 0,
    bool $quick_rage = FALSE,
    ?int $current_temporary_hp = NULL
  ): array {
    $state = is_array($character_data['rage_state'] ?? NULL)
      ? $character_data['rage_state']
      : [];
    $time_expired = $now >= (int) ($state['expires_at'] ?? 0);
    $round_expired = $round > 0
      && (int) ($state['expires_round'] ?? 0) > 0
      && $round >= (int) $state['expires_round'];
    if (empty($state['active']) || (!$time_expired && !$round_expired)) {
      return $character_data;
    }
    return $this->endRage($character_data, [
      'now' => $now,
      'round' => $round,
      'quick_rage' => $quick_rage,
      'current_temporary_hp' => $current_temporary_hp ?? (int) (
        $character_data['resources']['hitPoints']['temporary']
        ?? $character_data['temporary_hp']
        ?? $state['temp_hp_floor']
        ?? 0
      ),
    ]);
  }

  /**
   * Whether Rage is active.
   */
  public function isActive(array $character_data): bool {
    return !empty($character_data['rage_state']['active']);
  }

  /**
   * Resolve the Rage melee/throw damage bonus for a weapon and level.
   *
   * @param array<string, mixed> $weapon
   */
  public function resolveDamageBonus(array $character_data, array $weapon = [], ?int $level = NULL): int {
    if (!$this->isActive($character_data)) {
      return 0;
    }
    $state = $character_data['rage_state'];
    $level = $level ?? max(1, (int) ($character_data['level'] ?? $character_data['basicInfo']['level'] ?? 1));
    $instinct = strtolower((string) ($state['instinct'] ?? ''));
    $bonus = match ($instinct) {
      'dragon' => 4,
      'spirit' => 3,
      'fury' => 2,
      'giant' => !empty($weapon['is_oversized']) ? 6 : 2,
      default => 2,
    };
    if ($level >= 7) {
      $bonus = match ($instinct) {
        'animal' => 5,
        'dragon' => 8,
        'fury' => 6,
        'giant' => !empty($weapon['is_oversized']) ? 10 : 2,
        'spirit' => 7,
        default => $bonus,
      };
    }
    if ($level >= 15) {
      $bonus = match ($instinct) {
        'animal' => 12,
        'dragon' => 16,
        'fury' => 12,
        'giant' => !empty($weapon['is_oversized']) ? 18 : 2,
        'spirit' => 13,
        default => $bonus,
      };
    }
    $traits = array_map('strtolower', array_map('strval', (array) ($weapon['traits'] ?? [])));
    if (in_array('agile', $traits, TRUE) || !empty($weapon['is_unarmed'])) {
      $bonus = (int) floor($bonus / 2);
    }
    return max(0, $bonus);
  }

  /**
   * Build conditionally active Rage projection fields for shared consumers.
   *
   * @return array<string, mixed>
   */
  public function projectActiveModifiers(array $character_data): array {
    if (!$this->isActive($character_data)) {
      return [
        'active' => FALSE,
        'armor_class' => 0,
        'speed_bonus' => 0,
        'senses' => [],
        'resistances' => [],
      ];
    }
    $state = $character_data['rage_state'];
    $instinct = strtolower((string) ($state['instinct'] ?? ''));
    $level = max(1, (int) ($character_data['level'] ?? $character_data['basicInfo']['level'] ?? 1));
    $resistances = $level >= 9 ? match ($instinct) {
      'animal' => ['piercing', 'slashing'],
      'dragon' => array_values(array_filter([
        'piercing',
        strtolower((string) ($state['dragon_damage_type'] ?? '')),
      ])),
      'fury' => array_values(array_filter([
        'bludgeoning',
        strtolower((string) ($state['fury_resistance_type'] ?? '')),
      ])),
      'giant' => ['physical_weapons'],
      'spirit' => ['negative', 'undead_damage'],
      default => [],
    } : [];
    return [
      'active' => TRUE,
      'instinct' => $instinct,
      'armor_class' => -1,
      'speed_bonus' => 0,
      'senses' => [],
      'resistances' => $resistances,
    ];
  }

  /**
   * Apply a canonical trait/condition action permission to current Rage state.
   */
  public function permitConcentrateUntilTurnEnd(array $character_data, int $round): array {
    if (!$this->isActive($character_data)) {
      throw new \RuntimeException('Moment of Clarity requires active Rage.');
    }
    $character_data['rage_state']['concentrate_permitted_round'] = $round;
    return $character_data;
  }

  /**
   * Extend active Rage with a selected elemental damage state.
   */
  public function selectDamageType(array $character_data, string $type): array {
    if (!$this->isActive($character_data)) {
      throw new \RuntimeException('Damage type can only be selected while raging.');
    }
    $type = strtolower(trim($type));
    $instinct = strtolower((string) ($character_data['rage_state']['instinct'] ?? ''));
    $allowed = match ($instinct) {
      'dragon' => array_values(array_filter([
        strtolower((string) ($character_data['rage_state']['dragon_damage_type'] ?? '')),
      ])),
      'fury' => ['cold', 'electricity', 'fire'],
      'spirit' => ['negative', 'positive'],
      default => [],
    };
    if (!in_array($type, $allowed, TRUE)) {
      throw new \RuntimeException(sprintf("Damage type '%s' is invalid for %s instinct.", $type, $instinct));
    }
    $character_data['rage_state'][$instinct . '_damage_type'] = $type;
    return $character_data;
  }

  /**
   * Apply a Rage-owned size/reach state.
   */
  public function applySizeOverride(array $character_data, string $size, int $clumsy_value = 0): array {
    if (!$this->isActive($character_data)) {
      throw new \RuntimeException('Size override requires active Rage.');
    }
    $character_data['rage_state']['size_override'] = strtolower(trim($size));
    $character_data['rage_state']['clumsy_value'] = max(0, $clumsy_value);
    return $character_data;
  }

  /**
   * Apply a Rage-owned movement mode.
   */
  public function applyMovementMode(array $character_data, string $mode, string $speed_source = 'land'): array {
    if (!$this->isActive($character_data)) {
      throw new \RuntimeException('Movement mode requires active Rage.');
    }
    $character_data['rage_state']['movement_modes'][strtolower(trim($mode))] = strtolower(trim($speed_source));
    return $character_data;
  }

  /**
   * Enter an Animal Rage or Dragon Transformation battle form.
   *
   * @param array<string, mixed> $action
   */
  public function applyBattleForm(array $character_data, array $action): array {
    if (!$this->isActive($character_data)) {
      throw new \RuntimeException('Rage battle forms require active Rage.');
    }
    $requirements = is_array($action['requirements'] ?? NULL)
      ? $action['requirements']
      : [];
    $required_instinct = strtolower(trim((string) ($requirements['instinct'] ?? '')));
    $instinct = strtolower((string) ($character_data['rage_state']['instinct'] ?? ''));
    if ($required_instinct !== '' && $instinct !== $required_instinct) {
      throw new \RuntimeException(sprintf(
        '%s requires the %s instinct.',
        (string) ($action['name'] ?? 'Rage battle form'),
        $required_instinct
      ));
    }
    $character_data['rage_state']['battle_form'] = [
      'source_id' => strtolower((string) ($action['id'] ?? 'rage-battle-form')),
      'form_reference' => (string) ($action['form_reference'] ?? ''),
      'instinct' => $instinct,
      'duration' => (string) ($action['duration'] ?? 'until_rage_ends'),
      'retains_rage_effects' => !empty($action['retains_rage_effects']),
      'retains_own_statistics' => !empty($action['retains_own_statistics']),
      'retains_own_armor_class_and_attack' => !empty($action['retains_own_armor_class_and_attack']),
    ];
    if ($required_instinct === 'dragon') {
      $character_data['rage_state']['size_override'] = 'large';
      $level = max(1, (int) (
        $character_data['basicInfo']['level']
        ?? $character_data['level']
        ?? 1
      ));
      if ($level >= 18) {
        $character_data['rage_state']['battle_form']['fly_speed_bonus_ft'] = (int) (
          $action['level_18_fly_speed_bonus_ft'] ?? 20
        );
        $character_data['rage_state']['battle_form']['damage_bonus'] = (int) (
          $action['level_18_damage_bonus'] ?? 12
        );
        $character_data['rage_state']['battle_form']['breath_bonus'] = (int) (
          $action['level_18_breath_bonus'] ?? 14
        );
      }
    }
    return $character_data;
  }

  /**
   * Activate Come and Get Me state owned by the current Rage.
   *
   * @param array<string, mixed> $action
   */
  public function activateChallengeStance(array $character_data, array $action, int $round): array {
    if (!$this->isActive($character_data)) {
      throw new \RuntimeException('Come and Get Me requires active Rage.');
    }
    $character_data['rage_state']['come_and_get_me'] = TRUE;
    $character_data['rage_state']['come_and_get_me_ac_penalty'] = (int) (
      $action['ac_penalty'] ?? -2
    );
    $character_data['rage_state']['come_and_get_me_flat_footed'] = !empty(
      $action['actor_is_flat_footed']
    );
    $character_data['rage_state']['come_and_get_me_incoming_damage_bonus'] = (int) (
      $action['incoming_damage_bonus'] ?? 2
    );
    $character_data['rage_state']['come_and_get_me_started_round'] = max(0, $round);
    $character_data['rage_state']['come_and_get_me_attackers'] = [];
    return $character_data;
  }

  /**
   * Record an attacker that hit under Come and Get Me.
   */
  public function recordChallengeAttacker(
    array $character_data,
    string $attacker_id,
    int $round
  ): array {
    if (!$this->isActive($character_data)
      || empty($character_data['rage_state']['come_and_get_me'])) {
      return $character_data;
    }
    $attackers = is_array($character_data['rage_state']['come_and_get_me_attackers'] ?? NULL)
      ? $character_data['rage_state']['come_and_get_me_attackers']
      : [];
    $attackers[$attacker_id] = [
      'expires_round' => $round + 1,
      'expires_phase' => 'end_of_turn',
    ];
    $character_data['rage_state']['come_and_get_me_attackers'] = $attackers;
    return $character_data;
  }

  /**
   * Project one willing ally's Share Rage state from the owner.
   *
   * @param array<string, mixed> $owner
   * @param array<string, mixed> $ally
   * @param array<string, mixed> $action
   *
   * @return array<string, mixed>
   */
  public function shareRage(array $owner, array $ally, array $action = []): array {
    if (!$this->isActive($owner)) {
      throw new \RuntimeException('Share Rage requires active Rage.');
    }
    $state = $owner['rage_state'];
    $usage = max(0, (int) ($state['share_rage_uses'] ?? 0));
    $limit = strtolower((string) ($action['usage_limit'] ?? 'once_per_rage'));
    if ($usage > 0 && $limit !== 'unlimited_per_rage') {
      throw new \RuntimeException('Share Rage has already been used during this Rage.');
    }
    $state['share_rage_uses'] = $usage + 1;
    $owner['rage_state'] = $state;
    $ally['shared_rage_state'] = [
      'active' => TRUE,
      'owner_id' => (string) ($action['owner_id'] ?? ''),
      'instinct' => (string) ($state['instinct'] ?? ''),
      'damage_bonus' => $this->resolveDamageBonus($owner),
      'armor_class_penalty' => -1,
      'allows_concentrate' => TRUE,
      'expires_at' => (int) ($state['expires_at'] ?? 0),
      'expires_round' => (int) ($state['expires_round'] ?? 0),
      'shared_benefits' => array_values((array) ($action['shared_benefits'] ?? [])),
    ];
    $ally['rage_state_source'] = $owner['rage_state'];
    return [
      'owner' => $owner,
      'ally' => $ally,
    ];
  }

  /**
   * Project turn-start Rage state such as Reckless Abandon.
   *
   * @param array<string, mixed> $action
   */
  public function applyTurnStartState(
    array $character_data,
    array $action,
    int $current_hp,
    int $maximum_hp
  ): array {
    if (!$this->isActive($character_data)) {
      return $character_data;
    }
    $active = $maximum_hp > 0 && $current_hp * 2 <= $maximum_hp;
    $id = strtolower((string) ($action['modifies'] ?? $action['id'] ?? 'rage_turn_state'));
    if (!$active) {
      unset($character_data['rage_state']['turn_start_states'][$id]);
      return $character_data;
    }
    $character_data['rage_state']['turn_start_states'][$id] = [
      'attack_bonus' => (int) ($action['attack_bonus'] ?? 0),
      'armor_class_penalty' => (int) ($action['armor_class_penalty'] ?? 0),
      'saving_throw_penalty' => (int) ($action['saving_throw_penalty'] ?? 0),
      'duration' => (string) ($action['duration'] ?? 'until_rage_ends'),
    ];
    return $character_data;
  }

  /**
   * Resolve a Perfect Clarity fortune reroll and end Rage.
   */
  public function resolveFortuneReroll(
    array $character_data,
    int $original_roll,
    int $reroll,
    int $modifier,
    array $context = []
  ): array {
    if (!$this->isActive($character_data)) {
      throw new \RuntimeException('Perfect Clarity requires active Rage.');
    }
    $bonus = (int) ($context['reroll_bonus'] ?? 2);
    $original_total = $original_roll + $modifier;
    $rerolled_total = $reroll + $modifier + $bonus;
    $ended = $this->endRage($character_data, $context);
    return [
      'character_data' => $ended,
      'original_total' => $original_total,
      'rerolled_total' => $rerolled_total,
      'selected_total' => max($original_total, $rerolled_total),
      'selected_roll' => $rerolled_total >= $original_total ? $reroll : $original_roll,
      'selected_reroll' => $rerolled_total >= $original_total,
      'rerolled' => TRUE,
    ];
  }

  /**
   * Check whether an action can execute while raging.
   *
   * @param array<int, string> $traits
   */
  public function permitsAction(array $character_data, array $traits, string $activity = ''): bool {
    if (!$this->isActive($character_data)) {
      return TRUE;
    }
    $traits = array_map('strtolower', array_map('strval', $traits));
    $state = $character_data['rage_state'] ?? [];
    $current_round = (int) ($character_data['encounter_round'] ?? 0);
    if ((int) ($state['concentrate_permitted_round'] ?? -1) === $current_round
      && $current_round > 0) {
      return TRUE;
    }
    if (!in_array('concentrate', $traits, TRUE)) {
      return TRUE;
    }
    return strtolower($activity) === 'seek' || in_array('rage', $traits, TRUE);
  }

  /**
   * Return canonical temporary HP owned by the active Rage.
   */
  public function temporaryHpAfterEntry(array $character_data): int {
    $state = is_array($character_data['rage_state'] ?? NULL)
      ? $character_data['rage_state']
      : [];
    return !empty($state['active'])
      ? max(0, (int) ($state['temp_hp_floor'] ?? 0))
      : max(0, (int) ($state['temp_hp_before'] ?? 0));
  }

  /**
   * Resolve a numeric ability score into a modifier.
   *
   * @param array<string, mixed> $character_data
   */
  protected function abilityModifier(array $character_data, string $ability): int {
    $score = $character_data['abilities'][$ability]
      ?? $character_data['ability_scores'][$ability]
      ?? 10;
    if (is_array($score)) {
      $score = $score['score'] ?? 10;
    }
    return (int) floor(((int) $score - 10) / 2);
  }

}
