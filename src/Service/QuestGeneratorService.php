<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomProjectionService;
use Psr\Log\LoggerInterface;

/**
 * Service for generating quests from templates.
 *
 * Handles procedural quest generation by:
 * - Loading quest templates from library
 * - Resolving template variables with campaign context
 * - Generating objectives with target values
 * - Scaling rewards based on party level
 * - Creating campaign quest instances
 *
 * Validation pair: QuestDestinationValidatorService,
 * ObjectiveTypeService objective-phase assertions, and
 * StateValidationService quest-summary validation.
 *
 * Legacy generation entrypoint frozen by ADR-GEN-06: no new callers; use
 * CanonicalGenerationService.
 * Runtime generation failures hard-fail with runtime_generation_failed; no generic
 * pool, cached fallback, or legacy generator on failure.
 */
class QuestGeneratorService {

  public const QUEST_SUMMARY_SCHEMA_VERSION = 'quest-summary-v2';
  private const INTRO_GAME_MECHANICS_TEMPLATE_IDS = [
    'tavern_storyline_leads',
    'gather_wine',
    'gather_torch_components',
    'collect_spellbooks',
  ];
  private const INTRO_GAME_MECHANICS_STORYLINE_ID = 'introduction-to-game-mechanics';
  private const INTRO_GAME_MECHANICS_CHAPTER_ID = 'intro-mechanics';
  private const INTRO_GAME_MECHANICS_SCENE_ID = 'tavern-foundations';

  /**
   * The database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $database;

  /**
   * Logger instance.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * Number generation service.
   *
   * @var \Drupal\dungeoncrawler_content\Service\NumberGenerationService
   */
  protected NumberGenerationService $numberGeneration;

  /**
   * State validation service.
   */
  protected StateValidationService $stateValidationService;

  /**
   * Cached quest-giver policy registry payload.
   */
  protected ?array $questGiverPolicyRegistry = NULL;

  /**
   * Storyline validator used by management/verification views.
   */
  protected ?StorylineManagerService $storylineManager;
  protected array $storylineContactCache = [];
  protected ?array $canonicalStorylineTemplateCache = NULL;

  /**
   * Objective type service.
   */
  protected ?ObjectiveTypeService $objectiveTypeService;

  /**
   * Quest destination validator service.
   */
  protected ?QuestDestinationValidatorService $questDestinationValidator = NULL;
  protected ?NavigationRuntimeService $navigationRuntime = NULL;

  /**
   * Constructs a QuestGeneratorService object.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger factory.
   * @param \Drupal\dungeoncrawler_content\Service\NumberGenerationService $number_generation
   *   The number generation service.
   */
  public function __construct(
    Connection $database,
    LoggerChannelFactoryInterface $logger_factory,
    NumberGenerationService $number_generation,
    StateValidationService $state_validation_service,
    ?ObjectiveTypeService $objective_type_service = NULL,
    ?StorylineManagerService $storyline_manager = NULL,
    ?QuestDestinationValidatorService $quest_destination_validator = NULL,
    ?NavigationRuntimeService $navigation_runtime = NULL,
    protected ?CampaignAuthorizationService $campaignAuthorization = NULL,
    protected ?AccountInterface $currentUser = NULL,
    protected ?CanonicalQuestTemplateService $canonicalQuestTemplates = NULL,
  ) {
    $this->database = $database;
    $this->logger = $logger_factory->get('dungeoncrawler_content');
    $this->numberGeneration = $number_generation;
    $this->stateValidationService = $state_validation_service;
    $this->objectiveTypeService = $objective_type_service;
    $this->storylineManager = $storyline_manager;
    $this->questDestinationValidator = $quest_destination_validator;
    $this->navigationRuntime = $navigation_runtime;
  }

  /**
   * Captures the objective registry used by the shared objective authority.
   */
  public function describeStorylineObjectiveTypeSource(): array {
    return $this->getObjectiveTypeService()->describeStorylineObjectiveTypeSource($this->stateValidationService);
  }

