<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Projects legacy, wizard, and canonical documents into one runtime shape.
 */
class CharacterCanonicalizer {

  protected const STRUCTURED_AFFILIATION_FIELDS = [
    'home_settlement_ref',
    'government_ref',
    'family_refs',
    'religion_refs',
    'security_affiliation_refs',
    'employer_refs',
    'faction_refs',
    'order_refs',
    'noble_refs',
    'criminal_refs',
    'culture_refs',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly ?DeityService $deityService = NULL,
    private readonly ?FeatLibraryService $featLibrary = NULL,
    private readonly ?SpellCatalogService $spellCatalog = NULL,
    private readonly CharacterQuickPlayBuilder $quickPlayBuilder = new CharacterQuickPlayBuilder(),
  ) {}

  public function canonicalizeCharacterData(array $characterData): array {
    $wizard = is_array($characterData['wizard'] ?? NULL) ? $characterData['wizard'] : NULL;

    if (is_array($characterData['basicInfo'] ?? NULL)
      && is_array($characterData['resources'] ?? NULL)
      && is_array($characterData['defenses'] ?? NULL)) {
      $canonical = $characterData;
    }
    elseif (is_array($characterData['character'] ?? NULL)) {
      $canonical = $this->canonicalizeWrappedCharacterData($characterData['character']);
    }
    else {
      $canonical = $this->canonicalizeFlatCharacterData($characterData);
      $wizard = $wizard ?? $characterData;
    }

    if ($wizard !== NULL) {
      $canonical['wizard'] = $wizard;
    }
    foreach (CanonicalDefinitionService::LIBRARY_ROW_KEYS as $key) {
      if (array_key_exists($key, $characterData)) {
        $canonical[$key] = $characterData[$key];
      }
    }

    $basic_info = is_array($canonical['basicInfo'] ?? NULL) ? $canonical['basicInfo'] : [];
    $resources = is_array($canonical['resources'] ?? NULL) ? $canonical['resources'] : [];
    $defenses = is_array($canonical['defenses'] ?? NULL) ? $canonical['defenses'] : [];
    $inventory = is_array($canonical['inventory'] ?? NULL) ? $canonical['inventory'] : [];
    $currency = is_array($inventory['currency'] ?? NULL) ? $inventory['currency'] : [];

    $canonical['schema_version'] = 'character-state-v1';
    $canonical['name'] = $this->firstNonEmptyString([
      $basic_info['name'] ?? '',
      $characterData['name'] ?? '',
    ]);
    $canonical['level'] = (int) ($basic_info['level'] ?? $characterData['level'] ?? 1);
    $canonical['experience_points'] = (int) ($basic_info['experiencePoints'] ?? $characterData['experience_points'] ?? 0);
    $canonical['ancestry'] = $this->firstNonEmptyString([
      $characterData['ancestry'] ?? '',
      $basic_info['ancestry'] ?? '',
      $wizard['ancestry'] ?? '',
      $canonical['ancestry'] ?? '',
    ]);
    $canonical['heritage'] = $this->firstNonEmptyString([
      $characterData['heritage'] ?? '',
      $basic_info['heritage'] ?? '',
      $wizard['heritage'] ?? '',
      $canonical['heritage'] ?? '',
    ]);
    $canonical['background'] = $this->firstNonEmptyString([
      $characterData['background'] ?? '',
      $basic_info['background'] ?? '',
      $wizard['background'] ?? '',
      $canonical['background'] ?? '',
    ]);
    $canonical['class'] = $this->firstNonEmptyString([
      $characterData['class'] ?? '',
      $basic_info['class'] ?? '',
      $wizard['class'] ?? '',
      $canonical['class'] ?? '',
    ]);
    $canonical['class_skill_choice'] = strtolower(trim((string) $this->firstNonEmptyString([
      $characterData['class_skill_choice'] ?? '',
      $wizard['class_skill_choice'] ?? '',
      $canonical['class_skill_choice'] ?? '',
    ])));
    $stored_class_proficiencies = is_array($characterData['class_proficiencies'] ?? NULL)
      ? $characterData['class_proficiencies']
      : (is_array($canonical['class_proficiencies'] ?? NULL)
        ? $canonical['class_proficiencies']
        : []);
    $canonical['class_proficiencies'] = CharacterRulesCatalog::mergeInitialClassProficiencies(
      strtolower((string) $canonical['class']),
      $stored_class_proficiencies
    );
    $canonical['alignment'] = $this->firstNonEmptyString([
      $basic_info['alignment'] ?? '',
      $characterData['alignment'] ?? '',
    ]);
    $canonical['deity'] = $this->firstNonEmptyString([
      $basic_info['deity'] ?? '',
      $characterData['deity'] ?? '',
    ]);
    $canonical['age'] = $basic_info['age'] ?? ($characterData['age'] ?? NULL);
    $canonical['gender'] = $characterData['gender'] ?? ($canonical['gender'] ?? '');
    $canonical['appearance'] = $this->firstNonEmptyString([
      $basic_info['appearance'] ?? '',
      $characterData['appearance'] ?? '',
      $canonical['appearance'] ?? '',
    ]);
    $canonical['personality'] = $this->firstNonEmptyString([
      $basic_info['personality'] ?? '',
      $characterData['personality'] ?? '',
      $canonical['personality'] ?? '',
    ]);
    $canonical['backstory'] = $this->firstNonEmptyString([
      $basic_info['backstory'] ?? '',
      $characterData['backstory'] ?? '',
      $canonical['backstory'] ?? '',
    ]);
    $canonical['concept'] = $this->firstNonEmptyString([
      $characterData['concept'] ?? '',
      $canonical['concept'] ?? '',
    ]);
    $canonical['roleplay_style'] = $this->firstNonEmptyString([
      $characterData['roleplay_style'] ?? '',
      $canonical['roleplay_style'] ?? 'balanced',
    ], 'balanced');
    $canonical['portrait_generate'] = (int) ($characterData['portrait_generate'] ?? ($canonical['portrait_generate'] ?? 1));
    $canonical['portrait_prompt'] = (string) ($characterData['portrait_prompt'] ?? ($canonical['portrait_prompt'] ?? ''));
    $canonical['step'] = (int) ($characterData['step'] ?? ($canonical['step'] ?? 1));
    $canonical['wizard_complete'] = !empty($characterData['wizard_complete']) || !empty($canonical['wizard_complete']);
    $canonical['hero_points'] = (int) ($resources['heroPoints']['current'] ?? $characterData['hero_points'] ?? 1);
    $canonical['gold'] = (float) ($currency['gp'] ?? $characterData['gold'] ?? 0);
    $canonical['perception'] = (int) ($canonical['perception'] ?? $characterData['perception'] ?? 0);
    $canonical['speed'] = (int) ($canonical['speed'] ?? $characterData['speed'] ?? 25);
    $canonical['hit_points'] = [
      'current' => (int) ($resources['hitPoints']['current'] ?? 0),
      'max' => (int) ($resources['hitPoints']['max'] ?? 0),
      'temp' => (int) ($resources['hitPoints']['temporary'] ?? 0),
    ];
    $canonical['saves'] = [
      'fortitude' => (int) ($defenses['fortitude'] ?? 0),
      'reflex' => (int) ($defenses['reflex'] ?? 0),
      'will' => (int) ($defenses['will'] ?? 0),
    ];
    $canonical['armor_class'] = (int) ($defenses['armorClass'] ?? $characterData['armor_class'] ?? 10);
    $canonical['inventory'] = $inventory;
    $canonical['skills'] = is_array($canonical['skills'] ?? NULL) ? $canonical['skills'] : [];
    $canonical['conditions'] = is_array($canonical['conditions'] ?? NULL) ? $canonical['conditions'] : [];
    $canonical['spells'] = is_array($canonical['spells'] ?? NULL) ? $canonical['spells'] : [];
    $normalized_spellcasting = SpellCatalogService::normalizeSpellcastingResources(
      $canonical['spells'],
      $resources,
      (string) ($canonical['class'] ?? $basic_info['class'] ?? '')
    );
    $canonical['spells'] = $normalized_spellcasting['spells'];
    $resources = $normalized_spellcasting['resources'];
    $canonical['resources'] = $resources;
    $canonical['traits'] = is_array($canonical['traits'] ?? NULL) ? $canonical['traits'] : [];
    $canonical['features'] = is_array($canonical['features'] ?? NULL) ? $canonical['features'] : [
      'ancestryFeatures' => [],
      'classFeatures' => [],
      'feats' => [],
    ];
    $canonical['feats'] = (!empty($canonical['features']['feats']) && is_array($canonical['features']['feats']))
      ? $canonical['features']['feats']
      : (is_array($characterData['feats'] ?? NULL) ? $characterData['feats'] : []);
    $canonical['position'] = is_array($characterData['position'] ?? NULL)
      ? $characterData['position']
      : (is_array($canonical['position'] ?? NULL) ? $canonical['position'] : ['q' => 0, 'r' => 0, 'room_id' => '']);
    $canonical['actions'] = CharacterDocumentNormalizer::normalizeCharacterActions($canonical['actions'] ?? ($characterData['actions'] ?? NULL));
    $canonical['goals'] = CharacterDocumentNormalizer::normalizeActorGoals(
      $characterData['goals'] ?? ($canonical['goals'] ?? []),
      (string) ($characterData['motivations'] ?? ($canonical['motivations'] ?? ''))
    );
    foreach ([
      'actor_id',
      'actor_type',
      'occupation',
      'role',
      'attitude',
      'description',
      'motivations',
      'fears',
      'bonds',
      'personality_traits',
      'psychology',
      'storyline_binding',
      'attacks',
      'senses',
      'profile',
      'source_module',
      'metadata',
    ] as $unified_field) {
      if (array_key_exists($unified_field, $characterData) && !array_key_exists($unified_field, $canonical)) {
        $canonical[$unified_field] = $characterData[$unified_field];
      }
    }
    $canonical = $this->preserveStructuredAffiliationFields($canonical, $characterData, $wizard);

    return $this->synchronizeLegacyCharacterMirrors($canonical);
  }

