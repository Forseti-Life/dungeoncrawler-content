<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Core route execution methods part A.
 */
trait EncounterPhaseHandlerRouteExecutionCorePartATrait {
  /**
   * Resolve and persist a Swashbuckler Panache skill-check transition.
   */
  protected function resolveSwashbucklerPanacheCheck(
    ?int $encounter_id,
    ?string $actor_id,
    string $activity,
    ?string $degree = NULL
  ): int {
    if ($encounter_id === NULL || !$actor_id) {
      return 0;
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $actor_id)
      : NULL;
    if (!is_array($participant)) {
      return 0;
    }
    $state = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
    $state = is_array($state) ? $state : [];
    if (strtolower((string) (
      $state['basicInfo']['class'] ?? $state['class'] ?? ''
    )) !== 'swashbuckler') {
      return 0;
    }
    $runtime = new SwashbucklerRuntimeService();
    $bonus = $runtime->panacheCheckBonus($state, $activity);
    if ($degree !== NULL) {
      if (!$runtime->canEarnPanache($state, $activity)) {
        return $bonus;
      }
      $state = $runtime->earnPanache($state, $activity, $degree);
      $this->encounterStore->updateParticipant(
        (int) $participant['id'],
        ['entity_ref' => json_encode(
          $state,
          JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )]
      );
    }
    return $bonus;
  }

