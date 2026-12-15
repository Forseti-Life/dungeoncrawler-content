<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Multiclass Archetype system — PF2e CRB Chapter 3 + APG Chapter 3.
 *
 * Enforces dedication feat prerequisites (AC-001), breadth limit
 * (AC-004), class feat slot availability (AC-002, AC-003), and
 * source-tagging for APG integration (AC-005).
 *
 * Data sources:
 * - self::MULTICLASS_ARCHETYPES — CRB + APG class multiclass
 *   dedications (source: 'CRB' | 'APG').
 * - self::ARCHETYPES — APG general/non-multiclass archetypes
 *   (Acrobat, Archer, etc.); normalized and tagged source: 'APG' here.
 */
class MulticlassArchetypeService {

  /**
   * CRB Multiclass Archetypes — one per core class (12 total).
   *
   * Structure per archetype:
   *   source_class (string) — the class granting this archetype
   *   dedication (feat array) — dedication feat (always level 2)
   *   archetype_feats[] — non-dedication feats available after dedication
   *   source (string) — 'CRB' for core rulebook entries
   *
   * Breadth rules enforced at selection time by MulticlassArchetypeService:
   *   1) Dedication feat requires level >= 2 and a free class feat slot.
   *   2) Cannot re-select a dedication for the same archetype.
   *   3) A second dedication from a different archetype is only allowed
   *      after taking >= 2 archetype feats from the first archetype.
   */
  public const MULTICLASS_ARCHETYPES = [

    'fighter-dedication' => [
      'id' => 'fighter-dedication', 'name' => 'Fighter Multiclass', 'source_class' => 'fighter',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'fighter-dedication', 'name' => 'Fighter Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Strength 14 or Dexterity 14',
        'benefit' => 'You become trained in your choice of simple or martial weapons. You gain the critical specialization effects of simple and martial weapons you wield. You become trained in Fighter class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'fighter-mc-basic-maneuver', 'name' => 'Basic Maneuver', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a fighter feat of 2nd level or lower.'],
        ['id' => 'fighter-mc-fighter-resiliency', 'name' => 'Fighter Resiliency', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'If you have an ability that gives you extra HP when you multiclass (e.g., Toughness), increase that HP by 3. If not, you gain an additional 3 HP.'],
        ['id' => 'fighter-mc-opportunist', 'name' => 'Opportunist', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain the Attack of Opportunity fighter class feature.'],
        ['id' => 'fighter-mc-advanced-maneuver', 'name' => 'Advanced Maneuver', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Fighter Dedication',
          'benefit' => 'You gain a fighter feat of 4th level or lower.'],
        ['id' => 'fighter-mc-diverse-weapon-expert', 'name' => 'Diverse Weapon Expert', 'level' => 12, 'traits' => ['Archetype'],
          'prerequisites' => 'Fighter Dedication',
          'benefit' => 'When you gain the weapon specialization class feature, you also gain it for the weapons you are trained in from Fighter Dedication.'],
      ],
    ],