  /**
   * Preserves structured institution/faction references on canonical payloads.
   */
  private function preserveStructuredAffiliationFields(array $canonical, array $character_data, ?array $wizard_data = NULL): array {
    foreach (self::STRUCTURED_AFFILIATION_FIELDS as $field) {
      if (array_key_exists($field, $character_data)) {
        $canonical[$field] = $character_data[$field];
        continue;
      }

      if (is_array($wizard_data) && array_key_exists($field, $wizard_data)) {
        $canonical[$field] = $wizard_data[$field];
      }
    }

    return $canonical;
  }

  /**
   * Returns the first non-empty scalar value as a trimmed string.
   */
  public function firstNonEmptyString(array $values, string $default = ''): string {
    foreach ($values as $value) {
      if (!is_scalar($value)) {
        continue;
      }
      $normalized = trim((string) $value);
      if ($normalized !== '') {
        return $normalized;
      }
    }

    return $default;
  }

  /**
   * Normalize actor goals into a deduplicated ordered list with required defaults.
   */


  /**
   * Normalize action-economy payload to the canonical actor action shape.
   */


  /**
   * Resolve a stored background label to the canonical machine id.
   */
  public function resolveBackgroundMachineId(string $background): string {
    $normalized = strtolower(trim(str_replace(['_', ' '], '-', $background)));
    if ($normalized === '') {
      return '';
    }

    foreach (CharacterRulesCatalog::BACKGROUNDS as $background_id => $background_data) {
      $candidate_name = strtolower(trim(str_replace(['_', ' '], '-', (string) ($background_data['name'] ?? ''))));
      if ($normalized === $background_id || ($candidate_name !== '' && $normalized === $candidate_name)) {
        return $background_id;
      }
    }

    return $normalized;
  }

  /**
   * Build fallback appearance text for incomplete records.
   */
  public function buildCompletionAppearance(string $ancestry_name, string $class_id, int $class_index, bool $is_npc): string {
    if ($is_npc) {
      return sprintf(
        '%s with practical clothes, a readable expression, and a presence suited to an active dungeon scene.',
        strtolower($ancestry_name !== '' ? $ancestry_name : 'individual')
      );
    }

    return $this->quickPlayBuilder->buildQuickPlayAppearance($ancestry_name !== '' ? $ancestry_name : 'Human', $class_id, $class_index);
  }

  /**
   * Build fallback personality text for incomplete records.
   */
  public function buildCompletionPersonality(string $class_id, bool $is_npc): string {
    if ($is_npc) {
      return 'Approachable, alert, and ready to react to what the party says next.';
    }

    return $this->quickPlayBuilder->buildQuickPlayPersonality($class_id);
  }