  /**
   * Generate a quest from a template.
   *
   * @param string $template_id
   *   The quest template ID.
   * @param int $campaign_id
   *   The campaign ID.
   * @param array $context
   *   Generation context with keys:
   *   - party_level: Average party level
   *   - location: Location identifier
   *   - npcs: Available NPCs
   *   - difficulty: Difficulty setting
   *   - quest_template_version: Exact published quest version, when selected.
   * @param array|null $quest_source_pin
   *   Captured source; the caller must establish publication and quarantine.
   *   Objective composition is not yet available.
   * @param array|null $loot_source_pins
   *   Captured loot sources keyed by table ID, required with a quest source.
   * @param array|null $giver_policy_pin
   *   Captured giver policy source. Required for pinned quests with a giver;
   *   caller must establish publication and quarantine.
   * @param array|null $room_source
   *   Published room version row and runtime_room_id. Required with a
   *   location; callers must attest the version and runtime placement mapping.
   * @param array|null $giver_actor_pin
   *   Captured actor source for a pinned quest giver. The giver must be a
   *   numeric campaign character ID with a matching durable source binding.
   *   The caller must attest the source and enforce quarantine.
   * @param array|null $storyline_goal_source
   *   Captured storyline definition and goal pin. The caller must attest the
   *   sources and the campaign-to-storyline mapping, and enforce quarantine.
   *
   * @return array
   *   Generated quest data ready for insertion into dc_campaign_quests.
   *
   * @throws \Throwable
   *   Throws when quest generation fails, including destination contract
   *   violations.
   *
   * Legacy generation entrypoint frozen by ADR-GEN-06: no new callers; use
   * CanonicalGenerationService.
   * Runtime generation failures hard-fail with runtime_generation_failed; no generic
   * pool, cached fallback, or legacy generator on failure.
   */
  public function generateQuestFromTemplate(
    string $template_id,
    int $campaign_id,
    array $context,
    ?array $quest_source_pin = NULL,
    ?array $loot_source_pins = NULL,
    ?array $giver_policy_pin = NULL,
    ?array $room_source = NULL,
    ?array $giver_actor_pin = NULL,
    ?array $storyline_goal_source = NULL,
  ): array {
    try {
      $context['campaign_id'] = $campaign_id;

      if (($quest_source_pin === NULL) !== ($loot_source_pins === NULL)) {
        throw new \InvalidArgumentException('storyline_quest_generation_sources_incomplete:' . $template_id);
      }
      if ($quest_source_pin === NULL && $giver_policy_pin !== NULL) {
        throw new \InvalidArgumentException('storyline_quest_giver_policy_requires_quest_pin:' . $template_id);
      }
      if ($quest_source_pin === NULL && $room_source !== NULL) {
        throw new \InvalidArgumentException('storyline_quest_room_source_requires_quest_pin:' . $template_id);
      }
      if ($quest_source_pin === NULL && $giver_actor_pin !== NULL) {
        throw new \InvalidArgumentException('storyline_quest_giver_source_requires_quest_pin:' . $template_id);
      }
      if ($quest_source_pin === NULL && $storyline_goal_source !== NULL) {
        throw new \InvalidArgumentException('storyline_quest_goal_source_requires_quest_pin:' . $template_id);
      }
      $pinned_storyline_goal = NULL;
      $giver_policy_registry = NULL;
      if ($giver_policy_pin !== NULL) {
        $giver_policy_registry = $this->requireStorylineQuestGiverPolicySource($giver_policy_pin);
      }
      if ($quest_source_pin !== NULL && $giver_policy_registry === NULL
        && $this->normalizeNullableString($context['giver_npc_id'] ?? NULL) !== NULL) {
        throw new \UnexpectedValueException('storyline_quest_giver_policy_source_missing:' . $template_id);
      }
      $giver_candidates = NULL;
      if ($quest_source_pin !== NULL) {
        $giver_reference = $this->normalizeNullableString($context['giver_npc_id'] ?? NULL);
        if ($giver_reference !== NULL && $giver_actor_pin === NULL) {
          throw new \UnexpectedValueException('storyline_quest_giver_source_missing:' . $template_id);
        }
        if ($giver_reference === NULL && $giver_actor_pin !== NULL) {
          throw new \UnexpectedValueException('storyline_quest_giver_source_unexpected:' . $template_id);
        }
        if ($giver_reference !== NULL) {
          $giver_candidates = $this->resolvePinnedQuestGiverPolicyIds($campaign_id, $template_id, $giver_reference, $giver_actor_pin);
        }
      }
      $location = $this->normalizeNullableString($context['location'] ?? NULL);
      if ($quest_source_pin !== NULL && (($location === NULL) !== ($room_source === NULL))) {
        throw new \UnexpectedValueException('storyline_quest_room_source_incomplete:' . $template_id);
      }
      if ($quest_source_pin !== NULL) {
        $template = CanonicalQuestTemplateService::requireStorylineQuestSourcePin($template_id, $quest_source_pin);
        $version = $template['version'] ?? NULL;
        if ($template_id === '' || trim($template_id) !== $template_id
          || !is_string($version) || $version === '' || trim($version) !== $version
          || !is_string($template['name'] ?? NULL) || !is_string($template['description'] ?? NULL)
          || !is_string($template['quest_type'] ?? NULL)) {
          throw new \UnexpectedValueException('storyline_quest_generation_source_invalid:' . $template_id);
        }
        $objectives_schema = CanonicalQuestTemplateService::storylineQuestObjectivePhases($template_id, $quest_source_pin);
        CanonicalQuestTemplateService::describeStorylineQuestReferences($template_id, $quest_source_pin);
        $rewards_schema = json_decode($template['rewards_schema'], TRUE, 512, JSON_THROW_ON_ERROR);
        $pinned_story_impact = json_decode((string) ($template['story_impact'] ?? '{}'), TRUE, 512, JSON_THROW_ON_ERROR);
        if (!is_array($pinned_story_impact)) {
          throw new \UnexpectedValueException('storyline_quest_story_impact_invalid:' . $template_id);
        }
        $has_storyline = $this->normalizeNullableString($context['storyline_id'] ?? ($pinned_story_impact['storyline_id'] ?? NULL)) !== NULL
          || in_array($template_id, self::INTRO_GAME_MECHANICS_TEMPLATE_IDS, TRUE);
        if ($has_storyline && $storyline_goal_source === NULL) {
          throw new \UnexpectedValueException('storyline_quest_goal_composition_not_ready:' . $template_id);
        }
        if (!$has_storyline && $storyline_goal_source !== NULL) {
          throw new \UnexpectedValueException('storyline_quest_goal_source_unexpected:' . $template_id);
        }
        if ($storyline_goal_source !== NULL) {
          $definition = $storyline_goal_source['definition'] ?? NULL;
          $goal_pin = $storyline_goal_source['goal_pin'] ?? NULL;
          $storyline_template_id = $context['storyline_template_id'] ?? NULL;
          if (!is_array($definition) || !is_array($goal_pin)
            || !is_string($storyline_template_id) || $storyline_template_id === ''
            || ($definition['template_id'] ?? NULL) !== $storyline_template_id
            || (in_array($template_id, self::INTRO_GAME_MECHANICS_TEMPLATE_IDS, TRUE)
              && $storyline_template_id !== self::INTRO_GAME_MECHANICS_STORYLINE_ID)) {
            throw new \UnexpectedValueException('storyline_quest_goal_source_identity_invalid:' . $template_id);
          }
          $pinned_storyline_goal = QuestGoalContract::requireStorylineGoalSource($definition, $template_id, $quest_source_pin, $goal_pin);
        }
        if ($objectives_schema !== []) {
          throw new \UnexpectedValueException('storyline_quest_objective_composition_not_ready:' . $template_id);
        }
      }
      else {
        try {
          $selected_version = $context['quest_template_version'] ?? NULL;
          if ($selected_version !== NULL && (!is_string($selected_version)
            || $selected_version === '' || trim($selected_version) !== $selected_version)) {
            throw new \InvalidArgumentException('quest_published_version_invalid:' . $template_id);
          }
          if ($selected_version !== NULL && str_starts_with($selected_version, 'd:')) {
            $template = $this->questTemplateAuthority()->requireCampaignQuestTemplateRow(
              $campaign_id, (string) ($context['storyline_id'] ?? ''), $template_id, $selected_version
            );
          }
          else {
            $template = $selected_version === NULL
              ? $this->questTemplateAuthority()->requireCanonicalQuestTemplateRow($template_id)
              : $this->questTemplateAuthority()->requirePublishedQuestTemplateRow($template_id, $selected_version);
          }
        }
        catch (\OutOfBoundsException | \UnexpectedValueException $e) {
          throw $this->selectionFailed('/template_id', 'The canonical quest template could not be selected.', [
            'template_id' => $template_id,
            'campaign_id' => $campaign_id,
            'reason' => $e->getMessage(),
          ], $e);
        }
        $objectives_schema = json_decode($template['objectives_schema'], TRUE);
        $rewards_schema = json_decode($template['rewards_schema'], TRUE);
      }

      if (!$this->isQuestTemplateAllowedForGiver($campaign_id, $template_id, $context, $giver_policy_registry, $giver_candidates)) {
        $this->logger->warning('Quest template @template is not allowed for giver @giver in campaign @campaign.', [
          '@template' => $template_id,
          '@giver' => (string) ($context['giver_npc_id'] ?? 'unknown'),
          '@campaign' => $campaign_id,
        ]);
        throw $this->selectionFailed('/giver_npc_id', 'Published canonical quest template is not allowed for this quest giver.', [
          'template_id' => $template_id,
          'campaign_id' => $campaign_id,
          'giver_npc_id' => (string) ($context['giver_npc_id'] ?? ''),
        ]);
      }

      // Generate unique quest ID
      $quest_id = $this->generateQuestId($campaign_id, $template_id);

      // Resolve variables
      $room_hints = $room_source === NULL
        ? ($quest_source_pin === NULL ? NULL : [])
        : $this->storylineQuestRoomHints($room_source, $location, $template_id, $template);
      $variables = $this->buildVariables($template, $context, $campaign_id, $room_hints);
      $quest_name = $this->resolveVariables($template['name'], $variables);
      $quest_description = $this->resolveVariables($template['description'], $variables);

      // Generate objectives
      $generated_objectives = $this->generateObjectives(
        $objectives_schema,
        $variables,
        $context
      );
      $this->assertNoUnresolvedTemplateTokens(
        (string) $quest_name,
        (string) $quest_description,
        $generated_objectives,
        $template_id,
        $campaign_id
      );

      // Validate quest destinations (hard-fail if invalid)
      if (!empty($generated_objectives)) {
        try {
          $dungeon_data = $this->getDungeonDataForContext($campaign_id, $context);
          $this->materializeCanonicalDestinationRoomsForObjectives(
            $campaign_id,
            $context,
            $dungeon_data,
            $generated_objectives
          );
          $canonical_destination_anchors = $this->buildCanonicalDestinationAnchorsForObjectives($generated_objectives);
          $this->getQuestDestinationValidator()->validateQuestObjectives(
            ['quest_id' => $template_id, 'objectives' => $generated_objectives],
            $dungeon_data,
            $canonical_destination_anchors
          );
        } catch (\InvalidArgumentException $e) {
          $this->logger->error('Quest destination validation failed: @error', ['@error' => $e->getMessage()]);
          throw $e;
        }
      }

      // Scale rewards
      $generated_rewards = $this->scaleRewards(
        $rewards_schema,
        $context['party_level'] ?? 1,
        $context['difficulty'] ?? 'moderate',
        $loot_source_pins
      );

      // Build quest data
      $template_version = trim((string) ($template['version'] ?? '1.0.0'));
      if ($template_version === '') {
        $template_version = '1.0.0';
      }
      $pinned_json_flags = $quest_source_pin === NULL ? 0 : JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;
      $contract_hash = hash('sha256', json_encode([
        'source_template_id' => $template_id,
        'generated_objectives' => $generated_objectives,
      ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | $pinned_json_flags));
      $story_impact = json_decode((string) ($template['story_impact'] ?? '{}'), TRUE);
      if (!is_array($story_impact)) {
        $story_impact = [];
      }
      $storyline_id = $this->normalizeNullableString($context['storyline_id'] ?? ($story_impact['storyline_id'] ?? NULL));
      $storyline_chapter_id = $this->normalizeNullableString($context['storyline_chapter_id'] ?? ($story_impact['chapter_id'] ?? NULL));
      $storyline_scene_id = $this->normalizeNullableString($context['storyline_scene_id'] ?? ($story_impact['scene_id'] ?? NULL));
      if (in_array($template_id, self::INTRO_GAME_MECHANICS_TEMPLATE_IDS, TRUE)
        && (empty($context['quest_template_version']) || $storyline_id === NULL)) {
        $storyline_id = self::INTRO_GAME_MECHANICS_STORYLINE_ID;
        $storyline_chapter_id = self::INTRO_GAME_MECHANICS_CHAPTER_ID;
        $storyline_scene_id = self::INTRO_GAME_MECHANICS_SCENE_ID;
      }
      $quest_location_id = $this->resolveQuestLocationAnchor(
        $context,
        $template,
        $generated_objectives,
        $storyline_scene_id
      );
      $quest_data = [
        'campaign_id' => $campaign_id,
        'quest_id' => $quest_id,
        'source_template_id' => $template_id,
        'quest_name' => $quest_name,
        'quest_description' => $quest_description,
        'quest_type' => $template['quest_type'],
        'template_version' => $template_version,
        'contract_hash' => $contract_hash,
        'quest_data' => json_encode([
          'variables' => $this->sanitizeQuestVariablesForStorage($variables),
          'party_level' => $context['party_level'] ?? 1,
          'difficulty' => $context['difficulty'] ?? 'moderate',
        ] + $this->generateQuestGoal(
          $story_impact,
          $generated_objectives,
          $variables,
          $quest_source_pin === NULL
            ? $this->storylineQuestNodeGoal($campaign_id, $storyline_id, $template_id)
            : $pinned_storyline_goal
        ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | $pinned_json_flags),
        'generated_objectives' => json_encode($generated_objectives, $pinned_json_flags),
        'objective_states' => json_encode($generated_objectives, $pinned_json_flags),
        'generated_rewards' => json_encode($generated_rewards, $pinned_json_flags),
        'status' => (string) ($context['initial_status'] ?? 'offered'),
        'giver_npc_id' => $context['giver_npc_id'] ?? NULL,
        'location_id' => $quest_location_id,
        'storyline_id' => $storyline_id,
        'storyline_chapter_id' => $storyline_chapter_id,
        'storyline_scene_id' => $storyline_scene_id,
        'created_at' => \Drupal::time()->getRequestTime(),
        'available_at' => \Drupal::time()->getRequestTime(),
        'expires_at' => isset($template['time_limit_hours']) ?
          \Drupal::time()->getRequestTime() + ($template['time_limit_hours'] * 3600) : NULL,
      ];

      $this->logger->info('Generated quest @quest from template @template for campaign @campaign', [
        '@quest' => $quest_id,
        '@template' => $template_id,
        '@campaign' => $campaign_id,
      ]);

      return $quest_data;
    }

    catch (\Throwable $e) {
      $this->logger->error('Quest generation failed: @error', ['@error' => $e->getMessage()]);
      throw $e;
    }
  }

  /**
   * Ensure quest objective destination rooms are materialized for a quest row.
   *
   * @param array<string, mixed> $quest_row
   *   Campaign quest row payload.
   */
  public function ensureQuestObjectiveDestinationRoomsMaterialized(int $campaign_id, array $quest_row): void {
    if ($campaign_id <= 0 || $quest_row === []) {
      return;
    }

    $objective_payload = $quest_row['generated_objectives'] ?? $quest_row['objective_states'] ?? NULL;
    if (is_string($objective_payload)) {
      $decoded = json_decode($objective_payload, TRUE);
      $objective_payload = is_array($decoded) ? $decoded : [];
    }
    if (!is_array($objective_payload) || $objective_payload === []) {
      return;
    }

    $context = [
      'location_id' => trim((string) ($quest_row['location_id'] ?? '')),
    ];
    $dungeon_data = $this->getDungeonDataForContext($campaign_id, $context);
    $this->materializeCanonicalDestinationRoomsForObjectives(
      $campaign_id,
      $context,
      $dungeon_data,
      $objective_payload
    );
  }

  /**
   * Strip heavyweight runtime blobs from quest_data.variables persistence.
   *
   * @param array<string, mixed> $variables
   *   Resolved quest generation variables.
   *
   * @return array<string, mixed>
   *   Storage-safe variables payload.
   */
  protected function sanitizeQuestVariablesForStorage(array $variables): array {
    foreach ([
      'dungeon_data',
      'rooms',
      'connections',
      'entities',
      'hex_map',
      'object_definitions',
      'runtime_snapshot',
      'campaign_snapshot',
    ] as $heavy_key) {
      unset($variables[$heavy_key]);
    }

    return $variables;
  }

  /**
   * Resolve the canonical runtime location anchor for a generated quest row.
   *
   * Storyline scene IDs (for example "grandmothers-request") are not travel
   * locations. When context location is scene-scoped, prefer the objective or
   * template room anchor so room-touchpoint activation remains deterministic.
   *
   * @param array<string, mixed> $context
   * @param array<string, mixed> $template
   * @param array<int, mixed> $generated_objectives
   */
  protected function resolveQuestLocationAnchor(
    array $context,
    array $template,
    array $generated_objectives,
    ?string $storyline_scene_id
  ): ?string {
    $context_location = $this->normalizeNullableString($context['location'] ?? ($context['location_id'] ?? NULL));
    $template_entry_location = $this->normalizeNullableString($template['entry_point_location_id'] ?? NULL);
    $objective_location = $this->extractPrimaryObjectiveLocationId($generated_objectives);

    if ($context_location === NULL || $context_location === '') {
      return $objective_location ?? $template_entry_location;
    }

    if (
      $storyline_scene_id !== NULL
      && $storyline_scene_id !== ''
      && strcasecmp($context_location, $storyline_scene_id) === 0
    ) {
      return $objective_location ?? $template_entry_location ?? $context_location;
    }

    return $context_location;
  }

  /**
   * Extract the first authored objective location anchor from quest phases.
   */
  protected function extractPrimaryObjectiveLocationId(array $generated_objectives): ?string {
    foreach ($generated_objectives as $phase) {
      if (!is_array($phase)) {
        continue;
      }
      foreach ($this->extractObjectiveLocationFromNodes((array) ($phase['objectives'] ?? [])) as $location_id) {
        if ($location_id !== NULL && $location_id !== '') {
          return $location_id;
        }
      }
    }

    return NULL;
  }

  /**
   * Walk nested objective nodes and collect location anchors in stable order.
   *
   * @param array<int, mixed> $nodes
   * @return array<int, string|null>
   */
  protected function extractObjectiveLocationFromNodes(array $nodes): array {
    $locations = [];
    foreach ($nodes as $node) {
      if (!is_array($node)) {
        continue;
      }
      $locations[] = $this->normalizeNullableString($node['location_id'] ?? ($node['destination_id'] ?? NULL));
      $children = is_array($node['children'] ?? NULL) ? $node['children'] : [];
      if ($children !== []) {
        foreach ($this->extractObjectiveLocationFromNodes($children) as $child_location) {
          $locations[] = $child_location;
        }
      }
    }

    return $locations;
  }

  /**
   * Generate multiple quests appropriate for location and party level.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param array $context
   *   Generation context.
   * @param int $count
   *   Number of quests to generate.
   *
   * @return array
   *   Array of generated quests.
   *
   * Legacy generation entrypoint frozen by ADR-GEN-06: no new callers; use
   * CanonicalGenerationService.
   * Runtime generation failures hard-fail with runtime_generation_failed; no generic
   * pool, cached fallback, or legacy generator on failure.
   */
  public function generateQuestsForLocation(
    int $campaign_id,
    array $context,
    int $count = 3
  ): array {
    $party_level = $context['party_level'] ?? 1;
    $location_tags = $context['location_tags'] ?? [];

    // Find appropriate templates
    $templates = $this->findTemplatesForLevel($party_level, $location_tags);
    $templates = array_values(array_filter($templates, function (array $template) use ($campaign_id, $context): bool {
      $template_id = trim((string) ($template['template_id'] ?? ''));
      return $template_id !== '' && $this->isQuestTemplateAllowedForGiver($campaign_id, $template_id, $context);
    }));
    if ($templates === []) {
      throw $this->selectionFailed('/quest_templates', 'No published canonical quest templates matched the location criteria.', [
        'campaign_id' => $campaign_id,
        'party_level' => (int) $party_level,
        'tags_tried' => array_values(array_map('strval', $location_tags)),
      ]);
    }
    $generated = [];

    // Generate up to $count quests
    for ($i = 0; $i < $count && $i < count($templates); $i++) {
      $template_id = $templates[$i]['template_id'];
      $quest = $this->generateQuestFromTemplate($template_id, $campaign_id, $context);
      if (!empty($quest)) {
        $generated[] = $quest;
      }
    }

    if ($generated === []) {
      throw $this->selectionFailed('/quest_templates', 'No allowed published canonical quest templates could be realized for this location.', [
        'campaign_id' => $campaign_id,
        'party_level' => (int) $party_level,
        'tags_tried' => array_values(array_map('strval', $location_tags)),
      ]);
    }

    return $generated;
  }

  protected function selectionFailed(string $pointer, string $message, array $details = [], ?\Throwable $previous = NULL): RuntimeGenerationException {
    return new RuntimeGenerationException('runtime_selection_failed', [[
      'code' => 'runtime_selection_failed',
      'pointer' => $pointer,
      'message' => $message,
      'severity' => 'error',
    ] + $details], 422, $previous);
  }

  /**
   * Which view of quest goals the current viewer gets.
   *
   * A campaign member in Game Master mode sees every approach and the GM
   * notes. Everyone else, and any caller with no signed-in viewer, gets the
   * player view.
   */
  public function viewerQuestAudience(int $campaign_id): string {
    if ($campaign_id <= 0 || $this->campaignAuthorization === NULL || $this->currentUser === NULL) {
      return 'player';
    }
    $access = $this->campaignAuthorization->buildCampaignAccessContext($campaign_id, (int) $this->currentUser->id());

    return $access['is_member'] && $access['current_mode'] === 'gm' ? 'gm' : 'player';
  }

  /**
   * Removes from objective phases what an audience may not yet see.
   */
  public function projectObjectivePhases(array $phases, ?array $goal, string $audience): array {
    foreach ($phases as &$phase) {
      $phase['objectives'] = array_values(array_filter(
        (array) ($phase['objectives'] ?? []),
        static fn($objective): bool => is_array($objective)
          && ($goal === NULL || QuestGoalContract::showsObjective($goal, (string) ($objective['objective_id'] ?? ''), $audience))
      ));
      $this->removeSearchNarration($phase['objectives']);
    }
    unset($phase);

    return $phases;
  }

  private function removeSearchNarration(array &$objectives): void {
    foreach ($objectives as &$objective) {
      unset($objective['search_narration']);
      if (!empty($objective['children'])) {
        $this->removeSearchNarration($objective['children']);
      }
    }
  }

  /**
   * Normalize one quest row into the canonical quest summary entry contract.
   *
   * @param array $quest_row
   *   The campaign quest row.
   * @param string $audience
   *   Player or GM; decides how much of the quest's goal is included.
   * @param array|null $quest_source_pin
   *   Captured quest source. Callers must establish publication attestation.
   * @param array|null $label_source_pin
   *   Captured reference labels for the pinned quest source. Callers must
   *   establish provenance; each referenced value must be present.
   * @param array|null $objective_type_source_pin
   *   Captured objective registry. Required when a pinned summary contains
   *   objective phases; callers must attest the capture and enforce quarantine.
   */
  public function buildQuestSummaryEntry(array $quest_row, string $audience = 'player', ?array $quest_source_pin = NULL, ?array $label_source_pin = NULL, ?array $objective_type_source_pin = NULL): array {
    $bound = $this->loadSummarySourceBinding($quest_row);
    if ($bound !== NULL) {
      [$instance, $binding] = $bound;
      if ($this->canonicalQuestTemplates === NULL) {
        throw new \LogicException('storyline_quest_summary_source_authority_missing');
      }
      if ($quest_source_pin !== NULL) {
        CanonicalQuestTemplateService::requireStorylineQuestSourcePin($binding['template_id'], $quest_source_pin);
        if (!hash_equals($binding['source_hash'], $quest_source_pin['snapshot_hash'])) {
          throw new \UnexpectedValueException('storyline_quest_summary_binding_mismatch:' . $binding['quest_id']);
        }
      }
      foreach (['label_source' => $label_source_pin, 'objective_type_source' => $objective_type_source_pin] as $name => $supplied) {
        if ($supplied !== NULL && ($binding[$name] === NULL
          || !hash_equals(StorylineQuestSourceBindingStorage::sourceHash($binding[$name]), StorylineQuestSourceBindingStorage::sourceHash($supplied)))) {
          throw new \UnexpectedValueException('storyline_quest_summary_binding_mismatch:' . $binding['quest_id'] . ':' . $name);
        }
      }
      $quest_source_pin = $this->canonicalQuestTemplates->describeRecordedStorylineQuestSource(
        $binding['template_id'], $binding['template_version'], $binding['source_hash'],
      );
      $label_source_pin = $binding['label_source'];
      $objective_type_source_pin = $binding['objective_type_source'];
      $instance_data = json_decode((string) $instance['quest_data'], TRUE, 512, JSON_THROW_ON_ERROR);
      $source = CanonicalQuestTemplateService::requireStorylineQuestSourcePin($binding['template_id'], $quest_source_pin);
      $impact = $source['story_impact'] ?? NULL;
      if ($impact !== NULL && !is_string($impact)) {
        throw new \UnexpectedValueException('storyline_quest_story_impact_invalid:' . $binding['template_id']);
      }
      $impact = $impact === NULL || $impact === '' ? [] : json_decode($impact, TRUE, 512, JSON_THROW_ON_ERROR);
      if (!is_array($impact)) {
        throw new \UnexpectedValueException('storyline_quest_story_impact_invalid:' . $binding['template_id']);
      }
      if ((is_array($instance_data) && array_key_exists('goal', $instance_data))
        || array_key_exists('goal', $impact)
        || $this->normalizeNullableString($instance['storyline_id'] ?? NULL) !== NULL
        || $this->normalizeNullableString($source['storyline_template_id'] ?? NULL) !== NULL
        || $this->normalizeNullableString($impact['storyline_id'] ?? NULL) !== NULL
        || in_array($binding['template_id'], self::INTRO_GAME_MECHANICS_TEMPLATE_IDS, TRUE)) {
        throw new \DomainException('storyline_quest_summary_goal_composition_not_ready:' . $binding['quest_id']);
      }
      $progress_exists = $this->database->select('dc_campaign_quest_progress', 'p')
        ->fields('p', ['quest_id'])
        ->condition('campaign_id', $binding['campaign_id'])
        ->condition('quest_id', $binding['quest_id'])
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($progress_exists !== FALSE) {
        throw new \DomainException('storyline_quest_summary_progress_composition_not_ready:' . $binding['quest_id']);
      }
      $source_fields = array_flip(array_merge(StorylineQuestSourceBindingStorage::INSTANCE_SOURCE_FIELDS, [
        'id', 'campaign_id', 'quest_id', 'source_template_id', 'template_version', 'quest_data', 'status',
      ]));
      $quest_row = array_replace($quest_row, array_intersect_key($instance, $source_fields));
      unset($quest_row['goal'], $quest_row['title'], $quest_row['name'], $quest_row['quest_key'], $quest_row['objective_states'], $quest_row['current_phase']);
    }
    if ($quest_source_pin === NULL && $label_source_pin !== NULL) {
      throw new \InvalidArgumentException('storyline_quest_summary_labels_require_quest_pin');
    }
    if ($quest_source_pin === NULL && $objective_type_source_pin !== NULL) {
      throw new \InvalidArgumentException('storyline_quest_summary_objective_types_require_quest_pin');
    }
    if ($quest_source_pin !== NULL) {
      $template_id = $this->normalizeNullableString($quest_row['source_template_id'] ?? NULL);
      $version = $this->normalizeNullableString($quest_row['template_version'] ?? NULL);
      if ($template_id === NULL || $version === NULL
        || ($quest_row['source_template_id'] ?? NULL) !== $template_id
        || ($quest_row['template_version'] ?? NULL) !== $version) {
        throw new \UnexpectedValueException('storyline_quest_summary_source_missing');
      }
      $source = CanonicalQuestTemplateService::requireStorylineQuestSourcePin($template_id, $quest_source_pin);
      if (($source['version'] ?? NULL) !== $version) {
        throw new \UnexpectedValueException('storyline_quest_summary_version_mismatch:' . $template_id);
      }
      $phases = CanonicalQuestTemplateService::storylineQuestObjectivePhases($template_id, $quest_source_pin);
      $generated = $this->decodePinnedSummaryPhases($quest_row['generated_objectives'] ?? [], $template_id, 'generated_objectives');
      $states = $this->decodePinnedSummaryPhases($quest_row['objective_states'] ?? [], $template_id, 'objective_states');
      if ($objective_type_source_pin === NULL && ($phases !== [] || $generated !== [] || $states !== [])) {
        throw new \UnexpectedValueException('storyline_quest_summary_objective_types_missing:' . $template_id);
      }
      if ($objective_type_source_pin !== NULL) {
        $service = clone $this;
        $service->objectiveTypeService = $this->getObjectiveTypeService()
          ->withStorylineObjectiveTypeSource($objective_type_source_pin, $this->stateValidationService);
        return $service->projectQuestSummaryEntry($quest_row, $audience, $quest_source_pin, $label_source_pin);
      }
    }
    return $this->projectQuestSummaryEntry($quest_row, $audience, $quest_source_pin, $label_source_pin);
  }

  /**
   * Resolves persisted bindings even when a summary was already projected.
   */
  private function loadSummarySourceBinding(array $quest_row): ?array {
    $data = $quest_row['quest_data'] ?? NULL;
    if (is_string($data)) {
      $data = json_decode($data, TRUE);
    }
    $marked = is_array($data) && array_key_exists(StorylineQuestSourceBindingStorage::MARKER, $data);
    $id = (int) ($quest_row['id'] ?? 0);
    $campaign_id = (int) ($quest_row['campaign_id'] ?? 0);
    $quest_id = $quest_row['quest_id'] ?? NULL;
    if ($id <= 0 && ($campaign_id <= 0 || !is_string($quest_id) || $quest_id === '')) {
      if ($marked) {
        throw new \UnexpectedValueException('storyline_quest_summary_binding_identity_missing');
      }
      return NULL;
    }
    $bindings = new StorylineQuestSourceBindingStorage($this->database);
    if (!$this->database->schema()->tableExists(StorylineQuestSourceBindingStorage::TABLE)) {
      if ($marked) {
        $bindings->find($quest_row);
      }
      return NULL;
    }
    $query = $this->database->select('dc_campaign_quests', 'q')->fields('q')->range(0, 2);
    if ($id > 0) {
      $query->condition('id', $id);
    }
    else {
      $query->condition('campaign_id', $campaign_id)->condition('quest_id', $quest_id);
    }
    $rows = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      if ($marked || ($id > 0 && $bindings->find($quest_row) !== NULL)) {
        throw new \UnexpectedValueException('storyline_quest_summary_instance_missing');
      }
      return NULL;
    }
    if (count($rows) !== 1 || ($id > 0 && (int) ($rows[0]['id'] ?? 0) !== $id)
      || ($campaign_id > 0 && (int) ($rows[0]['campaign_id'] ?? 0) !== $campaign_id)
      || (is_string($quest_id) && $quest_id !== '' && ($rows[0]['quest_id'] ?? NULL) !== $quest_id)) {
      throw new \UnexpectedValueException('storyline_quest_summary_instance_identity_invalid');
    }
    $binding = $bindings->find($rows[0]);
    if ($binding === NULL && $marked) {
      throw new \UnexpectedValueException('storyline_quest_summary_binding_missing');
    }
    return $binding === NULL ? NULL : [$rows[0], $binding];
  }

  /**
   * Requires pinned runtime phases to retain their list and node structure.
   */
  private function decodePinnedSummaryPhases(mixed $value, string $template_id, string $field): array {
    if (is_string($value)) {
      try {
        $decoded = json_decode($value, FALSE, 512, JSON_THROW_ON_ERROR);
      }
      catch (\JsonException $exception) {
        throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field, 0, $exception);
      }
      if (!is_array($decoded)) {
        throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field);
      }
      foreach ($decoded as $phase) {
        if (!is_object($phase) || !is_array($phase->objectives ?? NULL)) {
          throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field);
        }
        $this->assertPinnedSummaryNodes($phase->objectives, $template_id, $field);
      }
      return json_decode($value, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    if (!is_array($value) || !array_is_list($value)) {
      throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field);
    }
    foreach ($value as $phase) {
      if (!is_array($phase) || array_is_list($phase)
        || !is_array($phase['objectives'] ?? NULL) || !array_is_list($phase['objectives'])) {
        throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field);
      }
      $this->assertPinnedSummaryNodes($phase['objectives'], $template_id, $field);
    }
    return $value;
  }

  /**
   * Checks nested objective nodes without dropping malformed children.
   */
  private function assertPinnedSummaryNodes(array $nodes, string $template_id, string $field): void {
    foreach ($nodes as $node) {
      if (is_object($node)) {
        $id = $node->objective_id ?? $node->id ?? NULL;
        if (!is_string($id) || $id === '' || trim($id) !== $id) {
          throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field);
        }
        if (property_exists($node, 'children')) {
          if (!is_array($node->children)) {
            throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field);
          }
          $this->assertPinnedSummaryNodes($node->children, $template_id, $field);
        }
      }
      elseif (is_array($node) && !array_is_list($node)) {
        $id = $node['objective_id'] ?? $node['id'] ?? NULL;
        if (!is_string($id) || $id === '' || trim($id) !== $id) {
          throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field);
        }
        if (array_key_exists('children', $node)) {
          if (!is_array($node['children']) || !array_is_list($node['children'])) {
            throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field);
          }
          $this->assertPinnedSummaryNodes($node['children'], $template_id, $field);
        }
      }
      else {
        throw new \UnexpectedValueException('storyline_quest_summary_objectives_invalid:' . $template_id . ':' . $field);
      }
    }
  }

  /**
   * Projects a summary with the selected objective authority.
   */
  private function projectQuestSummaryEntry(array $quest_row, string $audience, ?array $quest_source_pin, ?array $label_source_pin): array {
    $generated_objectives = $this->normalizeQuestObjectivePhases(
      $this->decodeQuestField($quest_row['generated_objectives'] ?? []),
      $quest_source_pin !== NULL,
    );
    $objective_states = $this->normalizeQuestObjectivePhases(
      $this->decodeQuestField($quest_row['objective_states'] ?? $generated_objectives),
      $quest_source_pin !== NULL,
    );
    $source_template_id = $this->normalizeNullableString($quest_row['source_template_id'] ?? NULL);
    $version = $this->normalizeNullableString($quest_row['template_version'] ?? NULL);
    if ($quest_source_pin !== NULL) {
      if ($source_template_id === NULL || $version === NULL
        || ($quest_row['source_template_id'] ?? NULL) !== $source_template_id
        || ($quest_row['template_version'] ?? NULL) !== $version) {
        throw new \UnexpectedValueException('storyline_quest_summary_source_missing');
      }
      $source = CanonicalQuestTemplateService::requireStorylineQuestSourcePin($source_template_id, $quest_source_pin);
      if (($source['version'] ?? NULL) !== $version) {
        throw new \UnexpectedValueException('storyline_quest_summary_version_mismatch:' . $source_template_id);
      }
      $phases = CanonicalQuestTemplateService::storylineQuestObjectivePhases($source_template_id, $quest_source_pin);
      $canonical_objective_map = $this->canonicalObjectiveMapFromPhases($phases);
    }
    elseif ($source_template_id !== NULL && $version !== NULL && str_starts_with($version, 'd:')) {
      $row = $this->questTemplateAuthority()->requireCampaignQuestTemplateRow(
        (int) ($quest_row['campaign_id'] ?? 0),
        (string) ($quest_row['storyline_id'] ?? $quest_row['storyline']['storyline_id'] ?? ''),
        $source_template_id,
        $version,
      );
      $canonical_objective_map = $this->canonicalObjectiveMapFromPhases($this->decodeQuestField($row['objectives_schema'] ?? []));
    }
    else {
      $canonical_objective_map = $this->loadCanonicalObjectiveMapForTemplate($source_template_id, $version);
    }
    if ($canonical_objective_map !== []) {
      $generated_objectives = $this->applyCanonicalObjectiveMapToPhases($generated_objectives, $canonical_objective_map);
      $objective_states = $this->applyCanonicalObjectiveMapToPhases($objective_states, $canonical_objective_map);
    }
    if ($objective_states === []) {
      $objective_states = $generated_objectives;
    }
    $labels = $quest_source_pin === NULL
      ? NULL
      : ($label_source_pin === NULL
        ? []
        : self::requireStorylineQuestLabelSourcePin($source_template_id, $version, $quest_source_pin['snapshot_hash'], $label_source_pin));
    $generated_objectives = $this->hydrateObjectiveLabels($generated_objectives, $quest_row, $labels);
    $objective_states = $this->hydrateObjectiveLabels($objective_states, $quest_row, $labels);

    $generated_rewards = $this->decodeQuestObjectField($quest_row['generated_rewards'] ?? []);
    $quest_data = $this->decodeQuestObjectField($quest_row['quest_data'] ?? []);
    // The stored goal holds GM notes and unrevealed approaches. It never
    // leaves the server whole: each audience gets its own view of it.
    $goal_view = is_array($quest_row['goal'] ?? NULL) ? $quest_row['goal'] : NULL;
    if (is_array($quest_data['goal'] ?? NULL)) {
      $goal = $quest_data['goal'];
      $generated_objectives = $this->projectObjectivePhases($generated_objectives, $goal, $audience);
      $objective_states = $this->projectObjectivePhases($objective_states, $goal, $audience);
      $goal_view = QuestGoalContract::view($goal, $audience);
    }
    unset($quest_data['goal'], $quest_data[StorylineQuestSourceBindingStorage::MARKER]);
    $quest_name = trim((string) ($quest_row['quest_name'] ?? $quest_row['name'] ?? $quest_row['title'] ?? $quest_row['quest_id'] ?? ''));

    return [
      'quest_id' => trim((string) ($quest_row['quest_id'] ?? '')),
      'campaign_id' => isset($quest_row['campaign_id']) ? (int) $quest_row['campaign_id'] : 0,
      'quest_key' => trim((string) ($quest_row['quest_key'] ?? $source_template_id ?? $quest_row['quest_id'] ?? '')),
      'source_template_id' => $source_template_id,
      'template_version' => $version,
      'title' => trim((string) ($quest_row['title'] ?? $quest_name)),
      'quest_name' => $quest_name,
      'status' => trim((string) ($quest_row['status'] ?? 'lead')) ?: 'lead',
      'current_phase' => max(1, (int) ($quest_row['current_phase'] ?? 1)),
      'generated_objectives' => $generated_objectives,
      'objective_states' => $objective_states,
      'generated_rewards' => $generated_rewards,
      'quest_data' => $quest_data,
      'location_id' => $this->normalizeNullableString($quest_row['location_id'] ?? NULL),
      'goal' => $goal_view,
      'storyline' => [
        'storyline_id' => $this->normalizeNullableString($quest_row['storyline_id'] ?? $quest_row['storyline']['storyline_id'] ?? NULL),
        'chapter_id' => $this->normalizeNullableString($quest_row['storyline_chapter_id'] ?? $quest_row['storyline']['chapter_id'] ?? NULL),
        'scene_id' => $this->normalizeNullableString($quest_row['storyline_scene_id'] ?? $quest_row['storyline']['scene_id'] ?? NULL),
      ],
    ];
  }

  /**
   * Validates captured labels for a specific quest source, not attestation.
   */
  public static function requireStorylineQuestLabelSourcePin(string $template_id, string $version, string $quest_hash, array $pin): array {
    $snapshot = $pin['snapshot'] ?? NULL;
    $hash = $pin['snapshot_hash'] ?? NULL;
    if (!is_array($snapshot) || ($snapshot['schema_version'] ?? NULL) !== 'storyline-quest-label-source-v1'
      || ($snapshot['template_id'] ?? NULL) !== $template_id
      || ($snapshot['version'] ?? NULL) !== $version
      || ($snapshot['quest_source_hash'] ?? NULL) !== $quest_hash
      || !is_array($snapshot['labels'] ?? NULL)
      || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
      throw new \UnexpectedValueException('storyline_quest_summary_label_source_invalid:' . $template_id);
    }
    $actual = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    if (!hash_equals($hash, $actual)) {
      throw new \UnexpectedValueException('storyline_quest_summary_label_source_integrity_invalid:' . $template_id);
    }
    foreach ($snapshot['labels'] as $reference => $label) {
      $reference = (string) $reference;
      if ($reference === '' || trim($reference) !== $reference
        || !is_string($label) || $label === '' || trim($label) !== $label) {
        throw new \UnexpectedValueException('storyline_quest_summary_label_source_invalid:' . $template_id);
      }
    }
    return $snapshot['labels'];
  }

  /**
   * Load canonical objective metadata for one quest template.
   *
   * @return array<string, array<string, mixed>>
   *   Objective id => canonical objective metadata.
   */
  protected function loadCanonicalObjectiveMapForTemplate(?string $template_id, ?string $version = NULL): array {
    if ($template_id === NULL || trim($template_id) === '') {
      return [];
    }

    $row = $this->questTemplateAuthority()->requireCanonicalQuestTemplateRow($template_id, $version);
    return $this->canonicalObjectiveMapFromPhases($this->decodeQuestField($row['objectives_schema'] ?? []));
  }

  /**
   * Projects objective metadata from the selected quest source.
   */
  private function canonicalObjectiveMapFromPhases(array $schema): array {
    $map = [];
    foreach ($schema as $phase) {
      if (!is_array($phase)) {
        continue;
      }
      foreach ((array) ($phase['objectives'] ?? []) as $objective) {
        if (!is_array($objective)) {
          continue;
        }
        $this->collectCanonicalObjectiveNode($objective, $map);
      }
    }

    return $map;
  }

  /**
   * Collect canonical objective metadata into one lookup map.
   *
   * @param array<string, mixed> $objective
   *   Objective definition.
   * @param array<string, array<string, mixed>> $map
   *   Canonical objective map (mutated).
   */
  protected function collectCanonicalObjectiveNode(array $objective, array &$map): void {
    $objective_id = trim((string) ($objective['objective_id'] ?? $objective['id'] ?? ''));
    if ($objective_id !== '') {
      $canonical = [];
      foreach (['target', 'item', 'location', 'location_id', 'destination', 'destination_id', 'next_step'] as $field) {
        $value = trim((string) ($objective[$field] ?? ''));
        if ($value !== '') {
          $canonical[$field] = $value;
        }
      }
      if (is_array($objective['completion_criteria'] ?? NULL)) {
        $canonical['completion_criteria'] = $objective['completion_criteria'];
      }
      if ($canonical !== []) {
        $map[$objective_id] = $canonical;
      }
    }

    foreach ($this->extractNestedObjectiveDefinitions($objective) as $child) {
      if (is_array($child)) {
        $this->collectCanonicalObjectiveNode($child, $map);
      }
    }
  }

  /**
   * Apply canonical objective metadata onto runtime objective phases.
   */
  protected function applyCanonicalObjectiveMapToPhases(array $phases, array $canonical_objective_map): array {
    foreach ($phases as $phase_index => $phase) {
      if (!is_array($phase)) {
        continue;
      }
      $objectives = [];
      foreach (array_values(array_filter((array) ($phase['objectives'] ?? []), 'is_array')) as $objective) {
        $objectives[] = $this->applyCanonicalObjectiveMapToNode($objective, $canonical_objective_map);
      }
      $phase['objectives'] = $objectives;
      $phases[$phase_index] = $phase;
    }

    return $phases;
  }

  /**
   * Apply canonical objective metadata onto one objective tree node.
   */
  protected function applyCanonicalObjectiveMapToNode(array $objective, array $canonical_objective_map): array {
    $objective_id = trim((string) ($objective['objective_id'] ?? ''));
    $canonical = is_array($canonical_objective_map[$objective_id] ?? NULL) ? $canonical_objective_map[$objective_id] : [];
    if ($canonical !== []) {
      foreach (['item', 'location', 'location_id', 'destination', 'destination_id'] as $field) {
        $canonical_value = trim((string) ($canonical[$field] ?? ''));
        if ($canonical_value !== '' && trim((string) ($objective[$field] ?? '')) === '') {
          $objective[$field] = $canonical_value;
        }
      }

      $canonical_target = trim((string) ($canonical['target'] ?? ''));
      if ($canonical_target !== '') {
        $current_target = trim((string) ($objective['target'] ?? ''));
        $target_should_be_replaced = $current_target === '';
        if (!$target_should_be_replaced) {
          foreach (['location_id', 'destination_id', 'location', 'destination'] as $anchor_field) {
            $anchor_value = trim((string) ($objective[$anchor_field] ?? ''));
            if ($anchor_value !== '' && $current_target === $anchor_value) {
              $target_should_be_replaced = TRUE;
              break;
            }
          }
        }
        if ($target_should_be_replaced) {
          $objective['target'] = $canonical_target;
        }
      }

      $canonical_next_step = trim((string) ($canonical['next_step'] ?? ''));
      $current_next_step = trim((string) ($objective['next_step'] ?? ''));
      if (
        $canonical_next_step !== ''
        && ($current_next_step === '' || $this->isGenericObjectiveNextStep($current_next_step))
      ) {
        $objective['next_step'] = $canonical_next_step;
      }

      if (is_array($canonical['completion_criteria'] ?? NULL)) {
        $current_criteria = is_array($objective['completion_criteria'] ?? NULL) ? $objective['completion_criteria'] : [];
        $current_description = trim((string) ($current_criteria['description'] ?? ''));
        if (
          $current_criteria === []
          || $current_description === ''
          || $this->isGenericObjectiveCompletionDescription($current_description)
        ) {
          $objective['completion_criteria'] = $canonical['completion_criteria'];
        }
      }
    }

    if (is_array($objective['children'] ?? NULL)) {
      $objective['children'] = array_map(
        fn(array $child): array => $this->applyCanonicalObjectiveMapToNode($child, $canonical_objective_map),
        array_values(array_filter($objective['children'], 'is_array'))
      );
    }

    return $objective;
  }

  /**
   * Determine whether completion text is generic and should be upgraded.
   */
  protected function isGenericObjectiveCompletionDescription(string $description): bool {
    return in_array(strtolower(trim($description)), [
      'mark this objective complete.',
      'reach the required progress count.',
      'discover the required location.',
      'complete this objective.',
      'complete when the objective state is marked complete.',
    ], TRUE);
  }

  /**
   * Determine whether a next-step line is generic and should be upgraded.
   */
  protected function isGenericObjectiveNextStep(string $next_step): bool {
    $normalized = strtolower(trim($next_step));
    return str_starts_with($normalized, 'speak with or interact with ')
      || str_starts_with($normalized, 'travel to ')
      || str_starts_with($normalized, 'complete this objective: ');
  }

  /**
   * Attach player-facing labels to objective references.
   */
  protected function hydrateObjectiveLabels(array $phases, array $quest_row, ?array $reference_labels = NULL): array {
    foreach ($phases as $phase_index => $phase) {
      if (!is_array($phase)) {
        continue;
      }
      $phases[$phase_index]['objectives'] = array_map(
        fn(array $objective): array => $this->hydrateObjectiveNodeLabels($objective, $quest_row, $reference_labels),
        array_values(array_filter((array) ($phase['objectives'] ?? []), 'is_array'))
      );
    }

    return $phases;
  }

  /**
   * Attach labels to a single objective node recursively.
   */
  protected function hydrateObjectiveNodeLabels(array $objective, array $quest_row, ?array $reference_labels = NULL): array {
    foreach (['target', 'item', 'location', 'location_id', 'destination', 'destination_id'] as $field) {
      $value = trim((string) ($objective[$field] ?? ''));
      if ($value !== '') {
        $label = $this->resolveObjectiveReferenceLabel($quest_row, $value, $reference_labels);
        if ($label !== '' && $label !== $value) {
          foreach (['description', 'next_step'] as $text_field) {
            if (!empty($objective[$text_field]) && is_string($objective[$text_field])) {
              $objective[$text_field] = str_replace($value, $label, $objective[$text_field]);
            }
          }
        }
      }
    }
    $objective = $this->ensureObjectiveGuidance($objective, $quest_row, $reference_labels);

    if (is_array($objective['children'] ?? NULL)) {
      $objective['children'] = array_map(
        fn(array $child): array => $this->hydrateObjectiveNodeLabels($child, $quest_row, $reference_labels),
        array_values(array_filter($objective['children'], 'is_array'))
      );
    }

    return $objective;
  }

  /**
   * Ensure every objective explains the next action and completion trigger.
   */
  protected function ensureObjectiveGuidance(array $objective, array $quest_row, ?array $reference_labels = NULL): array {
    if (trim((string) ($objective['next_step'] ?? '')) === '') {
      $objective['next_step'] = $this->deriveSummaryObjectiveNextStep($objective, $quest_row, $reference_labels);
    }

    $criteria = is_array($objective['completion_criteria'] ?? NULL) ? $objective['completion_criteria'] : [];
    $criteria = $this->normalizeObjectiveCompletionCriteria($criteria, $objective);
    $description = trim((string) ($criteria['description'] ?? ''));
    $generic_descriptions = [
      'mark this objective complete.',
      'reach the required progress count.',
      'discover the required location.',
      'complete this objective.',
    ];
    if ($description === '' || in_array(strtolower($description), $generic_descriptions, TRUE)) {
      $criteria['description'] = $this->deriveSummaryObjectiveCompletionDescription($objective, $quest_row, $reference_labels);
    }
    $objective['completion_criteria'] = $criteria;

    return $objective;
  }

  /**
   * Derive a player-facing next action from the objective contract.
   */
  protected function deriveSummaryObjectiveNextStep(array $objective, array $quest_row, ?array $reference_labels = NULL): string {
    $type = strtolower(trim((string) ($objective['type'] ?? 'objective')));
    $description = trim((string) ($objective['description'] ?? 'this objective'));
    $target = $this->objectiveReferenceDisplay($objective, $quest_row, 'target', $reference_labels);
    $item = $this->objectiveReferenceDisplay($objective, $quest_row, 'item', $reference_labels);
    $location = $this->objectiveReferenceDisplay($objective, $quest_row, 'location', $reference_labels)
      ?: $this->objectiveReferenceDisplay($objective, $quest_row, 'location_id', $reference_labels);
    $destination = $this->objectiveReferenceDisplay($objective, $quest_row, 'destination', $reference_labels)
      ?: $this->objectiveReferenceDisplay($objective, $quest_row, 'destination_id', $reference_labels);
    $count = max(1, (int) ($objective['target_count'] ?? $objective['completion_criteria']['target_count'] ?? 1));

    switch ($type) {
      case 'collect':
        $item_text = $item !== '' ? $item : 'the required item';
        $location_text = $location !== '' ? " in {$location}" : '';
        return "Search{$location_text} and collect {$count} {$item_text}.";

      case 'kill':
        $target_text = $target !== '' ? $target : 'the required foe';
        $location_text = $location !== '' ? " in {$location}" : '';
        return "Engage{$location_text} and defeat {$count} {$target_text}.";

      case 'explore':
        $location_text = $location !== '' ? $location : ($target !== '' ? $target : $description);
        return "Travel to {$location_text} and enter or reveal it on the map.";

      case 'investigate':
        $target_text = $target !== '' ? $target : ($location !== '' ? $location : $description);
        return "Investigate {$target_text} until the clue or lead is recorded.";

      case 'escort':
        $target_text = $target !== '' ? $target : 'the escorted NPC';
        $destination_text = $destination !== '' ? $destination : 'the destination';
        return "Keep {$target_text} with the party and reach {$destination_text}.";

      case 'interact':
        $target_text = $target !== '' ? $target : $description;
        $location_text = $location !== '' ? " in {$location}" : '';
        return "Speak with or interact with {$target_text}{$location_text}.";

      default:
        return "Complete this objective: {$description}.";
    }
  }

  /**
   * Derive a concrete completion condition from the objective contract.
   */
  protected function deriveSummaryObjectiveCompletionDescription(array $objective, array $quest_row, ?array $reference_labels = NULL): string {
    $type = strtolower(trim((string) ($objective['type'] ?? 'objective')));
    $target = $this->objectiveReferenceDisplay($objective, $quest_row, 'target', $reference_labels);
    $item = $this->objectiveReferenceDisplay($objective, $quest_row, 'item', $reference_labels);
    $location = $this->objectiveReferenceDisplay($objective, $quest_row, 'location', $reference_labels)
      ?: $this->objectiveReferenceDisplay($objective, $quest_row, 'location_id', $reference_labels);
    $destination = $this->objectiveReferenceDisplay($objective, $quest_row, 'destination', $reference_labels)
      ?: $this->objectiveReferenceDisplay($objective, $quest_row, 'destination_id', $reference_labels);
    $count = max(1, (int) ($objective['target_count'] ?? $objective['completion_criteria']['target_count'] ?? 1));

    switch ($type) {
      case 'collect':
        $item_text = $item !== '' ? $item : 'required item';
        $location_text = $location !== '' ? " in {$location}" : '';
        return "Complete when {$count} {$item_text} have been collected{$location_text}.";

      case 'kill':
        $target_text = $target !== '' ? $target : 'required foe';
        return "Complete when {$count} {$target_text} have been defeated.";

      case 'explore':
        $location_text = $location !== '' ? $location : ($target !== '' ? $target : 'the target location');
        return "Complete when {$location_text} is discovered.";

      case 'investigate':
        $target_text = $target !== '' ? $target : ($location !== '' ? $location : 'the investigation lead');
        return "Complete when the clue or lead for {$target_text} is recorded.";

      case 'escort':
        $target_text = $target !== '' ? $target : 'the escorted NPC';
        $destination_text = $destination !== '' ? $destination : 'the destination';
        return "Complete when {$target_text} arrives safely at {$destination_text}.";

      case 'interact':
        $target_text = $target !== '' ? $target : 'the target';
        if (($objective['requires_check'] ?? '') === 'request') {
          return "Complete when {$target_text} agrees to a Request (a successful Diplomacy check).";
        }
        return "Complete when the required conversation or handoff with {$target_text} is finished.";

      default:
        return 'Complete when the objective state is marked complete.';
    }
  }

  /**
   * Resolve an objective reference field into display text.
   */
  protected function objectiveReferenceDisplay(array $objective, array $quest_row, string $field, ?array $reference_labels = NULL): string {
    $value = trim((string) ($objective[$field] ?? ''));
    if ($value === '') {
      return '';
    }
    $label = $this->resolveObjectiveReferenceLabel($quest_row, $value, $reference_labels);
    return $label !== '' ? $label : $value;
  }

  /**
   * Resolve a quest/objective reference into a player-facing label.
   */
  protected function resolveObjectiveReferenceLabel(array $quest_row, string $value, ?array $reference_labels = NULL): string {
    $value = trim($value);
    if ($value === '') {
      return '';
    }
    if ($reference_labels !== NULL) {
      $label = $reference_labels[$value] ?? NULL;
      if (!is_string($label) || $label === '' || trim($label) !== $label) {
        throw new \UnexpectedValueException('storyline_quest_summary_label_missing:' . $value);
      }
      return $label;
    }

    $campaign_id = isset($quest_row['campaign_id']) ? (int) $quest_row['campaign_id'] : 0;
    $storyline_id = $this->normalizeNullableString($quest_row['storyline_id'] ?? NULL);

    if ($campaign_id > 0 && $this->database->schema()->tableExists('dc_campaign_rooms')) {
      $room_name = $this->database->select('dc_campaign_rooms', 'r')
        ->fields('r', ['name'])
        ->condition('campaign_id', $campaign_id)
        ->condition('room_id', [$value], 'IN')
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if (is_string($room_name) && $room_name !== '') {
        return $room_name;
      }

      $location_id = $this->normalizeNullableString($quest_row['location_id'] ?? NULL);
      if ($location_id !== NULL) {
        $room_row = $this->database->select('dc_campaign_rooms', 'r')
          ->fields('r', ['contents_data'])
          ->condition('campaign_id', $campaign_id)
          ->condition('room_id', $location_id)
          ->range(0, 1)
          ->execute()
          ->fetchAssoc();
        $contents = is_array($room_row) ? (json_decode((string) ($room_row['contents_data'] ?? '{}'), TRUE) ?: []) : [];
        foreach ((array) ($contents['npcs'] ?? []) as $npc) {
          if (!is_array($npc)) {
            continue;
          }
          $npc_refs = array_filter([
            $npc['content_id'] ?? NULL,
            $npc['id'] ?? NULL,
            $npc['npc_id'] ?? NULL,
          ], static fn($ref): bool => $ref !== NULL && trim((string) $ref) !== '');
          if (in_array($value, array_map('strval', $npc_refs), TRUE)) {
            $npc_name = trim((string) ($npc['name'] ?? ''));
            if ($npc_name !== '') {
              return $npc_name;
            }
          }
        }
      }
    }

    $storyline_contacts = $this->loadStorylineContacts($campaign_id, $storyline_id);
    if (isset($storyline_contacts[$value])) {
      return $storyline_contacts[$value];
    }

    return ucwords(str_replace(['_', '-'], ' ', $value));
  }

  /**
   * Load storyline contacts keyed by runtime entity id.
   *
   * @return array<string, string>
   *   Runtime entity id => display name.
   */
  protected function loadStorylineContacts(int $campaign_id, ?string $storyline_id): array {
    if ($campaign_id <= 0 || $storyline_id === NULL || $storyline_id === '') {
      return [];
    }

    $cache_key = $campaign_id . ':' . $storyline_id;
    if (isset($this->storylineContactCache[$cache_key])) {
      return $this->storylineContactCache[$cache_key];
    }

    $contacts = [];
    if ($this->database->schema()->tableExists('dc_campaign_storylines')) {
      $row = $this->database->select('dc_campaign_storylines', 's')
        ->fields('s', ['storyline_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('storyline_id', $storyline_id)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      $storyline_data = json_decode((string) ($row['storyline_data'] ?? '{}'), TRUE) ?? [];
      foreach ((array) ($storyline_data['chapters'] ?? []) as $chapter) {
        if (!is_array($chapter)) {
          continue;
        }
        $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
        $chapter_name = trim((string) ($chapter['name'] ?? ''));
        if ($chapter_id !== '' && $chapter_name !== '') {
          $contacts[$chapter_id] = $chapter_name;
        }
        foreach ((array) ($chapter['scenes'] ?? []) as $scene) {
          if (!is_array($scene)) {
            continue;
          }
          $scene_id = trim((string) ($scene['scene_id'] ?? ''));
          $scene_name = trim((string) ($scene['name'] ?? ''));
          if ($scene_id !== '' && $scene_name !== '') {
            $contacts[$scene_id] = $scene_name;
          }
        }
      }

      foreach ((array) ($storyline_data['contacts'] ?? []) as $contact) {
        if (!is_array($contact)) {
          continue;
        }
        $runtime_entity_id = trim((string) ($contact['runtime_entity_id'] ?? ''));
        $display_name = trim((string) ($contact['display_name'] ?? ''));
        if ($runtime_entity_id !== '' && $display_name !== '') {
          $contacts[$runtime_entity_id] = $display_name;
        }
      }
    }

    $this->storylineContactCache[$cache_key] = $contacts;
    return $contacts;
  }

  /**
   * Return the canonical objective type options for quest authoring.
   */
  public function getObjectiveTypeOptions(): array {
    return $this->getObjectiveTypeService()->getObjectiveTypeOptions();
  }

  /**
   * Build and validate a canonical quest summary payload.
   */
  public function buildQuestSummaryPayload(
    ?string $location_id,
    array $active = [],
    array $offers = [],
    array $leads = [],
    int $campaign_id = 0,
    array $completed = [],
    ?string $audience = NULL
  ): array {
    $audience ??= $this->viewerQuestAudience($campaign_id);
    $entry = fn(array $quest_row): array => $this->buildQuestSummaryEntry($quest_row, $audience);
    $active_entries = array_values(array_map($entry, $active));
    $offer_entries = array_values(array_map($entry, $offers));
    $lead_entries = array_values(array_map($entry, $leads));
    $completed_entries = array_values(array_map($entry, $completed));
    $payload = [
      'schema_version' => self::QUEST_SUMMARY_SCHEMA_VERSION,
      'location_id' => $location_id !== NULL && trim($location_id) !== '' ? trim($location_id) : 'campaign',
      'active' => $active_entries,
      'offers' => $offer_entries,
      'leads' => $lead_entries,
      'completed' => $completed_entries,
      'storylines' => $campaign_id > 0 ? $this->buildJournalStorylineStatuses($campaign_id) : [],
      'management_tree' => $campaign_id > 0
        ? $this->buildQuestManagementTree($campaign_id, $active_entries, array_merge($offer_entries, $lead_entries), $location_id)
        : [],
      'counts' => [
        'active' => count($active),
        'offers' => count($offers),
        'leads' => count($leads),
        'completed' => count($completed),
      ],
    ];

    $validation = $this->stateValidationService->validateQuestSummary($payload);
    if (!($validation['valid'] ?? FALSE)) {
      throw new \InvalidArgumentException('Quest summary failed validation: ' . implode('; ', $validation['errors'] ?? []), 400);
    }

    return $payload;
  }

  /**
   * Status of every storyline the campaign's quests belong to.
   *
   * A storyline with a campaign record reports that record's status. A quest
   * group with no record (the introduction quests) is completed once every
   * quest the campaign holds for it is completed.
   *
   * @return array<int, array{storyline_id:string, name:string, status:string}>
   */
  protected function buildJournalStorylineStatuses(int $campaign_id): array {
    $query = $this->database->select('dc_campaign_quests', 'q');
    $query->leftJoin('dc_campaign_storylines', 's', 's.campaign_id = q.campaign_id AND s.storyline_id = q.storyline_id');
    $query->addField('q', 'storyline_id');
    $query->addExpression('MAX(s.name)', 'name');
    $query->addExpression('MAX(s.status)', 'record_status');
    $query->addExpression("SUM(CASE WHEN q.status = 'completed' THEN 0 ELSE 1 END)", 'open_quests');
    $query->condition('q.campaign_id', $campaign_id)
      ->isNotNull('q.storyline_id')
      ->condition('q.storyline_id', '', '<>')
      ->groupBy('q.storyline_id')
      ->orderBy('q.storyline_id');

    $storylines = [];
    foreach ($query->execute()->fetchAll(\PDO::FETCH_ASSOC) as $row) {
      $storylines[] = [
        'storyline_id' => (string) $row['storyline_id'],
        'name' => (string) ($row['name'] ?? $this->humanizeIdentifier($row['storyline_id'])),
        'status' => (string) ($row['record_status'] ?? ((int) $row['open_quests'] === 0 ? 'completed' : 'active')),
      ];
    }

    return $storylines;
  }

  private function questTemplateAuthority(): CanonicalQuestTemplateService {
    if ($this->canonicalQuestTemplates === NULL) {
      throw new \LogicException('CanonicalQuestTemplateService is required for quest template reads.');
    }
    return $this->canonicalQuestTemplates;
  }

  /**
   * Return the canonical NPC quest-giver policy registry.
   */
  protected function loadQuestGiverPolicyRegistry(): array {
    if ($this->questGiverPolicyRegistry !== NULL) {
      return $this->questGiverPolicyRegistry;
    }

    $path = dirname(__DIR__) . '/../config/npc_quest_giver_policies.json';
    if (!is_file($path)) {
      throw new \UnexpectedValueException('NPC quest-giver policy registry file is missing: ' . $path);
    }

    $payload = json_decode((string) file_get_contents($path), TRUE);
    if (!is_array($payload)) {
      throw new \UnexpectedValueException('NPC quest-giver policy registry is not valid JSON.');
    }

    $validation = $this->stateValidationService->validateNpcQuestGiverPolicies($payload);
    if (!($validation['valid'] ?? FALSE)) {
      throw new \InvalidArgumentException('NPC quest-giver policies failed validation: ' . implode('; ', $validation['errors'] ?? []), 400);
    }

    $this->questGiverPolicyRegistry = $payload;
    return $this->questGiverPolicyRegistry;
  }

  /**
   * Captures a validated policy source, not a publication attestation.
   */
  public function describeStorylineQuestGiverPolicySource(): array {
    $snapshot = [
      'schema_version' => 'storyline-quest-giver-policy-source-v1',
      'registry' => $this->loadQuestGiverPolicyRegistry(),
    ];
    return [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
  }

  /**
   * Validates a policy capture without reading the current registry.
   */
  public function requireStorylineQuestGiverPolicySource(array $pin): array {
    $snapshot = $pin['snapshot'] ?? NULL;
    $hash = $pin['snapshot_hash'] ?? NULL;
    if (!is_array($snapshot) || ($snapshot['schema_version'] ?? NULL) !== 'storyline-quest-giver-policy-source-v1'
      || !is_array($snapshot['registry'] ?? NULL)
      || !is_array($snapshot['registry']['policies'] ?? NULL)
      || !array_is_list($snapshot['registry']['policies'])
      || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
      throw new \UnexpectedValueException('storyline_quest_giver_policy_source_invalid');
    }
    $actual = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    if (!hash_equals($hash, $actual)) {
      throw new \UnexpectedValueException('storyline_quest_giver_policy_source_integrity_invalid');
    }
    $validation = $this->stateValidationService->validateNpcQuestGiverPolicies($snapshot['registry']);
    if (!($validation['valid'] ?? FALSE)) {
      throw new \UnexpectedValueException('storyline_quest_giver_policy_source_invalid');
    }
    return $snapshot['registry'];
  }

  /**
   * Return the configured NPC quest-giver policies.
   *
   * @return array<int, array<string, mixed>>
   *   Policy rows.
   */
  protected function getQuestGiverPolicies(): array {
    return array_values(array_filter(is_array($this->loadQuestGiverPolicyRegistry()['policies'] ?? NULL) ? $this->loadQuestGiverPolicyRegistry()['policies'] : [], 'is_array'));
  }

  /**
   * Determine whether the supplied giver may issue the template in context.
   */
  protected function isQuestTemplateAllowedForGiver(int $campaign_id, string $template_id, array $context, ?array $policy_registry = NULL, ?array $candidate_ids = NULL): bool {
    $giver_reference = $this->normalizeNullableString($context['giver_npc_id'] ?? NULL);
    if ($giver_reference === NULL) {
      return TRUE;
    }

    $storyline_template_id = $this->normalizeNullableString($context['storyline_template_id'] ?? NULL);
    $candidate_ids ??= $this->resolveQuestGiverPolicyIds($campaign_id, $giver_reference);
    $policy = $this->findQuestGiverPolicy($campaign_id, $giver_reference, $policy_registry, $candidate_ids);
    if ($policy === []) {
      $this->logger->warning('Quest giver policy missing: campaign={campaign_id} giver_reference={giver_reference} candidate_ids={candidate_ids} template_id={template_id} storyline_template_id={storyline_template_id}', [
        'campaign_id' => $campaign_id,
        'giver_reference' => $giver_reference,
        'candidate_ids' => implode(',', $candidate_ids),
        'template_id' => $template_id,
        'storyline_template_id' => $storyline_template_id ?? '',
      ]);
      return FALSE;
    }

    $allowed_templates = array_values(array_filter(array_map('strval', is_array($policy['allowed_quest_template_ids'] ?? NULL) ? $policy['allowed_quest_template_ids'] : [])));
    if ($allowed_templates !== [] && !in_array($template_id, $allowed_templates, TRUE)) {
      $this->logger->warning('Quest giver policy rejected template: campaign={campaign_id} giver_reference={giver_reference} template_id={template_id} allowed_templates={allowed_templates} candidate_ids={candidate_ids}', [
        'campaign_id' => $campaign_id,
        'giver_reference' => $giver_reference,
        'template_id' => $template_id,
        'allowed_templates' => implode(',', $allowed_templates),
        'candidate_ids' => implode(',', $candidate_ids),
      ]);
      return FALSE;
    }

    $allowed_storylines = array_values(array_filter(array_map('strval', is_array($policy['allowed_storyline_template_ids'] ?? NULL) ? $policy['allowed_storyline_template_ids'] : [])));
    if ($storyline_template_id !== NULL && $allowed_storylines !== [] && !in_array($storyline_template_id, $allowed_storylines, TRUE)) {
      $this->logger->warning('Quest giver policy rejected storyline: campaign={campaign_id} giver_reference={giver_reference} template_id={template_id} storyline_template_id={storyline_template_id} allowed_storylines={allowed_storylines} candidate_ids={candidate_ids}', [
        'campaign_id' => $campaign_id,
        'giver_reference' => $giver_reference,
        'template_id' => $template_id,
        'storyline_template_id' => $storyline_template_id,
        'allowed_storylines' => implode(',', $allowed_storylines),
        'candidate_ids' => implode(',', $candidate_ids),
      ]);
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Locate the policy row for one giver reference.
   */
  protected function findQuestGiverPolicy(int $campaign_id, string $giver_reference, ?array $policy_registry = NULL, ?array $candidate_ids = NULL): array {
    $candidate_ids ??= $this->resolveQuestGiverPolicyIds($campaign_id, $giver_reference);
    $policies = $policy_registry === NULL
      ? $this->getQuestGiverPolicies()
      : array_values(array_filter($policy_registry['policies'], 'is_array'));
    foreach ($policies as $policy) {
      $giver_ids = array_values(array_filter(array_map('strval', is_array($policy['giver_ids'] ?? NULL) ? $policy['giver_ids'] : [])));
      if ($giver_ids === []) {
        continue;
      }
      foreach ($candidate_ids as $candidate_id) {
        if (in_array($candidate_id, $giver_ids, TRUE)) {
          return $policy;
        }
      }
    }

    return [];
  }

  /**
   * Resolves policy IDs using a captured actor and its runtime binding.
   */
  private function resolvePinnedQuestGiverPolicyIds(int $campaign_id, string $template_id, string $giver_reference, array $pin): array {
    if ($campaign_id <= 0 || !ctype_digit($giver_reference)
      || (int) $giver_reference <= 0 || (string) (int) $giver_reference !== $giver_reference) {
      throw new \UnexpectedValueException('storyline_quest_giver_binding_invalid:' . $template_id);
    }
    $actor_id = $pin['snapshot']['actor_id'] ?? NULL;
    if (!is_string($actor_id) || $actor_id === '' || trim($actor_id) !== $actor_id) {
      throw new \UnexpectedValueException('storyline_actor_source_pin_identity_invalid:' . $template_id);
    }
    (new StorylineRealizationService($this->database))->assertStorylineActorSourcePin($actor_id, $pin);
    $binding = (new StorylineActorSourceBindingStorage($this->database))->find((int) $giver_reference);
    if ($binding === NULL || (int) $binding['campaign_id'] !== $campaign_id
      || $binding['actor_id'] !== $actor_id
      || (int) $binding['source_character_id'] !== $pin['snapshot']['source']['id']
      || !hash_equals($pin['snapshot_hash'], $binding['source_hash'])) {
      throw new \UnexpectedValueException('storyline_quest_giver_binding_invalid:' . $template_id);
    }
    $candidates = [$actor_id];
    if (str_starts_with($actor_id, 'npc_')) {
      $candidates[] = substr($actor_id, 4);
    }
    return array_values(array_filter(array_unique($candidates), static fn(string $id): bool => $id !== ''));
  }

  /**
   * Resolve a giver reference to the policy ids that may represent it.
   *
   * @return array<int, string>
   *   Candidate giver ids.
   */
  protected function resolveQuestGiverPolicyIds(int $campaign_id, string $giver_reference): array {
    $candidate_ids = [$giver_reference];
    if (str_starts_with($giver_reference, 'npc_')) {
      $candidate_ids[] = substr($giver_reference, 4);
    }
    if ($campaign_id > 0 && ctype_digit($giver_reference) && $this->database->schema()->tableExists('dc_campaign_characters')) {
      $row = $this->database->select('dc_campaign_characters', 'cc')
        ->fields('cc', ['instance_id', 'state_data'])
        ->condition('campaign_id', $campaign_id)
        ->condition('id', (int) $giver_reference)
        ->range(0, 1)
        ->execute()
        ->fetchAssoc();
      if (is_array($row) && !empty($row['instance_id'])) {
        $instance_id = (string) $row['instance_id'];
        $candidate_ids[] = $instance_id;
        if (str_starts_with($instance_id, 'npc_')) {
          $candidate_ids[] = substr($instance_id, 4);
        }
      }
      $state = is_array($row) ? (json_decode((string) ($row['state_data'] ?? '{}'), TRUE) ?: []) : [];
      $metadata = is_array($state['metadata'] ?? NULL) ? $state['metadata'] : [];
      foreach ([
        (string) ($state['content_id'] ?? ''),
        (string) ($metadata['content_id'] ?? ''),
        (string) ($state['runtime_entity_id'] ?? ''),
        (string) ($metadata['runtime_entity_id'] ?? ''),
      ] as $candidate_id) {
        $candidate_id = trim($candidate_id);
        if ($candidate_id === '') {
          continue;
        }
        $candidate_ids[] = $candidate_id;
        if (str_starts_with($candidate_id, 'npc_')) {
          $candidate_ids[] = substr($candidate_id, 4);
        }
      }
    }

    return array_values(array_unique(array_filter(array_map('strval', $candidate_ids))));
  }

  /**
   * Find templates appropriate for party level.
   *
   * @param int $party_level
   *   Party level.
   * @param array $tags
   *   Location tags to match.
   *
   * @return array
   *   Array of matching templates.
   */
  protected function findTemplatesForLevel(int $party_level, array $tags = []): array {
    $query = $this->database->select('dc_canonical_quests', 't')
      ->fields('t')
      ->condition('level_min', $party_level, '<=')
      ->condition('level_max', $party_level, '>=');

    $templates = $query->execute()->fetchAll(\PDO::FETCH_ASSOC);
    if (empty($templates)) {
      return [];
    }

    $requested_tags = $this->normalizeTags($tags);

    // Without location tags, keep behavior random.
    if (empty($requested_tags)) {
      shuffle($templates);
      return array_slice($templates, 0, 10);
    }

    $matched = [];
    $fallback = [];

    foreach ($templates as $template) {
      $template_tags = $this->decodeTemplateTags($template['tags'] ?? '[]');
      $overlap = array_values(array_intersect($requested_tags, $template_tags));
      $score = count($overlap);

      if ($score > 0) {
        $template['_tag_score'] = $score;
        $matched[] = $template;
      }
      else {
        $fallback[] = $template;
      }
    }

    usort($matched, static function (array $a, array $b): int {
      $score_cmp = (int) ($b['_tag_score'] ?? 0) <=> (int) ($a['_tag_score'] ?? 0);
      if ($score_cmp !== 0) {
        return $score_cmp;
      }
      return strcmp((string) ($a['template_id'] ?? ''), (string) ($b['template_id'] ?? ''));
    });

    shuffle($fallback);
    $ordered = array_merge($matched, $fallback);

    // Remove internal scoring field before returning.
    $ordered = array_map(static function (array $row): array {
      unset($row['_tag_score']);
      return $row;
    }, $ordered);

    return array_slice($ordered, 0, 10);
  }

  /**
   * Normalize tags to lowercase tokens.
   */
  protected function normalizeTags(array $tags): array {
    $normalized = [];
    foreach ($tags as $tag) {
      if (!is_string($tag) && !is_numeric($tag)) {
        continue;
      }

      $value = strtolower(trim((string) $tag));
      if ($value === '') {
        continue;
      }

      $normalized[$value] = TRUE;
    }

    return array_keys($normalized);
  }

  /**
   * Decode template tag payload from database.
   */
  protected function decodeTemplateTags(?string $raw_tags): array {
    if ($raw_tags === NULL || $raw_tags === '') {
      return [];
    }

    $decoded = json_decode($raw_tags, TRUE);
    if (!is_array($decoded)) {
      return [];
    }

    return $this->normalizeTags($decoded);
  }

  /**
   * Generate unique quest ID for campaign.
   *
   * @param int $campaign_id
   *   Campaign ID.
   * @param string $template_id
   *   Template ID.
   *
   * @return string
   *   Unique quest identifier.
   */
  protected function generateQuestId(int $campaign_id, string $template_id): string {
    $suffix = '_' . $campaign_id . '_' . uniqid();
    $max_template_length = max(8, 100 - strlen($suffix));
    $template_prefix = trim(substr($template_id, 0, $max_template_length), '-_');
    if ($template_prefix === '') {
      $template_prefix = 'quest';
    }

    return $template_prefix . $suffix;
  }

  /**
   * Build variable values for template substitution.
   *
   * @param array $template
   *   Quest template.
   * @param array $context
   *   Generation context.
   * @param int $campaign_id
   *   Campaign ID.
   * @param array|null $room_hints
   *   Captured room hints, or NULL to resolve current hints.
   *
   * @return array
   *   Variable values.
   */
  protected function buildVariables(array $template, array $context, int $campaign_id = 0, ?array $room_hints = NULL): array {
    $variables = $context;
    $template_id = trim((string) ($template['template_id'] ?? ''));
    $location_id = trim((string) ($context['location'] ?? ''));
    if ($campaign_id > 0 && $template_id !== '' && $location_id !== '') {
      $hints = $room_hints ?? $this->loadQuestAssociationContextHints($campaign_id, $location_id, $template_id, $template);
      foreach ($hints as $key => $value) {
        if (!array_key_exists($key, $variables) || $variables[$key] === '' || $variables[$key] === NULL) {
          $variables[$key] = $value;
        }
      }
    }

    return $variables;
  }

  /**
   * Projects hints from a captured room source, not a publication attestation.
   */
  private function storylineQuestRoomHints(array $source, ?string $location, string $template_id, array $template): array {
    $version_id = $source['version_id'] ?? NULL;
    if (!is_string($version_id) || $version_id === '' || trim($version_id) !== $version_id
      || $location === NULL || ($source['runtime_room_id'] ?? NULL) !== $location) {
      throw new \UnexpectedValueException('storyline_quest_room_source_identity_invalid:' . $template_id);
    }
    $room = RoomEditorService::decodePublishedRoomSource($version_id, $source);
    if (!is_array($room['placements'] ?? NULL) || !array_is_list($room['placements'])) {
      throw new \UnexpectedValueException('storyline_quest_room_source_placements_invalid:' . $version_id);
    }
    foreach ($room['placements'] as $placement) {
      if (!is_array($placement) || !is_array($placement['definition_ref'] ?? NULL)) {
        throw new \UnexpectedValueException('storyline_quest_room_source_placements_invalid:' . $version_id);
      }
      if (($placement['definition_ref']['family'] ?? NULL) === 'actor'
        && !array_key_exists('actor_quest_defaults_snapshot', $placement)) {
        throw new \UnexpectedValueException('storyline_quest_room_actor_defaults_unresolved:' . $version_id);
      }
    }
    $runtime = (new CanonicalRoomProjectionService())->buildRuntimeRoom([
      'room_id' => $source['room_id'],
      'room_version_id' => $version_id,
      'room_payload' => $room,
      'row' => $source,
    ], ['runtime_room_id' => $location]);
    return $this->extractQuestAssociationHints(
      (string) $runtime['name'],
      $runtime['_contents_data'],
      $template_id,
      $template,
      FALSE,
    );
  }

  /**
   * Resolve template variables in text.
   *
   * @param string $text
   *   Text with variables like {variable_name}.
   * @param array $variables
   *   Variable values.
   *
   * @return string
   *   Resolved text.
   */
  protected function resolveVariables(string $text, array $variables): string {
    foreach ($variables as $key => $value) {
      if (is_string($value) || is_numeric($value)) {
        $text = str_replace('{' . $key . '}', (string) $value, $text);
      }
    }
    return $text;
  }

  /**
   * Load variable hints from room quest associations and questgiver metadata.
   *
   * @return array<string, string>
   *   Template variable hints keyed by variable name.
   */
  protected function loadQuestAssociationContextHints(int $campaign_id, string $location_id, string $template_id, array $template = []): array {
    if ($campaign_id <= 0 || $location_id === '' || $template_id === '') {
      return [];
    }

    $hints = $this->loadQuestAssociationHintsFromCampaignRoom($campaign_id, $location_id, $template_id, $template);
    $canonical_hints = $this->loadQuestAssociationHintsFromCanonicalRoom($location_id, $template_id, $template);
    if ($hints === []) {
      return $canonical_hints;
    }

    foreach ($canonical_hints as $key => $value) {
      if (!isset($hints[$key]) || trim((string) $hints[$key]) === '') {
        $hints[$key] = $value;
      }
    }

    return $hints;
  }

  /**
   * Load variable hints from campaign room instance associations.
   *
   * @return array<string,string>
   */
  protected function loadQuestAssociationHintsFromCampaignRoom(int $campaign_id, string $location_id, string $template_id, array $template = []): array {
    if (
      $campaign_id <= 0
      || $location_id === ''
      || $template_id === ''
      || !$this->database->schema()->tableExists('dc_campaign_rooms')
    ) {
      return [];
    }

    $row = $this->database->select('dc_campaign_rooms', 'r')
      ->fields('r', ['name', 'contents_data'])
      ->condition('campaign_id', $campaign_id)
      ->condition('room_id', $location_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row)) {
      return [];
    }

    return $this->extractQuestAssociationHints(
      (string) ($row['name'] ?? ''),
      json_decode((string) ($row['contents_data'] ?? '{}'), TRUE),
      $template_id,
      $template
    );
  }

  /**
   * Load variable hints from canonical room associations.
   *
   * @return array<string,string>
   */
  protected function loadQuestAssociationHintsFromCanonicalRoom(string $location_id, string $template_id, array $template = []): array {
    if ($location_id === '' || $template_id === '') {
      return [];
    }

    $query = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['name', 'contents_data']);
    $query->condition(
      $query->orConditionGroup()
        ->condition('room_id', $location_id)
        ->condition('source_room_id', $location_id)
    );
    $row = $query->range(0, 1)->execute()->fetchAssoc();
    if (!is_array($row)) {
      return [];
    }

    return $this->extractQuestAssociationHints(
      (string) ($row['name'] ?? ''),
      json_decode((string) ($row['contents_data'] ?? '{}'), TRUE),
      $template_id,
      $template
    );
  }

  /**
   * Build item/target hints from room contents for a quest template.
   *
   * @param mixed $decoded_contents
   *   Decoded room contents payload.
   *
   * @return array<string,string>
   */
  protected function extractQuestAssociationHints(string $room_name, $decoded_contents, string $template_id, array $template = [], bool $allow_registry_lookup = TRUE): array {
    $contents = is_array($decoded_contents) ? $decoded_contents : [];
    if ($contents === []) {
      return [];
    }

    $hints = [];
    $room_name = trim($room_name);
    if ($room_name !== '') {
      $hints['room_name'] = $room_name;
    }

    foreach ((array) ($contents['npcs'] ?? []) as $npc) {
      if (!is_array($npc)) {
        continue;
      }
      foreach ((array) ($npc['quests'] ?? []) as $quest) {
        if (!is_array($quest) || trim((string) ($quest['quest_id'] ?? '')) !== $template_id) {
          continue;
        }
        $item_name = $this->deriveItemNameFromQuestLabel((string) ($quest['title'] ?? ''), $template);
        if ($item_name !== '') {
          $hints['item_name'] = $item_name;
        }
      }
    }

    $associated_item_names = [];
    foreach ((array) ($contents['items'] ?? []) as $item) {
      if (!is_array($item)) {
        continue;
      }
      $quest_association = trim((string) ($item['quest_association'] ?? ''));
      $name = trim((string) ($item['name'] ?? ''));
      $item_id = trim((string) ($item['content_id'] ?? $item['id'] ?? ''));
      if ($allow_registry_lookup && ($quest_association === '' || $name === '' || $name === 'Unknown') && $item_id !== '') {
        $reg_row = $this->database->select('dungeoncrawler_content_registry', 'r')
          ->fields('r', ['name', 'schema_data'])
          ->condition('content_type', 'item')
          ->condition('content_id', $item_id)
          ->range(0, 1)
          ->execute()
          ->fetchAssoc();
        if (is_array($reg_row)) {
          $reg_schema = json_decode((string) ($reg_row['schema_data'] ?? '{}'), TRUE);
          if ($quest_association === '' && is_array($reg_schema)) {
            $quest_association = trim((string) ($reg_schema['quest_association'] ?? ''));
          }
          if ($name === '' || $name === 'Unknown') {
            $name = trim((string) ($reg_row['name'] ?? ($reg_schema['name'] ?? '')));
          }
        }
      }
      if ($quest_association !== $template_id) {
        continue;
      }
      if ($name !== '') {
        $associated_item_names[$name] = ($associated_item_names[$name] ?? 0) + 1;
      }
    }

    if ($associated_item_names !== []) {
      arsort($associated_item_names);
      $hints['item_name'] = $hints['item_name'] ?? (string) array_key_first($associated_item_names);
      $hints['target_count'] = (string) array_sum($associated_item_names);
    }

    return $hints;
  }

  /**
   * Hard-fail quest generation if unresolved template tokens remain.
   */
  protected function assertNoUnresolvedTemplateTokens(
    string $quest_name,
    string $quest_description,
    array $generated_objectives,
    string $template_id,
    int $campaign_id
  ): void {
    $has_token = static fn(string $value): bool => preg_match('/\{[a-z_][a-z0-9_]*\}/i', $value) === 1;
    if ($has_token($quest_name)) {
      throw new \InvalidArgumentException(sprintf(
        'Quest template token resolution failed for %s in campaign %d: unresolved token in quest name "%s".',
        $template_id,
        $campaign_id,
        $quest_name
      ));
    }
    if ($has_token($quest_description)) {
      throw new \InvalidArgumentException(sprintf(
        'Quest template token resolution failed for %s in campaign %d: unresolved token in quest description.',
        $template_id,
        $campaign_id
      ));
    }

    $encoded = json_encode($generated_objectives, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (is_string($encoded) && $has_token($encoded)) {
      throw new \InvalidArgumentException(sprintf(
        'Quest template token resolution failed for %s in campaign %d: unresolved token in generated objectives.',
        $template_id,
        $campaign_id
      ));
    }
  }

  /**
   * Derive an item placeholder from a questgiver-facing title.
   */
  protected function deriveItemNameFromQuestLabel(string $label, array $template = []): string {
    $label = trim($label);
    if ($label === '') {
      return '';
    }

    if (preg_match('/^(?:collect|gather|recover|find|bring)\s+(.+)$/i', $label, $matches) !== 1) {
      return $label;
    }

    $item_name = trim((string) ($matches[1] ?? ''));
    $template_name = strtolower(trim((string) ($template['name'] ?? '')));
    if ($item_name !== '' && str_starts_with(strtolower($item_name), 'lost ') && str_contains($template_name, 'lost {item_name}')) {
      $item_name = trim(substr($item_name, 5));
    }

    return $item_name;
  }

  /**
   * Generate objectives from schema with target values.
   *
   * @param array $objectives_schema
   *   Objectives schema from template.
   * @param array $variables
   *   Variable values.
   * @param array $context
   *   Generation context.
   *
   * @return array
   *   Generated objectives with targets.
   */
  protected function generateObjectives(
    array $objectives_schema,
    array $variables,
    array $context
  ): array {
    $this->getObjectiveTypeService()->assertObjectivePhases($objectives_schema);
    $objectives = [];

    foreach ($objectives_schema as $phase_data) {
      $phase_objectives = [];

      foreach ((array) ($phase_data['objectives'] ?? []) as $obj) {
        if (!is_array($obj)) {
          continue;
        }
        $phase_objectives[] = $this->generateObjectiveNode($obj, $variables, $context);
      }

      $objectives[] = [
        'phase' => $phase_data['phase'],
        'objectives' => $phase_objectives,
      ];
    }

    return $this->applyDefaultObjectiveDependencies($objectives);
  }

  /**
   * Verifies an initial quest goal against captured candidate inputs.
   *
   * This checks generation consistency, not publication or campaign mapping.
   */
  public function assertPinnedInitialQuestGoal(string $template_id, array $quest_source, array $instance, ?array $storyline_goal): void {
    $source = CanonicalQuestTemplateService::requireStorylineQuestSourcePin($template_id, $quest_source);
    $impact = $source['story_impact'] ?? NULL;
    if ($impact !== NULL && !is_string($impact)) {
      throw new \UnexpectedValueException('storyline_quest_goal_impact_invalid:' . $template_id);
    }
    $impact = $impact === NULL || $impact === '' ? [] : json_decode($impact, TRUE, 512, JSON_THROW_ON_ERROR);
    $data = json_decode((string) ($instance['quest_data'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    $phases = json_decode((string) ($instance['generated_objectives'] ?? ''), TRUE, 512, JSON_THROW_ON_ERROR);
    if (!is_array($impact) || !is_array($data) || !is_array($phases) || !array_is_list($phases)
      || (array_key_exists('variables', $data) && !is_array($data['variables']))) {
      throw new \UnexpectedValueException('storyline_quest_goal_instance_invalid:' . $template_id);
    }
    $expected = $this->generateQuestGoal($impact, $phases, $data['variables'] ?? [], $storyline_goal);
    if (array_key_exists('goal', $expected) !== array_key_exists('goal', $data)
      || (array_key_exists('goal', $expected)
        && json_encode($expected['goal'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)
          !== json_encode($data['goal'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR))) {
      throw new \UnexpectedValueException('storyline_quest_goal_instance_mismatch:' . $template_id);
    }
  }

  /**
   * The quest's goal, when its template states one, ready for play.
   *
   * @return array{goal?: array}
   *
   * @throws \DomainException
   *   `quest_goal_invalid:<messages>` when the template's goal is defective.
   */
  protected function generateQuestGoal(array $story_impact, array $generated_objectives, array $variables, ?array $storyline_goal = NULL): array {
    // A standalone quest states its goal on its template; a storyline quest
    // states it on the storyline. One quest has one author for its goal.
    if (array_key_exists('goal', $story_impact) && $storyline_goal !== NULL) {
      throw new \DomainException('quest_goal_declared_twice: on the quest template and on its storyline.');
    }
    if (!array_key_exists('goal', $story_impact) && $storyline_goal === NULL) {
      return [];
    }
    $goal = $storyline_goal ?? $story_impact['goal'];
    if (!is_array($goal)) {
      throw new \DomainException('quest_goal_invalid:goal must be an object.');
    }
    QuestGoalContract::assertValid($goal, $generated_objectives);
    $goal['goal_text'] = $this->resolveVariables($goal['goal_text'], $variables);
    foreach ($goal['approaches'] as &$approach) {
      $approach['label'] = $this->resolveVariables($approach['label'], $variables);
      $approach['outcome_label'] = $this->resolveVariables($approach['outcome_label'], $variables);
    }
    unset($approach);

    return ['goal' => QuestGoalContract::start($goal)];
  }

  /**
   * The goal the campaign's storyline states for one of its quests.
   */
  protected function storylineQuestNodeGoal(int $campaign_id, ?string $storyline_id, string $template_id): ?array {
    if ($storyline_id === NULL || $this->storylineManager === NULL) {
      return NULL;
    }
    $storyline = $this->storylineManager->getCampaignStoryline($campaign_id, $storyline_id, FALSE);
    $nodes = $storyline['storyline_data']['questline']['quest_nodes'] ?? ($storyline['questline']['quest_nodes'] ?? []);
    foreach ((array) $nodes as $node) {
      if (is_array($node) && (string) ($node['quest_id'] ?? '') === $template_id) {
        return QuestGoalContract::fromStorylineNode($node);
      }
    }

    return NULL;
  }

  /**
   * Generate one objective node, including nested child objectives.
   */
  protected function generateObjectiveNode(array $objective_schema, array $variables, array $context): array {
    $generated_obj = [
      'objective_id' => trim((string) ($objective_schema['objective_id'] ?? $objective_schema['id'] ?? 'objective')),
      'type' => $this->getObjectiveTypeService()->determineObjectiveType($objective_schema),
      'description' => $this->resolveVariables((string) ($objective_schema['description'] ?? $objective_schema['objective_id'] ?? 'Objective'), $variables),
      'completed' => !empty($objective_schema['completed']),
    ];
    if (isset($objective_schema['next_step']) && trim((string) $objective_schema['next_step']) !== '') {
      $generated_obj['next_step'] = trim($this->resolveVariables((string) $objective_schema['next_step'], $variables));
    }
    if (array_key_exists('depends_on', $objective_schema)) {
      $generated_obj['depends_on'] = $this->normalizeObjectiveDependencies($objective_schema['depends_on'], $generated_obj['objective_id']);
    }

    switch ($generated_obj['type']) {
      case 'kill':
        $target_count = $objective_schema['target_count'] ?? $this->numberGeneration->rollRange(
          $objective_schema['target_count_range'][0] ?? 5,
          $objective_schema['target_count_range'][1] ?? 10
        );
        $generated_obj['target'] = $this->resolveVariables((string) ($objective_schema['target'] ?? ''), $variables);
        $generated_obj['current'] = 0;
        $generated_obj['target_count'] = max(1, (int) $target_count);
        $variables['target_count'] = (string) $generated_obj['target_count'];
        break;

      case 'collect':
        $range = is_array($objective_schema['target_count_range'] ?? NULL) ? array_values($objective_schema['target_count_range']) : [];
        if (isset($objective_schema['target_count'])) {
          $target_count = $objective_schema['target_count'];
        }
        elseif (isset($variables['target_count']) && is_numeric($variables['target_count'])) {
          $target_count = (int) $variables['target_count'];
        }
        elseif (count($range) === 2) {
          $target_count = $this->numberGeneration->rollRange((int) $range[0], (int) $range[1]);
        }
        else {
          $target_count = $this->numberGeneration->rollRange(3, 8);
        }
        $generated_obj['item'] = $this->resolveVariables((string) ($objective_schema['item'] ?? ''), $variables);
        $generated_obj['current'] = 0;
        $generated_obj['target_count'] = max(1, (int) $target_count);
        $variables['target_count'] = (string) $generated_obj['target_count'];
        if (!array_key_exists('location', $objective_schema) && !array_key_exists('location_id', $objective_schema) && !empty($context['location'])) {
          $generated_obj['location_id'] = trim((string) $context['location']);
        }
        break;

      case 'explore':
        $generated_obj['location'] = $this->resolveVariables((string) ($objective_schema['location'] ?? ''), $variables);
        $generated_obj['discovered'] = FALSE;
        if (isset($objective_schema['search_narration'])) {
          $generated_obj['search_narration'] = $objective_schema['search_narration'];
        }
        break;

      case 'escort':
        $generated_obj['npc_id'] = $context['escort_npc_id'] ?? NULL;
        $generated_obj['npc_ref'] = $this->resolveVariables((string) ($objective_schema['npc_ref'] ?? ''), $variables);
        $generated_obj['target'] = $this->resolveVariables((string) ($objective_schema['target'] ?? ''), $variables);
        $generated_obj['destination'] = $this->resolveVariables((string) ($objective_schema['destination'] ?? ''), $variables);
        $generated_obj['arrived'] = FALSE;
        $path_encounters = $this->buildEscortPathEncounters($objective_schema, $variables, $generated_obj['target'], $generated_obj['destination']);
        if ($path_encounters !== []) {
          $generated_obj['path_encounters'] = $path_encounters;
          $generated_obj['children'] = $this->buildEscortRuntimeObjectives(
            $generated_obj['objective_id'],
            $path_encounters,
            $generated_obj['target'],
            $generated_obj['destination']
          );
          $generated_obj['completion_criteria'] = [
            'kind' => 'all_children',
            'metric' => 'children_completed',
            'required_value' => TRUE,
            'description' => $generated_obj['target'] !== '' && $generated_obj['destination'] !== ''
              ? 'Resolve the escort journey beats and get ' . $generated_obj['target'] . ' safely to ' . $generated_obj['destination'] . '.'
              : 'Resolve the escort journey beats and reach the destination safely.',
          ];
        }
        break;

      case 'interact':
        $generated_obj['target'] = $this->resolveVariables((string) ($objective_schema['target'] ?? ''), $variables);
        if (array_key_exists('item', $objective_schema)) {
          $generated_obj['item'] = $this->resolveVariables((string) $objective_schema['item'], $variables);
        }
        if (!array_key_exists('location', $objective_schema) && !array_key_exists('location_id', $objective_schema) && !empty($context['location'])) {
          $generated_obj['location_id'] = trim((string) $context['location']);
        }
        if (trim((string) ($objective_schema['requires_check'] ?? '')) !== '') {
          $generated_obj['requires_check'] = trim((string) $objective_schema['requires_check']);
        }
        break;

      case 'investigate':
        $generated_obj['target'] = $this->resolveVariables((string) ($objective_schema['target'] ?? ''), $variables);
        if (!array_key_exists('location', $objective_schema) && !array_key_exists('location_id', $objective_schema) && $generated_obj['target'] !== '') {
          $generated_obj['location'] = $generated_obj['target'];
        }
        $generated_obj['discovered'] = FALSE;
        $generated_obj['current'] = 0;
        $generated_obj['target_count'] = max(1, (int) ($objective_schema['target_count'] ?? 1));
        break;
    }

    foreach (['location', 'location_id', 'destination', 'destination_id'] as $field) {
      if (array_key_exists($field, $objective_schema)) {
        $generated_obj[$field] = $this->resolveVariables((string) ($objective_schema[$field] ?? ''), $variables);
      }
    }

    $children = [];
    foreach ($this->extractNestedObjectiveDefinitions($objective_schema) as $child_schema) {
      $children[] = $this->generateObjectiveNode($child_schema, $variables, $context);
    }
    if ($children !== []) {
      $generated_obj['children'] = $children;
    }

    $criteria_schema = $objective_schema['completion_criteria'] ?? [];
    if (is_array($criteria_schema)) {
      foreach ($criteria_schema as $criteria_key => $criteria_value) {
        if (is_string($criteria_value)) {
          $criteria_schema[$criteria_key] = $this->resolveVariables($criteria_value, $variables);
        }
      }
    }
    $generated_obj['completion_criteria'] = $this->normalizeObjectiveCompletionCriteria($criteria_schema, $generated_obj);
    if (($generated_obj['completion_criteria']['kind'] ?? '') === 'count' && isset($generated_obj['target_count'])) {
      $generated_obj['completion_criteria']['target_count'] = max(1, (int) $generated_obj['target_count']);
    }
    if (trim((string) ($generated_obj['next_step'] ?? '')) === '') {
      $generated_obj['next_step'] = $this->deriveGeneratedObjectiveNextStep($generated_obj);
    }
    $generated_obj['depends_on'] = $this->normalizeObjectiveDependencies($generated_obj['depends_on'] ?? [], $generated_obj['objective_id']);

    return $generated_obj;
  }

  /**
   * Build a concrete player action for one generated objective.
   */
  protected function deriveGeneratedObjectiveNextStep(array $objective): string {
    $type = strtolower(trim((string) ($objective['type'] ?? 'objective')));
    $description = trim((string) ($objective['description'] ?? 'this objective'));
    $target = trim((string) ($objective['target'] ?? ''));
    $item = trim((string) ($objective['item'] ?? ''));
    $location = trim((string) ($objective['location'] ?? $objective['location_id'] ?? ''));
    $destination = trim((string) ($objective['destination'] ?? $objective['destination_id'] ?? ''));
    $count = max(1, (int) ($objective['target_count'] ?? $objective['completion_criteria']['target_count'] ?? 1));

    return match ($type) {
      'collect' => 'Search' . ($location !== '' ? " {$location}" : ' the room') . " and collect {$count} " . ($item !== '' ? $item : 'required items') . '.',
      'kill' => 'Engage and defeat ' . $count . ' ' . ($target !== '' ? $target : 'hostile targets') . '.',
      'explore' => 'Travel to and reveal ' . ($location !== '' ? $location : 'the target location') . '.',
      'investigate' => 'Investigate ' . ($target !== '' ? $target : ($location !== '' ? $location : 'the active lead')) . ' and record what you find.',
      'escort' => 'Protect ' . ($target !== '' ? $target : 'the escort target') . ' and reach ' . ($destination !== '' ? $destination : 'the destination') . '.',
      'interact' => 'Speak with or interact with ' . ($target !== '' ? $target : $description) . '.',
      'composite' => 'Complete the nested objectives listed under this step.',
      default => "Complete this objective: {$description}.",
    };
  }

  /**
   * Build generated path encounters for one escort objective.
   *
   * @return array<int, array<string, mixed>>
   *   Generated encounter descriptors.
   */
  protected function buildEscortPathEncounters(array $objective_schema, array $variables, string $escort_target, string $destination): array {
    $range = is_array($objective_schema['encounter_count_range'] ?? NULL) ? array_values($objective_schema['encounter_count_range']) : [];
    if (count($range) !== 2) {
      return [];
    }

    $minimum = max(1, (int) ($range[0] ?? 1));
    $maximum = max($minimum, (int) ($range[1] ?? $minimum));
    $encounter_count = $this->numberGeneration->rollRange($minimum, $maximum);

    $encounter_types = $this->normalizeEscortEncounterList(
      is_array($objective_schema['encounter_types'] ?? NULL) ? $objective_schema['encounter_types'] : [],
      ['social', 'problem_solving', 'combat']
    );
    $encounter_profiles = $this->normalizeEscortEncounterList(
      is_array($objective_schema['encounter_profiles'] ?? NULL) ? $objective_schema['encounter_profiles'] : [],
      ['negotiation_collapse', 'chase_transition', 'ambush']
    );

    $encounters = [];
    $target_label = $escort_target !== '' ? $escort_target : 'the escort target';
    $destination_label = $destination !== '' ? $destination : 'safety';
    $objective_id = strtolower(trim((string) ($objective_schema['objective_id'] ?? 'escort')));
    $objective_id = preg_replace('/[^a-z0-9]+/', '_', $objective_id) ?? 'escort';
    $objective_id = trim($objective_id, '_') ?: 'escort';

    for ($index = 1; $index <= $encounter_count; $index++) {
      $encounter_type = $encounter_types[($index - 1) % count($encounter_types)];
      $setup_profile = $encounter_profiles[($index - 1) % count($encounter_profiles)];
      $encounters[] = [
        'encounter_id' => $objective_id . '_path_encounter_' . $index,
        'sequence' => $index,
        'encounter_type' => $encounter_type,
        'setup_profile' => $setup_profile,
        'description' => $this->buildEscortEncounterDescription($encounter_type, $setup_profile, $target_label, $destination_label),
        'target' => $target_label,
        'destination' => $destination_label,
        'resolved' => FALSE,
      ];
    }

    return $encounters;
  }

  /**
   * Materialize escort path encounters into runtime child objectives.
   *
   * @return array<int, array<string, mixed>>
   *   Runtime child objectives.
   */
  protected function buildEscortRuntimeObjectives(string $parent_objective_id, array $path_encounters, string $escort_target, string $destination): array {
    $children = [];
    $previous_child_objective_id = '';

    foreach ($path_encounters as $index => $encounter) {
      if (!is_array($encounter)) {
        continue;
      }

      $sequence = max(1, (int) ($encounter['sequence'] ?? ($index + 1)));
      $encounter_id = trim((string) ($encounter['encounter_id'] ?? $parent_objective_id . '_path_encounter_' . $sequence));
      if ($encounter_id === '') {
        continue;
      }

      $child_objective_id = $parent_objective_id . '_runtime_' . $sequence;
      $depends_on = $previous_child_objective_id !== '' ? [$previous_child_objective_id] : [$parent_objective_id];

      $children[] = [
        'objective_id' => $child_objective_id,
        'type' => 'interact',
        'target' => $encounter_id,
        'description' => trim((string) ($encounter['description'] ?? ('Handle escort encounter ' . $sequence))),
        'next_step' => 'Handle escort encounter ' . $sequence . ' on the route to ' . ($destination !== '' ? $destination : 'the destination') . '.',
        'depends_on' => $depends_on,
        'completed' => !empty($encounter['resolved']),
        'hidden' => $sequence > 1,
        'encounter_id' => $encounter_id,
        'encounter_type' => trim((string) ($encounter['encounter_type'] ?? 'encounter')),
        'setup_profile' => trim((string) ($encounter['setup_profile'] ?? 'escort')),
        'completion_criteria' => [
          'kind' => 'flag',
          'metric' => 'completed',
          'required_value' => TRUE,
          'description' => trim((string) ($encounter['description'] ?? 'Resolve this escort encounter.')),
        ],
      ];
      $previous_child_objective_id = $child_objective_id;
    }

    $arrival_description = $escort_target !== '' && $destination !== ''
      ? 'Get ' . $escort_target . ' safely to ' . $destination . '.'
      : ($destination !== '' ? 'Reach ' . $destination . ' safely.' : 'Reach the escort destination safely.');
    $children[] = [
      'objective_id' => $parent_objective_id . '_arrive',
      'type' => 'explore',
      'location' => $destination,
      'description' => $arrival_description,
      'next_step' => 'Travel with the escort target to ' . ($destination !== '' ? $destination : 'the destination') . '.',
      'depends_on' => $previous_child_objective_id !== '' ? [$previous_child_objective_id] : [$parent_objective_id],
      'completed' => FALSE,
      'hidden' => $path_encounters !== [],
      'escort_arrival' => TRUE,
      'completion_criteria' => [
        'kind' => 'flag',
        'metric' => 'discovered',
        'required_value' => TRUE,
        'description' => $arrival_description,
      ],
    ];

    return $children;
  }

  /**
   * Normalize one escort encounter metadata list.
   *
   * @param array<int|string, mixed> $values
   *   Candidate values.
   * @param array<int, string> $fallback
   *   Fallback values.
   *
   * @return array<int, string>
   *   Normalized list.
   */
  protected function normalizeEscortEncounterList(array $values, array $fallback): array {
    $normalized = array_values(array_filter(array_map(function (mixed $value): string {
      return trim((string) $value);
    }, $values)));

    return $normalized !== [] ? $normalized : $fallback;
  }

  /**
   * Build a human-readable escort encounter description.
   */
  protected function buildEscortEncounterDescription(string $encounter_type, string $setup_profile, string $escort_target, string $destination): string {
    return match (strtolower($encounter_type)) {
      'combat' => 'Overcome a ' . str_replace('_', ' ', strtolower($setup_profile)) . ' while protecting ' . $escort_target . ' on the road to ' . $destination . '.',
      'hazard' => 'Navigate a ' . str_replace('_', ' ', strtolower($setup_profile)) . ' hazard without losing ' . $escort_target . ' before reaching ' . $destination . '.',
      'stealth' => 'Slip ' . $escort_target . ' past a ' . str_replace('_', ' ', strtolower($setup_profile)) . ' obstacle on the way to ' . $destination . '.',
      'problem_solving' => 'Resolve a ' . str_replace('_', ' ', strtolower($setup_profile)) . ' complication so ' . $escort_target . ' can keep moving toward ' . $destination . '.',
      default => 'Handle a ' . str_replace('_', ' ', strtolower($setup_profile)) . ' encounter while escorting ' . $escort_target . ' toward ' . $destination . '.',
    };
  }

  /**
   * Scale rewards based on party level and difficulty.
   *
   * @param array $rewards_schema
   *   Rewards schema from template.
   * @param int $party_level
   *   Average party level.
   * @param string $difficulty
   *   Difficulty: trivial, low, moderate, severe, extreme.
   * @param array|null $loot_table_pins
   *   Exact loot sources, or NULL to use the current library.
   *
   * @return array
   *   Scaled rewards.
   */
  protected function scaleRewards(
    array $rewards_schema,
    int $party_level,
    string $difficulty,
    ?array $loot_table_pins = NULL
  ): array {
    $difficulty_multipliers = [
      'trivial' => 0.5,
      'low' => 0.75,
      'moderate' => 1.0,
      'severe' => 1.5,
      'extreme' => 2.0,
    ];

    $multiplier = $difficulty_multipliers[$difficulty] ?? 1.0;

    $rewards = ['xp' => 0, 'gold' => 0, 'items' => []];

    // Scale XP
    if (isset($rewards_schema['xp'])) {
      $base_xp = $rewards_schema['xp']['base'] ?? 100;
      $per_level_xp = $rewards_schema['xp']['per_level'] ?? 20;
      $rewards['xp'] = (int) (($base_xp + ($per_level_xp * $party_level)) * $multiplier);
    }

    // Scale gold
    if (isset($rewards_schema['gold'])) {
      $base_gold = $rewards_schema['gold']['base'] ?? 10;
      $per_level_gold = $rewards_schema['gold']['per_level'] ?? 5;
      $gold = (int) (($base_gold + ($per_level_gold * $party_level)) * $multiplier);

      if (!empty($rewards_schema['gold']['randomize'])) {
        $variance = (int) ($gold * 0.3); // 30% variance
        $gold = $this->numberGeneration->rollRange(
          max(1, $gold - $variance),
          $gold + $variance
        );
      }

      $rewards['gold'] = $gold;
    }

    // Items
    $rewards['items'] = isset($rewards_schema['items'])
      ? $this->buildScaledRewardItems($rewards_schema['items'], $loot_table_pins)
      : [];

    // Reputation
    if (isset($rewards_schema['reputation'])) {
      $rewards['reputation'] = $rewards_schema['reputation'];
    }

    return $rewards;
  }

  /**
   * Build concrete quest reward items from reward schema.
   *
   * @param mixed $items_schema
   *   Item reward schema segment.
   * @param array|null $loot_table_pins
   *   Exact loot sources, or NULL to use the current library.
   *
   * @return array<int, array{item_id:string,quantity:int}>
   *   Concrete reward items with canonical ids and quantities.
   */
  protected function buildScaledRewardItems(mixed $items_schema, ?array $loot_table_pins = NULL): array {
    if (is_array($items_schema) && array_is_list($items_schema)) {
      $normalized = [];
      foreach ($items_schema as $entry) {
        if (is_string($entry) && trim($entry) !== '') {
          $normalized[] = ['item_id' => trim($entry), 'quantity' => 1];
          continue;
        }
        if (!is_array($entry)) {
          throw new \RuntimeException('Quest reward items schema list entries must be strings or objects.');
        }
        $item_id = trim((string) ($entry['item_id'] ?? $entry['id'] ?? ''));
        if ($item_id === '') {
          throw new \RuntimeException('Quest reward item schema entry is missing item_id.');
        }
        $normalized[] = [
          'item_id' => $item_id,
          'quantity' => $this->resolveQuestRewardQuantity($entry['quantity'] ?? $entry['count'] ?? 1),
        ];
      }
      return $normalized;
    }

    if (!is_array($items_schema)) {
      throw new \RuntimeException('Quest reward items schema must be an object or list.');
    }

    $direct_item_id = trim((string) ($items_schema['item_id'] ?? $items_schema['id'] ?? ''));
    if ($direct_item_id !== '') {
      return [[
        'item_id' => $direct_item_id,
        'quantity' => $this->resolveQuestRewardQuantity($items_schema['quantity'] ?? $items_schema['count'] ?? 1),
      ]];
    }

    $loot_table_id = trim((string) ($items_schema['loot_table'] ?? ''));
    if ($loot_table_id === '') {
      throw new \RuntimeException('Quest reward items schema must define either item_id or loot_table.');
    }

    $roll_count = $this->resolveQuestRewardQuantity($items_schema['count'] ?? 1);
    if ($loot_table_pins === NULL) {
      $entries = $this->loadQuestRewardLootTableEntries($loot_table_id);
    }
    else {
      if (!isset($loot_table_pins[$loot_table_id]) || !is_array($loot_table_pins[$loot_table_id])) {
        throw new \UnexpectedValueException('storyline_quest_loot_source_pin_missing:' . $loot_table_id);
      }
      $entries = self::requireStorylineQuestLootTableSourcePin($loot_table_id, $loot_table_pins[$loot_table_id]);
    }
    if ($entries === []) {
      throw new \RuntimeException(sprintf('Quest reward loot table "%s" has no entries.', $loot_table_id));
    }

    $rolled_by_item = [];
    for ($i = 0; $i < $roll_count; $i++) {
      $entry = $this->selectWeightedQuestRewardLootEntry($entries);
      if (!is_array($entry)) {
        continue;
      }
      $item_id = trim((string) ($entry['item_id'] ?? ''));
      if ($item_id === '') {
        throw new \RuntimeException(sprintf(
          'Quest reward loot table "%s" contains an entry without item_id.',
          $loot_table_id
        ));
      }
      $quantity = $this->resolveQuestRewardQuantity($entry['quantity'] ?? 1);
      if (!isset($rolled_by_item[$item_id])) {
        $rolled_by_item[$item_id] = [
          'item_id' => $item_id,
          'quantity' => 0,
        ];
      }
      $rolled_by_item[$item_id]['quantity'] += $quantity;
    }

    return array_values($rolled_by_item);
  }

  /**
   * Resolve one weighted loot entry from a table entry list.
   *
   * @param array<int, array<string, mixed>> $entries
   *   Loot table entries.
   *
   * @return array<string, mixed>|null
   *   Selected entry or NULL.
   */
  protected function selectWeightedQuestRewardLootEntry(array $entries): ?array {
    if ($entries === []) {
      return NULL;
    }

    $total_weight = 0;
    foreach ($entries as $entry) {
      $total_weight += max(1, (int) ($entry['weight'] ?? 1));
    }
    if ($total_weight <= 0) {
      return $entries[0] ?? NULL;
    }

    $roll = $this->numberGeneration->rollRange(1, $total_weight);
    $cursor = 0;
    foreach ($entries as $entry) {
      $cursor += max(1, (int) ($entry['weight'] ?? 1));
      if ($roll <= $cursor) {
        return is_array($entry) ? $entry : NULL;
      }
    }

    $last = end($entries);
    return is_array($last) ? $last : NULL;
  }

  /**
   * Load quest reward loot table entries from the template content library.
   *
   * @return array<int, array<string, mixed>>
   *   Loot table entry rows.
   */
  protected function loadQuestRewardLootTableEntries(string $loot_table_id): array {
    $rows = $this->database->select('dungeoncrawler_content_loot_tables', 'l')
      ->fields('l', ['table_id', 'entries'])
      ->condition('table_id', $loot_table_id)
      ->range(0, 2)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    if ($rows === []) {
      throw new \RuntimeException(sprintf(
        'Quest reward loot table "%s" was not found in dungeoncrawler_content_loot_tables.',
        $loot_table_id
      ));
    }
    if (count($rows) !== 1 || ($rows[0]['table_id'] ?? NULL) !== $loot_table_id) {
      throw new \UnexpectedValueException('storyline_quest_loot_table_identity_invalid:' . $loot_table_id);
    }

    $entries = json_decode((string) ($rows[0]['entries'] ?? '[]'), TRUE);
    if (!is_array($entries) || !array_is_list($entries)) {
      throw new \RuntimeException(sprintf(
        'Quest reward loot table "%s" has invalid entries JSON.',
        $loot_table_id
      ));
    }

    return $entries;
  }

  /**
   * Captures the same loot-table entries used by quest reward generation.
   *
   * This is a candidate source, not a publication attestation.
   */
  public function describeStorylineQuestLootTableSource(string $loot_table_id): array {
    if ($loot_table_id === '' || trim($loot_table_id) !== $loot_table_id) {
      throw new \InvalidArgumentException('storyline_quest_loot_table_reference_invalid');
    }
    $entries = $this->loadQuestRewardLootTableEntries($loot_table_id);
    if ($entries === []) {
      throw new \UnexpectedValueException('storyline_quest_loot_table_empty:' . $loot_table_id);
    }
    foreach ($entries as $index => $entry) {
      if (!is_array($entry) || !is_string($entry['item_id'] ?? NULL)
        || $entry['item_id'] === '' || trim($entry['item_id']) !== $entry['item_id']) {
        throw new \UnexpectedValueException('storyline_quest_loot_table_entry_invalid:' . $loot_table_id . ':' . $index);
      }
    }
    $snapshot = ['schema_version' => 'storyline-quest-loot-source-v1', 'table_id' => $loot_table_id, 'entries' => $entries];
    return [
      'snapshot' => $snapshot,
      'snapshot_hash' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)),
    ];
  }

  /**
   * Validates captured loot entries without consulting the mutable table.
   */
  public static function requireStorylineQuestLootTableSourcePin(string $loot_table_id, array $pin): array {
    $snapshot = $pin['snapshot'] ?? NULL;
    $hash = $pin['snapshot_hash'] ?? NULL;
    if ($loot_table_id === '' || trim($loot_table_id) !== $loot_table_id
      || !is_array($snapshot) || !is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1
      || ($snapshot['schema_version'] ?? NULL) !== 'storyline-quest-loot-source-v1'
      || ($snapshot['table_id'] ?? NULL) !== $loot_table_id
      || !is_array($snapshot['entries'] ?? NULL) || !array_is_list($snapshot['entries']) || $snapshot['entries'] === []) {
      throw new \UnexpectedValueException('storyline_quest_loot_source_pin_invalid:' . $loot_table_id);
    }
    $actual = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    if (!hash_equals($hash, $actual)) {
      throw new \UnexpectedValueException('storyline_quest_loot_source_pin_integrity_invalid:' . $loot_table_id);
    }
    foreach ($snapshot['entries'] as $index => $entry) {
      if (!is_array($entry) || !is_string($entry['item_id'] ?? NULL)
        || $entry['item_id'] === '' || trim($entry['item_id']) !== $entry['item_id']) {
        throw new \UnexpectedValueException('storyline_quest_loot_table_entry_invalid:' . $loot_table_id . ':' . $index);
      }
    }
    return $snapshot['entries'];
  }

  /**
   * Resolve integer item quantity from scalar or range schema value.
   */
  protected function resolveQuestRewardQuantity(mixed $raw_quantity): int {
    if (is_int($raw_quantity)) {
      return max(1, $raw_quantity);
    }
    if (is_numeric($raw_quantity)) {
      return max(1, (int) $raw_quantity);
    }
    if (is_string($raw_quantity) && preg_match('/^\s*(\d+)\s*-\s*(\d+)\s*$/', $raw_quantity, $matches)) {
      $min = max(1, (int) $matches[1]);
      $max = max($min, (int) $matches[2]);
      return $this->numberGeneration->rollRange($min, $max);
    }
    return 1;
  }

  /**
   * Decode a quest field that may be JSON or an already-normalized array.
   */
  protected function decodeQuestField(mixed $value): array {
    if (is_array($value)) {
      return $value;
    }

    if (!is_string($value) || trim($value) === '') {
      return [];
    }

    $decoded = json_decode($value, TRUE);
    return is_array($decoded) ? $decoded : [];
  }

  /**
   * Decode a quest object field and force an object-shaped array.
   */
  protected function decodeQuestObjectField(mixed $value): array {
    $decoded = $this->decodeQuestField($value);
    return array_is_list($decoded) ? [] : $decoded;
  }

  /**
   * Normalize objective phases into the quest summary schema shape.
   */
  protected function normalizeQuestObjectivePhases(array $phases, bool $defer_guidance = FALSE): array {
    $normalized = [];
    foreach ($phases as $phase_index => $phase) {
      if (!is_array($phase)) {
        continue;
      }

      $objectives = [];
      foreach ((array) ($phase['objectives'] ?? []) as $objective) {
        if (!is_array($objective)) {
          continue;
        }
        $objectives[] = $this->normalizeQuestObjective($objective, $defer_guidance);
      }

      $normalized[] = [
        'phase' => max(1, (int) ($phase['phase'] ?? ($phase_index + 1))),
        'objectives' => $objectives,
      ];
    }

    return $this->applyDefaultObjectiveDependencies($normalized);
  }

  /**
   * Ensure every objective exposes explicit dependencies as a completion chain.
   */
  protected function applyDefaultObjectiveDependencies(array $phases): array {
    $previous_phase_objective_ids = [];

    foreach ($phases as $phase_index => &$phase) {
      if (!is_array($phase)) {
        continue;
      }

      $phase['objectives'] = is_array($phase['objectives'] ?? NULL) ? $phase['objectives'] : [];
      $phase_objective_ids = [];

      foreach ($phase['objectives'] as &$objective) {
        if (!is_array($objective)) {
          continue;
        }

        $objective_id = trim((string) ($objective['objective_id'] ?? ''));
        if ($objective_id === '') {
          continue;
        }
        $phase_objective_ids[] = $objective_id;

        $objective['depends_on'] = $this->resolveObjectiveDependencies(
          $objective['depends_on'] ?? [],
          $objective_id,
          $previous_phase_objective_ids
        );
        $this->applyChildObjectiveDependencies($objective);
      }
    unset($objective);

      $previous_phase_objective_ids = array_values(array_unique(array_filter($phase_objective_ids, static fn(string $id): bool => $id !== '')));
      $phases[$phase_index] = $phase;
    }
    unset($phase);

    return $phases;
  }

  /**
   * Apply explicit dependency chaining inside one objective subtree.
   */
  protected function applyChildObjectiveDependencies(array &$objective): void {
    $objective_id = trim((string) ($objective['objective_id'] ?? ''));
    $children = is_array($objective['children'] ?? NULL) ? $objective['children'] : [];
    if ($children === []) {
      return;
    }

    $previous_child_id = '';
    foreach ($children as &$child) {
      if (!is_array($child)) {
        continue;
      }
      $child_id = trim((string) ($child['objective_id'] ?? ''));
      if ($child_id === '') {
        continue;
      }

      $fallback_dependencies = [];
      if ($previous_child_id !== '') {
        $fallback_dependencies = [$previous_child_id];
      }
      elseif ($objective_id !== '') {
        $fallback_dependencies = [$objective_id];
      }
      $child['depends_on'] = $this->resolveObjectiveDependencies(
        $child['depends_on'] ?? [],
        $child_id,
        $fallback_dependencies
      );
      $this->applyChildObjectiveDependencies($child);
      $previous_child_id = $child_id;
    }
    unset($child);

    $objective['children'] = $children;
  }

  /**
   * Resolve normalized objective dependencies with optional fallback chain.
   */
  protected function resolveObjectiveDependencies(mixed $depends_on, string $self_objective_id, array $fallback_dependencies = []): array {
    $normalized = $this->normalizeObjectiveDependencies($depends_on, $self_objective_id);
    if ($normalized !== []) {
      return $normalized;
    }

    return $this->normalizeObjectiveDependencies($fallback_dependencies, $self_objective_id);
  }

  /**
   * Normalize objective dependency identifiers into a strict string list.
   */
  protected function normalizeObjectiveDependencies(mixed $depends_on, ?string $self_objective_id = NULL): array {
    $candidates = [];
    if (is_array($depends_on)) {
      $candidates = $depends_on;
    }
    elseif (is_string($depends_on) && trim($depends_on) !== '') {
      $candidates = [$depends_on];
    }

    $normalized = [];
    foreach ($candidates as $candidate) {
      $dependency_id = trim((string) $candidate);
      if ($dependency_id === '') {
        continue;
      }
      if ($self_objective_id !== NULL && $dependency_id === $self_objective_id) {
        continue;
      }
      $normalized[$dependency_id] = TRUE;
    }

    return array_keys($normalized);
  }

  /**
   * Normalize a single objective into the schema-allowed field set.
   */
  protected function normalizeQuestObjective(array $objective, bool $defer_guidance = FALSE): array {
    $normalized = [
      'objective_id' => trim((string) ($objective['objective_id'] ?? $objective['id'] ?? 'objective')),
      'type' => $this->getObjectiveTypeService()->determineObjectiveType($objective),
      'description' => trim((string) ($objective['description'] ?? $objective['objective_id'] ?? 'Objective')),
      'completed' => !empty($objective['completed']),
    ];

    $optional_integer_fields = ['current', 'target_count'];
    foreach ($optional_integer_fields as $field) {
      if (isset($objective[$field])) {
        $normalized[$field] = max(0, (int) $objective[$field]);
      }
    }

    $optional_string_fields = ['target', 'item', 'location', 'location_id', 'destination', 'destination_id', 'next_step'];
    foreach ($optional_string_fields as $field) {
      if (isset($objective[$field]) && $objective[$field] !== '') {
        $normalized[$field] = trim((string) $objective[$field]);
      }
    }

    if (array_key_exists('npc_id', $objective)) {
      $normalized['npc_id'] = $objective['npc_id'] === NULL ? NULL : (int) $objective['npc_id'];
    }

    $optional_boolean_fields = ['discovered', 'arrived', 'revealed', 'hidden'];
    foreach ($optional_boolean_fields as $field) {
      if (array_key_exists($field, $objective)) {
        $normalized[$field] = !empty($objective[$field]);
      }
    }

    $children = [];
    foreach ($this->extractNestedObjectiveDefinitions($objective) as $child_objective) {
      $children[] = $this->normalizeQuestObjective($child_objective, $defer_guidance);
    }
    if ($children !== []) {
      $normalized['children'] = $children;
    }

    $normalized['completion_criteria'] = $this->normalizeObjectiveCompletionCriteria($objective['completion_criteria'] ?? [], $normalized);
    if (($normalized['completion_criteria']['kind'] ?? '') === 'count' && !isset($normalized['target_count'])) {
      $normalized['target_count'] = max(1, (int) ($normalized['completion_criteria']['target_count'] ?? 1));
    }
    if (!$defer_guidance && trim((string) ($normalized['next_step'] ?? '')) === '') {
      $normalized['next_step'] = $this->deriveSummaryObjectiveNextStep($normalized, []);
    }
    $normalized['depends_on'] = $this->normalizeObjectiveDependencies($objective['depends_on'] ?? [], $normalized['objective_id']);

    return $normalized;
  }

  /**
   * Return nested child-objective definitions from any supported objective shape.
   */
  protected function extractNestedObjectiveDefinitions(array $objective): array {
    return $this->getObjectiveTypeService()->extractNestedObjectiveDefinitions($objective);
  }

  /**
   * Normalize objective completion criteria into a stable contract.
   */
  protected function normalizeObjectiveCompletionCriteria(mixed $criteria, array $objective): array {
    return $this->getObjectiveTypeService()->normalizeCompletionCriteria($criteria, $objective);
  }

  /**
   * Build default completion rules for one objective node.
   */
  protected function buildDefaultObjectiveCompletionCriteria(array $objective): array {
    return $this->getObjectiveTypeService()->buildDefaultCompletionCriteria($objective);
  }

  /**
   * Resolve required objective type service dependency.
   */
  protected function getObjectiveTypeService(): ObjectiveTypeService {
    if (!($this->objectiveTypeService instanceof ObjectiveTypeService)) {
      throw new \RuntimeException('ObjectiveTypeService is required for quest generation objective contract handling.');
    }

    return $this->objectiveTypeService;
  }

  /**
   * Resolve required quest destination validator dependency.
   */
  protected function getQuestDestinationValidator(): QuestDestinationValidatorService {
    if (!($this->questDestinationValidator instanceof QuestDestinationValidatorService)) {
      throw new \RuntimeException('QuestDestinationValidatorService is required for quest destination contract validation.');
    }

    return $this->questDestinationValidator;
  }

  /**
   * Build canonical destination anchors for objective destination validation.
   *
   * Allows quest destinations to resolve against canonical room library ids
   * (room_id/source_room_id/name) even when the room is not yet materialized in
   * the active campaign dungeon payload.
   *
   * @param array<int, mixed> $objective_phases
   *   Objective phases payload.
   *
   * @return array<string, bool>
   *   Canonical destination anchors keyed by exact identifier.
   */
  protected function buildCanonicalDestinationAnchorsForObjectives(array $objective_phases): array {
    $destination_refs = [];
    foreach ($this->collectObjectiveDestinationRefs($objective_phases) as $destination_ref) {
      $destination_refs[$destination_ref] = TRUE;
    }
    if ($destination_refs === []) {
      return [];
    }

    $query = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['room_id', 'source_room_id', 'name']);
    $or = $query->orConditionGroup();
    foreach (array_keys($destination_refs) as $destination_ref) {
      $or->condition('room_id', $destination_ref);
      $or->condition('source_room_id', $destination_ref);
      $or->condition('name', $destination_ref);
    }
    $rows = $query
      ->condition($or)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $anchors = [];
    foreach ((array) $rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $room_id = trim((string) ($row['room_id'] ?? ''));
      $source_room_id = trim((string) ($row['source_room_id'] ?? ''));
      $name = trim((string) ($row['name'] ?? ''));
      if ($room_id !== '') {
        $anchors[$room_id] = TRUE;
      }
      if ($source_room_id !== '') {
        $anchors[$source_room_id] = TRUE;
      }
      if ($name !== '') {
        $anchors[$name] = TRUE;
      }
    }

    return $anchors;
  }

  /**
   * Collect destination references from phased/nested objective payloads.
   *
   * @param array<int, mixed> $objective_phases
   *   Objective phases payload.
   *
   * @return array<int, string>
   *   Unique destination/location refs.
   */
  protected function collectObjectiveDestinationRefs(array $objective_phases): array {
    $refs = [];
    foreach ($objective_phases as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $objectives = is_array($entry['objectives'] ?? NULL)
        ? $entry['objectives']
        : [$entry];
      foreach ($this->collectObjectiveDestinationRefsFromNodes($objectives) as $ref) {
        $refs[$ref] = TRUE;
      }
    }
    return array_values(array_keys($refs));
  }

  /**
   * Collect destination references from nested objective nodes.
   *
   * @param array<int, mixed> $objectives
   *   Objective nodes.
   *
   * @return array<int, string>
   *   Destination refs.
   */
  protected function collectObjectiveDestinationRefsFromNodes(array $objectives): array {
    $refs = [];
    foreach ($objectives as $objective) {
      if (!is_array($objective)) {
        continue;
      }

      foreach (['destination', 'destination_id', 'location', 'location_id'] as $field) {
        $value = trim((string) ($objective[$field] ?? ''));
        if ($value !== '') {
          $refs[$value] = TRUE;
        }
      }

      $children = is_array($objective['children'] ?? NULL) ? $objective['children'] : [];
      foreach ($this->collectObjectiveDestinationRefsFromNodes($children) as $child_ref) {
        $refs[$child_ref] = TRUE;
      }
    }

    return array_values(array_keys($refs));
  }

  /**
   * Normalize a nullable string field.
   */
  protected function normalizeNullableString(mixed $value): ?string {
    if ($value === NULL) {
      return NULL;
    }

    $normalized = trim((string) $value);
    return $normalized === '' ? NULL : $normalized;
  }

  /**
   * Build the nested quest-management tree used by the quest journal tab.
   */
  public function buildQuestManagementTree(
    int $campaign_id,
    array $active_entries = [],
    array $available_entries = [],
    ?string $current_location_id = NULL
  ): array {
    if ($campaign_id <= 0) {
      return [];
    }

    $current_location_id = $this->normalizeNullableString($current_location_id);
    $storylines = $this->loadCampaignStorylineRows($campaign_id);
    $contact_items = $this->loadCampaignStorylineContactItems($campaign_id);
    $contact_items_by_storyline = [];
    foreach ($contact_items as $item) {
      $storyline_id = trim((string) ($item['storyline_id'] ?? ''));
      if ($storyline_id !== '') {
        $contact_items_by_storyline[$storyline_id] = $item;
      }
    }

    $quest_entries = [];
    foreach (array_merge($available_entries, $active_entries) as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $quest_id = trim((string) ($entry['quest_id'] ?? ''));
      if ($quest_id === '') {
        continue;
      }
      $quest_entries[$quest_id] = $entry;
    }

    $npc_tree = [];
    $attached_storylines = [];
    foreach ($storylines as $storyline_row) {
      $storyline_contract = $this->buildStorylineManagementContract(
        $storyline_row,
        $contact_items_by_storyline[(string) ($storyline_row['storyline_id'] ?? '')] ?? [],
        $quest_entries,
        $current_location_id
      );
      if ($storyline_contract === []) {
        continue;
      }

      foreach ($this->resolveStorylineNpcAnchors($storyline_contract) as $npc_anchor) {
        $npc_key = strtolower(trim((string) ($npc_anchor['npc_id'] ?? '')));
        if ($npc_key === '') {
          continue;
        }

        if (!isset($npc_tree[$npc_key])) {
          $npc_tree[$npc_key] = [
            'npc_id' => (string) ($npc_anchor['npc_id'] ?? ''),
            'npc_name' => (string) ($npc_anchor['npc_name'] ?? $npc_anchor['npc_id'] ?? 'Unknown Quest Giver'),
            'role' => (string) ($npc_anchor['role'] ?? 'quest_giver'),
            'location' => $this->normalizeManagementLocation($npc_anchor['location'] ?? []),
            'next_step' => trim((string) ($npc_anchor['next_step'] ?? 'Review available leads from this contact.')),
            'access' => $this->normalizeManagementAccess($npc_anchor['access'] ?? NULL),
            'storylines' => [],
          ];
        }

        $storyline_key = (string) ($storyline_contract['storyline_id'] ?? '');
        if ($storyline_key === '') {
          continue;
        }

        $attachment_key = $npc_key . ':' . $storyline_key;
        if (!isset($attached_storylines[$attachment_key])) {
          $npc_tree[$npc_key]['storylines'][] = $storyline_contract;
          $attached_storylines[$attachment_key] = TRUE;
        }
      }
    }

    foreach ($quest_entries as $quest_entry) {
      $storyline_id = trim((string) ($quest_entry['storyline']['storyline_id'] ?? ''));
      if ($storyline_id !== '') {
        continue;
      }

      $quest_contract = $this->buildStandaloneQuestManagementEntry($quest_entry, $current_location_id);
      $npc_anchor = $this->resolveStandaloneQuestNpcAnchor($campaign_id, $quest_entry, $quest_contract);
      $npc_key = strtolower(trim((string) ($npc_anchor['npc_id'] ?? '')));
      if ($npc_key === '') {
        $npc_key = 'unknown-quest-giver';
        $npc_anchor['npc_id'] = $npc_key;
        $npc_anchor['npc_name'] = 'Unknown Quest Giver';
      }

      if (!isset($npc_tree[$npc_key])) {
        $npc_tree[$npc_key] = [
          'npc_id' => (string) ($npc_anchor['npc_id'] ?? ''),
          'npc_name' => (string) ($npc_anchor['npc_name'] ?? 'Unknown Quest Giver'),
          'role' => (string) ($npc_anchor['role'] ?? 'quest_giver'),
          'location' => $this->normalizeManagementLocation($npc_anchor['location'] ?? []),
          'next_step' => trim((string) ($npc_anchor['next_step'] ?? 'Review this quest.')),
          'access' => $this->normalizeManagementAccess($npc_anchor['access'] ?? NULL),
          'storylines' => [],
        ];
      }

      $npc_tree[$npc_key]['storylines'][] = [
        'storyline_id' => 'standalone:' . (string) ($quest_contract['quest_id'] ?? ''),
        'template_id' => NULL,
        'name' => 'Standalone Quests',
        'synopsis' => 'Quest work not currently attached to a campaign storyline.',
        'status' => (string) ($quest_contract['status'] ?? 'lead'),
        'priority' => 0,
        'storyline_type' => 'questline',
        'metadata' => [
          'goal' => trim((string) ($quest_contract['next_step'] ?? 'Advance the quest.')),
          'generated_outline' => [],
        ],
        'chapters' => [],
        'linked_quests' => [],
        'questline' => [
          'primary_quest_id' => (string) ($quest_contract['quest_id'] ?? ''),
          'ordered_quest_ids' => [(string) ($quest_contract['quest_id'] ?? '')],
          'quest_nodes' => [],
        ],
        'asset_references' => [],
        'contacts' => [],
        'current_chapter_id' => NULL,
        'current_scene_id' => NULL,
        'location' => $quest_contract['location'],
        'next_step' => $quest_contract['next_step'],
        'access' => $quest_contract['access'],
        'quests' => [$quest_contract],
      ];
    }

    $tree = array_values(array_map(function (array $npc): array {
      $npc['storylines'] = $this->sortManagementStorylines($npc['storylines'] ?? []);
      if ($npc['storylines'] !== []) {
        $npc['location'] = $this->normalizeManagementLocation(($npc['storylines'][0]['location'] ?? $npc['location'] ?? []));
        $npc['next_step'] = trim((string) ($npc['storylines'][0]['next_step'] ?? $npc['next_step'] ?? 'Review available leads.'));
        $npc['access'] = $this->normalizeManagementAccess($npc['storylines'][0]['access'] ?? $npc['access'] ?? NULL);
      }
      return $npc;
    }, $npc_tree));

    usort($tree, function (array $a, array $b): int {
      $access_compare = $this->compareManagementAccess($a['access'] ?? NULL, $b['access'] ?? NULL);
      if ($access_compare !== 0) {
        return $access_compare;
      }
      return strcasecmp((string) ($a['npc_name'] ?? ''), (string) ($b['npc_name'] ?? ''));
    });

    return $tree;
  }

  /**
   * Load hydrated storyline rows for one campaign.
   */
  protected function loadCampaignStorylineRows(int $campaign_id): array {
    $schema = $this->database->schema();
    if (!$schema->tableExists('dc_campaign_storylines')) {
      return [];
    }

    if ($this->storylineManager !== NULL) {
      try {
        return $this->storylineManager->listCampaignStorylines($campaign_id, FALSE);
      }
      catch (\Throwable $exception) {
        $this->logger->warning('Failed to hydrate storyline rows for campaign @campaign_id before quest-summary management build: @message', [
          '@campaign_id' => $campaign_id,
          '@message' => $exception->getMessage(),
        ]);
      }
    }

    return $this->database->select('dc_campaign_storylines', 's')
      ->fields('s')
      ->condition('campaign_id', $campaign_id)
      ->orderBy('is_primary', 'DESC')
      ->orderBy('priority', 'DESC')
      ->orderBy('created_at', 'ASC')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
  }

  /**
   * Load cached storyline-contact summaries from campaign state.
   */
  protected function loadCampaignStorylineContactItems(int $campaign_id): array {
    $schema = $this->database->schema();
    if (!$schema->tableExists('dc_campaigns')) {
      return [];
    }

    $row = $this->database->select('dc_campaigns', 'c')
      ->fields('c', ['campaign_data'])
      ->condition('id', $campaign_id)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!$row) {
      return [];
    }

    $campaign_data = json_decode((string) ($row['campaign_data'] ?? '{}'), TRUE);
    $state = is_array($campaign_data['state'] ?? NULL) ? $campaign_data['state'] : [];
    $contacts = $state['storyline_contacts']['items'] ?? [];
    return is_array($contacts) ? array_values(array_filter($contacts, 'is_array')) : [];
  }

  /**
   * Build the full storyline contract plus nested quest-management metadata.
   */
  protected function buildStorylineManagementContract(
    array $storyline_row,
    array $contact_summary,
    array $quest_entries,
    ?string $current_location_id
  ): array {
    $storyline_id = trim((string) ($storyline_row['storyline_id'] ?? ''));
    if ($storyline_id === '') {
      return [];
    }

    $storyline_data = $this->decodeQuestObjectField($storyline_row['storyline_data'] ?? []);
    $storyline_data = $this->mergeManagementStorylineWithCanonicalTemplate(
      $storyline_data,
      trim((string) ($storyline_row['template_id'] ?? ($storyline_data['template_id'] ?? '')))
    );
    $storyline_data = $this->normalizeManagementStorylineEntryPoint($storyline_data);
    $this->assertValidManagementStorylineData($storyline_row, $storyline_data);
    $scene_index = $this->buildStorylineSceneIndex($storyline_data);
    $lead_location = $this->resolveStorylineLeadLocation($storyline_row, $storyline_data, $contact_summary, $scene_index);
    $quests = $this->buildStorylineQuestManagementEntries(
      $storyline_row,
      $storyline_data,
      $quest_entries,
      $lead_location,
      $scene_index,
      $current_location_id
    );
    if ($quests === []) {
      return [];
    }
    $questline = is_array($storyline_data['questline'] ?? NULL) ? $storyline_data['questline'] : [];
    $contacts = array_values(array_filter(is_array($storyline_data['contacts'] ?? NULL) ? $storyline_data['contacts'] : [], 'is_array'));
    $metadata = is_array($storyline_data['metadata'] ?? NULL) ? $storyline_data['metadata'] : [];

    $next_step = $this->deriveStorylineNextStep($storyline_data, $quests, $contact_summary);
    $storyline_access = $this->normalizeManagementAccess($quests[0]['access'] ?? [
      'is_clear' => !empty($lead_location['label']),
      'is_accessible' => !empty($lead_location['id']) || !empty($lead_location['label']),
      'sort_bucket' => !empty($lead_location['id']) || !empty($lead_location['label']) ? 'ready' : 'unclear',
    ]);

    return [
      'storyline_id' => $storyline_id,
      'template_id' => $this->normalizeNullableString($storyline_row['template_id'] ?? ($storyline_data['template_id'] ?? NULL)),
      'name' => trim((string) ($storyline_row['name'] ?? $storyline_data['name'] ?? $storyline_id)),
      'synopsis' => trim((string) ($storyline_data['synopsis'] ?? $metadata['synopsis'] ?? '')),
      'status' => trim((string) ($storyline_row['status'] ?? 'available')) ?: 'available',
      'priority' => (int) ($storyline_row['priority'] ?? 0),
      'storyline_type' => trim((string) ($storyline_data['storyline_type'] ?? 'questline')) ?: 'questline',
      'metadata' => $metadata,
      'chapters' => array_values(array_filter(is_array($storyline_data['chapters'] ?? NULL) ? $storyline_data['chapters'] : [], 'is_array')),
      'linked_quests' => is_array($storyline_data['linked_quests'] ?? NULL) ? $storyline_data['linked_quests'] : [],
      'questline' => $questline,
      'asset_references' => array_values(array_filter(is_array($storyline_data['asset_references'] ?? NULL) ? $storyline_data['asset_references'] : [], 'is_array')),
      'contacts' => $contacts,
      'current_chapter_id' => $this->normalizeNullableString($storyline_row['current_chapter_id'] ?? ($storyline_data['current_chapter_id'] ?? NULL)),
      'current_scene_id' => $this->normalizeNullableString($storyline_row['current_scene_id'] ?? ($storyline_data['current_scene_id'] ?? NULL)),
      'location' => $lead_location,
      'next_step' => $next_step,
      'access' => $storyline_access,
      'broker' => is_array($contact_summary['broker'] ?? NULL) ? $contact_summary['broker'] : NULL,
      'quest_giver' => is_array($contact_summary['quest_giver'] ?? NULL) ? $contact_summary['quest_giver'] : NULL,
      'lead_location' => is_array($contact_summary['lead_location'] ?? NULL) ? $contact_summary['lead_location'] : $lead_location,
      'quests' => $this->sortManagementQuests($quests),
    ];
  }

  /**
   * Fail closed when verification views encounter an invalid stored storyline.
   */
  protected function assertValidManagementStorylineData(array $storyline_row, array $storyline_data): void {
    if ($this->storylineManager === NULL) {
      return;
    }

    $validation = $this->storylineManager->validateRuntimeStorylineContract($storyline_data);
    if (!($validation['valid'] ?? FALSE)) {
      $storyline_id = trim((string) ($storyline_row['storyline_id'] ?? ''));
      $label = $storyline_id !== '' ? "storyline {$storyline_id}" : 'storyline runtime payload';
      throw new \InvalidArgumentException('Storyline management contract failed validation for ' . $label . ': ' . implode('; ', $validation['errors'] ?? []), 400);
    }
  }

  /**
   * Backfill required entry-point contract fields for legacy storyline rows.
   */
  protected function normalizeManagementStorylineEntryPoint(array $storyline_data): array {
    $metadata = is_array($storyline_data['metadata'] ?? NULL) ? $storyline_data['metadata'] : [];
    $outline = is_array($metadata['generated_outline'] ?? NULL) ? $metadata['generated_outline'] : [];
    $entry_point = is_array($outline['entry_point'] ?? NULL) ? $outline['entry_point'] : [];

    $chapters = array_values(array_filter(is_array($storyline_data['chapters'] ?? NULL) ? $storyline_data['chapters'] : [], 'is_array'));
    $first_chapter = is_array($chapters[0] ?? NULL) ? $chapters[0] : [];
    $first_scene = is_array(($first_chapter['scenes'][0] ?? NULL)) ? $first_chapter['scenes'][0] : [];
    $chapter_id = trim((string) ($entry_point['primary_chapter_id'] ?? $first_chapter['chapter_id'] ?? ''));
    $scene_id = trim((string) ($entry_point['primary_scene_id'] ?? $first_scene['scene_id'] ?? ''));

    $contacts = array_values(array_filter(is_array($storyline_data['contacts'] ?? NULL) ? $storyline_data['contacts'] : [], 'is_array'));
    $quest_giver_contact = [];
    foreach ($contacts as $contact) {
      if (strtolower(trim((string) ($contact['role'] ?? ''))) === 'quest_giver') {
        $quest_giver_contact = $contact;
        break;
      }
    }
    if ($quest_giver_contact === [] && is_array($contacts[0] ?? NULL)) {
      $quest_giver_contact = $contacts[0];
    }

    $broker_contact = [];
    foreach ($contacts as $contact) {
      if (strtolower(trim((string) ($contact['role'] ?? ''))) === 'broker') {
        $broker_contact = $contact;
        break;
      }
    }

    $asset_references = array_values(array_filter(is_array($storyline_data['asset_references'] ?? NULL) ? $storyline_data['asset_references'] : [], 'is_array'));
    $primary_location_id = trim((string) ($entry_point['primary_location_id'] ?? $storyline_data['primary_location_id'] ?? ''));
    if ($primary_location_id === '') {
      foreach ($asset_references as $reference) {
        $asset_type = trim((string) ($reference['asset_type'] ?? ''));
        $asset_id = trim((string) ($reference['asset_id'] ?? ''));
        if ($asset_id === '' || !in_array($asset_type, ['room', 'location'], TRUE)) {
          continue;
        }
        $matches_chapter = $chapter_id === '' || trim((string) ($reference['chapter_id'] ?? '')) === $chapter_id;
        $matches_scene = $scene_id === '' || trim((string) ($reference['scene_id'] ?? '')) === $scene_id;
        if ($matches_chapter && $matches_scene) {
          $primary_location_id = $asset_id;
          break;
        }
      }
    }

    $primary_dungeon_id = trim((string) ($entry_point['primary_dungeon_id'] ?? ($outline['entry_dungeon']['dungeon_id'] ?? '')));
    if ($primary_dungeon_id === '') {
      foreach ($asset_references as $reference) {
        $asset_type = trim((string) ($reference['asset_type'] ?? ''));
        $asset_id = trim((string) ($reference['asset_id'] ?? ''));
        if ($asset_type !== 'dungeon' || $asset_id === '') {
          continue;
        }
        $matches_chapter = $chapter_id === '' || trim((string) ($reference['chapter_id'] ?? '')) === $chapter_id;
        $matches_scene = $scene_id === '' || trim((string) ($reference['scene_id'] ?? '')) === $scene_id || trim((string) ($reference['scene_id'] ?? '')) === '';
        if ($matches_chapter && $matches_scene) {
          $primary_dungeon_id = $asset_id;
          break;
        }
      }
    }
    if ($primary_dungeon_id === '') {
      $primary_dungeon_id = $chapter_id;
    }

    $primary_quest_giver_id = trim((string) ($entry_point['primary_quest_giver_id'] ?? $quest_giver_contact['entity_id'] ?? ''));
    $primary_quest_giver_name = trim((string) ($entry_point['primary_quest_giver_name'] ?? $quest_giver_contact['display_name'] ?? ''));
    $broker_id = trim((string) ($entry_point['broker_id'] ?? $broker_contact['entity_id'] ?? ''));
    $broker_name = trim((string) ($entry_point['broker_name'] ?? $broker_contact['display_name'] ?? ''));
    if ($primary_quest_giver_id !== '' && $broker_id === $primary_quest_giver_id) {
      $broker_id = '';
      $broker_name = '';
    }
    $introduction_path = strtolower(trim((string) ($entry_point['introduction_path'] ?? ($broker_id !== '' ? 'brokered' : 'direct'))));
    if (!in_array($introduction_path, ['direct', 'brokered'], TRUE)) {
      $introduction_path = $broker_id !== '' ? 'brokered' : 'direct';
    }
    $detail_summary = trim((string) ($entry_point['detail_summary'] ?? ($primary_quest_giver_name !== '' ? $primary_quest_giver_name . ' briefs the party on the storyline details.' : 'The primary quest giver briefs the party on the storyline details.')));

    $outline['entry_point'] = [
      'primary_quest_giver_id' => $primary_quest_giver_id,
      'primary_quest_giver_name' => $primary_quest_giver_name,
      'primary_dungeon_id' => $primary_dungeon_id,
      'primary_chapter_id' => $chapter_id,
      'primary_scene_id' => $scene_id,
      'primary_location_id' => $primary_location_id,
      'broker_id' => $broker_id,
      'broker_name' => $broker_name,
      'introduction_path' => $introduction_path,
      'detail_summary' => $detail_summary,
    ];

    $metadata['generated_outline'] = $outline;
    $storyline_data['metadata'] = $metadata;
    return $storyline_data;
  }

  /**
   * Merge legacy runtime storyline rows with canonical template anchors.
   */
  protected function mergeManagementStorylineWithCanonicalTemplate(array $storyline_data, string $template_id): array {
    $template_id = trim($template_id);
    if ($template_id === '') {
      return $storyline_data;
    }

    $canonical = $this->loadCanonicalStorylineTemplateDefinition($template_id);
    if (!is_array($canonical) || $canonical === []) {
      return $storyline_data;
    }

    $runtime_assets = array_values(array_filter(is_array($storyline_data['asset_references'] ?? NULL) ? $storyline_data['asset_references'] : [], 'is_array'));
    $canonical_assets = array_values(array_filter(is_array($canonical['asset_references'] ?? NULL) ? $canonical['asset_references'] : [], 'is_array'));
    $runtime_asset_index = [];
    foreach ($runtime_assets as $index => $asset) {
      $asset_id = trim((string) ($asset['asset_id'] ?? ''));
      $asset_type = trim((string) ($asset['asset_type'] ?? ''));
      if ($asset_id !== '') {
        $asset_key = strtolower($asset_type . '|' . $asset_id);
        if (!isset($runtime_asset_index[$asset_key])) {
          $runtime_asset_index[$asset_key] = $index;
        }
      }
    }
    foreach ($canonical_assets as $asset) {
      $asset_id = trim((string) ($asset['asset_id'] ?? ''));
      $asset_type = trim((string) ($asset['asset_type'] ?? ''));
      if ($asset_id === '') {
        continue;
      }
      $asset_key = strtolower($asset_type . '|' . $asset_id);
      if (!isset($runtime_asset_index[$asset_key])) {
        $runtime_assets[] = $asset;
        $runtime_asset_index[$asset_key] = count($runtime_assets) - 1;
        continue;
      }

      $runtime_index = (int) $runtime_asset_index[$asset_key];
      $current = $runtime_assets[$runtime_index] ?? [];
      if (trim((string) ($current['chapter_id'] ?? '')) === '' && trim((string) ($asset['chapter_id'] ?? '')) !== '') {
        $current['chapter_id'] = (string) $asset['chapter_id'];
      }
      if (trim((string) ($current['scene_id'] ?? '')) === '' && trim((string) ($asset['scene_id'] ?? '')) !== '') {
        $current['scene_id'] = (string) $asset['scene_id'];
      }
      if (trim((string) ($current['asset_role'] ?? '')) === '' && trim((string) ($asset['asset_role'] ?? '')) !== '') {
        $current['asset_role'] = (string) $asset['asset_role'];
      }
      $runtime_assets[$runtime_index] = $current;
    }
    $storyline_data['asset_references'] = $runtime_assets;

    $runtime_contacts = array_values(array_filter(is_array($storyline_data['contacts'] ?? NULL) ? $storyline_data['contacts'] : [], 'is_array'));
    $canonical_contacts = array_values(array_filter(is_array($canonical['contacts'] ?? NULL) ? $canonical['contacts'] : [], 'is_array'));
    $contact_keys = [];
    foreach ($runtime_contacts as $contact) {
      $contact_key = strtolower(trim((string) (($contact['entity_id'] ?? '') . '|' . ($contact['role'] ?? ''))));
      if ($contact_key !== '') {
        $contact_keys[$contact_key] = TRUE;
      }
    }
    foreach ($canonical_contacts as $contact) {
      $contact_key = strtolower(trim((string) (($contact['entity_id'] ?? '') . '|' . ($contact['role'] ?? ''))));
      if ($contact_key === '' || isset($contact_keys[$contact_key])) {
        continue;
      }
      $runtime_contacts[] = $contact;
      $contact_keys[$contact_key] = TRUE;
    }
    $storyline_data['contacts'] = $runtime_contacts;

    return $storyline_data;
  }

  /**
   * Load canonical storyline template_data payload from template JSON files.
   */
  protected function loadCanonicalStorylineTemplateDefinition(string $template_id): ?array {
    $template_id = trim($template_id);
    if ($template_id === '') {
      return NULL;
    }

    if ($this->canonicalStorylineTemplateCache === NULL) {
      $this->canonicalStorylineTemplateCache = [];
      $templates_dir = dirname(__DIR__, 2) . '/config/examples/templates/dungeoncrawler_content_storylines';
      foreach (glob($templates_dir . '/*.json') ?: [] as $path) {
        $raw = file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
          continue;
        }
        $decoded = json_decode($raw, TRUE);
        if (!is_array($decoded) || !is_array($decoded['rows'] ?? NULL)) {
          continue;
        }
        foreach ($decoded['rows'] as $row) {
          if (!is_array($row)) {
            continue;
          }
          $row_template_id = trim((string) ($row['template_id'] ?? ''));
          $template_data = is_array($row['template_data'] ?? NULL) ? $row['template_data'] : [];
          if ($row_template_id !== '' && $template_data !== []) {
            $this->canonicalStorylineTemplateCache[$row_template_id] = $template_data;
          }
        }
      }
    }

    $template = $this->canonicalStorylineTemplateCache[$template_id] ?? NULL;
    return is_array($template) ? $template : NULL;
  }

  /**
   * Build nested quest entries for one storyline.
   */
  protected function buildStorylineQuestManagementEntries(
    array $storyline_row,
    array $storyline_data,
    array $quest_entries,
    array $lead_location,
    array $scene_index,
    ?string $current_location_id
  ): array {
    $quests = [];
    $seen_materialized_quest_ids = [];
    $quest_nodes = array_values(is_array($storyline_data['questline']['quest_nodes'] ?? NULL) ? $storyline_data['questline']['quest_nodes'] : []);
    $ordered_quest_ids = array_values(is_array($storyline_data['questline']['ordered_quest_ids'] ?? NULL) ? $storyline_data['questline']['ordered_quest_ids'] : []);
    $linked_quests = is_array($storyline_data['linked_quests'] ?? NULL) ? $storyline_data['linked_quests'] : [];

    $matching_entries = [];
    foreach ($quest_entries as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      if ((string) ($entry['storyline']['storyline_id'] ?? '') !== (string) ($storyline_row['storyline_id'] ?? '')) {
        continue;
      }
      $node_key = (string) ($entry['source_template_id'] ?? $entry['quest_key'] ?? $entry['quest_id'] ?? '');
      if ($node_key !== '') {
        $matching_entries[$node_key] = $entry;
      }
      $matching_entries[(string) ($entry['quest_id'] ?? '')] = $entry;
    }

    $status_by_node = [];
    foreach ($ordered_quest_ids as $ordered_quest_id) {
      $entry = $matching_entries[$ordered_quest_id] ?? NULL;
      $status_by_node[$ordered_quest_id] = strtolower(trim((string) ($entry['status'] ?? ($linked_quests[$ordered_quest_id]['status'] ?? 'lead'))));
    }

    foreach ($ordered_quest_ids as $ordered_quest_id) {
      $quest_node = $this->findQuestNodeById($quest_nodes, $ordered_quest_id);
      $linked_quest = is_array($linked_quests[$ordered_quest_id] ?? NULL) ? $linked_quests[$ordered_quest_id] : [];
      $materialized_entry = $matching_entries[$ordered_quest_id] ?? NULL;
      $blocked = $this->isQuestNodeBlocked($quest_node, $status_by_node, $storyline_data, $quest_nodes);
      $is_discovered = $this->isStorylineQuestDiscovered($storyline_row, $storyline_data, $quest_node, $linked_quest, $materialized_entry);
      if (!$is_discovered && !$materialized_entry) {
        continue;
      }
      $quest_contract = $materialized_entry
        ? $this->buildMaterializedQuestManagementEntry($materialized_entry, $quest_node, $linked_quest, $scene_index, $lead_location, $blocked, $current_location_id, is_array($storyline_data['contacts'] ?? NULL) ? $storyline_data['contacts'] : [])
        : $this->buildStorylineQuestPlaceholderEntry($ordered_quest_id, $quest_node, $linked_quest, $scene_index, $lead_location, $blocked, $current_location_id, is_array($storyline_data['contacts'] ?? NULL) ? $storyline_data['contacts'] : []);
      if ($quest_contract === []) {
        continue;
      }
      $quests[] = $quest_contract;
      if ($materialized_entry) {
        $seen_materialized_quest_ids[(string) ($quest_contract['quest_id'] ?? '')] = TRUE;
      }
    }

    foreach ($matching_entries as $node_key => $materialized_entry) {
      if (!is_array($materialized_entry) || in_array($node_key, $ordered_quest_ids, TRUE)) {
        continue;
      }
      $quest_id = trim((string) ($materialized_entry['quest_id'] ?? ''));
      if ($quest_id !== '' && isset($seen_materialized_quest_ids[$quest_id])) {
        continue;
      }
      $quest_contract = $this->buildMaterializedQuestManagementEntry(
        $materialized_entry,
        [],
        [],
        $scene_index,
        $lead_location,
        FALSE,
        $current_location_id,
        is_array($storyline_data['contacts'] ?? NULL) ? $storyline_data['contacts'] : []
      );
      if ($quest_contract === []) {
        continue;
      }
      $quests[] = $quest_contract;
      if ($quest_id !== '') {
        $seen_materialized_quest_ids[$quest_id] = TRUE;
      }
    }

    return $quests;
  }

  /**
   * Build one quest entry from a materialized quest row.
   */
  protected function buildMaterializedQuestManagementEntry(
    array $quest_entry,
    array $quest_node,
    array $linked_quest,
    array $scene_index,
    array $lead_location,
    bool $blocked,
    ?string $current_location_id,
    array $storyline_contacts = []
  ): array {
    $quest = $this->buildQuestSummaryEntry($quest_entry);
    $scene_id = $this->normalizeNullableString($quest['storyline']['scene_id'] ?? ($linked_quest['scene_id'] ?? NULL));
    $chapter_id = $this->normalizeNullableString($quest['storyline']['chapter_id'] ?? ($linked_quest['chapter_id'] ?? NULL));
    $location = $this->resolveQuestManagementLocation($quest, $scene_index, $lead_location, $scene_id, $chapter_id);
    $status = strtolower(trim((string) ($quest['status'] ?? 'lead')));
    $access = $this->buildManagementAccessDescriptor($location, !$blocked, $current_location_id, $status);
    $objectives = $this->buildQuestManagementObjectives($quest, $location, $blocked, $current_location_id, $storyline_contacts);
    if ($objectives === [] && !$this->shouldRetainQuestWithoutVisibleObjectives($quest, $quest_node, $linked_quest)) {
      return [];
    }
    if ($objectives !== []) {
      $access = $this->normalizeManagementAccess($objectives[0]['access'] ?? $access);
    }

    $quest['location'] = $location;
    $quest['next_step'] = $this->deriveQuestNextStep($quest, $objectives, $scene_index, $scene_id, $chapter_id, $lead_location, $blocked);
    $quest['access'] = $access;
    $quest['objectives'] = $this->sortManagementObjectives($objectives);
    $quest['branch_choices'] = array_values(array_filter((array) ($quest_node['choices'] ?? []), 'is_array'));
    return $quest;
  }

  /**
   * Build one placeholder quest entry from storyline questline metadata.
   */
  protected function buildStorylineQuestPlaceholderEntry(
    string $quest_node_id,
    array $quest_node,
    array $linked_quest,
    array $scene_index,
    array $lead_location,
    bool $blocked,
    ?string $current_location_id,
    array $storyline_contacts = []
  ): array {
    $scene_id = $this->normalizeNullableString($quest_node['scene_id'] ?? ($linked_quest['scene_id'] ?? NULL));
    $chapter_id = $this->normalizeNullableString($quest_node['chapter_id'] ?? ($linked_quest['chapter_id'] ?? NULL));
    $location = $this->resolveSceneOrLeadLocation($scene_index, $scene_id, $chapter_id, $lead_location);
    $access = $this->buildManagementAccessDescriptor($location, !$blocked, $current_location_id, 'lead');
    $scene_meta = $this->resolveSceneMeta($scene_index, $scene_id, $chapter_id);
    $objective = [
      'objective_id' => $quest_node_id . '--followup',
      'phase' => 1,
      'type' => 'explore',
      'description' => trim((string) ($scene_meta['summary'] ?? 'Follow the lead for this quest.')),
      'completed' => FALSE,
      'revealed' => TRUE,
      'item' => NULL,
      'target' => trim((string) ($scene_meta['name'] ?? $quest_node_id)),
      'completion_criteria' => [
        'kind' => 'flag',
        'metric' => 'discovered',
        'required_value' => TRUE,
        'description' => 'Discover the required location.',
      ],
      'depends_on' => [],
      'location' => $location,
      'next_step' => trim((string) ($scene_meta['summary'] ?? 'Travel to the next known location.')),
      'access' => $access,
    ];

    return [
      'quest_id' => $quest_node_id,
      'quest_key' => $quest_node_id,
      'source_template_id' => $quest_node_id,
      'title' => trim((string) ($scene_meta['name'] ?? $quest_node_id)),
      'quest_name' => trim((string) ($scene_meta['name'] ?? $quest_node_id)),
      'status' => trim((string) ($quest_node['status'] ?? ($blocked ? 'blocked' : 'lead'))) ?: ($blocked ? 'blocked' : 'lead'),
      'current_phase' => 1,
      'generated_objectives' => [],
      'objective_states' => [],
      'generated_rewards' => [],
      'quest_data' => [],
      'location_id' => $location['id'],
      'storyline' => [
        'storyline_id' => NULL,
        'chapter_id' => $chapter_id,
        'scene_id' => $scene_id,
      ],
      'location' => $location,
      'next_step' => trim((string) ($objective['next_step'] ?? 'Follow the lead.')),
      'access' => $access,
      'objectives' => [$objective],
      'branch_choices' => array_values(array_filter((array) ($quest_node['choices'] ?? []), 'is_array')),
    ];
  }

  /**
   * Build one standalone quest entry for quests outside storyline tracking.
   */
  protected function buildStandaloneQuestManagementEntry(array $quest_entry, ?string $current_location_id): array {
    $quest = $this->buildQuestSummaryEntry($quest_entry);
    $location = $this->normalizeManagementLocation([
      'id' => $this->normalizeNullableString($quest['location_id'] ?? NULL),
      'label' => $this->humanizeIdentifier($quest['location_id'] ?? 'campaign'),
    ]);
    $access = $this->buildManagementAccessDescriptor($location, TRUE, $current_location_id, (string) ($quest['status'] ?? 'lead'));
    $objectives = $this->buildQuestManagementObjectives($quest, $location, FALSE, $current_location_id, []);

    $quest['location'] = $location;
    $quest['next_step'] = $this->deriveQuestNextStep($quest, $objectives, [], NULL, NULL, $location, FALSE);
    $quest['access'] = $this->normalizeManagementAccess($objectives[0]['access'] ?? $access);
    $quest['objectives'] = $this->sortManagementObjectives($objectives);
    return $quest;
  }

  /**
   * Build objective rows for the quest-management tree.
   */
  protected function buildQuestManagementObjectives(
    array $quest,
    array $fallback_location,
    bool $blocked,
    ?string $current_location_id,
    array $storyline_contacts = []
  ): array {
    $phases = $quest['objective_states'] !== [] ? $quest['objective_states'] : $quest['generated_objectives'];
    $objectives = [];
    foreach ($phases as $phase) {
      $phase_number = max(1, (int) ($phase['phase'] ?? 1));
      foreach ((array) ($phase['objectives'] ?? []) as $objective) {
        if (!is_array($objective)) {
          continue;
        }
        $node = $this->buildQuestManagementObjectiveNode(
          $objective,
          $phase_number,
          $fallback_location,
          $blocked,
          $current_location_id,
          $quest,
          $storyline_contacts
        );
        if ($node !== []) {
          $objectives[] = $node;
        }
      }
    }
    return $objectives;
  }

  /**
   * Build one nested objective-management entry.
   */
  protected function buildQuestManagementObjectiveNode(
    array $objective,
    int $phase_number,
    array $fallback_location,
    bool $blocked,
    ?string $current_location_id,
    array $quest,
    array $storyline_contacts = []
  ): array {
    $completed = !empty($objective['completed']);
    $revealed = $this->isObjectiveVisibleInJournal($objective, $phase_number, $quest);
    $location = $this->resolveQuestManagementObjectiveLocation($objective, $fallback_location, $storyline_contacts);
    $description = trim((string) ($objective['description'] ?? $objective['objective_id'] ?? 'Objective'));
    $access = $this->buildManagementAccessDescriptor(
      $location,
      !$blocked && ($phase_number <= max(1, (int) ($quest['current_phase'] ?? 1))),
      $current_location_id,
      $completed ? 'completed' : (string) ($quest['status'] ?? 'active')
    );

    $children = [];
    foreach ($this->extractNestedObjectiveDefinitions($objective) as $child_objective) {
      $child_node = $this->buildQuestManagementObjectiveNode(
        $child_objective,
        $phase_number,
        $location,
        $blocked,
        $current_location_id,
        $quest,
        $storyline_contacts
      );
      if ($child_node !== []) {
        $children[] = $child_node;
      }
    }
    $children = $this->sortManagementObjectives($children);
    if (!$revealed && !$completed && $children === []) {
      return [];
    }
    if ($children !== []) {
      $access = $this->normalizeManagementAccess($children[0]['access'] ?? $access);
    }

    $resolved_target = $this->resolveQuestManagementObjectiveTarget($objective, $quest, $storyline_contacts);
    $objective_for_next_step = $objective;
    if ($resolved_target !== NULL) {
      $objective_for_next_step['target'] = $resolved_target;
    }

    $objective_id = trim((string) ($objective['objective_id'] ?? 'objective'));
    $entry = [
      'objective_id' => $objective_id,
      'phase' => $phase_number,
      'type' => trim((string) ($objective['type'] ?? 'objective')) ?: 'objective',
      'description' => $description,
      'completed' => $completed,
      'revealed' => $revealed || $completed || $children !== [],
      'current' => isset($objective['current']) ? (int) $objective['current'] : NULL,
      'target_count' => isset($objective['target_count']) ? (int) $objective['target_count'] : NULL,
      'item' => $this->normalizeNullableString($objective['item'] ?? NULL),
      'target' => $resolved_target ?? $this->normalizeNullableString($objective['target'] ?? NULL),
      'location' => $location,
      'completion_criteria' => $this->normalizeObjectiveCompletionCriteria($objective['completion_criteria'] ?? [], $objective),
      'next_step' => $this->deriveObjectiveNextStep($objective_for_next_step, $location, $completed, $children),
      'depends_on' => $this->normalizeObjectiveDependencies($objective['depends_on'] ?? [], $objective_id),
      'access' => $access,
    ];

    if ($children !== []) {
      $entry['children'] = $children;
    }

    return $entry;
  }

  /**
   * Resolve one objective location without assuming every step happens at the giver.
   */
  protected function resolveQuestManagementObjectiveLocation(array $objective, array $fallback_location, array $storyline_contacts = []): array {
    $type = strtolower(trim((string) ($objective['type'] ?? '')));
    $explicit_location_id = $this->normalizeNullableString($objective['location_id'] ?? $objective['destination_id'] ?? NULL);
    $explicit_location_label = $this->normalizeNullableString($objective['location'] ?? $objective['destination'] ?? NULL);

    if ($explicit_location_id !== NULL || $explicit_location_label !== NULL) {
      return $this->normalizeManagementLocation([
        'id' => $explicit_location_id ?? $explicit_location_label,
        'label' => $explicit_location_label,
      ]);
    }

    if (in_array($type, ['interact', 'escort'], TRUE)) {
      $contact_location = $this->resolveQuestManagementContactLocation($objective, $storyline_contacts, $fallback_location);
      if ($contact_location !== []) {
        return $contact_location;
      }

      if ($this->resolveStorylineContactForObjective($objective, $storyline_contacts) !== NULL) {
        return $this->normalizeManagementLocation([
          'id' => NULL,
          'label' => NULL,
        ]);
      }

      return $this->normalizeManagementLocation($fallback_location);
    }

    return $this->normalizeManagementLocation([
      'id' => NULL,
      'label' => NULL,
    ]);
  }

  /**
   * Resolve an anchored contact location for one interact-style objective.
   */
  protected function resolveQuestManagementContactLocation(array $objective, array $storyline_contacts, array $fallback_location): array {
    $contact = $this->resolveStorylineContactForObjective($objective, $storyline_contacts);
    if ($contact === NULL) {
      return [];
    }

    $relationship_state = is_array($contact['relationship_state'] ?? NULL) ? $contact['relationship_state'] : [];
    $location_id = $this->normalizeNullableString(
      $relationship_state['scene_id'] ?? $relationship_state['points_to_room_id'] ?? $relationship_state['chapter_id'] ?? $relationship_state['points_to_dungeon_id'] ?? NULL
    );
    $location_label = $this->normalizeNullableString(
      $relationship_state['scene_name'] ?? $relationship_state['room_name'] ?? $relationship_state['chapter_name'] ?? $relationship_state['dungeon_name'] ?? NULL
    );

    if ($location_id === NULL && $location_label === NULL) {
      return [];
    }

    if ($location_label === NULL && $location_id !== NULL) {
      $fallback_id = $this->normalizeNullableString($fallback_location['id'] ?? NULL);
      $fallback_label = $this->normalizeNullableString($fallback_location['label'] ?? NULL);
      $location_label = $fallback_id !== NULL && $fallback_id === $location_id
        ? $fallback_label
        : $this->humanizeIdentifier($location_id);
    }

    return $this->normalizeManagementLocation([
      'id' => $location_id,
      'label' => $location_label,
    ]);
  }

  /**
   * Resolve one storyline contact targeted by an objective.
   */
  protected function resolveStorylineContactForObjective(array $objective, array $storyline_contacts): ?array {
    $target = $this->normalizeNullableString($objective['target'] ?? NULL);
    if ($target === NULL) {
      return NULL;
    }

    foreach (array_values(array_filter($storyline_contacts, 'is_array')) as $contact) {
      $runtime_entity_id = $this->normalizeNullableString($contact['runtime_entity_id'] ?? NULL);
      $display_name = $this->normalizeNullableString($contact['display_name'] ?? NULL);
      if ($runtime_entity_id !== NULL && $runtime_entity_id === $target) {
        return $contact;
      }
      if ($display_name !== NULL && strcasecmp($display_name, $target) === 0) {
        return $contact;
      }
    }

    return NULL;
  }

  /**
   * Determine whether a storyline quest node is currently discovered.
   */
  protected function isStorylineQuestDiscovered(
    array $storyline_row,
    array $storyline_data,
    array $quest_node,
    array $linked_quest,
    ?array $materialized_entry
  ): bool {
    $statuses = [
      strtolower(trim((string) ($quest_node['status'] ?? ''))),
      strtolower(trim((string) ($linked_quest['status'] ?? ''))),
      strtolower(trim((string) ($materialized_entry['status'] ?? ''))),
    ];
    foreach ($statuses as $status) {
      if (in_array($status, ['active', 'completed', 'failed', 'abandoned', 'archived'], TRUE)) {
        return TRUE;
      }
    }

    $scene_id = $this->normalizeNullableString($quest_node['scene_id'] ?? ($linked_quest['scene_id'] ?? NULL));
    $chapter_id = $this->normalizeNullableString($quest_node['chapter_id'] ?? ($linked_quest['chapter_id'] ?? NULL));
    $current_scene_id = $this->normalizeNullableString($storyline_row['current_scene_id'] ?? ($storyline_data['current_scene_id'] ?? NULL));
    $current_chapter_id = $this->normalizeNullableString($storyline_row['current_chapter_id'] ?? ($storyline_data['current_chapter_id'] ?? NULL));
    $unlocked_scene_ids = array_values(array_filter(array_map('strval', is_array($storyline_data['unlocked_scene_ids'] ?? NULL) ? $storyline_data['unlocked_scene_ids'] : [])));
    $unlocked_chapter_ids = array_values(array_filter(array_map('strval', is_array($storyline_data['unlocked_chapter_ids'] ?? NULL) ? $storyline_data['unlocked_chapter_ids'] : [])));

    if ($scene_id !== NULL) {
      return $scene_id === $current_scene_id || in_array($scene_id, $unlocked_scene_ids, TRUE);
    }
    if ($chapter_id !== NULL) {
      return $chapter_id === $current_chapter_id || in_array($chapter_id, $unlocked_chapter_ids, TRUE);
    }

    return FALSE;
  }

  /**
   * Keep visible materialized quest rows even if they currently have no child nodes.
   */
  protected function shouldRetainQuestWithoutVisibleObjectives(array $quest, array $quest_node, array $linked_quest): bool {
    $status = strtolower(trim((string) ($quest['status'] ?? '')));
    if (in_array($status, ['active', 'completed', 'failed', 'abandoned', 'archived'], TRUE)) {
      return TRUE;
    }

    if (($quest['storyline']['storyline_id'] ?? NULL) === NULL) {
      return TRUE;
    }

    return !empty($quest_node) || !empty($linked_quest);
  }

  /**
   * Determine whether one objective should appear in the quest journal.
   */
  protected function isObjectiveVisibleInJournal(array $objective, int $phase_number, array $quest): bool {
    if (!empty($objective['completed'])) {
      return TRUE;
    }

    if (array_key_exists('revealed', $objective)) {
      return !empty($objective['revealed']);
    }

    $status = strtolower(trim((string) ($quest['status'] ?? 'active')));
    if (in_array($status, ['completed', 'failed', 'abandoned', 'archived'], TRUE)) {
      return TRUE;
    }

    return $phase_number <= max(1, (int) ($quest['current_phase'] ?? 1));
  }

  /**
   * Resolve storyline quest-giver and broker anchors for the tree root.
   */
  protected function resolveStorylineNpcAnchors(array $storyline_contract): array {
    $anchors = [];
    $lead_location = $this->normalizeManagementLocation($storyline_contract['lead_location'] ?? $storyline_contract['location'] ?? []);

    foreach (['quest_giver' => 'quest_giver', 'broker' => 'broker'] as $field => $role) {
      $contact = $storyline_contract[$field] ?? NULL;
      if (!is_array($contact)) {
        continue;
      }

      $npc_id = trim((string) ($contact['entity_id'] ?? ''));
      if ($npc_id === '') {
        continue;
      }

      $anchors[] = [
        'npc_id' => $npc_id,
        'npc_name' => trim((string) ($contact['display_name'] ?? $npc_id)),
        'role' => $role,
        'location' => $lead_location,
        'next_step' => trim((string) ($storyline_contract['next_step'] ?? 'Review this storyline.')),
        'access' => $storyline_contract['access'] ?? NULL,
      ];
    }

    return $anchors;
  }

  /**
   * Resolve the best NPC anchor for standalone quests.
   */
  protected function resolveStandaloneQuestNpcAnchor(int $campaign_id, array $quest_entry, array $quest_contract): array {
    $quest_data = is_array($quest_contract['quest_data'] ?? NULL) ? $quest_contract['quest_data'] : [];
    $variables = is_array($quest_data['variables'] ?? NULL) ? $quest_data['variables'] : [];
    $npc_id = $this->normalizeNullableString($variables['giver_npc_id'] ?? ($quest_entry['giver_npc_id'] ?? NULL))
      ?? $this->normalizeNullableString($quest_entry['source_template_id'] ?? NULL)
      ?? 'unknown-quest-giver';
    $campaign_character = $this->loadCampaignCharacterReference($campaign_id, $npc_id);
    $npc_name = $this->normalizeNullableString($variables['giver_name'] ?? $variables['giver_display_name'] ?? NULL)
      ?? $this->normalizeNullableString($campaign_character['name'] ?? NULL)
      ?? $this->humanizeIdentifier($npc_id);
    $location = $quest_contract['location'] ?? [];
    if (is_array($campaign_character) && $campaign_character !== []) {
      $location = $this->normalizeManagementLocation([
        'id' => $campaign_character['location_ref'] ?? ($location['id'] ?? NULL),
        'label' => $campaign_character['location_label'] ?? ($location['label'] ?? NULL),
      ]);
    }

    return [
      'npc_id' => $npc_id,
      'npc_name' => $npc_name,
      'role' => 'quest_giver',
      'location' => $location,
      'next_step' => $quest_contract['next_step'] ?? 'Review this quest.',
      'access' => $quest_contract['access'] ?? NULL,
    ];
  }

  /**
   * Resolve one campaign character reference by numeric id or instance id.
   */
  protected function loadCampaignCharacterReference(int $campaign_id, string $npc_reference): array {
    $npc_reference = trim($npc_reference);
    if ($campaign_id <= 0 || $npc_reference === '') {
      return [];
    }

    $schema = $this->database->schema();
    if (!$schema->tableExists('dc_campaign_characters')) {
      return [];
    }

    $query = $this->database->select('dc_campaign_characters', 'cc')
      ->fields('cc', ['id', 'instance_id', 'name', 'location_type', 'location_ref'])
      ->condition('campaign_id', $campaign_id)
      ->range(0, 1);

    if (ctype_digit($npc_reference)) {
      $query->condition('id', (int) $npc_reference);
    }
    else {
      $query->condition('instance_id', $npc_reference);
    }

    $row = $query->execute()->fetchAssoc();
    if (!$row) {
      return [];
    }

    return [
      'id' => (int) ($row['id'] ?? 0),
      'instance_id' => trim((string) ($row['instance_id'] ?? '')),
      'name' => trim((string) ($row['name'] ?? '')),
      'location_type' => trim((string) ($row['location_type'] ?? '')),
      'location_ref' => $this->normalizeNullableString($row['location_ref'] ?? NULL),
      'location_label' => $this->normalizeNullableString($row['location_ref'] ?? NULL) !== NULL
        ? $this->humanizeIdentifier((string) $row['location_ref'])
        : NULL,
    ];
  }

  /**
   * Build a scene index for quick label and summary lookups.
   */
  protected function buildStorylineSceneIndex(array $storyline_data): array {
    $scene_index = [];
    foreach (array_values(is_array($storyline_data['chapters'] ?? NULL) ? $storyline_data['chapters'] : []) as $chapter) {
      if (!is_array($chapter)) {
        continue;
      }
      $chapter_id = trim((string) ($chapter['chapter_id'] ?? ''));
      $chapter_name = trim((string) ($chapter['name'] ?? $chapter_id));
      $chapter_summary = trim((string) ($chapter['summary'] ?? ''));
      $scene_index[$chapter_id] = [
        'chapter_id' => $chapter_id,
        'chapter_name' => $chapter_name,
        'chapter_summary' => $chapter_summary,
        'scene_id' => NULL,
        'name' => $chapter_name,
        'summary' => $chapter_summary,
      ];
      foreach (array_values(is_array($chapter['scenes'] ?? NULL) ? $chapter['scenes'] : []) as $scene) {
        if (!is_array($scene)) {
          continue;
        }
        $scene_id = trim((string) ($scene['scene_id'] ?? ''));
        if ($scene_id === '') {
          continue;
        }
        $scene_index[$scene_id] = [
          'chapter_id' => $chapter_id,
          'chapter_name' => $chapter_name,
          'chapter_summary' => $chapter_summary,
          'scene_id' => $scene_id,
          'name' => trim((string) ($scene['name'] ?? $scene_id)),
          'summary' => trim((string) ($scene['summary'] ?? '')),
        ];
      }
    }
    return $scene_index;
  }

  /**
   * Resolve the best lead location for a storyline.
   */
  protected function resolveStorylineLeadLocation(array $storyline_row, array $storyline_data, array $contact_summary, array $scene_index): array {
    if (is_array($contact_summary['lead_location'] ?? NULL)) {
      $contact_location = $contact_summary['lead_location'];
      return $this->normalizeManagementLocation([
        'id' => $contact_location['scene_id'] ?? $contact_location['chapter_id'] ?? ($contact_location['id'] ?? NULL),
        'label' => $contact_location['scene_name'] ?? $contact_location['label'] ?? $contact_location['chapter_name'] ?? NULL,
      ]);
    }

    $outline = is_array($storyline_data['metadata']['generated_outline'] ?? NULL) ? $storyline_data['metadata']['generated_outline'] : [];
    $entry_dungeon = is_array($outline['entry_dungeon'] ?? NULL) ? $outline['entry_dungeon'] : [];
    $lead_location_id = $this->normalizeNullableString($entry_dungeon['lead_location_id'] ?? NULL);
    $lead_location_label = $this->normalizeNullableString($entry_dungeon['lead_location_label'] ?? NULL)
      ?? ($lead_location_id !== NULL ? $this->humanizeIdentifier($lead_location_id) : NULL);

    if ($lead_location_id !== NULL || $lead_location_label !== NULL) {
      return $this->normalizeManagementLocation([
        'id' => $lead_location_id,
        'label' => $lead_location_label,
      ]);
    }

    $current_scene_id = $this->normalizeNullableString($storyline_row['current_scene_id'] ?? NULL);
    $current_chapter_id = $this->normalizeNullableString($storyline_row['current_chapter_id'] ?? NULL);
    return $this->resolveSceneOrLeadLocation($scene_index, $current_scene_id, $current_chapter_id, []);
  }

  /**
   * Resolve scene/chapter location metadata with lead-location fallback.
   */
  protected function resolveSceneOrLeadLocation(array $scene_index, ?string $scene_id, ?string $chapter_id, array $lead_location): array {
    $scene_meta = $this->resolveSceneMeta($scene_index, $scene_id, $chapter_id);
    if ($scene_meta !== []) {
      return $this->normalizeManagementLocation([
        'id' => $scene_id ?? $chapter_id,
        'label' => $scene_meta['name'] ?? ($scene_id ?? $chapter_id),
      ]);
    }

    return $this->normalizeManagementLocation($lead_location);
  }

  /**
   * Resolve one quest location from quest/storyline metadata.
   */
  protected function resolveQuestManagementLocation(
    array $quest,
    array $scene_index,
    array $lead_location,
    ?string $scene_id,
    ?string $chapter_id
  ): array {
    if ($scene_id !== NULL || $chapter_id !== NULL) {
      $scene_location = $this->resolveSceneOrLeadLocation($scene_index, $scene_id, $chapter_id, []);
      if (!empty($scene_location['id']) || !empty($scene_location['label'])) {
        return $scene_location;
      }
    }

    $location_id = $this->normalizeNullableString($quest['location_id'] ?? NULL);
    if ($location_id !== NULL) {
      return $this->normalizeManagementLocation([
        'id' => $location_id,
        'label' => $this->humanizeIdentifier($location_id),
      ]);
    }

    return $this->resolveSceneOrLeadLocation($scene_index, $scene_id, $chapter_id, $lead_location);
  }

  /**
   * Resolve one scene metadata row.
   */
  protected function resolveSceneMeta(array $scene_index, ?string $scene_id, ?string $chapter_id): array {
    if ($scene_id !== NULL && isset($scene_index[$scene_id]) && is_array($scene_index[$scene_id])) {
      return $scene_index[$scene_id];
    }
    if ($chapter_id !== NULL && isset($scene_index[$chapter_id]) && is_array($scene_index[$chapter_id])) {
      return $scene_index[$chapter_id];
    }
    return [];
  }

  /**
   * Find one quest node by quest id.
   */
  protected function findQuestNodeById(array $quest_nodes, string $quest_id): array {
    foreach ($quest_nodes as $quest_node) {
      if (is_array($quest_node) && (string) ($quest_node['quest_id'] ?? '') === $quest_id) {
        return $quest_node;
      }
    }
    return [];
  }

  /**
   * Determine whether a quest node is still blocked by prerequisites.
   */
  protected function isQuestNodeBlocked(
    array $quest_node,
    array $status_by_node,
    array $storyline_data = [],
    array $quest_nodes = [],
  ): bool {
    return StorylineManagerService::questNodeBlocked(
      $quest_node,
      $status_by_node,
      (array) ($storyline_data['variables']['branch_choices'] ?? []),
      $quest_nodes,
      (array) ($storyline_data['questline']['storyline_choices'] ?? []),
    );
  }

  /**
   * Derive the best next step for one storyline.
   */
  protected function deriveStorylineNextStep(array $storyline_data, array $quests, array $contact_summary): string {
    if ($quests !== []) {
      $next_step = trim((string) ($quests[0]['next_step'] ?? ''));
      if ($next_step !== '') {
        return $next_step;
      }
    }

    $lead_text = trim((string) ($storyline_data['metadata']['generated_outline']['bootstrap_handoff']['lead_text'] ?? ''));
    if ($lead_text !== '') {
      return $lead_text;
    }

    $contact_note = trim((string) ($contact_summary['quest_giver']['notes'] ?? $contact_summary['synopsis'] ?? ''));
    if ($contact_note !== '') {
      return $contact_note;
    }

    return 'Follow the next available lead for this storyline.';
  }

  /**
   * Derive the next step for one quest.
   */
  protected function deriveQuestNextStep(
    array $quest,
    array $objectives,
    array $scene_index,
    ?string $scene_id,
    ?string $chapter_id,
    array $lead_location,
    bool $blocked
  ): string {
    foreach ($objectives as $objective) {
      if (empty($objective['completed'])) {
        return trim((string) ($objective['next_step'] ?? $objective['description'] ?? 'Advance this objective.'));
      }
    }

    if ($blocked) {
      return 'Finish earlier storyline work to unlock this quest.';
    }

    $scene_meta = $this->resolveSceneMeta($scene_index, $scene_id, $chapter_id);
    if (!empty($scene_meta['summary'])) {
      return trim((string) $scene_meta['summary']);
    }

    if (!empty($lead_location['label'])) {
      return 'Travel to ' . (string) $lead_location['label'] . '.';
    }

    return 'Review the quest objectives and continue progress.';
  }

  /**
   * Derive the next step for one objective.
   */
  protected function deriveObjectiveNextStep(array $objective, array $location, bool $completed, array $children = []): string {
    if ($completed) {
      return 'Objective complete.';
    }

    foreach ($children as $child) {
      if (is_array($child) && empty($child['completed'])) {
        return trim((string) ($child['next_step'] ?? $child['description'] ?? 'Complete the next nested objective.'));
      }
    }

    if ($children !== []) {
      return 'Complete the nested objectives for this objective.';
    }

    $explicit_next_step = trim((string) ($objective['next_step'] ?? ''));
    if ($explicit_next_step !== '') {
      return $explicit_next_step;
    }

    $type = strtolower(trim((string) ($objective['type'] ?? '')));
    $target = trim((string) ($objective['target'] ?? $objective['item'] ?? $location['label'] ?? ''));

    return match ($type) {
      'collect' => $target !== '' ? 'Collect ' . $target . '.' : 'Collect the required items.',
      'explore', 'travel' => $target !== '' ? 'Travel to ' . $target . '.' : 'Travel to the next location.',
      'escort' => $target !== '' ? 'Escort the target to ' . $target . '.' : 'Escort the target to safety.',
      'interact' => $target !== ''
        ? 'Speak with or interact with ' . $target . (!empty($location['label']) ? ' at ' . $location['label'] : '') . '.'
        : (!empty($location['label']) ? 'Complete the required interaction at ' . $location['label'] . '.' : 'Complete the required interaction.'),
      'investigate' => $target !== '' ? 'Investigate ' . $target . '.' : 'Investigate the next clue.',
      default => trim((string) ($objective['description'] ?? 'Advance this objective.')),
    };
  }

  /**
   * Resolve a human-readable objective target using storyline contacts when possible.
   */
  protected function resolveQuestManagementObjectiveTarget(array $objective, array $quest, array $storyline_contacts = []): ?string {
    $target = $this->normalizeNullableString($objective['target'] ?? NULL);
    if ($target === NULL) {
      return NULL;
    }

    foreach (array_values(array_filter($storyline_contacts, 'is_array')) as $contact) {
      if ((string) ($contact['entity_id'] ?? '') !== $target) {
        continue;
      }
      $display_name = $this->normalizeNullableString($contact['display_name'] ?? NULL);
      if ($display_name !== NULL) {
        return $display_name;
      }
    }

    $label = $this->resolveObjectiveReferenceLabel($quest, $target);
    return $label !== '' ? $label : $target;
  }

  /**
   * Normalize a location contract for quest-management rendering.
   */
  protected function normalizeManagementLocation(mixed $location): array {
    if (!is_array($location)) {
      $location = [
        'id' => $this->normalizeNullableString($location),
        'label' => $this->normalizeNullableString($location),
      ];
    }

    $id = $this->normalizeNullableString($location['id'] ?? NULL);
    $label = $this->normalizeNullableString($location['label'] ?? NULL)
      ?? ($id !== NULL ? $this->humanizeIdentifier($id) : NULL);

    return [
      'id' => $id,
      'label' => $label,
    ];
  }

  /**
   * Build a normalized access descriptor and sort bucket.
   */
  protected function buildManagementAccessDescriptor(
    array $location,
    bool $is_accessible,
    ?string $current_location_id,
    string $status = 'available'
  ): array {
    $status = strtolower(trim($status));
    $is_clear = !empty($location['id']) || !empty($location['label']);

    $sort_bucket = 'ready';
    if (!$is_clear) {
      $sort_bucket = 'unclear';
    }
    elseif (!$is_accessible || in_array($status, ['blocked', 'locked'], TRUE)) {
      $sort_bucket = 'blocked';
    }
    elseif ($current_location_id !== NULL && !empty($location['id']) && $location['id'] === $current_location_id) {
      $sort_bucket = 'current';
    }
    elseif (in_array($status, ['completed', 'failed', 'abandoned', 'archived'], TRUE)) {
      $sort_bucket = 'completed';
    }

    return [
      'is_clear' => $is_clear,
      'is_accessible' => $is_accessible && !in_array($status, ['blocked', 'locked'], TRUE),
      'sort_bucket' => $sort_bucket,
      'sort_rank' => $this->managementSortRank($sort_bucket),
    ];
  }

  /**
   * Normalize an access descriptor into a stable shape.
   */
  protected function normalizeManagementAccess(mixed $access): array {
    if (!is_array($access)) {
      return [
        'is_clear' => FALSE,
        'is_accessible' => FALSE,
        'sort_bucket' => 'unclear',
        'sort_rank' => $this->managementSortRank('unclear'),
      ];
    }

    $sort_bucket = trim((string) ($access['sort_bucket'] ?? 'unclear')) ?: 'unclear';
    return [
      'is_clear' => !empty($access['is_clear']),
      'is_accessible' => !empty($access['is_accessible']),
      'sort_bucket' => $sort_bucket,
      'sort_rank' => isset($access['sort_rank'])
        ? (int) $access['sort_rank']
        : $this->managementSortRank($sort_bucket),
    ];
  }

  /**
   * Sort storyline rows by access and name.
   */
  protected function sortManagementStorylines(array $storylines): array {
    usort($storylines, function (array $a, array $b): int {
      $access_compare = $this->compareManagementAccess($a['access'] ?? NULL, $b['access'] ?? NULL);
      if ($access_compare !== 0) {
        return $access_compare;
      }
      return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
    });

    foreach ($storylines as &$storyline) {
      $storyline['quests'] = $this->sortManagementQuests(is_array($storyline['quests'] ?? NULL) ? $storyline['quests'] : []);
    }

    return $storylines;
  }

  /**
   * Sort quest rows by access and title.
   */
  protected function sortManagementQuests(array $quests): array {
    usort($quests, function (array $a, array $b): int {
      $access_compare = $this->compareManagementAccess($a['access'] ?? NULL, $b['access'] ?? NULL);
      if ($access_compare !== 0) {
        return $access_compare;
      }
      return strcasecmp((string) ($a['quest_name'] ?? $a['title'] ?? ''), (string) ($b['quest_name'] ?? $b['title'] ?? ''));
    });

    foreach ($quests as &$quest) {
      $quest['objectives'] = $this->sortManagementObjectives(is_array($quest['objectives'] ?? NULL) ? $quest['objectives'] : []);
    }

    return $quests;
  }

  /**
   * Sort objective rows by access, phase, and description.
   */
  protected function sortManagementObjectives(array $objectives): array {
    usort($objectives, function (array $a, array $b): int {
      $access_compare = $this->compareManagementAccess($a['access'] ?? NULL, $b['access'] ?? NULL);
      if ($access_compare !== 0) {
        return $access_compare;
      }
      $phase_compare = ((int) ($a['phase'] ?? 1)) <=> ((int) ($b['phase'] ?? 1));
      if ($phase_compare !== 0) {
        return $phase_compare;
      }
      return strcasecmp((string) ($a['description'] ?? ''), (string) ($b['description'] ?? ''));
    });

    foreach ($objectives as &$objective) {
      if (is_array($objective['children'] ?? NULL)) {
        $objective['children'] = $this->sortManagementObjectives($objective['children']);
      }
    }

    return $objectives;
  }

  /**
   * Compare access descriptors for sorting.
   */
  protected function compareManagementAccess(mixed $left, mixed $right): int {
    $left_access = $this->normalizeManagementAccess($left);
    $right_access = $this->normalizeManagementAccess($right);
    return ((int) ($left_access['sort_rank'] ?? 99)) <=> ((int) ($right_access['sort_rank'] ?? 99));
  }

  /**
   * Map access buckets to stable sort weights.
   */
  protected function managementSortRank(string $bucket): int {
    return match (strtolower(trim($bucket))) {
      'current' => 0,
      'ready' => 1,
      'completed' => 2,
      'blocked' => 3,
      default => 4,
    };
  }

  /**
   * Humanize a snake/kebab/camel identifier.
   */
  protected function humanizeIdentifier(mixed $value): string {
    $normalized = trim((string) $value);
    if ($normalized === '') {
      return 'Unknown';
    }

    $normalized = preg_replace('/([a-z])([A-Z])/', '$1 $2', $normalized) ?? $normalized;
    $normalized = str_replace(['_', '-'], ' ', $normalized);
    $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
    return ucwords(trim($normalized));
  }

  /**
   * Retrieves dungeon data for validation context.
   *
   * @param int $campaign_id
   *   The campaign ID owning the quest generation context.
   * @param array $context
   *   The generation context (may include dungeon_data).
   *
   * @return array
   *   The dungeon data array with 'rooms' definition.
   */
  protected function getDungeonDataForContext(int $campaign_id, array $context): array {
    $inline_dungeon_data = $context['dungeon_data'] ?? NULL;
    if (is_array($inline_dungeon_data)) {
      return $this->decodeAndValidateDungeonPayload(
        $campaign_id,
        (string) ($context['map_id'] ?? $context['dungeon_id'] ?? 'inline'),
        $inline_dungeon_data
      );
    }

    if ($campaign_id <= 0) {
      throw new \InvalidArgumentException('Quest destination validation requires a valid campaign_id.');
    }

    $context_map_id = trim((string) ($context['map_id'] ?? $context['dungeon_id'] ?? ''));
    if ($context_map_id !== '') {
      $rows = $this->loadCampaignDungeonRows($campaign_id, $context_map_id);
      if ($rows === []) {
        throw new \InvalidArgumentException(sprintf(
          'Quest destination validation requires campaign %d map_id "%s", but no matching campaign dungeon row was found.',
          $campaign_id,
          $context_map_id
        ));
      }
      $row = $rows[0];
      return $this->decodeAndValidateDungeonPayload(
        $campaign_id,
        (string) ($row['dungeon_id'] ?? $context_map_id),
        (string) ($row['dungeon_data'] ?? '')
      );
    }

    $rows = $this->loadCampaignDungeonRows($campaign_id);
    if ($rows === []) {
      throw new \InvalidArgumentException(sprintf('Quest destination validation requires dungeon data for campaign %d, but no campaign dungeon rows were found.', $campaign_id));
    }

    $location_id = trim((string) ($context['location'] ?? $context['location_id'] ?? ''));
    if ($location_id !== '') {
      $matching_payload = NULL;
      $matching_dungeon_id = '';
      foreach ($rows as $row) {
        $decoded = $this->decodeAndValidateDungeonPayload(
          $campaign_id,
          (string) ($row['dungeon_id'] ?? ''),
          (string) ($row['dungeon_data'] ?? '')
        );
        if ($this->dungeonPayloadContainsLocation($decoded, $location_id)) {
          if ($matching_payload !== NULL) {
            throw new \InvalidArgumentException(sprintf(
              'Quest destination validation context is ambiguous for campaign %d: location "%s" appears in multiple campaign dungeons.',
              $campaign_id,
              $location_id
            ));
          }
          $matching_payload = $decoded;
          $matching_dungeon_id = (string) ($row['dungeon_id'] ?? '');
        }
      }

      if ($matching_payload === NULL) {
        // Destination locations may legitimately refer to canonical rooms that
        // will be materialized during objective validation. When there is only
        // one campaign dungeon row, use it as the authoritative validation
        // context and let materialization enforce destination contracts.
        if (count($rows) === 1) {
          $row = $rows[0];
          return $this->decodeAndValidateDungeonPayload(
            $campaign_id,
            (string) ($row['dungeon_id'] ?? ''),
            (string) ($row['dungeon_data'] ?? '')
          );
        }

        throw new \InvalidArgumentException(sprintf(
          'Quest destination validation requires location "%s" to exist in campaign %d dungeon_data.rooms, but no campaign dungeon contains it.',
          $location_id,
          $campaign_id
        ));
      }

      if ($matching_dungeon_id !== '') {
        return $matching_payload;
      }
    }

    if (count($rows) > 1) {
      throw new \InvalidArgumentException(sprintf(
        'Quest destination validation for campaign %d requires map_id/dungeon_id or location context when multiple campaign dungeons exist.',
        $campaign_id
      ));
    }

    $row = $rows[0];
    return $this->decodeAndValidateDungeonPayload(
      $campaign_id,
      (string) ($row['dungeon_id'] ?? ''),
      (string) ($row['dungeon_data'] ?? '')
    );
  }

  /**
   * Materialize canonical destination rooms referenced by objectives when absent.
   *
   * @param int $campaign_id
   *   Campaign id.
   * @param array<string, mixed> $context
   *   Quest generation context.
   * @param array<string, mixed> $dungeon_data
   *   Active dungeon payload (mutated in-place).
   * @param array<int, mixed> $objective_phases
   *   Objective phase payload.
   */
  protected function materializeCanonicalDestinationRoomsForObjectives(
    int $campaign_id,
    array $context,
    array &$dungeon_data,
    array $objective_phases
  ): void {
    if ($campaign_id <= 0) {
      return;
    }

    $destination_refs = $this->collectObjectiveDestinationRefs($objective_phases);
    if ($destination_refs === []) {
      return;
    }

    $missing_refs = [];
    foreach ($destination_refs as $destination_ref) {
      if (!$this->dungeonPayloadContainsLocation($dungeon_data, $destination_ref)) {
        $missing_refs[$destination_ref] = TRUE;
      }
    }
    if ($missing_refs === []) {
      return;
    }

    $query = $this->database->select('dungeoncrawler_content_rooms', 'r')
      ->fields('r', ['room_id', 'source_room_id', 'name', 'description', 'environment_tags', 'layout_data', 'contents_data'])
      ->orderBy('updated', 'DESC');
    $or = $query->orConditionGroup();
    foreach (array_keys($missing_refs) as $destination_ref) {
      $or->condition('room_id', $destination_ref);
      $or->condition('source_room_id', $destination_ref);
      $or->condition('name', $destination_ref);
    }
    $canonical_rows = $query
      ->condition($or)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    $canonical_by_ref = [];
    foreach ((array) $canonical_rows as $canonical_row) {
      if (!is_array($canonical_row)) {
        continue;
      }
      foreach ([
        trim((string) ($canonical_row['room_id'] ?? '')),
        trim((string) ($canonical_row['source_room_id'] ?? '')),
        trim((string) ($canonical_row['name'] ?? '')),
      ] as $ref_key) {
        if ($ref_key !== '' && !isset($canonical_by_ref[$ref_key])) {
          $canonical_by_ref[$ref_key] = $canonical_row;
        }
      }
    }

    $original_dungeon_data = $dungeon_data;
    $transaction = $this->database->startTransaction();
    try {
      $this->persistObjectiveDestinationRooms($campaign_id, $context, $dungeon_data, $missing_refs, $canonical_by_ref);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      $dungeon_data = $original_dungeon_data;
      throw $exception;
    }
  }

  /**
   * Persist destination rooms and their H3 readiness in the same transaction.
   */
  private function persistObjectiveDestinationRooms(
    int $campaign_id,
    array $context,
    array &$dungeon_data,
    array $missing_refs,
    array $canonical_by_ref
  ): void {
    $changed = FALSE;
    $now = \Drupal::time()->getRequestTime();
    foreach (array_keys($missing_refs) as $destination_ref) {
      if (!isset($canonical_by_ref[$destination_ref])) {
        continue;
      }
      $canonical_row = $canonical_by_ref[$destination_ref];
      $room_id = trim((string) ($canonical_row['room_id'] ?? ''));
      if ($room_id === '' || $this->dungeonPayloadContainsLocation($dungeon_data, $room_id)) {
        continue;
      }

      $materialized = $this->requireNavigationRuntime()->materializeCanonicalRoomForCampaign(
        $campaign_id,
        $dungeon_data,
        $room_id,
        [
          'require_connector_to_existing_room' => TRUE,
          // Quest destination pre-seeding can legitimately happen before its
          // bridge room is instantiated; keep room hidden and let connectors
          // appear when adjacent canonical rooms are materialized.
          'allow_disconnected_materialization' => TRUE,
          'explored' => FALSE,
          'visibility' => 'hidden',
        ]
      );
      if (!$materialized) {
        throw new \RuntimeException(sprintf(
          'Quest destination materialization failed for campaign %d room %s.',
          $campaign_id,
          $room_id
        ));
      }

      $this->database->merge('dc_campaign_room_states')
        ->keys([
          'campaign_id' => $campaign_id,
          'room_id' => $room_id,
        ])
        ->fields([
          'is_cleared' => 0,
          'fog_state' => json_encode([
            'visibility' => 'initial',
            'discovered_hexes' => [],
            'runtime_room_items_seeded' => TRUE,
            'source' => 'quest_destination_materialization',
          ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
          'last_visited' => 0,
          'updated' => $now,
        ])
        ->execute();

      $changed = TRUE;
    }

    if (!$changed) {
      return;
    }

    $target_dungeon_id = $this->resolveDungeonIdForContext($campaign_id, $context, $dungeon_data);
    if ($target_dungeon_id === '') {
      throw new \RuntimeException(sprintf(
        'Quest destination materialization cannot persist campaign %d rooms without a target dungeon.',
        $campaign_id
      ));
    }

    $updated = $this->database->update('dc_campaign_dungeons')
      ->fields([
        'dungeon_data' => json_encode($dungeon_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'updated' => $now,
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('dungeon_id', $target_dungeon_id)
      ->execute();
    if ($updated !== 1) {
      throw new \RuntimeException(sprintf(
        'Quest destination materialization could not update campaign %d dungeon %s.',
        $campaign_id,
        $target_dungeon_id
      ));
    }

    if (\Drupal::hasService('dungeoncrawler_content.h3_projection_queue')) {
      $all_room_ids = $this->database->select('dc_campaign_rooms', 'r')
        ->fields('r', ['room_id'])
        ->condition('campaign_id', $campaign_id)
        ->execute()
        ->fetchCol();
      if ($all_room_ids !== []) {
        /** @var \Drupal\dungeoncrawler_content\Service\H3ProjectionQueueService $h3_queue */
        $h3_queue = \Drupal::service('dungeoncrawler_content.h3_projection_queue');
        $h3_queue->provisionLaunchSliceNow($campaign_id, $target_dungeon_id, $all_room_ids);
      }
    }
  }

  /**
   * Resolve the target dungeon_id for context-scoped materialization writes.
   */
  protected function resolveDungeonIdForContext(int $campaign_id, array $context, array $dungeon_data): string {
    $context_map_id = trim((string) ($context['map_id'] ?? $context['dungeon_id'] ?? ''));
    if ($context_map_id !== '') {
      return $context_map_id;
    }

    $payload_dungeon_id = trim((string) (
      $dungeon_data['dungeon_id']
      ?? $dungeon_data['hex_map']['map_id']
      ?? $dungeon_data['map_id']
      ?? ''
    ));
    if ($payload_dungeon_id !== '') {
      return $payload_dungeon_id;
    }

    $rows = $this->loadCampaignDungeonRows($campaign_id);
    $row = $rows[0] ?? NULL;
    if (!is_array($row)) {
      return '';
    }
    return trim((string) ($row['dungeon_id'] ?? ''));
  }

  /**
   * Load campaign dungeon rows, optionally scoped to one dungeon_id.
   *
   * @return array<int, array<string, mixed>>
   *   Campaign dungeon rows ordered by most recently updated.
   */
  protected function loadCampaignDungeonRows(int $campaign_id, ?string $dungeon_id = NULL): array {
    $query = $this->database->select('dc_campaign_dungeons', 'd')
      ->fields('d', ['dungeon_id', 'dungeon_data', 'updated'])
      ->condition('campaign_id', $campaign_id)
      ->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC');

    if ($dungeon_id !== NULL && trim($dungeon_id) !== '') {
      $query->condition('dungeon_id', trim($dungeon_id));
    }

    $rows = $query->execute()->fetchAll();
    if (!is_array($rows) || $rows === []) {
      return [];
    }

    return array_values(array_map(static fn($row): array => is_array($row) ? $row : (array) $row, $rows));
  }

  protected function requireNavigationRuntime(): NavigationRuntimeService {
    if ($this->navigationRuntime instanceof NavigationRuntimeService) {
      return $this->navigationRuntime;
    }

    $service = \Drupal::service('dungeoncrawler_content.navigation_runtime');
    if (!($service instanceof NavigationRuntimeService)) {
      throw new \RuntimeException('NavigationRuntimeService is required for quest destination room instantiation.');
    }
    $this->navigationRuntime = $service;
    return $this->navigationRuntime;
  }

  /**
   * Decode and validate one dungeon payload for quest destination checks.
   */
  protected function decodeAndValidateDungeonPayload(int $campaign_id, string $dungeon_id, mixed $raw_payload): array {
    $decoded = is_array($raw_payload)
      ? $raw_payload
      : json_decode((string) $raw_payload, TRUE);
    if (!is_array($decoded)) {
      throw new \InvalidArgumentException(sprintf(
        'Campaign %d dungeon_data is invalid JSON for dungeon "%s".',
        $campaign_id,
        $dungeon_id !== '' ? $dungeon_id : 'unknown'
      ));
    }

    $decoded = $this->materializeValidationRoomsFromSparseSnapshot($campaign_id, $decoded);
    $rooms = $decoded['rooms'] ?? NULL;
    if (!is_array($rooms) || $rooms === []) {
      throw new \InvalidArgumentException(sprintf(
        'Campaign %d dungeon "%s" is missing required non-empty rooms array.',
        $campaign_id,
        $dungeon_id !== '' ? $dungeon_id : 'unknown'
      ));
    }

    return $decoded;
  }

  /**
   * Materialize validation-safe rooms from sparse runtime snapshots.
   *
   * Some runtime snapshots persist room ids in `room_ids` / `hex_map.rooms`
   * without embedding a dense top-level `rooms` array. Quest destination
   * validation still requires room records, so hydrate them deterministically
   * from the snapshot and campaign room authority.
   *
   * @param int $campaign_id
   *   Campaign id owning the payload.
   * @param array<string, mixed> $decoded
   *   Decoded dungeon payload.
   *
   * @return array<string, mixed>
   *   Payload with best-effort `rooms` materialization.
   */
  protected function materializeValidationRoomsFromSparseSnapshot(int $campaign_id, array $decoded): array {
    $existing_rooms = $decoded['rooms'] ?? NULL;
    if (is_array($existing_rooms) && $existing_rooms !== []) {
      return $decoded;
    }

    $hydrated_rooms = [];
    $seen_room_ids = [];

    $hex_rooms = $decoded['hex_map']['rooms'] ?? NULL;
    if (is_array($hex_rooms)) {
      foreach ($hex_rooms as $hex_room) {
        if (!is_array($hex_room)) {
          continue;
        }
        $room_id = trim((string) ($hex_room['room_id'] ?? $hex_room['id'] ?? ''));
        if ($room_id === '') {
          continue;
        }
        if (!isset($seen_room_ids[$room_id])) {
          $hydrated_rooms[] = $hex_room + ['room_id' => $room_id];
          $seen_room_ids[$room_id] = TRUE;
        }
      }
    }

    $room_ids = [];
    foreach ((array) ($decoded['room_ids'] ?? []) as $room_id_candidate) {
      $normalized_room_id = trim((string) $room_id_candidate);
      if ($normalized_room_id !== '') {
        $room_ids[$normalized_room_id] = TRUE;
      }
    }

    if ($campaign_id > 0 && $room_ids !== [] && $this->database->schema()->tableExists('dc_campaign_rooms')) {
      $room_id_values = array_keys($room_ids);
      $room_query = $this->database->select('dc_campaign_rooms', 'r')
        ->fields('r', ['room_id', 'source_room_id', 'name', 'description', 'layout_data', 'contents_data', 'updated'])
        ->condition('campaign_id', $campaign_id)
        ->condition('room_id', $room_id_values, 'IN')
        ->orderBy('updated', 'DESC')
        ->orderBy('id', 'DESC');
      $room_rows = $room_query->execute()->fetchAll(\PDO::FETCH_ASSOC) ?: [];

      $latest_room_rows = [];
      foreach ($room_rows as $room_row) {
        if (!is_array($room_row)) {
          continue;
        }
        $row_room_id = trim((string) ($room_row['room_id'] ?? ''));
        if ($row_room_id === '' || isset($latest_room_rows[$row_room_id])) {
          continue;
        }
        $latest_room_rows[$row_room_id] = $room_row;
      }

      foreach ($room_id_values as $room_id_value) {
        if (isset($seen_room_ids[$room_id_value])) {
          continue;
        }

        $room_row = $latest_room_rows[$room_id_value] ?? NULL;
        if (is_array($room_row)) {
          $hydrated_rooms[] = [
            'room_id' => $room_id_value,
            'source_room_id' => trim((string) ($room_row['source_room_id'] ?? '')),
            'name' => (string) ($room_row['name'] ?? ''),
            'description' => (string) ($room_row['description'] ?? ''),
            'layout_data' => json_decode((string) ($room_row['layout_data'] ?? '{}'), TRUE),
            'contents_data' => json_decode((string) ($room_row['contents_data'] ?? '{}'), TRUE),
          ];
        }
        else {
          $hydrated_rooms[] = ['room_id' => $room_id_value];
        }
        $seen_room_ids[$room_id_value] = TRUE;
      }
    }

    if ($hydrated_rooms !== []) {
      $decoded['rooms'] = $hydrated_rooms;
    }

    return $decoded;
  }

  /**
   * Determine if a dungeon payload contains one location identifier.
   */
  protected function dungeonPayloadContainsLocation(array $dungeon_data, string $location_id): bool {
    $location_id = trim($location_id);
    if ($location_id === '') {
      return FALSE;
    }

    foreach ((array) ($dungeon_data['rooms'] ?? []) as $room) {
      if (!is_array($room)) {
        continue;
      }
      $room_id = trim((string) ($room['room_id'] ?? ''));
      $source_room_id = trim((string) ($room['source_room_id'] ?? ''));
      $room_name = trim((string) ($room['name'] ?? ''));
      if ($room_id === $location_id || $source_room_id === $location_id || $room_name === $location_id) {
        return TRUE;
      }
    }

    return FALSE;
  }

}
