<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Creature Identification via Recall Knowledge (PF2e Core p.235, 243).
 *
 * Wraps RecallKnowledgeService with creature-specific outcome resolution:
 *  - Validates the chosen skill against mapped creature traits.
 *  - Computes the identification DC (creature level + rarity adjustment).
 *  - Resolves degree of success and returns a structured reveal payload.
 *  - Tracks per-(character, creature) attempt state in dc_creature_id_attempts.
 *
 * Degrees of success (PF2e Core Chapter 9):
 *  - Critical Success: full stat block + one bonus fact.
 *  - Success: partial reveal (name, traits, 1–2 abilities).
 *  - Failure: no information returned.
 *  - Critical Failure: misleading info presented as true (no failure indicator).
 *
 * Implements reqs from dc-cr-creature-identification.
 */
class CreatureIdentificationService {

  /**
   * Bestiary 1 creature stat blocks for encounter generation.
   * Keyed by creature_id matching EncounterBalancer::getFallbackCreatures().
   */
  public const CREATURES = [

    // ── LEVEL 0 ─────────────────────────────────────────────────────────────

    'kobold_scout' => [
      'id' => 'kobold_scout', 'name' => 'Kobold Scout', 'level' => 0,
      'rarity' => 'common', 'size' => 'small',
      'traits' => ['humanoid', 'kobold'],
      'role' => 'skirmisher',
      'perception' => 7, 'senses' => ['darkvision'],
      'languages' => ['draconic', 'common'],
      'skills' => ['acrobatics' => 6, 'crafting' => 2, 'stealth' => 6, 'survival' => 3],
      'ac' => 16, 'saves' => ['fort' => 4, 'ref' => 8, 'will' => 4],
      'hp' => 10, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'shortsword', 'type' => 'melee', 'bonus' => 7, 'damage' => '1d6 piercing', 'traits' => ['agile', 'finesse', 'versatile S']],
        ['name' => 'shortbow', 'type' => 'ranged', 'bonus' => 7, 'damage' => '1d6 piercing', 'range' => 60, 'traits' => ['deadly d10']],
      ],
      'abilities' => ['hurried retreat', 'sneak attack 1d6'],
      'xp_award' => 10,
    ],

    'giant_rat' => [
      'id' => 'giant_rat', 'name' => 'Giant Rat', 'level' => 0,
      'rarity' => 'common', 'size' => 'small',
      'traits' => ['animal'],
      'role' => 'skirmisher',
      'perception' => 5, 'senses' => ['low-light vision', 'scent 30 ft'],
      'languages' => [],
      'skills' => ['acrobatics' => 5, 'athletics' => 3, 'stealth' => 5],
      'ac' => 14, 'saves' => ['fort' => 5, 'ref' => 7, 'will' => 3],
      'hp' => 8, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 30, 'climb' => 10, 'swim' => 10],
      'attacks' => [
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 7, 'damage' => '1d4 piercing', 'traits' => ['agile', 'finesse'], 'effect' => 'disease: filth fever DC 14'],
      ],
      'abilities' => ['disease: filth fever'],
      'xp_award' => 10,
    ],

    'zombie_shambler' => [
      'id' => 'zombie_shambler', 'name' => 'Zombie Shambler', 'level' => 0,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['mindless', 'undead', 'zombie'],
      'role' => 'brute',
      'perception' => 2, 'senses' => ['darkvision'],
      'languages' => [],
      'skills' => ['athletics' => 5],
      'ac' => 12, 'saves' => ['fort' => 5, 'ref' => 0, 'will' => 3],
      'hp' => 20, 'immunities' => ['death effects', 'disease', 'mental', 'paralyzed', 'poison', 'unconscious'],
      'weaknesses' => ['positive 5', 'slashing 5'],
      'resistances' => [],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'fist', 'type' => 'melee', 'bonus' => 7, 'damage' => '1d6+4 bludgeoning', 'traits' => ['agile']],
      ],
      'abilities' => ['slow', 'staggered', 'feast on the fallen'],
      'xp_award' => 10,
    ],

    'vine_lasher' => [
      'id' => 'vine_lasher', 'name' => 'Vine Lasher', 'level' => 0,
      'rarity' => 'common', 'size' => 'small',
      'traits' => ['plant'],
      'role' => 'controller',
      'perception' => 3, 'senses' => ['tremorsense 30 ft'],
      'languages' => [],
      'skills' => ['athletics' => 5, 'stealth' => 5],
      'ac' => 14, 'saves' => ['fort' => 6, 'ref' => 5, 'will' => 3],
      'hp' => 15, 'immunities' => ['mental'], 'weaknesses' => ['fire 5'], 'resistances' => [],
      'speeds' => ['land' => 10, 'climb' => 10],
      'attacks' => [
        ['name' => 'vine', 'type' => 'melee', 'bonus' => 6, 'damage' => '1d4 slashing', 'traits' => ['reach 10'], 'effect' => 'grab'],
      ],
      'abilities' => ['constrict 1d4 bludgeoning DC 14'],
      'xp_award' => 10,
    ],

    'giant_bat' => [
      'id' => 'giant_bat', 'name' => 'Giant Bat', 'level' => 0,
      'rarity' => 'common', 'size' => 'large',
      'traits' => ['animal'],
      'role' => 'skirmisher',
      'perception' => 6, 'senses' => ['echolocation 40 ft', 'low-light vision'],
      'languages' => [],
      'skills' => ['acrobatics' => 6, 'athletics' => 4, 'stealth' => 4],
      'ac' => 15, 'saves' => ['fort' => 5, 'ref' => 7, 'will' => 4],
      'hp' => 15, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 15, 'fly' => 30],
      'attacks' => [
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 7, 'damage' => '1d6 piercing', 'traits' => []],
      ],
      'abilities' => ['sound sense (blindsense sonic 40 ft)'],
      'xp_award' => 10,
    ],

    'giant_centipede' => [
      'id' => 'giant_centipede', 'name' => 'Giant Centipede', 'level' => 0,
      'rarity' => 'common', 'size' => 'small',
      'traits' => ['animal'],
      'role' => 'skirmisher',
      'perception' => 4, 'senses' => ['darkvision', 'scent 30 ft'],
      'languages' => [],
      'skills' => ['acrobatics' => 5, 'athletics' => 3, 'stealth' => 5],
      'ac' => 15, 'saves' => ['fort' => 4, 'ref' => 6, 'will' => 2],
      'hp' => 8, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 30, 'climb' => 30],
      'attacks' => [
        ['name' => 'mandibles', 'type' => 'melee', 'bonus' => 6, 'damage' => '1d4 piercing', 'traits' => ['agile'], 'effect' => 'poison: centipede venom DC 13'],
      ],
      'abilities' => ['poison: centipede venom (DC 13, 1d4 Dex)'],
      'xp_award' => 10,
    ],

    // ── LEVEL 1 ─────────────────────────────────────────────────────────────

    'goblin_warrior' => [
      'id' => 'goblin_warrior', 'name' => 'Goblin Warrior', 'level' => 1,
      'rarity' => 'common', 'size' => 'small',
      'traits' => ['goblin', 'humanoid'],
      'role' => 'skirmisher',
      'perception' => 6, 'senses' => ['darkvision'],
      'languages' => ['goblin'],
      'skills' => ['acrobatics' => 7, 'athletics' => 4, 'stealth' => 7, 'survival' => 4],
      'ac' => 17, 'saves' => ['fort' => 6, 'ref' => 9, 'will' => 4],
      'hp' => 12, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'dogslicer', 'type' => 'melee', 'bonus' => 8, 'damage' => '1d6 slashing', 'traits' => ['agile', 'backstabber', 'finesse']],
        ['name' => 'shortbow', 'type' => 'ranged', 'bonus' => 8, 'damage' => '1d6 piercing', 'range' => 60, 'traits' => ['deadly d10']],
      ],
      'abilities' => ['goblin scuttle', 'sneak attack 1d6'],
      'xp_award' => 15,
    ],

    'goblin_pyro' => [
      'id' => 'goblin_pyro', 'name' => 'Goblin Pyro', 'level' => 1,
      'rarity' => 'common', 'size' => 'small',
      'traits' => ['goblin', 'humanoid'],
      'role' => 'skirmisher',
      'perception' => 5, 'senses' => ['darkvision'],
      'languages' => ['goblin'],
      'skills' => ['acrobatics' => 6, 'crafting' => 5, 'stealth' => 6],
      'ac' => 16, 'saves' => ['fort' => 5, 'ref' => 8, 'will' => 4],
      'hp' => 16, 'immunities' => [], 'weaknesses' => [], 'resistances' => ['fire 5'],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'torch', 'type' => 'melee', 'bonus' => 6, 'damage' => '1d4+1 bludgeoning + 1d4 fire', 'traits' => ['agile']],
        ['name' => 'alchemical fire bomb', 'type' => 'ranged', 'bonus' => 7, 'damage' => '1d8 fire + 1 persistent fire', 'range' => 30, 'traits' => ['splash 1']],
      ],
      'abilities' => ['goblin scuttle', 'fire affinity: pyro gains fire resistance 5'],
      'xp_award' => 15,
    ],

    'skeleton_guard' => [
      'id' => 'skeleton_guard', 'name' => 'Skeleton Guard', 'level' => 1,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['mindless', 'skeleton', 'undead'],
      'role' => 'skirmisher',
      'perception' => 5, 'senses' => ['darkvision'],
      'languages' => [],
      'skills' => ['acrobatics' => 7, 'athletics' => 5],
      'ac' => 16, 'saves' => ['fort' => 5, 'ref' => 7, 'will' => 3],
      'hp' => 16, 'immunities' => ['death effects', 'disease', 'mental', 'paralyzed', 'poison', 'unconscious'],
      'weaknesses' => ['bludgeoning 5', 'positive 5'],
      'resistances' => ['cold 5', 'electricity 5', 'fire 5', 'piercing 5', 'slashing 5'],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'scimitar', 'type' => 'melee', 'bonus' => 8, 'damage' => '1d6+3 slashing', 'traits' => ['forceful', 'sweep']],
        ['name' => 'shortbow', 'type' => 'ranged', 'bonus' => 7, 'damage' => '1d6 piercing', 'range' => 60, 'traits' => ['deadly d10']],
      ],
      'abilities' => ['undead structure'],
      'xp_award' => 15,
    ],

    'giant_spider' => [
      'id' => 'giant_spider', 'name' => 'Giant Spider', 'level' => 1,
      'rarity' => 'common', 'size' => 'large',
      'traits' => ['animal'],
      'role' => 'controller',
      'perception' => 7, 'senses' => ['darkvision', 'tremorsense 30 ft'],
      'languages' => [],
      'skills' => ['acrobatics' => 6, 'athletics' => 6, 'stealth' => 8],
      'ac' => 14, 'saves' => ['fort' => 7, 'ref' => 6, 'will' => 4],
      'hp' => 20, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 25, 'climb' => 25],
      'attacks' => [
        ['name' => 'fangs', 'type' => 'melee', 'bonus' => 8, 'damage' => '1d6 piercing', 'traits' => [], 'effect' => 'poison: spider venom DC 17'],
        ['name' => 'web', 'type' => 'ranged', 'bonus' => 6, 'damage' => '0', 'range' => 30, 'traits' => [], 'effect' => 'immobilized on failed DC 17 Ref'],
      ],
      'abilities' => ['web line', 'poison: spider venom (DC 17, 1d4 Str)'],
      'xp_award' => 15,
    ],

    'cave_scorpion' => [
      'id' => 'cave_scorpion', 'name' => 'Cave Scorpion', 'level' => 1,
      'rarity' => 'common', 'size' => 'small',
      'traits' => ['animal'],
      'role' => 'controller',
      'perception' => 6, 'senses' => ['darkvision', 'tremorsense 30 ft'],
      'languages' => [],
      'skills' => ['acrobatics' => 5, 'athletics' => 5, 'stealth' => 7],
      'ac' => 15, 'saves' => ['fort' => 6, 'ref' => 7, 'will' => 4],
      'hp' => 15, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 7, 'damage' => '1d6 slashing', 'traits' => ['agile'], 'effect' => 'grab'],
        ['name' => 'stinger', 'type' => 'melee', 'bonus' => 7, 'damage' => '1d4 piercing', 'traits' => [], 'effect' => 'poison: scorpion venom DC 16'],
      ],
      'abilities' => ['poison: scorpion venom (DC 16, 1d4 Con)', 'constrict 1d6 DC 16'],
      'xp_award' => 15,
    ],

    // ── LEVEL 2 ─────────────────────────────────────────────────────────────

    'orc_brute' => [
      'id' => 'orc_brute', 'name' => 'Orc Brute', 'level' => 2,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['humanoid', 'orc'],
      'role' => 'brute',
      'perception' => 7, 'senses' => ['darkvision'],
      'languages' => ['orc'],
      'skills' => ['athletics' => 8, 'intimidation' => 6],
      'ac' => 15, 'saves' => ['fort' => 9, 'ref' => 6, 'will' => 5],
      'hp' => 45, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'falchion', 'type' => 'melee', 'bonus' => 10, 'damage' => '1d10+6 slashing', 'traits' => ['forceful', 'sweep']],
        ['name' => 'javelin', 'type' => 'ranged', 'bonus' => 8, 'damage' => '1d6+6 piercing', 'range' => 30, 'traits' => []],
      ],
      'abilities' => ['ferocity (1/day)', 'frenzy'],
      'xp_award' => 20,
    ],

    'ghoul' => [
      'id' => 'ghoul', 'name' => 'Ghoul', 'level' => 2,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['ghoul', 'undead'],
      'role' => 'controller',
      'perception' => 8, 'senses' => ['darkvision'],
      'languages' => ['necril'],
      'skills' => ['acrobatics' => 8, 'athletics' => 8, 'deception' => 6, 'stealth' => 8],
      'ac' => 18, 'saves' => ['fort' => 7, 'ref' => 10, 'will' => 8],
      'hp' => 30, 'immunities' => ['death effects', 'disease', 'paralyzed', 'poison', 'unconscious'],
      'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 30],
      'attacks' => [
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 10, 'damage' => '1d6+2 piercing', 'traits' => [], 'effect' => 'paralysis DC 17'],
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 10, 'damage' => '1d4+2 slashing', 'traits' => ['agile'], 'effect' => 'paralysis DC 17'],
      ],
      'abilities' => ['paralysis (DC 17 Fort, paralyzed 1 round on fail)', 'ghoul fever disease', 'swift leap'],
      'xp_award' => 20,
    ],

    'darkmantle' => [
      'id' => 'darkmantle', 'name' => 'Darkmantle', 'level' => 2,
      'rarity' => 'common', 'size' => 'small',
      'traits' => ['beast'],
      'role' => 'controller',
      'perception' => 8, 'senses' => ['echolocation 60 ft', 'no vision'],
      'languages' => [],
      'skills' => ['athletics' => 7, 'stealth' => 8],
      'ac' => 17, 'saves' => ['fort' => 8, 'ref' => 10, 'will' => 7],
      'hp' => 25, 'immunities' => [], 'weaknesses' => ['area damage 5', 'splash damage 5'], 'resistances' => [],
      'speeds' => ['land' => 10, 'fly' => 20],
      'attacks' => [
        ['name' => 'tendril', 'type' => 'melee', 'bonus' => 9, 'damage' => '1d4 bludgeoning', 'traits' => [], 'effect' => 'attach'],
        ['name' => 'constrict', 'type' => 'melee', 'bonus' => 9, 'damage' => '1d6+3 bludgeoning', 'traits' => []],
      ],
      'abilities' => ['attach and darkness aura (20 ft, extinguish light sources)'],
      'xp_award' => 20,
    ],

    'animated_statue' => [
      'id' => 'animated_statue', 'name' => 'Animated Statue', 'level' => 2,
      'rarity' => 'common', 'size' => 'large',
      'traits' => ['construct', 'mindless'],
      'role' => 'brute',
      'perception' => 6, 'senses' => ['darkvision'],
      'languages' => [],
      'skills' => ['athletics' => 10],
      'ac' => 18, 'saves' => ['fort' => 10, 'ref' => 6, 'will' => 5],
      'hp' => 45, 'immunities' => ['bleed', 'death effects', 'disease', 'doomed', 'drained', 'fatigued', 'healing', 'mental', 'necromancy', 'nonlethal attacks', 'paralyzed', 'poison', 'sickened', 'unconscious'],
      'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 20],
      'attacks' => [
        ['name' => 'slam', 'type' => 'melee', 'bonus' => 11, 'damage' => '2d8+4 bludgeoning', 'traits' => ['reach 10']],
      ],
      'abilities' => ['constructed guardian (immune to critical hits from non-magical weapons)'],
      'xp_award' => 20,
    ],

    'dretch' => [
      'id' => 'dretch', 'name' => 'Dretch', 'level' => 2,
      'rarity' => 'common', 'size' => 'small',
      'traits' => ['demon', 'fiend'],
      'role' => 'brute',
      'perception' => 7, 'senses' => ['darkvision'],
      'languages' => ['abyssal'],
      'skills' => ['athletics' => 7, 'stealth' => 6],
      'ac' => 15, 'saves' => ['fort' => 9, 'ref' => 6, 'will' => 5],
      'hp' => 35, 'immunities' => ['electricity', 'poison'],
      'weaknesses' => ['cold iron 3', 'good 3'],
      'resistances' => ['acid 3', 'cold 3', 'fire 3'],
      'speeds' => ['land' => 20],
      'attacks' => [
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 9, 'damage' => '1d6+4 slashing', 'traits' => ['agile']],
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 9, 'damage' => '1d8+4 piercing', 'traits' => []],
      ],
      'abilities' => ['fetid cloud (30 ft, DC 16 Fort or sickened 1)'],
      'xp_award' => 20,
    ],

    'quasit' => [
      'id' => 'quasit', 'name' => 'Quasit', 'level' => 2,
      'rarity' => 'common', 'size' => 'tiny',
      'traits' => ['demon', 'fiend'],
      'role' => 'skirmisher',
      'perception' => 8, 'senses' => ['darkvision'],
      'languages' => ['abyssal', 'common'],
      'skills' => ['deception' => 8, 'occultism' => 6, 'stealth' => 8],
      'ac' => 17, 'saves' => ['fort' => 7, 'ref' => 9, 'will' => 7],
      'hp' => 30, 'immunities' => ['electricity', 'poison'],
      'weaknesses' => ['cold iron 3', 'good 3'],
      'resistances' => ['acid 3', 'cold 3', 'fire 3'],
      'speeds' => ['land' => 25, 'fly' => 30],
      'attacks' => [
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 9, 'damage' => '1d4 slashing', 'traits' => ['agile', 'finesse'], 'effect' => 'poison: quasit venom DC 18'],
      ],
      'abilities' => ['poison: quasit venom (DC 18, drained)', 'abyssal form (can cast fear 1/day, spider climb at will)'],
      'xp_award' => 20,
    ],

    'cave_fisher' => [
      'id' => 'cave_fisher', 'name' => 'Cave Fisher', 'level' => 2,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['animal'],
      'role' => 'controller',
      'perception' => 8, 'senses' => ['darkvision', 'tremorsense 30 ft'],
      'languages' => [],
      'skills' => ['athletics' => 9, 'stealth' => 7],
      'ac' => 16, 'saves' => ['fort' => 9, 'ref' => 8, 'will' => 5],
      'hp' => 30, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 20, 'climb' => 20],
      'attacks' => [
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 10, 'damage' => '1d8+4 slashing', 'traits' => []],
        ['name' => 'filament', 'type' => 'ranged', 'bonus' => 9, 'damage' => '0', 'range' => 60, 'traits' => [], 'effect' => 'grab (DC 18 Ref)'],
      ],
      'abilities' => ['filament (grab at range, reel in)', 'pierce flesh'],
      'xp_award' => 20,
    ],

    'drow_fighter' => [
      'id' => 'drow_fighter', 'name' => 'Drow Fighter', 'level' => 2,
      'rarity' => 'uncommon', 'size' => 'medium',
      'traits' => ['drow', 'elf', 'humanoid'],
      'role' => 'skirmisher',
      'perception' => 8, 'senses' => ['darkvision'],
      'languages' => ['elven', 'undercommon'],
      'skills' => ['acrobatics' => 8, 'athletics' => 7, 'stealth' => 8],
      'ac' => 19, 'saves' => ['fort' => 7, 'ref' => 9, 'will' => 7],
      'hp' => 30, 'immunities' => [],
      'weaknesses' => ['light blindness'],
      'resistances' => [],
      'speeds' => ['land' => 30],
      'attacks' => [
        ['name' => 'rapier', 'type' => 'melee', 'bonus' => 10, 'damage' => '1d6+3 piercing', 'traits' => ['deadly d8', 'disarm', 'finesse']],
        ['name' => 'hand crossbow', 'type' => 'ranged', 'bonus' => 10, 'damage' => '1d6 piercing', 'range' => 60, 'traits' => ['agile'], 'effect' => 'drow poison DC 17'],
      ],
      'abilities' => ['light blindness', 'drow poison (sleep, DC 17)', 'sneak attack 1d6'],
      'xp_award' => 20,
    ],

    // ── LEVEL 3 ─────────────────────────────────────────────────────────────

    'hobgoblin_soldier' => [
      'id' => 'hobgoblin_soldier', 'name' => 'Hobgoblin Soldier', 'level' => 3,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['goblin', 'hobgoblin', 'humanoid'],
      'role' => 'brute',
      'perception' => 9, 'senses' => ['darkvision'],
      'languages' => ['goblin'],
      'skills' => ['athletics' => 10, 'intimidation' => 8, 'stealth' => 6],
      'ac' => 20, 'saves' => ['fort' => 10, 'ref' => 8, 'will' => 7],
      'hp' => 45, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'longsword', 'type' => 'melee', 'bonus' => 12, 'damage' => '1d8+5 slashing', 'traits' => ['versatile P']],
        ['name' => 'javelin', 'type' => 'ranged', 'bonus' => 10, 'damage' => '1d6+5 piercing', 'range' => 30, 'traits' => []],
      ],
      'abilities' => ['squad tactics (+2 AC when adjacent to 2+ allies)'],
      'xp_award' => 30,
    ],

    'ogre' => [
      'id' => 'ogre', 'name' => 'Ogre', 'level' => 3,
      'rarity' => 'common', 'size' => 'large',
      'traits' => ['giant', 'humanoid'],
      'role' => 'brute',
      'perception' => 7, 'senses' => ['low-light vision'],
      'languages' => ['jotun'],
      'skills' => ['athletics' => 11, 'intimidation' => 6],
      'ac' => 17, 'saves' => ['fort' => 11, 'ref' => 6, 'will' => 8],
      'hp' => 55, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'greatclub', 'type' => 'melee', 'bonus' => 12, 'damage' => '1d10+7 bludgeoning', 'traits' => ['backswing', 'shove', 'reach 10']],
        ['name' => 'javelin', 'type' => 'ranged', 'bonus' => 8, 'damage' => '1d6+5 piercing', 'range' => 30, 'traits' => []],
      ],
      'abilities' => ['iron gut (resist nauseated 5)', 'knockdown on critical hit'],
      'xp_award' => 30,
    ],

    'cave_bear' => [
      'id' => 'cave_bear', 'name' => 'Cave Bear', 'level' => 3,
      'rarity' => 'common', 'size' => 'large',
      'traits' => ['animal'],
      'role' => 'brute',
      'perception' => 9, 'senses' => ['low-light vision', 'scent 30 ft'],
      'languages' => [],
      'skills' => ['athletics' => 12, 'survival' => 9],
      'ac' => 19, 'saves' => ['fort' => 12, 'ref' => 9, 'will' => 7],
      'hp' => 55, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 35],
      'attacks' => [
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 13, 'damage' => '1d10+6 piercing', 'traits' => []],
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 13, 'damage' => '1d8+6 slashing', 'traits' => ['agile'], 'effect' => 'grab'],
      ],
      'abilities' => ['grab', 'mauler (1 action follow-up claw)', 'bear hug constrict 1d8+6 DC 19'],
      'xp_award' => 30,
    ],

    'shadow' => [
      'id' => 'shadow', 'name' => 'Shadow', 'level' => 3,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['incorporeal', 'shadow', 'undead'],
      'role' => 'controller',
      'perception' => 9, 'senses' => ['darkvision'],
      'languages' => [],
      'skills' => ['athletics' => 8, 'stealth' => 11],
      'ac' => 18, 'saves' => ['fort' => 8, 'ref' => 11, 'will' => 9],
      'hp' => 24,
      'immunities' => ['death effects', 'disease', 'mental', 'paralyzed', 'poison', 'precision', 'unconscious'],
      'weaknesses' => ['positive 6'],
      'resistances' => ['all damage 5 (except force, ghost touch, or positive; double weakness to positive)'],
      'speeds' => ['land' => 40, 'fly' => 40],
      'attacks' => [
        ['name' => 'shadow hand', 'type' => 'melee', 'bonus' => 11, 'damage' => '1d10 negative + strength drain', 'traits' => ['finesse'], 'effect' => 'DC 19 Fort or drained 1'],
      ],
      'abilities' => ['shadow blend (hide in dim light as free action)', 'create spawn (killed by shadow becomes new shadow)'],
      'xp_award' => 30,
    ],

    'rust_monster' => [
      'id' => 'rust_monster', 'name' => 'Rust Monster', 'level' => 3,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['beast'],
      'role' => 'controller',
      'perception' => 9, 'senses' => ['darkvision', 'metal scent 30 ft'],
      'languages' => [],
      'skills' => ['athletics' => 9, 'survival' => 8],
      'ac' => 18, 'saves' => ['fort' => 10, 'ref' => 9, 'will' => 6],
      'hp' => 45, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 35],
      'attacks' => [
        ['name' => 'antenna', 'type' => 'melee', 'bonus' => 11, 'damage' => '0', 'traits' => ['agile', 'finesse', 'reach 10'], 'effect' => 'rust metal object (DC 19 Fort for attended objects)'],
        ['name' => 'bite', 'type' => 'melee', 'bonus' => 11, 'damage' => '1d8+4 piercing', 'traits' => []],
      ],
      'abilities' => ['metal scent (detect metal 30 ft)', 'rust (destroys non-magical metal objects)', 'consume metal (eat rusted metal for HP recovery)'],
      'xp_award' => 30,
    ],

    // ── LEVEL 4 ─────────────────────────────────────────────────────────────

    'wight' => [
      'id' => 'wight', 'name' => 'Wight', 'level' => 4,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['undead', 'wight'],
      'role' => 'brute',
      'perception' => 12, 'senses' => ['darkvision'],
      'languages' => ['necril', 'common'],
      'skills' => ['athletics' => 13, 'intimidation' => 11, 'stealth' => 11],
      'ac' => 22, 'saves' => ['fort' => 12, 'ref' => 10, 'will' => 12],
      'hp' => 70,
      'immunities' => ['death effects', 'disease', 'paralyzed', 'poison', 'unconscious'],
      'weaknesses' => ['positive 10'],
      'resistances' => [],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'longsword', 'type' => 'melee', 'bonus' => 14, 'damage' => '1d8+7 slashing + 1d6 negative', 'traits' => ['versatile P']],
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 14, 'damage' => '1d4+7 slashing + drain life', 'traits' => ['agile'], 'effect' => 'DC 21 Fort or drained 1'],
      ],
      'abilities' => ['drain life (claw: drained 1, DC 21)', 'create spawn (killed by wight\'s drain becomes wight spawn)', 'undead servitude (commands undead of lower level)'],
      'xp_award' => 40,
    ],

    // ── LEVEL 5 ─────────────────────────────────────────────────────────────

    'troll' => [
      'id' => 'troll', 'name' => 'Troll', 'level' => 5,
      'rarity' => 'common', 'size' => 'large',
      'traits' => ['giant', 'troll'],
      'role' => 'brute',
      'perception' => 11, 'senses' => ['darkvision'],
      'languages' => ['jotun'],
      'skills' => ['athletics' => 14, 'intimidation' => 9, 'perception' => 11],
      'ac' => 21, 'saves' => ['fort' => 14, 'ref' => 11, 'will' => 9],
      'hp' => 115, 'immunities' => [],
      'weaknesses' => ['acid 10', 'fire 10'],
      'resistances' => [],
      'speeds' => ['land' => 30],
      'attacks' => [
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 14, 'damage' => '1d10+8 piercing', 'traits' => ['reach 10']],
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 14, 'damage' => '1d8+8 slashing', 'traits' => ['agile', 'reach 10']],
      ],
      'abilities' => ['regeneration 25 (deactivated by acid or fire)', 'rend (if hits with 2 claws in same round)', 'troll anatomy'],
      'xp_award' => 50,
    ],

    'basilisk' => [
      'id' => 'basilisk', 'name' => 'Basilisk', 'level' => 5,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['beast'],
      'role' => 'controller',
      'perception' => 11, 'senses' => ['darkvision'],
      'languages' => [],
      'skills' => ['athletics' => 12, 'stealth' => 10],
      'ac' => 22, 'saves' => ['fort' => 14, 'ref' => 9, 'will' => 11],
      'hp' => 75, 'immunities' => ['petrified'], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 20],
      'attacks' => [
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 14, 'damage' => '2d8+7 piercing', 'traits' => []],
      ],
      'abilities' => ['petrifying gaze (30 ft, DC 22 Fort, slowed 1 then petrified)', 'petrification (active, 1 action, 30 ft cone)'],
      'xp_award' => 50,
    ],

    'guardian_naga' => [
      'id' => 'guardian_naga', 'name' => 'Guardian Naga', 'level' => 5,
      'rarity' => 'uncommon', 'size' => 'large',
      'traits' => ['celestial', 'naga'],
      'role' => 'spellcaster',
      'perception' => 13, 'senses' => ['darkvision'],
      'languages' => ['celestial', 'common'],
      'skills' => ['acrobatics' => 11, 'arcana' => 12, 'diplomacy' => 13, 'intimidation' => 13],
      'ac' => 22, 'saves' => ['fort' => 11, 'ref' => 13, 'will' => 14],
      'hp' => 80, 'immunities' => [], 'weaknesses' => [], 'resistances' => [],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'bite', 'type' => 'melee', 'bonus' => 12, 'damage' => '1d8+5 piercing', 'traits' => [], 'effect' => 'poison: naga venom DC 22'],
        ['name' => 'spit', 'type' => 'ranged', 'bonus' => 12, 'damage' => '0', 'range' => 30, 'traits' => [], 'effect' => 'poison: naga venom DC 22'],
      ],
      'abilities' => ['naga venom (DC 22)', 'divine innate spells (heal, holy cascade, spiritual guardian at will)', 'guardian\'s curse'],
      'xp_award' => 50,
    ],

    // ── LEVEL 6 ─────────────────────────────────────────────────────────────

    'wraith' => [
      'id' => 'wraith', 'name' => 'Wraith', 'level' => 6,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['incorporeal', 'undead', 'wraith'],
      'role' => 'controller',
      'perception' => 14, 'senses' => ['darkvision'],
      'languages' => ['necril'],
      'skills' => ['intimidation' => 15, 'stealth' => 16],
      'ac' => 23, 'saves' => ['fort' => 11, 'ref' => 15, 'will' => 14],
      'hp' => 70,
      'immunities' => ['death effects', 'disease', 'paralyzed', 'poison', 'precision', 'unconscious'],
      'weaknesses' => ['positive 10'],
      'resistances' => ['all 5 (except force, ghost touch, positive)'],
      'speeds' => ['fly' => 40],
      'attacks' => [
        ['name' => 'spectral hand', 'type' => 'melee', 'bonus' => 16, 'damage' => '3d6 negative', 'traits' => ['finesse'], 'effect' => 'drain life DC 24'],
      ],
      'abilities' => ['drain life (DC 24 Fort, drained 1d4)', 'create spawn', 'sunlight powerlessness'],
      'xp_award' => 60,
    ],

    'mummy_guardian' => [
      'id' => 'mummy_guardian', 'name' => 'Mummy Guardian', 'level' => 6,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['mummy', 'undead'],
      'role' => 'brute',
      'perception' => 13, 'senses' => ['darkvision'],
      'languages' => ['necril', 'ancient osiriani'],
      'skills' => ['athletics' => 15, 'intimidation' => 13, 'stealth' => 12],
      'ac' => 23, 'saves' => ['fort' => 14, 'ref' => 10, 'will' => 14],
      'hp' => 95,
      'immunities' => ['death effects', 'disease', 'paralyzed', 'poison', 'unconscious'],
      'weaknesses' => ['fire 10'],
      'resistances' => [],
      'speeds' => ['land' => 20],
      'attacks' => [
        ['name' => 'fist', 'type' => 'melee', 'bonus' => 16, 'damage' => '2d6+8 bludgeoning', 'traits' => [], 'effect' => 'mummy rot DC 23'],
      ],
      'abilities' => ['despair aura (30 ft, DC 22 Will or frightened 1)', 'mummy rot (DC 23, disease)', 'sacrilegious spite'],
      'xp_award' => 60,
    ],

    'babau' => [
      'id' => 'babau', 'name' => 'Babau', 'level' => 6,
      'rarity' => 'common', 'size' => 'medium',
      'traits' => ['demon', 'fiend'],
      'role' => 'skirmisher',
      'perception' => 14, 'senses' => ['darkvision'],
      'languages' => ['abyssal', 'celestial', 'draconic'],
      'skills' => ['acrobatics' => 12, 'athletics' => 16, 'religion' => 12, 'stealth' => 15],
      'ac' => 24, 'saves' => ['fort' => 13, 'ref' => 15, 'will' => 14],
      'hp' => 95,
      'immunities' => ['electricity', 'poison'],
      'weaknesses' => ['cold iron 5', 'good 5'],
      'resistances' => ['acid 10', 'cold 10', 'fire 10'],
      'speeds' => ['land' => 25],
      'attacks' => [
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 15, 'damage' => '1d12+8 slashing', 'traits' => ['agile', 'finesse']],
        ['name' => 'gore', 'type' => 'melee', 'bonus' => 15, 'damage' => '2d6+8 piercing', 'traits' => []],
      ],
      'abilities' => ['blood drain (1 action, grabbed target DC 23)', 'sneak attack 2d6', 'caustic mucus (slime coat, acid damage on contact)'],
      'xp_award' => 60,
    ],

    'xorn' => [
      'id' => 'xorn', 'name' => 'Xorn', 'level' => 6,
      'rarity' => 'uncommon', 'size' => 'medium',
      'traits' => ['earth', 'elemental', 'xorn'],
      'role' => 'brute',
      'perception' => 16, 'senses' => ['darkvision', 'tremorsense 30 ft'],
      'languages' => ['terran'],
      'skills' => ['athletics' => 15, 'stealth' => 13],
      'ac' => 23, 'saves' => ['fort' => 15, 'ref' => 11, 'will' => 13],
      'hp' => 95,
      'immunities' => [],
      'weaknesses' => [],
      'resistances' => ['physical 5 (except adamantine)'],
      'speeds' => ['land' => 20, 'burrow' => 20],
      'attacks' => [
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 15, 'damage' => '2d6+9 slashing', 'traits' => ['agile', 'reach 5']],
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 15, 'damage' => '2d10+9 piercing', 'traits' => []],
      ],
      'abilities' => ['earth glide (burrow through stone)', 'gem sense (smell gems/precious metals 60 ft)'],
      'xp_award' => 60,
    ],

    'drider' => [
      'id' => 'drider', 'name' => 'Drider', 'level' => 6,
      'rarity' => 'uncommon', 'size' => 'large',
      'traits' => ['aberration', 'drow', 'elf'],
      'role' => 'spellcaster',
      'perception' => 15, 'senses' => ['darkvision'],
      'languages' => ['elven', 'undercommon'],
      'skills' => ['acrobatics' => 14, 'arcana' => 14, 'stealth' => 14],
      'ac' => 23, 'saves' => ['fort' => 13, 'ref' => 15, 'will' => 14],
      'hp' => 80,
      'immunities' => [],
      'weaknesses' => ['light blindness'],
      'resistances' => [],
      'speeds' => ['land' => 25, 'climb' => 25],
      'attacks' => [
        ['name' => 'falchion', 'type' => 'melee', 'bonus' => 14, 'damage' => '1d10+7 slashing', 'traits' => ['forceful', 'sweep']],
        ['name' => 'fangs', 'type' => 'melee', 'bonus' => 14, 'damage' => '1d4+7 piercing', 'traits' => [], 'effect' => 'poison: drider venom DC 23'],
        ['name' => 'shortbow', 'type' => 'ranged', 'bonus' => 14, 'damage' => '1d6 piercing', 'range' => 60, 'traits' => []],
      ],
      'abilities' => ['web line', 'drider venom (DC 23)', 'occult innate spells (darkness, faerie fire, levitate)'],
      'xp_award' => 60,
    ],

    // ── LEVEL 7 ─────────────────────────────────────────────────────────────

    'vampire_spawn' => [
      'id' => 'vampire_spawn', 'name' => 'Vampire Spawn', 'level' => 7,
      'rarity' => 'uncommon', 'size' => 'medium',
      'traits' => ['undead', 'vampire'],
      'role' => 'controller',
      'perception' => 15, 'senses' => ['darkvision'],
      'languages' => ['common', 'necril'],
      'skills' => ['acrobatics' => 14, 'athletics' => 16, 'deception' => 13, 'stealth' => 16],
      'ac' => 25, 'saves' => ['fort' => 14, 'ref' => 17, 'will' => 15],
      'hp' => 100,
      'immunities' => ['death effects', 'disease', 'paralyzed', 'poison', 'unconscious'],
      'weaknesses' => ['positive 10', 'silver 10', 'sunlight (destroy on exposure)'],
      'resistances' => ['physical 10 (except silver or magical)'],
      'speeds' => ['land' => 25, 'climb' => 25],
      'attacks' => [
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 18, 'damage' => '2d6+10 piercing', 'traits' => [], 'effect' => 'drink blood DC 25'],
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 18, 'damage' => '1d8+10 slashing', 'traits' => ['agile']],
      ],
      'abilities' => ['drink blood (drained 2, DC 25)', 'mist escape (gaseous form on reduced to 0 HP, flee to coffin)', 'spider climb', 'dominate (1/round, visual, DC 23 Will)'],
      'xp_award' => 70,
    ],

    // ── LEVEL 8 ─────────────────────────────────────────────────────────────

    'stone_golem' => [
      'id' => 'stone_golem', 'name' => 'Stone Golem', 'level' => 8,
      'rarity' => 'uncommon', 'size' => 'large',
      'traits' => ['construct', 'golem', 'mindless'],
      'role' => 'brute',
      'perception' => 13, 'senses' => ['darkvision'],
      'languages' => [],
      'skills' => ['athletics' => 20],
      'ac' => 27, 'saves' => ['fort' => 18, 'ref' => 13, 'will' => 16],
      'hp' => 135,
      'immunities' => ['bleed', 'death effects', 'disease', 'doomed', 'drained', 'fatigued', 'healing', 'magic (arcane and primal)', 'mental', 'necromancy', 'nonlethal', 'paralyzed', 'poison', 'sickened', 'unconscious'],
      'weaknesses' => [],
      'resistances' => ['physical 10 (except adamantine)'],
      'speeds' => ['land' => 20],
      'attacks' => [
        ['name' => 'fist', 'type' => 'melee', 'bonus' => 20, 'damage' => '2d10+11 bludgeoning', 'traits' => ['reach 10']],
      ],
      'abilities' => ['golem antimagic (immune to arcane/primal; vulnerable to transmutation)', 'slow (1 action, 10 ft emanation, DC 26 Fort or slowed 1)', 'powerful blows'],
      'xp_award' => 80,
    ],

    'roper' => [
      'id' => 'roper', 'name' => 'Roper', 'level' => 8,
      'rarity' => 'common', 'size' => 'large',
      'traits' => ['aberration'],
      'role' => 'controller',
      'perception' => 18, 'senses' => ['darkvision'],
      'languages' => ['aklo', 'undercommon'],
      'skills' => ['athletics' => 18, 'stealth' => 16],
      'ac' => 26, 'saves' => ['fort' => 18, 'ref' => 13, 'will' => 16],
      'hp' => 140,
      'immunities' => [],
      'weaknesses' => ['fire 10'],
      'resistances' => ['cold 10', 'electricity 10'],
      'speeds' => ['land' => 10, 'climb' => 10],
      'attacks' => [
        ['name' => 'jaws', 'type' => 'melee', 'bonus' => 19, 'damage' => '2d10+12 piercing', 'traits' => []],
        ['name' => 'strand', 'type' => 'melee', 'bonus' => 19, 'damage' => '3d6 slashing', 'traits' => ['reach 50'], 'effect' => 'grab + drain strength'],
      ],
      'abilities' => ['6 strands (reach 50, grab, drain strength)', 'pull in (grabbed creature)', 'roper anatomy', 'stone camouflage'],
      'xp_award' => 80,
    ],

    'umber_hulk' => [
      'id' => 'umber_hulk', 'name' => 'Umber Hulk', 'level' => 8,
      'rarity' => 'uncommon', 'size' => 'huge',
      'traits' => ['beast'],
      'role' => 'brute',
      'perception' => 16, 'senses' => ['darkvision', 'tremorsense 60 ft'],
      'languages' => ['umber hulk'],
      'skills' => ['athletics' => 20, 'stealth' => 14],
      'ac' => 27, 'saves' => ['fort' => 19, 'ref' => 14, 'will' => 16],
      'hp' => 140,
      'immunities' => [],
      'weaknesses' => [],
      'resistances' => [],
      'speeds' => ['land' => 25, 'burrow' => 20],
      'attacks' => [
        ['name' => 'claw', 'type' => 'melee', 'bonus' => 20, 'damage' => '2d10+11 slashing', 'traits' => ['agile']],
        ['name' => 'mandibles', 'type' => 'melee', 'bonus' => 20, 'damage' => '2d6+11 piercing', 'traits' => []],
      ],
      'abilities' => ['confusing gaze (30 ft, DC 26 Will or confused for 1 round)', 'rage (when below half HP, gains +2 to attacks)', 'tunneler'],
      'xp_award' => 80,
    ],

    'drow_priestess' => [
      'id' => 'drow_priestess', 'name' => 'Drow Priestess', 'level' => 8,
      'rarity' => 'uncommon', 'size' => 'medium',
      'traits' => ['drow', 'elf', 'humanoid'],
      'role' => 'spellcaster',
      'perception' => 17, 'senses' => ['darkvision'],
      'languages' => ['abyssal', 'elven', 'undercommon'],
      'skills' => ['arcana' => 15, 'deception' => 17, 'intimidation' => 17, 'religion' => 18, 'stealth' => 15],
      'ac' => 25, 'saves' => ['fort' => 14, 'ref' => 17, 'will' => 19],
      'hp' => 115,
      'immunities' => [],
      'weaknesses' => ['light blindness'],
      'resistances' => [],
      'speeds' => ['land' => 30],
      'attacks' => [
        ['name' => 'staff of lolth', 'type' => 'melee', 'bonus' => 16, 'damage' => '1d6+8 bludgeoning', 'traits' => ['two-hand d8']],
        ['name' => 'hand crossbow', 'type' => 'ranged', 'bonus' => 17, 'damage' => '1d6 piercing', 'range' => 60, 'traits' => [], 'effect' => 'drow poison DC 24'],
      ],
      'abilities' => ['light blindness', 'drow poison (sleep DC 24)', 'divine spells (harm, divine wrath, blade barrier, divine vessel at 4th rank)', 'spider climb', 'web'],
      'xp_award' => 80,
    ],

  ];

  // ---------------------------------------------------------------------------
  // Creature Identification — trait-to-skill mapping (PF2e Core p.235)
  // ---------------------------------------------------------------------------

  /**
   * Maps creature trait groups to the Recall Knowledge skill(s) that apply.
   *
   * Each value is an array of one or more skill IDs (lowercase).
   * Multi-skill entries mean the character may use any ONE of the listed skills.
   * An empty string key ('') captures unknown/unmapped types → GM Lore fallback.
   *
   * PF2e Core Rulebook (Fourth Printing), Chapter 10, p.235.
   */
  public const CREATURE_TRAIT_SKILLS = [
    // Single-skill groups
    'aberration'  => ['arcana'],
    'construct'   => ['arcana'],
    'humanoid'    => ['arcana'],
    'ooze'        => ['arcana'],
    'animal'      => ['nature'],
    'beast'       => ['nature'],
    'fungus'      => ['nature'],
    'plant'       => ['nature'],
    'celestial'   => ['religion'],
    'fiend'       => ['religion'],
    'monitor'     => ['religion'],
    'undead'      => ['religion'],
    // Multi-skill groups (character chooses one)
    'dragon'      => ['arcana', 'nature'],
    'elemental'   => ['arcana', 'nature'],
    'fey'         => ['nature', 'occultism'],
    'spirit'      => ['occultism'],
    // Occultism-only extras
    'astral'      => ['occultism'],
    'dream'       => ['occultism'],
    'psychic'     => ['occultism'],
    // Giant / giant-adjacent (treated as humanoid lore group in many tables)
    'giant'       => ['arcana'],
  ];

  /**
   * Return the valid Recall Knowledge skills for a creature's trait list.
   *
   * An appropriate Lore subcategory is always appended as a fallback per rules.
   * If no mapped trait is found, returns ['lore_gm'] so the GM can adjudicate.
   *
   * @param string[] $traits  Lowercase trait strings from the creature stat block.
   *
   * @return string[]  Deduplicated list of valid skill IDs (lowercase).
   */
  public static function recallKnowledgeSkillsForTraits(array $traits): array {
    $skills = [];
    foreach ($traits as $trait) {
      $trait = strtolower(trim($trait));
      if (isset(self::CREATURE_TRAIT_SKILLS[$trait])) {
        foreach (self::CREATURE_TRAIT_SKILLS[$trait] as $skill) {
          $skills[$skill] = TRUE;
        }
      }
    }
    if (empty($skills)) {
      return ['lore_gm'];
    }
    // Always allow an appropriate Lore subcategory as well.
    $skills['lore_gm'] = TRUE;
    return array_keys($skills);
  }

  protected Connection $db;
  protected RecallKnowledgeService $recallKnowledge;

  // ---------------------------------------------------------------------------
  // Degree of success constants
  // ---------------------------------------------------------------------------

  const DEGREE_CRIT_SUCCESS  = 'critical_success';
  const DEGREE_SUCCESS       = 'success';
  const DEGREE_FAILURE       = 'failure';
  const DEGREE_CRIT_FAILURE  = 'critical_failure';

  // revealed_info_level values stored in dc_creature_id_attempts
  const REVEAL_NONE    = 'none';
  const REVEAL_PARTIAL = 'partial';
  const REVEAL_FULL    = 'full';

  public function __construct(
    Connection $database,
    RecallKnowledgeService $recall_knowledge
  ) {
    $this->db              = $database;
    $this->recallKnowledge = $recall_knowledge;
  }

  // ---------------------------------------------------------------------------
  // Primary entry point
  // ---------------------------------------------------------------------------

  /**
   * Attempt to identify a creature via Recall Knowledge.
   *
   * @param array  $character_state  Full character state array.
   * @param string $creature_id      Key into self::CREATURES.
   * @param string $skill            Skill used ('arcana', 'nature', etc.).
   * @param int    $roll             Raw d20 result (before modifiers).
   * @param int    $skill_bonus      Total skill modifier (stat + proficiency + misc).
   *
   * @return array{
   *   success: bool,
   *   degree: string,
   *   dc: int,
   *   roll: int,
   *   total: int,
   *   valid_skills: string[],
   *   reveal: array|null,
   *   error: string|null
   * }
   */
  public function attemptIdentification(
    array $character_state,
    string $creature_id,
    string $skill,
    int $roll,
    int $skill_bonus
  ): array {
    $creature = self::CREATURES[$creature_id] ?? NULL;
    if ($creature === NULL) {
      return $this->errorResult("Unknown creature: {$creature_id}");
    }

    // Validate skill choice.
    $valid_skills = self::recallKnowledgeSkillsForTraits(
      $creature['traits'] ?? []
    );
    $skill_lc = strtolower(trim($skill));
    if (!$this->isValidSkill($skill_lc, $valid_skills)) {
      return $this->errorResult(
        "Skill '{$skill}' is not applicable to this creature type. " .
        'Valid skills: ' . implode(', ', $valid_skills),
        ['valid_skills' => $valid_skills]
      );
    }

    // Compute DC.
    $level    = (int) ($creature['level'] ?? 0);
    $rarity   = strtolower($creature['rarity'] ?? 'common');
    $dc_data  = $this->recallKnowledge->computeDc('creature', $level, $rarity);
    $dc       = $dc_data['dc'];

    // Compute total and resolve degree.
    $total  = $roll + $skill_bonus;
    $degree = $this->resolveDegree($total, $dc);

    // Build reveal payload.
    $char_id = $character_state['character_id'] ?? ($character_state['id'] ?? NULL);
    $reveal  = $this->buildReveal($creature, $degree);

    // Record attempt.
    if ($char_id !== NULL) {
      $this->recordAttempt((string) $char_id, $creature_id, $degree, $reveal);
    }

    return [
      'success'      => in_array($degree, [self::DEGREE_SUCCESS, self::DEGREE_CRIT_SUCCESS], TRUE),
      'degree'       => $degree,
      'dc'           => $dc,
      'roll'         => $roll,
      'total'        => $total,
      'valid_skills' => $valid_skills,
      'reveal'       => $reveal,
      'error'        => NULL,
    ];
  }

  /**
   * Get stored identification data for a character+creature pair.
   *
   * @return array|null  Most recent attempt row, or NULL if none exists.
   */
  public function getAttemptRecord(string $character_id, string $creature_id): ?array {
    $row = $this->db->select('dc_creature_id_attempts', 'a')
      ->fields('a')
      ->condition('character_id', $character_id)
      ->condition('creature_id', $creature_id)
      ->orderBy('attempted_at', 'DESC')
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();

    return $row ?: NULL;
  }

  // ---------------------------------------------------------------------------
  // Degree of success
  // ---------------------------------------------------------------------------

  /**
   * Compute degree of success using PF2e rules (±10 from DC = crit).
   *
   * @param int $total  d20 + all modifiers.
   * @param int $dc     Target difficulty class.
   *
   * @return string  One of the DEGREE_* constants.
   */
  public function resolveDegree(int $total, int $dc): string {
    if ($total >= $dc + 10) {
      return self::DEGREE_CRIT_SUCCESS;
    }
    if ($total >= $dc) {
      return self::DEGREE_SUCCESS;
    }
    if ($total <= $dc - 10) {
      return self::DEGREE_CRIT_FAILURE;
    }
    return self::DEGREE_FAILURE;
  }

  // ---------------------------------------------------------------------------
  // Reveal builders
  // ---------------------------------------------------------------------------

  /**
   * Build the reveal payload based on degree of success.
   *
   * Critical Failure: returns a plausible but misleading stat block.
   *   The caller/UI must present this as if it were true — no failure flag.
   * Failure: returns NULL (no information).
   * Success: returns a partial reveal (name, traits, 1–2 abilities).
   * Critical Success: returns a full reveal plus a bonus fact.
   *
   * @param array  $creature  Stat block from self::CREATURES.
   * @param string $degree    DEGREE_* constant.
   *
   * @return array|null
   */
  public function buildReveal(array $creature, string $degree): ?array {
    switch ($degree) {
      case self::DEGREE_CRIT_SUCCESS:
        return $this->buildFullReveal($creature, include_bonus_fact: TRUE);

      case self::DEGREE_SUCCESS:
        return $this->buildPartialReveal($creature);

      case self::DEGREE_FAILURE:
        return NULL;

      case self::DEGREE_CRIT_FAILURE:
        return $this->buildMisleadingReveal($creature);
    }
    return NULL;
  }

  /**
   * Full reveal: all stat block fields + one bonus fact.
   */
  protected function buildFullReveal(array $creature, bool $include_bonus_fact): array {
    $reveal = [
      'reveal_level'   => self::REVEAL_FULL,
      'id'             => $creature['id'],
      'name'           => $creature['name'],
      'level'          => $creature['level'],
      'rarity'         => $creature['rarity'],
      'size'           => $creature['size'] ?? NULL,
      'traits'         => $creature['traits'] ?? [],
      'ac'             => $creature['ac'] ?? NULL,
      'hp'             => $creature['hp'] ?? NULL,
      'saves'          => $creature['saves'] ?? [],
      'speeds'         => $creature['speeds'] ?? [],
      'attacks'        => $creature['attacks'] ?? [],
      'abilities'      => $creature['abilities'] ?? [],
      'immunities'     => $creature['immunities'] ?? [],
      'weaknesses'     => $creature['weaknesses'] ?? [],
      'resistances'    => $creature['resistances'] ?? [],
      'senses'         => $creature['senses'] ?? [],
      'languages'      => $creature['languages'] ?? [],
      'skills'         => $creature['skills'] ?? [],
      'perception'     => $creature['perception'] ?? NULL,
    ];

    if ($include_bonus_fact) {
      $reveal['bonus_fact'] = $this->extractBonusFact($creature);
    }

    return $reveal;
  }

  /**
   * Partial reveal: name, level, traits, and up to 2 abilities.
   */
  protected function buildPartialReveal(array $creature): array {
    $abilities = array_slice($creature['abilities'] ?? [], 0, 2);
    return [
      'reveal_level' => self::REVEAL_PARTIAL,
      'id'           => $creature['id'],
      'name'         => $creature['name'],
      'level'        => $creature['level'],
      'rarity'       => $creature['rarity'],
      'traits'       => $creature['traits'] ?? [],
      'abilities'    => $abilities,
    ];
  }

  /**
   * Misleading reveal: fabricated values for AC, HP, saves, and abilities.
   *
   * The creature name and traits are shown truthfully (player knows what they
   * are looking at); only numeric stats and abilities are falsified.
   * The internal log marks this as a crit-fail.
   */
  protected function buildMisleadingReveal(array $creature): array {
    $real_ac  = (int) ($creature['ac']  ?? 14);
    $real_hp  = (int) ($creature['hp']  ?? 20);
    $fake_ac  = $real_ac  + ($real_ac  > 12 ? -3 : 3);
    $fake_hp  = $real_hp  + ($real_hp  > 20 ? -10 : 10);

    $real_saves   = $creature['saves'] ?? [];
    $fake_saves   = [];
    foreach ($real_saves as $save => $val) {
      $fake_saves[$save] = (int) $val + (((int) $val) > 4 ? -3 : 3);
    }

    $abilities = $creature['abilities'] ?? [];
    $fake_abilities = empty($abilities)
      ? ['regeneration 5']
      : ['resistant to bludgeoning (5)'];

    return [
      'reveal_level'   => self::REVEAL_PARTIAL,
      '_misleading'    => TRUE,   // internal marker — must NOT be sent to player UI
      'id'             => $creature['id'],
      'name'           => $creature['name'],
      'level'          => $creature['level'],
      'rarity'         => $creature['rarity'],
      'traits'         => $creature['traits'] ?? [],
      'ac'             => $fake_ac,
      'hp'             => $fake_hp,
      'saves'          => $fake_saves,
      'abilities'      => $fake_abilities,
    ];
  }

  /**
   * Extract a bonus fact (first non-trivial entry from weaknesses, abilities,
   * or resistances).  Falls back to AC value if nothing else is available.
   */
  protected function extractBonusFact(array $creature): array {
    if (!empty($creature['weaknesses'])) {
      $entry = reset($creature['weaknesses']);
      return ['type' => 'weakness', 'detail' => $entry];
    }
    if (!empty($creature['abilities'])) {
      return ['type' => 'special_ability', 'detail' => $creature['abilities'][0]];
    }
    if (!empty($creature['resistances'])) {
      $entry = reset($creature['resistances']);
      return ['type' => 'resistance', 'detail' => $entry];
    }
    return ['type' => 'stat', 'detail' => "AC {$creature['ac']}"];
  }

  // ---------------------------------------------------------------------------
  // Attempt tracking
  // ---------------------------------------------------------------------------

  /**
   * Persist an identification attempt to dc_creature_id_attempts.
   */
  protected function recordAttempt(
    string $character_id,
    string $creature_id,
    string $degree,
    ?array $reveal
  ): void {
    if (!$this->db->schema()->tableExists('dc_creature_id_attempts')) {
      return;
    }

    $reveal_level = match ($degree) {
      self::DEGREE_CRIT_SUCCESS => self::REVEAL_FULL,
      self::DEGREE_SUCCESS      => self::REVEAL_PARTIAL,
      default                   => self::REVEAL_NONE,
    };

    $this->db->merge('dc_creature_id_attempts')
      ->keys([
        'character_id' => $character_id,
        'creature_id'  => $creature_id,
      ])
      ->fields([
        'degree'             => $degree,
        'revealed_info_level'=> $reveal_level,
        'reveal_data'        => $reveal !== NULL ? json_encode($reveal) : NULL,
        'attempted_at'       => \Drupal::time()->getCurrentTime(),
      ])
      ->execute();
  }

  // ---------------------------------------------------------------------------
  // Helpers
  // ---------------------------------------------------------------------------

  /**
   * Returns TRUE if $skill is in the valid list or matches a Lore subcategory.
   */
  protected function isValidSkill(string $skill, array $valid_skills): bool {
    if (in_array($skill, $valid_skills, TRUE)) {
      return TRUE;
    }
    // Allow any "lore_*" skill when lore_gm is valid.
    if (in_array('lore_gm', $valid_skills, TRUE) && str_starts_with($skill, 'lore_')) {
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Build a standard error result array.
   */
  protected function errorResult(string $message, array $extra = []): array {
    return array_merge([
      'success'      => FALSE,
      'degree'       => NULL,
      'dc'           => NULL,
      'roll'         => NULL,
      'total'        => NULL,
      'valid_skills' => [],
      'reveal'       => NULL,
      'error'        => $message,
    ], $extra);
  }

}
