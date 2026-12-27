<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Stateless deterministic option selection for quick-play characters.
 */
final class CharacterQuickPlayBuilder {

  public function __construct(
    private readonly ?FeatLibraryService $featLibrary = NULL,
    private readonly ?SpellCatalogService $spellCatalog = NULL,
    private readonly ?NameGeneratorService $nameGenerator = NULL,
  ) {}

  private function getCanonicalClassFeatCandidates(string $class_name): array {
    return $this->featLibrary !== NULL
      ? $this->featLibrary->getClassFeats($class_name)
      : CharacterRulesCatalog::getClassFeats($class_name);
  }

  private function getCanonicalGeneralFeatCandidates(): array {
    return $this->featLibrary !== NULL
      ? $this->featLibrary->getGeneralFeats()
      : CharacterRulesCatalog::getGeneralFeats();
  }

  private function getSpellsByTradition(string $tradition, int $level): array {
    if ($this->spellCatalog === NULL) {
      throw new \LogicException('Quick-play spell construction requires SpellCatalogService.');
    }
    return $this->spellCatalog->getSpellsByTradition($tradition, $level);
  }

  public function buildQuickPlayCompletionOptions(
    string $name,
    string $class_id,
    int $class_index,
    string $ancestry_name,
    string $background_id,
    string $background_name,
    string $alignment
  ): array {
    $ancestry_machine_id = strtolower(str_replace(' ', '-', $ancestry_name));
    $heritage_id = $this->selectQuickPlayHeritage($ancestry_name);
    $class_key_ability = $this->selectQuickPlayClassKeyAbility($class_id);
    $class_skill_choice = $this->selectQuickPlayClassSkill($class_id, $class_key_ability);
    $subclass = $this->selectQuickPlaySubclass($class_id);
    $arcane_thesis = $class_id === 'wizard' ? $this->selectQuickPlayArcaneThesis() : '';
    $ancestry_boosts = $this->selectQuickPlayAncestryBoosts($ancestry_machine_id, $heritage_id, $class_id);
    $background_boosts = $this->selectQuickPlayBackgroundBoosts($background_id, $class_id);
    $free_boosts = $this->selectQuickPlayFreeBoosts($class_id, $class_key_ability);
    $ability_tracker = new AbilityScoreTracker();
    $ability_input = [
      'ancestry' => $ancestry_machine_id,
      'heritage' => $heritage_id,
      'ancestry_boosts' => $ancestry_boosts,
      'background' => $background_id,
      'background_boosts' => $background_boosts,
      'class' => $class_id,
      'class_key_ability' => $class_key_ability,
      'free_boosts' => $free_boosts,
    ];
    $ability_calculation = $ability_tracker->calculateAbilityScores($ability_input);
    $ability_boosts = [];
    foreach (($ability_calculation['scores'] ?? []) as $ability => $score) {
      $ability_boosts[$ability] = (int) $score - 10;
    }

    $class_feat = $this->selectQuickPlayClassFeat($class_id);
    $general_feat = $this->selectQuickPlayGeneralFeat($class_id);
    $deity = $this->selectQuickPlayDeity($class_id, $alignment);
    $trained_skills = $this->selectQuickPlaySkills(
      $class_id,
      $background_id,
      (array) ($ability_calculation['modifiers'] ?? [])
    );
    $spell_data = $this->buildQuickPlaySpellData($class_id, $subclass);
    $equipment_data = EquipmentCatalogService::buildQuickPlayEquipmentData(
      $class_id,
      (int) (($ability_calculation['scores']['strength'] ?? 10))
    );
    $gender = $this->selectQuickPlayGenderPresentation($class_index);
    $appearance = $this->buildQuickPlayAppearance($ancestry_name, $class_id, $class_index);
    $personality = $this->buildQuickPlayPersonality($class_id);
    $backstory = sprintf(
      '%s trained as a %s before answering the call to adventure as a %s.',
      $name,
      $background_name,
      $this->humanizeIdentifier($class_id)
    );
    $concept = sprintf('%s %s ready for immediate play.', $ancestry_name, $this->humanizeIdentifier($class_id));
    $portrait_prompt = sprintf(
      '%s %s, %s background, %s, %s, fantasy portrait, Pathfinder 2E adventurer',
      $ancestry_name,
      $this->humanizeIdentifier($class_id),
      $background_name,
      $appearance,
      $personality
    );

    $wizard = [
      'step' => 8,
      'name' => $name,
      'concept' => $concept,
      'level' => 1,
      'experience_points' => 0,
      'ancestry' => $ancestry_machine_id,
      'heritage' => $heritage_id,
      'ancestry_boosts' => $ancestry_boosts,
      'background' => $background_id,
      'background_boosts' => $background_boosts,
      'class' => $class_id,
      'class_key_ability' => $class_key_ability,
      'class_skill_choice' => $class_skill_choice,
      'class_feat' => $class_feat,
      'subclass' => $subclass,
      'cantrips' => $spell_data['cantrips'],
      'spells_first' => $spell_data['spells_first'],
      'free_boosts' => $free_boosts,
      'trained_skills' => $trained_skills,
      'alignment' => $this->normalizeAlignmentCode($alignment),
      'deity' => $deity,
      'general_feat' => $general_feat,
      'age' => (string) (24 + ($class_index % 9)),
      'gender' => $gender,
      'appearance' => $appearance,
      'personality' => $personality,
      'roleplay_style' => 'balanced',
      'backstory' => $backstory,
      'portrait_generate' => 1,
      'portrait_prompt' => $portrait_prompt,
      'gold' => $equipment_data['gold'],
      'hero_points' => 1,
      'gm_equipment_ids' => $equipment_data['ids'],
      'gm_chat' => ['messages' => []],
    ];
    if ($arcane_thesis !== '') {
      $wizard['arcane_thesis'] = $arcane_thesis;
    }

    $background = CharacterRulesCatalog::BACKGROUNDS[$background_id] ?? [];
    $skills = $this->buildQuickPlaySkillMap(
      array_values(array_filter(array_merge(
        [$class_skill_choice],
        $trained_skills
      ))),
      (string) ($background['skill'] ?? '')
    );
    $feats = $this->buildQuickPlayFeatList($class_id, $class_feat, $general_feat, (string) ($background['feat'] ?? ''));

    return [
      'wizard' => $wizard,
      'ability_boosts' => $ability_boosts,
      'heritage' => $heritage_id,
      'ancestry_boosts' => $ancestry_boosts,
      'background_boosts' => $background_boosts,
      'class_key_ability' => $class_key_ability,
      'class_skill_choice' => $class_skill_choice,
      'class_feat' => $class_feat,
      'subclass' => $subclass,
      'free_boosts' => $free_boosts,
      'trained_skills' => $trained_skills,
      'alignment' => $alignment,
      'deity' => $deity,
      'general_feat' => $general_feat,
      'age' => $wizard['age'],
      'gender' => $gender,
      'appearance' => $appearance,
      'personality' => $personality,
      'backstory' => $backstory,
      'concept' => $concept,
      'portrait_generate' => 1,
      'portrait_prompt' => $portrait_prompt,
      'gm_equipment_ids' => $equipment_data['ids'],
      'inventory' => $equipment_data['inventory'],
      'gold' => $equipment_data['gold'],
      'skills' => $skills,
      'spells' => $spell_data['spells'],
      'feats' => $feats,
      'background_skill_training' => (string) ($background['skill'] ?? ''),
      'background_lore_skill' => (string) ($background['lore'] ?? ''),
      'background_skill_feat' => (string) ($background['feat'] ?? ''),
      'arcane_thesis' => $arcane_thesis,
    ];
  }