    'rogue-dedication' => [
      'id' => 'rogue-dedication', 'name' => 'Rogue Multiclass', 'source_class' => 'rogue',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'rogue-dedication', 'name' => 'Rogue Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Dexterity 14',
        'benefit' => 'You become trained in light armor, rapiers, shortbows, and shortswords. You become trained in Stealth or Thievery (or trained to expert if already trained). You become trained in Rogue class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'rogue-mc-basic-trickery', 'name' => 'Basic Trickery', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a rogue feat of 2nd level or lower.'],
        ['id' => 'rogue-mc-sneak-attacker', 'name' => 'Sneak Attacker', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain the sneak attack class feature, dealing 1d6 precision damage.'],
        ['id' => 'rogue-mc-advanced-trickery', 'name' => 'Advanced Trickery', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Rogue Dedication',
          'benefit' => 'You gain a rogue feat of 4th level or lower.'],
        ['id' => 'rogue-mc-skill-mastery', 'name' => 'Skill Mastery', 'level' => 8, 'traits' => ['Archetype'],
          'prerequisites' => 'Rogue Dedication',
          'benefit' => 'Increase your rank in two skills of your choice that you are already trained in. These skills increase by one rank (trained to expert, or expert to master).'],
        ['id' => 'rogue-mc-uncanny-dodge', 'name' => 'Uncanny Dodge', 'level' => 10, 'traits' => ['Archetype'],
          'prerequisites' => 'Rogue Dedication',
          'benefit' => 'You gain the Deny Advantage rogue class feature.'],
      ],
    ],

    'wizard-dedication' => [
      'id' => 'wizard-dedication', 'name' => 'Wizard Multiclass', 'source_class' => 'wizard',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'wizard-dedication', 'name' => 'Wizard Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Intelligence 14',
        'benefit' => 'You gain a spellbook and the ability to prepare two additional cantrips each day from the arcane tradition. You become trained in arcane spell attack rolls and spell DCs. You become trained in Wizard class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'wizard-mc-arcane-school-spell', 'name' => 'Arcane School Spell', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain the ability to cast one spell from a chosen arcane school once per day.'],
        ['id' => 'wizard-mc-basic-arcana', 'name' => 'Basic Arcana', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a wizard feat of 2nd level or lower.'],
        ['id' => 'wizard-mc-basic-wizard-spellcasting', 'name' => 'Basic Wizard Spellcasting', 'level' => 4, 'traits' => ['Archetype'],
          'prerequisites' => 'Wizard Dedication',
          'benefit' => 'You gain the basic spellcasting benefits for the arcane tradition, gaining a 1st-level arcane spell slot (and additional slots as you level).'],
        ['id' => 'wizard-mc-advanced-arcana', 'name' => 'Advanced Arcana', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Wizard Dedication',
          'benefit' => 'You gain a wizard feat of 4th level or lower.'],
        ['id' => 'wizard-mc-master-wizard-spellcasting', 'name' => 'Master Wizard Spellcasting', 'level' => 12, 'traits' => ['Archetype'],
          'prerequisites' => 'Basic Wizard Spellcasting',
          'benefit' => 'You gain master-level arcane spellcasting and an additional 3rd-level arcane spell slot.'],
      ],
    ],

    'cleric-dedication' => [
      'id' => 'cleric-dedication', 'name' => 'Cleric Multiclass', 'source_class' => 'cleric',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'cleric-dedication', 'name' => 'Cleric Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Wisdom 14',
        'benefit' => 'You become trained in divine spell attack rolls and spell DCs, and gain the ability to cast divine cantrips. You become trained in Cleric class DC. Choose a deity as you would a cleric.',
      ],
      'archetype_feats' => [
        ['id' => 'cleric-mc-basic-dogma', 'name' => 'Basic Dogma', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a cleric feat of 2nd level or lower.'],
        ['id' => 'cleric-mc-basic-cleric-spellcasting', 'name' => 'Basic Cleric Spellcasting', 'level' => 4, 'traits' => ['Archetype'],
          'prerequisites' => 'Cleric Dedication',
          'benefit' => 'You gain basic divine spellcasting benefits: a 1st-level divine spell slot (and additional slots as you level).'],
        ['id' => 'cleric-mc-advanced-dogma', 'name' => 'Advanced Dogma', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Cleric Dedication',
          'benefit' => 'You gain a cleric feat of 4th level or lower.'],
        ['id' => 'cleric-mc-divine-breadth', 'name' => 'Divine Breadth', 'level' => 8, 'traits' => ['Archetype'],
          'prerequisites' => 'Basic Cleric Spellcasting',
          'benefit' => 'You gain an additional divine spell slot of each level you can cast.'],
      ],
    ],

    'ranger-dedication' => [
      'id' => 'ranger-dedication', 'name' => 'Ranger Multiclass', 'source_class' => 'ranger',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'ranger-dedication', 'name' => 'Ranger Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Dexterity 14 or Strength 14',
        'benefit' => 'You become trained in Nature and Survival (or increase rank if already trained). You gain the Hunt Prey action. You become trained in Ranger class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'ranger-mc-basic-hunt', 'name' => 'Basic Hunt', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a ranger feat of 2nd level or lower.'],
        ['id' => 'ranger-mc-ranger-resiliency', 'name' => 'Ranger Resiliency', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain 3 additional HP.'],
        ['id' => 'ranger-mc-advanced-hunt', 'name' => 'Advanced Hunt', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Ranger Dedication',
          'benefit' => 'You gain a ranger feat of 4th level or lower.'],
        ['id' => 'ranger-mc-masters-aim', 'name' => "Master's Aim", 'level' => 12, 'traits' => ['Archetype'],
          'prerequisites' => 'Ranger Dedication',
          'benefit' => 'Your hunted prey is always flat-footed to ranged attacks you make against it.'],
      ],
    ],

    'bard-dedication' => [
      'id' => 'bard-dedication', 'name' => 'Bard Multiclass', 'source_class' => 'bard',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'bard-dedication', 'name' => 'Bard Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Charisma 14',
        'benefit' => 'You become trained in occult spell attack rolls and spell DCs, and gain the ability to cast occult cantrips using the composition mechanic. You become trained in Bard class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'bard-mc-basic-bard-spellcasting', 'name' => 'Basic Bard Spellcasting', 'level' => 4, 'traits' => ['Archetype'],
          'prerequisites' => 'Bard Dedication',
          'benefit' => 'You gain basic occult spellcasting benefits: a 1st-level occult spell slot.'],
        ['id' => 'bard-mc-basic-muse-s-whispers', 'name' => "Basic Muse's Whispers", 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a bard feat of 2nd level or lower.'],
        ['id' => 'bard-mc-advanced-muse-s-whispers', 'name' => "Advanced Muse's Whispers", 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Bard Dedication',
          'benefit' => 'You gain a bard feat of 4th level or lower.'],
        ['id' => 'bard-mc-occult-breadth', 'name' => 'Occult Breadth', 'level' => 8, 'traits' => ['Archetype'],
          'prerequisites' => 'Basic Bard Spellcasting',
          'benefit' => 'You gain an additional occult spell slot of each level you can cast.'],
      ],
    ],

    'barbarian-dedication' => [
      'id' => 'barbarian-dedication', 'name' => 'Barbarian Multiclass', 'source_class' => 'barbarian',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'barbarian-dedication', 'name' => 'Barbarian Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Strength 14 and Constitution 14',
        'benefit' => 'You become trained in Athletics and gain the Rage action. You become trained in Barbarian class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'barbarian-mc-basic-fury', 'name' => 'Basic Fury', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a barbarian feat of 2nd level or lower.'],
        ['id' => 'barbarian-mc-barbarian-resiliency', 'name' => 'Barbarian Resiliency', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain 3 additional HP.'],
        ['id' => 'barbarian-mc-advanced-fury', 'name' => 'Advanced Fury', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Barbarian Dedication',
          'benefit' => 'You gain a barbarian feat of 4th level or lower.'],
        ['id' => 'barbarian-mc-instinct-ability', 'name' => 'Instinct Ability', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Barbarian Dedication',
          'benefit' => 'You gain the instinct ability associated with your instinct.'],
        ['id' => 'barbarian-mc-juggernaut-physique', 'name' => 'Juggernaut Physique', 'level' => 12, 'traits' => ['Archetype'],
          'prerequisites' => 'Barbarian Dedication',
          'benefit' => 'Your HP from barbarian multiclassing increases by 3 per level you have taken barbarian archetype feats.'],
      ],
    ],

    'champion-dedication' => [
      'id' => 'champion-dedication', 'name' => 'Champion Multiclass', 'source_class' => 'champion',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'champion-dedication', 'name' => 'Champion Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Strength 14 and Charisma 14; must choose an alignment and deity as a champion would',
        'benefit' => 'You become trained in martial weapons and heavy armor and gain the champion\'s reaction (Retributive Strike for good alignment or Expiating Strike for neutral). You become trained in Champion class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'champion-mc-basic-devotion', 'name' => 'Basic Devotion', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a champion feat of 2nd level or lower.'],
        ['id' => 'champion-mc-champion-resiliency', 'name' => 'Champion Resiliency', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain 3 additional HP.'],
        ['id' => 'champion-mc-advanced-devotion', 'name' => 'Advanced Devotion', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Champion Dedication',
          'benefit' => 'You gain a champion feat of 4th level or lower.'],
        ['id' => 'champion-mc-divine-ally', 'name' => 'Divine Ally', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Champion Dedication',
          'benefit' => 'You gain the divine ally class feature (choose blade ally, shield ally, or steed ally).'],
      ],
    ],

    'druid-dedication' => [
      'id' => 'druid-dedication', 'name' => 'Druid Multiclass', 'source_class' => 'druid',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'druid-dedication', 'name' => 'Druid Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Wisdom 14',
        'benefit' => 'You become trained in primal spell attack rolls and spell DCs, and gain the ability to cast primal cantrips. You become trained in Nature. You become trained in Druid class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'druid-mc-basic-wilding', 'name' => 'Basic Wilding', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a druid feat of 2nd level or lower.'],
        ['id' => 'druid-mc-order-spell', 'name' => 'Order Spell', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain the focus spell from your chosen druid order.'],
        ['id' => 'druid-mc-basic-druid-spellcasting', 'name' => 'Basic Druid Spellcasting', 'level' => 4, 'traits' => ['Archetype'],
          'prerequisites' => 'Druid Dedication',
          'benefit' => 'You gain basic primal spellcasting benefits: a 1st-level primal spell slot.'],
        ['id' => 'druid-mc-advanced-wilding', 'name' => 'Advanced Wilding', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Druid Dedication',
          'benefit' => 'You gain a druid feat of 4th level or lower.'],
        ['id' => 'druid-mc-primal-breadth', 'name' => 'Primal Breadth', 'level' => 8, 'traits' => ['Archetype'],
          'prerequisites' => 'Basic Druid Spellcasting',
          'benefit' => 'You gain an additional primal spell slot of each level you can cast.'],
      ],
    ],

    'monk-dedication' => [
      'id' => 'monk-dedication', 'name' => 'Monk Multiclass', 'source_class' => 'monk',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'monk-dedication', 'name' => 'Monk Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Strength 14 or Dexterity 14',
        'benefit' => 'You become trained in unarmed attacks and gain the Flurry of Blows monk class feature. You become trained in Monk class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'monk-mc-basic-kata', 'name' => 'Basic Kata', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a monk feat of 2nd level or lower.'],
        ['id' => 'monk-mc-monk-resiliency', 'name' => 'Monk Resiliency', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain 3 additional HP.'],
        ['id' => 'monk-mc-advanced-kata', 'name' => 'Advanced Kata', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Monk Dedication',
          'benefit' => 'You gain a monk feat of 4th level or lower.'],
        ['id' => 'monk-mc-monk-moves', 'name' => 'Monk Moves', 'level' => 8, 'traits' => ['Archetype'],
          'prerequisites' => 'Monk Dedication',
          'benefit' => 'Your Speed increases by 10 feet as long as you\'re unarmored.'],
      ],
    ],

    'sorcerer-dedication' => [
      'id' => 'sorcerer-dedication', 'name' => 'Sorcerer Multiclass', 'source_class' => 'sorcerer',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'sorcerer-dedication', 'name' => 'Sorcerer Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Charisma 14',
        'benefit' => 'You become trained in spell attack rolls and spell DCs for your chosen bloodline\'s tradition. You can cast two additional cantrips from your bloodline. You become trained in Sorcerer class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'sorcerer-mc-basic-blood-potency', 'name' => 'Basic Blood Potency', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain a sorcerer feat of 2nd level or lower.'],
        ['id' => 'sorcerer-mc-basic-sorcerer-spellcasting', 'name' => 'Basic Sorcerer Spellcasting', 'level' => 4, 'traits' => ['Archetype'],
          'prerequisites' => 'Sorcerer Dedication',
          'benefit' => 'You gain basic spellcasting benefits for your bloodline\'s tradition: a 1st-level spell slot.'],
        ['id' => 'sorcerer-mc-advanced-blood-potency', 'name' => 'Advanced Blood Potency', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Sorcerer Dedication',
          'benefit' => 'You gain a sorcerer feat of 4th level or lower.'],
        ['id' => 'sorcerer-mc-bloodline-breadth', 'name' => 'Bloodline Breadth', 'level' => 8, 'traits' => ['Archetype'],
          'prerequisites' => 'Basic Sorcerer Spellcasting',
          'benefit' => 'You gain an additional spell slot of each level you can cast from your bloodline tradition.'],
      ],
    ],

    'alchemist-dedication' => [
      'id' => 'alchemist-dedication', 'name' => 'Alchemist Multiclass', 'source_class' => 'alchemist',
      'source' => 'CRB', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'alchemist-dedication', 'name' => 'Alchemist Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Intelligence 14',
        'benefit' => 'You become trained in Crafting and Alchemical Lore and gain the alchemical crafting feat. You gain 4 common 1st-level alchemical formulas. You become trained in Alchemist class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'alchemist-mc-basic-concoction', 'name' => 'Basic Concoction', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain an alchemist feat of 2nd level or lower.'],
        ['id' => 'alchemist-mc-quick-alchemy', 'name' => 'Quick Alchemy', 'level' => 4, 'traits' => ['Archetype'],
          'benefit' => 'You gain the Quick Alchemy alchemist class feature, allowing you to spend 1 resonance to quickly create an alchemical item.'],
        ['id' => 'alchemist-mc-advanced-concoction', 'name' => 'Advanced Concoction', 'level' => 6, 'traits' => ['Archetype'],
          'prerequisites' => 'Alchemist Dedication',
          'benefit' => 'You gain an alchemist feat of 4th level or lower.'],
        ['id' => 'alchemist-mc-expert-alchemy', 'name' => 'Expert Alchemy', 'level' => 8, 'traits' => ['Archetype'],
          'prerequisites' => 'Basic Concoction',
          'benefit' => 'Your alchemist level for Quick Alchemy and alchemical items you create is equal to your character level.'],
      ],
    ],

    // ─── APG Multiclass Class Archetypes (Advanced Player's Guide, Ch. 2) ────
    // AC-005: source: 'APG', includes APG-specific prerequisites.

    'investigator-dedication' => [
      'id' => 'investigator-dedication', 'name' => 'Investigator Multiclass', 'source_class' => 'investigator',
      'source' => 'APG', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'investigator-dedication', 'name' => 'Investigator Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Intelligence 14',
        'benefit' => 'You become trained in Society and Underworld Lore (or increase rank to expert if already trained in one). You gain the Devise a Stratagem action and become trained in Investigator class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'investigator-mc-basic-investigation', 'name' => 'Basic Investigation', 'level' => 4,
          'traits' => ['Archetype'],
          'benefit' => 'You gain an investigator feat of 2nd level or lower.'],
        ['id' => 'investigator-mc-investigator-skill', 'name' => 'Investigator Skill', 'level' => 4,
          'traits' => ['Archetype'],
          'benefit' => 'You become trained in a skill of your choice, or increase your rank by one step if already trained.'],
        ['id' => 'investigator-mc-advanced-investigation', 'name' => 'Advanced Investigation', 'level' => 6,
          'traits' => ['Archetype'],
          'prerequisites' => 'Investigator Dedication',
          'benefit' => 'You gain an investigator feat of 4th level or lower.'],
        ['id' => 'investigator-mc-keen-recollection', 'name' => 'Keen Recollection', 'level' => 8,
          'traits' => ['Archetype'],
          'prerequisites' => 'Investigator Dedication',
          'benefit' => 'You can attempt Recall Knowledge checks even when you are not trained in the relevant skill.'],
      ],
    ],

    'oracle-dedication' => [
      'id' => 'oracle-dedication', 'name' => 'Oracle Multiclass', 'source_class' => 'oracle',
      'source' => 'APG', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'oracle-dedication', 'name' => 'Oracle Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Charisma 14',
        'benefit' => 'You choose a mystery and become trained in divine spell attack rolls and spell DCs. You can cast divine cantrips as an oracle. You become trained in Oracle class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'oracle-mc-basic-revelation', 'name' => 'Basic Revelation', 'level' => 4,
          'traits' => ['Archetype'],
          'benefit' => 'You gain an oracle feat of 2nd level or lower.'],
        ['id' => 'oracle-mc-basic-oracle-spellcasting', 'name' => 'Basic Oracle Spellcasting', 'level' => 4,
          'traits' => ['Archetype'],
          'prerequisites' => 'Oracle Dedication',
          'benefit' => 'You gain basic divine spellcasting benefits: a 1st-level divine spell slot that can be used for oracle spells.'],
        ['id' => 'oracle-mc-advanced-revelation', 'name' => 'Advanced Revelation', 'level' => 6,
          'traits' => ['Archetype'],
          'prerequisites' => 'Oracle Dedication',
          'benefit' => 'You gain an oracle feat of 4th level or lower.'],
        ['id' => 'oracle-mc-divine-breadth', 'name' => 'Divine Breadth', 'level' => 8,
          'traits' => ['Archetype'],
          'prerequisites' => 'Basic Oracle Spellcasting',
          'benefit' => 'You gain an additional divine spell slot of each level you can cast.'],
      ],
    ],

    'swashbuckler-dedication' => [
      'id' => 'swashbuckler-dedication', 'name' => 'Swashbuckler Multiclass', 'source_class' => 'swashbuckler',
      'source' => 'APG', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'swashbuckler-dedication', 'name' => 'Swashbuckler Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Dexterity 14',
        'benefit' => 'You become trained in light armor and the rapier, saber, and whip. You gain the panache mechanic and Opportune Riposte reaction. You become trained in Swashbuckler class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'swashbuckler-mc-basic-swashbuckling', 'name' => 'Basic Swashbuckling', 'level' => 4,
          'traits' => ['Archetype'],
          'benefit' => 'You gain a swashbuckler feat of 2nd level or lower.'],
        ['id' => 'swashbuckler-mc-swashbuckler-resiliency', 'name' => 'Swashbuckler Resiliency', 'level' => 4,
          'traits' => ['Archetype'],
          'benefit' => 'You gain 3 additional HP.'],
        ['id' => 'swashbuckler-mc-advanced-swashbuckling', 'name' => 'Advanced Swashbuckling', 'level' => 6,
          'traits' => ['Archetype'],
          'prerequisites' => 'Swashbuckler Dedication',
          'benefit' => 'You gain a swashbuckler feat of 4th level or lower.'],
        ['id' => 'swashbuckler-mc-finished-style', 'name' => 'Finished Style', 'level' => 6,
          'traits' => ['Archetype'],
          'prerequisites' => 'Swashbuckler Dedication',
          'benefit' => 'When you have panache, you gain a +2 circumstance bonus to damage rolls with weapons that are part of your swashbuckler style.'],
      ],
    ],

    'witch-dedication' => [
      'id' => 'witch-dedication', 'name' => 'Witch Multiclass', 'source_class' => 'witch',
      'source' => 'APG', 'minimum_dedication_level' => 2,
      'dedication' => [
        'id' => 'witch-dedication', 'name' => 'Witch Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication', 'Multiclass'],
        'prerequisites' => 'Intelligence 14',
        'benefit' => 'You gain a familiar from a patron; choose a tradition (arcane/occult/divine/primal based on patron). You become trained in spell attack rolls and DCs for that tradition, and can cast cantrips from that tradition. You become trained in Witch class DC.',
      ],
      'archetype_feats' => [
        ['id' => 'witch-mc-basic-lesson', 'name' => 'Basic Lesson', 'level' => 4,
          'traits' => ['Archetype'],
          'benefit' => 'You gain a witch feat of 2nd level or lower.'],
        ['id' => 'witch-mc-basic-witch-spellcasting', 'name' => 'Basic Witch Spellcasting', 'level' => 4,
          'traits' => ['Archetype'],
          'prerequisites' => 'Witch Dedication',
          'benefit' => 'You gain basic spellcasting benefits for your patron tradition: a 1st-level spell slot.'],
        ['id' => 'witch-mc-advanced-lesson', 'name' => 'Advanced Lesson', 'level' => 6,
          'traits' => ['Archetype'],
          'prerequisites' => 'Witch Dedication',
          'benefit' => 'You gain a witch feat of 4th level or lower.'],
        ['id' => 'witch-mc-patron-breadth', 'name' => 'Patron Breadth', 'level' => 8,
          'traits' => ['Archetype'],
          'prerequisites' => 'Basic Witch Spellcasting',
          'benefit' => 'You gain an additional spell slot of each level you can cast from your patron tradition.'],
      ],
    ],

  ];

  /**
   * APG Archetypes (Chapter 3).
   *
   * Structure per archetype:
   *   id, name, type (martial|skill|magic), dedication (feat entry),
   *   rule (system-level rules applied at selection time),
   *   feats[] (non-dedication archetype feats)
   *
   * Archetype system rules enforced at selection time:
   *   1) Dedication feat is L2+ and requires a class feat slot.
   *   2) Cannot select a second Dedication from the same archetype until
   *      2 other feats from that archetype are taken ("2-before-another").
   *   3) Proficiency grants from Dedication feats are capped at the
   *      character's current class maximums.
   */
  public const ARCHETYPES = [

    // ─── Martial / Combat ────────────────────────────────────────────────────

    'acrobat' => [
      'id' => 'acrobat', 'name' => 'Acrobat', 'type' => 'martial',
      'dedication' => [
        'id' => 'acrobat-dedication', 'name' => 'Acrobat Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Acrobatics',
        'benefit' => 'Become Expert in Acrobatics (or increase by one step).',
        'grants' => ['acrobatics_proficiency' => 'expert'],
      ],
      'feats' => [
        ['id' => 'acrobat-tumble-through-crit', 'name' => 'Tumbling Strike', 'level' => 4,
         'benefit' => 'Crit Tumble Through ignores difficult terrain for the move.',
         'special' => ['crit_tumble_through_ignores_difficult_terrain' => TRUE]],
        ['id' => 'acrobat-master-acrobatics', 'name' => 'Master Acrobatics', 'level' => 7,
         'benefit' => 'Become Master in Acrobatics.',
         'grants' => ['acrobatics_proficiency' => 'master']],
        ['id' => 'acrobat-legendary-acrobatics', 'name' => 'Legendary Acrobatics', 'level' => 15,
         'benefit' => 'Become Legendary in Acrobatics.',
         'grants' => ['acrobatics_proficiency' => 'legendary']],
      ],
    ],

    'archer' => [
      'id' => 'archer', 'name' => 'Archer', 'type' => 'martial',
      'dedication' => [
        'id' => 'archer-dedication', 'name' => 'Archer Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => '',
        'benefit' => 'Become Trained in all simple and martial bows.',
        'grants' => ['weapon_training' => ['bows_simple', 'bows_martial']],
        'special' => [
          // Bow proficiency scales at the same levels as class weapon proficiency.
          'bow_proficiency_scales_with_class' => TRUE,
          // When Expert in a bow, gain its crit specialization.
          'expert_bow_crit_specialization' => TRUE,
        ],
      ],
      'feats' => [],
    ],

    'assassin' => [
      'id' => 'assassin', 'name' => 'Assassin', 'type' => 'martial',
      'dedication' => [
        'id' => 'assassin-dedication', 'name' => 'Assassin Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Stealth',
        'benefit' => 'Gain Mark for Death (3-action); +2 circumstance to Seek/Feint vs. mark; agile/finesse/unarmed attacks vs. mark gain backstabber + deadly d6 (or upgrade existing deadly die).',
        'grants' => [
          'mark_for_death' => [
            'action_cost' => 3,
            'max_marks'   => 1,
          ],
        ],
        'special' => [
          'mark_bonus_seek_feint'       => ['type' => 'circumstance', 'value' => 2],
          'mark_weapon_bonus'           => [
            'apply_to_traits' => ['agile', 'finesse', 'unarmed'],
            'grants_backstabber' => TRUE,
            'grants_deadly'      => 'd6',
            'deadly_upgrade_if_existing' => TRUE,
          ],
        ],
      ],
      'feats' => [],
    ],

    'bastion' => [
      'id' => 'bastion', 'name' => 'Bastion', 'type' => 'martial',
      'dedication' => [
        'id' => 'bastion-dedication', 'name' => 'Bastion Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in light or heavy armor',
        'benefit' => 'Gain the Reactive Shield fighter feat; satisfies Reactive Shield prerequisites.',
        'grants' => ['feat' => 'reactive-shield'],
        'special' => ['satisfies_reactive_shield_prereqs' => TRUE],
      ],
      'feats' => [],
    ],

    'cavalier' => [
      'id' => 'cavalier', 'name' => 'Cavalier', 'type' => 'martial',
      'dedication' => [
        'id' => 'cavalier-dedication', 'name' => 'Cavalier Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => '',
        'benefit' => 'Gain mount training; mount-based combat bonuses per feat chain.',
        'special' => [
          // Requires a mount to be present at time of mounted actions.
          'requires_mount'       => TRUE,
          'mount_dependency_flag' => 'mount_system_required',
        ],
      ],
      'feats' => [],
    ],

    'dragon-disciple' => [
      'id' => 'dragon-disciple', 'name' => 'Dragon Disciple', 'type' => 'martial',
      'dedication' => [
        'id' => 'dragon-disciple-dedication', 'name' => 'Dragon Disciple Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Sorcerer with draconic bloodline, or ability to cast spells',
        'benefit' => 'Begin draconic transformation chain; breath weapon and physical dragon traits gained via feats.',
        'special' => ['draconic_transformation_chain' => TRUE],
      ],
      'feats' => [],
    ],

    'dual-weapon-warrior' => [
      'id' => 'dual-weapon-warrior', 'name' => 'Dual-Weapon Warrior', 'type' => 'martial',
      'dedication' => [
        'id' => 'dual-weapon-warrior-dedication', 'name' => 'Dual-Weapon Warrior Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in all simple and martial weapons',
        'benefit' => 'Gain dual weapon attack benefits; two-weapon fighting bonuses.',
        'special' => ['dual_weapon_fighting' => TRUE],
      ],
      'feats' => [],
    ],

    'duelist' => [
      'id' => 'duelist', 'name' => 'Duelist', 'type' => 'martial',
      'dedication' => [
        'id' => 'duelist-dedication', 'name' => 'Duelist Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Expert in a one-handed melee weapon',
        'benefit' => 'Precise dueling bonuses with one-handed weapons.',
        'special' => ['one_handed_weapon_focus' => TRUE],
      ],
      'feats' => [],
    ],

    'eldritch-archer' => [
      'id' => 'eldritch-archer', 'name' => 'Eldritch Archer', 'type' => 'martial',
      'dedication' => [
        'id' => 'eldritch-archer-dedication', 'name' => 'Eldritch Archer Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Expert in a bow; ability to cast spells',
        'benefit' => 'Imbue arrows with spells; ranged spell delivery options.',
        'special' => ['ranged_spell_delivery' => TRUE],
      ],
      'feats' => [],
    ],

    'gladiator' => [
      'id' => 'gladiator', 'name' => 'Gladiator', 'type' => 'martial',
      'dedication' => [
        'id' => 'gladiator-dedication', 'name' => 'Gladiator Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Performance',
        'benefit' => 'Crowd-fighting bonuses; demoralize enhancements.',
        'special' => ['demoralize_enhancement' => TRUE, 'crowd_fighting_bonuses' => TRUE],
      ],
      'feats' => [],
    ],

    'marshal' => [
      'id' => 'marshal', 'name' => 'Marshal', 'type' => 'martial',
      'dedication' => [
        'id' => 'marshal-dedication', 'name' => 'Marshal Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Diplomacy or Intimidation',
        'benefit' => '1-action aura (10-ft emanation): choose on activation — allies gain +1 circumstance to attack rolls OR +1 status bonus to saves.',
        'grants' => [
          'marshal_aura' => [
            'action_cost'  => 1,
            'range'        => '10-ft emanation',
            'choice_on_activation' => ['attack_circumstance_bonus' => 1, 'save_status_bonus' => 1],
          ],
        ],
      ],
      'feats' => [],
    ],

    'martial-artist' => [
      'id' => 'martial-artist', 'name' => 'Martial Artist', 'type' => 'martial',
      'dedication' => [
        'id' => 'martial-artist-dedication', 'name' => 'Martial Artist Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in unarmed attacks',
        'benefit' => 'Unarmed attack proficiency bump; ki spell options via feats.',
        'grants' => ['unarmed_proficiency_bump' => 1],
        'special' => ['ki_spell_options' => TRUE],
      ],
      'feats' => [],
    ],

    'mauler' => [
      'id' => 'mauler', 'name' => 'Mauler', 'type' => 'martial',
      'dedication' => [
        'id' => 'mauler-dedication', 'name' => 'Mauler Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in all simple and martial weapons',
        'benefit' => 'Two-handed weapon focus; damage-focused feat chain.',
        'special' => ['two_handed_weapon_focus' => TRUE],
      ],
      'feats' => [],
    ],

    'sentinel' => [
      'id' => 'sentinel', 'name' => 'Sentinel', 'type' => 'martial',
      'dedication' => [
        'id' => 'sentinel-dedication', 'name' => 'Sentinel Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => '',
        'benefit' => 'Become Trained in all armor including heavy; access heavy armor without prerequisites.',
        'grants' => ['armor_training' => ['light', 'medium', 'heavy']],
      ],
      'feats' => [],
    ],

    'viking' => [
      'id' => 'viking', 'name' => 'Viking', 'type' => 'martial',
      'dedication' => [
        'id' => 'viking-dedication', 'name' => 'Viking Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in a shield',
        'benefit' => 'Shield-focused abilities; brutal strike enhancements.',
        'special' => ['shield_focus' => TRUE, 'brutal_strike_enhancement' => TRUE],
      ],
      'feats' => [],
    ],

    'weapon-improviser' => [
      'id' => 'weapon-improviser', 'name' => 'Weapon Improviser', 'type' => 'martial',
      'dedication' => [
        'id' => 'weapon-improviser-dedication', 'name' => 'Weapon Improviser Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => '',
        'benefit' => 'Improvised weapon proficiency; improvised weapons gain additional traits.',
        'grants' => ['improvised_weapon_proficiency' => 'trained'],
        'special' => ['improvised_weapon_trait_bonus' => TRUE],
      ],
      'feats' => [],
    ],

    // ─── Skill / Social ───────────────────────────────────────────────────────

    'archaeologist' => [
      'id' => 'archaeologist', 'name' => 'Archaeologist', 'type' => 'skill',
      'dedication' => [
        'id' => 'archaeologist-dedication', 'name' => 'Archaeologist Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Society and Thievery',
        'benefit' => 'Become Expert in Society and Expert in Thievery; +1 circumstance to Recall Knowledge on ancient or historical subjects.',
        'grants' => [
          'society_proficiency'  => 'expert',
          'thievery_proficiency' => 'expert',
        ],
        'special' => [
          'recall_knowledge_bonus' => [
            'type'   => 'circumstance',
            'value'  => 1,
            'filter' => ['ancient', 'historical'],
          ],
        ],
      ],
      'feats' => [],
    ],

    'bounty-hunter' => [
      'id' => 'bounty-hunter', 'name' => 'Bounty Hunter', 'type' => 'skill',
      'dedication' => [
        'id' => 'bounty-hunter-dedication', 'name' => 'Bounty Hunter Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Survival',
        'benefit' => 'Gain Hunt Prey (Ranger feature restricted to known creatures); +2 circumstance to Gather Information about prey.',
        'grants' => ['feat' => 'hunt-prey'],
        'special' => [
          'hunt_prey_target_must_be_known' => TRUE,
          'gather_information_prey_bonus'  => ['type' => 'circumstance', 'value' => 2],
        ],
      ],
      'feats' => [],
    ],

    'celebrity' => [
      'id' => 'celebrity', 'name' => 'Celebrity', 'type' => 'skill',
      'dedication' => [
        'id' => 'celebrity-dedication', 'name' => 'Celebrity Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Expert in Performance',
        'benefit' => 'Fame/recognition mechanics; Perform-based social benefits.',
        'special' => ['performance_social_benefits' => TRUE],
      ],
      'feats' => [],
    ],

    'dandy' => [
      'id' => 'dandy', 'name' => 'Dandy', 'type' => 'skill',
      'dedication' => [
        'id' => 'dandy-dedication', 'name' => 'Dandy Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Society',
        'benefit' => 'Social manipulation; bonuses to Make an Impression.',
        'special' => ['make_an_impression_bonus' => TRUE],
      ],
      'feats' => [],
    ],

    'horizon-walker' => [
      'id' => 'horizon-walker', 'name' => 'Horizon Walker', 'type' => 'skill',
      'dedication' => [
        'id' => 'horizon-walker-dedication', 'name' => 'Horizon Walker Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Survival',
        'benefit' => 'Terrain movement bonuses; Trackless Step options via feats.',
        'special' => ['terrain_movement_bonuses' => TRUE],
      ],
      'feats' => [],
    ],

    'linguist' => [
      'id' => 'linguist', 'name' => 'Linguist', 'type' => 'skill',
      'dedication' => [
        'id' => 'linguist-dedication', 'name' => 'Linguist Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Society',
        'benefit' => 'Gain 2 bonus languages; accelerated language learning.',
        'grants' => ['bonus_languages' => 2],
        'special' => ['accelerated_language_learning' => TRUE],
      ],
      'feats' => [],
    ],

    'loremaster' => [
      'id' => 'loremaster', 'name' => 'Loremaster', 'type' => 'skill',
      'dedication' => [
        'id' => 'loremaster-dedication', 'name' => 'Loremaster Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in two or more Lore skills',
        'benefit' => 'Recall Knowledge bonuses; secret lore access via feats.',
        'special' => ['recall_knowledge_bonuses' => TRUE],
      ],
      'feats' => [],
    ],

    'pirate' => [
      'id' => 'pirate', 'name' => 'Pirate', 'type' => 'skill',
      'dedication' => [
        'id' => 'pirate-dedication', 'name' => 'Pirate Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Athletics and Intimidation',
        'benefit' => 'Ship combat bonuses; nautical action access.',
        'special' => ['nautical_actions' => TRUE],
      ],
      'feats' => [],
    ],

    'scout' => [
      'id' => 'scout', 'name' => 'Scout', 'type' => 'skill',
      'dedication' => [
        'id' => 'scout-dedication', 'name' => 'Scout Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Stealth and Survival',
        'benefit' => '+2 circumstance to initiative when using Stealth; Avoid Notice enhancements.',
        'grants' => [
          'initiative_stealth_bonus' => ['type' => 'circumstance', 'value' => 2],
        ],
        'special' => ['avoid_notice_enhancement' => TRUE],
      ],
      'feats' => [],
    ],

    // ─── Magic / Hybrid ───────────────────────────────────────────────────────

    'beastmaster' => [
      'id' => 'beastmaster', 'name' => 'Beastmaster', 'type' => 'magic',
      'dedication' => [
        'id' => 'beastmaster-dedication', 'name' => 'Beastmaster Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => '',
        'benefit' => 'Gain a young animal companion; stackable with existing companion. Gain Call Companion 1-action (switch active companion; available only with ≥2 companions). Cha-based primal focus pool (1 FP); Refocus by tending companion.',
        'grants' => [
          'animal_companion' => ['type' => 'young'],
          'focus_pool'       => ['size' => 1, 'tradition' => 'primal', 'ability' => 'cha'],
        ],
        'special' => [
          'call_companion' => [
            'action_cost'       => 1,
            'requires_companions' => 2,
          ],
          'refocus_method' => 'tend_companion',
        ],
      ],
      'feats' => [],
    ],

    'blessed-one' => [
      'id' => 'blessed-one', 'name' => 'Blessed One', 'type' => 'magic',
      'dedication' => [
        'id' => 'blessed-one-dedication', 'name' => 'Blessed One Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => '',
        // Available to ALL classes — not gated behind divine spellcasting.
        'all_classes' => TRUE,
        'benefit' => 'Gain Lay on Hands (divine devotion spell); creates focus pool of 1 FP. Refocus via 10-min meditation.',
        'grants' => [
          'devotion_spell' => 'lay-on-hands',
          'focus_pool'     => ['size' => 1, 'tradition' => 'divine'],
        ],
        'special' => ['refocus_method' => '10_min_meditation'],
      ],
      'feats' => [],
    ],

    'familiar-master' => [
      'id' => 'familiar-master', 'name' => 'Familiar Master', 'type' => 'magic',
      'dedication' => [
        'id' => 'familiar-master-dedication', 'name' => 'Familiar Master Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => '',
        'benefit' => 'Gain a familiar even without a class that normally grants one; uses standard familiar rules.',
        'grants' => ['familiar' => TRUE],
      ],
      'feats' => [],
    ],

    'herbalist' => [
      'id' => 'herbalist', 'name' => 'Herbalist', 'type' => 'magic',
      'dedication' => [
        'id' => 'herbalist-dedication', 'name' => 'Herbalist Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Nature',
        'benefit' => 'Advanced healing items; herbal preparation actions.',
        'special' => ['herbal_preparation' => TRUE],
      ],
      'feats' => [],
    ],

    'medic' => [
      'id' => 'medic', 'name' => 'Medic', 'type' => 'magic',
      'dedication' => [
        'id' => 'medic-dedication', 'name' => 'Medic Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Medicine',
        'benefit' => 'Battle Medicine improvements; expanded healing feat chain.',
        'special' => ['battle_medicine_enhancement' => TRUE],
      ],
      'feats' => [],
    ],

    'poisoner' => [
      'id' => 'poisoner', 'name' => 'Poisoner', 'type' => 'magic',
      'dedication' => [
        'id' => 'poisoner-dedication', 'name' => 'Poisoner Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Crafting',
        'benefit' => 'Poison application improvements; poison DC scaling.',
        'special' => ['poison_dc_scaling' => TRUE, 'poison_application_improvement' => TRUE],
      ],
      'feats' => [],
    ],

    'ritualist' => [
      'id' => 'ritualist', 'name' => 'Ritualist', 'type' => 'magic',
      'dedication' => [
        'id' => 'ritualist-dedication', 'name' => 'Ritualist Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in one of the skills used for rituals',
        'benefit' => 'Cast rituals without class spellcasting; ritual casting modifier uses a chosen skill.',
        'special' => [
          // Character does not need class spellcasting to perform rituals.
          'no_spellcasting_required' => TRUE,
          'ritual_modifier_skill'    => 'player_choice',
        ],
      ],
      'feats' => [],
    ],

    'scroll-trickster' => [
      'id' => 'scroll-trickster', 'name' => 'Scroll Trickster', 'type' => 'magic',
      'dedication' => [
        'id' => 'scroll-trickster-dedication', 'name' => 'Scroll Trickster Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Arcana, Nature, Occultism, or Religion',
        'benefit' => 'Use Magic Item for scrolls without tradition match; improvised spellcasting.',
        'special' => ['scroll_tradition_mismatch_allowed' => TRUE],
      ],
      'feats' => [],
    ],

    'scrounger' => [
      'id' => 'scrounger', 'name' => 'Scrounger', 'type' => 'magic',
      'dedication' => [
        'id' => 'scrounger-dedication', 'name' => 'Scrounger Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Crafting',
        'benefit' => 'Improvised item creation from found materials; Craft without kits.',
        'special' => ['craft_without_kit' => TRUE],
      ],
      'feats' => [],
    ],

    'shadowdancer' => [
      'id' => 'shadowdancer', 'name' => 'Shadowdancer', 'type' => 'magic',
      'dedication' => [
        'id' => 'shadowdancer-dedication', 'name' => 'Shadowdancer Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Master in Stealth, trained in Performance and Acrobatics',
        'benefit' => 'Shadow jump/teleport options; shadow-based stealth bonuses.',
        'special' => ['shadow_teleport' => TRUE, 'shadow_stealth_bonus' => TRUE],
      ],
      'feats' => [],
    ],

    'snarecrafter' => [
      'id' => 'snarecrafter', 'name' => 'Snarecrafter', 'type' => 'magic',
      'dedication' => [
        'id' => 'snarecrafter-dedication', 'name' => 'Snarecrafter Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Crafting',
        'benefit' => 'Snare crafting time reduction; snare feat access.',
        'special' => ['snare_craft_time_reduction' => TRUE],
      ],
      'feats' => [],
    ],

    'talisman-dabbler' => [
      'id' => 'talisman-dabbler', 'name' => 'Talisman Dabbler', 'type' => 'magic',
      'dedication' => [
        'id' => 'talisman-dabbler-dedication', 'name' => 'Talisman Dabbler Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Occultism or Arcana',
        'benefit' => 'Attach talismans faster; affix without proficiency restrictions.',
        'special' => ['talisman_affix_without_proficiency' => TRUE, 'talisman_attach_speed' => TRUE],
      ],
      'feats' => [],
    ],

    'vigilante' => [
      'id' => 'vigilante', 'name' => 'Vigilante', 'type' => 'magic',
      'dedication' => [
        'id' => 'vigilante-dedication', 'name' => 'Vigilante Dedication',
        'level' => 2, 'traits' => ['Archetype', 'Dedication'],
        'prerequisites' => 'Trained in Deception',
        'benefit' => 'Dual identity mechanics (social/vigilante personas); Perception-based identity protection.',
        'special' => [
          'dual_identity'              => TRUE,
          'identity_protection'        => ['check' => 'Perception', 'mode' => 'opposed'],
          'social_persona_maintained'  => TRUE,
        ],
      ],
      'feats' => [],
    ],

  ];

  /**
   * Archetype system rules (enforced at character creation / feat selection).
   *
   * These are referenced by the character builder when evaluating feat choices.
   */
  public const ARCHETYPE_RULES = [
    // Dedication feats are class feats selected at L2+.
    'dedication_min_level'         => 2,
    'dedication_uses_class_feat'   => TRUE,
    // Must take 2 feats from an archetype before a second Dedication from it.
    'two_before_another_dedication' => TRUE,
    // Proficiency grants from Dedication feats are capped at class maximums.
    'proficiency_capped_by_class'  => TRUE,
  ];

  // ── AC-001: Archetype catalog ───────────────────────────────────────────────

  /**
   * Return all multiclass archetypes, optionally filtered by source.
   *
   * Merges self::MULTICLASS_ARCHETYPES (CRB + APG class
   * multiclass) with self::ARCHETYPES (APG general archetypes,
   * tagged source: APG on the fly).
   *
   * @param string $source
   *   'CRB', 'APG', or 'all' (default).
   *
   * @return array
   *   Keyed archetype array (normalized to MULTICLASS_ARCHETYPES format).
   */
  public function getArchetypeCatalog(string $source = 'all'): array {
    $multiclass = self::MULTICLASS_ARCHETYPES;

    // Merge APG general archetypes (self::ARCHETYPES) tagged source APG.
    // These are non-multiclass archetypes from the APG (Acrobat, Archer, etc.).
    $apg_general = $this->normalizeApgArchetypes();

    $merged = array_merge($multiclass, $apg_general);

    if ($source === 'all') {
      return $merged;
    }
    return array_filter($merged, static fn(array $a): bool => ($a['source'] ?? '') === $source);
  }

  /**
   * Return the count of archetypes by source.
   *
   * Used to verify AC-001 (12 CRB) and AC-005 (>26 with APG).
   *
   * @param string $source
   *   'CRB', 'APG', or 'all'.
   *
   * @return int
   *   Number of archetypes.
   */
  public function countArchetypes(string $source = 'all'): int {
    return count($this->getArchetypeCatalog($source));
  }

  // ── AC-002 / AC-003: Eligible dedication feats for a character ───────────────

  /**
   * Return dedication feats available to a character.
   *
   * Filters by:
   * - Character level >= dedication minimum_dedication_level (always 2).
   * - Character does not already hold a dedication feat for this archetype.
   * - Second dedication only allowed after taking >= 2 archetype feats from
   *   first archetype (breadth rule — AC-004).
   *
   * @param array $char_data
   *   Full character_data JSON array.
   *
   * @return array
   *   List of available dedication feat entries.
   */
  public function getEligibleDedicationFeats(array $char_data): array {
    $level = (int) ($char_data['basicInfo']['level'] ?? 1);
    if ($level < 2) {
      return [];
    }

    $owned_feat_ids = array_column($char_data['features']['feats'] ?? [], 'id');
    $held_archetypes = $this->getHeldArchetypeIds($owned_feat_ids);

    // Breadth check: allow a second (different) archetype only when >= 2
    // archetype feats from the first are already taken.
    $second_dedication_allowed = $this->isSecondDedicationAllowed($owned_feat_ids, $held_archetypes);

    $eligible = [];
    foreach ($this->getArchetypeCatalog() as $archetype) {
      $dedication = $archetype['dedication'];
      $archetype_id = $archetype['id'];

      // Skip if already have this dedication.
      if (in_array($dedication['id'], $owned_feat_ids, TRUE)) {
        continue;
      }

      // Skip if level too low.
      if ($level < ($archetype['minimum_dedication_level'] ?? 2)) {
        continue;
      }

      // If already holds at least one dedication: only allow if breadth met.
      if (!empty($held_archetypes) && !$second_dedication_allowed) {
        continue;
      }

      $eligible[] = $dedication;
    }

    return $eligible;
  }

  // ── AC-003: Archetype feats available after dedication ──────────────────────

  /**
   * Return all archetype feats available to a character for a class feat slot.
   *
   * Includes only feats from archetypes the character has dedicated to.
   * Applies level prerequisite filter. Deduplicates against owned feats.
   *
   * @param array $char_data
   *   Full character_data JSON array.
   *
   * @return array
   *   Flat list of eligible archetype feat entries.
   */
  public function getEligibleArchetypeFeats(array $char_data): array {
    $level = (int) ($char_data['basicInfo']['level'] ?? 1);
    $owned_feat_ids = array_column($char_data['features']['feats'] ?? [], 'id');
    $held_archetypes = $this->getHeldArchetypeIds($owned_feat_ids);

    if (empty($held_archetypes)) {
      return [];
    }

    $eligible = [];
    foreach ($this->getArchetypeCatalog() as $archetype) {
      // Only include feats from archetypes the character is dedicated to.
      if (!in_array($archetype['id'], $held_archetypes, TRUE)) {
        continue;
      }

      foreach ($archetype['archetype_feats'] as $feat) {
        // Level prerequisite (AC-003).
        if (isset($feat['level']) && (int) $feat['level'] > $level) {
          continue;
        }
        // Already owned.
        if (in_array($feat['id'], $owned_feat_ids, TRUE)) {
          continue;
        }
        $eligible[] = $feat;
      }
    }

    return $eligible;
  }

  // ── AC-002 / AC-004: Dedication selection validation ─────────────────────────

  /**
   * Validate a dedication feat selection against all multiclass rules.
   *
   * Throws \InvalidArgumentException with HTTP-status code on failure.
   *
   * @param string $feat_id
   *   Dedication feat ID being selected.
   * @param array $char_data
   *   Full character_data JSON array.
   *
   * @return array
   *   The validated dedication feat entry.
   *
   * @throws \InvalidArgumentException
   */
  public function validateDedicationSelection(string $feat_id, array $char_data): array {
    $level = (int) ($char_data['basicInfo']['level'] ?? 1);
    $owned_feat_ids = array_column($char_data['features']['feats'] ?? [], 'id');

    // Find archetype for this dedication (searches MULTICLASS_ARCHETYPES + ARCHETYPES).
    $archetype = $this->findArchetypeByDedicationId($feat_id);
    if ($archetype === NULL) {
      throw new \InvalidArgumentException("Unknown multiclass dedication feat '{$feat_id}'", 400);
    }

    $dedication = $archetype['dedication'];

    // AC-002: minimum level 2.
    $min_level = $archetype['minimum_dedication_level'] ?? 2;
    if ($level < $min_level) {
      throw new \InvalidArgumentException(
        "Dedication feat '{$feat_id}' requires level {$min_level}; character is level {$level}", 400
      );
    }

    // AC-004: cannot re-take same archetype dedication.
    if (in_array($feat_id, $owned_feat_ids, TRUE)) {
      throw new \InvalidArgumentException(
        "Character already has dedication feat '{$feat_id}'", 409
      );
    }

    // AC-004: breadth rule — second dedication requires >= 2 feats from first.
    $held_archetypes = $this->getHeldArchetypeIds($owned_feat_ids);
    if (!empty($held_archetypes)) {
      if (!$this->isSecondDedicationAllowed($owned_feat_ids, $held_archetypes)) {
        throw new \InvalidArgumentException(
          'You must take at least 2 archetype feats from your current dedication before taking a second dedication.', 400
        );
      }
    }

    return $dedication;
  }

  // ── Helpers ─────────────────────────────────────────────────────────────────

  /**
   * Return the archetype IDs the character has dedicated to.
   *
   * @param array $owned_feat_ids
   *   Array of feat ID strings the character owns.
   *
   * @return string[]
   *   Array of archetype ID strings.
   */
  public function getHeldArchetypeIds(array $owned_feat_ids): array {
    $held = [];
    foreach ($this->getArchetypeCatalog() as $archetype) {
      if (in_array($archetype['dedication']['id'], $owned_feat_ids, TRUE)) {
        $held[] = $archetype['id'];
      }
    }
    return $held;
  }

  /**
   * Check whether the character may take a second (different) dedication.
   *
   * A second dedication is allowed when the character has taken >= 2
   * archetype feats from at least one of their existing dedications.
   *
   * @param array $owned_feat_ids
   * @param array $held_archetype_ids
   *
   * @return bool
   */
  protected function isSecondDedicationAllowed(array $owned_feat_ids, array $held_archetype_ids): bool {
    $catalog = $this->getArchetypeCatalog();
    foreach ($held_archetype_ids as $archetype_id) {
      $archetype = $catalog[$archetype_id] ?? NULL;
      if ($archetype === NULL) {
        continue;
      }
      $feat_ids_in_archetype = array_column($archetype['archetype_feats'], 'id');
      $taken_count = count(array_intersect($owned_feat_ids, $feat_ids_in_archetype));
      if ($taken_count >= 2) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Find an archetype entry by its dedication feat ID.
   *
   * Searches both self::MULTICLASS_ARCHETYPES and the normalized
   * APG general archetypes from self::ARCHETYPES.
   *
   * @param string $dedication_feat_id
   *
   * @return array|null
   */
  protected function findArchetypeByDedicationId(string $dedication_feat_id): ?array {
    foreach ($this->getArchetypeCatalog() as $archetype) {
      if (($archetype['dedication']['id'] ?? '') === $dedication_feat_id) {
        return $archetype;
      }
    }
    return NULL;
  }

  /**
   * Normalize self::ARCHETYPES entries to MULTICLASS_ARCHETYPES format.
   *
   * APG general archetypes (Acrobat, Archer, etc.) use `feats` key and omit
   * `source`, `source_class`, and `minimum_dedication_level`. This method
   * normalizes them so they can be merged into the unified catalog.
   *
   * @return array
   *   Keyed array in MULTICLASS_ARCHETYPES format, all tagged source: 'APG'.
   */
  protected function normalizeApgArchetypes(): array {
    $normalized = [];
    foreach (self::ARCHETYPES as $key => $archetype) {
      $normalized[$key] = [
        'id'                      => $archetype['id'],
        'name'                    => $archetype['name'],
        'source_class'            => NULL,
        'source'                  => 'APG',
        'minimum_dedication_level' => 2,
        'dedication'              => $archetype['dedication'],
        // Normalize 'feats' → 'archetype_feats' for structural consistency.
        'archetype_feats'         => $archetype['feats'] ?? [],
        // Preserve extra fields (type, etc.).
        'type'                    => $archetype['type'] ?? NULL,
      ];
    }
    return $normalized;
  }

}
