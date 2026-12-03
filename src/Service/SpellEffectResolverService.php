<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Resolves canonical spell contracts into encounter mutations.
 */
class SpellEffectResolverService {

  public function __construct(
    protected EncounterStateService $encounterState,
    protected NumberGenerationService $numberGenerationService,
    protected ConditionManager $conditionManager,
    protected CombatResolutionContractService $combatResolutionContractService,
    protected EffectRollModifierService $rollModifiers,
    protected ?EffectApplicationService $effectApplication = NULL,
    protected ?SpellDefinitionCompilerService $spellCompiler = NULL
  ) {}

  /**
   * Resolve and apply a canonical spell through the shared effect pipeline.
   */
  public function resolve(
    int $encounter_id,
    string $source_actor_id,
    array $target_refs,
    array $spell,
    int $cast_rank,
    int $spell_dc,
    int $spell_attack_modifier,
    int $action_cost,
    ?int $spellcasting_ability_modifier = NULL,
    ?array $attack_result_override = NULL
  ): array {
    $resolution = $this->resolveBatch(
      $encounter_id,
      $source_actor_id,
      $target_refs,
      $spell,
      $cast_rank,
      $spell_dc,
      $spell_attack_modifier,
      $action_cost,
      $spellcasting_ability_modifier,
      $attack_result_override
    );
    if ($this->effectApplication === NULL) {
      throw new \RuntimeException(
        'Spell effect application requires the canonical effect application service.'
      );
    }
    $applied = $this->effectApplication->apply(
      $resolution['effect_batch'],
      [
        'encounter_id' => $encounter_id,
        'action_id' => 'spell:' . (string) (
          $spell['id'] ?? $spell['name'] ?? ''
        ),
        'source' => $resolution['effect_batch']['source'],
      ]
    );
    $resolution['application'] = $applied;
    $resolution['damage_packets'] = $applied['damage_packets'];
    $resolution['state_effect_packets'] = $applied['state_effect_packets'];
    $resolution['mutations'] = $applied['target_results'];
    foreach ($applied['target_results'] as $target_result) {
      foreach ((array) $target_result['mutations'] as $mutation_result) {
        foreach ((array) (
          $mutation_result['damage_results'] ?? []
        ) as $damage_result) {
          if (($damage_result['new_status'] ?? 'active') !== 'active') {
            $resolution['is_defeated'] = TRUE;
          }
        }
      }
    }
    return $resolution;
  }

