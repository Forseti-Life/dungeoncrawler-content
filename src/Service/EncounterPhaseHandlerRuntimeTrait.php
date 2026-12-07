<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Extracted runtime/route execution methods for EncounterPhaseHandler.
 */
trait EncounterPhaseHandlerRuntimeTrait {
  use EncounterPhaseHandlerRouteExecutionTrait;

  /**
   * Infer canonical reaction-trigger traits from an existing intent.
   *
   * @return array<int, string>
   */
  protected function inferReactionTriggerTraits(string $type, array $params): array {
    $traits = array_map(
      static fn($trait): string => strtolower(trim((string) $trait)),
      (array) ($params['action_traits'] ?? $params['traits'] ?? [])
    );
    if (strtolower($type) === 'feat') {
      $feat_id = strtolower((string) ($params['feat_id'] ?? $params['featId'] ?? $params['option_id'] ?? ''));
      foreach ((array) (ClassFeatEffects::EFFECTS[$feat_id]['actions'] ?? []) as $action) {
        if (is_array($action) && strtolower((string) ($action['id'] ?? '')) === $feat_id) {
          $traits = array_merge($traits, array_map(
            static fn($trait): string => strtolower(trim((string) $trait)),
            (array) ($action['traits'] ?? [])
          ));
          break;
        }
      }
      if (strtolower($type) === 'cast_spell') {
        $spell_id = trim((string) (
          $params['spell_id'] ?? $params['spell_name'] ?? ''
        ));
        $spell = $spell_id !== '' ? $this->spellCatalog->getSpell($spell_id) : NULL;
        if (is_array($spell)) {
          $traits = array_merge(
            $traits,
            array_map(
              static fn($trait): string => strtolower(trim((string) $trait)),
              (array) ($spell['traits'] ?? [])
            )
          );
        }
      }
    }
    $type_traits = match (strtolower($type)) {
      'stride', 'step', 'leap', 'high_jump', 'long_jump', 'climb', 'swim', 'fly', 'crawl',
      'maneuver_in_flight', 'tumble_through' => ['move'],
      'interact', 'reload', 'draw_weapon', 'drink_potion', 'activate_item' => ['manipulate'],
      'cast_spell' => ['manipulate', 'concentrate'],
      default => [],
    };
    $weapon = is_array($params['weapon'] ?? NULL) ? $params['weapon'] : [];
    $attack_type = strtolower((string) (
      $params['attack_type']
      ?? $weapon['type']
      ?? $weapon['attack_type']
      ?? ''
    ));
    if (strtolower($type) === 'strike'
      && (in_array($attack_type, ['ranged', 'thrown'], TRUE)
        || is_numeric($weapon['range_increment'] ?? NULL)
        || is_numeric($weapon['range'] ?? NULL))) {
      $type_traits[] = 'ranged';
    }
    return array_values(array_unique(array_filter(array_merge($traits, $type_traits))));
  }

