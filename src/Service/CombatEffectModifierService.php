<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Projects canonical active effect instances into combat-stat modifiers.
 */
final class CombatEffectModifierService {

  public function __construct(
    private readonly EffectLifecycleService $effects,
    private readonly EffectRollModifierService $rollModifiers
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
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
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
      $against_entity_ref = (string) (
        $context['against_entity_ref'] ?? ''
      );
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
    return $this->activeTargetPayloads(
      $target_entity_ref,
      'inventory_gift_compulsion'
    );
  }

  public function consumeOneUseInventoryGiftCompulsion(
    string $target_entity_ref
  ): array {
    $consumed = [];
    foreach ($this->effects->activeTargetEffects(
      'participant',
      $target_entity_ref
    ) as $instance) {
      $payload = is_array($instance['value_payload'] ?? NULL)
        ? $instance['value_payload']
        : [];
      $policy = is_array($instance['application_policy'] ?? NULL)
        ? $instance['application_policy']
        : [];
      if (($payload['kind'] ?? '') !== 'inventory_gift_compulsion'
        || empty($policy['consume_on_use'])
        || (int) ($instance['id'] ?? 0) <= 0) {
        continue;
      }

      $consumed[] = $this->effects->consumeTargetEffect(
        (int) $instance['id']
      );
    }
    return $consumed;
  }

  public function treasureCompulsion(
    string $target_entity_ref
  ): ?array {
    $payloads = $this->activeTargetPayloads(
      $target_entity_ref,
      'treasure_focus_compulsion'
    );
    return $payloads[0] ?? NULL;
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
      if (!$cancels_misfortune
        && !$grants_fortune
        && !$grants_misfortune) {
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
      if (!empty($policy['consume_on_use'])
        || !empty($payload['grants_fortune'])
        || !empty($instance['consume_on_use'])) {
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
    array $participants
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
    foreach ($this->effects->activeTargetEffectsByPayloadKind(
      'save_area_aura'
    ) as $instance) {
      $definition_id = trim((string) (
        $instance['definition_id'] ?? ''
      ));
      $effect_id = (string) ($instance['id'] ?? $definition_id);
      if ($definition_id === '' || !empty($attempts[$effect_id])) {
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
