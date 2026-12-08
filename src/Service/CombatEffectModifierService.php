<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Projects canonical active effect instances into combat-stat modifiers.
 */
final class CombatEffectModifierService {

  public function __construct(
    private readonly EffectLifecycleService $effects,
    private readonly EffectRollModifierService $rollModifiers,
    private readonly ?EncounterStateService $encounterState = NULL
  ) {}

  /**
   * @param array<string, mixed> $context
   *
   * @return array{
   *   value:int,
   *   applied:array<int,array<string,mixed>>,
   *   ignored:array<int,array<string,mixed>>
   * }
   */
  public function resolve(
    string $target_entity_ref,
    string $stat,
    array $context = []
  ): array {
    $modifiers = [];
    $matched_instances = [];
    $instances = $this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    );
    $instances = array_merge(
      $instances,
      $this->activeAutomaticAuraModifiers(
        $target_entity_ref,
        $context
      )
    );
    $against_entity_ref = (string) (
      $context['against_entity_ref'] ?? ''
    );
    if ($against_entity_ref !== ''
      && $against_entity_ref !== $target_entity_ref) {
      foreach ($this->effects->activeTargetEffects(
        'participant',
        $against_entity_ref
      ) as $instance) {
        $payload = is_array($instance['value_payload'] ?? NULL)
          ? $instance['value_payload']
          : [];
        if (!empty($payload['grants_modifier_to_source'])
          && trim((string) ($instance['source_id'] ?? ''))
            === $target_entity_ref) {
          $instances[] = $instance;
        }

      }
    }
    foreach ($instances as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (($payload['kind'] ?? '') !== 'modifier_effect') {
        continue;
      }
      $stats = array_map(
        'strval',
        (array) ($payload['stats'] ?? [$payload['stat'] ?? ''])
      );
      $matches_stat = in_array($stat, $stats, TRUE)
        || ($stat === 'attack' && in_array(
          strtolower((string) ($context['weapon_type'] ?? '')) . '_attack',
          $stats,
          TRUE
        ))
        || (
          str_starts_with($stat, 'skill:')
          && (
            in_array('skill', $stats, TRUE)
            || in_array(substr($stat, 6), $stats, TRUE)
          )
        )
        || (
          $stat === 'damage'
          && in_array('unarmed_damage', $stats, TRUE)
          && (
            strtolower((string) (
              $context['weapon_category'] ?? ''
            )) === 'unarmed'
            || strtolower((string) (
              $context['weapon_type'] ?? ''
            )) === 'unarmed'
          )
        )
        || (str_ends_with($stat, '_save')
          && in_array('saving_throw', $stats, TRUE));
      if (!$matches_stat) {
        continue;
      }
      if (!empty($payload['grants_modifier_to_source'])) {
        $linked_condition = trim((string) (
          $payload['linked_condition'] ?? ''
        ));
        if ($linked_condition === ''
          || !$this->hasActiveEffect(
            $against_entity_ref,
            $linked_condition
          )) {
          continue;
        }
      }
      $aura_definition = trim((string) (
        $payload['aura_definition_id'] ?? ''
      ));
      if ($aura_definition !== ''
        && !$this->targetIsInsideModifierAura(
          $target_entity_ref,
          (string) ($instance['source_id'] ?? ''),
          $aura_definition,
          $context
        )) {
        continue;
      }
      if (!empty($payload['negate_when_subject_observed_cast'])
        && $against_entity_ref !== ''
        && $this->subjectObservedSourceCast(
          $against_entity_ref,
          (string) ($instance['source_id'] ?? '')
        )) {
        continue;
      }
      $required_context_traits = array_map(
        'strtolower',
        array_map('strval', (array) (
          $payload['required_context_traits'] ?? []
        ))
      );
      $context_traits = array_map(
        'strtolower',
        array_map('strval', (array) (
          $context['traits'] ?? []
        ))
      );
      if ($required_context_traits !== []
        && array_diff($required_context_traits, $context_traits) !== []) {
        continue;
      }
      $required_context_traits_any = array_map(
        'strtolower',
        array_map('strval', (array) (
          $payload['required_context_traits_any'] ?? []
        ))
      );
      if ($required_context_traits_any !== []
        && array_intersect(
          $required_context_traits_any,
          $context_traits
        ) === []) {
        continue;
      }
      $required_context_ancestries = array_map(
        'strtolower',
        array_map('strval', (array) (
          $payload['required_context_ancestries'] ?? []
        ))
      );
      $context_ancestries = array_map(
        'strtolower',
        array_map('strval', (array) (
          $context['ancestries'] ?? []
        ))
      );
      if ($required_context_ancestries !== []
        && array_diff(
          $required_context_ancestries,
          $context_ancestries
        ) !== []) {
        continue;
      }
      if (!empty($payload['negate_when_subject_observed_cast'])
        && !empty($context['subject_observed_cast'])) {
        continue;
      }
      $against = trim((string) ($payload['against_entity_ref'] ?? ''));
      if ($against !== '' && $against !== (string) (
        $context['against_entity_ref'] ?? ''
      )) {
        continue;
      }
      $excluded_against = trim((string) (
        $payload['excluded_against_entity_ref'] ?? ''
      ));
      if ($excluded_against !== ''
        && $excluded_against === (string) (
          $context['against_entity_ref'] ?? ''
        )) {
        continue;
      }
      $weapon_type = strtolower((string) (
        $payload['weapon_type'] ?? ''
      ));
      if ($weapon_type !== '' && $weapon_type !== strtolower((string) (
        $context['weapon_type'] ?? ''
      ))) {
        continue;
      }
      $source = (string) (
          $instance['definition_id'] ?? 'active-effect'
        );
      $modifiers[] = [
        'source' => $source,
        'type' => (string) ($payload['modifier_type'] ?? 'untyped'),
        'value' => (int) ($payload['value'] ?? 0),
      ];
      $policy = is_array($instance['application_policy'] ?? NULL)
        ? $instance['application_policy']
        : [];
      $trigger_policy = is_array($instance['trigger_policy'] ?? NULL)
        ? $instance['trigger_policy']
        : [];
      if (!empty($policy['consume_on_use'])
        || !empty($trigger_policy['consume_on_use'])) {
        $matched_instances[$source][] = (int) ($instance['id'] ?? 0);
      }
    }
    $resolved = $this->rollModifiers->applyModifiers(0, $modifiers);
    $consumed = [];
    foreach ((array) ($resolved['applied'] ?? []) as $applied) {
      $source = (string) ($applied['source'] ?? '');
      foreach ((array) ($matched_instances[$source] ?? []) as $instance_id) {
        if ($instance_id <= 0) {
          continue;
        }
        $consumed[] = [
          'instance_id' => $instance_id,
          'result' => $this->effects->consumeTargetEffect($instance_id),
        ];
      }
    }
    $resolved['consumed'] = $consumed;
    return $resolved;
  }

  /**
   * Adjust an incoming valued condition through active target effects.
   *
   * @return array{value:int,applied:array<int,array<string,mixed>>,expired:array<int,string>}
   */
  public function resolveIncomingCondition(
    string $target_entity_ref,
    string $condition,
    int $value,
    string $degree = ''
  ): array {
    $degree = strtolower($degree);
    $adjusted = max(0, $value);
    $applied = [];
    $expired = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
          !== 'condition_value_adjustment'
        || strtolower((string) (
          $payload['condition'] ?? ''
        )) !== strtolower($condition)) {
        continue;
      }
      $delta = (int) ($payload['delta'] ?? 0);
      $degree_rule = is_array(
        $payload['degree_adjustments'][$degree] ?? NULL
      ) ? $payload['degree_adjustments'][$degree] : [];
      if ($degree_rule !== []) {
        $delta = (int) ($degree_rule['delta'] ?? $delta);
        if (!empty($degree_rule['expire_effect'])) {
          $definition_id = trim((string) (
            $instance['definition_id'] ?? ''
          ));
          if ($definition_id !== '') {
            $this->effects->expireTargetEffectDefinition(
              'participant',
              $target_entity_ref,
              $definition_id
            );
            $expired[] = $definition_id;
          }
        }
      }
      $adjusted = max(0, $adjusted + $delta);
      $applied[] = [
        'definition_id' => (string) (
          $instance['definition_id'] ?? ''
        ),
        'condition' => $condition,
        'delta' => $delta,
        'degree' => $degree,
      ];
    }
    return [
      'value' => $adjusted,
      'applied' => $applied,
      'expired' => array_values(array_unique($expired)),
    ];
  }

  public function hasActiveEffect(
    string $target_entity_ref,
    string $definition_id
  ): bool {
    return $this->effects->hasActiveTargetEffectDefinition(
      'participant',
      $target_entity_ref,
      $definition_id
    );
  }

  public function adaptsToEnvironment(
    string $target_entity_ref,
    string $adaptation
  ): bool {
    $adaptation = strtolower(trim($adaptation));
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'environmental_adaptation'
    ) as $payload) {
      if (strtolower((string) (
        $payload['adaptation'] ?? ''
      )) === $adaptation) {
        return TRUE;
      }
    }
    return FALSE;
  }

  public function growModifierAura(
    string $source_actor_id,
    string $definition_id,
    float $increment_ft,
    ?float $maximum_ft = NULL
  ): array {
    return $this->effects->incrementTargetEffectPayloadNumber(
      'participant',
      $source_actor_id,
      $definition_id,
      'radius_ft',
      $increment_ft,
      $maximum_ft
    );
  }

  public function blocksHostileAction(
    string $actor_entity_ref,
    string $target_entity_ref
  ): bool {
    foreach ($this->activeTargetPayloads(
      $actor_entity_ref,
      'hostile_action_restriction'
    ) as $payload) {
      if ((string) ($payload['against_entity_ref'] ?? '')
        === $target_entity_ref) {
        return TRUE;
      }
    }
    return FALSE;
  }

  public function blocksReactions(string $target_entity_ref): bool {
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
          === 'action_restriction'
        && !empty($payload['blocks_reactions'])) {
        return TRUE;
      }
    }
    return FALSE;
  }

  public function actorDecisionRequest(
    string $target_entity_ref
  ): ?array {
    $matches = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        === 'actor_decision_request') {
        $matches[] = $instance;
      }
    }
    if (count($matches) > 1) {
      throw new \RuntimeException(
        "Actor '{$target_entity_ref}' has multiple decision requests."
      );
    }
    return $matches[0] ?? NULL;
  }

  /**
   * @return array<int,array<string,mixed>>
   */
  public function actorTaskContexts(string $target_entity_ref): array {
    $tasks = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      $task = trim((string) ($payload['task'] ?? ''));
      if ($task === '') {
        continue;
      }
      $tasks[] = [
        'definition_id' => (string) (
          $instance['definition_id'] ?? ''
        ),
        'task' => $task,
        'reward' => (string) ($payload['reward'] ?? ''),
        'task_trait' => (string) (
          $payload['task_trait']
          ?? (($instance['definition_id'] ?? '') ===
            'spell-diabolic-edict-bonus'
            ? 'diabolic_edict_task'
            : '')
        ),
      ];
    }
    return $tasks;
  }

  /**
   * @return array<int,array<string,mixed>>
   */
  public function fixedRollOptions(string $target_entity_ref): array {
    $options = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
          !== 'roll_fortune_effect'
        || !is_numeric($payload['forced_roll'] ?? NULL)
        || empty($payload['optional_forced_roll'])) {
        continue;
      }
      $options[] = [
        'definition_id' => (string) (
          $instance['definition_id'] ?? ''
        ),
        'roll' => (int) $payload['forced_roll'],
        'check_kinds' => array_map(
          'strval',
          (array) ($payload['check_kinds'] ?? [])
        ),
        'input_key' => 'use_' . preg_replace(
          '/[^a-z0-9]+/',
          '_',
          strtolower((string) (
            $instance['definition_id'] ?? 'fixed_roll'
          ))
        ),
        'input_label' => 'Use '
          . (string) ($payload['effect_label'] ?? 'stored roll')
          . ': ' . (int) $payload['forced_roll'],
      ];
    }
    return $options;
  }

  public function resolveFastHealing(string $target_entity_ref): int {
    $amount = 0;
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'fast_healing'
    ) as $payload) {
      $amount = max($amount, max(0, (int) ($payload['value'] ?? 0)));
    }

    return $amount;
  }

  public function resolveConcentrateDisruptionDc(
    string $target_entity_ref
  ): int {
    $dc = 0;
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'concentrate_disruption'
    ) as $payload) {
      $dc = max($dc, max(0, (int) (
        $payload['flat_check_dc'] ?? 0
      )));
    }

    return $dc;
  }

  public function inventoryGiftCompulsions(
    string $target_entity_ref
  ): array {
    $payloads = $this->activeTargetPayloads(
      $target_entity_ref,
      'inventory_gift_compulsion'
    );
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'mind_control_action'
    ) as $payload) {
      $allowed = array_map(
        'strtolower',
        array_map('strval', (array) ($payload['allowed_actions'] ?? []))
      );
      if (in_array('gift_item', $allowed, TRUE)) {
        $payloads[] = $payload;
      }
    }
    return $payloads;
  }

  /**
   * Resolve additional damage from active element-betrayal effects.
   */
  public function resolveElementalWeaknessBonus(
    string $target_entity_ref,
    string $damage_type,
    array $source_traits = []
  ): int {
    $damage_type = strtolower(trim($damage_type));
    $source_traits = array_values(array_unique(array_map(
      'strtolower',
      array_map('strval', $source_traits)
    )));
    $bonus = 0;
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'elemental_weakness'
    ) as $payload) {
      $element = strtolower(trim((string) ($payload['element'] ?? '')));
      if ($element === ''
        || !in_array($element, ['air', 'earth', 'fire', 'water'], TRUE)) {
        throw new \UnexpectedValueException(
          'Elemental weakness effect requires air, earth, fire, or water.'
        );
      }

      $fallbacks = is_array($payload['damage_type_fallbacks'] ?? NULL)
        ? $payload['damage_type_fallbacks']
        : [];
      $matches = in_array($element, $source_traits, TRUE)
        || strtolower((string) ($fallbacks[$element] ?? ''))
          === $damage_type;
      if ($matches) {
        $bonus = max($bonus, max(0, (int) ($payload['value'] ?? 0)));
      }
    }
    return $bonus;
  }

  /**
   * @return array<int,array<string,mixed>>
   */
  public function resolveDamageWeaknessPayloads(
    string $target_entity_ref
  ): array {
    return $this->activeTargetPayloads(
      $target_entity_ref,
      'damage_weakness'
    );
  }

  /**
   * Resolve active creature and spell-delivery reach policy.
   *
   * @return array{
   *   unarmed_reach_ft:int,
   *   touch_spell_reach_ft:int,
   *   extended_touch_spell_reach_ft:int
   * }
   */
  public function resolveReachPolicy(string $target_entity_ref): array {
    $policy = [
      'unarmed_reach_ft' => 0,
      'weapon_reach_ft' => 0,
      'touch_spell_reach_ft' => 0,
      'extended_touch_spell_reach_ft' => 0,
    ];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
          !== 'reach_policy'
        && strtolower((string) ($payload['kind'] ?? ''))
          !== 'temporary_grant_set') {
        continue;
      }
      foreach (array_keys($policy) as $field) {
        $policy[$field] = max(
          $policy[$field],
          (int) ($payload[$field] ?? 0)
        );
      }
    }
    return $policy;
  }

  /**
   * Resolve named temporary morph capabilities.
   *
   * @return array{
   *   condition_names:array<int,string>,
   *   attack_profiles:array<int,array<string,mixed>>,
   *   fly_speed_ft:int,
   *   critical_precision_resistance:int,
   *   stock_phrases:array<int,string>
   * }
   */
  public function resolveTemporaryGrantPolicy(
    string $target_entity_ref
  ): array {
    $resolved = [
      'condition_names' => [],
      'attack_profiles' => [],
      'fly_speed_ft' => 0,
      'critical_precision_resistance' => 0,
      'stock_phrases' => [],
    ];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        !== 'temporary_grant_set') {
        continue;
      }
      $resolved['condition_names'] = array_values(array_unique(
        array_merge(
          $resolved['condition_names'],
          array_map('strval', (array) (
            $payload['condition_names'] ?? []
          ))
        )
      ));
      $resolved['attack_profiles'] = array_merge(
        $resolved['attack_profiles'],
        array_values(array_filter(
          (array) ($payload['attack_profiles'] ?? []),
          'is_array'
        ))
      );
      $resolved['fly_speed_ft'] = max(
        $resolved['fly_speed_ft'],
        (int) ($payload['fly_speed_ft'] ?? 0)
      );
      $resolved['critical_precision_resistance'] = max(
        $resolved['critical_precision_resistance'],
        (int) ($payload['critical_precision_resistance'] ?? 0)
      );
      $resolved['stock_phrases'] = array_values(array_unique(
        array_merge(
          $resolved['stock_phrases'],
          array_map('strval', (array) (
            $payload['stock_phrases'] ?? []
          ))
        )
      ));
    }
    return $resolved;
  }

  public function resolveMovementModeSpeed(
    string $target_entity_ref,
    string $movement_type
  ): int {
    if (strtolower($movement_type) !== 'fly') {
      return 0;
    }
    return $this->resolveTemporaryGrantPolicy(
      $target_entity_ref
    )['fly_speed_ft'];
  }

  public function resolveCriticalPrecisionResistance(
    string $target_entity_ref
  ): int {
    return $this->resolveTemporaryGrantPolicy(
      $target_entity_ref
    )['critical_precision_resistance'];
  }

  public function resolveTrackingDc(
    string $tracked_entity_ref,
    int $base_dc
  ): int {
    $resolved = max(0, $base_dc);
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $tracked_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        !== 'tracking_policy') {
        continue;
      }
      $resolved = max(
        $resolved,
        max(0, $base_dc)
          + max(0, (int) ($payload['status_bonus'] ?? 0)),
        max(0, (int) ($payload['spell_dc'] ?? 0))
      );
    }
    return $resolved;
  }

  /**
   * Resolve observer-specific terrain overlays projected by effects on a hex.
   *
   * @param array<string,mixed> $game_state
   *
   * @return array{difficult_terrain:bool,disbelieved:bool,effect_instance_ids:array<int,string>}
   */
  public function resolveHexTerrainIllusion(
    string $observer_entity_ref,
    string $hex_id,
    array $game_state
  ): array {
    $difficult = FALSE;
    $disbelieved = TRUE;
    $ids = [];
    foreach ($this->effects->activeTargetEffects(
      'hex',
      $hex_id
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        !== 'terrain_illusion') {
        continue;
      }
      $instance_id = (string) (
        $instance['effect_instance_id'] ?? $instance['id'] ?? ''
      );
      $observer_disbelieved = $instance_id !== ''
        && isset(
          $game_state['disbelieved_illusions']
            [$observer_entity_ref][$instance_id]
        );
      if (!$observer_disbelieved) {
        $disbelieved = FALSE;
        $difficult = $difficult
          || !empty($payload['difficult_terrain']);
      }
      $ids[] = $instance_id;
    }
    return [
      'difficult_terrain' => $difficult,
      'disbelieved' => $ids === [] ? FALSE : $disbelieved,
      'effect_instance_ids' => array_values(array_filter(
        array_unique($ids)
      )),
    ];
  }

  /**
   * @return array<string,mixed>
   */
  public function resolveContactDamagePolicy(
    string $target_entity_ref,
    int $round,
    bool $is_unarmed,
    bool $is_adjacent,
    bool $has_reach_trait = FALSE
  ): array {
    $resolved = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
          !== 'contact_damage_policy'
        || (!$is_unarmed && !$is_adjacent)
        || ($has_reach_trait
          && !empty($payload['exclude_reach_melee']))) {
        continue;
      }
      $formula = (string) (
        $payload['formula'] ?? '0'
      );
      if ((int) ($payload['boost_expires_round'] ?? 0) > $round) {
        $formula = (string) (
          $payload['boosted_formula'] ?? $formula
        );
      }
      $resolved = [
        'formula' => $formula,
        'damage_type' => (string) (
          $payload['damage_type'] ?? 'piercing'
        ),
        'definition_id' => (string) (
          $instance['definition_id'] ?? ''
        ),
      ];
    }
    return $resolved;
  }

  /**
   * @return array{range_without_check_ft:int,perception_dc:int,active:bool}
   */
  public function resolveSpeechRestriction(
    string $speaker_entity_ref
  ): array {
    $restriction = [
      'range_without_check_ft' => PHP_INT_MAX,
      'perception_dc' => 0,
      'active' => FALSE,
    ];
    foreach ($this->activeTargetPayloads(
      $speaker_entity_ref,
      'speech_restriction'
    ) as $payload) {
      $restriction['active'] = TRUE;
      $restriction['range_without_check_ft'] = min(
        $restriction['range_without_check_ft'],
        max(0, (int) (
          $payload['range_without_check_ft'] ?? 10
        ))
      );
      $restriction['perception_dc'] = max(
        $restriction['perception_dc'],
        max(0, (int) ($payload['perception_dc'] ?? 0))
      );
    }
    return $restriction;
  }

  public function activateContactDamageBoost(
    string $target_entity_ref,
    int $round
  ): int {
    $activated = 0;
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        !== 'contact_damage_policy') {
        continue;
      }
      $this->effects->setTargetEffectPayloadNumber(
        'participant',
        $target_entity_ref,
        (string) ($instance['definition_id'] ?? ''),
        'boost_expires_round',
        $round + 1
      );
      $activated++;
    }
    return $activated;
  }

  /**
   * Resolve touch-spell delivery reach and its optional action surcharge.
   *
   * @return array{reach_ft:int,additional_action_cost:int}
   */
  public function resolveTouchSpellReach(
    string $target_entity_ref,
    bool $extend
  ): array {
    $policy = $this->resolveReachPolicy($target_entity_ref);
    return [
      'reach_ft' => $extend
        ? $policy['extended_touch_spell_reach_ft']
        : $policy['touch_spell_reach_ft'],
      'additional_action_cost' => $extend
        && $policy['extended_touch_spell_reach_ft'] > 0
          ? 1
          : 0,
    ];
  }

  /**
   * Resolve one temporary action-access/proficiency policy.
   *
   * @return array{
   *   active:bool,
   *   allow_untrained:bool,
   *   proficiency_bonus:int
   * }
   */
  public function resolveActionPolicy(
    string $target_entity_ref,
    string $action_id,
    string $current_proficiency,
    int $level
  ): array {
    $result = [
      'active' => FALSE,
      'allow_untrained' => FALSE,
      'proficiency_bonus' => 0,
    ];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
          !== 'action_policy'
        || !in_array(
          strtolower(trim($action_id)),
          array_map(
            'strtolower',
            array_map('strval', (array) (
              $payload['action_ids'] ?? []
            ))
          ),
          TRUE
        )) {
        continue;
      }
      $result['active'] = TRUE;
      $result['allow_untrained'] =
        $result['allow_untrained']
        || !empty($payload['allow_untrained']);
      $is_untrained = in_array(
        strtolower(trim($current_proficiency)),
        ['', 'untrained'],
        TRUE
      );
      if ($is_untrained
        && ($payload['untrained_proficiency_bonus'] ?? '')
          === 'level') {
        $result['proficiency_bonus'] = max(
          $result['proficiency_bonus'],
          max(0, $level)
        );
      }
    }
    return $result;
  }

  /**
   * Apply one-use roll-fortune effects to an incoming check policy.
   *
   * @param array<string, mixed> $options
   *
   * @return array<string, mixed>
   */
  public function resolveRollOptions(
    string $target_entity_ref,
    array $options = []
  ): array {
    $fortune = !empty($options['fortune']);
    $misfortune = !empty($options['misfortune']);
    $matches = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
          !== 'roll_fortune_effect') {
        continue;
      }
      $check_kind = strtolower(trim((string) (
        $options['check_kind'] ?? 'check'
      )));
      $check_kinds = array_map(
        'strtolower',
        array_map(
          'strval',
          (array) ($payload['check_kinds'] ?? [])
        )
      );
      if ($check_kinds !== []
        && !in_array($check_kind, $check_kinds, TRUE)) {
        continue;
      }
      $save_types = array_map(
        'strtolower',
        array_map(
          'strval',
          (array) ($payload['save_types'] ?? [])
        )
      );
      if ($save_types !== []
        && !in_array(
          strtolower(trim((string) ($options['save_type'] ?? ''))),
          $save_types,
          TRUE
        )) {
        continue;
      }
      $cancels_misfortune = !empty(
        $payload['cancels_misfortune']
      ) && $misfortune;
      $grants_fortune = !empty($payload['grants_fortune']);
      $grants_misfortune = !empty(
        $payload['grants_misfortune']
      );
      $forced_roll_requested = is_numeric(
        $payload['forced_roll'] ?? NULL
      ) && (
        empty($payload['optional_forced_roll'])
        || !empty($options['use_forced_roll'])
      );
      if (!$cancels_misfortune
        && !$grants_fortune
        && !$grants_misfortune
        && !$forced_roll_requested) {
        continue;
      }
      $matches[] = $instance;
    }
    if ($matches === []) {
      $options['fortune'] = $fortune;
      $options['misfortune'] = $misfortune;
      return $options;
    }
    if (count($matches) > 1) {
      throw new \RuntimeException(
        "Target '{$target_entity_ref}' has multiple active misfortune-cancelling effects."
      );
    }
    $applied_fortune = $fortune;
    $applied_misfortune = $misfortune;
    $consumed = [];
    foreach ($matches as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      $policy = is_array($instance['application_policy'] ?? NULL)
        ? $instance['application_policy']
        : [];
      if (!empty($payload['grants_fortune'])) {
        $applied_fortune = TRUE;
      }
      if (!empty($payload['grants_misfortune'])) {
        $applied_misfortune = TRUE;
      }
      if (!empty($payload['cancels_misfortune'])) {
        $applied_misfortune = FALSE;
      }
      foreach ([
        'ignore_circumstance_attack_penalties',
        'ignore_concealed_hidden_flat_checks',
      ] as $roll_policy) {
        if (!empty($payload[$roll_policy])) {
          $options[$roll_policy] = TRUE;
        }
      }
      if (is_numeric($payload['forced_roll'] ?? NULL)
        && (
          empty($payload['optional_forced_roll'])
          || !empty($options['use_forced_roll'])
        )) {
        $options['forced_roll'] = (int) $payload['forced_roll'];
      }
      if (!empty($policy['consume_on_use'])
        || !empty($payload['grants_fortune'])
        || !empty($instance['consume_on_use'])
        || array_key_exists('forced_roll', $options)) {
        $consumed[] = [
          'instance_id' => (int) ($instance['id'] ?? 0),
          'definition_id' => (string) (
            $instance['definition_id'] ?? ''
          ),
          'result' => $this->effects->consumeTargetEffect(
            (int) ($instance['id'] ?? 0)
          ),
        ];
      }
    }
    $options['fortune'] = $applied_fortune;
    $options['misfortune'] = $applied_misfortune;
    $options['fortune_misfortune_cancelled'] =
      $misfortune && !$applied_misfortune;
    $options['consumed_effects'] = array_values(array_merge(
      is_array($options['consumed_effects'] ?? NULL)
        ? $options['consumed_effects']
        : [],
      $consumed
    ));
    return $options;
  }

  /**
   * Preview roll policy without consuming the active one-use effect.
   *
   * Validation occurs before the attack roll consumes the effect, so this
   * method exposes only the policy flags needed to adjudicate that preview.
   *
   * @param array<string, mixed> $options
   *
   * @return array<string, mixed>
   */
  public function previewRollOptions(
    string $target_entity_ref,
    array $options = []
  ): array {
    $check_kind = strtolower(trim((string) (
      $options['check_kind'] ?? 'check'
    )));
    $save_type = strtolower(trim((string) (
      $options['save_type'] ?? ''
    )));
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        !== 'roll_fortune_effect') {
        continue;
      }
      $check_kinds = array_map(
        'strtolower',
        array_map(
          'strval',
          (array) ($payload['check_kinds'] ?? [])
        )
      );
      if ($check_kinds !== []
        && !in_array($check_kind, $check_kinds, TRUE)) {
        continue;
      }
      $save_types = array_map(
        'strtolower',
        array_map(
          'strval',
          (array) ($payload['save_types'] ?? [])
        )
      );
      if ($save_types !== [] && !in_array($save_type, $save_types, TRUE)) {
        continue;
      }
      foreach ([
        'grants_fortune',
        'grants_misfortune',
        'cancels_misfortune',
        'ignore_circumstance_attack_penalties',
        'ignore_concealed_hidden_flat_checks',
      ] as $policy) {
        if (!empty($payload[$policy])) {
          $options[$policy] = TRUE;
        }
      }
    }
    return $options;
  }

  /**
   * Resolve consequences that fire after one actor damages a protected target.
   *
   * @return array<int, array<string, mixed>>
   */
  public function resolveDamageConsequences(
    string $source_entity_ref,
    string $target_entity_ref,
    int $damage
  ): array {
    if ($source_entity_ref === '' || $target_entity_ref === '' || $damage <= 0) {
      return [];
    }

    $consequences = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $source_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
          !== 'damage_consequence_effect'
        || (string) ($payload['against_entity_ref'] ?? '')
          !== $target_entity_ref) {
        continue;
      }
      $condition = strtolower(trim((string) (
        $payload['condition'] ?? ''
      )));
      if ($condition === '') {
        throw new \UnexpectedValueException(
          "Damage consequence '{$instance['definition_id']}' requires a condition."
        );
      }
      $consequences[] = [
        'definition_id' => (string) ($instance['definition_id'] ?? ''),
        'instance_id' => (int) ($instance['id'] ?? 0),
        'condition' => $condition,
        'value' => max(1, (int) ($payload['value'] ?? 1)),
        'duration' => is_array($payload['duration'] ?? NULL)
          ? $payload['duration']
          : ['type' => 'encounter', 'remaining' => NULL],
      ];
    }
    return $consequences;
  }

  /**
   * @return array<int, array{definition_id:string,amount:int,damage_type:string,spell_dc:int,protected_target_ref:string}>
   */
  public function resolveHostileActionConsequences(
    string $source_entity_ref,
    string $target_entity_ref
  ): array {
    $consequences = [];
    foreach ($this->activeTargetPayloads(
      $source_entity_ref,
      'hostile_action_damage_consequence'
    ) as $payload) {
      if ((string) ($payload['protected_target_ref'] ?? '')
        !== $target_entity_ref) {
        continue;
      }
      $consequences[] = [
        'definition_id' => (string) (
          $payload['definition_id'] ?? 'hostile-consequence'
        ),
        'amount' => max(0, (int) ($payload['damage_amount'] ?? 0)),
        'damage_type' => strtolower(trim((string) (
          $payload['damage_type'] ?? 'mental'
        ))),
        'spell_dc' => max(1, (int) ($payload['spell_dc'] ?? 10)),
        'protected_target_ref' => $target_entity_ref,
      ];
    }
    return $consequences;
  }

  public function resolveVisionImpairment(
    string $target_entity_ref,
    bool $has_darkvision
  ): array {
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'vision_impairment'
    ) as $payload) {
      if ($has_darkvision && !empty($payload['darkvision_bypasses'])) {
        continue;
      }
      return [
        'impaired' => TRUE,
        'others_concealed' =>
          strtolower((string) ($payload['concealed_observers'] ?? ''))
            === 'others',
        'definition_id' => (string) ($payload['definition_id'] ?? ''),
      ];
    }
    return [
      'impaired' => FALSE,
      'others_concealed' => FALSE,
      'definition_id' => '',
    ];
  }

  public function hasBreathingSupport(string $target_entity_ref): bool {
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'breathing_support'
    ) as $payload) {
      if (!empty($payload['allows_breathing'])) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Resolve breathing support and end it in a naturally breathable area.
   *
   * @return array{
   *   supported:bool,
   *   naturally_breathable:bool,
   *   expired_definition_ids:array<int,string>
   * }
   */
  public function resolveBreathingSupportLifecycle(
    string $target_entity_ref,
    bool $naturally_breathable
  ): array {
    $definition_ids = [];
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'breathing_support'
    ) as $payload) {
      if (empty($payload['allows_breathing'])) {
        continue;
      }
      $definition_id = strtolower(trim((string) (
        $payload['definition_id'] ?? ''
      )));
      if ($definition_id !== '') {
        $definition_ids[] = $definition_id;
      }
    }
    $supported = $definition_ids !== [];
    $expired = [];
    if ($naturally_breathable && $supported) {
      $expired = array_keys(array_filter(
        $this->expireTargetEffects(
          'participant',
          $target_entity_ref,
          $definition_ids
        ),
        static fn(mixed $count): bool => (int) $count > 0
      ));
    }
    return [
      'supported' => $supported && !$naturally_breathable,
      'naturally_breathable' => $naturally_breathable,
      'expired_definition_ids' => $expired,
    ];
  }

  /**
   * Resolve canonical movement effect policy for one actor.
   *
   * @return array{speed:int,ignore_difficult_terrain:bool}
   */
  public function resolveMovementPolicy(
    string $target_entity_ref
  ): array {
    $speed = (int) ($this->resolve(
      $target_entity_ref,
      'speed'
    )['value'] ?? 0);
    $ignore_difficult_terrain = FALSE;
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'modifier_effect'
    ) as $payload) {
      $stats = array_map(
        'strtolower',
        array_map('strval', (array) ($payload['stats'] ?? []))
      );
      if (in_array('speed', $stats, TRUE)
        && !empty($payload['ignore_difficult_terrain'])) {
        $ignore_difficult_terrain = TRUE;
      }
    }
    return [
      'speed' => $speed,
      'ignore_difficult_terrain' => $ignore_difficult_terrain,
    ];
  }

  public function resolveLeapDistance(string $target_entity_ref): int {
    $maximum = 0;
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'leap_policy'
    ) as $payload) {
      $maximum = max(
        $maximum,
        max(0, (int) ($payload['maximum_distance_ft'] ?? 0))
      );
    }
    return $maximum;
  }

  /**
   * Resolve typed healing bonuses from active source-owned auras.
   *
   * @param array<string,mixed> $target
   * @param array<int,array<string,mixed>> $participants
   */
  public function resolveHealingAuraBonus(
    string $spell_id,
    int $cast_rank,
    array $target,
    array $participants,
    ?string $healing_cast_key = NULL
  ): int {
    $target_ref = trim((string) (
      $target['entity_id']
      ?? $target['entity_ref']
      ?? $target['id']
      ?? ''
    ));
    $target_hex = [
      'q' => (int) ($target['position_q'] ?? 0),
      'r' => (int) ($target['position_r'] ?? 0),
    ];
    $participant_by_ref = [];
    foreach ($participants as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $ref = trim((string) (
        $participant['entity_id']
        ?? $participant['id']
        ?? ''
      ));
      if ($ref !== '') {
        $participant_by_ref[$ref] = $participant;
      }
    }
    $modifiers = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        !== 'healing_bonus') {
        continue;
      }
      if ($healing_cast_key === NULL || $healing_cast_key === '') {
        throw new \UnexpectedValueException(
          'Healing bonus requires a canonical healing cast key.'
        );
      }
      $used_keys = array_map(
        'strval',
        (array) ($payload['used_healing_cast_keys'] ?? [])
      );
      if (in_array($healing_cast_key, $used_keys, TRUE)) {
        continue;
      }
      $qualifying_spells = array_map(
        'strtolower',
        array_map('strval', (array) (
          $payload['qualifying_spells'] ?? []
        ))
      );
      if ($qualifying_spells !== []
        && !in_array(strtolower($spell_id), $qualifying_spells, TRUE)) {
        continue;
      }
      $modifiers[] = [
        'source' => (string) (
          $instance['definition_id'] ?? 'healing-bonus'
        ),
        'type' => (string) (
          $payload['modifier_type'] ?? 'untyped'
        ),
        'value' => (int) ($payload['value'] ?? 0)
          + (int) ($payload['value_per_cast_rank_above_one'] ?? 0)
            * max(0, $cast_rank - 1),
      ];
      $this->effects->recordTargetEffectPayloadUse(
        (int) ($instance['id'] ?? 0),
        'used_healing_cast_keys',
        $healing_cast_key
      );
    }
    foreach ($this->effects->activeTargetEffectsByPayloadKind(
      'healing_aura'
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      $qualifying_spells = array_map(
        'strtolower',
        array_map('strval', (array) (
          $payload['qualifying_spells'] ?? []
        ))
      );
      if ($qualifying_spells !== []
        && !in_array(strtolower($spell_id), $qualifying_spells, TRUE)) {
        continue;
      }
      $source_ref = trim((string) (
        $instance['source_id'] ?? ''
      ));
      $source = $participant_by_ref[$source_ref] ?? NULL;
      if (!is_array($source) || $source_ref === $target_ref) {
        continue;
      }
      if (strtolower(trim((string) (
        $payload['recipient_team'] ?? 'ally'
      ))) === 'ally'
        && (string) ($source['team'] ?? '') !==
          (string) ($target['team'] ?? '')) {
        continue;
      }
      $source_hex = [
        'q' => (int) ($source['position_q'] ?? 0),
        'r' => (int) ($source['position_r'] ?? 0),
      ];
      $radius_ft = max(0, (int) ($payload['radius_ft'] ?? 0));
      if ($this->hexDistance($source_hex, $target_hex) * 5 > $radius_ft) {
        continue;
      }
      $modifiers[] = [
        'source' => (string) (
          $instance['definition_id'] ?? 'healing-aura'
        ),
        'type' => (string) (
          $payload['modifier_type'] ?? 'status'
        ),
        'value' => (int) ($payload['value_per_cast_rank'] ?? 0)
          * max(1, $cast_rank),
      ];
    }
    return (int) ($this->rollModifiers->applyModifiers(
      0,
      $modifiers
    )['value'] ?? 0);
  }

  /**
   * Resolve the strongest qualifying persistent-damage aura formula.
   */
  public function resolveDamageAuraPersistentFormula(
    string $trigger_damage_type,
    array $target,
    array $participants
  ): ?string {
    $target_hex = [
      'q' => (int) ($target['position_q'] ?? 0),
      'r' => (int) ($target['position_r'] ?? 0),
    ];
    $participant_by_ref = [];
    foreach ($participants as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $ref = trim((string) (
        $participant['entity_id'] ?? $participant['id'] ?? ''
      ));
      if ($ref !== '') {
        $participant_by_ref[$ref] = $participant;
      }
    }
    $formula = NULL;
    $formula_dice = 0;
    foreach ($this->effects->activeTargetEffectsByPayloadKind(
      'fire_damage_aura'
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower(trim((string) (
        $payload['trigger_damage_type'] ?? ''
      ))) !== strtolower(trim($trigger_damage_type))) {
        continue;
      }
      $source_ref = trim((string) ($instance['source_id'] ?? ''));
      $source = $participant_by_ref[$source_ref] ?? NULL;
      if (!is_array($source)) {
        continue;
      }
      $source_hex = [
        'q' => (int) ($source['position_q'] ?? 0),
        'r' => (int) ($source['position_r'] ?? 0),
      ];
      if ($this->hexDistance($source_hex, $target_hex) * 5
        > max(0, (int) ($payload['radius_ft'] ?? 0))) {
        continue;
      }
      $candidate = strtolower(trim((string) (
        $payload['persistent_damage_formula'] ?? ''
      )));
      if (preg_match('/^(\d+)d4$/', $candidate, $match) !== 1) {
        throw new \UnexpectedValueException(
          'Damage aura persistent formula must be Nd4.'
        );
      }
      if ((int) $match[1] > $formula_dice) {
        $formula_dice = (int) $match[1];
        $formula = $candidate;
      }
    }
    return $formula;
  }

  /**
   * @return array<int,array<string,mixed>>
   */
  public function resolveStartTurnDamageAuras(
    array $target,
    array $participants
  ): array {
    $participant_by_ref = [];
    foreach ($participants as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $ref = trim((string) (
        $participant['entity_id'] ?? $participant['id'] ?? ''
      ));
      if ($ref !== '') {
        $participant_by_ref[$ref] = $participant;
      }
    }
    $target_hex = [
      'q' => (int) ($target['position_q'] ?? 0),
      'r' => (int) ($target['position_r'] ?? 0),
    ];
    $resolved = [];
    foreach ($this->effects->activeTargetEffectsByPayloadKind(
      'start_turn_damage_aura'
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      $source_ref = trim((string) ($instance['source_id'] ?? ''));
      $source = $participant_by_ref[$source_ref] ?? NULL;
      if (!is_array($source)
        || (strtolower((string) (
          $payload['recipient_team'] ?? 'enemy'
        )) === 'enemy'
          && (string) ($source['team'] ?? '')
            === (string) ($target['team'] ?? ''))) {
        continue;
      }
      $source_hex = [
        'q' => (int) ($source['position_q'] ?? 0),
        'r' => (int) ($source['position_r'] ?? 0),
      ];
      if ($this->hexDistance($source_hex, $target_hex) * 5
        > max(0, (int) ($payload['radius_ft'] ?? 0))) {
        continue;
      }
      $resolved[] = [
        'definition_id' => (string) (
          $instance['definition_id'] ?? 'damage-aura'
        ),
        'source_id' => $source_ref,
        'payload' => $payload,
      ];
    }
    return $resolved;
  }

  /**
   * Return save outcomes applicable to the target's current aura position.
   *
   * @return array<int,array<string,mixed>>
   */
  public function resolveSaveAreaAuras(
    array $target,
    array $participants
  ): array {
    $target_ref = trim((string) (
      $target['entity_id'] ?? $target['entity_ref'] ?? ''
    ));
    $target_entity = json_decode(
      (string) ($target['entity_ref'] ?? '{}'),
      TRUE
    );
    $attempts = is_array($target_entity)
      ? (array) ($target_entity['area_save_attempts'] ?? [])
      : [];
    $participant_by_ref = [];
    foreach ($participants as $participant) {
      if (is_array($participant)
        && trim((string) ($participant['entity_id'] ?? '')) !== '') {
        $participant_by_ref[(string) $participant['entity_id']] =
          $participant;
      }
    }
    $resolved = [];
    $target_hex = [
      'q' => (int) ($target['position_q'] ?? 0),
      'r' => (int) ($target['position_r'] ?? 0),
    ];
    $aura_instances = array_merge(
      $this->effects->activeTargetEffectsByPayloadKind('save_area_aura'),
      array_values(array_filter(
        $this->effects->activeTargetEffectsByPayloadKind('modifier_aura'),
        static fn(array $instance): bool => !empty(
          (array) ($instance['value_payload'] ?? [])
            ['requires_save']
        )
      ))
    );
    foreach ($aura_instances as $instance) {
      $definition_id = trim((string) (
        $instance['definition_id'] ?? ''
      ));
      $effect_id = (string) ($instance['id'] ?? $definition_id);
      if ($definition_id === ''
        || !empty($attempts[$effect_id])
        || !empty($attempts[$definition_id])) {
        continue;
      }
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      $source_ref = trim((string) ($instance['source_id'] ?? ''));
      $source = $participant_by_ref[$source_ref] ?? NULL;
      if (!is_array($source) || $source_ref === $target_ref) {
        continue;
      }
      if (!$this->auraRecipientMatches(
        $source,
        $target,
        (string) ($payload['recipient_team'] ?? 'all')
      )) {
        continue;
      }
      $source_hex = [
        'q' => (int) ($source['position_q'] ?? 0),
        'r' => (int) ($source['position_r'] ?? 0),
      ];
      if ($this->hexDistance($source_hex, $target_hex) * 5
        > max(0, (int) ($payload['radius_ft'] ?? 0))) {
        continue;
      }
      $resolved[] = [
        'effect_id' => $effect_id,
        'definition_id' => $definition_id,
        'payload' => $payload,
      ];
    }
    return $resolved;
  }

  private function activeAutomaticAuraModifiers(
    string $target_entity_ref,
    array $context
  ): array {
    $resolved = [];
    foreach ($this->effects->activeTargetEffectsByPayloadKind(
      'modifier_aura'
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (!empty($payload['requires_save'])
        || !$this->targetIsInsideModifierAura(
          $target_entity_ref,
          (string) ($instance['source_id'] ?? ''),
          (string) ($instance['definition_id'] ?? ''),
          $context
        )) {
        continue;
      }
      $resolved[] = array_replace($instance, [
        'value_payload' => array_replace(
          $payload,
          ['kind' => 'modifier_effect']
        ),
      ]);
    }
    return $resolved;
  }

  private function targetIsInsideModifierAura(
    string $target_entity_ref,
    string $source_entity_ref,
    string $definition_id,
    array $context
  ): bool {
    if ($source_entity_ref === '' || $definition_id === '') {
      throw new \UnexpectedValueException(
        'Modifier aura membership requires source and definition ids.'
      );
    }
    if ($this->encounterState === NULL
      || !is_numeric($context['encounter_id'] ?? NULL)) {
      throw new \RuntimeException(
        'Modifier aura membership requires encounter context.'
      );
    }
    $encounter = $this->encounterState->tryGetState(
      (int) $context['encounter_id']
    );
    if (!is_array($encounter)) {
      throw new \RuntimeException(
        'Modifier aura encounter is unavailable.'
      );
    }
    $participants = (array) ($encounter['participants'] ?? []);
    $by_ref = [];
    foreach ($participants as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $ref = trim((string) (
        $participant['entity_id']
        ?? $participant['entity_ref']
        ?? $participant['id']
        ?? ''
      ));
      if ($ref !== '') {
        $by_ref[$ref] = $participant;
      }
    }
    $source = $by_ref[$source_entity_ref] ?? NULL;
    $target = $by_ref[$target_entity_ref] ?? NULL;
    if (!is_array($source) || !is_array($target)) {
      throw new \RuntimeException(
        'Modifier aura source or target participant is unavailable.'
      );
    }
    $aura = NULL;
    foreach ($this->effects->activeTargetEffectsByPayloadKind(
      'modifier_aura'
    ) as $instance) {
      if (strtolower((string) ($instance['definition_id'] ?? ''))
          === strtolower($definition_id)
        && (string) ($instance['source_id'] ?? '') === $source_entity_ref) {
        $aura = $instance;
        break;
      }
    }
    if (!is_array($aura)) {
      return FALSE;
    }
    $payload = (array) ($aura['value_payload'] ?? []);
    if (!$this->auraRecipientMatches(
      $source,
      $target,
      (string) ($payload['recipient_team'] ?? 'all')
    )) {
      return FALSE;
    }
    $distance = $this->hexDistance(
      [
        'q' => (int) ($source['position_q'] ?? 0),
        'r' => (int) ($source['position_r'] ?? 0),
      ],
      [
        'q' => (int) ($target['position_q'] ?? 0),
        'r' => (int) ($target['position_r'] ?? 0),
      ]
    ) * 5;
    return $distance <= max(0, (int) ($payload['radius_ft'] ?? 0));
  }

  private function auraRecipientMatches(
    array $source,
    array $target,
    string $recipient_team
  ): bool {
    $source_team = strtolower((string) ($source['team'] ?? ''));
    $target_team = strtolower((string) ($target['team'] ?? ''));
    return match (strtolower(trim($recipient_team))) {
      'ally' => $source_team !== '' && $source_team === $target_team,
      'enemy' => $source_team === ''
        ? TRUE
        : $source_team !== $target_team,
      default => TRUE,
    };
  }

  public function healingMultiplier(string $target_entity_ref): float {
    $multiplier = 1.0;
    foreach ($this->activeTargetPayloads(
      $target_entity_ref,
      'healing_multiplier'
    ) as $payload) {
      $candidate = (float) ($payload['multiplier'] ?? 1.0);
      if ($candidate >= 0 && $candidate < $multiplier) {
        $multiplier = $candidate;
      }
    }
    return $multiplier;
  }

  private function hexDistance(array $a, array $b): int {
    $dq = (int) $a['q'] - (int) $b['q'];
    $dr = (int) $a['r'] - (int) $b['r'];
    return (int) max(
      abs($dq),
      abs($dr),
      abs($dq + $dr)
    );
  }

  /**
   * End one or more definitions on a canonical target scope.
   *
   * @param array<int, string> $definition_ids
   *
   * @return array<string, int>
   */
  public function expireTargetEffects(
    string $scope,
    string $target_id,
    array $definition_ids
  ): array {
    $expired = [];
    foreach (array_unique(array_map('strval', $definition_ids)) as $definition_id) {
      $expired[$definition_id] = $this->effects->expireTargetEffectDefinition(
        $scope,
        $target_id,
        $definition_id
      );
    }
    return $expired;
  }

  /**
   * Read active non-modifier payloads from the canonical target lifecycle.
   *
   * @return array<int, array<string, mixed>>
   */
  public function activeTargetPayloads(
    string $target_entity_ref,
    string $kind
  ): array {
    $payloads = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        !== strtolower(trim($kind))) {
        continue;
      }
      $payload['instance_id'] = (int) ($instance['id'] ?? 0);
      $payload['definition_id'] = (string) (
        $instance['definition_id'] ?? ''
      );
      $payloads[] = $payload;
    }
    return $payloads;
  }

  /**
   * @return array<int, array<string,mixed>>
   */
  public function activeScopedTargetPayloads(
    string $scope,
    string $target_id,
    string $kind
  ): array {
    $payloads = [];
    foreach ($this->effects->activeTargetEffects(
      $scope,
      $target_id
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        !== strtolower(trim($kind))) {
        continue;
      }
      $payloads[] = $payload;
    }
    return $payloads;
  }

  public function expireTargetEffectsForTrigger(
    string $scope,
    string $target_id,
    string $trigger
  ): array {
    return $this->effects->expireTargetEffectsForTrigger(
      $scope,
      $target_id,
      $trigger
    );
  }

  /**
   * Consume one canonical non-modifier use payload from a target.
   *
   * @param array<string, mixed> $context
   *
   * @return array<string, mixed>|null
   */
  public function consumeTargetUse(
    string $target_entity_ref,
    string $kind,
    array $context = []
  ): ?array {
    $matches = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
        !== strtolower(trim($kind))) {
        continue;
      }
      $source_id = trim((string) ($context['source_id'] ?? ''));
      if ($source_id !== ''
        && (string) ($instance['source_id'] ?? '') !== $source_id) {
        continue;
      }
      $matches[] = [$instance, $payload];
    }
    if ($matches === []) {
      return NULL;
    }
    if (count($matches) > 1) {
      throw new \RuntimeException(sprintf(
        "Target '%s' has multiple active '%s' use effects.",
        $target_entity_ref,
        $kind
      ));
    }
    [$instance, $payload] = $matches[0];
    $policy = is_array($instance['application_policy'] ?? NULL)
      ? $instance['application_policy']
      : [];
    if (empty($policy['consume_on_use'])) {
      throw new \RuntimeException(sprintf(
        "Target '%s' '%s' use effect is not consumable.",
        $target_entity_ref,
        $kind
      ));
    }
    $payload['source_id'] = (string) (
      $instance['source_id'] ?? ''
    );
    $payload['consumed'] = $this->effects->consumeTargetEffect(
      (int) ($instance['id'] ?? 0)
    );
    return $payload;
  }

  /**
   * Claims one active observed-effect offer and creates its copied modifier.
   */
  public function claimObservedEffect(
    string $target_entity_ref,
    string $offer_definition_id,
    array $context = []
  ): array {
    $offer_definition_id = strtolower(trim($offer_definition_id));
    $matches = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (strtolower((string) ($payload['kind'] ?? ''))
          !== 'observed_effect_offer'
        || strtolower((string) (
          $instance['definition_id'] ?? ''
        )) !== $offer_definition_id) {
        continue;
      }
      $matches[] = [$instance, $payload];
    }
    if ($matches === []) {
      throw new \InvalidArgumentException(
        "No active observed-effect offer '{$offer_definition_id}' exists for '{$target_entity_ref}'."
      );
    }
    if (count($matches) > 1) {
      throw new \RuntimeException(
        "Target '{$target_entity_ref}' has multiple active observed offers '{$offer_definition_id}'."
      );
    }
    [$instance, $payload] = $matches[0];
    $source_id = (string) ($instance['source_id'] ?? '');
    if ($source_id === '') {
      throw new \RuntimeException(
        "Observed offer '{$offer_definition_id}' has no source actor."
      );
    }
    $selected_source = trim((string) (
      $context['source_actor_id'] ?? ''
    ));
    if ($selected_source !== ''
      && $selected_source !== $source_id) {
      throw new \InvalidArgumentException(
        "Observed offer '{$offer_definition_id}' belongs to '{$source_id}', not '{$selected_source}'."
      );
    }
    $copied_payload = is_array($payload['copied_payload'] ?? NULL)
      ? $payload['copied_payload']
      : [];
    $copied_payload['kind'] = 'modifier_effect';
    $mutation = [
      'kind' => 'modifier_effect',
      'definition_id' => (string) (
        $payload['copied_definition_id']
        ?? $offer_definition_id . ':claimed'
      ),
      'duration' => [
        'type' => 'rounds',
        'trigger' => 'start_of_turn',
        'remaining' => 1,
      ],
      'value_payload' => $copied_payload,
      'application_policy' => [
        'consume_on_use' => FALSE,
      ],
    ];
    $target = [
      'scope' => 'participant',
      'id' => $target_entity_ref,
      'entity_ref' => $target_entity_ref,
      'participant_id' => (int) (
        $context['participant_id'] ?? 0
      ),
    ];
    $granted = $this->effects->grantTargetEffect(
      $target,
      [
        'scope' => 'participant',
        'id' => $source_id,
        'entity_ref' => $source_id,
      ],
      $mutation,
      $context
    );
    $recorded = $this->effects->grantTargetEffect(
      $target,
      [
        'scope' => 'participant',
        'id' => $source_id,
        'entity_ref' => $source_id,
      ],
      [
        'kind' => 'effect_instance_upsert',
        'definition_id' => (
          'spell-infectious-enthusiasm-observed:'
          . strtolower($source_id)
        ),
        'duration' => [
          'type' => 'rounds',
          'trigger' => 'start_of_turn',
          'remaining' => 1,
          'trigger_owner' => 'target',
        ],
        'value_payload' => [
          'kind' => 'observed_cast_record',
          'source_actor_id' => $source_id,
        ],
      ],
      $context
    );
    $consumed = $this->effects->consumeTargetEffect(
      (int) ($instance['id'] ?? 0)
    );
    return [
      'source_actor_id' => $source_id,
      'definition_id' => (string) (
        $mutation['definition_id'] ?? ''
      ),
      'effect_instance' => $granted,
      'observed_cast_record' => $recorded,
      'offer_consumed' => $consumed,
    ];
  }

  private function subjectObservedSourceCast(
    string $subject_entity_ref,
    string $source_actor_id
  ): bool {
    if ($subject_entity_ref === '' || $source_actor_id === '') {
      return FALSE;
    }
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $subject_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      if (in_array(
        strtolower((string) ($payload['kind'] ?? '')),
        ['observed_cast_record', 'observed_effect_offer'],
        TRUE
      )
        && (
          (string) ($payload['source_actor_id'] ?? '')
          === $source_actor_id
          || (string) ($instance['source_id'] ?? '')
          === $source_actor_id
        )) {
        return TRUE;
      }
    }
    return FALSE;
  }
}