  public function selectQuickPlayClassFeat(string $class_id): string {
    $excluded = [
      'monster-hunter',
      'staff-nexus',
      'eldritch-trickster-racket',
      'mastermind-racket',
      'domain-initiate',
    ];
    $fallback = '';
    foreach ($this->getCanonicalClassFeatCandidates($class_id) as $feat) {
      $feat_id = trim((string) ($feat['id'] ?? ''));
      if ($feat_id === '' || in_array($feat_id, $excluded, TRUE)) {
        continue;
      }
      if ($fallback === '') {
        $fallback = $feat_id;
      }
      $level = (int) ($feat['level'] ?? 1);
      $prerequisites = strtolower(trim((string) ($feat['prerequisites'] ?? 'none')));
      if ($level <= 1 && ($prerequisites === '' || $prerequisites === 'none')) {
        return $feat_id;
      }
    }

    return $fallback;
  }

  public function selectQuickPlayGeneralFeat(string $class_id): string {
    $preferred = match ($class_id) {
      'bard', 'rogue', 'ranger', 'swashbuckler' => 'fleet',
      default => 'toughness',
    };
    foreach ($this->getCanonicalGeneralFeatCandidates() as $feat) {
      if (($feat['id'] ?? '') === $preferred) {
        return $preferred;
      }
    }
    foreach ($this->getCanonicalGeneralFeatCandidates() as $feat) {
      $feat_id = trim((string) ($feat['id'] ?? ''));
      $prerequisites = strtolower(trim((string) ($feat['prerequisites'] ?? 'none')));
      if ($feat_id !== '' && ($prerequisites === '' || $prerequisites === 'none')) {
        return $feat_id;
      }
    }
    return '';
  }

