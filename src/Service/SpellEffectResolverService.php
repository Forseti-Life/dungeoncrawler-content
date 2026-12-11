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
    protected ?SpellDefinitionCompilerService $spellCompiler = NULL,
    protected ?MovementResolverService $movementResolver = NULL,
    protected ?DeityService $deityService = NULL,
    protected ?CombatEffectModifierService $combatEffectModifier = NULL,
    protected ?GmSpellAdjudicationService $gmAdjudication = NULL,
    protected ?CombatEncounterStore $encounterStore = NULL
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
    ?array $attack_result_override = NULL,
    array $runtime_context = []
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
      $attack_result_override,
      $runtime_context
    );
    $adjudications = $this->extractGmAdjudications($resolution);
    unset($resolution['adjudication_targets']);
    foreach ($resolution['effect_batch']['targets'] as &$effect_target) {
      $effect_target['mutations'] = array_values(array_filter(
        (array) ($effect_target['mutations'] ?? []),
        static fn(mixed $mutation): bool =>
          !is_array($mutation)
          || strtolower((string) ($mutation['kind'] ?? ''))
            !== 'gm_adjudication'
      ));
    }
    unset($effect_target);
    $resolution['effect_batch']['targets'] = array_values(array_filter(
      $resolution['effect_batch']['targets'],
      static fn(array $effect_target): bool =>
        (array) ($effect_target['mutations'] ?? []) !== []
    ));
    if ($this->effectApplication === NULL) {
      throw new \RuntimeException(
        'Spell effect application requires the canonical effect application service.'
      );
    }
    $applied = $resolution['effect_batch']['targets'] === []
      ? [
        'target_results' => [],
        'damage_packets' => [],
        'state_effect_packets' => [],
      ]
      : $this->effectApplication->apply(
        $resolution['effect_batch'],
        [
          'encounter_id' => $encounter_id,
          'campaign_id' => isset($runtime_context['campaign_id'])
            ? (int) $runtime_context['campaign_id']
            : NULL,
          'room_id' => trim((string) (
            $runtime_context['room_id']
            ?? $runtime_context['dungeon_data']['active_room_id']
            ?? $runtime_context['dungeon_data']['current_room_id']
            ?? ''
          )),
          'action_id' => 'spell:' . (string) (
            $spell['id'] ?? $spell['name'] ?? ''
          ),
          'runtime_context' => $runtime_context,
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
    if ($adjudications !== [] && $this->gmAdjudication === NULL) {
      throw new \RuntimeException(
        'GM-adjudicated spell requires GmSpellAdjudicationService.'
      );
    }
    $resolution['gm_adjudications'] = [];
    foreach ($adjudications as $adjudication) {
      $resolution['gm_adjudications'][] = $this->gmAdjudication->adjudicate(
        $adjudication['target'],
        $adjudication['mutation'],
        [
          'campaign_id' => $runtime_context['campaign_id'] ?? NULL,
          'room_id' => $runtime_context['room_id']
            ?? $runtime_context['dungeon_data']['active_room_id']
            ?? $runtime_context['dungeon_data']['current_room_id']
            ?? '',
          'action_id' => 'spell:' . (string) (
            $spell['id'] ?? $spell['name'] ?? ''
          ),
          'spell_id' => (string) ($spell['id'] ?? ''),
          'spell_name' => (string) ($spell['name'] ?? ''),
          'cast_rank' => $cast_rank,
          'source' => $resolution['effect_batch']['source'],
          'runtime_context' => $runtime_context,
        ]
      );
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
    ?array $attack_result_override = NULL,
    array $runtime_context = []
  ): array {
    $runtime_context['spell_dc'] = max(0, $spell_dc);
    $encounter = $this->encounterState->getState($encounter_id);

    $spell_id = trim((string) ($spell['id'] ?? ''));
    $spell_name = trim((string) ($spell['name'] ?? $spell_id));
    $spell = $this->materializeRuntimeTraits($spell, $runtime_context);
    if (!empty(
      $runtime_context['actor_dealt_enemy_damage_this_turn']
    ) && !empty($spell['upgrade_damage_dice_after_enemy_damage'])) {
      foreach (array_keys((array) ($spell['damage'] ?? [])) as $index) {
        $damage_entry = $spell['damage'][$index] ?? NULL;
        if (!is_array($damage_entry)
          || !empty($damage_entry['persistent'])) {
          continue;
        }
        $damage_entry['formula'] = preg_replace(
          '/d8\b/',
          'd12',
          (string) ($damage_entry['formula'] ?? '')
        ) ?? (string) ($damage_entry['formula'] ?? '');
        $spell['damage'][$index] = $damage_entry;
      }
      foreach ([
        'heightened',
        'heightened_scaling',
      ] as $heightening_key) {
        if (!is_array($spell[$heightening_key] ?? NULL)) {
          continue;
        }
        foreach ($spell[$heightening_key] as &$heightening) {
          if (!is_array($heightening)) {
            continue;
          }
          $heightening['text'] = preg_replace(
            '/d8\b/',
            'd12',
            (string) ($heightening['text'] ?? '')
          ) ?? (string) ($heightening['text'] ?? '');
        }
        unset($heightening);
      }
    }
    $this->assertExecutableMechanics($spell_id, $spell);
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
      $target_role = '';
      if (is_array($target_ref)) {
        if (($target_ref['scope'] ?? '') !== 'participant') {
          $targets[] = [
            '_effect_target' => $target_ref,
            'id' => $target_ref['id'],
            'entity_id' => $target_ref['id'],
          ];
          continue;
        }
        $target_role = strtolower(trim((string) (
          $target_ref['target_role'] ?? ''
        )));
        $target_ref = (string) $target_ref['id'];
      }
      $participant = $this->findParticipant($encounter, (string) $target_ref);
      if ($participant === NULL) {
        throw new \InvalidArgumentException("Spell target '{$target_ref}' is not present in encounter {$encounter_id}.");
      }
      if ($target_role !== '') {
        $participant['_target_role'] = $target_role;
      }
      $targets[] = $participant;
    }

    $source_participant = $this->findParticipant(
      $encounter,
      $source_actor_id
    );
    if ($targets === [] && $this->targetsSelf($spell)) {
      $source = $source_participant;
      if ($source !== NULL) {
        $targets[] = $source;
      }
    }
    $source_mutation_target = $this->sourceMutationParticipant(
      $source_actor_id,
      $source_participant,
      $targets,
      $spell,
      $cast_rank
    );
    if (is_array($source_mutation_target)) {
      $targets[] = $source_mutation_target;
    }
    $temporary_immunity_id = strtolower(trim((string) (
      $spell['temporary_immunity_definition_id'] ?? ''
    )));
    if ($temporary_immunity_id !== '') {
      if ($this->combatEffectModifier === NULL) {
        throw new \RuntimeException(sprintf(
          "Spell '%s' immunity check requires the combat effect modifier service.",
          $spell_id
        ));
      }
      $immunity_candidates = strtolower((string) (
        $spell['temporary_immunity_scope'] ?? 'target'
      )) === 'source'
        ? (is_array($source_participant) ? [$source_participant] : [])
        : $targets;
      foreach ($immunity_candidates as $candidate) {
        if (is_array($candidate['_effect_target'] ?? NULL)) {
          continue;
        }
        $target_ref = $this->participantEntityRef($candidate);
        if ($this->combatEffectModifier->hasActiveEffect(
          $target_ref,
          $temporary_immunity_id
        )) {
          throw new \InvalidArgumentException(sprintf(
            "Spell '%s' target '%s' is temporarily immune.",
            $spell_id,
            $target_ref
          ));
        }
      }
    }

    $result = [
      'spell_id' => $spell_id,
      'spell_name' => $spell_name,
      'spell_traits' => array_values(array_unique(array_map(
        'strval',
        (array) ($spell['traits'] ?? [])
      ))),
      'cast_rank' => $cast_rank,
      'target_results' => [],
      'damage' => 0,
      'healing' => 0,
      'damage_packets' => [],
      'state_effect_packets' => [],
      'mutations' => [],
      'is_defeated' => FALSE,
      'adjudication_targets' => [],
    ];
    $source_entity = $source_participant !== NULL
      ? json_decode((string) (
          $source_participant['entity_ref'] ?? '{}'
        ), TRUE)
      : [];
    $source_entity = is_array($source_entity) ? $source_entity : [];
    $target_runtime_context = array_replace(
      $runtime_context,
      ['source_entity' => $source_entity]
    );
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
          'cast_rank' => $cast_rank,
          'spell_dc' => $spell_dc,
          'spell_attack_modifier' => $spell_attack_modifier,
          'attack_result_override' => $attack_result_override,
        ]
      );
    }

    foreach ($targets as $target) {
      $this->assertTargetPreconditions(
        $target,
        $spell,
        $encounter_id,
        $source_actor_id,
        $source_participant
      );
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
        $attack_result_override,
        $target_runtime_context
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
      }
      foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
        if (!is_array($mutation)) {
          continue;
        }
        if (!$this->mutationAppliesAtRank($mutation, $cast_rank)) {
          continue;
        }
        $apply_to_source = !empty(
          is_array($mutation['application_policy'] ?? NULL)
            ? ($mutation['application_policy']['apply_to_source'] ?? FALSE)
            : FALSE
        );
        $source_only = !empty(
          $target['_source_mutation_target'] ?? FALSE
        );
        if ($apply_to_source !== $source_only) {
          continue;
        }
        $runtime_matches = TRUE;
        foreach ((array) (
          $mutation['runtime_values'] ?? []
        ) as $input_key => $allowed_values) {
          $input_key = trim((string) $input_key);
          if ($input_key === ''
            || !array_key_exists($input_key, $runtime_context)) {
            throw new \InvalidArgumentException(sprintf(
              "Spell '%s' requires runtime input '%s'.",
              $spell_id,
              $input_key
            ));
          }
          $allowed_values = array_map(
            'strtolower',
            array_map('strval', (array) $allowed_values)
          );
          if (!in_array(
            strtolower((string) $runtime_context[$input_key]),
            $allowed_values,
            TRUE
          )) {
            $runtime_matches = FALSE;
            break;
          }
        }
        if (!$runtime_matches) {
          continue;
        }
        $scopes = array_map(
          'strval',
          (array) ($mutation['target_scopes'] ?? [])
        );
        if ($scopes !== [] && !in_array('participant', $scopes, TRUE)) {
          continue;
        }
        $required_target_roles = array_map(
          'strtolower',
          array_map('strval', (array) (
            $mutation['target_roles'] ?? []
          ))
        );
        if ($required_target_roles !== []
          && !in_array(
            strtolower((string) ($target['_target_role'] ?? '')),
            $required_target_roles,
            TRUE
          )) {
          continue;
        }
        $recipient_team = strtolower(trim((string) (
          $mutation['recipient_team'] ?? ''
        )));
        if ($recipient_team !== '') {
          $source_team = strtolower((string) (
            $source_participant['team'] ?? ''
          ));
          $target_team = strtolower((string) (
            $target['team'] ?? ''
          ));
          $same_team = $source_team !== ''
            && $source_team === $target_team;
          if (($recipient_team === 'ally' && !$same_team)
            || ($recipient_team === 'enemy' && $same_team)) {
            continue;
          }
        }
        $required_degree = strtolower(trim((string) (
          $mutation['degree'] ?? ''
        )));
        if ($required_degree !== ''
          && $required_degree !== 'automatic'
          && $required_degree !== strtolower((string) (
            $target_result['degree'] ?? ''
          ))) {
          continue;
        }
        $branch_traits = array_map(
          'strtolower',
          array_map('strval', (array) (
            $mutation['branch_target_traits'] ?? []
          ))
        );
        if ($branch_traits !== []
          && !array_filter(
            $branch_traits,
            fn(string $trait): bool =>
              $this->targetHasTraitOrCondition(
                $target,
                $trait,
                $encounter_id
              )
          )) {
          continue;
        }
        $excluded_traits = array_map(
          'strtolower',
          array_map('strval', (array) (
            $mutation['excluded_target_traits'] ?? []
          ))
        );
        if (array_filter(
          $excluded_traits,
          fn(string $trait): bool =>
            $this->targetHasTraitOrCondition(
              $target,
              $trait,
              $encounter_id
            )
        )) {
          continue;
        }
        if (!empty($mutation['requires_target_is_source'])
          && strtolower($this->participantEntityRef($target))
            !== strtolower($source_actor_id)) {
          continue;
        }
        $secondary_save = strtolower(trim((string) (
          $mutation['secondary_save_type'] ?? ''
        )));
        if ($secondary_save !== '' && $secondary_save !== 'none') {
          $secondary_roll_options = $this->resolveParticipantRollOptions(
            $target,
            $encounter_id,
            $runtime_context + [
              'roll_check_kind' => 'saving_throw',
              'save_type' => $secondary_save,
            ]
          );
          $secondary_check = $this->rollModifiers->resolveCheck(
            $this->resolveSaveBonus(
              $target,
              $secondary_save,
              $spell,
              $source_actor_id,
              $runtime_context
            ),
            $spell_dc,
            [],
            NULL,
            $secondary_roll_options
          );
          $target_result['secondary_checks'][] = [
            'save_type' => $secondary_save,
            'roll' => (int) $secondary_check['natural_roll'],
            'total' => (int) $secondary_check['total'],
            'degree' => (string) $secondary_check['degree'],
          ];
          $secondary_degrees = array_map(
            'strtolower',
            array_map('strval', (array) (
              $mutation['secondary_apply_degrees']
              ?? ['failure', 'critical_failure']
            ))
          );
          if (!in_array(
            strtolower((string) $secondary_check['degree']),
            $secondary_degrees,
            TRUE
          )) {
            continue;
          }
        }
        foreach ((array) (
          $mutation['requires_target_conditions'] ?? []
        ) as $required_condition) {
          $condition = strtolower(trim((string) $required_condition));
          if ($condition === '') {
            continue;
          }
          if (!$this->conditionManager->hasCondition(
            (int) ($target['id'] ?? 0),
            $condition,
            $encounter_id
          )) {
            throw new \InvalidArgumentException(sprintf(
              "Spell '%s' requires target condition '%s'.",
              $spell_id,
              $condition
            ));
          }
        }
        foreach ((array) (
          $mutation['requires_target_traits'] ?? []
        ) as $required_trait) {
          $trait = strtolower(trim((string) $required_trait));
          if ($trait === '') {
            continue;
          }
          $entity = json_decode(
            (string) ($target['entity_ref'] ?? '{}'),
            TRUE
          );
          $traits = array_map(
            'strtolower',
            array_map('strval', (array) (
              is_array($entity) ? ($entity['traits'] ?? []) : []
            ))
          );
          if (!in_array($trait, $traits, TRUE)) {
            throw new \InvalidArgumentException(sprintf(
              "Spell '%s' requires target trait '%s'.",
              $spell_id,
              $trait
            ));
          }
        }
        $materialized = $this->materializeMutationForRank(
          $mutation,
          $cast_rank
        );
        $materialized = $this->materializeRuntimeMutation(
          $materialized,
          $runtime_context,
          $spell_id,
          $cast_rank
        );
        if (($materialized['kind'] ?? '') === 'damage'
          && is_string($materialized['damage_formula'] ?? NULL)) {
          $formula = (string) $materialized['damage_formula'];
          if (!empty(
            $runtime_context['actor_dealt_enemy_damage_this_turn']
          )) {
            $formula = preg_replace(
              '/d8\b/',
              'd12',
              $formula
            ) ?? $formula;
          }
          $materialized['components'] = [[
            'amount' => $this->rollHeightenedFormula(
              $formula,
              $spell,
              $cast_rank
            ),
            'damage_type' => (string) (
              $materialized['damage_type'] ?? 'physical'
            ),
          ]];
          unset($materialized['damage_formula']);
        }
        if (($materialized['kind'] ?? '') === 'movement'
          && !is_array($materialized['to'] ?? NULL)
          && is_array($runtime_context['destination_hex'] ?? NULL)) {
          $materialized['to'] = $runtime_context['destination_hex'];
          $materialized['room_id'] = (string) (
            $runtime_context['destination_room_id'] ?? ''
          );
        }
        $materialized['resolved_degree'] = (string) (
          $target_result['degree'] ?? ''
        );
        if ($materialized['kind'] === 'heal'
          && is_string($materialized['healing_formula'] ?? NULL)) {
          $materialized['amount'] = $this->rollFormula(
            (string) $materialized['healing_formula']
          );
          unset($materialized['healing_formula']);
        }
        if ($materialized['kind'] === 'condition_remove'
          && isset(
            $materialized['value_payload']['condition']
          )) {
          $materialized['condition'] = (string) (
            $materialized['value_payload']['condition']
          );
        }
        $materialized = $this->materializeRelatedTargetMutation(
          $materialized,
          $targets,
          $source_actor_id,
          $spell_id,
          $target
        );
        $target_result['mutations'][] =
          $this->materializeForcedMovement(
            $materialized,
            $source_participant,
            $target,
            $runtime_context,
            $spell_id
          );
      }
      $result['target_results'][] = $target_result;
      $target_entity = json_decode(
        (string) ($target['entity_ref'] ?? '{}'),
        TRUE
      );
      $result['adjudication_targets'][] = [
        'participant_id' => (int) ($target['id'] ?? 0),
        'entity_id' => (string) (
          $target['entity_id'] ?? $target_result['target_id'] ?? ''
        ),
        'actor_entity' => is_array($target_entity)
          ? $target_entity
          : [],
      ];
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
    $replacement_groups = [];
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
      $mutations = array_values(array_map(
        static function (array $mutation) use (&$replacement_groups): array {
          $policy = is_array($mutation['application_policy'] ?? NULL)
            ? $mutation['application_policy']
            : [];
          if (empty($policy['replace_source_definition'])) {
            return $mutation;
          }
          $definition_id = strtolower(trim((string) (
            $mutation['definition_id']
            ?? $mutation['effect_name']
            ?? $mutation['kind']
            ?? ''
          )));
          if (isset($replacement_groups[$definition_id])) {
            unset($policy['replace_source_definition']);
            $mutation['application_policy'] = $policy;
            return $mutation;
          }
          $replacement_groups[$definition_id] = TRUE;
          return $mutation;
        },
        (array) ($target_result['mutations'] ?? [])
      ));
      $effect_targets[] = [
        'target' => $structured_target,
        'check' => [
          'roll' => $target_result['roll'] ?? NULL,
          'total' => $target_result['total'] ?? NULL,
          'degree' => $target_result['degree'] ?? 'automatic',
        ],
        'degree' => $target_result['degree'] ?? 'automatic',
        'mutations' => $mutations,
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
    ?array $attack_result_override = NULL,
    array $runtime_context = []
  ): array {
    $effect_target = is_array($target['_effect_target'] ?? NULL)
      ? $target['_effect_target']
      : NULL;
    if (is_array($effect_target)) {
      $source_participant = $this->findParticipant(
        $this->encounterState->getState($encounter_id),
        $source_actor_id
      );
      return $this->resolveNonParticipantTarget(
        $source_actor_id,
        $effect_target,
        $spell,
        $cast_rank,
        $runtime_context,
        $source_participant
      );
    }
    $target_ref = $this->participantEntityRef($target);
    $target_participant_id = (int) ($target['id'] ?? 0);
    $spell_id = trim((string) ($spell['id'] ?? ''));
    $spell_name = trim((string) ($spell['name'] ?? $spell_id));
    $degree = 'automatic';
    $roll = NULL;
    $total = NULL;
    $roll_policy = [];
    $monk_legendary_failure = FALSE;
    $damage_failure_half = FALSE;
    $monk_legendary = '';
    $base_save_type = '';
    $attack_missed = FALSE;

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
        $source_participant = $this->findParticipant(
          $this->encounterState->getState($encounter_id),
          $source_actor_id
        );
        $attack_roll_options = is_array($source_participant)
          ? $this->resolveParticipantRollOptions(
            $source_participant,
            $encounter_id,
            $runtime_context
          )
          : ['fortune' => FALSE, 'misfortune' => FALSE];
        $attack_modifier = $spell_attack_modifier;
        foreach ((array) (
          $spell['contextual_attack_bonuses'] ?? []
        ) as $contextual_bonus) {
          if (!is_array($contextual_bonus)) {
            continue;
          }
          $required_traits = array_values(array_filter(array_map(
            'strval',
            (array) ($contextual_bonus['required_target_traits'] ?? [])
          )));
          if ($required_traits !== []
            && !array_filter(
              $required_traits,
              fn(string $trait): bool =>
                $this->targetHasTraitOrCondition(
                  $target,
                  strtolower($trait),
                  $encounter_id
                )
            )) {
            continue;
          }
          $attack_modifier += (int) (
            $contextual_bonus['value'] ?? 0
          );
        }
        $check = $this->rollModifiers->resolveCheck(
          $attack_modifier,
          (int) ($target['ac'] ?? 10),
          [],
          NULL,
          $attack_roll_options
        );
        $roll_policy = $attack_roll_options + [
          'natural_rolls' => $check['natural_rolls'] ?? [],
        ];
        $roll = (int) $check['natural_roll'];
        $total = (int) $check['total'];
        $degree = (string) $check['degree'];
      }
      if (!empty($spell['save_after_successful_attack'])) {
        $attack_degree = strtolower($degree);
        $roll_policy['spell_attack_degree'] = $attack_degree;
        if (!in_array(
          $attack_degree,
          ['success', 'critical_success'],
          TRUE
        )) {
          $attack_missed = TRUE;
        }
        else {
          $save_type = SpellCatalogService::normalizeSaveType(
            (string) ($spell['save_type'] ?? '')
          );
          $base_save_type = str_replace(
            'basic_',
            '',
            (string) $save_type
          );
          $save_bonus = $this->resolveSaveBonus(
            $target,
            $base_save_type,
            $spell,
            $source_actor_id,
            $runtime_context
          );
          $save_roll_options = $this->resolveParticipantRollOptions(
            $target,
            $encounter_id,
            $runtime_context + [
              'roll_check_kind' => 'saving_throw',
              'save_type' => $base_save_type,
            ]
          );
          $save = $this->rollModifiers->resolveCheck(
            $save_bonus,
            $spell_dc,
            [],
            NULL,
            $save_roll_options
          );
          $roll = (int) $save['natural_roll'];
          $total = (int) $save['total'];
          $degree = (string) $save['degree'];
          $replacement = $this->consumePendingSavingThrowReplacement(
            $target,
            $base_save_type,
            $spell_id
          );
          if (is_array($replacement)
            && (int) $replacement['total'] > $total) {
            $roll = (int) ($replacement['roll'] ?? $roll);
            $total = (int) $replacement['total'];
            $degree = (new CombatCalculator())
              ->calculateDegreeOfSuccess($total, $spell_dc, $roll);
          }
          if ($attack_degree === 'critical_success'
            && !empty($spell[
              'critical_attack_worsens_save_one_degree'
            ])) {
            $degree = $this->worsenDegreeOfSuccess($degree);
            $roll_policy['critical_attack_save_worsened'] = TRUE;
          }
          $roll_policy = $roll_policy + $save_roll_options + [
            'natural_rolls' => $save['natural_rolls'] ?? [],
          ];
        }
      }
    }
    else {
      $save_type = SpellCatalogService::normalizeSaveType((string) ($spell['save_type'] ?? ''));
      if ($save_type === NULL || $save_type === 'none') {
        foreach ((array) (
          $spell['target_trait_save_types'] ?? []
        ) as $trait_rule) {
          if (!is_array($trait_rule)) {
            continue;
          }
          $matches = array_filter(
            array_map(
              'strval',
              (array) ($trait_rule['required_traits'] ?? [])
            ),
            fn(string $trait): bool =>
              $this->targetHasTraitOrCondition(
                $target,
                strtolower($trait),
                $encounter_id
              )
          );
          if ($matches !== []) {
            $save_type = SpellCatalogService::normalizeSaveType(
              (string) ($trait_rule['save_type'] ?? '')
            );
            break;
          }
        }
      }
      if ($save_type !== NULL && $save_type !== 'none') {
        $willing_degree = strtolower(trim((string) (
          $runtime_context['willing_ally_save_degree'] ?? ''
        )));
        if ($willing_degree !== '') {
          if (empty($spell['allows_willing_ally_save_degree'])
            || !in_array(
              $willing_degree,
              [
                'critical_success',
                'success',
                'failure',
                'critical_failure',
              ],
              TRUE
            )) {
            throw new \InvalidArgumentException(sprintf(
              "Spell '%s' does not allow willing save outcome '%s'.",
              $spell_id,
              $willing_degree
            ));
          }
          $degree = $willing_degree;
          $roll_policy = [
            'willing_ally_save_degree' => $willing_degree,
          ];
        }
        else {
          $base_save_type = str_replace('basic_', '', $save_type);
          $save_bonus = $this->resolveSaveBonus(
            $target,
            $base_save_type,
            $spell,
            $source_actor_id,
            $runtime_context
          );
          $save_roll_options = $this->resolveParticipantRollOptions(
            $target,
            $encounter_id,
            $runtime_context + [
              'roll_check_kind' => 'saving_throw',
              'save_type' => $base_save_type,
            ]
          );
          $check = $this->rollModifiers->resolveCheck(
            $save_bonus,
            $spell_dc,
            [],
            NULL,
            $save_roll_options
          );
          $roll_policy = $save_roll_options + [
            'natural_rolls' => $check['natural_rolls'] ?? [],
          ];
          $roll = (int) $check['natural_roll'];
          $total = (int) $check['total'];
          $degree = (string) $check['degree'];
          $replacement = $this->consumePendingSavingThrowReplacement(
            $target,
            $base_save_type,
            $spell_id
          );
          if (is_array($replacement)
            && (int) $replacement['total'] > $total) {
            $roll = (int) ($replacement['roll'] ?? $roll);
            $total = (int) $replacement['total'];
            $degree = (new CombatCalculator())
              ->calculateDegreeOfSuccess($total, $spell_dc, $roll);
            $roll_policy['save_replacement'] = [
              'source' => (string) (
                $replacement['source'] ?? 'counter_performance'
              ),
              'original_total' => (int) $check['total'],
              'replacement_total' => $total,
            ];
          }
        }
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
    $damage_aura_persistent_applied = FALSE;
    $target_hp_before = (int) ($target['hp'] ?? $target['current_hp'] ?? 0);
    $target_hp_after = $target_hp_before;
    $is_defeated = FALSE;
    $contextual_weakness_remaining = TRUE;

    foreach ((array) ($spell['damage'] ?? []) as $damage) {
      if (!is_array($damage)) {
        continue;
      }
      if (!empty($damage['burst_only'])
        && empty($runtime_context['resolve_burst_damage'])) {
        continue;
      }
      $damage_degrees = array_map(
        'strtolower',
        array_map('strval', (array) ($damage['degrees'] ?? []))
      );
      if ($damage_degrees !== []
        && !in_array(strtolower($degree), $damage_degrees, TRUE)) {
        continue;
      }
      $damage_scopes = array_map(
        'strval',
        (array) ($damage['target_scopes'] ?? [])
      );
      if ($damage_scopes !== []
        && !in_array('participant', $damage_scopes, TRUE)) {
        continue;
      }
      $application_phase = strtolower(trim((string) (
        $damage['application_phase'] ?? ''
      )));
      $is_sustain = !empty($runtime_context['is_sustain_spell']);
      if (($application_phase === 'cast' && $is_sustain)
        || ($application_phase === 'sustain' && !$is_sustain)) {
        continue;
      }
      $required_damage_traits = array_map(
        'strtolower',
        array_map(
          'strval',
          (array) ($damage['required_target_traits'] ?? [])
        )
      );
      if ($required_damage_traits !== []
        && !array_filter(
          $required_damage_traits,
          fn(string $trait): bool =>
            $this->targetHasTraitOrCondition(
              $target,
              $trait,
              $encounter_id
            )
        )) {
        continue;
      }
      $formula = trim((string) ($damage['formula'] ?? ''));
      $damage_type = trim((string) ($damage['type'] ?? ''));
      $excluded_traits = array_map(
        'strtolower',
        array_map('strval', (array) (
          $damage['excluded_target_traits'] ?? []
        ))
      );
      if (array_filter(
        $excluded_traits,
        fn(string $trait): bool => $this->targetHasTraitOrCondition(
          $target,
          $trait,
          $encounter_id
        )
      )) {
        continue;
      }
      if (in_array($damage_type, ['selected', 'dynamic'], TRUE)) {
        $allowed_types = array_map(
          'strtolower',
          array_map('strval', (array) (
            $damage['allowed_types'] ?? []
          ))
        );
        $selected_type = strtolower(trim((string) (
          $runtime_context['damage_type'] ?? ''
        )));
        if ($selected_type === '' || (
          $allowed_types !== []
          && !in_array($selected_type, $allowed_types, TRUE)
        )) {
          throw new \InvalidArgumentException(sprintf(
            "Spell '%s' requires an allowed damage type.",
            $spell_id
          ));
        }
        if (!empty($damage['requires_source_deity_alignment'])) {
          $this->requireSourceDeityAlignment(
            $spell_id,
            $selected_type,
            is_array($runtime_context['source_entity'] ?? NULL)
              ? $runtime_context['source_entity']
              : []
          );
        }
        $damage_type = $selected_type;
      }
      if (!$this->isDiceFormula($formula) || $damage_type === '' || $damage_type === 'none') {
        continue;
      }
      $damage_degrees = array_map(
        'strtolower',
        array_map('strval', (array) ($damage['degrees'] ?? []))
      );
      if ($damage_degrees !== []
        && !in_array(
          strtolower($degree),
          $damage_degrees,
          TRUE
        )) {
        continue;
      }
      if (!empty($damage['persistent'])) {
        if (!$this->persistentDamageApplies(
          $spell,
          $target,
          $degree,
          $damage
        )) {
          continue;
        }
        $heightening_bonus = $this->persistentDamageHeightening(
          $spell,
          $cast_rank,
          $damage
        );
        $resolved_formula = $this->resolveRankFormula(
          $formula,
          $damage,
          $cast_rank
        );
        $amount = $this->rollFormula(
          (string) $resolved_formula['formula']
        ) + $heightening_bonus;
        if (empty($spell['requires_attack_roll'])) {
          $amount = $this->adjustDamageForDegree(
            $amount,
            $degree,
            $spell,
            2,
            $save_type
          );
        }
        if ($amount <= 0) {
          continue;
        }
        $persistent_formula = str_replace(
          ' ',
          '',
          strtolower((string) $resolved_formula['formula'])
        )
          . ($heightening_bonus > 0 ? '+' . $heightening_bonus : '');
        $condition = 'persistent_damage_' . strtolower($damage_type);
        $mutations[] = [
          'kind' => 'persistent_damage',
          'condition' => $condition,
          'damage_type' => (string) $damage_type,
          'amount' => $amount,
          'duration' => $this->resolveDuration($spell),
          'source' => [
            'action_id' => 'spell:' . $spell_id,
            'formula' => $persistent_formula,
            'condition_link_group' => (string) (
              $damage['condition_link_group'] ?? ''
            ),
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
      $resolved_formula = $this->resolveRankFormula(
        $formula,
        $damage,
        $cast_rank
      );
      $amount = $this->rollHeightenedFormula(
        (string) $resolved_formula['formula'],
        $spell,
        $cast_rank
      );
      $ability_modifier = $resolved_formula['ability_modifier']
        ?? ($damage['ability_modifier'] ?? NULL);
      if ($ability_modifier === 'spellcasting') {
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
        $amount = $this->adjustDamageForDegree(
          $amount,
          $degree,
          $spell,
          (int) ($damage['critical_multiplier'] ?? 2),
          $save_type
        );
      }
      if ($monk_legendary_failure || (
        $degree === 'failure'
        && $monk_legendary !== ''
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
        'is_nonlethal' => in_array(
          'nonlethal',
          array_map(
            'strtolower',
            array_map('strval', (array) ($spell['traits'] ?? []))
          ),
          TRUE
        ),
        'source' => [
          'action_id' => 'spell:' . $spell_id,
          'traits' => array_values((array) ($spell['traits'] ?? [])),
          'apply_contextual_weakness' => $contextual_weakness_remaining,
          'transfer_damage_as_temporary_hp_to_source' => !empty(
            $spell['transfer_damage_as_temporary_hp_to_source']
          ),
          'transfer_only_if_target_dead' => !empty(
            $spell['transfer_only_if_target_dead']
          ),
          'temporary_hp_duration_rounds' => max(
            1,
            (int) ($spell['temporary_hp_duration_rounds'] ?? 1)
          ),
          'death_effect' => !empty($spell['death_effect']),
        ],
        'components' => [[
          'amount' => $amount,
          'damage_type' => $damage_type,
        ]],
      ];
      $contextual_weakness_remaining = FALSE;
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
      if (!$damage_aura_persistent_applied
        && $this->combatEffectModifier !== NULL) {
        $formula = $this->combatEffectModifier
          ->resolveDamageAuraPersistentFormula(
            (string) $damage_type,
            $target,
            (array) (
              $this->encounterState->getState($encounter_id)
                ['participants'] ?? []
            )
          );
        if ($formula !== NULL) {
          $persistent_amount = $this->rollFormula($formula);
          $mutations[] = [
            'kind' => 'persistent_damage',
            'condition' => 'persistent_damage_fire',
            'damage_type' => 'fire',
            'amount' => $persistent_amount,
            'duration' => NULL,
            'source' => [
              'action_id' => 'spell:incendiary-aura',
              'formula' => $formula,
            ],
          ];
          $damage_aura_persistent_applied = TRUE;
        }
      }
    }

    $healing_formula = $this->resolveHealingFormula($spell);
    $healing_target_policy = strtolower(trim((string) (
      $spell['healing_target_policy'] ?? 'living'
    )));
    $healing_target_matches = $healing_target_policy === 'undead'
      ? $this->isUndead($target)
      : !$this->isUndead($target);
    if ($healing_formula !== NULL && $healing_target_matches) {
      $healing = $this->rollHeightenedHealing($healing_formula, $spell, $cast_rank);
      $healing += (int) (
        $spell['healing_flat_bonus_per_rank'] ?? 0
      ) * max(1, $cast_rank);
      if ($this->combatEffectModifier !== NULL) {
        $healing += $this->combatEffectModifier->resolveHealingAuraBonus(
          $spell_id,
          $cast_rank,
          $target,
          (array) ($this->encounterState->getState(
            $encounter_id
          )['participants'] ?? []),
          is_scalar($runtime_context['spell_cast_key'] ?? NULL)
            ? (string) $runtime_context['spell_cast_key']
            : NULL
        );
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

    foreach (
      $attack_missed ? [] : $this->conditionsForDegree($spell, $degree)
      as $condition => $value
    ) {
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
      'roll_policy' => $roll_policy,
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
    int $cast_rank,
    array $runtime_context = [],
    ?array $source = NULL
  ): array {
    $scope = strtolower((string) ($target['scope'] ?? ''));
    $target_ref = (string) ($target['id'] ?? '');
    $mutations = [];
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (!is_array($mutation)) {
        continue;
      }
      if (!$this->mutationAppliesAtRank($mutation, $cast_rank)) {
        continue;
      }
      if (!empty(
        is_array($mutation['application_policy'] ?? NULL)
          ? ($mutation['application_policy']['apply_to_source'] ?? FALSE)
          : FALSE
      )) {
        continue;
      }
      $scopes = array_map(
        'strval',
        (array) ($mutation['target_scopes'] ?? [])
      );
      if ($scopes !== [] && !in_array($scope, $scopes, TRUE)) {
        continue;
      }
      $required_degree = strtolower(trim((string) (
        $mutation['degree'] ?? ''
      )));
      if ($required_degree !== '' && $required_degree !== 'automatic') {
        continue;
      }
      $materialized = $this->materializeMutationForRank(
        $mutation,
        $cast_rank
      );
      $materialized = $this->materializeRuntimeMutation(
        $materialized,
        $runtime_context,
        (string) ($spell['id'] ?? ''),
        $cast_rank
      );
      if (($materialized['kind'] ?? '') === 'damage'
        && is_string($materialized['damage_formula'] ?? NULL)) {
        $formula = (string) $materialized['damage_formula'];
        if (!empty(
          $runtime_context['actor_dealt_enemy_damage_this_turn']
        )) {
          $formula = preg_replace(
            '/d8\b/',
            'd12',
            $formula
          ) ?? $formula;
        }
        $materialized['components'] = [[
          'amount' => $this->rollHeightenedFormula(
            $formula,
            $spell,
            $cast_rank
          ),
          'damage_type' => (string) (
            $materialized['damage_type'] ?? 'physical'
          ),
        ]];
        unset($materialized['damage_formula']);
      }
      if (($materialized['kind'] ?? '') === 'movement'
        && !is_array($materialized['to'] ?? NULL)
        && is_array($runtime_context['destination_hex'] ?? NULL)) {
        $materialized['to'] = $runtime_context['destination_hex'];
      }
      if ($scope === 'item'
        && ($materialized['kind'] ?? '') === 'movement'
        && !is_array($materialized['to'] ?? NULL)
        && is_array($runtime_context['destination_hex'] ?? NULL)) {
        $materialized['to'] = $runtime_context['destination_hex'];
        $materialized['room_id'] = (string) (
          $runtime_context['destination_room_id'] ?? ''
        );
      }
      if (($materialized['kind'] ?? '') === 'forced_movement') {
        $movement_target = $target;
        $materialized = $this->materializeForcedMovement(
          $materialized,
          $source,
          $movement_target,
          $runtime_context,
          (string) ($spell['id'] ?? '')
        );
      }
      $mutations[] = $materialized;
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

  /**
   * Apply declarative rank overrides to one shared effect mutation.
   */
  private function materializeMutationForRank(
    array $mutation,
    int $cast_rank
  ): array {
    $overrides = is_array($mutation['rank_overrides'] ?? NULL)
      ? $mutation['rank_overrides']
      : [];
    foreach ($overrides as $override) {
      if (!is_array($override)
        || $cast_rank < (int) ($override['minimum_rank'] ?? 0)) {
        continue;
      }
      foreach (
        [
          'value_payload',
          'application_policy',
          'duration',
          'metadata',
          'channel_metadata',
        ]
        as $field
      ) {
        if (!is_array($override[$field] ?? NULL)) {
          continue;
        }
        $mutation[$field] = array_replace_recursive(
          is_array($mutation[$field] ?? NULL)
            ? $mutation[$field]
            : [],
          $override[$field]
        );
      }
      foreach ([
        'max_bulk',
        'distance_ft',
        'max_distance_ft',
        'include_details',
      ] as $field) {
        if (array_key_exists($field, $override)) {
          $mutation[$field] = $override[$field];
        }
      }
    }
    $payload = is_array($mutation['value_payload'] ?? NULL)
      ? $mutation['value_payload']
      : [];
    if (($payload['formula_pattern'] ?? '')
      === 'cast_rank_flat') {
      $payload['formula'] = (string) max(1, $cast_rank);
      unset($payload['formula_pattern']);
      $mutation['value_payload'] = $payload;
    }
    if (($payload['boosted_formula_pattern'] ?? '')
      === 'cast_rank_d6') {
      $payload['boosted_formula'] = max(1, $cast_rank) . 'd6';
      unset($payload['boosted_formula_pattern']);
      $mutation['value_payload'] = $payload;
    }
    if (($payload['value_formula'] ?? '') === 'half_cast_rank_min_1') {
      $payload['value'] = max(1, (int) floor($cast_rank / 2));
      unset($payload['value_formula']);
      $mutation['value_payload'] = $payload;
    }
    if (($payload['value_formula'] ?? '')
      === 'base_plus_one_per_two_ranks') {
      $payload['value'] = (int) ($payload['base_value'] ?? 0)
        + max(0, (int) floor((max(1, $cast_rank) - 1) / 2));
      unset($payload['value_formula']);
      unset($payload['base_value']);
      $mutation['value_payload'] = $payload;
    }
    if (($payload['value_formula'] ?? '')
      === 'base_plus_two_per_rank') {
      $payload['value'] = (int) ($payload['base_value'] ?? 0)
        + 2 * max(0, $cast_rank - max(
          1,
          (int) ($mutation['base_rank'] ?? 1)
        ));
      unset($payload['value_formula'], $payload['base_value']);
      $mutation['value_payload'] = $payload;
    }
    if (!empty($payload['bind_cast_rank'])) {
      $payload['cast_rank'] = max(1, $cast_rank);
      unset($payload['bind_cast_rank']);
      $mutation['value_payload'] = $payload;
    }
    if (($payload['value_formula'] ?? '')
      === 'base_plus_one_per_rank') {
      $payload['value'] = (int) ($payload['base_value'] ?? 0)
        + max(0, $cast_rank - max(
          1,
          (int) ($mutation['base_rank'] ?? 1)
        ));
      unset($payload['value_formula'], $payload['base_value']);
      $mutation['value_payload'] = $payload;
    }
    if (($payload['value_formula'] ?? '') === 'double_cast_rank') {
      $payload['value'] = 2 * max(1, $cast_rank);
      unset($payload['value_formula']);
      $mutation['value_payload'] = $payload;
    }
    if (($payload['value_formula'] ?? '')
      === 'base_plus_two_per_two_ranks') {
      $payload['value'] = (int) ($payload['base_value'] ?? 0)
        + 2 * max(0, (int) floor(($cast_rank - 1) / 2));
      unset($payload['value_formula'], $payload['base_value']);
      $mutation['value_payload'] = $payload;
    }
    if (($mutation['amount_formula'] ?? '')
      === 'base_plus_two_per_rank') {
      $mutation['amount'] = (int) ($mutation['base_amount'] ?? 0)
        + 2 * max(0, $cast_rank - max(
          1,
          (int) ($mutation['base_rank'] ?? 1)
        ));
      unset($mutation['amount_formula'], $mutation['base_amount']);
    }
    if (($mutation['amount_formula'] ?? '')
      === 'base_plus_one_per_rank') {
      $mutation['amount'] = (int) ($mutation['base_amount'] ?? 0)
        + max(0, $cast_rank - max(
          1,
          (int) ($mutation['base_rank'] ?? 1)
        ));
      unset($mutation['amount_formula'], $mutation['base_amount']);
    }
    if (($mutation['amount_formula'] ?? '')
      === 'five_times_cast_rank') {
      $mutation['amount'] = 5 * max(1, $cast_rank);
      unset($mutation['amount_formula']);
    }
    if (($mutation['amount_formula'] ?? '')
      === 'base_plus_six_per_rank') {
      $mutation['amount'] = (int) ($mutation['base_amount'] ?? 0)
        + 6 * max(0, $cast_rank - 1);
      unset($mutation['amount_formula'], $mutation['base_amount']);
    }
    if (($payload['damage_formula'] ?? '')
      === 'base_plus_two_per_rank') {
      $payload['damage_amount'] = (int) ($payload['base_damage'] ?? 2)
        + 2 * max(0, $cast_rank - 1);
      unset($payload['damage_formula'], $payload['base_damage']);
      $mutation['value_payload'] = $payload;
    }
    unset($mutation['rank_overrides']);
    return $mutation;
  }

  private function mutationAppliesAtRank(
    array $mutation,
    int $cast_rank
  ): bool {
    $minimum = is_numeric($mutation['minimum_cast_rank'] ?? NULL)
      ? (int) $mutation['minimum_cast_rank']
      : NULL;
    $maximum = is_numeric($mutation['maximum_cast_rank'] ?? NULL)
      ? (int) $mutation['maximum_cast_rank']
      : NULL;
    return ($minimum === NULL || $cast_rank >= $minimum)
      && ($maximum === NULL || $cast_rank <= $maximum);
  }

  private function materializeRuntimeTraits(
    array $spell,
    array $runtime_context
  ): array {
    $traits = array_values(array_unique(array_map(
      'strval',
      (array) ($spell['traits'] ?? [])
    )));
    foreach ((array) ($spell['runtime_trait_maps'] ?? []) as $input_key => $map) {
      $input_key = (string) $input_key;
      if (!is_array($map)
        || !array_key_exists($input_key, $runtime_context)
        || !is_scalar($runtime_context[$input_key])) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' requires runtime input '%s'.",
          (string) ($spell['id'] ?? ''),
          $input_key
        ));
      }
      $selected = (string) $runtime_context[$input_key];
      if (!array_key_exists($selected, $map)
        || !is_scalar($map[$selected])
        || trim((string) $map[$selected]) === '') {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' runtime input '%s' must select a mapped trait.",
          (string) ($spell['id'] ?? ''),
          $input_key
        ));
      }
      $traits[] = trim((string) $map[$selected]);
    }
    $spell['traits'] = array_values(array_unique($traits));
    return $spell;
  }

  private function consumePendingSavingThrowReplacement(
    array $target,
    string $save_type,
    string $spell_id
  ): ?array {
    $entity = !empty($target['entity_ref'])
      ? json_decode((string) $target['entity_ref'], TRUE)
      : [];
    if (!is_array($entity)) {
      return NULL;
    }
    $replacement = is_array(
      $entity['pending_saving_throw_replacement'] ?? NULL
    ) ? $entity['pending_saving_throw_replacement'] : [];
    if ($replacement === []
      || strtolower((string) ($replacement['save_type'] ?? ''))
        !== strtolower($save_type)
      || (trim((string) ($replacement['spell_id'] ?? '')) !== ''
        && trim((string) ($replacement['spell_id'] ?? ''))
          !== trim($spell_id))) {
      return NULL;
    }
    if ($this->encounterStore !== NULL) {
      unset($entity['pending_saving_throw_replacement']);
      $this->encounterStore->updateParticipant(
        (int) ($target['id'] ?? 0),
        ['entity_ref' => $entity]
      );
    }
    return $replacement;
  }

  /**
   * Materialize a player-selected effect-use scope.
   *
   * @param array<string, mixed> $mutation
   * @param array<string, mixed> $runtime_context
   *
   * @return array<string, mixed>
   */
  private function materializeRuntimeMutation(
    array $mutation,
    array $runtime_context,
    string $spell_id,
    int $cast_rank = 1
  ): array {
    if (strtolower((string) (
      ($mutation['value_payload']['kind'] ?? '')
    )) === 'temporary_grant_set'
      && is_array(
        $mutation['value_payload']['morph_options'] ?? NULL
      )) {
      $payload = $mutation['value_payload'];
      $selection_input = (string) (
        $payload['runtime_selection_input'] ?? 'morph_choices'
      );
      $selected = $runtime_context[$selection_input] ?? [];
      $selected = is_array($selected) ? $selected : [$selected];
      $selected = array_values(array_unique(array_filter(array_map(
        'strtolower',
        array_map('strval', $selected)
      ))));
      $maximum = max(1, (int) (
        $cast_rank >= 10 ? 3 : ($cast_rank >= 6 ? 2 : 1)
      ));
      if ($selected === [] || count($selected) > $maximum) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' requires between 1 and %d morph choices.",
          $spell_id,
          $maximum
        ));
      }
      $eligible = array_map(
        'strtolower',
        array_map('strval', (array) (
          $runtime_context['eligible_morph_options'] ?? []
        ))
      );
      $condition_names = [];
      $attack_profiles = [];
      $stock_phrases = [];
      $unarmed_reach = 0;
      $weapon_reach = 0;
      $fly_speed = 0;
      $critical_precision_resistance = 0;
      foreach ($selected as $choice) {
        $option = $payload['morph_options'][$choice] ?? NULL;
        if (!is_array($option)
          || ($eligible !== []
            && !in_array($choice, $eligible, TRUE))) {
          throw new \InvalidArgumentException(sprintf(
            "Spell '%s' morph choice '%s' is not available.",
            $spell_id,
            $choice
          ));
        }
        $condition_names[] = (string) ($option['condition_name'] ?? '');
        $stock_phrases[] = (string) ($option['stock_phrase'] ?? '');
        if (is_array($option['attack_profile'] ?? NULL)) {
          $profile = $option['attack_profile'];
          if ($cast_rank >= 6
            && is_array(
              $option['rank_6_persistent_damage'] ?? NULL
            )) {
            $profile['persistent_on_hit'] =
              $option['rank_6_persistent_damage'];
          }
          if ($cast_rank >= 10
            && is_array(
              $option['rank_10_persistent_damage'] ?? NULL
            )) {
            $profile['persistent_on_hit'] =
              $option['rank_10_persistent_damage'];
          }
          $attack_profiles[] = $profile;
        }
        $unarmed_reach = max(
          $unarmed_reach,
          (int) ($option['unarmed_reach_ft'] ?? 0)
        );
        $weapon_reach = max(
          $weapon_reach,
          (int) ($option['weapon_reach_ft'] ?? 0)
        );
        $fly_speed = max(
          $fly_speed,
          (int) ($option['fly_speed_ft'] ?? 0)
        );
        $critical_precision_resistance = max(
          $critical_precision_resistance,
          (int) ($option['critical_precision_resistance'] ?? 0)
        );
      }
      $payload['condition_names'] = array_values(array_filter(
        $condition_names
      ));
      $payload['attack_profiles'] = $attack_profiles;
      $payload['stock_phrases'] = array_values(array_filter(
        $stock_phrases
      ));
      $payload['unarmed_reach_ft'] = $unarmed_reach;
      $payload['weapon_reach_ft'] = $weapon_reach;
      $payload['fly_speed_ft'] = $fly_speed;
      $payload['critical_precision_resistance'] =
        $critical_precision_resistance;
      unset(
        $payload['morph_options'],
        $payload['runtime_selection_input']
      );
      $mutation['value_payload'] = $payload;
      $mutation['effect_name'] = implode(
        ', ',
        $payload['condition_names']
      );
    }
    foreach ((array) (
      $mutation['runtime_bindings'] ?? []
    ) as $output_key => $input_key) {
      $output_key = trim((string) $output_key);
      $input_key = trim((string) $input_key);
      if ($output_key !== 'expires_at') {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' has unsupported runtime mutation binding '%s'.",
          $spell_id,
          $output_key
        ));
      }
      if ($input_key === ''
        || !is_numeric($runtime_context[$input_key] ?? NULL)) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' requires numeric runtime input '%s'.",
          $spell_id,
          $input_key
        ));
      }
      $mutation['expires_at'] = (int) $runtime_context[$input_key];
    }
    unset($mutation['runtime_bindings']);
    $payload = is_array($mutation['value_payload'] ?? NULL)
      ? $mutation['value_payload']
      : [];
    if (!empty($payload['bind_spell_dc'])) {
      $payload['spell_dc'] = (int) (
        $runtime_context['spell_dc'] ?? 0
      );
      if (!empty($payload['use_spell_dc_for_disbelief'])) {
        $payload['disbelief_dc'] = $payload['spell_dc'];
        unset($payload['use_spell_dc_for_disbelief']);
      }
      if (!empty($payload['use_spell_dc_for_perception'])) {
        $payload['perception_dc'] = $payload['spell_dc'];
        unset($payload['use_spell_dc_for_perception']);
      }
      unset($payload['bind_spell_dc']);
      $mutation['value_payload'] = $payload;
    }
    if (!empty($payload['roll_d20_on_cast'])) {
      $payload['forced_roll'] =
        $this->numberGenerationService->rollPathfinderDie(
          20,
          NULL,
          'foresight'
        );
      unset($payload['roll_d20_on_cast']);
      $mutation['value_payload'] = $payload;
    }
    foreach ((array) (
      $payload['runtime_bindings'] ?? []
    ) as $output_key => $input_key) {
      $output_key = trim((string) $output_key);
      $input_key = trim((string) $input_key);
      if ($output_key === ''
        || $input_key === ''
        || !array_key_exists($input_key, $runtime_context)
        || (!is_scalar($runtime_context[$input_key])
          && !is_array($runtime_context[$input_key])
          && $runtime_context[$input_key] !== NULL)) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' requires runtime input '%s'.",
          $spell_id,
          $input_key
        ));
      }
      $payload[$output_key] = $runtime_context[$input_key];
      $allowed_values = array_map(
        'strval',
        (array) (
          $payload['runtime_input_options'][$input_key] ?? []
        )
      );
      if ($allowed_values !== []
        && !in_array(
          (string) $runtime_context[$input_key],
          $allowed_values,
          TRUE
        )) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' runtime input '%s' must be one of: %s.",
          $spell_id,
          $input_key,
          implode(', ', $allowed_values)
        ));
      }
    }
    unset($payload['runtime_input_options']);
    unset($payload['runtime_bindings']);
    if (($payload['value_formula'] ?? '')
      === 'level_plus_proficiency_bonus') {
      $payload['value'] = max(0, (int) (
        $runtime_context['level'] ?? 0
      )) + max(0, (int) (
        $runtime_context['spellcasting_proficiency_bonus'] ?? 0
      ));
      unset($payload['value_formula']);
    }
    if (!empty($payload['dynamic_skill_stat'])) {
      $lore_skill = strtolower(trim((string) (
        $payload['lore_skill'] ?? ''
      )));
      $skill_slug = strtolower(trim((string) preg_replace(
        '/[^a-z0-9]+/',
        '_',
        $lore_skill
      ), '_'));
      if ($skill_slug === '') {
        throw new \InvalidArgumentException(
          "Spell '{$spell_id}' requires a Lore skill."
        );
      }
      $payload['stats'] = ['skill:' . (
        str_ends_with($skill_slug, '_lore')
          ? $skill_slug
          : $skill_slug . '_lore'
      )];
      unset($payload['dynamic_skill_stat'], $payload['lore_skill']);
    }
    $mutation['value_payload'] = $payload;
    $allowed_stats = array_map(
      'strtolower',
      array_map('strval', (array) ($payload['allowed_stats'] ?? []))
    );
    if ($allowed_stats !== []) {
      $selected_stat = strtolower(trim((string) (
        $runtime_context['effect_stat'] ?? ''
      )));
      if ($selected_stat === ''
        || !in_array($selected_stat, $allowed_stats, TRUE)) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' requires an allowed effect stat.",
          $spell_id
        ));
      }
      $payload['stats'] = [$selected_stat];
      if ($selected_stat === 'charisma_skill') {
        $payload['stats'] = [
          'skill:deception',
          'skill:diplomacy',
          'skill:intimidation',
          'skill:performance',
        ];
        $payload['negate_when_subject_observed_cast'] = TRUE;
      }
      elseif ($selected_stat === 'intelligence_skill') {
        $payload['stats'] = [
          'skill:arcana',
          'skill:crafting',
          'skill:occultism',
          'skill:society',
        ];
      }
      if (is_array($payload['values_by_stat'] ?? NULL)
        && array_key_exists(
          $selected_stat,
          $payload['values_by_stat']
        )) {
        $payload['value'] = (int) $payload['values_by_stat'][$selected_stat];
        unset($payload['values_by_stat']);
      }
      if (is_array($payload['copied_payload'] ?? NULL)) {
        $payload['copied_payload']['stats'] = $payload['stats'];
        if (!empty(
          $payload['negate_when_subject_observed_cast']
        )) {
          $payload['copied_payload']
            ['negate_when_subject_observed_cast'] = TRUE;
        }
      }
      unset($payload['allowed_stats']);
      $mutation['value_payload'] = $payload;
    }
    if (is_array($payload['ranked_reach_scaling'] ?? NULL)) {
      $reach_scaling = $payload['ranked_reach_scaling'];
      $step = max(1, (int) ($reach_scaling['every_ranks'] ?? 2));
      $steps = max(
        0,
        (int) floor(($cast_rank - 1) / $step)
      );
      $payload['extended_touch_spell_reach_ft'] = (int) (
        $reach_scaling['base_reach_ft'] ?? 20
      ) + ($steps * (int) (
        $reach_scaling['additional_reach_ft'] ?? 10
      ));
      unset($payload['ranked_reach_scaling']);
      $mutation['value_payload'] = $payload;
    }
    if (in_array(
      strtolower((string) ($mutation['kind'] ?? '')),
      ['condition_apply', 'condition_adjust', 'condition_remove'],
      TRUE
    )) {
      $mutation['source_rank'] = max(1, $cast_rank);
      $mutation['source_is_magical'] = TRUE;
    }
    if (($mutation['maximum_source_rank_formula'] ?? '')
      === 'cast_rank') {
      $mutation['maximum_source_rank'] = max(1, $cast_rank);
      unset($mutation['maximum_source_rank_formula']);
    }

    $variants = array_values(array_filter(
      (array) ($payload['allowed_item_variants'] ?? []),
      'is_array'
    ));
    if ($variants !== []) {
      $selected_variant = strtolower(trim((string) (
        $runtime_context['item_variant'] ?? ''
      )));
      $matched_variant = NULL;
      foreach ($variants as $variant) {
        if (strtolower(trim((string) ($variant['id'] ?? '')))
          === $selected_variant) {
          $matched_variant = $variant;
          break;
        }
      }
      if ($matched_variant === NULL) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' requires an allowed transient item variant.",
          $spell_id
        ));
      }
      $item = is_array($payload['item'] ?? NULL)
        ? $payload['item']
        : [];
      $quality = strtolower(trim((string) ($item['quality'] ?? '')));
      $variant_name = trim((string) (
        $matched_variant['name']
        ?? $matched_variant['id']
      ));
      $item['id'] = trim((string) $matched_variant['id']);
      $item['name'] = ($quality === 'virtuoso' ? 'Virtuoso ' : '')
        . $variant_name;
      $item['variant'] = strtolower($selected_variant);
      $payload['item'] = $item;
      unset($payload['allowed_item_variants']);
      $mutation['value_payload'] = $payload;
    }
    return $mutation;
  }

  /**
   * Bind a target-role reference to one canonical participant ref.
   *
   * @param array<string, mixed> $mutation
   * @param array<int, array<string, mixed>> $targets
   *
   * @return array<string, mixed>
   */
  private function materializeRelatedTargetMutation(
    array $mutation,
    array $targets,
    string $source_actor_id,
    string $spell_id,
    array $target
  ): array {
    $payload = is_array($mutation['value_payload'] ?? NULL)
      ? $mutation['value_payload']
      : [];
    if (!empty($payload['against_source_actor'])) {
      $payload['against_entity_ref'] = $source_actor_id;
      unset($payload['against_source_actor']);
      $mutation['value_payload'] = $payload;
    }
    $role = strtolower(trim((string) (
      $payload['against_target_role'] ?? ''
    )));
    $protected_role = strtolower(trim((string) (
      $payload['protected_target_role'] ?? ''
    )));
    if ($role === '' && $protected_role === '') {
      return $this->materializeTargetDerivedValue(
        $mutation,
        $target,
        $spell_id
      );
    }
    $role_to_resolve = $role !== '' ? $role : $protected_role;
    $related_ref = '';
    foreach ($targets as $candidate) {
      if (strtolower((string) ($candidate['_target_role'] ?? ''))
        !== $role_to_resolve) {
        continue;
      }
      $related_ref = $this->participantEntityRef($candidate);
      break;
    }
    if ($related_ref === '') {
      throw new \InvalidArgumentException(sprintf(
        "Spell '%s' requires related target role '%s'.",
        $spell_id,
        $role_to_resolve
      ));
    }
    if ($role !== '') {
      $payload['against_entity_ref'] = $related_ref;
      unset($payload['against_target_role']);
    }
    else {
      $payload['protected_target_ref'] = $related_ref;
      unset($payload['protected_target_role']);
    }
    $mutation['value_payload'] = $payload;
    return $this->materializeTargetDerivedValue(
      $mutation,
      $target,
      $spell_id
    );
  }

  /**
   * Derive a modifier value from canonical target runtime state.
   *
   * @param array<string, mixed> $mutation
   * @param array<string, mixed> $target
   *
   * @return array<string, mixed>
   */
  private function materializeTargetDerivedValue(
    array $mutation,
    array $target,
    string $spell_id
  ): array {
    $payload = is_array($mutation['value_payload'] ?? NULL)
      ? $mutation['value_payload']
      : [];
    if (($payload['value_formula'] ?? '')
      !== 'two_per_unarmed_damage_die_max_8') {
      return $mutation;
    }
    $entity = json_decode((string) (
      $target['entity_ref'] ?? '{}'
    ), TRUE);
    if (!is_array($entity)) {
      throw new \InvalidArgumentException(sprintf(
        "Spell '%s' target has no canonical runtime data.",
        $spell_id
      ));
    }
    $maximum_dice = 0;
    foreach ((array) ($entity['attacks'] ?? []) as $attack) {
      if (!is_array($attack)) {
        continue;
      }
      $notation = (string) (
        $attack['damage_dice']
        ?? $attack['damage']
        ?? ''
      );
      if (preg_match('/(?<count>\d+)d\d+/', $notation, $match) !== 1) {
        continue;
      }
      $traits = array_map(
        'strtolower',
        array_map('strval', (array) (
          $attack['traits'] ?? []
        ))
      );
      $category = strtolower((string) (
        $attack['category'] ?? $attack['weapon_type'] ?? ''
      ));
      if ($category === 'unarmed'
        || in_array('unarmed', $traits, TRUE)) {
        $maximum_dice = max(
          $maximum_dice,
          (int) $match['count']
        );
      }
    }
    if ($maximum_dice <= 0) {
      throw new \InvalidArgumentException(sprintf(
        "Spell '%s' target has no canonical unarmed damage dice.",
        $spell_id
      ));
    }
    $payload['value'] = min(8, $maximum_dice * 2);
    unset($payload['value_formula']);
    $mutation['value_payload'] = $payload;
    return $mutation;
  }

  private function resolveH3PresentationHex(array $dungeon_data, string $h3): array {
    if ($h3 === '') {
      throw new \RuntimeException('Forced movement requires canonical H3 positions.');
    }
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      foreach ((array) ($room['hexes'] ?? []) as $hex) {
        if (!is_array($hex)) {
          continue;
        }
        if (strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''))) === $h3) {
          $q = $hex['q'] ?? NULL;
          $r = $hex['r'] ?? NULL;
          if (is_numeric($q) && is_numeric($r)) {
            return ['q' => (int) $q, 'r' => (int) $r];
          }
        }
      }
    }
    throw new \RuntimeException(sprintf('Forced movement H3 %s is not present in dungeon geometry.', $h3));
  }

  private function resolvePresentationHexH3(array $dungeon_data, array $hex): string {
    $q = $hex['q'] ?? NULL;
    $r = $hex['r'] ?? NULL;
    if (!is_numeric($q) || !is_numeric($r)) {
      throw new \RuntimeException('Forced movement result has no presentation hex.');
    }
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      foreach ((array) ($room['hexes'] ?? []) as $room_hex) {
        if (!is_array($room_hex)) {
          continue;
        }
        if ((int) ($room_hex['q'] ?? PHP_INT_MIN) === (int) $q
          && (int) ($room_hex['r'] ?? PHP_INT_MIN) === (int) $r) {
          $h3 = strtolower(trim((string) ($room_hex['h3_index_res14'] ?? $room_hex['h3_index'] ?? '')));
          if ($h3 !== '') {
            return $h3;
          }
        }
      }
    }
    throw new \RuntimeException(sprintf('Forced movement result hex %d:%d has no H3 index.', (int) $q, (int) $r));
  }

  /**
   * Resolve a declarative forced-movement request against canonical geometry.
   *
   * @param array<string, mixed> $mutation
   * @param array<string, mixed>|null $source
   * @param array<string, mixed> $target
   * @param array<string, mixed> $runtime_context
   *
   * @return array<string, mixed>
   */
  private function materializeForcedMovement(
    array $mutation,
    ?array $source,
    array $target,
    array $runtime_context,
    string $spell_id
  ): array {
    if (strtolower((string) ($mutation['kind'] ?? ''))
      !== 'forced_movement') {
      return $mutation;
    }
    if ($this->movementResolver === NULL) {
      throw new \RuntimeException(
        "Spell '{$spell_id}' forced movement requires the movement resolver."
      );
    }
    $source_h3 = strtolower(trim((string) ($source['position_h3'] ?? '')));
    $target_h3 = strtolower(trim((string) ($target['position_h3'] ?? '')));
    if (!is_array($source) || !is_array($target)
      || $source_h3 === '' || $target_h3 === '') {
      throw new \RuntimeException(
        "Spell '{$spell_id}' forced movement requires source and target H3 positions."
      );
    }
    if (!is_array($runtime_context['dungeon_data'] ?? NULL)) {
      throw new \InvalidArgumentException(
        "Spell '{$spell_id}' forced movement requires dungeon geometry."
      );
    }
    $direction = strtolower(trim((string) (
      $mutation['direction'] ?? ''
    )));
    if (!in_array($direction, ['away_from_source', 'toward_source'], TRUE)) {
      throw new \InvalidArgumentException(
        "Spell '{$spell_id}' has unsupported forced movement direction '{$direction}'."
      );
    }
    $distance = (int) ($mutation['distance_ft'] ?? 0);
    if ($distance <= 0) {
      throw new \InvalidArgumentException(
        "Spell '{$spell_id}' forced movement requires a positive distance."
      );
    }
    $dungeon_data = $runtime_context['dungeon_data'];
    $target_hex = $this->resolveH3PresentationHex($dungeon_data, $target_h3);
    $source_hex = $this->resolveH3PresentationHex($dungeon_data, $source_h3);
    $direction_hex = $direction === 'away_from_source'
      ? [
        'q' => 2 * $target_hex['q'] - $source_hex['q'],
        'r' => 2 * $target_hex['r'] - $source_hex['r'],
      ]
      : $source_hex;
    $movement = $this->movementResolver->computeForcedMovement(
      $target_hex,
      $direction_hex,
      $distance,
      $runtime_context['dungeon_data']
    );
    $final_hex = is_array($movement['final_hex'] ?? NULL) ? $movement['final_hex'] : [];
    $final_h3 = $this->resolvePresentationHexH3($dungeon_data, $final_hex);
    $mutation['to'] = ['target_h3' => $final_h3];
    $mutation['actual_distance_ft'] = (int) (
      $movement['actual_feet'] ?? 0
    );
    return $mutation;
  }

  protected function adjustDamageForDegree(
    int $amount,
    string $degree,
    array $spell,
    int $critical_multiplier = 2,
    ?string $resolved_save_type = NULL
  ): int {
    $save_type = SpellCatalogService::normalizeSaveType(
      $resolved_save_type
      ?? (string) ($spell['save_type'] ?? '')
    );
    if (!empty($spell['requires_attack_roll'])) {
      return match ($degree) {
        'critical_success' => $amount * max(1, $critical_multiplier),
        'success' => $amount,
        'failure' => (int) floor(
          $amount * max(
            0,
            min(1, (float) (
              $spell['attack_failure_damage_multiplier'] ?? 0
            ))
          )
        ),
        default => 0,
      };
    }
    if ($save_type !== NULL && $save_type !== 'none') {
      return match ($degree) {
        'critical_success' => 0,
        'success' => str_starts_with($save_type, 'basic_') ? (int) floor($amount / 2) : $this->outcomeDamage($spell, 'Success', $amount),
        'failure' => $amount,
        'critical_failure' => str_starts_with($save_type, 'basic_') ? $amount * max(1, $critical_multiplier) : $this->outcomeDamage($spell, 'Critical Failure', $amount),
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
    if (preg_match('/\bhalf\b.*\bdamage\b/', $text) === 1) {
      return (int) floor($amount / 2);
    }
    if (preg_match('/\bdouble\b.*\bdamage\b/', $text) === 1) {
      return $amount * 2;
    }
    return $amount;
  }

  private function requireSourceDeityAlignment(
    string $spell_id,
    string $selected_type,
    array $source_entity
  ): void {
    if ($this->deityService === NULL) {
      throw new \RuntimeException(
        "Spell '{$spell_id}' alignment selection requires the deity service."
      );
    }
    $deity_input = trim((string) (
      $source_entity['basicInfo']['deity']
      ?? $source_entity['personality']['deity']
      ?? $source_entity['deity']
      ?? ''
    ));
    $deity = $deity_input !== ''
      ? $this->deityService->getByInput($deity_input)
      : NULL;
    if (!is_array($deity)) {
      throw new \InvalidArgumentException(
        "Spell '{$spell_id}' requires a recognized deity."
      );
    }
    $alignment = strtoupper(trim((string) ($deity['alignment'] ?? '')));
    $required_axis = match ($selected_type) {
      'good' => 'G',
      'evil' => 'E',
      'lawful' => 'L',
      'chaotic' => 'C',
      default => '',
    };
    if ($required_axis === '' || !str_contains($alignment, $required_axis)) {
      throw new \InvalidArgumentException(
        "Spell '{$spell_id}' selected damage type '{$selected_type}' "
        . "is not an alignment held by deity '{$deity_input}'."
      );
    }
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
          'is_nonlethal' => in_array(
            'nonlethal',
            array_map(
              'strtolower',
              array_map('strval', (array) ($spell['traits'] ?? []))
            ),
            TRUE
          ),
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
  private function worsenDegreeOfSuccess(string $degree): string {
    return match (strtolower($degree)) {
      'critical_success' => 'success',
      'success' => 'failure',
      'failure' => 'critical_failure',
      'critical_failure' => 'critical_failure',
      default => $degree,
    };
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
    $explicit_conditions = [];
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (!is_array($mutation)
        || strtolower((string) ($mutation['kind'] ?? ''))
          !== 'condition_apply'
        || strtolower(trim((string) ($mutation['degree'] ?? '')))
          !== strtolower($degree)) {
        continue;
      }
      $condition = strtolower(str_replace(
        ' ',
        '_',
        trim((string) ($mutation['condition'] ?? ''))
      ));
      if ($condition !== '') {
        $explicit_conditions[$condition] = TRUE;
      }
    }
    foreach ((array) ($spell['conditions_caused'] ?? []) as $condition) {
      $condition = strtolower(str_replace(' ', '_', trim((string) $condition)));
      if ($condition === '' || $condition === 'none') {
        continue;
      }
      if (!empty($explicit_conditions[$condition])) {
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
    $healing = $spell['healing'] ?? NULL;
    if (is_array($healing)) {
      $formula = trim((string) ($healing['formula'] ?? ''));
      return $formula !== '' && strtolower($formula) !== 'none'
        ? $formula
        : NULL;
    }
    if (is_string($healing) || is_numeric($healing)) {
      $formula = trim((string) $healing);
      return $formula !== '' && strtolower($formula) !== 'none'
        ? $formula
        : NULL;
    }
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
      if ($applications > 0 && preg_match('/(?:healing|hit points)[^.]*?increases? by\s+(\d+d\d+(?:\+\d+)?|\d+)|increases? the (?:healing|hit points) by\s+(\d+d\d+(?:\+\d+)?|\d+)/i', $text, $match) === 1) {
        $increase = $match[1] !== '' ? $match[1] : $match[2];
        for ($i = 0; $i < $applications; $i++) {
          $amount += $this->rollFormula($increase);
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
      if ($applications > 0 && preg_match(
        '/damage(?: on a hit)?(?:[^.]*?)\bincreases? by\s+(\d+d\d+(?:\+\d+)?|\d+)|increases? the damage by\s+(\d+d\d+(?:\+\d+)?|\d+)|damage(?:[^.]*?)\bincrease by\s+(\d+d\d+(?:\+\d+)?|\d+)/i',
        $text,
        $match
      ) === 1) {
        $increase = $match[1] !== ''
          ? $match[1]
          : ($match[2] !== '' ? $match[2] : $match[3]);
        for ($i = 0; $i < $applications; $i++) {
          $amount += $this->rollFormula($increase);
        }
      }
    }
    return $amount;
  }

  /**
   * Resolve an exact-rank formula and its ability modifier.
   *
   * @return array{formula:string,ability_modifier:?string}
   */
  private function resolveRankFormula(
    string $formula,
    array $damage,
    int $cast_rank
  ): array {
    $resolved = [
      'formula' => $formula,
      'ability_modifier' => $damage['ability_modifier'] ?? NULL,
    ];
    foreach ((array) ($damage['rank_formulas'] ?? []) as $entry) {
      if (!is_array($entry)
        || (int) ($entry['minimum_rank'] ?? 0) > $cast_rank) {
        continue;
      }
      $resolved = [
        'formula' => (string) (
          $entry['formula'] ?? $resolved['formula']
        ),
        'ability_modifier' => $entry['ability_modifier']
          ?? $resolved['ability_modifier'],
      ];
    }
    return $resolved;
  }

  protected function persistentDamageApplies(
    array $spell,
    array $target,
    string $degree,
    array $damage = []
  ): bool {
    $critical_only = FALSE;
    foreach ((array) ($spell['damage'] ?? []) as $damage) {
      if (is_array($damage)
        && !empty($damage['persistent'])
        && !empty($damage['critical_success_only'])) {
        $critical_only = TRUE;
        break;
      }
    }
    if (!in_array($degree, ['automatic', 'success', 'failure', 'critical_failure', 'critical_success'], TRUE)) {
      return FALSE;
    }
    $degrees = array_map(
      'strtolower',
      array_map('strval', (array) ($damage['degrees'] ?? []))
    );
    if ($degrees !== [] && !in_array(strtolower($degree), $degrees, TRUE)) {
      return FALSE;
    }
    if ($critical_only && $degree !== 'critical_success') {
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

  protected function persistentDamageHeightening(
    array $spell,
    int $cast_rank,
    array $damage = []
  ): int {
    $base_rank = max(1, (int) ($spell['rank'] ?? $spell['level'] ?? 1));
    $rank_increase = max(0, $cast_rank - $base_rank);
    $scaling = array_merge(
      is_array($damage['heightened_scaling'] ?? NULL)
        ? $damage['heightened_scaling']
        : [],
      (array) ($spell['heightened_scaling'] ?? $spell['heightened'] ?? [])
    );
    foreach ($scaling as $heightening) {
      if (!is_array($heightening) || (string) ($heightening['type'] ?? '') !== 'step') {
        continue;
      }
      $step = max(1, (int) ($heightening['step'] ?? 1));
      if (preg_match(
        '/persistent [a-z]+ damage(?: on a critical)? increases? by\s+(\d+d\d+(?:[+-]\d+)?|\d+)/i',
        (string) ($heightening['text'] ?? ''),
        $match
      ) === 1) {
        $applications = (int) floor($rank_increase / $step);
        $bonus = 0;
        for ($index = 0; $index < $applications; $index++) {
          $bonus += $this->rollFormula($match[1]);
        }
        return $bonus;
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
    array $spell = [],
    string $source_actor_id = '',
    array $runtime_context = []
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
    foreach ((array) ($spell['save_context_modifiers'] ?? []) as $modifier) {
      if (!is_array($modifier)
        || strtolower((string) ($modifier['stat'] ?? ''))
          !== strtolower($save_type . '_save')) {
        continue;
      }
      $condition = strtolower(trim((string) (
        $modifier['condition'] ?? ''
      )));
      $runtime_input = trim((string) (
        $modifier['runtime_input'] ?? ''
      ));
      $runtime_matches = $runtime_input !== ''
        && (!empty($runtime_context[$runtime_input])
          === (bool) ($modifier['when_true'] ?? TRUE));
      $participant_id = (int) ($target['id'] ?? 0);
      if ($condition !== ''
        && $participant_id > 0
        && $this->conditionManager->hasCondition(
          $participant_id,
          $condition,
          (int) ($runtime_context['encounter_id'] ?? 0)
        )) {
        $bonus += (int) ($modifier['value'] ?? 0);
      }
      elseif ($runtime_matches) {
        $bonus += (int) ($modifier['value'] ?? 0);
      }
    }
    $language_bonus = is_array(
      $spell['language_dependent_save_bonus'] ?? NULL
    ) ? $spell['language_dependent_save_bonus'] : [];
    $language_input = trim((string) (
      $language_bonus['runtime_input'] ?? ''
    ));
    if ($language_input !== ''
      && strtolower((string) (
        $runtime_context[$language_input] ?? ''
      )) === strtolower((string) (
        $language_bonus['when_value'] ?? ''
      ))) {
      $bonus += max(0, (int) ($language_bonus['bonus'] ?? 0));
    }
    if ($this->combatEffectModifier !== NULL) {
      $target_ref = $this->participantEntityRef($target);
      $active = $this->combatEffectModifier->resolve(
        $target_ref,
        $save_type . '_save',
        [
          'against_entity_ref' => $source_actor_id,
          'traits' => array_map(
            'strtolower',
            array_map('strval', (array) ($spell['traits'] ?? []))
          ),
          'ancestries' => array_map(
            'strtolower',
            $this->entityAncestries(
              is_array($source_entity = (
                $runtime_context['source_entity'] ?? NULL
              )) ? $source_entity : []
            )
          ),
        ]
      );
      $bonus += (int) ($active['value'] ?? 0);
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

  /**
   * Resolve canonical fortune/misfortune state for one participant check.
   *
   * @param array<string, mixed> $runtime_context
   *
   * @return array<string, mixed>
   */
  private function resolveParticipantRollOptions(
    array $participant,
    int $encounter_id,
    array $runtime_context
  ): array {
    $participant_id = (int) ($participant['id'] ?? 0);
    $flags = $participant_id > 0
      ? $this->conditionManager->getFortuneFlags(
        $participant_id,
        $encounter_id
      )
      : [];
    $options = [
      'fortune' => !empty($flags['has_fortune']),
      'misfortune' => !empty($flags['has_misfortune']),
      'check_kind' => strtolower(trim((string) (
        $runtime_context['roll_check_kind'] ?? 'check'
      ))),
      'save_type' => strtolower(trim((string) (
        $runtime_context['save_type'] ?? ''
      ))),
      'use_forced_roll' => !empty(
        $runtime_context['use_diviners_sight']
        ?? $runtime_context['use_forced_roll']
        ?? FALSE
      ),
    ];
    if (array_key_exists('fortune', $runtime_context)) {
      $options['fortune'] = !empty($runtime_context['fortune']);
    }
    if (array_key_exists('misfortune', $runtime_context)) {
      $options['misfortune'] = !empty($runtime_context['misfortune']);
    }
    if ($this->combatEffectModifier === NULL) {
      return $options;
    }
    return $this->combatEffectModifier->resolveRollOptions(
      $this->participantEntityRef($participant),
      $options
    );
  }

  private function assertTargetPreconditions(
    array $target,
    array $spell,
    int $encounter_id,
    string $source_actor_id = '',
    ?array $source_participant = NULL
  ): void {
    $preconditions = is_array($spell['target_preconditions'] ?? NULL)
      ? $spell['target_preconditions']
      : [];
    if ($preconditions === []) {
      return;
    }

    if (is_array($target['_effect_target'] ?? NULL)) {
      throw new \InvalidArgumentException(sprintf(
        "Spell '%s' requires a participant target.",
        (string) ($spell['id'] ?? '')
      ));
    }
    foreach ((array) ($preconditions['required_traits'] ?? [])
      as $trait) {
      $trait = strtolower(trim((string) $trait));
      if ($trait !== '' && !$this->targetHasTraitOrCondition(
        $target,
        $trait,
        $encounter_id
      )) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' requires target trait '%s'.",
          (string) ($spell['id'] ?? ''),
          $trait
        ));
      }
    }
    $required_any_traits = array_values(array_filter(array_map(
      static fn(mixed $trait): string => strtolower(
        trim((string) $trait)
      ),
      (array) ($preconditions['required_any_traits'] ?? [])
    ), static fn(string $trait): bool => $trait !== ''));
    if ($required_any_traits !== []
      && !array_filter(
        $required_any_traits,
        fn(string $trait): bool =>
          $this->targetHasTraitOrCondition(
            $target,
            $trait,
            $encounter_id
          )
      )) {
      throw new \InvalidArgumentException(sprintf(
        "Spell '%s' requires one target trait: %s.",
        (string) ($spell['id'] ?? ''),
        implode(', ', $required_any_traits)
      ));
    }
    foreach ((array) ($preconditions['excluded_traits'] ?? [])
      as $trait) {
      $trait = strtolower(trim((string) $trait));
      if ($trait !== '' && $this->targetHasTraitOrCondition(
        $target,
        $trait,
        $encounter_id
      )) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' cannot target trait '%s'.",
          (string) ($spell['id'] ?? ''),
          $trait
        ));
      }
    }
    $ownership = strtolower(trim((string) (
      $preconditions['ownership'] ?? ''
    )));
    if (in_array(
      $ownership,
      ['summoned_by_source', 'permanently_controlled_by_source'],
      TRUE
    )) {
      $target_entity = json_decode(
        (string) ($target['entity_ref'] ?? '{}'),
        TRUE
      );
      $target_entity = is_array($target_entity) ? $target_entity : [];
      $source_entity = is_array($source_participant)
        ? json_decode(
          (string) ($source_participant['entity_ref'] ?? '{}'),
          TRUE
        )
        : [];
      $source_entity = is_array($source_entity) ? $source_entity : [];
      $source_refs = array_values(array_unique(array_filter(array_map(
        'strval',
        [
          $source_actor_id,
          $source_participant['entity_id'] ?? '',
          $source_entity['character_id'] ?? '',
          $source_entity['instance_id'] ?? '',
          $source_entity['entity_id'] ?? '',
        ]
      ))));
      $metadata = is_array($target_entity['state']['metadata'] ?? NULL)
        ? $target_entity['state']['metadata']
        : [];
      $bond = is_array($metadata['bond_contract'] ?? NULL)
        ? $metadata['bond_contract']
        : [];
      $owner_refs = array_values(array_unique(array_filter(array_map(
        'strval',
        [
          $target_entity['owner_character_id'] ?? '',
          $target_entity['owner_id'] ?? '',
          $metadata['owner_character_id'] ?? '',
          $metadata['owner_id'] ?? '',
          $bond['owner_character_id'] ?? '',
          $bond['owner_id'] ?? '',
        ]
      ))));
      $temporary_control = !empty(
        $metadata['temporary_control']
      ) || !empty(
        $target_entity['temporary_control']
      );
      if ($ownership === 'permanently_controlled_by_source'
        && $temporary_control) {
        $control_effect_id = trim((string) (
          $metadata['temporary_control_effect_id']
          ?? $target_entity['temporary_control_effect_id']
          ?? ''
        ));
        if ($control_effect_id !== ''
          && $this->combatEffectModifier !== NULL) {
          $this->combatEffectModifier->expireTargetEffects(
            'participant',
            $this->participantEntityRef($target),
            [$control_effect_id]
          );
        }
        throw new \InvalidArgumentException(
          "Spell '{$spell['id']}' cannot sacrifice a temporarily controlled creature."
        );
      }
      $permanent_control = !empty(
        $metadata['permanent_controlled_by_source']
      ) || !empty(
        $target_entity['permanent_controlled_by_source']
      );
      if (array_intersect($source_refs, $owner_refs) === []
        || ($ownership === 'permanently_controlled_by_source'
          && !$permanent_control
          && !is_array(
            $metadata['summon_contract'] ?? NULL
          ))) {
        throw new \InvalidArgumentException(sprintf(
          "Spell '%s' requires a target permanently controlled by the source actor.",
          (string) ($spell['id'] ?? '')
        ));
      }
    }
  }

  public function assertPrimaryTargetPreconditions(
    int $encounter_id,
    string $source_actor_id,
    string $target_actor_id,
    array $spell
  ): void {
    $encounter = $this->encounterState->getState($encounter_id);
    $source = $this->findParticipant($encounter, $source_actor_id);
    $target = $this->findParticipant($encounter, $target_actor_id);
    if (!is_array($source) || !is_array($target)) {
      throw new \InvalidArgumentException(
        "Spell '{$spell['id']}' requires source and target participants."
      );
    }
    $this->assertTargetPreconditions(
      $target,
      $spell,
      $encounter_id,
      $source_actor_id,
      $source
    );
  }

  private function sourceMutationParticipant(
    string $source_actor_id,
    ?array $source,
    array &$targets,
    array $spell,
    int $cast_rank
  ): ?array {
    $needs_source = FALSE;
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (is_array($mutation)
        && $this->mutationAppliesAtRank($mutation, $cast_rank)
        && !empty(
          is_array($mutation['application_policy'] ?? NULL)
            ? ($mutation['application_policy']['apply_to_source'] ?? FALSE)
            : FALSE
        )) {
        $needs_source = TRUE;
        break;
      }
    }
    if (!$needs_source) {
      return NULL;
    }
    if (!is_array($source)) {
      throw new \RuntimeException(
        "Spell '{$spell['id']}' requires its source participant."
      );
    }
    foreach ($targets as &$target) {
      if (!is_array($target['_effect_target'] ?? NULL)
        && strtolower($this->participantEntityRef($target))
          === strtolower($source_actor_id)) {
        $target['_source_mutation_target'] = TRUE;
        return NULL;
      }
    }
    unset($target);
    $source['_source_mutation_target'] = TRUE;
    return $source;
  }

  /**
   * Queue deferred GM work after state application completes.
   *
   * @return array<int,array{target:array<string,mixed>,mutation:array<string,mixed>}>
   */
  private function extractGmAdjudications(array $resolution): array {
    $queued = [];
    foreach ((array) ($resolution['target_results'] ?? []) as $index => $target_result) {
      $target = (array) (
        $resolution['effect_batch']['targets'][$index]['target'] ?? []
      );
      if (is_array(
        $resolution['adjudication_targets'][$index] ?? NULL
      )) {
        $target = array_replace(
          $target,
          $resolution['adjudication_targets'][$index]
        );
      }
      foreach ((array) ($target_result['mutations'] ?? []) as $mutation) {
        if (is_array($mutation)
          && strtolower((string) ($mutation['kind'] ?? ''))
            === 'gm_adjudication') {
          $queued[] = [
            'target' => $target,
            'mutation' => $mutation,
          ];
        }
      }
    }
    return $queued;
  }

  protected function targetsSelf(array $spell): bool {
    if (str_contains(strtolower((string) ($spell['targets'] ?? '')), 'self')
      || strtolower(trim((string) ($spell['range'] ?? ''))) === 'self') {
      return TRUE;
    }
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (is_array($mutation)
        && in_array(
          strtolower((string) ($mutation['kind'] ?? '')),
          ['transient_item_spawn', 'summon_creature_spawn'],
          TRUE
        )
        && empty(
          is_array($mutation['value_payload'] ?? NULL)
            ? $mutation['value_payload']['grant_to_target']
            : FALSE
        )) {
        return TRUE;
      }
    }
    return FALSE;
  }

  protected function isUndead(array $participant): bool {
    return $this->targetHasTrait($participant, 'undead');
  }

  private function targetHasTrait(array $participant, string $trait): bool {
    $entity = !empty($participant['entity_ref']) ? json_decode((string) $participant['entity_ref'], TRUE) : [];
    $traits = is_array($entity['traits'] ?? NULL) ? $entity['traits'] : [];
    return in_array(strtolower($trait), array_map(static fn($value): string => strtolower((string) $value), $traits), TRUE);
  }

  /**
   * @return string[]
   */
  private function entityAncestries(array $entity): array {
    $ancestries = array_filter([
      $entity['ancestry'] ?? NULL,
      $entity['species'] ?? NULL,
      $entity['state']['metadata']['ancestry'] ?? NULL,
      $entity['state']['character_data']['ancestry'] ?? NULL,
      $entity['state']['character_data']['species'] ?? NULL,
    ], static fn(mixed $value): bool => is_scalar($value));
    return array_values(array_unique(array_filter(array_map(
      static fn(mixed $ancestry): string => strtolower(trim(
        (string) $ancestry
      )),
      $ancestries
    ))));
  }

  private function targetHasTraitOrCondition(
    array $participant,
    string $trait,
    int $encounter_id
  ): bool {
    if ($this->targetHasTrait($participant, $trait)) {
      return TRUE;
    }
    $participant_id = (int) ($participant['id'] ?? 0);
    return $participant_id > 0
      && $this->conditionManager->hasCondition(
        $participant_id,
        strtolower(trim($trait)),
        $encounter_id
      );
  }

  private function assertExecutableMechanics(
    string $spell_id,
    array $spell
  ): void {
    foreach ((array) ($spell['damage'] ?? []) as $damage) {
      if (!is_array($damage)) {
        continue;
      }
      $formula = strtolower(trim((string) ($damage['formula'] ?? '')));
      $type = strtolower(trim((string) ($damage['type'] ?? '')));
      if ($formula !== ''
        && $formula !== 'none'
        && $type !== ''
        && $type !== 'none') {
        return;
      }
    }
    $healing = $spell['healing'] ?? NULL;
    $healing_formula = is_array($healing)
      ? (string) ($healing['formula'] ?? '')
      : (string) $healing;
    if (strtolower(trim($healing_formula)) !== ''
      && strtolower(trim($healing_formula)) !== 'none') {
      return;
    }
    foreach ((array) ($spell['conditions_caused'] ?? []) as $condition) {
      $condition = strtolower(trim((string) $condition));
      if ($condition !== '' && $condition !== 'none') {
        return;
      }
    }
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (is_array($mutation)) {
        return;
      }
    }
    throw new \InvalidArgumentException(sprintf(
      "Spell '%s' has no executable mechanics contract.",
      $spell_id
    ));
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