  protected function routeEndTurnIntentExecution(
    string $type,
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    if ($type === 'choose_not_to_act') {
      $params['reason'] = trim((string) ($params['reason'] ?? 'chooses not to act'));
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      $type,
      (string) $actor_id,
      NULL,
      $params
    );

    $turn_ctx = $this->captureEncounterTurnContext($game_state, $dungeon_data, $actor_id);
    $result = $this->processEndTurn($encounter_id, $actor_id, $game_state, $dungeon_data, $campaign_id);
    $mutations = $result['mutations'] ?? [];
    $narration = $result['narration'] ?? NULL;
    $time_effects = $this->buildRoundElapsedTimeEffects($result, $actor_id, $dungeon_data);

    $resolved_room_id = $dungeon_data['active_room_id'] ?? ($game_state['encounter_context']['room_id'] ?? NULL);
    $actor_name = (string) ($turn_ctx['actor_name'] ?? ($actor_id ? $this->resolveEntityName($actor_id, $game_state, $dungeon_data) : 'Narrator'));
    $fallback_narration = $type === 'choose_not_to_act'
      ? sprintf('%s chooses not to act.', $actor_name)
      : sprintf('%s ends their turn.', $actor_name);
    $resolved_narration = (is_string($narration) && trim($narration) !== '') ? $narration : $fallback_narration;
    $resolved_narration = $this->prefixEncounterChatLine($turn_ctx, $resolved_narration);
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'actions_remaining_before_end' => $result['actions_remaining_before_end'] ?? NULL,
        'actor_alive' => $result['actor_alive'] ?? NULL,
        'round' => $turn_ctx['round'] ?? ($game_state['round'] ?? NULL),
      ]
    );

    $events = [
      GameEventLogger::buildEvent($type, 'encounter', $actor_id, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'round' => $turn_ctx['round'] ?? ($game_state['round'] ?? NULL),
        'room_id' => $resolved_room_id,
        'actor_name' => $actor_name,
        'turn_index' => $turn_ctx['turn_index_raw'] ?? NULL,
        'actions_remaining' => $result['actions_remaining_before_end'] ?? NULL,
        'reason' => $params['reason'] ?? NULL,
      ], $resolved_narration),
    ];

    if ($actor_id && ($result['actions_remaining_before_end'] ?? 0) > 0) {
      $this->queueNarrationEvent($campaign_id, $dungeon_data, [
        'type' => 'choose_not_to_act',
        'speaker' => 'Narrator',
        'speaker_type' => 'narrator',
        'speaker_ref' => '',
        'content' => $this->prefixEncounterChatLine($turn_ctx, sprintf('%s chooses not to use %d remaining action(s).', $actor_name, (int) $result['actions_remaining_before_end'])),
        'visibility' => 'public',
        'mechanical_data' => [
          'actor_id' => $actor_id,
          'actor_name' => $actor_name,
          'room_id' => $resolved_room_id,
          'actions_remaining' => (int) $result['actions_remaining_before_end'],
          'reason' => $params['reason'] ?? NULL,
        ],
      ], $resolved_room_id);
    }

    if (!empty($result['npc_events'])) {
      $events = array_merge($events, $result['npc_events']);
    }

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => $mutations,
      'events' => $events,
      'narration' => $narration,
      'time_effects' => $time_effects,
      // Bubble up any phase_transition produced by processEndTurn()'s own
      // isEncounterOver() conclusion check (e.g. an explicit end_turn that
      // exhausted the last combatant's team). Without this, the top-level
      // 'phase_transition' key that GameCoordinatorService::processAction()
      // looks for was silently dropped in transit — it only lived nested
      // inside 'result', which is never read for that purpose.
      'phase_transition' => $result['phase_transition'] ?? NULL,
    ];
  }

  /**
   * Core logic for the player-triggered "Recover Party" action.
   *
   * This heals all player- and ally-team combatants to full HP and clears
   * their defeated/dying/unconscious/prone conditions. It is intentionally
   * NOT automatic — it must be explicitly invoked by the player via the
   * `party_recovery` intent (see routePartyRecoveryIntentExecution()) so the
   * player chooses when to spend the action rather than it firing silently
   * on every turn boundary.
   *
   * @return array
   *   Narration events describing the recovery, or [] if nobody needed it.
   */
  protected function restorePlayerPartyToFullHealth(?int $encounter_id, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    if (!$encounter_id || !$this->hpManager || !$this->conditionManager || !$this->encounterStore) {
      return [];
    }

    $encounter = $this->encounterStore->loadEncounter((int) $encounter_id);
    if (!$encounter) {
      return [];
    }

    $healed_names = [];
    // NOTE: must reference $game_state['initiative_order'] directly (not
    // via `?? []`, which evaluates to a disposable temporary array) so
    // `&$participant` mutations below actually persist into $game_state.
    // Without this, is_defeated/hp changes only ever applied to a throwaway
    // copy, leaving the caller's isEncounterOver() check still seeing the
    // party as wiped and incorrectly re-conclude/re-bootstrap a brand new
    // encounter (resetting enemy HP) instead of resuming the healed one.
    if (!isset($game_state['initiative_order']) || !is_array($game_state['initiative_order'])) {
      $game_state['initiative_order'] = [];
    }
    foreach ($game_state['initiative_order'] as &$participant) {
      if (!is_array($participant)) {
        continue;
      }
      $team = $this->normalizeCombatTeam((string) ($participant['team'] ?? ''));
      if (!in_array($team, ['player', 'ally'], TRUE)) {
        continue;
      }

      $entity_id = trim((string) ($participant['entity_id'] ?? ''));
      if ($entity_id === '') {
        continue;
      }

      $row = $this->findEncounterParticipantByEntityId($encounter, $entity_id);
      $participant_id = (int) ($row['id'] ?? 0);
      $max_hp = (int) ($row['max_hp'] ?? $participant['max_hp'] ?? 0);
      if ($participant_id <= 0 || $max_hp <= 0) {
        continue;
      }

      $current_hp = (int) ($row['hp'] ?? $participant['hp'] ?? 0);
      $was_defeated = !empty($row['is_defeated']) || !empty($participant['is_defeated']);
      if ($current_hp >= $max_hp && !$was_defeated) {
        // Already at full health and standing — nothing to recover.
        continue;
      }

      // applyHealing() refuses to touch a participant already marked
      // 'dead'; this stopgap explicitly overrides that so a wipe is always
      // recoverable until real recovery handling exists.
      if ((string) ($row['status'] ?? 'active') === 'dead') {
        $this->encounterStore->updateParticipant($participant_id, ['status' => 'active']);
      }

      $recovery_mutations = [[
        'kind' => 'heal',
        'amount' => $max_hp,
        'source' => ['action_id' => 'party_recovery_end_turn_stopgap'],
      ]];
      foreach ($this->conditionManager->getActiveConditions($participant_id, (int) $encounter_id) as $condition_id => $condition_row) {
        $recovery_mutations[] = [
          'kind' => 'condition_remove',
          'condition' => (string) ($condition_row['condition_type'] ?? ''),
        ];
      }
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        (int) $encounter_id,
        $entity_id,
        [[
          'target' => $entity_id,
          'mutations' => $recovery_mutations,
        ]],
        'party_recovery_end_turn_stopgap'
      );
      // is_defeated may still be set if applyHealing's own internal reload
      // predates our status override above; make sure it's cleared explicitly.
      $this->encounterStore->updateParticipant($participant_id, ['is_defeated' => 0]);

      $participant['hp'] = $max_hp;
      $participant['is_defeated'] = FALSE;
      $participant['status'] = 'active';
      $healed_names[] = (string) ($participant['name'] ?? $entity_id);
    }
    unset($participant);

    if ($healed_names === []) {
      return [];
    }

    // If the encounter had already been concluded/ended (e.g. a full party
    // wipe, which no longer auto-transitions out of 'encounter' phase so
    // this recovery action stays reachable), reactivate it so play — and
    // future encounter-conclusion checks (victory/defeat/rewards) — resume
    // working normally instead of being silently skipped because status
    // is still 'ended'.
    if ((string) ($encounter['status'] ?? 'active') !== 'active') {
      $this->encounterStore->updateEncounter((int) $encounter_id, ['status' => 'active']);
    }

    $narration = sprintf('%s recover to full health.', implode(' and ', $healed_names));
    $room_id = $dungeon_data['active_room_id'] ?? ($game_state['encounter_context']['room_id'] ?? NULL);
    $this->queueNarrationEvent($campaign_id, $dungeon_data, [
      'type' => 'party_recovery',
      'speaker' => 'Narrator',
      'speaker_type' => 'narrator',
      'speaker_ref' => '',
      'content' => $narration,
      'visibility' => 'public',
    ], $room_id);

    return [
      GameEventLogger::buildEvent('party_recovery', 'encounter', NULL, [
        'healed' => $healed_names,
        'reason' => 'player_triggered_party_recovery_action',
      ], $narration),
    ];
  }

  /**
   * Router seam: execute the player-triggered "Recover Party" action.
   *
   * Zero-cost, does not end the actor's turn (mirrors 'delay' in that
   * respect) — it simply heals the player party to full HP on demand.
   */
  protected function routePartyRecoveryIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $resolved_actor_id = trim((string) $actor_id);
    if ($resolved_actor_id === '') {
      throw new \InvalidArgumentException('party_recovery requires actor_id.');
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'party_recovery',
      $resolved_actor_id,
      NULL,
      [
        'encounter_id' => $encounter_id,
        'campaign_id' => $campaign_id,
      ]
    );
    $turn_ctx = $this->captureEncounterTurnContext($game_state, $dungeon_data, $actor_id);
    $recovery_events = $this->restorePlayerPartyToFullHealth($encounter_id, $game_state, $dungeon_data, $campaign_id);
    $healed_names = $recovery_events !== [] ? ($recovery_events[0]['data']['healed'] ?? []) : [];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'healed' => $healed_names,
      ]
    );

    $actor_name = (string) ($turn_ctx['actor_name'] ?? ($actor_id ? $this->resolveEntityName($actor_id, $game_state, $dungeon_data) : 'Narrator'));
    $resolved_narration = $recovery_events !== []
      ? (string) ($recovery_events[0]['narration'] ?? sprintf('%s calls for the party to recover.', $actor_name))
      : sprintf('%s calls for the party to recover, but nobody needs healing.', $actor_name);
    $resolved_narration = $this->prefixEncounterChatLine($turn_ctx, $resolved_narration);

    $events = [
      GameEventLogger::buildEvent('party_recovery_action', 'encounter', $actor_id, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'round' => $turn_ctx['round'] ?? ($game_state['round'] ?? NULL),
        'actor_name' => $actor_name,
        'healed' => $healed_names,
      ], $resolved_narration),
    ];
    if ($recovery_events !== []) {
      $events = array_merge($events, $recovery_events);
    }

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'action' => 'party_recovery',
        'healed' => $healed_names,
      ],
      'mutations' => [],
      'events' => $events,
      'narration' => $resolved_narration,
      'time_effects' => [],
    ];
  }

  /**
   * Router seam: execute delay intent block with legacy side effects.
   */
  protected function routeDelayIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'delay',
      (string) $actor_id,
      NULL,
      $params
    );
    $delay_remaining = $game_state['turn']['actions_remaining'] ?? 0;
    $turn_ctx = $this->captureEncounterTurnContext($game_state, $dungeon_data, $actor_id);
    $result = [
      'delayed' => TRUE,
      'remaining_actions' => $delay_remaining,
    ];

    $resolved_room_id = $dungeon_data['active_room_id'] ?? ($game_state['encounter_context']['room_id'] ?? NULL);
    $actor_name = (string) ($turn_ctx['actor_name'] ?? ($actor_id ? $this->resolveEntityName($actor_id, $game_state, $dungeon_data) : 'Narrator'));
    $delay_after_actor_id = trim((string) ($params['delay_until_actor_id'] ?? ''));
    $delay_narration = $delay_after_actor_id !== ''
      ? sprintf('%s delays their turn until after %s acts.', $actor_name, $this->resolveEntityName($delay_after_actor_id, $game_state, $dungeon_data))
      : sprintf('%s steps aside, delaying their turn until immediately after the next combatant acts.', $actor_name);
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'delayed' => TRUE,
        'remaining_actions' => $delay_remaining,
        'delay_until_actor_id' => $params['delay_until_actor_id'] ?? NULL,
      ]
    );
    $events = [
      GameEventLogger::buildEvent('delay', 'encounter', $actor_id, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'remaining_actions' => $delay_remaining,
        'round' => $game_state['round'] ?? NULL,
      ], $this->prefixEncounterChatLine($turn_ctx, $delay_narration)),
    ];

    if ($actor_id && is_array($game_state['initiative_order'] ?? NULL) && $game_state['initiative_order'] !== []) {
      $delay_plan = $this->buildDelayedInitiativePlan(
        $game_state['initiative_order'],
        $actor_id,
        (int) ($game_state['turn']['index'] ?? 0),
        (int) $delay_remaining,
        $delay_after_actor_id !== '' ? $delay_after_actor_id : NULL
      );
      $game_state['initiative_order'] = $delay_plan['initiative_order'];
      $game_state['turn']['index'] = $delay_plan['pre_advance_index'];
      $game_state['turn']['delayed'] = TRUE;
      $game_state['turn']['delayed_actions_remaining'] = (int) $delay_remaining;
    }

    $game_state['turn']['actions_remaining'] = 0;
    $advance = $this->processEndTurn($encounter_id, $actor_id, $game_state, $dungeon_data, $campaign_id);
    $time_effects = $this->buildRoundElapsedTimeEffects($advance, $actor_id, $dungeon_data);

    if ($actor_id && $delay_remaining > 0) {
      $this->queueNarrationEvent($campaign_id, $dungeon_data, [
        'type' => 'delay',
        'speaker' => 'Narrator',
        'speaker_type' => 'narrator',
        'speaker_ref' => '',
        'content' => $this->prefixEncounterChatLine($turn_ctx, sprintf('%s delays with %d action(s) still unused.', $actor_name, (int) $delay_remaining)),
        'visibility' => 'public',
        'mechanical_data' => [
          'actor_id' => $actor_id,
          'actor_name' => $actor_name,
          'room_id' => $resolved_room_id,
          'remaining_actions' => (int) $delay_remaining,
        ],
      ], $resolved_room_id);
    }
    if (!empty($advance['npc_events'])) {
      $events = array_merge($events, $advance['npc_events']);
    }

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => is_array($advance['mutations'] ?? NULL) ? $advance['mutations'] : [],
      'events' => $events,
      'narration' => NULL,
      'time_effects' => $time_effects,
      // Delaying gives up remaining actions and immediately advances the
      // turn via processEndTurn() above -- bubble up any phase_transition
      // that advance produced (e.g. delaying happened to be the action
      // that finally exhausted the last combatant's team) the same way
      // routeEndTurnIntentExecution() does.
      'phase_transition' => $advance['phase_transition'] ?? NULL,
    ];
  }

  /**
   * Router seam: execute delay-reenter intent block with legacy side effects.
   */
  protected function routeDelayReenterIntentExecution(
    ?string $actor_id,
    array &$game_state
  ): array {
    if (empty($game_state['turn']['delayed'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Not currently delayed.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $reenter_actions = $game_state['turn']['delayed_actions_remaining'] ?? 0;
    $game_state['turn']['delayed'] = FALSE;
    $game_state['turn']['actions_remaining'] = $reenter_actions;
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'delay_reenter',
      (string) $actor_id,
      NULL,
      []
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'reentered' => TRUE,
        'actions_restored' => $reenter_actions,
      ]
    );

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'reentered' => TRUE,
        'actions_restored' => $reenter_actions,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('delay_reenter', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'actions_restored' => $reenter_actions,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
      'narration' => NULL,
      'time_effects' => [],
    ];
  }

  /**
   * Router seam: execute ready intent block with legacy side effects.
   */
  protected function routeReadyIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $ready_action = $params['ready_action'] ?? NULL;
    $ready_trigger = $params['ready_trigger'] ?? NULL;
    if (!$ready_action || !$ready_trigger) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'ready_action and ready_trigger are required.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    if (!empty($params['is_triggered_free_action'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Cannot Ready a free action that already has a trigger.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $ready_action_id = strtolower(str_replace(
      '_',
      '-',
      trim((string) (is_array($ready_action) ? ($ready_action['id'] ?? $ready_action['action'] ?? '') : $ready_action))
    ));
    $ready_traits = array_map(
      static fn(mixed $trait): string => strtolower(trim((string) $trait)),
      (array) (
        $params['ready_action_traits']
        ?? (is_array($ready_action) ? ($ready_action['traits'] ?? []) : [])
      )
    );
    if ($ready_action_id === 'exacting-strike' || in_array('press', $ready_traits, TRUE)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Press actions cannot be Readied.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $game_state['turn']['ready'] = [
      'action' => $ready_action,
      'trigger' => $ready_trigger,
      'map_at_ready' => $game_state['turn']['attacks_this_turn'] ?? 0,
    ];
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'ready',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'readied' => TRUE,
        'action' => $ready_action,
        'trigger' => $ready_trigger,
      ]
    );

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'readied' => TRUE,
        'action' => $ready_action,
        'trigger' => $ready_trigger,
      ],
      'events' => [
        GameEventLogger::buildEvent('ready', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'action' => $ready_action,
          'trigger' => $ready_trigger,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute reaction intent block with legacy side effects.
   */
  protected function routeReactionIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    ?array &$dungeon_data = NULL,
    int $campaign_id = 0
  ): array {
    $window_id = trim((string) ($params['window_id'] ?? ''));
    if ($window_id !== '') {
      $actor_decision = $this->reactionWindow->submitDecision(
        $game_state,
        $window_id,
        (string) $actor_id,
        [
          'choice_id' => $params['choice_id'] ?? $params['reaction_id'] ?? NULL,
          'decline' => !empty($params['decline']),
          'parameters' => is_array($params['reaction_parameters'] ?? NULL)
            ? $params['reaction_parameters']
            : [],
        ]
      );
      if (($actor_decision['decision']['type'] ?? '') === 'decline') {
        $reaction_result = $this->reactionWindow->resolveDecision(
          $game_state,
          $window_id,
          (string) $actor_id
        );
        return [
          'result' => [
            'reaction_used' => FALSE,
            'reaction_declined' => TRUE,
            'window_id' => $window_id,
            'reaction_result' => $reaction_result,
            'resume_action' => ($game_state['reaction_window']['status'] ?? '') === 'closed'
              ? ($game_state['reaction_window']['trigger']['resume'] ?? NULL)
              : NULL,
          ],
          'events' => [],
        ];
      }
      $params['reaction_type'] = (string) (
        $actor_decision['decision']['choice_id']
        ?? $params['reaction_type']
        ?? 'generic'
      );
      $reaction_focus_spell = match (
        strtolower($params['reaction_type'])
      ) {
        'dim_the_light' => 'dim_the_light',
        'genies_veil' => 'genies_veil',
        'phase_familiar' => 'phase_familiar',
        'hunters_luck' => 'hunters_luck',
        default => NULL,
      };
      if ($reaction_focus_spell !== NULL) {
        $this->consumeReactionFocusPoint(
          (string) $actor_id,
          (array) $game_state['reaction_window']['trigger'],
          $game_state,
          $campaign_id,
          $reaction_focus_spell
        );
      }
      $window_reaction_result = $this->reactionWindow->resolveDecision(
        $game_state,
        $window_id,
        (string) $actor_id
      );
      $post_reaction_effects = $this->applyPostReactionEffects(
        $window_reaction_result,
        $params + [
          '_reaction_trigger' => $game_state['reaction_window']['trigger'] ?? [],
          '_dungeon_data' => (array) $dungeon_data,
          'reaction_actor_id' => (string) $actor_id,
        ],
        $game_state
      );
      if (!empty($window_reaction_result['enter_rage']) && is_array($dungeon_data)) {
        $this->applyWoundedRageReaction(
          (string) $actor_id,
          $window_id,
          $game_state,
          $dungeon_data,
          $campaign_id
        );
      }
      if (($window_reaction_result['type'] ?? '') === 'perfect-clarity'
        && is_array($dungeon_data)) {
        $window_reaction_result = $this->applyPerfectClarityReaction(
          (string) $actor_id,
          $window_reaction_result,
          $game_state,
          $dungeon_data,
          $campaign_id
        );
      }
      $resumed_action = NULL;
      if (($game_state['reaction_window']['status'] ?? '') === 'closed') {
        $resume = $game_state['reaction_window']['trigger']['resume'] ?? NULL;
        if (is_array($resume)) {
          $resume = $this->applyReactionSpellResumeOutcomes(
            $resume,
            $post_reaction_effects,
            is_array($dungeon_data) ? $dungeon_data : []
          );
        }
        if (!empty($window_reaction_result['reflected']) && is_array($resume)) {
          $resume['params'] = is_array($resume['params'] ?? NULL) ? $resume['params'] : [];
          $resume['params']['reflected_spell_attack'] = TRUE;
          $resume['params']['reflection_reactor_id'] = (string) $actor_id;
          $resume['params']['reflection_result'] = $window_reaction_result;
        }
        if (($window_reaction_result['type'] ?? '') === 'perfect-clarity'
          && is_array($resume)) {
          $resume['params'] = is_array($resume['params'] ?? NULL) ? $resume['params'] : [];
          $resume['params']['forced_attack_roll'] = (int) (
            $window_reaction_result['selected_roll'] ?? 0
          );
          $resume['params']['attack_bonus_adjustment'] = !empty(
            $window_reaction_result['selected_reroll']
          ) ? 2 : 0;
        }
        if ($this->shouldResumeReactionTrigger($game_state['reaction_window'])) {
          $resumed_action = $this->resumeReactionTriggerAction(
            $resume,
            $game_state,
            (array) ($game_state['reaction_window']['trigger'] ?? [])
          );
        }
        else {
          $resumed_action = [
            'trigger_cancelled' => TRUE,
            'reason' => 'A resolved reaction interrupted the triggering action.',
          ];
        }
      }
      return [
        'result' => [
          'reaction_used' => TRUE,
          'reaction_type' => (string) $params['reaction_type'],
          'window_id' => $window_id,
          'reaction_result' => $window_reaction_result,
          'post_reaction_effects' => $post_reaction_effects,
          'resume_action' => ($game_state['reaction_window']['status'] ?? '') === 'closed'
            ? ($game_state['reaction_window']['trigger']['resume'] ?? NULL)
            : NULL,
          'resumed_action' => $resumed_action,
        ],
        'events' => [],
      ];
    }
    $reaction_available = $game_state['turn']['reaction_available'] ?? TRUE;
    if ($window_id === '' && !$reaction_available) {
      $restricted_scope = str_replace(
        '-',
        '_',
        strtolower((string) ($params['reaction_type'] ?? ''))
      );
      if (!TurnActionPoolService::consumeRestricted(
        $game_state['turn'],
        $restricted_scope,
        1
      )) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => ['error' => 'Reaction already spent this round.'],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
    }

    if ($window_id === '') {
      $game_state['turn']['reaction_available'] = FALSE;
    }
    $ready_data = $game_state['turn']['ready'] ?? NULL;
    if ($ready_data && ($ready_data['action'] ?? '') === 'strike') {
      $game_state['turn']['attacks_this_turn'] = (int) ($ready_data['map_at_ready'] ?? 0);
    }
    $reaction_type = (string) ($params['reaction_type'] ?? 'generic');
    $reaction_packet = $this->unifiedReactionEngine->buildReactionResolutionPacket(
      (string) $actor_id,
      is_string($target_id) && trim($target_id) !== '' ? (string) $target_id : (string) $actor_id,
      $reaction_type,
      'resolved',
      ['source' => 'routeReactionIntentExecution']
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'reaction',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [$reaction_packet],
      ['reaction_used' => TRUE, 'reaction_type' => $reaction_type]
    );

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'reaction_packet' => $reaction_packet,
        'reaction_used' => TRUE,
        'reaction_type' => $reaction_type,
        'window_id' => $window_id !== '' ? $window_id : NULL,
      ],
      'events' => [
        GameEventLogger::buildEvent('reaction', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'reaction_packet' => $reaction_packet,
          'reaction_type' => $reaction_type,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Decide whether reaction outcomes permit the original action to continue.
   */
  protected function applyReactionSpellResumeOutcomes(
    array $resume,
    array $post_reaction_effects,
    array $dungeon_data = []
  ): array {
    foreach ($post_reaction_effects as $result) {
      if (!is_array($result)
        || empty($result['effect_contract']['reaction'])) {
        continue;
      }
      if (empty($result['cast'])) {
        throw new \RuntimeException(
          (string) (
            $result['error']
            ?? 'Reaction spell casting failed.'
          )
        );
      }
      $reaction = (array) $result['effect_contract']['reaction'];
      $resume_outcomes = is_array(
        $reaction['resume_outcomes'] ?? NULL
      ) ? $reaction['resume_outcomes'] : [];
      foreach ((array) ($result['target_results'] ?? []) as $target_result) {
        $degree = strtolower((string) (
          $target_result['degree'] ?? ''
        ));
        $outcome = is_array($resume_outcomes[$degree] ?? NULL)
          ? $resume_outcomes[$degree]
          : [];
        if ($outcome === []) {
          continue;
        }
        $resume['params'] = is_array($resume['params'] ?? NULL)
          ? $resume['params']
          : [];
        if (!empty($outcome['all_squares_difficult_terrain'])) {
          $resume['params']['all_squares_difficult_terrain'] = TRUE;
        }
        $destination_parameter = trim((string) (
          $outcome['destination_parameter'] ?? ''
        ));
        if ($destination_parameter !== '') {
          $reaction_parameters = is_array(
            $result['reaction_parameters'] ?? NULL
          ) ? $result['reaction_parameters'] : [];
          $destination = $reaction_parameters[
            $destination_parameter
          ] ?? NULL;
          if (!is_array($destination)
            || !is_numeric($destination['q'] ?? NULL)
            || !is_numeric($destination['r'] ?? NULL)) {
            throw new \RuntimeException(
              "Reaction spell outcome '{$degree}' requires "
              . "reaction_parameters.{$destination_parameter}."
            );
          }
          if ($this->reactionDestinationIsHazardous(
            (int) $destination['q'],
            (int) $destination['r'],
            $dungeon_data
          )) {
            throw new \RuntimeException(
              'Reaction spell destination cannot be hazardous.'
            );
          }
          $resume['params']['to_hex'] = [
            'q' => (int) $destination['q'],
            'r' => (int) $destination['r'],
          ];
        }
      }
    }
    return $resume;
  }

  private function reactionDestinationIsHazardous(
    int $q,
    int $r,
    array $dungeon_data
  ): bool {
    $hexes = is_array($dungeon_data['hexes'] ?? NULL)
      ? $dungeon_data['hexes']
      : (is_array($dungeon_data['rooms'][$dungeon_data['active_room_id'] ?? '']['hexes'] ?? NULL)
        ? $dungeon_data['rooms'][$dungeon_data['active_room_id'] ?? '']['hexes']
        : []);
    foreach ($hexes as $hex) {
      if (!is_array($hex)
        || (int) ($hex['q'] ?? -999) !== $q
        || (int) ($hex['r'] ?? -999) !== $r) {
        continue;
      }
      $terrain = strtolower((string) (
        $hex['terrain_type']
        ?? $hex['terrain']
        ?? ''
      ));
      return !empty($hex['hazardous'])
        || !empty($hex['is_hazardous'])
        || in_array($terrain, ['hazard', 'hazardous', 'lava', 'void'], TRUE);
    }
    return FALSE;
  }

  /**
   * Decide whether reaction outcomes permit the original action to continue.
   */
  protected function shouldResumeReactionTrigger(array $window): bool {
    $trigger_type = strtolower((string) ($window['trigger']['action']['type'] ?? ''));
    foreach ((array) ($window['actors'] ?? []) as $actor) {
      $result = is_array($actor['result'] ?? NULL) ? $actor['result'] : [];
      if (!empty($result['cancel_trigger'])) {
        return FALSE;
      }
      if ($trigger_type === 'stride'
        && !empty($result['movement_stopped'])) {
        return FALSE;
      }
      if (in_array($trigger_type, ['cast_spell', 'interact'], TRUE)
        && !empty($result['disrupted'])) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Resume the original action after all eligible reactors resolve.
   *
   * @param array<string, mixed>|null $resume
   * @param array<string, mixed> $trigger
   *
   * @return array<string, mixed>|null
   */
  protected function resumeReactionTriggerAction(
    ?array $resume,
    array &$game_state,
    array $trigger
  ): ?array {
    if (!is_array($resume)) {
      return NULL;
    }
    $actor_id = (string) ($resume['actor_id'] ?? '');
    $target_id = is_string($resume['target_id'] ?? NULL) ? $resume['target_id'] : NULL;
    $params = is_array($resume['params'] ?? NULL) ? $resume['params'] : [];
    $dungeon_data = is_array($trigger['action']['dungeon_data'] ?? NULL)
      ? $trigger['action']['dungeon_data']
      : [];
    $campaign_id = (int) ($trigger['campaign_id'] ?? $game_state['campaign_id'] ?? 0);
    return $this->processIntentCore([
      'type' => (string) ($resume['type'] ?? ''),
      'actor' => $actor_id,
      'target' => $target_id,
      'params' => $params,
    ], $game_state, $dungeon_data, $campaign_id);
  }

  /**
   * Execute generic post-reaction packets through existing movement consumers.
   *
   * @return array<int, array<string, mixed>>
   */
  protected function applyPostReactionEffects(
    array $reaction_result,
    array $params,
    array &$game_state
  ): array {
    $results = [];
    $reaction_spell_cast = NULL;
    foreach ((array) ($reaction_result['post_reaction_effects'] ?? []) as $effect) {
      if (strtolower((string) ($effect['effect'] ?? ''))
        === 'pending_roll_fortune') {
        $actor_ref = trim((string) (
          $effect['actor_entity_ref'] ?? ''
        ));
        $check_kind = strtolower(trim((string) (
          $effect['check_kind'] ?? 'check'
        )));
        if ($actor_ref !== '') {
          $game_state['pending_roll_fortune']
            [$actor_ref][$check_kind] = TRUE;
        }
        $results[] = [
          'effect' => 'pending_roll_fortune',
          'actor_entity_ref' => $actor_ref,
          'check_kind' => $check_kind,
        ];
        continue;
      }
      if (strtolower((string) ($effect['effect'] ?? ''))
        === 'cast_reaction_spell') {
        $trigger = is_array($params['_reaction_trigger'] ?? NULL)
          ? $params['_reaction_trigger']
          : [];
        $dungeon_data = is_array($params['_dungeon_data'] ?? NULL)
          ? $params['_dungeon_data']
          : (is_array($trigger['action']['dungeon_data'] ?? NULL)
            ? $trigger['action']['dungeon_data']
            : []);
        $reaction_spell_result = $this->processCastSpell(
          (int) (
            $trigger['encounter_id']
            ?? $game_state['encounter_id']
            ?? 0
          ),
          (string) (
            $params['reaction_actor_id'] ?? $game_state['turn']['entity'] ?? ''
          ),
          (string) ($effect['target_entity_ref'] ?? ''),
          [
            'spell_id' => (string) ($effect['spell_id'] ?? ''),
            'spell_name' => (string) ($effect['spell_id'] ?? ''),
            'action_cost' => 0,
            'selected_targets' => [(string) (
              $effect['target_entity_ref'] ?? ''
            )],
          ] + (is_array($effect['spell_parameters'] ?? NULL)
            ? $effect['spell_parameters']
            : []),
          $game_state,
          $dungeon_data,
          (int) (
            $trigger['campaign_id'] ?? $game_state['campaign_id'] ?? 0
          )
        );
        if (is_array($reaction_spell_result)) {
          $reaction_spell_result['reaction_parameters'] = is_array(
            $effect['reaction_parameters'] ?? NULL
          ) ? $effect['reaction_parameters'] : [];
        }
        $reaction_spell_cast = $reaction_spell_result;
        $results[] = $reaction_spell_result;
        continue;
      }
      if (strtolower((string) ($effect['effect'] ?? ''))
        === 'damage_redirect') {
        if (!is_array($reaction_spell_cast)
          || empty($reaction_spell_cast['cast'])) {
          throw new \RuntimeException(
            'Damage redirect requires a successfully cast reaction spell.'
          );
        }
        $trigger = is_array($params['_reaction_trigger'] ?? NULL)
          ? $params['_reaction_trigger']
          : [];
        $encounter_id = (int) (
          $trigger['encounter_id']
          ?? $game_state['encounter_id']
          ?? 0
        );
        $encounter = $encounter_id > 0
          ? $this->encounterStore->loadEncounter($encounter_id)
          : NULL;
        $target = is_array($encounter)
          ? $this->findEncounterParticipantByEntityId(
            $encounter,
            (string) ($effect['target_entity_ref'] ?? '')
          )
          : NULL;
        $reactor = is_array($encounter)
          ? $this->findEncounterParticipantByEntityId(
            $encounter,
            (string) ($effect['redirect_to_entity_ref'] ?? '')
          )
          : NULL;
        if (!is_array($target) || !is_array($reactor)) {
          throw new \RuntimeException(
            'Damage redirect reaction target or reactor is unavailable.'
          );
        }
        $cast_rank = max(
          1,
          (int) (
            $reaction_spell_cast['cast_at_level']
            ?? $reaction_spell_cast['spell_level']
            ?? 1
          )
        );
        $redirect_amount = min(
          (int) ($effect['damage'] ?? 0),
          max(
            0,
            (int) ($effect['amount'] ?? 0)
            + (max(0, $cast_rank - 1)
              * (int) ($effect['per_rank_amount'] ?? 0))
          )
        );
        if ($redirect_amount <= 0) {
          $results[] = [
            'effect' => 'damage_redirect',
            'redirected_damage' => 0,
          ];
          continue;
        }
        $results[] = [
          'effect' => 'damage_redirect',
          'ally_healing' => $this->hpManager->applyHealing(
            (int) ($target['id'] ?? 0),
            $redirect_amount,
            ['action_id' => 'spell:'
              . (string) ($effect['spell_id'] ?? 'reaction')],
            $encounter_id
          ),
          'reactor_damage' => $this->hpManager->applyDamage(
            (int) ($reactor['id'] ?? 0),
            $redirect_amount,
            (string) ($effect['damage_type'] ?? ''),
            [
              'action_id' => 'spell:'
                . (string) ($effect['spell_id'] ?? 'reaction'),
              'actor_id' => (string) ($effect['redirect_to_entity_ref'] ?? ''),
              'bypass_all_resistance' => !empty(
                $effect['bypass_resistance']
              ),
            ],
            $encounter_id
          ),
        ];
        continue;
      }
      if (strtolower((string) ($effect['effect'] ?? ''))
        === 'damage_reduction') {
        $trigger = is_array($params['_reaction_trigger'] ?? NULL)
          ? $params['_reaction_trigger']
          : [];
        $encounter_id = (int) (
          $trigger['encounter_id']
          ?? $game_state['encounter_id']
          ?? 0
        );
        $target_id = trim((string) (
          $effect['target_entity_ref'] ?? ''
        ));
        $refund = max(
          0,
          min(
            (int) ($effect['amount'] ?? 0),
            (int) ($effect['damage'] ?? 0)
          )
        );
        $encounter = $encounter_id > 0
          ? $this->encounterStore->loadEncounter($encounter_id)
          : NULL;
        $participant = is_array($encounter)
          ? $this->findEncounterParticipantByEntityId(
            $encounter,
            $target_id
          )
          : NULL;
        if (!is_array($participant)) {
          throw new \RuntimeException(
            'Damage-reduction reaction target is unavailable.'
          );
        }
        if ($refund > 0) {
          $results[] = $this->hpManager->applyHealing(
            (int) ($participant['id'] ?? 0),
            $refund,
            ['action_id' => 'reaction:phase_familiar'],
            $encounter_id
          );
        }
        continue;
      }
      if (strtolower((string) ($effect['effect'] ?? ''))
        === 'condition_apply') {
        $results[] = $this->applyReactionConditionEffect(
          $effect,
          $params,
          $game_state
        );
        continue;
      }
      if (strtolower((string) ($effect['effect'] ?? '')) === 'hide') {
        $trigger = is_array($params['_reaction_trigger'] ?? NULL)
          ? $params['_reaction_trigger']
          : [];
        $results[] = $this->applyDimTheLightHideEffect(
          $effect,
          $trigger,
          $game_state
        );
        continue;
      }
      if (!is_array($effect)
        || strtolower((string) ($effect['effect'] ?? '')) !== 'forced_movement') {
        continue;
      }

      $trigger = is_array($params['_reaction_trigger'] ?? NULL)
        ? $params['_reaction_trigger']
        : [];
      $dungeon_data = is_array($params['_dungeon_data'] ?? NULL)
        ? $params['_dungeon_data']
        : (is_array($trigger['action']['dungeon_data'] ?? NULL) ? $trigger['action']['dungeon_data'] : []);
      $encounter_id = (int) (
        $params['encounter_id']
        ?? $trigger['encounter_id']
        ?? 0
      );
      $target_ref = trim((string) ($effect['target_entity_ref'] ?? ''));
      $source_ref = trim((string) ($effect['source_entity_ref'] ?? ''));
      $to_hex = $params['reaction_to_hex'] ?? $params['to_hex'] ?? NULL;
      if ($encounter_id <= 0 || $target_ref === '' || $source_ref === '' || !is_array($to_hex)) {
        throw new \RuntimeException('Post-reaction forced movement requires encounter, source, target, and destination.');
      }
      $encounter = $this->encounterStore->loadEncounter($encounter_id);
      $target = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $target_ref) : NULL;
      $source = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $source_ref) : NULL;
      if (!is_array($target) || !is_array($source) || !$this->movementResolver) {
        throw new \RuntimeException('Post-reaction forced movement participants are unavailable.');
      }
      $from_h3 = strtolower(trim((string) ($target['position_h3'] ?? '')));
      if ($from_h3 === '') {
        throw new \RuntimeException('Post-reaction forced movement target has no H3 position.');
      }
      $destination = [
        'q' => (int) ($to_hex['q'] ?? 0),
        'r' => (int) ($to_hex['r'] ?? 0),
      ];
      $destination_h3 = strtolower(trim((string) (
        $to_hex['target_h3']
        ?? $to_hex['h3_index_res14']
        ?? $to_hex['h3_index']
        ?? ''
      )));
      if ($destination_h3 !== '') {
        $destination['target_h3'] = $destination_h3;
      }
      $from_hex = $this->resolveH3PresentationHex($dungeon_data, $from_h3);
      $distance_ft = $this->movementResolver->distanceFeet($from_hex, $destination);
      $maximum_feet = max(0, (int) ($effect['maximum_feet'] ?? 0));
      if (($effect['maximum_mode'] ?? '') === 'speed') {
        $maximum_feet = max(0, $this->movementResolver->getCreatureSpeed($source, 'land'));
      }
      elseif (($effect['maximum_mode'] ?? '') === 'half_speed') {
        $maximum_feet = max(
          0,
          (int) floor($this->movementResolver->getCreatureSpeed($source, 'land') / 2)
        );
      }
      elseif (($effect['maximum_mode'] ?? '') === 'step') {
        $maximum_feet = 5;
      }
      if ($distance_ft > $maximum_feet) {
        throw new \RuntimeException('Post-reaction forced movement exceeds its configured maximum.');
      }
      if (($effect['destination_constraint'] ?? '') === 'within_source_reach') {
        $source_h3 = strtolower(trim((string) ($source['position_h3'] ?? '')));
        $destination_h3 = strtolower(trim((string) (
          $destination['target_h3'] ?? $destination['h3_index_res14'] ?? $destination['h3_index'] ?? ''
        )));
        if ($source_h3 === '' || $destination_h3 === '') {
          throw new \RuntimeException('Within-source-reach constraint requires source/destination H3 positions.');
        }
        $reach = $this->movementResolver->resolveCreatureReachFeet($source);
        if (H3SpatialHelper::h3GridDistance($source_h3, $destination_h3) * 5 > $reach) {
          throw new \RuntimeException('Post-reaction destination must remain within source reach.');
        }
      }
      $results[] = $this->processStride(
        $encounter_id,
        $target_ref,
        [
          'to_hex' => $destination,
          'is_forced' => TRUE,
          'distance_ft' => $distance_ft,
          'action_cost' => 0,
        ],
        $game_state,
        $dungeon_data,
        (int) ($trigger['campaign_id'] ?? $game_state['campaign_id'] ?? 0)
      );
    }
    return $results;
  }

  /**
   * Runs Dim The Light's free Hide through the standard Hide resolver.
   */
  private function applyDimTheLightHideEffect(
    array $effect,
    array $trigger,
    array &$game_state
  ): array {
    $encounter_id = (int) ($trigger['encounter_id'] ?? 0);
    $actor_id = trim((string) (
      $effect['source_entity_ref'] ?? ''
    ));
    $encounter = $encounter_id > 0
      ? $this->encounterStore->loadEncounter($encounter_id)
      : NULL;
    $actor = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $actor_id
      )
      : NULL;
    if (!is_array($actor)) {
      throw new \RuntimeException(
        'Dim The Light requires an encounter participant actor.'
      );
    }
    $entity = json_decode(
      (string) ($actor['entity_ref'] ?? '{}'),
      TRUE
    );
    $entity = is_array($entity) ? $entity : [];
    $skills = array_merge(
      (array) ($entity['skills'] ?? []),
      (array) ($entity['state']['skills'] ?? []),
      (array) ($entity['state']['character_data']['skills'] ?? [])
    );
    $stealth_bonus = 0;
    foreach ($skills as $key => $value) {
      $name = is_array($value)
        ? (string) ($value['name'] ?? $key)
        : (string) $key;
      if (strtolower($name) !== 'stealth') {
        continue;
      }
      $candidate = is_array($value)
        ? ($value['modifier'] ?? $value['bonus'] ?? 0)
        : $value;
      if (is_numeric($candidate)) {
        $stealth_bonus = (int) $candidate;
      }
    }
    $observer_ids = [];
    $perception_dcs = [];
    foreach ((array) ($encounter['participants'] ?? []) as $observer) {
      $observer_id = trim((string) (
        $observer['entity_id'] ?? ''
      ));
      if (!is_array($observer)
        || $observer_id === ''
        || $observer_id === $actor_id
        || !empty($observer['is_defeated'])) {
        continue;
      }
      $observer_ids[] = $observer_id;
      $observer_entity = json_decode(
        (string) ($observer['entity_ref'] ?? '{}'),
        TRUE
      );
      $observer_entity = is_array($observer_entity)
        ? $observer_entity
        : [];
      $perception_dcs[$observer_id] = 10 + (int) (
        $observer_entity['perception_modifier']
        ?? $observer_entity['perception']
        ?? 5
      );
    }
    $actions_before = (int) (
      $game_state['turn']['actions_remaining'] ?? 0
    );
    $result = $this->routeHideIntentExecution(
      $actor_id,
      [
        'has_concealment' => TRUE,
        'stealth_bonus' => $stealth_bonus,
        'observer_ids' => $observer_ids,
        'perception_dcs' => $perception_dcs,
      ],
      $game_state
    );
    $game_state['turn']['actions_remaining'] = $actions_before;
    $hidden_observers = [];
    foreach ((array) (
      $result['result']['hide_results'] ?? []
    ) as $observer_id => $hide_result) {
      if (($hide_result['visibility'] ?? '') === 'hidden') {
        $hidden_observers[] = (string) $observer_id;
      }
    }
    $game_state['dim_the_light_hidden'][$actor_id] =
      array_values(array_unique($hidden_observers));
    return $result;
  }

  private function consumeReactionFocusPoint(
    string $actor_id,
    array $trigger,
    array $game_state,
    int $campaign_id,
    string $spell_id
  ): void {
    $encounter_id = (int) ($trigger['encounter_id'] ?? 0);
    $encounter = $encounter_id > 0
      ? $this->encounterStore->loadEncounter($encounter_id)
      : NULL;
    $participant = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $actor_id
      )
      : NULL;
    if (!is_array($participant)) {
      throw new \RuntimeException(
        'Reaction focus spell consumption requires a participant.'
      );
    }
    $entity = json_decode(
      (string) ($participant['entity_ref'] ?? '{}'),
      TRUE
    );
    $identity = $this->resolveCanonicalCharacterIdentityFromParticipantEntityRef(
      is_array($entity) ? $entity : [],
      $actor_id
    );
    $character_id = (int) ($identity['character_id'] ?? 0);
    if ($character_id <= 0) {
      throw new \RuntimeException(
        'Reaction focus spell requires canonical actor identity.'
      );
    }
    $this->characterStateService->castSpell(
      $character_id,
      $spell_id,
      0,
      TRUE,
      $campaign_id > 0 ? $campaign_id : NULL,
      is_string($identity['instance_id'] ?? NULL)
        ? $identity['instance_id']
        : NULL
    );
  }

  private function applyReactionConditionEffect(
    array $effect,
    array $params,
    array &$game_state
  ): array {
    $trigger = is_array($params['_reaction_trigger'] ?? NULL)
      ? $params['_reaction_trigger']
      : [];
    $encounter_id = (int) (
      $trigger['encounter_id'] ?? $game_state['encounter_id'] ?? 0
    );
    $target_id = trim((string) ($effect['target_entity_ref'] ?? ''));
    $encounter = $encounter_id > 0
      ? $this->encounterStore->loadEncounter($encounter_id)
      : NULL;
    $target = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $target_id
      )
      : NULL;
    if (!is_array($target)) {
      throw new \RuntimeException(
        'Reaction condition requires a valid encounter target.'
      );
    }
    $condition_id = $this->conditionManager->applyCondition(
      (int) ($target['id'] ?? 0),
      strtolower(trim((string) ($effect['condition'] ?? ''))),
      (int) ($effect['value'] ?? 0),
      'until_trigger',
      'reaction:' . strtolower(trim((string) (
        $params['reaction_type'] ?? 'reaction'
      ))),
      $encounter_id
    );
    if (!is_int($condition_id) || $condition_id <= 0) {
      $condition_id = (int) $condition_id;
    }
    $current_turn_actor = trim((string) (
      $game_state['turn']['entity'] ?? ''
    ));
    if ($current_turn_actor !== '' && $condition_id > 0) {
      $game_state['reaction_condition_expirations']
        [$current_turn_actor][] = [
          'participant_id' => (int) ($target['id'] ?? 0),
          'condition_id' => $condition_id,
          'encounter_id' => $encounter_id,
        ];
    }
    return [
      'effect' => 'condition_apply',
      'target_entity_ref' => $target_id,
      'condition' => (string) ($effect['condition'] ?? ''),
      'condition_id' => $condition_id,
    ];
  }

  /**
   * Apply Wounded Rage after its canonical reaction window resolves.
   */
  protected function applyWoundedRageReaction(
    string $actor_id,
    string $window_id,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): void {
    $actor_index = $this->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
    $encounter = !empty($game_state['encounter_id'])
      ? $this->encounterStore->loadEncounter((int) $game_state['encounter_id'])
      : NULL;
    $participant = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $actor_id)
      : NULL;
    if ($actor_index === NULL || !is_array($participant)) {
      throw new \RuntimeException('Wounded Rage actor state or encounter participant is unavailable.');
    }
    $entity = $dungeon_data['entities'][$actor_index];
    $state = $this->loadCanonicalCharacterState($entity, $campaign_id);
    if (!is_array($state)) {
      throw new \RuntimeException('Wounded Rage canonical actor state is unavailable.');
    }
    $quick_rage = FALSE;
    foreach ((array) ($state['features']['classFeatures'] ?? []) as $feature) {
      $feature_id = strtolower((string) (
        is_array($feature) ? ($feature['id'] ?? $feature['name'] ?? '') : $feature
      ));
      if ($feature_id === 'quick-rage') {
        $quick_rage = TRUE;
        break;
      }
    }
    $state = $this->rageRuntime->enterRage($state, [
      'class' => (string) ($state['basicInfo']['class'] ?? $state['class'] ?? ''),
      'instinct' => (string) (
        $state['subclass']
        ?? $state['basicInfo']['subclass']
        ?? $state['instinct']
        ?? ''
      ),
      'level' => (int) ($state['basicInfo']['level'] ?? $state['level'] ?? 1),
      'temporary_hp' => (int) ($participant['temp_hp'] ?? 0),
      'round' => (int) ($game_state['round'] ?? 0),
      'source_id' => $window_id,
      'quick_rage' => $quick_rage,
    ]);
    $this->hpManager->applyTemporaryHP(
      (int) $participant['id'],
      (int) $state['rage_state']['temp_hp_granted'],
      'wounded-rage',
      (int) $game_state['encounter_id']
    );
    $this->persistCanonicalCharacterState($entity, $campaign_id, $state);
    $dungeon_data['entities'][$actor_index]['state']['rage_state'] = $state['rage_state'];
  }

  /**
   * Apply Perfect Clarity's reroll and mandatory Rage ending.
   *
   * @return array<string, mixed>
   */
  protected function applyPerfectClarityReaction(
    string $actor_id,
    array $reaction_result,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $actor_index = $this->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
    $encounter = !empty($game_state['encounter_id'])
      ? $this->encounterStore->loadEncounter((int) $game_state['encounter_id'])
      : NULL;
    $participant = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $actor_id)
      : NULL;
    if ($actor_index === NULL || !is_array($participant)) {
      throw new \RuntimeException('Perfect Clarity actor state or encounter participant is unavailable.');
    }
    $entity = $dungeon_data['entities'][$actor_index];
    $state = $this->loadCanonicalCharacterState($entity, $campaign_id);
    if (!is_array($state)) {
      throw new \RuntimeException('Perfect Clarity canonical actor state is unavailable.');
    }
    $resolution = $this->rageRuntime->resolveFortuneReroll(
      $state,
      (int) ($reaction_result['original_roll'] ?? 0),
      $this->numberGenerationService->rollPathfinderDie(20),
      (int) ($reaction_result['modifier'] ?? 0),
      [
        'reroll_bonus' => (int) ($reaction_result['reroll_bonus'] ?? 2),
        'now' => time(),
        'round' => (int) ($game_state['round'] ?? 0),
        'current_temporary_hp' => (int) ($participant['temp_hp'] ?? 0),
      ]
    );
    $state = $resolution['character_data'];
    $this->clearSharedRageRecipients(
      (int) $game_state['encounter_id'],
      $actor_id
    );
    $temporary_hp = $this->hpManager->replaceTemporaryHP(
      (int) $participant['id'],
      (int) ($state['rage_state']['temp_hp_after'] ?? 0),
      'perfect-clarity',
      (int) $game_state['encounter_id']
    );
    $this->persistCanonicalCharacterState($entity, $campaign_id, $state);
    $entity_ref = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
    $entity_ref = is_array($entity_ref) ? $entity_ref : [];
    $entity_ref['rage_state'] = $state['rage_state'];
    $this->encounterStore->updateParticipant(
      (int) $participant['id'],
      ['entity_ref' => json_encode($entity_ref, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]
    );
    $dungeon_data['entities'][$actor_index]['state']['rage_state'] = $state['rage_state'];
    return $reaction_result + [
      'selected_total' => $resolution['selected_total'],
      'selected_roll' => $resolution['selected_roll'],
      'selected_reroll' => $resolution['selected_reroll'],
      'rerolled_total' => $resolution['rerolled_total'],
      'temporary_hp' => $temporary_hp,
      'rage_ended' => TRUE,
    ];
  }

  /**
   * Router seam: execute aid-setup intent block with legacy side effects.
   */
  protected function routeAidSetupIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    if (!isset($game_state['turn']['aid_prepared'])) {
      $game_state['turn']['aid_prepared'] = [];
    }
    $aid_skill = $params['skill'] ?? 'generic';
    $game_state['turn']['aid_prepared'][$actor_id][$target_id] = $aid_skill;
    if (!TurnActionPoolService::spend(
      $game_state['turn'],
      'step',
      1
    )) {
      throw new \RuntimeException(
        'Step has no ordinary or restricted action available.'
      );
    }
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && !empty($target_id)) {
      $actor_disposition->applyDispositionEvent(
        $campaign_id,
        (string) $actor_id,
        'aid_setup_prepared',
        sprintf('Encounter aid setup for %s using %s', (string) $target_id, (string) $aid_skill),
        [
          'target_entity_ref' => (string) $target_id,
          'relationship_type' => 'combat',
          'relationship_status' => 'known',
          'skill' => (string) $aid_skill,
          'idempotency_key' => sha1(json_encode([
            'encounter_aid_setup' => TRUE,
            'campaign_id' => $campaign_id,
            'source' => (string) $actor_id,
            'target' => (string) $target_id,
            'skill' => (string) $aid_skill,
            'round' => (int) ($game_state['round'] ?? 0),
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
        ]
      );
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'aid_setup',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['aid_prepared' => TRUE, 'target' => $target_id, 'skill' => $aid_skill]
    );

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'aid_prepared' => TRUE,
        'target' => $target_id,
        'skill' => $aid_skill,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('aid_setup', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'target' => $target_id,
          'skill' => $aid_skill,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute aid intent block with legacy side effects.
   */
  protected function routeAidIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $result = $this->processAid($actor_id, $target_id, $params, $game_state);
    $mutations = $result['mutations'] ?? [];
    $degree = strtolower(trim((string) ($result['degree'] ?? '')));
    $actor_disposition = $this->resolveActorDispositionService();
    if (
      $actor_disposition instanceof ActorDispositionService
      && $campaign_id > 0
      && !empty($actor_id)
      && !empty($target_id)
      && empty($result['error'])
    ) {
      $event_type = match ($degree) {
        'critical_success' => 'aid_critical_success',
        'success' => 'aid_success',
        'failure' => 'aid_failure',
        'critical_failure' => 'aid_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter aid for %s (%s)', (string) $target_id, (string) $degree),
          [
            'target_entity_ref' => (string) $target_id,
            'relationship_type' => 'combat',
            'relationship_status' => 'known',
            'degree' => $degree,
            'aid_bonus' => (int) ($result['aid_bonus'] ?? 0),
            'idempotency_key' => sha1(json_encode([
              'encounter_aid' => TRUE,
              'event_type' => $event_type,
              'campaign_id' => $campaign_id,
              'source' => (string) $actor_id,
              'target' => (string) $target_id,
              'degree' => $degree,
              'aid_bonus' => (int) ($result['aid_bonus'] ?? 0),
              'd20' => (int) ($result['d20'] ?? 0),
              'total' => (int) ($result['total'] ?? 0),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'aid',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'degree' => $result['degree'] ?? NULL,
        'aid_bonus' => $result['aid_bonus'] ?? 0,
        'error' => $result['error'] ?? NULL,
      ]
    );

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => $mutations,
      'events' => [
        GameEventLogger::buildEvent('aid', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'target' => $target_id,
          'degree' => $result['degree'] ?? NULL,
          'aid_bonus' => $result['aid_bonus'] ?? 0,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute hero-point-reroll intent block with legacy side effects.
   */
  protected function routeHeroPointRerollIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state
  ): array {
    $original_roll = (int) ($params['original_roll'] ?? 0);
    $reroll = $this->calculator->heroPointReroll($original_roll);

    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    if ($participant) {
      $entity_ref = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
      $hero_points = max(0, (int) ($entity_ref['hero_points'] ?? 0) - 1);
      $entity_ref['hero_points'] = $hero_points;
      $this->encounterStore->updateParticipant((int) $participant['id'], ['entity_ref' => json_encode($entity_ref)]);
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'hero_point_reroll',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'original_roll' => $original_roll,
        'new_roll' => $reroll['new_roll'] ?? NULL,
        'hero_points_spent' => 1,
      ]
    );

    return [
      'result' => $reroll + [
        'hero_points_spent' => 1,
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ],
      'events' => [
        GameEventLogger::buildEvent('hero_point_reroll', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'original_roll' => $original_roll,
          'new_roll' => $reroll['new_roll'],
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute heroic-recovery-all-points intent block with legacy side effects.
   */
  protected function routeHeroicRecoveryAllPointsIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array &$game_state
  ): array {
    $participant_id = $actor_id;
    if (is_string($participant_id)) {
      $encounter = $this->encounterStore->loadEncounter($encounter_id);
      $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
      $participant_id = $participant ? (int) $participant['id'] : NULL;
    }
    if (!$participant_id) {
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

    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    if ($participant) {
      $entity_ref = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
      $entity_ref['hero_points'] = 0;
      $this->encounterStore->updateParticipant((int) $participant['id'], ['entity_ref' => json_encode($entity_ref)]);
    }

    $result = $this->hpManager->heroicRecoveryAllPoints($participant_id, $encounter_id);
    $state_effect_packets = [];
    if (!empty($result['dying_removed'])) {
      $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
        (string) $actor_id,
        (string) $actor_id,
        'condition',
        'dying',
        'removed',
        0,
        ['encounter_id' => $encounter_id, 'action' => 'heroic_recovery_all_points']
      );
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'heroic_recovery_all_points',
      (string) $actor_id,
      NULL,
      []
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      ['dying_removed' => $result['dying_removed'] ?? FALSE]
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'state_effect_packets' => $state_effect_packets,
      ]),
      'events' => [
        GameEventLogger::buildEvent('heroic_recovery_all_points', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'state_effect_packets' => $state_effect_packets,
          'dying_removed' => $result['dying_removed'] ?? FALSE,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute stand intent block with legacy side effects.
   */
  protected function routeStandIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array &$game_state
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    $state_effect_packets = [];
    if ($participant) {
      $participant_id = (int) $participant['id'];
      foreach ($this->conditionManager->getActiveConditions($participant_id, $encounter_id) as $condition_id => $condition_row) {
        if ($condition_row['condition_type'] === 'prone') {
          $this->conditionManager->removeCondition($participant_id, $condition_id, $encounter_id);
          $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
            (string) $actor_id,
            (string) $actor_id,
            'condition',
            'prone',
            'removed',
            0,
            ['encounter_id' => $encounter_id, 'action' => 'stand']
          );
          break;
        }
      }
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'stand',
      (string) $actor_id,
      NULL,
      []
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      [
        'stood' => TRUE,
      ]
    );
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $this->actionAvailability->completeMindControlledAction(
      (string) $actor_id
    );
    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'stood' => TRUE,
        'state_effect_packets' => $state_effect_packets,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('stand', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'state_effect_packets' => $state_effect_packets,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute drop-prone intent block with legacy side effects.
   */
  protected function routeDropProneIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array &$game_state
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    $state_effect_packets = [];
    if ($participant) {
      $participant_id = (int) $participant['id'];
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        (int) $encounter_id,
        (string) $actor_id,
        [[
          'target' => (string) $actor_id,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => 'prone',
            'value' => 0,
            'duration' => 'persistent',
            'source' => ['action_id' => 'drop_prone'],
          ]],
        ]],
        'drop_prone'
      );
      $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
        (string) $actor_id,
        (string) $actor_id,
        'condition',
        'prone',
        'applied',
        1,
        ['encounter_id' => $encounter_id, 'action' => 'drop_prone']
      );
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'drop_prone',
      (string) $actor_id,
      NULL,
      []
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      [
        'prone' => TRUE,
      ]
    );
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $this->actionAvailability->completeMindControlledAction(
      (string) $actor_id
    );
    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'prone' => TRUE,
        'state_effect_packets' => $state_effect_packets,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('drop_prone', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'state_effect_packets' => $state_effect_packets,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  protected function routeHoldPositionIntentExecution(
    string $actor_id,
    array &$game_state
  ): array {
    if (!TurnActionPoolService::spend(
      $game_state['turn'],
      'hold_position',
      1
    )) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Hold Position requires one action.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $this->actionAvailability->completeMindControlledAction($actor_id);
    return [
      'result' => ['held_position' => TRUE, 'action_cost' => 1],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent(
          'hold_position',
          'encounter',
          $actor_id,
          ['round' => $game_state['round'] ?? NULL]
        ),
      ],
    ];
  }

  /**
   * Router seam: execute step intent block with legacy side effects.
   */
  protected function routeStepIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    if (empty($params['to_hex'])
      && is_array($params['target_hex'] ?? NULL)) {
      $params['to_hex'] = $params['target_hex'];
    }
    if (empty($params['to_hex'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Missing to_hex.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $encounter = $this->encounterStore->loadEncounter((int) $encounter_id);
    $participant = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        (string) $actor_id
      )
      : NULL;
    $movement_policy = is_array($participant)
      && $this->movementResolver
        ? $this->movementResolver->resolveParticipantMovementPolicy(
          $participant,
          []
        )
        : ['ignore_difficult_terrain' => FALSE];
    if ($this->movementResolver
      && $this->movementResolver->isDifficultTerrain(
        $params['to_hex'],
        $dungeon_data
      )
      && empty($movement_policy['ignore_difficult_terrain'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Cannot Step into difficult terrain.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $prepared_active_pool = $this->prepareActiveRestrictedActionPool(
      $actor_id,
      'step',
      $game_state['turn'],
      1
    );
    $move_result = $this->processStride($encounter_id, $actor_id, $params, $game_state, $dungeon_data, $campaign_id);
    if (!empty($move_result['error'])) {
      $this->removePreparedActiveRestrictedActionPool(
        $game_state['turn'],
        $prepared_active_pool
      );
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => (string) $move_result['error']],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $movement_execution_request = $this->requireOptionalContractPayload(
      $move_result['execution_request'] ?? NULL,
      'combat_execution_request',
      CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
      'step.movement.execution_request'
    );
    $movement_packet = $this->requireOptionalContractPayload(
      $move_result['movement_packet'] ?? NULL,
      'movement_resolution',
      CombatResolutionContractService::MOVEMENT_PACKET_CONTRACT_VERSION,
      'step.movement.movement_packet'
    );
    $movement_resolution_envelope = $this->requireOptionalContractPayload(
      $move_result['resolution_envelope'] ?? NULL,
      'combat_resolution_envelope',
      CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
      'step.movement.resolution_envelope'
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'step',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      is_array($movement_packet) ? [$movement_packet] : [],
      [
        'stepped' => TRUE,
        'to_hex' => $params['to_hex'],
      ]
    );
    $mutations = $move_result['mutations'] ?? [];
    if (!TurnActionPoolService::spend(
      $game_state['turn'],
      'step',
      1
    )) {
      throw new \RuntimeException(
        'Step has no ordinary or restricted action available.'
      );
    }
    $this->consumePreparedActiveRestrictedActionPool(
      $actor_id,
      $prepared_active_pool
    );
    $game_state['turn']['last_move_type'] = 'step';

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'stepped' => TRUE,
        'to_hex' => $params['to_hex'],
        'movement_execution_request' => $movement_execution_request,
        'movement_packet' => $movement_packet,
        'movement_resolution_envelope' => $movement_resolution_envelope,
      ],
      'mutations' => $mutations,
      'events' => [
        GameEventLogger::buildEvent('step', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'to' => $params['to_hex'],
          'movement_execution_request' => $movement_execution_request,
          'movement_packet' => $movement_packet,
          'movement_resolution_envelope' => $movement_resolution_envelope,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute crawl intent block with legacy side effects.
   */
  protected function routeCrawlIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    if (empty($params['to_hex'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Missing to_hex.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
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
    $participant_id = (int) $participant['id'];
    if (!$this->conditionManager->hasCondition($participant_id, 'prone', $encounter_id)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Must be prone to Crawl.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    if ((int) ($participant['speed'] ?? 25) < 10) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Speed is too low to Crawl (requires Speed >= 10 ft).'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $move_result = $this->processStride($encounter_id, $actor_id, $params, $game_state, $dungeon_data, $campaign_id);
    if (!empty($move_result['error'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => (string) $move_result['error']],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $movement_execution_request = $this->requireOptionalContractPayload(
      $move_result['execution_request'] ?? NULL,
      'combat_execution_request',
      CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
      'crawl.movement.execution_request'
    );
    $movement_packet = $this->requireOptionalContractPayload(
      $move_result['movement_packet'] ?? NULL,
      'movement_resolution',
      CombatResolutionContractService::MOVEMENT_PACKET_CONTRACT_VERSION,
      'crawl.movement.movement_packet'
    );
    $movement_resolution_envelope = $this->requireOptionalContractPayload(
      $move_result['resolution_envelope'] ?? NULL,
      'combat_resolution_envelope',
      CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
      'crawl.movement.resolution_envelope'
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'crawl',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      is_array($movement_packet) ? [$movement_packet] : [],
      [
        'crawled' => TRUE,
        'to_hex' => $params['to_hex'],
      ]
    );
    $mutations = $move_result['mutations'] ?? [];
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'crawled' => TRUE,
        'to_hex' => $params['to_hex'],
        'movement_execution_request' => $movement_execution_request,
        'movement_packet' => $movement_packet,
        'movement_resolution_envelope' => $movement_resolution_envelope,
      ],
      'mutations' => $mutations,
      'events' => [
        GameEventLogger::buildEvent('crawl', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'to' => $params['to_hex'],
          'movement_execution_request' => $movement_execution_request,
          'movement_packet' => $movement_packet,
          'movement_resolution_envelope' => $movement_resolution_envelope,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute leap intent block with legacy side effects.
   */
  protected function routeLeapIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    if (empty($params['to_hex'])
      && is_array($params['target_hex'] ?? NULL)) {
      $params['to_hex'] = $params['target_hex'];
    }
    if (empty($params['to_hex'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Missing to_hex.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    $leap_speed = (int) ($participant['speed'] ?? 25);
    $max_leap_ft = $leap_speed >= 30 ? 15 : 10;
    if ($this->combatEffectModifier !== NULL) {
      $max_leap_ft = max(
        $max_leap_ft,
        $this->combatEffectModifier->resolveLeapDistance(
          (string) $actor_id
        )
      );
    }
    $max_leap_ft = max(
      $max_leap_ft,
      (int) ($params['max_leap_ft'] ?? 0)
    );
    $params['max_distance_ft_override'] = $max_leap_ft;

    $move_result = $this->processStride($encounter_id, $actor_id, $params, $game_state, $dungeon_data, $campaign_id);
    if (!empty($move_result['error'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => (string) $move_result['error']],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $movement_execution_request = $this->requireOptionalContractPayload(
      $move_result['execution_request'] ?? NULL,
      'combat_execution_request',
      CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
      'leap.movement.execution_request'
    );
    $movement_packet = $this->requireOptionalContractPayload(
      $move_result['movement_packet'] ?? NULL,
      'movement_resolution',
      CombatResolutionContractService::MOVEMENT_PACKET_CONTRACT_VERSION,
      'leap.movement.movement_packet'
    );
    $movement_resolution_envelope = $this->requireOptionalContractPayload(
      $move_result['resolution_envelope'] ?? NULL,
      'combat_resolution_envelope',
      CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
      'leap.movement.resolution_envelope'
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'leap',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      is_array($movement_packet) ? [$movement_packet] : [],
      [
        'leaped' => TRUE,
        'to_hex' => $params['to_hex'],
        'max_leap_ft' => $max_leap_ft,
      ]
    );
    $mutations = $move_result['mutations'] ?? [];
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'leaped' => TRUE,
        'to_hex' => $params['to_hex'],
        'max_leap_ft' => $max_leap_ft,
        'movement_execution_request' => $movement_execution_request,
        'movement_packet' => $movement_packet,
        'movement_resolution_envelope' => $movement_resolution_envelope,
      ],
      'mutations' => $mutations,
      'events' => [
        GameEventLogger::buildEvent('leap', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'to' => $params['to_hex'],
          'movement_execution_request' => $movement_execution_request,
          'movement_packet' => $movement_packet,
          'movement_resolution_envelope' => $movement_resolution_envelope,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute arrest-fall intent block with legacy side effects.
   */
  protected function routeArrestFallIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    if (($game_state['turn']['reaction_available'] ?? TRUE) === FALSE) {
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
    if (empty($entity_data['fly_speed'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Arrest a Fall requires fly Speed.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $acrobatics_bonus = (int) ($params['acrobatics_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $acrobatics_bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, 15, $d20);
    $feet_fallen = (int) ($params['feet_fallen'] ?? 0);
    $fall_damage = 0;
    if ($degree === 'failure') {
      $fall_damage = (int) floor($feet_fallen / 2);
    }
    elseif ($degree === 'critical_failure') {
      $fall_damage = (int) ceil($feet_fallen / 20) * 10;
    }

    $game_state['turn']['reaction_available'] = FALSE;
    $reaction_packet = $this->unifiedReactionEngine->buildReactionResolutionPacket(
      (string) $actor_id,
      (string) $actor_id,
      'arrest_fall',
      $fall_damage > 0 ? 'partial' : 'resolved',
      ['encounter_id' => $encounter_id, 'degree' => $degree]
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'arrest_fall',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = [
      'arrest_fall' => TRUE,
      'degree' => $degree,
      'fall_damage' => $fall_damage,
      'roll' => $d20,
      'total' => $total,
    ];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [$reaction_packet],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'reaction_packet' => $reaction_packet,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('arrest_fall', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'reaction_packet' => $reaction_packet,
          'degree' => $degree,
          'fall_damage' => $fall_damage,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute grab-edge intent block with legacy side effects.
   */
  protected function routeGrabEdgeIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    if (($game_state['turn']['reaction_available'] ?? TRUE) === FALSE) {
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

    $reflex_bonus = (int) ($params['reflex_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $reflex_bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, 15, $d20);
    $grabbed = in_array($degree, ['critical_success', 'success'], TRUE);

    if ($grabbed) {
      $encounter = $this->encounterStore->loadEncounter($encounter_id);
      $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
      if ($participant) {
        $entity_data = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
        $entity_data['clinging'] = TRUE;
        $this->encounterStore->updateParticipant((int) $participant['id'], ['entity_ref' => json_encode($entity_data)]);
      }
    }

    $game_state['turn']['reaction_available'] = FALSE;
    $reaction_packet = $this->unifiedReactionEngine->buildReactionResolutionPacket(
      (string) $actor_id,
      (string) $actor_id,
      'grab_edge',
      $grabbed ? 'resolved' : 'failed',
      ['encounter_id' => $encounter_id, 'degree' => $degree]
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'grab_edge',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = [
      'grab_edge' => TRUE,
      'degree' => $degree,
      'grabbed' => $grabbed,
      'roll' => $d20,
      'total' => $total,
    ];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [$reaction_packet],
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'reaction_packet' => $reaction_packet,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('grab_edge', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'reaction_packet' => $reaction_packet,
          'degree' => $degree,
          'grabbed' => $grabbed,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Adapt a direct Shield Block intent to the canonical reaction engine.
   */
  protected function routeShieldBlockIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state
  ): array {
    if (($game_state['turn']['reaction_available'] ?? TRUE) === FALSE) {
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
    $feature_ids = array_map(
      static fn(mixed $feature): string => strtolower(str_replace('_', '-', (string) (is_array($feature) ? ($feature['id'] ?? $feature['name'] ?? '') : $feature))),
      array_merge(
        (array) ($entity_data['class_features'] ?? []),
        (array) ($entity_data['classFeatures'] ?? []),
        (array) ($entity_data['features']['classFeatures'] ?? []),
        (array) ($entity_data['features']['feats'] ?? []),
        (array) ($entity_data['feats'] ?? []),
        (array) ($entity_data['abilities'] ?? [])
      )
    );
    if (!in_array('shield-block', $feature_ids, TRUE)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Character does not have the Shield Block feat.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    if (empty($entity_data['shield_raised'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Shield must be raised to use Shield Block.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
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

    $reaction_result = $this->reactionWindow->executeReaction(
      (int) ($participant['id'] ?? 0),
      'shield_block',
      $params + [
        'type' => 'damage',
        'target_id' => (int) ($participant['id'] ?? 0),
        'damage_type' => (string) ($params['damage_type'] ?? 'physical'),
      ],
      (int) $encounter_id
    );
    if (!empty($reaction_result['error'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => $reaction_result,
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $incoming_damage = (int) ($reaction_result['damage_blocked'] ?? 0)
      + (int) ($reaction_result['damage_to_participant'] ?? 0);
    $entity_takes = (int) ($reaction_result['damage_to_participant'] ?? 0);
    $shield_takes = (int) ($reaction_result['damage_to_shield'] ?? 0);

    $game_state['turn']['reaction_available'] = FALSE;
    $result = $reaction_result + [
      'shield_block' => TRUE,
      'incoming_damage' => $incoming_damage,
      'hardness' => (int) ($shield['hardness'] ?? 0),
      'entity_damage' => $entity_takes,
      'shield_damage' => $shield_takes,
    ];
    $reaction_packet = $this->unifiedReactionEngine->buildReactionResolutionPacket(
      (string) $actor_id,
      is_string($target_id) && trim($target_id) !== '' ? (string) $target_id : (string) $actor_id,
      'shield_block',
      'resolved',
      ['encounter_id' => $encounter_id, 'entity_damage' => $entity_takes, 'shield_damage' => $shield_takes]
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'shield_block',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [$reaction_packet],
      $result
    );

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'reaction_packet' => $reaction_packet,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('shield_block', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'reaction_packet' => $reaction_packet,
          'entity_damage' => $entity_takes,
          'shield_damage' => $shield_takes,
          'shield_broken' => !empty($reaction_result['shield_broke']),
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Adapt a direct Reactive Strike intent to the canonical reaction engine.
   */
  protected function routeReactiveStrikeIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state
  ): array {
    if (($game_state['turn']['reaction_available'] ?? TRUE) === FALSE) {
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
    $class_features = array_map(
      static fn(mixed $feature): string => strtolower(str_replace('_', '-', (string) (is_array($feature) ? ($feature['id'] ?? $feature['name'] ?? '') : $feature))),
      array_merge(
        (array) ($entity_data['class_features'] ?? []),
        (array) ($entity_data['classFeatures'] ?? []),
        (array) ($entity_data['features']['classFeatures'] ?? [])
      )
    );
    if (!in_array('reactive-strike', $class_features, TRUE)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Character does not have Reactive Strike class feature.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    if (!$target_id) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'target required for Reactive Strike.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $target_participant = $this->findEncounterParticipantByEntityId($encounter, $target_id);
    if (!$target_participant) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Reactive Strike target participant not found.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $trigger_type = strtolower(trim((string) ($params['trigger_type'] ?? '')));
    $trigger_traits = array_values(array_unique(array_filter(array_map(
      static fn(mixed $trait): string => strtolower(trim((string) $trait)),
      (array) ($params['trigger_traits'] ?? ($trigger_type !== '' ? [$trigger_type] : []))
    ))));
    $strike_result = $this->reactionWindow->executeReaction(
      (int) ($participant['id'] ?? 0),
      'reactive_strike',
      array_merge($params, [
        'actor_id' => (int) ($target_participant['id'] ?? 0),
        'target_id' => (int) ($participant['id'] ?? 0),
        'type' => (($params['attack_type'] ?? '') === 'ranged') ? 'ranged_strike' : 'move',
        'attack_type' => (string) ($params['attack_type'] ?? 'melee'),
        'traits' => $trigger_traits,
      ]),
      (int) $encounter_id
    );
    if (!empty($strike_result['error'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => $strike_result,
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $disrupted = !empty($strike_result['disrupted']);
    $game_state['turn']['reaction_available'] = FALSE;
    $reaction_packet = $this->unifiedReactionEngine->buildReactionResolutionPacket(
      (string) $actor_id,
      (string) $target_id,
      'reactive_strike',
      $disrupted ? 'disrupted' : 'resolved',
      ['encounter_id' => $encounter_id, 'trigger_type' => $trigger_type]
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'reactive_strike',
      (string) $actor_id,
      (string) $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [$reaction_packet],
      [
        'degree' => $strike_result['degree'] ?? NULL,
        'damage' => $strike_result['damage'] ?? NULL,
        'disrupted' => $disrupted,
      ]
    );
    $result = array_merge($strike_result, [
      'execution_request' => $execution_request,
      'resolution_envelope' => $resolution_envelope,
      'reaction_packet' => $reaction_packet,
      'reactive_strike' => TRUE,
      'disrupted' => $disrupted,
    ]);

    return [
      'result' => $result,
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('reactive_strike', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'reaction_packet' => $reaction_packet,
          'target' => $target_id,
          'degree' => $strike_result['degree'] ?? NULL,
          'damage' => $strike_result['damage'] ?? NULL,
          'disrupted' => $disrupted,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute balance intent block with legacy side effects.
   */
  protected function routeBalanceIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $dc = (int) ($params['dc'] ?? 15);
    $acrobatics = (int) ($params['acrobatics_bonus'] ?? $params['skill_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $acrobatics;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $balanced = in_array($degree, ['success', 'critical_success'], TRUE);
    $state_effect_packets = [];
    if ($degree === 'critical_failure' || $degree === 'failure') {
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        (int) $encounter_id,
        (string) $actor_id,
        [[
          'target' => (string) $actor_id,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => 'flat_footed',
            'value' => 0,
            'duration' => ['remaining_attacks' => PHP_INT_MAX],
            'source' => ['action_id' => 'balance_fail'],
          ]],
        ]],
        'balance'
      );
      $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
        (string) $actor_id,
        (string) $actor_id,
        'condition',
        'flat_footed',
        'applied',
        0,
        ['encounter_id' => $encounter_id, 'action' => 'balance', 'degree' => $degree]
      );
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 3) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'balance',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['balanced' => $balanced, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      $result
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'state_effect_packets' => $state_effect_packets,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('balance', 'encounter', $actor_id, array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'state_effect_packets' => $state_effect_packets,
        ])),
      ],
    ];
  }

  /**
   * Router seam: execute tumble-through intent block with legacy side effects.
   */
  protected function routeTumbleThroughIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $target_ref = $params['target_id'] ?? '';
    $dc = (int) ($params['dc'] ?? 15);
    $acrobatics = (int) ($params['acrobatics_bonus'] ?? $params['skill_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $acrobatics;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $passed_through = in_array($degree, ['success', 'critical_success'], TRUE);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 3) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'tumble_through',
      (string) $actor_id,
      $target_ref !== '' ? (string) $target_ref : NULL,
      $params
    );
    $result = ['passed_through' => $passed_through, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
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
        GameEventLogger::buildEvent('tumble_through', 'encounter', $actor_id, array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
        ]), NULL, $target_ref),
      ],
    ];
  }

  /**
   * Router seam: execute maneuver-in-flight intent block with legacy side effects.
   */
  protected function routeManeuverInFlightIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $dc = (int) ($params['dc'] ?? 15);
    $acrobatics = (int) ($params['acrobatics_bonus'] ?? $params['skill_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $acrobatics;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $maneuvered = in_array($degree, ['success', 'critical_success'], TRUE);
    if ($degree === 'critical_failure') {
      $game_state['encounter_state'][$actor_id . '_falling'] = TRUE;
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 3) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'maneuver_in_flight',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['maneuvered' => $maneuvered, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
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
        GameEventLogger::buildEvent('maneuver_in_flight', 'encounter', $actor_id, array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
        ])),
      ],
    ];
  }

  /**
   * Router seam: execute feint intent block with legacy side effects.
   */
  protected function routeFeintIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $target_ref = $params['target_id'] ?? $target_id ?? '';
    $dc = (int) ($params['dc'] ?? 15);
    $encounter = $this->encounterStore->loadEncounter((int) $encounter_id);
    $actor_participant = $encounter
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        (string) $actor_id
      )
      : NULL;
    $actor_state = $actor_participant
      ? json_decode(
        (string) ($actor_participant['entity_ref'] ?? '{}'),
        TRUE
      )
      : [];
    $actor_state = is_array($actor_state) ? $actor_state : [];
    $deception = (int) ($params['deception_bonus'] ?? $params['skill_bonus'] ?? 0)
      + $this->resolveSwashbucklerPanacheCheck(
        $encounter_id,
        $actor_id,
        'feint'
      );
    if ($this->combatEffectModifier !== NULL && $actor_id !== NULL) {
      $deception += (int) (
        $this->combatEffectModifier->resolve(
          $actor_id,
          'skill:deception'
        )['value'] ?? 0
      );
      $skills = is_array($actor_state['skills'] ?? NULL)
        ? $actor_state['skills']
        : [];
      $deception_rank = (string) ($skills['deception'] ?? '');
      if ($deception_rank === '') {
        $trained = array_map(
          'strtolower',
          array_map('strval', (array) (
            $actor_state['trained_skills'] ?? []
          ))
        );
        $deception_rank = in_array('deception', $trained, TRUE)
          ? 'trained'
          : 'untrained';
      }
      $deception += $this->combatEffectModifier
        ->resolveActionPolicy(
          $actor_id,
          'feint',
          $deception_rank,
          max(1, (int) (
            $actor_state['basicInfo']['level']
            ?? $actor_state['level']
            ?? 1
          ))
        )['proficiency_bonus'];
    }
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $deception;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $feinted = FALSE;
    $state_effect_packets = [];
    if ($degree === 'critical_success') {
      $feinted = TRUE;
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        (int) $encounter_id,
        (string) $actor_id,
        [[
          'target' => (string) $target_ref,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => 'flat_footed',
            'value' => 0,
            'duration' => ['remaining_attacks' => PHP_INT_MAX],
            'source' => ['action_id' => 'feint_crit'],
          ]],
        ]],
        'feint'
      );
      $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
        (string) $actor_id,
        (string) $target_ref,
        'condition',
        'flat_footed',
        'applied',
        0,
        ['encounter_id' => $encounter_id, 'action' => 'feint', 'degree' => $degree]
      );
    }
    elseif ($degree === 'success') {
      $feinted = TRUE;
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        (int) $encounter_id,
        (string) $actor_id,
        [[
          'target' => (string) $target_ref,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => 'flat_footed',
            'value' => 0,
            'duration' => ['remaining_attacks' => 1],
            'source' => ['action_id' => 'feint'],
          ]],
        ]],
        'feint'
      );
      $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
        (string) $actor_id,
        (string) $target_ref,
        'condition',
        'flat_footed',
        'applied',
        0,
        ['encounter_id' => $encounter_id, 'action' => 'feint', 'degree' => $degree]
      );
    }
    $goading = $actor_state['features']['featEffects']['feat_overrides']['goading-feint'] ?? NULL;
    $target_participant = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, (string) $target_ref)
      : NULL;
    if ($feinted && is_array($goading) && is_array($target_participant)) {
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        (int) $encounter_id,
        (string) $actor_id,
        [[
          'target' => (string) $target_ref,
          'mutations' => [[
            'kind' => 'modifier_effect',
            'definition_id' => 'goading-feint:' . (string) $actor_id,
            'stats' => ['attack'],
            'value' => -2,
            'modifier_type' => 'circumstance',
            'against_entity_ref' => (string) $actor_id,
            'duration' => [
              'type' => 'rounds',
              'remaining' => 1,
            ],
          ]],
        ]],
        'goading-feint'
      );
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 3) - 2);
    $result = ['feinted' => $feinted, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'feint',
      (string) $actor_id,
      $target_ref !== '' ? (string) $target_ref : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      $result
    );
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && $target_ref !== '') {
      $event_type = match ($degree) {
        'critical_success' => 'deception_critical_success',
        'success' => 'deception_success',
        'failure' => 'deception_failure',
        'critical_failure' => 'deception_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter feint against %s (%s)', (string) $target_ref, (string) $degree),
          [
            'target_entity_ref' => (string) $target_ref,
            'relationship_type' => 'combat',
            'relationship_status' => 'known',
            'degree' => $degree,
            'idempotency_key' => sha1(json_encode([
              'encounter_feint' => TRUE,
              'encounter_id' => $encounter_id,
              'event_type' => $event_type,
              'source' => (string) $actor_id,
              'target' => (string) $target_ref,
              'degree' => $degree,
              'roll' => $total,
              'dc' => $dc,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }
    $this->resolveSwashbucklerPanacheCheck(
      $encounter_id,
      $actor_id,
      'feint',
      $degree
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'state_effect_packets' => $state_effect_packets,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('feint', 'encounter', $actor_id, array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'state_effect_packets' => $state_effect_packets,
        ]), NULL, $target_ref),
      ],
    ];
  }

  /**
   * Router seam: execute create-diversion intent block with legacy side effects.
   */
  protected function routeCreateDiversionIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $target_ref = $params['target_id'] ?? $target_id ?? '';
    $dc = (int) ($params['dc'] ?? 15);
    $deception = (int) ($params['deception_bonus'] ?? $params['skill_bonus'] ?? 0)
      + $this->resolveSwashbucklerPanacheCheck(
        $encounter_id,
        $actor_id,
        'create-a-diversion'
      );
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $deception;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $diverted = in_array($degree, ['success', 'critical_success'], TRUE);
    if ($diverted) {
      $game_state['encounter_state'][$actor_id . '_created_diversion'] = TRUE;
    }
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 3) - 1);
    $result = ['diverted' => $diverted, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'create_diversion',
      (string) $actor_id,
      $target_ref !== '' ? (string) $target_ref : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id)) {
      $event_type = match ($degree) {
        'critical_success' => 'deception_critical_success',
        'success' => 'deception_success',
        'failure' => 'deception_failure',
        'critical_failure' => 'deception_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter create diversion%s (%s)', $target_ref !== '' ? ' against ' . $target_ref : '', (string) $degree),
          [
            'target_entity_ref' => (string) $target_ref,
            'relationship_type' => 'conversation',
            'relationship_status' => 'known',
            'degree' => $degree,
            'idempotency_key' => sha1(json_encode([
              'encounter_create_diversion' => TRUE,
              'encounter_id' => $encounter_id,
              'event_type' => $event_type,
              'source' => (string) $actor_id,
              'target' => (string) $target_ref,
              'degree' => $degree,
              'roll' => $total,
              'dc' => $dc,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }
    $this->resolveSwashbucklerPanacheCheck(
      $encounter_id,
      $actor_id,
      'create-a-diversion',
      $degree
    );
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('create_diversion', 'encounter', $actor_id, array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
        ])),
      ],
    ];
  }

  /**
   * Router seam: execute request intent block with legacy side effects.
   */
  protected function routeRequestIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $target_ref = $params['target_id'] ?? '';
    $base_dc = (int) ($params['dc'] ?? 15);
    $dc_context = $this->applyNpcAttitudeToSocialDc($base_dc, $params, $target_id ?: $target_ref, $campaign_id);
    $dc = $dc_context['dc'];
    $diplomacy = (int) ($params['diplomacy_bonus'] ?? $params['skill_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $diplomacy;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $granted = in_array($degree, ['success', 'critical_success'], TRUE);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 3) - 1);
    $result = [
      'granted' => $granted,
      'degree' => $degree,
      'roll' => $total,
      'dc' => $dc,
      'base_dc' => $base_dc,
      'attitude_dc_delta' => $dc_context['delta'],
    ];
    if ($dc_context['attitude'] !== NULL) {
      $result['npc_attitude'] = $dc_context['attitude'];
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'request',
      (string) $actor_id,
      $target_ref !== '' ? (string) $target_ref : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && $target_ref !== '') {
      $event_type = match ($degree) {
        'critical_success' => 'diplomacy_critical_success',
        'success' => 'diplomacy_success',
        'failure', 'critical_failure' => 'diplomacy_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter request against %s (%s)', (string) $target_ref, (string) $degree),
          [
            'target_entity_ref' => (string) $target_ref,
            'relationship_type' => 'conversation',
            'relationship_status' => 'known',
            'degree' => $degree,
            'idempotency_key' => sha1(json_encode([
              'encounter_request' => TRUE,
              'event_type' => $event_type,
              'campaign_id' => $campaign_id,
              'source' => (string) $actor_id,
              'target' => (string) $target_ref,
              'degree' => $degree,
              'roll' => $total,
              'dc' => $dc,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('request', 'encounter', $actor_id, array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
        ]), NULL, $target_ref),
      ],
    ];
  }

  /**
   * Router seam: execute demoralize intent block with legacy side effects.
   */
  protected function routeDemoralizeIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $target_ref = $params['target_id'] ?? '';
    $base_dc = (int) ($params['dc'] ?? 15);
    $dc_context = $this->applyNpcAttitudeToSocialDc($base_dc, $params, $target_id ?: $target_ref, $campaign_id);
    $dc = $dc_context['dc'];
    $intimidation = (int) ($params['intimidation_bonus'] ?? $params['skill_bonus'] ?? 0)
      + $this->resolveSwashbucklerPanacheCheck(
        $encounter_id,
        $actor_id,
        'demoralize'
      );
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $intimidation;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $immune_key = 'demoralize_immune_' . $target_ref . '_' . $actor_id;
    $immune = !empty($game_state['encounter_state'][$immune_key]);
    $demoralized = FALSE;
    $state_effect_packets = [];
    if (!$immune) {
      $game_state['encounter_state'][$immune_key] = TRUE;
      if ($degree === 'critical_success') {
        $demoralized = TRUE;
        $this->encounterActionExecutor->applyParticipantMutationBatch(
          (int) $encounter_id,
          (string) $actor_id,
          [[
            'target' => (string) $target_ref,
            'mutations' => [[
              'kind' => 'condition_apply',
              'condition' => 'frightened',
              'value' => 2,
              'duration' => [],
              'source' => ['action_id' => 'demoralize_crit'],
            ]],
          ]],
          'demoralize'
        );
        $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
          (string) $actor_id,
          (string) $target_ref,
          'condition',
          'frightened',
          'applied',
          2,
          ['encounter_id' => $encounter_id, 'action' => 'demoralize', 'degree' => $degree]
        );
      }
      elseif ($degree === 'success') {
        $demoralized = TRUE;
        $this->encounterActionExecutor->applyParticipantMutationBatch(
          (int) $encounter_id,
          (string) $actor_id,
          [[
            'target' => (string) $target_ref,
            'mutations' => [[
              'kind' => 'condition_apply',
              'condition' => 'frightened',
              'value' => 1,
              'duration' => [],
              'source' => ['action_id' => 'demoralize'],
            ]],
          ]],
          'demoralize'
        );
        $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
          (string) $actor_id,
          (string) $target_ref,
          'condition',
          'frightened',
          'applied',
          1,
          ['encounter_id' => $encounter_id, 'action' => 'demoralize', 'degree' => $degree]
        );
      }
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 3) - 1);
    $result = [
      'demoralized' => $demoralized,
      'immune' => $immune,
      'degree' => $degree,
      'roll' => $total,
      'dc' => $dc,
      'base_dc' => $base_dc,
      'attitude_dc_delta' => $dc_context['delta'],
    ];
    if ($dc_context['attitude'] !== NULL) {
      $result['npc_attitude'] = $dc_context['attitude'];
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'demoralize',
      (string) $actor_id,
      $target_ref !== '' ? (string) $target_ref : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      $result
    );
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && $target_ref !== '' && !$immune) {
      $event_type = match ($degree) {
        'critical_success' => 'intimidation_critical_success',
        'success' => 'intimidation_success',
        'failure' => 'intimidation_failure',
        'critical_failure' => 'intimidation_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter demoralize against %s (%s)', (string) $target_ref, (string) $degree),
          [
            'target_entity_ref' => (string) $target_ref,
            'relationship_type' => 'combat',
            'relationship_status' => 'known',
            'degree' => $degree,
            'idempotency_key' => sha1(json_encode([
              'encounter_id' => $encounter_id,
              'event_type' => $event_type,
              'source' => (string) $actor_id,
              'target' => (string) $target_ref,
              'degree' => $degree,
              'roll' => $total,
              'dc' => $dc,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }
    $this->resolveSwashbucklerPanacheCheck(
      $encounter_id,
      $actor_id,
      'demoralize',
      $degree
    );

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'state_effect_packets' => $state_effect_packets,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('demoralize', 'encounter', $actor_id, array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'state_effect_packets' => $state_effect_packets,
        ]), NULL, $target_ref),
      ],
    ];
  }

  /**
   * Router seam: execute command-animal intent block with legacy side effects.
   */
  protected function routeCommandAnimalIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $target_ref = $params['target_id'] ?? $target_id ?? $actor_id;
    $dc = (int) ($params['dc'] ?? 15);
    if (!empty($params['is_trained_companion'])) {
      $dc -= 5;
    }
    $nature = (int) ($params['nature_bonus'] ?? $params['skill_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $nature;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $obeyed = in_array($degree, ['success', 'critical_success'], TRUE);
    if ($degree === 'critical_failure') {
      $game_state['encounter_state']['animal_panicked_' . $target_ref] = TRUE;
    }
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 3) - 1);
    $result = ['obeyed' => $obeyed, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'command_animal',
      (string) $actor_id,
      $target_ref !== '' ? (string) $target_ref : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && $target_ref !== '') {
      $event_type = match ($degree) {
        'critical_success' => 'command_animal_critical_success',
        'success' => 'command_animal_success',
        'failure' => 'command_animal_failure',
        'critical_failure' => 'command_animal_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter command animal for %s (%s)', (string) $target_ref, (string) $degree),
          [
            'target_entity_ref' => (string) $target_ref,
            'relationship_type' => 'companion',
            'relationship_status' => 'known',
            'degree' => $degree,
            'idempotency_key' => sha1(json_encode([
              'encounter_command_animal' => TRUE,
              'event_type' => $event_type,
              'campaign_id' => $campaign_id,
              'source' => (string) $actor_id,
              'target' => (string) $target_ref,
              'degree' => $degree,
              'roll' => $total,
              'dc' => $dc,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('command_animal', 'encounter', $actor_id, array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
        ]), NULL, $target_ref),
      ],
    ];
  }

  /**
   * Router seam: execute perform intent block with legacy side effects.
   */
  protected function routeShareInfectiousEnthusiasm(
    ?string $actor_id,
    ?string $source_actor_id,
    array $params,
    array &$game_state,
    array $dungeon_data,
    int $campaign_id
  ): array {
    if ($actor_id === NULL || $source_actor_id === NULL) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => [
            'error' =>
              'Catch Enthusiasm requires selecting the caster who offered it.',
          ],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $encounter_id = (int) ($game_state['encounter_id'] ?? 0);
    $encounter = $encounter_id > 0
      ? $this->encounterStore->loadEncounter($encounter_id)
      : NULL;
    $actor = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $actor_id
      )
      : NULL;
    $source = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $source_actor_id
      )
      : NULL;
    if (!is_array($actor) || !is_array($source)) {
      throw new \RuntimeException(
        'Catch Enthusiasm requires canonical ally and caster participants.'
      );
    }
    // The existing offer is itself the canonical proof that this ally
    // observed the cast within 30 ft. Do not re-test current distance.
    if ($this->combatEffectModifier === NULL) {
      throw new \RuntimeException(
        'Catch Enthusiasm requires the canonical effect modifier service.'
      );
    }
    $claimed = $this->combatEffectModifier->claimObservedEffect(
      $actor_id,
      'spell-infectious-enthusiasm-offer',
      [
        'campaign_id' => $campaign_id,
        'encounter_id' => $encounter_id,
        'action_id' => 'share_infectious_enthusiasm',
        'source_actor_id' => $source_actor_id,
        'participant_id' => (int) ($actor['id'] ?? 0),
      ]
    );
    $game_state['turn']['actions_remaining'] = max(
      0,
      (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
    );
    $execution_request = $this->combatResolutionContractService
      ->buildCombatExecutionRequest(
        'share_infectious_enthusiasm',
        $actor_id,
        $source_actor_id,
        $params
      );
    $resolution_envelope = $this->combatResolutionContractService
      ->buildResolutionEnvelope(
        $execution_request,
        [],
        $claimed
      );
    return [
      'result' => [
        'shared' => TRUE,
        'source_actor_id' => $source_actor_id,
        'definition_id' => (string) $claimed['definition_id'],
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent(
          'share_infectious_enthusiasm',
          'encounter',
          $actor_id,
          [
            'execution_request' => $execution_request,
            'resolution_envelope' => $resolution_envelope,
          ],
          NULL,
          $source_actor_id
        ),
      ],
    ];
  }

  protected function routePerformIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $target_ref = $params['target_id'] ?? $target_id ?? '';
    $dc = (int) ($params['dc'] ?? 15);
    $performance = (int) ($params['performance_bonus'] ?? $params['skill_bonus'] ?? 0);
    $performance += $this->resolveSharedSkillCheckBonus(
      $actor_id,
      'performance',
      [
        'against_entity_ref' => (string) $target_ref,
        'subject_observed_cast' => !empty(
          $params['subject_observed_cast']
        ),
        'traits' => !empty(
          $params['related_to_diabolic_edict']
        ) ? ['diabolic_edict_task'] : [],
      ]
    );
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $performance;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $entertained = in_array($degree, ['success', 'critical_success'], TRUE);
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 3) - 1);
    $result = ['entertained' => $entertained, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'perform',
      (string) $actor_id,
      $target_ref !== '' ? (string) $target_ref : NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id)) {
      $event_type = match ($degree) {
        'critical_success' => 'perform_critical_success',
        'success' => 'perform_success',
        'failure' => 'perform_failure',
        'critical_failure' => 'perform_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter perform%s (%s)', $target_ref !== '' ? ' for ' . $target_ref : '', (string) $degree),
          [
            'target_entity_ref' => (string) $target_ref,
            'relationship_type' => 'conversation',
            'relationship_status' => 'known',
            'degree' => $degree,
            'idempotency_key' => sha1(json_encode([
              'encounter_perform' => TRUE,
              'event_type' => $event_type,
              'campaign_id' => $campaign_id,
              'source' => (string) $actor_id,
              'target' => (string) $target_ref,
              'degree' => $degree,
              'roll' => $total,
              'dc' => $dc,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }
    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('perform', 'encounter', $actor_id, array_merge($result, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
        ]), NULL, $target_ref !== '' ? $target_ref : NULL),
      ],
    ];
  }

  /**
   * Router seam: execute escape intent block with legacy side effects.
   */
  protected function routeEscapeIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $result = $this->processEscape($encounter_id, $actor_id, $params, $game_state);
    $mutations = $result['mutations'] ?? [];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'escape',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'degree' => $result['degree'] ?? NULL,
        'escaped' => $result['escaped'] ?? NULL,
      ]
    );
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    return [
      'result' => array_merge((array) $result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => $mutations,
      'events' => [
        GameEventLogger::buildEvent('escape', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'degree' => $result['degree'] ?? NULL,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute seek intent block with legacy side effects.
   */
  protected function routeSeekIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $result = $this->processSeek($encounter_id, $actor_id, $params, $game_state);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'seek',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['seek' => TRUE]
    );
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    return [
      'result' => array_merge((array) $result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('seek', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute search intent block with legacy side effects.
   */
  protected function routeSearchIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    if (!$this->explorationPhaseHandler) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => 'Room search handler is unavailable.'],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }

    $search_result = $this->explorationPhaseHandler->processSearch($actor_id, $params, $game_state, $dungeon_data, $campaign_id);
    $mechanical_result = $search_result;
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'search',
      (string) $actor_id,
      NULL,
      $params
    );
    $mutations = $search_result['mutations'] ?? [];
    $narration = $search_result['narration'] ?? NULL;
    $resolved_room_id = trim((string) (
      $params['room_id']
      ?? $dungeon_data['active_room_id']
      ?? $game_state['encounter_context']['room_id']
      ?? ''
    ));
    if (!empty($game_state['turn'])) {
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    }

    $events = [];
    $public_discoveries = $this->buildPublicSearchDiscoveries($search_result['discoveries'] ?? []);
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'search' => TRUE,
        'discoveries_count' => count($public_discoveries),
        'room_id' => $resolved_room_id !== '' ? $resolved_room_id : NULL,
      ]
    );
    if ($public_discoveries !== [] || (is_string($narration) && trim($narration) !== '')) {
      $events[] = GameEventLogger::buildEvent('search', 'encounter', $actor_id, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'discoveries' => $public_discoveries,
        'round' => $game_state['round'] ?? NULL,
        'room_id' => $resolved_room_id !== '' ? $resolved_room_id : NULL,
      ], $narration);
    }

    $public_result = $this->buildPublicSearchResult($search_result);
    return [
      'result' => array_merge((array) $public_result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => $mutations,
      'events' => $events,
      'narration' => $narration,
      'mechanical_result' => $mechanical_result,
    ];
  }

  /**
   * Router seam: execute sense-motive intent block with legacy side effects.
   */
  protected function routeSenseMotiveIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $bonus = (int) ($params['perception_bonus'] ?? 0);
    if ($this->combatEffectModifier !== NULL && $actor_id !== NULL) {
      $bonus += (int) (
        $this->combatEffectModifier->resolve(
          $actor_id,
          'perception'
        )['value'] ?? 0
      );
    }
    $encounter_id = (int) ($game_state['encounter_id'] ?? 0);
    $encounter = $encounter_id > 0
      ? $this->encounterStore->loadEncounter($encounter_id)
      : NULL;
    $observer = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        (string) $actor_id
      )
      : NULL;
    $target = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        (string) $target_id
      )
      : NULL;
    if (!is_array($observer) || !is_array($target)) {
      throw new \RuntimeException(
        'Sense Motive requires canonical observer and target participants.'
      );
    }
    $sensory_perception = $this->sensoryPerception
      ?? new SensoryPerceptionService($this->combatEffectModifier);
    $sensory_context = $sensory_perception->resolveCheckContext(
      $observer,
      $target,
      array_replace(
        $params,
        [
          'sense' => (string) ($params['sense'] ?? 'vision'),
          'light_level' => (string) (
            $game_state['environment']['light_level'] ?? 'bright'
          ),
          'speaker_ref' => (string) $target_id,
        ]
      )
    );
    if (empty($sensory_context['available'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => [
            'error' => 'Sense Motive cannot use that sense from the current distance or conditions.',
            'sensory_context' => $sensory_context,
          ],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $dc = (int) ($params['deception_dc'] ?? 15);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    if (!isset($game_state['sense_motive'])) {
      $game_state['sense_motive'] = [];
    }
    if (!isset($game_state['sense_motive'][$actor_id])) {
      $game_state['sense_motive'][$actor_id] = [];
    }
    $game_state['sense_motive'][$actor_id][$target_id] = $game_state['round'] ?? 0;
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'sense_motive',
      (string) $actor_id,
      $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      ['sense_motive' => TRUE, 'degree' => $degree]
    );
    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService && $campaign_id > 0 && !empty($actor_id) && !empty($target_id)) {
      $event_type = match ($degree) {
        'critical_success' => 'sense_motive_critical_success',
        'success' => 'sense_motive_success',
        'failure' => 'sense_motive_failure',
        'critical_failure' => 'sense_motive_critical_failure',
        default => '',
      };
      if ($event_type !== '') {
        $actor_disposition->applyDispositionEvent(
          $campaign_id,
          (string) $actor_id,
          $event_type,
          sprintf('Encounter sense motive against %s (%s)', (string) $target_id, (string) $degree),
          [
            'target_entity_ref' => (string) $target_id,
            'relationship_type' => 'conversation',
            'relationship_status' => 'known',
            'degree' => $degree,
            'idempotency_key' => sha1(json_encode([
              'encounter_sense_motive' => TRUE,
              'event_type' => $event_type,
              'campaign_id' => $campaign_id,
              'source' => (string) $actor_id,
              'target' => (string) $target_id,
              'degree' => $degree,
              'roll' => $total,
              'dc' => $dc,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }
    }

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'sense_motive' => TRUE,
        'degree' => $degree,
        'sensory_context' => $sensory_context,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('sense_motive', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute take-cover intent block with legacy side effects.
   */
  protected function routeTakeCoverIntentExecution(
    ?string $actor_id,
    array &$game_state
  ): array {
    if (!isset($game_state['entities'])) {
      $game_state['entities'] = [];
    }
    if (!isset($game_state['entities'][$actor_id])) {
      $game_state['entities'][$actor_id] = [];
    }
    $current_cover = $game_state['entities'][$actor_id]['cover'] ?? 'none';
    $new_cover = ($current_cover === 'standard') ? 'greater' : 'standard';
    $game_state['entities'][$actor_id]['cover'] = $new_cover;
    $game_state['entities'][$actor_id]['cover_active'] = TRUE;
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'take_cover',
      (string) $actor_id,
      NULL,
      []
    );
    $result = ['cover' => $new_cover, 'cover_active' => TRUE];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );

    return [
      'result' => array_merge($result, [
        'sensory_context' => $sensory_context,
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('take_cover', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'cover' => $new_cover,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute release intent block with legacy side effects.
   */
  protected function routeReleaseIntentExecution(
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data
  ): array {
    $item_id = $params['item_id'] ?? NULL;
    if (!empty($dungeon_data['entities'])) {
      foreach ($dungeon_data['entities'] as &$entity) {
        $entity_id = $entity['entity_instance_id'] ?? ($entity['instance_id'] ?? ($entity['id'] ?? NULL));
        if ($entity_id === $actor_id) {
          if ($item_id && isset($entity['equipment']['held'][$item_id])) {
            unset($entity['equipment']['held'][$item_id]);
          }
          break;
        }
      }
      unset($entity);
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'release',
      (string) $actor_id,
      NULL,
      $params
    );
    $result = ['released' => TRUE, 'item_id' => $item_id];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      $result
    );
    $this->actionAvailability->completeMindControlledAction(
      (string) $actor_id
    );
    $forced_cost = max(0, (int) ($params['action_cost'] ?? 0));
    if ($forced_cost > 0) {
      $game_state['turn']['actions_remaining'] = max(
        0,
        (int) ($game_state['turn']['actions_remaining'] ?? 0)
          - $forced_cost
      );
    }

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('release', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'item_id' => $item_id,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute climb intent block with legacy side effects.
   */
  protected function routeClimbIntentExecution(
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

    $entity_ref = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
    $has_climb_speed = !empty($entity_ref['climb_speed']) && (int) $entity_ref['climb_speed'] > 0;
    $land_speed = (int) ($entity_ref['speed'] ?? 25);
    $athletics = (int) ($params['athletics_bonus'] ?? 0);
    $climb_dc = (int) ($params['climb_dc'] ?? 15);

    if ($has_climb_speed) {
      $athletics += 4;
      $d20 = 0;
      $total = 0;
      $degree = 'success';
      $feet_moved = (int) $entity_ref['climb_speed'];
    }
    else {
      $d20 = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $d20 + $athletics;
      $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $climb_dc, $d20);
      $feet_moved = 0;
      if ($degree === 'critical_success') {
        $feet_moved = max(10, (int) round($land_speed / 2));
      }
      elseif ($degree === 'success') {
        $feet_moved = max(5, (int) round($land_speed / 4));
      }
      elseif ($degree === 'critical_failure') {
        $feet_fallen = (int) ($params['height_ft'] ?? 10);
        $soft_surface = !empty($params['soft_surface']);
        if ($this->hpManager) {
          $this->hpManager->applyFallDamage((int) $participant['id'], $feet_fallen, $encounter_id, $soft_surface);
        }
      }
    }

    $fell = ($degree === 'critical_failure');
    $state_effect_packets = [];
    if (!$has_climb_speed && !$fell) {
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
            'source' => ['action_id' => 'climb'],
          ]],
        ]],
        'climb'
      );
      $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
        (string) $actor_id,
        (string) $actor_id,
        'condition',
        'flat_footed',
        'applied',
        0,
        ['encounter_id' => $encounter_id, 'action' => 'climb', 'degree' => $degree]
      );
    }

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $result = [
      'climbed' => !$fell,
      'degree' => $degree,
      'feet_moved' => $feet_moved,
      'fell' => $fell,
      'd20' => $d20,
      'total' => $total,
    ];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'climb',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      $result
    );

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'state_effect_packets' => $state_effect_packets,
      ]),
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('climb', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'state_effect_packets' => $state_effect_packets,
          'degree' => $degree,
          'fell' => $fell,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute force-open intent block with legacy side effects.
   */
  protected function routeForceOpenIntentExecution(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state
  ): array {
    $has_crowbar = !empty($params['has_crowbar']);
    $athletics = (int) ($params['athletics_bonus'] ?? 0);
    $item_penalty = $has_crowbar ? 0 : -2;
    $dc = (int) ($params['object_dc'] ?? 20);
    $attacks_this_turn = $game_state['turn']['attacks_this_turn'] ?? 0;
    $map = $this->combatCalculator->calculateMultipleAttackPenalty($attacks_this_turn, !empty($params['is_agile']));
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $athletics + $item_penalty + $map;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $jammed = FALSE;
    $broken = FALSE;
    $opened = FALSE;
    if ($degree === 'critical_success') {
      $opened = TRUE;
    }
    elseif ($degree === 'success') {
      $opened = TRUE;
      $broken = TRUE;
    }
    elseif ($degree === 'critical_failure') {
      $jammed = TRUE;
      if (!isset($game_state['force_open_jammed'])) {
        $game_state['force_open_jammed'] = [];
      }
      $target_obj = $params['object_id'] ?? $target_id;
      $game_state['force_open_jammed'][$target_obj] = ($game_state['force_open_jammed'][$target_obj] ?? 0) - 2;
    }

    $game_state['turn']['attacks_this_turn'] = $attacks_this_turn + 1;
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    $result = [
      'opened' => $opened,
      'broken' => $broken,
      'jammed' => $jammed,
      'degree' => $degree,
      'd20' => $d20,
      'total' => $total,
    ];
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'force_open',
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
        GameEventLogger::buildEvent('force_open', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'degree' => $degree,
          'opened' => $opened,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Router seam: execute grapple intent block with legacy side effects.
   */
  protected function routeGiftItemIntentExecution(
    int $encounter_id,
    string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    int $campaign_id
  ): array {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $actor = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $actor_id
      )
      : NULL;
    $recipient = $target_id !== NULL && is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $target_id
      )
      : NULL;
    if (!is_array($actor) || !is_array($recipient)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => [
            'error' => 'Charitable Urge requires a present recipient.',
          ],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $actor_h3 = strtolower(trim((string) ($actor['position_h3'] ?? '')));
    if ($actor_h3 === '') {
      throw new \RuntimeException('Action target selection requires an actor H3 position.');
    }
    $distance = [];
    foreach ((array) ($encounter['participants'] ?? []) as $candidate) {
      if (!is_array($candidate)
        || (string) ($candidate['entity_id'] ?? '') === $actor_id
        || !empty($candidate['is_defeated'])) {
        continue;
      }
      $candidate_h3 = strtolower(trim((string) ($candidate['position_h3'] ?? '')));
      $distance[(string) ($candidate['entity_id'] ?? '')] =
        $candidate_h3 === '' ? PHP_INT_MAX : H3SpatialHelper::h3GridDistance($actor_h3, $candidate_h3);
    }
    $minimum = $distance !== [] ? min($distance) : PHP_INT_MAX;
    if (($distance[$target_id] ?? PHP_INT_MAX) > $minimum) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => [
            'error' => 'Charitable Urge requires the nearest creature.',
          ],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $result = [];
    if (!empty($params['accept_stun_instead'])) {
      $result = [
        'stunned' => $this->conditionManager->applyCondition(
          (int) ($actor['id'] ?? 0),
          'stunned',
          1,
          ['type' => 'rounds', 'remaining' => 1],
          'spell:charitable_urge',
          $encounter_id
        ),
      ];
    }
    else {
      $item_instance_id = trim((string) (
        $params['item_instance_id'] ?? ''
      ));
      if ($item_instance_id === '') {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => [
              'error' => 'Charitable Urge requires an item instance.',
            ],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      $result = $this->encounterActionExecutor->processItemTransfer(
        $encounter_id,
        $actor_id,
        (string) $target_id,
        $item_instance_id,
        $campaign_id
      );
    }
    $result['mind_control'] = $this->actionAvailability
      ->completeMindControlledAction($actor_id);
    $game_state['turn']['actions_remaining'] = max(
      0,
      (int) ($game_state['turn']['actions_remaining'] ?? 0) - 1
    );
    return [
      'result' => $result,
      'mutations' => (array) ($result['target_results'] ?? []),
      'events' => [
        GameEventLogger::buildEvent(
          'gift_item',
          'encounter',
          $actor_id,
          ['target_id' => $target_id],
          NULL,
          $target_id
        ),
      ],
    ];
  }

  protected function routeGrappleIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state
  ): array {
    $params['athletics_bonus'] = (int) ($params['athletics_bonus'] ?? 0)
      + $this->resolveFuriousBullyBonus((int) $encounter_id, (string) $actor_id)
      + $this->resolveSwashbucklerPanacheCheck(
        $encounter_id,
        $actor_id,
        'grapple'
      );
    $result = $this->processGrapple($encounter_id, $actor_id, $target_id, $params, $game_state);
    $this->resolveSwashbucklerPanacheCheck(
      $encounter_id,
      $actor_id,
      'grapple',
      (string) ($result['degree'] ?? '')
    );
    $brutal_bully = $this->applyBrutalBullyDamage(
      (int) $encounter_id,
      (string) $actor_id,
      (string) $target_id,
      (string) ($result['degree'] ?? '')
    );
    if ($brutal_bully !== NULL) {
      $result['brutal_bully'] = $brutal_bully;
    }
    $crushing_grab = $this->applyCrushingGrabDamage(
      (int) $encounter_id,
      (string) $actor_id,
      (string) $target_id,
      (string) ($result['degree'] ?? '')
    );
    if ($crushing_grab !== NULL) {
      $result['crushing_grab'] = $crushing_grab;
    }
    $alternate = is_array($params['alternate_outcomes'] ?? NULL)
      ? ($params['alternate_outcomes'][(string) ($result['degree'] ?? '')] ?? NULL)
      : NULL;
    if (is_array($alternate)) {
      $encounter = $this->encounterStore->loadEncounter((int) $encounter_id);
      $target = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, (string) $target_id)
        : NULL;
      if (!is_array($target)) {
        throw new \RuntimeException('Alternate Grapple outcome target is unavailable.');
      }
      $this->encounterActionExecutor->applyParticipantMutationBatch(
        (int) $encounter_id,
        (string) $actor_id,
        [[
          'target' => (string) $target_id,
          'mutations' => [[
            'kind' => 'condition_apply',
            'condition' => (string) $alternate['condition'],
            'value' => (int) ($alternate['value'] ?? 0),
            'duration' => (string) (
              $alternate['duration'] ?? 'encounter'
            ),
            'source' => ['action_id' => 'sleeper-hold'],
          ]],
        ]],
        'grapple'
      );
      $result['alternate_condition'] = $alternate;
    }
    $mutations = $result['mutations'] ?? [];
    $state_effect_packet = NULL;
    if (is_string($result['condition_applied'] ?? NULL) && trim((string) $result['condition_applied']) !== '' && is_string($target_id) && trim($target_id) !== '') {
      $state_effect_packet = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
        (string) $actor_id,
        (string) $target_id,
        'condition',
        (string) $result['condition_applied'],
        'applied',
        NULL,
        [
          'encounter_id' => $encounter_id,
          'action' => 'grapple',
          'degree' => $result['degree'] ?? NULL,
        ]
      );
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'grapple',
      (string) $actor_id,
      (string) $target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      array_values(array_filter([$state_effect_packet], 'is_array')),
      [
        'condition_applied' => $result['condition_applied'] ?? NULL,
        'degree' => $result['degree'] ?? NULL,
      ]
    );
    $game_state['turn']['attacks_this_turn'] = ($game_state['turn']['attacks_this_turn'] ?? 0) + 1;
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    return [
      'result' => $result,
      'mutations' => $mutations,
      'events' => [
        GameEventLogger::buildEvent('grapple', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'state_effect_packet' => $state_effect_packet,
          'condition_applied' => $result['condition_applied'] ?? NULL,
          'degree' => $result['degree'] ?? NULL,
          'round' => $game_state['round'] ?? NULL,
        ], NULL, $target_id),
      ],
    ];
  }

  /**
   * Resolve the Rage-gated Athletics bonus from Furious Bully.
   */
  protected function resolveFuriousBullyBonus(int $encounter_id, string $actor_id): int {
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $actor = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $actor_id)
      : NULL;
    if (!is_array($actor)) {
      return 0;
    }
    $entity_ref = json_decode((string) ($actor['entity_ref'] ?? '{}'), TRUE);
    $entity_ref = is_array($entity_ref) ? $entity_ref : [];
    $override = $entity_ref['features']['featEffects']['feat_overrides']['furious-bully'] ?? NULL;
    return !empty($entity_ref['rage_state']['active'])
      && is_array($override)
      ? (int) ($override['athletics_bonus'] ?? 2)
      : 0;
  }

  /**
   * Router seam: execute high-jump intent block with legacy side effects.
   */
  protected function routeHighJumpIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'high_jump',
      (string) $actor_id,
      NULL,
      $params
    );
    $prior_stride_ft = (int) ($game_state['turn']['last_stride_ft'] ?? 0);
    if ($prior_stride_ft < 10) {
      $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
        $execution_request,
        [],
        ['jumped' => FALSE, 'auto_fail' => TRUE, 'reason' => 'No prior Stride of ≥10 ft']
      );
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
      return [
        'result' => [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'jumped' => FALSE,
          'auto_fail' => TRUE,
          'reason' => 'No prior Stride of ≥10 ft',
        ],
        'mutations' => [],
        'events' => [
          GameEventLogger::buildEvent('high_jump', 'encounter', $actor_id, [
            'execution_request' => $execution_request,
            'resolution_envelope' => $resolution_envelope,
            'auto_fail' => TRUE,
            'round' => $game_state['round'] ?? NULL,
          ]),
        ],
      ];
    }

    $dc = (int) ($params['dc'] ?? 30);
    $athletics = (int) ($params['athletics_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $athletics;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $height_ft = 0;
    $fell_prone = FALSE;
    $state_effect_packets = [];
    if ($degree === 'critical_success') {
      $height_ft = 8;
    }
    elseif ($degree === 'success') {
      $height_ft = 5;
    }
    elseif ($degree === 'critical_failure') {
      $fell_prone = TRUE;
      $encounter = $this->encounterStore->loadEncounter($encounter_id);
      $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
      if ($participant) {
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
              'source' => ['action_id' => 'high_jump'],
            ]],
          ]],
          'high_jump'
        );
        $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
          (string) $actor_id,
          (string) $actor_id,
          'condition',
          'prone',
          'applied',
          0,
          ['encounter_id' => $encounter_id, 'action' => 'high_jump', 'degree' => $degree, 'self_inflicted' => TRUE]
        );
      }
    }

    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      [
        'jumped' => !$fell_prone,
        'height_ft' => $height_ft,
        'degree' => $degree,
        'fell_prone' => $fell_prone,
      ]
    );
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'jumped' => !$fell_prone,
        'height_ft' => $height_ft,
        'degree' => $degree,
        'fell_prone' => $fell_prone,
        'state_effect_packets' => $state_effect_packets,
        'd20' => $d20,
        'total' => $total,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('high_jump', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'degree' => $degree,
          'height_ft' => $height_ft,
          'fell_prone' => $fell_prone,
          'state_effect_packets' => $state_effect_packets,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute long-jump intent block with legacy side effects.
   */
  protected function routeLongJumpIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state
  ): array {
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'long_jump',
      (string) $actor_id,
      NULL,
      $params
    );
    $prior_stride_ft = (int) ($game_state['turn']['last_stride_ft'] ?? 0);
    if ($prior_stride_ft < 10) {
      $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
        $execution_request,
        [],
        ['jumped' => FALSE, 'auto_fail' => TRUE, 'reason' => 'No prior Stride of ≥10 ft']
      );
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
      return [
        'result' => [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'jumped' => FALSE,
          'auto_fail' => TRUE,
          'reason' => 'No prior Stride of ≥10 ft',
        ],
        'mutations' => [],
        'events' => [
          GameEventLogger::buildEvent('long_jump', 'encounter', $actor_id, [
            'execution_request' => $execution_request,
            'resolution_envelope' => $resolution_envelope,
            'auto_fail' => TRUE,
            'round' => $game_state['round'] ?? NULL,
          ]),
        ],
      ];
    }

    $target_ft = (int) ($params['target_ft'] ?? 10);
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    $entity_ref = $participant && !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];
    $speed = (int) ($entity_ref['speed'] ?? $participant['speed'] ?? 25);
    if ($target_ft > $speed) {
      $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
        $execution_request,
        [],
        ['jumped' => FALSE, 'auto_fail' => TRUE, 'reason' => 'Target distance exceeds Speed']
      );
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
      return [
        'result' => [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'jumped' => FALSE,
          'auto_fail' => TRUE,
          'reason' => 'Target distance exceeds Speed',
        ],
        'mutations' => [],
        'events' => [
          GameEventLogger::buildEvent('long_jump', 'encounter', $actor_id, [
            'execution_request' => $execution_request,
            'resolution_envelope' => $resolution_envelope,
            'auto_fail' => TRUE,
            'reason' => 'speed_cap',
            'round' => $game_state['round'] ?? NULL,
          ]),
        ],
      ];
    }

    $dc = $target_ft;
    $athletics = (int) ($params['athletics_bonus'] ?? 0);
    $d20 = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $athletics;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $dc, $d20);

    $distance_ft = 0;
    $fell_prone = FALSE;
    $state_effect_packets = [];
    if (in_array($degree, ['critical_success', 'success'], TRUE)) {
      $distance_ft = $target_ft;
    }
    elseif ($degree === 'critical_failure') {
      $fell_prone = TRUE;
      if ($participant) {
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
              'source' => ['action_id' => 'long_jump'],
            ]],
          ]],
          'long_jump'
        );
        $state_effect_packets[] = $this->unifiedStateEffectEngine->buildStateEffectChangePacket(
          (string) $actor_id,
          (string) $actor_id,
          'condition',
          'prone',
          'applied',
          0,
          ['encounter_id' => $encounter_id, 'action' => 'long_jump', 'degree' => $degree, 'self_inflicted' => TRUE]
        );
      }
    }

    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $state_effect_packets,
      [
        'jumped' => !$fell_prone || $distance_ft > 0,
        'distance_ft' => $distance_ft,
        'degree' => $degree,
        'fell_prone' => $fell_prone,
      ]
    );
    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 2);
    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'jumped' => !$fell_prone || $distance_ft > 0,
        'distance_ft' => $distance_ft,
        'degree' => $degree,
        'fell_prone' => $fell_prone,
        'state_effect_packets' => $state_effect_packets,
        'd20' => $d20,
        'total' => $total,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('long_jump', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'degree' => $degree,
          'distance_ft' => $distance_ft,
          'fell_prone' => $fell_prone,
          'state_effect_packets' => $state_effect_packets,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute shove intent block with legacy side effects.
   */
  protected function routeShoveIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $encounter = $encounter_id ? $this->encounterStore->loadEncounter((int) $encounter_id) : NULL;
    $actor_participant = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id)
      : NULL;
    $participant_overrides = is_array($actor_participant)
      ? $this->resolveFeatOverridesFromParticipant($actor_participant)
      : [];
    $shove_overrides = [];
    $forced_source_action = strtolower((string) ($params['feat_id'] ?? ''));
    $allows_shove_override = $forced_source_action === ''
      || $forced_source_action === 'brutish-shove';
    if ($allows_shove_override) {
      foreach ($participant_overrides as $override) {
        if (is_array($override)
          && strtolower((string) ($override['modifies'] ?? '')) === 'shove') {
          $shove_overrides = array_replace_recursive($shove_overrides, $override);
        }
      }
    }
    $params = array_merge($params, $shove_overrides);
    $athletics = (int) ($params['athletics_bonus'] ?? 0)
      + $this->resolveFuriousBullyBonus((int) $encounter_id, (string) $actor_id)
      + $this->resolveSwashbucklerPanacheCheck(
        $encounter_id,
        $actor_id,
        'shove'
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
    $dc = (int) ($params['fortitude_dc'] ?? 15)
      + $this->resolveSharedSkillDcBonus(
        $target_id,
        'athletics',
        $actor_id
      );
    $encounter = $encounter ?: ($encounter_id
      ? $this->encounterStore->loadEncounter((int) $encounter_id)
      : NULL);
    $target_participant = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId($encounter, (string) $target_id)
      : NULL;
    $maximum_size_delta = max(0, (int) ($params['target_size_delta'] ?? 0));
    if (is_array($actor_participant)
      && is_array($target_participant)
      && !$this->isShoveSizeAllowed($actor_participant, $target_participant, $maximum_size_delta)) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => [
            'error' => 'Target is too large to Shove.',
            'size_blocked' => TRUE,
          ],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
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

    $push_ft = 0;
    $attacker_prone = FALSE;
    $target_participant = NULL;
    if ($degree === 'critical_success') {
      $push_ft = (int) ($params['push_critical_ft'] ?? 10);
    }
    elseif ($degree === 'success') {
      $push_ft = (int) ($params['push_success_ft'] ?? 5);
    }
    elseif ($degree === 'failure'
      && ((int) ($params['push_failure_ft'] ?? 0) > 0
        || strtolower((string) ($params['failure_push_source_action'] ?? '')) ===
          strtolower((string) ($params['feat_id'] ?? '')))) {
      $push_ft = (int) ($params['push_failure_ft'] ?? $params['failure_push_ft'] ?? 0);
    }
    elseif ($degree === 'critical_failure') {
      $encounter = $this->encounterStore->loadEncounter($encounter_id);
      $participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
      if ($participant) {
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
              'source' => ['action_id' => 'shove'],
            ]],
          ]],
          'shove'
        );
      }
      $attacker_prone = TRUE;
    }
    $awesome_outcome = [];
    if ($degree === 'critical_success'
      && is_array($params['on_critical_success'] ?? NULL)) {
      $awesome_outcome = $params['on_critical_success'];
    }
    elseif ($degree === 'success'
      && is_array($params['on_success'] ?? NULL)) {
      $awesome_outcome = $params['on_success'];
    }
    if ($push_ft > 0 && !empty($params['on_critical_success']) && !empty($awesome_outcome['prone'])) {
      $encounter = $this->encounterStore->loadEncounter((int) $encounter_id);
      $target_participant = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, (string) $target_id)
        : NULL;
      if (is_array($target_participant)) {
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
              'source' => ['action_id' => 'awesome-blow'],
            ]],
          ]],
          'awesome-blow'
        );
      }
    }
    $brutal_bully = $this->applyBrutalBullyDamage(
      (int) $encounter_id,
      (string) $actor_id,
      (string) $target_id,
      (string) $degree
    );

    if (empty($params['does_not_consume_action'])) {
      $game_state['turn']['attacks_this_turn'] = $attacks_this_turn + 1;
      $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    }
    $this->resolveSwashbucklerPanacheCheck(
      $encounter_id,
      $actor_id,
      'shove',
      $degree
    );
    $forced_result = [];
    $forced_mutations = [];
    $hazard_events = [];
    $hazard_damage_packet = NULL;
    $hazard_execution_request = NULL;
    $hazard_resolution_envelope = NULL;
    $forced_execution_request = NULL;
    $forced_resolution_envelope = NULL;
    $forced_movement_packet = NULL;
    $collision_damage = 0;
    $collision_damage_packet = NULL;
    if ($push_ft > 0 && $encounter_id && $actor_id !== NULL && $target_id !== NULL) {
      $encounter = $this->encounterStore->loadEncounter((int) $encounter_id);
      $actor_participant = $actor_participant
        ?: ($encounter ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id) : NULL);
      $target_participant = $encounter ? $this->findEncounterParticipantByEntityId($encounter, (string) $target_id) : NULL;
      if ($actor_participant && $target_participant) {
        $forced_destination = $this->resolveForcedShoveDestinationHex($actor_participant, $target_participant, (int) $push_ft, $dungeon_data);
        if ($forced_destination !== NULL) {
          if (!empty($forced_destination['stopped_by_obstacle'])
            && ($params['collision_damage'] ?? '') === 'strength_modifier') {
            $collision_damage = $this->resolveShoveCollisionDamage($actor_participant);
            if ($collision_damage > 0) {
              $collision_application = $this->encounterActionExecutor
                ->applyDamageBatch(
                  $encounter_id,
                  (string) $actor_id,
                  [(string) $target_id => [
                    'bludgeoning' => $collision_damage,
                  ]],
                  'powerful-shove:collision'
                );
              $collision_result = $collision_application['target_results'][0]['mutations'][0]['damage_results'][0]
                ?? [];
              $collision_damage = (int) (
                $collision_result['final_damage']
                ?? $collision_result['hp_damage']
                ?? $collision_damage
              );
              $collision_damage_packet = $this->unifiedDamageEngine->buildDamageApplicationPacket(
                (string) $actor_id,
                (string) $target_id,
                'effect',
                $collision_damage,
                'bludgeoning',
                ['shove', 'collision'],
                [
                  'encounter_id' => $encounter_id,
                  'action' => 'powerful-shove',
                ]
              );
            }
          }
          $forced_result = $this->processStride(
            (int) $encounter_id,
            (string) $target_id,
            [
              'to_hex' => $forced_destination['to_hex'],
              'is_forced' => TRUE,
              'distance_ft' => (int) ($forced_destination['distance_ft'] ?? 0),
              'action_cost' => 0,
            ],
            $game_state,
            $dungeon_data,
            $campaign_id
          );
          if (empty($forced_result['error'])) {
            $forced_mutations = (array) ($forced_result['mutations'] ?? []);
            $forced_execution_request = $this->requireOptionalContractPayload(
              $forced_result['execution_request'] ?? NULL,
              'combat_execution_request',
              CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
              'shove.forced_movement.execution_request'
            );
            $forced_resolution_envelope = $this->requireOptionalContractPayload(
              $forced_result['resolution_envelope'] ?? NULL,
              'combat_resolution_envelope',
              CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
              'shove.forced_movement.resolution_envelope'
            );
            $forced_movement_packet = $this->requireOptionalContractPayload(
              $forced_result['movement_packet'] ?? NULL,
              'movement_resolution',
              CombatResolutionContractService::MOVEMENT_PACKET_CONTRACT_VERSION,
              'shove.forced_movement.movement_packet'
            );
            $terrain_hazard = $this->resolveEncounterTerrainHazardForMovement(
              (int) $encounter_id,
              (string) $actor_id,
              (string) $target_id,
              (array) $target_participant,
              (array) ($forced_result['to_hex'] ?? []),
              (string) ($game_state['active_room_id'] ?? ($dungeon_data['current_room_id'] ?? '')),
              $dungeon_data
            );
            $hazard_events = (array) ($terrain_hazard['events'] ?? []);
            $hazard_damage_packet = $this->requireOptionalContractPayload(
              $terrain_hazard['damage_packet'] ?? NULL,
              'damage_application',
              CombatResolutionContractService::DAMAGE_PACKET_CONTRACT_VERSION,
              'terrain_hazard.damage_packet'
            );
            $hazard_execution_request = $this->requireOptionalContractPayload(
              $terrain_hazard['execution_request'] ?? NULL,
              'combat_execution_request',
              CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
              'terrain_hazard.execution_request'
            );
            $hazard_resolution_envelope = $this->requireOptionalContractPayload(
              $terrain_hazard['resolution_envelope'] ?? NULL,
              'combat_resolution_envelope',
              CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
              'terrain_hazard.resolution_envelope'
            );
            if (!empty($terrain_hazard['mutations']) && is_array($terrain_hazard['mutations'])) {
              $forced_mutations = array_merge($forced_mutations, $terrain_hazard['mutations']);
            }
            $this->syncEncounterParticipantsToDungeonData((int) $encounter_id, $dungeon_data);
          }
        }
      }
    }
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'shove',
      (string) $actor_id,
      (string) $target_id,
      $params
    );
    $resolution_packets = [];
    if (is_array($forced_movement_packet)) {
      $resolution_packets[] = $forced_movement_packet;
    }
    if (is_array($hazard_damage_packet)) {
      $resolution_packets[] = $hazard_damage_packet;
    }
    if (is_array($collision_damage_packet)) {
      $resolution_packets[] = $collision_damage_packet;
    }
    $resolution_result = [
      'degree' => $degree,
      'push_ft' => $push_ft,
      'forced_movement' => !empty($forced_result['stride']),
      'forced_to' => $forced_result['to_hex'] ?? NULL,
      'attacker_prone' => $attacker_prone,
      'hazard_count' => is_array($hazard_events) ? count($hazard_events) : 0,
      'collision_damage' => $collision_damage,
    ];
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      $resolution_packets,
      $resolution_result
    );

    $shove_event_payload = [
      'execution_request' => $execution_request,
      'resolution_envelope' => $resolution_envelope,
      'degree' => $degree,
      'push_ft' => $push_ft,
      'round' => $game_state['round'] ?? NULL,
      'forced_movement' => !empty($forced_result['stride']),
      'forced_to' => $forced_result['to_hex'] ?? NULL,
      'forced_execution_request' => $forced_execution_request,
      'movement_packet' => $forced_movement_packet,
      'forced_resolution_envelope' => $forced_resolution_envelope,
      'hazard_execution_request' => $hazard_execution_request,
      'hazard_resolution_envelope' => $hazard_resolution_envelope,
      'damage_packet' => $hazard_damage_packet,
      'collision_damage' => $collision_damage,
      'collision_damage_packet' => $collision_damage_packet,
    ];
    if ($hazard_events !== []) {
      $shove_event_payload['hazard_events'] = $hazard_events;
    }

    $events = [
      GameEventLogger::buildEvent('shove', 'encounter', $actor_id, $shove_event_payload, NULL, $target_id),
    ];
    foreach ($hazard_events as $hazard_event) {
      if (!is_array($hazard_event)) {
        continue;
      }
      $events[] = GameEventLogger::buildEvent('hazard_triggered', 'encounter', (string) $target_id, [
        'hazard' => $hazard_event,
        'target' => (string) $target_id,
        'target_name' => (string) ($target_participant['name'] ?? $target_id),
        'execution_request' => $hazard_execution_request,
        'resolution_envelope' => $hazard_resolution_envelope,
        'damage_packet' => $hazard_damage_packet,
        'collision_damage' => $collision_damage,
        'collision_damage_packet' => $collision_damage_packet,
        'round' => $game_state['round'] ?? NULL,
      ], NULL, (string) $target_id);
    }

    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'shoved' => $push_ft > 0,
        'push_ft' => $push_ft,
        'degree' => $degree,
        'forced_movement' => TRUE,
        'attacker_prone' => $attacker_prone,
        'd20' => $d20,
        'total' => $total,
        'forced_to' => $forced_result['to_hex'] ?? NULL,
        'forced_execution_request' => $forced_execution_request,
        'movement_packet' => $forced_movement_packet,
        'forced_resolution_envelope' => $forced_resolution_envelope,
        'hazard_execution_request' => $hazard_execution_request,
        'hazard_resolution_envelope' => $hazard_resolution_envelope,
        'hazard_events' => $hazard_events,
        'damage_packet' => $hazard_damage_packet,
        'brutal_bully' => $brutal_bully,
        'awesome_blow' => $awesome_outcome,
      ],
      'mutations' => $forced_mutations,
      'events' => $events,
    ];
  }

  /**
   * Apply shared Rage-driven extra damage after a successful combat maneuver.
   *
   * @return array<string, mixed>|null
   */
  protected function applyBrutalBullyDamage(
    int $encounter_id,
    string $actor_id,
    string $target_id,
    string $degree
  ): ?array {
    if (!in_array(strtolower($degree), ['success', 'critical_success'], TRUE)) {
      return NULL;
    }

    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $actor = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $actor_id) : NULL;
    $target = $encounter ? $this->findEncounterParticipantByEntityId($encounter, $target_id) : NULL;
    if (!is_array($actor) || !is_array($target)) {
      return NULL;
    }
    $entity_ref = json_decode((string) ($actor['entity_ref'] ?? '{}'), TRUE);
    $entity_ref = is_array($entity_ref) ? $entity_ref : [];
    if (empty($entity_ref['rage_state']['active'])
      || !isset($entity_ref['features']['featEffects']['feat_overrides']['brutal-bully'])) {
      return NULL;
    }
    $strength = $entity_ref['abilities']['strength'] ?? $entity_ref['strength'] ?? 10;
    $damage = max(0, (int) floor(((int) $strength - 10) / 2));
    if ($damage === 0) {
      return NULL;
    }
    $application = $this->encounterActionExecutor->applyDamageBatch(
      $encounter_id,
      $actor_id,
      [$target_id => ['bludgeoning' => $damage]],
      'brutal-bully:' . $actor_id
    );
    $result = $application['target_results'][0]['mutations'][0]['damage_results'][0]
      ?? [];
    return [
      'damage' => $damage,
      'damage_type' => 'bludgeoning',
      'damage_result' => $result,
    ];
  }

  /**
   * Apply Crushing Grab's Strength bludgeoning damage after shared Grapple.
   *
   * @return array<string, mixed>|null
   */
  protected function applyCrushingGrabDamage(
    int $encounter_id,
    string $actor_id,
    string $target_id,
    string $degree
  ): ?array {
    if (!in_array($degree, ['success', 'critical_success'], TRUE)) {
      return NULL;
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $actor = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $actor_id)
      : NULL;
    $target = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
      : NULL;
    if (!is_array($actor) || !is_array($target)) {
      return NULL;
    }
    $entity_ref = json_decode((string) ($actor['entity_ref'] ?? '{}'), TRUE);
    if (!is_array($entity_ref)
      || !isset($entity_ref['features']['featEffects']['feat_overrides']['crushing-grab'])) {
      return NULL;
    }
    $strength = (int) (
      $entity_ref['abilities']['strength']
      ?? $entity_ref['strength']
      ?? 10
    );
    $damage = max(0, (int) floor(($strength - 10) / 2));
    if ($damage === 0) {
      return NULL;
    }
    $application = $this->encounterActionExecutor->applyDamageBatch(
      $encounter_id,
      $actor_id,
      [$target_id => ['bludgeoning' => $damage]],
      'crushing-grab'
    );
    $result = $application['target_results'][0]['mutations'][0]['damage_results'][0]
      ?? [];
    return ['damage' => $damage, 'damage_result' => $result];
  }

  /**
   * Resolve one forced shove destination from actor and target encounter positions.
   */
  protected function resolvePresentationHexH3(array $dungeon_data, array $hex): string {
    $q = $hex['q'] ?? NULL;
    $r = $hex['r'] ?? NULL;
    if (!is_numeric($q) || !is_numeric($r)) {
      throw new \RuntimeException('Presentation hex lacks q/r.');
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
    throw new \RuntimeException(sprintf('Presentation hex %d:%d has no H3 index.', (int) $q, (int) $r));
  }

  protected function resolveForcedShoveDestinationHex(array $actor_participant, array $target_participant, int $push_ft, array $dungeon_data): ?array {
    $actor_h3 = strtolower(trim((string) ($actor_participant['position_h3'] ?? '')));
    $target_h3 = strtolower(trim((string) ($target_participant['position_h3'] ?? '')));
    if ($actor_h3 === '' || $target_h3 === '') {
      throw new \RuntimeException('Forced shove requires canonical H3 positions.');
    }
    $actor_hex = $this->resolveH3PresentationHex($dungeon_data, $actor_h3);
    $target_hex = $this->resolveH3PresentationHex($dungeon_data, $target_h3);
    $direction_hex = [
      'q' => (int) ($target_hex['q'] + ($target_hex['q'] - $actor_hex['q'])),
      'r' => (int) ($target_hex['r'] + ($target_hex['r'] - $actor_hex['r'])),
    ];
    if ($this->movementResolver) {
      $forced = $this->movementResolver->computeForcedMovement(
        $target_hex,
        $direction_hex,
        max(0, $push_ft),
        $dungeon_data
      );
      $final_hex = is_array($forced['final_hex'] ?? NULL) ? $forced['final_hex'] : NULL;
      if ($final_hex !== NULL) {
        $final_h3 = $this->resolvePresentationHexH3($dungeon_data, $final_hex);
        return [
          'to_hex' => [
            'q' => (int) ($final_hex['q'] ?? $target_hex['q']),
            'r' => (int) ($final_hex['r'] ?? $target_hex['r']),
            'target_h3' => $final_h3,
          ],
          'distance_ft' => (int) ($forced['actual_feet'] ?? 0),
          'stopped_by_obstacle' => (int) ($forced['actual_feet'] ?? 0) < max(0, $push_ft),
        ];
      }
    }

    return [
      'to_hex' => $direction_hex + ['target_h3' => $this->resolvePresentationHexH3($dungeon_data, $direction_hex)],
      'distance_ft' => 5,
      'stopped_by_obstacle' => FALSE,
    ];
  }

  /**
   * Check Shove size eligibility from canonical participant data.
   */
  protected function isShoveSizeAllowed(
    array $actor_participant,
    array $target_participant,
    int $maximum_size_delta = 0
  ): bool {
    $size_order = ['tiny' => 0, 'small' => 1, 'medium' => 2, 'large' => 3, 'huge' => 4, 'gargantuan' => 5];
    $actor_size = strtolower((string) (
      $actor_participant['size']
      ?? $this->decodeParticipantEntityRef($actor_participant)['size']
      ?? 'medium'
    ));
    $target_size = strtolower((string) (
      $target_participant['size']
      ?? $this->decodeParticipantEntityRef($target_participant)['size']
      ?? 'medium'
    ));
    $actor_rank = $size_order[$actor_size] ?? 2;
    $target_rank = $size_order[$target_size] ?? 2;
    return $target_rank <= $actor_rank + max(0, $maximum_size_delta);
  }

  /**
   * Resolve Powerful Shove collision damage from the canonical Strength score.
   */
  protected function resolveShoveCollisionDamage(array $actor_participant): int {
    $entity_ref = $this->decodeParticipantEntityRef($actor_participant);
    $score = $entity_ref['abilities']['strength'] ?? NULL;
    if (is_numeric($score)) {
      return max(0, (int) floor((((int) $score) - 10) / 2));
    }
    $modifier = $entity_ref['strength_modifier'] ?? $entity_ref['ability_modifiers']['strength'] ?? 0;
    return max(0, (int) $modifier);
  }

  /**
   * Decode encounter participant entity data without a fallback state shape.
   */
  protected function decodeParticipantEntityRef(array $participant): array {
    $entity_ref = json_decode((string) ($participant['entity_ref'] ?? '{}'), TRUE);
    return is_array($entity_ref) ? $entity_ref : [];
  }

  /**
   * Apply movement-into-terrain consequences for encounter forced movement.
   *
   * @return array<string, mixed>
   */
  protected function resolveEncounterTerrainHazardForMovement(
    int $encounter_id,
    string $source_actor_id,
    string $target_id,
    array $target_participant,
    array $to_hex,
    string $room_id,
    array $dungeon_data
  ): array {
    $room_id = trim((string) $room_id);
    if ($room_id === '') {
      return ['events' => [], 'execution_request' => NULL, 'resolution_envelope' => NULL, 'damage_packet' => NULL, 'mutations' => []];
    }
    $terrain = strtolower(trim((string) ($this->resolveRoomHexTerrainTypeForEncounter($dungeon_data, $room_id, $to_hex) ?? '')));
    if (!str_contains($terrain, 'lava')) {
      return ['events' => [], 'execution_request' => NULL, 'resolution_envelope' => NULL, 'damage_packet' => NULL, 'mutations' => []];
    }

    $target_participant_id = (int) ($target_participant['id'] ?? 0);
    $hp_before = isset($target_participant['hp']) ? (int) $target_participant['hp'] : 0;
    if ($target_participant_id <= 0 || $hp_before <= 0) {
      return ['events' => [], 'execution_request' => NULL, 'resolution_envelope' => NULL, 'damage_packet' => NULL, 'mutations' => []];
    }

    $damage = 6;
    $damage_application = $this->encounterActionExecutor->applyDamageBatch(
      $encounter_id,
      $source_actor_id,
      [$target_id => ['fire' => $damage]],
      'terrain_hazard:lava'
    );
    $damage_result = $damage_application['target_results'][0]['mutations'][0]['damage_results'][0]
      ?? [];
    $applied = max(0, (int) ($damage_result['hp_damage'] ?? $damage_result['final_damage'] ?? 0));
    $hp_after = max(0, (int) ($damage_result['new_hp'] ?? ($hp_before - $applied)));
    $damage_packet = $this->unifiedDamageEngine->buildDamageApplicationPacket(
      $source_actor_id,
      $target_id,
      'terrain_hazard',
      $applied,
      'fire',
      ['lava'],
      [
        'terrain' => 'lava',
        'encounter_id' => $encounter_id,
        'target_hp_before' => $hp_before,
        'target_hp_after' => $hp_after,
      ]
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'terrain_hazard',
      $source_actor_id,
      $target_id,
      [
        'terrain' => 'lava',
        'room_id' => $room_id,
        'to_hex' => [
          'q' => (int) ($to_hex['q'] ?? 0),
          'r' => (int) ($to_hex['r'] ?? 0),
        ],
      ]
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [$damage_packet],
      [
        'terrain' => 'lava',
        'damage' => $applied,
        'damage_type' => 'fire',
        'target_hp_before' => $hp_before,
        'target_hp_after' => $hp_after,
      ]
    );

    return [
      'events' => [[
        'type' => 'hazard_triggered',
        'instance_id' => 'terrain:lava',
        'name' => 'Lava',
        'room_id' => $room_id,
        'hex' => [
          'q' => (int) ($to_hex['q'] ?? 0),
          'r' => (int) ($to_hex['r'] ?? 0),
        ],
        'effect' => [
          'description' => 'Molten terrain scorches the creature.',
          'damage' => $damage,
          'damage_type' => 'fire',
          'resolved_damage' => $applied,
          'damage_applied' => $applied,
        ],
      ]],
      'execution_request' => $execution_request,
      'resolution_envelope' => $resolution_envelope,
      'damage_packet' => $damage_packet,
      'mutations' => [[
        'entity' => $target_id,
        'field' => 'hp',
        'from' => $hp_before,
        'to' => $hp_after,
      ]],
    ];
  }

  /**
   * Resolve one room hex terrain label from the active encounter dungeon payload.
   */
  protected function resolveRoomHexTerrainTypeForEncounter(array $dungeon_data, string $room_id, array $to_hex): ?string {
    $room = $this->findRoomById($dungeon_data, $room_id);
    if (!is_array($room)) {
      return NULL;
    }
    $target_q = (int) ($to_hex['q'] ?? 0);
    $target_r = (int) ($to_hex['r'] ?? 0);
    foreach ((array) ($room['hexes'] ?? []) as $hex) {
      if (!is_array($hex)) {
        continue;
      }
      if ((int) ($hex['q'] ?? 0) !== $target_q || (int) ($hex['r'] ?? 0) !== $target_r) {
        continue;
      }
      $terrain = trim((string) ($hex['terrain_type'] ?? $hex['terrain'] ?? $hex['tile_type'] ?? ''));
      if ($terrain !== '') {
        return $terrain;
      }
    }

    return NULL;
  }

  /**
   * Router seam: execute swim intent block with legacy side effects.
   */
  protected function routeSwimIntentExecution(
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
    $entity_ref = !empty($participant['entity_ref']) ? json_decode($participant['entity_ref'], TRUE) : [];

    $is_calm = !empty($params['calm_water']);
    $athletics = (int) ($params['athletics_bonus'] ?? 0);
    $swim_dc = (int) ($params['swim_dc'] ?? 15);
    $land_speed = (int) ($entity_ref['speed'] ?? 25);
    $has_swim_speed = (
      !empty($entity_ref['swim_speed'])
      && (int) $entity_ref['swim_speed'] > 0
    ) || (
      $this->combatEffectModifier !== NULL
      && $this->combatEffectModifier->adaptsToEnvironment(
        (string) $actor_id,
        'swim'
      )
    );
    if ($has_swim_speed) {
      $athletics += 4;
      $is_calm = TRUE;
    }

    $degree = 'success';
    $d20 = 0;
    $total = 0;
    if (!$is_calm) {
      $d20 = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $d20 + $athletics;
      $degree = $this->combatCalculator->calculateDegreeOfSuccess($total, $swim_dc, $d20);
    }

    $feet_moved = 0;
    $breath_lost = FALSE;
    if ($degree === 'critical_success') {
      $feet_moved = max(10, (int) round($land_speed / 2));
    }
    elseif ($degree === 'success') {
      $feet_moved = max(5, (int) round($land_speed / 4));
    }
    elseif ($degree === 'critical_failure') {
      $breath_lost = TRUE;
      $held_breath = max(0, (int) ($game_state['entities'][$actor_id]['held_breath_rounds'] ?? 0) - 1);
      if (!isset($game_state['entities'][$actor_id])) {
        $game_state['entities'][$actor_id] = [];
      }
      $game_state['entities'][$actor_id]['held_breath_rounds'] = $held_breath;
    }

    $can_breathe_water = !empty($entity_ref['water_breathing'])
      || $has_swim_speed
      || (
        $this->combatEffectModifier !== NULL
        && $this->combatEffectModifier->adaptsToEnvironment(
          (string) $actor_id,
          'water_breathing'
        )
      );
    if (!$can_breathe_water) {
      if (!isset($game_state['entities'][$actor_id])) {
        $game_state['entities'][$actor_id] = [];
      }
      $game_state['entities'][$actor_id]['submerged'] = TRUE;
    }

    if (!isset($game_state['turn']['swim_actions'])) {
      $game_state['turn']['swim_actions'] = [];
    }
    $game_state['turn']['swim_actions'][$actor_id] = ($game_state['turn']['swim_actions'][$actor_id] ?? 0) + 1;
    $game_state['turn']['movement_actions'][$actor_id]['swim'] = TRUE;

    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'swim',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      [],
      [
        'swam' => $feet_moved > 0,
        'degree' => $degree,
        'feet_moved' => $feet_moved,
        'breath_lost' => $breath_lost,
      ]
    );

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - 1);
    return [
      'result' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'swam' => $feet_moved > 0,
        'degree' => $degree,
        'feet_moved' => $feet_moved,
        'breath_lost' => $breath_lost,
        'd20' => $d20,
        'total' => $total,
      ],
      'mutations' => [],
      'events' => [
        GameEventLogger::buildEvent('swim', 'encounter', $actor_id, [
          'execution_request' => $execution_request,
          'resolution_envelope' => $resolution_envelope,
          'degree' => $degree,
          'feet_moved' => $feet_moved,
          'breath_lost' => $breath_lost,
          'round' => $game_state['round'] ?? NULL,
        ]),
      ],
    ];
  }

  /**
   * Router seam: execute trip intent block with legacy side effects.
   */
}