  public function buildQuickPlaySpellData(string $class_id, string $subclass): array {
    $tradition = SpellCatalogService::resolveClassTradition($class_id, ['subclass' => $subclass]);
    if ($tradition === NULL || !SpellcastingTables::isCaster($class_id)) {
      return [
        'cantrips' => [],
        'spells_first' => [],
        'spells' => [],
      ];
    }

    $selection = SpellcastingTables::levelOneSelection($class_id, $subclass);
    $cantrip_ids = array_column(array_slice($this->getSpellsByTradition($tradition, 0), 0, $selection['cantrips']), 'id');
    $first_rank = $this->getSpellsByTradition($tradition, 1);
    // A specialist's school spells come first, then any others.
    usort($first_rank, static fn(array $a, array $b): int => (strtolower((string) ($b['school'] ?? '')) === $subclass) <=> (strtolower((string) ($a['school'] ?? '')) === $subclass));
    $first_ids = array_column(array_slice($first_rank, 0, $selection['first']), 'id');

    return SpellCatalogService::buildSpellSelectionPayload($class_id, $tradition, $cantrip_ids, $first_ids, $subclass);
  }

  public function buildQuickPlaySkillMap(array $trained_skills, string $background_skill): array {
    $skills = [];
    foreach ($trained_skills as $skill_name) {
      $skills[strtolower($skill_name)] = 'trained';
    }
    if ($background_skill !== '') {
      $skills[strtolower($background_skill)] = 'trained';
    }
    return $skills;
  }

  public function buildQuickPlayFeatList(string $class_id, string $class_feat_id, string $general_feat_id, string $background_feat_name): array {
    $feats = [];
    foreach ($this->getCanonicalClassFeatCandidates($class_id) as $feat) {
      if (($feat['id'] ?? '') === $class_feat_id) {
        $feats[] = [
          'id' => $class_feat_id,
          'name' => (string) ($feat['name'] ?? $class_feat_id),
          'source' => 'class',
        ];
        break;
      }
    }
    foreach ($this->getCanonicalGeneralFeatCandidates() as $feat) {
      if (($feat['id'] ?? '') === $general_feat_id) {
        $feats[] = [
          'id' => $general_feat_id,
          'name' => (string) ($feat['name'] ?? $general_feat_id),
          'source' => 'general',
        ];
        break;
      }
    }
    if ($background_feat_name !== '') {
      $feats[] = [
        'id' => strtolower(str_replace([' ', '(', ')'], ['-', '', ''], $background_feat_name)),
        'name' => $background_feat_name,
        'source' => 'background',
      ];
    }
    return $feats;
  }

