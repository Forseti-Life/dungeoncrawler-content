<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;
use GuzzleHttp\ClientInterface;

/**
 * Core spell rules service with registry-backed spell definition reads.
 *
 * Owns:
 * - Spell data model constants (traditions, schools, components, save types)
 * - Cantrip auto-heightening: effective_rank = ceil(character_level / 2)
 * - Heightened effect computation (specific-rank and cumulative-step entries)
 * - Spontaneous caster signature-spell heightening gate
 * - Innate spell daily consumption tracking
 * - Focus rank/pool projection delegated to FocusSpellRuntimeService
 *
 * Ordinary spell definitions are sourced from dungeoncrawler_content_registry.
 * Bundled/intermediary JSON files exist to seed that table, but runtime reads
 * should not treat local files or service-local arrays as the source of truth.
 */
class SpellCatalogService {

  public static function getSelectedCantripIds(array $character_data): array {
    $spells = is_array($character_data['spells'] ?? NULL) ? $character_data['spells'] : [];
    $cantrips = is_array($spells['cantrips'] ?? NULL) ? $spells['cantrips'] : [];
    return array_values(array_filter($cantrips, static fn($value): bool => is_string($value) && trim($value) !== ''));
  }

  public static function getSelectedFirstLevelSpellIds(array $character_data): array {
    $spells = is_array($character_data['spells'] ?? NULL) ? $character_data['spells'] : [];
    $first_level = is_array($spells['first_level'] ?? NULL) ? $spells['first_level'] : [];
    return array_values(array_filter($first_level, static fn($value): bool => is_string($value) && trim($value) !== ''));
  }


  public static function resolveClassTradition(string $class, array $character_data = []): ?string {
    $class = strtolower($class);
    if (!array_key_exists($class, CharacterRulesCatalog::CLASS_TRADITIONS)) {
      return NULL;
    }

    $tradition = CharacterRulesCatalog::CLASS_TRADITIONS[$class];
    if ($tradition !== NULL) {
      return $tradition;
    }

    // Sorcerer: resolve via bloodline.
    if ($class === 'sorcerer') {
      $bloodline = $character_data['subclass'] ?? $character_data['bloodline'] ?? '';
      $bl_data = CharacterRulesCatalog::SORCERER_BLOODLINES[$bloodline] ?? NULL;
      return $bl_data['tradition'] ?? NULL;
    }

    // Witch: resolve via patron.
    if ($class === 'witch') {
      $patron = $character_data['subclass'] ?? $character_data['patron'] ?? '';
      $patron_data = CharacterRulesCatalog::WITCH_PATRONS[$patron] ?? NULL;
      return $patron_data['tradition'] ?? NULL;
    }

    // Summoner: resolve via eidolon type.
    if ($class === 'summoner') {
      $eidolon_type = $character_data['eidolon_type']
        ?? $character_data['subclass']
        ?? $character_data['eidolon']['type']
        ?? '';
      return SummonerRuntimeService::EIDOLONS['types'][$eidolon_type]['tradition'] ?? NULL;
    }

    return NULL;
  }

