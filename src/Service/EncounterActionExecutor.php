<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Executes encounter actions while preserving handler-level contracts.
 */
class EncounterActionExecutor {

  protected CombatEncounterStore $encounterStore;
  protected CombatEngine $combatEngine;
  protected MagicItemService $magicItemService;
  protected RoomChatService $roomChatService;
  protected CharacterStateService $characterStateService;
  protected SpellCatalogService $spellCatalog;
  protected NumberGenerationService $numberGenerationService;
  protected CombatCalculator $combatCalculator;
  protected CanonicalProjectionService $canonicalProjectionService;
  protected CombatResolutionContractService $combatResolutionContractService;
  protected UnifiedDamageEngine $unifiedDamageEngine;
  protected ?SpellEffectResolverService $spellEffectResolver;
  protected ?SpellFeatActionDataValidatorService $rulesDataValidator;
  protected UnifiedMovementEngine $unifiedMovementEngine;
  protected ?MovementResolverService $movementResolver;
  protected ?ActorDispositionService $actorDispositionService;
  protected ?DispositionMutationClassifierService $dispositionMutationClassifierService;
  protected ?RelationshipAttitudeService $relationshipAttitudeService;
  protected ?RelationshipsActorIdentityResolverService $relationshipsActorIdentityResolverService;
  protected ?InstitutionMembershipService $institutionMembershipService;
  protected ActionTargetingService $actionTargetingService;
  protected LoggerInterface $logger;
  protected ReactionWindowService $reactionWindow;
  protected ?AreaResolverService $areaResolver;
  protected ?AoeTargetSelectionService $aoeTargetSelection;
  protected ?EffectApplicationService $effectApplication;
  protected ?EffectAreaTargetResolverService $effectAreaTargetResolver;

  public function __construct(
    CombatEncounterStore $encounter_store,
    CombatEngine $combat_engine,
    MagicItemService $magic_item_service,
    RoomChatService $room_chat_service,
    CharacterStateService $character_state_service,
    SpellCatalogService $spell_catalog,
    NumberGenerationService $number_generation_service,
    CombatCalculator $combat_calculator,
    CanonicalProjectionService $canonical_projection_service,
    CombatResolutionContractService $combat_resolution_contract_service,
    LoggerChannelFactoryInterface $logger_factory,
    ?MovementResolverService $movement_resolver = NULL,
    ?ActorDispositionService $actor_disposition_service = NULL,
    ?DispositionMutationClassifierService $disposition_mutation_classifier_service = NULL,
    ?ActionTargetingService $action_targeting_service = NULL,
    ?UnifiedDamageEngine $unified_damage_engine = NULL,
    ?UnifiedMovementEngine $unified_movement_engine = NULL,
    ?RelationshipAttitudeService $relationship_attitude_service = NULL,
    ?RelationshipsActorIdentityResolverService $relationships_actor_identity_resolver_service = NULL,
    ?InstitutionMembershipService $institution_membership_service = NULL,
    ?SpellEffectResolverService $spell_effect_resolver = NULL,
    ?SpellFeatActionDataValidatorService $rules_data_validator = NULL,
    ?ReactionWindowService $reaction_window = NULL,
    ?AreaResolverService $area_resolver = NULL,
    ?AoeTargetSelectionService $aoe_target_selection = NULL,
    ?EffectApplicationService $effect_application = NULL,
    ?EffectAreaTargetResolverService $effect_area_target_resolver = NULL
  ) {
    $this->encounterStore = $encounter_store;
    $this->combatEngine = $combat_engine;
    $this->magicItemService = $magic_item_service;
    $this->roomChatService = $room_chat_service;
    $this->characterStateService = $character_state_service;
    $this->spellCatalog = $spell_catalog;
    $this->numberGenerationService = $number_generation_service;
    $this->combatCalculator = $combat_calculator;
    $this->canonicalProjectionService = $canonical_projection_service;
    $this->combatResolutionContractService = $combat_resolution_contract_service;
    $this->logger = $logger_factory->get('dungeoncrawler');
    $this->movementResolver = $movement_resolver;
    $this->actorDispositionService = $actor_disposition_service;
    $this->dispositionMutationClassifierService = $disposition_mutation_classifier_service;
    $this->relationshipAttitudeService = $relationship_attitude_service;
    $this->relationshipsActorIdentityResolverService = $relationships_actor_identity_resolver_service;
    $this->institutionMembershipService = $institution_membership_service;
    $this->spellEffectResolver = $spell_effect_resolver;
    $this->rulesDataValidator = $rules_data_validator;
    $this->reactionWindow = $reaction_window ?? new ReactionWindowService();
    $this->areaResolver = $area_resolver;
    $this->aoeTargetSelection = $aoe_target_selection;
    $this->effectApplication = $effect_application;
    $this->effectAreaTargetResolver = $effect_area_target_resolver;
    $this->actionTargetingService = $action_targeting_service ?? new ActionTargetingService();
    $this->unifiedDamageEngine = $unified_damage_engine ?? new UnifiedDamageEngine(
      $encounter_store,
      $number_generation_service,
      $combat_resolution_contract_service
    );
    $this->unifiedMovementEngine = $unified_movement_engine ?? new UnifiedMovementEngine(
      $combat_resolution_contract_service
    );
  }