  /**
   * Build fallback concept text for incomplete records.
   */
  public function buildCompletionConcept(string $ancestry_name, string $class_id, bool $is_npc): string {
    if ($is_npc) {
      return 'Supporting NPC with a clear role in the current scene.';
    }

    return sprintf('%s %s ready for immediate play.', $ancestry_name, $this->quickPlayBuilder->humanizeIdentifier($class_id));
  }

  /**
   * Build fallback backstory text for incomplete records.
   */
  public function buildCompletionBackstory(string $name, string $class_id, string $background_name, bool $is_npc): string {
    if ($is_npc) {
      return sprintf('%s is a local figure whose recent choices now intersect with the party\'s adventure.', $name);
    }

    return sprintf(
      '%s trained as a %s before stepping into danger as a %s.',
      $name,
      $background_name,
      $this->quickPlayBuilder->humanizeIdentifier($class_id)
    );
  }

  /**
   * Keep canonical and legacy mirror structures synchronized.
   */
  public function synchronizeLegacyCharacterMirrors(array $character_data): array {
    $this->hydrateCanonicalClassSkill($character_data);
    $character_data['basicInfo'] = array_replace(
      is_array($character_data['basicInfo'] ?? NULL) ? $character_data['basicInfo'] : [],
      [
        'name' => (string) ($character_data['name'] ?? ''),
        'level' => (int) ($character_data['level'] ?? 1),
        'experiencePoints' => (int) ($character_data['experience_points'] ?? 0),
        'ancestry' => (string) ($character_data['ancestry'] ?? ''),
        'heritage' => (string) ($character_data['heritage'] ?? ''),
        'background' => (string) ($character_data['background'] ?? ''),
        'class' => (string) ($character_data['class'] ?? ''),
        'alignment' => (string) ($character_data['alignment'] ?? ''),
        'deity' => (string) ($character_data['deity'] ?? ''),
        'age' => $character_data['age'] ?? NULL,
        'appearance' => (string) ($character_data['appearance'] ?? ''),
        'personality' => (string) ($character_data['personality'] ?? ''),
        'backstory' => (string) ($character_data['backstory'] ?? ''),
      ]
    );

    $character_data = CharacterDocumentNormalizer::normalizePersistentCharacterPayload($character_data);
    if (is_array($character_data['wizard'] ?? NULL)) {
      $character_data['gm_chat'] = is_array($character_data['wizard']['gm_chat'] ?? NULL)
        ? $character_data['wizard']['gm_chat']
        : ['messages' => []];
      $character_data['gm_equipment_ids'] = is_array($character_data['wizard']['gm_equipment_ids'] ?? NULL)
        ? array_values($character_data['wizard']['gm_equipment_ids'])
        : [];
    }

    return $character_data;
  }

  /**
   * Project a chosen class skill into the canonical runtime skill list.
   */
  private function hydrateCanonicalClassSkill(array &$character_data): void {
    $skill_id = $this->normalizeSkillName(
      (string) ($character_data['class_skill_choice'] ?? '')
    );
    if ($skill_id === NULL) {
      return;
    }

    $skills = is_array($character_data['skills'] ?? NULL)
      ? array_values($character_data['skills'])
      : [];
    $rank_order = ['untrained', 'trained', 'expert', 'master', 'legendary'];
    $ability_key = CharacterCalculator::SKILLS[$skill_id] ?? '';
    $ability_score = (int) (
      $character_data['abilities'][$ability_key]
      ?? $character_data['abilities'][substr($ability_key, 0, 3)]
      ?? 10
    );
    $calculator = new CharacterCalculator();
    $found = FALSE;
    foreach ($skills as &$skill) {
      if (!is_array($skill)
        || $this->normalizeSkillName((string) ($skill['name'] ?? '')) !== $skill_id) {
        continue;
      }
      $current_rank = strtolower((string) (
        $skill['proficiency']
        ?? $skill['proficiencyRank']
        ?? 'untrained'
      ));
      $rank = array_search($current_rank, $rank_order, TRUE) !== FALSE
        && array_search($current_rank, $rank_order, TRUE) >= 1
          ? $current_rank
          : 'trained';
      $skill['proficiency'] = $rank;
      $skill['modifier'] = $calculator->calculateAbilityModifier($ability_score)
        + $calculator->calculateProficiencyBonus(
          $rank,
          (int) ($character_data['level'] ?? $character_data['basicInfo']['level'] ?? 1)
        );
      $found = TRUE;
      break;
    }
    unset($skill);
    if (!$found) {
      $skills[] = [
        'name' => ucwords($skill_id),
        'modifier' => $calculator->calculateAbilityModifier($ability_score)
          + $calculator->calculateProficiencyBonus(
            'trained',
            (int) ($character_data['level'] ?? $character_data['basicInfo']['level'] ?? 1)
          ),
        'proficiency' => 'trained',
      ];
    }
    $character_data['skills'] = $skills;
  }

  /**
   * Normalize a mixed feature list for compatibility mirror generation.
   *
   * @param array<int|string, mixed> $entries
   *   Mixed feature payloads from canonical or legacy storage.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized feature entries.
   */


  /**
   * Normalize feat selection payloads to a canonical keyed map.
   *
   * @param array<int|string, mixed> $selections
   *   Mixed feat selection payloads from canonical or legacy storage.
   *
   * @return array<string, array<string, mixed>>
   *   Canonical feat selection map keyed by normalized feat id.
   */


  /**
   * Convert denomination buckets into total copper.
   */


  /**
   * Convert total copper into normalized denomination buckets.
   */


  /**
   * Reduce canonical feat entries to compact compatibility refs.
   *
   * @param array<int, array<string, mixed>> $entries
   *   Canonical feature feat entries.
   *
   * @return array<int, array<string, mixed>>
   *   Compact feat refs.
   */


  /**
   * Dedupe compatibility feature entries by canonical id.
   *
   * @param array<int, array<string, mixed>> $entries
   *   Normalized entries.
   *
   * @return array<int, array<string, mixed>>
   *   Dedupe-preserving normalized entries.
   */


  /**
   * Normalize feature identifiers for compatibility mirrors.
   */


  /**
   * Humanize a feature identifier when only an ID is available.
   */


