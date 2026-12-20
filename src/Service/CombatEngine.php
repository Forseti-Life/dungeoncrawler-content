<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\Calculator;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\AfflictionManager;
use Drupal\dungeoncrawler_content\Service\RelationshipAttitudeService;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\RelationshipsActorIdentityResolverService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Combat Engine service - Main orchestrator for combat operations.
 *
 * Coordinates encounter lifecycle, round management, and turn management.
 * @see /docs/dungeoncrawler/issues/issue-4-combat-encounter-system-design.md
 */
class CombatEngine {

  private const ENCOUNTER_SURVIVOR_PAIR_LIMIT = 20;
  private const ENCOUNTER_SAME_SIDE_DELTA = 20;
  private const ENCOUNTER_OPPOSITE_SIDE_DELTA = -20;
  private const ENCOUNTER_INSTITUTION_DELTA = 12;

  // REQ 2276: Detection states per perceiver.
  const DETECTION_STATE_OBSERVED   = 'observed';
  const DETECTION_STATE_HIDDEN     = 'hidden';
  const DETECTION_STATE_UNDETECTED = 'undetected';
  const DETECTION_STATE_UNNOTICED  = 'unnoticed';

  // REQ 2267: Sense precision levels → detection state cap.
  const SENSE_PRECISION_PRECISE    = 'precise';
  const SENSE_PRECISION_IMPRECISE  = 'imprecise';
  const SENSE_PRECISION_VAGUE      = 'vague';

  // REQ 2268: Default senses for all creatures.
  const DEFAULT_SENSES = [
    'vision'  => self::SENSE_PRECISION_PRECISE,
    'hearing' => self::SENSE_PRECISION_IMPRECISE,
    'smell'   => self::SENSE_PRECISION_VAGUE,
  ];

  // REQ 2274: Light levels.
  const LIGHT_BRIGHT = 'bright';
  const LIGHT_DIM    = 'dim';
  const LIGHT_DARK   = 'dark';

  /**
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\CombatEncounterStore
   */
  protected $store;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\HPManager
   */
  protected $hpManager;
  protected $numberGeneration;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\CombatCalculator
   */
  protected $combatCalculator;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\Calculator
   */
  protected $calculator;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\ConditionManager
   */
  protected $conditionManager;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\MovementResolverService|null
   */
  protected ?MovementResolverService $movementResolver;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\AfflictionManager|null
   */
  protected ?AfflictionManager $afflictionManager;
  protected ?RelationshipAttitudeService $relationshipAttitudeService;
  protected ?InstitutionMembershipService $institutionMembershipService;
  protected ?RelationshipsActorIdentityResolverService $relationshipsActorIdentityResolver;
  protected ?AttackModifierResolverService $attackModifierResolver;
  protected ?EffectApplicationService $effectApplication;
  protected ?EffectRollModifierService $effectRollModifier;
  protected ?EffectLifecycleService $effectLifecycle;
  protected ?CombatEffectModifierService $combatEffectModifier;
  protected ?TransientCampaignItemService $transientCampaignItems;
  protected SensoryPerceptionService $sensoryPerception;

  public function __construct(Connection $database, CombatEncounterStore $store, HPManager $hp_manager, NumberGenerationService $number_generation, CombatCalculator $combat_calculator = NULL, Calculator $calculator = NULL, ConditionManager $condition_manager = NULL, MovementResolverService $movement_resolver = NULL, AfflictionManager $affliction_manager = NULL, ?RelationshipAttitudeService $relationship_attitude_service = NULL, ?InstitutionMembershipService $institution_membership_service = NULL, ?RelationshipsActorIdentityResolverService $relationships_actor_identity_resolver = NULL, ?AttackModifierResolverService $attack_modifier_resolver = NULL, protected ?StorylineManagerService $storylineManager = NULL, ?EffectApplicationService $effectApplication = NULL, ?EffectRollModifierService $effectRollModifier = NULL, ?EffectLifecycleService $effectLifecycle = NULL, ?CombatEffectModifierService $combatEffectModifier = NULL, ?TransientCampaignItemService $transientCampaignItems = NULL, ?SensoryPerceptionService $sensoryPerception = NULL) {
    $this->database = $database;
    $this->store = $store;
    $this->hpManager = $hp_manager;
    $this->numberGeneration = $number_generation;
    $this->combatCalculator = $combat_calculator ?? new CombatCalculator();
    $this->calculator = $calculator ?? new Calculator($this->numberGeneration, $this->combatCalculator);
    $this->conditionManager = $condition_manager;
    $this->movementResolver = $movement_resolver;
    $this->afflictionManager = $affliction_manager;
    $this->relationshipAttitudeService = $relationship_attitude_service;
    $this->institutionMembershipService = $institution_membership_service;
    $this->relationshipsActorIdentityResolver = $relationships_actor_identity_resolver;
    $this->attackModifierResolver = $attack_modifier_resolver ?? new AttackModifierResolverService($movement_resolver, $condition_manager);
    $this->effectApplication = $effectApplication;
    $this->effectRollModifier = $effectRollModifier;
    $this->effectLifecycle = $effectLifecycle;
    $this->combatEffectModifier = $combatEffectModifier;
    $this->transientCampaignItems = $transientCampaignItems;
    $this->sensoryPerception = $sensoryPerception
      ?? new SensoryPerceptionService($combatEffectModifier);
  }

  /**
   * Create new combat encounter and insert participants.
   */
  public function createEncounter($campaign_id, $encounter_name, array $participants, array $settings = []) {
    $room_id = $settings['room_id'] ?? (is_string($encounter_name) ? $encounter_name : NULL);
    $map_id = trim((string) ($settings['map_id'] ?? $settings['dungeon_id'] ?? ''));
    return $this->store->createEncounter($campaign_id, $room_id, $participants, $map_id !== '' ? $map_id : NULL);
  }

  /**
   * Start combat encounter: auto-roll or apply custom initiatives, activate, and start round 1.
   *
   * Initiative = d20 + perception modifier for any participant without a custom initiative.
   * Ties are broken by perception modifier (higher wins), then arbitrarily by participant ID.
   */
  public function startEncounter($encounter_id, array $custom_initiatives = []) {
    $encounter = $this->store->loadEncounter((int) $encounter_id);
    if (!$encounter) {
      return ['status' => 'error', 'message' => 'Encounter not found'];
    }

    foreach ($encounter['participants'] as $participant) {
      $pid = (int) $participant['id'];
      if (isset($custom_initiatives[$pid])) {
        $this->store->updateParticipant($pid, ['initiative' => (int) $custom_initiatives[$pid]]);
      }
      else {
        // Auto-roll: Perception check = d20 + perception modifier.
        // Perception modifier is stored in entity_ref JSON or defaults to 0.
        $perception_mod = $this->resolvePerceptionModifier($participant);
        $roll = $this->numberGeneration->rollPathfinderDie(20);
        $initiative_effect_modifier = 0;
        if ($this->combatEffectModifier !== NULL) {
          $initiative_effect_modifier = (int) (
            $this->combatEffectModifier->resolve(
              (string) (
                $participant['entity_id'] ?? $participant['id'] ?? ''
              ),
              'initiative'
            )['value'] ?? 0
          );
        }
        $initiative = $roll
          + $perception_mod
          + $initiative_effect_modifier;
        $this->store->updateParticipant($pid, [
          'initiative' => $initiative,
          'initiative_roll' => $roll,
        ]);
      }
    }

    $updated = $this->store->loadEncounter((int) $encounter_id)
      ?: $encounter;
    foreach ((array) ($updated['participants'] ?? []) as $participant) {
      $entity = $this->decodeParticipantEntityRef($participant);
      if (!is_array($entity)
        || strtolower((string) (
          $entity['basicInfo']['class'] ?? $entity['class'] ?? ''
        )) !== 'rogue') {
        continue;
      }
      $initiative_skill = strtolower((string) (
        $entity['initiative_skill']
        ?? $participant['initiative_skill']
        ?? ''
      ));
      if (!in_array($initiative_skill, ['deception', 'stealth'], TRUE)) {
        continue;
      }
      $entity = (new RogueRuntimeService($this->numberGeneration))
        ->setSurpriseAttackTargets(
          $entity,
          array_values(array_map(
            static fn(array $target): string => (string) (
              $target['entity_id'] ?? $target['id'] ?? ''
            ),
            array_filter(
              (array) ($updated['participants'] ?? []),
              static fn(array $target): bool =>
                strtolower((string) ($target['team'] ?? '')) !==
                strtolower((string) ($participant['team'] ?? ''))
                && !empty($target['entity_id'] ?? $target['id'])
            )
          )),
          1
        );
      $this->store->updateParticipant(
        (int) $participant['id'],
        ['entity_ref' => json_encode(
          $entity,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )]
      );
    }

    $this->store->updateEncounter((int) $encounter_id, [
      'status' => 'active',
      'current_round' => 1,
      'turn_index' => 0,
    ]);

    $state = $this->startRound((int) $encounter_id, 1);
    return ['status' => 'ok', 'encounter' => $state];
  }

  /**
   * Begin a new round: sort initiative order, reset action economy, and set turn_index to 0.
   *
   * Sort: descending initiative. Ties: higher perception modifier wins; then lower participant ID.
   */
  public function startRound($encounter_id, $round_number) {
    $encounter = $this->store->loadEncounter((int) $encounter_id);
    if (!$encounter) {
      return ['status' => 'error', 'message' => 'Encounter not found'];
    }

    $participants = $encounter['participants'];

    foreach ($participants as $participant) {
      $this->store->updateParticipant((int) $participant['id'], [
        'actions_remaining' => 3,
        'attacks_this_turn' => 0,
      ]);
    }

    // REQ 2286: Each combat round = 6 seconds of in-world time (derived: round × 6).
    $in_world_seconds = (int) $round_number * 6;

    $this->store->updateEncounter((int) $encounter_id, [
      'current_round' => (int) $round_number,
      'turn_index'    => 0,
    ]);

    $encounter_state = $this->store->loadEncounter((int) $encounter_id) ?: [];
    $encounter_state['in_world_seconds'] = $in_world_seconds;
    return $encounter_state;
  }

  /**
   * End round and advance to the next.
   */
  public function endRound($encounter_id) {
    $encounter = $this->store->loadEncounter((int) $encounter_id);
    if (!$encounter) {
      return ['status' => 'error', 'message' => 'Encounter not found'];
    }

    $next_round = ((int) ($encounter['current_round'] ?? 1)) + 1;
    $state = $this->startRound((int) $encounter_id, $next_round);

    return [
      'status' => 'ok',
      'next_round' => $next_round,
      'encounter' => $state,
    ];
  }

