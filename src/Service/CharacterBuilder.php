<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Builds initial canonical character documents from creation inputs.
 */
final class CharacterBuilder {

  public function __construct(
    private readonly ?DeityService $deityService = NULL,
    private readonly ?CharacterCanonicalizer $canonicalizer = NULL,
    private readonly ?CharacterCompletionService $completionService = NULL,
  ) {}

  public function buildCharacterJson(string $name, string $ancestry_name, string $class_name, array $options = []): array {
    $ancestry = CharacterRulesCatalog::ANCESTRIES[$ancestry_name] ?? CharacterRulesCatalog::ANCESTRIES['Human'];
    $class = CharacterRulesCatalog::CLASSES[$class_name] ?? CharacterRulesCatalog::CLASSES['fighter'];

    // Default ability scores (10 base + ancestry boosts).
    $abilities = [
      'strength' => 10,
      'dexterity' => 10,
      'constitution' => 10,
      'intelligence' => 10,
      'wisdom' => 10,
      'charisma' => 10,
    ];

    // Apply manual ability boosts if provided.
    if (!empty($options['ability_boosts'])) {
      foreach ($options['ability_boosts'] as $ability => $boost) {
        $key = strtolower($ability);
        if (isset($abilities[$key])) {
          $abilities[$key] += (int) $boost;
        }
      }
    }
    else {
      // Apply ancestry boosts automatically.
      foreach ($ancestry['boosts'] as $boost) {
        if ($boost !== 'Free') {
          $key = strtolower($boost);
          if (isset($abilities[$key])) {
            $abilities[$key] += 2;
          }
        }
      }
      // Apply ancestry flaw.
      if (!empty($ancestry['flaw'])) {
        $key = strtolower($ancestry['flaw']);
        if (isset($abilities[$key])) {
          $abilities[$key] -= 2;
        }
      }
    }

    // Calculate modifiers.
    $ability_block = [];
    foreach ($abilities as $key => $score) {
      $ability_block[$key] = [
        'score' => $score,
        'modifier' => intdiv($score - 10, 2),
      ];
    }

    $con_mod = $ability_block['constitution']['modifier'];
    $dex_mod = $ability_block['dexterity']['modifier'];
    $wis_mod = $ability_block['wisdom']['modifier'];

    $hp = $ancestry['hp'] + $class['hp'] + $con_mod;

    $class_proficiencies = [
      'perception' => (string) ($class['proficiencies']['perception'] ?? $class['perception'] ?? 'Trained'),
      'fortitude' => (string) ($class['proficiencies']['fortitude'] ?? $class['fortitude'] ?? 'Trained'),
      'reflex' => (string) ($class['proficiencies']['reflex'] ?? $class['reflex'] ?? 'Trained'),
      'will' => (string) ($class['proficiencies']['will'] ?? $class['will'] ?? 'Trained'),
    ];

    // Proficiency bonus at level 1 = 2 + level for trained, 4 + level for expert.
    $trained = 3; // 2 + level(1)
    $expert = 5;  // 4 + level(1)

    $prof_to_bonus = function (?string $prof, int $ability_mod) use ($trained, $expert): int {
      return match((string) $prof) {
        'Expert' => $expert + $ability_mod,
        'Trained' => $trained + $ability_mod,
        default => $ability_mod,
      };
    };

    // Resolve heritage-granted abilities.
    $heritage_id = $options['heritage'] ?? '';
    $canonical_ancestry = CharacterRulesUtility::resolveAncestryCanonicalName($ancestry_name) ?: $ancestry_name;
    $granted_ability_ids = !empty($heritage_id)
      ? CharacterRulesCatalog::getHeritageGrantedAbilities($canonical_ancestry, $heritage_id)
      : [];
    $granted_reactions = [];
    foreach ($granted_ability_ids as $ability_id) {
      if (isset(CharacterRulesCatalog::HERITAGE_REACTIONS[$ability_id])) {
        $reaction = CharacterRulesCatalog::HERITAGE_REACTIONS[$ability_id];
        $granted_reactions[] = [
          'id'               => $reaction['id'],
          'name'             => $reaction['name'],
          'action_type'      => $reaction['action_type'],
          'trigger'          => $reaction['trigger'],
          'effect'           => $reaction['effect'],
          'description'      => $reaction['description'],
          'reaction_available' => TRUE,
        ];
      }
    }

    // Resolve deity-granted features (Cleric/Champion favored weapon, divine font type).
    $deity_features = [];
    $deity_input = (string) ($options['deity'] ?? '');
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

    // Apply heritage vision_override and traits_add to the character build.
    $effective_vision = $ancestry['vision'] ?? 'normal';
    $effective_traits = $ancestry['traits'] ?? [];
    if ($heritage_id !== '') {
      $heritage_def = CharacterRulesCatalog::getHeritageDefinition($canonical_ancestry, $heritage_id);
      if ($heritage_def !== NULL) {
        if (!empty($heritage_def['vision_override'])) {
          $effective_vision = $heritage_def['vision_override'] === 'low-light'
            ? 'low-light vision'
            : $heritage_def['vision_override'];
        }
        if (!empty($heritage_def['traits_add'])) {
          $effective_traits = CharacterRulesUtility::mergeTraits($effective_traits, $heritage_def['traits_add']);
        }
      }
    }

    return [
      'pf2e_version' => '2.0',
      'character' => [
        'name' => $name,
        'player' => 'Player',
        'level' => 1,
        'experience_points' => 0,
        'hero_points' => 1,
        'ancestry' => [
          'name' => $ancestry_name,
          'heritage' => $options['heritage'] ?? '',
          'size' => $ancestry['size'],
          'speed' => $ancestry['speed'],
          'languages' => $ancestry['languages'],
          'traits' => $effective_traits,
          'ancestry_features' => [
            'darkvision' => $effective_vision === 'darkvision',
            'low_light_vision' => $effective_vision === 'low-light vision',
            'hp' => $ancestry['hp'],
          ],
          'ancestry_feat' => [
            'name' => '',
            'description' => '',
          ],
        ],
        'background' => [
          'name' => $options['background'] ?? '',
          'description' => '',
          'ability_boosts' => [],
          'skill_training' => [],
          'feat' => ['name' => '', 'description' => ''],
        ],
        'class' => [
          'name' => $class_name,
          'subclass' => $options['subclass'] ?? '',
          'key_ability' => $class['key_ability'],
          'hp_per_level' => $class['hp'],
          'proficiencies' => [
            'perception' => $class_proficiencies['perception'],
            'fortitude' => $class_proficiencies['fortitude'],
            'reflex' => $class_proficiencies['reflex'],
            'will' => $class_proficiencies['will'],
          ],
          'class_features' => CharacterProgressionRegistry::CLASS_ADVANCEMENT[$class_name][1]['auto_features'] ?? [],
          'class_feats' => [],
          'skill_feats' => [],
        ],
        'ability_scores' => $ability_block,
        'hit_points' => [
          'max' => $hp,
          'current' => $hp,
          'temporary' => 0,
        ],
        'armor_class' => 10 + $dex_mod,
        'saving_throws' => [
          'fortitude' => [
            'modifier' => $prof_to_bonus($class_proficiencies['fortitude'], $con_mod),
            'proficiency' => $class_proficiencies['fortitude'],
          ],
          'reflex' => [
            'modifier' => $prof_to_bonus($class_proficiencies['reflex'], $dex_mod),
            'proficiency' => $class_proficiencies['reflex'],
          ],
          'will' => [
            'modifier' => $prof_to_bonus($class_proficiencies['will'], $wis_mod),
            'proficiency' => $class_proficiencies['will'],
          ],
        ],
        'perception' => [
          'modifier' => $prof_to_bonus($class_proficiencies['perception'], $wis_mod),
          'proficiency' => $class_proficiencies['perception'],
          'senses' => $effective_vision !== 'normal' ? [ucwords($effective_vision)] : [],
        ],
        'skills' => new \stdClass(),
        'attacks' => ['melee' => [], 'ranged' => []],
        'equipment' => [
          'worn' => ['armor' => NULL, 'other' => []],
          'held' => [],
          'stowed' => [],
          'currency' => ['gold' => 15, 'silver' => 0, 'copper' => 0],
          'bulk' => ['current' => 0, 'encumbered' => 5 + $ability_block['strength']['modifier'], 'max' => 10 + $ability_block['strength']['modifier']],
        ],
        'personality' => [
          'alignment' => $options['alignment'] ?? 'Neutral',
          'deity' => $options['deity'] ?? '',
          'traits' => [],
          'backstory' => $options['backstory'] ?? '',
        ],
        'deity_features' => $deity_features,
        'granted_abilities' => $granted_ability_ids,
        'reactions' => $granted_reactions,
      ],
    ];
  }
  public function buildStoredPayload(string $name, string $ancestry, string $class, array $options): array {
    if ($this->canonicalizer === NULL || $this->completionService === NULL) {
      throw new \LogicException(
        'CharacterBuilder stored-payload dependencies were not configured.'
      );
    }

    $raw_character_data = $this->buildCharacterJson($name, $ancestry, $class, $options);
    $character_data = $this->canonicalizer->canonicalizeCharacterData($raw_character_data);
    $character_data['step'] = (int) ($options['step'] ?? 8);
    $character_data['wizard_complete'] = array_key_exists('wizard_complete', $options)
      ? !empty($options['wizard_complete'])
      : TRUE;

    $scalar_fields = [
      'concept',
      'roleplay_style',
      'motivations',
      'heritage',
      'class_key_ability',
      'class_feat',
      'subclass',
      'alignment',
      'deity',
      'general_feat',
      'age',
      'gender',
      'appearance',
      'personality',
      'backstory',
      'portrait_prompt',
      'arcane_thesis',
      'background_skill_training',
      'background_lore_skill',
      'background_skill_feat',
    ];
    foreach ($scalar_fields as $field) {
      if (array_key_exists($field, $options)) {
        $character_data[$field] = $options[$field];
      }
    }

    $array_fields = [
      'wizard',
      'goals',
      'ancestry_boosts',
      'background_boosts',
      'cantrips',
      'spells_first',
      'free_boosts',
      'trained_skills',
      'gm_equipment_ids',
      'inventory',
      'skills',
      'spells',
      'feats',
      'feat_selections',
      'class_proficiencies',
    ];
    foreach ($array_fields as $field) {
      if (array_key_exists($field, $options) && is_array($options[$field])) {
        $character_data[$field] = $options[$field];
      }
    }

    if (array_key_exists('portrait_generate', $options)) {
      $character_data['portrait_generate'] = !empty($options['portrait_generate']) ? 1 : 0;
    }
    if (array_key_exists('gold', $options)) {
      $character_data['gold'] = (float) $options['gold'];
      if (!empty($character_data['inventory']['currency']) && is_array($character_data['inventory']['currency'])) {
        if (array_key_exists('gp', $character_data['inventory']['currency'])) {
          $character_data['inventory']['currency']['gp'] = (float) $options['gold'];
        }
        if (array_key_exists('gold', $character_data['inventory']['currency'])) {
          $character_data['inventory']['currency']['gold'] = (float) $options['gold'];
        }
      }
    }
    $character_data = $this->completionService->completeCharacterData($character_data, [
      'name' => $name,
      'ancestry' => $ancestry,
      'class' => $class,
    ]);
    if (!empty($character_data['spells']) && is_array($character_data['spells'])) {
      $normalized_spellcasting = SpellCatalogService::normalizeSpellcastingResources(
        $character_data['spells'],
        is_array($character_data['resources'] ?? NULL) ? $character_data['resources'] : [],
        (string) ($character_data['class'] ?? '')
      );
      $character_data['spells'] = $normalized_spellcasting['spells'];
      $character_data['resources'] = $normalized_spellcasting['resources'];
    }

    return $character_data;
  }

}