  /**
   * Resolve one canonical spell contract against selected encounter targets.
   *
   * @param array<int, string|array<string, mixed>> $target_refs
   *
   * @return array<string, mixed>
   */
  public function resolveBatch(
    int $encounter_id,
    string $source_actor_id,
    array $target_refs,
    array $spell,
    int $cast_rank,
    int $spell_dc,
    int $spell_attack_modifier,
    int $action_cost,
    ?int $spellcasting_ability_modifier = NULL,
    ?array $attack_result_override = NULL
  ): array {
    $encounter = $this->encounterState->getState($encounter_id);

    $spell_id = trim((string) ($spell['id'] ?? ''));
    $spell_name = trim((string) ($spell['name'] ?? $spell_id));
    $targets = [];
    $normalized_target_refs = [];
    foreach ($target_refs as $target_ref) {
      if (is_array($target_ref)) {
        $scope = strtolower(trim((string) ($target_ref['scope'] ?? '')));
        $id = trim((string) ($target_ref['id'] ?? ''));
        if ($scope === '' || $id === '') {
          throw new \InvalidArgumentException(
            'Structured spell target requires scope and id.'
          );
        }
        $key = $scope . ':' . $id;
        if (isset($normalized_target_refs[$key])) {
          continue;
        }
        $normalized_target_refs[$key] = $target_ref;
      }
      else {
        $ref = trim((string) $target_ref);
        if ($ref !== '') {
          $normalized_target_refs['participant:' . $ref] = $ref;
        }
      }
    }
    foreach ($normalized_target_refs as $key => $target_ref) {
      if (is_array($target_ref)) {
        if (($target_ref['scope'] ?? '') !== 'participant') {
          $targets[] = [
            '_effect_target' => $target_ref,
            'id' => $target_ref['id'],
            'entity_id' => $target_ref['id'],
          ];
          continue;
        }
        $target_ref = (string) $target_ref['id'];
      }
      $participant = $this->findParticipant($encounter, (string) $target_ref);
      if ($participant === NULL) {
        throw new \InvalidArgumentException("Spell target '{$target_ref}' is not present in encounter {$encounter_id}.");
      }
      $targets[] = $participant;
    }

    if ($targets === [] && $this->targetsSelf($spell)) {
      $source = $this->findParticipant($encounter, $source_actor_id);
      if ($source !== NULL) {
        $targets[] = $source;
      }
    }

    $result = [
      'spell_id' => $spell_id,
      'spell_name' => $spell_name,
      'cast_rank' => $cast_rank,
      'target_results' => [],
      'damage' => 0,
      'healing' => 0,
      'damage_packets' => [],
      'state_effect_packets' => [],
      'mutations' => [],
      'is_defeated' => FALSE,
    ];
    $source_participant = $this->findParticipant($encounter, $source_actor_id);
    $source_entity = $source_participant !== NULL
      ? json_decode((string) (
          $source_participant['entity_ref'] ?? '{}'
        ), TRUE)
      : [];
    $source_entity = is_array($source_entity) ? $source_entity : [];
    if ($this->spellCompiler !== NULL) {
      $compiled_targets = array_map(
        fn(array $target): array => [
          'scope' => 'participant',
          'id' => $this->participantEntityRef($target),
          'entity_ref' => $this->participantEntityRef($target),
          'participant_id' => (int) ($target['id'] ?? 0),
        ],
        $targets
      );
      $compiled_source = [
        'scope' => 'participant',
        'id' => $source_actor_id,
        'entity_ref' => $source_actor_id,
        'participant_id' => (int) ($source_participant['id'] ?? 0),
      ];
      $result['action_request'] = $this->spellCompiler->compile(
        $spell,
        $compiled_source,
        $compiled_targets,
        [
          'encounter_id' => $encounter_id,
          'spell_dc' => $spell_dc,
          'spell_attack_modifier' => $spell_attack_modifier,
          'attack_result_override' => $attack_result_override,
        ]
      );
    }

    foreach ($targets as $target) {
      $target_result = $this->resolveTarget(
        $encounter_id,
        $source_actor_id,
        $target,
        $spell,
        $cast_rank,
        $spell_dc,
        $spell_attack_modifier,
        $action_cost,
        $spellcasting_ability_modifier,
        $attack_result_override
      );
      $magical_trickster = !empty(
        $source_entity['features']['featEffects']['feat_overrides']['magical-trickster']
      );
      if ($magical_trickster
        && !is_array($target['_effect_target'] ?? NULL)
        && in_array(
          strtolower((string) ($target_result['degree'] ?? '')),
          ['success', 'critical_success'],
          TRUE
        )
        && (int) ($target_result['damage'] ?? 0) > 0
        && $this->conditionManager->hasCondition(
          (int) ($target['id'] ?? 0),
          'flat_footed',
          $encounter_id
        )) {
        $level = max(1, (int) (
          $source_entity['basicInfo']['level']
          ?? $source_entity['level']
          ?? 1
        ));
        $dice = $level >= 17 ? 4 : ($level >= 11 ? 3 : ($level >= 5 ? 2 : 1));
        $precision = 0;
        for ($index = 0; $index < $dice; $index++) {
          $precision += $this->numberGenerationService->rollPathfinderDie(6);
        }
        if ($precision > 0) {
          $target_result['damage'] = (int) ($target_result['damage'] ?? 0)
            + $precision;
          $target_result['magical_trickster_damage'] = $precision;
          $target_result['mutations'][] = [
            'kind' => 'damage',
            'delivery' => 'spell',
            'source' => ['action_id' => 'magical-trickster'],
            'components' => [[
              'amount' => $precision,
              'damage_type' => 'precision',
            ]],
          ];
        }
        foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
          if (!is_array($mutation)) {
            continue;
          }
          $scopes = array_map(
            'strval',
            (array) ($mutation['target_scopes'] ?? [])
          );
          if ($scopes !== [] && !in_array('participant', $scopes, TRUE)) {
            continue;
          }
          $mutations[] = $mutation;
        }
      }
      $result['target_results'][] = $target_result;
      $result['damage'] += (int) ($target_result['damage'] ?? 0);
      $result['healing'] += (int) ($target_result['healing'] ?? 0);
      $result['is_defeated'] = $result['is_defeated'] || !empty($target_result['is_defeated']);
      $result['damage_packets'] = array_merge($result['damage_packets'], (array) ($target_result['damage_packets'] ?? []));
      $result['state_effect_packets'] = array_merge($result['state_effect_packets'], (array) ($target_result['state_effect_packets'] ?? []));
      $result['mutations'] = array_merge($result['mutations'], (array) ($target_result['mutations'] ?? []));
    }
    $this->applyClericFontAugments(
      $result,
      $targets,
      $source_actor_id,
      $source_participant,
      $source_entity,
      $spell,
      $cast_rank
    );

