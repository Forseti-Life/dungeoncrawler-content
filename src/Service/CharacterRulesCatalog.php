<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical PF2e character rules catalog.
 *
 * Canonical character rules catalog. Legacy facades may expose compatibility
 * aliases, but this catalog owns the dataset.
 */
final class CharacterRulesCatalog {

  /**
   * PF2e ancestries with base stats.
   */
  public const ANCESTRIES = [
    'Human' => [
      'hp' => 8,
      'size' => 'Medium',
      'speed' => 25,
      'boosts' => ['Free', 'Free'],
      'languages' => ['Common'],
      'traits' => ['Human', 'Humanoid'],
      'vision' => 'normal',
      // Human-specific bonuses: +1 trained skill, +1 skill feat, and one
      // additional language slot for every positive Int modifier point.
      'special' => [
        'extra_trained_skill'       => 1,
        'extra_skill_feat'          => 1,
        'bonus_language_per_int'    => 1,
      ],
    ],
    'Elf' => ['hp' => 6, 'size' => 'Medium', 'speed' => 30, 'boosts' => ['Dexterity', 'Intelligence'], 'flaw' => 'Constitution', 'languages' => ['Common', 'Elven'], 'traits' => ['Elf', 'Humanoid'], 'vision' => 'low-light vision'],
    'Dwarf' => [
      'hp' => 10,
      'size' => 'Medium',
      'speed' => 20,
      'boosts' => ['Constitution', 'Wisdom', 'Free'],
      'flaw' => 'Charisma',
      'languages' => ['Common', 'Dwarven'],
      'traits' => ['Dwarf', 'Humanoid'],
      'vision' => 'darkvision',
      // One bonus language per positive Intelligence modifier point.
      'bonus_language_pool' => ['Gnomish', 'Goblin', 'Jotun', 'Orcish', 'Terran', 'Undercommon'],
      'bonus_language_source' => 'intelligence_modifier',
      // Every dwarf receives a free Clan Dagger at character creation (taboo to sell).
      'starting_equipment' => ['clan-dagger'],
    ],
    'Gnome' => [
      'hp' => 8, 'size' => 'Small', 'speed' => 25,
      // Two fixed boosts + one free boost; free boost may not duplicate Con or Cha.
      'boosts' => ['Constitution', 'Charisma', 'Free'],
      'flaw' => 'Strength',
      'languages' => ['Common', 'Gnomish', 'Sylvan'],
      'traits' => ['Gnome', 'Humanoid'],
      'vision' => 'low-light vision',
      'special' => [
        // One additional language slot per positive Intelligence modifier point.
        'bonus_language_per_int'     => 1,
        'bonus_language_options'     => ['Draconic', 'Dwarven', 'Elven', 'Goblin', 'Jotun', 'Orcish'],
        // One slot may instead be spent on a single DM-approved uncommon language.
        'bonus_language_uncommon_ok' => TRUE,
      ],
    ],
    'Goblin' => ['hp' => 6, 'size' => 'Small', 'speed' => 25, 'boosts' => ['Dexterity', 'Charisma', 'Free'], 'flaw' => 'Wisdom', 'languages' => ['Common', 'Goblin'], 'traits' => ['Goblin', 'Humanoid'], 'vision' => 'darkvision'],
    'Halfling' => [
      'hp' => 6,
      'size' => 'Small',
      'speed' => 25,
      'boosts' => ['Dexterity', 'Wisdom', 'Free'],
      'flaw' => 'Strength',
      'languages' => ['Common', 'Halfling'],
      'traits' => ['Halfling', 'Humanoid'],
      'vision' => 'normal',
      // Halfling Luck and Keen Eyes are automatically granted to all halflings.
      'special' => [
        'auto_grant_feats' => ['halfling-luck', 'keen-eyes'],
      ],
    ],
    'Half-Elf' => ['hp' => 8, 'size' => 'Medium', 'speed' => 25, 'boosts' => ['Free', 'Free'], 'languages' => ['Common', 'Elven'], 'traits' => ['Human', 'Elf', 'Humanoid', 'Half-Elf'], 'vision' => 'low-light vision'],
    'Half-Orc' => ['hp' => 8, 'size' => 'Medium', 'speed' => 25, 'boosts' => ['Free', 'Free'], 'languages' => ['Common', 'Orcish'], 'traits' => ['Human', 'Orc', 'Humanoid', 'Half-Orc'], 'vision' => 'low-light vision'],
    'Leshy' => ['hp' => 8, 'size' => 'Small', 'speed' => 25, 'boosts' => ['Constitution', 'Wisdom'], 'flaw' => 'Intelligence', 'languages' => ['Common', 'Sylvan'], 'traits' => ['Leshy', 'Plant', 'Humanoid'], 'vision' => 'low-light vision'],
    'Orc' => [
      'hp' => 10, 'size' => 'Medium', 'speed' => 25,
      'boosts' => ['Strength', 'Free'],
      'languages' => ['Common', 'Orcish'],
      'traits' => ['Orc', 'Humanoid'],
      'vision' => 'darkvision',
      // Orc has no ability flaw (APG distinction).
    ],
    'Catfolk' => [
      'hp' => 8, 'size' => 'Medium', 'speed' => 25,
      'boosts' => ['Dexterity', 'Charisma'], 'flaw' => 'Wisdom',
      'languages' => ['Common', 'Amurrun'],
      'traits' => ['Catfolk', 'Humanoid'],
      'vision' => 'low-light vision',
      'special' => [
        // Halve falling damage and do not land Prone from any fall.
        'land_on_your_feet' => TRUE,
      ],
    ],
    'Kobold' => [
      'hp' => 6, 'size' => 'Small', 'speed' => 25,
      'boosts' => ['Dexterity', 'Charisma'], 'flaw' => 'Constitution',
      'languages' => ['Common', 'Draconic'],
      'traits' => ['Kobold', 'Humanoid'],
      'vision' => 'darkvision',
      'special' => [
        // Player selects one entry from KOBOLD_DRACONIC_EXEMPLAR_TABLE at L1.
        'draconic_exemplar' => TRUE,
      ],
    ],
    'Ratfolk' => [
      'hp' => 6, 'size' => 'Small', 'speed' => 25,
      'boosts' => ['Dexterity', 'Intelligence'], 'flaw' => 'Strength',
      'languages' => ['Common', 'Ysoki'],
      'traits' => ['Ratfolk', 'Humanoid'],
      'vision' => 'low-light vision',
    ],
    'Tengu' => [
      'hp' => 6, 'size' => 'Medium', 'speed' => 25,
      'boosts' => ['Dexterity', 'Free'],
      'languages' => ['Common', 'Tengu'],
      'traits' => ['Tengu', 'Humanoid'],
      'vision' => 'low-light vision',
      'special' => [
        // All tengus have this unarmed attack from birth (not heritage-gated).
        'sharp_beak' => [
          'damage' => '1d6', 'type' => 'piercing',
          'group' => 'brawling',
          'traits' => ['finesse', 'unarmed'],
        ],
      ],
    ],
  ];

  /**
   * Canonical creature trait catalog — all valid trait strings.
   *
   * Derived from the union of all ANCESTRIES['traits'] arrays.
   * Trait comparison is case-sensitive; only strings in this list are valid.
   */
  public const TRAIT_CATALOG = [
    'Aasimar',
    'Catfolk',
    'Changeling',
    'Dhampir',
    'Duskwalker',
    'Dwarf',
    'Elf',
    'Gnome',
    'Goblin',
    'Half-Elf',
    'Half-Orc',
    'Halfling',
    'Human',
    'Humanoid',
    'Kobold',
    'Leshy',
    'Orc',
    'Plant',
    'Ratfolk',
    'Tengu',
    'Tiefling',
  ];

  /**
   * Curated advanced weapon options used by Weapon Proficiency.
   */
  public const ADVANCED_WEAPON_OPTIONS = [
    'aldori-dueling-sword' => 'Aldori Dueling Sword',
    'dwarven-waraxe' => 'Dwarven Waraxe',
    'dwarven-dorn-dergar' => 'Dwarven Dorn-Dergar',
    'flickmace' => 'Flickmace',
    'gnome-hooked-hammer' => 'Gnome Hooked Hammer',
    'halfling-sling-staff' => 'Halfling Sling Staff',
  ];

  /**
   * Curated uncommon weapon options used by Unconventional Weaponry.
   */
  public const UNCONVENTIONAL_WEAPON_OPTIONS = [
    'aldori-dueling-sword' => 'Aldori Dueling Sword',
    'dwarven-waraxe' => 'Dwarven Waraxe',
    'flickmace' => 'Flickmace',
    'gnome-hooked-hammer' => 'Gnome Hooked Hammer',
    'halfling-sling-staff' => 'Halfling Sling Staff',
    'orc-knuckle-dagger' => 'Orc Knuckle Dagger',
  ];

  /**
   * PF2e backgrounds (core + APG subset).
   *
   * Each background grants: 1 fixed ability boost (auto-applied) + 1 free
   * ability boost (player choice, must differ from fixed), 1 skill training,
   * 1 lore skill, and 1 skill feat.
   */
  public const BACKGROUNDS = [
    'acolyte' => [
      'id' => 'acolyte',
      'name' => 'Acolyte',
      'description' => 'You spent your early days in a religious monastery or cloister.',
      'fixed_boost' => 'wis',
      'skill' => 'Religion',
      'feat' => 'Student of the Canon',
      'lore' => 'Scribing Lore',
    ],
    'acrobat' => [
      'id' => 'acrobat',
      'name' => 'Acrobat',
      'description' => 'You trained as a tumbler, aerialist, or gymnast, performing breathtaking feats.',
      'fixed_boost' => 'dex',
      'skill' => 'Acrobatics',
      'feat' => 'Steady Balance',
      'lore' => 'Circus Lore',
    ],
    'animal_whisperer' => [
      'id' => 'animal_whisperer',
      'name' => 'Animal Whisperer',
      'description' => 'You have a natural affinity for animals and have spent time learning their ways.',
      'fixed_boost' => 'wis',
      'skill' => 'Nature',
      'feat' => 'Train Animal',
      'lore' => 'Plains Lore',
    ],
    'artisan' => [
      'id' => 'artisan',
      'name' => 'Artisan',
      'description' => 'You served as an apprentice to a master artisan and learned the intricacies of a craft.',
      'fixed_boost' => 'str',
      'skill' => 'Crafting',
      'feat' => 'Specialty Crafting',
      'lore' => 'Guild Lore',
    ],
    'barkeep' => [
      'id' => 'barkeep',
      'name' => 'Barkeep',
      'description' => 'You tended bar, serving drinks and managing the locals at a tavern or inn.',
      'fixed_boost' => 'cha',
      'skill' => 'Diplomacy',
      'feat' => 'Hobnobber',
      'lore' => 'Alcohol Lore',
    ],
    'criminal' => [
      'id' => 'criminal',
      'name' => 'Criminal',
      'description' => 'You have a history of breaking the law and living in the criminal underworld.',
      'fixed_boost' => 'dex',
      'skill' => 'Stealth',
      'feat' => 'Experienced Smuggler',
      'lore' => 'Underworld Lore',
    ],
    'entertainer' => [
      'id' => 'entertainer',
      'name' => 'Entertainer',
      'description' => 'You performed before crowds, earning your coin through art and panache.',
      'fixed_boost' => 'cha',
      'skill' => 'Performance',
      'feat' => 'Fascinating Performance',
      'lore' => 'Theater Lore',
    ],
    'farmhand' => [
      'id' => 'farmhand',
      'name' => 'Farmhand',
      'description' => 'You grew up in a rural area, working the land and tending livestock.',
      'fixed_boost' => 'con',
      'skill' => 'Athletics',
      'feat' => 'Assurance (Athletics)',
      'lore' => 'Farming Lore',
    ],
    'guard' => [
      'id' => 'guard',
      'name' => 'Guard',
      'description' => 'You served in a military, guard force, or city watch, protecting others.',
      'fixed_boost' => 'str',
      'skill' => 'Intimidation',
      'feat' => 'Quick Coercion',
      'lore' => 'Legal Lore',
    ],
    'merchant' => [
      'id' => 'merchant',
      'name' => 'Merchant',
      'description' => 'You come from a family of traders, or you worked in commerce yourself.',
      'fixed_boost' => 'int',
      'skill' => 'Diplomacy',
      'feat' => 'Bargain Hunter',
      'lore' => 'Mercantile Lore',
    ],
    'noble' => [
      'id' => 'noble',
      'name' => 'Noble',
      'description' => 'You were born into nobility or achieved a position of privilege.',
      'fixed_boost' => 'cha',
      'skill' => 'Society',
      'feat' => 'Courtly Graces',
      'lore' => 'Heraldry Lore',
    ],
    'scholar' => [
      'id' => 'scholar',
      'name' => 'Scholar',
      'description' => 'You spent years studying in libraries, academies, or under mentors.',
      'fixed_boost' => 'int',
      'skill' => 'Arcana',
      'feat' => 'Assurance',
      'lore' => 'Academia Lore',
    ],
    'warrior' => [
      'id' => 'warrior',
      'name' => 'Warrior',
      'description' => 'You have a history of fighting, whether through military service or personal conflict.',
      'fixed_boost' => 'str',
      'skill' => 'Intimidation',
      'feat' => 'Intimidating Glare',
      'lore' => 'Warfare Lore',
    ],
    // APG backgrounds
    'haunted' => [
      'id' => 'haunted',
      'name' => 'Haunted',
      'description' => 'A malevolent entity has latched onto you, aiding you while creating havoc.',
      'fixed_boost' => 'wis',
      'skill' => 'Occultism',
      'feat' => 'Dubious Knowledge',
      'lore' => 'Haunted Lore',
      'special' => [
        // On Aid failure -> Frightened 2; on critical fail -> Frightened 4.
        // Initial Frightened from this ability cannot be reduced by prevention effects.
        'haunted_aid' => [
          'fail_condition' => 'frightened_2',
          'crit_fail_condition' => 'frightened_4',
          'initial_frightened_prevention_immune' => TRUE,
        ],
      ],
    ],
    'fey_touched' => [
      'id' => 'fey_touched',
      'name' => 'Fey-Touched',
      'description' => 'You were touched by fey magic, giving you a hint of their luck and whimsy.',
      'fixed_boost' => 'cha',
      'skill' => 'Nature',
      'feat' => 'Fey Fellowship',
      'lore' => 'Fey Lore',
      'special' => [
        // Fey's Fortune: 1/day free-action fortune on any skill check (roll twice, use better).
        'feys_fortune' => [
          'action_cost' => 0,
          'uses_per_day' => 1,
          'effect' => 'fortune_skill_check',
          'description' => 'Roll twice and use the better result on one skill check.',
        ],
      ],
    ],
    'returned' => [
      'id' => 'returned',
      'name' => 'Returned',
      'description' => 'You have died and returned to life, giving you an uncanny knack for cheating death.',
      'fixed_boost' => 'con',
      'skill' => 'Medicine',
      'feat' => 'Diehard',
      'lore' => 'Underworld Lore',
      'special' => [
        // Diehard feat is automatically granted - not a selection. No separate feat choice needed.
        'auto_grant_feat' => 'Diehard',
      ],
    ],
  ];
  public const HERITAGES = [
    'Dwarf' => [
      [
        'id' => 'ancient-blooded-dwarf',
        'name' => 'Ancient-Blooded Dwarf',
        'benefit' => 'Dwarven heroes of old could shrug off their enemies\' magic, and some of that resistance manifests in you. You gain the Call on Ancient Blood reaction.',
        'granted_abilities' => ['call-on-ancient-blood'],
        'special' => [
          'reaction' => [
            'id' => 'call-on-ancient-blood',
            'action_type' => 'reaction',
            // Trigger: you are about to attempt a saving throw against a magical
            // effect (before the roll).  The bonus applies to the triggering save
            // and any further saves until the end of the current turn.
            'trigger' => 'saving_throw_before_roll_magical',
            'effect' => [
              'type'             => 'circumstance_bonus',
              'stat'             => 'saving_throw',
              'value'            => 1,
              'duration'         => 'end_of_turn',
              'includes_trigger' => TRUE,
            ],
            'frequency' => 'once_per_turn',
          ],
        ],
      ],
      [
        'id' => 'death-warden',
        'name' => 'Death Warden Dwarf',
        'benefit' => 'Your ancestors have long warded their families against the necromantic powers wielded by their enemies. If you roll a critical failure on a saving throw against a necromancy effect, you get a failure instead.',
        'special' => [
          'necromancy_crit_fail_upgrade' => [
            'trigger' => 'critical failure on saving throw vs. necromancy',
            'effect' => 'Treat the result as a failure instead of a critical failure.',
          ],
        ],
      ],
      [
        'id' => 'forge',
        'name' => 'Forge Dwarf',
        'benefit' => 'You have a remarkable adaptation to hot environments from your ancestors who lived and worked with fire. You can ignore the effects of environmental heat in non-extreme environments. Standard armor penalties do not apply to Fortitude saves vs. heat in non-extreme conditions.',
        'special' => [
          'heat_resistance_non_extreme' => TRUE,
          'armor_heat_penalty_ignored' => TRUE,
        ],
      ],
      [
        'id' => 'rock',
        'name' => 'Rock Dwarf',
        'benefit' => 'Your ancestors lived and worked among the rocks and boulders of the mountains, and you carry some of this hardiness in your bones. You gain a +1 circumstance bonus to your Fortitude DC against Shove and Trip attempts. You are also treated as one size larger when calculating your Bulk limit.',
        'special' => [
          'fortitude_bonus' => [
            'type' => 'circumstance',
            'value' => 1,
            'condition' => 'Fortitude DC against Shove and Trip',
          ],
          'bulk_size_bonus' => 1,
        ],
      ],
      [
        'id' => 'strong-blooded',
        'name' => 'Strong-Blooded Dwarf',
        'benefit' => 'Your blood runs hearty and strong, and you can shake off the effects of toxins. You gain a +1 status bonus to Fortitude saving throws against poisons. When you succeed at a Fortitude save against a poison, you treat it as a critical success and expunge the poison from your system.',
        'special' => [
          'fortitude_poison_bonus' => ['type' => 'status', 'value' => 1, 'condition' => 'saving throws against poisons'],
          'poison_save_upgrade' => [
            'on_critical_success' => 'expunge poison',
            'on_success' => 'reduce poison stage by 1',
          ],
        ],
      ],
    ],
    'Elf' => [
      ['id' => 'arctic', 'name' => 'Arctic Elf', 'benefit' => 'Cold resistance'],
      ['id' => 'cavern', 'name' => 'Cavern Elf', 'benefit' => 'Darkvision'],
      ['id' => 'seer', 'name' => 'Seer Elf', 'benefit' => 'Detect magic cantrip'],
      ['id' => 'woodland', 'name' => 'Woodland Elf', 'benefit' => 'Climb speed'],
    ],
    'Gnome' => [
      [
        'id'      => 'chameleon',
        'name'    => 'Chameleon Gnome',
        'benefit' => 'Your skin, hair, and eyes shift to match your surroundings. When you are in terrain whose color or pattern roughly matches your current coloration, you gain a +2 circumstance bonus to all Stealth checks. This bonus is lost immediately when the environment\'s coloration or pattern changes significantly. You can spend 1 action to make minor localized color shifts to enable the bonus in your current terrain (instant). A dramatic full-body coloration change to match a very different terrain takes up to 1 hour as a downtime activity.',
        'special' => [
          'stealth_bonus' => [
            'type'      => 'circumstance',
            'value'     => 2,
            'condition' => 'terrain-tag matches character coloration-tag',
            'note'      => 'Multiple circumstance bonuses to Stealth do not stack; only the highest applies.',
          ],
          'minor_color_shift' => [
            'action_cost' => 1,
            'effect'      => 'Enables stealth bonus in current terrain by making localized color adjustments.',
          ],
          'dramatic_color_shift' => [
            'duration' => 'up to 1 hour (downtime activity)',
            'effect'   => 'Changes base coloration to match a significantly different terrain type.',
          ],
        ],
      ],
      ['id' => 'fey-touched', 'name' => 'Fey-Touched Gnome', 'benefit' => 'First World magic'],
      [
        'id'      => 'sensate',
        'name'    => 'Sensate Gnome',
        'benefit' => 'You have a powerful sense of smell. You gain imprecise scent with a base range of 30 feet. This sense is imprecise — it narrows an undetected creature\'s position to a square but does not pinpoint it precisely. You gain a +2 circumstance bonus to Perception checks to locate an undetected creature within your current scent range. Wind direction modifies effective range: when a creature is downwind, range doubles to 60 feet; when upwind, range is halved to 15 feet. If no wind-direction model is present in the encounter, treat range as the base 30 feet.',
        'special' => [
          'senses' => [
            [
              'type'       => 'scent',
              'precision'  => 'imprecise',
              'base_range' => 30,
              'modifiers'  => [
                'downwind' => ['multiplier' => 2, 'effective_range' => 60],
                'upwind'   => ['multiplier' => 0.5, 'effective_range' => 15],
                'neutral'  => ['multiplier' => 1, 'effective_range' => 30],
              ],
              'no_wind_fallback' => 30,
            ],
          ],
          'perception_bonus' => [
            'type'      => 'circumstance',
            'value'     => 2,
            'condition' => 'locating an undetected creature within current scent range',
            'note'      => 'Does not apply to Perception checks beyond scent range or to already-detected creatures.',
          ],
        ],
      ],
      [
        'id'      => 'umbral',
        'name'    => 'Umbral Gnome',
        'benefit' => 'You can see in complete darkness. You gain darkvision, allowing you to see in darkness and dim light just as well as you see in bright light, though in black and white only. Darkvision supersedes the Low-Light Vision all gnomes already have. If darkvision is already granted by another source (feat or item), no duplicate sense entry is added.',
        'special' => [
          'senses' => [
            [
              'type'      => 'darkvision',
              'precision' => 'precise',
              'note'      => 'Supersedes Low-Light Vision. No duplicate granted if already possessed.',
            ],
          ],
        ],
      ],
      ['id' => 'wellspring', 'name' => 'Wellspring Gnome', 'benefit' => 'Your connection to magic is especially potent. Choose a magical tradition (arcane, divine, occult, or primal). You gain two additional innate cantrips from that tradition, chosen at character creation. Once per day when you recover your spell slots, you may also recover one expended innate cantrip or innate spell.'],
    ],
    'Goblin' => [
      ['id' => 'charhide', 'name' => 'Charhide Goblin', 'benefit' => 'Fire resistance'],
      ['id' => 'irongut', 'name' => 'Irongut Goblin', 'benefit' => 'Eat anything'],
      ['id' => 'razortooth', 'name' => 'Razortooth Goblin', 'benefit' => 'Bite attack'],
      ['id' => 'snow', 'name' => 'Snow Goblin', 'benefit' => 'Cold resistance'],
    ],
    'Halfling' => [
      ['id' => 'gutsy', 'name' => 'Gutsy Halfling', 'benefit' => 'Success on emotion saves upgrades to critical success'],
      ['id' => 'hillock', 'name' => 'Hillock Halfling', 'benefit' => 'Regain extra HP equal to level on overnight rest; same bonus as snack rider on Treat Wounds'],
      ['id' => 'nomadic', 'name' => 'Nomadic Halfling', 'benefit' => 'Extra languages'],
      ['id' => 'twilight', 'name' => 'Twilight Halfling', 'benefit' => 'Low-light vision'],
    ],
    'Human' => [
      ['id' => 'versatile', 'name' => 'Versatile Heritage', 'benefit' => 'Gain one extra 1st-level general feat at character creation'],
      [
        'id'      => 'skilled',
        'name'    => 'Skilled Heritage',
        'benefit' => 'Gain training in one additional skill; become an expert in that skill at level 5',
        'special' => ['extra_trained_skill' => 1, 'expert_skill_at_level' => 5],
      ],
      [
        'id'              => 'half-elf',
        'name'            => 'Half-Elf',
        'benefit'         => 'Gain low-light vision, the Elf and Half-Elf traits; may select elf and half-elf ancestry feats in addition to human ones',
        'vision_override' => 'low-light',
        'traits_add'      => ['Elf', 'Half-Elf'],
        'cross_ancestry_feat_pool' => ['Elf', 'Half-Elf'],
      ],
      [
        'id'              => 'half-orc',
        'name'            => 'Half-Orc',
        'benefit'         => 'Gain low-light vision, the Orc and Half-Orc traits; may select orc and half-orc ancestry feats in addition to human ones',
        'vision_override' => 'low-light',
        'traits_add'      => ['Orc', 'Half-Orc'],
        'cross_ancestry_feat_pool' => ['Half-Orc'],
      ],
    ],
    'Catfolk' => [
      [
        'id' => 'clawed', 'name' => 'Clawed Catfolk',
        'benefit' => 'Sharp claws grant an agile unarmed claw attack',
        'unarmed_attack' => [
          'name' => 'claw', 'damage' => '1d6', 'type' => 'slashing',
          'traits' => ['agile', 'finesse', 'unarmed'],
        ],
      ],
      [
        'id' => 'hunting', 'name' => 'Hunting Catfolk',
        'benefit' => 'Imprecise scent at 30 ft',
        'special' => ['scent' => ['range' => 30, 'precision' => 'imprecise']],
      ],
      [
        'id' => 'jungle', 'name' => 'Jungle Catfolk',
        'benefit' => 'Ignore difficult terrain from vegetation and rubble',
        'special' => ['ignore_difficult_terrain' => ['vegetation', 'rubble']],
      ],
      [
        'id' => 'nine-lives', 'name' => 'Nine Lives Catfolk',
        'benefit' => 'One-time critical hit death mitigation: treat one killing crit as a normal hit',
        'special' => [
          'death_mitigation' => [
            'trigger' => 'critical_hit_would_kill',
            'effect' => 'treat_as_normal_hit',
            'uses' => 1,
            'per' => 'lifetime',
          ],
        ],
      ],
    ],
    'Half-Elf' => [
      ['id' => 'ancient-elf-blood', 'name' => 'Ancient Elf-Blooded', 'benefit' => 'Elven lineage grants broader familiarity with long-lived traditions and magic'],
      ['id' => 'arcane-bloodline', 'name' => 'Arcane Bloodline', 'benefit' => 'Innate magical aptitude provides a minor cantrip-level magical expression'],
      ['id' => 'keen-senses', 'name' => 'Keen Senses', 'benefit' => 'Heightened perception grants stronger awareness in low-light conditions'],
      ['id' => 'wanderer', 'name' => 'Wanderer Half-Elf', 'benefit' => 'Mixed upbringing improves social adaptability and cross-cultural interaction'],
    ],
    'Half-Orc' => [
      ['id' => 'battle-hardened', 'name' => 'Battle-Hardened Half-Orc', 'benefit' => 'Durable frame improves resilience when taking heavy damage'],
      ['id' => 'grim-scarred', 'name' => 'Grim-Scarred Half-Orc', 'benefit' => 'Intimidating presence boosts social pressure in hostile encounters'],
      ['id' => 'orc-sight', 'name' => 'Orc-Sighted Half-Orc', 'benefit' => 'Enhanced dark-adapted vision improves low-visibility navigation'],
      ['id' => 'unyielding', 'name' => 'Unyielding Half-Orc', 'benefit' => 'Refusal to fall grants a brief endurance surge when dropped low'],
    ],
    'Kobold' => [
      [
        'id' => 'cavern', 'name' => 'Cavern Kobold',
        'benefit' => 'Climb natural stone surfaces; squeeze success → crit success',
        'special' => [
          'climb_natural_stone' => [
            'success_speed' => 'half', 'crit_success_speed' => 'full',
          ],
          'squeeze_success_upgrade' => TRUE,
        ],
      ],
      [
        'id' => 'dragonscaled', 'name' => 'Dragonscaled Kobold',
        'benefit' => 'Resistance to exemplar damage type = level/2 (min 1); doubled vs dragon breath',
        'special' => [
          'resistance' => [
            'damage_type' => 'draconic_exemplar',
            'value' => 'level_half_min_1',
            'double_vs_dragon_breath' => TRUE,
          ],
        ],
      ],
      [
        'id' => 'spellscale', 'name' => 'Spellscale Kobold',
        'benefit' => '1 at-will arcane cantrip; trained in arcane spellcasting (Cha-based)',
        'special' => [
          'cantrip_slots' => 1,
          'cantrip_tradition' => 'arcane',
          'spellcasting_ability' => 'cha',
          'spellcasting_proficiency' => 'trained',
        ],
      ],
      [
        'id' => 'strongjaw', 'name' => 'Strongjaw Kobold',
        'benefit' => 'Jaws unarmed attack (1d6 piercing)',
        'unarmed_attack' => [
          'name' => 'jaws', 'damage' => '1d6', 'type' => 'piercing',
          'group' => 'brawling',
          'traits' => ['finesse', 'unarmed'],
        ],
      ],
      [
        'id' => 'venomtail', 'name' => 'Venomtail Kobold',
        'benefit' => 'Tail Toxin: 1 action, 1/day — apply to weapon; next hit before end of next turn deals persistent poison = level',
        'special' => [
          'tail_toxin' => [
            'action_cost' => 1,
            'uses_per_day' => 1,
            'effect' => 'persistent_poison',
            'damage' => 'level',
          ],
        ],
      ],
    ],
    'Leshy' => [
      ['id' => 'cactus', 'name' => 'Cactus Leshy', 'benefit' => 'Spiny body deters attackers and improves arid survival'],
      ['id' => 'gourd', 'name' => 'Gourd Leshy', 'benefit' => 'Hollowed body grants utility storage and buoyant movement'],
      ['id' => 'leaf', 'name' => 'Leaf Leshy', 'benefit' => 'Photosynthetic vigor improves recovery in natural light'],
      ['id' => 'vine', 'name' => 'Vine Leshy', 'benefit' => 'Flexible tendrils improve grasping and maneuvering through vegetation'],
    ],
    'Orc' => [
      [
        'id' => 'badlands', 'name' => 'Badlands Orc',
        'benefit' => 'Ignore non-magical difficult terrain; extra Fortitude save vs heat exhaustion',
        'special' => ['ignore_difficult_terrain' => ['non_magical'], 'heat_fortitude_bonus' => 2],
      ],
      [
        'id' => 'battle-ready', 'name' => 'Battle-Ready Orc',
        'benefit' => 'Trained in martial weapons (if not already); +1 bonus to initiative when using Perception',
        'special' => ['martial_weapons_trained' => TRUE, 'initiative_perception_bonus' => 1],
      ],
      [
        'id' => 'deep-orc', 'name' => 'Deep Orc',
        'benefit' => 'Low-light vision upgrades to darkvision',
        'vision_override' => 'darkvision',
      ],
      [
        'id' => 'grave', 'name' => 'Grave Orc',
        'benefit' => 'Negative healing: harmed by positive energy, healed by negative energy; treated as undead for energy effects',
        'special' => [
          'negative_healing'       => TRUE,
          'positive_damage_heals'  => FALSE,
          'negative_damage_heals'  => TRUE,
          'undead_energy_rules'    => TRUE,
        ],
      ],
      [
        'id' => 'rainfall', 'name' => 'Rainfall Orc',
        'benefit' => 'Ignore difficult terrain from rain/mud; fire resistance = level/2 (min 1)',
        'special' => [
          'ignore_difficult_terrain' => ['rain', 'mud'],
          'resistance' => ['damage_type' => 'fire', 'value' => 'level_half_min_1'],
        ],
      ],
    ],
    'Ratfolk' => [
      [
        'id' => 'desert', 'name' => 'Desert Ratfolk',
        'benefit' => 'All-fours speed 30 (both hands free); starvation/thirst threshold ×10; heat/cold extremes modified',
        'special' => [
          'all_fours_speed' => 30,
          'all_fours_requires_free_hands' => 2,
          'starvation_thirst_multiplier' => 10,
          'extreme_heat_cold_modified' => TRUE,
        ],
      ],
      [
        'id' => 'sewer', 'name' => 'Sewer Ratfolk',
        'benefit' => 'Immune to filth fever; disease/poison stage reduction improved (success: −2 stages, crit: −3 stages; halved for virulent)',
        'special' => [
          'immune' => ['filth-fever'],
          'disease_poison_stage_reduction' => [
            'success' => 2, 'crit_success' => 3,
            'virulent_halved' => TRUE,
          ],
        ],
      ],
      [
        'id' => 'shadow', 'name' => 'Shadow Ratfolk',
        'benefit' => 'Trained in Intimidation; can Coerce animals without language penalty; animals start one attitude step worse',
        'special' => [
          'trained_skill' => 'Intimidation',
          'coerce_animals_no_language_penalty' => TRUE,
          'animal_starting_attitude_penalty' => 1,
        ],
      ],
      [
        'id' => 'tunnel', 'name' => 'Tunnel Ratfolk',
        'benefit' => 'Burrow-network familiarity improves movement through cramped passages',
      ],
    ],
    'Tengu' => [
      [
        'id' => 'jinxed', 'name' => 'Jinxed Tengu',
        'benefit' => 'Curse/misfortune saves: success → crit success; doomed gain → flat DC 17 to reduce by 1',
        'special' => [
          'curse_misfortune_save_upgrade' => 'success_to_crit',
          'doomed_gain_reduction' => ['type' => 'flat_check', 'dc' => 17, 'reduce_by' => 1],
        ],
      ],
      [
        'id' => 'skyborn', 'name' => 'Skyborn Tengu',
        'benefit' => 'Take 0 damage from any fall; never land Prone from falling',
        'special' => [
          'fall_damage' => 0,
          'fall_prevents_prone' => TRUE,
        ],
      ],
      [
        'id' => 'stormtossed', 'name' => 'Stormtossed Tengu',
        'benefit' => 'Electricity resistance = level/2 (min 1); ignore concealment from rain/fog when targeting',
        'special' => [
          'resistance' => ['damage_type' => 'electricity', 'value' => 'level_half_min_1'],
          'ignore_concealment' => ['rain', 'fog'],
        ],
      ],
      [
        'id' => 'taloned', 'name' => 'Taloned Tengu',
        'benefit' => 'Talons unarmed attack (1d4 slashing, agile/finesse/unarmed/versatile piercing)',
        'unarmed_attack' => [
          'name' => 'talons', 'damage' => '1d4', 'type' => 'slashing',
          'traits' => ['agile', 'finesse', 'unarmed', 'versatile piercing'],
        ],
      ],
    ],
  ];

  /**
   * PF2e Ancestry Feats (Level 1 feats available at character creation).
   * Organized by ancestry with feat traits, prerequisites, and effects.
   */

  public const CLASSES = [
    'fighter' => [
      'id' => 'fighter',
      'name' => 'Fighter',
      'description' => 'A master of martial combat, skilled with a variety of weapons and armor.',
      'hp' => 10,
      'key_ability' => 'Strength or Dexterity',
      'proficiencies' => [
        'perception' => 'Expert',
        'fortitude' => 'Expert',
        'reflex' => 'Expert',
        'will' => 'Trained',
        'class_dc' => 'Trained',
        'simple_weapons' => 'Expert',
        'martial_weapons' => 'Expert',
        'advanced_weapons' => 'Trained',
        'unarmed' => 'Expert',
        'unarmored' => 'Trained',
        'light_armor' => 'Trained',
        'medium_armor' => 'Trained',
        'heavy_armor' => 'Trained',
      ],
      'armor_proficiency' => ['light', 'medium', 'heavy', 'unarmored'],
      'skills' => 'Choose 3 + Intelligence modifier',
      'weapons' => 'Expert in simple and martial weapons, trained in advanced weapons',
      'trained_skills' => 3,
      'skill_choice' => [
        'type' => 'one_of',
        'options' => ['acrobatics', 'athletics'],
      ],
      'weapon_groups' => TRUE,
      // Shield Block is a free general feat granted at L1.
      'shield_block' => [
        'free_feat' => TRUE,
        'level_gained' => 1,
        'note' => 'Fighters gain the Shield Block general feat for free at L1. Reaction trigger: take physical damage while a shield is raised. Reduce damage by shield Hardness; both shield and wearer share remaining damage after Hardness.',
      ],
    ],
    'rogue' => [
      'id' => 'rogue',
      'name' => 'Rogue',
      'description' => 'You are skilled and opportunistic. Using your sharp wits and quick reactions, you take advantage of your opponents\' missteps.',
      'hp' => 8,
      'key_ability' => 'Dexterity or Strength or Charisma or Intelligence',
      'proficiencies' => [
        'perception' => 'Expert',
        'fortitude' => 'Trained',
        'reflex' => 'Expert',
        'will' => 'Expert',
        'class_dc' => 'Trained',
        'simple_weapons' => 'Trained',
        'unarmed' => 'Trained',
        'rapier' => 'Trained',
        'sap' => 'Trained',
        'shortbow' => 'Trained',
        'shortsword' => 'Trained',
        'light_armor' => 'Trained',
        'unarmored' => 'Trained',
      ],
      'skills' => 'Choose 7 + Intelligence modifier',
      'weapons' => 'Trained in simple weapons, rapier, sap, shortbow, and shortsword',
      'trained_skills' => 7,
      // Rogues gain a skill increase every level from 2nd (unique — not every 2 levels).
      'skill_increases_per_level' => 'every_level_from_2',
      // Rogues gain a skill feat every level (unique — not every 2 levels).
      'skill_feats_per_level' => 'every_level',
      // ── Sneak Attack ────────────────────────────────────────────────────────
      'sneak_attack' => [
        'damage_by_level' => [1 => '1d6', 5 => '2d6', 11 => '3d6', 17 => '4d6'],
        'requires' => 'target is flat-footed to you',
        'damage_type' => 'precision',
        'no_vital_organs' => 'Creatures without vital organs (e.g. oozes, constructs, certain undead) are immune.',
      ],
      // ── Racket (L1 permanent subclass) ──────────────────────────────────────
      'racket' => [
        'selection' => 'L1 permanent choice; determines key ability, bonus features, and sneak attack eligibility',
        'options' => [
          'ruffian' => [
            'key_ability' => 'Strength',
            'trained_skill' => 'Intimidation',
            'sneak_attack_weapons' => 'Any simple weapon (not just finesse/agile)',
            'crit_specialization' => 'On a critical sneak attack hit, apply the weapon\'s crit specialization effect vs flat-footed targets',
            'note' => 'Ruffian rogues can use bulky simple weapons for sneak attacks.',
          ],
          'scoundrel' => [
            'key_ability' => 'Charisma',
            'trained_skill' => 'Deception',
            'feint_bonus' => 'On a critical Feint, the target is flat-footed against all melee attacks until the start of your next turn (not just your next)',
            'note' => 'Scoundrel rogues leverage deception for broader flat-footed application.',
          ],
          'thief' => [
            'key_ability' => 'Dexterity',
            'trained_skill' => 'Thievery',
            'dex_to_damage' => TRUE,
            'dex_to_damage_note' => 'Add Dexterity modifier to damage rolls with finesse melee weapons (in place of Strength)',
            'note' => 'Thief rogues are the archetypal DEX-based sneak attacker.',
          ],
          'eldritch-trickster-racket' => [
            'key_ability' => 'Intelligence',
            'granted_dedication_choice' => TRUE,
            'granted_dedication_type' => 'multiclass_spellcasting_archetype',
            'magical_trickster_available_at_level' => 4,
            'note' => 'Eldritch Tricksters gain a free multiclass spellcasting dedication at level 1 and can take Magical Trickster at level 4.',
          ],
          'mastermind-racket' => [
            'key_ability' => 'Intelligence',
            'trained_skill' => 'Society',
            'knowledge_skill_choice' => ['Arcana', 'Nature', 'Occultism', 'Religion'],
            'recall_knowledge_flat_footed' => 'success_until_start_of_next_turn',
            'recall_knowledge_flat_footed_critical' => '1_minute',
            'note' => 'Masterminds train Society plus one knowledge skill, then exploit successful Recall Knowledge to make foes flat-footed to their attacks.',
          ],
        ],
      ],
      // ── Debilitating Strike ──────────────────────────────────────────────────
      'debilitating_strike' => [
        'level_gained' => 9,
        'trigger' => 'Hits a flat-footed target with a Strike',
        'effect' => 'Apply one debilitation from the list (mutually exclusive; applying a new one replaces the old). Persists until the start of your next turn.',
        'debilitations' => [
          'enfeebled-1' => 'Target is enfeebled 1.',
          'clumsy-1'    => 'Target is clumsy 1.',
          'flat-footed' => 'Target is flat-footed (even when not triggered by conditions that normally cause it).',
        ],
      ],
    ],
    'wizard' => [
      'id' => 'wizard',
      'name' => 'Wizard',
      'description' => 'You are an eternal student of the arcane secrets of the universe, using your mastery of magic to cast powerful spells.',
      'hp' => 6,
      'key_ability' => 'Intelligence',
      'proficiencies' => [
        'perception' => 'Trained',
        'fortitude' => 'Trained',
        'reflex' => 'Trained',
        'will' => 'Expert',
      ],
      'skills' => 'Choose 2 + Intelligence modifier',
      'weapons' => 'Trained in club, crossbow, dagger, heavy crossbow, and staff',
      'spellcasting' => 'Arcane spellcasting, Intelligence',
      'trained_skills' => 2,
      'armor_proficiency' => ['unarmored'],
      // ── Arcane School ─────────────────────────────────────────────────────────
      'arcane_school' => [
        'description' => 'At L1, choose one of 8 arcane schools (or be a Universalist). The school grants 1 extra spell slot of each rank (for school spell use), adds 2 focus spells unique to that school, and gives an associated school spell.',
        'schools' => ['abjuration', 'conjuration', 'divination', 'enchantment', 'evocation', 'illusion', 'necromancy', 'transmutation'],
        'universalist' => [
          'id'          => 'universalist',
          'name'        => 'Universalist',
          'description' => 'You study all eight schools equally. Gain the Hand of the Apprentice arcane school spell (focus spell) and can borrow 1 prepared spell slot per day from an unspecialized pool.',
          'focus_spell' => 'hand-of-the-apprentice',
        ],
        'extra_slot' => 'One additional spell slot of each spell rank (used for school spells only).',
      ],
      // ── Arcane Thesis ─────────────────────────────────────────────────────────
      'arcane_thesis' => [
        'description' => 'At L1, choose one Arcane Thesis — a unique specialization that modifies how you use spell slots and your spellbook.',
        'options' => [
          'spell-blending' => [
            'id'      => 'spell-blending',
            'name'    => 'Spell Blending',
            'benefit' => 'Merge 2 prepared spell slots of the same rank into 1 slot of the next rank. You can do this any number of times per day during daily preparations, allowing flexible access to higher-rank spells by sacrificing lower-rank ones.',
          ],
          'spell-substitution' => [
            'id'      => 'spell-substitution',
            'name'    => 'Spell Substitution',
            'benefit' => 'Once per 10 minutes (not just daily prep), you can replace a prepared spell with another from your spellbook of the same rank. This gives you exceptional in-encounter flexibility.',
          ],
          'improved-familiar-attunement' => [
            'id'      => 'improved-familiar-attunement',
            'name'    => 'Improved Familiar Attunement',
            'benefit' => 'Your familiar grows more powerful. Gain the Familiar feat for free. Your familiar gains 3 extra familiar abilities at L1 (instead of the normal 2), and gains 1 additional ability at every even level.',
          ],
          'experimental-spellshaping' => [
            'id'      => 'experimental-spellshaping',
            'name'    => 'Experimental Spellshaping',
            'benefit' => 'Gain 1 free arcane metamagic wizard feat at L1. Each time you gain a wizard class feat, you may choose an arcane metamagic feat of your level or lower instead of a normal wizard class feat.',
          ],
          'staff-nexus' => [
            'id'      => 'staff-nexus',
            'name'    => 'Staff Nexus',
            'benefit' => 'Begin play with a makeshift staff containing 1 cantrip and 1 first-rank spell from your spellbook. The makeshift staff gains charges by expending spell slots (1 slot = charges equal to the slot\'s rank). Craft it into any standard staff at standard cost.',
          ],
        ],
      ],
      // ── Arcane Bond ───────────────────────────────────────────────────────────
      'arcane_bond' => [
        'description' => 'At L1, choose a bonded item or a familiar as your arcane bond. The bond fuels Drain Bonded Item.',
        'options' => [
          'bonded-item' => [
            'id'          => 'bonded-item',
            'name'        => 'Bonded Item',
            'description' => 'A magic item (wand, weapon, ring, or staff) bonded to you. Once per day, you may Drain Bonded Item to recover one expended spell slot.',
          ],
          'familiar' => [
            'id'          => 'familiar',
            'name'        => 'Familiar',
            'description' => 'A familiar assists your spellcasting. The familiar can Drain the bond once per day on your behalf to recover one expended spell slot.',
          ],
        ],
      ],
      // ── Drain Bonded Item ─────────────────────────────────────────────────────
      'drain_bonded_item' => [
        'description'    => 'Once per day as a free action, drain magical energy stored in your bonded item to recall one expended spell slot. You can recover any spell slot you have already cast that day.',
        'action'         => 'Free Action',
        'frequency'      => 'Once per day',
        'effect'         => 'Recover one expended spell slot of any level.',
        'recharge'       => 'Daily preparation (spellbook study).',
        'tracking_field' => 'bonded_item_drained (boolean, reset on daily prep)',
      ],
      // ── Spellbook ─────────────────────────────────────────────────────────────
      'spellbook' => [
        'description'     => 'You record your arcane spells in a spellbook. You prepare spells each morning from the spellbook.',
        'add_spells'      => 'Learn a Spell activity: 10 gp × spell rank in materials + Arcana skill check vs spell DC.',
        'daily_prep_from' => 'spellbook',
        'prepared_type'   => 'prepared',
        'tradition'       => 'arcane',
      ],
    ],
    'cleric' => [
      'id' => 'cleric',
      'name' => 'Cleric',
      'description' => 'Deities work their will upon the world in infinite ways, and you serve as one of their most stalwart mortal servants.',
      'hp' => 8,
      'key_ability' => 'Wisdom',
      'proficiencies' => [
        'perception'     => 'Trained',
        'fortitude'      => 'Trained',
        'reflex'         => 'Trained',
        'will'           => 'Expert',
        'divine_spells'  => 'Trained',
      ],
      'armor_proficiency' => ['unarmored'],  // Cloistered default; Warpriest doctrine adds light/medium
      'fixed_skills' => ['Religion'],
      'skills' => 'Choose 2 + Intelligence modifier',
      'trained_skills' => 2,
      'weapons' => "Trained in simple weapons and your deity's favored weapon",
      // ── Divine Font ──────────────────────────────────────────────────────────
      'divine_font' => [
        'description' => 'Based on deity alignment: good=Heal font, evil=Harm font, neutral=player choice of one (Versatile Font feat allows both if deity permits).',
        'bonus_slots' => '1 + Charisma modifier (minimum 1)',
        'slot_level'  => 'Highest spell level available to the cleric',
        'font_types'  => ['heal', 'harm'],
        'versatile_font_feat' => TRUE,
        'anathema_effect' => 'Anathema violation suspends domain spell access and deity abilities until atone ritual completed; prepared divine spell slots still function.',
      ],
      // ── Divine Spellcasting ───────────────────────────────────────────────────
      'divine_spellcasting' => [
        'type'       => 'prepared',
        'tradition'  => 'divine',
        'ability'    => 'Wisdom',
        'holy_symbol'  => 'A religious symbol replaces somatic and material components (can replace both hands for somatic)',
      ],
      // ── Domain Spells ──────────────────────────────────────────────────────────
      'domain_spells' => [
        'description' => 'Gain initial domain spells from your deity\'s domains. Domain spells are focus spells that cost 1 Focus Point each. Refocus: 10 minutes of prayer to your deity.',
        'initial_domains' => 1,  // Cloistered gets 2; see doctrine
        'focus_pool'      => ['initial' => 1, 'max' => 3],
        'note'            => 'Domain spell IDs are resolved from DEITIES constant using deity\'s domain list.',
      ],
      // ── Doctrine (L1 subclass) ────────────────────────────────────────────────
      'doctrine' => [
        'selection' => 'L1 permanent choice',
        'options' => [
          'cloistered_cleric' => [
            'id'   => 'cloistered_cleric',
            'name' => 'Cloistered Cleric',
            'description' => 'A devotee of divine magic and religious scholarship. Gains extra domain and faster spell proficiency progression; minimal martial ability.',
            'armor'            => 'Unarmored defense only',
            'domain_bonus'     => 'Gain 1 extra domain at L1 (total 2 initial domains)',
            'spell_progression' => [
              3  => 'Expert divine spell attack rolls and DCs',
              7  => 'Master Will saves (successes become critical successes)',
              11 => 'Master divine spell attack rolls and DCs',
              15 => 'Legendary divine spell attack rolls and DCs',
            ],
          ],
          'warpriest' => [
            'id'   => 'warpriest',
            'name' => 'Warpriest',
            'description' => 'Fights on behalf of their deity; sacrifices spell power for martial and armor competence.',
            'armor' => 'Trained in light armor, medium armor, and shields at L1; armor mastery at higher levels via doctrine',
            'weapon' => "Expert in deity's favored weapon at L3",
            'spell_progression' => [
              3  => 'Trained divine spell attack rolls and DCs (no change)',
              7  => 'Expert divine spell attack rolls and DCs',
              11 => 'Expert fortitude saves (Juggernaut; successes become critical successes)',
              15 => 'Master divine spell attack rolls and DCs; medium armor mastery',
            ],
            'shield_of_faith' => 'While benefiting from divine font, gain +1 status bonus to AC as a free action each round',
          ],
        ],
      ],
    ],
    'ranger' => [
      'id' => 'ranger',
      'name' => 'Ranger',
      'description' => 'You are a master of the wild, equally at home tracking prey through tangled forest or stalking an enemy across open plains. Your identity is defined by relentless pursuit, precise strikes, and intimate knowledge of your hunted prey.',
      'hp' => 10,
      'key_ability' => 'Strength or Dexterity',
      'key_ability_choice' => TRUE,
      'proficiencies' => [
        'perception' => 'Expert',
        'fortitude'  => 'Expert',
        'reflex'     => 'Expert',
        'will'       => 'Trained',
        'class_dc'   => 'Trained',
        'simple_weapons' => 'Trained',
        'martial_weapons' => 'Trained',
        'unarmed' => 'Trained',
        'light_armor' => 'Trained',
        'medium_armor' => 'Trained',
        'unarmored' => 'Trained',
      ],
      'armor_proficiency' => ['light', 'medium', 'unarmored'],
      'skills'            => 'Choose 4 + Intelligence modifier',
      'trained_skills'    => 4,
      'weapons'           => 'Trained in simple and martial weapons',
      // ── Hunt Prey ────────────────────────────────────────────────────────────
      'hunt_prey' => [
        'action_cost'        => 1,
        'free_action_feats'  => TRUE,
        'max_prey'           => 1,
        'exception_feat'     => 'Double Prey (allows 2 simultaneous prey designations)',
        'benefits' => [
          '+2 circumstance bonus to Perception checks to Seek or Recall Knowledge on prey',
          'Ignore DC 5 flat check for hunted prey in darkness',
          "Ignore hunted prey's concealment (not total concealment)",
        ],
        'change_prey' => 'Designating new prey replaces current prey designation.',
      ],
      // ── Hunter's Edge (L1 subclass, permanent) ────────────────────────────────
      'hunters_edge' => [
        'selection'  => 'L1 choice; permanent',
        'options' => [
          'flurry' => [
            'id'          => 'flurry',
            'name'        => 'Flurry',
            'description' => 'MAP with attacks against hunted prey: –3/–6 (–2/–4 with agile weapons) instead of –5/–10. Only applies when attacking designated prey; normal MAP vs other targets.',
          ],
          'precision' => [
            'id'          => 'precision',
            'name'        => 'Precision',
            'description' => 'First hit per round against hunted prey deals bonus precision damage: +1d8 at L1, +2d8 at L11, +3d8 at L19. Applies only to the FIRST hit per round; subsequent hits same round do not get bonus.',
            'scaling' => [
              1  => '1d8',
              11 => '2d8',
              19 => '3d8',
            ],
          ],
          'outwit' => [
            'id'          => 'outwit',
            'name'        => 'Outwit',
            'description' => '+2 circumstance bonus to Deception, Intimidation, Stealth, and Recall Knowledge checks against hunted prey; +1 circumstance bonus to AC against hunted prey\'s attacks.',
          ],
        ],
      ],
    ],
    'bard' => [
      'id' => 'bard',
      'name' => 'Bard',
      'description' => 'You are a master of artistry, a scholar of hidden secrets, and a captivating persuader.',
      'hp' => 8,
      'key_ability' => 'Charisma',
      'proficiencies' => [
        'perception'        => 'Expert',
        'fortitude'         => 'Trained',
        'reflex'            => 'Trained',
        'will'              => 'Expert',
        'occult_spell_dc'   => 'Trained',
        'occult_spell_atk'  => 'Trained',
        'class_dc'          => 'Trained',
      ],
      'armor_proficiency' => ['light', 'unarmored'],
      'skills'            => 'Occultism (fixed) + Performance (fixed) + 4 + Intelligence modifier',
      'trained_skills'    => 4,
      'fixed_skills'      => ['Occultism', 'Performance'],
      'weapons'           => 'Trained in simple weapons, longsword, rapier, sap, shortbow, shortsword, and whip',
      'spellcasting'      => 'Occult (spontaneous, Charisma-based)',
      // ── Occult Spellcasting ───────────────────────────────────────────────
      'occult_spellcasting' => [
        'tradition'          => 'occult',
        'ability'            => 'Charisma',
        'casting_type'       => 'spontaneous',
        'auto_heighten_cantrips' => 'half level rounded up',
        'per_level_new_spells'   => 'one new slot tier per table; one spell per new tier',
        'spell_swap'             => 'One known spell per level-up can be swapped for another of the same rank.',
        'signature_spells' => [
          'unlock_level'    => 3,
          'rule'            => 'Designate one known spell per spell rank as a signature spell; can be spontaneously heightened without knowing each rank separately.',
        ],
        'instrument_rule' => 'An instrument held in one hand replaces material and somatic components; instrument can also replace verbal components.',
      ],
      // ── Composition Spells ────────────────────────────────────────────────
      'composition' => [
        'focus_pool_start'     => 1,
        'focus_pool_max'       => 3,
        'refocus'              => '10 minutes: perform, write a composition, or engage your muse.',
        'auto_heighten'        => 'half level rounded up',
        'exclusivity_rule'     => 'Only one composition active at a time; casting a new one immediately ends the previous.',
        'one_per_turn'         => TRUE,
        'starting_cantrip'     => 'Inspire Courage — free action; all allies in 60-ft emanation gain +1 status bonus to attack rolls, damage rolls, and saves vs fear while sustained (up to 1 minute).',
        'starting_focus_spell' => 'Counter Performance — reaction; trigger: ally in 60-ft emanation rolls vs auditory or visual effect; roll Performance vs spell/ability DC; if you succeed the triggering ally gains a bonus or the effect is negated.',
      ],
      // ── Muse (Level 1 Subclass) ───────────────────────────────────────────
      'muse' => [
        'selection_level' => 1,
        'permanent'       => TRUE,
        'options' => [
          'enigma' => [
            'id'            => 'enigma',
            'name'          => 'Enigma',
            'bonus_feat'    => 'Bardic Lore',
            'bonus_spell'   => 'true strike',
            'description'   => 'Your muse is a scholar, researcher, or knowledge-seeker. You excel at uncovering secrets.',
          ],
          'maestro' => [
            'id'            => 'maestro',
            'name'          => 'Maestro',
            'bonus_feat'    => 'Lingering Composition',
            'bonus_spell'   => 'soothe',
            'description'   => 'Your muse is a virtuoso musician or performer. You extend and enhance your compositions.',
          ],
          'polymath' => [
            'id'            => 'polymath',
            'name'          => 'Polymath',
            'bonus_feat'    => 'Versatile Performance',
            'bonus_spell'   => 'unseen servant',
            'description'   => 'Your muse is a jack-of-all-trades. You apply your performance skill across the board.',
          ],
        ],
        'warrior_note' => 'Warrior Muse is an Advanced Player\'s Guide (APG) option not in CRB ch03 scope.',
      ],
    ],
    'barbarian' => [
      'id' => 'barbarian',
      'name' => 'Barbarian',
      'description' => 'Rage consumes you in battle. You delight in wreaking havoc and using powerful weapons to carve through your enemies.',
      'hp' => 12,
      'key_ability' => 'Strength',
      'proficiencies' => [
        'perception' => 'Expert',
        'fortitude' => 'Expert',
        'reflex'    => 'Trained',
        'will'      => 'Expert',
        'class_dc'  => 'Trained',
        'simple_weapons' => 'Trained',
        'martial_weapons' => 'Trained',
        'unarmed' => 'Trained',
        'unarmored' => 'Trained',
        'light_armor' => 'Trained',
        'medium_armor' => 'Trained',
      ],
      'armor_proficiency'  => ['light', 'medium', 'unarmored'],
      'skills'             => 'Choose 3 + Intelligence modifier (Athletics always trained)',
      'trained_skills'     => 3,
      'fixed_skills'       => ['Athletics'],
      'weapons'            => 'Trained in simple and martial weapons, unarmed attacks',
      // ── Rage [one-action] ──────────────────────────────────────────────────
      'rage' => [
        'action_cost'   => 1,
        'traits'        => ['Concentrate', 'Emotion', 'Mental'],
        'temp_hp'       => 'level + Constitution modifier',
        'melee_damage_bonus' => '+2 status bonus (halved for agile weapons or unarmed attacks)',
        'ac_penalty'    => -1,
        'concentrate_restriction' => 'Concentrate-trait actions blocked unless they also have the Rage trait; Seek is always allowed.',
        'duration'      => '1 minute; ends early if no perceived enemies or if unconscious.',
        'voluntary_end' => FALSE,
        'cooldown'      => '1 minute after Rage ends before it can be used again.',
        'cooldown_removed_at' => 17,
      ],
      // ── Instincts ─────────────────────────────────────────────────────────
      'instinct' => [
        'selection_level' => 1,
        'permanent'       => TRUE,
        'options' => [
          'animal' => [
            'id'       => 'animal',
            'name'     => 'Animal',
            'anathema' => 'Becoming fully domesticated; using poison; using weapons (must prefer natural/unarmed attacks while raging).',
            'rage_traits_added' => ['Morph', 'Primal', 'Transmutation'],
            'unarmed_attacks' => [
              ['name' => 'Ape',   'die' => '1d6', 'type' => 'bludgeoning', 'traits' => ['Grapple', 'Unarmed']],
              ['name' => 'Bear',  'die' => '1d6', 'type' => 'slashing',    'traits' => ['Grapple', 'Unarmed']],
              ['name' => 'Bull',  'die' => '1d6', 'type' => 'piercing',    'traits' => ['Shove', 'Unarmed']],
              ['name' => 'Cat',   'die' => '1d6', 'type' => 'slashing',    'traits' => ['Agile', 'Finesse', 'Unarmed']],
              ['name' => 'Deer',  'die' => '1d6', 'type' => 'piercing',    'traits' => ['Unarmed']],
              ['name' => 'Frog',  'die' => '1d6', 'type' => 'bludgeoning', 'traits' => ['Grapple', 'Unarmed']],
              ['name' => 'Shark', 'die' => '1d6', 'type' => 'piercing',    'traits' => ['Grapple', 'Unarmed']],
              ['name' => 'Snake', 'die' => '1d4', 'type' => 'piercing',    'traits' => ['Agile', 'Finesse', 'Unarmed']],
              ['name' => 'Wolf',  'die' => '1d6', 'type' => 'piercing',    'traits' => ['Trip', 'Unarmed']],
            ],
          ],
          'dragon' => [
            'id'       => 'dragon',
            'name'     => 'Dragon',
            'anathema' => 'Showing fear; failing to respond to challenges to your power; allowing others to steal from your hoard.',
            'dragon_type_selection' => TRUE,
            'draconic_rage_damage_increase' => '2 → 4',
            'draconic_rage_type' => 'Damage type changes to the dragon type\'s breath weapon element.',
            'rage_traits_added' => ['Arcane', 'Evocation'],
            'rage_traits_note'  => 'Also gains the elemental trait matching the dragon\'s element.',
          ],
          'fury' => [
            'id'       => 'fury',
            'name'     => 'Fury',
            'anathema' => 'None.',
            'bonus'    => 'Gain one additional 1st-level barbarian class feat at level 1.',
          ],
          'giant' => [
            'id'       => 'giant',
            'name'     => 'Giant',
            'anathema' => 'Failing to face a personal challenge to your size, strength, or might; accepting a challenge from a creature more than two sizes smaller.',
            'oversized_weapons'       => TRUE,
            'oversized_weapon_note'   => 'Can wield weapons one size larger than you (same Price and Bulk); clumsy 1 applies while doing so and cannot be removed.',
            'rage_damage_increase'    => '2 → 6 (only while using an oversized weapon)',
            'clumsy_1_unremovable'    => TRUE,
          ],
          'spirit' => [
            'id'       => 'spirit',
            'name'     => 'Spirit',
            'anathema' => 'Dishonoring the spirits of the dead; desecrating burial sites; destroying objects of deep sentimental value.',
            'damage_type_choice' => 'Negative or positive; chosen each time you Rage.',
            'ghost_touch'        => 'Weapon acts as if it has the ghost touch property rune while raging.',
            'rage_traits_added'  => ['Divine', 'Necromancy'],
          ],
        ],
        'superstition_note' => 'Superstition instinct is an Advanced Player\'s Guide (APG) option, not in the Core Rulebook ch03 scope. Not implemented here.',
      ],
    ],
    'champion' => [
      'id' => 'champion',
      'name' => 'Champion',
      'description' => 'You are a divine fighting servant, an instrument of your deity\'s will. Your identity is defined by martial excellence and unwavering devotion — not spellcasting. Your power flows through divine reactions, focus spells, and a sacred code.',
      'hp' => 10,
      'key_ability' => 'Strength or Dexterity',
      'key_ability_choice' => TRUE,
      'proficiencies' => [
        'perception'      => 'Trained',
        'fortitude'       => 'Expert',
        'reflex'          => 'Trained',
        'will'            => 'Expert',
        'divine_spells'   => 'Trained',
        'divine_spell_dc' => 'Trained (Charisma)',
        'class_dc'        => 'Trained',
        'simple_weapons'  => 'Trained',
        'martial_weapons' => 'Trained',
        'unarmed'         => 'Trained',
        'light_armor'     => 'Trained',
        'medium_armor'    => 'Trained',
        'heavy_armor'     => 'Trained',
        'unarmored'       => 'Trained',
      ],
      'armor_proficiency' => ['light', 'medium', 'heavy', 'unarmored'],
      'skills'            => 'Religion + deity-specific skill + 2 + Intelligence modifier',
      'trained_skills'    => 2,
      'class_skills'      => ['Religion'],
      'deity_skill'       => TRUE,
      'weapons'           => 'Trained in simple weapons, martial weapons, and the favored weapon of your deity',
      // ── Deity, Cause & Code ──────────────────────────────────────────────────
      'deity_and_cause' => [
        'selection'      => 'L1: choose deity + cause (permanent pairing)',
        'causes' => [
          'paladin' => [
            'id'             => 'paladin',
            'name'           => 'Paladin',
            'alignment'      => 'Lawful Good',
            'reaction'       => 'Retributive Strike',
            'reaction_desc'  => 'An ally within 15 ft takes damage. Ally gains resistance to all damage = 2 + level. If the triggering foe is within your reach, make a melee Strike against it.',
            'tenets'         => ['never willfully commit evil acts', 'never harm innocents', 'never lie or deceive', 'never act with cruelty'],
          ],
          'redeemer' => [
            'id'             => 'redeemer',
            'name'           => 'Redeemer',
            'alignment'      => 'Neutral Good',
            'reaction'       => 'Glimpse of Redemption',
            'reaction_desc'  => 'An ally within 15 ft takes damage. Foe chooses: (A) ally is unharmed, or (B) ally gains resistance to all damage = 2 + level, then foe becomes enfeebled 2 until end of its next turn.',
            'tenets'         => ['never willfully commit evil acts', 'never harm innocents', 'always offer redemption before resorting to violence'],
          ],
          'liberator' => [
            'id'             => 'liberator',
            'name'           => 'Liberator',
            'alignment'      => 'Chaotic Good',
            'reaction'       => 'Liberating Step',
            'reaction_desc'  => 'An ally within 15 ft is grabbed, restrained, or immobilized. Ally gains resistance to all damage = 2 + level; ally can attempt to break free (new save or Escape as free action); ally can Step as a free action.',
            'tenets'         => ['never willfully commit evil acts', 'never harm innocents', 'never prevent others from exercising their freedom'],
          ],
        ],
        'code_violation' => [
          'effect'  => 'Removes access to focus pool and suspends all divine ally benefits.',
          'restore' => 'Atone ritual completed with deity\'s approval restores focus pool and divine ally.',
        ],
        'tenet_hierarchy' => 'Higher tenets override lower in conflicts. All codes begin with "do not commit evil acts" as highest tenet.',
      ],
      // ── Deific Weapon ─────────────────────────────────────────────────────────
      'deific_weapon' => [
        'uncommon_access' => TRUE,
        'upgrade_rule'    => 'd4/simple weapon damage die upgraded by one step (e.g., d4 → d6).',
      ],
      // ── Devotion Spells & Focus Pool ─────────────────────────────────────────
      'devotion_spells' => [
        'focus_pool_start'     => 1,
        'focus_pool_max'       => 3,
        'refocus'              => '10 minutes of prayer or service to deity',
        'spellcasting_ability' => 'Charisma',
        'auto_heighten'        => TRUE,
        'heighten_formula'     => 'half level rounded up',
        'starting_spells' => [
          'good_champions' => 'lay on hands',
        ],
        'l19_spell' => "hero's defiance (defy fate, continue fighting with divine energy)",
      ],
      // ── Divine Ally (L3 selection, permanent) ────────────────────────────────
      'divine_ally' => [
        'selection_level' => 3,
        'permanent'       => TRUE,
        'options' => [
          'blade' => [
            'id'   => 'blade',
            'name' => 'Blade Ally',
            'desc' => 'Your deity blesses one weapon or handwraps. It gains a property rune of your choice (level-gated) and critical specialization effect.',
          ],
          'shield' => [
            'id'   => 'shield',
            'name' => 'Shield Ally',
            'desc' => 'Your shield gains +2 Hardness and its HP and Broken Threshold increase by 50%.',
          ],
          'steed' => [
            'id'   => 'steed',
            'name' => 'Steed Ally',
            'desc' => 'You gain a young animal companion that serves as a mount. Follows animal companion advancement rules.',
          ],
        ],
      ],
      // ── Alignment enforcement ─────────────────────────────────────────────────
      'alignment_options' => [
        'good' => [
          'access'      => 'standard',
          'label'       => 'Good Champion',
          'description' => 'Standard access. Cause must match alignment: Paladin (Lawful Good), Redeemer (Neutral Good), Liberator (Chaotic Good). Invalid cause/alignment combination blocked.',
        ],
        'evil' => [
          'access'      => 'uncommon',
          'label'       => 'Evil Champion',
          'description' => 'Requires GM access grant (Uncommon). Alignment-appropriate champion\'s reaction and devotion spells parallel the good champion structure.',
        ],
      ],
      // ── Oath feats ────────────────────────────────────────────────────────────
      'oath_feats' => [
        'max_per_character' => 1,
        'note'              => 'Only one Oath feat may be selected per champion.',
      ],
    ],
    'druid' => [
      'id' => 'druid',
      'name' => 'Druid',
      'description' => 'You hold a deep commitment to the natural world, protecting it from those who would corrupt it and requesting the aid of nature spirits to restore balance. You channel primal magic drawn from nature itself and may transform your body to embody the wild.',
      'hp' => 8,
      'key_ability' => 'Wisdom',
      'proficiencies' => [
        'perception' => 'Trained',
        'fortitude'  => 'Trained',
        'reflex'     => 'Trained',
        'will'       => 'Expert',
        'spell_attack' => 'Trained',
        'spell_dc'     => 'Trained',
      ],
      'armor_proficiency'  => ['light', 'medium'],
      'armor_restriction'  => 'Metal armor and shields are forbidden (anathema). Druids may wear hide, leather, or other non-metal armors.',
      'skills'             => 'Choose 2 + Intelligence modifier; Nature is always trained',
      'fixed_skills'       => ['Nature'],
      'trained_skills'     => 2,
      'weapons'            => 'Trained in simple weapons',
      // ── Druidic Language ──────────────────────────────────────────────────────
      'druidic_language' => [
        'note' => 'Druids automatically learn Druidic at level 1. Teaching Druidic to non-druids is an anathema act and strips all primal spellcasting and order benefits until an atone ritual is completed.',
      ],
      // ── Wild Empathy ──────────────────────────────────────────────────────────
      'wild_empathy' => [
        'description' => 'You can use Diplomacy to Make an Impression on animals and plant creatures using your Nature modifier instead of Diplomacy for the check. You can also attempt to make such creatures Helpful instead of merely Friendly.',
        'note'        => 'Replaces the normal Diplomacy ability modifier; still uses the standard Make an Impression rules. Does not work on mindless plants or creatures immune to emotion effects.',
      ],
      // ── Primal Spellcasting ───────────────────────────────────────────────────
      'primal_spellcasting' => [
        'tradition'          => 'Primal',
        'type'               => 'Prepared',
        'ability'            => 'Wisdom',
        'focus_component'    => 'Wooden material component (replaces material components); divine focus if no free hand is available',
        'note'               => 'Druids prepare spells each morning during a 10-minute ritual. All primal spells require normal components unless the order grants a substitute. Focus spells refresh via 10-minute Refocus while communing with nature.',
      ],
      // ── Order System (Subclass) ───────────────────────────────────────────────
      'order' => [
        'description'    => 'At level 1 the druid joins one of four orders (permanent). Each order grants an order spell, access to that order\'s focus feats, and specific abilities.',
        'immutable'      => TRUE,
        'choices'        => ['animal', 'leaf', 'storm', 'wild'],
        'focus_pool_start' => [
          'animal' => 1,
          'leaf'   => 2,
          'storm'  => 2,
          'wild'   => 1,
        ],
        'focus_pool_max' => 3,
        'refocus_method' => 'Spend 10 minutes communing with nature (meditating in a natural setting, tending to plants or animals, or observing the weather).',
        'orders' => [
          'animal' => [
            'id'            => 'animal',
            'name'          => 'Order of the Animal',
            'order_spell'   => 'heal_animal',
            'focus_pool'    => 1,
            'description'   => 'You revere animals and their wild nature. You gain the heal animal order spell and an animal companion at level 1. Your animal companion advances as per the animal companion rules.',
            'granted_feats'  => ['animal-companion-druid'],
            'level_1_bonus'  => 'Animal companion (young). Heal Animal order spell. +1 Focus Point to pool.',
            'anathema'       => 'Harming animals wantonly, hunting for sport or trophy kills, allowing allies to harm animals without intervention.',
          ],
          'leaf' => [
            'id'            => 'leaf',
            'name'          => 'Order of the Leaf',
            'order_spell'   => 'goodberry',
            'focus_pool'    => 2,
            'description'   => 'You protect plant life and seek to preserve untamed forests. You gain the goodberry order spell and a leshy familiar at level 1. You add Diplomacy to your class skills.',
            'granted_feats'  => ['leshy-familiar-druid'],
            'level_1_bonus'  => 'Leshy familiar. Goodberry and Speak with Plants order spells. +2 Focus Points to pool.',
            'anathema'       => 'Allowing wanton destruction of plants, using fire recklessly in natural settings, harvesting plants without replanting or giving back.',
          ],
          'storm' => [
            'id'            => 'storm',
            'name'          => 'Order of the Storm',
            'order_spell'   => 'tempest_surge',
            'focus_pool'    => 2,
            'description'   => 'You call upon thunder and lightning to smite your foes. You gain the tempest surge order spell. You are permanently protected against environmental cold, heat, and precipitation (as endure elements, cold/wet/hot only).',
            'granted_feats'  => [],
            'level_1_bonus'  => 'Tempest Surge and Stormwind Flight order spells. +2 Focus Points to pool. Environmental cold/heat/precipitation immunity.',
            'anathema'       => 'Taking shelter from weather you could withstand, damaging natural weather patterns through artificial means.',
          ],
          'wild' => [
            'id'            => 'wild',
            'name'          => 'Order of the Wild',
            'order_spell'   => 'wild_shape',
            'focus_pool'    => 1,
            'description'   => 'You embody the wild\'s primal power by transforming into animals and other forms. You gain the wild shape order spell at level 1 and can cast it without expending a spell slot once per hour.',
            'granted_feats'  => [],
            'wild_shape_free_cast' => 'Once per hour, can cast wild shape without expending a spell slot or Focus Point. Still counts as casting a spell.',
            'level_1_bonus'  => 'Wild Shape order spell (free-cast 1/hour). +1 Focus Point to pool.',
            'anathema'       => 'Refusing to return to natural form when it would endanger allies, using wild shape for frivolous entertainment rather than necessity or nature\'s service.',
          ],
        ],
      ],
      // ── Wild Shape ────────────────────────────────────────────────────────────
      'wild_shape' => [
        'type'           => 'Focus Spell (Order Spell, Polymorph)',
        'action_cost'    => 2,
        'tradition'      => 'Primal',
        'description'    => 'You transform into an animal form, gaining the statistics of that form. Each form is a polymorph effect; you retain your own Perception, mental ability scores, and spell abilities, but gain the physical statistics of the form.',
        'duration'       => '1 minute',
        'available_forms' => 'Determined by feats taken. Base forms: Small or Medium animal. Additional forms unlocked by: Ferocious Shape (Large), Soaring Shape (flying), Insect Shape (tiny insects), Dragon Shape (dragon), Plant Shape (plant creatures), Elemental Shape (elementals), Monstrosity Shape (enormous creatures).',
        'spell_level_rule' => 'Wild Shape always auto-heightens to half the druid\'s level rounded up (minimum 1). When used with metamagic that reduces spell level, reduce by 2 (minimum 1) — this limits available forms.',
        'form_control'    => 'Duration extends to 10 minutes if still in wild shape when minute expires and you Sustain the Spell. You cannot cast spells in most forms (except those with spellcasting ability noted in the form).',
        'note'            => 'Wild Order druids cast wild shape once per hour for free (no Focus Point). All other druids expend 1 Focus Point.',
      ],
      // ── Universal Anathema ────────────────────────────────────────────────────
      'anathema' => [
        'description'    => 'All druids observe the following universal anathema, regardless of order:',
        'universal_acts'  => [
          'Wearing metal armor or carrying a metal shield',
          'Teaching the Druidic language to non-druids',
          'Despoiling natural places without necessity',
          'Using magic or mundane means to overturn the natural cycle of life and death for personal power (e.g., necromancy for armies)',
        ],
        'consequence'    => 'Committing an anathema act removes all primal spellcasting and order benefits (focus pool, order spells, order-granted abilities) until an atone ritual is completed. Normal weapon and armor use continue unaffected.',
        'order_anathema' => 'Each order has additional anathema; see order definitions. Violating a second order\'s anathema (via Order Explorer) removes only those feats.',
      ],
    ],
    'monk' => [
      'id' => 'monk',
      'name' => 'Monk',
      'description' => 'The strength of your fist flows from your mind and spirit. You seek perfection—not through magic items or spellcasting—but through disciplined martial training, ki focus, and unarmed mastery.',
      'hp' => 10,
      'key_ability' => 'Strength or Dexterity',
      'key_ability_choice' => TRUE,
      'proficiencies' => [
        'perception'        => 'Trained',
        'fortitude'         => 'Expert',
        'reflex'            => 'Expert',
        'will'              => 'Expert',
        'unarmored'         => 'Expert',
        'simple_weapons'    => 'Trained',
        'unarmed'           => 'Trained',
        'class_dc'          => 'Trained',
        'ki_spell_attack'   => 'Trained',
        'ki_spell_dc'       => 'Trained',
      ],
      'armor_proficiency'  => ['unarmored'],
      'armor_restriction'  => "Cannot wear armor without explicit feat training; explorer's clothing only.",
      'skills'             => 'Choose 4 + Intelligence modifier',
      'trained_skills'     => 4,
      'weapons'            => 'Trained in simple weapons and unarmed attacks',
      // ── Unarmed Fist Profile ─────────────────────────────────────────────────
      'unarmed_fist' => [
        'damage'           => '1d6 bludgeoning',
        'traits'           => ['Agile', 'Finesse', 'Nonlethal', 'Unarmed'],
        'note'             => 'Monk fist base damage is 1d6 (not 1d4). No penalty for nonlethal attacks with monk unarmed strikes.',
      ],
      // ── Flurry of Blows ───────────────────────────────────────────────────────
      'flurry_of_blows' => [
        'action_cost'  => 1,
        'frequency'    => '1 per turn',
        'effect'       => 'Make two unarmed Strikes. Both attacks count for MAP (MAP increases normally).',
        'note'         => 'Both strikes must be unarmed attacks. Second use in same turn is blocked.',
      ],
      // ── Ki Spells & Focus Pool ─────────────────────────────────────────────────
      'ki_spells' => [
        'spellcasting_ability' => 'Wisdom',
        'focus_pool_start'     => 1,
        'focus_pool_per_feat'  => 1,
        'focus_pool_max'       => 3,
        'note'                 => 'Focus pool starts at 1 and increases from ki spell feats, to a maximum of 3.',
        'example_feats'        => ['ki_rush', 'ki_strike', 'wholeness_of_body', 'wild_winds_initiate'],
      ],
      'path_to_perfection' => [
        'options' => ['fortitude', 'reflex', 'will'],
        'first_level' => 7,
        'second_level' => 11,
        'legendary_level' => 15,
      ],
      // ── Stance Rules ──────────────────────────────────────────────────────────
      'stance_rules' => [
        'action_cost'         => 1,
        'traits'              => ['Stance'],
        'max_active_stances'  => 1,
        'note'                => 'Only one stance active at a time; entering a new stance ends the previous one. Exception: Fuse Stance feat (L20) allows two stances simultaneously.',
        'stance_examples' => [
          'mountain_stance' => [
            'id'             => 'mountain_stance',
            'name'           => 'Mountain Stance',
            'ac_bonus'       => '+4 item bonus to AC',
            'shove_trip_bonus' => '+2 circumstance bonus vs Shove and Trip',
            'dex_cap_to_ac'  => '+0',
            'speed_penalty'  => '–5 ft Speed',
            'requirement'    => 'Must be touching the ground.',
            'note'           => "Item AC bonus stacks with potency runes on mage armor / explorer's clothing.",
          ],
        ],
      ],
    ],
    'sorcerer' => [
      'id' => 'sorcerer',
      'name' => 'Sorcerer',
      'description' => 'You didn\'t choose to become a spellcaster—you were born one. Magic is in your blood, whether from a draconic bloodline or strange magical essence.',
      'hp' => 6,
      'key_ability' => 'Charisma',
      'proficiencies' => [
        'perception' => 'Trained',
        'fortitude' => 'Trained',
        'reflex' => 'Trained',
        'will' => 'Expert',
      ],
      'skills' => 'Choose 2 + Intelligence modifier',
      'weapons' => 'Trained in simple weapons',
      'spellcasting' => 'Bloodline spellcasting, Charisma',
      'trained_skills' => 2,
      'armor_proficiency' => ['unarmored'],
      'spell_repertoire' => [
        'type'               => 'spontaneous',
        'casting_ability'    => 'Charisma',
        'tradition'          => 'bloodline',
        'cantrips_at_1'      => 5,
        'slots_at_1'         => 3,
        'note'               => 'Sorcerers learn a fixed number of spells (spell repertoire) and can cast each known spell multiple times using available slots. Signature spells can be spontaneously heightened.',
      ],
      'signature_spells' => [
        'gained_at'  => 3,
        'count'      => 'one per spell rank',
        'note'       => 'A signature spell can be heightened to any rank for which you have a slot without learning each rank separately.',
      ],
      'blood_magic' => [
        'trigger'  => 'Cast a bloodline spell or cantrip',
        'effect'   => 'Bloodline-specific effect on caster or one target of the spell (choose when casting). See SORCERER_BLOODLINES for per-bloodline effect descriptions.',
        'note'     => 'Blood magic is automatic — no action cost. The effect persists for 1 round unless stated otherwise.',
      ],
    ],
    'alchemist' => [
      'id' => 'alchemist',
      'name' => 'Alchemist',
      'description' => 'You enjoy tinkering with alchemical items and formulas to discover their secrets. Your identity is defined by alchemical items — not spellcasting. You create bombs, elixirs, mutagens, and poisons using infused reagents and a formula book.',
      'hp' => 8,
      'key_ability' => 'Intelligence',
      'proficiencies' => [
        'perception' => 'Trained',
        'fortitude'  => 'Expert',
        'reflex'     => 'Expert',
        'will'       => 'Trained',
        'class_dc'   => 'Trained',
      ],
      'armor_proficiency' => ['light', 'medium', 'unarmored'],
      'skills' => 'Choose 3 + Intelligence modifier',
      'weapons' => 'Trained in simple weapons and alchemical bombs',
      'trained_skills' => 3,
      // ── Infused Reagents ─────────────────────────────────────────────────────
      'infused_reagents' => [
        'formula'        => 'level + Intelligence modifier (minimum 1)',
        'refresh'        => 'daily preparations',
        'consumed_by'    => ['advanced_alchemy', 'quick_alchemy'],
        'note'           => 'Reagent count of 0 blocks both Advanced Alchemy and Quick Alchemy.',
      ],
      // ── Advanced Alchemy ─────────────────────────────────────────────────────
      'advanced_alchemy' => [
        'timing'               => 'daily preparations',
        // 1 batch = 2 copies of one item; 3 copies for research-field signature items.
        'batch_copies'         => 2,
        'signature_batch_copies' => 3,
        'cost'                 => '1 infused reagent batch produces 2 copies of one alchemical item (3 copies for signature items)',
        'item_level_cap'       => 'character level',
        'items_are_infused'    => TRUE,
        'infused_expiry'       => 'Nonpermanent effects end at next daily preparations; active afflictions (e.g., slow-acting poisons) persist until their own duration expires.',
        'monetary_cost'        => FALSE,
        'requires_formula_book' => TRUE,
      ],
      // ── Quick Alchemy ────────────────────────────────────────────────────────
      'quick_alchemy' => [
        'action_cost'    => 1,
        'traits'         => ['Manipulate'],
        'cost'           => '1 infused reagent batch',
        'item_level_cap' => 'character level',
        'item_expiry'    => 'start of alchemist\'s next turn if not used',
        'requires_formula_book' => TRUE,
        // Level 9: Double Brew — up to 2 batches/items per action
        'double_brew_level'      => 9,
        'double_brew_note'       => 'Spend up to 2 reagent batches to create up to 2 items in 1 action; items need not be identical.',
        // Level 15: Alchemical Alacrity — up to 3 batches/items per action
        'alchemical_alacrity_level' => 15,
        'alchemical_alacrity_note'  => 'Spend up to 3 reagent batches to create up to 3 items in 1 action; one item is automatically stowed.',
      ],
      // ── Formula Book ─────────────────────────────────────────────────────────
      'formula_book' => [
        // Starting: 2 chosen common 1st-level formulas + 4 from Alchemical Crafting + 2 research-field bonus.
        'starting_value'         => '≤ 10 sp',
        'starting_formulas_note' => '2 chosen common 1st-level alchemical formulas plus those granted by Alchemical Crafting (4 common 1st-level) plus 2 research-field bonus formulas.',
        'per_level_formulas'     => 2,
        'per_level_note'         => 'At each level gained, automatically add 2 common alchemical item formulas of any craftable level.',
        'expansion'              => 'Additional formulas via purchase, finding in settlements, or the Inventor feat.',
        'restriction'            => 'Quick Alchemy and Advanced Alchemy can only produce items in the formula book.',
        'tracking'               => 'Formula book contents tracked separately from other item inventories.',
      ],
      // ── Research Field ────────────────────────────────────────────────────────
      'research_field' => [
        'selection'     => 'L1 choice; permanent (cannot change after L1)',
        'options' => [
          'bomber' => [
            'id'          => 'bomber',
            'name'        => 'Bomber',
            'description' => 'Specialization in alchemical bombs. Advanced alchemy produces bombs.',
            'starter_formulas'   => '2 common 1st-level alchemical bomb formulas (in addition to Alchemical Crafting formulas)',
            // Signature items: bombs; 1 batch = 3 copies of signature bombs.
            'signature_items'    => 'alchemical bombs',
            // Bomber ability: splash damage may be directed to primary target only, bypassing adjacent creatures.
            'splash_control'     => 'When throwing a splash-trait bomb, player may choose to apply splash damage only to the primary target (bypassing adjacent creatures).',
            'field_discovery_l5' => 'Each advanced alchemy batch may produce any 3 bombs (not required to be identical).',
            'perpetual_infusions_l7' => '2 chosen 1st-level bombs (recreated for free via Quick Alchemy with no reagent cost).',
            'perpetual_potency_l11'  => 'Eligible item level increases to 3rd-level bombs.',
            'greater_discovery_l13'  => 'Splash radius increases to 10 ft (15 ft with Expanded Splash feat).',
            'perpetual_perfection_l17' => 'Eligible item level increases to 11th-level bombs.',
          ],
          'chirurgeon' => [
            'id'          => 'chirurgeon',
            'name'        => 'Chirurgeon',
            'description' => 'Specialization in healing elixirs. Crafting proficiency substitutes for Medicine.',
            'starter_formulas'   => '2 common 1st-level healing elixir formulas (in addition to Alchemical Crafting formulas)',
            'signature_items'    => 'healing elixirs',
            // Crafting rank substitutes for Medicine rank for all prerequisites and checks.
            'crafting_substitutes_medicine' => TRUE,
            'medicine_note'      => 'Crafting proficiency rank substitutes for Medicine rank for prerequisites and all Medicine skill checks; Crafting modifier replaces Medicine modifier.',
            'field_discovery_l5' => 'Each advanced alchemy batch may produce any 3 healing elixirs (not identical required).',
            'perpetual_infusions_l7' => '2 chosen 1st-level healing elixirs. 10-minute immunity to HP healing from perpetual infusions per character after each use.',
            'perpetual_potency_l11'  => 'Eligible item level increases to 6th-level healing elixirs.',
            'greater_discovery_l13'  => 'Elixirs of life created via Quick Alchemy heal the maximum HP (no roll required).',
            'perpetual_perfection_l17' => 'Eligible item level increases to 11th-level healing elixirs.',
          ],
          'mutagenist' => [
            'id'          => 'mutagenist',
            'name'        => 'Mutagenist',
            'description' => 'Specialization in mutagens. Can benefit from mutagen drawbacks being ignored via higher-level features.',
            'starter_formulas'   => '2 common 1st-level alchemical mutagen formulas (in addition to Alchemical Crafting formulas)',
            'signature_items'    => 'mutagens',
            // Mutagenic Flashback: free action (once/day) — regain effects of one consumed mutagen for 1 minute.
            'mutagenic_flashback' => [
              'action_cost' => 0,
              'traits'      => ['Free Action'],
              'frequency'   => 'once per day',
              'effect'      => 'Choose one mutagen consumed since last daily preparations; gain its effects for 1 minute.',
            ],
            'field_discovery_l5' => 'Each advanced alchemy batch may produce any 3 mutagens (not identical required).',
            'perpetual_infusions_l7' => '2 chosen 1st-level mutagens (recreated for free via Quick Alchemy with no reagent cost).',
            'perpetual_potency_l11'  => 'Eligible item level increases to 3rd-level mutagens.',
            'greater_discovery_l13'  => 'May be under 2 mutagen effects simultaneously. A 3rd mutagen causes loss of one prior benefit (player\'s choice) but all drawbacks persist. Using a non-mutagen polymorph while under 2 mutagens: lose both benefits, retain both drawbacks.',
            'perpetual_perfection_l17' => 'Eligible item level increases to 11th-level mutagens.',
          ],
        ],
      ],
      // ── Additive Trait Rules ──────────────────────────────────────────────────
      'additive_rules' => [
        'note'            => 'Additive trait feats add one substance to a bomb or elixir during creation.',
        'max_per_item'    => 1,
        'spoil_on_second' => TRUE,
        'usable_only_with' => 'infused alchemical item creation',
        'level_stacking'   => 'Additive level adds to the modified item\'s level; combined level must not exceed advanced alchemy level.',
      ],
    ],
    'investigator' => [
      'id' => 'investigator',
      'name' => 'Investigator',
      'description' => 'You seek to uncover the truth, doggedly pursuing leads to reveal the plots of devious villains.',
      'hp' => 8,
      'key_ability' => 'Intelligence',
      'proficiencies' => [
        'perception' => 'Expert',
        'fortitude'  => 'Trained',
        'reflex'     => 'Expert',
        'will'       => 'Expert',
      ],
      // Light armor + unarmored; simple weapons + rapier.
      'armor'   => ['light', 'unarmored'],
      'weapons' => 'Trained in simple weapons and the rapier',
      // Total trained skills = 4 + Int + 1 (Society, always) + 1 (methodology skill).
      'trained_skills'         => 4,
      'class_skills'           => ['Society'],
      'methodology_bonus_skill' => TRUE,
      'skill_increases_per_level' => 'every_level_from_2',
      // ── Core Abilities ──────────────────────────────────────────────────────
      'devise_a_stratagem' => [
        'action_cost'      => 1,
        'traits'           => ['Fortune'],
        'frequency'        => '1 per round',
        'effect'           => 'Roll a d20 immediately; stored result replaces the next qualifying Strike attack roll this turn.',
        'qualifying_weapons' => ['agile melee', 'finesse melee', 'ranged', 'sap', 'agile unarmed', 'finesse unarmed'],
        'attack_modifier'  => 'Intelligence (replaces Strength/Dexterity on qualifying Strike)',
        'stored_roll' => [
          // Cleared at end of turn whether used or not.
          'discard_at_end_of_turn' => TRUE,
          'discard_if_no_qualifying_strike' => TRUE,
        ],
        // Free action when the target is an active lead.
        'active_lead_cost_reduction' => ['action_cost' => 0, 'condition' => 'target_is_active_lead'],
      ],
      'pursue_a_lead' => [
        'action_cost'   => '1 minute (exploration)',
        'benefit'       => '+1 circumstance bonus to investigative checks against the designated lead target.',
        'max_leads'     => 2,
        // Designating a 3rd lead removes the oldest automatically.
        'oldest_lead_removed_at_cap' => TRUE,
        'target_types'  => ['creature', 'object', 'location'],
      ],
      'clue_in' => [
        'action_cost' => 0,
        'traits'      => ['Reaction'],
        'frequency'   => '1 per 10 minutes',
        'trigger'     => 'Successful investigative check',
        'effect'      => 'Share the Pursue a Lead circumstance bonus with one ally within 30 feet.',
        'range'       => '30 feet',
      ],
      'strategic_strike' => [
        'description' => 'Precision damage on attacks preceded by Devise a Stratagem in the same turn.',
        'damage_type' => 'precision',
        // Only the highest precision damage applies (does not stack with sneak attack).
        'precision_damage_no_stack' => TRUE,
        'progression' => [
          1  => '1d6',
          5  => '2d6',
          9  => '3d6',
          13 => '4d6',
          17 => '5d6',
        ],
      ],
      // ── Methodologies ───────────────────────────────────────────────────────
      'methodology' => [
        'required' => TRUE,
        'note'     => 'Chosen at L1; grants one additional trained skill plus methodology-specific features.',
        'options' => [
          'alchemical-sciences' => [
            'id'   => 'alchemical-sciences',
            'name' => 'Alchemical Sciences',
            'auto_grants' => [
              'skill_proficiency' => 'Crafting',
              'feat'              => 'Alchemical Crafting',
            ],
            'formula_book' => TRUE,
            // Daily preparations produce versatile vials = Int modifier.
            'versatile_vials' => [
              'count_basis' => 'intelligence_modifier',
              'refreshed'   => 'daily_preparations',
            ],
            'quick_tincture' => [
              'id'          => 'quick-tincture',
              'action_cost' => 1,
              'effect'      => 'Consume one versatile vial to produce an alchemical item from known formulas.',
              'cost'        => 'one versatile vial',
            ],
          ],
          'empiricism' => [
            'id'   => 'empiricism',
            'name' => 'Empiricism',
            'auto_grants' => [
              'skill_proficiency' => 'one Intelligence-based skill (player choice)',
              'feat'              => "That's Odd",
            ],
            'expeditious_inspection' => [
              'id'          => 'expeditious-inspection',
              'action_cost' => 0,
              'traits'      => ['Free Action'],
              'frequency'   => '1 per 10 minutes',
              'options'     => ['Recall Knowledge', 'Seek', 'Sense Motive'],
              'effect'      => 'Perform one of the listed actions instantly.',
            ],
            // Empiricism removes the lead requirement for Devise a Stratagem action cost.
            // Free-action waiver applies only to the action cost, not other lead-dependent effects.
            'devise_a_stratagem_lead_waiver' => TRUE,
            'devise_a_stratagem_lead_waiver_note' => 'Empiricism waiver applies only to Devise a Stratagem action cost; other lead-dependent effects still require an active lead.',
          ],
          'forensic-medicine' => [
            'id'   => 'forensic-medicine',
            'name' => 'Forensic Medicine',
            'auto_grants' => [
              'skill_proficiency' => 'Medicine',
              'feats' => ['Battle Medicine', 'Forensic Acumen'],
            ],
            'battle_medicine_bonus' => [
              // Adds investigator level to Battle Medicine healing result.
              'bonus_type'  => 'investigator_level',
              'applies_to'  => 'battle_medicine_healing',
            ],
            // Reduces Battle Medicine recovery immunity from 1 day to 1 hour.
            'battle_medicine_immunity_duration' => '1 hour',
          ],
          'interrogation' => [
            'id'   => 'interrogation',
            'name' => 'Interrogation',
            'auto_grants' => [
              'skill_proficiency' => 'Diplomacy',
              'feat'              => 'No Cause for Alarm',
            ],
            // Pursue a Lead can designate a social target in conversation mode.
            'pursue_lead_social_mode' => TRUE,
            'pointed_question' => [
              'id'          => 'pointed-question',
              'action_cost' => 1,
              'skills'      => ['Intimidation', 'Deception'],
              'effect'      => 'Expose an inconsistency in a target\'s statements.',
              // Target must have made a statement this encounter (GM adjudicated).
              'requires_prior_statement' => TRUE,
              'prior_statement_note'     => 'GM check: target must have made a statement this encounter.',
            ],
          ],
        ],
      ],
    ],
    'oracle' => [
      'id' => 'oracle',
      'name' => 'Oracle',
      'description' => 'You draw upon divine power through your mysterious connection to a curse that grants you abilities.',
      'hp' => 8,
      'key_ability' => 'Charisma',
      'proficiencies' => [
        'perception' => 'Trained',
        'fortitude'  => 'Trained',
        'reflex'     => 'Trained',
        'will'       => 'Expert',
      ],
      'skills' => 'Choose 3 + Intelligence modifier',
      'weapons' => 'Trained in simple weapons',
      'trained_skills' => 3,
      // ── Spellcasting ────────────────────────────────────────────────────────
      'spellcasting' => 'Divine spontaneous spellcasting, Charisma',
      'spontaneous'  => TRUE,
      // All material components replaced by somatic components for oracle spells.
      'somatic_only' => TRUE,
      'repertoire_start' => [
        'first'    => 2,
      ],
      // Cantrips auto-heighten to half class level rounded up.
      'cantrip_heightening' => 'half_level_round_up',
      // Signature Spells: one per accessible spell level, cast at any available level.
      'signature_spells' => [
        'unlocks_at_level' => 3,
        'count_per_spell_level' => 1,
        'note' => 'Each signature spell can be cast at any of your available spell levels.',
      ],
      // ── Mystery ─────────────────────────────────────────────────────────────
      'mystery' => [
        'required' => TRUE,
        'options'  => ['ancestors', 'battle', 'bones', 'cosmos', 'flames', 'life', 'lore', 'tempest'],
        'note'     => 'Chosen at L1; cannot change. Grants initial/advanced/greater revelation spells and unique 4-stage curse. See ORACLE_MYSTERIES.',
      ],
      // ── Revelation Spells ───────────────────────────────────────────────────
      'revelation_spells_at_l1' => [
        'count' => 2,
        // First revelation is always the mystery's initial_revelation (no player choice).
        'initial_fixed'   => TRUE,
        // Second is chosen from the mystery's associated domain spells (player choice).
        'second_is_domain_choice' => TRUE,
        'note' => 'First = mystery initial_revelation (fixed); second = domain spell choice from mystery.',
      ],
      // ── Focus Pool ──────────────────────────────────────────────────────────
      'focus_pool' => [
        'start'  => 2,
        'cap'    => 3,
        'note'   => 'Oracle starts with 2 Focus Points (unique — not the default 1). See FOCUS_POOLS[oracle].',
      ],
      // ── Oracular Curse ──────────────────────────────────────────────────────
      'cursebound' => [
        'rule'   => 'Every revelation spell carries the Cursebound trait. Casting any one advances the oracle curse tracker by one stage.',
        'traits' => ['Curse', 'Divine', 'Necromancy'],
        'stages' => 4,
        // Stage 0 (basic) is always active from character creation.
        'basic_always_active' => TRUE,
        'state_machine' => [
          'basic_to_minor'       => 'Cast any cursebound (revelation) spell while at basic.',
          'minor_to_moderate'    => 'Cast any cursebound (revelation) spell while at minor.',
          'moderate_to_overwhelmed' => 'Cast any cursebound (revelation) spell while at moderate.',
          'overwhelmed'          => 'Cannot cast or sustain any revelation spell until next daily preparations.',
          'refocus_at_moderate'  => 'Refocusing while at moderate (or overwhelmed) resets curse to minor and restores 1 Focus Point.',
          'daily_reset'          => 'Resting 8 hours and completing daily preparations returns curse to basic.',
        ],
        // The curse cannot be removed, mitigated, or suppressed by spells or items.
        'irremovable' => TRUE,
        'irremovable_note' => 'Remove curse and similar effects have no effect on the oracular curse; it is a class feature, not a removable affliction.',
      ],
    ],
    'swashbuckler' => [
      'id' => 'swashbuckler',
      'name' => 'Swashbuckler',
      'description' => 'You fight with flair and style, performing daring athletic feats in the heat of battle.',
      'hp' => 10,
      'key_ability' => 'Dexterity',
      'proficiencies' => [
        'perception' => 'Expert',
        // Fortitude upgrades to Expert at L3.
        'fortitude' => 'Trained',
        'reflex' => 'Expert',
        'will' => 'Expert',
        'class_dc' => 'Trained',
      ],
      'armor_proficiency' => ['light', 'unarmored'],
      'skills' => 'Choose 5 + Intelligence modifier',
      'weapons' => 'Trained in simple and martial weapons',
      'trained_skills' => 5,
      // ── Panache ─────────────────────────────────────────────────────────────
      'panache' => [
        'type'   => 'binary',
        'note'   => 'In or out; persists until encounter ends or a Finisher is used.',
        // Panache is consumed immediately when a Finisher is performed (before outcome resolves).
        'consumed_on_finisher' => TRUE,
        'speed_bonus_without_panache' => [
          // Half the Vivacious Speed bonus, rounded down to nearest 5 ft.
          // At L1-L2, Vivacious Speed is not yet active; base +5 status bonus applies.
          'L1'  => 0,
          'L3'  => 5,
          'L7'  => 7,  // half of 15, rounded down to nearest 5 = 5; PF2e spec says 7→5
          'L11' => 10,
          'L15' => 12, // half of 25 = 12 → nearest 5 = 10
          'L19' => 15,
          'note' => 'Without panache: gain half the Vivacious Speed bonus, rounded down to nearest 5 ft.',
        ],
        'speed_bonus_with_panache' => [
          // L1-L2: basic +5 status bonus. Replaces with Vivacious Speed at L3+.
          'L1'  => 5,
          'L3'  => 10,
          'L7'  => 15,
          'L11' => 20,
          'L15' => 25,
          'L19' => 30,
          'note' => 'Status bonus to all movement speeds while panache is active.',
        ],
        'circumstance_bonus' => [
          'value'  => 1,
          'note'   => '+1 circumstance bonus to checks that would earn panache per selected style.',
        ],
        // Finishers require panache; other Strikes with a qualifying weapon grant flat precision.
        'enables_finishers' => TRUE,
        'panache_earn_rule' => 'Succeed at the style\'s associated skill check vs. relevant DC.',
        'gm_award_dc' => 'Very Hard',
        'gm_award_note' => 'GM may award panache for particularly daring non-standard actions.',
        'no_attack_after_finisher' => TRUE,
        'no_attack_after_finisher_note' => 'No additional attack-trait actions may be taken that turn after a Finisher.',
      ],
      // ── Swashbuckler Styles ─────────────────────────────────────────────────
      'style' => [
        'selection' => 'L1 choice; permanent',
        'options' => [
          'battledancer' => [
            'trained_skill' => 'Performance',
            'bonus_feat'    => 'Fascinating Performance',
            'panache_via'   => 'Performance vs. foe Will DC',
          ],
          'braggart' => [
            'trained_skill' => 'Intimidation',
            'panache_via'   => 'Demoralize (success)',
          ],
          'fencer' => [
            'trained_skill' => 'Deception',
            'panache_via'   => 'Feint or Create a Diversion (success)',
          ],
          'gymnast' => [
            'trained_skill' => 'Athletics',
            'panache_via'   => 'Grapple, Shove, or Trip (success)',
          ],
          'wit' => [
            'trained_skill' => 'Diplomacy',
            'bonus_feat'    => 'Bon Mot',
            'panache_via'   => 'Bon Mot (success)',
          ],
        ],
        'note' => 'Style grants Trained proficiency in its associated skill and (for battledancer/wit) a bonus skill feat.',
      ],
      // ── Precise Strike ──────────────────────────────────────────────────────
      'precise_strike' => [
        'requires_panache' => TRUE,
        'requires_weapon'  => 'agile or finesse melee, OR agile/finesse unarmed attack',
        // Non-Finisher Strike: flat precision damage (not rolled dice).
        'flat_bonus_by_level' => [1 => 2, 5 => 3, 9 => 4, 13 => 5, 17 => 6],
        // Finisher Strike: precision dice.
        'finisher_dice_by_level' => [1 => '2d6', 5 => '3d6', 9 => '4d6', 13 => '5d6', 17 => '6d6'],
        'note' => 'Precise Strike bonus type switches: flat precision on normal Strikes, rolled dice on Finishers.',
      ],
      // ── Finisher Actions ────────────────────────────────────────────────────
      'finishers' => [
        'require_panache' => TRUE,
        'panache_consumed_immediately' => TRUE,
        'failure_note'    => 'Some Finishers have a Failure effect (partial damage). Critical failures do NOT trigger failure effects.',
        'list' => [
          'confident-finisher' => [
            'id'          => 'confident-finisher',
            'name'        => 'Confident Finisher',
            'actions'     => 1,
            'level'       => 1,
            'traits'      => ['Finisher', 'Swashbuckler'],
            'description' => 'You make a precise Strike against a foe. On a success, you deal the full Finisher precise strike damage (rolled dice). On a failure, you deal half that damage as a flat numeric value (not rolled). Critical failure: no damage.',
          ],
        ],
      ],
      // ── Opportune Riposte (L3) ───────────────────────────────────────────────
      'opportune_riposte' => [
        'type'        => 'Reaction',
        'level_gained' => 3,
        'trigger'     => 'A foe critically fails a Strike against you.',
        'effect'      => 'Make a melee Strike against the foe, OR Disarm the weapon that missed.',
      ],
      // ── Exemplary Finisher (L9) ──────────────────────────────────────────────
      'exemplary_finisher' => [
        'level_gained'     => 9,
        'trigger'          => 'A Finisher Strike hits.',
        'effect'           => 'Apply a style-specific bonus effect determined by your selected Swashbuckler Style.',
        'style_effects' => [
          'battledancer' => 'You Step as a free action.',
          'braggart'     => 'The foe loses temporary immunity to Demoralize.',
          'fencer'       => 'The foe is flat-footed until your next turn.',
          'gymnast'      => 'Against a grabbed, restrained, or prone foe, gain a circumstance bonus to damage equal to twice the weapon damage dice count.',
          'wit'          => 'The foe takes a -2 circumstance penalty to attack rolls against you until the start of your next turn.',
        ],
      ],
    ],
    'witch' => [
      'id' => 'witch',
      'name' => 'Witch',
      'description' => 'You command powerful magic through your patron, who granted you a familiar to aid your spellcasting. Your familiar is a class-locked feature that stores all your spells; you must commune with it to prepare each day.',
      'hp' => 6,
      'key_ability' => 'Intelligence',
      'proficiencies' => [
        'perception' => 'Trained',
        'fortitude' => 'Trained',
        'reflex' => 'Trained',
        'will' => 'Expert',
      ],
      'armor_proficiency' => 'unarmored_only',
      'skills' => 'Choose 3 + Intelligence modifier',
      'weapons' => 'Trained in simple weapons',
      'spellcasting' => 'Patron spellcasting, Intelligence',
      'trained_skills' => 3,
      'familiar' => [
        'required' => TRUE,
        'stores_spells' => TRUE,
        'patron_granted_spell' => 1,
        'bonus_abilities_at_levels' => [1, 6, 12, 18],
        'scroll_learning' => TRUE,
        'death_note' => 'Familiar death does not erase known spells; replacement familiar with all same spells granted at next daily prep.',
      ],
      'hexes' => [
        'focus_pool_start' => 1,
        'refocus' => '10 minutes communing with familiar',
        'one_hex_per_turn' => TRUE,
        'hex_cantrips_free' => TRUE,
        'hex_cantrip_auto_heighten' => 'half level rounded up',
      ],
    ],

    // ── Guns and Gears ────────────────────────────────────────────────────────
    'gunslinger' => [
      'id'          => 'gunslinger',
      'name'        => 'Gunslinger',
      'source_book' => 'gng',
      'description' => 'You have a flair for firearms and rely on your skill with a gun to navigate a dangerous world. You combine martial prowess with a quick draw and devastating precision from range.',
      'hp'          => 8,
      'key_ability' => 'Dexterity',
      'proficiencies' => [
        'perception' => 'Expert',
        'fortitude'  => 'Expert',
        'reflex'     => 'Expert',
        'will'       => 'Trained',
        'class_dc'   => 'Trained',
      ],
      'armor_proficiency' => ['light', 'medium', 'unarmored'],
      'skills'        => 'Choose 3 + Intelligence modifier',
      'weapons'       => 'Expert in simple and martial firearms and crossbows; Trained in simple and martial melee weapons and advanced firearms',
      'trained_skills' => 3,
      // Singular Expertise: gunslinger gains firearm/crossbow proficiency one
      // rank ahead of other martial weapons (Expert at L1, Master at L5).
      'singular_expertise' => [
        'note'         => 'At L1, Gunslinger starts at Expert with all firearms and crossbows; advances to Master at L5 and Legendary at L13.',
        'applies_to'   => ['firearm', 'crossbow'],
      ],
      // Way subclass — required selection at L1; persists permanently.
      'subclass' => [
        'key'           => 'way',
        'label'         => 'Way',
        'selection_at'  => 1,
        'permanent'     => TRUE,
        'valid_values'  => ['drifter', 'vanguard', 'sniper', 'pistolero', 'reloading'],
        'options' => [
          'drifter'   => [
            'id'      => 'drifter',
            'name'    => 'Way of the Drifter',
            'benefit' => 'You are a wanderer, mixing close-quarters combat with your firearm. You gain the Sword and Pistol feat. Your Way\'s Slinger\'s Reload is One for One.',
            'deed_level_1' => 'One for One (reload + Strike; melee and ranged together)',
          ],
          'vanguard'  => [
            'id'      => 'vanguard',
            'name'    => 'Way of the Vanguard',
            'benefit' => 'You advance through the battlefield, battering foes with your weapon and your gun. Your Way\'s Slinger\'s Reload is Running Reload.',
            'deed_level_1' => 'Running Reload (Reload + Stride or Step)',
          ],
          'sniper'    => [
            'id'      => 'sniper',
            'name'    => 'Way of the Sniper',
            'benefit' => 'You specialize in shooting from cover, eliminating foes before they know you are there. Your Way\'s Slinger\'s Reload is Alacritous Reload.',
            'deed_level_1' => 'Alacritous Reload (free Reload on Initiative)',
          ],
          'pistolero' => [
            'id'      => 'pistolero',
            'name'    => 'Way of the Pistolero',
            'benefit' => 'You wield pistols with style and precision, making every shot count. Your Way\'s Slinger\'s Reload is Pistol Twirl.',
            'deed_level_1' => 'Pistol Twirl (Demoralize with your firearm)',
          ],
          'reloading' => [
            'id'      => 'reloading',
            'name'    => 'Way of the Reloading',
            'benefit' => 'You have mastered quick reloading techniques, keeping your weapons ready at all times. Your Way\'s Slinger\'s Reload is Quick Draw.',
            'deed_level_1' => 'Quick Draw (Draw + Strike in one action)',
          ],
        ],
      ],
      // Class features unlocked at level.
      'class_features' => [
        1 => ['singular_expertise', 'initial_deed', "slinger's_reload", 'gunslinger_weapon_mastery'],
        3 => ['stubborn'],
        5 => ['weapon_expertise'],
        7 => ['vigilant_senses'],
        9 => ['wall_shot'],
        11 => ['medium_armor_expertise'],
        13 => ['improved_weapon_expertise'],
        15 => ['evasion'],
        17 => ['greater_weapon_specialization'],
        19 => ['legendary_shot'],
      ],
    ],

    'inventor' => [
      'id'          => 'inventor',
      'name'        => 'Inventor',
      'source_book' => 'gng',
      'description' => 'You are a genius at crafting new things — you have built an innovative device that sets you apart from all other adventurers. Whether your invention is a powerful weapon, a suit of modified armor, or a mechanical construct companion, you rely on your genius to survive.',
      'hp'          => 8,
      'key_ability' => 'Intelligence',
      'proficiencies' => [
        'perception' => 'Trained',
        'fortitude'  => 'Expert',
        'reflex'     => 'Trained',
        'will'       => 'Trained',
        'class_dc'   => 'Trained',
      ],
      'armor_proficiency' => ['light', 'medium', 'unarmored'],
      'skills'        => 'Choose 3 + Intelligence modifier',
      'weapons'       => 'Trained in simple weapons',
      'trained_skills' => 3,
      // Innovation subclass — required selection at L1; permanent.
      'subclass' => [
        'key'           => 'innovation',
        'label'         => 'Innovation',
        'selection_at'  => 1,
        'permanent'     => TRUE,
        'valid_values'  => ['construct', 'weapon', 'armor'],
        'options' => [
          'construct' => [
            'id'           => 'construct',
            'name'         => 'Construct Innovation',
            'benefit'      => 'You have built a Construct Companion — a clockwork or mechanical construct that fights alongside you and obeys your commands.',
            'companion_type' => 'construct_companion',
            'companion_level' => 1,
          ],
          'weapon'    => [
            'id'      => 'weapon',
            'name'    => 'Weapon Innovation',
            'benefit' => 'You have crafted an innovative weapon with a built-in modification. Your weapon innovation can be a melee or ranged weapon and gains one free modification at L1.',
          ],
          'armor'     => [
            'id'      => 'armor',
            'name'    => 'Armor Innovation',
            'benefit' => 'You have built a suit of innovative armor with a built-in modification. Your armor innovation can be any armor type and gains one free modification at L1.',
          ],
        ],
      ],
      // Overdrive: 1-action Interact; Intelligence check to temporarily boost
      // weapon damage. Failure is neutral; critical failure = explosion (self damage).
      'overdrive' => [
        'action_cost'      => 1,
        'action_traits'    => ['Manipulate'],
        'check'            => 'Crafting',
        'dc_formula'       => '15 + character level',
        'success_bonus'    => '+2 to weapon damage rolls (or +3 with a critical success)',
        'success_duration' => '1 minute',
        'failure_effect'   => 'No effect.',
        'crit_fail_effect' => 'Explosion: you take 1d6 fire damage (increases by 1d6 at L3, L7, L11, L15, L19).',
        'unstable_flag'    => FALSE,
      ],
      // Unstable actions: higher-risk class actions; on a critical failure the
      // character takes splash damage. Server tracks unstable_state per action.
      'unstable_actions' => [
        'rule'              => 'Unstable actions have a critical-failure consequence: the inventor takes splash damage (fire, 1d6 + level / 2).',
        'server_computed'   => TRUE,
        'tracked_fields'    => ['last_unstable_action', 'last_unstable_roll', 'last_unstable_damage'],
      ],
      // Class features.
      'class_features' => [
        1  => ['overdrive', 'innovation', 'explode', 'offensive_boost'],
        3  => ['inventions_expertise'],
        5  => ['inventor_weapon_expertise'],
        7  => ['breakthrough_innovation'],
        9  => ['inventor_weapon_specialization'],
        11 => ['medium_armor_expertise'],
        13 => ['revolutionary_innovation'],
        15 => ['armor_mastery'],
        17 => ['greater_weapon_specialization'],
        19 => ['inventive_mastery'],
      ],
    ],

    // ── Secrets of Magic: Magus ───────────────────────────────────────────
    'magus' => [
      'id'          => 'magus',
      'name'        => 'Magus',
      'source_book' => 'som',
      'hp'          => 8,
      'key_ability' => ['strength', 'dexterity'],
      'tradition'   => 'arcane',
      'spellcasting_type' => 'prepared',
      'max_spell_rank'    => 5,
      'proficiencies' => [
        'perception'        => 'trained',
        'fortitude'         => 'expert',
        'reflex'            => 'trained',
        'will'              => 'expert',
        'unarmored_defense' => 'trained',
        'light_armor'       => 'trained',
        'medium_armor'      => 'trained',
        'simple_weapons'    => 'trained',
        'martial_weapons'   => 'trained',
        'spell_attack'      => 'trained',
        'spell_dc'          => 'trained',
      ],
      'trained_skills' => 2,
      'subclass' => [
        'key'          => 'hybrid_study',
        'valid_values' => ['inexorable-iron', 'laughing-shadow', 'sparkling-targe', 'starlit-span', 'twisting-tree'],
        'options'      => [
          ['id' => 'inexorable-iron',  'name' => 'Inexorable Iron',  'benefit' => 'Your Spellstrike carries the weight of inexorable iron. After a successful Spellstrike, you gain resistance 5 to physical damage until the start of your next turn. When you cast a spell to recharge Spellstrike you may also Sheathe or Draw a weapon.'],
          ['id' => 'laughing-shadow',  'name' => 'Laughing Shadow',  'benefit' => 'You blend magic and mobility. When you Spellstrike you may Step before or after the Strike. You gain darkvision.'],
          ['id' => 'sparkling-targe',  'name' => 'Sparkling Targe',  'benefit' => 'You draw power from your shield. When you Shield Block after a Spellstrike you gain resistance 5 to the damage type of the spell used.'],
          ['id' => 'starlit-span',     'name' => 'Starlit Span',     'benefit' => 'You make Spellstrikes with ranged weapons instead of melee. The spell must have a range of touch or can be cast through the Strike.'],
          ['id' => 'twisting-tree',    'name' => 'Twisting Tree',    'benefit' => 'You fight with a staff in both hands. Your staff gains the reach and trip traits. Staffs in your hands count as both the Staff and Bludgeoning category.'],
        ],
      ],
      'class_features' => [
        1  => ['arcane_spellcasting', 'hybrid_study', 'spellstrike', 'arcane_cascade'],
        3  => ['studious_spells', 'alertness'],
        5  => ['weapon_expertise', 'lightning_reflexes'],
        7  => ['weapon_specialization', 'medium_armor_expertise'],
        9  => ['magus_mastery', 'resolve'],
        11 => ['greater_weapon_specialization'],
        13 => ['medium_armor_mastery'],
        15 => ['magus_expertise'],
        17 => ['greater_weapon_specialization_3rd'],
        19 => ['true_magus'],
      ],
    ],

    // ── Secrets of Magic: Summoner ────────────────────────────────────────
    'summoner' => [
      'id'          => 'summoner',
      'name'        => 'Summoner',
      'source_book' => 'som',
      'hp'          => 10,
      'key_ability' => ['charisma'],
      'tradition'   => 'eidolon',  // unique: tradition determined by eidolon type
      'spellcasting_type' => 'spontaneous',
      'max_spell_rank'    => 5,
      'proficiencies' => [
        'perception'        => 'trained',
        'fortitude'         => 'trained',
        'reflex'            => 'trained',
        'will'              => 'expert',
        'unarmored_defense' => 'trained',
        'light_armor'       => 'trained',
        'simple_weapons'    => 'trained',
        'unarmed_attacks'   => 'trained',
        'spell_attack'      => 'trained',
        'spell_dc'          => 'trained',
      ],
      'trained_skills' => 4,
      'subclass' => [
        'key'          => 'eidolon_type',
        'valid_values' => ['angel', 'demon', 'dragon', 'fey', 'plant', 'undead'],
        'options'      => [
          ['id' => 'angel',  'name' => 'Angelic Eidolon',  'tradition' => 'divine',  'alignment_restriction' => 'good', 'granted_spells' => ['heal', 'spirit-link']],
          ['id' => 'demon',  'name' => 'Demonic Eidolon',  'tradition' => 'divine',  'alignment_restriction' => 'evil', 'granted_spells' => ['fear', 'harm']],
          ['id' => 'dragon', 'name' => 'Draconic Eidolon', 'tradition' => 'arcane',  'alignment_restriction' => null,   'granted_spells' => ['true-strike', 'resist-energy']],
          ['id' => 'fey',    'name' => 'Fey Eidolon',      'tradition' => 'primal',  'alignment_restriction' => null,   'granted_spells' => ['charm', 'hideous-laughter']],
          ['id' => 'plant',  'name' => 'Plant Eidolon',    'tradition' => 'primal',  'alignment_restriction' => null,   'granted_spells' => ['tanglefoot', 'pass-without-trace']],
          ['id' => 'undead', 'name' => 'Undead Eidolon',   'tradition' => 'occult',  'alignment_restriction' => 'evil', 'granted_spells' => ['chill-touch', 'false-life']],
        ],
      ],
      'class_features' => [
        1  => ['eidolon', 'act_together', 'share_resonance', 'spell_repertoire'],
        3  => ['skill_increase', 'eidolon_evolution_1'],
        5  => ['ability_boosts', 'skill_increase', 'eidolon_unarmed_expertise'],
        7  => ['weapon_specialization', 'eidolon_weapon_specialization'],
        9  => ['alertness', 'eidolon_evolution_2'],
        11 => ['summoner_expertise', 'eidolon_expertise'],
        13 => ['eidolon_evolution_3', 'medium_armor_expertise'],
        15 => ['greater_weapon_specialization', 'eidolon_greater_weapon_specialization'],
        17 => ['eidolon_evolution_4'],
        19 => ['primal_evolution'],
      ],
    ],
  ];

  // ── Secrets of Magic ──────────────────────────────────────────────────────
  // Appended here so CLASSES and CLASS_FEATS remain one const each.
  // MAGUS_FOCUS_SPELLS and SUMMONER_FOCUS_SPELLS are separate consts below.
  // ─────────────────────────────────────────────────────────────────────────

  /**
   * PF2e Class Feats (Level 1 feats available at character creation).
   * Organized by class with feat traits, prerequisites, and effects.
   */

  /**
   * Heritage-granted reaction abilities catalog.
   *
   * Key: reaction ability ID (matches granted_abilities entries in HERITAGES).
   * Each entry describes the trigger, effect, and type for use by the combat engine.
   */
  public const HERITAGE_REACTIONS = [
    'call-on-ancient-blood' => [
      'id'          => 'call-on-ancient-blood',
      'name'        => 'Call on Ancient Blood',
      'action_type' => 'reaction',
      'heritage'    => 'ancient-blooded-dwarf',
      'ancestry'    => 'Dwarf',
      'trigger'     => 'saving_throw_before_roll_magical',
      'effect'      => [
        'type'        => 'circumstance_bonus',
        'stat'        => 'saving_throw',
        'value'       => 1,
        'duration'    => 'end_of_turn',
        'includes_trigger' => TRUE,
      ],
      'description' => 'Your ancestors\' innate resistance to magic surges. You gain a +1 circumstance bonus to saving throws until the end of this turn (including the triggering save).',
    ],
  ];

  /**
   * Returns the granted ability IDs for a given ancestry and heritage ID.
   *
   * Usage: CharacterRulesCatalog::getHeritageGrantedAbilities('Dwarf', 'ancient-blooded-dwarf')
   *
   * @param string $ancestry_canonical
   *   Canonical ancestry name (e.g., 'Dwarf').
   * @param string $heritage_id
   *   Heritage machine ID (e.g., 'ancient-blooded-dwarf').
   *
   * @return string[]
   *   Array of granted ability IDs, or empty array if none.
   */
  public static function getHeritageGrantedAbilities(string $ancestry_canonical, string $heritage_id): array {
    $heritages = self::HERITAGES[$ancestry_canonical] ?? [];
    foreach ($heritages as $heritage) {
      if (($heritage['id'] ?? '') === $heritage_id) {
        return $heritage['granted_abilities'] ?? [];
      }
    }
    return [];
  }

  /**
   * Validates that a heritage_id belongs to the given ancestry.
   *
   * @param string $ancestry_canonical
   *   Canonical ancestry name.
   * @param string $heritage_id
   *   Heritage machine ID to validate.
   *
   * @return bool
   *   TRUE if the heritage is valid for this ancestry.
   */
  public static function isValidHeritageForAncestry(string $ancestry_canonical, string $heritage_id): bool {
    $heritages = self::HERITAGES[$ancestry_canonical] ?? [];
    foreach ($heritages as $heritage) {
      if (($heritage['id'] ?? '') === $heritage_id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns ancestry feats with inherited source-book metadata applied.
   *
   * @param string|null $ancestry_canonical
   *   Optional canonical ancestry name. When omitted, returns the full feat map.
   *
   * @return array
   *   Either the full ancestry feat map or a single ancestry's feat list.
   */
  public static function getAncestryFeats(?string $ancestry_canonical = NULL): array {
    if ($ancestry_canonical !== NULL) {
      return self::normalizeFeatList(
        self::ANCESTRY_FEATS[$ancestry_canonical] ?? [],
        self::ANCESTRIES[$ancestry_canonical]['source_book'] ?? 'crb'
      );
    }

    $feats = [];
    foreach (array_keys(self::ANCESTRY_FEATS) as $ancestry_name) {
      $feats[$ancestry_name] = self::getAncestryFeats($ancestry_name);
    }
    return $feats;
  }

  /**
   * Returns class feats with inherited source-book metadata applied.
   *
   * @param string|null $class_id
   *   Optional class machine ID. When omitted, returns the full feat map.
   *
   * @return array
   *   Either the full class feat map or a single class's feat list.
   */
  public static function getClassFeats(?string $class_id = NULL): array {
    if ($class_id !== NULL) {
      return self::normalizeFeatList(
        self::CLASS_FEATS[$class_id] ?? [],
        self::CLASSES[$class_id]['source_book'] ?? 'crb'
      );
    }

    $feats = [];
    foreach (array_keys(self::CLASS_FEATS) as $current_class_id) {
      $feats[$current_class_id] = self::getClassFeats($current_class_id);
    }
    return $feats;
  }

  public static function getClassData(string $class_id): ?array {
    return self::CLASSES[strtolower($class_id)] ?? NULL;
  }

  public static function mergeInitialClassProficiencies(
    string $class_id,
    array $stored = []
  ): array {
    $defaults = array_map(
      static fn(mixed $rank): string => (string) $rank,
      (array) (self::CLASSES[strtolower($class_id)]['proficiencies'] ?? [])
    );
    $rank_order = ['untrained', 'trained', 'expert', 'master', 'legendary'];
    foreach ($stored as $key => $rank) {
      $normalized_rank = strtolower(trim((string) $rank));
      $rank_index = array_search($normalized_rank, $rank_order, TRUE);
      if ($rank_index === FALSE) {
        throw new \UnexpectedValueException(
          sprintf(
            'Invalid stored proficiency rank for %s.%s: %s',
            strtolower($class_id),
            (string) $key,
            (string) $rank
          )
        );
      }
      $default_rank = strtolower(trim((string) ($defaults[$key] ?? 'untrained')));
      $default_index = array_search($default_rank, $rank_order, TRUE);
      if ($default_index === FALSE || $rank_index > $default_index) {
        $defaults[(string) $key] = (string) $rank;
      }
    }
    return $defaults;
  }

  public static function getClassHP(string $class_id): int {
    return (int) (self::getClassData($class_id)['hp'] ?? 8);
  }

  /**
   * Canonical weapon-group choices from the PF2e weapon catalog.
   *
   * @return array<string,string>
   */
  public static function getWeaponGroupOptions(): array {
    return EquipmentCatalogService::getWeaponGroupOptions();
  }

  /**
   * Returns general feats with CRB as the implicit source book.
   *
   * @return array[]
   *   General feat definitions.
   */
  public static function getGeneralFeats(): array {
    return self::normalizeFeatList(self::GENERAL_FEATS, 'crb');
  }

  /**
   * Returns skill feats with CRB as the implicit source book.
   *
   * @return array[]
   *   Skill feat definitions.
   */
  public static function getSkillFeats(): array {
    return self::normalizeFeatList(self::SKILL_FEATS, 'crb');
  }

  /**
   * Applies inherited metadata defaults to a feat list.
   *
   * @param array[] $feats
   *   Feat definitions.
   * @param string $default_source_book
   *   Source book to apply when a feat omits one.
   *
   * @return array[]
   *   Normalized feat definitions.
   */
  private static function normalizeFeatList(array $feats, string $default_source_book): array {
    foreach ($feats as &$feat) {
      if (($feat['source_book'] ?? '') === '' && $default_source_book !== '') {
        $feat['source_book'] = $default_source_book;
      }
      if (($feat['prerequisites'] ?? '') === '') {
        $feat['prerequisites'] = 'none';
      }
    }
    unset($feat);

    return $feats;
  }

  /**
   * Returns all eligible ancestry feats for a character based on ancestry and
   * selected heritage, expanding the pool via cross_ancestry_feat_pool.
   *
   * A character is normally eligible for feats from their own ancestry. If
   * their selected heritage defines cross_ancestry_feat_pool (e.g. Half-Elf
   * adds 'Elf' and 'Half-Elf'), feats from those additional ancestries are
   * merged into the result.
   *
   * @param string $ancestry_canonical
   *   Canonical ancestry name (e.g. "Human").
   * @param string $heritage_id
   *   Heritage machine ID (e.g. "half-elf"). Pass empty string for no heritage.
   *
   * @return array[]
   *   Flat array of ancestry feat definitions, each with id, name, level,
   *   traits, prerequisites, and benefit keys.
   */
  public static function getEligibleAncestryFeats(string $ancestry_canonical, string $heritage_id = ''): array {
    $pools = [$ancestry_canonical];

    if ($heritage_id !== '') {
      $heritage = self::getHeritageDefinition($ancestry_canonical, $heritage_id);
      if ($heritage !== NULL && !empty($heritage['cross_ancestry_feat_pool'])) {
        $extra = (array) $heritage['cross_ancestry_feat_pool'];
        foreach ($extra as $pool_ancestry) {
          if (!in_array($pool_ancestry, $pools, TRUE)) {
            $pools[] = $pool_ancestry;
          }
        }
      }
    }

    $feats = [];
    $seen = [];
    foreach ($pools as $pool) {
      foreach (self::getAncestryFeats($pool) as $feat) {
        $id = $feat['id'] ?? '';
        if ($id !== '' && !isset($seen[$id])) {
          $seen[$id] = TRUE;
          $feats[] = $feat;
        }
      }
    }
    return $feats;
  }

  /**
   * Returns the traits a character gains from their selected heritage, in
   * addition to their base ancestry traits.
   *
   * @param string $ancestry_canonical
   *   Canonical ancestry name.
   * @param string $heritage_id
   *   Heritage machine ID.
   *
   * @return string[]
   *   Array of trait strings to add (may be empty).
   */
  public static function getHeritageTraitAdditions(string $ancestry_canonical, string $heritage_id): array {
    $heritage = self::getHeritageDefinition($ancestry_canonical, $heritage_id);
    if ($heritage === NULL) {
      return [];
    }
    return $heritage['traits_add'] ?? [];
  }

  /**
   * Returns the full heritage definition for an ancestry/heritage pair.
   */
  public static function getHeritageDefinition(string $ancestry_canonical, string $heritage_id): ?array {
    if ($ancestry_canonical === '' || $heritage_id === '') {
      return NULL;
    }

    $heritages = self::HERITAGES[$ancestry_canonical] ?? [];
    foreach ($heritages as $heritage) {
      if (($heritage['id'] ?? '') === $heritage_id) {
        return $heritage;
      }
    }

    return NULL;
  }

  /**
   * Maps caster classes to their spellcasting tradition.
   * Used to look up spells from the registry by tradition tag.
   * Non-caster classes are not listed here.
   */
  public const CLASS_TRADITIONS = [
    'wizard'   => 'arcane',
    'cleric'   => 'divine',
    'bard'     => 'occult',
    'druid'    => 'primal',
    'sorcerer' => NULL,   // Sorcerer picks a tradition via bloodline.
    'oracle'   => 'divine',
    'witch'    => NULL,   // Witch picks via patron.
    'magus'    => 'arcane',
    'summoner' => NULL,   // Summoner picks via eidolon type.
  ];

  /**
   * Wizard Arcane Schools — each of the 8 specialist schools plus Universalist.
   *
   * Each school grants:
   *  - An extra spell slot at each level (for school spells only)
   *  - 2 focus spells keyed to the school
   *  - A school spell (listed as the primary arcane school spell)
   *
   * Source: PF2E CRB ch03 (Wizard — Arcane School feature).
   */
  public const ARCANE_SCHOOLS = [
    'abjuration' => [
      'id'          => 'abjuration',
      'name'        => 'School of Abjuration',
      'description' => 'You specialize in protective magic. You excel at dispelling magic and warding against harm.',
      'school_spells' => ['protective-ward', 'energy-absorption'],
      'primary_spell' => 'protective-ward',
      'focus_spells' => ['protective-ward', 'energy-absorption'],
      'school_cantrip' => NULL,
      'benefit' => 'Gain 1 extra spell slot of each rank for school spells. Gain Protective Ward (1-action focus spell: +1 AC aura 10 ft, Sustained). Gain Energy Absorption (reaction: reduce damage from spell by 3 × rank).',
    ],
    'conjuration' => [
      'id'          => 'conjuration',
      'name'        => 'School of Conjuration',
      'description' => 'You specialize in summoning creatures and teleporting across space.',
      'school_spells' => ['augment-summoning', 'dimensional-steps'],
      'primary_spell' => 'augment-summoning',
      'focus_spells' => ['augment-summoning', 'dimensional-steps'],
      'school_cantrip' => NULL,
      'benefit' => 'Gain Augment Summoning (free action focus spell: summoned creature gains a +1 status bonus to attack rolls and saves for 1 minute). Gain Dimensional Steps (action focus spell: teleport up to 20 feet).',
    ],
    'divination' => [
      'id'          => 'divination',
      'name'        => 'School of Divination',
      'description' => 'You specialize in gaining information and perceiving hidden truths.',
      'school_spells' => ['diviner-s-sight', 'dread-aura'],
      'primary_spell' => "diviner-s-sight",
      'focus_spells' => ["diviner-s-sight", 'scholastic-dissertation'],
      'school_cantrip' => NULL,
      'benefit' => "Gain Diviner's Sight (free action focus spell: glimpse a creature's future — learn if next action is Peaceful, Uncertain, or Dangerous vs you). Gain Scholastic Dissertation.",
    ],
    'enchantment' => [
      'id'          => 'enchantment',
      'name'        => 'School of Enchantment',
      'description' => 'You specialize in influencing the minds of others.',
      'school_spells' => ['charming-words', 'dread-aura'],
      'primary_spell' => 'charming-words',
      'focus_spells' => ['charming-words', 'dread-aura'],
      'school_cantrip' => NULL,
      'benefit' => 'Gain Charming Words (action focus spell: target becomes helpful toward you for 1 round on fail). Gain Dread Aura (1-action focus spell: frightened 1 aura, Sustained).',
    ],
    'evocation' => [
      'id'          => 'evocation',
      'name'        => 'School of Evocation',
      'description' => 'You specialize in harnessing raw magical energy and dealing damage.',
      'school_spells' => ['force-bolt', 'thunderburst'],
      'primary_spell' => 'force-bolt',
      'focus_spells' => ['force-bolt', 'thunderburst'],
      'school_cantrip' => NULL,
      'benefit' => 'Gain Force Bolt (action focus spell: 1d4+Int ranged force damage, 1 free action on spell cast). Gain Thunderburst (2-action: 30-ft burst, 2d10 sonic, Fortitude save).',
    ],
    'illusion' => [
      'id'          => 'illusion',
      'name'        => 'School of Illusion',
      'description' => 'You specialize in creating deceptive images and misleading the senses.',
      'school_spells' => ['warped-terrain', 'invisibility-cloak'],
      'primary_spell' => 'warped-terrain',
      'focus_spells' => ['warped-terrain', 'invisibility-cloak'],
      'school_cantrip' => NULL,
      'benefit' => 'Gain Warped Terrain (action focus spell: 5-ft illusory difficult terrain square, 1 minute). Gain Invisibility Cloak (2-action focus spell: become invisible until end of next turn or until you attack).',
    ],
    'necromancy' => [
      'id'          => 'necromancy',
      'name'        => 'School of Necromancy',
      'description' => 'You specialize in life, death, and the undead.',
      'school_spells' => ['call-of-the-grave', 'life-siphon'],
      'primary_spell' => 'call-of-the-grave',
      'focus_spells' => ['call-of-the-grave', 'life-siphon'],
      'school_cantrip' => NULL,
      'benefit' => 'Gain Call of the Grave (2-action focus spell: 30-ft range, sickened 1 on fail Fortitude). Gain Life Siphon (reaction: when you cast a necromancy spell you lose HP from, regain 1d8 HP per spell rank).',
    ],
    'transmutation' => [
      'id'          => 'transmutation',
      'name'        => 'School of Transmutation',
      'description' => 'You specialize in altering and transforming creatures and objects.',
      'school_spells' => ['physical-boost', 'shifting-form'],
      'primary_spell' => 'physical-boost',
      'focus_spells' => ['physical-boost', 'shifting-form'],
      'school_cantrip' => NULL,
      'benefit' => 'Gain Physical Boost (action focus spell: target gains +2 status bonus to one physical ability check of your choice for 1 round). Gain Shifting Form (2-action: transform limbs for swim or climb speed 25 ft, 1 minute).',
    ],
    'universalist' => [
      'id'          => 'universalist',
      'name'        => 'Universalist',
      'description' => 'You refuse to limit yourself to one school, studying all eight equally. You gain Hand of the Apprentice as an arcane school spell and can use a flexible pool to replenish one spell slot per day.',
      'school_spells' => ['hand-of-the-apprentice'],
      'primary_spell' => 'hand-of-the-apprentice',
      'focus_spells' => ['hand-of-the-apprentice'],
      'school_cantrip' => NULL,
      'benefit' => 'Gain Hand of the Apprentice (action focus spell: hurl a held weapon as a ranged Strike using Intelligence, then it returns). Gain Drain Arcane Bond once per day to restore one prepared spell. No extra school spell slots, but no spell slot restrictions.',
      'no_extra_slot'  => TRUE,
    ],
  ];

  /**
   * Canonical sorcerer bloodline metadata.
   *
   * `granted_spells` are keyed by spell rank, with `0` representing the cantrip
   * granted at level 1. Genie uses `granted_spells_by_subtype` to fill the
   * variable ranks determined by the selected genie lineage.
   */
  public const SORCERER_BLOODLINES = [
    'aberrant'    => [
      'tradition' => 'occult',
      'label' => 'Aberrant',
      'description' => 'Something extradimensional warped your lineage, granting occult power.',
      'granted_spells' => [0 => 'daze', 1 => 'spider sting', 2 => 'touch of idiocy', 3 => 'vampiric touch', 4 => 'confusion', 5 => 'black tentacles', 6 => 'feeblemind', 7 => 'warp mind', 8 => 'uncontrollable dance', 9 => 'unfathomable song'],
      'bloodline_spells' => ['initial' => 'tentacular limbs', 'advanced' => 'aberrant whispers', 'greater' => 'unusual anatomy'],
      'blood_magic' => 'Aberrant whispers shield one target\'s mind or your own, granting a +2 status bonus to Will saving throws for 1 round.',
      'blood_magic_damage_type' => 'mental',
    ],
    'angelic'     => [
      'tradition' => 'divine',
      'label' => 'Angelic',
      'description' => 'Celestial blood flows through you, granting divine spellcasting.',
      'granted_spells' => [0 => 'light', 1 => 'heal', 2 => 'spiritual weapon', 3 => 'searing light', 4 => 'divine wrath', 5 => 'flame strike', 6 => 'blade barrier', 7 => 'divine decree', 8 => 'divine aura', 9 => 'foresight'],
      'bloodline_spells' => ['initial' => 'angelic halo', 'advanced' => 'angelic wings', 'greater' => 'celestial brand'],
      'blood_magic' => 'An angelic aura protects you or one target, granting a +1 status bonus to saving throws for 1 round.',
      'blood_magic_damage_type' => 'positive',
    ],
    'demonic'     => [
      'tradition' => 'divine',
      'label' => 'Demonic',
      'description' => 'Fiendish ancestry grants you raw divine power twisted toward destruction.',
      'granted_spells' => [0 => 'acid splash', 1 => 'fear', 2 => 'enlarge', 3 => 'slow', 4 => 'divine wrath', 5 => 'abyssal plague', 6 => 'disintegrate', 7 => 'divine decree', 8 => 'divine aura', 9 => 'implosion'],
      'bloodline_spells' => ['initial' => 'glutton\'s jaw', 'advanced' => 'swamp of sloth', 'greater' => 'abyssal wrath'],
      'blood_magic' => 'The corruption of sin weakens a target\'s defenses or makes you more imposing. Either a target takes a -1 status penalty to AC for 1 round, or you gain a +1 status bonus to Intimidation checks for 1 round.',
      'blood_magic_damage_type' => 'acid',
    ],
    'draconic'    => [
      'tradition' => 'arcane',
      'label' => 'Draconic',
      'description' => 'The blood of dragons flows through your veins, granting arcane mastery.',
      'subtype_required' => TRUE,
      'subtypes' => ['black', 'blue', 'brass', 'bronze', 'copper', 'gold', 'green', 'red', 'silver', 'white', 'acid', 'cold', 'electricity', 'fire', 'poison'],
      'granted_spells' => [0 => 'shield', 1 => 'true strike', 2 => 'resist energy', 3 => 'haste', 4 => 'spell immunity', 5 => 'chromatic wall', 6 => 'dragon form', 7 => 'mask of terror', 8 => 'prismatic wall', 9 => 'overwhelming presence'],
      'bloodline_spells' => ['initial' => 'dragon claws', 'advanced' => 'dragon breath', 'greater' => 'dragon wings'],
      'blood_magic' => 'Draconic scales grow briefly on you or one target, granting a +1 status bonus to AC for 1 round.',
      'blood_magic_damage_type_by_subtype' => [
        'black' => 'acid',
        'blue' => 'electricity',
        'brass' => 'fire',
        'bronze' => 'electricity',
        'copper' => 'acid',
        'gold' => 'fire',
        'green' => 'poison',
        'red' => 'fire',
        'silver' => 'cold',
        'white' => 'cold',
        'acid' => 'acid',
        'cold' => 'cold',
        'electricity' => 'electricity',
        'fire' => 'fire',
        'poison' => 'poison',
      ],
    ],
    'elemental'   => [
      'tradition' => 'primal',
      'label' => 'Elemental',
      'description' => 'Elemental forces surge within you, granting primal spellcasting.',
      'subtype_required' => TRUE,
      'subtypes' => ['air', 'earth', 'fire', 'water', 'bludgeoning'],
      'granted_spells' => [0 => 'produce flame', 1 => 'burning hands', 2 => 'resist energy', 3 => 'fireball', 4 => 'freedom of movement', 5 => 'elemental form', 6 => 'repulsion', 7 => 'energy aegis', 8 => 'prismatic wall', 9 => 'storm of vengeance'],
      'bloodline_spells' => ['initial' => 'elemental toss', 'advanced' => 'elemental motion', 'greater' => 'elemental blast'],
      'blood_magic' => 'Elemental energy surrounds you or a target. Either you gain a +1 status bonus to Intimidation checks for 1 round, or a target takes 1 damage per spell level.',
      'blood_magic_damage_type_by_subtype' => [
        'air' => 'bludgeoning',
        'earth' => 'bludgeoning',
        'fire' => 'fire',
        'water' => 'bludgeoning',
        'bludgeoning' => 'bludgeoning',
      ],
    ],
    'fey'         => [
      'tradition' => 'primal',
      'label' => 'Fey',
      'description' => 'Fey creatures somewhere in your lineage grant primal power.',
      'granted_spells' => [0 => 'ghost sound', 1 => 'charm', 2 => 'hideous laughter', 3 => 'enthrall', 4 => 'suggestion', 5 => 'cloak of colors', 6 => 'mislead', 7 => 'visions of danger', 8 => 'uncontrollable dance', 9 => 'resplendent mansion'],
      'bloodline_spells' => ['initial' => 'faerie dust', 'advanced' => 'fey disappearance', 'greater' => 'fey glamour'],
      'blood_magic' => 'Colorful fey glamours dance around you or one target, causing them to be concealed for 1 round.',
      'blood_magic_damage_type' => 'mental',
    ],
    'hag'         => [
      'tradition' => 'occult',
      'label' => 'Hag',
      'description' => 'A hag ancestor grants you occult spellcasting.',
      'granted_spells' => [0 => 'daze', 1 => 'illusory disguise', 2 => 'touch of idiocy', 3 => 'blindness', 4 => 'outcast\'s curse', 5 => 'mariner\'s curse', 6 => 'baleful polymorph', 7 => 'warp mind', 8 => 'spiritual epidemic', 9 => 'nature\'s enmity'],
      'bloodline_spells' => ['initial' => 'jealous hex', 'advanced' => 'horrific visage', 'greater' => 'you\'re mine'],
      'blood_magic' => 'Spiteful curses punish your foes. The first creature that deals damage to you before the end of your next turn takes 2 mental damage per spell level and must attempt a basic Will save.',
      'blood_magic_damage_type' => 'mental',
    ],
    'imperial'    => [
      'tradition' => 'arcane',
      'label' => 'Imperial',
      'description' => 'Your bloodline carries arcane power from ancient rulers or conquerors.',
      'granted_spells' => [0 => 'detect magic', 1 => 'magic missile', 2 => 'dispel magic', 3 => 'haste', 4 => 'dimension door', 5 => 'prying eye', 6 => 'disintegrate', 7 => 'prismatic spray', 8 => 'maze', 9 => 'prismatic sphere'],
      'bloodline_spells' => ['initial' => 'ancestral memories', 'advanced' => 'extend spell', 'greater' => 'arcane countermeasure'],
      'blood_magic' => 'A surge of ancestral memories grants you or one target a +1 status bonus to skill checks for 1 round.',
      'blood_magic_damage_type' => 'force',
    ],
    'undead'      => [
      'tradition' => 'divine',
      'label' => 'Undead',
      'description' => 'Undead taint in your lineage grants you divine necromantic power.',
      'granted_spells' => [0 => 'chill touch', 1 => 'harm', 2 => 'false life', 3 => 'bind undead', 4 => 'talking corpse', 5 => 'cloudkill', 6 => 'vampiric exsanguination', 7 => 'finger of death', 8 => 'horrid wilting', 9 => 'wail of the banshee'],
      'bloodline_spells' => ['initial' => 'undeath\'s blessing', 'advanced' => 'drain life', 'greater' => 'grasping grave'],
      'blood_magic' => 'Necromantic energy flows through you or one target. Either you gain temporary Hit Points equal to the spell\'s level for 1 round, or a target takes 1 negative damage per spell level.',
      'blood_magic_damage_type' => 'negative',
    ],
    'genie'       => [
      'tradition' => 'arcane',
      'label' => 'Genie',
      'description' => 'Elemental genie power flows in your blood. Choose a subtype at 1st level: Janni, Djinni, Efreeti, Marid, or Shaitan — each determines certain granted spells.',
      'subtype_required' => TRUE,
      'subtypes' => ['janni', 'djinni', 'efreeti', 'marid', 'shaitan'],
      'granted_spells' => [0 => 'detect magic', 1 => 'illusory disguise', 3 => 'enthrall', 4 => 'creation', 6 => 'true seeing', 7 => 'energy aegis', 9 => 'resplendent mansion'],
      'granted_spells_by_subtype' => [
        'janni' => [2 => 'create food', 5 => 'banishment', 8 => 'scintillating pattern'],
        'djinni' => [2 => 'invisibility', 5 => 'illusory scene', 8 => 'punishing winds'],
        'efreeti' => [2 => 'enlarge', 5 => 'elemental form (fire only)', 8 => 'maze'],
        'marid' => [2 => 'water walk', 5 => 'control water', 8 => 'horrid wilting'],
        'shaitan' => [2 => 'glitterdust', 5 => 'wall of stone', 8 => 'earthquake'],
      ],
      'bloodline_spells' => ['initial' => 'genie\'s veil', 'advanced' => 'heart\'s desire', 'greater' => 'wish-twisted form'],
      'blood_magic' => 'Your spellcasting warps reality and distracts your foes. Either you gain a +1 status bonus to Deception checks for 1 round, or a target takes a -1 status penalty to Perception for 1 round.',
      'blood_magic_damage_type' => 'mental',
    ],
    'nymph'       => [
      'tradition' => 'primal',
      'label' => 'Nymph',
      'description' => 'A nymph ancestor grants you primal connection to natural beauty and elemental forces.',
      'granted_spells' => [0 => 'tanglefoot', 1 => 'charm', 2 => 'calm emotions', 3 => 'animal vision', 4 => 'vital beacon', 5 => 'crushing despair', 6 => 'repulsion', 7 => 'unfettered pack', 8 => 'moment of renewal', 9 => 'overwhelming presence'],
      'bloodline_spells' => ['initial' => 'nymph\'s token', 'advanced' => 'blinding beauty', 'greater' => 'establish ward'],
      'blood_magic' => 'Nymph grace accentuates your movements and distracts your foes, either granting you a +1 status bonus to Diplomacy checks for 1 round or imposing a -1 status penalty on one target\'s Will saves for 1 round.',
      'blood_magic_damage_type' => 'mental',
    ],
  ];

  /**
   * Witch patron → tradition mapping.
   */
  public const WITCH_PATRONS = [
    'curse'   => ['tradition' => 'occult',  'label' => 'Curse',   'patron_skill' => 'Occultism',  'hex_cantrip' => 'evil-eye',          'granted_spell' => 'phantom-pain',      'description' => 'Your patron embodies curses and misfortune, granting occult power.'],
    'fate'    => ['tradition' => 'occult',  'label' => 'Fate',    'patron_skill' => 'Occultism',  'hex_cantrip' => 'nudge-fate',        'granted_spell' => 'augury',            'description' => 'Your patron sees and manipulates the threads of fate.'],
    'fervor'  => ['tradition' => 'divine',  'label' => 'Fervor',  'patron_skill' => 'Religion',   'hex_cantrip' => 'stoke-the-heart',   'granted_spell' => 'zealous-conviction', 'description' => 'Your patron is a divine being of zealous conviction.'],
    'night'   => ['tradition' => 'occult',  'label' => 'Night',   'patron_skill' => 'Stealth',    'hex_cantrip' => 'shroud-of-night',   'granted_spell' => 'sleep',             'description' => 'Darkness and shadow are your patron\'s domain.'],
    'rune'    => ['tradition' => 'arcane',  'label' => 'Rune',    'patron_skill' => 'Arcana',     'hex_cantrip' => 'discern-secrets',   'granted_spell' => 'magic-missile',     'description' => 'Your patron commands the power of arcane runes.'],
    'wild'    => ['tradition' => 'primal',  'label' => 'Wild',    'patron_skill' => 'Nature',     'hex_cantrip' => 'wilding-word',      'granted_spell' => 'natures-enmity',    'description' => 'Nature and the wild are your patron\'s domain.'],
    'winter'  => ['tradition' => 'primal',  'label' => 'Winter',  'patron_skill' => 'Nature',     'hex_cantrip' => 'clinging-ice',      'granted_spell' => 'gust-of-wind',      'description' => 'The cold power of winter flows through your patron.'],
  ];

  public const ANCESTRY_FEATS = [
    'Human' => [
      ['id' => 'adapted-cantrip', 'name' => 'Adapted Cantrip', 'level' => 1, 'traits' => ['Human'], 'prerequisites' => 'Spellcasting class feature',
        'benefit' => 'Choose one cantrip from the arcane, divine, occult, or primal spell list. You can cast this spelled as an innate spell at will.'],
      ['id' => 'cooperative-nature', 'name' => 'Cooperative Nature', 'level' => 1, 'traits' => ['Human'], 'prerequisites' => '',
        'benefit' => 'Aid grants a +5 circumstance bonus to skill checks instead of +2, and a +2 circumstance bonus to attack rolls or AC instead of +1.'],
      ['id' => 'general-training', 'name' => 'General Training', 'level' => 1, 'traits' => ['Human'], 'prerequisites' => '',
        'benefit' => 'You gain one 1st-level general feat.'],
      ['id' => 'haughty-obstinacy', 'name' => 'Haughty Obstinacy', 'level' => 1, 'traits' => ['Human'], 'prerequisites' => '',
        'benefit' => '+1 circumstance bonus to Will saves against mental effects. On a success, the effect source is temporarily immune to further attempts for 10 minutes.'],
      ['id' => 'natural-ambition', 'name' => 'Natural Ambition', 'level' => 1, 'traits' => ['Human'], 'prerequisites' => '',
        'benefit' => 'You gain a 1st-level class feat for your class.'],
      ['id' => 'natural-skill', 'name' => 'Natural Skill', 'level' => 1, 'traits' => ['Human'], 'prerequisites' => '',
        'benefit' => 'You gain training in two skills of your choice.'],
      ['id' => 'unconventional-weaponry', 'name' => 'Unconventional Weaponry', 'level' => 1, 'traits' => ['Human'], 'prerequisites' => '',
        'benefit' => 'Choose one uncommon weapon. You gain access to that weapon and become trained in that weapon.'],
    ],
    'Dwarf' => [
      ['id' => 'dwarven-lore', 'name' => 'Dwarven Lore', 'level' => 1, 'traits' => ['Dwarf'], 'prerequisites' => '',
        'benefit' => 'Trained in Crafting and Religion. Gain Crafting Lore and Dwarven Lore.',
        'special' => [
          'skill_grants' => ['crafting' => 'trained', 'religion' => 'trained'],
          'lore_subcategories' => ['Crafting Lore', 'Dwarven Lore'],
        ],
      ],
      ['id' => 'dwarven-weapon-familiarity', 'name' => 'Dwarven Weapon Familiarity', 'level' => 1, 'traits' => ['Dwarf'], 'prerequisites' => '',
        'benefit' => 'You are trained with the battle axe, pick, and warhammer, and all dwarf weapons. For proficiency, treat martial dwarf weapons as simple, and advanced dwarf weapons as martial.',
        'special' => [
          'weapon_proficiencies' => ['battleaxe' => 'trained', 'pick' => 'trained', 'warhammer' => 'trained'],
          'dwarf_weapon_proficiency_shift' => ['martial' => 'simple', 'advanced' => 'martial'],
          'dwarf_weapon_feats_unlocked' => TRUE,
        ],
      ],
      ['id' => 'rock-runner', 'name' => 'Rock Runner', 'level' => 1, 'traits' => ['Dwarf'], 'prerequisites' => '',
        'benefit' => 'You can ignore difficult terrain caused by rubble and uneven ground made of stone and earth. You are not flat-footed when Balancing on uneven or slippery stone. Acrobatics DC to Balance on narrow surfaces and uneven ground made of stone or earth is reduced by 2.',
        'special' => [
          'difficult_terrain_immunity' => ['stone_rubble', 'earth_uneven'],
          'flat_footed_stone_immunity' => TRUE,
          'stone_surface_acrobatics_dc_reduction' => 2,
        ],
      ],
      ['id' => 'stonecunning', 'name' => 'Stonecunning', 'level' => 1, 'traits' => ['Dwarf'], 'prerequisites' => '',
        'benefit' => '+2 circumstance bonus on Perception checks to notice unusual stonework. When not Seeking, you get a check to find unusual stonework when you pass within 10 feet of it.',
        'special' => [
          'perception_bonus_stonework' => ['type' => 'circumstance', 'value' => 2],
          'auto_check_trigger' => 'within_10ft_stonework',
        ],
      ],
      ['id' => 'unburdened-iron', 'name' => 'Unburdened Iron', 'level' => 1, 'traits' => ['Dwarf'], 'prerequisites' => '',
        'benefit' => 'Ignore the reduction to Speed from wearing armor and reduce the encumbered speed penalty from 5 feet to only 0 feet.',
        'special' => [
          'armor_speed_penalty_reduction' => 5,
          'armor_speed_penalty_minimum' => 0,
        ],
      ],
      ['id' => 'vengeful-hatred', 'name' => 'Vengeful Hatred', 'level' => 1, 'traits' => ['Dwarf'], 'prerequisites' => '',
        'benefit' => 'Choose drow, duergar, giant, or orc when you take this feat. +1 circumstance damage per weapon die against creatures with that trait.',
        'special' => [
          'target_type_selection' => TRUE,
          'target_type_options' => ['drow', 'duergar', 'giant', 'orc'],
          'damage_bonus' => ['type' => 'circumstance', 'value' => 1, 'per' => 'weapon_die', 'condition' => 'against selected target type'],
        ],
      ],
    ],
    'Elf' => [
      ['id' => 'ancestral-longevity', 'name' => 'Ancestral Longevity', 'level' => 1, 'traits' => ['Elf'], 'prerequisites' => '',
        'benefit' => 'You become trained in one skill of your choice. Once per day after rest, you can switch which skill you are trained in.'],
      ['id' => 'elven-lore', 'name' => 'Elven Lore', 'level' => 1, 'traits' => ['Elf'], 'prerequisites' => '',
        'benefit' => 'Trained in Arcana and Nature. Gain Elven Lore skill.'],
      ['id' => 'elven-weapon-familiarity', 'name' => 'Elven Weapon Familiarity', 'level' => 1, 'traits' => ['Elf'], 'prerequisites' => '',
        'benefit' => 'You are trained with longbows, composite longbows, longswords, rapiers, shortbows, and composite shortbows. For proficiency, treat martial elf weapons as simple, and advanced elf weapons as martial.'],
      ['id' => 'forlorn', 'name' => 'Forlorn', 'level' => 1, 'traits' => ['Elf'], 'prerequisites' => '',
        'benefit' => '+1 circumstance bonus on saving throws against emotion effects. If you roll a success on a save against an emotion effect, you get a critical success instead.'],
      ['id' => 'nimble-elf', 'name' => 'Nimble Elf', 'level' => 1, 'traits' => ['Elf'], 'prerequisites' => '',
        'benefit' => 'Your Speed increases to 35 feet.'],
      ['id' => 'otherworldly-magic', 'name' => 'Otherworldly Magic', 'level' => 1, 'traits' => ['Elf'], 'prerequisites' => '',
        'benefit' => 'Choose one cantrip from the primal spell list. You can cast it as a primal innate spell at will.'],
      ['id' => 'unwavering-mien', 'name' => 'Unwavering Mien', 'level' => 1, 'traits' => ['Elf'], 'prerequisites' => '',
        'benefit' => 'When you roll a success on a saving throw against a mental effect, you critically succeed instead.'],
    ],
    'Gnome' => [
      ['id' => 'animal-accomplice', 'name' => 'Animal Accomplice', 'level' => 1, 'traits' => ['Gnome'], 'prerequisites' => '',
        'benefit' => 'You gain a familiar. If you retrain this feat, you lose the familiar.'],
      ['id' => 'burrow-elocutionist', 'name' => 'Burrow Elocutionist', 'level' => 1, 'traits' => ['Gnome'], 'prerequisites' => '',
        'benefit' => 'You can speak with burrowing animals (badgers, moles, rabbits, etc.). This doesn\'t make them friendly.'],
      ['id' => 'fey-fellowship', 'name' => 'Fey Fellowship', 'level' => 1, 'traits' => ['Gnome'], 'prerequisites' => '',
        'benefit' => '+2 circumstance bonus to Perception checks against fey creatures; +2 circumstance bonus to all saving throws against fey creatures. Bonuses apply only when the opposing entity has the fey creature-type tag. Multiple circumstance bonuses vs. fey do not stack (only highest applies). In a social encounter involving a fey creature, you may attempt a Diplomacy check to Make an Impression as a 1-action activity (immediate, no 1-minute conversation required), but the check takes a –5 penalty. If the immediate check fails, you may still attempt the normal 1-minute conversation retry with no further penalty from this feat. If you also have the Glad-Hand skill feat and the target is a fey creature, the –5 penalty on the immediate Diplomacy check is waived.',
        'conditions' => [
          'fey_target_required' => TRUE,
          'perception_bonus'    => ['type' => 'circumstance', 'value' => 2, 'against' => 'fey creatures'],
          'save_bonus'          => ['type' => 'circumstance', 'value' => 2, 'against' => 'fey creatures'],
          'immediate_diplomacy' => [
            'action_cost'      => 1,
            'check'            => 'Diplomacy (Make an Impression)',
            'penalty'          => -5,
            'retry_allowed'    => TRUE,
            'retry_penalty'    => 0,
            'retry_duration'   => '1 minute (normal Make an Impression)',
          ],
          'glad_hand_interaction' => [
            'feat_required'    => 'Glad-Hand',
            'target_must_be_fey' => TRUE,
            'effect'           => 'Waives the –5 penalty on the immediate Diplomacy check.',
          ],
        ],
      ],
      ['id' => 'first-world-magic', 'name' => 'First World Magic', 'level' => 1, 'traits' => ['Gnome'], 'prerequisites' => '',
        'benefit' => 'Choose one primal cantrip. You can cast it as a primal innate spell at will.'],
      ['id' => 'gnome-obsession', 'name' => 'Gnome Obsession', 'level' => 1, 'traits' => ['Gnome'], 'prerequisites' => '',
        'benefit' => 'Pick a Lore skill subcategory. You become trained in that Lore skill (or an expert if already trained). During downtime, if you perform a task connected to your obsession, you gain a +1 circumstance bonus to any related skill checks.'],
      ['id' => 'gnome-weapon-familiarity', 'name' => 'Gnome Weapon Familiarity', 'level' => 1, 'traits' => ['Gnome'], 'prerequisites' => '',
        'benefit' => 'Trained with glaive and kukri. For proficiency, treat martial gnome weapons as simple, advanced gnome weapons as martial.'],
      ['id' => 'illusion-sense', 'name' => 'Illusion Sense', 'level' => 1, 'traits' => ['Gnome'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to Will saves against illusions and to Perception checks to disbelieve illusions. When you move into an area with an illusion you can see, you automatically attempt a Perception check to disbelieve it (no action required).'],
      ['id' => 'natural-performer', 'name' => 'Natural Performer', 'level' => 1, 'traits' => ['Gnome'], 'prerequisites' => '',
        'benefit' => 'You become trained in Performance. Choose one specialization at character creation: singing, dancing, or acting. When you use Perform with your chosen specialization, you gain a +1 circumstance bonus to the check.'],
      ['id' => 'vibrant-display', 'name' => 'Vibrant Display', 'level' => 1, 'traits' => ['Gnome', 'Visual'], 'prerequisites' => '',
        'benefit' => 'You spend 2 actions to display a dazzling burst of vivid coloration. All creatures within 10 feet that can see you must attempt a Will save (DC = 10 + your Charisma modifier + your level). Failure: the creature becomes fascinated by you until the end of your next turn. Success: no effect. Creatures are then temporarily immune to this effect for 1 minute.'],
      ['id' => 'first-world-adept', 'name' => 'First World Adept', 'level' => 9, 'traits' => ['Gnome'], 'prerequisites' => 'At least one primal innate spell',
        'benefit' => 'You gain faerie fire and invisibility as 2nd-level primal innate spells. You can cast each of these primal innate spells once per day.',
        'prerequisite_primal_innate_spell' => TRUE],
      ['id' => 'vivacious-conduit', 'name' => 'Vivacious Conduit', 'level' => 9, 'traits' => ['Gnome'], 'prerequisites' => '',
        'benefit' => 'If you rest for 10 minutes, you regain Hit Points equal to your Constitution modifier × half your level. This is cumulative with any healing you receive from Treat Wounds.'],
      ['id' => 'gnome-weapon-specialist', 'name' => 'Gnome Weapon Specialist', 'level' => 5, 'traits' => ['Gnome'], 'prerequisites' => 'Gnome Weapon Familiarity',
        'benefit' => 'Whenever you critically hit with a glaive, kukri, or any weapon with the gnome trait, you apply the weapon\'s critical specialization effect.',
        'prerequisite_gnome_weapon_familiarity' => TRUE],
      ['id' => 'gnome-weapon-expertise', 'name' => 'Gnome Weapon Expertise', 'level' => 13, 'traits' => ['Gnome'], 'prerequisites' => 'Gnome Weapon Familiarity',
        'benefit' => 'Whenever you gain a class feature that grants expert or greater proficiency in a given weapon or weapons, you also gain that proficiency in all gnome weapons in which you are trained.',
        'prerequisite_gnome_weapon_familiarity' => TRUE],
    ],
    'Goblin' => [
      ['id' => 'burn-it', 'name' => 'Burn It!', 'level' => 1, 'traits' => ['Goblin'], 'prerequisites' => '',
        'benefit' => 'Fire damage you deal with non-magical weapons and alchemical items gains a +1 status bonus. Resistance to your fire damage is reduced by an amount equal to half your level (minimum 1).'],
      ['id' => 'city-scavenger', 'name' => 'City Scavenger', 'level' => 1, 'traits' => ['Goblin'], 'prerequisites' => '',
        'benefit' => 'You know the urban environment intimately. You can Subsist using Society or Survival in a settlement. You can use Society in place of Survival to Track and Seek in urban environments.'],
      ['id' => 'goblin-lore', 'name' => 'Goblin Lore', 'level' => 1, 'traits' => ['Goblin'], 'prerequisites' => '',
        'benefit' => 'Trained in Nature and Stealth. Gain Goblin Lore skill.'],
      ['id' => 'goblin-scuttle', 'name' => 'Goblin Scuttle', 'level' => 1, 'traits' => ['Goblin'], 'prerequisites' => '',
        'benefit' => 'When an ally ends a move action adjacent to you, you can Step as a reaction.'],
      ['id' => 'goblin-song', 'name' => 'Goblin Song', 'level' => 1, 'traits' => ['Goblin'], 'prerequisites' => '',
        'benefit' => 'You sing annoying songs. Attempt a Performance check against the Will DC of a single enemy within 30 feet. Success imposes frightened 1, critical success frightened 2. Target is then temporarily immune for 1 hour.'],
      ['id' => 'goblin-weapon-familiarity', 'name' => 'Goblin Weapon Familiarity', 'level' => 1, 'traits' => ['Goblin'], 'prerequisites' => '',
        'benefit' => 'Trained with dogslicers and horsechoppers. For proficiency, treat martial goblin weapons as simple, advanced goblin weapons as martial.'],
      ['id' => 'goblin-weapon-frenzy', 'name' => 'Goblin Weapon Frenzy', 'level' => 5, 'traits' => ['Goblin'], 'prerequisites' => 'Goblin Weapon Familiarity',
        'benefit' => 'Whenever you score a critical hit using a goblin weapon, you apply the weapon\'s critical specialization effect.',
        'prerequisite_goblin_weapon_familiarity' => TRUE],
      ['id' => 'junk-tinker', 'name' => 'Junk Tinker', 'level' => 1, 'traits' => ['Goblin'], 'prerequisites' => '',
        'benefit' => 'Trained in Crafting. You can Craft nonmagical items from junk. Crafting DCs for such items are 5 easier, but items are shoddy (break on failed attack/check).'],
      ['id' => 'very-sneaky', 'name' => 'Very Sneaky', 'level' => 1, 'traits' => ['Goblin'], 'prerequisites' => '',
        'benefit' => 'You can move 5 feet farther when you take the Sneak action, up to your Speed. You don\'t become Observed at the end of a Sneak action if you lack cover or concealment, as long as you have cover, greater cover, or concealment at the end of your turn.'],
    ],
    'Halfling' => [
      ['id' => 'distracting-shadows', 'name' => 'Distracting Shadows', 'level' => 1, 'traits' => ['Halfling'], 'prerequisites' => '',
        'benefit' => 'You have a knack for avoiding notice. You can use creatures one or more sizes larger than you as cover for Hide and Sneak checks.'],
      ['id' => 'halfling-lore', 'name' => 'Halfling Lore', 'level' => 1, 'traits' => ['Halfling'], 'prerequisites' => '',
        'benefit' => 'Trained in Acrobatics and Stealth. Gain Halfling Lore skill.'],
      ['id' => 'halfling-weapon-familiarity', 'name' => 'Halfling Weapon Familiarity', 'level' => 1, 'traits' => ['Halfling'], 'prerequisites' => '',
        'benefit' => 'Trained with sling and halfling sling staff. For proficiency, treat martial halfling weapons as simple, advanced halfling weapons as martial.'],
      ['id' => 'sure-feet', 'name' => 'Sure Feet', 'level' => 1, 'traits' => ['Halfling'], 'prerequisites' => '',
        'benefit' => 'You can attempt Acrobatics checks to Balance on narrow surfaces and uneven ground without rolling. On a critical failure, you succeed instead.'],
      ['id' => 'titan-slinger', 'name' => 'Titan Slinger', 'level' => 1, 'traits' => ['Halfling'], 'prerequisites' => '',
        'benefit' => 'Your thrown weapons and sling range increment increased by 10 feet. Increases to 20 feet at 13th level.'],
      ['id' => 'unfettered-halfling', 'name' => 'Unfettered Halfling', 'level' => 1, 'traits' => ['Halfling'], 'prerequisites' => '',
        'benefit' => 'Success on a check to Escape is automatically a critical success. +2 circumstance bonus to checks to Escape.'],
      ['id' => 'halfling-resolve', 'name' => 'Halfling Resolve', 'level' => 9, 'traits' => ['Halfling'], 'prerequisites' => '',
        'benefit' => 'When you succeed on a saving throw against an emotion effect, treat it as a critical success. If you also have the Gutsy Halfling heritage, critical failures on emotion saving throws become failures instead.',
        'special' => ['save_success_upgrade' => ['effect_type' => 'emotion', 'success_to_crit' => TRUE], 'gutsy_resolve_interaction' => TRUE]],
      ['id' => 'ceaseless-shadows', 'name' => 'Ceaseless Shadows', 'level' => 13, 'traits' => ['Halfling'], 'prerequisites' => 'Distracting Shadows',
        'benefit' => 'You no longer need cover or concealment to Hide or Sneak. When creatures would grant you lesser cover, you gain full cover instead and can Take Cover against those creatures. When creatures would grant you full cover, you gain greater cover instead.',
        'special' => ['hide_sneak_no_cover_required' => TRUE, 'creature_cover_upgrade' => ['lesser_to_full' => TRUE, 'full_to_greater' => TRUE]]],
      ['id' => 'halfling-weapon-expertise', 'name' => 'Halfling Weapon Expertise', 'level' => 13, 'traits' => ['Halfling'], 'prerequisites' => 'Halfling Weapon Familiarity',
        'benefit' => 'Whenever you gain a class feature that grants you expert or greater proficiency in a given weapon or weapons, you also gain that proficiency in the sling, halfling sling staff, shortsword, and all halfling weapons in which you are trained.',
        'special' => ['proficiency_cascade' => ['weapon_groups' => 'halfling_weapons', 'min_proficiency' => 'expert', 'apply_to_trained_only' => TRUE]]],
    ],
    'Catfolk' => [
      ['id' => 'catfolk-lore', 'name' => 'Catfolk Lore', 'level' => 1, 'traits' => ['Catfolk'], 'prerequisites' => '',
        'benefit' => 'You become trained in Acrobatics and Stealth, and gain Catfolk Lore.'],
      ['id' => 'catfolk-weapon-familiarity', 'name' => 'Catfolk Weapon Familiarity', 'level' => 1, 'traits' => ['Catfolk'], 'prerequisites' => '',
        'benefit' => 'You are trained with traditional catfolk weapons and treat martial catfolk weapons as simple for proficiency.'],
      ['id' => 'graceful-step', 'name' => 'Graceful Step', 'level' => 1, 'traits' => ['Catfolk'], 'prerequisites' => '',
        'benefit' => 'You gain a +2 circumstance bonus to Acrobatics checks to Balance and Tumble Through.'],
      ['id' => 'feline-eyes', 'name' => 'Feline Eyes', 'level' => 1, 'traits' => ['Catfolk'], 'prerequisites' => '',
        'benefit' => 'Your low-light vision sharpens; checks relying on sight in dim conditions gain a +1 circumstance bonus.'],
      ['id' => 'well-groomed', 'name' => 'Well-Groomed', 'level' => 1, 'traits' => ['Catfolk'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to Diplomacy checks to Make an Impression in social settings where appearance matters.'],
      ['id' => 'cat-nap', 'name' => 'Cat Nap', 'level' => 1, 'traits' => ['Catfolk'], 'prerequisites' => '',
        'benefit' => 'You require less downtime for light rest and can recover from short rests more efficiently.'],
    ],
    'Half-Elf' => [
      ['id' => 'elf-atavism', 'name' => 'Elf Atavism', 'level' => 1, 'traits' => ['Half-Elf'], 'prerequisites' => '',
        'benefit' => 'You gain one elf ancestry feat for which you meet the prerequisites.'],
      ['id' => 'forlorn-half-elf', 'name' => 'Forlorn Half-Elf', 'level' => 1, 'traits' => ['Half-Elf'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to saves against emotion effects and can treat one success each day as a critical success.'],
      ['id' => 'multitalented', 'name' => 'Multitalented', 'level' => 1, 'traits' => ['Half-Elf'], 'prerequisites' => '',
        'benefit' => 'You gain training in one skill and one additional language of your choice.'],
      ['id' => 'mixed-heritage-adaptability', 'name' => 'Mixed Heritage Adaptability', 'level' => 1, 'traits' => ['Half-Elf'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to one trained skill of your choice; you can change it after daily preparations.'],
      ['id' => 'elven-instincts', 'name' => 'Elven Instincts', 'level' => 1, 'traits' => ['Half-Elf'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to initiative rolls and Perception checks to Seek.'],
      ['id' => 'cross-cultural-upbringing', 'name' => 'Cross-Cultural Upbringing', 'level' => 1, 'traits' => ['Half-Elf'], 'prerequisites' => '',
        'benefit' => 'You gain Society training and can use Society to Recall Knowledge about either human or elven communities.'],
    ],
    'Half-Orc' => [
      ['id' => 'orc-atavism', 'name' => 'Orc Atavism', 'level' => 1, 'traits' => ['Half-Orc'], 'prerequisites' => '',
        'benefit' => 'You gain one orc ancestry feat for which you meet the prerequisites.'],
      ['id' => 'feral-endurance', 'name' => 'Feral Endurance', 'level' => 1, 'traits' => ['Half-Orc'], 'prerequisites' => '',
        'benefit' => 'Once per day when reduced to 0 HP, you remain at 1 HP and become wounded 1.'],
      ['id' => 'intimidating-glare-half-orc', 'name' => 'Intimidating Glare', 'level' => 1, 'traits' => ['Half-Orc'], 'prerequisites' => '',
        'benefit' => 'You can Demoralize a target without sharing a language.'],
      ['id' => 'orc-weapon-familiarity-half-orc', 'name' => 'Orc Weapon Familiarity', 'level' => 1, 'traits' => ['Half-Orc'], 'prerequisites' => '',
        'benefit' => 'You are trained in iconic orc weapons and treat martial orc weapons as simple for proficiency.'],
      ['id' => 'scar-thickened', 'name' => 'Scar-Thickened', 'level' => 1, 'traits' => ['Half-Orc'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to Fortitude saves against persistent bleed and poison effects.'],
      ['id' => 'unyielding-will', 'name' => 'Unyielding Will', 'level' => 1, 'traits' => ['Half-Orc'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to Will saves against fear effects.'],
    ],
    'Kobold' => [
      ['id' => 'kobold-lore', 'name' => 'Kobold Lore', 'level' => 1, 'traits' => ['Kobold'], 'prerequisites' => '',
        'benefit' => 'You become trained in Crafting and Stealth and gain Kobold Lore.'],
      ['id' => 'snare-setter', 'name' => 'Snare Setter', 'level' => 1, 'traits' => ['Kobold'], 'prerequisites' => '',
        'benefit' => 'You can craft and deploy simple snares more quickly, reducing setup time.'],
      ['id' => 'draconic-ties', 'name' => 'Draconic Ties', 'level' => 1, 'traits' => ['Kobold'], 'prerequisites' => '',
        'benefit' => 'Choose a draconic damage type; gain minor resistance to that type.'],
      ['id' => 'tunnel-runner', 'name' => 'Tunnel Runner', 'level' => 1, 'traits' => ['Kobold'], 'prerequisites' => '',
        'benefit' => 'You ignore movement penalties from cramped underground passages and gain +2 to Acrobatics checks to Squeeze.'],
      ['id' => 'draconic-scout', 'name' => 'Draconic Scout', 'level' => 1, 'traits' => ['Kobold'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to initiative and Survival checks when underground.'],
      ['id' => 'kobold-weapon-familiarity', 'name' => 'Kobold Weapon Familiarity', 'level' => 1, 'traits' => ['Kobold'], 'prerequisites' => '',
        'benefit' => 'You are trained with traditional kobold weapons and treat martial kobold weapons as simple for proficiency.'],
    ],
    'Leshy' => [
      ['id' => 'leshy-lore', 'name' => 'Leshy Lore', 'level' => 1, 'traits' => ['Leshy'], 'prerequisites' => '',
        'benefit' => 'You become trained in Nature and Diplomacy and gain Leshy Lore.'],
      ['id' => 'seedpod', 'name' => 'Seedpod', 'level' => 1, 'traits' => ['Leshy'], 'prerequisites' => '',
        'benefit' => 'You can produce and throw small seed pods as a minor ranged natural attack.'],
      ['id' => 'photosynthetic-recovery', 'name' => 'Photosynthetic Recovery', 'level' => 1, 'traits' => ['Leshy'], 'prerequisites' => '',
        'benefit' => 'When resting in natural sunlight, you recover additional Hit Points.'],
      ['id' => 'rooted-resilience', 'name' => 'Rooted Resilience', 'level' => 1, 'traits' => ['Leshy'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus against forced movement and effects that would knock you prone.'],
      ['id' => 'verdant-voice', 'name' => 'Verdant Voice', 'level' => 1, 'traits' => ['Leshy'], 'prerequisites' => '',
        'benefit' => 'You can communicate simple intent with common plants and gain +1 to Nature checks to influence plant creatures.'],
      ['id' => 'forest-step', 'name' => 'Forest Step', 'level' => 1, 'traits' => ['Leshy'], 'prerequisites' => '',
        'benefit' => 'You ignore difficult terrain caused by natural undergrowth.'],
    ],
    'Ratfolk' => [
      ['id' => 'ratfolk-lore', 'name' => 'Ratfolk Lore', 'level' => 1, 'traits' => ['Ratfolk'], 'prerequisites' => '',
        'benefit' => 'You become trained in Society and Thievery and gain Ratfolk Lore.'],
      ['id' => 'cheek-pouches', 'name' => 'Cheek Pouches', 'level' => 1, 'traits' => ['Ratfolk'], 'prerequisites' => '',
        'benefit' => 'You can stow and retrieve a small held item more efficiently each round.'],
      ['id' => 'tunnel-vision', 'name' => 'Tunnel Vision', 'level' => 1, 'traits' => ['Ratfolk'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to Perception checks to detect movement in narrow corridors and tunnels.'],
      ['id' => 'scrounger', 'name' => 'Scrounger', 'level' => 1, 'traits' => ['Ratfolk'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to Crafting checks to Repair and to checks to Subsist in settlements.'],
      ['id' => 'communal-instinct', 'name' => 'Communal Instinct', 'level' => 1, 'traits' => ['Ratfolk'], 'prerequisites' => '',
        'benefit' => 'When adjacent to an ally, you gain a +1 circumstance bonus to saves against fear.'],
      ['id' => 'ratfolk-weapon-familiarity', 'name' => 'Ratfolk Weapon Familiarity', 'level' => 1, 'traits' => ['Ratfolk'], 'prerequisites' => '',
        'benefit' => 'You are trained with traditional ratfolk weapons and treat martial ratfolk weapons as simple for proficiency.'],
    ],
    'Tengu' => [
      ['id' => 'tengu-lore', 'name' => 'Tengu Lore', 'level' => 1, 'traits' => ['Tengu'], 'prerequisites' => '',
        'benefit' => 'You become trained in Acrobatics and Deception and gain Tengu Lore.'],
      ['id' => 'one-toed-hop', 'name' => 'One-Toed Hop', 'level' => 1, 'traits' => ['Tengu'], 'prerequisites' => '',
        'benefit' => 'Your mobility training grants a +2 circumstance bonus to checks to Balance and Leap.'],
      ['id' => 'squawk', 'name' => 'Squawk', 'level' => 1, 'traits' => ['Tengu'], 'prerequisites' => '',
        'benefit' => 'You can emit a harsh cry to Demoralize; targets are temporarily immune for 1 hour after you use this effect.'],
      ['id' => 'sky-bridge-runner', 'name' => 'Sky-Bridge Runner', 'level' => 1, 'traits' => ['Tengu'], 'prerequisites' => '',
        'benefit' => 'You gain a +1 circumstance bonus to Acrobatics checks while traversing narrow or elevated surfaces.'],
      ['id' => 'beak-adept', 'name' => 'Beak Adept', 'level' => 1, 'traits' => ['Tengu'], 'prerequisites' => '',
        'benefit' => 'Your beak Strike gains improved handling and a +1 circumstance bonus to Disarm attempts.'],
      ['id' => 'tengu-weapon-familiarity', 'name' => 'Tengu Weapon Familiarity', 'level' => 1, 'traits' => ['Tengu'], 'prerequisites' => '',
        'benefit' => 'You are trained with traditional tengu weapons and treat martial tengu weapons as simple for proficiency.'],
    ],
    'Orc' => [
      ['id' => 'hold-scarred', 'name' => 'Hold-Scarred Orc', 'level' => 1, 'traits' => ['Orc'], 'prerequisites' => '',
        'benefit' => 'Trained in Stealth. Gain the Terrain Stalker feat for underground terrain. If you retrain out of this feat, you lose Terrain Stalker.'],
      ['id' => 'orc-ferocity', 'name' => 'Orc Ferocity', 'level' => 1, 'traits' => ['Orc'], 'prerequisites' => '',
        'benefit' => 'Once per day when reduced to 0 HP, you remain at 1 HP and become wounded 1 (or increase your wounded by 1).'],
      ['id' => 'orc-sight', 'name' => 'Orc Sight', 'level' => 1, 'traits' => ['Orc'], 'prerequisites' => 'Low-light vision',
        'benefit' => 'Your low-light vision is replaced with darkvision.'],
      ['id' => 'orc-superstition', 'name' => 'Orc Superstition', 'level' => 1, 'traits' => ['Orc'], 'prerequisites' => '',
        'benefit' => '+1 circumstance bonus to saving throws against magic. If you succeed at a save against a magical effect, treat it as a critical success instead (once per day).'],
      ['id' => 'orc-weapon-familiarity', 'name' => 'Orc Weapon Familiarity', 'level' => 1, 'traits' => ['Orc'], 'prerequisites' => '',
        'benefit' => 'Trained with the falchion and greataxe. For proficiency, treat martial orc weapons as simple, advanced orc weapons as martial.'],
      ['id' => 'orc-weapon-carnage', 'name' => 'Orc Weapon Carnage', 'level' => 1, 'traits' => ['Orc'], 'prerequisites' => 'Orc Weapon Familiarity',
        'benefit' => 'When you critically succeed at an attack roll with an orc weapon, you apply the weapon\'s critical specialization effect.'],
    ],
  ];

  public const CLASS_FEATS = [
    'fighter' => [
      ['id' => 'double-slice', 'name' => 'Double Slice', 'level' => 1, 'traits' => ['Fighter'], 'prerequisites' => '',
        'benefit' => 'You lash out at your foe with both weapons. Make two Strikes, one with each of your two melee weapons, each using your current multiple attack penalty. Both Strikes must have the same target. If the second Strike hits, combine their damage for the purposes of resistances and weaknesses. Apply your multiple attack penalty to the Strikes normally.'],
      ['id' => 'exacting-strike', 'name' => 'Exacting Strike', 'level' => 1, 'traits' => ['Fighter', 'Press'], 'prerequisites' => '',
        'benefit' => 'You make a controlled attack, fully accounting for your momentum. Make a melee Strike. It counts as two attacks when calculating your multiple attack penalty. If this Strike fails, you don\'t increase your multiple attack penalty.'],
      ['id' => 'point-blank-shot', 'name' => 'Point-Blank Shot', 'level' => 1, 'traits' => ['Fighter', 'Open', 'Stance'], 'prerequisites' => '',
        'benefit' => 'You take aim to pick off nearby enemies quickly. When using a ranged volley weapon while in this stance, you don\'t take the penalty for attacking within the weapon\'s volley range. When using a ranged weapon that doesn\'t have the volley trait, you gain a +2 circumstance bonus to damage rolls on attacks against targets within the weapon\'s first range increment.'],
      ['id' => 'power-attack', 'name' => 'Power Attack', 'level' => 1, 'traits' => ['Fighter', 'Flourish'], 'prerequisites' => '',
        'benefit' => 'You unleash a particularly powerful attack that clobbers your foe but leaves you a bit unbalanced. Make a melee Strike. This counts as two attacks when calculating your multiple attack penalty. If this Strike hits, you deal an extra die of weapon damage.'],
      ['id' => 'reactive-shield', 'name' => 'Reactive Shield', 'level' => 1, 'traits' => ['Fighter'], 'prerequisites' => '',
        'benefit' => 'Trigger: An enemy hits you with a melee Strike. You can snap your shield into place just as you would take a blow, avoiding the hit at the last second. You immediately use the Raise a Shield action and gain your shield\'s bonus to AC. The circumstance bonus applies to your AC when you\'re determining the outcome of the triggering attack.'],
      ['id' => 'snagging-strike', 'name' => 'Snagging Strike', 'level' => 1, 'traits' => ['Fighter'], 'prerequisites' => '',
        'benefit' => 'You combine an attack with quick grappling moves to throw an enemy off balance as long as it stays in your reach. Make a Strike while wielding a weapon with the two-hand trait, using only one hand. If this Strike hits and deals damage, the target is flat-footed until the start of your next turn.'],
      ['id' => 'sudden-charge', 'name' => 'Sudden Charge', 'level' => 1, 'traits' => ['Fighter', 'Flourish', 'Open'], 'prerequisites' => '',
        'benefit' => '2 actions. With a quick sprint, you dash up to your foe and swing. Stride twice. If you end your movement within melee reach of at least one enemy, you can make a melee Strike against that enemy. You can use Sudden Charge while Burrowing, Climbing, Flying, or Swimming instead of Striding if you have the corresponding movement type.'],
    ],
    'rogue' => [
      ['id' => 'nimble-dodge', 'name' => 'Nimble Dodge', 'level' => 1, 'traits' => ['Rogue'], 'prerequisites' => '',
        'benefit' => 'Trigger: A creature targets you with an attack and you can see the attacker. You deftly dodge out of the way, gaining a +2 circumstance bonus to AC against the triggering attack.'],
      ['id' => 'trap-finder', 'name' => 'Trap Finder', 'level' => 1, 'traits' => ['Rogue'], 'prerequisites' => '',
        'benefit' => 'You have an intuitive sense that alerts you to the dangers and presence of traps. You gain a +1 circumstance bonus to Perception checks to find traps, to AC against attacks made by traps, and to saves against traps. You can find traps that require legendary proficiency in Perception. If you critically fail a check to Disable a Device on a trap, you don\'t trigger it.'],
      ['id' => 'twin-feint', 'name' => 'Twin Feint', 'level' => 1, 'traits' => ['Rogue'], 'prerequisites' => '',
        'benefit' => 'You make a dazzling series of attacks with both weapons, using the first attack to throw your foe off guard against a second attack. Make one Strike with each of your two melee weapons, both against the same target. The target is automatically flat-footed against the second attack.'],
      ['id' => 'you-re-next', 'name' => 'You\'re Next', 'level' => 1, 'traits' => ['Rogue', 'Emotion', 'Fear', 'Mental'], 'prerequisites' => '',
        'benefit' => 'Trigger: You reduce an enemy to 0 Hit Points. After downing a foe, you menace another to sow fear. Attempt an Intimidation check with a +2 circumstance bonus to Demoralize a single creature that you can see and that can see you. This creature doesn\'t need to be within 30 feet, but it must be able to perceive the creature you just killed.'],
    ],
    'wizard' => [
      ['id' => 'counterspell', 'name' => 'Counterspell', 'level' => 1, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'Trigger: A creature Casts a Spell that you have prepared. When a foe Casts a Spell and you can see its manifestations, you can use your own magic to counter it. You expend a prepared spell to counter the triggering creature\'s casting of that same spell. You lose your spell slot as if you had cast the triggering spell. You then attempt to counteract the triggering spell.'],
      ['id' => 'eschew-materials', 'name' => 'Eschew Materials', 'level' => 1, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'You can use clever workarounds to replicate the arcane essence of certain materials. When Casting a Spell that requires material components, you can provide these material components without a spell component pouch by drawing intricate replacement sigils in the air. Unlike when providing somatic components, you still must have a hand completely free. This doesn\'t remove the need for any materials listed in the spell\'s cost entry.'],
      ['id' => 'familiar', 'name' => 'Familiar', 'level' => 1, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'You make a pact with a creature that serves you and assists your spellcasting. You gain a familiar.'],
      ['id' => 'hand-of-the-apprentice', 'name' => 'Hand of the Apprentice', 'level' => 1, 'traits' => ['Wizard'], 'prerequisites' => 'Universalist wizard',
        'benefit' => 'You can magically hurl your weapon at your foe. You gain the Hand of the Apprentice arcane school spell. If you don\'t already have one, you gain a focus pool of 1 Focus Point, which you can Refocus by studying your spellbook.'],
      ['id' => 'reach-spell', 'name' => 'Reach Spell', 'level' => 1, 'traits' => ['Concentrate', 'Metamagic', 'Wizard'], 'prerequisites' => '',
        'benefit' => 'You extend your spell\'s range. If the next action you use is to Cast a Spell that has a range, increase that spell\'s range by 30 feet. As is standard for increasing spell ranges, if the spell normally has a range of touch, you extend its range to 30 feet.'],
      ['id' => 'widen-spell', 'name' => 'Widen Spell', 'level' => 1, 'traits' => ['Manipulate', 'Metamagic', 'Wizard'], 'prerequisites' => '',
        'benefit' => 'You manipulate the energy of your spell, causing it to affect a wider area. If the next action you use is to Cast a Spell that has an area of a burst, cone, or line and doesn\'t have a duration, increase the area of that spell. Add 5 feet to the radius of a burst that normally has a radius of at least 10 feet (a burst with a smaller radius is not affected). Add 5 feet to the length of a cone or line that is normally 15 feet long or smaller, and add 10 feet to the length of a larger cone or line.'],
      ['id' => 'staff-nexus', 'name' => 'Staff Nexus Thesis', 'level' => 1, 'traits' => ['Wizard'], 'prerequisites' => '', 'thesis' => TRUE,
        'benefit' => 'Your arcane thesis focuses on the creation and empowerment of magical staves. You begin play with a makeshift staff containing 1 cantrip and 1 first-level spell from your spellbook. The makeshift staff gains charges only by expending spell slots (1 slot = number of spell levels in charges). At 8th level you may expend 2 slots per day; at 16th level up to 3 slots. You can Craft the makeshift staff into any standard staff type at standard cost, retaining the two original spells.'],
      // Level 2 class feats
      ['id' => 'cantrip-expansion-wizard', 'name' => 'Cantrip Expansion', 'level' => 2, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'Add 2 additional arcane cantrips to your spellbook and gain the ability to prepare them each day. These cantrips do not count against your prepared cantrip limit.'],
      ['id' => 'conceal-spell', 'name' => 'Conceal Spell', 'level' => 2, 'traits' => ['Concentrate', 'Manipulate', 'Metamagic', 'Wizard'], 'prerequisites' => '',
        'benefit' => 'Your next action is to Cast a Spell. The spell gains the subtle trait, making its manifestations invisible to observers. Creatures who succeed on Perception vs your Arcana DC realize you are casting a spell.'],
      ['id' => 'enhanced-familiar', 'name' => 'Enhanced Familiar', 'level' => 2, 'traits' => ['Wizard'], 'prerequisites' => 'Familiar',
        'benefit' => 'Your familiar gains 2 additional familiar abilities each level. It also becomes more resilient: add your Intelligence modifier to its Hit Point total.'],
      ['id' => 'nonlethal-spell', 'name' => 'Nonlethal Spell', 'level' => 2, 'traits' => ['Manipulate', 'Metamagic', 'Wizard'], 'prerequisites' => '',
        'benefit' => 'If the next action you use is to Cast a Spell, that spell deals nonlethal damage. This doesn\'t work on spells that already deal nonlethal damage or on spells that don\'t deal damage.'],
      // Level 4 class feats
      ['id' => 'bespell-weapon', 'name' => 'Bespell Weapon', 'level' => 4, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'After Casting a non-cantrip arcane spell, your held weapon crackles with magical energy until the end of the current turn. Your next Strike with that weapon deals 1d6 extra damage of the spell\'s trait (if applicable) or 1d6 force damage.'],
      ['id' => 'linked-focus', 'name' => 'Linked Focus', 'level' => 4, 'traits' => ['Wizard'], 'prerequisites' => 'Focus pool (arcane school or Hand of the Apprentice)',
        'benefit' => 'When you cast an arcane spell from a spell slot, you also recover 1 Focus Point (up to your pool maximum). You may only regain 1 Focus Point this way per round.'],
      ['id' => 'spell-penetration-feat', 'name' => 'Spell Penetration', 'level' => 4, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'Your spells are harder to resist. Targets take a -2 circumstance penalty to their saving throw or check to counteract your spells.'],
      ['id' => 'steady-spellcasting-wizard', 'name' => 'Steady Spellcasting', 'level' => 4, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'Confidence in your spellcasting helps you maintain concentration. When a reaction or free action would disrupt your spellcasting, attempt a DC 15 flat check. On a success, the spell is not disrupted.'],
      // Level 6 class feats
      ['id' => 'advanced-school-spell', 'name' => 'Advanced School Spell', 'level' => 6, 'traits' => ['Wizard'], 'prerequisites' => 'Arcane School (any specialist)',
        'benefit' => 'Gain an additional focus spell from your arcane school. Add it to your focus pool. Each time you Cast this spell, you gain a small benefit depending on your school (see ARCANE_SCHOOLS).'],
      ['id' => 'bond-conservation', 'name' => 'Bond Conservation', 'level' => 6, 'traits' => ['Manipulate', 'Metamagic', 'Wizard'], 'prerequisites' => 'Drain Bonded Item',
        'benefit' => 'When the next action you use is to Cast a 1-action or 2-action spell, you can Drain Bonded Item as part of the same activity. If the spell level is lower than your highest-level spell slot, you recover an additional lower-level spell slot as well.'],
      ['id' => 'universal-versatility', 'name' => 'Universal Versatility', 'level' => 6, 'traits' => ['Wizard'], 'prerequisites' => 'Universalist wizard, Hand of the Apprentice',
        'benefit' => 'Your command of all schools lets you borrow minor school benefits. Once per day you can gain the trained school spell of any one arcane school and cast it using your focus pool.'],
      // Level 8 class feats
      ['id' => 'greater-vital-evolution', 'name' => 'Greater Mental Evolution', 'level' => 8, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'Your arcane mind expands. Add 2 additional arcane spells of your choice to your spellbook. These spells do not cost gold. Additionally, your Intelligence modifier is added to initiative rolls.'],
      ['id' => 'overwhelming-energy-wizard', 'name' => 'Overwhelming Energy', 'level' => 8, 'traits' => ['Manipulate', 'Metamagic', 'Wizard'], 'prerequisites' => '',
        'benefit' => 'The next spell you Cast deals energy damage (acid, cold, electricity, fire, or sonic). Targets take a -5 circumstance penalty to any resistance they have against that damage type.'],
      ['id' => 'quickened-casting-wizard', 'name' => 'Quickened Casting', 'level' => 8, 'traits' => ['Concentrate', 'Metamagic', 'Wizard'], 'prerequisites' => '',
        'benefit' => 'Once per day, if your next action is to Cast an arcane spell that normally takes 2 actions, you may instead cast it with 1 action. You can\'t use this feat again until the next time you prepare spells.'],
      // Level 10 class feats
      ['id' => 'scroll-savant', 'name' => 'Scroll Savant', 'level' => 10, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'During your daily preparations, you can craft two temporary scrolls of arcane spells from your spellbook, of any rank you can prepare. These scrolls are usable only by you and expire at the next daily preparation.'],
      ['id' => 'clever-counterspell', 'name' => 'Clever Counterspell', 'level' => 10, 'traits' => ['Wizard'], 'prerequisites' => 'Counterspell, Recognize Spell',
        'benefit' => 'When using Counterspell, instead of needing to have the same spell prepared, you can expend any prepared spell of the same or higher rank from your spellbook to attempt to counteract the triggering spell.'],
      // Level 12 class feats
      ['id' => 'magic-sense', 'name' => 'Magic Sense', 'level' => 12, 'traits' => ['Detection', 'Divination', 'Wizard'], 'prerequisites' => '',
        'benefit' => 'You have a constant, subtle sense for magic. You always detect when a spell is cast within 30 feet (like constant Detect Magic), though not necessarily the school or details.'],
      ['id' => 'reflect-spell', 'name' => 'Reflect Spell', 'level' => 12, 'traits' => ['Wizard'], 'prerequisites' => 'Counterspell',
        'benefit' => 'When you successfully counteract a spell with Counterspell, you can redirect the spell back at its caster. The original caster becomes the new target of their own spell.'],
      // Level 14 class feats
      ['id' => 'effortless-concentration', 'name' => 'Effortless Concentration', 'level' => 14, 'traits' => ['Concentrate', 'Metamagic', 'Wizard'], 'prerequisites' => '',
        'benefit' => 'The next spell you cast gains a Sustained duration. You can Sustain it with a free action (instead of an action). This applies once per spell cast with this feat.'],
      ['id' => 'alter-reality', 'name' => 'Alter Reality', 'level' => 14, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'You can subtly manipulate the world around you. Once per day, cast a Wish-like effect with the following restrictions: duplicate the effect of any arcane spell of 7th rank or lower without expending a spell slot.'],
      // Level 16 class feats
      ['id' => 'spell-combination', 'name' => 'Spell Combination', 'level' => 16, 'traits' => ['Wizard'], 'prerequisites' => 'Spell Blending thesis or Universalist',
        'benefit' => 'Once per day during preparation, combine two prepared spells of the same rank into a dual-spell slot. When cast, both effects occur simultaneously, but you spend only one slot.'],
      ['id' => 'infinite-eye', 'name' => 'Infinite Eye', 'level' => 16, 'traits' => ['Divination', 'Wizard'], 'prerequisites' => '',
        'benefit' => 'You can perceive magical auras at will. As a free action, you gain Truesight with a 30-foot range for 1 round. Use this ability up to 3 times per day.'],
      // Level 18 class feats
      ['id' => 'reprepare-spell', 'name' => 'Reprepare Spell', 'level' => 18, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'Three times per day, as a 10-minute activity, you can reprepare any one spell from your spellbook into an empty or expended spell slot of the appropriate rank.'],
      ['id' => 'infinite-possibilities', 'name' => 'Infinite Possibilities', 'level' => 18, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'During your daily preparations, add up to 3 spells from any tradition (not just arcane) to your spellbook as temporary entries. These entries expire at next daily prep, and the spells are treated as arcane spells while prepared from them.'],
      // Level 20 class feats
      ['id' => 'spell-mastery', 'name' => 'Spell Mastery', 'level' => 20, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'Choose 4 arcane spells of rank 9 or lower in your spellbook. These spells are permanently prepared — you can cast each once per day without them counting against your prepared spell slots. On subsequent castings in the same day, use normal spell slots.'],
      ['id' => 'metamagic-mastery', 'name' => 'Metamagic Mastery', 'level' => 20, 'traits' => ['Wizard'], 'prerequisites' => '',
        'benefit' => 'Any metamagic feat you apply to a spell does not count as an additional action. You can apply two metamagic feats to the same spell, though each still requires its own action if specified.'],
    ],
    'ranger' => [
      ['id' => 'animal-companion', 'name' => 'Animal Companion', 'level' => 1, 'traits' => ['Ranger'], 'prerequisites' => '',
        'benefit' => 'You gain the service of a young animal companion that travels with you and obeys your commands. The rules for animal companions appear on page 214.'],
      ['id' => 'crossbow-ace', 'name' => 'Crossbow Ace', 'level' => 1, 'traits' => ['Ranger'], 'prerequisites' => '',
        'benefit' => 'Your extensive practice with the crossbow has helped you develop an eye for trajectory. When you use a crossbow, the Quick Draw action also reloads the crossbow. When your crossbow is loaded, you can reload without drawing weapon hand.'],
      ['id' => 'hunted-shot', 'name' => 'Hunted Shot', 'level' => 1, 'traits' => ['Flourish', 'Ranger'], 'prerequisites' => '',
        'benefit' => 'You carefully track a target and then launch two arrows in rapid succession. Make two Strikes against your prey with your ranged weapon, or one Strike if your weapon has the volley trait. If both hit, combine their damage for resistances and weaknesses. Apply your multiple attack penalty to both. This attack counts as two attacks for your multiple attack penalty.'],
      ['id' => 'monster-hunter', 'name' => 'Monster Hunter', 'level' => 1, 'traits' => ['Ranger'], 'prerequisites' => '',
        'benefit' => 'You swear to hunt down a specific type of creature. Choose one of the following monster types: aberration, animal, beast, construct, dragon, elemental, fey, fungus, giant, humanoid, ooze, or undead. You gain a +2 circumstance bonus to Recall Knowledge checks and Investigation checks against creatures with this trait.'],
      ['id' => 'twin-takedown', 'name' => 'Twin Takedown', 'level' => 1, 'traits' => ['Flourish', 'Ranger'], 'prerequisites' => '',
        'benefit' => 'You swiftly move from one opponent to the next. Make two Strikes, each against a different target and with a different weapon. The second Strike takes the normal multiple attack penalty, but the Double Slice ability applies.'],
    ],
    // ── Bard Class Feats (PF2e CRB ch03) ─────────────────────────────────────
    'bard' => [
      // Level 1 class feats
      ['id' => 'bardic-lore', 'name' => 'Bardic Lore', 'level' => 1, 'traits' => ['Bard'], 'prerequisites' => 'Enigma muse',
        'benefit' => 'Gain the Bardic Lore special ability: make a Lore check on any topic even if untrained, using your occultism proficiency rank for the DC. You can also roll twice and take the better result for Lore checks.'],
      ['id' => 'lingering-composition', 'name' => 'Lingering Composition', 'level' => 1, 'traits' => ['Bard'], 'prerequisites' => 'Maestro muse',
        'benefit' => 'When casting a cantrip composition with 1-round duration, attempt a Performance check. Success: 3-round duration; critical success: 4-round duration; failure: 1-round duration; critical failure: immediately ends.'],
      ['id' => 'versatile-performance', 'name' => 'Versatile Performance', 'level' => 1, 'traits' => ['Bard'], 'prerequisites' => 'Polymath muse',
        'benefit' => 'Use Performance in place of Diplomacy to Make an Impression, Deception to lie, or Intimidation to Demoralize. You can also swap one signature spell once per day without leveling up.'],
      ['id' => 'cantrip-expansion', 'name' => 'Cantrip Expansion', 'level' => 1, 'traits' => ['Bard'], 'prerequisites' => '',
        'benefit' => 'Increase the number of cantrips in your spell repertoire by 2.'],
      ['id' => 'esoteric-polymath', 'name' => 'Esoteric Polymath', 'level' => 1, 'traits' => ['Bard'], 'prerequisites' => 'Polymath muse',
        'benefit' => 'Add any common spell from any tradition to your repertoire as a signature spell; you can cast it at the same spell rank it appears in your repertoire. Swap this spell once per day for another.'],
      // Level 2 class feats
      ['id' => 'inspire-competence', 'name' => 'Inspire Competence', 'level' => 2, 'traits' => ['Bard', 'Cantrip', 'Composition', 'Enchantment', 'Mental'], 'prerequisites' => '',
        'benefit' => '[free action] Composition cantrip: one ally in 60-ft emanation gains a +2 status bonus to a skill check attempted before the end of your next turn. Sustained up to 1 minute.'],
      ['id' => 'melodious-spell', 'name' => 'Melodious Spell', 'level' => 2, 'traits' => ['Bard', 'Concentrate', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'The next spell you cast this turn loses the manipulate trait, gains the auditory trait, and does not require a free hand for somatic components.'],
      ['id' => 'triple-time', 'name' => 'Triple Time', 'level' => 2, 'traits' => ['Bard', 'Cantrip', 'Composition', 'Enchantment', 'Mental'], 'prerequisites' => '',
        'benefit' => '[free action] Composition cantrip: all allies in 60-ft emanation gain a +10-foot status bonus to Speed for as long as you Sustain the Cantrip.'],
      ['id' => 'versatile-signature', 'name' => 'Versatile Signature', 'level' => 2, 'traits' => ['Bard'], 'prerequisites' => 'Polymath muse',
        'benefit' => 'Swap your designated signature spells once per day during your daily preparations (instead of only on level-up).'],
      // Level 4 class feats
      ['id' => 'dirge-of-doom', 'name' => 'Dirge of Doom', 'level' => 4, 'traits' => ['Bard', 'Cantrip', 'Composition', 'Emotion', 'Enchantment', 'Fear', 'Mental'], 'prerequisites' => '',
        'benefit' => '[free action] Composition cantrip: all enemies in 30-ft emanation become frightened 1. Sustained up to 1 minute; enemies become frightened 1 each turn they end within the aura.'],
      ['id' => 'harmonize', 'name' => 'Harmonize', 'level' => 4, 'traits' => ['Bard', 'Concentrate', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'The next spell you cast this turn is a composition spell: it does not end any currently active composition. You can have two compositions active simultaneously.'],
      ['id' => 'steady-spellcasting', 'name' => 'Steady Spellcasting', 'level' => 4, 'traits' => ['Bard'], 'prerequisites' => '',
        'benefit' => 'If a reaction would disrupt a spell you are Casting, roll a DC 15 flat check; on a success, the spell is not disrupted.'],
      // Level 6 class feats
      ['id' => 'inspire-heroics', 'name' => 'Inspire Heroics', 'level' => 6, 'traits' => ['Bard', 'Concentrate', 'Metamagic'], 'prerequisites' => 'Maestro muse',
        'benefit' => 'The next action is to cast Inspire Courage or Inspire Competence. Roll Performance against the composition DC; success: the bonus from that composition increases by 1; critical success: the bonus increases by 2.'],
      ['id' => 'house-of-imaginary-walls', 'name' => 'House of Imaginary Walls', 'level' => 6, 'traits' => ['Bard', 'Cantrip', 'Composition', 'Illusion', 'Visual'], 'prerequisites' => '',
        'benefit' => '[one-action] Composition cantrip: create an imaginary 10-ft wall adjacent to you; creatures who fail their Will save treat it as a solid barrier for 1 round.'],
      ['id' => 'quickened-casting-bard', 'name' => 'Quickened Casting', 'level' => 6, 'traits' => ['Bard', 'Concentrate', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'Once per day, reduce the casting time of your next 1-action or 2-action occult spell by 1 action (minimum 1 action). If you used a 10th-level slot, this feat cannot apply to it.'],
      // Level 8 class feats
      ['id' => 'eclectic-skill', 'name' => 'Eclectic Skill', 'level' => 8, 'traits' => ['Bard'], 'prerequisites' => 'Polymath muse',
        'benefit' => 'Treat all skills as if you were trained in them (use Versatile Performance for skill checks you are not trained in). Additionally, your untrained improvisation reduces DCs for all non-Lore skills.'],
      ['id' => 'inspire-defense', 'name' => 'Inspire Defense', 'level' => 8, 'traits' => ['Bard', 'Cantrip', 'Composition', 'Enchantment', 'Mental'], 'prerequisites' => '',
        'benefit' => '[free action] Composition cantrip: all allies in 60-ft emanation gain a +1 status bonus to AC and saving throws while you Sustain the Cantrip.'],
      ['id' => 'soothing-ballad', 'name' => 'Soothing Ballad', 'level' => 8, 'traits' => ['Bard', 'Composition', 'Emotion', 'Enchantment', 'Healing', 'Mental'], 'prerequisites' => 'Maestro muse',
        'benefit' => '[two-actions] Focus spell: all allies in 30-ft emanation gain healing equal to 1d8 + Charisma modifier and the effects of soothe\'s counteract attempt (vs fear effects). Heightened (+1): healing increases by 1d8.'],
      ['id' => 'unusual-composition', 'name' => 'Unusual Composition', 'level' => 8, 'traits' => ['Bard', 'Concentrate', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'Your next action is to cast a composition that normally requires a visual component: you can replace the visual trigger with an auditory trigger or vice versa.'],
      // Level 10 class feats
      ['id' => 'eclectic-polymath', 'name' => 'Eclectic Polymath', 'level' => 10, 'traits' => ['Bard'], 'prerequisites' => 'Esoteric Polymath',
        'benefit' => 'When casting the signature spell granted by Esoteric Polymath, you do not need to cast it spontaneously; it functions as if prepared at any rank you have.'],
      ['id' => 'inspire-magnificence', 'name' => 'Inspire Magnificence', 'level' => 10, 'traits' => ['Bard', 'Cantrip', 'Composition', 'Enchantment', 'Mental'], 'prerequisites' => 'Enigma muse',
        'benefit' => '[free action] Composition cantrip: all allies in 60-ft emanation gain a +2 status bonus to skill checks and saves against magic while you Sustain. On a critical success to Sustain, the bonus becomes +3.'],
      ['id' => 'polymath-greater', 'name' => 'Greater Polymath', 'level' => 10, 'traits' => ['Bard'], 'prerequisites' => 'Versatile Performance',
        'benefit' => 'Versatile Performance now lets you substitute Performance for any skill check (not just Diplomacy, Deception, and Intimidation).'],
      // Level 12 class feats
      ['id' => 'allegro', 'name' => 'Allegro', 'level' => 12, 'traits' => ['Bard', 'Cantrip', 'Composition', 'Enchantment', 'Mental'], 'prerequisites' => '',
        'benefit' => '[free action] Composition cantrip: one ally in 60-ft emanation gains a +1 status bonus to Reflex saves and gains the ability to Step as a free action once per turn for as long as you Sustain the Cantrip.'],
      ['id' => 'shared-assault', 'name' => 'Shared Assault', 'level' => 12, 'traits' => ['Bard'], 'prerequisites' => '',
        'benefit' => 'While Inspire Courage or Inspire Defense is active, when you critically succeed on an occult spell attack against an enemy, that enemy is flat-footed to the next Strike from an ally that benefits from your composition.'],
      ['id' => 'studious-capacity', 'name' => 'Studious Capacity', 'level' => 12, 'traits' => ['Bard'], 'prerequisites' => 'Enigma muse',
        'benefit' => 'Add 2 additional occult cantrips to your repertoire and increase your spell repertoire known by 1 for your highest available spell rank.'],
      // Level 14 class feats
      ['id' => 'deep-lore', 'name' => 'Deep Lore', 'level' => 14, 'traits' => ['Bard'], 'prerequisites' => 'Bardic Lore',
        'benefit' => 'Bardic Lore now also lets you identify spells, creatures, and magic items using Occultism as if you had the highest available lore specialization, and you gain a +2 circumstance bonus to all Lore checks.'],
      ['id' => 'eternal-composition', 'name' => 'Eternal Composition', 'level' => 14, 'traits' => ['Bard'], 'prerequisites' => 'Harmonize',
        'benefit' => 'You may have three compositions active simultaneously (instead of two). You can Sustain all active compositions with a single Sustain action.'],
      ['id' => 'melodic-casting', 'name' => 'Melodic Casting', 'level' => 14, 'traits' => ['Bard', 'Concentrate', 'Metamagic'], 'prerequisites' => 'Melodious Spell',
        'benefit' => 'The next two spells you cast this turn can each benefit from the Melodious Spell effect without using separate Metamagic actions.'],
      // Level 16 class feats
      ['id' => 'fatal-aria', 'name' => 'Fatal Aria', 'level' => 16, 'traits' => ['Bard', 'Composition', 'Death', 'Emotion', 'Enchantment', 'Mental'], 'prerequisites' => '',
        'benefit' => '[two-actions] Focus spell: target one creature in 30 feet; Will save vs class DC. Critical failure: the creature dies. Failure: the creature is reduced to 0 HP and dying 1. Success: frightened 2. Critical success: unaffected. Frequency: once per day.'],
      ['id' => 'perfect-encore', 'name' => 'Perfect Encore', 'level' => 16, 'traits' => ['Bard', 'Concentrate', 'Metamagic'], 'prerequisites' => 'Maestro muse',
        'benefit' => 'When casting a composition spell that is not a cantrip, spend 1 Focus Point to double its effect (as if you spent 2 Focus Points). The composition is cast once and uses one spell slot.'],
      // Level 18 class feats
      ['id' => 'pied-piper', 'name' => 'Pied Piper', 'level' => 18, 'traits' => ['Bard', 'Composition', 'Emotion', 'Enchantment', 'Mental', 'Move'], 'prerequisites' => '',
        'benefit' => '[two-actions] Focus spell: all creatures in 30 feet must attempt a Will save vs your class DC. Failure: they must use their next action to move toward you (or follow you if adjacent). They repeat the save each turn. Critical success ends the effect for that creature.'],
      ['id' => 'polymath-apex', 'name' => 'Polymath Apex', 'level' => 18, 'traits' => ['Bard'], 'prerequisites' => 'Eclectic Skill',
        'benefit' => 'When using Versatile Performance as a substitute skill, treat your proficiency rank for that skill as Expert (or your Performance proficiency rank, whichever is higher).'],
      // Level 20 class feats
      ['id' => 'symphony-of-the-muse', 'name' => 'Symphony of the Muse', 'level' => 20, 'traits' => ['Bard', 'Concentrate', 'Metamagic'], 'prerequisites' => 'Harmonize',
        'benefit' => 'Cast a composition spell as a free action. This composition does not use up your one-composition-per-turn limit.'],
      ['id' => 'true-facets', 'name' => 'True Facets', 'level' => 20, 'traits' => ['Bard'], 'prerequisites' => '',
        'benefit' => 'Choose a second muse at 20th level. You gain all the muse\'s granted feat and bonus spell, and access to that muse\'s feat prerequisites for future feats.'],
    ],
    'witch' => [
      // Basic Lessons (L2+)
      ['id' => 'lesson-of-dreams',      'name' => 'Basic Lesson: Dreams',      'level' => 2, 'traits' => ['Witch'], 'prerequisites' => '', 'lesson_tier' => 'basic', 'lesson' => 'dreams',
        'benefit' => 'You commune with dream spirits. You learn the veil-of-dreams hex. Your familiar learns sleep.'],
      ['id' => 'lesson-of-elements',    'name' => 'Basic Lesson: Elements',    'level' => 2, 'traits' => ['Witch'], 'prerequisites' => '', 'lesson_tier' => 'basic', 'lesson' => 'elements',
        'benefit' => 'You call on raw elemental power. You learn the elemental-betrayal hex. Your familiar learns your choice of burning hands, gust of wind, hydraulic push, or pummeling rubble.'],
      ['id' => 'lesson-of-life',        'name' => 'Basic Lesson: Life',        'level' => 2, 'traits' => ['Witch'], 'prerequisites' => '', 'lesson_tier' => 'basic', 'lesson' => 'life',
        'benefit' => 'You connect with life energy. You learn the life-boost hex. Your familiar learns spirit link.'],
      ['id' => 'lesson-of-protection',  'name' => 'Basic Lesson: Protection',  'level' => 2, 'traits' => ['Witch'], 'prerequisites' => '', 'lesson_tier' => 'basic', 'lesson' => 'protection',
        'benefit' => 'You conjure wards against harm. You learn the blood-ward hex. Your familiar learns mage armor.'],
      ['id' => 'lesson-of-vengeance',   'name' => 'Basic Lesson: Vengeance',   'level' => 2, 'traits' => ['Witch'], 'prerequisites' => '', 'lesson_tier' => 'basic', 'lesson' => 'vengeance',
        'benefit' => 'You call upon retribution. You learn the needle-of-vengeance hex. Your familiar learns phantom pain.'],
      // Greater Lessons (L6+)
      ['id' => 'lesson-of-mischief',    'name' => 'Greater Lesson: Mischief',  'level' => 6, 'traits' => ['Witch'], 'prerequisites' => '', 'lesson_tier' => 'greater', 'lesson' => 'mischief',
        'benefit' => 'You dabble in chaos. You learn the deceiver\'s-cloak hex. Your familiar learns mad monkeys.'],
      ['id' => 'lesson-of-shadow',      'name' => 'Greater Lesson: Shadow',    'level' => 6, 'traits' => ['Witch'], 'prerequisites' => '', 'lesson_tier' => 'greater', 'lesson' => 'shadow',
        'benefit' => 'You command shadow and darkness. You learn the malicious-shadow hex. Your familiar learns chilling darkness.'],
      ['id' => 'lesson-of-snow',        'name' => 'Greater Lesson: Snow',      'level' => 6, 'traits' => ['Witch'], 'prerequisites' => '', 'lesson_tier' => 'greater', 'lesson' => 'snow',
        'benefit' => 'You channel winter\'s fury. You learn the personal-blizzard hex. Your familiar learns wall of wind.'],
      // Major Lessons (L10+)
      ['id' => 'lesson-of-death',       'name' => 'Major Lesson: Death',       'level' => 10, 'traits' => ['Witch', 'Uncommon'], 'prerequisites' => '', 'lesson_tier' => 'major', 'lesson' => 'death',
        'benefit' => 'You peer into death itself. You learn the curse-of-death hex. Your familiar learns raise dead.'],
      ['id' => 'lesson-of-renewal',     'name' => 'Major Lesson: Renewal',     'level' => 10, 'traits' => ['Witch'], 'prerequisites' => '', 'lesson_tier' => 'major', 'lesson' => 'renewal',
        'benefit' => 'You channel renewal and rebirth. You learn the restorative-moment hex. Your familiar learns field of life.'],
    ],
    'alchemist' => [
      // Level 1 class feats
      ['id' => 'alchemical-familiar', 'name' => 'Alchemical Familiar', 'level' => 1, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'You create an alchemical familiar from a base creature using your alchemy skills. It uses INT modifier for Perception, Acrobatics, and Stealth. It counts as an alchemical item for the purpose of infused reagents.'],
      ['id' => 'alchemical-savant', 'name' => 'Alchemical Savant', 'level' => 1, 'traits' => ['Alchemist', 'Concentrate', 'Manipulate'], 'prerequisites' => 'trained in Crafting',
        'benefit' => 'Identify a held alchemical item as a 1-action (concentrate, manipulate) activity instead of the normal process.'],
      ['id' => 'far-lobber', 'name' => 'Far Lobber', 'level' => 1, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'Your alchemical bomb range increment becomes 30 feet (default 20 ft).'],
      ['id' => 'quick-bomber', 'name' => 'Quick Bomber', 'level' => 1, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => '[1-action] Interact to draw a bomb then Strike with it as one combined action.'],
      // Level 2 class feats
      ['id' => 'poison-resistance', 'name' => 'Poison Resistance', 'level' => 2, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'Gain poison resistance equal to half your level and a +1 status bonus to saving throws against poison.'],
      ['id' => 'revivifying-mutagen', 'name' => 'Revivifying Mutagen', 'level' => 2, 'traits' => ['Alchemist', 'Concentrate', 'Manipulate'], 'prerequisites' => 'research field: mutagenist',
        'benefit' => '[1-action] While under a mutagen, end its duration to regain 1d6 HP per 2 item levels of the mutagen (minimum 1d6).'],
      ['id' => 'smoke-bomb', 'name' => 'Smoke Bomb', 'level' => 2, 'traits' => ['Alchemist', 'Additive 1'], 'prerequisites' => '', 'additive_level' => 1,
        'benefit' => '[free-action] Trigger: Quick Alchemy to create a bomb of at least 1st level, at least 1 level below advanced alchemy level; frequency once/round. The bomb also creates a cloud of smoke in a 10-foot burst around its detonation point. All creatures in the smoke are concealed until the start of your next turn.'],
      ['id' => 'calculated-splash', 'name' => 'Calculated Splash', 'level' => 2, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'Your bomb splash damage equals your Intelligence modifier (minimum 0) instead of the normal amount.'],
      // Level 4 class feats
      ['id' => 'efficient-alchemy', 'name' => 'Efficient Alchemy', 'level' => 4, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'When spending downtime to Craft alchemical items, produce twice as many in one batch without additional time and without reducing the number of items produced.'],
      ['id' => 'enduring-alchemy', 'name' => 'Enduring Alchemy', 'level' => 4, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'Quick Alchemy tools and elixirs remain potent until the end of your next turn (instead of the start of your next turn).'],
      ['id' => 'combine-elixirs', 'name' => 'Combine Elixirs', 'level' => 4, 'traits' => ['Alchemist', 'Additive 2'], 'prerequisites' => '', 'additive_level' => 2,
        'benefit' => '[free-action] Trigger: Quick Alchemy to create an elixir at least 2 levels below advanced alchemy level; frequency once/round. Add the effects of a second elixir of the same or lower level from your formula book. Consuming the combined elixir grants the effects of both.'],
      ['id' => 'debilitating-bomb', 'name' => 'Debilitating Bomb', 'level' => 4, 'traits' => ['Alchemist', 'Additive 2'], 'prerequisites' => '', 'additive_level' => 2,
        'benefit' => '[free-action] Trigger: Quick Alchemy bomb at least 2 levels below advanced alchemy level; frequency once/round. On a hit, the target is also afflicted with one of: dazzled, deafened, flat-footed, or –5-foot speed penalty until the start of your next turn (your choice).'],
      ['id' => 'directional-bombs', 'name' => 'Directional Bombs', 'level' => 4, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'You can direct bomb splash as a 15-foot cone away from you instead of affecting all adjacent squares.'],
      ['id' => 'feral-mutagen', 'name' => 'Feral Mutagen', 'level' => 4, 'traits' => ['Alchemist'], 'prerequisites' => 'access to bestial mutagen',
        'benefit' => 'While under a bestial mutagen: gain the mutagen\'s item bonus to Intimidation; claws and jaws gain the deadly d10 trait.'],
      ['id' => 'sticky-bomb', 'name' => 'Sticky Bomb', 'level' => 4, 'traits' => ['Alchemist', 'Additive 2'], 'prerequisites' => '', 'additive_level' => 2,
        'benefit' => '[free-action] Trigger: Quick Alchemy bomb at least 2 levels below advanced alchemy level; frequency once/round. A direct hit also deals persistent damage of the bomb\'s main damage type equal to the bomb\'s item level.'],
      // Level 6 class feats
      ['id' => 'elastic-mutagen', 'name' => 'Elastic Mutagen', 'level' => 6, 'traits' => ['Alchemist'], 'prerequisites' => 'access to quicksilver mutagen',
        'benefit' => 'While under a quicksilver mutagen: you can Step up to 10 feet and can squeeze through spaces as though one size smaller.'],
      ['id' => 'expanded-splash', 'name' => 'Expanded Splash', 'level' => 6, 'traits' => ['Alchemist'], 'prerequisites' => 'Calculated Splash',
        'benefit' => 'Add your Intelligence modifier to splash damage; splash damage affects all creatures within 10 feet of the target instead of 5.'],
      // Level 8 class feats
      ['id' => 'greater-debilitating-bomb', 'name' => 'Greater Debilitating Bomb', 'level' => 8, 'traits' => ['Alchemist'], 'prerequisites' => 'Debilitating Bomb',
        'benefit' => 'Add to the Debilitating Bomb options: clumsy 1, enfeebled 1, stupefied 1, or –10-foot speed penalty until the start of your next turn.'],
      ['id' => 'merciful-elixir', 'name' => 'Merciful Elixir', 'level' => 8, 'traits' => ['Alchemist', 'Additive 2'], 'prerequisites' => '', 'additive_level' => 2,
        'benefit' => '[free-action] Trigger: Quick Alchemy to create an elixir of life at least 2 levels below advanced alchemy level; frequency once/round. The elixir can also counteract one fear effect or one poison effect of the creature\'s choice when consumed.'],
      ['id' => 'potent-poisoner', 'name' => 'Potent Poisoner', 'level' => 8, 'traits' => ['Alchemist'], 'prerequisites' => 'Powerful Alchemy',
        'benefit' => 'When crafting poison items, you can increase their DC by up to 4 (maximum: your class DC).'],
      // Level 10 class feats
      ['id' => 'extend-elixir', 'name' => 'Extend Elixir', 'level' => 10, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'When you drink one of your own infused elixirs (with the elixir and infused traits, and a duration of at least 1 minute), its duration is doubled.'],
      ['id' => 'invincible-mutagen', 'name' => 'Invincible Mutagen', 'level' => 10, 'traits' => ['Alchemist'], 'prerequisites' => 'access to juggernaut mutagen',
        'benefit' => 'While under a juggernaut mutagen, gain physical damage resistance equal to your Intelligence modifier.'],
      ['id' => 'uncanny-bombs', 'name' => 'Uncanny Bombs', 'level' => 10, 'traits' => ['Alchemist'], 'prerequisites' => 'Far Lobber',
        'benefit' => 'Bomb range increment increases to 60 feet; cover circumstance bonus to AC is reduced by 1 against your bombs; you automatically succeed at the flat check to target a concealed creature with a bomb.'],
      // Level 12 class feats
      ['id' => 'glib-mutagen', 'name' => 'Glib Mutagen', 'level' => 12, 'traits' => ['Alchemist'], 'prerequisites' => 'access to silvertongue mutagen',
        'benefit' => 'While under a silvertongue mutagen: ignore circumstance penalties to Deception, Diplomacy, Intimidation, and Performance checks; your lies become more convincing.'],
      ['id' => 'greater-merciful-elixir', 'name' => 'Greater Merciful Elixir', 'level' => 12, 'traits' => ['Alchemist'], 'prerequisites' => 'Merciful Elixir',
        'benefit' => 'The Merciful Elixir can now also counteract: blinded, deafened, sickened, or slowed.'],
      ['id' => 'true-debilitating-bomb', 'name' => 'True Debilitating Bomb', 'level' => 12, 'traits' => ['Alchemist'], 'prerequisites' => 'Greater Debilitating Bomb',
        'benefit' => 'Debilitating Bomb options now include: enfeebled 2, stupefied 2, and –15-foot speed penalty until end of target\'s next turn.'],
      // Level 14 class feats
      ['id' => 'eternal-elixir', 'name' => 'Eternal Elixir', 'level' => 14, 'traits' => ['Alchemist'], 'prerequisites' => 'Extend Elixir',
        'benefit' => 'Once per day, consume one of your own infused elixirs of a level no more than half your level: make its duration indefinite (until your next daily preparations). Dismissing the effect is a free action.'],
      ['id' => 'exploitive-bomb', 'name' => 'Exploitive Bomb', 'level' => 14, 'traits' => ['Alchemist', 'Additive 2'], 'prerequisites' => '', 'additive_level' => 2,
        'benefit' => '[free-action] Trigger: Quick Alchemy bomb at least 2 levels below advanced alchemy level; frequency once/round. The bomb reduces the target\'s resistance to its damage type by an amount equal to the bomb\'s item level until the start of your next turn.'],
      ['id' => 'genius-mutagen', 'name' => 'Genius Mutagen', 'level' => 14, 'traits' => ['Alchemist'], 'prerequisites' => 'access to cognitive mutagen',
        'benefit' => 'While under a cognitive mutagen: add the mutagen\'s item bonus to Deception, Diplomacy, Intimidation, Medicine, Nature, Performance, Religion, and Survival checks.'],
      ['id' => 'persistent-mutagen', 'name' => 'Persistent Mutagen', 'level' => 14, 'traits' => ['Alchemist'], 'prerequisites' => 'Extend Elixir',
        'benefit' => 'Once per day, when consuming one of your own infused mutagens, retain its effects until your next daily preparations.'],
      // Level 16 class feats
      ['id' => 'improbable-elixirs', 'name' => 'Improbable Elixirs', 'level' => 16, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'Select a number of potions of 9th level or lower equal to your Intelligence modifier (minimum 1); gain the formulas to craft them as alchemical elixirs (substituting alchemy for the usual magical process).'],
      ['id' => 'mindblank-mutagen', 'name' => 'Mindblank Mutagen', 'level' => 16, 'traits' => ['Alchemist'], 'prerequisites' => 'access to serene mutagen',
        'benefit' => 'While under a serene mutagen: detection, revelation, and scrying effects of 9th level or lower detect nothing from you, as if you were under a mind blank effect.'],
      ['id' => 'miracle-worker', 'name' => 'Miracle Worker', 'level' => 16, 'traits' => ['Alchemist'], 'prerequisites' => '', 'frequency' => 'once per 10 minutes',
        'benefit' => 'Administer a true elixir of life to a creature that has been dead for 2 rounds or fewer; the creature returns to life at 1 HP. This uses up the elixir.'],
      // Level 18 class feats
      ['id' => 'perfect-debilitation', 'name' => 'Perfect Debilitation', 'level' => 18, 'traits' => ['Alchemist'], 'prerequisites' => 'True Debilitating Bomb',
        'benefit' => 'Debilitating Bomb conditions can only be avoided on a critical save success (instead of a success or critical success).'],
      ['id' => 'craft-philosophers-stone', 'name' => "Craft Philosopher's Stone", 'level' => 18, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => "Gain the formula for the philosopher's stone and add it to your formula book."],
      // Level 20 class feats
      ['id' => 'mega-bomb', 'name' => 'Mega Bomb', 'level' => 20, 'traits' => ['Alchemist', 'Additive 3'], 'prerequisites' => 'Expanded Splash', 'additive_level' => 3,
        'benefit' => '[1-action] Requirement: hold an infused bomb of at least 3rd level, at least 3 levels below advanced alchemy level. Throw (Interact action) as part of this activity; bomb affects all creatures within 30 feet of the detonation point (full damage + splash, not just splash). Combine the bomb\'s full damage and the additive\'s effects.'],
      ['id' => 'perfect-mutagen', 'name' => 'Perfect Mutagen', 'level' => 20, 'traits' => ['Alchemist'], 'prerequisites' => '',
        'benefit' => 'While under one of your own crafted mutagens, you do not suffer its drawback.'],
    ],
    // ── Barbarian Class Feats (PF2e CRB ch03) ────────────────────────────────
    'barbarian' => [
      // Level 1 class feats
      ['id' => 'acute-vision', 'name' => 'Acute Vision', 'level' => 1, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => 'While raging, you gain darkvision.'],
      ['id' => 'moment-of-clarity', 'name' => 'Moment of Clarity', 'level' => 1, 'traits' => ['Barbarian', 'Concentrate', 'Rage'], 'prerequisites' => '',
        'benefit' => '[one-action] You briefly quell your rage to act clearly. You can use an action that has the concentrate trait (even if concentrate is normally blocked while raging).'],
      ['id' => 'raging-intimidation', 'name' => 'Raging Intimidation', 'level' => 1, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => 'Demoralize and Scare to Death (if you have it) gain the rage trait and can be used while raging. You gain Intimidating Glare as a free bonus feat.'],
      ['id' => 'raging-thrower', 'name' => 'Raging Thrower', 'level' => 1, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => 'Thrown weapon attacks gain the +2 rage melee damage bonus. For Giant Instinct, thrown oversized weapons deal 6 additional damage.'],
      ['id' => 'sudden-charge', 'name' => 'Sudden Charge', 'level' => 1, 'traits' => ['Barbarian', 'Flourish', 'Open'], 'prerequisites' => '',
        'benefit' => '[two-actions] Stride twice and make a melee Strike at the end. You can ignore difficult terrain when Striding this way.'],
      // Level 2 class feats
      ['id' => 'acute-scent', 'name' => 'Acute Scent', 'level' => 2, 'traits' => ['Barbarian'], 'prerequisites' => 'Acute Vision',
        'benefit' => 'While raging, imprecise scent to a range of 30 feet.'],
      ['id' => 'furious-finish', 'name' => 'Furious Finish', 'level' => 2, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => '[one-action] Expend all remaining rounds of Rage duration (minimum 1). Deal maximum weapon damage dice on this Strike. Rage ends immediately after.'],
      ['id' => 'no-escape', 'name' => 'No Escape', 'level' => 2, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => '[reaction] Trigger: adjacent enemy moves away from you. Stride to remain adjacent to the triggering enemy (not a free action; this is a reaction Stride).'],
      ['id' => 'second-wind', 'name' => 'Second Wind', 'level' => 2, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => '[one-action] Once per day, recover HP = Barbarian level. If you are dying, stabilize at 0 HP instead and regain 1 HP.'],
      ['id' => 'shake-it-off', 'name' => 'Shake It Off', 'level' => 2, 'traits' => ['Barbarian', 'Concentrate', 'Rage'], 'prerequisites' => '',
        'benefit' => '[one-action] Reduce the value of one condition (persistent damage, frightened, sickened, or slowed) by 1. Reduce persistent damage by 1 additional point if Juggernaut is active.'],
      // Level 4 class feats
      ['id' => 'fast-movement', 'name' => 'Fast Movement', 'level' => 4, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => 'Speed increases by 10 feet while raging.'],
      ['id' => 'raging-athlete', 'name' => 'Raging Athlete', 'level' => 4, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => 'While raging: Athletics checks benefit from your rage proficiency; you can Climb at your land speed; you can High Jump and Long Jump as if you had rolled 10 on Athletics; and difficult terrain does not reduce jumping distance.'],
      ['id' => 'swipe', 'name' => 'Swipe', 'level' => 4, 'traits' => ['Barbarian', 'Flourish'], 'prerequisites' => '',
        'benefit' => '[two-actions] Make a melee Strike against up to two adjacent foes (each counts as its own Strike for MAP). Apply the same damage roll to both targets.'],
      ['id' => 'wounded-rage', 'name' => 'Wounded Rage', 'level' => 4, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => '[reaction] Trigger: You take damage. Enter a Rage immediately as a reaction (1/day).'],
      // Level 6 class feats
      ['id' => 'animal-skin', 'name' => 'Animal Skin', 'level' => 6, 'traits' => ['Barbarian', 'Morph', 'Primal', 'Rage', 'Transmutation'], 'prerequisites' => 'Animal Instinct',
        'benefit' => 'While raging: your skin hardens; you gain a +2 item bonus to AC if unarmored (or +1 if in light armor).'],
      ['id' => 'attack-of-opportunity-barbarian', 'name' => 'Attack of Opportunity', 'level' => 6, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => '[reaction] Trigger: enemy within reach makes a manipulate action, moves, or makes a ranged attack. Make a melee Strike against it (MAP applies). If the Strike hits and disrupts a manipulate action, the action is disrupted on a hit (not just critical hit).'],
      ['id' => 'brutal-bully', 'name' => 'Brutal Bully', 'level' => 6, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => 'While raging, when you successfully Grapple, Shove, or Trip a foe, you deal your Rage melee damage bonus to that foe as bludgeoning damage.'],
      ['id' => 'cleave', 'name' => 'Cleave', 'level' => 6, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => '[reaction] Trigger: you kill or critically hit a foe. Make a melee Strike against an adjacent enemy (MAP applies).'],
      ['id' => 'dragons-rage-breath', 'name' => "Dragon's Rage Breath", 'level' => 6, 'traits' => ['Barbarian', 'Arcane', 'Evocation', 'Rage'], 'prerequisites' => 'Dragon Instinct',
        'benefit' => '[two-actions] Exhale a 30-foot cone of energy matching your dragon type (Reflex save vs class DC). Deal 1d6/level damage (half on success, double on critical failure). Once per rage.'],
      ['id' => 'spirits-interference', 'name' => "Spirit's Interference", 'level' => 6, 'traits' => ['Barbarian', 'Divine', 'Necromancy', 'Rage'], 'prerequisites' => 'Spirit Instinct',
        'benefit' => 'While raging, a spirit shield protects you: each time you would take physical damage, roll 1d4; on a 1 the spirit fails and damage is normal, otherwise reduce damage by the roll.'],
      // Level 8 class feats
      ['id' => 'animal-rage', 'name' => 'Animal Rage', 'level' => 8, 'traits' => ['Barbarian', 'Concentrate', 'Polymorph', 'Primal', 'Rage', 'Transmutation'], 'prerequisites' => 'Animal Instinct',
        'benefit' => '[two-actions] Fully transform into your instinct animal (as a 4th-rank animal form). You gain the animal\'s unarmed attacks, speed, and senses. You can use your Rage action\'s effects while transformed. Duration: sustained or 1 minute.'],
      ['id' => 'spirits-wrath', 'name' => "Spirit's Wrath", 'level' => 8, 'traits' => ['Barbarian', 'Divine', 'Necromancy', 'Rage'], 'prerequisites' => 'Spirit Instinct',
        'benefit' => '[two-actions] Call a spirit to torment a foe. Target: one enemy within 30 feet. Effect: 4d8 negative or positive damage (your choice), Fortitude save vs class DC (half on success, double on critical failure). Once per rage.'],
      ['id' => 'giant-footprint', 'name' => 'Giant Footprint', 'level' => 8, 'traits' => ['Barbarian'], 'prerequisites' => 'Giant Instinct',
        'benefit' => 'While using an oversized weapon while raging, your reach increases by 5 feet. If you are Medium, your reach becomes 10 feet (or 15 feet with a reach weapon).'],
      ['id' => 'renewed-vigor', 'name' => 'Renewed Vigor', 'level' => 8, 'traits' => ['Barbarian', 'Concentrate', 'Rage'], 'prerequisites' => '',
        'benefit' => '[one-action] Gain temp HP = half your level + CON modifier (duration until rage ends). This replaces any existing temp HP granted by Rage.'],
      ['id' => 'share-the-pain', 'name' => 'Share the Pain', 'level' => 8, 'traits' => ['Barbarian', 'Concentrate', 'Rage'], 'prerequisites' => '',
        'benefit' => '[reaction] Trigger: hit by an enemy\'s melee Strike. The triggering attacker takes damage equal to your Rage melee damage bonus (bludgeoning, regardless of weapon type).'],
      ['id' => 'sudden-leap', 'name' => 'Sudden Leap', 'level' => 8, 'traits' => ['Barbarian', 'Flourish'], 'prerequisites' => '',
        'benefit' => '[two-actions] Leap (High Jump or Long Jump) and Strike at any point during the jump. If you jumped over an enemy, you can choose that enemy as the target. The leap does not provoke reactions.'],
      // Level 10 class feats
      ['id' => 'awesome-blow', 'name' => 'Awesome Blow', 'level' => 10, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => '[reaction] Trigger: you critically hit an enemy with a melee Strike while raging. The target must attempt a Fortitude save vs your class DC or be pushed 10 feet and knocked prone (critical failure: 20 feet and prone; success: only 5 feet).'],
      ['id' => 'giant-stature', 'name' => 'Giant Stature', 'level' => 10, 'traits' => ['Barbarian', 'Polymorph', 'Primal', 'Rage', 'Transmutation'], 'prerequisites' => 'Giant Instinct',
        'benefit' => 'While raging with an oversized weapon, your size becomes Large (increasing reach and space). Your oversized weapon grows with you.'],
      ['id' => 'knockback', 'name' => 'Knockback', 'level' => 10, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => '[one-action] After a successful melee Strike while raging, attempt a Shove against the same target as a free action (no MAP).'],
      ['id' => 'terrifying-howl', 'name' => 'Terrifying Howl', 'level' => 10, 'traits' => ['Barbarian', 'Auditory', 'Rage'], 'prerequisites' => 'Raging Intimidation',
        'benefit' => '[one-action] Attempt to Demoralize all enemies within 30 feet (single check; each enemy rolls separately). On a success, frightened 1 (frightened 2 on critical success).'],
      // Level 12 class feats
      ['id' => 'dragons-rage-wings', 'name' => "Dragon's Rage Wings", 'level' => 12, 'traits' => ['Barbarian', 'Morph', 'Primal', 'Rage', 'Transmutation'], 'prerequisites' => 'Dragon Instinct',
        'benefit' => 'While raging, sprout wings; gain fly speed equal to land speed. Wings retract when rage ends.'],
      ['id' => 'invulnerable-juggernaut', 'name' => 'Invulnerable Juggernaut', 'level' => 12, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => 'Juggernaut',
        'benefit' => 'While raging, gain 2 damage resistance (stacks with Raging Resistance) vs all physical damage types.'],
      ['id' => 'predator-instinct', 'name' => 'Predator Instinct', 'level' => 12, 'traits' => ['Barbarian'], 'prerequisites' => 'Animal Instinct',
        'benefit' => 'Your animal unarmed attacks deal 1d10 damage (upgrading from 1d6/1d4) and gain the Deadly d8 trait.'],
      ['id' => 'ravager', 'name' => 'Ravager', 'level' => 12, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => 'Critical hits while raging inflict the critical specialization effect of your weapon without needing to have the weapon group mastery. If you already qualify, you may apply an additional effect.'],
      // Level 14 class feats
      ['id' => 'come-and-get-me', 'name' => 'Come and Get Me', 'level' => 14, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => '[one-action] Until the start of your next turn, enemies that hit you are flat-footed to your next Strike; and when you Strike an enemy that hit you this way, you deal additional damage equal to your Rage melee bonus. You take a –2 AC penalty while this is active.'],
      ['id' => 'aura-of-fury', 'name' => 'Aura of Fury', 'level' => 14, 'traits' => ['Barbarian', 'Aura', 'Rage'], 'prerequisites' => '',
        'benefit' => 'While raging, allies within 10 feet gain a +1 status bonus to damage rolls (they need not be raging).'],
      ['id' => 'spirits-rage', 'name' => "Spirit's Rage", 'level' => 14, 'traits' => ['Barbarian', 'Divine', 'Necromancy', 'Rage'], 'prerequisites' => 'Spirit\'s Wrath',
        'benefit' => 'Spirit\'s Wrath loses the once-per-rage restriction and can be used multiple times per rage.'],
      ['id' => 'vengeful-strike', 'name' => 'Vengeful Strike', 'level' => 14, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => '[reaction] Trigger: ally within 60 feet is critically hit. Make a melee Strike against the triggering enemy if it is within your reach (MAP applies).'],
      // Level 16 class feats
      ['id' => 'whirlwind-strike', 'name' => 'Whirlwind Strike', 'level' => 16, 'traits' => ['Barbarian', 'Flourish', 'Open'], 'prerequisites' => '',
        'benefit' => '[three-actions] Make one melee Strike against every adjacent creature. Each counts as its own Strike for MAP. Apply the same damage roll to all targets struck.'],
      ['id' => 'collateral-damage', 'name' => 'Collateral Damage', 'level' => 16, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => 'When you deal damage with a melee Strike while raging, one adjacent creature other than the target takes the damage of your Rage melee bonus (bludgeoning).'],
      ['id' => 'great-cleave', 'name' => 'Great Cleave', 'level' => 16, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => 'Cleave',
        'benefit' => 'Cleave can trigger repeatedly: after using Cleave, if that Strike kills or critically hits a foe, you can use Cleave again against another adjacent foe (this can chain until you miss or there are no new adjacent foes).'],
      // Level 18 class feats
      ['id' => 'accurate-swing', 'name' => 'Accurate Swing', 'level' => 18, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => 'While raging, your Swipe attack gains the Sweep trait, and you gain a +1 circumstance bonus on Swipe attacks.'],
      ['id' => 'impaling-strike', 'name' => 'Impaling Strike', 'level' => 18, 'traits' => ['Barbarian', 'Rage'], 'prerequisites' => '',
        'benefit' => '[two-actions] Make a melee Strike. On a hit, impale the target: it is immobilized and takes 1d8 persistent bleed damage. The target can break free with a DC 20 Athletics check or Escape (it must break or pull the weapon free first). Counts as 2 attacks for MAP.'],
      // Level 20 class feats
      ['id' => 'awaken-the-inner-monolith', 'name' => 'Awaken the Inner Monolith', 'level' => 20, 'traits' => ['Barbarian', 'Polymorph', 'Primal', 'Rage', 'Transmutation'], 'prerequisites' => 'Giant Instinct',
        'benefit' => 'While raging with Giant Stature active, your size becomes Huge for the duration (increasing reach and space further). Your oversized weapon grows with you.'],
      ['id' => 'apex-of-fury', 'name' => 'Apex of Fury', 'level' => 20, 'traits' => ['Barbarian'], 'prerequisites' => '',
        'benefit' => 'You can use Rage an unlimited number of times per day. The 1-minute cooldown (if you still have it) is removed entirely.'],
      ['id' => 'true-beast', 'name' => 'True Beast', 'level' => 20, 'traits' => ['Barbarian', 'Polymorph', 'Primal', 'Rage', 'Transmutation'], 'prerequisites' => 'Animal Instinct',
        'benefit' => 'While raging, you can enter true beast form: full animal transformation (Medium or Large) with enhanced attacks. Your instinct unarmed attacks deal 2d6 base damage and gain the Deadly d10 trait.'],
    ],
    // ── Cleric Class Feats (PF2e CRB ch03) ────────────────────────────────────
    'cleric' => [
      // Level 1 class feats
      ['id' => 'healing-hands', 'name' => 'Healing Hands', 'level' => 1, 'traits' => ['Cleric'], 'prerequisites' => 'Healing Font',
        'benefit' => 'When you cast the heal spell using Divine Font slots or regular slots, the target regains additional HP equal to your level. On a 3-action cast (area heal), each target in the burst gains the bonus.'],
      ['id' => 'holy-castigation', 'name' => 'Holy Castigation', 'level' => 1, 'traits' => ['Cleric'], 'prerequisites' => 'Healing Font',
        'benefit' => 'Combine the power of positive energy with divine punishment. When you cast heal, the spell also deals 1d6 damage to any undead in its area (or to an undead target). This is not subject to the harm resistance undead normally have.'],
      ['id' => 'harming-hands', 'name' => 'Harming Hands', 'level' => 1, 'traits' => ['Cleric'], 'prerequisites' => 'Harmful Font',
        'benefit' => 'When you cast the harm spell using Divine Font slots or regular slots, it deals additional damage equal to your level. On a 3-action cast, each target in the burst takes the bonus damage.'],
      ['id' => 'deadly-simplicity', 'name' => 'Deadly Simplicity', 'level' => 1, 'traits' => ['Cleric'], 'prerequisites' => "deity's favored weapon is a simple weapon",
        'benefit' => "Your deity's favored weapon gains the deadly d6 trait (if it already has a deadly trait, increase the deadly die by one step: d6→d8→d10→d12)."],
      ['id' => 'domain-initiate', 'name' => 'Domain Initiate', 'level' => 1, 'traits' => ['Cleric'], 'prerequisites' => '',
        'benefit' => 'Select one domain from your deity\'s list that you don\'t already have a domain spell from. You gain the domain\'s initial domain spell as a focus spell, and your focus pool increases by 1 (max 3).'],
      ['id' => 'reach-spell-cleric', 'name' => 'Reach Spell', 'level' => 1, 'traits' => ['Cleric', 'Concentrate', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'If the next action is Cast a Spell with a range, increase that spell\'s range by 30 feet. Touch spells become 30-foot range.'],
      ['id' => 'widen-spell-cleric', 'name' => 'Widen Spell', 'level' => 1, 'traits' => ['Cleric', 'Manipulate', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'If the next action is Cast a Spell with a burst/cone/line area (no duration), add 5 ft to a burst radius ≥10 ft, or 5–10 ft to a cone/line.'],
      // Level 2 class feats
      ['id' => 'cantrip-expansion-cleric', 'name' => 'Cantrip Expansion', 'level' => 2, 'traits' => ['Cleric'], 'prerequisites' => '',
        'benefit' => 'Prepare two additional cantrips each day.'],
      ['id' => 'communal-healing', 'name' => 'Communal Healing', 'level' => 2, 'traits' => ['Cleric', 'Healing', 'Positive'], 'prerequisites' => 'Healing Font',
        'benefit' => 'When you cast heal targeting a single living creature (not yourself), you regain HP equal to the spell\'s lowest damage die (minimum 1d6 spell rank → 1d4 hp).'],
      ['id' => 'emblazon-armament', 'name' => 'Emblazon Armament', 'level' => 2, 'traits' => ['Cleric', 'Exploration'], 'prerequisites' => '',
        'benefit' => 'Spend 10 minutes to emblazon a symbol of your deity on a weapon or shield. The weapon gains the Holy or Unholy trait (matching your deity). The shield grants its bonus to saves vs. evil/good effects (per deity). One item at a time; new use suppresses old.'],
      ['id' => 'sap-life', 'name' => 'Sap Life', 'level' => 2, 'traits' => ['Cleric'], 'prerequisites' => 'Harmful Font',
        'benefit' => 'When you cast the harm spell and damage at least one creature, you regain HP equal to the spell\'s level.'],
      // Level 4 class feats
      ['id' => 'advanced-domain', 'name' => 'Advanced Domain', 'level' => 4, 'traits' => ['Cleric'], 'prerequisites' => 'Domain Initiate',
        'benefit' => 'Select a domain you have an initial domain spell for. Gain the advanced version of that domain spell as a focus spell. Your focus pool increases by 1 (max 3).'],
      ['id' => 'channel-smite', 'name' => 'Channel Smite', 'level' => 4, 'traits' => ['Cleric', 'Divine', 'Necromancy'], 'prerequisites' => 'Healing Font or Harmful Font',
        'benefit' => '[two-actions] Make a melee Strike. If it hits, expend a Divine Font slot to channel the spell through the attack. The target takes the spell\'s damage in addition to the weapon damage (no attack roll for the spell portion). Applies the higher of the weapon\'s or spell\'s save DC.'],
      ['id' => 'raise-symbol', 'name' => 'Raise Symbol', 'level' => 4, 'traits' => ['Cleric'], 'prerequisites' => '',
        'benefit' => '[one-action] Hold your religious symbol aloft. Gain a +2 circumstance bonus to spell attack rolls and saving throws against spells from your deity\'s opposed alignment until the start of your next turn.'],
      ['id' => 'steady-spellcasting-cleric', 'name' => 'Steady Spellcasting', 'level' => 4, 'traits' => ['Cleric'], 'prerequisites' => '',
        'benefit' => 'Roll DC 15 flat check when a reaction would disrupt a spell you are casting; on a success, the spell is not disrupted.'],
      // Level 6 class feats
      ['id' => 'divine-weapon', 'name' => 'Divine Weapon', 'level' => 6, 'traits' => ['Cleric'], 'prerequisites' => 'Warpriest doctrine',
        'benefit' => 'After casting a spell from your Divine Font, the next Strike with your deity\'s favored weapon before the start of your next turn deals 1d4 extra damage of a type matching the spell (positive→fire or radiant; negative→cold or void).'],
      ['id' => 'selective-energy', 'name' => 'Selective Energy', 'level' => 6, 'traits' => ['Cleric'], 'prerequisites' => 'Healing Font or Harmful Font',
        'benefit' => 'When you cast heal or harm as a burst, exclude a number of targets up to your Wisdom modifier (minimum 1). Those targets are unaffected by the spell.'],
      ['id' => 'versatile-font', 'name' => 'Versatile Font', 'level' => 6, 'traits' => ['Cleric'], 'prerequisites' => 'deity allows both heal and harm; Healing Font or Harmful Font',
        'benefit' => 'You can prepare both heal and harm spells using your Divine Font bonus slots. Half (rounded up) must match your default font type.'],
      // Level 8 class feats
      ['id' => 'align-armament', 'name' => 'Align Armament', 'level' => 8, 'traits' => ['Cleric', 'Divine', 'Evocation'], 'prerequisites' => '',
        'benefit' => '[one-action] Imbue one held weapon with your deity\'s alignment trait (holy or unholy) for 1 minute. The weapon deals 1d6 extra damage of that alignment type vs. creatures of the opposing alignment.'],
      ['id' => 'castigating-weapon', 'name' => 'Castigating Weapon', 'level' => 8, 'traits' => ['Cleric'], 'prerequisites' => 'Holy Castigation',
        'benefit' => 'When you hit an undead creature with your deity\'s favored weapon, it takes additional positive damage equal to your Wisdom modifier (minimum 1).'],
      ['id' => 'heroic-recovery', 'name' => 'Heroic Recovery', 'level' => 8, 'traits' => ['Cleric', 'Healing', 'Positive'], 'prerequisites' => 'Healing Font',
        'benefit' => 'When you cast a heal spell of 3rd level or higher on a creature at 0 HP, it can attempt a recovery check as a free action before standing up from unconscious.'],
      // Level 10 class feats
      ['id' => 'replenishing-strike', 'name' => 'Replenishing Strike', 'level' => 10, 'traits' => ['Cleric'], 'prerequisites' => 'Warpriest doctrine',
        'benefit' => 'When you kill an enemy with a melee Strike while your Divine Font is active, regain 1 Divine Font slot (max 1 per day total). This ability recharges at daily preparations.'],
      ['id' => 'shared-replenishment', 'name' => 'Shared Replenishment', 'level' => 10, 'traits' => ['Cleric', 'Healing'], 'prerequisites' => 'Communal Healing',
        'benefit' => 'When Communal Healing triggers, the healing passes to the ally you healed, not just to yourself. Your ally regains the additional HP instead.'],
      // Level 12 class feats
      ['id' => 'divine-rebuttal', 'name' => 'Divine Rebuttal', 'level' => 12, 'traits' => ['Cleric'], 'prerequisites' => '',
        'benefit' => '[reaction] Trigger: you critically succeed on a saving throw against a magical effect. Counteract the triggering spell as a free action (your divine spell DC vs. the spell\'s DC). Frequency: once per 10 minutes.'],
      ['id' => 'echoing-channel', 'name' => 'Echoing Channel', 'level' => 12, 'traits' => ['Cleric', 'Metamagic'], 'prerequisites' => 'Channel Smite',
        'benefit' => 'When you use Channel Smite, create a secondary 5-foot burst centered on the target that deals half the spell\'s damage to all creatures in the burst (basic save vs. your divine DC).'],
      // Level 14 class feats
      ['id' => 'emblazon-energy', 'name' => 'Emblazon Energy', 'level' => 14, 'traits' => ['Cleric'], 'prerequisites' => 'Emblazon Armament',
        'benefit' => 'Your emblazoned weapon also deals 1d4 persistent fire (Holy) or void (Unholy) damage on a critical hit, in addition to its normal effects.'],
      ['id' => 'use-elixir', 'name' => 'Use Elixir', 'level' => 14, 'traits' => ['Cleric', 'Manipulate'], 'prerequisites' => '',
        'benefit' => '[one-action] Use a held potion or elixir on a willing adjacent creature as a 1-action Interact instead of the normal 2-action process.'],
      // Level 16 class feats
      ['id' => 'avatar-s-audience', 'name' => "Avatar's Audience", 'level' => 16, 'traits' => ['Cleric'], 'prerequisites' => '',
        'benefit' => 'Once per day, spend 1 minute in prayer to receive a brief divine vision from your deity equivalent to contact other plane (automatic success; no save required; deity can answer up to 6 yes/no questions).'],
      ['id' => 'extended-channel', 'name' => 'Extended Channel', 'level' => 16, 'traits' => ['Cleric', 'Metamagic'], 'prerequisites' => 'Healing Font or Harmful Font',
        'benefit' => 'When casting heal or harm using a 3-action version (burst), the burst radius increases from 30 to 60 feet.'],
      // Level 18 class feats
      ['id' => 'swift-banishment', 'name' => 'Swift Banishment', 'level' => 18, 'traits' => ['Cleric'], 'prerequisites' => '',
        'benefit' => '[free action] Trigger: you critically hit a creature with a Strike. You can cast a prepared banishment spell targeting the creature as a free action; expend a spell slot of the appropriate level.'],
      // Level 20 class feats
      ['id' => 'avatar', 'name' => 'Avatar', 'level' => 20, 'traits' => ['Cleric', 'Divine', 'Morph', 'Transmutation'], 'prerequisites' => '',
        'benefit' => 'Spend 1 Focus Point to transform into an avatar of your deity for 1 minute. You grow to Large size, sprout divine wings (fly speed 60 ft), gain a +2 status bonus to AC, and gain access to two divine strikes aligned with your deity. This uses all your remaining Focus Points when activated. Frequency: once per day.'],
      ['id' => 'miracle', 'name' => 'Miracle', 'level' => 20, 'traits' => ['Cleric'], 'prerequisites' => '',
        'benefit' => 'Once per day, petition your deity to duplicate the effects of any divine spell of 9th rank or lower (even one you haven\'t prepared) without expending a spell slot. Your deity grants the miracle if it aligns with their portfolio; otherwise the request fails harmlessly.'],
    ],
    // ── Druid Class Feats (PF2e CRB ch03) ────────────────────────────────────
    'druid' => [
      // Level 1 class feats
      ['id' => 'animal-companion-druid', 'name' => 'Animal Companion', 'level' => 1, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'You gain the service of a young animal companion. See the animal companions rules. Animal Order druids receive this feat for free at level 1.'],
      ['id' => 'leshy-familiar-druid', 'name' => 'Leshy Familiar', 'level' => 1, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'You gain a leshy as a familiar with the standard familiar rules. Leaf Order druids receive this for free. A leshy familiar can regain the plant trait and gains +1 Hit Point per your level.'],
      ['id' => 'reach-spell-druid', 'name' => 'Reach Spell', 'level' => 1, 'traits' => ['Concentrate', 'Druid', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'If the next action you use is to Cast a Spell that has a range, increase that spell\'s range by 30 feet. If the spell has a range of touch, it gains a range of 30 feet.'],
      ['id' => 'widen-spell-druid', 'name' => 'Widen Spell', 'level' => 1, 'traits' => ['Druid', 'Manipulate', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'If the next action you use is to Cast a Spell with a burst/cone/line area, increase the area by 5 feet (burst radius ≥ 10 ft) or 5–10 feet (cone/line).'],
      ['id' => 'order-explorer', 'name' => 'Order Explorer', 'level' => 1, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'You join a second druidic order, gaining access to its 1st-level order feats. You gain the Focus Point(s) of that order but do not gain its order spell. Violating that order\'s anathema removes its feats but not your main primal connection.'],
      ['id' => 'storm-born', 'name' => 'Storm Born', 'level' => 1, 'traits' => ['Druid'], 'prerequisites' => 'Storm Order',
        'benefit' => 'You don\'t take penalties from natural weather conditions and are not buffeted or blinded by wind. Creatures don\'t gain circumstance bonuses to AC against your ranged attacks in weather conditions.'],
      ['id' => 'wild-shape-druid', 'name' => 'Wild Shape', 'level' => 1, 'traits' => ['Druid'], 'prerequisites' => 'Wild Order',
        'benefit' => 'You gain the wild shape order spell. Wild Order druids gain +1 Focus Point and can cast wild shape once per hour without expending a spell slot.'],
      // Level 2 class feats
      ['id' => 'familiar-druid', 'name' => 'Familiar', 'level' => 2, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'You gain a familiar using the standard familiar rules.'],
      ['id' => 'goodberry', 'name' => 'Goodberry', 'level' => 2, 'traits' => ['Druid'], 'prerequisites' => 'Leaf Order',
        'benefit' => 'You gain the goodberry order spell. You can call upon the bounty of nature to create a magical berry that restores vitality and can sustain a creature.'],
      ['id' => 'heal-animal', 'name' => 'Heal Animal', 'level' => 2, 'traits' => ['Druid'], 'prerequisites' => 'Animal Order',
        'benefit' => 'You gain the heal animal order spell, healing your animal companion or other animals with focused primal energy.'],
      ['id' => 'tempest-surge', 'name' => 'Tempest Surge', 'level' => 2, 'traits' => ['Druid'], 'prerequisites' => 'Storm Order',
        'benefit' => 'You gain the tempest surge order spell; surround a foe with a tiny storm that buffets and crackles with lightning.'],
      ['id' => 'steady-spellcasting-druid', 'name' => 'Steady Spellcasting', 'level' => 2, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'If a reaction would disrupt your spellcasting, attempt a DC 15 flat check. On a success the spell is not disrupted.'],
      // Level 4 class feats
      ['id' => 'call-of-the-wild', 'name' => 'Call of the Wild', 'level' => 4, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'You can spend 10 minutes to call a creature with the animal, elemental, or plant trait to serve you for 24 hours (as summon animal). The creature obeys commands and departs after the duration.'],
      ['id' => 'enhanced-familiar-druid', 'name' => 'Enhanced Familiar', 'level' => 4, 'traits' => ['Druid'], 'prerequisites' => 'A familiar',
        'benefit' => 'You infuse your familiar with more primal energy. Your familiar gains 2 additional familiar abilities.'],
      ['id' => 'ferocious-shape', 'name' => 'Ferocious Shape', 'level' => 4, 'traits' => ['Druid'], 'prerequisites' => 'Wild Shape',
        'benefit' => 'You can take the form of a Large animal. Your wild shape forms include Large forms such as tigers, bears, and dire wolves.'],
      ['id' => 'soaring-shape', 'name' => 'Soaring Shape', 'level' => 4, 'traits' => ['Druid'], 'prerequisites' => 'Wild Shape',
        'benefit' => 'You gain the ability to take winged forms, granting a fly speed. Your wild shape forms now include birds, bats, and pterosaurs.'],
      ['id' => 'wind-caller', 'name' => 'Wind Caller', 'level' => 4, 'traits' => ['Druid'], 'prerequisites' => 'Storm Order',
        'benefit' => 'You gain the stormwind flight order spell; conjure winds to soar through the air.'],
      // Level 6 class feats
      ['id' => 'current-spell', 'name' => 'Current Spell', 'level' => 6, 'traits' => ['Druid', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'If the next action you take is to Cast a Spell with an electricity or cold trait, increase the spell\'s range by 30 feet; if the spell has a range of touch, it gains a range of 30 feet.'],
      ['id' => 'green-empathy', 'name' => 'Green Empathy', 'level' => 6, 'traits' => ['Druid'], 'prerequisites' => 'Leaf Order',
        'benefit' => 'You can use Wild Empathy on plant creatures as well as animals. Mindless plants are immune.'],
      ['id' => 'insect-shape', 'name' => 'Insect Shape', 'level' => 6, 'traits' => ['Druid'], 'prerequisites' => 'Wild Shape',
        'benefit' => 'You can take Tiny insect forms. Your wild shape forms now include ants, scorpions, spiders, and similar Tiny vermin.'],
      ['id' => 'mature-animal-companion-druid', 'name' => 'Mature Animal Companion', 'level' => 6, 'traits' => ['Druid'], 'prerequisites' => 'Animal Companion',
        'benefit' => 'Your animal companion grows up, gaining the mature template.'],
      ['id' => 'storm-retribution', 'name' => 'Storm Retribution', 'level' => 6, 'traits' => ['Druid'], 'prerequisites' => 'Storm Order, Tempest Surge',
        'benefit' => 'Trigger: a creature deals damage to you with a melee attack. Use tempest surge against the creature as a reaction, expending 1 Focus Point.'],
      // Level 8 class feats
      ['id' => 'aerial-form', 'name' => 'Aerial Form', 'level' => 8, 'traits' => ['Druid'], 'prerequisites' => 'Soaring Shape',
        'benefit' => 'Your aerial wild shape forms are more powerful. You gain an additional aerial form with improved statistics and speed.'],
      ['id' => 'deadly-simplicity-druid', 'name' => 'Timeless Nature', 'level' => 8, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'Nature ages you more slowly. You no longer take aging penalties to your ability scores and can\'t die of old age.'],
      ['id' => 'thousand-faces', 'name' => 'Thousand Faces', 'level' => 8, 'traits' => ['Druid'], 'prerequisites' => 'Wild Shape',
        'benefit' => 'You can use wild shape to take the form of any Small or Medium humanoid in addition to your animal forms.'],
      ['id' => 'woodland-stride', 'name' => 'Woodland Stride', 'level' => 8, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'You move through undergrowth and natural difficult terrain without any penalty to your Speed and don\'t trigger hazards from natural plants.'],
      // Level 10 class feats
      ['id' => 'overwhelming-energy-druid', 'name' => 'Overwhelming Energy', 'level' => 10, 'traits' => ['Druid', 'Metamagic'], 'prerequisites' => '',
        'benefit' => 'Your primal energy overwhelms resistances. If the next action you take is to Cast a Spell that deals acid, cold, electricity, fire, or sonic damage, the spell ignores up to 10 points of resistance to its damage type.'],
      ['id' => 'plant-shape', 'name' => 'Plant Shape', 'level' => 10, 'traits' => ['Druid'], 'prerequisites' => 'Wild Shape',
        'benefit' => 'You can take the form of plant creatures when using wild shape. You can transform into any small or medium plant creature.'],
      ['id' => 'primal-focus', 'name' => 'Primal Focus', 'level' => 10, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'You can refocus twice in a single day (normally you can only refocus once to restore 1 Focus Point). Each refocus still restores only 1 Focus Point.'],
      ['id' => 'specialized-companion-druid', 'name' => 'Specialized Companion', 'level' => 10, 'traits' => ['Druid'], 'prerequisites' => 'Mature Animal Companion',
        'benefit' => 'Your animal companion gains one specialization from: bully, defender, racer, scout, or tracker.'],
      // Level 12 class feats
      ['id' => 'elemental-shape', 'name' => 'Elemental Shape', 'level' => 12, 'traits' => ['Druid'], 'prerequisites' => 'Wild Shape',
        'benefit' => 'You can take the form of elemental beings. You can transform into Small, Medium, or Large earth, fire, air, or water elementals using wild shape.'],
      ['id' => 'pristine-weapon', 'name' => 'Pristine Weapon', 'level' => 12, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'The weapons you wield are treated as cold iron and silver for the purposes of overcoming damage resistance, as if they had those material properties.'],
      ['id' => 'storm-order-resilience', 'name' => 'Storm Order Resilience', 'level' => 12, 'traits' => ['Druid'], 'prerequisites' => 'Storm Order',
        'benefit' => 'You gain resistance 10 to electricity. You gain the swim speed 30 ft if you don\'t already have it.'],
      // Level 14 class feats
      ['id' => 'dragon-shape', 'name' => 'Dragon Shape', 'level' => 14, 'traits' => ['Druid'], 'prerequisites' => 'Elemental Shape or Ferocious Shape',
        'benefit' => 'You can take the form of a dragon using wild shape. You transform into a Large dragon gaining a powerful bite and claws, breath weapon, and flight speed.'],
      ['id' => 'true-shapeshifter', 'name' => 'True Shapeshifter', 'level' => 14, 'traits' => ['Concentrate', 'Druid'], 'prerequisites' => 'Wild Shape, Thousand Faces',
        'benefit' => 'Once per day as a single action, you can change into a different wild shape form without needing to dismiss and re-cast the spell.'],
      // Level 16 class feats
      ['id' => 'monstrosity-shape', 'name' => 'Monstrosity Shape', 'level' => 16, 'traits' => ['Druid'], 'prerequisites' => 'Wild Shape',
        'benefit' => 'You can take the forms of legendary creatures. You can transform into a Gargantuan form, gaining immense size and power.'],
      ['id' => 'primal-wellspring', 'name' => 'Primal Wellspring', 'level' => 16, 'traits' => ['Druid'], 'prerequisites' => 'Primal Focus',
        'benefit' => 'You can refocus three times per day. Each refocus restores 1 Focus Point.'],
      // Level 18 class feats
      ['id' => 'invoke-disaster', 'name' => 'Invoke Disaster', 'level' => 18, 'traits' => ['Druid'], 'prerequisites' => 'Storm Order',
        'benefit' => 'You gain the invoke disaster order spell. Call down the full fury of a natural disaster on your foes.'],
      ['id' => 'perfect-form-control', 'name' => 'Perfect Form Control', 'level' => 18, 'traits' => ['Druid'], 'prerequisites' => 'Wild Shape, Wisdom +4 modifier',
        'benefit' => 'When using wild shape, you retain the ability to cast spells if the form allows it. You ignore the –2 spell level penalty from metamagic applied to wild shape.'],
      // Level 20 class feats
      ['id' => 'natures-aegis', 'name' => "Nature's Aegis", 'level' => 20, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'The natural world protects you. You gain regeneration 5 (deactivated by fire or acid). Increase your resistance to physical damage from natural sources (animals, plants, elementals) by 10.'],
      ['id' => 'leyline-conduit', 'name' => 'Leyline Conduit', 'level' => 20, 'traits' => ['Druid'], 'prerequisites' => '',
        'benefit' => 'Once per day, you can attune to nearby ley lines. For 10 minutes you can cast any primal spell you have prepared as if you had one additional spell slot at the highest spell level you can cast.'],
    ],
    'sorcerer' => [
      // Level 1 class feats
      ['id' => 'dangerous-sorcery', 'name' => 'Dangerous Sorcery', 'level' => 1, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'Your legacy of magical power grants you great destructive force. When you Cast a Spell from your spell slots, if the spell deals damage and doesn\'t have a duration, add a bonus to the damage equal to the spell\'s rank.'],
      ['id' => 'familiar-sorcerer', 'name' => 'Familiar', 'level' => 1, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'You make a pact with a creature that serves you and assists your spellcasting. You gain a familiar.'],
      ['id' => 'reach-spell-sorcerer', 'name' => 'Reach Spell', 'level' => 1, 'traits' => ['Concentrate', 'Metamagic', 'Sorcerer'], 'prerequisites' => '',
        'benefit' => 'If the next action you use is to Cast a Spell that has a range, increase that spell\'s range by 30 feet. As is standard for increasing spell ranges, if the spell normally has a range of touch, you extend its range to 30 feet.'],
      ['id' => 'widen-spell-sorcerer', 'name' => 'Widen Spell', 'level' => 1, 'traits' => ['Manipulate', 'Metamagic', 'Sorcerer'], 'prerequisites' => '',
        'benefit' => 'If the next action you use is to Cast a Spell that has an area of a burst, cone, or line and doesn\'t have a duration, increase the area of that spell. Add 5 feet to the radius of a burst (≥ 10 ft radius) or 5–10 feet to the length of a cone or line.'],
      // Level 2 class feats
      ['id' => 'cantrip-expansion-sorcerer', 'name' => 'Cantrip Expansion', 'level' => 2, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'A greater understanding of your magic broadens your range of simple spells. Add 2 additional cantrips to your spell repertoire from your bloodline\'s spell list.'],
      ['id' => 'enhanced-familiar-sorcerer', 'name' => 'Enhanced Familiar', 'level' => 2, 'traits' => ['Sorcerer'], 'prerequisites' => 'Familiar',
        'benefit' => 'You infuse your familiar with additional magical energy. Your familiar gains 2 additional familiar abilities.'],
      ['id' => 'steady-spellcasting-sorcerer', 'name' => 'Steady Spellcasting', 'level' => 2, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'If a reaction would disrupt your spellcasting action, attempt a DC 15 flat check. On a success, the action is not disrupted.'],
      // Level 4 class feats
      ['id' => 'arcane-evolution', 'name' => 'Arcane Evolution', 'level' => 4, 'traits' => ['Sorcerer'], 'prerequisites' => 'Arcane bloodline',
        'benefit' => 'You have adapted your bloodline magic to function as an arcane tradition. You gain one additional spell in your repertoire of any level you can cast (chosen from the arcane list). Each time you gain a spell slot of a new rank, you add one arcane spell of that rank to your repertoire.'],
      ['id' => 'bespell-weapon', 'name' => 'Bespell Weapon', 'level' => 4, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'After you use an action to Cast a Spell (not a cantrip), the next Strike you make before the end of your turn deals an extra 1d6 damage of a type matching the spell\'s school. Evocation: force; Necromancy: negative; Transmutation: your choice of acid/cold/electricity/fire/sonic; other schools: force.'],
      ['id' => 'crossblooded-evolution', 'name' => 'Crossblooded Evolution', 'level' => 4, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'You add one spell from a bloodline other than your own to your spell repertoire. This spell must be on your bloodline\'s tradition\'s spell list. You don\'t gain the other bloodline\'s blood magic or granted spells; you gain only this one spell.'],
      // Level 6 class feats
      ['id' => 'bloodline-breadth', 'name' => 'Bloodline Breadth', 'level' => 6, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'Your magical heritage encompasses an even wider range of bloodline spells. Add 1 spell of each level you can cast from your bloodline\'s granted spell list to your spell repertoire (this adds 1 spell per spell rank, not one total).'],
      ['id' => 'instinctive-obfuscation', 'name' => 'Instinctive Obfuscation', 'level' => 6, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'As a reaction (trigger: a creature targets you with a spell), you automatically attempt to Misdirect the spell toward a different target within range, using Deception against the caster\'s Perception DC.'],
      // Level 8 class feats
      ['id' => 'greater-bloodline', 'name' => 'Greater Bloodline', 'level' => 8, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'Your bloodline grows even more powerful. You gain an additional bloodline spell of the highest rank you can currently cast and add it to your repertoire; this spell gains the blood magic benefit whenever you cast it.'],
      // Level 10 class feats
      ['id' => 'overwhelming-energy', 'name' => 'Overwhelming Energy', 'level' => 10, 'traits' => ['Manipulate', 'Metamagic', 'Sorcerer'], 'prerequisites' => '',
        'benefit' => 'Your primal power overwhelms resistances. If the next action you take is to Cast a Spell that deals acid, cold, electricity, fire, or sonic damage, the spell ignores up to 10 points of resistance to its damage type.'],
      // Level 12 class feats
      ['id' => 'quickened-casting-sorcerer', 'name' => 'Quickened Casting', 'level' => 12, 'traits' => ['Concentrate', 'Metamagic', 'Sorcerer'], 'prerequisites' => '',
        'benefit' => 'Once per day, if your next action is to Cast a Spell of 3rd level or lower, reduce the number of actions to cast it by 1 (minimum 1 action). You can\'t use this with a spell that already has a reduced casting time.'],
      // Level 14 class feats
      ['id' => 'greater-mental-evolution', 'name' => 'Greater Mental Evolution', 'level' => 14, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'You gain one 6th- or lower-level mental spell from any tradition in your spell repertoire. You can cast this spell once per day as a bloodline spell, using your bloodline tradition.'],
      // Level 16 class feats
      ['id' => 'bloodline-resistance', 'name' => 'Bloodline Resistance', 'level' => 16, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'Your bloodline magic protects your mind and body. You gain resistance 10 to the damage type associated with your bloodline\'s blood magic effect.'],
      // Level 18 class feats
      ['id' => 'true-blood', 'name' => 'True Blood', 'level' => 18, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'Your bloodline magic has reached its full potential. When you cast a bloodline spell, the blood magic effect automatically triggers and can apply both to you and to the spell\'s target simultaneously (rather than choosing one).'],
      // Level 20 class feats
      ['id' => 'bloodline-conduit', 'name' => 'Bloodline Conduit', 'level' => 20, 'traits' => ['Sorcerer'], 'prerequisites' => '',
        'benefit' => 'Once per day, you can channel raw bloodline power directly. Gain 1 additional 10th-level spell slot. You can use this slot to heighten any spell in your repertoire to 10th level; you don\'t need a 10th-level version of that spell.'],
    ],
  ];

  public const GENERAL_FEATS = [
    ['id' => 'adopted-ancestry', 'name' => 'Adopted Ancestry', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'benefit' => 'You were raised by or have deep ties to an ancestry other than your own. Choose a common ancestry. You can select ancestry feats from that ancestry as if it were your own.'],
    ['id' => 'armor-proficiency', 'name' => 'Armor Proficiency', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'repeatable' => TRUE, 'repeatable_max' => 3,
      'benefit' => 'You become trained in light armor. If you were already trained in light armor, you become trained in medium armor. If you were trained in both, you become trained in heavy armor.'],
    ['id' => 'breath-control', 'name' => 'Breath Control', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'benefit' => 'You have incredible breath control. You can hold your breath for 25× as long as usual (typically 25 minutes). You gain a +1 circumstance bonus to saving throws against inhaled threats.'],
    ['id' => 'canny-acumen', 'name' => 'Canny Acumen', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'benefit' => 'Your avoidance or observation is beyond the norm. Choose Fortitude saves, Reflex saves, Will saves, or Perception. You become an expert in your choice.'],
    ['id' => 'diehard', 'name' => 'Diehard', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'benefit' => 'It takes more to kill you than most. You die from the dying condition at dying 5, rather than dying 4.'],
    ['id' => 'fast-recovery', 'name' => 'Fast Recovery', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => 'Constitution 14',
      'benefit' => 'Your body quickly recovers from maladies. You regain twice as many Hit Points from resting. Each time you succeed at a Fortitude save against an ongoing disease or poison, reduce its stage by 2 instead of 1.'],
    ['id' => 'feather-step', 'name' => 'Feather Step', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => 'Dexterity 14',
      'benefit' => 'You step carefully and nimbly. You can Step into difficult terrain.'],
    ['id' => 'fleet', 'name' => 'Fleet', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'benefit' => 'You move more quickly on foot. Your Speed increases by 5 feet.'],
    ['id' => 'incredible-initiative', 'name' => 'Incredible Initiative', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'benefit' => 'You react more quickly than others can. You gain a +2 circumstance bonus to initiative rolls.'],
    ['id' => 'ride', 'name' => 'Ride', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'benefit' => 'When you Command an Animal mount to move, you automatically succeed instead of making a check. You do not take the -2 circumstance penalty to attacks while mounted.'],
    ['id' => 'shield-block', 'name' => 'Shield Block', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'benefit' => 'You snap your shield in place to ward off a blow. Your shield prevents you from taking an amount of damage equal to the shield\'s Hardness. Both you and the shield take any remaining damage.'],
    ['id' => 'toughness', 'name' => 'Toughness', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'benefit' => 'You can withstand more punishment than most. Increase your maximum Hit Points by your level. The DC of recovery checks is equal to 9 + your dying condition value.'],
    ['id' => 'weapon-proficiency', 'name' => 'Weapon Proficiency', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'repeatable' => TRUE, 'repeatable_max' => 3,
      'benefit' => 'You become trained in all simple weapons. If you were already trained in simple weapons, you become trained in all martial weapons. If you were trained in both, choose one advanced weapon to become trained in.'],
    // ── APG General Feats ────────────────────────────────────────────────────
    ['id' => 'hireling-manager', 'name' => 'Hireling Manager', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'source_book' => 'apg',
      'benefit' => 'You are skilled at leading underlings. Your hirelings gain a +2 circumstance bonus to all skill checks they make while working for you.'],
    ['id' => 'improvised-repair', 'name' => 'Improvised Repair', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'source_book' => 'apg',
      'actions' => 3,
      'benefit' => 'You quickly patch a broken non-magical item so it can be used. The item functions as a shoddy version of itself until it takes damage again. This repair lasts only until the item is damaged; the shoddy state is distinct (functional but fragile, imposing the standard shoddy item penalties).'],
    ['id' => 'keen-follower', 'name' => 'Keen Follower', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'source_book' => 'apg',
      'benefit' => 'You are particularly good at following more skilled allies. When you use Follow the Expert, if your ally is an expert in the skill you are following, the circumstance bonus you gain increases to +3. If they are a master, it increases to +4.'],
    ['id' => 'pick-up-the-pace', 'name' => 'Pick Up the Pace', 'level' => 3, 'traits' => ['General'],
      'prerequisites' => 'Constitution 14',
      'source_book' => 'apg',
      'benefit' => 'You can keep up a grueling pace for longer. You can Hustle for an additional 20 minutes before you must rest. The total duration is capped at the maximum solo Hustle duration of the member with the highest Constitution modifier.'],
    ['id' => 'prescient-planner', 'name' => 'Prescient Planner', 'level' => 3, 'traits' => ['General'],
      'prerequisites' => '',
      'source_book' => 'apg',
      'benefit' => 'You always seem to have exactly what you need. Once per shopping opportunity, you can retroactively declare you purchased an adventuring gear item before your adventure. The item must be: common rarity, level ≤ half your character level, within encumbrance limits, and not a weapon, armor, alchemical, or magic item. You must pay the listed price.'],
    ['id' => 'skitter', 'name' => 'Skitter', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'source_book' => 'apg',
      'benefit' => 'You scurry along the ground at surprising speed. You can Crawl at up to half your Speed (instead of the default 5 feet for Crawling).'],
    ['id' => 'thorough-search', 'name' => 'Thorough Search', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'source_book' => 'apg',
      'benefit' => 'You take more care when you Search. If you take double the normal time to Search an area, you gain a +2 circumstance bonus to your Seek checks.'],
    ['id' => 'prescient-consumable', 'name' => 'Prescient Consumable', 'level' => 7, 'traits' => ['General'],
      'prerequisites' => 'Prescient Planner',
      'source_book' => 'apg',
      'benefit' => 'Your uncanny preparation extends to consumables. You can use Prescient Planner to retroactively declare you purchased a consumable item, following the same constraints (common rarity, level ≤ half character level, within encumbrance, pay the price).'],
    ['id' => 'supertaster', 'name' => 'Supertaster', 'level' => 1, 'traits' => ['General'],
      'prerequisites' => '',
      'source_book' => 'apg',
      'benefit' => 'Your refined palate detects contamination. When you eat or drink something near a poison, the GM makes a secret Perception check for you. On a success you notice something is wrong without identifying the specific poison. You also gain a +2 circumstance bonus to Recall Knowledge checks when taste is a relevant factor (GM discretion).'],
    ['id' => 'a-home-in-every-port', 'name' => 'A Home in Every Port', 'level' => 1, 'traits' => ['General', 'Downtime'],
      'prerequisites' => '',
      'source_book' => 'apg',
      'benefit' => 'You have contacts everywhere. When you spend a day of downtime in a settlement, you can secure comfortable lodging for yourself and up to 6 additional characters (7 total) at no cost for up to 24 hours.'],
    ['id' => 'caravan-leader', 'name' => 'Caravan Leader', 'level' => 7, 'traits' => ['General'],
      'prerequisites' => 'Pick Up the Pace',
      'source_book' => 'apg',
      'benefit' => 'You can push an entire group as hard as you push yourself. When you use the Hustle exploration activity, all members of your group can Hustle for the same duration as the member with the longest solo Hustle limit, plus an additional 20 minutes.'],
    ['id' => 'incredible-scout', 'name' => 'Incredible Scout', 'level' => 7, 'traits' => ['General'],
      'prerequisites' => '',
      'source_book' => 'apg',
      'benefit' => 'You are an exceptional pathfinder. When you use the Scout exploration activity, the initiative bonus you provide to your allies increases from +1 to +2.'],
    ['id' => 'true-perception', 'name' => 'True Perception', 'level' => 19, 'traits' => ['General'],
      'prerequisites' => 'Legendary in Perception',
      'source_book' => 'apg',
      'benefit' => 'You have the powerful ability to perceive true reality. You constantly have the effects of true seeing, using your Perception modifier for the counteract check when relevant.'],
  ];

  public const SKILL_FEATS = [
    ['id' => 'assurance', 'name' => 'Assurance', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Any',
      'assurance_per_skill' => TRUE,
      'benefit' => 'You can forgo rolling a skill check to instead receive a result of 10 + your proficiency bonus (don\'t apply any other modifiers). Choose a skill you are trained in when you select this feat.'],
    ['id' => 'bargain-hunter', 'name' => 'Bargain Hunter', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Diplomacy',
      'benefit' => 'You can use Diplomacy to Earn Income by wheeling and dealing. When in a settlement, you spend 1 extra day of downtime to haggle and get a 10% discount on an item.'],
    ['id' => 'cat-fall', 'name' => 'Cat Fall', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Acrobatics',
      'benefit' => 'Your catlike reflexes allow you to treat falls shorter by 10 feet. If you are an expert in Acrobatics, treat them as 25 feet shorter; master, 50 feet shorter.'],
    ['id' => 'charming-liar', 'name' => 'Charming Liar', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Deception',
      'benefit' => 'Your charm makes your lies more convincing. When you successfully Lie, the target\'s attitude toward you improves by one step as if you had used Diplomacy to Make an Impression.'],
    ['id' => 'combat-climber', 'name' => 'Combat Climber', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Athletics',
      'benefit' => 'Your climbing skills prepare you for combat. You don\'t need a free hand to Climb, and you aren\'t flat-footed while Climbing.'],
    ['id' => 'courtly-graces', 'name' => 'Courtly Graces', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Society',
      'benefit' => 'You were raised among the nobility or studied court etiquette. You can use Society to Make an Impression on a noble and to Gather Information in a court setting.'],
    ['id' => 'experienced-smuggler', 'name' => 'Experienced Smuggler', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Stealth',
      'benefit' => 'You know just how to hide your contraband. When Concealing an Object, your Stealth DC is increased by 2. When the GM rolls your Stealth check, they use a secret check.'],
    ['id' => 'experienced-tracker', 'name' => 'Experienced Tracker', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Survival',
      'benefit' => 'Tracking is second nature to you. You can track while moving at full Speed, and you don\'t need to attempt a new check every hour while tracking.'],
    ['id' => 'fascinating-performance', 'name' => 'Fascinating Performance', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Performance',
      'benefit' => 'When you Perform, compare your result to the Will DC of one observer. If you succeed, the target is fascinated for 1 round. This is an emotion and mental effect.'],
    ['id' => 'forager', 'name' => 'Forager', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Survival',
      'benefit' => 'You know how to provide for yourself in the wild. You can use Survival to Subsist and find food in the wild, providing for up to 4 more creatures.'],
    ['id' => 'group-impression', 'name' => 'Group Impression', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Diplomacy',
      'benefit' => 'When you Make an Impression, you can compare your Diplomacy check result to the Will DCs of up to 4 targets instead of 1. It takes you 1 minute to Make an Impression on this many people.'],
    ['id' => 'hefty-hauler', 'name' => 'Hefty Hauler', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Athletics',
      'benefit' => 'You can carry more than most. Increase your maximum and encumbered Bulk limits by 2.'],
    ['id' => 'hobnobber', 'name' => 'Hobnobber', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Diplomacy',
      'benefit' => 'You are skilled at learning information through conversation. Gathering Information normally takes about half a day; you can do it in about 2 hours. If you are an expert or better, you can do it even faster.'],
    ['id' => 'intimidating-glare', 'name' => 'Intimidating Glare', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Intimidation',
      'benefit' => 'You can Demoralize with a mere glare. When Demoralizing, you can target a creature that doesn\'t share a language with you or that can\'t hear you. You do not take the -4 circumstance penalty for not sharing a language.'],
    ['id' => 'lengthy-diversion', 'name' => 'Lengthy Diversion', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Deception',
      'benefit' => 'When you Create a Diversion, you continue to remain hidden after the end of your turn. This lasts for 1 minute or until you do anything except Step or use the Hide or the Sneak action.'],
    ['id' => 'lie-to-me', 'name' => 'Lie to Me', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Deception',
      'benefit' => 'You can use Deception instead of Perception to detect someone\'s dishonesty. Your Deception DC is used as the DC for the check.'],
    ['id' => 'multilingual', 'name' => 'Multilingual', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Society',
      'benefit' => 'You easily pick up new languages. You learn two new languages of your choice. You must be trained in Society.'],
    ['id' => 'natural-medicine', 'name' => 'Natural Medicine', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Nature',
      'benefit' => 'You can apply natural remedies to heal. You can use Nature instead of Medicine to Treat Wounds in wilderness environments. If you are in wilderness and using fresh ingredients, you gain a +2 circumstance bonus.'],
    ['id' => 'oddity-identification', 'name' => 'Oddity Identification', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Occultism',
      'benefit' => 'You have a sense for the bizarre. You gain a +2 circumstance bonus to Occultism checks to Identify Magic with the mental, possession, prediction, or scrying traits.'],
    ['id' => 'pickpocket', 'name' => 'Pickpocket', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Thievery',
      'benefit' => 'You can Steal or Palm an Object that\'s closely guarded without taking the -5 penalty. You are also more difficult to detect when pickpocketing.'],
    ['id' => 'quick-identification', 'name' => 'Quick Identification', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Arcana',
      'benefit' => 'You can Identify Magic swiftly. You can Identify Magic in a single action instead of 10 minutes if the item or effect is common and you are trained in the appropriate tradition\'s skill.'],
    ['id' => 'quick-jump', 'name' => 'Quick Jump', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Athletics',
      'benefit' => 'You can use High Jump and Long Jump as a single action instead of 2 actions. If you do, you don\'t perform the initial Stride.'],
    ['id' => 'rapid-mantel', 'name' => 'Rapid Mantel', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Athletics',
      'benefit' => 'You easily pull yourself onto ledges. When you Grab an Edge and succeed, you can pull yourself up as a free action instead of a Climb action.'],
    ['id' => 'read-lips', 'name' => 'Read Lips', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Society',
      'benefit' => 'You can read lips of someone you can see speaking a language you know. This requires a Society check against a standard DC for the language. In combat, this is harder (secret check by the GM).'],
    ['id' => 'recognize-spell', 'name' => 'Recognize Spell', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Arcana',
      'benefit' => 'If you are trained in the appropriate tradition\'s skill, you can use a reaction to attempt to Recognize a Spell when someone casts it. You use Arcana for arcane, Nature for primal, Occultism for occult, or Religion for divine.'],
    ['id' => 'sign-language', 'name' => 'Sign Language', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Society',
      'benefit' => 'You know sign language and can communicate silently so long as you and any creatures you communicate with have a free hand. Sign language isn\'t a language itself but lets you use any language you know in signed form.'],
    ['id' => 'snare-crafting', 'name' => 'Snare Crafting', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Crafting',
      'benefit' => 'You can use the Craft activity to create snares. When you select this feat, you add the formulas for four common snares to your formula book.'],
    ['id' => 'specialty-crafting', 'name' => 'Specialty Crafting', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Crafting',
      'benefit' => 'Choose a specialty from alchemy, artistry, bookmaking, glassmaking, leatherworking, pottery, shipbuilding, stonemasonry, tailoring, and woodworking. You gain a +1 circumstance bonus to Craft checks for items of that type.'],
    ['id' => 'steady-balance', 'name' => 'Steady Balance', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Acrobatics',
      'benefit' => 'You can keep your balance easily. Whenever you roll a success on an Acrobatics check to Balance, you get a critical success instead. You\'re not flat-footed while Balancing on narrow surfaces.'],
    ['id' => 'streetwise', 'name' => 'Streetwise', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Society',
      'benefit' => 'You know about life on the streets and feel the pulse of your local settlement. You can use Society to Gather Information and to Recall Knowledge about local history, rumors, and organizations in settlements of your size or smaller.'],
    ['id' => 'student-of-the-canon', 'name' => 'Student of the Canon', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Religion',
      'benefit' => 'You studied religious texts extensively. When you Recall Knowledge about religions, religious history, divine effects, or related topics using Religion, you get a critical success on a success, and on a critical failure you get a failure instead.'],
    ['id' => 'subtle-theft', 'name' => 'Subtle Theft', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Thievery',
      'benefit' => 'When you successfully Steal or Palm an Object, observers take a -2 circumstance penalty to their Perception DC to detect the theft.'],
    ['id' => 'survey-wildlife', 'name' => 'Survey Wildlife', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Survival',
      'benefit' => 'You can study an area to find what creatures live there. You can spend 10 minutes in any outdoor area to learn about the creatures living there, gaining a +2 circumstance bonus to Recall Knowledge about local wildlife.'],
    ['id' => 'terrain-expertise', 'name' => 'Terrain Expertise', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Survival',
      'benefit' => 'Choose a specific type of terrain (aquatic, arctic, desert, forest, mountain, plains, sky, swamp, or underground). You gain a +1 circumstance bonus to Survival checks in that terrain.'],
    ['id' => 'titan-wrestler', 'name' => 'Titan Wrestler', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Athletics',
      'benefit' => 'You can attempt to Disarm, Grapple, Shove, or Trip creatures up to two sizes larger than you, or up to three sizes larger than you if you are a master in Athletics.'],
    ['id' => 'train-animal', 'name' => 'Train Animal', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Nature',
      'benefit' => 'You spend time teaching an animal to do certain things. Choose a young or companion animal. You can spend a week of downtime trying to train the animal to perform a trick, using a Nature check against a DC determined by the GM.'],
    ['id' => 'trick-magic-item', 'name' => 'Trick Magic Item', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Arcana',
      'benefit' => 'You examine a magic item. You can try to Activate a magic item that normally requires a tradition or belief. If you succeed at a check using the relevant skill, you can use the item as if you could normally use it.'],
    ['id' => 'underwater-marauder', 'name' => 'Underwater Marauder', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Athletics',
      'benefit' => 'You\'ve learned to fight underwater. You don\'t take the normal penalties for using bludgeoning or slashing melee weapons underwater or for attacking with ranged weapons underwater.'],
    ['id' => 'virtuosic-performer', 'name' => 'Virtuosic Performer', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Performance',
      'benefit' => 'You have exceptional talent in one type of performance. Choose a performance type such as dancing, singing, or acting. You gain a +1 circumstance bonus to Performance checks for that type.'],
    ['id' => 'battle-medicine', 'name' => 'Battle Medicine', 'level' => 1, 'traits' => ['General', 'Healing', 'Manipulate', 'Skill'], 'skill' => 'Medicine',
      'prerequisites' => 'Trained in Medicine',
      'benefit' => 'You can patch up wounds in the heat of combat. Spend 1 action to attempt a Medicine check using the Treat Wounds DC for your proficiency rank. The target regains HP as with Treat Wounds but does not lose the wounded condition. The target is immune to your Battle Medicine for 1 day.'],
    // ── APG Skill Feats ──────────────────────────────────────────────────────
    // Acrobatics
    ['id' => 'acrobatic-performer', 'name' => 'Acrobatic Performer', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Acrobatics',
      'source_book' => 'apg',
      'benefit' => 'Your physical artistry is a performance unto itself. You can use Acrobatics instead of Performance to Perform for an audience.'],
    ['id' => 'aerobatics-mastery', 'name' => 'Aerobatics Mastery', 'level' => 7, 'traits' => ['General', 'Skill'], 'skill' => 'Acrobatics',
      'prerequisites' => 'Expert in Acrobatics',
      'source_book' => 'apg',
      'benefit' => 'You gain a +2 circumstance bonus to Maneuver in Flight checks. At Master rank: performing 2 maneuvers costs 1 action (DC +5). At Legendary rank: performing 3 maneuvers costs 1 action (DC +10).'],
    // Athletics
    ['id' => 'lead-climber', 'name' => 'Lead Climber', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Athletics',
      'source_book' => 'apg',
      'benefit' => 'You use your own body as an anchor to protect those climbing behind you. If an ally within reach critically fails a Climb check while you are climbing above them, you can attempt an Athletics check to catch them, converting their critical failure to a regular failure. If both of you critically fail, you both fall.'],
    ['id' => 'water-sprint', 'name' => 'Water Sprint', 'level' => 7, 'traits' => ['General', 'Skill'], 'skill' => 'Athletics',
      'prerequisites' => 'Master in Athletics',
      'source_book' => 'apg',
      'benefit' => 'You can run across water surfaces during a Stride. You must end your movement on solid ground or fall in. At Master rank, you must move in a straight line. At Legendary rank, you can move in any path.'],
    // Crafting
    ['id' => 'crafters-appraisal', 'name' => "Crafter's Appraisal", 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Crafting',
      'source_book' => 'apg',
      'benefit' => 'You can use your crafting expertise to assess magic items. You can use Crafting instead of Arcana, Nature, Occultism, or Religion to Identify Magic on a magic item (but only magic items, not other magical effects).'],
    ['id' => 'improvise-tool', 'name' => 'Improvise Tool', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Crafting',
      'source_book' => 'apg',
      'benefit' => 'You can make do without the proper tools. You can perform the Repair activity without a repair kit, and you can Craft basic mundane items from the improvised tools list without a crafter\'s book, as long as you have the raw materials.'],
    ['id' => 'rapid-affixture', 'name' => 'Rapid Affixture', 'level' => 7, 'traits' => ['General', 'Skill'], 'skill' => 'Crafting',
      'prerequisites' => 'Expert in Crafting',
      'source_book' => 'apg',
      'benefit' => 'You affix talismans with impressive speed. At Expert, affixing a talisman takes 1 minute instead of 10. At Master, it takes 3 actions. At Legendary, it takes 1 action.'],
    // Deception
    ['id' => 'doublespeak', 'name' => 'Doublespeak', 'level' => 7, 'traits' => ['General', 'Skill'], 'skill' => 'Deception',
      'prerequisites' => 'Master in Deception',
      'source_book' => 'apg',
      'benefit' => 'You can hide messages within normal conversation. Long-term allies understand your hidden messages automatically. Others must succeed at a Perception check against your Deception DC to notice the message; a critical success lets them decode it. You can embed hidden messages in any conversation you hold.'],
    // Diplomacy
    ['id' => 'bon-mot', 'name' => 'Bon Mot', 'level' => 1, 'traits' => ['General', 'Skill', 'Auditory', 'Linguistic', 'Mental'], 'skill' => 'Diplomacy',
      'source_book' => 'apg',
      'actions' => 1,
      'benefit' => 'You make a witty quip that rattles a foe. Attempt a Diplomacy check against the target\'s Will DC. Critical Success: the target takes a –3 status penalty to Perception and Will saves until the end of its next turn. Success: –2 status penalty instead. The penalty ends if the target uses a verbal or concentrate action. Critical Failure: you are flat-footed against the target\'s next attack this turn.'],
    ['id' => 'no-cause-for-alarm', 'name' => 'No Cause for Alarm', 'level' => 3, 'traits' => ['General', 'Skill', 'Auditory', 'Emotion', 'Linguistic', 'Mental'], 'skill' => 'Diplomacy',
      'prerequisites' => 'Expert in Diplomacy',
      'source_book' => 'apg',
      'actions' => 3,
      'benefit' => 'You reassure those nearby. Attempt a Diplomacy check against the Will DC of each creature within a 10-foot emanation that is frightened. On a success, reduce their frightened condition by 1 (crit success: by 2). Each creature that was targeted gains a 1-hour immunity to this feat.'],
    // Intimidation
    ['id' => 'terrifying-resistance', 'name' => 'Terrifying Resistance', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Intimidation',
      'source_book' => 'apg',
      'benefit' => 'Your intimidating presence steels your defenses. When you successfully Demoralize a creature, you gain a +1 circumstance bonus to saves against spells cast by that creature for 24 hours.'],
    // Lore (Warfare)
    ['id' => 'battle-assessment', 'name' => 'Battle Assessment', 'level' => 1, 'traits' => ['General', 'Skill', 'Secret'], 'skill' => 'Lore (Warfare)',
      'source_book' => 'apg',
      'benefit' => 'You can assess a foe\'s offensive capabilities. Attempt a Lore (Warfare) Recall Knowledge check against a creature you can see. On a success, the GM tells you either the creature\'s highest attack bonus or its highest damage modifier.'],
    // Medicine
    ['id' => 'continual-recovery', 'name' => 'Continual Recovery', 'level' => 2, 'traits' => ['General', 'Skill'], 'skill' => 'Medicine',
      'prerequisites' => 'Expert in Medicine',
      'source_book' => 'apg',
      'benefit' => 'You keep up a regimen that aids swift recovery. When you use Battle Medicine on a patient, the immunity to Battle Medicine for that patient is reduced to 10 minutes instead of 1 day. This is compatible with the standard 1-hour Treat Wounds cooldown.'],
    ['id' => 'robust-recovery', 'name' => 'Robust Recovery', 'level' => 2, 'traits' => ['General', 'Skill'], 'skill' => 'Medicine',
      'prerequisites' => 'Expert in Medicine',
      'source_book' => 'apg',
      'benefit' => 'Your medical care prevents complications. When you critically succeed at a Treat Wounds check, the patient gains temporary HP equal to the amount healed and your next Treat Wounds check on that patient restores the maximum possible HP.'],
    ['id' => 'ward-medic', 'name' => 'Ward Medic', 'level' => 4, 'traits' => ['General', 'Skill'], 'skill' => 'Medicine',
      'prerequisites' => 'Master in Medicine',
      'source_book' => 'apg',
      'benefit' => 'You can treat multiple patients at once. When you use Treat Wounds, you can treat up to 4 patients simultaneously, each requiring a healer\'s toolkit or equivalent.'],
    ['id' => 'godless-healing', 'name' => 'Godless Healing', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Medicine',
      'prerequisites' => 'No deity',
      'source_book' => 'apg',
      'benefit' => 'Your healing is entirely secular. You can use Battle Medicine without any religious component. The amount healed is identical to standard Battle Medicine.'],
    // Multi-skill
    ['id' => 'group-aid', 'name' => 'Group Aid', 'level' => 2, 'traits' => ['General', 'Skill'], 'skill' => 'Any',
      'source_book' => 'apg',
      'benefit' => 'You aid many allies at once. When you Aid, you can prepare on your prior turn to Aid up to 4 creatures simultaneously. You make one check; on a success, all qualifying targets gain your circumstance bonus to skill checks that turn.'],
    ['id' => 'fascinating-spellcaster', 'name' => 'Fascinating Spellcaster', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Performance',
      'prerequisites' => 'Fascinating Performance, ability to cast spells',
      'source_book' => 'apg',
      'benefit' => 'You can use magic to fascinate. When you cast a spell to Fascinate a target, use the spell\'s level to set the Fascinate DC; targets must succeed at a Perception check against a DC equal to 10 + your spell DC to avoid being fascinated.'],
    ['id' => 'recognize-spell-apg', 'name' => 'Recognize Spell (APG Expansion)', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Arcana',
      'source_book' => 'apg',
      'benefit' => 'APG expansion of Recognize Spell: you can identify spells from traditions other than your primary at a –2 penalty. You can also recognize ritual preparations during casting by succeeding at the appropriate tradition skill check.'],
    ['id' => 'scare-to-death', 'name' => 'Scare to Death', 'level' => 15, 'traits' => ['General', 'Skill', 'Death', 'Emotion', 'Fear', 'Mental', 'Uncommon'], 'skill' => 'Intimidation',
      'prerequisites' => 'Legendary in Intimidation',
      'source_book' => 'apg',
      'uncommon' => TRUE,
      'benefit' => 'You terrify a creature so thoroughly it might die. Once per day, attempt an Intimidation check against a creature that is frightened 4 or more. The creature makes a Fortitude save against your Intimidation DC. On a failure it takes massive death-threat damage and becomes unconscious. On a critical failure, the creature dies. On a success, the creature is unaffected.'],
    ['id' => 'shameless-request', 'name' => 'Shameless Request', 'level' => 7, 'traits' => ['General', 'Skill'], 'skill' => 'Diplomacy',
      'prerequisites' => 'Master in Diplomacy',
      'source_book' => 'apg',
      'benefit' => 'You have no shame in asking for favors. When you use Request, you reduce the minimum attitude requirement by one step (so even a hostile creature can potentially agree). The usual risk of failure still applies.'],
    ['id' => 'trick-magic-item-apg', 'name' => 'Trick Magic Item (APG Clarification)', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Arcana',
      'source_book' => 'apg',
      'benefit' => 'APG clarification: the skill used for Trick Magic Item is tied to the tradition — Arcana for arcane items, Nature for primal, Occultism for occult, Religion for divine.'],
    // Nature
    ['id' => 'bonded-animal', 'name' => 'Bonded Animal', 'level' => 2, 'traits' => ['General', 'Skill', 'Downtime'], 'skill' => 'Nature',
      'prerequisites' => 'Expert in Nature',
      'source_book' => 'apg',
      'benefit' => 'You form a deep bond with one specific non-combat animal. Spend a week with the animal; it gains the trained condition and can follow complex commands. You may have only one bonded animal at a time.'],
    ['id' => 'train-animal-apg', 'name' => 'Train Animal (APG)', 'level' => 2, 'traits' => ['General', 'Skill', 'Downtime'], 'skill' => 'Nature',
      'prerequisites' => 'Bonded Animal',
      'source_book' => 'apg',
      'benefit' => 'You teach your bonded animal new tricks. Spend one week of downtime per trick; attempt a Nature check against a DC set by the GM. On a success, the animal learns the trick.'],
    // Occultism
    ['id' => 'bizarre-magic', 'name' => 'Bizarre Magic', 'level' => 7, 'traits' => ['General', 'Skill'], 'skill' => 'Occultism',
      'prerequisites' => 'Master in Occultism',
      'source_book' => 'apg',
      'benefit' => 'Your occult spells are deeply unsettling. When you critically succeed at a spell attack roll with an occult spell, you impose the flat-footed condition on the target instead of the normal critical specialization effect.'],
    ['id' => 'chronoskimmer', 'name' => 'Chronoskimmer', 'level' => 7, 'traits' => ['General', 'Skill', 'Uncommon'], 'skill' => 'Occultism',
      'prerequisites' => 'Master in Occultism',
      'source_book' => 'apg',
      'uncommon' => TRUE,
      'benefit' => 'Once per day you can reach briefly into the past. Attempt an Occultism check to recall an event that occurred within 10 feet of you during the last day. The GM sets the DC and describes what you perceive based on your degree of success.'],
    ['id' => 'tap-inner-magic', 'name' => 'Tap Inner Magic', 'level' => 7, 'traits' => ['General', 'Skill', 'Uncommon'], 'skill' => 'Occultism',
      'prerequisites' => 'Master in Occultism',
      'source_book' => 'apg',
      'uncommon' => TRUE,
      'benefit' => 'Once per day you can manifest inner power. Use Occultism to cast one spell from the Tap Inner Magic list without expending a spell slot. The spell level is determined by your Occultism proficiency rank.'],
    ['id' => 'undead-empathy', 'name' => 'Undead Empathy', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Occultism',
      'source_book' => 'apg',
      'benefit' => 'You can sway the unfeeling. You can use Occultism instead of Diplomacy to shift the attitude of undead creatures, using the same mechanics as Make an Impression and Request.'],
    // Performance
    ['id' => 'virtuosic-performer-apg', 'name' => 'Virtuosic Performer (APG Expansion)', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Performance',
      'source_book' => 'apg',
      'benefit' => 'APG expansion: when you specialize in one instrument or performance type, you gain an additional +1 circumstance bonus beyond the base trained bonus. This stacks with the existing Virtuosic Performer feat if you already have it.'],
    // Religion
    ['id' => 'divine-guidance', 'name' => 'Divine Guidance', 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Religion',
      'source_book' => 'apg',
      'benefit' => 'Once per day, you can attempt a Religion Recall Knowledge check to receive a divine omen about your current situation. On a success, you receive a single-word vague guidance from your deity. On a critical success, the guidance is clearer and more specific.'],
    ['id' => 'pilgrims-token', 'name' => "Pilgrim's Token", 'level' => 1, 'traits' => ['General', 'Skill'], 'skill' => 'Religion',
      'source_book' => 'apg',
      'benefit' => 'You carry a token of faith. Once per day, you can invoke the token to grant one ally a +1 status bonus to one faith-relevant check (GM discretion on what counts as faith-relevant).'],
    // Society
    ['id' => 'foil-senses', 'name' => 'Foil Senses', 'level' => 7, 'traits' => ['General', 'Skill'], 'skill' => 'Society',
      'prerequisites' => 'Master in Society or Stealth',
      'source_book' => 'apg',
      'benefit' => 'You can conceal items from all sensory checks, not just visual inspection. When concealing an object, you use a Society or Stealth check against all relevant sensory DCs (vision, scent, tremorsense, etc.) instead of only Perception.'],
    ['id' => 'unmistakable-lore', 'name' => 'Unmistakable Lore', 'level' => 2, 'traits' => ['General', 'Skill'], 'skill' => 'Lore',
      'prerequisites' => 'Expert in the relevant Lore skill',
      'source_book' => 'apg',
      'benefit' => 'When you critically succeed at a Lore skill check, the GM provides the maximum possible information about the subject with certainty — no ambiguity or partial results.'],
    ['id' => 'untrained-improvisation-apg', 'name' => 'Untrained Improvisation (APG Clarification)', 'level' => 1, 'traits' => ['General'], 'skill' => 'Any',
      'source_book' => 'apg',
      'benefit' => 'APG clarification: Untrained Improvisation applies to all trained-only skill checks except Society-based checks (Society remains the standard for civilization-based knowledge and requires training).'],
    // Stealth
    ['id' => 'sense-allies', 'name' => 'Sense Allies', 'level' => 7, 'traits' => ['General', 'Skill'], 'skill' => 'Stealth',
      'prerequisites' => 'Master in Stealth',
      'source_book' => 'apg',
      'benefit' => 'You maintain a heightened awareness of your allies even when you cannot see them. While Hidden or Undetected, you can sense the position and status of allies within 60 feet as if you had a precise sense, regardless of line of sight.'],
    // Survival
    ['id' => 'legendary-survivalist', 'name' => 'Legendary Survivalist', 'level' => 15, 'traits' => ['General', 'Skill'], 'skill' => 'Survival',
      'prerequisites' => 'Legendary in Survival',
      'source_book' => 'apg',
      'benefit' => 'You can construct a shelter that protects any number of creatures from the environment. Over 1 hour, using scavenged materials, you build a shelter for up to 8 creatures. The shelter provides full protection against environmental hazards (cold, heat, precipitation). The structure is permanent until destroyed.'],
    // Thievery
    ['id' => 'sticky-fingers', 'name' => 'Sticky Fingers', 'level' => 1, 'traits' => ['General', 'Skill', 'Uncommon'], 'skill' => 'Thievery',
      'source_book' => 'apg',
      'uncommon' => TRUE,
      'benefit' => 'Your thievery is so smooth targets don\'t notice the loss. After a successful Steal, the target doesn\'t notice the item is missing until they actively reach for it or take an inventory action.'],

    // ── Secrets of Magic: Magus class feats ──────────────────────────────
    'magus' => [
      ['id' => 'raise-a-tome', 'name' => 'Raise a Tome', 'level' => 1, 'traits' => ['Magus'],
        'source_book' => 'som',
        'benefit' => 'You wield your spellbook as an improvised weapon and a focus for your magic. While your spellbook is in your hand, gain a +1 circumstance bonus to AC and Recall Knowledge checks related to magic.'],
      ['id' => 'runic-impression', 'name' => 'Runic Impression', 'level' => 1, 'traits' => ['Magus', 'Arcane'],
        'source_book' => 'som',
        'benefit' => 'You inscribe a weapon rune into your mind instead of onto a weapon. Choose a weapon property rune you could etch; for the rest of the day that rune applies to your weapon, but only for Spellstrike actions.'],
      ['id' => 'spellstrike-cache', 'name' => 'Spellstrike Cache', 'level' => 1, 'traits' => ['Magus'],
        'source_book' => 'som',
        'benefit' => 'You cache a spell inside your weapon between battles. During your daily preparations you can cast a spell into your weapon; the Spellstrike is automatically charged and the spell is held until you use it or rest.'],
      ['id' => 'expanding-spellstrike', 'name' => 'Expanding Spellstrike', 'level' => 2, 'traits' => ['Magus'],
        'source_book' => 'som',
        'benefit' => 'The pool of spells you can deliver via Spellstrike expands. You can use Spellstrike with any spell that has the attack trait, not only touch spells.'],
      ['id' => 'hasted-assault', 'name' => 'Hasted Assault', 'level' => 4, 'traits' => ['Magus'],
        'source_book' => 'som',
        'benefit' => 'You move with uncommon speed during Spellstrike combos. When you use Spellstrike, you can move up to 10 feet before the Strike portion without spending an action.'],
      ['id' => 'cascade-countermeasure', 'name' => 'Cascade Countermeasure', 'level' => 4, 'traits' => ['Magus', 'Arcane', 'Abjuration'],
        'source_book' => 'som',
        'benefit' => 'The Arcane Cascade stance also dampens incoming magic. While in Arcane Cascade, you gain a +1 circumstance bonus to saves against spells.'],
    ],

    // ── Secrets of Magic: Summoner class feats ───────────────────────────
    'summoner' => [
      ['id' => 'tandem-movement', 'name' => 'Tandem Movement', 'level' => 1, 'traits' => ['Summoner'],
        'source_book' => 'som',
        'benefit' => 'You and your eidolon move as one. When you use the Stride action and your eidolon is adjacent to you, your eidolon can also Stride as a free action, moving the same distance in the same direction.'],
      ['id' => 'eidolon-boost', 'name' => 'Eidolon Boost', 'level' => 1, 'traits' => ['Summoner', 'Concentrate'],
        'source_book' => 'som',
        'benefit' => 'You channel resonance into your eidolon for a brief burst of power. Your eidolon\'s next Strike deals an extra die of its damage. This benefit lasts until the end of the current turn.'],
      ['id' => 'reinforce-eidolon', 'name' => 'Reinforce Eidolon', 'level' => 1, 'traits' => ['Summoner', 'Concentrate'],
        'source_book' => 'som',
        'benefit' => 'You bolster your eidolon\'s defenses. Your eidolon gains a +1 circumstance bonus to AC until the start of your next turn.'],
      ['id' => 'boost-eidolons-strikes', 'name' => 'Boost Eidolon\'s Strikes', 'level' => 2, 'traits' => ['Summoner', 'Concentrate'],
        'source_book' => 'som',
        'benefit' => 'Frequency: once per round. Your eidolon\'s Strikes deal an extra 1d6 damage for the rest of this turn.'],
      ['id' => 'share-senses', 'name' => 'Share Senses', 'level' => 4, 'traits' => ['Summoner', 'Concentrate', 'Scrying'],
        'source_book' => 'som',
        'benefit' => 'You project your senses into your eidolon. Until the start of your next turn, you perceive through your eidolon\'s senses rather than your own, and you can use reactions based on what your eidolon senses.'],
      ['id' => 'evolutions', 'name' => 'Evolutions', 'level' => 4, 'traits' => ['Summoner'],
        'source_book' => 'som',
        'benefit' => 'You grant your eidolon a new evolution. Choose one of your eidolon\'s evolution options and apply it immediately.'],
    ],
  ];

  /**
   * Kobold Draconic Exemplar lookup table.
   *
   * Kobold players choose one entry at character creation. The chosen
   * dragon type drives resistance (Dragonscaled), breath weapon shape, and
   * other kobold abilities that reference the exemplar.
   *
   * Key: dragon type id. Value: mechanical properties.
   */
  public const KOBOLD_DRACONIC_EXEMPLAR_TABLE = [
    'black'   => ['name' => 'Black Dragon',   'damage_type' => 'acid',        'breath_shape' => 'line',       'save' => 'reflex'],
    'blue'    => ['name' => 'Blue Dragon',    'damage_type' => 'electricity', 'breath_shape' => 'line',       'save' => 'reflex'],
    'brass'   => ['name' => 'Brass Dragon',   'damage_type' => 'fire',        'breath_shape' => 'line',       'save' => 'reflex'],
    'bronze'  => ['name' => 'Bronze Dragon',  'damage_type' => 'electricity', 'breath_shape' => 'line',       'save' => 'reflex'],
    'copper'  => ['name' => 'Copper Dragon',  'damage_type' => 'acid',        'breath_shape' => 'line',       'save' => 'reflex'],
    'gold'    => ['name' => 'Gold Dragon',    'damage_type' => 'fire',        'breath_shape' => 'cone',       'save' => 'reflex'],
    'green'   => ['name' => 'Green Dragon',   'damage_type' => 'poison',      'breath_shape' => 'cone',       'save' => 'fortitude'],
    'red'     => ['name' => 'Red Dragon',     'damage_type' => 'fire',        'breath_shape' => 'cone',       'save' => 'reflex'],
    'silver'  => ['name' => 'Silver Dragon',  'damage_type' => 'cold',        'breath_shape' => 'cone',       'save' => 'reflex'],
    'white'   => ['name' => 'White Dragon',   'damage_type' => 'cold',        'breath_shape' => 'cone',       'save' => 'reflex'],
  ];

  /**
   * APG Versatile Heritages.
   *
   * Versatile heritages occupy the heritage slot; the character has no normal
   * ancestry heritage abilities. They gain access to the versatile heritage
   * feat list PLUS their original ancestry feat list.
   *
   * Rules:
   * - All versatile heritages have the Uncommon trait (require GM approval).
   * - Sense upgrade: if the character's ancestry already grants low-light
   *   vision and the versatile heritage would also grant it, the heritage
   *   upgrades that to darkvision instead.
   * - Each character's versatile heritage feat list is independent.
   */
  public const VERSATILE_HERITAGES = [
    'aasimar' => [
      'id' => 'aasimar', 'name' => 'Aasimar',
      'traits' => ['Aasimar', 'Uncommon'],
      'benefit' => 'Celestial heritage; low-light vision (upgrade rule applies)',
      'vision' => 'low-light vision',
      'vision_upgrade_if_already_low_light' => 'darkvision',
      'ancestry_feats' => [
        [
          'id' => 'lawbringer', 'name' => 'Lawbringer', 'level' => 1,
          'traits' => ['Aasimar'],
          'benefit' => 'When you succeed on a save against an emotion effect, treat it as a critical success.',
          'special' => ['save_success_upgrade' => ['effect_type' => 'emotion', 'success_to_crit' => TRUE]],
        ],
      ],
    ],
    'changeling' => [
      'id' => 'changeling', 'name' => 'Changeling',
      'traits' => ['Changeling', 'Uncommon'],
      'benefit' => 'Hag heritage; low-light vision (upgrade rule applies)',
      'vision' => 'low-light vision',
      'vision_upgrade_if_already_low_light' => 'darkvision',
      'ancestry_feats' => [
        [
          'id' => 'slag-may', 'name' => 'Slag May', 'level' => 1,
          'traits' => ['Changeling'],
          'benefit' => 'You grow a cold iron claw unarmed attack.',
          'unarmed_attack' => [
            'name' => 'claw', 'damage' => '1d6', 'type' => 'slashing',
            'group' => 'brawling',
            'traits' => ['unarmed', 'grapple'],
            'material' => 'cold iron',
          ],
        ],
      ],
    ],
    'dhampir' => [
      'id' => 'dhampir', 'name' => 'Dhampir',
      'traits' => ['Dhampir', 'Uncommon'],
      'benefit' => 'Vampire heritage; negative healing; low-light vision (upgrade rule applies)',
      'vision' => 'low-light vision',
      'vision_upgrade_if_already_low_light' => 'darkvision',
      'special' => [
        // Same negative healing semantics as Grave Orc.
        'negative_healing'      => TRUE,
        'positive_damage_heals' => FALSE,
        'negative_damage_heals' => TRUE,
        'undead_energy_rules'   => TRUE,
      ],
      'ancestry_feats' => [
        [
          'id' => 'dhampir-fangs', 'name' => 'Dhampir Fangs', 'level' => 1,
          'traits' => ['Dhampir'],
          'benefit' => 'You grow fangs, usable as an unarmed attack.',
          'unarmed_attack' => [
            'name' => 'fangs', 'damage' => '1d6', 'type' => 'piercing',
            'group' => 'brawling',
            'traits' => ['unarmed', 'grapple'],
          ],
        ],
      ],
    ],
    'duskwalker' => [
      'id' => 'duskwalker', 'name' => 'Duskwalker',
      'traits' => ['Duskwalker', 'Uncommon'],
      'benefit' => 'Psychopomp heritage; immune to becoming undead; low-light vision (upgrade rule applies)',
      'vision' => 'low-light vision',
      'vision_upgrade_if_already_low_light' => 'darkvision',
      'special' => [
        'immune_to_becoming_undead' => TRUE,
        // Detects haunts without Searching (still must meet other requirements).
        'passive_haunt_detection' => TRUE,
      ],
      'ancestry_feats' => [],
    ],
    'tiefling' => [
      'id' => 'tiefling', 'name' => 'Tiefling',
      'traits' => ['Tiefling', 'Uncommon'],
      'benefit' => 'Fiend heritage; low-light vision (upgrade rule applies)',
      'vision' => 'low-light vision',
      'vision_upgrade_if_already_low_light' => 'darkvision',
      'ancestry_feats' => [],
    ],
  ];

  public static function resolveWeaponProficiencyGrant(array $character_data, ?int $owned_weapon_proficiency_count = NULL): array {
    $class_value = $character_data['class'] ?? $character_data['basicInfo']['class'] ?? $character_data['basic_info']['class'] ?? '';
    if (is_array($class_value)) {
      $class_value = $class_value['id'] ?? $class_value['machine_name'] ?? $class_value['name'] ?? '';
    }
    $class_id = strtolower(trim((string) $class_value));
    $class_data = self::CLASSES[$class_id] ?? [];
    $weapon_text = strtolower(trim((string) ($class_data['weapons'] ?? '')));
    $proficiencies = is_array($class_data['proficiencies'] ?? NULL)
      ? array_change_key_case($class_data['proficiencies'], CASE_LOWER)
      : [];

    $has_simple = str_contains($weapon_text, 'simple') || array_key_exists('simple_weapons', $proficiencies);
    $has_martial = str_contains($weapon_text, 'martial') || array_key_exists('martial_weapons', $proficiencies);
    $has_advanced_all = str_contains($weapon_text, 'advanced weapons') || array_key_exists('advanced_weapons', $proficiencies);

    $prior_count = $owned_weapon_proficiency_count ?? self::countOwnedFeatInstances($character_data, 'weapon-proficiency');
    for ($i = 0; $i < $prior_count; $i++) {
      if (!$has_simple) {
        $has_simple = TRUE;
        continue;
      }
      if (!$has_martial) {
        $has_martial = TRUE;
      }
    }

    $state = [
      'mode' => 'advanced_choice',
      'granted_target' => NULL,
      'owned_advanced_weapon_ids' => self::getOwnedWeaponProficiencyAdvancedWeaponIds($character_data),
    ];

    if (!$has_simple) {
      $state['mode'] = 'category_upgrade';
      $state['granted_target'] = 'simple';
      return $state;
    }
    if (!$has_martial) {
      $state['mode'] = 'category_upgrade';
      $state['granted_target'] = 'martial';
      return $state;
    }
    if ($has_advanced_all) {
      $state['mode'] = 'no_upgrade';
    }

    return $state;
  }

  private static function countOwnedFeatInstances(array $character_data, string $feat_id): int {
    $count = 0;
    foreach ($character_data['feats'] ?? [] as $feat) {
      if (($feat['id'] ?? '') === $feat_id) {
        $count++;
      }
    }
    foreach (($character_data['features']['feats'] ?? []) as $feat) {
      if (($feat['id'] ?? '') === $feat_id) {
        $count++;
      }
    }
    return $count;
  }

  private static function getOwnedWeaponProficiencyAdvancedWeaponIds(array $character_data): array {
    $owned_ids = [];

    $selection_entry = $character_data['feat_selections']['weapon-proficiency'] ?? NULL;
    if (is_array($selection_entry)) {
      $selected_weapon_id = trim((string) ($selection_entry['selected_weapon_id'] ?? ''));
      if ($selected_weapon_id !== '') {
        $owned_ids[] = $selected_weapon_id;
      }
    }

    foreach (($character_data['features']['feats'] ?? []) as $feat) {
      if (($feat['id'] ?? '') !== 'weapon-proficiency') {
        continue;
      }
      $selected_weapon_id = trim((string) (($feat['feat_params']['selected_weapon_id'] ?? '')));
      if ($selected_weapon_id !== '') {
        $owned_ids[] = $selected_weapon_id;
      }
    }

    return array_values(array_unique($owned_ids));
  }

  public static function getAncestryBoostConfig(string $ancestry_machine_id, string $heritage_id = ''): array {
    $canonical = CharacterRulesUtility::resolveAncestryCanonicalName($ancestry_machine_id);
    if ($canonical === '') {
      return [
        'canonical' => '',
        'fixed_boosts' => [],
        'free_boosts' => 0,
        'flaw' => '',
      ];
    }

    $ancestry = self::ANCESTRIES[$canonical] ?? [];
    $fixed_boosts = [];
    $free_boosts = 0;

    foreach (($ancestry['boosts'] ?? []) as $boost) {
      $boost = trim((string) $boost);
      if ($boost === '') {
        continue;
      }
      if (strcasecmp($boost, 'Free') === 0) {
        $free_boosts++;
      }
      else {
        $fixed_boosts[] = $boost;
      }
    }

    $heritage = self::getHeritageDefinition($canonical, $heritage_id);
    if ($heritage !== NULL) {
      foreach (($heritage['ability_boosts'] ?? []) as $boost) {
        $boost = trim((string) $boost);
        if ($boost === '') {
          continue;
        }
        if (strcasecmp($boost, 'Free') === 0) {
          $free_boosts++;
        }
        else {
          $fixed_boosts[] = $boost;
        }
      }

      $free_boosts += max(0, (int) ($heritage['extra_free_boosts'] ?? 0));
      $free_boosts += max(0, (int) (($heritage['special']['extra_free_boosts'] ?? 0)));
    }

    return [
      'canonical' => $canonical,
      'fixed_boosts' => array_values($fixed_boosts),
      'free_boosts' => $free_boosts,
      'flaw' => (string) ($ancestry['flaw'] ?? ''),
    ];
  }

  public static function getAncestryTraits(string $ancestry_machine_id): array {
    $canonical = CharacterRulesUtility::resolveAncestryCanonicalName($ancestry_machine_id);
    if ($canonical === '') {
      return [];
    }
    return self::ANCESTRIES[$canonical]['traits'] ?? [];
  }

}