  /**
   * Apply grouped compound/action damage through the canonical effect path.
   *
   * @param array<string, array<string, int>> $damage_by_target
   *
   * @return array<string, mixed>
   */
  public function applyDamageBatch(
    int $encounter_id,
    string $source_entity_ref,
    array $damage_by_target,
    string $action_id
  ): array {
    if ($this->effectApplication === NULL) {
      throw new \RuntimeException(
        'Damage batching requires the canonical effect application service.'
      );
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    if (!is_array($encounter)) {
      throw new \RuntimeException(
        "Encounter {$encounter_id} is unavailable for damage batching."
      );
    }
    $source = $this->findEncounterParticipantByEntityId(
      $encounter,
      $source_entity_ref
    );
    if (!is_array($source)) {
      throw new \RuntimeException(
        "Damage batch source '{$source_entity_ref}' is unavailable."
      );
    }
    $targets = [];
    foreach ($damage_by_target as $target_ref => $by_type) {
      $target = $this->findEncounterParticipantByEntityId(
        $encounter,
        (string) $target_ref
      );
      if (!is_array($target)) {
        throw new \RuntimeException(
          "Damage batch target '{$target_ref}' is unavailable."
        );
      }
      $components = [];
      foreach ($by_type as $damage_type => $amount) {
        if ((int) $amount <= 0) {
          continue;
        }
        $components[] = [
          'amount' => (int) $amount,
          'damage_type' => (string) $damage_type,
        ];
      }
      if ($components === []) {
        continue;
      }
      $targets[] = [
        'target' => [
          'scope' => 'participant',
          'id' => (string) $target_ref,
          'entity_ref' => (string) $target_ref,
          'participant_id' => (int) $target['id'],
        ],
        'mutations' => [[
          'kind' => 'damage',
          'delivery' => 'attack',
          'components' => $components,
          'source' => [
            'action_id' => $action_id,
            'attacker' => (int) $source['id'],
          ],
        ]],
      ];
    }
    if ($targets === []) {
      return [
        'target_results' => [],
        'damage_packets' => [],
        'state_effect_packets' => [],
      ];
    }
    return $this->effectApplication->apply([
      'contract_version' => 'effect-batch-v1',
      'action_id' => $action_id,
      'source' => [
        'scope' => 'participant',
        'id' => $source_entity_ref,
        'entity_ref' => $source_entity_ref,
        'participant_id' => (int) $source['id'],
      ],
      'targets' => $targets,
    ], [
      'encounter_id' => $encounter_id,
      'action_id' => $action_id,
      'source' => [
        'scope' => 'participant',
        'id' => $source_entity_ref,
        'participant_id' => (int) $source['id'],
      ],
    ]);
  }

  /**
   * Apply arbitrary resolved mutations through one participant batch.
   *
   * @param array<int, array{target:string,mutations:array<int,array<string,mixed>>}> $targets
   *
   * @return array<string, mixed>
   */
  public function applyParticipantMutationBatch(
    int $encounter_id,
    string $source_entity_ref,
    array $targets,
    string $action_id
  ): array {
    if ($this->effectApplication === NULL) {
      throw new \RuntimeException(
        'Effect batching requires the canonical effect application service.'
      );
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    if (!is_array($encounter)) {
      throw new \RuntimeException(
        "Encounter {$encounter_id} is unavailable for effect batching."
      );
    }
    $source = $this->findEncounterParticipantByEntityId(
      $encounter,
      $source_entity_ref
    );
    if (!is_array($source)) {
      throw new \RuntimeException(
        "Effect batch source '{$source_entity_ref}' is unavailable."
      );
    }
    $resolved_targets = [];
    foreach ($targets as $target_spec) {
      $target_ref = (string) ($target_spec['target'] ?? '');
      $target = $this->findEncounterParticipantByEntityId(
        $encounter,
        $target_ref
      );
      if (!is_array($target)) {
        throw new \RuntimeException(
          "Effect batch target '{$target_ref}' is unavailable."
        );
      }
      $resolved_targets[] = [
        'target' => [
          'scope' => 'participant',
          'id' => $target_ref,
          'entity_ref' => $target_ref,
          'participant_id' => (int) $target['id'],
        ],
        'mutations' => (array) ($target_spec['mutations'] ?? []),
      ];
    }
    return $this->effectApplication->apply([
      'contract_version' => 'effect-batch-v1',
      'action_id' => $action_id,
      'source' => [
        'scope' => 'participant',
        'id' => $source_entity_ref,
        'entity_ref' => $source_entity_ref,
        'participant_id' => (int) $source['id'],
      ],
      'targets' => $resolved_targets,
    ], [
      'encounter_id' => $encounter_id,
      'action_id' => $action_id,
      'source' => [
        'scope' => 'participant',
        'id' => $source_entity_ref,
        'participant_id' => (int) $source['id'],
      ],
    ]);
  }

  /**
   * Resolve a feat area through the canonical AOE + spell effect consumers.
   *
   * @param array<string, mixed> $params
   *
   * @return array<string, mixed>
   */
  public function processAreaFeat(
    int $encounter_id,
    string $actor_id,
    array $params,
    array &$game_state,
    array $dungeon_data = []
  ): array {
    if (!$this->spellEffectResolver) {
      throw new \RuntimeException('Canonical spell/area effect resolver is unavailable.');
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $actor = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $actor_id)
      : NULL;
    if (!is_array($actor) || !is_array($encounter)) {
      throw new \RuntimeException('Area feat actor or encounter is unavailable.');
    }
    $template = $this->normalizeAreaTemplate($params, $params);
    if ($template === NULL) {
      throw new \RuntimeException('Area feat requires an area template.');
    }
    $refs = $this->resolveAreaTargetRefs($encounter, $actor, [], $template);
    $selection = $this->resolveInteractiveAoeTargets(
      $encounter,
      $actor,
      $refs,
      $template,
      $params,
      $game_state,
      $dungeon_data
    );
    if (!empty($selection['awaiting_target_selection'])) {
      return $selection;
    }
    $refs = (array) (
      $selection['target_set'] ?? $selection['target_refs'] ?? []
    );
    $entity_ref = json_decode((string) ($actor['entity_ref'] ?? '{}'), TRUE);
    $entity_ref = is_array($entity_ref) ? $entity_ref : [];
    $level = max(1, (int) (
      $params['character_level']
      ?? $entity_ref['level']
      ?? $entity_ref['character_level']
      ?? 1
    ));
    $formula = (string) ($params['damage_formula'] ?? '');
    if ($formula === 'level_d6') {
      $formula = $level . 'd6';
    }
    $damage_type = strtolower(trim((string) (
      $params['damage_type']
      ?? $entity_ref['rage_state']['dragon_damage_type']
      ?? 'fire'
    )));
    $damage = $formula !== '' && $formula !== '0' ? [[
      'formula' => $formula,
      'type' => $damage_type,
    ]] : [];
    $spell = [
      'id' => (string) ($params['feat_id'] ?? 'area-feat'),
      'name' => (string) ($params['feat_name'] ?? 'Area Feat'),
      'rank' => $level,
      'damage' => $damage,
      'save_type' => (string) ($params['save_type'] ?? 'basic_reflex'),
      'conditions_caused' => is_array($params['conditions_caused'] ?? NULL)
        ? $params['conditions_caused']
        : [],
      'effects' => [
        'outcomes' => is_array($params['outcomes'] ?? NULL)
          ? $params['outcomes']
          : [],
        'mutations' => is_array($params['mutations'] ?? NULL)
          ? $params['mutations']
          : [],
      ],
    ];
    $spell_dc = (int) (
      $params['class_dc']
      ?? $entity_ref['class_dc']
      ?? 10
    );
    $resolution = $this->spellEffectResolver->resolve(
      $encounter_id,
      $actor_id,
      $refs,
      $spell,
      $level,
      $spell_dc,
      0,
      (int) ($params['action_cost'] ?? 2),
      NULL
    );
    $resolution['target_refs'] = $refs;
    $resolution['area_template'] = $template;
    $resolution['feat_id'] = (string) ($params['feat_id'] ?? '');
    return $resolution;
  }

  /**
   * Resolve a target-scoped save/damage feat through the shared spell effect
   * consumer.
   *
   * @param array<string, mixed> $params
   *
   * @return array<string, mixed>
   */
  public function processTargetedSaveFeat(
    int $encounter_id,
    string $actor_id,
    string $target_id,
    array $params,
    array &$game_state
  ): array {
    if (!$this->spellEffectResolver) {
      throw new \RuntimeException('Canonical save/damage effect resolver is unavailable.');
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $actor = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $actor_id)
      : NULL;
    $target = $encounter
      ? $this->findEncounterParticipantByEntityId($encounter, $target_id)
      : NULL;
    if (!is_array($actor) || !is_array($target)) {
      throw new \RuntimeException('Targeted feat actor or target is unavailable.');
    }
    $entity_ref = json_decode((string) ($actor['entity_ref'] ?? '{}'), TRUE);
    $entity_ref = is_array($entity_ref) ? $entity_ref : [];
    $formula = (string) ($params['resolved_damage_formula'] ?? $params['damage_formula'] ?? '');
    if ($formula === '') {
      throw new \RuntimeException('Targeted save feat requires a resolved damage formula.');
    }
    $level = max(1, (int) (
      $params['character_level']
      ?? $entity_ref['level']
      ?? 1
    ));
    $spell = [
      'id' => (string) ($params['feat_id'] ?? 'targeted-save-feat'),
      'name' => (string) ($params['feat_name'] ?? 'Targeted Save Feat'),
      'rank' => $level,
      'damage' => [[
        'formula' => $formula,
        'type' => (string) ($params['damage_type'] ?? 'physical'),
      ]],
      'save_type' => (string) ($params['save_type'] ?? 'basic_fortitude'),
      'effects' => ['outcomes' => (array) ($params['outcomes'] ?? [])],
    ];
    $resolution = $this->spellEffectResolver->resolve(
      $encounter_id,
      $actor_id,
      [$target_id],
      $spell,
      $level,
      (int) ($params['class_dc'] ?? $entity_ref['class_dc'] ?? 10),
      0,
      (int) ($params['action_cost'] ?? 1),
      NULL
    );
    $resolution['feat_id'] = (string) ($params['feat_id'] ?? '');
    $resolution['target_id'] = $target_id;
    return $resolution;
  }

  public function processTalk(
    ?string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id,
    callable $capture_encounter_turn_context,
    callable $resolve_actor_character_id,
    callable $resolve_entity_name,
    callable $prefix_encounter_chat_line,
    callable $build_encounter_chat_prefix
  ): array {
    $target_refs = $this->actionTargetingService->normalizeTargetRefs($target_id, $params);
    $target_constraint_check = $this->actionTargetingService->validateTargetSelectionConstraints($target_refs, $params);
    if (empty($target_constraint_check['valid'])) {
      return [
        'talked' => FALSE,
        'error' => (string) ($target_constraint_check['error'] ?? 'Invalid target selection.'),
        'mutations' => [],
      ];
    }
    $target_id = $target_refs[0] ?? $target_id;
    $targeting_mode = $this->actionTargetingService->resolveTargetingMode('talk', $params);
    if ($this->actionTargetingService->requiresTarget('talk', $targeting_mode) && $target_id === NULL) {
      return [
        'talked' => FALSE,
        'error' => sprintf("Talk targeting mode '%s' requires a target.", $targeting_mode),
        'mutations' => [],
      ];
    }

    $turn_ctx = is_array($params['_encounter_turn_ctx'] ?? NULL)
      ? $params['_encounter_turn_ctx']
      : $capture_encounter_turn_context($game_state, $dungeon_data, $actor_id);

    $message = trim((string) ($params['message'] ?? ''));
    $room_id = $dungeon_data['active_room_id'] ?? NULL;
    $character_id = $resolve_actor_character_id($actor_id, $dungeon_data, $params);
    $speaker = $resolve_entity_name($actor_id, $game_state, $dungeon_data);
    $target_name = trim((string) ($target_id ? $resolve_entity_name($target_id, $game_state, $dungeon_data) : ''));

    if (!$room_id) {
      return [
        'talked' => FALSE,
        'error' => 'No active room set.',
        'mutations' => [],
      ];
    }

    if ($message === '' && $target_name === '') {
      return [
        'talked' => FALSE,
        'error' => 'Talk requires a message or target.',
        'mutations' => [],
      ];
    }

    if ($message === '' && $character_id !== NULL) {
      $suggestion = $this->roomChatService->suggestPlayerAutomationMessage(
        $campaign_id,
        $room_id,
        $character_id,
        'room'
      );
      $message = trim((string) ($suggestion['message'] ?? ''));
    }

    if ($target_name !== '' && $message !== '' && stripos($message, $target_name) === FALSE) {
      $message = sprintf('%s, %s', $target_name, $message);
    }

    if ($message === '') {
      return [
        'talked' => FALSE,
        'error' => 'Automation could not produce a room chat message.',
        'mutations' => [],
      ];
    }

    $message = $prefix_encounter_chat_line($turn_ctx, $message);

    $is_encounter_turn = (($game_state['phase'] ?? NULL) === 'encounter');
    $is_direct_npc_dialogue = is_string($target_id) && trim($target_id) !== '';
    $defer_npc_interjections = $is_encounter_turn && !$is_direct_npc_dialogue
      ? TRUE
      : !empty($params['defer_npc_interjections']);
    $suppress_gm = !empty($params['suppress_gm']);

    try {
      $chat_result = $this->roomChatService->postMessage(
        $campaign_id,
        $room_id,
        $speaker,
        $message,
        'player',
        $character_id,
        'room',
        $defer_npc_interjections,
        $suppress_gm,
        NULL,
        [
          'objective_type' => (string) ($params['objective_type'] ?? ''),
          'objective_id' => (string) ($params['objective_id'] ?? ''),
          'entity_ref' => (string) ($target_id ?? ''),
          '_validated_encounter_talk' => TRUE,
          '_encounter_prefix' => $build_encounter_chat_prefix($turn_ctx),
        ],
        [
          'response_mode' => 'actor_scoped',
          'include_legacy_overlay' => FALSE,
        ]
      );

      if (is_array($chat_result['runtime_snapshot']['game_state'] ?? NULL)) {
        $game_state = $chat_result['runtime_snapshot']['game_state'];
      }
      elseif (is_array($chat_result['combat_transition']['game_state'] ?? NULL)) {
        $game_state = $chat_result['combat_transition']['game_state'];
      }

      $chat_response = [
        'gm_response' => $chat_result['gm_response'] ?? NULL,
        'npc_interjections' => $chat_result['npc_interjections'] ?? [],
        'quest_updates' => $chat_result['quest_updates'] ?? [],
        'state_diff' => $chat_result['state_diff'] ?? [],
        'combat_transition' => $chat_result['combat_transition'] ?? NULL,
        'aggression_summary' => $chat_result['aggression_summary'] ?? NULL,
        'combat_entry_summary' => $chat_result['combat_entry_summary'] ?? NULL,
        'canonical_actions' => $chat_result['canonical_actions'] ?? [],
      ];
      $this->logger->info('Encounter talk response quest handoff: campaign={campaign_id} character={character_id} room={room_id} quest_update_count={quest_update_count} quest_ids={quest_ids}', [
        'campaign_id' => $campaign_id,
        'character_id' => $character_id,
        'room_id' => $room_id,
        'quest_update_count' => count($chat_response['quest_updates']),
        'quest_ids' => implode(', ', array_map(static function (array $update): string {
          return (string) ($update['quest_id'] ?? $update['quest_key'] ?? $update['quest_name'] ?? 'unknown');
        }, $chat_response['quest_updates'])),
      ]);
      $disposition_change = NULL;
      if (
        $campaign_id > 0
        && is_string($actor_id)
        && trim($actor_id) !== ''
        && is_string($target_id)
        && trim($target_id) !== ''
      ) {
        $disposition_change = $this->applyClassifiedDispositionMutation(
          $campaign_id,
          'talk',
          $actor_id,
          $target_id,
          sprintf('Encounter talk with %s', $target_id),
          [
            'relationship_type' => 'conversation',
            'relationship_status' => 'known',
            'idempotency_key' => sha1(json_encode([
              'encounter_talk' => TRUE,
              'campaign_id' => $campaign_id,
              'source' => $actor_id,
              'target' => $target_id,
              'message' => $message,
              'turn' => $turn_ctx['turn_index_raw'] ?? ($game_state['turn']['index'] ?? NULL),
              'round' => $turn_ctx['round'] ?? ($game_state['round'] ?? NULL),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          ]
        );
      }

      return [
        'talked' => TRUE,
        'message' => $message,
        'chat_message' => $chat_result['message'] ?? NULL,
        'gm_response' => $chat_response['gm_response'],
        'gm_deferred' => !empty($chat_result['gm_deferred']),
        'npc_interjections' => $chat_response['npc_interjections'],
        'quest_updates' => $chat_response['quest_updates'],
        'state_diff' => $chat_response['state_diff'],
        'combat_transition' => $chat_response['combat_transition'],
        'aggression_summary' => $chat_response['aggression_summary'],
        'combat_entry_summary' => $chat_response['combat_entry_summary'],
        'canonical_actions' => $chat_response['canonical_actions'],
        'npc_interjections_deferred' => !empty($chat_result['npc_interjections_deferred']),
        'turn_log_key' => array_key_exists('turn_log_key', $chat_result) ? $chat_result['turn_log_key'] : NULL,
        'turn_logs' => array_values(array_filter($chat_result['turn_logs'] ?? [], 'is_array')),
        'chat_response' => $chat_response,
        'narration' => $chat_result['gm_response']['message'] ?? ($chat_result['gm_response']['text'] ?? NULL),
        'disposition_change' => $disposition_change,
        'mutations' => $chat_result['mutations'] ?? [],
      ];
    }
    catch (\Throwable $e) {
      $this->logger->error('Encounter talk failed: @error', ['@error' => $e->getMessage()]);
      $error_message = $e instanceof \InvalidArgumentException
        ? $e->getMessage()
        : 'Chat service error.';

      return [
        'talked' => FALSE,
        'error' => $error_message,
        'mutations' => [],
      ];
    }
  }

  public function processStrike(
    int $encounter_id,
    string $actor_id,
    string $target_id,
    array $params,
    array &$game_state,
    array $dungeon_data,
    ?int $campaign_id,
    callable $resolve_strike_weapon
  ): array {
    try {
      $target_refs = $this->actionTargetingService->normalizeTargetRefs($target_id, $params);
      $target_constraint_check = $this->actionTargetingService->validateTargetSelectionConstraints($target_refs, $params);
      if (empty($target_constraint_check['valid'])) {
        return ['error' => (string) ($target_constraint_check['error'] ?? 'Invalid target selection.')];
      }
      $target_id = $target_refs[0] ?? NULL;
      if ($target_id === NULL) {
        return ['error' => 'Strike requires a target.'];
      }

      $encounter = $this->encounterStore->loadEncounter($encounter_id);
      if (!$encounter) {
        return ['error' => 'Encounter not found.'];
      }

      $attacker_participant = $this->findEncounterParticipantByEntityId($encounter, $actor_id);
      $target_participant = $this->findEncounterParticipantByEntityId($encounter, $target_id);
      if (!$attacker_participant || !$target_participant) {
        return ['error' => 'Attacker or target is not present in the encounter.'];
      }

      $weapon = $resolve_strike_weapon($actor_id, $params, $dungeon_data, $campaign_id);
      if (!empty($weapon['error'])) {
        return ['error' => $weapon['error']];
      }
      $restricted_pools_before = (array) ($game_state['turn']['restricted_action_pools'] ?? []);
      $used_restricted_action = FALSE;
      if ((int) ($game_state['turn']['actions_remaining'] ?? 0) <= 0) {
        if (!TurnActionPoolService::consumeRestricted(
          $game_state['turn'],
          'strike',
          1
        )) {
          return ['error' => 'No ordinary or Strike-restricted action remains.', 'mutations' => []];
        }
        $weapon['defer_action_cost'] = TRUE;
        $used_restricted_action = TRUE;
      }

      if (!empty($params['skip_map'])) {
        $weapon['skip_map'] = TRUE;
      }

      $attack_result = $this->combatEngine->resolveAttack(
        (int) ($attacker_participant['id'] ?? 0),
        (int) ($target_participant['id'] ?? 0),
        $weapon,
        $encounter_id,
        $dungeon_data
      );
      if (!empty($attack_result['error']) && $used_restricted_action) {
        $game_state['turn']['restricted_action_pools'] = $restricted_pools_before;
        return ['error' => (string) $attack_result['error'], 'mutations' => []];
      }
      if (in_array($attack_result['degree'] ?? '', ['failure', 'critical_failure'], TRUE)
        && empty($params['skip_post_reaction_window'])) {
        $post_strike_window = $this->reactionWindow->detectAndOpen(
          $game_state,
          $encounter_id,
          (int) ($attacker_participant['id'] ?? 0),
          [
            'type' => 'strike',
            'attack_type' => (string) ($weapon['type'] ?? 'melee'),
            'traits' => ['attack'],
            'actor_id' => (int) ($attacker_participant['id'] ?? 0),
            'actor_entity_id' => (string) $actor_id,
            'target_id' => (int) ($target_participant['id'] ?? 0),
            'target_entity_id' => (string) $target_id,
            'degree' => (string) ($attack_result['degree'] ?? ''),
            'attack_result' => $attack_result,
            'resume' => NULL,
            'dungeon_data' => $dungeon_data,
          ],
          $campaign_id
        );
        if ($post_strike_window !== NULL) {
          return [
            'strike' => TRUE,
            'awaiting_reaction' => TRUE,
            'reaction_window_id' => (string) $post_strike_window['window_id'],
            'target_id' => $target_id,
            'degree' => 'critical_failure',
            'roll' => $attack_result['roll'] ?? NULL,
            'total' => $attack_result['total'] ?? NULL,
            'damage' => 0,
            'mutations' => [],
          ];
        }
      }
      $updated_encounter = $this->encounterStore->loadEncounter($encounter_id) ?: $encounter;
      $game_state['initiative_order'] = $updated_encounter['participants'] ?? ($game_state['initiative_order'] ?? []);
      $updated_target = $this->findEncounterParticipantByEntityId($updated_encounter, $target_id) ?? $target_participant;

      $mutations = [];
      $damage_packet = NULL;
      $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
        'strike',
        $actor_id,
        $target_id,
        $params
      );
      $strike_damage = $this->unifiedDamageEngine->resolveStrikeDamage(
        $actor_id,
        $target_id,
        $encounter_id,
        $weapon,
        is_array($attack_result) ? $attack_result : [],
        is_array($target_participant) ? $target_participant : [],
        is_array($updated_target) ? $updated_target : []
      );
      $damage_packet = is_array($strike_damage['damage_packet'] ?? NULL) ? $strike_damage['damage_packet'] : NULL;
      $game_state['turn']['attacked_target_ids'] = array_values(array_unique(array_merge(
        array_map('strval', (array) ($game_state['turn']['attacked_target_ids'] ?? [])),
        [(string) $target_id]
      )));
      $game_state['turn']['last_strike_successful'] = in_array(
        $attack_result['degree'] ?? '',
        ['success', 'critical_success'],
        TRUE
      );
      if (!empty($strike_damage['mutations']) && is_array($strike_damage['mutations'])) {
        $mutations = array_merge($mutations, $strike_damage['mutations']);
      }
      if ((in_array(
          $attack_result['degree'] ?? '',
          ['success', 'critical_success'],
          TRUE
        ) || !empty($updated_target['is_defeated']))
        && empty($params['skip_post_reaction_window'])) {
        $cleave_window = $this->reactionWindow->detectAndOpen(
          $game_state,
          $encounter_id,
          (int) ($attacker_participant['id'] ?? 0),
          [
            'type' => 'strike',
            'traits' => ['attack'],
            'actor_id' => (int) ($attacker_participant['id'] ?? 0),
            'actor_entity_id' => (string) $actor_id,
            'target_id' => (int) ($target_participant['id'] ?? 0),
            'target_entity_id' => (string) $target_id,
            'degree' => (string) ($attack_result['degree'] ?? ''),
            'target_defeated' => !empty($updated_target['is_defeated']),
            'damage' => (int) (
              $strike_damage['damage_packet']['amount']
              ?? $attack_result['damage_dealt']
              ?? 0
            ),
            'damage_type' => (string) ($weapon['damage_type'] ?? 'physical'),
            'enemy_in_reach' => TRUE,
            'actor_traits' => (array) ((
              json_decode((string) ($attacker_participant['entity_ref'] ?? '{}'), TRUE)
              ?: []
            )['traits'] ?? []),
            'resume' => NULL,
          ],
          $campaign_id
        );
        if ($cleave_window !== NULL) {
          return [
            'strike' => TRUE,
            'awaiting_reaction' => TRUE,
            'reaction_window_id' => (string) $cleave_window['window_id'],
            'target_id' => $target_id,
            'degree' => $attack_result['degree'] ?? NULL,
            'damage' => $attack_result['damage_dealt'] ?? 0,
            'damage_type' => $weapon['damage_type'] ?? 'physical',
            'mutations' => $mutations,
          ];
        }
      }
      $disposition_change = $this->applyClassifiedDispositionMutation(
        $campaign_id,
        'strike',
        $actor_id,
        $target_id,
        sprintf('Encounter strike against %s', $target_id),
        [
          'relationship_type' => 'combat',
          'relationship_status' => 'known',
          'idempotency_key' => sha1(json_encode([
            'encounter_id' => $encounter_id,
            'event_type' => 'attack',
            'source' => $actor_id,
            'target' => $target_id,
            'attack_result' => [
              'roll' => $attack_result['roll'] ?? NULL,
              'total' => $attack_result['total'] ?? NULL,
              'degree' => $attack_result['degree'] ?? NULL,
              'damage' => $attack_result['damage_dealt'] ?? NULL,
              'damage_roll' => is_array($attack_result['damage_roll'] ?? NULL)
                ? $attack_result['damage_roll']
                : NULL,
            ],
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          'requires_attack_roll' => TRUE,
        ]
      );
      $damage_disposition_change = $this->applyDamageTriggeredHostilityConsequences(
        $campaign_id,
        $encounter_id,
        $actor_id,
        $target_id,
        $damage_packet
      );
      if ($damage_disposition_change !== NULL) {
        $disposition_change = $damage_disposition_change;
      }

      return [
        'strike' => TRUE,
        'execution_request' => $execution_request,
        'target_id' => $target_id,
        'roll' => $attack_result['roll'] ?? NULL,
        'total' => $attack_result['total'] ?? NULL,
        'ac' => $attack_result['target_ac'] ?? NULL,
        'degree' => $attack_result['degree'] ?? NULL,
        'damage' => $attack_result['damage_dealt'] ?? NULL,
        'damage_type' => $weapon['damage_type'] ?? 'physical',
        'weapon_name' => $weapon['weapon_name'] ?? NULL,
        'damage_dice' => $weapon['damage_dice'] ?? NULL,
        'damage_packet' => $damage_packet,
        'resolution_envelope' => $this->combatResolutionContractService->buildResolutionEnvelope(
          $execution_request,
          array_values(array_filter([$damage_packet], 'is_array')),
          [
            'degree' => $attack_result['degree'] ?? NULL,
            'damage' => $attack_result['damage_dealt'] ?? NULL,
            'is_defeated' => !empty($updated_target['is_defeated']),
          ]
        ),
        'is_defeated' => !empty($updated_target['is_defeated']),
        'disposition_change' => $disposition_change,
        'mutations' => $mutations,
      ];
    }
    catch (\Throwable $e) {
      $this->logger->error('Strike failed: @error', ['@error' => $e->getMessage()]);
      return ['error' => 'Strike resolution failed.', 'mutations' => []];
    }
  }

  public function processStride(
    int $encounter_id,
    string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    ?int $campaign_id = NULL
  ): array {
    $to_hex = $params['to_hex'] ?? NULL;
    if (!$to_hex) {
      return ['error' => 'Missing to_hex.', 'mutations' => []];
    }

    $is_forced = !empty($params['is_forced']);
    $movement_type = $params['movement_type'] ?? 'land';
    $encounter_for_actor = NULL;
    $actor_participant = NULL;

    if ($this->movementResolver && !$is_forced) {
      $movement_scope = $this->movementResolver->buildMovementScope($dungeon_data);
      $encounter_for_actor = $this->encounterStore->loadEncounter($encounter_id);
      $actor_participant = $encounter_for_actor ? $this->findEncounterParticipantByEntityId($encounter_for_actor, $actor_id) : NULL;

      if ($actor_participant) {
        $movement_scope['participant'] = $actor_participant;
        $speed = $this->movementResolver->getCreatureSpeed($actor_participant, $movement_type);
        if ($speed <= 0) {
          return ['error' => "No {$movement_type} speed.", 'mutations' => []];
        }
        if (!$this->movementResolver->isPassable($to_hex, $movement_scope)) {
          return ['error' => 'Destination hex is outside the active room or impassable.', 'mutations' => []];
        }

        $action_cost = max(1, min(3, (int) ($params['action_cost'] ?? 1)));
        $max_distance = !empty($params['speed_multiplier'])
          ? (int) ($speed * (int) $params['speed_multiplier'])
          : $speed * $action_cost;

        $from_q = (int) ($actor_participant['position_q'] ?? 0);
        $from_r = (int) ($actor_participant['position_r'] ?? 0);
        $from_hex_calc = ['q' => $from_q, 'r' => $from_r];

        $diagonal_count = (int) ($game_state['turn']['diagonal_count'] ?? 0);
        $cost_info = $this->movementResolver->calculateMovementCost(
          $from_hex_calc,
          $to_hex,
          $movement_scope,
          $diagonal_count,
          $movement_type
        );

        if ($cost_info['cost'] > $max_distance) {
          return [
            'error' => "Movement cost ({$cost_info['cost']} ft) exceeds drag movement range ({$max_distance} ft).",
            'mutations' => [],
          ];
        }

        $game_state['turn']['movement_spent'] = $cost_info['cost'];
        $game_state['turn']['diagonal_count'] = $cost_info['new_diagonal_count'];
        $params['distance_ft'] = (int) $cost_info['cost'];
      }
    }

    $entity = NULL;
    if (!empty($dungeon_data['entities'])) {
      foreach ($dungeon_data['entities'] as &$e) {
        $iid = $e['entity_instance_id'] ?? ($e['instance_id'] ?? ($e['id'] ?? NULL));
        if ($iid === $actor_id) {
          $entity = &$e;
          break;
        }
      }
      unset($e);
    }

    $from_hex = NULL;
    if ($entity) {
      $from_hex = $entity['placement']['hex'] ?? NULL;
    }

    try {
      if (!$encounter_for_actor) {
        $encounter_for_actor = $this->encounterStore->loadEncounter($encounter_id);
      }
      if ($actor_participant === NULL && $encounter_for_actor) {
        $actor_participant = $this->findEncounterParticipantByEntityId($encounter_for_actor, $actor_id);
      }

      if ($encounter_for_actor && !$is_forced) {
        // A defeated combatant still physically occupies its hex, so it remains
        // a blocking occupant for stride destinations. Only the moving actor is
        // exempt. Without this, an actor can finish a stride standing on top of
        // a downed creature and two tokens render on the same hex.
        foreach ((array) ($encounter_for_actor['participants'] ?? []) as $candidate_participant) {
          if (!is_array($candidate_participant)) {
            continue;
          }
          if ((string) ($candidate_participant['entity_id'] ?? '') === $actor_id) {
            continue;
          }
          $candidate_hex = $this->resolveParticipantHex($candidate_participant);
          if (
            $candidate_hex !== NULL
            && (int) $candidate_hex['q'] === (int) $to_hex['q']
            && (int) $candidate_hex['r'] === (int) $to_hex['r']
          ) {
            $blocker_name = trim((string) ($candidate_participant['name'] ?? ''));
            return [
              'error' => $blocker_name !== ''
                ? sprintf('Destination hex is occupied by %s.', $blocker_name)
                : 'Destination hex is occupied.',
              'mutations' => [],
            ];
          }
        }
      }

      $participant_id = (int) ($actor_participant['id'] ?? 0);
      if ($participant_id > 0) {
        $this->encounterStore->updateParticipant($participant_id, [
          'position_q' => (int) $to_hex['q'],
          'position_r' => (int) $to_hex['r'],
        ]);
      }
    }
    catch (\Throwable $e) {
      $this->logger->warning('Failed to update participant position: @error', ['@error' => $e->getMessage()]);
    }

    $this->syncCampaignCharacterPlacement(
      $campaign_id ?? 0,
      $actor_id,
      (int) $to_hex['q'],
      (int) $to_hex['r'],
      (string) ($entity['placement']['room_id'] ?? $game_state['active_room_id'] ?? $dungeon_data['current_room_id'] ?? '')
    );

    $snare_trigger = NULL;
    $location_id_stride = $game_state['active_room_id'] ?? ($dungeon_data['current_room_id'] ?? NULL);
    if ($location_id_stride !== NULL && !$is_forced) {
      $snare_trigger = $this->magicItemService->checkSnareAtHex($actor_id, $location_id_stride, $to_hex, $game_state);
    }

    $resolved_from_hex = is_array($from_hex)
      ? ['q' => (int) ($from_hex['q'] ?? 0), 'r' => (int) ($from_hex['r'] ?? 0)]
      : ['q' => (int) ($to_hex['q'] ?? 0), 'r' => (int) ($to_hex['r'] ?? 0)];
    $resolved_to_hex = ['q' => (int) ($to_hex['q'] ?? 0), 'r' => (int) ($to_hex['r'] ?? 0)];
    if ($entity) {
      $entity['placement']['hex'] = $resolved_to_hex;
    }
    if (is_array($game_state['initiative_order'] ?? NULL)) {
      foreach ($game_state['initiative_order'] as &$participant) {
        if (!is_array($participant) || (string) ($participant['entity_id'] ?? '') !== $actor_id) {
          continue;
        }
        $participant['position_q'] = $resolved_to_hex['q'];
        $participant['position_r'] = $resolved_to_hex['r'];
        break;
      }
      unset($participant);
    }
    $distance_ft = (int) ($params['distance_ft'] ?? 0);
    $resolved_action_cost = max(0, (int) ($params['action_cost'] ?? 1));
    $movement_packet = $this->unifiedMovementEngine->buildMovementResolutionPacket(
      $actor_id,
      $is_forced ? 'forced' : 'stride',
      $resolved_from_hex,
      $resolved_to_hex,
      $distance_ft,
      $resolved_action_cost,
      [
        'encounter_id' => $encounter_id,
        'snare_triggered' => !empty($snare_trigger),
      ]
    );
    $execution_request = $this->combatResolutionContractService->buildCombatExecutionRequest(
      $is_forced ? 'forced_movement' : 'stride',
      $actor_id,
      NULL,
      $params
    );

    return [
      'stride' => TRUE,
      'execution_request' => $execution_request,
      'from_hex' => $resolved_from_hex,
      'to_hex' => $resolved_to_hex,
      'distance_ft' => $distance_ft,
      'is_forced' => $is_forced,
      'movement_packet' => $movement_packet,
      'resolution_envelope' => $this->combatResolutionContractService->buildResolutionEnvelope(
        $execution_request,
        [$movement_packet],
        [
          'distance_ft' => $distance_ft,
          'is_forced' => $is_forced,
        ]
      ),
      'snare_triggered' => $snare_trigger,
      'mutations' => [
        ['entity' => $actor_id, 'field' => 'placement.hex', 'from' => $resolved_from_hex, 'to' => $resolved_to_hex],
      ],
    ];
  }

  /**
   * Keep dc_campaign_characters placement hot columns aligned with live runtime movement.
   */
  protected function syncCampaignCharacterPlacement(
    int $campaign_id,
    string $actor_id,
    int $q,
    int $r,
    string $room_id
  ): void {
    if ($campaign_id <= 0 || $actor_id === '') {
      return;
    }

    try {
      $database = \Drupal::database();
      if (!$database->schema()->tableExists('dc_campaign_characters')) {
        return;
      }

      $existing_state = $database->select('dc_campaign_characters', 'cc')
        ->fields('cc', ['state_data', 'last_room_id', 'location_ref'])
        ->condition('campaign_id', $campaign_id)
        ->condition('instance_id', $actor_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (!is_array($existing_state)) {
        return;
      }

      $state_data = json_decode((string) ($existing_state['state_data'] ?? ''), TRUE);
      if (!is_array($state_data)) {
        $state_data = [];
      }
      $resolved_room_id = trim($room_id);
      if ($resolved_room_id === '') {
        $resolved_room_id = trim((string) (
          $state_data['placement']['room_id']
          ?? $existing_state['last_room_id']
          ?? $existing_state['location_ref']
          ?? ''
        ));
      }
      $state_data['placement'] = is_array($state_data['placement'] ?? NULL) ? $state_data['placement'] : [];
      $state_data['placement']['hex'] = [
        'q' => $q,
        'r' => $r,
      ];
      if ($resolved_room_id !== '') {
        $state_data['placement']['room_id'] = $resolved_room_id;
      }

      $update_fields = [
        'position_q' => $q,
        'position_r' => $r,
        'state_data' => json_encode($state_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'updated' => time(),
      ];
      if ($resolved_room_id !== '') {
        $update_fields['last_room_id'] = $resolved_room_id;
        $update_fields['location_type'] = 'room';
        $update_fields['location_ref'] = $resolved_room_id;
      }

      $database->update('dc_campaign_characters')
        ->fields($update_fields)
        ->condition('campaign_id', $campaign_id)
        ->condition('instance_id', $actor_id)
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->warning('Failed to sync dc_campaign_characters placement for actor @actor: @error', [
        '@actor' => $actor_id,
        '@error' => $e->getMessage(),
      ]);
    }
  }

  public function processInteract(
    int $encounter_id,
    string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $target_refs = $this->actionTargetingService->normalizeTargetRefs($target_id, $params);
    $target_constraint_check = $this->actionTargetingService->validateTargetSelectionConstraints($target_refs, $params);
    if (empty($target_constraint_check['valid'])) {
      return [
        'interacted' => FALSE,
        'error' => (string) ($target_constraint_check['error'] ?? 'Invalid target selection.'),
        'mutations' => [],
      ];
    }
    $target_id = $target_refs[0] ?? $target_id;
    $targeting_mode = $this->actionTargetingService->resolveTargetingMode('interact', $params);
    if ($this->actionTargetingService->requiresTarget('interact', $targeting_mode) && $target_id === NULL) {
      return [
        'interacted' => FALSE,
        'error' => sprintf("Interact targeting mode '%s' requires a target.", $targeting_mode),
        'mutations' => [],
      ];
    }

    $interaction_type = $params['interaction_type'] ?? 'generic';

    if (in_array($interaction_type, ['open_door', 'open_passage'])) {
      if (!empty($dungeon_data['connections'])) {
        foreach ($dungeon_data['connections'] as &$conn) {
          if (($conn['id'] ?? NULL) === $target_id) {
            $conn['is_passable'] = TRUE;
            $conn['is_discovered'] = TRUE;
            break;
          }
        }
        unset($conn);
      }
    }

    return [
      'interacted' => TRUE,
      'interaction_type' => $interaction_type,
      'target' => $target_id,
      'mutations' => [],
    ];
  }

  public function processCastSpell(
    int $encounter_id,
    string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id,
    callable $prepared_spell_list_contains_spell,
    callable $apply_canonical_state_after_spell_consume,
    callable $sync_canonical_spellcasting_projection,
    callable $normalize_spell_resource_error_message
  ): array {
    \Drupal::logger('dungeoncrawler_targeting')->debug(
      'cast_spell start encounter=@encounter actor=@actor target=@target spell=@spell mode=@mode min=@min max=@max dup=@dup targets=@targets',
      [
        '@encounter' => (string) $encounter_id,
        '@actor' => $actor_id,
        '@target' => (string) ($target_id ?? ''),
        '@spell' => (string) ($params['spell_id'] ?? $params['spell_name'] ?? 'unknown'),
        '@mode' => (string) ($params['targeting_mode'] ?? $params['targeting'] ?? ''),
        '@min' => (string) ($params['min_targets'] ?? ''),
        '@max' => (string) ($params['max_targets'] ?? ''),
        '@dup' => !empty($params['allow_duplicate_targets']) ? '1' : '0',
        '@targets' => json_encode($params['targets'] ?? [], JSON_UNESCAPED_SLASHES),
      ]
    );
    $target_refs = $this->actionTargetingService->normalizeTargetRefs($target_id, $params);
    \Drupal::logger('dungeoncrawler_targeting')->debug(
      'cast_spell normalized targets refs=@refs',
      ['@refs' => json_encode($target_refs, JSON_UNESCAPED_SLASHES)]
    );
    $target_constraint_check = $this->actionTargetingService->validateTargetSelectionConstraints($target_refs, $params);
    if (empty($target_constraint_check['valid'])) {
      \Drupal::logger('dungeoncrawler_targeting')->warning(
        'cast_spell rejected target constraints actor=@actor refs=@refs error=@error',
        [
          '@actor' => $actor_id,
          '@refs' => json_encode($target_refs, JSON_UNESCAPED_SLASHES),
          '@error' => (string) ($target_constraint_check['error'] ?? 'invalid target selection'),
        ]
      );
      return [
        'cast' => FALSE,
        'error' => (string) ($target_constraint_check['error'] ?? 'Invalid target selection.'),
        'mutations' => [],
        'narration' => NULL,
      ];
    }
    $target_id = $target_refs[0] ?? NULL;
    $targeting_mode = $this->actionTargetingService->resolveTargetingMode('cast_spell', $params);
    if ($this->actionTargetingService->requiresTarget('cast_spell', $targeting_mode) && $target_id === NULL) {
      \Drupal::logger('dungeoncrawler_targeting')->warning(
        'cast_spell rejected missing required target actor=@actor mode=@mode refs=@refs',
        [
          '@actor' => $actor_id,
          '@mode' => $targeting_mode,
          '@refs' => json_encode($target_refs, JSON_UNESCAPED_SLASHES),
        ]
      );
      return [
        'cast' => FALSE,
        'error' => sprintf("Spell targeting mode '%s' requires a target.", $targeting_mode),
        'mutations' => [],
        'narration' => NULL,
      ];
    }

    $spell_name = $params['spell_name'] ?? 'unknown';
    $spell_id = (string) ($params['spell_id'] ?? '');
    $spell_level = (int) ($params['spell_level'] ?? 0);
    $cast_at_level = (int) ($params['cast_at_level'] ?? $spell_level);
    $is_cantrip = !empty($params['is_cantrip']);
    $is_focus_spell = !empty($params['is_focus_spell']);
    $requires_attack_roll = !empty($params['requires_attack_roll']);
    $spell_tradition = $params['spell_tradition'] ?? NULL;
    $spell_contract = $this->spellCatalog->getSpell($spell_id !== '' ? $spell_id : (string) $spell_name);
    if ($spell_contract === NULL) {
      return ['cast' => FALSE, 'error' => "Spell '{$spell_name}' is not present in the canonical spell registry.", 'mutations' => [], 'narration' => NULL];
    }
    if ($this->rulesDataValidator === NULL) {
      return ['cast' => FALSE, 'error' => 'Canonical spell contract validator is unavailable.', 'mutations' => [], 'narration' => NULL];
    }
    $contract_validation = $this->rulesDataValidator->validateSpellDefinition(
      $spell_contract,
      ValidationProfileResolverService::PROFILE_INTERMEDIARY_INGEST
    );
    if (empty($contract_validation['valid'])) {
      return [
        'cast' => FALSE,
        'error' => sprintf(
          "Spell '%s' has an invalid canonical execution contract: %s",
          (string) ($spell_contract['id'] ?? $spell_name),
          implode('; ', (array) ($contract_validation['errors'] ?? []))
        ),
        'mutations' => [],
        'narration' => NULL,
      ];
    }
    $spell_id = (string) ($spell_contract['id'] ?? $spell_id);
    $spell_name = (string) ($spell_contract['name'] ?? $spell_name);
    $spell_level = (int) ($spell_contract['rank'] ?? $spell_contract['level'] ?? $spell_level);
    $is_cantrip = !empty($spell_contract['is_cantrip']) || strtolower((string) ($spell_contract['spell_type'] ?? '')) === 'cantrip';
    $is_focus_spell = strtolower((string) ($spell_contract['spell_type'] ?? '')) === 'focus';
    $is_witch_hex = in_array(
      'hex',
      array_map(
        'strtolower',
        array_map('strval', (array) ($spell_contract['traits'] ?? []))
      ),
      TRUE
    );
    $requires_attack_roll = !empty($spell_contract['requires_attack_roll']);
    $is_bard_composition = in_array(
      'composition',
      array_map(
        'strtolower',
        array_map('strval', (array) ($spell_contract['traits'] ?? []))
      ),
      TRUE
    );
    if ($is_bard_composition
      && strtolower((string) (
        $canonical_state['basicInfo']['class']
        ?? $canonical_state['class']
        ?? ''
      )) === 'bard'
      && $has_canonical_sheet) {
      try {
        $composition = $this->characterStateService->castBardComposition(
          $canonical_character_id,
          (string) $spell_id,
          (int) ($game_state['round'] ?? 0),
          $is_cantrip,
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id
        );
        $canonical_state = $composition['state'];
        $sync_canonical_spellcasting_projection(
          $encounter_id,
          $actor_id,
          $campaign_id,
          $dungeon_data,
          $canonical_state
        );
      }
      catch (\RuntimeException $exception) {
        return [
          'cast' => FALSE,
          'error' => $exception->getMessage(),
          'mutations' => [],
          'narration' => NULL,
        ];
      }
    }
    if ($is_witch_hex
      && strtolower((string) (
        $canonical_state['basicInfo']['class']
        ?? $canonical_state['class']
        ?? ''
      )) === 'witch'
      && $has_canonical_sheet) {
      try {
        $hex = $this->characterStateService->castWitchHex(
          $canonical_character_id,
          (string) $spell_id,
          (int) ($game_state['round'] ?? 0),
          !empty($params['is_hex_cantrip']),
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id
        );
        $canonical_state = $hex['state'];
        $sync_canonical_spellcasting_projection(
          $encounter_id,
          $actor_id,
          $campaign_id,
          $dungeon_data,
          $canonical_state
        );
      }
      catch (\RuntimeException $exception) {
        return [
          'cast' => FALSE,
          'error' => $exception->getMessage(),
          'mutations' => [],
          'narration' => NULL,
        ];
      }
    }

    $enc_cs = $this->encounterStore->loadEncounter($encounter_id);
    $ptcp_cs = $enc_cs ? $this->findEncounterParticipantByEntityId($enc_cs, $actor_id) : NULL;
    if (!$ptcp_cs) {
      \Drupal::logger('dungeoncrawler_targeting')->warning('cast_spell rejected caster not found actor=@actor encounter=@encounter', [
        '@actor' => $actor_id,
        '@encounter' => (string) $encounter_id,
      ]);
      return ['cast' => FALSE, 'error' => 'Caster not found.', 'mutations' => [], 'narration' => NULL];
    }
    $area_template = $this->normalizeAreaTemplate(
      $params,
      $spell_contract
    );
    if ($area_template !== NULL) {
      $target_refs = $this->resolveAreaTargetRefs(
        $enc_cs ?: [],
        $ptcp_cs,
        $target_refs,
        $area_template
      );
      $selection_params = $params + [
        'spell_id' => $spell_id,
        'target_selection_policy' =>
          $spell_contract['target_selection_policy'] ?? NULL,
        'target_selection_mode' =>
          $spell_contract['target_selection_mode'] ?? 'automatic',
      ];
      $selection = $this->resolveInteractiveAoeTargets(
        $enc_cs ?: [],
        $ptcp_cs,
        $target_refs,
        $area_template,
        $selection_params,
        $game_state,
        $dungeon_data
      );
      if (!empty($selection['awaiting_target_selection'])) {
        return $selection + [
          'spell' => $spell_name,
          'narration' => NULL,
        ];
      }
      $target_refs = (array) $selection['target_refs'];
      if (is_array($selection['target_set'] ?? NULL)) {
        $params['selected_target_set'] = $selection['target_set'];
      }
      $params['selected_targets'] = $target_refs;
    }
    $target_participant = NULL;
    if ($target_id !== NULL) {
      $target_participant = $this->findEncounterParticipantByEntityId($enc_cs ?: [], $target_id);
      if (!$target_participant) {
        \Drupal::logger('dungeoncrawler_targeting')->warning(
          'cast_spell rejected primary target missing target=@target actor=@actor encounter=@encounter',
          [
            '@target' => $target_id,
            '@actor' => $actor_id,
            '@encounter' => (string) $encounter_id,
          ]
        );
        return ['cast' => FALSE, 'error' => 'Target is not present in the encounter.', 'mutations' => [], 'narration' => NULL];
      }
      if (!isset($params['target_level'])) {
        $target_ref_data = !empty($target_participant['entity_ref']) ? json_decode((string) $target_participant['entity_ref'], TRUE) : [];
        $target_level = (int) ($target_ref_data['level'] ?? $target_ref_data['character_level'] ?? 0);
        if ($target_level > 0) {
          $params['target_level'] = $target_level;
        }
      }
    }
    $origin_hex = $this->resolveParticipantHex($ptcp_cs ?: []);
    if (count($target_refs) > 1) {
      foreach ($target_refs as $candidate_target_ref) {
        $candidate = $this->findEncounterParticipantByEntityId($enc_cs ?: [], $candidate_target_ref);
        if (!$candidate) {
          \Drupal::logger('dungeoncrawler_targeting')->warning(
            'cast_spell rejected selected target missing target=@target actor=@actor refs=@refs',
            [
              '@target' => $candidate_target_ref,
              '@actor' => $actor_id,
              '@refs' => json_encode($target_refs, JSON_UNESCAPED_SLASHES),
            ]
          );
          return [
            'cast' => FALSE,
            'error' => sprintf('One or more selected targets are not present in the encounter (%s).', $candidate_target_ref),
            'mutations' => [],
            'narration' => NULL,
          ];
        }
        $target_hex = $this->resolveParticipantHex($candidate);
        $range_check = $this->actionTargetingService->validateRangeConstraint($origin_hex, $target_hex, $params);
        if (empty($range_check['valid'])) {
          \Drupal::logger('dungeoncrawler_targeting')->warning(
            'cast_spell rejected range actor=@actor target=@target distance_ft=@distance error=@error',
            [
              '@actor' => $actor_id,
              '@target' => $candidate_target_ref,
              '@distance' => (string) ($range_check['distance_ft'] ?? ''),
              '@error' => (string) ($range_check['error'] ?? 'range validation failed'),
            ]
          );
          return [
            'cast' => FALSE,
            'error' => (string) ($range_check['error'] ?? 'Selected target is out of range.'),
            'mutations' => [],
            'narration' => NULL,
          ];
        }
      }
      $params['selected_targets'] = $target_refs;
    }
    elseif ($target_id !== NULL) {
      $target_participant = $this->findEncounterParticipantByEntityId($enc_cs ?: [], $target_id);
      if ($target_participant) {
        $target_hex = $this->resolveParticipantHex($target_participant);
        $range_check = $this->actionTargetingService->validateRangeConstraint($origin_hex, $target_hex, $params);
        if (empty($range_check['valid'])) {
          \Drupal::logger('dungeoncrawler_targeting')->warning(
            'cast_spell rejected range actor=@actor target=@target distance_ft=@distance error=@error',
            [
              '@actor' => $actor_id,
              '@target' => $target_id,
              '@distance' => (string) ($range_check['distance_ft'] ?? ''),
              '@error' => (string) ($range_check['error'] ?? 'range validation failed'),
            ]
          );
          return [
            'cast' => FALSE,
            'error' => (string) ($range_check['error'] ?? 'Selected target is out of range.'),
            'mutations' => [],
            'narration' => NULL,
          ];
        }
      }
    }
    $edata_cs = !empty($ptcp_cs['entity_ref']) ? json_decode((string) $ptcp_cs['entity_ref'], TRUE) : [];
    $actor_entity_index = $this->canonicalProjectionService->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
    $has_actor_entity = $actor_entity_index !== NULL
      && isset($dungeon_data['entities'][$actor_entity_index])
      && is_array($dungeon_data['entities'][$actor_entity_index]);
    $canonical_state = NULL;
    $canonical_identity = ['character_id' => '', 'instance_id' => NULL];
    if ($has_actor_entity) {
      $actor_entity = $dungeon_data['entities'][$actor_entity_index];
      $canonical_state = $this->canonicalProjectionService->loadCanonicalCharacterState($actor_entity, (int) $campaign_id);
      $canonical_identity = $this->canonicalProjectionService->resolveCanonicalCharacterIdentity($actor_entity);
    }
    if ((string) ($canonical_identity['character_id'] ?? '') === '') {
      $canonical_identity = $this->canonicalProjectionService->resolveCanonicalCharacterIdentityFromParticipantEntityRef($edata_cs, $actor_id);
    }
    $canonical_character_id = (string) ($canonical_identity['character_id'] ?? '');
    $canonical_instance_id = is_string($canonical_identity['instance_id'] ?? NULL) ? $canonical_identity['instance_id'] : NULL;
    $has_canonical_sheet = $canonical_character_id !== '' && ctype_digit($canonical_character_id) && (int) $canonical_character_id > 0;
    if (!is_array($canonical_state) && $has_canonical_sheet) {
      try {
        $canonical_state = $this->characterStateService->getState(
          $canonical_character_id,
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id
        );
      }
      catch (\InvalidArgumentException $exception) {
        $canonical_state = NULL;
      }
    }

    $char_tradition = $canonical_state['spells']['tradition']
      ?? $edata_cs['spellcasting_tradition']
      ?? NULL;
    $contract_traditions = array_values(array_filter(array_map(
      static fn($tradition): string => strtolower(trim((string) $tradition)),
      (array) ($spell_contract['traditions'] ?? [])
    ), static fn(string $tradition): bool => $tradition !== '' && $tradition !== 'none'));
    if ($char_tradition && $contract_traditions !== [] && !in_array(strtolower((string) $char_tradition), $contract_traditions, TRUE)) {
      return ['cast' => FALSE, 'error' => "Spell '{$spell_name}' is not available to character tradition '{$char_tradition}'.", 'mutations' => [], 'narration' => NULL];
    }

    $cast_time_param = $params['cast_time'] ?? NULL;
    if ($cast_time_param) {
      $phase_check = $this->spellCatalog->validateCastTimeForPhase($cast_time_param, 'encounter');
      if (!$phase_check['valid']) {
        return ['cast' => FALSE, 'error' => $phase_check['error'], 'mutations' => [], 'narration' => NULL];
      }
    }

    if (!empty($edata_cs['polymorph_battle_form'])) {
      return ['cast' => FALSE, 'error' => 'Cannot cast spells while in a polymorph battle form.', 'mutations' => [], 'narration' => NULL];
    }

    $metamagic_applied = NULL;
    if (!empty($game_state['turn']['metamagic_pending'][$actor_id])) {
      $metamagic_applied = $game_state['turn']['metamagic_pending'][$actor_id];
      unset($game_state['turn']['metamagic_pending'][$actor_id]);
    }

    $spellcasting_ability_modifier = self::spellcastingAbilityModifier($canonical_state);
    $is_innate_spell = !empty($params['is_innate_spell']);
    $spell_attack_mod = (int) ($edata_cs['spell_attack_modifier'] ?? $params['spell_attack_modifier'] ?? 0);
    $spell_dc = (int) ($edata_cs['spell_dc'] ?? $params['spell_dc'] ?? (10 + ($params['proficiency_bonus'] ?? 0) + ($params['key_ability_mod'] ?? 0)));
    $spell_damage = NULL;
    $spell_damage_type = NULL;
    $spell_damage_mutations = [];
    $spell_damage_packet = NULL;
    $damage_resolution = [];
    $target_defeated = FALSE;
    $missiles_fired = NULL;
    if ($is_innate_spell) {
      $cha_mod = (int) ($edata_cs['charisma_modifier'] ?? $params['charisma_modifier'] ?? 0);
      $innate_proficiency = (int) ($edata_cs['spell_proficiency_bonus'] ?? $params['proficiency_bonus'] ?? 2);
      $spell_attack_mod = $cha_mod + $innate_proficiency;
      $spell_dc = 10 + $cha_mod + $innate_proficiency;
    }
    $attack_result = NULL;
    if ($requires_attack_roll) {
      if (is_array($params['spell_attack_result_override'] ?? NULL)) {
        $attack_result = $params['spell_attack_result_override'];
      }
      else {
        $d20_cs = $this->numberGenerationService->rollPathfinderDie(20);
        $total_cs = $d20_cs + $spell_attack_mod;
        $target_ac_cs = (int) ($params['target_ac'] ?? 15);
        $attack_result = [
          'roll' => $d20_cs,
          'bonus' => $spell_attack_mod,
          'total' => $total_cs,
          'target_ac' => $target_ac_cs,
          'degree' => $this->combatCalculator->calculateDegreeOfSuccess($total_cs, $target_ac_cs, $d20_cs),
        ];
      }
      if (($attack_result['degree'] ?? '') === 'critical_failure'
        && empty($params['skip_spell_reaction_window'])
        && $target_participant !== NULL) {
        $spell_attack_packet = $this->combatResolutionContractService
          ->buildSpellAttackResultPacket(
            $encounter_id,
            (string) $actor_id,
            (string) $target_id,
            (string) $spell_id,
            $attack_result,
            []
          );
        $reaction_window = $this->reactionWindow->detectAndOpen(
          $game_state,
          $encounter_id,
          (int) ($ptcp_cs['id'] ?? 0),
          [
            'type' => 'spell_attack',
            'traits' => ['attack', 'spell_attack'],
            'actor_id' => (int) ($ptcp_cs['id'] ?? 0),
            'actor_entity_id' => (string) $actor_id,
            'target_id' => (int) ($target_participant['id'] ?? 0),
            'target_entity_id' => (string) $target_id,
            'degree' => (string) ($attack_result['degree'] ?? ''),
            'roll' => (int) ($attack_result['roll'] ?? 0),
            'modifier' => (int) (
              ($attack_result['attack_bonus'] ?? 0)
              + ($attack_result['map_penalty'] ?? 0)
            ),
            'spell_id' => $spell_id,
            'spell_name' => $spell_name,
            'successful_hit_payload' => [],
            'spell_attack_result' => $spell_attack_packet,
            'dungeon_data' => $dungeon_data,
            'resume' => [
              'type' => 'cast_spell',
              'actor_id' => (string) $actor_id,
              'target_id' => $target_id,
              'params' => $params + [
                'skip_reaction_window' => TRUE,
                'skip_spell_reaction_window' => TRUE,
                'spell_attack_result_override' => $attack_result,
              ],
            ],
          ],
          $campaign_id
        );
        if ($reaction_window !== NULL) {
          return [
            'cast' => TRUE,
            'awaiting_reaction' => TRUE,
            'reaction_window_id' => (string) $reaction_window['window_id'],
            'target_id' => $target_id,
            'spell' => $spell_name,
            'attack_result' => $attack_result,
            'spell_attack_result' => $spell_attack_packet,
            'mutations' => [],
            'narration' => NULL,
          ];
        }
      }
    }

    $spell_reflected = !empty($params['reflected_spell_attack']);
    $effect_target_refs = $spell_reflected ? [(string) $actor_id] : $target_refs;
    $effect_target_participant = $spell_reflected ? $ptcp_cs : $target_participant;
    $effect_source_actor_id = $spell_reflected
      ? (string) ($params['reflection_reactor_id'] ?? $actor_id)
      : (string) $actor_id;
    $save_type = strtolower((string) (
      $spell_contract['save_type'] ?? $spell_contract['save'] ?? ''
    ));
    if (!$spell_reflected
      && $save_type !== ''
      && empty($params['skip_spell_save_reaction_window'])
      && $target_participant !== NULL) {
      $save_window = $this->reactionWindow->detectAndOpen(
        $game_state,
        $encounter_id,
        (int) ($ptcp_cs['id'] ?? 0),
        [
          'type' => 'spell_save',
          'traits' => ['spell', 'save'],
          'actor_id' => (int) ($ptcp_cs['id'] ?? 0),
          'actor_entity_id' => (string) $actor_id,
          'target_id' => (int) ($target_participant['id'] ?? 0),
          'target_entity_id' => (string) $target_id,
          'save_type' => str_replace('basic_', '', $save_type),
          'spell_id' => $spell_id,
          'resume' => [
            'type' => 'cast_spell',
            'actor_id' => (string) $actor_id,
            'target_id' => $target_id,
            'params' => $params + [
              'skip_spell_save_reaction_window' => TRUE,
            ],
          ],
        ],
        $campaign_id
      );
      if ($save_window !== NULL) {
        return [
          'cast' => FALSE,
          'awaiting_reaction' => TRUE,
          'reaction_window_id' => (string) $save_window['window_id'],
          'spell' => $spell_name,
          'mutations' => [],
          'narration' => NULL,
        ];
      }
    }

    $should_trigger_negative_spell_disposition = $target_id !== NULL
      && trim($target_id) !== ''
      && (
        !empty($params['is_negative_effect_spell'])
        || $requires_attack_roll
      );

    $disposition_change = NULL;
    if ($is_cantrip) {
      $effective_level = $this->canonicalProjectionService->resolveEffectiveCantripLevel($canonical_state, $edata_cs);
      $effect_resolution = [];
      if ($target_id !== NULL && trim($target_id) !== '') {
        $effect_resolution = $this->resolveCanonicalSpellEffects(
          $encounter_id,
          $effect_source_actor_id,
          $effect_target_refs,
          $spell_id,
          (string) $spell_name,
          max(1, $effective_level),
          (int) ($params['action_cost'] ?? 1),
          $effect_target_participant,
          $spellcasting_ability_modifier,
          $spell_reflected
            ? ['degree' => 'success']
            : (is_array($params['spell_attack_result_override'] ?? NULL) ? $params['spell_attack_result_override'] : NULL),
          (array) ($params['selected_target_set'] ?? [])
        );
        if (!empty($effect_resolution['error'])) {
          return ['cast' => FALSE, 'error' => (string) $effect_resolution['error'], 'mutations' => [], 'narration' => NULL];
        }
      }
      if ($should_trigger_negative_spell_disposition) {
        $classified_disposition_change = $this->applyClassifiedDispositionMutation(
          $campaign_id > 0 ? $campaign_id : NULL,
          'cast_spell',
          $actor_id,
          $target_id,
          sprintf('Encounter spell cast against %s: %s', (string) $target_id, (string) $spell_name),
          [
            'relationship_type' => 'combat',
            'relationship_status' => 'known',
            'idempotency_key' => sha1(json_encode([
              'encounter_id' => $encounter_id,
              'event_type' => 'negative_effect_spell',
              'source' => $actor_id,
              'target' => (string) $target_id,
              'spell_name' => (string) $spell_name,
              'cast_at_level' => $cast_at_level,
              'attack_result' => $attack_result,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
            'is_negative_effect_spell' => !empty($params['is_negative_effect_spell']),
            'requires_attack_roll' => $requires_attack_roll,
          ]
        );
        if ($disposition_change === NULL && $classified_disposition_change !== NULL) {
          $disposition_change = $classified_disposition_change;
        }
      }
      return [
        'cast' => TRUE,
        'target_id' => $spell_reflected ? $effect_target_refs[0] : $target_id,
        'spell_reflected' => $spell_reflected,
        'spell' => $spell_name,
        'is_cantrip' => TRUE,
        'effective_level' => $effective_level,
        'spell_dc' => $spell_dc,
        'attack_result' => $attack_result,
        'damage' => $effect_resolution['damage'] ?? NULL,
        'healing' => $effect_resolution['healing'] ?? NULL,
        'target_results' => $effect_resolution['target_results'] ?? [],
        'damage_packet' => $effect_resolution['damage_packet'] ?? NULL,
        'state_effect_packets' => $effect_resolution['state_effect_packets'] ?? [],
        'effect_contract' => $this->buildSpellEffectContract($spell_contract),
        'disposition_change' => $disposition_change,
        'narration' => NULL,
        'mutations' => $effect_resolution['mutations'] ?? [],
      ];
    }

    if ($is_focus_spell) {
      $focus_remaining = NULL;
      $canonical_consumed = FALSE;

      if ($has_canonical_sheet) {
        try {
          $consume_result = $this->characterStateService->castSpell(
            $canonical_character_id,
            $spell_id !== '' ? $spell_id : (string) $spell_name,
            0,
            TRUE,
            $campaign_id > 0 ? $campaign_id : NULL,
            $canonical_instance_id
          );
          $focus_remaining = isset($consume_result['remaining']) ? max(0, (int) $consume_result['remaining']) : NULL;
          if (!is_array($canonical_state)) {
            $canonical_state = $this->characterStateService->getState(
              $canonical_character_id,
              $campaign_id > 0 ? $campaign_id : NULL,
              $canonical_instance_id
            );
          }
          if (is_array($canonical_state)) {
            $apply_canonical_state_after_spell_consume($canonical_state, TRUE, 0, max(0, (int) ($focus_remaining ?? 0)));
            $sync_canonical_spellcasting_projection($encounter_id, $actor_id, $campaign_id, $dungeon_data, $canonical_state);
          }
          $canonical_consumed = TRUE;
        }
        catch (\InvalidArgumentException $exception) {

          return [
            'cast' => FALSE,
            'error' => $normalize_spell_resource_error_message($exception->getMessage(), TRUE, 0),
            'mutations' => [],
            'narration' => NULL,
          ];
        }
      }

      if (!$canonical_consumed) {
        return [
          'cast' => FALSE,
          'error' => 'Canonical character sheet is required for spellcasting resource updates.',
          'mutations' => [],
          'narration' => NULL,
        ];
      }

      if ($should_trigger_negative_spell_disposition) {
        $disposition_change = $this->applyClassifiedDispositionMutation(
          $campaign_id > 0 ? $campaign_id : NULL,
          'cast_spell',
          $actor_id,
          $target_id,
          sprintf('Encounter focus spell cast against %s: %s', (string) $target_id, (string) $spell_name),
          [
            'relationship_type' => 'combat',
            'relationship_status' => 'known',
            'idempotency_key' => sha1(json_encode([
              'encounter_id' => $encounter_id,
              'event_type' => 'negative_effect_spell',
              'source' => $actor_id,
              'target' => (string) $target_id,
              'spell_name' => (string) $spell_name,
              'cast_at_level' => $cast_at_level,
              'is_focus_spell' => TRUE,
              'attack_result' => $attack_result,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
            'is_negative_effect_spell' => !empty($params['is_negative_effect_spell']),
            'requires_attack_roll' => $requires_attack_roll,
          ]
        );
      }

      if ($target_id !== NULL && trim($target_id) !== '') {
        $damage_resolution = $this->resolveCanonicalSpellEffects(
          $encounter_id,
          $effect_source_actor_id,
          $effect_target_refs,
          (string) $spell_id,
          (string) $spell_name,
          max(1, $cast_at_level > 0 ? $cast_at_level : $spell_level),
          (int) ($params['action_cost'] ?? 1),
          $effect_target_participant,
          $spellcasting_ability_modifier,
          $spell_reflected
            ? ['degree' => 'success']
            : (is_array($params['spell_attack_result_override'] ?? NULL) ? $params['spell_attack_result_override'] : NULL),
          (array) ($params['selected_target_set'] ?? [])
        );
        if (!empty($damage_resolution['error'])) {
          return [
            'cast' => FALSE,
            'error' => (string) $damage_resolution['error'],
            'mutations' => [],
            'narration' => NULL,
          ];
        }
        if (is_numeric($damage_resolution['damage'] ?? NULL)) {
          $spell_damage = (int) $damage_resolution['damage'];
        }
        $spell_damage_type = is_string($damage_resolution['damage_type'] ?? NULL) ? (string) $damage_resolution['damage_type'] : NULL;
        $spell_damage_mutations = is_array($damage_resolution['mutations'] ?? NULL) ? $damage_resolution['mutations'] : [];
        $spell_damage_packet = is_array($damage_resolution['damage_packet'] ?? NULL) ? $damage_resolution['damage_packet'] : NULL;
        $target_defeated = !empty($damage_resolution['is_defeated']);
        $missiles_fired = is_numeric($damage_resolution['missiles_fired'] ?? NULL) ? (int) $damage_resolution['missiles_fired'] : NULL;
        $damage_disposition_change = $this->applyDamageTriggeredHostilityConsequences(
          $campaign_id > 0 ? $campaign_id : NULL,
          $encounter_id,
          $actor_id,
          (string) $target_id,
          $spell_damage_packet
        );
        if ($damage_disposition_change !== NULL) {
          $disposition_change = $damage_disposition_change;
        }
      }

      return [
        'cast' => TRUE,
        'execution_request' => $this->combatResolutionContractService->buildCombatExecutionRequest(
          'cast_spell',
          $actor_id,
          $target_id,
          $params
        ),
        'target_id' => $spell_reflected ? $effect_target_refs[0] : $target_id,
        'spell_reflected' => $spell_reflected,
        'spell' => $spell_name,
        'is_focus_spell' => TRUE,
        'focus_points_remaining' => max(0, (int) ($focus_remaining ?? 0)),
        'spell_dc' => $spell_dc,
        'attack_result' => $attack_result,
        'damage' => $spell_damage,
        'healing' => $damage_resolution['healing'] ?? NULL,
        'damage_type' => $spell_damage_type,
        'damage_packet' => $spell_damage_packet,
        'target_results' => $damage_resolution['target_results'] ?? [],
        'state_effect_packets' => $damage_resolution['state_effect_packets'] ?? [],
        'effect_contract' => $this->buildSpellEffectContract($spell_contract),
        'missiles_fired' => $missiles_fired,
        'is_defeated' => $target_defeated,
        'disposition_change' => $disposition_change,
        'resolution_envelope' => $this->combatResolutionContractService->buildResolutionEnvelope(
          $this->combatResolutionContractService->buildCombatExecutionRequest(
            'cast_spell',
            $actor_id,
            $target_id,
            $params
          ),
          array_values(array_filter([$spell_damage_packet], 'is_array')),
          [
            'spell' => $spell_name,
            'damage' => $spell_damage,
            'damage_type' => $spell_damage_type,
            'missiles_fired' => $missiles_fired,
            'is_defeated' => $target_defeated,
          ]
        ),
        'narration' => NULL,
        'mutations' => array_merge([['entity_id' => $actor_id]], $spell_damage_mutations),
      ];
    }

    $slot_level = $cast_at_level > 0 ? $cast_at_level : $spell_level;
    if ($slot_level < 1) {
      $slot_level = 1;
    }
    $slot_key = (string) $slot_level;

    if (!isset($edata_cs['spell_slots'])) {
      $edata_cs['spell_slots'] = [];
    }
    $slot_data_cs = $edata_cs['spell_slots'][$slot_key] ?? ['max' => 0, 'used' => 0];
    $slots_avail = max(0, (int) ($slot_data_cs['max'] ?? 0) - (int) ($slot_data_cs['used'] ?? 0));
    if (!$has_canonical_sheet && $slots_avail < 1) {
      return ['cast' => FALSE, 'error' => "No level-{$slot_level} spell slots remaining.", 'mutations' => [], 'narration' => NULL];
    }

    $use_divine_font = !empty($params['use_divine_font'])
      && strtolower((string) (
        $canonical_state['basicInfo']['class']
        ?? $canonical_state['class']
        ?? ''
      )) === 'cleric'
      && in_array(strtolower((string) $spell_id), ['heal', 'harm'], TRUE);
    $casting_type = strtolower((string) (
      $canonical_state['casting_type']
      ?? $canonical_state['spells']['casting_type']
      ?? $edata_cs['casting_type']
      ?? 'spontaneous'
    ));
    if ($casting_type === 'prepared' && !$use_divine_font) {
      $prepared_cs = $canonical_state['prepared_spells'][$slot_key]
        ?? $canonical_state['state']['prepared_spells'][$slot_key]
        ?? $canonical_state['spells']['prepared_spells'][$slot_key]
        ?? $edata_cs['prepared_spells'][$slot_key]
        ?? [];
      if (!$prepared_spell_list_contains_spell($prepared_cs, (string) $spell_name, $spell_id)) {
        return ['cast' => FALSE, 'error' => "'{$spell_name}' is not prepared in a level-{$slot_level} slot.", 'mutations' => [], 'narration' => NULL];
      }
    }

    $slots_remaining = NULL;
    $canonical_consumed = FALSE;
    if ($use_divine_font && $has_canonical_sheet) {
      try {
        $font = $this->characterStateService->castDivineFontSpell(
          $canonical_character_id,
          (string) $spell_id,
          $slot_level,
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id
        );
        $canonical_state = is_array($font['state'] ?? NULL)
          ? $font['state']
          : $canonical_state;
        $sync_canonical_spellcasting_projection(
          $encounter_id,
          $actor_id,
          $campaign_id,
          $dungeon_data,
          $canonical_state
        );
        $canonical_consumed = TRUE;
        $slots_remaining = (int) ($font['remaining'] ?? 0);
      }
      catch (\InvalidArgumentException|\RuntimeException $exception) {
        return [
          'cast' => FALSE,
          'error' => $exception->getMessage(),
          'mutations' => [],
          'narration' => NULL,
        ];
      }
    }

    if ($has_canonical_sheet && !$canonical_consumed) {
      try {
        $consume_result = $this->characterStateService->castSpell(
          $canonical_character_id,
          $spell_id !== '' ? $spell_id : (string) $spell_name,
          $slot_level,
          FALSE,
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id
        );
        $slots_remaining = isset($consume_result['remaining']) ? max(0, (int) $consume_result['remaining']) : NULL;
        if (!is_array($canonical_state)) {
          $canonical_state = $this->characterStateService->getState(
            $canonical_character_id,
            $campaign_id > 0 ? $campaign_id : NULL,
            $canonical_instance_id
          );
        }
        if (is_array($canonical_state)) {
          $apply_canonical_state_after_spell_consume($canonical_state, FALSE, $slot_level, max(0, (int) ($slots_remaining ?? 0)));
          $sync_canonical_spellcasting_projection($encounter_id, $actor_id, $campaign_id, $dungeon_data, $canonical_state);
        }
        $canonical_consumed = TRUE;
      }
      catch (\InvalidArgumentException $exception) {
        return [
          'cast' => FALSE,
          'error' => $normalize_spell_resource_error_message($exception->getMessage(), FALSE, $slot_level),
          'mutations' => [],
          'narration' => NULL,
        ];
      }
    }

    if (!$canonical_consumed) {
      return [
        'cast' => FALSE,
        'error' => 'Canonical character sheet is required for spellcasting resource updates.',
        'mutations' => [],
        'narration' => NULL,
      ];
    }

    if ($target_id !== NULL && trim($target_id) !== '') {
      $damage_resolution = $this->resolveCanonicalSpellEffects(
        $encounter_id,
        $effect_source_actor_id,
        $effect_target_refs,
        (string) $spell_id,
        (string) $spell_name,
        (int) $slot_level,
        (int) ($params['action_cost'] ?? 1),
        NULL,
        $spellcasting_ability_modifier,
        $spell_reflected
          ? ['degree' => 'success']
          : (is_array($params['spell_attack_result_override'] ?? NULL) ? $params['spell_attack_result_override'] : NULL),
        (array) ($params['selected_target_set'] ?? [])
      );
      if (!empty($damage_resolution['error'])) {
        return [
          'cast' => FALSE,
          'error' => (string) $damage_resolution['error'],
          'mutations' => [],
          'narration' => NULL,
        ];
      }
      if (is_numeric($damage_resolution['damage'] ?? NULL)) {
        $spell_damage = (int) $damage_resolution['damage'];
      }
      $spell_damage_type = is_string($damage_resolution['damage_type'] ?? NULL) ? (string) $damage_resolution['damage_type'] : NULL;
      $spell_damage_mutations = is_array($damage_resolution['mutations'] ?? NULL) ? $damage_resolution['mutations'] : [];
      $spell_damage_packet = is_array($damage_resolution['damage_packet'] ?? NULL) ? $damage_resolution['damage_packet'] : NULL;
      $target_defeated = !empty($damage_resolution['is_defeated']);
      $missiles_fired = is_numeric($damage_resolution['missiles_fired'] ?? NULL) ? (int) $damage_resolution['missiles_fired'] : NULL;
      $damage_disposition_change = $this->applyDamageTriggeredHostilityConsequences(
        $campaign_id > 0 ? $campaign_id : NULL,
        $encounter_id,
        $actor_id,
        (string) $target_id,
        $spell_damage_packet
      );
      if ($damage_disposition_change !== NULL) {
        $disposition_change = $damage_disposition_change;
      }
    }

    $incapacitation_note = NULL;
    $is_incapacitation_spell = !empty($params['is_incapacitation']);
    if ($is_incapacitation_spell) {
      $caster_level = (int) ($edata_cs['level'] ?? $params['caster_level'] ?? 1);
      $target_level = (int) ($params['target_level'] ?? 0);
      if ($target_level > (int) floor($caster_level / 2)) {
        $incapacitation_note = "Incapacitation: target level ({$target_level}) exceeds half caster level (" . floor($caster_level / 2) . "); degrees of success shifted one step toward success.";
      }
    }

    $avert_gaze_note = NULL;
    if (!empty($params['is_gaze']) && $target_id) {
      $enc_ag2 = $this->encounterStore->loadEncounter($encounter_id);
      $ptcp_ag2 = $enc_ag2 ? $this->findEncounterParticipantByEntityId($enc_ag2, $target_id) : NULL;
      if ($ptcp_ag2) {
        $edata_ag2 = !empty($ptcp_ag2['entity_ref']) ? json_decode((string) $ptcp_ag2['entity_ref'], TRUE) : [];
        if (!empty($edata_ag2['avert_gaze_active'])) {
          $spell_dc = max(1, $spell_dc - 2);
          $avert_gaze_note = 'Avert Gaze active: spell_dc reduced by 2 (circumstance bonus to save).';
        }
      }
    }

    if ($should_trigger_negative_spell_disposition) {
      $disposition_change = $this->applyClassifiedDispositionMutation(
        $campaign_id > 0 ? $campaign_id : NULL,
        'cast_spell',
        $actor_id,
        $target_id,
        sprintf('Encounter spell cast against %s: %s', (string) $target_id, (string) $spell_name),
        [
          'relationship_type' => 'combat',
          'relationship_status' => 'known',
          'idempotency_key' => sha1(json_encode([
            'encounter_id' => $encounter_id,
            'event_type' => 'negative_effect_spell',
            'source' => $actor_id,
            'target' => (string) $target_id,
            'spell_name' => (string) $spell_name,
            'cast_at_level' => $slot_level,
            'attack_result' => $attack_result,
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
          'is_negative_effect_spell' => !empty($params['is_negative_effect_spell']),
          'requires_attack_roll' => $requires_attack_roll,
        ]
      );
    }

    return [
      'cast' => TRUE,
      'execution_request' => $this->combatResolutionContractService->buildCombatExecutionRequest(
        'cast_spell',
        $actor_id,
        $target_id,
        $params
      ),
      'target_id' => $spell_reflected ? $effect_target_refs[0] : $target_id,
      'spell_reflected' => $spell_reflected,
      'spell' => $spell_name,
      'spell_level' => $spell_level,
      'cast_at_level' => $slot_level,
      'heightened' => $slot_level > $spell_level,
      'slots_remaining' => max(0, (int) ($slots_remaining ?? ($slots_avail - 1))),
      'spell_dc' => $spell_dc,
      'spell_attack_modifier' => $spell_attack_mod,
      'attack_result' => $attack_result,
      'damage' => $spell_damage,
      'healing' => $damage_resolution['healing'] ?? NULL,
      'damage_type' => $spell_damage_type,
      'damage_packet' => $spell_damage_packet,
      'target_results' => $damage_resolution['target_results'] ?? [],
      'state_effect_packets' => $damage_resolution['state_effect_packets'] ?? [],
      'effect_contract' => $this->buildSpellEffectContract($spell_contract),
      'missiles_fired' => $missiles_fired,
      'is_defeated' => $target_defeated,
      'disposition_change' => $disposition_change,
      'resolution_envelope' => $this->combatResolutionContractService->buildResolutionEnvelope(
        $this->combatResolutionContractService->buildCombatExecutionRequest(
          'cast_spell',
          $actor_id,
          $target_id,
          $params
        ),
        array_values(array_filter([$spell_damage_packet], 'is_array')),
        [
          'spell' => $spell_name,
          'damage' => $spell_damage,
          'damage_type' => $spell_damage_type,
          'missiles_fired' => $missiles_fired,
          'is_defeated' => $target_defeated,
        ]
      ),
      'metamagic_applied' => $metamagic_applied,
      'incapacitation_note' => $incapacitation_note,
      'avert_gaze_note' => $avert_gaze_note,
      'narration' => NULL,
      'mutations' => array_merge([['entity_id' => $actor_id]], $spell_damage_mutations),
    ];
  }

  /**
   * The caster's spellcasting ability modifier from canonical actor state.
   *
   * NULL when the actor records no casting ability or score for it; spells
   * that add this modifier then fail explicitly instead of adding zero.
   */
  protected static function spellcastingAbilityModifier(?array $canonical_state): ?int {
    $ability = strtolower(trim((string) ($canonical_state['spells']['casting_ability'] ?? '')));
    $short = ['strength' => 'str', 'dexterity' => 'dex', 'constitution' => 'con', 'intelligence' => 'int', 'wisdom' => 'wis', 'charisma' => 'cha'];
    $long = array_search($ability, $short, TRUE) ?: $ability;
    if (!isset($short[$long])) {
      return NULL;
    }
    $score = $canonical_state['abilities'][$long] ?? $canonical_state['abilities'][$short[$long]] ?? NULL;

    return is_numeric($score) ? (int) floor(((int) $score - 10) / 2) : NULL;
  }

  /**
   * Resolve canonical spell effects through the shared effect resolver.
   */
  protected function resolveCanonicalSpellEffects(
    int $encounter_id,
    string $source_actor_id,
    array $target_refs,
    string $spell_id,
    string $spell_name,
    int $cast_rank,
    int $action_cost,
    ?array $target_participant_hint = NULL,
    ?int $spellcasting_ability_modifier = NULL,
    ?array $attack_result_override = NULL,
    array $selected_target_set = []
  ): array {
    if ($this->spellEffectResolver === NULL) {
      return ['error' => 'Canonical spell effect resolver is unavailable.'];
    }
    $spell = $this->spellCatalog->getSpell($spell_id !== '' ? $spell_id : $spell_name);
    if ($spell === NULL) {
      return ['error' => "Spell '{$spell_name}' is not present in the canonical spell registry."];
    }

    $source_participant = $this->findEncounterParticipantByEntityId(
      $this->encounterStore->loadEncounter($encounter_id) ?: [],
      $source_actor_id
    );
    $source_data = !empty($source_participant['entity_ref'])
      ? json_decode((string) $source_participant['entity_ref'], TRUE)
      : [];
    $spell_dc = (int) ($source_data['spell_dc'] ?? 10);
    $spell_attack_modifier = (int) ($source_data['spell_attack_modifier'] ?? 0);
    try {
      $resolution = $this->spellEffectResolver->resolve(
        $encounter_id,
        $source_actor_id,
        $selected_target_set !== [] ? $selected_target_set : $target_refs,
        $spell,
        $cast_rank,
        $spell_dc,
        $spell_attack_modifier,
        $action_cost,
        $spellcasting_ability_modifier,
        $attack_result_override
      );
    }
    catch (\InvalidArgumentException $exception) {
      // A contract failure stops the cast and is shown to the player.
      return ['error' => $exception->getMessage()];
    }
    $target_result = is_array($resolution['target_results'][0] ?? NULL) ? $resolution['target_results'][0] : [];
    $first_packet = is_array($resolution['damage_packets'][0] ?? NULL) ? $resolution['damage_packets'][0] : NULL;

    return [
      'damage' => (int) ($resolution['damage'] ?? 0),
      'healing' => (int) ($resolution['healing'] ?? 0),
      'damage_type' => is_string($first_packet['damage_type'] ?? NULL) ? $first_packet['damage_type'] : NULL,
      'damage_packet' => $first_packet,
      'target_results' => $resolution['target_results'] ?? [],
      'state_effect_packets' => $resolution['state_effect_packets'] ?? [],
      'mutations' => $resolution['mutations'] ?? [],
      'is_defeated' => !empty($resolution['is_defeated']),
      'missiles_fired' => $this->isCanonicalMagicMissile($spell_id)
        ? max(1, min(3, $action_cost)) * (1 + max(0, (int) floor((max(1, $cast_rank) - 1) / 2)))
        : NULL,
      'degree' => $target_result['degree'] ?? NULL,
    ];
  }

  protected function isCanonicalMagicMissile(string $spell_id): bool {
    return preg_replace('/[^a-z0-9]+/', '', strtolower($spell_id)) === 'magicmissile';
  }

  /**
   * Project the canonical effect contract for GM, actor, and client context.
   */
  protected function buildSpellEffectContract(array $spell): array {
    return [
      'description' => (string) ($spell['description'] ?? ''),
      'targets' => (string) ($spell['targets'] ?? ''),
      'area' => (string) ($spell['area'] ?? ''),
      'duration' => (string) ($spell['duration'] ?? ''),
      'damage' => is_array($spell['damage'] ?? NULL) ? $spell['damage'] : [],
      'conditions_caused' => is_array($spell['conditions_caused'] ?? NULL) ? $spell['conditions_caused'] : [],
      'outcomes' => is_array($spell['effects']['outcomes'] ?? NULL) ? $spell['effects']['outcomes'] : [],
    ];
  }

  protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
    $needle_raw = trim($entity_id);
    if ($needle_raw === '') {
      return NULL;
    }
    $needle_canonical = $this->normalizeEntityRefKey($needle_raw);

    foreach (($encounter['participants'] ?? []) as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      foreach ($this->collectParticipantEntityRefs($participant) as $candidate) {
        if ($candidate === $needle_raw || $this->normalizeEntityRefKey($candidate) === $needle_canonical) {
          return $participant;
        }
      }
    }

    return NULL;
  }

  /**
   * @return string[]
   */
  protected function collectParticipantEntityRefs(array $participant): array {
    $candidates = [];
    foreach (['entity_id', 'entity_ref'] as $key) {
      $value = $participant[$key] ?? NULL;
      if (is_scalar($value)) {
        $normalized = trim((string) $value);
        if ($normalized !== '') {
          $candidates[] = $normalized;
        }
      }
    }

    $entity_ref = $participant['entity_ref'] ?? NULL;
    if (is_scalar($entity_ref)) {
      $decoded = json_decode((string) $entity_ref, TRUE);
      if (is_array($decoded)) {
        foreach (['entity_id', 'instance_id', 'entity_instance_id', 'content_id', 'id'] as $key) {
          $value = $decoded[$key] ?? NULL;
          if (is_scalar($value)) {
            $normalized = trim((string) $value);
            if ($normalized !== '') {
              $candidates[] = $normalized;
            }
          }
        }
      }
    }

    $unique = [];
    $seen = [];
    foreach ($candidates as $candidate) {
      if (!isset($seen[$candidate])) {
        $seen[$candidate] = TRUE;
        $unique[] = $candidate;
      }
    }

    return $unique;
  }

  protected function normalizeEntityRefKey(string $value): string {
    $value = strtolower(trim($value));
    if ($value === '') {
      return '';
    }
    $normalized = preg_replace('/[^a-z0-9]+/', '', $value);
    if (is_string($normalized) && $normalized !== '') {
      return $normalized;
    }

    return $value;
  }

  /**
   * Normalize a spell/feat AOE declaration into one shared template contract.
   */
  protected function normalizeAreaTemplate(array $params, array $contract): ?array {
    if (is_array($params['area_template'] ?? NULL)) {
      $template = $params['area_template'];
    }
    elseif (is_array($contract['area'] ?? NULL)) {
      $template = $contract['area'];
    }
    else {
      $raw = trim((string) ($params['area'] ?? $contract['area'] ?? ''));
      if ($raw === '') {
        return NULL;
      }
      preg_match_all(
        '/(\\d+)\\s*(?:-|\\s)?foot\\s+(burst|cone|emanation|line)/i',
        $raw,
        $matches,
        PREG_SET_ORDER
      );
      if ($matches === []) {
        throw new \RuntimeException("Unsupported area template '{$raw}'.");
      }
      $selected_shape = strtolower(trim((string) (
        $params['area_shape'] ?? $params['shape'] ?? ''
      )));
      $match = count($matches) === 1
        ? $matches[0]
        : NULL;
      if ($match === NULL && $selected_shape !== '') {
        foreach ($matches as $candidate) {
          if (strtolower((string) $candidate[2]) === $selected_shape) {
            $match = $candidate;
            break;
          }
        }
      }
      if (!is_array($match)) {
        throw new \RuntimeException(
          "Area template '{$raw}' requires an area_shape selection."
        );
      }
      $template = [
        'shape' => strtolower($match[2]),
        'size_ft' => (int) $match[1],
      ];
    }
    $shape = strtolower(trim((string) ($template['shape'] ?? $template['type'] ?? '')));
    if (!in_array($shape, ['burst', 'cone', 'emanation', 'line'], TRUE)) {
      throw new \RuntimeException("Unsupported area template shape '{$shape}'.");
    }
    $size_ft = max(0, (int) ($template['size_ft'] ?? $template['radius_feet'] ?? $template['length_feet'] ?? 0));
    if ($size_ft <= 0) {
      throw new \RuntimeException('Area template size must be positive.');
    }
    return [
      'shape' => $shape,
      'size_ft' => $size_ft,
      'direction' => trim((string) ($params['direction'] ?? $template['direction'] ?? '')),
      'origin_hex' => is_array($params['origin_hex'] ?? NULL)
        ? $params['origin_hex']
        : (is_array($template['origin_hex'] ?? NULL) ? $template['origin_hex'] : NULL),
      'include_origin' => !empty($params['include_origin'] ?? $template['include_origin'] ?? FALSE),
      'target_filter' => strtolower(trim((string) ($params['target_filter'] ?? $template['target_filter'] ?? 'all'))),
    ];
  }

  /**
   * Open, confirm, or bypass an authoritative interactive AoE selection.
   *
   * @param array<string, mixed> $encounter
   * @param array<string, mixed> $actor
   * @param array<int, string> $target_refs
   * @param array<string, mixed> $template
   * @param array<string, mixed> $params
   * @param array<string, mixed> $game_state
   *
   * @return array<string, mixed>
   */
  protected function resolveInteractiveAoeTargets(
    array $encounter,
    array $actor,
    array $target_refs,
    array $template,
    array $params,
    array &$game_state,
    array $dungeon_data = []
  ): array {
    $selection_policy = is_array($params['target_selection_policy'] ?? NULL)
      ? $params['target_selection_policy']
      : [];
    $selection_mode = strtolower(trim((string) (
      $selection_policy['mode']
      ?? $params['target_selection_mode']
      ?? 'automatic'
    )));
    $selection_policy['mode'] = $selection_mode;
    if ($selection_mode === 'automatic') {
      if ($this->effectAreaTargetResolver === NULL) {
        throw new \RuntimeException(
          'Canonical mixed-scope area target resolver is unavailable.'
        );
      }
      $target_set = $this->effectAreaTargetResolver->resolve(
        $encounter,
        $dungeon_data,
        $actor,
        $template,
        $selection_policy
      );
      return [
        'target_refs' => array_map(
          static fn(array $target): string => (string) $target['id'],
          $target_set
        ),
        'target_set' => $target_set,
      ];
    }
    if ($this->aoeTargetSelection === NULL) {
      throw new \RuntimeException(
        'Interactive AoE target selection service is unavailable.'
      );
    }
    $actor_id = (string) (
      $actor['entity_id'] ?? $actor['entity_ref'] ?? $actor['id'] ?? ''
    );
    $action_id = (string) (
      $params['spell_id']
      ?? $params['feat_id']
      ?? $params['action_id']
      ?? 'area-action'
    );
    $selection_id = trim((string) (
      $params['target_selection_id']
      ?? ('aoe-' . $action_id . '-' . $actor_id . '-' . sha1(json_encode(
        $template,
        JSON_UNESCAPED_SLASHES
      )))
    ));
    $confirmation = is_array($params['target_selection'] ?? NULL)
      ? $params['target_selection']
      : [];
    if ($confirmation === []) {
      if ($this->effectAreaTargetResolver === NULL) {
        throw new \RuntimeException(
          'Interactive AoE selection requires the mixed-scope area resolver.'
        );
      }
      $candidate_targets = $this->effectAreaTargetResolver->resolve(
          $encounter,
          $dungeon_data,
          $actor,
          $template,
          $selection_policy
        );
      $session = $this->aoeTargetSelection->open($game_state, [
        'selection_id' => $selection_id,
        'action_id' => $action_id,
        'status' => 'awaiting_target_selection',
        'revision' => (int) (
          $params['target_selection_revision'] ?? 1
        ),
        'area' => $template,
        'selection_policy' => $selection_policy,
        'candidate_targets' => $candidate_targets,
        'actor_id' => $actor_id,
        'encounter_id' => (int) ($encounter['id'] ?? 0),
      ]);
      return [
        'awaiting_target_selection' => TRUE,
        'selection' => $session,
        'cast' => FALSE,
        'mutations' => [],
        'events' => [],
      ];
    }
    $confirmation['selection_id'] = (string) (
      $confirmation['selection_id'] ?? $selection_id
    );
    $confirmation['actor_id'] = (string) (
      $confirmation['actor_id'] ?? $actor_id
    );
    $confirmation['current_candidates'] =
      $this->effectAreaTargetResolver->resolve(
        $encounter,
        $dungeon_data,
        $actor,
        $template,
        $selection_policy
      );
    $selected = $this->aoeTargetSelection->confirm(
      $game_state,
      $confirmation
    );
    return [
      'target_refs' => array_values(array_map(
        static fn(array $target): string => (string) $target['id'],
        $selected
      )),
      'target_set' => $selected,
    ];
  }

  /**
   * Resolve one normalized template into canonical participant refs.
   *
   * @return array<int, string>
   */
  protected function resolveAreaTargetRefs(
    array $encounter,
    array $actor,
    array $explicit_refs,
    array $template
  ): array {
    if (!$this->areaResolver) {
      throw new \RuntimeException('Canonical area resolver is unavailable.');
    }
    $participants = (array) ($encounter['participants'] ?? []);
    $origin = is_array($template['origin_hex'] ?? NULL)
      ? $template['origin_hex']
      : [
          'q' => (int) ($actor['position_q'] ?? 0),
          'r' => (int) ($actor['position_r'] ?? 0),
        ];
    $size_hexes = max(1, (int) ceil((int) $template['size_ft'] / 5));
    $ids = match ((string) $template['shape']) {
      'burst' => $this->areaResolver->resolveBurst(
        (int) $origin['q'],
        (int) $origin['r'],
        $size_hexes,
        $participants
      ),
      'cone' => $this->areaResolver->resolveCone(
        $origin,
        (string) $template['direction'],
        $size_hexes,
        $participants
      ),
      'emanation' => $this->areaResolver->resolveEmanation(
        $origin,
        $size_hexes,
        $participants,
        !empty($template['include_origin'])
      ),
      'line' => $this->areaResolver->resolveLine(
        $origin,
        (string) $template['direction'],
        $size_hexes,
        $participants
      ),
    };
    if ($ids === []) {
      throw new \RuntimeException('Area template selected no participants.');
    }
    $target_filter = (string) ($template['target_filter'] ?? 'all');
    $actor_team = strtolower((string) ($actor['team'] ?? ''));
    $refs = [];
    foreach ($participants as $participant) {
      if (!is_array($participant) || !in_array((int) ($participant['id'] ?? 0), $ids, TRUE)) {
        continue;
      }
      $team = strtolower((string) ($participant['team'] ?? ''));
      if ($target_filter === 'enemies' && $team === $actor_team) {
        continue;
      }
      if ($target_filter === 'allies' && $team !== $actor_team) {
        continue;
      }
      $refs[] = (string) (
        $participant['entity_id']
        ?? $participant['entity_ref']
        ?? $participant['id']
      );
    }
    return array_values(array_unique(array_filter($refs)));
  }

  /**
   * Resolve participant axial hex from encounter participant payload.
   *
   * @return array{q:int, r:int}|null
   *   Normalized hex payload or NULL when unavailable.
   */
  protected function resolveParticipantHex(array $participant): ?array {
    $q = $participant['position_q'] ?? NULL;
    $r = $participant['position_r'] ?? NULL;
    if (!is_scalar($q) || !is_scalar($r)) {
      return NULL;
    }
    return [
      'q' => (int) $q,
      'r' => (int) $r,
    ];
  }

  /**
   * Apply immediate hostility consequences from authoritative damage packets.
   */
  protected function applyDamageTriggeredHostilityConsequences(
    ?int $campaign_id,
    int $encounter_id,
    string $attacker_actor_ref,
    string $victim_actor_ref,
    ?array $damage_packet
  ): ?array {
    if (
      $campaign_id === NULL
      || $campaign_id <= 0
      || $encounter_id <= 0
      || $this->relationshipAttitudeService === NULL
      || $this->relationshipsActorIdentityResolverService === NULL
    ) {
      return NULL;
    }
    $attacker_actor_ref = trim($attacker_actor_ref);
    $victim_actor_ref = trim($victim_actor_ref);
    if ($attacker_actor_ref === '' || $victim_actor_ref === '' || $attacker_actor_ref === $victim_actor_ref) {
      return NULL;
    }

    $damage_amount = isset($damage_packet['amount']) && is_numeric($damage_packet['amount'])
      ? (int) $damage_packet['amount']
      : 0;
    if ($damage_amount <= 0) {
      return NULL;
    }

    $victim_identity = $this->relationshipsActorIdentityResolverService->resolveInstitutionActorIdentity($campaign_id, $victim_actor_ref);
    $attacker_identity = $this->relationshipsActorIdentityResolverService->resolveInstitutionActorIdentity($campaign_id, $attacker_actor_ref);
    if (!is_array($victim_identity) || !is_array($attacker_identity)) {
      return NULL;
    }

    $victim_undead_membership_subject = $this->actorHasInstitutionMembership($campaign_id, $victim_identity, 'institution_ancestry_undead')
      ? 'institution_ancestry_undead'
      : '';
    $witnesses = [];
    $this->upsertDamageHostilityEdge(
      $campaign_id,
      $victim_identity,
      $attacker_identity,
      $encounter_id,
      $damage_amount,
      TRUE,
      $victim_undead_membership_subject
    );
    $witnesses[] = $victim_actor_ref;

    if ($victim_undead_membership_subject !== '') {
      $encounter = $this->encounterStore->loadEncounter($encounter_id);
      $participants = is_array($encounter['participants'] ?? NULL) ? $encounter['participants'] : [];
      foreach ($participants as $participant) {
        if (!is_array($participant)) {
          continue;
        }
        $peer_ref = trim((string) ($participant['entity_id'] ?? ''));
        if ($peer_ref === '' || $peer_ref === $victim_actor_ref || $peer_ref === $attacker_actor_ref) {
          continue;
        }
        if (!empty($participant['is_defeated'])) {
          continue;
        }
        $peer_identity = $this->relationshipsActorIdentityResolverService->resolveInstitutionActorIdentity($campaign_id, $peer_ref);
        if (!is_array($peer_identity) || !$this->actorHasInstitutionMembership($campaign_id, $peer_identity, 'institution_ancestry_undead')) {
          continue;
        }
        $this->upsertDamageHostilityEdge(
          $campaign_id,
          $peer_identity,
          $attacker_identity,
          $encounter_id,
          $damage_amount,
          FALSE,
          $victim_undead_membership_subject
        );
        $witnesses[] = $peer_ref;
      }
    }

    return [
      'source_actor_ref' => $victim_actor_ref,
      'target_actor_ref' => $attacker_actor_ref,
      'event_type' => 'damage_application_hostility_override',
      'reason' => 'Damage packet triggered immediate hostility for victim and undead peers.',
      'changed' => TRUE,
      'classification' => [
        'matched' => TRUE,
        'damage_amount' => $damage_amount,
        'witnesses' => array_values(array_unique($witnesses)),
      ],
    ];
  }

  /**
   * Persist one directed immediate-hostility edge after combat damage.
   *
   * @param array<string,string> $source_identity
   * @param array<string,string> $target_identity
   */
  protected function upsertDamageHostilityEdge(
    int $campaign_id,
    array $source_identity,
    array $target_identity,
    int $encounter_id,
    int $damage_amount,
    bool $is_direct_victim,
    string $witness_institution_subject_id = ''
  ): void {
    if ($this->relationshipAttitudeService === NULL) {
      return;
    }
    $source_type = trim((string) ($source_identity['source_type'] ?? ''));
    $source_id = trim((string) ($source_identity['source_id'] ?? ''));
    $target_type = trim((string) ($target_identity['source_type'] ?? ''));
    $target_id = trim((string) ($target_identity['source_id'] ?? ''));
    if ($source_type === '' || $source_id === '' || $target_type === '' || $target_id === '') {
      return;
    }
    $this->relationshipAttitudeService->upsertRelationshipAttitude(
      $campaign_id,
      $source_type,
      $source_id,
      $target_type,
      $target_id,
      DispositionAuthorityContract::LABEL_HOSTILE,
      'combat',
      'known',
      [
        'score' => -100,
        'score_source' => 'relationship_state_score',
        'trigger' => 'damage_application',
        'encounter_id' => $encounter_id,
        'damage_amount' => $damage_amount,
        'peer_witness' => !$is_direct_victim,
        'witness_institution_subject_id' => trim($witness_institution_subject_id),
      ]
    );
  }

  /**
   * Resolve whether an actor identity carries a specific institution membership.
   *
   * @param array<string,string> $identity
   */
  protected function actorHasInstitutionMembership(int $campaign_id, array $identity, string $target_subject_id): bool {
    if ($this->institutionMembershipService === NULL) {
      return FALSE;
    }
    $source_type = trim((string) ($identity['source_type'] ?? ''));
    $source_id = trim((string) ($identity['source_id'] ?? ''));
    if ($campaign_id <= 0 || $source_type === '' || $source_id === '' || trim($target_subject_id) === '') {
      return FALSE;
    }
    $memberships = $this->institutionMembershipService->listActorInstitutionMemberships($campaign_id, $source_type, $source_id);
    foreach ($memberships as $membership) {
      if (!is_array($membership)) {
        continue;
      }
      if (trim((string) ($membership['target_id'] ?? '')) === $target_subject_id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Apply a classifier-scoped mutation for one encounter action.
   */
  protected function applyClassifiedDispositionMutation(
    ?int $campaign_id,
    string $action_type,
    string $source_actor_ref,
    ?string $target_actor_ref,
    string $event_description,
    array $context = []
  ): ?array {
    if ($campaign_id === NULL || $campaign_id <= 0 || $this->dispositionMutationClassifierService === NULL) {
      return NULL;
    }

    $source_actor_ref = trim($source_actor_ref);
    $target_actor_ref = trim((string) $target_actor_ref);
    if ($source_actor_ref === '' || $target_actor_ref === '' || $this->actorDispositionService === NULL) {
      return NULL;
    }

    $before_summary = $this->actorDispositionService->getDispositionSummary($campaign_id, $source_actor_ref, [], FALSE);
    $before_attitude = strtolower(trim((string) ($before_summary['current_attitude'] ?? '')));
    $before_score = isset($before_summary['current_score']) && is_numeric($before_summary['current_score'])
      ? (int) round((float) $before_summary['current_score'])
      : NULL;

    $classification = $this->dispositionMutationClassifierService->classifyActionMutationScope(
      $campaign_id,
      $action_type,
      $context + [
        'source_entity_ref' => $source_actor_ref,
        'target_entity_ref' => $target_actor_ref,
      ]
    );
    if (empty($classification['matched'])) {
      return NULL;
    }
    $event_type = trim((string) ($classification['event_type'] ?? ''));
    if ($event_type === '') {
      return NULL;
    }

    $after_summary = $this->applyDispositionTriggerMutation(
      $campaign_id,
      $source_actor_ref,
      $target_actor_ref,
      $event_type,
      $event_description,
      $context + ['trigger_classification' => $classification]
    );
    if (!is_array($after_summary)) {
      return NULL;
    }

    $after_attitude = strtolower(trim((string) ($after_summary['current_attitude'] ?? '')));
    $after_score = isset($after_summary['current_score']) && is_numeric($after_summary['current_score'])
      ? (int) round((float) $after_summary['current_score'])
      : NULL;

    return [
      'source_actor_ref' => $source_actor_ref,
      'target_actor_ref' => $target_actor_ref,
      'event_type' => $event_type,
      'reason' => $event_description,
      'changed' => $before_attitude !== $after_attitude || $before_score !== $after_score,
      'before' => [
        'attitude' => $before_attitude,
        'score' => $before_score,
      ],
      'after' => [
        'attitude' => $after_attitude,
        'score' => $after_score,
      ],
      'classification' => $classification,
    ];
  }

  /**
   * Apply one disposition-trigger mutation from encounter action execution.
   */
  protected function applyDispositionTriggerMutation(
    ?int $campaign_id,
    string $source_actor_ref,
    ?string $target_actor_ref,
    string $event_type,
    string $event_description,
    array $context = []
  ): ?array {
    if ($this->actorDispositionService === NULL || $campaign_id === NULL || $campaign_id <= 0) {
      return NULL;
    }
    $source_actor_ref = trim($source_actor_ref);
    $target_actor_ref = trim((string) $target_actor_ref);
    if ($source_actor_ref === '' || $target_actor_ref === '') {
      return NULL;
    }

    return $this->actorDispositionService->applyDispositionEvent(
      $campaign_id,
      $source_actor_ref,
      $event_type,
      $event_description,
      $context + [
        'target_entity_ref' => $target_actor_ref,
        'event_timestamp' => time(),
      ]
    );
  }

}