  /**
   * Normalize spellcasting runtime resources onto canonical state.
   */
  /** @deprecated Use SpellCatalogService::normalizeSpellcastingResources(). */
  public static function normalizeSpellcastingResources(array $spells, array $resources, string $class_name = ''): array {
    return SpellCatalogService::normalizeSpellcastingResources($spells, $resources, $class_name);
  }

  /**
   * Convert the legacy buildCharacterJson() wrapper into canonical storage.
   */
  private function canonicalizeWrappedCharacterData(array $character): array {
    $ability_scores = is_array($character['ability_scores'] ?? NULL) ? $character['ability_scores'] : [];
    $inventory = is_array($character['equipment'] ?? NULL) ? $character['equipment'] : [];
    $ancestry = is_array($character['ancestry'] ?? NULL) ? $character['ancestry'] : [];
    $background = is_array($character['background'] ?? NULL) ? $character['background'] : [];
    $class = is_array($character['class'] ?? NULL) ? $character['class'] : [];
    $personality = is_array($character['personality'] ?? NULL) ? $character['personality'] : [];
    $saving_throws = is_array($character['saving_throws'] ?? NULL) ? $character['saving_throws'] : [];
    $hit_points = is_array($character['hit_points'] ?? NULL) ? $character['hit_points'] : [];
    $currency = is_array($inventory['currency'] ?? NULL) ? $inventory['currency'] : [];

    return $this->canonicalizeFlatCharacterData([
      'name' => $character['name'] ?? '',
      'level' => (int) ($character['level'] ?? 1),
      'experience_points' => (int) ($character['experience_points'] ?? 0),
      'ancestry' => $ancestry['name'] ?? '',
      'heritage' => $ancestry['heritage'] ?? '',
      'background' => $background['name'] ?? '',
      'class' => $class['name'] ?? '',
      'alignment' => $personality['alignment'] ?? '',
      'deity' => $personality['deity'] ?? '',
      'backstory' => $personality['backstory'] ?? '',
      'size' => $ancestry['size'] ?? 'Medium',
      'speed' => (int) ($ancestry['speed'] ?? 25),
      'languages' => is_array($ancestry['languages'] ?? NULL) ? $ancestry['languages'] : [],
      'traits' => is_array($ancestry['traits'] ?? NULL) ? $ancestry['traits'] : [],
      'abilities' => [
        'strength' => (int) ($ability_scores['strength']['score'] ?? 10),
        'dexterity' => (int) ($ability_scores['dexterity']['score'] ?? 10),
        'constitution' => (int) ($ability_scores['constitution']['score'] ?? 10),
        'intelligence' => (int) ($ability_scores['intelligence']['score'] ?? 10),
        'wisdom' => (int) ($ability_scores['wisdom']['score'] ?? 10),
        'charisma' => (int) ($ability_scores['charisma']['score'] ?? 10),
      ],
      'hit_points' => [
        'max' => (int) ($hit_points['max'] ?? 0),
        'current' => (int) ($hit_points['current'] ?? ($hit_points['max'] ?? 0)),
        'temp' => (int) ($hit_points['temporary'] ?? 0),
      ],
      'armor_class' => (int) ($character['armor_class'] ?? 10),
      'saves' => [
        'fortitude' => (int) ($saving_throws['fortitude']['modifier'] ?? 0),
        'reflex' => (int) ($saving_throws['reflex']['modifier'] ?? 0),
        'will' => (int) ($saving_throws['will']['modifier'] ?? 0),
      ],
      'perception' => (int) ($character['perception']['modifier'] ?? 0),
      'inventory' => [
        'worn' => ['weapons' => [], 'accessories' => []],
        'carried' => is_array($inventory['stowed'] ?? NULL) ? $inventory['stowed'] : [],
        'currency' => [
          'cp' => (float) ($currency['copper'] ?? 0),
          'sp' => (float) ($currency['silver'] ?? 0),
          'gp' => (float) ($currency['gold'] ?? 15),
          'pp' => (float) ($currency['platinum'] ?? 0),
        ],
        'totalBulk' => (float) ($inventory['bulk']['current'] ?? 0),
        'encumbrance' => 'unencumbered',
      ],
      'skills' => is_array($character['skills'] ?? NULL) ? $character['skills'] : [],
      'class_features' => is_array($class['class_features'] ?? NULL) ? $class['class_features'] : [],
      'feats' => array_values(array_merge(
        is_array($class['class_feats'] ?? NULL) ? $class['class_feats'] : [],
        is_array($class['skill_feats'] ?? NULL) ? $class['skill_feats'] : []
      )),
      'conditions' => [],
      'spells' => [],
      'hero_points' => (int) ($character['hero_points'] ?? 1),
      'reactions' => is_array($character['reactions'] ?? NULL) ? $character['reactions'] : [],
      'deityFeatures' => is_array($character['deity_features'] ?? NULL) ? $character['deity_features'] : [],
    ]);
  }

