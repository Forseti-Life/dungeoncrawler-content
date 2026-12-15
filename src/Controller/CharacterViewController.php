<?php

namespace Drupal\dungeoncrawler_content\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\dungeoncrawler_content\Render\DefinitionEditorPage;
use Drupal\dungeoncrawler_content\Render\StorylineReviewPage;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Form\CharacterPortraitRegenerateForm;
use Drupal\dungeoncrawler_content\Form\CharacterPortraitUploadForm;
use Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\CharacterRulesCatalog;
use Drupal\dungeoncrawler_content\Service\DowntimeEconomyRules;
use Drupal\dungeoncrawler_content\Service\CharacterRulesUtility;
use Drupal\dungeoncrawler_content\Service\ActorStateService;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\NpcPsychologyService;
use Drupal\dungeoncrawler_content\Service\QuestGeneratorService;
use Drupal\dungeoncrawler_content\Service\QuestTrackerService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Drupal\dungeoncrawler_content\Service\SensoryPerceptionService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Controller for viewing a single character's full PF2e sheet.
 */
class CharacterViewController extends ControllerBase {

  protected CharacterRepository $characterRepository;
  protected CharacterCanonicalizer $characterCanonicalizer;
  protected ActorStateService $actorStateService;
  protected FeatEffectManager $featEffectManager;
  protected FeatLibraryService $featLibrary;
  protected RelationshipManagerService $relationshipManager;
  protected ?NpcPsychologyService $npcPsychologyService;
  protected GeneratedImageRepository $imageRepository;
  protected FollowerSubsystemService $followerSubsystem;
  protected Connection $database;
  protected TimeInterface $time;
  protected ?QuestTrackerService $questTracker;
  protected ?QuestGeneratorService $questGenerator;
  protected ?CharacterCreationGmService $characterCreationGm;
  protected SensoryPerceptionService $sensoryPerception;

