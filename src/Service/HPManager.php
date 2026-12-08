<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * HP Manager service - Manage hit point changes and dying/wounded conditions.
 *
 * @see /docs/dungeoncrawler/issues/combat-engine-service.md (HPManager)
 */
class HPManager {

  protected $database;
  protected $conditionManager;
  protected $zeroHpTransitionService;
  protected ?CombatEffectModifierService $combatEffectModifier;

  public function __construct(Connection $database, ConditionManager $condition_manager, ZeroHpTransitionService $zero_hp_transition_service = NULL, ?CombatEffectModifierService $combat_effect_modifier = NULL) {
    $this->database = $database;
    $this->conditionManager = $condition_manager;
    $this->zeroHpTransitionService = $zero_hp_transition_service ?: new ZeroHpTransitionService();
    $this->combatEffectModifier = $combat_effect_modifier;
  }

  /**
   * Apply damage.
   *
   * PF2e: Temp HP absorbs damage first. Remaining damage reduces current HP.
   * If HP drops to 0 or below, dying condition is applied.
   * REQ 2173: If damage >= 2×max_hp in one hit, instant death (massive damage).
   * REQ 2156: Nonlethal damage reduces to 0 → unconscious, not dying.
   * REQ 2172: death_effect flag → instant death, bypasses dying track.
   * REQ 2153: When dropped to 0 HP, initiative shifts to after attacker.
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#applydamage
   */
  public function applyDamage($participant_id, $damage, $damage_type, $source, $encounter_id, bool $is_nonlethal = FALSE, bool $is_critical = FALSE) {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant) {
      return ['final_damage' => 0, 'new_hp' => 0, 'new_status' => 'not_found'];
    }

    $now = time();
    $base_hp = (int) ($participant['hp'] ?? 0);
    $max_hp = (int) ($participant['max_hp'] ?? 0);
    $temp_hp = (int) ($participant['temp_hp'] ?? 0);
    $damage = max(0, (int) $damage);
    // DEF-2114: Capture original incoming damage BEFORE resistances so the
    // min-1 rule (PF2E req 2114) fires correctly when resistance fully absorbs
    // damage that started > 0.
    $original_damage = $damage;

    // PF2e: Apply damage type resistances/weaknesses if present on participant.
    $entity_data = !empty($participant['entity_data']) ? json_decode($participant['entity_data'], TRUE) : [];
    $resistances = $entity_data['resistances'] ?? [];
    $weaknesses  = $entity_data['weaknesses'] ?? [];
    $immunities = $entity_data['immunities'] ?? [];
    $damage_type_str = strtolower((string) $damage_type);
    $damage_categories = array_map(
      'strtolower',
      array_map('strval', is_array($source)
        ? ($source['damage_categories'] ?? [])
        : [])
    );
    if (!in_array(
      'physical',
      $damage_categories,
      TRUE
    ) && in_array($damage_type_str, [
      'slashing',
      'piercing',
      'bludgeoning',
    ], TRUE)) {
      $damage_categories[] = 'physical';
    }
    $immune = FALSE;
    foreach ($immunities as $immunity) {
      $type = strtolower((string) (
        is_array($immunity) ? ($immunity['type'] ?? '') : $immunity
      ));
      if ($type === $damage_type_str
        || in_array($type, $damage_categories, TRUE)
        || $type === 'all'
      ) {
        $damage = 0;
        $immune = TRUE;
        break;
      }
    }
    $bypass_all_resistance = is_array($source)
      && !empty($source['bypass_all_resistance']);
    $resistance_value = 0;
    if (!$bypass_all_resistance
      && $this->combatEffectModifier !== NULL
      && (
        $is_critical
        || (is_array($source)
          && !empty($source['is_precision_damage']))
      )) {
      $resistance_value = max(
        $resistance_value,
        $this->combatEffectModifier
          ->resolveCriticalPrecisionResistance(
            (string) ($participant['entity_id'] ?? $participant_id)
          )
      );
    }
    foreach ($bypass_all_resistance ? [] : $resistances as $r) {
      $type = strtolower((string) ($r['type'] ?? ''));
      if ($type === $damage_type_str
        || in_array($type, $damage_categories, TRUE)
        || $type === 'all') {
        $resistance_value = max(
          $resistance_value,
          (int) ($r['value'] ?? 0)
        );
      }
    }
    if (!$bypass_all_resistance
      && $this->combatEffectModifier !== NULL
      && in_array('physical', $damage_categories, TRUE)) {
      $entity_ref = (string) (
        $participant['entity_id']
        ?? $participant['entity_ref']
        ?? $participant_id
      );
      $active = $this->combatEffectModifier->resolve(
        $entity_ref,
        'physical_resistance',
        ['against_entity_ref' => (string) (
          is_array($source)
            ? ($source['entity_ref'] ?? $source['actor_id'] ?? '')
            : ''
        )]
      );
      $resistance_value = max(
        $resistance_value,
        (int) ($active['value'] ?? 0)
      );
    }
    if (!$bypass_all_resistance
      && $this->combatEffectModifier !== NULL) {
      $entity_ref = (string) (
        $participant['entity_id']
        ?? $participant['entity_ref']
        ?? $participant_id
      );
      foreach (array_unique(array_merge(
        [$damage_type_str],
        $damage_categories
      )) as $resistance_type) {
        if ($resistance_type === '') {
          continue;
        }
        $active = $this->combatEffectModifier->resolve(
          $entity_ref,
          'resistance:' . $resistance_type,
          ['against_entity_ref' => (string) (
            is_array($source)
              ? ($source['entity_ref'] ?? $source['actor_id'] ?? '')
              : ''
          )]
        );
        $resistance_value = max(
          $resistance_value,
          (int) ($active['value'] ?? 0)
        );
      }
    }
    $damage = max(0, $damage - $resistance_value);
    // PF2E req 2114: after resistances, original damage > 0 means final must be >= 1.
    foreach ($weaknesses as $w) {
      if (strtolower((string) ($w['type'] ?? '')) === $damage_type_str) {
        $damage += (int) ($w['value'] ?? 0);
        break;
      }
    }
    if ($this->combatEffectModifier !== NULL
      && is_array($source)
      && (
        !array_key_exists('apply_contextual_weakness', $source)
        || !empty($source['apply_contextual_weakness'])
      )) {
      $entity_ref = (string) (
        $participant['entity_id']
        ?? $participant['entity_ref']
        ?? $participant_id
      );
      $damage += $this->combatEffectModifier
        ->resolveElementalWeaknessBonus(
          $entity_ref,
          $damage_type_str,
          (array) ($source['traits'] ?? [])
        );
    }
    if ($this->combatEffectModifier !== NULL) {
      $entity_ref = (string) (
        $participant['entity_id']
        ?? $participant['entity_ref']
        ?? $participant_id
      );
      foreach ($this->combatEffectModifier
        ->resolveDamageWeaknessPayloads($entity_ref) as $payload) {
        $types = array_map(
          'strtolower',
          array_map('strval', (array) (
            $payload['damage_types'] ?? []
          ))
        );
        $linked = strtolower(trim((string) (
          $payload['linked_condition'] ?? ''
        )));
        if (($types === []
            || in_array($damage_type_str, $types, TRUE)
            || array_intersect(
              $types,
              $damage_categories
            ) !== [])
          && ($linked === ''
            || $this->conditionManager->hasCondition(
              (int) $participant_id,
              $linked,
              (int) $encounter_id
            ))) {
          $damage += max(0, (int) ($payload['value'] ?? 0));
        }
      }
    }
    if (!$immune
      && $original_damage > 0
      && $damage < 1
      && $damage_type_str !== '') {
      $damage = 1;
    }