  /**
   * Convert flat wizard payloads into canonical storage.
   */
  private function canonicalizeFlatCharacterData(array $data): array {
    $abilities = $this->normalizeAbilityScores($data);
    $level = max(1, (int) ($data['level'] ?? 1));
    $ancestry_name = is_array($data['ancestry'] ?? NULL)
      ? (string) ($data['ancestry']['name'] ?? '')
      : (string) ($data['ancestry'] ?? '');
    $canonical_ancestry = CharacterRulesUtility::resolveAncestryCanonicalName($ancestry_name);
    $ancestry = $canonical_ancestry !== '' ? (CharacterRulesCatalog::ANCESTRIES[$canonical_ancestry] ?? NULL) : NULL;
    $class_name = is_array($data['class'] ?? NULL)
      ? (string) ($data['class']['name'] ?? '')
      : (string) ($data['class'] ?? '');
    $class_hp = CharacterRulesCatalog::getClassHP($class_name);
    $con_mod = (int) floor(($abilities['constitution'] - 10) / 2);
    $dex_mod = (int) floor(($abilities['dexterity'] - 10) / 2);
    $wis_mod = (int) floor(($abilities['wisdom'] - 10) / 2);
    $ancestry_hp = (int) ($ancestry['hp'] ?? 0);
    $max_hp = (int) ($data['resources']['hitPoints']['max'] ?? $data['hit_points']['max'] ?? $data['max_hp'] ?? $data['stats']['maxHp'] ?? 0);
    if ($max_hp <= 0) {
      $max_hp = $ancestry_hp + $class_hp + $con_mod + (($level - 1) * ($class_hp + $con_mod));
    }
    $current_hp = (int) ($data['resources']['hitPoints']['current'] ?? $data['hit_points']['current'] ?? $data['hp_current'] ?? $data['stats']['currentHp'] ?? $max_hp);
    $temp_hp = (int) ($data['resources']['hitPoints']['temporary'] ?? $data['hit_points']['temp'] ?? 0);
    $armor_class = (int) ($data['defenses']['armorClass'] ?? $data['armor_class'] ?? $data['ac'] ?? $data['stats']['ac'] ?? (10 + $dex_mod));
    $fortitude = (int) ($data['defenses']['fortitude'] ?? $data['saves']['fortitude'] ?? $data['stats']['fortitude'] ?? ($level + 2 + $con_mod));
    $reflex = (int) ($data['defenses']['reflex'] ?? $data['saves']['reflex'] ?? $data['stats']['reflex'] ?? ($level + 2 + $dex_mod));
    $will = (int) ($data['defenses']['will'] ?? $data['saves']['will'] ?? $data['stats']['will'] ?? ($level + 2 + $wis_mod));
    $perception = $data['perception'] ?? $data['stats']['perception'] ?? ($level + 2 + $wis_mod);
    if (is_array($perception)) {
      $perception = $perception['modifier'] ?? 0;
    }
    $inventory = $this->normalizeInventoryPayload($data);
    $deity_features = [];
    $deity_input = (string) ($data['deity'] ?? '');
    $deity_data = $this->deityService?->getByInput($deity_input);
    if ($deity_data !== NULL) {
      $deity_id = (string) ($deity_data['id'] ?? $deity_input);
      $favored_weapon = $deity_data['favored_weapon'] ?? '';
      if ($favored_weapon !== '') {
        $deity_features['favored_weapon_proficiency'] = [
          'weapon' => $favored_weapon,
          'proficiency' => 'trained',
          'source' => 'deity',
          'deity_id' => $deity_id,
        ];
      }
      $deity_features['divine_font_type'] = $deity_data['divine_font'] ?? 'heal';
      $deity_features['divine_skill'] = $deity_data['divine_skill'] ?? '';
      $deity_features['domains'] = $deity_data['domains'] ?? ['primary' => [], 'alternate' => []];
    }
    $heritage = (string) ($data['heritage'] ?? '');
    $traits = is_array($data['traits'] ?? NULL) ? $data['traits'] : [];
    if ($ancestry) {
      $traits = CharacterRulesUtility::mergeTraits($traits, $ancestry['traits'] ?? []);
      if ($heritage !== '') {
        $heritage_definition = CharacterRulesCatalog::getHeritageDefinition($canonical_ancestry ?: $ancestry_name, $heritage);
        if ($heritage_definition !== NULL && !empty($heritage_definition['traits_add'])) {
          $traits = CharacterRulesUtility::mergeTraits($traits, $heritage_definition['traits_add']);
        }
      }
    }
    $features = $this->buildCanonicalFeaturePayload($data, $canonical_ancestry ?: $ancestry_name, $heritage, $class_name, $level);
    $spells = $this->buildCanonicalSpellPayload($data, $class_name);
    $skills = $this->buildCanonicalSkillPayload($data, $abilities, $level, $class_name, $deity_features);

    return [
      'basicInfo' => [
        'name' => (string) ($data['name'] ?? ''),
        'level' => $level,
        'experiencePoints' => (int) ($data['experience_points'] ?? $data['experiencePoints'] ?? 0),
        'ancestry' => $ancestry_name,
        'heritage' => $heritage,
        'background' => (string) ($data['background'] ?? ''),
        'class' => $class_name,
        'alignment' => (string) ($data['alignment'] ?? ''),
        'deity' => (string) ($data['deity'] ?? ''),
        'age' => $data['age'] ?? NULL,
        'appearance' => (string) ($data['appearance'] ?? ''),
        'personality' => (string) ($data['personality'] ?? ''),
        'backstory' => (string) ($data['backstory'] ?? ''),
      ],
      'abilities' => $abilities,
      'resources' => [
        'hitPoints' => [
          'current' => $current_hp,
          'max' => $max_hp,
          'temporary' => $temp_hp,
        ],
        'heroPoints' => [
          'current' => (int) ($data['resources']['heroPoints']['current'] ?? $data['hero_points'] ?? 1),
          'max' => (int) ($data['resources']['heroPoints']['max'] ?? 3),
        ],
      ],
      'defenses' => [
        'armorClass' => $armor_class,
        'fortitude' => $fortitude,
        'reflex' => $reflex,
        'will' => $will,
      ],
      'conditions' => is_array($data['conditions'] ?? NULL) ? $data['conditions'] : [],
      'actions' => CharacterDocumentNormalizer::normalizeCharacterActions($data['actions'] ?? NULL),
      'goals' => CharacterDocumentNormalizer::normalizeActorGoals($data['goals'] ?? [], (string) ($data['motivations'] ?? '')),
      'spells' => $spells,
      'skills' => $skills,
      'inventory' => $inventory,
      'features' => $features,
      'traits' => $traits,
      'speed' => (int) ($data['speed'] ?? $ancestry['speed'] ?? 25),
      'size' => (string) ($data['size'] ?? $ancestry['size'] ?? 'Medium'),
      'languages' => is_array($data['languages'] ?? NULL) ? $data['languages'] : ($ancestry['languages'] ?? []),
      'perception' => (int) $perception,
      'reactions' => is_array($data['reactions'] ?? NULL) ? $data['reactions'] : [],
      'deityFeatures' => is_array($data['deityFeatures'] ?? NULL) ? $data['deityFeatures'] : [],
      'created_at' => $data['created_at'] ?? NULL,
      'updated_at' => $data['updated_at'] ?? NULL,
      'version' => (int) ($data['version'] ?? 0),
    ];
  }

