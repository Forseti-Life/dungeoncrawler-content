<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Core route execution methods part C.
 */
trait EncounterPhaseHandlerRouteExecutionCorePartCTrait {
  use EncounterNavigationTransitionCoordinatorTrait;
  use EncounterNpcTurnCoordinatorTrait;
  use EncounterEventProjectionCoordinatorTrait;

  protected function routeStrideIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $action_cost = $this->getActionCost('stride', $params);
    $prepared_active_pool = $this->prepareActiveRestrictedActionPool(
      $actor_id,
      'stride',
      $game_state['turn'],
      $action_cost
    );
    $result = $this->processStride($encounter_id, (string) $actor_id, $params, $game_state, $dungeon_data, $campaign_id);
    if (!empty($result['error'])) {
      $this->removePreparedActiveRestrictedActionPool(
        $game_state['turn'],
        $prepared_active_pool
      );
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => ['error' => (string) $result['error']],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ],
      ];
    }
    $mutations = $result['mutations'] ?? [];
    $events = [];
    if (!TurnActionPoolService::spend(
      $game_state['turn'],
      'stride',
      $action_cost
    )) {
      throw new \RuntimeException(
        'Stride has no ordinary or restricted action available.'
      );
    }
    $this->consumePreparedActiveRestrictedActionPool(
      $actor_id,
      $prepared_active_pool
    );
    $this->actionAvailability->completeMindControlledAction(
      (string) $actor_id
    );
    if (!empty($game_state['entities'][$actor_id]['cover_active'])) {
      $game_state['entities'][$actor_id]['cover_active'] = FALSE;
    }
    $game_state['turn']['last_stride_ft'] = (int) ($result['distance_ft'] ?? $params['distance_ft'] ?? 25);
    $movement_type = strtolower((string) (
      $params['movement_type'] ?? 'stride'
    ));
    $game_state['turn']['movement_actions'][$actor_id][
      $movement_type === 'land' ? 'stride' : $movement_type
    ] = TRUE;

    $movement_execution_request = $this->requireOptionalContractPayload(
      $result['execution_request'] ?? NULL,
      'combat_execution_request',
      CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
      'stride.movement.execution_request'
    );
    $movement_resolution_envelope = $this->requireOptionalContractPayload(
      $result['resolution_envelope'] ?? NULL,
      'combat_resolution_envelope',
      CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
      'stride.movement.resolution_envelope'
    );
    $movement_packet = $this->requireOptionalContractPayload(
      $result['movement_packet'] ?? NULL,
      'movement_resolution',
      CombatResolutionContractService::MOVEMENT_PACKET_CONTRACT_VERSION,
      'movement_packet'
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'stride',
      (string) $actor_id,
      NULL,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      is_array($movement_packet) ? [$movement_packet] : [],
      [
        'from' => $result['from_hex'] ?? NULL,
        'to' => $result['to_hex'] ?? NULL,
        'distance_ft' => $result['distance_ft'] ?? NULL,
        'is_forced' => !empty($result['is_forced']),
      ]
    );

    $events[] = GameEventLogger::buildEvent('stride', 'encounter', $actor_id, [
      'execution_request' => $execution_request,
      'resolution_envelope' => $resolution_envelope,
      'movement_execution_request' => $movement_execution_request,
      'movement_resolution_envelope' => $movement_resolution_envelope,
      'from' => $result['from_hex'] ?? NULL,
      'to' => $result['to_hex'] ?? NULL,
      'distance_ft' => $result['distance_ft'] ?? NULL,
      'is_forced' => !empty($result['is_forced']),
      'movement_packet' => $movement_packet,
      'movement_execution_request' => $movement_execution_request,
      'movement_resolution_envelope' => $movement_resolution_envelope,
      'action_cost' => $action_cost,
      'round' => $game_state['round'] ?? NULL,
    ]);

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'movement_execution_request' => $movement_execution_request,
        'movement_packet' => $movement_packet,
        'movement_resolution_envelope' => $movement_resolution_envelope,
      ]),
      'mutations' => $mutations,
      'events' => $events,
      'narration' => $result['narration'] ?? NULL,
    ];
  }

  /**
   * Router seam: execute cast-spell intent block with legacy side effects.
   */
  protected function routeCastSpellIntentExecution(
    ?int $encounter_id,
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $spell_name = $params['spell_name'] ?? 'unknown';
    $action_cost = $params['action_cost'] ?? 2;
    $target_hp_before = NULL;
    if ($encounter_id && is_string($target_id) && trim($target_id) !== '') {
      $enc_before = $this->encounterStore->loadEncounter((int) $encounter_id);
      $ptcp_before = $enc_before ? $this->findEncounterParticipantByEntityId($enc_before, (string) $target_id) : NULL;
      if (is_array($ptcp_before) && is_numeric($ptcp_before['hp'] ?? NULL)) {
        $target_hp_before = (int) $ptcp_before['hp'];
      }
    }

    $result = $this->processCastSpell($encounter_id, (string) $actor_id, $target_id, $params, $game_state, $dungeon_data, $campaign_id);
    if (empty($result['cast'])) {
      return [
        'abort_response' => [
          'success' => FALSE,
          'result' => [
            'error' => (string) ($result['error'] ?? 'Spell cast failed.'),
          ],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => $result['narration'] ?? NULL,
        ],
      ];
    }
    if (!empty($result['awaiting_reaction'])) {
      return [
        'result' => $result,
        'mutations' => [],
        'events' => [],
        'narration' => NULL,
      ];
    }
    $cast_contract = $this->spellCatalog->getSpell(
      (string) ($params['spell_id'] ?? $spell_name)
    );
    $sustained_spell_id = trim((string) (
      $params['spell_runtime_context']['sustained_spell_id']
      ?? $params['sustained_spell_id']
      ?? ''
    ));
    if (is_array($cast_contract)
      && !empty($cast_contract['sustain_existing_spell'])) {
      if ($sustained_spell_id === ''
        || !isset(
          $game_state['spells']['sustained'][$actor_id][$sustained_spell_id]
        )) {
        return [
          'abort_response' => [
            'success' => FALSE,
            'result' => [
              'error' => sprintf(
                "%s requires one spell currently sustained by this caster.",
                (string) ($cast_contract['name'] ?? $spell_name)
              ),
            ],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ],
        ];
      }
      $actions_before_sustain = (int) (
        $game_state['turn']['actions_remaining'] ?? 0
      );
      $sustain = $this->routeSustainSpellIntentExecution(
        (string) $actor_id,
        [
          'spell_id' => $sustained_spell_id,
          'spell_runtime_context' => is_array(
            $params['sustained_spell_runtime_context'] ?? NULL
          ) ? $params['sustained_spell_runtime_context'] : [],
          'cast_as_sustain_existing_spell' => TRUE,
        ],
        $game_state,
        (int) ($encounter_id ?? 0),
        $campaign_id,
        $dungeon_data
      );
      $game_state['turn']['actions_remaining'] =
        $actions_before_sustain;
      if (isset($sustain['abort_response'])) {
        return ['abort_response' => $sustain['abort_response']];
      }
      $result['sustained_spell_result'] = $sustain['result'] ?? [];
      $result['sustained_spell_mutations'] = $sustain['mutations'] ?? [];
      $result['sustained_spell_events'] = $sustain['events'] ?? [];
    }
    $resolved_target_id = is_string($result['target_id'] ?? NULL) && trim((string) $result['target_id']) !== ''
      ? (string) $result['target_id']
      : $target_id;
    $target_hp_after = NULL;
    if ($encounter_id && is_string($resolved_target_id) && trim($resolved_target_id) !== '') {
      $enc_after = $this->encounterStore->loadEncounter((int) $encounter_id);
      $ptcp_after = $enc_after ? $this->findEncounterParticipantByEntityId($enc_after, (string) $resolved_target_id) : NULL;
      if (is_array($ptcp_after) && is_numeric($ptcp_after['hp'] ?? NULL)) {
        $target_hp_after = (int) $ptcp_after['hp'];
      }
    }

    $resolved_damage = is_numeric($result['damage'] ?? NULL) ? (int) $result['damage'] : NULL;
    if ($resolved_damage === NULL && is_numeric($target_hp_before) && is_numeric($target_hp_after)) {
      $hp_delta = (int) $target_hp_before - (int) $target_hp_after;
      if ($hp_delta > 0) {
        $resolved_damage = $hp_delta;
      }
    }
    if (($resolved_damage ?? 0) > 0 && is_string($resolved_target_id) && $resolved_target_id !== '') {
      $encounter = $this->encounterStore->loadEncounter((int) $encounter_id);
      $attacker = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, (string) $actor_id)
        : NULL;
      $defender = $encounter
        ? $this->findEncounterParticipantByEntityId($encounter, $resolved_target_id)
        : NULL;
      if (is_array($attacker) && is_array($defender)) {
        $damage_window = $this->reactionWindow->detectAndOpen(
          $game_state,
          (int) $encounter_id,
          (int) $attacker['id'],
          [
            'type' => 'damage',
            'traits' => ['damage', 'spell'],
            'actor_id' => (int) $attacker['id'],
            'actor_entity_id' => (string) $actor_id,
            'target_id' => (int) $defender['id'],
            'target_entity_id' => $resolved_target_id,
            'degree' => (string) ($result['degree'] ?? ''),
            'damage' => $resolved_damage,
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
            'mutations' => $result['mutations'] ?? [],
            'events' => [],
            'narration' => NULL,
          ];
        }
      }
    }
    $mutations = array_merge(
      (array) ($result['mutations'] ?? []),
      (array) ($result['sustained_spell_mutations'] ?? [])
    );
    $events = array_values(
      (array) ($result['sustained_spell_events'] ?? [])
    );
    $caster_name = $this->resolveEntityName($actor_id, $game_state, $dungeon_data);
    $spell_target_name = $resolved_target_id ? $this->resolveEntityName($resolved_target_id, $game_state, $dungeon_data) : NULL;

    $game_state['turn']['actions_remaining'] = max(0, ($game_state['turn']['actions_remaining'] ?? 0) - $action_cost);
    if (!empty($game_state['entities'][$actor_id]['cover_active'])) {
      $game_state['entities'][$actor_id]['cover_active'] = FALSE;
    }

    {
      $enc_air_cs = $this->encounterStore->loadEncounter($encounter_id);
      $ptcp_air_cs = $enc_air_cs ? $this->findEncounterParticipantByEntityId($enc_air_cs, (string) $actor_id) : NULL;
      if ($ptcp_air_cs) {
        $edata_air_cs = !empty($ptcp_air_cs['entity_ref']) ? json_decode((string) $ptcp_air_cs['entity_ref'], TRUE) : [];
        if (!empty($edata_air_cs['airborne'])) {
          $edata_air_cs['air_decrement_this_turn'] = 2;
          $this->encounterStore->updateParticipant((int) $ptcp_air_cs['id'], ['entity_ref' => json_encode($edata_air_cs)]);
        }
      }
    }
    $spell_execution_request = $this->requireOptionalContractPayload(
      $result['execution_request'] ?? NULL,
      'combat_execution_request',
      CombatResolutionContractService::EXECUTION_REQUEST_CONTRACT_VERSION,
      'cast_spell.execution_request'
    );
    $spell_resolution_envelope = $this->requireOptionalContractPayload(
      $result['resolution_envelope'] ?? NULL,
      'combat_resolution_envelope',
      CombatResolutionContractService::RESOLUTION_ENVELOPE_CONTRACT_VERSION,
      'cast_spell.resolution_envelope'
    );
    $damage_packet = $this->requireOptionalContractPayload(
      $result['damage_packet'] ?? NULL,
      'damage_application',
      CombatResolutionContractService::DAMAGE_PACKET_CONTRACT_VERSION,
      'cast_spell.damage_packet'
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      'cast_spell',
      (string) $actor_id,
      $resolved_target_id,
      $params
    );
    $resolution_envelope = $this->combatResolutionContractService->buildResolutionEnvelope(
      $execution_request,
      is_array($damage_packet) ? [$damage_packet] : [],
      [
        'spell' => $spell_name,
        'action_cost' => $action_cost,
        'damage' => $resolved_damage,
        'damage_type' => is_string($result['damage_type'] ?? NULL) ? (string) $result['damage_type'] : NULL,
        'missiles_fired' => is_numeric($result['missiles_fired'] ?? NULL) ? (int) $result['missiles_fired'] : NULL,
      ]
    );

    $events[] = GameEventLogger::buildEvent('cast_spell', 'encounter', $actor_id, [
      'execution_request' => $execution_request,
      'resolution_envelope' => $resolution_envelope,
      'spell_execution_request' => $spell_execution_request,
      'spell_resolution_envelope' => $spell_resolution_envelope,
      'disposition_change' => is_array($result['disposition_change'] ?? NULL) ? $result['disposition_change'] : NULL,
      'spell' => $spell_name,
      'action_cost' => $action_cost,
      'damage' => $resolved_damage,
      'damage_type' => is_string($result['damage_type'] ?? NULL) ? (string) $result['damage_type'] : NULL,
      'damage_packet' => $damage_packet,
      'missiles_fired' => is_numeric($result['missiles_fired'] ?? NULL) ? (int) $result['missiles_fired'] : NULL,
      'target_name' => $spell_target_name,
      'round' => $game_state['round'] ?? NULL,
    ], $result['narration'] ?? NULL, $resolved_target_id);

    $spell_desc = $spell_target_name
      ? sprintf('%s casts %s targeting %s.', $caster_name, $spell_name, $spell_target_name)
      : sprintf('%s casts %s.', $caster_name, $spell_name);
    $this->queueNarrationEvent($campaign_id, $dungeon_data, [
      'type' => 'action',
      'speaker' => $caster_name,
      'speaker_type' => 'player',
      'speaker_ref' => $actor_id,
      'content' => $spell_desc,
      'visibility' => 'public',
      'mechanical_data' => [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'spell_execution_request' => $spell_execution_request,
        'spell_resolution_envelope' => $spell_resolution_envelope,
        'spell_name' => $spell_name,
        'spell_level' => $params['spell_level'] ?? NULL,
        'action_cost' => $action_cost,
        'damage' => $resolved_damage,
        'damage_type' => is_string($result['damage_type'] ?? NULL) ? (string) $result['damage_type'] : NULL,
        'damage_packet' => $damage_packet,
        'missiles_fired' => is_numeric($result['missiles_fired'] ?? NULL) ? (int) $result['missiles_fired'] : NULL,
        'target' => $resolved_target_id,
      ],
    ]);

    return [
      'result' => array_merge($result, [
        'execution_request' => $execution_request,
        'resolution_envelope' => $resolution_envelope,
        'spell_execution_request' => $spell_execution_request,
        'spell_resolution_envelope' => $spell_resolution_envelope,
        'damage_packet' => $damage_packet,
      ]),
      'mutations' => $mutations,
      'events' => $events,
      'narration' => $result['narration'] ?? NULL,
    ];
  }
  public function getAvailableActions(array $game_state, array $dungeon_data, ?string $actor_id = NULL): array {
    return $this->actionAvailability
      ->resolveEncounterAvailability($game_state, $dungeon_data, $actor_id)['available_actions'];
  }

  /**
   * Build the canonical encounter action contract for client consumers.
   */
  public function getClientActionContract(array $game_state, array $dungeon_data, ?string $actor_id = NULL): array {
    return $this->actionAvailability
      ->resolveEncounterAvailability($game_state, $dungeon_data, $actor_id)['action_contract'];
  }

  /**
   * Determine whether the current encounter context is room-scene mode.
   */
  protected function isRoomSceneMode(array $game_state): bool {
    return $this->roomSceneEncounterCoordinator->isRoomSceneMode($game_state);
  }

  /**
   * Resolves actor heritage from dungeon entity data when available.
   */
  protected function resolveActorHeritage(?string $actor_id, array $dungeon_data): ?string {
    if (!$actor_id || empty($dungeon_data['entities']) || !is_array($dungeon_data['entities'])) {
      return NULL;
    }

    foreach ($dungeon_data['entities'] as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $entity_id = $entity['entity_instance_id'] ?? ($entity['instance_id'] ?? ($entity['id'] ?? NULL));
      if ($entity_id === $actor_id) {
        $heritage = $entity['heritage'] ?? ($entity['state']['heritage'] ?? NULL);
        return is_string($heritage) ? $heritage : NULL;
      }
    }

    return NULL;
  }

  /**
   * Process encounter talk through the room-chat pipeline.
   */
  protected function processTalk(?string $actor_id, ?string $target_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    return $this->encounterActionExecutor->processTalk(
      $actor_id,
      $target_id,
      $params,
      $game_state,
      $dungeon_data,
      $campaign_id,
      fn(array $state, array $dungeon, ?string $aid): array => $this->captureEncounterTurnContext($state, $dungeon, $aid),
      fn(?string $aid, array $dungeon, array $talk_params): ?int => $this->resolveActorCharacterId($aid, $dungeon, $talk_params),
      fn(?string $id, array $state, array $dungeon): string => $this->resolveEntityName($id, $state, $dungeon),
      fn(array $turn_ctx, string $content): string => $this->prefixEncounterChatLine($turn_ctx, $content),
      fn(array $turn_ctx): string => $this->buildEncounterChatPrefix($turn_ctx)
    );
  }

  /**
   * Resolve a character ID for the acting entity when available.
   */
  protected function resolveActorCharacterId(?string $actor_id, array $dungeon_data, array $params = []): ?int {
    if (isset($params['character_id']) && is_numeric($params['character_id'])) {
      return (int) $params['character_id'];
    }
    if (!$actor_id || empty($dungeon_data['entities']) || !is_array($dungeon_data['entities'])) {
      return NULL;
    }

    foreach ($dungeon_data['entities'] as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $instance_id = $entity['entity_instance_id'] ?? ($entity['instance_id'] ?? ($entity['id'] ?? NULL));
      if ((string) $instance_id !== (string) $actor_id) {
        continue;
      }
      $content_id = $entity['entity_ref']['content_id'] ?? NULL;
      return is_numeric($content_id) ? (int) $content_id : NULL;
    }

    return NULL;
  }

  // =========================================================================
  // Action processors.
  // =========================================================================

  /**
   * Resolve and normalize weapon data for a strike.
   *
   * Preferred contract:
   * - params.weapon.weapon_id (and optional weapon_name)
   *
   * When weapon_id is omitted, we attempt to default to the actor's first
   * equipped weapon from canonical character state (when available).
   */
  protected function resolveStrikeWeapon(string $actor_id, array $params, array $dungeon_data, ?int $campaign_id): array {
    $weapon_input = is_array($params['weapon'] ?? NULL) ? $params['weapon'] : [];
    $action_id = strtolower(trim((string) (
      $params['feat_id']
      ?? $params['option_id']
      ?? $params['action_id']
      ?? $weapon_input['feat_id']
      ?? $weapon_input['option_id']
      ?? $weapon_input['action_id']
      ?? ''
    )));

    $weapon_id = trim((string) (
      $weapon_input['weapon_id']
      ?? $weapon_input['weaponId']
      ?? $params['weapon_id']
      ?? $params['weaponId']
      ?? ''
    ));
    $weapon_name = trim((string) (
      $weapon_input['weapon_name']
      ?? $weapon_input['weaponName']
      ?? $params['weapon_name']
      ?? $params['weaponName']
      ?? ''
    ));

    $canonical_state = NULL;

    // Default weapon_id from canonical state when the caller didn't provide one.
    if ($weapon_id === '' && $campaign_id && !empty($dungeon_data['entities']) && is_array($dungeon_data['entities'])) {
      $idx = $this->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
      if ($idx !== NULL && !empty($dungeon_data['entities'][$idx]) && is_array($dungeon_data['entities'][$idx])) {
        $actor_entity = $dungeon_data['entities'][$idx];
        $canonical_state = $this->loadCanonicalCharacterState($actor_entity, (int) $campaign_id);

        $worn_weapons = $canonical_state['inventory']['worn']['weapons'] ?? NULL;
        if (is_array($worn_weapons) && !empty($worn_weapons[0]) && is_array($worn_weapons[0])) {
          $weapon_id = trim((string) (
            $worn_weapons[0]['item_id']
            ?? $worn_weapons[0]['id']
            ?? $worn_weapons[0]['weapon_id']
            ?? ''
          ));
        }
      }
      if ($weapon_id === '' && $campaign_id && $canonical_state === NULL
        && !empty($dungeon_data['entities']) && is_array($dungeon_data['entities'])) {
        $idx = $this->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
        if ($idx !== NULL) {
          $canonical_state = $this->loadCanonicalCharacterState(
            $dungeon_data['entities'][$idx],
            (int) $campaign_id
          );
        }
      }
      $monk_unarmed = is_array($canonical_state)
        && strtolower((string) (
          $canonical_state['basicInfo']['class']
          ?? $canonical_state['class']
          ?? ''
        )) === 'monk'
        && ($weapon_id === '' || !empty($params['uses_unarmed']));
      $magus_unarmed = is_array($canonical_state)
        && strtolower((string) (
          $canonical_state['basicInfo']['class']
          ?? $canonical_state['class']
          ?? ''
        )) === 'magus'
        && ($weapon_id === '' || !empty($params['uses_unarmed']))
        && !empty(
          $canonical_state['features']['featEffects']['feat_overrides']['arcane-fists']
        );
      if ($monk_unarmed || $magus_unarmed) {
        return $this->resolveMonkUnarmedWeapon(
          $canonical_state,
          $action_id,
          $weapon_input
        );
      }
      if ($this->combatEffectModifier !== NULL
        && is_array($canonical_state)) {
        $requested_morph = strtolower(trim(
          $weapon_id !== '' ? $weapon_id : $action_id
        ));
        foreach ($this->combatEffectModifier->resolveTemporaryGrantPolicy(
          $actor_id
        )['attack_profiles'] as $profile) {
          if (strtolower((string) ($profile['id'] ?? ''))
            !== $requested_morph) {
            continue;
          }
          if (!empty($profile['requires_free_hand'])
            && empty(
              $weapon_input['has_free_hand']
              ?? $params['has_free_hand']
              ?? TRUE
            )) {
            return [
              'error' =>
                'Untamed Form requires a free hand to use its claws.',
            ];
          }
          return $this->resolveMonkUnarmedWeapon(
            $canonical_state,
            $action_id,
            $weapon_input + ['morph_profile' => $profile]
          );
        }
      }
    }

    if ($weapon_id !== '') {
      $weapon_def = EquipmentCatalogService::CATALOG[$weapon_id] ?? NULL;
      if (!is_array($weapon_def) || (($weapon_def['type'] ?? '') !== 'weapon')) {
        return ['error' => "Unknown weapon_id for strike: {$weapon_id}"];
      }

      if ($weapon_name === '') {
        $weapon_name = (string) ($weapon_def['name'] ?? $weapon_id);
      }

      $weapon_stats = is_array($weapon_def['weapon_stats'] ?? NULL) ? $weapon_def['weapon_stats'] : [];
      $traits = is_array($weapon_stats['traits'] ?? NULL) ? $weapon_stats['traits'] : [];

      $is_thrown = FALSE;
      foreach ($traits as $trait) {
        $t = strtolower(trim((string) $trait));
        if (str_starts_with($t, 'thrown-')) {
          $is_thrown = TRUE;
          break;
        }
      }

      $is_ranged = $is_thrown || isset($weapon_stats['range']);
      if ($action_id === 'snagging-strike') {
        $has_two_hand_trait = FALSE;
        foreach ($traits as $trait) {
          if (str_starts_with(strtolower(trim((string) $trait)), 'two-hand')) {
            $has_two_hand_trait = TRUE;
            break;
          }
        }
        if (!$has_two_hand_trait || $is_ranged) {
          return ['error' => 'Snagging Strike requires a melee weapon with the two-hand trait.'];
        }
      }

      // If we haven't loaded canonical state yet, attempt it now for attack bonus.
      if ($canonical_state === NULL && $campaign_id && !empty($dungeon_data['entities']) && is_array($dungeon_data['entities'])) {
        $idx = $this->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
        if ($idx !== NULL && !empty($dungeon_data['entities'][$idx]) && is_array($dungeon_data['entities'][$idx])) {
          $canonical_state = $this->loadCanonicalCharacterState($dungeon_data['entities'][$idx], (int) $campaign_id);
        }
      }

      $level = (int) (
        $canonical_state['basicInfo']['level']
        ?? $canonical_state['basic_info']['level']
        ?? $canonical_state['level']
        ?? 1
      );

      $ability_score = function (?array $state, string $ability): int {
        if (!is_array($state)) {
          return 10;
        }
        $abilities = $state['abilities'] ?? [];
        $raw = $abilities[$ability] ?? $abilities[strtolower($ability)] ?? NULL;
        if (is_numeric($raw)) {
          return (int) $raw;
        }
        if (is_array($raw)) {
          $candidate = $raw['score'] ?? $raw['value'] ?? $raw['total'] ?? NULL;
          if (is_numeric($candidate)) {
            return (int) $candidate;
          }
        }
        return 10;
      };

      $ability_mod = function (int $score): int {
        return (int) floor(((int) $score - 10) / 2);
      };

      $str_mod = $ability_mod($ability_score($canonical_state, 'strength'));
      $dex_mod = $ability_mod($ability_score($canonical_state, 'dexterity'));
      $attack_ability_mod = $is_ranged ? $dex_mod : $str_mod;
      $point_blank_active = FALSE;
      foreach ((array) (
        $canonical_state['stance_state']['active_stances'] ?? []
      ) as $stance) {
        if (is_array($stance)
          && strtolower((string) ($stance['stance_id'] ?? '')) === 'point-blank-shot') {
          $point_blank_active = TRUE;
          break;
        }
      }
      $target_distance_ft = is_numeric(
        $params['target_distance_ft']
        ?? $weapon_input['target_distance_ft']
        ?? NULL
      ) ? (int) (
        $params['target_distance_ft']
        ?? $weapon_input['target_distance_ft']
      ) : NULL;
      $volley_range_ft = 0;
      foreach ($traits as $trait) {
        if (preg_match(
          '/^volley(?:-| )(\d+)(?:ft)?$/i',
          trim((string) $trait),
          $match
        ) === 1) {
          $volley_range_ft = (int) $match[1];
          break;
        }
      }

      // Resolve structured weapon proficiency before legacy class-text fallback.
      $rank = 'untrained';
      if (is_array($canonical_state)) {
        $class_value = $canonical_state['class']
          ?? $canonical_state['basicInfo']['class']
          ?? $canonical_state['basic_info']['class']
          ?? '';
        if (is_array($class_value)) {
          $class_value = $class_value['id'] ?? $class_value['machine_name'] ?? $class_value['name'] ?? '';
        }
        $class_id = strtolower(trim((string) $class_value));
        $class_data = CharacterRulesCatalog::CLASSES[$class_id] ?? [];
        $weapons_text = strtolower(trim((string) ($class_data['weapons'] ?? '')));

        $category = strtolower(trim((string) ($weapon_stats['category'] ?? '')));
        $class_proficiencies = is_array($canonical_state['class_proficiencies'] ?? NULL)
          ? $canonical_state['class_proficiencies']
          : [];
        $weapon_group = strtolower(trim((string) ($weapon_stats['group'] ?? '')));
        if (str_contains(strtolower($weapon_id . ' ' . $weapon_name), 'crossbow')) {
          $weapon_group = 'crossbow';
        }
        $weapon_group_proficiencies = is_array($canonical_state['weapon_group_proficiencies'] ?? NULL)
          ? $canonical_state['weapon_group_proficiencies']
          : [];
        $selected_advanced_group = strtolower((string) (
          $canonical_state['features']['featSelections']['advanced-weapon-training']['weapon_group']
          ?? $canonical_state['feat_selections']['advanced-weapon-training']['weapon_group']
          ?? ''
        ));
        if ($category === 'advanced' && $weapon_group === $selected_advanced_group) {
          $class_proficiencies['advanced_weapons'] = $class_proficiencies['martial_weapons'] ?? 'trained';
        }
        $group_rank = strtolower((string) (
          $weapon_group_proficiencies[$weapon_group]
          ?? $class_proficiencies['weapon_group:' . $weapon_group]
          ?? ''
        ));
        $proficiency_key = match ($category) {
          'simple' => 'simple_weapons',
          'martial' => 'martial_weapons',
          'advanced' => 'advanced_weapons',
          'unarmed' => 'unarmed',
          default => '',
        };
        $structured_rank = strtolower((string) ($class_proficiencies[$proficiency_key] ?? ''));
        $monastic_weaponry = $canonical_state['features']['featEffects']['feat_overrides']['monastic-weaponry'] ?? NULL;
        if (is_array($monastic_weaponry)
          && in_array('monk', array_map('strtolower', $traits), TRUE)) {
          $structured_rank = strtolower((string) (
            $class_proficiencies['unarmed']
            ?? $structured_rank
          ));
        }
        if ($group_rank !== '') {
          $group_rank_index = array_search($group_rank, ['untrained', 'trained', 'expert', 'master', 'legendary'], TRUE);
          $structured_rank_index = array_search($structured_rank, ['untrained', 'trained', 'expert', 'master', 'legendary'], TRUE);
          $effective_group_rank_index = $category === 'advanced'
            ? max(0, (int) $group_rank_index - 1)
            : (int) $group_rank_index;
          if ($group_rank_index !== FALSE
            && ($structured_rank_index === FALSE || $effective_group_rank_index > (int) $structured_rank_index)) {
            $structured_rank = ['untrained', 'trained', 'expert', 'master', 'legendary'][$effective_group_rank_index];
          }
        }
        if (in_array($structured_rank, ['untrained', 'trained', 'expert', 'master', 'legendary'], TRUE)) {
          $rank = $structured_rank;
        }

        $has = fn(string $needle) => $needle !== '' && str_contains($weapons_text, $needle);
        $rank_for_category = function (string $cat) use ($has): string {
          if ($cat === 'simple') {
            if ($has('expert in simple and martial')) return 'expert';
            if ($has('master in simple and martial')) return 'master';
            if ($has('legendary in simple and martial')) return 'legendary';
            if ($has('expert in simple weapons') || $has('expert in simple')) return 'expert';
            if ($has('trained in simple weapons') || $has('trained in simple')) return 'trained';
          }
          if ($cat === 'martial') {
            if ($has('expert in simple and martial')) return 'expert';
            if ($has('master in simple and martial')) return 'master';
            if ($has('legendary in simple and martial')) return 'legendary';
            if ($has('expert in martial weapons') || $has('expert in martial')) return 'expert';
            if ($has('trained in martial weapons') || $has('trained in martial')) return 'trained';
          }
          if ($cat === 'advanced') {
            if ($has('expert in advanced weapons') || $has('expert in advanced')) return 'expert';
            if ($has('trained in advanced weapons') || $has('trained in advanced')) return 'trained';
          }
          return 'untrained';
        };

        if ($rank === 'untrained' && in_array($category, ['simple', 'martial', 'advanced'], TRUE)) {
          $rank = $rank_for_category($category);
        }

        // Classes like Wizard/Rogue list specific weapons instead of categories.
        if ($rank === 'untrained') {
          $weapon_needle = strtolower($weapon_id);
          $name_needle = strtolower($weapon_name);
          if (($weapon_needle !== '' && str_contains($weapons_text, $weapon_needle))
            || ($name_needle !== '' && str_contains($weapons_text, $name_needle))) {
            $rank = 'trained';
          }
        }
      }

      $rank_bonus = match (strtolower($rank)) {
        'trained' => 2,
        'expert' => 4,
        'master' => 6,
        'legendary' => 8,
        default => 0,
      };

      $attack_bonus = $attack_ability_mod + $rank_bonus + max(0, $level);
      $attack_bonus += (int) ($params['attack_bonus_adjustment'] ?? 0);
      $circumstance_attack_penalty = 0;
      $point_blank_ignored_volley_penalty = FALSE;
      if ($is_ranged
        && $volley_range_ft > 0
        && $target_distance_ft !== NULL
        && $target_distance_ft <= $volley_range_ft) {
        if ($point_blank_active) {
          $point_blank_ignored_volley_penalty = TRUE;
        }
        else {
          $circumstance_attack_penalty = -2;
          $attack_bonus += $circumstance_attack_penalty;
        }
      }

      $damage_dice = (string) ($weapon_stats['damage_dice'] ?? '1d4');
      $damage_type = (string) ($weapon_stats['damage_type'] ?? 'physical');
      $favored_weapon = strtolower((string) (
        $canonical_state['deity_features']['favored_weapon_proficiency']['weapon']
        ?? ''
      ));
      if (strtolower($weapon_id) === $favored_weapon
        || strtolower($weapon_name) === $favored_weapon) {
        $damage_dice = preg_replace_callback(
          '/^(\\d+)d(4|6|8|10|12)(.*)$/',
          static function (array $match): string {
            $steps = [4 => 6, 6 => 8, 8 => 10, 10 => 12, 12 => 12];
            return $match[1] . 'd' . ($steps[(int) $match[2]] ?? (int) $match[2]) . $match[3];
          },
          $damage_dice
        );
      }

      // PF2e: melee and thrown weapons add STR modifier to damage.
      $rogue_runtime = new RogueRuntimeService();
      $is_rogue = strtolower((string) (
        $canonical_state['basicInfo']['class']
        ?? $canonical_state['class']
        ?? ''
      )) === 'rogue';
      $damage_mod = $is_rogue && (!$is_ranged || $is_thrown)
        ? $rogue_runtime->resolveThiefDamageModifier(
            $canonical_state,
            [
              'traits' => $traits,
              'type' => $is_ranged ? 'ranged' : 'melee',
              'is_unarmed' => strtolower((string) (
                $weapon_stats['category'] ?? ''
              )) === 'unarmed',
            ],
            $str_mod,
            $dex_mod
          )
        : 0;
      $damage_mod = $is_rogue
        ? $damage_mod
        : ((!$is_ranged || $is_thrown) ? $str_mod : 0);
      $specialization_bonus = 0;
      $class_features = array_map(
        static fn(mixed $feature): string => strtolower(str_replace('_', '-', (string) (is_array($feature) ? ($feature['id'] ?? $feature['name'] ?? '') : $feature))),
        array_merge(
          (array) ($canonical_state['features']['classFeatures'] ?? []),
          (array) ($canonical_state['class_features'] ?? [])
        )
      );
      $rank_value = match (strtolower($rank)) {
        'trained' => 1,
        'expert' => 2,
        'master' => 3,
        'legendary' => 4,
        default => 0,
      };
      if (in_array('greater-weapon-specialization', $class_features, TRUE)
        || in_array('greater-weapon-specialization-champion', $class_features, TRUE)
        || in_array('greater-weapon-specialization-ranger', $class_features, TRUE)
        || in_array('swashbuckler-weapon-specialization', $class_features, TRUE)) {
        $specialization_bonus = $rank_value * 2;
      }
      elseif (in_array('inventor-greater-weapon-specialization', $class_features, TRUE)) {
        $specialization_bonus = $rank_value * 2;
      }
      elseif (in_array('gunslinger-greater-weapon-specialization', $class_features, TRUE)) {
        $specialization_bonus = $rank_value * 2;
      }
      elseif (in_array('weapon-specialization', $class_features, TRUE)
        || in_array('weapon-specialization-champion', $class_features, TRUE)
        || in_array('weapon-specialization-ranger', $class_features, TRUE)) {
        $specialization_bonus = $rank_value;
      }
      $damage_mod += $specialization_bonus;
      if ($point_blank_active
        && $is_ranged
        && $volley_range_ft === 0
        && $target_distance_ft !== NULL
        && $target_distance_ft <= (int) ($weapon_stats['range'] ?? 0)) {
        $damage_mod += 2;
      }
      if ($damage_mod !== 0) {
        $sign = $damage_mod > 0 ? '+' : '';
        $damage_dice .= $sign . (string) $damage_mod;
      }

      $action_traits = [];
      $map_attack_count = 1;
      $action_cost = 1;
      $on_failure_do_not_increase_map = FALSE;
      $shared_action = [];
      foreach ((array) (ClassFeatEffects::EFFECTS[$action_id]['actions'] ?? []) as $candidate_action) {
        if (is_array($candidate_action)
          && strtolower((string) ($candidate_action['id'] ?? '')) === $action_id) {
          $shared_action = $candidate_action;
          break;
        }
      }
      $is_swashbuckler = strtolower((string) (
        $canonical_state['basicInfo']['class']
        ?? $canonical_state['class']
        ?? ''
      )) === 'swashbuckler';
      if ($is_swashbuckler && $action_id === 'confident-finisher') {
        $shared_action = [
          'id' => 'confident-finisher',
          'name' => 'Confident Finisher',
          'action_cost' => 1,
          'traits' => ['Finisher', 'Swashbuckler'],
          'on_failure_damage_mode' => 'swashbuckler_confident_finisher',
        ];
      }
      $strike_overrides = [];
      foreach ((array) ($canonical_state['features']['featEffects']['feat_overrides'] ?? []) as $override) {
        if (!is_array($override)) {
          continue;
        }
        if (($override['condition'] ?? '') === 'while_raging'
          && !$this->rageRuntime->isActive($canonical_state)) {
          continue;
        }
        $required_instinct = strtolower((string) ($override['requires_instinct'] ?? ''));
        $active_instinct = strtolower((string) (
          $canonical_state['rage_state']['instinct']
          ?? $canonical_state['subclass']
          ?? $canonical_state['basicInfo']['subclass']
          ?? ''
        ));
        if ($required_instinct !== '' && $required_instinct !== $active_instinct) {
          continue;
        }
        $modifies = array_map(
          'strtolower',
          array_map(
            'strval',
            (array) ($override['modifies'] ?? $override['modifies_feat'] ?? '')
          )
        );
        if (in_array($action_id, $modifies, TRUE)
          || in_array('strike', $modifies, TRUE)) {
          $strike_overrides = array_replace_recursive($strike_overrides, $override);
        }
      }
      $shared_action = array_replace_recursive($shared_action, $strike_overrides);
      if ($action_id === 'spirit-s-wrath') {
        $constitution = $ability_score($canonical_state, 'constitution');
        $constitution_modifier = $ability_mod($constitution);
        $damage_dice = '4d8' . ($constitution_modifier >= 0 ? '+' : '')
          . (string) $constitution_modifier;
        $damage_type = strtolower((string) (
          $canonical_state['rage_state']['spirit_damage_type']
          ?? 'negative'
        ));
        if (strtolower((string) ($shared_action['attack_stat'] ?? '')) === 'strength') {
          $attack_bonus += $str_mod - $attack_ability_mod;
        }
        $attack_bonus += (int) ($shared_action['item_bonus'] ?? 0);
        $is_ranged = TRUE;
      }
      if (isset($shared_action['frightened_damage_multiplier_master_intimidation'])) {
        $intimidation_rank = strtolower((string) (
          $canonical_state['skills']['Intimidation']
          ?? $canonical_state['skills']['intimidation']
          ?? 'untrained'
        ));
        if (in_array($intimidation_rank, ['master', 'legendary'], TRUE)) {
          $shared_action['frightened_damage_multiplier'] =
            (int) $shared_action['frightened_damage_multiplier_master_intimidation'];
        }
      }
      if ($shared_action !== []) {
        $action_traits = array_map('strval', (array) ($shared_action['traits'] ?? []));
        $action_cost = max(1, (int) ($shared_action['action_cost'] ?? 1));
        $attack_bonus += (int) ($shared_action['attack_bonus_adjustment'] ?? 0);
        $extra_weapon_damage_dice = (int) ($shared_action['extra_weapon_damage_dice'] ?? 0);
        if ($level >= 18
          && isset($shared_action['extra_weapon_damage_dice_at_level_18'])) {
          $extra_weapon_damage_dice = (int) $shared_action['extra_weapon_damage_dice_at_level_18'];
        }
        if ($extra_weapon_damage_dice > 0
          && preg_match('/^(?<count>\d+)d(?<size>\d+)(?<rest>.*)$/', $damage_dice, $matches) === 1) {
          $damage_dice = ((int) $matches['count'] + $extra_weapon_damage_dice)
            . 'd' . $matches['size']
            . $matches['rest'];
        }
        $map_attack_count = max(1, (int) ($shared_action['map_attack_count'] ?? $map_attack_count));
        if (!empty($shared_action['damage_die_step'])
          && preg_match('/^(?<count>\d+)d(?<size>\d+)(?<rest>.*)$/', $damage_dice, $matches) === 1) {
          $two_hand_trait = '';
          foreach ($traits as $trait) {
            if (preg_match('/^two-hand\s+(\d+d\d+)$/i', (string) $trait, $trait_match) === 1) {
              $two_hand_trait = $trait_match[1];
              break;
            }
          }
          if ($two_hand_trait !== '' && !empty($shared_action['use_two_hand_trait'])) {
            $damage_dice = $two_hand_trait . $matches['rest'];
          }
          else {
            $die_steps = [4 => 6, 6 => 8, 8 => 10, 10 => 12, 12 => 12];
            $damage_dice = $matches['count'] . 'd'
              . ($die_steps[(int) $matches['size']] ?? (int) $matches['size'])
              . $matches['rest'];
          }
        }
      }
      $circumstance_damage_bonus = 0;
      $crossbow_ace = $canonical_state['features']['featEffects']['feat_overrides']['crossbow-ace'] ?? NULL;
      $is_crossbow = in_array(
        strtolower((string) ($weapon_stats['group'] ?? '')),
        ['crossbow'],
        TRUE
      ) || str_contains(strtolower($weapon_id), 'crossbow');
      if ($is_crossbow && is_array($crossbow_ace)
        && (!empty($params['reloaded_this_turn'])
          || (new RangerRuntimeService())->isPrey(
            $canonical_state,
            (string) ($params['target_id'] ?? '')
          ))) {
        $circumstance_damage_bonus += (int) (
          $crossbow_ace['next_hunt_prey_or_reload_strike_bonus'] ?? 2
        );
        if (!empty($crossbow_ace['simple_crossbow_die_step'])
          && strtolower((string) ($weapon_stats['category'] ?? '')) === 'simple'
          && preg_match('/^(?<count>\\d+)d(?<size>4|6|8|10|12)(?<rest>.*)$/', $damage_dice, $match)) {
          $steps = [4 => 6, 6 => 8, 8 => 10, 10 => 12, 12 => 12];
          $damage_dice = $match['count'] . 'd'
            . ($steps[(int) $match['size']] ?? (int) $match['size'])
            . $match['rest'];
        }
      }
      if (($shared_action['two_hand_circumstance_damage_bonus'] ?? '') === 'weapon_dice_count'
        && preg_match('/^(?<count>\d+)d/', $damage_dice, $matches) === 1) {
        foreach ($traits as $trait) {
          if (preg_match('/^two-hand\s+\d+d\d+$/i', (string) $trait) === 1) {
            $circumstance_damage_bonus += (int) $matches['count'];
            break;
          }
        }
      }
      if (($shared_action['circumstance_damage_bonus'] ?? '') === 'weapon_dice_count'
        && preg_match('/^(?<count>\d+)d/', $damage_dice, $matches) === 1) {
        $circumstance_damage_bonus = (int) $matches['count'];
        if ((int) ($weapon_def['hands'] ?? 0) >= 2) {
          $circumstance_damage_bonus += (int) ($shared_action['two_handed_circumstance_damage_bonus'] ?? 0);
        }
      }
      $rage_allows_thrown = $is_thrown
        && !empty($canonical_state['features']['featEffects']['feat_overrides']['raging-thrower']['thrown_attacks_gain_rage_melee_damage_bonus']);
      if (isset($this->rageRuntime)
        && $this->rageRuntime->isActive($canonical_state)
        && (!$is_ranged || $rage_allows_thrown)) {
        $is_rage_weapon = !$is_ranged || $is_thrown;
        $circumstance_damage_bonus += $this->rageRuntime->resolveDamageBonus(
          $canonical_state,
          [
            'traits' => $traits,
            'is_oversized' => !empty($weapon_input['is_oversized']),
            'is_unarmed' => strtolower((string) ($weapon_stats['category'] ?? '')) === 'unarmed',
            'is_rage_weapon' => $is_rage_weapon,
          ],
          $level
        );
      }
      if (!empty($canonical_state['shared_rage_state']['active'])
        && (!$is_ranged || $is_thrown)) {
        $circumstance_damage_bonus += (int) (
          $canonical_state['shared_rage_state']['damage_bonus'] ?? 0
        );
      }
      if (($canonical_state['rage_state']['battle_form']['source_id'] ?? '') ===
          'dragon-transformation') {
        $circumstance_damage_bonus += (int) (
          $canonical_state['rage_state']['battle_form']['damage_bonus'] ?? 0
        );
      }
      if ($action_id === 'power-attack') {
        $extra_weapon_damage_dice = $level >= 18 ? 3 : ($level >= 10 ? 2 : 1);
        if (preg_match('/^(?<count>\d+)d(?<size>\d+)(?<rest>.*)$/', $damage_dice, $matches) === 1) {
          $damage_dice = ((int) $matches['count'] + $extra_weapon_damage_dice)
            . 'd' . $matches['size']
            . $matches['rest'];
        }
        $action_traits = ['Flourish'];
        $map_attack_count = 2;
        $action_cost = 2;
      }
      elseif ($action_id === 'exacting-strike') {
        $action_traits = ['Press'];
        $map_attack_count = 2;
        $on_failure_do_not_increase_map = TRUE;
      }
      elseif ($action_id === 'sudden-charge') {
        $action_traits = ['Flourish', 'Open'];
        $action_cost = 2;
      }
      elseif ($action_id === 'spellstrike') {
        $action_traits = ['Flourish', 'Magus'];
        $action_cost = 2;
      }
      if (isset($shared_action['map_attack_count'])) {
        $map_attack_count = max(1, (int) $shared_action['map_attack_count']);
      }
      $size_reach_bonus_ft = match (strtolower((string) (
        $canonical_state['rage_state']['size_override'] ?? ''
      ))) {
        'large' => 5,
        'huge' => 10,
        default => 0,
      };

      $is_agile = FALSE;
      $is_finesse = FALSE;
      foreach ($traits as $trait) {
        if (strtolower(trim((string) $trait)) === 'agile') {
          $is_agile = TRUE;
        }
        if (strtolower(trim((string) $trait)) === 'finesse') {
          $is_finesse = TRUE;
        }
      }
      $swashbuckler = $is_swashbuckler
        ? new SwashbucklerRuntimeService()
        : NULL;
      $swash_weapon = [
        'type' => $is_ranged ? 'ranged' : 'melee',
        'traits' => $traits,
        'is_agile' => $is_agile,
        'is_finesse' => $is_finesse,
        'is_unarmed' => strtolower((string) (
          $weapon_stats['category'] ?? ''
        )) === 'unarmed',
      ];
      $swash_precise_ready = $swashbuckler
        && $swashbuckler->hasPanache($canonical_state)
        && $swashbuckler->qualifiesForPreciseStrike($swash_weapon);

      return [
        'weapon_id' => $weapon_id,
        'weapon_name' => $weapon_name,
        'attack_bonus' => $attack_bonus,
        'damage_dice' => $damage_dice,
        'damage_type' => $damage_type,
        'type' => $action_id === 'spirit-s-wrath' ? 'ranged' : ($is_ranged ? 'ranged' : 'melee'),
        'is_thrown' => $is_thrown,
        'range' => $action_id === 'spirit-s-wrath'
          ? (int) floor((int) ($shared_action['range_feet'] ?? 120) / 5)
          : (int) ($weapon_stats['range'] ?? 1),
        'target_distance_ft' => $target_distance_ft,
        'circumstance_attack_penalty' => $circumstance_attack_penalty,
        'point_blank_shot_active' => $point_blank_active,
        'point_blank_ignored_volley_penalty' => $point_blank_ignored_volley_penalty,
        'proficiency_rank' => $rank,
        'weapon_specialization_damage' => $specialization_bonus,
        'is_agile' => $is_agile,
        'is_finesse' => $is_finesse,
        'is_unarmed' => !empty($swash_weapon['is_unarmed']),
        'traits' => $traits,
        'category' => (string) ($weapon_stats['category'] ?? ''),
        'group' => in_array(
          strtolower((string) ($weapon_stats['group'] ?? '')),
          ['firearm'],
          TRUE
        ) ? 'firearm'
          : (str_contains(
              strtolower($weapon_id . ' ' . $weapon_name),
              'crossbow'
            ) ? 'crossbow' : (string) ($weapon_stats['group'] ?? '')),
        'hands' => (int) ($weapon_def['hands'] ?? 0),
        'spellstrike_spell_id' => (string) (
          $params['spellstrike_spell_id'] ?? ''
        ),
        'spellstrike_spell_rank' => (int) (
          $params['spellstrike_spell_rank'] ?? 0
        ),
        'spellstrike_spell_damage' => (int) (
          $params['spellstrike_spell_damage'] ?? 0
        ),
        'spellstrike_spell_damage_type' => (string) (
          $params['spellstrike_spell_damage_type'] ?? 'force'
        ),
        'cover_fire_target_ducks' => strtolower((string) (
          $params['cover_fire_choice']
          ?? $params['target_choice']
          ?? ''
        )) === 'duck',
        'reload' => (int) ($weapon_stats['reload'] ?? 0),
        'misfire' => (int) ($weapon_stats['misfire'] ?? 0),
        'action_id' => $action_id,
        'action_traits' => $action_traits,
        'action_cost' => $action_cost,
        'map_attack_count' => $map_attack_count,
        'on_failure_do_not_increase_map' => $on_failure_do_not_increase_map,
        'circumstance_damage_bonus' => $circumstance_damage_bonus,
        'reach_bonus_ft' => max(
          (int) ($shared_action['reach_bonus_ft'] ?? 0),
          $size_reach_bonus_ft
        ),
        'agile_map_penalties' => is_array($shared_action['agile_map_penalties'] ?? NULL)
          ? $shared_action['agile_map_penalties']
          : NULL,
        'natural_19_critical_on_success' => !empty($shared_action['natural_19_critical_on_success']),
        'critical_promotion_proficiency_rank' => (string) ($shared_action['requires_proficiency_rank'] ?? ''),
        'on_failure_damage_mode' => (string) ($shared_action['on_failure_damage_mode'] ?? ''),
        'bypass_all_resistance' => !empty($shared_action['bypass_all_resistance']),
        'hardness_multiplier' => is_numeric($shared_action['hardness_multiplier'] ?? NULL)
          ? (float) $shared_action['hardness_multiplier']
          : 1.0,
        'ends_turn' => !empty($shared_action['ends_turn']),
        'maximize_weapon_damage_dice' => !empty($shared_action['maximize_weapon_damage_dice']),
        'critical_extra_weapon_damage_dice' => (int) ($shared_action['critical_extra_weapon_damage_dice'] ?? 0),
        'critical_persistent_damage' => is_array($shared_action['critical_persistent_damage'] ?? NULL)
          ? $shared_action['critical_persistent_damage']
          : [],
        'ignore_concealed' => !empty($shared_action['ignore_concealed']),
        'ignore_cover' => !empty($shared_action['ignore_cover']),
        'hidden_flat_check_dc' => is_numeric($shared_action['hidden_flat_check_dc'] ?? NULL)
          ? (int) $shared_action['hidden_flat_check_dc']
          : NULL,
        'on_success_target_state' => is_array($shared_action['on_success_target_state'] ?? NULL)
          ? $shared_action['on_success_target_state']
          : [],
        'on_critical_success_target_state' => is_array($shared_action['on_critical_success_target_state'] ?? NULL)
          ? $shared_action['on_critical_success_target_state']
          : [],
        'frightened_damage_multiplier' => (int) ($shared_action['frightened_damage_multiplier'] ?? 0),
        'frightened_damage_multiplier_master_intimidation' => (int) (
          $shared_action['frightened_damage_multiplier_master_intimidation'] ?? 0
        ),
        'swashbuckler_precise_strike_flat' => $swash_precise_ready
          && $action_id !== 'confident-finisher'
          ? $swashbuckler->preciseStrikeFlat($canonical_state)
          : 0,
        'swashbuckler_precise_strike_finisher_dice' => $swash_precise_ready
          && $action_id === 'confident-finisher'
          ? $swashbuckler->preciseStrikeFinisherDice($canonical_state)
          : 0,
        'confident_finisher_failure_damage' => $swash_precise_ready
          && $action_id === 'confident-finisher'
          ? $swashbuckler->confidentFinisherFailureDamage($canonical_state)
          : 0,
        'forced_damage_roll' => is_array($params['forced_damage_roll'] ?? NULL)
          ? $params['forced_damage_roll']
          : NULL,
        'forced_attack_roll' => is_numeric($params['forced_attack_roll'] ?? NULL)
          ? (int) $params['forced_attack_roll']
          : NULL,
        'defer_damage' => !empty($weapon_input['defer_damage']),
        'defer_action_cost' => !empty($params['defer_action_cost']),
        'suppress_action_trait_policy' => !empty($params['suppress_action_trait_policy']),
        'map_attack_number' => is_numeric($weapon_input['map_attack_number'] ?? NULL)
          ? max(1, (int) $weapon_input['map_attack_number'])
          : NULL,
      ];
    }

    // Legacy fallback: accept a fully specified weapon object.
    if (!empty($weapon_input)) {
      $weapon = $weapon_input + [
        'attack_bonus' => (int) ($params['attack_bonus'] ?? 0),
        'damage_dice' => (string) ($params['damage_dice'] ?? '1d8'),
        'damage_type' => (string) ($params['damage_type'] ?? 'physical'),
        'is_agile' => !empty($params['is_agile']),
      ];
      $weapon['defer_damage'] = !empty($weapon_input['defer_damage']);
      $weapon['map_attack_number'] = is_numeric($weapon_input['map_attack_number'] ?? NULL)
        ? max(1, (int) $weapon_input['map_attack_number'])
        : NULL;
      $weapon['forced_attack_roll'] = is_numeric($params['forced_attack_roll'] ?? NULL)
        ? (int) $params['forced_attack_roll']
        : NULL;
      return $weapon;
    }

    return ['error' => 'Strike requires params.weapon.weapon_id (preferred) or a fully specified params.weapon object.'];
  }

  /**
   * Resolve Monk fist or active stance attack through one unarmed profile.
   *
   * @return array<string, mixed>
   */
  protected function resolveMonkUnarmedWeapon(
    array $character_state,
    string $action_id,
    array $weapon_input = []
  ): array {
    $profile = is_array($weapon_input['morph_profile'] ?? NULL)
      ? $weapon_input['morph_profile']
      : [
      'id' => 'fist',
      'damage' => '1d6',
      'damage_type' => 'bludgeoning',
      'group' => 'brawling',
      'traits' => ['agile', 'finesse', 'nonlethal', 'unarmed'],
    ];
    $arcane_fists = $character_state['features']['featEffects']['feat_overrides']['arcane-fists'] ?? NULL;
    if (is_array($arcane_fists)
      && strtolower((string) (
        $character_state['basicInfo']['class']
        ?? $character_state['class']
        ?? ''
      )) === 'magus') {
      $profile['damage'] = (string) (
        $arcane_fists['fist_damage_die'] ?? '1d6'
      );
      $profile['traits'][] = 'arcane';
    }
    $active_stance_ids = [];
    foreach ((array) (
      $character_state['stance_state']['active_stances'] ?? []
    ) as $stance) {
      if (is_array($stance)) {
        $active_stance_ids[] = strtolower((string) ($stance['stance_id'] ?? ''));
      }
    }
    $selected_stance = NULL;
    foreach ($active_stance_ids as $stance_id) {
      $stance_action = ClassFeatEffects::EFFECTS[$stance_id]['actions'][0] ?? NULL;
      if (is_array($stance_action['stance_strike'] ?? NULL)) {
        $profile = $stance_action['stance_strike'];
        $selected_stance = $stance_action;
        break;
      }
    }
    $fist_traits_add = array_values(array_unique(array_merge(
      (array) $profile['traits'],
      (array) (
        $character_state['features']['featEffects']['feat_overrides']['diamond-fists']['unarmed_traits_add']
        ?? []
      )
    )));
    $dice = (string) ($profile['damage'] ?? '1d6');
    if (!empty(
      $character_state['features']['featEffects']['feat_overrides']['diamond-fists']['forceful_unarmed_damage_die_step']
    ) && in_array('forceful', $fist_traits_add, TRUE)
      && preg_match('/^(\\d+)d(4|6|8|10|12)(.*)$/', $dice, $match)) {
      $steps = [4 => 6, 6 => 8, 8 => 10, 10 => 12, 12 => 12];
      $dice = $match[1] . 'd' . ($steps[(int) $match[2]] ?? (int) $match[2]) . $match[3];
    }
    $level = max(1, (int) (
      $character_state['basicInfo']['level']
      ?? $character_state['level']
      ?? 1
    ));
    $strength = (int) (
      $character_state['abilities']['strength']
      ?? $character_state['ability_scores']['strength']['score']
      ?? 10
    );
    $dexterity = (int) (
      $character_state['abilities']['dexterity']
      ?? $character_state['ability_scores']['dexterity']['score']
      ?? 10
    );
    $strength_mod = (int) floor(($strength - 10) / 2);
    $dexterity_mod = (int) floor(($dexterity - 10) / 2);
    $traits = array_map('strtolower', array_map('strval', $fist_traits_add));
    $attack_ability_mod = in_array('finesse', $traits, TRUE)
      ? max($strength_mod, $dexterity_mod)
      : $strength_mod;
    $rank = is_array($weapon_input['morph_profile'] ?? NULL)
      ? 'trained'
      : strtolower((string) (
        $character_state['class_proficiencies']['unarmed']
        ?? 'trained'
      ));
    $rank_bonus = match ($rank) {
      'trained' => 2,
      'expert' => 4,
      'master' => 6,
      'legendary' => 8,
      default => 0,
    };
    $rank_value = match ($rank) {
      'trained' => 1,
      'expert' => 2,
      'master' => 3,
      'legendary' => 4,
      default => 0,
    };
    $class_features = array_map(
      static fn($feature): string => strtolower((string) (
        is_array($feature) ? ($feature['id'] ?? $feature['name'] ?? '') : $feature
      )),
      (array) ($character_state['features']['classFeatures'] ?? [])
    );
    $specialization = in_array(
      'greater-weapon-specialization-monk',
      $class_features,
      TRUE
    ) ? $rank_value * 2 : (in_array(
      'weapon-specialization-monk',
      $class_features,
      TRUE
    ) ? $rank_value : 0);
    if (in_array('magus-greater-weapon-specialization', $class_features, TRUE)) {
      $specialization = $rank_value * 2;
    }
    elseif (in_array('magus-weapon-specialization', $class_features, TRUE)) {
      $specialization = max($specialization, $rank_value);
    }
    $damage_modifier = $strength_mod + $specialization;
    if ($damage_modifier !== 0) {
      $dice .= ($damage_modifier > 0 ? '+' : '') . $damage_modifier;
    }
    $overrides = $character_state['features']['featEffects']['feat_overrides'] ?? [];
    $minimum_roll = max(0, (int) (
      $overrides['monk-perfected-form']['first_unarmed_strike_minimum_roll']
      ?? 0
    ));
    return [
      'weapon_id' => (string) ($profile['id'] ?? 'fist'),
      'weapon_name' => ucwords(str_replace('-', ' ', (string) ($profile['id'] ?? 'fist'))),
      'attack_bonus' => $level + $rank_bonus + $attack_ability_mod,
      'damage_dice' => $dice,
      'damage_type' => (string) ($profile['damage_type'] ?? 'bludgeoning'),
      'proficiency_rank' => $rank,
      'weapon_specialization_damage' => $specialization,
      'is_agile' => in_array('agile', $traits, TRUE),
      'type' => 'melee',
      'range' => 1,
      'group' => 'brawling',
      'category' => 'unarmed',
      'action_id' => $action_id,
      'action_traits' => strtolower((string) (
        $character_state['basicInfo']['class']
        ?? $character_state['class']
        ?? ''
      )) === 'magus' ? ['Magus', 'Arcane'] : ['Monk'],
      'action_cost' => 1,
      'map_attack_count' => 1,
      'traits' => $traits,
      'is_unarmed' => TRUE,
      'circumstance_damage_bonus' => 0,
      'forced_attack_roll_minimum' => $minimum_roll,
      'persistent_on_hit' => is_array(
        $profile['persistent_on_hit'] ?? NULL
      ) ? $profile['persistent_on_hit'] : [],
      'critical_persistent_damage' => is_array($selected_stance['effects']['critical_persistent_damage'] ?? NULL)
        ? $selected_stance['effects']['critical_persistent_damage']
        : (isset($selected_stance['effects']['critical_persistent_damage'])
          ? [
              'condition' => 'persistent_damage_' . (string) (
                $selected_stance['effects']['critical_persistent_damage_type'] ?? 'bleed'
              ),
              'formula' => (string) $selected_stance['effects']['critical_persistent_damage'],
            ]
          : []),
      'stance_id' => (string) (
        is_array($selected_stance)
          ? $selected_stance['id']
          : ''
      ),
      'defer_action_cost' => !empty($weapon_input['defer_action_cost']),
      'defer_damage' => !empty($weapon_input['defer_damage']),
      'map_attack_number' => is_numeric($weapon_input['map_attack_number'] ?? NULL)
        ? (int) $weapon_input['map_attack_number']
        : NULL,
    ];
  }

  /**
   * Processes a strike action via the existing combat system.
   */
  protected function processStrike(int $encounter_id, string $actor_id, string $target_id, array $params, array &$game_state, array $dungeon_data = [], ?int $campaign_id = NULL): array {
    return $this->actionResolverRegistry->resolve(
      'strike',
      $encounter_id,
      $actor_id,
      $target_id,
      $params,
      $game_state,
      $dungeon_data,
      $campaign_id
    );
  }

  /**
   * Find a combat participant by encounter entity_id.
   */
  protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
    return $this->canonicalProjectionService->findEncounterParticipantByEntityId($encounter, $entity_id);
  }

  /**
   * Persist active-turn action economy to combat_participants.
   */
  protected function syncEncounterParticipantTurnResources(?int $encounter_id, array $game_state): void {
    if (!$encounter_id || !is_array($game_state['turn'] ?? NULL)) {
      return;
    }

    $entity_id = trim((string) ($game_state['turn']['entity'] ?? ''));
    if ($entity_id === '') {
      return;
    }

    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    if (!$encounter) {
      return;
    }

    $participant = $this->findEncounterParticipantByEntityId($encounter, $entity_id);
    $participant_id = (int) ($participant['id'] ?? 0);
    if ($participant_id <= 0) {
      return;
    }

    $fields = [
      'actions_remaining' => max(0, (int) ($game_state['turn']['actions_remaining'] ?? 0)),
      'attacks_this_turn' => max(0, (int) ($game_state['turn']['attacks_this_turn'] ?? 0)),
      'reaction_available' => !empty($game_state['turn']['reaction_available']) ? 1 : 0,
    ];

    try {
      $this->encounterStore->updateParticipant($participant_id, $fields);
    }
    catch (\Throwable $e) {
      $this->logger->warning('Encounter participant action sync failed: @error', ['@error' => $e->getMessage()]);
    }
  }

  /**
   * Load canonical round/turn state from the encounter store.
   */
  protected function loadCanonicalTurnState(int $encounter_id): ?array {
    return $this->canonicalProjectionService->loadCanonicalTurnState($encounter_id);
  }

  /**
   * Project canonical encounter state into game_state.
   */
  protected function syncGameStateWithCanonicalTurn(array &$game_state, array $canonical_turn): void {
    $this->canonicalProjectionService->syncGameStateWithCanonicalTurn($game_state, $canonical_turn);
  }

  /**
   * Applies NPC attitude adjustments to social check DCs when available.
   */
  protected function applyNpcAttitudeToSocialDc(int $base_dc, array $params, ?string $target_id, int $campaign_id): array {
    $attitude = $this->resolveNpcAttitude($params, $target_id, $campaign_id);
    if ($attitude === NULL) {
      return [
        'dc' => $base_dc,
        'base_dc' => $base_dc,
        'delta' => 0,
        'attitude' => NULL,
      ];
    }

    $dc_adjustments = new DcAdjustmentService();
    $delta = $dc_adjustments->attitudeDelta($attitude);

    return [
      'dc' => $dc_adjustments->adjustDcForNpcAttitude($base_dc, $attitude),
      'base_dc' => $base_dc,
      'delta' => $delta,
      'attitude' => $attitude,
    ];
  }

  /**
   * Resolves a normalized NPC attitude from explicit params or psychology data.
   */
  protected function resolveNpcAttitude(array $params, ?string $target_id, int $campaign_id): ?string {
    foreach (['npc_attitude', 'target_attitude', 'attitude'] as $key) {
      $normalized = $this->normalizeNpcAttitude($params[$key] ?? NULL);
      if ($normalized !== NULL) {
        return $normalized;
      }
    }

    $npc_target_id = $target_id ?: ($params['target_id'] ?? NULL);
    if (!$npc_target_id) {
      return NULL;
    }

    $actor_disposition = $this->resolveActorDispositionService();
    if ($actor_disposition instanceof ActorDispositionService) {
      $summary = $actor_disposition->getDispositionSummary($campaign_id, (string) $npc_target_id);
      $normalized = $this->normalizeNpcAttitude($summary['current_attitude'] ?? NULL);
      if ($normalized !== NULL) {
        return $normalized;
      }
    }

    try {
      $profile = $this->psychologyService->loadProfile($campaign_id, (string) $npc_target_id);
    }
    catch (\Throwable $e) {
      return NULL;
    }

    foreach (['current_attitude', 'attitude', 'initial_attitude'] as $key) {
      $normalized = $this->normalizeNpcAttitude($profile[$key] ?? NULL);
      if ($normalized !== NULL) {
        return $normalized;
      }
    }

    return NULL;
  }

  /**
   * Normalizes a candidate NPC attitude value.
   */
  protected function normalizeNpcAttitude(mixed $attitude): ?string {
    if (!is_string($attitude)) {
      return NULL;
    }

    $normalized = strtolower(trim($attitude));
    return isset(DcAdjustmentService::ATTITUDE_ADJUSTMENT[$normalized]) ? $normalized : NULL;
  }

  /**
   * REQ 2227/2231: Find a held shield in entity_ref equipment.
   *
   * Checks entity_ref['equipment']['held'] for any item with type 'shield'.
   * Returns the first found shield array, or NULL if none.
   */
  protected function findHeldShield(array $entity_data): ?array {
    $held = $entity_data['equipment']['held'] ?? [];
    foreach ($held as $item) {
      if (is_array($item) && ($item['type'] ?? '') === 'shield') {
        return $item;
      }
    }
    // Also check legacy flat shield slot.
    if (!empty($entity_data['shield']) && ($entity_data['shield']['type'] ?? '') === 'shield') {
      return $entity_data['shield'];
    }
    return NULL;
  }

  /**
   * REQ 2231: Write an updated shield back into entity_data['equipment']['held'].
   */
  protected function updateHeldShield(array $entity_data, array $updated_shield): array {
    $held = $entity_data['equipment']['held'] ?? [];
    foreach ($held as $key => $item) {
      if (is_array($item) && ($item['type'] ?? '') === 'shield') {
        $entity_data['equipment']['held'][$key] = $updated_shield;
        return $entity_data;
      }
    }
    // Legacy flat shield slot.
    if (isset($entity_data['shield'])) {
      $entity_data['shield'] = $updated_shield;
    }
    return $entity_data;
  }

  /**
   * Processes a stride action (movement during encounter, costs 1 action).
   *
   * REQ 2233-2236: Validates movement type and speed.
   * REQ 2237: Tracks diagonal count for 1-2-1-2 diagonal rule.
   * REQ 2247: is_forced flag skips speed validation (forced movement).
   * REQ 2249-2250: Difficult and greater difficult terrain cost applied.
   */
  protected function processStride(int $encounter_id, string $actor_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    return $this->encounterActionExecutor->processStride(
      $encounter_id,
      $actor_id,
      $params,
      $game_state,
      $dungeon_data,
      $campaign_id
    );
  }

  /**
   * Processes a spell cast during encounter.
   */
  protected function processCastSpell(int $encounter_id, string $actor_id, ?string $target_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    return $this->actionResolverRegistry->resolve(
      'cast_spell',
      $encounter_id,
      $actor_id,
      $target_id,
      $params,
      $game_state,
      $dungeon_data,
      $campaign_id
    );
  }

  /**
   * Processes an interact action during encounter (1 action).
   */
  protected function processInteract(int $encounter_id, string $actor_id, ?string $target_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    return $this->encounterActionExecutor->processInteract(
      $encounter_id,
      $actor_id,
      $target_id,
      $params,
      $game_state,
      $dungeon_data,
      $campaign_id
    );
  }

  /**
   * Apply a deterministic interact quest touchpoint when a target is present.
   */
  protected function applyInteractQuestTouchpoint(
    int $campaign_id,
    ?int $character_id,
    ?string $target_id,
    array $game_state,
    array $dungeon_data,
    string $matching_mode = 'direct_npc_dialogue'
  ): ?array {
    if (isset($dungeon_data['source_dungeon_id'])) {
      return NULL;
    }
    if (
      $campaign_id <= 0
      || !$character_id
      || $character_id <= 0
      || !is_string($target_id)
      || trim($target_id) === ''
    ) {
      return NULL;
    }

    /** @var \Drupal\dungeoncrawler_content\Service\QuestTouchpointService $quest_touchpoint_service */
    $quest_touchpoint_service = \Drupal::service('dungeoncrawler_content.quest_touchpoint');
    $room_id = (string) ($dungeon_data['active_room_id'] ?? ($game_state['encounter_context']['room_id'] ?? ''));
    $payload = [
      'character_id' => $character_id,
      'occurred_at' => time(),
      'touchpoint' => [
        'objective_type' => 'interact',
        'entity_ref' => $target_id,
        'npc_ref' => $target_id,
        'room_id' => $room_id,
        'confidence' => 'high',
        'matching_mode' => $matching_mode,
      ],
    ];

    return $quest_touchpoint_service->ingestEvent($campaign_id, $payload);
  }
  /**
   * Concludes the encounter (if not already ended) and emits a chat
   * narration + action-log event describing the final party/enemy
   * status so a full party wipe or full enemy defeat is always clearly
   * recorded, not just silently transitioned.
   *
   * @return array
   *   Event list to merge into the caller's npc_events (empty if the
   *   encounter was already concluded or there's no encounter to end).
   */
  protected function concludeEncounterWithOutcomeLog(?int $encounter_id, array &$game_state, array &$dungeon_data, int $campaign_id, mixed &$narration): array {
    if (!$encounter_id) {
      return [];
    }
    $encounter_row = $this->encounterStore->loadEncounter((int) $encounter_id);
    if (!is_array($encounter_row) || (string) ($encounter_row['status'] ?? '') !== 'active') {
      return [];
    }

    $outcome = $this->resolveEncounterOutcome($game_state);
    $this->combatEngine->endEncounter((int) $encounter_id, $outcome, 'all_but_one_team_defeated');

    $summary = $this->buildEncounterOutcomeSummary($game_state, $outcome);
    $narration = $summary['narration'];
    $room_id = $dungeon_data['active_room_id'] ?? ($game_state['encounter_context']['room_id'] ?? NULL);

    $reward_events = [];
    if ($outcome === 'victory') {
      $rewards = $this->awardEncounterVictoryRewards($game_state, $campaign_id);
      if ($rewards !== NULL) {
        $narration .= ' ' . $rewards['narration'];
        $reward_events[] = GameEventLogger::buildEvent('encounter_rewards', 'encounter', NULL, [
          'xp_awarded' => $rewards['xp_awarded'],
          'currency_gp_awarded' => $rewards['currency_gp_awarded'],
          'recipients' => $rewards['recipients'],
        ], $rewards['narration']);
      }
    }

    $this->queueNarrationEvent($campaign_id, $dungeon_data, [
      'type' => 'encounter_end',
      'speaker' => 'Narrator',
      'speaker_type' => 'narrator',
      'speaker_ref' => '',
      'content' => $narration,
      'visibility' => 'public',
    ], $room_id);

    return array_merge([
      GameEventLogger::buildEvent('encounter_end', 'encounter', NULL, [
        'outcome' => $outcome,
        'participants' => $summary['participants'],
      ], $narration),
    ], $reward_events);
  }

  /**
   * Awards PF2e-standard encounter-victory XP and currency to every
   * surviving player-team character once an encounter concludes in
   * victory. Familiars/companions do not receive XP independently in
   * core rules (they scale with their master's level), so only 'player'
   * team combatants are rewarded.
   *
   * XP per defeated enemy uses the same delta-based table already used
   * to budget encounter difficulty ({@see EncounterBalancer::computeCreatureXp()}).
   * Currency uses the same per-encounter GP budget already used for
   * wealth-by-level ({@see TreasureByLevelService::getLevelBudget()}),
   * split evenly across the surviving player characters.
   *
   * @return array{narration:string,xp_awarded:int,currency_gp_awarded:float,recipients:array}|null
   *   NULL if there's nothing to award (no defeated enemies or no
   *   resolvable player characters).
   */
  protected function awardEncounterVictoryRewards(array $game_state, int $campaign_id): ?array {
    $defeated_enemy_ids = [];
    $player_ids = [];
    foreach (($game_state['initiative_order'] ?? []) as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $entity_id = trim((string) ($participant['entity_id'] ?? ''));
      if ($entity_id === '') {
        continue;
      }
      $team = $this->normalizeCombatTeam((string) ($participant['team'] ?? ''));
      if ($team === 'enemy' && !empty($participant['is_defeated'])) {
        $defeated_enemy_ids[] = $entity_id;
      }
      elseif ($team === 'player') {
        $player_ids[] = $entity_id;
      }
    }
    if ($defeated_enemy_ids === [] || $player_ids === []) {
      return NULL;
    }

    $rows = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'uuid', 'version', 'instance_id', 'level', 'experience_points', 'character_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', array_merge($defeated_enemy_ids, $player_ids), 'IN')
      ->execute()
      ->fetchAllAssoc('instance_id', \PDO::FETCH_ASSOC);

    $player_rows = array_intersect_key($rows, array_flip($player_ids));
    if ($player_rows === []) {
      return NULL;
    }

    $player_levels = array_map(static fn(array $row): int => max(1, (int) ($row['level'] ?? 1)), $player_rows);
    $party_level = (int) round(array_sum($player_levels) / count($player_levels));
    $party_size = count($player_rows);

    $total_xp = 0;
    foreach ($defeated_enemy_ids as $enemy_id) {
      $enemy_level = max(1, (int) ($rows[$enemy_id]['level'] ?? 1));
      $total_xp += EncounterBalancer::computeCreatureXp($enemy_level, $party_level) ?? 0;
    }

    $treasure_service = \Drupal::service('dungeoncrawler_content.treasure_by_level');
    $budget = $treasure_service->getLevelBudget($party_level, $party_size);
    $currency_gp_total = (float) $budget['per_encounter_gp'];
    $currency_gp_share = $party_size > 0 ? round($currency_gp_total / $party_size, 2) : 0.0;

    $actor_commands = \Drupal::service('dungeoncrawler_content.actor_command_processor');
    $recipients = [];
    foreach ($player_rows as $instance_id => $row) {
      $character_data = json_decode((string) ($row['character_data'] ?? '{}'), TRUE);
      if (!is_array($character_data)) {
        $character_data = [];
      }
      $new_xp = (int) ($row['experience_points'] ?? 0) + $total_xp;
      $character_data['basicInfo']['experiencePoints'] = $new_xp;
      $current_gp = (float) ($character_data['currency']['gp'] ?? 0);
      $character_data['currency']['gp'] = $current_gp + $currency_gp_share;

      $receipt = $actor_commands->commitPrepared(
        (string) $row['uuid'],
        (int) ($row['version'] ?? 0),
        'actor.creation.save',
        [
          'experience_points' => $new_xp,
          'character_data' => json_encode(
            CharacterDocumentNormalizer::normalizePersistentCharacterPayload($character_data),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
          ),
        ],
        \Drupal::currentUser()
      );
      if (($receipt['committed'] ?? FALSE) !== TRUE) {
        throw new \RuntimeException('encounter_reward_actor_write_rejected');
      }
      $recipients[] = [
        'entity_id' => $instance_id,
        'xp_awarded' => $total_xp,
        'currency_gp_awarded' => $currency_gp_share,
      ];
    }

    $narration = $total_xp > 0 || $currency_gp_total > 0
      ? sprintf(
        'The party gains %d XP and recovers %s gp (%s gp each).',
        $total_xp,
        rtrim(rtrim(number_format($currency_gp_total, 2, '.', ''), '0'), '.'),
        rtrim(rtrim(number_format($currency_gp_share, 2, '.', ''), '0'), '.')
      )
      : '';

    return [
      'narration' => $narration,
      'xp_awarded' => $total_xp,
      'currency_gp_awarded' => $currency_gp_total,
      'recipients' => $recipients,
    ];
  }

  protected function processEndTurn(?int $encounter_id, ?string $actor_id, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    // processEndTurn() is the single universal entry point for turn-advance
    // logic — called from the auto-end-turn tail of processIntentCore()
    // (after ANY action type: strike, cast_spell, feat, hazard attack,
    // disarm/trip/shove, etc.), from routeEndTurnIntentExecution() for an
    // explicit end-turn, and recursively from itself after NPC autoplay.
    // Refresh the in-memory initiative order from the DB here, once, rather
    // than duplicating a refresh inside every individual action handler —
    // that was the bug: only processStrike() refreshed it, so a spell (or
    // any other non-strike action) that defeated the last combatant on a
    // team left is_defeated stale in game_state, and this function's
    // turn-advance loop kept selecting the (actually dead) combatant as
    // "next", freezing the encounter.
    // NOTE: loadEncounter() always re-sorts combat_participants by the DB
    // 'initiative' column (descending), and combat_participants has no
    // column for the in-memory-only 'delayed'/'delayed_actions_remaining'/
    // 'delay_until_actor_id' markers that buildDelayedInitiativePlan() sets
    // on $game_state['initiative_order'] entries. A wholesale replacement
    // here would silently discard BOTH the delay reorder AND the delayed
    // flag itself on every single call (this function runs after every
    // action), so a delayed actor's turn always reverted straight back to
    // its original initiative-order slot instead of resuming after its
    // chosen target. Merge fresh DB fields (hp/is_defeated/status/etc.)
    // into the existing in-memory order/positions instead, so any pending
    // delay reorder and its flags survive the refresh.
    $participant_mutations = [];
    if ($actor_id !== NULL) {
      foreach ($this->expireUnsustainedSpellEffects(
        $actor_id,
        $game_state
      ) as $expired) {
        $participant_mutations[] = [
          'spell_id' => $expired['spell_id'],
          'field' => 'spells.sustained',
          'to' => 'ended',
          'reason' => $expired['reason'],
          'expired_effects' => $expired['expired_effects'],
        ];
      }
    }
    if ($encounter_id) {
      $encounter_for_turn_refresh = $this->encounterStore->loadEncounter((int) $encounter_id);
      if ($encounter_for_turn_refresh && is_array($encounter_for_turn_refresh['participants'] ?? NULL)) {
        $game_state['initiative_order'] = $this->mergeRefreshedParticipantsPreservingOrder(
          $game_state['initiative_order'] ?? [],
          $encounter_for_turn_refresh['participants']
        );
        // Project the same fresh HP/is_defeated/conditions onto the map's
        // dungeon-entity runtime state so the map tab's unconscious/dead
        // indicator and hover tooltip stay in sync after every action, not
        // only after the narrow shove/forced-movement path that previously
        // called this projection directly.
        foreach ($this->applyEncounterParticipantsToDungeonData($encounter_for_turn_refresh['participants'], $dungeon_data) as $entity_id) {
          $participant_mutations[] = [
            'entity_id' => $entity_id,
            'field' => 'state.encounter_participant',
            'to' => 'synchronized',
          ];
        }
      }
    }

    $initiative_order = $game_state['initiative_order'] ?? [];
    if (empty($initiative_order)) {
      return [
        'turn_advanced' => FALSE,
        'next_entity' => NULL,
        'next_team' => NULL,
        'round' => $game_state['round'] ?? NULL,
        'new_round' => NULL,
        'round_advances' => 0,
        'npc_events' => [],
        'mutations' => $participant_mutations,
        'actions_remaining_before_end' => $game_state['turn']['actions_remaining'] ?? NULL,
      ];
    }
    $current_index = $game_state['turn']['index'] ?? 0;
    $actions_remaining_before_end = $game_state['turn']['actions_remaining'] ?? NULL;
    $npc_events = [];
    $npc_mutations = $participant_mutations;
    $new_round = NULL;
    $round_advances = 0;
    $narration = NULL;
    $phase_transition = NULL;

    // The action that just completed (a player strike/spell, or an NPC's
    // autoplayed attack from a prior recursive call) may already have
    // defeated the last combatant on an opposing team. Check for that
    // before doing any further turn-advance work so a party wipe or full
    // enemy defeat is concluded and logged immediately, rather than
    // waiting for (or silently skipping) a future turn transition.
    if ($this->isEncounterOver($game_state)) {
      $conclusion_events = $this->concludeEncounterWithOutcomeLog($encounter_id, $game_state, $dungeon_data, $campaign_id, $narration);
      // A full party wipe intentionally does NOT auto-transition back to
      // 'exploration' -- there is no living player-controlled combatant to
      // hand control back to, so this leaves the game in a frozen-but-
      // recoverable 'encounter' phase where the only reachable action is
      // the out-of-turn 'party_recovery' intent (see
      // EncounterPhaseHandler::validateIntent() and
      // ActorActionAvailabilityService::isPlayerPartyDefeated()). Victory
      // (and draw) still transition out immediately as before.
      $outcome = $this->resolveEncounterOutcome($game_state);
      return [
        'turn_advanced' => FALSE,
        'next_entity' => NULL,
        'next_team' => NULL,
        'round' => $game_state['round'] ?? NULL,
        'new_round' => NULL,
        'round_advances' => 0,
        'npc_events' => $conclusion_events,
        'mutations' => $participant_mutations,
        'actions_remaining_before_end' => $actions_remaining_before_end,
        'narration' => $narration,
        // Concluding the encounter must also move the campaign out of
        // 'encounter' phase — otherwise game_state['phase'] stays stuck
        // at 'encounter' forever (verified against every historically
        // "ended" encounter in the DB), which in turn keeps any
        // phase==='encounter'-gated logic (e.g. EncounterTurnGuard for
        // chat) permanently active even though the fight is over.
        'phase_transition' => ($conclusion_events !== [] && $outcome !== 'defeat')
          ? ['from' => 'encounter', 'to' => 'exploration', 'reason' => 'Encounter concluded.']
          : NULL,
      ];
    }

    // Tick end-of-turn conditions for the current combatant.
    if ($encounter_id && $actor_id) {
      $this->expireCurrentTurnReactionConditions(
        (string) $actor_id,
        $game_state
      );
      $this->expireDimTheLightHiddenState(
        (string) $actor_id,
        (int) $encounter_id,
        $game_state
      );
      $this->finishTurnActionReplayTurn(
        (string) $actor_id,
        $game_state
      );
      try {
        $encounter_row = $this->encounterStore->loadEncounter((int) $encounter_id);
        $participant = $encounter_row ? $this->findEncounterParticipantByEntityId($encounter_row, $actor_id) : NULL;
        $participant_id = (int) ($participant['id'] ?? 0);
        if ($participant_id > 0) {
          $npc_mutations = array_merge(
            $npc_mutations,
            $this->applyEndTurnMovementRequirements(
              $participant_id,
              (string) $actor_id,
              (int) $encounter_id,
              $game_state
            )
          );
          $this->conditionManager->tickConditions($participant_id, (int) $encounter_id);
          $this->applyActiveConditionFloors(
            $participant_id,
            (string) $actor_id,
            (int) $encounter_id
          );
          if ($this->combatEffectModifier !== NULL) {
            $this->combatEffectModifier->expireTargetEffectsForTrigger(
              'participant',
              (string) $actor_id,
              'end_of_turn'
            );
          }
          foreach ((array) ($encounter_row['participants'] ?? []) as $aura_participant) {
            $aura_data = json_decode((string) (
              $aura_participant['entity_ref'] ?? '{}'
            ), TRUE);
            if (!is_array($aura_data)
              || empty(
                $aura_data['features']['featEffects']['feat_overrides']['aura-of-courage']
              )
              || strtolower((string) ($aura_participant['team'] ?? '')) !==
                strtolower((string) ($participant['team'] ?? ''))
              || !$this->participantsWithinAuraRange(
                (array) $participant,
                (array) $aura_participant,
                15
              )) {
              continue;
            }
            $this->conditionManager->decrementCondition(
              $participant_id,
              'frightened',
              (int) $encounter_id,
              1
            );
            break;
          }
        }
      }
      catch (\Throwable $e) {
        $this->logger->warning('Condition tick failed: @error', ['@error' => $e->getMessage()]);
      }
    }

    // REQ 2222: Airborne entity that did NOT use a Fly action this turn begins falling.
    if ($actor_id) {
      try {
        $enc_fly_check = $encounter_id ? $this->encounterStore->loadEncounter($encounter_id) : NULL;
        $ptcp_fly_check = $enc_fly_check ? $this->findEncounterParticipantByEntityId($enc_fly_check, $actor_id) : NULL;
        if ($ptcp_fly_check) {
          $actor_index = $this->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
          if ($actor_index !== NULL) {
            $rage_expiration = $this->expireRageForEncounterActor(
              $dungeon_data['entities'][$actor_index],
              $campaign_id,
              (int) ($game_state['round'] ?? 0),
              $ptcp_fly_check
            );
            if (is_array($rage_expiration)) {
              $dungeon_data['entities'][$actor_index]['state']['rage_state'] =
                $rage_expiration['rage_state'] ?? [];
            }
          }
          $entity_fly = !empty($ptcp_fly_check['entity_ref']) ? json_decode($ptcp_fly_check['entity_ref'], TRUE) : [];
          if (!empty($entity_fly['airborne']) && empty($entity_fly['fly_used_this_turn'])) {
            // Trigger fall — apply fall damage (default 10 ft if elevation not tracked).
            $fall_feet = (int) ($entity_fly['elevation_ft'] ?? 10);
            if ($this->hpManager && $fall_feet > 0) {
              $this->hpManager->applyFallDamage((int) $ptcp_fly_check['id'], $fall_feet, $encounter_id);
            }
            $entity_fly['airborne'] = FALSE;
          }
          // Clear fly_used_this_turn for next turn.
          $entity_fly['fly_used_this_turn'] = FALSE;
          // Clear shield_raised (expires at start of next turn, cleared here).
          $entity_fly['shield_raised'] = FALSE;
          // Clear avert_gaze_active (expires at start of next turn).
          $entity_fly['avert_gaze_active'] = FALSE;
          $this->encounterStore->updateParticipant((int) $ptcp_fly_check['id'], ['entity_ref' => json_encode($entity_fly)]);
        }
      }
      catch (\Throwable $e) {
        $this->logger->warning('End-of-turn entity state clear failed: @error', ['@error' => $e->getMessage()]);
      }
    }

    // REQ 1648: Submerged character who did NOT Swim this turn sinks 10 ft at turn end.
    // Not applied on the turn they first entered water (swim_entered_water_this_turn flag).
    if ($actor_id) {
      try {
        $swim_actions = $game_state['turn']['swim_actions'][$actor_id] ?? 0;
        $entered_this_turn = !empty($game_state['turn']['entered_water'][$actor_id]);
        $submerged = !empty($game_state['entities'][$actor_id]['submerged']);
        if ($submerged && !$entered_this_turn && $swim_actions === 0) {
          // Sink 10 ft — record in game state; environment effects handled by GM/AI.
          if (!isset($game_state['entities'][$actor_id])) {
            $game_state['entities'][$actor_id] = [];
          }
          $game_state['entities'][$actor_id]['depth_ft'] = ((int) ($game_state['entities'][$actor_id]['depth_ft'] ?? 0)) + 10;
        }
        // Clear per-turn water entry flag.
        if (isset($game_state['turn']['entered_water'][$actor_id])) {
          unset($game_state['turn']['entered_water'][$actor_id]);
        }
        // Clear per-turn swim action counter.
        if (isset($game_state['turn']['swim_actions'][$actor_id])) {
          unset($game_state['turn']['swim_actions'][$actor_id]);
        }
      }
      catch (\Throwable $e) {
        $this->logger->warning('Swim end-of-turn check failed: @error', ['@error' => $e->getMessage()]);
      }
    }

    // Advance to next non-defeated combatant.
    $next_index = $current_index + 1;
    $wrapped = FALSE;

    // dc-cr-spells-ch07: Decrement round-based spell durations at start of caster's turn.
    // Spells stored in game_state['spells']['durations'][$actor_id][$spell_id]['rounds_remaining'].
    if ($actor_id && isset($game_state['spells']['durations'][$actor_id])) {
      foreach ($game_state['spells']['durations'][$actor_id] as $dur_spell_id => &$dur_data) {
        if (isset($dur_data['rounds_remaining'])) {
          $dur_data['rounds_remaining'] = (int) $dur_data['rounds_remaining'] - 1;
          if ($dur_data['rounds_remaining'] <= 0) {
            unset($game_state['spells']['durations'][$actor_id][$dur_spell_id]);
            // Also remove from sustained list if present.
            unset($game_state['spells']['sustained'][$actor_id][$dur_spell_id]);
          }
        }
      }
      unset($dur_data);
    }

    while (TRUE) {
      if ($next_index >= count($initiative_order)) {
        // Wrap to next round.
        $next_index = 0;
        $game_state['round'] = ($game_state['round'] ?? 1) + 1;
        $new_round = $game_state['round'];
        $round_advances++;
        $wrapped = TRUE;
      }

      // Safety: don't loop forever.
      if ($wrapped && $next_index > $current_index) {
        break;
      }

      $next_combatant = $initiative_order[$next_index] ?? NULL;
      if ($next_combatant && empty($next_combatant['is_defeated'])) {
        break;
      }
      $next_index++;
    }

    $next_entity = $initiative_order[$next_index]['entity_id'] ?? NULL;
    $next_team = $initiative_order[$next_index]['team'] ?? 'enemy';
    if (!$next_entity) {
      return [
        'turn_advanced' => FALSE,
        'next_entity' => NULL,
        'next_team' => NULL,
        'round' => $game_state['round'],
        'new_round' => $new_round,
        'round_advances' => $round_advances,
        'npc_events' => $npc_events,
        'mutations' => $npc_mutations,
        'actions_remaining_before_end' => $actions_remaining_before_end,
      ];
    }

    if ($encounter_id) {
      $next_actor_index = $this->findDungeonEntityIndexByInstanceId(
        $dungeon_data,
        (string) $next_entity
      );
      $next_encounter = $this->encounterStore->loadEncounter((int) $encounter_id);
      $next_participant = $next_encounter
        ? $this->findEncounterParticipantByEntityId($next_encounter, (string) $next_entity)
        : NULL;
      if ($next_actor_index !== NULL) {
        $this->applyRageTurnStartState(
          $dungeon_data['entities'][$next_actor_index],
          $campaign_id,
          $next_participant
        );
      }
    }

    $restored_delayed_actions = NULL;
    if (!empty($initiative_order[$next_index]['delayed'])) {
      $restored_delayed_actions = max(0, (int) ($initiative_order[$next_index]['delayed_actions_remaining'] ?? 0));
      $initiative_order[$next_index]['delayed'] = FALSE;
      unset($initiative_order[$next_index]['delayed_actions_remaining'], $initiative_order[$next_index]['delay_until_actor_id']);
      $game_state['initiative_order'] = $initiative_order;
    }

    // Update game_state turn.
    $game_state['turn'] = [
      'entity' => $next_entity,
      'index' => $next_index,
      'actions_remaining' => $restored_delayed_actions !== NULL ? $restored_delayed_actions : 3,
      'attacks_this_turn' => 0,
      'reaction_available' => TRUE,
      'delayed' => FALSE,
      'restricted_action_pools' => $this->buildRestrictedActionPoolsForActor(
        (string) $next_entity,
        $dungeon_data,
        $campaign_id
      ),
    ];
    $this->startTurnActionReplayTurn(
      (string) $next_entity,
      $game_state
    );
    $this->expireTemporaryHpAtSourceTurnStart(
      (string) $next_entity,
      (int) $encounter_id,
      $game_state
    );
    $this->applyTurnStartFastHealing(
      (string) $next_entity,
      (int) $encounter_id
    );

    if ($encounter_id) {
      try {
        $this->encounterStore->updateEncounter($encounter_id, [
          'turn_index' => $next_index,
          'current_round' => $game_state['round'],
        ]);
      }

      catch (\Throwable $e) {
        $this->logger->warning('Encounter store update failed: @error', ['@error' => $e->getMessage()]);
      }
    }

    if ($new_round) {
      $npc_events = array_merge($npc_events, $this->buildRoundStartEvents((int) $new_round, $game_state, $dungeon_data, $campaign_id));
    }
    if ($next_entity) {
      $npc_events = array_merge($npc_events, $this->buildTurnStartEvents((string) $next_entity, $game_state, $dungeon_data, $campaign_id));
      $npc_events = array_merge($npc_events, $this->buildTurnStartSearchEvents((string) $next_entity, $game_state, $dungeon_data, $campaign_id));
    }

    if ($next_team !== 'player' && $this->isRoomSceneMode($game_state)) {
      $room_id = trim((string) ($game_state['encounter_context']['room_id'] ?? ($dungeon_data['active_room_id'] ?? '')));
      if ($room_id !== '') {
        $bootstrap_context = $this->resolveBootstrapEncounterInitialization($room_id, $game_state, $dungeon_data, $campaign_id, (string) $next_entity, TRUE);
        if (!empty($bootstrap_context['combat_context']['should_trigger'])) {
          $exit_result = $this->onExit($game_state, $dungeon_data, $campaign_id);
          $npc_events = array_merge($npc_events, is_array($exit_result['events'] ?? NULL) ? $exit_result['events'] : []);
          $enter_result = $this->onEnter($bootstrap_context['combat_context'], $game_state, $dungeon_data, $campaign_id);
          $npc_events = array_merge($npc_events, is_array($enter_result['events'] ?? NULL) ? $enter_result['events'] : []);
          $current_turn_entity = (string) ($game_state['turn']['entity'] ?? '');
          return [
            'turn_advanced' => TRUE,
            'next_entity' => $current_turn_entity !== '' ? $current_turn_entity : $next_entity,
            'next_team' => $current_turn_entity !== '' ? $this->resolveInitiativeParticipantTeam($current_turn_entity, $game_state) : $next_team,
            'round' => $game_state['round'],
            'new_round' => $new_round,
            'round_advances' => $round_advances,
            'npc_events' => $npc_events,
            'mutations' => $npc_mutations,
            'actions_remaining_before_end' => $actions_remaining_before_end,
          ];
        }
      }
    }

    // If next combatant is non-player, auto-play hostile turns and pass room
    // dialogue turns for neutral/friendly actors while in room-scene mode.
    if ($next_team !== 'player') {
      $normalized_next_team = $this->normalizeCombatTeam((string) $next_team);
      $should_autoplay_in_room_scene = $this->isRoomSceneMode($game_state) && $normalized_next_team === 'enemy';
      $npc_result = ($encounter_id && (!$this->isRoomSceneMode($game_state) || $should_autoplay_in_room_scene))
        ? $this->autoPlayNpcTurn($encounter_id, $next_entity, $game_state, $dungeon_data, $campaign_id)
        : $this->passRoomActorTurn((string) $next_entity, $game_state, $dungeon_data, $campaign_id);
      if ($normalized_next_team === 'enemy') {
        $npc_events_for_turn = is_array($npc_result['events'] ?? NULL) ? $npc_result['events'] : [];
        $has_non_pass_action = FALSE;
        foreach ($npc_events_for_turn as $npc_event) {
          if (!is_array($npc_event)) {
            continue;
          }
          $event_type = strtolower(trim((string) ($npc_event['type'] ?? '')));
          if (!in_array($event_type, ['npc_choose_not_to_act', 'choose_not_to_act', 'auto_end_turn', 'end_turn'], TRUE)) {
            $has_non_pass_action = TRUE;
            break;
          }
        }
        if (!$has_non_pass_action) {
          $this->logger->warning('Enemy autoplay produced pass-only turn. actor={actor} mode={mode} encounter_id={encounter_id} round={round} team={team}', [
            'actor' => (string) $next_entity,
            'mode' => (string) ($game_state['encounter_context']['mode'] ?? ''),
            'encounter_id' => (int) ($game_state['encounter_id'] ?? 0),
            'round' => (int) ($game_state['round'] ?? 0),
            'team' => $normalized_next_team,
          ]);
        }
      }
      $npc_events = array_merge($npc_events, $npc_result['events'] ?? []);
      if (is_array($npc_result['mutations'] ?? NULL) && $npc_result['mutations'] !== []) {
        $npc_mutations = array_merge($npc_mutations, $npc_result['mutations']);
      }
      if (!empty($npc_result['runtime_workflow_pending'])) {
        return [
          'turn_advanced' => FALSE,
          'next_entity' => $next_entity,
          'next_team' => $next_team,
          'round' => $game_state['round'],
          'new_round' => $new_round,
          'round_advances' => $round_advances,
          'npc_events' => $npc_events,
          'mutations' => $npc_mutations,
          'actions_remaining_before_end' => $actions_remaining_before_end,
          'runtime_workflow_pending' => TRUE,
        ];
      }

      // After NPC turn, recursively advance. The recursive call's own
      // isEncounterOver() guard at the top of the function will conclude
      // and log the encounter outcome the moment one side is fully wiped,
      // rather than needing a duplicate check here.
      $further = $this->processEndTurn($encounter_id, $next_entity, $game_state, $dungeon_data, $campaign_id);
      $npc_events = array_merge($npc_events, $further['npc_events'] ?? []);
      if (is_array($further['mutations'] ?? NULL) && $further['mutations'] !== []) {
        $npc_mutations = array_merge($npc_mutations, $further['mutations']);
      }
      if (!$new_round && !empty($further['new_round'])) {
        $new_round = $further['new_round'];
      }
      $round_advances += (int) ($further['round_advances'] ?? 0);
      if ($narration === NULL && !empty($further['narration'])) {
        $narration = $further['narration'];
      }
      if ($phase_transition === NULL && !empty($further['phase_transition'])) {
        $phase_transition = $further['phase_transition'];
      }
    }

    return [
      'turn_advanced' => TRUE,
      'next_entity' => $next_entity,
      'next_team' => $next_team,
      'round' => $game_state['round'],
      'new_round' => $new_round,
      'round_advances' => $round_advances,
      'npc_events' => $npc_events,
      'mutations' => $npc_mutations,
      'actions_remaining_before_end' => $actions_remaining_before_end,
      'narration' => $narration,
      'phase_transition' => $phase_transition,
    ];
  }

  protected function applyEndTurnMovementRequirements(
    int $participant_id,
    string $actor_id,
    int $encounter_id,
    array &$game_state
  ): array {
    if ($this->combatEffectModifier === NULL) {
      return [];
    }
    $movement_actions = array_filter(
      (array) (
        $game_state['turn']['movement_actions'][$actor_id] ?? []
      )
    );
    $results = [];
    foreach ($this->combatEffectModifier->activeTargetPayloads(
      $actor_id,
      'end_turn_movement_requirement'
    ) as $payload) {
      $required_actions = array_map(
        'strtolower',
        array_map('strval', (array) (
          $payload['movement_actions'] ?? []
        ))
      );
      if ($required_actions === []
        || array_intersect(
          array_keys($movement_actions),
          $required_actions
        ) !== []) {
        continue;
      }
      if (!preg_match(
        '/^(?<count>\d+)d(?<sides>\d+)$/i',
        strtolower(trim((string) (
          $payload['damage_formula'] ?? ''
        ))),
        $formula
      )) {
        throw new \RuntimeException(
          'End-turn movement requirement has an invalid damage formula.'
        );
      }
      $cast_rank = max(1, (int) ($payload['cast_rank'] ?? 1));
      $base_rank = max(1, (int) ($payload['base_rank'] ?? 1));
      $step_ranks = max(1, (int) (
        $payload['heightened_step_ranks'] ?? 1
      ));
      $dice_steps = (int) floor(
        max(0, $cast_rank - $base_rank) / $step_ranks
      );
      $dice = max(1, (int) $formula['count'])
        + ($dice_steps
          * max(0, (int) ($payload['heightened_dice'] ?? 0)));
      $damage = 0;
      for ($index = 0; $index < $dice; $index++) {
        $damage += $this->numberGenerationService
          ->rollPathfinderDie((int) $formula['sides']);
      }
      $results[] = [
        'kind' => 'end_turn_movement_requirement',
        'actor_id' => $actor_id,
        'damage' => $this->hpManager->applyDamage(
          $participant_id,
          $damage,
          (string) ($payload['damage_type'] ?? 'mental'),
          [
            'action_id' => (string) (
              $payload['source_action_id']
              ?? 'spell:end-turn-movement-requirement'
            ),
            'actor_id' => $actor_id,
          ],
          $encounter_id,
          !empty($payload['nonlethal']),
          FALSE
        ),
      ];
    }
    return $results;
  }

  protected function applyActiveConditionFloors(
    int $participant_id,
    string $target_entity_ref,
    int $encounter_id
  ): void {
    if ($this->combatEffectModifier === NULL) {
      return;
    }
    foreach ($this->combatEffectModifier->activeTargetPayloads(
      $target_entity_ref,
      'condition_floor'
    ) as $payload) {
      $condition = strtolower(trim((string) (
        $payload['condition'] ?? ''
      )));
      $minimum = max(1, (int) ($payload['minimum'] ?? 1));
      if ($condition === '') {
        throw new \UnexpectedValueException(
          'Condition floor effect requires a condition.'
        );
      }
      $current = (int) (
        $this->conditionManager->getConditionValue(
          $participant_id,
          $condition,
          $encounter_id
        ) ?? 0
      );
      if ($current >= $minimum) {
        continue;
      }
      if ($current === 0) {
        $this->conditionManager->applyCondition(
          $participant_id,
          $condition,
          $minimum,
          ['type' => 'rounds', 'remaining' => 1],
          (string) ($payload['source_id'] ?? 'effect'),
          $encounter_id
        );
        continue;
      }
      $this->conditionManager->setConditionValueExact(
        $participant_id,
        $condition,
        $minimum,
        ['type' => 'rounds', 'remaining' => 1],
        (string) ($payload['source_id'] ?? 'effect'),
        $encounter_id
      );
    }
  }

  /**
   * End sustained spells that were not maintained on the actor's turn.
   *
   * @return array<int, array<string, mixed>>
   */
  private function expireUnsustainedSpellEffects(
    string $actor_id,
    array &$game_state
  ): array {
    $round = (int) ($game_state['round'] ?? 1);
    $expired = [];
    foreach ((array) (
      $game_state['spells']['sustained'][$actor_id] ?? []
    ) as $spell_id => $sustained) {
      if (!is_array($sustained)) {
        continue;
      }
      $start_round = (int) ($sustained['start_round'] ?? $round);
      $last_sustained = (int) (
        $sustained['last_sustained_round'] ?? 0
      );
      $maximum_rounds = is_numeric($sustained['max_rounds'] ?? NULL)
        ? (int) $sustained['max_rounds']
        : NULL;
      $reason = NULL;
      if (is_numeric($sustained['expires_at'] ?? NULL)
        && (int) $sustained['expires_at'] <= time()) {
        $reason = 'duration_expired';
      }
      elseif ($maximum_rounds !== NULL
        && $round - $start_round >= $maximum_rounds) {
        $reason = 'maximum_duration';
      }
      elseif ($round > $start_round
        && $last_sustained !== $round) {
        $reason = 'not_sustained';
      }
      if ($reason === NULL) {
        continue;
      }
      $expired_effects = $this->encounterActionExecutor
        ->dismissCanonicalSpellEffects($sustained);
      $this->removeDismissedSummonsFromGameState(
        $game_state,
        $expired_effects
      );
      unset(
        $game_state['spells']['sustained'][$actor_id][$spell_id]
      );
      $expired[] = [
        'spell_id' => (string) $spell_id,
        'reason' => $reason,
        'expired_effects' => $expired_effects,
      ];
    }
    return $expired;
  }

  /**
   * Build one actor's restricted turn pools from canonical feat effects.
   *
   * @return array<int, array<string, mixed>>
   */
  protected function buildRestrictedActionPoolsForActor(
    string $actor_id,
    array $dungeon_data,
    int $campaign_id,
    bool $start_turn = TRUE
  ): array {
    if ($start_turn) {
      $this->actionAvailability->startMindControlledTurn($actor_id);
    }
    $index = $this->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
    if ($index === NULL) {
      return [];
    }
    $state = $this->loadCanonicalCharacterState(
      $dungeon_data['entities'][$index],
      $campaign_id
    );
    $pools = TurnActionPoolService::buildRestrictedPools(
      array_values((array) ($state['features']['featEffects']['feat_overrides'] ?? []))
    );
    if ($this->combatEffectModifier !== NULL) {
      foreach ($this->combatEffectModifier->activeTargetPayloads(
        $actor_id,
        'restricted_action_pool'
      ) as $payload) {
        $pools[] = [
          'source_id' => (string) (
            $payload['definition_id'] ?? 'active-effect'
          ),
          'allowed_scope' => '',
          'allowed_scopes' => array_values(array_map(
            'strtolower',
            array_map('strval', (array) (
              $payload['allowed_scopes'] ?? []
            ))
          )),
          'remaining' => max(0, (int) (
            $payload['remaining'] ?? 1
          )),
          'expires' => (string) (
            $payload['expires'] ?? 'end_of_turn'
          ),
        ];
      }
    }
    return $pools;
  }

  /**
   * Refresh combatant fields from freshly loaded DB rows without discarding
   * the current in-memory ordering or any in-memory-only annotations (e.g.
   * the delay-turn 'delayed'/'delayed_actions_remaining'/
   * 'delay_until_actor_id' markers, which have no backing DB column).
   *
   * combat_participants has no persisted "turn order" concept beyond the
   * 'initiative' column, so loadEncounter() always re-sorts by initiative.
   * A delayed actor's reordering therefore only exists in
   * $game_state['initiative_order'] — this merge keeps that array's order
   * and annotations intact while still picking up authoritative HP/
   * is_defeated/status/position/conditions updates from the DB.
   *
   * @param array $current_order
   *   The in-memory initiative order (authoritative for ordering/flags).
   * @param array $refreshed_participants
   *   Freshly loaded DB participant rows (authoritative for live combat state).
   *
   * @return array<int, array>
   */
  protected function mergeRefreshedParticipantsPreservingOrder(array $current_order, array $refreshed_participants): array {
    if ($current_order === []) {
      return array_values($refreshed_participants);
    }

    $refreshed_by_entity_id = [];
    foreach ($refreshed_participants as $refreshed_row) {
      $entity_id = trim((string) ($refreshed_row['entity_id'] ?? ''));
      if ($entity_id !== '') {
        $refreshed_by_entity_id[$entity_id] = $refreshed_row;
      }
    }

    $merged = [];
    $seen_entity_ids = [];
    foreach ($current_order as $existing_entry) {
      if (!is_array($existing_entry)) {
        continue;
      }
      $entity_id = trim((string) ($existing_entry['entity_id'] ?? ''));
      if ($entity_id !== '' && isset($refreshed_by_entity_id[$entity_id])) {
        // DB fields win for live combat state; in-memory-only annotations
        // (delayed/delayed_actions_remaining/delay_until_actor_id, or any
        // other key the DB row doesn't carry) are preserved from the
        // existing entry since array_merge() only overwrites matching keys.
        $merged[] = array_merge($existing_entry, $refreshed_by_entity_id[$entity_id]);
        $seen_entity_ids[$entity_id] = TRUE;
      }
      else {
        $merged[] = $existing_entry;
      }
    }

    // Append any DB participant not already represented in-memory (e.g. a
    // reinforcement added mid-encounter after the in-memory order was built).
    foreach ($refreshed_participants as $refreshed_row) {
      $entity_id = trim((string) ($refreshed_row['entity_id'] ?? ''));
      if ($entity_id !== '' && !isset($seen_entity_ids[$entity_id])) {
        $merged[] = $refreshed_row;
      }
    }

    return $merged;
  }

  /**
   * Reorder initiative for a delayed actor and determine the next turn anchor.
   */
  protected function buildDelayedInitiativePlan(
    array $initiative_order,
    string $actor_id,
    int $current_index,
    int $remaining_actions,
    ?string $delay_after_actor_id = NULL
  ): array {
    $original_order = array_values($initiative_order);
    $actor_index = $this->findInitiativeActorIndex($original_order, $actor_id);
    if ($actor_index === NULL) {
      $actor_index = max(0, $current_index);
    }

    $actor_entry = $original_order[$actor_index] ?? ['entity_id' => $actor_id];
    $actor_entry['delayed'] = TRUE;
    $actor_entry['delayed_actions_remaining'] = max(0, $remaining_actions);
    if ($delay_after_actor_id !== NULL && $delay_after_actor_id !== '') {
      $actor_entry['delay_until_actor_id'] = $delay_after_actor_id;
    }

    array_splice($original_order, $actor_index, 1);

    // Default (no explicit delay-until target): delay only until immediately
    // after the very next actor in turn order, not until the end of the
    // round. After splicing the delayed actor out, the actor who was next
    // shifted down to $actor_index, so inserting at $actor_index + 1 places
    // the delayed actor right behind them -- matching PF2e-style delay
    // semantics of "step aside for one actor, then resume your turn."
    $insert_at = min($actor_index + 1, count($original_order));
    if ($delay_after_actor_id !== NULL && $delay_after_actor_id !== '') {
      $target_original_index = $this->findInitiativeActorIndex($initiative_order, $delay_after_actor_id);
      if ($target_original_index !== NULL && $target_original_index > $actor_index) {
        $target_reordered_index = $this->findInitiativeActorIndex($original_order, $delay_after_actor_id);
        if ($target_reordered_index !== NULL) {
          $insert_at = $target_reordered_index + 1;
        }
      }
    }

    array_splice($original_order, $insert_at, 0, [$actor_entry]);
    $reordered = array_values($original_order);

    $all_delayed = $this->allActiveInitiativeActorsDelayed($reordered);
    if ($all_delayed) {
      return [
        'initiative_order' => $reordered,
        'pre_advance_index' => max(0, count($reordered) - 1),
      ];
    }

    $reduced_without_actor = array_values(array_filter(
      $reordered,
      static fn(array $participant): bool => (string) ($participant['entity_id'] ?? '') !== $actor_id
    ));
    $next_actor = NULL;
    if ($actor_index < count($reduced_without_actor)) {
      $next_actor = (string) ($reduced_without_actor[$actor_index]['entity_id'] ?? '');
    }
    if ($next_actor === '' || $next_actor === NULL) {
      $next_actor = (string) ($reduced_without_actor[0]['entity_id'] ?? '');
    }

    $next_index = $this->findInitiativeActorIndex($reordered, $next_actor);
    if ($next_index === NULL) {
      $next_index = 0;
    }

    $pre_advance_index = $next_index - 1;
    if ($pre_advance_index < 0) {
      $pre_advance_index = -1;
    }
    if ($next_index > 0 && $pre_advance_index < 0) {
      $pre_advance_index = max(0, count($reordered) - 1);
    }

    return [
      'initiative_order' => $reordered,
      'pre_advance_index' => $pre_advance_index,
    ];
  }

  /**
   * Find an actor inside the initiative order.
   */
  protected function findInitiativeActorIndex(array $initiative_order, string $actor_id): ?int {
    foreach ($initiative_order as $index => $participant) {
      if ((string) ($participant['entity_id'] ?? '') === $actor_id) {
        return (int) $index;
      }
    }

    return NULL;
  }

  /**
   * Determine whether every active participant is currently delayed.
   */
  protected function allActiveInitiativeActorsDelayed(array $initiative_order): bool {
    $active_count = 0;
    foreach ($initiative_order as $participant) {
      if (!is_array($participant) || !empty($participant['is_defeated'])) {
        continue;
      }
      $active_count++;
      if (empty($participant['delayed'])) {
        return FALSE;
      }
    }

    return $active_count > 0;
  }

  /**
   * Check a Champion aura radius using encounter hex positions.
   */
  protected function participantsWithinAuraRange(
    array $target,
    array $source,
    int $feet
  ): bool {
    $target_h3 = strtolower(trim((string) ($target['position_h3'] ?? '')));
    $source_h3 = strtolower(trim((string) ($source['position_h3'] ?? '')));
    if ($target_h3 === '' || $source_h3 === '') {
      throw new \RuntimeException('Aura range requires canonical H3 positions.');
    }
    $distance = H3SpatialHelper::h3GridDistance($target_h3, $source_h3);
    return $distance * 5 <= $feet;
  }

  // =========================================================================
  // NPC Auto-play.
  // =========================================================================
}