  /**
   * Start participant's turn.
   */
  public function startTurn($encounter_id, $participant_id) {
    $encounter = $this->store->loadEncounter((int) $encounter_id);
    if (!$encounter) {
      return ['status' => 'error', 'message' => 'Encounter not found'];
    }

    $turn_index = (int) ($encounter['turn_index'] ?? 0);
    $participants = $encounter['participants'] ?? [];
    $current = $participants[$turn_index] ?? NULL;

    if (!$current || (int) $current['id'] !== (int) $participant_id) {
      return ['status' => 'error', 'message' => 'Not this participant\'s turn'];
    }

    // Req 2185: Adjust base action count for quickened/slowed/stunned conditions.
    $base_actions = 3;
    $pid = (int) $participant_id;
    $eid = (int) $encounter_id;
    $turn_target_id = (string) ($current['entity_id'] ?? $pid);
    if ($this->transientCampaignItems !== NULL) {
      $campaign_id = (int) ($encounter['campaign_id'] ?? 0);
      $this->transientCampaignItems->expireElapsed(
        $campaign_id > 0 ? $campaign_id : NULL
      );
    }
    if ($this->effectLifecycle !== NULL) {
      $this->effectLifecycle->expireElapsedTargetEffects();
      $this->effectLifecycle->expireTargetEffectsForTrigger(
        'participant',
        $turn_target_id,
        'start_of_turn'
      );
      $this->effectLifecycle->expireSourceEffectsForTrigger(
        $turn_target_id,
        'start_of_turn'
      );
    }

    if ($this->conditionManager) {
      // Quickened: +1 action.
      if ($this->conditionManager->hasCondition($pid, 'quickened', $eid)) {
        $base_actions += 1;
      }

      // Slowed X: lose X actions.
      $slowed_value = $this->conditionManager->getConditionValue($pid, 'slowed', $eid) ?? 0;
      $base_actions = max(0, $base_actions - $slowed_value);

      // Stunned X: lose X actions at start of turn, decrement condition by actions lost.
      $stunned_value = $this->conditionManager->getConditionValue($pid, 'stunned', $eid) ?? 0;
      if ($stunned_value > 0) {
        $reduce = min($stunned_value, $base_actions);
        $base_actions = max(0, $base_actions - $reduce);
        $this->conditionManager->decrementCondition($pid, 'stunned', $eid, $reduce);
      }
    }

    $this->store->updateParticipant($pid, [
      'actions_remaining' => $base_actions,
      'attacks_this_turn' => 0,
      'reaction_available' => 1,
    ]);

    // REQ 2237: Reset diagonal movement tracking and movement_spent for new turn.
    // These live in game_state which is managed by EncounterPhaseHandler;
    // here we record participant-level attack count reset for mounted MAP merging.

    // REQ 2258: Mounted combat — rider shares MAP with mount.
    // If this participant is mounted (entity_ref.mounted_on = mount_entity_id),
    // inherit mount's attacks_this_turn to share the MAP pool.
    $participant_row = $this->database->select('combat_participants', 'p')
      ->fields('p', ['entity_ref'])
      ->condition('id', $pid)
      ->execute()
      ->fetchAssoc();
    $entity_data = $participant_row && !empty($participant_row['entity_ref'])
      ? (json_decode($participant_row['entity_ref'], TRUE) ?: [])
      : [];
    $entity_data_changed = FALSE;
    $source_entity_id = (string) (
      $entity_data['entity_id']
      ?? $entity_data['instance_id']
      ?? $entity_data['entity_instance_id']
      ?? ''
    );
    if ($source_entity_id !== '') {
      $source_turn_condition_ids = $this->database->select('combat_conditions', 'c')
        ->fields('c', ['id'])
        ->condition('encounter_id', $eid)
        ->condition('duration_type', 'until_source_turn')
        ->condition('source', 'snagging-strike:' . $source_entity_id)
        ->isNull('removed_at_round')
        ->execute()
        ->fetchCol();
      foreach ($source_turn_condition_ids as $condition_id) {
        $this->store->removeCondition((int) $condition_id, (int) ($encounter['current_round'] ?? 0));
      }
    }
    if (!empty($entity_data['flourish_used_this_turn'])) {
      $entity_data['flourish_used_this_turn'] = FALSE;
      $entity_data_changed = TRUE;
    }

    if ($participant_row) {
      $mount_entity_id = $entity_data['mounted_on'] ?? NULL;
      if ($mount_entity_id) {
        // Find mount participant in this encounter.
        $mount_participant = $this->database->select('combat_participants', 'p')
          ->fields('p', ['attacks_this_turn'])
          ->condition('entity_id', (string) $mount_entity_id)
          ->condition('encounter_id', $eid)
          ->execute()
          ->fetchAssoc();
        if ($mount_participant) {
          // REQ 2258: Share mount's attacks_this_turn as base for MAP calculation.
          $shared_attacks = (int) ($mount_participant['attacks_this_turn'] ?? 0);
          $this->store->updateParticipant($pid, [
            'attacks_this_turn' => $shared_attacks,
          ]);
          $result_attacks_this_turn = $shared_attacks;
          $base_actions = max(0, $base_actions);
        }
      }
    }

    $result = [
      'status' => 'ok',
      'participant_id' => $pid,
      'turn_state' => 'awaiting_action',
      'actions_remaining' => $base_actions,
      'reaction_available' => TRUE,
      'attacks_this_turn' => $result_attacks_this_turn ?? 0,
      'current_round' => (int) ($encounter['current_round'] ?? 1),
    ];

    // Req 2186: Trigger recovery check if participant is dying at start of turn.
    if ($this->conditionManager) {
      $dying_value = $this->conditionManager->getConditionValue($pid, 'dying', $eid) ?? 0;
      if ($dying_value > 0) {
        $result['recovery_check'] = $this->conditionManager->processDying($pid, $eid);
      }
    }

    // REQ 2177: Fast Healing — restore fast_healing HP at start of each turn.
    // REQ 2178: Regeneration — same, but prevents permanent death unless bypassed.
    if ($participant_row) {
      if ($this->combatEffectModifier !== NULL) {
        foreach ($this->combatEffectModifier
          ->resolveStartTurnDamageAuras(
            $participant_row,
            (array) ($encounter['participants'] ?? [])
          ) as $aura) {
          $payload = is_array($aura['payload'] ?? NULL)
            ? $aura['payload']
            : [];
          $formula = trim((string) (
            $payload['damage_formula'] ?? ''
          ));
          if ($formula === '') {
            throw new \UnexpectedValueException(
              'Start-turn damage aura requires a damage formula.'
            );
          }
          $rolled = $this->numberGeneration->rollNotation($formula);
          $base_damage = max(0, (int) ($rolled['total'] ?? 0));
          $will_bonus = (int) (
            $entity_data['saves']['will']
            ?? $participant_row['will_save']
            ?? 0
          );
          $natural = $this->numberGeneration->rollPathfinderDie(20);
          $degree = $this->combatCalculator
            ->calculateDegreeOfSuccess(
              $natural + $will_bonus,
              max(1, (int) ($payload['spell_dc'] ?? 10)),
              $natural
            );
          $amount = match ($degree) {
            'critical_success' => 0,
            'success' => (int) floor($base_damage / 2),
            'critical_failure' => $base_damage * 2,
            default => $base_damage,
          };
          $mutations = [];
          if ($amount > 0) {
            $mutations[] = [
              'kind' => 'damage',
              'delivery' => 'spell',
              'source' => [
                'action_id' => (string) (
                  $aura['definition_id'] ?? 'damage_aura'
                ),
              ],
              'components' => [[
                'amount' => $amount,
                'damage_type' => strtolower(trim((string) (
                  $payload['damage_type'] ?? 'mental'
                ))),
              ]],
            ];
          }
          $penalty = $degree === 'critical_failure'
            ? ($payload['critical_failure_penalty'] ?? NULL)
            : ($degree === 'failure'
              ? ($payload['failure_penalty'] ?? NULL)
              : NULL);
          if (is_array($penalty)) {
            $mutations[] = [
              'kind' => 'modifier_effect',
              'definition_id' => (string) (
                $aura['definition_id'] ?? 'damage-aura-penalty'
              ) . '-penalty',
              'duration' => is_array(
                $penalty['duration'] ?? NULL
              ) ? $penalty['duration'] : [
                'type' => 'rounds',
                'remaining' => 1,
              ],
              'value_payload' => [
                'kind' => 'modifier_effect',
                'stats' => array_map(
                  'strval',
                  (array) ($penalty['stats'] ?? [])
                ),
                'value' => (int) ($penalty['value'] ?? -1),
                'modifier_type' => (string) (
                  $penalty['modifier_type'] ?? 'status'
                ),
                'required_context_traits' => array_map(
                  'strval',
                  (array) (
                    $penalty['required_context_traits'] ?? []
                  )
                ),
              ],
            ];
          }
          if ($mutations !== []) {
            $this->applyCanonicalTargetMutationBatch(
              $pid,
              $pid,
              $eid,
              $mutations,
              (string) ($aura['definition_id'] ?? 'damage_aura')
            );
          }
        }
      }
      $fast_healing = (int) ($entity_data['fast_healing'] ?? 0);
      $regeneration = (int) ($entity_data['regeneration'] ?? 0);
      $regen_bypassed = !empty($entity_data['regeneration_bypassed']);

      if ($fast_healing > 0) {
        $fast = $this->applyCanonicalTargetMutationBatch(
          $pid,
          $pid,
          $eid,
          [[
            'kind' => 'heal',
            'amount' => $fast_healing,
            'source' => ['action_id' => 'fast_healing'],
          ]],
          'fast_healing'
        );
        $result['fast_healing'] =
          $fast['target_results'][0]['mutations'][0]['healing_result'] ?? [];
      }
      if ($regeneration > 0 && !$regen_bypassed) {
        $regen = $this->applyCanonicalTargetMutationBatch(
          $pid,
          $pid,
          $eid,
          [[
            'kind' => 'heal',
            'amount' => $regeneration,
            'source' => ['action_id' => 'regeneration'],
          ]],
          'regeneration'
        );
        $result['regeneration'] =
          $regen['target_results'][0]['mutations'][0]['healing_result'] ?? [];
      }

      // GAP-2178: Clear the one-turn regeneration_bypassed flag now that regen
      // has been processed (or skipped) for this turn.
      if ($regen_bypassed) {
        $entity_data['regeneration_bypassed'] = FALSE;
        $entity_data_changed = TRUE;
      }

      // REQ 2265-2266: Held breath / suffocation tracking.
      // Decrement air counter if participant is underwater.
      $is_underwater = !empty($entity_data['is_underwater']);
      $breathing_lifecycle = [
        'supported' => FALSE,
        'naturally_breathable' => !$is_underwater,
        'expired_definition_ids' => [],
      ];
      if ($this->combatEffectModifier !== NULL) {
        $breathing_lifecycle = $this->combatEffectModifier
          ->resolveBreathingSupportLifecycle(
            $turn_target_id,
            !$is_underwater
          );
      }
      if ($breathing_lifecycle['expired_definition_ids'] !== []) {
        $result['expired_breathing_support'] =
          $breathing_lifecycle['expired_definition_ids'];
      }
      if ($is_underwater && $breathing_lifecycle['supported']) {
        $result['breathing_supported'] = TRUE;
        $result['air_remaining'] = (int) (
          $entity_data['air_remaining']
          ?? (5 + (int) ($entity_data['con_mod'] ?? 0))
        );
      }
      elseif ($is_underwater) {
        $air_remaining = (int) ($entity_data['air_remaining'] ?? -1);
        if ($air_remaining < 0) {
          // Initialize: 5 + Con mod rounds.
          $con_mod = (int) ($entity_data['con_mod'] ?? 0);
          $air_remaining = 5 + $con_mod;
        }

        // Subtract 1 per turn; -2 if attacked or cast spells last turn; -all if spoke.
        $air_decrement = (int) ($entity_data['air_decrement_this_turn'] ?? 1);
        $air_remaining -= $air_decrement;
        $entity_data['air_remaining'] = $air_remaining;
        $entity_data['air_decrement_this_turn'] = 1;
        $entity_data_changed = TRUE;

        if ($air_remaining <= 0) {
          // REQ 2266: At 0 air — unconscious, begin suffocating.
          if ($this->conditionManager) {
            if (!$this->conditionManager->hasCondition($pid, 'unconscious', $eid)) {
              $this->applyCanonicalTargetMutationBatch(
                $pid,
                $pid,
                $eid,
                [[
                  'kind' => 'condition_apply',
                  'condition' => 'unconscious',
                  'value' => 1,
                  'duration' => 'persistent',
                  'source' => ['action_id' => 'suffocation'],
                ]],
                'suffocation'
              );
            }
          }
          $result['suffocating'] = TRUE;
          $result['air_remaining'] = $air_remaining;
        }
        else {
          $result['air_remaining'] = $air_remaining;
        }

      }
    }

    if ($participant_row && $entity_data_changed) {
      $this->store->updateParticipant($pid, [
        'entity_ref' => json_encode($entity_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      ]);
    }

    return $result;
  }

  /**
   * End participant's turn, apply end-of-turn effects, and advance initiative.
   */
  public function endTurn($encounter_id, $participant_id) {
    $encounter = $this->store->loadEncounter((int) $encounter_id);
    if (!$encounter) {
      return ['status' => 'error', 'message' => 'Encounter not found'];
    }

    $participants = $encounter['participants'] ?? [];
    $turn_index = (int) ($encounter['turn_index'] ?? 0);
    $current = $participants[$turn_index] ?? NULL;

    if (!$current || (int) $current['id'] !== (int) $participant_id) {
      return ['status' => 'error', 'message' => 'Not this participant\'s turn'];
    }

    $end_effects = $this->processEndOfTurnEffects((int) $participant_id, (int) $encounter_id, (int) ($encounter['current_round'] ?? 1));
    if ($this->effectLifecycle !== NULL) {
      $turn_target_id = (string) (
        $current['entity_id'] ?? $participant_id
      );
      if ($this->combatEffectModifier !== NULL) {
        $entity = json_decode(
          (string) ($current['entity_ref'] ?? '{}'),
          TRUE
        );
        $entity = is_array($entity) ? $entity : [];
        $will = (int) (
          $entity['saves']['will']
          ?? $current['will_save']
          ?? 0
        );
        foreach ($this->combatEffectModifier
          ->inventoryGiftCompulsions($turn_target_id)
          as $compulsion) {
          $roll = $this->numberGeneration->rollPathfinderDie(20);
          $degree = $this->combatCalculator
            ->calculateDegreeOfSuccess(
              $roll + $will,
              max(1, (int) ($compulsion['spell_dc'] ?? 10)),
              $roll
            );
          if ($degree === 'critical_success') {
            $this->effectLifecycle->expireTargetEffectDefinition(
              'participant',
              $turn_target_id,
              (string) (
                $compulsion['definition_id']
                ?? 'spell-charitable-urge'
              )
            );
          }
          elseif ($degree === 'success') {
            $this->effectLifecycle->advanceTargetDurations(
              'participant',
              $turn_target_id,
              'end_of_turn'
            );
          }
        }
      }
      $this->effectLifecycle->expireTargetEffectsForTrigger(
        'participant',
        $turn_target_id,
        'end_of_turn'
      );
      $this->effectLifecycle->expireSourceEffectsForTrigger(
        $turn_target_id,
        'end_of_turn'
      );
      $this->effectLifecycle->advanceTargetDurations(
        'participant',
        $turn_target_id,
        'end_of_turn'
      );
    }

    // Reload encounter state after effects to capture defeated participants.
    $encounter_after = $this->store->loadEncounter((int) $encounter_id);
    $participants_after = $encounter_after['participants'] ?? [];

    $next_index = $turn_index + 1;
    $current_round = (int) ($encounter['current_round'] ?? 1);
    if ($next_index >= count($participants_after)) {
      $current_round += 1;
      $this->startRound((int) $encounter_id, $current_round);
      $next_index = 0;
    }
    else {
      $this->store->updateEncounter((int) $encounter_id, [
        'turn_index' => $next_index,
        'current_round' => $current_round,
      ]);
    }

    $next_state = $this->store->loadEncounter((int) $encounter_id);
    $next_participant = $next_state['participants'][$next_index] ?? NULL;

    return [
      'status' => 'ok',
      'turn_ended' => TRUE,
      'end_of_turn_effects' => $end_effects,
      'next_turn' => [
        'participant_id' => $next_participant ? (int) $next_participant['id'] : NULL,
        'turn_index' => $next_index,
        'current_round' => (int) ($next_state['current_round'] ?? $current_round),
      ],
    ];
  }

  /**
   * Delay participant's turn (stub).
   */
  public function delayTurn($encounter_id, $participant_id) {
    return TRUE;
  }

  /**
   * Resume from delay (stub).
   */
  public function resumeFromDelay($encounter_id, $participant_id, $new_initiative) {
    return [];
  }

  /**
   * Pause combat encounter.
   */
  public function pauseEncounter($encounter_id, $reason) {
    return $this->store->updateEncounter((int) $encounter_id, [
      'status' => 'paused',
    ]);
  }

  /**
   * Resume paused encounter.
   */
  public function resumeEncounter($encounter_id) {
    $this->store->updateEncounter((int) $encounter_id, [
      'status' => 'active',
    ]);

    return $this->store->loadEncounter((int) $encounter_id) ?: [];
  }

  /**
   * End combat encounter and return summary.
   */
  public function endEncounter($encounter_id, $outcome, $victory_condition) {
    $transaction = $this->database->startTransaction();
    try {
      $this->store->updateEncounter((int) $encounter_id, [
        'status' => 'ended',
        'updated' => time(),
      ]);

      $encounter = $this->store->loadEncounter((int) $encounter_id);
      if (is_array($encounter)) {
        $this->reconcileInstitutionHostilityPersistence($encounter);
        $this->applyEncounterRelationshipResolution($encounter);
        $this->recordEncounterFates($encounter);
        // Who died or fled may be the state a storyline choice waits for.
        if ($this->storylineManager !== NULL && (int) ($encounter['campaign_id'] ?? 0) > 0) {
          $this->storylineManager->evaluateStoryStateTriggers((int) $encounter['campaign_id']);
        }
      }
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
    unset($transaction);
    $summary = [
      'encounter_id' => $encounter_id,
      'outcome' => $outcome,
      'victory_condition' => $victory_condition,
      'rounds' => $encounter['current_round'] ?? NULL,
      'participants' => $encounter['participants'] ?? [],
    ];

    // TODO: Compute XP awards based on defeated enemies (PF2e encounter XP tables) and attach to summary.
    return $summary;
  }

  /**
   * Records what became of each non-player actor in an ended encounter.
   *
   * Defeated: dead. Standing but no longer in the room the encounter was
   * fought in: fled. Standing and still there: present, which clears an
   * earlier flight. The fate is kept on the campaign actor
   * (state_data.fate), where story-state conditions read it.
   */
  protected function recordEncounterFates(array $encounter): void {
    $campaign_id = (int) ($encounter['campaign_id'] ?? 0);
    $encounter_room = trim((string) ($encounter['room_id'] ?? ''));
    if ($campaign_id <= 0) {
      return;
    }
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      $instance_id = is_array($participant) ? trim((string) ($participant['entity_id'] ?? '')) : '';
      if ($instance_id === '') {
        continue;
      }
      $actor = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', [
          'id', 'type', 'state_data',
          'position_h3', 'position_world_id', 'position_level_id',
        ])
        ->condition('campaign_id', $campaign_id)
        ->condition('instance_id', $instance_id)
        ->range(0, 1)
        ->forUpdate()
        ->execute()
        ->fetchAssoc();
      if (!is_array($actor) || in_array(strtolower((string) $actor['type']), ['pc', 'player', 'character'], TRUE)) {
        continue;
      }
      $state = json_decode((string) ($actor['state_data'] ?? ''), TRUE);
      $state = is_array($state) ? $state : [];
      $before = (string) ($state['fate']['state'] ?? '');
      if (!empty($participant['is_defeated'])) {
        $fate = 'dead';
      }
      elseif ($before === 'dead') {
        continue;
      }
      else {
        $h3 = trim((string) ($actor['position_h3'] ?? ''));
        $world_id = trim((string) ($actor['position_world_id'] ?? ''));
        $position = $h3 !== '' && $world_id !== ''
          ? (new NativeRoomPositionResolver($this->database))->findTuple(
            $campaign_id,
            $world_id,
            (int) ($actor['position_level_id'] ?? 0),
            $h3,
          )
          : NULL;
        $room = is_array($position) ? (string) $position['room_id'] : '';
        $fate = $encounter_room !== '' && $room !== '' && $room !== $encounter_room ? 'fled' : '';
      }
      if ($fate === $before) {
        continue;
      }
      if ($fate === '') {
        unset($state['fate']);
      }
      else {
        $state['fate'] = ['state' => $fate, 'encounter_id' => (int) ($encounter['id'] ?? 0), 'room_id' => $encounter_room, 'at' => time()];
      }
      $this->database->update('dc_campaign_characters')
        ->fields(['state_data' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)])
        ->condition('id', (int) $actor['id'])
        ->execute();
    }
  }

  /**
   * Apply deterministic relationship/institution updates from encounter survivors.
   *
   * Small survivor groups (<20): mutate pairwise edges positive on same side and
   * negative on opposing sides.
   * Large survivor groups (>=20): avoid O(n^2) edge writes and instead improve
   * each survivor's sentiment toward non-ancestry/non-profession institutions.
   */
  protected function applyEncounterRelationshipResolution(array $encounter): void {
    if (
      !$this->relationshipAttitudeService instanceof RelationshipAttitudeService
      || !$this->institutionMembershipService instanceof InstitutionMembershipService
      || !$this->relationshipsActorIdentityResolver instanceof RelationshipsActorIdentityResolverService
    ) {
      return;
    }

    $campaign_id = isset($encounter['campaign_id']) && is_numeric($encounter['campaign_id']) ? (int) $encounter['campaign_id'] : 0;
    $encounter_id = isset($encounter['id']) && is_numeric($encounter['id']) ? (int) $encounter['id'] : 0;
    if ($campaign_id <= 0 || $encounter_id <= 0) {
      return;
    }

    $survivors = [];
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if (!is_array($participant) || !empty($participant['is_defeated'])) {
        continue;
      }
      $entity_ref = trim((string) ($participant['entity_id'] ?? ''));
      if ($entity_ref === '') {
        continue;
      }
      $identity = $this->relationshipsActorIdentityResolver->resolveInstitutionActorIdentity($campaign_id, $entity_ref);
      if (!is_array($identity)) {
        continue;
      }
      $survivors[] = [
        'entity_ref' => $entity_ref,
        'team' => $this->normalizeEncounterParticipantTeam((string) ($participant['team'] ?? 'neutral')),
        'identity' => $identity,
      ];
    }

    if (count($survivors) < 2) {
      return;
    }

    if (count($survivors) < self::ENCOUNTER_SURVIVOR_PAIR_LIMIT) {
      $this->applyPairwiseSurvivorRelationshipResolution($campaign_id, $encounter_id, $survivors);
      return;
    }

    $this->applyLargeEncounterInstitutionResolution($campaign_id, $encounter_id, $survivors);
  }

  /**
   * Apply pairwise survivor edge adjustments for small encounters.
   *
   * @param array<int, array<string, mixed>> $survivors
   *   Survivor records with entity_ref, team, and identity.
   */
  protected function applyPairwiseSurvivorRelationshipResolution(int $campaign_id, int $encounter_id, array $survivors): void {
    foreach ($survivors as $source) {
      $source_identity = is_array($source['identity'] ?? NULL) ? $source['identity'] : [];
      $source_type = trim((string) ($source_identity['source_type'] ?? ''));
      $source_id = trim((string) ($source_identity['source_id'] ?? ''));
      if ($source_type === '' || $source_id === '') {
        continue;
      }
      foreach ($survivors as $target) {
        if (($source['entity_ref'] ?? '') === ($target['entity_ref'] ?? '')) {
          continue;
        }
        $target_identity = is_array($target['identity'] ?? NULL) ? $target['identity'] : [];
        $target_type = trim((string) ($target_identity['source_type'] ?? ''));
        $target_id = trim((string) ($target_identity['source_id'] ?? ''));
        if ($target_type === '' || $target_id === '') {
          continue;
        }
        $same_side = (string) ($source['team'] ?? 'neutral') === (string) ($target['team'] ?? 'neutral');
        $delta = $same_side ? self::ENCOUNTER_SAME_SIDE_DELTA : self::ENCOUNTER_OPPOSITE_SIDE_DELTA;
        $reason = $same_side
          ? 'Encounter survivors ended on the same side.'
          : 'Encounter survivors ended on opposing sides.';
        $this->relationshipAttitudeService->applyRelationshipDispositionDelta(
          $campaign_id,
          $source_type,
          $source_id,
          $target_type,
          $target_id,
          $delta,
          $reason,
          [
            'relationship_type' => 'combat',
            'status' => 'known',
            'encounter_id' => $encounter_id,
            'mutation_source' => 'encounter_survivor_resolution',
            'idempotency_key' => sprintf('encounter_survivor_resolution:%d:%s:%s', $encounter_id, $source_id, $target_id),
          ]
        );
      }
    }
  }

  /**
   * Apply institution-level positive sentiment updates for large encounters.
   *
   * @param array<int, array<string, mixed>> $survivors
   *   Survivor records with entity_ref, team, and identity.
   */
  protected function applyLargeEncounterInstitutionResolution(int $campaign_id, int $encounter_id, array $survivors): void {
    foreach ($survivors as $survivor) {
      $identity = is_array($survivor['identity'] ?? NULL) ? $survivor['identity'] : [];
      $source_type = trim((string) ($identity['source_type'] ?? ''));
      $source_id = trim((string) ($identity['source_id'] ?? ''));
      if ($source_type === '' || $source_id === '') {
        continue;
      }

      $memberships = $this->institutionMembershipService->listActorInstitutionMemberships($campaign_id, $source_type, $source_id);

      foreach ($memberships as $membership) {
        if (!is_array($membership) || !$this->isPartyInstitutionMembership($membership)) {
          continue;
        }
        $target_subject_id = trim((string) ($membership['target_id'] ?? ''));
        if ($target_subject_id === '') {
          continue;
        }
        $this->institutionMembershipService->adjustInstitutionSentiment(
          $campaign_id,
          $source_type,
          $source_id,
          $target_subject_id,
          self::ENCOUNTER_INSTITUTION_DELTA,
          [
            'reason' => 'Large-encounter survivor institution cohesion adjustment.',
            'mutation_source' => 'encounter_survivor_resolution',
            'encounter_id' => $encounter_id,
          ]
        );
      }
    }
  }

  /**
   * Normalize encounter participant team labels for survivor comparisons.
   */
  protected function normalizeEncounterParticipantTeam(string $team): string {
    $team = strtolower(trim($team));
    return match ($team) {
      'player', 'player_character', 'pc', 'ally', 'friendly', 'companion' => 'ally',
      'enemy', 'hostile', 'monster', 'monsters', 'aggressive' => 'hostile',
      default => $team !== '' ? $team : 'neutral',
    };
  }

  /**
   * Determine whether a membership represents a party/faction-style institution.
   *
   * @param array<string, mixed> $membership
   *   Membership row.
   */
  protected function isPartyInstitutionMembership(array $membership): bool {
    $sentiment_domain = strtolower(trim((string) ($membership['sentiment_domain'] ?? '')));
    $membership_domain = strtolower(trim((string) ($membership['membership_domain'] ?? '')));
    $target_id = strtolower(trim((string) ($membership['target_id'] ?? '')));

    if (in_array($sentiment_domain, ['ancestry', 'profession'], TRUE) || in_array($membership_domain, ['ancestry', 'profession'], TRUE)) {
      return FALSE;
    }
    if (str_starts_with($target_id, 'institution_ancestry_') || str_starts_with($target_id, 'institution_profession_')) {
      return FALSE;
    }

    return $target_id !== '';
  }

  /**
   * Remove institutional damage-hostility memory when no witnesses survived.
   *
   * Survivor gate policy:
   * - keep institutional hostility memory only when at least one member of the
   *   witness institution survived the encounter.
   * - otherwise delete the encounter-scoped damage-triggered hostility edges.
   */
  protected function reconcileInstitutionHostilityPersistence(array $encounter): void {
    $campaign_id = isset($encounter['campaign_id']) && is_numeric($encounter['campaign_id']) ? (int) $encounter['campaign_id'] : 0;
    $encounter_id = isset($encounter['id']) && is_numeric($encounter['id']) ? (int) $encounter['id'] : 0;
    if ($campaign_id <= 0 || $encounter_id <= 0) {
      return;
    }

    $alive_participant_refs = [];
    $participants = is_array($encounter['participants'] ?? NULL) ? $encounter['participants'] : [];
    foreach ($participants as $participant) {
      if (!is_array($participant) || !empty($participant['is_defeated'])) {
        continue;
      }
      $participant_ref = trim((string) ($participant['entity_id'] ?? ''));
      if ($participant_ref !== '') {
        $alive_participant_refs[$participant_ref] = TRUE;
      }
    }

    $rows = $this->database->select('dc_campaign_relationships', 'r')
      ->fields('r', ['relationship_id', 'relationship_state'])
      ->condition('campaign_id', $campaign_id)
      ->condition('relationship_type', 'combat')
      ->execute()
      ->fetchAllAssoc('relationship_id');
    if (!is_array($rows) || $rows === []) {
      return;
    }

    $survivor_gate_cache = [];
    foreach ($rows as $relationship_id => $row) {
      if (is_object($row)) {
        $row = (array) $row;
      }
      if (!is_array($row)) {
        continue;
      }
      $state = json_decode((string) ($row['relationship_state'] ?? '{}'), TRUE);
      if (!is_array($state)) {
        continue;
      }
      if (($state['trigger'] ?? '') !== 'damage_application') {
        continue;
      }
      if ((int) ($state['encounter_id'] ?? 0) !== $encounter_id) {
        continue;
      }
      $witness_institution = trim((string) ($state['witness_institution_subject_id'] ?? ''));
      if ($witness_institution === '') {
        continue;
      }
      if (!array_key_exists($witness_institution, $survivor_gate_cache)) {
        $survivor_gate_cache[$witness_institution] = $this->hasLivingInstitutionWitness(
          $campaign_id,
          $witness_institution,
          array_keys($alive_participant_refs)
        );
      }
      if (!empty($survivor_gate_cache[$witness_institution])) {
        continue;
      }

      $this->database->delete('dc_campaign_relationships')
        ->condition('campaign_id', $campaign_id)
        ->condition('relationship_id', (string) $relationship_id)
        ->execute();
    }
  }

  /**
   * Returns TRUE when an active living participant is in the witness institution.
   */
  protected function hasLivingInstitutionWitness(int $campaign_id, string $institution_subject_id, array $alive_participant_refs): bool {
    if ($campaign_id <= 0 || trim($institution_subject_id) === '' || $alive_participant_refs === []) {
      return FALSE;
    }
    $count = $this->database->select('dc_campaign_relationships', 'r')
      ->condition('campaign_id', $campaign_id)
      ->condition('relationship_type', 'institution_member')
      ->condition('target_id', trim($institution_subject_id))
      ->condition('source_id', $alive_participant_refs, 'IN')
      ->condition('status', 'active')
      ->countQuery()
      ->execute()
      ->fetchField();
    return (int) $count > 0;
  }

  /**
   * Apply persistent damage and decrement durations.
   * Also triggers end-of-turn valued condition tick via ConditionManager.
   */
  protected function processEndOfTurnEffects(int $participant_id, int $encounter_id, int $current_round): array {
    $effects = [
      'persistent_damage' => [],
      'expired_conditions' => [],
      'ticked_conditions' => [],
    ];

    $conditions = $this->store->listActiveConditions($participant_id);

    foreach ($conditions as $condition) {
      if ($condition['condition_type'] === 'persistent_damage') {
        $damage = (int) ($condition['value'] ?? 0);
        $assisted = !empty($condition['assisted']);
        $application = $this->applyCanonicalDamageBatch(
          $participant_id,
          $participant_id,
          $damage,
          'persistent',
          $encounter_id,
          [
            'action_id' => 'persistent_damage',
            'source' => [
              'condition' => 'persistent_damage',
            ],
          ]
        );
        $result = $application;
        // Req 2103: DC 15 to clear; DC 10 when assisted.
        $flat_result = $this->calculator->rollFlatCheck($assisted ? 10 : 15);
        $cleared = $flat_result['success'];

        if ($cleared) {
          $this->store->removeCondition((int) $condition['id'], $current_round);
        }

        $effects['persistent_damage'][] = [
          'condition_id' => (int) $condition['id'],
          'damage' => $result,
          'flat_check' => $flat_result['roll'],
          'flat_dc' => $flat_result['dc'],
          'cleared' => $cleared,
        ];
      }

      if (!empty($condition['duration_type']) && $condition['duration_type'] === 'rounds' && $condition['duration_remaining'] !== NULL) {
        $remaining = (int) $condition['duration_remaining'] - 1;
        if ($remaining <= 0) {
          $this->store->removeCondition((int) $condition['id'], $current_round);
          $effects['expired_conditions'][] = [
            'condition_id' => (int) $condition['id'],
            'condition_type' => $condition['condition_type'],
          ];
        }
        else {
          $this->database->update('combat_conditions')
            ->fields([
              'duration_remaining' => $remaining,
              'updated' => time(),
            ])
            ->condition('id', (int) $condition['id'])
            ->execute();
        }
      }
    }

    // Tick valued end_of_turn conditions (frightened, clumsy, etc.) via ConditionManager.
    if ($this->conditionManager) {
      $effects['ticked_conditions'] = $this->conditionManager->tickConditions($participant_id, $encounter_id);
    }

    // GAP-AFFLICTION-1: Trigger per-turn saving throws for active afflictions (poison, disease, etc.).
    $effects['periodic_save_results'] = [];
    if ($this->afflictionManager) {
      $active_afflictions = $this->afflictionManager->getActiveAfflictions($participant_id, $encounter_id);
      foreach ($active_afflictions as $affliction) {
        $save_result = $this->afflictionManager->processPeriodicSave(
          $participant_id,
          (int) $affliction['id'],
          $encounter_id
        );
        $effects['periodic_save_results'][] = [
          'affliction_id'   => (int) $affliction['id'],
          'affliction_name' => $affliction['affliction_name'] ?? 'unknown',
          'save_result'     => $save_result,
        ];
      }
    }

    return $effects;
  }

  /**
   * Resolve an attack roll and apply damage on hit.
   *
   * PF2E rules:
   *   Roll = d20 + attack_bonus + MAP penalty
   *   vs. target AC; natural 20 bumps degree up; natural 1 bumps down.
   *
   * @param int $participant_id  Attacker participant row ID.
   * @param int $target_id       Defender participant row ID.
   * @param array $weapon        ['attack_bonus'=>int,'damage_dice'=>'1d6','damage_type'=>'slashing','is_agile'=>bool]
   * @param int $encounter_id
   * @param array $dungeon_data  Optional dungeon data for cover/aquatic checks.
   *
   * @return array ['roll','attack_bonus','map_penalty','total','target_ac','degree','damage_dealt','damage_result','error']
   */
  public function resolveAttack(int $participant_id, int $target_id, array $weapon, int $encounter_id, array $dungeon_data = []): array {
    $attacker = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', $participant_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();

    if (!$attacker) {
      return ['error' => "Attacker participant {$participant_id} not found in encounter {$encounter_id}"];
    }

    $target = $this->database->select('combat_participants', 'p')
      ->fields('p')
      ->condition('id', $target_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();

    if (!$target) {
      return ['error' => "Target participant {$target_id} not found in encounter {$encounter_id}"];
    }

    $encounter = $this->store->loadEncounter($encounter_id) ?? [];
    $attacker_entity_data = $this->decodeParticipantEntityRef($attacker);
    $target_entity_data = $this->decodeParticipantEntityRef($target);
    $ranger_runtime_state = $attacker_entity_data;
    $shared_ranger = is_array(
      $attacker_entity_data['shared_ranger_state'] ?? NULL
    ) ? $attacker_entity_data['shared_ranger_state'] : [];
    $shared_expired = (int) ($shared_ranger['expires_round'] ?? 0) > 0
      && (int) ($encounter['current_round'] ?? $encounter['round'] ?? 0)
        > (int) $shared_ranger['expires_round'];
    if (!$shared_expired && $shared_ranger !== [] && empty(
      $attacker_entity_data['ranger_state']['prey']
    )) {
      $ranger_runtime_state['ranger_state'] = [
        'edge' => (string) (
          $attacker_entity_data['shared_ranger_state']['edge'] ?? ''
        ),
        'prey' => (array) (
          $attacker_entity_data['shared_ranger_state']['prey'] ?? []
        ),
      ];
    }
    $ranger_runtime = new RangerRuntimeService($this->numberGeneration);
    $ranger_map_penalty = $ranger_runtime->resolveMapPenalty(
      $ranger_runtime_state,
      (string) ($target['entity_id'] ?? $target_id),
      max(1, (int) ($attacker['attacks_this_turn'] ?? 0) + 1),
      $weapon
    );
    if ($ranger_map_penalty !== NULL) {
      $weapon['override_map_penalty'] = $ranger_map_penalty;
    }
    $temporary_attack_bonus = 0;
    if (is_array($target_entity_data)) {
      $temporary_attack_bonus = $this->consumeTemporaryAttackBonus(
        $target_entity_data,
        (int) ($encounter['current_round'] ?? $encounter['round'] ?? 0)
      );
      if ($temporary_attack_bonus > 0) {
        $this->store->updateParticipant((int) $target_id, [
          'entity_ref' => json_encode($target_entity_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
      }
    }
    $action_traits = array_map(
      static fn(mixed $trait): string => strtolower(trim((string) $trait)),
      (array) ($weapon['action_traits'] ?? [])
    );
    $is_swashbuckler = strtolower((string) (
      $attacker_entity_data['basicInfo']['class']
      ?? $attacker_entity_data['class']
      ?? ''
    )) === 'swashbuckler';
    $swashbuckler = $is_swashbuckler
      ? new SwashbucklerRuntimeService($this->numberGeneration)
      : NULL;
    $round = (int) ($encounter['current_round'] ?? $encounter['round'] ?? 1);
    $is_confident_finisher = $is_swashbuckler && strtolower((string) (
      $weapon['action_id'] ?? ''
    )) === 'confident-finisher';
    $is_gunslinger = strtolower((string) (
      $attacker_entity_data['basicInfo']['class']
      ?? $attacker_entity_data['class']
      ?? ''
    )) === 'gunslinger';
    $weapon_group = strtolower((string) ($weapon['group'] ?? ''));
    $is_gun_or_crossbow = in_array($weapon_group, ['firearm', 'crossbow'], TRUE);
    if ($is_gunslinger && $is_gun_or_crossbow) {
      $gunslinger_fire = (new GunslingerRuntimeService())->fire(
        $attacker_entity_data,
        $weapon
      );
      $attacker_entity_data = $gunslinger_fire['character_data'];
      $weapon['range_increment_bonus_ft'] = (int) (
        $gunslinger_fire['range_bonus'] ?? 0
      );
      $weapon['crack_shot_precision_per_die'] = (int) (
        $gunslinger_fire['precision_per_die'] ?? 0
      );
      $this->store->updateParticipant(
        $participant_id,
        ['entity_ref' => json_encode(
          $attacker_entity_data,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )]
      );
    }
    if ($swashbuckler?->attackLocked($attacker_entity_data, $round)) {
      return [
        'error' => 'No additional Attack actions may be used after a Finisher this turn.',
      ];
    }
    if ($is_confident_finisher) {
      $attacker_entity_data = $swashbuckler->beginFinisher(
        $attacker_entity_data,
        $weapon,
        $round
      );
      $this->store->updateParticipant(
        $participant_id,
        ['entity_ref' => json_encode(
          $attacker_entity_data,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )]
      );
    }
    $previous_attacks = (int) ($attacker['attacks_this_turn'] ?? 0);
    if (empty($weapon['suppress_action_trait_policy'])
      && in_array('press', $action_traits, TRUE)
      && $previous_attacks === 0) {
      return ['error' => 'Press actions require a prior attack this turn.'];
    }
    if (empty($weapon['suppress_action_trait_policy'])
      && in_array('flourish', $action_traits, TRUE)
      && !empty($attacker_entity_data['flourish_used_this_turn'])) {
      return ['error' => 'Only one Flourish action can be used per turn.'];
    }

    // REQ 2230: AoO (skip_map) does not count toward MAP — use existing count, no penalty.
    $skip_map = !empty($weapon['skip_map']);
    if ($skip_map) {
      $attacks_this_turn = $previous_attacks;
      $map_penalty = 0;
    }
    else {
      $map_attack_count = max(1, (int) ($weapon['map_attack_count'] ?? 1));
      $attacks_this_turn = $previous_attacks + $map_attack_count;
      $is_agile = !empty($weapon['is_agile']);
      $map_attack_number = max(
        1,
        (int) ($weapon['map_attack_number'] ?? ($previous_attacks + 1))
      );
      $map_penalty = is_numeric($weapon['override_map_penalty'] ?? NULL)
        ? (int) $weapon['override_map_penalty']
        : $this->combatCalculator->calculateMultipleAttackPenalty($map_attack_number, $is_agile);
      $agile_map_penalties = is_array($weapon['agile_map_penalties'] ?? NULL)
        ? $weapon['agile_map_penalties']
        : [];
      if ($is_agile && $agile_map_penalties !== []) {
        $map_key = min(3, max(1, (int) $map_attack_number));
        $map_penalty = (int) ($agile_map_penalties[$map_key] ?? $map_penalty);
      }
    }

    $forced_attack_roll = is_numeric($weapon['forced_attack_roll'] ?? NULL)
      ? max(1, min(20, (int) $weapon['forced_attack_roll']))
      : NULL;
    $roll_options = ['fortune' => FALSE, 'misfortune' => FALSE];
    if ($this->conditionManager !== NULL) {
      $roll_options = $this->conditionManager->getFortuneFlags(
        (int) $participant_id,
        (int) ($encounter_id ?? 0)
      );
      $roll_options = [
        'fortune' => !empty($roll_options['has_fortune']),
        'misfortune' => !empty($roll_options['has_misfortune']),
        'check_kind' => 'attack',
      ];
    }
    $roll_options['check_kind'] = 'attack';
    if (array_key_exists('fortune', $weapon)) {
      $roll_options['fortune'] = !empty($weapon['fortune']);
    }
    if (array_key_exists('misfortune', $weapon)) {
      $roll_options['misfortune'] = !empty($weapon['misfortune']);
    }
    if ($this->combatEffectModifier !== NULL) {
      $roll_options = $this->combatEffectModifier->resolveRollOptions(
        (string) ($attacker['entity_id'] ?? $participant_id),
        $roll_options
      );
    }
    if ($this->effectRollModifier !== NULL) {
      $dice = $this->effectRollModifier->resolveD20(
        $roll_options,
        $forced_attack_roll
      );
      $natural_roll = (int) $dice['natural_roll'];
    }
    else {
      $natural_roll = $forced_attack_roll
        ?? $this->numberGeneration->rollPathfinderDie(20);
    }
    if ($previous_attacks === 0) {
      $natural_roll = max(
        $natural_roll,
        min(20, (int) ($weapon['forced_attack_roll_minimum'] ?? 0))
      );
    }
    $attack_bonus = (int) ($weapon['attack_bonus'] ?? 0)
      + $temporary_attack_bonus
      + $this->resolveRageTurnStartAttackBonus($attacker_entity_data);
    if (!empty(
      $roll_options['ignore_circumstance_attack_penalties']
    )) {
      $attack_bonus += max(
        0,
        -(int) ($weapon['circumstance_attack_penalty'] ?? 0)
      );
    }
    $target_ac = (int) ($target['ac'] ?? 10);
    $target_ac += $this->resolveActiveTargetArmorClassModifier(
      $attacker,
      $target
    );
    if (strtolower((string) ($weapon['action_id'] ?? '')) === 'cover-fire') {
      if (!empty($weapon['cover_fire_target_ducks'])) {
        $target_ac += 2;
        $this->applyCanonicalTargetMutationBatch(
          $participant_id,
          $target_id,
          $encounter_id,
          [[
            'kind' => 'modifier_effect',
            'definition_id' => 'cover-fire-ranged-penalty',
            'stats' => ['ranged_attack'],
            'weapon_type' => 'ranged',
            'value' => -2,
            'modifier_type' => 'circumstance',
            'duration' => ['type' => 'rounds', 'remaining' => 1],
          ]],
          'cover-fire'
        );
      }
      else {
        $attack_bonus += 1;
      }
    }
    $total = $natural_roll + $attack_bonus + $map_penalty;

    $flanking = FALSE;
    $cover = ['tier' => 'none', 'ac_bonus' => 0];
    $aquatic_info = ['is_underwater' => FALSE, 'attack_blocked' => FALSE];
    $target_aquatic = ['is_underwater' => FALSE];
    $attacker_h3 = strtolower(trim((string) ($attacker['position_h3'] ?? '')));
    $target_h3 = strtolower(trim((string) ($target['position_h3'] ?? '')));
    if ($attacker_h3 === '' || $target_h3 === '') {
      throw new \RuntimeException('Combat range requires canonical H3 participant positions.');
    }
    $attacker_hex = $this->resolveCombatPresentationHex($dungeon_data, $attacker_h3);
    $target_hex = $this->resolveCombatPresentationHex($dungeon_data, $target_h3);

    $allies = $this->database->select('combat_participants', 'p')
      ->fields('p', ['id', 'team', 'position_h3', 'is_defeated', 'entity_ref'])
      ->condition('encounter_id', $encounter_id)
      ->condition('is_defeated', 0)
      ->condition('id', [$participant_id, $target_id], 'NOT IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    if ($this->attackModifierResolver) {
      $tactical = $this->attackModifierResolver->resolveStrikeContext(
        $attacker,
        $target,
        $weapon,
        $encounter_id,
        $allies,
        $dungeon_data
      );
      $attack_bonus += (int) ($tactical['attack_bonus_adjustment'] ?? 0);
      $target_ac += (int) ($tactical['target_ac_adjustment'] ?? 0);
      $flanking = !empty($tactical['flanking']);
      $cover = is_array($tactical['cover'] ?? NULL) ? $tactical['cover'] : $cover;
      if (!empty($weapon['cover_fire_target_ducks'])
        && strtolower((string) ($cover['tier'] ?? '')) !== 'none') {
        $target_ac += 2;
      }
      if (!empty($weapon['ignore_cover'])) {
        $target_ac -= (int) ($cover['ac_bonus'] ?? 0);
        $cover = ['tier' => 'ignored', 'ac_bonus' => 0];
      }
      $aquatic_info = is_array($tactical['aquatic'] ?? NULL) ? $tactical['aquatic'] : $aquatic_info;
      $target_aquatic = [
        'is_underwater' => !empty($aquatic_info['target_underwater']),
      ];
      $total = $natural_roll + $attack_bonus + $map_penalty;
    }

    // Block attack if aquatic rules prevent it.
    if ($aquatic_info['attack_blocked']) {
      return [
        'roll'            => $natural_roll,
        'attack_bonus'    => $attack_bonus,
        'map_penalty'     => $map_penalty,
        'total'           => $total,
        'target_ac'       => $target_ac,
        'degree'          => 'failure',
        'damage_dealt'    => NULL,
        'damage_result'   => NULL,
        'flanking'        => $flanking,
        'cover'           => $cover['tier'],
        'aquatic_blocked' => TRUE,
        'error'           => 'Ranged bludgeoning/slashing attacks auto-miss underwater.',
      ];
    }

    // REQ 2274-2278: Detection state and light level checks.
    $detection_info = ['state' => self::DETECTION_STATE_OBSERVED, 'light_level' => self::LIGHT_BRIGHT, 'flat_check' => NULL];
    $attacker_entity_id   = $attacker_entity_data['entity_id'] ?? (string) $participant_id;

    // GAP-2227: Raise a Shield applies its AC bonus until start of target's next turn.
    if (!empty($target_entity_data['shield_raised'])) {
      $target_ac += (int) ($target_entity_data['shield_raised_ac_bonus'] ?? 0);
    }
    $target_ac += $this->resolveRageArmorClassPenalty($target_entity_data);
    $target_ac += $this->resolveMonkStanceArmorClass($target_entity_data);
    $target_ac += $this->resolveMonkStanceDexterityCapAdjustment($target_entity_data);
    $challenge_entry = $attacker_entity_data['rage_state']['come_and_get_me_attackers'][(string) $target_id] ?? NULL;
    $challenge_target_active = is_array($challenge_entry)
      && (int) ($encounter['current_round'] ?? $encounter['round'] ?? 0)
        <= (int) ($challenge_entry['expires_round'] ?? 0);
    if ($challenge_target_active) {
      $target_ac -= 2;
    }
    elseif ($challenge_entry !== NULL) {
      unset($attacker_entity_data['rage_state']['come_and_get_me_attackers'][(string) $target_id]);
    }
    $target_ac += $this->resolveActiveDefenseBonus(
      $target_entity_data,
      (int) ($encounter['current_round'] ?? $encounter['round'] ?? 0)
    );
    $deny_advantage = $target_entity_data['features']['featEffects']['feat_overrides']['deny-advantage'] ?? NULL;
    $attacker_level = (int) (
      $attacker_entity_data['basicInfo']['level']
      ?? $attacker_entity_data['level']
      ?? 1
    );
    $target_level = (int) (
      $target_entity_data['basicInfo']['level']
      ?? $target_entity_data['level']
      ?? 1
    );
    if (is_array($deny_advantage)
      && $attacker_level <= $target_level
      && $flanking) {
      $target_ac += 2;
    }
    $outwit = $ranger_runtime->outwitProjection(
      $target_entity_data,
      (string) ($attacker['entity_id'] ?? $participant_id),
      []
    );
    $target_ac += (int) ($outwit['armor_class'] ?? 0);
    $weapon_type = strtolower((string) ($weapon['type'] ?? 'melee'));
    $active_damage_modifier = 0;
    if ($this->combatEffectModifier !== NULL) {
      $attacker_ref = (string) (
        $attacker['entity_id'] ?? $participant_id
      );
      $active_damage_modifier = (int) (
        $this->combatEffectModifier->resolve(
          $attacker_ref,
          'damage',
          [
            'against_entity_ref' => '',
            'weapon_type' => (string) $weapon_type,
            'weapon_category' => (string) (
              $weapon['category']
              ?? $weapon['weapon_category']
              ?? ''
            ),
          ]
        )['value'] ?? 0
      );
    }
    $interference = $target_entity_data['features']['featEffects']['feat_overrides']['spirits-interference'] ?? [];
    if ($weapon_type === 'ranged'
      && !empty($target_entity_data['rage_state']['active'])
      && !empty($target_entity_data['rage_state']['spirits_interference'])
      && is_array($interference)
      && (int) ($interference['flat_check_dc'] ?? 0) > 0) {
      $spirit_flat = $this->rollFlatCheck((int) $interference['flat_check_dc']);
      $detection_info['spirits_interference_flat_check'] = $spirit_flat;
      if (!$spirit_flat['success']) {
        return [
          'roll' => $natural_roll,
          'attack_bonus' => $attack_bonus,
          'map_penalty' => $map_penalty,
          'total' => $total,
          'target_ac' => $target_ac,
          'degree' => 'failure',
          'damage_dealt' => NULL,
          'damage_result' => NULL,
          'detection' => $detection_info,
          'error' => 'Attack misses: DC 5 flat check failed from Spirits\' Interference.',
        ];
      }
    }

    if (!empty($dungeon_data)) {
      $detection_info['light_level'] = $this->resolveLightLevel($dungeon_data, $attacker_hex ?? ['q' => 0, 'r' => 0]);
    }

    // REQ 2276: Check stored per-perceiver detection state.
    $stored_state = $this->getDetectionState($target, $attacker_entity_id);

    // REQ 2267-2273: Also resolve sense-based detection cap from light/invisible flags.
    $sense_state = $this->resolveSensePrecision(
      $attacker_entity_data,
      $target_entity_data,
      $detection_info['light_level'],
      $this->hexDistance(
        $attacker_hex ?? ['q' => 0, 'r' => 0],
        $target_hex ?? ['q' => 0, 'r' => 0]
      ) * SensoryPerceptionService::HEX_FEET
    );

    // Use the stricter (worse) of stored state and sense-derived state.
    $state_order = [self::DETECTION_STATE_OBSERVED => 0, self::DETECTION_STATE_HIDDEN => 1, self::DETECTION_STATE_UNDETECTED => 2, self::DETECTION_STATE_UNNOTICED => 3];
    $effective_state = ($state_order[$sense_state] ?? 0) >= ($state_order[$stored_state] ?? 0) ? $sense_state : $stored_state;
    $detection_info['state'] = $effective_state;
    if (is_array($deny_advantage)
      && $attacker_level <= $target_level
      && in_array(
        $effective_state,
        [self::DETECTION_STATE_HIDDEN, self::DETECTION_STATE_UNDETECTED],
        TRUE
      )) {
      $target_ac += 2;
    }
    if ($ranger_runtime->isPrey(
      $ranger_runtime_state,
      (string) ($target['entity_id'] ?? $target_id)
    )) {
      $effective_state = self::DETECTION_STATE_OBSERVED;
      $detection_info['state'] = $effective_state;
      $detection_info['hunted_prey'] = TRUE;
    }

    // REQ 2276: Undetected/unnoticed target — attacker must guess; auto-miss if wrong position.
    if ($effective_state === self::DETECTION_STATE_UNDETECTED || $effective_state === self::DETECTION_STATE_UNNOTICED) {
      return [
        'roll'          => $natural_roll,
        'roll_policy'   => [
          ...($roll_options ?? []),
          'natural_rolls' => $dice['natural_rolls'] ?? [$natural_roll],
        ],
        'attack_bonus'  => $attack_bonus,
        'map_penalty'   => $map_penalty,
        'total'         => $total,
        'target_ac'     => $target_ac,
        'degree'        => 'failure',
        'damage_dealt'  => NULL,
        'damage_result' => NULL,
        'flanking'      => $flanking,
        'cover'         => $cover['tier'] ?? 'none',
        'detection'     => $detection_info,
        'error'         => "Cannot target {$effective_state} creature (attacker must guess position).",
      ];
    }

    // REQ 2276: Hidden target is flat-footed; attacker rolls DC 11 flat check.
    if ($effective_state === self::DETECTION_STATE_HIDDEN) {
      $target_ac -= 2;
      if (empty(
        $roll_options['ignore_concealed_hidden_flat_checks']
      )) {
        $hidden_flat = $this->rollFlatCheck((int) ($weapon['hidden_flat_check_dc'] ?? 11));
        $detection_info['flat_check'] = $hidden_flat;
        if (!$hidden_flat['success']) {
          return [
            'roll'          => $natural_roll,
            'attack_bonus'  => $attack_bonus,
            'map_penalty'   => $map_penalty,
            'total'         => $total,
            'target_ac'     => $target_ac,
            'degree'        => 'failure',
            'damage_dealt'  => NULL,
            'damage_result' => NULL,
            'flanking'      => $flanking,
            'cover'         => $cover['tier'] ?? 'none',
            'detection'     => $detection_info,
            'error'         => 'Attack misses: DC 11 flat check failed for hidden target.',
          ];
        }
      }
    }

    // REQ 2274/2277: Concealed condition or dim light → DC 5 flat check.
    // (concealed by condition is handled in RulesEngine.validateAttack; here we handle light-based concealment).
    $vision_impairment_active = FALSE;
    if ($this->combatEffectModifier !== NULL) {
      $vision_impairment = $this->combatEffectModifier
        ->resolveVisionImpairment(
          (string) ($attacker['entity_id'] ?? $participant_id),
          !empty($attacker_entity_data['darkvision'])
            || !empty($attacker_entity_data['greater_darkvision'])
        );
      $vision_impairment_active = !empty(
        $vision_impairment['impaired']
      ) && !empty($vision_impairment['others_concealed']);
    }
    $vision_impaired = $vision_impairment_active;
    if (empty($weapon['ignore_concealed'])
      && empty($roll_options['ignore_concealed_hidden_flat_checks'])
      && ($detection_info['light_level'] === self::LIGHT_DIM
        || $vision_impaired)
      && $effective_state === self::DETECTION_STATE_OBSERVED
      && empty($attacker_entity_data['low_light_vision'])
      && empty($attacker_entity_data['darkvision'])
      && empty($attacker_entity_data['greater_darkvision'])
    ) {
      $dim_flat = $this->rollFlatCheck(5);
      $detection_info['flat_check'] = $dim_flat;
      if (!$dim_flat['success']) {
        return [
          'roll'          => $natural_roll,
          'attack_bonus'  => $attack_bonus,
          'map_penalty'   => $map_penalty,
          'total'         => $total,
          'target_ac'     => $target_ac,
          'degree'        => 'failure',
          'damage_dealt'  => NULL,
          'damage_result' => NULL,
          'flanking'      => $flanking,
          'cover'         => $cover['tier'] ?? 'none',
          'detection'     => $detection_info,
          'error'         => 'Attack misses: DC 5 flat check failed (concealment).',
        ];
      }
    }



    if ($this->effectRollModifier !== NULL) {
      $check = $this->effectRollModifier->resolveCheck(
        $attack_bonus + $map_penalty,
        $target_ac,
        [],
        $natural_roll
      );
      $total = (int) $check['total'];
      $degree = (string) $check['degree'];
    }
    else {
      $degree = $this->combatCalculator->calculateDegreeOfSuccess(
        $total,
        $target_ac,
        $natural_roll
      );
    }
    if ($natural_roll === 19
      && $degree === 'success'
      && !empty($weapon['natural_19_critical_on_success'])
      && strtolower((string) ($weapon['proficiency_rank'] ?? '')) ===
        strtolower((string) ($weapon['critical_promotion_proficiency_rank'] ?? ''))) {
      $degree = 'critical_success';
    }

    $damage_dealt = NULL;
    $damage_result = NULL;
    $come_and_get_me_temporary_hp = NULL;
    $sneak_damage = 0;
    $swashbuckler_precision_damage = 0;
    $effect_mutations = [];
    $is_flat_footed = FALSE;

    if ($degree === 'critical_success' || $degree === 'success') {
      $damage_roll = is_array($weapon['forced_damage_roll'] ?? NULL)
        ? $weapon['forced_damage_roll']
        : $this->numberGeneration->rollNotation($weapon['damage_dice'] ?? '1d4');
      if (!empty($weapon['maximize_weapon_damage_dice'])
        && is_array($damage_roll['rolls'] ?? NULL)
        && preg_match('/^\\d+d(\\d+)/', (string) ($weapon['damage_dice'] ?? ''), $match)) {
        $die = (int) $match[1];
        $damage_roll['rolls'] = array_map(static fn(): int => $die, $damage_roll['rolls']);
        $damage_roll['subtotal'] = array_sum($damage_roll['rolls']);
        $damage_roll['total'] = $damage_roll['subtotal'] + (int) ($damage_roll['modifier'] ?? 0);
      }
      $dice_total = (int) ($damage_roll['subtotal'] ?? array_sum($damage_roll['rolls'] ?? [$damage_roll['total'] ?? 1]));
      $critical_extra_dice = max(0, (int) ($weapon['critical_extra_weapon_damage_dice'] ?? 0));
      if ($degree === 'critical_success' && $critical_extra_dice > 0) {
        $dice_total += $this->resolveCriticalWeaponExtraDamage(
          (string) ($weapon['damage_dice'] ?? ''),
          $critical_extra_dice
        );
      }
      $ability_mod = (int) ($weapon['ability_modifier'] ?? $damage_roll['modifier'] ?? 0);
      $damage_static = (int) ($damage_roll['modifier'] ?? 0)
        + $ability_mod
        + (int) ($weapon['circumstance_damage_bonus'] ?? 0);
      $damage_static += $active_damage_modifier;
      if (strtolower((string) (
        $attacker_entity_data['basicInfo']['class']
        ?? $attacker_entity_data['class']
        ?? ''
      )) === 'inventor') {
        $damage_static += (new InventorRuntimeService())
          ->overdriveDamage($attacker_entity_data);
      }
      if (strtolower((string) (
        $attacker_entity_data['basicInfo']['class']
        ?? $attacker_entity_data['class']
        ?? ''
      )) === 'magus') {
        $magus = new MagusRuntimeService();
        $damage_static += $magus->cascadeDamage($attacker_entity_data);
        $damage_static += (int) ($weapon['spellstrike_spell_damage'] ?? 0);
      }
      if (preg_match('/^(?<count>\d+)d/', (string) (
        $weapon['damage_dice'] ?? ''
      ), $weapon_dice_match) === 1
        && (int) ($weapon['crack_shot_precision_per_die'] ?? 0) > 0) {
        $damage_static += (int) $weapon_dice_match['count']
          * (int) $weapon['crack_shot_precision_per_die'];
      }
      $rogue = new RogueRuntimeService($this->numberGeneration);
      $target_conditions_flat_footed = $this->conditionManager
        && ($this->conditionManager->hasCondition(
          (int) $target_id,
          'flat_footed',
          $encounter_id
        ) || $this->conditionManager->hasCondition(
          (int) $target_id,
          'flat-footed',
          $encounter_id
        ));
      $dread_striker = !empty(
        $attacker_entity_data['features']['featEffects']['feat_overrides']['dread-striker']
      ) && $this->conditionManager
        && $this->conditionManager->getConditionValue(
          (int) $target_id,
          'frightened',
          $encounter_id
        ) > 0;
      $target_ref = (string) ($target['entity_id'] ?? $target_id);
      $surprise_round = (int) (
        $attacker_entity_data['rogue_state']['surprise_attack_round'] ?? 0
      );
      $surprise_flat_footed = $surprise_round === (int) (
        $encounter['current_round'] ?? $encounter['round'] ?? 0
      ) && in_array(
        $target_ref,
        array_map('strval', (array) (
          $attacker_entity_data['rogue_state']['surprise_attack_targets'] ?? []
        )),
        TRUE
      );
      $is_flat_footed = !empty($target_conditions_flat_footed)
        || $dread_striker
        || $flanking
        || !empty($target_entity_data['flat_footed_to'][(string) (
          $attacker['entity_id'] ?? $participant_id
        )])
        || !empty($weapon['force_target_flat_footed'])
        || $surprise_flat_footed;
      $target_traits = array_map(
        'strtolower',
        array_map('strval', (array) ($target_entity_data['traits'] ?? []))
      );
      $precision_immune = in_array('ooze', $target_traits, TRUE)
        || in_array('construct', $target_traits, TRUE)
        || in_array('undead', $target_traits, TRUE)
        || !empty($target_entity_data['immune_to_precision']);
      $powerful_sneak = !empty(
        $attacker_entity_data['features']['featEffects']['feat_overrides']['powerful-sneak']
      );
      $is_rogue = strtolower((string) (
        $attacker_entity_data['basicInfo']['class']
        ?? $attacker_entity_data['class']
        ?? ''
      )) === 'rogue';
      $sneak_damage = $is_rogue
        ? $rogue->resolveSneakAttack(
            $attacker_entity_data,
            $target_ref,
            $weapon,
            $is_flat_footed,
            $precision_immune,
            $powerful_sneak
          )
        : 0;
      $damage_static += $sneak_damage;
      $precision = $ranger_runtime->consumePrecisionHit(
        $ranger_runtime_state,
        (string) ($target['entity_id'] ?? $target_id),
        (int) ($encounter['current_round'] ?? $encounter['round'] ?? 0)
      );
      if (!empty($attacker_entity_data['shared_ranger_state'])) {
        $ranger_runtime_state = $precision['character_data'];
      }
      else {
        $attacker_entity_data = $precision['character_data'];
      }
      $damage_static += (int) $precision['damage'];
      if ((int) $precision['damage'] > 0) {
        $this->store->updateParticipant(
          $participant_id,
          ['entity_ref' => json_encode(
            $attacker_entity_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
      }
      if ($sneak_damage > 0) {
        $sneak_dice = 1;
        $level = max(1, (int) (
          $attacker_entity_data['basicInfo']['level']
          ?? $attacker_entity_data['level']
          ?? 1
        ));
        $sneak_dice = $level >= 17 ? 4 : ($level >= 11 ? 3 : ($level >= 5 ? 2 : 1));
        $attacker_entity_data['rogue_state']['last_sneak_attack_dice'] = $sneak_dice;
        $attacker_entity_data['rogue_state']['last_sneak_attack_target'] = $target_ref;
        $this->store->updateParticipant(
          $participant_id,
          ['entity_ref' => json_encode(
            $attacker_entity_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
      }
      $poison = is_array($attacker_entity_data['poisoned_weapon'] ?? NULL)
        ? $attacker_entity_data['poisoned_weapon']
        : NULL;
      if (is_array($poison)) {
        $poison_damage = 0;
        if (preg_match('/^(\\d+)d(\\d+)$/', (string) (
          $poison['damage_formula'] ?? ''
        ), $match) === 1) {
          for ($index = 0; $index < (int) $match[1]; $index++) {
            $poison_damage += $this->numberGeneration->rollPathfinderDie(
              (int) $match[2]
            );
          }
        }
        if ($poison_damage > 0) {
          $effect_mutations[] = [
            'kind' => 'damage',
            'delivery' => 'attack',
            'components' => [[
              'amount' => $poison_damage,
              'damage_type' => 'poison',
            ]],
            'source' => ['action_id' => 'poison-weapon'],
          ];
        }
        unset($attacker_entity_data['poisoned_weapon']);
        $this->store->updateParticipant(
          $participant_id,
          ['entity_ref' => json_encode(
            $attacker_entity_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
      }
      $target_traits = array_map(
        'strtolower',
        array_map('strval', (array) ($target_entity_data['traits'] ?? []))
      );
      $faith = $attacker_entity_data['features']['featEffects']['feat_overrides']['aura-of-faith'] ?? NULL;
      if (is_array($faith) && in_array('evil', $target_traits, TRUE)) {
        $damage_static += 1;
      }
      $smite = is_array($attacker_entity_data['smite_evil'] ?? NULL)
        ? $attacker_entity_data['smite_evil']
        : [];
      if ((string) ($smite['target_id'] ?? '') === (string) $target_id
        && (int) ($smite['expires_round'] ?? 0) >= (int) (
          $encounter['current_round'] ?? $encounter['round'] ?? 0
        )) {
        $damage_static += (int) ($smite['damage_bonus'] ?? 4);
      }
      if (!is_array($faith) && in_array('evil', $target_traits, TRUE)) {
        $round = (int) ($encounter['current_round'] ?? $encounter['round'] ?? 0);
        foreach ($allies as $ally) {
          $ally_data = $this->decodeParticipantEntityRef($ally);
          $ally_faith = $ally_data['features']['featEffects']['feat_overrides']['aura-of-faith'] ?? NULL;
          $hit_round = (int) (
            $ally_data['aura_of_faith_hits'][$participant_id] ?? 0
          );
          if (!is_array($ally_faith)
            || !$this->participantsWithinFeet($attacker, $ally, 15)
            || $hit_round === $round) {
            continue;
          }
          $damage_static += 1;
          $ally_data['aura_of_faith_hits'][(string) $participant_id] = $round;
          $this->store->updateParticipant(
            (int) $ally['id'],
            ['entity_ref' => json_encode(
              $ally_data,
              JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            )]
          );
          break;
        }
      }
      if (!empty($target_entity_data['rage_state']['come_and_get_me'])) {
        $damage_static += (int) (
          $target_entity_data['rage_state']['come_and_get_me_incoming_damage_bonus']
          ?? 2
        );
      }
      $frightened_multiplier = (int) ($weapon['frightened_damage_multiplier'] ?? 0);
      if ($frightened_multiplier > 0 && $this->conditionManager) {
        $frightened = (int) (
          $this->conditionManager->getConditionValue(
            (int) $target_id,
            'frightened',
            (int) $encounter_id
          ) ?? 0
        );
        $damage_static += $frightened * $frightened_multiplier;
      }
      $damage_type = $weapon['damage_type'] ?? 'untyped';

      // REQ 2264: Fire trait actions automatically fail underwater.
      if ($aquatic_info['attacker_underwater'] ?? FALSE) {
        if (in_array(strtolower($damage_type), ['fire']) || !empty($weapon['is_fire_trait'])) {
          return [
            'roll'          => $natural_roll,
            'attack_bonus'  => $attack_bonus,
            'map_penalty'   => $map_penalty,
            'total'         => $total,
            'target_ac'     => $target_ac,
            'degree'        => 'failure',
            'damage_dealt'  => NULL,
            'damage_result' => NULL,
            'flanking'      => $flanking,
            'cover'         => $cover['tier'],
            'error'         => 'Fire trait actions automatically fail underwater.',
          ];
        }
      }

      // Record attack in participant state only after any auto-fail checks.
      // REQ 2230: AoO (skip_map) is a reaction — do not consume actions or MAP count.
      $updates = ['attacks_this_turn' => $attacks_this_turn];
      if (!$skip_map && empty($weapon['defer_action_cost'])) {
        $updates['actions_remaining'] = max(
          0,
          (int) ($attacker['actions_remaining'] ?? 3) - max(1, (int) ($weapon['action_cost'] ?? 1))
        );
      }
      if (in_array('flourish', $action_traits, TRUE)) {
        $attacker_entity_data['flourish_used_this_turn'] = TRUE;
        $updates['entity_ref'] = json_encode($attacker_entity_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      }
      $this->store->updateParticipant($participant_id, $updates);

      if ($degree === 'critical_success') {
        $damage_dealt = $this->calculator->applyCriticalDamage($damage_roll['rolls'] ?? [], $damage_static)['doubled_total'];
        $critical_persistent = $this->resolveCriticalPersistentDamage(
          $target_id,
          $weapon,
          $encounter_id
        );
        if ($critical_persistent !== []) {
          $effect_mutations[] = $critical_persistent;
        }
        $brutal = $attacker_entity_data['features']['featEffects']['feat_overrides']['brutal-beating'] ?? NULL;
        if (is_array($brutal)
          && $sneak_damage > 0
          && $this->conditionManager) {
          $effect_mutations[] = [
            'kind' => 'condition_apply',
            'condition' => 'frightened',
            'value' => 1,
            'duration' => ['type' => 'rounds', 'remaining' => 1],
            'source' => ['action_id' => 'brutal-beating'],
          ];
        }
        if ($sneak_damage > 0
          && $this->conditionManager
          && !empty(
            $attacker_entity_data['features']['featEffects']['feat_overrides']['unbalancing-blow']
          )) {
          $effect_mutations[] = [
            'kind' => 'condition_apply',
            'condition' => 'flat_footed',
            'value' => 0,
            'duration' => ['type' => 'rounds', 'remaining' => 1],
            'source' => ['action_id' => 'unbalancing-blow'],
          ];
        }
        $rogue_crit_weapon = strtolower((string) ($weapon['category'] ?? '')) === 'simple'
          || in_array(
            strtolower((string) ($weapon['weapon_id'] ?? '')),
            ['rapier', 'sap', 'shortbow', 'shortsword'],
            TRUE
          )
          || !empty($weapon['is_unarmed']);
        $ruffian_specialization = strtolower((string) (
          $attacker_entity_data['rogue_state']['racket'] ?? ''
        )) === 'ruffian'
          && strtolower((string) ($weapon['category'] ?? '')) === 'simple';
        if ($is_flat_footed
          && !$ruffian_specialization
          && $rogue_crit_weapon
          && $this->conditionManager
          && !empty(
            $attacker_entity_data['features']['featEffects']['feat_overrides']['rogue-weapon-expertise']
          )) {
          $effect_mutations = array_merge(
            $effect_mutations,
            $this->resolveBrawlingCriticalSpecialization(
            (int) $target_id,
            (string) ($weapon['damage_type'] ?? ''),
            $encounter_id
            )
          );
        }
        if ($sneak_damage > 0
          && $this->conditionManager
          && strtolower((string) (
            $attacker_entity_data['rogue_state']['racket'] ?? ''
          )) === 'ruffian'
          && strtolower((string) ($weapon['category'] ?? '')) === 'simple') {
          $effect_mutations = array_merge(
            $effect_mutations,
            $this->resolveBrawlingCriticalSpecialization(
            (int) $target_id,
            (string) ($weapon['damage_type'] ?? 'physical'),
            $encounter_id
            )
          );
        }
        $stance_persistent = is_array($weapon['critical_persistent_damage'] ?? NULL)
          ? $weapon['critical_persistent_damage']
          : [];
        if ($this->conditionManager && preg_match(
          '/^(?<count>\d+)d(?<size>\d+)$/',
          (string) ($stance_persistent['formula'] ?? ''),
          $persistent_match
        ) === 1) {
          $amount = 0;
          for ($i = 0; $i < (int) $persistent_match['count']; $i++) {
            $amount += $this->numberGeneration->rollPathfinderDie(
              (int) $persistent_match['size']
            );
          }
          $effect_mutations[] = [
            'kind' => 'persistent_damage',
            'condition' => (string) (
              $stance_persistent['condition'] ?? 'persistent_damage_bleed'
            ),
            'damage_type' => 'bleed',
            'amount' => $amount,
            'duration' => 'persistent',
            'source' => ['action_id' => 'stance-critical'],
          ];
        }
        if ($this->conditionManager
          && ($weapon['group'] ?? '') === 'brawling'
          && !empty(
            $attacker_entity_data['features']['featEffects']['feat_overrides']['brawling-focus']
          )) {
          $effect_mutations = array_merge(
            $effect_mutations,
            $this->resolveBrawlingCriticalSpecialization(
            $target_id,
            (string) ($weapon['damage_type'] ?? ''),
            $encounter_id
            )
          );
        }
      }
      else {
        $damage_dealt = $dice_total + $damage_static;
      }
      $persistent_on_hit = is_array(
        $weapon['persistent_on_hit'] ?? NULL
      ) ? $weapon['persistent_on_hit'] : [];
      if ($this->conditionManager
        && preg_match(
          '/^(?<count>\d+)d(?<size>\d+)$/',
          (string) ($persistent_on_hit['formula'] ?? ''),
          $persistent_match
        ) === 1) {
        $amount = 0;
        for ($i = 0; $i < (int) $persistent_match['count']; $i++) {
          $amount += $this->numberGeneration->rollPathfinderDie(
            (int) $persistent_match['size']
          );
        }
        $persistent_type = strtolower((string) (
          $persistent_on_hit['damage_type'] ?? 'bleed'
        ));
        $effect_mutations[] = [
          'kind' => 'persistent_damage',
          'condition' => 'persistent_damage_' . $persistent_type,
          'damage_type' => $persistent_type,
          'amount' => $amount,
          'duration' => 'persistent',
          'source' => ['action_id' => 'morph-persistent-hit'],
        ];
      }
      $sword_and_pistol = $attacker_entity_data['features']['featEffects']['feat_overrides']['sword-and-pistol'] ?? NULL;
      if (is_array($sword_and_pistol)
        && (int) ($weapon['hands'] ?? 0) === 1) {
        if ($is_gun_or_crossbow) {
          $target_entity_data['flat_footed_to'][
            (string) ($attacker['entity_id'] ?? $participant_id)
          ] = [
            'expires_round' => $round + 1,
            'weapon_types' => ['one_handed_melee'],
          ];
        }
        else {
          $attacker_entity_data['gunslinger_state']['next_ranged_suppresses_reactions']
            = [
              'target_id' => (string) ($target['entity_id'] ?? $target_id),
              'expires_round' => $round + 1,
            ];
          $this->store->updateParticipant(
            $participant_id,
            ['entity_ref' => json_encode(
              $attacker_entity_data,
              JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            )]
          );
        }
        $this->store->updateParticipant(
          (int) $target_id,
          ['entity_ref' => json_encode(
            $target_entity_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
      }
      if ($is_swashbuckler
        && $swashbuckler) {
        $swashbuckler_precision_damage = $precision_immune
          ? 0
          : ($is_confident_finisher
            ? $swashbuckler->rollPreciseStrikeFinisher($attacker_entity_data)
            : (int) ($weapon['swashbuckler_precise_strike_flat'] ?? 0));
        $damage_dealt += $swashbuckler_precision_damage;
        if ($is_confident_finisher) {
          $exemplary = $swashbuckler->exemplaryFinisherEffect(
            $attacker_entity_data
          );
          $attacker_entity_data['swashbuckler_state']['last_exemplary_finisher_effect']
            = $exemplary;
          if (($exemplary['type'] ?? '') === 'free_step') {
            $attacker_entity_data['swashbuckler_state']['free_step_available'] = TRUE;
          }
          elseif (($exemplary['type'] ?? '') === 'end_demoralize_immunity') {
            unset($target_entity_data['demoralize_immune_to'][
              (string) ($attacker['entity_id'] ?? $participant_id)
            ]);
            $this->store->updateParticipant(
              (int) $target_id,
              ['entity_ref' => json_encode(
                $target_entity_data,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
              )]
            );
          }
          elseif (($exemplary['type'] ?? '') === 'flat_footed') {
            $effect_mutations[] = [
              'kind' => 'condition_apply',
              'condition' => 'flat_footed',
              'value' => 0,
              'duration' => ['type' => 'rounds', 'remaining' => 1],
              'source' => ['action_id' => 'exemplary-finisher'],
            ];
          }
          elseif (($exemplary['type'] ?? '') === 'conditional_damage_bonus'
            && $this->conditionManager
            && (
              $this->conditionManager->hasCondition(
                (int) $target_id,
                'grabbed',
                $encounter_id
              )
              || $this->conditionManager->hasCondition(
                (int) $target_id,
                'restrained',
                $encounter_id
              )
              || $this->conditionManager->hasCondition(
                (int) $target_id,
                'prone',
                $encounter_id
              )
            )
            && preg_match('/^(?<count>\d+)d/', (string) (
              $weapon['damage_dice'] ?? ''
            ), $damage_dice_match) === 1) {
            $damage_dealt += (int) $damage_dice_match['count'] * 2;
          }
          elseif (($exemplary['type'] ?? '') === 'attack_penalty') {
            $effect_mutations[] = [
              'kind' => 'modifier_effect',
              'definition_id' => 'exemplary-finisher',
              'stats' => ['attack'],
              'value' => -(int) ($exemplary['value'] ?? 2),
              'modifier_type' => 'circumstance',
              'against_entity_ref' => (string) (
                $attacker['entity_id'] ?? $participant_id
              ),
              'duration' => [
                'type' => 'rounds',
                'remaining' => 1,
              ],
            ];
          }
          $this->store->updateParticipant(
            $participant_id,
            ['entity_ref' => json_encode(
              $attacker_entity_data,
              JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            )]
          );
        }
      }
      if ($challenge_target_active) {
        $constitution = (int) (
          $attacker_entity_data['abilities']['constitution']
          ?? $attacker_entity_data['constitution']
          ?? 10
        );
        $temporary_hp = max(0, (int) floor(($constitution - 10) / 2));
        if ($degree === 'critical_success') {
          $temporary_hp *= 2;
        }
        $come_and_get_me_temporary_hp = $this->hpManager->applyTemporaryHP(
          (int) $participant_id,
          $temporary_hp,
          'come-and-get-me',
          $encounter_id
        );
        unset($attacker_entity_data['rage_state']['come_and_get_me_attackers'][(string) $target_id]);
        $this->store->updateParticipant(
          (int) $participant_id,
          ['entity_ref' => json_encode(
            $attacker_entity_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
      }

      // REQ 2262: Resistance 5 to fire/acid for underwater targets.
      if (($target_aquatic['is_underwater'] ?? FALSE) && in_array(strtolower($damage_type), ['fire', 'acid'])) {
        $damage_dealt = max(0, $damage_dealt - 5);
      }
      $damage_dealt = max(0, $damage_dealt - $this->resolveChampionAuraResistance(
        $target,
        $target_entity_data,
        $allies,
        strtolower((string) $damage_type)
      ));
      $damage_dealt = max(0, $damage_dealt - $this->resolveMonkStanceResistance(
        $target_entity_data
      ));
      $target_ref = (string) ($target['entity_id'] ?? $target_id);
      if ($ranger_runtime->isPrey($ranger_runtime_state, $target_ref)
        && $this->conditionManager
        && (in_array(
          strtolower((string) ($weapon['type'] ?? '')),
          ['ranged'],
          TRUE
        ) || isset($weapon['range_increment']))) {
        $round = (int) (
          $encounter['current_round'] ?? $encounter['round'] ?? 0
        );
        $hit_key = $round . ':' . $target_ref;
        $hits = (int) (
          $attacker_entity_data['ranger_state']['ranged_hits'][$hit_key] ?? 0
        ) + 1;
        $attacker_entity_data['ranger_state']['ranged_hits'][$hit_key] = $hits;
        $distracting = !empty(
          $attacker_entity_data['features']['featEffects']['feat_overrides']['distracting-shot']
        );
        if ($distracting
          && ($degree === 'critical_success' || $hits >= 2)) {
          $greater = !empty(
            $attacker_entity_data['features']['featEffects']['feat_overrides']['greater-distracting-shot']
          );
          $duration = $greater
            && ($degree === 'critical_success' || $hits >= 2)
            ? ['type' => 'turn_end', 'remaining' => 1]
            : ['type' => 'rounds', 'remaining' => 1];
          $effect_mutations[] = [
            'kind' => 'condition_apply',
            'condition' => 'flat_footed',
            'value' => 0,
            'duration' => $duration,
            'source' => ['action_id' => 'distracting-shot'],
          ];
        }
        $this->store->updateParticipant(
          (int) $participant_id,
          ['entity_ref' => json_encode(
            $attacker_entity_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
      }

      $is_nonlethal = !empty($weapon['is_nonlethal']) || !empty($weapon['nonlethal']) || !empty($weapon['traits']['nonlethal']);
      if (!empty($weapon['defer_damage'])) {
        $damage_result = [
          'deferred' => TRUE,
          'damage' => $damage_dealt,
          'damage_type' => $damage_type,
          'new_hp' => (int) ($target['hp'] ?? 0),
        ];
      }
      else {
        $damage_result = $this->applyCanonicalDamageBatch(
          $participant_id,
          $target_id,
          $damage_dealt,
          (string) $damage_type,
          $encounter_id,
          [
            'action_id' => (string) (
              $weapon['action_id'] ?? 'strike'
            ),
            'source' => [
              'attacker' => $participant_id,
              'bypass_all_resistance' => !empty(
                $weapon['bypass_all_resistance']
              ),
            ],
            'is_nonlethal' => $is_nonlethal,
            'is_critical' => $degree === 'critical_success',
            'additional_mutations' => $effect_mutations,
          ]
        );
      }
      if ($this->combatEffectModifier !== NULL
        && $this->movementResolver !== NULL
        && in_array($degree, ['success', 'critical_success'], TRUE)
        && strtolower((string) ($weapon['type'] ?? 'melee')) === 'melee'
        && empty($weapon['defer_damage'])) {
        $attacker_h3 = strtolower(trim((string) ($attacker['position_h3'] ?? '')));
        $target_h3 = strtolower(trim((string) ($target['position_h3'] ?? '')));
        if ($attacker_h3 === '' || $target_h3 === '') {
          throw new \RuntimeException('Combat contact damage requires canonical H3 positions.');
        }
        $contact = $this->combatEffectModifier
          ->resolveContactDamagePolicy(
            (string) ($target['entity_id'] ?? $target_id),
            (int) (
              $encounter['current_round']
              ?? $encounter['round']
              ?? 0
            ),
            !empty($weapon['is_unarmed'])
              || in_array(
                'unarmed',
                array_map(
                  'strtolower',
                  array_map(
                    'strval',
                    (array) ($weapon['traits'] ?? [])
                  )
                ),
                TRUE
              ),
            $this->movementResolver->distanceFeet(
              $attacker_hex,
              $target_hex
            ) <= 5,
            in_array(
              'reach',
              array_map(
                'strtolower',
                array_map('strval', (array) ($weapon['traits'] ?? []))
              ),
              TRUE
            )
          );
        if ($contact !== []) {
          $formula = (string) ($contact['formula'] ?? '0');
          $amount = ctype_digit($formula)
            ? (int) $formula
            : $this->rollInlineFormula($formula);
          if ($amount > 0) {
            $contact_result = $this->applyCanonicalDamageBatch(
              $target_id,
              $participant_id,
              $amount,
              (string) ($contact['damage_type'] ?? 'piercing'),
              $encounter_id,
              [
                'action_id' => 'contact-damage',
                'source' => [
                  'attacker' => $target_id,
                  'effect_definition_id' => (string) (
                    $contact['definition_id'] ?? ''
                  ),
                ],
              ]
            );
            $effect_mutations[] = [
              'kind' => 'contact_damage',
              'amount' => $amount,
              'damage_type' => (string) (
                $contact['damage_type'] ?? 'piercing'
              ),
              'target_entity_ref' => (string) (
                $attacker['entity_id'] ?? $participant_id
              ),
              'damage_result' => $contact_result,
            ];
          }
        }
      }
    }
    else {
      $failure_damage_mode = strtolower((string) ($weapon['on_failure_damage_mode'] ?? ''));
      $damage_type = (string) ($weapon['damage_type'] ?? 'physical');
      $damage_notation = (string) ($weapon['damage_dice'] ?? '1d4');
      $damage_dealt = 0;
      if ($degree === 'failure') {
        $damage_dealt = $failure_damage_mode === 'swashbuckler_confident_finisher'
          ? (int) ($weapon['confident_finisher_failure_damage'] ?? 0)
          : $this->resolveStrikeFailureDamage(
              $damage_notation,
              $failure_damage_mode
            );
      }
      $damage_dealt = max(0, $damage_dealt);
      if ($damage_dealt > 0) {
        $damage_result = $this->applyCanonicalDamageBatch(
          $participant_id,
          $target_id,
          $damage_dealt,
          (string) $damage_type,
          $encounter_id,
          [
            'action_id' => (string) (
              $weapon['action_id'] ?? 'strike_failure'
            ),
            'source' => [
              'attacker' => $participant_id,
              'source' => 'strike_failure',
            ],
            'additional_mutations' => $effect_mutations,
          ]
        );
      }
      // Misses and other non-damaging outcomes still consume the declared attack.
      $updates = [
        'attacks_this_turn' => !empty($weapon['on_failure_do_not_increase_map'])
          ? $previous_attacks
          : $attacks_this_turn,
      ];
      if (!$skip_map && empty($weapon['defer_action_cost'])) {
        $updates['actions_remaining'] = max(
          0,
          (int) ($attacker['actions_remaining'] ?? 3) - max(1, (int) ($weapon['action_cost'] ?? 1))
        );
      }
      if (in_array('flourish', $action_traits, TRUE)) {
        $attacker_entity_data['flourish_used_this_turn'] = TRUE;
        $updates['entity_ref'] = json_encode($attacker_entity_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
      }
      $this->store->updateParticipant($participant_id, $updates);
    }

    return [
      'roll'          => $natural_roll,
      'attack_bonus'  => $attack_bonus,
      'map_penalty'   => $map_penalty,
      'total'         => $total,
      'target_ac'     => $target_ac,
      'degree'        => $degree,
      'damage_dealt'  => $damage_dealt,
      'damage_result' => $damage_result,
      'come_and_get_me_temporary_hp' => $come_and_get_me_temporary_hp,
      'sneak_attack_damage' => $sneak_damage,
      'target_flat_footed' => $is_flat_footed,
      'target_fortitude_bonus' => (int) ($target['fortitude_save'] ?? 0),
      'damage_roll' => $damage_roll ?? NULL,
      'flanking'      => $flanking,
      'cover'         => $cover['tier'],
      'detection'     => $detection_info,
      'error'         => NULL,
    ];
  }

  /**
   * Project canonical active target-defense effects into attack resolution.
   */
  protected function resolveActiveTargetArmorClassModifier(
    array $attacker,
    array $target
  ): int {
    if ($this->combatEffectModifier === NULL) {
      return 0;
    }
    return (int) (
      $this->combatEffectModifier->resolve(
        (string) ($target['entity_id'] ?? $target['id'] ?? ''),
        'armor_class',
        [
          'against_entity_ref' => (string) (
            $attacker['entity_id'] ?? $attacker['id'] ?? ''
          ),
          'ancestries' => $this->participantEntityAncestries($attacker),
        ]
      )['value'] ?? 0
    );
  }

  /**
   * @return string[]
   */
  private function participantEntityAncestries(array $participant): array {
    $entity = json_decode(
      (string) ($participant['entity_ref'] ?? '{}'),
      TRUE
    );
    if (!is_array($entity)) {
      return [];
    }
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

  /**
   * Resolve rule-defined Strike damage on a normal failure.
   */
  protected function resolveStrikeFailureDamage(string $notation, string $mode): int {
    if (preg_match('/^(?<count>\d+)d(?<size>\d+)(?<rest>.*)$/', $notation, $matches) !== 1) {
      return 0;
    }

    return max(0, match (strtolower($mode)) {
      'fixed_addends' => (static function (string $rest): int {
        preg_match_all('/[+-]\d+/', $rest, $modifiers);
        return array_sum(array_map('intval', $modifiers[0] ?? []));
      })((string) $matches['rest']),
      'weapon_dice_count' => (int) $matches['count'],
      'one_weapon_die' => $this->numberGeneration->rollPathfinderDie((int) $matches['size']),
      default => 0,
    });
  }

  /**
   * Apply strike damage through the one canonical effect-mutation path.
   *
   * @param array<string, mixed> $options
   *
   * @return array<string, mixed>
   */
  protected function applyCanonicalDamageBatch(
    int $attacker_id,
    int $target_id,
    int $amount,
    string $damage_type,
    int $encounter_id,
    array $options = []
  ): array {
    if ($this->effectApplication === NULL) {
      throw new \RuntimeException(
        'Combat damage requires the canonical effect application service.'
      );
    }
    $attacker = $this->database->select('combat_participants', 'p')
      ->fields('p', ['entity_id'])
      ->condition('id', $attacker_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();
    $target = $this->database->select('combat_participants', 'p')
      ->fields('p', ['entity_id'])
      ->condition('id', $target_id)
      ->condition('encounter_id', $encounter_id)
      ->execute()
      ->fetchAssoc();
    $attacker_ref = is_array($attacker)
      ? (string) ($attacker['entity_id'] ?? $attacker_id)
      : (string) $attacker_id;
    $target_ref = is_array($target)
      ? (string) ($target['entity_id'] ?? $target_id)
      : (string) $target_id;
    $application = $this->effectApplication->apply([
      'contract_version' => 'effect-batch-v1',
      'action_id' => (string) ($options['action_id'] ?? 'strike'),
      'source' => [
        'scope' => 'participant',
        'id' => $attacker_ref,
        'entity_ref' => $attacker_ref,
        'participant_id' => $attacker_id,
      ],
      'targets' => [[
        'target' => [
          'scope' => 'participant',
          'id' => $target_ref,
          'entity_ref' => $target_ref,
          'participant_id' => $target_id,
        ],
        'mutations' => array_merge([[
          'kind' => 'damage',
          'delivery' => 'attack',
          'components' => [[
            'amount' => $amount,
            'damage_type' => $damage_type,
          ]],
          'source' => $options['source'] ?? [
            'attacker' => $attacker_id,
          ],
          'is_nonlethal' => !empty($options['is_nonlethal']),
          'is_critical' => !empty($options['is_critical']),
        ]], (array) ($options['additional_mutations'] ?? [])),
      ]],
    ], [
      'encounter_id' => $encounter_id,
      'action_id' => (string) ($options['action_id'] ?? 'strike'),
      'source' => [
        'scope' => 'participant',
        'id' => $attacker_ref,
        'participant_id' => $attacker_id,
      ],
    ]);
    $results = $application['target_results'][0]['mutations'][0]['damage_results']
      ?? [];
    return is_array($results[0] ?? NULL)
      ? $results[0]
      : ['new_hp' => 0, 'final_damage' => 0, 'new_status' => 'active'];
  }

  /**
   * Apply resolved Strike-side state/effect mutations through the canonical path.
   *
   * @param array<int, array<string, mixed>> $mutations
   *
   * @return array<string, mixed>
   */
  protected function applyCanonicalTargetMutationBatch(
    int $source_participant_id,
    int $target_participant_id,
    int $encounter_id,
    array $mutations,
    string $action_id
  ): array {
    if ($this->effectApplication === NULL) {
      throw new \RuntimeException(
        'Strike state mutations require the canonical effect application service.'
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
        'Strike effect source or target participant is unavailable.'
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
   * Apply Brawling Focus through the shared condition lifecycle.
   */
  protected function resolveBrawlingCriticalSpecialization(
    int $target_id,
    string $damage_type,
    int $encounter_id
  ): array {
    $damage_type = strtolower($damage_type);
    if ($damage_type === 'bludgeoning') {
      return [[
        'kind' => 'condition_apply',
        'condition' => 'prone',
        'value' => 0,
        'duration' => ['type' => 'encounter', 'remaining' => NULL],
        'source' => ['action_id' => 'brawling-focus'],
      ]];
    }
    if ($damage_type === 'slashing') {
      return [[
        'kind' => 'persistent_damage',
        'condition' => 'persistent_damage_bleed',
        'damage_type' => 'bleed',
        'amount' => $this->numberGeneration->rollPathfinderDie(6),
        'duration' => 'persistent',
        'source' => ['action_id' => 'brawling-focus'],
      ]];
    }
    if ($damage_type === 'piercing') {
      return [[
        'kind' => 'condition_apply',
        'condition' => 'frightened',
        'value' => 1,
        'duration' => ['type' => 'rounds', 'remaining' => 1],
        'source' => ['action_id' => 'brawling-focus'],
      ]];
    }
    return [];
  }

  /**
   * Roll Barbarian-style extra weapon dice on a critical success.
   */
  protected function resolveCriticalWeaponExtraDamage(string $notation, int $dice_count): int {
    if ($dice_count <= 0
      || preg_match('/^\\d+d(\\d+)/', $notation, $match) !== 1) {
      return 0;
    }
    $total = 0;
    for ($i = 0; $i < $dice_count; $i++) {
      $total += $this->numberGeneration->rollPathfinderDie((int) $match[1]);
    }
    return $total;
  }

  /**
   * Apply feat-projected persistent damage on a critical success.
   */
  protected function resolveCriticalPersistentDamage(
    int $target_id,
    array $weapon,
    int $encounter_id
  ): array {
    $critical_persistent = is_array($weapon['critical_persistent_damage'] ?? NULL)
      ? $weapon['critical_persistent_damage']
      : [];
    if ($critical_persistent === []
      || !$this->conditionManager
      || preg_match('/^\\d+d(\\d+)/', (string) ($weapon['damage_dice'] ?? ''), $match) !== 1) {
      return [];
    }
    $dice_count = max(1, (int) ($critical_persistent['weapon_damage_dice_multiplier'] ?? 1));
    $amount = 0;
    for ($i = 0; $i < $dice_count; $i++) {
      $amount += $this->numberGeneration->rollPathfinderDie((int) $match[1]);
    }
    return [
      'kind' => 'persistent_damage',
      'condition' => (string) (
        $critical_persistent['condition'] ?? 'persistent_damage_bleed'
      ),
      'damage_type' => 'bleed',
      'amount' => $amount,
      'duration' => 'persistent',
      'source' => ['action_id' => 'brutal-critical'],
    ];
  }

  private function rollInlineFormula(string $formula): int {
    if (ctype_digit($formula)) {
      return (int) $formula;
    }
    if (preg_match(
      '/^(?<count>\d+)d(?<size>\d+)(?:\+(?<bonus>\d+))?$/',
      trim(strtolower($formula)),
      $match
    ) !== 1) {
      throw new \InvalidArgumentException(
        "Unsupported contact damage formula '{$formula}'."
      );
    }
    $amount = (int) ($match['bonus'] ?? 0);
    for ($index = 0; $index < (int) $match['count']; $index++) {
      $amount += $this->numberGeneration->rollPathfinderDie(
        (int) $match['size']
      );
    }
    return $amount;
  }

  /**
   * Consume target-scoped one-use attack bonuses active in the current round.
   */
  protected function consumeTemporaryAttackBonus(array &$target_entity_data, int $current_round): int {
    $bonuses = is_array($target_entity_data['temporary_attack_bonuses'] ?? NULL)
      ? array_values($target_entity_data['temporary_attack_bonuses'])
      : [];
    $active_bonus = 0;
    foreach ($bonuses as $bonus) {
      if (!is_array($bonus)) {
        continue;
      }
      $created_round = (int) ($bonus['created_round'] ?? 0);
      if ($current_round > 0 && $created_round > 0 && $created_round < $current_round) {
        continue;
      }
      $active_bonus = max($active_bonus, (int) ($bonus['bonus'] ?? 0));
    }
    $target_entity_data['temporary_attack_bonuses'] = [];
    return $active_bonus;
  }

  /**
   * Resolve same-round active-defense bonuses with circumstance non-stacking.
   */
  protected function resolveActiveDefenseBonus(array $entity_data, int $current_round): int {
    $bonus = 0;
    foreach ((array) ($entity_data['active_defense_bonuses'] ?? []) as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $created_round = (int) ($entry['created_round'] ?? 0);
      if ($current_round > 0 && $created_round > 0 && $created_round < $current_round) {
        continue;
      }
      $bonus = max($bonus, (int) ($entry['bonus'] ?? 0));
    }
    return $bonus;
  }

  /**
   * Resolve a participant's Perception modifier from entity_ref JSON (defaults to 0).
   */
  protected function resolvePerceptionModifier(array $participant): int {
    if (!empty($participant['entity_ref'])) {
      $entity = json_decode($participant['entity_ref'], TRUE);
      if (is_array($entity)) {
        return (int) ($entity['perception_modifier'] ?? $entity['perception_mod'] ?? 0);
      }
    }
    return 0;
  }

  /**
   * Decode entity_ref JSON from a combat participant row.
   *
   * @return array|null
   *   Decoded entity data when present, [] for empty entity_ref, or NULL when
   *   JSON decoding fails.
   */
  protected function decodeParticipantEntityRef(array $participant_row) {
    return !empty($participant_row['entity_ref']) ? json_decode($participant_row['entity_ref'], TRUE) : [];
  }

  /**
   * Resolve the shared Barbarian Rage defense penalty.
   */
  protected function resolveRageArmorClassPenalty(array $entity_ref): int {
    $penalty = 0;
    if (!empty($entity_ref['rage_state']['active'])) {
      $penalty -= 1;
      $challenge = !empty($entity_ref['rage_state']['come_and_get_me'])
        ? (int) ($entity_ref['rage_state']['come_and_get_me_ac_penalty'] ?? -2)
        : 0;
      $penalty += $challenge;
    }
    if (!empty($entity_ref['shared_rage_state']['active'])) {
      $penalty += (int) ($entity_ref['shared_rage_state']['armor_class_penalty'] ?? -1);
    }
    foreach ((array) ($entity_ref['rage_state']['turn_start_states'] ?? []) as $state) {
      if (is_array($state)) {
        $penalty += (int) ($state['armor_class_penalty'] ?? 0);
      }
    }
    return $penalty;
  }

  /**
   * Check a participant range in canonical five-foot hexes.
   */
  private function resolveCombatPresentationHex(array $dungeon_data, string $h3): array {
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      foreach ((array) ($room['hexes'] ?? []) as $hex) {
        if (!is_array($hex)) {
          continue;
        }
        if (strtolower(trim((string) ($hex['h3_index_res14'] ?? $hex['h3_index'] ?? ''))) === strtolower($h3)) {
          $q = $hex['q'] ?? NULL;
          $r = $hex['r'] ?? NULL;
          if (is_numeric($q) && is_numeric($r)) {
            return ['q' => (int) $q, 'r' => (int) $r];
          }
        }
      }
    }
    throw new \RuntimeException(sprintf('Combat participant H3 %s is not present in dungeon payload.', $h3));
  }

  protected function participantsWithinFeet(array $a, array $b, int $feet): bool {
    $a_h3 = strtolower(trim((string) ($a['position_h3'] ?? '')));
    $b_h3 = strtolower(trim((string) ($b['position_h3'] ?? '')));
    if ($a_h3 === '' || $b_h3 === '') {
      throw new \RuntimeException('Participant range requires canonical H3 positions.');
    }
    return H3SpatialHelper::h3GridDistance($a_h3, $b_h3) * 5 <= $feet;
  }

  /**
   * Resolve self and allied Champion aura resistance.
   *
   * @param array<int, array<string, mixed>> $allies
   */
  protected function resolveChampionAuraResistance(
    array $target,
    array $target_entity_data,
    array $allies,
    string $damage_type
  ): int {
    $sources = [['participant' => $target, 'entity' => $target_entity_data]];
    foreach ($allies as $candidate) {
      if (!is_array($candidate)
        || strtolower((string) ($candidate['team'] ?? '')) !==
          strtolower((string) ($target['team'] ?? ''))) {
        continue;
      }
      $sources[] = [
        'participant' => $candidate,
        'entity' => $this->decodeParticipantEntityRef($candidate),
      ];
    }
    $resistance = 0;
    foreach ($sources as $source) {
      $entity = is_array($source['entity'] ?? NULL) ? $source['entity'] : [];
      $overrides = $entity['features']['featEffects']['feat_overrides'] ?? [];
      $value = 0;
      foreach (['aura-of-life', 'aura-of-righteousness', 'wyrmbane-aura'] as $feat_id) {
        $definition = is_array($overrides[$feat_id] ?? NULL)
          ? $overrides[$feat_id]
          : [];
        $value = max(
          $value,
          (int) ($definition['resistance'][$damage_type] ?? 0)
        );
        if (in_array($damage_type, (array) ($definition['resistance_types'] ?? []), TRUE)) {
          $charisma = (int) (
            $entity['abilities']['charisma']
            ?? $entity['abilities']['cha']
            ?? 10
          );
          $value = max($value, max(0, (int) floor(($charisma - 10) / 2)));
        }
      }
      if ($value > 0
        && $this->participantsWithinFeet(
          $target,
          (array) ($source['participant'] ?? []),
          15
        )) {
        $resistance = max($resistance, $value);
      }
    }
    return $resistance;
  }

  /**
   * Resolve Rage-owned attack bonuses active at the actor's turn start.
   */
  protected function resolveRageTurnStartAttackBonus(array $entity_ref): int {
    $bonus = 0;
    foreach ((array) ($entity_ref['rage_state']['turn_start_states'] ?? []) as $state) {
      if (is_array($state)) {
        $bonus += (int) ($state['attack_bonus'] ?? 0);
      }
    }
    if (!empty($entity_ref['shared_rage_state']['active'])) {
      $bonus += (int) ($entity_ref['shared_rage_state']['attack_bonus'] ?? 0);
    }
    return $bonus;
  }

  /**
   * Resolve active Monk stance AC without duplicating stance state ownership.
   */
  protected function resolveMonkStanceArmorClass(array $entity_ref): int {
    $best_by_type = [];
    foreach ((array) ($entity_ref['stance_state']['active_stances'] ?? []) as $stance) {
      $stance_id = strtolower((string) (
        is_array($stance) ? ($stance['stance_id'] ?? '') : $stance
      ));
      $action = ClassFeatEffects::EFFECTS[$stance_id]['actions'][0] ?? [];
      $effects = is_array($action['effects'] ?? NULL) ? $action['effects'] : [];
      $type = strtolower((string) ($effects['ac_bonus_type'] ?? 'circumstance'));
      $best_by_type[$type] = max(
        (int) ($best_by_type[$type] ?? 0),
        (int) ($effects['ac_bonus'] ?? 0)
      );
    }
    return array_sum($best_by_type);
  }

  /**
   * Resolve active all-damage stance resistance, including Ironblood scaling.
   */
  protected function resolveMonkStanceResistance(array $entity_ref): int {
    $level = max(1, (int) (
      $entity_ref['basicInfo']['level']
      ?? $entity_ref['level']
      ?? 1
    ));
    $resistance = 0;
    foreach ((array) ($entity_ref['stance_state']['active_stances'] ?? []) as $stance) {
      $stance_id = strtolower((string) (
        is_array($stance) ? ($stance['stance_id'] ?? '') : $stance
      ));
      $action = ClassFeatEffects::EFFECTS[$stance_id]['actions'][0] ?? [];
      $effects = is_array($action['effects'] ?? NULL) ? $action['effects'] : [];
      $value = (int) ($effects['all_damage_resistance'] ?? 0);
      foreach ((array) ($effects['resistance_level_scaling'] ?? []) as $required_level => $scaled) {
        if ($level >= (int) $required_level) {
          $value = max($value, (int) $scaled);
        }
      }
      foreach ((array) ($entity_ref['active_defense_bonuses'] ?? []) as $bonus) {
        if (is_array($bonus)
          && is_numeric($bonus['dexterity_cap'] ?? NULL)) {
          $candidate = (int) $bonus['dexterity_cap'];
          $cap = $cap === NULL ? $candidate : min($cap, $candidate);
        }
      }
      if ($value > 0) {
        $resistance = max($resistance, $value);
      }
    }
    return $resistance;
  }

  /**
   * Reconcile existing AC with an active stance Dexterity modifier cap.
   */
  protected function resolveMonkStanceDexterityCapAdjustment(array $entity_ref): int {
    $cap = NULL;
    foreach ((array) ($entity_ref['stance_state']['active_stances'] ?? []) as $stance) {
      $stance_id = strtolower((string) (
        is_array($stance) ? ($stance['stance_id'] ?? '') : $stance
      ));
      $action = ClassFeatEffects::EFFECTS[$stance_id]['actions'][0] ?? [];
      if (array_key_exists(
        'dexterity_cap',
        (array) ($action['effects'] ?? [])
      )) {
        $candidate = (int) $action['effects']['dexterity_cap'];
        $cap = $cap === NULL ? $candidate : min($cap, $candidate);
      }
    }
    if ($cap === NULL) {
      return 0;
    }
    $dexterity = (int) (
      $entity_ref['abilities']['dexterity']
      ?? $entity_ref['abilities']['dex']
      ?? 10
    );
    $modifier = (int) floor(($dexterity - 10) / 2);
    return min(0, $cap - $modifier);
  }

  /**
   * Determine whether the encounter has ended.
   */
  protected function evaluateEncounterOutcome(array $participants): array {
    $active_sides = [];
    foreach ($participants as $p) {
      if (empty($p['is_defeated'])) {
        $side = $this->normalizeCombatSide((string) ($p['team'] ?? 'neutral'));
        if ($side !== NULL) {
          $active_sides[$side] = TRUE;
        }
      }
    }

    $team_count = count($active_sides);
    if ($team_count === 0) {
      return ['ended' => TRUE, 'outcome' => 'draw', 'victory_condition' => 'all combatants down'];
    }

    if ($team_count === 1) {
      $side = array_keys($active_sides)[0];
      return ['ended' => TRUE, 'outcome' => 'victory', 'victory_condition' => "{$side} stand"];
    }

    return ['ended' => FALSE, 'outcome' => NULL, 'victory_condition' => NULL];
  }

  /**
   * Normalize encounter teams into combat sides for outcome checks.
   */
  protected function normalizeCombatSide(string $team): ?string {
    $team = strtolower(trim($team));
    return match ($team) {
      'player', 'ally', 'friendly', 'party' => 'heroes',
      'enemy', 'hostile', 'monsters' => 'enemies',
      default => NULL,
    };
  }

  /**
   * REQ 2267/2276: Get the detection state of a target from the attacker's perspective.
   *
   * Detection states are stored in the target's entity_ref JSON:
   * entity_ref['detection_states'][attacker_entity_id] = 'observed'|'hidden'|'undetected'|'unnoticed'
   *
   * @param array $target_row         combat_participants row for the target.
   * @param string $attacker_entity_id Entity ID of the observing creature.
   * @return string One of: observed, hidden, undetected, unnoticed.
   */
  public function getDetectionState(array $target_row, string $attacker_entity_id): string {
    $entity_data = $this->decodeParticipantEntityRef($target_row);
    return $entity_data['detection_states'][$attacker_entity_id] ?? self::DETECTION_STATE_OBSERVED;
  }

  /**
   * REQ 2276: Persist a detection state update in the target's entity_ref.
   */
  public function setDetectionState(int $target_participant_id, string $attacker_entity_id, string $state): void {
    $row = $this->database->select('combat_participants', 'p')
      ->fields('p', ['entity_ref'])
      ->condition('id', $target_participant_id)
      ->execute()
      ->fetchAssoc();
    $entity_data = $this->decodeParticipantEntityRef($row);
    $entity_data['detection_states'][$attacker_entity_id] = $state;
    $this->database->update('combat_participants')
      ->fields(['entity_ref' => json_encode($entity_data), 'updated' => time()])
      ->condition('id', $target_participant_id)
      ->execute();
  }

  /**
   * REQ 2274/2275: Determine the effective light level at a hex position.
   *
   * dungeon_data['rooms'][room_id]['lighting'] = 'bright'|'dim'|'dark'
   * dungeon_data['light_sources'] = [['hex'=>['q','r'],'bright_radius'=>ft,'dim_radius'=>ft],...]
   *
   * @param array $dungeon_data
   * @param array $hex  ['q' => int, 'r' => int]
   * @return string 'bright'|'dim'|'dark'
   */
  public function resolveLightLevel(array $dungeon_data, array $hex): string {
    // Check explicit light sources first.
    foreach ($dungeon_data['light_sources'] ?? [] as $source) {
      if (!isset($source['hex'])) {
        continue;
      }
      // REQ 2275: bright radius is given in feet (5 ft = 1 hex); dim = 2× bright radius.
      $distance_hexes = $this->hexDistance($source['hex'], $hex);
      $bright_hexes   = (int) ceil(($source['bright_radius'] ?? 0) / 5);
      $dim_hexes      = (int) ceil(($source['dim_radius'] ?? $bright_hexes * 2) / 5);
      if ($distance_hexes <= $bright_hexes) {
        return self::LIGHT_BRIGHT;
      }
      if ($distance_hexes <= $dim_hexes) {
        return self::LIGHT_DIM;
      }
    }
    // Fall back to room ambient lighting.
    $room_id = $dungeon_data['current_room_id'] ?? NULL;
    if ($room_id && isset($dungeon_data['rooms'][$room_id]['lighting'])) {
      return $dungeon_data['rooms'][$room_id]['lighting'];
    }
    return self::LIGHT_BRIGHT;
  }

  /**
   * Cube-coordinate hex distance helper (delegates to MovementResolverService when available).
   */
  protected function hexDistance(array $a, array $b): int {
    if ($this->movementResolver) {
      return $this->movementResolver->hexDistance($a, $b);
    }
    $dq = (int) $a['q'] - (int) $b['q'];
    $dr = (int) $a['r'] - (int) $b['r'];
    $ds = -$dq - $dr;
    return (int) max(abs($dq), abs($dr), abs($ds));
  }

  /**
   * REQ 2267-2273: Resolve the sense-precision a creature has of a target given light/visibility.
   *
   * Returns the detection-state cap based on: primary senses, special senses, light level, invisible flag.
   *
   * @param array $attacker_entity  entity_ref data decoded for the attacker.
   * @param array $target_entity    entity_ref data decoded for the target.
   * @param string $light_level     One of LIGHT_BRIGHT, LIGHT_DIM, LIGHT_DARK.
   * @return string  Best detection state the attacker can achieve: observed|hidden|undetected|unnoticed.
   */
  public function resolveSensePrecision(
    array $attacker_entity,
    array $target_entity,
    string $light_level,
    ?int $distance_ft = NULL
  ): string {
    return $this->sensoryPerception->resolveDetectionState(
      $attacker_entity,
      $target_entity,
      [
        'light_level' => $light_level,
        'distance_ft' => max(0, (int) ($distance_ft ?? 0)),
        'same_surface' => TRUE,
        'wind_direction' => (string) (
          $attacker_entity['wind_direction'] ?? 'neutral'
        ),
        'sound_volume' => 'movement',
      ]
    );
  }

  /**
   * Roll a flat check using the engine's number-generation service.
   *
   * REQ 2102: DC ≤ 1 auto-succeeds; DC ≥ 21 auto-fails.
   */
  protected function rollFlatCheck(int $dc): array {
    if ($dc <= 1) {
      return ['auto' => TRUE, 'success' => TRUE, 'roll' => NULL, 'dc' => $dc];
    }
    if ($dc >= 21) {
      return ['auto' => TRUE, 'success' => FALSE, 'roll' => NULL, 'dc' => $dc];
    }
    $roll = $this->numberGeneration->rollPathfinderDie(20);
    return ['auto' => FALSE, 'success' => $roll >= $dc, 'roll' => $roll, 'dc' => $dc];
  }

}