  /**
   * Build canonical feature payload from mixed wizard/runtime sources.
   */
  private function buildCanonicalFeaturePayload(array $data, string $ancestry_name, string $heritage, string $class_name, int $level): array {
    $existing = is_array($data['features'] ?? NULL) ? $data['features'] : [];
    $ancestry_features = $this->normalizeFeatureEntries($existing['ancestryFeatures'] ?? $data['ancestryFeatures'] ?? []);
    $class_features = $this->normalizeFeatureEntries($existing['classFeatures'] ?? $data['classFeatures'] ?? $data['class_features'] ?? []);

    if ($class_features === [] && !empty(CharacterProgressionRegistry::CLASS_ADVANCEMENT[strtolower($class_name)][$level]['auto_features'])) {
      $class_features = $this->normalizeFeatureEntries(CharacterProgressionRegistry::CLASS_ADVANCEMENT[strtolower($class_name)][$level]['auto_features']);
    }

    $feat_selections = [];
    if (array_key_exists('feat_selections', $data) && is_array($data['feat_selections'])) {
      $feat_selections = $data['feat_selections'];
    }
    elseif (is_array($existing['featSelections'] ?? NULL)) {
      $feat_selections = $existing['featSelections'];
    }

    $feats = $this->normalizeFeatureEntries($existing['feats'] ?? $data['feats'] ?? []);
    $selected_feat_fields = [
      $this->resolveFeatChoice($data['ancestry_feat'] ?? '', 'ancestry_feat', $this->getCanonicalAncestryFeatCandidates($ancestry_name, $heritage)),
      $this->resolveFeatChoice($data['class_feat'] ?? '', 'class_feat', $this->getCanonicalClassFeatCandidates($class_name)),
      $this->resolveFeatChoice($data['general_feat'] ?? '', 'general_feat', $this->getCanonicalGeneralFeatCandidates()),
      $this->resolveFeatChoice($data['background_skill_feat'] ?? '', 'background_feat', $this->getCanonicalSkillFeatCandidates()),
    ];

    foreach ($selected_feat_fields as $resolved_feat) {
      if ($resolved_feat !== NULL) {
        $feats[] = $resolved_feat;
      }
    }

    $feats = $this->dedupeFeatureEntries($feats);

    return array_replace($existing, [
      'ancestryFeatures' => $ancestry_features,
      'classFeatures' => $class_features,
      'feats' => $feats,
      'featSelections' => $feat_selections,
    ]);
  }

  /**
   * Resolve ancestry feat candidates through the registry-backed feat library.
   *
   * During migration this preserves the existing cross-ancestry heritage merge
   * semantics while switching the canonical source away from feat constants when
   * the shared feat library is available.
   */
  private function getCanonicalAncestryFeatCandidates(string $ancestry_name, string $heritage_id): array {
    if ($this->featLibrary === NULL) {
      return CharacterRulesCatalog::getEligibleAncestryFeats($ancestry_name, $heritage_id);
    }

    $pools = [$ancestry_name];
    if ($heritage_id !== '') {
      $heritage = CharacterRulesCatalog::getHeritageDefinition($ancestry_name, $heritage_id);
      if ($heritage !== NULL && !empty($heritage['cross_ancestry_feat_pool'])) {
        foreach ((array) $heritage['cross_ancestry_feat_pool'] as $pool_ancestry) {
          if (!in_array($pool_ancestry, $pools, TRUE)) {
            $pools[] = $pool_ancestry;
          }
        }
      }
    }

    $feats = [];
    $seen = [];
    foreach ($pools as $pool) {
      foreach ($this->featLibrary->getAncestryFeats((string) $pool) as $feat) {
        $id = (string) ($feat['id'] ?? '');
        if ($id === '' || isset($seen[$id])) {
          continue;
        }
        $seen[$id] = TRUE;
        $feats[] = $feat;
      }
    }

    return $feats;
  }

  /**
   * Resolve class feat candidates through the shared feat library when present.
   */
  public function getCanonicalClassFeatCandidates(string $class_name): array {
    if ($this->featLibrary === NULL) {
      return CharacterRulesCatalog::getClassFeats(strtolower($class_name));
    }

    return $this->featLibrary->getClassFeats($class_name);
  }

  /**
   * Resolve general feat candidates through the shared feat library when present.
   */
  public function getCanonicalGeneralFeatCandidates(): array {
    if ($this->featLibrary === NULL) {
      return CharacterRulesCatalog::getGeneralFeats();
    }

    return $this->featLibrary->getGeneralFeats();
  }

  /**
   * Resolve skill feat candidates through the shared feat library when present.
   */
  private function getCanonicalSkillFeatCandidates(): array {
    if ($this->featLibrary === NULL) {
      return CharacterRulesCatalog::getSkillFeats();
    }

    return $this->featLibrary->getSkillFeats();
  }

  /**
   * Resolve spell catalog reads through the canonical spell service.
   */
  private function getSpellCatalog(): SpellCatalogService {
    if ($this->spellCatalog === NULL) {
      $this->spellCatalog = new SpellCatalogService($this->database);
    }

    return $this->spellCatalog;
  }

  /**
   * Resolve the canonical class subtype key from any stored shape.
   */
  private static function resolveCanonicalSubclass(string $class_key, array $data): string {
    if ($class_key === 'summoner') {
      return SummonerRuntimeService::resolveEidolonType($data);
    }
    if ($class_key === 'magus') {
      return MagusRuntimeService::resolveHybridStudy($data);
    }
    return strtolower(trim((string) (
      $data['subclass'] ?? $data['basicInfo']['subclass'] ?? ''
    )));
  }

  /**
   * Build canonical spell payload from wizard/runtime sources.
   */
  private function buildCanonicalSpellPayload(array $data, string $class_name): array {
    $spells = is_array($data['spells'] ?? NULL) ? $data['spells'] : [];
    if ($spells !== []) {
      if (!is_array($spells['cantrips'] ?? NULL)) {
        $spells['cantrips'] = CharacterDocumentNormalizer::getLegacySelectedCantripIds($data);
      }
      if (!is_array($spells['first_level'] ?? NULL)) {
        $spells['first_level'] = CharacterDocumentNormalizer::getLegacySelectedFirstLevelSpellIds($data);
      }
      return $spells;
    }

    $tradition = SpellCatalogService::resolveClassTradition($class_name, $data);
    $cantrips = CharacterDocumentNormalizer::getLegacySelectedCantripIds($data);
    $first_level = CharacterDocumentNormalizer::getLegacySelectedFirstLevelSpellIds($data);

    if ($tradition === NULL && $cantrips === [] && $first_level === []) {
      return [];
    }

    $class_key = strtolower(trim($class_name));
    $payload = [
      'tradition' => $tradition ?? '',
      'casting_ability' => SpellCatalogService::getClassSpellcastingAbility($class_key),
      'cantrips' => $cantrips,
      'first_level' => $first_level,
    ];

    if (SpellcastingTables::isCaster($class_key)) {
      $subclass = self::resolveCanonicalSubclass($class_key, $data);
      $slots = SpellcastingTables::slots($class_key, 1, $subclass);
      $payload['slots'] = ['cantrips' => $slots['cantrips'], 'first' => $slots[1]];
      if (SpellcastingTables::forClass($class_key)['known_from'] === 'spellbook') {
        $payload['spellbook_size'] = SpellcastingTables::levelOneSelection($class_key, $subclass)['first'];
      }
      if (isset(SpellcastingTables::CLASSES[$class_key]['focus_pool_start'])) {
        $payload['focus_pool_start'] = SpellcastingTables::CLASSES[$class_key]['focus_pool_start'];
      }
    }

    return $payload;
  }