  public function __construct(CharacterRepository $character_repository, CharacterCanonicalizer $character_canonicalizer, ActorStateService $actor_state_service, FeatEffectManager $feat_effect_manager, FeatLibraryService $feat_library, RelationshipManagerService $relationship_manager, ?NpcPsychologyService $npc_psychology_service, GeneratedImageRepository $image_repository, FollowerSubsystemService $follower_subsystem, Connection $database, TimeInterface $time, ?QuestTrackerService $quest_tracker = NULL, ?QuestGeneratorService $quest_generator = NULL, ?CharacterCreationGmService $character_creation_gm = NULL, ?SensoryPerceptionService $sensory_perception = NULL) {
    $this->characterRepository = $character_repository;
    $this->characterCanonicalizer = $character_canonicalizer;
    $this->actorStateService = $actor_state_service;
    $this->featEffectManager = $feat_effect_manager;
    $this->featLibrary = $feat_library;
    $this->relationshipManager = $relationship_manager;
    $this->npcPsychologyService = $npc_psychology_service;
    $this->imageRepository = $image_repository;
    $this->followerSubsystem = $follower_subsystem;
    $this->database = $database;
    $this->time = $time;
    $this->questTracker = $quest_tracker;
    $this->questGenerator = $quest_generator;
    $this->characterCreationGm = $character_creation_gm;
    $this->sensoryPerception = $sensory_perception
      ?? new SensoryPerceptionService();
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('dungeoncrawler_content.character_repository'),
      $container->get('dungeoncrawler_content.character_canonicalizer'),
      $container->get('dungeoncrawler_content.actor_state_service'),
      $container->get('dungeoncrawler_content.feat_effect_manager'),
      $container->get('dungeoncrawler_content.feat_library'),
      $container->get('dungeoncrawler_content.relationship_manager'),
      $container->get('dungeoncrawler_content.npc_psychology_service'),
      $container->get('dungeoncrawler_content.generated_image_repository'),
      $container->get('dungeoncrawler_content.follower_subsystem'),
      $container->get('database'),
      $container->get('datetime.time'),
      $container->get('dungeoncrawler_content.quest_tracker'),
      $container->get('dungeoncrawler_content.quest_generator'),
      $container->get('dungeoncrawler_content.character_creation_gm'),
      $container->get('dungeoncrawler_content.sensory_perception'),
    );
  }

  /**
   * Renders a full character sheet.
   */
  public function viewCharacter(int $character_id) {
    $campaign_id = (int) (\Drupal::request()->query->get('campaign_id') ?? 0);

    $record = $this->characterRepository->loadCharacter($character_id);

    if (!$record) {
      throw new NotFoundHttpException();
    }
    if ($campaign_id > 0) {
      $record = $this->resolveCampaignCharacterRecord(
        $record,
        $campaign_id
      );
    }

    $is_admin = $this->currentUser()->hasPermission('administer site configuration');
    $is_owner = $this->characterRepository->isOwner($record);
    $is_campaign_owner = $campaign_id > 0 ? $this->isCampaignOwner($campaign_id) : FALSE;
    if (!$is_owner && !$is_admin && !$is_campaign_owner) {
      throw new AccessDeniedHttpException();
    }

    return $this->buildCharacterSheetRenderArray($record, $campaign_id);
  }

  /**
   * Resolve one campaign runtime row from a canonical or other-campaign row.
   */
  private function resolveCampaignCharacterRecord(
    object $requested_record,
    int $campaign_id
  ): object {
    if ((int) ($requested_record->campaign_id ?? 0)
      === $campaign_id) {
      return $requested_record;
    }
    $requested_character_id = (int) (
      $requested_record->character_id ?? 0
    );
    $requested_source_id = (int) (
      $requested_record->source_character_id ?? 0
    );
    $source_id = $requested_character_id > 0
      ? $requested_character_id
      : $requested_source_id;
    $relationship_column = $requested_character_id > 0
      ? 'character_id'
      : 'source_character_id';
    $instance_id = trim((string) (
      $requested_record->instance_id ?? ''
    ));
    if ($source_id <= 0) {
      $source_id = (int) ($requested_record->id ?? 0);
      $relationship_column = 'character_id';
    }
    if ($source_id <= 0) {
      throw new NotFoundHttpException(
        'Campaign character source could not be resolved.'
      );
    }
    $query = $this->database->select(
      'dc_campaign_characters',
      'c'
    )->fields('c')
      ->condition('campaign_id', $campaign_id);
    $query->condition($relationship_column, $source_id);
    if ($relationship_column === 'source_character_id'
      && $instance_id !== '') {
      $query->condition('instance_id', $instance_id);
    }
    $rows = $query
      ->range(0, 2)
      ->execute()
      ->fetchAll();
    if (count($rows) !== 1) {
      throw new NotFoundHttpException(sprintf(
        'Campaign %d has %s runtime character for canonical source %d.',
        $campaign_id,
        count($rows) === 0 ? 'no' : 'multiple',
        $source_id
      ));
    }
    $runtime_id = (int) ($rows[0]->id ?? 0);
    $runtime = $this->characterRepository->loadCharacter(
      $runtime_id
    );
    if (!$runtime) {
      throw new NotFoundHttpException(
        'Resolved campaign character could not be loaded.'
      );
    }
    return $runtime;
  }

  /**
   * Build the unified character_sheet render array for any PC or NPC actor record.
   */
  protected function buildCharacterSheetRenderArray(object $record, int $campaign_id = 0): array {
    // Decode character data via manager and normalize onto the canonical shape
    // used by the character sheet.
    $decoded = $this->characterRepository->getCharacterData($record);
    $char_data = $this->characterCanonicalizer->canonicalizeCharacterData($decoded);
    $hot = $this->characterRepository->resolveHotColumnsForRecord($record, $char_data);

    $state = $this->actorStateService->getState(
      (string) $record->id,
      $campaign_id > 0 ? $campaign_id : 0,
      $campaign_id > 0 && !empty($record->instance_id)
        ? (string) $record->instance_id
        : NULL
    );
    $state_basic_info = is_array($state['basicInfo'] ?? NULL) ? $state['basicInfo'] : [];
    $state_resources = is_array($state['resources'] ?? NULL) ? $state['resources'] : [];
    $state_defenses = is_array($state['defenses'] ?? NULL) ? $state['defenses'] : [];
    $state_skills = is_array($state['skills'] ?? NULL) ? $state['skills'] : [];
    $state_features = is_array($state['features'] ?? NULL) ? $state['features'] : [];
    $state_traits = is_array($state['traits'] ?? NULL) ? $state['traits'] : [];
    $state_conditions = is_array($state['conditions'] ?? NULL) ? $state['conditions'] : [];
    $state_descriptors = is_array($state['descriptors'] ?? NULL) ? $state['descriptors'] : [];
    $state_spells = is_array($state['spells'] ?? NULL) ? $state['spells'] : [];

    $abilities = $this->buildAbilityDisplayData($char_data);
    if (is_array($state['abilities'] ?? NULL) && $state['abilities'] !== []) {
      $abilities = $this->buildAbilityDisplayData(['abilities' => $state['abilities']]);
    }

    // Calculate derived stats
    $level = $state_basic_info['level'] ?? $char_data['level'] ?? $record->level ?? 1;
    $con_mod = $abilities['constitution']['modifier'];
    
    $ac_value = $state_defenses['armorClass']
      ?? $char_data['armor_class']
      ?? $hot['armor_class'];
    $ac = is_array($ac_value)
      ? (int) (
          $ac_value['total']
          ?? $ac_value['value']
          ?? $ac_value['base']
          ?? $hot['armor_class']
        )
      : (int) $ac_value;

    $state_hit_points = is_array(
      $state_resources['hitPoints'] ?? NULL
    ) ? $state_resources['hitPoints'] : [];
    $payload_hit_points = is_array(
      $char_data['resources']['hitPoints'] ?? NULL
    ) ? $char_data['resources']['hitPoints'] : (
      is_array($char_data['hit_points'] ?? NULL)
        ? $char_data['hit_points']
        : []
    );
    $hit_points = (
      (int) ($state_hit_points['max'] ?? 0) > 0
      || (int) ($state_hit_points['current'] ?? 0) > 0
    ) ? $state_hit_points : (
      (
        (int) ($payload_hit_points['max'] ?? 0) > 0
        || (int) ($payload_hit_points['current'] ?? 0) > 0
      ) ? $payload_hit_points : []
    );
    $max_hp = (int) (
      $hit_points['max']
      ?? $hot['hp_max']
    );
    $hp_breakdown = [];
    $current_hp = (int) (
      $hit_points['current']
      ?? $hot['hp_current']
    );
    $class_id = strtolower((string) (
      $char_data['basicInfo']['class']
      ?? $char_data['class']
      ?? $record->class
      ?? ''
    ));
    $inventory = is_array($char_data['inventory'] ?? NULL)
      ? $char_data['inventory']
      : [];
    $worn_armor = $inventory['worn']['armor'] ?? NULL;
    $class_armor = (array) (
      CharacterRulesCatalog::CLASSES[$class_id]['armor_proficiency']
      ?? []
    );
    if (!$worn_armor
      && in_array('unarmored', $class_armor, TRUE)) {
      $unarmored_rank = strtolower((string) (
        $char_data['class_proficiencies']['unarmored']
        ?? $char_data['class_proficiencies']['unarmored_defense']
        ?? 'trained'
      ));
      $rank_bonus = match ($unarmored_rank) {
        'expert' => 4,
        'master' => 6,
        'legendary' => 8,
        default => 2,
      };
      $ac = 10
        + (int) $abilities['dexterity']['modifier']
        + (int) $level
        + $rank_bonus;
      $ac_breakdown = [
        ['label' => 'Base', 'value' => 10],
        ['label' => 'Dexterity', 'value' => (int) $abilities['dexterity']['modifier']],
        ['label' => 'Level', 'value' => (int) $level],
        ['label' => ucfirst($unarmored_rank) . ' proficiency bonus', 'value' => $rank_bonus],
      ];
    }
    else {
      $ac_breakdown = [];
    }
    $class_hp = (int) (
      CharacterRulesCatalog::CLASSES[$class_id]['hp'] ?? 0
    );
    $level_hp = max(0, (int) $level)
      * max(0, $class_hp + (int) $con_mod);
    $ancestry_hp = max(0, $max_hp - $level_hp);
    if ($class_hp > 0 && $ancestry_hp > 0) {
      $hp_breakdown = [
        [
          'label' => 'Ancestry',
          'value' => $ancestry_hp,
        ],
        [
          'label' => (string) (
            CharacterRulesCatalog::CLASSES[$class_id]['name']
            ?? ucfirst($class_id)
          ) . ' HP × level',
          'value' => (int) $level * $class_hp,
        ],
        [
          'label' => 'Constitution × level',
          'value' => (int) $level * (int) $con_mod,
        ],
      ];
    }
    
    $prof_bonus = $level + 2;
    $stored_saves = is_array($state['saves'] ?? NULL)
      ? $state['saves']
      : (is_array($char_data['saves'] ?? NULL) ? $char_data['saves'] : []);
    $fortitude = is_array($stored_saves['fortitude'] ?? NULL) ? $stored_saves['fortitude'] : ['modifier' => (int) ($stored_saves['fortitude'] ?? ($con_mod + $prof_bonus))];
    $reflex = is_array($stored_saves['reflex'] ?? NULL) ? $stored_saves['reflex'] : ['modifier' => (int) ($stored_saves['reflex'] ?? ($abilities['dexterity']['modifier'] + $prof_bonus))];
    $will = is_array($stored_saves['will'] ?? NULL) ? $stored_saves['will'] : ['modifier' => (int) ($stored_saves['will'] ?? ($abilities['wisdom']['modifier'] + $prof_bonus))];
    $saves = [
      'Fortitude' => [
        'modifier' => (int) ($fortitude['modifier'] ?? ($con_mod + $prof_bonus)),
        'proficiency' => (string) ($fortitude['proficiency'] ?? 'Trained'),
        'breakdown' => $this->buildModifierBreakdown(
          (int) ($fortitude['modifier'] ?? ($con_mod + $prof_bonus)),
          'Constitution',
          $con_mod,
          (string) ($fortitude['proficiency'] ?? 'Trained'),
          (int) $level
        ),
      ],
      'Reflex' => [
        'modifier' => (int) ($reflex['modifier'] ?? ($abilities['dexterity']['modifier'] + $prof_bonus)),
        'proficiency' => (string) ($reflex['proficiency'] ?? 'Trained'),
        'breakdown' => $this->buildModifierBreakdown(
          (int) ($reflex['modifier'] ?? ($abilities['dexterity']['modifier'] + $prof_bonus)),
          'Dexterity',
          (int) $abilities['dexterity']['modifier'],
          (string) ($reflex['proficiency'] ?? 'Trained'),
          (int) $level
        ),
      ],
      'Will' => [
        'modifier' => (int) ($will['modifier'] ?? ($abilities['wisdom']['modifier'] + $prof_bonus)),
        'proficiency' => (string) ($will['proficiency'] ?? 'Trained'),
        'breakdown' => $this->buildModifierBreakdown(
          (int) ($will['modifier'] ?? ($abilities['wisdom']['modifier'] + $prof_bonus)),
          'Wisdom',
          (int) $abilities['wisdom']['modifier'],
          (string) ($will['proficiency'] ?? 'Trained'),
          (int) $level
        ),
      ],
    ];

    $perception = [
      'modifier' => (int) ($state['perception'] ?? $char_data['perception'] ?? ($abilities['wisdom']['modifier'] + $prof_bonus)),
      'proficiency' => 'Trained',
      'senses' => [],
      'sensory' => is_array($state['sensory'] ?? NULL)
        ? $state['sensory']
        : [],
    ];
    $perception['breakdown'] =
      $this->buildModifierBreakdown(
        (int) $perception['modifier'],
        'Wisdom',
        (int) $abilities['wisdom']['modifier'],
        (string) $perception['proficiency'],
        (int) $level
      );

    // Basic skills (all untrained unless specified)
    $skill_list = [
      'Acrobatics' => 'dexterity',
      'Arcana' => 'intelligence',
      'Athletics' => 'strength',
      'Crafting' => 'intelligence',
      'Deception' => 'charisma',
      'Diplomacy' => 'charisma',
      'Intimidation' => 'charisma',
      'Lore' => 'intelligence',
      'Medicine' => 'wisdom',
      'Nature' => 'wisdom',
      'Occultism' => 'intelligence',
      'Performance' => 'charisma',
      'Religion' => 'wisdom',
      'Society' => 'intelligence',
      'Stealth' => 'dexterity',
      'Survival' => 'wisdom',
      'Thievery' => 'dexterity',
    ];

    $skills = $this->buildSkillsDisplayData(
      $state_skills,
      $abilities,
      $skill_list,
      (int) $level
    );

    $launch_url = Url::fromRoute('dungeoncrawler_content.hexmap_demo')
      ->setOption('query', ['character_id' => $record->id]);
    $tavern_url = NULL;
    if ($campaign_id > 0) {
      $launch_url->setOption('query', [
        'campaign_id' => $campaign_id,
        'character_id' => $record->id,
      ]);
      $tavern_url = Url::fromRoute('dungeoncrawler_content.campaign_tavernentrance', [
        'campaign_id' => $campaign_id,
      ])->toString();
    }

    if ($campaign_id > 0) {
      $back_url = Url::fromRoute('dungeoncrawler_content.characters', ['campaign_id' => $campaign_id]);
    }
    else {
      $back_url = Url::fromRoute('dungeoncrawler_content.campaigns');
    }

    $ancestry_name = is_array($char_data['ancestry'] ?? NULL)
      ? ($char_data['ancestry']['name'] ?? 'Unknown')
      : (CharacterRulesUtility::resolveAncestryCanonicalName((string) ($char_data['ancestry'] ?? '')) ?: $this->humanizeName((string) ($char_data['ancestry'] ?? 'Unknown')));
    $heritage = is_array($char_data['ancestry'] ?? NULL)
      ? ($char_data['ancestry']['heritage'] ?? NULL)
      : (!empty($char_data['heritage']) ? $this->humanizeName((string) $char_data['heritage']) : NULL);
    $size = is_array($char_data['ancestry'] ?? NULL)
      ? ($char_data['ancestry']['size'] ?? 'Medium')
      : ($char_data['size'] ?? 'Medium');
    $base_speed = is_array($char_data['ancestry'] ?? NULL)
      ? ($char_data['ancestry']['speed'] ?? 25)
      : ($char_data['speed'] ?? 25);
    $languages = is_array($char_data['ancestry'] ?? NULL)
      ? ($char_data['ancestry']['languages'] ?? [])
      : ($char_data['languages'] ?? []);

    $class_name = is_array($char_data['class'] ?? NULL)
      ? ($char_data['class']['name'] ?? 'Unknown')
      : $this->humanizeName((string) ($char_data['class'] ?? 'Unknown'));
    $class_subclass = is_array($char_data['class'] ?? NULL)
      ? ($char_data['class']['subclass'] ?? NULL)
      : (!empty($char_data['subclass']) ? $this->humanizeName((string) $char_data['subclass']) : NULL);
    $class_key_ability = is_array($char_data['class'] ?? NULL)
      ? ($char_data['class']['key_ability'] ?? 'STR')
      : strtoupper((string) ($char_data['class_key_ability'] ?? $char_data['spells']['casting_ability'] ?? 'STR'));
    $class_hp_per_level = is_array($char_data['class'] ?? NULL)
      ? ((int) ($char_data['class']['hp_per_level'] ?? 8))
      : 8;

    $condition_effects = $this->extractConditionStatEffects(is_array($char_data['conditions'] ?? NULL) ? $char_data['conditions'] : []);

    $feat_effects = $this->featEffectManager->buildEffectState($char_data, [
      'level' => (int) $level,
      'base_speed' => (int) $base_speed,
      'existing_hp_max' => (int) $max_hp,
    ]);

    $base_perception_modifier = (int) $perception['modifier'];
    $perception_bonus = (int) ($feat_effects['derived_adjustments']['perception_bonus'] ?? 0);
    $initiative_bonus = (int) ($feat_effects['derived_adjustments']['initiative_bonus'] ?? 0);
    $perception['modifier'] += $perception_bonus;
    $perception['senses'] = array_map(static function (array $sense): string {
      return (string) ($sense['name'] ?? '');
    }, $feat_effects['senses'] ?? []);
    $perception['sensory'] = $this->sensoryPerception->actorProfile(
      (string) ($record->instance_id ?? $record->id ?? ''),
      array_replace(
        is_array($state) ? $state : [],
        is_array($char_data) ? $char_data : []
      )
    );

    $base_max_hp = $max_hp;
    $max_hp += (int) ($feat_effects['derived_adjustments']['hp_max_bonus'] ?? 0);
    $ac_base = $ac;
    $ac += (int) ($condition_effects['armor_class']['total'] ?? 0);
    $feat_speed = (int) ($feat_effects['derived_adjustments']['computed_speed'] ?? $base_speed);
    $speed = max(0, $feat_speed + (int) ($condition_effects['speed']['total'] ?? 0));
    $sheet_effect_summary = $this->buildSheetEffectSummary($char_data, $feat_effects, [
      'condition_effects' => $condition_effects,
      'hp_max_base' => $base_max_hp,
      'hp_max_final' => $max_hp,
      'ac_base' => (int) $ac_base,
      'ac_final' => (int) $ac,
      'speed_base' => (int) $base_speed,
      'speed_feat_final' => (int) $feat_speed,
      'speed_final' => (int) $speed,
      'perception_base' => $base_perception_modifier,
      'perception_final' => (int) $perception['modifier'],
      'initiative_base' => $base_perception_modifier,
      'initiative_final' => (int) ($perception['modifier'] + $initiative_bonus),
      'initiative_bonus_total' => $perception_bonus + $initiative_bonus,
    ]);

    // Read inventory data (structured format from Step 7).
    $inventory = $char_data['inventory'] ?? [];
    $inventory_display = $this->buildInventoryDisplayData($inventory);
    $equipment_items = $this->enrichEquipmentItems(
      $inventory_display['items']
    );
    $inv_currency = DowntimeEconomyRules::normalizeCurrencyDenominations(
      is_array($inventory['currency'] ?? NULL) ? $inventory['currency'] : [],
      isset($char_data['gold']) ? (float) $char_data['gold'] : 15.0
    );
    $equipment_gold = DowntimeEconomyRules::currencyDenominationsToGoldValue($inv_currency);

    $portrait_url = $this->resolveCampaignCharacterPortraitUrl(
      (int) $record->id,
      $campaign_id,
      (string) ($record->portrait ?? ''),
      (string) ($record->instance_id ?? '')
    );
    $portrait_rows = $this->imageRepository->loadImagesForObject(
      'dc_campaign_characters',
      (string) $record->id,
      $campaign_id > 0 ? $campaign_id : NULL,
      'portrait',
      'original',
    );
    if ($portrait_rows === []) {
      $portrait_rows = $this->imageRepository->loadImagesForObject(
        'dc_campaign_characters',
        (string) $record->id,
        NULL,
        'portrait',
        'original',
      );
    }
    $portrait_versions = array_values(array_map(
      fn(array $row): array => [
        'version_number' => (int) ($row['version_number'] ?? 1),
        'is_primary' => !empty($row['is_primary']),
        'url' => (string) ($this->imageRepository->resolveClientUrl($row) ?? ''),
      ],
      $portrait_rows,
    ));
    $portrait_versions = array_values(array_filter(
      $portrait_versions,
      static fn(array $version): bool => $version['url'] !== '',
    ));

    $alignment = (string) ($state_basic_info['alignment'] ?? $char_data['alignment'] ?? '');
    $deity = (string) ($state_basic_info['deity'] ?? $char_data['deity'] ?? '');
    $appearance = (string) ($state_basic_info['appearance'] ?? $state_descriptors['appearance'] ?? $char_data['appearance'] ?? '');
    $personality_text = (string) ($state_basic_info['personality'] ?? $state_descriptors['personality'] ?? $char_data['personality'] ?? '');
    $backstory = (string) ($state_basic_info['backstory'] ?? $char_data['backstory'] ?? '');
    $state_profile = is_array($state['profile'] ?? NULL) ? $state['profile'] : [];
    $char_profile = is_array($char_data['profile'] ?? NULL) ? $char_data['profile'] : [];
    $profile = $state_profile !== [] ? $state_profile : $char_profile;
    $profile_sheet = is_array($profile['character_sheet'] ?? NULL) ? $profile['character_sheet'] : [];
    $attitude = (string) ($state_descriptors['attitude'] ?? $profile['attitude'] ?? $char_data['attitude'] ?? '');
    $motivations = (string) ($state_descriptors['motivations'] ?? $profile['motivations'] ?? $char_data['motivations'] ?? '');
    $goals = $this->normalizePersonalityGoals($state['goals'] ?? ($char_data['goals'] ?? []));
    $psychology_dimensions = $this->buildPsychologyDimensions(is_array($profile['personality_axes'] ?? NULL) ? $profile['personality_axes'] : []);
    $psychology_traits = is_array($profile['personality_traits'] ?? NULL)
      ? array_values($profile['personality_traits'])
      : (is_array($char_data['personality_traits'] ?? NULL) ? array_values($char_data['personality_traits']) : []);
    $psychology_fears = trim((string) ($profile['fears'] ?? $char_data['fears'] ?? ''));
    $psychology_bonds = trim((string) ($profile['bonds'] ?? $char_data['bonds'] ?? ''));
    $actor_description = trim((string) ($state['description'] ?? $char_data['description'] ?? $profile_sheet['description'] ?? ''));
    $actor_role = trim((string) ($profile['role'] ?? $state['role'] ?? $char_data['role'] ?? $record->role ?? ''));
    $default_location = is_array($state['location'] ?? NULL) ? $state['location'] : [];
    $effective_campaign_id = max(
      (int) ($campaign_id ?? 0),
      (int) ($record->campaign_id ?? 0)
    );
    $location_ref = trim((string) (
      $default_location['ref'] ?? ''
    ));
    $location_label = '';
    if ($effective_campaign_id > 0 && $location_ref !== '') {
      $location_label = (string) $this->database
        ->select('dc_campaign_districts', 'r')
        ->fields('r', ['name'])
        ->condition('campaign_id', $effective_campaign_id)
        ->condition('room_id', $location_ref)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      if ($location_label === '') {
        $location_label = $this->humanizeName($location_ref);
      }
    }
    $quest_payload = $campaign_id > 0
      ? $this->buildCampaignQuestPayload(
        $campaign_id,
        (int) $record->id,
        $default_location['ref'] ?? NULL
      )
      : (is_array($state['quests'] ?? NULL) ? $state['quests'] : []);
    $gm_summary = $this->characterCreationGm
      ? $this->characterCreationGm->buildSummary($char_data)
      : [];
    $gm_history = $this->characterCreationGm
      ? $this->characterCreationGm->getChatHistory($char_data)
      : [];

    $type = (string) ($state['type'] ?? $record->type ?? 'pc');
    $relationship_source_type = $type === 'pc' ? 'campaign_character' : 'campaign_npc';
    $relationship_source_id = trim((string) ($state['instanceId'] ?? $record->instance_id ?? ''));
    $relationships_outgoing = [];
    $relationships_incoming = [];
    if ($campaign_id > 0 && $relationship_source_id !== '' && $this->relationshipManager->isRelationshipStorageReady()) {
      $relationships_outgoing = $this->relationshipManager->listEntityRelationships($campaign_id, $relationship_source_type, $relationship_source_id);
      $relationships_incoming = $this->relationshipManager->listIncomingEntityRelationships($campaign_id, $relationship_source_type, $relationship_source_id);
      $relationships = $this->buildSheetRelationshipRows(
        $relationships_outgoing,
        $relationships_incoming
      );
      $relationships_outgoing = $this->appendNamedCampaignActorRelationships(
        $relationships['outgoing'],
        $campaign_id,
        (int) $record->id
      );
      $relationships_outgoing = $this->appendSheetDeityRelationship(
        $relationships_outgoing,
        $deity
      );
      $relationships_incoming = $relationships['incoming'];
    }

    if ($campaign_id > 0 && $type !== 'pc' && $relationship_source_id !== '' && $this->npcPsychologyService) {
      $npc_profile = $this->npcPsychologyService->loadProfile($campaign_id, $relationship_source_id);
      if (is_array($npc_profile)) {
        $attitude = (string) ($npc_profile['attitude'] ?? $attitude);
        $motivations = (string) ($npc_profile['motivations'] ?? $motivations);
        if ($psychology_dimensions === []) {
          $psychology_dimensions = $this->buildPsychologyDimensions(is_array($npc_profile['personality_axes'] ?? NULL) ? $npc_profile['personality_axes'] : []);
        }
        if ($psychology_traits === []) {
          $psychology_traits = is_array($npc_profile['personality_traits'] ?? NULL) ? array_values($npc_profile['personality_traits']) : [];
        }
        if ($psychology_fears === '') {
          $psychology_fears = trim((string) ($npc_profile['fears'] ?? ''));
        }
        if ($psychology_bonds === '') {
          $psychology_bonds = trim((string) ($npc_profile['bonds'] ?? ''));
        }
        $sheet = is_array($npc_profile['character_sheet'] ?? NULL) ? $npc_profile['character_sheet'] : [];
        if ($appearance === '') {
          $appearance = (string) ($sheet['appearance'] ?? '');
        }
        if ($personality_text === '') {
          $personality_text = (string) ($sheet['personality'] ?? '');
        }
        if ($personality_text === '' && $psychology_traits !== []) {
          $personality_text = implode('; ', $psychology_traits);
        }
        if ($backstory === '') {
          $backstory = (string) ($sheet['backstory'] ?? '');
        }
        if ($goals === []) {
          $goals = $this->normalizePersonalityGoals($sheet['goals'] ?? []);
        }
      }
    }

    $setup_query = ['character_id' => (int) $record->id];
    if ((int) ($record->campaign_id ?? 0) > 0) {
      $setup_query['campaign_id'] = (int) $record->campaign_id;
    }

    $continue_query = $setup_query;
    $continue_query['step'] = max(1, (int) ($char_data['step'] ?? 1));

    $state_attacks = is_array($state['attacks'] ?? NULL) ? $state['attacks'] : [];
    $attack_groups = $this->normalizeAttackCollections(
      $state_attacks,
      $char_data
    );
    if ($attack_groups['melee'] === [] && $attack_groups['ranged'] === []) {
      $attack_groups = $this->normalizeAttackCollections(
        is_array($char_data['attacks'] ?? NULL)
          ? $char_data['attacks']
          : [],
        $char_data
      );
    }
    $attack_groups['melee'] = array_values(array_filter(
      $attack_groups['melee'],
      static fn(array $attack): bool => strcasecmp(
        (string) ($attack['name'] ?? ''),
        'Arcane Dart'
      ) !== 0
    ));
    $attack_groups['ranged'] = array_values(array_filter(
      $attack_groups['ranged'],
      static fn(array $attack): bool => strcasecmp(
        (string) ($attack['name'] ?? ''),
        'Arcane Dart'
      ) !== 0
    ));
    $melee_attacks = $attack_groups['melee'];
    $ranged_attacks = $attack_groups['ranged'];
    $spell_source_data = $char_data;
    if ($state_spells !== []) {
      $spell_source_data['spells'] = $state_spells;
    }
    if (is_array($state_resources ?? NULL) && $state_resources !== []) {
      $spell_source_data['resources'] = $state_resources;
    }
    $spells_display = $this->buildSpellsDisplayData(
      $spell_source_data,
      $feat_effects
    );
    $spell_attacks = $this->buildAttackCapableSpellEntries(
      $spell_source_data,
      $spells_display,
      $char_data,
      (int) $level
    );
    $attack_groups['ranged'] = array_values(array_filter(
      array_merge(
        $attack_groups['ranged'],
        $spell_attacks
      ),
      'is_array'
    ));
    $melee_attacks = $attack_groups['melee'];
    $ranged_attacks = $attack_groups['ranged'];
    $display_feats = is_array($state_features['feats'] ?? NULL) && $state_features['feats'] !== []
      ? $state_features['feats']
      : (is_array($char_data['feats'] ?? NULL) ? $char_data['feats'] : []);
    $display_feats = $this->enrichFeatDisplayData($display_feats);
    $build_choice_data = $char_data;
    $source_character_id = (int) ($record->source_character_id ?? 0);
    if ($source_character_id > 0 && $source_character_id !== (int) $record->id) {
      $source_record = $this->characterRepository->loadCharacter(
        $source_character_id
      );
      if ($source_record) {
        $source_data = $this->characterCanonicalizer->canonicalizeCharacterData(
          $this->characterRepository->getCharacterData($source_record)
        );
        $build_choice_data = array_replace_recursive(
          $char_data,
          is_array($source_data) ? $source_data : []
        );
      }
    }
    $choice_features = is_array(
      $build_choice_data['features'] ?? NULL
    ) ? $build_choice_data['features'] : [];
    $choice_feats = is_array($choice_features['feats'] ?? NULL)
      ? $choice_features['feats']
      : $display_feats;
    $wizard_state = is_array($build_choice_data['wizard_state'] ?? NULL)
      ? $build_choice_data['wizard_state']
      : [];

    $effective_campaign_id = $campaign_id > 0 ? $campaign_id : (int) ($record->campaign_id ?? 0);

    $build = [
      '#theme' => 'character_sheet',
      '#character' => [
        'id' => $record->id,
        'uuid' => $record->uuid,
        'name' => $char_data['name'] ?? $record->name,
        'level' => $level,
        'xp' => (int) ($record->experience_points ?? $char_data['experience_points'] ?? 0),
        'hero_points' => $char_data['hero_points'] ?? 1,
        'status' => $record->status ? 'active' : 'incomplete',
        'portrait' => $portrait_url,
        'portrait_versions' => $portrait_versions,
        'step' => $char_data['step'] ?? 1,
      ],
      '#char_data' => $char_data,
      '#ancestry' => [
        'name' => $ancestry_name,
        'heritage' => $heritage,
        'size' => $size,
        'speed' => (int) $base_speed,
        'languages' => $languages,
        'traits' => $state_traits,
      ],
      '#background' => [
        'name' => !empty($char_data['background']) ? $this->humanizeName((string) $char_data['background']) : 'Unknown',
      ],
      '#class_data' => [
        'name' => $class_name,
        'subclass' => $class_subclass,
        'key_ability' => $class_key_ability,
        'hp_per_level' => $class_hp_per_level,
        'class_features' => is_array($state_features['classFeatures'] ?? NULL) ? $state_features['classFeatures'] : [],
        'class_feats' => is_array($state_features['feats'] ?? NULL) ? $state_features['feats'] : [],
      ],
      '#build_choices' => [
        'class_name' => $class_name,
        'subclass_label' => (string) (
          $build_choice_data['subclass']
          ?? $class_subclass
          ?? ''
        ),
        'school' => (string) (
          $wizard_state['school']
          ?? $build_choice_data['arcane_school']
          ?? $build_choice_data['subclass']
          ?? $class_subclass
          ?? ''
        ),
        'thesis' => (string) (
          $wizard_state['arcane_thesis']
          ?? $build_choice_data['arcane_thesis']
          ?? ''
        ),
        'bond' => (string) (
          $wizard_state['arcane_bond']
          ?? $build_choice_data['arcane_bond']
          ?? ''
        ),
        'feats' => array_values(array_filter(array_map(
          static fn(array $feat): string => (string) (
            $feat['name'] ?? $feat['id'] ?? ''
          ),
          array_filter($choice_feats, 'is_array')
        ))),
      ],
      '#abilities' => $abilities,
      '#hp' => [
        'max' => $max_hp,
        'current' => $current_hp,
        'temporary' => (int) ($hit_points['temp'] ?? 0),
        'breakdown' => $hp_breakdown,
      ],
      '#ac' => $ac,
      '#ac_breakdown' => $ac_breakdown,
      '#saves' => $saves,
      '#perception' => $perception,
      '#skills' => $skills,
      '#melee_attacks' => $melee_attacks,
      '#ranged_attacks' => $ranged_attacks,
      '#equipment' => [
        'gold' => $equipment_gold,
        'items' => $equipment_items,
        'currency' => $inv_currency,
        'bulk' => [
          'current' => (float) (
            $inventory['totalBulk'] ?? 0
          ),
          'max' => (float) (
            $inventory['bulkMax']
            ?? $inventory['bulk_max']
            ?? 5
          ),
        ],
        'worn' => (array) (
          $inventory['worn'] ?? []
        ),
        'slots' => $inventory_display['slots'],
        'slot_framework' => $inventory_display['slot_framework'],
      ],
      '#followers' => $this->buildFollowerDisplayData(
        $char_data,
        (int) $record->id,
        $campaign_id
      ),
      '#feats' => $display_feats,
      '#spells' => $spells_display,
      '#conditions' => $state_conditions !== [] ? $state_conditions : ($char_data['conditions'] ?? []),
      '#feat_effects' => $feat_effects,
      '#sheet_effect_summary' => $sheet_effect_summary,
      '#personality' => [
        'alignment' => $alignment,
        'deity' => $deity,
        'age' => $state_basic_info['age'] ?? $char_data['age'] ?? NULL,
        'gender' => $char_data['gender'] ?? NULL,
        'appearance' => $appearance,
        'personality' => $personality_text,
        'backstory' => $backstory,
        'attitude' => $attitude,
        'motivations' => $motivations,
        'goals' => $goals,
        'traits' => is_array($char_data['personality']['traits'] ?? NULL) ? $char_data['personality']['traits'] : [],
        'catchphrases' => is_array($char_data['personality']['catchphrases'] ?? NULL) ? $char_data['personality']['catchphrases'] : [],
      ],
      '#psychology_dimensions' => $psychology_dimensions,
      '#psychology_profile' => [
        'traits' => $psychology_traits,
        'fears' => $psychology_fears,
        'bonds' => $psychology_bonds,
      ],
      '#quest_payload' => $quest_payload,
      '#gm_summary' => $gm_summary,
      '#gm_history' => $gm_history,
      '#actor_meta' => [
        'role' => $actor_role,
        'description' => $actor_description,
        'default_location' => $default_location,
        'location_label' => $location_label,
      ],
      '#npc_data' => $type === 'pc' ? NULL : (is_array($state['npcDefinition'] ?? NULL) ? $state['npcDefinition'] : NULL),
      '#relationships' => [
        'outgoing' => $relationships_outgoing,
        'incoming' => $relationships_incoming,
      ],
      '#relationship_graph' => $this->buildSheetRelationshipGraph(
        $record,
        $portrait_url,
        $relationships_outgoing,
        $relationships_incoming
      ),
      '#story_ties' => $this->storyTies($campaign_id),
      '#actor_identity' => [
        'type' => $type,
        'role' => (string) ($record->role ?? ''),
        'lifecycle_state' => (string) ($record->lifecycle_state ?? ''),
        'campaign_id' => (int) ($record->campaign_id ?? 0),
        'character_id' => (int) ($record->id ?? 0),
        'source_character_id' => (int) ($record->source_character_id ?? 0),
        'instance_id' => (string) ($state['instanceId'] ?? $record->instance_id ?? ''),
      ],
      '#actor_state' => [
        'basic_info' => $state_basic_info,
        'resources' => $state_resources,
        'defenses' => $state_defenses,
        'skills' => $state_skills,
        'features' => $state_features,
        'descriptors' => $state_descriptors,
      ],
      '#actor_contract' => $this->buildActorContractCoverage(
        $type,
        $state,
        $char_data,
        $relationships_outgoing,
        $relationships_incoming
      ),
      '#raw_json' => json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
      '#state_json' => json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
      '#portrait_upload_form' => $this->formBuilder()->getForm(CharacterPortraitUploadForm::class, (int) $record->id, $campaign_id),
      '#portrait_regenerate_form' => $this->formBuilder()->getForm(CharacterPortraitRegenerateForm::class, (int) $record->id, $campaign_id),
      '#edit_url' => Url::fromRoute('dungeoncrawler_content.character_setup', [], ['query' => $setup_query])->toString(),
      '#continue_url' => Url::fromRoute('dungeoncrawler_content.character_setup', [], ['query' => $continue_query])->toString(),
      '#archive_url' => Url::fromRoute('dungeoncrawler_content.character_archive', ['character_id' => $record->id])->toString(),
      '#launch_url' => $launch_url->toString(),
      '#tavern_url' => $tavern_url,
      '#campaign_id' => $campaign_id,
      '#effective_campaign_id' => $effective_campaign_id,
      '#back_url' => $back_url->toString(),
      '#attached' => [
        'library' => [
          'dungeoncrawler_content/character-sheet',
          'dungeoncrawler_content/character-creation-gm-chat',
        ],
        'drupalSettings' => [
          'dungeoncrawlerCharacterSheet' => [
            'csrfToken' => \Drupal::service('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
          ],
          'dungeoncrawlerCharacterGm' => [
            'endpointTemplate' => Url::fromRoute(
              'dungeoncrawler_content.api.character_creation_gm',
              ['draft_id' => '0']
            )->toString(),
            'createEndpoint' => Url::fromRoute(
              'dungeoncrawler_content.api.character_creation_draft'
            )->toString(),
            'referenceEndpoint' => Url::fromRoute(
              'dungeoncrawler_content.api.character_creation_reference'
            )->toString(),
            'characterId' => (int) $record->id,
            'campaignId' => $campaign_id,
            'csrfToken' => \Drupal::service('csrf_token')
              ->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
            'history' => $gm_history,
            'summary' => $gm_summary,
            'shellMode' => 'character_sheet',
          ],
        ],
      ],
      '#cache' => [
        'max-age' => 0,
      ],
    ];

    return $build;
  }

  /**
   * Build the sheet's quest list from the campaign runtime character.
   */
  private function buildCampaignQuestPayload(
    int $campaign_id,
    int $runtime_character_id,
    ?string $location_id
  ): array {
    if (!$this->questTracker || !$this->questGenerator) {
      throw new \LogicException(
        'Quest services are required for campaign character sheets.'
      );
    }

    $tracking = $this->questTracker->getCharacterQuestTracking(
      $campaign_id,
      $runtime_character_id
    );
    $active = [];
    $offers = [];
    $leads = [];
    $completed = [];
    foreach ($tracking as $row) {
      if (!is_array($row)) {
        continue;
      }
      $status = strtolower(trim((string) ($row['status'] ?? '')));
      if (!empty($row['completed_at']) || $status === 'completed') {
        $completed[] = $row;
      }
      elseif (in_array($status, ['active', 'ready_for_turn_in'], TRUE)) {
        $active[] = $row;
      }
      elseif ($status === 'offered') {
        $offers[] = $row;
      }
      elseif ($status === 'lead') {
        $leads[] = $row;
      }
    }

    $summary = $this->questGenerator->buildQuestSummaryPayload(
      $location_id,
      $active,
      $offers,
      $leads,
      $campaign_id,
      $completed
    );
    $quests = [];
    foreach (['active', 'offers', 'leads', 'completed'] as $bucket) {
      foreach ((array) ($summary[$bucket] ?? []) as $entry) {
        if (!is_array($entry)) {
          continue;
        }
        $phase = max(1, (int) ($entry['current_phase'] ?? 1));
        $entry['objectives'] = $this->resolveQuestSheetObjectives(
          is_array($entry['objective_states'] ?? NULL)
            ? $entry['objective_states']
            : [],
          $phase
        );
        if ($entry['objectives'] === []) {
          $entry['objectives'] = $this->resolveQuestSheetObjectives(
            is_array($entry['generated_objectives'] ?? NULL)
              ? $entry['generated_objectives']
              : [],
            $phase
          );
        }
        $quest_data = is_array($entry['quest_data'] ?? NULL)
          ? $entry['quest_data']
          : [];
        $entry['description'] = (string) (
          $entry['description']
          ?? $quest_data['description']
          ?? ''
        );
        $quests[] = $entry;
      }
    }

    return $quests;
  }

  /**
   * Select the current phase's objectives for the character sheet.
   */
  private function resolveQuestSheetObjectives(
    array $phases,
    int $current_phase
  ): array {
    foreach ($phases as $index => $phase) {
      if (!is_array($phase)) {
        continue;
      }
      $phase_number = (int) (
        $phase['phase']
        ?? $phase['phase_number']
        ?? ($index + 1)
      );
      if ($phase_number === $current_phase
        && is_array($phase['objectives'] ?? NULL)) {
        return array_values(array_filter(
          $phase['objectives'],
          'is_array'
        ));
      }
    }
    return [];
  }

  /**
   * Renders character sheet markup only for iframe embedding (no site chrome).
   */
  public function viewCharacterEmbed(int $character_id): Response {
    $build = $this->viewCharacter($character_id);
    if (is_array($build)) {
      $build['#embed_mode'] = TRUE;
      unset($build['#attached']);
    }

    $sheet_markup = (string) \Drupal::service('renderer')->renderRoot($build);
    $module_path = '/' . \Drupal::service('extension.list.module')->getPath('dungeoncrawler_content');
    $css_url = $module_path . '/css/character-sheet.css';
    $js_url = $module_path . '/js/character-sheet.js';

    $html = '<!doctype html><html lang="en"><head>'
      . '<meta charset="utf-8">'
      . '<meta name="viewport" content="width=device-width, initial-scale=1">'
      . '<link rel="stylesheet" href="' . $css_url . '">'
      . '<style>html,body{margin:0;padding:0;background:#0f172a;} .dc-character-sheet{margin:0;padding:16px;}</style>'
      . '</head><body>' . $sheet_markup
      . '<script src="' . $js_url . '"></script>'
      . '</body></html>';

    return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
  }

  /**
   * Shows an actor that so far exists only as a spec in a storyline draft.
   *
   * Shows the planned details and, for editable drafts, a creation action.
   */
  private function buildStorylineDraftActorPage(string $draft_id, string $actor_id): array {
    try {
      $draft = \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts')->getDraftForViewing($draft_id);
    }
    catch (\OutOfBoundsException) {
      throw new NotFoundHttpException();
    }
    $spec = NULL;
    foreach ($draft['payload']['objects']['actors']['generation_specs'] ?? [] as $candidate) {
      if (is_array($candidate) && (string) ($candidate['actor_id'] ?? '') === $actor_id) {
        $spec = $candidate;
        break;
      }
    }
    if ($spec === NULL) {
      throw new NotFoundHttpException();
    }
    $rows = [];
    foreach ($spec as $key => $value) {
      if (is_scalar($value) && trim((string) $value) !== '') {
        $rows[] = [ucfirst(str_replace('_', ' ', (string) $key)), (string) $value];
      }
    }
    $builder = \Drupal\Core\Url::fromRoute('dungeoncrawler_content.gm_storyline_builder', [], ['query' => ['draft_id' => $draft['draft_id']]]);

    $page = [
      '#type' => 'container',
      '#attributes' => ['class' => ['dc-character-sheet', 'dc-planned-actor']],
      '#attached' => ['library' => ['dungeoncrawler_content/character-sheet']],
      '#cache' => ['max-age' => 0],
      'title' => ['#markup' => '<h1>' . \Drupal\Component\Utility\Html::escape((string) ($spec['display_name'] ?? $actor_id)) . '</h1>'],
      'status' => [
        '#markup' => '<p><strong>' . $this->t('Not created yet.') . '</strong> '
          . $this->t('This actor is planned in a storyline draft and has no character sheet. Create the actor here or ask the Storyline GM to build its character sheet. Publishing the storyline does not create it.') . '</p>',
      ],
      'spec' => ['#type' => 'table', '#header' => [$this->t('Planned'), $this->t('Value')], '#rows' => $rows],
      'back' => ['#type' => 'link', '#title' => $this->t('Back to the storyline draft'), '#url' => $builder],
    ];
    if ($draft['can_edit']) {
      $page['create_actor'] = \Drupal::formBuilder()->getForm(
        \Drupal\dungeoncrawler_content\Form\StorylineActorCreateForm::class,
        (string) $draft['draft_id'],
        $actor_id,
      );
    }
    return $page;
  }

  /**
   * A cast member's ties in the storyline draft the page was opened from.
   */
  private function storyTies(int $campaign_id): ?array {
    $draft_id = trim((string) \Drupal::request()->query->get('draft_id', ''));
    $actor_id = (string) \Drupal::routeMatch()->getParameter('actor_id');
    if ($campaign_id > 0 || $draft_id === '' || $actor_id === '') {
      return NULL;
    }
    try {
      return \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts')->actorStoryTies($draft_id, $actor_id);
    }
    catch (\OutOfBoundsException) {
      throw new NotFoundHttpException();
    }
  }

  /**
   * Renders a full character sheet for runtime/canonical/storyline actor refs.
   */
  public function viewRuntimeActor(string $actor_id): array {
    $campaign_id = (int) (\Drupal::request()->query->get('campaign_id') ?? 0);
    $is_admin = $this->currentUser()->hasPermission('administer site configuration');

    if ($campaign_id > 0 && !$is_admin) {
      $campaign_authorization = \Drupal::service('dungeoncrawler_content.campaign_authorization');
      if (!$campaign_authorization->canAccessCampaign($campaign_id, (int) $this->currentUser()->id())) {
        throw new AccessDeniedHttpException();
      }
    }

    $record = $this->characterRepository->loadActorBySlugOrId($actor_id, $campaign_id);
    if ($record) {
      $is_owner = $this->characterRepository->isOwner($record);
      $is_campaign_owner = $campaign_id > 0 ? $this->isCampaignOwner($campaign_id) : FALSE;
      if (!$is_admin && !$is_owner && !$is_campaign_owner && $campaign_id <= 0) {
        throw new AccessDeniedHttpException();
      }
      $sheet = $this->buildCharacterSheetRenderArray($record, $campaign_id);
      // Outside a campaign, a library actor is an object being authored:
      // its sheet sits in the Definition Editor's page.
      return $campaign_id <= 0 ? $this->inActorEditorPage($sheet, $actor_id, $record) : $sheet;
    }

    $draft_id = trim((string) \Drupal::request()->query->get('draft_id', ''));
    if ($draft_id !== '' && $campaign_id <= 0) {
      $storyline_drafts = \Drupal::service('dungeoncrawler_content.storyline_authoring_drafts');
      return StorylineReviewPage::wrap(
        $this->buildStorylineDraftActorPage($draft_id, $actor_id),
        $storyline_drafts->getDraftForViewing($draft_id),
        'actors',
      );
    }

    $descriptor = NULL;
    if ($campaign_id > 0) {
      $descriptor = $this->resolveRuntimeActorDescriptor($campaign_id, $actor_id);
    }
    elseif ($is_admin) {
      $descriptor = $this->resolveCanonicalActorDescriptor($actor_id);
    }
    else {
      throw new AccessDeniedHttpException();
    }

    if (!$descriptor) {
      throw new NotFoundHttpException();
    }

    $name = (string) ($descriptor['display_name'] ?? 'Actor');
    $actor_kind = (string) ($descriptor['actor_kind'] ?? 'actor');
    $team = (string) ($descriptor['team'] ?? 'neutral');
    $room_id = (string) ($descriptor['room_id'] ?? '');
    $initiative = $descriptor['initiative'] ?? NULL;
    $sheet_meta = [
      'actor_id' => (string) ($descriptor['actor_id'] ?? $actor_id),
      'entity_ref' => (string) ($descriptor['entity_ref'] ?? ''),
      'campaign_character_id' => (int) ($descriptor['campaign_character_id'] ?? 0),
      'character_id' => (int) ($descriptor['character_id'] ?? 0),
      'type' => (string) ($descriptor['type'] ?? ''),
    ];

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['dc-character-sheet']],
      'title' => [
        '#markup' => '<h1>' . $this->t('@name', ['@name' => $name]) . '</h1>',
      ],
      'subtitle' => [
        '#markup' => '<p><strong>' . $this->t('Kind') . ':</strong> '
          . $this->t('@kind', ['@kind' => $actor_kind])
          . ' · <strong>' . $this->t('Team') . ':</strong> '
          . $this->t('@team', ['@team' => $team])
          . ($room_id !== '' ? ' · <strong>' . $this->t('Room') . ':</strong> ' . $this->t('@room', ['@room' => $room_id]) : '')
          . '</p>',
      ],
      'initiative' => [
        '#markup' => is_numeric($initiative)
          ? '<p><strong>' . $this->t('Initiative') . ':</strong> ' . (int) $initiative . '</p>'
          : '',
      ],
      'meta' => [
        '#markup' => '<pre style="white-space:pre-wrap;">' . json_encode($sheet_meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . '</pre>',
      ],
    ];
  }

  /**
   * Places a library actor's sheet in the Definition Editor page.
   *
   * A character that is not an actor definition (a player's own character)
   * keeps its plain sheet.
   */
  private function inActorEditorPage(array $sheet, string $actor_id, object $record): array {
    $record = (array) $record;
    $definitions = \Drupal::service('dungeoncrawler_content.canonical_definitions');
    $definition_id = (string) ($record['instance_id'] ?? $actor_id);
    try {
      $definitions->definitionPayload('actor', $definition_id);
    }
    catch (\OutOfBoundsException) {
      return $sheet;
    }
    $data = json_decode((string) ($record['character_data'] ?? ''), TRUE) ?: [];
    $facts_sheet = [
      'ancestry' => trim((string) ($record['ancestry'] ?? '')) ?: (is_string($data['ancestry'] ?? NULL) ? $data['ancestry'] : ''),
      'class' => trim((string) ($record['class'] ?? '')) ?: (is_string($data['class'] ?? NULL) ? $data['class'] : ''),
      'alignment' => (string) ($data['alignment'] ?? ''),
    ];
    $library = \Drupal::service('dungeoncrawler_content.institution_library');
    $memberships = $library->characterMemberships($data);
    $person = InstitutionLibraryService::isSocialActor($facts_sheet);
    $gaps = $person ? InstitutionLibraryService::criticalTieGaps($facts_sheet, array_column($memberships, 'domain')) : [];
    $or_none = fn(string $value): string => $value !== '' ? $value : (string) $this->t('not set');
    $page = DefinitionEditorPage::wrap(
      $definitions,
      (string) ($record['name'] ?? $actor_id),
      'actor',
      [
        ['label' => $this->t('Level'), 'value' => (string) (int) ($record['level'] ?? 0)],
        ['label' => $this->t('Class'), 'value' => $or_none($facts_sheet['class'])],
        ['label' => $this->t('Ancestry'), 'value' => $or_none($facts_sheet['ancestry'])],
        ['label' => $this->t('Alignment'), 'value' => $or_none($facts_sheet['alignment'])],
        ['label' => $this->t('Institutions'), 'value' => (string) count($memberships)],
        ['label' => $this->t('Critical ties'), 'value' => (string) (!$person ? $this->t('not a person') : ($gaps === [] ? $this->t('complete') : $this->t('incomplete')))],
      ],
      NULL,
      array_map(fn(string $gap): string => (string) $this->t('A @gap for this actor', ['@gap' => $gap]), $gaps),
      [
        ['label' => $this->t('Definition fields'), 'url' => Url::fromRoute('dungeoncrawler_content.definition_edit_form', ['family' => 'actor', 'definition_id' => $definition_id])->toString()],
        ['label' => $this->t('All actors'), 'url' => Url::fromRoute('dungeoncrawler_content.definition_family', ['family' => 'actor'])->toString()],
      ],
    );
    return [
      '#prefix' => Markup::create($page['prefix']),
      '#suffix' => Markup::create($page['suffix']),
      '#attached' => [
        'library' => ['dungeoncrawler_content/definition-editor'],
        'drupalSettings' => [
          'dungeoncrawlerContent' => [
            'definitionEditor' => [
              'gmUrl' => Url::fromRoute('dungeoncrawler_content.definition_editor_gm_describe')->toString(),
              'csrfToken' => \Drupal::service('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
              'scope' => ['family' => 'actor', 'definition_id' => $definition_id],
            ],
          ],
        ],
      ],
      'sheet' => $sheet,
    ];
  }

  /**
   * Resolve a runtime actor descriptor from campaign dungeon state.
   *
   * @return array<string,mixed>|null
   */
  protected function resolveRuntimeActorDescriptor(int $campaign_id, string $actor_id): ?array {
    $normalized_actor_id = trim($actor_id);
    if ($normalized_actor_id === '') {
      return NULL;
    }

    $row = $this->database->select('dc_campaign_maps', 'd')
      ->fields('d', ['dungeon_data'])
      ->condition('campaign_id', $campaign_id)
      ->orderBy('updated', 'DESC')
      ->orderBy('id', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    $dungeon_data = is_array($row)
      ? json_decode((string) ($row['dungeon_data'] ?? '{}'), TRUE)
      : [];
    $entities = is_array($dungeon_data['entities'] ?? NULL) ? $dungeon_data['entities'] : [];

    foreach ($entities as $entity) {
      if (!is_array($entity)) {
        continue;
      }
      $metadata = is_array($entity['state']['metadata'] ?? NULL) ? $entity['state']['metadata'] : [];
      $runtime_id = trim((string) ($entity['entity_instance_id'] ?? $entity['instance_id'] ?? $entity['id'] ?? ''));
      $campaign_character_id = (int) ($metadata['campaign_character_id'] ?? 0);
      $character_id = (int) ($metadata['character_id'] ?? $entity['character_id'] ?? 0);
      $content_id = trim((string) ($entity['entity_ref']['content_id'] ?? ''));
      $candidate_actor_ids = array_filter([
        $runtime_id !== '' ? 'runtime:' . $runtime_id : '',
        $campaign_character_id > 0 ? 'campaign-character:' . $campaign_character_id : '',
        $character_id > 0 ? 'character:' . $character_id : '',
        $content_id !== '' ? 'content:' . $content_id : '',
        $content_id,
        $runtime_id,
      ]);
      if (!in_array($normalized_actor_id, $candidate_actor_ids, TRUE)) {
        continue;
      }
      $placement = is_array($entity['placement'] ?? NULL) ? $entity['placement'] : [];
      return [
        'actor_id' => $normalized_actor_id,
        'entity_ref' => $runtime_id,
        'campaign_character_id' => $campaign_character_id,
        'character_id' => $character_id,
        'display_name' => (string) ($metadata['display_name'] ?? $metadata['name'] ?? $runtime_id),
        'actor_kind' => (string) ($entity['entity_type'] ?? 'actor'),
        'type' => (string) ($entity['entity_type'] ?? 'actor'),
        'team' => (string) ($metadata['team'] ?? 'neutral'),
        'room_id' => (string) ($placement['room_id'] ?? ''),
        'initiative' => is_numeric($metadata['initiative'] ?? NULL) ? (int) $metadata['initiative'] : NULL,
      ];
    }

    return NULL;
  }

  /**
   * Resolve a canonical actor descriptor for admin-only actor-sheet access.
   *
   * @return array<string,mixed>|null
   */
  protected function resolveCanonicalActorDescriptor(string $actor_id): ?array {
    $normalized_actor_id = trim($actor_id);
    if ($normalized_actor_id === '') {
      return NULL;
    }
    if (str_starts_with($normalized_actor_id, 'content:')) {
      $normalized_actor_id = substr($normalized_actor_id, strlen('content:'));
    }
    if ($normalized_actor_id === '') {
      return NULL;
    }

    try {
      $entry = \Drupal::service('dungeoncrawler_content.canonical_definitions')->loadCanonicalEntry('actor', $normalized_actor_id);
    }
    catch (\OutOfBoundsException) {
      return NULL;
    }

    return [
      'actor_id' => $normalized_actor_id,
      'entity_ref' => '',
      'campaign_character_id' => 0,
      'character_id' => 0,
      'display_name' => $entry['name'],
      'actor_kind' => $entry['category'],
      'type' => $entry['category'],
      'team' => (string) ($entry['metadata']['team'] ?? $entry['schema_data']['team'] ?? 'neutral'),
      'room_id' => '',
      'initiative' => NULL,
    ];
  }

  /**
   * Renders a follower actor detail page for a character-owned follower.
   */
  public function viewFollowerActor(int $character_id, string $follower_kind): array {
    $campaign_id = (int) (\Drupal::request()->query->get('campaign_id') ?? 0);
    $record = $this->characterRepository->loadCharacter($character_id);
    if (!$record) {
      throw new NotFoundHttpException();
    }

    $is_admin = $this->currentUser()->hasPermission('administer site configuration');
    $is_owner = $this->characterRepository->isOwner($record);
    $is_campaign_owner = $campaign_id > 0 ? $this->isCampaignOwner($campaign_id) : FALSE;
    if (!$is_owner && !$is_admin && !$is_campaign_owner) {
      throw new AccessDeniedHttpException();
    }

    $decoded = $this->characterRepository->getCharacterData($record);
    $char_data = $this->characterCanonicalizer->canonicalizeCharacterData($decoded);
    $char_data['character_id'] = (int) $record->id;
    $target_kind = strtolower(trim($follower_kind));
    $contracts = $this->followerSubsystem->resolveFollowerActorContracts($char_data, (string) $record->id);

    $follower = NULL;
    foreach ($contracts as $candidate) {
      if (strtolower((string) ($candidate['follower_kind'] ?? '')) === $target_kind) {
        $follower = $candidate;
        break;
      }
    }
    if (!is_array($follower)) {
      throw new NotFoundHttpException();
    }

    $actor = is_array($follower['actor'] ?? NULL) ? $follower['actor'] : [];
    $actor_record_metadata = [];
    if ((string) ($follower['status'] ?? '') === FollowerSubsystemService::FOLLOWER_STATUS_CONFIGURED) {
      $actor_record = $this->followerSubsystem->resolveFollowerActorRecord($char_data, (string) $record->id, $target_kind);
      $actor_record_metadata = is_array($actor_record['state']['metadata'] ?? NULL) ? $actor_record['state']['metadata'] : [];
    }
    $metadata = $actor_record_metadata !== [] ? $actor_record_metadata : (is_array($actor['metadata'] ?? NULL) ? $actor['metadata'] : []);
    $sheet = is_array($follower['sheet'] ?? NULL) ? $follower['sheet'] : [];
    $stats = is_array($metadata['stats'] ?? NULL) ? $metadata['stats'] : (is_array($actor['stats'] ?? NULL) ? $actor['stats'] : []);

    $owner_sheet = $this->viewCharacter($character_id);
    if (!is_array($owner_sheet)) {
      throw new \RuntimeException('Unable to project follower sheet from owner character context.');
    }

    $display_name = (string) ($metadata['display_name'] ?? $metadata['name'] ?? $actor['display_name'] ?? $sheet['name'] ?? 'Follower');
    $level = (int) ($metadata['level'] ?? $metadata['actor_level'] ?? 1);
    $max_hp = (int) ($stats['maxHp'] ?? $metadata['max_hp'] ?? 0);
    $current_hp = (int) ($stats['currentHp'] ?? $metadata['current_hp'] ?? $max_hp);
    $movement_speed = (int) ($stats['speed'] ?? $metadata['movement_speed'] ?? $actor['movement_speed'] ?? 25);
    $armor_class = (int) ($metadata['armor_class'] ?? $stats['armorClass'] ?? 10);
    $initiative_bonus = (int) ($metadata['initiative_bonus'] ?? $actor['initiative_bonus'] ?? 0);
    $traits = array_values(array_filter(array_map('strval', is_array($metadata['traits'] ?? NULL) ? $metadata['traits'] : (is_array($actor['traits'] ?? NULL) ? $actor['traits'] : []))));
    $attacks = is_array($metadata['attacks'] ?? NULL) ? $metadata['attacks'] : (is_array($actor['attacks'] ?? NULL) ? $actor['attacks'] : []);
    $attack_groups = $this->normalizeAttackCollections($attacks);
    $follower_kind_label = (string) ($sheet['kind_label'] ?? $this->humanizeName($target_kind));
    $back_url_options = $campaign_id > 0 ? ['query' => ['campaign_id' => $campaign_id]] : [];
    $follower_details = is_array($sheet['details'] ?? NULL) ? $sheet['details'] : [];
    $effective_campaign_id = $campaign_id > 0 ? $campaign_id : (int) ($record->campaign_id ?? 0);

    $follower_feats = [];
    $follower_class_features = [];
    $follower_feature_options = is_array($metadata['class_feature_options'] ?? NULL) ? $metadata['class_feature_options'] : [];
    foreach ($follower_feature_options as $feature_option) {
      if (!is_array($feature_option) || empty($feature_option['selected'])) {
        continue;
      }
      $feature_id = strtolower(trim((string) ($feature_option['id'] ?? '')));
      if ($feature_id === '') {
        continue;
      }
      $feature_name = trim((string) ($feature_option['name'] ?? ''));
      $feature_description = trim((string) ($feature_option['description'] ?? ''));
      $follower_class_features[] = [
        'id' => $feature_id,
        'name' => $feature_name !== '' ? $feature_name : $this->humanizeName($feature_id),
        'description' => $feature_description,
        'type' => (string) ($feature_option['feat_type'] ?? 'familiar_class_feature'),
      ];
      $follower_feats[] = [
        'id' => $feature_id,
        'name' => $feature_name !== '' ? $feature_name : $this->humanizeName($feature_id),
        'description' => $feature_description,
        'type' => (string) ($feature_option['feat_type'] ?? 'familiar_class_feature'),
      ];
    }

    $follower_skills = [];
    $metadata_skills = is_array($metadata['skills'] ?? NULL) ? $metadata['skills'] : [];
    foreach ($metadata_skills as $skill_name => $skill_data) {
      if (is_array($skill_data)) {
        $follower_skills[] = [
          'name' => $this->humanizeName((string) $skill_name),
          'modifier' => (int) ($skill_data['modifier'] ?? 0),
          'proficiency' => (string) ($skill_data['proficiency'] ?? 'Trained'),
        ];
      }
      elseif (is_numeric($skill_data)) {
        $follower_skills[] = [
          'name' => $this->humanizeName((string) $skill_name),
          'modifier' => (int) $skill_data,
          'proficiency' => 'Trained',
        ];
      }
    }

    $owner_character = is_array($owner_sheet['#character'] ?? NULL) ? $owner_sheet['#character'] : [];
    $owner_character['name'] = $display_name;
    $owner_character['level'] = max(1, $level);
    $owner_character['xp'] = 0;
    $owner_character['hero_points'] = 0;
    $owner_character['portrait'] = $this->resolveFollowerPortraitUrl(
      $metadata,
      $actor,
      $target_kind,
      $effective_campaign_id
    );
    $owner_sheet['#character'] = $owner_character;

    $owner_sheet['#ancestry'] = [
      'name' => $follower_kind_label,
      'heritage' => NULL,
      'size' => (string) ($metadata['size'] ?? 'Small'),
      'speed' => $movement_speed > 0 ? $movement_speed : 25,
      'languages' => [],
      'traits' => $traits,
    ];
    $owner_sheet['#background'] = ['name' => 'Follower'];
    $owner_sheet['#class_data'] = [
      'name' => (string) ($metadata['class_id'] ?? $metadata['role'] ?? 'Follower'),
      'subclass' => NULL,
      'key_ability' => 'DEX',
      'hp_per_level' => 0,
      'class_features' => array_merge(
        array_values(array_map('strval', $follower_details)),
        $follower_class_features
      ),
      'class_feats' => $follower_class_features,
    ];
    $owner_sheet['#abilities'] = [
      'strength' => ['score' => 10, 'modifier' => 0],
      'dexterity' => ['score' => 10, 'modifier' => 0],
      'constitution' => ['score' => 10, 'modifier' => 0],
      'intelligence' => ['score' => 10, 'modifier' => 0],
      'wisdom' => ['score' => 10, 'modifier' => 0],
      'charisma' => ['score' => 10, 'modifier' => 0],
    ];
    $owner_sheet['#hp'] = [
      'max' => max(0, $max_hp),
      'current' => max(0, $current_hp),
      'temporary' => 0,
    ];
    $owner_sheet['#ac'] = max(0, $armor_class);
    $owner_sheet['#saves'] = [
      'Fortitude' => ['modifier' => 0, 'proficiency' => 'Trained'],
      'Reflex' => ['modifier' => 0, 'proficiency' => 'Trained'],
      'Will' => ['modifier' => 0, 'proficiency' => 'Trained'],
    ];
    $owner_sheet['#perception'] = [
      'modifier' => $initiative_bonus,
      'proficiency' => 'Trained',
      'senses' => [],
    ];
    $owner_sheet['#skills'] = $follower_skills;
    $owner_sheet['#melee_attacks'] = $attack_groups['melee'];
    $owner_sheet['#ranged_attacks'] = $attack_groups['ranged'];
    $owner_sheet['#equipment'] = ['gold' => 0, 'items' => []];
    $owner_sheet['#followers'] = [];
    $owner_sheet['#feats'] = $follower_feats;
    $owner_sheet['#spells'] = NULL;
    $owner_sheet['#conditions'] = [];
    $owner_sheet['#feat_effects'] = [];
    $owner_sheet['#sheet_effect_summary'] = [];
    $owner_sheet['#personality'] = [
      'alignment' => NULL,
      'deity' => NULL,
      'age' => NULL,
      'gender' => NULL,
      'appearance' => (string) ($metadata['appearance'] ?? ''),
      'personality' => (string) ($metadata['personality'] ?? ''),
      'backstory' => (string) ($metadata['description'] ?? ''),
      'attitude' => NULL,
      'motivations' => [],
      'goals' => [],
      'traits' => [],
      'catchphrases' => [],
    ];
    $owner_sheet['#psychology_dimensions'] = [];
    $owner_sheet['#psychology_profile'] = ['traits' => [], 'fears' => [], 'bonds' => []];
    $owner_sheet['#quest_payload'] = NULL;
    $owner_sheet['#actor_meta'] = [
      'role' => (string) ($metadata['role'] ?? 'follower'),
      'description' => (string) ($metadata['description'] ?? ''),
      'default_location' => NULL,
    ];
    $owner_sheet['#npc_data'] = NULL;
    $owner_sheet['#relationships'] = ['outgoing' => [], 'incoming' => []];
    $owner_sheet['#actor_identity'] = [
      'type' => 'npc',
      'role' => (string) ($metadata['role'] ?? 'follower'),
      'lifecycle_state' => (string) ($follower['status'] ?? ''),
      'campaign_id' => $campaign_id,
      'source_character_id' => (int) ($metadata['owner_character_id'] ?? $character_id),
      'instance_id' => (string) ($actor['instance_id'] ?? ''),
    ];
    $owner_sheet['#actor_state'] = [
      'basic_info' => [],
      'resources' => [],
      'defenses' => [],
      'skills' => [],
      'features' => [],
      'descriptors' => [],
    ];
    $owner_sheet['#actor_contract'] = [
      [
        'domain' => 'follower_kind',
        'status' => $target_kind,
        'required' => TRUE,
      ],
      [
        'domain' => 'status',
        'status' => (string) ($follower['status'] ?? 'unknown'),
        'required' => TRUE,
      ],
      [
        'domain' => 'runtime_policy',
        'status' => (string) ($follower['runtime_policy'] ?? 'none'),
        'required' => TRUE,
      ],
      [
        'domain' => 'ability_dataset',
        'status' => $follower_feats !== [] ? 'available' : 'missing',
        'required' => TRUE,
      ],
      [
        'domain' => 'skill_dataset',
        'status' => $follower_skills !== [] ? 'available' : 'missing',
        'required' => TRUE,
      ],
    ];
    $owner_sheet['#raw_json'] = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $owner_sheet['#state_json'] = json_encode([
      'follower_kind' => $target_kind,
      'status' => (string) ($follower['status'] ?? ''),
      'runtime_policy' => (string) ($follower['runtime_policy'] ?? ''),
      'actor' => $actor,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    $owner_sheet['#portrait_upload_form'] = NULL;
    $owner_sheet['#portrait_regenerate_form'] = NULL;
    $owner_sheet['#edit_url'] = Url::fromRoute('dungeoncrawler_content.character_view', ['character_id' => $character_id], $back_url_options)->toString();
    $owner_sheet['#continue_url'] = Url::fromRoute('dungeoncrawler_content.character_view', ['character_id' => $character_id], $back_url_options)->toString();
    $owner_sheet['#archive_url'] = Url::fromRoute('dungeoncrawler_content.character_view', ['character_id' => $character_id], $back_url_options)->toString();
    $owner_sheet['#launch_url'] = Url::fromRoute('dungeoncrawler_content.character_view', ['character_id' => $character_id], $back_url_options)->toString();
    $owner_sheet['#tavern_url'] = NULL;
    $owner_sheet['#campaign_id'] = $campaign_id;
    $owner_sheet['#effective_campaign_id'] = $campaign_id;
    $owner_sheet['#back_url'] = Url::fromRoute('dungeoncrawler_content.character_view', ['character_id' => $character_id], $back_url_options)->toString();

    return $owner_sheet;
  }

  /**
   * Resolves raw spell IDs into display-ready spell data for the template.
   *
   * Converts the stored `spells` structure (cantrips: [id, ...], first_level:
   * [id, ...]) into a `spells_known` array of {name, rank, school} objects
   * grouped by spell level, which the character-sheet.html.twig template
   * expects for rendering.
   *
   * @param array $char_data
   *   Full character data array.
   *
   * @return array|null
   *   Enriched spells data with spells_known, or NULL if not a caster.
   */
  private function buildSpellsDisplayData(array $char_data, array $feat_effects = []): ?array {
    $spells_raw = $char_data['spells'] ?? NULL;
    if (empty($spells_raw) || empty($spells_raw['tradition'])) {
      return NULL;
    }

    $spells_known = [];
    $spell_ids = array_values(array_unique(array_merge(
      $spells_raw['cantrips'] ?? [],
      $spells_raw['first_level'] ?? []
    )));
    $spell_lookup = $this->buildContentMetadataLookup($spell_ids, 'spell');

    // Resolve cantrip IDs → display data (rank 0).
    $cantrip_ids = $spells_raw['cantrips'] ?? [];
    if (!empty($cantrip_ids)) {
      foreach ($cantrip_ids as $id) {
        $spells_known[] = [
          'spell_id' => $id,
          'name' => $spell_lookup[$id]['name'] ?? $this->humanizeName($id),
          'description' => $spell_lookup[$id]['description'] ?? '',
          'rank' => 0,
        ];
      }
    }

    // Resolve 1st-level spell IDs → display data (rank 1).
    $first_ids = $spells_raw['first_level'] ?? [];
    if (!empty($first_ids)) {
      foreach ($first_ids as $id) {
        $spells_known[] = [
          'spell_id' => $id,
          'name' => $spell_lookup[$id]['name'] ?? $this->humanizeName($id),
          'description' => $spell_lookup[$id]['description'] ?? '',
          'rank' => 1,
        ];
      }
    }

    // Pre-group spells by rank for the template.
    // Twig's |merge reindexes numeric keys, so we group in PHP.
    $by_rank = [];
    foreach ($spells_known as $spell) {
      $rank = $spell['rank'];
      $by_rank[$rank][] = $spell;
    }
    ksort($by_rank);
    foreach ($by_rank as &$rank_spells) {
      usort(
        $rank_spells,
        static fn(array $left, array $right): int => strcasecmp(
          (string) ($left['name'] ?? ''),
          (string) ($right['name'] ?? '')
        )
      );
    }
    unset($rank_spells);

    // Build slot info per rank.
    $slots = $spells_raw['slots'] ?? [];
    $slot_info = [];
    if (!empty($slots['first'])) {
      $slot_info[1] = [
        'max' => (int) $slots['first'],
        'remaining' => (int) $slots['first'],
      ];
    }

    // Build the rank groups array for the template.
    $rank_groups = [];
    foreach ($by_rank as $rank => $rank_spells) {
      $rank_groups[] = [
        'rank' => (int) $rank,
        'label' => $rank === 0 ? 'Cantrips' : 'Rank ' . $rank,
        'spells' => $rank_spells,
        'slots' => $slot_info[$rank] ?? NULL,
      ];
    }

    // Build enriched spells array for the template.
    $result = $spells_raw;
    $result['spells_known'] = $spells_known;
    $result['rank_groups'] = $rank_groups;
    $known_ranked = $this->normalizeSpellManagementCollection(
      $spells_raw['spell_repertoire']
      ?? $spells_raw['repertoire']
      ?? []
    );
    $prepared_ranked = $this->normalizeSpellManagementCollection(
      $spells_raw['prepared_spells'] ?? []
    );
    $signature_ranked = $this->normalizeSpellManagementCollection(
      $spells_raw['signature_spells'] ?? []
    );
    $known_flat = array_values(array_unique(array_merge(
      array_map(
        static fn(mixed $id): string => (string) $id,
        (array) ($spells_raw['cantrips'] ?? [])
      ),
      array_map(
        static fn(mixed $id): string => (string) $id,
        (array) ($spells_raw['first_level'] ?? [])
      ),
      $this->flattenSpellManagementCollection($known_ranked),
    )));
    $prepared_flat = $this->flattenSpellManagementCollection(
      $prepared_ranked
    );
    $signature_flat = $this->flattenSpellManagementCollection(
      $signature_ranked
    );
    $spell_slots = is_array(
      $char_data['resources']['spellSlots'] ?? NULL
    ) ? $char_data['resources']['spellSlots'] : [];
    $slot_rows = [];
    foreach ($spell_slots as $rank => $slot) {
      $slot_rows[] = [
        'rank' => is_numeric($rank)
          ? 'Rank ' . (int) $rank
          : ucfirst((string) $rank),
        'current' => (int) ($slot['current'] ?? 0),
        'max' => (int) ($slot['max'] ?? 0),
      ];
    }
    if ($slot_rows === []) {
      foreach ((array) ($spells_raw['slots'] ?? []) as $rank => $count) {
        $rank = strtolower((string) $rank);
        if ($rank === 'cantrips') {
          continue;
        }
        $maximum = (int) $count;
        $used = (int) (
          $spells_raw['slots_used'][$rank] ?? 0
        );
        $slot_rows[] = [
          'rank' => ucfirst($rank),
          'current' => max(0, $maximum - $used),
          'max' => $maximum,
        ];
      }
    }
    $focus_points = is_array(
      $char_data['resources']['focusPoints'] ?? NULL
    ) ? $char_data['resources']['focusPoints'] : [];
    $result['resource_summary'] = [
      'known_count' => count($known_flat),
      'cantrip_count' => count((array) (
        $spells_raw['cantrips'] ?? []
      )),
      'prepared_count' => count($prepared_flat),
      'signature_count' => count($signature_flat),
      'spellbook_size' => (int) (
        $spells_raw['spellbook_size'] ?? count($known_flat)
      ),
      'focus_current' => (int) ($focus_points['current'] ?? 0),
      'focus_max' => (int) ($focus_points['max'] ?? 0),
      'slots' => $slot_rows,
    ];
    if (!empty($feat_effects['spell_augments']) && is_array($feat_effects['spell_augments'])) {
      $result['feat_augments'] = $feat_effects['spell_augments'];
    }

    return $result;
  }

  /**
   * Normalize ranked or list spell state into a rank -> IDs map.
   *
   * @return array<string,array<int,string>>
   */
  private function normalizeSpellManagementCollection(
    mixed $collection
  ): array {
    if (!is_array($collection)) {
      return [];
    }
    $normalized = [];
    if (array_is_list($collection)) {
      foreach ($collection as $entry) {
        $id = is_array($entry)
          ? (string) ($entry['id'] ?? $entry['spell_id'] ?? '')
          : (string) $entry;
        if ($id !== '') {
          $rank = is_array($entry)
            ? (string) ($entry['rank'] ?? $entry['level'] ?? 'other')
            : 'other';
          $normalized[$rank][] = $id;
        }
      }
      return $normalized;
    }
    foreach ($collection as $rank => $entries) {
      foreach ((array) $entries as $entry) {
        $id = is_array($entry)
          ? (string) ($entry['id'] ?? $entry['spell_id'] ?? '')
          : (string) $entry;
        if ($id !== '') {
          $normalized[(string) $rank][] = $id;
        }
      }
    }
    return $normalized;
  }

  /**
   * @param array<string,array<int,string>> $ranked
   *
   * @return array<int,string>
   */
  private function flattenSpellManagementCollection(
    array $ranked
  ): array {
    $ids = [];
    foreach ($ranked as $entries) {
      $ids = array_merge($ids, $entries);
    }
    return array_values(array_unique($ids));
  }

  /**
   * Build a sheet-facing summary of applied and conditional effects.
   */
  private function buildSheetEffectSummary(array $char_data, array $feat_effects, array $context): array {
    $condition_effects = is_array($context['condition_effects'] ?? NULL)
      ? $context['condition_effects']
      : $this->extractConditionStatEffects(is_array($char_data['conditions'] ?? NULL) ? $char_data['conditions'] : []);
    $applied_feat_label = $this->resolveAppliedFeatLabel($feat_effects);
    $adjustments = is_array($feat_effects['derived_adjustments'] ?? NULL) ? $feat_effects['derived_adjustments'] : [];
    $hp_max_base = $this->requireContextInt($context, 'hp_max_base');
    $hp_max_final = $this->requireContextInt($context, 'hp_max_final');
    $speed_base = $this->requireContextInt($context, 'speed_base');
    $speed_feat_final = $this->requireContextInt($context, 'speed_feat_final');
    $speed_final = $this->requireContextInt($context, 'speed_final');
    $perception_base = $this->requireContextInt($context, 'perception_base');
    $perception_final = $this->requireContextInt($context, 'perception_final');
    $ac_base = $this->requireContextInt($context, 'ac_base');
    $ac_final = $this->requireContextInt($context, 'ac_final');
    $initiative_base = $this->requireContextInt($context, 'initiative_base');
    $initiative_final = $this->requireContextInt($context, 'initiative_final');
    $initiative_bonus_total = $this->requireContextInt($context, 'initiative_bonus_total');

    $hp_contributions = [];
    $hp_bonus = (int) ($adjustments['hp_max_bonus'] ?? 0);
    if ($hp_bonus !== 0) {
      $hp_contributions[] = [
        'source' => 'feat',
        'label' => $applied_feat_label,
        'value' => $hp_bonus,
      ];
    }

    $speed_contributions = [];
    $feat_speed_delta = $speed_feat_final - $speed_base;
    if ($feat_speed_delta !== 0) {
      $speed_contributions[] = [
        'source' => 'feat',
        'label' => $applied_feat_label,
        'value' => $feat_speed_delta,
      ];
    }
    foreach ($condition_effects['speed']['contributions'] ?? [] as $contribution) {
      $speed_contributions[] = $contribution;
    }
    $speed_raw_final = $speed_feat_final + (int) ($condition_effects['speed']['total'] ?? 0);
    $speed_clamp_adjustment = $speed_final - $speed_raw_final;
    if ($speed_clamp_adjustment !== 0) {
      $speed_contributions[] = [
        'source' => 'system',
        'label' => 'Minimum speed 0 ft',
        'value' => $speed_clamp_adjustment,
      ];
    }

    $perception_contributions = [];
    $perception_bonus = (int) ($adjustments['perception_bonus'] ?? 0);
    if ($perception_bonus !== 0) {
      $perception_contributions[] = [
        'source' => 'feat',
        'label' => $applied_feat_label,
        'value' => $perception_bonus,
      ];
    }

    $initiative_contributions = [];
    if ($initiative_bonus_total !== 0) {
      $initiative_contributions[] = [
        'source' => 'feat',
        'label' => $applied_feat_label,
        'value' => $initiative_bonus_total,
      ];
    }

    $speed_summary = $this->buildStatSummary(
      $speed_base,
      $speed_final,
      $speed_contributions,
      'ft'
    );
    $speed_summary['clamped'] = $speed_clamp_adjustment !== 0;
    $speed_summary['raw_final'] = $speed_raw_final;

    return [
      'stats' => [
        'hp_max' => $this->buildStatSummary(
          $hp_max_base,
          $hp_max_final,
          $hp_contributions,
          'HP'
        ),
        'speed' => $speed_summary,
        'perception' => $this->buildStatSummary(
          $perception_base,
          $perception_final,
          $perception_contributions
        ),
        'armor_class' => $this->buildStatSummary(
          $ac_base,
          $ac_final,
          is_array($condition_effects['armor_class']['contributions'] ?? NULL) ? $condition_effects['armor_class']['contributions'] : []
        ),
        'initiative' => $this->buildStatSummary(
          $initiative_base,
          $initiative_final,
          $initiative_contributions
        ),
      ],
      'conditional' => $this->buildConditionalEffectSummary($feat_effects),
    ];
  }

  /**
   * Reads a required integer context value for sheet effect summaries.
   */
  private function requireContextInt(array $context, string $key): int {
    if (!array_key_exists($key, $context)) {
      throw new \InvalidArgumentException(sprintf('Missing required sheet effect context key: %s', $key));
    }

    return (int) $context[$key];
  }

  /**
   * Build a normalized stat-summary payload for Twig.
   */
  private function buildStatSummary(int $base, int $final, array $contributions, string $unit = ''): array {
    $normalized_contributions = [];
    foreach ($contributions as $contribution) {
      if (!is_array($contribution)) {
        continue;
      }
      $value = (int) ($contribution['value'] ?? 0);
      if ($value === 0) {
        continue;
      }
      $normalized_contributions[] = [
        'source' => (string) ($contribution['source'] ?? 'effect'),
        'label' => trim((string) ($contribution['label'] ?? 'Effect')),
        'value' => $value,
        'formatted_value' => ($value > 0 ? '+' : '') . $value . ($unit !== '' ? ' ' . $unit : ''),
      ];
    }

    $delta = $final - $base;
    $direction = $delta > 0 ? 'positive' : ($delta < 0 ? 'negative' : 'neutral');

    return [
      'base' => $base,
      'final' => $final,
      'modified' => $delta !== 0 || $normalized_contributions !== [],
      'direction' => $direction,
      'delta' => $delta,
      'formatted_delta' => ($delta > 0 ? '+' : '') . $delta . ($unit !== '' && $delta !== 0 ? ' ' . $unit : ''),
      'contributions' => $normalized_contributions,
      'unit' => $unit,
    ];
  }

  /**
   * Build a compact display list for conditional-only effects.
   */
  private function buildConditionalEffectSummary(array $feat_effects): array {
    $conditional = is_array($feat_effects['conditional_modifiers'] ?? NULL) ? $feat_effects['conditional_modifiers'] : [];
    $items = [];

    foreach ($conditional['saving_throws'] ?? [] as $modifier) {
      if (!is_array($modifier)) {
        continue;
      }
      $items[] = [
        'label' => sprintf(
          '%s%s %s saves',
          ((int) ($modifier['bonus'] ?? 0)) > 0 ? '+' : '',
          (int) ($modifier['bonus'] ?? 0),
          (string) ($modifier['save'] ?? 'saving throw')
        ),
        'context' => (string) ($modifier['context'] ?? ''),
      ];
    }

    foreach ($conditional['skills'] ?? [] as $modifier) {
      if (!is_array($modifier)) {
        continue;
      }
      $items[] = [
        'label' => sprintf(
          '%s%s %s',
          ((int) ($modifier['bonus'] ?? 0)) > 0 ? '+' : '',
          (int) ($modifier['bonus'] ?? 0),
          (string) ($modifier['skill'] ?? 'skill')
        ),
        'context' => (string) ($modifier['context'] ?? ''),
      ];
    }

    foreach ($conditional['movement'] ?? [] as $modifier) {
      if (!is_array($modifier)) {
        continue;
      }
      $items[] = [
        'label' => ucfirst(str_replace('_', ' ', (string) ($modifier['rule'] ?? 'movement modifier'))),
        'context' => (string) ($modifier['context'] ?? ''),
      ];
    }

    foreach ($conditional['outcome_upgrades'] ?? [] as $modifier) {
      if (!is_array($modifier)) {
        continue;
      }
      $items[] = [
        'label' => sprintf(
          '%s: %s -> %s',
          (string) ($modifier['target'] ?? 'outcome'),
          str_replace('_', ' ', (string) ($modifier['from'] ?? '')),
          str_replace('_', ' ', (string) ($modifier['to'] ?? ''))
        ),
        'context' => (string) ($modifier['context'] ?? ''),
      ];
    }

    return $items;
  }

  /**
   * Extract supported condition-driven stat effects for sheet rendering.
   */
  private function extractConditionStatEffects(array $conditions): array {
    $summary = [
      'armor_class' => [
        'total' => 0,
        'contributions' => [],
      ],
      'speed' => [
        'total' => 0,
        'contributions' => [],
      ],
    ];

    foreach ($conditions as $condition) {
      if (!is_array($condition) && !is_string($condition)) {
        continue;
      }

      $name = is_array($condition)
        ? (string) ($condition['name'] ?? $condition['condition_type'] ?? $condition['id'] ?? 'Condition')
        : (string) $condition;
      $raw_code = is_array($condition)
        ? (string) ($condition['condition_type'] ?? $condition['id'] ?? $condition['name'] ?? '')
        : (string) $condition;
      $code = strtolower(str_replace([' ', '-'], '_', trim($raw_code)));
      $value = (int) (is_array($condition) ? ($condition['value'] ?? 0) : 0);
      if ($value === 0 && preg_match('/_(\d+)$/', $code, $matches) === 1) {
        $value = (int) $matches[1];
      }

      switch ($code) {
        case 'flat_footed':
          $summary['armor_class']['total'] -= 2;
          $summary['armor_class']['contributions'][] = [
            'source' => 'condition',
            'label' => $name,
            'value' => -2,
          ];
          break;

        case 'frightened':
          $penalty = max(1, $value);
          $summary['armor_class']['total'] -= $penalty;
          $summary['armor_class']['contributions'][] = [
            'source' => 'condition',
            'label' => $penalty > 1 ? $name . ' ' . $penalty : $name,
            'value' => -$penalty,
          ];
          break;

        default:
          if (str_starts_with($code, 'speed_penalty_')) {
            $penalty = max(0, $value);
            if ($penalty > 0) {
              $summary['speed']['total'] -= $penalty;
              $summary['speed']['contributions'][] = [
                'source' => 'condition',
                'label' => $name,
                'value' => -$penalty,
              ];
            }
          }
          break;
      }
    }

    return $summary;
  }

  /**
   * Resolve a human-readable feat label for summary rows.
   */
  private function resolveAppliedFeatLabel(array $feat_effects): string {
    $applied = array_values(array_filter(array_map('strval', is_array($feat_effects['applied_feats'] ?? NULL) ? $feat_effects['applied_feats'] : [])));
    if ($applied === []) {
      return 'Feat effects';
    }
    if (count($applied) === 1) {
      return $this->humanizeName($applied[0]);
    }
    return 'Feat effects';
  }

  /**
   * Normalizes ability scores from canonical, nested, or flat payloads.
   */
  private function buildAbilityDisplayData(array $char_data): array {
    $abilities = [];
    $short_map = [
      'str' => 'strength',
      'dex' => 'dexterity',
      'con' => 'constitution',
      'int' => 'intelligence',
      'wis' => 'wisdom',
      'cha' => 'charisma',
    ];

    if (!empty($char_data['abilities']) && is_array($char_data['abilities'])) {
      foreach ($short_map as $short => $long) {
        $score = $char_data['abilities'][$long] ?? $char_data['abilities'][$short] ?? 10;
        $score = (int) $score;
        $abilities[$long] = [
          'score' => $score,
          'modifier' => (int) floor(($score - 10) / 2),
        ];
      }
      return $abilities;
    }

    if (!empty($char_data['ability_scores']) && is_array($char_data['ability_scores'])) {
      foreach (array_values($short_map) as $ability) {
        $score = (int) ($char_data['ability_scores'][$ability]['score'] ?? 10);
        $abilities[$ability] = [
          'score' => $score,
          'modifier' => (int) floor(($score - 10) / 2),
        ];
      }
      return $abilities;
    }

    foreach (array_values($short_map) as $ability) {
      $score = (int) ($char_data[$ability] ?? 10);
      $abilities[$ability] = [
        'score' => $score,
        'modifier' => (int) floor(($score - 10) / 2),
      ];
    }

    return $abilities;
  }

  /**
   * Normalize mixed skill payload shapes into template-ready rows.
   *
   * @param array<int,mixed> $state_skills
   * @param array<string,array<string,int>> $abilities
   * @param array<string,string> $skill_list
   *
   * @return array<int,array{name:string,modifier:int,proficiency:string}>
   */
  private function buildSkillsDisplayData(
    array $state_skills,
    array $abilities,
    array $skill_list,
    int $level = 1
  ): array {
    $skills = [];
    if ($state_skills !== []) {
      foreach ($state_skills as $key => $entry) {
        if (is_array($entry)) {
          $name = (string) ($entry['name'] ?? $entry['skill'] ?? $key);
          $modifier = (int) ($entry['modifier'] ?? $entry['bonus'] ?? 0);
          $proficiency = (string) ($entry['proficiency'] ?? $entry['rank'] ?? 'Untrained');
          $skills[] = [
            'name' => $this->humanizeName($name),
            'modifier' => $modifier,
            'proficiency' => ucfirst(strtolower($proficiency)),
            'breakdown' => $this->buildModifierBreakdown(
              $modifier,
              ucfirst((string) (
                $skill_list[$this->humanizeName($name)]
                ?? $skill_list[ucfirst(strtolower($name))]
                ?? 'ability'
              )),
              (int) ($abilities[
                $skill_list[$this->humanizeName($name)]
                ?? $skill_list[ucfirst(strtolower($name))]
                ?? 'intelligence'
              ]['modifier'] ?? 0),
              ucfirst(strtolower($proficiency)),
              $level
            ),
          ];
          continue;
        }
        if (is_numeric($entry) || is_string($entry)) {
          $skills[] = [
            'name' => $this->humanizeName((string) $key),
            'modifier' => (int) $entry,
            'proficiency' => 'Trained',
            'breakdown' => $this->buildModifierBreakdown(
              (int) $entry,
              ucfirst((string) (
                $skill_list[$this->humanizeName((string) $key)]
                ?? 'ability'
              )),
              (int) ($abilities[
                $skill_list[$this->humanizeName((string) $key)]
                ?? 'intelligence'
              ]['modifier'] ?? 0),
              'Trained',
              $level
            ),
          ];
        }
      }
      if ($skills !== []) {
        return $skills;
      }
    }

    foreach ($skill_list as $skill_name => $ability_key) {
      $skills[] = [
        'name' => $skill_name,
        'modifier' => (int) ($abilities[$ability_key]['modifier'] ?? 0),
        'proficiency' => 'Untrained',
        'breakdown' => $this->buildModifierBreakdown(
          (int) ($abilities[$ability_key]['modifier'] ?? 0),
          ucfirst($ability_key),
          (int) ($abilities[$ability_key]['modifier'] ?? 0),
          'Untrained',
          $level
        ),
      ];
    }

    return $skills;
  }

  /**
   * @return array<int,array{label:string,value:int,source:string}>
   */
  private function buildModifierBreakdown(
    int $total,
    string $ability_label,
    int $ability_modifier,
    string $proficiency,
    int $level
  ): array {
    $rank = strtolower(trim($proficiency));
    $rank_bonus = match ($rank) {
      'trained' => 2,
      'expert' => 4,
      'master' => 6,
      'legendary' => 8,
      default => 0,
    };
    $proficiency_bonus = $rank_bonus === 0
      ? 0
      : max(1, $level) + $rank_bonus;
    $parts = [[
      'label' => ucfirst(strtolower($ability_label)) . ' modifier',
      'value' => $ability_modifier,
      'source' => 'ability',
    ]];
    if ($proficiency_bonus !== 0) {
      $parts[] = [
        'label' => ucfirst($rank) . ' proficiency',
        'value' => $proficiency_bonus,
        'source' => 'proficiency',
      ];
    }
    $other = $total - $ability_modifier - $proficiency_bonus;
    if ($other !== 0) {
      $parts[] = [
        'label' => 'Item / other adjustments',
        'value' => $other,
        'source' => 'adjustment',
      ];
    }
    return $parts;
  }

  /**
   * Normalize personality goals from string/list/object shapes.
   *
   * @return array<int,string>|array<string,string>
   */
  private function normalizePersonalityGoals(mixed $goals): array {
    if (is_array($goals)) {
      $is_list = array_keys($goals) === range(0, count($goals) - 1);
      if ($is_list) {
        return array_values(array_filter(array_map(static fn($v) => is_scalar($v) ? trim((string) $v) : '', $goals), static fn($v) => $v !== ''));
      }
      $normalized = [];
      foreach ($goals as $key => $value) {
        if (is_scalar($value)) {
          $text = trim((string) $value);
          if ($text !== '') {
            $normalized[(string) $key] = $text;
          }
        }
      }
      return $normalized;
    }

    if (is_string($goals) && trim($goals) !== '') {
      $parts = preg_split('/[;\n\r]+/', $goals) ?: [];
      return array_values(array_filter(array_map('trim', $parts), static fn($v) => $v !== ''));
    }

    return [];
  }

  /**
   * Build follower display data for the character sheet.
   */
  private function buildFollowerDisplayData(
    array $char_data,
    int $character_id,
    int $campaign_id = 0
  ): array {
    $char_data['character_id'] = $character_id;
    $followers = $this->followerSubsystem
      ->buildSheetFollowerDisplayData($char_data);
    foreach ($followers as &$follower) {
      if (trim((string) ($follower['portrait'] ?? '')) !== '') {
        continue;
      }
      $follower['portrait'] = $this->resolveFollowerPortraitUrl(
        [],
        [
          'role' => (string) (
            $follower['follower_kind']
            ?? $follower['kind']
            ?? ''
          ),
          'display_name' => (string) ($follower['name'] ?? ''),
        ],
        (string) ($follower['follower_kind'] ?? ''),
        $campaign_id
      );
    }
    unset($follower);
    return $followers;
  }

  /**
   * Filter relationship-engine edges to authored named actors and institutions.
   */
  private function buildSheetRelationshipRows(
    array $outgoing,
    array $incoming
  ): array {
    return [
      'outgoing' => array_values(array_filter(array_map(
        fn(array $row): ?array => $this->normalizeSheetRelationshipRow(
          $row,
          'outgoing'
        ),
        array_filter($outgoing, 'is_array')
      ))),
      'incoming' => array_values(array_filter(array_map(
        fn(array $row): ?array => $this->normalizeSheetRelationshipRow(
          $row,
          'incoming'
        ),
        array_filter($incoming, 'is_array')
      ))),
    ];
  }

  /**
   * Normalize one displayable authored relationship row.
   */
  private function normalizeSheetRelationshipRow(
    array $row,
    string $direction
  ): ?array {
    $other_type = (string) (
      $direction === 'outgoing'
        ? ($row['target_type'] ?? '')
        : ($row['source_type'] ?? '')
    );
    $other_id = (string) (
      $direction === 'outgoing'
        ? ($row['target_id'] ?? '')
        : ($row['source_id'] ?? '')
    );
    $state = is_array($row['relationship_state'] ?? NULL)
      ? $row['relationship_state']
      : [];
    $relationship_type = trim((string) (
      $row['relationship_type'] ?? ''
    ));

    $actor_types = [
      'campaign_character',
      'campaign_npc',
      'character',
      'npc',
      'npc_template',
    ];
    $entity_kind = '';
    $display_name = '';
    if (in_array($other_type, $actor_types, TRUE)) {
      $display_name = trim((string) (
        $state['contact_display_name']
        ?? $state['target_display_name']
        ?? $state['display_name']
        ?? ''
      ));
      $entity_kind = 'Character';
    }
    elseif ($other_type === 'institution'
      && $relationship_type !== 'institution_sentiment') {
      $domain = strtolower(trim((string) (
        $state['institution_domain']
        ?? $state['membership_domain']
        ?? $state['sentiment_domain']
        ?? ''
      )));
      if (in_array(
        $domain,
        ['alignment', 'allegiance', 'ancestry', 'class', 'identity', 'profession', 'vocation'],
        TRUE
      )) {
        return NULL;
      }
      $display_name = trim((string) (
        $state['institution_display_name']
        ?? $state['target_display_name']
        ?? $state['display_name']
        ?? ''
      ));
      $entity_kind = 'Institution';
    }

    if ($entity_kind === '' || $display_name === '') {
      return NULL;
    }

    $row['sheet_direction'] = $direction;
    $row['sheet_entity_kind'] = $entity_kind;
    $row['sheet_display_name'] = $display_name;
    $row['sheet_notes'] = trim((string) (
      $state['notes'] ?? ''
    ));
    return $row;
  }

  /**
   * Add named actors present in the same campaign as visible contacts.
   */
  private function appendNamedCampaignActorRelationships(
    array $relationships,
    int $campaign_id,
    int $current_character_id
  ): array {
    $existing_names = array_fill_keys(array_map(
      static fn(array $row): string => strtolower(trim((string) (
        $row['sheet_display_name'] ?? ''
      ))),
      $relationships
    ), TRUE);

    $actors = $this->database->select(
      'dc_campaign_characters',
      'c'
    )
      ->fields('c', [
        'id',
        'name',
        'type',
        'role',
        'status',
        'portrait',
        'instance_id',
      ])
      ->condition('campaign_id', $campaign_id)
      ->condition('id', $current_character_id, '<>')
      ->condition('status', 0, '<>')
      ->orderBy('name')
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);

    foreach ($actors as $actor) {
      $name = trim((string) ($actor['name'] ?? ''));
      if ($name === '' || isset($existing_names[strtolower($name)])) {
        continue;
      }
      $role = strtolower(trim((string) (
        $actor['role'] ?? ''
      )));
      $relationships[] = [
        'sheet_direction' => 'outgoing',
        'sheet_entity_kind' => $role === 'follower'
          || str_contains($role, 'familiar')
          || str_contains($role, 'companion')
          ? 'Follower'
          : 'Character',
        'sheet_display_name' => $name,
        'sheet_role' => (string) ($actor['role'] ?? $actor['type'] ?? ''),
        'sheet_portrait' => $this->resolveCampaignCharacterPortraitUrl(
          (int) ($actor['id'] ?? 0),
          $campaign_id,
          (string) ($actor['portrait'] ?? ''),
          (string) ($actor['instance_id'] ?? '')
        ),
        'sheet_notes' => '',
        'relationship_type' => 'campaign_cast',
        'attitude' => 'indifferent',
        'status' => 'present',
      ];
      $existing_names[strtolower($name)] = TRUE;
    }

    return $relationships;
  }

  /**
   * Add the named deity from the actor's canonical profile when present.
   */
  private function appendSheetDeityRelationship(
    array $relationships,
    string $deity
  ): array {
    $deity = trim($deity);
    if ($deity === '') {
      return $relationships;
    }
    foreach ($relationships as $relationship) {
      if (strcasecmp(
        (string) ($relationship['sheet_display_name'] ?? ''),
        $deity
      ) === 0) {
        return $relationships;
      }
    }
    $canonical_deity = $this->database->select(
      'dc_campaign_characters',
      'c'
    )
      ->fields('c', ['id', 'portrait', 'instance_id'])
      ->condition('campaign_id', 0)
      ->condition('role', 'deity')
      ->condition('name', $deity)
      ->range(0, 1)
      ->execute()
      ->fetchObject();
    $relationships[] = [
      'sheet_direction' => 'outgoing',
      'sheet_entity_kind' => 'Deity',
      'sheet_display_name' => $deity,
      'sheet_role' => 'deity',
      'sheet_portrait' => $canonical_deity
        ? $this->resolveCampaignCharacterPortraitUrl(
          (int) $canonical_deity->id,
          0,
          (string) ($canonical_deity->portrait ?? ''),
          (string) ($canonical_deity->instance_id ?? '')
        )
        : '',
      'sheet_canonical_character_id' => $canonical_deity
        ? (int) $canonical_deity->id
        : NULL,
      'sheet_notes' => '',
      'relationship_type' => 'worships',
      'attitude' => 'indifferent',
      'status' => 'active',
    ];
    return $relationships;
  }

  /**
   * Build a compact actor-graph projection matching the storyline actor graph.
   */
  private function buildSheetRelationshipGraph(
    object $record,
    string $portrait_url,
    array $outgoing,
    array $incoming
  ): array {
    $nodes = [[
      'id' => 'current-' . (int) $record->id,
      'name' => trim((string) ($record->name ?? 'Actor')),
      'role' => trim((string) ($record->role ?? $record->type ?? 'character')),
      'portrait' => $portrait_url,
      'x' => 46,
      'y' => 170,
      'color' => '#94a3b8',
      'is_current' => TRUE,
    ]];
    $edges = [];
    $seen = [];
    $rows = array_merge($outgoing, $incoming);
    foreach ($rows as $row) {
      if (!is_array($row)) {
        continue;
      }
      $name = trim((string) ($row['sheet_display_name'] ?? ''));
      if ($name === '' || isset($seen[strtolower($name)])) {
        continue;
      }
      $index = count($nodes) - 1;
      $x = 300 + (($index % 3) * 208);
      $y = 80 + (intdiv($index, 3) * 90);
      $attitude = strtolower(trim((string) (
        $row['attitude'] ?? 'indifferent'
      )));
      $color = match ($attitude) {
        'helpful' => '#14b8a6',
        'friendly' => '#22c55e',
        'unfriendly' => '#f59e0b',
        'hostile' => '#ef4444',
        default => '#94a3b8',
      };
      $node_id = 'relationship-' . count($nodes);
      $nodes[] = [
        'id' => $node_id,
        'name' => $name,
        'role' => trim((string) (
          $row['sheet_role']
          ?? $row['sheet_entity_kind']
          ?? $row['relationship_type']
          ?? 'relationship'
        )),
        'portrait' => trim((string) ($row['sheet_portrait'] ?? '')),
        'x' => $x,
        'y' => $y,
        'color' => $color,
        'is_current' => FALSE,
      ];
      $direction = (string) ($row['sheet_direction'] ?? 'outgoing');
      $start_x = 228;
      $start_y = 200;
      $end_x = $x;
      $end_y = $y + 30;
      $edges[] = [
        'id' => 'edge-' . count($edges),
        'start_x' => $start_x,
        'start_y' => $start_y,
        'end_x' => $end_x,
        'end_y' => $end_y,
        'curve_x' => (int) round(($start_x + $end_x) / 2),
        'curve_y' => (int) round(
          (($start_y + $end_y) / 2) + (
            $index % 2 === 0 ? 36 : -36
          )
        ),
        'color' => $color,
        'label_x' => (int) round(($start_x + $end_x) / 2),
        'label_y' => (int) round(
          (($start_y + $end_y) / 2) + (
            $index % 2 === 0 ? 36 : -36
          )
        ),
        'label' => trim(sprintf(
          '%s · %s',
          str_replace('_', ' ', (string) (
            $row['relationship_type'] ?? 'knows'
          )),
          $attitude
        )),
        'title' => trim(sprintf(
          '%s %s %s%s.',
          (string) $record->name,
          $direction === 'incoming' ? 'is regarded by' : 'is connected to',
          $name,
          $row['sheet_notes'] !== ''
            ? ': ' . $row['sheet_notes']
            : ''
        )),
        'direction' => $direction,
      ];
      $seen[strtolower($name)] = TRUE;
    }

    $height = max(366, 260 + (max(0, ceil((count($nodes) - 1) / 3) - 1) * 90));
    return [
      'width' => 1500,
      'height' => $height,
      'group_label' => sprintf(
        'Campaign relationships (%d)',
        count($nodes)
      ),
      'group_width' => 1000,
      'nodes' => $nodes,
      'edges' => $edges,
    ];
  }

  /**
   * Looks up spell display names from the content registry by ID.
   *
   * @param array $ids
   *   Array of content_id strings.
   *
   * @return array
   *   Associative array of content_id => display name.
   */
  private function buildContentMetadataLookup(array $ids, ?string $content_type = NULL): array {
    if (empty($ids)) {
      return [];
    }

    $query = $this->database
      ->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['content_id', 'name', 'schema_data'])
      ->condition('content_id', $ids, 'IN');

    if ($content_type !== NULL && $content_type !== '') {
      $query->condition('content_type', $content_type);
    }

    $rows = $query->execute()->fetchAll();
    $lookup = [];
    foreach ($rows as $row) {
      $schema = json_decode((string) ($row->schema_data ?? '{}'), TRUE);
      if (!is_array($schema)) {
        $schema = [];
      }

      $lookup[$row->content_id] = [
        'name' => (string) ($row->name ?? ''),
        'description' => trim((string) ($schema['description'] ?? $schema['description_snippet'] ?? '')),
        'schema' => $schema,
      ];
    }

    return $lookup;
  }

  /**
   * Build attack-section rows for known attack-capable spells.
   *
   * @param array<string,mixed> $spell_source
   * @param array<string,mixed>|null $spell_display
   * @param array<string,mixed> $character_data
   *
   * @return array<int,array<string,mixed>>
   */
  private function buildAttackCapableSpellEntries(
    array $spell_source,
    ?array $spell_display,
    array $character_data,
    int $level
  ): array {
    $spells = is_array($spell_source['spells'] ?? NULL)
      ? $spell_source['spells']
      : [];
    $resources = is_array($spell_source['resources'] ?? NULL)
      ? $spell_source['resources']
      : [];
    $known = array_values(array_unique(array_filter(array_map(
      'strval',
      array_merge(
        (array) ($spells['cantrips'] ?? []),
        (array) ($spells['first_level'] ?? []),
        $this->flattenSpellManagementCollection(
          $this->normalizeSpellManagementCollection(
            $spells['spell_repertoire']
            ?? $spells['repertoire']
            ?? []
          )
        ),
        $this->flattenSpellManagementCollection(
          $this->normalizeSpellManagementCollection(
            $spells['spellbook'] ?? []
          )
        )
      )
    ))));
    if ($known === []) {
      return [];
    }
    $lookup = $this->buildContentMetadataLookup(
      $known,
      'spell'
    );
    $prepared = $this->normalizeSpellManagementCollection(
      $spells['prepared_spells'] ?? []
    );
    $prepared_ids = $this->flattenSpellManagementCollection(
      $prepared
    );
    $casting_type = strtolower((string) (
      $spells['casting_type']
      ?? $spell_display['casting_type']
      ?? ''
    ));
    if ($casting_type === '') {
      $class = strtolower((string) (
        $character_data['basicInfo']['class']
        ?? $character_data['class']
        ?? ''
      ));
      $casting_type = in_array(
        $class,
        ['wizard', 'cleric', 'druid', 'witch', 'magus'],
        TRUE
      ) ? 'prepared' : 'spontaneous';
    }
    $slots = is_array($resources['spellSlots'] ?? NULL)
      ? $resources['spellSlots']
      : [];
    $focus = is_array($resources['focusPoints'] ?? NULL)
      ? $resources['focusPoints']
      : [];
    $ability_key = strtolower((string) (
      $spells['casting_ability'] ?? 'intelligence'
    ));
    $abilities = is_array($character_data['abilities'] ?? NULL)
      ? $character_data['abilities']
      : [];
    $ability_score = (int) (
      $abilities[$ability_key]
      ?? match ($ability_key) {
        'strength' => $abilities['str'] ?? 10,
        'dexterity' => $abilities['dex'] ?? 10,
        'constitution' => $abilities['con'] ?? 10,
        'intelligence' => $abilities['int'] ?? 10,
        'wisdom' => $abilities['wis'] ?? 10,
        'charisma' => $abilities['cha'] ?? 10,
        default => 10,
      }
    );
    $ability_modifier = (int) floor(($ability_score - 10) / 2);
    $spell_attack = (int) (
      $spell_display['spell_attack']
      ?? $spells['spell_attack']
      ?? (max(1, $level) + 2 + $ability_modifier)
    );
    $entries = [];
    foreach ($known as $spell_id) {
      $metadata = $lookup[$spell_id] ?? NULL;
      if (!is_array($metadata)) {
        continue;
      }
      $schema = is_array($metadata['schema'] ?? NULL)
        ? $metadata['schema']
        : [];
      $traits = array_map(
        'strtolower',
        array_map('strval', (array) ($schema['traits'] ?? []))
      );
      $description = (string) (
        $metadata['description'] ?? ''
      );
      $damage = (array) ($schema['damage'] ?? []);
      $attack_trait = in_array('attack', $traits, TRUE);
      $has_structured_damage = array_filter(
        $damage,
        static fn(mixed $component): bool => is_array($component)
          && trim((string) (
            $component['formula'] ?? ''
          )) !== ''
          && strtolower(trim((string) (
            $component['formula'] ?? ''
          ))) !== 'none'
      ) !== [];
      $has_modifier_damage = preg_match(
        '/\\bdeal(?:s)?\\b[^.]*spellcasting ability modifier/iu',
        $description
      ) === 1;
      $damaging = $has_structured_damage || $has_modifier_damage;
      if (!$attack_trait && !$damaging) {
        continue;
      }
      $rank = (int) (
        $schema['rank'] ?? $schema['level'] ?? 0
      );
      $available = TRUE;
      $blocker = '';
      if ($rank > 0) {
        if ($casting_type === 'prepared'
          && !in_array($spell_id, $prepared_ids, TRUE)) {
          $available = FALSE;
          $blocker = 'Not prepared';
        }
        elseif (!$this->spellRankHasResource(
          $rank,
          $slots
        )) {
          $available = FALSE;
          $blocker = 'No rank ' . $rank . ' spell slots remaining';
        }
      }
      if (($schema['spell_type'] ?? '') === 'focus') {
        $available = (int) ($focus['current'] ?? 0) > 0;
        if (!$available) {
          $blocker = 'No Focus Points remaining';
        }
      }
      $damage_parts = [];
      foreach ($damage as $component) {
        if (!is_array($component)) {
          continue;
        }
        $formula = trim((string) (
          $component['formula'] ?? ''
        ));
        if ($formula === '' || strtolower($formula) === 'none') {
          continue;
        }
        if (!empty($component['ability_modifier'])) {
          $formula .= ' + spellcasting ability modifier';
        }
        $type = trim((string) (
          $component['type'] ?? ''
        ));
        if ($type !== '' && strtolower($type) !== 'none') {
          $formula .= ' ' . $type;
        }
        $damage_parts[] = $formula;
      }
      if ($damage_parts === []) {
        $damage_parts[] = $this->extractSpellDamageDescription(
          $description
        );
      }
      $save = strtolower((string) (
        $schema['save'] ?? $schema['save_type'] ?? ''
      ));
      $delivery = $attack_trait
        ? 'Spell attack'
        : ($save !== '' && $save !== 'none'
          ? (str_replace('_', ' ', $save) . ' save')
          : 'Automatic / no attack roll');
      $entries[] = [
        'name' => (string) (
          $metadata['name'] ?? $spell_id
        ),
        'bonus' => $attack_trait ? $spell_attack : 0,
        'damage' => implode('; ', array_filter($damage_parts)),
        'damage_type' => implode(', ', (array) (
          $schema['damage_type'] ?? []
        )),
        'range' => (string) ($schema['range'] ?? ''),
        'traits' => $traits,
        'is_spell' => TRUE,
        'spell_id' => $spell_id,
        'spell_rank' => $rank,
        'cast_actions' => (string) (
          $schema['cast'] ?? $schema['cast_actions'] ?? ''
        ),
        'delivery' => $delivery,
        'available' => $available,
        'availability_blocker' => $blocker,
        'description' => $description,
        'breakdown' => $attack_trait
          ? $this->buildModifierBreakdown(
              $spell_attack,
              ucfirst($ability_key),
              $ability_modifier,
              'Trained',
              $level
            )
          : [],
      ];
    }
    return $entries;
  }

  private function spellRankHasResource(
    int $rank,
    array $slots
  ): bool {
    $keys = [
      (string) $rank,
      $rank === 1 ? 'first' : '',
      $rank === 2 ? 'second' : '',
      $rank === 3 ? 'third' : '',
      $rank === 4 ? 'fourth' : '',
      $rank === 5 ? 'fifth' : '',
      $rank === 6 ? 'sixth' : '',
      $rank === 7 ? 'seventh' : '',
      $rank === 8 ? 'eighth' : '',
      $rank === 9 ? 'ninth' : '',
      $rank === 10 ? 'tenth' : '',
    ];
    foreach (array_filter($keys) as $key) {
      if (!isset($slots[$key])) {
        continue;
      }
      $slot = $slots[$key];
      return is_array($slot)
        ? (int) ($slot['current'] ?? $slot['max'] ?? 0) > 0
        : (int) $slot > 0;
    }
    return FALSE;
  }

  private function extractSpellDamageDescription(
    string $description
  ): string {
    if (preg_match(
      '/deal(?:s)? (?:[^.]*? )?(?:equal to )?(?<formula>\\d+d\\d+(?:\\s*\\+\\s*[^.,;]+)?|your spellcasting ability modifier)/iu',
      $description,
      $match
    ) === 1) {
      return trim((string) $match['formula']);
    }
    return 'Damage described in spell text';
  }

  /**
   * Adds tooltip-ready item descriptions from the content registry.
   */
  private function enrichEquipmentItems(array $items): array {
    $item_ids = [];
    foreach ($items as $item) {
      if (!is_array($item)) {
        continue;
      }
      $item_id = (string) ($item['item_id'] ?? $item['id'] ?? '');
      if ($item_id !== '') {
        $item_ids[] = $item_id;
      }
    }

    $lookup = $this->buildContentMetadataLookup(array_values(array_unique($item_ids)), 'item');
    foreach ($items as $index => $item) {
      if (!is_array($item)) {
        continue;
      }

      $item_id = (string) ($item['item_id'] ?? $item['id'] ?? '');
      $description = trim((string) ($item['description'] ?? ''));
      if ($description === '' && $item_id !== '' && !empty($lookup[$item_id]['description'])) {
        $items[$index]['description'] = $lookup[$item_id]['description'];
      }
    }

    return $items;
  }

  /**
   * Build the full equipment-slot and item-action contract used by gameplay.
   *
   * @param array<string,mixed> $inventory
   *
   * @return array{items:array<int,array<string,mixed>>,slots:array<int,array<string,mixed>>,slot_framework:array<string,array<string,mixed>>}
   */
  private function buildInventoryDisplayData(array $inventory): array {
    $framework = is_array($inventory['slotFramework'] ?? NULL)
      ? $inventory['slotFramework']
      : [
        'main_hand' => ['label' => 'Main Hand', 'category' => 'held', 'count' => 1],
        'off_hand' => ['label' => 'Off Hand', 'category' => 'held', 'count' => 1],
        'armor' => ['label' => 'Armor', 'category' => 'worn', 'count' => 1],
        'shield' => ['label' => 'Shield', 'category' => 'worn', 'count' => 1],
        'head' => ['label' => 'Head', 'category' => 'worn', 'count' => 1],
        'eyes' => ['label' => 'Eyes', 'category' => 'worn', 'count' => 1],
        'neck' => ['label' => 'Neck', 'category' => 'worn', 'count' => 1],
        'shoulders' => ['label' => 'Shoulders / Cloak', 'category' => 'worn', 'count' => 1],
        'body' => ['label' => 'Body / Clothing', 'category' => 'worn', 'count' => 1],
        'chest' => ['label' => 'Chest / Shirt', 'category' => 'worn', 'count' => 1],
        'belt' => ['label' => 'Belt', 'category' => 'worn', 'count' => 1],
        'wrists' => ['label' => 'Wrists / Bracers', 'category' => 'worn', 'count' => 1],
        'hands' => ['label' => 'Hands / Gloves', 'category' => 'worn', 'count' => 1],
        'feet' => ['label' => 'Feet / Footwear', 'category' => 'worn', 'count' => 1],
        'ring' => ['label' => 'Ring', 'category' => 'worn', 'count' => 2],
        'worn' => ['label' => 'Generic Worn', 'category' => 'worn', 'count' => NULL],
      ];
    $slot_state = is_array($inventory['slotState'] ?? NULL)
      ? $inventory['slotState']
      : [];
    $slots = [];
    $occupied_by_instance = [];
    foreach ($framework as $slot_key => $definition) {
      $count = $definition['count'] ?? 1;
      if ($count === NULL) {
        $assigned = is_array($slot_state[$slot_key] ?? NULL)
          ? array_values(array_filter(
              $slot_state[$slot_key],
              'is_array'
            ))
          : [];
        $slots[] = [
          'key' => (string) $slot_key,
          'index' => NULL,
          'label' => (string) ($definition['label'] ?? $slot_key),
          'item' => $assigned === []
            ? NULL
            : implode(', ', array_map(
                static fn(array $item): string => (string) (
                  $item['name'] ?? $item['item_id'] ?? 'Item'
                ),
                $assigned
              )),
          'available' => TRUE,
          'status' => $assigned === []
            ? 'Available'
            : count($assigned) . ' assigned',
        ];
        foreach ($assigned as $item) {
          $instance = (string) (
            $item['item_instance_id'] ?? ''
          );
          if ($instance !== '') {
            $occupied_by_instance[$instance] = [
              'slot_key' => (string) $slot_key,
              'slot_index' => NULL,
            ];
          }
        }
        continue;
      }
      $count = max(1, (int) $count);
      for ($index = 0; $index < $count; $index++) {
        $slot_value = $slot_state[$slot_key] ?? NULL;
        $item = $count > 1
          ? (is_array($slot_value[$index] ?? NULL)
            ? $slot_value[$index]
            : NULL)
          : (is_array($slot_value) ? $slot_value : NULL);
        $label = (string) ($definition['label'] ?? $slot_key);
        if ($slot_key === 'ring') {
          $label .= ' ' . ($index + 1);
        }
        $slots[] = [
          'key' => (string) $slot_key,
          'index' => $count > 1 ? $index : NULL,
          'label' => $label,
          'item' => is_array($item)
            ? (string) ($item['name'] ?? $item['item_id'] ?? 'Item')
            : NULL,
          'available' => !is_array($item),
          'status' => is_array($item)
            ? (string) ($item['equip_slot'] ?? 'Equipped')
            : 'Available',
        ];
        $instance = is_array($item)
          ? (string) ($item['item_instance_id'] ?? '')
          : '';
        if ($instance !== '') {
          $occupied_by_instance[$instance] = [
            'slot_key' => (string) $slot_key,
            'slot_index' => $count > 1 ? $index : NULL,
          ];
        }
      }
    }

    $carried = is_array($inventory['carried'] ?? NULL)
      ? $inventory['carried']
      : [];
    $items = [];
    $seen = [];
    $all_items = array_values(array_filter($carried, 'is_array'));
    foreach ($slot_state as $slot_value) {
      $candidates = is_array($slot_value)
        && !array_is_list($slot_value)
          ? [$slot_value]
          : (is_array($slot_value) ? $slot_value : []);
      foreach ($candidates as $candidate) {
        if (is_array($candidate)) {
          $all_items[] = $candidate;
        }
      }
    }
    foreach ($all_items as $item) {
      $instance = (string) (
        $item['item_instance_id'] ?? ''
      );
      $dedupe = $instance !== ''
        ? $instance
        : (string) (
          $item['item_id'] ?? $item['id'] ?? $item['name'] ?? ''
        );
      if ($dedupe !== '' && isset($seen[$dedupe])) {
        continue;
      }
      if ($dedupe !== '') {
        $seen[$dedupe] = TRUE;
      }
      $metadata = is_array($item['inventory_metadata'] ?? NULL)
        ? $item['inventory_metadata']
        : [];
      $compatible = $this->resolveInventoryCompatibleSlots(
        $item,
        $framework
      );
      $assignment = $occupied_by_instance[$instance] ?? NULL;
      $type = strtolower((string) (
        $item['type'] ?? $item['category'] ?? ''
      ));
      $category = match (TRUE) {
        str_contains($type, 'weapon') => 'weapon',
        str_contains($type, 'armor') => 'armor',
        !empty($metadata['consumable'])
          || str_contains($type, 'consumable')
          || str_contains($type, 'potion')
          || str_contains($type, 'elixir') => 'consumable',
        !empty($metadata['equippable'])
          || str_contains($type, 'tool')
          || str_contains($type, 'gear') => 'utility',
        default => 'misc',
      };
      $item['filter_category'] = $category;
      $item['filter_icon'] = match ($category) {
        'weapon' => 'W',
        'armor' => 'A',
        'consumable' => 'C',
        'utility' => 'U',
        default => 'M',
      };
      $item['compatible_slots'] = $compatible;
      $item['equipped_assignment'] = $assignment;
      $item['location_label'] = is_array($assignment)
        ? 'equipped'
        : (string) ($item['__inventoryLocation']
          ?? $item['location']
          ?? 'carried');
      $items[] = $item;
    }
    return [
      'items' => $items,
      'slots' => $slots,
      'slot_framework' => $framework,
    ];
  }

  /**
   * @param array<string,mixed> $item
   * @param array<string,array<string,mixed>> $framework
   *
   * @return array<int,array{key:string,index:?int,label:string}>
   */
  private function resolveInventoryCompatibleSlots(
    array $item,
    array $framework
  ): array {
    $metadata = is_array($item['inventory_metadata'] ?? NULL)
      ? $item['inventory_metadata']
      : [];
    if (empty($metadata['equippable'])) {
      return [];
    }
    $equip_slot = strtolower((string) (
      $metadata['equip_slot'] ?? ''
    ));
    $worn_slot = strtolower((string) (
      $metadata['worn_slot'] ?? ''
    ));
    $keys = [];
    if ($equip_slot === 'held') {
      $keys = ['main_hand', 'off_hand'];
    }
    elseif ($equip_slot === 'armor') {
      $keys = ['armor'];
    }
    elseif ($equip_slot === 'shield') {
      $keys = ['shield'];
    }
    elseif ($worn_slot !== '') {
      $keys = [$worn_slot];
    }
    elseif ($equip_slot === 'worn') {
      $keys = ['worn'];
    }
    $slots = [];
    foreach ($keys as $key) {
      if (!isset($framework[$key])) {
        continue;
      }
      $count = $framework[$key]['count'] ?? 1;
      $count = max(1, (int) $count);
      for ($index = 0; $index < $count; $index++) {
        $label = (string) ($framework[$key]['label'] ?? $key);
        if ($key === 'ring') {
          $label .= ' ' . ($index + 1);
        }
        $slots[] = [
          'key' => $key,
          'index' => $count > 1 ? $index : NULL,
          'label' => $label,
        ];
      }
    }
    return $slots;
  }

  /**
   * Adds tooltip-ready feat descriptions from the static feat definitions.
   */
  private function enrichFeatDisplayData(array $feats): array {
    $lookup = $this->buildFeatDefinitionLookup();
    foreach ($feats as $index => $feat) {
      if (!is_array($feat)) {
        continue;
      }

      $feat_id = (string) ($feat['feat_id'] ?? $feat['id'] ?? '');
      $description = trim((string) ($feat['description'] ?? ''));
      if ($feat_id !== '') {
        $canonical = $lookup[$feat_id] ?? NULL;
        if (is_array($canonical)) {
          $resolved_description = trim((string) (
            $canonical['description'] ?? $canonical['benefit'] ?? ''
          ));
          if ($description === '' && $resolved_description !== '') {
            $feats[$index]['description'] = $resolved_description;
          }
          foreach ([
            'id',
            'name',
            'prerequisites',
            'level',
            'traits',
          ] as $field) {
            if (
              !array_key_exists($field, $feats[$index])
              && array_key_exists($field, $canonical)
            ) {
              $feats[$index][$field] =
                $canonical[$field];
            }
          }
        }
      }
      if (!isset($feats[$index]['type']) && isset($feat['feat_type'])) {
        $feats[$index]['type'] = $feat['feat_type'];
      }
      if (!isset($feats[$index]['level']) && isset($feat['level_gained'])) {
        $feats[$index]['level'] = $feat['level_gained'];
      }
    }

    return $feats;
  }

  /**
   * Builds actor contract-coverage rows for page diagnostics.
   */
  private function buildActorContractCoverage(string $type, array $state, array $char_data, array $relationships_outgoing, array $relationships_incoming): array {
    $is_pc = $type === 'pc';
    $has_identity = (string) ($state['characterId'] ?? '') !== '' && $type !== '';
    $has_psychology = !empty($state['descriptors']['personality'] ?? '')
      || !empty($state['descriptors']['attitude'] ?? '')
      || !empty($state['basicInfo']['personality'] ?? '')
      || !empty($char_data['personality'] ?? '');
    $has_relationships = $relationships_outgoing !== [] || $relationships_incoming !== [];
    $has_combat = !empty($state['abilities'] ?? [])
      || !empty($state['defenses'] ?? [])
      || !empty($state['attacks'] ?? [])
      || !empty($state['resources']['hitPoints'] ?? []);
    $has_inventory = !empty($char_data['inventory'] ?? [])
      || !empty($state['resources']['equipment'] ?? [])
      || !empty($state['resources']['currency'] ?? []);
    $has_magic = !empty($state['spells'] ?? []) || !empty($char_data['spells'] ?? []);
    $has_features = !empty($state['features'] ?? []) || !empty($char_data['feats'] ?? []);

    $rows = [
      [
        'domain' => 'identity',
        'required' => TRUE,
        'present' => $has_identity,
      ],
      [
        'domain' => 'psychology',
        'required' => TRUE,
        'present' => $has_psychology,
      ],
      [
        'domain' => 'relationships',
        'required' => TRUE,
        'present' => $has_relationships,
      ],
      [
        'domain' => 'combat',
        'required' => $is_pc,
        'present' => $has_combat,
      ],
      [
        'domain' => 'inventory',
        'required' => $is_pc,
        'present' => $has_inventory,
      ],
      [
        'domain' => 'magic',
        'required' => $is_pc,
        'present' => $has_magic,
      ],
      [
        'domain' => 'features',
        'required' => TRUE,
        'present' => $has_features,
      ],
    ];

    foreach ($rows as $index => $row) {
      $rows[$index]['status'] = $row['present'] ? 'present' : 'missing';
      if (!$row['required']) {
        $rows[$index]['status'] = $row['present'] ? 'present' : 'optional';
      }
    }

    return $rows;
  }

  /**
   * Normalizes personality-axis scores into display rows.
   */
  private function buildPsychologyDimensions(array $axes): array {
    $rows = [];
    foreach ($axes as $axis => $raw_score) {
      if (!is_numeric($raw_score)) {
        continue;
      }
      $score = (int) $raw_score;
      $label = 'neutral';
      if ($score >= 7) {
        $label = 'high';
      }
      elseif ($score <= 3) {
        $label = 'low';
      }
      $rows[] = [
        'axis' => $this->humanizeName((string) $axis),
        'score' => $score,
        'band' => $label,
      ];
    }
    usort($rows, static function (array $a, array $b): int {
      return strcmp((string) ($a['axis'] ?? ''), (string) ($b['axis'] ?? ''));
    });
    return $rows;
  }

  /**
   * Normalizes attack payloads from mixed list/map shapes into melee/ranged arrays.
   */
  private function normalizeAttackCollections(
    array $attacks,
    array $context = []
  ): array {
    $melee = [];
    $ranged = [];

    if (is_array($attacks['melee'] ?? NULL) || is_array($attacks['ranged'] ?? NULL)) {
      foreach ((array) ($attacks['melee'] ?? []) as $entry) {
        $normalized = $this->normalizeAttackEntry($entry, $context);
        if ($normalized !== NULL) {
          $melee[] = $normalized;
        }
      }
      foreach ((array) ($attacks['ranged'] ?? []) as $entry) {
        $normalized = $this->normalizeAttackEntry($entry, $context);
        if ($normalized !== NULL) {
          $ranged[] = $normalized;
        }
      }
      return ['melee' => $melee, 'ranged' => $ranged];
    }

    foreach ($attacks as $entry) {
      $normalized = $this->normalizeAttackEntry($entry, $context);
      if ($normalized === NULL) {
        continue;
      }
      $name = strtolower((string) ($normalized['name'] ?? ''));
      if (str_contains($name, 'bow') || str_contains($name, 'sling') || str_contains($name, 'crossbow') || str_contains($name, 'ranged')) {
        $ranged[] = $normalized;
      }
      else {
        $melee[] = $normalized;
      }
    }

    return ['melee' => $melee, 'ranged' => $ranged];
  }

  /**
   * Normalizes a single attack entry to the template contract shape.
   */
  private function normalizeAttackEntry(
    mixed $entry,
    array $context = []
  ): ?array {
    if (is_string($entry)) {
      $name = trim($entry);
      if ($name === '') {
        return NULL;
      }
      $attack = [
        'name' => $name,
        'bonus' => 0,
        'damage' => '',
        'damage_type' => '',
        'range' => '',
        'traits' => [],
      ];
      if (preg_match(
        '/^(?<name>.+?)\\s+(?<bonus>[+-]\\d+)\\s*\\((?<detail>.+)\\)$/u',
        $name,
        $matches
      ) === 1) {
        $detail = trim((string) $matches['detail']);
        $parts = array_values(array_filter(array_map(
          'trim',
          explode(',', $detail)
        )));
        $damage = '';
        $damage_type = '';
        $traits = [];
        if ($parts !== []) {
          if (preg_match(
            '/^(?<dice>\\d+d\\d+(?:[+-]\\d+)?)\\s+(?<type>[a-z-]+)/iu',
            (string) $parts[0],
            $damage_match
          ) === 1) {
            $damage = (string) $damage_match['dice'];
            $damage_type = (string) $damage_match['type'];
            $traits = array_slice($parts, 1);
          }
          elseif (in_array(
            strtolower((string) $parts[0]),
            ['force', 'acid', 'cold', 'electricity', 'fire', 'mental',
              'negative', 'positive', 'poison', 'sonic', 'spirit'],
            TRUE
          )) {
            $damage_type = strtolower((string) $parts[0]);
            $traits = array_slice($parts, 1);
          }
          else {
            $traits = $parts;
          }
        }
        $attack = [
          'name' => trim((string) $matches['name']),
          'bonus' => (int) $matches['bonus'],
          'damage' => $damage,
          'damage_type' => $damage_type,
          'range' => '',
          'traits' => array_values($traits),
        ];
        $attack['damage_unrecorded'] =
          $damage === '' && $damage_type !== '';
        $attack['notes'] = $attack['damage_unrecorded']
          ? 'Stored legacy/custom attack. The damage dice are not recorded; only the damage type is known.'
          : '';
      }
      $attack['breakdown'] = $this->inferStoredAttackBonusBreakdown(
        $attack,
        $context
      );
      return [
        ...$attack,
      ];
    }

    if (!is_array($entry)) {
      return NULL;
    }

    $name = trim((string) ($entry['name'] ?? $entry['label'] ?? $entry['attack'] ?? ''));
    if ($name === '') {
      return NULL;
    }

    return [
      'name' => $name,
      'bonus' => (int) ($entry['bonus'] ?? $entry['attack_bonus'] ?? 0),
      'damage' => (string) ($entry['damage'] ?? ''),
      'damage_type' => (string) ($entry['damage_type'] ?? ''),
      'range' => (string) ($entry['range'] ?? ''),
      'traits' => is_array($entry['traits'] ?? NULL) ? array_values($entry['traits']) : [],
      'breakdown' => $this->normalizeAttackBonusBreakdown(
        $entry,
        $context
      ),
      'damage_unrecorded' => trim((string) (
        $entry['damage'] ?? ''
      )) === '' && trim((string) (
        $entry['damage_type'] ?? ''
      )) !== '',
      'notes' => (string) ($entry['notes'] ?? ''),
    ];
  }

  /**
   * Preserve an explicit attack modifier breakdown or infer a matched stored
   * Pathfinder proficiency + level + ability + item calculation.
   *
   * @param array<string,mixed> $entry
   * @param array<string,mixed> $context
   *
   * @return array<int,array{label:string,value:int,source:string}>
   */
  private function normalizeAttackBonusBreakdown(
    array $entry,
    array $context
  ): array {
    foreach ([
      $entry['bonus_breakdown'] ?? NULL,
      $entry['attack_bonus_breakdown'] ?? NULL,
      $entry['breakdown'] ?? NULL,
    ] as $raw_breakdown) {
      if (!is_array($raw_breakdown)) {
        continue;
      }
      $normalized = [];
      foreach ($raw_breakdown as $part) {
        if (!is_array($part) || !isset($part['value'])) {
          continue;
        }
        $normalized[] = [
          'label' => (string) (
            $part['label'] ?? $part['source'] ?? 'modifier'
          ),
          'value' => (int) $part['value'],
          'source' => (string) (
            $part['source'] ?? $part['label'] ?? 'modifier'
          ),
        ];
      }
      if ($normalized !== []) {
        return $normalized;
      }
    }
    return $this->inferStoredAttackBonusBreakdown($entry, $context);
  }

  /**
   * @param array<string,mixed> $attack
   * @param array<string,mixed> $context
   *
   * @return array<int,array{label:string,value:int,source:string}>
   */
  private function inferStoredAttackBonusBreakdown(
    array $attack,
    array $context
  ): array {
    $total = (int) ($attack['bonus'] ?? $attack['attack_bonus'] ?? 0);
    $abilities = is_array($context['abilities'] ?? NULL)
      ? $context['abilities']
      : [];
    $name = strtolower((string) ($attack['name'] ?? ''));
    $traits = array_map(
      'strtolower',
      array_map('strval', (array) ($attack['traits'] ?? []))
    );
    $spell_like = str_contains($name, 'spell')
      || str_contains($name, 'arcane')
      || strtolower((string) ($attack['damage_type'] ?? '')) === 'force';
    $ability = $spell_like
      ? 'intelligence'
      : (
        in_array('finesse', $traits, TRUE)
        || str_contains($name, 'bow')
        || str_contains($name, 'sling')
        || str_contains($name, 'crossbow')
        || str_contains($name, 'dagger')
          ? 'dexterity'
          : 'strength'
      );
    $ability_score = (int) (
      $abilities[$ability]
      ?? match ($ability) {
        'strength' => $abilities['str'] ?? 10,
        'dexterity' => $abilities['dex'] ?? 10,
        'intelligence' => $abilities['int'] ?? 10,
        default => 10,
      }
    );
    $ability_modifier = (int) floor(($ability_score - 10) / 2);
    $current_level = max(1, (int) (
      $context['basicInfo']['level']
      ?? $context['level']
      ?? 1
    ));
    $proficiencies = [
      ['label' => 'Trained proficiency', 'value' => 2],
      ['label' => 'Expert proficiency', 'value' => 4],
      ['label' => 'Master proficiency', 'value' => 6],
      ['label' => 'Legendary proficiency', 'value' => 8],
    ];

    $match = NULL;
    for ($level = 1; $level <= $current_level; $level++) {
      foreach ($proficiencies as $proficiency) {
        $residual = $total
          - $level
          - $ability_modifier
          - (int) $proficiency['value'];
        if ($residual < 0) {
          continue;
        }
        $candidate = [
          'level' => $level,
          'ability' => $ability,
          'ability_modifier' => $ability_modifier,
          'proficiency' => $proficiency,
          'item_bonus' => $residual,
        ];
        if ($match === NULL
          || $candidate['level'] < $match['level']) {
          $match = $candidate;
        }
      }
    }
    if ($match === NULL) {
      return [[
        'label' => 'Stored attack modifier',
        'value' => $total,
        'source' => 'stored',
      ]];
    }
    $parts = [
      [
        'label' => 'Level ' . $match['level'],
        'value' => (int) $match['level'],
        'source' => 'level',
      ],
      [
        'label' => ucfirst($ability) . ' modifier',
        'value' => (int) $match['ability_modifier'],
        'source' => $ability,
      ],
      [
        'label' => $match['proficiency']['label'],
        'value' => (int) $match['proficiency']['value'],
        'source' => 'proficiency',
      ],
    ];
    if ((int) $match['item_bonus'] !== 0) {
      $parts[] = [
        'label' => 'Item / stored adjustment',
        'value' => (int) $match['item_bonus'],
        'source' => 'item_or_adjustment',
      ];
    }
    return $parts;
  }

  /**
   * Resolve portrait URL for a campaign character record.
   */
  private function resolveCampaignCharacterPortraitUrl(
    int $character_id,
    int $campaign_id = 0,
    string $legacy_portrait = '',
    string $instance_id = '',
  ): string {
    if ($character_id <= 0) {
      return '';
    }

    $scope_campaign_id = $campaign_id > 0 ? $campaign_id : NULL;
    $portraits = $this->imageRepository->loadImagesForObject(
      'dc_campaign_characters',
      (string) $character_id,
      $scope_campaign_id,
      'portrait',
      'original'
    );
    if (!empty($portraits)) {
      $resolved = trim((string) $this->imageRepository->resolveClientUrl($portraits[0]));
      if ($resolved !== '') {
        return $resolved;
      }
    }

    if ($campaign_id > 0) {
      $global = $this->imageRepository->loadImagesForObject(
        'dc_campaign_characters',
        (string) $character_id,
        NULL,
        'portrait',
        'original'
      );
      if (!empty($global)) {
        $resolved = trim((string) $this->imageRepository->resolveClientUrl($global[0]));
        if ($resolved !== '') {
          return $resolved;
        }
      }
    }

    $legacy = trim($legacy_portrait);
    if ($legacy !== '') {
      return $legacy;
    }

    $raw_slug = trim($instance_id);
    if ($raw_slug !== '') {
      $base_slug = str_starts_with($raw_slug, 'npc_') ? substr($raw_slug, 4) : $raw_slug;
      $candidates = array_values(array_unique(array_filter([
        $raw_slug,
        $base_slug,
        $base_slug !== '' ? 'npc_' . $base_slug : '',
        $base_slug !== '' ? 'tpl_char_npc_' . $base_slug . '_001' : '',
      ])));

      if ($candidates !== [] && $this->database->schema()->tableExists('dungeoncrawler_content_characters')) {
        $tpl_ids = $this->database->select('dungeoncrawler_content_characters', 't')
          ->fields('t', ['id'])
          ->condition('t.instance_id', $candidates, 'IN')
          ->execute()
          ->fetchCol();
        foreach ($tpl_ids as $tpl_id) {
          $tpl_portraits = $this->imageRepository->loadImagesForObject(
            'dungeoncrawler_content_characters',
            (string) $tpl_id,
            NULL,
            'portrait',
            'original'
          );
          if (!empty($tpl_portraits)) {
            $resolved = trim((string) $this->imageRepository->resolveClientUrl($tpl_portraits[0]));
            if ($resolved !== '') {
              return $resolved;
            }
          }
        }
      }

      if ($candidates !== [] && $this->database->schema()->tableExists('dc_campaign_characters')) {
        $fallback_portrait = $this->database->select('dc_campaign_characters', 'c')
          ->fields('c', ['portrait'])
          ->condition('c.instance_id', $candidates, 'IN')
          ->isNotNull('c.portrait')
          ->condition('c.portrait', '', '<>')
          ->orderBy('c.updated', 'DESC')
          ->orderBy('c.id', 'DESC')
          ->range(0, 1)
          ->execute()
          ->fetchField();
        if (is_string($fallback_portrait) && trim($fallback_portrait) !== '') {
          return trim($fallback_portrait);
        }
      }
    }

    return '';
  }

  /**
   * Resolve follower portrait URL from explicit metadata or campaign actor row.
   */
  private function resolveFollowerPortraitUrl(array $metadata, array $actor, string $follower_kind, int $campaign_id): string {
    $explicit = trim((string) ($metadata['portrait_url'] ?? $metadata['portrait'] ?? ''));
    if ($explicit !== '') {
      return $explicit;
    }
    $role = strtolower(trim((string) ($metadata['role'] ?? $actor['role'] ?? $follower_kind)));
    $display_name = trim((string) ($metadata['display_name'] ?? $metadata['name'] ?? $actor['display_name'] ?? ''));

    $queries = [
      ['role' => $role, 'name' => $display_name],
      ['role' => $role, 'name' => ''],
      ['role' => '', 'name' => $display_name],
    ];
    foreach ($queries as $query_shape) {
      $query = $this->database->select('dc_campaign_characters', 'c')
        ->fields('c', ['id', 'portrait', 'instance_id'])
        ->condition('c.campaign_id', $campaign_id)
        ->condition('c.type', 'npc')
        ->range(0, 1)
        ->orderBy('c.id', 'DESC');
      if ($query_shape['role'] !== '') {
        $query->condition('c.role', $query_shape['role']);
      }
      if ($query_shape['name'] !== '') {
        $query->condition('c.name', $query_shape['name']);
      }

      $match = $query->execute()->fetchObject();
      if ($match) {
        return $this->resolveCampaignCharacterPortraitUrl(
          (int) ($match->id ?? 0),
          $campaign_id,
          (string) ($match->portrait ?? ''),
          (string) ($match->instance_id ?? '')
        );
      }
    }

    return '';
  }

  /**
   * Flattens static feat definitions keyed by feat id.
   */
  private function buildFeatDefinitionLookup(): array {
    return $this->featLibrary->getFeatLookup();
  }

  /**
   * Converts a snake_case content_id into a human-readable name.
   *
   * @param string $id
   *   The content_id string, e.g. 'ray_of_frost'.
   *
   * @return string
   *   Human name, e.g. 'Ray Of Frost'.
   */
  private function humanizeName(string $id): string {
    return ucwords(str_replace(['_', '-'], ' ', $id));
  }

  /**
   * Returns whether current user is a member of the campaign.
   */
  private function isCampaignOwner(int $campaign_id): bool {
    return \Drupal::service('dungeoncrawler_content.campaign_membership')->isMember($campaign_id, (int) $this->currentUser()->id());
  }

  /**
   * Title callback for character view page.
   */
  public function viewTitle(int $character_id): string {
    $record = $this->characterRepository->loadCharacter($character_id);
    return $record ? $record->name : 'Character Not Found';
  }

  /**
   * Archive a character directly without a confirmation form.
   */
  public function archiveCharacter(int $character_id): RedirectResponse {
    $character = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'name', 'uid', 'status', 'character_data', 'campaign_id'])
      ->condition('id', $character_id)
      ->execute()
      ->fetchObject() ?: NULL;

    if (!$character) {
      throw new NotFoundHttpException();
    }

    $current_user = $this->currentUser();
    if (
      (int) $character->uid !== (int) $current_user->id()
      && !$current_user->hasPermission('administer dungeoncrawler content')
    ) {
      throw new AccessDeniedHttpException();
    }

    $destination = \Drupal::request()->query->get('destination');
    if ($destination) {
      $redirect_url = Url::fromUserInput($destination)->toString();
    }
    elseif ((int) ($character->campaign_id ?? 0) > 0) {
      $redirect_url = Url::fromRoute('dungeoncrawler_content.characters', ['campaign_id' => (int) $character->campaign_id])->toString();
    }
    else {
      $redirect_url = Url::fromRoute('dungeoncrawler_content.characters_roster')->toString();
    }

    if ((int) $character->status === 2) {
      $this->messenger()->addStatus($this->t('%name is already archived.', ['%name' => $character->name]));
      return new RedirectResponse($redirect_url);
    }

    $character_data = json_decode((string) ($character->character_data ?? '{}'), TRUE);
    if (!is_array($character_data)) {
      $character_data = [];
    }
    $character_data['_archive_meta'] = [
      'previous_status' => (int) $character->status,
      'archived_at' => $this->time->getRequestTime(),
    ];

    $this->database->update('dc_campaign_characters')
      ->fields([
        'status' => 2,
        'character_data' => json_encode($character_data, JSON_UNESCAPED_UNICODE),
        'changed' => $this->time->getRequestTime(),
      ])
      ->condition('id', $character_id)
      ->execute();

    $this->messenger()->addStatus($this->t('%name archived. It is now hidden from your character roster.', [
      '%name' => $character->name,
    ]));

    return new RedirectResponse($redirect_url);
  }

  /**
   * Unarchives a character directly without a confirmation form.
   */
  public function unarchiveCharacter(int $character_id): RedirectResponse {
    $character = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c', ['id', 'name', 'uid', 'status', 'character_data', 'campaign_id'])
      ->condition('id', $character_id)
      ->execute()
      ->fetchObject() ?: NULL;

    if (!$character) {
      throw new NotFoundHttpException();
    }

    $current_user = $this->currentUser();
    if (
      (int) $character->uid !== (int) $current_user->id()
      && !$current_user->hasPermission('administer dungeoncrawler content')
    ) {
      throw new AccessDeniedHttpException();
    }

    $destination = \Drupal::request()->query->get('destination');
    if ($destination) {
      $redirect_url = Url::fromUserInput($destination)->toString();
    }
    else {
      $redirect_url = Url::fromRoute('dungeoncrawler_content.characters_archived')->toString();
    }

    if ((int) $character->status !== 2) {
      $this->messenger()->addStatus($this->t('%name is not archived.', ['%name' => $character->name]));
      return new RedirectResponse($redirect_url);
    }

    $character_data = json_decode((string) ($character->character_data ?? '{}'), TRUE);
    if (!is_array($character_data)) {
      $character_data = [];
    }

    $restored_status = (int) ($character_data['_archive_meta']['previous_status'] ?? 0);
    if (!in_array($restored_status, [0, 1], TRUE)) {
      $restored_status = 0;
    }

    unset($character_data['_archive_meta']);

    $this->database->update('dc_campaign_characters')
      ->fields([
        'status' => $restored_status,
        'character_data' => json_encode($character_data, JSON_UNESCAPED_UNICODE),
        'changed' => $this->time->getRequestTime(),
      ])
      ->condition('id', $character_id)
      ->execute();

    $this->messenger()->addStatus($this->t('%name unarchived. It is now visible on your character roster.', [
      '%name' => $character->name,
    ]));

    return new RedirectResponse($redirect_url);
  }

}