    // PF2e: Temp HP absorbs damage first.
    $temp_absorbed = 0;
    if ($temp_hp > 0 && $damage > 0) {
      $temp_absorbed = min($temp_hp, $damage);
      $remaining_damage = $damage - $temp_absorbed;
      $new_temp_hp = $temp_hp - $temp_absorbed;
    }
    else {
      $remaining_damage = $damage;
      $new_temp_hp = $temp_hp;
    }

    // DEF-2151: Clamp to 0 — HP must never be stored as negative.
    $new_hp = max(0, $base_hp - $remaining_damage);
    $participant_entity_ref = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
    $participant_entity_ref = is_array($participant_entity_ref) ? $participant_entity_ref : [];
    $hero_defiance_used = FALSE;
    $hero_defiance = $participant_entity_ref['features']['featEffects']['available_actions']
      ?? [];
    $hero_defiance_owned = FALSE;
    foreach ((array) $hero_defiance as $bucket) {
      foreach ((array) $bucket as $action) {
        if (is_array($action) && ($action['id'] ?? '') === 'heros-defiance') {
          $hero_defiance_owned = TRUE;
          break 2;
        }
      }
    }
    $focus = (int) (
      $participant_entity_ref['state']['resources']['focusPoints']['current']
      ?? $participant_entity_ref['champion_state']['focus_pool']['current']
      ?? 0
    );
    if ($new_hp === 0
      && !$is_nonlethal
      && $hero_defiance_owned
      && empty($participant_entity_ref['champion_state']['code_suspended'])
      && $focus > 0) {
      $spent = (new FocusSpellRuntimeService())->spend(
        $participant_entity_ref,
        'heros-defiance'
      );
      $new_hp = 1;
      $hero_defiance_used = TRUE;
      $participant_entity_ref = $spent['state'];
      $participant_entity_ref['hero_defiance_used_round'] = time();
    }
    $is_defeated = $new_hp <= 0 ? 1 : (int) ($participant['is_defeated'] ?? 0);

    $txn = $this->database->startTransaction();

