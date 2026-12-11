<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Handles game actions during the Exploration phase.
 *
 * Exploration is the default game phase where the player moves freely between
 * rooms, interacts with objects and NPCs, and the AI GM narrates discoveries.
 * Time is tracked in 10-minute intervals. Encounters can trigger when entering
 * rooms or interacting with certain entities.
 *
 * Wraps existing services: entity movement, room chat, room state, quest
 * tracking. Does NOT rewrite them — delegates and coordinates.
 */
class ExplorationPhaseHandler implements MutationContextPhaseHandlerInterface {

  /**
   * AC-003: Maps each exploration activity to its initiative skill.
   * AC-005: Also used when computing surprise (Avoid Notice → Stealth).
   */
  protected const ACTIVITY_INITIATIVE_SKILLS = [
    'avoid_notice'   => 'stealth',
    'defend'         => 'perception',
    'detect_magic'   => 'perception',
    'follow_expert'  => 'perception',
    'hustle'         => 'athletics',
    'investigate'    => 'perception',
    'repeat_spell'   => 'perception',
    'scout'          => 'perception',
    'search'         => 'perception',
    'sense_direction' => 'survival',
  ];

  /**
   * AC-002: Hustle causes fatigue after this many hustle-minutes elapsed.
   */
  protected const HUSTLE_FATIGUE_MINUTES = 10;
  protected const ROOM_ENTRY_MAX_SENSORY_REVEALS = 10;
  protected const ROOM_SENSORY_TIER_ORDER = [
    'smell',
    'sound',
    'taste',
    'touch_texture',
    'atmosphere_mood',
    'stability',
    'air_current',
    'temperature',
    'resonance',
    'pressure',
  ];
  protected const ROOM_ENTRY_NARRATOR_VOICE = 'en-US-Standard-D';
  protected const ROOM_ENTRY_NARRATOR_SPEAKING_RATE = 0.85;
  protected const ROOM_ENTRY_NARRATOR_PITCH = -6.0;
  protected const ROOM_ENTRY_NARRATOR_VOLUME_GAIN_DB = 2.0;
  protected const SEARCH_MODE_EXPLICIT = 'explicit';

  /**
   * How far (ft) a Search reaches from the searcher, stopped by walls.
   */
  public const SEARCH_SCOPE_FEET = 30;
  protected const SEARCH_MODE_AUTOMATIC = 'automatic';
  protected const SEARCH_EXPLICIT_BONUS = 1;
  protected const SEARCH_PASSIVE_BONUS = 0;
  protected const SEARCH_PROFICIENCY_RANK = 0;

  /**
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $database;

  /**
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\RoomChatService
   */
  protected RoomChatService $roomChatService;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\DungeonStateService
   */
  protected DungeonStateService $dungeonStateService;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\CharacterStateService
   */
  protected CharacterStateService $characterStateService;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\NumberGenerationService
   */
  protected NumberGenerationService $numberGenerationService;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\AiGmService
   */
  protected AiGmService $aiGmService;

  /**
   * Narration engine for per-character perception-filtered narration.
   *
   * @var \Drupal\dungeoncrawler_content\Service\NarrationEngine|null
   */
  protected ?NarrationEngine $narrationEngine;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\KnowledgeAcquisitionService
   */
  protected KnowledgeAcquisitionService $knowledgeAcquisition;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\HazardService
   */
  protected HazardService $hazardService;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\MagicItemService
   */
  protected MagicItemService $magicItemService;

  /**
   * @var \Drupal\dungeoncrawler_content\Service\GameplayActionProcessor|null
   */
  protected ?GameplayActionProcessor $gameplayActionProcessor;

  protected ?NavigationService $navigationService;
  protected CampaignClockService $campaignClockService;
  protected ?TextToSpeechIntegrationService $textToSpeechIntegration;
  protected ?FileUrlGeneratorInterface $fileUrlGenerator;
  protected ?QuestTrackerService $questTracker;
  protected StorylineQuestLifecycleService $storylineQuestLifecycleService;
  protected DungeonPayloadStatePersistenceService $dungeonPayloadStatePersistence;
  protected ActionTargetingService $actionTargetingService;
  protected ?PlayerSetupService $playerSetup;
  protected ?CombatEffectModifierService $combatEffectModifier;
  protected ?TransientCampaignItemService $transientCampaignItems;
  protected ?SensoryPerceptionService $sensoryPerception = NULL;
  protected SpellCatalogService $spellCatalog;
  protected ?GmSpellAdjudicationService $gmSpellAdjudication = NULL;

