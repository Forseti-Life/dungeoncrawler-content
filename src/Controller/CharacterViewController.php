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
use Drupal\dungeoncrawler_content\Service\CharacterManager;
use Drupal\dungeoncrawler_content\Service\CharacterRulesUtility;
use Drupal\dungeoncrawler_content\Service\ActorStateService;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\FeatEffectManager;
use Drupal\dungeoncrawler_content\Service\FollowerSubsystemService;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\NpcPsychologyService;
use Drupal\dungeoncrawler_content\Service\RelationshipManagerService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Controller for viewing a single character's full PF2e sheet.
 */
class CharacterViewController extends ControllerBase {

  protected CharacterManager $characterManager;
  protected ActorStateService $actorStateService;
  protected FeatEffectManager $featEffectManager;
  protected FeatLibraryService $featLibrary;
  protected RelationshipManagerService $relationshipManager;
  protected ?NpcPsychologyService $npcPsychologyService;
  protected GeneratedImageRepository $imageRepository;
  protected FollowerSubsystemService $followerSubsystem;
  protected Connection $database;
  protected TimeInterface $time;

  public function __construct(CharacterManager $character_manager, ActorStateService $actor_state_service, FeatEffectManager $feat_effect_manager, FeatLibraryService $feat_library, RelationshipManagerService $relationship_manager, ?NpcPsychologyService $npc_psychology_service, GeneratedImageRepository $image_repository, FollowerSubsystemService $follower_subsystem, Connection $database, TimeInterface $time) {
    $this->characterManager = $character_manager;
    $this->actorStateService = $actor_state_service;
    $this->featEffectManager = $feat_effect_manager;
    $this->featLibrary = $feat_library;
    $this->relationshipManager = $relationship_manager;
    $this->npcPsychologyService = $npc_psychology_service;
    $this->imageRepository = $image_repository;
    $this->followerSubsystem = $follower_subsystem;
    $this->database = $database;
    $this->time = $time;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('dungeoncrawler_content.character_manager'),
      $container->get('dungeoncrawler_content.actor_state_service'),
      $container->get('dungeoncrawler_content.feat_effect_manager'),
      $container->get('dungeoncrawler_content.feat_library'),
      $container->get('dungeoncrawler_content.relationship_manager'),
      $container->get('dungeoncrawler_content.npc_psychology_service'),
      $container->get('dungeoncrawler_content.generated_image_repository'),
      $container->get('dungeoncrawler_content.follower_subsystem'),
      $container->get('database'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Renders a full character sheet.
   */
  public function viewCharacter(int $character_id) {
    $campaign_id = (int) (\Drupal::request()->query->get('campaign_id') ?? 0);

    $record = $this->characterManager->loadCharacter($character_id);

    if (!$record) {
      throw new NotFoundHttpException();
    }

    $is_admin = $this->currentUser()->hasPermission('administer site configuration');
    $is_owner = $this->characterManager->isOwner($record);
    $is_campaign_owner = $campaign_id > 0 ? $this->isCampaignOwner($campaign_id) : FALSE;
    if (!$is_owner && !$is_admin && !$is_campaign_owner) {
      throw new AccessDeniedHttpException();
    }

    return $this->buildCharacterSheetRenderArray($record, $campaign_id);
  }

  /**
   * Build the unified character_sheet render array for any PC or NPC actor record.
   */
  protected function buildCharacterSheetRenderArray(object $record, int $campaign_id = 0): array {
    // Decode character data via manager and normalize onto the canonical shape
    // used by the character sheet.
    $decoded = $this->characterManager->getCharacterData($record);
    $char_data = $this->characterManager->canonicalizeCharacterData($decoded);
    $hot = $this->characterManager->resolveHotColumnsForRecord($record, $char_data);

    $state = $this->actorStateService->getState(
      (string) $record->id,
      $campaign_id > 0 ? $campaign_id : NULL,
      !empty($record->instance_id) ? (string) $record->instance_id : NULL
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
    
    $ac = (int) ($char_data['armor_class'] ?? $hot['armor_class']);
    
    $hit_points = is_array($char_data['hit_points'] ?? NULL) ? $char_data['hit_points'] : [];
    $max_hp = (int) ($hit_points['max'] ?? $hot['hp_max']);
    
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
      ],
      'Reflex' => [
        'modifier' => (int) ($reflex['modifier'] ?? ($abilities['dexterity']['modifier'] + $prof_bonus)),
        'proficiency' => (string) ($reflex['proficiency'] ?? 'Trained'),
      ],
      'Will' => [
        'modifier' => (int) ($will['modifier'] ?? ($abilities['wisdom']['modifier'] + $prof_bonus)),
        'proficiency' => (string) ($will['proficiency'] ?? 'Trained'),
      ],
    ];

    $perception = [
      'modifier' => (int) ($state['perception'] ?? $char_data['perception'] ?? ($abilities['wisdom']['modifier'] + $prof_bonus)),
      'proficiency' => 'Trained',
      'senses' => [],
    ];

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

    $skills = $this->buildSkillsDisplayData($state_skills, $abilities, $skill_list);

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
    $equipment_items = $this->enrichEquipmentItems($inventory['carried'] ?? []);
    $inv_currency = CharacterManager::normalizeCurrencyDenominations(
      is_array($inventory['currency'] ?? NULL) ? $inventory['currency'] : [],
      isset($char_data['gold']) ? (float) $char_data['gold'] : 15.0
    );
    $equipment_gold = CharacterManager::currencyDenominationsToGoldValue($inv_currency);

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
        ->select('dc_campaign_rooms', 'r')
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
    $quest_payload = is_array($state['quests'] ?? NULL) ? $state['quests'] : [];

    $type = (string) ($state['type'] ?? $record->type ?? 'pc');
    $relationship_source_type = $type === 'pc' ? 'campaign_character' : 'campaign_npc';
    $relationship_source_id = trim((string) ($state['instanceId'] ?? $record->instance_id ?? ''));
    $relationships_outgoing = [];
    $relationships_incoming = [];
    if ($campaign_id > 0 && $relationship_source_id !== '' && $this->relationshipManager->isRelationshipStorageReady()) {
      $relationships_outgoing = $this->relationshipManager->listEntityRelationships($campaign_id, $relationship_source_type, $relationship_source_id);
      $relationships_incoming = $this->relationshipManager->listIncomingEntityRelationships($campaign_id, $relationship_source_type, $relationship_source_id);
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
    if ($campaign_id > 0) {
      $setup_query['campaign_id'] = $campaign_id;
    }

    $continue_query = $setup_query;
    $continue_query['step'] = max(1, (int) ($char_data['step'] ?? 1));

    $state_attacks = is_array($state['attacks'] ?? NULL) ? $state['attacks'] : [];
    $attack_groups = $this->normalizeAttackCollections($state_attacks);
    if ($attack_groups['melee'] === [] && $attack_groups['ranged'] === []) {
      $attack_groups = $this->normalizeAttackCollections(is_array($char_data['attacks'] ?? NULL) ? $char_data['attacks'] : []);
    }
    $melee_attacks = $attack_groups['melee'];
    $ranged_attacks = $attack_groups['ranged'];
    $spell_source_data = $char_data;
    if ($state_spells !== []) {
      $spell_source_data['spells'] = $state_spells;
    }
    if (is_array($state_resources ?? NULL) && $state_resources !== []) {
      $spell_source_data['resources'] = $state_resources;
    }
    $display_feats = is_array($state_features['feats'] ?? NULL) && $state_features['feats'] !== []
      ? $state_features['feats']
      : (is_array($char_data['feats'] ?? NULL) ? $char_data['feats'] : []);
    $display_feats = $this->enrichFeatDisplayData($display_feats);
    $build_choice_data = $char_data;
    $source_character_id = (int) ($record->source_character_id ?? 0);
    if ($source_character_id > 0 && $source_character_id !== (int) $record->id) {
      $source_record = $this->characterManager->loadCharacter(
        $source_character_id
      );
      if ($source_record) {
        $source_data = $this->characterManager->canonicalizeCharacterData(
          $this->characterManager->getCharacterData($source_record)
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
        'current' => (int) ($hit_points['current'] ?? $hot['hp_current']),
        'temporary' => (int) ($hit_points['temp'] ?? 0),
      ],
      '#ac' => $ac,
      '#saves' => $saves,
      '#perception' => $perception,
      '#skills' => $skills,
      '#melee_attacks' => $melee_attacks,
      '#ranged_attacks' => $ranged_attacks,
      '#equipment' => [
        'gold' => $equipment_gold,
        'items' => $equipment_items,
      ],
      '#followers' => $this->buildFollowerDisplayData($char_data, (int) $record->id),
      '#feats' => $display_feats,
      '#spells' => $this->buildSpellsDisplayData($spell_source_data, $feat_effects),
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
      '#story_ties' => $this->storyTies($campaign_id),
      '#actor_identity' => [
        'type' => $type,
        'role' => (string) ($record->role ?? ''),
        'lifecycle_state' => (string) ($record->lifecycle_state ?? ''),
        'campaign_id' => (int) ($record->campaign_id ?? 0),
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
        'library' => ['dungeoncrawler_content/character-sheet'],
        'drupalSettings' => [
          'dungeoncrawlerCharacterSheet' => [
            'csrfToken' => \Drupal::service('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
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
   * Nothing is created: the page states what the draft says about the actor
   * and that the actor itself has not been generated yet.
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

    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['dc-character-sheet', 'dc-planned-actor']],
      '#attached' => ['library' => ['dungeoncrawler_content/character-sheet']],
      '#cache' => ['max-age' => 0],
      'title' => ['#markup' => '<h1>' . \Drupal\Component\Utility\Html::escape((string) ($spec['display_name'] ?? $actor_id)) . '</h1>'],
      'status' => [
        '#markup' => '<p><strong>' . $this->t('Not created yet.') . '</strong> '
          . $this->t('This actor is planned in a storyline draft and has no character sheet. Sheets are built only on request: in the draft, ask the Storyline GM to build the character sheets for the roster. Publishing the storyline does not create them.') . '</p>',
      ],
      'spec' => ['#type' => 'table', '#header' => [$this->t('Planned'), $this->t('Value')], '#rows' => $rows],
      'back' => ['#type' => 'link', '#title' => $this->t('Back to the storyline draft'), '#url' => $builder],
    ];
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

    $record = $this->characterManager->loadActorBySlugOrId($actor_id, $campaign_id);
    if ($record) {
      $is_owner = $this->characterManager->isOwner($record);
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

    $row = $this->database->select('dc_campaign_dungeons', 'd')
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
    $record = $this->characterManager->loadCharacter($character_id);
    if (!$record) {
      throw new NotFoundHttpException();
    }

    $is_admin = $this->currentUser()->hasPermission('administer site configuration');
    $is_owner = $this->characterManager->isOwner($record);
    $is_campaign_owner = $campaign_id > 0 ? $this->isCampaignOwner($campaign_id) : FALSE;
    if (!$is_owner && !$is_admin && !$is_campaign_owner) {
      throw new AccessDeniedHttpException();
    }

    $decoded = $this->characterManager->getCharacterData($record);
    $char_data = $this->characterManager->canonicalizeCharacterData($decoded);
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
          $hp_contributions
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
  private function buildSkillsDisplayData(array $state_skills, array $abilities, array $skill_list): array {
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
          ];
          continue;
        }
        if (is_numeric($entry) || is_string($entry)) {
          $skills[] = [
            'name' => $this->humanizeName((string) $key),
            'modifier' => (int) $entry,
            'proficiency' => 'Trained',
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
      ];
    }

    return $skills;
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
  private function buildFollowerDisplayData(array $char_data, int $character_id): array {
    $char_data['character_id'] = $character_id;
    return $this->followerSubsystem->buildSheetFollowerDisplayData($char_data);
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

    $query = $this->characterManager->getDatabase()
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
      ];
    }

    return $lookup;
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
  private function normalizeAttackCollections(array $attacks): array {
    $melee = [];
    $ranged = [];

    if (is_array($attacks['melee'] ?? NULL) || is_array($attacks['ranged'] ?? NULL)) {
      foreach ((array) ($attacks['melee'] ?? []) as $entry) {
        $normalized = $this->normalizeAttackEntry($entry);
        if ($normalized !== NULL) {
          $melee[] = $normalized;
        }
      }
      foreach ((array) ($attacks['ranged'] ?? []) as $entry) {
        $normalized = $this->normalizeAttackEntry($entry);
        if ($normalized !== NULL) {
          $ranged[] = $normalized;
        }
      }
      return ['melee' => $melee, 'ranged' => $ranged];
    }

    foreach ($attacks as $entry) {
      $normalized = $this->normalizeAttackEntry($entry);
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
  private function normalizeAttackEntry(mixed $entry): ?array {
    if (is_string($entry)) {
      $name = trim($entry);
      if ($name === '') {
        return NULL;
      }
      return [
        'name' => $name,
        'bonus' => 0,
        'damage' => '',
        'damage_type' => '',
        'traits' => [],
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
    ];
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
    if ($campaign_id <= 0) {
      return '';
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
        ->fields('c', ['id', 'portrait'])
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
          (string) ($match->portrait ?? '')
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
    $record = $this->characterManager->loadCharacter($character_id);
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