  public function selectQuickPlayHeritage(string $ancestry_name): string {
    $heritages = CharacterRulesCatalog::HERITAGES[$ancestry_name] ?? [];
    return (string) (($heritages[0]['id'] ?? ''));
  }

  public function selectQuickPlayClassKeyAbility(string $class_id): string {
    $raw_key_ability = CharacterRulesCatalog::CLASSES[$class_id]['key_ability'] ?? 'strength';
    if (is_array($raw_key_ability)) {
      $raw_key_ability = (string) ($raw_key_ability[0] ?? 'strength');
    }
    if (str_contains((string) $raw_key_ability, ' or ')) {
      $raw_key_ability = explode(' or ', (string) $raw_key_ability)[0];
    }

    return match ($class_id) {
      'fighter' => 'strength',
      'ranger' => 'dexterity',
      'rogue' => 'dexterity',
      default => $this->normalizeAbilityLabel((string) $raw_key_ability),
    };
  }

  public function selectQuickPlayClassSkill(string $class_id, string $class_key_ability = ''): string {
    $options = array_map(
      fn(mixed $skill): string => strtolower((string) $skill),
      (array) (CharacterRulesCatalog::CLASSES[$class_id]['skill_choice']['options'] ?? [])
    );
    if ($options === []) {
      return '';
    }

    $preferred = strtolower(trim($class_key_ability)) === 'dexterity'
      ? 'acrobatics'
      : 'athletics';
    return in_array($preferred, $options, TRUE) ? $preferred : $options[0];
  }

  public function selectQuickPlayAncestryBoosts(string $ancestry_machine_id, string $heritage_id, string $class_id): array {
    $config = CharacterRulesCatalog::getAncestryBoostConfig($ancestry_machine_id, $heritage_id);
    $fixed = array_map([$this, 'normalizeAbilityLabel'], (array) ($config['fixed_boosts'] ?? []));
    $selected = [];
    foreach ($this->getQuickPlayAbilityPriorities($class_id) as $ability) {
      if (in_array($ability, $selected, TRUE) || in_array($ability, $fixed, TRUE)) {
        continue;
      }
      $selected[] = $ability;
      if (count($selected) >= (int) ($config['free_boosts'] ?? 0)) {
        break;
      }
    }
    return $selected;
  }

  public function selectQuickPlayBackgroundBoosts(string $background_id, string $class_id): array {
    $background = CharacterRulesCatalog::BACKGROUNDS[$background_id] ?? [];
    $fixed = $this->normalizeAbilityLabel((string) ($background['fixed_boost'] ?? 'strength'));
    foreach ($this->getQuickPlayAbilityPriorities($class_id) as $ability) {
      if ($ability === $fixed) {
        continue;
      }
      return [$ability];
    }
    return [];
  }

  public function selectQuickPlayFreeBoosts(string $class_id, string $class_key_ability): array {
    $selected = [];
    $priorities = array_values(array_unique(array_merge([$class_key_ability], $this->getQuickPlayAbilityPriorities($class_id))));
    foreach ($priorities as $ability) {
      if (in_array($ability, $selected, TRUE)) {
        continue;
      }
      $selected[] = $ability;
      if (count($selected) >= 4) {
        break;
      }
    }
    return $selected;
  }

  public function getQuickPlayAbilityPriorities(string $class_id): array {
    return match ($class_id) {
      'barbarian', 'fighter', 'champion' => ['strength', 'constitution', 'dexterity', 'wisdom', 'charisma', 'intelligence'],
      'rogue', 'swashbuckler' => ['dexterity', 'charisma', 'constitution', 'wisdom', 'intelligence', 'strength'],
      'ranger' => ['dexterity', 'wisdom', 'constitution', 'strength', 'intelligence', 'charisma'],
      'monk' => ['dexterity', 'wisdom', 'constitution', 'strength', 'charisma', 'intelligence'],
      'bard', 'sorcerer', 'oracle', 'summoner' => ['charisma', 'dexterity', 'constitution', 'wisdom', 'intelligence', 'strength'],
      'wizard', 'witch', 'inventor', 'investigator', 'alchemist' => ['intelligence', 'dexterity', 'constitution', 'wisdom', 'charisma', 'strength'],
      'cleric', 'druid' => ['wisdom', 'constitution', 'dexterity', 'charisma', 'strength', 'intelligence'],
      'magus' => ['intelligence', 'strength', 'dexterity', 'constitution', 'wisdom', 'charisma'],
      default => ['strength', 'dexterity', 'constitution', 'wisdom', 'intelligence', 'charisma'],
    };
  }

