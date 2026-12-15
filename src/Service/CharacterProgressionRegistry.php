<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Normalizes class advancement data into a planner-friendly registry shape.
 */
class CharacterProgressionRegistry {

  /**
   * PF2e class-specific auto-apply features per level (no player choice required).
   *
   * Keys: class_name → level (int) → ['auto_features' => [...]]
   * Universal advancement (feat slots, ability boosts, skill increases) is computed
   * by getClassAdvancement() and does NOT live here.
   */
  public const CLASS_ADVANCEMENT = [
    'fighter' => [
      1  => ['auto_features' => [
        ['id' => 'attack-of-opportunity', 'name' => 'Attack of Opportunity',
          'description' => 'You react to an opening from a foe. You can use a reaction to make a melee Strike against a triggering creature.'],
        ['id' => 'fighter-weapon-training', 'name' => 'Fighter Weapon Training',
          'description' => 'You are trained with all simple and martial weapons, and with all advanced weapons in one weapon group of your choice.'],
        ['id' => 'shield-block-fighter', 'name' => 'Shield Block (Free Feat)',
          'description' => 'Reaction. Trigger: you have a shield raised and take physical damage. Reduce the damage by your shield\'s Hardness; the shield and you each take any remaining damage after Hardness is applied. The shield takes damage equal to the remaining amount, potentially becoming dented or broken.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'bravery', 'name' => 'Bravery',
          'description' => 'Your Will proficiency increases to Expert and fear effects are reduced when gained.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'fighter-weapon-mastery', 'name' => 'Fighter Weapon Mastery',
          'description' => 'Your proficiency rank with your chosen weapon group increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'selected_weapon_group', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'battlefield-surveyor', 'name' => 'Battlefield Surveyor',
          'description' => 'You gain a +2 circumstance bonus to Perception checks for Initiative.'],
        ['id' => 'weapon-specialization', 'name' => 'Weapon Specialization',
          'description' => 'You deal additional damage equal to half your weapon proficiency rank (minimum 1) with any weapon you are trained in.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'combat-flexibility', 'name' => 'Combat Flexibility',
          'description' => 'Once per day when you prepare, you can gain a fighter feat of 8th level or lower that you don\'t already have.'],
        ['id' => 'juggernaut', 'name' => 'Juggernaut',
          'description' => 'Your Fortitude saving throw proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
        ['key' => 'fortitude', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
        ['key' => 'will', 'rank' => 'master'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'armor-expertise', 'name' => 'Armor Expertise',
          'description' => 'Your armor proficiency increases to Expert for all armor and unarmored defense.'],
        ['id' => 'fighter-expertise', 'name' => 'Fighter Expertise',
          'description' => 'Your class DC and attack rolls with all weapons increase to Expert proficiency.'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmored', 'rank' => 'expert'],
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
        ['key' => 'heavy_armor', 'rank' => 'expert'],
        ['key' => 'class_dc', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'expert'],
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
        ['key' => 'will', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
        ['key' => 'perception', 'rank' => 'master'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'weapon-legend', 'name' => 'Weapon Legend',
          'description' => 'Your proficiency with your chosen weapon group increases to Legendary, and simple/martial weapons increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'selected_weapon_group', 'rank' => 'legendary'],
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'martial_weapons', 'rank' => 'master'],
        ['key' => 'advanced_weapons', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'medium_armor', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'evasion', 'name' => 'Evasion',
          'description' => 'Your Reflex proficiency increases to Master.'],
        ['id' => 'greater-weapon-specialization', 'name' => 'Greater Weapon Specialization',
          'description' => 'Your additional damage from Weapon Specialization increases to your full proficiency rank.'],
        ['id' => 'improved-flexibility', 'name' => 'Improved Flexibility',
          'description' => 'Combat Flexibility can prepare two temporary Fighter feats during daily preparation.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'legendary'],
        ['key' => 'spell_dc', 'rank' => 'legendary'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'armor-mastery', 'name' => 'Armor Mastery',
          'description' => 'Your armor proficiency increases to Master for all armor and unarmored defense.'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmored', 'rank' => 'master'],
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'medium_armor', 'rank' => 'master'],
        ['key' => 'heavy_armor', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'legendary'],
        ['key' => 'spell_dc', 'rank' => 'legendary'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'versatile-legend', 'name' => 'Versatile Legend',
          'description' => 'Your proficiency with simple and martial weapons increases to Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'legendary'],
        ['key' => 'martial_weapons', 'rank' => 'legendary'],
        ['key' => 'unarmed', 'rank' => 'legendary'],
        ['key' => 'class_dc', 'rank' => 'master'],
        ['key' => 'advanced_weapons', 'rank' => 'master'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'legendary'],
        ['key' => 'spell_dc', 'rank' => 'legendary'],
      ]],
    ],
    'wizard' => [
      1  => ['auto_features' => [
        ['id' => 'arcane-spellcasting', 'name' => 'Arcane Spellcasting',
          'description' => 'You can cast arcane spells using the Cast a Spell activity. Your spellcasting ability modifier is Intelligence. You prepare spells each morning from your spellbook.'],
        ['id' => 'arcane-school', 'name' => 'Arcane School',
          'description' => 'Choose one of 8 arcane schools (Abjuration, Conjuration, Divination, Enchantment, Evocation, Illusion, Necromancy, Transmutation) or be a Universalist. Specialist schools grant 1 extra spell slot per rank (for school spells) and 2 focus spells. Universalist gains Hand of the Apprentice.'],
        ['id' => 'arcane-bond', 'name' => 'Arcane Bond',
          'description' => 'Choose a bonded item or a familiar. The bond fuels Drain Bonded Item. Bonded item: once per day recover one expended spell slot. Familiar: assists spellcasting and can Drain the bond on your behalf.'],
        ['id' => 'arcane-thesis', 'name' => 'Arcane Thesis',
          'description' => 'Choose one arcane thesis at L1: Spell Blending (merge 2 same-rank slots into 1 higher-rank slot), Spell Substitution (swap prepared spells in 10 minutes), Improved Familiar Attunement (+3 familiar abilities), Experimental Spellshaping (free metamagic feat), or Staff Nexus (begin with makeshift staff).'],
        ['id' => 'drain-bonded-item', 'name' => 'Drain Bonded Item',
          'description' => 'Once per day as a free action, drain your bonded item to recover one expended spell slot of any level.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'lightning-reflexes', 'name' => 'Lightning Reflexes',
          'description' => 'Your Reflex saving throw proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'expert-spellcaster', 'name' => 'Expert Spellcaster',
          'description' => 'Your proficiency ranks for spell attack rolls and spell DCs increase to Expert.'],
        ['id' => 'wizard-weapon-expertise', 'name' => 'Wizard Weapon Expertise',
          'description' => 'Your proficiency rank for your wizard weapons (club, crossbow, dagger, heavy crossbow, staff) increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'magical-fortitude', 'name' => 'Magical Fortitude',
          'description' => 'Your Fortitude saving throw proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'wizard-expertise', 'name' => 'Wizard Expertise',
          'description' => 'Your proficiency ranks for spell attack rolls and spell DCs increase to Master.'],
        ['id' => 'spell-penetration', 'name' => 'Spell Penetration',
          'description' => 'Your spells ignore some amount of spell resistance. Targets take a -2 circumstance penalty to counteract checks against your spells.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'weapon-specialization-wizard', 'name' => 'Weapon Specialization',
          'description' => 'You deal additional damage equal to half your proficiency rank with weapons you are expert in or better.'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'master-spellcaster', 'name' => 'Master Spellcaster',
          'description' => 'Your proficiency ranks for spell attack rolls and spell DCs increase to Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'legendary'],
        ['key' => 'spell_dc', 'rank' => 'legendary'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'resolve', 'name' => 'Resolve',
          'description' => 'Your Will saving throw proficiency increases to Master. When you critically fail a Will save, you fail instead.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'archwizards-spellcraft', 'name' => "Archwizard's Spellcraft",
          'description' => 'You can cast 10th-rank spells. You gain a single 10th-rank spell slot per day.'],
      ]],
    ],
    'rogue' => [
      1  => ['auto_features' => [
        ['id' => 'rogue-racket', 'name' => 'Rogue Racket',
          'description' => 'Choose one racket at L1 (permanent). Ruffian: STR key ability option, Intimidation skill, sneak attack with any simple weapon, crit specialization on sneak crits. Scoundrel: CHA key ability option, Deception skill, critical Feint makes target flat-footed vs all melee attacks until your next turn. Thief: DEX to damage with finesse melee weapons. Eldritch Trickster: INT key ability option, free multiclass spellcasting dedication, Magical Trickster available at L2. Mastermind: INT key ability option, Society plus one knowledge skill, successful Recall Knowledge makes the target flat-footed to your attacks.'],
        ['id' => 'sneak-attack', 'name' => 'Sneak Attack',
          'description' => 'When your target is flat-footed to you, you deal an extra 1d6 precision damage. This increases to 2d6 at L5, 3d6 at L11, 4d6 at L17. Ineffective against creatures without vital organs.'],
        ['id' => 'surprise-attack', 'name' => 'Surprise Attack',
          'description' => 'On the first round of combat, if you rolled Deception or Stealth for initiative, creatures that haven\'t acted are flat-footed to you.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'deny-advantage', 'name' => 'Deny Advantage',
          'description' => 'You aren\'t flat-footed to creatures of equal or lower level.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'sneak-attack-2d6', 'name' => 'Sneak Attack Upgrade (2d6)',
          'description' => 'Your Sneak Attack increases to 2d6 precision damage.'],
        ['id' => 'rogue-weapon-expertise', 'name' => 'Weapon Tricks',
          'description' => 'Simple weapons, rogue weapons, and unarmed attacks increase to Expert; qualifying flat-footed critical hits apply critical specialization.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
        ['key' => 'rapier', 'rank' => 'expert'],
        ['key' => 'sap', 'rank' => 'expert'],
        ['key' => 'shortbow', 'rank' => 'expert'],
        ['key' => 'shortsword', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'evasion', 'name' => 'Evasion',
          'description' => 'Reflex save proficiency increases to Master; successes become critical successes.'],
        ['id' => 'vigilant-senses-rogue', 'name' => 'Vigilant Senses',
          'description' => 'Perception proficiency increases to Master.'],
        ['id' => 'weapon-specialization-rogue', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with Expert weapons/unarmed, +3 at Master, +4 at Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'master'],
        ['key' => 'perception', 'rank' => 'master'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'debilitating-strike', 'name' => 'Debilitating Strike',
          'description' => 'When you hit a flat-footed target with a Strike, apply one debilitation (enfeebled 1, clumsy 1, or flat-footed) until start of your next turn. Mutually exclusive — new debilitation replaces old.'],
        ['id' => 'great-fortitude-rogue', 'name' => 'Great Fortitude',
          'description' => 'Fortitude save proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'sneak-attack-3d6', 'name' => 'Sneak Attack Upgrade (3d6)',
          'description' => 'Your Sneak Attack increases to 3d6 precision damage.'],
        ['id' => 'rogue-expertise', 'name' => 'Rogue Expertise',
          'description' => 'Rogue class DC increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'expert'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'improved-evasion-rogue', 'name' => 'Improved Evasion',
          'description' => 'Reflex proficiency increases to Legendary; critical failures become failures and damaging failures deal half damage.'],
        ['id' => 'incredible-senses-rogue', 'name' => 'Incredible Senses',
          'description' => 'Perception proficiency increases to Legendary.'],
        ['id' => 'light-armor-expertise-rogue', 'name' => 'Light Armor Expertise',
          'description' => 'Light armor and unarmored defense proficiency increases to Expert.'],
        ['id' => 'master-tricks', 'name' => 'Master Tricks',
          'description' => 'Simple weapons, rogue weapons, and unarmed attacks increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'legendary'],
        ['key' => 'perception', 'rank' => 'legendary'],
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
        ['key' => 'rapier', 'rank' => 'master'],
        ['key' => 'sap', 'rank' => 'master'],
        ['key' => 'shortbow', 'rank' => 'master'],
        ['key' => 'shortsword', 'rank' => 'master'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'double-debilitation', 'name' => 'Double Debilitation',
          'description' => 'Apply two Debilitating Strike options simultaneously.'],
        ['id' => 'greater-weapon-specialization-rogue', 'name' => 'Greater Weapon Specialization',
          'description' => '+4 damage with Expert weapons, +6 at Master, +8 at Legendary.'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'sneak-attack-4d6', 'name' => 'Sneak Attack Upgrade (4d6)',
          'description' => 'Your Sneak Attack increases to 4d6 precision damage.'],
        ['id' => 'slippery-mind', 'name' => 'Slippery Mind',
          'description' => 'Will save proficiency increases to Master. Successes on Will saves become critical successes.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'master-strike', 'name' => 'Master Strike',
          'description' => 'When you Sneak Attack a flat-footed creature, after the Strike resolves, the creature must attempt a Fortitude save (class DC). Critical failure: paralyzed for 4 rounds. Failure: paralyzed for 2 rounds. Success: slowed 1 for 1 round. Critical success: unaffected.'],
        ['id' => 'light-armor-mastery-rogue', 'name' => 'Light Armor Mastery',
          'description' => 'Light armor and unarmored defense proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'master'],
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'unarmored', 'rank' => 'master'],
      ]],
    ],
    'cleric' => [
      1  => ['auto_features' => [
        ['id' => 'divine-spellcasting-cleric', 'name' => 'Divine Spellcasting',
          'description' => 'Prepared divine spellcasting using Wisdom. Starts with 5 cantrips and 2 first-level spell slots. Religious symbol replaces somatic and material components. Font slots (1 + CHA modifier) are bonus slots at the highest available spell level, filled with Heal or Harm per deity alignment.'],
        ['id' => 'divine-font', 'name' => 'Divine Font',
          'description' => 'Gain bonus spell slots equal to 1 + Charisma modifier (minimum 1) at your highest available spell level. Good deities grant Healing Font (fill with heal); evil deities grant Harmful Font (fill with harm). Neutral deities: choose one type (Versatile Font feat allows both). Anathema suspends domain spells and deity abilities until atone ritual; regular spellcasting still functions.'],
        ['id' => 'doctrine', 'name' => 'Doctrine',
          'description' => 'Choose Cloistered Cleric (2 initial domain spells, unarmored, faster divine DC progression) or Warpriest (armor training, martial access, slower divine DC progression, Shield of Faith).'],
        ['id' => 'domain-spells', 'name' => 'Domain Spells',
          'description' => 'Gain initial domain spells from your deity\'s domains. Focus pool starts at 1 (max 3). Refocus: 10 minutes of prayer. Cloistered: 2 domains at L1; Warpriest: 1 domain at L1.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'second-doctrine', 'name' => 'Second Doctrine',
          'description' => 'Cloistered: divine spell attack rolls and DCs increase to Expert. Warpriest: gain trained in light armor and shields (if not already); deity\'s favored weapon proficiency increases to Expert.'],
        ['id' => 'lightning-reflexes-cleric', 'name' => 'Lightning Reflexes',
          'description' => 'Reflex save proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'alertness-cleric', 'name' => 'Alertness',
          'description' => 'Perception proficiency increases to Expert.'],
        ['id' => 'expert-spellcaster-cleric', 'name' => 'Expert Spellcaster',
          'description' => 'Warpriest: divine spell attack rolls and DCs increase to Expert (Cloistered already received this at L3).'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'third-doctrine', 'name' => 'Third Doctrine',
          'description' => 'Cloistered: Will save proficiency increases to Master (successes become critical successes). Warpriest: gain trained in medium armor; gain Shield of Faith ability.'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'resolve-cleric', 'name' => 'Resolve',
          'description' => 'Will save proficiency increases to Master (if not already). Successes on Will saves become critical successes.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'fourth-doctrine', 'name' => 'Fourth Doctrine',
          'description' => 'Cloistered: divine spell attack rolls and DCs increase to Master. Warpriest: Fortitude save proficiency increases to Expert; gain Expert proficiency in medium armor.'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'light-armor-expertise-cleric', 'name' => 'Light Armor Expertise',
          'description' => 'Light armor and unarmored defense proficiency increases to Expert.'],
        ['id' => 'weapon-specialization-cleric', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with Expert weapons/unarmed, +3 at Master, +4 at Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'fifth-doctrine', 'name' => 'Fifth Doctrine',
          'description' => 'Cloistered: divine spell attack rolls and DCs increase to Legendary. Warpriest: divine spell attack rolls and DCs increase to Master; medium armor proficiency increases to Master.'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'greater-resolve-cleric', 'name' => 'Greater Resolve',
          'description' => 'Will save proficiency increases to Legendary. Critical failures become failures; failures against damaging effects halve the damage.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'legendary'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'miraculous-spell', 'name' => 'Miraculous Spell',
          'description' => 'Gain one 10th-level divine spell slot per day (prepare any common divine spell of 10th rank). Cannot be used with Quickened Casting or other slot-manipulation features.'],
      ]],
    ],
    'ranger' => [
      1  => ['auto_features' => [
        ['id' => 'hunt-prey', 'name' => 'Hunt Prey',
          'description' => '1-action (free action with certain feats): designate one creature as hunted prey. Only one prey at a time (Double Prey feat allows 2). Benefits: +2 circumstance to Perception checks to Seek/Recall Knowledge vs prey; ignore DC 5 flat check in darkness; ignore prey\'s concealment (not total concealment). Designating a new prey replaces the current.'],
        ['id' => 'hunters-edge', 'name' => "Hunter's Edge",
          'description' => 'L1 permanent subclass choice. Flurry: MAP vs hunted prey is –3/–6 (–2/–4 agile) instead of –5/–10; only vs prey, normal MAP vs others. Precision: first hit per round vs prey deals +1d8 precision damage (only first hit; scales to 2d8 at L11, 3d8 at L19). Outwit: +2 circumstance to Deception/Intimidation/Stealth/Recall Knowledge vs prey; +1 circumstance AC vs prey\'s attacks.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'iron-will-ranger', 'name' => 'Iron Will',
          'description' => 'Will save proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'expert'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'ranger-weapon-expertise', 'name' => 'Ranger Weapon Expertise',
          'description' => 'Proficiency with simple weapons, martial weapons, and unarmed attacks increases to Expert.'],
        ['id' => 'trackless-step', 'name' => 'Trackless Step',
          'description' => 'When moving through natural environments you leave no tracks and cannot be tracked.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'martial_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'evasion-ranger', 'name' => 'Evasion',
          'description' => 'Reflex save proficiency increases to Master. Successes on Reflex saves become critical successes.'],
        ['id' => 'ranger-expertise', 'name' => 'Vigilant Senses',
          'description' => 'Perception proficiency increases to Master.'],
        ['id' => 'weapon-specialization-ranger', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with Expert weapons/unarmed, +3 at Master, +4 at Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'master'],
        ['key' => 'perception', 'rank' => 'master'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'nature-s-edge', 'name' => "Nature's Edge",
          'description' => 'Enemies are flat-footed against your attacks in natural terrain and in difficult terrain you created.'],
        ['id' => 'ranger-expertise', 'name' => 'Ranger Expertise',
          'description' => 'Ranger class DC proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'juggernaut-ranger', 'name' => 'Juggernaut',
          'description' => 'Fortitude save proficiency increases to Master.'],
        ['id' => 'medium-armor-expertise-ranger', 'name' => 'Medium Armor Expertise',
          'description' => 'Light, medium, and unarmored defense increase to Expert.'],
        ['id' => 'wild-stride', 'name' => 'Wild Stride',
          'description' => 'Ignore non-magical difficult terrain movement effects.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'master'],
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'ranger-weapon-mastery', 'name' => 'Weapon Mastery',
          'description' => 'Simple weapons, martial weapons, and unarmed attacks increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'martial_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'greater-weapon-specialization-ranger', 'name' => 'Greater Weapon Specialization',
          'description' => '+4 damage at Expert, +6 at Master, +8 at Legendary.'],
        ['id' => 'improved-evasion-ranger', 'name' => 'Improved Evasion',
          'description' => 'Critical failures on Reflex saves become regular failures.'],
        ['id' => 'incredible-senses-ranger', 'name' => 'Incredible Senses',
          'description' => 'Perception proficiency increases to Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'legendary'],
        ['key' => 'perception', 'rank' => 'legendary'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'masterful-hunter', 'name' => 'Masterful Hunter',
          'description' => "Precision: first hit vs prey now deals +3d8 precision damage (up from +2d8). Flurry and Outwit also receive final-tier upgrades per their tracks."],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'swift-prey-free', 'name' => 'Surge of Pursuit',
          'description' => 'If your first action on your turn is Hunt Prey, use it as a free action.'],
        ['id' => 'second-skin', 'name' => 'Second Skin',
          'description' => 'Light armor, medium armor, and unarmored defense increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'medium_armor', 'rank' => 'master'],
        ['key' => 'unarmored', 'rank' => 'master'],
      ]],
    ],
    'bard' => [
      1  => ['auto_features' => [
        ['id' => 'occult-spellcasting', 'name' => 'Occult Spellcasting',
          'description' => 'Spontaneous occult spellcasting using Charisma. Starts with 5 cantrips + 2 first-level spells. Cantrips auto-heighten to half level rounded up. Instrument can replace somatic, material, and verbal components.'],
        ['id' => 'composition-spells', 'name' => 'Composition Spells',
          'description' => 'Composition cantrips and focus spells that enhance performances. Only one composition active at a time; casting a new one ends the previous. Focus pool starts at 1 (max 3). Refocus: 10 minutes performing. Starting cantrip: Inspire Courage. Starting focus spell: Counter Performance.'],
        ['id' => 'muse', 'name' => 'Muse',
          'description' => 'Choose Enigma (Bardic Lore feat + true strike), Maestro (Lingering Composition feat + soothe), or Polymath (Versatile Performance feat + unseen servant).'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'lightning-reflexes-bard', 'name' => 'Lightning Reflexes',
          'description' => 'Reflex save proficiency increases to Expert.'],
        ['id' => 'signature-spells', 'name' => 'Signature Spells',
          'description' => 'Designate one known spell per spell rank as a signature spell; can be spontaneously heightened to any rank you have a slot for without learning each rank separately.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'expert-spellcaster-bard', 'name' => 'Expert Spellcaster',
          'description' => 'Occult spell attack rolls and spell DCs increase to Expert proficiency.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'great-fortitude-bard', 'name' => 'Great Fortitude',
          'description' => 'Fortitude save proficiency increases to Expert.'],
        ['id' => 'resolve-bard', 'name' => 'Resolve',
          'description' => 'Will save proficiency increases to Master. Successes on Will saves become critical successes.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
        ['key' => 'will', 'rank' => 'master'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'bard-weapon-expertise', 'name' => 'Bard Weapon Expertise',
          'description' => 'Proficiency in simple weapons, unarmed attacks, longsword, rapier, sap, shortbow, shortsword, and whip increases to Expert. While a composition spell is active, critical hits with these weapons apply critical specialization effects.'],
        ['id' => 'vigilant-senses-bard', 'name' => 'Vigilant Senses',
          'description' => 'Perception proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
        ['key' => 'perception', 'rank' => 'master'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'light-armor-expertise-bard', 'name' => 'Light Armor Expertise',
          'description' => 'Proficiency in light armor and unarmored defense increases to Expert.'],
        ['id' => 'weapon-specialization-bard', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with Expert weapons/unarmed, +3 at Master, +4 at Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'master-spellcaster-bard', 'name' => 'Master Spellcaster',
          'description' => 'Occult spell attack rolls and spell DCs increase to Master proficiency.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'greater-resolve-bard', 'name' => 'Greater Resolve',
          'description' => 'Will save proficiency increases to Legendary. Successes become critical successes. Critical failures become failures. Failures against damage effects halve the damage.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'legendary'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'legendary-spellcaster-bard', 'name' => 'Legendary Spellcaster',
          'description' => 'Occult spell attack rolls and spell DCs increase to Legendary proficiency.'],
        ['id' => 'magnum-opus', 'name' => 'Magnum Opus',
          'description' => 'Add 2 common 10th-level occult spells to your repertoire. Gain one unique 10th-level spell slot; cannot be used with slot-manipulation features (such as Quickened Casting).'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'legendary'],
        ['key' => 'spell_dc', 'rank' => 'legendary'],
      ]],
    ],
    'barbarian' => [
      1  => ['auto_features' => [
        ['id' => 'rage', 'name' => 'Rage',
          'description' => 'One-action (Concentrate, Emotion, Mental). Grant temp HP = level + CON mod; +2 status bonus to melee damage (halved for agile/unarmed); –1 AC; concentrate-trait actions blocked except Rage-trait or Seek; lasts 1 min or until no enemies; 1-min cooldown after.'],
        ['id' => 'instinct', 'name' => 'Instinct',
          'description' => 'Choose one instinct (animal, dragon, fury, or giant; spirit also available). Each grants an anathema, modified rage damage or type, and instinct-specific abilities.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'deny-advantage-barbarian', 'name' => 'Deny Advantage',
          'description' => 'You are not flat-footed against hidden, undetected, flanking, or surprise-attacking creatures of your level or lower. They can still provide flanking to allies.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'brutality', 'name' => 'Brutality',
          'description' => 'Proficiency in simple weapons, martial weapons, and unarmed attacks increases to Master. You gain the critical specialization effects of your weapons while raging.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'martial_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'juggernaut-barbarian', 'name' => 'Juggernaut',
          'description' => 'Fortitude save proficiency increases to Master. Successes on Fortitude saves become critical successes.'],
        ['id' => 'weapon-specialization-barbarian', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with Expert weapons/unarmed, +3 at Master, +4 at Legendary; instinct specialization ability unlocked (instinct-specific bonus damage or effect).'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'master'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'raging-resistance', 'name' => 'Raging Resistance',
          'description' => 'While raging, gain damage resistance = 3 + CON modifier. Type by instinct — Animal: piercing+slashing; Dragon: piercing+breath-type; Fury: bludgeoning+chosen (cold/electricity/fire); Giant: physical; Spirit: negative+undead attacks.'],
        ['id' => 'lightning-reflexes-barbarian', 'name' => 'Lightning Reflexes',
          'description' => 'Reflex save proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'mighty-rage', 'name' => 'Mighty Rage',
          'description' => 'Class DC proficiency increases to Expert. Gain the Mighty Rage free-action: trigger is Rage activation; immediately use a single rage-trait action or begin a 2-action rage-trait activity (using 2-action Rage).'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'expert'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'greater-juggernaut', 'name' => 'Greater Juggernaut',
          'description' => 'Fortitude save proficiency increases to Legendary. Critical Fortitude failures become failures; failures against effects that deal damage halve the damage taken.'],
        ['id' => 'medium-armor-expertise-barbarian', 'name' => 'Medium Armor Expertise',
          'description' => 'Proficiency in light armor, medium armor, and unarmored defense increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'legendary'],
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'greater-weapon-specialization-barbarian', 'name' => 'Greater Weapon Specialization',
          'description' => 'Weapon Specialization damage bonus increases: +4 (Expert) / +6 (Master) / +8 (Legendary).'],
        ['id' => 'indomitable-will', 'name' => 'Indomitable Will',
          'description' => 'Will save proficiency increases to Master. Successes on Will saves become critical successes.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'heightened-senses-barbarian', 'name' => 'Heightened Senses',
          'description' => 'Perception proficiency increases to Master.'],
        ['id' => 'quick-rage', 'name' => 'Quick Rage',
          'description' => 'The 1-minute Rage cooldown is removed. After 1 full turn without raging, you can Rage again immediately.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'armor-of-fury', 'name' => 'Armor of Fury',
          'description' => 'Proficiency in light armor, medium armor, and unarmored defense increases to Master.'],
        ['id' => 'devastator', 'name' => 'Devastator',
          'description' => 'Class DC proficiency increases to Master. Your melee Strikes ignore 10 points of resistance to physical damage types.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'medium_armor', 'rank' => 'master'],
        ['key' => 'unarmored', 'rank' => 'master'],
        ['key' => 'class_dc', 'rank' => 'master'],
      ]],
    ],
    'alchemist' => [
      1  => ['auto_features' => [
        ['id' => 'alchemy', 'name' => 'Alchemy',
          'description' => 'You gain the Alchemical Crafting feat and can use the Craft activity to create alchemical items. You can use Intelligence instead of the normal ability for these checks.'],
        ['id' => 'advanced-alchemy', 'name' => 'Advanced Alchemy',
          'description' => 'Each day during daily preparations, spend infused reagent batches to create infused alchemical items (item level ≤ character level) from your formula book at no monetary cost. Infused items expire at next daily preparations (nonpermanent effects end; active afflictions persist).'],
        ['id' => 'infused-reagents', 'name' => 'Infused Reagents',
          'description' => 'Pool = level + Intelligence modifier (minimum 1). Refreshes at daily preparations. Consumed 1 batch per item by Advanced Alchemy or Quick Alchemy. Pool of 0 blocks both.'],
        ['id' => 'quick-alchemy', 'name' => 'Quick Alchemy',
          'description' => '1-action (Manipulate). Spend 1 infused reagent batch to create 1 alchemical item from formula book (item level ≤ character level). Item is infused and expires at start of next turn if not used.'],
        ['id' => 'formula-book', 'name' => 'Formula Book',
          'description' => 'Starts with level-0 and level-1 alchemical item formulas per research field starter list. Expand via crafting, purchasing, or finding. Quick Alchemy and Advanced Alchemy can only produce items in the formula book.'],
        ['id' => 'research-field', 'name' => 'Research Field',
          'description' => 'Choose one at L1 (permanent): Bomber (bombs + 4 bomb formulas), Chirurgeon (healing elixirs + 4 healer formulas + Medicine bonus), or Mutagenist (mutagens + 4 mutagen formulas). Field drives L5 Field Discovery, L7 Perpetual Infusions, L11 Perpetual Potency, L13 Greater Field Discovery, and L17 Perpetual Perfection.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'field-discovery', 'name' => 'Field Discovery',
          'description' => 'Bomber: each advanced alchemy batch may produce any 3 bombs (not identical). Chirurgeon: each batch may produce any 3 healing elixirs (not identical). Mutagenist: each batch may produce any 3 mutagens (not identical).'],
        ['id' => 'powerful-alchemy', 'name' => 'Powerful Alchemy',
          'description' => 'Alchemical items you create with Quick Alchemy that require saving throws use your class DC instead of the item\'s listed DC.'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'alchemical-weapon-expertise', 'name' => 'Alchemical Weapon Expertise',
          'description' => 'Proficiency in simple weapons, alchemical bombs, and unarmed attacks increases to Expert.'],
        ['id' => 'iron-will', 'name' => 'Iron Will',
          'description' => 'Your Will saving throw proficiency increases to Expert.'],
        ['id' => 'perpetual-infusions', 'name' => 'Perpetual Infusions',
          'description' => 'Choose 2 items from your research field eligible list (in formula book) that can be created via Quick Alchemy for free (no reagent cost). Bomber: 2 1st-level bombs. Chirurgeon: 2 1st-level healing elixirs (10-min immunity to HP healing from perpetual infusions after use). Mutagenist: 2 1st-level mutagens. Items may be swapped at each level-up.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'alchemical_bombs', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
        ['key' => 'will', 'rank' => 'expert'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'alchemical-expertise', 'name' => 'Alchemical Expertise',
          'description' => 'Class DC proficiency increases to Expert.'],
        ['id' => 'alertness-alchemist', 'name' => 'Alertness',
          'description' => 'Perception proficiency increases to Expert.'],
        ['id' => 'double-brew', 'name' => 'Double Brew',
          'description' => 'Quick Alchemy: spend up to 2 reagent batches to create up to 2 alchemical items in 1 action; items need not be identical. Both expire at start of your next turn.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'expert'],
        ['key' => 'perception', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'juggernaut-alchemist', 'name' => 'Juggernaut',
          'description' => 'Fortitude save proficiency increases to Master. Successes on Fortitude saves become critical successes.'],
        ['id' => 'perpetual-potency', 'name' => 'Perpetual Potency',
          'description' => 'Perpetual Infusions eligible item level increases: Bomber → 3rd-level bombs, Chirurgeon → 6th-level healing elixirs, Mutagenist → 3rd-level mutagens.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'master'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'greater-field-discovery', 'name' => 'Greater Field Discovery',
          'description' => 'Bomber: splash radius increases to 10 ft (15 ft with Expanded Splash). Chirurgeon: elixirs of life from Quick Alchemy heal maximum HP (no roll). Mutagenist: may be under 2 mutagen effects simultaneously; a 3rd mutagen removes benefits of one (player\'s choice) while all drawbacks persist; non-mutagen polymorph while under 2 mutagens loses both benefits and retains both drawbacks.'],
        ['id' => 'medium-armor-expertise', 'name' => 'Medium Armor Expertise',
          'description' => 'Light armor, medium armor, and unarmored defense proficiency increases to Expert.'],
        ['id' => 'weapon-specialization-alchemist', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with Expert weapons/unarmed, +3 at Master, +4 at Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'alchemical-alacrity', 'name' => 'Alchemical Alacrity',
          'description' => 'Quick Alchemy: spend up to 3 reagent batches to create up to 3 items in 1 action; one item is automatically stowed.'],
        ['id' => 'evasion-alchemist', 'name' => 'Evasion',
          'description' => 'Reflex save proficiency increases to Master. Successes on Reflex saves become critical successes.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'master'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'alchemical-mastery', 'name' => 'Alchemical Mastery',
          'description' => 'Class DC proficiency increases to Master.'],
        ['id' => 'perpetual-perfection', 'name' => 'Perpetual Perfection',
          'description' => 'Perpetual Potency eligible level increases to 11th for all research fields.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'medium-armor-mastery', 'name' => 'Medium Armor Mastery',
          'description' => 'Light armor, medium armor, and unarmored defense proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'medium_armor', 'rank' => 'master'],
        ['key' => 'unarmored', 'rank' => 'master'],
      ]],
    ],
    'witch' => [
      1  => ['auto_features' => [
        ['id' => 'witch-spellcasting', 'name' => 'Patron Spellcasting',
          'description' => 'You can cast spells of your patron\'s tradition (determined by patron theme). Your spellcasting ability is Intelligence. All spells are stored in your familiar; you must commune with your familiar during daily preparations to prepare spells.'],
        ['id' => 'familiar-witch', 'name' => 'Witch\'s Familiar',
          'description' => 'You gain a familiar, a class-locked feature. Your familiar stores all your spells and grants bonus familiar abilities at levels 1, 6, 12, and 18. Familiar death does not erase spells; a replacement familiar with the same spells is granted at next daily prep.'],
        ['id' => 'patron-theme', 'name' => 'Patron Theme',
          'description' => 'Choose your patron theme (cannot change): Curse, Fate, Fervor, Night, Rune, Wild, or Winter. This determines your spell tradition, patron skill (automatically trained), hex cantrip, and familiar\'s first granted spell.'],
        ['id' => 'hexes', 'name' => 'Hexes',
          'description' => 'You gain access to hex focus spells. You start with a focus pool of 1 Focus Point. Refocus by communing with your familiar for 10 minutes. Only one hex (regular or cantrip) may be cast per turn. Hex cantrips do not cost Focus Points and auto-heighten to half your level rounded up.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'witch-magical-fortitude', 'name' => 'Magical Fortitude',
          'description' => 'Your Fortitude saving throw proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'witch-expert-spellcaster', 'name' => 'Expert Spellcaster',
          'description' => 'Your spell attack rolls and spell DCs increase to Expert proficiency.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
      ]],
      6  => ['auto_features' => [
        ['id' => 'familiar-witch-l6', 'name' => 'Familiar (Bonus Abilities)',
          'description' => 'Your familiar gains one additional familiar ability.'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'witch-alertness', 'name' => 'Alertness',
          'description' => 'Your Perception proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'witch-master-spellcaster', 'name' => 'Master Spellcaster',
          'description' => 'Your spell attack rolls and spell DCs increase to Master proficiency.'],
        ['id' => 'witch-resolve', 'name' => 'Resolve',
          'description' => 'Your Will saving throw proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
        ['key' => 'will', 'rank' => 'master'],
      ]],
      12 => ['auto_features' => [
        ['id' => 'familiar-witch-l12', 'name' => 'Familiar (Bonus Abilities)',
          'description' => 'Your familiar gains one additional familiar ability.'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'witch-weapon-expertise', 'name' => 'Weapon Expertise',
          'description' => 'Your proficiency rank with simple weapons and unarmed attacks increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'witch-evasion', 'name' => 'Evasion',
          'description' => 'Your Reflex saving throw proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'witch-legendary-spellcaster', 'name' => 'Legendary Spellcaster',
          'description' => 'Your spell attack rolls and spell DCs increase to Legendary proficiency.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'legendary'],
        ['key' => 'spell_dc', 'rank' => 'legendary'],
      ]],
      18 => ['auto_features' => [
        ['id' => 'familiar-witch-l18', 'name' => 'Familiar (Bonus Abilities)',
          'description' => 'Your familiar gains one additional familiar ability.'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'witch-patron-gift', 'name' => 'Patron\'s Gift',
          'description' => 'Your patron bestows a powerful gift. You can cast one additional 10th-rank spell per day, chosen from your tradition\'s spell list.'],
      ]],
    ],
    'investigator' => [
      1  => ['auto_features' => [
        ['id' => 'devise-a-stratagem', 'name' => 'Devise a Stratagem',
          'description' => '1-action Fortune trait (free action vs. active lead). Roll a d20 immediately; stored result replaces the next qualifying Strike attack roll this turn. Qualifying weapons: agile melee, finesse melee, ranged, sap, agile unarmed, finesse unarmed. Use Intelligence modifier instead of Strength/Dexterity on the attack roll. Stored roll is discarded at end of turn whether used or not. Frequency: 1/round.'],
        ['id' => 'pursue-a-lead', 'name' => 'Pursue a Lead',
          'description' => '1-minute exploration activity. Designate a specific creature, object, or location as a lead; gain +1 circumstance bonus to investigative checks against it. Maximum 2 active leads; designating a 3rd lead automatically removes the oldest.'],
        ['id' => 'clue-in', 'name' => 'Clue In',
          'description' => 'Reaction, 1/10 minutes. Trigger: you succeed at an investigative check. Share your Pursue a Lead +1 circumstance bonus with one ally within 30 feet.'],
        ['id' => 'strategic-strike-1d6', 'name' => 'Strategic Strike (1d6)',
          'description' => 'When you make a Strike on a turn you used Devise a Stratagem, you deal 1d6 additional precision damage. Does not stack with other precision damage sources; only the highest applies.'],
        ['id' => 'methodology', 'name' => 'Methodology',
          'description' => 'Choose one methodology at L1: Alchemical Sciences (Crafting + Alchemical Crafting feat + daily versatile vials + Quick Tincture), Empiricism (1 Int skill + That\'s Odd feat + Expeditious Inspection + DaS lead waiver), Forensic Medicine (Medicine + Battle Medicine + Forensic Acumen; BM bonus = level; BM immunity 1 hour), or Interrogation (Diplomacy + No Cause for Alarm; social Pursue a Lead; Pointed Question).'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'investigator-keen-recollection', 'name' => 'Keen Recollection',
          'description' => 'You can attempt any Recall Knowledge check even if you are not trained in the relevant skill. You can use your full level rather than 0 for the untrained check.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'strategic-strike-2d6', 'name' => 'Strategic Strike (2d6)',
          'description' => 'Your Strategic Strike precision damage increases to 2d6.'],
        ['id' => 'investigator-weapon-expertise', 'name' => 'Weapon Expertise',
          'description' => 'Your proficiency rank with simple weapons, martial weapons, and unarmed attacks increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'martial_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'investigator-vigilant-senses', 'name' => 'Vigilant Senses',
          'description' => 'Your Perception proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'master'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'strategic-strike-3d6', 'name' => 'Strategic Strike (3d6)',
          'description' => 'Your Strategic Strike precision damage increases to 3d6.'],
        ['id' => 'investigator-master-investigator', 'name' => 'Master Investigator',
          'description' => 'Your Society and Lore (all) proficiencies increase to Master. You can deduce weaknesses of creatures by attempting a Recall Knowledge check (Nature, Arcana, Occultism, Religion, or Society) against that creature\'s Recall Knowledge DC.'],
      ], 'proficiency_deltas' => [
        ['key' => 'society', 'rank' => 'master'],
        ['key' => 'lore', 'rank' => 'master'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'investigator-deductive-improvisation', 'name' => 'Deductive Improvisation',
          'description' => 'You are at least Trained in every skill, even skills you have not invested any skill ranks in.'],
      ], 'proficiency_deltas' => [
        ['key' => 'all_skills', 'rank' => 'trained'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'strategic-strike-4d6', 'name' => 'Strategic Strike (4d6)',
          'description' => 'Your Strategic Strike precision damage increases to 4d6.'],
        ['id' => 'investigator-greater-weapon-expertise', 'name' => 'Greater Weapon Expertise',
          'description' => 'Your proficiency rank with simple weapons, martial weapons, and unarmed attacks increases to Master.'],
        ['id' => 'investigator-weapon-specialization', 'name' => 'Weapon Specialization',
          'description' => 'You deal 2 additional damage with weapons and unarmed attacks in which you are an Expert, 3 additional damage if you are a Master, and 4 additional damage if you are Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'martial_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'strategic-strike-5d6', 'name' => 'Strategic Strike (5d6)',
          'description' => 'Your Strategic Strike precision damage increases to 5d6.'],
        ['id' => 'investigator-evasion', 'name' => 'Evasion',
          'description' => 'Your Reflex saving throw proficiency increases to Master. When you succeed at a Reflex save against a damaging effect, you take no damage.'],
        ['id' => 'investigator-greater-weapon-specialization', 'name' => 'Greater Weapon Specialization',
          'description' => 'Bonus damage from Weapon Specialization doubles: 4 (Expert), 6 (Master), 8 (Legendary).'],
        ['id' => 'investigator-light-armor-expertise', 'name' => 'Light Armor Expertise',
          'description' => 'Your proficiency rank with light armor and unarmored defense increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'master'],
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'investigator-resolve', 'name' => 'Resolve',
          'description' => 'Your Will saving throw proficiency increases to Master.'],
        ['id' => 'investigator-light-armor-mastery', 'name' => 'Light Armor Mastery',
          'description' => 'Your proficiency rank with light armor and unarmored defense increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'unarmored', 'rank' => 'master'],
      ]],
    ],
    'oracle' => [
      1  => ['auto_features' => [
        ['id' => 'oracle-divine-spellcasting', 'name' => 'Divine Spontaneous Spellcasting',
          'description' => 'You cast divine spells spontaneously using Charisma. All material components are replaced by somatic components. Repertoire starts with 5 cantrips + 2 first-level spells. Cantrips auto-heighten to half your level rounded up.'],
        ['id' => 'oracle-mystery', 'name' => 'Mystery',
          'description' => 'Choose your mystery (Ancestors, Battle, Bones, Cosmos, Flames, Life, Lore, or Tempest). This choice is permanent and defines your revelation spells and the unique 4-stage oracular curse you carry.'],
        ['id' => 'oracle-revelation-spells', 'name' => 'Revelation Spells (2)',
          'description' => 'You learn 2 revelation focus spells at L1: the mystery\'s initial revelation spell (fixed, no choice) and one domain spell from your mystery\'s associated domains (player choice). All revelation spells have the Cursebound trait.'],
        ['id' => 'oracle-oracular-curse', 'name' => 'Oracular Curse',
          'description' => 'You carry a 4-stage oracular curse (traits: curse, divine, necromancy). Basic stage is always active. Casting any cursebound spell advances the curse one stage (basic→minor→moderate→overwhelmed). Overwhelmed prevents all revelation spell casting until next daily prep. Refocusing while at moderate resets the curse to minor and restores 1 FP. Daily preparations reset curse to basic. The curse cannot be removed or suppressed by any spell or item.'],
        ['id' => 'oracle-focus-pool', 'name' => 'Focus Pool (2 FP)',
          'description' => 'Oracle begins with 2 Focus Points (unique — not the standard 1). Refocus activity takes 10 minutes. Additional revelation feats may expand the pool up to the cap of 3.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'oracle-signature-spells', 'name' => 'Signature Spells',
          'description' => 'You select one spell per accessible spell level from your repertoire as a signature spell. Signature spells can be cast at any available spell level without being separately learned at each level.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'oracle-lightning-reflexes', 'name' => 'Lightning Reflexes',
          'description' => 'Your Reflex saving throw proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'oracle-weapon-expertise', 'name' => 'Weapon Expertise',
          'description' => 'Your proficiency with simple weapons and unarmed attacks increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'oracle-magical-fortitude', 'name' => 'Magical Fortitude',
          'description' => 'Your Fortitude saving throw proficiency increases to Expert.'],
        ['id' => 'oracle-alertness', 'name' => 'Alertness',
          'description' => 'Your Perception proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
        ['key' => 'perception', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'oracle-major-curse', 'name' => 'Major Curse',
          'description' => 'You unlock the major stage of your oracular curse. Casting a revelation spell at moderate now advances to major (instead of directly to overwhelmed); casting at major triggers overwhelmed.'],
        ['id' => 'oracle-expert-spellcaster', 'name' => 'Expert Spellcaster',
          'description' => 'Your spell attack roll and spell DC proficiency for divine spells increase to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'oracle-medium-armor-expertise', 'name' => 'Medium Armor Expertise',
          'description' => 'Your armor proficiency for light and medium armor increases to Expert.'],
        ['id' => 'oracle-weapon-specialization', 'name' => 'Weapon Specialization',
          'description' => 'You deal additional damage equal to half your proficiency rank with weapons you are an expert in or better.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'oracle-extreme-curse', 'name' => 'Extreme Curse',
          'description' => 'You unlock the extreme stage of your oracular curse. Casting a revelation spell at major now advances to extreme (instead of directly to overwhelmed); casting at extreme triggers overwhelmed.'],
        ['id' => 'oracle-master-spellcaster', 'name' => 'Master Spellcaster',
          'description' => 'Your spell attack roll and spell DC proficiency increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'oracle-resolve', 'name' => 'Resolve',
          'description' => 'Your Will saving throw proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'oracle-legendary-spellcaster', 'name' => 'Legendary Spellcaster',
          'description' => 'Your spell attack roll and spell DC proficiency increase to Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'legendary'],
        ['key' => 'spell_dc', 'rank' => 'legendary'],
      ]],
    ],
    'swashbuckler' => [
      1  => ['auto_features' => [
        ['id' => 'swashbuckler-panache', 'name' => 'Panache',
          'description' => 'You can enter a state of panache by succeeding at your style\'s associated skill check. Panache grants a +5-foot status bonus to all movement speeds and +1 circumstance bonus to checks that would earn panache per your style. Panache enables use of Finisher actions. Panache is lost immediately when a Finisher is performed (before outcome resolves). No additional attack-trait actions may be taken that turn after a Finisher. GM may award panache for particularly daring non-standard actions vs. Very Hard DC.'],
        ['id' => 'swashbuckler-style', 'name' => 'Swashbuckler Style',
          'description' => 'Choose one style at L1 (permanent): Battledancer (Performance skill, Fascinating Performance feat, panache via Performance vs. foe Will DC), Braggart (Intimidation skill, panache via Demoralize), Fencer (Deception skill, panache via Feint or Create a Diversion), Gymnast (Athletics skill, panache via Grapple/Shove/Trip), or Wit (Diplomacy skill, Bon Mot feat, panache via Bon Mot). Style grants Trained proficiency in its associated skill.'],
        ['id' => 'precise-strike-flat-2', 'name' => 'Precise Strike (+2 flat)',
          'description' => 'While you have panache and Strike with an agile or finesse melee weapon (or agile/finesse unarmed), you deal +2 flat precision damage on non-Finisher Strikes. On Finisher Strikes, you instead deal 2d6 additional precision damage. Precise Strike damage does not stack with other precision damage; only the highest applies.'],
        ['id' => 'confident-finisher', 'name' => 'Confident Finisher',
          'description' => '1-action Finisher. Requires panache (consumed immediately on use). Make a precise Strike; on success, deal the full Finisher precise strike damage (rolled dice). On failure, deal half as a flat numeric value (no dice). Critical failure: no damage.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'swashbuckler-fortitude-expert', 'name' => 'Fortitude Expertise',
          'description' => 'Your Fortitude saving throw proficiency increases to Expert.'],
        ['id' => 'vivacious-speed-10', 'name' => 'Vivacious Speed (+10 ft)',
          'description' => 'While you have panache, you gain a +10-foot status bonus to all movement speeds (replaces the basic +5). Without panache, you still gain half this bonus (+5 ft, rounded down to nearest 5 ft) passively.'],
        ['id' => 'opportune-riposte', 'name' => 'Opportune Riposte',
          'description' => 'Reaction. Trigger: a foe critically fails a Strike against you. Effect: make a melee Strike against the foe OR Disarm the weapon that missed.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'precise-strike-flat-3', 'name' => 'Precise Strike (+3 flat / 3d6)',
          'description' => 'Precise Strike increases: +3 flat precision on non-Finisher Strikes; 3d6 precision on Finisher Strikes.'],
        ['id' => 'swashbuckler-weapon-expertise', 'name' => 'Weapon Expertise',
          'description' => 'Your proficiency with simple weapons, martial weapons, and unarmed attacks increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'martial_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'vivacious-speed-15', 'name' => 'Vivacious Speed (+15 ft)',
          'description' => 'Panache speed bonus increases to +15 ft. Without panache: +7 ft → rounded to +5 ft (nearest 5).'],
        ['id' => 'swashbuckler-armor-expertise', 'name' => 'Armor Expertise',
          'description' => 'Your proficiency with light armor and unarmored defense increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'precise-strike-flat-4', 'name' => 'Precise Strike (+4 flat / 4d6)',
          'description' => 'Precise Strike increases: +4 flat precision on non-Finisher Strikes; 4d6 precision on Finisher Strikes.'],
        ['id' => 'exemplary-finisher', 'name' => 'Exemplary Finisher',
          'description' => 'When a Finisher Strike hits, apply the selected style effect: Battledancer — free Step; Braggart — end the foe\'s temporary Demoralize immunity; Fencer — foe is flat-footed until your next turn; Gymnast — circumstance damage bonus equal to twice the weapon damage dice if the foe is grabbed, restrained, or prone; Wit — foe takes -2 circumstance penalty to attack rolls against you until the start of your next turn.'],
        ['id' => 'swashbuckler-lightning-reflexes', 'name' => 'Lightning Reflexes',
          'description' => 'Your Reflex saving throw proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'master'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'swashbuckler-perception-master', 'name' => 'Perception Master',
          'description' => 'Your Perception proficiency increases to Master.'],
        ['id' => 'swashbuckler-weapon-mastery', 'name' => 'Weapon Mastery',
          'description' => 'Your proficiency with simple and martial weapons and unarmed attacks increases to Master.'],
        ['id' => 'vivacious-speed-20', 'name' => 'Vivacious Speed (+20 ft)',
          'description' => 'Panache speed bonus increases to +20 ft. Without panache: +10 ft.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'master'],
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'martial_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'precise-strike-flat-5', 'name' => 'Precise Strike (+5 flat / 5d6)',
          'description' => 'Precise Strike increases: +5 flat precision on non-Finisher Strikes; 5d6 precision on Finisher Strikes.'],
        ['id' => 'swashbuckler-armor-mastery', 'name' => 'Armor Mastery',
          'description' => 'Your proficiency with light armor and unarmored defense increases to Master.'],
        ['id' => 'swashbuckler-weapon-specialization', 'name' => 'Greater Weapon Specialization',
          'description' => 'You deal additional damage equal to your proficiency rank with weapons you are expert in or better.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'unarmored', 'rank' => 'master'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'vivacious-speed-25', 'name' => 'Vivacious Speed (+25 ft)',
          'description' => 'Panache speed bonus increases to +25 ft. Without panache: +12 ft → rounded to +10 ft.'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'precise-strike-flat-6', 'name' => 'Precise Strike (+6 flat / 6d6)',
          'description' => 'Precise Strike increases: +6 flat precision on non-Finisher Strikes; 6d6 precision on Finisher Strikes.'],
        ['id' => 'swashbuckler-resolve', 'name' => 'Resolve',
          'description' => 'Your Will saving throw proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'vivacious-speed-30', 'name' => 'Vivacious Speed (+30 ft)',
          'description' => 'Panache speed bonus increases to +30 ft. Without panache: +15 ft.'],
        ['id' => 'swashbuckler-evasion', 'name' => 'Evasion',
          'description' => 'When you succeed at a Reflex save, you get a critical success instead.'],
      ]],
    ],
    'summoner' => [
      1  => ['auto_features' => [
        ['id' => 'eidolon', 'name' => 'Eidolon',
          'description' => 'Manifest one permanently bound eidolon.'],
        ['id' => 'act-together', 'name' => 'Act Together',
          'description' => 'Spend one action for one eidolon action and one Summoner action.'],
        ['id' => 'share-resonance', 'name' => 'Share Resonance',
          'description' => 'The Summoner and eidolon share one HP pool and manifestation state.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'summoner-eidolon-evolution-1', 'name' => 'Eidolon Evolution',
          'description' => 'Choose an available eidolon evolution.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'eidolon-unarmed-expertise', 'name' => 'Eidolon Unarmed Expertise',
          'description' => 'The eidolon attacks increase to Expert proficiency.'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'summoner-weapon-specialization', 'name' => 'Weapon Specialization',
          'description' => 'Summoner and eidolon attacks gain specialization damage.'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'summoner-alertness', 'name' => 'Alertness',
          'description' => 'Perception proficiency increases to Expert.'],
        ['id' => 'summoner-eidolon-evolution-2', 'name' => 'Eidolon Evolution',
          'description' => 'Choose another available eidolon evolution.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'summoner-expertise', 'name' => 'Summoner Expertise',
          'description' => 'Spell attack and spell DC proficiency increase to Expert.'],
        ['id' => 'eidolon-expertise', 'name' => 'Eidolon Expertise',
          'description' => 'Eidolon combat defenses and attacks increase to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'summoner-eidolon-evolution-3', 'name' => 'Eidolon Evolution',
          'description' => 'Choose another available eidolon evolution.'],
        ['id' => 'summoner-medium-armor-expertise', 'name' => 'Medium Armor Expertise',
          'description' => 'Light armor, medium armor, and unarmored defense increase to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'summoner-greater-weapon-specialization', 'name' => 'Greater Weapon Specialization',
          'description' => 'Weapon specialization damage doubles.'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'summoner-eidolon-evolution-4', 'name' => 'Eidolon Evolution',
          'description' => 'Choose another available eidolon evolution.'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'primal-evolution', 'name' => 'Primal Evolution',
          'description' => 'The eidolon reaches its final evolution tier.'],
      ]],
    ],
    'magus' => [
      1  => ['auto_features' => [
        ['id' => 'magus-arcane-spellcasting', 'name' => 'Arcane Spellcasting',
          'description' => 'Prepare bounded arcane spells from a spellbook.'],
        ['id' => 'magus-hybrid-study', 'name' => 'Hybrid Study',
          'description' => 'Choose and permanently apply one hybrid study.'],
        ['id' => 'spellstrike', 'name' => 'Spellstrike',
          'description' => 'Charge a spell and deliver it through a weapon Strike.'],
        ['id' => 'recharge-spellstrike', 'name' => 'Recharge Spellstrike',
          'description' => 'Recharge Spellstrike with a prepared arcane spell.'],
        ['id' => 'arcane-cascade', 'name' => 'Arcane Cascade',
          'description' => 'Enter a stance after casting to add arcane force to weapon damage.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'magus-alertness', 'name' => 'Alertness',
          'description' => 'Perception proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'magus-weapon-expertise', 'name' => 'Weapon Expertise',
          'description' => 'Simple weapons, martial weapons, and unarmed attacks increase to Expert.'],
        ['id' => 'magus-lightning-reflexes', 'name' => 'Lightning Reflexes',
          'description' => 'Reflex saving throw proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'martial_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'magus-weapon-specialization', 'name' => 'Weapon Specialization',
          'description' => 'Deal additional damage with Expert or better weapons.'],
        ['id' => 'magus-medium-armor-expertise', 'name' => 'Medium Armor Expertise',
          'description' => 'Light armor, medium armor, and unarmored defense increase to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'magus-mastery', 'name' => 'Magus Mastery',
          'description' => 'Arcane spell attack and spell DC proficiency increase to Expert.'],
        ['id' => 'magus-resolve', 'name' => 'Resolve',
          'description' => 'Will saving throw proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
        ['key' => 'will', 'rank' => 'master'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'magus-greater-weapon-specialization', 'name' => 'Greater Weapon Specialization',
          'description' => 'Weapon specialization damage doubles.'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'magus-medium-armor-mastery', 'name' => 'Medium Armor Mastery',
          'description' => 'Light armor, medium armor, and unarmored defense increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'medium_armor', 'rank' => 'master'],
        ['key' => 'unarmored', 'rank' => 'master'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'magus-expertise', 'name' => 'Magus Expertise',
          'description' => 'Arcane spell attack and spell DC proficiency increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'true-magus', 'name' => 'True Magus',
          'description' => 'The Magus gains bounded 10th-level arcane casting mastery.'],
      ]],
    ],
    'inventor' => [
      1  => ['auto_features' => [
        ['id' => 'overdrive', 'name' => 'Overdrive',
          'description' => 'Use Crafting to gain a temporary weapon-damage bonus.'],
        ['id' => 'innovation', 'name' => 'Innovation',
          'description' => 'Choose a construct, weapon, or armor innovation.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'inventions-expertise', 'name' => "Inventor's Expertise",
          'description' => 'Expertise unlocks improved innovation modification paths.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'inventor-weapon-expertise', 'name' => 'Inventor Weapon Expertise',
          'description' => 'Simple weapons and unarmed attacks increase to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'breakthrough-innovation', 'name' => 'Breakthrough Innovation',
          'description' => 'Gain the next innovation modification tier.'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'inventor-weapon-specialization', 'name' => 'Weapon Specialization',
          'description' => 'Deal additional weapon specialization damage.'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'inventor-medium-armor-expertise', 'name' => 'Medium Armor Expertise',
          'description' => 'Light armor, medium armor, and unarmored defense increase to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'revolutionary-innovation', 'name' => 'Revolutionary Innovation',
          'description' => 'Apply the revolutionary innovation upgrade.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'inventor-armor-mastery', 'name' => 'Armor Mastery',
          'description' => 'Light armor, medium armor, and unarmored defense increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'medium_armor', 'rank' => 'master'],
        ['key' => 'unarmored', 'rank' => 'master'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'inventor-greater-weapon-specialization', 'name' => 'Greater Weapon Specialization',
          'description' => 'Weapon specialization damage doubles for expert-or-better attacks.'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'inventive-mastery', 'name' => 'Inventive Mastery',
          'description' => 'Your inventive class and innovation paths reach mastery.'],
      ]],
    ],
    'gunslinger' => [
      1  => ['auto_features' => [
        ['id' => 'singular-expertise', 'name' => 'Singular Expertise',
          'description' => 'Firearms and crossbows use Expert proficiency at level 1.'],
        ['id' => 'slingers-reload', 'name' => "Slinger's Reload",
          'description' => 'Use the reload deed granted by your Gunslinger Way.'],
        ['id' => 'initial-deed', 'name' => 'Initial Deed',
          'description' => 'Gain the initial deed and any bonus feat granted by your Way.'],
      ], 'proficiency_deltas' => [
        ['key' => 'weapon_group:firearm', 'rank' => 'expert'],
        ['key' => 'weapon_group:crossbow', 'rank' => 'expert'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'gunslinger-stubborn', 'name' => 'Stubborn',
          'description' => 'Will saving throw proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'expert'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'gunslinger-weapon-expertise', 'name' => 'Weapon Expertise',
          'description' => 'Simple weapons, martial weapons, and unarmed attacks increase to Expert; firearms and crossbows increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'martial_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
        ['key' => 'weapon_group:firearm', 'rank' => 'master'],
        ['key' => 'weapon_group:crossbow', 'rank' => 'master'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'gunslinger-vigilant-senses', 'name' => 'Vigilant Senses',
          'description' => 'Perception proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'master'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'gunslinger-medium-armor-expertise', 'name' => 'Medium Armor Expertise',
          'description' => 'Light armor, medium armor, and unarmored defense increase to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'gunslinger-improved-weapon-expertise', 'name' => 'Improved Weapon Expertise',
          'description' => 'Firearms and crossbows increase to Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'weapon_group:firearm', 'rank' => 'legendary'],
        ['key' => 'weapon_group:crossbow', 'rank' => 'legendary'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'gunslinger-evasion', 'name' => 'Evasion',
          'description' => 'Reflex saves increase to Master and successful saves become critical successes.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'master'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'gunslinger-greater-weapon-specialization', 'name' => 'Greater Weapon Specialization',
          'description' => 'Weapon specialization damage doubles for expert-or-better weapon attacks.'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'gunslinger-legendary-shot', 'name' => 'Legendary Shot',
          'description' => 'Your precision and firearm mastery grant the Legendary Shot class feature.'],
      ]],
    ],
    'champion' => [
      1  => ['auto_features' => [
        ['id' => 'champion-cause', 'name' => "Champion's Cause",
          'description' => 'Choose deity + cause (Paladin/Redeemer/Liberator) — permanent. Determines Champion\'s Reaction, devotion tenets, and code. Paladin requires Lawful Good; Redeemer requires Neutral Good; Liberator requires Chaotic Good. Code violation removes focus pool and divine ally benefits until atone ritual completed.'],
        ['id' => 'champions-reaction', 'name' => "Champion's Reaction",
          'description' => 'Paladin: Retributive Strike — ally in 15 ft takes damage; ally gains resistance = 2+level; if foe in reach, make a melee Strike. Redeemer: Glimpse of Redemption — foe chooses (A) ally unharmed or (B) ally resistance = 2+level + foe enfeebled 2 until end of its next turn. Liberator: Liberating Step — grabbed/restrained ally gains resistance = 2+level; new save or free Escape; ally can Step as a free action.'],
        ['id' => 'lay-on-hands', 'name' => 'Lay on Hands (Devotion Spell)',
          'description' => 'Good champions start with lay on hands devotion spell. Focus pool = 1 (max 3 with feats). Refocus = 10 minutes prayer/service. All devotion spells auto-heighten to half level rounded up; use Charisma for spell attacks/DCs.'],
        ['id' => 'shield-block-champion', 'name' => 'Shield Block (Free Feat)',
          'description' => 'You gain the Shield Block general feat for free at level 1.'],
        ['id' => 'deific-weapon', 'name' => 'Deific Weapon',
          'description' => 'Uncommon access to your deity\'s favored weapon. d4/simple weapon damage die upgraded by one step (e.g., d4 → d6).'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'divine-ally', 'name' => 'Divine Ally',
          'description' => 'Choose one (permanent): Blade Ally (weapon gains property rune + crit specialization), Shield Ally (+2 Hardness, +50% HP/Broken Threshold), or Steed Ally (young animal companion mount). Cannot change after selection.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'champion-weapon-expertise', 'name' => 'Weapon Expertise',
          'description' => 'Proficiency with simple weapons, martial weapons, and unarmed attacks increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'martial_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'champion-armor-expertise', 'name' => 'Armor Expertise',
          'description' => 'All armor categories and unarmored defense increase to Expert. Armor specialization effects for medium and heavy armor are unlocked.'],
        ['id' => 'weapon-specialization-champion', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with Expert weapons/unarmed, +3 at Master, +4 at Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmored', 'rank' => 'expert'],
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
        ['key' => 'heavy_armor', 'rank' => 'expert'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'champion-expertise', 'name' => 'Champion Expertise',
          'description' => 'Champion class DC and divine spell attack rolls/DCs increase to Expert proficiency.'],
        ['id' => 'divine-smite', 'name' => 'Divine Smite',
          'description' => "When Champion's Reaction triggers and its condition is met, the target also takes persistent good damage equal to your Charisma modifier."],
        ['id' => 'juggernaut-champion', 'name' => 'Juggernaut',
          'description' => 'Fortitude save proficiency increases to Master. Successes on Fortitude saves become critical successes.'],
        ['id' => 'champion-reflex-expertise', 'name' => 'Reflex Expertise',
          'description' => 'Reflex save proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'expert'],
        ['key' => 'divine_spell_attack', 'rank' => 'expert'],
        ['key' => 'divine_spell_dc', 'rank' => 'expert'],
        ['key' => 'fortitude', 'rank' => 'master'],
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'champion-perception-expertise', 'name' => 'Perception Expertise',
          'description' => 'Perception proficiency increases to Expert.'],
        ['id' => 'divine-will', 'name' => 'Divine Will',
          'description' => 'Will save proficiency increases to Master. Successes on Will saves become critical successes.'],
        ['id' => 'exalt', 'name' => 'Exalt',
          'description' => "Champion's Reaction now affects nearby allies. Retributive Strike: allies within 15 ft can use a reaction to Strike at –5 penalty. Glimpse of Redemption: resistance applies to all allies within 15 ft (reduced by 2 per ally). Liberating Step: all allies within 15 ft can Step as a free action."],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
        ['key' => 'will', 'rank' => 'master'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'champion-armor-mastery', 'name' => 'Armor Mastery',
          'description' => 'All armor categories and unarmored defense increase to Master.'],
        ['id' => 'champion-weapon-mastery', 'name' => 'Weapon Mastery',
          'description' => 'Proficiency with simple weapons, martial weapons, and unarmed attacks increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmored', 'rank' => 'master'],
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'medium_armor', 'rank' => 'master'],
        ['key' => 'heavy_armor', 'rank' => 'master'],
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'martial_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'greater-weapon-specialization-champion', 'name' => 'Greater Weapon Specialization',
          'description' => '+4 damage at Expert, +6 at Master, +8 at Legendary.'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'champion-mastery', 'name' => 'Champion Mastery',
          'description' => 'Champion class DC and divine spell attack rolls/DCs increase to Master. All armor categories and unarmored defense increase to Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'master'],
        ['key' => 'divine_spell_attack', 'rank' => 'master'],
        ['key' => 'divine_spell_dc', 'rank' => 'master'],
        ['key' => 'unarmored', 'rank' => 'legendary'],
        ['key' => 'light_armor', 'rank' => 'legendary'],
        ['key' => 'medium_armor', 'rank' => 'legendary'],
        ['key' => 'heavy_armor', 'rank' => 'legendary'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'heros-defiance', 'name' => "Hero's Defiance",
          'description' => "Gain the hero's defiance devotion spell: when reduced to 0 HP, spend 1 Focus Point to defy fate and continue fighting (survive with 1 HP using divine energy)."],
      ]],
    ],
    'monk' => [
      1  => ['auto_features' => [
        ['id' => 'monk-unarmed-fist', 'name' => 'Powerful Fist',
          'description' => 'Monk fist base damage is 1d6 bludgeoning (not 1d4). Traits: Agile, Finesse, Nonlethal, Unarmed. No penalty for nonlethal unarmed strikes.'],
        ['id' => 'flurry-of-blows', 'name' => 'Flurry of Blows',
          'description' => '1-action: make two unarmed Strikes. Usable once per turn. Both attacks count for MAP (MAP increases normally after each). Second use in same turn is blocked.'],
        ['id' => 'monk-unarmored-mastery', 'name' => 'Unarmored Defense (Expert)',
          'description' => 'Monk begins with Expert proficiency in unarmored defense. Cannot wear armor without explicit feat training.'],
        ['id' => 'monk-ki-spells-note', 'name' => 'Ki Spells (Feat-Gated)',
          'description' => 'Ki spells are Wisdom-based focus spells. Focus pool starts at 1; each ki spell feat increases it by 1 to a maximum of 3.'],
        ['id' => 'monk-stance-note', 'name' => 'Stances (Feat-Gated)',
          'description' => 'Stance feats (1 action each) provide unique unarmed attack profiles and bonuses while active. Only one stance active at a time; entering a new stance ends the previous. Example: Mountain Stance grants +4 item AC, +2 vs Shove/Trip, DEX cap +0, –5 ft Speed; requires touching ground.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'monk-mystic-strikes', 'name' => 'Mystic Strikes',
          'description' => 'Unarmed attacks are treated as magical for the purpose of overcoming physical resistance.'],
        ['id' => 'monk-incredible-movement', 'name' => 'Incredible Movement (+10 ft)',
          'description' => 'Speed increases by 10 feet while unarmored and increases by 5 feet every four levels.'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'alertness-monk', 'name' => 'Alertness',
          'description' => 'Perception proficiency increases to Expert.'],
        ['id' => 'expert-strikes', 'name' => 'Expert Strikes',
          'description' => 'Proficiency with simple weapons and unarmed attacks increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'monk-path-to-perfection', 'name' => 'Path to Perfection',
          'description' => 'Choose one of: Fortitude, Reflex, or Will save proficiency increases to Master. Successes become critical successes on the chosen save.'],
        ['id' => 'weapon-specialization-monk', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with Expert weapons/unarmed, +3 at Master, +4 at Legendary.'],
        ['id' => 'monk-incredible-movement-15', 'name' => 'Incredible Movement (+15 ft)',
          'description' => 'Unarmored Speed bonus increases to 15 feet.'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'monk-metal-strikes', 'name' => 'Metal Strikes',
          'description' => 'Unarmed attacks are treated as cold iron and silver for the purpose of overcoming resistance.'],
        ['id' => 'monk-expertise', 'name' => 'Monk Expertise',
          'description' => 'Monk class DC and ki spell attack/DC proficiency increase to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'expert'],
        ['key' => 'ki_spell_attack', 'rank' => 'expert'],
        ['key' => 'ki_spell_dc', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'monk-second-path', 'name' => 'Second Path to Perfection',
          'description' => 'Choose a second save (from the remaining two). That save proficiency increases to Master; successes become critical successes.'],
        ['id' => 'monk-incredible-movement-20', 'name' => 'Incredible Movement (+20 ft)',
          'description' => 'Unarmored Speed bonus increases to 20 feet.'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'monk-graceful-mastery', 'name' => 'Graceful Mastery',
          'description' => 'Unarmored defense proficiency increases to Master.'],
        ['id' => 'monk-master-strikes', 'name' => 'Master Strikes',
          'description' => 'Proficiency with simple weapons and unarmed attacks increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmored', 'rank' => 'master'],
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'greater-weapon-specialization-monk', 'name' => 'Greater Weapon Specialization',
          'description' => '+4 damage at Expert, +6 at Master, +8 at Legendary.'],
        ['id' => 'monk-third-path', 'name' => 'Third Path to Perfection',
          'description' => 'Upgrade one Path to Perfection save to Legendary with the normal third-path failure protections.'],
        ['id' => 'monk-incredible-movement-25', 'name' => 'Incredible Movement (+25 ft)',
          'description' => 'Unarmored Speed bonus increases to 25 feet.'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'monk-adamantine-strikes', 'name' => 'Adamantine Strikes',
          'description' => 'Unarmed attacks are treated as adamantine for the purpose of overcoming hardness and resistance.'],
        ['id' => 'monk-graceful-legend', 'name' => 'Graceful Legend',
          'description' => 'Unarmored defense proficiency increases to Legendary.'],
        ['id' => 'monk-mastery', 'name' => 'Monk Mastery',
          'description' => 'Class DC and ki spell attack/DC proficiency increase to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmored', 'rank' => 'legendary'],
        ['key' => 'class_dc', 'rank' => 'master'],
        ['key' => 'ki_spell_attack', 'rank' => 'master'],
        ['key' => 'ki_spell_dc', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'monk-perfected-form', 'name' => 'Perfected Form',
          'description' => 'On the first unarmed Strike each turn, treat a natural roll of 9 or lower as a 10.'],
        ['id' => 'monk-incredible-movement-30', 'name' => 'Incredible Movement (+30 ft)',
          'description' => 'Unarmored Speed bonus increases to 30 feet.'],
      ]],
    ],
    // ── Druid Class Advancement (PF2e CRB ch03) ──────────────────────────────
    'druid' => [
      1  => ['auto_features' => [
        ['id' => 'druid-primal-spellcasting', 'name' => 'Primal Spellcasting',
          'description' => 'Prepared primal spellcasting using Wisdom. Starts with 5 cantrips and 2 first-level spell slots. Material components replaced by a wooden focus; somatic components still required. Spell attack and DC proficiency: Trained.'],
        ['id' => 'druid-order', 'name' => 'Druidic Order',
          'description' => 'Choose one order: Animal (animal companion + heal animal spell, 1 Focus Point), Leaf (leshy familiar + goodberry + speak with plants, 2 Focus Points), Storm (tempest surge + stormwind flight spells, 2 Focus Points, environmental protection), or Wild (wild shape free-cast 1/hour, 1 Focus Point). Order is permanent after creation.'],
        ['id' => 'druidic-language', 'name' => 'Druidic Language',
          'description' => 'You automatically learn the Druidic language. Teaching Druidic to non-druids is an anathema act that removes all primal spellcasting and order benefits until atone ritual is completed.'],
        ['id' => 'wild-empathy', 'name' => 'Wild Empathy',
          'description' => 'You can use Diplomacy to Make an Impression on animals and plant creatures, using your Nature modifier. You can also attempt to make animals and plant creatures Helpful instead of merely Friendly.'],
        ['id' => 'druid-anathema', 'name' => 'Druidic Anathema',
          'description' => 'Universal anathema for all druids: wearing metal armor or carrying a metal shield; teaching Druidic to non-druids; despoiling natural places; using magic to overturn the natural life cycle for personal power. Violation removes primal spellcasting and order benefits until atone.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'druid-alertness', 'name' => 'Alertness',
          'description' => 'Perception proficiency increases to Expert.'],
        ['id' => 'druid-expert-spellcaster', 'name' => 'Expert Spellcaster',
          'description' => 'Primal spell attack rolls and spell DC proficiency increase to Expert.'],
        ['id' => 'druid-nature-expertise', 'name' => 'Great Nature\'s Lore',
          'description' => 'Nature skill proficiency increases to Expert. You apply the item bonus from any primal-tradition items to Knowledge checks about nature.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'druid-lightning-reflexes', 'name' => 'Lightning Reflexes',
          'description' => 'Reflex save proficiency increases to Expert.'],
        ['id' => 'druid-armor-expertise', 'name' => 'Armor Expertise',
          'description' => 'Light and medium armor proficiency increases to Expert. You gain the armor specialization effects of medium armor (where applicable).'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
        ['key' => 'light_armor', 'rank' => 'expert'],
        ['key' => 'medium_armor', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'druid-weapon-specialization', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with weapons/unarmed you are Expert in, +3 at Master, +4 at Legendary.'],
        ['id' => 'druid-resolve', 'name' => 'Resolve',
          'description' => 'Will save proficiency increases to Master. When you succeed at a Will save, you get a critical success instead.'],
      ], 'proficiency_deltas' => [
        ['key' => 'will', 'rank' => 'master'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'druid-master-spellcaster', 'name' => 'Druidic Mastery',
          'description' => 'Primal spell attack rolls and spell DC proficiency increase to Master.'],
        ['id' => 'druid-magical-fortitude', 'name' => 'Magical Fortitude',
          'description' => 'Fortitude save proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
        ['key' => 'fortitude', 'rank' => 'expert'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'druid-expertise', 'name' => 'Druid Expertise',
          'description' => 'Class DC proficiency increases to Expert.'],
        ['id' => 'druid-medium-armor-expertise', 'name' => 'Medium Armor Expertise',
          'description' => 'Light and medium armor proficiency increases to Expert (if not already). Unarmored defense increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'expert'],
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'druid-greater-weapon-specialization', 'name' => 'Greater Weapon Specialization',
          'description' => 'Weapon Specialization damage increases: +4 (Expert) / +6 (Master) / +8 (Legendary).'],
        ['id' => 'druid-medium-armor-mastery', 'name' => 'Medium Armor Mastery',
          'description' => 'Light and medium armor proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'light_armor', 'rank' => 'master'],
        ['key' => 'medium_armor', 'rank' => 'master'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'druid-legendary-spellcaster', 'name' => 'Legendary Spellcaster',
          'description' => 'Primal spell attack rolls and spell DC proficiency increase to Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'legendary'],
        ['key' => 'spell_dc', 'rank' => 'legendary'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'druid-master-spellcaster-2', 'name' => 'Druid Mastery',
          'description' => 'Class DC proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'class_dc', 'rank' => 'master'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'primal-hierophant', 'name' => 'Primal Hierophant',
          'description' => 'You gain 1 additional 10th-level prepared primal spell slot. This cannot be used with slot-manipulation abilities such as drain bonded item or similar effects.'],
      ]],
    ],
    'sorcerer' => [
      1  => ['auto_features' => [
        ['id' => 'bloodline', 'name' => 'Bloodline',
          'description' => 'Choose one bloodline at L1 (permanent). The bloodline determines your spellcasting tradition (arcane/divine/occult/primal), grants bloodline spells added to your repertoire automatically at specific levels, and determines your Blood Magic effect (triggered when you cast a bloodline spell or cantrip).'],
        ['id' => 'sorcerer-spell-repertoire', 'name' => 'Spell Repertoire',
          'description' => 'Spontaneous spellcasting using Charisma. You begin with 5 cantrips and 3 first-level spell slots, plus 2 first-level spells known. At each level you gain spell slots and add spells to your repertoire. You can cast any known spell using any available slot of the appropriate rank or higher. Your tradition is determined by your bloodline.'],
      ]],
      3  => ['auto_features' => [
        ['id' => 'lightning-reflexes-sorcerer', 'name' => 'Lightning Reflexes',
          'description' => 'Reflex save proficiency increases to Expert.'],
        ['id' => 'signature-spells-sorcerer', 'name' => 'Signature Spells',
          'description' => 'Designate one spell per spell rank in your repertoire as a signature spell. A signature spell can be freely heightened to any rank for which you have a slot without adding each heightened version separately to your repertoire.'],
      ], 'proficiency_deltas' => [
        ['key' => 'reflex', 'rank' => 'expert'],
      ]],
      5  => ['auto_features' => [
        ['id' => 'magical-fortitude', 'name' => 'Magical Fortitude',
          'description' => 'Fortitude save proficiency increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'fortitude', 'rank' => 'expert'],
      ]],
      7  => ['auto_features' => [
        ['id' => 'expert-spellcaster-sorcerer', 'name' => 'Expert Spellcaster',
          'description' => 'Spell attack rolls and spell DC proficiency increases to Expert (applies to your bloodline tradition).'],
        ['id' => 'sorcerer-weapon-expertise', 'name' => 'Weapon Expertise',
          'description' => 'Proficiency in simple weapons and unarmed attacks increases to Expert.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'expert'],
        ['key' => 'spell_dc', 'rank' => 'expert'],
        ['key' => 'simple_weapons', 'rank' => 'expert'],
        ['key' => 'unarmed', 'rank' => 'expert'],
      ]],
      9  => ['auto_features' => [
        ['id' => 'alertness-sorcerer', 'name' => 'Alertness',
          'description' => 'Perception proficiency increases to Expert.'],
        ['id' => 'resolve-sorcerer', 'name' => 'Resolve',
          'description' => 'Will save proficiency increases to Master. Successes on Will saves become critical successes.'],
      ], 'proficiency_deltas' => [
        ['key' => 'perception', 'rank' => 'expert'],
        ['key' => 'will', 'rank' => 'master'],
      ]],
      11 => ['auto_features' => [
        ['id' => 'simple-weapon-mastery', 'name' => 'Simple Weapon Mastery',
          'description' => 'Proficiency in simple weapons and unarmed attacks increases to Master.'],
        ['id' => 'vigilant-senses-sorcerer', 'name' => 'Vigilant Senses',
          'description' => 'Perception proficiency increases to Master.'],
      ], 'proficiency_deltas' => [
        ['key' => 'simple_weapons', 'rank' => 'master'],
        ['key' => 'unarmed', 'rank' => 'master'],
        ['key' => 'perception', 'rank' => 'master'],
      ]],
      13 => ['auto_features' => [
        ['id' => 'defensive-robes', 'name' => 'Defensive Robes',
          'description' => 'Unarmored defense proficiency increases to Expert.'],
        ['id' => 'weapon-specialization-sorcerer', 'name' => 'Weapon Specialization',
          'description' => '+2 damage with Expert weapons/unarmed, +3 at Master, +4 at Legendary.'],
      ], 'proficiency_deltas' => [
        ['key' => 'unarmored', 'rank' => 'expert'],
      ]],
      15 => ['auto_features' => [
        ['id' => 'master-spellcaster-sorcerer', 'name' => 'Master Spellcaster',
          'description' => 'Spell attack rolls and spell DC proficiency increases to Master (applies to your bloodline tradition).'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'master'],
        ['key' => 'spell_dc', 'rank' => 'master'],
      ]],
      17 => ['auto_features' => [
        ['id' => 'bloodline-paragon', 'name' => 'Bloodline Paragon',
          'description' => 'Your bloodline power fully awakens. Add 2 spells from your bloodline\'s granted spell list (of ranks you can cast) to your repertoire for free. You also gain an additional 9th-level spell slot each day; this slot can only be used for bloodline spells or spells already in your repertoire.'],
      ]],
      19 => ['auto_features' => [
        ['id' => 'legendary-spellcaster-sorcerer', 'name' => 'Legendary Spellcaster',
          'description' => 'Spell attack rolls and spell DC proficiency increases to Legendary (applies to your bloodline tradition).'],
        ['id' => 'bloodline-perfection', 'name' => 'Bloodline Perfection',
          'description' => 'You gain 1 additional 10th-level spell slot. You can use this slot to heighten any spell in your repertoire to 10th level without needing a 10th-level version in your repertoire.'],
      ], 'proficiency_deltas' => [
        ['key' => 'spell_attack', 'rank' => 'legendary'],
        ['key' => 'spell_dc', 'rank' => 'legendary'],
      ]],
    ],
  ];

  public static function getClassAdvancement(string $class_name, int $level): array {
    // Universal PF2e advancement by level (applying to all classes).
    // Ancestry feats: 1, 5, 9, 13, 17
    // Skill feats: 2, 4, 6, 8, 10, 12, 14, 16, 18, 20
    // Class feats: every even level for the supported core cadence.
    // General feats: 3, 7, 11, 15, 19
    // Skill increases: 3, 7, 11, 15, 19
    // Ability boosts: 5, 10, 15, 20
    $class_feat = ['slot_type' => 'class_feat', 'label' => 'Class Feat'];
    $skill_feat  = ['slot_type' => 'skill_feat',  'label' => 'Skill Feat'];
    $general_feat = ['slot_type' => 'general_feat', 'label' => 'General Feat'];
    $ancestry_feat = ['slot_type' => 'ancestry_feat', 'label' => 'Ancestry Feat'];

    $universal = [
      2  => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 0],
      3  => ['feat_slots' => [$general_feat], 'skill_increases' => 1, 'ability_boosts' => 0],
      4  => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 0],
      5  => ['feat_slots' => [$ancestry_feat], 'skill_increases' => 0, 'ability_boosts' => 4],
      6  => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 0],
      7  => ['feat_slots' => [$general_feat], 'skill_increases' => 1, 'ability_boosts' => 0],
      8  => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 0],
      9  => ['feat_slots' => [$ancestry_feat], 'skill_increases' => 0, 'ability_boosts' => 0],
      10 => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 4],
      11 => ['feat_slots' => [$general_feat], 'skill_increases' => 1, 'ability_boosts' => 0],
      12 => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 0],
      13 => ['feat_slots' => [$ancestry_feat], 'skill_increases' => 0, 'ability_boosts' => 0],
      14 => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 0],
      15 => ['feat_slots' => [$general_feat], 'skill_increases' => 1, 'ability_boosts' => 4],
      16 => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 0],
      17 => ['feat_slots' => [$ancestry_feat], 'skill_increases' => 0, 'ability_boosts' => 0],
      18 => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 0],
      19 => ['feat_slots' => [$general_feat], 'skill_increases' => 1, 'ability_boosts' => 0],
      20 => ['feat_slots' => [$class_feat, $skill_feat],  'skill_increases' => 0, 'ability_boosts' => 4],
    ];

    $lvl_universal = $universal[$level] ?? ['feat_slots' => [$class_feat], 'skill_increases' => 0, 'ability_boosts' => 0];
    $class_data = CharacterRulesCatalog::CLASSES[$class_name] ?? [];
    if (($class_data['skill_increases_per_level'] ?? NULL) === 'every_level_from_2' && $level >= 2) {
      $lvl_universal['skill_increases'] = 1;
    }
    if (($class_data['skill_feats_per_level'] ?? NULL) === 'every_level'
      && !in_array('skill_feat', array_column($lvl_universal['feat_slots'], 'slot_type'), TRUE)) {
      $lvl_universal['feat_slots'][] = $skill_feat;
    }
    $class_specific = self::CLASS_ADVANCEMENT[$class_name][$level] ?? [];

    return [
      'hp_bonus' => CharacterRulesCatalog::CLASSES[$class_name]['hp'] ?? 8,
      'feat_slots' => $lvl_universal['feat_slots'],
      'skill_increases' => $lvl_universal['skill_increases'],
      'ability_boosts' => $lvl_universal['ability_boosts'],
      'proficiency_deltas' => $class_specific['proficiency_deltas'] ?? [],
      'auto_features' => $class_specific['auto_features'] ?? [],
    ];
  }

  /**
   * Build normalized advancement data for a class and target level.
   *
   * @throws \InvalidArgumentException
   */
  public function buildLevelPlan(string $class_name, int $level, array $character_data = []): array {
    $class_id = strtolower(trim($class_name));
    if ($class_id === '' || !isset(CharacterRulesCatalog::CLASSES[$class_id])) {
      throw new \InvalidArgumentException("Unsupported class '{$class_name}'", 400);
    }
    if ($level < 2 || $level > 20) {
      throw new \InvalidArgumentException("Unsupported target level '{$level}'", 400);
    }

    $class_data = CharacterRulesCatalog::CLASSES[$class_id];
    $legacy_advancement = self::getClassAdvancement($class_id, $level);
    if ($class_id === 'cleric') {
      $cleric = new ClericRuntimeService();
      $cleric_data = $character_data;
      $cleric_data['cleric_state']['doctrine'] = strtolower((string) (
        $character_data['subclass']
        ?? $character_data['basicInfo']['subclass']
        ?? ''
      ));
      $legacy_advancement['proficiency_deltas'] = array_values(array_merge(
        (array) ($legacy_advancement['proficiency_deltas'] ?? []),
        $cleric->doctrineDeltas($cleric_data, $level)
      ));
    }
    $feat_slots = is_array($legacy_advancement['feat_slots'] ?? NULL)
      ? $legacy_advancement['feat_slots']
      : [];
    $skill_increases = (int) ($legacy_advancement['skill_increases'] ?? 0);
    $ability_boosts = (int) ($legacy_advancement['ability_boosts'] ?? 0);
    $hp_bonus = (int) ($legacy_advancement['hp_bonus'] ?? ($class_data['hp'] ?? 8));
    $constitution = (int) ($character_data['abilities']['constitution'] ?? $character_data['abilities']['con'] ?? 10);
    $hp_bonus += (int) floor(($constitution - 10) / 2);
    $spellcasting_deltas = $this->resolveSpellcastingDeltas($class_id, $level, $character_data);
    $branch_requirements = $this->resolveBranchRequirements(
      $class_data,
      $character_data,
      $level
    );
    $choice_slots = $this->buildChoiceSlots($feat_slots, $skill_increases, $ability_boosts);
    foreach ($branch_requirements as $requirement) {
      $choice_slots[] = [
        'type' => 'branch_choice',
        'branch_field' => (string) ($requirement['field'] ?? ''),
        'canonical_field' => (string) (
          $requirement['canonical_field'] ?? $requirement['field'] ?? ''
        ),
        'label' => (string) ($requirement['label'] ?? 'Select class branch'),
        'options' => array_values((array) ($requirement['options'] ?? [])),
        'option_details' => $this->resolveBranchOptionDetails(
          $class_id,
          $class_data,
          $requirement
        ),
        'resolved' => FALSE,
      ];
    }

    return [
      'class_id' => $class_id,
      'target_level' => $level,
      'family' => $this->resolveClassFamily($class_id, $spellcasting_deltas, $class_data),
      'hp_bonus' => $hp_bonus,
      'auto_grants' => array_values($legacy_advancement['auto_features'] ?? []),
      'choice_slots' => $choice_slots,
      'proficiency_deltas' => array_values($legacy_advancement['proficiency_deltas'] ?? []),
      'spellcasting_deltas' => $spellcasting_deltas,
      'focus_or_class_resource_deltas' => $this->resolveFocusDeltas(
        $spellcasting_deltas,
        $class_id,
        $level
      ),
      'subclass_branch_requirements' => $branch_requirements,
      'universal_track_overrides' => [
        'feat_slots' => $feat_slots,
        'skill_increases' => $skill_increases,
        'ability_boosts' => $ability_boosts,
      ],
      'raw_advancement' => $legacy_advancement,
    ];
  }

  /**
   * Resolve full labels and descriptions for one class branch choice.
   *
   * @param array<string,mixed> $class_data
   * @param array<string,mixed> $requirement
   *
   * @return array<string,array{id:string,name:string,description:string}>
   */
  private function resolveBranchOptionDetails(
    string $class_id,
    array $class_data,
    array $requirement
  ): array {
    $field = strtolower((string) (
      $requirement['field'] ?? $requirement['canonical_field'] ?? ''
    ));
    $source = NULL;
    foreach ([
      $field,
      $class_id === 'wizard' && $field === 'arcane_school'
        ? 'arcane_school'
        : '',
      $class_id === 'druid' && $field === 'druid_order'
        ? 'order'
        : '',
    ] as $key) {
      if ($key !== '' && isset($class_data[$key])) {
        $source = $class_data[$key];
        break;
      }
    }
    if (!is_array($source) && $field === 'weapon_groups') {
      $source = ['options' => EquipmentCatalogService::getWeaponGroupOptions()];
    }
    $raw_options = is_array($source['options'] ?? NULL)
      ? $source['options']
      : (
        is_array($source['orders'] ?? NULL)
          ? $source['orders']
          : (
            is_array($source['schools'] ?? NULL)
              ? $source['schools']
              : []
          )
      );
    $details = [];
    foreach ((array) ($requirement['options'] ?? []) as $option) {
      $id = (string) $option;
      $definition = $raw_options[$id] ?? NULL;
      if (is_array($definition)) {
        $details[$id] = [
          'id' => $id,
          'name' => (string) (
            $definition['name'] ?? ucfirst(str_replace('-', ' ', $id))
          ),
          'description' => (string) (
            $definition['description']
            ?? $definition['note']
            ?? $definition['benefit']
            ?? ''
          ),
        ];
      }
      else {
        $details[$id] = [
          'id' => $id,
          'name' => is_string($definition)
            ? $definition
            : ucfirst(str_replace('-', ' ', $id)),
          'description' => '',
        ];
      }
    }
    return $details;
  }

  /**
   * Add full option metadata to persisted branch choices created before it
   * was part of the progression contract.
   *
   * @param array<int,array<string,mixed>> $choice_slots
   *
   * @return array<int,array<string,mixed>>
   */
  public function hydrateBranchChoiceDetails(
    string $class_id,
    array $choice_slots
  ): array {
    $class_id = strtolower(trim($class_id));
    $class_data = CharacterRulesCatalog::CLASSES[$class_id] ?? [];
    foreach ($choice_slots as &$choice) {
      if (($choice['type'] ?? '') !== 'branch_choice'
        || !empty($choice['option_details'])) {
        continue;
      }
      $choice['option_details'] = $this->resolveBranchOptionDetails(
        $class_id,
        $class_data,
        $choice
      );
    }
    unset($choice);
    return $choice_slots;
  }

  /**
   * Build the choice slot list for a target level.
   */
  private function buildChoiceSlots(array $feat_slots, int $skill_increases, int $ability_boosts): array {
    $slots = [];

    if ($ability_boosts > 0) {
      $slots[] = [
        'type' => 'ability_boosts',
        'count' => $ability_boosts,
        'label' => "Choose {$ability_boosts} ability boosts",
        'resolved' => FALSE,
      ];
    }

    for ($i = 0; $i < $skill_increases; $i++) {
      $slots[] = [
        'type' => 'skill_increase',
        'label' => 'Raise one skill proficiency rank by one step',
        'resolved' => FALSE,
      ];
    }

    foreach ($feat_slots as $slot) {
      $slots[] = [
        'type' => 'feat_choice',
        'slot_type' => $slot['slot_type'],
        'label' => $slot['label'],
        'resolved' => FALSE,
      ];
    }

    return $slots;
  }

  /**
   * Spellcasting at the target level, read from SpellcastingTables.
   */
  private function resolveSpellcastingDeltas(string $class_id, int $level, array $character_data): array {
    if ($class_id === 'champion') {
      return [
        'casting_ability' => 'charisma',
        'casting_type' => 'focus',
        'focus_pool_start' => 1,
      ];
    }
    if ($class_id === 'monk') {
      return [
        'casting_ability' => 'wisdom',
        'casting_type' => 'focus',
        'focus_pool_start' => 1,
      ];
    }
    if (!SpellcastingTables::isCaster($class_id)) {
      return [];
    }
    $caster = SpellcastingTables::forClass($class_id);
    $subclass = strtolower(trim((string) ($character_data['subclass'] ?? $character_data['basicInfo']['subclass'] ?? '')));
    $tradition = (string) ($caster['tradition'] ?? '');
    if ($class_id === 'summoner' && $subclass !== '') {
      $tradition = (string) (
        SummonerRuntimeService::EIDOLONS['types'][$subclass]['tradition'] ?? ''
      );
    }
    if ($class_id === 'sorcerer' && $subclass !== '') {
      $tradition = (string) (
        CharacterRulesCatalog::SORCERER_BLOODLINES[$subclass]['tradition'] ?? ''
      );
    }
    if ($class_id === 'witch' && $subclass !== '') {
      $tradition = (string) (
        CharacterRulesCatalog::WITCH_PATRONS[$subclass]['tradition'] ?? ''
      );
    }
    $current = SpellcastingTables::slots($class_id, $level, $subclass);
    $previous = SpellcastingTables::slots($class_id, $level - 1, $subclass);
    $cantrips = $current['cantrips'];
    unset($current['cantrips'], $previous['cantrips']);
    $current_slots = $this->normalizeSpellSlotMap($current);
    $previous_slots = $this->normalizeSpellSlotMap($previous);
    $gained_slots = [];
    foreach ($current_slots + array_fill_keys(array_keys($previous_slots), 0) as $slot_key => $count) {
      if ($count !== ($previous_slots[$slot_key] ?? 0)) {
        $gained_slots[$slot_key] = $count - ($previous_slots[$slot_key] ?? 0);
      }
    }

    return array_filter([
      'tradition' => $tradition,
      'casting_ability' => SpellCatalogService::getClassSpellcastingAbility($class_id),
      'casting_type' => $caster['casting'],
      'slots' => $current_slots,
      'gained_slots' => $gained_slots,
      'cantrips' => $cantrips,
      'focus_pool_start' => $caster['focus_pool_start'] ?? NULL,
      'spellbook_size_delta' => $caster['known_from'] === 'spellbook' ? $caster['spells_added_per_level'] : NULL,
      'school_slot_bonus' => $class_id === 'wizard'
        && strtolower($subclass) !== 'universalist'
        && $subclass !== ''
        ? 1
        : NULL,
    ], static fn($value): bool => $value !== NULL && $value !== [] && $value !== '');
  }

  /**
   * Convert class slot tables into canonical sheet slot keys.
   */
  private function normalizeSpellSlotMap(array $slot_map): array {
    $normalized = [];
    foreach ($slot_map as $rank => $count) {
      $normalized[$this->normalizeSpellSlotKey((string) $rank)] = (int) $count;
    }
    ksort($normalized, SORT_NATURAL);
    return $normalized;
  }

  /**
   * Normalize rank labels like 1 / 1st / first to the sheet slot keys.
   */
  private function normalizeSpellSlotKey(string $rank): string {
    $normalized = strtolower(trim($rank));
    return match ($normalized) {
      '1', '1st', 'first' => 'first',
      '2', '2nd', 'second' => 'second',
      '3', '3rd', 'third' => 'third',
      '4', '4th', 'fourth' => 'fourth',
      '5', '5th', 'fifth' => 'fifth',
      '6', '6th', 'sixth' => 'sixth',
      '7', '7th', 'seventh' => 'seventh',
      '8', '8th', 'eighth' => 'eighth',
      '9', '9th', 'ninth' => 'ninth',
      '10', '10th', 'tenth' => 'tenth',
      default => throw new \InvalidArgumentException('spell_rank_unknown:' . $rank),
    };
  }

  /**
   * Resolve a coarse class family for rollout/reporting.
   */
  private function resolveClassFamily(string $class_id, array $spellcasting_deltas, array $class_data): string {
    if (in_array($class_id, ['champion', 'monk'], TRUE)) {
      return 'resource-martial';
    }
    if ($spellcasting_deltas !== []) {
      $casting_type = (string) ($spellcasting_deltas['casting_type'] ?? '');
      if ($casting_type === 'prepared') {
        return 'prepared-caster';
      }
      if ($casting_type === 'spontaneous') {
        return 'spontaneous-caster';
      }
      return 'caster';
    }

    if ($class_id === 'rogue' || $class_id === 'investigator') {
      return 'skill-specialist';
    }

    return !empty($class_data['familiar']) ? 'resource-specialist' : 'martial';
  }

  /**
   * Surface focus pool/resource deltas separately from spell slots.
   */
  private function resolveFocusDeltas(
    array $spellcasting_deltas,
    string $class_id = '',
    int $level = 0
  ): array {
    if (empty($spellcasting_deltas['focus_pool_start'])) {
      if ($class_id === 'champion' && $level === 2) {
        return ['focus_pool_start' => 1];
      }
      return [];
    }

    return [
      'focus_pool_start' => (int) $spellcasting_deltas['focus_pool_start'],
    ];
  }

  /**
   * Report unresolved subclass branch requirements.
   */
  private function resolveBranchRequirements(
    array $class_data,
    array $character_data,
    int $level = 0
  ): array {
    $class_name = strtolower((string) ($class_data['id'] ?? ''));
    $current = strtolower(trim((string) ($character_data['subclass'] ?? $character_data['basicInfo']['subclass'] ?? '')));
    if (isset($class_data['hunters_edge']['options']) && $current === '') {
      return [[
        'field' => 'hunters_edge',
        'label' => "Hunter's Edge",
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys($class_data['hunters_edge']['options']),
      ]];
    }
    if ($class_name === 'sorcerer' && $current === '') {
      return [[
        'field' => 'bloodline',
        'label' => 'Bloodline',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(CharacterRulesCatalog::SORCERER_BLOODLINES),
      ]];
    }
    if ($class_name === 'oracle' && $current === '') {
      return [[
        'field' => 'mystery',
        'label' => 'Mystery',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => (array) $class_data['mystery']['options'],
      ]];
    }
    if (isset($class_data['path_to_perfection']) && in_array($level, [7, 11, 15], TRUE)) {
      $paths = array_map(
        'strtolower',
        (array) (
          $character_data['monk_state']['save_paths']
          ?? $character_data['save_paths']
          ?? []
        )
      );
      $options = array_values(array_diff(
        array_map('strtolower', (array) $class_data['path_to_perfection']['options']),
        $level === 11 ? $paths : []
      ));
      $field = 'monk_save_path_' . ($level === 7 ? '1' : ($level === 11 ? '2' : 'legendary'));
      if ($level === 15) {
        $options = $paths;
      }
      return [[
        'field' => $field,
        'label' => $level === 15 ? 'Legendary Path to Perfection' : 'Path to Perfection',
        'required' => TRUE,
        'canonical_field' => $field,
        'options' => $options,
      ]];
    }
    if (isset($class_data['deity_and_cause']['causes']) && $current === '') {
      return [[
        'field' => 'causes',
        'label' => 'Champion cause',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys($class_data['deity_and_cause']['causes']),
      ]];
    }
    if (isset($class_data['subclass']['options']) && $current === '') {
      $selection = $class_data['subclass'];
      $options = (array) $selection['options'];
      return [[
        'field' => 'subclass',
        'label' => (string) ($selection['label'] ?? 'Class path'),
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_is_list($options)
          ? array_values(array_filter(array_map(
              static fn(mixed $option): string => is_array($option)
                ? (string) ($option['id'] ?? '')
                : (string) $option,
              $options
            )))
          : array_keys($options),
      ]];
    }
    $selected_ally = strtolower(trim((string) (
      $character_data['divine_ally']
      ?? $character_data['champion_state']['divine_allies'][0]
      ?? ''
    )));
    if ($level === 3 && isset($class_data['divine_ally']['options']) && $selected_ally === '') {
      return [[
        'field' => 'divine_ally',
        'label' => 'Divine Ally',
        'required' => TRUE,
        'canonical_field' => 'divine_ally',
        'options' => array_keys($class_data['divine_ally']['options']),
      ]];
    }
    $branch_fields = [
      'instincts' => 'instinct',
      'instinct' => 'instinct',
      'causes' => 'cause',
      'rackets' => 'racket',
      'racket' => 'racket',
      'muses' => 'muse',
      'orders' => 'order',
      'mysteries' => 'mystery',
      'bloodlines' => 'bloodline',
      'arcane_theses' => 'arcane thesis',
      'patrons' => 'patron',
      'methodologies' => 'methodology',
      'style' => 'style',
      'styles' => 'style',
      'edges' => 'hunter edge',
    ];
    if (isset($class_data['doctrine']['options']) && $current === '') {
      return [[
        'field' => 'doctrine',
        'label' => 'Doctrine',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys($class_data['doctrine']['options']),
      ]];
    }
    if ($class_name === 'wizard') {
      $thesis = strtolower((string) (
        $character_data['arcane_thesis']
        ?? $character_data['wizard_state']['arcane_thesis']
        ?? ''
      ));
      $bond = strtolower((string) (
        $character_data['arcane_bond']
        ?? $character_data['wizard_state']['arcane_bond']
        ?? ''
      ));
      $requirements = [];
      if ($current === '') {
        $requirements[] = [
          'field' => 'arcane_school',
          'label' => 'Arcane School',
          'required' => TRUE,
          'canonical_field' => 'subclass',
          'options' => array_merge(
            (array) $class_data['arcane_school']['schools'],
            ['universalist']
          ),
        ];
      }
      if ($thesis === '') {
        $requirements[] = [
          'field' => 'arcane_thesis',
          'label' => 'Arcane Thesis',
          'required' => TRUE,
          'canonical_field' => 'arcane_thesis',
          'options' => array_keys(
            (array) $class_data['arcane_thesis']['options']
          ),
        ];
      }
      if ($bond === '') {
        $requirements[] = [
          'field' => 'arcane_bond',
          'label' => 'Arcane Bond',
          'required' => TRUE,
          'canonical_field' => 'arcane_bond',
          'options' => array_keys(
            (array) $class_data['arcane_bond']['options']
          ),
        ];
      }
      return $requirements;
    }
    if ($class_name === 'druid' && $current === '') {
      return [[
        'field' => 'druid_order',
        'label' => 'Druidic Order',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(
          (array) $class_data['order']['orders']
        ),
      ]];
    }
    if ($class_name === 'witch' && $current === '') {
      return [[
        'field' => 'patron',
        'label' => 'Patron',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(CharacterRulesCatalog::WITCH_PATRONS),
      ]];
    }
    if ($class_name === 'bard' && $current === '') {
      return [[
        'field' => 'muse',
        'label' => 'Muse',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(
          (array) $class_data['muse']['options']
        ),
      ]];
    }
    if ($class_name === 'investigator' && $current === '') {
      return [[
        'field' => 'methodology',
        'label' => 'Methodology',
        'required' => TRUE,
        'canonical_field' => 'methodology',
        'options' => array_keys(
          (array) $class_data['methodology']['options']
        ),
      ]];
    }
    if ($class_name === 'alchemist' && $current === '') {
      return [[
        'field' => 'research_field',
        'label' => 'Research Field',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(
          (array) $class_data['research_field']['options']
        ),
      ]];
    }

    foreach ($branch_fields as $field => $label) {
      if (!empty($class_data[$field]) && $current === '') {
        $selection = $class_data[$field];
        $options = is_array($selection['options'] ?? NULL)
          ? $selection['options']
          : [];
        return [[
          'field' => $field,
          'label' => ucfirst($label),
          'required' => TRUE,
          'canonical_field' => $field === 'instinct' ? 'instinct' : $field,
          'options' => array_keys($options),
        ]];
      }
    }
    if (!empty($class_data['weapon_groups']) && !array_key_exists($current, EquipmentCatalogService::getWeaponGroupOptions())) {
      return [[
        'field' => 'weapon_groups',
        'label' => 'Weapon group',
        'required' => TRUE,
        'canonical_field' => 'subclass',
        'options' => array_keys(EquipmentCatalogService::getWeaponGroupOptions()),
      ]];
    }

    return [];
  }

}