  public static function getSpellcastingMulticlassDedicationOptions(): array {
    $options = [];
    foreach (MulticlassArchetypeService::MULTICLASS_ARCHETYPES as $archetype) {
      $source_class = strtolower(trim((string) ($archetype['source_class'] ?? '')));
      $tradition = CharacterRulesCatalog::CLASS_TRADITIONS[$source_class] ?? NULL;
      if ($source_class === 'rogue' || !is_string($tradition) || $tradition === '') {
        continue;
      }

      $dedication = $archetype['dedication'] ?? [];
      $dedication_id = strtolower(trim((string) ($dedication['id'] ?? $archetype['id'] ?? '')));
      $dedication_name = trim((string) ($dedication['name'] ?? $archetype['name'] ?? ''));
      if ($dedication_id === '' || $dedication_name === '') {
        continue;
      }

      $options[$dedication_id] = [
        'id' => $dedication_id,
        'name' => $dedication_name,
        'source_class' => $source_class,
        'tradition' => $tradition,
      ];
    }

    uasort($options, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
    return $options;
  }

  public static function getClassSpellcastingAbility(string $class_id): string {
    return match ($class_id) {
      'wizard', 'witch', 'magus', 'inventor', 'alchemist', 'investigator' => 'intelligence',
      'cleric', 'druid' => 'wisdom',
      default => 'charisma',
    };
  }

  public static function buildSpellSelectionPayload(string $class_id, string $tradition, array $cantrip_ids, array $first_level_ids, string $subclass = ''): array {
    $slots = SpellcastingTables::slots($class_id, 1, $subclass);
    $spells = [
      'tradition' => $tradition,
      'casting_ability' => self::getClassSpellcastingAbility($class_id),
      'cantrips' => array_values($cantrip_ids),
      'first_level' => array_values($first_level_ids),
      'slots' => [
        'cantrips' => $slots['cantrips'],
        'first' => $slots[1],
      ],
    ];

    if (SpellcastingTables::forClass($class_id)['known_from'] === 'spellbook') {
      $spells['spellbook_size'] = SpellcastingTables::levelOneSelection($class_id, $subclass)['first'];
    }

    return [
      'cantrips' => array_values($cantrip_ids),
      'spells_first' => array_values($first_level_ids),
      'spells' => $spells,
    ];
  }

  public static function normalizeSpellcastingResources(array $spells, array $resources, string $class_name = ''): array {
    $spells = is_array($spells) ? $spells : [];
    $resources = is_array($resources) ? $resources : [];

    $slot_display = is_array($spells['slots'] ?? NULL) ? $spells['slots'] : [];
    $existing_slots = is_array($resources['spellSlots'] ?? NULL) ? $resources['spellSlots'] : [];
    $existing_used = is_array($spells['slots_used'] ?? NULL) ? $spells['slots_used'] : [];
    $normalized_slots = [];
    $normalized_used = [];

    foreach ($existing_used as $slot_key => $used_count) {
      $canonical_key = self::canonicalizeSpellSlotKey((string) $slot_key);
      if ($canonical_key === NULL || $canonical_key === 'cantrips') {
        continue;
      }
      $normalized_used[$canonical_key] = max(0, (int) $used_count);
    }

    foreach ($existing_slots as $slot_key => $slot_state) {
      $canonical_key = self::canonicalizeSpellSlotKey((string) $slot_key);
      if ($canonical_key === NULL || $canonical_key === 'cantrips') {
        continue;
      }
      $current = (int) ($slot_state['current'] ?? $slot_state['max'] ?? 0);
      $max = (int) ($slot_state['max'] ?? $slot_state['current'] ?? 0);
      $normalized_slots[$canonical_key] = [
        'current' => max(0, min($current, $max > 0 ? $max : $current)),
        'max' => max(0, $max),
      ];
    }

    foreach ($slot_display as $rank => $count) {
      $canonical_key = self::canonicalizeSpellSlotKey((string) $rank);
      if ($canonical_key === NULL || $canonical_key === 'cantrips') {
        continue;
      }
      $max = max(0, (int) $count);
      if ($max <= 0) {
        continue;
      }
      $existing = $normalized_slots[$canonical_key] ?? [];
      $current = (int) ($existing['current'] ?? $existing['max'] ?? max(0, $max - (int) ($normalized_used[$canonical_key] ?? 0)));
      $normalized_slots[$canonical_key] = [
        'current' => max(0, min($current, $max)),
        'max' => $max,
      ];
    }

    if (!empty($normalized_slots)) {
      ksort($normalized_slots, SORT_NATURAL);
      $resources['spellSlots'] = $normalized_slots;
      $spells['slots_used'] = [];
      foreach ($normalized_slots as $canonical_key => $slot_state) {
        $legacy_key = self::legacySpellSlotMirrorKey($canonical_key);
        if ($legacy_key === NULL) {
          continue;
        }
        $max = (int) ($slot_state['max'] ?? 0);
        $current = (int) ($slot_state['current'] ?? $max);
        $spells['slots_used'][$legacy_key] = max(0, min($max, $max - $current));
      }
    }

    $class_key = strtolower(trim($class_name));
    $focus_pool_start = (int) ($spells['focus_pool_start']
      ?? SpellcastingTables::CLASSES[$class_key]['focus_pool_start']
      ?? CharacterRulesCatalog::CLASSES[$class_key]['devotion_spells']['focus_pool_start']
      ?? CharacterRulesCatalog::CLASSES[$class_key]['ki_spells']['focus_pool_start']
      ?? 0);
    $existing_focus = is_array($resources['focusPoints'] ?? NULL) ? $resources['focusPoints'] : [];
    $focus_max = (int) ($existing_focus['max'] ?? $focus_pool_start);
    if ($focus_max > 0) {
      $focus_state = (new FocusSpellRuntimeService())->ensurePool(
        [
          'spells' => $spells,
          'resources' => $resources,
        ],
        $focus_max,
        strtolower(trim($class_name)) . ':normalization',
        FALSE
      );
      $resources = $focus_state['resources'];
    }

    return [
      'spells' => $spells,
      'resources' => $resources,
    ];
  }

  private static function canonicalizeSpellSlotKey(string $slot_key): ?string {
    $normalized = strtolower(trim($slot_key));
    return match ($normalized) {
      'cantrips', 'cantrip' => 'cantrips',
      '1', '1st', 'first' => '1',
      '2', '2nd', 'second' => '2',
      '3', '3rd', 'third' => '3',
      '4', '4th', 'fourth' => '4',
      '5', '5th', 'fifth' => '5',
      '6', '6th', 'sixth' => '6',
      '7', '7th', 'seventh' => '7',
      '8', '8th', 'eighth' => '8',
      '9', '9th', 'ninth' => '9',
      '10', '10th', 'tenth' => '10',
      default => NULL,
    };
  }

  private static function legacySpellSlotMirrorKey(string $canonical_key): ?string {
    return match ($canonical_key) {
      '1' => 'first',
      '2' => 'second',
      '3' => 'third',
      '4' => 'fourth',
      '5' => 'fifth',
      '6' => 'sixth',
      '7' => 'seventh',
      '8' => 'eighth',
      '9' => 'ninth',
      '10' => 'tenth',
      default => NULL,
    };
  }

  /**
   * PF2e Spells database (Cantrips and 1st level spells).
   * Organized by tradition (Arcane, Divine, Occult, Primal).
   */
  public const SPELLS = [
    'arcane' => [
      // Cantrips (Level 0)
      'cantrips' => [
        ['id' => 'acid-splash', 'name' => 'Acid Splash', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions', 'range' => '30 feet', 'traits' => ['Acid', 'Attack', 'Cantrip', 'Evocation'],
          'description' => 'You splash a glob of acid that deals 1d6 acid damage plus 1 splash damage. On a critical hit, the target takes 2 splash damage instead of 1.'],
        ['id' => 'chill-touch', 'name' => 'Chill Touch', 'level' => 0, 'school' => 'Necromancy', 'cast' => '2 actions', 'range' => 'touch', 'traits' => ['Cantrip', 'Necromancy', 'Negative'],
          'description' => 'Your touch does 1d4 negative damage and 1 persistent negative damage. The target\'s healing from positive energy is reduced by half until the persistent damage ends.'],
        ['id' => 'daze', 'name' => 'Daze', 'level' => 0, 'school' => 'Enchantment', 'cast' => '2 actions', 'range' => '60 feet', 'traits' => ['Cantrip', 'Enchantment', 'Mental', 'Nonlethal'],
          'description' => 'You cloud the target\'s mind. The target must attempt a Will save. Success: 1d6 mental damage. Critical Failure: 4d6 mental damage and stunned 1.'],
        ['id' => 'detect-magic', 'name' => 'Detect Magic', 'level' => 0, 'school' => 'Divination', 'cast' => '2 actions', 'duration' => 'sustained', 'traits' => ['Cantrip', 'Detection', 'Divination'],
          'description' => 'You send out a pulse that registers the presence of magic. Detects magic auras within 30 feet and reveals their school and strength.'],
        ['id' => 'electric-arc', 'name' => 'Electric Arc', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions', 'range' => '30 feet', 'traits' => ['Cantrip', 'Electricity', 'Evocation'],
          'description' => 'An arc of lightning leaps from you to up to two targets. Each target takes 1d4 electricity damage (basic Reflex save).'],
        ['id' => 'ghost-sound', 'name' => 'Ghost Sound', 'level' => 0, 'school' => 'Illusion', 'cast' => '2 actions', 'range' => '30 feet', 'traits' => ['Auditory', 'Cantrip', 'Illusion'],
          'description' => 'You create an auditory illusion of simple sounds. The sound can be as loud as four normal humans talking.'],
        ['id' => 'light', 'name' => 'Light', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions', 'range' => 'touch', 'duration' => 'until your next daily preparations', 'traits' => ['Cantrip', 'Evocation', 'Light'],
          'description' => 'The object glows, shedding bright light in a 20-foot radius (and dim light for the next 20 feet).'],
        ['id' => 'mage-hand', 'name' => 'Mage Hand', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions', 'range' => '30 feet', 'duration' => 'sustained', 'traits' => ['Cantrip', 'Evocation'],
          'description' => 'You create a floating, disembodied hand. It can manipulate objects (lift up to 1 Bulk, but can\'t attack).'],
        ['id' => 'prestidigitation', 'name' => 'Prestidigitation', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions', 'range' => '10 feet', 'duration' => 'sustained', 'traits' => ['Cantrip', 'Evocation'],
          'description' => 'Simple magical effects: create harmless sensory effects, lift up to 1 Bulk, color/clean/soil objects, chill/warm/flavor food.'],
        ['id' => 'produce-flame', 'name' => 'Produce Flame', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions', 'range' => '30 feet', 'traits' => ['Attack', 'Cantrip', 'Evocation', 'Fire'],
          'description' => 'A small ball of flame appears in your hand. You can throw it as a ranged attack that deals 1d4 fire damage plus 1 splash fire damage.'],
        ['id' => 'ray-of-frost', 'name' => 'Ray of Frost', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions', 'range' => '120 feet', 'traits' => ['Attack', 'Cantrip', 'Cold', 'Evocation'],
          'description' => 'You blast an icy ray. The ray deals 1d4 cold damage. On a critical hit, the target is slowed 1 until the end of your next turn.'],
        ['id' => 'read-aura', 'name' => 'Read Aura', 'level' => 0, 'school' => 'Divination', 'cast' => '1 minute', 'traits' => ['Cantrip', 'Detection', 'Divination'],
          'description' => 'You study the aura of one object or creature to learn its magical, religious, or alignment qualities.'],
        ['id' => 'shield', 'name' => 'Shield', 'level' => 0, 'school' => 'Abjuration', 'cast' => '1 action', 'duration' => 'until the start of your next turn', 'traits' => ['Abjuration', 'Cantrip', 'Force'],
          'description' => 'You raise a magical shield. Gain a +1 circumstance bonus to AC. You can Shield Block with your shield spell (Hardness 5, 20 HP).'],
        ['id' => 'tanglefoot', 'name' => 'Tanglefoot', 'level' => 0, 'school' => 'Conjuration', 'cast' => '2 actions', 'range' => '30 feet', 'traits' => ['Attack', 'Cantrip', 'Conjuration'],
          'description' => 'A mass of sticky webbing clings to the target. The target takes a -10-foot status penalty to Speed for 1 round (critical hit: immobilized for 1 round then -10 Speed for 1 round).'],
        ['id' => 'telekinetic-projectile', 'name' => 'Telekinetic Projectile', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions', 'range' => '30 feet', 'traits' => ['Attack', 'Cantrip', 'Evocation'],
          'description' => 'You hurl a loose object at the target. The object deals 1d6 bludgeoning, piercing, or slashing damage (your choice).'],
      ],
      // 1st Level Spells
      '1st' => [
        ['id' => 'burning-hands', 'name' => 'Burning Hands', 'level' => 1, 'school' => 'Evocation', 'cast' => '2 actions', 'area' => '15-foot cone', 'traits' => ['Evocation', 'Fire'],
          'description' => 'Gouts of flame rush from your hands. Creatures in the area take 2d6 fire damage (basic Reflex save).'],
        ['id' => 'charm', 'name' => 'Charm', 'level' => 1, 'school' => 'Enchantment', 'cast' => '2 actions', 'range' => '30 feet', 'duration' => '1 hour', 'traits' => ['Emotion', 'Enchantment', 'Incapacitation', 'Mental'],
          'description' => 'The target views you as a good friend. They don\'t necessarily agree with everything you say, but they respond positively to you. Critical Success: The target is unaffected and aware you tried to charm it. Success: Unaffected. Failure: Attitude improves by one step. Critical Failure: Improves by two steps.'],
        ['id' => 'color-spray', 'name' => 'Color Spray', 'level' => 1, 'school' => 'Illusion', 'cast' => '2 actions', 'area' => '15-foot cone', 'traits' => ['Illusion', 'Incapacitation', 'Visual'],
          'description' => 'Vivid colors overwhelm creatures in the area. Each creature must attempt a Will save. Critical Success: Unaffected. Success: Dazzled until the end of your next turn. Failure: Stunned 1, blinded and dazzled for 1 round. Critical Failure: Stunned for 1 round and blinded for 1 minute.'],
        ['id' => 'fear', 'name' => 'Fear', 'level' => 1, 'school' => 'Enchantment', 'cast' => '2 actions', 'range' => '30 feet', 'traits' => ['Emotion', 'Enchantment', 'Fear', 'Mental'],
          'description' => 'You plant fear in the target. It must attempt a Will save. Critical Success: Unaffected. Success: Frightened 1. Failure: Frightened 2. Critical Failure: Frightened 3 and fleeing for 1 round.'],
        ['id' => 'grease', 'name' => 'Grease', 'level' => 1, 'school' => 'Conjuration', 'cast' => '2 actions', 'range' => '30 feet', 'duration' => '1 minute', 'traits' => ['Conjuration'],
          'description' => 'You conjure grease in a 10-foot square. Creatures entering or standing in the grease must succeed at Acrobatics check (DC = spell DC) or fall prone. A creature can avoid this by Balancing through it.'],
        ['id' => 'mage-armor', 'name' => 'Mage Armor', 'level' => 1, 'school' => 'Abjuration', 'cast' => '2 actions', 'duration' => 'until your next daily preparations', 'traits' => ['Abjuration', 'Force'],
          'description' => 'You ward yourself with shimmering magical energy, gaining a +1 item bonus to AC and a +1 item bonus to saves against magic missiles. While wearing mage armor, you use your unarmored proficiency.'],
        ['id' => 'magic-missile', 'name' => 'Magic Missile', 'level' => 1, 'school' => 'Evocation', 'cast' => '1 to 3 actions', 'range' => '120 feet', 'traits' => ['Evocation', 'Force'],
          'description' => 'You send a dart of force streaking toward a creature. The dart automatically hits and deals 1d4+1 force damage. If you Cast this Spell using 2 actions, create two darts. If you Cast this Spell using 3 actions, create three darts.'],
        ['id' => 'ray-of-enfeeblement', 'name' => 'Ray of Enfeeblement', 'level' => 1, 'school' => 'Necromancy', 'cast' => '2 actions', 'range' => '30 feet', 'duration' => '1 minute', 'traits' => ['Attack', 'Necromancy'],
          'description' => 'A ray that saps the target\'s strength. The target takes a -2 status penalty to Strength-based attack rolls, damage rolls, Athletics checks, and Strength-based skill checks.'],
        ['id' => 'shocking-grasp', 'name' => 'Shocking Grasp', 'level' => 1, 'school' => 'Evocation', 'cast' => '2 actions', 'range' => 'touch', 'traits' => ['Attack', 'Electricity', 'Evocation'],
          'description' => 'You shroud your hands in a crackling field of lightning. Make a melee spell attack. On a hit, the target takes 2d12 electricity damage. If the target is wearing metal armor or is made of metal, you gain a +1 circumstance bonus to your attack roll with shocking grasp.'],
        ['id' => 'sleep', 'name' => 'Sleep', 'level' => 1, 'school' => 'Enchantment', 'cast' => '2 actions', 'range' => '30 feet', 'duration' => '1 minute', 'traits' => ['Enchantment', 'Incapacitation', 'Mental', 'Sleep'],
          'description' => 'Each creature in a 5-foot burst must attempt a Will save. Critical Success: Unaffected. Success: -1 status penalty to Perception checks for identifying creatures until the end of your next turn. Failure: Falls unconscious. Critical Failure: Falls unconscious for 1 minute.'],
        ['id' => 'true-strike', 'name' => 'True Strike', 'level' => 1, 'school' => 'Divination', 'cast' => '1 action', 'duration' => 'until the end of your turn', 'traits' => ['Divination', 'Fortune'],
          'description' => 'A glimpse into the future ensures your next blow strikes true. The next attack roll you make before the end of your turn gains a +10 circumstance bonus.'],
      ],
    ],
  ];

  /**
   * PF2e Ritual catalog — CRB and APG entries.
   *
   * Structure per entry:
   *   id, name, level, book_id, rarity, traits,
   *   casting_time, cost,
   *   primary_check: ['skill', 'min_proficiency'],
   *   secondary_casters: int (0 = primary-only ritual),
   *   secondary_checks: array of ['skill', 'min_proficiency'],
   *   targets, description
   *
   * Lookup key is (id + book_id) — book_id differentiates same-named rituals
   * across sourcebooks (edge-case guard, AC Edge-2).
   *
   * Rarity values: 'common', 'uncommon', 'rare'
   * Uncommon/Rare rituals require GM-approval gate before a character may initiate.
   */
  public const RITUALS = [

    // -------------------------------------------------------------------------
    // Core Rulebook (CRB) rituals — baseline data for integration parity checks
    // -------------------------------------------------------------------------
    [
      'id'                => 'sanctify-water',
      'name'              => 'Sanctify Water',
      'level'             => 1,
      'book_id'           => 'crb',
      'rarity'            => 'common',
      'traits'            => ['Consecration', 'Divine', 'Ritual', 'Water'],
      'casting_time'      => '1 hour',
      'cost'              => 'The water to be sanctified',
      'primary_check'     => ['skill' => 'Religion', 'min_proficiency' => 'trained'],
      'secondary_casters' => 0,
      'secondary_checks'  => [],
      'targets'           => '1 gallon of water per level',
      'description'       => 'You imbue water with the power of your deity, transforming it into holy (or unholy) water. The sanctified water can be thrown or used to douse undead or fiends.',
    ],
    [
      'id'                => 'create-undead',
      'name'              => 'Create Undead',
      'level'             => 2,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Divine', 'Evil', 'Necromancy', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => 'Black onyx gems worth 50 gp × the creature\'s level',
      'primary_check'     => ['skill' => 'Arcana', 'min_proficiency' => 'expert'],
      'secondary_casters' => 1,
      'secondary_checks'  => [
        ['skill' => 'Religion', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 corpse',
      'description'       => 'You infuse a corpse with negative energy to create an undead creature of a level up to double the ritual\'s level. The undead is under your control for 24 hours, after which you must cast the ritual again.',
    ],
    [
      'id'                => 'divination',
      'name'              => 'Divination',
      'level'             => 2,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Divination', 'Ritual'],
      'casting_time'      => '1 hour',
      'cost'              => '100 gp of rare incense and offerings',
      'primary_check'     => ['skill' => 'Religion', 'min_proficiency' => 'trained'],
      'secondary_casters' => 0,
      'secondary_checks'  => [],
      'targets'           => 'You',
      'description'       => 'You contact a divine entity for advice. Ask a question; receive a cryptic but accurate answer. On a critical success the answer is clear; on a failure the answer is misleading.',
    ],
    [
      'id'                => 'heartbond',
      'name'              => 'Heartbond',
      'level'             => 2,
      'book_id'           => 'crb',
      'rarity'            => 'common',
      'traits'            => ['Ritual'],
      'casting_time'      => '1 day',
      'cost'              => 'Rings or tokens worth 20 gp total',
      'primary_check'     => ['skill' => 'Society', 'min_proficiency' => 'trained'],
      'secondary_casters' => 1,
      'secondary_checks'  => [
        ['skill' => 'Society', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '2 willing creatures',
      'description'       => 'You bind two creatures in a magical bond. Each bonded creature always knows the other\'s direction and rough distance. On a critical success, they can also share simple emotions.',
    ],
    [
      'id'                => 'geas',
      'name'              => 'Geas',
      'level'             => 3,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Enchantment', 'Mental', 'Ritual'],
      'casting_time'      => '1 hour',
      'cost'              => '300 gp',
      'primary_check'     => ['skill' => 'Arcana', 'min_proficiency' => 'expert'],
      'secondary_casters' => 1,
      'secondary_checks'  => [
        ['skill' => 'Occultism', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 creature',
      'description'       => 'You impose a magical directive on a creature. If the geas is reasonable, the target must obey; if impossible it is suspended. Violating it deals 4d6 mental damage per day.',
    ],
    [
      'id'                => 'atone',
      'name'              => 'Atone',
      'level'             => 4,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Divine', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => '400 gp in offerings',
      'primary_check'     => ['skill' => 'Religion', 'min_proficiency' => 'expert'],
      'secondary_casters' => 1,
      'secondary_checks'  => [
        ['skill' => 'Religion', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 creature of your deity\'s faith',
      'description'       => 'You beseech your deity to forgive a follower\'s transgression. On a success the target regains their divine connection; on a failure the deity ignores the plea for one year.',
    ],
    [
      'id'                => 'community-gathering',
      'name'              => 'Community Gathering',
      'level'             => 4,
      'book_id'           => 'crb',
      'rarity'            => 'common',
      'traits'            => ['Ritual'],
      'casting_time'      => '1 day',
      'cost'              => '100 gp in food and drink',
      'primary_check'     => ['skill' => 'Society', 'min_proficiency' => 'expert'],
      'secondary_casters' => 3,
      'secondary_checks'  => [
        ['skill' => 'Diplomacy', 'min_proficiency' => 'trained'],
        ['skill' => 'Performance', 'min_proficiency' => 'trained'],
        ['skill' => 'Society',    'min_proficiency' => 'trained'],
      ],
      'targets'           => 'One community',
      'description'       => 'You organize a community event to strengthen social ties. On a success, attitude toward your party improves; on a critical success you can also gather important rumours.',
    ],
    [
      'id'                => 'planar-binding',
      'name'              => 'Planar Binding',
      'level'             => 5,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Conjuration', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => '500 gp in rare materials',
      'primary_check'     => ['skill' => 'Arcana', 'min_proficiency' => 'master'],
      'secondary_casters' => 2,
      'secondary_checks'  => [
        ['skill' => 'Arcana',   'min_proficiency' => 'expert'],
        ['skill' => 'Religion', 'min_proficiency' => 'expert'],
      ],
      'targets'           => '1 extraplanar creature',
      'description'       => 'You summon an extraplanar creature and force a bargain. On a success it agrees to perform one service of up to 1 week; on a critical success the service is indefinite.',
    ],
    [
      'id'                => 'call-spirit',
      'name'              => 'Call Spirit',
      'level'             => 5,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Divination', 'Ritual'],
      'casting_time'      => '1 hour',
      'cost'              => '500 gp in offerings',
      'primary_check'     => ['skill' => 'Occultism', 'min_proficiency' => 'master'],
      'secondary_casters' => 1,
      'secondary_checks'  => [
        ['skill' => 'Occultism', 'min_proficiency' => 'expert'],
      ],
      'targets'           => 'The spirit of 1 dead creature',
      'description'       => 'You call a deceased creature\'s spirit to answer up to 3 questions. The spirit must answer truthfully; hostile spirits may give misleading but technically true answers.',
    ],
    [
      'id'                => 'commune',
      'name'              => 'Commune',
      'level'             => 6,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Divination', 'Ritual'],
      'casting_time'      => '1 hour',
      'cost'              => '600 gp in incense and offerings',
      'primary_check'     => ['skill' => 'Religion', 'min_proficiency' => 'master'],
      'secondary_casters' => 0,
      'secondary_checks'  => [],
      'targets'           => 'You',
      'description'       => 'You ask your deity up to 6 yes/no questions. Deities answer truthfully but may decline to answer questions outside their portfolio.',
    ],
    [
      'id'                => 'raise-dead',
      'name'              => 'Raise Dead',
      'level'             => 7,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Healing', 'Necromancy', 'Positive', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => 'Diamonds worth 400 gp per level of the target',
      'primary_check'     => ['skill' => 'Religion', 'min_proficiency' => 'master'],
      'secondary_casters' => 2,
      'secondary_checks'  => [
        ['skill' => 'Religion', 'min_proficiency' => 'expert'],
        ['skill' => 'Medicine',  'min_proficiency' => 'expert'],
      ],
      'targets'           => '1 dead creature',
      'description'       => 'You attempt to call back a recently slain creature. The target must have died within 3 days; it returns with 1 HP and is clumsy 2, enfeebled 2, and stupefied 2 for 1 week.',
    ],
    [
      'id'                => 'teleportation-circle',
      'name'              => 'Teleportation Circle',
      'level'             => 7,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Conjuration', 'Ritual', 'Teleportation'],
      'casting_time'      => '1 day',
      'cost'              => '1,500 gp in rare chalk and ink',
      'primary_check'     => ['skill' => 'Arcana', 'min_proficiency' => 'master'],
      'secondary_casters' => 3,
      'secondary_checks'  => [
        ['skill' => 'Arcana',     'min_proficiency' => 'expert'],
        ['skill' => 'Arcana',     'min_proficiency' => 'expert'],
        ['skill' => 'Occultism',  'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 permanent circle up to 10 feet in diameter',
      'description'       => 'You inscribe a permanent teleportation circle linked to another circle you know the sigil sequence of. Any creature that steps into the circle is instantly transported.',
    ],
    [
      'id'                => 'resurrect',
      'name'              => 'Resurrect',
      'level'             => 10,
      'book_id'           => 'crb',
      'rarity'            => 'uncommon',
      'traits'            => ['Healing', 'Necromancy', 'Positive', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => 'Diamonds worth 1,000 gp per level of the target',
      'primary_check'     => ['skill' => 'Religion', 'min_proficiency' => 'legendary'],
      'secondary_casters' => 3,
      'secondary_checks'  => [
        ['skill' => 'Religion', 'min_proficiency' => 'master'],
        ['skill' => 'Religion', 'min_proficiency' => 'master'],
        ['skill' => 'Medicine',  'min_proficiency' => 'expert'],
      ],
      'targets'           => '1 dead creature',
      'description'       => 'You return a dead creature to life with no limit on the time since death. The target returns at full HP with all its gear. Creatures that died of old age cannot be resurrected.',
    ],

    // -------------------------------------------------------------------------
    // Advanced Player's Guide (APG) rituals
    // -------------------------------------------------------------------------
    [
      'id'                => 'bless-the-hearth',
      'name'              => 'Bless the Hearth',
      'level'             => 1,
      'book_id'           => 'apg',
      'rarity'            => 'common',
      'traits'            => ['Abjuration', 'Ritual'],
      'casting_time'      => '1 hour',
      'cost'              => 'Herbs and candles worth 10 gp',
      'primary_check'     => ['skill' => 'Nature', 'min_proficiency' => 'trained'],
      'secondary_casters' => 0,
      'secondary_checks'  => [],
      'targets'           => '1 dwelling (up to 10 rooms)',
      'description'       => 'You bless a home or dwelling place. Residents gain a +1 status bonus to saving throws against disease and poison while inside; the blessing lasts until the next full moon.',
    ],
    [
      'id'                => 'fantastic-facade',
      'name'              => 'Fantastic Facade',
      'level'             => 4,
      'book_id'           => 'apg',
      'rarity'            => 'uncommon',
      'traits'            => ['Illusion', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => '400 gp in pigments and illusory components',
      'primary_check'     => ['skill' => 'Occultism', 'min_proficiency' => 'expert'],
      'secondary_casters' => 2,
      'secondary_checks'  => [
        ['skill' => 'Arcana',      'min_proficiency' => 'trained'],
        ['skill' => 'Performance', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 building or structure up to 200 feet on a side',
      'description'       => 'You wrap a structure in a powerful illusion, changing its apparent size, shape, and appearance. The illusion persists for 1 year. Observers who interact with the facade can attempt a Perception check against your spell DC to disbelieve.',
    ],
    [
      'id'                => 'fey-influence',
      'name'              => 'Fey Influence',
      'level'             => 4,
      'book_id'           => 'apg',
      'rarity'            => 'uncommon',
      'traits'            => ['Enchantment', 'Ritual'],
      'casting_time'      => '1 hour',
      'cost'              => 'Fey tokens and silver worth 150 gp',
      'primary_check'     => ['skill' => 'Nature', 'min_proficiency' => 'expert'],
      'secondary_casters' => 1,
      'secondary_checks'  => [
        ['skill' => 'Diplomacy', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 creature',
      'description'       => 'You call upon fey spirits to bless a creature with minor fey traits. On a success the target gains low-light vision and a +1 circumstance bonus to Nature checks involving the First World; on a critical success they also gain a fey cantrip.',
    ],
    [
      'id'                => 'inveigle',
      'name'              => 'Inveigle',
      'level'             => 4,
      'book_id'           => 'apg',
      'rarity'            => 'uncommon',
      'traits'            => ['Enchantment', 'Incapacitation', 'Mental', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => '400 gp in rare powders and perfumes',
      'primary_check'     => ['skill' => 'Occultism', 'min_proficiency' => 'expert'],
      'secondary_casters' => 2,
      'secondary_checks'  => [
        ['skill' => 'Diplomacy',   'min_proficiency' => 'expert'],
        ['skill' => 'Deception',   'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 creature',
      'description'       => 'You subtly influence a creature\'s memory and desires over the casting period. On a success the target believes a fabricated memory or desire is real; on a critical success they actively defend the false belief.',
    ],
    [
      'id'                => 'angelic-messenger',
      'name'              => 'Angelic Messenger',
      'level'             => 5,
      'book_id'           => 'apg',
      'rarity'            => 'uncommon',
      'traits'            => ['Conjuration', 'Divine', 'Good', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => '500 gp in blessed silver and incense',
      'primary_check'     => ['skill' => 'Religion', 'min_proficiency' => 'master'],
      'secondary_casters' => 2,
      'secondary_checks'  => [
        ['skill' => 'Religion',  'min_proficiency' => 'expert'],
        ['skill' => 'Diplomacy', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 creature on any plane',
      'description'       => 'You call upon a celestial messenger to deliver a message of up to 25 words to a creature on any plane. The messenger travels instantly and returns with a reply of equal length. On a critical success the messenger also reports the target\'s general condition.',
    ],
    [
      'id'                => 'elemental-sentinel',
      'name'              => 'Elemental Sentinel',
      'level'             => 5,
      'book_id'           => 'apg',
      'rarity'            => 'common',
      'traits'            => ['Conjuration', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => '500 gp in elemental focals tied to chosen element',
      'primary_check'     => ['skill' => 'Nature', 'min_proficiency' => 'master'],
      'secondary_casters' => 2,
      'secondary_checks'  => [
        ['skill' => 'Nature',   'min_proficiency' => 'expert'],
        ['skill' => 'Crafting', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 area up to 100 feet in radius',
      'description'       => 'You bind an elemental spirit to guard a location. The sentinel (level 5 elemental of chosen type) patrols the area, attacking intruders and alerting you via a telepathic alarm. It remains for 1 month.',
    ],
    [
      'id'                => 'primal-call',
      'name'              => 'Primal Call',
      'level'             => 5,
      'book_id'           => 'apg',
      'rarity'            => 'uncommon',
      'traits'            => ['Conjuration', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => '500 gp in natural offerings appropriate to the creature',
      'primary_check'     => ['skill' => 'Nature', 'min_proficiency' => 'master'],
      'secondary_casters' => 2,
      'secondary_checks'  => [
        ['skill' => 'Nature',    'min_proficiency' => 'expert'],
        ['skill' => 'Diplomacy', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 fey or beast creature up to level 10',
      'description'       => 'You call a fey or beast creature from the wilds and negotiate a service. On a success it agrees to serve for 1 month; on a critical success the service extends to 1 year. Hostile beasts may refuse unless the check succeeds by 10 or more.',
    ],
    [
      'id'                => 'ravenous-reanimation',
      'name'              => 'Ravenous Reanimation',
      'level'             => 5,
      'book_id'           => 'apg',
      'rarity'            => 'uncommon',
      'traits'            => ['Evil', 'Necromancy', 'Ritual'],
      'gm_approval'       => TRUE,
      'casting_time'      => '1 day',
      'cost'              => 'Corrupted black onyx worth 500 gp',
      'primary_check'     => ['skill' => 'Religion', 'min_proficiency' => 'master'],
      'secondary_casters' => 3,
      'secondary_checks'  => [
        ['skill' => 'Arcana',    'min_proficiency' => 'expert'],
        ['skill' => 'Occultism', 'min_proficiency' => 'expert'],
        ['skill' => 'Religion',  'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 corpse',
      'description'       => 'You infuse a corpse with ravenous hunger, creating an unusually powerful undead that drains life force from nearby creatures. On a critical success the undead also spreads a minor curse to those it kills.',
    ],
    [
      'id'                => 'establish-stronghold',
      'name'              => 'Establish Stronghold',
      'level'             => 6,
      'book_id'           => 'apg',
      'rarity'            => 'common',
      'traits'            => ['Abjuration', 'Ritual'],
      'casting_time'      => '1 week',
      'cost'              => '2,000 gp in building materials and enchanting components',
      'primary_check'     => ['skill' => 'Arcana', 'min_proficiency' => 'master'],
      'secondary_casters' => 4,
      'secondary_checks'  => [
        ['skill' => 'Arcana',    'min_proficiency' => 'expert'],
        ['skill' => 'Crafting',  'min_proficiency' => 'expert'],
        ['skill' => 'Society',   'min_proficiency' => 'trained'],
        ['skill' => 'Diplomacy', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 structure up to 10,000 square feet',
      'description'       => 'You bind protective magic into a structure, establishing it as a magical stronghold. The stronghold gains a +4 status bonus to Hardness for walls and doors; occupants gain a +1 status bonus to Will saves while inside. Duration: permanent.',
    ],
    [
      'id'                => 'infuse-companion',
      'name'              => 'Infuse Companion',
      'level'             => 6,
      'book_id'           => 'apg',
      'rarity'            => 'uncommon',
      'traits'            => ['Polymorph', 'Ritual', 'Transmutation'],
      'casting_time'      => '1 day',
      'cost'              => '600 gp in alchemical compounds and rare herbs',
      'primary_check'     => ['skill' => 'Arcana', 'min_proficiency' => 'master'],
      'secondary_casters' => 2,
      'secondary_checks'  => [
        ['skill' => 'Nature',    'min_proficiency' => 'expert'],
        ['skill' => 'Medicine',  'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 willing animal companion or familiar',
      'description'       => 'You infuse an animal companion or familiar with magical essence, granting it unusual capabilities. On a success it gains one additional familiar ability (if familiar) or one additional companion support benefit (if animal companion). Duration: permanent.',
    ],
    [
      'id'                => 'create-nexus',
      'name'              => 'Create Nexus',
      'level'             => 7,
      'book_id'           => 'apg',
      'rarity'            => 'uncommon',
      'traits'            => ['Abjuration', 'Conjuration', 'Ritual'],
      'casting_time'      => '1 week',
      'cost'              => '3,000 gp in ley-line crystals and rare pigments',
      'primary_check'     => ['skill' => 'Arcana', 'min_proficiency' => 'master'],
      'secondary_casters' => 3,
      'secondary_checks'  => [
        ['skill' => 'Arcana',    'min_proficiency' => 'master'],
        ['skill' => 'Occultism', 'min_proficiency' => 'expert'],
        ['skill' => 'Nature',    'min_proficiency' => 'expert'],
      ],
      'targets'           => '1 location of significant magical resonance',
      'description'       => 'You tap into ley lines and weave them into a permanent magical nexus. Spellcasters at the nexus treat their spell level as 1 higher for purposes of identifying magic; rituals cast at the nexus reduce their cost by 10%. Duration: permanent.',
    ],
    [
      'id'                => 'subjugate-undead',
      'name'              => 'Subjugate Undead',
      'level'             => 7,
      'book_id'           => 'apg',
      'rarity'            => 'uncommon',
      'traits'            => ['Divine', 'Necromancy', 'Ritual'],
      'casting_time'      => '1 day',
      'cost'              => '700 gp in silver dust and holy symbols',
      'primary_check'     => ['skill' => 'Religion', 'min_proficiency' => 'master'],
      'secondary_casters' => 2,
      'secondary_checks'  => [
        ['skill' => 'Religion',  'min_proficiency' => 'expert'],
        ['skill' => 'Occultism', 'min_proficiency' => 'trained'],
      ],
      'targets'           => '1 undead creature of up to level 12',
      'description'       => 'You force an undead creature into permanent submission. On a success it obeys your commands indefinitely; on a critical success it is destroyed if you so command. The subjugated undead retains its intelligence but cannot act against your will.',
    ],
    [
      'id'                => 'unspeakable-shadow',
      'name'              => 'Unspeakable Shadow',
      'level'             => 7,
      'book_id'           => 'apg',
      'rarity'            => 'rare',
      'traits'            => ['Dark', 'Necromancy', 'Ritual', 'Shadow'],
      'gm_approval'       => TRUE,
      'casting_time'      => '1 day',
      'cost'              => '2,000 gp in void-touched obsidian and rare shadow essences',
      'primary_check'     => ['skill' => 'Occultism', 'min_proficiency' => 'legendary'],
      'secondary_casters' => 4,
      'secondary_checks'  => [
        ['skill' => 'Occultism', 'min_proficiency' => 'master'],
        ['skill' => 'Arcana',    'min_proficiency' => 'master'],
        ['skill' => 'Religion',  'min_proficiency' => 'expert'],
        ['skill' => 'Stealth',   'min_proficiency' => 'expert'],
      ],
      'targets'           => '1 creature',
      'description'       => 'You tear a fragment of the Plane of Shadow and bind it to a creature, manifesting a living shadow servant that cannot be named or described by those who witness it. The shadow is immune to non-magical damage and follows your commands.',
    ],

  ];

  /**
   * APG new spells by tradition and level.
   *
   * Structure mirrors SPELLS: tradition → level-key → array of spell entries.
   * Traditions: 'arcane', 'divine', 'occult', 'primal'.
   * Level keys match SPELLS convention: 'cantrips', '1st' … '9th'.
   *
   * Each entry carries:
   *   id, name, level, school, cast, traditions (array),
   *   [range|area|targets], [duration], [save], [components], traits,
   *   description,
   *   [heightened_scaling] — keyed on "+N" or absolute rank for graduated effects.
   *
   * Multi-tradition spells are stored once per tradition key so that
   * tradition-based lookups work without join logic.
   *
   * Complex-mechanic spells carry extra metadata fields per AC:
   *   animate_dead: summon_level_cap_table
   *   blood_vendetta: trigger, eligible_caster_note, save_outcomes
   *   deja_vu: state_machine (record_turn / replay_turn), stupefied_fallback
   *   final_sacrifice: minion_killed_note, evil_trait_condition, cold_water_override
   *   heat_metal: target_types, persistent_fire_bound, release_escape_note
   *   mad_monkeys: modes (flagrant_burglary / raucous_din / tumultuous_gymnastics),
   *                calm_emotions_overlay, mode_is_fixed_at_cast
   */
  public const APG_SPELLS = [

    // =========================================================================
    // ARCANE
    // =========================================================================
    'arcane' => [

      '1st' => [

        // ------------------------------------------------------------------
        // Animate Dead (Arcane/Divine/Occult — stored in each tradition key)
        // ------------------------------------------------------------------
        [
          'id'          => 'animate-dead',
          'name'        => 'Animate Dead',
          'level'       => 1,
          'school'      => 'Necromancy',
          'cast'        => '3 actions',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => '30 feet',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Arcane', 'Necromancy', 'Summoning'],
          'description' => 'You animate a corpse to fight for you. Choose one common undead creature whose level is equal to or lower than the level allowed for this spell\'s rank. The summoned undead obeys your commands but disappears when the spell ends or you stop sustaining it. No damage roll; no saving throw — summon only.',
          'summon_level_cap_table' => [
            1 => -1, 2 => 1, 3 => 2, 4 => 3, 5 => 5,
            6 => 7, 7 => 9, 8 => 11, 9 => 13, 10 => 15,
          ],
          'edge_case' => 'If no valid undead of the correct level is available, the spell fails gracefully with an error message rather than summoning nothing silently.',
        ],

        // ------------------------------------------------------------------
        // Blood Vendetta (Arcane/Occult/Primal — reaction)
        // ------------------------------------------------------------------
        [
          'id'          => 'blood-vendetta',
          'name'        => 'Blood Vendetta',
          'level'       => 1,
          'school'      => 'Necromancy',
          'cast'        => 'Reaction',
          'components'  => ['Verbal'],
          'range'       => '30 feet',
          'duration'    => 'varies (persistent damage)',
          'traditions'  => ['arcane', 'occult', 'primal'],
          'traits'      => ['Arcane', 'Curse', 'Necromancy'],
          'trigger'     => 'A creature deals piercing, slashing, or bleed damage to you',
          'save'        => 'Will',
          'eligible_caster_note' => 'Caster must be able to bleed (constructs and undead are ineligible; cast automatically fails if ineligible).',
          'description' => 'You curse the attacker with sympathetic bleeding. Base effect: 2d6 persistent bleed damage (Will save). Critical Success: Unaffected. Success: Half persistent bleed damage. Failure: Full 2d6 persistent bleed + Weakness 1 to piercing and slashing while bleeding persists. Critical Failure: Same as Failure but double persistent bleed damage.',
          'save_outcomes' => [
            'critical_success' => 'Unaffected.',
            'success'          => 'Half persistent bleed damage only.',
            'failure'          => 'Full persistent bleed + Weakness 1 to piercing/slashing while bleeding lasts.',
            'critical_failure' => 'Double persistent bleed + Weakness 1 to piercing/slashing while bleeding lasts.',
          ],
          'heightened_scaling' => [
            '+2' => '+2d6 persistent bleed damage',
          ],
        ],

        // ------------------------------------------------------------------
        // Pummeling Rubble (Arcane/Primal)
        // ------------------------------------------------------------------
        [
          'id'          => 'pummeling-rubble',
          'name'        => 'Pummeling Rubble',
          'level'       => 1,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '15-foot cone',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Arcane', 'Earth', 'Evocation'],
          'save'        => 'Reflex',
          'description' => 'A spray of rocks and debris deals 2d4 bludgeoning damage in a 15-foot cone (Reflex save). Critical Success: Unaffected. Success: Half damage. Failure: Full damage + pushed 5 feet directly away from caster. Critical Failure: Double damage + pushed 10 feet directly away from caster. Forced movement respects normal blocking constraints.',
          'save_outcomes' => [
            'critical_success' => 'Unaffected.',
            'success'          => 'Half damage.',
            'failure'          => 'Full 2d4 bludgeoning + pushed 5 feet away.',
            'critical_failure' => 'Double 2d4 bludgeoning + pushed 10 feet away.',
          ],
          'heightened_scaling' => [
            '+1' => '+2d4 bludgeoning damage',
          ],
        ],

        // ------------------------------------------------------------------
        // Vomit Swarm (Arcane/Occult/Primal)
        // ------------------------------------------------------------------
        [
          'id'          => 'vomit-swarm',
          'name'        => 'Vomit Swarm',
          'level'       => 1,
          'school'      => 'Conjuration',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '30-foot cone',
          'traditions'  => ['arcane', 'occult', 'primal'],
          'traits'      => ['Arcane', 'Conjuration'],
          'save'        => 'Reflex (basic)',
          'description' => 'You vomit a swarm of insects, worms, or other vermin in a 30-foot cone, dealing 2d8 piercing damage (basic Reflex save). Creatures that fail or critically fail the save also become Sickened 1. The swarm manifestation is visual/flavor only; no persistent summon entity remains.',
          'sickened_on_fail' => TRUE,
          'heightened_scaling' => [
            '+1' => '+1d8 piercing damage',
          ],
        ],

        // ------------------------------------------------------------------
        // Goblin Pox (Arcane/Primal — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'goblin-pox',
          'name'        => 'Goblin Pox',
          'level'       => 1,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => 'touch',
          'duration'    => 'varies',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Arcane', 'Disease', 'Necromancy'],
          'save'        => 'Fortitude',
          'description' => 'You afflict the touched creature with goblin pox. On a failed save the target becomes sickened 1 for 1 round; on a critical failure it becomes sickened 2 for 1 minute and is slowed 1 while sickened.',
        ],

        // ------------------------------------------------------------------
        // Summon Construct (Arcane — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'summon-construct',
          'name'        => 'Summon Construct',
          'level'       => 1,
          'school'      => 'Conjuration',
          'cast'        => '3 actions',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => '30 feet',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['arcane'],
          'traits'      => ['Arcane', 'Conjuration', 'Summoning'],
          'description' => 'You conjure a construct to fight for you. It must be common and its level no higher than your spell rank minus 1 (or equal to your spell rank on a critical success). The construct obeys your commands and vanishes when the spell ends.',
        ],

      ], // end arcane 1st

      '2nd' => [

        // ------------------------------------------------------------------
        // Final Sacrifice (Arcane/Divine)
        // ------------------------------------------------------------------
        [
          'id'          => 'final-sacrifice',
          'name'        => 'Final Sacrifice',
          'level'       => 2,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'area'        => '20-foot burst centered on minion',
          'traditions'  => ['arcane', 'divine'],
          'traits'      => ['Arcane', 'Evocation', 'Fire'],
          'save'        => 'Reflex (basic)',
          'description' => 'You detonate a minion you summon or permanently control, killing it instantly and dealing 6d6 fire damage (basic Reflex save) to creatures within 20 feet of where it stood. Minion is slain as a mandatory cost; cannot be cast on a temporarily-controlled minion (fails silently without triggering the explosion). If the minion has the cold or water trait, damage type becomes cold. Casting on a non-mindless creature applies the Evil trait to this spell instance in the session log.',
          'minion_killed_note'    => 'Minion is slain as part of casting; not a secondary effect.',
          'cold_water_override'   => 'If minion has Cold or Water trait: fire damage becomes cold damage.',
          'evil_trait_condition'  => 'Applied to session log metadata when target minion is not mindless.',
          'temp_control_fails'    => TRUE,
          'heightened_scaling' => [
            '+1' => '+2d6 fire (or cold) damage',
          ],
        ],

        // ------------------------------------------------------------------
        // Heat Metal (Arcane/Primal)
        // ------------------------------------------------------------------
        [
          'id'          => 'heat-metal',
          'name'        => 'Heat Metal',
          'level'       => 2,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Arcane', 'Evocation', 'Fire'],
          'save'        => 'Reflex',
          'description' => 'You superheat a metal object or creature made of metal. Unattended items: no saving throw; heat is environmental — GM adjudicates secondary effects. Worn/carried items or metal creatures: 4d6 fire + 2d4 persistent fire (Reflex save). Critical Success: Unaffected. Success: Half initial + no persistent fire. Failure: Full initial + full persistent. Critical Failure: Double initial + double persistent. Held item: wielder may Release after the roll to improve their degree of success by one step. Persistent fire is bound to the item — any creature holding or wearing the heated item takes damage until it is extinguished.',
          'target_types' => [
            'unattended'    => 'No save; GM adjudicates environmental effects.',
            'worn_carried'  => '4d6 fire + 2d4 persistent fire; Reflex save.',
            'metal_creature'=> '4d6 fire + 2d4 persistent fire; Reflex save.',
          ],
          'release_escape_note' => 'Wielder may Release held item after roll to improve degree of success by one step.',
          'persistent_fire_bound' => TRUE,
          'save_outcomes' => [
            'critical_success' => 'Unaffected.',
            'success'          => 'Half initial fire; no persistent fire.',
            'failure'          => 'Full 4d6 fire + full 2d4 persistent fire.',
            'critical_failure' => 'Double initial fire + double persistent fire.',
          ],
          'heightened_scaling' => [
            '+1' => '+2d6 initial fire + +1d4 persistent fire',
          ],
        ],

        // ------------------------------------------------------------------
        // Enthrall (Arcane/Divine/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'enthrall',
          'name'        => 'Enthrall',
          'level'       => 2,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '120 feet',
          'area'        => '60-foot burst',
          'duration'    => 'sustained',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Arcane', 'Auditory', 'Emotion', 'Enchantment', 'Mental'],
          'save'        => 'Will',
          'description' => 'You captivate creatures in the area with your speech or performance. Each creature must attempt a Will save. Failure: Fascinated for the duration. Critical Failure: Fascinated and cannot take actions to move away from you. On a success, the creature is temporarily immune to your Enthrall for 24 hours.',
        ],

        // ------------------------------------------------------------------
        // Humanoid Form (Arcane/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'humanoid-form',
          'name'        => 'Humanoid Form',
          'level'       => 2,
          'school'      => 'Transmutation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'duration'    => '1 hour',
          'traditions'  => ['arcane', 'occult'],
          'traits'      => ['Arcane', 'Occult', 'Polymorph', 'Transmutation'],
          'description' => 'You transform yourself into any Medium or Small humanoid ancestry. You gain that ancestry\'s low-light vision or darkvision (if any) but do not gain any other ancestry feats, abilities, or special senses. Your size, reach, and natural attacks change to match a typical member of that ancestry.',
        ],

        // ------------------------------------------------------------------
        // Summon Elemental (Arcane/Primal — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'summon-elemental',
          'name'        => 'Summon Elemental',
          'level'       => 2,
          'school'      => 'Conjuration',
          'cast'        => '3 actions',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => '30 feet',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Arcane', 'Conjuration', 'Summoning'],
          'description' => 'You conjure an elemental (air, earth, fire, or water) of a level equal to your spell rank minus 1. The elemental obeys your commands for the duration and vanishes when the spell ends.',
        ],

      ], // end arcane 2nd

      '3rd' => [

        // ------------------------------------------------------------------
        // Déjà Vu (Occult only — in occult key below; arcane/occult)
        // Listed here for arcane tradition coverage
        // ------------------------------------------------------------------
        [
          'id'          => 'deja-vu',
          'name'        => 'Déjà Vu',
          'level'       => 3,
          'school'      => 'Divination',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '100 feet',
          'targets'     => '1 creature',
          'traditions'  => ['occult'],
          'traits'      => ['Divination', 'Occult', 'Mental'],
          'save'        => 'Will',
          'description' => 'On a failed Will save, the target is afflicted with a temporal echo. The engine records the exact action order and targets from the target\'s NEXT turn. On the FOLLOWING turn, the target is forced to repeat that sequence exactly (same targets, same movement direction). For each action that cannot be legally repeated: the target may substitute a legal action and gains Stupefied 1 until end of that turn. No direct damage. If the target has no valid actions to replay (all targets dead, etc.), each replaced action triggers Stupefied 1.',
          'state_machine' => [
            'record_turn'  => 'Round N+1: record target\'s action order and targets/directions.',
            'replay_turn'  => 'Round N+2: target must replay recorded actions; illegal actions trigger Stupefied 1.',
          ],
          'stupefied_fallback' => 'Each action that cannot be legally repeated grants Stupefied 1 until end of the turn that action was replaced.',
        ],

        // ------------------------------------------------------------------
        // Mad Monkeys (Primal/Occult — also in primal key below)
        // ------------------------------------------------------------------
        [
          'id'          => 'mad-monkeys',
          'name'        => 'Mad Monkeys',
          'level'       => 3,
          'school'      => 'Conjuration',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '10-foot burst',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['occult', 'primal'],
          'traits'      => ['Conjuration', 'Occult', 'Primal'],
          'description' => 'You summon a chaotic swarm of monkeys that fill a 10-foot burst. On Sustain you may reposition the area 5 feet. Choose ONE mode at cast time; mode is fixed for the duration.',
          'mode_is_fixed_at_cast' => TRUE,
          'calm_emotions_overlay' => 'Calm Emotions suppresses monkey mischief effects while both effects overlap.',
          'modes' => [
            'flagrant_burglary' => [
              'description'     => 'Monkeys attempt one Steal action per round against one creature in the area.',
              'thievery_mod'    => 'spell_dc_minus_10',
              'stolen_items'    => 'Drop in a chosen square when the spell ends.',
            ],
            'raucous_din' => [
              'description'     => 'Fortitude save each round for each creature in area.',
              'save_outcomes'   => [
                'critical_success' => 'Unaffected; 10-minute immunity to this mode.',
                'success'          => 'Unaffected.',
                'failure'          => 'Deafened for 1 round.',
                'critical_failure' => 'Deafened for 1 minute.',
              ],
            ],
            'tumultuous_gymnastics' => [
              'description'     => 'Reflex save each round for each creature in area.',
              'save_outcomes'   => [
                'critical_success' => 'Unaffected; 10-minute immunity to this mode.',
                'success'          => 'Unaffected.',
                'failure'          => 'DC 5 flat check to perform manipulate actions for 1 round; fail flat = lose that action.',
                'critical_failure' => 'Same flat check required until spell ends, even if the creature leaves the area.',
              ],
            ],
          ],
        ],

        // ------------------------------------------------------------------
        // Agonizing Despair (Arcane/Divine/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'agonizing-despair',
          'name'        => 'Agonizing Despair',
          'level'       => 3,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'duration'    => '1 round',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Arcane', 'Emotion', 'Enchantment', 'Mental'],
          'save'        => 'Will',
          'description' => 'You fill the target with crushing despair. Critical Failure: the target takes 7d6 mental damage and is Stunned 1. Failure: 7d6 mental damage and Slowed 1 for 1 round. Success: 3d6 mental damage. Critical Success: Unaffected.',
          'heightened_scaling' => [
            '+1' => '+2d6 mental damage',
          ],
        ],

        // ------------------------------------------------------------------
        // Howling Blizzard (Arcane/Primal — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'howling-blizzard',
          'name'        => 'Howling Blizzard',
          'level'       => 3,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '30-foot cone',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Arcane', 'Cold', 'Evocation', 'Water'],
          'save'        => 'Reflex',
          'description' => 'You unleash a blast of freezing wind and snow. Creatures in the area take 5d8 cold damage (Reflex save). Failure: also slowed 1 until the end of their next turn.',
          'heightened_scaling' => [
            '+1' => '+2d8 cold damage',
          ],
        ],

        // ------------------------------------------------------------------
        // Bind Undead (Arcane/Divine/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'bind-undead',
          'name'        => 'Bind Undead',
          'level'       => 3,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 mindless undead of up to 6th level',
          'duration'    => '1 day',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Arcane', 'Necromancy'],
          'description' => 'You take control of a mindless undead creature. It obeys your spoken commands for 1 day. On a success you may issue any legal command; on a critical success the duration extends to 1 week.',
        ],

      ], // end arcane 3rd

      '4th' => [

        // ------------------------------------------------------------------
        // Shadow Blast (Arcane/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'shadow-blast',
          'name'        => 'Shadow Blast',
          'level'       => 4,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '60-foot line or 30-foot cone',
          'traditions'  => ['arcane', 'occult'],
          'traits'      => ['Arcane', 'Cold', 'Darkness', 'Evocation', 'Shadow'],
          'save'        => 'Reflex (basic)',
          'description' => 'You channel shadow into a line or cone, dealing 8d6 cold damage to creatures in the area (basic Reflex save). On a critical failure the target is Blinded for 1 round.',
          'heightened_scaling' => [
            '+1' => '+2d6 cold damage',
          ],
        ],

        // ------------------------------------------------------------------
        // Shape Stone (Arcane/Primal — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'shape-stone',
          'name'        => 'Shape Stone',
          'level'       => 4,
          'school'      => 'Transmutation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => 'touch',
          'duration'    => 'permanent',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Arcane', 'Earth', 'Transmutation'],
          'description' => 'You reshape up to 10 cubic feet of stone into any shape. Creatures inside the stone when it reshapes must succeed at a Reflex save or become Grabbed.',
        ],

        // ------------------------------------------------------------------
        // Spiritual Anamnesis (Divine/Occult — APG) — stored in divine below
        // ------------------------------------------------------------------

      ], // end arcane 4th

      '5th' => [

        // ------------------------------------------------------------------
        // Warp Mind (Arcane/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'warp-mind',
          'name'        => 'Warp Mind',
          'level'       => 5,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'traditions'  => ['arcane', 'occult'],
          'traits'      => ['Arcane', 'Emotion', 'Enchantment', 'Incapacitation', 'Mental'],
          'save'        => 'Will',
          'description' => 'You scramble a creature\'s mind. Critical Failure: Confused permanently (until cured). Failure: Confused for 1 minute. Success: Confused for 1 round. Critical Success: Unaffected.',
        ],

        // ------------------------------------------------------------------
        // Pillars of Sand (Arcane/Primal — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'pillars-of-sand',
          'name'        => 'Pillars of Sand',
          'level'       => 5,
          'school'      => 'Conjuration',
          'cast'        => '3 actions',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => '60 feet',
          'duration'    => '1 minute',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Arcane', 'Conjuration', 'Earth'],
          'description' => 'You conjure up to four pillars of sand (each 5 feet wide and up to 20 feet tall) in unoccupied squares within range. Creatures in those squares are pushed to adjacent squares. The pillars can be used for cover or to block movement; they crumble at the end of the duration.',
        ],

      ], // end arcane 5th

      '6th' => [

        // ------------------------------------------------------------------
        // Vampiric Exsanguination (Arcane/Divine/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'vampiric-exsanguination',
          'name'        => 'Vampiric Exsanguination',
          'level'       => 6,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '30-foot cone',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Arcane', 'Negative', 'Necromancy'],
          'save'        => 'Fortitude',
          'description' => 'You drain the life force from all creatures in a cone. Each takes 12d6 negative damage (Fortitude save); you regain HP equal to half the total damage dealt (before saves). Critical Success: No damage. Success: Half damage. Failure: Full damage. Critical Failure: Double damage.',
          'healing_note' => 'Caster regains HP equal to half total damage dealt to all targets (summed before individual saves).',
          'heightened_scaling' => [
            '+1' => '+2d6 negative damage',
          ],
        ],

      ], // end arcane 6th

      '7th' => [

        // ------------------------------------------------------------------
        // Executioner's Eyes (Arcane/Divine/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'executioners-eyes',
          'name'        => "Executioner's Eyes",
          'level'       => 7,
          'school'      => 'Divination',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '60 feet',
          'targets'     => '1 creature',
          'duration'    => '1 round',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Arcane', 'Curse', 'Divination', 'Fortune', 'Misfortune'],
          'save'        => 'Will',
          'description' => 'You curse a creature with the sight of its own death. Until the start of your next turn, any attack roll that would kill or reduce the target to 0 HP automatically becomes a critical hit regardless of the natural die result (once only). Failure: Target is Frightened 2 for 1 minute as well.',
        ],

      ], // end arcane 7th

      '8th' => [

        // ------------------------------------------------------------------
        // Devour Life (Arcane/Divine/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'devour-life',
          'name'        => 'Devour Life',
          'level'       => 8,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 living creature',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Arcane', 'Necromancy', 'Negative'],
          'save'        => 'Fortitude',
          'description' => 'You devour a creature\'s life essence. The target takes 10d6+40 negative damage (Fortitude save); you gain temporary HP equal to half the damage dealt (lost after 1 minute). Critical Success: Half damage. Success: Full damage. Failure: Full damage and drained 2. Critical Failure: Double damage and drained 4.',
          'healing_note' => 'Caster gains temporary HP equal to half the damage dealt to the target.',
        ],

        // ------------------------------------------------------------------
        // Horrid Wilting (Arcane/Primal — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'horrid-wilting',
          'name'        => 'Horrid Wilting',
          'level'       => 8,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '500 feet',
          'area'        => '60-foot burst',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Arcane', 'Necromancy', 'Negative'],
          'save'        => 'Fortitude',
          'description' => 'You evaporate moisture from all living creatures in the area. Each takes 10d10 negative damage (basic Fortitude save). Plants and water-based creatures take double damage.',
        ],

      ], // end arcane 8th

      '9th' => [

        // ------------------------------------------------------------------
        // Cannibalize Magic (Arcane/Occult — APG)
        // ------------------------------------------------------------------
        [
          'id'          => 'cannibalize-magic',
          'name'        => 'Cannibalize Magic',
          'level'       => 9,
          'school'      => 'Abjuration',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature with an active spell effect',
          'traditions'  => ['arcane', 'occult'],
          'traits'      => ['Arcane', 'Abjuration'],
          'save'        => 'Will',
          'description' => 'You devour one of the target\'s active spell effects (your choice or the highest-level one on a failed save). If successful you gain a number of temporary Focus Points equal to the spell\'s level ÷ 3 (minimum 1, maximum 3), usable until the end of your next turn.',
        ],

      ], // end arcane 9th

    ], // end arcane

    // =========================================================================
    // DIVINE
    // =========================================================================
    'divine' => [

      '1st' => [

        // Animate Dead — divine tradition
        [
          'id'          => 'animate-dead',
          'name'        => 'Animate Dead',
          'level'       => 1,
          'school'      => 'Necromancy',
          'cast'        => '3 actions',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => '30 feet',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Divine', 'Necromancy', 'Summoning'],
          'description' => 'You animate a corpse to fight for you. Summoned undead level is capped by spell rank (see summon_level_cap_table). No damage roll; no saving throw.',
          'summon_level_cap_table' => [
            1 => -1, 2 => 1, 3 => 2, 4 => 3, 5 => 5,
            6 => 7, 7 => 9, 8 => 11, 9 => 13, 10 => 15,
          ],
        ],

        // Heal (already CRB; not duplicated)

      ], // end divine 1st

      '2nd' => [

        // Final Sacrifice — divine tradition
        [
          'id'          => 'final-sacrifice',
          'name'        => 'Final Sacrifice',
          'level'       => 2,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'area'        => '20-foot burst centered on minion',
          'traditions'  => ['arcane', 'divine'],
          'traits'      => ['Divine', 'Evocation', 'Fire'],
          'save'        => 'Reflex (basic)',
          'description' => 'You detonate a summoned or permanently controlled minion, dealing 6d6 fire damage. Cold/water minion: damage becomes cold. Evil trait applied to session log if minion is not mindless. Fails silently on temporary-control minions.',
          'cold_water_override'  => TRUE,
          'evil_trait_condition' => 'Non-mindless minion: evil trait logged.',
          'temp_control_fails'   => TRUE,
          'heightened_scaling' => ['+1' => '+2d6 fire (or cold) damage'],
        ],

        // Enthrall — divine tradition
        [
          'id'          => 'enthrall',
          'name'        => 'Enthrall',
          'level'       => 2,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '120 feet',
          'area'        => '60-foot burst',
          'duration'    => 'sustained',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Auditory', 'Divine', 'Emotion', 'Enchantment', 'Mental'],
          'save'        => 'Will',
          'description' => 'You captivate creatures in the area. Failure: Fascinated. Critical Failure: Fascinated and cannot take actions to move away from you.',
        ],

      ], // end divine 2nd

      '3rd' => [

        // Agonizing Despair — divine tradition
        [
          'id'          => 'agonizing-despair',
          'name'        => 'Agonizing Despair',
          'level'       => 3,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'duration'    => '1 round',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Divine', 'Emotion', 'Enchantment', 'Mental'],
          'save'        => 'Will',
          'description' => 'Crushing despair overwhelms the target. See arcane entry for full save outcomes.',
          'heightened_scaling' => ['+1' => '+2d6 mental damage'],
        ],

        // Bind Undead — divine tradition
        [
          'id'          => 'bind-undead',
          'name'        => 'Bind Undead',
          'level'       => 3,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 mindless undead of up to 6th level',
          'duration'    => '1 day',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Divine', 'Necromancy'],
          'description' => 'You take control of a mindless undead for 1 day.',
        ],

        // Chilling Darkness (Divine/Occult — APG)
        [
          'id'          => 'chilling-darkness',
          'name'        => 'Chilling Darkness',
          'level'       => 3,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'traditions'  => ['divine', 'occult'],
          'traits'      => ['Cold', 'Darkness', 'Divine', 'Evil', 'Evocation'],
          'save'        => 'Reflex',
          'description' => 'You blast a target with cold infused with unholy darkness, dealing 5d6 cold + 5d6 evil damage (Reflex save). On a failure the target is Blinded for 1 round. Critical Failure: Blinded for 1 minute.',
          'heightened_scaling' => ['+1' => '+1d6 cold + 1d6 evil damage'],
        ],

      ], // end divine 3rd

      '4th' => [

        // Spiritual Anamnesis (Divine/Occult — APG)
        [
          'id'          => 'spiritual-anamnesis',
          'name'        => 'Spiritual Anamnesis',
          'level'       => 4,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'duration'    => '1 round',
          'traditions'  => ['divine', 'occult'],
          'traits'      => ['Divine', 'Enchantment', 'Mental'],
          'save'        => 'Will',
          'description' => 'You flood the target\'s mind with the memories of every sin it has committed. Critical Failure: Target is Stunned 3 and takes 8d6 mental damage. Failure: Stunned 1 and 4d6 mental damage. Success: 2d6 mental damage. Critical Success: Unaffected.',
        ],

      ], // end divine 4th

      '6th' => [

        // Vampiric Exsanguination — divine tradition
        [
          'id'          => 'vampiric-exsanguination',
          'name'        => 'Vampiric Exsanguination',
          'level'       => 6,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '30-foot cone',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Divine', 'Negative', 'Necromancy'],
          'save'        => 'Fortitude',
          'description' => 'You drain life from all creatures in a cone for 12d6 negative damage (Fortitude save). You regain HP equal to half the total damage dealt.',
          'heightened_scaling' => ['+1' => '+2d6 negative damage'],
        ],

        // Spirit Blast (Divine/Occult — APG)
        [
          'id'          => 'spirit-blast',
          'name'        => 'Spirit Blast',
          'level'       => 6,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'traditions'  => ['divine', 'occult'],
          'traits'      => ['Divine', 'Force', 'Necromancy'],
          'save'        => 'Fortitude',
          'description' => 'You blast the target\'s spirit with raw spiritual force, dealing 16d6 force damage regardless of resistances or immunities (Fortitude save). Constructs and undead take the full damage despite not having spirits in the usual sense.',
          'heightened_scaling' => ['+1' => '+2d6 force damage'],
        ],

      ], // end divine 6th

      '7th' => [

        // Executioner's Eyes — divine tradition
        [
          'id'          => 'executioners-eyes',
          'name'        => "Executioner's Eyes",
          'level'       => 7,
          'school'      => 'Divination',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '60 feet',
          'targets'     => '1 creature',
          'duration'    => '1 round',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Curse', 'Divine', 'Divination', 'Fortune', 'Misfortune'],
          'save'        => 'Will',
          'description' => 'A killing-blow vision curses the target. The next attack that would kill the target becomes a critical hit. Failure: Frightened 2 for 1 minute.',
        ],

      ], // end divine 7th

      '8th' => [

        // Devour Life — divine tradition
        [
          'id'          => 'devour-life',
          'name'        => 'Devour Life',
          'level'       => 8,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 living creature',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Divine', 'Necromancy', 'Negative'],
          'save'        => 'Fortitude',
          'description' => 'Devour the target\'s life essence for 10d6+40 negative damage; gain temporary HP equal to half damage dealt.',
        ],

      ], // end divine 8th

    ], // end divine

    // =========================================================================
    // OCCULT
    // =========================================================================
    'occult' => [

      '1st' => [

        // Animate Dead — occult tradition
        [
          'id'          => 'animate-dead',
          'name'        => 'Animate Dead',
          'level'       => 1,
          'school'      => 'Necromancy',
          'cast'        => '3 actions',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => '30 feet',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Necromancy', 'Occult', 'Summoning'],
          'description' => 'Animate one common undead; level capped by spell rank.',
          'summon_level_cap_table' => [
            1 => -1, 2 => 1, 3 => 2, 4 => 3, 5 => 5,
            6 => 7, 7 => 9, 8 => 11, 9 => 13, 10 => 15,
          ],
        ],

        // Blood Vendetta — occult tradition
        [
          'id'          => 'blood-vendetta',
          'name'        => 'Blood Vendetta',
          'level'       => 1,
          'school'      => 'Necromancy',
          'cast'        => 'Reaction',
          'components'  => ['Verbal'],
          'range'       => '30 feet',
          'traditions'  => ['arcane', 'occult', 'primal'],
          'traits'      => ['Curse', 'Necromancy', 'Occult'],
          'trigger'     => 'Incoming piercing, slashing, or bleed damage to caster',
          'save'        => 'Will',
          'eligible_caster_note' => 'Caster must be able to bleed.',
          'description' => '2d6 persistent bleed on attacker (Will save). See arcane entry for full save outcomes.',
          'heightened_scaling' => ['+2' => '+2d6 persistent bleed'],
        ],

        // Vomit Swarm — occult tradition
        [
          'id'          => 'vomit-swarm',
          'name'        => 'Vomit Swarm',
          'level'       => 1,
          'school'      => 'Conjuration',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '30-foot cone',
          'traditions'  => ['arcane', 'occult', 'primal'],
          'traits'      => ['Conjuration', 'Occult'],
          'save'        => 'Reflex (basic)',
          'description' => '2d8 piercing in 30-foot cone; fail/crit-fail = Sickened 1.',
          'sickened_on_fail' => TRUE,
          'heightened_scaling' => ['+1' => '+1d8 piercing'],
        ],

      ], // end occult 1st

      '2nd' => [

        // Enthrall — occult tradition
        [
          'id'          => 'enthrall',
          'name'        => 'Enthrall',
          'level'       => 2,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '120 feet',
          'area'        => '60-foot burst',
          'duration'    => 'sustained',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Auditory', 'Emotion', 'Enchantment', 'Mental', 'Occult'],
          'save'        => 'Will',
          'description' => 'Fascinate creatures in area.',
        ],

        // Humanoid Form — occult tradition
        [
          'id'          => 'humanoid-form',
          'name'        => 'Humanoid Form',
          'level'       => 2,
          'school'      => 'Transmutation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'duration'    => '1 hour',
          'traditions'  => ['arcane', 'occult'],
          'traits'      => ['Occult', 'Polymorph', 'Transmutation'],
          'description' => 'Transform into any Medium/Small humanoid. Gain special senses; no ancestry abilities.',
        ],

      ], // end occult 2nd

      '3rd' => [

        // Déjà Vu — occult only
        [
          'id'          => 'deja-vu',
          'name'        => 'Déjà Vu',
          'level'       => 3,
          'school'      => 'Divination',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '100 feet',
          'targets'     => '1 creature',
          'traditions'  => ['occult'],
          'traits'      => ['Divination', 'Mental', 'Occult'],
          'save'        => 'Will',
          'description' => 'Failed Will save: engine records the target\'s next-turn actions. The following turn the target must replay them identically. Illegal actions trigger Stupefied 1 per action replaced. No damage.',
          'state_machine' => [
            'record_turn' => 'Round N+1: record target\'s action sequence.',
            'replay_turn' => 'Round N+2: target replays; illegal actions trigger Stupefied 1.',
          ],
          'stupefied_fallback' => 'Each legally-unresolvable action: Stupefied 1 until end of that turn.',
        ],

        // Agonizing Despair — occult tradition
        [
          'id'          => 'agonizing-despair',
          'name'        => 'Agonizing Despair',
          'level'       => 3,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Emotion', 'Enchantment', 'Mental', 'Occult'],
          'save'        => 'Will',
          'description' => 'Crushing despair. Critical Failure: Stunned 1 + 7d6 mental. Failure: Slowed 1 + 7d6 mental. Success: 3d6 mental. Critical Success: Unaffected.',
          'heightened_scaling' => ['+1' => '+2d6 mental damage'],
        ],

        // Bind Undead — occult tradition
        [
          'id'          => 'bind-undead',
          'name'        => 'Bind Undead',
          'level'       => 3,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 mindless undead of up to 6th level',
          'duration'    => '1 day',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Necromancy', 'Occult'],
          'description' => 'Control a mindless undead for 1 day.',
        ],

        // Chilling Darkness — occult tradition
        [
          'id'          => 'chilling-darkness',
          'name'        => 'Chilling Darkness',
          'level'       => 3,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'traditions'  => ['divine', 'occult'],
          'traits'      => ['Cold', 'Darkness', 'Evil', 'Evocation', 'Occult'],
          'save'        => 'Reflex',
          'description' => '5d6 cold + 5d6 evil; Blinded 1 round on failure, 1 minute on crit failure.',
          'heightened_scaling' => ['+1' => '+1d6 cold + 1d6 evil'],
        ],

        // Mad Monkeys — occult tradition
        [
          'id'          => 'mad-monkeys',
          'name'        => 'Mad Monkeys',
          'level'       => 3,
          'school'      => 'Conjuration',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '10-foot burst',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['occult', 'primal'],
          'traits'      => ['Conjuration', 'Occult'],
          'description' => 'Chaotic monkey swarm; mode fixed at cast. See arcane entry for full mode definitions.',
          'mode_is_fixed_at_cast' => TRUE,
          'calm_emotions_overlay' => TRUE,
          'modes'       => ['flagrant_burglary', 'raucous_din', 'tumultuous_gymnastics'],
        ],

      ], // end occult 3rd

      '4th' => [

        // Shadow Blast — occult tradition
        [
          'id'          => 'shadow-blast',
          'name'        => 'Shadow Blast',
          'level'       => 4,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '60-foot line or 30-foot cone',
          'traditions'  => ['arcane', 'occult'],
          'traits'      => ['Cold', 'Darkness', 'Evocation', 'Occult', 'Shadow'],
          'save'        => 'Reflex (basic)',
          'description' => '8d6 cold in line/cone; Blinded 1 round on critical failure.',
          'heightened_scaling' => ['+1' => '+2d6 cold damage'],
        ],

        // Spiritual Anamnesis — occult tradition
        [
          'id'          => 'spiritual-anamnesis',
          'name'        => 'Spiritual Anamnesis',
          'level'       => 4,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'traditions'  => ['divine', 'occult'],
          'traits'      => ['Enchantment', 'Mental', 'Occult'],
          'save'        => 'Will',
          'description' => 'Flood target with sinful memories. Crit Fail: Stunned 3 + 8d6 mental. Fail: Stunned 1 + 4d6. Success: 2d6.',
        ],

        // Never Mind (Occult only — APG)
        [
          'id'          => 'never-mind',
          'name'        => 'Never Mind',
          'level'       => 4,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'duration'    => '1 minute',
          'traditions'  => ['occult'],
          'traits'      => ['Enchantment', 'Mental', 'Occult'],
          'save'        => 'Will',
          'description' => 'You plant a seed of doubt. Failure: the target forgets any single piece of information it learned within the last minute (your choice). Critical Failure: it forgets any single piece of information it has ever learned that you specify. Critical Success: Unaffected and immune for 24 hours.',
        ],

      ], // end occult 4th

      '5th' => [

        // Warp Mind — occult tradition
        [
          'id'          => 'warp-mind',
          'name'        => 'Warp Mind',
          'level'       => 5,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'traditions'  => ['arcane', 'occult'],
          'traits'      => ['Emotion', 'Enchantment', 'Incapacitation', 'Mental', 'Occult'],
          'save'        => 'Will',
          'description' => 'Scramble target\'s mind. Crit Fail: permanently Confused. Fail: Confused 1 minute. Success: Confused 1 round.',
        ],

        // Dreaming Potential (Occult only — APG)
        [
          'id'          => 'dreaming-potential',
          'name'        => 'Dreaming Potential',
          'level'       => 5,
          'school'      => 'Enchantment',
          'cast'        => '10 minutes',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => 'touch',
          'targets'     => '1 sleeping or willing creature',
          'duration'    => 'until the next daily preparations',
          'traditions'  => ['occult'],
          'traits'      => ['Dream', 'Enchantment', 'Mental', 'Occult'],
          'description' => 'You guide the target through enlightening dreams. Until the next daily preparations, the target gains one skill feat they meet the prerequisites for (chosen at cast time). They retain any knowledge needed to use the feat temporarily.',
        ],

      ], // end occult 5th

      '6th' => [

        // Vampiric Exsanguination — occult tradition
        [
          'id'          => 'vampiric-exsanguination',
          'name'        => 'Vampiric Exsanguination',
          'level'       => 6,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '30-foot cone',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Necromancy', 'Negative', 'Occult'],
          'save'        => 'Fortitude',
          'description' => '12d6 negative in cone; caster regains half total damage dealt.',
          'heightened_scaling' => ['+1' => '+2d6 negative'],
        ],

        // Spirit Blast — occult tradition
        [
          'id'          => 'spirit-blast',
          'name'        => 'Spirit Blast',
          'level'       => 6,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature',
          'traditions'  => ['divine', 'occult'],
          'traits'      => ['Force', 'Necromancy', 'Occult'],
          'save'        => 'Fortitude',
          'description' => '16d6 force damage bypassing all resistances; affects constructs and undead.',
          'heightened_scaling' => ['+1' => '+2d6 force'],
        ],

      ], // end occult 6th

      '7th' => [

        // Executioner's Eyes — occult tradition
        [
          'id'          => 'executioners-eyes',
          'name'        => "Executioner's Eyes",
          'level'       => 7,
          'school'      => 'Divination',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '60 feet',
          'targets'     => '1 creature',
          'duration'    => '1 round',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Curse', 'Divination', 'Fortune', 'Misfortune', 'Occult'],
          'save'        => 'Will',
          'description' => 'Death-vision curse. Next lethal attack is a critical hit. Failure: Frightened 2 for 1 minute.',
        ],

      ], // end occult 7th

      '8th' => [

        // Devour Life — occult tradition
        [
          'id'          => 'devour-life',
          'name'        => 'Devour Life',
          'level'       => 8,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 living creature',
          'traditions'  => ['arcane', 'divine', 'occult'],
          'traits'      => ['Necromancy', 'Negative', 'Occult'],
          'save'        => 'Fortitude',
          'description' => '10d6+40 negative; gain temp HP equal to half damage.',
        ],

      ], // end occult 8th

      '9th' => [

        // Cannibalize Magic — occult tradition
        [
          'id'          => 'cannibalize-magic',
          'name'        => 'Cannibalize Magic',
          'level'       => 9,
          'school'      => 'Abjuration',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'targets'     => '1 creature with an active spell effect',
          'traditions'  => ['arcane', 'occult'],
          'traits'      => ['Abjuration', 'Occult'],
          'save'        => 'Will',
          'description' => 'Devour one active spell from target; gain temporary Focus Points equal to spell level ÷ 3 (min 1, max 3).',
        ],

        // Unfathomable Song (Occult only — APG)
        [
          'id'          => 'unfathomable-song',
          'name'        => 'Unfathomable Song',
          'level'       => 9,
          'school'      => 'Enchantment',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '60-foot emanation',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['occult'],
          'traits'      => ['Auditory', 'Enchantment', 'Fear', 'Mental', 'Occult'],
          'save'        => 'Will (each round)',
          'description' => 'You utter alien syllables that ravage the minds of those who hear them. Each round, each creature in range must attempt a Will save. Critical Failure: Confused for 1 round and takes 10d6 mental damage. Failure: 5d6 mental damage and Frightened 2. Success: Frightened 1. Critical Success: Unaffected (immune for 24 hours).',
        ],

        // Summon Entity (Occult only — APG)
        [
          'id'          => 'summon-entity',
          'name'        => 'Summon Entity',
          'level'       => 9,
          'school'      => 'Conjuration',
          'cast'        => '3 actions',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => '30 feet',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['occult'],
          'traits'      => ['Conjuration', 'Occult', 'Summoning'],
          'description' => 'You summon a powerful entity (aberration, monitor, or similar) of up to level 16 to fight for you. It obeys your commands and vanishes when the spell ends.',
        ],

      ], // end occult 9th

    ], // end occult

    // =========================================================================
    // PRIMAL
    // =========================================================================
    'primal' => [

      '1st' => [

        // Blood Vendetta — primal tradition
        [
          'id'          => 'blood-vendetta',
          'name'        => 'Blood Vendetta',
          'level'       => 1,
          'school'      => 'Necromancy',
          'cast'        => 'Reaction',
          'components'  => ['Verbal'],
          'range'       => '30 feet',
          'traditions'  => ['arcane', 'occult', 'primal'],
          'traits'      => ['Curse', 'Necromancy', 'Primal'],
          'trigger'     => 'Incoming piercing, slashing, or bleed damage to caster',
          'save'        => 'Will',
          'eligible_caster_note' => 'Caster must be able to bleed.',
          'description' => '2d6 persistent bleed on attacker (Will save).',
          'heightened_scaling' => ['+2' => '+2d6 persistent bleed'],
        ],

        // Pummeling Rubble — primal tradition
        [
          'id'          => 'pummeling-rubble',
          'name'        => 'Pummeling Rubble',
          'level'       => 1,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '15-foot cone',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Earth', 'Evocation', 'Primal'],
          'save'        => 'Reflex',
          'description' => '2d4 bludgeoning cone; failure = pushed 5 ft, crit failure = pushed 10 ft.',
          'heightened_scaling' => ['+1' => '+2d4 bludgeoning'],
        ],

        // Vomit Swarm — primal tradition
        [
          'id'          => 'vomit-swarm',
          'name'        => 'Vomit Swarm',
          'level'       => 1,
          'school'      => 'Conjuration',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '30-foot cone',
          'traditions'  => ['arcane', 'occult', 'primal'],
          'traits'      => ['Conjuration', 'Primal'],
          'save'        => 'Reflex (basic)',
          'description' => '2d8 piercing; fail/crit-fail = Sickened 1.',
          'sickened_on_fail' => TRUE,
          'heightened_scaling' => ['+1' => '+1d8 piercing'],
        ],

        // Goblin Pox — primal tradition
        [
          'id'          => 'goblin-pox',
          'name'        => 'Goblin Pox',
          'level'       => 1,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => 'touch',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Disease', 'Necromancy', 'Primal'],
          'save'        => 'Fortitude',
          'description' => 'Disease touch. Fail: Sickened 1 for 1 round. Crit Fail: Sickened 2 + Slowed 1 for 1 minute.',
        ],

      ], // end primal 1st

      '2nd' => [

        // Heat Metal — primal tradition
        [
          'id'          => 'heat-metal',
          'name'        => 'Heat Metal',
          'level'       => 2,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '30 feet',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Evocation', 'Fire', 'Primal'],
          'save'        => 'Reflex',
          'description' => 'Superheat metal. 4d6 fire + 2d4 persistent fire (Reflex save) for worn/carried items or metal creatures. Release escape available. See arcane entry for full detail.',
          'heightened_scaling' => ['+1' => '+2d6 fire + +1d4 persistent fire'],
        ],

        // Summon Elemental — primal tradition
        [
          'id'          => 'summon-elemental',
          'name'        => 'Summon Elemental',
          'level'       => 2,
          'school'      => 'Conjuration',
          'cast'        => '3 actions',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => '30 feet',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Conjuration', 'Primal', 'Summoning'],
          'description' => 'Summon an elemental of level = spell rank − 1.',
        ],

      ], // end primal 2nd

      '3rd' => [

        // Mad Monkeys — primal tradition
        [
          'id'          => 'mad-monkeys',
          'name'        => 'Mad Monkeys',
          'level'       => 3,
          'school'      => 'Conjuration',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '10-foot burst',
          'duration'    => 'sustained up to 1 minute',
          'traditions'  => ['occult', 'primal'],
          'traits'      => ['Conjuration', 'Primal'],
          'description' => 'Monkey swarm; mode fixed at cast. See arcane entry for full mode definitions.',
          'mode_is_fixed_at_cast' => TRUE,
          'calm_emotions_overlay' => TRUE,
          'modes'       => ['flagrant_burglary', 'raucous_din', 'tumultuous_gymnastics'],
        ],

        // Howling Blizzard — primal tradition
        [
          'id'          => 'howling-blizzard',
          'name'        => 'Howling Blizzard',
          'level'       => 3,
          'school'      => 'Evocation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'area'        => '30-foot cone',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Cold', 'Evocation', 'Primal', 'Water'],
          'save'        => 'Reflex',
          'description' => '5d8 cold in 30-foot cone; failure = slowed 1 until end of next turn.',
          'heightened_scaling' => ['+1' => '+2d8 cold'],
        ],

      ], // end primal 3rd

      '4th' => [

        // Shape Stone — primal tradition
        [
          'id'          => 'shape-stone',
          'name'        => 'Shape Stone',
          'level'       => 4,
          'school'      => 'Transmutation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => 'touch',
          'duration'    => 'permanent',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Earth', 'Primal', 'Transmutation'],
          'description' => 'Reshape up to 10 cubic feet of stone. Creatures inside must Reflex save or be Grabbed.',
        ],

      ], // end primal 4th

      '5th' => [

        // Pillars of Sand — primal tradition
        [
          'id'          => 'pillars-of-sand',
          'name'        => 'Pillars of Sand',
          'level'       => 5,
          'school'      => 'Conjuration',
          'cast'        => '3 actions',
          'components'  => ['Material', 'Somatic', 'Verbal'],
          'range'       => '60 feet',
          'duration'    => '1 minute',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Conjuration', 'Earth', 'Primal'],
          'description' => 'Conjure up to 4 sand pillars (5-ft wide, 20-ft tall); creatures in squares are pushed adjacent.',
        ],

        // Mantle of the Magma Heart (Primal only — APG)
        [
          'id'          => 'mantle-of-the-magma-heart',
          'name'        => 'Mantle of the Magma Heart',
          'level'       => 5,
          'school'      => 'Transmutation',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'duration'    => '1 minute',
          'traditions'  => ['primal'],
          'traits'      => ['Fire', 'Primal', 'Transmutation'],
          'description' => 'You take on traits of living magma. You gain fire resistance 10, your unarmed strikes deal an additional 2d6 fire damage, and any creature that hits you with an unarmed or natural attack takes 2d6 fire damage. On a critical success at cast time, the resistance becomes 15.',
        ],

      ], // end primal 5th

      '8th' => [

        // Horrid Wilting — primal tradition
        [
          'id'          => 'horrid-wilting',
          'name'        => 'Horrid Wilting',
          'level'       => 8,
          'school'      => 'Necromancy',
          'cast'        => '2 actions',
          'components'  => ['Somatic', 'Verbal'],
          'range'       => '500 feet',
          'area'        => '60-foot burst',
          'traditions'  => ['arcane', 'primal'],
          'traits'      => ['Necromancy', 'Negative', 'Primal'],
          'save'        => 'Fortitude',
          'description' => '10d10 negative in 60-foot burst; basic Fortitude. Plants and water-based creatures take double damage.',
        ],

      ], // end primal 8th

    ], // end primal

  ];

  // =========================================================================
  // Secrets of Magic — spell additions
  // =========================================================================

  /**
   * SOM spells: new spells from Secrets of Magic, organised by tradition.
   * Structure mirrors APG_SPELLS.
   */
  public const SOM_SPELLS = [

    // ── Arcane ────────────────────────────────────────────────────────────
    'arcane' => [

      'cantrips' => [
        ['id' => 'spellstrike-cantrip', 'name' => 'Guidance (SoM)', 'level' => 0, 'school' => 'Divination', 'cast' => '1 action',
          'traditions' => ['arcane', 'divine', 'occult', 'primal'], 'traits' => ['Cantrip', 'Divination'],
          'description' => 'You ask for divine or arcane guidance. The target gains a +1 status bonus to one skill check before the start of your next turn.'],
        ['id' => 'volt-charge', 'name' => 'Volt Charge', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions',
          'range' => 'touch', 'traditions' => ['arcane'], 'traits' => ['Attack', 'Cantrip', 'Electricity', 'Evocation'],
          'description' => 'You gather electricity and release it with a touch. Make a melee spell attack. On a hit the target takes 1d4 electricity damage; on a critical hit the target is flat-footed until the end of its next turn.'],
      ],

      '1st' => [
        ['id' => 'thunderstrike', 'name' => 'Thunderstrike', 'level' => 1, 'school' => 'Evocation', 'cast' => '2 actions',
          'range' => '120 feet', 'traditions' => ['arcane', 'primal'], 'save' => 'basic Reflex',
          'traits' => ['Electricity', 'Evocation', 'Sonic'],
          'description' => 'You call down a bolt of lightning followed by a peal of thunder, dealing 1d12 electricity damage and 1d4 sonic damage (basic Reflex). Heightened (+1): 1d12 electricity + 1d4 sonic per level.'],
        ['id' => 'shockwave', 'name' => 'Shockwave', 'level' => 1, 'school' => 'Evocation', 'cast' => '2 actions',
          'area' => '15-foot cone', 'traditions' => ['arcane', 'primal'], 'save' => 'basic Fortitude',
          'traits' => ['Earth', 'Evocation'],
          'description' => 'A wave of force ripples outward. Creatures in the cone take 2d6 bludgeoning damage (basic Fortitude) and are pushed 5 feet on a critical failure.'],
      ],

      '2nd' => [
        ['id' => 'runic-weapon', 'name' => 'Runic Weapon', 'level' => 2, 'school' => 'Transmutation', 'cast' => '1 action',
          'range' => 'touch', 'duration' => '1 minute', 'traditions' => ['arcane'],
          'traits' => ['Transmutation'],
          'description' => 'You etch a temporary weapon rune onto a weapon. The weapon gains a +1 weapon potency bonus (or increases by 1 if it already has one, max +3) for the duration.'],
        ['id' => 'runic-body', 'name' => 'Runic Body', 'level' => 2, 'school' => 'Transmutation', 'cast' => '2 actions',
          'duration' => '1 minute', 'traditions' => ['arcane'],
          'traits' => ['Transmutation'],
          'description' => 'Arcane runes flare across your body. Gain a +2 status bonus to attack rolls and deal an extra 1d4 force damage with Strikes for the duration.'],
      ],

    ],

    // ── Occult ────────────────────────────────────────────────────────────
    'occult' => [

      'cantrips' => [
        ['id' => 'haunting-hymn', 'name' => 'Haunting Hymn', 'level' => 0, 'school' => 'Evocation', 'cast' => '2 actions',
          'area' => '30-foot cone', 'traditions' => ['occult'], 'save' => 'basic Fortitude',
          'traits' => ['Auditory', 'Cantrip', 'Evocation', 'Sonic'],
          'description' => 'You send out a discordant screech. Creatures in the cone take 1d4 sonic damage (basic Fortitude).'],
      ],

      '1st' => [
        ['id' => 'spirit-link', 'name' => 'Spirit Link', 'level' => 1, 'school' => 'Necromancy', 'cast' => '1 action',
          'range' => '30 feet', 'duration' => '1 minute', 'traditions' => ['divine', 'occult'],
          'traits' => ['Healing', 'Necromancy'],
          'description' => 'You create a spiritual link between yourself and another creature. Each time you take damage, the target heals an equal amount (up to the spell\'s level * 2 per round).'],
      ],

    ],

    // ── Primal ────────────────────────────────────────────────────────────
    'primal' => [

      '1st' => [
        ['id' => 'pass-without-trace', 'name' => 'Pass Without Trace', 'level' => 1, 'school' => 'Abjuration', 'cast' => '1 minute',
          'duration' => '1 hour', 'traditions' => ['primal'],
          'traits' => ['Abjuration'],
          'description' => 'The target leaves no tracks and gains a +4 status bonus to Survival checks made to Cover Tracks and Stealth checks to avoid being tracked.'],
        ['id' => 'false-life', 'name' => 'False Life', 'level' => 1, 'school' => 'Necromancy', 'cast' => '1 minute',
          'duration' => '8 hours', 'traditions' => ['arcane', 'occult'],
          'traits' => ['Necromancy'],
          'description' => 'You animate an undead shell of false life energy. Gain 6 temporary HP (or 3 × spell rank when heightened).'],
      ],

    ],

  ];

  private readonly FocusSpellRuntimeService $focusRuntime;

  public const ARCHIVES_OF_NETHYS_SPELLS_URL = 'https://2e.aonprd.com/Spells.aspx';

  public const ARCHIVES_OF_NETHYS_RITUALS_URL = 'https://2e.aonprd.com/Rituals.aspx';

  public const ARCHIVES_OF_NETHYS_SEARCH_URL = 'https://2e.aonprd.com/Search.aspx';

  public const ARCHIVES_OF_NETHYS_ELASTICSEARCH_URL = 'https://elasticsearch.aonprd.com/aon/_search';

  // -----------------------------------------------------------------------
  // Constants
  // -----------------------------------------------------------------------

  const TRADITIONS = ['arcane', 'divine', 'occult', 'primal'];

  const SPELL_SCHOOLS = [
    'abjuration',
    'conjuration',
    'divination',
    'enchantment',
    'evocation',
    'illusion',
    'necromancy',
    'transmutation',
  ];

  const SPELL_COMPONENTS = ['material', 'somatic', 'verbal', 'focus'];

  const SAVE_TYPES = ['fortitude', 'reflex', 'will', 'basic_fortitude', 'basic_reflex', 'basic_will'];

  const CAST_ACTION_TYPES = [
    '1_action',   // 1 action
    '2_actions',  // 2 actions
    '3_actions',  // 3 actions
    'reaction',   // reaction
    'free_action',// free action
    '1_action_to_2_actions',
    '1_action_to_3_actions',
    '1_action_or_more',
    'one_minute', // 1 minute (exploration)
    'ten_minutes',// 10 minutes (exploration)
    'one_hour',   // 1 hour (exploration)
    'one_day',    // 1 day (downtime)
  ];

  const RARITY_LEVELS = ['common', 'uncommon', 'rare', 'unique'];

  /** Hard cap for Focus Pool (PF2e Core p. 300). */
  const FOCUS_POOL_MAX = 3;

  /**
   * Essence classification types (PF2e Core ch07).
   * Used for resistances, immunities, and lore classification.
   */
  const ESSENCE_TYPES = ['mental', 'vital', 'material', 'spiritual'];

  /**
   * Cast-time values that require the Exploration trait (cannot be used in encounters).
   */
  const EXPLORATION_CAST_TIMES = ['one_minute', 'ten_minutes', 'one_hour'];

  // -----------------------------------------------------------------------
  // Spell registry
  // -----------------------------------------------------------------------

  /**
   * Compatibility in-process spell registry used only by explicit import helpers.
   *
   * @var array<string, array>
   */
  protected array $spells = [];

  /**
   * Cached normalized spell records loaded from the DB registry.
   *
   * @var array<string, array>|null
   */
  protected ?array $registryCatalog = NULL;

  /**
   * Optional live content registry database connection.
   */
  protected ?Connection $database = NULL;

  /**
   * Optional HTTP client used for external Archives of Nethys lookup.
   */
  protected ?ClientInterface $httpClient = NULL;

  public function __construct(
    ?Connection $database = NULL,
    ?ClientInterface $http_client = NULL,
    ?FocusSpellRuntimeService $focus_runtime = NULL
  ) {
    $this->database = $database;
    $this->httpClient = $http_client;
    $this->focusRuntime = $focus_runtime
      ?? new FocusSpellRuntimeService();
  }

  // -----------------------------------------------------------------------
  // Public API
  // -----------------------------------------------------------------------

  /**
   * Look up a spell by ID.
   */
  public function getSpell(string $spell_id): ?array {
    $catalog = $this->getRegistryCatalog();
    $requested_id = $this->normalizeSpellId($spell_id);
    $candidate_ids = array_values(array_unique(array_filter([
      trim($spell_id),
      $requested_id,
      str_replace('-', '_', $requested_id),
    ])));

    foreach ($candidate_ids as $candidate_id) {
      if (isset($catalog[$candidate_id])) {
        return $this->normalizeSpellRecord($catalog[$candidate_id], $requested_id);
      }
    }

    return NULL;
  }

  /**
   * Whether a spell definition lacks a canonical runtime consumer.
   */
  public function requiresGmAdjudication(array $spell): bool {
    foreach ((array) ($spell['mutations'] ?? []) as $mutation) {
      if (is_array($mutation)
        && strtolower((string) ($mutation['kind'] ?? ''))
          === 'gm_adjudication') {
        return FALSE;
      }
    }
    foreach ([
      'mutations',
      'reaction',
      'metamagic',
      'repeat_action',
      'sustain_trigger',
      'effect_handler',
      'handler',
    ] as $mechanic) {
      $value = $spell[$mechanic] ?? NULL;
      if ((is_array($value) && $value !== [])
        || (is_string($value) && trim($value) !== '')) {
        return FALSE;
      }
    }
    $conditions = array_values(array_filter(
      array_map(
        'strtolower',
        array_map('strval', (array) ($spell['conditions_caused'] ?? []))
      ),
      static fn(string $condition): bool =>
        $condition !== '' && $condition !== 'none'
    ));
    if ($conditions !== []
      && (
        !empty($spell['requires_attack_roll'])
        || !in_array(
          strtolower(trim((string) (
            $spell['save_type'] ?? $spell['save'] ?? 'none'
          ))),
          ['', 'none'],
          TRUE
        )
      )) {
      return FALSE;
    }
    foreach ((array) ($spell['damage'] ?? []) as $damage) {
      if (is_array($damage)
        && trim((string) ($damage['formula'] ?? '')) !== ''
        && strtolower(trim((string) ($damage['formula'] ?? '')))
          !== 'none') {
        return FALSE;
      }
    }
    if (is_array($spell['healing'] ?? NULL)
      && $spell['healing'] !== []) {
      return FALSE;
    }
    if (is_scalar($spell['healing'] ?? NULL)
      && trim((string) $spell['healing']) !== ''
      && strtolower(trim((string) $spell['healing'])) !== 'none') {
      return FALSE;
    }
    $normalized_id = strtolower(str_replace(
      '-',
      '_',
      trim((string) ($spell['id'] ?? ''))
    ));
    return !in_array($normalized_id, [
      'mage_armor',
    ], TRUE);
  }

  /**
   * List canonical spell records by tradition, rank, and rarity.
   *
   * @return array<int, array<string, mixed>>
   *   Consumer-ready spell rows.
   */
  public function getSpellsByTradition(string $tradition, int $level = 0, string $rarity = 'common'): array {
    $tradition = strtolower(trim($tradition));
    $rarity = strtolower(trim($rarity));
    $spells = [];

    foreach ($this->getRegistryCatalog() as $spell) {
      if (!is_array($spell)) {
        continue;
      }

      $spell_id = trim((string) ($spell['id'] ?? ''));
      if ($spell_id === '' || isset($spells[$spell_id])) {
        continue;
      }

      $rank = isset($spell['rank']) ? (int) $spell['rank'] : (int) ($spell['level'] ?? 0);
      if ($rank !== $level) {
        continue;
      }

      $traditions = array_values(array_filter(array_map(static function ($value): string {
        return strtolower(trim((string) $value));
      }, is_array($spell['traditions'] ?? NULL) ? $spell['traditions'] : [])));
      if ($tradition !== '' && !in_array($tradition, $traditions, TRUE)) {
        continue;
      }

      $spell_rarity = strtolower(trim((string) ($spell['rarity'] ?? 'common'))) ?: 'common';
      if ($rarity !== 'all' && $spell_rarity !== $rarity) {
        continue;
      }

      $spells[$spell_id] = $spell;
    }

    uasort($spells, static function (array $left, array $right): int {
      return strcasecmp((string) ($left['name'] ?? ''), (string) ($right['name'] ?? ''));
    });

    return array_values($spells);
  }

  /**
   * Build an Archives of Nethys lookup payload for a spell missing locally.
   *
   * @param string $spell_id
   *   The requested spell ID or name.
   *
   * @return array<string, mixed>
   *   Provider metadata and lookup URLs.
   */
  public function buildArchivesOfNethysLookup(string $spell_id): array {
    $requested_id = trim($spell_id);
    $query = trim(str_replace(['_', '-'], ' ', $requested_id));
    if ($query === '') {
      $query = 'spell';
    }

    $lookup = [
      'provider' => 'archives_of_nethys',
      'provider_label' => 'Archives of Nethys',
      'query' => $query,
      'spells_url' => self::ARCHIVES_OF_NETHYS_SPELLS_URL,
      'rituals_url' => self::ARCHIVES_OF_NETHYS_RITUALS_URL,
      'search_url' => self::ARCHIVES_OF_NETHYS_SEARCH_URL . '?Query=' . rawurlencode($query),
    ];

    return array_merge($lookup, $this->searchArchivesOfNethys($query));
  }

  /**
   * Query Archives of Nethys search for a direct match when possible.
   *
   * @param string $query
   *   Human-readable spell query.
   *
   * @return array<string, mixed>
   *   Direct match metadata when available, otherwise an empty array or error
   *   status details.
   */
  protected function searchArchivesOfNethys(string $query): array {
    if ($this->httpClient === NULL || $query === '') {
      return [];
    }

    try {
      $response = $this->httpClient->request('POST', self::ARCHIVES_OF_NETHYS_ELASTICSEARCH_URL, [
        'headers' => ['Content-Type' => 'application/json'],
        'body' => json_encode([
          'query' => [
            'multi_match' => [
              'query' => $query,
              'fields' => ['name^3', 'title^3', 'content'],
            ],
          ],
          'size' => 5,
        ], JSON_UNESCAPED_SLASHES),
        'timeout' => 5,
      ]);
    }
    catch (\Exception $e) {
      return [
        'lookup_status' => 'search_error',
        'lookup_error' => $e->getMessage(),
      ];
    }

    $payload = json_decode((string) $response->getBody(), TRUE);
    if (!is_array($payload)) {
      return [
        'lookup_status' => 'invalid_search_response',
      ];
    }

    $hits = $payload['hits']['hits'] ?? [];
    if (!is_array($hits) || $hits === []) {
      return [
        'lookup_status' => 'no_match',
      ];
    }

    $normalized_query = $this->normalizeArchivesOfNethysSearchName($query);
    $selected_hit = NULL;
    foreach ($hits as $candidate) {
      $source = $candidate['_source'] ?? NULL;
      if (!is_array($source) || empty($source['url'])) {
        continue;
      }
      if ($this->normalizeArchivesOfNethysSearchName((string) ($source['name'] ?? '')) === $normalized_query) {
        $selected_hit = $source;
        break;
      }
    }

    if ($selected_hit === NULL) {
      $selected_hit = $hits[0]['_source'] ?? NULL;
    }

    $hit = $selected_hit;
    if (!is_array($hit) || empty($hit['url'])) {
      return [
        'lookup_status' => 'no_match',
      ];
    }

    $direct_url = (string) $hit['url'];
    if (str_starts_with($direct_url, '/')) {
      $direct_url = 'https://2e.aonprd.com' . $direct_url;
    }

    return [
      'lookup_status' => 'matched',
      'matched_name' => (string) ($hit['name'] ?? $query),
      'matched_type' => (string) ($hit['type'] ?? ''),
      'matched_category' => (string) ($hit['category'] ?? ''),
      'direct_url' => $direct_url,
    ];
  }

  /**
   * Normalize AoN search names for exact-match comparison.
   */
  protected function normalizeArchivesOfNethysSearchName(string $value): string {
    $value = strtolower(trim($value));
    $value = str_replace(['’', '\''], '', $value);
    $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '';
    return trim($value);
  }

  /**
   * List all spells, optionally filtered.
   *
   * @param array $filters
   *   Supported keys:
   *     - tradition (string): one of self::TRADITIONS
   *     - school (string): one of self::SPELL_SCHOOLS
   *     - rank (int): 0–10
   *     - is_cantrip (bool)
   *     - spell_type (string): spell|cantrip|focus|ritual
   *     - rarity (string): one of self::RARITY_LEVELS
   */
  public function getSpells(array $filters = []): array {
    $result = $this->getRegistryCatalog();

    if (isset($filters['tradition'])) {
      $t = strtolower($filters['tradition']);
      $result = array_filter($result, fn($s) => in_array($t, $s['traditions'] ?? [], TRUE));
    }
    if (isset($filters['school'])) {
      $sch = strtolower($filters['school']);
      $result = array_filter($result, fn($s) => ($s['school'] ?? '') === $sch);
    }
    if (isset($filters['rank'])) {
      $r = (int) $filters['rank'];
      $result = array_filter($result, fn($s) => (int) ($s['rank'] ?? 0) === $r);
    }
    if (isset($filters['is_cantrip'])) {
      $ic = (bool) $filters['is_cantrip'];
      $result = array_filter($result, fn($s) => !empty($s['is_cantrip']) === $ic);
    }
    if (isset($filters['spell_type'])) {
      $spell_type = strtolower((string) $filters['spell_type']);
      $result = array_filter($result, fn($s) => strtolower((string) ($s['spell_type'] ?? 'spell')) === $spell_type);
    }
    if (isset($filters['rarity'])) {
      $rar = strtolower($filters['rarity']);
      $result = array_filter($result, fn($s) => ($s['rarity'] ?? 'common') === $rar);
    }

    $deduped = [];
    foreach ($result as $spell) {
      if (!is_array($spell) || empty($spell['id'])) {
        continue;
      }
      $deduped[$this->normalizeSpellId((string) $spell['id'])] = $this->normalizeSpellRecord($spell);
    }

    return array_values($deduped);
  }

  /**
   * Register a spell into the in-memory catalog.
   */
  public function addSpell(array $spell_data): void {
    $id = $spell_data['id'] ?? NULL;
    if (!$id) {
      throw new \InvalidArgumentException('Spell data must have an "id" field.');
    }
    $normalized = $this->normalizeSpellRecord($spell_data);
    $this->spells[$normalized['id']] = $normalized;
    $this->spells[str_replace('-', '_', $normalized['id'])] = $normalized;
  }

  /**
   * Bulk-load spells from a JSON file.
   *
   * JSON format: array of spell objects, each matching the spell data model.
   */
  public function loadFromJson(string $file_path): int {
    if (!file_exists($file_path)) {
      throw new \RuntimeException("Spell JSON file not found: {$file_path}");
    }
    $raw  = file_get_contents($file_path);
    $data = json_decode($raw, TRUE);
    if (!is_array($data)) {
      throw new \RuntimeException("Invalid JSON in {$file_path}");
    }
    return $this->ingestSpellDataset($data);
  }

  /**
   * Normalize spell IDs between underscore and hyphen variants.
   */
  protected function normalizeSpellId(string $spell_id): string {
    return strtolower(str_replace('_', '-', trim($spell_id)));
  }

  /**
   * Load the bundled intermediary spell catalog when present.
   *
   * @deprecated Runtime spell-definition reads must come from the DB registry.
   *   This helper remains only for explicit compatibility utilities/tests.
   */
  protected function loadBundledCatalog(): void {
    $bundled_path = dirname(__DIR__, 2) . '/content/intermediary/core_rulebook_spells_intermediary.json';
    if (!is_file($bundled_path)) {
      return;
    }

    try {
      $this->loadFromJson($bundled_path);
    }
    catch (\Throwable) {
      // Keep the representative sample available if the full catalog can't load.
    }
  }

  /**
   * Overlay live registry-backed spell records into the compatibility cache.
   *
   * @deprecated Runtime spell-definition reads must come from the DB registry.
   *   This helper remains only for explicit compatibility utilities/tests.
   */
  protected function loadRegistryCatalog(): void {
    foreach ($this->fetchRegistrySpellRows() as $row) {
      $spell = $this->buildRegistrySpellRecord($row);
      if ($spell === NULL) {
        continue;
      }

      $normalized = $this->normalizeSpellRecord($spell);
      $this->spells[$normalized['id']] = $normalized;
      $this->spells[str_replace('-', '_', $normalized['id'])] = $normalized;
    }
  }

  /**
   * Ingest supported spell dataset shapes into the in-memory registry.
   */
  protected function ingestSpellDataset(array $data): int {
    $count = 0;

    if (isset($data['records']) && is_array($data['records'])) {
      foreach ($data['records'] as $record) {
        if (!is_array($record) || ($record['content_type'] ?? '') !== 'spell') {
          continue;
        }

        $spell = is_array($record['schema_data'] ?? NULL) ? $record['schema_data'] : [];
        if (empty($spell['id']) && !empty($record['content_id'])) {
          $spell['id'] = $record['content_id'];
        }
        if (empty($spell['name']) && !empty($record['name'])) {
          $spell['name'] = $record['name'];
        }
        if (!isset($spell['rarity']) && !empty($record['rarity'])) {
          $spell['rarity'] = $record['rarity'];
        }
        if ((!isset($spell['traits']) || !is_array($spell['traits'])) && !empty($record['tags']) && is_array($record['tags'])) {
          $spell['traits'] = $record['tags'];
        }

        if (!empty($spell['id'])) {
          $normalized = $this->normalizeSpellRecord($spell);
          $this->spells[$normalized['id']] = $normalized;
          $this->spells[str_replace('-', '_', $normalized['id'])] = $normalized;
          $count++;
        }
      }

      return $count;
    }

    foreach ($data as $spell) {
      if (!is_array($spell) || empty($spell['id'])) {
        continue;
      }

      $normalized = $this->normalizeSpellRecord($spell);
      $this->spells[$normalized['id']] = $normalized;
      $this->spells[str_replace('-', '_', $normalized['id'])] = $normalized;
      $count++;
    }

    return $count;
  }

  /**
   * Normalize spell records to the API shape expected by tooltip consumers.
   *
   * @param array<string, mixed> $spell_data
   *   Raw spell data.
   * @param string|null $requested_id
   *   Optional originally requested ID.
   *
   * @return array<string, mixed>
   *   Normalized spell data.
   */
  protected function normalizeSpellRecord(array $spell_data, ?string $requested_id = NULL): array {
    $normalized = $spell_data;
    $normalized_id = $this->normalizeSpellId((string) ($spell_data['id'] ?? $requested_id ?? ''));
    $rank = isset($spell_data['rank']) ? (int) $spell_data['rank'] : (int) ($spell_data['level'] ?? 0);
    $description = trim((string) ($spell_data['description'] ?? ''));

    $normalized['id'] = $normalized_id;
    $normalized['rank'] = $rank;
    $normalized['level'] = $rank;
    $normalized['is_cantrip'] = !empty($spell_data['is_cantrip']) || $rank === 0;
    $normalized['description_source'] = $this->hasCompleteSpellDescription($description)
      ? 'description'
      : (!empty($spell_data['description_snippet']) ? 'description_snippet' : 'fallback');

    if (!empty($spell_data['school'])) {
      $normalized['school'] = strtolower((string) $spell_data['school']);
    }
    if (!empty($spell_data['cast_actions'])) {
      $normalized['cast_actions'] = $this->normalizeCastActions((string) $spell_data['cast_actions']);
    }
    elseif (!empty($spell_data['cast'])) {
      $normalized['cast_actions'] = $this->normalizeCastActions((string) $spell_data['cast']);
    }
    if (!empty($normalized['save_type'])) {
      $normalized['save_type'] = self::normalizeSaveType((string) $normalized['save_type']);
    }
    elseif (!empty($spell_data['save'])) {
      $normalized['save_type'] = self::normalizeSaveType((string) $spell_data['save']);
    }
    if (!isset($normalized['traditions']) && isset($spell_data['traditions']) && is_array($spell_data['traditions'])) {
      $normalized['traditions'] = $spell_data['traditions'];
    }

    return $normalized;
  }

  /**
   * Appends degree-of-success outcomes when the narrative text omits them.
   */
  protected function appendSpellOutcomeSummary(string $description, array $spell_data, string $fallback_name = ''): string {
    $description = trim($description);
    if ($description === '' && $fallback_name !== '') {
      $description = $fallback_name;
    }

    $outcomes = $spell_data['effects']['outcomes'] ?? [];
    if (!is_array($outcomes) || $outcomes === []) {
      return $description;
    }

    $ordered_labels = ['Critical Success', 'Success', 'Failure', 'Critical Failure'];
    $summary_parts = [];
    foreach ($ordered_labels as $label) {
      $text = trim((string) ($outcomes[$label] ?? ''));
      if ($text !== '') {
        if (stripos($description, $label . ':') !== FALSE) {
          return $description;
        }
        $summary_parts[] = $label . ': ' . $text;
      }
      unset($outcomes[$label]);
    }
    foreach ($outcomes as $label => $text) {
      $label = trim((string) $label);
      $text = trim((string) $text);
      if ($label === '' || $text === '') {
        continue;
      }
      if (stripos($description, $label . ':') !== FALSE) {
        return $description;
      }
      $summary_parts[] = $label . ': ' . $text;
    }

    if ($summary_parts === []) {
      return $description;
    }

    return trim($description . ' ' . implode(' ', $summary_parts));
  }

  /**
   * Heuristically determines whether a stored description reads as complete text.
   */
  protected function hasCompleteSpellDescription(string $description): bool {
    $description = trim($description);
    if ($description === '') {
      return FALSE;
    }

    if (preg_match('/[.!?][\'")\]]?$/u', $description)) {
      return TRUE;
    }

    return mb_strlen($description) >= 160;
  }

  /**
   * Normalize raw save-type labels into canonical tokens.
   */
  public static function normalizeSaveType(?string $value): ?string {
    if ($value === NULL) {
      return NULL;
    }

    if (in_array(strtolower(trim($value)), ['na', 'none'], TRUE)) {
      return 'none';
    }

    $normalized = strtolower(trim($value));
    if ($normalized === '') {
      return NULL;
    }

    $normalized = str_replace("'", '', $normalized);
    $normalized = preg_replace('/[^a-z0-9]+/', '_', $normalized) ?? '';
    $normalized = trim($normalized, '_');
    $normalized = str_replace('targets_choice', 'choice', $normalized);
    $normalized = str_replace('target_s_choice', 'choice', $normalized);

    return $normalized !== '' ? $normalized : NULL;
  }

  /**
   * Determines whether a save-type token is supported by the spell schema.
   */
  public static function isSupportedSaveType(?string $value): bool {
    if ($value === NULL || $value === '' || $value === 'NA' || $value === 'none') {
      return TRUE;
    }

    $normalized = self::normalizeSaveType($value);
    if ($normalized === NULL) {
      return TRUE;
    }

    if (in_array($normalized, self::SAVE_TYPES, TRUE)) {
      return TRUE;
    }

    return preg_match('/^(basic_)?(fortitude|reflex|will)_or_(fortitude|reflex|will)(?:_choice)?$/', $normalized) === 1;
  }

  /**
   * Convert legacy cast-time strings to the tooltip API format.
   */
  protected function normalizeCastActions(string $value): string {
    $normalized = strtolower(trim($value));
    $normalized = str_replace(
      ['[one-action]', '[two-actions]', '[three-actions]', '[reaction]', '[free-action]'],
      ['1_action', '2_actions', '3_actions', 'reaction', 'free_action'],
      $normalized
    );
    if (str_contains($normalized, '1_action') && str_contains($normalized, '3_actions')) {
      return '1_action_to_3_actions';
    }
    if (str_contains($normalized, '1_action') && str_contains($normalized, '2_actions')) {
      return '1_action_to_2_actions';
    }
    if (str_contains($normalized, '1_action') && str_contains($normalized, 'or_more')) {
      return '1_action_or_more';
    }
    return match ($normalized) {
      '1 action' => '1_action',
      '2 actions' => '2_actions',
      '3 actions' => '3_actions',
      'reaction' => 'reaction',
      'free action' => 'free_action',
      '1 minute' => 'one_minute',
      '10 minutes' => 'ten_minutes',
      '1 hour' => 'one_hour',
      '1 day' => 'one_day',
      default => str_replace([' ', '-'], '_', $normalized),
    };
  }

  /**
   * Fetch live spell rows from the content registry.
   *
   * @return array<int, object>
   *   Registry rows keyed numerically.
   */
  protected function fetchRegistrySpellRows(): array {
    if ($this->database === NULL) {
      throw new \RuntimeException('Spell registry database connection is unavailable.');
    }

    if (!$this->database->schema()->tableExists('dungeoncrawler_content_registry')) {
      throw new \RuntimeException('Spell registry table dungeoncrawler_content_registry is unavailable.');
    }

    $query = $this->database->select('dungeoncrawler_content_registry', 'r')
      ->fields('r', ['content_id', 'name', 'level', 'tags', 'schema_data'])
      ->condition('content_type', 'spell')
      ->condition('r.content_id', '%\_c', 'NOT LIKE');

    if ($this->database->schema()->tableExists('dungeoncrawler_content_definition_quarantine')) {
      $quarantined_ids = $this->database->select('dungeoncrawler_content_definition_quarantine', 'q')
        ->fields('q', ['definition_id'])
        ->condition('family', 'spell')
        ->execute()
        ->fetchCol();
      if ($quarantined_ids !== []) {
        $query->condition('r.content_id', array_values(array_unique(array_map('strval', $quarantined_ids))), 'NOT IN');
      }
    }

    return $query->execute()
      ->fetchAll();
  }

  /**
   * Build a normalized spell record from a content registry row.
   *
   * @param object $row
   *   Registry row with content_id, name, level, tags, and schema_data.
   *
   * @return array<string, mixed>|null
   *   Spell record, or NULL when the row should be skipped.
   */
  protected function buildRegistrySpellRecord(object $row): ?array {
    $schema = json_decode((string) ($row->schema_data ?? ''), TRUE);
    if (!is_array($schema)) {
      return NULL;
    }

    $school = strtolower((string) ($schema['school'] ?? ''));
    if ($school === 'none') {
      $school = '';
    }
    if ($school !== '' && !in_array($school, self::SPELL_SCHOOLS, TRUE)) {
      return NULL;
    }

    $tags = json_decode((string) ($row->tags ?? '[]'), TRUE);
    $traditions = array_values(array_intersect(
      self::TRADITIONS,
      is_array($tags) ? $tags : []
    ));

    $spell = $schema;
    $spell['id'] = (string) ($schema['id'] ?? $row->content_id ?? '');
    $spell['name'] = (string) ($schema['name'] ?? $row->name ?? $spell['id']);
    $spell['rank'] = isset($schema['rank']) ? (int) $schema['rank'] : (int) ($row->level ?? 0);

    if (!isset($spell['traditions']) || !is_array($spell['traditions']) || $spell['traditions'] === []) {
      $spell['traditions'] = $traditions;
    }

    $description = trim((string) ($spell['description'] ?? ''));
    if (!$this->hasCompleteSpellDescription($description) && !empty($schema['description_snippet'])) {
      $spell['description'] = (string) $schema['description_snippet'];
    }
    $spell['description'] = $this->appendSpellOutcomeSummary(
      (string) ($spell['description'] ?? ''),
      $spell,
      (string) ($spell['name'] ?? $row->name ?? '')
    );

    return $spell['id'] !== '' ? $spell : NULL;
  }

  /**
   * Load and cache normalized spell records from the DB registry.
   *
   * @return array<string, array>
   *   Registry-backed spell catalog keyed by normalized spell ID variant.
   */
  protected function getRegistryCatalog(): array {
    if ($this->registryCatalog !== NULL) {
      return $this->registryCatalog;
    }

    $catalog = [];
    $scores = [];
    foreach ($this->fetchRegistrySpellRows() as $row) {
      $spell = $this->buildRegistrySpellRecord($row);
      if ($spell === NULL) {
        continue;
      }

      $normalized = $this->normalizeSpellRecord($spell);
      $score = $this->scoreRegistrySpellRecord((string) ($row->content_id ?? ''), $normalized);
      foreach ([$normalized['id'], str_replace('-', '_', $normalized['id'])] as $key) {
        if (!isset($catalog[$key]) || $score > ($scores[$key] ?? PHP_INT_MIN)) {
          $catalog[$key] = $normalized;
          $scores[$key] = $score;
        }
      }
    }

    if ($catalog === []) {
      throw new \RuntimeException('Spell registry contains no spell records. Import canonical spells into dungeoncrawler_content_registry before using spell APIs.');
    }

    $this->registryCatalog = $catalog;
    return $this->registryCatalog;
  }

  /**
   * Score registry rows so canonical, richer spell rows win dedupe.
   */
  protected function scoreRegistrySpellRecord(string $content_id, array $spell): int {
    $score = 0;

    if (str_contains($content_id, '-')) {
      $score += 100;
    }

    if (($spell['description_source'] ?? '') === 'description') {
      $score += 50;
    }
    elseif (($spell['description_source'] ?? '') === 'description_snippet') {
      $score += 10;
    }

    return $score;
  }

  // -----------------------------------------------------------------------
  // Cantrip auto-heightening
  // -----------------------------------------------------------------------

  /**
   * Compute a cantrip's effective rank.
   *
   * Rule: effective_rank = ceil(character_level / 2).
   * A 1st-level caster casts cantrips as 1st-rank; 5th-level → 3rd-rank; etc.
   *
   * @param int $character_level  1–20.
   *
   * @return int  Effective cantrip rank (1–10).
   */
  public function computeCantripEffectiveRank(int $character_level): int {
    $level = max(1, min(20, $character_level));
    return (int) ceil($level / 2);
  }

  /**
   * Compute a focus spell's effective rank.
   *
   * Same formula as cantrips: effective_rank = ceil(character_level / 2).
   *
   * @param int $character_level  1–20.
   *
   * @return int  Effective focus spell rank (1–10).
   */
  public function computeFocusSpellEffectiveRank(int $character_level): int {
    return $this->focusRuntime->effectiveRank($character_level);
  }

  /**
   * Validate that a spell's cast time is legal in the current phase.
   *
   * Spells with Exploration-trait cast times (1 minute, 10 minutes, 1 hour)
   * cannot be cast during encounters (PF2e Core ch07).
   *
   * @param string $cast_time  One of self::CAST_ACTION_TYPES.
   * @param string $phase      Current game phase: 'encounter', 'exploration', 'downtime'.
   *
   * @return array{valid: bool, error: string|null}
   */
  public function validateCastTimeForPhase(string $cast_time, string $phase): array {
    if ($phase === 'encounter' && in_array($cast_time, self::EXPLORATION_CAST_TIMES, TRUE)) {
      return ['valid' => FALSE, 'error' => "Cast time '{$cast_time}' has the Exploration trait and cannot be used in encounters."];
    }
    return ['valid' => TRUE, 'error' => NULL];
  }

  // -----------------------------------------------------------------------
  // Heightening
  // -----------------------------------------------------------------------

  /**
   * Compute the heightened version of a spell cast at a given rank.
   *
   * Applies two types of heightened entries:
   *   - Specific: "Heightened (4th)" — applies exactly at that rank.
   *   - Cumulative: "Heightened (+2)" — stacks from base rank at each step.
   *
   * Returns the spell array with heightened fields merged into 'effect_text'
   * and a 'heightened_applied' flag describing which entries fired.
   *
   * @param array $spell        Base spell data.
   * @param int   $target_rank  The rank at which the spell is cast.
   *
   * @return array  Spell data with applied heightened effects noted.
   */
  public function computeHeightenedEffect(array $spell, int $target_rank): array {
    $base_rank = (int) ($spell['rank'] ?? 0);
    if ($target_rank <= $base_rank) {
      return array_merge($spell, ['heightened_applied' => [], 'cast_rank' => $target_rank]);
    }

    $heightened_entries = $spell['heightened_entries'] ?? [];
    $applied = [];

    // Phase 1 — specific-rank entries (e.g. "Heightened (4th): ...").
    foreach ($heightened_entries as $entry) {
      $type = $entry['type'] ?? '';
      if ($type === 'specific') {
        $at_rank = (int) ($entry['rank'] ?? 0);
        if ($at_rank <= $target_rank) {
          $applied[] = $entry;
          // Merge modified_fields into the spell (shallow override).
          if (!empty($entry['modified_fields'])) {
            $spell = array_merge($spell, $entry['modified_fields']);
          }
          if (!empty($entry['additional_text'])) {
            $spell['effect_text'] = ($spell['effect_text'] ?? '') . ' ' . $entry['additional_text'];
          }
        }
      }
    }

    // Phase 2 — cumulative entries (e.g. "Heightened (+2): ...").
    foreach ($heightened_entries as $entry) {
      $type = $entry['type'] ?? '';
      if ($type === 'cumulative') {
        $step = (int) ($entry['rank_delta'] ?? 2);
        if ($step < 1) {
          continue;
        }
        $steps_fired = (int) floor(($target_rank - $base_rank) / $step);
        for ($i = 1; $i <= $steps_fired; $i++) {
          $applied[] = array_merge($entry, ['step_index' => $i]);
          if (!empty($entry['additional_text'])) {
            $spell['effect_text'] = ($spell['effect_text'] ?? '') . ' ' . $entry['additional_text'];
          }
        }
      }
    }

    return array_merge($spell, ['heightened_applied' => $applied, 'cast_rank' => $target_rank]);
  }

  // -----------------------------------------------------------------------
  // Spontaneous / signature spells
  // -----------------------------------------------------------------------

  /**
   * Check whether a spontaneous caster may heighten a given spell to target_rank.
   *
   * Rules:
   *   - Prepared casters may always heighten (into a higher slot).
   *   - Spontaneous casters may heighten ONLY if:
   *       (a) They have the spell in their repertoire at target_rank, OR
   *       (b) The spell is a signature spell (can be heightened to any rank the
   *           caster has slots for, even if not individually known at that rank).
   *
   * @param array  $char_state   Character state (includes casting_type, repertoire, signature_spells).
   * @param string $spell_id     Spell being heightened.
   * @param int    $target_rank  Rank to heighten to.
   *
   * @return array{can_heighten: bool, reason: string}
   */
  public function canHeightenSpontaneous(array $char_state, string $spell_id, int $target_rank): array {
    $casting_type = $char_state['casting_type'] ?? ($char_state['stats']['casting_type'] ?? 'spontaneous');
    if ($casting_type !== 'spontaneous') {
      return ['can_heighten' => TRUE, 'reason' => 'Prepared casters may always heighten into a higher slot.'];
    }

    // Check signature spells.
    $signature_spells = $char_state['signature_spells'] ?? ($char_state['state']['signature_spells'] ?? []);
    if (in_array($spell_id, $signature_spells, TRUE)) {
      return ['can_heighten' => TRUE, 'reason' => 'Signature spell may be spontaneously heightened to any available rank.'];
    }

    // Check spell repertoire at target_rank.
    $repertoire = $char_state['spell_repertoire'] ?? ($char_state['state']['spell_repertoire'] ?? []);
    $key = (string) $target_rank;
    $spells_at_rank = $repertoire[$key] ?? [];
    if (in_array($spell_id, $spells_at_rank, TRUE)) {
      return ['can_heighten' => TRUE, 'reason' => 'Spell is known at the target rank.'];
    }

    return [
      'can_heighten' => FALSE,
      'reason' => "Spontaneous casters cannot heighten '{$spell_id}' to rank {$target_rank} without knowing it at that rank (or making it a signature spell).",
    ];
  }

  // -----------------------------------------------------------------------
  // Innate spells
  // -----------------------------------------------------------------------

  /**
   * Check whether an innate non-cantrip spell can be used today.
   *
   * Innate non-cantrips: once per day; refresh at daily prep.
   * Innate cantrips: unlimited use (always returns TRUE).
   *
   * @param array  $entity_state  Character/entity state array.
   * @param string $spell_id      Spell being checked.
   *
   * @return array{can_use: bool, reason: string}
   */
  public function validateInnateSpellUse(array $entity_state, string $spell_id): array {
    $innate_spells = $entity_state['innate_spells'] ?? [];
    $spell_def = $innate_spells[$spell_id] ?? NULL;
    if (!$spell_def) {
      return ['can_use' => FALSE, 'reason' => "No innate spell '{$spell_id}' on this character."];
    }
    $is_cantrip = !empty($spell_def['is_cantrip']);
    if ($is_cantrip) {
      return ['can_use' => TRUE, 'reason' => 'Innate cantrips are unlimited.'];
    }
    $used = (bool) ($spell_def['used_today'] ?? FALSE);
    if ($used) {
      return ['can_use' => FALSE, 'reason' => "Innate spell '{$spell_id}' already used today; refreshes at daily preparation."];
    }
    return ['can_use' => TRUE, 'reason' => ''];
  }

  /**
   * Mark an innate spell as used today.
   *
   * @param array  $entity_state  Modified by reference.
   * @param string $spell_id      Spell to mark used.
   */
  public function markInnateSpellUsed(array &$entity_state, string $spell_id): void {
    if (isset($entity_state['innate_spells'][$spell_id])) {
      $entity_state['innate_spells'][$spell_id]['used_today'] = TRUE;
    }
  }

  /**
   * Reset all innate spell daily-use flags (call at daily preparation).
   *
   * @param array $entity_state  Modified by reference.
   */
  public function resetInnateSpells(array &$entity_state): void {
    // Avoid ?? [] in the foreach expression — using a null-coalescing expression
    // as the iterable causes PHP to iterate a copy, so by-reference writes
    // inside the loop would not propagate back to $entity_state.
    if (empty($entity_state['innate_spells'])) {
      return;
    }
    foreach ($entity_state['innate_spells'] as $spell_id => &$def) {
      if (empty($def['is_cantrip'])) {
        $def['used_today'] = FALSE;
      }
    }
    unset($def);
  }

  // -----------------------------------------------------------------------
  // Focus Pool
  // -----------------------------------------------------------------------

  /**
   * Compute the actual focus pool size for a character (capped at FOCUS_POOL_MAX).
   *
   * Each focus ability adds 1 to the pool; the hard cap is 3.
   *
   * @param array $char_state  Includes 'focus_sources' count or 'focus_pool_size'.
   *
   * @return int  Clamped pool size (1–3).
   */
  public function computeFocusPoolSize(array $char_state): int {
    return $this->focusRuntime->poolSize($char_state);
  }

  // -----------------------------------------------------------------------
  // Spell data model helpers
  // -----------------------------------------------------------------------

  /**
   * Validate a spell data structure against the expected model.
   *
   * Returns an array of error strings (empty = valid).
   */
  public function validateSpellData(array $spell): array {
    $errors = [];

    if (empty($spell['id'])) {
      $errors[] = 'Missing required field: id';
    }
    if (empty($spell['name'])) {
      $errors[] = 'Missing required field: name';
    }
    if (!isset($spell['rank']) || !is_int($spell['rank']) || $spell['rank'] < 0 || $spell['rank'] > 10) {
      $errors[] = 'Field rank must be an integer 0–10';
    }
    foreach ($spell['traditions'] ?? [] as $t) {
      if ($t === 'none') {
        continue;
      }
      if (!in_array($t, self::TRADITIONS, TRUE)) {
        $errors[] = "Invalid tradition: {$t}";
      }
    }
    if (isset($spell['school']) && $spell['school'] !== 'none' && !in_array($spell['school'], self::SPELL_SCHOOLS, TRUE)) {
      $errors[] = "Invalid school: {$spell['school']}";
    }
    foreach ($spell['components'] ?? [] as $c) {
      if ($c === 'none') {
        continue;
      }
      if (!in_array($c, self::SPELL_COMPONENTS, TRUE)) {
        $errors[] = "Invalid component: {$c}";
      }
    }
    if (isset($spell['save_type']) && !self::isSupportedSaveType((string) $spell['save_type'])) {
      $errors[] = "Invalid save_type: {$spell['save_type']}";
    }
    if (isset($spell['rarity']) && !in_array($spell['rarity'], self::RARITY_LEVELS, TRUE)) {
      $errors[] = "Invalid rarity: {$spell['rarity']}";
    }

    return $errors;
  }

  // -----------------------------------------------------------------------
  // Representative sample seed (used in dev/test; production uses loadFromJson)
  // -----------------------------------------------------------------------

  protected function seedRepresentativeSample(): void {
    $samples = [
      [
        'id'          => 'acid-splash',
        'name'        => 'Acid Splash',
        'rank'        => 0,
        'is_cantrip'  => TRUE,
        'school'      => 'evocation',
        'traditions'  => ['arcane', 'primal'],
        'rarity'      => 'common',
        'cast_actions'=> '2_actions',
        'components'  => ['somatic', 'verbal'],
        'range'       => 30,
        'area'        => NULL,
        'targets'     => '1 creature',
        'save_type'   => 'basic_reflex',
        'duration'    => 'instantaneous',
        'effect_text' => 'You splash acid dealing 1d6 acid damage and 1 persistent acid damage on a failure.',
        'heightened_entries' => [
          ['type' => 'cumulative', 'rank_delta' => 2, 'additional_text' => 'The initial damage increases by 1d6 and the persistent damage increases by 1.'],
        ],
      ],
      [
        'id'          => 'shield',
        'name'        => 'Shield',
        'rank'        => 0,
        'is_cantrip'  => TRUE,
        'school'      => 'abjuration',
        'traditions'  => ['arcane', 'divine', 'occult'],
        'rarity'      => 'common',
        'cast_actions'=> '1_action',
        'components'  => ['verbal'],
        'range'       => NULL,
        'area'        => NULL,
        'targets'     => 'self',
        'save_type'   => NULL,
        'duration'    => 'until_start_of_next_turn',
        'effect_text' => 'You conjure a magical shield granting +1 AC. You can use Shield Block as a reaction.',
        'heightened_entries' => [],
      ],
      [
        'id'          => 'magic-missile',
        'name'        => 'Magic Missile',
        'rank'        => 1,
        'is_cantrip'  => FALSE,
        'school'      => 'evocation',
        'traditions'  => ['arcane', 'occult'],
        'rarity'      => 'common',
        'cast_actions'=> '1_action',
        'components'  => ['somatic', 'verbal'],
        'range'       => 120,
        'area'        => NULL,
        'targets'     => '1 creature',
        'save_type'   => NULL,
        'duration'    => 'instantaneous',
        'effect_text' => 'You send a dart of magical force dealing 1d4+1 force damage that always hits.',
        'heightened_entries' => [
          ['type' => 'specific', 'rank' => 3, 'additional_text' => 'You can fire 2 missiles.'],
          ['type' => 'specific', 'rank' => 5, 'additional_text' => 'You can fire 3 missiles.'],
          ['type' => 'specific', 'rank' => 7, 'additional_text' => 'You can fire 4 missiles.'],
          ['type' => 'specific', 'rank' => 9, 'additional_text' => 'You can fire 5 missiles.'],
        ],
      ],
      [
        'id'          => 'fireball',
        'name'        => 'Fireball',
        'rank'        => 3,
        'is_cantrip'  => FALSE,
        'school'      => 'evocation',
        'traditions'  => ['arcane', 'primal'],
        'rarity'      => 'common',
        'cast_actions'=> '2_actions',
        'components'  => ['somatic', 'verbal'],
        'range'       => 500,
        'area'        => '20-foot burst',
        'targets'     => NULL,
        'save_type'   => 'basic_reflex',
        'duration'    => 'instantaneous',
        'effect_text' => 'A burst of fire deals 6d6 fire damage.',
        'heightened_entries' => [
          ['type' => 'cumulative', 'rank_delta' => 1, 'additional_text' => 'The damage increases by 2d6.'],
        ],
      ],
      [
        'id'          => 'heal',
        'name'        => 'Heal',
        'rank'        => 1,
        'is_cantrip'  => FALSE,
        'school'      => 'necromancy',
        'traditions'  => ['divine', 'primal'],
        'rarity'      => 'common',
        'cast_actions'=> '1_action',
        'components'  => ['verbal'],
        'range'       => 30,
        'area'        => NULL,
        'targets'     => '1 living creature',
        'save_type'   => NULL,
        'duration'    => 'instantaneous',
        'effect_text' => 'Positive energy heals the target for 1d8 HP.',
        'heightened_entries' => [
          ['type' => 'cumulative', 'rank_delta' => 1, 'additional_text' => 'The amount healed increases by 1d8.'],
        ],
      ],
      [
        'id'          => 'invisibility',
        'name'        => 'Invisibility',
        'rank'        => 2,
        'is_cantrip'  => FALSE,
        'school'      => 'illusion',
        'traditions'  => ['arcane', 'occult'],
        'rarity'      => 'common',
        'cast_actions'=> '2_actions',
        'components'  => ['material', 'somatic'],
        'range'       => 'touch',
        'area'        => NULL,
        'targets'     => '1 creature',
        'save_type'   => NULL,
        'duration'    => '10 minutes',
        'effect_text' => 'The target becomes invisible. If it attacks or casts a spell, it becomes visible until the start of its next turn.',
        'heightened_entries' => [
          ['type' => 'specific', 'rank' => 4, 'additional_text' => 'Duration increases to 1 minute and the target stays invisible even when attacking.'],
        ],
      ],
      [
        'id'          => 'detect-magic',
        'name'        => 'Detect Magic',
        'rank'        => 0,
        'is_cantrip'  => TRUE,
        'school'      => 'divination',
        'traditions'  => ['arcane', 'divine', 'occult', 'primal'],
        'rarity'      => 'common',
        'cast_actions'=> '2_actions',
        'components'  => ['somatic', 'verbal'],
        'range'       => NULL,
        'area'        => '30-foot emanation',
        'targets'     => NULL,
        'save_type'   => NULL,
        'duration'    => 'instantaneous',
        'effect_text' => 'You detect magical auras. Each aura above 0 in the area reveals its school of magic.',
        'heightened_entries' => [],
      ],
      [
        'id'          => 'command',
        'name'        => 'Command',
        'rank'        => 1,
        'is_cantrip'  => FALSE,
        'school'      => 'enchantment',
        'traditions'  => ['arcane', 'divine', 'occult'],
        'rarity'      => 'common',
        'cast_actions'=> '2_actions',
        'components'  => ['somatic', 'verbal'],
        'range'       => '30 feet',
        'area'        => NULL,
        'targets'     => '1 creature',
        'save_type'   => 'will',
        'duration'    => 'until the end of the target\'s next turn',
        'effect_text' => 'You issue a brief magical order that the target is compelled to follow on a failed Will save.',
        'heightened_entries' => [],
      ],
      [
        'id'          => 'pest-form',
        'name'        => 'Pest Form',
        'rank'        => 1,
        'is_cantrip'  => FALSE,
        'school'      => 'transmutation',
        'traditions'  => ['arcane', 'primal'],
        'rarity'      => 'common',
        'cast_actions'=> '2_actions',
        'components'  => ['somatic', 'verbal'],
        'range'       => NULL,
        'area'        => NULL,
        'targets'     => 'self',
        'save_type'   => NULL,
        'duration'    => '10 minutes',
        'effect_text' => 'You transform into a Tiny harmless animal suitable for scouting and slipping through tight spaces.',
        'heightened_entries' => [],
      ],
      [
        'id'          => 'thoughtful-gift',
        'name'        => 'Thoughtful Gift',
        'rank'        => 2,
        'is_cantrip'  => FALSE,
        'school'      => 'conjuration',
        'traditions'  => ['arcane', 'occult'],
        'rarity'      => 'common',
        'cast_actions'=> '2_actions',
        'components'  => ['somatic', 'verbal'],
        'range'       => '30 feet',
        'area'        => NULL,
        'targets'     => '1 willing creature',
        'save_type'   => NULL,
        'duration'    => 'instantaneous',
        'effect_text' => 'You teleport a small unattended object you are holding into the grasp of a willing nearby creature.',
        'heightened_entries' => [],
      ],
    ];

    foreach ($samples as $spell) {
      $this->spells[$spell['id']] = $spell;
    }
  }

}
