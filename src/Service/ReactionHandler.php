<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

use Drupal\Core\Database\Connection;

/**
 * Reaction Handler service - Handle reaction triggers and execution.
 *
 * PF2e reactions: Each participant gets ONE reaction per round (refreshed at
 * the start of their turn). Reactions fire in response to specific triggers.
 *
 * Implemented reactions:
 * - Reactive Strike: Triggered by manipulate, move, and ranged attack actions
 *   within reach. Fighter class feature; some monsters have it.
 * - Shield Block: Triggered by taking physical damage while shield is raised.
 *   Reduces damage by shield hardness; excess damages the shield.
 *
 * @see /docs/dungeoncrawler/issues/combat-engine-service.md (ReactionHandler)
 */
class ReactionHandler {

  /**
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\CombatCalculator
   */
  protected $calculator;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\HPManager
   */
  protected $hpManager;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\CombatEncounterStore
   */
  protected $store;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\NumberGenerationService
   */
  protected $numberGeneration;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\ConditionManager
   */
  protected $conditionManager;
  protected ?AttackModifierResolverService $attackModifierResolver;
  protected ChampionRuntimeService $championRuntime;
  protected ?EffectApplicationService $effectApplication;
  protected ?CombatEffectModifierService $combatEffectModifier;
  protected ?EffectLifecycleService $effectLifecycle;
  protected ?SpellCatalogService $spellCatalog;

  /**
   * Action traits that trigger Reactive Strike directly.
   */
  const REACTIVE_STRIKE_TRIGGERS = ['manipulate', 'move'];

  /**
   * Damage types that Shield Block can reduce.
   */
  const SHIELD_BLOCK_TYPES = ['slashing', 'piercing', 'bludgeoning', 'physical'];

  public function __construct(
    Connection $database,
    CombatCalculator $calculator,
    HPManager $hp_manager,
    CombatEncounterStore $store,
    NumberGenerationService $number_generation,
    ConditionManager $condition_manager,
    ?AttackModifierResolverService $attack_modifier_resolver = NULL,
    ?ChampionRuntimeService $champion_runtime = NULL,
    ?EffectApplicationService $effect_application = NULL,
    ?CombatEffectModifierService $combat_effect_modifier = NULL,
    ?EffectLifecycleService $effect_lifecycle = NULL,
    ?SpellCatalogService $spell_catalog = NULL
  ) {
    $this->database = $database;
    $this->calculator = $calculator;
    $this->hpManager = $hp_manager;
    $this->store = $store;
    $this->numberGeneration = $number_generation;
    $this->conditionManager = $condition_manager;
    $this->attackModifierResolver = $attack_modifier_resolver;
    $this->championRuntime = $champion_runtime ?? new ChampionRuntimeService();
    $this->effectApplication = $effect_application;
    $this->combatEffectModifier = $combat_effect_modifier;
    $this->effectLifecycle = $effect_lifecycle;
    $this->spellCatalog = $spell_catalog;
  }

  // -----------------------------------------------------------------------
  // Reaction checking.
  // -----------------------------------------------------------------------