    $effect_targets = [];
    foreach ($result['target_results'] as $index => $target_result) {
      $participant = $targets[$index] ?? [];
      $structured_target = is_array($target_result['_source_participant'] ?? NULL)
        ? [
          'scope' => 'participant',
          'id' => $source_actor_id,
          'entity_ref' => $source_actor_id,
          'participant_id' => (int) (
            $target_result['_source_participant']['id'] ?? 0
          ),
        ]
        : (is_array($participant['_effect_target'] ?? NULL)
        ? $participant['_effect_target']
        : [
          'scope' => 'participant',
          'id' => (string) (
            $target_result['target_id']
            ?? $this->participantEntityRef($participant)
          ),
          'entity_ref' => (string) (
            $target_result['target_id']
            ?? $this->participantEntityRef($participant)
          ),
          'participant_id' => (int) ($participant['id'] ?? 0),
        ]);
      $effect_targets[] = [
        'target' => $structured_target,
        'check' => [
          'roll' => $target_result['roll'] ?? NULL,
          'total' => $target_result['total'] ?? NULL,
          'degree' => $target_result['degree'] ?? 'automatic',
        ],
        'degree' => $target_result['degree'] ?? 'automatic',
        'mutations' => (array) ($target_result['mutations'] ?? []),
      ];
    }
    $result['effect_batch'] = [
      'contract_version' => 'effect-batch-v1',
      'action_id' => 'spell:' . $spell_id,
      'source' => [
        'scope' => 'participant',
        'id' => $source_actor_id,
        'entity_ref' => $source_actor_id,
        'participant_id' => (int) ($source_participant['id'] ?? 0),
      ],
      'targets' => $effect_targets,
    ];
    return $result;
  }

  /**
   * Resolve spell mechanics for one encounter participant.
   */
  protected function resolveTarget(
    int $encounter_id,
    string $source_actor_id,
    array $target,
    array $spell,
    int $cast_rank,
    int $spell_dc,
    int $spell_attack_modifier,
    int $action_cost,
    ?int $spellcasting_ability_modifier = NULL,
    ?array $attack_result_override = NULL
  ): array {
    $effect_target = is_array($target['_effect_target'] ?? NULL)
      ? $target['_effect_target']
      : NULL;
    if (is_array($effect_target)) {
      return $this->resolveNonParticipantTarget(
        $source_actor_id,
        $effect_target,
        $spell,
        $cast_rank
      );
    }
    $target_ref = $this->participantEntityRef($target);
    $target_participant_id = (int) ($target['id'] ?? 0);
    $spell_id = trim((string) ($spell['id'] ?? ''));
    $spell_name = trim((string) ($spell['name'] ?? $spell_id));
    $degree = 'automatic';
    $roll = NULL;
    $total = NULL;
    $monk_legendary_failure = FALSE;
    $damage_failure_half = FALSE;
    $monk_legendary = '';
    $base_save_type = '';

    if (!empty($spell['requires_attack_roll'])) {
      if (is_array($attack_result_override)) {
        $roll = is_numeric($attack_result_override['roll'] ?? NULL)
          ? (int) $attack_result_override['roll']
          : NULL;
        $total = is_numeric($attack_result_override['total'] ?? NULL)
          ? (int) $attack_result_override['total']
          : NULL;
        $degree = (string) ($attack_result_override['degree'] ?? 'failure');
      }
      else {
        $check = $this->rollModifiers->resolveCheck(
          $spell_attack_modifier,
          (int) ($target['ac'] ?? 10),
          []
        );
        $roll = (int) $check['natural_roll'];
        $total = (int) $check['total'];
        $degree = (string) $check['degree'];
      }
    }
    else {
      $save_type = SpellCatalogService::normalizeSaveType((string) ($spell['save_type'] ?? ''));
      if ($save_type !== NULL && $save_type !== 'none') {
        $base_save_type = str_replace('basic_', '', $save_type);
        $save_bonus = $this->resolveSaveBonus($target, $base_save_type, $spell);
        $check = $this->rollModifiers->resolveCheck(
          $save_bonus,
          $spell_dc
        );
        $roll = (int) $check['natural_roll'];
        $total = (int) $check['total'];
        $degree = (string) $check['degree'];
        $target_entity = json_decode((string) ($target['entity_ref'] ?? '{}'), TRUE);
        $target_entity = is_array($target_entity) ? $target_entity : [];
        $overrides = $target_entity['features']['featEffects']['feat_overrides'] ?? [];
        $monk_paths = array_map(
          'strtolower',
          (array) ($target_entity['monk_state']['save_paths'] ?? [])
        );
        $monk_legendary = strtolower((string) (
          $target_entity['monk_state']['legendary_save_path'] ?? ''
        ));
        foreach ($overrides as $override) {
          if (is_array($override)
            && !empty($override['damage_failure_half'])
            && strtolower((string) (
              $override['proficiency_ranks'][$base_save_type] ?? ''
            )) === 'legendary') {
            $damage_failure_half = TRUE;
            break;
          }
        }
        if ($degree === 'success' && in_array($base_save_type, $monk_paths, TRUE)) {
          $degree = 'critical_success';
        }
        if ($degree === 'critical_failure'
          && $monk_legendary === $base_save_type) {
          $degree = 'failure';
          $monk_legendary_failure = TRUE;
        }
        if ($degree === 'success') {
          $traits = array_map(
            'strtolower',
            (array) ($spell['traits'] ?? [])
          );
          if (!empty($overrides['divine-health'])
            && in_array('disease', $traits, TRUE)) {
            $degree = 'critical_success';
          }
          if (!empty($overrides['divine-will'])
            && $base_save_type === 'will') {
            $degree = 'critical_success';
          }
          foreach ($overrides as $override) {
            if (is_array($override)
              && strtolower((string) (
                $override['saving_throw_upgrade']['save'] ?? ''
              )) === $base_save_type
              && strtolower((string) (
                $override['saving_throw_upgrade']['from'] ?? ''
              )) === 'success'
              && strtolower((string) (
                $override['saving_throw_upgrade']['to'] ?? ''
              )) === 'critical_success') {
              $degree = 'critical_success';
              break;
            }
          }
        }
        if ($degree === 'critical_failure') {
          foreach ($overrides as $override) {
            if (is_array($override)
              && strtolower((string) (
                $override['proficiency_ranks'][$base_save_type] ?? ''
              )) === 'legendary'
              && !empty($override['critical_failure_to_failure'])) {
              $degree = 'failure';
              $monk_legendary_failure = FALSE;
              break;
            }
          }
        }
      }
    }

    $damage_total = 0;
    $healing_total = 0;
    $damage_packets = [];
    $state_effect_packets = [];
    $mutations = [];
    $target_hp_before = (int) ($target['hp'] ?? $target['current_hp'] ?? 0);
    $target_hp_after = $target_hp_before;
    $is_defeated = FALSE;

    foreach ((array) ($spell['damage'] ?? []) as $damage) {
      if (!is_array($damage)) {
        continue;
      }
      $formula = trim((string) ($damage['formula'] ?? ''));
      $damage_type = trim((string) ($damage['type'] ?? ''));
      if (!$this->isDiceFormula($formula) || $damage_type === '' || $damage_type === 'none') {
        continue;
      }
      if (!empty($damage['persistent'])) {
        if (!$this->persistentDamageApplies($spell, $target, $degree)) {
          continue;
        }
        $heightening_bonus = $this->persistentDamageHeightening($spell, $cast_rank);
        $amount = $this->rollFormula($formula) + $heightening_bonus;
        $persistent_formula = str_replace(' ', '', strtolower($formula))
          . ($heightening_bonus > 0 ? '+' . $heightening_bonus : '');
        $condition = 'persistent_damage_' . strtolower($damage_type);
        $mutations[] = [
          'kind' => 'persistent_damage',
          'condition' => $condition,
          'damage_type' => (string) $damage_type,
          'amount' => $amount,
          'duration' => NULL,
          'source' => [
            'action_id' => 'spell:' . $spell_id,
            'formula' => $persistent_formula,
          ],
        ];
        $state_effect_packets[] = $this->combatResolutionContractService->buildStateEffectChangePacket(
          $source_actor_id,
          $target_ref,
          'persistent_damage',
          $condition,
          'apply',
          $amount,
          ['spell_id' => $spell_id, 'cast_rank' => $cast_rank, 'damage_type' => $damage_type]
        );
        continue;
      }
      $amount = $this->rollHeightenedFormula($formula, $spell, $cast_rank);
      if (($damage['ability_modifier'] ?? NULL) === 'spellcasting') {
        if ($spellcasting_ability_modifier === NULL) {
          throw new \InvalidArgumentException("Spell '{$spell_id}' adds the caster's spellcasting ability modifier, but the caster has none recorded.");
        }
        $amount += $spellcasting_ability_modifier;
      }
      if ($this->isMagicMissile($spell_id)) {
        $missiles_per_action = 1 + max(0, (int) floor((max(1, $cast_rank) - 1) / 2));
        $amount = 0;
        for ($i = 0; $i < max(1, min(3, $action_cost)) * $missiles_per_action; $i++) {
          $amount += $this->rollFormula($formula);
        }
      }
      else {
        $amount = $this->adjustDamageForDegree($amount, $degree, $spell);
      }
      if ($monk_legendary_failure || (
        $degree === 'failure'
        && $monk_legendary === ($base_save_type ?? '')
      )) {
        $amount = (int) floor($amount / 2);
      }
      if ($degree === 'failure' && $damage_failure_half) {
        $amount = (int) floor($amount / 2);
      }
      if ($amount <= 0) {
        continue;
      }
      $mutations[] = [
        'kind' => 'damage',
        'delivery' => 'spell',
        'source' => ['action_id' => 'spell:' . $spell_id],
        'components' => [[
          'amount' => $amount,
          'damage_type' => $damage_type,
        ]],
      ];
      $target_hp_after = max(0, $target_hp_after - $amount);
      $damage_total += $amount;
      $damage_packets[] = $this->combatResolutionContractService->buildDamageApplicationPacket(
        $source_actor_id,
        $target_ref,
        'spell',
        $amount,
        $damage_type,
        [$spell_id],
        [
          'cast_rank' => $cast_rank,
          'degree' => $degree,
          'target_hp_before' => $target_hp_before,
          'target_hp_after' => $target_hp_after,
        ]
      );
    }

    $healing_formula = $this->resolveHealingFormula($spell);
    if ($healing_formula !== NULL && !$this->isUndead($target)) {
      $healing = $this->rollHeightenedHealing($healing_formula, $spell, $cast_rank);
      if ($spell_id === 'heal' && $action_cost >= 2) {
        $healing += 8 * max(1, $cast_rank);
      }
      if ($healing > 0) {
        $mutations[] = [
          'kind' => 'heal',
          'amount' => $healing,
          'source' => ['action_id' => 'spell:' . $spell_id],
        ];
        $healing_total = $healing;
        $target_hp_after += $healing_total;
      }
    }

    foreach ($this->conditionsForDegree($spell, $degree) as $condition => $value) {
      $mutations[] = [
        'kind' => 'condition_apply',
        'condition' => $condition,
        'value' => $value,
        'duration' => $this->resolveDuration($spell),
        'source' => ['action_id' => 'spell:' . $spell_id],
      ];
      $state_effect_packets[] = $this->combatResolutionContractService->buildStateEffectChangePacket(
        $source_actor_id,
        $target_ref,
        'condition',
        $condition,
        'apply',
        $value,
        ['spell_id' => $spell_id, 'cast_rank' => $cast_rank, 'degree' => $degree]
      );
    }

    return [
      'target_id' => $target_ref,
      'degree' => $degree,
      'roll' => $roll,
      'total' => $total,
      'damage' => $damage_total,
      'healing' => $healing_total,
      'damage_packets' => $damage_packets,
      'state_effect_packets' => $state_effect_packets,
      'mutations' => $mutations,
      'is_defeated' => $is_defeated,
    ];
  }

  /**
   * Resolve declarative mutations for item/object/hazard/hex/room/zone targets.
   *
   * @param array<string, mixed> $target
   * @param array<string, mixed> $spell
   *
   * @return array<string, mixed>
   */
  protected function resolveNonParticipantTarget(
    string $source_actor_id,
    array $target,
    array $spell,
    int $cast_rank
  ): array {
    $scope = strtolower((string) ($target['scope'] ?? ''));
    $target_ref = (string) ($target['id'] ?? '');
    $mutations = [];
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (!is_array($mutation)) {
        continue;
      }
      $scopes = array_map(
        'strval',
        (array) ($mutation['target_scopes'] ?? [])
      );
      if ($scopes !== [] && !in_array($scope, $scopes, TRUE)) {
        continue;
      }
      $mutations[] = $mutation;
    }
    $target_damage = 0;
    foreach ((array) ($spell['damage'] ?? []) as $damage) {
      if (!is_array($damage)
        || !in_array($scope, ['item', 'object', 'hazard'], TRUE)) {
        continue;
      }
      $formula = trim((string) ($damage['formula'] ?? ''));
      $damage_type = trim((string) ($damage['type'] ?? ''));
      if (!$this->isDiceFormula($formula) || $damage_type === '') {
        continue;
      }
      $amount = $this->rollHeightenedFormula(
        $formula,
        $spell,
        $cast_rank
      );
      $target_damage += $amount;
      $mutations[] = [
        'kind' => 'damage',
        'delivery' => 'spell',
        'source' => ['action_id' => 'spell:' . (
          $spell['id'] ?? $spell['name'] ?? ''
        )],
        'components' => [[
          'amount' => $amount,
          'damage_type' => $damage_type,
        ]],
      ];
    }
    return [
      'target_id' => $target_ref,
      'target' => $target,
      'degree' => 'automatic',
      'roll' => NULL,
      'total' => NULL,
      'damage' => $target_damage,
      'healing' => 0,
      'damage_packets' => [],
      'state_effect_packets' => [],
      'mutations' => $mutations,
      'is_defeated' => FALSE,
    ];
  }

  protected function adjustDamageForDegree(int $amount, string $degree, array $spell): int {
    $save_type = SpellCatalogService::normalizeSaveType((string) ($spell['save_type'] ?? ''));
    if (!empty($spell['requires_attack_roll'])) {
      return match ($degree) {
        'critical_success' => $amount * 2,
        'success' => $amount,
        default => 0,
      };
    }
    if ($save_type !== NULL && $save_type !== 'none') {
      return match ($degree) {
        'critical_success' => 0,
        'success' => str_starts_with($save_type, 'basic_') ? (int) floor($amount / 2) : $this->outcomeDamage($spell, 'Success', $amount),
        'failure' => $amount,
        'critical_failure' => str_starts_with($save_type, 'basic_') ? $amount * 2 : $this->outcomeDamage($spell, 'Critical Failure', $amount),
        default => $amount,
      };
    }
    return $amount;
  }

  protected function outcomeDamage(array $spell, string $label, int $amount): int {
    $text = strtolower((string) ($spell['effects']['outcomes'][$label] ?? ''));
    if (str_contains($text, 'unaffected') || str_contains($text, 'no damage')) {
      return 0;
    }
    if (str_contains($text, 'half damage')) {
      return (int) floor($amount / 2);
    }
    if (str_contains($text, 'double damage')) {
      return $amount * 2;
    }
    return $amount;
  }

  /**
   * Add Cleric font/feat mutations to the already-resolved spell batch.
   *
   * @param array<string, mixed> $result
   * @param array<int, array<string, mixed>> $targets
   * @param array<string, mixed>|null $source_participant
   * @param array<string, mixed> $source_entity
   * @param array<string, mixed> $spell
   */
  protected function applyClericFontAugments(
    array &$result,
    array $targets,
    string $source_actor_id,
    ?array $source_participant,
    array $source_entity,
    array $spell,
    int $cast_rank
  ): void {
    if (strtolower((string) (
      $source_entity['basicInfo']['class']
      ?? $source_entity['class']
      ?? ''
    )) !== 'cleric') {
      return;
    }
    $spell_id = strtolower((string) ($spell['id'] ?? ''));
    if (!in_array($spell_id, ['heal', 'harm'], TRUE)) {
      return;
    }
    $overrides = (array) (
      $source_entity['features']['featEffects']['feat_overrides'] ?? []
    );
    $level = max(1, (int) (
      $source_entity['basicInfo']['level']
      ?? $source_entity['level']
      ?? 1
    ));
    foreach ($result['target_results'] as $index => &$target_result) {
      $target = $targets[$index] ?? [];
      $target_ref = (string) (
        $target_result['target_id']
        ?? $this->participantEntityRef($target)
      );
      if ($spell_id === 'heal'
        && !empty($overrides['healing-hands'])) {
        $target_result['healing'] = (int) (
          $target_result['healing'] ?? 0
        ) + $level;
        $target_result['mutations'][] = [
          'kind' => 'heal',
          'amount' => $level,
          'source' => ['action_id' => 'healing-hands'],
        ];
      }
      if ($spell_id === 'harm'
        && !empty($overrides['harming-hands'])
        && (int) ($target_result['damage'] ?? 0) > 0) {
        $target_result['damage'] = (int) (
          $target_result['damage'] ?? 0
        ) + $level;
        $target_result['mutations'][] = [
          'kind' => 'damage',
          'delivery' => 'spell',
          'components' => [[
            'amount' => $level,
            'damage_type' => 'void',
          ]],
          'source' => ['action_id' => 'harming-hands'],
        ];
      }
      if ($spell_id === 'heal'
        && !empty($overrides['holy-castigation'])
        && $this->isUndead($target)) {
        $damage = 6;
        $target_result['damage'] = (int) (
          $target_result['damage'] ?? 0
        ) + $damage;
        $target_result['mutations'][] = [
          'kind' => 'damage',
          'delivery' => 'spell',
          'components' => [[
            'amount' => $damage,
            'damage_type' => 'good',
          ]],
          'source' => ['action_id' => 'holy-castigation'],
          'bypass_resistance' => TRUE,
        ];
      }
      unset($target_result);
    }
    $result['damage'] = array_sum(array_map(
      static fn(array $target): int => (int) ($target['damage'] ?? 0),
      (array) $result['target_results']
    ));
    $result['healing'] = array_sum(array_map(
      static fn(array $target): int => (int) ($target['healing'] ?? 0),
      (array) $result['target_results']
    ));

    $self_healing = 0;
    if ($spell_id === 'heal'
      && !empty($overrides['communal-healing'])
      && count($result['target_results']) === 1
      && ($result['target_results'][0]['target_id'] ?? '') !== $source_actor_id) {
      $self_healing = max(1, $cast_rank);
    }
    if ($spell_id === 'harm'
      && !empty($overrides['sap-life'])
      && (int) ($result['damage'] ?? 0) > 0) {
      $self_healing = max($self_healing, $cast_rank);
    }
    if ($self_healing > 0) {
      $result['target_results'][] = [
        'target_id' => $source_actor_id,
        'degree' => 'automatic',
        'roll' => NULL,
        'total' => NULL,
        'damage' => 0,
        'healing' => $self_healing,
        'damage_packets' => [],
        'state_effect_packets' => [],
        'mutations' => [[
          'kind' => 'heal',
          'amount' => $self_healing,
          'source' => [
            'action_id' => $spell_id === 'heal'
              ? 'communal-healing'
              : 'sap-life',
          ],
        ]],
        'is_defeated' => FALSE,
        '_source_participant' => $source_participant,
      ];
      $targets[] = (array) $source_participant;
    }
  }

  /**
   * @return array<string, int>
   */
  protected function conditionsForDegree(array $spell, string $degree): array {
    if ($degree === 'automatic' || ($degree === 'critical_success' && empty($spell['requires_attack_roll']))) {
      return [];
    }
    $label = match ($degree) {
      'success' => 'Success',
      'failure' => 'Failure',
      'critical_failure' => 'Critical Failure',
      default => '',
    };
    $outcome = (string) ($spell['effects']['outcomes'][$label] ?? '');
    $conditions = [];
    foreach ((array) ($spell['conditions_caused'] ?? []) as $condition) {
      $condition = strtolower(str_replace(' ', '_', trim((string) $condition)));
      if ($condition === '' || $condition === 'none') {
        continue;
      }
      if ($outcome === '' && !empty($spell['requires_attack_roll']) && in_array($degree, ['success', 'critical_success'], TRUE)) {
        $conditions[$condition] = 1;
        continue;
      }
      if ($outcome !== '' && preg_match('/\b' . preg_quote(str_replace('_', ' ', $condition), '/') . '\s*(\d+)?\b/i', $outcome, $match) === 1) {
        $conditions[$condition] = isset($match[1]) && $match[1] !== '' ? max(0, (int) $match[1]) : 1;
      }
    }
    return $conditions;
  }

  protected function resolveHealingFormula(array $spell): ?string {
    $description = (string) ($spell['description'] ?? '');
    if (preg_match('/\b(?:restore|restores|regain|regains)\s+(\d+d\d+(?:\s*[+-]\s*\d+)?|\d+)\s+(?:temporary\s+)?hit points\b/i', $description, $match) === 1) {
      return str_replace(' ', '', $match[1]);
    }
    return NULL;
  }

  protected function rollHeightenedHealing(string $formula, array $spell, int $cast_rank): int {
    $amount = $this->rollFormula($formula);
    $base_rank = max(1, (int) ($spell['rank'] ?? $spell['level'] ?? 1));
    $rank_increase = max(0, $cast_rank - $base_rank);
    foreach ((array) ($spell['heightened_scaling'] ?? $spell['heightened'] ?? []) as $heightening) {
      if (!is_array($heightening) || (string) ($heightening['type'] ?? '') !== 'step') {
        continue;
      }
      $step = max(1, (int) ($heightening['step'] ?? 1));
      $applications = (int) floor($rank_increase / $step);
      $text = (string) ($heightening['text'] ?? '');
      if ($applications > 0 && preg_match('/(?:healing|hit points)[^.]*increases? by\s+(\d+d\d+(?:\+\d+)?|\d+)/i', $text, $match) === 1) {
        for ($i = 0; $i < $applications; $i++) {
          $amount += $this->rollFormula($match[1]);
        }
      }
    }
    return $amount;
  }

  protected function rollHeightenedFormula(string $formula, array $spell, int $cast_rank): int {
    $amount = $this->rollFormula($formula);
    $base_rank = max(1, (int) ($spell['rank'] ?? $spell['level'] ?? 1));
    $rank_increase = max(0, $cast_rank - $base_rank);
    foreach ((array) ($spell['heightened_scaling'] ?? $spell['heightened'] ?? []) as $heightening) {
      if (!is_array($heightening) || (string) ($heightening['type'] ?? '') !== 'step') {
        continue;
      }
      $step = max(1, (int) ($heightening['step'] ?? 1));
      $applications = (int) floor($rank_increase / $step);
      $text = (string) ($heightening['text'] ?? '');
      if ($applications > 0 && preg_match('/damage increases? by\s+(\d+d\d+(?:\+\d+)?)/i', $text, $match) === 1) {
        for ($i = 0; $i < $applications; $i++) {
          $amount += $this->rollFormula($match[1]);
        }
      }
    }
    return $amount;
  }

  protected function persistentDamageApplies(array $spell, array $target, string $degree): bool {
    if (!in_array($degree, ['automatic', 'success', 'failure', 'critical_failure', 'critical_success'], TRUE)) {
      return FALSE;
    }
    if (!empty($spell['requires_attack_roll']) && !in_array($degree, ['success', 'critical_success'], TRUE)) {
      return FALSE;
    }
    $description = strtolower((string) ($spell['description'] ?? ''));
    if (!str_contains($description, 'wearing metal armor or is made of metal')) {
      return TRUE;
    }
    $entity = !empty($target['entity_ref']) ? json_decode((string) $target['entity_ref'], TRUE) : [];
    $searchable = strtolower(json_encode([
      'traits' => $entity['traits'] ?? [],
      'armor' => $entity['armor'] ?? $entity['equipment']['armor'] ?? [],
    ]) ?: '');
    return str_contains($searchable, 'metal');
  }

  protected function persistentDamageHeightening(array $spell, int $cast_rank): int {
    $base_rank = max(1, (int) ($spell['rank'] ?? $spell['level'] ?? 1));
    $rank_increase = max(0, $cast_rank - $base_rank);
    foreach ((array) ($spell['heightened_scaling'] ?? $spell['heightened'] ?? []) as $heightening) {
      if (!is_array($heightening) || (string) ($heightening['type'] ?? '') !== 'step') {
        continue;
      }
      $step = max(1, (int) ($heightening['step'] ?? 1));
      if (preg_match('/persistent [a-z]+ damage increases? by\s+(\d+)/i', (string) ($heightening['text'] ?? ''), $match) === 1) {
        return (int) floor($rank_increase / $step) * (int) $match[1];
      }
    }
    return 0;
  }

  protected function rollFormula(string $formula): int {
    $formula = str_replace(' ', '', strtolower($formula));
    if (ctype_digit($formula)) {
      return (int) $formula;
    }
    if (!$this->isDiceFormula($formula)) {
      throw new \InvalidArgumentException("Unsupported spell formula '{$formula}'.");
    }
    return max(0, (int) ($this->rollModifiers->rollFormula($formula)['total'] ?? 0));
  }

  protected function isDiceFormula(string $formula): bool {
    $formula = str_replace(' ', '', strtolower($formula));
    return ctype_digit($formula)
      || preg_match('/^\d+d\d+(?:[+-]\d+)?$/', $formula) === 1;
  }

  protected function resolveSaveBonus(
    array $target,
    string $save_type,
    array $spell = []
  ): int {
    $entity = !empty($target['entity_ref']) ? json_decode((string) $target['entity_ref'], TRUE) : [];
    if (!is_array($entity)) {
      $entity = [];
    }
    $bonus = 0;
    foreach ([
      $save_type . '_save',
      $save_type . '_modifier',
      'saves.' . $save_type,
    ] as $field) {
      if (str_contains($field, '.')) {
        [, $key] = explode('.', $field, 2);
        $value = $entity['saves'][$key] ?? NULL;
      }
      else {
        $value = $target[$field] ?? $entity[$field] ?? NULL;
      }
      if (is_numeric($value)) {
        $bonus = (int) $value;
        break;
      }
    }
    foreach ((array) ($entity['rage_state']['turn_start_states'] ?? []) as $state) {
      if (is_array($state)) {
        $bonus += (int) ($state['saving_throw_penalty'] ?? 0);
      }
    }
    $overrides = $entity['features']['featEffects']['feat_overrides'] ?? [];
    $spell_traits = array_map('strtolower', (array) ($spell['traits'] ?? []));
    $spell_school = strtolower((string) (
      $spell['school'] ?? $spell['tradition'] ?? ''
    ));
    if (in_array('disease', $spell_traits, TRUE)
      && is_array($overrides['divine-health'] ?? NULL)) {
      $bonus += (int) ($overrides['divine-health']['save_bonus'] ?? 1);
    }
    if ($spell_school === 'necromancy'
      && is_array($overrides['aura-of-life'] ?? NULL)) {
      $bonus += (int) (
        $overrides['aura-of-life']['saving_throw_bonus']['amount'] ?? 1
      );
    }
    if (is_array($overrides['diamond-soul'] ?? NULL)
      && strtolower((string) ($spell['tradition'] ?? $spell['source'] ?? '')) !== 'none') {
      $bonus += (int) (
        $overrides['diamond-soul']['saving_throw_bonus']['amount'] ?? 1
      );
    }
    if (is_array($entity['pending_saving_throw_bonus'] ?? NULL)
      && ($entity['pending_saving_throw_bonus']['save_type'] ?? '') === $save_type) {
      $bonus += (int) ($entity['pending_saving_throw_bonus']['bonus'] ?? 0);
    }
    return $bonus;
  }

  protected function resolveDuration(array $spell): ?array {
    $duration = strtolower(trim((string) ($spell['duration'] ?? '')));
    if (preg_match('/(\d+)\s+round/', $duration, $match) === 1) {
      return ['type' => 'rounds', 'remaining' => (int) $match[1]];
    }
    if (preg_match('/(\d+)\s+minute/', $duration, $match) === 1) {
      return ['type' => 'minutes', 'remaining' => (int) $match[1]];
    }
    return NULL;
  }

  protected function targetsSelf(array $spell): bool {
    return str_contains(strtolower((string) ($spell['targets'] ?? '')), 'self')
      || strtolower(trim((string) ($spell['range'] ?? ''))) === 'self';
  }

  protected function isUndead(array $participant): bool {
    $entity = !empty($participant['entity_ref']) ? json_decode((string) $participant['entity_ref'], TRUE) : [];
    $traits = is_array($entity['traits'] ?? NULL) ? $entity['traits'] : [];
    return in_array('undead', array_map(static fn($trait): string => strtolower((string) $trait), $traits), TRUE);
  }

  protected function isMagicMissile(string $spell_id): bool {
    return preg_replace('/[^a-z0-9]+/', '', strtolower($spell_id)) === 'magicmissile';
  }

  protected function participantEntityRef(array $participant): string {
    $entity = !empty($participant['entity_ref']) ? json_decode((string) $participant['entity_ref'], TRUE) : [];
    foreach (['instance_id', 'entity_id', 'actor_id', 'character_id'] as $key) {
      if (is_scalar($entity[$key] ?? NULL) && trim((string) $entity[$key]) !== '') {
        return trim((string) $entity[$key]);
      }
    }
    return (string) ($participant['id'] ?? '');
  }

  protected function findParticipant(array $encounter, string $entity_ref): ?array {
    $needle = strtolower(trim($entity_ref));
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      if (strtolower((string) ($participant['id'] ?? '')) === $needle) {
        return $participant;
      }
      $candidate = strtolower($this->participantEntityRef($participant));
      if ($candidate === $needle) {
        return $participant;
      }
    }
    return NULL;
  }

}
