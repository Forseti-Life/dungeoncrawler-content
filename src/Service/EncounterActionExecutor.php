<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\Generation\ForestCaveDistrictQueue;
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
  protected ?CombatEffectModifierService $combatEffectModifier;
  protected ?SummonedCreatureService $summonedCreatures = NULL;
  protected ?CachedActorPlacementService $cachedActors = NULL;
  protected ?DismantledItemService $dismantledItems = NULL;
  protected ?GmSpellAdjudicationService $gmSpellAdjudication = NULL;
  protected ?ForestCaveDistrictQueue $forestCaveDistrictQueue = NULL;
  protected ?NativeHexMovementService $nativeMovement = NULL;
  protected $strikeWeaponResolver = NULL;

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
    ?EffectAreaTargetResolverService $effect_area_target_resolver = NULL,
    ?CombatEffectModifierService $combat_effect_modifier = NULL,
    ?SummonedCreatureService $summoned_creatures = NULL,
    ?CachedActorPlacementService $cached_actors = NULL,
    ?DismantledItemService $dismantled_items = NULL,
    ?GmSpellAdjudicationService $gm_spell_adjudication = NULL,
    ?ForestCaveDistrictQueue $forest_cave_district_queue = NULL,
    ?NativeHexMovementService $native_hex_movement = NULL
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
    $this->combatEffectModifier = $combat_effect_modifier;
    $this->summonedCreatures = $summoned_creatures;
    $this->cachedActors = $cached_actors;
    $this->dismantledItems = $dismantled_items;
    $this->gmSpellAdjudication = $gm_spell_adjudication;
    $this->forestCaveDistrictQueue = $forest_cave_district_queue;
    $this->nativeMovement = $native_hex_movement;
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

  public function repeatCanonicalSpellAttack(
    int $encounter_id,
    string $actor_id,
    string $target_id,
    array $repeat_action,
    int $cast_rank,
    array $runtime_context
  ): array {
    if ($target_id === '') {
      throw new \InvalidArgumentException(
        'Repeat spell attack requires a target.'
      );
    }
    $spell_id = (string) (
      $repeat_action['spell_id']
      ?? $repeat_action['definition_id']
      ?? ''
    );
    if ($spell_id === '') {
      throw new \InvalidArgumentException(
        'Repeat spell attack requires a spell id.'
      );
    }
    $spell = $this->spellCatalog->getSpell($spell_id);
    if (!is_array($spell)) {
      throw new \RuntimeException(
        "Repeat spell attack '{$spell_id}' is unavailable."
      );
    }
    $target = $this->findEncounterParticipantByEntityId(
      $this->encounterStore->loadEncounter($encounter_id) ?: [],
      $target_id
    );
    $source = $this->findEncounterParticipantByEntityId(
      $this->encounterStore->loadEncounter($encounter_id) ?: [],
      $actor_id
    );
    $source_state = !empty($source['entity_ref'])
      ? json_decode((string) $source['entity_ref'], TRUE)
      : [];
    $spellcasting_modifier = self::spellcastingAbilityModifier(
      is_array($source_state) ? $source_state : NULL
    );
    return $this->resolveCanonicalSpellEffects(
      $encounter_id,
      $actor_id,
      [$target_id],
      $spell_id,
      (string) ($spell['name'] ?? $spell_id),
      max(1, $cast_rank),
      max(1, (int) ($repeat_action['action_cost'] ?? 1)),
      $target,
      $spellcasting_modifier,
      NULL,
      [],
      $runtime_context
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

  public function resolveActorDecision(
    int $encounter_id,
    string $actor_id,
    string $choice
  ): array {
    if ($this->combatEffectModifier === NULL) {
      throw new \RuntimeException(
        'Actor decisions require the shared effect consumer.'
      );
    }
    $request = $this->combatEffectModifier
      ->actorDecisionRequest($actor_id);
    if (!is_array($request)) {
      throw new \InvalidArgumentException(
        "Actor '{$actor_id}' has no pending decision."
      );
    }
    $choice = strtolower(trim($choice));
    if (!in_array($choice, ['accept', 'refuse'], TRUE)) {
      throw new \InvalidArgumentException(
        'Actor decision must be accept or refuse.'
      );
    }
    $payload = is_array($request['value_payload'] ?? NULL)
      ? $request['value_payload']
      : [];
    $options = is_array($payload['options'] ?? NULL)
      ? $payload['options']
      : [];
    $mutations = array_values(array_filter(
      (array) ($options[$choice] ?? []),
      'is_array'
    ));
    if ($mutations === []) {
      throw new \RuntimeException(
        "Actor decision '{$choice}' has no mutation contract."
      );
    }
    foreach ($mutations as &$mutation) {
      if (is_array($mutation['value_payload'] ?? NULL)) {
        $mutation['value_payload']['task'] = (string) (
          $payload['task'] ?? ''
        );
        $mutation['value_payload']['reward'] = (string) (
          $payload['reward'] ?? ''
        );
      }
      $mutation['metadata'] = array_replace(
        (array) ($mutation['metadata'] ?? []),
        [
          'decision_request_id' => (string) (
            $request['definition_id'] ?? ''
          ),
          'task' => (string) ($payload['task'] ?? ''),
          'reward' => (string) ($payload['reward'] ?? ''),
          'choice' => $choice,
        ]
      );
    }
    unset($mutation);
    $this->combatEffectModifier->expireTargetEffects(
      'participant',
      $actor_id,
      [(string) ($request['definition_id'] ?? '')]
    );
    return $this->applyParticipantMutationBatch(
      $encounter_id,
      $actor_id,
      [[
        'target' => $actor_id,
        'mutations' => $mutations,
      ]],
      'actor-decision:' . $choice
    );
  }

  public function processItemTransfer(
    int $encounter_id,
    string $source_actor_id,
    string $recipient_actor_id,
    string $item_instance_id,
    int $campaign_id
  ): array {
    if ($this->effectApplication === NULL) {
      throw new \RuntimeException(
        'Item transfer requires the canonical effect application service.'
      );
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    $source = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $source_actor_id
      )
      : NULL;
    $recipient = is_array($encounter)
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $recipient_actor_id
      )
      : NULL;
    if (!is_array($source) || !is_array($recipient)) {
      throw new \RuntimeException(
        'Item transfer requires encounter source and recipient.'
      );
    }
    return $this->effectApplication->apply([
      'contract_version' => 'effect-batch-v1',
      'action_id' => 'gift_item',
      'source' => [
        'scope' => 'participant',
        'id' => $source_actor_id,
        'entity_ref' => $source_actor_id,
        'participant_id' => (int) ($source['id'] ?? 0),
      ],
      'targets' => [[
        'target' => [
          'scope' => 'participant',
          'id' => $recipient_actor_id,
          'entity_ref' => $recipient_actor_id,
          'participant_id' => (int) ($recipient['id'] ?? 0),
        ],
        'mutations' => [[
          'kind' => 'item_transfer',
          'value_payload' => [
            'item_instance_id' => $item_instance_id,
            'recipient_has_free_hand' => FALSE,
          ],
        ]],
      ]],
    ], [
      'campaign_id' => $campaign_id,
      'encounter_id' => $encounter_id,
      'action_id' => 'gift_item',
      'source' => [
        'scope' => 'participant',
        'id' => $source_actor_id,
        'entity_ref' => $source_actor_id,
        'participant_id' => (int) ($source['id'] ?? 0),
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
      if ($this->combatEffectModifier !== NULL
        && $this->combatEffectModifier->blocksHostileAction(
          $actor_id,
          $target_id
        )) {
        return [
          'error' => 'This target is protected by an active effect.',
          'mutations' => [],
        ];
      }

      $weapon = $resolve_strike_weapon($actor_id, $params, $dungeon_data, $campaign_id);
      if (!empty($weapon['error'])) {
        return ['error' => $weapon['error']];
      }
      if (!empty($params['related_to_diabolic_edict'])) {
        $weapon['traits'] = array_values(array_unique(array_merge(
          (array) ($weapon['traits'] ?? []),
          ['diabolic_edict_task']
        )));
      }
      $this->expireHostileActionItemEffects(
        $params,
        $weapon
      );
      if ($this->combatEffectModifier !== NULL) {
        $this->combatEffectModifier->expireTargetEffectsForTrigger(
          'participant',
          $target_id,
          'hostile_action'
        );
      }

      if ($this->movementResolver instanceof MovementResolverService) {
        $attacker_hex = $this->resolveParticipantPresentationHex(
          $attacker_participant,
          $dungeon_data
        );
        $target_hex = $this->resolveParticipantPresentationHex(
          $target_participant,
          $dungeon_data
        );
        if (is_array($attacker_hex) && is_array($target_hex)) {
          $params['target_distance_ft'] = $this->movementResolver->distanceFeet(
            $attacker_hex,
            $target_hex
          );
        }
      }
      $restricted_pools_before = (array) ($game_state['turn']['restricted_action_pools'] ?? []);
      $used_restricted_action = FALSE;
      if ((int) ($game_state['turn']['actions_remaining'] ?? 0) <= 0) {
        if (!empty($params['included_in_spell_cast'])) {
          $weapon['defer_action_cost'] = TRUE;
        }
        else {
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
      $consequence_results = $this->resolveHostileActionDamageConsequences(
        $encounter_id,
        $actor_id,
        $target_id,
        $attacker_participant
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
            'total' => (int) ($attack_result['total'] ?? 0),
            'target_ac' => (int) ($attack_result['target_ac'] ?? 0),
            'roll' => (int) ($attack_result['roll'] ?? 0),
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
      foreach ((array) (
        $consequence_results['mutations'] ?? []
      ) as $consequence_mutation) {
        $mutations[] = $consequence_mutation;
      }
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
            'attack_type' => (string) ($weapon['type'] ?? 'melee'),
            'actor_id' => (int) ($attacker_participant['id'] ?? 0),
            'actor_entity_id' => (string) $actor_id,
            'target_id' => (int) ($target_participant['id'] ?? 0),
            'target_entity_id' => (string) $target_id,
            'degree' => (string) ($attack_result['degree'] ?? ''),
            'total' => (int) ($attack_result['total'] ?? 0),
            'target_ac' => (int) ($attack_result['target_ac'] ?? 0),
            'roll' => (int) ($attack_result['roll'] ?? 0),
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

  private function expireHostileActionItemEffects(
    array $params,
    array $weapon
  ): void {
    if ($this->combatEffectModifier === NULL) {
      return;
    }
    $item_refs = array_values(array_unique(array_filter(array_map(
      'strval',
      [
        $params['weapon']['item_instance_id'] ?? '',
        $params['weapon']['item_id'] ?? '',
        $params['item_instance_id'] ?? '',
        $weapon['item_instance_id'] ?? '',
        $weapon['item_id'] ?? '',
        $weapon['weapon_id'] ?? '',
      ]
    ))));
    foreach ($item_refs as $item_ref) {
      if ($this->combatEffectModifier !== NULL
        && $this->combatEffectModifier->activeScopedTargetPayloads(
          'item',
          $item_ref,
          'enchanted_ammunition'
        ) !== []) {
        if ($this->effectApplication === NULL) {
          throw new \RuntimeException(
            'Consumed enchanted ammunition requires EffectApplicationService.'
          );
        }
        $this->effectApplication->apply([
          'contract_version' => 'effect-batch-v1',
          'action_id' => 'consume-enchanted-ammunition',
          'source' => [
            'scope' => 'participant',
            'id' => 'system',
          ],
          'targets' => [[
            'target' => [
              'scope' => 'item',
              'id' => $item_ref,
            ],
            'mutations' => [[
              'kind' => 'item_condition',
              'condition' => 'consumed',
            ]],
          ]],
        ], [
          'action_id' => 'consume-enchanted-ammunition',
        ]);
      }
      $this->combatEffectModifier->expireTargetEffectsForTrigger(
        'item',
        $item_ref,
        'hostile_action'
      );
    }
  }

  /**
   * Resolve sustained effects triggered by a hostile action against a
   * protected target.
   */
  private function resolveHostileActionDamageConsequences(
    int $encounter_id,
    string $actor_id,
    string $target_id,
    array $actor_participant
  ): array {
    if ($this->combatEffectModifier === NULL) {
      return ['mutations' => [], 'damage' => []];
    }
    $consequences = $this->combatEffectModifier
      ->resolveHostileActionConsequences(
        $actor_id,
        $target_id
      );
    if ($consequences === []) {
      return ['mutations' => [], 'damage' => []];
    }
    $entity = json_decode(
      (string) ($actor_participant['entity_ref'] ?? '{}'),
      TRUE
    );
    $entity = is_array($entity) ? $entity : [];
    $will_bonus = (int) (
      $entity['saves']['will']
      ?? $actor_participant['will_save']
      ?? 0
    );
    $damage_by_type = [];
    $checks = [];
    foreach ($consequences as $consequence) {
      $roll = $this->numberGenerationService->rollPathfinderDie(20);
      $degree = $this->combatCalculator->calculateDegreeOfSuccess(
        $roll + $will_bonus,
        (int) $consequence['spell_dc'],
        $roll
      );
      $base = max(0, (int) $consequence['amount']);
      $amount = match ($degree) {
        'critical_success' => 0,
        'success' => (int) floor($base / 2),
        'critical_failure' => $base * 2,
        default => $base,
      };
      $type = strtolower(trim((string) (
        $consequence['damage_type']
      )));
      if ($amount > 0) {
        $damage_by_type[$type] = ($damage_by_type[$type] ?? 0)
          + $amount;
      }
      $checks[] = [
        'definition_id' => (string) $consequence['definition_id'],
        'roll' => $roll,
        'total' => $roll + $will_bonus,
        'dc' => (int) $consequence['spell_dc'],
        'degree' => $degree,
        'amount' => $amount,
        'damage_type' => $type,
      ];
    }
    if ($damage_by_type === []) {
      return ['mutations' => [], 'damage' => $checks];
    }
    $applied = $this->applyDamageBatch(
      $encounter_id,
      $actor_id,
      [$actor_id => $damage_by_type],
      'hostile-action-damage-consequence'
    );
    return [
      'mutations' => (array) ($applied['target_results'] ?? []),
      'damage' => $checks,
    ];
  }

  private function applySaveAreaAuraOnEntry(
    int $encounter_id,
    string $actor_id,
    array $participant
  ): void {
    if ($this->combatEffectModifier === NULL) {
      return;
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    foreach ($this->combatEffectModifier->resolveSaveAreaAuras(
      $participant,
      (array) ($encounter['participants'] ?? [])
    ) as $aura) {
      $payload = (array) ($aura['payload'] ?? []);
      $entity = json_decode(
        (string) ($participant['entity_ref'] ?? '{}'),
        TRUE
      );
      $entity = is_array($entity) ? $entity : [];
      $is_undead = in_array(
        'undead',
        array_map(
          'strtolower',
          array_map('strval', (array) ($entity['traits'] ?? []))
        ),
        TRUE
      );
      $save_type = strtolower(trim((string) (
        $payload['save_type'] ?? 'fortitude'
      )));
      $bonus = (int) (
        $entity['saves'][$save_type]
        ?? $participant[$save_type . '_save']
        ?? 0
      );
      $roll = $this->numberGenerationService->rollPathfinderDie(20);
      $degree = $this->combatCalculator->calculateDegreeOfSuccess(
        $roll + $bonus,
        max(1, (int) ($payload['spell_dc'] ?? 10)),
        $roll
      );
      $entity['area_save_attempts'] = is_array(
        $entity['area_save_attempts'] ?? NULL
      ) ? $entity['area_save_attempts'] : [];
      $entity['area_save_attempts'][(string) $aura['effect_id']] = [
        'degree' => $degree,
        'roll' => $roll,
      ];
      $this->encounterStore->updateParticipant(
        (int) ($participant['id'] ?? 0),
        ['entity_ref' => $entity]
      );
      if (!in_array(
        $degree,
        ['failure', 'critical_failure'],
        TRUE
      )) {
        continue;
      }
      $on_failure = (array) ($payload['on_failure'] ?? []);
      $branch = (array) (
        $on_failure[$is_undead ? 'undead' : 'living']
        ?? $on_failure
      );
      $mutation = match (strtolower((string) (
        $branch['kind'] ?? ''
      ))) {
        'condition_apply' => [[
          'kind' => 'condition_apply',
          'condition' => (string) ($branch['condition'] ?? ''),
          'value' => (int) ($branch['value'] ?? 1),
          'duration' => ['type' => 'encounter', 'remaining' => NULL],
        ]],
        'healing_multiplier' => [[
          'kind' => 'modifier_effect',
          'definition_id' => (string) (
            $aura['definition_id'] ?? 'area-save-healing'
          ),
          'duration' => [
            'type' => 'until_trigger',
            'trigger' => 'area_exit',
          ],
          'value_payload' => [
            'kind' => 'healing_multiplier',
            'multiplier' => (float) ($branch['multiplier'] ?? 1),
          ],
        ]],
        'modifier_effect' => [[
          'kind' => 'modifier_effect',
          'definition_id' => (string) (
            $branch['definition_id']
            ?? $aura['definition_id'] . '-penalty'
          ),
          'effect_name' => (string) (
            $branch['effect_name'] ?? 'Area modifier'
          ),
          'duration' => (array) (
            $branch['duration']
            ?? ['type' => 'fixed_seconds', 'seconds' => 60]
          ),
          'value_payload' => [
            'kind' => 'modifier_effect',
            'stats' => (array) ($branch['stats'] ?? ['attack']),
            'value' => (int) ($branch['value'] ?? 0),
            'modifier_type' => (string) (
              $branch['modifier_type'] ?? 'status'
            ),
            'aura_definition_id' => (string) (
              $aura['definition_id'] ?? ''
            ),
          ],
        ]],
        default => [],
      };
      if ($mutation !== []) {
        $this->applyParticipantMutationBatch(
          $encounter_id,
          (string) ($aura['source_id'] ?? $actor_id),
          [[
            'target' => $actor_id,
            'mutations' => $mutation,
          ]],
          'area-save-aura'
        );
      }
    }
  }

  public function repeatCanonicalAoeAction(
    int $encounter_id,
    string $source_actor_id,
    array $repeat_action
  ): array {
    if ($this->combatEffectModifier === NULL) {
      throw new \RuntimeException(
        'Repeat area actions require the shared effect consumer.'
      );
    }
    $definition_id = trim((string) (
      $repeat_action['definition_id'] ?? ''
    ));
    $increment = (float) (
      $repeat_action['radius_increment_ft'] ?? 0
    );
    if ($definition_id === '' || $increment <= 0) {
      throw new \InvalidArgumentException(
        'Repeat area action requires definition_id and positive radius increment.'
      );
    }
    $maximum = is_numeric($repeat_action['maximum_radius_ft'] ?? NULL)
      ? (float) $repeat_action['maximum_radius_ft']
      : NULL;
    $aura = $this->combatEffectModifier->growModifierAura(
      $source_actor_id,
      $definition_id,
      $increment,
      $maximum
    );
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    if (!is_array($encounter)) {
      throw new \RuntimeException(
        "Encounter {$encounter_id} is unavailable for repeat area action."
      );
    }
    $checked = [];
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $target_id = trim((string) (
        $participant['entity_id'] ?? ''
      ));
      if ($target_id === '' || $target_id === $source_actor_id) {
        continue;
      }
      $this->applySaveAreaAuraOnEntry(
        $encounter_id,
        $target_id,
        $participant
      );
      $checked[] = $target_id;
    }
    return [
      'definition_id' => $definition_id,
      'radius_ft' => (int) (
        $aura['value_payload']['radius_ft'] ?? 0
      ),
      'checked_targets' => $checked,
    ];
  }

  public function processStride(
    int $encounter_id,
    string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    ?int $campaign_id = NULL
  ): array {
    $target_h3 = strtolower(trim((string) (
      $params['target_h3'] ?? $params['targetH3'] ?? ''
    )));
    if ($target_h3 === '') {
      return ['error' => 'Combat movement requires targetH3.', 'mutations' => []];
    }
    if (($campaign_id ?? 0) <= 0) {
      throw new \InvalidArgumentException('Combat movement requires a campaign.');
    }
    $map_id = trim((string) ($dungeon_data['dungeon_id'] ?? $dungeon_data['map_id'] ?? ''));
    if ($map_id === '') {
      throw new \RuntimeException('Combat movement requires an authoritative encounter map.');
    }
    $position_resolver = new \Drupal\dungeoncrawler_content\Service\NativeRoomPositionResolver(
      \Drupal::database()
    );
    $is_forced = !empty($params['is_forced']);
    $movement_type = $params['movement_type'] ?? 'land';
    $encounter_for_actor = NULL;
    $actor_participant = NULL;
    $destination = NULL;
    $native_planned = FALSE;
    $cross_map = FALSE;

    if (!$is_forced && $this->nativeMovement !== NULL) {
      $encounter_for_actor = $this->encounterStore->loadEncounter($encounter_id);
      $actor_participant = $encounter_for_actor ? $this->findEncounterParticipantByEntityId($encounter_for_actor, $actor_id) : NULL;
      if (!$actor_participant) {
        return [
          'error' => 'Combat movement requires an encounter participant.',
          'mutations' => [],
        ];
      }
      $speed = $this->movementResolver
        ? $this->movementResolver->getCreatureSpeed($actor_participant, $movement_type)
        : (is_numeric($params['max_distance_ft_override'] ?? NULL) ? (int) $params['max_distance_ft_override'] : 0);
      if ($speed <= 0) {
        return ['error' => "No {$movement_type} speed.", 'mutations' => []];
      }
      $action_cost = max(1, min(3, (int) ($params['action_cost'] ?? 1)));
      $max_distance = is_numeric($params['max_distance_ft_override'] ?? NULL)
        ? max(0, (int) $params['max_distance_ft_override'])
        : (!empty($params['speed_multiplier'])
          ? (int) ($speed * (int) $params['speed_multiplier'])
          : $speed * $action_cost);
      $authoritative_position = $this->loadAuthoritativeActorPosition(
        (int) $campaign_id,
        $actor_id,
        strtolower(trim((string) ($actor_participant['position_h3'] ?? ''))),
        $position_resolver
      );
      $diagonal_count = (int) ($game_state['turn']['diagonal_count'] ?? 0);
      $planned = $this->nativeMovement->planMove(
        (int) $campaign_id,
        $actor_id,
        $target_h3,
        $max_distance,
        $authoritative_position,
        $movement_type,
        $diagonal_count,
        $actor_participant
      );
      if (isset($planned['error'])) {
        return [
          'error' => (string) $planned['error'],
          'mutations' => [],
        ];
      }
      $destination = is_array($planned['destination'] ?? NULL) ? $planned['destination'] : NULL;
      if (!is_array($destination)
        || trim((string) ($destination['h3_index_res14'] ?? '')) === '') {
        throw new \RuntimeException('Native movement did not resolve an authoritative destination.');
      }
      $target_h3 = strtolower(trim((string) $destination['h3_index_res14']));
      $to_hex = [
        'q' => (int) ($destination['local_hex']['q'] ?? 0),
        'r' => (int) ($destination['local_hex']['r'] ?? 0),
      ];
      $route = is_array($planned['route'] ?? NULL) ? $planned['route'] : [];
      $cost_info = [
        'cost' => (int) ($route['cost'] ?? $planned['cost'] ?? 0),
        'new_diagonal_count' => (int) ($route['new_diagonal_count'] ?? $diagonal_count),
      ];
      $params['distance_ft'] = $cost_info['cost'];
      $native_planned = TRUE;
    }

    if (!$native_planned) {
      $native_position = $position_resolver->findH3(
        $campaign_id,
        $target_h3,
        [$map_id],
      );
      if (!is_array($native_position)) {
        $dungeon_ids = \Drupal::database()->select('dc_campaign_maps', 'm')
          ->fields('m', ['dungeon_id'])
          ->condition('campaign_id', $campaign_id)
          ->execute()
          ->fetchCol();
        $dungeon_ids = array_values(array_unique(array_filter(array_map(
          static fn ($value): string => trim((string) $value),
          $dungeon_ids
        ))));
        if ($dungeon_ids !== []) {
          try {
            $native_position = $position_resolver->findH3(
              $campaign_id,
              $target_h3,
              $dungeon_ids
            );
          }
          catch (\RuntimeException $e) {
            throw new \RuntimeException(
              sprintf('Combat movement H3 %s is ambiguous across campaign layers.', $target_h3),
              0,
              $e
            );
          }
        }
      }
      if (!is_array($native_position)) {
        throw new \RuntimeException(sprintf('Combat movement H3 %s is not available in campaign %d.', $target_h3, $campaign_id));
      }
      $to_hex = ['q' => (int) $native_position['q'], 'r' => (int) $native_position['r']];
      $cross_map = trim((string) ($native_position['dungeon_id'] ?? '')) !== $map_id;
      $destination = [
        'h3_index_res14' => $target_h3,
        'dungeon_id' => (string) ($native_position['dungeon_id'] ?? ''),
        'room_id' => (string) ($native_position['room_id'] ?? ''),
        'local_hex' => $to_hex,
      ];

      if (!$is_forced && $cross_map) {
        throw new \RuntimeException('Combat movement across layers requires native hex movement authority.');
      }
    }

    if (!$native_planned && !$is_forced && !$cross_map && $this->movementResolver) {
      $movement_scope = $this->movementResolver->buildMovementScope($dungeon_data);
      $movement_scope['game_state'] = $game_state;
      $movement_scope['all_squares_difficult_terrain'] = !empty(
        $params['all_squares_difficult_terrain']
      );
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
        $max_distance = is_numeric(
          $params['max_distance_ft_override'] ?? NULL
        )
          ? max(0, (int) $params['max_distance_ft_override'])
          : (!empty($params['speed_multiplier'])
            ? (int) ($speed * (int) $params['speed_multiplier'])
            : $speed * $action_cost);

        $from_h3 = strtolower(trim((string) ($actor_participant['position_h3'] ?? '')));
        if ($from_h3 === '') {
          throw new \RuntimeException('Combat actor has no canonical H3 placement.');
        }
        $from_native = (new NativeRoomPositionResolver(\Drupal::database()))
          ->findH3(
            $campaign_id,
            $from_h3,
            [$map_id],
          );
        $from_hex_calc = [
          'q' => (int) ($from_native['q'] ?? 0),
          'r' => (int) ($from_native['r'] ?? 0),
        ];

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

    if (!$encounter_for_actor) {
      $encounter_for_actor = $this->encounterStore->loadEncounter($encounter_id);
    }
    if ($actor_participant === NULL && $encounter_for_actor) {
      $actor_participant = $this->findEncounterParticipantByEntityId($encounter_for_actor, $actor_id);
    }
    $eidolon_distance_result = $this->resolveEidolonMovementDistance(
      $actor_id,
      $actor_participant,
      $entity,
      $encounter_for_actor,
      $to_hex,
      (int) ($game_state['round'] ?? 0),
      $campaign_id
    );
    if (!empty($eidolon_distance_result['error'])) {
      return $eidolon_distance_result;
    }

    if ($encounter_for_actor && !$is_forced && !$native_planned) {
      // Defeated combatants still physically occupy their hex.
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
          && strtolower(trim((string) ($candidate_participant['position_h3'] ?? ''))) === $target_h3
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

    $destination_placement = $this->resolveDestinationPlacement(
      (int) $campaign_id,
      $target_h3,
      is_array($destination) ? $destination : NULL
    );
    $transaction = \Drupal::database()->startTransaction();
    try {
      $participant_id = (int) ($actor_participant['id'] ?? 0);
      if ($participant_id > 0) {
        $participant_fields = ['position_h3' => $target_h3];
        if ($destination_placement['world_id'] !== '' && $destination_placement['level_id'] !== NULL) {
          $participant_fields['position_world_id'] = $destination_placement['world_id'];
          $participant_fields['position_level_id'] = $destination_placement['level_id'];
        }
        $updated = $this->encounterStore->updateParticipant($participant_id, $participant_fields);
        if (!$updated) {
          throw new \RuntimeException(sprintf('Combat participant %d position update failed.', $participant_id));
        }
      }
      $native_h3 = $this->syncCampaignCharacterPlacement(
        $campaign_id ?? 0,
        $actor_id,
        $target_h3,
        is_array($destination) ? $destination : NULL
      );
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    unset($transaction);

    if (isset($cost_info)) {
      $game_state['turn']['movement_spent'] = $cost_info['cost'];
      $game_state['turn']['diagonal_count'] = $cost_info['new_diagonal_count'];
    }

    $snare_trigger = NULL;
    $location_id_stride = $native_planned && trim((string) ($destination['room_id'] ?? '')) !== ''
      ? (string) $destination['room_id']
      : ($game_state['active_room_id'] ?? ($dungeon_data['current_room_id'] ?? NULL));
    if ($location_id_stride !== NULL && !$is_forced) {
      $snare_trigger = $this->magicItemService->checkSnareAtHex($actor_id, $location_id_stride, $to_hex, $game_state);
    }
    if ($this->combatEffectModifier !== NULL
      && is_array($participant = $this->findEncounterParticipantByEntityId(
        $this->encounterStore->loadEncounter($encounter_id) ?: [],
        $actor_id
      ))) {
      $this->applySaveAreaAuraOnEntry(
        $encounter_id,
        $actor_id,
        $participant
      );
    }

    $resolved_from_hex = is_array($from_hex)
      ? ['q' => (int) ($from_hex['q'] ?? 0), 'r' => (int) ($from_hex['r'] ?? 0)]
      : ['q' => (int) ($to_hex['q'] ?? 0), 'r' => (int) ($to_hex['r'] ?? 0)];
    $resolved_to_hex = ['q' => (int) ($to_hex['q'] ?? 0), 'r' => (int) ($to_hex['r'] ?? 0)];
    if ($entity) {
      $entity['placement']['hex'] = $resolved_to_hex;
      if ($native_planned && trim((string) ($destination['room_id'] ?? '')) !== '') {
        $entity['placement']['room_id'] = (string) $destination['room_id'];
      }
      if ($native_h3 !== NULL) {
        $entity['placement']['hex']['h3_index_res14'] = $native_h3;
        $entity['placement']['h3_index_res14'] = $native_h3;
        if (array_key_exists('h3_index', $entity['placement'])) {
          $entity['placement']['h3_index'] = $native_h3;
        }
      }
    }
    if (is_array($game_state['initiative_order'] ?? NULL)) {
      foreach ($game_state['initiative_order'] as &$participant) {
        if (!is_array($participant) || (string) ($participant['entity_id'] ?? '') !== $actor_id) {
          continue;
        }
        $participant['position_h3'] = $target_h3;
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

    $mutations = [
      ['entity' => $actor_id, 'field' => 'placement.hex', 'from' => $resolved_from_hex, 'to' => $resolved_to_hex],
    ];
    if ($native_h3 !== NULL) {
      $mutations[] = ['entity' => $actor_id, 'field' => 'placement.h3_index_res14', 'to' => $native_h3];
    }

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
      'placement' => $destination_placement,
      'mutations' => $mutations,
    ];
  }

  /**
   * Enforce the Summoner/Eidolon 100-foot separation rule and Unfetter expiry.
   *
   * @return array<string, mixed>
   */
  private function resolveEidolonMovementDistance(
    string $actor_id,
    ?array $actor_participant,
    ?array $actor_entity,
    ?array $encounter,
    array $destination_hex,
    int $round,
    ?int $campaign_id
  ): array {
    if ($campaign_id === NULL || $campaign_id <= 0
      || !is_array($actor_participant)
      || !is_array($actor_entity)
      || !is_array($encounter)) {
      return [];
    }
    $participant_ref = json_decode(
      (string) ($actor_participant['entity_ref'] ?? '{}'),
      TRUE
    );
    $participant_ref = is_array($participant_ref)
      ? $participant_ref
      : [];
    $role = strtolower((string) (
      $actor_entity['role']
      ?? $actor_entity['state']['metadata']['role']
      ?? $participant_ref['role']
      ?? ''
    ));
    $owner_id = (int) (
      $actor_entity['metadata']['owner_character_id']
      ?? $actor_entity['state']['metadata']['owner_character_id']
      ?? $participant_ref['metadata']['owner_character_id']
      ?? $participant_ref['state']['metadata']['owner_character_id']
      ?? (str_starts_with($actor_id, 'eidolon-')
        ? substr($actor_id, strlen('eidolon-'))
        : 0)
    );
    if ($role !== 'eidolon' && $owner_id <= 0) {
      return [];
    }
    if ($owner_id <= 0) {
      throw new \RuntimeException(
        'Eidolon movement requires canonical owner identity.'
      );
    }
    $owner_participant = NULL;
    $owner_instance_id = NULL;
    foreach ((array) ($encounter['participants'] ?? []) as $participant) {
      if (!is_array($participant)) {
        continue;
      }
      $entity_ref = json_decode(
        (string) ($participant['entity_ref'] ?? '{}'),
        TRUE
      );
      $entity_ref = is_array($entity_ref) ? $entity_ref : [];
      $identity = $this->canonicalProjectionService
        ->resolveCanonicalCharacterIdentityFromParticipantEntityRef(
          $entity_ref,
          (string) ($participant['entity_id'] ?? '')
        );
      if ((int) ($identity['character_id'] ?? 0) === $owner_id) {
        $owner_participant = $participant;
        $owner_instance_id = is_string(
          $identity['instance_id'] ?? NULL
        ) ? $identity['instance_id'] : NULL;
        break;
      }
    }
    if (!is_array($owner_participant)
      || !$this->movementResolver instanceof MovementResolverService) {
      throw new \RuntimeException(
        'Eidolon movement requires a present canonical Summoner.'
      );
    }
    $owner_hex = $this->resolveParticipantHex($owner_participant);
    if (!is_array($owner_hex)) {
      throw new \RuntimeException(
        'Eidolon movement requires a canonical Summoner placement.'
      );
    }
    $distance_ft = $this->movementResolver->distanceFeet(
      $owner_hex,
      $destination_hex
    );
    $state = $this->characterStateService->getState(
      (string) $owner_id,
      $campaign_id,
      $owner_instance_id
    );
    $runtime = new SummonerRuntimeService();
    $resolution = $runtime->resolveEidolonDistance(
      $state,
      $round,
      $distance_ft
    );
    if (!empty($resolution['expired'])
      || !empty($resolution['unmanifested'])) {
      $this->characterStateService->setState(
        (string) $owner_id,
        $resolution['state'],
        NULL,
        $campaign_id,
        $owner_instance_id
      );
    }
    if (empty($resolution['allowed'])) {
      return [
        'error' => !empty($resolution['unmanifested'])
          ? 'The Unfetter Eidolon duration ended beyond 100 feet; the eidolon unmanifested.'
          : 'The eidolon cannot move more than 100 feet from its Summoner.',
        'mutations' => [],
        'eidolon_unmanifested' => (bool) (
          $resolution['unmanifested'] ?? FALSE
        ),
      ];
    }
    return [];
  }

  /**
   * Resolve destination H3 placement metadata for cross-layer combat movement.
   *
   * @return array{h3_index_res14:string,dungeon_id:string,room_id:string,world_id:string,level_id:?int}
   */
  protected function resolveDestinationPlacement(
    int $campaign_id,
    string $target_h3,
    ?array $destination = NULL
  ): array {
    $h3 = strtolower(trim($target_h3));
    $world_id = trim((string) ($destination['world_id'] ?? ''));
    $level_raw = $destination['level_id'] ?? NULL;
    $level_id = is_numeric($level_raw) ? (int) $level_raw : NULL;
    $dungeon_id = trim((string) ($destination['dungeon_id'] ?? ''));
    $database = \Drupal::database();
    if ($campaign_id > 0 && ($world_id === '' || $level_id === NULL || $dungeon_id === '')) {
      if ($dungeon_id === '' && $h3 !== '') {
        $dungeon_ids = $database->select('dc_campaign_maps', 'm')
          ->fields('m', ['dungeon_id'])
          ->condition('campaign_id', $campaign_id)
          ->execute()
          ->fetchCol();
        $dungeon_ids = array_values(array_unique(array_filter(array_map(
          static fn ($value): string => trim((string) $value),
          $dungeon_ids
        ))));
        if ($dungeon_ids !== []) {
          try {
            $native = (new NativeRoomPositionResolver($database))
              ->findH3($campaign_id, $h3, $dungeon_ids);
            if (is_array($native)) {
              $dungeon_id = trim((string) ($native['dungeon_id'] ?? ''));
            }
          }
          catch (\RuntimeException $e) {
            $dungeon_id = '';
          }
        }
      }
      if ($dungeon_id !== '') {
        $map = $database->select('dc_campaign_maps', 'm')
          ->fields('m', ['world_id', 'level_id'])
          ->condition('campaign_id', $campaign_id)
          ->condition('dungeon_id', $dungeon_id)
          ->range(0, 1)
          ->execute()->fetchAssoc();
        if (is_array($map)) {
          if ($world_id === '') {
            $world_id = trim((string) ($map['world_id'] ?? ''));
          }
          if ($level_id === NULL) {
            $level_id = (int) $map['level_id'];
          }
        }
      }
    }
    return [
      'h3_index_res14' => $h3,
      'dungeon_id' => $dungeon_id,
      'room_id' => trim((string) ($destination['room_id'] ?? '')),
      'world_id' => $world_id,
      'level_id' => $level_id,
    ];
  }

  /**
   * Keep dc_campaign_characters placement hot columns aligned with live runtime movement.
   */
  protected function syncCampaignCharacterPlacement(
    int $campaign_id,
    string $actor_id,
    string $h3,
    ?array $destination = NULL
  ): ?string {
    if ($campaign_id <= 0 || $actor_id === '') {
      return NULL;
    }
    $h3 = strtolower(trim($h3));
    if ($h3 === '') {
      throw new \InvalidArgumentException('Campaign actor placement requires H3.');
    }

    $database = \Drupal::database();
    if (!$database->schema()->tableExists('dc_campaign_characters')) {
      return NULL;
    }

    $fields = ['id', 'instance_id', 'state_data', 'position_world_id', 'position_level_id'];
    if ($this->forestCaveDistrictQueue !== NULL) {
      $fields[] = 'type';
    }
    $rows = $database->select('dc_campaign_characters', 'cc')
      ->fields('cc', $fields)
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $actor_id)
      ->range(0, 2)
      ->forUpdate()
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      return NULL;
    }
    if (count($rows) !== 1 || $rows[0]['instance_id'] !== $actor_id) {
      throw new \RuntimeException(sprintf('Campaign %d actor %s is ambiguous.', $campaign_id, $actor_id));
    }
    $existing_state = $rows[0];

    $state_data = json_decode((string) ($existing_state['state_data'] ?? ''), TRUE);
    if (!is_array($state_data)) {
      $state_data = [];
    }
    $resolver = new NativeRoomPositionResolver($database);
    $world_id = trim((string) ($destination['world_id'] ?? ''));
    $level_id = isset($destination['level_id']) && $destination['level_id'] !== NULL && $destination['level_id'] !== ''
      ? (int) $destination['level_id']
      : NULL;
    $native = NULL;
    if ($world_id === '' || $level_id === NULL) {
      $destination_dungeon_id = trim((string) ($destination['dungeon_id'] ?? ''));
      if ($destination_dungeon_id !== '') {
        $map = $database->select('dc_campaign_maps', 'm')
          ->fields('m', ['world_id', 'level_id'])
          ->condition('campaign_id', $campaign_id)
          ->condition('dungeon_id', $destination_dungeon_id)
          ->range(0, 1)
          ->execute()->fetchAssoc();
        if (!is_array($map) || trim((string) ($map['world_id'] ?? '')) === '') {
          throw new \RuntimeException(sprintf('Campaign %d H3 %s has no world/level.', $campaign_id, $h3));
        }
        $world_id = (string) $map['world_id'];
        $level_id = (int) $map['level_id'];
      }
      else {
        $native = $resolver->findTuple(
          $campaign_id,
          (string) ($existing_state['position_world_id'] ?? ''),
          (int) ($existing_state['position_level_id'] ?? 0),
          $h3,
        );
        if (!is_array($native)) {
          $dungeon_ids = $database->select('dc_campaign_maps', 'm')
            ->fields('m', ['dungeon_id'])
            ->condition('campaign_id', $campaign_id)
            ->execute()
            ->fetchCol();
          $dungeon_ids = array_values(array_unique(array_filter(array_map(
            static fn ($value): string => trim((string) $value),
            $dungeon_ids
          ))));
          if ($dungeon_ids !== []) {
            try {
              $native = $resolver->findH3($campaign_id, $h3, $dungeon_ids);
            }
            catch (\RuntimeException $e) {
              throw new \RuntimeException(
                sprintf('Campaign %d H3 %s is ambiguous across campaign layers.', $campaign_id, $h3),
                0,
                $e
              );
            }
          }
        }
        if (!is_array($native)) {
          throw new \RuntimeException(sprintf('Campaign %d H3 %s is not available.', $campaign_id, $h3));
        }
        $map = $database->select('dc_campaign_maps', 'm')
          ->fields('m', ['world_id', 'level_id'])
          ->condition('campaign_id', $campaign_id)
          ->condition('dungeon_id', (string) $native['dungeon_id'])
          ->range(0, 1)
          ->execute()->fetchAssoc();
        if (!is_array($map) || trim((string) ($map['world_id'] ?? '')) === '') {
          throw new \RuntimeException(sprintf('Campaign %d H3 %s has no world/level.', $campaign_id, $h3));
        }
        $world_id = (string) $map['world_id'];
        $level_id = (int) $map['level_id'];
      }
    }
    if ($world_id === '' || $level_id === NULL) {
      throw new \RuntimeException(sprintf('Campaign %d H3 %s has no world/level.', $campaign_id, $h3));
    }

    unset($state_data['position'], $state_data['placement']);
    $state_data['placement'] = [
      'h3_index_res14' => $h3,
      'world_id' => $world_id,
      'level_id' => $level_id,
    ];

    $update_fields = [
      'position_h3' => $h3,
      'position_world_id' => $world_id,
      'position_level_id' => $level_id,
      'state_data' => json_encode($state_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      'updated' => time(),
    ];

    $database->update('dc_campaign_characters')
      ->fields($update_fields)
      ->condition('campaign_id', $campaign_id)
      ->condition('id', (int) $existing_state['id'])
      ->execute();
    if ($this->forestCaveDistrictQueue !== NULL
      && strtolower(trim((string) ($existing_state['type'] ?? ''))) === 'pc') {
      $this->forestCaveDistrictQueue->confirmedPlayerMovement($campaign_id, $world_id, $level_id, [$h3]);
    }
    return $h3;
  }

  /**
   * Load the authoritative actor position required by native hex movement.
   *
   * @return array<string, mixed>
   */
  protected function loadAuthoritativeActorPosition(
    int $campaign_id,
    string $actor_id,
    string $from_h3,
    NativeRoomPositionResolver $resolver
  ): array {
    $row = \Drupal::database()->select('dc_campaign_characters', 'cc')
      ->fields('cc', ['id', 'instance_id', 'position_h3', 'position_world_id', 'position_level_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('instance_id', $actor_id)
      ->range(0, 2)
      ->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (count($row) !== 1) {
      throw new \RuntimeException(sprintf('Campaign %d actor %s has no unique placement.', $campaign_id, $actor_id));
    }
    $authoritative_h3 = strtolower(trim((string) ($row[0]['position_h3'] ?? '')));
    $authoritative_h3 = $authoritative_h3 !== '' ? $authoritative_h3 : strtolower(trim($from_h3));
    if ($authoritative_h3 === '') {
      throw new \RuntimeException('The actor has no canonical H3 placement.');
    }
    $native = $resolver->findTuple(
      $campaign_id,
      (string) ($row[0]['position_world_id'] ?? ''),
      (int) ($row[0]['position_level_id'] ?? 0),
      $authoritative_h3
    );
    if (!is_array($native)) {
      throw new \RuntimeException('The actor has no valid hex position.');
    }
    return [
      'id' => (int) $row[0]['id'],
      'instance_id' => $actor_id,
      'h3_index' => strtolower((string) $native['h3_index']),
      'dungeon_id' => (string) $native['dungeon_id'],
      'room_id' => (string) ($native['room_id'] ?? ''),
      'q' => (int) ($native['q'] ?? 0),
      'r' => (int) ($native['r'] ?? 0),
      'world_id' => (string) ($row[0]['position_world_id'] ?? ''),
      'level_id' => (int) ($row[0]['position_level_id'] ?? 0),
      'level_q' => (int) ($native['level_q'] ?? $native['q'] ?? 0),
      'level_r' => (int) ($native['level_r'] ?? $native['r'] ?? 0),
    ];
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

    if ($interaction_type === 'clear_spell_terrain') {
      if ($this->effectApplication === NULL) {
        throw new \RuntimeException(
          'Clearing spell terrain requires the canonical effect application service.'
        );
      }
      $definition_id = trim((string) (
        $params['definition_id'] ?? ''
      ));
      $hex_id = trim((string) $target_id);
      if ($definition_id === '' || $hex_id === '') {
        throw new \InvalidArgumentException(
          'Clearing spell terrain requires a definition and target hex.'
        );
      }
      $application = $this->effectApplication->apply([
        'contract_version' => 'effect-batch-v1',
        'action_id' => 'interact:clear_spell_terrain',
        'source' => [
          'scope' => 'participant',
          'id' => $actor_id,
          'entity_ref' => $actor_id,
        ],
        'targets' => [[
          'target' => [
            'scope' => 'hex',
            'id' => $hex_id,
          ],
          'mutations' => [[
            'kind' => 'effect_instance_remove',
            'definition_id' => $definition_id,
          ]],
        ]],
      ], [
        'encounter_id' => $encounter_id,
        'campaign_id' => $campaign_id,
        'action_id' => 'interact:clear_spell_terrain',
        'source' => [
          'scope' => 'participant',
          'id' => $actor_id,
          'entity_ref' => $actor_id,
        ],
      ]);
      $expired = FALSE;
      foreach ((array) ($application['target_results'] ?? []) as $result) {
        foreach ((array) ($result['mutations'] ?? []) as $mutation) {
          $expired = $expired || !empty($mutation['expired']);
        }
      }
      return [
        'interacted' => $expired,
        'error' => $expired ? NULL : 'No matching spell terrain is active on that hex.',
        'interaction_type' => $interaction_type,
        'target' => $hex_id,
        'mutations' => [],
        'application' => $application,
      ];
    }

    if ($interaction_type === 'open_passage') {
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
    callable $normalize_spell_resource_error_message,
    ?callable $resolve_strike_weapon = NULL
  ): array {
    try {
      $this->strikeWeaponResolver = $resolve_strike_weapon;
      $result = $this->processCanonicalCastSpell(
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $prepared_spell_list_contains_spell,
        $apply_canonical_state_after_spell_consume,
        $sync_canonical_spellcasting_projection,
        $normalize_spell_resource_error_message
      );
      if (!empty($result['gm_fallback'])) {
        return $result;
      }
      if (!empty($result['fallback_to_gm']) || (
        !empty($result['error'])
        && $this->isGmFallbackSpellError((string) $result['error'])
      )) {
        return $this->adjudicateSpellFallback(
          $encounter_id,
          $actor_id,
          $target_id,
          $params,
          $game_state,
          $dungeon_data,
          $campaign_id,
          (string) ($result['error'] ?? 'Canonical spell execution failed.'),
          NULL
        );
      }
      return $result;
    }
    catch (\Throwable $exception) {
      return $this->adjudicateSpellFallback(
        $encounter_id,
        $actor_id,
        $target_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        $exception->getMessage(),
        $exception
      );
    }
  }

  protected function processCanonicalCastSpell(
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
    if ($target_id !== NULL
      && !empty($params['is_negative_effect_spell'])) {
      if ($this->combatEffectModifier !== NULL) {
        if ($this->combatEffectModifier->blocksHostileAction(
          $actor_id,
          $target_id
        )) {
          return [
            'cast' => FALSE,
            'error' => 'This target is protected by an active effect.',
            'mutations' => [],
          ];
        }
        $this->combatEffectModifier->expireTargetEffectsForTrigger(
          'participant',
          $target_id,
          'hostile_action'
        );
      }
    }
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
    $targeting_mode = $this->actionTargetingService->resolveTargetingMode('cast_spell', $params);
    if ($targeting_mode === 'area_origin') {
      $target_refs = [];
    }
    $target_id = $target_refs[0] ?? NULL;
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
      return [
        'cast' => FALSE,
        'fallback_to_gm' => TRUE,
        'error' => "Spell '{$spell_name}' is not present in the canonical spell registry.",
        'mutations' => [],
        'narration' => NULL,
      ];
    }
    $spell_contract = $this->materializeSpellCastVariant(
      $spell_contract,
      (int) ($params['action_cost'] ?? 0)
    );
    $spell_contract = $this->materializeSpellAreaForRank(
      $spell_contract,
      max(1, $cast_at_level),
      max(1, (int) ($params['action_cost'] ?? 1))
    );
    $spell_contract = $this->materializeSpellTargetForRank(
      $spell_contract,
      max(1, $cast_at_level)
    );
    if ($this->rulesDataValidator === NULL) {
      return [
        'cast' => FALSE,
        'fallback_to_gm' => TRUE,
        'error' => 'Canonical spell contract validator is unavailable.',
        'mutations' => [],
        'narration' => NULL,
      ];
    }
    $contract_validation = $this->rulesDataValidator->validateSpellDefinition(
      $spell_contract,
      ValidationProfileResolverService::PROFILE_INTERMEDIARY_INGEST
    );
    if (empty($contract_validation['valid'])) {
      return [
        'cast' => FALSE,
        'fallback_to_gm' => TRUE,
        'error' => sprintf(
          "Spell '%s' has an invalid canonical execution contract: %s",
          (string) ($spell_contract['id'] ?? $spell_name),
          implode('; ', (array) ($contract_validation['errors'] ?? []))
        ),
        'mutations' => [],
        'narration' => NULL,
      ];
    }
    if ($this->spellCatalog->requiresGmAdjudication($spell_contract)) {
      return [
        'cast' => FALSE,
        'fallback_to_gm' => TRUE,
        'error' => sprintf(
          "Spell '%s' has no canonical execution consumer.",
          (string) ($spell_contract['id'] ?? $spell_name)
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
    $focus_consumed_by_class_runtime = FALSE;
    $weapon_strike_result = NULL;
    if ($is_focus_spell && is_array($canonical_state)) {
      $focus_rank = $this->spellCatalog->computeFocusSpellEffectiveRank(
        max(1, (int) (
          $canonical_state['basicInfo']['level']
          ?? $canonical_state['level']
          ?? 1
        ))
      );
      $spell_level = $focus_rank;
      $cast_at_level = $focus_rank;
      $params['cast_at_level'] = $focus_rank;
    }
    if (str_replace(
      '_',
      '-',
      strtolower($spell_id)
    ) === 'wild-morph') {
      $runtime_context = is_array(
        $params['spell_runtime_context'] ?? NULL
      ) ? $params['spell_runtime_context'] : [];
      $choices = array_map(
        'strtolower',
        array_map('strval', (array) (
          $runtime_context['wild_morph_choices']
          ?? $params['wild_morph_choices']
          ?? []
        ))
      );
      $runtime_context['wild_morph_choices'] = $choices;
      $forms = array_map(
        'strtolower',
        array_map('strval', (array) (
          $canonical_state['druid_state']['wild_shape']['forms']
          ?? []
        ))
      );
      $eligible = ['untamed-form'];
      foreach ([
        'insect-shape' => 'insect',
        'elemental-shape' => 'elemental',
        'plant-shape' => 'plant',
        'soaring-shape' => 'aerial',
      ] as $choice => $form) {
        if (in_array($form, $forms, TRUE)) {
          $eligible[] = $choice;
        }
      }
      $runtime_context['eligible_morph_options'] = $eligible;
      $params['spell_runtime_context'] = $runtime_context;
      if (in_array('soaring-shape', $choices, TRUE)) {
        $params['action_cost'] = 2;
      }
    }
    if (strtolower(trim((string) (
      $spell_contract['range'] ?? ''
    ))) === 'touch'
      && $this->combatEffectModifier !== NULL) {
      $reach_policy = $this->combatEffectModifier->resolveReachPolicy(
        (string) $actor_id
      );
      if ($reach_policy['touch_spell_reach_ft'] > 0) {
        $extended = !empty(
          $params['extend_tentacular_reach']
            ?? $params['extend_touch_reach']
            ?? FALSE
        );
        $touch_reach = $this->combatEffectModifier
          ->resolveTouchSpellReach((string) $actor_id, $extended);
        $params['range_ft'] = $touch_reach['reach_ft'];
        $spell_contract['range_ft'] = $params['range_ft'];
        if ($extended) {
          $params['action_cost'] = max(
            1,
            (int) ($params['action_cost'] ?? 1)
          ) + (int) $touch_reach['additional_action_cost'];
          if (array_key_exists(
            'actions_remaining',
            (array) ($game_state['turn'] ?? [])
          ) && (int) (
            $game_state['turn']['actions_remaining']
          ) < (int) $params['action_cost']) {
            return [
              'cast' => FALSE,
              'error' => 'Extending tentacular reach requires one additional action.',
              'mutations' => [],
              'narration' => NULL,
            ];
          }
        }
      }
    }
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
        $focus_consumed_by_class_runtime =
          $is_focus_spell && empty($params['is_hex_cantrip']);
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
      $area_center_actor = $ptcp_cs;
      if (strtolower((string) (
        $spell_contract['area_center'] ?? ''
      )) === 'target'
        && $target_id !== NULL) {
        $target_center = $this->findEncounterParticipantByEntityId(
          $enc_cs ?: [],
          $target_id
        );
        if (!is_array($target_center)) {
          throw new \RuntimeException(
            "Spell '{$spell_id}' area target is unavailable."
          );
        }
        $area_center_actor = $target_center;
      }
      $this->requireAreaTerrain(
        $area_template,
        $dungeon_data,
        (string) $spell_id
      );
      $target_refs = $this->resolveAreaTargetRefs(
        $enc_cs ?: [],
        $area_center_actor,
        $target_refs,
        $area_template,
        !empty(
          $spell_contract['target_selection_policy']['allow_empty']
        )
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
        $area_center_actor,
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
    if (!empty($spell_contract['requires_weapon_strike'])) {
      if ($target_id === NULL) {
        return [
          'cast' => FALSE,
          'error' => 'This spell requires a primary weapon Strike target.',
          'mutations' => [],
          'narration' => NULL,
        ];
      }
      if (!in_array((string) $target_id, array_map(
        'strval',
        $target_refs
      ), TRUE)) {
        return [
          'cast' => FALSE,
          'error' =>
            'The primary weapon Strike target must be inside the spell cone.',
          'mutations' => [],
          'narration' => NULL,
        ];
      }
      if ($this->strikeWeaponResolver === NULL) {
        throw new \RuntimeException(
          'Weapon Strike spells require the canonical strike resolver.'
        );
      }
      $weapon = ($this->strikeWeaponResolver)(
        $actor_id,
        $params,
        $dungeon_data,
        $campaign_id > 0 ? $campaign_id : NULL
      );
      if (!empty($weapon['error'])) {
        return [
          'cast' => FALSE,
          'error' => (string) $weapon['error'],
          'mutations' => [],
          'narration' => NULL,
        ];
      }
      if (strtolower((string) ($weapon['type'] ?? 'melee'))
          !== 'melee'
        || (
          (int) ($weapon['hands'] ?? 0) < 2
          && empty($params['wielding_two_handed'])
        )) {
        return [
          'cast' => FALSE,
          'error' =>
            'This spell requires a melee weapon wielded in two hands.',
          'mutations' => [],
          'narration' => NULL,
        ];
      }
      $strike_params = $params + [
        'included_in_spell_cast' => TRUE,
        'skip_post_reaction_window' => TRUE,
      ];
      $strike_params['included_in_spell_cast'] = TRUE;
      $strike_params['skip_post_reaction_window'] = TRUE;
      unset(
        $strike_params['targets'],
        $strike_params['target_ids'],
        $strike_params['min_targets'],
        $strike_params['max_targets']
      );
      $weapon_strike_result = $this->processStrike(
        $encounter_id,
        $actor_id,
        (string) $target_id,
        $strike_params,
        $game_state,
        $dungeon_data,
        $campaign_id,
        static fn(
          string $aid,
          array $action_params,
          array $dungeon,
          ?int $cid
        ): array => $weapon
      );
      if (empty($weapon_strike_result['strike'])
        || !empty($weapon_strike_result['error'])) {
        return [
          'cast' => FALSE,
          'error' => (string) (
            $weapon_strike_result['error']
            ?? 'The weapon Strike could not be completed.'
          ),
          'mutations' => [],
          'narration' => NULL,
        ];
      }
    }
    if (!empty($spell_contract['slay_target_before_area'])
      && $target_id !== NULL) {
      $target_refs = array_values(array_filter(
        $target_refs,
        static fn(mixed $ref): bool =>
          (string) $ref !== (string) $target_id
      ));
      $params['selected_targets'] = $target_refs;
      $params['selected_target_set'] = array_values(array_filter(
        (array) ($params['selected_target_set'] ?? []),
        static fn(mixed $entry): bool =>
          !is_array($entry)
          || (string) (
            $entry['id'] ?? $entry['entity_ref'] ?? ''
          ) !== (string) $target_id
      ));
    }
    [$target_refs, $params['selected_target_set']] =
      $this->filterObservedOfferTargets(
        $spell_contract,
        $enc_cs ?: [],
        $ptcp_cs ?: [],
        $target_refs,
        (array) ($params['selected_target_set'] ?? []),
        $params,
        $game_state
      );
    $params['selected_targets'] = $target_refs;
    $role_targets = $this->resolveSpellRoleTargets(
      $spell_contract,
      $enc_cs ?: [],
      $ptcp_cs ?: [],
      (array) ($params['targets'] ?? [])
    );
    if (is_string($role_targets)) {
      return [
        'cast' => FALSE,
        'error' => $role_targets,
        'mutations' => [],
        'narration' => NULL,
      ];
    }
    if ($role_targets !== []) {
      $params['selected_target_set'] = $role_targets;
      $target_refs = array_column($role_targets, 'id');
    }
    $params['selected_target_set'] = array_values(array_unique(
      array_map(
        'serialize',
        array_merge(
          (array) ($params['selected_target_set'] ?? []),
          $this->normalizeNonParticipantSpellTargets(
            (array) ($params['targets'] ?? []),
            $spell_contract
          )
        )
      ),
      SORT_STRING
    ));
    $params['selected_target_set'] = array_map(
      'unserialize',
      $params['selected_target_set']
    );
    $target_participant = NULL;
    if ($target_id !== NULL) {
      $target_participant = $this->findEncounterParticipantByEntityId($enc_cs ?: [], $target_id);
      if (!$target_participant && $params['selected_target_set'] === []) {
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
      $target_sacrifice_result = [];
      if (!empty($spell_contract['slay_target_before_area'])
        && $target_id !== NULL) {
        if ($this->spellEffectResolver === NULL) {
          throw new \RuntimeException(
            'Final sacrifice target validation requires spell resolver.'
          );
        }
        $this->spellEffectResolver->assertPrimaryTargetPreconditions(
          $encounter_id,
          $actor_id,
          $target_id,
          $spell_contract
        );
        if (!is_array($target_participant)) {
          throw new \RuntimeException(
            'Final sacrifice target participant is unavailable.'
          );
        }
        $this->encounterStore->updateParticipant(
          (int) $target_participant['id'],
          [
            'hp' => 0,
            'status' => 'dead',
            'is_defeated' => 1,
          ]
        );
        $target_sacrifice_result = [
          'entity_id' => $target_id,
          'status' => 'dead',
          'slain' => TRUE,
        ];
        $target_entity = json_decode(
          (string) ($target_participant['entity_ref'] ?? '{}'),
          TRUE
        );
        $traits = array_map(
          'strtolower',
          array_map('strval', (array) (
            is_array($target_entity)
              ? ($target_entity['traits'] ?? [])
              : []
          ))
        );
        if (array_intersect($traits, ['cold', 'water']) !== []) {
          $gm_runtime_context['damage_type'] = 'cold';
        }
      }
    }
    $origin_hex = $this->resolveParticipantHex($ptcp_cs ?: []);
    $selected_hex = $this->normalizeSelectedHex(
      $params['target_hex'] ?? NULL
    );
    $defer_rank_range = $is_cantrip
      && is_array($spell_contract['range_ft_rank_overrides'] ?? NULL)
      && $spell_contract['range_ft_rank_overrides'] !== [];
    if ($selected_hex !== NULL && !$defer_rank_range) {
      $range_check = $this->actionTargetingService->validateRangeConstraint(
        $origin_hex,
        $selected_hex,
        $params
      );
      if (empty($range_check['valid'])) {
        return [
          'cast' => FALSE,
          'error' => (string) (
            $range_check['error'] ?? 'Selected hex is out of range.'
          ),
          'mutations' => [],
          'narration' => NULL,
        ];
      }
    }
    if ($this->spellUsesGmAdjudication($spell_contract)
      && $selected_hex === NULL
      && strtolower((string) (
        $spell_contract['area'] ?? ''
      )) === ''
      && !array_filter(
        (array) ($params['selected_target_set'] ?? []),
        static fn(mixed $target): bool =>
          is_array($target)
          && in_array(
            strtolower((string) ($target['scope'] ?? '')),
            ['item', 'object'],
            TRUE
          )
      )) {
      return [
        'cast' => FALSE,
        'error' => 'This spell requires a selected map hex.',
        'mutations' => [],
        'narration' => NULL,
      ];
    }
    if (count($target_refs) > 1 && $params['selected_target_set'] === []) {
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
    $spell_cast_sequence = (int) (
      $game_state['spell_cast_sequence'][$actor_id] ?? 0
    ) + 1;
    $game_state['spell_cast_sequence'][$actor_id] = $spell_cast_sequence;
    $gm_runtime_context = [
      'actor_id' => $actor_id,
      'spell_cast_key' => implode(':', [
        'spell-cast',
        $actor_id,
        (int) $encounter_id,
        $spell_id,
        $spell_cast_sequence,
      ]),
      'actor_name' => (string) (
        $edata_cs['name']
        ?? $edata_cs['basicInfo']['name']
        ?? $actor_id
      ),
      'character_id' => (int) $canonical_character_id,
      'target_hex' => $selected_hex,
      'destination_hex' => $selected_hex,
      'destination_room_id' => (string) (
        $dungeon_data['active_room_id']
        ?? $dungeon_data['current_room_id']
        ?? ''
      ),
      'room_id' => (string) (
        $dungeon_data['active_room_id']
        ?? $dungeon_data['current_room_id']
        ?? ''
      ),
    ];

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

    $pending_metamagic_result = NULL;
    $next_cast_metamagic = is_array(
      $spell_contract['metamagic']['next_cast'] ?? NULL
    ) ? $spell_contract['metamagic']['next_cast'] : [];
    if ($next_cast_metamagic !== []) {
      if (!$has_canonical_sheet || !is_array($canonical_state)) {
        throw new \RuntimeException(
          "'{$spell_name}' requires canonical character state."
        );
      }
      return $this->deferNextCastMetamagic(
        $actor_id,
        $spell_contract,
        $next_cast_metamagic,
        $canonical_state,
        $game_state
      );
    }

    $metamagic_applied = NULL;
    if (!empty($game_state['turn']['metamagic_pending'][$actor_id])) {
      $metamagic_applied = (string) $game_state['turn']['metamagic_pending'][$actor_id];
      unset($game_state['turn']['metamagic_pending'][$actor_id]);
    }
    $applied_metamagic_contract = $metamagic_applied !== NULL
      ? $this->spellCatalog->getSpell($metamagic_applied)
      : NULL;
    $applied_metamagic = is_array(
      $applied_metamagic_contract['metamagic']['next_cast'] ?? NULL
    ) ? $applied_metamagic_contract['metamagic']['next_cast'] : [];
    if ($applied_metamagic !== []
      && $this->matchesNextCastMetamagicRequirements(
        $applied_metamagic,
        $spell_contract,
        $is_cantrip
      )) {
      $check = is_array($applied_metamagic['check'] ?? NULL)
        ? $applied_metamagic['check']
        : [];
      $skill = strtolower(trim((string) ($check['skill'] ?? '')));
      if ($skill === '') {
        throw new \RuntimeException(
          "Metamagic '{$metamagic_applied}' requires a check skill."
        );
      }
      $skill_bonus = $this->resolveCanonicalSkillBonus(
        $skill,
        $edata_cs,
        is_array($canonical_state) ? $canonical_state : []
      );
      $dc_parameter = (string) ($check['dc_parameter'] ?? '');
      $check_dc = is_numeric(
        $dc_parameter !== '' ? ($params[$dc_parameter] ?? NULL) : NULL
      )
        ? (int) $params[$dc_parameter]
        : (new DcAdjustmentService())->levelDc(
          $this->resolveHighestMetamagicTargetLevel(
            $enc_cs ?: [],
            $target_refs,
            (array) ($params['selected_target_set'] ?? []),
            $actor_id,
            $params,
            (string) ($check['target_levels_parameter'] ?? ''),
            (string) ($metamagic_applied ?? 'metamagic')
          )
        );
      $roll_override_parameter = (string) (
        $check['roll_override_parameter'] ?? ''
      );
      $pending_metamagic_result = $this->resolveNextCastMetamagicCheck(
        $applied_metamagic,
        (string) $metamagic_applied,
        $skill,
        $check_dc,
        $skill_bonus,
        is_numeric(
          $roll_override_parameter !== ''
            ? ($params[$roll_override_parameter] ?? NULL)
            : NULL
        )
          ? (int) $params[$roll_override_parameter]
          : NULL
      );
      $spell_contract = $this->materializeMetamagicDuration(
        $spell_contract,
        (int) $pending_metamagic_result['duration_rounds']
      );
    }
    elseif ($applied_metamagic !== []) {
      $metamagic_applied = NULL;
    }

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
          $canonical_instance_id,
          (int) (
            $pending_metamagic_result['duration_rounds']
            ?? 1
          )
        );
        $canonical_state = $composition['state'];
        $focus_consumed_by_class_runtime = $is_focus_spell && !$is_cantrip;
        if (!is_array($pending_metamagic_result)
          || empty($pending_metamagic_result['spend_focus_point'])) {
          $sync_canonical_spellcasting_projection(
            $encounter_id,
            $actor_id,
            $campaign_id,
            $dungeon_data,
            $canonical_state
          );
        }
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

    if (is_array($pending_metamagic_result)
      && !empty($pending_metamagic_result['spend_focus_point'])) {
      try {
        $consume_result = $this->characterStateService->castSpell(
          $canonical_character_id,
          (string) $metamagic_applied,
          0,
          TRUE,
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id
        );
        $canonical_state = $this->characterStateService->getState(
          $canonical_character_id,
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id
        );
        $pending_metamagic_result['focus_points_remaining'] = max(
          0,
          (int) ($consume_result['remaining'] ?? 0)
        );
        $apply_canonical_state_after_spell_consume(
          $canonical_state,
          TRUE,
          0,
          (int) $pending_metamagic_result['focus_points_remaining']
        );
        $sync_canonical_spellcasting_projection(
          $encounter_id,
          $actor_id,
          $campaign_id,
          $dungeon_data,
          $canonical_state
        );
      }
      catch (\InvalidArgumentException $exception) {
        return [
          'cast' => FALSE,
          'error' => $normalize_spell_resource_error_message(
            $exception->getMessage(),
            TRUE,
            0
          ),
          'mutations' => [],
          'narration' => NULL,
        ];
      }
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
    $gm_runtime_context['spell_dc'] = $spell_dc;
    $gm_runtime_context['level'] = max(1, (int) (
      $canonical_state['basicInfo']['level']
      ?? $canonical_state['level']
      ?? $edata_cs['level']
      ?? 1
    ));
    $gm_runtime_context['spellcasting_proficiency_bonus'] =
      max(0, (int) (
        $params['proficiency_bonus']
        ?? $edata_cs['spell_proficiency_bonus']
        ?? 0
      ));
    $gm_runtime_context['actor_dealt_enemy_damage_this_turn'] =
      !empty(
        $game_state['turn']['actor_dealt_enemy_damage'][$actor_id]
      ) || !empty($game_state['turn']['last_strike_successful']);
    $attack_result = NULL;
    if ($requires_attack_roll) {
      if (is_array($params['spell_attack_result_override'] ?? NULL)) {
        $attack_result = $params['spell_attack_result_override'];
      }
      else {
        if ($this->combatEffectModifier !== NULL) {
          $spell_attack_mod += (int) (
            $this->combatEffectModifier->resolve(
              (string) $actor_id,
              'attack',
              [
                'against_entity_ref' => (string) ($target_id ?? ''),
                'traits' => (array) ($spell_contract['traits'] ?? []),
                'encounter_id' => $encounter_id,
              ]
            )['value'] ?? 0
          );
          $spell_attack_mod += (int) (
            $this->combatEffectModifier->resolve(
              (string) $actor_id,
              'spell_attack',
              [
                'against_entity_ref' => (string) ($target_id ?? ''),
                'traits' => (array) ($spell_contract['traits'] ?? []),
                'encounter_id' => $encounter_id,
              ]
            )['value'] ?? 0
          );
        }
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
      && empty($spell_contract['slay_target_before_area'])
      && empty($params['skip_spell_save_reaction_window'])
      && $target_participant !== NULL) {
      $save_window = $this->reactionWindow->detectAndOpen(
        $game_state,
        $encounter_id,
        (int) ($ptcp_cs['id'] ?? 0),
        [
          'type' => 'spell_save',
          'traits' => array_values(array_unique(array_merge(
            ['spell', 'save'],
            array_map(
              'strtolower',
              array_map('strval', (array) (
                $spell_contract['traits'] ?? []
              ))
            )
          ))),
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
    $area_overlay_results = [];
    if ($is_cantrip) {
      $this->activatePositiveSpellContactEffects(
        $actor_id,
        $spell_contract,
        (int) ($game_state['round'] ?? 0)
      );
      $effective_level = $this->canonicalProjectionService->resolveEffectiveCantripLevel($canonical_state, $edata_cs);
      $params['range_ft'] = $this->resolveSpellRangeForRank(
        $spell_contract,
        max(1, (int) $effective_level)
      );
      if ($defer_rank_range && $selected_hex !== NULL) {
        $range_check = $this->actionTargetingService
          ->validateRangeConstraint(
            $origin_hex,
            $selected_hex,
            $params
          );
        if (empty($range_check['valid'])) {
          return [
            'cast' => FALSE,
            'error' => (string) (
              $range_check['error']
              ?? 'Selected hex is out of range.'
            ),
            'mutations' => [],
            'narration' => NULL,
          ];
        }
      }
      $rank_target_policy = $this->resolveTargetSelectionPolicyForRank(
        $spell_contract,
        max(1, (int) $effective_level)
      );
      if (isset($rank_target_policy['minimum'])) {
        $params['min_targets'] = (int) $rank_target_policy['minimum'];
      }
      if (isset($rank_target_policy['maximum'])) {
        $params['max_targets'] = (int) $rank_target_policy['maximum'];
      }
      elseif (!empty($rank_target_policy['unlimited'])) {
        unset($params['max_targets']);
      }
      $rank_constraint = $this->actionTargetingService
        ->validateTargetSelectionConstraints(
          $target_refs,
          $params
        );
      if (empty($rank_constraint['valid'])) {
        return [
          'cast' => FALSE,
          'error' => (string) (
            $rank_constraint['error'] ?? 'Invalid spell target count.'
          ),
          'mutations' => [],
          'narration' => NULL,
        ];
      }
      $effect_resolution = [];
      if ((int) ($pending_metamagic_result['duration_rounds'] ?? 1) > 0
        && (($target_id !== NULL && trim($target_id) !== '')
        || $target_refs !== []
        || $this->spellEffectsApplyToSource($spell_contract))) {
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
          (array) ($params['selected_target_set'] ?? []),
          array_replace(
            (array) ($params['spell_runtime_context'] ?? []),
            $gm_runtime_context
          ) + [
            'campaign_id' => $campaign_id,
            'encounter_id' => $encounter_id,
            'dungeon_data' => $dungeon_data,
          ]
            + [
              'dungeon_data' => $dungeon_data,
              'campaign_id' => $campaign_id,
            ]
        );
        if (!empty($effect_resolution['error'])) {
          return [
            'cast' => FALSE,
            'fallback_to_gm' => TRUE,
            'error' => (string) $effect_resolution['error'],
            'mutations' => [],
            'narration' => NULL,
          ];
        }
        $this->registerTurnActionReplayContracts(
          $game_state,
          $spell_contract,
          $effect_resolution
        );
        $this->registerTemporaryHpExpirations(
          $game_state,
          $actor_id,
          $effect_resolution
        );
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
      $this->registerSustainedSpell(
        $game_state,
        $actor_id,
        $spell_contract,
        (int) max(1, $effective_level),
        $this->normalizeSustainedTargetSet(
          (array) ($params['selected_target_set'] ?? []),
          (array) $effect_target_refs
        ),
        array_replace(
          (array) ($params['spell_runtime_context'] ?? []),
          $gm_runtime_context
        )
      );
      return [
        'cast' => TRUE,
        'summary' => $this->buildSpellObjectMutationSummary(
          (string) $spell_name,
          $effect_resolution['mutations'] ?? []
        ),
        'target_id' => $spell_reflected ? $effect_target_refs[0] : $target_id,
        'spell_reflected' => $spell_reflected,
        'spell' => $spell_name,
        'is_cantrip' => TRUE,
        'metamagic_applied' => $metamagic_applied,
        'metamagic_result' => $pending_metamagic_result,
        'focus_points_remaining' => is_array($pending_metamagic_result)
          ? (int) (
            $pending_metamagic_result['focus_points_remaining']
            ?? $canonical_state['resources']['focusPoints']['current']
            ?? 0
          )
          : NULL,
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
        'narration' => $this->firstGmAdjudicationNarration(
          $effect_resolution
        ),
        'gm_adjudications' => (array) (
          $effect_resolution['gm_adjudications'] ?? []
        ),
        'mutations' => $effect_resolution['mutations'] ?? [],
      ];
    }

    if ($is_focus_spell) {
      $focus_remaining = NULL;
      $canonical_consumed = FALSE;

      if ($focus_consumed_by_class_runtime) {
        $focus_remaining = (int) (
          $canonical_state['resources']['focusPoints']['current'] ?? 0
        );
        $canonical_consumed = TRUE;
      }
      elseif ($has_canonical_sheet) {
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
      $this->activatePositiveSpellContactEffects(
        $actor_id,
        $spell_contract,
        (int) ($game_state['round'] ?? 0)
      );
      $area_overlay_results = $this->applyAreaEffectMutations(
        $spell_contract,
        $area_template,
        $dungeon_data,
        $actor_id,
        $encounter_id,
        $campaign_id
      );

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

      if (($target_id !== NULL && trim($target_id) !== '')
        || $target_refs !== []
        || $this->spellEffectsApplyToSource($spell_contract)) {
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
          (array) ($params['selected_target_set'] ?? []),
          array_replace(
            (array) ($params['spell_runtime_context'] ?? []),
            $gm_runtime_context
          )
            + [
              'dungeon_data' => $dungeon_data,
              'campaign_id' => $campaign_id,
            ]
        );
        if (!empty($damage_resolution['error'])) {
          return [
            'cast' => FALSE,
            'fallback_to_gm' => TRUE,
            'error' => (string) $damage_resolution['error'],
            'mutations' => [],
            'narration' => NULL,
          ];
        }
        $this->registerTurnActionReplayContracts(
          $game_state,
          $spell_contract,
          $damage_resolution
        );
        $this->registerTemporaryHpExpirations(
          $game_state,
          $actor_id,
          $damage_resolution
        );
        if (is_numeric($damage_resolution['damage'] ?? NULL)) {
          $spell_damage = (int) $damage_resolution['damage'];
        }
        if ($spell_damage > 0) {
          $game_state['turn']['actor_dealt_enemy_damage'][$actor_id]
            = TRUE;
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
      $this->registerSustainedSpell(
        $game_state,
        $actor_id,
        $spell_contract,
        max(1, $cast_at_level > 0 ? $cast_at_level : $spell_level),
        $this->normalizeSustainedTargetSet(
          (array) ($params['selected_target_set'] ?? []),
          (array) $effect_target_refs
        ),
        array_replace(
          (array) ($params['spell_runtime_context'] ?? []),
          $gm_runtime_context
        ) + [
          'campaign_id' => $campaign_id,
          'encounter_id' => $encounter_id,
          'dungeon_data' => $dungeon_data,
        ]
      );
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
        'spell_level' => $spell_level,
        'cast_at_level' => max(1, $cast_at_level > 0
          ? $cast_at_level
          : $spell_level),
        'focus_points_remaining' => max(0, (int) ($focus_remaining ?? 0)),
        'weapon_strike' => $weapon_strike_result,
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
        'narration' => $this->firstGmAdjudicationNarration(
          $damage_resolution
        ),
        'gm_adjudications' => (array) (
          $damage_resolution['gm_adjudications'] ?? []
        ),
        'mutations' => array_merge(
          array_values(array_filter([[
            'entity_id' => $actor_id,
          ], $target_sacrifice_result])),
          $spell_damage_mutations,
          $area_overlay_results
        ),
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
    $sustained_cast_trigger_results = [];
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
    $this->activatePositiveSpellContactEffects(
      $actor_id,
      $spell_contract,
      (int) ($game_state['round'] ?? 0)
    );
    $area_overlay_results = $this->applyAreaEffectMutations(
      $spell_contract,
      $area_template,
      $dungeon_data,
      $actor_id,
      $encounter_id,
      $campaign_id
    );

    $sustained_cast_trigger_results =
      $this->applySustainedSlotCastTriggers(
        $encounter_id,
        $actor_id,
        $slot_level,
        $game_state
      );

    if (($target_id !== NULL && trim($target_id) !== '')
      || $target_refs !== []
      || $this->spellEffectsApplyToSource($spell_contract)) {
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
        (array) ($params['selected_target_set'] ?? []),
        array_replace(
          (array) ($params['spell_runtime_context'] ?? []),
          $gm_runtime_context
        )
          + [
            'dungeon_data' => $dungeon_data,
            'campaign_id' => $campaign_id,
          ]
      );
      if (!empty($damage_resolution['error'])) {
        return [
          'cast' => FALSE,
          'fallback_to_gm' => TRUE,
          'error' => (string) $damage_resolution['error'],
          'mutations' => [],
          'narration' => NULL,
        ];
      }
      if (is_numeric($damage_resolution['damage'] ?? NULL)) {
        $spell_damage = (int) $damage_resolution['damage'];
      }
      if ($spell_damage > 0) {
        $game_state['turn']['actor_dealt_enemy_damage'][$actor_id]
          = TRUE;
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
    $this->registerSustainedSpell(
      $game_state,
      $actor_id,
      $spell_contract,
      (int) max(1, $slot_level),
      $this->normalizeSustainedTargetSet(
        (array) ($params['selected_target_set'] ?? []),
        (array) $effect_target_refs
      ),
      array_replace(
        (array) ($params['spell_runtime_context'] ?? []),
        $gm_runtime_context,
        [
          'campaign_id' => $campaign_id,
          'encounter_id' => $encounter_id,
          'dungeon_data' => $dungeon_data,
        ]
      )
    );
    $this->registerTurnActionReplayContracts(
      $game_state,
      $spell_contract,
      $damage_resolution
    );
    $this->registerTemporaryHpExpirations(
      $game_state,
      $actor_id,
      $damage_resolution
    );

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
      'sustained_cast_triggers' => $sustained_cast_trigger_results,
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
      'narration' => $this->firstGmAdjudicationNarration(
        $damage_resolution
      ),
      'gm_adjudications' => (array) (
        $damage_resolution['gm_adjudications'] ?? []
      ),
      'mutations' => array_merge([['entity_id' => $actor_id]], $spell_damage_mutations),
    ];
  }

  /**
   * Register generic turn-action replay contracts from resolved spell effects.
   *
   * @param array<string,mixed> $game_state
   * @param array<string,mixed> $spell
   * @param array<string,mixed> $resolution
   */
  private function registerTurnActionReplayContracts(
    array &$game_state,
    array $spell,
    array $resolution
  ): void {
    foreach ((array) ($resolution['target_results'] ?? []) as $result) {
      if (!is_array($result)) {
        continue;
      }

      $target_id = trim((string) ($result['target_id'] ?? ''));
      if ($target_id === '') {
        continue;
      }
      foreach ((array) ($result['mutations'] ?? []) as $mutation) {
        if (!is_array($mutation)) {
          continue;
        }
        $payload = is_array($mutation['value_payload'] ?? NULL)
          ? $mutation['value_payload']
          : [];
        if (strtolower((string) ($payload['kind'] ?? ''))
          !== 'turn_action_replay') {
          continue;
        }
        $game_state['turn_action_replays'][$target_id] = [
          'definition_id' => strtolower(trim((string) (
            $mutation['definition_id'] ?? 'spell-action-replay'
          ))),
          'source_spell_id' => strtolower(trim((string) (
            $spell['id'] ?? $spell['name'] ?? ''
          ))),
          'stage' => 'waiting',
          'captured_actions' => [],
          'replay_actions' => [],
          'capture_turns' => max(
            1,
            (int) ($payload['capture_turns'] ?? 1)
          ),
          'replay_turns' => max(
            1,
            (int) ($payload['replay_turns'] ?? 1)
          ),
          'impossible_action_condition' => strtolower(trim(
            (string) (
              $payload['impossible_action_condition'] ?? 'stupefied'
            )
          )),
          'impossible_action_condition_value' => max(
            1,
            (int) (
              $payload['impossible_action_condition_value'] ?? 1
            )
          ),
          'impossible_action_condition_duration' => trim((string) (
            $payload['impossible_action_condition_duration']
            ?? 'end_of_turn'
          )),
        ];
      }
    }
  }

  /**
   * Register source-bound one-round temporary HP for turn-start expiry.
   */
  private function registerTemporaryHpExpirations(
    array &$game_state,
    string $source_actor_id,
    array $resolution
  ): void {
    $expires_at_round = (int) ($game_state['round'] ?? 1) + 1;
    foreach ((array) ($resolution['mutations'] ?? []) as $target_result) {
      if (!is_array($target_result)) {
        continue;
      }
      $target = is_array($target_result['target'] ?? NULL)
        ? $target_result['target']
        : [];
      foreach ((array) ($target_result['mutations'] ?? []) as $mutation) {
        if (!is_array($mutation)) {
          continue;
        }
        if (strtolower((string) ($mutation['kind'] ?? '')) === 'damage') {
          foreach ((array) ($mutation['damage_results'] ?? [])
            as $damage_result) {
            $transfer = is_array(
              $damage_result['temporary_hp_transfer'] ?? NULL
            ) ? $damage_result['temporary_hp_transfer'] : [];
            if (empty($transfer['applied'])) {
              continue;
            }
            $target_id = trim((string) (
              $transfer['entity_ref'] ?? ''
            ));
            if ($target_id === '') {
              continue;
            }
            $game_state['temporary_hp_expirations']
              [$source_actor_id][] = [
                'target_id' => $target_id,
                'participant_id' => (int) (
                  $transfer['participant_id'] ?? 0
                ),
                'amount' => max(0, (int) (
                  $transfer['temp_hp_after'] ?? 0
                )),
                'expires_at_round' => (int) (
                  $game_state['round'] ?? 1
                ) + max(1, (int) (
                  $transfer['expires_after_rounds'] ?? 1
                )),
              ];
          }
        }
        if (strtolower((string) ($mutation['kind'] ?? ''))
          !== 'temporary_hp') {
          continue;
        }
        $result = is_array(
          $mutation['temporary_hp_result'] ?? NULL
        ) ? $mutation['temporary_hp_result'] : [];
        if (empty($result['applied'])) {
          continue;
        }
        $target_id = trim((string) (
          $target['entity_ref'] ?? $target['id'] ?? ''
        ));
        if ($target_id === '') {
          continue;
        }
        $game_state['temporary_hp_expirations']
          [$source_actor_id][] = [
            'target_id' => $target_id,
            'participant_id' => (int) (
              $target['participant_id'] ?? 0
            ),
            'amount' => max(0, (int) (
              $result['temp_hp_after'] ?? 0
            )),
            'expires_at_round' => $expires_at_round,
          ];
      }
    }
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
    array $selected_target_set = [],
    array $runtime_context = []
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
        $attack_result_override,
        $runtime_context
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
      'gm_adjudications' => (array) (
        $resolution['gm_adjudications'] ?? []
      ),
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
   * Materialize the action-cost-selected contract for a variable-cast spell.
   *
   * @param array<string,mixed> $spell
   *
   * @return array<string,mixed>
   */
  private function materializeSpellCastVariant(
    array $spell,
    int $action_cost
  ): array {
    $variants = array_values(array_filter(
      (array) ($spell['cast_variants'] ?? []),
      'is_array'
    ));
    if ($variants === []) {
      return $spell;
    }
    foreach ($variants as $variant) {
      if ((int) ($variant['action_cost'] ?? 0) !== $action_cost) {
        continue;
      }
      $variant_id = trim((string) ($variant['id'] ?? ''));
      $spell = array_replace($spell, $variant);
      $spell['selected_cast_variant_id'] = $variant_id;
      $spell['action_cost'] = $action_cost;
      unset($spell['cast_variants']);
      return $spell;
    }
    throw new \InvalidArgumentException(sprintf(
      "Spell '%s' has no cast variant for %d actions.",
      (string) ($spell['id'] ?? $spell['name'] ?? ''),
      $action_cost
    ));
  }

  /**
   * Apply declarative rank overrides to a spell area template.
   *
   * @param array<string,mixed> $spell
   *
   * @return array<string,mixed>
   */
  private function materializeSpellAreaForRank(
    array $spell,
    int $cast_rank,
    int $action_cost = 1
  ): array {
    foreach ((array) (
      $spell['area_rank_overrides'] ?? []
    ) as $override) {
      if (!is_array($override)
        || $cast_rank < (int) ($override['minimum_rank'] ?? 0)) {
        continue;
      }
      if (array_key_exists('area', $override)) {
        $spell['area'] = $override['area'];
      }
      if (is_array($override['area_options'] ?? NULL)) {
        $spell['area_options'] = $override['area_options'];
      }
    }
    $increment = max(0, (int) (
      $spell['area_rank_increment_ft'] ?? 0
    ));
    $step = max(1, (int) (
      $spell['area_rank_increment_every'] ?? 3
    ));
    $base_rank = max(1, (int) ($spell['rank'] ?? 1));
    $applications = (int) floor(
      max(0, $cast_rank - $base_rank) / $step
    );
    if ($increment > 0 && $applications > 0) {
      $area_options = (array) ($spell['area_options'] ?? []);
      if (!is_numeric($area_options['size_ft'] ?? NULL)) {
        throw new \UnexpectedValueException(
          "Spell '{$spell['id']}' rank area increment requires size_ft."
        );
      }
      $area_options['size_ft'] =
        (int) $area_options['size_ft'] + ($increment * $applications);
      $spell['area_options'] = $area_options;
      $spell['area'] = (int) $area_options['size_ft']
        . '-foot '
        . (string) ($area_options['shape'] ?? 'burst');
    }
    $action_increment = max(0, (int) (
      $spell['area_action_increment_ft'] ?? 0
    ));
    if ($action_increment > 0) {
      $area_options = (array) ($spell['area_options'] ?? []);
      if (!is_numeric($area_options['size_ft'] ?? NULL)) {
        throw new \UnexpectedValueException(
          "Spell '{$spell['id']}' action area increment requires size_ft."
        );
      }
      $area_options['size_ft'] =
        (int) $area_options['size_ft']
        + ($action_increment * max(0, $action_cost - 1));
      $spell['area_options'] = $area_options;
      $spell['area'] = (int) $area_options['size_ft']
        . '-foot '
        . (string) ($area_options['shape'] ?? 'burst');
    }
    unset($spell['area_rank_overrides']);
    return $spell;
  }

  private function materializeSpellTargetForRank(
    array $spell,
    int $cast_rank
  ): array {
    foreach ((array) ($spell['target_rank_overrides'] ?? [])
      as $override) {
      if (!is_array($override)
        || $cast_rank < (int) ($override['minimum_rank'] ?? 0)) {
        continue;
      }
      foreach ([
        'range',
        'targets',
        'targeting',
        'target_selection_policy',
      ] as $field) {
        if (array_key_exists($field, $override)) {
          $spell[$field] = $override[$field];
        }
      }
    }
    unset($spell['target_rank_overrides']);
    return $spell;
  }

  private function firstGmAdjudicationNarration(array $resolution): ?string {
    $narration = trim((string) (
      $resolution['gm_adjudications'][0]['narration'] ?? ''
    ));
    return $narration !== '' ? $narration : NULL;
  }

  /**
   * Project the canonical effect contract for GM, actor, and client context.
   */
  private function activatePositiveSpellContactEffects(
    string $actor_id,
    array $spell_contract,
    int $round
  ): void {
    if ($this->combatEffectModifier === NULL) {
      return;
    }
    $traits = array_map(
      'strtolower',
      array_map('strval', (array) ($spell_contract['traits'] ?? []))
    );
    if (array_intersect($traits, ['positive', 'vitality']) === []) {
      return;
    }
    $this->combatEffectModifier->activateContactDamageBoost(
      $actor_id,
      $round
    );
  }

  /**
   * Persist non-participant area mutations against canonical hex targets.
   *
   * @return array<int, array<string,mixed>>
   */
  private function applyAreaEffectMutations(
    array $spell,
    ?array $template,
    array $dungeon_data,
    string $actor_id,
    int $encounter_id,
    int $campaign_id
  ): array {
    $mutations = array_values(array_filter(
      (array) ($spell['area_mutations'] ?? []),
      'is_array'
    ));
    if ($mutations === [] || !is_array($template)) {
      return [];
    }
    if ($this->effectApplication === NULL) {
      throw new \RuntimeException(
        'Area effect application service is unavailable.'
      );
    }
    $origin = is_array($template['origin_hex'] ?? NULL)
      ? $template['origin_hex']
      : NULL;
    if (!is_array($origin)) {
      throw new \InvalidArgumentException(
        "Spell '{$spell['id']}' requires an area origin."
      );
    }
    $shape = strtolower((string) ($template['shape'] ?? ''));
    if (!in_array($shape, ['burst', 'emanation'], TRUE)) {
      throw new \InvalidArgumentException(
        "Spell '{$spell['id']}' area mutations only support burst or emanation origins."
      );
    }
    $radius = max(0, (int) floor(
      (int) ($template['size_ft'] ?? 0) / 5
    ));
    $active_room_id = (string) (
      $dungeon_data['active_room_id']
      ?? $dungeon_data['current_room_id']
      ?? ''
    );
    $hex_targets = [];
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_id = (string) ($room['room_id'] ?? $room['id'] ?? '');
      if ($active_room_id !== '' && $room_id !== $active_room_id) {
        continue;
      }
      foreach ((array) (
        $room['hexes']
        ?? $room['_layout_data']['hexes']
        ?? []
      ) as $hex) {
        if (!is_array($hex)
          || !is_numeric($hex['q'] ?? NULL)
          || !is_numeric($hex['r'] ?? NULL)
          || $this->axialDistance(
            $origin,
            ['q' => (int) $hex['q'], 'r' => (int) $hex['r']]
          ) > $radius) {
          continue;
        }
        $hex_targets[] = [
          'target' => [
            'scope' => 'hex',
            'id' => (int) $hex['q'] . ':' . (int) $hex['r'],
            'hex' => [
              'q' => (int) $hex['q'],
              'r' => (int) $hex['r'],
            ],
          ],
          'mutations' => $mutations,
          'degree' => 'automatic',
        ];
      }
    }
    if ($hex_targets === []) {
      throw new \RuntimeException(
        "Spell '{$spell['id']}' area contains no canonical hexes."
      );
    }
    $result = $this->effectApplication->apply([
      'action_id' => 'spell:' . (string) (
        $spell['id'] ?? 'area_effect'
      ),
      'source' => [
        'scope' => 'actor',
        'id' => $actor_id,
        'entity_ref' => $actor_id,
      ],
      'targets' => $hex_targets,
    ], [
      'encounter_id' => $encounter_id,
      'campaign_id' => $campaign_id,
      'dungeon_data' => $dungeon_data,
    ]);
    return (array) ($result['target_results'] ?? []);
  }

  private function axialDistance(array $left, array $right): int {
    $dq = (int) ($left['q'] ?? 0) - (int) ($right['q'] ?? 0);
    $dr = (int) ($left['r'] ?? 0) - (int) ($right['r'] ?? 0);
    return (int) max(abs($dq), abs($dr), abs($dq + $dr));
  }

  protected function buildSpellEffectContract(array $spell): array {
    return [
      'description' => (string) ($spell['description'] ?? ''),
      'targets' => (string) ($spell['targets'] ?? ''),
      'area' => (string) ($spell['area'] ?? ''),
      'duration' => (string) ($spell['duration'] ?? ''),
      'damage' => is_array($spell['damage'] ?? NULL) ? $spell['damage'] : [],
      'conditions_caused' => is_array($spell['conditions_caused'] ?? NULL) ? $spell['conditions_caused'] : [],
      'outcomes' => is_array($spell['effects']['outcomes'] ?? NULL) ? $spell['effects']['outcomes'] : [],
      'reaction' => is_array($spell['reaction'] ?? NULL)
        ? $spell['reaction']
        : [],
    ];
  }

  private function spellEffectsApplyToSource(array $spell): bool {
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (!is_array($mutation)) {
        continue;
      }
      if (in_array(
        strtolower((string) ($mutation['kind'] ?? '')),
        ['transient_item_spawn', 'summon_creature_spawn', 'gm_adjudication'],
        TRUE
      )
        && !(
          strtolower((string) ($mutation['kind'] ?? ''))
            === 'transient_item_spawn'
          && !empty(
            is_array($mutation['value_payload'] ?? NULL)
              ? $mutation['value_payload']['grant_to_target']
              : FALSE
          )
        )) {
        return TRUE;
      }
      if (!empty(
        is_array($mutation['application_policy'] ?? NULL)
          ? $mutation['application_policy']['apply_to_source']
          : FALSE
      )) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function spellUsesGmAdjudication(array $spell): bool {
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (is_array($mutation)
        && strtolower((string) ($mutation['kind'] ?? ''))
          === 'gm_adjudication') {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function isGmFallbackSpellError(string $error): bool {
    $error = strtolower($error);
    return str_contains($error, 'canonical spell effect resolver')
      || str_contains($error, 'canonical spell contract')
      || str_contains($error, 'canonical execution contract')
      || str_contains($error, 'canonical execution consumer')
      || str_contains($error, 'canonical spell registry');
  }

  protected function adjudicateSpellFallback(
    int $encounter_id,
    string $actor_id,
    ?string $target_id,
    array $params,
    array &$game_state,
    array $dungeon_data,
    int $campaign_id,
    string $reason,
    ?\Throwable $previous
  ): array {
    if ($this->gmSpellAdjudication === NULL) {
      throw new \RuntimeException(
        'GM spell adjudication fallback is unavailable.',
        0,
        $previous
      );
    }
    $encounter = $this->encounterStore->loadEncounter($encounter_id);
    if (!is_array($encounter)) {
      throw new \RuntimeException(
        "GM spell adjudication encounter {$encounter_id} is unavailable.",
        0,
        $previous
      );
    }
    $actor = $this->findEncounterParticipantByEntityId(
      $encounter,
      $actor_id
    );
    $target = $target_id !== NULL
      ? $this->findEncounterParticipantByEntityId(
        $encounter,
        $target_id
      )
      : NULL;
    $target = is_array($target) ? $target : $actor;
    if (!is_array($actor) || !is_array($target)) {
      throw new \RuntimeException(
        'GM spell adjudication actor or target is unavailable.',
        0,
        $previous
      );
    }
    $actor_entity = is_string($actor['entity_ref'] ?? NULL)
      ? json_decode((string) $actor['entity_ref'], TRUE)
      : [];
    $actor_entity = is_array($actor_entity) ? $actor_entity : [];
    $actor_dungeon_index = $this->canonicalProjectionService
      ->findDungeonEntityIndexByInstanceId($dungeon_data, $actor_id);
    $dungeon_actor = $actor_dungeon_index !== NULL
      ? ($dungeon_data['entities'][$actor_dungeon_index] ?? NULL)
      : NULL;
    $identity = is_array($dungeon_actor)
      ? $this->canonicalProjectionService
        ->resolveCanonicalCharacterIdentity($dungeon_actor)
      : $this->canonicalProjectionService
        ->resolveCanonicalCharacterIdentityFromParticipantEntityRef(
          $actor_entity,
          $actor_id
        );
    $character_id = (int) ($identity['character_id'] ?? 0);
    if ($character_id <= 0) {
      throw new \RuntimeException(
        'GM spell adjudication requires canonical actor identity.',
        0,
        $previous
      );
    }
    $resource_consumed = FALSE;
    $resource_result = [];
    if ($this->gmFallbackRequiresResourceSpend($reason)) {
      $is_cantrip = !empty($params['is_cantrip']);
      $is_focus = !empty($params['is_focus_spell']);
      $spell_rank = max(0, (int) (
        $params['cast_at_level']
        ?? $params['spell_level']
        ?? 0
      ));
      if (!$is_cantrip && ($is_focus || $spell_rank > 0)) {
        $resource_result = $this->characterStateService->castSpell(
          (string) $character_id,
          (string) (
            $params['spell_id']
            ?? $params['spell_name']
            ?? 'gm-adjudicated-spell'
          ),
          $is_focus ? 0 : $spell_rank,
          $is_focus,
          $campaign_id > 0 ? $campaign_id : NULL,
          is_string($identity['instance_id'] ?? NULL)
            ? $identity['instance_id']
            : NULL
        );
        $resource_consumed = TRUE;
      }
    }
    $spell_id = strtolower(trim((string) (
      $params['spell_id'] ?? $params['spell_name'] ?? 'spell'
    )));
    $spell_name = trim((string) (
      $params['spell_name'] ?? $params['spell_id'] ?? 'Spell'
    ));
    $room_id = trim((string) (
      $dungeon_data['active_room_id']
      ?? $dungeon_data['current_room_id']
      ?? ''
    ));
    $description = trim((string) (
      $params['spell_description']
      ?? $params['description']
      ?? ''
    ));
    $prompt = sprintf(
      'Adjudicate the requested spell in the current room. Spell: %s. '
      . 'Declared description: %s. Canonical execution did not complete: %s. '
      . 'State what happens plainly and identify any missing player or GM '
      . 'choice; do not invent a successful mechanical mutation.',
      $spell_name,
      $description !== '' ? $description : 'No description supplied.',
      $reason
    );
    $adjudication = $this->gmSpellAdjudication->adjudicate(
      [
        'scope' => 'participant',
        'id' => (string) (
          $target['entity_id'] ?? $target_id ?? $actor_id
        ),
        'participant_id' => (int) ($target['id'] ?? 0),
        'entity_ref' => (string) (
          $target['entity_id'] ?? $target_id ?? $actor_id
        ),
      ],
      [
        'kind' => 'gm_adjudication',
        'value_payload' => [
          'adjudication_type' => 'spell_execution_fallback',
          'gm_prompt' => $prompt,
        ],
      ],
      [
        'campaign_id' => $campaign_id,
        'room_id' => $room_id,
        'spell_id' => $spell_id,
        'spell_name' => $spell_name,
        'cast_rank' => max(1, (int) (
          $params['cast_at_level']
          ?? $params['spell_level']
          ?? 1
        )),
        'source' => [
          'scope' => 'participant',
          'id' => $actor_id,
          'entity_ref' => $actor_id,
          'participant_id' => (int) ($actor['id'] ?? 0),
        ],
        'runtime_context' => [
          'actor_id' => $actor_id,
          'actor_name' => (string) (
            $actor_entity['name']
            ?? $actor_entity['basicInfo']['name']
            ?? $actor['name']
            ?? $actor_id
          ),
          'character_id' => $character_id,
          'room_id' => $room_id,
          'target_hex' => $params['target_hex'] ?? NULL,
          'dungeon_data' => $dungeon_data,
        ],
      ]
    );
    $game_state['spell_cast_sequence'][$actor_id] = max(
      0,
      (int) ($game_state['spell_cast_sequence'][$actor_id] ?? 0)
    );
    return [
      'cast' => TRUE,
      'spell' => $spell_name,
      'gm_fallback' => TRUE,
      'fallback_reason' => $reason,
      'resource_consumed' => $resource_consumed,
      'focus_points_remaining' => !empty($params['is_focus_spell'])
        ? (int) ($resource_result['remaining'] ?? 0)
        : NULL,
      'slots_remaining' => empty($params['is_focus_spell'])
        ? (int) ($resource_result['remaining'] ?? 0)
        : NULL,
      'target_id' => $target_id,
      'narration' => (string) (
        $adjudication['narration'] ?? ''
      ),
      'gm_adjudications' => [$adjudication],
      'mutations' => [],
      'effect_contract' => [
        'description' => $description,
        'outcomes' => [],
      ],
    ];
  }

  private function gmFallbackRequiresResourceSpend(string $reason): bool {
    $reason = strtolower($reason);
    return str_contains($reason, 'not present in the canonical spell registry')
      || str_contains($reason, 'canonical execution consumer')
      || str_contains($reason, 'canonical spell contract validator')
      || str_contains($reason, 'invalid canonical execution contract');
  }

  /**
   * Keep only allies that actually observed a cast-time observed-effect offer.
   *
   * @return array{0:array<int,string>,1:array<int,array<string,mixed>>}
   */
  private function filterObservedOfferTargets(
    array $spell,
    array $encounter,
    array $source,
    array $target_refs,
    array $target_set,
    array $params,
    array $game_state
  ): array {
    $requires_observation = FALSE;
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (is_array($mutation)
        && strtolower((string) ($mutation['kind'] ?? ''))
          === 'effect_instance_upsert'
        && strtolower((string) (
          $mutation['value_payload']['kind'] ?? ''
        )) === 'observed_effect_offer') {
        $requires_observation = TRUE;
        break;
      }
    }
    if (!$requires_observation) {
      return [$target_refs, $target_set];
    }
    $sensory = new SensoryPerceptionService($this->combatEffectModifier);
    $eligible = [];
    foreach ($target_set as $target) {
      if (!is_array($target)
        || strtolower((string) ($target['scope'] ?? 'participant'))
          !== 'participant') {
        continue;
      }
      $target_ref = trim((string) (
        $target['id'] ?? $target['entity_ref'] ?? ''
      ));
      $target_participant = $this->findEncounterParticipantByEntityId(
        $encounter,
        $target_ref
      );
      if (!is_array($target_participant)) {
        throw new \RuntimeException(
          "Observed effect target '{$target_ref}' is missing from the encounter."
        );
      }
      $context = $sensory->resolveCheckContext(
        $target_participant,
        $source,
        [
          'sense' => 'vision',
          'light_level' => (string) (
            $game_state['environment']['light_level'] ?? 'bright'
          ),
          'barrier_between' => !empty(
            $params['observer_contexts'][$target_ref]
              ['barrier_between']
          ),
        ]
      );
      if (empty($context['available'])
        || (int) ($context['distance_ft'] ?? 31) > 30) {
        continue;
      }
      $eligible[$target_ref] = $target;
    }
    return [
      array_values(array_intersect(
        $target_refs,
        array_keys($eligible)
      )),
      array_values($eligible),
    ];
  }

  private function resolveSpellRangeForRank(
    array $spell,
    int $cast_rank
  ): int {
    $range_ft = max(
      0,
      (int) ($spell['range_ft'] ?? 0)
    );
    foreach ((array) (
      $spell['range_ft_rank_overrides'] ?? []
    ) as $override) {
      if (is_array($override)
        && $cast_rank >= (int) (
          $override['minimum_rank'] ?? 0
        )
        && is_numeric($override['range_ft'] ?? NULL)) {
        $range_ft = max(0, (int) $override['range_ft']);
      }
    }
    return $range_ft;
  }

  private function normalizeSelectedHex(mixed $hex): ?array {
    if (!is_array($hex)
      || !is_numeric($hex['q'] ?? NULL)
      || !is_numeric($hex['r'] ?? NULL)) {
      return NULL;
    }
    return [
      'q' => (int) $hex['q'],
      'r' => (int) $hex['r'],
    ];
  }

  private function registerSustainedSpell(
    array &$game_state,
    string $actor_id,
    array $spell,
    int $cast_rank,
    array $target_set,
    array $runtime_context
  ): void {
    $duration = strtolower(trim((string) ($spell['duration'] ?? '')));
    $is_sustained = str_contains($duration, 'sustained');
    $repeat_action = is_array($spell['repeat_action'] ?? NULL)
      ? $spell['repeat_action']
      : [];
    if (!$is_sustained
      && empty($spell['dismissible'])
      && $repeat_action === []) {
      return;
    }
    $spell_id = trim((string) ($spell['id'] ?? $spell['name'] ?? ''));
    if ($spell_id === '') {
      throw new \RuntimeException(
        'Sustained spell registration requires a spell id.'
      );
    }
    if ($target_set === []) {
      foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
        if (is_array($mutation)
          && (strtolower((string) ($mutation['kind'] ?? ''))
              === 'summon_creature_spawn'
            || !empty(
              is_array($mutation['application_policy'] ?? NULL)
                ? $mutation['application_policy']['apply_to_source']
                : FALSE
            ))) {
          $target_set = [[
            'scope' => 'participant',
            'id' => $actor_id,
            'entity_ref' => $actor_id,
          ]];
          break;
        }
      }
      if ($repeat_action !== []) {
        $source_target = [
          'scope' => 'participant',
          'id' => $actor_id,
          'entity_ref' => $actor_id,
        ];
        if (!in_array($source_target, $target_set, TRUE)) {
          $target_set[] = $source_target;
        }
      }
    }
    $game_state['spells']['sustained'][$actor_id][$spell_id] = [
      'source_actor_id' => $actor_id,
      'start_round' => (int) ($game_state['round'] ?? 1),
      'expires_at' => $this->resolveSpellExpirationTimestamp($spell),
      'last_sustained_round' => NULL,
      'last_repeat_round' => NULL,
      'repeat_uses_remaining' => max(0, (int) (
        $repeat_action['maximum_uses']
        ?? 0
      )),
      'cast_rank' => $cast_rank,
      'target_set' => $target_set,
      'runtime_context' => $runtime_context,
      'effect_definition_ids' => array_values(array_unique(array_filter(
        array_map(
          static fn(mixed $mutation): string => is_array($mutation)
            ? strtolower(trim((string) (
              $mutation['definition_id']
              ?? $mutation['effect_name']
              ?? ''
            )))
            : '',
          (array) ($spell['mutations'] ?? [])
        )
      ))),
      'summon_contracts' => array_values(array_map(
        static fn(array $mutation): array => [
          'definition_id' => strtolower(trim((string) (
            $mutation['definition_id'] ?? ''
          ))),
          'source_definition' => strtolower(trim((string) (
            $mutation['value_payload']['source_definition']
            ?? 'spell:' . $spell_id
          ))),
        ],
        array_filter(
          (array) ($spell['mutations'] ?? []),
          static fn(mixed $mutation): bool =>
            is_array($mutation)
            && strtolower((string) ($mutation['kind'] ?? ''))
              === 'summon_creature_spawn'
        )
      )),
      'cache_contracts' => array_values(array_map(
        static fn(array $mutation): array => [
          'source_definition' => strtolower(trim((string) (
            $mutation['source_definition']
            ?? $mutation['value_payload']['source_definition']
            ?? 'spell:' . $spell_id
          ))),
        ],
        array_filter(
          (array) ($spell['mutations'] ?? []),
          static fn(mixed $mutation): bool =>
            is_array($mutation)
            && strtolower((string) ($mutation['kind'] ?? ''))
              === 'actor_cache'
        )
      )),
      'item_dismantle_contracts' => array_values(array_map(
        static fn(array $mutation): array => [
          'source_definition' => strtolower(trim((string) (
            $mutation['source_definition']
            ?? $mutation['value_payload']['source_definition']
            ?? 'spell:' . $spell_id
          ))),
        ],
        array_filter(
          (array) ($spell['mutations'] ?? []),
          static fn(mixed $mutation): bool =>
            is_array($mutation)
            && strtolower((string) ($mutation['kind'] ?? ''))
              === 'item_disassemble'
        )
      )),
      'max_rounds' => $this->resolveSustainedMaximumRounds($duration),
      'sustain_required' => $is_sustained,
      'dismissible' => !empty($spell['dismissible']),
      'repeat_action' => $repeat_action,
      'sustain_trigger' => is_array($spell['sustain_trigger'] ?? NULL)
        ? $spell['sustain_trigger']
        : [],
      'sustain_repeat' => array_reduce(
        (array) ($spell['mutations'] ?? []),
        static fn(bool $repeat, mixed $mutation): bool =>
          $repeat
          || (is_array($mutation)
            && !empty($mutation['sustain_repeat'])),
        FALSE
      ),
      'gm_runtime_inputs' => array_values(array_reduce(
        (array) ($spell['mutations'] ?? []),
        static fn(array $inputs, mixed $mutation): array =>
          is_array($mutation)
          && strtolower((string) ($mutation['kind'] ?? ''))
            === 'gm_adjudication'
          && !empty(
            is_array($mutation['value_payload'] ?? NULL)
              ? $mutation['value_payload']['runtime_inputs']
              : []
          )
          ? array_merge(
            $inputs,
            (array) $mutation['value_payload']['runtime_inputs']
          )
          : $inputs,
        []
      )),
    ];
  }

  private function applySustainedSlotCastTriggers(
    int $encounter_id,
    string $actor_id,
    int $slot_rank,
    array &$game_state
  ): array {
    $results = [];
    if (!is_array(
      $game_state['spells']['sustained'][$actor_id] ?? NULL
    )) {
      return $results;
    }
    $sustained_spells =&
      $game_state['spells']['sustained'][$actor_id];
    foreach ($sustained_spells as $spell_id => &$sustained) {
      $trigger = is_array($sustained['sustain_trigger'] ?? NULL)
        ? $sustained['sustain_trigger']
        : [];
      $mutation = is_array($trigger['mutation'] ?? NULL)
        ? $trigger['mutation']
        : [];
      if (strtolower((string) ($trigger['event'] ?? ''))
          !== 'slot_spell_cast'
        || empty($trigger['automatic_sustain'])
        || $mutation === []) {
        continue;
      }
      if (!empty(
        is_array($mutation['value_payload'] ?? NULL)
          ? $mutation['value_payload']['value_from_cast_rank']
          : FALSE
      )) {
        $mutation['value_payload']['value'] = $slot_rank;
      }
      $targets = [];
      foreach ((array) ($sustained['target_set'] ?? []) as $target) {
        if (!is_array($target)) {
          continue;
        }
        $target_ref = trim((string) (
          $target['id'] ?? $target['entity_ref'] ?? ''
        ));
        if ($target_ref !== '') {
          $targets[] = [
            'target' => $target_ref,
            'mutations' => [$mutation],
          ];
        }
      }
      if ($targets === []) {
        throw new \RuntimeException(
          "Sustained spell '{$spell_id}' slot-cast trigger has no targets."
        );
      }
      $application = $this->applyParticipantMutationBatch(
        $encounter_id,
        $actor_id,
        $targets,
        'sustained-slot-cast:' . $spell_id
      );
      $sustained['last_sustained_round'] = (int) (
        $game_state['round'] ?? 1
      );
      $results[] = [
        'spell_id' => (string) $spell_id,
        'cast_rank' => $slot_rank,
        'target_results' => $application['target_results'] ?? [],
      ];
    }
    unset($sustained);
    return $results;
  }

  private function deferNextCastMetamagic(
    string $actor_id,
    array $spell,
    array $metamagic,
    array $canonical_state,
    array &$game_state
  ): array {
    $spell_id = strtolower(trim((string) ($spell['id'] ?? '')));
    $required_class = strtolower(trim((string) (
      $metamagic['required_class'] ?? ''
    )));
    $actor_class = strtolower(trim((string) (
      $canonical_state['basicInfo']['class']
      ?? $canonical_state['class']
      ?? ''
    )));
    if ($spell_id === '') {
      throw new \RuntimeException(
        'Deferred metamagic requires a spell id.'
      );
    }
    if ($required_class !== '' && $actor_class !== $required_class) {
      return [
        'cast' => FALSE,
        'error' => sprintf(
          "%s requires class '%s'.",
          (string) ($spell['name'] ?? $spell_id),
          $required_class
        ),
        'mutations' => [],
        'narration' => NULL,
      ];
    }
    $focus_points = (int) (
      $canonical_state['resources']['focusPoints']['current'] ?? 0
    );
    if ($focus_points <= 0) {
      return [
        'cast' => FALSE,
        'error' => 'No focus points remaining.',
        'mutations' => [],
        'narration' => NULL,
      ];
    }
    $game_state['turn']['metamagic_pending'][$actor_id] =
      $spell_id;
    return [
      'cast' => TRUE,
      'spell' => (string) ($spell['name'] ?? $spell_id),
      'is_focus_spell' => TRUE,
      'focus_points_remaining' => $focus_points,
      'focus_point_deferred' => TRUE,
      'metamagic_pending' => $spell_id,
      'mutations' => [],
      'narration' => NULL,
    ];
  }

  private function matchesNextCastMetamagicRequirements(
    array $metamagic,
    array $spell,
    bool $is_cantrip
  ): bool {
    $requirements = is_array($metamagic['requires'] ?? NULL)
      ? $metamagic['requires']
      : [];
    if (array_key_exists('is_cantrip', $requirements)
      && (bool) $requirements['is_cantrip'] !== $is_cantrip) {
      return FALSE;
    }
    $required_traits = array_map(
      'strtolower',
      array_map('strval', (array) ($requirements['traits'] ?? []))
    );
    $spell_traits = array_map(
      'strtolower',
      array_map('strval', (array) ($spell['traits'] ?? []))
    );
    if (array_diff($required_traits, $spell_traits) !== []) {
      return FALSE;
    }
    $duration = strtolower(trim((string) (
      $requirements['duration'] ?? ''
    )));
    return $duration === ''
      || strtolower(trim((string) ($spell['duration'] ?? ''))) === $duration;
  }

  private function resolveCanonicalSkillBonus(
    string $skill,
    array $participant_entity,
    array $canonical_state
  ): int {
    $skill = strtolower(trim($skill));
    $skill_title = ucfirst($skill);
    $candidates = [
      $participant_entity[$skill . '_bonus'] ?? NULL,
      $participant_entity['skill_modifiers'][$skill] ?? NULL,
      $participant_entity['skills'][$skill]['modifier'] ?? NULL,
      $participant_entity['skills'][$skill_title]['modifier'] ?? NULL,
      $canonical_state[$skill . '_bonus'] ?? NULL,
      $canonical_state['skill_modifiers'][$skill] ?? NULL,
      $canonical_state['skills'][$skill]['modifier'] ?? NULL,
      $canonical_state['skills'][$skill_title]['modifier'] ?? NULL,
    ];
    foreach ($candidates as $candidate) {
      if (is_numeric($candidate)) {
        return (int) $candidate;
      }
    }
    throw new \RuntimeException(
      "Next-cast metamagic requires a canonical {$skill_title} modifier."
    );
  }

  private function resolveHighestMetamagicTargetLevel(
    array $encounter,
    array $target_refs,
    array $selected_target_set,
    string $actor_id,
    array $params,
    string $target_levels_parameter,
    string $metamagic_id
  ): int {
    $levels = [];
    foreach ((array) (
      $target_levels_parameter !== ''
        ? ($params[$target_levels_parameter] ?? [])
        : []
    ) as $level) {
      if (is_numeric($level)) {
        $levels[] = (int) $level;
      }
    }
    foreach (['lingering_target_level', 'target_level'] as $key) {
      if (is_numeric($params[$key] ?? NULL)) {
        $levels[] = (int) $params[$key];
      }
    }
    foreach ($selected_target_set as $target) {
      if (!is_array($target)) {
        continue;
      }
      if (is_numeric($target['level'] ?? NULL)) {
        $levels[] = (int) $target['level'];
      }
      $ref = (string) (
        $target['id']
        ?? $target['entity_ref']
        ?? ''
      );
      if ($ref !== '' && !in_array($ref, $target_refs, TRUE)) {
        $target_refs[] = $ref;
      }
    }
    foreach ($target_refs as $target_ref) {
      $participant = $this->findEncounterParticipantByEntityId(
        $encounter,
        (string) $target_ref
      );
      if (!is_array($participant)) {
        continue;
      }
      $entity = json_decode(
        (string) ($participant['entity_ref'] ?? '{}'),
        TRUE
      );
      $level = $this->resolveMetamagicEntityLevel(
        is_array($entity) ? $entity : []
      );
      if ($level !== NULL) {
        $levels[] = $level;
      }
    }
    if ($levels === []) {
      $source = $this->findEncounterParticipantByEntityId(
        $encounter,
        $actor_id
      );
      $source_level = is_array($source)
        ? $this->resolveMetamagicEntityLevel(
          is_array(
            $entity = json_decode(
              (string) ($source['entity_ref'] ?? '{}'),
              TRUE
            )
          ) ? $entity : []
        )
        : NULL;
      if ($source_level !== NULL) {
        $levels[] = $source_level;
      }
    }
    if ($levels === []) {
      throw new \RuntimeException(
        "Metamagic '{$metamagic_id}' requires the highest target level or an explicit DC."
      );
    }
    return max(0, max($levels));
  }

  private function resolveMetamagicEntityLevel(array $entity): ?int {
    foreach ([
      $entity['level'] ?? NULL,
      $entity['character_level'] ?? NULL,
      $entity['basicInfo']['level'] ?? NULL,
      $entity['state']['basicInfo']['level'] ?? NULL,
    ] as $level) {
      if (is_numeric($level)) {
        return (int) $level;
      }
    }
    return NULL;
  }

  private function resolveNextCastMetamagicCheck(
    array $metamagic,
    string $metamagic_id,
    string $skill,
    int $dc,
    int $skill_bonus,
    ?int $roll_override = NULL
  ): array {
    $roll = $roll_override
      ?? $this->numberGenerationService->rollPathfinderDie(20);
    $total = $roll + $skill_bonus;
    $degree = $this->combatCalculator->calculateDegreeOfSuccess(
      $total,
      $dc,
      $roll
    );
    $outcome = $metamagic['outcomes'][$degree] ?? NULL;
    if (!is_array($outcome)
      || !is_numeric($outcome['duration_rounds'] ?? NULL)
      || !array_key_exists('spend_focus_point', $outcome)) {
      throw new \RuntimeException(
        "Metamagic '{$metamagic_id}' lacks a valid '{$degree}' outcome."
      );
    }
    return [
      'metamagic_id' => $metamagic_id,
      'skill' => $skill,
      'roll' => $roll,
      'modifier' => $skill_bonus,
      'total' => $total,
      'dc' => $dc,
      'degree' => $degree,
      'duration_rounds' => (int) $outcome['duration_rounds'],
      'spend_focus_point' => (bool) $outcome['spend_focus_point'],
    ];
  }

  private function materializeMetamagicDuration(
    array $spell,
    int $duration_rounds
  ): array {
    $spell['duration'] = $duration_rounds . ' round'
      . ($duration_rounds === 1 ? '' : 's');
    $spell['mutations'] = is_array($spell['mutations'] ?? NULL)
      ? $spell['mutations']
      : [];
    foreach ($spell['mutations'] as &$mutation) {
      if (!is_array($mutation)) {
        continue;
      }
      $mutation['duration'] = [
        'type' => 'rounds',
        'remaining' => max(0, $duration_rounds),
      ];
    }
    unset($mutation);
    return $spell;
  }

  private function resolveSpellExpirationTimestamp(array $spell): ?int {
    $seconds = 0;
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (!is_array($mutation)) {
        continue;
      }
      $duration = is_array($mutation['duration'] ?? NULL)
        ? $mutation['duration']
        : [];
      if (strtolower((string) ($duration['type'] ?? ''))
        === 'fixed_seconds') {
        $seconds = max(
          $seconds,
          (int) ($duration['seconds'] ?? 0)
        );
      }
    }
    $duration = strtolower(trim((string) ($spell['duration'] ?? '')));
    if (preg_match(
      '/^(?<amount>\d+)\s+(?<unit>second|seconds|minute|minutes|hour|hours)$/',
      $duration,
      $match
    ) === 1) {
      $unit_seconds = str_starts_with($match['unit'], 'hour')
        ? 3600
        : (str_starts_with($match['unit'], 'minute') ? 60 : 1);
      $seconds = max(
        $seconds,
        (int) $match['amount'] * $unit_seconds
      );
    }
    return $seconds > 0 ? time() + $seconds : NULL;
  }

  /**
   * Normalize cast targets into the durable sustained-spell target contract.
   *
   * @param array<int, array<string,mixed>> $selected
   * @param array<int, string> $target_refs
   *
   * @return array<int, array<string,mixed>>
   */
  private function normalizeSustainedTargetSet(
    array $selected,
    array $target_refs
  ): array {
    if ($selected !== []) {
      return $selected;
    }
    return array_values(array_map(
      static fn(string $target_ref): array => [
        'scope' => 'participant',
        'id' => $target_ref,
        'entity_ref' => $target_ref,
      ],
      array_filter(
        array_map('strval', $target_refs),
        static fn(string $target_ref): bool =>
          trim($target_ref) !== ''
      )
    ));
  }

  /**
   * Validate and normalize explicit ally/enemy relationship target roles.
   *
   * @param array<string, mixed> $spell
   * @param array<string, mixed> $encounter
   * @param array<string, mixed> $actor
   * @param array<int, mixed> $selected
   *
   * @return array<int, array<string,mixed>>|string
   */
  private function resolveSpellRoleTargets(
    array $spell,
    array $encounter,
    array $actor,
    array $selected
  ): array|string {
    $policy = is_array($spell['target_selection_policy'] ?? NULL)
      ? $spell['target_selection_policy']
      : [];
    $roles = array_values(array_filter(
      (array) ($policy['roles'] ?? []),
      'is_array'
    ));
    if ($roles === []) {
      return [];
    }
    $actor_team = strtolower((string) ($actor['team'] ?? ''));
    $normalized = [];
    $counts = [];
    foreach ($selected as $entry) {
      if (!is_array($entry)) {
        return 'Spell target-role selection must use structured targets.';
      }
      $role = strtolower(trim((string) (
        $entry['target_role']
        ?? $entry['role']
        ?? ''
      )));
      $id = trim((string) (
        $entry['target_ref']
        ?? $entry['target_entity_id']
        ?? $entry['id']
        ?? ''
      ));
      if ($role === '' || $id === '') {
        return 'Spell target-role selection requires a role and target ref.';
      }
      $role_contract = NULL;
      foreach ($roles as $candidate) {
        if (strtolower((string) ($candidate['id'] ?? '')) === $role) {
          $role_contract = $candidate;
          break;
        }
      }
      if (!is_array($role_contract)) {
        return sprintf("Spell does not allow target role '%s'.", $role);
      }
      $participant = $this->findEncounterParticipantByEntityId(
        $encounter,
        $id
      );
      if (!is_array($participant)) {
        return sprintf("Target '%s' is not present in the encounter.", $id);
      }
      $target_team = strtolower((string) (
        $participant['team'] ?? ''
      ));
      $is_ally = $actor_team !== ''
        && $target_team === $actor_team;
      $is_enemy = $actor_team !== ''
        && $target_team !== ''
        && $target_team !== $actor_team;
      if (($role === 'ally' && !$is_ally)
        || ($role === 'enemy' && !$is_enemy)) {
        return sprintf(
          "Target '%s' does not satisfy the '%s' role.",
          $id,
          $role
        );
      }
      $relationship = strtolower(trim((string) (
        $role_contract['relationship'] ?? ''
      )));
      if ($relationship !== '') {
        $participant_entity = json_decode((string) (
          $participant['entity_ref'] ?? '{}'
        ), TRUE);
        $actor_entity = json_decode((string) (
          $actor['entity_ref'] ?? '{}'
        ), TRUE);
        if ($relationship === 'owned_by_actor') {
          $actor_refs = array_values(array_filter(array_map(
            'strval',
            [
              $actor['entity_id'] ?? '',
              $actor['character_id'] ?? '',
              is_array($actor_entity)
                ? ($actor_entity['character_id'] ?? '')
                : '',
              is_array($actor_entity)
                ? ($actor_entity['entity_id'] ?? '')
                : '',
            ]
          )));
          $metadata = is_array($participant_entity['metadata'] ?? NULL)
            ? $participant_entity['metadata']
            : [];
          $owner_refs = array_values(array_filter(array_map(
            'strval',
            [
              $participant_entity['owner_character_id'] ?? '',
              $participant_entity['owner_id'] ?? '',
              $metadata['owner_character_id'] ?? '',
              $metadata['owner_id'] ?? '',
            ]
          )));
          if (array_intersect($actor_refs, $owner_refs) === []) {
            return sprintf(
              "Target '%s' is not owned by the casting actor.",
              $id
            );
          }
        }
        else {
          return sprintf(
            "Spell role '%s' uses unsupported relationship '%s'.",
            $role,
            $relationship
          );
        }
      }
      $required_trait = strtolower(trim((string) (
        $role_contract['required_trait'] ?? ''
      )));
      $required_traits_any = array_values(array_filter(array_map(
        'strtolower',
        array_map('strval', (array) (
          $role_contract['required_traits_any'] ?? []
        ))
      )));
      if ($required_trait !== ''
        || $required_traits_any !== []) {
        $target_entity = json_decode((string) (
          $participant['entity_ref'] ?? '{}'
        ), TRUE);
        $traits = array_map(
          'strtolower',
          array_map('strval', (array) (
            is_array($target_entity)
              ? ($target_entity['traits'] ?? [])
              : []
          ))
        );
        if (($required_trait !== ''
            && !in_array($required_trait, $traits, TRUE))
          || ($required_traits_any !== []
            && array_intersect(
              $required_traits_any,
              $traits
            ) === [])) {
          return sprintf(
            "Target '%s' does not have a required role trait (%s).",
            $id,
            $required_trait !== ''
              ? $required_trait
              : implode(', ', $required_traits_any)
          );
        }
      }
      $counts[$role] = (int) ($counts[$role] ?? 0) + 1;
      $normalized[] = [
        'scope' => 'participant',
        'id' => $id,
        'entity_ref' => $id,
        'participant_id' => (int) ($participant['id'] ?? 0),
        'target_role' => $role,
      ];
    }
    foreach ($roles as $role) {
      $id = strtolower((string) ($role['id'] ?? ''));
      $minimum = max(0, (int) ($role['minimum'] ?? 1));
      $maximum = max(
        $minimum,
        (int) ($role['maximum'] ?? $minimum)
      );
      $count = (int) ($counts[$id] ?? 0);
      if ($count < $minimum || $count > $maximum) {
        return sprintf(
          "Spell role '%s' requires %d to %d targets; received %d.",
          $id,
          $minimum,
          $maximum,
          $count
        );
      }
    }
    return $normalized;
  }

  /**
   * Materialize rank-specific target cardinality without a separate spell path.
   *
   * @param array<string, mixed> $spell
   *
   * @return array<string, mixed>
   */
  private function resolveTargetSelectionPolicyForRank(
    array $spell,
    int $cast_rank
  ): array {
    $policy = is_array($spell['target_selection_policy'] ?? NULL)
      ? $spell['target_selection_policy']
      : [];
    foreach ((array) ($policy['rank_overrides'] ?? []) as $override) {
      if (!is_array($override)
        || $cast_rank < (int) ($override['minimum_rank'] ?? 0)) {
        continue;
      }
      foreach (['minimum', 'maximum', 'mode'] as $field) {
        if (array_key_exists($field, $override)) {
          $policy[$field] = $override[$field];
        }
      }
      if (!empty($override['unlimited'])) {
        $policy['unlimited'] = TRUE;
        unset($policy['maximum']);
      }
    }
    return $policy;
  }

  /**
   * Apply a sustained spell's repeatable campaign-object mutation.
   */
  public function sustainCanonicalSpellEffects(
    int $encounter_id,
    string $source_actor_id,
    array $sustained,
    array $params,
    array $dungeon_data,
    int $campaign_id
  ): array {
    $spell_id = trim((string) ($params['spell_id'] ?? ''));
    if ($spell_id === '') {
      throw new \InvalidArgumentException(
        'Sustained spell mutation requires params.spell_id.'
      );
    }
    $spell = $this->spellCatalog->getSpell($spell_id);
    if (!is_array($spell)) {
      throw new \InvalidArgumentException(
        "Sustained spell '{$spell_id}' is not in the canonical registry."
      );
    }
    $target_set = (array) ($sustained['target_set'] ?? []);
    if ($target_set === []) {
      throw new \InvalidArgumentException(
        "Sustained spell '{$spell_id}' has no canonical target set."
      );
    }
    $runtime_context = array_replace(
      (array) ($sustained['runtime_context'] ?? []),
      is_array($params['spell_runtime_context'] ?? NULL)
        ? $params['spell_runtime_context']
        : [],
      ['dungeon_data' => $dungeon_data]
    );
    $runtime_context['is_sustain_spell'] = TRUE;
    if (is_array($params['target_hex'] ?? NULL)) {
      $runtime_context['destination_hex'] = $params['target_hex'];
      $runtime_context['destination_room_id'] = (string) (
        $params['target_room_id']
        ?? $dungeon_data['active_room_id']
        ?? $dungeon_data['current_room_id']
        ?? ''
      );
    }
    $resolution = $this->resolveCanonicalSpellEffects(
      $encounter_id,
      $source_actor_id,
      [],
      $spell_id,
      (string) ($spell['name'] ?? $spell_id),
      (int) ($sustained['cast_rank'] ?? 1),
      1,
      NULL,
      (int) ($params['spellcasting_ability_modifier'] ?? 0),
      NULL,
      $target_set,
      $runtime_context + ['campaign_id' => $campaign_id]
    );
    if (empty($resolution['error'])) {
      $resolution['summary'] =
        $this->buildSpellObjectMutationSummary(
          (string) ($spell['name'] ?? $spell_id),
          (array) ($resolution['mutations'] ?? [])
        );
    }
    return $resolution;
  }

  /**
   * End canonical target effects owned by a sustained spell cast.
   *
   * @param array<string, mixed> $sustained
   *
   * @return array<string, array<string, int>>
   */
  public function dismissCanonicalSpellEffects(array $sustained): array {
    $definitions = array_values(array_filter(array_map(
      'strval',
      (array) ($sustained['effect_definition_ids'] ?? [])
    )));
    $expired = [];
    if ($definitions !== []) {
      if ($this->combatEffectModifier === NULL) {
        throw new \RuntimeException(
          'Sustained effect dismissal requires the shared effect consumer.'
        );
      }
      foreach ((array) ($sustained['target_set'] ?? []) as $target) {
        if (!is_array($target)) {
          continue;
        }
        $scope = strtolower(trim((string) (
          $target['scope'] ?? 'participant'
        )));
        $id = trim((string) (
          $target['id'] ?? $target['entity_ref'] ?? ''
        ));
        if ($id === '') {
          throw new \RuntimeException(
            'Sustained effect dismissal found a target without an id.'
          );
        }
        $expired[$scope . ':' . $id] =
          $this->combatEffectModifier->expireTargetEffects(
            $scope,
            $id,
            $definitions
          );
      }
    }
    $summon_contracts = array_values(array_filter(
      (array) ($sustained['summon_contracts'] ?? []),
      'is_array'
    ));
    if ($summon_contracts !== []) {
      if ($this->summonedCreatures === NULL) {
        throw new \RuntimeException(
          'Sustained summon dismissal requires SummonedCreatureService.'
        );
      }
      $runtime = (array) ($sustained['runtime_context'] ?? []);
      $campaign_id = (int) ($runtime['campaign_id'] ?? 0);
      $encounter_id = (int) ($runtime['encounter_id'] ?? 0);
      $source_actor_id = trim((string) (
        $sustained['source_actor_id'] ?? $runtime['actor_id'] ?? ''
      ));
      foreach ($summon_contracts as $contract) {
        $source_definition = strtolower(trim((string) (
          $contract['source_definition'] ?? ''
        )));
        $expired['summon:' . $source_definition] =
          $this->summonedCreatures->dismissForCast(
            $campaign_id,
            $encounter_id,
            $source_actor_id,
            $source_definition
          );
      }
    }
    foreach (array_values(array_filter(
      (array) ($sustained['cache_contracts'] ?? []),
      'is_array'
    )) as $contract) {
      if ($this->cachedActors === NULL) {
        throw new \RuntimeException(
          'Cached actor restoration requires CachedActorPlacementService.'
        );
      }
      foreach (array_values(array_filter(
        (array) ($sustained['item_dismantle_contracts'] ?? []),
        'is_array'
      )) as $contract) {
        if ($this->dismantledItems === NULL) {
          throw new \RuntimeException(
            'Dismantled item restoration requires DismantledItemService.'
          );
        }
        $runtime = (array) ($sustained['runtime_context'] ?? []);
        $source_actor_id = trim((string) (
          $sustained['source_actor_id'] ?? $runtime['actor_id'] ?? ''
        ));
        $expired['dismantle:' . (string) (
          $contract['source_definition'] ?? ''
        )] = $this->dismantledItems->restore(
          (int) ($runtime['campaign_id'] ?? 0),
          $source_actor_id,
          (string) ($contract['source_definition'] ?? '')
        );
      }
      $runtime = (array) ($sustained['runtime_context'] ?? []);
      $source_actor_id = trim((string) (
        $sustained['source_actor_id'] ?? $runtime['actor_id'] ?? ''
      ));
      $expired['cache:' . (string) (
        $contract['source_definition'] ?? ''
      )] = $this->cachedActors->restore(
        (int) ($runtime['campaign_id'] ?? 0),
        (int) ($runtime['encounter_id'] ?? 0),
        $source_actor_id,
        (string) ($contract['source_definition'] ?? '')
      );
    }
    return $expired;
  }

  private function resolveSustainedMaximumRounds(
    string $duration
  ): ?int {
    $duration = strtolower(trim($duration));
    if (preg_match('/sustained up to\s+(\d+)\s+minute/', $duration, $match) === 1) {
      return max(1, (int) $match[1] * 10);
    }
    if (preg_match('/sustained up to\s+(\d+)\s+round/', $duration, $match) === 1) {
      return max(1, (int) $match[1]);
    }
    return NULL;
  }

  private function buildSpellObjectMutationSummary(
    string $spell_name,
    array $target_results
  ): string {
    $messages = [];
    foreach ($target_results as $target_result) {
      foreach ((array) ($target_result['mutations'] ?? []) as $mutation) {
        if (($mutation['kind'] ?? '') === 'inspect') {
          $item = (string) ($mutation['item_instance_id'] ?? 'item');
          $school = (string) ($mutation['school'] ?? 'magical');
          $article = str_contains('aeiou', strtolower(substr($school, 0, 1)))
            ? 'an'
            : 'a';
          $messages[] = !empty($mutation['magical'])
            ? sprintf(
              'Read Aura found %s %s aura on %s.',
              $article,
              $school,
              $item
            )
            : sprintf(
              'Read Aura found no magic on %s.',
              $item
            );
          continue;
        }
        if (($mutation['kind'] ?? '') !== 'movement') {
          continue;
        }
        $hex = $mutation['state']['placement']['hex'] ?? NULL;
        if (!is_array($hex)) {
          continue;
        }
        $messages[] = sprintf(
          '%s moved item %s to hex (%d, %d).',
          $spell_name,
          (string) ($mutation['item_instance_id']
            ?? $target_result['target']['id']
            ?? 'item'),
          (int) ($hex['q'] ?? 0),
          (int) ($hex['r'] ?? 0)
        );
      }
    }
    return implode(' ', $messages);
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
   * Translate map object rows into canonical non-participant spell targets.
   *
   * @param array<int, array<string, mixed>> $targets
   * @param array<string, mixed> $spell
   *
   * @return array<int, array<string, mixed>>
   */
  protected function normalizeNonParticipantSpellTargets(
    array $targets,
    array $spell
  ): array {
    $allowed_scopes = [];
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (!is_array($mutation)) {
        continue;
      }
      foreach ((array) ($mutation['target_scopes'] ?? []) as $scope) {
        $scope = strtolower(trim((string) $scope));
        if ($scope !== '') {
          $allowed_scopes[$scope] = TRUE;
        }
      }
    }
    if ($allowed_scopes === []) {
      return [];
    }
    $normalized = [];
    foreach ($targets as $target) {
      if (!is_array($target)) {
        continue;
      }
      $scope = strtolower(trim((string) (
        $target['target_scope']
        ?? $target['scope']
        ?? $target['target_kind']
        ?? $target['targetKind']
        ?? ''
      )));
      if ($scope === 'entity'
        && !isset($allowed_scopes['participant'])
        && count($allowed_scopes) === 1) {
        $scope = (string) array_key_first($allowed_scopes);
      }
      if (!in_array(
        $scope,
        ['item', 'object', 'hex'],
        TRUE
      ) || !isset($allowed_scopes[$scope])) {
        continue;
      }
      $id = trim((string) (
        $target['target_ref']
        ?? $target['targetRef']
        ?? $target['target_entity_id']
        ?? $target['targetEntityId']
        ?? $target['id']
        ?? ''
      ));
      if ($scope === 'hex') {
        $hex = $target['target_hex'] ?? $target['targetHex'] ?? NULL;
        if (is_array($hex)
          && is_numeric($hex['q'] ?? NULL)
          && is_numeric($hex['r'] ?? NULL)) {
          $id = sprintf(
            '%d:%d',
            (int) $hex['q'],
            (int) $hex['r']
          );
        }
      }
      if ($id !== '') {
        $normalized[] = [
          'scope' => $scope,
          'id' => $id,
        ];
      }
    }
    return $normalized;
  }

  /**
   * Normalize a spell/feat AOE declaration into one shared template contract.
   */
  protected function normalizeAreaTemplate(array $params, array $contract): ?array {
    $selected_shape = strtolower(trim((string) (
      $params['area_shape'] ?? $params['shape'] ?? ''
    )));
    $area_options = is_array($contract['area_options'] ?? NULL)
      ? $contract['area_options']
      : [];
    $selected_option = NULL;
    foreach ($area_options as $option) {
      if (is_array($option)
        && strtolower(trim((string) (
          $option['shape'] ?? $option['type'] ?? ''
        ))) === $selected_shape) {
        $selected_option = $option;
        break;
      }
    }
    if ($area_options !== []
      && $selected_option === NULL
      && count($area_options) === 1
      && is_array($area_options[0])) {
      $selected_option = $area_options[0];
    }
    if ($area_options !== [] && $selected_option === NULL) {
      throw new \RuntimeException(
        'Area shape selection is required and must match a declared spell option.'
      );
    }
    if (is_array($selected_option)) {
      $template = $selected_option;
    }
    elseif (is_array($params['area_template'] ?? NULL)) {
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
        '/(\\d+)\\s*(?:-|\\s)?foot\\s+(burst|cone|cube|double_cube|emanation|line)/i',
        $raw,
        $matches,
        PREG_SET_ORDER
      );
      if ($matches === []) {
        throw new \RuntimeException("Unsupported area template '{$raw}'.");
      }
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
    if (!in_array(
      $shape,
      ['burst', 'cone', 'cube', 'double_cube', 'emanation', 'line'],
      TRUE
    )) {
      throw new \RuntimeException("Unsupported area template shape '{$shape}'.");
    }
    $size_ft = max(0, (int) ($template['size_ft'] ?? $template['radius_feet'] ?? $template['length_feet'] ?? 0));
    if ($size_ft <= 0) {
      throw new \RuntimeException('Area template size must be positive.');
    }
    $origin_hex = NULL;
    foreach ([
      $params['origin_hex'] ?? NULL,
      $params['target_hex'] ?? NULL,
      $template['origin_hex'] ?? NULL,
    ] as $candidate_origin) {
      if (is_array($candidate_origin)) {
        $origin_hex = $candidate_origin;
        break;
      }
    }
    return [
      'shape' => $shape,
      'size_ft' => $size_ft,
      'direction' => trim((string) ($params['direction'] ?? $template['direction'] ?? '')),
      'origin_hex' => $origin_hex,
      'include_origin' => !empty(
        $params['include_origin']
        ?? $template['include_origin']
        ?? $contract['include_origin']
        ?? FALSE
      ),
      'target_filter' => strtolower(trim((string) (
        $params['target_filter']
        ?? $template['target_filter']
        ?? $contract['target_selection_policy']['target_filter']
        ?? 'all'
      ))),
      'requires_terrain_type' => strtolower(trim((string) (
        $template['requires_terrain_type'] ?? ''
      ))),
    ];
  }

  private function requireAreaTerrain(
    array $template,
    array $dungeon_data,
    string $spell_id
  ): void {
    $required = strtolower(trim((string) (
      $template['requires_terrain_type'] ?? ''
    )));
    if ($required === '') {
      return;
    }
    $origin = $template['origin_hex'] ?? NULL;
    if (!is_array($origin)) {
      throw new \RuntimeException(
        "Spell '{$spell_id}' requires a selected area origin."
      );
    }
    $active_room_id = trim((string) (
      $dungeon_data['active_room_id']
      ?? $dungeon_data['current_room_id']
      ?? ''
    ));
    $rooms = (array) ($dungeon_data['rooms'] ?? []);
    $hex = NULL;
    foreach ($rooms as $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_id = (string) ($room['room_id'] ?? $room['id'] ?? '');
      if ($active_room_id !== '' && $room_id !== $active_room_id) {
        continue;
      }
      foreach ((array) (
        $room['hexes']
        ?? $room['_layout_data']['hexes']
        ?? []
      ) as $candidate) {
        if (!is_array($candidate)
          || (int) ($candidate['q'] ?? PHP_INT_MAX)
            !== (int) ($origin['q'] ?? PHP_INT_MAX)
          || (int) ($candidate['r'] ?? PHP_INT_MAX)
            !== (int) ($origin['r'] ?? PHP_INT_MAX)) {
          continue;
        }
        $hex = $candidate;
        break 2;
      }
    }
    if (!is_array($hex)) {
      throw new \RuntimeException(
        "Spell '{$spell_id}' area origin is outside the active room."
      );
    }
    $terrain = strtolower(trim((string) (
      $hex['terrain_type']
      ?? $hex['terrain']
      ?? $hex['tile_type']
      ?? ''
    )));
    if ($terrain === '' || !str_contains($terrain, $required)) {
      throw new \RuntimeException(
        "Spell '{$spell_id}' requires {$required} terrain at the selected origin."
      );
    }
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
    array $template,
    bool $allow_empty = FALSE
  ): array {
    if (!$this->areaResolver) {
      throw new \RuntimeException('Canonical area resolver is unavailable.');
    }
    $participants = (array) ($encounter['participants'] ?? []);
    $origin = is_array($template['origin_hex'] ?? NULL)
      ? $template['origin_hex']
      : NULL;
    if (!is_array($origin)) {
      $actor_h3 = strtolower(trim((string) ($actor['position_h3'] ?? '')));
      $campaign_id = (int) ($encounter['campaign_id'] ?? 0);
      if ($actor_h3 === '' || $campaign_id <= 0) {
        throw new \RuntimeException('Area origin requires canonical campaign H3 placement.');
      }
      $map_id = trim((string) ($encounter['map_id'] ?? ''));
      if ($map_id === '') {
        throw new \RuntimeException('Area origin requires an authoritative encounter map.');
      }
      $native = (new NativeRoomPositionResolver(\Drupal::database()))
        ->findH3(
          $campaign_id,
          $actor_h3,
          [$map_id],
        );
      $origin = ['q' => (int) $native['q'], 'r' => (int) $native['r']];
    }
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
      'double_cube' => $this->areaResolver->resolveDoubleCube(
        $origin,
        (string) $template['direction'],
        $participants
      ),
      'cube' => $this->areaResolver->resolveCube(
        $origin,
        (int) $template['size_ft'],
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
    if ($ids === [] && !$allow_empty) {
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
   * Resolve participant placement H3 from encounter participant payload.
   *
   * @return array{h3_index_res14:string}|null
   */
  protected function resolveParticipantHex(array $participant): ?array {
    $h3 = strtolower(trim((string) ($participant['position_h3'] ?? '')));
    if ($h3 === '') {
      return NULL;
    }
    return ['h3_index_res14' => $h3];
  }

  /**
   * Resolve participant H3 placement to a dungeon presentation hex.
   */
  protected function resolveParticipantPresentationHex(
    array $participant,
    array $dungeon_data
  ): ?array {
    $h3 = strtolower(trim((string) ($participant['position_h3'] ?? '')));
    if ($h3 === '') {
      return NULL;
    }
    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      foreach ((array) ($room['hexes'] ?? $room['_layout_data']['hexes'] ?? []) as $hex) {
        if (!is_array($hex)) {
          continue;
        }
        $candidate_h3 = strtolower(trim((string) (
          $hex['h3_index_res14']
          ?? $hex['h3_index']
          ?? ''
        )));
        if ($candidate_h3 === $h3
          && is_numeric($hex['q'] ?? NULL)
          && is_numeric($hex['r'] ?? NULL)) {
          return [
            'q' => (int) $hex['q'],
            'r' => (int) $hex['r'],
          ];
        }
      }
    }
    return NULL;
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