    $participant_updates = [
      'hp' => $new_hp,
      'temp_hp' => $new_temp_hp,
      'is_defeated' => $is_defeated,
      'updated' => $now,
    ];
    if ($hero_defiance_used) {
      $participant_updates['entity_ref'] = json_encode(
          $participant_entity_ref,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }
    $this->database->update('combat_participants')
      ->fields($participant_updates)
      ->condition('id', $participant_id)
      ->execute();

    $this->database->insert('combat_damage_log')
      ->fields([
        'encounter_id' => $encounter_id,
        'participant_id' => $participant_id,
        'amount' => $damage,
        'damage_type' => $damage_type,
        'source' => is_string($source) ? $source : json_encode($source),
        'hp_before' => $base_hp,
        'hp_after' => $new_hp,
        'created' => $now,
      ])
      ->execute();

    $death_reason = NULL;
    $is_dead = FALSE;

    if ($is_defeated) {
      $active_conditions = $this->conditionManager->getActiveConditions((int) $participant_id, (int) $encounter_id);
      $existing_dying = 0;
      $wounded = 0;
      $doomed = 0;
      $already_dying = FALSE;
      foreach ($active_conditions as $cond) {
        if (($cond['condition_type'] ?? '') === 'dying') {
          $already_dying = TRUE;
          $existing_dying = max($existing_dying, (int) ($cond['value'] ?? 0));
        }
        elseif (($cond['condition_type'] ?? '') === 'wounded') {
          $wounded = max($wounded, (int) ($cond['value'] ?? 0));
        }
        elseif (($cond['condition_type'] ?? '') === 'doomed') {
          $doomed = max($doomed, (int) ($cond['value'] ?? 0));
        }
      }

      $transition = $this->zeroHpTransitionService->resolveDamageToZeroHp([
        'base_hp' => $base_hp,
        'max_hp' => $max_hp,
        'remaining_damage' => $remaining_damage,
        'is_nonlethal' => $is_nonlethal,
        'is_critical' => $is_critical,
        'already_dying' => $already_dying,
        'existing_dying' => $existing_dying,
        'wounded' => $wounded,
        'doomed' => $doomed,
        'source' => $source,
      ]);

      if (($transition['new_status'] ?? '') === 'dead') {
        $this->database->update('combat_participants')
          ->fields(['status' => 'dead', 'is_defeated' => 1, 'updated' => $now])
          ->condition('id', $participant_id)
          ->execute();
        $this->removeConditionByType((int) $participant_id, 'dying', (int) $encounter_id);
        $this->removeConditionByType((int) $participant_id, 'unconscious', (int) $encounter_id);
        $is_dead = TRUE;
        $death_reason = $transition['death_reason'] ?? 'dead';
      }
      elseif (!empty($transition['apply_dying'])) {
        $this->applyResolvedDyingState(
          (int) $participant_id,
          (int) ($transition['dying_value'] ?? 1),
          (int) $encounter_id
        );
      }
      elseif (!empty($transition['apply_unconscious'])) {
        $this->conditionManager->applyCondition($participant_id, 'unconscious', 1, ['type' => 'encounter', 'remaining' => NULL], $source, $encounter_id);
      }

      $attacker_participant_id = $this->extractAttackerParticipantId($source);
      if ($attacker_participant_id > 0 && $attacker_participant_id !== (int) $participant_id) {
        $this->shiftInitiativeAfterAttacker((int) $encounter_id, (int) $participant_id, $attacker_participant_id);
      }
    }

    // REQ 2170: Receiving damage wakes an unconscious character with HP > 0.
    if (!$is_defeated && $base_hp > 0 && $this->conditionManager->hasCondition($participant_id, 'unconscious', $encounter_id)) {
      $this->removeUnconsciousCondition($participant_id, $encounter_id);
    }

    // GAP-2178: If entity has regeneration_bypassed_by and the damage type matches,
    // flag regeneration as bypassed this turn so startTurn() skips regen healing.
    if ($damage > 0 && !empty($participant['entity_ref'])) {
      $entity_ref_data = json_decode($participant['entity_ref'], TRUE);
      if (!empty($entity_ref_data['regeneration_bypassed_by']) && !empty($entity_ref_data['regeneration'])) {
        $bypass_types = is_array($entity_ref_data['regeneration_bypassed_by'])
          ? $entity_ref_data['regeneration_bypassed_by']
          : [$entity_ref_data['regeneration_bypassed_by']];
        if (in_array($damage_type_str, array_map('strtolower', $bypass_types), TRUE)) {
          $entity_ref_data['regeneration_bypassed'] = TRUE;
          $this->database->update('combat_participants')
            ->fields(['entity_ref' => json_encode($entity_ref_data), 'updated' => $now])
            ->condition('id', $participant_id)
            ->execute();
        }
      }
    }

    $damage_consequences = [];
    if ($damage > 0 && $this->combatEffectModifier !== NULL) {
      $source_ref = $this->resolveDamageSourceParticipantRef(
        $source,
        (int) $encounter_id
      );
      $target_ref = (string) (
        $participant['entity_id']
        ?? $participant['entity_ref']
        ?? $participant_id
      );
      if ($source_ref !== NULL) {
        $damage_consequences = $this->combatEffectModifier
          ->resolveDamageConsequences(
            (string) ($source_ref['entity_ref'] ?? ''),
            $target_ref,
            (int) $damage
          );
        foreach ($damage_consequences as $consequence) {
          $this->conditionManager->applyCondition(
            (int) ($source_ref['participant_id'] ?? 0),
            (string) $consequence['condition'],
            (int) $consequence['value'],
            (array) $consequence['duration'],
            [
              'action_id' => (string) (
                is_array($source)
                  ? ($source['action_id'] ?? 'damage_consequence')
                  : 'damage_consequence'
              ),
              'effect_definition_id' => (string) (
                $consequence['definition_id'] ?? ''
              ),
              'against_entity_ref' => $target_ref,
            ],
            (int) $encounter_id
          );
        }
      }
    }

    $temporary_hp_transfer = NULL;
    if (is_array($source)
      && !empty($source['transfer_damage_as_temporary_hp_to_source'])
      && (
        empty($source['transfer_only_if_target_dead'])
        || $is_dead
      )) {
      $source_ref = $this->resolveDamageSourceParticipantRef(
        $source,
        (int) $encounter_id
      );
      $transferred = max(0, $base_hp - $new_hp);
      if ($source_ref !== NULL && $transferred > 0) {
        $temporary_hp_transfer = $this->applyTemporaryHP(
          (int) ($source_ref['participant_id'] ?? 0),
          $transferred,
          [
            'action_id' => (string) (
              $source['action_id'] ?? 'damage_transfer'
            ),
          ],
          (int) $encounter_id
        );
        $temporary_hp_transfer['participant_id'] = (int) (
          $source_ref['participant_id'] ?? 0
        );
        $temporary_hp_transfer['entity_ref'] = (string) (
          $source_ref['entity_ref'] ?? $source_ref['entity_id'] ?? ''
        );
        $temporary_hp_transfer['expires_after_rounds'] = max(
          1,
          (int) ($source['temporary_hp_duration_rounds'] ?? 1)
        );
      }
    }

    return [
      'final_damage' => $damage,
      'hp_damage' => $remaining_damage,
      'temp_hp_used' => $temp_absorbed,
      'new_hp' => $new_hp,
      'new_temp_hp' => $new_temp_hp,
      'new_status' => $is_dead ? 'dead' : ($is_defeated ? 'defeated' : 'active'),
      'hero_defiance_used' => $hero_defiance_used,
      'death_reason' => $death_reason,
      'damage_consequences' => $damage_consequences,
      'temporary_hp_transfer' => $temporary_hp_transfer,
    ];
  }

