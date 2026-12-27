<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Core route execution methods part B.
 */
trait EncounterPhaseHandlerRouteExecutionCorePartBTrait {
  protected function resolveH3PresentationHex(array $dungeon_data, string $h3): array {
    if ($h3 === '') {
      throw new \RuntimeException('Encounter movement requires a canonical H3 position.');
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
    throw new \RuntimeException(sprintf('Encounter H3 %s is missing from dungeon geometry.', $h3));
  }
  protected function routeTripIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state
  ): array {
    $athletics = (int) ($params['athletics_bonus'] ?? 0)
      + $this->resolveFuriousBullyBonus((int) $encounter_id, (string) $actor_id)
      + $this->resolveSwashbucklerPanacheCheck(
        $encounter_id,
        $actor_id,
        'trip'
      )
      + $this->resolveSharedSkillCheckBonus(
        $actor_id,
        'athletics',
        [
          'traits' => !empty(
            $params['related_to_diabolic_edict']
          ) ? ['diabolic_edict_task'] : [],
        ]
      );
    $dc = (int) ($params['reflex_dc'] ?? 15)
      + $this->resolveSharedSkillDcBonus(
        $target_id,
        'athletics',
        $actor_id
      );
    $attacks_this_turn = $game_state['turn']['attacks_this_turn'] ?? 0;
    $forced_degree = strtolower(trim((string) ($params['forced_degree'] ?? '')));
    $map = 0;
    $d20 = 0;
    $total = 0;
    if (in_array($forced_degree, ['critical_success', 'success', 'failure', 'critical_failure'], TRUE)) {
      $degree = $forced_degree;
    }
    else {
      $map = $this->combatCalculator->calculateMultipleAttackPenalty($attacks_this_turn, !empty($params['is_agile']));
      $d20 = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $d20 + $athletics + $map;
      $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);
    }

    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $target_participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $target_id) : NULL;
    $actor_participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;

    $damage = 0;
    $damage_packet = NULL;
    $attacker_prone = FALSE;
    $state_effect_packets = [];
    if ($degree === 'critical_success') {
      $damage = $this->numberGenerationService->rollPathfinderDie(6);
      if ($target_participant) {
        $hp_before = is_numeric($target_participant['hp'] ?? NULL) ? (int) $target_participant['hp'] : 0;
        $damage_application = $this->encounterActionExecutor->applyDamageBatch(
          (int) $encounter_id,
          (string) $actor_id,
          [(string) $target_id => ['bludgeoning' => $damage]],
          'trip'
        );
        $damage_resolution = $damage_application['target_results'][0]['mutations'][0]['damage_results'][0]
          ?? ['new_hp' => $hp_before - $damage];
        $applied_damage = max(0, (int) ($damage_resolution['hp_damage'] ?? $damage_resolution['final_damage'] ?? $damage));
        $hp_after = max(0, (int) ($damage_resolution['new_hp'] ?? ($hp_before - $applied_damage)));
        if ($applied_damage > 0) {
          $damage_packet = $this->unifiedDamageEngine->buildDamageApplicationPacket(
            (string) $actor_id,
            (string) $target_id,
            'effect',
            $applied_damage,
            'bludgeoning',
            ['trip'],
            [
              'encounter_id' => $encounter_id,
              'action' => 'trip',
              'degree' => $degree,
              'target_hp_before' => $hp_before,
              'target_hp_after' => $hp_after,
            ]
          );
          $damage = $applied_damage;
        }
        $this->encounterActionExecutor->applyParticipantMutationBatch(
          (int) $encounter_id,
          (string) $actor_id,
          [[
            'target' => (string) $target_id,
            'mutations' => [[
              'kind' => 'condition_apply',
              'condition' => 'prone',
              'value' => 0,
              'duration' => ['type' => 'encounter', 'remaining' => NULL],
              'source' => ['action_id' => 'trip'],
            ]],
          ]],
          'trip'
        );
        $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
          (string) $actor_id,
          (string) $target_id,
          'condition',
          'prone',
          'applied',
          0,
          ['encounter_id' => $encounter_id, 'action' => 'trip', 'degree' => $degree]
        );
      }
    }
    elseif ($degree === 'success') {
      if ($target_participant) {
        $this->encounterActionExecutor->applyParticipantMutationBatch(
          (int) $encounter_id,
          (string) $actor_id,
          [[
            'target' => (string) $target_id,
            'mutations' => [[
              'kind' => 'condition_apply',
              'condition' => 'prone',
              'value' => 0,
              'duration' => ['type' => 'encounter', 'remaining' => NULL],
              'source' => ['action_id' => 'trip'],
            ]],
          ]],
          'trip'
        );
        $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
          (string) $actor_id,
          (string) $target_id,
          'condition',
          'prone',
          'applied',
          0,
          ['encounter_id' => $encounter_id, 'action' => 'trip', 'degree' => $degree]
        );
      }
    }
    elseif ($degree === 'critical_failure') {
      if ($actor_participant) {
        $this->encounterActionExecutor->applyParticipantMutationBatch(
          (int) $encounter_id,
          (string) $actor_id,
          [[
            'target' => (string) $actor_id,
            'mutations' => [[
              'kind' => 'condition_apply',
              'condition' => 'prone',
              'value' => 0,
              'duration' => ['type' => 'encounter', 'remaining' => NULL],
              'source' => ['action_id' => 'trip'],
            ]],
          ]],
          'trip'
        );
        $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
          (string) $actor_id,
          (string) $actor_id,
          'condition',
          'prone',
          'applied',
          0,
          ['encounter_id' => $encounter_id, 'action' => 'trip', 'degree' => $degree, 'self_inflicted' => TRUE]
        );
      }
      $attacker_prone = TRUE;
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'trip',
      (string) $actor_id,
      (string) $target_id,
      $params
    );
    $resolution_packets = $state_effect_packets;
    if (is_array($damage_packet)) {
      $resolution_packets[] = $damage_packet;
    }
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $resolution_packets,
      [
        'degree' => $degree,
        'damage' => $damage,
        'attacker_prone' => $attacker_prone,
      ]
    );

    if (empty($params['does_not_consume_action'])) {
      $game_state['turn']['attacks_this_turn'] = $attacks_this_turn + 1;
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    }
    $brutal_bully = $this->applyBrutalBullyDamage(
      (int) $encounter_id,
      (string) $actor_id,
      (string) $target_id,
      (string) $degree
    );
    $this->resolveSwashbucklerPanacheCheck(
      $encounter_id,
      $actor_id,
      'trip',
      $degree
    );
    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'tripped' => in_array($degree, ['critical_success', 'success'], TRUE),
        'degree' => $degree,
        'damage' => $damage,
        'damage_packet' => $damage_packet,
        'state_effect_packets' => $state_effect_packets,
        'attacker_prone' => $attacker_prone,
        'd20' => $d20,
        'total' => $total,
        'brutal_bully' => $brutal_bully,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('trip', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'degree' => $degree,
          'damage' => $damage,
          'damage_packet' => $damage_packet,
          'state_effect_packets' => $state_effect_packets,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute disarm intent block with legacy side effects.
   */
  protected function routeDisarmIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state
  ): array {
    $proficiency_rank = (int) ($params['athletics_proficiency_rank'] ?? 0);
    if ($proficiency_rank < 1) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Disarm requires Trained Athletics.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $athletics = (int) ($params['athletics_bonus'] ?? 0)
      + $this->resolveSwashbucklerPanacheCheck(
        $encounter_id,
        $actor_id,
        'disarm'
      )
      + $this->resolveSharedSkillCheckBonus(
        $actor_id,
        'athletics',
        [
          'traits' => !empty(
            $params['related_to_diabolic_edict']
          ) ? ['diabolic_edict_task'] : [],
        ]
      );
    $dc = (int) ($params['reflex_dc'] ?? 15)
      + $this->resolveSharedSkillDcBonus(
        $target_id,
        'athletics',
        $actor_id
      );
    $attacks_this_turn = $game_state['turn']['attacks_this_turn'] ?? 0;
    $forced_degree = strtolower(trim((string) ($params['forced_degree'] ?? '')));
    $map = 0;
    $d20 = 0;
    $total = 0;
    if (in_array($forced_degree, ['critical_success', 'success', 'failure', 'critical_failure'], TRUE)) {
      $degree = $forced_degree;
    }
    else {
      $map = $this->combatCalculator->calculateMultipleAttackPenalty($attacks_this_turn, !empty($params['is_agile']));
      $d20 = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $d20 + $athletics + $map;
      $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);
    }

    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $actor_participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;

    $item_dropped = FALSE;
    $grip_weakened = FALSE;
    $attacker_flat_footed = FALSE;
    $state_effect_packets = [];

    if ($degree === 'critical_success') {
      $item_dropped = TRUE;
    }
    elseif ($degree === 'success') {
      $grip_weakened = TRUE;
      if (!isset($game_state['grip_weakened'])) {
        $game_state['grip_weakened'] = [];
      }
      $actor_ref = $actor_participant
        ? json_decode((string) ($actor_participant['entity_ref'] ?? '{}'), TRUE)
        : [];
      $actor_ref = is_array($actor_ref) ? $actor_ref : [];
      $disarming_flair = $actor_ref['features']['featEffects']['feat_overrides']['disarming-flair'] ?? [];
      $game_state['grip_weakened'][$target_id] = [
        'expires_round' => (int) ($game_state['round'] ?? 0) + 1,
        'expires' => is_array($disarming_flair)
          ? (string) (
            $disarming_flair['success_duration']
            ?? 'end_of_your_next_turn'
          )
          : 'start_of_target_next_turn',
      ];
    }
    elseif ($degree === 'critical_failure') {
      if ($actor_participant) {
        $this->encounterActionExecutor->applyParticipantMutationBatch(
          (int) $encounter_id,
          (string) $actor_id,
          [[
            'target' => (string) $actor_id,
            'mutations' => [[
              'kind' => 'condition_apply',
              'condition' => 'flat_footed',
              'value' => 0,
              'duration' => ['type' => 'encounter', 'remaining' => 1],
              'source' => ['action_id' => 'disarm'],
            ]],
          ]],
          'disarm'
        );
        $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
          (string) $actor_id,
          (string) $actor_id,
          'condition',
          'flat_footed',
          'applied',
          0,
          ['encounter_id' => $encounter_id, 'action' => 'disarm', 'degree' => $degree, 'self_inflicted' => TRUE]
        );
      }
      $attacker_flat_footed = TRUE;
    }

    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'disarm',
      (string) $actor_id,
      (string) $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      [
        'degree' => $degree,
        'item_dropped' => $item_dropped,
        'grip_weakened' => $grip_weakened,
        'attacker_flat_footed' => $attacker_flat_footed,
      ]
    );

    if (empty($params['does_not_consume_action'])) {
      $game_state['turn']['attacks_this_turn'] = $attacks_this_turn + 1;
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    }
    $this->resolveSwashbucklerPanacheCheck(
      $encounter_id,
      $actor_id,
      'disarm',
      $degree
    );
    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'disarmed' => $item_dropped,
        'grip_weakened' => $grip_weakened,
        'degree' => $degree,
        'attacker_flat_footed' => $attacker_flat_footed,
        'state_effect_packets' => $state_effect_packets,
        'd20' => $d20,
        'total' => $total,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('disarm', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'degree' => $degree,
          'item_dropped' => $item_dropped,
          'grip_weakened' => $grip_weakened,
          'attacker_flat_footed' => $attacker_flat_footed,
          'state_effect_packets' => $state_effect_packets,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute administer-first-aid intent block with legacy side effects.
   */
  protected function routeAdministerFirstAidIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $actor_participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    $target_participant = ($encounter && $target_id) ? $this->findEncounterParticipantByEntityId($encounter, $target_id) : NULL;

    $med_rank = (int) ($params['medicine_proficiency_rank'] ?? 0);
    if ($med_rank < 1) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Administer First Aid requires Trained Medicine.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $healing_plaster = NULL;
    if (empty($params['has_healers_tools'])
      && $this->transientCampaignItems !== NULL
      && $actor_id !== NULL
      && $campaign_id > 0) {
      $healing_plaster = $this->transientCampaignItems->findUsable(
        (string) $actor_id,
        'spell:healing_plaster',
        $campaign_id,
        'administer_first_aid'
      );
    }
    if (empty($params['has_healers_tools']) && $healing_plaster === NULL) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Administer First Aid requires healer\'s tools.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $tools_penalty = !empty($params['is_improvised_tools']) ? -2 : 0;

    $mode = $params['mode'] ?? 'stabilize';
    if (!in_array($mode, ['stabilize', 'stop_bleeding'], TRUE)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => "Unknown First Aid mode '{$mode}'. Use 'stabilize' or 'stop_bleeding'."],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $first_aid_key = $target_id . ':' . $mode;
    $current_round = $game_state['round'] ?? 0;
    if (isset($game_state['first_aid_used'][$first_aid_key]) && $game_state['first_aid_used'][$first_aid_key] === $current_round) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Cannot Administer First Aid on the same condition and target twice in the same round.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $medicine_bonus = (int) ($params['medicine_bonus'] ?? 0);
    if ($healing_plaster !== NULL) {
      $used_plaster = $this->transientCampaignItems->use(
        (string) $healing_plaster['item_instance_id'],
        (string) $actor_id,
        $campaign_id,
        'administer_first_aid'
      );
      $medicine_bonus += (int) (
        $used_plaster['benefits']['medicine_item_bonus'] ?? 0
      );
    }
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $medicine_bonus + $tools_penalty;

    $afa_result = $this->processAdministerFirstAid(
      $target_participant,
      $actor_participant,
      $mode,
      $total,
      $d20,
      $params,
      $encounter_id
    );

    $game_state['first_aid_used'][$first_aid_key] = $current_round;
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
    $result = array_merge($afa_result, [
      'd20' => $d20,
      'total' => $total,
      'mode' => $mode,
      'tools_penalty' => $tools_penalty,
    ]);
    $degree = strtolower(trim((string) ($afa_result['degree'] ?? '')));
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && !empty($target_id)) {
      $event_type = match ($degree) {
        'critical_success' => 'administer_first_aid_critical_success',
        'success' => 'administer_first_aid_success',
        'failure' => 'administer_first_aid_failure',
        'critical_failure' => 'administer_first_aid_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter administer first aid (%s) for %s (%s)', (string) $mode, (string) $target_id, $degree),
          [
            'target_entity_ref' => (string) $target_id,
            'relationship_type' => 'care',
            'relationship_status' => 'known',
            'degree' => $degree,
            'mode' => (string) $mode,
            'idempotency_key' => sha1(json_encode([
              'encounter_administer_first_aid' => TRUE,
              'event_type' => $event_type,
              'campaign_id' => $campaign_id,
              'source' => (string) $actor_id,
              'target' => (string) $target_id,
              'degree' => $degree,
              'mode' => (string) $mode,
              'd20' => $d20,
              'total' => $total,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }

    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'administer_first_aid',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'mode' => $mode,
        'degree' => $afa_result['degree'] ?? NULL,
      ]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('administer_first_aid', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'mode' => $mode,
          'degree' => $afa_result['degree'] ?? NULL,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute treat-poison intent block with legacy side effects.
   */
  protected function routeTreatPoisonIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $med_rank = (int) ($params['medicine_proficiency_rank'] ?? 0);
    if ($med_rank < 1) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Treat Poison requires Trained Medicine.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    if (empty($params['has_healers_tools'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Treat Poison requires healer\'s tools.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $poison_key = ($target_id ?? $actor_id) . ':poison';
    if (!empty($game_state['poison_treated'][$poison_key])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Can only treat one poison per save for this target.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $med_bonus = (int) ($params['medicine_bonus'] ?? 0);
    $poison_dc = (int) ($params['poison_dc'] ?? 15);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $med_bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $poison_dc, $d20);

    $treated = in_array($degree, ['critical_success', 'success'], TRUE);
    if ($treated) {
      $game_state['poison_treated'][$poison_key] = TRUE;
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $actor_disposition = $this->resolveActorDispositionService();
    $effective_target = $target_id ?: $actor_id;
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && !empty($effective_target)) {
      $event_type = match ($degree) {
        'critical_success' => 'treat_poison_critical_success',
        'success' => 'treat_poison_success',
        'failure' => 'treat_poison_failure',
        'critical_failure' => 'treat_poison_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter treat poison for %s (%s)', (string) $effective_target, (string) $degree),
          [
            'target_entity_ref' => (string) $effective_target,
            'relationship_type' => 'care',
            'relationship_status' => 'known',
            'degree' => $degree,
            'treated' => $treated,
            'idempotency_key' => sha1(json_encode([
              'encounter_treat_poison' => TRUE,
              'event_type' => $event_type,
              'campaign_id' => $campaign_id,
              'source' => (string) $actor_id,
              'target' => (string) $effective_target,
              'degree' => $degree,
              'd20' => $d20,
              'total' => $total,
              'dc' => $poison_dc,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'treat_poison',
      (string) $actor_id,
      $effective_target !== NULL ? (string) $effective_target : NULL,
      $params
    );
    $result = [
      'treated' => $treated,
      'degree' => $degree,
      'd20' => $d20,
      'total' => $total,
      'dc' => $poison_dc,
    ];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('treat_poison', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'degree' => $degree,
          'treated' => $treated,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute battle-medicine intent block with legacy side effects.
   */
  protected function routeBattleMedicineIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $med_rank = (int) ($params['medicine_proficiency_rank'] ?? 0);
    if ($med_rank < 1) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Battle Medicine requires Trained Medicine.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    if (empty($params['has_healers_tools'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Battle Medicine requires healer\'s tools.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $effective_target = $target_id ?? $actor_id;
    $immunity_key = $actor_id . ':' . $effective_target;
    if (!empty($game_state['battle_medicine_immune'][$immunity_key])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Target is immune to this healer\'s Battle Medicine for 1 day.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $dc_table = [1 => 15, 2 => 20, 3 => 30, 4 => 40];
    $hp_bonus = [1 => 0, 2 => 10, 3 => 30, 4 => 50];
    $rank_key = min(4, max(1, $med_rank));
    $dc = (int) ($params['override_dc'] ?? $dc_table[$rank_key]);
    $med_bonus = (int) ($params['medicine_bonus'] ?? 0);
    $item_bonus = !empty($params['is_improvised_tools']) ? -2 : 0;

    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $d8a = $this->numberGenerationService->rollPathfinderDie(8);
    $d8b = $this->numberGenerationService->rollPathfinderDie(8);
    $total = $d20 + $med_bonus + $item_bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $healed = 0;
    $damage = 0;
    if ($degree === 'critical_success') {
      $healed = (($d8a + $d8b) + $hp_bonus[$rank_key]) * 2;
    }
    elseif ($degree === 'success') {
      $healed = ($d8a + $d8b) + $hp_bonus[$rank_key];
    }
    elseif ($degree === 'critical_failure') {
      $damage = $this->numberGenerationService->rollPathfinderDie(8);
    }

    $game_state['battle_medicine_immune'][$immunity_key] = TRUE;
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && !empty($effective_target)) {
      $event_type = match ($degree) {
        'critical_success' => 'battle_medicine_critical_success',
        'success' => 'battle_medicine_success',
        'failure' => 'battle_medicine_failure',
        'critical_failure' => 'battle_medicine_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter battle medicine for %s (%s)', (string) $effective_target, (string) $degree),
          [
            'target_entity_ref' => (string) $effective_target,
            'relationship_type' => 'care',
            'relationship_status' => 'known',
            'degree' => $degree,
            'healed' => $healed,
            'damage' => $damage,
            'idempotency_key' => sha1(json_encode([
              'encounter_battle_medicine' => TRUE,
              'event_type' => $event_type,
              'campaign_id' => $campaign_id,
              'source' => (string) $actor_id,
              'target' => (string) $effective_target,
              'degree' => $degree,
              'healed' => $healed,
              'damage' => $damage,
              'd20' => $d20,
              'total' => $total,
              'dc' => $dc,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }
    $result = [
      'degree' => $degree,
      'healed' => $healed,
      'damage' => $damage,
      'dc' => $dc,
      'd20' => $d20,
      'total' => $total,
      'removes_wounded' => FALSE,
      'mutations' => [],
    ];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'battle_medicine',
      (string) $actor_id,
      $effective_target !== NULL ? (string) $effective_target : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('battle_medicine', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'degree' => $degree,
          'healed' => $healed,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $effective_target),
      ],
    ];
  }

  /**
   * Router seam: execute recall-knowledge intent block with legacy side effects.
   */
  protected function routeRecallKnowledgeIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state
  ): array {
    if (!empty($params['dc'])) {
      $dc = (int) $params['dc'];
    }
    else {
      $rk_service = new RecallKnowledgeService(new DcAdjustmentService());
      $dc_result = $rk_service->computeDc(
        $params['subject_type'] ?? 'general',
        (int) ($params['level'] ?? 0),
        $params['rarity'] ?? 'common',
        (int) ($params['spell_rank'] ?? 0),
        $params['availability'] ?? 'trained'
      );
      $dc = $dc_result['dc'];
    }

    $skill_used = $params['skill_used'] ?? 'arcana';
    $skill_bonus = (int) ($params['skill_bonus'] ?? 0);
    $recall_overrides = $actor_id !== NULL
      ? $this->characterStateService->getFeatOverrides(
          $actor_id,
          'recall_knowledge'
        )
      : [];
    if ($actor_id !== NULL) {
      $actor_index = $this->findDungeonEntityIndexByInstanceId(
        $params['dungeon_data'] ?? [],
        $actor_id
      );
      $actor_state = $actor_index !== NULL
        ? $this->loadCanonicalCharacterState(
            $params['dungeon_data']['entities'][$actor_index],
            (int) ($params['campaign_id'] ?? 0)
          )
        : NULL;
      $prey = array_map(
        'strval',
        (array) ($actor_state['ranger_state']['prey'] ?? [])
      );
      if (in_array((string) $target_id, $prey, TRUE)) {
        $skill_bonus += 2;
      }
    }
    $rolls = [$this->numberGenerationService->rollPathfinderDie(20)];
    if ($actor_id !== NULL
      && !empty(
        $game_state['pending_roll_fortune'][$actor_id]
          ['recall_knowledge']
      )) {
      $rolls[] = $this->numberGenerationService->rollPathfinderDie(20);
      unset(
        $game_state['pending_roll_fortune'][$actor_id]
          ['recall_knowledge']
      );
    }
    $d20 = max($rolls);
    $total = $d20 + $skill_bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $attempt_key = $actor_id . ':' . ($target_id ?? 'general');
    if (!empty($game_state['recall_knowledge_attempts'][$attempt_key])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Cannot re-attempt Recall Knowledge on the same target without new information.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $game_state['recall_knowledge_attempts'][$attempt_key] = TRUE;

    $outcome = RecallKnowledgeService::resolveOutcome(
      $degree,
      $params,
      $recall_overrides !== []
    );
    $player_msg = $outcome['player_facing_message'];
    $info = $outcome['info'];
    $bonus_detail = $outcome['bonus_detail'];
    if ($actor_id !== NULL
      && $target_id !== NULL
      && in_array($degree, ['success', 'critical_success'], TRUE)
      && !empty(
      $this->characterStateService->getFeatOverrides(
        $actor_id,
        'rogue-racket'
      )['recall_knowledge_flat_footed_on_success']
      )) {
      $encounter_id = (int) ($game_state['encounter_id'] ?? 0);
      $encounter = $encounter_id > 0
        ? $this->encounterStore->loadEncounter($encounter_id)
        : NULL;
      $target = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
        : NULL;
      if (is_array($target)) {
        $target_data = json_decode((string) (
          $target['entity_ref'] ?? '{}'
        ), TRUE);
        $target_data = is_array($target_data) ? $target_data : [];
        $target_data['flat_footed_to'][$actor_id] = [
          'source' => 'mastermind-racket',
          'expires_round' => (int) ($game_state['round'] ?? 0)
            + ($degree === 'critical_success' ? 1 : 0),
          'duration' => $degree === 'critical_success'
            ? 'one_minute'
            : 'until_start_of_source_next_turn',
        ];
        $this->encounterStore->updateParticipant(
          (int) $target['id'],
          ['entity_ref' => json_encode(
            $target_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
      }
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $result = [
      'degree' => $degree,
      'skill_used' => $skill_used,
      'dc' => $dc,
      'd20' => $d20,
      'natural_rolls' => $rolls,
      'total' => $total,
      'player_facing_message' => $player_msg,
      'info' => $info,
      'bonus_detail' => $bonus_detail,
      'dubious_knowledge' => $outcome['dubious'],
      'secret' => TRUE,
      'monster_hunter_bonus_applied' => (
        $degree === 'critical_success'
        && $actor_id !== NULL
        && $this->characterStateService->getFeatOverrides(
          $actor_id,
          'monster-hunter'
        ) !== []
      ),
    ];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'recall_knowledge',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'degree' => $degree,
        'skill_used' => $skill_used,
        'secret' => TRUE,
      ]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('recall_knowledge', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'skill_used' => $skill_used,
          'degree' => $degree,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute hide intent block with legacy side effects.
   */
  protected function routeHideIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    if (empty($params['has_cover']) && empty($params['has_concealment'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Hide requires cover or concealment.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $stealth_bonus = (int) ($params['stealth_bonus'] ?? 0);
    $chameleon_bonus = 0;
    if (($params['heritage'] ?? '') === 'chameleon') {
      $terrain_color = $params['terrain_color_tag'] ?? '';
      $char_color = $params['coloration_tag'] ?? '';
      if ($terrain_color !== '' && $char_color !== '' && $terrain_color === $char_color) {
        $existing_circumstance = (int) ($params['circumstance_bonus'] ?? 0);
        $chameleon_bonus = max(0, 2 - $existing_circumstance);
        $stealth_bonus += $chameleon_bonus;
      }
    }

    $observer_ids = $params['observer_ids'] ?? [];
    $perception_dcs = $params['perception_dcs'] ?? [];
    if (!isset($game_state['visibility'])) {
      $game_state['visibility'] = [];
    }

    $hide_results = [];
    foreach ($observer_ids as $obs_id) {
      $perc_dc = (int) ($perception_dcs[$obs_id] ?? 15);
      $d20 = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $d20 + $stealth_bonus;
      $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $perc_dc, $d20);
      if (in_array($degree, ['critical_success', 'success'], TRUE)) {
        $game_state['visibility'][$obs_id][$actor_id] = 'hidden';
      }
      else {
        $game_state['visibility'][$obs_id][$actor_id] = 'observed';
      }
      $hide_results[$obs_id] = ['degree' => $degree, 'visibility' => $game_state['visibility'][$obs_id][$actor_id]];
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'hide',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = [
      'hide_results' => $hide_results,
      'observer_count' => count($observer_ids),
      'secret' => TRUE,
      'chameleon_bonus_applied' => $chameleon_bonus > 0 ? $chameleon_bonus : NULL,
    ];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'observer_count' => count($observer_ids),
        'secret' => TRUE,
      ]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('hide', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'observer_count' => count($observer_ids),
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute sneak intent block with legacy side effects.
   */
  protected function routeSneakIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data = [],
    int $campaign_id = 0
  ): array {
    if (!is_array($params['to_hex'] ?? NULL)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Sneak requires a destination hex.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $observer_ids = $params['observer_ids'] ?? [];
    $encounter = !empty($game_state['encounter_id'])
      ? $this->encounterStore->loadEncounter(
        (int) $game_state['encounter_id']
      )
      : NULL;
    $participants = (array) ($encounter['participants'] ?? []);
    $participant_map = [];
    foreach ($participants as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $participant_ref = (string) (
        $participant['entity_id'] ?? $participant['id'] ?? ''
      );
      if ($participant_ref !== '') {
        $participant_map[$participant_ref] = $participant;
      }
    }
    $actor = $participant_map[(string) $actor_id] ?? [];
    if ($observer_ids !== [] && $actor === []) {
      throw new \RuntimeException(
        'Sneak requires the canonical moving actor participant.'
      );
    }

    $hidden_observers = [];
    foreach ($observer_ids as $obs_id) {
      $visibility = $game_state['visibility'][$obs_id][$actor_id] ?? 'observed';
      if (in_array($visibility, ['hidden', 'undetected', 'unnoticed'], TRUE)) {
        $hidden_observers[(string) $obs_id] = TRUE;
      }
    }
    if ($hidden_observers === [] && !empty($observer_ids)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Sneak requires Hidden (or Undetected) status. Use Hide first.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $speed = (int) ($params['speed'] ?? 25);
    $sneak_bonus_distance = max(
      0,
      (int) ($params['sneak_distance_bonus'] ?? 0)
    );
    $sneak_distance = max(
      0,
      min(
        $speed,
        ((int) floor(
          max(0, $speed - 10 + $sneak_bonus_distance)
          / 5
        )) * 5
      )
    );
    $ends_obscured = !empty($params['ends_in_cover'])
      || !empty($params['ends_in_concealment']);
    if (!$ends_obscured) {
      foreach ($observer_ids as $obs_id) {
        $game_state['visibility'][$obs_id][$actor_id] = 'observed';
      }
    }

    $stealth_bonus = (int) ($params['stealth_bonus'] ?? 0);
    $chameleon_bonus = 0;
    if (($params['heritage'] ?? '') === 'chameleon') {
      $terrain_color = $params['terrain_color_tag'] ?? '';
      $char_color = $params['coloration_tag'] ?? '';
      if ($terrain_color !== '' && $char_color !== '' && $terrain_color === $char_color) {
        $existing_circumstance = (int) ($params['circumstance_bonus'] ?? 0);
        $chameleon_bonus = max(0, 2 - $existing_circumstance);
        $stealth_bonus += $chameleon_bonus;
      }
    }
    $perception_dcs = $params['perception_dcs'] ?? [];
    $sensory_perception = $this->sensoryPerception
      ?? new SensoryPerceptionService($this->combatEffectModifier);

    $sneak_results = [];
    foreach ($observer_ids as $obs_id) {
      $current_vis = $game_state['visibility'][$obs_id][$actor_id] ?? 'observed';
      if (!in_array($current_vis, ['hidden', 'undetected', 'unnoticed'], TRUE)) {
        $sneak_results[$obs_id] = ['degree' => NULL, 'visibility' => 'observed'];
        continue;
      }
      $observer = $participant_map[(string) $obs_id] ?? [];
      if ($observer === []) {
        throw new \RuntimeException(
          "Sneak requires observer '{$obs_id}' participant state."
        );
      }
      $observer_context = is_array(
        $params['observer_contexts'][$obs_id] ?? NULL
      ) ? $params['observer_contexts'][$obs_id] : [];
      $line_of_sight = array_key_exists(
        'line_of_sight',
        $observer_context
      ) ? !empty($observer_context['line_of_sight']) : TRUE;
      $vision = $sensory_perception->resolveCheckContext(
        $observer,
        $actor,
        [
          'sense' => 'vision',
          'light_level' => (string) (
            $game_state['environment']['light_level'] ?? 'bright'
          ),
          'barrier_between' => !$line_of_sight,
        ]
      );
      $hearing = $sensory_perception->resolveCheckContext(
        $observer,
        $actor,
        [
          'sense' => 'hearing',
          'sound_volume' => 'movement',
        ]
      );
      $perception_triggered = !empty($vision['available'])
        || !empty($hearing['available']);
      if (!$perception_triggered) {
        $sneak_results[$obs_id] = [
          'degree' => NULL,
          'visibility' => $current_vis,
          'reason' => 'no_perception_trigger',
        ];
        continue;
      }
      $perc_dc = (int) ($perception_dcs[$obs_id] ?? 15);
      $d20 = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $d20 + $stealth_bonus;
      $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $perc_dc, $d20);
      if (!in_array($degree, ['critical_success', 'success'], TRUE)) {
        $game_state['visibility'][$obs_id][$actor_id] = 'observed';
      }
      $sneak_results[$obs_id] = ['degree' => $degree, 'visibility' => $game_state['visibility'][$obs_id][$actor_id]];
    }

    $movement_result = $this->encounterActionExecutor->processStride(
      (int) ($game_state['encounter_id'] ?? 0),
      (string) $actor_id,
      $params + [
        'max_distance_ft_override' => $sneak_distance,
      ],
      $game_state,
      $dungeon_data,
      $campaign_id
    );
    if (!empty($movement_result['error'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => $movement_result,
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    if (!$ends_obscured) {
      foreach ($observer_ids as $obs_id) {
        $game_state['visibility'][$obs_id][$actor_id] = 'observed';
      }
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'sneak',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = [
      'sneak_results' => $sneak_results,
      'movement_allowance_ft' => $sneak_distance,
      'movement_penalty_ft' => max(0, $speed - $sneak_distance),
      'movement_result' => $movement_result,
      'secret' => TRUE,
      'chameleon_bonus_applied' => $chameleon_bonus > 0 ? $chameleon_bonus : NULL,
    ];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'observer_count' => count($observer_ids),
        'secret' => TRUE,
      ]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => (array) ($movement_result['mutations'] ?? []),
      'events' => [
        GameEventLogger::buildEvent('sneak', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'observer_count' => count($observer_ids),
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute conceal-object intent block with legacy side effects.
   */
  protected function routeConcealObjectIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $stealth_bonus = (int) ($params['stealth_bonus'] ?? 0);
    $observer_ids = $params['observer_ids'] ?? [];
    $perception_dcs = $params['perception_dcs'] ?? [];
    $item_id = $params['item_id'] ?? NULL;

    if (!isset($game_state['concealed_objects'])) {
      $game_state['concealed_objects'] = [];
    }

    $conceal_results = [];
    $concealed_to_all = TRUE;
    foreach ($observer_ids as $obs_id) {
      $perc_dc = (int) ($perception_dcs[$obs_id] ?? 15);
      $d20 = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $d20 + $stealth_bonus;
      $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $perc_dc, $d20);
      if (in_array($degree, ['critical_success', 'success'], TRUE)) {
        $conceal_results[$obs_id] = ['degree' => $degree, 'concealed' => TRUE];
      }
      else {
        $conceal_results[$obs_id] = ['degree' => $degree, 'concealed' => FALSE];
        $concealed_to_all = FALSE;
      }
    }

    if ($item_id && $concealed_to_all && !empty($observer_ids)) {
      $game_state['concealed_objects'][$actor_id . ':' . $item_id] = TRUE;
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'conceal_object',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = [
      'concealed_results' => $conceal_results,
      'item_id' => $item_id,
      'secret' => TRUE,
    ];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'item_id' => $item_id,
        'observer_count' => count($observer_ids),
        'secret' => TRUE,
      ]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('conceal_object', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'item_id' => $item_id,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute palm-object intent block with legacy side effects.
   */
  protected function routePalmObjectIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $thievery_bonus = (int) ($params['thievery_bonus'] ?? 0);
    $observer_ids = $params['observer_ids'] ?? [];
    $perception_dcs = $params['perception_dcs'] ?? [];
    $item_id = $params['item_id'] ?? NULL;

    if (!isset($game_state['palmed_objects'])) {
      $game_state['palmed_objects'] = [];
    }

    $palm_results = [];
    $palmed_from_all = TRUE;
    foreach ($observer_ids as $obs_id) {
      $perc_dc = (int) ($perception_dcs[$obs_id] ?? 15);
      $d20 = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $d20 + $thievery_bonus;
      $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $perc_dc, $d20);
      if (in_array($degree, ['critical_success', 'success'], TRUE)) {
        $palm_results[$obs_id] = ['degree' => $degree, 'hidden' => TRUE];
      }
      else {
        $palm_results[$obs_id] = ['degree' => $degree, 'hidden' => FALSE];
        $palmed_from_all = FALSE;
      }
    }

    if ($item_id && $palmed_from_all && !empty($observer_ids)) {
      $game_state['palmed_objects'][$actor_id . ':' . $item_id] = TRUE;
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'palm_object',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = [
      'palm_results' => $palm_results,
      'item_id' => $item_id,
      'secret' => TRUE,
    ];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'item_id' => $item_id,
        'observer_count' => count($observer_ids),
        'secret' => TRUE,
      ]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('palm_object', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'item_id' => $item_id,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute steal intent block with legacy side effects.
   */
  protected function routeStealIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $thievery_bonus = (int) ($params['thievery_bonus'] ?? 0);
    $target_id = $params['target_id'] ?? NULL;
    $observer_ids = $params['observer_ids'] ?? [];
    $perception_dc = (int) ($params['perception_dc'] ?? 15);
    $item_id = $params['item_id'] ?? NULL;

    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $thievery_bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $perception_dc, $d20);

    $stolen = FALSE;
    $observers_alerted = [];
    if (in_array($degree, ['critical_success', 'success'], TRUE)) {
      $stolen = TRUE;
      if ($item_id) {
        if (!isset($game_state['stolen_items'])) {
          $game_state['stolen_items'] = [];
        }
        $game_state['stolen_items'][] = ['actor' => $actor_id, 'from' => $target_id, 'item_id' => $item_id];
      }
    }
    elseif ($degree === 'critical_failure') {
      $observers_alerted = array_merge([$target_id], $observer_ids);
      $observers_alerted = array_filter($observers_alerted);
      if (!isset($game_state['steal_awareness'])) {
        $game_state['steal_awareness'] = [];
      }
      foreach ($observers_alerted as $aware_id) {
        $game_state['steal_awareness'][$aware_id][$actor_id] = TRUE;
      }
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $result = [
      'degree' => $degree,
      'stolen' => $stolen,
      'observers_alerted' => array_values($observers_alerted),
      'secret' => TRUE,
    ];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'steal',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('steal', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'target_id' => $target_id,
          'degree' => $degree,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute disable-device intent block with legacy side effects.
   */
  protected function routeDisableDeviceIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $thievery_rank = (int) ($params['thievery_proficiency_rank'] ?? 0);
    if ($thievery_rank < 1) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Disable a Device requires Trained Thievery.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $device_id = $params['device_id'] ?? NULL;
    $dc = (int) ($params['dc'] ?? 20);
    $has_tools = !empty($params['has_thieves_tools']);
    if (!$has_tools) {
      $dc += 5;
    }

    $thievery_bonus = (int) ($params['thievery_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $thievery_bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $disabled = FALSE;
    $triggered = FALSE;
    if (!isset($game_state['device_states'])) {
      $game_state['device_states'] = [];
    }
    if ($degree === 'critical_failure') {
      $triggered = TRUE;
      if ($device_id) {
        $game_state['device_states'][$device_id]['triggered'] = TRUE;
      }
    }
    elseif (in_array($degree, ['critical_success', 'success'], TRUE)) {
      if ($device_id) {
        $successes_needed = (int) ($params['successes_needed'] ?? 1);
        $successes_so_far = (int) ($game_state['device_states'][$device_id]['successes'] ?? 0) + 1;
        $game_state['device_states'][$device_id]['successes'] = $successes_so_far;
        if ($successes_so_far >= $successes_needed) {
          $disabled = TRUE;
          $game_state['device_states'][$device_id]['disabled'] = TRUE;
        }
      }
      else {
        $disabled = TRUE;
      }
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
    $result = [
      'degree' => $degree,
      'disabled' => $disabled,
      'triggered' => $triggered,
      'used_tools' => $has_tools,
      'secret' => TRUE,
    ];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'disable_device',
      (string) $actor_id,
      $device_id !== NULL ? (string) $device_id : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('disable_device', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'device_id' => $device_id,
          'degree' => $degree,
          'triggered' => $triggered,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute pick-lock intent block with legacy side effects.
   */
  protected function routePickLockIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $thievery_rank = (int) ($params['thievery_proficiency_rank'] ?? 0);
    if ($thievery_rank < 1) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Pick a Lock requires Trained Thievery.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $lock_id = $params['lock_id'] ?? NULL;
    if ($lock_id && !empty($game_state['lock_states'][$lock_id]['jammed'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'This lock is jammed and cannot be picked until repaired.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $lock_quality_dcs = ['simple' => 15, 'average' => 20, 'good' => 25, 'superior' => 30];
    $lock_quality = $params['lock_quality'] ?? 'average';
    $dc = $lock_quality_dcs[$lock_quality] ?? 20;
    $has_tools = !empty($params['has_thieves_tools']);
    if (!$has_tools) {
      $dc += 5;
    }

    $thievery_bonus = (int) ($params['thievery_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $thievery_bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $unlocked = FALSE;
    $jammed = FALSE;
    if (!isset($game_state['lock_states'])) {
      $game_state['lock_states'] = [];
    }
    if ($degree === 'critical_failure') {
      $jammed = TRUE;
      if ($lock_id) {
        $game_state['lock_states'][$lock_id]['jammed'] = TRUE;
      }
    }
    elseif (in_array($degree, ['critical_success', 'success'], TRUE)) {
      $unlocked = TRUE;
      if ($lock_id) {
        $game_state['lock_states'][$lock_id]['locked'] = FALSE;
      }
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
    $result = [
      'degree' => $degree,
      'unlocked' => $unlocked,
      'jammed' => $jammed,
      'lock_quality' => $lock_quality,
      'used_tools' => $has_tools,
      'secret' => TRUE,
    ];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'pick_lock',
      (string) $actor_id,
      $lock_id !== NULL ? (string) $lock_id : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('pick_lock', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'lock_id' => $lock_id,
          'lock_quality' => $lock_quality,
          'degree' => $degree,
          'jammed' => $jammed,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute disable-hazard intent block with legacy side effects.
   */
  protected function routeDisableHazardIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data
  ): array {
    $hazard_id = $params['hazard_id'] ?? NULL;
    if (!$hazard_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'hazard_id required.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $hazard_ref = &$this->hazardService->findHazardByInstanceId($hazard_id, $dungeon_data);
    if ($hazard_ref === NULL) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Hazard not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $skill_rank = (int) ($params['skill_proficiency_rank'] ?? 0);
    $skill_bonus = (int) ($params['skill_bonus'] ?? 0);
    $disable_result = $this->hazardService->disableHazard($hazard_ref, $skill_bonus, $skill_rank);
    $xp = 0;
    if (!empty($disable_result['disabled'])) {
      $xp = $this->hazardService->awardHazardXp($game_state, $hazard_ref, (int) ($game_state['party_level'] ?? 1));
    }

    $phase_transition = NULL;
    if (!empty($disable_result['triggered']) && (($hazard_ref['complexity'] ?? 'simple') === 'complex')) {
      $initiative = $this->hazardService->rollComplexHazardInitiative($hazard_ref);
      $phase_transition = ['type' => 'encounter_continue', 'hazard_initiative' => $initiative, 'hazard_id' => $hazard_id];
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'disable_hazard',
      (string) $actor_id,
      $hazard_id !== NULL ? (string) $hazard_id : NULL,
      $params
    );
    $result = array_merge($disable_result, ['xp_awarded' => $xp, 'hazard_id' => $hazard_id]);
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'hazard_id' => $hazard_id,
        'degree' => $disable_result['degree'] ?? NULL,
        'disabled' => $disable_result['disabled'] ?? FALSE,
        'triggered' => $disable_result['triggered'] ?? FALSE,
      ]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('disable_hazard', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'hazard_id' => $hazard_id,
          'degree' => $disable_result['degree'],
          'disabled' => $disable_result['disabled'],
          'triggered' => $disable_result['triggered'] ?? FALSE,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
      'phase_transition' => $phase_transition,
    ];
  }

  /**
   * Router seam: execute attack-hazard intent block with legacy side effects.
   */
  protected function routeAttackHazardIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data
  ): array {
    $hazard_id = $params['hazard_id'] ?? NULL;
    if (!$hazard_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'hazard_id required.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $hazard_ref = &$this->hazardService->findHazardByInstanceId($hazard_id, $dungeon_data);
    if ($hazard_ref === NULL) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Hazard not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $damage_amount = (int) ($params['damage'] ?? 0);
    $damage_result = $this->hazardService->applyDamageToHazard($hazard_ref, $damage_amount);
    $xp = 0;
    if (!empty($damage_result['disabled'])) {
      $xp = $this->hazardService->awardHazardXp($game_state, $hazard_ref, (int) ($game_state['party_level'] ?? 1));
    }

    $phase_transition = NULL;
    if (!empty($damage_result['triggered']) && (($hazard_ref['complexity'] ?? 'simple') === 'complex')) {
      $initiative = $this->hazardService->rollComplexHazardInitiative($hazard_ref);
      $phase_transition = ['type' => 'encounter_continue', 'hazard_initiative' => $initiative, 'hazard_id' => $hazard_id];
    }

    $action_cost = (int) ($params['action_cost'] ?? 1);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'attack_hazard',
      (string) $actor_id,
      (string) $hazard_id,
      $params
    );
    $result = array_merge($damage_result, ['xp_awarded' => $xp, 'hazard_id' => $hazard_id]);
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'hazard_id' => $hazard_id,
        'damage' => $damage_amount,
        'triggered' => $damage_result['triggered'] ?? FALSE,
        'disabled' => $damage_result['disabled'] ?? FALSE,
      ]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('attack_hazard', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'hazard_id' => $hazard_id,
          'damage' => $damage_amount,
          'triggered' => $damage_result['triggered'] ?? FALSE,
          'disabled' => $damage_result['disabled'] ?? FALSE,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
      'phase_transition' => $phase_transition,
    ];
  }

  /**
   * Router seam: execute counteract-hazard intent block with legacy side effects.
   */
  protected function routeCounteractHazardIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data
  ): array {
    $hazard_id = $params['hazard_id'] ?? NULL;
    if (!$hazard_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'hazard_id required.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $hazard_ref = &$this->hazardService->findHazardByInstanceId($hazard_id, $dungeon_data);
    if ($hazard_ref === NULL) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Hazard not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $counteract_level = (int) ($params['counteract_level'] ?? 0);
    $counteract_bonus = (int) ($params['counteract_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $counteract_bonus;
    $counteract_result = $this->hazardService->counteractMagicalHazard($hazard_ref, $counteract_level, $total, $d20);
    $xp = 0;
    if (!empty($counteract_result['counteracted'])) {
      $xp = $this->hazardService->awardHazardXp($game_state, $hazard_ref, (int) ($game_state['party_level'] ?? 1));
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'counteract_hazard',
      (string) $actor_id,
      (string) $hazard_id,
      $params
    );
    $result = array_merge($counteract_result, ['xp_awarded' => $xp, 'hazard_id' => $hazard_id]);
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'hazard_id' => $hazard_id,
        'degree' => $counteract_result['degree'] ?? NULL,
        'counteracted' => $counteract_result['counteracted'] ?? FALSE,
      ]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('counteract_hazard', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'hazard_id' => $hazard_id,
          'degree' => $counteract_result['degree'],
          'counteracted' => $counteract_result['counteracted'] ?? FALSE,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute activate-item intent block with legacy side effects.
   */
  protected function routeActivateItemIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $item_id = $params['item_instance_id'] ?? NULL;
    $item_data = $params['item_data'] ?? [];
    if (!$item_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'activate_item requires params.item_instance_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $char_state = $params['char_state'] ?? [];
    $activate_result = $this->magicItemService->activateItem($actor_id, $item_id, $item_data, $char_state, $game_state);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - ($activate_result['actions_cost'] ?? 1));
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'activate_item',
      (string) $actor_id,
      (string) $item_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['item_instance_id' => $item_id, 'success' => $activate_result['success'] ?? FALSE]
    );
    return [
      'result' => array_merge((array) $activate_result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('activate_item', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'item_instance_id' => $item_id,
          'success' => $activate_result['success'],
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute sustain-activation intent block with legacy side effects.
   */
  protected function routeSustainActivationIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $item_id = $params['item_instance_id'] ?? NULL;
    if (!$item_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'sustain_activation requires params.item_instance_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $sustain_result = $this->magicItemService->sustainActivation($actor_id, $item_id, $game_state);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'sustain_activation',
      (string) $actor_id,
      (string) $item_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['item_instance_id' => $item_id, 'success' => $sustain_result['success'] ?? FALSE]
    );
    return [
      'result' => array_merge((array) $sustain_result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('sustain_activation', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'item_instance_id' => $item_id,
          'success' => $sustain_result['success'],
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute dismiss-activation intent block with legacy side effects.
   */
  protected function routeDismissActivationIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $item_id = $params['item_instance_id'] ?? NULL;
    if (!$item_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'dismiss_activation requires params.item_instance_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $dismiss_result = $this->magicItemService->dismissActivation($actor_id, $item_id, $game_state);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'dismiss_activation',
      (string) $actor_id,
      (string) $item_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['item_instance_id' => $item_id, 'success' => $dismiss_result['success'] ?? TRUE]
    );
    return [
      'result' => array_merge((array) $dismiss_result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('dismiss_activation', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'item_instance_id' => $item_id,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute sustain-spell intent block with legacy side effects.
   */
  protected function routeSustainSpellIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    int $encounter_id = 0,
    int $campaign_id = 0,
    array $dungeon_data = []
  ): array {
    $spell_id = $params['spell_id'] ?? NULL;
    if (!$spell_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'sustain_spell requires params.spell_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $current_round = (int) ($game_state['round'] ?? 1);
    $sustained = $game_state['spells']['sustained'][$actor_id][$spell_id] ?? NULL;
    if ($sustained === NULL) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => "Spell '{$spell_id}' is not currently sustained by this caster."],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    if (!empty($params['repeat_aoe_action'])) {
      $repeat_action = is_array($sustained['repeat_action'] ?? NULL)
        ? $sustained['repeat_action']
        : [];
      if ($repeat_action === []
        || (is_numeric($sustained['expires_at'] ?? NULL)
          && (int) $sustained['expires_at'] <= time())
        || ($current_round <= (int) ($sustained['start_round'] ?? 0))
        || (int) ($sustained['last_repeat_round'] ?? 0)
          === $current_round) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => [
              'error' => 'Repeat spell area action is unavailable this turn.',
            ],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      $remaining = max(0, (int) (
        $sustained['repeat_uses_remaining'] ?? PHP_INT_MAX
      ));
      if ($remaining <= 0) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => [
              'error' => 'Repeat spell attack uses are exhausted.',
            ],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      $repeat_result = strtolower((string) (
        $repeat_action['type'] ?? 'aoe'
      )) === 'spell_attack'
        ? $this->encounterActionExecutor->repeatCanonicalSpellAttack(
          $encounter_id,
          (string) $actor_id,
          (string) (
            $params['target_id'] ?? $target_id ?? ''
          ),
          $repeat_action,
          (int) ($sustained['cast_rank'] ?? 1),
          (array) ($sustained['runtime_context'] ?? [])
        )
        : $this->encounterActionExecutor->repeatCanonicalAoeAction(
          $encounter_id,
          (string) $actor_id,
          $repeat_action
        );
      $game_state['spells']['sustained'][$actor_id][$spell_id]
        ['last_repeat_round'] = $current_round;
      $game_state['turn']['actions_remaining'] = max(
        0,
        ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      $remaining--;
      if (isset(
        $game_state['spells']['sustained'][$actor_id][$spell_id]
          ['repeat_uses_remaining']
      )) {
        $game_state['spells']['sustained'][$actor_id][$spell_id]
          ['repeat_uses_remaining'] = $remaining;
        if ($remaining <= 0) {
          unset(
            $game_state['spells']['sustained'][$actor_id][$spell_id]
          );
        }
      }
      return [
        'result' => [
          'repeat_aoe_action' => TRUE,
          'spell_id' => $spell_id,
          ...$repeat_result,
        ],
        'mutations' => [],
        'events' => [],
      ];
    }

    $rounds_sustained = $current_round - (int) ($sustained['start_round'] ?? $current_round);
    $maximum_rounds = $sustained['max_rounds'] ?? NULL;
    if (is_numeric($maximum_rounds)
      && $rounds_sustained >= (int) $maximum_rounds) {
      $expired_effects = $this->encounterActionExecutor
        ->dismissCanonicalSpellEffects($sustained);
      unset($game_state['spells']['sustained'][$actor_id][$spell_id]);
      return [
        'result' => [
          'sustained' => FALSE,
          'ended' => TRUE,
          'reason' => 'maximum_duration',
          'spell_id' => $spell_id,
          'expired_effects' => $expired_effects,
        ],
        'mutations' => [],
        'events' => [],
      ];
    }
    if ($rounds_sustained >= MagicItemService::SUSTAIN_FATIGUE_ROUNDS) {
      $expired_effects = $this->encounterActionExecutor
        ->dismissCanonicalSpellEffects($sustained);
      unset($game_state['spells']['sustained'][$actor_id][$spell_id]);
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
      $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
        'sustain_spell',
        (string) $actor_id,
        (string) $spell_id,
        $params
      );
      $fatigue_result = ['sustained' => FALSE, 'ended' => TRUE, 'reason' => 'exceeded_100_rounds', 'fatigue_applied' => TRUE];
      $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
        $execution_request,
        [],
        $fatigue_result
      );
      return [
        'result' => array_merge($fatigue_result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
        ]),
        'mutations' => [],
        'events' => [
          GameEventLogger::buildEvent('sustain_spell', 'encounter', $actor_id, [
            'execution_request' => $execution_request,
            'resolution_envelope' => $resolution_envelope,
            'spell_id' => $spell_id,
            'ended' => TRUE,
            'reason' => 'exceeded_100_rounds',
            'round' => $current_round,
          ]),
        ],
      ];
    }

    $game_state['spells']['sustained'][$actor_id][$spell_id]['last_sustained_round'] = $current_round;
    $sustained_mutation = [];
    if (!empty($sustained['sustain_repeat'])) {
      $sustained_result = $this->encounterActionExecutor
        ->sustainCanonicalSpellEffects(
          $encounter_id,
          (string) $actor_id,
          $sustained,
          $params + ['spell_id' => $spell_id],
          $dungeon_data,
          $campaign_id
        );
      if (!empty($sustained_result['error'])) {
        throw new \RuntimeException((string) $sustained_result['error']);
      }
      $sustained_mutation = (array) (
        $sustained_result['mutations'] ?? []
      );
    }
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'sustain_spell',
      (string) $actor_id,
      (string) $spell_id,
      $params
    );
    $result = ['sustained' => TRUE, 'rounds_sustained' => $rounds_sustained + 1];
    if (!empty($sustained_result['summary'])) {
      $result['summary'] = (string) $sustained_result['summary'];
    }
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => $sustained_mutation,
      'events' => [
        GameEventLogger::buildEvent('sustain_spell', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'spell_id' => $spell_id,
          'rounds_sustained' => $rounds_sustained + 1,
          'round' => $current_round,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute dismiss-spell intent block with legacy side effects.
   */
  protected function routeDismissSpellIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    int $encounter_id = 0,
    int $campaign_id = 0,
    array $dungeon_data = []
  ): array {
    $spell_id = $params['spell_id'] ?? NULL;
    if (!$spell_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'dismiss_spell requires params.spell_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $sustained = $game_state['spells']['sustained'][$actor_id][$spell_id] ?? NULL;
    $expired_effects = [];
    if (is_array($sustained)) {
      $expired_effects = $this->encounterActionExecutor
        ->dismissCanonicalSpellEffects($sustained);
    }
    else {
      $expired_effects = $this->dismissActorSpellCondition(
        (string) $actor_id,
        (string) $spell_id,
        $campaign_id,
        $dungeon_data
      );
      if ($expired_effects === []) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => [
              'error' => 'dismiss_spell target is not active for this actor.',
            ],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
    }
    unset($game_state['spells']['sustained'][$actor_id][$spell_id]);
    unset($game_state['spells']['durations'][$actor_id][$spell_id]);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'dismiss_spell',
      (string) $actor_id,
      (string) $spell_id,
      $params
    );
    $result = [
      'dismissed' => TRUE,
      'spell_id' => $spell_id,
      'expired_effects' => $expired_effects,
    ];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('dismiss_spell', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'spell_id' => $spell_id,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  private function dismissActorSpellCondition(
    string $actor_id,
    string $spell_id,
    int $campaign_id,
    array &$dungeon_data
  ): array {
    $row = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'state_data', 'character_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $actor_id)
      ->condition('is_active', 1)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    $conditions = [];
    $placement_instance_id = '';
    if (is_array($row)) {
      foreach (['state_data', 'character_data'] as $column) {
        $state = json_decode(
          (string) ($row[$column] ?? '{}'),
          TRUE
        );
        if (is_array($state['conditions'] ?? NULL)) {
          $conditions = $state['conditions'];
        }
        $placement_instance_id = trim((string) (
          $state['_spawn']['placement_instance_id']
          ?? $state['spawn']['placement_instance_id']
          ?? $placement_instance_id
        ));
      }
    }
    $matched = NULL;
    foreach ($conditions as $condition) {
      if (is_array($condition)
        && trim((string) ($condition['source_spell_id'] ?? '')) === $spell_id
        && !empty($condition['dismissible'])
        && (!empty($condition['self_applied'])
          || trim((string) ($condition['source_actor_id'] ?? ''))
            === $actor_id)) {
        $matched = $condition;
        break;
      }
    }
    if (!is_array($row) || $matched === NULL) {
      return [];
    }
    $character_id = (int) ($row['id'] ?? 0);
    $condition_id = trim((string) ($matched['id'] ?? ''));
    if ($character_id <= 0 || $condition_id === '') {
      throw new \RuntimeException(
        'Dismissible actor spell condition requires campaign identity and id.'
      );
    }
    $this->characterStateService->removeCondition(
      (string) $character_id,
      $condition_id,
      $campaign_id,
      $actor_id
    );
    $this->clearCampaignActorHiddenOverride(
      $campaign_id,
      $actor_id,
      $placement_instance_id
    );

    foreach ((array) ($dungeon_data['entities'] ?? []) as &$entity) {
      if (!is_array($entity)) {
        continue;
      }
      $entity_id = trim((string) (
        $entity['entity_instance_id']
        ?? $entity['instance_id']
        ?? ''
      ));
      if ($entity_id !== $actor_id) {
        continue;
      }
      $entity['state']['conditions'] = array_values(array_filter(
        $conditions,
        static fn(mixed $condition): bool =>
          !is_array($condition)
          || (string) ($condition['id'] ?? '') !== $condition_id
      ));
      if (is_array(
        $entity['state']['character_data']['conditions'] ?? NULL
      )) {
        $entity['state']['character_data']['conditions'] =
          $entity['state']['conditions'];
      }
      unset($entity['state']['hidden']);
      unset($entity['state']['metadata']['hidden']);
      break;
    }
    unset($entity);
    return [[
      'kind' => 'condition_remove',
      'condition_id' => $condition_id,
      'condition' => (string) (
        $matched['condition_type']
        ?? $matched['name']
        ?? 'invisible'
      ),
      'source_spell_id' => $spell_id,
    ]];
  }

  /**
   * Persist visibility release so authored hidden placement cannot reappear.
   */
  private function clearCampaignActorHiddenOverride(
    int $campaign_id,
    string $actor_id,
    string $placement_instance_id
  ): void {
    if ($campaign_id <= 0 || $actor_id === '') {
      throw new \InvalidArgumentException(
        'campaign_actor_hidden_override_identity_invalid'
      );
    }

    $actor = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'state_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $actor_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($actor)) {
      throw new \RuntimeException('campaign_actor_not_found:' . $actor_id);
    }
    $state = json_decode(
      (string) ($actor['state_data'] ?? '{}'),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    if (!is_array($state)) {
      throw new \RuntimeException('campaign_actor_state_invalid:' . $actor_id);
    }
    unset($state['hidden'], $state['metadata']['hidden']);
    $this->database->update('dc_campaign_characters')
      ->fields([
        'state_data' => json_encode(
          $state,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ),
        'updated' => time(),
      ])
      ->condition('id', (int) $actor['id'])
      ->execute();
  }

  /**
   * Router seam: execute cast-from-scroll intent block with legacy side effects.
   */
  protected function routeCastFromScrollIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $scroll_id = $params['scroll_instance_id'] ?? NULL;
    $scroll_data = $params['scroll_data'] ?? [];
    if (!$scroll_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'cast_from_scroll requires params.scroll_instance_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $char_state = $params['char_state'] ?? [];
    $scroll_result = $this->magicItemService->castFromScroll($scroll_data, $char_state, $game_state);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - ($scroll_result['actions_cost'] ?? 2));
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'cast_from_scroll',
      (string) $actor_id,
      (string) $scroll_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['scroll_instance_id' => $scroll_id, 'success' => $scroll_result['success'] ?? FALSE]
    );
    return [
      'result' => array_merge((array) $scroll_result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('cast_from_scroll', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'scroll_instance_id' => $scroll_id,
          'success' => $scroll_result['success'],
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute cast-from-staff intent block with legacy side effects.
   */
  protected function routeCastFromStaffIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $staff_id = $params['staff_instance_id'] ?? NULL;
    $staff_data = $params['staff_data'] ?? [];
    $spell_level = (int) ($params['spell_level'] ?? 1);
    if (!$staff_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'cast_from_staff requires params.staff_instance_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $spell_id = $params['spell_id'] ?? '';
    $char_state = $params['char_state'] ?? [];
    $staff_result = $this->magicItemService->castFromStaff($staff_id, $actor_id, $staff_data, $spell_id, $spell_level, $char_state, $game_state);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - ($staff_result['actions_cost'] ?? 2));
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'cast_from_staff',
      (string) $actor_id,
      (string) $staff_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['staff_instance_id' => $staff_id, 'spell_level' => $spell_level, 'success' => $staff_result['success'] ?? FALSE]
    );
    return [
      'result' => array_merge((array) $staff_result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('cast_from_staff', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'staff_instance_id' => $staff_id,
          'spell_level' => $spell_level,
          'success' => $staff_result['success'],
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute cast-from-wand intent block with legacy side effects.
   */
  protected function routeCastFromWandIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $wand_id = $params['wand_instance_id'] ?? NULL;
    $wand_data = $params['wand_data'] ?? [];
    if (!$wand_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'cast_from_wand requires params.wand_instance_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $char_state = $params['char_state'] ?? [];
    $wand_result = $this->magicItemService->castFromWand($wand_id, $wand_data, $char_state, $game_state);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - ($wand_result['actions_cost'] ?? 2));
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'cast_from_wand',
      (string) $actor_id,
      (string) $wand_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['wand_instance_id' => $wand_id, 'success' => $wand_result['success'] ?? FALSE]
    );
    return [
      'result' => array_merge((array) $wand_result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('cast_from_wand', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'wand_instance_id' => $wand_id,
          'success' => $wand_result['success'],
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute overcharge-wand intent block with legacy side effects.
   */
  protected function routeOverchargeWandIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $wand_id = $params['wand_instance_id'] ?? NULL;
    if (!$wand_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'overcharge_wand requires params.wand_instance_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $overcharge_result = $this->magicItemService->overchargeWand($wand_id, $game_state);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - ($overcharge_result['actions_cost'] ?? 2));
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'overcharge_wand',
      (string) $actor_id,
      (string) $wand_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['wand_instance_id' => $wand_id, 'success' => $overcharge_result['success'] ?? FALSE]
    );
    return [
      'result' => array_merge((array) $overcharge_result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('overcharge_wand', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'wand_instance_id' => $wand_id,
          'success' => $overcharge_result['success'],
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute activate-talisman intent block with legacy side effects.
   */
  protected function routeActivateTalismanIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $talisman_id = $params['talisman_instance_id'] ?? NULL;
    $host_item_id = $params['host_item_instance_id'] ?? $talisman_id;
    if (!$talisman_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'activate_talisman requires params.talisman_instance_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $talisman_result = $this->magicItemService->activateTalisman($host_item_id, $actor_id, $game_state);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - ($talisman_result['actions_cost'] ?? 1));
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'activate_talisman',
      (string) $actor_id,
      (string) $talisman_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['talisman_instance_id' => $talisman_id, 'success' => $talisman_result['success'] ?? FALSE]
    );
    return [
      'result' => array_merge((array) $talisman_result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('activate_talisman', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'talisman_instance_id' => $talisman_id,
          'success' => $talisman_result['success'],
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute burrow intent block with legacy side effects.
   */
  protected function routeBurrowIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    if (!$participant) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Participant not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $entity_data = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
    $burrow_speed = (int) ($entity_data['burrow_speed'] ?? 0);
    if ($burrow_speed <= 0) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'No burrow Speed.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $params['movement_type'] = 'burrow';
    $burrow_result = $this->processStride($encounter_id, $actor_id, $params, $game_state, $dungeon_data, $campaign_id);
    $mutations = $burrow_result['mutations'] ?? [];
    $entity_data['underground'] = TRUE;
    if (!empty($entity_data['creates_tunnel'])) {
      $entity_data['tunnel_hex'] = $params['to_hex'] ?? NULL;
    }
    $this->encounterStore->updateParticipant((int) $participant['id'], ['entity_ref' => json_encode($entity_data)]);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $movement_execution_request = $this->requireOptionalContractPayload(
      $burrow_result['execution_request'] ?? NULL,
      'combat_execution_request',
      CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
      'burrow.movement.execution_request'
    );
    $movement_packet = $this->requireOptionalContractPayload(
      $burrow_result['movement_packet'] ?? NULL,
      'movement_resolution',
      CombatResolutionContractService::MOVEMENT_PACKET_CONTRACT_VERSION,
      'burrow.movement.movement_packet'
    );
    $movement_resolution_envelope = $this->requireOptionalContractPayload(
      $burrow_result['resolution_envelope'] ?? NULL,
      'combat_resolution_envelope',
      CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
      'burrow.movement.resolution_envelope'
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'burrow',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['burrowed' => TRUE, 'to_hex' => $params['to_hex'] ?? NULL];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      is_array($movement_packet) ? [$movement_packet] : [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'movement_execution_request' => $movement_execution_request,
        'movement_packet' => $movement_packet,
        'movement_resolution_envelope' => $movement_resolution_envelope,
      ]),
      'mutations' => $mutations,
      'events' => [
        GameEventLogger::buildEvent('burrow', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'movement_execution_request' => $movement_execution_request,
          'movement_packet' => $movement_packet,
          'movement_resolution_envelope' => $movement_resolution_envelope,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute fly intent block with legacy side effects.
   */
  protected function routeFlyIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    if (!$participant) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Participant not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $entity_data = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
    $fly_speed = (int) ($entity_data['fly_speed'] ?? 0);
    if ($fly_speed <= 0) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'No fly Speed.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $fly_distance = (int) ($params['distance'] ?? 0);
    if ($fly_distance === 0) {
      $entity_data['airborne'] = TRUE;
      $entity_data['fly_used_this_turn'] = TRUE;
      $this->encounterStore->updateParticipant((int) $participant['id'], ['entity_ref' => json_encode($entity_data)]);
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
      $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
        'fly',
        (string) $actor_id,
        NULL,
        $params
      );
      $result = ['hovered' => TRUE];
      $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
        $execution_request,
        [],
        $result
      );
      return [
        'result' => array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
        ]),
        'mutations' => [],
        'events' => [
          GameEventLogger::buildEvent('fly', 'encounter', $actor_id, [
            'execution_request' => $execution_request,
            'resolution_envelope' => $resolution_envelope,
            'hover' => TRUE,
            'round' => $game_state['round'] ?? NULL,
          ]),
        ],
      ];
    }
    if (!empty($params['upward'])) {
      $params['movement_type'] = 'fly';
      $params['upward_movement'] = TRUE;
    }
    $params['movement_type'] = 'fly';
    $fly_result = $this->processStride($encounter_id, $actor_id, $params, $game_state, $dungeon_data, $campaign_id);
    $mutations = $fly_result['mutations'] ?? [];
    $entity_data['airborne'] = TRUE;
    $entity_data['fly_used_this_turn'] = TRUE;
    $this->encounterStore->updateParticipant((int) $participant['id'], ['entity_ref' => json_encode($entity_data)]);
    $game_state['turn']['fly_used'] = TRUE;
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $movement_execution_request = $this->requireOptionalContractPayload(
      $fly_result['execution_request'] ?? NULL,
      'combat_execution_request',
      CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
      'fly.movement.execution_request'
    );
    $movement_packet = $this->requireOptionalContractPayload(
      $fly_result['movement_packet'] ?? NULL,
      'movement_resolution',
      CombatResolutionContractService::MOVEMENT_PACKET_CONTRACT_VERSION,
      'fly.movement.movement_packet'
    );
    $movement_resolution_envelope = $this->requireOptionalContractPayload(
      $fly_result['resolution_envelope'] ?? NULL,
      'combat_resolution_envelope',
      CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
      'fly.movement.resolution_envelope'
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'fly',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['flew' => TRUE, 'to_hex' => $params['to_hex'] ?? NULL];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      is_array($movement_packet) ? [$movement_packet] : [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'movement_execution_request' => $movement_execution_request,
        'movement_packet' => $movement_packet,
        'movement_resolution_envelope' => $movement_resolution_envelope,
      ]),
      'mutations' => $mutations,
      'events' => [
        GameEventLogger::buildEvent('fly', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'to' => $params['to_hex'] ?? NULL,
          'movement_execution_request' => $movement_execution_request,
          'movement_packet' => $movement_packet,
          'movement_resolution_envelope' => $movement_resolution_envelope,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute mount intent block with legacy side effects.
   */
  protected function routeMountIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    $mount_participant = $encounter && $target_id ? $this->findEncounterParticipantByEntityId($encounter, $target_id) : NULL;
    if (!$participant || !$mount_participant) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Participant or mount not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $participant_h3 = strtolower(trim((string) ($participant['position_h3'] ?? '')));
    $mount_h3 = strtolower(trim((string) ($mount_participant['position_h3'] ?? '')));
    $dist = $participant_h3 !== '' && $mount_h3 !== ''
      ? H3SpatialHelper::h3GridDistance($participant_h3, $mount_h3)
      : 1;
    if ($dist > 1) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Mount must be adjacent.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $acrobatics_bonus = (int) ($params['acrobatics_bonus'] ?? $params['skill_bonus'] ?? 0);
    $mount_roll = $this->numberGenerationService->rollPathfinderDie(20);
    $mount_total = $mount_roll + $acrobatics_bonus;
    if ($mount_total < 15) {
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Acrobatics check failed (DC 15).', 'roll' => $mount_roll, 'bonus' => $acrobatics_bonus, 'total' => $mount_total],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $actor_entity = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
    $actor_entity['mounted_on'] = $target_id;
    $this->encounterStore->updateParticipant((int) $participant['id'], ['entity_ref' => json_encode($actor_entity)]);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'mount',
      (string) $actor_id,
      $target_id,
      $params
    );
    $result = ['mounted' => TRUE, 'mount_id' => $target_id, 'roll' => $mount_roll, 'total' => $mount_total];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('mount', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'mount' => $target_id,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute dismount intent block with legacy side effects.
   */
  protected function routeDismountIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    if (!$participant) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Participant not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $actor_entity = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
    $actor_entity['mounted_on'] = NULL;
    $dismount_to = $params['to_hex'] ?? NULL;
    $update = ['entity_ref' => json_encode($actor_entity)];
    if ($dismount_to) {
      $dismount_h3 = strtolower(trim((string) (
        $dismount_to['target_h3']
        ?? $dismount_to['h3_index_res14']
        ?? $dismount_to['h3_index']
        ?? ''
      )));
      if ($dismount_h3 === '') {
        throw new \InvalidArgumentException('Dismount movement requires targetH3.');
      }
      $update['position_h3'] = $dismount_h3;
    }
    $this->encounterStore->updateParticipant((int) $participant['id'], $update);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'dismount',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['dismounted' => TRUE];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('dismount', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute raise-shield intent block with legacy side effects.
   */
  protected function routeRaiseShieldIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    if (!$participant) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Participant not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $entity_data = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
    $shield = $this->findHeldShield($entity_data);
    if (!$shield) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'No shield in hand.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    if (!empty($shield['broken'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Shield is broken.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $uses_reaction = !empty($params['uses_reaction']);
    if ($uses_reaction && ($game_state['turn']['reaction_available'] ?? TRUE) === FALSE) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Reaction already spent.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $entity_data['shield_raised'] = TRUE;
    $entity_data['shield_raised_ac_bonus'] = (int) ($shield['ac_bonus'] ?? 0);
    if (strtolower((string) ($shield['id'] ?? $shield['shield_id'] ?? '')) === 'buckler'
      && !empty(
        $entity_data['features']['featEffects']['feat_overrides']['buckler-expertise']
      )) {
      $entity_data['shield_raised_ac_bonus'] = (int) (
        $entity_data['features']['featEffects']['feat_overrides']['buckler-expertise']['ac_bonus']
        ?? 2
      );
    }
    $this->encounterStore->updateParticipant((int) $participant['id'], ['entity_ref' => json_encode($entity_data)]);
    if ($uses_reaction) {
      $game_state['turn']['reaction_available'] = FALSE;
    }
    else {
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'raise_shield',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['shield_raised' => TRUE, 'ac_bonus' => $entity_data['shield_raised_ac_bonus']];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('raise_shield', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'ac_bonus' => $entity_data['shield_raised_ac_bonus'],
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute avert-gaze intent block with legacy side effects.
   */
  protected function routeAvertGazeIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    if (!$participant) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Participant not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $entity_data = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
    $entity_data['avert_gaze_active'] = TRUE;
    $this->encounterStore->updateParticipant((int) $participant['id'], ['entity_ref' => json_encode($entity_data)]);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'avert_gaze',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['avert_gaze' => TRUE];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('avert_gaze', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute point-out intent block with legacy side effects.
   */
  protected function routePointOutIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    if (!$target_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'target required for point_out.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    if ($encounter) {
      foreach ($encounter['participants'] ?? [] as $ally_participant) {
        $ally_eid = $ally_participant['entity_id'] ?? '';
        if ($ally_eid === $actor_id) {
          continue;
        }
        $ally_entity_data = !empty($ally_participant['entity_ref']) ? json_decode($ally_participant['entity_ref'], TRUE) : [];
        $ally_attacker_id = $ally_entity_data['entity_id'] ?? $ally_eid;
        $target_participant = $this->findEncounterParticipantByEntityId($encounter, $target_id);
        if ($target_participant) {
          $target_entity_data = !empty($target_participant['entity_ref']) ? json_decode($target_participant['entity_ref'], TRUE) : [];
          $current_state = $target_entity_data['detection_states'][$ally_attacker_id] ?? 'observed';
          if ($current_state === 'undetected' || $current_state === 'unnoticed') {
            $target_entity_data['detection_states'][$ally_attacker_id] = 'hidden';
            $this->encounterStore->updateParticipant((int) $target_participant['id'], ['entity_ref' => json_encode($target_entity_data)]);
          }
        }
      }
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && !empty($target_id)) {
      $actor_disposition->applyDispositionEvent(
        $campaign_id,
        (string) $actor_id,
        'point_out_success',
        sprintf('Encounter point out for allies against %s', (string) $target_id),
        [
          'target_entity_ref' => (string) $target_id,
          'relationship_type' => 'combat',
          'relationship_status' => 'known',
          'idempotency_key' => sha1(json_encode([
            'encounter_point_out' => TRUE,
            'campaign_id' => $campaign_id,
            'source' => (string) $actor_id,
            'target' => (string) $target_id,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
        ]
      );
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'point_out',
      (string) $actor_id,
      (string) $target_id,
      $params
    );
    $result = ['pointed_out' => TRUE, 'target' => $target_id];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('point_out', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'target' => $target_id,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute minor-color-shift intent block with legacy side effects.
   */
  protected function routeMinorColorShiftIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    if (($params['heritage'] ?? '') !== 'chameleon') {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Minor Color Shift requires Chameleon Gnome heritage.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $terrain_color = trim($params['terrain_color_tag'] ?? '');
    if ($terrain_color === '') {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'terrain_color_tag is required.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'minor_color_shift',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['coloration_tag' => $terrain_color, 'action_cost' => 1];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [['type' => 'char_state', 'key' => 'coloration_tag', 'value' => $terrain_color]],
      'events' => [
        GameEventLogger::buildEvent('minor_color_shift', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'new_coloration' => $terrain_color,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute consume-item intent block with legacy side effects.
   */
  protected function routeConsumeItemIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $character_id = $params['character_id'] ?? $params['characterId'] ?? NULL;
    $item = is_array($params['item'] ?? NULL) ? $params['item'] : [];
    $item_name = trim((string) ($item['name'] ?? $item['id'] ?? $item['item_id'] ?? 'consumable'));
    if (!$character_id || $item_name === '') {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'consume_item requires params.character_id and params.item.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $action_cost = $this->getActionCost('consume_item', $params);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost);

    try {
      $inventory = $this->characterStateService->updateInventory(
        (string) $character_id,
        'consume',
        $item,
        $campaign_id > 0 ? $campaign_id : NULL,
        $actor_id
      );
      $effects = $this->characterStateService->applyConsumableEffects(
        (string) $character_id,
        $item,
        $campaign_id > 0 ? $campaign_id : NULL,
        $actor_id
      );
    }
    catch (\InvalidArgumentException $exception) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => $exception->getMessage()],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    if (!empty($effects['focus_points']) || !empty($effects['spell_slots'])) {
      $this->syncCanonicalSpellcastingProjectionForActor($encounter_id, $actor_id, $campaign_id, $dungeon_data);
    }
    if (!empty($effects['nutrition_days']) || !empty($effects['hydration_days'])) {
      $this->syncCanonicalSurvivalProjectionForActor($encounter_id, $actor_id, $campaign_id, $dungeon_data);
    }

    $actor_name = $this->resolveEntityName($actor_id, $game_state, $dungeon_data);
    $result = [
      'summary' => sprintf('%s uses %s.', $actor_name, $item_name),
      'item_name' => $item_name,
      'effects' => $effects,
      'inventory' => $inventory,
    ];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'consume_item',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['item_name' => $item_name, 'action_cost' => $action_cost]
    );

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'events' => [
        GameEventLogger::buildEvent('consume_item', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'item_name' => $item_name,
          'effects' => $effects,
          'action_cost' => $action_cost,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute declare-metamagic intent block with legacy side effects.
   */
  protected function routeDeclareMetamagicIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $metamagic_id = $params['metamagic_id'] ?? NULL;
    if (!$metamagic_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'declare_metamagic requires params.metamagic_id.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $game_state['turn']['metamagic_pending'][$actor_id] = $metamagic_id;
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'declare_metamagic',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['declared' => TRUE, 'metamagic_id' => $metamagic_id];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'events' => [
        GameEventLogger::buildEvent('declare_metamagic', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'metamagic_id' => $metamagic_id,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute interact intent block with legacy side effects.
   */
  protected function routeInteractIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $character_id = $this->resolveActorCharacterId($actor_id, $dungeon_data, $params);
    $events = [];
    $mutations = [];

    if (!$encounter_id || $this->isRoomSceneMode($game_state)) {
      $result = ['interacted' => TRUE];
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
      $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
        'interact',
        (string) $actor_id,
        $target_id,
        $params
      );
      $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
        $execution_request,
        [],
        ['interacted' => TRUE, 'mode' => 'room_scene']
      );
      $events[] = GameEventLogger::buildEvent('interact', 'encounter', $actor_id, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'target' => $target_id,
        'round' => $game_state['round'] ?? NULL,
      ]);

      $quest_touchpoint_result = $this->applyInteractQuestTouchpoint(
        $campaign_id,
        $character_id,
        $target_id,
        $game_state,
        $dungeon_data
      );
      if ($quest_touchpoint_result !== NULL) {
        if (empty($quest_touchpoint_result['success'])) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => [
                'error' => (string) ($quest_touchpoint_result['error'] ?? 'Failed to apply quest touchpoint.'),
                'quest_touchpoint' => $quest_touchpoint_result,
              ],
              'mutations' => [],
              'events' => $events,
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
        $result['quest_touchpoint'] = $quest_touchpoint_result;
      }

      return [
        'result' => array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
        ]),
        'mutations' => $mutations,
        'events' => $events,
      ];
    }

    $result = $this->processInteract($encounter_id, $actor_id, $target_id, $params, $game_state, $dungeon_data, $campaign_id);
    $mutations = $result['mutations'] ?? [];

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'interact',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['interacted' => TRUE, 'interaction' => $params['interaction_type'] ?? 'generic']
    );
    $events[] = GameEventLogger::buildEvent('interact', 'encounter', $actor_id, [
      'execution_request' => $execution_request,
      'resolution_envelope' => $resolution_envelope,
      'target' => $target_id,
      'interaction' => $params['interaction_type'] ?? 'generic',
      'round' => $game_state['round'] ?? NULL,
    ], NULL, $target_id);

    $quest_touchpoint_result = $this->applyInteractQuestTouchpoint(
      $campaign_id,
      $character_id,
      $target_id,
      $game_state,
      $dungeon_data
    );
    if ($quest_touchpoint_result !== NULL) {
      if (empty($quest_touchpoint_result['success'])) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => [
              'error' => (string) ($quest_touchpoint_result['error'] ?? 'Failed to apply quest touchpoint.'),
              'quest_touchpoint' => $quest_touchpoint_result,
            ],
            'mutations' => [],
            'events' => $events,
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      $result['quest_touchpoint'] = $quest_touchpoint_result;
    }

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => $mutations,
      'events' => $events,
    ];
  }

  /**
   * Router seam: execute talk intent block with legacy side effects.
   */
  protected function routeTalkIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $character_id = $this->resolveActorCharacterId($actor_id, $dungeon_data, $params);
    $turn_ctx = $this->captureEncounterTurnContext($game_state, $dungeon_data, $actor_id);
    $params['_encounter_turn_ctx'] = $turn_ctx;

    $result = $this->processTalk($actor_id, $target_id, $params, $game_state, $dungeon_data, $campaign_id);
    if (!empty($result['error'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => $result,
          'mutations' => $result['mutations'] ?? [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $mutations = $result['mutations'] ?? [];
    $narration = $result['narration'] ?? NULL;

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    if ($this->isRoomSceneMode($game_state)) {
      $result['remaining_turn_prompt'] = $this->buildRemainingRoomSceneActionPrompt($actor_id, $game_state, $dungeon_data);
      if (is_array($result['remaining_turn_prompt'])) {
        $result['turn_logs'] = array_values(array_merge(
          is_array($result['turn_logs'] ?? NULL) ? $result['turn_logs'] : [],
          [$result['remaining_turn_prompt']]
        ));
      }
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'talk',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'message' => $result['message'] ?? '',
        'gm_response_generated' => !empty($result['gm_response']),
      ]
    );

    $events = [
      GameEventLogger::buildEvent('talk', 'encounter', $actor_id, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'message' => $result['message'] ?? '',
        'disposition_change' => is_array($result['disposition_change'] ?? NULL) ? $result['disposition_change'] : NULL,
        'round' => $turn_ctx['round'] ?? ($game_state['round'] ?? NULL),
        'turn_index' => $turn_ctx['turn_index_raw'] ?? ($game_state['turn']['index'] ?? NULL),
        'actor_name' => $turn_ctx['actor_name'] ?? NULL,
        'gm_response_generated' => !empty($result['gm_response']),
        'state_diff_present' => !empty($result['state_diff']),
      ], $narration, $target_id),
    ];

    $quest_touchpoint_result = $this->applyInteractQuestTouchpoint(
      $campaign_id,
      $character_id,
      $target_id,
      $game_state,
      $dungeon_data
    );
    if ($quest_touchpoint_result !== NULL) {
      if (empty($quest_touchpoint_result['success'])) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => [
              'error' => (string) ($quest_touchpoint_result['error'] ?? 'Failed to apply quest touchpoint.'),
              'quest_touchpoint' => $quest_touchpoint_result,
            ],
            'mutations' => [],
            'events' => $events,
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      $result['quest_touchpoint'] = $quest_touchpoint_result;
    }

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => $mutations,
      'events' => $events,
      'narration' => $narration,
    ];
  }

  /**
   * Router seam: execute skill intent block with legacy side effects.
   */
  protected function routeSkillIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data
  ): array {
    $skill_name = trim((string) ($params['skill_name'] ?? $params['skill'] ?? 'Skill'));
    $skill_bonus = NULL;
    if (isset($params['skill_bonus'])) {
      $skill_bonus = (int) $params['skill_bonus'];
    }
    elseif (isset($params['skill_modifier'])) {
      $skill_bonus = (int) $params['skill_modifier'];
    }
    $skill_slug = strtolower(trim((string) preg_replace(
      '/[^a-z0-9]+/',
      '_',
      $skill_name
    )));
    if ($this->combatEffectModifier !== NULL
      && $actor_id !== NULL
      && $actor_id !== '') {
      $skill_bonus = (int) ($skill_bonus ?? 0)
        + (int) ($this->combatEffectModifier->resolve(
          $actor_id,
          'skill:' . $skill_slug,
          [
            'against_entity_ref' => (string) (
              $params['target_id']
              ?? $params['selected_targets'][0]
              ?? ''
            ),
            'subject_observed_cast' => !empty(
              $params['subject_observed_cast']
            ),
            'traits' => !empty(
              $params['related_to_diabolic_edict']
            ) ? ['diabolic_edict_task'] : [],
          ]
        )['value'] ?? 0);
    }

    $action_cost = $this->getActionCost('skill', $params);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost);

    $actor_name = $this->resolveEntityName($actor_id, $game_state, $dungeon_data);
    $result = [
      'summary' => sprintf(
        '%s uses %s%s.',
        $actor_name,
        $skill_name,
        $skill_bonus !== NULL ? sprintf(' (%+d)', $skill_bonus) : ''
      ),
      'skill_name' => $skill_name,
      'skill_bonus' => $skill_bonus,
    ];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'skill',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'skill_name' => $skill_name,
        'skill_bonus' => $skill_bonus,
        'action_cost' => $action_cost,
      ]
    );

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'events' => [
        GameEventLogger::buildEvent('skill', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'skill_name' => $skill_name,
          'skill_bonus' => $skill_bonus,
          'action_cost' => $action_cost,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute feat intent block with legacy side effects.
   */
  protected function routeFeatIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $feat_name = trim((string) ($params['feat_name'] ?? $params['featName'] ?? $params['option_label'] ?? 'Feat action'));
    $feat_id = $params['feat_id'] ?? $params['featId'] ?? $params['option_id'] ?? $params['optionId'] ?? NULL;
    $params['encounter_round'] = (int) ($params['encounter_round'] ?? $game_state['round'] ?? 0);
    $feat_id_normalized = strtolower(str_replace('_', '-', trim((string) $feat_id)));
    $actor_index = $this->findDungeonEntityIndexByInstanceId($dungeon_data, (string) $actor_id);
    $actor_entity = $actor_index !== NULL ? ($dungeon_data['entities'][$actor_index] ?? NULL) : NULL;
    $character_state = is_array($actor_entity)
      ? $this->loadCanonicalCharacterState($actor_entity, $campaign_id)
      : NULL;
    $owned_feat_ids = [];
    foreach ([
      $character_state['features']['feats'] ?? NULL,
      $character_state['features']['classFeatures'] ?? NULL,
      $character_state['features']['class_features'] ?? NULL,
      $character_state['feats'] ?? NULL,
    ] as $owned_feats) {
      foreach ((array) $owned_feats as $owned_feat) {
        if (is_array($owned_feat) && !empty($owned_feat['id'])) {
          $owned_feat_ids[] = strtolower(str_replace('_', '-', (string) $owned_feat['id']));
        }
      }
    }
    if ($feat_id_normalized !== '' && !in_array($feat_id_normalized, $owned_feat_ids, TRUE)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => sprintf('%s is not owned by this character.', $feat_name)],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $routed_strike_feats = [
      'power-attack',
      'exacting-strike',
      'snagging-strike',
      'double-slice',
      'sudden-charge',
      'reactive-shield',
      'spellstrike',
    ];
    if ($feat_id_normalized === 'act-together') {
      if (!is_array($character_state)) {
        throw new \RuntimeException(
          'Act Together requires canonical Summoner state.'
        );
      }
      $class_abort = $this->validateRouteFeatClass(
        $character_state,
        'summoner',
        'Act Together'
      );
      if ($class_abort !== NULL) {
        return $class_abort;
      }
      $eidolon_abort = $this->validateRouteFeatEidolon(
        $character_state,
        'Act Together'
      );
      if ($eidolon_abort !== NULL) {
        return $eidolon_abort;
      }
      $summoner_action = $this->normalizeRouteActTogetherAction(
        $params['summoner_action'] ?? NULL
      );
      $eidolon_action = $this->normalizeRouteActTogetherAction(
        $params['eidolon_action'] ?? NULL
      );
      if ($summoner_action === NULL || $eidolon_action === NULL) {
        return $this->buildRouteFeatValidationAbort(
          'summoner_action and eidolon_action are both required.'
        );
      }
      $runtime = new SummonerRuntimeService();
      $packet = $runtime->actTogether($summoner_action, $eidolon_action);
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => $packet,
        'events' => [],
      ];
    }
    if ($feat_id_normalized === 'overdrive') {
      if (!is_array($character_state)) {
        throw new \RuntimeException('Overdrive requires canonical Inventor state.');
      }
      $runtime = new InventorRuntimeService();
      $character_state = $runtime->overdrive(
        $character_state,
        (int) ($params['crafting_modifier'] ?? 0),
        is_numeric($params['forced_roll'] ?? NULL)
          ? (int) $params['forced_roll']
          : NULL,
        time()
      );
      $self_damage = (int) (
        $character_state['inventor_state']['last_overdrive']['self_damage'] ?? 0
      );
      if ($self_damage > 0 && is_array($participant)) {
        $this->encounterActionExecutor->applyDamageBatch(
          $encounter_id,
          (string) $actor_id,
          [(string) $actor_id => ['fire' => $self_damage]],
          'overdrive:unstable'
        );
      }
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'overdrive' => $character_state['inventor_state']['last_overdrive'],
        ],
        'events' => [],
      ];
    }
    $shared_feat_action = $this->resolveClassFeatAction(
      $feat_id_normalized,
      is_array($character_state) ? $character_state : []
    );
    if ($feat_id_normalized === 'extend-boost') {
      if (!is_array($character_state)) {
        throw new \RuntimeException(
          'Extend Boost requires canonical Summoner state.'
        );
      }
      $class_abort = $this->validateRouteFeatClass(
        $character_state,
        'summoner',
        'Extend Boost'
      );
      if ($class_abort !== NULL) {
        return $class_abort;
      }
      $eidolon_abort = $this->validateRouteFeatEidolon(
        $character_state,
        'Extend Boost'
      );
      if ($eidolon_abort !== NULL) {
        return $eidolon_abort;
      }
      $character_state = (new FocusSpellRuntimeService())->spend(
        $character_state,
        'extend-boost'
      )['state'];
      $character_state['som_state']['extend_next_link'] = TRUE;
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => ['extend_next_link' => TRUE],
        'events' => [],
      ];
    }
    if ($feat_id_normalized === 'unfetter-eidolon') {
      if (!is_array($character_state)) {
        throw new \RuntimeException(
          'Unfetter Eidolon requires canonical Summoner state.'
        );
      }
      $class_abort = $this->validateRouteFeatClass(
        $character_state,
        'summoner',
        'Unfetter Eidolon'
      );
      if ($class_abort !== NULL) {
        return $class_abort;
      }
      $eidolon_abort = $this->validateRouteFeatEidolon(
        $character_state,
        'Unfetter Eidolon'
      );
      if ($eidolon_abort !== NULL) {
        return $eidolon_abort;
      }
      $character_state = (new FocusSpellRuntimeService())->spend(
        $character_state,
        'unfetter-eidolon'
      )['state'];
      $character_state = (new SummonerRuntimeService())->unfetter(
        $character_state,
        (int) ($game_state['round'] ?? 0)
      );
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'eidolon' => $character_state['som_state']['eidolon'],
        ],
        'events' => [],
      ];
    }
    if ($feat_id_normalized === 'meld-into-eidolon') {
      if (!is_array($character_state)) {
        throw new \RuntimeException(
          'Meld into Eidolon requires canonical Summoner state.'
        );
      }
      $class_abort = $this->validateRouteFeatClass(
        $character_state,
        'summoner',
        'Meld into Eidolon'
      );
      if ($class_abort !== NULL) {
        return $class_abort;
      }
      $eidolon_abort = $this->validateRouteFeatEidolon(
        $character_state,
        'Meld into Eidolon'
      );
      if ($eidolon_abort !== NULL) {
        return $eidolon_abort;
      }
      $character_state = (new SummonerRuntimeService())->manifest(
        $character_state,
        TRUE
      );
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 3
      );
      return [
        'result' => [
          'eidolon' => $character_state['som_state']['eidolon'],
          'summoner_cannot_act' => TRUE,
          'summoner_cannot_be_targeted' => TRUE,
        ],
        'events' => [],
      ];
    }
    if ($feat_id_normalized === 'recharge-spellstrike') {
      if (!is_array($character_state)) {
        throw new \RuntimeException(
          'Recharge Spellstrike requires canonical Magus state.'
        );
      }
      $class_abort = $this->validateRouteFeatClass(
        $character_state,
        'magus',
        'Recharge Spellstrike'
      );
      if ($class_abort !== NULL) {
        return $class_abort;
      }
      $character_state = (new MagusRuntimeService())->rechargeSpellstrike(
        $character_state,
        (string) ($params['spell_id'] ?? ''),
        (int) ($params['spell_rank'] ?? 0)
      );
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'spellstrike' => $character_state['magus_state']['spellstrike'],
        ],
        'events' => [],
      ];
    }
    if ($feat_id_normalized === 'arcane-cascade') {
      if (!is_array($character_state)) {
        throw new \RuntimeException(
          'Arcane Cascade requires canonical Magus state.'
        );
      }
      $class_abort = $this->validateRouteFeatClass(
        $character_state,
        'magus',
        'Arcane Cascade'
      );
      if ($class_abort !== NULL) {
        return $class_abort;
      }
      $runtime = new MagusRuntimeService();
      $character_state = !empty($params['exit'])
        ? $runtime->exitArcaneCascade($character_state)
        : $runtime->enterArcaneCascade(
            $character_state,
            (string) ($params['damage_type'] ?? 'force')
          );
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'arcane_cascade' => $character_state['magus_state']['arcane_cascade'],
        ],
        'events' => [],
      ];
    }
    if ($feat_id_normalized === 'spellstrike') {
      if (!is_array($character_state)) {
        throw new \RuntimeException(
          'Spellstrike requires canonical Magus state.'
        );
      }
      $class_abort = $this->validateRouteFeatClass(
        $character_state,
        'magus',
        'Spellstrike'
      );
      if ($class_abort !== NULL) {
        return $class_abort;
      }
      $spellstrike = (new MagusRuntimeService())->useSpellstrike(
        $character_state
      );
      $character_state = $spellstrike['character_data'];
      $params['spellstrike_spell_id'] = $spellstrike['spell_id'];
      $params['spellstrike_spell_rank'] = $spellstrike['spell_rank'];
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
    }
    $uses_shared_strike_action = in_array(
      strtolower((string) ($shared_feat_action['activity'] ?? '')),
      ['melee_strike', 'ranged_strike', 'strike', 'movement_strike', 'compound_unarmed_strike', 'compound_melee_strike', 'compound_ranged_strike', 'melee_strike_area', 'melee_strike_plus_divine_font'],
      TRUE
    );
    if (!empty($shared_feat_action['requires_hunted_prey'])
      && !is_array($character_state)) {
      throw new \RuntimeException('Hunted prey feat requires canonical Ranger state.');
    }
    $feat_definition = NULL;
    if (!in_array($feat_id_normalized, $routed_strike_feats, TRUE) && $feat_id_normalized !== '') {
      /** @var \Drupal\dungeoncrawler_content\Service\FeatLibraryService $feat_library */
      $feat_library = \Drupal::service('dungeoncrawler_content.feat_library');
      $feat_definition = $feat_library->getFeat($feat_id_normalized);
    }
    $action_traits = array_map(
      'strtolower',
      array_map('strval', (array) (
        $shared_feat_action['traits']
        ?? $feat_definition['traits']
        ?? $params['action_traits']
        ?? []
      ))
    );
    if (in_array('press', $action_traits, TRUE)
      && (int) ($game_state['turn']['attacks_this_turn'] ?? 0) === 0) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Press actions require a prior attack this turn.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $encounter_id = (int) ($params['encounter_id'] ?? 0);
    $encounter = $encounter_id > 0
      && !in_array($feat_id_normalized, $routed_strike_feats, TRUE)
      ? $this->encounterStore->loadEncounter($encounter_id)
      : NULL;
    $participant = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id)
      : NULL;
    $participant_data = is_array($participant) && !empty($participant['entity_ref'])
      ? json_decode((string) $participant['entity_ref'], TRUE)
      : [];
    if (in_array('flourish', $action_traits, TRUE)
      && !empty($participant_data['flourish_used_this_turn'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Only one Flourish action can be used per turn.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    if (in_array($feat_id_normalized, $routed_strike_feats, TRUE) || $uses_shared_strike_action) {
      $required_instinct = strtolower((string) (
        $shared_feat_action['requirements']['instinct'] ?? ''
      ));
      $active_instinct = strtolower((string) (
        $character_state['rage_state']['instinct']
        ?? $character_state['subclass']
        ?? $character_state['basicInfo']['subclass']
        ?? ''
      ));
      if ($required_instinct !== '' && $active_instinct !== $required_instinct) {
        throw new \RuntimeException(sprintf(
          '%s requires the %s instinct.',
          (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
          $required_instinct
        ));
      }
      $target_id = trim((string) ($params['target_id'] ?? ''));
      if (!empty($shared_feat_action['requires_hunted_prey'])
        && !in_array(
          $target_id,
          array_map('strval', (array) (
            $character_state['ranger_state']['prey'] ?? []
          )),
          TRUE
        )) {
        throw new \RuntimeException(sprintf(
          '%s requires a hunted prey target.',
          (string) ($shared_feat_action['name'] ?? $feat_id_normalized)
        ));
      }
      $compound_target_ids = array_values(array_filter(array_map(
        static fn($id): string => trim((string) $id),
        (array) ($params['target_ids'] ?? ($target_id !== '' ? [$target_id] : []))
      )));
      $target_id = (string) ($compound_target_ids[0] ?? $target_id);
      if ($encounter_id <= 0 || $target_id === '') {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => ['error' => sprintf('%s requires encounter and target context.', $feat_name)],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      if (!empty($shared_feat_action['requires_target_attacked_this_turn'])) {
        $attacked_targets = is_array(
          $game_state['turn']['attacked_target_ids'] ?? NULL
        ) ? $game_state['turn']['attacked_target_ids'] : [];
        if (!in_array($target_id, array_map('strval', $attacked_targets), TRUE)) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => ['error' => sprintf('%s requires a target struck earlier this turn.', $feat_name)],
              'mutations' => [],
              'events' => [],
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
      }

      if ($feat_id_normalized === 'reactive-shield') {
        $triggering_participant = $encounter
          ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
          : NULL;
        if (!is_array($triggering_participant)) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => ['error' => 'Reactive Shield attacker participant not found.'],
              'mutations' => [],
              'events' => [],
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
        $reaction_result = $this->reactionWindow->executeReaction(
          (int) ($participant['id'] ?? 0),
          'reactive-shield',
          array_merge($params, [
            'actor_id' => (int) ($triggering_participant['id'] ?? 0),
            'target_id' => (int) ($participant['id'] ?? 0),
            'type' => 'strike',
            'attack_type' => 'melee',
            'degree' => (string) ($params['degree'] ?? 'success'),
          ]),
          $encounter_id
        );
        $game_state['turn']['reaction_available'] = FALSE;
        return [
          'result' => $reaction_result + [
            'feat_name' => $feat_name,
            'feat_id' => $feat_id_normalized,
          ],
          'mutations' => [],
          'events' => [],
        ];
      }

      if ($feat_id_normalized === 'double-slice') {
        $primary_weapon = is_array($params['weapon'] ?? NULL) ? $params['weapon'] : [];
        $secondary_weapon = is_array($params['secondary_weapon'] ?? NULL)
          ? $params['secondary_weapon']
          : (is_array($params['offhand_weapon'] ?? NULL) ? $params['offhand_weapon'] : []);
        if ($primary_weapon === [] || $secondary_weapon === []) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => ['error' => 'Double Slice requires weapon and secondary_weapon selections.'],
              'mutations' => [],
              'events' => [],
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
        $encounter = $this->encounterStore->loadEncounter($encounter_id);
        $attacker_participant = $encounter
          ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id)
          : NULL;
        if (!is_array($attacker_participant)) {
          throw new \RuntimeException('Double Slice attacker participant missing.');
        }
        $map_attack_number = (int) ($attacker_participant['attacks_this_turn'] ?? 0) + 1;
        $strikes = [];
        foreach ([$primary_weapon, $secondary_weapon] as $weapon) {
          $strike_params = $params;
          $strike_params['feat_id'] = $feat_id_normalized;
          $strike_params['weapon'] = $weapon + [
            'map_attack_number' => $map_attack_number,
            'defer_damage' => TRUE,
          ];
          $strike = $this->processStrike(
            $encounter_id,
            (string) $actor_id,
            $target_id,
            $strike_params,
            $game_state,
            $dungeon_data,
            $campaign_id
          );
          if (!empty($strike['error'])) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => $strike,
                'mutations' => $strike['mutations'] ?? [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
          $strikes[] = $strike;
        }
        $target_participant = $this->findEncounterParticipantByEntityId($encounter, $target_id);
        if (!is_array($target_participant) || (int) ($target_participant['id'] ?? 0) <= 0) {
          throw new \RuntimeException('Double Slice target participant missing after successful strikes.');
        }
        $damage_by_type = [];
        foreach ($strikes as $strike) {
          $damage_type = (string) ($strike['damage_type'] ?? 'physical');
          $damage_by_type[$damage_type] = ($damage_by_type[$damage_type] ?? 0)
            + (int) ($strike['damage'] ?? 0);
        }
        $damage_application = $this->encounterActionExecutor->applyDamageBatch(
          $encounter_id,
          (string) $actor_id,
          [$target_id => $damage_by_type],
          'double-slice'
        );
        $damage_results = $damage_application['target_results'];
        $game_state['turn']['actions_remaining'] = max(
          0,
          (int) ($game_state['turn']['actions_remaining'] ?? 0) - 2
        );
        $this->syncEncounterParticipantTurnResources($encounter_id, $game_state);
        return [
          'result' => [
            'strike' => TRUE,
            'feat_name' => $feat_name,
            'feat_id' => $feat_id_normalized,
            'target_id' => $target_id,
            'strikes' => $strikes,
            'combined_damage' => array_sum(array_map(
              static fn(array $strike): int => (int) ($strike['damage'] ?? 0),
              $strikes
            )),
            'damage_results' => $damage_results,
          ],
          'events' => [],
        ];
      }

      if (($shared_feat_action['activity'] ?? '') === 'compound_unarmed_strike') {
        $participant_for_map = is_array($encounter)
          ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id)
          : NULL;
        $starting_map = max(1, (int) ($participant_for_map['attacks_this_turn'] ?? 0) + 1);
        $strikes = [];
        for ($index = 0; $index < max(1, (int) (
          $shared_feat_action['strike_count'] ?? 2
        )); $index++) {
          $strike_params = $params + [
            'feat_id' => $feat_id_normalized,
            'uses_unarmed' => TRUE,
          ];
          $strike_params['weapon'] = [
            'defer_action_cost' => TRUE,
            'map_attack_number' => $starting_map + $index,
            'defer_damage' => TRUE,
          ];
          $strike = $this->processStrike(
            $encounter_id,
            (string) $actor_id,
            $target_id,
            $strike_params,
            $game_state,
            $dungeon_data,
            $campaign_id
          );
          if (!empty($strike['error'])) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => $strike,
                'mutations' => [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
          $strikes[] = $strike;
        }
        $target_participant = $encounter
          ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
          : NULL;
        if (!is_array($target_participant)) {
          throw new \RuntimeException('Flurry target participant is unavailable.');
        }
        $combined_damage = array_sum(array_map(
          static fn(array $strike): int => (int) ($strike['damage'] ?? 0),
          $strikes
        ));
        $damage_result = NULL;
        if ($combined_damage > 0) {
          $damage_application = $this->encounterActionExecutor->applyDamageBatch(
            $encounter_id,
            (string) $actor_id,
            [$target_id => [
              (string) ($strikes[0]['damage_type'] ?? 'bludgeoning')
                => $combined_damage,
            ]],
            'flurry-of-blows'
          );
          $damage_result = $damage_application['target_results'][0] ?? NULL;
        }
        if (is_array($participant_for_map)) {
          $flurry_data = json_decode((string) (
            $participant_for_map['entity_ref'] ?? '{}'
          ), TRUE);
          $flurry_data = is_array($flurry_data) ? $flurry_data : [];
          $flurry_data['flourish_used_this_turn'] = TRUE;
          $this->encounterStore->updateParticipant(
            (int) $participant_for_map['id'],
            ['entity_ref' => json_encode(
              $flurry_data,
              JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            )]
          );
        }
        $flurry_effect = $this->resolveClassFeatAction(
          'flurry-of-blows',
          is_array($character_state) ? $character_state : []
        );
        $all_flurry_hits = count($strikes) > 0
          && count(array_filter(
            $strikes,
            static fn(array $strike): bool => in_array(
              $strike['degree'] ?? '',
              ['success', 'critical_success'],
              TRUE
            )
          )) === count($strikes);
        $stunning_conditions = [];
        if ($all_flurry_hits
          && ($flurry_effect['same_target_two_hits_required'] ?? FALSE)
          && is_array($flurry_effect)) {
          $roll = $this->numberGenerationService->rollPathfinderDie(20);
          $save_total = $roll + (int) ($params['fortitude_bonus'] ?? 0);
          $degree = $this->combatCalculator->calculateDegreeOfSuccess(
            $save_total,
            (int) ($character_state['class_dc'] ?? 15),
            $roll
          );
          $stunning_conditions = $degree === 'critical_failure'
            ? (array) ($flurry_effect['on_critical_failure_conditions'] ?? [])
            : ($degree === 'failure'
              ? (array) ($flurry_effect['on_failure_conditions'] ?? [])
              : []);
          foreach ($stunning_conditions as $spec) {
            if (!is_array($spec)) {
              continue;
            }
            $this->encounterActionExecutor->applyParticipantMutationBatch(
              $encounter_id,
              (string) $actor_id,
              [[
                'target' => $target_id,
                'mutations' => [[
                  'kind' => 'condition_apply',
                  'condition' => (string) (
                    $spec['condition'] ?? 'stunned'
                  ),
                  'value' => (int) ($spec['value'] ?? 1),
                  'duration' => [
                    'type' => 'rounds',
                    'remaining' => (int) ($spec['value'] ?? 1),
                  ],
                  'source' => ['action_id' => 'stunning-fist'],
                ]],
              ]],
              'stunning-fist'
            );
          }
        }
        $game_state['turn']['actions_remaining'] = max(
          0,
          (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
        );
        return [
          'result' => [
            'strike' => TRUE,
            'feat_id' => $feat_id_normalized,
            'strikes' => $strikes,
            'combined_damage' => $combined_damage,
            'damage_result' => $damage_result,
            'stunning_fist_conditions' => $stunning_conditions,
          ],
          'events' => [],
        ];
      }

      if ($feat_id_normalized === 'sudden-charge') {
        $movement_steps = is_array($params['movement_steps'] ?? NULL)
          ? array_values($params['movement_steps'])
          : [];
        if (count($movement_steps) !== 2) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => ['error' => 'Sudden Charge requires exactly two movement_steps.'],
              'mutations' => [],
              'events' => [],
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
        if ($this->movementResolver === NULL) {
          throw new \RuntimeException('Sudden Charge requires the movement resolver.');
        }
        $movement_encounter = $this->encounterStore->loadEncounter($encounter_id);
        $movement_participant = $movement_encounter
          ? $this->findEncounterParticipantByEntityId($movement_encounter, (string) $actor_id)
          : NULL;
        if (!is_array($movement_participant)) {
          throw new \RuntimeException('Sudden Charge actor participant missing for movement preflight.');
        }
        $movement_scope = $this->movementResolver->buildMovementScope($dungeon_data);
        $movement_h3 = strtolower(trim((string) ($movement_participant['position_h3'] ?? '')));
        $simulated_position = $this->resolveH3PresentationHex($dungeon_data, $movement_h3);
        $diagonal_count = (int) ($game_state['turn']['diagonal_count'] ?? 0);
        $movement_results = [];
        foreach ($movement_steps as $step_index => $step) {
          if (!is_array($step) || !is_array($step['to_hex'] ?? NULL)) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => ['error' => 'Each Sudden Charge movement_step requires to_hex.'],
                'mutations' => [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
          $movement_type = (string) ($step['movement_type'] ?? 'land');
          $speed = $this->movementResolver->getCreatureSpeed($movement_participant, $movement_type);
          if ($speed <= 0) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => ['error' => "No {$movement_type} speed for Sudden Charge."],
                'mutations' => [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
          if (!$this->movementResolver->isPassable($step['to_hex'], $movement_scope)) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => ['error' => sprintf('Sudden Charge step %d is impassable.', $step_index + 1)],
                'mutations' => [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
          $cost = $this->movementResolver->calculateMovementCost(
            $simulated_position,
            $step['to_hex'],
            $movement_scope,
            $diagonal_count,
            $movement_type
          );
          if ((int) ($cost['cost'] ?? 0) > $speed) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => ['error' => sprintf('Sudden Charge step %d exceeds movement range.', $step_index + 1)],
                'mutations' => [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
          $simulated_position = [
            'q' => (int) ($step['to_hex']['q'] ?? 0),
            'r' => (int) ($step['to_hex']['r'] ?? 0),
          ];
          $diagonal_count = (int) ($cost['new_diagonal_count'] ?? $diagonal_count);
        }

        foreach ($movement_steps as $step) {
          $move_params = $step + ['action_cost' => 0];
          $move = $this->processStride(
            $encounter_id,
            (string) $actor_id,
            $move_params,
            $game_state,
            $dungeon_data,
            $campaign_id
          );
          if (!empty($move['error'])) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => $move,
                'mutations' => $move['mutations'] ?? [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
          $movement_results[] = $move;
        }

        $strike_params = $params;
        $strike_params['feat_id'] = $feat_id_normalized;
        $strike_params['weapon'] = is_array($params['weapon'] ?? NULL) ? $params['weapon'] : [];
        $strike = $this->processStrike(
          $encounter_id,
          (string) $actor_id,
          $target_id,
          $strike_params,
          $game_state,
          $dungeon_data,
          $campaign_id
        );
        if (!empty($strike['error'])) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => $strike,
              'mutations' => array_merge(
                $movement_results[0]['mutations'] ?? [],
                $movement_results[1]['mutations'] ?? [],
                $strike['mutations'] ?? []
              ),
              'events' => [],
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
        $game_state['turn']['actions_remaining'] = max(
          0,
          (int) ($game_state['turn']['actions_remaining'] ?? 0) - 2
        );
        $this->syncEncounterParticipantTurnResources($encounter_id, $game_state);
        return [
          'result' => [
            'feat_name' => $feat_name,
            'feat_id' => $feat_id_normalized,
            'movement' => $movement_results,
            'strike' => $strike,
          ],
          'events' => [],
        ];
      }

      $compound_strike_count = ($shared_feat_action['strike_count_mode'] ?? '') === 'target_count'
        ? count($compound_target_ids)
        : max(1, (int) ($shared_feat_action['strike_count'] ?? 1));
      if (str_contains(
        strtolower((string) ($shared_feat_action['activity'] ?? '')),
        'compound_'
      )) {
        $compound_count = $compound_strike_count;
        if (!empty($params['volley_weapon'])
          && in_array($feat_id_normalized, ['hunted-shot', 'penetrating-shot'], TRUE)) {
          $compound_count = 1;
        }
        $compound_target_refs = $compound_target_ids !== []
          ? $compound_target_ids
          : array_fill(0, $compound_count, $target_id);
        if (count($compound_target_refs) !== $compound_count
          && count($compound_target_refs) === 1) {
          $compound_target_refs = array_fill(
            0,
            $compound_count,
            $compound_target_refs[0]
          );
        }
        if (count($compound_target_refs) !== $compound_count) {
          throw new \RuntimeException(sprintf(
            '%s requires %d Strike targets.',
            (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
            $compound_count
          ));
        }
        $participant_for_map = is_array($encounter)
          ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id)
          : NULL;
        $starting_map = max(
          1,
          (int) ($participant_for_map['attacks_this_turn'] ?? 0) + 1
        );
        $weapons = array_values((array) (
          $params['weapons']
          ?? $params['weapon_sequence']
          ?? []
        ));
        $strikes = [];
        foreach ($compound_target_refs as $index => $compound_target_id) {
          $weapon = is_array($weapons[$index] ?? NULL)
            ? $weapons[$index]
            : (is_array($params['weapon'] ?? NULL) ? $params['weapon'] : []);
          $strike_params = $params + [
            'feat_id' => $feat_id_normalized,
            'requires_hunted_prey' => !empty(
              $shared_feat_action['requires_hunted_prey']
            ),
          ];
          $strike_params['weapon'] = $weapon + [
            'defer_damage' => TRUE,
            'defer_action_cost' => TRUE,
            'map_attack_number' => max(
              $starting_map,
              (int) ($shared_feat_action['map_attack_number_floor'] ?? 1)
            ) + $index,
            'force_target_flat_footed' => $index > 0
              && !empty($shared_feat_action['second_strike_target_flat_footed']),
          ];
          $strike = $this->processStrike(
            $encounter_id,
            (string) $actor_id,
            (string) $compound_target_id,
            $strike_params,
            $game_state,
            $dungeon_data,
            $campaign_id
          );
          if (!empty($strike['error'])) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => $strike,
                'mutations' => [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
          $strikes[] = $strike + ['target_id' => (string) $compound_target_id];
        }
        $damage_by_target = [];
        foreach ($strikes as $strike) {
          if ((int) ($strike['damage'] ?? 0) <= 0) {
            continue;
          }
          $key = (string) ($strike['target_id'] ?? '');
          $damage_by_target[$key][(string) ($strike['damage_type'] ?? 'physical')]
            = ($damage_by_target[$key][(string) ($strike['damage_type'] ?? 'physical')] ?? 0)
              + (int) $strike['damage'];
        }
        $compound_encounter = $this->encounterStore->loadEncounter($encounter_id);
        $damage_application = $this->encounterActionExecutor->applyDamageBatch(
          $encounter_id,
          (string) $actor_id,
          $damage_by_target,
          $feat_id_normalized
        );
        $damage_results = $damage_application['target_results'];
        $game_state['turn']['actions_remaining'] = max(
          0,
          (int) ($game_state['turn']['actions_remaining'] ?? 0)
          - (int) ($shared_feat_action['action_cost'] ?? 1)
        );
        return [
          'result' => [
            'strike' => TRUE,
            'feat_id' => $feat_id_normalized,
            'strikes' => $strikes,
            'target_ids' => $compound_target_refs,
            'damage_results' => $damage_results,
          ],
          'events' => [],
        ];
      }
      if (($shared_feat_action['activity'] ?? '') === 'movement_strike') {
        $requirements = is_array($shared_feat_action['requirements'] ?? NULL)
          ? $shared_feat_action['requirements']
          : [];
        $required_instinct = strtolower((string) ($requirements['instinct'] ?? ''));
        $actor_instinct = strtolower((string) (
          $character_state['subclass']
          ?? $character_state['basicInfo']['subclass']
          ?? $character_state['instinct']
          ?? ''
        ));
        if ($required_instinct !== '' && $actor_instinct !== $required_instinct) {
          throw new \RuntimeException(sprintf(
            '%s requires the %s instinct.',
            (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
            $required_instinct
          ));
        }
        $movement_steps = is_array($params['movement_steps'] ?? NULL)
          ? array_values($params['movement_steps'])
          : [];
        if ($movement_steps === []) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => ['error' => sprintf('%s requires movement_steps.', $feat_name)],
              'mutations' => [],
              'events' => [],
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
        $post_movement = !empty($shared_feat_action['optional_post_movement'])
          && !empty($params['move_after_strike']);
        $movement_results = [];
        foreach (!$post_movement ? $movement_steps : [] as $step) {
          $movement_results[] = $this->processStride(
            $encounter_id,
            (string) $actor_id,
            (is_array($step) ? $step : []) + ['action_cost' => 0],
            $game_state,
            $dungeon_data,
            $campaign_id
          );
          if (!empty($movement_results[array_key_last($movement_results)]['error'])) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => $movement_results[array_key_last($movement_results)],
                'mutations' => [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
        }
        $strike_params = $params + ['feat_id' => $feat_id_normalized];
        $strike = $this->processStrike(
          $encounter_id,
          (string) $actor_id,
          $target_id,
          $strike_params,
          $game_state,
          $dungeon_data,
          $campaign_id
        );
        if ($post_movement) {
          foreach ($movement_steps as $step) {
            $movement_results[] = $this->processStride(
              $encounter_id,
              (string) $actor_id,
              (is_array($step) ? $step : []) + ['action_cost' => 0],
              $game_state,
              $dungeon_data,
              $campaign_id
            );
          }
        }
        $game_state['turn']['actions_remaining'] = max(
          0,
          (int) ($game_state['turn']['actions_remaining'] ?? 0)
          - (int) ($shared_feat_action['action_cost'] ?? 1)
        );
        return [
          'result' => [
            'strike' => TRUE,
            'feat_id' => $feat_id_normalized,
            'movement' => $movement_results,
            'strike_result' => $strike,
          ],
          'events' => [],
        ];
      }
      if ($compound_strike_count > 1) {
        if (count($compound_target_ids) !== $compound_strike_count) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => ['error' => sprintf('%s requires exactly %d target IDs.', $feat_name, $compound_strike_count)],
              'mutations' => [],
              'events' => [],
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
        if (!empty($shared_feat_action['targets_must_differ'])
          && count(array_unique($compound_target_ids)) !== $compound_strike_count) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => ['error' => sprintf('%s requires separate targets.', $feat_name)],
              'mutations' => [],
              'events' => [],
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
        $encounter = $this->encounterStore->loadEncounter($encounter_id);
        $actor_participant = $encounter
          ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id)
          : NULL;
        if (!is_array($actor_participant)) {
          throw new \RuntimeException('Compound Strike attacker participant missing.');
        }
        $starting_map_attack = (int) ($actor_participant['attacks_this_turn'] ?? 0) + 1;
        $strikes = [];
        $shared_damage_roll = NULL;
        foreach ($compound_target_ids as $strike_index => $compound_target_id) {
          $strike_params = $params;
          $strike_params['feat_id'] = $feat_id_normalized;
          $strike_params['attack_bonus_adjustment'] = (int) ($shared_feat_action['attack_bonus_adjustment'] ?? 0);
          $strike_params['defer_action_cost'] = TRUE;
          $strike_params['suppress_action_trait_policy'] = $strike_index > 0;
          $strike_params['weapon'] = is_array($params['weapon'] ?? NULL) ? $params['weapon'] : [];
          if (!empty($shared_feat_action['requires_two_weapons'])) {
            $weapon_selections = array_values(array_filter(
              [
                is_array($params['weapon'] ?? NULL) ? $params['weapon'] : NULL,
                is_array($params['secondary_weapon'] ?? NULL) ? $params['secondary_weapon'] : NULL,
              ],
              'is_array'
            ));
            if (count($weapon_selections) !== 2) {
              return [
                'abort_response' => [
                  'success' => FALSE,
                  'result' => ['error' => 'Two-Weapon Flurry requires weapon and secondary_weapon selections.'],
                  'mutations' => [],
                  'events' => [],
                  'phase_transition' => NULL,
                  'narration' => NULL,
                ],
              ];
            }
            $strike_params['weapon'] = $weapon_selections[$strike_index];
          }
          $strike_params['weapon']['map_attack_number'] = $starting_map_attack;
          $strike_params['weapon']['defer_damage'] = !empty($shared_feat_action['reuse_compound_damage_roll']);
          if ($shared_damage_roll !== NULL
            && !empty($shared_feat_action['reuse_compound_damage_roll'])) {
            $strike_params['forced_damage_roll'] = $shared_damage_roll;
          }
          $strike = $this->processStrike(
            $encounter_id,
            (string) $actor_id,
            $compound_target_id,
            $strike_params,
            $game_state,
            $dungeon_data,
            $campaign_id
          );
          if (!empty($strike['error'])) {
            return [
              'abort_response' => [
                'success' => FALSE,
                'result' => $strike,
                'mutations' => [],
                'events' => [],
                'phase_transition' => NULL,
                'narration' => NULL,
              ],
            ];
          }
          if ($shared_damage_roll === NULL
            && !empty($shared_feat_action['reuse_compound_damage_roll'])
            && is_array($strike['damage_roll'] ?? NULL)) {
            $shared_damage_roll = $strike['damage_roll'];
          }
          $strikes[] = $strike;
        }
        $damage_results = [];
        if (!empty($shared_feat_action['reuse_compound_damage_roll'])) {
          $damage_by_target = [];
          foreach ($strikes as $strike) {
            $damage = (int) ($strike['damage'] ?? 0);
            if ($damage <= 0) {
              continue;
            }
            $target_ref = (string) ($strike['target_id'] ?? '');
            $damage_type = (string) ($strike['damage_type'] ?? 'physical');
            $damage_by_target[$target_ref][$damage_type] =
              ($damage_by_target[$target_ref][$damage_type] ?? 0) + $damage;
          }
          $damage_application = $this->encounterActionExecutor->applyDamageBatch(
            $encounter_id,
            (string) $actor_id,
            $damage_by_target,
            $feat_id_normalized
          );
          $damage_results = $damage_application['target_results'];
        }
        $game_state['turn']['actions_remaining'] = max(
          0,
          (int) ($game_state['turn']['actions_remaining'] ?? 0)
          - (int) ($shared_feat_action['action_cost'] ?? 1)
        );
        return [
          'result' => [
            'strike' => TRUE,
            'feat_name' => $feat_name,
            'feat_id' => $feat_id_normalized,
            'strikes' => $strikes,
            'target_ids' => $compound_target_ids,
            'damage_roll' => $shared_damage_roll,
            'damage_results' => $damage_results,
          ],
          'events' => [],
        ];
      }

      $strike_params = $params;
      $strike_params['feat_id'] = $feat_id_normalized;
      $strike_params['requires_hunted_prey'] = !empty(
        $shared_feat_action['requires_hunted_prey']
      );
      $strike = $this->processStrike(
        $encounter_id,
        (string) $actor_id,
        $target_id,
        $strike_params,
        $game_state,
        $dungeon_data,
        $campaign_id
      );
      if (!empty($strike['error'])) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => $strike,
            'mutations' => $strike['mutations'] ?? [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      if ($feat_id_normalized === 'channel-smite'
        && in_array(
          strtolower((string) ($strike['degree'] ?? '')),
          ['success', 'critical_success'],
          TRUE
        )) {
        if (!is_array($character_state)) {
          throw new \RuntimeException(
            'Channel Smite requires canonical Cleric state.'
          );
        }
        $runtime = new ClericRuntimeService();
        $spell = strtolower((string) (
          $params['font_spell']
          ?? $character_state['cleric_state']['divine_font']
          ?? ''
        ));
        $character_state = $runtime->spendFont(
          $character_state,
          $spell,
          max(1, (int) ($params['font_spell_rank'] ?? 1))
        );
        $pending = (array) (
          $character_state['cleric_state']['channel_pending'] ?? []
        );
        $rank = max(1, (int) ($pending['rank'] ?? 1));
        $roll = (new EffectRollModifierService(
          $this->numberGenerationService,
          $this->combatCalculator
        ))->rollFormula($rank . 'd8');
        $damage_type = $spell === 'harm' ? 'void' : 'good';
        $this->encounterActionExecutor->applyDamageBatch(
          $encounter_id,
          (string) $actor_id,
          [(string) $target_id => [
            $damage_type => (int) $roll['total'],
          ]],
          'channel-smite'
        );
        $character_state['cleric_state']['channel_pending'] = [];
        $this->persistCanonicalCharacterState(
          $actor_entity,
          $campaign_id,
          $character_state
        );
        $strike['channel_smite_damage'] = (int) $roll['total'];
        $strike['channel_smite_damage_type'] = $damage_type;
      }
      if ($feat_id_normalized === 'snagging-strike'
        && in_array($strike['degree'] ?? '', ['success', 'critical_success'], TRUE)
        && (int) ($strike['damage'] ?? 0) > 0) {
        $encounter = $this->encounterStore->loadEncounter($encounter_id);
        $target_participant = $encounter
          ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
          : NULL;
        if (!is_array($target_participant) || (int) ($target_participant['id'] ?? 0) <= 0) {
          throw new \RuntimeException('Snagging Strike target participant missing after successful strike.');
        }
        $this->encounterActionExecutor->applyParticipantMutationBatch(
          $encounter_id,
          (string) $actor_id,
          [[
            'target' => $target_id,
            'mutations' => [[
              'kind' => 'condition_apply',
              'condition' => 'flat_footed',
              'value' => 0,
              'duration' => 'until_source_turn',
              'source' => [
                'action_id' => 'snagging-strike:' . (string) $actor_id,
              ],
            ]],
          ]],
          'snagging-strike'
        );
      }
      $shared_effects = $this->applySharedStrikeFeatEffects(
        $shared_feat_action,
        $strike,
        (string) $actor_id,
        $target_id,
        $encounter_id,
        $game_state
      );
      if (!empty($shared_feat_action['end_rage_after_strike'])
        && is_array($character_state)
        && $this->rageRuntime->isActive($character_state)) {
        $character_state = $this->rageRuntime->endRage($character_state, [
          'now' => time(),
          'round' => (int) ($game_state['round'] ?? 0),
          'current_temporary_hp' => (int) ($participant['temp_hp'] ?? 0),
        ]);
        $this->clearSharedRageRecipients($encounter_id, (string) $actor_id);
        $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      }
      $this->applySharedStrikeTargetState(
        $shared_feat_action,
        $strike,
        $target_id,
        (string) $actor_id,
        $encounter_id
      );
      $debilitation_result = $this->applyRogueDebilitatingStrike(
        $strike,
        $target_id,
        (string) $actor_id,
        $character_state,
        $params,
        (int) ($game_state['round'] ?? 0),
        $encounter_id
      );
      if (is_array($debilitation_result['canonical_state'] ?? NULL)
        && is_array($character_state)) {
        $character_state['rogue_state'] =
          $debilitation_result['canonical_state'];
        $this->persistCanonicalCharacterState(
          $actor_entity,
          $campaign_id,
          $character_state
        );
      }
      $master_strike_result = $this->resolveRogueMasterStrike(
        $strike,
        $character_state,
        (string) $actor_id,
        $target_id,
        $encounter_id
      );
      $followup_result = NULL;
      $followup_spent_action = 0;
      if (($shared_feat_action['followup_action'] ?? '') === 'trip') {
        $forced_degree = '';
        if (in_array($strike['degree'] ?? '', ['success', 'critical_success'], TRUE)
          && is_string($shared_feat_action['followup_forced_degree'] ?? NULL)) {
          $forced_degree = (string) $shared_feat_action['followup_forced_degree'];
        }
        $consumes_followup_action = (bool) (
          $shared_feat_action['followup_consumes_action'] ?? TRUE
        );
        $followup_result = $this->routeTripIntentExecution(
          $encounter_id,
          (string) $actor_id,
          $target_id,
          $params + [
            'forced_degree' => $forced_degree,
            'does_not_consume_action' => !$consumes_followup_action,
          ],
          $game_state
        );
        $followup_spent_action = $consumes_followup_action ? 1 : 0;
      }
      elseif (($shared_feat_action['followup_action'] ?? '') === 'shove') {
        $followup_result = $this->routeShoveIntentExecution(
          $encounter_id,
          (string) $actor_id,
          $target_id,
          $params + [
            'forced_degree' => $strike['degree'] ?? 'failure',
            'does_not_consume_action' => TRUE,
            'push_success_ft' => (int) ($shared_feat_action['followup_success_distance_feet'] ?? 5),
            'push_critical_ft' => (int) ($shared_feat_action['followup_critical_distance_feet'] ?? 10),
            'push_failure_ft' => (int) ($shared_feat_action['followup_failure_distance_feet'] ?? 0),
          ],
          $game_state,
          $dungeon_data,
          $campaign_id
        );
      }
      elseif (($shared_feat_action['followup_action'] ?? '') === 'disarm') {
        $followup_result = $this->routeDisarmIntentExecution(
          $encounter_id,
          (string) $actor_id,
          $target_id,
          $params + [
            'forced_degree' => $strike['degree'] ?? 'failure',
            'does_not_consume_action' => TRUE,
          ],
          $game_state
        );
      }
      $action_cost = $uses_shared_strike_action
        ? max(0, (int) ($shared_feat_action['action_cost'] ?? 1) - $followup_spent_action)
        : ($feat_id_normalized === 'power-attack' ? 2 : 1);
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      if (!empty($shared_feat_action['ends_turn'])) {
        $game_state['turn']['actions_remaining'] = 0;
      }
      return [
        'result' => $strike + [
          'feat_name' => $feat_name,
          'feat_id' => $feat_id_normalized,
          'shared_effects' => $shared_effects,
          'followup_result' => $followup_result,
          'debilitation_result' => $debilitation_result,
          'master_strike_result' => $master_strike_result,
        ],
        'events' => [],
      ];
    }

    $target_id = trim((string) ($params['target_id'] ?? ''));
    $action_cost = !empty($params['skip_action_cost'])
      ? 0
      : (is_numeric($shared_feat_action['action_cost'] ?? NULL)
        ? (int) $shared_feat_action['action_cost']
        : $this->getActionCost('feat', $params));
    if (($shared_feat_action['activity'] ?? '') === 'modifier_effect'
      || in_array(
        $feat_id_normalized,
        ['raise-symbol', 'align-armament'],
        TRUE
      )) {
      if (!is_array($character_state) || !is_array($participant)) {
        throw new \RuntimeException(
          'Cleric effect activation requires canonical state.'
        );
      }
      $value = is_numeric($shared_feat_action['value'] ?? NULL)
        ? (int) $shared_feat_action['value']
        : ($feat_id_normalized === 'raise-symbol' ? 2 : 0);
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        $encounter_id,
        (string) $actor_id,
        [[
          'target' => (string) $actor_id,
          'mutations' => [[
            'kind' => 'modifier_effect',
            'definition_id' => $feat_id_normalized,
            'stats' => (array) ($shared_feat_action['stats'] ?? []),
            'value' => $value,
            'modifier_type' => (string) (
              $shared_feat_action['modifier_type'] ?? 'circumstance'
            ),
            'duration' => $shared_feat_action['duration'] ?? NULL,
          ]],
        ]],
        $feat_id_normalized
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'effect' => $feat_id_normalized,
          'stats' => (array) ($shared_feat_action['stats'] ?? []),
          'value' => $value,
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'jump') {
      $degree = strtolower((string) ($params['degree'] ?? 'success'));
      $unstable = (new InventorRuntimeService())->resolveUnstable(
        is_array($character_state) ? $character_state : [],
        $feat_id_normalized,
        $degree
      );
      if (is_array($character_state)) {
        $character_state = $unstable['character_data'];
        $this->persistCanonicalCharacterState(
          $actor_entity,
          $campaign_id,
          $character_state
        );
      }
      if ($unstable['damage'] > 0 && is_array($participant)) {
        $this->encounterActionExecutor->applyDamageBatch(
          $encounter_id,
          (string) $actor_id,
          [(string) $actor_id => ['fire' => $unstable['damage']]],
          'explosive-leap:unstable'
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'distance_feet' => (int) (
            $shared_feat_action['distance_feet'] ?? 30
          ),
          'unstable_damage' => $unstable['damage'],
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'repair') {
      if (!is_array($character_state)) {
        throw new \RuntimeException(
          'Haphazard Repair requires canonical Inventor state.'
        );
      }
      $profile = (array) (
        $character_state['inventor_state']['innovation_profile'] ?? []
      );
      $repair = (new InventorRuntimeService())->haphazardRepair(
        $character_state,
        (int) ($params['innovation_max_hp'] ?? $profile['max_hp'] ?? 10),
        (int) ($params['innovation_current_hp'] ?? $profile['hp'] ?? 0),
        (string) ($params['degree'] ?? 'success')
      );
      $character_state = $repair['character_data'];
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $damage = (int) (
        $character_state['inventor_state']['last_unstable_damage'] ?? 0
      );
      if ($damage > 0 && is_array($participant)) {
        $this->encounterActionExecutor->applyDamageBatch(
          $encounter_id,
          (string) $actor_id,
          [(string) $actor_id => ['fire' => $damage]],
          'haphazard-repair:unstable'
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'innovation_hp' => $character_state['inventor_state']['innovation_profile']['hp'],
          'healed' => $repair['healed'],
          'unstable_damage' => $damage,
        ],
        'events' => [],
      ];
    }
    if ($feat_id_normalized === 'tamper') {
      $roll = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $roll + (int) ($params['crafting_modifier'] ?? 0);
      $degree = $this->combatCalculator->calculateDegreeOfSuccess(
        $total,
        (int) ($params['reflex_dc'] ?? 15),
        $roll
      );
      $effect = strtolower((string) ($params['target_type'] ?? 'weapon'));
      $penalty = $effect === 'armor'
        ? ['condition' => 'flat-footed', 'speed_penalty_feet' => 10]
        : ['attack_penalty' => 2, 'damage_penalty' => 2];
      if (in_array($degree, ['success', 'critical_success'], TRUE)
        && $encounter && $target_id !== '') {
        $tampered_participant = $this->findEncounterParticipantByEntityId(
          $encounter,
          $target_id
        );
        if (is_array($tampered_participant)) {
          $tamper_mutations = [[
            'kind' => 'modifier_effect',
            'definition_id' => 'tamper-weapon',
            'stats' => ['attack', 'damage'],
            'value' => -2,
            'modifier_type' => 'circumstance',
            'duration' => [
              'type' => 'rounds',
              'remaining' => 1,
            ],
            'trigger_policy' => $degree === 'critical_success'
              ? ['trigger' => 'target_interacts']
              : [],
          ]];
          if ($effect === 'armor') {
            $tamper_mutations = [[
              'kind' => 'condition_apply',
              'condition' => 'flat_footed',
              'value' => 0,
              'duration' => ['type' => 'rounds', 'remaining' => 1],
              'source' => ['action_id' => 'tamper'],
            ], [
              'kind' => 'modifier_effect',
              'definition_id' => 'tamper-armor',
              'stats' => ['speed'],
              'value' => -10,
              'modifier_type' => 'circumstance',
              'duration' => [
                'type' => 'rounds',
                'remaining' => 1,
              ],
            ]];
          }
          $this->encounterActionExecutor->applyParticipantMutationBatch(
            $encounter_id,
            (string) $actor_id,
            [[
              'target' => $target_id,
              'mutations' => $tamper_mutations,
            ]],
            'tamper'
          );
        }
      }
      if ($degree === 'critical_failure' && is_array($participant)) {
        $tamper_damage = (int) (
            $character_state['basicInfo']['level']
            ?? $character_state['level']
            ?? 1
          );
        $this->encounterActionExecutor->applyDamageBatch(
          $encounter_id,
          (string) $actor_id,
          [(string) $actor_id => ['fire' => $tamper_damage]],
          'tamper:critical-failure'
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'roll' => $roll,
          'total' => $total,
          'degree' => $degree,
          'target_type' => $effect,
          'effect' => in_array($degree, ['success', 'critical_success'], TRUE)
            ? $penalty
            : [],
          'duration' => $degree === 'critical_success'
            ? 'until_target_interacts'
            : 'start_of_your_next_turn',
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['grants_panache_for_style'] ?? '') !== '') {
      $this->resolveSwashbucklerPanacheCheck(
        $encounter_id,
        $actor_id,
        strtolower((string) (
          $shared_feat_action['id']
          ?? $feat_id_normalized
          ?? ''
        )),
        (string) ($params['degree'] ?? '')
      );
    }
    if (($shared_feat_action['activity'] ?? '') === 'hunt_prey') {
      if (!is_array($character_state)) {
        throw new \RuntimeException('Hunt Prey requires canonical Ranger state.');
      }
      $targets = array_values(array_filter(array_map(
        'strval',
        (array) ($params['target_ids'] ?? (
          $target_id !== '' ? [$target_id] : []
        ))
      )));
      $character_state = $this->rangerRuntime->initialize($character_state);
      $maximum_prey = (int) (
        $character_state['features']['featEffects']['feat_overrides']['triple-threat']['maximum_prey']
        ?? $character_state['features']['featEffects']['feat_overrides']['double-prey']['maximum_prey']
        ?? 1
      );
      $character_state['ranger_state']['max_prey'] = $maximum_prey;
      $character_state = $this->rangerRuntime->huntPrey(
        $character_state,
        $targets
      );
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $participant_data['ranger_state'] = $character_state['ranger_state'];
      if (is_array($participant)) {
        $this->encounterStore->updateParticipant(
          (int) $participant['id'],
          ['entity_ref' => json_encode(
            $participant_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - (
          $target_id !== ''
          && (int) ($character_state['basicInfo']['level'] ?? $character_state['level'] ?? 1) >= 19
          && (int) ($game_state['turn']['attacks_this_turn'] ?? 0) === 0
          && (int) ($game_state['turn']['actions_remaining'] ?? 0) === 3
            ? 0
            : $action_cost
        )
      );
      return [
        'result' => ['ranger_state' => $character_state['ranger_state']],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'share_prey_benefits') {
      if (!is_array($character_state) || $target_id === '') {
        throw new \RuntimeException("Warden's Boon requires Ranger state and an ally.");
      }
      $character_state = $this->rangerRuntime->sharePrey(
        $character_state,
        $target_id,
        (string) ($params['prey_target_id'] ?? '')
      );
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      $ally_participant = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
        : NULL;
      if (is_array($ally_participant)) {
        $ally_data = json_decode((string) (
          $ally_participant['entity_ref'] ?? '{}'
        ), TRUE);
        $ally_data = is_array($ally_data) ? $ally_data : [];
        $shared = end($character_state['ranger_state']['shared_prey']);
        $ally_data['shared_ranger_state'] = [
          'owner_id' => (string) $actor_id,
          'edge' => (string) ($shared['edge'] ?? ''),
          'prey' => [(string) ($shared['target_id'] ?? '')],
          'created_round' => (int) ($game_state['round'] ?? 0),
          'expires_round' => (int) ($game_state['round'] ?? 0) + 1,
          'duration' => (string) ($shared_feat_action['duration'] ?? 'until_end_of_ally_next_turn'),
        ];
        $this->encounterStore->updateParticipant(
          (int) $ally_participant['id'],
          ['entity_ref' => json_encode(
            $ally_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => ['shared_prey' => $character_state['ranger_state']['shared_prey']],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'metamagic') {
      $game_state['turn']['metamagic_pending'][(string) $actor_id] =
        (string) $feat_id_normalized;
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'metamagic_declared' => TRUE,
          'metamagic_id' => $feat_id_normalized,
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'devotion_healing') {
      if (!is_array($character_state) || !is_array($participant) || $target_id === '') {
        throw new \RuntimeException('Lay on Hands requires Champion state, actor, and target.');
      }
      if (!is_array($character_state['champion_state'] ?? NULL)) {
        $character_state = $this->championRuntime->initialize($character_state);
      }
      $character_state = $this->championRuntime->spendFocusPoint(
        $character_state,
        'lay-on-hands'
      );
      $target_participant = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
        : NULL;
      if (!is_array($target_participant)) {
        throw new \RuntimeException('Lay on Hands target is unavailable.');
      }
      $rank = max(1, (int) ceil(max(1, (int) (
        $character_state['basicInfo']['level']
        ?? $character_state['level']
        ?? 1
      )) / 2));
      $undead = strtolower((string) (
        $params['target_type'] ?? $params['creature_type'] ?? ''
      )) === 'undead';
      $mount = strtolower((string) (
        $params['target_type'] ?? $params['creature_type'] ?? ''
      )) === 'mount';
      $vengeful_oath = !empty(
        $character_state['features']['featEffects']['feat_overrides']['vengeful-oath']['allows_good_damage_against_witnessed_evil_actor']
      ) && !empty($params['witnessed_harming_ally_or_innocent']);
      $ultimate_mercy = !empty(
        $character_state['features']['featEffects']['feat_overrides']['ultimate-mercy']['lay_on_hands_resurrection']
      ) && !empty($params['died_since_last_turn'])
        && (int) ($target_participant['hp'] ?? 0) <= 0;
      $blocked_death = strtolower((string) (
        $params['death_effect'] ?? ''
      ));
      if ($ultimate_mercy && in_array($blocked_death, ['death', 'disintegrate'], TRUE)) {
        throw new \RuntimeException('Ultimate Mercy cannot restore this death effect.');
      }
      $lay_mutation = $ultimate_mercy
        ? [
          'kind' => 'revive',
          'amount' => 1,
          'dying_value' => 1,
          'source_id' => 'ultimate-mercy',
        ]
        : (($undead || $vengeful_oath)
          ? [
            'kind' => 'damage',
            'delivery' => 'spell',
            'components' => [[
              'amount' => $vengeful_oath
                ? 6 * $rank
                : 1 + max(0, $rank - 1),
              'damage_type' => 'good',
            ]],
            'source' => ['action_id' => 'lay-on-hands'],
          ]
          : [
            'kind' => 'heal',
            'amount' => $mount && !empty(
              $character_state['features']['featEffects']['feat_overrides']['heal-mount']
            ) ? 10 * $rank : 6 * $rank,
            'source' => ['action_id' => 'lay-on-hands'],
          ]);
      $lay_application = $this->encounterActionExecutor
        ->applyParticipantMutationBatch(
          $encounter_id,
          (string) $actor_id,
          [[
            'target' => $target_id,
            'mutations' => [$lay_mutation],
          ]],
          'lay-on-hands'
        );
      $applied_mutation = $lay_application['target_results'][0]['mutations'][0]
        ?? [];
      $result = match ((string) ($applied_mutation['kind'] ?? '')) {
        'heal' => (array) ($applied_mutation['healing_result'] ?? []),
        'revive' => (array) ($applied_mutation['revive_result'] ?? []),
        'damage' => (array) (
          $applied_mutation['damage_results'][0] ?? []
        ),
        default => $applied_mutation,
      };
      $metamagic_id = strtolower((string) (
        $game_state['turn']['metamagic_pending'][(string) $actor_id] ?? ''
      ));
      $counteracted = [];
      if ($metamagic_id !== '') {
        $mercy_action = $this->resolveClassFeatAction(
          $metamagic_id,
          $character_state
        );
        $allowed_conditions = array_map(
          'strtolower',
          (array) ($mercy_action['counteract_conditions'] ?? [])
        );
        foreach ($this->conditionManager->getActiveConditions(
          (int) $target_participant['id'],
          $encounter_id
        ) as $condition) {
          $condition_type = strtolower((string) (
            $condition['condition_type'] ?? ''
          ));
          if (!in_array($condition_type, $allowed_conditions, TRUE)
            && !($condition_type === 'frightened' && in_array('fear', $allowed_conditions, TRUE))) {
            continue;
          }
          $this->conditionManager->removeCondition(
            (int) $target_participant['id'],
            (int) ($condition['id'] ?? 0),
            $encounter_id
          );
          $counteracted[] = $condition_type;
        }
        unset($game_state['turn']['metamagic_pending'][(string) $actor_id]);
      }
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      $participant_data['champion_state'] = $character_state['champion_state'];
      $this->encounterStore->updateParticipant(
        (int) $participant['id'],
        ['entity_ref' => json_encode(
          $participant_data,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )]
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'lay_on_hands' => $result,
          'target_type' => $ultimate_mercy ? 'recently_dead' : ($undead
            ? 'undead'
            : ($vengeful_oath ? 'witnessed_evil_actor' : ($mount ? 'mount' : 'living'))),
          'counteracted_conditions' => $counteracted,
          'champion_state' => $character_state['champion_state'],
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'mark_enemy') {
      if (!is_array($character_state) || $target_id === '') {
        throw new \RuntimeException('Smite Evil requires Champion state and a target.');
      }
      $divine_allies = (array) (
        $character_state['champion_state']['divine_allies']
        ?? $character_state['features']['featSelections']['divine-ally']
        ?? []
      );
      if (!in_array('blade', $divine_allies, TRUE)) {
        throw new \RuntimeException('Smite Evil requires a Blade Ally.');
      }
      $damage_bonus = (int) ($shared_feat_action['damage_bonus'] ?? 4);
      if (strtolower((string) (
        $character_state['class_proficiencies']['martial_weapons'] ?? 'trained'
      )) === 'master' || strtolower((string) (
        $character_state['class_proficiencies']['martial_weapons'] ?? 'trained'
      )) === 'legendary') {
        $damage_bonus = (int) (
          $shared_feat_action['damage_bonus_at_master'] ?? $damage_bonus
        );
      }
      $character_state['smite_evil'] = [
        'target_id' => $target_id,
        'damage_bonus' => $damage_bonus,
        'damage_type' => (string) ($shared_feat_action['damage_type'] ?? 'good'),
        'expires_round' => (int) ($game_state['round'] ?? 0) + 1,
      ];
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $participant_data['smite_evil'] = $character_state['smite_evil'];
      $this->encounterStore->updateParticipant(
        (int) $participant['id'],
        ['entity_ref' => json_encode(
          $participant_data,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )]
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => ['smite_evil' => $character_state['smite_evil']],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'athletics_throw') {
      if (!is_array($participant) || !is_array($encounter) || $target_id === '') {
        throw new \RuntimeException('Whirling Throw requires actor, target, and encounter state.');
      }
      $target_participant = $this->findEncounterParticipantByEntityId(
        $encounter,
        $target_id
      );
      if (!is_array($target_participant)) {
        throw new \RuntimeException('Whirling Throw target is unavailable.');
      }
      $roll = $this->numberGenerationService->rollPathfinderDie(20);
      $degree = $this->combatCalculator->calculateDegreeOfSuccess(
        $roll + (int) ($params['athletics_bonus'] ?? 0),
        (int) ($params['fortitude_dc'] ?? 15),
        $roll
      );
      $strength = (int) (
        $character_state['abilities']['strength']
        ?? $character_state['abilities']['str']
        ?? 10
      );
      $strength_modifier = (int) floor(($strength - 10) / 2);
      $distance_ft = in_array($degree, ['success', 'critical_success'], TRUE)
        ? 10 + max(0, $strength_modifier) * 5
        : 0;
      $distance_ft = min(
        $distance_ft,
        (int) ($params['distance_feet'] ?? $distance_ft)
      );
      $damage = max(0, $strength_modifier)
        + (in_array($degree, ['success', 'critical_success'], TRUE)
          ? (int) floor($distance_ft / 10)
            * $this->numberGenerationService->rollPathfinderDie(6)
          : 0);
      $throw_mutations = [];
      if ($damage > 0) {
        $throw_mutations[] = [
          'kind' => 'damage',
          'delivery' => 'effect',
          'components' => [[
            'amount' => $damage,
            'damage_type' => 'bludgeoning',
          ]],
          'source' => ['action_id' => 'whirling-throw'],
        ];
      }
      if ($degree === 'critical_success') {
        $throw_mutations[] = [
          'kind' => 'condition_apply',
          'condition' => 'prone',
          'value' => 0,
          'duration' => ['type' => 'encounter', 'remaining' => NULL],
          'source' => ['action_id' => 'whirling-throw'],
        ];
      }
      $damage_result = NULL;
      if ($throw_mutations !== []) {
        $throw_application = $this->encounterActionExecutor
          ->applyParticipantMutationBatch(
            $encounter_id,
            (string) $actor_id,
            [[
              'target' => $target_id,
              'mutations' => $throw_mutations,
            ]],
            'whirling-throw'
          );
        $damage_result = $throw_application['target_results'][0]['mutations'][0]
          ?? NULL;
      }
      $movement = NULL;
      if ($distance_ft > 0 && is_array($params['to_hex'] ?? NULL)) {
        $movement = $this->processStride(
          $encounter_id,
          $target_id,
          [
            'to_hex' => $params['to_hex'],
            'is_forced' => TRUE,
            'distance_ft' => $distance_ft,
            'action_cost' => 0,
          ],
          $game_state,
          $dungeon_data,
          $campaign_id
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'degree' => $degree,
          'distance_ft' => $distance_ft,
          'damage' => $damage,
          'damage_result' => $damage_result,
          'movement' => $movement,
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'save_damage') {
      if (!is_array($character_state)
        || !$this->rageRuntime->isActive($character_state)) {
        throw new \RuntimeException(sprintf(
          '%s requires active Rage.',
          (string) ($shared_feat_action['name'] ?? $feat_id_normalized)
        ));
      }
      if ($target_id === '') {
        throw new \RuntimeException(sprintf(
          '%s requires a target.',
          (string) ($shared_feat_action['name'] ?? $feat_id_normalized)
        ));
      }
      $required_target_condition = strtolower((string) (
        $shared_feat_action['requirements']['target_condition'] ?? ''
      ));
      if ($required_target_condition !== '') {
        $target_participant = $encounter
          ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
          : NULL;
        if (!is_array($target_participant)) {
          throw new \RuntimeException('Save/damage feat target is unavailable.');
        }
        $active_conditions = $this->conditionManager->getActiveConditions(
          (int) $target_participant['id'],
          $encounter_id
        );
        $has_required_condition = FALSE;
        foreach ($active_conditions as $condition) {
          if (strtolower((string) ($condition['condition_type'] ?? '')) === $required_target_condition) {
            $has_required_condition = TRUE;
            break;
          }
        }
        if (!$has_required_condition) {
          throw new \RuntimeException(sprintf(
            '%s requires a %s target.',
            (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
            $required_target_condition
          ));
        }
      }
      $strength = (int) (
        $character_state['abilities']['strength']
        ?? $character_state['abilities']['Strength']
        ?? 10
      );
      $strength_modifier = (int) floor(($strength - 10) / 2);
      $specialization = 0;
      $level = max(1, (int) (
        $character_state['basicInfo']['level']
        ?? $character_state['level']
        ?? 1
      ));
      if ($level >= 7) {
        $specialization = match (strtolower((string) (
          $character_state['class_proficiencies']['unarmed']
          ?? $character_state['class_proficiencies']['martial_weapons']
          ?? 'trained'
        ))) {
          'expert' => 2,
          'master' => 3,
          'legendary' => 4,
          default => 0,
        };
      }
      $damage = max(0, $strength_modifier + $specialization
        + $this->rageRuntime->resolveDamageBonus($character_state));
      $result = $this->encounterActionExecutor->processTargetedSaveFeat(
        $encounter_id,
        (string) $actor_id,
        $target_id,
        $params + [
          'feat_id' => $feat_id_normalized,
          'feat_name' => (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
          'resolved_damage_formula' => (string) $damage,
          'damage_type' => (string) ($shared_feat_action['damage_type'] ?? 'bludgeoning'),
          'save_type' => (string) ($shared_feat_action['save'] ?? 'basic_fortitude'),
          'action_cost' => $action_cost,
          'character_level' => $level,
          'class_dc' => (int) ($character_state['class_dc'] ?? 10),
        ],
        $game_state
      );
      $collateral_target_id = trim((string) (
        $params['secondary_target_id']
        ?? $params['collateral_target_id']
        ?? ''
      ));
      $collateral = NULL;
      if (($shared_feat_action['secondary_target'] ?? '') !== '') {
        if ($collateral_target_id === '') {
          throw new \RuntimeException('Collateral Thrash requires an adjacent foe target.');
        }
        $collateral_participant = $encounter
          ? $this->findEncounterParticipantByEntityId($encounter, $collateral_target_id)
          : NULL;
        $actor_h3 = is_array($participant) ? strtolower(trim((string) ($participant['position_h3'] ?? ''))) : '';
        $target_h3 = is_array($collateral_participant) ? strtolower(trim((string) ($collateral_participant['position_h3'] ?? ''))) : '';
        $actor_positioned = $actor_h3 !== '';
        $target_positioned = $target_h3 !== '';
        if ($actor_positioned && $target_positioned) {
          $distance = H3SpatialHelper::h3GridDistance($actor_h3, $target_h3);
          if ($distance > 1) {
            throw new \RuntimeException('Collateral Thrash secondary target must be adjacent.');
          }
        }
        $collateral = $this->encounterActionExecutor->processTargetedSaveFeat(
          $encounter_id,
          (string) $actor_id,
          $collateral_target_id,
          $params + [
            'feat_id' => 'collateral-thrash',
            'feat_name' => 'Collateral Thrash',
            'resolved_damage_formula' => (string) $damage,
            'damage_type' => (string) ($shared_feat_action['damage_type'] ?? 'bludgeoning'),
            'save_type' => (string) (
              $shared_feat_action['secondary_save'] ?? 'basic_reflex'
            ),
            'action_cost' => 0,
            'character_level' => $level,
            'class_dc' => (int) ($character_state['class_dc'] ?? 10),
          ],
          $game_state
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      if (is_array($collateral)) {
        $result['collateral_result'] = $collateral;
      }
      return ['result' => $result, 'mutations' => array_merge(
        (array) ($result['mutations'] ?? []),
        is_array($collateral) ? (array) ($collateral['mutations'] ?? []) : []
      ), 'events' => []];
    }
    if (($shared_feat_action['activity'] ?? '') === 'area_attack') {
      if (($shared_feat_action['usage_limit'] ?? '') === 'once_per_ten_minutes') {
        $now = time();
        $last_used = (int) (
          $character_state['feat_usage'][$feat_id_normalized]['last_used_at'] ?? 0
        );
        if ($last_used > 0 && $now < $last_used + 600) {
          throw new \RuntimeException('Quaking Stomp has already been used in the last 10 minutes.');
        }
        $character_state['feat_usage'][$feat_id_normalized] = [
          'last_used_at' => $now,
        ];
      }
      $area_options = (array) ($shared_feat_action['area_options'] ?? []);
      $selected_shape = strtolower((string) ($params['area_shape'] ?? $params['shape'] ?? ''));
      $selected_template = NULL;
      foreach ($area_options as $option) {
        if (is_array($option)
          && strtolower((string) ($option['shape'] ?? '')) === $selected_shape) {
          $selected_template = $option;
          break;
        }
      }
      if (!is_array($selected_template) && count($area_options) === 1 && $selected_shape === '') {
        $candidate = reset($area_options);
        $selected_template = is_array($candidate) ? $candidate : NULL;
      }
      if (!is_array($selected_template)) {
        throw new \RuntimeException('Area feat requires a configured area_shape choice.');
      }
      $required_instinct = strtolower((string) (
        $shared_feat_action['requirements']['instinct'] ?? ''
      ));
      $required_rage = !empty(
        $shared_feat_action['requirements']['active_rage']
      );
      if (!is_array($character_state)
        || ($required_rage && !$this->rageRuntime->isActive($character_state))) {
        throw new \RuntimeException('Area feat requires active canonical character state.');
      }
      $required_stance = strtolower((string) (
        $shared_feat_action['requirements']['active_stance'] ?? ''
      ));
      if ($required_stance !== '') {
        $active_stances = array_map(
          static fn($stance): string => strtolower((string) (
            is_array($stance) ? ($stance['stance_id'] ?? '') : $stance
          )),
          (array) ($character_state['stance_state']['active_stances'] ?? [])
        );
        if (!in_array($required_stance, $active_stances, TRUE)) {
          throw new \RuntimeException(sprintf(
            '%s requires the %s stance.',
            (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
            $required_stance
          ));
        }
      }
      if ($required_instinct !== ''
        && strtolower((string) ($character_state['rage_state']['instinct'] ?? '')) !== $required_instinct) {
        throw new \RuntimeException(sprintf(
          '%s requires %s instinct.',
          (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
          $required_instinct
        ));
      }
      $damage_formula = (string) ($shared_feat_action['damage_formula'] ?? '');
      if ($damage_formula === 'strength_modifier') {
        $strength = (int) (
          $character_state['abilities']['strength']
          ?? $character_state['abilities']['str']
          ?? 10
        );
        $damage_formula = (string) max(0, (int) floor(($strength - 10) / 2));
      }
      $damage_type = (string) (
        $shared_feat_action['damage_type']
        ?? $character_state['rage_state']['dragon_damage_type']
        ?? 'bludgeoning'
      );
      $result = $this->encounterActionExecutor->processAreaFeat(
        $encounter_id,
        (string) $actor_id,
        $params + [
          'feat_id' => $feat_id_normalized,
          'feat_name' => (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
          'area_template' => $selected_template + [
            'direction' => (string) ($params['direction'] ?? ''),
            'target_filter' => (string) ($shared_feat_action['target_filter'] ?? 'enemies'),
          ],
          'damage_formula' => $damage_formula,
          'damage_type' => $damage_type,
          'save_type' => (string) ($shared_feat_action['save'] ?? 'basic_reflex'),
          'conditions_caused' => (array) ($shared_feat_action['conditions_caused'] ?? []),
          'mutations' => (array) ($shared_feat_action['mutations'] ?? []),
          'outcomes' => (array) ($shared_feat_action['outcomes'] ?? []),
          'action_cost' => $action_cost,
          'character_level' => (int) ($character_state['basicInfo']['level'] ?? $character_state['level'] ?? 1),
          'class_dc' => (int) ($character_state['class_dc'] ?? 10),
        ],
        $game_state,
        $dungeon_data
      );
      if (!empty($result['awaiting_target_selection'])) {
        return [
          'result' => $result,
          'mutations' => [],
          'events' => [],
        ];
      }
      if (($shared_feat_action['usage_limit'] ?? '') === 'once_per_ten_minutes') {
        $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return ['result' => $result, 'mutations' => $result['mutations'] ?? [], 'events' => []];
    }
    if (in_array(($shared_feat_action['activity'] ?? ''), ['shove', 'grapple'], TRUE)) {
      $last_successful_strike = !empty($params['last_action_successful_strike'])
        || ((int) ($game_state['turn']['attacks_this_turn'] ?? 0) > 0
          && !empty($game_state['turn']['last_strike_successful']));
      if (!empty($shared_feat_action['requires_successful_strike_immediately_before'])
        && !$last_successful_strike) {
        throw new \RuntimeException(sprintf(
          '%s requires an immediately preceding successful Strike.',
          (string) ($shared_feat_action['name'] ?? $feat_id_normalized)
        ));
      }
      $maneuver = ($shared_feat_action['activity'] ?? '') === 'shove'
        ? $this->routeShoveIntentExecution(
            $encounter_id,
            (string) $actor_id,
            $target_id,
            $params + $shared_feat_action,
            $game_state,
            $dungeon_data,
            $campaign_id
          )
        : $this->routeGrappleIntentExecution(
            $encounter_id,
            (string) $actor_id,
            $target_id,
            $params + $shared_feat_action,
            $game_state
          );
      return $maneuver;
    }
    if (($shared_feat_action['activity'] ?? '') === 'compound_movement') {
      $steps = array_values((array) ($params['movement_steps'] ?? []));
      if (count($steps) !== (int) ($shared_feat_action['movement_count'] ?? 2)) {
        throw new \RuntimeException(sprintf(
          '%s requires exactly %d movement steps.',
          (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
          (int) ($shared_feat_action['movement_count'] ?? 2)
        ));
      }
      $used = [];
      $results = [];
      foreach ($steps as $step) {
        $type = strtolower((string) ($step['movement_type'] ?? $step['type'] ?? ''));
        if (!in_array(
          $type,
          array_map('strtolower', (array) (
            $shared_feat_action['allowed_movement'] ?? []
          )),
          TRUE
        ) || in_array($type, $used, TRUE)) {
          throw new \RuntimeException('Winding Flow movement choices must be valid and distinct.');
        }
        $used[] = $type;
        if ($type === 'stand') {
          $results[] = ['stand' => TRUE, 'action_cost' => 0];
          continue;
        }
        $results[] = $this->processStride(
          $encounter_id,
          (string) $actor_id,
          (array) $step + ['action_cost' => 0],
          $game_state,
          $dungeon_data,
          $campaign_id
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'compound_movement' => TRUE,
          'movement_results' => $results,
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'command_companion') {
      $command = $this->routeCommandAnimalIntentExecution(
        (string) $actor_id,
        $target_id,
        $params + [
          'is_trained_companion' => TRUE,
          'companion_bonus_actions' => (int) (
            $shared_feat_action['companion_bonus_actions'] ?? 0
          ),
        ],
        $game_state,
        $campaign_id
      );
      $command['result']['companion_bonus_actions'] = (int) (
        $shared_feat_action['companion_bonus_actions'] ?? 0
      );
      return $command;
    }
    if (($shared_feat_action['activity'] ?? '') === 'draw_and_strike') {
      $strike = $this->processStrike(
        $encounter_id,
        (string) $actor_id,
        $target_id,
        $params + [
          'feat_id' => $feat_id_normalized,
          'weapon_drawn' => TRUE,
        ],
        $game_state,
        $dungeon_data,
        $campaign_id
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => $strike,
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'poison_weapon') {
      if (!is_array($character_state)) {
        throw new \RuntimeException('Poison Weapon requires canonical Rogue state.');
      }
      $poison = strtolower(trim((string) (
        $params['poison_id']
        ?? $params['selected_poison']
        ?? 'simple-poison'
      )));
      $character_state['poisoned_weapon'] = [
        'poison_id' => $poison,
        'damage_formula' => !empty(
          $character_state['features']['featEffects']['feat_overrides']['improved-poison-weapon']
        ) ? '2d4' : '1d4',
        'next_hit_only' => TRUE,
        'preserve_on_critical_failure' => !empty(
          $character_state['features']['featEffects']['feat_overrides']['improved-poison-weapon']
        ),
      ];
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => ['poisoned_weapon' => $character_state['poisoned_weapon']],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'sneak_attack_persistent_damage') {
      if (!is_array($participant)) {
        throw new \RuntimeException('Twist the Knife requires an encounter participant.');
      }
      $target_participant = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
        : NULL;
      if (!is_array($target_participant)) {
        throw new \RuntimeException('Twist the Knife target is unavailable.');
      }
      $dice = (int) (
        $params['sneak_attack_dice_count']
        ?? $character_state['rogue_state']['last_sneak_attack_dice']
        ?? 0
      );
      if ($dice <= 0) {
        throw new \RuntimeException('Twist the Knife requires a preceding Sneak Attack.');
      }
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        $encounter_id,
        (string) $actor_id,
        [[
          'target' => $target_id,
          'mutations' => [[
            'kind' => 'persistent_damage',
            'condition' => 'persistent_damage_bleed',
            'damage_type' => 'bleed',
            'amount' => $dice,
            'duration' => 'persistent',
            'source' => ['action_id' => 'twist-the-knife'],
          ]],
        ]],
        'twist-the-knife'
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => ['persistent_bleed' => $dice],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'mark_flat_footed') {
      $target_participant = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
        : NULL;
      if (!is_array($target_participant)) {
        throw new \RuntimeException('Instant Opening target is unavailable.');
      }
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        $encounter_id,
        (string) $actor_id,
        [[
          'target' => $target_id,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => 'flat_footed',
            'value' => 0,
            'duration' => ['type' => 'rounds', 'remaining' => 1],
            'source' => [
              'action_id' => $feat_id_normalized . ':' . (string) $actor_id,
            ],
          ]],
        ]],
        $feat_id_normalized
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => ['target_id' => $target_id, 'flat_footed' => TRUE],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'create_decoy') {
      if (!is_array($character_state)) {
        throw new \RuntimeException('Perfect Distraction requires canonical state.');
      }
      $character_state['rogue_state']['decoy'] = [
        'active' => TRUE,
        'created_round' => (int) ($game_state['round'] ?? 0),
        'duration' => 'until_concentration_ends',
      ];
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => ['decoy' => $character_state['rogue_state']['decoy']],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'move_and_reload') {
      if (is_array($character_state)) {
        $runtime = new GunslingerRuntimeService();
        $character_state = $runtime->reload(
          $character_state,
          (array) ($params['weapon'] ?? []),
          (int) ($game_state['round'] ?? 0),
          !empty($params['has_free_hand']) || !array_key_exists('has_free_hand', $params)
        );
        $this->persistCanonicalCharacterState(
          $actor_entity,
          $campaign_id,
          $character_state
        );
      }
      $movement = $this->processStride(
        $encounter_id,
        (string) $actor_id,
        $params + ['action_cost' => 0],
        $game_state,
        $dungeon_data,
        $campaign_id
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'movement' => $movement,
          'reloaded' => TRUE,
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'reload') {
      if (!is_array($character_state)) {
        throw new \RuntimeException('Reload requires canonical Gunslinger state.');
      }
      $runtime = new GunslingerRuntimeService();
      $character_state = $runtime->reload(
        $character_state,
        (array) ($params['weapon'] ?? []),
        (int) ($game_state['round'] ?? 0),
        !empty($params['has_free_hand']) || !array_key_exists('has_free_hand', $params)
      );
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => ['gunslinger_state' => $character_state['gunslinger_state']],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'attack_vs_lock_dc') {
      if (!is_array($character_state)) {
        throw new \RuntimeException('Blast Lock requires canonical Gunslinger state.');
      }
      $runtime = new GunslingerRuntimeService();
      $fire = $runtime->fire(
        $character_state,
        (array) ($params['weapon'] ?? [])
      );
      $character_state = $fire['character_data'];
      $roll = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $roll + (int) ($params['attack_bonus'] ?? 0);
      $dc = (int) ($params['lock_dc'] ?? 15);
      $degree = $this->combatCalculator->calculateDegreeOfSuccess(
        $total,
        $dc,
        $roll
      );
      $successes = match ($degree) {
        'critical_success' => 2,
        'success' => 1,
        default => 0,
      };
      $future_penalty = match ($degree) {
        'failure' => 2,
        'critical_failure' => 4,
        default => 0,
      };
      $this->persistCanonicalCharacterState(
        $actor_entity,
        $campaign_id,
        $character_state
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'roll' => $roll,
          'total' => $total,
          'dc' => $dc,
          'degree' => $degree,
          'lock_successes' => $successes,
          'future_attempt_penalty' => $future_penalty,
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'reaction_press_followup') {
      $press_action_id = strtolower(trim((string) (
        $params['press_action_id'] ?? $params['press_feat_id'] ?? ''
      )));
      if ($press_action_id === ''
        || ($game_state['turn']['actions_remaining'] ?? 0) > 0
        || empty($game_state['turn']['reaction_available'])) {
        throw new \RuntimeException('Desperate Finisher requires a final completed action, reaction, and selected Press feat.');
      }
      $game_state['turn']['reaction_available'] = FALSE;
      $press_params = $params;
      $press_params['feat_id'] = $press_action_id;
      $press_params['skip_action_cost'] = TRUE;
      $press_params['defer_action_cost'] = TRUE;
      return $this->routeFeatIntentExecution(
        $actor_id,
        $press_params,
        $game_state,
        $dungeon_data,
        $campaign_id
      );
    }
    if (($shared_feat_action['activity'] ?? '') === 'enter_rage') {
      if (!is_array($character_state) || !is_array($participant)) {
        throw new \RuntimeException('Rage requires canonical character state and an encounter participant.');
      }
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $character_state = $this->rageRuntime->enterRage($character_state, [
        'class' => (string) ($character_state['basicInfo']['class'] ?? $character_state['class'] ?? ''),
        'instinct' => (string) (
          $character_state['subclass']
          ?? $character_state['basicInfo']['subclass']
          ?? $character_state['instinct']
          ?? ''
        ),
        'level' => (int) ($character_state['basicInfo']['level'] ?? $character_state['level'] ?? 1),
        'temporary_hp' => (int) ($participant['temp_hp'] ?? 0),
        'round' => (int) ($game_state['round'] ?? 0),
        'source_id' => 'rage',
        'quick_rage' => $this->characterHasClassFeature($character_state, 'quick-rage'),
        'apex_of_fury' => !empty(
          $character_state['features']['featEffects']['feat_overrides']['apex-of-fury']['removes_rage_cooldown']
        ),
        'second_wind' => !empty(
          $character_state['features']['featEffects']['feat_overrides']['second-wind']
        ),
      ]);
      $character_state['encounter_round'] = (int) ($game_state['round'] ?? 0);
      $temp_hp_result = $this->hpManager->applyTemporaryHP(
        (int) $participant['id'],
        (int) ($character_state['rage_state']['temp_hp_granted'] ?? 0),
        'barbarian-rage',
        $encounter_id
      );
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      $participant_data['rage_state'] = $character_state['rage_state'];
      $this->encounterStore->updateParticipant(
        (int) $participant['id'],
        ['entity_ref' => json_encode($participant_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
      );
      if ($actor_index !== NULL) {
        $dungeon_data['entities'][$actor_index]['state']['rage_state'] = $character_state['rage_state'];
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'rage_entered' => TRUE,
          'rage_state' => $character_state['rage_state'],
          'temporary_hp' => $temp_hp_result,
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'allow_concentrate_action_while_raging') {
      if (!is_array($character_state)) {
        throw new \RuntimeException('Moment of Clarity requires canonical character state.');
      }
      $character_state['encounter_round'] = (int) ($game_state['round'] ?? 0);
      $character_state = $this->rageRuntime->permitConcentrateUntilTurnEnd(
        $character_state,
        (int) ($game_state['round'] ?? 0)
      );
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'concentrate_permitted_while_raging' => TRUE,
          'rage_state' => $character_state['rage_state'],
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'gain_temporary_hp') {
      if (!is_array($character_state)
        || !is_array($participant)
        || !$this->rageRuntime->isActive($character_state)) {
        throw new \RuntimeException('Renewed Vigor requires active Rage and canonical actor state.');
      }
      $level = max(1, (int) (
        $character_state['basicInfo']['level']
        ?? $character_state['level']
        ?? 1
      ));
      $constitution = (int) (
        $character_state['abilities']['constitution']
        ?? 10
      );
      $temporary_hp = max(0, (int) floor($level / 2) + (int) floor(($constitution - 10) / 2));
      $character_state['rage_state']['temp_hp_floor'] = max(
        (int) ($character_state['rage_state']['temp_hp_before'] ?? 0),
        $temporary_hp
      );
      $result = $this->hpManager->replaceTemporaryHP(
        (int) $participant['id'],
        $temporary_hp,
        'renewed-vigor',
        $encounter_id
      );
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'temporary_hp' => $result,
          'rage_state' => $character_state['rage_state'],
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'rage_size_change') {
      if (!is_array($character_state) || !$this->rageRuntime->isActive($character_state)) {
        throw new \RuntimeException('Rage size change requires active Rage.');
      }
      if (strtolower((string) ($shared_feat_action['requirements']['instinct'] ?? ''))
        !== strtolower((string) ($character_state['rage_state']['instinct'] ?? ''))) {
        throw new \RuntimeException('Giant\'s Stature requires Giant Instinct Rage.');
      }
      $character_state = $this->rageRuntime->applySizeOverride(
        $character_state,
        (string) (
          $shared_feat_action['size_override']
          ?? $shared_feat_action['size']
          ?? ''
        ),
        (int) ($shared_feat_action['clumsy_value'] ?? 0)
      );
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $participant_data['rage_state'] = $character_state['rage_state'];
      $participant_data['size'] = $character_state['rage_state']['size_override'];
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      if (is_array($participant)) {
        $this->encounterStore->updateParticipant(
          (int) $participant['id'],
          ['entity_ref' => json_encode($participant_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'rage_state' => $character_state['rage_state'],
          'size' => $character_state['rage_state']['size_override'],
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'rage_movement_mode') {
      if (!is_array($character_state) || !$this->rageRuntime->isActive($character_state)) {
        throw new \RuntimeException('Rage movement mode requires active Rage.');
      }
      if (strtolower((string) ($shared_feat_action['requirements']['instinct'] ?? ''))
        !== strtolower((string) ($character_state['rage_state']['instinct'] ?? ''))) {
        throw new \RuntimeException('Dragon\'s Rage Wings requires Dragon Instinct Rage.');
      }
      $character_state = $this->rageRuntime->applyMovementMode(
        $character_state,
        (string) ($shared_feat_action['movement_mode'] ?? ''),
        (string) ($shared_feat_action['movement_speed_source'] ?? 'land')
      );
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $participant_data['rage_state'] = $character_state['rage_state'];
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      if (is_array($participant)) {
        $this->encounterStore->updateParticipant(
          (int) $participant['id'],
          ['entity_ref' => json_encode($participant_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'rage_state' => $character_state['rage_state'],
          'movement_mode' => (string) ($shared_feat_action['movement_mode'] ?? ''),
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'raging_challenge_stance') {
      if (!is_array($character_state)) {
        throw new \RuntimeException('Come and Get Me requires canonical character state.');
      }
      $character_state = $this->rageRuntime->activateChallengeStance(
        $character_state,
        $shared_feat_action,
        (int) ($game_state['round'] ?? 0)
      );
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $participant_data['rage_state'] = $character_state['rage_state'];
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      if (is_array($participant)) {
        $this->encounterStore->updateParticipant(
          (int) $participant['id'],
          ['entity_ref' => json_encode($participant_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => ['rage_state' => $character_state['rage_state']],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'rage_battle_form') {
      if (!is_array($character_state)) {
        throw new \RuntimeException('Rage battle form requires canonical character state.');
      }
      $required_feat = strtolower(trim((string) (
        $shared_feat_action['requirements']['feat'] ?? ''
      )));
      if ($required_feat !== '' && !in_array($required_feat, $owned_feat_ids, TRUE)) {
        throw new \RuntimeException(sprintf(
          '%s requires %s.',
          (string) ($shared_feat_action['name'] ?? $feat_id_normalized),
          $required_feat
        ));
      }
      $character_state = $this->rageRuntime->applyBattleForm(
        $character_state,
        $shared_feat_action
      );
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $participant_data['rage_state'] = $character_state['rage_state'];
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      if (is_array($participant)) {
        $this->encounterStore->updateParticipant(
          (int) $participant['id'],
          ['entity_ref' => json_encode($participant_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'battle_form' => $character_state['rage_state']['battle_form'],
          'rage_state' => $character_state['rage_state'],
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'rage_spirit_interference') {
      if (!is_array($character_state) || !$this->rageRuntime->isActive($character_state)) {
        throw new \RuntimeException("Spirits' Interference requires active Rage.");
      }
      if (strtolower((string) ($character_state['rage_state']['instinct'] ?? '')) !== 'spirit') {
        throw new \RuntimeException("Spirits' Interference requires Spirit Instinct.");
      }
      $character_state['rage_state']['spirits_interference'] = TRUE;
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $participant_data['rage_state'] = $character_state['rage_state'];
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      if (is_array($participant)) {
        $this->encounterStore->updateParticipant(
          (int) $participant['id'],
          ['entity_ref' => json_encode($participant_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'spirits_interference' => TRUE,
          'rage_state' => $character_state['rage_state'],
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'share_rage') {
      if (!is_array($character_state) || $target_id === '') {
        throw new \RuntimeException('Share Rage requires canonical owner state and an ally target.');
      }
      $target_index = $this->findDungeonEntityIndexByInstanceId($dungeon_data, $target_id);
      $target_entity = $target_index !== NULL
        ? ($dungeon_data['entities'][$target_index] ?? NULL)
        : NULL;
      $target_state = is_array($target_entity)
        ? $this->loadCanonicalCharacterState($target_entity, $campaign_id)
        : NULL;
      $target_participant = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
        : NULL;
      if (!is_array($target_state) || !is_array($target_entity) || !is_array($target_participant)) {
        throw new \RuntimeException('Share Rage ally is unavailable in canonical encounter state.');
      }
      $owner_team = (string) ($participant['team'] ?? '');
      $target_team = (string) ($target_participant['team'] ?? '');
      if ($owner_team !== '' && $target_team !== '' && strtolower($owner_team) !== strtolower($target_team)) {
        throw new \RuntimeException('Share Rage requires a willing ally.');
      }
      $participant_h3 = strtolower(trim((string) ($participant['position_h3'] ?? '')));
      $target_h3 = strtolower(trim((string) ($target_participant['position_h3'] ?? '')));
      if ($participant_h3 !== '' && $target_h3 !== '') {
        $distance = H3SpatialHelper::h3GridDistance($participant_h3, $target_h3);
        if ($distance > (int) floor((int) ($shared_feat_action['range_feet'] ?? 30) / 5)) {
          throw new \RuntimeException('Share Rage target is outside the 30-foot range.');
        }
      }
      $shared = $this->rageRuntime->shareRage(
        $character_state,
        $target_state,
        $shared_feat_action + ['owner_id' => (string) $actor_id]
      );
      $character_state = $shared['owner'];
      $target_state = $shared['ally'];
      $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
      $this->persistCanonicalCharacterState($target_entity, $campaign_id, $target_state);
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $participant_data['rage_state'] = $character_state['rage_state'];
      $this->encounterStore->updateParticipant(
        (int) $participant['id'],
        ['entity_ref' => json_encode($participant_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
      );
      $target_data = json_decode((string) ($target_participant['entity_ref'] ?? '{}'), TRUE);
      $target_data = is_array($target_data) ? $target_data : [];
      $target_data['shared_rage_state'] = $target_state['shared_rage_state'];
      $this->encounterStore->updateParticipant(
        (int) $target_participant['id'],
        ['entity_ref' => json_encode($target_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
      );
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'shared_rage' => $target_state['shared_rage_state'],
          'rage_state' => $character_state['rage_state'],
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'condition_recovery') {
      if (!is_array($participant)) {
        throw new \RuntimeException('Condition recovery requires an encounter participant.');
      }
      $requested = strtolower(trim((string) ($params['condition'] ?? '')));
      $allowed = array_map(
        'strtolower',
        (array) ($shared_feat_action['recover_condition_options'] ?? [])
      );
      if (!in_array($requested, $allowed, TRUE)) {
        throw new \RuntimeException('Condition recovery requires an allowed active condition.');
      }
      $active = $this->conditionManager->getActiveConditions(
        (int) $participant['id'],
        $encounter_id
      );
      $removed = FALSE;
      foreach ($active as $condition) {
        if (strtolower((string) ($condition['condition_type'] ?? '')) !== $requested) {
          continue;
        }
        if ($requested === 'slowed') {
          $this->conditionManager->decrementCondition(
            (int) $participant['id'],
            'slowed',
            $encounter_id,
            1
          );
        }
        else {
          $this->conditionManager->removeCondition(
            (int) $participant['id'],
            (int) ($condition['id'] ?? 0),
            $encounter_id
          );
        }
        $removed = TRUE;
        break;
      }
      if (!$removed) {
        throw new \RuntimeException("{$requested} is not active.");
      }
      return [
        'result' => ['condition_recovered' => $requested],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'rage_condition_recovery') {
      if (!is_array($participant)) {
        throw new \RuntimeException('Shake It Off requires an encounter participant.');
      }
      $condition = strtolower(trim((string) ($params['condition'] ?? '')));
      $allowed = array_map('strtolower', (array) ($shared_feat_action['condition_options'] ?? []));
      if (!in_array($condition, $allowed, TRUE)) {
        throw new \RuntimeException('Shake It Off requires a valid frightened or sickened condition.');
      }
      $active = $this->conditionManager->getActiveConditions(
        (int) $participant['id'],
        $encounter_id
      );
      $row = NULL;
      foreach ($active as $candidate) {
        if (($candidate['condition_type'] ?? '') === $condition) {
          $row = $candidate;
          break;
        }
      }
      if (!is_array($row)) {
        throw new \RuntimeException("Shake It Off target condition '{$condition}' is not active.");
      }
      $degree = NULL;
      if ($condition === 'sickened') {
        $roll = $this->numberGenerationService->rollPathfinderDie(20);
        $total = $roll + (int) ($params['fortitude_bonus'] ?? 0);
        $degree = $this->combatCalculator->calculateDegreeOfSuccess(
          $total,
          (int) ($params['save_dc'] ?? 15),
          $roll
        );
        if ($degree === 'critical_success') {
          $this->conditionManager->removeCondition(
            (int) $participant['id'],
            (int) $row['id'],
            $encounter_id
          );
        }
        elseif ($degree === 'success') {
          $this->conditionManager->decrementCondition(
            (int) $participant['id'],
            $condition,
            $encounter_id,
            1
          );
        }
      }
      else {
        $this->conditionManager->decrementCondition(
          (int) $participant['id'],
          $condition,
          $encounter_id,
          (int) ($shared_feat_action['frightened_reduction'] ?? 1)
        );
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
      );
      return [
        'result' => [
          'condition' => $condition,
          'degree' => $degree,
          'recovered' => $condition === 'frightened' || in_array($degree, ['success', 'critical_success'], TRUE),
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'condition_control') {
      $condition_id = (int) ($params['condition_row_id'] ?? 0);
      if ($condition_id <= 0 || !is_array($participant) || (int) ($participant['id'] ?? 0) <= 0) {
        throw new \RuntimeException('Determination requires an owned encounter condition row ID.');
      }
      $removed = $this->conditionManager->removeCondition(
        (int) $participant['id'],
        $condition_id,
        (int) ($params['encounter_id'] ?? 0)
      );
      if (!$removed) {
        throw new \RuntimeException('Determination condition row was not active for this participant.');
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => [
          'feat_id' => $feat_id_normalized,
          'condition_row_id' => $condition_id,
          'removed' => TRUE,
        ],
        'events' => [],
      ];
    }
    if (($shared_feat_action['activity'] ?? '') === 'stride') {
      $stride_result = $this->processStride(
        (int) ($params['encounter_id'] ?? 0),
        (string) $actor_id,
        $params + [
          'action_cost' => 0,
          'speed_multiplier' => (int) ($shared_feat_action['speed_multiplier'] ?? 0) ?: NULL,
          'suppress_movement_reactions' => !empty($shared_feat_action['suppresses_movement_reactions']),
          'maximum_distance' => $shared_feat_action['stride_distance'] ?? NULL,
        ],
        $game_state,
        $dungeon_data,
        $campaign_id
      );
      if (!empty($stride_result['error'])) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => $stride_result,
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost
      );
      return [
        'result' => $stride_result + [
          'feat_id' => $feat_id_normalized,
          'feat_name' => $feat_name,
        ],
        'events' => [],
      ];
    }
    $this->applySharedActiveDefenseEffect(
      $shared_feat_action,
      $participant,
      $params,
      $game_state
    );
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost);
    if (in_array('flourish', $action_traits, TRUE)) {
      if (!is_array($participant) || (int) ($participant['id'] ?? 0) <= 0) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => ['error' => 'Flourish state requires an encounter participant.'],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      $participant_data = is_array($participant_data) ? $participant_data : [];
      $participant_data['flourish_used_this_turn'] = TRUE;
      $this->encounterStore->updateParticipant(
        (int) $participant['id'],
        ['entity_ref' => json_encode($participant_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
      );
    }

    $actor_name = $this->resolveEntityName($actor_id, $game_state, $dungeon_data);
    $result = [
      'summary' => sprintf('%s uses %s.', $actor_name, $feat_name),
      'feat_name' => $feat_name,
      'feat_id' => $feat_id,
    ];
    $stance_transition = $this->applyFeatStanceRuntimeTransition(
      $actor_id,
      $feat_id,
      $params,
      $campaign_id,
      $dungeon_data
    );
    if (is_array($stance_transition)) {
      $result['stance_transition'] = $stance_transition;
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'feat',
      (string) $actor_id,
      $feat_id !== NULL ? (string) $feat_id : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'feat_name' => $feat_name,
        'feat_id' => $feat_id,
        'action_cost' => $action_cost,
      ]
    );

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'events' => [
        GameEventLogger::buildEvent('feat', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'feat_name' => $feat_name,
          'feat_id' => $feat_id,
          'action_cost' => $action_cost,
          'round' => $game_state['round'] ?? NULL,
          'stance_transition' => $stance_transition,
        ]),
      ],
    ];
  }

  /**
   * Build a standard validation abort for a route feat intent.
   */
  protected function buildRouteFeatValidationAbort(string $message): array {
    return [
      'abort_response' => [
        'success' => FALSE,
        'result' => ['error' => $message],
        'mutations' => [],
        'events' => [],
        'phase_transition' => NULL,
        'narration' => NULL,
      ],
    ];
  }

  /**
   * Reject a class feat intent when the character has a different class.
   */
  protected function validateRouteFeatClass(
    array $character_state,
    string $expected_class,
    string $feat_label
  ): ?array {
    $class = strtolower(trim((string) (
      $character_state['basicInfo']['class']
      ?? $character_state['class']
      ?? ''
    )));
    if ($class === $expected_class) {
      return NULL;
    }
    return $this->buildRouteFeatValidationAbort(sprintf(
      '%s is only available to the %s class.',
      $feat_label,
      ucfirst($expected_class)
    ));
  }

  /**
   * Require a typed, manifested, non-dismissed eidolon before a summoner action.
   */
  protected function validateRouteFeatEidolon(
    array $character_state,
    string $feat_label
  ): ?array {
    if (SummonerRuntimeService::resolveEidolonType($character_state) === '') {
      return $this->buildRouteFeatValidationAbort(
        'Eidolon type is not set for this character.'
      );
    }
    $eidolon = $character_state['som_state']['eidolon'] ?? NULL;
    if (!is_array($eidolon)) {
      return $this->buildRouteFeatValidationAbort(sprintf(
        '%s requires a bound eidolon.',
        $feat_label
      ));
    }
    if (!empty($eidolon['dismissed'])) {
      return $this->buildRouteFeatValidationAbort(sprintf(
        'Eidolon is dismissed. Return the eidolon before using %s.',
        $feat_label
      ));
    }
    if (empty($eidolon['manifested'])) {
      return $this->buildRouteFeatValidationAbort(sprintf(
        'Eidolon is not manifested. Manifest the eidolon before using %s.',
        $feat_label
      ));
    }
    return NULL;
  }

  /**
   * Normalize an Act Together action argument to a descriptor array.
   */
  protected function normalizeRouteActTogetherAction(mixed $action): ?array {
    if (is_string($action)) {
      $action = trim($action);
      return $action === '' ? NULL : ['description' => $action];
    }
    if (is_array($action) && $action !== []) {
      return $action;
    }
    return NULL;
  }

  /**
   * Resolve the one canonical action spec for a shared class feat.
   */
  protected function resolveClassFeatAction(string $feat_id, array $character_state = []): array {
    $actions = ClassFeatEffects::EFFECTS[$feat_id]['actions'] ?? [];
    $selected_action = [];
    foreach (is_array($actions) ? $actions : [] as $action) {
      if (is_array($action)
        && strtolower((string) ($action['id'] ?? '')) === $feat_id) {
        $selected_action = $action;
        break;
      }
    }
    foreach ($this->resolveFeatOverridesFromState($character_state) as $override) {
      $modified = array_map(
        'strtolower',
        array_map('strval', (array) ($override['modifies'] ?? ''))
      );
      if (is_array($override) && in_array($feat_id, $modified, TRUE)) {
        $selected_action = array_replace_recursive($selected_action, $override);
      }
    }
    return $selected_action;
  }

  /**
   * Check a canonical class feature without inferring ownership from class ID.
   */
  protected function characterHasClassFeature(array $character_state, string $feature_id): bool {
    $feature_id = strtolower(trim($feature_id));
    foreach ((array) ($character_state['features']['classFeatures'] ?? []) as $feature) {
      $id = strtolower((string) (is_array($feature) ? ($feature['id'] ?? $feature['name'] ?? '') : $feature));
      if ($id === $feature_id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Persist a generic one-turn defense bonus from a feat action.
   */
  protected function applySharedActiveDefenseEffect(
    array $action,
    ?array $participant,
    array $params,
    array $game_state
  ): void {
    if (!is_array($participant)
      || (int) ($participant['id'] ?? 0) <= 0
      || strtolower((string) ($action['activity'] ?? '')) !== 'active_defense') {
      return;
    }
    $bonus = (int) ($action['defense_bonus'] ?? 0);
    if (!empty($params['has_parry_weapon'])
      && isset($action['parry_weapon_defense_bonus'])) {
      $bonus = (int) $action['parry_weapon_defense_bonus'];
    }
    if ($bonus <= 0) {
      return;
    }
    $entity_data = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
    $entity_data = is_array($entity_data) ? $entity_data : [];
    $entity_data['active_defense_bonuses'] = is_array(
      $entity_data['active_defense_bonuses'] ?? NULL
    ) ? array_values($entity_data['active_defense_bonuses']) : [];
    $entity_data['active_defense_bonuses'][] = [
      'source' => (string) ($action['id'] ?? 'active-defense'),
      'bonus' => $bonus,
      'bonus_type' => (string) ($action['defense_bonus_type'] ?? 'circumstance'),
      'created_round' => (int) ($game_state['round'] ?? 0),
      'expires' => (string) ($action['duration'] ?? 'until_start_of_next_turn'),
      'dexterity_cap' => $action['dexterity_cap'] ?? NULL,
    ];
    $this->encounterStore->updateParticipant(
      (int) $participant['id'],
      ['entity_ref' => json_encode($entity_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
    );
  }

  /**
   * Resolve canonical feat overrides from a normalized character state.
   */
  protected function resolveFeatOverridesFromState(array $character_state): array {
    $overrides = $character_state['features']['featEffects']['feat_overrides'] ?? [];
    return is_array($overrides) ? $overrides : [];
  }

  /**
   * Resolve canonical feat overrides from an encounter participant.
   */
  protected function resolveFeatOverridesFromParticipant(array $participant): array {
    $entity_ref = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
    if (!is_array($entity_ref)) {
      return [];
    }
    $overrides = $entity_ref['features']['featEffects']['feat_overrides'] ?? [];
    return is_array($overrides) ? $overrides : [];
  }

  /**
   * Apply generic condition outcomes projected by a shared strike feat.
   *
   * @return array<int, array<string, mixed>>
   */
  protected function applySharedStrikeFeatEffects(
    array $action,
    array $strike,
    string $actor_id,
    string $target_id,
    int $encounter_id,
    array &$game_state
  ): array {
    if ($action === []) {
      return [];
    }

    $degree = strtolower((string) ($strike['degree'] ?? ''));
    $condition_specs = [];
    if ($degree === 'critical_success') {
      $condition_specs = is_array($action['on_critical_success_conditions'] ?? NULL)
        ? $action['on_critical_success_conditions']
        : (is_array($action['on_success_conditions'] ?? NULL) ? $action['on_success_conditions'] : []);
    }
    elseif ($degree === 'success') {
      $condition_specs = is_array($action['on_success_conditions'] ?? NULL)
        ? $action['on_success_conditions']
        : [];
    }
    elseif ($degree === 'critical_failure') {
      $condition_specs = is_array($action['on_critical_failure_conditions'] ?? NULL)
        ? $action['on_critical_failure_conditions']
        : [];
    }
    elseif ($degree === 'failure') {
      $condition_specs = is_array($action['on_failure_conditions'] ?? NULL)
        ? $action['on_failure_conditions']
        : [];
    }
    $next_attack_bonus = 0;
    if ($degree === 'critical_success') {
      $next_attack_bonus = (int) (
        $action['on_critical_success_next_attack_bonus']
        ?? $action['on_success_next_attack_bonus']
        ?? 0
      );
    }
    elseif ($degree === 'success') {
      $next_attack_bonus = (int) ($action['on_success_next_attack_bonus'] ?? 0);
    }
    if ($condition_specs === [] && $next_attack_bonus === 0) {
      return [];
    }

    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    if (!$encounter) {
      throw new \RuntimeException('Shared feat condition application requires an encounter.');
    }
    $target = $this->findEncounterParticipantByEntityId($encounter, $target_id);
    if (!is_array($target) || (int) ($target['id'] ?? 0) <= 0) {
      throw new \RuntimeException('Shared feat condition target participant missing.');
    }

    $applied = [];
    foreach ($condition_specs as $spec) {
      if (!is_array($spec) || trim((string) ($spec['condition'] ?? '')) === '') {
        continue;
      }
      $condition = strtolower(trim((string) $spec['condition']));
      $value = (int) ($spec['value'] ?? 0);
      $value_formula = (string) ($spec['value_formula'] ?? '');
      if ((int) ($game_state['party_level'] ?? 0) >= 18
        && !empty($action['level_18_persistent_formula'])
        && str_starts_with($condition, 'persistent_damage_')) {
        $value_formula = (string) $action['level_18_persistent_formula'];
      }
      if (preg_match(
        '/^(?<count>\d+)d(?<size>\d+)$/',
        $value_formula,
        $formula_match
      ) === 1) {
        $value = 0;
        for ($die = 0; $die < (int) $formula_match['count']; $die++) {
          $value += $this->numberGenerationService->rollPathfinderDie(
            (int) $formula_match['size']
          );
        }
      }
      $duration = $spec['duration'] ?? ['type' => 'encounter', 'remaining' => NULL];
      $source = (string) ($action['id'] ?? 'shared-feat') . ':' . $actor_id;
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        $encounter_id,
        $actor_id,
        [[
          'target' => $target_id,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => $condition,
            'value' => $value,
            'duration' => $duration,
            'source' => ['action_id' => $source],
          ]],
        ]],
        (string) ($action['id'] ?? 'shared-feat')
      );
      $applied[] = [
        'target_id' => $target_id,
        'condition' => $condition,
        'value' => $value,
        'source' => $source,
      ];
    }
    if ($next_attack_bonus > 0) {
      $target_entity_data = json_decode((string) ($target['entity_ref'] ?? '{}'), TRUE);
      $target_entity_data = is_array($target_entity_data) ? $target_entity_data : [];
      $target_entity_data['temporary_attack_bonuses'] = is_array(
        $target_entity_data['temporary_attack_bonuses'] ?? NULL
      ) ? array_values($target_entity_data['temporary_attack_bonuses']) : [];
      $source = (string) ($action['id'] ?? 'shared-feat') . ':' . $actor_id;
      $target_entity_data['temporary_attack_bonuses'][] = [
        'source' => $source,
        'source_actor_id' => $actor_id,
        'bonus' => $next_attack_bonus,
        'bonus_type' => (string) ($action['next_attack_bonus_type'] ?? 'circumstance'),
        'created_round' => (int) ($game_state['round'] ?? 0),
        'expires' => 'source_next_turn',
      ];
      $this->encounterStore->updateParticipant(
        (int) $target['id'],
        ['entity_ref' => json_encode($target_entity_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
      );
      $applied[] = [
        'target_id' => $target_id,
        'effect' => 'next_attack_bonus',
        'bonus' => $next_attack_bonus,
        'source' => $source,
      ];
    }
    return $applied;
  }

  /**
   * Apply canonical target-state mutations projected by a Strike feat.
   */
  protected function applySharedStrikeTargetState(
    array $action,
    array $strike,
    string $target_id,
    string $actor_id,
    int $encounter_id
  ): void {
    $degree = strtolower((string) ($strike['degree'] ?? ''));
    $state_spec = [];
    if (in_array($degree, ['success', 'critical_success'], TRUE)) {
      $state_spec = is_array($action['on_success_target_state'] ?? NULL)
        ? $action['on_success_target_state']
        : [];
    }
    if ($degree === 'critical_success'
      && is_array($action['on_critical_success_target_state'] ?? NULL)) {
      $state_spec = array_replace_recursive(
        $state_spec,
        $action['on_critical_success_target_state']
      );
    }
    if ($state_spec === []) {
      return;
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $target = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $target_id) : NULL;
    if (!is_array($target) || (int) ($target['id'] ?? 0) <= 0) {
      throw new \RuntimeException('Shared Strike target-state participant missing.');
    }
    $entity_ref = json_decode((string) ($target['entity_ref'] ?? '{}'), TRUE);
    $entity_ref = is_array($entity_ref) ? $entity_ref : [];
    if (!empty($state_spec['requires_airborne']) && empty($entity_ref['airborne'])) {
      return;
    }
    if (!empty($state_spec['lodged_weapon'])) {
      $entity_ref['lodged_weapons'][] = [
        'source' => (string) ($action['id'] ?? 'revealing-stab'),
        'source_actor_id' => $actor_id,
        'removal_interact_actions' => (int) ($state_spec['removal_interact_actions'] ?? 2),
      ];
    }
    if (!empty($state_spec['force_observed'])) {
      $entity_ref['detection_states'] = is_array($entity_ref['detection_states'] ?? NULL)
        ? $entity_ref['detection_states']
        : [];
      $entity_ref['detection_states'][(string) $actor_id] = 'observed';
    }
    if (isset($state_spec['forced_fall_distance_ft'])) {
      $entity_ref['airborne'] = FALSE;
      $entity_ref['forced_fall_ft'] = (int) $state_spec['forced_fall_distance_ft'];
      $entity_ref['fall_damage_suppressed'] = empty($state_spec['fall_damage']);
    }
    if (!empty($state_spec['disable_flight'])) {
      $entity_ref['flight_disabled'] = TRUE;
      $entity_ref['flight_disabled_duration'] = (string) ($state_spec['duration'] ?? '');
    }
    $this->encounterStore->updateParticipant(
      (int) $target['id'],
      ['entity_ref' => json_encode($entity_ref, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
    );
  }

  /**
   * Apply selected Rogue debilitation state after a flat-footed Strike.
   *
   * @return array<string, mixed>|null
   */
  protected function applyRogueDebilitatingStrike(
    array $strike,
    string $target_id,
    string $actor_id,
    ?array $character_state,
    array $params,
    int $round,
    int $encounter_id
  ): ?array {
    if (!is_array($character_state)
      || !in_array(
        strtolower((string) ($strike['degree'] ?? '')),
        ['success', 'critical_success'],
        TRUE
      )
      || empty($strike['target_flat_footed'])
      || (int) ($strike['damage'] ?? 0) <= 0) {
      return NULL;
    }
    $has_feature = FALSE;
    foreach ((array) (
      $character_state['features']['classFeatures'] ?? []
    ) as $feature) {
      if (strtolower((string) (
        is_array($feature) ? ($feature['id'] ?? $feature['name'] ?? '') : $feature
      )) === 'debilitating-strike') {
        $has_feature = TRUE;
        break;
      }
    }
    if (!$has_feature) {
      return NULL;
    }
    $choices = array_values((array) (
      $params['debilitation_choices'] ?? []
    ));
    if ($choices === []) {
      $selected = trim((string) ($params['debilitation'] ?? ''));
      if ($selected !== '') {
        $choices = [$selected];
      }
    }
    if ($choices === []) {
      return ['selection_required' => TRUE];
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $target = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
      : NULL;
    if (!is_array($target)) {
      throw new \RuntimeException('Debilitating Strike target is unavailable.');
    }
    $runtime = new RogueRuntimeService();
    $updated = $runtime->applyDebilitation(
      $character_state,
      $target_id,
      $choices,
      $round
    );
    $applied = $updated['rogue_state']['debilitations'][$target_id] ?? [];
    $actor = $this->findEncounterParticipantByEntityId($encounter, $actor_id);
    if (is_array($actor)) {
      $actor_data = json_decode((string) ($actor['entity_ref'] ?? '{}'), TRUE);
      $actor_data = is_array($actor_data) ? $actor_data : [];
      $actor_data['rogue_state'] = $updated['rogue_state'];
      $this->encounterStore->updateParticipant(
        (int) $actor['id'],
        ['entity_ref' => json_encode(
          $actor_data,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )]
      );
    }
    $source = 'debilitating-strike:' . $actor_id;
    foreach ($applied as $debilitation) {
      $condition = (string) ($debilitation['condition'] ?? '');
      if ($condition === 'speed_penalty') {
        $target_data = json_decode((string) (
          $target['entity_ref'] ?? '{}'
        ), TRUE);
        $target_data = is_array($target_data) ? $target_data : [];
        $target_data['speed_penalty'] = max(
          (int) ($target_data['speed_penalty'] ?? 0),
          (int) ($debilitation['value'] ?? 10)
        );
        $this->encounterStore->updateParticipant(
          (int) $target['id'],
          ['entity_ref' => json_encode(
            $target_data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
          )]
        );
        continue;
      }
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        $encounter_id,
        $actor_id,
        [[
          'target' => $target_id,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => $condition,
            'value' => (int) ($debilitation['value'] ?? 0),
            'duration' => ['type' => 'rounds', 'remaining' => 1],
            'source' => ['action_id' => $source],
          ]],
        ]],
        'debilitating-strike'
      );
    }
    return [
      'target_id' => $target_id,
      'debilitations' => $applied,
      'canonical_state' => $updated['rogue_state'],
    ];
  }

  /**
   * Resolve Rogue Master Strike automatically after Sneak Attack damage.
   *
   * @return array<string, mixed>|null
   */
  protected function resolveRogueMasterStrike(
    array $strike,
    ?array $character_state,
    string $actor_id,
    string $target_id,
    int $encounter_id
  ): ?array {
    if (!is_array($character_state)
      || (int) ($strike['sneak_attack_damage'] ?? 0) <= 0
      || empty($strike['target_flat_footed'])) {
      return NULL;
    }
    $owned = FALSE;
    foreach ((array) (
      $character_state['features']['classFeatures'] ?? []
    ) as $feature) {
      if (strtolower((string) (
        is_array($feature) ? ($feature['id'] ?? '') : $feature
      )) === 'master-strike') {
        $owned = TRUE;
        break;
      }
    }
    if (!$owned) {
      return NULL;
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $target = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
      : NULL;
    if (!is_array($target)) {
      throw new \RuntimeException('Master Strike target is unavailable.');
    }
    $roll = $this->numberGenerationService->rollPathfinderDie(20);
    $degree = $this->combatCalculator->calculateDegreeOfSuccess(
      $roll + (int) ($strike['target_fortitude_bonus'] ?? 0),
      (int) ($character_state['class_dc'] ?? 20),
      $roll
    );
    if ($degree === 'success') {
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        $encounter_id,
        $actor_id,
        [[
          'target' => $target_id,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => 'slowed',
            'value' => 1,
            'duration' => ['type' => 'rounds', 'remaining' => 1],
            'source' => ['action_id' => 'master-strike'],
          ]],
        ]],
        'master-strike'
      );
    }
    elseif (in_array($degree, ['failure', 'critical_failure'], TRUE)) {
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        $encounter_id,
        $actor_id,
        [[
          'target' => $target_id,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => 'paralyzed',
            'value' => 1,
            'duration' => ['type' => 'rounds', 'remaining' => 4],
            'source' => ['action_id' => 'master-strike'],
          ]],
        ]],
        'master-strike'
      );
    }
    return [
      'degree' => $degree,
      'save_roll' => $roll,
      'target_id' => $target_id,
    ];
  }

  /**
   * Apply stance runtime transition for feat actions when explicitly requested.
   *
   * @return array<string,mixed>|null
   */
  protected function applyFeatStanceRuntimeTransition(
    ?string $actor_id,
    mixed $feat_id,
    array $params,
    int $campaign_id,
    array &$dungeon_data
  ): ?array {
    if (!$this->stanceRuntimeService || !$actor_id || $campaign_id <= 0) {
      return NULL;
    }

    $stance_transition = is_array($params['stance_transition'] ?? NULL)
      ? $params['stance_transition']
      : (is_array($params['stanceTransition'] ?? NULL) ? $params['stanceTransition'] : []);
    $legacy_stance_transition = $params['stanceTransition'] ?? NULL;
    $legacy_stance_action = (is_scalar($legacy_stance_transition) || $legacy_stance_transition === NULL)
      ? $legacy_stance_transition
      : NULL;
    $stance_action = strtolower(trim((string) (
      $params['stance_action']
      ?? $legacy_stance_action
      ?? $stance_transition['action']
      ?? ''
    )));
    if (!in_array($stance_action, ['enter', 'exit'], TRUE)) {
      $stance_action = $this->inferFeatStanceAction($params, $feat_id);
      if (!in_array($stance_action, ['enter', 'exit'], TRUE)) {
        return NULL;
      }
    }

    $stance_id = strtolower(trim((string) (
      $params['stance_id']
      ?? $params['stanceId']
      ?? $stance_transition['stance_id']
      ?? $stance_transition['stanceId']
      ?? $feat_id
      ?? $params['option_id']
      ?? $params['optionId']
      ?? ''
    )));
    if ($stance_id === '') {
      return NULL;
    }

    $actor_index = $this->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
    if ($actor_index === NULL || !is_array($dungeon_data['entities'][$actor_index] ?? NULL)) {
      return NULL;
    }

    $actor_entity = $dungeon_data['entities'][$actor_index];
    $character_state = $this->loadCanonicalCharacterState($actor_entity, $campaign_id);
    if (!is_array($character_state)) {
      return NULL;
    }

    $identity = $this->resolveCanonicalCharacterIdentity($actor_entity);
    $entity_ref = trim((string) ($identity['instance_id'] ?? $actor_id));
    $source = [
      'source_type' => 'feat_action',
      'source_id' => (string) ($feat_id ?? $stance_id),
      'round' => (int) ($params['encounter_round'] ?? $params['round'] ?? 0),
    ];

    if ($stance_action === 'enter') {
      $max_active_stances = max(1, (int) (
        $character_state['features']['featEffects']['feat_overrides']['fuse-stance']['max_active_stances']
        ?? 1
      ));
      $character_state = $this->stanceRuntimeService->enterStance(
        $character_state,
        $stance_id,
        $max_active_stances,
        $source,
        $campaign_id,
        $entity_ref
      );
    }
    else {
      $character_state = $this->stanceRuntimeService->exitStance($character_state, $stance_id, $source, $campaign_id, $entity_ref);
    }

    $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
    $dungeon_data['entities'][$actor_index]['state']['stance_state'] = $character_state['stance_state'] ?? [];
    $dungeon_data['entities'][$actor_index]['state']['som_state'] = $character_state['som_state'] ?? ($dungeon_data['entities'][$actor_index]['state']['som_state'] ?? []);

    return [
      'stance_action' => $stance_action,
      'stance_id' => $stance_id,
      'stance_state' => is_array($character_state['stance_state'] ?? NULL) ? $character_state['stance_state'] : [],
      'arcane_cascade_active' => $this->stanceRuntimeService->isStanceActive($character_state, 'arcane_cascade'),
    ];
  }

  /**
   * Refresh Rage-owned turn-start state for the incoming actor.
   *
   * @return array<string, mixed>|null
   */
  protected function applyRageTurnStartState(
    array $actor_entity,
    int $campaign_id,
    ?array $participant
  ): ?array {
    if (!is_array($participant) || (int) ($participant['id'] ?? 0) <= 0) {
      return NULL;
    }
    $character_state = $this->loadCanonicalCharacterState($actor_entity, $campaign_id);
    if (!is_array($character_state) || !$this->rageRuntime->isActive($character_state)) {
      return NULL;
    }
    $override = $character_state['features']['featEffects']['feat_overrides']['reckless-abandon'] ?? NULL;
    if (!is_array($override)) {
      return NULL;
    }
    $character_state = $this->rageRuntime->applyTurnStartState(
      $character_state,
      $override,
      (int) ($participant['hp'] ?? 0),
      (int) ($participant['max_hp'] ?? 0)
    );
    $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $character_state);
    $entity_data = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
    $entity_data = is_array($entity_data) ? $entity_data : [];
    $entity_data['rage_state'] = $character_state['rage_state'];
    $this->encounterStore->updateParticipant(
      (int) $participant['id'],
      ['entity_ref' => json_encode($entity_data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
    );
    return $character_state['rage_state'];
  }

  /**
   * Deactivate participant projections that were shared by an ended Rage.
   */
  protected function clearSharedRageRecipients(int $encounter_id, string $owner_id): void {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    foreach ((array) ($encounter['participants'] ?? []) as $candidate) {
      $entity_ref = json_decode((string) ($candidate['entity_ref'] ?? '{}'), TRUE);
      if (!is_array($entity_ref)
        || (string) ($entity_ref['shared_rage_state']['owner_id'] ?? '') !== $owner_id) {
        continue;
      }
      $entity_ref['shared_rage_state']['active'] = FALSE;
      $entity_ref['shared_rage_state']['ended_at'] = time();
      $this->encounterStore->updateParticipant(
        (int) $candidate['id'],
        ['entity_ref' => json_encode(
          $entity_ref,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )]
      );
    }
  }

  /**
   * Expire Rage and remove Rage-owned temporary HP at actor turn end.
   *
   * @return array<string, mixed>|null
   */
  protected function expireRageForEncounterActor(
    array $actor_entity,
    int $campaign_id,
    int $round,
    ?array $participant
  ): ?array {
    if (!is_array($participant) || (int) ($participant['id'] ?? 0) <= 0) {
      return NULL;
    }
    $character_state = $this->loadCanonicalCharacterState($actor_entity, $campaign_id);
    if (!is_array($character_state) || !$this->rageRuntime->isActive($character_state)) {
      return NULL;
    }
    $has_quick_rage = FALSE;
    foreach ((array) ($character_state['features']['classFeatures'] ?? []) as $feature) {
      $id = strtolower((string) (is_array($feature) ? ($feature['id'] ?? $feature['name'] ?? '') : $feature));
      if ($id === 'quick-rage') {
        $has_quick_rage = TRUE;
        break;
      }
    }
    $encounter = $this->encounterStore->loadEncounter(
      (int) ($participant['encounter_id'] ?? 0)
    );
    $actor_team = strtolower((string) ($participant['team'] ?? ''));
    $has_perceived_enemy = FALSE;
    foreach ((array) ($encounter['participants'] ?? []) as $candidate) {
      if (!is_array($candidate) || !empty($candidate['is_defeated'])) {
        continue;
      }
      $candidate_team = strtolower((string) ($candidate['team'] ?? ''));
      if ($candidate_team !== '' && $candidate_team !== $actor_team) {
        $has_perceived_enemy = TRUE;
        break;
      }
    }
    $entity_data = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
    $unconscious = !empty($entity_data['unconscious'])
      || ((int) ($participant['hp'] ?? 1) <= 0);
    $context_ends_rage = $unconscious
      || !empty($participant['is_defeated'])
      || (($actor_team !== '' || $has_perceived_enemy) && !$has_perceived_enemy);
    $updated = $context_ends_rage
      ? $this->rageRuntime->endRage($character_state, [
          'now' => time(),
          'round' => $round,
          'quick_rage' => $has_quick_rage,
          'current_temporary_hp' => (int) ($participant['temp_hp'] ?? 0),
        ])
      : $this->rageRuntime->expireIfNeeded(
          $character_state,
          time(),
          $round,
          $has_quick_rage,
          (int) ($participant['temp_hp'] ?? 0)
        );
    if (!empty($updated['rage_state']['active'])) {
      return NULL;
    }
    $this->clearSharedRageRecipients(
      (int) ($participant['encounter_id'] ?? 0),
      (string) (
        $actor_entity['instance_id']
        ?? $actor_entity['id']
        ?? $participant['entity_id']
        ?? ''
      )
    );
    $target_temp_hp = max(0, (int) ($updated['rage_state']['temp_hp_after'] ?? 0));
    $temp_result = $this->hpManager->replaceTemporaryHP(
      (int) $participant['id'],
      $target_temp_hp,
      'barbarian-rage-expired',
      (int) ($participant['encounter_id'] ?? 0)
    );
    if (!empty($updated['rage_state']['fatigued_applied'])) {
      $source_ref = (string) (
        $actor_entity['instance_id']
        ?? $participant['entity_id']
        ?? $participant['id']
      );
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        (int) ($participant['encounter_id'] ?? 0),
        $source_ref,
        [[
          'target' => $source_ref,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => 'fatigued',
            'value' => 0,
            'duration' => 'rest',
            'source' => ['action_id' => 'second-wind'],
          ]],
        ]],
        'second-wind'
      );
    }
    $this->persistCanonicalCharacterState($actor_entity, $campaign_id, $updated);
    return [
      'rage_state' => $updated['rage_state'],
      'temporary_hp' => $temp_result,
    ];
  }

  /**
   * Infer stance transition action for stance-tagged feat executions.
   */
  protected function inferFeatStanceAction(array $params, mixed $feat_id): string {
    $candidate = strtolower(trim((string) ($params['feat_name'] ?? $params['featName'] ?? $params['option_label'] ?? $feat_id ?? '')));
    if ($candidate === '') {
      return '';
    }
    if (str_contains($candidate, 'dismiss') || str_contains($candidate, 'exit stance') || str_contains($candidate, 'leave stance')) {
      return 'exit';
    }
    if (str_contains($candidate, 'stance') || str_contains($candidate, 'arcane_cascade')) {
      return 'enter';
    }
    return '';
  }

  /**
   * Validate optional contract payload and fail loudly on mixed-shape values.
   *
   * @return array<string, mixed>|null
   */
  protected function requireOptionalContractPayload(
    mixed $payload,
    string $expected_kind,
    string $expected_contract_version,
    string $field_name
  ): ?array {
    if ($payload === NULL) {
      return NULL;
    }
    if (!is_array($payload)) {
      throw new \InvalidArgumentException(sprintf(
        'Invalid %s payload: expected object, got %s.',
        $field_name,
        get_debug_type($payload)
      ));
    }
    $kind = (string) ($payload['kind'] ?? '');
    if ($kind !== $expected_kind) {
      throw new \InvalidArgumentException(sprintf(
        'Invalid %s payload kind: expected %s, got %s.',
        $field_name,
        $expected_kind,
        $kind !== '' ? $kind : 'missing'
      ));
    }
    $version = (string) ($payload['contract_version'] ?? '');
    if ($version !== $expected_contract_version) {
      throw new \InvalidArgumentException(sprintf(
        'Invalid %s contract version: expected %s, got %s.',
        $field_name,
        $expected_contract_version,
        $version !== '' ? $version : 'missing'
      ));
    }
    return $payload;
  }

  /**
   * Router seam: execute strike intent block with legacy side effects.
   */
  protected function routeStrikeIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $result = $this->processStrike($encounter_id, (string) $actor_id, (string) $target_id, $params, $game_state, $dungeon_data, $campaign_id);
    $resolved_target_id = is_string($result['target_id'] ?? NULL) && trim((string) $result['target_id']) !== ''
      ? (string) $result['target_id']
      : $target_id;
    $mutations = $result['mutations'] ?? [];
    $narration = $result['narration'] ?? NULL;
    if (($result['damage'] ?? 0) > 0 && is_string($target_id) && $target_id !== '') {
      $encounter = $this->encounterStore->loadEncounter($encounter_id);
      $attacker = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id)
        : NULL;
      $defender = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
        : NULL;
      if (is_array($attacker) && is_array($defender)) {
        $damage_window = $this->reactionWindow->detectAndOpen(
          $game_state,
          (int) $encounter_id,
          (int) $attacker['id'],
          [
            'type' => 'damage',
            'traits' => ['damage'],
            'actor_id' => (int) $attacker['id'],
            'actor_entity_id' => (string) $actor_id,
            'target_id' => (int) $defender['id'],
            'target_entity_id' => (string) $target_id,
            'degree' => (string) ($result['degree'] ?? ''),
            'damage' => (int) $result['damage'],
            'damage_type' => (string) ($result['damage_type'] ?? ''),
            'damage_types' => array_values(array_unique(array_filter([
              (string) ($result['damage_type'] ?? ''),
              (string) ($result['damage_packet']['damage_type'] ?? ''),
            ]))),
            'resume' => NULL,
          ],
          $campaign_id
        );
        if ($damage_window !== NULL) {
          return [
            'result' => $result + [
              'awaiting_reaction' => TRUE,
              'reaction_window_id' => (string) $damage_window['window_id'],
            ],
            'mutations' => $mutations,
            'events' => [],
            'narration' => $narration,
          ];
        }
      }
    }
    $events = [];
    $reaction_packet = NULL;
    if (!empty($params['skip_map'])) {
      $reaction_packet = $this->unifiedReactionEngine->buildReactionResolutionPacket(
        (string) $actor_id,
        (string) $resolved_target_id,
        'attack_of_opportunity',
        'resolved',
        [
          'encounter_id' => $encounter_id,
          'source' => 'strike.skip_map',
        ]
      );
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $game_state['turn']['attacks_this_turn'] = ($game_state['turn']['attacks_this_turn'] ?? 0) + 1;

    if (!empty($game_state['entities'][$actor_id]['cover_active'])) {
      $game_state['entities'][$actor_id]['cover_active'] = FALSE;
    }

    {
      $enc_air_st = $this->encounterStore->loadEncounter($encounter_id);
      $ptcp_air_st = $enc_air_st ? $this->findEncounterParticipantByEntityId($enc_air_st, (string) $actor_id) : NULL;
      if ($ptcp_air_st) {
        $edata_air_st = !empty($ptcp_air_st['entity_ref']) ? json_decode((string) $ptcp_air_st['entity_ref'], TRUE) : [];
        if (!empty($edata_air_st['airborne'])) {
          $edata_air_st['air_decrement_this_turn'] = 2;
          $this->encounterStore->updateParticipant((int) $ptcp_air_st['id'], ['entity_ref' => json_encode($edata_air_st)]);
        }
      }
    }

    $strike_execution_request = $this->requireOptionalContractPayload(
      $result['execution_request'] ?? NULL,
      'combat_execution_request',
      CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
      'strike.execution_request'
    );
    $strike_resolution_envelope = $this->requireOptionalContractPayload(
      $result['resolution_envelope'] ?? NULL,
      'combat_resolution_envelope',
      CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
      'strike.resolution_envelope'
    );
    $damage_packet = $this->requireOptionalContractPayload(
      $result['damage_packet'] ?? NULL,
      'damage_application',
      CombatResolutionContractService::DAMAGE_PACKET_CONTRACT_VERSION,
      'damage_packet'
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'strike',
      (string) $actor_id,
      $resolved_target_id,
      $params
    );
    $resolution_packets = [];
    if (is_array($damage_packet)) {
      $resolution_packets[] = $damage_packet;
    }
    if (is_array($reaction_packet)) {
      $resolution_packets[] = $reaction_packet;
    }
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $resolution_packets,
      [
        'target' => $resolved_target_id,
        'degree' => $result['degree'] ?? NULL,
        'damage' => $result['damage'] ?? NULL,
        'damage_type' => $result['damage_type'] ?? NULL,
      ]
    );

    $events[] = GameEventLogger::buildEvent('strike', 'encounter', $actor_id, [
      'execution_request' => $execution_request,
      'resolution_envelope' => $resolution_envelope,
      'strike_execution_request' => $strike_execution_request,
      'strike_resolution_envelope' => $strike_resolution_envelope,
      'disposition_change' => is_array($result['disposition_change'] ?? NULL) ? $result['disposition_change'] : NULL,
      'reaction_packet' => $reaction_packet,
      'target' => $resolved_target_id,
      'roll' => $result['roll'] ?? NULL,
      'total' => $result['total'] ?? NULL,
      'dc' => $result['ac'] ?? NULL,
      'degree' => $result['degree'] ?? NULL,
      'damage' => $result['damage'] ?? NULL,
      'damage_type' => $result['damage_type'] ?? NULL,
      'damage_packet' => $damage_packet,
      'round' => $game_state['round'] ?? NULL,
    ], $narration, $resolved_target_id);

    $attacker_name = $this->resolveEntityName($actor_id, $game_state, $dungeon_data);
    $target_name = $this->resolveEntityName((string) $resolved_target_id, $game_state, $dungeon_data);
    $degree_text = $result['degree'] ?? 'unknown';
    $damage_val = $result['damage'] ?? 0;
    $weapon_label = trim((string) ($result['weapon_name'] ?? ''));
    $with_weapon = $weapon_label !== '' ? sprintf(' with %s', $weapon_label) : '';
    $damage_type_label = trim((string) ($result['damage_type'] ?? ''));
    $damage_clause = $damage_type_label !== ''
      ? sprintf('%d %s damage', (int) $damage_val, $damage_type_label)
      : sprintf('%d damage', (int) $damage_val);
    $roll_suffix = (is_numeric($result['total'] ?? NULL) && is_numeric($result['ac'] ?? NULL))
      ? (is_numeric($result['roll'] ?? NULL)
        ? sprintf(' (attack %d vs AC %d, d20 %d)', (int) $result['total'], (int) $result['ac'], (int) $result['roll'])
        : sprintf(' (attack %d vs AC %d)', (int) $result['total'], (int) $result['ac']))
      : '';
    $strike_desc = match ($degree_text) {
      'critical_success' => sprintf('%s critically strikes %s%s for %s!%s', $attacker_name, $target_name, $with_weapon, $damage_clause, $roll_suffix),
      'success' => sprintf('%s strikes %s%s for %s.%s', $attacker_name, $target_name, $with_weapon, $damage_clause, $roll_suffix),
      'failure' => sprintf('%s swings at %s%s but misses.%s', $attacker_name, $target_name, $with_weapon, $roll_suffix),
      'critical_failure' => sprintf('%s fumbles an attack at %s%s!%s', $attacker_name, $target_name, $with_weapon, $roll_suffix),
      default => sprintf('%s attacks %s%s.%s', $attacker_name, $target_name, $with_weapon, $roll_suffix),
    };
    $this->queueNarrationEvent($campaign_id, $dungeon_data, [
      'type' => 'action',
      'speaker' => $attacker_name,
      'speaker_type' => 'player',
      'speaker_ref' => '',
      'content' => $strike_desc,
      'visibility' => 'public',
      'mechanical_data' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'strike_execution_request' => $strike_execution_request,
        'strike_resolution_envelope' => $strike_resolution_envelope,
        'reaction_packet' => $reaction_packet,
        'attack_roll' => $result['roll'] ?? NULL,
        'total' => $result['total'] ?? NULL,
        'ac' => $result['ac'] ?? NULL,
        'degree' => $degree_text,
        'damage' => $damage_val,
        'damage_type' => $result['damage_type'] ?? NULL,
        'damage_packet' => $damage_packet,
        'weapon' => $params['weapon'] ?? NULL,
      ],
    ]);
    $this->queueNarrationEvent($campaign_id, $dungeon_data, [
      'type' => 'dice_roll',
      'speaker' => 'System',
      'speaker_type' => 'system',
      'speaker_ref' => '',
      'content' => sprintf('%s attack roll %d vs AC %d: %s.', $attacker_name, (int) ($result['total'] ?? 0), (int) ($result['ac'] ?? 0), $degree_text),
      'mechanical_data' => [
        'action' => 'strike',
        'roll' => $result['roll'] ?? NULL,
        'total' => $result['total'] ?? NULL,
        'dc' => $result['ac'] ?? NULL,
        'degree' => $degree_text,
        'weapon' => $params['weapon'] ?? NULL,
        'target' => $resolved_target_id,
      ],
      'visibility' => 'public',
    ]);
    if ($damage_val > 0) {
      $this->queueNarrationEvent($campaign_id, $dungeon_data, [
        'type' => 'damage_applied',
        'speaker' => 'System',
        'speaker_type' => 'system',
        'speaker_ref' => $actor_id,
        'content' => sprintf('%s takes %d damage.', $target_name, $damage_val),
        'mechanical_data' => [
          'target' => $resolved_target_id,
          'damage' => $damage_val,
          'damage_type' => $result['damage_type'] ?? 'physical',
          'damage_packet' => $damage_packet,
        ],
        'visibility' => 'public',
      ]);
    }

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'strike_execution_request' => $strike_execution_request,
        'strike_resolution_envelope' => $strike_resolution_envelope,
        'damage_packet' => $damage_packet,
        'reaction_packet' => $reaction_packet,
      ]),
      'mutations' => $mutations,
      'events' => $events,
      'narration' => $narration,
    ];
  }

  /**
   * Router seam: execute stride intent block with legacy side effects.
   */
}