  /**
   * Build a complete canonical skill list for runtime consumers.
   */
  private function buildCanonicalSkillPayload(array $data, array $abilities, int $level, string $class_name, array $deity_features = []): array {
    $stored_skills = is_array($data['skills'] ?? NULL) ? $data['skills'] : [];
    if ($stored_skills !== [] && array_is_list($stored_skills)) {
      return $stored_skills;
    }

    $calculator = new CharacterCalculator();
    $class_key = strtolower(trim($class_name));
    $skill_ranks = [];

    foreach ($stored_skills as $skill_name => $skill_state) {
      $normalized = $this->normalizeSkillName(is_string($skill_name) ? $skill_name : (string) ($skill_state['name'] ?? ''));
      if ($normalized === NULL) {
        continue;
      }
      $rank = is_array($skill_state)
        ? strtolower((string) ($skill_state['proficiency'] ?? $skill_state['proficiencyRank'] ?? $skill_state['rank'] ?? 'untrained'))
        : strtolower((string) $skill_state);
      $skill_ranks[$normalized] = in_array($rank, CharacterCalculator::PROFICIENCY_RANKS, TRUE) ? $rank : 'untrained';
    }

    foreach ((array) (CharacterRulesCatalog::CLASSES[$class_key]['fixed_skills'] ?? []) as $skill_name) {
      $normalized = $this->normalizeSkillName((string) $skill_name);
      if ($normalized !== NULL) {
        $skill_ranks[$normalized] = 'trained';
      }
    }

    $class_skill_choice = $this->normalizeSkillName(
      (string) ($data['class_skill_choice'] ?? '')
    );
    if ($class_skill_choice !== NULL) {
      $skill_ranks[$class_skill_choice] = 'trained';
    }

    foreach ((array) ($data['trained_skills'] ?? []) as $skill_name) {
      $normalized = $this->normalizeSkillName((string) $skill_name);
      if ($normalized !== NULL) {
        $skill_ranks[$normalized] = 'trained';
      }
    }

    foreach ([(string) ($data['background_skill_training'] ?? ''), (string) ($deity_features['divine_skill'] ?? '')] as $skill_name) {
      $normalized = $this->normalizeSkillName($skill_name);
      if ($normalized !== NULL) {
        $skill_ranks[$normalized] = 'trained';
      }
    }

    $skills = [];
    foreach (CharacterCalculator::SKILLS as $skill_key => $ability_key) {
      if ($skill_key === 'lore') {
        continue;
      }
      $ability_score = (int) ($abilities[$ability_key] ?? $abilities[substr($ability_key, 0, 3)] ?? 10);
      $rank = $skill_ranks[$skill_key] ?? 'untrained';
      $skills[] = [
        'name' => ucwords($skill_key),
        'modifier' => $calculator->calculateAbilityModifier($ability_score)
          + $calculator->calculateProficiencyBonus($rank, $level),
        'proficiency' => $rank,
      ];
    }

    $background_lore = trim((string) ($data['background_lore_skill'] ?? ''));
    if ($background_lore !== '') {
      $lore_name = str_ends_with(strtolower($background_lore), ' lore') ? $background_lore : $background_lore . ' Lore';
      $ability_score = (int) ($abilities['intelligence'] ?? $abilities['int'] ?? 10);
      $skills[] = [
        'name' => $lore_name,
        'modifier' => $calculator->calculateAbilityModifier($ability_score) + $calculator->calculateProficiencyBonus('trained', $level),
        'proficiency' => 'trained',
      ];
    }

    return $skills;
  }

  /**
   * Normalize a skill name to CharacterCalculator::SKILLS keys.
   */
  private function normalizeSkillName(string $skill_name): ?string {
    $normalized = strtolower(trim($skill_name));
    if ($normalized === '') {
      return NULL;
    }
    if (isset(CharacterCalculator::SKILLS[$normalized])) {
      return $normalized;
    }

    $collapsed = str_replace([' ', '_'], '', $normalized);
    foreach (array_keys(CharacterCalculator::SKILLS) as $skill_key) {
      if (str_replace(' ', '', strtolower($skill_key)) === $collapsed) {
        return $skill_key;
      }
    }

    return NULL;
  }

  /**
   * Normalize a list of mixed feature payloads into canonical arrays.
   */
  private function normalizeFeatureEntries(array $entries): array {
    $normalized = [];
    foreach ($entries as $entry) {
      if (is_string($entry) && trim($entry) !== '') {
        $normalized[] = [
          'id' => $this->normalizeFeatureIdentifier($entry),
          'name' => $this->quickPlayBuilder->humanizeIdentifier($entry),
          'description' => '',
        ];
        continue;
      }

      if (!is_array($entry)) {
        continue;
      }

      $id = trim((string) ($entry['id'] ?? $entry['name'] ?? ''));
      $name = trim((string) ($entry['name'] ?? $entry['label'] ?? $id));
      if ($id === '' && $name === '') {
        continue;
      }

      $normalized[] = $entry + [
        'id' => $id !== '' ? $this->normalizeFeatureIdentifier($id) : $this->normalizeFeatureIdentifier($name),
        'name' => $name !== '' ? $name : $this->quickPlayBuilder->humanizeIdentifier($id),
        'description' => trim((string) ($entry['description'] ?? $entry['benefit'] ?? $entry['desc'] ?? '')),
      ];
    }

    return $this->dedupeFeatureEntries($normalized);
  }