  /**
   * Apply healing.
   *
   * Wounded removal posture:
   * - Full HP alone does not clear wounded.
   * - Wounded clears only on explicit recovery lanes (e.g., Treat Wounds / rest).
   * REQ 2170: Wakes unconscious character if they have HP > 0.
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#applyhealing
   */
  public function applyHealing($participant_id, $healing, $source, $encounter_id) {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant) {
      return ['healing_applied' => 0, 'new_hp' => 0];
    }
    if (($participant['status'] ?? '') === 'dead') {
      return ['healing_applied' => 0, 'new_hp' => (int) ($participant['hp'] ?? 0), 'blocked' => 'dead'];
    }

    $now = time();
    $base_hp = (int) ($participant['hp'] ?? 0);
    $max_hp = (int) ($participant['max_hp'] ?? $base_hp);
    $healing = max(0, (int) $healing);
    if ($this->combatEffectModifier !== NULL) {
      $entity_ref_id = (string) (
        $participant['entity_id']
        ?? $participant['entity_ref']
        ?? $participant_id
      );
      $healing = (int) floor(
        $healing * $this->combatEffectModifier
          ->healingMultiplier($entity_ref_id)
      );
    }
    $new_hp = $max_hp > 0 ? min($base_hp + $healing, $max_hp) : $base_hp + $healing;
    $entity_ref = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
    $entity_ref = is_array($entity_ref) ? $entity_ref : [];
    $cleared_reckless_abandon = $max_hp > 0
      && $new_hp * 2 > $max_hp
      && isset($entity_ref['rage_state']['turn_start_states']['rage_turn_start']);
    if ($cleared_reckless_abandon) {
      unset($entity_ref['rage_state']['turn_start_states']['rage_turn_start']);
    }

    $healing_updates = [
      'hp' => $new_hp,
      'is_defeated' => $new_hp > 0 ? 0 : (int) ($participant['is_defeated'] ?? 0),
      'status' => $new_hp > 0 ? 'active' : (string) ($participant['status'] ?? 'active'),
      'updated' => $now,
    ];
    if ($cleared_reckless_abandon) {
      $healing_updates['entity_ref'] = json_encode(
        $entity_ref,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
      );
    }
    $this->database->update('combat_participants')
      ->fields($healing_updates)
      ->condition('id', $participant_id)
      ->execute();

    if ($new_hp >= $max_hp && $this->shouldRemoveWoundedAfterHealingSource($source)) {
      $this->removeConditionByType($participant_id, 'wounded', $encounter_id);
    }

    // REQ 2170: Healing wakes an unconscious character (HP > 0 after heal).
    if ($new_hp > 0 && $this->conditionManager->hasCondition($participant_id, 'unconscious', $encounter_id)) {
      $this->removeUnconsciousCondition($participant_id, $encounter_id);
    }
    if ($new_hp > 0 && $this->conditionManager->hasCondition($participant_id, 'dying', $encounter_id)) {
      $this->removeConditionByType((int) $participant_id, 'dying', (int) $encounter_id);
    }