  protected function processIntentCore(array $intent, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $type = $intent['type'] ?? '';
    $actor_id = $intent['actor'] ?? NULL;
    $target_id = is_scalar($intent['target'] ?? NULL) ? trim((string) $intent['target']) : NULL;
    $target_id = $target_id !== '' ? $target_id : NULL;
    $params = $intent['params'] ?? [];
    if (is_string($actor_id) && $actor_id !== '') {
      $mind_control = $this->actionAvailability
        ->validateMindControlledIntent(
          $actor_id,
          (string) $type,
          $params,
          [
            'encounter_id' => (int) (
              $game_state['encounter_id'] ?? 0
            ),
          ]
        );
      if (empty($mind_control['valid'])) {
        return [
          'success' => FALSE,
          'result' => [
            'error' => (string) (
              $mind_control['error'] ?? 'Mind control rejects this action.'
            ),
          ],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ];
      }
    }
    if ($type === 'hold_position') {
      return $this->routeHoldPositionIntentExecution(
        (string) $actor_id,
        $game_state
      );
    }
    if (in_array(
      $type,
      ['actor_decision_accept', 'actor_decision_refuse'],
      TRUE
    )) {
      try {
        $result = $this->encounterActionExecutor->resolveActorDecision(
          (int) ($game_state['encounter_id'] ?? 0),
          (string) $actor_id,
          $type === 'actor_decision_accept' ? 'accept' : 'refuse'
        );
        return [
          'result' => [
            'actor_decision' => TRUE,
            'choice' => $type === 'actor_decision_accept'
              ? 'accept'
              : 'refuse',
            'effect_result' => $result,
          ],
          'mutations' => (array) ($result['target_results'] ?? []),
          'events' => [],
        ];
      }
      catch (\InvalidArgumentException | \RuntimeException $exception) {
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
    }
    $normalized_target_refs = $this->actionTargetingService->normalizeTargetRefs($target_id, $params);
    if ($normalized_target_refs !== []) {
      $params['selected_targets'] = $normalized_target_refs;
      $target_id = $normalized_target_refs[0] ?? $target_id;
    }
    if ($this->combatEffectModifier !== NULL
      && is_string($actor_id)
      && in_array(
        'concentrate',
        $this->inferReactionTriggerTraits($type, $params),
        TRUE
      )) {
      $dc = $this->combatEffectModifier
        ->resolveConcentrateDisruptionDc($actor_id);
      if ($dc > 0) {
        $roll = $this->numberGenerationService
          ->rollPathfinderDie(20);
        if ($roll < $dc) {
          return [
            'success' => FALSE,
            'result' => [
              'error' => sprintf(
                'Concentrate action disrupted by Veil of Dreams (DC %d flat check: %d).',
                $dc,
                $roll
              ),
            ],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ];
        }
      }
    }
    $action_replay_error = $this->processTurnActionReplayIntent(
      $type,
      $actor_id,
      $target_id,
      $params,
      $game_state,
      $dungeon_data
    );
    if ($action_replay_error !== NULL) {
      return [
        'success' => FALSE,
        'result' => ['error' => $action_replay_error],
        'mutations' => [],
        'events' => [],
        'phase_transition' => NULL,
        'narration' => NULL,
      ];
    }
    $encounter_id = isset($game_state['encounter_id']) && is_numeric($game_state['encounter_id'])
      ? (int) $game_state['encounter_id']
      : NULL;
    if ($type === 'gift_item') {
      $gift = $this->routeGiftItemIntentExecution(
        (int) ($encounter_id ?? 0),
        (string) $actor_id,
        $target_id,
        $params,
        $game_state,
        $campaign_id
      );
      return isset($gift['abort_response'])
        ? $gift['abort_response']
        : $gift;
    }
    if ($type === 'share_infectious_enthusiasm') {
      $shared = $this->routeShareInfectiousEnthusiasm(
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id
      );
      return isset($shared['abort_response'])
        ? $shared['abort_response']
        : $shared;
    }

    if ($encounter_id
      && $type !== 'reaction'
      && empty($params['skip_reaction_window'])
      && ($game_state['reaction_window']['status'] ?? '') !== 'open'
      && ($game_state['reaction_window']['status'] ?? '') !== 'ready_to_finalize') {
      $encounter = $this->encounterStore->loadEncounter($encounter_id);
      $participant = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id)
        : NULL;
      if (is_array($participant)) {
        $reaction_action = [
          'type' => (string) $type,
          'traits' => $this->inferReactionTriggerTraits($type, $params),
          'actor_id' => (int) ($participant['id'] ?? 0),
          'actor_entity_id' => (string) $actor_id,
          'target_id' => $target_id,
          'dungeon_data' => $dungeon_data,
          'resume' => [
            'type' => (string) $type,
            'actor_id' => (string) $actor_id,
            'target_id' => $target_id,
            'params' => $params + ['skip_reaction_window' => TRUE],
          ],
        ];
        $reaction_window = $this->reactionWindow->detectAndOpen(
          $game_state,
          $encounter_id,
          (int) ($participant['id'] ?? 0),
          $reaction_action,
          $campaign_id
        );
        if ($reaction_window !== NULL) {
          return [
            'result' => [
              'awaiting_reaction' => TRUE,
              'reaction_window_id' => (string) $reaction_window['window_id'],
              'action' => (string) $type,
            ],
            'mutations' => [],
            'events' => [],
          ];
        }
      }
    }

    if ($encounter_id) {
      $canonical_turn = $this->loadCanonicalTurnState((int) $encounter_id);
      if ($canonical_turn !== NULL) {
        $this->syncGameStateWithCanonicalTurn($game_state, $canonical_turn);
      }
    }

    $actor_index = $this->findDungeonEntityIndexByInstanceId($dungeon_data, (string) $actor_id);
    if ($actor_index !== NULL) {
      $actor_state = $this->loadCanonicalCharacterState(
        $dungeon_data['entities'][$actor_index],
        $campaign_id
      );
      if (is_array($actor_state)) {
        $action_traits = $this->inferReactionTriggerTraits($type, $params);
        $feat_overrides = (array) (
          $actor_state['features']['featEffects']['feat_overrides'] ?? []
        );
        foreach ($feat_overrides as $override) {
          if (!is_array($override)) {
            continue;
          }
          $rage_actions = array_map(
            'strtolower',
            array_map('strval', (array) ($override['actions_usable_while_raging'] ?? []))
          );
          if (in_array(strtolower((string) $type), $rage_actions, TRUE)) {
            $action_traits[] = 'rage';
          }
        }
        if (!$this->rageRuntime->permitsAction($actor_state, $action_traits, (string) $type)) {
          return [
            'abort_response' => [
              'success' => FALSE,
              'result' => ['error' => 'Rage blocks this concentrate action unless it also has the Rage trait.'],
              'mutations' => [],
              'events' => [],
              'phase_transition' => NULL,
              'narration' => NULL,
            ],
          ];
        }
      }
    }

    $result = [];
    $mutations = [];
    $events = [];
    $phase_transition = NULL;
    $narration = NULL;
    $mechanical_result = NULL;
    $time_effects = [];

    // dc-cr-spells-ch07: Metamagic state machine — if a metamagic was declared
    // this turn and the next action is NOT cast_spell, the metamagic is wasted.
    if ($type !== 'cast_spell' && $type !== 'declare_metamagic' &&
        !empty($game_state['turn']['metamagic_pending'][$actor_id])) {
      unset($game_state['turn']['metamagic_pending'][$actor_id]);
    }
    $rest_route_response = $this->encounterIntentRouter->handleRestRoute(
      $type,
      $actor_id,
      $target_id,
      $params,
      $game_state,
      $dungeon_data,
      $campaign_id,
      $this->processTreatWoundsRestAction(...),
      $this->processRefocusRestAction(...),
      $this->processRepairRestAction(...),
      $this->processDailyPreparationsRestAction(...),
      $mutations,
      $events,
      $time_effects,
      $narration
    );
    if ($rest_route_response !== FALSE) {
      if ($rest_route_response !== NULL) {
        return $rest_route_response;
      }
    }
    else {
      $transition_route_response = $this->encounterIntentRouter->handleTransitionRoute(
        $type,
        $actor_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->enterRoomFramework(...),
        fn(array $result): array => $this->buildTransitionExecutionErrorResponse($result, $campaign_id, $actor_id, $params, $dungeon_data),
        $mutations,
        $events,
        $time_effects,
        $narration
      );
      if ($transition_route_response !== FALSE) {
        if ($transition_route_response !== NULL) {
          return $transition_route_response;
        }
      }
      else {
      $primary_route_response = $this->encounterIntentRouter->handlePrimaryCombatRoute(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->routeStrikeIntentExecution(...),
        $this->routeStrideIntentExecution(...),
        $this->routeCastSpellIntentExecution(...),
        $result,
        $mutations,
        $events,
        $narration
      );
      if ($primary_route_response !== FALSE) {
        if ($primary_route_response !== NULL) {
          return $primary_route_response;
        }
      }
      else {
      $skill_feat_params = $params;
      $skill_feat_params['encounter_id'] = (int) ($encounter_id ?? 0);
      if (is_string($target_id) && trim($target_id) !== '') {
        $skill_feat_params['target_id'] = $target_id;
      }
      $skill_feat_route_response = $this->encounterIntentRouter->handleSkillFeatRouteWithCampaignContext(
        $type,
        $actor_id,
        $skill_feat_params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->routeSkillIntentExecution(...),
        $this->routeFeatIntentExecution(...),
        $result,
        $events
      );
      if ($skill_feat_route_response !== FALSE) {
        if ($skill_feat_route_response !== NULL) {
          return $skill_feat_route_response;
        }
      }
      else {
      $consume_meta_response = $this->encounterIntentRouter->handleConsumableAndMetamagicRoute(
        $type,
        $encounter_id,
        $actor_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->routeConsumeItemIntentExecution(...),
        $this->routeDeclareMetamagicIntentExecution(...),
        $result,
        $events
      );
      if ($consume_meta_response !== FALSE) {
        if ($consume_meta_response !== NULL) {
          return $consume_meta_response;
        }
      }
      else {
      $interact_talk_response = $this->encounterIntentRouter->handleInteractTalkRouteWithNarration(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->routeInteractIntentExecution(...),
        $this->routeTalkIntentExecution(...),
        $result,
        $mutations,
        $events,
        $narration
      );
      if ($interact_talk_response !== FALSE) {
        if ($interact_talk_response !== NULL) {
          return $interact_talk_response;
        }
      }
      else {
      $turn_flow_response = $this->encounterIntentRouter->handleTurnFlowRouteWithEffects(
        $type,
        $encounter_id,
        $actor_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->routeEndTurnIntentExecution(...),
        $this->routeDelayIntentExecution(...),
        $this->routeDelayReenterIntentExecution(...),
        $result,
        $mutations,
        $events,
        $narration,
        $time_effects,
        $this->routePartyRecoveryIntentExecution(...),
        $phase_transition
      );
      if ($turn_flow_response !== FALSE) {
        if ($turn_flow_response !== NULL) {
          return $turn_flow_response;
        }
      }
      else {
      $ready_reaction_response = $this->encounterIntentRouter->handleReadyReactionRoute(
        $type,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $this->routeReadyIntentExecution(...),
        function (?string $reaction_actor_id, ?string $reaction_target_id, array $reaction_params, array &$reaction_state) use (&$dungeon_data, $campaign_id): array {
          return $this->routeReactionIntentExecution(
            $reaction_actor_id,
            $reaction_target_id,
            $reaction_params,
            $reaction_state,
            $dungeon_data,
            $campaign_id
          );
        },
        $result,
        $events
      );
      if ($ready_reaction_response !== FALSE) {
        if ($ready_reaction_response !== NULL) {
          return $ready_reaction_response;
        }
      }
      else {
      $aid_route_response = $this->encounterIntentRouter->handleAidRouteWithCampaignContext(
        $type,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $campaign_id,
        $this->routeAidSetupIntentExecution(...),
        $this->routeAidIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($aid_route_response !== FALSE) {
        if ($aid_route_response !== NULL) {
          return $aid_route_response;
        }
      }
      else {
      $hero_point_response = $this->encounterIntentRouter->handleHeroPointRoute(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $this->routeHeroPointRerollIntentExecution(...),
        $this->routeHeroicRecoveryAllPointsIntentExecution(...),
        $result,
        $events
      );
      if ($hero_point_response !== FALSE) {
        if ($hero_point_response !== NULL) {
          return $hero_point_response;
        }
      }
      else {
      $movement_route_response = $this->encounterIntentRouter->handleMovementRoute(
        $type,
        $encounter_id,
        $actor_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->routeStandIntentExecution(...),
        $this->routeDropProneIntentExecution(...),
        $this->routeStepIntentExecution(...),
        $this->routeCrawlIntentExecution(...),
        $this->routeLeapIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($movement_route_response !== FALSE) {
        if ($movement_route_response !== NULL) {
          return $movement_route_response;
        }
      }
      else {
      $defensive_route_response = $this->encounterIntentRouter->handleDefensiveRoute(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $this->routeArrestFallIntentExecution(...),
        $this->routeGrabEdgeIntentExecution(...),
        $this->routeShieldBlockIntentExecution(...),
        $this->routeAttackOfOpportunityIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($defensive_route_response !== FALSE) {
        if ($defensive_route_response !== NULL) {
          return $defensive_route_response;
        }
      }
      else {
      $utility_skill_response = $this->encounterIntentRouter->handleUtilitySkillRoute(
        $type,
        $encounter_id,
        $actor_id,
        $params,
        $game_state,
        $this->routeBalanceIntentExecution(...),
        $this->routeTumbleThroughIntentExecution(...),
        $this->routeManeuverInFlightIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($utility_skill_response !== FALSE) {
        if ($utility_skill_response !== NULL) {
          return $utility_skill_response;
        }
      }
      else {
      $social_skill_response = $this->encounterIntentRouter->handleSocialSkillRouteWithTargetCampaignContext(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $campaign_id,
        $this->routeFeintIntentExecution(...),
        $this->routeCreateDiversionIntentExecution(...),
        // A granted Request completes objectives that require one.
        function (?string $request_actor_id, ?string $request_target_id, array $request_params, array &$request_state, int $request_campaign_id) use (&$dungeon_data): array {
          $payload = $this->routeRequestIntentExecution($request_actor_id, $request_target_id, $request_params, $request_state, $request_campaign_id);
          if (!empty($payload['result']['granted'])) {
            $touchpoint = $this->applyInteractQuestTouchpoint(
              $request_campaign_id,
              $this->resolveActorCharacterId($request_actor_id, $dungeon_data, $request_params),
              $request_target_id ?: (string) ($request_params['target_id'] ?? ''),
              $request_state,
              $dungeon_data,
              'request_granted',
            );
            if ($touchpoint !== NULL) {
              if (empty($touchpoint['success'])) {
                throw new \RuntimeException('request_granted_quest_progress_failed: ' . (string) ($touchpoint['error'] ?? 'unknown'));
              }
              $payload['result']['quest_touchpoint'] = $touchpoint;
            }
          }
          return $payload;
        },
        $this->routeDemoralizeIntentExecution(...),
        $this->routeCommandAnimalIntentExecution(...),
        $this->routePerformIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($social_skill_response !== FALSE) {
        if ($social_skill_response !== NULL) {
          return $social_skill_response;
        }
      }
      else {
      $utility_route_response = $this->encounterIntentRouter->handleEncounterUtilityRouteWithCampaignContext(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->routeEscapeIntentExecution(...),
        $this->routeSeekIntentExecution(...),
        $this->routeSearchIntentExecution(...),
        $this->routeSenseMotiveIntentExecution(...),
        $this->routeTakeCoverIntentExecution(...),
        $this->routeReleaseIntentExecution(...),
        $result,
        $mutations,
        $events,
        $narration,
        $mechanical_result
      );
      if ($utility_route_response !== FALSE) {
        if ($utility_route_response !== NULL) {
          return $utility_route_response;
        }
      }
      else {
      $athletics_route_response = $this->encounterIntentRouter->handleAthleticsTacticalRouteWithDungeonCampaignContext(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->routeClimbIntentExecution(...),
        $this->routeForceOpenIntentExecution(...),
        $this->routeGrappleIntentExecution(...),
        $this->routeHighJumpIntentExecution(...),
        $this->routeLongJumpIntentExecution(...),
        $this->routeShoveIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($athletics_route_response !== FALSE) {
        if ($athletics_route_response !== NULL) {
          return $athletics_route_response;
        }
      }
      else {
      $athletics_maneuver_response = $this->encounterIntentRouter->handleAthleticsManeuverRoute(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        function (?int $eid, ?string $aid, array $action_params, array &$state): array {
          return $this->routeSwimIntentExecution($eid, $aid, $action_params, $state);
        },
        function (?int $eid, ?string $aid, ?string $tid, array $action_params, array &$state): array {
          return $this->routeTripIntentExecution($eid, $aid, $tid, $action_params, $state);
        },
        function (?int $eid, ?string $aid, ?string $tid, array $action_params, array &$state): array {
          return $this->routeDisarmIntentExecution($eid, $aid, $tid, $action_params, $state);
        },
        $result,
        $mutations,
        $events
      );
      if ($athletics_maneuver_response !== FALSE) {
        if ($athletics_maneuver_response !== NULL) {
          return $athletics_maneuver_response;
        }
      }
      else {
      $medicine_knowledge_response = $this->encounterIntentRouter->handleMedicineKnowledgeRouteWithCampaignContext(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $campaign_id,
        $this->routeAdministerFirstAidIntentExecution(...),
        $this->routeTreatPoisonIntentExecution(...),
        $this->routeBattleMedicineIntentExecution(...),
        $this->routeRecallKnowledgeIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($medicine_knowledge_response !== FALSE) {
        if ($medicine_knowledge_response !== NULL) {
          return $medicine_knowledge_response;
        }
      }
      else {
      $stealth_route_response = $this->encounterIntentRouter->handleStealthSubterfugeRoute(
        $type,
        $actor_id,
        $params,
        $game_state,
        $this->routeHideIntentExecution(...),
        fn(?string $actor, array $sneak_params, array &$sneak_state) =>
          $this->routeSneakIntentExecution(
            $actor,
            $sneak_params,
            $sneak_state,
            $dungeon_data,
            $campaign_id
          ),
        $this->routeConcealObjectIntentExecution(...),
        $this->routePalmObjectIntentExecution(...),
        $this->routeStealIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($stealth_route_response !== FALSE) {
        if ($stealth_route_response !== NULL) {
          return $stealth_route_response;
        }
      }
      else {
      $device_hazard_route_response = $this->encounterIntentRouter->handleDeviceHazardRouteWithPhaseTransition(
        $type,
        $actor_id,
        $params,
        $game_state,
        $dungeon_data,
        function (?string $aid, array $action_params, array &$state): array {
          return $this->routeDisableDeviceIntentExecution($aid, $action_params, $state);
        },
        function (?string $aid, array $action_params, array &$state): array {
          return $this->routePickLockIntentExecution($aid, $action_params, $state);
        },
        function (?string $aid, array $action_params, array &$state, array &$dungeon): array {
          return $this->routeDisableHazardIntentExecution($aid, $action_params, $state, $dungeon);
        },
        function (?string $aid, array $action_params, array &$state, array &$dungeon): array {
          return $this->routeAttackHazardIntentExecution($aid, $action_params, $state, $dungeon);
        },
        function (?string $aid, array $action_params, array &$state, array &$dungeon): array {
          return $this->routeCounteractHazardIntentExecution($aid, $action_params, $state, $dungeon);
        },
        $result,
        $mutations,
        $events,
        $phase_transition
      );
      if ($device_hazard_route_response !== FALSE) {
        if ($device_hazard_route_response !== NULL) {
          return $device_hazard_route_response;
        }
      }
      else {
      $magic_activation_route_response = $this->encounterIntentRouter->handleMagicActivationRoute(
        $type,
        $actor_id,
        $params,
        $game_state,
        $this->routeActivateItemIntentExecution(...),
        $this->routeSustainActivationIntentExecution(...),
        $this->routeDismissActivationIntentExecution(...),
        function (?string $aid, array $action_params, array &$state) use ($encounter_id, $campaign_id, &$dungeon_data): array {
          return $this->routeSustainSpellIntentExecution(
            $aid,
            $action_params,
            $state,
            (int) $encounter_id,
            $campaign_id,
            $dungeon_data
          );
        },
        function (?string $aid, array $action_params, array &$state) use ($encounter_id, $campaign_id, &$dungeon_data): array {
          return $this->routeDismissSpellIntentExecution(
            $aid,
            $action_params,
            $state,
            (int) $encounter_id,
            $campaign_id,
            $dungeon_data
          );
        },
        $this->routeCastFromScrollIntentExecution(...),
        $this->routeCastFromStaffIntentExecution(...),
        $this->routeCastFromWandIntentExecution(...),
        $this->routeOverchargeWandIntentExecution(...),
        $this->routeActivateTalismanIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($magic_activation_route_response !== FALSE) {
        if ($magic_activation_route_response !== NULL) {
          return $magic_activation_route_response;
        }
      }
      else {
      $traversal_route_response = $this->encounterIntentRouter->handleTraversalRoute(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $this->routeBurrowIntentExecution(...),
        $this->routeFlyIntentExecution(...),
        $this->routeMountIntentExecution(...),
        $this->routeDismountIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($traversal_route_response !== FALSE) {
        if ($traversal_route_response !== NULL) {
          return $traversal_route_response;
        }
      }
      else {
      $stance_route_response = $this->encounterIntentRouter->handleStanceAwarenessRouteWithCampaignContext(
        $type,
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $campaign_id,
        $this->routeRaiseShieldIntentExecution(...),
        $this->routeAvertGazeIntentExecution(...),
        $this->routePointOutIntentExecution(...),
        $this->routeMinorColorShiftIntentExecution(...),
        $result,
        $mutations,
        $events
      );
      if ($stance_route_response !== FALSE) {
        if ($stance_route_response !== NULL) {
          return $stance_route_response;
        }
      }
      else {
      }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }
    }

    $social_progression_events = $this->applyRoomSceneSocialProgressionPolicy(
      $intent,
      $result,
      $game_state,
      $dungeon_data,
      $campaign_id
    );
    if ($social_progression_events !== []) {
      $events = array_merge($events, $social_progression_events);
    }

    $this->maybeQueueMechanicalSystemLogEntry([
      'campaign_id' => $campaign_id,
      'dungeon_data' => $dungeon_data,
      'type' => $type,
      'actor_id' => $actor_id,
      'target_id' => $target_id,
      'params' => $params,
      'result' => is_array($mechanical_result) ? $mechanical_result : $result,
      'game_state' => $game_state,
    ]);

    // Check whether this action just concluded the encounter (e.g. a
    // strike or spell that dropped the last hostile/ally while the actor
    // still had actions remaining). Do this immediately, BEFORE the
    // auto-end-turn check below, so a decisive kill concludes the fight
    // the instant it happens rather than waiting for (or silently
    // skipping, if actions remain) a later turn boundary.
    $encounter_just_concluded = FALSE;
    if ($encounter_id && $this->isEncounterOver($game_state)) {
      $encounter_row_for_conclusion = $this->encounterStore->loadEncounter((int) $encounter_id);
      if (is_array($encounter_row_for_conclusion) && (string) ($encounter_row_for_conclusion['status'] ?? '') === 'active') {
        $conclusion_narration = NULL;
        $conclusion_events = $this->concludeEncounterWithOutcomeLog($encounter_id, $game_state, $dungeon_data, $campaign_id, $conclusion_narration);
        if ($conclusion_events !== []) {
          $events = array_merge($events, $conclusion_events);
          if ($narration === NULL && $conclusion_narration !== NULL) {
            $narration = $conclusion_narration;
          }
          $phase_transition = ['from' => 'encounter', 'to' => 'exploration', 'reason' => 'Encounter concluded.'];
          $encounter_just_concluded = TRUE;
        }
      }
    }

    // Check for auto-end-turn (actions depleted + no movement remaining).
    // Delay is intentional initiative exit — do NOT auto-end-turn for it.
    // REQ (2026-08-31 RCA, campaign 916): shouldAutoEndTurn() only inspects
    // $game_state['turn']['actions_remaining'], which belongs to whichever
    // entity is the CURRENT active turn-holder -- not necessarily $actor_id.
    // When an off-turn actor (e.g. a reaction spell fired by a PC/ally
    // during another combatant's turn -- the only intent type exempted
    // from the turn-ownership check in validateIntent()) defeats that
    // current turn-holder, its own actions_remaining budget is untouched
    // and still > 0, so shouldAutoEndTurn() stays FALSE and processEndTurn()
    // -- the only code path that skips a defeated combatant's turn -- never
    // runs. The turn pointer then freezes on the now-dead entity forever,
    // since nothing else re-drives its turn once it is no longer alive to
    // act, and no living actor can ever again satisfy
    // is_active_turn_actor === (actor_id === game_state.turn.entity).
    // Force the auto-end-turn path whenever the CURRENT turn-holder is
    // already defeated, regardless of its own stale actions_remaining.
    $no_auto_end_types = ['end_turn', 'choose_not_to_act', 'delay', 'delay_reenter', 'release', 'aid', 'party_recovery'];
    if (!$encounter_just_concluded && !in_array($type, $no_auto_end_types, TRUE) && ($this->shouldAutoEndTurn($game_state) || $this->isCurrentTurnHolderDefeated($game_state))) {
      $auto_end = $this->processEndTurn($encounter_id, $actor_id, $game_state, $dungeon_data, $campaign_id);
      if (is_array($auto_end['mutations'] ?? NULL) && $auto_end['mutations'] !== []) {
        $mutations = array_merge($mutations, $auto_end['mutations']);
      }
      $time_effects = array_merge($time_effects, $this->buildRoundElapsedTimeEffects($auto_end, $actor_id, $dungeon_data));
      $events[] = GameEventLogger::buildEvent('auto_end_turn', 'encounter', $actor_id, [
        'round' => $game_state['round'] ?? NULL,
      ]);
      if (!empty($auto_end['npc_events'])) {
        $events = array_merge($events, $auto_end['npc_events']);
      }
      if ($phase_transition === NULL && !empty($auto_end['phase_transition'])) {
        $phase_transition = $auto_end['phase_transition'];
      }
    }

    // Keep combat_participants action economy in sync with the authoritative
    // encounter turn state used by the game coordinator.
    $this->syncEncounterParticipantTurnResources($encounter_id, $game_state);
    if ($encounter_id) {
      $canonical_turn = $this->loadCanonicalTurnState((int) $encounter_id);
      if ($canonical_turn !== NULL) {
        $this->syncGameStateWithCanonicalTurn($game_state, $canonical_turn);
      }
    }

    return [
      'success' => TRUE,
      'result' => $result,
      'mutations' => $mutations,
      'events' => $events,
      'phase_transition' => $phase_transition,
      'narration' => $narration,
      'time_effects' => $time_effects,
    ];
  }

  /**
   * Builds a standardized transition execution failure response.
   */
  protected function buildTransitionExecutionErrorResponse(
    array $result,
    int $campaign_id,
    ?string $actor_id,
    array $params,
    array $dungeon_data
  ): array {
    $this->logger->warning('Encounter transition execution failed: campaign={campaign_id} actor={actor} target_room={target_room} active_room={active_room} error={error}', [
      'campaign_id' => $campaign_id,
      'actor' => (string) ($actor_id ?? ''),
      'target_room' => (string) ($params['target_room_id'] ?? ''),
      'active_room' => (string) ($dungeon_data['active_room_id'] ?? ''),
      'error' => (string) ($result['error'] ?? 'unknown'),
    ]);
    return [
      'success' => FALSE,
      'result' => ['error' => $result['error'] ?? 'unknown'],
      'mutations' => [],
      'events' => [],
      'phase_transition' => NULL,
      'narration' => NULL,
    ];
  }

  /**
   * Router seam: execute end-turn intent block with legacy side effects.
   */
}