  /**
   * Check for reactions triggered by an action.
   *
   * Scans all participants (except the actor) for available reactions
   * matching the trigger action's traits.
   *
   * @param int $encounter_id
   *   Encounter ID.
   * @param array $action
   *   Action being performed: ['type' => string, 'traits' => string[],
   *   'target_id' => int|null].
   * @param int $actor_id
   *   Participant performing the action.
   *
   * @return array
   *   List of available reactions: [['participant_id', 'reaction_type',
   *   'trigger_match'], ...]
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#checkforreactions
   */
  public function checkForReactions($encounter_id, $action, $actor_id) {
    $encounter = $this->store->loadEncounter((int) $encounter_id);
    if (!$encounter) {
      return [];
    }

    $action_traits = array_map('strtolower', (array) ($action['traits'] ?? []));
    $action_type = strtolower($action['type'] ?? '');
    $triggering_participant = $this->findParticipantInEncounter(
      $encounter,
      (int) $actor_id
    );
    $triggering_ref = is_array($triggering_participant)
      ? $this->decodeEntityRef($triggering_participant)
      : [];
    $mobility_suppresses = $action_type === 'move'
      && !empty(
        $triggering_ref['features']['featEffects']['feat_overrides']['mobility']
      )
      && (int) ($action['distance_ft'] ?? 0) <= max(
        0,
        (int) floor((int) (
          $triggering_participant['speed']
          ?? $triggering_ref['speed']
          ?? 25
        ) / 2)
      );

    // Infer traits from action type if not explicitly provided.
    if (empty($action_traits)) {
      $action_traits = $this->inferTraitsFromAction($action_type);
    }

    $available = [];

    foreach ($encounter['participants'] as $participant) {
      $pid = (int) $participant['id'];
      if ($mobility_suppresses) {
        continue;
      }

      if (!empty($participant['is_defeated'])) {
        continue;
      }

      $participant_entity_ref = $this->decodeEntityRef($participant);
      $has_restricted_champion_reaction = !empty(
        $participant_entity_ref['features']['featEffects']['feat_overrides']['divine-reflexes']
      );
      // Check if an ordinary or feat-restricted reaction is available.
      if (empty($participant['reaction_available'])
        && !$has_restricted_champion_reaction) {
        continue;
      }

      $entity_ref = $participant_entity_ref;
      foreach ($this->availableReactionSpells(
        $entity_ref,
        $participant,
        $triggering_participant,
        $action_type,
        $action,
        $encounter
      ) as $reaction_spell) {
        $available[] = $reaction_spell;
      }
      $spell_save_target = $this->findActionTargetParticipant(
        $encounter,
        $action
      );
      if (!empty($participant['reaction_available'])
        && in_array($action_type, ['spell_save', 'saving_throw'], TRUE)
        && array_intersect(
          $action_traits,
          ['auditory', 'visual']
        ) !== []
        && is_array($spell_save_target)
        && $this->participantKnowsFocusSpell(
          $entity_ref,
          'counter_performance'
        )
        && (
          (string) ($participant['team'] ?? '')
            === (string) ($spell_save_target['team'] ?? '')
          || (int) $pid === (int) ($spell_save_target['id'] ?? 0)
        )
        && $this->participantsWithinHexFeet(
          $participant,
          $spell_save_target,
          60
        )) {
        $available[] = [
          'participant_id' => $pid,
          'participant_entity_id' => (string) (
            $participant['entity_id']
            ?? $participant['entity_ref']
            ?? $pid
          ),
          'participant_name' => $participant['name'] ?? 'Unknown',
          'reaction_type' => 'counter_performance',
          'trigger_match' => [
            'ally_saving_throw_against_auditory_or_visual_effect',
            ],
          'save_type' => strtolower((string) (
            $action['save_type'] ?? ''
          )),
        ];
      }
      if (!empty($participant['reaction_available'])
        && $pid === (int) $actor_id
        && in_array($action_type, ['cast_spell', 'spell'], TRUE)
        && array_intersect(
          $action_traits,
          ['darkness', 'shadow']
        ) !== []
        && $this->participantKnowsFocusSpell($entity_ref, 'dim_the_light')) {
        $available[] = [
          'participant_id' => $pid,
          'participant_entity_id' => (string) (
            $participant['entity_id']
            ?? $participant['entity_ref']
            ?? $pid
          ),
          'participant_name' => $participant['name'] ?? 'Unknown',
          'reaction_type' => 'dim_the_light',
          'trigger_match' => ['darkness_or_shadow_spell'],
        ];
      }
      if (!empty($participant['reaction_available'])
        && in_array($action_type, ['attack', 'strike'], TRUE)
        && $this->participantKnowsFocusSpell(
          $entity_ref,
          'genies_veil'
        )) {
        $attacked = $this->findActionTargetParticipant(
          $encounter,
          $action
        );
        if (is_array($attacked)
          && $this->participantsWithinHexFeet(
            $participant,
            $attacked,
            30
          )) {
          $available[] = [
            'participant_id' => $pid,
            'participant_entity_id' => (string) (
              $participant['entity_id']
              ?? $participant['entity_ref']
              ?? $pid
            ),
            'participant_name' => $participant['name'] ?? 'Unknown',
            'reaction_type' => 'genies_veil',
            'trigger_match' => ['willing_creature_attacked'],
          ];
        }
      }
      if (!empty($participant['reaction_available'])
        && $action_type === 'damage'
        && $this->participantKnowsFocusSpell(
          $entity_ref,
          'phase_familiar'
        )) {
        $damaged = $this->findActionTargetParticipant(
          $encounter,
          $action
        );
        if (is_array($damaged)
          && $this->participantOwnedByActor(
            $damaged,
            $participant
          )
          && $this->participantsWithinHexFeet(
            $participant,
            $damaged,
            60
          )) {
          $available[] = [
            'participant_id' => $pid,
            'participant_entity_id' => (string) (
              $participant['entity_id']
              ?? $participant['entity_ref']
              ?? $pid
            ),
            'participant_name' => $participant['name'] ?? 'Unknown',
            'reaction_type' => 'phase_familiar',
            'trigger_match' => ['familiar_damage'],
          ];
        }
      }
      if (!empty($participant['reaction_available'])
        && $pid === (int) $actor_id
        && $action_type === 'recall_knowledge'
        && $this->participantKnowsFocusSpell(
          $entity_ref,
          'hunters_luck'
        )) {
        $available[] = [
          'participant_id' => $pid,
          'participant_entity_id' => (string) (
            $participant['entity_id']
            ?? $participant['entity_ref']
            ?? $pid
          ),
          'participant_name' => $participant['name'] ?? 'Unknown',
          'reaction_type' => 'hunters_luck',
          'trigger_match' => ['recall_knowledge'],
        ];
      }
      if (!empty($participant['reaction_available'])
        && $action_type === 'damage'
        && $this->participantKnowsFocusSpell(
          $entity_ref,
          'blood_vendetta'
        )) {
        $damaged = $this->findActionTargetParticipant(
          $encounter,
          $action
        );
        $damage_types = array_map(
          'strtolower',
          array_map('strval', (array) (
            $action['damage_types'] ?? (
              isset($action['damage_type'])
                ? [$action['damage_type']]
                : []
            )
          ))
        );
        if (is_array($damaged)
          && is_array($triggering_participant)
          && (int) ($damaged['id'] ?? 0) === $pid
          && array_intersect(
            $damage_types,
            ['piercing', 'slashing', 'bleed']
          ) !== []
          && $this->participantsWithinHexFeet(
            $participant,
            $triggering_participant,
            30
          )) {
          $available[] = [
            'participant_id' => $pid,
            'participant_entity_id' => (string) (
              $participant['entity_id']
              ?? $participant['entity_ref']
              ?? $pid
            ),
            'participant_name' => $participant['name'] ?? 'Unknown',
            'reaction_type' => 'blood_vendetta',
            'trigger_match' => array_values(array_intersect(
              $damage_types,
              ['piercing', 'slashing', 'bleed']
            )),
          ];
        }
      }
      if ($pid !== (int) $actor_id
        && (int) ($action['target_id'] ?? 0) === $pid
        && !empty($entity_ref['rage_state']['come_and_get_me'])
        && in_array(strtolower((string) ($action['degree'] ?? $action['outcome'] ?? '')),
          ['success', 'critical_success'], TRUE)) {
        $entity_ref['rage_state']['come_and_get_me_attackers'][(string) $actor_id] = [
          'recorded_round' => (int) ($encounter['current_round'] ?? $encounter['round'] ?? 0),
          'expires_round' => (int) (
            $encounter['current_round'] ?? $encounter['round'] ?? 0
          ) + 1,
          'expires_phase' => 'end_of_reactor_next_turn',
        ];
        $this->store->updateParticipant(
          $pid,
          ['entity_ref' => json_encode($entity_ref, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
        );
      }

      // Check Reactive Strike.
      if (!empty($participant['reaction_available'])
        && $pid !== (int) $actor_id
        && $this->hasReactiveStrike($participant)) {
        $trigger_match = $this->resolveReactiveStrikeTriggers($action, $action_traits);
        if (!empty($trigger_match)) {
          // Check reach: actor must be within melee reach.
          if ($this->isInReach($participant, $actor_id, $encounter)) {
            $available[] = [
              'participant_id' => $pid,
              'participant_entity_id' => (string) ($participant['entity_id'] ?? $participant['entity_ref'] ?? $pid),
              'participant_name' => $participant['name'] ?? 'Unknown',
              'reaction_type' => 'reactive_strike',
              'trigger_match' => array_values($trigger_match),
            ];
          }
        }
      }

      if (!empty($participant['reaction_available'])
        && $pid !== (int) $actor_id
        && (int) ($action['target_id'] ?? 0) === $pid
        && strtolower((string) (
          $entity_ref['basicInfo']['class'] ?? $entity_ref['class'] ?? ''
        )) === 'swashbuckler'
        && in_array($action_type, ['attack', 'strike'], TRUE)
        && (new SwashbucklerRuntimeService())->canUseOpportuneRiposte(
          $entity_ref,
          (string) ($action['degree'] ?? $action['outcome'] ?? ''),
          $this->isInReach($participant, $actor_id, $encounter)
        )) {
        $available[] = [
          'participant_id' => $pid,
          'participant_entity_id' => (string) (
            $participant['entity_id'] ?? $participant['entity_ref'] ?? $pid
          ),
          'participant_name' => $participant['name'] ?? 'Unknown',
          'reaction_type' => 'opportune_riposte',
          'trigger_match' => ['critical_failure'],
          'choices' => ['strike', 'disarm'],
        ];
      }

      foreach ($this->resolveFeatReactionActions($participant) as $reaction) {
        if (empty($participant['reaction_available'])
          && ($reaction['id'] ?? '') !== 'champions-reaction') {
          continue;
        }
        if (!$this->featReactionTriggerMatches(
          $reaction,
          $action,
          $participant,
          (int) $actor_id,
          $encounter
        )) {
          continue;
        }
        $available[] = [
          'participant_id' => $pid,
          'participant_entity_id' => (string) ($participant['entity_id'] ?? $participant['entity_ref'] ?? $pid),
          'participant_name' => $participant['name'] ?? 'Unknown',
          'reaction_type' => (string) $reaction['id'],
          'trigger_match' => [(string) ($reaction['trigger'] ?? '')],
          'feat_action' => $reaction,
        ];
      }
      if ($this->combatEffectModifier !== NULL) {
        $participant_ref = (string) (
          $participant['entity_id'] ?? $participant['entity_ref'] ?? $pid
        );
        foreach ($this->combatEffectModifier->activeTargetPayloads(
          $participant_ref,
          'protect_companion_reaction'
        ) as $payload) {
          $protected_target = trim((string) (
            $payload['protected_target_ref'] ?? ''
          ));
          if ($action_type !== 'strike'
            || $protected_target === ''
            || (string) (
              $action['target_entity_id'] ?? $action['target_id'] ?? ''
            ) !== $protected_target) {
            continue;
          }
          $available[] = [
            'participant_id' => $pid,
            'participant_entity_id' => $participant_ref,
            'participant_name' => $participant['name'] ?? 'Unknown',
            'reaction_type' => 'life_block',
            'trigger_match' => [
              'protected_companion_would_take_damage',
            ],
            'active_payload' => $payload,
          ];
        }
      }
    }

    return $available;
  }

  /**
   * Check for Shield Block reactions triggered by incoming damage.
   *
   * @param int $encounter_id
   * @param int $target_id
   *   Participant taking damage.
   * @param int $damage
   *   Incoming damage amount.
   * @param string $damage_type
   *   Damage type.
   *
   * @return array|null
   *   Shield Block reaction opportunity, or NULL if not available.
   */
  public function checkForShieldBlock($encounter_id, $target_id, $damage, $damage_type) {
    $target = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', (int) $target_id)
      ->condition('encounter_id', (int) $encounter_id)
      ->execute()
      ->fetchAssoc();

    $entity_ref = is_array($target) ? $this->decodeEntityRef($target) : [];
    $quick_shield = !empty(
      $entity_ref['features']['featEffects']['feat_overrides']['quick-shield-block']
    );
    if (!$target || (empty($target['reaction_available']) && !$quick_shield)) {
      return NULL;
    }

    if (!$this->hasShieldRaised($target)) {
      return NULL;
    }

    // Shield Block works on physical damage types.
    $type = strtolower((string) $damage_type);
    if (!in_array($type, self::SHIELD_BLOCK_TYPES, TRUE)) {
      return NULL;
    }

    return [
      'participant_id' => (int) $target['id'],
      'participant_name' => $target['name'] ?? 'Unknown',
      'reaction_type' => 'shield_block',
      'incoming_damage' => (int) $damage,
      'damage_type' => $type,
    ];
  }

  /**
   * Resolve Protect Companion's Life Block reaction after strike damage.
   */
  protected function processLifeBlock(
    int $participant_id,
    array $trigger_action,
    int $encounter_id
  ): array {
    if ($this->combatEffectModifier === NULL
      || $this->effectLifecycle === NULL) {
      throw new \RuntimeException(
        'Life Block requires shared effect and reaction lifecycle services.'
      );
    }
    $caster = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();
    if (!is_array($caster)) {
      throw new \RuntimeException(
        'Life Block caster participant is unavailable.'
      );
    }
    $caster_ref = trim((string) (
      $caster['entity_id'] ?? $caster['entity_ref'] ?? $participant_id
    ));
    $payloads = $this->combatEffectModifier->activeTargetPayloads(
      $caster_ref,
      'protect_companion_reaction'
    );
    if (count($payloads) !== 1) {
      throw new \RuntimeException(
        "Life Block requires exactly one active Protect Companion effect for '{$caster_ref}'."
      );
    }
    $payload = $payloads[0];
    $protected_target_ref = trim((string) (
      $payload['protected_target_ref'] ?? ''
    ));
    $trigger_target_ref = trim((string) (
      $trigger_action['target_entity_id']
      ?? $trigger_action['target_id']
      ?? ''
    ));
    if ($protected_target_ref === ''
      || $trigger_target_ref !== $protected_target_ref) {
      throw new \RuntimeException(
        'Life Block trigger does not target the protected companion.'
      );
    }
    $protected = $this->findParticipantInEncounter(
      $this->store->loadEncounter($encounter_id) ?: [],
      $trigger_action['target_id'] ?? $trigger_target_ref
    );
    if (!is_array($protected)) {
      throw new \RuntimeException(
        'Life Block protected companion is unavailable.'
      );
    }
    $incoming_damage = max(
      0,
      (int) ($trigger_action['damage'] ?? 0)
    );
    $reduction = min(
      $incoming_damage,
      max(0, (int) ($payload['damage_reduction'] ?? 10))
    );
    $caster_damage = max(
      0,
      (int) ($payload['caster_hp_loss'] ?? 5)
    );
    $target_heal = $this->applyReactionHealingBatch(
      $participant_id,
      (int) ($protected['id'] ?? 0),
      $encounter_id,
      $reduction,
      'protect_companion:life_block'
    );
    $caster_damage_result = $this->applyReactionMutationBatch(
      (int) ($protected['id'] ?? 0),
      $participant_id,
      $encounter_id,
      [[
        'kind' => 'damage',
        'delivery' => 'reaction',
        'components' => [[
          'amount' => $caster_damage,
          'damage_type' => 'force',
        ]],
      ]],
      'protect_companion:life_block'
    );
    $consumed = $this->effectLifecycle->consumeTargetEffect(
      (int) ($payload['instance_id'] ?? 0)
    );
    $ended_effects = $this->combatEffectModifier->expireTargetEffects(
      'participant',
      $protected_target_ref,
      array_map(
        'strval',
        (array) ($payload['end_definitions'] ?? [])
      )
    );
    $immunity = $this->effectLifecycle->grantTargetEffect(
      [
        'scope' => 'participant',
        'id' => $caster_ref,
        'entity_ref' => $caster_ref,
        'participant_id' => $participant_id,
      ],
      [
        'scope' => 'participant',
        'id' => $caster_ref,
        'entity_ref' => $caster_ref,
      ],
      [
        'kind' => 'modifier_effect',
        'definition_id' =>
          'spell-protect-companion-immunity',
        'duration' => [
          'type' => 'fixed_seconds',
          'seconds' => 600,
        ],
        'value_payload' => [
          'kind' => 'temporary_immunity',
          'spell_id' => 'protect_companion',
        ],
      ],
      [
        'encounter_id' => $encounter_id,
        'campaign_id' => NULL,
        'action_id' =>
          'spell:protect_companion:immunity',
        'source' => [
          'scope' => 'participant',
          'id' => $caster_ref,
          'entity_ref' => $caster_ref,
        ],
      ]
    );
    return [
      'type' => 'life_block',
      'protected_target_ref' => $protected_target_ref,
      'incoming_damage' => $incoming_damage,
      'damage_reduction' => $reduction,
      'caster_hp_loss' => $caster_damage,
      'protected_healing' => $target_heal,
      'caster_damage' => $caster_damage_result,
      'spell_ended' => $consumed,
      'ended_effects' => $ended_effects,
      'temporary_immunity' => $immunity,
    ];
  }

  // -----------------------------------------------------------------------
  // Reaction execution.
  // -----------------------------------------------------------------------

  /**
   * Execute a reaction.
   *
   * @param int $participant_id
   *   Participant using their reaction.
   * @param string $reaction_type
   *   Canonical reaction identifier.
   * @param array $trigger_action
   *   The action/event that triggered this reaction.
   * @param int $encounter_id
   *
   * @return array
   *   Reaction result with relevant details.
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#executereaction
   */
  public function executeReaction($participant_id, $reaction_type, $trigger_action, $encounter_id) {
    $reaction_type = strtolower(str_replace('-', '_', trim((string) $reaction_type)));
    if ($this->combatEffectModifier !== NULL) {
      $reaction_encounter = $this->store->loadEncounter((int) $encounter_id);
      $reactor = is_array($reaction_encounter)
        ? $this->findParticipantInEncounter(
          $reaction_encounter,
          (int) $participant_id
        )
        : NULL;
      $reactor_ref = is_array($reactor)
        ? (string) (
          $reactor['entity_id']
          ?? $reactor['entity_ref']
          ?? $participant_id
        )
        : (string) $participant_id;
      $trigger_action['reaction_check_modifier'] = (int) (
        $this->combatEffectModifier->resolve(
          $reactor_ref,
          'reaction',
          ['encounter_id' => (int) $encounter_id]
        )['value'] ?? 0
      );
    }
    // Mark reaction as used.
    $this->store->updateParticipant((int) $participant_id, [
      'reaction_available' => 0,
    ]);

    // Log the reaction.
    $this->store->logAction([
      'encounter_id' => (int) $encounter_id,
      'participant_id' => (int) $participant_id,
      'action_type' => $reaction_type,
      'target_id' => $trigger_action['actor_id'] ?? $trigger_action['target_id'] ?? NULL,
      'payload' => json_encode($trigger_action),
      'result' => NULL,
    ]);

    if ($this->spellCatalog !== NULL) {
      $reaction_spell = $this->spellCatalog->getSpell((string) $reaction_type);
      $reaction_contract = is_array(
        $reaction_spell['reaction'] ?? NULL
      ) ? $reaction_spell['reaction'] : [];
      if ($reaction_contract !== []) {
        $reaction_encounter = $this->store->loadEncounter(
          (int) $encounter_id
        );
        $reaction_participant = is_array($reaction_encounter)
          ? $this->findParticipantInEncounter(
            $reaction_encounter,
            (int) $participant_id
          )
          : NULL;
        $target_ref = (string) (
          $trigger_action['target_entity_id']
          ?? $trigger_action['target_id']
          ?? $trigger_action['actor_entity_id']
          ?? $trigger_action['actor_id']
          ?? ''
        );
        $post_reaction_effects = [[
          'effect' => 'cast_reaction_spell',
          'spell_id' => (string) (
            $reaction_spell['id'] ?? $reaction_type
          ),
          'target_entity_ref' => $target_ref,
          'reaction_parameters' => is_array(
            $trigger_action['reaction_parameters'] ?? NULL
          ) ? $trigger_action['reaction_parameters'] : [],
          'spell_parameters' => array_filter([
            'range_ft' => is_numeric(
              $reaction_contract['range_ft'] ?? NULL
            ) ? (int) $reaction_contract['range_ft'] : NULL,
            'cast_at_level' => is_numeric(
              $trigger_action['reaction_parameters']['cast_at_level'] ?? NULL
            ) ? (int) $trigger_action['reaction_parameters']['cast_at_level']
              : NULL,
          ], static fn(mixed $value): bool => $value !== NULL),
        ]];
        if (is_array(
          $reaction_contract['damage_redirect'] ?? NULL
        )) {
          $redirect = $reaction_contract['damage_redirect'];
          $post_reaction_effects[] = [
            'effect' => 'damage_redirect',
            'target_entity_ref' => $target_ref,
            'redirect_to_entity_ref' => (string) (
              $reaction_participant['entity_id']
              ?? $reaction_participant['entity_ref']
              ?? $participant_id
            ),
            'amount' => (int) ($redirect['base_amount'] ?? 0),
            'per_rank_amount' => (int) (
              $redirect['per_rank_amount'] ?? 0
            ),
            'bypass_resistance' => !empty(
              $redirect['bypass_resistance']
            ),
            'damage' => (int) ($trigger_action['damage'] ?? 0),
            'damage_type' => (string) (
              $trigger_action['damage_type'] ?? ''
            ),
            'spell_id' => (string) (
              $reaction_spell['id'] ?? $reaction_type
            ),
          ];
        }
        if (is_array(
          $reaction_contract['pending_fortune'] ?? NULL
        )) {
          $fortune = $reaction_contract['pending_fortune'];
          $post_reaction_effects[] = [
            'effect' => 'pending_roll_fortune',
            'actor_entity_ref' => (string) (
              $trigger_action['actor_entity_id']
              ?? $reaction_participant['entity_id']
              ?? $participant_id
            ),
            'check_kind' => !empty(
              $fortune['check_kind_from_trigger']
            ) ? strtolower((string) (
              $trigger_action['type'] ?? ''
            )) : strtolower((string) (
              $fortune['check_kind'] ?? 'check'
            )),
          ];
        }
        return [
          'type' => (string) $reaction_type,
          'spell_id' => (string) ($reaction_spell['id'] ?? $reaction_type),
          'post_reaction_effects' => $post_reaction_effects,
        ];
      }
    }

    switch ($reaction_type) {
      case 'dim_the_light':
        return [
          'type' => 'dim_the_light',
          'post_reaction_effects' => [[
            'effect' => 'hide',
            'source_entity_ref' => (string) (
              $trigger_action['actor_entity_id']
              ?? $trigger_action['actor_id']
              ?? ''
            ),
            'ignore_cover_concealment' => TRUE,
            'expires_end_of_turn' => TRUE,
          ]],
        ];
      case 'genies_veil':
        return [
          'type' => 'genies_veil',
          'post_reaction_effects' => [[
            'effect' => 'condition_apply',
            'condition' => 'concealed',
            'source_entity_ref' => (string) (
              $trigger_action['actor_entity_id']
              ?? $trigger_action['actor_id']
              ?? ''
            ),
            'target_entity_ref' => (string) (
              $trigger_action['target_entity_id']
              ?? $trigger_action['target_id']
              ?? ''
            ),
            'value' => 0,
            'duration' => 'end_of_current_turn',
          ]],
        ];
      case 'phase_familiar':
        return [
          'type' => 'phase_familiar',
          'post_reaction_effects' => [[
            'effect' => 'damage_reduction',
            'target_entity_ref' => (string) (
              $trigger_action['target_entity_id']
              ?? $trigger_action['target_id']
              ?? ''
            ),
            'amount' => 5,
            'precision_immune' => TRUE,
            'damage' => (int) ($trigger_action['damage'] ?? 0),
          ]],
        ];
      case 'blood_vendetta':
        return [
          'type' => 'blood_vendetta',
          'post_reaction_effects' => [[
            'effect' => 'cast_reaction_spell',
            'spell_id' => 'blood_vendetta',
            'target_entity_ref' => (string) (
              $trigger_action['actor_entity_id']
              ?? $trigger_action['actor_id']
              ?? ''
            ),
          ]],
        ];
      case 'hunters_luck':
        return [
          'type' => 'hunters_luck',
          'post_reaction_effects' => [[
            'effect' => 'pending_roll_fortune',
            'actor_entity_ref' => (string) (
              $trigger_action['actor_entity_id']
              ?? $trigger_action['actor_id']
              ?? ''
            ),
            'check_kind' => 'recall_knowledge',
          ]],
        ];
      case 'counter_performance':
        return $this->processCounterPerformance(
          (int) $participant_id,
          $trigger_action,
          (int) $encounter_id
        );
      case 'opportune_riposte':
        if (strtolower((string) (
          $trigger_action['choice'] ?? 'strike'
        )) === 'disarm') {
          return $this->processOpportuneRiposteDisarm(
            (int) $participant_id,
            (int) ($trigger_action['actor_id'] ?? 0),
            (int) $encounter_id
          );
        }
        return $this->processAttackOfOpportunity(
          (int) $participant_id,
          $trigger_action,
          (int) ($trigger_action['actor_id'] ?? 0),
          (int) $encounter_id
        );
      case 'reactive_strike':
        return $this->processAttackOfOpportunity(
          (int) $participant_id,
          $trigger_action,
          (int) ($trigger_action['actor_id'] ?? 0),
          (int) $encounter_id,
          'reactive_strike'
        );
      case 'attack_of_opportunity':
        return $this->processAttackOfOpportunity(
          (int) $participant_id,
          $trigger_action,
          (int) ($trigger_action['actor_id'] ?? 0),
          (int) $encounter_id,
          'attack_of_opportunity'
        );

      case 'shield_block':
        return $this->processShieldBlock(
          (int) $participant_id,
          (int) ($trigger_action['damage'] ?? 0),
          $trigger_action['damage_type'] ?? 'physical',
          (int) $encounter_id,
          is_numeric($trigger_action['target_id'] ?? NULL)
            ? (int) $trigger_action['target_id']
            : NULL
        );
      case 'life_block':
        return $this->processLifeBlock(
            (int) $participant_id,
            $trigger_action,
            (int) $encounter_id
        );

      default:
        $participant = $this->database->select('combat_participants', 'p')
          ->fields('p')
          ->condition('id', (int) $participant_id)
          ->condition('encounter_id', (int) $encounter_id)
          ->execute()
          ->fetchAssoc();
        if (is_array($participant)) {
          foreach ($this->resolveFeatReactionActions($participant) as $reaction) {
            if (strtolower(str_replace(
              '-',
              '_',
              trim((string) ($reaction['id'] ?? ''))
            )) !== $reaction_type) {
              continue;
            }
            if (($reaction['activity'] ?? '') === 'leap') {
              $entity_ref = $this->decodeEntityRef($participant);
              $entity_ref['active_defense_bonuses'] = is_array(
                $entity_ref['active_defense_bonuses'] ?? NULL
              ) ? $entity_ref['active_defense_bonuses'] : [];
              $entity_ref['active_defense_bonuses'][] = [
                'source' => $reaction_type,
                'bonus' => (int) ($reaction['ac_bonus'] ?? 2),
                'bonus_type' => 'circumstance',
                'created_round' => (int) (
                  $this->store->loadEncounter($encounter_id)['current_round']
                  ?? 0
                ),
              ];
              $this->store->updateParticipant(
                (int) $participant_id,
                ['entity_ref' => json_encode(
                  $entity_ref,
                  JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                )]
              );
              $this->applyReactionMutationBatch(
                (int) $participant_id,
                (int) $participant_id,
                (int) $encounter_id,
                [[
                  'kind' => 'condition_apply',
                  'condition' => 'prone',
                  'value' => 0,
                  'duration' => [
                    'type' => 'encounter',
                    'remaining' => NULL,
                  ],
                  'source' => ['action_id' => $reaction_type],
                ]],
                $reaction_type
              );
              return [
                'type' => $reaction_type,
                'active_defense_bonus' => (int) ($reaction['ac_bonus'] ?? 2),
                'self_condition' => 'prone',
              ];
            }
            if (($reaction['activity'] ?? '') === 'active_defense') {
              $entity_ref = $this->decodeEntityRef($participant);
              $entity_ref['active_defense_bonuses'] = is_array(
                $entity_ref['active_defense_bonuses'] ?? NULL
              ) ? $entity_ref['active_defense_bonuses'] : [];
              $entity_ref['active_defense_bonuses'][] = [
                'source' => (string) ($reaction['id'] ?? $reaction_type),
                'bonus' => (int) (
                  $reaction['defense_bonus'] ?? $reaction['ac_bonus'] ?? 0
                ),
                'bonus_type' => (string) (
                  $reaction['defense_bonus_type'] ?? 'circumstance'
                ),
                'created_round' => (int) (
                  $this->store->loadEncounter($encounter_id)['current_round']
                  ?? 0
                ),
              ];
              $this->store->updateParticipant(
                (int) $participant_id,
                ['entity_ref' => json_encode(
                  $entity_ref,
                  JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                )]
              );
              return [
                'type' => $reaction_type,
                'active_defense_bonus' => (int) (
                  $reaction['defense_bonus'] ?? $reaction['ac_bonus'] ?? 0
                ),
              ];
            }
            if (($reaction['activity'] ?? '') === 'demoralize') {
              $demoralize_target_id = (int) (
                $trigger_action['demoralize_target_id'] ?? 0
              );
              if ($demoralize_target_id <= 0) {
                return [
                  'type' => $reaction_type,
                  'error' => "You're Next requires a Demoralize target.",
                ];
              }
              $reactor_ref = $this->decodeEntityRef($participant);
              $intimidation = 0;
              foreach ((array) ($reactor_ref['skills'] ?? []) as $name => $entry) {
                if (strtolower((string) (
                  is_numeric($name) ? ($entry['name'] ?? '') : $name
                )) !== 'intimidation') {
                  continue;
                }
                $intimidation = is_array($entry)
                  ? (int) ($entry['modifier'] ?? 0)
                  : (int) $entry;
                break;
              }
              $intimidation += (int) (
                $reaction['check_bonus'] ?? 0
              );
              $intimidation += (int) (
                $trigger_action['reaction_check_modifier'] ?? 0
              );
              $roll = $this->numberGeneration->rollPathfinderDie(20);
              $degree = $this->calculator->calculateDegreeOfSuccess(
                $roll + $intimidation,
                (int) ($trigger_action['demoralize_dc'] ?? 15),
                $roll
              );
              if (in_array(
                $degree,
                ['success', 'critical_success'],
                TRUE
              )) {
                $this->applyReactionMutationBatch(
                  (int) $participant_id,
                  $demoralize_target_id,
                  (int) $encounter_id,
                  [[
                    'kind' => 'condition_apply',
                    'condition' => 'frightened',
                    'value' => $degree === 'critical_success' ? 2 : 1,
                    'duration' => [],
                    'source' => ['action_id' => $reaction_type],
                  ]],
                  $reaction_type
                );
              }
              return [
                'type' => $reaction_type,
                'target_id' => $demoralize_target_id,
                'roll' => $roll,
                'total' => $roll + $intimidation,
                'degree' => $degree,
                'demoralized' => in_array(
                  $degree,
                  ['success', 'critical_success'],
                  TRUE
                ),
              ];
            }
            if (($reaction['activity'] ?? '') === 'strike_or_disarm') {
              $result = $this->processAttackOfOpportunity(
                (int) $participant_id,
                $trigger_action,
                (int) ($trigger_action['actor_id'] ?? 0),
                (int) $encounter_id
              );
              $result['type'] = $reaction_type;
              $result['selected_followup'] = (string) ($trigger_action['followup'] ?? 'strike');
              if (in_array($result['degree'] ?? '', ['success', 'critical_success'], TRUE)
                && is_array($reaction['post_hit_forced_movement'] ?? NULL)) {
                $result['post_reaction_effects'][] = $reaction['post_hit_forced_movement'] + [
                  'source_entity_ref' => (string) (
                    $participant['entity_id']
                    ?? $participant['entity_ref']
                    ?? $participant_id
                  ),
                  'target_entity_ref' => (string) (
                    $trigger_action['actor_entity_id']
                    ?? $trigger_action['actor_id']
                    ?? ''
                  ),
                  'reaction_id' => $reaction_type,
                ];
              }
              return $result;
            }
            if (($reaction['activity'] ?? '') === 'melee_strike') {
              $cleave_target_id = $reaction_type === 'vengeful-strike'
                ? (int) ($trigger_action['actor_id'] ?? 0)
                : (int) (
                $trigger_action['cleave_target_id']
                ?? $trigger_action['target_id']
                ?? 0
                );
              $result = $this->processAttackOfOpportunity(
                (int) $participant_id,
                $trigger_action,
                $cleave_target_id,
                (int) $encounter_id
              );
              $result['type'] = $reaction_type;
              if ($reaction_type === 'vengeful-strike'
                && in_array($result['degree'] ?? '', ['success', 'critical_success'], TRUE)) {
                $entity_ref = $this->decodeEntityRef($participant);
                $constitution = (int) (
                  $entity_ref['abilities']['constitution']
                  ?? 10
                );
                $temporary_hp = max(0, (int) floor(($constitution - 10) / 2));
                if (($result['degree'] ?? '') === 'critical_success') {
                  $temporary_hp *= 2;
                }
                $result['temporary_hp'] = $this->hpManager->applyTemporaryHP(
                  (int) $participant_id,
                  $temporary_hp,
                  'come-and-get-me',
                  (int) $encounter_id
                );
                unset($entity_ref['rage_state']['come_and_get_me_attackers'][
                  (string) ($trigger_action['actor_id'] ?? 0)
                ]);
                $this->store->updateParticipant(
                  (int) $participant_id,
                  ['entity_ref' => json_encode(
                    $entity_ref,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                  )]
                );
              }
              if ($reaction_type === 'cleave'
                && !empty($reaction['cleave_can_chain_repeatedly'])) {
                $chain_results = [];
                $can_continue = in_array(
                  $result['degree'] ?? '',
                  ['success', 'critical_success'],
                  TRUE
                ) && !empty(
                  $result['damage_result']['is_defeated']
                );
                foreach ((array) ($trigger_action['cleave_chain_target_ids'] ?? []) as $chain_target_id) {
                  if (!$can_continue) {
                    break;
                  }
                  if (!$this->isInReach(
                    $participant,
                    (int) $chain_target_id,
                    $this->store->loadEncounter((int) $encounter_id) ?? []
                  )) {
                    break;
                  }
                  $chain_result = $this->processAttackOfOpportunity(
                    (int) $participant_id,
                    $trigger_action,
                    (int) $chain_target_id,
                    (int) $encounter_id
                  );
                  $chain_results[] = $chain_result;
                  $can_continue = in_array(
                    $chain_result['degree'] ?? '',
                    ['success', 'critical_success'],
                    TRUE
                  ) && !empty($chain_result['damage_result']['is_defeated']);
                }
                $result['great_cleave_chain'] = $chain_results;
              }
              return $result;
            }
            if (($reaction['activity'] ?? '') === 'force_movement_and_prone') {
              return [
                'type' => $reaction_type,
                'target_id' => (int) ($trigger_action['target_id'] ?? 0),
                'save' => (string) ($reaction['save'] ?? 'fortitude'),
                'save_dc' => (string) ($reaction['save_dc'] ?? 'class_dc'),
                'outcomes' => (array) ($reaction['outcomes'] ?? []),
                'post_reaction_effects' => [[
                  'effect' => 'save_forced_movement_and_prone',
                  'target_entity_ref' => (string) (
                    $trigger_action['target_entity_id'] ?? $trigger_action['target_id'] ?? ''
                  ),
                ]],
              ];
            }
            if (($reaction['activity'] ?? '') === 'fortune_reroll') {
              return [
                'type' => $reaction_type,
                'original_roll' => (int) ($trigger_action['roll'] ?? 0),
                'modifier' => (int) ($trigger_action['modifier'] ?? 0),
                'reroll_bonus' => (int) ($reaction['reroll_bonus'] ?? 2),
                'use_better_result' => !empty($reaction['use_better_result']),
                'end_rage' => !empty($reaction['end_rage']),
              ];
            }
            if (($reaction['activity'] ?? '') === 'champion_reaction') {
              return $this->processChampionReaction(
                $participant,
                $trigger_action,
                (int) $encounter_id
              );
            }
            if (($reaction['activity'] ?? '') === 'incoming_attack_ac_bonus') {
              $entity_ref = $this->decodeEntityRef($participant);
              $bonus = !empty($reaction['ac_bonus_from_raised_shield'])
                ? (int) ($this->resolveShieldStats($participant)['ac_bonus'] ?? 0)
                : (int) ($reaction['ac_bonus'] ?? 0);
              if (!empty($reaction['ac_bonus_from_raised_shield'])) {
                $entity_ref['shield_raised'] = TRUE;
                $entity_ref['shield_raised_ac_bonus'] = $bonus;
                $this->store->updateParticipant((int) $participant_id, [
                  'entity_ref' => json_encode(
                    $entity_ref,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                  ),
                ]);
              }
              $attack_adjustment = $this->resolveIncomingAttackDefenseAdjustment(
                $trigger_action,
                $bonus
              );
              $negated = in_array(
                $attack_adjustment['adjusted_degree'] ?? '',
                ['failure', 'critical_failure'],
                TRUE
              );
              $healing = NULL;
              $damage_restored = (int) (
                $attack_adjustment['damage_restored'] ?? 0
              );
              if ($damage_restored > 0) {
                $healing = $this->applyReactionHealingBatch(
                  (int) $participant_id,
                  (int) ($trigger_action['target_id'] ?? 0),
                  (int) $encounter_id,
                  $damage_restored,
                  $reaction_type
                );
              }
              $result = [
                'type' => $reaction_type,
                'ac_bonus' => $bonus,
                'attack_negated' => $negated,
                'adjusted_degree' => $attack_adjustment['adjusted_degree'] ?? NULL,
                'damage_restored_amount' => $damage_restored,
                'damage_restored' => $healing,
              ];
              if ($negated
                && !empty(
                  $entity_ref['features']['featEffects']['feat_overrides']['arrow-snatching']
                )) {
                $result['projectile_strike'] = $this->processAttackOfOpportunity(
                  (int) $participant_id,
                  $trigger_action + ['projectile_strike' => TRUE],
                  (int) ($trigger_action['actor_id'] ?? 0),
                  (int) $encounter_id
                );
              }
              return $result;
            }
            if (($reaction['activity'] ?? '') === 'reaction_attack_bonus_and_strike') {
              $bonus = (int) ($reaction['ac_bonus'] ?? 0);
              $negated = (int) ($trigger_action['total'] ?? PHP_INT_MAX)
                < ((int) ($trigger_action['target_ac'] ?? 0) + $bonus);
              $strike = NULL;
              if ($negated) {
                $this->applyReactionHealingBatch(
                  (int) $participant_id,
                  (int) ($trigger_action['target_id'] ?? 0),
                  (int) $encounter_id,
                  (int) ($trigger_action['damage'] ?? 0),
                  $reaction_type
                );
                $strike = $this->processAttackOfOpportunity(
                  (int) $participant_id,
                  $trigger_action + ['attack_bonus_adjustment' => -2],
                  (int) ($trigger_action['actor_id'] ?? 0),
                  (int) $encounter_id
                );
              }
              return [
                'type' => $reaction_type,
                'attack_negated' => $negated,
                'strike' => $strike,
              ];
            }
            if (($reaction['activity'] ?? '') === 'reaction_combination') {
              $champion_result = $this->processChampionReaction(
                $participant,
                $trigger_action,
                (int) $encounter_id
              );
              $shield_result = $this->processShieldBlock(
                (int) $participant_id,
                (int) ($trigger_action['damage'] ?? 0),
                (string) ($trigger_action['damage_type'] ?? 'physical'),
                (int) $encounter_id,
                (int) ($trigger_action['target_id'] ?? $participant_id)
              );
              return [
                'type' => $reaction_type,
                'champion_reaction' => $champion_result,
                'shield_block' => $shield_result,
              ];
            }
            if (($reaction['activity'] ?? '') === 'detection_outcome_upgrade') {
              return [
                'type' => $reaction_type,
                'detection_upgrade' => (string) (
                  $reaction['undetected_becomes'] ?? 'hidden'
                ),
                'seek_area' => (string) (
                  $trigger_action['seek_area'] ?? 'triggering_area'
                ),
              ];
            }
            if (($reaction['activity'] ?? '') === 'reaction_demoralize') {
              return [
                'type' => $reaction_type,
                'demoralize_bonus' => (int) ($reaction['skill_bonus'] ?? 0),
                'action_cost' => (string) ($reaction['legendary_action_cost'] ?? 'reaction'),
              ];
            }
            if (($reaction['activity'] ?? '') === 'redirect_attack') {
              return [
                'type' => $reaction_type,
                'redirect_to_adjacent' => TRUE,
                'attacker_rerolls' => !empty($reaction['attacker_rerolls']),
              ];
            }
            if (($reaction['activity'] ?? '') === 'disable_trap_reaction') {
              return [
                'type' => $reaction_type,
                'skill' => (string) ($reaction['skill'] ?? 'thievery'),
                'dc_bonus' => (int) ($reaction['dc_bonus'] ?? 0),
                'outcomes' => (array) ($reaction['outcomes'] ?? []),
              ];
            }
            if (($reaction['activity'] ?? '') === 'damage_reduction') {
              $recovered = 0;
              if ((int) ($trigger_action['damage'] ?? 0) > 0) {
                $recovered = (int) floor(
                  (int) $trigger_action['damage']
                  * (1 - (float) ($reaction['damage_multiplier'] ?? 0.5))
                );
                $this->applyReactionHealingBatch(
                  (int) $participant_id,
                  (int) $participant_id,
                  (int) $encounter_id,
                  $recovered,
                  $reaction_type
                );
              }
              return [
                'type' => $reaction_type,
                'incoming_damage_multiplier' => (float) (
                  $reaction['damage_multiplier'] ?? 0.5
                ),
                'damage_recovered' => $recovered,
              ];
            }
            if (($reaction['activity'] ?? '') === 'condition_suppression') {
              return [
                'type' => $reaction_type,
                'suppress_until' => (string) (
                  $reaction['suppress_until'] ?? 'end_of_next_turn'
                ),
                'once_per_effect' => !empty($reaction['once_per_effect']),
              ];
            }
            if (($reaction['activity'] ?? '') === 'redirect_to_decoy') {
              return [
                'type' => $reaction_type,
                'redirect_to_decoy' => TRUE,
              ];
            }
            if (($reaction['activity'] ?? '') === 'reaction_save_bonus') {
              $entity_ref = $this->decodeEntityRef($participant);
              $entity_ref['pending_saving_throw_bonus'] = [
                'save_type' => strtolower((string) (
                  $trigger_action['save_type'] ?? ''
                )),
                'bonus' => (int) ($reaction['save_bonus'] ?? 2),
                'bonus_type' => (string) (
                  $reaction['bonus_type'] ?? 'circumstance'
                ),
              ];
              $this->store->updateParticipant(
                (int) $participant_id,
                ['entity_ref' => json_encode(
                  $entity_ref,
                  JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                )]
              );
              return [
                'type' => $reaction_type,
                'save_bonus' => (int) ($reaction['save_bonus'] ?? 2),
                'pending_save_type' => (string) (
                  $entity_ref['pending_saving_throw_bonus']['save_type'] ?? ''
                ),
              ];
            }
            if (($reaction['activity'] ?? '') === 'reflect_spell') {
              return $this->processSpellReflection(
                $participant,
                $trigger_action,
                (int) $encounter_id
              );
            }
            if (($reaction['activity'] ?? '') === 'reaction_stride') {
              return [
                'type' => $reaction_type,
                'reaction_stride' => TRUE,
                'follow_target' => !empty($reaction['follow_target']),
                'maximum' => (string) ($reaction['post_reaction_stride_maximum'] ?? 'speed'),
                'post_reaction_effects' => [[
                  'effect' => 'forced_movement',
                  'source_entity_ref' => (string) ($participant['entity_id'] ?? $participant_id),
                  'target_entity_ref' => (string) ($participant['entity_id'] ?? $participant_id),
                  'maximum_feet' => 5,
                  'maximum_mode' => 'speed',
                  'destination_constraint' => 'speed_destination',
                  'action_cost' => 0,
                  'follow_target' => TRUE,
                ]],
              ];
            }
            if (($reaction['activity'] ?? '') === 'enter_rage') {
              return [
                'type' => $reaction_type,
                'enter_rage' => TRUE,
              ];
            }
            return [
              'type' => $reaction_type,
              'participant_id' => (int) $participant_id,
              'trigger_action' => $trigger_action,
              'feat_action' => $reaction,
            ];
          }
        }
        return ['error' => "Unknown reaction type: {$reaction_type}"];
    }
  }

  /**
   * Resolve ordinary or focus reaction spells from canonical actor spell lists.
   *
   * @return array<int, array<string, mixed>>
   */
  private function availableReactionSpells(
    array $entity,
    array $reactor,
    ?array $triggering_participant,
    string $action_type,
    array $action,
    array $encounter
  ): array {
    if ($this->spellCatalog === NULL
      || !is_array($triggering_participant)) {
      return [];
    }
    $available = [];
    foreach ($this->participantSpellIds($entity) as $spell_id) {
      $spell = $this->spellCatalog->getSpell($spell_id);
      $reaction = is_array($spell['reaction'] ?? NULL)
        ? $spell['reaction']
        : [];
      $trigger_actions = array_map(
        'strtolower',
        array_map('strval', array_filter(
          array_merge(
            (array) ($reaction['trigger_actions'] ?? []),
            [(string) ($reaction['trigger_action'] ?? '')]
          )
        ))
      );
      if ($reaction === []
        || !in_array(strtolower($action_type), $trigger_actions, TRUE)) {
        continue;
      }
      $range_ft = is_numeric($reaction['range_ft'] ?? NULL)
        ? (int) $reaction['range_ft']
        : 0;
      $reaction_target = $triggering_participant;
      $reaction_target_mode = strtolower((string) (
        $reaction['target'] ?? 'triggering_actor'
      ));
      if ($reaction_target_mode === 'damaged_ally') {
        $reaction_target = $this->findActionTargetParticipant(
          $encounter,
          $action
        );
      }
      elseif ($reaction_target_mode === 'self') {
        $reaction_target = $reactor;
        if ((int) ($reactor['id'] ?? 0)
          !== (int) ($action['actor_id'] ?? 0)) {
          continue;
        }
      }
      if (!is_array($reaction_target)
        || (!empty($reaction['requires_ally_target'])
          && (string) (
            $reaction_target['team'] ?? ''
          ) !== (string) ($reactor['team'] ?? ''))) {
        continue;
      }
      if ($range_ft > 0
        && !$this->participantsWithinHexFeet(
          $reactor,
          $reaction_target,
          $range_ft
        )) {
        continue;
      }
      $immunity_id = strtolower(trim((string) (
        $reaction['temporary_immunity_definition_id'] ?? ''
      )));
      $target_ref = (string) (
        $reaction_target['entity_id']
        ?? $reaction_target['id']
        ?? ''
      );
      if ($immunity_id !== ''
        && $this->combatEffectModifier !== NULL
        && $this->combatEffectModifier->hasActiveEffect(
          $target_ref,
          $immunity_id
        )) {
        continue;
      }
      $available[] = [
        'participant_id' => (int) ($reactor['id'] ?? 0),
        'participant_entity_id' => (string) (
          $reactor['entity_id']
          ?? $reactor['entity_ref']
          ?? $reactor['id']
          ?? ''
        ),
        'participant_name' => (string) (
          $reactor['name'] ?? 'Unknown'
        ),
        'reaction_type' => (string) (
          $spell['id'] ?? $spell_id
        ),
        'trigger_match' => [
          strtolower((string) (
            $reaction['trigger_action'] ?? $action_type
          )),
        ],
        'required_parameters' => $this->reactionRequiredParameters(
          $reaction
        ),
      ];
    }
    return $available;
  }

  /**
   * @return array<int, array<string, string>>
   */
  private function reactionRequiredParameters(array $reaction): array {
    $parameters = [];
    foreach ((array) (
      $reaction['resume_outcomes'] ?? []
    ) as $outcome) {
      if (!is_array($outcome)) {
        continue;
      }
      $name = trim((string) (
        $outcome['destination_parameter'] ?? ''
      ));
      if ($name !== '') {
        $parameters[] = [
          'name' => $name,
          'type' => 'hex',
        ];
      }
    }
    return array_values(array_unique(
      $parameters,
      SORT_REGULAR
    ));
  }

  /**
   * @return array<int, string>
   */
  private function participantSpellIds(array $entity): array {
    $sources = [
      $entity['focus_spells'] ?? NULL,
      $entity['known_spells'] ?? NULL,
      $entity['prepared_spells'] ?? NULL,
      $entity['spells']['focus_spells'] ?? NULL,
      $entity['spells']['known_spells'] ?? NULL,
      $entity['spells']['prepared_spells'] ?? NULL,
      $entity['spells']['repertoire'] ?? NULL,
      $entity['spellcasting']['entries'] ?? NULL,
    ];
    $ids = [];
    $walk = static function (
      mixed $value,
      array &$ids
    ) use (&$walk): void {
      if (is_string($value) || is_numeric($value)) {
        $id = trim((string) $value);
        if ($id !== '') {
          $ids[] = $id;
        }
        return;
      }
      if (!is_array($value)) {
        return;
      }
      $direct = $value['spell_id']
        ?? $value['id']
        ?? $value['name']
        ?? NULL;
      if ($direct !== NULL) {
        $id = trim((string) $direct);
        if ($id !== '') {
          $ids[] = $id;
        }
      }
      foreach ($value as $key => $child) {
        if (in_array($key, ['id', 'spell_id', 'name'], TRUE)) {
          continue;
        }
        $walk($child, $ids);
      }
    };
    foreach ($sources as $source) {
      $walk($source, $ids);
    }
    return array_values(array_unique(array_filter(
      $ids,
      static fn(string $id): bool => trim($id) !== ''
    )));
  }

  private function participantKnowsFocusSpell(
    array $entity,
    string $spell_id
  ): bool {
    $expected = preg_replace(
      '/[^a-z0-9]+/',
      '',
      strtolower($spell_id)
    );
    $spell_sources = [
      $entity['focus_spells'] ?? NULL,
      $entity['known_spells'] ?? NULL,
      $entity['spells']['focus_spells'] ?? NULL,
      $entity['spells']['known_spells'] ?? NULL,
      $entity['spellcasting']['entries'] ?? NULL,
    ];
    foreach ($spell_sources as $spells) {
      foreach ((array) $spells as $spell) {
        $id = is_array($spell)
          ? (string) (
            $spell['id']
            ?? $spell['spell_id']
            ?? $spell['name']
            ?? ''
          )
          : (string) $spell;
        if (preg_replace(
          '/[^a-z0-9]+/',
          '',
          strtolower($id)
        ) === $expected) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  private function findActionTargetParticipant(
    array $encounter,
    array $action
  ): ?array {
    $target = trim((string) (
      $action['target_entity_id'] ?? $action['target_id'] ?? ''
    ));
    if ($target === '') {
      return NULL;
    }
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      if ((string) ($participant['entity_id'] ?? '') === $target
        || (string) ($participant['id'] ?? '') === $target) {
        return $participant;
      }
    }
    return NULL;
  }

  private function participantsWithinHexFeet(
    array $source,
    array $target,
    int $maximum_feet
  ): bool {
    $source_h3 = strtolower(trim((string) ($source['position_h3'] ?? '')));
    $target_h3 = strtolower(trim((string) ($target['position_h3'] ?? '')));
    if ($source_h3 === '' || $target_h3 === '') {
      throw new \RuntimeException('Reaction range requires canonical H3 positions.');
    }
    $distance = H3SpatialHelper::h3GridDistance($source_h3, $target_h3) * 5;
    return $distance <= max(0, $maximum_feet);
  }

  private function participantOwnedByActor(
    array $participant,
    array $actor
  ): bool {
    $participant_entity = $this->decodeEntityRef($participant);
    $actor_entity = $this->decodeEntityRef($actor);
    $owner_refs = array_filter(array_map('strval', [
      $participant_entity['owner_character_id'] ?? '',
      $participant_entity['owner_id'] ?? '',
      $participant_entity['state']['metadata']['owner_character_id'] ?? '',
      $participant_entity['state']['metadata']['owner_id'] ?? '',
    ]));
    $actor_refs = array_filter(array_map('strval', [
      $actor['entity_id'] ?? '',
      $actor['character_id'] ?? '',
      $actor_entity['character_id'] ?? '',
      $actor_entity['entity_id'] ?? '',
      $actor_entity['instance_id'] ?? '',
    ]));
    return array_intersect($owner_refs, $actor_refs) !== [];
  }

  /**
   * Resolve the Disarm option for Opportune Riposte.
   *
   * @return array<string, mixed>
   */
  private function processOpportuneRiposteDisarm(
    int $participant_id,
    int $target_id,
    int $encounter_id
  ): array {
    $reactor = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();
    $target = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', $target_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();
    if (!is_array($reactor) || !is_array($target)) {
      return [
        'type' => 'opportune_riposte',
        'choice' => 'disarm',
        'error' => 'Participant not found',
      ];
    }
    $reactor_ref = $this->decodeEntityRef($reactor);
    $target_ref = $this->decodeEntityRef($target);
    $athletics = 0;
    foreach ((array) ($reactor_ref['skills'] ?? []) as $name => $entry) {
      if (strtolower((string) (is_numeric($name) ? ($entry['name'] ?? '') : $name))
          !== 'athletics') {
        continue;
      }
      $athletics = is_array($entry)
        ? (int) ($entry['modifier'] ?? 0)
        : (int) $entry;
      break;
    }
    $reflex_dc = (int) (
      $target_ref['saves']['reflex']['dc']
      ?? ((int) ($target_ref['saves']['reflex']['modifier'] ?? 0) + 10)
    );
    $roll = $this->numberGeneration->rollPathfinderDie(20);
    $athletics += (int) (
      $trigger_action['reaction_check_modifier'] ?? 0
    );
    $total = $roll + $athletics;
    $degree = $this->calculator->calculateDegreeOfSuccess(
      $total,
      $reflex_dc > 0 ? $reflex_dc : 15,
      $roll
    );
    $disarmed = in_array($degree, ['success', 'critical_success'], TRUE);
    if ($disarmed) {
      $target_ref['weapon_disarmed'] = [
        'by' => (string) ($reactor['entity_id'] ?? $participant_id),
        'round' => (int) (
          ($this->store->loadEncounter($encounter_id)['current_round'] ?? 0)
        ),
        'dropped' => $degree === 'critical_success',
      ];
      $this->store->updateParticipant(
        $target_id,
        ['entity_ref' => json_encode(
          $target_ref,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )]
      );
    }
    return [
      'type' => 'opportune_riposte',
      'choice' => 'disarm',
      'attacker_id' => $participant_id,
      'target_id' => $target_id,
      'roll' => $roll,
      'total' => $total,
      'target_dc' => $reflex_dc,
      'degree' => $degree,
      'disarmed' => $disarmed,
    ];
  }

  /**
   * Resolve a spell reflection as a ranged attack roll against the caster.
   *
   * @return array<string, mixed>
   */
  protected function processSpellReflection(
    array $reactor,
    array $trigger_action,
    int $encounter_id
  ): array {
    $caster_id = (int) ($trigger_action['actor_id'] ?? 0);
    $caster = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', $caster_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();
    if (!is_array($caster)) {
      throw new \RuntimeException('Spell reflection caster is unavailable.');
    }
    if (!$this->hasShieldRaised($reactor)) {
      throw new \RuntimeException('Spell reflection requires a raised shield.');
    }
    $roll = $this->numberGeneration->rollPathfinderDie(20);
    $attack_bonus = $this->resolveAttackBonus($reactor)
      + (int) ($trigger_action['reaction_check_modifier'] ?? 0);
    $target_ac = (int) ($caster['ac'] ?? 10);
    $degree = $this->calculator->calculateDegreeOfSuccess(
      $roll + $attack_bonus,
      $target_ac,
      $roll
    );
    $success = in_array($degree, ['success', 'critical_success'], TRUE);
    return [
      'type' => 'spell_reflection',
      'reactor_id' => (int) ($reactor['id'] ?? 0),
      'caster_id' => $caster_id,
      'roll' => $roll,
      'attack_bonus' => $attack_bonus,
      'total' => $roll + $attack_bonus,
      'target_ac' => $target_ac,
      'degree' => $degree,
      'reflected' => $success,
      'successful_spell_hit_payload' => $trigger_action['successful_hit_payload'] ?? [],
    ];
  }

  // -----------------------------------------------------------------------
  // Reaction melee Strikes.
  // -----------------------------------------------------------------------

  /**
   * Apply resolved reaction damage through the canonical mutation pipeline.
   */
  protected function applyReactionDamageBatch(
    int $source_participant_id,
    int $target_participant_id,
    int $encounter_id,
    int $amount,
    string $damage_type,
    string $action_id
  ): array {
    $application = $this->applyReactionMutationBatch(
      $source_participant_id,
      $target_participant_id,
      $encounter_id,
      [[
        'kind' => 'damage',
        'delivery' => 'reaction',
        'components' => [[
          'amount' => $amount,
          'damage_type' => $damage_type,
        ]],
        'source' => [
          'action_id' => $action_id,
          'attacker' => $source_participant_id,
        ],
      ]],
      $action_id
    );
    $results = $application['target_results'][0]['mutations'][0]['damage_results']
      ?? [];
    return is_array($results[0] ?? NULL) ? $results[0] : [];
  }

  protected function applyReactionHealingBatch(
    int $source_participant_id,
    int $target_participant_id,
    int $encounter_id,
    int $amount,
    string $action_id
  ): array {
    $damage = $this->applyReactionMutationBatch(
      $source_participant_id,
      $target_participant_id,
      $encounter_id,
      [[
        'kind' => 'heal',
        'amount' => $amount,
        'source' => ['action_id' => $action_id],
      ]],
      $action_id
    );
    return (array) ($damage['target_results'][0]['mutations'][0] ?? []);
  }

  /**
   * @param array<int, array<string, mixed>> $mutations
   */
  protected function applyReactionMutationBatch(
    int $source_participant_id,
    int $target_participant_id,
    int $encounter_id,
    array $mutations,
    string $action_id
  ): array {
    if ($this->effectApplication === NULL) {
      throw new \RuntimeException(
        'Reaction mutations require the canonical effect application service.'
      );
    }
    $source = $this->database->select('combat_participants', 'p')
      ->fields('p', ['entity_id'])
      ->condition('id', $source_participant_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();
    $target = $this->database->select('combat_participants', 'p')
      ->fields('p', ['entity_id'])
      ->condition('id', $target_participant_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();
    if (!is_array($source) || !is_array($target)) {
      throw new \RuntimeException(
        'Reaction mutation source or target participant is unavailable.'
      );
    }
    $source_ref = (string) (
      $source['entity_id'] ?? $source_participant_id
    );
    $target_ref = (string) (
      $target['entity_id'] ?? $target_participant_id
    );
    return $this->effectApplication->apply([
      'contract_version' => 'effect-batch-v1',
      'action_id' => $action_id,
      'source' => [
        'scope' => 'participant',
        'id' => $source_ref,
        'entity_ref' => $source_ref,
        'participant_id' => $source_participant_id,
      ],
      'targets' => [[
        'target' => [
          'scope' => 'participant',
          'id' => $target_ref,
          'entity_ref' => $target_ref,
          'participant_id' => $target_participant_id,
        ],
        'mutations' => $mutations,
      ]],
    ], [
      'encounter_id' => $encounter_id,
      'action_id' => $action_id,
      'source' => [
        'scope' => 'participant',
        'id' => $source_ref,
        'participant_id' => $source_participant_id,
      ],
    ]);
  }

  /**
   * Resolve and apply a reaction melee Strike through the common pipeline.
   */
  public function processAttackOfOpportunity(
    $participant_id,
    $triggering_action,
    $target_id,
    $encounter_id,
    string $reaction_type = 'reaction_strike'
  ) {
    $attacker = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', (int) $participant_id)
      ->condition('encounter_id', (int) $encounter_id)
      ->execute()
      ->fetchAssoc();

    $target = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', (int) $target_id)
      ->condition('encounter_id', (int) $encounter_id)
      ->execute()
      ->fetchAssoc();

    if (!$attacker || !$target) {
      return ['type' => $reaction_type, 'error' => 'Participant not found'];
    }

    $encounter = $this->store->loadEncounter((int) $encounter_id);

    // Reaction Strikes use no MAP.
    $attack_bonus = $this->resolveAttackBonus($attacker)
      + (int) ($triggering_action['attack_bonus_adjustment'] ?? 0)
      + (int) ($triggering_action['reaction_check_modifier'] ?? 0);
    $roll = $this->numberGeneration->rollPathfinderDie(20);
    $attack_mod = $this->conditionManager->getConditionModifiers((int) $participant_id, 'attack', (int) $encounter_id);
    $tactical_attack_mod = 0;

    $target_ac = (int) ($target['ac'] ?? 10);
    $target_ac_mod = $this->conditionManager->getConditionModifiers((int) $target_id, 'ac', (int) $encounter_id);
    $target_ac += $target_ac_mod;
    $attacker_entity_ref = $this->decodeEntityRef($attacker);
    $challenge_target = !empty(
      $attacker_entity_ref['rage_state']['come_and_get_me_attackers'][(string) $target_id]
    );
    if ($challenge_target) {
      $target_ac -= 2;
    }
    $flanking = FALSE;
    $cover = ['tier' => 'none', 'ac_bonus' => 0];

    if ($this->attackModifierResolver) {
      $allies = $this->attackModifierResolver->buildEligibleAllies(
        is_array($encounter['participants'] ?? NULL) ? $encounter['participants'] : [],
        (int) $participant_id,
        (int) $target_id,
        (string) ($attacker['team'] ?? '')
      );

      $dungeon_data = is_array($triggering_action['dungeon_data'] ?? NULL)
        ? $triggering_action['dungeon_data']
        : (is_array($encounter['dungeon_data'] ?? NULL) ? $encounter['dungeon_data'] : []);
      $tactical = $this->attackModifierResolver->resolveStrikeContext(
        $attacker,
        $target,
        ['type' => 'melee', 'damage_type' => 'physical'],
        (int) $encounter_id,
        $allies,
        $dungeon_data
      );
      $tactical_attack_mod = (int) ($tactical['attack_bonus_adjustment'] ?? 0);
      $target_ac += (int) ($tactical['target_ac_adjustment'] ?? 0);
      $flanking = !empty($tactical['flanking']);
      $cover = is_array($tactical['cover'] ?? NULL) ? $tactical['cover'] : $cover;
    }
    $total = $roll + $attack_bonus + $attack_mod + $tactical_attack_mod;

    $degree = $this->calculator->calculateDegreeOfSuccess($total, $target_ac, $roll);

    $damage = 0;
    $damage_result = NULL;
    $disrupted = FALSE;
    $movement_stopped = FALSE;

    if ($degree === 'success' || $degree === 'critical_success') {
      $damage = $this->resolveWeaponDamage($attacker);
      if ($challenge_target && !empty($attacker_entity_ref['rage_state']['active'])) {
        $damage += (int) ($this->resolveRageBonus($attacker_entity_ref) ?? 0);
      }
      if ($degree === 'critical_success') {
        $damage *= 2;

        // On crit: disrupt a manipulate action.
        $trigger_traits = array_map('strtolower', (array) ($triggering_action['traits'] ?? []));
        $disruptive = $this->hasActiveStance($attacker, 'disruptive-stance');
        if (in_array('manipulate', $trigger_traits, TRUE)) {
          $disrupted = TRUE;
        }
        if ($disruptive
          && in_array('concentrate', $trigger_traits, TRUE)) {
          $disrupted = TRUE;
        }
      }
      elseif ($this->hasActiveStance($attacker, 'disruptive-stance')) {
        $trigger_traits = array_map('strtolower', (array) ($triggering_action['traits'] ?? []));
        if (in_array('manipulate', $trigger_traits, TRUE) || in_array('concentrate', $trigger_traits, TRUE)) {
          $disrupted = TRUE;
        }
      }

      $damage_result = $this->applyReactionDamageBatch(
        (int) $participant_id,
        (int) $target_id,
        (int) $encounter_id,
        $damage,
        'physical',
        $reaction_type
      );
    }

    // Update action log with result.
    $result = [
      'type' => $reaction_type,
      'attacker_id' => (int) $participant_id,
      'target_id' => (int) $target_id,
      'roll' => $roll,
      'attack_bonus' => $attack_bonus,
      'total' => $total,
      'target_ac' => $target_ac,
      'flanking' => $flanking,
      'cover' => (string) ($cover['tier'] ?? 'none'),
      'degree' => $degree,
      'damage' => $damage,
      'damage_result' => $damage_result,
      'disrupted' => $disrupted,
      'movement_stopped' => $movement_stopped,
      'come_and_get_me_target' => $challenge_target,
    ];

    return $result;
  }

  // -----------------------------------------------------------------------
  // Shield Block.
  // -----------------------------------------------------------------------

  /**
   * Process Shield Block.
   *
   * PF2e Shield Block (Core Rulebook p. 266):
   * - Prerequisite: Shield is raised (Raise a Shield action used this turn).
   * - Reduce incoming damage by shield's Hardness.
   * - Remaining damage is split: participant takes it AND shield takes it.
   * - If shield HP reaches 0, it's broken. If it reaches -BT, destroyed.
   *
   * Shield defaults used if entity_ref doesn't specify:
   *   Hardness 3, HP 12, BT 6 (wooden shield).
   *
   * @param int $participant_id
   *   Participant blocking with shield.
   * @param int $incoming_damage
   *   Total incoming damage.
   * @param string $damage_type
   *   Damage type (must be physical for Shield Block).
   * @param int $encounter_id
   *
   * @return array
   *   ['type' => 'shield_block', 'damage_blocked' => int,
   *    'damage_to_participant' => int, 'damage_to_shield' => int,
   *    'shield_hp' => int, 'shield_broke' => bool, 'shield_destroyed' => bool]
   *
   * @see /docs/dungeoncrawler/issues/combat-engine-service.md#processshieldblock
   */
  public function processShieldBlock(
    $participant_id,
    $incoming_damage,
    $damage_type,
    $encounter_id,
    ?int $damage_target_id = NULL
  ) {
    $participant = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', (int) $participant_id)
      ->condition('encounter_id', (int) $encounter_id)
      ->execute()
      ->fetchAssoc();

    if (!$participant) {
      return ['type' => 'shield_block', 'error' => 'Participant not found', 'damage_blocked' => 0, 'shield_broke' => FALSE];
    }

    $shield = $this->resolveShieldStats($participant);
    $hardness = (int) $shield['hardness'];
    $shield_hp = (int) $shield['hp'];
    $shield_bt = (int) $shield['bt'];

    $incoming = (int) $incoming_damage;

    // Reduce damage by hardness (hardness absorbs).
    $damage_blocked = min($hardness, $incoming);
    $remaining_damage = max(0, $incoming - $hardness);

    // Remaining damage applies to BOTH the participant AND the shield.
    $damage_to_participant = $remaining_damage;
    $damage_to_shield = $remaining_damage;
    $entity_ref = $this->decodeEntityRef($participant);
    $overrides = $entity_ref['features']['featEffects']['feat_overrides'] ?? [];
    $damage_target_id ??= (int) $participant_id;
    if ($damage_target_id !== (int) $participant_id
      && empty($overrides['shield-warden']['allows_adjacent_ally_target'])) {
      throw new \RuntimeException('Shield Block cannot target an ally without Shield Warden.');
    }
    $champion_damage = 0;
    if ($damage_target_id !== (int) $participant_id
      && !empty($overrides['shield-of-grace']['remaining_damage_split'])) {
      $champion_damage = (int) floor($remaining_damage / 2);
      $damage_to_participant = $remaining_damage - $champion_damage;
    }

    $new_shield_hp = $shield_hp - $damage_to_shield;
    $shield_broke = $new_shield_hp <= $shield_bt && $shield_hp > $shield_bt;
    $shield_destroyed = $new_shield_hp <= 0;

    // Persist shield HP change in entity_ref JSON.
    $this->updateShieldHP($participant, max(0, $new_shield_hp));

    // Apply remaining damage to participant.
    $damage_result = NULL;
    if ($damage_to_participant > 0) {
      $damage_result = $this->applyReactionDamageBatch(
        (int) $participant_id,
        $damage_target_id,
        (int) $encounter_id,
        $damage_to_participant,
        $damage_type,
        'shield_block'
      );
    }
    $champion_damage_result = NULL;
    if ($champion_damage > 0) {
      $champion_damage_result = $this->applyReactionDamageBatch(
        $damage_target_id,
        (int) $participant_id,
        (int) $encounter_id,
        $champion_damage,
        $damage_type,
        'shield_of_grace'
      );
    }

    return [
      'type' => 'shield_block',
      'damage_blocked' => $damage_blocked,
      'damage_to_participant' => $damage_to_participant,
      'damage_to_shield' => $damage_to_shield,
      'shield_hp_before' => $shield_hp,
      'shield_hp_after' => max(0, $new_shield_hp),
      'shield_broke' => $shield_broke,
      'shield_destroyed' => $shield_destroyed,
      'damage_result' => $damage_result,
      'champion_damage' => $champion_damage,
      'champion_damage_result' => $champion_damage_result,
      'damage_target_id' => $damage_target_id,
    ];
  }

  // -----------------------------------------------------------------------
  // Helper methods.
  // -----------------------------------------------------------------------

  /**
   * Check whether a participant has the Fighter Reactive Strike feature.
   */
  protected function hasReactiveStrike(array $participant): bool {
    $entity_ref = $this->decodeEntityRef($participant);

    // Check explicit persisted feature/ability containers.
    $abilities = array_merge(
      (array) ($entity_ref['abilities'] ?? []),
      (array) ($entity_ref['class_features'] ?? []),
      (array) ($entity_ref['classFeatures'] ?? []),
      (array) ($entity_ref['features']['classFeatures'] ?? []),
      (array) ($entity_ref['features']['class_features'] ?? []),
      (array) ($entity_ref['features']['feats'] ?? []),
      (array) ($entity_ref['feats'] ?? [])
    );
    foreach ($abilities as $ability) {
      $name = strtolower(trim(str_replace('_', '-', is_string($ability)
        ? $ability
        : (string) ($ability['id'] ?? $ability['name'] ?? ''))));
      if ($name === 'reactive-strike' || $name === 'reactive strike') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Check if participant has a shield raised.
   *
   * @param array $participant
   * @return bool
   */
  protected function hasShieldRaised(array $participant): bool {
    $entity_ref = $this->decodeEntityRef($participant);
    if (!empty(
      $entity_ref['features']['featEffects']['feat_overrides']['shield-paragon']['always_raised']
    )) {
      return TRUE;
    }
    return !empty($entity_ref['shield_raised']);
  }

  /**
   * Resolve reaction actions projected by the canonical feat effect envelope.
   *
   * @return array<int, array<string, mixed>>
   */
  public function resolveFeatReactionActions(array $participant): array {
    $entity_ref = $this->decodeEntityRef($participant);
    $available = $entity_ref['features']['featEffects']['available_actions'] ?? [];
    if (!is_array($available)) {
      return [];
    }

    $reactions = [];
    foreach ($available as $bucket => $actions) {
      if (!is_array($actions)) {
        continue;
      }
      foreach ($actions as $action) {
        if (!is_array($action) || !isset($action['id'])) {
          continue;
        }
        $cost = strtolower((string) ($action['action_cost'] ?? ''));
        $activity = strtolower((string) ($action['activity'] ?? ''));
        if ($cost === 'reaction'
          || $activity === 'reaction_followup'
          || str_contains($activity, 'defend')) {
          $overrides = $entity_ref['features']['featEffects']['feat_overrides'] ?? [];
          foreach (is_array($overrides) ? $overrides : [] as $override) {
            if (is_array($override)
              && strtolower((string) ($override['modifies'] ?? '')) ===
                strtolower((string) $action['id'])) {
              $action = array_replace_recursive($action, $override);
            }
          }
          $reactions[] = $action;
        }
      }
    }
    return $reactions;
  }

  /**
   * Match a projected feat reaction action to the triggering event.
   */
  protected function featReactionTriggerMatches(
    array $reaction,
    array $action,
    array $reactor,
    int $actor_id,
    array $encounter
  ): bool {
    $trigger = strtolower((string) ($reaction['trigger'] ?? ''));
    $degree = strtolower((string) ($action['degree'] ?? $action['outcome'] ?? ''));
    $target_id = (int) ($action['target_id'] ?? 0);
    $reactor_id = (int) ($reactor['id'] ?? 0);

    return match ($trigger) {
      'ally_in_reach_hit_by_attack' => $this->isDeflectionTrigger(
        $reactor,
        $target_id,
        $actor_id,
        $degree,
        $encounter
      ),
      'creature_in_reach_critically_fails_melee_strike_against_you' =>
        $target_id === $reactor_id
        && $degree === 'critical_failure'
        && $this->isInReach($reactor, $actor_id, $encounter)
        && $this->hasReactionRequirement($reactor, $reaction),
      'opponent_critically_fails_spell_attack_vs_your_ac' =>
        strtolower((string) ($action['type'] ?? '')) === 'spell_attack'
        && $target_id === $reactor_id
        && $degree === 'critical_failure'
        && $this->hasShieldRaised($reactor),
      'enemy_hits_with_melee_strike' =>
        $target_id === $reactor_id
        && in_array($degree, ['success', 'critical_success'], TRUE)
        && in_array(
          strtolower((string) ($action['type'] ?? '')),
          ['strike', 'melee_strike', 'attack'],
          TRUE
        )
        && strtolower((string) (
          $action['attack_type'] ?? 'melee'
        )) !== 'ranged'
        && $this->hasHeldShield($reactor),
      'raised_shield_takes_physical_damage' =>
        $target_id === $reactor_id
        && strtolower((string) ($action['type'] ?? '')) === 'damage'
        && in_array(
          strtolower((string) ($action['damage_type'] ?? 'physical')),
          self::SHIELD_BLOCK_TYPES,
          TRUE
        )
        && $this->hasShieldRaised($reactor)
        && $this->hasHeldShield($reactor),
      'opponent_triggers_shield_block' =>
        strtolower((string) ($action['type'] ?? '')) === 'shield_block',
      'you_kill_or_critically_hit_a_foe' =>
        $reactor_id === $actor_id
        && in_array(strtolower((string) ($action['type'] ?? '')), ['strike', 'damage'], TRUE)
        && ($degree === 'critical_success' || !empty($action['target_defeated'])),
      'adjacent_enemy_moves_away' =>
        strtolower((string) ($action['type'] ?? '')) === 'move'
        && $this->isInReach($reactor, $actor_id, $encounter),
      'you_take_damage' =>
        strtolower((string) ($action['type'] ?? '')) === 'damage'
        && $target_id === $reactor_id,
      'critically_hit_enemy_with_melee_strike_while_raging' =>
        $reactor_id === $actor_id
        && strtolower((string) ($action['type'] ?? '')) === 'strike'
        && $degree === 'critical_success'
        && !empty($this->decodeEntityRef($reactor)['rage_state']['active']),
      'you_fail_or_critically_fail_attack_or_will_save' =>
        $reactor_id === $actor_id
        && in_array($degree, ['failure', 'critical_failure'], TRUE)
        && in_array(strtolower((string) ($action['type'] ?? '')), ['strike', 'will_save'], TRUE)
        && !empty($this->decodeEntityRef($reactor)['rage_state']['active']),
      'you_attempt_save_against_spell' =>
        $reactor_id === $target_id
        && in_array(
          strtolower((string) ($action['type'] ?? '')),
          ['spell_save', 'saving_throw'],
          TRUE
        ),
      'enemy_harms_or_controls_ally_within_15_feet' =>
        $this->isChampionReactionTrigger(
        $reactor,
        $action,
        (int) $actor_id,
        $encounter
        ),
      'same_attack_triggers_shield_block_and_champion_reaction' =>
        $this->isChampionReactionTrigger(
        $reactor,
        $action,
        (int) $actor_id,
        $encounter
        )
        && $this->hasShieldRaised($reactor),
      'targeted_by_physical_ranged_attack' =>
        $target_id === $reactor_id
        && in_array(
          strtolower((string) ($action['attack_type'] ?? $action['type'] ?? '')),
          ['ranged', 'ranged_strike'],
          TRUE
        )
        && $this->hasReactionRequirement($reactor, $reaction),
      'targeted_by_visible_melee_attack' =>
        $target_id === $reactor_id
        && strtolower((string) ($action['type'] ?? '')) === 'strike'
        && $this->hasReactionRequirement($reactor, $reaction),
      'enemy_within_reach_uses_move_or_leaves' =>
        strtolower((string) ($action['type'] ?? '')) === 'move'
        && $this->isInReach($reactor, $actor_id, $encounter),
      'hunted_prey_in_reach_manipulates_moves_or_leaves' =>
        $this->isInReach($reactor, $actor_id, $encounter)
        && in_array(
          strtolower((string) ($action['type'] ?? '')),
          ['move', 'manipulate'],
          TRUE
        )
        && in_array(
          (string) (
            $action['actor_entity_id'] ?? $action['actor_id'] ?? ''
          ),
          array_map('strval', (array) (
            $this->decodeEntityRef($reactor)['ranger_state']['prey'] ?? []
          )),
          TRUE
        ),
      'failed_seek_check' =>
        strtolower((string) ($action['type'] ?? '')) === 'seek'
        && $reactor_id === $actor_id
        && in_array($degree, ['failure', 'critical_failure'], TRUE),
      'visible_creature_targets_you_with_attack' =>
        $target_id === $reactor_id
        && in_array(
          strtolower((string) ($action['type'] ?? '')),
          ['strike', 'ranged_strike', 'attack'],
          TRUE
        ),
      'creature_attempts_ranged_strike_against_you' =>
        $target_id === $reactor_id
        && in_array(
          strtolower((string) ($action['attack_type'] ?? $action['type'] ?? '')),
          ['ranged', 'ranged_strike'],
          TRUE
        ),
      'physical_attack_would_reduce_to_zero_hp' =>
        $target_id === $reactor_id
        && !empty($action['would_reduce_to_zero_hp']),
      'your_turn_ends_while_non_critical_failed_mental_save' =>
        $reactor_id === $actor_id
        && strtolower((string) ($action['type'] ?? '')) === 'turn_end'
        && !empty($action['mental_effect_active']),
      'would_be_hit_or_targeted_or_in_area' =>
        $reactor_id === $target_id
        || $reactor_id === $actor_id,
      'become_hidden_from_all_or_undetected' =>
        $reactor_id === $actor_id
        && in_array(
          strtolower((string) ($action['detection_state'] ?? '')),
          ['hidden', 'undetected'],
          TRUE
        ),
      'you_reduce_creature_to_zero_hp' =>
        $reactor_id === $actor_id
        && strtolower((string) ($action['type'] ?? '')) === 'damage'
        && !empty($action['target_defeated']),
      'creature_in_reach_hit_by_ally_melee_attack' =>
        $actor_id !== $reactor_id
        && $this->isInReach($reactor, $target_id, $encounter)
        && in_array($degree, ['success', 'critical_success'], TRUE)
        && strtolower((string) ($action['type'] ?? '')) === 'strike',
      'attack_targeting_you_fails_or_critically_fails' =>
        $target_id === $reactor_id
        && in_array($degree, ['failure', 'critical_failure'], TRUE),
      'adjacent_enemy_begins_reaction' =>
        strtolower((string) ($action['type'] ?? '')) === 'reaction'
        && $this->isInReach($reactor, $actor_id, $encounter),
      'enemy_attack_hits_you_or_you_fail_save' =>
        $reactor_id === $target_id
        && (
          in_array($degree, ['success', 'critical_success'], TRUE)
          || in_array($degree, ['failure', 'critical_failure'], TRUE)
        ),
      'creature_in_reach_succeeds_or_crits_against_you' =>
        $target_id === $reactor_id
        && in_array($degree, ['success', 'critical_success'], TRUE)
        && $this->isInReach($reactor, $actor_id, $encounter)
        && !empty($this->decodeEntityRef($reactor)['rage_state']['come_and_get_me']),
      default => FALSE,
    };
  }

  private function processCounterPerformance(
    int $participant_id,
    array $trigger_action,
    int $encounter_id
  ): array {
    $encounter = $this->store->loadEncounter($encounter_id);
    if (!is_array($encounter)) {
      throw new \RuntimeException(
        'Counter Performance encounter is unavailable.'
      );
    }
    $performer = NULL;
    $target = $this->findActionTargetParticipant(
      $encounter,
      $trigger_action
    );
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if ((int) ($participant['id'] ?? 0) === $participant_id) {
        $performer = $participant;
        break;
      }
    }
    if (!is_array($performer) || !is_array($target)) {
      throw new \RuntimeException(
        'Counter Performance performer or save target is unavailable.'
      );
    }
    $entity = $this->decodeEntityRef($performer);
    $performance_bonus = $entity['performance_bonus']
      ?? $entity['skill_modifiers']['performance']
      ?? $entity['skills']['performance']['modifier']
      ?? $entity['skills']['Performance']['modifier']
      ?? NULL;
    if (!is_numeric($performance_bonus)) {
      throw new \RuntimeException(
        'Counter Performance requires a canonical Performance modifier.'
      );
    }
    $roll = $this->numberGeneration->rollPathfinderDie(
      20,
      NULL,
      'counter_performance'
    );
    $total = $roll
      + (int) $performance_bonus
      + (int) ($trigger_action['reaction_check_modifier'] ?? 0);
    $target_entity = $this->decodeEntityRef($target);
    $target_entity['pending_saving_throw_replacement'] = [
      'source' => 'counter_performance',
      'save_type' => strtolower((string) (
        $trigger_action['save_type'] ?? ''
      )),
      'spell_id' => (string) ($trigger_action['spell_id'] ?? ''),
      'roll' => $roll,
      'total' => $total,
      'performance_type' => in_array(
        'auditory',
        array_map(
          'strtolower',
          (array) ($trigger_action['traits'] ?? [])
        ),
        TRUE
      ) ? 'auditory' : 'visual',
    ];
    $this->store->updateParticipant(
      (int) ($target['id'] ?? 0),
      ['entity_ref' => json_encode(
        $target_entity,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
      )]
    );
    return [
      'type' => 'counter_performance',
      'performance_roll' => $roll,
      'performance_bonus' => (int) $performance_bonus,
      'performance_total' => $total,
      'protected_target_entity_ref' => (string) (
        $target['entity_id'] ?? $target['id'] ?? ''
      ),
      'save_type' => strtolower((string) (
        $trigger_action['save_type'] ?? ''
      )),
    ];
  }

  /**
   * Execute the cause-selected Champion reaction.
   *
   * @return array<string, mixed>
   */
  protected function processChampionReaction(
    array $reactor,
    array $trigger_action,
    int $encounter_id
  ): array {
    $entity_ref = $this->decodeEntityRef($reactor);
    if (!is_array($entity_ref['champion_state'] ?? NULL)) {
      $entity_ref = $this->championRuntime->initialize($entity_ref);
    }
    $resolution = $this->championRuntime->resolveReaction(
      $entity_ref,
      $trigger_action + [
        'enemy_in_reach' => $this->isInReach(
          $reactor,
          (int) ($trigger_action['actor_id'] ?? 0),
          $this->store->loadEncounter($encounter_id) ?? []
        ),
        'weight_of_guilt' => !empty(
          $entity_ref['features']['featEffects']['feat_overrides']['weight-of-guilt']
        ),
        'movement_ignores' => (array) (
          $entity_ref['features']['featEffects']['feat_overrides']['unimpeded-step']['ally_step_ignores']
          ?? []
        ),
      ]
    );
    $oath_override = $this->resolveChampionOathOverride(
      $entity_ref,
      (array) ($trigger_action['target_traits'] ?? $trigger_action['actor_traits'] ?? [])
    );
    if (is_array($oath_override)) {
      $level = max(1, (int) (
        $entity_ref['level'] ?? $entity_ref['basicInfo']['level'] ?? 1
      ));
      $oath_resistance = 7 + $level;
      $resolution['resistance'] = max(
        (int) ($resolution['resistance'] ?? 0),
        $oath_resistance
      );
      $resolution['ally_damage_prevented'] = min(
        max(0, (int) ($trigger_action['damage'] ?? 0)),
        $oath_resistance
      );
      $resolution['oath'] = (string) (
        $oath_override['target_trait'] ?? ''
      );
    }
    if (($resolution['reaction_id'] ?? '') === 'retributive-strike'
      && !empty(
        $entity_ref['features']['featEffects']['feat_overrides']['ranged-reprisal']
      )) {
      $resolution['strike_allowed'] = TRUE;
      $resolution['strike_mode'] = !empty($trigger_action['enemy_in_reach'])
        ? 'melee'
        : 'ranged';
    }
    $prevented = (int) ($resolution['ally_damage_prevented'] ?? 0);
    $ally_id = (int) ($trigger_action['target_id'] ?? 0);
    if ($prevented > 0 && $ally_id > 0) {
      $resolution['ally_healing'] = $this->applyReactionHealingBatch(
        (int) $reactor['id'],
        $ally_id,
        $encounter_id,
        $prevented,
        'champion-reaction'
      );
    }
    if (($resolution['reaction_id'] ?? '') === 'retributive-strike'
      && !empty($resolution['strike_allowed'])) {
      $resolution['strike'] = $this->processAttackOfOpportunity(
        (int) $reactor['id'],
        $trigger_action,
        (int) ($trigger_action['actor_id'] ?? 0),
        $encounter_id
      );
      if (is_array($oath_override)
        && in_array($resolution['strike']['degree'] ?? '', ['success', 'critical_success'], TRUE)) {
        $bonus = (int) ($oath_override['champion_reaction_damage_bonus'] ?? 0);
        $bonus = max(1, (int) floor($bonus));
        if ($bonus > 0) {
          $resolution['oath_damage'] = $this->applyReactionDamageBatch(
            (int) $reactor['id'],
            (int) ($trigger_action['actor_id'] ?? 0),
            $encounter_id,
            $bonus,
            'good',
            'champion-oath-reaction'
          );
        }
      }
      $divine_smite = $entity_ref['features']['featEffects']['feat_overrides']['divine-smite'] ?? NULL;
      if (is_array($divine_smite)
        && in_array($resolution['strike']['degree'] ?? '', ['success', 'critical_success'], TRUE)) {
        $charisma = (int) (
          $entity_ref['abilities']['charisma']
          ?? $entity_ref['abilities']['cha']
          ?? 10
        );
        $persistent = max(0, (int) floor(($charisma - 10) / 2));
        if ($persistent > 0) {
          $this->applyReactionMutationBatch(
            (int) $reactor['id'],
            (int) ($trigger_action['actor_id'] ?? 0),
            $encounter_id,
            [[
              'kind' => 'persistent_damage',
              'condition' => 'persistent_damage_good',
              'damage_type' => 'good',
              'amount' => $persistent,
              'duration' => 'persistent',
              'source' => ['action_id' => 'divine-smite'],
            ]],
            'divine-smite'
          );
          $resolution['divine_smite_persistent_good'] = $persistent;
        }
      }
      $instrument = $entity_ref['features']['featEffects']['feat_overrides']['instrument-of-zeal'] ?? NULL;
      if (is_array($instrument)
        && ($resolution['strike']['degree'] ?? '') === 'critical_success') {
        $extra_damage = $this->resolveWeaponDamage($reactor);
        $instrument_application = $this->applyReactionMutationBatch(
          (int) $reactor['id'],
          (int) ($trigger_action['actor_id'] ?? 0),
          $encounter_id,
          [
            [
              'kind' => 'damage',
              'delivery' => 'reaction',
              'components' => [[
                'amount' => $extra_damage,
                'damage_type' => 'physical',
              ]],
              'source' => ['action_id' => 'instrument-of-zeal'],
            ],
            [
              'kind' => 'condition_apply',
              'condition' => 'slowed',
              'value' => 1,
              'duration' => ['type' => 'rounds', 'remaining' => 1],
              'source' => ['action_id' => 'instrument-of-zeal'],
            ],
          ],
          'instrument-of-zeal'
        );
        $resolution['instrument_of_zeal_damage'] =
          $instrument_application['target_results'][0]['mutations'][0]
          ?? [];
      }
    }
    $enemy_condition_mutations = [];
    foreach ((array) ($resolution['enemy_conditions'] ?? []) as $condition) {
      if (!is_array($condition)) {
        continue;
      }
      $enemy_condition_mutations[] = [
        'kind' => 'condition_apply',
        'condition' => (string) $condition['condition'],
        'value' => (int) ($condition['value'] ?? 0),
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'source' => ['action_id' => 'glimpse-of-redemption'],
      ];
    }
    if ($enemy_condition_mutations !== []) {
      $this->applyReactionMutationBatch(
        (int) $reactor['id'],
        (int) ($trigger_action['actor_id'] ?? 0),
        $encounter_id,
        $enemy_condition_mutations,
        'glimpse-of-redemption'
      );
    }
    if (is_array($resolution['ally_healing'] ?? NULL)) {
      $resolution['post_reaction_effects'][] = [
        'effect' => 'ally_damage_prevention',
        'participant_id' => $ally_id,
        'amount' => $prevented,
      ];
    }
    if (!empty($resolution['free_step'])) {
      $ally_ref = (string) (
        $trigger_action['target_entity_id']
        ?? $trigger_action['target_id']
        ?? ''
      );
      $resolution['post_reaction_effects'][] = [
        'effect' => 'forced_movement',
        'source_entity_ref' => $ally_ref,
        'target_entity_ref' => $ally_ref,
        'maximum_mode' => !empty(
          $entity_ref['features']['featEffects']['feat_overrides']['liberating-stride']
        ) ? 'half_speed' : 'step',
        'movement_ignores' => (array) (
          $entity_ref['features']['featEffects']['feat_overrides']['unimpeded-step']['ally_step_ignores']
          ?? []
        ),
        'action_cost' => 0,
      ];
    }
    return $resolution;
  }

  /**
   * Match the Champion 15-foot ally-protection trigger.
   */
  protected function isChampionReactionTrigger(
    array $reactor,
    array $action,
    int $actor_id,
    array $encounter
  ): bool {
    $ally_id = (int) ($action['target_id'] ?? 0);
    if ($ally_id <= 0 || $ally_id === (int) ($reactor['id'] ?? 0)) {
      return FALSE;
    }
    $ally = NULL;
    $enemy = NULL;
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if ((int) ($participant['id'] ?? 0) === $ally_id) {
        $ally = $participant;
      }
      if ((int) ($participant['id'] ?? 0) === $actor_id) {
        $enemy = $participant;
      }
    }
    if (!is_array($ally) || !is_array($enemy)
      || strtolower((string) ($ally['team'] ?? '')) !==
        strtolower((string) ($reactor['team'] ?? ''))) {
      return FALSE;
    }
    $type = strtolower((string) ($action['type'] ?? ''));
    $cause = strtolower((string) (
      $this->decodeEntityRef($reactor)['champion_state']['cause']
      ?? $this->decodeEntityRef($reactor)['subclass']
      ?? $this->decodeEntityRef($reactor)['basicInfo']['subclass']
      ?? ''
    ));
    if ($cause === 'liberator') {
      if (!in_array($type, ['grapple', 'grab', 'damage'], TRUE)) {
        return FALSE;
      }
    }
    elseif (!in_array($type, ['damage', 'strike'], TRUE)) {
      return FALSE;
    }
    return $this->isWithinFeet($reactor, $ally, 15);
  }

  /**
   * Resolve a matching Oath override from the Champion effect envelope.
   *
   * @return array<string, mixed>|null
   */
  protected function resolveChampionOathOverride(array $entity_ref, array $target_traits): ?array {
    $traits = array_map(
      'strtolower',
      array_map('strval', $target_traits)
    );
    foreach ((array) (
      $entity_ref['features']['featEffects']['feat_overrides'] ?? []
    ) as $override) {
      if (!is_array($override)
        || empty($override['oath'])
        || !in_array(
          strtolower((string) ($override['target_trait'] ?? '')),
          $traits,
          TRUE
        )) {
        continue;
      }
      return $override;
    }
    return NULL;
  }

  /**
   * Check a 5-foot-hex-grid range between participants.
   */
  protected function isWithinFeet(array $a, array $b, int $feet): bool {
    $a_h3 = strtolower(trim((string) ($a['position_h3'] ?? '')));
    $b_h3 = strtolower(trim((string) ($b['position_h3'] ?? '')));
    if ($a_h3 === '' || $b_h3 === '') {
      throw new \RuntimeException('Reaction range requires canonical H3 positions.');
    }
    return H3SpatialHelper::h3GridDistance($a_h3, $b_h3) * 5 <= $feet;
  }

  /**
   * Find a participant inside an already-loaded encounter.
   */
  protected function findParticipantInEncounter(
    array $encounter,
    int $participant_id
  ): ?array {
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if (is_array($participant)
        && (int) ($participant['id'] ?? 0) === $participant_id) {
        return $participant;
      }
    }
    return NULL;
  }

  /**
   * Resolve Rage damage for a participant used by reaction Strikes.
   */
  protected function resolveRageBonus(array $entity_ref): int {
    $state = is_array($entity_ref['rage_state'] ?? NULL)
      ? $entity_ref['rage_state']
      : [];
    if (empty($state['active'])) {
      return 0;
    }
    $level = max(1, (int) ($entity_ref['level'] ?? $entity_ref['character_level'] ?? 1));
    $instinct = strtolower((string) ($state['instinct'] ?? ''));
    if ($level >= 15) {
      return match ($instinct) {
        'animal', 'fury' => 12,
        'dragon' => 16,
        'giant' => 18,
        'spirit' => 13,
        default => 12,
      };
    }
    if ($level >= 7) {
      return match ($instinct) {
        'animal' => 5,
        'dragon' => 8,
        'fury' => 6,
        'giant' => 10,
        'spirit' => 7,
        default => 5,
      };
    }
    return match ($instinct) {
      'dragon' => 4,
      'spirit' => 3,
      default => 2,
    };
  }

  /**
   * Check generic active-state requirements projected on a reaction action.
   */
  protected function hasReactionRequirement(array $reactor, array $reaction): bool {
    $requirements = is_array($reaction['requirements'] ?? NULL)
      ? $reaction['requirements']
      : [];
    $required_parry = (string) (
      $requirements['active_stance']
      ?? $requirements['active_parry']
      ?? ''
    );
    if ($required_parry === '') {
      return TRUE;
    }
    $entity_ref = $this->decodeEntityRef($reactor);
    foreach ((array) ($entity_ref['active_defense_bonuses'] ?? []) as $bonus) {
      if (strtolower((string) ($bonus['source'] ?? '')) === strtolower($required_parry)) {
        return TRUE;
      }
    }
    foreach ((array) ($entity_ref['stance_state']['active_stances'] ?? []) as $stance) {
      if (strtolower((string) ($stance['stance_id'] ?? '')) === strtolower($required_parry)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Check Guardian's Deflection's ally/team, reach, and outcome contract.
   */
  protected function isDeflectionTrigger(
    array $reactor,
    int $target_id,
    int $actor_id,
    string $degree,
    array $encounter
  ): bool {
    if (!in_array($degree, ['hit', 'success', 'critical_success'], TRUE) || $target_id <= 0) {
      return FALSE;
    }
    $target = NULL;
    $attacker = NULL;
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if ((int) ($participant['id'] ?? 0) === $target_id) {
        $target = $participant;
      }
      if ((int) ($participant['id'] ?? 0) === $actor_id) {
        $attacker = $participant;
      }
    }
    if (!is_array($target) || (int) ($target['id'] ?? 0) === (int) ($reactor['id'] ?? 0)) {
      return FALSE;
    }
    if ((string) ($target['team'] ?? '') !== (string) ($reactor['team'] ?? '')) {
      return FALSE;
    }
    if (is_array($attacker) && (string) ($attacker['team'] ?? '') === (string) ($reactor['team'] ?? '')) {
      return FALSE;
    }
    return $this->isInReach($reactor, $target_id, $encounter);
  }

  /**
   * Check a canonical active stance without inventing a class-specific state.
   */
  protected function hasActiveStance(array $participant, string $stance_id): bool {
    $entity_ref = $this->decodeEntityRef($participant);
    $active = $entity_ref['stance_state']['active_stances'] ?? [];
    foreach (is_array($active) ? $active : [] as $stance) {
      if (is_array($stance)
        && strtolower((string) ($stance['stance_id'] ?? '')) === strtolower($stance_id)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Resolve shield stats from participant entity_ref.
   *
   * @param array $participant
   * @return array ['hardness' => int, 'hp' => int, 'bt' => int]
   */
  protected function resolveShieldStats(array $participant): array {
    $entity_ref = $this->decodeEntityRef($participant);
    $shield = $entity_ref['shield'] ?? [];
    $ac_bonus = (int) ($shield['ac_bonus'] ?? $shield['shield_bonus'] ?? 2);
    $hardness = (int) ($shield['hardness'] ?? 3);
    $hp = (int) ($shield['hp'] ?? $shield['current_hp'] ?? 12);
    $bt = (int) ($shield['bt'] ?? $shield['broken_threshold'] ?? 6);
    $shield_ally = in_array(
      'shield',
      (array) ($entity_ref['champion_state']['divine_allies'] ?? []),
      TRUE
    );
    if ($shield_ally) {
      $hardness += 2;
      $hp = (int) floor($hp * 1.5);
      $bt = (int) floor($bt * 1.5);
    }
    if (!empty(
      $entity_ref['features']['featEffects']['feat_overrides']['shield-paragon']
    )) {
      $hp *= 2;
      $bt *= 2;
    }
    return [
      'hardness' => $hardness,
      'hp' => $hp,
      'bt' => $bt,
      'ac_bonus' => $ac_bonus,
    ];
  }

  /**
   * Check if a participant is holding an intact shield.
   */
  protected function hasHeldShield(array $participant): bool {
    $shield = $this->decodeEntityRef($participant)['shield'] ?? NULL;
    return is_array($shield)
      && !empty($shield)
      && empty($shield['broken'])
      && empty($shield['destroyed'])
      && (int) ($shield['hp'] ?? $shield['current_hp'] ?? 1) > 0;
  }

  /**
   * Check if actor is within melee reach of the reactor.
   *
   * Uses H3 grid distance. Default reach = 1 hex (5ft).
   *
   * @param array $reactor
   * @param int $actor_id
   * @param array $encounter
   * @return bool
   */
  protected function isInReach(array $reactor, int $actor_id, array $encounter): bool {
    $actor = NULL;
    foreach ($encounter['participants'] as $p) {
      if ((int) $p['id'] === $actor_id) {
        $actor = $p;
        break;
      }
    }

    if (!$actor) {
      return FALSE;
    }

    $reactor_h3 = strtolower(trim((string) ($reactor['position_h3'] ?? '')));
    $actor_h3 = strtolower(trim((string) ($actor['position_h3'] ?? '')));
    if ($reactor_h3 === '' || $actor_h3 === '') {
      throw new \RuntimeException('Melee reach requires canonical H3 positions.');
    }
    $distance = H3SpatialHelper::h3GridDistance($reactor_h3, $actor_h3);
    $entity_ref = $this->decodeEntityRef($reactor);
    $reach = (int) ($entity_ref['reach'] ?? 1);

    return $distance <= $reach;
  }

  /**
   * Hex distance between two axial coordinates.
   */
  protected function hexDistance(int $q1, int $r1, int $q2, int $r2): int {
    $dq = abs($q1 - $q2);
    $dr = abs($r1 - $r2);
    $ds = abs((-$q1 - $r1) - (-$q2 - $r2));
    return (int) (($dq + $dr + $ds) / 2);
  }

  /**
   * Resolve attack bonus for a participant (from entity_ref).
   *
   * @param array $participant
   * @return int
   */
  protected function resolveAttackBonus(array $participant): int {
    $entity_ref = $this->decodeEntityRef($participant);
    return (int) ($entity_ref['attack_bonus'] ?? $entity_ref['melee_attack'] ?? 0);
  }

  /**
   * Resolve base weapon damage for AoO strikes.
   *
   * @param array $participant
   * @return int
   */
  protected function resolveWeaponDamage(array $participant): int {
    $entity_ref = $this->decodeEntityRef($participant);

    // Try to roll damage dice if specified.
    $dice = $entity_ref['damage_dice'] ?? $entity_ref['melee_damage'] ?? NULL;
    if ($dice && is_string($dice)) {
      try {
        $result = $this->numberGeneration->rollNotation($dice);
        return (int) $result['total'];
      }
      catch (\Exception $e) {
        // Fall through to static damage.
      }
    }

    return (int) ($entity_ref['damage'] ?? $entity_ref['base_damage'] ?? 4);
  }

  /**
   * Infer action traits from action type.
   *
   * @param string $action_type
   * @return string[]
   */
  protected function inferTraitsFromAction(string $action_type): array {
    $map = [
      'stride' => ['move'],
      'step' => ['move'],
      'crawl' => ['move'],
      'fly' => ['move'],
      'swim' => ['move'],
      'tumble_through' => ['move'],
      'interact' => ['manipulate'],
      'draw_weapon' => ['manipulate'],
      'reload' => ['manipulate'],
      'drink_potion' => ['manipulate'],
      'activate_item' => ['manipulate'],
      'cast_spell' => ['manipulate', 'concentrate'],
      'recall_knowledge' => ['concentrate'],
      'seek' => ['concentrate'],
    ];

    return $map[$action_type] ?? [];
  }

  /**
   * Recalculate an incoming attack result after a defensive AC bonus.
   *
   * @param array<string, mixed> $action
   *
   * @return array{adjusted_degree:string,damage_restored:int}
   */
  protected function resolveIncomingAttackDefenseAdjustment(
    array $action,
    int $ac_bonus
  ): array {
    $original_degree = strtolower((string) (
      $action['degree'] ?? $action['outcome'] ?? ''
    ));
    $adjusted_degree = (new CombatCalculator())->calculateDegreeOfSuccess(
      (int) ($action['total'] ?? 0),
      (int) ($action['target_ac'] ?? 0) + $ac_bonus,
      (int) ($action['roll'] ?? 10)
    );
    $damage = max(0, (int) ($action['damage'] ?? 0));
    $damage_restored = 0;
    if (in_array($adjusted_degree, ['failure', 'critical_failure'], TRUE)) {
      $damage_restored = $damage;
    }
    elseif ($original_degree === 'critical_success'
      && $adjusted_degree === 'success') {
      $damage_restored = (int) ceil($damage / 2);
    }
    return [
      'adjusted_degree' => $adjusted_degree,
      'damage_restored' => $damage_restored,
    ];
  }

  /**
   * Resolve the current Reactive Strike trigger set.
   *
   * @param array<string, mixed> $action
   * @param array<int, string> $action_traits
   *
   * @return array<int, string>
   */
  protected function resolveReactiveStrikeTriggers(array $action, array $action_traits): array {
    $triggers = array_values(array_intersect(
      $action_traits,
      self::REACTIVE_STRIKE_TRIGGERS
    ));
    $attack_type = strtolower((string) (
      $action['attack_type']
      ?? $action['range_type']
      ?? ''
    ));
    if ($attack_type === 'ranged'
      || in_array(
        strtolower((string) ($action['type'] ?? '')),
        ['ranged', 'ranged_attack', 'ranged_strike'],
        TRUE
      )) {
      $triggers[] = 'ranged_attack';
    }
    return array_values(array_unique($triggers));
  }

  /**
   * Update shield HP in participant entity_ref JSON.
   *
   * @param array $participant
   * @param int $new_hp
   */
  protected function updateShieldHP(array $participant, int $new_hp): void {
    $entity_ref = $this->decodeEntityRef($participant);
    if (!isset($entity_ref['shield'])) {
      $entity_ref['shield'] = [];
    }
    $entity_ref['shield']['hp'] = $new_hp;
    $entity_ref['shield']['current_hp'] = $new_hp;

    if (isset($entity_ref['shield']['bt']) && $new_hp <= (int) $entity_ref['shield']['bt']) {
      $entity_ref['shield']['broken'] = TRUE;
    }

    $this->database->update('combat_participants')
      ->fields([
        'entity_ref' => json_encode($entity_ref),
        'updated' => time(),
      ])
      ->condition('id', (int) $participant['id'])
      ->execute();
  }

  /**
   * Decode entity_ref JSON from participant.
   *
   * @param array $participant
   * @return array
   */
  protected function decodeEntityRef(array $participant): array {
    $ref = $participant['entity_ref'] ?? NULL;
    if ($ref && is_string($ref)) {
      $decoded = json_decode($ref, TRUE);
      return is_array($decoded) ? $decoded : [];
    }
    return is_array($ref) ? $ref : [];
  }

}