  public function selectQuickPlaySubclass(string $class_id): string {
    return match ($class_id) {
      'sorcerer' => array_key_first(CharacterRulesCatalog::SORCERER_BLOODLINES) ?? '',
      'witch' => array_key_first(CharacterRulesCatalog::WITCH_PATRONS) ?? '',
      'wizard' => array_key_first(CharacterRulesCatalog::ARCANE_SCHOOLS) ?? '',
      'summoner', 'magus' => (string) (
        CharacterRulesCatalog::CLASSES[$class_id]['subclass']['options'][0]['id']
        ?? ''
      ),
      default => '',
    };
  }

  public function selectQuickPlayArcaneThesis(): string {
    $options = CharacterRulesCatalog::CLASSES['wizard']['arcane_thesis']['options'] ?? [];
    return (string) (array_key_first($options) ?? '');
  }

  public function selectQuickPlayDeity(string $class_id, string $alignment): string {
    return match ($class_id) {
      'cleric' => 'Sarenrae',
      'champion' => 'Iomedae',
      'oracle' => 'Pharasma',
      default => str_contains($alignment, 'Good') ? 'Guided by mercy and duty' : 'Guided by practical balance',
    };
  }

  public function selectQuickPlaySkills(string $class_id, string $background_id, array $modifiers): array {
    $class_data = CharacterRulesCatalog::CLASSES[$class_id] ?? [];
    $background_skill = (string) (CharacterRulesCatalog::BACKGROUNDS[$background_id]['skill'] ?? '');
    $class_skill_choice = ucwords($this->selectQuickPlayClassSkill(
      $class_id,
      $this->selectQuickPlayClassKeyAbility($class_id)
    ));
    $base_count = (int) ($class_data['trained_skills'] ?? 3);
    $int_modifier = (int) ($modifiers['intelligence'] ?? 0);
    $required = max(1, $base_count + $int_modifier);
    $selected = [];
    $priority_map = [
      'strength' => ['Athletics'],
      'dexterity' => ['Acrobatics', 'Stealth', 'Thievery'],
      'constitution' => ['Athletics', 'Medicine'],
      'intelligence' => ['Arcana', 'Crafting', 'Occultism', 'Society'],
      'wisdom' => ['Medicine', 'Nature', 'Religion', 'Survival'],
      'charisma' => ['Diplomacy', 'Intimidation', 'Performance', 'Deception'],
    ];
    foreach ($this->getQuickPlayAbilityPriorities($class_id) as $ability) {
      foreach ($priority_map[$ability] ?? [] as $skill) {
        if ($skill === $background_skill
          || $skill === $class_skill_choice
          || in_array($skill, $selected, TRUE)) {
          continue;
        }
        $selected[] = $skill;
        if (count($selected) >= $required) {
          return $selected;
        }
      }
    }

    $all_skills = ['Acrobatics', 'Arcana', 'Athletics', 'Crafting', 'Deception', 'Diplomacy', 'Intimidation', 'Medicine', 'Nature', 'Occultism', 'Performance', 'Religion', 'Society', 'Stealth', 'Survival', 'Thievery'];
    foreach ($all_skills as $skill) {
      if ($skill === $background_skill
        || $skill === $class_skill_choice
        || in_array($skill, $selected, TRUE)) {
        continue;
      }
      $selected[] = $skill;
      if (count($selected) >= $required) {
        break;
      }
    }

    return $selected;
  }

  public function selectQuickPlayGenderPresentation(int $class_index): string {
    $options = ['she/her', 'he/him', 'they/them'];
    return $options[$class_index % count($options)];
  }