  /**
   * Constructs an ExplorationPhaseHandler.
   */
  public function __construct(
    Connection $database,
    LoggerChannelFactoryInterface $logger_factory,
    RoomChatService $room_chat_service,
    DungeonStateService $dungeon_state_service,
    CharacterStateService $character_state_service,
    NumberGenerationService $number_generation_service,
    AiGmService $ai_gm_service,
    StorylineQuestLifecycleService $storyline_quest_lifecycle_service,
    DungeonPayloadStatePersistenceService $dungeon_payload_state_persistence,
    ?NarrationEngine $narration_engine = NULL,
    ?KnowledgeAcquisitionService $knowledge_acquisition = NULL,
    ?HazardService $hazard_service = NULL,
    ?MagicItemService $magic_item_service = NULL,
    ?GameplayActionProcessor $gameplay_action_processor = NULL,
    ?CampaignClockService $campaign_clock_service = NULL,
    ?TextToSpeechIntegrationService $text_to_speech_integration = NULL,
    ?FileUrlGeneratorInterface $file_url_generator = NULL,
    ?QuestTrackerService $quest_tracker = NULL,
    ?ActionTargetingService $action_targeting_service = NULL,
    ?NavigationService $navigation_service = NULL,
    ?PlayerSetupService $player_setup = NULL,
    ?CombatEffectModifierService $combat_effect_modifier = NULL,
    ?TransientCampaignItemService $transient_campaign_items = NULL,
    ?SensoryPerceptionService $sensory_perception = NULL,
    ?SpellCatalogService $spell_catalog = NULL,
    ?GmSpellAdjudicationService $gm_spell_adjudication = NULL
  ) {
    $this->database = $database;
    $this->logger = $logger_factory->get('dungeoncrawler');
    $this->roomChatService = $room_chat_service;
    $this->dungeonStateService = $dungeon_state_service;
    $this->characterStateService = $character_state_service;
    $this->numberGenerationService = $number_generation_service;
    $this->aiGmService = $ai_gm_service;
    $this->dungeonPayloadStatePersistence = $dungeon_payload_state_persistence;
    $this->narrationEngine = $narration_engine;
    $this->knowledgeAcquisition = $knowledge_acquisition
      ?? new KnowledgeAcquisitionService(
        $database,
        $character_state_service,
        new IdentifyMagicService(new DcAdjustmentService()),
        new LearnASpellService(new DcAdjustmentService()),
        new DcAdjustmentService()
      );
    $this->hazardService = $hazard_service ?? new HazardService($number_generation_service);
    $this->magicItemService = $magic_item_service ?? new MagicItemService($number_generation_service);
    $this->gameplayActionProcessor = $gameplay_action_processor;
    $this->campaignClockService = $campaign_clock_service ?? new CampaignClockService();
    $this->textToSpeechIntegration = $text_to_speech_integration;
    $this->fileUrlGenerator = $file_url_generator;
    $this->actionTargetingService = $action_targeting_service ?? new ActionTargetingService();
    $this->navigationService = $navigation_service;
    $this->playerSetup = $player_setup;
    $this->combatEffectModifier = $combat_effect_modifier;
    $this->transientCampaignItems = $transient_campaign_items;
    $this->sensoryPerception = $sensory_perception
      ?? new SensoryPerceptionService($combat_effect_modifier);
    $this->spellCatalog = $spell_catalog ?? new SpellCatalogService();
    $this->gmSpellAdjudication = $gm_spell_adjudication;
    $this->questTracker = $quest_tracker;
    $this->storylineQuestLifecycleService = $storyline_quest_lifecycle_service;
    if (
      $this->questTracker === NULL
      && \Drupal::hasService('dungeoncrawler_content.quest_tracker')
    ) {
      $candidate = \Drupal::service('dungeoncrawler_content.quest_tracker');
      $this->questTracker = $candidate instanceof QuestTrackerService ? $candidate : NULL;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getPhaseName(): string {
    return 'exploration';
  }

  /**
   * {@inheritdoc}
   */
  public function getLegalIntents(): array {
    return [
      'move',
      'interact',
      'talk',
      'search',
      'transition',
      'set_activity',
      'rest',
      'cast_spell',
      'open_door',
      'open_passage',
      'daily_prepare',
      'treat_wounds',
      'treat_disease',
      // REQ 1591–1594, 2329: Recall Knowledge [1 action, Secret].
      'recall_knowledge',
      // REQ for Occultism/Religion: Decipher Writing, Identify Magic, Learn a Spell.
      'decipher_writing',
      'identify_magic',
      'learn_a_spell',
      // AC-003, AC-005: Prepared spell assignment and Refocus.
      'prepare_spell',
      'refocus',
      // REQ 1591: Acrobatics — Squeeze through tight spaces.
      'squeeze',
      // REQ 1612: Arcana — Borrow an Arcane Spell.
      'borrow_arcane_spell',
      // REQ 1633: Crafting — Repair an item.
      'repair',
      // REQ 1641: Crafting — Identify Alchemy.
      'identify_alchemy',
      // REQ 1660: Deception — Impersonate.
      'impersonate',
      // REQ 1665: Deception — Lie.
      'lie',
      // REQ 1700: Nature — Command an Animal (exploration variant).
      'command_animal',
      // REQ 1706: Performance — Perform (exploration variant).
      'perform',
      // REQ 2384–2388: Disable a Device (hazard-targeting).
      'disable_hazard',
      // REQ 2393–2394: Counteract a magical hazard (exploration phase).
      'counteract_hazard',
      // REQ 2392: Attack a hazard to destroy it.
      'attack_hazard',
      // REQ 2397–2409: Magic item investment.
      'invest_item',
      // REQ 2410–2425: Activate a magic item.
      'activate_item',
      // REQ 2416–2420: Sustain an activation.
      'sustain_activation',
      // REQ 2421–2424: Dismiss an activation.
      'dismiss_activation',
      // REQ 2478–2490: Cast from scroll.
      'cast_from_scroll',
      // REQ 2501–2510: Prepare a staff (daily preparations context).
      'prepare_staff',
      // REQ 2511–2520: Cast from staff.
      'cast_from_staff',
      // REQ 2521–2530: Cast from wand.
      'cast_from_wand',
      // REQ 2531–2535: Overcharge wand.
      'overcharge_wand',
      // REQ 2536–2545: Craft and place snare.
      'craft_snare',
      // REQ 2517: Disable a detected snare (Thievery check).
      'disable_snare',
      // REQ 2546–2548: Affix talisman to item.
      'affix_talisman',
      // REQ 2549: Activate talisman.
      'activate_talisman',
      // REQ 2474–2477: Apply oil.
      'apply_oil',
      // REQ 2455–2467: Etch rune onto item.
      'etch_rune',
      // REQ 2468–2473: Transfer rune between items.
      'transfer_rune',
      // REQ 1730: Sense Direction [Exploration, free] — Survival (Wis).
      'sense_direction',
      // REQ 1733: Cover Tracks [Exploration, Trained] — Survival (Wis).
      'cover_tracks',
      // REQ 1734–1737: Track [Exploration, Trained] — Survival (Wis).
      'track',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function validateIntent(array $intent, array $game_state, array $dungeon_data): array {
    $type = $intent['type'] ?? '';

    if (!in_array($type, $this->getLegalIntents(), TRUE)) {
      return [
        'valid' => FALSE,
        'reason' => "Action '$type' is not legal during exploration phase.",
      ];
    }

    // Validate actor exists.
    $actor_id = $intent['actor'] ?? NULL;
    if ($actor_id && !$this->findEntityInDungeon($actor_id, $dungeon_data)) {
      return [
        'valid' => FALSE,
        'reason' => "Actor entity '$actor_id' not found in dungeon data.",
      ];
    }

    if ($type === 'interact' && isset($dungeon_data['source_dungeon_id'])
      && !in_array($intent['params']['interaction_type'] ?? NULL, ['open_door', 'close_door'], TRUE)) {
      $params = is_array($intent['params'] ?? NULL) ? $intent['params'] : [];
      $target_id = $this->actionTargetingService->normalizeTargetRef(
        is_string($intent['target'] ?? NULL) ? $intent['target'] : NULL,
        $params
      );
      if (ActionTargetingService::findPlacedEntityInActiveRoom($this->database, $dungeon_data, $target_id) === NULL) {
        return [
          'valid' => FALSE,
          'reason' => 'Interaction target is not placed in the active room.',
        ];
      }
    }

    // Published campaign transitions must use the same canonical capabilities
    // that populate the player's navigation menu.
    if ($type === 'transition') {
      $target_room = $intent['params']['target_room_id'] ?? NULL;
      if (!is_string($target_room) || trim($target_room) === '') {
        return [
          'valid' => FALSE,
          'reason' => 'Room transition requires params.target_room_id.',
        ];
      }
      if (isset($dungeon_data['source_dungeon_id'])) {
        if ($this->navigationService === NULL) {
          throw new \LogicException('Published campaign transition requires the navigation service.');
        }
        $target_room = trim($target_room);
        $params = is_array($intent['params'] ?? NULL) ? $intent['params'] : [];
        $from_room = trim((string) ($dungeon_data['active_room_id'] ?? ''));
        $capability = $this->navigationService->resolveRequestedCapability(
          $dungeon_data,
          $from_room,
          isset($params['connection_id']) && is_string($params['connection_id']) ? $params['connection_id'] : NULL,
          is_array($params['target_hex'] ?? NULL) ? $params['target_hex'] : NULL,
        );
        if ($from_room === '' || $capability === NULL || ($capability['target_room_id'] ?? NULL) !== $target_room
          || $this->findRoomInDungeon($target_room, $dungeon_data) === NULL) {
          return ['valid' => FALSE, 'reason' => "Room '$target_room' is not reachable from the active room."];
        }
        if (empty($capability['available']) || empty($capability['is_discovered'])) {
          return ['valid' => FALSE, 'reason' => sprintf(
            "Room '%s' is not available for transition: %s.",
            $target_room,
            (string) ($capability['blocked_reason'] ?? 'undiscovered'),
          )];
        }
      }
    }

    return ['valid' => TRUE, 'reason' => NULL];
  }

  /**
   * {@inheritdoc}
   */
  public function processIntentWithMutationContext(
    array $intent,
    RuntimeMutationExecutionContext $mutation_context,
    int $campaign_id
  ): array {
    $game_state =& $mutation_context->gameState;
    $dungeon_data =& $mutation_context->dungeonData;
    return $this->processIntent($intent, $game_state, $dungeon_data, $campaign_id);
  }

  /**
   * {@inheritdoc}
   */
  public function processIntent(array $intent, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $pre_slice_fingerprints = $this->computeRuntimeSliceFingerprints($dungeon_data);
    $type = $intent['type'] ?? '';
    $actor_id = $intent['actor'] ?? NULL;
    $target_id = is_scalar($intent['target'] ?? NULL) ? trim((string) $intent['target']) : NULL;
    $target_id = $target_id !== '' ? $target_id : NULL;
    $params = $intent['params'] ?? [];
    $normalized_target_refs = $this->actionTargetingService->normalizeTargetRefs($target_id, $params);
    if ($normalized_target_refs !== []) {
      $params['selected_targets'] = $normalized_target_refs;
      $target_id = $normalized_target_refs[0] ?? $target_id;
    }

    $result = [];
    $mutations = [];
    $events = [];
    $phase_transition = NULL;
    $narration = NULL;
    $mechanical_result = NULL;

    switch ($type) {

      case 'move':
        $result = $this->processMove($actor_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mutations = $result['mutations'] ?? [];
        if (!empty($result['encounter_contacts'])) {
          $contact_names = array_values(array_filter(array_map(
            static fn(array $contact): string => (string) ($contact['name'] ?? $contact['entity_ref'] ?? ''),
            $result['encounter_contacts'],
          )));
          $phase_transition = [
            'from' => 'exploration',
            'to' => 'encounter',
            'reason' => $contact_names !== []
              ? 'Sensory contact: ' . implode(', ', $contact_names) . '. Resolve the encounter by talking or engaging in combat.'
              : 'Sensory contact detected. Resolve the encounter by talking or engaging in combat.',
            'encounter_context' => [
              'trigger' => 'sensory_contact',
              'sensory_contacts' => $result['encounter_contacts'],
              'participants' => array_map(
                static fn(array $contact): array => [
                  'entity_ref' => (string) ($contact['entity_ref'] ?? ''),
                  'name' => (string) ($contact['name'] ?? ''),
                  'detected_state' => (string) ($contact['detected_state'] ?? 'observed'),
                ],
                $result['encounter_contacts'],
              ),
            ],
          ];
        }
        $this->advanceExplorationTime($game_state, 1, $this->buildTimeEffectContext($actor_id, $params, 'move'));
        $events[] = GameEventLogger::buildEvent('move', 'exploration', $actor_id, [
          'from' => $params['from_hex'] ?? NULL,
          'to' => $params['to_hex'] ?? NULL,
        ]);
        break;

      case 'interact':
        $result = $this->processInteract($actor_id, $target_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mutations = $result['mutations'] ?? [];
        $events[] = GameEventLogger::buildEvent('interact', 'exploration', $actor_id, [
          'target' => $target_id,
          'interaction' => $params['interaction_type'] ?? 'generic',
        ], NULL, $target_id);

        // Queue interaction for narration.
        $actor_entity = $this->findEntityInDungeon($actor_id, $dungeon_data);
        $this->queueNarrationEvent($campaign_id, $dungeon_data, [
          'type' => 'action',
          'speaker' => $actor_entity['name'] ?? $actor_id,
          'speaker_type' => 'player',
          'speaker_ref' => $actor_id,
          'content' => sprintf('%s interacts with %s (%s).', $actor_entity['name'] ?? $actor_id, $target_id, $params['interaction_type'] ?? 'generic'),
          'visibility' => 'public',
        ]);
        break;

      case 'talk':
        $result = $this->processTalk($actor_id, $target_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mutations = $result['mutations'] ?? [];
        $narration = $result['narration'] ?? NULL;
        $events[] = GameEventLogger::buildEvent('talk', 'exploration', $actor_id, [
          'target' => $target_id,
          'message' => $params['message'] ?? '',
        ], $narration, $target_id);
        break;

      case 'search':
        $result = $this->processSearch($actor_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mechanical_result = $result;
        $mutations = $result['mutations'] ?? [];
        $narration = $result['narration'] ?? NULL;
        // Searching advances time by 10 minutes.
        $this->advanceExplorationTime($game_state, 10, $this->buildTimeEffectContext($actor_id, $params, 'search'));
        $public_discoveries = $this->buildPublicSearchDiscoveries($result['discoveries'] ?? []);
        if ($public_discoveries !== [] || (is_string($narration) && trim($narration) !== '')) {
          $events[] = GameEventLogger::buildEvent('search', 'exploration', $actor_id, [
            'discoveries' => $public_discoveries,
          ], $narration);
        }
        $result = $this->buildPublicSearchResult($result);
        break;

      case 'transition':
        $result = $this->processRoomTransition($actor_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mutations = $result['mutations'] ?? [];
        $narration = $result['narration'] ?? NULL;
        // Room transition advances time.
        $this->advanceExplorationTime($game_state, 10, $this->buildTimeEffectContext($actor_id, $params, 'transition'));

        $target_room_id = $params['target_room_id'] ?? NULL;
        $room_data = $this->findRoomInDungeon($target_room_id, $dungeon_data);
        $room_entry_audio = NULL;
        $first_visit = TRUE;
        if ($room_data) {
          $first_visit = $this->isFirstVisit($target_room_id, $dungeon_data);
          $narration = $this->buildDeterministicRoomEntryNarration($room_data);
          if (!empty($result['sensory_narration'])) {
            $narration = $narration
              ? trim($narration . ' ' . $result['sensory_narration'])
              : $result['sensory_narration'];
          }
          if ($first_visit) {
            $room_entry_audio = $this->buildRoomEntryNarrationAudio($room_data, $narration);
          }
        }

        $room_entered_data = [
          'from_room' => $game_state['exploration']['previous_room'] ?? NULL,
          'to_room' => $target_room_id,
        ];
        if (!empty($result['sensory_reveals'])) {
          $room_entered_data['sensory_reveals'] = $result['sensory_reveals'];
        }
        if ($room_entry_audio) {
          $room_entered_data += $room_entry_audio;
        }
        $events[] = GameEventLogger::buildEvent('room_entered', 'exploration', $actor_id, $room_entered_data, $narration);

        // Queue room entry for perception-filtered narration.
        $this->queueNarrationEvent($campaign_id, $dungeon_data, [
          'type' => 'action',
          'speaker' => 'GM',
          'speaker_type' => 'gm',
          'speaker_ref' => '',
          'content' => sprintf('The party enters %s.', $room_data['name'] ?? $target_room_id),
          'visibility' => 'public',
          'mechanical_data' => [
            'from_room' => $game_state['exploration']['previous_room'] ?? NULL,
            'to_room' => $target_room_id,
            'first_visit' => $first_visit ?? TRUE,
          ],
        ], $target_room_id);

        // Check for encounter trigger on room entry.
        $encounter_check = $this->checkEncounterTrigger($params['target_room_id'] ?? '', $dungeon_data, $game_state);
        if ($encounter_check['should_trigger']) {
          // AC-001/AC-005: Transition sets time_unit to rounds; snapshot activity skills.
          $game_state['exploration']['time_unit'] = 'rounds';
          $encounter_ctx = $encounter_check['encounter_context'] ?? [];
          $encounter_ctx['initiative_skills'] = $encounter_check['initiative_skills'] ?? [];
          $encounter_ctx['surprised_enemies'] = $encounter_check['surprised_enemies'] ?? [];
          // Deactivate exploration activities when combat begins.
          $game_state['exploration']['pre_encounter_activities'] = $game_state['exploration']['character_activities'] ?? [];
          $game_state['exploration']['character_activities'] = [];
          $phase_transition = [
            'from' => 'exploration',
            'to' => 'encounter',
            'reason' => $encounter_check['reason'] ?? 'Hostile creatures detected!',
            'encounter_context' => $encounter_ctx,
          ];
          $events[] = GameEventLogger::buildEvent('encounter_triggered', 'exploration', $actor_id, [
            'room_id' => $params['target_room_id'],
            'reason' => $encounter_check['reason'],
          ]);

          // Queue encounter trigger event.
          $this->queueNarrationEvent($campaign_id, $dungeon_data, [
            'type' => 'action',
            'speaker' => 'GM',
            'speaker_type' => 'gm',
            'speaker_ref' => '',
            'content' => $encounter_check['reason'] ?? 'Hostile creatures detected!',
            'visibility' => 'public',
          ], $target_room_id);
        }
        break;

      case 'set_activity':
        // REQ 2292-2300: Set a character's exploration activity (persists each move).
        $activity = $params['activity'] ?? 'search';
        $legal_activities = [
          'avoid_notice', 'defend', 'detect_magic', 'follow_expert',
          'hustle', 'scout', 'investigate', 'repeat_spell', 'search',
          'sense_direction',
        ];
        if (!in_array($activity, $legal_activities, TRUE)) {
          return [
            'success' => FALSE,
            'result' => ['error' => "Unknown exploration activity: $activity"],
            'mutations' => [],
            'events' => [],
            'phase_transition' => NULL,
            'narration' => NULL,
          ];
        }
        $game_state['exploration']['character_activities'][$actor_id] = $activity;
        $result = ['activity' => $activity];
        $events[] = GameEventLogger::buildEvent('set_activity', 'exploration', $actor_id, [
          'activity' => $activity,
        ]);
        break;

      case 'rest':
        $result = $this->processRest($actor_id, $params, $game_state, $dungeon_data, $campaign_id);
        if (!empty($result['error'])) {
          return [
            'success' => FALSE, 'result' => $result, 'mutations' => [],
            'events' => [], 'phase_transition' => NULL, 'narration' => NULL,
          ];
        }
        $mutations = $result['mutations'] ?? [];
        // Short rest advances 10 minutes, long rest transitions to downtime.
        $rest_type = $params['rest_type'] ?? 'short';
        if ($rest_type === 'long') {
          $phase_transition = [
            'from' => 'exploration',
            'to' => 'downtime',
            'reason' => 'Long rest initiated.',
            'context' => ['rest_type' => 'long'],
          ];
        }
        else {
          $this->advanceExplorationTime($game_state, 10, $this->buildTimeEffectContext($actor_id, $params, 'rest'));
        }
        $events[] = GameEventLogger::buildEvent('rest', 'exploration', $actor_id, [
          'rest_type' => $rest_type,
        ]);
        break;

      case 'open_door':
      case 'open_passage':
        $result = $this->processOpenPassage($actor_id, $target_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mutations = $result['mutations'] ?? [];
        $events[] = GameEventLogger::buildEvent($type, 'exploration', $actor_id, [
          'target' => $target_id,
        ], NULL, $target_id);
        break;

      case 'cast_spell':
        $result = $this->processCastSpell($actor_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mutations = $result['mutations'] ?? [];
        $narration = $result['narration'] ?? NULL;
        $events[] = GameEventLogger::buildEvent('cast_spell', 'exploration', $actor_id, [
          'spell' => $params['spell_name'] ?? 'unknown',
        ], $narration);

        // Queue spell cast for narration.
        $actor_entity = $this->findEntityInDungeon($actor_id, $dungeon_data);
        $this->queueNarrationEvent($campaign_id, $dungeon_data, [
          'type' => 'action',
          'speaker' => $actor_entity['name'] ?? $actor_id,
          'speaker_type' => 'player',
          'speaker_ref' => $actor_id,
          'content' => sprintf('%s casts %s.', $actor_entity['name'] ?? $actor_id, $params['spell_name'] ?? 'a spell'),
          'visibility' => 'public',
          'mechanical_data' => [
            'spell_name' => $params['spell_name'] ?? 'unknown',
            'spell_level' => $params['spell_level'] ?? NULL,
          ],
        ]);
        break;

      case 'daily_prepare':
        // REQ 2304-2305: Daily preparation — prepare spells, channel focus, etc.
        // Takes 1 hour. Restores focus points and marks daily abilities as ready.
        $result = $this->processDailyPrepare($actor_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mutations = $result['mutations'] ?? [];
        $events[] = GameEventLogger::buildEvent('daily_prepare', 'exploration', $actor_id, [
          'prepared' => $result['prepared'] ?? [],
        ]);
        break;

      // -----------------------------------------------------------------------
      // REQ 1553–1563: Treat Wounds [Exploration, 10 min, Trained, healer's tools]
      // -----------------------------------------------------------------------
      case 'treat_wounds': {
        $result = $this->processTreatWounds($actor_id, $target_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mutations = $result['mutations'] ?? [];
        $this->advanceExplorationTime($game_state, 10, $this->buildTimeEffectContext($actor_id, $params, 'treat_wounds'));
        $events[] = GameEventLogger::buildEvent('treat_wounds', 'exploration', $actor_id, [
          'target' => $target_id,
          'degree' => $result['degree'] ?? NULL,
          'healed' => $result['healed'] ?? 0,
        ], NULL, $target_id);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1563–1568: Treat Disease [Downtime, 8 hrs, Trained, healer's tools]
      // -----------------------------------------------------------------------
      case 'treat_disease': {
        $result = $this->processTreatDisease($actor_id, $target_id, $params, $game_state, $dungeon_data, $campaign_id);
        $mutations = $result['mutations'] ?? [];
        // 8 hours of effort is tracked; downtime phase handles the rest period.
        $events[] = GameEventLogger::buildEvent('treat_disease', 'exploration', $actor_id, [
          'target' => $target_id,
          'degree' => $result['degree'] ?? NULL,
          'upgraded' => $result['upgraded'] ?? FALSE,
        ], NULL, $target_id);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1591–1594, 2329: Recall Knowledge [1 action, Secret]
      // -----------------------------------------------------------------------
      case 'recall_knowledge': {
        // Use provided DC or compute via RecallKnowledgeService.
        if (!empty($params['dc'])) {
          $dc_rk = (int) $params['dc'];
        }
        else {
          $rk_svc = new RecallKnowledgeService(new DcAdjustmentService());
          $dc_result_rk = $rk_svc->computeDc(
            $params['subject_type'] ?? 'general',
            (int) ($params['level'] ?? 0),
            $params['rarity'] ?? 'common',
            (int) ($params['spell_rank'] ?? 0),
            $params['availability'] ?? 'trained'
          );
          $dc_rk = $dc_result_rk['dc'];
        }

        $skill_used_rk = $params['skill_used'] ?? 'arcana';
        $skill_bonus_rk = (int) ($params['skill_bonus'] ?? 0);

        // REQ 2329: Block re-attempts on same target until new info is found.
        $attempt_key_rk = $actor_id . ':' . ($target_id ?? 'general');
        if (!empty($game_state['recall_knowledge_attempts'][$attempt_key_rk])) {
          return ['success' => FALSE, 'result' => ['error' => 'Cannot re-attempt Recall Knowledge on the same target without new information.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $game_state['recall_knowledge_attempts'][$attempt_key_rk] = TRUE;

        $d20_rk = $this->numberGenerationService->rollPathfinderDie(20);
        $total_rk = $d20_rk + $skill_bonus_rk;
        $degree_rk = $this->calculateDegreeOfSuccess($total_rk, $dc_rk, $d20_rk);

        $outcome_rk = RecallKnowledgeService::resolveOutcome(
          $degree_rk,
          $params,
          $actor_id !== NULL && $this->characterStateService->getFeatOverrides((string) $actor_id, 'recall_knowledge') !== []
        );
        $player_msg_rk = $outcome_rk['player_facing_message'];
        $info_rk = $outcome_rk['info'];
        $bonus_rk = $outcome_rk['bonus_detail'];

        $result = [
          'degree' => $degree_rk,
          'skill_used' => $skill_used_rk,
          'dc' => $dc_rk,
          'd20' => $d20_rk,
          'total' => $total_rk,
          'player_facing_message' => $player_msg_rk,
          'info' => $info_rk,
          'bonus_detail' => $bonus_rk,
          'dubious_knowledge' => $outcome_rk['dubious'],
          'secret' => TRUE,
        ];
        $events[] = GameEventLogger::buildEvent('recall_knowledge', 'exploration', $actor_id, ['skill_used' => $skill_used_rk, 'degree' => $degree_rk], NULL, $target_id);
        break;
      }

      // -----------------------------------------------------------------------
      // Decipher Writing [Exploration, Secret, Trained] (dc-cr-decipher-identify-learn)
      // Skills: Arcana (arcane/esoteric), Occultism (metaphysical/occult),
      //         Religion (religious/divine), Society (coded/legal/historical).
      // Timing: 1 min/page standard; 60 min/page for ciphers.
      // Degrees: Crit Success = full meaning; Success = true meaning (coded = summary);
      //          Failure = blocked + –2 circumstance retry penalty; Crit Fail = false.
      // -----------------------------------------------------------------------
      case 'decipher_writing': {
        $dw_params = array_merge($params, [
          'text_id'       => $target_id ?? ($params['text_id'] ?? 'text_unknown'),
          'skill_used'    => $params['skill_used'] ?? 'society',
          'skill_bonus'   => (int) ($params['skill_bonus'] ?? 0),
        ]);
        $result_dw = $this->knowledgeAcquisition->processDecipherWriting(
          (string) $actor_id, $dw_params
        );
        $this->advanceExplorationTime($game_state, $result_dw['time_cost_minutes'] ?? 1, $this->buildTimeEffectContext($actor_id, $params, 'decipher_writing'));
        $result = $result_dw;
        $events[] = GameEventLogger::buildEvent(
          'decipher_writing', 'exploration', $actor_id,
          ['degree' => $result_dw['degree'], 'skill_used' => $result_dw['skill_used'] ?? NULL, 'is_false' => $result_dw['is_false']],
          NULL, $target_id
        );
        break;
      }

      // -----------------------------------------------------------------------
      // Identify Magic [Exploration, Trained] (dc-cr-decipher-identify-learn)
      // Skills: Arcana (arcane), Nature (primal), Occultism (occult), Religion (divine).
      // Wrong-tradition: +5 DC penalty (not blocked).
      // Degrees: Crit Success = full ID + bonus fact; Success = full ID;
      //          Failure = 1-day block same item; Crit Fail = false ID (secret).
      // -----------------------------------------------------------------------
      case 'identify_magic': {
        $im_params = array_merge($params, [
          'item_id'     => $target_id ?? ($params['item_id'] ?? 'item_unknown'),
          'skill_used'  => $params['skill_used'] ?? 'arcana',
          'skill_bonus' => (int) ($params['skill_bonus'] ?? 0),
        ]);
        $result_im = $this->knowledgeAcquisition->processIdentifyMagic(
          (string) $actor_id, $im_params
        );
        $this->advanceExplorationTime($game_state, $result_im['time_cost_minutes'] ?? 10, $this->buildTimeEffectContext($actor_id, $params, 'identify_magic'));
        $result = $result_im;
        $events[] = GameEventLogger::buildEvent(
          'identify_magic', 'exploration', $actor_id,
          ['degree' => $result_im['degree'], 'tradition_match' => $result_im['tradition_match'] ?? TRUE, 'is_false' => $result_im['is_false'] ?? FALSE],
          NULL, $target_id
        );
        break;
      }

      // -----------------------------------------------------------------------
      // Learn a Spell [Exploration, Trained] (dc-cr-decipher-identify-learn)
      // Cost: spell_rank × 10 gp (deducted immediately; refunded on Failure).
      // Degrees: Crit Success = learn + refund 50%; Success = learn;
      //          Failure = NOT learned, NO cost; Crit Fail = not learned + cost lost.
      // -----------------------------------------------------------------------
      case 'learn_a_spell': {
        $las_actor_entity = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
        $las_entity_val   = $las_actor_entity ?: [];
        $las_params = array_merge($params, [
          'spell_id'    => $target_id ?? ($params['spell_id'] ?? 'spell_unknown'),
          'skill_used'  => $params['skill_used'] ?? 'arcana',
          'skill_bonus' => (int) ($params['skill_bonus'] ?? 0),
        ]);
        $result_las = $this->knowledgeAcquisition->processLearnASpell(
          (string) $actor_id,
          (string) $campaign_id,
          $las_entity_val,
          $las_params
        );
        $this->advanceExplorationTime($game_state, $result_las['time_cost_minutes'] ?? 60, $this->buildTimeEffectContext($actor_id, $params, 'learn_a_spell'));
        $result = $result_las;
        $events[] = GameEventLogger::buildEvent(
          'learn_a_spell', 'exploration', $actor_id,
          ['degree' => $result_las['degree'], 'spell_learned' => $result_las['spell_learned'] ?? FALSE, 'gp_spent' => $result_las['gp_spent'] ?? 0],
          NULL, $target_id
        );
        break;
      }

      // -----------------------------------------------------------------------
      // AC-003: Prepare Spells [Exploration, part of daily_prepare]
      // Allows a prepared caster to assign spells to specific slot levels.
      // -----------------------------------------------------------------------
      case 'prepare_spell': {
        $entity_ps = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
        if (!$entity_ps) {
          return ['success' => FALSE, 'result' => ['error' => 'Character not found.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        $casting_type_ps = $entity_ps['stats']['casting_type'] ?? 'spontaneous';
        if ($casting_type_ps !== 'prepared') {
          return ['success' => FALSE, 'result' => ['error' => 'Only prepared casters can prepare spells in advance.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        // params['prepared_spells']: {slot_level: [spell_name, ...], ...}
        $new_prepared_ps = $params['prepared_spells'] ?? [];
        if (!isset($entity_ps['state'])) {
          $entity_ps['state'] = [];
        }
        $entity_ps['state']['prepared_spells'] = $new_prepared_ps;

        $this->persistDungeonData($campaign_id, $dungeon_data);
        $events[] = GameEventLogger::buildEvent('prepare_spell', 'exploration', $actor_id, ['slot_count' => count($new_prepared_ps)]);
        break;
      }

      // -----------------------------------------------------------------------
      // AC-007: Refocus [Exploration, 10 minutes]
      // Restores 1 Focus Point (up to max 3).
      // -----------------------------------------------------------------------
      case 'refocus': {
        $entity_rf = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
        if (!$entity_rf) {
          return ['success' => FALSE, 'result' => ['error' => 'Character not found.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        $canonical_identity_rf = $this->resolveCanonicalCharacterIdentity($entity_rf);
        $canonical_character_id_rf = (string) ($canonical_identity_rf['character_id'] ?? '');
        $canonical_instance_id_rf = is_string($canonical_identity_rf['instance_id'] ?? NULL) ? $canonical_identity_rf['instance_id'] : NULL;
        if (!ctype_digit($canonical_character_id_rf) || (int) $canonical_character_id_rf <= 0) {
          return ['success' => FALSE, 'result' => ['error' => 'Canonical character sheet is required for spellcasting resource updates.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        try {
          $canonical_state_rf = $this->characterStateService->getState(
            $canonical_character_id_rf,
            $campaign_id > 0 ? $campaign_id : NULL,
            $canonical_instance_id_rf
          );
        }
        catch (\InvalidArgumentException $exception) {
          return ['success' => FALSE, 'result' => ['error' => 'Canonical character sheet is required for spellcasting resource updates.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        $resources_rf = is_array($canonical_state_rf['resources'] ?? NULL) ? $canonical_state_rf['resources'] : [];
        $focus_points_rf = is_array($resources_rf['focusPoints'] ?? NULL) ? $resources_rf['focusPoints'] : [];
        $fp_max_rf = max(0, (int) ($focus_points_rf['max'] ?? 0));
        $fp_current_rf = max(0, min((int) ($focus_points_rf['current'] ?? 0), $fp_max_rf));
        if ($fp_max_rf <= 0) {
          return ['success' => FALSE, 'result' => ['error' => 'This character has no Focus Points to restore.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        if (!empty($canonical_state_rf['champion_state']['code_suspended'])) {
          return ['success' => FALSE, 'result' => ['error' => 'Champion code violation suspends Refocus until atonement.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        if ($fp_current_rf >= $fp_max_rf) {
          $result = ['focus_points' => $fp_current_rf, 'restored' => 0, 'message' => 'Focus pool already full.'];
        }
        else {
          $refocus_restore = 1;
          $devoted_focus = $canonical_state_rf['features']['featEffects']['feat_overrides']['devoted-focus'] ?? NULL;
          if (is_array($devoted_focus)
            && (int) ($canonical_state_rf['champion_state']['focus_points_spent_since_refocus'] ?? 0)
              >= (int) ($devoted_focus['refocus_minimum_spent'] ?? 2)) {
            $refocus_restore = (int) ($devoted_focus['refocus_recovery'] ?? 2);
          }
          $meditative_wellspring = $canonical_state_rf['features']['featEffects']['feat_overrides']['meditative-wellspring'] ?? NULL;
          $meditative_focus = $canonical_state_rf['features']['featEffects']['feat_overrides']['meditative-focus'] ?? NULL;
          $monk_spent = (int) (
            $canonical_state_rf['monk_state']['focus_points_spent_since_refocus'] ?? 0
          );
          if (is_array($meditative_wellspring)
            && $monk_spent >= (int) (
              $meditative_wellspring['refocus_minimum_spent'] ?? 3
            )) {
            $refocus_restore = max(
              $refocus_restore,
              (int) ($meditative_wellspring['refocus_recovery'] ?? 3)
            );
          }
          elseif (is_array($meditative_focus)
            && $monk_spent >= (int) (
              $meditative_focus['refocus_minimum_spent'] ?? 2
            )) {
            $refocus_restore = max(
              $refocus_restore,
              (int) ($meditative_focus['refocus_recovery'] ?? 2)
            );
          }
          $canonical_state_rf = (new FocusSpellRuntimeService())->refocus(
            $canonical_state_rf,
            $refocus_restore
          );
          $fp_new_rf = (int) (
            $canonical_state_rf['resources']['focusPoints']['current'] ?? 0
          );
          $canonical_state_rf = $this->characterStateService->setState(
            $canonical_character_id_rf,
            $canonical_state_rf,
            NULL,
            $campaign_id > 0 ? $campaign_id : NULL,
            $canonical_instance_id_rf
          );
          $this->applyCanonicalSpellcastingProjectionToEntity($entity_rf, $canonical_state_rf);
          $this->persistDungeonData($campaign_id, $dungeon_data);
          $result = ['focus_points' => $fp_new_rf, 'restored' => $refocus_restore];
        }

        // Refocus takes 10 minutes.
        $this->advanceExplorationTime($game_state, 10, $this->buildTimeEffectContext($actor_id, $params, 'refocus'));
        $events[] = GameEventLogger::buildEvent('refocus', 'exploration', $actor_id, ['focus_points' => $result['focus_points']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1591: Squeeze [Exploration, ~1 min, Acrobatics]
      // Move through tight passages that are too small to walk through normally.
      // -----------------------------------------------------------------------
      case 'squeeze': {
        $dc           = (int) ($params['dc'] ?? 15);
        $acrobatics   = (int) ($params['acrobatics_bonus'] ?? $params['skill_bonus'] ?? 0);
        $d20          = $this->numberGenerationService->rollPathfinderDie(20);
        $total        = $d20 + $acrobatics;
        $degree       = $this->calculateDegreeOfSuccess($total, $dc, $d20);

        $squeezed   = in_array($degree, ['success', 'critical_success'], TRUE);
        $stuck      = ($degree === 'critical_failure');

        if ($stuck) {
          $game_state['exploration']['squeeze_stuck_' . $actor_id] = TRUE;
        }

        $this->advanceExplorationTime($game_state, 1, $this->buildTimeEffectContext($actor_id, $params, 'squeeze'));
        $result = ['squeezed' => $squeezed, 'stuck' => $stuck, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
        $events[] = GameEventLogger::buildEvent('squeeze', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1612: Borrow an Arcane Spell [Exploration, ~10 min, Arcana]
      // Study another wizard's spellbook to prepare a spell you don't know.
      // -----------------------------------------------------------------------
      case 'borrow_arcane_spell': {
        $entity_bas = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
        if (!$entity_bas) {
          return ['success' => FALSE, 'result' => ['error' => 'Character not found.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        if ($this->isBorrowArcaneSpellRetryBlocked($entity_bas)) {
          return ['success' => FALSE, 'result' => ['error' => 'Borrow Arcane Spell cannot be retried until the next daily preparation cycle.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        $arcana_rank = $this->resolveArcanaProficiencyRank($params, $entity_bas);
        if ($arcana_rank < 1) {
          return ['success' => FALSE, 'result' => ['error' => 'Borrow Arcane Spell requires Trained Arcana.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        if (!$this->isArcanePreparedSpellcaster($entity_bas, $params)) {
          return ['success' => FALSE, 'result' => ['error' => 'Borrow Arcane Spell requires an arcane prepared spellcaster.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        $dc         = (int) ($params['dc'] ?? 15);
        $arcana     = (int) ($params['arcana_bonus'] ?? $params['skill_bonus'] ?? 0);
        $d20        = $this->numberGenerationService->rollPathfinderDie(20);
        $total      = $d20 + $arcana;
        $degree     = $this->calculateDegreeOfSuccess($total, $dc, $d20);

        $borrowed   = in_array($degree, ['success', 'critical_success'], TRUE);
        $spell_name = $params['spell_name'] ?? '';

        if ($borrowed) {
          $game_state['exploration']['borrowed_spell_' . $actor_id] = $spell_name;
          $entity_bas['state']['borrowed_arcane_spell'] = [
            'spell_name' => $spell_name,
            'available_for_preparation' => TRUE,
          ];
          $this->clearBorrowArcaneSpellRetryBlock($entity_bas);
        }
        else {
          $this->setBorrowArcaneSpellRetryBlocked($entity_bas);
        }

        $this->advanceExplorationTime($game_state, 10, $this->buildTimeEffectContext($actor_id, $params, 'borrow_arcane_spell'));
        $result = [
          'borrowed' => $borrowed,
          'spell' => $spell_name,
          'degree' => $degree,
          'roll' => $total,
          'dc' => $dc,
          'slot_remains_open' => !$borrowed,
          'retry_blocked_until_next_prep' => !$borrowed,
        ];
        $events[] = GameEventLogger::buildEvent('borrow_arcane_spell', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1633: Repair [Exploration, ~10 min, Crafting]
      // Restore HP to a damaged item using Repair toolkit.
      // -----------------------------------------------------------------------
      case 'repair': {
        $dc         = (int) ($params['dc'] ?? 15);
        $crafting   = (int) ($params['crafting_bonus'] ?? $params['skill_bonus'] ?? 0);
        $d20        = $this->numberGenerationService->rollPathfinderDie(20);
        $total      = $d20 + $crafting;
        $degree     = $this->calculateDegreeOfSuccess($total, $dc, $d20);

        $repaired_hp = 0;
        switch ($degree) {
          case 'critical_success':
            $repaired_hp = 20;
            break;
          case 'success':
            $repaired_hp = 10;
            break;
        }

        $this->advanceExplorationTime($game_state, 10, $this->buildTimeEffectContext($actor_id, $params, 'repair'));
        $result = ['repaired_hp' => $repaired_hp, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
        $events[] = GameEventLogger::buildEvent('repair', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1641: Identify Alchemy [Exploration, ~10 min, Crafting]
      // Identify an alchemical item using the Identify Alchemy action.
      // -----------------------------------------------------------------------
      case 'identify_alchemy': {
        $dc        = (int) ($params['dc'] ?? 15);
        $crafting  = (int) ($params['crafting_bonus'] ?? $params['skill_bonus'] ?? 0);
        $d20       = $this->numberGenerationService->rollPathfinderDie(20);
        $total     = $d20 + $crafting;
        $degree    = $this->calculateDegreeOfSuccess($total, $dc, $d20);

        $identified = in_array($degree, ['success', 'critical_success'], TRUE);
        $item_id    = $params['item_id'] ?? '';

        if ($identified && !empty($item_id)) {
          $game_state['exploration']['identified_alchemy_' . $item_id] = TRUE;
        }

        $this->advanceExplorationTime($game_state, 10, $this->buildTimeEffectContext($actor_id, $params, 'identify_alchemy'));
        $result = ['identified' => $identified, 'item_id' => $item_id, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
        $events[] = GameEventLogger::buildEvent('identify_alchemy', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1660: Impersonate [Exploration, ~10 min, Deception]
      // Adopt a disguise; contested by Perception of observers.
      // -----------------------------------------------------------------------
      case 'impersonate': {
        $dc        = (int) ($params['dc'] ?? 15);
        $deception = (int) ($params['deception_bonus'] ?? $params['skill_bonus'] ?? 0);
        $d20       = $this->numberGenerationService->rollPathfinderDie(20);
        $total     = $d20 + $deception;
        $degree    = $this->calculateDegreeOfSuccess($total, $dc, $d20);

        $disguised = in_array($degree, ['success', 'critical_success'], TRUE);

        if ($disguised) {
          $game_state['exploration']['impersonating_' . $actor_id] = TRUE;
        }

        $this->advanceExplorationTime($game_state, 10, $this->buildTimeEffectContext($actor_id, $params, 'impersonate'));
        $result = ['disguised' => $disguised, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
        $events[] = GameEventLogger::buildEvent('impersonate', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1665: Lie [Exploration, immediate, Deception]
      // Attempt to deceive a creature into believing a false statement.
      // -----------------------------------------------------------------------
      case 'lie': {
        $base_dc   = (int) ($params['dc'] ?? 15);
        $dc_context = $this->applyNpcAttitudeToSocialDc($base_dc, $params, $target_id, $dungeon_data);
        $dc        = $dc_context['dc'];
        $deception = (int) ($params['deception_bonus'] ?? $params['skill_bonus'] ?? 0);
        $d20       = $this->numberGenerationService->rollPathfinderDie(20);
        $total     = $d20 + $deception;
        $degree    = $this->calculateDegreeOfSuccess($total, $dc, $d20);

        $believed = in_array($degree, ['success', 'critical_success'], TRUE);

        $result = [
          'believed' => $believed,
          'degree' => $degree,
          'roll' => $total,
          'dc' => $dc,
          'base_dc' => $base_dc,
          'attitude_dc_delta' => $dc_context['delta'],
        ];
        if ($dc_context['attitude'] !== NULL) {
          $result['npc_attitude'] = $dc_context['attitude'];
        }
        $events[] = GameEventLogger::buildEvent('lie', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1700: Command an Animal [Exploration, ~1 min, Nature]
      // Direct a trained animal companion or untrained beast.
      // Trained companions get DC − 5.
      // -----------------------------------------------------------------------
      case 'command_animal': {
        $dc       = (int) ($params['dc'] ?? 15);
        if (!empty($params['is_trained_companion'])) {
          $dc -= 5;
        }
        $nature   = (int) ($params['nature_bonus'] ?? $params['skill_bonus'] ?? 0);
        $d20      = $this->numberGenerationService->rollPathfinderDie(20);
        $total    = $d20 + $nature;
        $degree   = $this->calculateDegreeOfSuccess($total, $dc, $d20);

        $obeyed = in_array($degree, ['success', 'critical_success'], TRUE);

        $this->advanceExplorationTime($game_state, 1, $this->buildTimeEffectContext($actor_id, $params, 'command_animal'));
        $result = ['obeyed' => $obeyed, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
        $events[] = GameEventLogger::buildEvent('command_animal', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2384–2388: Disable a Hazard [2 actions, skill vs disable_dc]
      // -----------------------------------------------------------------------
      case 'disable_hazard': {
        $hazard_id = $params['hazard_id'] ?? NULL;
        if (!$hazard_id) {
          return ['success' => FALSE, 'result' => ['error' => 'disable_hazard requires params.hazard_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $hazard_ref = &$this->hazardService->findHazardByInstanceId($hazard_id, $dungeon_data);
        if (!$hazard_ref) {
          return ['success' => FALSE, 'result' => ['error' => "Hazard '$hazard_id' not found."], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $skill_bonus = (int) ($params['skill_bonus'] ?? 0);
        $skill_rank  = (int) ($params['skill_proficiency_rank'] ?? 0);
        $disable_result = $this->hazardService->disableHazard($hazard_ref, $skill_bonus, $skill_rank, $params);

        if ($disable_result['blocked']) {
          return ['success' => FALSE, 'result' => ['error' => $disable_result['blocked_reason']], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        // Award XP if disabled.
        $xp_awarded = 0;
        if ($disable_result['disabled']) {
          $party_level = (int) ($game_state['party_level'] ?? 1);
          $xp_awarded = $this->hazardService->awardHazardXp($game_state, $hazard_ref, $party_level);
        }
        // Complex hazard trigger may start encounter.
        if ($disable_result['triggered'] && ($hazard_ref['complexity'] ?? 'simple') === 'complex') {
          $phase_transition = ['from' => 'exploration', 'to' => 'encounter', 'reason' => sprintf('%s triggered!', $hazard_ref['name'] ?? $hazard_id)];
        }

        $result = $disable_result + ['xp_awarded' => $xp_awarded];
        $events[] = GameEventLogger::buildEvent('disable_hazard', 'exploration', $actor_id, ['hazard_id' => $hazard_id, 'degree' => $disable_result['degree'], 'disabled' => $disable_result['disabled']]);
        $this->persistDungeonData($campaign_id, $dungeon_data);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2393–2394: Counteract a Magical Hazard
      // -----------------------------------------------------------------------
      case 'counteract_hazard': {
        $hazard_id = $params['hazard_id'] ?? NULL;
        if (!$hazard_id) {
          return ['success' => FALSE, 'result' => ['error' => 'counteract_hazard requires params.hazard_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $hazard_ref = &$this->hazardService->findHazardByInstanceId($hazard_id, $dungeon_data);
        if (!$hazard_ref) {
          return ['success' => FALSE, 'result' => ['error' => "Hazard '$hazard_id' not found."], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        $d20_ct = $this->numberGenerationService->rollPathfinderDie(20);
        $total_ct = $d20_ct + (int) ($params['skill_bonus'] ?? 0);
        $counteract_level = (int) ($params['counteract_level'] ?? 1);

        $ct_result = $this->hazardService->counteractMagicalHazard($hazard_ref, $counteract_level, $total_ct, $d20_ct);
        if ($ct_result['blocked']) {
          return ['success' => FALSE, 'result' => ['error' => $ct_result['blocked_reason']], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        $xp_awarded = 0;
        if ($ct_result['counteracted']) {
          $party_level = (int) ($game_state['party_level'] ?? 1);
          $xp_awarded = $this->hazardService->awardHazardXp($game_state, $hazard_ref, $party_level);
        }

        $result = $ct_result + ['roll' => $d20_ct, 'total' => $total_ct, 'xp_awarded' => $xp_awarded];
        $events[] = GameEventLogger::buildEvent('counteract_hazard', 'exploration', $actor_id, ['hazard_id' => $hazard_id, 'degree' => $ct_result['degree']]);
        $this->persistDungeonData($campaign_id, $dungeon_data);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2390–2392: Attack a Hazard (Destroy it via HP damage)
      // -----------------------------------------------------------------------
      case 'attack_hazard': {
        $hazard_id = $params['hazard_id'] ?? NULL;
        if (!$hazard_id) {
          return ['success' => FALSE, 'result' => ['error' => 'attack_hazard requires params.hazard_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $hazard_ref = &$this->hazardService->findHazardByInstanceId($hazard_id, $dungeon_data);
        if (!$hazard_ref) {
          return ['success' => FALSE, 'result' => ['error' => "Hazard '$hazard_id' not found."], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }

        $raw_damage = (int) ($params['damage'] ?? 0);
        $dmg_result = $this->hazardService->applyDamageToHazard($hazard_ref, $raw_damage);

        $xp_awarded = 0;
        if ($dmg_result['destroyed']) {
          $party_level = (int) ($game_state['party_level'] ?? 1);
          $xp_awarded = $this->hazardService->awardHazardXp($game_state, $hazard_ref, $party_level);
        }
        if ($dmg_result['triggered'] && ($hazard_ref['complexity'] ?? 'simple') === 'complex') {
          $phase_transition = ['from' => 'exploration', 'to' => 'encounter', 'reason' => sprintf('%s triggered!', $hazard_ref['name'] ?? $hazard_id)];
        }

        $result = $dmg_result + ['xp_awarded' => $xp_awarded];
        $events[] = GameEventLogger::buildEvent('attack_hazard', 'exploration', $actor_id, ['hazard_id' => $hazard_id, 'damage' => $raw_damage, 'destroyed' => $dmg_result['destroyed']]);
        $this->persistDungeonData($campaign_id, $dungeon_data);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2397–2409: Invest a magic item (exploration / daily prep).
      // -----------------------------------------------------------------------
      case 'invest_item': {
        $item_id   = $params['item_instance_id'] ?? NULL;
        $item_data = $params['item_data'] ?? [];
        if (!$item_id) {
          return ['success' => FALSE, 'result' => ['error' => 'invest_item requires params.item_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $invest_result = $this->magicItemService->investItem($actor_id, $item_id, $item_data, $game_state);
        $result = $invest_result;
        $events[] = GameEventLogger::buildEvent('invest_item', 'exploration', $actor_id, ['item_instance_id' => $item_id, 'success' => $invest_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2410–2425: Activate a magic item.
      // -----------------------------------------------------------------------
      case 'activate_item': {
        $item_id   = $params['item_instance_id'] ?? NULL;
        $item_data = $params['item_data'] ?? [];
        $component = $params['component'] ?? 'command';
        if (!$item_id) {
          return ['success' => FALSE, 'result' => ['error' => 'activate_item requires params.item_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $char_state = $this->characterStateService->getState($actor_id);
        $activate_result = $this->magicItemService->activateItem($actor_id, $item_id, $item_data, $char_state, $game_state);
        $result = $activate_result;
        $events[] = GameEventLogger::buildEvent('activate_item', 'exploration', $actor_id, ['item_instance_id' => $item_id, 'success' => $activate_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2416–2420: Sustain an active activation.
      // -----------------------------------------------------------------------
      case 'sustain_activation': {
        $item_id = $params['item_instance_id'] ?? NULL;
        if (!$item_id) {
          return ['success' => FALSE, 'result' => ['error' => 'sustain_activation requires params.item_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $sustain_result = $this->magicItemService->sustainActivation($actor_id, $item_id, $game_state);
        $result = $sustain_result;
        $events[] = GameEventLogger::buildEvent('sustain_activation', 'exploration', $actor_id, ['item_instance_id' => $item_id, 'success' => $sustain_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2421–2424: Dismiss an active activation.
      // -----------------------------------------------------------------------
      case 'dismiss_activation': {
        $item_id = $params['item_instance_id'] ?? NULL;
        if (!$item_id) {
          return ['success' => FALSE, 'result' => ['error' => 'dismiss_activation requires params.item_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $dismiss_result = $this->magicItemService->dismissActivation($actor_id, $item_id, $game_state);
        $result = $dismiss_result;
        $events[] = GameEventLogger::buildEvent('dismiss_activation', 'exploration', $actor_id, ['item_instance_id' => $item_id]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2478–2490: Cast from scroll.
      // -----------------------------------------------------------------------
      case 'cast_from_scroll': {
        $scroll_id = $params['scroll_instance_id'] ?? NULL;
        $scroll_data = $params['scroll_data'] ?? [];
        if (!$scroll_id) {
          return ['success' => FALSE, 'result' => ['error' => 'cast_from_scroll requires params.scroll_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $char_state = $this->characterStateService->getState($actor_id);
        $scroll_result = $this->magicItemService->castFromScroll($scroll_data, $char_state, $game_state);
        $result = $scroll_result;
        $events[] = GameEventLogger::buildEvent('cast_from_scroll', 'exploration', $actor_id, ['scroll_instance_id' => $scroll_id, 'success' => $scroll_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2501–2510: Prepare a staff (daily preparations).
      // -----------------------------------------------------------------------
      case 'prepare_staff': {
        $staff_id   = $params['staff_instance_id'] ?? NULL;
        $staff_data = $params['staff_data'] ?? [];
        if (!$staff_id) {
          return ['success' => FALSE, 'result' => ['error' => 'prepare_staff requires params.staff_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $char_state = $this->characterStateService->getState($actor_id);
        $prepare_result = $this->magicItemService->prepareStaff($staff_id, $actor_id, $char_state, $game_state);
        $result = $prepare_result;
        $events[] = GameEventLogger::buildEvent('prepare_staff', 'exploration', $actor_id, ['staff_instance_id' => $staff_id, 'success' => $prepare_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2511–2520: Cast from staff.
      // -----------------------------------------------------------------------
      case 'cast_from_staff': {
        $staff_id   = $params['staff_instance_id'] ?? NULL;
        $staff_data = $params['staff_data'] ?? [];
        $spell_level = (int) ($params['spell_level'] ?? 1);
        if (!$staff_id) {
          return ['success' => FALSE, 'result' => ['error' => 'cast_from_staff requires params.staff_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $spell_id   = $params['spell_id'] ?? '';
        $char_state = $this->characterStateService->getState($actor_id);
        $cast_result = $this->magicItemService->castFromStaff($staff_id, $actor_id, $staff_data, $spell_id, $spell_level, $char_state, $game_state);
        $result = $cast_result;
        $events[] = GameEventLogger::buildEvent('cast_from_staff', 'exploration', $actor_id, ['staff_instance_id' => $staff_id, 'spell_level' => $spell_level, 'success' => $cast_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2521–2530: Cast from wand.
      // -----------------------------------------------------------------------
      case 'cast_from_wand': {
        $wand_id   = $params['wand_instance_id'] ?? NULL;
        $wand_data = $params['wand_data'] ?? [];
        if (!$wand_id) {
          return ['success' => FALSE, 'result' => ['error' => 'cast_from_wand requires params.wand_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $char_state = $this->characterStateService->getState($actor_id);
        $cast_result = $this->magicItemService->castFromWand($wand_id, $wand_data, $char_state, $game_state);
        $result = $cast_result;
        $events[] = GameEventLogger::buildEvent('cast_from_wand', 'exploration', $actor_id, ['wand_instance_id' => $wand_id, 'success' => $cast_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2531–2535: Overcharge wand (risky extra use).
      // -----------------------------------------------------------------------
      case 'overcharge_wand': {
        $wand_id   = $params['wand_instance_id'] ?? NULL;
        $wand_data = $params['wand_data'] ?? [];
        if (!$wand_id) {
          return ['success' => FALSE, 'result' => ['error' => 'overcharge_wand requires params.wand_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $overcharge_result = $this->magicItemService->overchargeWand($wand_id, $game_state);
        $result = $overcharge_result;
        $events[] = GameEventLogger::buildEvent('overcharge_wand', 'exploration', $actor_id, ['wand_instance_id' => $wand_id, 'success' => $overcharge_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2536–2545: Craft and place a snare.
      // -----------------------------------------------------------------------
      case 'craft_snare': {
        $snare_data  = $params['snare_data'] ?? [];
        $location_id = $params['location_id'] ?? ($game_state['active_room_id'] ?? 'unknown');
        $char_state  = $this->characterStateService->getState($actor_id);
        $snare_result = $this->magicItemService->craftSnare($snare_data, $char_state, $location_id, $game_state);
        $result = $snare_result;
        $events[] = GameEventLogger::buildEvent('craft_snare', 'exploration', $actor_id, ['location_id' => $location_id, 'success' => $snare_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2517: Disable a detected snare (Thievery check vs disable_dc).
      // -----------------------------------------------------------------------
      case 'disable_snare': {
        $snare_location_ds = $params['location_id'] ?? ($game_state['active_room_id'] ?? 'unknown');
        $snare_index_ds    = (int) ($params['snare_index'] ?? -1);
        $thievery_bonus_ds = (int) ($params['thievery_bonus'] ?? $params['skill_bonus'] ?? 0);
        $thievery_rank_ds  = (int) ($params['thievery_rank'] ?? $params['proficiency_rank'] ?? 0);
        $result = $this->magicItemService->disableSnare(
          $actor_id,
          $snare_location_ds,
          $snare_index_ds,
          $thievery_bonus_ds,
          $thievery_rank_ds,
          $game_state
        );
        $events[] = GameEventLogger::buildEvent('disable_snare', 'exploration', $actor_id, ['location_id' => $snare_location_ds, 'snare_index' => $snare_index_ds, 'success' => $result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2546–2548: Affix talisman to item.
      // -----------------------------------------------------------------------
      case 'affix_talisman': {
        $talisman_id          = $params['talisman_instance_id'] ?? NULL;
        $talisman_data        = $params['talisman_data'] ?? [];
        $host_item_instance_id = $params['target_item_instance_id'] ?? NULL;
        if (!$talisman_id || !$host_item_instance_id) {
          return ['success' => FALSE, 'result' => ['error' => 'affix_talisman requires params.talisman_instance_id and params.target_item_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $affix_result = $this->magicItemService->affixTalisman($host_item_instance_id, $talisman_data, $game_state);
        $result = $affix_result;
        $events[] = GameEventLogger::buildEvent('affix_talisman', 'exploration', $actor_id, ['talisman_instance_id' => $talisman_id, 'success' => $affix_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2549: Activate talisman.
      // -----------------------------------------------------------------------
      case 'activate_talisman': {
        $talisman_id = $params['talisman_instance_id'] ?? NULL;
        $host_item_id = $params['host_item_instance_id'] ?? $talisman_id;
        if (!$talisman_id) {
          return ['success' => FALSE, 'result' => ['error' => 'activate_talisman requires params.talisman_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $activate_result = $this->magicItemService->activateTalisman($host_item_id, $actor_id, $game_state);
        $result = $activate_result;
        $events[] = GameEventLogger::buildEvent('activate_talisman', 'exploration', $actor_id, ['talisman_instance_id' => $talisman_id, 'success' => $activate_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2474–2477: Apply oil to an item.
      // -----------------------------------------------------------------------
      case 'apply_oil': {
        $oil_id       = $params['oil_instance_id'] ?? NULL;
        $oil_data     = $params['oil_data'] ?? [];
        $target_item  = $params['target_item_data'] ?? [];
        if (!$oil_id) {
          return ['success' => FALSE, 'result' => ['error' => 'apply_oil requires params.oil_instance_id.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $oil_result = $this->magicItemService->applyOil($actor_id, $oil_id, $oil_data, $target_item, $game_state);
        $result = $oil_result;
        $events[] = GameEventLogger::buildEvent('apply_oil', 'exploration', $actor_id, ['oil_instance_id' => $oil_id, 'success' => $oil_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2455–2467: Etch a rune onto an item.
      // -----------------------------------------------------------------------
      case 'etch_rune': {
        $item_id   = $params['item_instance_id'] ?? NULL;
        $rune_type = $params['rune_type'] ?? NULL;
        $rune_data = $params['rune_data'] ?? [];
        if (!$item_id || !$rune_type) {
          return ['success' => FALSE, 'result' => ['error' => 'etch_rune requires params.item_instance_id and params.rune_type.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $char_state  = $this->characterStateService->getState($actor_id);
        $item_data   = $params['item_data'] ?? [];
        $etch_result = $this->magicItemService->etchRune($item_data, $rune_type, $rune_data, $char_state);
        $result = $etch_result;
        $events[] = GameEventLogger::buildEvent('etch_rune', 'exploration', $actor_id, ['item_instance_id' => $item_id, 'rune_type' => $rune_type, 'success' => $etch_result['success']]);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 2468–2473: Transfer a rune between two items.
      // -----------------------------------------------------------------------
      case 'transfer_rune': {
        $source_id   = $params['source_item_instance_id'] ?? NULL;
        $dest_id     = $params['dest_item_instance_id'] ?? NULL;
        $rune_type   = $params['rune_type'] ?? NULL;
        $rune_data   = $params['rune_data'] ?? [];
        if (!$source_id || !$dest_id || !$rune_type) {
          return ['success' => FALSE, 'result' => ['error' => 'transfer_rune requires source_item_instance_id, dest_item_instance_id, and rune_type.'], 'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL];
        }
        $source_item = $params['source_item_data'] ?? [];
        $dest_item   = $params['dest_item_data'] ?? [];
        $char_state  = $this->characterStateService->getState($actor_id);
        $craft_bonus = (int) ($char_state['skills']['crafting']['bonus'] ?? 0);
        $transfer_result = $this->magicItemService->transferRune($source_item, $dest_item, $rune_type, $rune_data, $craft_bonus);
        $result = $transfer_result;
        $events[] = GameEventLogger::buildEvent('transfer_rune', 'exploration', $actor_id, ['source_item_instance_id' => $source_id, 'dest_item_instance_id' => $dest_id, 'rune_type' => $rune_type, 'success' => $transfer_result['success']]);
        break;
      }


      // Entertain an audience or attempt to earn tips.
      // -----------------------------------------------------------------------
      case 'perform': {
        $dc          = (int) ($params['dc'] ?? 15);
        $performance = (int) ($params['performance_bonus'] ?? $params['skill_bonus'] ?? 0);
        if ($this->combatEffectModifier !== NULL) {
          $performance += (int) (
            $this->combatEffectModifier->resolve(
              $actor_id,
              'skill:performance'
            )['value'] ?? 0
          );
        }
        $d20         = $this->numberGenerationService->rollPathfinderDie(20);
        $total       = $d20 + $performance;
        $degree      = $this->calculateDegreeOfSuccess($total, $dc, $d20);

        $entertained = in_array($degree, ['success', 'critical_success'], TRUE);

        $result = ['entertained' => $entertained, 'degree' => $degree, 'roll' => $total, 'dc' => $dc];
        $events[] = GameEventLogger::buildEvent('perform', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1730: Sense Direction [Exploration, free activity] — Survival (Wis)
      // No check in clear conditions; DC 15 base; +10 supernatural darkness/fog;
      // +5 featureless planes. Crit Success also returns distance estimate.
      // -----------------------------------------------------------------------
      case 'sense_direction': {
        $condition = $params['condition'] ?? 'clear';

        // No check required in normal conditions.
        if ($condition === 'clear') {
          $result = [
            'direction_known' => TRUE,
            'distance_estimate' => FALSE,
            'degree' => 'auto_success',
            'dc' => NULL,
            'condition' => $condition,
          ];
          $events[] = GameEventLogger::buildEvent('sense_direction', 'exploration', $actor_id, $result);
          break;
        }

        $dc_base    = 15;
        $dc_mods    = ['supernatural' => 10, 'featureless_plane' => 5];
        $dc_sd      = $dc_base + ($dc_mods[$condition] ?? 0);
        $survival   = (int) ($params['survival_bonus'] ?? $params['skill_bonus'] ?? 0);
        $d20_sd     = $this->numberGenerationService->rollPathfinderDie(20);
        $total_sd   = $d20_sd + $survival;
        $degree_sd  = $this->calculateDegreeOfSuccess($total_sd, $dc_sd, $d20_sd);

        $direction_known   = in_array($degree_sd, ['success', 'critical_success'], TRUE);
        $distance_estimate = ($degree_sd === 'critical_success');

        $result = [
          'direction_known'   => $direction_known,
          'distance_estimate' => $distance_estimate,
          'degree'            => $degree_sd,
          'dc'                => $dc_sd,
          'roll'              => $total_sd,
          'condition'         => $condition,
        ];
        $events[] = GameEventLogger::buildEvent('sense_direction', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1733: Cover Tracks [Exploration, Trained] — Survival (Wis)
      // Character moves at half speed; sets a cover_tracks flag on the entity
      // with a Survival DC (10 + survival_bonus) for pursuers.
      // -----------------------------------------------------------------------
      case 'cover_tracks': {
        $proficiency_rank_ct = (int) ($params['proficiency_rank'] ?? 0);
        if ($proficiency_rank_ct < 1) {
          return [
            'success' => FALSE,
            'result'  => ['error' => 'Cover Tracks requires at least Trained proficiency in Survival.'],
            'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL,
          ];
        }

        $survival_ct = (int) ($params['survival_bonus'] ?? $params['skill_bonus'] ?? 0);
        // DC for pursuers = 10 + survival_bonus (standard "set DC" rule).
        $pursuer_dc_ct = 10 + $survival_ct;

        // Record the covered-tracks flag on the actor's entity state.
        if (!isset($game_state['entity_states'][$actor_id])) {
          $game_state['entity_states'][$actor_id] = [];
        }
        $game_state['entity_states'][$actor_id]['tracks_covered']    = TRUE;
        $game_state['entity_states'][$actor_id]['tracks_pursuer_dc'] = $pursuer_dc_ct;

        // Movement is at half speed this exploration turn.
        $this->advanceExplorationTime($game_state, 20, $this->buildTimeEffectContext($actor_id, $params, 'cover_tracks'));

        $result = [
          'tracks_covered' => TRUE,
          'pursuer_dc'     => $pursuer_dc_ct,
        ];
        $events[] = GameEventLogger::buildEvent('cover_tracks', 'exploration', $actor_id, $result);
        break;
      }

      // -----------------------------------------------------------------------
      // REQ 1734–1737: Track [Exploration, Trained] — Survival (Wis)
      // DC from terrain × trail-age matrix.
      // Crit Success: follow at full speed + reveal next waypoint + bonus detail.
      // Success: follow at half speed + reveal next waypoint.
      // Failure: no progress; may retry in same area.
      // Crit Failure: trail permanently lost for this tracker.
      // -----------------------------------------------------------------------
      case 'track': {
        $proficiency_rank_tr = (int) ($params['proficiency_rank'] ?? 0);
        if ($proficiency_rank_tr < 1) {
          return [
            'success' => FALSE,
            'result'  => ['error' => 'Track requires at least Trained proficiency in Survival.'],
            'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL,
          ];
        }

        $trail_id_tr = $params['trail_id'] ?? ($target_id ?? 'trail_unknown');

        // Block retry on a permanently-lost trail (crit fail recorded).
        if (!empty($game_state['track_lost'][$actor_id . ':' . $trail_id_tr])) {
          return [
            'success' => FALSE,
            'result'  => ['error' => 'Trail permanently lost; cannot retry this specific track.'],
            'mutations' => [], 'events' => [], 'phase_transition' => NULL, 'narration' => NULL,
          ];
        }

        // Cover Tracks override: use the pursuer_dc if set.
        if (!empty($params['cover_tracks_pursuer_dc'])) {
          $dc_tr = (int) $params['cover_tracks_pursuer_dc'];
        }
        else {
          // Trail-age base DCs.
          $age_dc = [
            'recent'  => 15,   // < 1 hour
            'today'   => 20,   // < 1 day
            'week'    => 25,   // < 1 week
            'old'     => 30,   // 1 week +
          ];
          // Terrain modifiers.
          $terrain_mod = [
            'forest'  => 2,
            'desert'  => 5,
            'urban'   => 5,
            'default' => 0,
          ];
          $age_tr     = $params['trail_age'] ?? 'today';
          $terrain_tr = $params['terrain'] ?? 'default';
          $dc_tr = ($age_dc[$age_tr] ?? $age_dc['today'])
                 + ($terrain_mod[$terrain_tr] ?? $terrain_mod['default']);
        }
        if ($this->combatEffectModifier !== NULL) {
          $tracked_entity_id = (string) (
            $params['tracked_entity_id']
            ?? $params['trail_entity_id']
            ?? $target_id
            ?? $trail_id_tr
          );
          $dc_tr = $this->combatEffectModifier->resolveTrackingDc(
            $tracked_entity_id,
            $dc_tr
          );
        }

        $survival_tr = (int) ($params['survival_bonus'] ?? $params['skill_bonus'] ?? 0);
        $d20_tr      = $this->numberGenerationService->rollPathfinderDie(20);
        $total_tr    = $d20_tr + $survival_tr;
        $degree_tr   = $this->calculateDegreeOfSuccess($total_tr, $dc_tr, $d20_tr);

        $progress_tr      = FALSE;
        $full_speed_tr    = FALSE;
        $bonus_detail_tr  = NULL;

        switch ($degree_tr) {
          case 'critical_success':
            $progress_tr   = TRUE;
            $full_speed_tr = TRUE;
            $bonus_detail_tr = $params['bonus_trail_detail'] ?? NULL;
            break;

          case 'success':
            $progress_tr   = TRUE;
            $full_speed_tr = FALSE;
            break;

          case 'failure':
            // No progress; retry allowed.
            break;

          case 'critical_failure':
            // Trail permanently lost for this tracker.
            $game_state['track_lost'][$actor_id . ':' . $trail_id_tr] = TRUE;
            break;
        }

        $result = [
          'degree'       => $degree_tr,
          'progress'     => $progress_tr,
          'full_speed'   => $full_speed_tr,
          'bonus_detail' => $bonus_detail_tr,
          'dc'           => $dc_tr,
          'roll'         => $total_tr,
          'trail_id'     => $trail_id_tr,
          'next_waypoint' => $progress_tr ? ($params['next_waypoint'] ?? NULL) : NULL,
        ];
        $events[] = GameEventLogger::buildEvent('track', 'exploration', $actor_id, ['degree' => $degree_tr, 'trail_id' => $trail_id_tr, 'progress' => $progress_tr]);
        break;
      }

      default:
        return [
          'success' => FALSE,
          'result' => ['error' => "Unknown exploration action: $type"],
          'mutations' => [],
          'events' => [],
          'phase_transition' => NULL,
          'narration' => NULL,
        ];
    }

    $this->maybeQueueMechanicalSystemLogEntry([
      'campaign_id' => $campaign_id,
      'dungeon_data' => $dungeon_data,
      'type' => $type,
      'actor_id' => $actor_id,
      'params' => $params,
      'result' => is_array($mechanical_result) ? $mechanical_result : $result,
    ]);

    $mutations = $this->normalizeMutationDescriptors(
      $mutations,
      is_string($actor_id) ? $actor_id : NULL,
      (string) ($dungeon_data['active_room_id'] ?? '')
    );

    $mutation_envelope = $this->buildMutationEnvelopeFromRuntimeContext($campaign_id, $game_state, $dungeon_data, $mutations);
    $mutation_envelope = $this->ensureMutationEnvelopeIncludesChangedSlices(
      $mutation_envelope,
      $pre_slice_fingerprints,
      $dungeon_data,
      $mutations
    );

    return [
      'success' => TRUE,
      'result' => $result,
      'mutations' => $mutations,
      'events' => $events,
      'phase_transition' => $phase_transition,
      'narration' => $narration,
      'mutation_envelope' => $mutation_envelope,
    ];
  }

  /**
   * Build typed mutation envelope from exploration runtime context.
   *
   * @return array<string,mixed>
   *   Mutation envelope compatible with coordinator persistence.
   */
  protected function buildMutationEnvelopeFromRuntimeContext(
    int $campaign_id,
    array $game_state,
    array $dungeon_data,
    array $mutations = []
  ): array {
    [$include_actor_entities, $include_rooms, $include_connections] = $this->inferMutationEnvelopeSliceNeeds($mutations);
    $targets = $this->extractMutationEnvelopeTargets($mutations);
    return [
      'campaign_id' => $campaign_id,
      'active_room_id' => (string) ($dungeon_data['active_room_id'] ?? ''),
      'campaign_state' => $game_state,
      'actor_entities' => $include_actor_entities && is_array($dungeon_data['entities'] ?? NULL)
        ? $this->selectMutationTargetedActorEntities($dungeon_data['entities'], $targets['entity_ids'])
        : [],
      'rooms' => $include_rooms && is_array($dungeon_data['rooms'] ?? NULL)
        ? $this->selectMutationTargetedRooms($dungeon_data['rooms'], $targets['room_ids'])
        : [],
      'connections' => $include_connections
        ? $this->selectMutationTargetedConnections(
          $dungeon_data,
          $targets['connection_ids'],
          $targets['room_ids']
        )
        : [],
    ];
  }

  /**
   * Ensure typed mutation envelope carries all runtime slices that changed.
   *
   * @param array<string,mixed> $mutation_envelope
   *   Candidate mutation envelope.
   * @param array<string,string> $pre_slice_fingerprints
   *   Pre-mutation actor_entities/rooms/connections fingerprints.
   *
   * @return array<string,mixed>
   *   Envelope with changed runtime slices explicitly populated.
   */
  protected function ensureMutationEnvelopeIncludesChangedSlices(
    array $mutation_envelope,
    array $pre_slice_fingerprints,
    array $dungeon_data,
    array $mutations
  ): array {
    $after_slice_fingerprints = $this->computeRuntimeSliceFingerprints($dungeon_data);
    $changed_slices = [];
    foreach (['actor_entities', 'rooms', 'connections'] as $slice_key) {
      $before = (string) ($pre_slice_fingerprints[$slice_key] ?? '');
      $after = (string) ($after_slice_fingerprints[$slice_key] ?? '');
      if ($before !== '' && $after !== '' && $before !== $after) {
        $changed_slices[] = $slice_key;
      }
    }

    if ($changed_slices === []) {
      return $mutation_envelope;
    }

    $targets = $this->extractMutationEnvelopeTargets($mutations);

    foreach ($changed_slices as $slice_key) {
      $slice_payload = is_array($mutation_envelope[$slice_key] ?? NULL) ? $mutation_envelope[$slice_key] : [];
      if ($slice_payload !== []) {
        continue;
      }
      if ($slice_key === 'actor_entities') {
        if ($targets['entity_ids'] === []) {
          throw new \RuntimeException('Exploration mutation envelope contract violation: actor_entities changed without entity mutation targets.');
        }
        $mutation_envelope['actor_entities'] = is_array($dungeon_data['entities'] ?? NULL)
          ? $this->selectMutationTargetedActorEntities($dungeon_data['entities'], $targets['entity_ids'])
          : [];
      }
      elseif ($slice_key === 'rooms') {
        if ($targets['room_ids'] === []) {
          throw new \RuntimeException('Exploration mutation envelope contract violation: rooms changed without room mutation targets.');
        }
        $mutation_envelope['rooms'] = is_array($dungeon_data['rooms'] ?? NULL)
          ? $this->selectMutationTargetedRooms($dungeon_data['rooms'], $targets['room_ids'])
          : [];
      }
      elseif ($slice_key === 'connections') {
        if ($targets['connection_ids'] === [] && $targets['room_ids'] === []) {
          throw new \RuntimeException('Exploration mutation envelope contract violation: connections changed without connection/room mutation targets.');
        }
        $mutation_envelope['connections'] = $this->selectMutationTargetedConnections(
          $dungeon_data,
          $targets['connection_ids'],
          $targets['room_ids']
        );
      }
    }

    return $mutation_envelope;
  }

  /**
   * Build deterministic fingerprints for runtime non-game-state slices.
   *
   * @return array{actor_entities: string, rooms: string, connections: string}
   *   Fingerprints for actor entities, rooms, and connections.
   */
  protected function computeRuntimeSliceFingerprints(array $dungeon_data): array {
    $actor_entities = is_array($dungeon_data['entities'] ?? NULL)
      ? $this->selectMutationTargetedActorEntities($dungeon_data['entities'], [])
      : [];
    $rooms = is_array($dungeon_data['rooms'] ?? NULL)
      ? $this->selectMutationTargetedRooms($dungeon_data['rooms'], [])
      : [];
    $connections = $this->selectMutationTargetedConnections($dungeon_data, [], []);

    $encode = static function (array $payload): string {
      $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      if (!is_string($encoded)) {
        throw new \RuntimeException('Exploration runtime-slice fingerprint contract violation: unable to encode payload.');
      }
      return hash('sha256', $encoded);
    };

    return [
      'actor_entities' => $encode($actor_entities),
      'rooms' => $encode($rooms),
      'connections' => $encode($connections),
    ];
  }

  /**
   * Infer which runtime slices are touched by mutation descriptors.
   *
   * @param array<int,mixed> $mutations
   *   Handler mutation descriptors.
   *
   * @return array{0: bool, 1: bool, 2: bool}
   *   include_actor_entities, include_rooms, include_connections.
   */
  protected function inferMutationEnvelopeSliceNeeds(array $mutations): array {
    if ($mutations === []) {
      return [FALSE, FALSE, FALSE];
    }

    $include_actor_entities = FALSE;
    $include_rooms = FALSE;
    $include_connections = FALSE;

    foreach ($mutations as $mutation) {
      if (!is_array($mutation)) {
        return [TRUE, TRUE, TRUE];
      }
      $field = strtolower(trim((string) ($mutation['field'] ?? $mutation['path'] ?? $mutation['type'] ?? '')));

      $actor_hint = isset($mutation['entity']) || isset($mutation['entity_id'])
        || str_contains($field, 'entity')
        || str_contains($field, 'actor')
        || str_contains($field, 'placement')
        || str_contains($field, 'condition')
        || str_contains($field, 'resource')
        || str_contains($field, 'hp');

      $room_hint = isset($mutation['room_id'])
        || str_contains($field, 'room')
        || str_contains($field, 'hazard')
        || str_contains($field, 'reveal');

      $connection_hint = isset($mutation['connection_id'])
        || str_contains($field, 'connection')
        || str_contains($field, 'door')
        || str_contains($field, 'passable')
        || str_contains($field, 'locked');

      if (!$actor_hint && !$room_hint && !$connection_hint) {
        return [TRUE, TRUE, TRUE];
      }

      $include_actor_entities = $include_actor_entities || $actor_hint;
      $include_rooms = $include_rooms || $room_hint;
      $include_connections = $include_connections || $connection_hint;
    }

    return [$include_actor_entities, $include_rooms, $include_connections];
  }

  /**
   * Extract targeted runtime identifiers from mutation descriptors.
   *
   * @param array<int,mixed> $mutations
   *   Handler mutation descriptors.
   *
   * @return array{entity_ids: array<int,string>, room_ids: array<int,string>, connection_ids: array<int,string>}
   *   Unique target IDs by runtime slice.
   */
  protected function extractMutationEnvelopeTargets(array $mutations): array {
    $entity_ids = [];
    $room_ids = [];
    $connection_ids = [];

    foreach ($mutations as $mutation) {
      if (!is_array($mutation)) {
        continue;
      }

      foreach ([
        $mutation['entity_id'] ?? NULL,
      ] as $candidate) {
        $normalized = $this->normalizeMutationTargetId($candidate);
        if ($normalized !== NULL) {
          $entity_ids[$normalized] = TRUE;
        }
      }

      foreach ([
        $mutation['room_id'] ?? NULL,
      ] as $candidate) {
        $normalized = $this->normalizeMutationTargetId($candidate);
        if ($normalized !== NULL) {
          $room_ids[$normalized] = TRUE;
        }
      }

      foreach ([
        $mutation['connection_id'] ?? NULL,
      ] as $candidate) {
        $normalized = $this->normalizeMutationTargetId($candidate);
        if ($normalized !== NULL) {
          $connection_ids[$normalized] = TRUE;
        }
      }
    }

    return [
      'entity_ids' => array_keys($entity_ids),
      'room_ids' => array_keys($room_ids),
      'connection_ids' => array_keys($connection_ids),
    ];
  }

  /**
   * Build actor-entity envelope payload with optional ID narrowing.
   *
   * @param array<int,mixed> $entities
   *   Runtime actor entity list.
   * @param array<int,string> $target_entity_ids
   *   Optional list of touched entity IDs.
   *
   * @return array<int,array<string,mixed>>
   *   Normalized actor entities to persist.
   */
  protected function selectMutationTargetedActorEntities(array $entities, array $target_entity_ids): array {
    $normalized_entities = array_values(array_filter($entities, static function ($entity): bool {
      return is_array($entity);
    }));
    if ($target_entity_ids === []) {
      return $normalized_entities;
    }

    $target_lookup = array_fill_keys($target_entity_ids, TRUE);
    $filtered = array_values(array_filter($normalized_entities, static function (array $entity) use ($target_lookup): bool {
      $entity_id = trim((string) (
        $entity['entity_instance_id']
        ?? $entity['instance_id']
        ?? $entity['id']
        ?? ''
      ));
      return $entity_id !== '' && isset($target_lookup[$entity_id]);
    }));

    return $filtered !== [] ? $filtered : $normalized_entities;
  }

  /**
   * Build room envelope payload with optional ID narrowing.
   *
   * @param array<int,mixed> $rooms
   *   Runtime room list.
   * @param array<int,string> $target_room_ids
   *   Optional list of touched room IDs.
   *
   * @return array<int,array<string,mixed>>
   *   Normalized rooms to persist.
   */
  protected function selectMutationTargetedRooms(array $rooms, array $target_room_ids): array {
    $normalized_rooms = array_values(array_filter($rooms, static function ($room): bool {
      return is_array($room);
    }));
    if ($target_room_ids === []) {
      return $normalized_rooms;
    }

    $target_lookup = array_fill_keys($target_room_ids, TRUE);
    $filtered = array_values(array_filter($normalized_rooms, static function (array $room) use ($target_lookup): bool {
      $room_id = trim((string) ($room['room_id'] ?? $room['id'] ?? ''));
      return $room_id !== '' && isset($target_lookup[$room_id]);
    }));

    return $filtered !== [] ? $filtered : $normalized_rooms;
  }

  /**
   * Build connection envelope payload with optional ID/room narrowing.
   *
   * @param array<string,mixed> $dungeon_data
   *   Runtime payload context.
   * @param array<int,string> $target_connection_ids
   *   Optional touched connection IDs.
   * @param array<int,string> $target_room_ids
   *   Optional touched room IDs.
   *
   * @return array<int,array<string,mixed>>
   *   Normalized connections to persist.
   */
  protected function selectMutationTargetedConnections(array $dungeon_data, array $target_connection_ids, array $target_room_ids): array {
    $connections = array_values(array_filter(array_merge(
      is_array($dungeon_data['connections'] ?? NULL) ? $dungeon_data['connections'] : [],
      is_array($dungeon_data['hex_map']['connections'] ?? NULL) ? $dungeon_data['hex_map']['connections'] : []
    ), static function ($connection): bool {
      return is_array($connection);
    }));

    if ($target_connection_ids === [] && $target_room_ids === []) {
      return $connections;
    }

    $connection_lookup = $target_connection_ids !== [] ? array_fill_keys($target_connection_ids, TRUE) : [];
    $room_lookup = $target_room_ids !== [] ? array_fill_keys($target_room_ids, TRUE) : [];

    $filtered = array_values(array_filter($connections, static function (array $connection) use ($connection_lookup, $room_lookup): bool {
      $connection_id = trim((string) (
        $connection['connection_id']
        ?? $connection['id']
        ?? ''
      ));
      if ($connection_id !== '' && isset($connection_lookup[$connection_id])) {
        return TRUE;
      }

      $from_room_id = trim((string) (
        $connection['from_room_id']
        ?? $connection['from']['room_id']
        ?? ''
      ));
      $to_room_id = trim((string) (
        $connection['to_room_id']
        ?? $connection['to']['room_id']
        ?? ''
      ));
      return ($from_room_id !== '' && isset($room_lookup[$from_room_id]))
        || ($to_room_id !== '' && isset($room_lookup[$to_room_id]));
    }));

    return $filtered !== [] ? $filtered : $connections;
  }

  /**
   * Normalize one mutation target identifier.
   */
  protected function normalizeMutationTargetId(mixed $candidate): ?string {
    $value = trim((string) $candidate);
    return $value !== '' ? $value : NULL;
  }

  /**
   * Normalize mutation descriptors so runtime targets are explicit.
   *
   * @param array<int,mixed> $mutations
   *   Raw mutation descriptors.
   *
   * @return array<int,mixed>
   *   Normalized mutation descriptors.
   */
  protected function normalizeMutationDescriptors(array $mutations, ?string $default_actor_id, string $default_room_id): array {
    $normalized_actor_id = trim((string) $default_actor_id);
    $normalized_room_id = trim($default_room_id);
    $normalized = [];
    foreach ($mutations as $mutation) {
      if (!is_array($mutation)) {
        $normalized[] = $mutation;
        continue;
      }

      $field = strtolower(trim((string) ($mutation['field'] ?? $mutation['path'] ?? $mutation['type'] ?? '')));
      if (!isset($mutation['field']) && isset($mutation['path']) && is_string($mutation['path'])) {
        $mutation['field'] = $mutation['path'];
      }

      $has_actor_target = trim((string) ($mutation['entity_id'] ?? '')) !== '';
      $has_room_target = trim((string) ($mutation['room_id'] ?? '')) !== '';

      if (
        !$has_actor_target
        && $normalized_actor_id !== ''
        && (str_contains($field, 'entity') || str_contains($field, 'actor') || str_contains($field, 'char') || str_contains($field, 'placement') || str_contains($field, 'condition') || str_contains($field, 'resource') || str_contains($field, 'hp'))
      ) {
        $mutation['entity_id'] = $normalized_actor_id;
      }

      if (
        !$has_room_target
        && $normalized_room_id !== ''
        && (str_contains($field, 'room') || str_contains($field, 'hazard') || str_contains($field, 'reveal'))
      ) {
        $mutation['room_id'] = $normalized_room_id;
      }

      $normalized[] = $mutation;
    }
    return $normalized;
  }

  /**
   * {@inheritdoc}
   */
  public function onEnterWithMutationContext(
    array $context,
    RuntimeMutationExecutionContext $mutation_context,
    int $campaign_id
  ): array {
    $game_state =& $mutation_context->gameState;
    $dungeon_data =& $mutation_context->dungeonData;
    return $this->onEnter($context, $game_state, $dungeon_data, $campaign_id);
  }

  /**
   * {@inheritdoc}
   */
  public function onEnter(array $context, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $game_state['phase'] = 'exploration';
    $game_state['round'] = NULL;
    $game_state['turn'] = NULL;
    $game_state['encounter_id'] = NULL;

    // Initialize exploration sub-state if not present.
    if (!isset($game_state['exploration'])) {
      $game_state['exploration'] = [
        'time_elapsed_minutes' => 0,
        'time_unit' => 'minutes',
        'character_activities' => [],
        'hustle_minutes' => [],
        'previous_room' => NULL,
      ];
    }
    // AC-001: Always ensure time_unit = minutes (e.g. returning from encounter).
    $game_state['exploration']['time_unit'] = 'minutes';
    unset($game_state['round']);

    // Queue phase entry for perception-filtered narration.
    $from_phase = $context['from_phase'] ?? 'none';
    if ($from_phase !== 'none') {
      $this->queueNarrationEvent($campaign_id, $dungeon_data, [
        'type' => 'action',
        'speaker' => 'GM',
        'speaker_type' => 'gm',
        'speaker_ref' => '',
        'content' => $from_phase === 'encounter'
          ? 'The encounter ends. The party returns to exploration.'
          : 'Exploration begins.',
        'visibility' => 'public',
        'mechanical_data' => ['from_phase' => $from_phase],
      ]);
    }

    return [
      'events' => [
        GameEventLogger::buildEvent('phase_entered', 'exploration', NULL, [
          'from_phase' => $from_phase,
        ]),
      ],
      'mutation_envelope' => $this->buildMutationEnvelopeFromRuntimeContext($campaign_id, $game_state, $dungeon_data, []),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function onExitWithMutationContext(
    RuntimeMutationExecutionContext $mutation_context,
    int $campaign_id
  ): array {
    $game_state =& $mutation_context->gameState;
    $dungeon_data =& $mutation_context->dungeonData;
    return $this->onExit($game_state, $dungeon_data, $campaign_id);
  }

  /**
   * {@inheritdoc}
   */
  public function onExit(array &$game_state, array &$dungeon_data, int $campaign_id): array {
    // Snapshot exploration state so it can be restored when re-entering.
    // The exploration sub-state persists in game_state.exploration.
    return [
      'events' => [
        GameEventLogger::buildEvent('phase_exited', 'exploration', NULL, [
          'time_elapsed' => $game_state['exploration']['time_elapsed_minutes'] ?? 0,
        ]),
      ],
      'mutation_envelope' => $this->buildMutationEnvelopeFromRuntimeContext($campaign_id, $game_state, $dungeon_data, []),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAvailableActions(array $game_state, array $dungeon_data, ?string $actor_id = NULL): array {
    // In exploration, most actions are always available.
    $actions = ['move', 'interact', 'talk', 'search', 'set_activity', 'rest', 'sense_direction', 'cover_tracks', 'track'];

    // Transition is available if the current room has passable connections.
    $active_room_id = $dungeon_data['active_room_id'] ?? NULL;
    if ($active_room_id && !empty($dungeon_data['connections'])) {
      foreach ($dungeon_data['connections'] as $conn) {
        $from_room = $conn['from']['room_id'] ?? NULL;
        $to_room = $conn['to']['room_id'] ?? NULL;
        $passable = $conn['is_passable'] ?? FALSE;
        if ($passable && ($from_room === $active_room_id || $to_room === $active_room_id)) {
          $actions[] = 'transition';
          break;
        }
      }
    }

    return array_unique($actions);
  }

  // =========================================================================
  // Action processors (delegate to existing services where possible).
  // =========================================================================

  /**
   * Process a movement action (free movement during exploration).
   */
  protected function processMove(string $actor_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $to_hex = $params['to_hex'] ?? NULL;
    if (!$to_hex || !isset($to_hex['q'], $to_hex['r'])) {
      return ['error' => 'Missing to_hex with q,r coordinates.'];
    }

    // Find and update the entity's placement in dungeon_data.
    $entity = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
    if (!$entity) {
      return ['error' => "Entity $actor_id not found."];
    }

    $from_hex = $entity['placement']['hex'] ?? ['q' => 0, 'r' => 0];
    $entity['placement']['hex'] = ['q' => (int) $to_hex['q'], 'r' => (int) $to_hex['r']];

    $mutations = [
      ['entity_id' => $actor_id, 'field' => 'placement.hex', 'from' => $from_hex, 'to' => $to_hex],
    ];
    $result = [
      'moved' => TRUE,
      'from_hex' => $from_hex,
      'to_hex' => $to_hex,
      'mutations' => $mutations,
    ];

    $activity = $game_state['exploration']['character_activities'][$actor_id] ?? 'search';

    // GAP-2290: Wire calculateTravelSpeed() into processMove so terrain multipliers apply.
    // GAP-2292: avoid_notice and defend halve speed (same as difficult terrain).
    $base_speed = (int) ($entity['stats']['speed'] ?? 25);
    $terrain = $params['terrain'] ?? 'normal';
    // avoid_notice and defend activities halve movement speed (PF2E CRB exploration rules).
    if (in_array($activity, ['avoid_notice', 'defend'], TRUE)) {
      // Apply half-speed by treating terrain as at-least-difficult.
      $terrain = ($terrain === 'normal') ? 'difficult' : $terrain;
    }
    $travel_speed = $this->calculateTravelSpeed($base_speed, $terrain, $activity);
    $result['travel_speed'] = $travel_speed;

    // GAP-2292: avoid_notice substitutes Stealth for Initiative on encounter start.
    if ($activity === 'avoid_notice') {
      $result['initiative_skill'] = 'stealth';
    }

    // AC-002: While Searching, each hex moved (≈ 10 ft) triggers a Perception check.
    if ($activity === 'search') {
      $perception_bonus = $this->resolveEntityPerceptionBonus($entity);
      $roll = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $roll + (int) $perception_bonus;
      $room = $this->getActiveRoom($dungeon_data);
      $search_dc = $room['gameplay_state']['search_dc'] ?? 15;
      $degree = $this->calculateDegreeOfSuccess($total, $search_dc, $roll);
      $discoveries = [];
      if (in_array($degree, ['critical_success', 'success'], TRUE)) {
        $discoveries = $this->revealHiddenEntities($entity, $dungeon_data, $degree === 'critical_success');
      }
      $result['search_on_move'] = [
        'roll' => $roll,
        'total' => $total,
        'dc' => $search_dc,
        'degree' => $degree,
        'discoveries' => $discoveries,
      ];
    }

    // AC-002: Hustle doubles speed; apply fatigue after HUSTLE_FATIGUE_MINUTES.
    if ($activity === 'hustle') {
      if (!isset($game_state['exploration']['hustle_minutes'][$actor_id])) {
        $game_state['exploration']['hustle_minutes'][$actor_id] = 0;
      }
      // Each move in Hustle counts as 1 exploration minute.
      $game_state['exploration']['hustle_minutes'][$actor_id]++;
      $hustle_elapsed = $game_state['exploration']['hustle_minutes'][$actor_id];
      if ($hustle_elapsed >= self::HUSTLE_FATIGUE_MINUTES
        && empty($entity['state']['conditions']['fatigued'])) {
        $entity['state']['conditions']['fatigued'] = TRUE;
        $result['fatigue_applied'] = TRUE;
        $result['hustle_minutes_elapsed'] = $hustle_elapsed;
        $mutations[] = ['entity_id' => $actor_id, 'field' => 'state.conditions.fatigued', 'from' => FALSE, 'to' => TRUE];
      }
      $result['speed_bonus'] = 2.0;
      $result['hustle_minutes_elapsed'] = $hustle_elapsed;
    }

    // AC-004: Resolve light level at destination hex.
    $result['visibility'] = $this->resolveCharacterVisibility($entity, $to_hex, $dungeon_data);

    $sensory_events = $this->resolveMovementSensoryEvents(
      $actor_id,
      $entity,
      $from_hex,
      $to_hex,
      $dungeon_data,
      $game_state,
    );
    if (!empty($sensory_events['discoveries'])) {
      $result['automatic_search_discoveries'] = $sensory_events['discoveries'];
      $result['narration'] = $sensory_events['narration'];
    }
    if (!empty($sensory_events['encounter_contacts'])) {
      $result['encounter_contacts'] = $sensory_events['encounter_contacts'];
    }
    if (!empty($sensory_events['mutations'])) {
      $mutations = array_merge($mutations, $sensory_events['mutations']);
    }

    $result['mutations'] = $mutations;

    // REQ 2374: Auto-secret Perception vs stealth_dc for non-min-prof hazards on movement.
    // REQ 2377: Passive hazards trigger if undetected on entry.
    $is_searching = ($activity === 'search');
    $perception_bonus_hz = $this->resolveEntityPerceptionBonus($entity);
    $perception_rank_hz = 1; // Default Trained; caller should pass actual rank in params.
    if (isset($params['perception_proficiency_rank'])) {
      $perception_rank_hz = (int) $params['perception_proficiency_rank'];
    }

    $room_hazards = $this->hazardService->getRoomHazards($dungeon_data);
    $hazard_events = [];
    foreach ($room_hazards as $hazard_snapshot) {
      $hazard_id = $hazard_snapshot['instance_id'] ?? $hazard_snapshot['id'] ?? NULL;
      if (!$hazard_id) {
        continue;
      }
      $hazard_ref = &$this->hazardService->findHazardByInstanceId($hazard_id, $dungeon_data);
      if (!$hazard_ref) {
        continue;
      }
      if (!empty($hazard_ref['state']['detected'])) {
        continue;
      }

      // Auto-detect roll.
      $detect = $this->hazardService->rollHazardDetection(
        $hazard_ref,
        $perception_bonus_hz,
        $perception_rank_hz,
        $is_searching
      );
      if ($detect['detected']) {
        $this->hazardService->markDetected($hazard_ref);
        $hazard_events[] = ['type' => 'hazard_detected', 'instance_id' => $hazard_id, 'name' => $hazard_ref['name'] ?? $hazard_id, 'roll' => $detect['roll'], 'total' => $detect['total'], 'dc' => $detect['dc']];
      }
      elseif (!$detect['blocked'] && ($hazard_ref['trigger']['type'] ?? 'passive') === 'passive') {
        // REQ 2377: Passive undetected hazard triggers.
        $trigger = $this->hazardService->triggerHazard($hazard_ref);
        if ($trigger['triggered']) {
          $hazard_events[] = ['type' => 'hazard_triggered', 'instance_id' => $hazard_id, 'name' => $hazard_ref['name'] ?? $hazard_id, 'effect' => $trigger['effect']];
        }
      }
    }
    if (!empty($hazard_events)) {
      $result['hazard_events'] = $hazard_events;
    }

    // REQ AC: Detect Magic activity reveals magical hazards on movement (no proficiency gate).
    if ($activity === 'detect_magic') {
      foreach ($this->hazardService->getRoomHazards($dungeon_data) as $hazard_snapshot) {
        $hazard_id = $hazard_snapshot['instance_id'] ?? $hazard_snapshot['id'] ?? NULL;
        if (!$hazard_id) {
          continue;
        }
        $hazard_ref = &$this->hazardService->findHazardByInstanceId($hazard_id, $dungeon_data);
        if (!$hazard_ref || empty($hazard_ref['is_magical']) || !empty($hazard_ref['state']['detected'])) {
          continue;
        }
        $this->hazardService->markDetected($hazard_ref);
        $hazard_events[] = ['type' => 'magical_hazard_revealed', 'instance_id' => $hazard_id, 'name' => $hazard_ref['name'] ?? $hazard_id, 'via' => 'detect_magic'];
      }
      if (!empty($hazard_events)) {
        $result['hazard_events'] = $hazard_events;
      }
    }

    // REQ 2517–2518: Snare detection on movement (per hex).
    // Active search → rolls Perception vs detection_dc; passive → auto-fails expert+ snares.
    $snare_location = $params['location_id'] ?? ($game_state['current_location_id'] ?? NULL);
    if ($snare_location !== NULL && !empty($game_state['snares'][$snare_location])) {
      $perception_bonus_sn = $this->resolveEntityPerceptionBonus($entity);
      $perception_rank_sn  = (int) ($params['perception_proficiency_rank'] ?? 1);
      $is_searching_sn     = ($activity === 'search');
      $snare_detections    = $this->magicItemService->detectSnareAtHex(
        $actor_id,
        $snare_location,
        $to_hex,
        $perception_bonus_sn,
        $perception_rank_sn,
        $is_searching_sn,
        $game_state
      );
      if (!empty($snare_detections)) {
        $result['snare_detections'] = $snare_detections;
      }
    }

    // Persist to DB.
    $this->persistDungeonData($campaign_id, $dungeon_data);

    return $result;
  }

  /**
   * Process an interact action (doors, objects, containers).
   */
  protected function processInteract(string $actor_id, ?string $target_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $interaction_type = $params['interaction_type'] ?? 'generic';

    return [
      'interacted' => TRUE,
      'interaction_type' => $interaction_type,
      'target' => $target_id,
      'mutations' => [],
    ];
  }

  /**
   * Process a talk action (delegates to AI GM via RoomChatService).
   */
  protected function processTalk(?string $actor_id, ?string $target_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $message = trim((string) ($params['message'] ?? ''));
    $room_id = $dungeon_data['active_room_id'] ?? NULL;
    $character_id = $params['character_id'] ?? NULL;
    $speaker = 'Player';
    $target_name = '';

    if ($actor_id) {
      $actor_entity = $this->findEntityInDungeon($actor_id, $dungeon_data);
      $speaker = $actor_entity['state']['metadata']['display_name']
        ?? $actor_entity['name']
        ?? $actor_id;
    }

    if ($target_id) {
      $target_entity = $this->findEntityInDungeon($target_id, $dungeon_data);
      $target_name = trim((string) (
        $target_entity['state']['metadata']['display_name']
        ?? $target_entity['name']
        ?? ''
      ));
    }

    if (!$room_id) {
      return ['error' => 'No active room set.'];
    }

    if ($message === '' && !empty($character_id)) {
      $suggestion = $this->roomChatService->suggestPlayerAutomationMessage(
        $campaign_id,
        $room_id,
        (int) $character_id,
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

    // Delegate to the existing RoomChatService for AI GM interaction.
    // The chat service handles: AI prompt building, response parsing,
    // gameplay action extraction, character & room state mutations.
    try {
      $chat_result = $this->roomChatService->postMessage(
        $campaign_id,
        $room_id,
        $speaker,
        $message,
        'player',
        $character_id,
        'room',
        FALSE,
        FALSE,
        NULL,
        [
          'objective_type' => (string) ($params['objective_type'] ?? ''),
          'objective_id' => (string) ($params['objective_id'] ?? ''),
          'entity_ref' => (string) ($target_id ?? ''),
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

      $quest_updates = $chat_result['quest_updates'] ?? [];
      $this->logger->info('Exploration talk response quest handoff: campaign={campaign_id} character={character_id} room={room_id} quest_update_count={quest_update_count} quest_ids={quest_ids}', [
        'campaign_id' => $campaign_id,
        'character_id' => $character_id,
        'room_id' => $room_id,
        'quest_update_count' => count($quest_updates),
        'quest_ids' => implode(', ', array_map(static function (array $update): string {
          return (string) ($update['quest_id'] ?? $update['quest_key'] ?? $update['quest_name'] ?? 'unknown');
        }, $quest_updates)),
      ]);

      return [
        'talked' => TRUE,
        'message' => $message,
        'gm_response' => $chat_result['gm_response'] ?? NULL,
        'narration' => $chat_result['gm_response']['message'] ?? ($chat_result['gm_response']['text'] ?? NULL),
        'npc_interjections' => $chat_result['npc_interjections'] ?? [],
        'quest_updates' => $quest_updates,
        'state_diff' => $chat_result['state_diff'] ?? [],
        'combat_transition' => $chat_result['combat_transition'] ?? NULL,
        'canonical_actions' => $chat_result['canonical_actions'] ?? [],
        'mutations' => $chat_result['mutations'] ?? [],
      ];
    }
    catch (\Throwable $e) {
      $this->logger->error('Talk action failed: @error', ['@error' => $e->getMessage()]);
      return [
        'talked' => FALSE,
        'error' => 'Chat service error.',
        'mutations' => [],
      ];
    }
  }

  /**
   * Search the current room for quest items and authored clues.
   */
  public function processSearch(string $actor_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $requested_mode = strtolower(trim((string) ($params['search_mode'] ?? self::SEARCH_MODE_EXPLICIT)));
    if ($requested_mode === '') {
      $requested_mode = self::SEARCH_MODE_EXPLICIT;
    }
    $actor = $this->findEntityInDungeon($actor_id, $dungeon_data);
    $perception_bonus = $this->resolveSearchPerceptionBonus($params, $actor);
    if ($this->combatEffectModifier !== NULL) {
      $perception_bonus += (int) (
        $this->combatEffectModifier->resolve(
          $actor_id,
          'perception'
        )['value'] ?? 0
      );
    }
    $perception_rank = $this->resolveSearchPerceptionRank($params, $actor);
    $roll_result = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $roll_result + $perception_bonus;

    // Check against room's search DC (default 15).
    $room = $this->getActiveRoom($dungeon_data);
    $search_dc = $room['gameplay_state']['search_dc'] ?? 15;

    $clue_notes = $requested_mode === self::SEARCH_MODE_EXPLICIT && $campaign_id > 0
      ? $this->resolveAuthoredSearchClues($campaign_id, $actor_id, $params, $dungeon_data)
      : [];
    $manual_guaranteed_discovery = $requested_mode === self::SEARCH_MODE_EXPLICIT
      && ($clue_notes !== [] || $this->hasPendingQuestSearchDiscovery($campaign_id, $actor_id, $params, $dungeon_data));
    if ($manual_guaranteed_discovery && $total < $search_dc) {
      $total = (int) $search_dc;
    }
    $degree = $manual_guaranteed_discovery
      ? 'success'
      : $this->calculateDegreeOfSuccess($total, $search_dc, $roll_result);
    $discoveries = [];
    $hazard_events = [];
    $sensory_result = $this->resolveRoomSensorySearch(
      $dungeon_data,
      $total,
      $params,
      (int) $search_dc,
      is_array($actor) ? $actor : NULL
    );
    $sensory_perception = $this->sensoryPerception
      ?? new SensoryPerceptionService($this->combatEffectModifier);
    $sensory_result['perception'] = $sensory_perception->projectRoom(
      $actor_id,
      is_array($actor) ? $actor : [],
      $dungeon_data,
      $params
    );
    $sensory_result['illusions'] = $sensory_perception
      ->resolveIllusionDisbelief(
        is_array($actor) ? $actor : [],
        $dungeon_data,
        $total
      );
    $game_state['disbelieved_illusions'][$actor_id] ??= [];
    foreach ($sensory_result['illusions'] as $illusion) {
      $effect_id = trim((string) (
        $illusion['effect_instance_id'] ?? ''
      ));
      if ($effect_id === ''
        || empty($illusion['disbelieved'])) {
        continue;
      }
      $game_state['disbelieved_illusions'][$actor_id][$effect_id] = [
        'round' => (int) ($game_state['round'] ?? 0),
        'definition_id' => (string) (
          $illusion['definition_id'] ?? ''
        ),
        'hex_id' => (string) ($illusion['hex_id'] ?? ''),
      ];
    }
    $quest_discovery = NULL;
    $quest_discoveries = [];
    if (in_array($degree, ['critical_success', 'success'], TRUE)) {
      if ($requested_mode === self::SEARCH_MODE_EXPLICIT) {
        $quest_discoveries = $this->resolveAllQuestSearchCollectibleDiscoveries($campaign_id, $actor_id, $params, $dungeon_data);
        $quest_discovery = $quest_discoveries[0] ?? NULL;
      }
      else {
        $quest_discovery = $this->resolveQuestSearchCollectibleDiscovery($campaign_id, $actor_id, $params, $dungeon_data);
        if ($quest_discovery) {
          $quest_discoveries[] = $quest_discovery;
        }
      }

      foreach ($quest_discoveries as $resolved_discovery) {
        $discoveries[] = [
          'instance_id' => $resolved_discovery['item_instance_id'],
          'name' => $resolved_discovery['item_name'],
          'quest_id' => $resolved_discovery['quest_id'],
          'objective_id' => $resolved_discovery['objective_id'],
        ];
      }
    }
    $narration = trim((string) ($quest_discovery['narration'] ?? ''));
    if ($requested_mode === self::SEARCH_MODE_EXPLICIT && count($quest_discoveries) > 1) {
      $narration = implode("\n", array_map(static function (array $resolved_discovery): string {
        return sprintf('You notice %s.', (string) ($resolved_discovery['item_name'] ?? 'something useful'));
      }, $quest_discoveries));
    }
    $quest_narrator_notes = $clue_notes;
    foreach ($quest_discoveries as $resolved_discovery) {
      foreach ((array) ($resolved_discovery['narrator_notes'] ?? []) as $note) {
        if (is_string($note) && trim($note) !== '') {
          $quest_narrator_notes[] = trim($note);
        }
      }
    }
    $quest_narrator_notes = array_values(array_unique($quest_narrator_notes));
    if ($quest_narrator_notes !== []) {
      $narration_parts = [];
      if (is_string($narration) && trim($narration) !== '') {
        $narration_parts[] = trim($narration);
      }
      $narration_parts = array_merge($narration_parts, $quest_narrator_notes);
      $narration = implode("\n\n", $narration_parts);
    }
    $sensory_narration = $this->buildSearchNarration(
      $discoveries,
      $sensory_result
    );
    foreach ($sensory_result['illusions'] as $illusion) {
      if (empty($illusion['disbelieved'])) {
        continue;
      }
      $sensory_narration = trim((string) $sensory_narration)
        . sprintf(
          ' You recognize %s at %s as an auditory illusion.',
          (string) (
            $illusion['description'] ?? 'the sound'
          ),
          (string) ($illusion['hex_id'] ?? 'the area')
        );
    }
    if ($sensory_narration !== NULL
      && !str_contains(
        $narration,
        $sensory_narration
      )) {
      $narration = trim($narration . "\n\n" . $sensory_narration);
    }
    if ($requested_mode === self::SEARCH_MODE_EXPLICIT && (!is_string($narration) || trim($narration) === '')) {
      $narration = 'You search the area carefully but do not uncover anything new.';
    }
    if (is_string($narration) && trim($narration) !== '') {
      $narration = $this->normalizeSearchNarrationLayout($narration);
    }

    return [
      'searched'     => TRUE,
      'roll'         => $roll_result,
      'total'        => $total,
      'dc'           => $search_dc,
      'degree'       => $degree,
      'discoveries'  => $discoveries,
      'sensory_target' => $sensory_result['target'] ?? NULL,
      'sensory_reveals' => $sensory_result['reveals'] ?? [],
      'sensory_status' => $sensory_result['status'] ?? 'unavailable',
      'sensory_context' => $sensory_result['perception'] ?? NULL,
      'quest_discovery' => $quest_discovery,
      'quest_discoveries' => $quest_discoveries,
      'hazard_events' => $hazard_events,
      'mutations'    => (($sensory_result['status'] ?? 'unavailable')
        !== 'unavailable')
        && trim((string) (
          $dungeon_data['active_room_id']
          ?? $dungeon_data['current_room_id']
          ?? ''
        )) !== ''
        ? [[
          'type' => 'room_state',
          'room_id' => (string) (
            $dungeon_data['active_room_id']
            ?? $dungeon_data['current_room_id']
            ?? ''
          ),
        ]]
        : [],
      'narration' => $narration,
    ];
  }

  /**
   * Completes authored clues from an explicit Search in the active room.
   */
  protected function resolveAuthoredSearchClues(int $campaign_id, string $actor_id, array $params, array $dungeon_data): array {
    $room_id = trim((string) ($dungeon_data['active_room_id'] ?? ''));
    if ($room_id === '' || $this->questTracker === NULL) {
      return [];
    }
    $character_id = $this->resolveSearchCampaignCharacterId($campaign_id, $actor_id, $params, $dungeon_data);
    if ($character_id <= 0) {
      return [];
    }
    $room_ids = $this->resolveSearchScopeLocationIds($campaign_id, $actor_id, $dungeon_data);
    $notes = [];
    foreach ($this->questTracker->getCharacterQuestTracking($campaign_id, $character_id) as $quest) {
      if ($quest['status'] !== 'active' || empty($quest['character_id']) || !empty($quest['completed_at'])) {
        continue;
      }
      $phases = json_decode($quest['objective_states'], TRUE, 512, JSON_THROW_ON_ERROR);
      $phase = max(1, (int) $quest['current_phase']);
      $completed = $this->collectSearchCompletedObjectiveIdsThroughPhase($phases, $phase);
      foreach ($phases as $entry) {
        if ((int) $entry['phase'] !== $phase) {
          continue;
        }
        foreach ($this->matchingAuthoredSearchClues($entry['objectives'], $room_ids, $completed) as $objective_id => $note) {
          $result = $this->questTracker->updateObjectiveProgress($campaign_id, $quest['quest_id'], $objective_id, 1, $character_id, explicit_search: TRUE);
          if (empty($result['success'])) {
            throw new \RuntimeException(sprintf('Search clue progress failed for quest %s objective %s: %s', $quest['quest_id'], $objective_id, $result['error'] ?? 'unknown error'));
          }
          if (!empty($result['objective_completed'])) {
            $notes[] = $note;
          }
        }
      }
    }
    return $notes;
  }

  protected function matchingAuthoredSearchClues(array $objectives, array $room_ids, array $completed): array {
    $matches = [];
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $note = trim((string) ($objective['search_narration'] ?? ''));
      if (($objective['type'] ?? '') === 'explore' && $note !== '' && empty($objective['completed'])
        && $this->isSearchObjectiveCurrentlyRevealed($objective)
        && !$this->searchObjectiveHasUnmetDependencies($objective, $completed)
        && in_array($objective['location_id'] ?? $objective['location'] ?? '', $room_ids, TRUE)) {
        $matches[$objective['objective_id']] = $note;
      }
      $matches += $this->matchingAuthoredSearchClues($objective['children'] ?? [], $room_ids, $completed);
    }
    return $matches;
  }

  /**
   * Ensure search narrator output preserves readable quest/discovery spacing.
   */
  protected function normalizeSearchNarrationLayout(string $narration): string {
    $normalized = str_replace(["\r\n", "\r"], "\n", trim($narration));
    if ($normalized === '') {
      return '';
    }

    $normalized = preg_replace('/\.\s+You notice\s+/u', ".\nYou notice ", $normalized) ?? $normalized;
    $normalized = preg_replace('/\s+Objective completed for\s+/u', "\n\nObjective completed for ", $normalized) ?? $normalized;
    $normalized = preg_replace('/\s+Quest completed:\s+/u', "\n\nQuest completed: ", $normalized) ?? $normalized;
    $normalized = preg_replace('/\s+Next step:\s+/u', "\nNext step: ", $normalized) ?? $normalized;
    $normalized = preg_replace("/\n{3,}/", "\n\n", $normalized) ?? $normalized;

    return trim($normalized);
  }

  /**
   * Determine whether the active room still has quest-search collectibles to find.
   */
  protected function hasPendingQuestSearchCollectible(int $campaign_id, string $actor_id, array $params, array $dungeon_data): bool {
    return $this->hasPendingQuestSearchDiscovery($campaign_id, $actor_id, $params, $dungeon_data);
  }

  /**
   * Determine whether the active room still has quest-linked items to find.
   */
  protected function hasPendingQuestSearchDiscovery(int $campaign_id, string $actor_id, array $params, array $dungeon_data): bool {
    $room_id = trim((string) ($params['room_id'] ?? ($dungeon_data['active_room_id'] ?? '')));
    $character_id = $this->resolveSearchCampaignCharacterId($campaign_id, $actor_id, $params, $dungeon_data);
    if ($campaign_id <= 0 || $room_id === '' || $character_id <= 0) {
      return FALSE;
    }

    $quest_template_keys = $this->loadSearchQuestTemplateKeys($campaign_id);
    $quest_target = $this->findNeededSearchCollectibleQuest($campaign_id, $character_id, $this->resolveSearchScopeLocationIds($campaign_id, $actor_id, $dungeon_data));
    if (!$quest_target) {
      return (bool) $this->findNextQuestRelatedSearchItem($campaign_id, $room_id, $quest_template_keys);
    }

    $item_row = $this->findNextSearchCollectibleItem($campaign_id, $room_id, $quest_target);
    return (bool) $item_row || (bool) $this->findNextQuestRelatedSearchItem($campaign_id, $room_id, $quest_template_keys);
  }

  /**
   * Award exactly one needed room collectible on a successful Search check.
   */
  protected function resolveQuestSearchCollectibleDiscovery(int $campaign_id, string $actor_id, array $params, array &$dungeon_data): ?array {
    $room_id = trim((string) ($params['room_id'] ?? ($dungeon_data['active_room_id'] ?? '')));
    $character_id = $this->resolveSearchCampaignCharacterId($campaign_id, $actor_id, $params, $dungeon_data);
    if ($campaign_id <= 0 || $room_id === '' || $character_id <= 0) {
      return NULL;
    }

    $quest_target = $this->findNeededSearchCollectibleQuest($campaign_id, $character_id, $this->resolveSearchScopeLocationIds($campaign_id, $actor_id, $dungeon_data));
    if (!$quest_target) {
      return NULL;
    }

    $item_row = $this->findNextSearchCollectibleItem($campaign_id, $room_id, $quest_target);
    if (!$item_row) {
      return NULL;
    }

    return $this->transferQuestSearchCollectible($campaign_id, $character_id, $item_row, $quest_target);
  }

  /**
   * Award all currently findable room collectibles from one explicit Search.
   */
  protected function resolveAllQuestSearchCollectibleDiscoveries(int $campaign_id, string $actor_id, array $params, array &$dungeon_data): array {
    $discoveries = [];
    while (TRUE) {
      $discovery = $this->resolveNextQuestSearchDiscovery($campaign_id, $actor_id, $params, $dungeon_data, TRUE);
      if (!is_array($discovery) || empty($discovery['item_instance_id'])) {
        break;
      }
      $discoveries[] = $discovery;
    }

    return $discoveries;
  }

  /**
   * Resolve the campaign-character row that owns Search item awards.
   */
  protected function resolveSearchCampaignCharacterId(int $campaign_id, string $actor_id, array $params, array $dungeon_data): int {
    $candidate_ids = [];
    if (!empty($params['character_id'])) {
      $candidate_ids[] = (int) $params['character_id'];
    }

    foreach (($dungeon_data['entities'] ?? []) as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $entity_ids = [
        (string) ($entity['instance_id'] ?? ''),
        (string) ($entity['entity_instance_id'] ?? ''),
        (string) ($entity['state']['metadata']['runtime_entity_id'] ?? ''),
      ];
      if (!in_array($actor_id, $entity_ids, TRUE)) {
        continue;
      }
      $metadata = is_array($entity['state']['metadata'] ?? NULL) ? $entity['state']['metadata'] : [];
      foreach (['campaign_character_id', 'character_id'] as $field) {
        if (!empty($metadata[$field])) {
          $candidate_ids[] = (int) $metadata[$field];
        }
      }
    }

    foreach (array_unique(array_filter($candidate_ids)) as $candidate_id) {
      $exists = $this->database->select('dc_campaign_characters', 'cc')
        ->condition('campaign_id', $campaign_id)
        ->condition('id', $candidate_id)
        ->condition('type', 'pc')
        ->condition('role', 'player')
        ->condition('is_active', 1)
        ->countQuery()
        ->execute()
        ->fetchField();
      if ((int) $exists > 0) {
        return $candidate_id;
      }
    }

    return 0;
  }

  /**
   * Find a collect objective in this room that still needs a Search collectible.
   */
  protected function findNeededSearchCollectibleQuest(int $campaign_id, int $character_id, array $objective_room_ids): ?array {
    $quests = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('q.campaign_id', $campaign_id)
      ->condition('q.status', ['active', 'offered'], 'IN')
      ->orderBy('q.created_at', 'ASC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    foreach ($quests as $quest) {
      $quest_id = trim((string) ($quest['quest_id'] ?? ''));
      if ($quest_id === '') {
        continue;
      }
      if (strtolower(trim((string) ($quest['status'] ?? ''))) === 'offered' && $this->questTracker) {
        $this->questTracker->startQuest($campaign_id, $quest_id, $character_id);
        $quest['status'] = 'active';
      }
      $progress = $this->loadSearchQuestProgress($campaign_id, $quest_id, $character_id);
      $objective_states = $progress
        ? json_decode((string) ($progress['objective_states'] ?? '[]'), TRUE)
        : json_decode((string) ($quest['generated_objectives'] ?? '[]'), TRUE);
      if (!is_array($objective_states)) {
        continue;
      }

      $current_phase = max(1, (int) ($progress['current_phase'] ?? 1));
      $this->backfillDiscoveredExploreObjectives($campaign_id, $quest_id, $character_id, $objective_states, $current_phase, $objective_room_ids);
      $progress = $this->loadSearchQuestProgress($campaign_id, $quest_id, $character_id);
      $objective_states = $progress
        ? json_decode((string) ($progress['objective_states'] ?? '[]'), TRUE)
        : $objective_states;
      if (!is_array($objective_states)) {
        continue;
      }
      $current_phase = max(1, (int) ($progress['current_phase'] ?? $current_phase));
      $objective_ref = $this->findSearchCollectObjective($objective_states, $objective_room_ids, $current_phase);
      if (!$objective_ref) {
        continue;
      }

      $objective = $objective_ref['objective'];
      $target = max(1, (int) ($objective['target_count'] ?? $objective['completion_criteria']['target_count'] ?? 1));
      $objective_id = (string) ($objective['objective_id'] ?? '');
      if ($objective_id === '') {
        continue;
      }
      $quest_source = (string) ($quest['source_template_id'] ?? '');
      $current = max(
        (int) ($objective['current'] ?? 0),
        $this->countCharacterQuestCollectiblesForObjective($campaign_id, $character_id, $quest_id, $objective_id, $quest_source, (string) ($objective['item'] ?? ''))
      );

      $quest_target = [
        'quest' => $quest,
        'quest_id' => $quest_id,
        'quest_name' => (string) ($quest['quest_name'] ?? $quest_id),
        'source_template_id' => $quest_source,
        'objective_id' => $objective_id,
        'objective_item' => (string) ($objective['item'] ?? ''),
        'objective_states' => $objective_states,
        'current_phase' => $current_phase,
        'target' => $target,
        'current' => $current,
        'progress_exists' => (bool) $progress,
      ];

      if ($current >= $target) {
        if ((int) ($objective['current'] ?? 0) < $current || !$progress) {
          $this->syncSearchCollectibleProgress($campaign_id, $character_id, $quest_target, $current);
        }
        continue;
      }

      return $quest_target;
    }

    return NULL;
  }

  /**
   * Load a character progress row for a search-collect quest.
   */
  protected function loadSearchQuestProgress(int $campaign_id, string $quest_id, int $character_id): ?array {
    $row = $this->database->select('dc_campaign_quest_progress', 'qp')
      ->fields('qp')
      ->condition('campaign_id', $campaign_id)
      ->condition('quest_id', $quest_id)
      ->condition('character_id', $character_id)
      ->condition('party_id', NULL, 'IS NULL')
      ->execute()
      ->fetchAssoc();
    return is_array($row) ? $row : NULL;
  }

  /**
   * Location ids a Search by this actor reaches.
   *
   * The active room's own ids plus every authored location (district surface
   * group) within SEARCH_SCOPE_FEET of the searcher, not looking through walls.
   */
  protected function resolveSearchScopeLocationIds(int $campaign_id, string $actor_id, array $dungeon_data): array {
    $room = $this->getActiveRoom($dungeon_data);
    if ($room === NULL) {
      throw new \RuntimeException(sprintf('Search scope: campaign %d has no active room.', $campaign_id));
    }
    $actor = $this->findEntityInDungeon($actor_id, $dungeon_data);
    if (!is_array($actor)) {
      throw new \RuntimeException(sprintf('Search scope: actor %s is not in campaign %d.', $actor_id, $campaign_id));
    }
    $scope = $this->perceptionService()->perceptionScope($actor, $room, self::SEARCH_SCOPE_FEET);
    return array_values(array_unique(array_merge(
      $this->resolveSearchObjectiveRoomIds($campaign_id, (string) $room['room_id']),
      $scope['location_ids']
    )));
  }

  protected function perceptionService(): SensoryPerceptionService {
    return $this->sensoryPerception ?? new SensoryPerceptionService($this->combatEffectModifier);
  }

  /**
   * Resolve the set of canonical room IDs that represent one room.
   */
  protected function resolveSearchObjectiveRoomIds(int $campaign_id, string $room_id): array {
    $normalized_room_id = trim($room_id);
    if ($normalized_room_id === '') {
      return [];
    }

    $room_ids = [$normalized_room_id];
    if (!$this->database->schema()->tableExists('dc_campaign_districts')) {
      return $room_ids;
    }

    $query = $this->database->select('dc_campaign_districts', 'r')
      ->fields('r', ['room_id', 'source_room_id'])
      ->condition('campaign_id', $campaign_id);
    $or = $query->orConditionGroup()
      ->condition('room_id', $normalized_room_id)
      ->condition('source_room_id', $normalized_room_id);
    $rows = $query
      ->condition($or)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    foreach ($rows as $row) {
      foreach (['room_id', 'source_room_id'] as $field) {
        $candidate = trim((string) ($row[$field] ?? ''));
        if ($candidate !== '') {
          $room_ids[] = $candidate;
        }
      }
    }

    return array_values(array_unique($room_ids));
  }

  /**
   * Find a collect objective for the active room.
   */
  protected function findSearchCollectObjective(array $objective_states, array $room_ids, int $current_phase): ?array {
    $completed_objective_ids = $this->collectSearchCompletedObjectiveIdsThroughPhase($objective_states, $current_phase);
    foreach ($objective_states as $phase) {
      if (!is_array($phase)) {
        continue;
      }
      if ((int) ($phase['phase'] ?? 0) !== $current_phase) {
        continue;
      }
      foreach (($phase['objectives'] ?? []) as $objective) {
        $match = $this->findSearchCollectObjectiveNode($objective, $room_ids, $completed_objective_ids);
        if ($match) {
          return [
            'phase' => (int) ($phase['phase'] ?? 1),
            'objective' => $match,
          ];
        }
      }
    }
    return NULL;
  }

  /**
   * Recursively locate a collect objective in a room.
   */
  protected function findSearchCollectObjectiveNode($objective, array $room_ids, array $phase_completed_objective_ids): ?array {
    if (!is_array($objective)) {
      return NULL;
    }

    $type = strtolower((string) ($objective['type'] ?? ''));
    $location = trim((string) ($objective['location_id'] ?? $objective['location'] ?? ''));
    if (
      $type === 'collect'
      && in_array($location, $room_ids, TRUE)
      && empty($objective['completed'])
      && $this->isSearchObjectiveCurrentlyRevealed($objective)
      && !$this->searchObjectiveHasUnmetDependencies($objective, $phase_completed_objective_ids)
    ) {
      return $objective;
    }

    foreach (['objectives', 'children', 'sub_objectives'] as $children_key) {
      foreach (($objective[$children_key] ?? []) as $child) {
        $match = $this->findSearchCollectObjectiveNode($child, $room_ids, $phase_completed_objective_ids);
        if ($match) {
          return $match;
        }
      }
    }

    return NULL;
  }

  /**
   * Count already-carried collectibles for one quest objective.
   */
  protected function countCharacterQuestCollectiblesForObjective(
    int $campaign_id,
    int $character_id,
    string $quest_id,
    string $objective_id,
    string $quest_source = '',
    string $objective_item = ''
  ): int {
    if ($campaign_id <= 0 || $character_id <= 0 || $quest_id === '' || $objective_id === '') {
      return 0;
    }

    $rows = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i', ['state_data', 'quantity', 'item_id'])
      ->condition('campaign_id', $campaign_id)
      ->condition('location_type', ['carried', 'inventory', 'equipped', 'worn', 'stashed'], 'IN')
      ->condition('location_ref', (string) $character_id)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    $count = 0;
    foreach ($rows as $row) {
      $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE);
      $state = is_array($state) ? $state : [];
      if ($this->searchItemMatchesQuestObjective(
        $state,
        $quest_id,
        $objective_id,
        $quest_source,
        $objective_item,
        (string) ($row['item_id'] ?? '')
      )) {
        $count += max(1, (int) ($row['quantity'] ?? 1));
      }
    }
    return $count;
  }

  /**
   * Find the next room item that matches the needed collect quest.
   */
  protected function findNextSearchCollectibleItem(int $campaign_id, string $room_id, array $quest_target): ?array {
    $room_ids = $this->resolveSearchObjectiveRoomIds($campaign_id, $room_id);
    $rows = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('campaign_id', $campaign_id)
      ->condition('location_type', 'room')
      ->condition('location_ref', $room_ids, 'IN')
      ->orderBy('id', 'ASC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    $quest_id = trim((string) ($quest_target['quest_id'] ?? ''));
    $objective_id = trim((string) ($quest_target['objective_id'] ?? ''));
    $quest_source = trim((string) ($quest_target['source_template_id'] ?? ''));
    $objective_item = trim((string) ($quest_target['objective_item'] ?? ''));
    if ($quest_id === '' || $objective_id === '') {
      return NULL;
    }
    foreach ($rows as $row) {
      $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE);
      $state = is_array($state) ? $state : [];
      if ($this->searchItemMatchesQuestObjective($state, $quest_id, $objective_id, $quest_source, $objective_item, (string) ($row['item_id'] ?? ''))) {
        return $row;
      }
    }

    return NULL;
  }

  /**
   * Resolve the next quest-linked room item discoverable by Search.
   */
  protected function resolveNextQuestSearchDiscovery(int $campaign_id, string $actor_id, array $params, array &$dungeon_data, bool $allow_quest_item_fallback = FALSE): ?array {
    $room_id = trim((string) ($params['room_id'] ?? ($dungeon_data['active_room_id'] ?? '')));
    $character_id = $this->resolveSearchCampaignCharacterId($campaign_id, $actor_id, $params, $dungeon_data);
    if ($campaign_id <= 0 || $room_id === '' || $character_id <= 0) {
      return NULL;
    }

    $quest_template_keys = $this->loadSearchQuestTemplateKeys($campaign_id);
    $quest_target = $this->findNeededSearchCollectibleQuest($campaign_id, $character_id, $this->resolveSearchScopeLocationIds($campaign_id, $actor_id, $dungeon_data));
    if ($quest_target) {
      $item_row = $this->findNextSearchCollectibleItem($campaign_id, $room_id, $quest_target);
      if ($item_row) {
        return $this->transferQuestSearchCollectible($campaign_id, $character_id, $item_row, $quest_target);
      }
    }

    if (!$allow_quest_item_fallback) {
      return NULL;
    }

    $quest_item_row = $this->findNextQuestRelatedSearchItem($campaign_id, $room_id, $quest_template_keys);
    if (!$quest_item_row) {
      return NULL;
    }

    return $this->transferQuestSearchCollectible($campaign_id, $character_id, $quest_item_row, NULL);
  }

  /**
   * Find the first quest-linked room item in the active room.
   */
  protected function findNextQuestRelatedSearchItem(int $campaign_id, string $room_id, array $quest_template_keys): ?array {
    $room_ids = $this->resolveSearchObjectiveRoomIds($campaign_id, $room_id);
    $rows = $this->database->select('dc_campaign_item_instances', 'i')
      ->fields('i')
      ->condition('campaign_id', $campaign_id)
      ->condition('location_type', 'room')
      ->condition('location_ref', $room_ids, 'IN')
      ->orderBy('id', 'ASC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    foreach ($rows as $row) {
      $state = json_decode((string) ($row['state_data'] ?? '{}'), TRUE);
      $state = is_array($state) ? $state : [];
      if ($this->isQuestRelatedSearchItem($state, $quest_template_keys)) {
        return $row;
      }
    }

    return NULL;
  }

  /**
   * Determine whether a room item is quest-linked.
   */
  protected function isQuestRelatedSearchItem(array $item_state, array $quest_template_keys): bool {
    $normalized_keys = array_values(array_unique(array_filter(array_map(
      static fn($value): string => strtolower(trim((string) $value)),
      $quest_template_keys
    ))));

    $candidates = [
      (string) ($item_state['quest_association'] ?? ''),
      (string) ($item_state['_spawn']['quest_association'] ?? ''),
      (string) ($item_state['_spawn']['quest_source'] ?? ''),
      (string) ($item_state['source_template_id'] ?? ''),
      (string) ($item_state['_spawn']['quest_id'] ?? ''),
      (string) ($item_state['quest_id'] ?? ''),
    ];
    foreach ($candidates as $candidate) {
      $normalized = strtolower(trim((string) $candidate));
      if ($normalized !== '' && in_array($normalized, $normalized_keys, TRUE)) {
        return TRUE;
      }
    }

    $tags = array_values(array_unique(array_filter(array_map(
      static fn($value): string => strtolower(trim((string) $value)),
      (array) ($item_state['tags'] ?? [])
    ))));
    if (in_array('quest_item', $tags, TRUE)) {
      return TRUE;
    }
    return array_intersect($tags, $normalized_keys) !== [];
  }

  /**
   * Resolve canonical quest template keys for search classification.
   */
  protected function loadSearchQuestTemplateKeys(int $campaign_id): array {
    if ($campaign_id <= 0) {
      return [];
    }

    $rows = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q', ['quest_id', 'source_template_id'])
      ->condition('q.campaign_id', $campaign_id)
      ->condition('q.status', ['lead', 'offered', 'active', 'completed'], 'IN')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC) ?: [];

    $keys = [];
    foreach ($rows as $row) {
      $source_template = strtolower(trim((string) ($row['source_template_id'] ?? '')));
      $quest_id = strtolower(trim((string) ($row['quest_id'] ?? '')));
      if ($source_template !== '') {
        $keys[] = $source_template;
      }
      if ($quest_id !== '') {
        $keys[] = $quest_id;
      }
    }

    return array_values(array_unique($keys));
  }

  /**
   * Transfer one quest-linked room item to the actor's carried inventory.
   */
  protected function transferQuestSearchCollectible(int $campaign_id, int $character_id, array $item_row, ?array $quest_target = NULL): array {
    $state = json_decode((string) ($item_row['state_data'] ?? '{}'), TRUE);
    $state = is_array($state) ? $state : [];
    $raw_item_name = trim((string) ($state['name'] ?? $item_row['item_id'] ?? 'quest item'));
    $item_name = preg_match('/^[a-z0-9]+(?:[_-][a-z0-9]+)+$/', $raw_item_name) === 1
      ? ucwords(str_replace(['_', '-'], ' ', $raw_item_name))
      : $raw_item_name;
    $item_instance_id = (string) $item_row['item_instance_id'];
    $quest_source = trim((string) ($quest_target['source_template_id'] ?? $state['quest_association'] ?? $state['_spawn']['quest_association'] ?? $state['source_template_id'] ?? ''));
    $quest_id = trim((string) ($quest_target['quest_id'] ?? $state['_spawn']['quest_id'] ?? $state['quest_id'] ?? $quest_source));
    $objective_id = trim((string) ($quest_target['objective_id'] ?? $state['objective_id'] ?? $state['_spawn']['objective_id'] ?? ''));

    $transaction = $this->database->startTransaction();
    try {
      $updated = $this->database->update('dc_campaign_item_instances')
        ->fields([
          'location_type' => 'carried',
          'location_ref' => (string) $character_id,
          'updated' => time(),
        ])
        ->condition('id', (int) $item_row['id'])
        ->condition('campaign_id', $campaign_id)
        ->condition('location_type', 'room')
        ->condition('location_ref', (string) ($item_row['location_ref'] ?? ''))
        ->execute();
      if ((int) $updated !== 1) {
        throw new \RuntimeException("Search collectible transfer failed for {$item_instance_id}.");
      }

      $current = 0;
      $target = 1;
      $narrator_notes = [];
      if ($quest_target === NULL && ($quest_id !== '' || $quest_source !== '')) {
        $quest_target = $this->resolveQuestTargetFromMetadata($campaign_id, $character_id, $quest_id, $objective_id, $quest_source);
      }
      if ($quest_target) {
        $progress_state = $this->recordSearchCollectibleProgress($campaign_id, $character_id, $quest_target);
        $current = (int) ($progress_state['current'] ?? 0);
        $target = (int) ($progress_state['target'] ?? 1);
        $narrator_notes = array_values(array_filter((array) ($progress_state['narrator_notes'] ?? []), static fn($note): bool => is_string($note) && trim($note) !== ''));
      }

      return [
        'item_instance_id' => $item_instance_id,
        'item_id' => (string) ($item_row['item_id'] ?? ''),
        'item_name' => $item_name,
        'quest_id' => $quest_id,
        'objective_id' => $objective_id,
        'current' => $current,
        'target' => $target,
        'narration' => sprintf('You notice %s.', $item_name),
        'narrator_notes' => $narrator_notes,
      ];
    }
    catch (\Throwable $e) {
      if (isset($transaction)) {
        $transaction->rollBack();
      }
      throw $e;
    }
  }

  /**
   * Determine whether an item belongs to a quest collect objective.
   */
  protected function searchItemMatchesQuestObjective(
    array $item_state,
    string $quest_id,
    string $objective_id,
    string $quest_source = '',
    string $objective_item = '',
    string $row_item_id = ''
  ): bool {
    $quest_id = trim($quest_id);
    $objective_id = trim($objective_id);
    $quest_source = trim($quest_source);
    if ($quest_id === '' || $objective_id === '') {
      return FALSE;
    }

    $spawn = is_array($item_state['_spawn'] ?? NULL) ? $item_state['_spawn'] : [];
    $state_objective_id = trim((string) ($item_state['objective_id'] ?? $spawn['objective_id'] ?? ''));
    if ($state_objective_id !== '' && $state_objective_id !== $objective_id) {
      return FALSE;
    }

    $state_quest_id = trim((string) ($item_state['quest_id'] ?? $spawn['quest_id'] ?? ''));
    if ($state_quest_id !== '' && $state_quest_id === $quest_id) {
      return TRUE;
    }

    if ($quest_source !== '') {
      $state_quest_source = trim((string) ($item_state['quest_association'] ?? $spawn['quest_source'] ?? $spawn['quest_association'] ?? $item_state['source_template_id'] ?? ''));
      if ($state_quest_source !== '' && $state_quest_source === $quest_source) {
        return TRUE;
      }
    }

    if ($objective_item !== '' && $this->searchObjectiveItemMatchesState($objective_item, $item_state, $row_item_id)) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Determine whether an objective item label/id matches a runtime item state.
   */
  protected function searchObjectiveItemMatchesState(string $objective_item, array $item_state, string $row_item_id = ''): bool {
    $objective_token = $this->normalizeSearchItemToken($objective_item);
    if ($objective_token === '') {
      return FALSE;
    }

    $spawn = is_array($item_state['_spawn'] ?? NULL) ? $item_state['_spawn'] : [];
    $candidates = [
      $row_item_id,
      (string) ($item_state['item_id'] ?? ''),
      (string) ($item_state['id'] ?? ''),
      (string) ($item_state['content_id'] ?? ''),
      (string) ($item_state['name'] ?? ''),
      (string) ($spawn['content_id'] ?? ''),
    ];
    foreach ($candidates as $candidate) {
      $candidate_token = $this->normalizeSearchItemToken((string) $candidate);
      if ($candidate_token !== '' && $candidate_token === $objective_token) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Normalize item labels/ids for deterministic equality matching.
   */
  protected function normalizeSearchItemToken(string $value): string {
    $normalized = strtolower(trim($value));
    $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized) ?? $normalized;
    return trim($normalized, '_');
  }

  /**
   * Backfill discover-style objectives when the room was already discovered.
   */
  protected function backfillDiscoveredExploreObjectives(
    int $campaign_id,
    string $quest_id,
    int $character_id,
    array $objective_states,
    int $current_phase,
    array $active_search_room_ids = []
  ): void {
    if ($campaign_id <= 0 || $character_id <= 0 || $quest_id === '' || !$this->questTracker) {
      return;
    }

    $objective_ids = $this->collectBackfillableDiscoveryObjectiveIds($campaign_id, $objective_states, $current_phase, $active_search_room_ids);
    foreach ($objective_ids as $objective_id) {
      $this->questTracker->updateObjectiveProgress($campaign_id, $quest_id, $objective_id, 1, $character_id);
    }
  }

  /**
   * Collect discovery objective IDs in the active phase that can be auto-completed.
   *
   * @return array<int, string>
   *   Objective ids.
   */
  protected function collectBackfillableDiscoveryObjectiveIds(int $campaign_id, array $objective_states, int $current_phase, array $active_search_room_ids = []): array {
    foreach ($objective_states as $phase) {
      if (!is_array($phase) || (int) ($phase['phase'] ?? 0) !== $current_phase) {
        continue;
      }
      return $this->collectBackfillableDiscoveryObjectiveIdsFromNodes($campaign_id, (array) ($phase['objectives'] ?? []), $active_search_room_ids);
    }

    return [];
  }

  /**
   * Recursively collect backfillable discovery objective IDs.
   *
   * @return array<int, string>
   *   Objective ids.
   */
  protected function collectBackfillableDiscoveryObjectiveIdsFromNodes(int $campaign_id, array $objectives, array $active_search_room_ids = []): array {
    $matches = [];
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      $metric = strtolower(trim((string) ($objective['completion_criteria']['metric'] ?? '')));
      $type = strtolower(trim((string) ($objective['type'] ?? '')));
      $location = trim((string) ($objective['location_id'] ?? $objective['location'] ?? ''));
      if (
        $objective_id !== ''
        && empty($objective['completed'])
        && empty($objective['search_narration'])
        && $this->isSearchObjectiveCurrentlyRevealed($objective)
        && ($metric === 'discovered' || $type === 'explore')
        && $location !== ''
        && $this->searchObjectiveRoomIsDiscovered($campaign_id, $location, $active_search_room_ids)
      ) {
        $matches[] = $objective_id;
      }
      foreach (['objectives', 'children', 'sub_objectives'] as $children_key) {
        if (!is_array($objective[$children_key] ?? NULL)) {
          continue;
        }
        $matches = array_merge(
          $matches,
          $this->collectBackfillableDiscoveryObjectiveIdsFromNodes($campaign_id, $objective[$children_key], $active_search_room_ids)
        );
      }
    }

    return array_values(array_unique($matches));
  }

  /**
   * Determine whether an objective's room has already been discovered.
   */
  protected function searchObjectiveRoomIsDiscovered(int $campaign_id, string $location, array $active_search_room_ids = []): bool {
    $room_ids = $this->resolveSearchObjectiveRoomIds($campaign_id, $location);
    if ($room_ids === []) {
      return FALSE;
    }

    if ($active_search_room_ids !== [] && array_intersect($room_ids, $active_search_room_ids) !== []) {
      return TRUE;
    }

    if (!$this->database->schema()->tableExists('dc_campaign_district_states')) {
      return FALSE;
    }

    $states = $this->database->select('dc_campaign_district_states', 'rs')
      ->fields('rs', ['fog_state'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $room_ids, 'IN')
      ->execute()
      ->fetchCol();

    foreach ($states as $state_json) {
      $state = json_decode((string) $state_json, TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($state)) {
        throw new \UnexpectedValueException('Stored room state must be a JSON object.');
      }
      if (!empty($state['explored'])) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Determine whether one objective is currently revealed to runtime.
   */
  protected function isSearchObjectiveCurrentlyRevealed(array $objective): bool {
    return !array_key_exists('revealed', $objective) || !empty($objective['revealed']) || !empty($objective['completed']);
  }

  /**
   * Collect completed objective IDs from a nested objective tree.
   *
   * @return array<int, string>
   *   Objective ids.
   */
  protected function collectSearchCompletedObjectiveIds(array $objectives): array {
    $ids = [];
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }
      $objective_id = trim((string) ($objective['objective_id'] ?? ''));
      if ($objective_id !== '' && !empty($objective['completed'])) {
        $ids[] = $objective_id;
      }
      foreach (['objectives', 'children', 'sub_objectives'] as $children_key) {
        if (!is_array($objective[$children_key] ?? NULL)) {
          continue;
        }
        $ids = array_merge($ids, $this->collectSearchCompletedObjectiveIds($objective[$children_key]));
      }
    }
    return array_values(array_unique($ids));
  }

  /**
   * Collect completed objective IDs through the active phase boundary.
   *
   * @return array<int, string>
   *   Objective ids completed in any phase up to and including current.
   */
  protected function collectSearchCompletedObjectiveIdsThroughPhase(array $objective_states, int $current_phase): array {
    $ids = [];
    foreach ($objective_states as $phase) {
      if (!is_array($phase)) {
        continue;
      }
      $phase_number = (int) ($phase['phase'] ?? 0);
      if ($phase_number <= 0 || $phase_number > $current_phase) {
        continue;
      }
      $ids = array_merge($ids, $this->collectSearchCompletedObjectiveIds((array) ($phase['objectives'] ?? [])));
    }
    return array_values(array_unique($ids));
  }

  /**
   * Determine whether a collect objective is blocked by unmet dependencies.
   */
  protected function searchObjectiveHasUnmetDependencies(array $objective, array $completed_objective_ids): bool {
    $dependencies = array_values(array_filter(array_map(
      static fn($value): string => trim((string) $value),
      (array) ($objective['depends_on'] ?? [])
    )));
    if ($dependencies === []) {
      return FALSE;
    }

    foreach ($dependencies as $dependency_id) {
      if (!in_array($dependency_id, $completed_objective_ids, TRUE)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Persist capped quest progress for the Search-awarded collectible.
   */
  protected function recordSearchCollectibleProgress(int $campaign_id, int $character_id, array $quest_target): array {
    $target = max(1, (int) $quest_target['target']);
    $current = min($target, max(0, (int) $quest_target['current']));
    if ($current > 0 || empty($quest_target['progress_exists'])) {
      $this->syncSearchCollectibleProgress($campaign_id, $character_id, $quest_target, $current);
    }

    $result = NULL;
    if ($this->questTracker) {
      $result = $this->questTracker->updateObjectiveProgress(
        $campaign_id,
        (string) ($quest_target['quest_id'] ?? ''),
        (string) ($quest_target['objective_id'] ?? ''),
        1,
        $character_id
      );
    }

    if (!is_array($result) || empty($result['success'])) {
      $next_current = min($target, $current + 1);
      $this->syncSearchCollectibleProgress($campaign_id, $character_id, $quest_target, $next_current);
      return [
        'current' => $next_current,
        'target' => $target,
        'narrator_notes' => [],
      ];
    }

    return [
      'current' => min($target, $current + 1),
      'target' => $target,
      'narrator_notes' => array_values(array_filter((array) ($result['narrator_notes'] ?? []), 'is_string')),
    ];
  }

  /**
   * Resolve a searchable collect objective from quest/item metadata fallback.
   */
  protected function resolveQuestTargetFromMetadata(
    int $campaign_id,
    int $character_id,
    string $quest_id,
    string $objective_id,
    string $quest_source = ''
  ): ?array {
    if ($campaign_id <= 0 || $character_id <= 0 || ($quest_id === '' && $quest_source === '')) {
      return NULL;
    }

    $query = $this->database->select('dc_campaign_quests', 'q')
      ->fields('q')
      ->condition('campaign_id', $campaign_id);
    if ($quest_id !== '' && $quest_source !== '' && $quest_id !== $quest_source) {
      $query->condition(
        $query->orConditionGroup()
          ->condition('quest_id', $quest_id)
          ->condition('source_template_id', $quest_source)
      );
    }
    elseif ($quest_id !== '') {
      $query->condition(
        $query->orConditionGroup()
          ->condition('quest_id', $quest_id)
          ->condition('source_template_id', $quest_id)
      );
    }
    else {
      $query->condition('source_template_id', $quest_source);
    }
    $quest = $query->range(0, 1)->execute()->fetchAssoc();
    if (!is_array($quest)) {
      return NULL;
    }

    $resolved_quest_id = trim((string) ($quest['quest_id'] ?? ''));
    if ($resolved_quest_id === '') {
      return NULL;
    }
    $quest_status = strtolower(trim((string) ($quest['status'] ?? '')));
    if ($quest_status === 'offered' && $this->questTracker) {
      $this->questTracker->startQuest($campaign_id, $resolved_quest_id, $character_id);
      $quest['status'] = 'active';
      $quest_status = 'active';
    }
    if ($quest_status !== 'active') {
      return NULL;
    }

    $progress = $this->loadSearchQuestProgress($campaign_id, $resolved_quest_id, $character_id);
    $objective_states = $progress
      ? json_decode((string) ($progress['objective_states'] ?? '[]'), TRUE)
      : json_decode((string) ($quest['generated_objectives'] ?? '[]'), TRUE);
    if (!is_array($objective_states)) {
      return NULL;
    }

    $current_phase = max(1, (int) ($progress['current_phase'] ?? 1));
    $objective_node = $objective_id !== ''
      ? $this->findObjectiveNodeByIdInPhase($objective_states, $objective_id, $current_phase)
      : NULL;
    if (!is_array($objective_node)) {
      foreach ($objective_states as $phase_entry) {
        if (!is_array($phase_entry) || (int) ($phase_entry['phase'] ?? 0) !== $current_phase) {
          continue;
        }
        foreach ((array) ($phase_entry['objectives'] ?? []) as $candidate_obj) {
          if (is_array($candidate_obj) && strtolower((string) ($candidate_obj['type'] ?? '')) === 'collect' && empty($candidate_obj['completed'])) {
            $objective_node = $candidate_obj;
            $objective_id = trim((string) ($candidate_obj['objective_id'] ?? ''));
            break 2;
          }
        }
      }
    }
    if (!is_array($objective_node) || $objective_id === '') {
      return NULL;
    }

    $target = max(1, (int) ($objective_node['target_count'] ?? $objective_node['completion_criteria']['target_count'] ?? 1));
    $resolved_quest_source = $quest_source !== '' ? $quest_source : (string) ($quest['source_template_id'] ?? '');
    $current = max(
      (int) ($objective_node['current'] ?? 0),
      $this->countCharacterQuestCollectiblesForObjective($campaign_id, $character_id, $resolved_quest_id, $objective_id, $resolved_quest_source, (string) ($objective_node['item'] ?? ''))
    );

    return [
      'quest' => $quest,
      'quest_id' => $resolved_quest_id,
      'quest_name' => (string) ($quest['quest_name'] ?? $resolved_quest_id),
      'source_template_id' => $resolved_quest_source,
      'objective_id' => $objective_id,
      'objective_item' => (string) ($objective_node['item'] ?? ''),
      'objective_states' => $objective_states,
      'current_phase' => $current_phase,
      'target' => $target,
      'current' => $current,
      'progress_exists' => (bool) $progress,
    ];
  }

  /**
   * Find an objective node by id in one phase.
   */
  protected function findObjectiveNodeByIdInPhase(array $objective_states, string $objective_id, int $phase): ?array {
    foreach ($objective_states as $phase_entry) {
      if (!is_array($phase_entry) || (int) ($phase_entry['phase'] ?? 0) !== $phase) {
        continue;
      }
      foreach ((array) ($phase_entry['objectives'] ?? []) as $objective) {
        $match = $this->findObjectiveNodeById($objective, $objective_id);
        if ($match !== NULL) {
          return $match;
        }
      }
    }

    return NULL;
  }

  /**
   * Recursively find an objective node by id.
   */
  protected function findObjectiveNodeById($objective, string $objective_id): ?array {
    if (!is_array($objective)) {
      return NULL;
    }
    if (trim((string) ($objective['objective_id'] ?? '')) === $objective_id) {
      return $objective;
    }
    foreach (['objectives', 'children', 'sub_objectives'] as $children_key) {
      foreach ((array) ($objective[$children_key] ?? []) as $child) {
        $match = $this->findObjectiveNodeById($child, $objective_id);
        if ($match !== NULL) {
          return $match;
        }
      }
    }
    return NULL;
  }

  /**
   * Persist quest collect progress with a resolved current value.
   */
  protected function syncSearchCollectibleProgress(int $campaign_id, int $character_id, array $quest_target, int $resolved_current): void {
    $quest = $quest_target['quest'];
    $quest_id = $quest_target['quest_id'];
    $objective_id = $quest_target['objective_id'];
    $objective_states = $quest_target['objective_states'];
    $target = max(1, (int) $quest_target['target']);
    $current = min($target, max(0, $resolved_current));
    $current_phase = max(1, (int) ($quest_target['current_phase'] ?? 1));

    $this->applySearchCollectibleProgressToStates($objective_states, $objective_id, $current, $target, $current_phase);
    if ($this->isSearchQuestPhaseComplete($objective_states, $current_phase) && $this->hasSearchQuestPhase($objective_states, $current_phase + 1)) {
      $current_phase++;
    }

    $now = time();
    if (!empty($quest_target['progress_exists'])) {
      (new CampaignQuestStorage($this->database))->updateProgress($campaign_id, $quest_id, [
        'objective_states' => json_encode($objective_states),
        'current_phase' => $current_phase,
        'last_updated' => $now,
      ], [['character_id', $character_id], ['party_id', NULL, 'IS NULL']]);
    }
    else {
      (new CampaignQuestStorage($this->database))->insertProgress([
        'campaign_id' => $campaign_id,
        'quest_id' => $quest_id,
        'character_id' => $character_id,
        'party_id' => NULL,
        'objective_states' => json_encode($objective_states),
        'current_phase' => $current_phase,
        'started_at' => $now,
        'last_updated' => $now,
      ]);
    }

    if (in_array(strtolower((string) ($quest['status'] ?? '')), ['lead', 'offered'], TRUE)) {
      $this->storylineQuestLifecycleService->setQuestStatusByQuestId(
        $campaign_id,
        $quest_id,
        'active',
        ['lead', 'offered']
      );
    }
  }

  /**
   * Set collect progress in objective states without exceeding the target.
   */
  protected function applySearchCollectibleProgressToStates(array &$objective_states, string $objective_id, int $current, int $target, int $current_phase): bool {
    foreach ($objective_states as &$phase) {
      if (!is_array($phase)) {
        continue;
      }
      if ((int) ($phase['phase'] ?? 0) !== $current_phase) {
        continue;
      }
      if (!is_array($phase['objectives'] ?? NULL)) {
        continue;
      }
      foreach ($phase['objectives'] as &$objective) {
        if ($this->applySearchCollectibleProgressToNode($objective, $objective_id, $current, $target)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Apply progress to one objective node or child.
   */
  protected function applySearchCollectibleProgressToNode(array &$objective, string $objective_id, int $current, int $target): bool {
    if ((string) ($objective['objective_id'] ?? '') === $objective_id) {
      $objective['current'] = $current;
      $objective['target_count'] = $target;
      $objective['completed'] = $current >= $target;
      if (is_array($objective['completion_criteria'] ?? NULL)) {
        $objective['completion_criteria']['target_count'] = $target;
      }
      return TRUE;
    }

    foreach (['objectives', 'children', 'sub_objectives'] as $children_key) {
      if (!is_array($objective[$children_key] ?? NULL)) {
        continue;
      }
      foreach ($objective[$children_key] as &$child) {
        if (is_array($child) && $this->applySearchCollectibleProgressToNode($child, $objective_id, $current, $target)) {
          return TRUE;
        }
      }
    }

    return FALSE;
  }

  /**
   * Check whether all objectives in a phase are complete.
   */
  protected function isSearchQuestPhaseComplete(array $objective_states, int $phase_number): bool {
    foreach ($objective_states as $phase) {
      if ((int) ($phase['phase'] ?? 0) !== $phase_number) {
        continue;
      }
      foreach (($phase['objectives'] ?? []) as $objective) {
        if (!$this->isSearchQuestObjectiveComplete($objective)) {
          return FALSE;
        }
      }
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Determine whether a phase exists in objective states.
   */
  protected function hasSearchQuestPhase(array $objective_states, int $phase_number): bool {
    foreach ($objective_states as $phase) {
      if ((int) ($phase['phase'] ?? 0) === $phase_number) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Recursively check objective completion.
   */
  protected function isSearchQuestObjectiveComplete($objective): bool {
    if (!is_array($objective) || empty($objective['completed'])) {
      return FALSE;
    }
    foreach (['objectives', 'children', 'sub_objectives'] as $children_key) {
      foreach (($objective[$children_key] ?? []) as $child) {
        if (!$this->isSearchQuestObjectiveComplete($child)) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * Process a room transition.
   */
  protected function processRoomTransition(string $actor_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $target_room_id = $params['target_room_id'] ?? NULL;
    if (!$target_room_id) {
      return ['error' => 'No target room specified.'];
    }

    // Track the previous room for event logging.
    $game_state['exploration']['previous_room'] = $dungeon_data['active_room_id'] ?? NULL;

    // Update active room.
    $dungeon_data['active_room_id'] = $target_room_id;
    $dungeon_data['current_room_id'] = $target_room_id;

    // Move the actor entity to the destination room's entry hex.
    $entry_hex = $params['entry_hex'] ?? ['q' => 0, 'r' => 0];
    $entry_facing = isset($params['entry_facing']) ? (int) $params['entry_facing'] : 0;
    $entity = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
    if ($entity) {
      $entity['placement']['hex'] = [
        'q' => (int) ($entry_hex['q'] ?? 0),
        'r' => (int) ($entry_hex['r'] ?? 0),
      ];
      $entity['placement']['room_id'] = $target_room_id;
      $entity['placement']['facing'] = $this->normalizeFacingDirection($entry_facing);
      $entity['placement']['h3_index_res14'] = $this->resolveRoomHexH3IndexRes14(
        $dungeon_data,
        $target_room_id,
        is_array($entry_hex) ? $entry_hex : ['q' => 0, 'r' => 0]
      );
    }

    $auto_sensory_reveal = $this->resolveAutomaticRoomEntrySensoryReveal($actor_id, $dungeon_data);

    // Persist.
    $this->persistDungeonData($campaign_id, $dungeon_data);

    // Auto-create psychology profiles for NPCs in the new room.
    $room_entities = [];
    foreach ($dungeon_data['entities'] ?? [] as $ent) {
      $ent_room = $ent['placement']['room_id'] ?? '';
      if ($ent_room === $target_room_id) {
        $room_entities[] = $ent;
      }
    }
    // Also check room-level entities if stored differently.
    foreach ($dungeon_data['rooms'] ?? [] as $room) {
      if (($room['room_id'] ?? $room['id'] ?? '') === $target_room_id) {
        foreach ($room['entities'] ?? [] as $ent) {
          $room_entities[] = $ent;
        }
        break;
      }
    }
    $room_entry_warmup = [
      'mode' => 'inline',
      'queued_task_ids' => [],
      'queue_depth' => count((array) ($game_state['room_entry_warmup_queue'] ?? [])),
    ];
    if ($room_entities) {
      if ($this->shouldSplitRoomEntryWarmup($campaign_id)) {
        $queued_task_ids = $this->enqueueRoomEntryWarmupTasks(
          $game_state,
          $campaign_id,
          $target_room_id,
          $room_entities
        );
        $room_entry_warmup = [
          'mode' => 'deferred',
          'queued_task_ids' => $queued_task_ids,
          'queue_depth' => count((array) ($game_state['room_entry_warmup_queue'] ?? [])),
        ];
      }
      else {
        try {
          $this->roomChatService->ensureNpcProfiles($campaign_id, $room_entities);
        }
        catch (\Throwable $e) {
          $this->logger->warning('Auto-profile creation failed on room entry: @err', ['@err' => $e->getMessage()]);
        }
      }
    }

    return [
      'transitioned' => TRUE,
      'from_room' => $game_state['exploration']['previous_room'],
      'to_room' => $target_room_id,
      'room_entry_warmup' => $room_entry_warmup,
      'sensory_reveals' => $auto_sensory_reveal['reveals'] ?? [],
      'sensory_narration' => $this->buildRoomEntrySensoryNarration($auto_sensory_reveal),
      'mutations' => [
        ['entity_id' => $actor_id, 'field' => 'placement.room_id', 'to' => $target_room_id],
        ['entity_id' => $actor_id, 'field' => 'placement.hex', 'to' => [
          'q' => (int) ($entry_hex['q'] ?? 0),
          'r' => (int) ($entry_hex['r'] ?? 0),
        ]],
        ['entity_id' => $actor_id, 'field' => 'placement.facing', 'to' => $this->normalizeFacingDirection($entry_facing)],
        ['entity_id' => $actor_id, 'field' => 'placement.h3_index_res14', 'to' => $this->resolveRoomHexH3IndexRes14(
          $dungeon_data,
          $target_room_id,
          is_array($entry_hex) ? $entry_hex : ['q' => 0, 'r' => 0]
        )],
      ],
    ];
  }

  /**
   * Determine whether room-entry warmup should be deferred from transition path.
   */
  protected function shouldSplitRoomEntryWarmup(int $campaign_id): bool {
    $raw = strtolower(trim((string) getenv('DC_ROOM_ENTRY_WARMUP_SPLIT_ENABLED')));
    if (in_array($raw, ['1', 'true', 'yes', 'on'], TRUE)) {
      return TRUE;
    }
    if (in_array($raw, ['0', 'false', 'no', 'off'], TRUE)) {
      return FALSE;
    }

    $config_raw = (string) \Drupal::config('dungeoncrawler_content.settings')->get('room_entry_warmup_split_enabled');
    $config_value = strtolower(trim($config_raw));
    if (in_array($config_value, ['1', 'true', 'yes', 'on'], TRUE)) {
      return TRUE;
    }

    return $this->isLatencyToggleCanaryCampaign($campaign_id);
  }

  /**
   * Determines whether this campaign is in the latency canary cohort.
   */
  protected function isLatencyToggleCanaryCampaign(int $campaign_id): bool {
    if ($campaign_id <= 0) {
      return FALSE;
    }
    $raw = (string) \Drupal::config('dungeoncrawler_content.settings')->get('latency_toggle_canary_campaign_ids');
    if ($raw === '') {
      return FALSE;
    }
    foreach (preg_split('/[\s,]+/', $raw, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $candidate) {
      if ((int) $candidate === $campaign_id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Queue room-entry warmup tasks in game-state for deferred worker lanes.
   *
   * @return array<int,string>
   *   Task IDs queued during this call.
   */
  protected function enqueueRoomEntryWarmupTasks(array &$game_state, int $campaign_id, string $room_id, array $room_entities): array {
    $room_id = trim($room_id);
    if ($campaign_id <= 0 || $room_id === '') {
      return [];
    }

    $npc_entity_refs = [];
    foreach ($room_entities as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      if (strtolower(trim((string) ($entity['entity_type'] ?? ''))) !== 'npc') {
        continue;
      }
      $entity_ref = trim((string) (
        $entity['entity_instance_id']
        ?? $entity['instance_id']
        ?? $entity['id']
        ?? ''
      ));
      if ($entity_ref !== '') {
        $npc_entity_refs[$entity_ref] = TRUE;
      }
    }
    if ($npc_entity_refs === []) {
      return [];
    }

    $task_specs = [
      'ensure_room_npc_psychology_profiles',
      'refresh_room_actor_projection',
      'refresh_institution_membership_projection',
      'prebuild_actor_action_availability_for_room',
    ];
    $queue = is_array($game_state['room_entry_warmup_queue'] ?? NULL)
      ? array_values($game_state['room_entry_warmup_queue'])
      : [];
    $existing = [];
    foreach ($queue as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $task_id = trim((string) ($entry['task_id'] ?? ''));
      if ($task_id !== '') {
        $existing[$task_id] = TRUE;
      }
    }

    $queued_task_ids = [];
    $created_at = date('c');
    foreach ($task_specs as $task_type) {
      $task_id = sprintf('warmup:%d:%s:%s', $campaign_id, $room_id, $task_type);
      if (isset($existing[$task_id])) {
        continue;
      }
      $existing[$task_id] = TRUE;
      $queued_task_ids[] = $task_id;
      $queue[] = [
        'task_id' => $task_id,
        'task_type' => $task_type,
        'campaign_id' => $campaign_id,
        'room_id' => $room_id,
        'status' => 'pending',
        'created_at' => $created_at,
        'source' => 'room_entry_transition',
        'actor_refs' => array_keys($npc_entity_refs),
      ];
    }

    $game_state['room_entry_warmup_queue'] = $queue;
    $game_state['room_entry_warmup'] = [
      'mode' => 'deferred',
      'room_id' => $room_id,
      'queue_depth' => count($queue),
      'queued_at' => $created_at,
    ];

    if ($queued_task_ids !== []) {
      $this->logger->notice(
        'Room-entry warmup queued: campaign={campaign_id} room={room_id} tasks={task_count} queue_depth={queue_depth}',
        [
          'campaign_id' => $campaign_id,
          'room_id' => $room_id,
          'task_count' => count($queued_task_ids),
          'queue_depth' => count($queue),
        ]
      );
    }

    return $queued_task_ids;
  }

  /**
   * Normalize one facing direction into canonical [0..5] range.
   */
  protected function normalizeFacingDirection(int $facing): int {
    $facing = $facing % 6;
    if ($facing < 0) {
      $facing += 6;
    }

    return $facing;
  }

  /**
   * Resolve Res14 H3 index for a room hex coordinate.
   */
  protected function resolveRoomHexH3IndexRes14(array $dungeon_data, string $room_id, array $hex): string {
    $room = $this->findRoomInDungeon($room_id, $dungeon_data);
    if (!is_array($room)) {
      throw new \RuntimeException(sprintf(
        'Exploration transition contract violation: room %s not found while resolving placement H3 index.',
        $room_id
      ));
    }

    $target_q = (int) ($hex['q'] ?? 0);
    $target_r = (int) ($hex['r'] ?? 0);
    foreach ((array) ($room['hexes'] ?? []) as $room_hex) {
      if (!is_array($room_hex)) {
        continue;
      }
      if ((int) ($room_hex['q'] ?? 0) !== $target_q || (int) ($room_hex['r'] ?? 0) !== $target_r) {
        continue;
      }
      $h3_index = trim((string) ($room_hex['h3_index_res14'] ?? $room_hex['h3_index'] ?? ''));
      if ($h3_index === '') {
        throw new \RuntimeException(sprintf(
          'Exploration transition contract violation: room %s hex (%d,%d) missing h3_index_res14.',
          $room_id,
          $target_q,
          $target_r
        ));
      }

      return strtolower($h3_index);
    }

    throw new \RuntimeException(sprintf(
      'Exploration transition contract violation: room %s missing placement hex (%d,%d).',
      $room_id,
      $target_q,
      $target_r
    ));
  }

  /**
   * Process opening a door or passage.
   */
  protected function processOpenPassage(?string $actor_id, ?string $target_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    // Find the connection and mark it passable.
    if (!empty($dungeon_data['connections'])) {
      foreach ($dungeon_data['connections'] as &$conn) {
        $conn_id = $conn['id'] ?? NULL;
        if ($conn_id === $target_id) {
          $conn['is_passable'] = TRUE;
          $conn['is_discovered'] = TRUE;
          break;
        }
      }
      unset($conn);
    }

    // Also check for door entities.
    if ($target_id) {
      $entity = &$this->findEntityInDungeon($target_id, $dungeon_data, TRUE);
      if ($entity) {
        $entity['state']['metadata']['passable'] = TRUE;
      }
    }

    $this->persistDungeonData($campaign_id, $dungeon_data);

    // REQ 2378: Active-trigger hazards fire when PC explicitly takes triggering action.
    $active_hazard_events = [];
    foreach ($this->hazardService->getRoomHazards($dungeon_data) as $hazard_snapshot) {
      $hazard_id_act = $hazard_snapshot['instance_id'] ?? $hazard_snapshot['id'] ?? NULL;
      if (!$hazard_id_act) {
        continue;
      }
      $hazard_ref_act = &$this->hazardService->findHazardByInstanceId($hazard_id_act, $dungeon_data);
      if (!$hazard_ref_act) {
        continue;
      }
      if (!empty($hazard_ref_act['state']['detected'])) {
        continue;
      }
      if (($hazard_ref_act['trigger']['type'] ?? 'passive') !== 'active') {
        continue;
      }
      $trigger_act = $this->hazardService->triggerHazard($hazard_ref_act);
      if ($trigger_act['triggered']) {
        $active_hazard_events[] = [
          'type' => 'hazard_triggered',
          'instance_id' => $hazard_id_act,
          'name' => $hazard_ref_act['name'] ?? $hazard_id_act,
          'effect' => $trigger_act['effect'],
          'via' => 'open_door',
        ];
      }
    }
    $this->persistDungeonData($campaign_id, $dungeon_data);

    return [
      'opened' => TRUE,
      'target' => $target_id,
      'hazard_events' => $active_hazard_events,
      'mutations' => [
        ['entity_id' => $target_id, 'field' => 'passable', 'to' => TRUE],
      ],
    ];
  }

  /**
   * Process a rest action.
   */
  protected function processRest(string $actor_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    if ($campaign_id > 0) {
      if ($this->playerSetup === NULL) {
        throw new \LogicException('Exploration rest requires PlayerSetupService.');
      }
      if ($requirement = $this->playerSetup->restRequirement($campaign_id)) {
        return $requirement;
      }
    }
    $rest_type = $params['rest_type'] ?? 'short';

    if ($rest_type === 'short') {
      // AC-007: Short rest allows Refocus — restore focus points via refocus action.
      // Short rest itself (10 min) does not automatically restore focus; player must
      // take the Refocus exploration activity. This case is a fallback catch-breath rest.
      // REQ dc-cr-vivacious-conduit: 10-minute rest heals con_mod × floor(level/2) HP.
      $mutations = [];
      $vc_healed = 0;
      $entity_sr = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
      if ($entity_sr) {
        $feat_ids = array_column($entity_sr['feats'] ?? [], 'id');
        if (in_array('vivacious-conduit', $feat_ids, TRUE)) {
          $con_mod = (int) ($entity_sr['stats']['con_modifier'] ?? 0);
          $level_sr = max(1, (int) ($entity_sr['stats']['level'] ?? ($entity_sr['level'] ?? 1)));
          $half_level = (int) floor($level_sr / 2);
          $bonus = max(0, $con_mod) * $half_level;
          if ($bonus > 0) {
            $current_hp = (int) ($entity_sr['state']['hit_points']['current'] ?? 0);
            $max_hp = (int) ($entity_sr['state']['hit_points']['max'] ?? 20);
            $new_hp = min($max_hp, $current_hp + $bonus);
            $entity_sr['state']['hit_points']['current'] = $new_hp;
            $vc_healed = $new_hp - $current_hp;
            $this->persistDungeonData($campaign_id, $dungeon_data);
            $mutations[] = ['type' => 'entity_state', 'entity_id' => $actor_id, 'state' => $entity_sr['state']];
          }
        }
      }
      unset($entity_sr);
      return [
        'rested' => TRUE,
        'rest_type' => 'short',
        'vivacious_conduit_healed' => $vc_healed,
        'mutations' => $mutations,
      ];
    }

    // AC-001: Long rest (8 hours) restores all spell slots to maximum.
    $entity_lr = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
    if ($entity_lr) {
      if (!isset($entity_lr['state'])) {
        $entity_lr['state'] = [];
      }
      // Restore all spell slot 'used' counts to 0.
      if (!empty($entity_lr['state']['spell_slots'])) {
        foreach ($entity_lr['state']['spell_slots'] as $level => &$slot) {
          $slot['used'] = 0;
        }
        unset($slot);
      }
      // AC-007: Long rest also restores focus pool to max.
      $fp_max_lr = (int) ($entity_lr['stats']['focus_points_max'] ?? 0);
      if ($fp_max_lr > 0) {
        $entity_lr['state']['focus_points'] = $fp_max_lr;
      }
      $this->persistDungeonData($campaign_id, $dungeon_data);
    }

    return [
      'rested' => TRUE,
      'rest_type' => 'long',
      'spell_slots_restored' => TRUE,
      'mutations' => [],
    ];
  }

  /**
   * Process a spell casting action during exploration.
   */
  protected function processCastSpell(string $actor_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    try {
      return $this->processCanonicalExplorationCastSpell(
        $actor_id,
        $params,
        $game_state,
        $dungeon_data,
        $campaign_id
      );
    }
    catch (\Throwable $exception) {
      return $this->adjudicateExplorationSpellFallback(
        $actor_id,
        $params,
        $dungeon_data,
        $campaign_id,
        $exception->getMessage(),
        $exception
      );
    }
  }

  protected function processCanonicalExplorationCastSpell(
    string $actor_id,
    array $params,
    array &$game_state,
    array &$dungeon_data,
    int $campaign_id
  ): array {
    $spell_name = $params['spell_name'] ?? 'unknown';
    $spell_id = (string) ($params['spell_id'] ?? '');
    $spell_level = (int) ($params['spell_level'] ?? 0);
    $cast_at_level = (int) ($params['cast_at_level'] ?? $spell_level);
    $is_cantrip = !empty($params['is_cantrip']);
    $is_focus_spell = !empty($params['is_focus_spell']);
    $spell_tradition = $params['spell_tradition'] ?? NULL;
    $is_detect_magic = $this->isDetectMagicSpell($spell_name, $spell_id);
    $spell_contract = $this->spellCatalog->getSpell(
      $spell_id !== '' ? $spell_id : (string) $spell_name
    );
    $gm_fallback_reason = $spell_contract === NULL
      ? "Spell '{$spell_name}' is not present in the canonical spell registry."
      : ($this->spellCatalog->requiresGmAdjudication($spell_contract)
        ? "Spell '{$spell_name}' has no canonical execution consumer."
        : '');

    $entity_ep = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
    if (!$entity_ep) {
      return ['cast' => FALSE, 'error' => 'Character not found.', 'mutations' => [], 'narration' => NULL];
    }

    $canonical_identity_ep = $this->resolveCanonicalCharacterIdentity($entity_ep);
    $canonical_character_id_ep = (string) ($canonical_identity_ep['character_id'] ?? '');
    $canonical_instance_id_ep = is_string($canonical_identity_ep['instance_id'] ?? NULL) ? $canonical_identity_ep['instance_id'] : NULL;
    $has_canonical_sheet_ep = ctype_digit($canonical_character_id_ep) && (int) $canonical_character_id_ep > 0;
    $canonical_state_ep = NULL;
    if ($has_canonical_sheet_ep) {
      try {
        $canonical_state_ep = $this->characterStateService->getState(
          $canonical_character_id_ep,
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id_ep
        );
      }
      catch (\InvalidArgumentException $exception) {
        $canonical_state_ep = NULL;
      }
    }

    // AC-002: Tradition validation.
    $char_tradition_ep = $canonical_state_ep['spells']['tradition']
      ?? $canonical_state_ep['spells']['spellcasting_tradition']
      ?? $entity_ep['stats']['spellcasting_tradition']
      ?? NULL;
    if ($spell_tradition && $char_tradition_ep && $spell_tradition !== $char_tradition_ep) {
      return ['cast' => FALSE, 'error' => "Spell tradition '{$spell_tradition}' does not match '{$char_tradition_ep}'.", 'mutations' => [], 'narration' => NULL];
    }

    // AC-006: Cantrips never consume slots.
    if ($is_cantrip) {
      if (!$is_detect_magic && $gm_fallback_reason !== '') {
        return $this->adjudicateExplorationSpellFallback(
          $actor_id,
          $params,
          $dungeon_data,
          $campaign_id,
          $gm_fallback_reason,
          NULL
        );
      }
      return [
        'cast' => TRUE,
        'spell' => $spell_name,
        'is_cantrip' => TRUE,
        'narration' => $is_detect_magic ? $this->buildDetectMagicNarration($campaign_id, $dungeon_data) : NULL,
        'mutations' => [],
      ];
    }

    if (!$has_canonical_sheet_ep || !is_array($canonical_state_ep)) {
      return [
        'cast' => FALSE,
        'error' => 'Canonical character sheet is required for spellcasting resource updates.',
        'mutations' => [],
        'narration' => NULL,
      ];
    }

    // AC-007: Focus spells consume 1 Focus Point.
    if ($is_focus_spell) {
      try {
        $consume_result_ep = $this->characterStateService->castSpell(
          $canonical_character_id_ep,
          $spell_id !== '' ? $spell_id : (string) $spell_name,
          0,
          TRUE,
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id_ep
        );
        $focus_remaining_ep = isset($consume_result_ep['remaining']) ? max(0, (int) $consume_result_ep['remaining']) : NULL;
        $canonical_state_ep = $this->characterStateService->getState(
          $canonical_character_id_ep,
          $campaign_id > 0 ? $campaign_id : NULL,
          $canonical_instance_id_ep
        );
      }
      catch (\InvalidArgumentException $exception) {
        return ['cast' => FALSE, 'error' => $this->normalizeSpellResourceErrorMessage($exception->getMessage(), TRUE, 0), 'mutations' => [], 'narration' => NULL];
      }

      $this->applyCanonicalSpellcastingProjectionToEntity($entity_ep, $canonical_state_ep);
      $this->persistDungeonData($campaign_id, $dungeon_data);
      if ($gm_fallback_reason !== '') {
        return $this->adjudicateExplorationSpellFallback(
          $actor_id,
          $params,
          $dungeon_data,
          $campaign_id,
          $gm_fallback_reason,
          NULL
        );
      }
      return [
        'cast' => TRUE,
        'spell' => $spell_name,
        'is_focus_spell' => TRUE,
        'focus_points_remaining' => max(0, (int) ($focus_remaining_ep ?? 0)),
        'narration' => $is_detect_magic ? $this->buildDetectMagicNarration($campaign_id, $dungeon_data) : NULL,
        'mutations' => [],
      ];
    }

    // Slot-consuming spell.
    $slot_level_ep = $cast_at_level > 0 ? $cast_at_level : $spell_level;
    if ($slot_level_ep < 1) {
      $slot_level_ep = 1;
    }
    $slot_key_ep = (string) $slot_level_ep;
    // AC-003: Prepared casters must have spell prepared.
    $casting_type_ep = strtolower((string) (
      $canonical_state_ep['casting_type']
      ?? $canonical_state_ep['spells']['casting_type']
      ?? $entity_ep['stats']['casting_type']
      ?? 'spontaneous'
    ));
    if ($casting_type_ep === 'prepared') {
      $prepared_ep = $canonical_state_ep['prepared_spells'][$slot_key_ep]
        ?? $canonical_state_ep['state']['prepared_spells'][$slot_key_ep]
        ?? $canonical_state_ep['spells']['prepared_spells'][$slot_key_ep]
        ?? $entity_ep['state']['prepared_spells'][$slot_key_ep]
        ?? [];
      if (!$this->preparedSpellListContainsSpell($prepared_ep, (string) $spell_name, $spell_id)) {
        return ['cast' => FALSE, 'error' => "'{$spell_name}' is not prepared in a level-{$slot_level_ep} slot.", 'mutations' => [], 'narration' => NULL];
      }
    }

    try {
      $consume_result_ep = $this->characterStateService->castSpell(
        $canonical_character_id_ep,
        $spell_id !== '' ? $spell_id : (string) $spell_name,
        $slot_level_ep,
        FALSE,
        $campaign_id > 0 ? $campaign_id : NULL,
        $canonical_instance_id_ep
      );
      $slots_remaining_ep = isset($consume_result_ep['remaining']) ? max(0, (int) $consume_result_ep['remaining']) : NULL;
      $canonical_state_ep = $this->characterStateService->getState(
        $canonical_character_id_ep,
        $campaign_id > 0 ? $campaign_id : NULL,
        $canonical_instance_id_ep
      );
    }
    catch (\InvalidArgumentException $exception) {
      return ['cast' => FALSE, 'error' => $this->normalizeSpellResourceErrorMessage($exception->getMessage(), FALSE, $slot_level_ep), 'mutations' => [], 'narration' => NULL];
    }

    $this->applyCanonicalSpellcastingProjectionToEntity($entity_ep, $canonical_state_ep);
    $this->persistDungeonData($campaign_id, $dungeon_data);
    if ($gm_fallback_reason !== '') {
      return $this->adjudicateExplorationSpellFallback(
        $actor_id,
        $params,
        $dungeon_data,
        $campaign_id,
        $gm_fallback_reason,
        NULL
      );
    }

    return [
      'cast' => TRUE,
      'spell' => $spell_name,
      'spell_level' => $spell_level,
      'cast_at_level' => $slot_level_ep,
      'heightened' => $slot_level_ep > $spell_level,
      'slots_remaining' => max(0, (int) ($slots_remaining_ep ?? 0)),
      'narration' => $is_detect_magic ? $this->buildDetectMagicNarration($campaign_id, $dungeon_data) : NULL,
      'mutations' => [],
    ];
  }

  protected function adjudicateExplorationSpellFallback(
    string $actor_id,
    array $params,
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
    $entity = &$this->findEntityInDungeon($actor_id, $dungeon_data, TRUE);
    if (!is_array($entity)) {
      throw new \RuntimeException(
        'GM spell adjudication actor is unavailable.',
        0,
        $previous
      );
    }
    $identity = $this->resolveCanonicalCharacterIdentity($entity);
    $character_id = (int) ($identity['character_id'] ?? 0);
    if ($character_id <= 0) {
      throw new \RuntimeException(
        'GM spell adjudication requires canonical actor identity.',
        0,
        $previous
      );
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
      $params['spell_description'] ?? $params['description'] ?? ''
    ));
    $prompt = sprintf(
      'Adjudicate the requested exploration spell. Spell: %s. '
      . 'Declared description: %s. Canonical execution did not complete: %s. '
      . 'State what happens plainly and identify any required player or GM '
      . 'choice; do not invent a successful mechanical mutation.',
      $spell_name,
      $description !== '' ? $description : 'No description supplied.',
      $reason
    );
    $adjudication = $this->gmSpellAdjudication->adjudicate(
      [
        'scope' => 'actor',
        'id' => $actor_id,
        'entity_ref' => $actor_id,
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
          'scope' => 'actor',
          'id' => $actor_id,
          'entity_ref' => $actor_id,
        ],
        'runtime_context' => [
          'actor_id' => $actor_id,
          'actor_name' => (string) (
            $entity['state']['metadata']['display_name']
            ?? $entity['name']
            ?? $actor_id
          ),
          'character_id' => $character_id,
          'room_id' => $room_id,
          'target_hex' => $params['target_hex'] ?? NULL,
          'dungeon_data' => $dungeon_data,
        ],
      ]
    );
    return [
      'cast' => TRUE,
      'spell' => $spell_name,
      'gm_fallback' => TRUE,
      'fallback_reason' => $reason,
      'narration' => (string) ($adjudication['narration'] ?? ''),
      'gm_adjudications' => [$adjudication],
      'mutations' => [],
    ];
  }

  /**
   * Determine whether the current spell cast is Detect Magic.
   */
  protected function isDetectMagicSpell(string $spell_name, string $spell_id = ''): bool {
    $normalized_name = strtolower(str_replace(['_', ' '], '-', trim($spell_name)));
    $normalized_id = strtolower(str_replace(['_', ' '], '-', trim($spell_id)));

    return in_array('detect-magic', [$normalized_name, $normalized_id], TRUE);
  }

  /**
   * Build grounded narration for Detect Magic in the active room.
   */
  protected function buildDetectMagicNarration(int $campaign_id, array &$dungeon_data): string {
    $magical_hazards = [];
    foreach ($this->hazardService->getRoomHazards($dungeon_data, TRUE) as $hazard) {
      if (empty($hazard['is_magical'])) {
        continue;
      }
      $magical_hazards[] = (string) ($hazard['name'] ?? $hazard['instance_id'] ?? 'unknown hazard');
    }

    $room_meta = $this->findActiveRoomMeta($dungeon_data);
    $room_inventory = [];
    $active_room_id = (string) ($dungeon_data['active_room_id'] ?? '');
    if ($this->gameplayActionProcessor && $active_room_id !== '') {
      $room_inventory = $this->gameplayActionProcessor->buildRoomInventory(
        $campaign_id,
        $active_room_id,
        $room_meta,
        $dungeon_data
      );
    }

    $magical_items = [];
    foreach (($room_inventory['items'] ?? ($room_meta['items'] ?? [])) as $item) {
      if (!$this->looksLikeMagicalRoomItem($item)) {
        continue;
      }
      $magical_items[] = (string) ($item['name'] ?? 'unknown item');
    }

    $magical_carried_items = [];
    foreach (($room_inventory['storage_owner_details'] ?? []) as $owner_detail) {
      if (($owner_detail['owner_type'] ?? '') === 'room') {
        continue;
      }

      $owner_name = trim((string) ($owner_detail['name'] ?? 'Someone here'));
      $owner_items = [];
      foreach (($owner_detail['items'] ?? []) as $item) {
        if (!$this->looksLikeMagicalRoomItem($item)) {
          continue;
        }
        $owner_items[] = (string) ($item['name'] ?? 'unknown item');
      }

      $owner_items = array_values(array_unique(array_filter($owner_items)));
      if ($owner_items !== []) {
        $magical_carried_items[] = $owner_name . ' carries ' . $this->joinNaturalLanguageList($owner_items) . '.';
      }
    }

    $magical_hazards = array_values(array_unique(array_filter($magical_hazards)));
    $magical_items = array_values(array_unique(array_filter($magical_items)));

    if ($magical_hazards === [] && $magical_items === [] && $magical_carried_items === []) {
      return 'Detect Magic reveals no obvious magical auras in this room.';
    }

    $parts = [];
    if ($magical_items !== []) {
      $parts[] = 'You sense magical auras from ' . $this->joinNaturalLanguageList($magical_items) . '.';
    }
    if ($magical_carried_items !== []) {
      $parts[] = implode(' ', $magical_carried_items);
    }
    if ($magical_hazards !== []) {
      $parts[] = 'A magical hazard aura also clings to ' . $this->joinNaturalLanguageList($magical_hazards) . '.';
    }

    return implode(' ', $parts);
  }

  /**
   * Find the active room metadata block.
   */
  protected function findActiveRoomMeta(array $dungeon_data): array {
    $active_room_id = (string) ($dungeon_data['active_room_id'] ?? '');
    foreach (($dungeon_data['rooms'] ?? []) as $room) {
      if ((string) ($room['room_id'] ?? '') === $active_room_id) {
        return is_array($room) ? $room : [];
      }
    }

    return [];
  }

  /**
   * Conservative heuristic for room items that should register to Detect Magic.
   */
  protected function looksLikeMagicalRoomItem(array $item): bool {
    if (!empty($item['is_magical']) || !empty($item['magical'])) {
      return TRUE;
    }

    $traits = array_map('strtolower', array_filter(array_map('strval', $item['traits'] ?? [])));
    if (array_intersect($traits, ['magical', 'arcane', 'divine', 'occult', 'primal'])) {
      return TRUE;
    }

    $signals = strtolower(implode(' ', array_filter([
      (string) ($item['name'] ?? ''),
      (string) ($item['type'] ?? ''),
      (string) ($item['category'] ?? ''),
      (string) ($item['description'] ?? ''),
    ])));

    foreach (['magic', 'magical', 'wand', 'scroll', 'staff', 'rune', 'talisman', 'potion', 'elixir', 'spellheart'] as $needle) {
      if (str_contains($signals, $needle)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Join a short list into natural language.
   */
  protected function joinNaturalLanguageList(array $values): string {
    $values = array_values(array_filter(array_map('trim', $values), static fn (string $value): bool => $value !== ''));
    if ($values === []) {
      return '';
    }
    if (count($values) === 1) {
      return $values[0];
    }
    if (count($values) === 2) {
      return $values[0] . ' and ' . $values[1];
    }

    $last = array_pop($values);
    return implode(', ', $values) . ', and ' . $last;
  }

  // =========================================================================
  // Helper methods.
  // =========================================================================

  /**
   * Calculates travel speed in feet per minute, modified by terrain (REQ 2290-2291).
   *
   * Speed = base_speed × terrain_multiplier × 10 (10 min/move action assumed).
   * Hustle activity: multiplier ×2 but applies fatigue after 30 min.
   */
  public function calculateTravelSpeed(int $base_speed, string $terrain = 'normal', string $activity = 'search'): array {
    $terrain_multipliers = [
      'normal'   => 1.0,
      'difficult' => 0.5,
      'greater_difficult' => 0.3333,
      'rubble'   => 0.5,
      'crowd'    => 0.5,
    ];
    $multiplier = $terrain_multipliers[$terrain] ?? 1.0;

    $hustle = ($activity === 'hustle');
    if ($hustle) {
      $multiplier *= 2.0;
    }

    $feet_per_minute = $base_speed * $multiplier;

    return [
      'base_speed' => $base_speed,
      'terrain' => $terrain,
      'multiplier' => $multiplier,
      'feet_per_minute' => $feet_per_minute,
      'hustle' => $hustle,
      'fatigue_warning' => $hustle ? 'Hustle causes fatigue after 10 minutes.' : NULL,
    ];
  }

  /**
   * Processes daily preparation (REQ 2304-2305).
   * Takes 1 hour. Restores focus points, spell slots; marks daily abilities ready.
   * AC-001: Restores all spell slots to max.
   * AC-003: Stores prepared_spells from params for prepared casters.
   */
  protected function processDailyPrepare(string $actor_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $prepared = [];

    if (!empty($dungeon_data['entities'])) {
      foreach ($dungeon_data['entities'] as &$entity) {
        $iid = $entity['entity_instance_id'] ?? ($entity['instance_id'] ?? ($entity['id'] ?? NULL));
        if ($iid === $actor_id) {
          if (!isset($entity['state'])) {
            $entity['state'] = [];
          }

          // AC-001: Restore all spell slots to max.
          if (!empty($entity['state']['spell_slots'])) {
            foreach ($entity['state']['spell_slots'] as $level => &$slot) {
              $slot['used'] = 0;
            }
            unset($slot);
            $prepared[] = 'spell_slots';
          }

          // Restore focus points to max.
          $max_focus = (int) ($entity['stats']['focus_points_max'] ?? 0);
          if ($max_focus > 0) {
            $entity['state']['focus_points'] = $max_focus;
            $prepared[] = 'focus_points';
          }

          // AC-003: Store prepared spells for prepared casters.
          $casting_type_dp = $entity['stats']['casting_type'] ?? 'spontaneous';
          if ($casting_type_dp === 'prepared' && !empty($params['prepared_spells'])) {
            $entity['state']['prepared_spells'] = $params['prepared_spells'];
            $prepared[] = 'prepared_spells';
          }

          // Mark daily abilities as ready.
          if (isset($entity['state']['daily_abilities'])) {
            foreach ($entity['state']['daily_abilities'] as &$ability) {
              $ability['used'] = FALSE;
            }
            unset($ability);
            $prepared[] = 'daily_abilities';
          }

          // Record prepare time (REQ 2305: takes 1 hour).
          $entity['state']['last_daily_prepare'] = $game_state['exploration']['time_elapsed_minutes'] ?? 0;
          $this->clearBorrowArcaneSpellRetryBlock($entity);
          break;
        }
      }
      unset($entity);
    }

    // Daily prepare takes 1 hour.
    $this->advanceExplorationTime($game_state, 60, [
      'action_type' => 'daily_prepare',
      'actor_ids' => $actor_id ? [$actor_id] : [],
    ]);

    try {
      $this->database->update('dc_campaign_maps')
        ->fields(['dungeon_data' => json_encode($this->sanitizeTransientTimeState($dungeon_data))])
        ->condition('campaign_id', $campaign_id)
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->error('Failed to persist daily prepare: @error', ['@error' => $e->getMessage()]);
    }

    return [
      'prepared' => $prepared,
      'time_cost_minutes' => 60,
      'mutations' => [],
    ];
  }

  /**
   * Resolve canonical character identity from runtime entity payload.
   *
   * @return array{character_id: string, instance_id: ?string}
   */
  protected function resolveCanonicalCharacterIdentity(array $entity): array {
    $character_id = (string) (
      $entity['state']['metadata']['campaign_character_id']
      ?? $entity['state']['metadata']['character_id']
      ?? $entity['character_id']
      ?? $entity['state']['character_id']
      ?? $entity['entity_ref']['character_id']
      ?? ''
    );
    $instance_id = trim((string) (
      $entity['state']['metadata']['runtime_entity_id']
      ?? $entity['instance_id']
      ?? $entity['entity_instance_id']
      ?? ''
    ));

    return [
      'character_id' => $character_id,
      'instance_id' => $instance_id !== '' ? $instance_id : NULL,
    ];
  }

  /**
   * Mirror canonical spell/focus resources into exploration runtime projection.
   */
  protected function applyCanonicalSpellcastingProjectionToEntity(array &$entity, array $character_state): void {
    $resources = is_array($character_state['resources'] ?? NULL) ? $character_state['resources'] : [];
    if (!isset($entity['state']) || !is_array($entity['state'])) {
      $entity['state'] = [];
    }
    if (!isset($entity['state']['resources']) || !is_array($entity['state']['resources'])) {
      $entity['state']['resources'] = [];
    }

    $spell_slots = is_array($resources['spellSlots'] ?? NULL) ? $resources['spellSlots'] : [];
    if ($spell_slots !== []) {
      $entity['state']['resources']['spellSlots'] = $spell_slots;
      $entity['state']['spell_slots'] = $this->buildLegacySpellSlotProjection($spell_slots);
    }

    $focus_points = is_array($resources['focusPoints'] ?? NULL) ? $resources['focusPoints'] : NULL;
    if (is_array($focus_points)) {
      $focus_max = max(0, (int) ($focus_points['max'] ?? 0));
      $focus_current = max(0, min((int) ($focus_points['current'] ?? $focus_max), $focus_max));
      $entity['state']['resources']['focusPoints'] = [
        'current' => $focus_current,
        'max' => $focus_max,
      ];
      $entity['state']['focus_points'] = $focus_current;
      if (isset($entity['focus_points']) && !is_array($entity['focus_points'])) {
        $entity['focus_points'] = $focus_current;
      }
    }
  }

  /**
   * Build legacy max/current/used spell slot projection from canonical resources.
   */
  protected function buildLegacySpellSlotProjection(array $spell_slots): array {
    $projection = [];
    $append_projection = function (string $rank_key, array $slot_state) use (&$projection): void {
      $normalized_rank = $this->normalizeSpellSlotRankKey($rank_key);
      if ($normalized_rank === NULL) {
        return;
      }
      $max = max(0, (int) ($slot_state['max'] ?? 0));
      $current = max(0, min((int) ($slot_state['current'] ?? $max), $max));
      $projection[$normalized_rank] = [
        'max' => $max,
        'current' => $current,
        'used' => max(0, $max - $current),
      ];
    };

    foreach ($spell_slots as $rank_key => $slot_state) {
      if (!is_array($slot_state)) {
        continue;
      }
      if (array_key_exists('max', $slot_state) || array_key_exists('current', $slot_state)) {
        $append_projection((string) $rank_key, $slot_state);
        continue;
      }
      foreach ($slot_state as $nested_rank_key => $nested_slot_state) {
        if (is_array($nested_slot_state)) {
          $append_projection((string) $nested_rank_key, $nested_slot_state);
        }
      }
    }

    if ($projection !== []) {
      ksort($projection, SORT_NATURAL);
    }
    return $projection;
  }

  protected function normalizeSpellSlotRankKey(string $slot_key): ?string {
    $normalized = strtolower(trim($slot_key));
    return match ($normalized) {
      '1', '1st', 'first' => '1',
      '2', '2nd', 'second' => '2',
      '3', '3rd', 'third' => '3',
      '4', '4th', 'fourth' => '4',
      '5', '5th', 'fifth' => '5',
      '6', '6th', 'sixth' => '6',
      '7', '7th', 'seventh' => '7',
      '8', '8th', 'eighth' => '8',
      '9', '9th', 'ninth' => '9',
      '10', '10th', 'tenth' => '10',
      default => NULL,
    };
  }

  protected function preparedSpellListContainsSpell(array $prepared_list, string $spell_name, string $spell_id = ''): bool {
    $needle_name = $this->normalizeSpellToken($spell_name);
    $needle_id = $this->normalizeSpellToken($spell_id);

    foreach ($prepared_list as $prepared_spell) {
      if (!is_scalar($prepared_spell)) {
        continue;
      }
      $candidate = $this->normalizeSpellToken((string) $prepared_spell);
      if ($candidate === '') {
        continue;
      }
      if ($needle_name !== '' && $candidate === $needle_name) {
        return TRUE;
      }
      if ($needle_id !== '' && $candidate === $needle_id) {
        return TRUE;
      }
    }

    return FALSE;
  }

  protected function normalizeSpellToken(string $value): string {
    $normalized = strtolower(trim($value));
    if ($normalized === '') {
      return '';
    }
    $normalized = str_replace(['_', ' '], '-', $normalized);
    $normalized = preg_replace('/-+/', '-', $normalized) ?? $normalized;
    return trim($normalized, '-');
  }

  protected function normalizeSpellResourceErrorMessage(string $message, bool $is_focus_spell, int $slot_level): string {
    $normalized = strtolower(trim($message));
    if (str_contains($normalized, 'focus point')) {
      return 'No Focus Points remaining.';
    }
    if (str_contains($normalized, 'spell slot')) {
      return sprintf('No level-%d spell slots remaining.', max(1, $slot_level));
    }

    $trimmed = trim($message);
    if ($trimmed !== '') {
      return str_ends_with($trimmed, '.') ? $trimmed : $trimmed . '.';
    }

    return $is_focus_spell
      ? 'No Focus Points remaining.'
      : sprintf('No level-%d spell slots remaining.', max(1, $slot_level));
  }

  /**
   * Read starvation/thirst state from canonical character resources.
   *
   * @return array{daysWithoutFood:int,daysWithoutWater:int,starvationDamagePhase:bool,thirstDamagePhase:bool}
   */
  protected function readCanonicalSurvivalState(array $canonical_state): array {
    $survival = is_array($canonical_state['resources']['survival'] ?? NULL) ? $canonical_state['resources']['survival'] : [];

    return [
      'daysWithoutFood' => max(0, (int) ($survival['daysWithoutFood'] ?? 0)),
      'daysWithoutWater' => max(0, (int) ($survival['daysWithoutWater'] ?? 0)),
      'starvationDamagePhase' => (bool) ($survival['starvationDamagePhase'] ?? FALSE),
      'thirstDamagePhase' => (bool) ($survival['thirstDamagePhase'] ?? FALSE),
    ];
  }

  /**
   * Advances the exploration time tracker.
   */
  protected function advanceExplorationTime(array &$game_state, int $minutes, array $context = []): void {
    if ($minutes <= 0) {
      return;
    }

    if (!empty($game_state[CampaignTimeResolverService::INTERNAL_DEFER_KEY])) {
      $actor_ids = $context['actor_ids'] ?? [];
      if (!is_array($actor_ids)) {
        $actor_ids = [$actor_ids];
      }
      $game_state[CampaignTimeResolverService::INTERNAL_PENDING_EFFECTS_KEY][] = [
        'mode' => 'elapsed',
        'phase' => 'exploration',
        'action_type' => $context['action_type'] ?? 'exploration_action',
        'actor_ids' => array_values(array_unique(array_filter(array_map(
          static fn ($value) => is_scalar($value) ? (string) $value : '',
          $actor_ids
        )))),
        'duration_minutes' => $minutes,
        'concurrency_group' => (string) ($context['concurrency_group'] ?? ''),
        'location_context' => is_array($context['location_context'] ?? NULL) ? $context['location_context'] : [],
      ];
      return;
    }

    if (!isset($game_state['exploration']['time_elapsed_minutes'])) {
      $game_state['exploration']['time_elapsed_minutes'] = 0;
    }
    $game_state['exploration']['time_elapsed_minutes'] += $minutes;
    $this->campaignClockService->advanceClock($game_state, $minutes);
    $this->campaignClockService->syncLegacyGameTime($game_state);
  }

  /**
   * Builds common metadata for deferred exploration time effects.
   */
  protected function buildTimeEffectContext(?string $actor_id, array $params, string $action_type, array $extra = []): array {
    $actor_ids = [];

    if (!empty($params['actor_ids']) && is_array($params['actor_ids'])) {
      $actor_ids = $params['actor_ids'];
    }
    elseif ($actor_id !== NULL && $actor_id !== '') {
      $actor_ids = [$actor_id];
    }

    return $extra + [
      'action_type' => $action_type,
      'actor_ids' => $actor_ids,
      'concurrency_group' => (string) ($params['concurrency_group'] ?? $params['parallel_group'] ?? ''),
    ];
  }

  /**
   * Checks whether entering a room should trigger an encounter.
   *
   * AC-003: Enriches encounter_context with per-character initiative skills.
   * AC-005: Computes surprised enemies for characters using Avoid Notice.
   */
  protected function checkEncounterTrigger(string $room_id, array $dungeon_data, array $game_state = []): array {
    // Check if the room has an encounter template that hasn't been triggered.
    $rooms = $dungeon_data['rooms'] ?? [];
    foreach ($rooms as $room) {
      if (($room['room_id'] ?? '') !== $room_id) {
        continue;
      }

      $gameplay_state = $room['gameplay_state'] ?? [];
      $encounter_template = $gameplay_state['encounter_template'] ?? NULL;
      $encounter_triggered = $gameplay_state['encounter_triggered'] ?? FALSE;

      if ($encounter_template && !$encounter_triggered) {
        // Find hostile entities in the room.
        $hostile_entities = [];
        $entities = $dungeon_data['entities'] ?? [];
        foreach ($entities as $entity) {
          $entity_room = $entity['placement']['room_id'] ?? NULL;
          if ($entity_room === $room_id && $this->isHostileEncounterEntity($entity)) {
            $hostile_entities[] = $entity;
          }
        }

        if (!empty($hostile_entities)) {
          // AC-003: Build per-character initiative skill map from current activities.
          $character_activities = $game_state['exploration']['character_activities'] ?? [];
          $initiative_skills = [];
          foreach ($character_activities as $char_id => $char_activity) {
            $initiative_skills[$char_id] = self::ACTIVITY_INITIATIVE_SKILLS[$char_activity] ?? 'perception';
          }

          // AC-005: Compute surprised enemies (Avoid Notice: Stealth vs enemy Perception).
          $surprised_enemy_ids = [];
          foreach ($character_activities as $char_id => $char_activity) {
            if ($char_activity !== 'avoid_notice') {
              continue;
            }
            // Find the player entity to get their Stealth bonus.
            $player_entity = NULL;
            foreach ($dungeon_data['entities'] ?? [] as $ent) {
              $eid = $ent['entity_instance_id'] ?? ($ent['instance_id'] ?? ($ent['id'] ?? NULL));
              if ($eid === $char_id) {
                $player_entity = $ent;
                break;
              }
            }
            $stealth_bonus = (int) ($player_entity['stats']['stealth']
              ?? $player_entity['state']['skills']['stealth']
              ?? 0);
            $stealth_roll = $this->numberGenerationService->rollPathfinderDie(20) + $stealth_bonus;
            foreach ($hostile_entities as $enemy) {
              $enemy_id = $enemy['entity_instance_id'] ?? ($enemy['instance_id'] ?? ($enemy['id'] ?? NULL));
              if ($enemy_id === NULL) {
                continue;
              }
              $perception_bonus = (int) ($enemy['stats']['perception'] ?? 0);
              $enemy_roll = $this->numberGenerationService->rollPathfinderDie(20) + $perception_bonus;
              if ($enemy_roll < $stealth_roll) {
                $surprised_enemy_ids[] = $enemy_id;
              }
            }
          }

          return [
            'should_trigger' => TRUE,
            'reason' => $encounter_template['reason'] ?? 'Hostile creatures detected!',
            'initiative_skills' => $initiative_skills,
            'surprised_enemies' => array_values(array_unique($surprised_enemy_ids)),
            'encounter_context' => [
              'template' => $encounter_template,
              'enemies' => $hostile_entities,
              'room_id' => $room_id,
            ],
          ];
        }
      }
    }

    return ['should_trigger' => FALSE];
  }

  /**
   * Determines whether an exploration entity should seed a hostile encounter.
   */
  protected function isHostileEncounterEntity(array $entity): bool {
    $content_type = strtolower(trim((string) (
      $entity['content_type']
      ?? $entity['entity_type']
      ?? $entity['entity_ref']['content_type']
      ?? ''
    )));
    $team = strtolower(trim((string) (
      $entity['state']['metadata']['team']
      ?? $entity['state']['team']
      ?? ''
    )));

    if (in_array($team, ['enemy', 'hostile', 'monster'], TRUE)) {
      return TRUE;
    }
    if (in_array($team, ['neutral', 'friendly', 'ally', 'player', 'player_character', 'pc'], TRUE)) {
      return FALSE;
    }

    return $content_type === 'creature';
  }

  /**
   * Finds an entity in dungeon_data by instance_id.
   *
   * @param string $entity_id
   *   The entity instance_id.
   * @param array &$dungeon_data
   *   The dungeon_data payload.
   * @param bool $by_reference
   *   If TRUE, returns by reference for mutation.
   *
   * @return array|null
   *   The entity array, or NULL if not found.
   */
  protected function &findEntityInDungeon(string $entity_id, array &$dungeon_data, bool $by_reference = FALSE): ?array {
    $null = NULL;
    if (empty($dungeon_data['entities'])) {
      return $null;
    }

    foreach ($dungeon_data['entities'] as &$entity) {
      $instance_id = $entity['entity_instance_id'] ?? ($entity['instance_id'] ?? ($entity['id'] ?? NULL));
      if ($instance_id === $entity_id) {
        return $entity;
      }
    }

    return $null;
  }

  /**
   * Resolves the Arcana proficiency rank for Borrow Arcane Spell gating.
   */
  protected function resolveArcanaProficiencyRank(array $params, array $entity): int {
    if (isset($params['arcana_proficiency_rank'])) {
      return (int) $params['arcana_proficiency_rank'];
    }
    if (isset($params['arcana_rank'])) {
      return (int) $params['arcana_rank'];
    }
    if (isset($params['proficiency_rank'])) {
      return (int) $params['proficiency_rank'];
    }
    if (isset($entity['state']['skills']['arcana']['rank'])) {
      return (int) $entity['state']['skills']['arcana']['rank'];
    }
    if (isset($entity['stats']['skills']['arcana']['rank'])) {
      return (int) $entity['stats']['skills']['arcana']['rank'];
    }

    return 0;
  }

  /**
   * Determines whether the actor qualifies as an arcane prepared spellcaster.
   */
  protected function isArcanePreparedSpellcaster(array $entity, array $params): bool {
    if (array_key_exists('is_arcane_prepared_spellcaster', $params)) {
      return !empty($params['is_arcane_prepared_spellcaster']);
    }

    $casting_type = strtolower((string) ($params['casting_type'] ?? ($entity['stats']['casting_type'] ?? '')));
    $tradition = strtolower((string) ($params['spellcasting_tradition'] ?? ($entity['stats']['spellcasting_tradition'] ?? '')));

    return $casting_type === 'prepared' && $tradition === 'arcane';
  }

  /**
   * Returns whether Borrow Arcane Spell is currently retry-blocked.
   */
  protected function isBorrowArcaneSpellRetryBlocked(array $entity): bool {
    return !empty($entity['state']['borrow_arcane_spell_retry_blocked']);
  }

  /**
   * Marks Borrow Arcane Spell as retry-blocked until daily preparation.
   */
  protected function setBorrowArcaneSpellRetryBlocked(array &$entity): void {
    if (!isset($entity['state'])) {
      $entity['state'] = [];
    }
    $entity['state']['borrow_arcane_spell_retry_blocked'] = TRUE;
  }

  /**
   * Clears the Borrow Arcane Spell retry block state.
   */
  protected function clearBorrowArcaneSpellRetryBlock(array &$entity): void {
    if (isset($entity['state']['borrow_arcane_spell_retry_blocked'])) {
      unset($entity['state']['borrow_arcane_spell_retry_blocked']);
    }
  }

  /**
   * Applies NPC attitude adjustments to social check DCs when target data exists.
   */
  protected function applyNpcAttitudeToSocialDc(int $base_dc, array $params, ?string $target_id, array &$dungeon_data): array {
    $attitude = $this->resolveNpcAttitude($params, $target_id, $dungeon_data);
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
   * Resolves a normalized NPC attitude from action params or target entity data.
   */
  protected function resolveNpcAttitude(array $params, ?string $target_id, array &$dungeon_data): ?string {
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

    $target_entity = $this->findEntityInDungeon((string) $npc_target_id, $dungeon_data);
    if (!is_array($target_entity)) {
      return NULL;
    }

    $candidates = [
      $target_entity['attitude'] ?? NULL,
      $target_entity['state']['attitude'] ?? NULL,
      $target_entity['state']['metadata']['attitude'] ?? NULL,
      $target_entity['npc_state']['attitude'] ?? NULL,
      $target_entity['npcPsychology']['attitude'] ?? NULL,
    ];

    foreach ($candidates as $candidate) {
      $normalized = $this->normalizeNpcAttitude($candidate);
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
   * Gets the currently active room from dungeon_data.
   */
  protected function getActiveRoom(array $dungeon_data): ?array {
    $room_index = $this->getActiveRoomIndex($dungeon_data);
    if ($room_index === NULL) {
      return NULL;
    }

    $room = $dungeon_data['rooms'][$room_index] ?? NULL;
    return is_array($room) ? $room : NULL;
  }

  /**
   * Gets the index of the active room within dungeon data.
   */
  protected function getActiveRoomIndex(array $dungeon_data): ?int {
    $active_id = $dungeon_data['active_room_id'] ?? NULL;
    if (!is_string($active_id) || $active_id === '') {
      return NULL;
    }

    return $this->findRoomIndexById($active_id, $dungeon_data);
  }

  /**
   * Find a room index by room_id in dungeon_data.
   */
  protected function findRoomIndexById(string $room_id, array $dungeon_data): ?int {
    if (empty($dungeon_data['rooms']) || !is_array($dungeon_data['rooms'])) {
      return NULL;
    }

    foreach ($dungeon_data['rooms'] as $index => $room) {
      if (($room['room_id'] ?? '') === $room_id) {
        return $index;
      }
    }

    return NULL;
  }

  /**
   * Resolve an optional room sensory reveal from a search action.
   */
  protected function resolveRoomSensorySearch(
    array &$dungeon_data,
    int $total,
    array $params,
    int $default_search_dc,
    ?array $actor = NULL
  ): array {
    $room_index = $this->getActiveRoomIndex($dungeon_data);
    if ($room_index === NULL || !isset($dungeon_data['rooms'][$room_index]) || !is_array($dungeon_data['rooms'][$room_index])) {
      return [
        'status' => 'unavailable',
        'target' => NULL,
        'reveals' => [],
      ];
    }

    if (!isset($dungeon_data['rooms'][$room_index]['gameplay_state']) || !is_array($dungeon_data['rooms'][$room_index]['gameplay_state'])) {
      $dungeon_data['rooms'][$room_index]['gameplay_state'] = [];
    }

    $catalog = $this->ensureRoomSensoryCatalogCached($dungeon_data['rooms'][$room_index], $default_search_dc);
    $gameplay_state = &$dungeon_data['rooms'][$room_index]['gameplay_state'];
    if ($catalog === []) {
      return [
        'status' => 'unavailable',
        'target' => NULL,
        'reveals' => [],
      ];
    }

    $revealed_sensory_details = is_array(
      $gameplay_state['revealed_sensory_details'] ?? NULL
    ) ? $gameplay_state['revealed_sensory_details'] : [];

    $requested_tier = NULL;
    if (array_key_exists('sensory_tier', $params)) {
      $requested_tier = $this->normalizeSensoryTierKey(
        $params['sensory_tier']
      );
      if ($requested_tier === NULL
        || !isset($catalog[$requested_tier])) {
        throw new \InvalidArgumentException(
          "Unsupported Search sensory tier '"
          . (string) $params['sensory_tier']
          . "'."
        );
      }
      $target_tier = !isset(
        $revealed_sensory_details[$requested_tier]
      ) ? $requested_tier : NULL;
    }
    else {
      $target_tier = $this->resolveNextUnrevealedSensoryTier(
        $catalog,
        $revealed_sensory_details
      );
    }

    if ($target_tier === NULL) {
      return [
        'status' => 'complete',
        'target' => NULL,
        'reveals' => [],
      ];
    }

    if (is_array($actor)) {
      $sensory_perception = $this->sensoryPerception
        ?? new SensoryPerceptionService($this->combatEffectModifier);
      $ambient = $sensory_perception->ambientSenseContext(
        $actor,
        $target_tier,
        [
          'light_level' => (string) (
            $dungeon_data['rooms'][$room_index]['lighting']['level']
            ?? 'bright'
          ),
        ]
      );
      if (empty($ambient['available'])) {
        return [
          'status' => 'sense_blocked',
          'target' => [
            'key' => $target_tier,
            'label' => $catalog[$target_tier]['label'],
          ],
          'reveals' => [],
          'ambient_sense' => $ambient,
        ];
      }
    }

    $target = $catalog[$target_tier];
    if ($total < (int) ($target['dc'] ?? $default_search_dc)) {
      return [
        'status' => 'miss',
        'target' => [
          'key' => $target_tier,
          'label' => $target['label'],
          'dc' => (int) ($target['dc'] ?? $default_search_dc),
        ],
        'reveals' => [],
      ];
    }

    $gameplay_state['revealed_sensory_details'] ??= [];
    $gameplay_state['revealed_sensory_details'][$target_tier] = [
      'revealed_at' => date('c'),
      'label' => $target['label'],
      'detail' => $target['text'],
      'dc' => (int) ($target['dc'] ?? $default_search_dc),
    ];

    return [
      'status' => 'revealed',
      'target' => [
        'key' => $target_tier,
        'label' => $target['label'],
        'dc' => (int) ($target['dc'] ?? $default_search_dc),
      ],
      'reveals' => [
        [
          'key' => $target_tier,
          'label' => $target['label'],
          'detail' => $target['text'],
          'dc' => (int) ($target['dc'] ?? $default_search_dc),
        ],
      ],
    ];
  }

  /**
   * Resolve secret room-entry perception tiers until first failure.
   */
  protected function resolveAutomaticRoomEntrySensoryReveal(string $actor_id, array &$dungeon_data): array {
    $room_index = $this->getActiveRoomIndex($dungeon_data);
    $actor = $this->findEntityInDungeon($actor_id, $dungeon_data);
    if ($room_index === NULL || !$actor || !isset($dungeon_data['rooms'][$room_index]) || !is_array($dungeon_data['rooms'][$room_index])) {
      return [
        'status' => 'unavailable',
        'reveals' => [],
      ];
    }

    if (!isset($dungeon_data['rooms'][$room_index]['gameplay_state']) || !is_array($dungeon_data['rooms'][$room_index]['gameplay_state'])) {
      $dungeon_data['rooms'][$room_index]['gameplay_state'] = [];
    }

    $gameplay_state = &$dungeon_data['rooms'][$room_index]['gameplay_state'];
    $default_search_dc = (int) ($gameplay_state['search_dc'] ?? 15);
    $catalog = $this->ensureRoomSensoryCatalogCached($dungeon_data['rooms'][$room_index], $default_search_dc);
    if ($catalog === []) {
      return [
        'status' => 'unavailable',
        'reveals' => [],
      ];
    }

    if (!isset($gameplay_state['revealed_sensory_details']) || !is_array($gameplay_state['revealed_sensory_details'])) {
      $gameplay_state['revealed_sensory_details'] = [];
    }

    $perception_bonus = $this->resolveSearchPerceptionBonus([], is_array($actor) ? $actor : NULL);
    $reveals = [];
    $revealed_from_cache = FALSE;
    $rolled_any = FALSE;

    foreach (array_slice(self::ROOM_SENSORY_TIER_ORDER, 0, self::ROOM_ENTRY_MAX_SENSORY_REVEALS) as $tier_key) {
      if (!isset($catalog[$tier_key])) {
        continue;
      }
      $sensory_perception = $this->sensoryPerception
        ?? new SensoryPerceptionService($this->combatEffectModifier);
      $ambient = $sensory_perception->ambientSenseContext(
        is_array($actor) ? $actor : [],
        $tier_key,
        [
          'light_level' => (string) (
            $dungeon_data['rooms'][$room_index]['lighting']['level']
            ?? 'bright'
          ),
        ]
      );
      if (empty($ambient['available'])) {
        continue;
      }

      $tier = $catalog[$tier_key];
      if (!empty($gameplay_state['revealed_sensory_details'][$tier_key])) {
        $reveals[] = [
          'key' => $tier_key,
          'label' => $tier['label'],
          'detail' => $tier['text'],
          'dc' => (int) ($tier['dc'] ?? $default_search_dc),
          'source' => 'cache',
        ];
        $revealed_from_cache = TRUE;
        continue;
      }

      $rolled_any = TRUE;
      $roll = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $roll + $perception_bonus;
      if ($total < (int) ($tier['dc'] ?? $default_search_dc)) {
        return [
          'status' => $reveals !== [] || $revealed_from_cache ? 'partial' : 'miss',
          'reveals' => $reveals,
        ];
      }

      $gameplay_state['revealed_sensory_details'][$tier_key] = [
        'revealed_at' => date('c'),
        'label' => $tier['label'],
        'detail' => $tier['text'],
        'dc' => (int) ($tier['dc'] ?? $default_search_dc),
      ];
      $reveals[] = [
        'key' => $tier_key,
        'label' => $tier['label'],
        'detail' => $tier['text'],
        'dc' => (int) ($tier['dc'] ?? $default_search_dc),
        'source' => 'secret_check',
      ];
    }

    return [
      'status' => !$rolled_any && $reveals !== [] ? 'cache' : ($reveals !== [] ? 'revealed' : 'miss'),
      'reveals' => $reveals,
    ];
  }

  /**
   * Build authored or cached-derived sensory detail tiers for a room.
   */
  protected function ensureRoomSensoryCatalogCached(array &$room, int $default_search_dc): array {
    $gameplay_state = is_array($room['gameplay_state'] ?? NULL) ? $room['gameplay_state'] : [];
    $configured = is_array($gameplay_state['sensory_details'] ?? NULL) ? $gameplay_state['sensory_details'] : [];
    $catalog = [];

    foreach (self::ROOM_SENSORY_TIER_ORDER as $offset => $tier_key) {
      $configured_tier = is_array($configured[$tier_key] ?? NULL) ? $configured[$tier_key] : [];
      $detail = trim((string) ($configured_tier['text'] ?? $configured_tier['detail'] ?? ''));
      if ($detail === '') {
        $detail = $this->buildDerivedSensoryDetail($room, $tier_key);
      }
      if ($detail === '') {
        continue;
      }

      $entry = [
        'label' => $configured_tier['label'] ?? $this->sensoryTierLabel($tier_key),
        'dc' => isset($configured_tier['dc']) ? (int) $configured_tier['dc'] : ($default_search_dc + ($offset * 5)),
        'text' => $detail,
      ];
      $catalog[$tier_key] = $entry;
      $configured[$tier_key] = $entry;
    }

    $gameplay_state['sensory_details'] = $configured;
    $room['gameplay_state'] = $gameplay_state;

    return $catalog;
  }

  /**
   * Build fallback sensory detail text for existing rooms.
   */
  protected function buildDerivedSensoryDetail(array $room, string $tier_key): string {
    $room_name = trim((string) ($room['name'] ?? 'the room'));
    $terrain = strtolower(trim((string) ($room['terrain']['type'] ?? '')));
    $room_type = strtolower(trim((string) ($room['room_type'] ?? '')));
    $lighting = strtolower(trim((string) (is_array($room['lighting'] ?? NULL) ? ($room['lighting']['level'] ?? '') : ($room['lighting'] ?? ''))));

    return match ($tier_key) {
      'smell' => $this->deriveRoomSmellDetail($room_name, $terrain, $room_type),
      'sound' => $this->deriveRoomSoundDetail($room_name, $terrain, $room_type),
      'taste' => $this->deriveRoomTasteDetail($room_name, $terrain, $room_type),
      'touch_texture' => $this->deriveRoomTouchDetail($room_name, $terrain, $room_type),
      'atmosphere_mood' => $this->deriveRoomAtmosphereDetail($room_name, $lighting, $room_type),
      'stability' => $this->deriveRoomStabilityDetail($room_name, $terrain, $room_type),
      'air_current' => $this->deriveRoomAirCurrentDetail($room_name, $terrain, $room_type),
      'temperature' => $this->deriveRoomTemperatureDetail($room_name, $terrain, $room_type),
      'resonance' => $this->deriveRoomResonanceDetail($room_name, $terrain, $room_type),
      'pressure' => $this->deriveRoomPressureDetail($room_name, $terrain, $room_type),
      default => '',
    };
  }

  /**
   * Resolve the next unrevealed sensory tier.
   */
  protected function resolveNextUnrevealedSensoryTier(array $catalog, array $revealed_details): ?string {
    foreach (self::ROOM_SENSORY_TIER_ORDER as $tier_key) {
      if (isset($catalog[$tier_key]) && empty($revealed_details[$tier_key])) {
        return $tier_key;
      }
    }

    return NULL;
  }

  /**
   * Normalize a sensory tier key from request params.
   */
  protected function normalizeSensoryTierKey(mixed $tier): ?string {
    if (!is_string($tier)) {
      return NULL;
    }

    $normalized = strtolower(trim($tier));
    return match ($normalized) {
      'smell' => 'smell',
      'sound', 'hearing' => 'sound',
      'taste' => 'taste',
      'touch', 'texture', 'touch_texture', 'touch-texture' => 'touch_texture',
      'atmosphere', 'mood', 'atmosphere_mood', 'atmosphere-mood' => 'atmosphere_mood',
      'stability', 'structure' => 'stability',
      'air', 'air_current', 'air-current', 'draft', 'drafts' => 'air_current',
      'temperature', 'heat', 'cold' => 'temperature',
      'resonance', 'echo', 'echoes' => 'resonance',
      'pressure', 'weight' => 'pressure',
      default => NULL,
    };
  }

  /**
   * Human-readable label for a sensory tier.
   */
  protected function sensoryTierLabel(string $tier_key): string {
    return match ($tier_key) {
      'smell' => 'Smell',
      'sound' => 'Sound',
      'taste' => 'Taste',
      'touch_texture' => 'Touch/Texture',
      'atmosphere_mood' => 'Atmosphere/Mood',
      'stability' => 'Stability',
      'air_current' => 'Air Current',
      'temperature' => 'Temperature',
      'resonance' => 'Resonance',
      'pressure' => 'Pressure',
      default => 'Perception',
    };
  }

  /**
   * Build search narration combining sensory and hidden-entity discoveries.
   */
  protected function buildSearchNarration(array $discoveries, array $sensory_result): ?string {
    $parts = [];

    if (!empty($sensory_result['reveals'])) {
      $sensory_lines = array_map(
        fn(array $reveal): string => (string) ($reveal['detail'] ?? ''),
        array_filter($sensory_result['reveals'], fn(array $reveal): bool => trim((string) ($reveal['detail'] ?? '')) !== '')
      );
      if ($sensory_lines !== []) {
        $parts[] = implode(' ', $sensory_lines);
      }
    }
    if ($discoveries !== []) {
      foreach ($discoveries as $discovery) {
        $parts[] = 'You notice ' . (string) ($discovery['name'] ?? $discovery['id'] ?? 'something hidden') . '.';
      }
    }

    return $parts !== [] ? implode(' ', $parts) : NULL;
  }

  /**
   * Resolve the server-owned Search modifier.
   */
  protected function resolveSearchPerceptionBonus(array $params, ?array $actor = NULL): int {
    $activity_bonus = ($params['search_mode'] ?? NULL) === self::SEARCH_MODE_EXPLICIT
      ? self::SEARCH_EXPLICIT_BONUS
      : self::SEARCH_PASSIVE_BONUS;
    return $this->resolveEntityPerceptionBonus($actor ?? []) + $activity_bonus;
  }

  /**
   * Resolve the actor's Perception proficiency rank used for search detection gates.
   */
  protected function resolveSearchPerceptionRank(array $params, ?array $actor = NULL): int {
    if (isset($params['perception_proficiency_rank'])) {
      return (int) $params['perception_proficiency_rank'];
    }
    if (isset($params['perception_rank'])) {
      return (int) $params['perception_rank'];
    }
    if (isset($params['proficiency_rank'])) {
      return (int) $params['proficiency_rank'];
    }
    if (is_array($actor)) {
      if (isset($actor['state']['skills']['perception']['rank'])) {
        return (int) $actor['state']['skills']['perception']['rank'];
      }
      if (isset($actor['stats']['skills']['perception']['rank'])) {
        return (int) $actor['stats']['skills']['perception']['rank'];
      }
    }

    return self::SEARCH_PROFICIENCY_RANK;
  }

  /**
   * Resolve a canonical Perception modifier from runtime actor payloads.
   */
  protected function resolveEntityPerceptionBonus(array $actor): int {
    $candidates = [
      $actor['stats']['perception'] ?? NULL,
      $actor['state']['skills']['perception'] ?? NULL,
      $actor['stats']['skills']['perception'] ?? NULL,
    ];

    foreach ($candidates as $candidate) {
      if (is_numeric($candidate)) {
        return (int) $candidate;
      }
      if (!is_array($candidate)) {
        continue;
      }
      foreach (['modifier', 'bonus', 'total', 'value'] as $key) {
        if (isset($candidate[$key]) && is_numeric($candidate[$key])) {
          return (int) $candidate[$key];
        }
      }
    }

    return 0;
  }

  /**
   * Strip secret Search mechanics from client-facing action responses.
   */
  protected function buildPublicSearchResult(array $result): array {
    $public = ['searched' => TRUE];
    $discoveries = $this->buildPublicSearchDiscoveries($result['discoveries'] ?? []);
    if ($discoveries !== []) {
      $public['discoveries'] = $discoveries;
    }
    return $public;
  }

  /**
   * Build discovery payloads without roll/DC/degree/sense metadata.
   */
  protected function buildPublicSearchDiscoveries(array $discoveries): array {
    return array_values(array_map(
      static fn(array $discovery): array => array_filter([
        'instance_id' => $discovery['instance_id'] ?? NULL,
        'id' => $discovery['id'] ?? NULL,
        'name' => $discovery['name'] ?? NULL,
        'quest_id' => $discovery['quest_id'] ?? NULL,
        'objective_id' => $discovery['objective_id'] ?? NULL,
      ], static fn($value): bool => $value !== NULL && $value !== ''),
      array_filter($discoveries, 'is_array')
    ));
  }

  /**
   * Build narration text for room-entry sensory reveals.
   */
  protected function buildRoomEntrySensoryNarration(array $sensory_result): ?string {
    if (empty($sensory_result['reveals']) || !is_array($sensory_result['reveals'])) {
      return NULL;
    }

    $lines = array_map(
      static fn(array $reveal): string => (string) ($reveal['detail'] ?? ''),
      array_filter($sensory_result['reveals'], static fn(array $reveal): bool => trim((string) ($reveal['detail'] ?? '')) !== '')
    );

    if ($lines === []) {
      return NULL;
    }

    return implode(' ', $lines);
  }

  /**
   * Build deterministic room-entry narration without invoking the AI GM.
   */
  protected function buildDeterministicRoomEntryNarration(array $room): ?string {
    $room_name = trim((string) ($room['name'] ?? ''));
    $description = trim((string) ($room['description'] ?? ''));

    if ($room_name === '' && $description === '') {
      return NULL;
    }
    if ($description === '') {
      return sprintf('You enter %s.', $room_name);
    }
    if ($room_name === '') {
      return $description;
    }

    return sprintf('You enter %s. %s', $room_name, $description);
  }

  /**
   * Derive a fallback smell detail for a room.
   */
  protected function deriveRoomSmellDetail(string $room_name, string $terrain, string $room_type): string {
    if (str_contains($terrain, 'fung')) {
      return 'A damp fungal musk clings to the air.';
    }
    if (str_contains($terrain, 'lava') || str_contains($terrain, 'ash')) {
      return 'Heat carries a sharp mineral tang and the faint bite of smoke.';
    }
    if (str_contains($terrain, 'water') || str_contains($terrain, 'flood')) {
      return 'The air smells damp, stale, and faintly metallic.';
    }
    if (str_contains($room_type, 'crypt') || str_contains($room_type, 'tomb')) {
      return 'The room carries the dry, dusty smell of old stone and long-sealed air.';
    }
    if (str_contains($room_type, 'library')) {
      return 'Dust and old bindings lend the air a papery, brittle smell.';
    }

    return sprintf('A stale, settled scent hangs in %s.', $room_name !== '' ? $room_name : 'the room');
  }

  /**
   * Derive a fallback sound detail for a room.
   */
  protected function deriveRoomSoundDetail(string $room_name, string $terrain, string $room_type): string {
    if (str_contains($terrain, 'water') || str_contains($terrain, 'flood')) {
      return 'Soft dripping water and the faint lap of pooled runoff echo through the chamber.';
    }
    if (str_contains($room_type, 'crypt') || str_contains($room_type, 'tomb')) {
      return 'The room swallows sound until the smallest scrape seems far too loud.';
    }
    if (str_contains($room_type, 'forge') || str_contains($room_type, 'mine')) {
      return 'Every movement answers with a hard, mineral echo from the surrounding stone.';
    }

    return sprintf('Small sounds linger strangely in %s.', $room_name !== '' ? $room_name : 'the room');
  }

  /**
   * Derive a fallback taste detail for a room.
   */
  protected function deriveRoomTasteDetail(string $room_name, string $terrain, string $room_type): string {
    if (str_contains($terrain, 'water') || str_contains($terrain, 'flood')) {
      return 'The damp air leaves a faint metallic taste on the tongue.';
    }
    if (str_contains($terrain, 'ash') || str_contains($terrain, 'lava')) {
      return 'The air tastes dry and gritty, tinged with old smoke.';
    }
    if (str_contains($room_type, 'crypt') || str_contains($room_type, 'tomb')) {
      return 'A dry, dusty taste settles at the back of the mouth.';
    }

    return sprintf('The air in %s leaves a flat mineral taste.', $room_name !== '' ? $room_name : 'the room');
  }

  /**
   * Derive a fallback touch/texture detail for a room.
   */
  protected function deriveRoomTouchDetail(string $room_name, string $terrain, string $room_type): string {
    if (str_contains($terrain, 'crystal')) {
      return 'Nearby surfaces feel cool and sharply faceted under the fingertips.';
    }
    if (str_contains($terrain, 'sand')) {
      return 'Loose grit shifts underfoot and drags against every step.';
    }
    if (str_contains($terrain, 'mud') || str_contains($terrain, 'water')) {
      return 'Moisture beads on the floor and slickens the surrounding stone.';
    }
    if (str_contains($room_type, 'mine') || str_contains($room_type, 'corridor')) {
      return 'The worked surfaces feel rough, chipped, and worn by repeated passage.';
    }

    return sprintf('The surfaces in %s feel uneven and time-worn.', $room_name !== '' ? $room_name : 'the room');
  }

  /**
   * Derive a fallback atmosphere detail for a room.
   */
  protected function deriveRoomAtmosphereDetail(string $room_name, string $lighting, string $room_type): string {
    if ($lighting === 'magical_darkness' || $lighting === 'darkness') {
      return 'The darkness presses in with a claustrophobic, watchful stillness.';
    }
    if ($lighting === 'dim_light') {
      return 'Muted light leaves the room feeling hushed and uncertain.';
    }
    if (str_contains($room_type, 'lair') || str_contains($room_type, 'den')) {
      return 'There is a tense, occupied feeling here, as though something may return at any moment.';
    }

    return sprintf('%s carries a quiet, anticipatory tension.', $room_name !== '' ? $room_name : 'The room');
  }

  /**
   * Derive a fallback stability detail for a room.
   */
  protected function deriveRoomStabilityDetail(string $room_name, string $terrain, string $room_type): string {
    if (str_contains($terrain, 'cracked') || str_contains($terrain, 'rubble')) {
      return 'The floor gives subtle warnings of age, with loose fragments shifting under pressure.';
    }
    if (str_contains($room_type, 'mine') || str_contains($room_type, 'tunnel')) {
      return 'The supports feel serviceable, but the stone carries a faint promise of future collapse.';
    }

    return sprintf('%s feels structurally sound, though worn by time.', $room_name !== '' ? $room_name : 'The room');
  }

  /**
   * Derive a fallback air-current detail for a room.
   */
  protected function deriveRoomAirCurrentDetail(string $room_name, string $terrain, string $room_type): string {
    if (str_contains($room_type, 'corridor') || str_contains($room_type, 'hall')) {
      return 'A thin draft slips through the passage, suggesting open space farther on.';
    }
    if (str_contains($terrain, 'flood') || str_contains($terrain, 'water')) {
      return 'The air hangs heavy and slow, disturbed only by the faintest currents.';
    }

    return sprintf('The air in %s stirs just enough to hint at distant openings.', $room_name !== '' ? $room_name : 'the room');
  }

  /**
   * Derive a fallback temperature detail for a room.
   */
  protected function deriveRoomTemperatureDetail(string $room_name, string $terrain, string $room_type): string {
    if (str_contains($terrain, 'lava') || str_contains($terrain, 'ash')) {
      return 'Heat radiates from the surroundings in dry, oppressive waves.';
    }
    if (str_contains($room_type, 'crypt') || str_contains($room_type, 'tomb')) {
      return 'The chamber is unnaturally cool, as though it has not felt true warmth in ages.';
    }

    return sprintf('%s holds a steady chill against exposed skin.', $room_name !== '' ? $room_name : 'The room');
  }

  /**
   * Derive a fallback resonance detail for a room.
   */
  protected function deriveRoomResonanceDetail(string $room_name, string $terrain, string $room_type): string {
    if (str_contains($terrain, 'crystal')) {
      return 'A faint ringing quality hangs in the space, as if the walls remember every sound.';
    }
    if (str_contains($room_type, 'hall') || str_contains($room_type, 'chamber')) {
      return 'The room carries a broad echo that makes distances feel uncertain.';
    }

    return sprintf('%s answers noise with a muted, lingering resonance.', $room_name !== '' ? $room_name : 'The room');
  }

  /**
   * Derive a fallback pressure detail for a room.
   */
  protected function deriveRoomPressureDetail(string $room_name, string $terrain, string $room_type): string {
    if (str_contains($terrain, 'water') || str_contains($terrain, 'flood')) {
      return 'The humid air presses close, making each breath feel slightly heavier.';
    }
    if (str_contains($room_type, 'vault') || str_contains($room_type, 'crypt')) {
      return 'The enclosed space bears down with a close, sealed weight.';
    }

    return sprintf('%s carries a subtle pressure that makes the space feel close and intent.', $room_name !== '' ? $room_name : 'The room');
  }

  /**
   * Resolves automatic sensory contacts and hidden-object discovery on movement.
   */
  protected function resolveMovementSensoryEvents(
    string $actor_id,
    array $actor,
    array $from_hex,
    array $to_hex,
    array &$dungeon_data,
    array $game_state,
  ): array {
    $room_id = (string) ($dungeon_data['active_room_id'] ?? '');
    $discoveries = [];
    $contacts = [];
    $mutations = [];
    $search_dc = 15;
    $room = $this->getActiveRoom($dungeon_data);
    if (is_array($room)) {
      $search_dc = (int) ($room['gameplay_state']['search_dc'] ?? 15);
    }
    $perception_bonus = (int) $this->resolveEntityPerceptionBonus($actor);
    $perception = $this->sensoryPerception
      ?? new SensoryPerceptionService($this->combatEffectModifier);

    foreach ((array) ($dungeon_data['entities'] ?? []) as &$entity) {
      if (!is_array($entity)) {
        continue;
      }
      $entity_room = (string) (
        $entity['placement']['room_id']
        ?? $room_id
      );
      if ($entity_room !== '' && $room_id !== '' && $entity_room !== $room_id) {
        continue;
      }
      $target_ref = (string) (
        $entity['entity_instance_id']
        ?? $entity['instance_id']
        ?? $entity['id']
        ?? ''
      );
      if ($target_ref === '' || $target_ref === $actor_id) {
        continue;
      }
      $target_hex = $entity['placement']['hex']
        ?? $entity['position']
        ?? NULL;
      if (!is_array($target_hex)
        || !is_numeric($target_hex['q'] ?? NULL)
        || !is_numeric($target_hex['r'] ?? NULL)) {
        continue;
      }
      $target = [
        'q' => (int) $target_hex['q'],
        'r' => (int) $target_hex['r'],
      ];
      $before_distance = $this->axialHexDistanceFeet($from_hex, $target);
      $after_distance = $this->axialHexDistanceFeet($to_hex, $target);

      if ($this->isMovementRuntimeActor($entity)) {
        $detected_before = $perception->resolveDetectionState(
          $actor,
          $entity,
          [
            'distance_ft' => $before_distance,
            'light_level' => (string) ($room['lighting']['level'] ?? 'bright'),
          ]
        );
        $detected_after = $perception->resolveDetectionState(
          $actor,
          $entity,
          [
            'distance_ft' => $after_distance,
            'light_level' => (string) ($room['lighting']['level'] ?? 'bright'),
          ]
        );
        if ($detected_before === 'observed'
          || $detected_before === $detected_after
          || !in_array($detected_after, ['observed', 'hidden'], TRUE)) {
          continue;
        }
        $contacts[] = [
          'entity_ref' => $target_ref,
          'name' => (string) ($entity['name'] ?? $entity['display_name'] ?? $target_ref),
          'detected_state' => $detected_after,
          'distance_ft' => $after_distance,
        ];
        continue;
      }

      $hidden = !empty($entity['hidden'])
        || !empty($entity['state']['hidden'])
        || !empty($entity['state']['metadata']['hidden']);
      if (!$hidden || $before_distance <= self::SEARCH_SCOPE_FEET || $after_distance > self::SEARCH_SCOPE_FEET) {
        continue;
      }
      $roll = $this->numberGenerationService->rollPathfinderDie(20);
      $total = $roll + $perception_bonus;
      $degree = $this->calculateDegreeOfSuccess($total, $search_dc, $roll);
      if (!in_array($degree, ['critical_success', 'success'], TRUE)) {
        continue;
      }
      $entity['hidden'] = FALSE;
      if (isset($entity['state']) && is_array($entity['state'])) {
        if (isset($entity['state']['hidden'])) {
          $entity['state']['hidden'] = FALSE;
        }
        if (isset($entity['state']['metadata']) && is_array($entity['state']['metadata'])) {
          $entity['state']['metadata']['hidden'] = FALSE;
        }
      }
      $discoveries[] = [
        'instance_id' => $target_ref,
        'content_id' => (string) ($entity['content_id'] ?? 'unknown'),
        'name' => (string) ($entity['name'] ?? $entity['display_name'] ?? 'Unknown object'),
      ];
      $mutations[] = [
        'entity_id' => $target_ref,
        'field' => 'state.metadata.hidden',
        'from' => TRUE,
        'to' => FALSE,
      ];
    }
    unset($entity);

    $narration = $discoveries !== []
      ? 'Your movement brings ' . implode(', ', array_map(
        static fn(array $discovery): string => (string) ($discovery['name'] ?? 'an object'),
        $discoveries,
      )) . ' into your senses.'
      : NULL;

    return [
      'discoveries' => $discoveries,
      'encounter_contacts' => $contacts,
      'mutations' => $mutations,
      'narration' => $narration,
    ];
  }

  protected function isMovementRuntimeActor(array $entity): bool {
    $type = strtolower(trim((string) (
      $entity['entity_type']
      ?? $entity['type']
      ?? $entity['entity_ref']['content_type']
      ?? ''
    )));
    return in_array($type, ['actor', 'character', 'pc', 'player', 'npc', 'creature'], TRUE)
      || is_numeric($entity['character_id'] ?? NULL);
  }

  protected function axialHexDistanceFeet(array $a, array $b): int {
    $dq = (int) $b['q'] - (int) $a['q'];
    $dr = (int) $b['r'] - (int) $a['r'];
    return max(abs($dq), abs($dr), abs($dq + $dr)) * SensoryPerceptionService::HEX_FEET;
  }

  /**
   * Reveals hidden entities based on a successful search.
   */
  protected function revealHiddenEntities(array $searcher, array &$dungeon_data, bool $reveal_all = FALSE): array {
    $discoveries = [];
    $active_room_id = $dungeon_data['active_room_id'] ?? NULL;

    if (empty($dungeon_data['entities'])) {
      return $discoveries;
    }
    $room = $this->getActiveRoom($dungeon_data);
    if ($room === NULL) {
      throw new \RuntimeException('Hidden-entity search requires an active room.');
    }
    $in_scope = array_fill_keys(
      $this->perceptionService()->perceptionScope($searcher, $room, self::SEARCH_SCOPE_FEET)['hex_keys'],
      TRUE
    );

    foreach ($dungeon_data['entities'] as &$entity) {
      $entity_room = $entity['placement']['room_id'] ?? NULL;
      $is_hidden = $entity['state']['metadata']['hidden'] ?? FALSE;
      if ($entity_room !== $active_room_id || !$is_hidden) {
        continue;
      }
      $hex = $entity['placement']['hex'] ?? NULL;
      if (!is_array($hex) || !isset($hex['q'], $hex['r'])) {
        throw new \UnexpectedValueException(sprintf('Hidden entity %s has no placement hex.', (string) ($entity['instance_id'] ?? $entity['id'] ?? '?')));
      }

      if (isset($in_scope[((int) $hex['q']) . ':' . ((int) $hex['r'])])) {
        $entity['state']['metadata']['hidden'] = FALSE;
        $discoveries[] = [
          'instance_id' => $entity['instance_id'] ?? $entity['id'] ?? NULL,
          'content_id' => $entity['content_id'] ?? 'unknown',
          'name' => $entity['name'] ?? 'Unknown object',
        ];

        // Only reveal one on normal success; reveal all on crit.
        if (!$reveal_all) {
          break;
        }
      }
    }
    unset($entity);

    return $discoveries;
  }

  /**
   * Calculates PF2e degree of success.
   */
  protected function calculateDegreeOfSuccess(int $total, int $dc, int $natural_roll): string {
    $diff = $total - $dc;
    if ($diff >= 10 || $natural_roll === 20) {
      return 'critical_success';
    }
    if ($diff >= 0) {
      return 'success';
    }
    if ($diff >= -10 && $natural_roll !== 1) {
      return 'failure';
    }
    return 'critical_failure';
  }

  /**
   * Persists dungeon_data to the database.
   */
  protected function persistDungeonData(int $campaign_id, array $dungeon_data): void {
    $dungeon_id = trim((string) (
      $dungeon_data['dungeon_id']
      ?? $dungeon_data['hex_map']['map_id']
      ?? $dungeon_data['map_id']
      ?? ''
    ));
    if ($dungeon_id === '') {
      throw new \RuntimeException(sprintf(
        'Exploration persistence contract violation: dungeon_id is required for campaign %d.',
        $campaign_id
      ));
    }
    $payload = $this->sanitizeTransientTimeState($dungeon_data);
    $updated = $this->dungeonPayloadStatePersistence->mutateStateByDungeonId(
      $campaign_id,
      $dungeon_id,
      static fn(array $existing): array => $payload
    );
    if (!$updated) {
      throw new \RuntimeException(sprintf(
        'Exploration persistence contract violation: shared state lane failed to update campaign %d dungeon %s.',
        $campaign_id,
        $dungeon_id
      ));
    }
  }

  /**
   * Removes coordinator-only transient time keys before mid-action persistence.
   */
  protected function sanitizeTransientTimeState(array $dungeon_data): array {
    if (isset($dungeon_data['game_state']) && is_array($dungeon_data['game_state'])) {
      unset(
        $dungeon_data['game_state'][CampaignTimeResolverService::INTERNAL_DEFER_KEY],
        $dungeon_data['game_state'][CampaignTimeResolverService::INTERNAL_PENDING_EFFECTS_KEY]
      );
    }

    return $dungeon_data;
  }

  /**
   * Finds a room's data in the dungeon_data payload.
   *
   * @param string|null $room_id
   *   The room ID to find.
   * @param array $dungeon_data
   *   The dungeon data payload.
   *
   * @return array|null
   *   Room data array, or NULL if not found.
   */
  protected function findRoomInDungeon(?string $room_id, array $dungeon_data): ?array {
    if ($room_id === NULL) {
      return NULL;
    }

    $room_index = $this->findRoomIndexById($room_id, $dungeon_data);
    if ($room_index === NULL) {
      return NULL;
    }

    $room = $dungeon_data['rooms'][$room_index] ?? NULL;
    return is_array($room) ? $room : NULL;
  }

  /**
   * Checks if this is the first time the player has entered a given room.
   *
   * @param string $room_id
   *   The room ID.
   * @param array $dungeon_data
   *   The dungeon data payload.
   *
   * @return bool
   *   TRUE if no prior room_entered event exists for this room.
   */
  protected function isFirstVisit(string $room_id, array $dungeon_data): bool {
    foreach ($dungeon_data['event_log'] ?? [] as $event) {
      if (($event['type'] ?? '') === 'room_entered') {
        $to_room = $event['data']['to_room'] ?? NULL;
        if ($to_room === $room_id) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * Builds narrator audio for a first-time room entry.
   */
  protected function buildRoomEntryNarrationAudio(array $room, ?string $narration_text = NULL): ?array {
    if (!$this->textToSpeechIntegration || !$this->fileUrlGenerator) {
      return NULL;
    }

    $narration_text = trim((string) $narration_text);
    $description = trim((string) ($room['description'] ?? ''));
    $text = $narration_text !== ''
      ? $narration_text
      : trim(sprintf('%s. %s', (string) ($room['name'] ?? 'New area'), $description));

    if ($text === '') {
      return NULL;
    }

    $result = $this->textToSpeechIntegration->synthesizeSpeech($text, [
      'voice_name' => self::ROOM_ENTRY_NARRATOR_VOICE,
      'audio_encoding' => 'MP3',
      'speaking_rate' => self::ROOM_ENTRY_NARRATOR_SPEAKING_RATE,
      'pitch' => self::ROOM_ENTRY_NARRATOR_PITCH,
      'volume_gain_db' => self::ROOM_ENTRY_NARRATOR_VOLUME_GAIN_DB,
    ]);
    if (empty($result['success'])) {
      $this->logger->warning('Room entry narration synthesis failed for %room: %message', [
        '%room' => (string) ($room['name'] ?? $room['room_id'] ?? 'unknown room'),
        '%message' => (string) ($result['message'] ?? 'Unknown synthesis error'),
      ]);
      return NULL;
    }

    $stored = $this->textToSpeechIntegration->storeAudioResult($result, 'public://forseti-tts-room-entry');
    if (empty($stored['success']) || empty($stored['uri'])) {
      $this->logger->warning('Room entry narration storage failed for %room: %message', [
        '%room' => (string) ($room['name'] ?? $room['room_id'] ?? 'unknown room'),
        '%message' => (string) ($stored['message'] ?? 'Unknown storage error'),
      ]);
      return NULL;
    }

    return [
      'narration_audio_url' => $this->fileUrlGenerator->generateString((string) $stored['uri']),
      'narration_audio_uri' => (string) $stored['uri'],
      'narration_audio_text' => $text,
      'narration_audio_voice' => self::ROOM_ENTRY_NARRATOR_VOICE,
      'narration_audio_speaking_rate' => self::ROOM_ENTRY_NARRATOR_SPEAKING_RATE,
      'narration_audio_pitch' => self::ROOM_ENTRY_NARRATOR_PITCH,
      'narration_audio_volume_gain_db' => self::ROOM_ENTRY_NARRATOR_VOLUME_GAIN_DB,
      'narration_audio_source' => $narration_text !== '' ? 'room_entry' : 'room_description',
    ];
  }

  // =========================================================================
  // NarrationEngine bridge.
  // =========================================================================

  /**
   * Queue a game event through the NarrationEngine for perception filtering.
   *
   * Silently skips if NarrationEngine is not available.
   *
   * @param int $campaign_id
   * @param array $dungeon_data
   * @param array $event
   *   Event array matching NarrationEngine::queueRoomEvent() format.
   * @param string|null $room_id
   *   Override room ID. NULL uses active_room_id.
   *
   * @return array
   *   NarrationEngine result, or empty array if engine unavailable.
   */
  protected function queueNarrationEvent(int $campaign_id, array $dungeon_data, array $event, ?string $room_id = NULL): array {
    if (!$this->narrationEngine) {
      return [];
    }

    $dungeon_id = $dungeon_data['dungeon_id'] ?? $dungeon_data['id'] ?? 0;
    $room_id = $room_id ?? ($dungeon_data['active_room_id'] ?? '');
    $present_characters = NarrationEngine::buildPresentCharacters($dungeon_data, $room_id);

    try {
      return $this->narrationEngine->queueRoomEvent(
        $campaign_id,
        $dungeon_id,
        $room_id,
        $event,
        $present_characters
      );
    }
    catch (\Throwable $e) {
      $this->logger->warning('NarrationEngine queue failed: @err', ['@err' => $e->getMessage()]);
      return [];
    }
  }

  /**
   * Mirror rolled exploration checks into the Dice Log.
   */
  protected function maybeQueueMechanicalSystemLogEntry(array $context): void {
    $campaign_id = (int) ($context['campaign_id'] ?? 0);
    $dungeon_data = is_array($context['dungeon_data'] ?? NULL) ? $context['dungeon_data'] : [];
    $type = (string) ($context['type'] ?? '');
    $actor_id = (string) ($context['actor_id'] ?? '');
    $params = is_array($context['params'] ?? NULL) ? $context['params'] : [];
    $result = is_array($context['result'] ?? NULL) ? $context['result'] : [];

    if (!$this->narrationEngine || $type === 'attack_hazard') {
      return;
    }

    $check_result = $result;
    $logged_action = $type;
    $check_mode = 'explicit';

    // While moving with Search activity, the roll is nested under search_on_move.
    if ($type === 'move' && is_array($result['search_on_move'] ?? NULL)) {
      $check_result = $result['search_on_move'];
      $logged_action = 'search';
      $check_mode = 'automatic';
    }
    elseif ($type === 'search') {
      $requested_mode = strtolower(trim((string) ($params['search_mode'] ?? 'explicit')));
      $check_mode = $requested_mode !== '' ? $requested_mode : 'explicit';
    }

    $dc = isset($check_result['dc']) && is_numeric($check_result['dc']) ? (int) $check_result['dc'] : NULL;
    $total = NULL;
    if (isset($check_result['total']) && is_numeric($check_result['total'])) {
      $total = (int) $check_result['total'];
    }
    elseif (isset($check_result['roll']) && is_numeric($check_result['roll'])) {
      $total = (int) $check_result['roll'];
    }

    if ($dc === NULL || $total === NULL) {
      return;
    }

    $actor_entity = $this->findEntityInDungeon($actor_id, $dungeon_data);
    $actor_name = $actor_entity['name'] ?? $actor_id;
    $degree = isset($check_result['degree']) && is_string($check_result['degree']) ? $check_result['degree'] : 'resolved';
    $skill_name = $this->resolveMechanicalSkillName($logged_action, $params, $check_result);
    if ($skill_name === NULL && $logged_action === 'search') {
      $skill_name = 'perception';
    }

    if ($logged_action === 'search') {
      $detail_label = $check_mode === 'automatic'
        ? 'Automatic Search via Perception'
        : 'Search via Perception';
    }
    else {
      $action_label = ucwords(str_replace('_', ' ', $logged_action));
      $detail_label = $skill_name
        ? sprintf('%s via %s', $action_label, ucwords(str_replace('_', ' ', $skill_name)))
        : $action_label;
    }

    $metadata = [
      'action' => $logged_action,
      'skill' => $skill_name,
      'check_mode' => $check_mode,
      'roll' => isset($check_result['d20']) && is_numeric($check_result['d20']) ? (int) $check_result['d20'] : (isset($check_result['roll']) && is_numeric($check_result['roll']) ? (int) $check_result['roll'] : NULL),
      'total' => $total,
      'dc' => $dc,
      'degree' => $degree,
    ];
    $metadata = array_filter($metadata, static fn($value) => $value !== NULL && $value !== '');

    $this->queueNarrationEvent($campaign_id, $dungeon_data, [
      'type' => 'skill_check_result',
      'speaker' => 'System',
      'speaker_type' => 'system',
      'speaker_ref' => '',
      'content' => sprintf('%s resolves %s (%d vs DC %d: %s).', $actor_name, $detail_label, $total, $dc, $degree),
      'mechanical_data' => $metadata,
      'visibility' => 'public',
    ]);
  }

  /**
   * Determine the most specific skill label available for a rolled action.
   */
  protected function resolveMechanicalSkillName(string $type, array $params, array $result): ?string {
    foreach (['skill_used', 'skill', 'skill_name'] as $key) {
      $value = $result[$key] ?? $params[$key] ?? NULL;
      if (is_string($value) && $value !== '') {
        return strtolower($value);
      }
    }

    return match ($type) {
      'search' => 'perception',
      'squeeze' => 'acrobatics',
      'borrow_arcane_spell' => 'arcana',
      'impersonate', 'lie' => 'deception',
      'command_animal' => 'nature',
      'disable_hazard' => 'thievery',
      'sense_direction', 'track' => 'survival',
      default => NULL,
    };
  }

  /**
   * Processes Treat Wounds exploration activity.
   *
   * REQ 1553–1562: 10-min activity, Trained Medicine + healer's tools.
   * DC/HP restored table: Trained DC 15/2d8, Expert DC 20/2d8+10,
   * Master DC 30/2d8+30, Legendary DC 40/2d8+50.
   * Crit success = double HP. Crit fail = 1d8 damage.
   * 1-hour immunity per target tracked on dungeon_data entity state.
   *
   * @return array
   *   Keys: degree, healed, damage, dc, error (optional), mutations.
   */
  protected function processTreatWounds(string $actor_id, ?string $target_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $med_rank = (int) ($params['medicine_proficiency_rank'] ?? 0);
    if ($med_rank < 1) {
      return ['error' => 'Treat Wounds requires Trained Medicine.', 'degree' => NULL, 'healed' => 0, 'mutations' => []];
    }
    $healing_plaster = NULL;
    if (empty($params['has_healers_tools'])
      && $this->transientCampaignItems !== NULL) {
      $healing_plaster = $this->transientCampaignItems->findUsable(
        $actor_id,
        'spell:healing_plaster',
        $campaign_id,
        'treat_wounds'
      );
    }
    if (empty($params['has_healers_tools']) && $healing_plaster === NULL) {
      return ['error' => 'Treat Wounds requires healer\'s tools.', 'degree' => NULL, 'healed' => 0, 'mutations' => []];
    }

    $effective_target = $target_id ?? $actor_id;

    // REQ 1562: 1-hour immunity per target.
    $now_minutes = $game_state['exploration']['time_elapsed_minutes'] ?? 0;
    foreach ($dungeon_data['entities'] ?? [] as &$entity) {
      if (($entity['entity_id'] ?? $entity['id'] ?? '') === $effective_target) {
        $last_treated = $entity['state']['last_treated_wounds_at'] ?? NULL;
        if ($last_treated !== NULL && ($now_minutes - $last_treated) < 60) {
          $remaining = 60 - ($now_minutes - $last_treated);
          return ['error' => "Target cannot benefit from Treat Wounds for {$remaining} more minutes.", 'degree' => NULL, 'healed' => 0, 'mutations' => []];
        }
        break;
      }
    }
    unset($entity);

    // REQ 2348: Healing is blocked while target is in starvation or thirst damage phase.
    foreach ($dungeon_data['entities'] ?? [] as $entity) {
      $entity_identifiers = [
        $entity['entity_id'] ?? NULL,
        $entity['entity_instance_id'] ?? NULL,
        $entity['instance_id'] ?? NULL,
        $entity['id'] ?? NULL,
      ];
      $matches_target = FALSE;
      foreach ($entity_identifiers as $identifier) {
        if (is_scalar($identifier) && (string) $identifier === (string) $effective_target) {
          $matches_target = TRUE;
          break;
        }
      }
      if (!$matches_target) {
        continue;
      }

      $canonical_identity_tw = $this->resolveCanonicalCharacterIdentity($entity);
      $canonical_character_id_tw = (string) ($canonical_identity_tw['character_id'] ?? '');
      $canonical_instance_id_tw = is_string($canonical_identity_tw['instance_id'] ?? NULL) ? $canonical_identity_tw['instance_id'] : NULL;
      if (ctype_digit($canonical_character_id_tw) && (int) $canonical_character_id_tw > 0) {
        try {
          $canonical_state_tw = $this->characterStateService->getState(
            $canonical_character_id_tw,
            $campaign_id > 0 ? $campaign_id : NULL,
            $canonical_instance_id_tw
          );
          $survival_state_tw = $this->readCanonicalSurvivalState($canonical_state_tw);
          if (!empty($survival_state_tw['thirstDamagePhase'])) {
            return ['error' => 'Healing blocked: target must quench thirst before healing takes effect.', 'degree' => NULL, 'healed' => 0, 'mutations' => []];
          }
          if (!empty($survival_state_tw['starvationDamagePhase'])) {
            return ['error' => 'Healing blocked: target must be fed before healing takes effect.', 'degree' => NULL, 'healed' => 0, 'mutations' => []];
          }
        }
        catch (\InvalidArgumentException $exception) {
          // Fall through to projection check when canonical state cannot be loaded.
        }
      }

      if (!empty($entity['state']['thirst_damage_phase'])) {
        return ['error' => 'Healing blocked: target must quench thirst before healing takes effect.', 'degree' => NULL, 'healed' => 0, 'mutations' => []];
      }
      if (!empty($entity['state']['starvation_damage_phase'])) {
        return ['error' => 'Healing blocked: target must be fed before healing takes effect.', 'degree' => NULL, 'healed' => 0, 'mutations' => []];
      }
      break;
    }

    // DC and healing table (rank: 1=Trained, 2=Expert, 3=Master, 4=Legendary).
    $dc_table   = [1 => 15, 2 => 20, 3 => 30, 4 => 40];
    $hp_bonus   = [1 => 0,  2 => 10, 3 => 30, 4 => 50];
    $rank_key   = min(4, max(1, $med_rank));
    $dc         = (int) ($params['override_dc'] ?? $dc_table[$rank_key]);
    $med_bonus  = (int) ($params['medicine_bonus'] ?? 0);
    $item_bonus = !empty($params['is_improvised_tools']) ? -2 : 0;
    if ($healing_plaster !== NULL) {
      $used_plaster = $this->transientCampaignItems->use(
        (string) $healing_plaster['item_instance_id'],
        $actor_id,
        $campaign_id,
        'treat_wounds'
      );
      $item_bonus += (int) (
        $used_plaster['benefits']['medicine_item_bonus'] ?? 0
      );
    }

    $d20   = $this->numberGenerationService->rollPathfinderDie(20);
    $d8a   = $this->numberGenerationService->rollPathfinderDie(8);
    $d8b   = $this->numberGenerationService->rollPathfinderDie(8);
    $total = $d20 + $med_bonus + $item_bonus;

    // Degree of success (inline — ExplorationPhaseHandler has no combatCalculator).
    if ($d20 === 20 || $total >= $dc + 10) {
      $degree = 'critical_success';
    }
    elseif ($d20 === 1 || $total < $dc - 9) {
      $degree = 'critical_failure';
    }
    elseif ($total >= $dc) {
      $degree = 'success';
    }
    else {
      $degree = 'failure';
    }

    $healed = 0;
    $damage = 0;
    $mutations = [];

    if ($degree === 'critical_success') {
      $healed = (($d8a + $d8b) + $hp_bonus[$rank_key]) * 2;
    }
    elseif ($degree === 'success') {
      $healed = ($d8a + $d8b) + $hp_bonus[$rank_key];
    }
    elseif ($degree === 'critical_failure') {
      // REQ 1561: 1d8 damage instead of healing.
      $damage = $this->numberGenerationService->rollPathfinderDie(8);
    }

    // Record immunity timestamp on entity state.
    foreach ($dungeon_data['entities'] as &$entity) {
      if (($entity['entity_id'] ?? $entity['id'] ?? '') === $effective_target) {
        $entity['state']['last_treated_wounds_at'] = $now_minutes;
        // REQ dc-cr-halfling-heritage-hillock: snack rider — +level HP on a successful Treat Wounds action.
        // Applied once per action (one function call = one result). Success only; failures/crit-fails excluded.
        if ($healed > 0 && ($entity['heritage'] ?? '') === 'hillock') {
          $target_level = max(1, (int) ($entity['level'] ?? ($entity['stats']['level'] ?? 1)));
          $healed += $target_level;
        }
        $mutations[] = ['type' => 'entity_state', 'entity_id' => $effective_target, 'state' => $entity['state']];
        break;
      }
    }
    unset($entity);

    return [
      'degree'   => $degree,
      'healed'   => $healed,
      'damage'   => $damage,
      'dc'       => $dc,
      'd20'      => $d20,
      'total'    => $total,
      'mutations' => $mutations,
    ];
  }

  /**
   * Processes Treat Disease downtime activity.
   *
   * REQ 1563–1568: Requires Trained Medicine + healer's tools.
   * On success/crit-success, target's next disease save is one degree better.
   * Can only be applied once per disease per rest period per target.
   *
   * @return array
   *   Keys: degree, upgraded (bool), dc, error (optional), mutations.
   */
  protected function processTreatDisease(string $actor_id, ?string $target_id, array $params, array &$game_state, array &$dungeon_data, int $campaign_id): array {
    $med_rank = (int) ($params['medicine_proficiency_rank'] ?? 0);
    if ($med_rank < 1) {
      return ['error' => 'Treat Disease requires Trained Medicine.', 'degree' => NULL, 'upgraded' => FALSE, 'mutations' => []];
    }
    if (empty($params['has_healers_tools'])) {
      return ['error' => 'Treat Disease requires healer\'s tools.', 'degree' => NULL, 'upgraded' => FALSE, 'mutations' => []];
    }

    $effective_target = $target_id ?? $actor_id;
    $disease_id = $params['disease_id'] ?? 'disease';

    // REQ 1567: Once per disease per rest period per target.
    $disease_key = $effective_target . ':' . $disease_id;
    if (!empty($game_state['disease_treated'][$disease_key])) {
      return ['error' => 'Already treated this disease for this target during this rest period.', 'degree' => NULL, 'upgraded' => FALSE, 'mutations' => []];
    }

    $dc         = (int) ($params['disease_dc'] ?? 15);
    $med_bonus  = (int) ($params['medicine_bonus'] ?? 0);
    $item_bonus = !empty($params['is_improvised_tools']) ? -2 : 0;

    $d20   = $this->numberGenerationService->rollPathfinderDie(20);
    $total = $d20 + $med_bonus + $item_bonus;

    if ($d20 === 20 || $total >= $dc + 10) {
      $degree = 'critical_success';
    }
    elseif ($d20 === 1 || $total < $dc - 9) {
      $degree = 'critical_failure';
    }
    elseif ($total >= $dc) {
      $degree = 'success';
    }
    else {
      $degree = 'failure';
    }

    $upgraded = in_array($degree, ['critical_success', 'success'], TRUE);
    if ($upgraded) {
      // REQ 1565: Next disease save gets one degree better (checked by save handler).
      $game_state['disease_treated'][$disease_key] = TRUE;
    }

    return [
      'degree'   => $degree,
      'upgraded' => $upgraded,
      'dc'       => $dc,
      'd20'      => $d20,
      'total'    => $total,
      'mutations' => [],
    ];
  }

  /**
   * AC-004: Resolves what a character can see at a given hex.
   *
   * Uses dungeon_data['light_sources'] (bright_radius / dim_radius in feet)
   * and the character's vision type (darkvision / low_light_vision / normal).
   *
   * @param array $entity        The moving entity (for vision type).
   * @param array $hex           Destination hex {'q', 'r'}.
   * @param array $dungeon_data  Dungeon data payload.
   * @return array               Keys: light_level, can_see (bool), vision_type.
   */
  protected function resolveCharacterVisibility(array $entity, array $hex, array $dungeon_data): array {
    $light_level = $this->resolveLightLevel($hex, $dungeon_data);

    $greater_darkvision = !empty($entity['stats']['greater_darkvision'])
      || !empty($entity['state']['senses']['greater_darkvision']);
    $darkvision = !empty($entity['stats']['darkvision'])
      || !empty($entity['state']['senses']['darkvision']);
    $actor_ref = (string) (
      $entity['entity_instance_id']
      ?? $entity['instance_id']
      ?? $entity['entity_id']
      ?? $entity['id']
      ?? ''
    );
    if (!$darkvision
      && $this->combatEffectModifier !== NULL) {
      $darkvision = $this->combatEffectModifier
        ->adaptsToEnvironment($actor_ref, 'darkvision');
    }
    $low_light   = !empty($entity['stats']['low_light_vision'])
      || !empty($entity['state']['senses']['low_light_vision']);

    if ($greater_darkvision) {
      $vision_type = 'greater_darkvision';
    }
    elseif ($darkvision) {
      $vision_type = 'darkvision';
    }
    elseif ($low_light) {
      $vision_type = 'low_light_vision';
    }
    else {
      $vision_type = 'normal';
    }

    $can_see = match ($light_level) {
      'bright' => TRUE,
      'dim'    => $vision_type !== 'normal',
      'dark'   => in_array($vision_type, ['darkvision', 'greater_darkvision'], TRUE),
      default  => TRUE,
    };

    return [
      'light_level' => $light_level,
      'can_see'     => $can_see,
      'vision_type' => $vision_type,
    ];
  }

  /**
   * AC-004: Resolves the effective light level at a hex position.
   *
   * Mirrors CombatEngine::resolveLightLevel() for use during exploration.
   * dungeon_data['light_sources'] = [['hex'=>{'q','r'},'bright_radius'=>ft,'dim_radius'=>ft],…]
   * Fallback: room ambient lighting → bright.
   *
   * @param array $hex          Target hex {'q', 'r'}.
   * @param array $dungeon_data Dungeon data payload.
   * @return string             'bright'|'dim'|'dark'.
   */
  protected function resolveLightLevel(array $hex, array $dungeon_data): string {
    foreach ($dungeon_data['light_sources'] ?? [] as $source) {
      if (!isset($source['hex'])) {
        continue;
      }
      $dq = (int) $hex['q'] - (int) $source['hex']['q'];
      $dr = (int) $hex['r'] - (int) $source['hex']['r'];
      $ds = -$dq - $dr;
      $dist = (int) max(abs($dq), abs($dr), abs($ds));
      // Radii given in feet; 5 ft = 1 hex.
      $bright_hexes = (int) ceil(($source['bright_radius'] ?? 0) / 5);
      $dim_hexes    = (int) ceil(($source['dim_radius'] ?? $bright_hexes * 2) / 5);
      if ($dist <= $bright_hexes) {
        return 'bright';
      }
      if ($dist <= $dim_hexes) {
        return 'dim';
      }
    }
    // Fall back to active room ambient lighting.
    $active_room_id = $dungeon_data['active_room_id'] ?? NULL;
    foreach ($dungeon_data['rooms'] ?? [] as $room) {
      if (($room['room_id'] ?? '') === $active_room_id) {
        return $room['lighting'] ?? $room['ambient_light'] ?? 'bright';
      }
    }
    return 'bright';
  }

}