  /**
   * Reduce stored top-level feat mirrors to compact runtime-friendly refs.
   *
   * The canonical feature payload remains under features.feats during migration,
   * but the legacy top-level feats mirror no longer needs to duplicate full
   * canonical feat definitions.
   *
   * @param array<int, array<string, mixed>> $entries
   *   Normalized feature feat entries.
   *
   * @return array<int, array<string, mixed>>
   *   Compact stored refs.
   */
  private function buildStoredFeatRefs(array $entries): array {
    $stored = [];
    foreach ($entries as $entry) {
      if (!is_array($entry)) {
        continue;
      }

      $id = trim((string) ($entry['id'] ?? ''));
      if ($id === '') {
        continue;
      }

      $stored_entry = [
        'id' => $this->normalizeFeatureIdentifier($id),
        'name' => trim((string) ($entry['name'] ?? $this->quickPlayBuilder->humanizeIdentifier($id))),
      ];

      foreach (['slot_type', 'source_book', 'status', 'implementation', 'review', 'note'] as $key) {
        if (isset($entry[$key]) && is_string($entry[$key]) && trim($entry[$key]) !== '') {
          $stored_entry[$key] = trim((string) $entry[$key]);
        }
      }

      if (isset($entry['feat_params']) && is_array($entry['feat_params']) && $entry['feat_params'] !== []) {
        $stored_entry['feat_params'] = $entry['feat_params'];
      }

      $stored[] = $stored_entry;
    }

    return $stored;
  }

  /**
   * Resolve a selected feat against canonical candidates.
   */
  private function resolveFeatChoice(mixed $selection, string $slot_type, array $candidates): ?array {
    $selected = trim((string) $selection);
    if ($selected === '') {
      return NULL;
    }

    $normalized_selected = $this->normalizeFeatureIdentifier($selected);
    foreach ($candidates as $candidate) {
      $candidate_id = $this->normalizeFeatureIdentifier((string) ($candidate['id'] ?? ''));
      $candidate_name = $this->normalizeFeatureIdentifier((string) ($candidate['name'] ?? ''));
      if ($normalized_selected === $candidate_id || $normalized_selected === $candidate_name) {
        return [
          'id' => $candidate['id'] ?? $normalized_selected,
          'name' => $candidate['name'] ?? $this->quickPlayBuilder->humanizeIdentifier($selected),
          'description' => trim((string) ($candidate['description'] ?? $candidate['benefit'] ?? $candidate['desc'] ?? '')),
          'slot_type' => $slot_type,
          'source_book' => $candidate['source_book'] ?? NULL,
        ];
      }
    }

    return [
      'id' => $normalized_selected,
      'name' => $this->quickPlayBuilder->humanizeIdentifier($selected),
      'description' => '',
      'slot_type' => $slot_type,
    ];
  }

  /**
   * Dedupe normalized feature entries by id/name.
   */
  private function dedupeFeatureEntries(array $entries): array {
    $deduped = [];
    foreach ($entries as $entry) {
      $key = $this->normalizeFeatureIdentifier((string) ($entry['id'] ?? $entry['name'] ?? ''));
      if ($key === '') {
        continue;
      }
      if (!isset($deduped[$key])) {
        $deduped[$key] = $entry;
      }
    }

    return array_values($deduped);
  }

  /**
   * Normalize feature identifiers into hyphenated canonical keys.
   */
  private function normalizeFeatureIdentifier(string $value): string {
    $normalized = strtolower(trim($value));
    $normalized = str_replace('_', '-', $normalized);
    $normalized = preg_replace('/[^a-z0-9\-]+/', '-', $normalized) ?? $normalized;
    $normalized = preg_replace('/-+/', '-', $normalized) ?? $normalized;
    return trim($normalized, '-');
  }

  /**
   * Normalize ability scores from mixed storage shapes.
   */
  private function normalizeAbilityScores(array $data): array {
    $abilities = is_array($data['abilities'] ?? NULL) ? $data['abilities'] : [];

    return [
      'strength' => (int) ($abilities['strength'] ?? $abilities['str'] ?? $data['strength'] ?? 10),
      'dexterity' => (int) ($abilities['dexterity'] ?? $abilities['dex'] ?? $data['dexterity'] ?? 10),
      'constitution' => (int) ($abilities['constitution'] ?? $abilities['con'] ?? $data['constitution'] ?? 10),
      'intelligence' => (int) ($abilities['intelligence'] ?? $abilities['int'] ?? $data['intelligence'] ?? 10),
      'wisdom' => (int) ($abilities['wisdom'] ?? $abilities['wis'] ?? $data['wisdom'] ?? 10),
      'charisma' => (int) ($abilities['charisma'] ?? $abilities['cha'] ?? $data['charisma'] ?? 10),
    ];
  }

  /**
   * Normalize inventory payloads from mixed storage shapes.
   */
  private function normalizeInventoryPayload(array $data): array {
    $inventory = is_array($data['inventory'] ?? NULL) ? $data['inventory'] : [];
    $is_list = !empty($inventory) && array_keys($inventory) === range(0, count($inventory) - 1);
    $currency = is_array($inventory['currency'] ?? NULL) ? $inventory['currency'] : [];

    return CharacterEquipmentSlotHelper::normalizeInventory([
      'worn' => is_array($inventory['worn'] ?? NULL) ? $inventory['worn'] : ['weapons' => [], 'armor' => NULL, 'shield' => NULL, 'accessories' => []],
      'carried' => $is_list ? array_values($inventory) : (is_array($inventory['carried'] ?? NULL) ? $inventory['carried'] : []),
      'currency' => [
        'cp' => (float) ($currency['cp'] ?? $data['cp'] ?? 0),
        'sp' => (float) ($currency['sp'] ?? $data['sp'] ?? 0),
        'gp' => (float) ($currency['gp'] ?? $currency['gold'] ?? $data['gold'] ?? 15),
        'pp' => (float) ($currency['pp'] ?? $data['pp'] ?? 0),
      ],
      'totalBulk' => (float) ($inventory['totalBulk'] ?? $inventory['total_bulk'] ?? 0),
      'encumbrance' => (string) ($inventory['encumbrance'] ?? 'unencumbered'),
    ]);
  }

  /**
   * Executes a typed actor command; the single write entry for actors.
   *
   * Returns a committed actor-command-receipt-v1 receipt, or a typed failure
   * with committed FALSE and no state change (DC-ACTOR-AUTHORITY-20261114).
   */
}