  public function buildQuickPlayAppearance(string $ancestry_name, string $class_id, int $class_index): string {
    $accents = ['weathered leathers', 'carefully maintained kit', 'travel-stained cloak', 'well-worn adventuring gear'];
    return sprintf(
      '%s %s with %s and an alert, dungeon-ready posture.',
      strtolower($ancestry_name),
      strtolower($this->humanizeIdentifier($class_id)),
      $accents[$class_index % count($accents)]
    );
  }

  public function buildQuickPlayPersonality(string $class_id): string {
    return match ($class_id) {
      'bard', 'swashbuckler' => 'Quick-witted, confident, and eager to keep the party moving.',
      'cleric', 'champion', 'oracle' => 'Steady, compassionate, and committed to protecting allies.',
      'rogue', 'investigator' => 'Observant, skeptical, and always looking for the angle others miss.',
      'wizard', 'witch', 'alchemist', 'inventor', 'magus' => 'Curious, methodical, and confident in hard-won expertise.',
      default => 'Practical, brave, and ready to press deeper into danger.',
    };
  }

  public function normalizeAbilityLabel(string $ability): string {
    $ability = strtolower(trim($ability));
    return AbilityScoreTracker::ABILITY_MAP[$ability] ?? $ability;
  }

  public function normalizeAlignmentCode(string $alignment): string {
    return match ($alignment) {
      'Lawful Good' => 'LG',
      'Neutral Good' => 'NG',
      'Chaotic Good' => 'CG',
      'Lawful Neutral' => 'LN',
      'Neutral' => 'N',
      'Chaotic Neutral' => 'CN',
      'Lawful Evil' => 'LE',
      'Neutral Evil' => 'NE',
      'Chaotic Evil' => 'CE',
      default => 'N',
    };
  }

  public function humanizeIdentifier(string $value): string {
    return ucwords(str_replace(['-', '_'], ' ', $value));
  }
  public function buildQuickPlayCharacterProfile(string $class_id, int $class_index, int $owner_uid = 0): array {
    $ancestries = array_keys(CharacterRulesCatalog::ANCESTRIES);
    $background_ids = array_keys(CharacterRulesCatalog::BACKGROUNDS);
    $alignment_cycle = [
      'Lawful Good',
      'Neutral Good',
      'Chaotic Good',
      'Lawful Neutral',
      'Neutral',
      'Chaotic Neutral',
    ];

    $ancestry = $ancestries[$class_index % max(1, count($ancestries))] ?? 'Human';
    $background_id = $background_ids[$class_index % max(1, count($background_ids))] ?? '';
    $background_name = $background_id !== ''
      ? (string) (CharacterRulesCatalog::BACKGROUNDS[$background_id]['name'] ?? $this->humanizeIdentifier($background_id))
      : '';
    $alignment = $alignment_cycle[$class_index % count($alignment_cycle)];
    $class_name = $this->humanizeIdentifier($class_id);
    $name_seed = ((int) $owner_uid * 100) + $class_index + 1;
    $suggested_name = $this->nameGenerator !== NULL
      ? $this->nameGenerator->generateWithSeed($ancestry, $name_seed, TRUE)
      : ['name' => $class_name . ' Adventurer'];
    $name = trim((string) ($suggested_name['name'] ?? ''));
    if ($name === '') {
      $name = $class_name . ' Adventurer';
    }

    $completion = $this->buildQuickPlayCompletionOptions(
      $name,
      $class_id,
      $class_index,
      $ancestry,
      $background_id,
      $background_name,
      $alignment
    );

    return [
      'name' => $name,
      'ancestry' => $ancestry,
      'options' => array_merge([
        'alignment' => $alignment,
        'background' => $background_name,
        'backstory' => sprintf('GM-generated quick-play %s prepared for immediate campaign entry.', $class_name),
        'concept' => sprintf('Quick-play %s ready for the tavern.', $class_name),
        'roleplay_style' => 'balanced',
        'step' => 8,
        'wizard_complete' => TRUE,
      ], $completion),
    ];
  }

}