    return [
      'healing_applied' => $new_hp - $base_hp,
      'new_hp' => $new_hp,
    ];
  }

  /**
   * Restore a recently dead participant through a validated resurrection effect.
   */
  public function reviveAtHp(
    int $participant_id,
    int $hp,
    int $wounded_value,
    string $source,
    int $encounter_id
  ): array {
    $participant = $this->loadParticipant($participant_id);
    if (!is_array($participant) || (int) ($participant['hp'] ?? 0) > 0) {
      throw new \RuntimeException('Ultimate Mercy target must be dead at 0 HP.');
    }
    $new_hp = max(1, $hp);
    $this->database->update('combat_participants')
      ->fields([
        'hp' => $new_hp,
        'is_defeated' => 0,
        'status' => 'active',
        'updated' => time(),
      ])
      ->condition('id', $participant_id)
      ->execute();
    foreach ($this->conditionManager->getActiveConditions(
      $participant_id,
      $encounter_id
    ) as $condition) {
      if (in_array(
        strtolower((string) ($condition['condition_type'] ?? '')),
        ['unconscious', 'dying'],
        TRUE
      )) {
        $this->conditionManager->removeCondition(
          $participant_id,
          (int) ($condition['id'] ?? 0),
          $encounter_id
        );
      }
    }
    $this->conditionManager->applyCondition(
      $participant_id,
      'wounded',
      max(1, $wounded_value),
      ['type' => 'encounter', 'remaining' => NULL],
      $source,
      $encounter_id
    );
    return [
      'revived' => TRUE,
      'new_hp' => $new_hp,
      'wounded' => max(1, $wounded_value),
    ];
  }

  /**
   * Apply temporary HP.
   *
   * PF2e: Temp HP does not stack. If the participant already has temp HP,
   * keep whichever value is higher (new or existing). Temp HP cannot be
   * restored by healing.
   *
   * @param int $participant_id
   *   The combat participant ID.
   * @param int $temp_hp
   *   The temp HP amount to grant.
   * @param string|array $source
   *   Source of temp HP (e.g. "False Life spell").
   * @param int $encounter_id
   *   The encounter ID.
   *
   * @return array
   *   Keys: temp_hp_before, temp_hp_after, applied (bool).
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#applytemporaryhp
   */
  public function applyTemporaryHP($participant_id, $temp_hp, $source, $encounter_id) {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant) {
      return ['temp_hp_before' => 0, 'temp_hp_after' => 0, 'applied' => FALSE];
    }

    $current_temp = (int) ($participant['temp_hp'] ?? 0);
    $new_temp = max(0, (int) $temp_hp);

    // PF2e: Temp HP doesn't stack — take the higher value.
    if ($new_temp <= $current_temp) {
      return [
        'temp_hp_before' => $current_temp,
        'temp_hp_after' => $current_temp,
        'applied' => FALSE,
      ];
    }

    $this->database->update('combat_participants')
      ->fields([
        'temp_hp' => $new_temp,
        'updated' => time(),
      ])
      ->condition('id', $participant_id)
      ->execute();

    return [
      'temp_hp_before' => $current_temp,
      'temp_hp_after' => $new_temp,
      'applied' => TRUE,
    ];
  }

  /**
   * Restore temporary HP to a lower source-owned value after an effect ends.
   *
   * Unlike applyTemporaryHP, this is an explicit lifecycle replacement and
   * must be called only by the effect owner.
   */
  public function replaceTemporaryHP($participant_id, int $temp_hp, string $source, int $encounter_id): array {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant) {
      throw new \RuntimeException("Temporary HP owner target {$participant_id} is unavailable.");
    }
    $before = (int) ($participant['temp_hp'] ?? 0);
    $after = max(0, $temp_hp);
    $this->database->update('combat_participants')
      ->fields([
        'temp_hp' => $after,
        'updated' => time(),
      ])
      ->condition('id', (int) $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->execute();
    return [
      'source' => $source,
      'temp_hp_before' => $before,
      'temp_hp_after' => $after,
      'applied' => $before !== $after,
    ];
  }

  /**
   * Check death condition.
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#checkdeathcondition
   */
  public function checkDeathCondition($participant_id, $encounter_id, ?int $hp_override = NULL, ?int $max_hp_override = NULL) {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant) {
      return ['is_dead' => FALSE, 'death_reason' => ''];
    }

    if (($participant['status'] ?? '') === 'dead') {
      return ['is_dead' => TRUE, 'death_reason' => 'status_dead'];
    }

    $hp = $hp_override ?? (int) ($participant['hp'] ?? 0);
    $max_hp = $max_hp_override ?? (int) ($participant['max_hp'] ?? 0);

    return $this->evaluateDeath($hp, $max_hp);
  }

  /**
   * Apply dying condition.
   *
   * REQ 2154: On a critical hit, apply dying 2 (before wounded adjustment).
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#applydyingcondition
   */
  public function applyDyingCondition($participant_id, $dying_value, $encounter_id, bool $is_critical = FALSE) {
    $active = $this->conditionManager->getActiveConditions($participant_id, $encounter_id);
    $existing_dying = 0;
    $already_dying = FALSE;
    $wounded_value = 0;
    $doomed_value = 0;
    foreach ($active as $cond) {
      if ($cond['condition_type'] === 'dying') {
        $already_dying = TRUE;
        $existing_dying = max($existing_dying, (int) ($cond['value'] ?? 0));
      }
      elseif ($cond['condition_type'] === 'wounded') {
        $wounded_value = max($wounded_value, (int) ($cond['value'] ?? 0));
      }
      elseif ($cond['condition_type'] === 'doomed') {
        $doomed_value = max($doomed_value, (int) ($cond['value'] ?? 0));
      }
    }
    if ($is_critical && $dying_value < 2) {
      $dying_value = 2;
    }
    $effective_dying = $already_dying
      ? ($existing_dying + max(1, (int) $dying_value))
      : ((int) $dying_value + $wounded_value);

    $death_threshold = max(1, 4 - $doomed_value);
    if ($effective_dying >= $death_threshold) {
      $now = time();
      $this->database->update('combat_participants')
        ->fields(['status' => 'dead', 'is_defeated' => 1, 'updated' => $now])
        ->condition('id', $participant_id)
        ->execute();
      $this->removeConditionByType((int) $participant_id, 'dying', (int) $encounter_id);
      $this->removeConditionByType((int) $participant_id, 'unconscious', (int) $encounter_id);
      return ['instant_death' => TRUE, 'doomed' => $doomed_value, 'effective_dying' => $effective_dying, 'threshold' => $death_threshold];
    }

    $this->conditionManager->setConditionValueExact($participant_id, 'dying', $effective_dying, ['type' => 'encounter', 'remaining' => NULL], 'dying_condition', $encounter_id);
    $this->conditionManager->applyCondition($participant_id, 'unconscious', 0, ['type' => 'encounter', 'remaining' => NULL], 'dying_condition', $encounter_id);
    $this->conditionManager->applyCondition($participant_id, 'prone', 0, ['type' => 'encounter', 'remaining' => NULL], 'dying_condition', $encounter_id);

    return TRUE;
  }

  /**
   * Stabilize character.
   *
   * REQ 2160: Character stays at 0 HP (unconscious, NOT healed to 1).
   * REQ 2161/2162: Each time dying is removed, wounded increases by 1 (additive).
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#stabilizecharacter
   */
  public function stabilizeCharacter($participant_id, $encounter_id) {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant || ($participant['status'] ?? '') === 'dead') {
      return FALSE;
    }
    $active = $this->conditionManager->getActiveConditions($participant_id, $encounter_id);

    // Remove dying condition.
    foreach ($active as $cond) {
      if ($cond['condition_type'] === 'dying') {
        $this->conditionManager->removeCondition($participant_id, (int) $cond['id'], $encounter_id);
      }
    }

    // REQ 2161/2162: wounded increases by 1 each time dying is removed.
    $current_wounded = 0;
    foreach ($active as $cond) {
      if ($cond['condition_type'] === 'wounded') {
        $current_wounded = max($current_wounded, (int) ($cond['value'] ?? 0));
      }
    }
    $new_wounded = $current_wounded + 1;
    $this->conditionManager->setConditionValueExact($participant_id, 'wounded', $new_wounded, ['type' => 'persistent', 'remaining' => NULL], 'stabilize', $encounter_id);

    // REQ 2160: Character stays at 0 HP — do NOT set to 1. Remains unconscious.
    $this->database->update('combat_participants')
      ->fields(['hp' => 0, 'is_defeated' => 1, 'updated' => time()])
      ->condition('id', $participant_id)
      ->execute();

    if (!$this->conditionManager->hasCondition((int) $participant_id, 'unconscious', (int) $encounter_id)) {
      $this->conditionManager->applyCondition($participant_id, 'unconscious', 1, ['type' => 'encounter', 'remaining' => NULL], 'stabilize', $encounter_id);
    }

    return TRUE;
  }

  protected function loadParticipant($participant_id): ?array {
    $record = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', $participant_id)
      ->execute()
      ->fetchAssoc();

    return $record ?: NULL;
  }

  /**
   * REQ 2173: evaluateDeath — kept for checkDeathCondition compatibility.
   * The main massive-damage check now lives in applyDamage().
   */
  protected function evaluateDeath(int $hp, int $max_hp): array {
    // Legacy: direct HP threshold check (used by checkDeathCondition standalone).
    if ($max_hp > 0 && $hp <= -1 * $max_hp) {
      return ['is_dead' => TRUE, 'death_reason' => 'hp_threshold'];
    }
    return ['is_dead' => FALSE, 'death_reason' => ''];
  }

  /**
   * REQ 2171: Heroic Recovery — spend a Hero Point to avoid dying.
   *
   * - Removes dying condition entirely (no wounded gain).
   * - HP restored = Con modifier (if positive, else 0).
   */
  public function heroicRecovery($participant_id, $encounter_id, int $con_modifier = 0): array {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant || ($participant['status'] ?? '') === 'dead') {
      return [
        'heroic_recovery' => FALSE,
        'blocked' => 'dead',
        'dying_removed' => FALSE,
        'wounded_added' => FALSE,
        'hp_gained' => 0,
      ];
    }
    $active = $this->conditionManager->getActiveConditions($participant_id, $encounter_id);

    foreach ($active as $cond) {
      if ($cond['condition_type'] === 'dying') {
        $this->conditionManager->removeCondition($participant_id, (int) $cond['id'], $encounter_id);
      }
    }

    $hp_gained = max(0, $con_modifier);
    if ($hp_gained > 0) {
      $this->applyHealing($participant_id, $hp_gained, 'hero_point_recovery', $encounter_id);
    }
    else {
      $this->ensureUnconsciousAtZeroHp((int) $participant_id, (int) $encounter_id);
    }

    return [
      'heroic_recovery' => TRUE,
      'dying_removed' => TRUE,
      'wounded_added' => FALSE,
      'hp_gained' => $hp_gained,
    ];
  }

  /**
   * REQ 2281: Spend ALL Hero Points — stabilize without gaining wounded condition.
   *
   * Distinct from REQ 2171 heroicRecovery() (spend 1 HP): this spends every hero point the
   * character has, removes the dying condition, does NOT add wounded, and keeps HP at 0.
   * REQ 2282: Also usable for familiars/animal companions (caller must pass their participant_id).
   */
  public function heroicRecoveryAllPoints($participant_id, $encounter_id): array {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant || ($participant['status'] ?? '') === 'dead') {
      return [
        'heroic_recovery_all_points' => FALSE,
        'blocked'                    => 'dead',
        'dying_removed'              => FALSE,
        'wounded_added'              => FALSE,
        'hp'                         => (int) ($participant['hp'] ?? 0),
      ];
    }
    $active = $this->conditionManager->getActiveConditions($participant_id, $encounter_id);

    $dying_removed = FALSE;
    foreach ($active as $cond) {
      if ($cond['condition_type'] === 'dying') {
        $this->conditionManager->removeCondition($participant_id, (int) $cond['id'], $encounter_id);
        $dying_removed = TRUE;
      }
    }

    // Ensure character stays at 0 HP (stabilized, not killed).
    $participant = $this->loadParticipant($participant_id);
    if ($participant && (int) ($participant['hp'] ?? 0) !== 0) {
      $this->database->update('combat_participants')
        ->fields(['hp' => 0, 'status' => 'defeated', 'is_defeated' => 1, 'updated' => time()])
        ->condition('id', $participant_id)
        ->execute();
    }
    $this->ensureUnconsciousAtZeroHp((int) $participant_id, (int) $encounter_id);

    return [
      'heroic_recovery_all_points' => TRUE,
      'dying_removed'              => $dying_removed,
      'wounded_added'              => FALSE,
      'hp'                         => 0,
    ];
  }

  /**
   * REQ 2169: Natural recovery — unconscious at 0 HP wakes after 10-min rest.
   * Grants 1 HP and removes unconscious condition.
   */
  public function naturalRecovery($participant_id, $encounter_id): array {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant) {
      return ['error' => 'Participant not found'];
    }
    if (($participant['status'] ?? '') === 'dead') {
      return ['error' => 'Character is dead — natural recovery does not apply'];
    }

    $hp = (int) ($participant['hp'] ?? 0);
    if ($hp > 0) {
      return ['error' => 'Character is not at 0 HP — natural recovery only applies to 0-HP unconscious characters'];
    }

    // Grant 1 HP.
    $this->database->update('combat_participants')
      ->fields(['hp' => 1, 'is_defeated' => 0, 'updated' => time()])
      ->condition('id', $participant_id)
      ->execute();

    $this->removeUnconsciousCondition($participant_id, $encounter_id);

    return ['natural_recovery' => TRUE, 'hp' => 1];
  }

  /**
   * REQ 2170: Wake on interact/loud noise — remove unconscious from HP>0 character.
   */
  public function wakeOnInteract($participant_id, $encounter_id): array {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant) {
      return ['error' => 'Participant not found'];
    }
    if ((int) ($participant['hp'] ?? 0) <= 0) {
      return ['woken' => FALSE, 'reason' => 'Cannot wake — character at 0 HP'];
    }
    if (!$this->conditionManager->hasCondition($participant_id, 'unconscious', $encounter_id)) {
      return ['woken' => FALSE, 'reason' => 'Not unconscious'];
    }

    $this->removeUnconsciousCondition($participant_id, $encounter_id);
    return ['woken' => TRUE];
  }

  /**
   * Remove all active unconscious conditions for a participant.
   */
  protected function removeUnconsciousCondition(int $participant_id, int $encounter_id): void {
    $active = $this->conditionManager->getActiveConditions($participant_id, $encounter_id);
    foreach ($active as $cond) {
      if ($cond['condition_type'] === 'unconscious') {
        $this->conditionManager->removeCondition($participant_id, (int) $cond['id'], $encounter_id);
      }
    }
  }

  protected function ensureUnconsciousAtZeroHp(int $participant_id, int $encounter_id): void {
    $participant = $this->loadParticipant($participant_id);
    if (!$participant) {
      return;
    }
    if ((int) ($participant['hp'] ?? 0) > 0) {
      return;
    }
    if (!$this->conditionManager->hasCondition($participant_id, 'unconscious', $encounter_id)) {
      $this->conditionManager->applyCondition($participant_id, 'unconscious', 1, ['type' => 'encounter', 'remaining' => NULL], 'heroic_recovery', $encounter_id);
    }
  }

  protected function shouldRemoveWoundedAfterHealingSource($source): bool {
    $source_key = '';
    if (is_scalar($source)) {
      $source_key = (string) $source;
    }
    elseif (is_array($source) && is_scalar($source['source'] ?? NULL)) {
      $source_key = (string) $source['source'];
    }
    $source_key = strtolower(trim($source_key));
    if ($source_key === '') {
      return FALSE;
    }

    return in_array($source_key, ['treat_wounds', 'long_rest', 'full_rest'], TRUE);
  }

  /**
   * Remove all active instances of a condition type for a participant.
   */
  protected function removeConditionByType(int $participant_id, string $condition_type, int $encounter_id): void {
    $active = $this->conditionManager->getActiveConditions($participant_id, $encounter_id);
    foreach ($active as $cond) {
      if ($cond['condition_type'] === $condition_type) {
        $this->conditionManager->removeCondition($participant_id, (int) $cond['id'], $encounter_id);
      }
    }
  }

  /**
   * Apply a pre-resolved dying value without additional wounded/critical math.
   */
  protected function applyResolvedDyingState(int $participant_id, int $dying_value, int $encounter_id): void {
    $resolved = max(1, (int) $dying_value);
    $this->conditionManager->setConditionValueExact($participant_id, 'dying', $resolved, ['type' => 'encounter', 'remaining' => NULL], 'dying_condition', $encounter_id);
    $this->conditionManager->applyCondition($participant_id, 'unconscious', 0, ['type' => 'encounter', 'remaining' => NULL], 'dying_condition', $encounter_id);
    $this->conditionManager->applyCondition($participant_id, 'prone', 0, ['type' => 'encounter', 'remaining' => NULL], 'dying_condition', $encounter_id);
  }

  protected function extractAttackerParticipantId($source): int {
    if (!is_array($source)) {
      return 0;
    }
    if (is_numeric($source['attacker_participant_id'] ?? NULL)) {
      return max(0, (int) $source['attacker_participant_id']);
    }
    if (is_numeric($source['attacker'] ?? NULL)) {
      return max(0, (int) $source['attacker']);
    }

    return 0;
  }

  /**
   * Resolve the canonical participant that produced damage.
   *
   * @return array{participant_id:int,entity_ref:string}|null
   */
  protected function resolveDamageSourceParticipantRef(
    mixed $source,
    int $encounter_id
  ): ?array {
    $source = is_array($source) ? $source : [];
    $participant_id = $this->extractAttackerParticipantId($source);
    $participant = NULL;
    if ($participant_id > 0) {
      $participant = $this->database->select('combat_participants', 'p')
        ->fields('p', ['id', 'entity_id', 'entity_ref'])
        ->condition('id', $participant_id)
        ->condition('encounter_id', $encounter_id)
        ->execute()
        ->fetchAssoc();
    }
    else {
      $actor_ref = trim((string) (
        $source['entity_ref']
        ?? $source['actor_id']
        ?? ''
      ));
      if ($actor_ref !== '') {
        $participant = $this->database->select('combat_participants', 'p')
          ->fields('p', ['id', 'entity_id', 'entity_ref'])
          ->condition('encounter_id', $encounter_id)
          ->condition('entity_id', $actor_ref)
          ->range(0, 1)
          ->execute()
          ->fetchAssoc();
      }
    }
    if (!is_array($participant)) {
      return NULL;
    }
    $entity_ref = trim((string) (
      $participant['entity_id']
      ?? $participant['entity_ref']
      ?? ''
    ));
    if ($entity_ref === '') {
      return NULL;
    }
    return [
      'participant_id' => (int) ($participant['id'] ?? 0),
      'entity_ref' => $entity_ref,
    ];
  }

  protected function shiftInitiativeAfterAttacker(int $encounter_id, int $target_id, int $attacker_id): void {
    $attacker = $this->database->select('combat_participants', 'p')
      ->fields('p', ['initiative'])
      ->condition('id', $attacker_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();

    if (!$attacker) {
      return;
    }

    $new_initiative = max(0, (int) ($attacker['initiative'] ?? 0) - 1);
    $this->database->update('combat_participants')
      ->fields(['initiative' => $new_initiative])
      ->condition('id', $target_id)
      ->condition('encounter_id', $encounter_id)
      ->execute();
  }

  /**
   * Apply fall damage to a participant.
   *
   * REQ 2243: damage = floor(feet / 2) bludgeoning; max 1500 ft = 750 damage.
   * REQ 2244: Soft surface (water/snow): treat fall as 20 ft shorter (30 ft if diving).
   * REQ 2245: REQ handled externally (Reflex DC 15 for landed-on creature).
   * REQ 2246: Land prone on any fall damage.
   *
   * @param int $participant_id
   *   DB participant ID.
   * @param int $feet
   *   Distance fallen in feet.
   * @param int $encounter_id
   *   Encounter ID for condition application.
   * @param bool $soft_surface
   *   TRUE if landing on water, snow, or similar.
   * @param bool $is_dive
   *   TRUE if creature dove intentionally (reduces by 30 ft instead of 20).
   *
   * @return array
   *   ['damage' => int, 'land_prone' => bool, 'hp_result' => array]
   */
  public function applyFallDamage(int $participant_id, int $feet, int $encounter_id = 0, bool $soft_surface = FALSE, bool $is_dive = FALSE): array {
    if ($soft_surface) {
      $reduction = $is_dive ? 30 : 20;
      $feet = max(0, $feet - $reduction);
    }
    $feet = min($feet, 1500);
    $damage = (int) floor($feet / 2);

    if ($damage <= 0) {
      return ['damage' => 0, 'land_prone' => FALSE, 'hp_result' => NULL];
    }

    $hp_result = $this->applyDamage($participant_id, $damage, 'bludgeoning', ['source' => 'fall'], $encounter_id);

    // REQ 2246: Land prone on any fall damage.
    if ($encounter_id) {
      $this->conditionManager->applyCondition($participant_id, 'prone', 1, 'persistent', 'fall', $encounter_id);
    }

    return ['damage' => $damage, 'land_prone' => TRUE, 'hp_result' => $hp_result];
  }

}
