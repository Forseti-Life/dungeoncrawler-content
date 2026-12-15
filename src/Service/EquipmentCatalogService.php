<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Equipment catalog service.
 *
 * Provides the canonical PF2E equipment catalog as a PHP constant.
 * Covers weapons (simple + martial), armor (light/medium/heavy),
 * shields, and adventuring gear per PF2E Core Rulebook Chapter 6.
 *
 * Data is code — no DB needed; mirrors the CONDITIONS/CLASSES pattern.
 */
class EquipmentCatalogService {

  public static function buildQuickPlayEquipmentData(string $class_id, int $strength_score): array {
    $catalog = self::getQuickPlayEquipmentCatalog();
    $catalog_by_id = [];
    foreach ($catalog as $items) {
      foreach ($items as $item) {
        $catalog_by_id[$item['id']] = $item;
      }
    }

    $selected_ids = self::getDefaultEquipmentLoadoutIdsForClass($class_id, array_keys($catalog_by_id));
    $selected_items = [];
    $total_cost = 0.0;
    foreach ($selected_ids as $item_id) {
      if (!isset($catalog_by_id[$item_id])) {
        continue;
      }
      $selected_items[] = $catalog_by_id[$item_id];
      $total_cost += (float) $catalog_by_id[$item_id]['cost'];
    }

    $carried = [];
    $total_bulk = 0.0;
    foreach ($selected_items as $item) {
      $carried[] = [
        'id' => $item['id'],
        'name' => $item['name'],
        'type' => $item['type'],
        'bulk' => $item['bulk'] ?? 'L',
        'quantity' => 1,
        'traits' => $item['traits'] ?? [],
      ];
      $bulk_value = $item['bulk'] ?? 'L';
      if ($bulk_value === 'L' || $bulk_value === 'light') {
        $total_bulk += 0.1;
      }
      elseif (is_numeric($bulk_value)) {
        $total_bulk += (float) $bulk_value;
      }
    }

    $remaining_gp = max(0, round(15 - $total_cost, 2));
    $encumbered_at = 5 + $strength_score;
    $overloaded_at = 10 + $strength_score;
    $encumbrance = 'unencumbered';
    if ($total_bulk >= $overloaded_at) {
      $encumbrance = 'overloaded';
    }
    elseif ($total_bulk >= $encumbered_at) {
      $encumbrance = 'encumbered';
    }

    return [
      'ids' => $selected_ids,
      'gold' => $remaining_gp,
      'inventory' => [
        'worn' => [
          'weapons' => [],
          'armor' => NULL,
          'accessories' => [],
        ],
        'carried' => $carried,
        'currency' => [
          'cp' => 0,
          'sp' => 0,
          'gp' => $remaining_gp,
          'pp' => 0,
        ],
        'totalBulk' => round($total_bulk, 1),
        'encumbrance' => $encumbrance,
      ],
    ];
  }

  public static function getDefaultEquipmentLoadoutIdsForClass(string $class_id, ?array $available_ids = NULL): array {
    $preferences_by_class = self::getDefaultEquipmentLoadoutPreferencesByClass();
    if (!isset($preferences_by_class[$class_id])) {
      return [];
    }

    $preference_groups = $preferences_by_class[$class_id];
    $available_lookup = $available_ids !== NULL
      ? array_fill_keys(array_values($available_ids), TRUE)
      : NULL;
    $selected_ids = [];

    foreach ($preference_groups as $candidates) {
      foreach ((array) $candidates as $candidate_id) {
        if ($available_lookup !== NULL && !isset($available_lookup[$candidate_id])) {
          continue;
        }

        $selected_ids[] = $candidate_id;
        break;
      }
    }

    return array_values(array_unique($selected_ids));
  }

  public static function getDefaultEquipmentLoadoutPreferencesByClass(): array {
    $shared = [
      ['backpack'],
      ['bedroll'],
      ['torches'],
      ['rations'],
      ['waterskin'],
    ];

    return [
      'fighter' => array_merge([['longsword'], ['chain_mail', 'chain-mail'], ['wooden_shield', 'shield_wooden', 'steel_shield']], $shared),
      'rogue' => array_merge([['shortsword'], ['dagger'], ['studded_leather_armor', 'studded-leather-armor', 'studded_leather'], ['thieves_tools', 'thieves-tools']], $shared),
      'wizard' => array_merge([['staff'], ['dagger']], $shared),
      'cleric' => array_merge([['warhammer', 'mace'], ['chain_shirt', 'chain-shirt'], ['wooden_shield', 'shield_wooden', 'steel_shield']], $shared),
      'ranger' => array_merge([['longbow', 'shortbow'], ['shortsword', 'dagger'], ['leather', 'leather_armor'], ['rope']], $shared),
      'bard' => array_merge([['rapier', 'shortsword'], ['leather', 'leather_armor']], $shared),
      'barbarian' => array_merge([['battleaxe', 'warhammer'], ['hide_armor', 'hide-armor']], $shared),
      'champion' => array_merge([['longsword', 'warhammer'], ['chain_mail', 'chain-mail'], ['wooden_shield', 'shield_wooden', 'steel_shield']], $shared),
      'druid' => array_merge([['staff'], ['hide_armor', 'hide-armor']], $shared),
      'monk' => array_merge([['staff'], ['rope'], ['grappling_hook']], $shared),
      'sorcerer' => array_merge([['staff'], ['dagger']], $shared),
      'alchemist' => array_merge([['dagger'], ['leather', 'leather_armor'], ['healers_tools', 'healers-tools']], $shared),
      'investigator' => array_merge([['rapier', 'shortsword'], ['leather', 'leather_armor'], ['thieves_tools', 'thieves-tools']], $shared),
      'oracle' => array_merge([['staff'], ['warhammer', 'mace'], ['chain_shirt', 'chain-shirt']], $shared),
      'swashbuckler' => array_merge([['rapier', 'shortsword'], ['leather', 'leather_armor']], $shared),
      'witch' => array_merge([['staff'], ['dagger']], $shared),
      'gunslinger' => array_merge([['pistol', 'dueling_pistol', 'arquebus', 'crossbow_light', 'light_crossbow', 'shortbow'], ['dagger'], ['leather', 'leather_armor']], $shared),
      'inventor' => array_merge([['warhammer', 'battleaxe'], ['leather', 'leather_armor'], ['grappling_hook'], ['rope']], $shared),
      'magus' => array_merge([['longsword', 'staff'], ['chain_shirt', 'chain-shirt']], $shared),
      'summoner' => array_merge([['staff'], ['dagger']], $shared),
    ];
  }

  public static function getQuickPlayEquipmentCatalog(): array {
    return [
      'weapons' => [
        ['id' => 'longsword', 'name' => 'Longsword', 'type' => 'weapon', 'cost' => 1.0, 'bulk' => 1, 'traits' => ['versatile P']],
        ['id' => 'shortsword', 'name' => 'Shortsword', 'type' => 'weapon', 'cost' => 0.9, 'bulk' => 'L', 'traits' => ['agile', 'finesse']],
        ['id' => 'dagger', 'name' => 'Dagger', 'type' => 'weapon', 'cost' => 0.2, 'bulk' => 'L', 'traits' => ['agile', 'finesse', 'thrown 10 ft.']],
        ['id' => 'rapier', 'name' => 'Rapier', 'type' => 'weapon', 'cost' => 2.0, 'bulk' => 1, 'traits' => ['deadly d8', 'disarm', 'finesse']],
        ['id' => 'battleaxe', 'name' => 'Battle Axe', 'type' => 'weapon', 'cost' => 1.0, 'bulk' => 1, 'traits' => ['sweep']],
        ['id' => 'warhammer', 'name' => 'Warhammer', 'type' => 'weapon', 'cost' => 1.0, 'bulk' => 1, 'traits' => ['shove']],
        ['id' => 'shortbow', 'name' => 'Shortbow', 'type' => 'weapon', 'cost' => 3.0, 'bulk' => 1, 'traits' => ['range 60 ft.']],
        ['id' => 'longbow', 'name' => 'Longbow', 'type' => 'weapon', 'cost' => 6.0, 'bulk' => 2, 'traits' => ['range 100 ft.']],
        ['id' => 'staff', 'name' => 'Staff', 'type' => 'weapon', 'cost' => 0.0, 'bulk' => 1, 'traits' => ['two-hand d8']],
      ],
      'armor' => [
        ['id' => 'leather', 'name' => 'Leather Armor', 'type' => 'armor', 'cost' => 2.0, 'bulk' => 1, 'traits' => []],
        ['id' => 'studded_leather_armor', 'name' => 'Studded Leather Armor', 'type' => 'armor', 'cost' => 3.0, 'bulk' => 1, 'traits' => []],
        ['id' => 'chain_shirt', 'name' => 'Chain Shirt', 'type' => 'armor', 'cost' => 5.0, 'bulk' => 1, 'traits' => ['flexible', 'noisy']],
        ['id' => 'hide_armor', 'name' => 'Hide Armor', 'type' => 'armor', 'cost' => 2.0, 'bulk' => 2, 'traits' => []],
        ['id' => 'chain_mail', 'name' => 'Chain Mail', 'type' => 'armor', 'cost' => 6.0, 'bulk' => 2, 'traits' => ['flexible', 'noisy']],
        ['id' => 'steel_shield', 'name' => 'Steel Shield', 'type' => 'shield', 'cost' => 2.0, 'bulk' => 1, 'traits' => []],
      ],
      'gear' => [
        ['id' => 'backpack', 'name' => 'Backpack', 'type' => 'adventuring_gear', 'cost' => 0.1, 'bulk' => 'L', 'traits' => []],
        ['id' => 'bedroll', 'name' => 'Bedroll', 'type' => 'adventuring_gear', 'cost' => 0.1, 'bulk' => 'L', 'traits' => []],
        ['id' => 'rope', 'name' => 'Rope (50 ft.)', 'type' => 'adventuring_gear', 'cost' => 0.5, 'bulk' => 'L', 'traits' => []],
        ['id' => 'torches', 'name' => 'Torches (5)', 'type' => 'adventuring_gear', 'cost' => 0.05, 'bulk' => 'L', 'traits' => []],
        ['id' => 'rations', 'name' => 'Rations (1 week)', 'type' => 'adventuring_gear', 'cost' => 0.4, 'bulk' => 'L', 'traits' => []],
        ['id' => 'waterskin', 'name' => 'Waterskin', 'type' => 'adventuring_gear', 'cost' => 0.05, 'bulk' => 'L', 'traits' => []],
        ['id' => 'healers_tools', 'name' => "Healer's Tools", 'type' => 'adventuring_gear', 'cost' => 5.0, 'bulk' => 1, 'traits' => []],
        ['id' => 'thieves_tools', 'name' => "Thieves' Tools", 'type' => 'adventuring_gear', 'cost' => 3.0, 'bulk' => 'L', 'traits' => []],
        ['id' => 'grappling_hook', 'name' => 'Grappling Hook', 'type' => 'adventuring_gear', 'cost' => 0.1, 'bulk' => 'L', 'traits' => []],
      ],
    ];
  }

  /**
   * Item states: the three positional states of a carried/worn item.
   * Abilities may require a specific state.
   */
  public const ITEM_STATES = ['held', 'worn', 'stowed'];

  /**
   * Rarity rules (CRB Chapter 6).
   */
  public const RARITY_RULES = [
    'common'   => ['requires_access' => FALSE, 'description' => 'Available for purchase in most settlements.'],
    'uncommon' => ['requires_access' => TRUE,  'description' => 'Requires an explicit access grant (class feature, GM override, or character creation ability).'],
    'rare'     => ['requires_access' => TRUE,  'description' => 'Extremely limited; requires special permission from GM.'],
    'unique'   => ['requires_access' => TRUE,  'description' => 'One of a kind; only available by special adventure award.'],
  ];

  /**
   * Item sell price rules (CRB Chapter 6, p.270).
   * Standard items sell for half price; exceptions sell at full price.
   * Exception types: coin, gem, art_object, raw_material.
   */
  public const ITEM_SELL_EXCEPTIONS = ['coin', 'gem', 'art_object', 'raw_material'];

  public const STARTING_WEALTH_CP = 1500;  // 15 gp = 1,500 cp (CRB Chapter 6)

  /**
   * Item Level rules (CRB Chapter 6, p.271).
   */
  public const ITEM_LEVEL_RULES = [
    'default_level'  => 0,
    'craft_gate'     => 'item_level <= character_level',
    'note'           => 'Characters can only Craft items with an item level at or below their character level.',
  ];

  /**
   * Size-based carrying limits — Table 6-19 (CRB Chapter 6).
   * Bulk limits per creature size.
   */
  public const SIZE_BULK_LIMITS = [
    'tiny'   => ['encumbrance_threshold' => 3, 'max_carry' => 6,  'note' => 'Tiny creatures halve Str-based bulk limits; minimum 0.'],
    'small'  => ['encumbrance_threshold' => NULL, 'max_carry' => NULL, 'note' => 'Same as Medium (Str modifier applies normally).'],
    'medium' => ['encumbrance_threshold' => NULL, 'max_carry' => NULL, 'note' => 'Str mod applies: enc = 5+Str, max = 10+Str.'],
    'large'  => ['encumbrance_threshold' => NULL, 'max_carry' => NULL, 'note' => 'Double all Bulk values (×2 enc/max thresholds).'],
    'huge'   => ['encumbrance_threshold' => NULL, 'max_carry' => NULL, 'note' => '×4 enc/max thresholds.'],
    'gargantuan' => ['encumbrance_threshold' => NULL, 'max_carry' => NULL, 'note' => '×8 enc/max thresholds.'],
    'size_multipliers' => ['tiny' => 0.5, 'small' => 1, 'medium' => 1, 'large' => 2, 'huge' => 4, 'gargantuan' => 8],
  ];

  /**
   * Item Bulk and Price scaling by size — Table 6-20 (CRB Chapter 6).
   * Applies when items are made for a creature of a given size.
   */
  public const SIZE_ITEM_SCALING = [
    'tiny'       => ['bulk_multiplier' => 0.1, 'price_multiplier' => 0.5],
    'small'      => ['bulk_multiplier' => 0.5, 'price_multiplier' => 1.0],
    'medium'     => ['bulk_multiplier' => 1.0, 'price_multiplier' => 1.0],
    'large'      => ['bulk_multiplier' => 2.0, 'price_multiplier' => 2.0],
    'huge'       => ['bulk_multiplier' => 4.0, 'price_multiplier' => 4.0],
    'gargantuan' => ['bulk_multiplier' => 8.0, 'price_multiplier' => 8.0],
    'note_small_medium_wielding_large' => 'Small/Medium wielding a Large weapon: clumsy 1; no extra damage benefit. Large armor cannot be worn by Small/Medium creatures.',
  ];

  /**
   * Equipment change action costs — Table 6-2 (CRB Chapter 6).
   * Values are Interact actions required.
   */
  public const EQUIPMENT_CHANGE_ACTIONS = [
    'draw_weapon'           => ['actions' => 1, 'type' => 'Interact'],
    'sheathe_weapon'        => ['actions' => 1, 'type' => 'Interact'],
    'don_shield'            => ['actions' => 1, 'type' => 'Interact'],
    'remove_shield'         => ['actions' => 1, 'type' => 'Interact'],
    'retrieve_belt_pouch'   => ['actions' => 1, 'type' => 'Interact'],
    'retrieve_backpack_item'=> ['actions' => 2, 'type' => 'Interact', 'note' => 'Must remove backpack first if not doffed.'],
    'don_light_armor'       => ['actions' => NULL, 'time' => '1 minute (10 rounds)', 'type' => 'Interact'],
    'don_medium_armor'      => ['actions' => NULL, 'time' => '5 minutes (50 rounds)', 'type' => 'Interact'],
    'don_heavy_armor'       => ['actions' => NULL, 'time' => '5 minutes (50 rounds)', 'type' => 'Interact'],
    'remove_armor'          => ['actions' => NULL, 'time' => '1 minute (10 rounds)', 'type' => 'Interact'],
    'don_with_help'         => ['note' => 'With assistance, donning time is halved.'],
    'worn_tool_access'      => ['actions' => 0, 'note' => 'Tools worn on body (≤2 Bulk) are accessed free as part of the use action.'],
    'dragging_item'         => ['note' => 'Dragging halves effective Bulk, requires 2 hands, slow movement (half Speed).'],
  ];

  /**
   * Item damage, hardness, HP, and Broken Threshold rules (CRB Chapter 6).
   */
  public const ITEM_DAMAGE_RULES = [
    'damage_formula'    => 'max(0, damage - hardness) subtracted from item HP',
    'broken_threshold'  => 'item HP <= BT → item gains Broken condition',
    'destroyed'         => 'item HP = 0 → item destroyed',
    'broken_effects'    => [
      'general'       => 'Broken items cannot be used normally and grant no bonuses.',
      'broken_armor'  => [
        'still_grants_ac' => TRUE,
        'status_penalty'  => ['light' => -1, 'medium' => -2, 'heavy' => -3],
        'penalties_apply' => TRUE,
        'note'            => 'Broken armor still imposes all normal armor penalties.',
      ],
    ],
    'shoddy' => [
      'attack_penalty'        => -2,
      'check_penalty_extra'   => -2,
      'hp_and_bt_divisor'     => 2,
      'note'                  => 'Shoddy quality: –2 item penalty to attacks/checks; armor check penalty worsened by –2; HP and BT halved.',
    ],
    'character_item_damage'   => [
      'default' => 'Characters normally do NOT take item damage from being hit.',
      'exceptions' => ['Shield Block', 'special monster abilities'],
    ],
    'object_immunities' => [
      'conditions' => ['blinded', 'confused', 'dazzled', 'deafened', 'fatigued', 'frightened', 'paralyzed', 'sickened', 'stunned', 'unconscious'],
      'effects'    => ['mental effects', 'precision damage', 'spells requiring targets to be alive'],
      'note'       => 'Objects are immune to the listed damage types, effects, and conditions by default.',
    ],
  ];

  /**
   * Standard item hardness/HP/BT by material and item category.
   * Source: CRB Chapter 6, Objects section.
   */
  public const ITEM_HARDNESS_TABLE = [
    'thin-wood'  => ['hardness' => 3,  'hp' => 12,  'bt' => 6],
    'wood'       => ['hardness' => 5,  'hp' => 20,  'bt' => 10],
    'thin-stone' => ['hardness' => 4,  'hp' => 16,  'bt' => 8],
    'stone'      => ['hardness' => 7,  'hp' => 28,  'bt' => 14],
    'thin-iron'  => ['hardness' => 8,  'hp' => 32,  'bt' => 16],
    'iron'       => ['hardness' => 10, 'hp' => 40,  'bt' => 20],
    'thin-steel' => ['hardness' => 9,  'hp' => 36,  'bt' => 18],
    'steel'      => ['hardness' => 11, 'hp' => 44,  'bt' => 22],
    'glass'      => ['hardness' => 1,  'hp' => 4,   'bt' => 2],
    'leather'    => ['hardness' => 2,  'hp' => 8,   'bt' => 4],
    'rope'       => ['hardness' => 0,  'hp' => 4,   'bt' => 2],
    'cloth'      => ['hardness' => 1,  'hp' => 4,   'bt' => 2],
  ];

  /**
   * Weapon group critical specialization effects (CRB Chapter 6, pp.283–284).
   * Gated behind class features (not automatic) — only classes with the
   * relevant weapon group proficiency at master+ level gain these effects.
   * Source: CRB p.283, Table 6-4.
   */
  public const WEAPON_GROUPS_CRIT_SPECIALIZATION = [
    'axe' => [
      'id'     => 'axe',
      'effect' => 'The target is knocked prone.',
      'note'   => 'Must be proficient with martial or advanced weapons (or specific class feature).',
    ],
    'brawling' => [
      'id'     => 'brawling',
      'effect' => 'The target is off-guard until the start of your next turn.',
    ],
    'club' => [
      'id'     => 'club',
      'effect' => 'You push the target 10 feet away from you.',
    ],
    'dart' => [
      'id'     => 'dart',
      'effect' => 'The target takes 1d10 persistent bleed damage.',
    ],
    'flail' => [
      'id'     => 'flail',
      'effect' => 'The target is knocked prone.',
    ],
    'hammer' => [
      'id'     => 'hammer',
      'effect' => 'You push the target 5 feet away (10 feet if wielding a two-handed hammer).',
    ],
    'knife' => [
      'id'     => 'knife',
      'effect' => 'The target takes 1d6 persistent bleed damage.',
    ],
    'pick' => [
      'id'     => 'pick',
      'effect' => 'Your pick deals an amount of extra damage on a critical hit equal to one weapon die.',
    ],
    'polearm' => [
      'id'     => 'polearm',
      'effect' => 'You push the target 5 feet away from you.',
    ],
    'shield' => [
      'id'     => 'shield',
      'effect' => 'The target is blinded until the start of your next turn.',
    ],
    'sling' => [
      'id'     => 'sling',
      'effect' => 'The target is stunned 1.',
    ],
    'spear' => [
      'id'     => 'spear',
      'effect' => 'The target takes 1d6 persistent bleed damage.',
    ],
    'sword' => [
      'id'     => 'sword',
      'effect' => 'The target becomes off-guard until the start of your next turn.',
    ],
    'bow' => [
      'id'     => 'bow',
      'effect' => 'The target takes 1d6 persistent bleed damage.',
    ],
    'crossbow' => [
      'id'     => 'crossbow',
      'effect' => 'The target is off-guard until the end of your next turn.',
    ],
  ];

  /**
   * Armor group critical specialization effects (CRB Chapter 6, p.275).
   * Gated behind class features (not automatic).
   * Bonus scales with armor potency rune value (+1, +2, or +3).
   */
  public const ARMOR_GROUPS_SPECIALIZATION = [
    'chain' => [
      'id'     => 'chain',
      'effect' => 'On a critical hit, reduce the damage dealt to you by the value of this armor\'s potency rune (minimum 1). This reduction applies to the raw damage before doubling.',
      'note'   => 'Scales with potency rune: no rune = 0 reduction (effect inactive), +1 = reduce by 1, +2 = reduce by 2, +3 = reduce by 3.',
    ],
    'composite' => [
      'id'     => 'composite',
      'effect' => 'On a critical hit, the attacker takes 1d6 piercing damage per potency rune value (minimum 1) from the jagged edges of your composite armor.',
    ],
    'leather' => [
      'id'     => 'leather',
      'effect' => 'On a critical hit, you gain resistance to slashing damage equal to 1 + the armor\'s potency rune value until the start of your next turn.',
    ],
    'plate' => [
      'id'     => 'plate',
      'effect' => 'On a critical hit, you can use your reaction to reduce the damage taken by 6 + 3 × (potency rune value). This is the Bulwark trait in action.',
      'requires' => 'bulwark armor trait on the worn armor',
    ],
  ];

  /**
   * Weapon catalog (CRB Chapter 6).
   * Each entry: id, name, category (simple/martial/advanced/unarmed),
   * damage_dice, damage_type, weapon_group, price_cp, bulk,
   * traits[], range (null = melee), reload (null = melee), hands,
   * two_hand_damage_dice (for two-hand trait), rarity.
   */
  public const WEAPON_CATALOG = [
    // ---- Unarmed ----
    'fist' => [
      'id' => 'fist', 'name' => 'Fist', 'category' => 'unarmed',
      'damage_dice' => '1d4', 'damage_type' => 'B', 'weapon_group' => 'brawling',
      'price_cp' => 0, 'bulk' => '-', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'finesse', 'nonlethal', 'unarmed'], 'rarity' => 'common',
    ],
    // ---- Simple Melee ----
    'club' => [
      'id' => 'club', 'name' => 'Club', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'B', 'weapon_group' => 'club',
      'price_cp' => 0, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'two_hand_damage_dice' => '1d10',
      'traits' => ['thrown-10'], 'rarity' => 'common',
    ],
    'dagger' => [
      'id' => 'dagger', 'name' => 'Dagger', 'category' => 'simple',
      'damage_dice' => '1d4', 'damage_type' => 'P', 'weapon_group' => 'knife',
      'price_cp' => 20, 'bulk' => 'L', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'finesse', 'thrown-10', 'versatile-S'], 'rarity' => 'common',
    ],
    'gauntlet' => [
      'id' => 'gauntlet', 'name' => 'Gauntlet', 'category' => 'simple',
      'damage_dice' => '1d4', 'damage_type' => 'B', 'weapon_group' => 'brawling',
      'price_cp' => 20, 'bulk' => 'L', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'free-hand'], 'rarity' => 'common',
    ],
    'handaxe' => [
      'id' => 'handaxe', 'name' => 'Handaxe', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'S', 'weapon_group' => 'axe',
      'price_cp' => 60, 'bulk' => 'L', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'thrown-10', 'versatile-B'], 'rarity' => 'common',
    ],
    'javelin' => [
      'id' => 'javelin', 'name' => 'Javelin', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'P', 'weapon_group' => 'spear',
      'price_cp' => 10, 'bulk' => 1, 'hands' => 1, 'range' => 30, 'reload' => NULL,
      'traits' => ['thrown-30'], 'rarity' => 'common',
    ],
    'light-hammer' => [
      'id' => 'light-hammer', 'name' => 'Light Hammer', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'B', 'weapon_group' => 'hammer',
      'price_cp' => 30, 'bulk' => 'L', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'thrown-20'], 'rarity' => 'common',
    ],
    'longspear' => [
      'id' => 'longspear', 'name' => 'Longspear', 'category' => 'simple',
      'damage_dice' => '1d8', 'damage_type' => 'P', 'weapon_group' => 'spear',
      'price_cp' => 50, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['reach'], 'rarity' => 'common',
    ],
    'mace' => [
      'id' => 'mace', 'name' => 'Mace', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'B', 'weapon_group' => 'club',
      'price_cp' => 100, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['shove'], 'rarity' => 'common',
    ],
    'morningstar' => [
      'id' => 'morningstar', 'name' => 'Morningstar', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'P', 'weapon_group' => 'club',
      'price_cp' => 100, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['versatile-B'], 'rarity' => 'common',
    ],
    'quarterstaff' => [
      'id' => 'quarterstaff', 'name' => 'Quarterstaff', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'B', 'weapon_group' => 'club',
      'price_cp' => 0, 'bulk' => 2, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'two_hand_damage_dice' => '1d8',
      'traits' => ['monk', 'parry', 'reach', 'trip', 'two-hand-d8'], 'rarity' => 'common',
    ],
    'sap' => [
      'id' => 'sap', 'name' => 'Sap', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'B', 'weapon_group' => 'club',
      'price_cp' => 10, 'bulk' => 'L', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'nonlethal'], 'rarity' => 'common',
    ],
    'shortsword' => [
      'id' => 'shortsword', 'name' => 'Shortsword', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'P', 'weapon_group' => 'sword',
      'price_cp' => 90, 'bulk' => 'L', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'finesse', 'versatile-S'], 'rarity' => 'common',
    ],
    'sickle' => [
      'id' => 'sickle', 'name' => 'Sickle', 'category' => 'simple',
      'damage_dice' => '1d4', 'damage_type' => 'S', 'weapon_group' => 'knife',
      'price_cp' => 20, 'bulk' => 'L', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'finesse', 'trip'], 'rarity' => 'common',
    ],
    'spear' => [
      'id' => 'spear', 'name' => 'Spear', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'P', 'weapon_group' => 'spear',
      'price_cp' => 10, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['thrown-20'], 'rarity' => 'common',
    ],
    'whip' => [
      'id' => 'whip', 'name' => 'Whip', 'category' => 'simple',
      'damage_dice' => '1d4', 'damage_type' => 'S', 'weapon_group' => 'flail',
      'price_cp' => 10, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['disarm', 'finesse', 'nonlethal', 'reach', 'trip'], 'rarity' => 'common',
    ],
    // ---- Simple Ranged ----
    'shortbow' => [
      'id' => 'shortbow', 'name' => 'Shortbow', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'P', 'weapon_group' => 'bow',
      'price_cp' => 300, 'bulk' => 1, 'hands' => '1+', 'range' => 60, 'reload' => 0,
      'traits' => ['deadly-d10'], 'rarity' => 'common',
    ],
    'crossbow' => [
      'id' => 'crossbow', 'name' => 'Crossbow', 'category' => 'simple',
      'damage_dice' => '1d8', 'damage_type' => 'P', 'weapon_group' => 'crossbow',
      'price_cp' => 300, 'bulk' => 1, 'hands' => 2, 'range' => 120, 'reload' => 1,
      'traits' => [], 'rarity' => 'common',
    ],
    'hand-crossbow' => [
      'id' => 'hand-crossbow', 'name' => 'Hand Crossbow', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'P', 'weapon_group' => 'crossbow',
      'price_cp' => 300, 'bulk' => 'L', 'hands' => 1, 'range' => 60, 'reload' => 1,
      'traits' => [], 'rarity' => 'common',
    ],
    'heavy-crossbow' => [
      'id' => 'heavy-crossbow', 'name' => 'Heavy Crossbow', 'category' => 'simple',
      'damage_dice' => '1d10', 'damage_type' => 'P', 'weapon_group' => 'crossbow',
      'price_cp' => 400, 'bulk' => 2, 'hands' => 2, 'range' => 120, 'reload' => 2,
      'traits' => [], 'rarity' => 'common',
    ],
    'sling' => [
      'id' => 'sling', 'name' => 'Sling', 'category' => 'simple',
      'damage_dice' => '1d6', 'damage_type' => 'B', 'weapon_group' => 'sling',
      'price_cp' => 0, 'bulk' => 'L', 'hands' => '1+', 'range' => 50, 'reload' => 1,
      'traits' => ['propulsive'], 'rarity' => 'common',
    ],
    // ---- Martial Melee ----
    'bastard-sword' => [
      'id' => 'bastard-sword', 'name' => 'Bastard Sword', 'category' => 'martial',
      'damage_dice' => '1d8', 'damage_type' => 'S', 'weapon_group' => 'sword',
      'price_cp' => 400, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'two_hand_damage_dice' => '1d12',
      'traits' => ['two-hand-d12'], 'rarity' => 'common',
    ],
    'battle-axe' => [
      'id' => 'battle-axe', 'name' => 'Battle Axe', 'category' => 'martial',
      'damage_dice' => '1d8', 'damage_type' => 'S', 'weapon_group' => 'axe',
      'price_cp' => 100, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['sweep'], 'rarity' => 'common',
    ],
    'falchion' => [
      'id' => 'falchion', 'name' => 'Falchion', 'category' => 'martial',
      'damage_dice' => '1d10', 'damage_type' => 'S', 'weapon_group' => 'sword',
      'price_cp' => 300, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['forceful', 'sweep'], 'rarity' => 'common',
    ],
    'flail' => [
      'id' => 'flail', 'name' => 'Flail', 'category' => 'martial',
      'damage_dice' => '1d6', 'damage_type' => 'B', 'weapon_group' => 'flail',
      'price_cp' => 80, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['disarm', 'sweep', 'trip'], 'rarity' => 'common',
    ],
    'glaive' => [
      'id' => 'glaive', 'name' => 'Glaive', 'category' => 'martial',
      'damage_dice' => '1d8', 'damage_type' => 'S', 'weapon_group' => 'polearm',
      'price_cp' => 100, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['deadly-d8', 'forceful', 'reach'], 'rarity' => 'common',
    ],
    'greataxe' => [
      'id' => 'greataxe', 'name' => 'Greataxe', 'category' => 'martial',
      'damage_dice' => '1d12', 'damage_type' => 'S', 'weapon_group' => 'axe',
      'price_cp' => 200, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['sweep'], 'rarity' => 'common',
    ],
    'greatclub' => [
      'id' => 'greatclub', 'name' => 'Greatclub', 'category' => 'martial',
      'damage_dice' => '1d10', 'damage_type' => 'B', 'weapon_group' => 'club',
      'price_cp' => 50, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['backswing', 'shove'], 'rarity' => 'common',
    ],
    'greatpick' => [
      'id' => 'greatpick', 'name' => 'Greatpick', 'category' => 'martial',
      'damage_dice' => '1d10', 'damage_type' => 'P', 'weapon_group' => 'pick',
      'price_cp' => 100, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['fatal-d12'], 'rarity' => 'common',
    ],
    'greatsword' => [
      'id' => 'greatsword', 'name' => 'Greatsword', 'category' => 'martial',
      'damage_dice' => '1d12', 'damage_type' => 'S', 'weapon_group' => 'sword',
      'price_cp' => 200, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['versatile-P'], 'rarity' => 'common',
    ],
    'guisarme' => [
      'id' => 'guisarme', 'name' => 'Guisarme', 'category' => 'martial',
      'damage_dice' => '1d10', 'damage_type' => 'S', 'weapon_group' => 'polearm',
      'price_cp' => 200, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['reach', 'trip'], 'rarity' => 'common',
    ],
    'halberd' => [
      'id' => 'halberd', 'name' => 'Halberd', 'category' => 'martial',
      'damage_dice' => '1d10', 'damage_type' => 'P', 'weapon_group' => 'polearm',
      'price_cp' => 200, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['reach', 'sweep', 'versatile-S'], 'rarity' => 'common',
    ],
    'hatchet' => [
      'id' => 'hatchet', 'name' => 'Hatchet', 'category' => 'martial',
      'damage_dice' => '1d6', 'damage_type' => 'S', 'weapon_group' => 'axe',
      'price_cp' => 40, 'bulk' => 'L', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'sweep', 'thrown-10'], 'rarity' => 'common',
    ],
    'lance' => [
      'id' => 'lance', 'name' => 'Lance', 'category' => 'martial',
      'damage_dice' => '1d8', 'damage_type' => 'P', 'weapon_group' => 'spear',
      'price_cp' => 100, 'bulk' => 2, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['deadly-d8', 'jousting-d6', 'reach'], 'rarity' => 'common',
    ],
    'light-pick' => [
      'id' => 'light-pick', 'name' => 'Light Pick', 'category' => 'martial',
      'damage_dice' => '1d4', 'damage_type' => 'P', 'weapon_group' => 'pick',
      'price_cp' => 40, 'bulk' => 'L', 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['agile', 'fatal-d8'], 'rarity' => 'common',
    ],
    'longsword' => [
      'id' => 'longsword', 'name' => 'Longsword', 'category' => 'martial',
      'damage_dice' => '1d8', 'damage_type' => 'S', 'weapon_group' => 'sword',
      'price_cp' => 100, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['versatile-P'], 'rarity' => 'common',
    ],
    'maul' => [
      'id' => 'maul', 'name' => 'Maul', 'category' => 'martial',
      'damage_dice' => '1d12', 'damage_type' => 'B', 'weapon_group' => 'hammer',
      'price_cp' => 300, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['shove'], 'rarity' => 'common',
    ],
    'pick' => [
      'id' => 'pick', 'name' => 'Pick', 'category' => 'martial',
      'damage_dice' => '1d6', 'damage_type' => 'P', 'weapon_group' => 'pick',
      'price_cp' => 70, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['fatal-d10'], 'rarity' => 'common',
    ],
    'ranseur' => [
      'id' => 'ranseur', 'name' => 'Ranseur', 'category' => 'martial',
      'damage_dice' => '1d10', 'damage_type' => 'P', 'weapon_group' => 'polearm',
      'price_cp' => 200, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['disarm', 'reach'], 'rarity' => 'common',
    ],
    'rapier' => [
      'id' => 'rapier', 'name' => 'Rapier', 'category' => 'martial',
      'damage_dice' => '1d6', 'damage_type' => 'P', 'weapon_group' => 'sword',
      'price_cp' => 200, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['deadly-d8', 'disarm', 'finesse'], 'rarity' => 'common',
    ],
    'scimitar' => [
      'id' => 'scimitar', 'name' => 'Scimitar', 'category' => 'martial',
      'damage_dice' => '1d6', 'damage_type' => 'S', 'weapon_group' => 'sword',
      'price_cp' => 100, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['forceful', 'sweep'], 'rarity' => 'common',
    ],
    'scythe' => [
      'id' => 'scythe', 'name' => 'Scythe', 'category' => 'martial',
      'damage_dice' => '1d10', 'damage_type' => 'S', 'weapon_group' => 'polearm',
      'price_cp' => 200, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['deadly-d10', 'trip'], 'rarity' => 'common',
    ],
    'trident' => [
      'id' => 'trident', 'name' => 'Trident', 'category' => 'martial',
      'damage_dice' => '1d8', 'damage_type' => 'P', 'weapon_group' => 'spear',
      'price_cp' => 100, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['thrown-20'], 'rarity' => 'common',
    ],
    'war-flail' => [
      'id' => 'war-flail', 'name' => 'War Flail', 'category' => 'martial',
      'damage_dice' => '1d10', 'damage_type' => 'B', 'weapon_group' => 'flail',
      'price_cp' => 200, 'bulk' => 2, 'hands' => 2, 'range' => NULL, 'reload' => NULL,
      'traits' => ['disarm', 'sweep', 'trip'], 'rarity' => 'common',
    ],
    'warhammer' => [
      'id' => 'warhammer', 'name' => 'Warhammer', 'category' => 'martial',
      'damage_dice' => '1d8', 'damage_type' => 'B', 'weapon_group' => 'hammer',
      'price_cp' => 100, 'bulk' => 1, 'hands' => 1, 'range' => NULL, 'reload' => NULL,
      'traits' => ['shove'], 'rarity' => 'common',
    ],
    // ---- Martial Ranged ----
    'longbow' => [
      'id' => 'longbow', 'name' => 'Longbow', 'category' => 'martial',
      'damage_dice' => '1d8', 'damage_type' => 'P', 'weapon_group' => 'bow',
      'price_cp' => 600, 'bulk' => 2, 'hands' => '1+', 'range' => 100, 'reload' => 0,
      'traits' => ['deadly-d10', 'volley-30'], 'rarity' => 'common',
    ],
    'composite-shortbow' => [
      'id' => 'composite-shortbow', 'name' => 'Composite Shortbow', 'category' => 'martial',
      'damage_dice' => '1d6', 'damage_type' => 'P', 'weapon_group' => 'bow',
      'price_cp' => 1400, 'bulk' => 1, 'hands' => '1+', 'range' => 60, 'reload' => 0,
      'traits' => ['deadly-d10', 'propulsive'], 'rarity' => 'common',
    ],
    'composite-longbow' => [
      'id' => 'composite-longbow', 'name' => 'Composite Longbow', 'category' => 'martial',
      'damage_dice' => '1d8', 'damage_type' => 'P', 'weapon_group' => 'bow',
      'price_cp' => 2000, 'bulk' => 2, 'hands' => '1+', 'range' => 100, 'reload' => 0,
      'traits' => ['deadly-d10', 'propulsive', 'volley-30'], 'rarity' => 'common',
    ],
  ];

  /**
   * Weapon traits with mechanical behavior definitions (CRB Chapter 6).
   */
  public const WEAPON_TRAITS_CATALOG = [
    'agile'        => 'MAP is –4/–8 instead of –5/–10 for this weapon.',
    'backswing'    => 'On a miss, +1 circumstance bonus to next attack with this weapon this turn.',
    'deadly'       => 'On a critical hit, roll the listed extra die in addition to doubled damage.',
    'disarm'       => 'Can attempt to Disarm with this weapon; +1 bonus if using two hands.',
    'fatal'        => 'On a critical hit, change the weapon die to the listed size and roll it twice.',
    'finesse'      => 'Can use Str or Dex modifier for attack rolls (the higher one).',
    'forceful'     => '+1 damage on second hit; +2 on third+ hit (same target, same turn).',
    'free-hand'    => 'Hand wielding this weapon is still considered free for grappling etc.',
    'jousting'     => 'On horseback, deal extra damage using the listed die.',
    'monk'         => 'A monk with this weapon can use monk class features with it.',
    'nonlethal'    => 'Attacks with this weapon set downed foes to 0 HP instead of killing them.',
    'parry'        => 'Spend 1 action to gain +1 circumstance bonus to AC until start of next turn.',
    'propulsive'   => 'Add half (positive) or full (negative) Str modifier to damage.',
    'reach'        => 'Attacks targets 10 ft away (instead of 5 ft).',
    'shove'        => 'Can attempt to Shove with this weapon.',
    'sweep'        => 'After attacking one target, gain +1 circumstance bonus to attacks vs other targets until end of turn.',
    'thrown'       => 'Can be thrown as a ranged attack; add Str modifier to thrown damage.',
    'trip'         => 'Can attempt to Trip with this weapon.',
    'twin'         => 'Gain +1 circumstance bonus to damage rolls against a target hit by the other twin weapon this turn.',
    'two-hand'     => 'Use two hands to deal damage using the listed larger die.',
    'unarmed'      => 'This weapon is a part of your body; can never be disarmed.',
    'versatile'    => 'Can deal the listed alternative damage type instead of the normal one.',
    'volley'       => 'Within listed range, attacks take –2 penalty.',
  ];

  /**
   * Combat rules for ranged weapons and MAP (CRB Chapter 6).
   */
  public const RANGED_COMBAT_RULES = [
    'range_increment_penalty' => -2,
    'range_increment_max'     => 6,
    'map_standard'            => [-5, -10],
    'map_agile'               => [-4, -8],
    'map_off_turn'            => 'MAP does not apply to off-turn attacks (reactions).',
    'unarmed_default'         => 'fist',
    'improvised_weapon'       => [
      'category'      => 'simple',
      'item_penalty'  => -2,
      'damage'        => 'GM-adjudicated',
    ],
    'critical_hit'            => 'Double all damage components; Striking rune adds extra weapon dice.',
    'striking_runes'          => [
      'striking'       => ['extra_dice' => 1, 'total_dice' => 2],
      'greater'        => ['extra_dice' => 2, 'total_dice' => 3],
      'major'          => ['extra_dice' => 3, 'total_dice' => 4],
    ],
    'ability_modifier_routing' => [
      'melee_default'  => 'str',
      'melee_finesse'  => 'str_or_dex_higher',
      'ranged'         => 'dex',
      'thrown'         => 'str',
      'propulsive'     => 'half_str_positive_or_full_str_negative',
    ],
    'damage_die_progression'   => ['d4', 'd6', 'd8', 'd10', 'd12'],
    'damage_die_max'           => 'd12',
    'damage_die_increase_limit'=> 1,
  ];

  /**
   * Armor catalog (CRB Chapter 6, p.274-276).
   * Fields: id, name, category (unarmored/light/medium/heavy),
   *   ac_bonus, dex_cap (null=unlimited), check_penalty, speed_penalty,
   *   str_threshold, bulk, price_cp, armor_group, traits[], rarity, notes.
   */
  public const ARMOR_CATALOG = [
    'unarmored' => [
      'id' => 'unarmored', 'name' => 'Unarmored', 'category' => 'unarmored',
      'ac_bonus' => 0, 'dex_cap' => NULL, 'check_penalty' => 0, 'speed_penalty' => 0,
      'str_threshold' => 0, 'bulk' => 0, 'price_cp' => 0, 'armor_group' => NULL,
      'traits' => [], 'rarity' => 'common',
    ],
    'explorers-clothing' => [
      'id' => 'explorers-clothing', 'name' => "Explorer's Clothing", 'category' => 'light',
      'ac_bonus' => 0, 'dex_cap' => 5, 'check_penalty' => 0, 'speed_penalty' => 0,
      'str_threshold' => 10, 'bulk' => 0, 'price_cp' => 10, 'armor_group' => 'cloth',
      'traits' => ['comfort'], 'rarity' => 'common',
      'note' => 'Comfort trait: check penalty does not apply to the wearer\'s ability to use skills; can sleep in it.',
    ],
    'padded-armor' => [
      'id' => 'padded-armor', 'name' => 'Padded Armor', 'category' => 'light',
      'ac_bonus' => 1, 'dex_cap' => 8, 'check_penalty' => 0, 'speed_penalty' => 0,
      'str_threshold' => 10, 'bulk' => 'L', 'price_cp' => 20, 'armor_group' => 'cloth',
      'traits' => ['comfort'], 'rarity' => 'common',
    ],
    'leather-armor' => [
      'id' => 'leather-armor', 'name' => 'Leather Armor', 'category' => 'light',
      'ac_bonus' => 1, 'dex_cap' => 4, 'check_penalty' => -1, 'speed_penalty' => 0,
      'str_threshold' => 10, 'bulk' => 1, 'price_cp' => 200, 'armor_group' => 'leather',
      'traits' => [], 'rarity' => 'common',
    ],
    'studded-leather' => [
      'id' => 'studded-leather', 'name' => 'Studded Leather', 'category' => 'light',
      'ac_bonus' => 2, 'dex_cap' => 3, 'check_penalty' => -1, 'speed_penalty' => 0,
      'str_threshold' => 12, 'bulk' => 1, 'price_cp' => 300, 'armor_group' => 'leather',
      'traits' => [], 'rarity' => 'common',
    ],
    'chain-shirt' => [
      'id' => 'chain-shirt', 'name' => 'Chain Shirt', 'category' => 'light',
      'ac_bonus' => 2, 'dex_cap' => 3, 'check_penalty' => -1, 'speed_penalty' => 0,
      'str_threshold' => 12, 'bulk' => 1, 'price_cp' => 500, 'armor_group' => 'chain',
      'traits' => ['noisy'], 'rarity' => 'common',
    ],
    'hide-armor' => [
      'id' => 'hide-armor', 'name' => 'Hide Armor', 'category' => 'medium',
      'ac_bonus' => 3, 'dex_cap' => 2, 'check_penalty' => -2, 'speed_penalty' => -5,
      'str_threshold' => 14, 'bulk' => 2, 'price_cp' => 200, 'armor_group' => 'leather',
      'traits' => [], 'rarity' => 'common',
    ],
    'scale-mail' => [
      'id' => 'scale-mail', 'name' => 'Scale Mail', 'category' => 'medium',
      'ac_bonus' => 4, 'dex_cap' => 1, 'check_penalty' => -2, 'speed_penalty' => -5,
      'str_threshold' => 14, 'bulk' => 2, 'price_cp' => 400, 'armor_group' => 'composite',
      'traits' => [], 'rarity' => 'common',
    ],
    'chain-mail' => [
      'id' => 'chain-mail', 'name' => 'Chain Mail', 'category' => 'medium',
      'ac_bonus' => 4, 'dex_cap' => 1, 'check_penalty' => -2, 'speed_penalty' => -5,
      'str_threshold' => 16, 'bulk' => 2, 'price_cp' => 600, 'armor_group' => 'chain',
      'traits' => ['noisy'], 'rarity' => 'common',
    ],
    'breastplate' => [
      'id' => 'breastplate', 'name' => 'Breastplate', 'category' => 'medium',
      'ac_bonus' => 4, 'dex_cap' => 1, 'check_penalty' => -2, 'speed_penalty' => -5,
      'str_threshold' => 16, 'bulk' => 2, 'price_cp' => 800, 'armor_group' => 'plate',
      'traits' => ['bulwark'], 'rarity' => 'common',
    ],
    'splint-mail' => [
      'id' => 'splint-mail', 'name' => 'Splint Mail', 'category' => 'heavy',
      'ac_bonus' => 5, 'dex_cap' => 1, 'check_penalty' => -3, 'speed_penalty' => -10,
      'str_threshold' => 16, 'bulk' => 3, 'price_cp' => 1300, 'armor_group' => 'composite',
      'traits' => [], 'rarity' => 'common',
    ],
    'half-plate' => [
      'id' => 'half-plate', 'name' => 'Half Plate', 'category' => 'heavy',
      'ac_bonus' => 5, 'dex_cap' => 1, 'check_penalty' => -3, 'speed_penalty' => -10,
      'str_threshold' => 16, 'bulk' => 3, 'price_cp' => 1800, 'armor_group' => 'plate',
      'traits' => ['bulwark'], 'rarity' => 'common',
      'note' => 'Price includes an undercoat of padded armor.',
    ],
    'full-plate' => [
      'id' => 'full-plate', 'name' => 'Full Plate', 'category' => 'heavy',
      'ac_bonus' => 6, 'dex_cap' => 0, 'check_penalty' => -3, 'speed_penalty' => -10,
      'str_threshold' => 18, 'bulk' => 4, 'price_cp' => 3000, 'armor_group' => 'plate',
      'traits' => ['bulwark'], 'rarity' => 'common',
      'note' => 'Price includes padded armor undercoat and gauntlets.',
    ],
  ];

  /**
   * Armor rules: AC formula, donning, Strength threshold, check penalty.
   * Source: CRB Chapter 6, p.274-275.
   */
  public const ARMOR_RULES = [
    'ac_formula'          => '10 + min(Dex mod, Dex Cap) + proficiency bonus + item bonus + other bonuses + penalties',
    'proficiency_categories' => ['unarmored', 'light', 'medium', 'heavy'],
    'donning_time'        => ['light' => '1 minute', 'medium' => '5 minutes', 'heavy' => '5 minutes'],
    'removing_time'       => ['light' => '1 minute', 'medium' => '1 minute', 'heavy' => '1 minute'],
    'donning_with_help'   => 'Donning time is halved when someone assists.',
    'str_threshold_effect'=> 'Meeting the Strength threshold removes the check penalty and reduces the speed penalty by 5 ft.',
    'check_penalty_exemption' => 'Armor check penalty is not applied to actions with the attack trait.',
    'armor_traits' => [
      'bulwark'  => 'When critically hit, can use reaction to reduce damage (requires armor group specialization to activate).',
      'comfort'  => 'No check penalty; can be slept in; no Strength threshold for speed.',
      'flexible' => 'Armor\'s check penalty does not apply to Acrobatics and Athletics.',
      'noisy'    => 'Armor is loud: –2 circumstance penalty to Stealth checks while worn.',
    ],
  ];

  /**
   * Shield catalog (CRB Chapter 6, p.277-278).
   * Fields: id, name, price_cp, ac_bonus (when raised), hardness, hp, bt,
   *   speed_penalty (when held, not just raised), bulk, traits[], notes.
   */
  public const SHIELD_CATALOG = [
    'buckler' => [
      'id' => 'buckler', 'name' => 'Buckler',
      'price_cp' => 100, 'ac_bonus' => 1, 'hardness' => 3, 'hp' => 6, 'bt' => 3,
      'speed_penalty' => 0, 'bulk' => 'L',
      'traits' => [],
      'note' => 'Strapped to forearm; does not occupy the hand. Can Raise Shield while the hand is free or holding a light non-weapon item.',
    ],
    'wooden-shield' => [
      'id' => 'wooden-shield', 'name' => 'Wooden Shield',
      'price_cp' => 100, 'ac_bonus' => 2, 'hardness' => 3, 'hp' => 12, 'bt' => 6,
      'speed_penalty' => 0, 'bulk' => 1,
      'traits' => [],
    ],
    'steel-shield' => [
      'id' => 'steel-shield', 'name' => 'Steel Shield',
      'price_cp' => 200, 'ac_bonus' => 2, 'hardness' => 5, 'hp' => 20, 'bt' => 10,
      'speed_penalty' => 0, 'bulk' => 1,
      'traits' => [],
    ],
    'tower-shield' => [
      'id' => 'tower-shield', 'name' => 'Tower Shield',
      'price_cp' => 1000, 'ac_bonus' => 2, 'ac_bonus_cover' => 4, 'hardness' => 5, 'hp' => 20, 'bt' => 10,
      'speed_penalty' => -5, 'bulk' => 4,
      'traits' => ['tower'],
      'note' => 'Speed penalty applies whenever held (not only when raised). With Take Cover: AC bonus increases to +4 and provides standard cover to nearby allies.',
    ],
  ];

  /**
   * Shield rules (CRB Chapter 6, p.277-278).
   */
  public const SHIELD_RULES = [
    'bonus_type'       => 'circumstance',
    'bonus_applies'    => 'Only when Raised via the Raise a Shield action; not passive.',
    'speed_penalty_timing' => 'Tower shield speed penalty applies whenever held (not only when raised).',
    'shield_block'     => 'Reduce damage by shield\'s Hardness; remainder damages both character and shield equally.',
    'rune_restriction' => 'Shields cannot have potency/striking/resilient runes. Boss and spikes can.',
    'shield_attacks'   => 'Shield bash/boss/spikes use weapon rules.',
  ];

  /**
   * Adventuring gear catalog (CRB Chapter 6).
   * Fields: id, name, price_cp, bulk, category, traits/notes as needed.
   */
  public const ADVENTURING_GEAR_CATALOG = [
    'adventurers-pack' => [
      'id' => 'adventurers-pack', 'name' => "Adventurer's Pack",
      'price_cp' => 150, 'bulk' => 1, 'level' => 0,
      'contents' => ['backpack', 'bedroll', 'chalk-10', 'flint-and-steel', 'rope-50ft', 'rations-2-weeks', 'soap', 'torches-5', 'waterskin'],
      'note' => 'Complete starter kit: backpack + bedroll + chalk (×10) + flint & steel + rope (50 ft) + 2 weeks rations + soap + torches (×5) + waterskin.',
    ],
    'backpack' => [
      'id' => 'backpack', 'name' => 'Backpack',
      'price_cp' => 10, 'bulk' => 'L', 'level' => 0,
      'container' => TRUE, 'capacity_bulk' => 4,
    ],
    'bedroll' => [
      'id' => 'bedroll', 'name' => 'Bedroll',
      'price_cp' => 2, 'bulk' => 'L', 'level' => 0,
    ],
    'caltrops' => [
      'id' => 'caltrops', 'name' => 'Caltrops',
      'price_cp' => 30, 'bulk' => 'L', 'level' => 0,
      'effect' => 'First creature entering covered square: DC 14 Acrobatics or take 1d4 P + 1 persistent bleed + –5 ft Speed. Interact action to remove.',
    ],
    'chalk' => [
      'id' => 'chalk', 'name' => 'Chalk (10)',
      'price_cp' => 1, 'bulk' => '-', 'level' => 0,
    ],
    'climbing-kit' => [
      'id' => 'climbing-kit', 'name' => 'Climbing Kit',
      'price_cp' => 100, 'bulk' => 1, 'level' => 0,
      'effect' => 'Allows wall attachment at half Speed. Extreme Climbing Kit (7 gp): +1 item bonus to Climb checks.',
      'variants' => [
        'standard'  => ['price_cp' => 100, 'climb_bonus' => 0],
        'extreme'   => ['price_cp' => 700, 'climb_bonus' => 1],
      ],
    ],
    'compass' => [
      'id' => 'compass', 'name' => 'Compass',
      'price_cp' => 100, 'bulk' => '-', 'level' => 0,
      'effect' => 'Without a compass: –2 penalty to Sense Direction. Lensatic Compass (5 gp): +1 item bonus.',
      'variants' => [
        'standard' => ['price_cp' => 100, 'sense_direction_bonus' => 0],
        'lensatic' => ['price_cp' => 500, 'sense_direction_bonus' => 1],
      ],
    ],
    'crowbar' => [
      'id' => 'crowbar', 'name' => 'Crowbar',
      'price_cp' => 50, 'bulk' => 1, 'level' => 0,
      'effect' => 'Removes the –2 item penalty to Force Open. Levered Crowbar (5 gp): +1 item bonus to Force Open.',
      'variants' => [
        'standard' => ['price_cp' => 50, 'force_open_bonus' => 0],
        'levered'  => ['price_cp' => 500, 'force_open_bonus' => 1],
      ],
    ],
    'disguise-kit' => [
      'id' => 'disguise-kit', 'name' => 'Disguise Kit',
      'price_cp' => 200, 'bulk' => 'L', 'level' => 0,
      'worn' => TRUE, 'worn_bulk_limit' => 2,
      'effect' => 'Required for Impersonate action. Elite version (5 gp): +1 item bonus.',
      'variants' => [
        'standard' => ['price_cp' => 200, 'impersonate_bonus' => 0],
        'elite'    => ['price_cp' => 500, 'impersonate_bonus' => 1],
      ],
    ],
    'flint-and-steel' => [
      'id' => 'flint-and-steel', 'name' => 'Flint and Steel',
      'price_cp' => 5, 'bulk' => '-', 'level' => 0,
    ],
    'formula-book' => [
      'id' => 'formula-book', 'name' => 'Formula Book (blank)',
      'price_cp' => 100, 'bulk' => 'L', 'level' => 0,
      'capacity_formulas' => 100,
      'note' => 'Holds up to 100 formula entries. Required by Alchemists.',
    ],
    'grappling-hook' => [
      'id' => 'grappling-hook', 'name' => 'Grappling Hook',
      'price_cp' => 10, 'bulk' => 'L', 'level' => 0,
      'effect' => 'Thrown with an attack roll (GM typically sets DC 20). Critical failure: appears anchored but falls at midpoint.',
    ],
    'healers-tools' => [
      'id' => 'healers-tools', 'name' => "Healer's Tools",
      'price_cp' => 500, 'bulk' => 1, 'level' => 0,
      'worn' => TRUE, 'worn_bulk_limit' => 2,
      'effect' => 'Required for First Aid, Treat Disease, Treat Poison, and Treat Wounds actions.',
      'variants' => [
        'standard' => ['price_cp' => 500, 'bulk' => 1, 'medicine_bonus' => 0],
        'expanded' => ['price_cp' => 5000, 'bulk' => 2, 'medicine_bonus' => 1, 'note' => 'Expanded Kit: +1 item bonus to Medicine checks.'],
      ],
    ],
    'holy-symbol-wooden' => [
      'id' => 'holy-symbol-wooden', 'name' => 'Holy Symbol (Wooden)',
      'price_cp' => 10, 'bulk' => '-', 'level' => 0,
      'note' => 'Divine focus for divine spellcasters; must be held in one hand to use.',
      'deity_affiliation' => NULL,
    ],
    'holy-symbol-metal' => [
      'id' => 'holy-symbol-metal', 'name' => 'Holy Symbol (Metal)',
      'price_cp' => 500, 'bulk' => '-', 'level' => 0,
      'note' => 'As wooden, but more durable. Often serves as a backup divine focus.',
      'deity_affiliation' => NULL,
    ],
    'lantern-hooded' => [
      'id' => 'lantern-hooded', 'name' => 'Lantern (Hooded)',
      'price_cp' => 30, 'bulk' => 'L', 'level' => 0,
      'light' => ['bright_ft' => 30, 'dim_ft' => 30, 'fuel_hours' => 6],
    ],
    'lantern-bullseye' => [
      'id' => 'lantern-bullseye', 'name' => 'Lantern (Bullseye)',
      'price_cp' => 70, 'bulk' => 1, 'level' => 0,
      'light' => ['bright_ft' => 60, 'cone' => TRUE, 'dim_ft' => 60, 'fuel_hours' => 6],
    ],
    'lock' => [
      'id' => 'lock', 'name' => 'Lock',
      'price_cp' => 50, 'bulk' => '-', 'level' => 0,
      'variants' => [
        'simple'   => ['price_cp' => 50,   'escape_dc' => 20, 'successes_to_pick' => 2],
        'average'  => ['price_cp' => 100,  'escape_dc' => 25, 'successes_to_pick' => 3],
        'good'     => ['price_cp' => 300,  'escape_dc' => 30, 'successes_to_pick' => 4],
        'superior' => ['price_cp' => 1500, 'escape_dc' => 40, 'successes_to_pick' => 8],
      ],
    ],
    'manacles' => [
      'id' => 'manacles', 'name' => 'Manacles',
      'price_cp' => 100, 'bulk' => '-', 'level' => 0,
      'variants' => [
        'simple'   => ['price_cp' => 100,  'leg_penalty' => -15, 'manipulate_dc' => 5, 'escape_dc' => 18],
        'average'  => ['price_cp' => 300,  'leg_penalty' => -15, 'manipulate_dc' => 5, 'escape_dc' => 20],
        'good'     => ['price_cp' => 1200, 'leg_penalty' => -15, 'manipulate_dc' => 5, 'escape_dc' => 25],
        'superior' => ['price_cp' => 5000, 'leg_penalty' => -15, 'manipulate_dc' => 5, 'escape_dc' => 30],
      ],
      'effect' => 'Leg manacles: –15 ft Speed. Wrist manacles: DC 5 flat check on manipulate actions.',
    ],
    'oil' => [
      'id' => 'oil', 'name' => 'Oil (1 pint)',
      'price_cp' => 1, 'bulk' => 'L', 'level' => 0,
      'uses' => 'Fuels lanterns for 6 hours. As a thrown fire bomb: 1d6 fire, DC 10 ignite check.',
    ],
    'rations' => [
      'id' => 'rations', 'name' => 'Rations (1 week)',
      'price_cp' => 40, 'bulk' => 'L', 'level' => 0,
    ],
    'religious-text' => [
      'id' => 'religious-text', 'name' => 'Religious Text',
      'price_cp' => 20, 'bulk' => 'L', 'level' => 0,
    ],
    'repair-kit' => [
      'id' => 'repair-kit', 'name' => 'Repair Kit',
      'price_cp' => 200, 'bulk' => 2, 'level' => 0,
      'worn' => TRUE, 'worn_bulk_limit' => 2,
      'effect' => 'Required to Repair items.',
      'variants' => [
        'standard' => ['price_cp' => 200, 'repair_bonus' => 0],
        'superb'   => ['price_cp' => 1500, 'repair_bonus' => 1, 'note' => '+1 item bonus to Repair checks.'],
      ],
    ],
    'rope' => [
      'id' => 'rope', 'name' => 'Rope (50 ft)',
      'price_cp' => 50, 'bulk' => 1, 'level' => 0,
      'hardness' => 0, 'hp' => 4, 'bt' => 2,
    ],
    'snare-kit' => [
      'id' => 'snare-kit', 'name' => 'Snare Kit',
      'price_cp' => 500, 'bulk' => 1, 'level' => 0,
      'worn' => TRUE, 'worn_bulk_limit' => 2,
      'effect' => 'Required to Craft snares.',
      'variants' => [
        'standard'   => ['price_cp' => 500, 'craft_snare_bonus' => 0],
        'specialist' => ['price_cp' => 1500, 'craft_snare_bonus' => 1, 'note' => '+1 item bonus to Craft checks for snares.'],
      ],
    ],
    'soap' => [
      'id' => 'soap', 'name' => 'Soap',
      'price_cp' => 2, 'bulk' => '-', 'level' => 0,
    ],
    'spellbook' => [
      'id' => 'spellbook', 'name' => 'Spellbook (blank)',
      'price_cp' => 100, 'bulk' => 'L', 'level' => 0,
      'capacity_spells' => 100,
      'note' => 'Holds up to 100 spell entries. Required by Wizards.',
    ],
    'thieves-tools' => [
      'id' => 'thieves-tools', 'name' => "Thieves' Tools",
      'price_cp' => 300, 'bulk' => 'L', 'level' => 0,
      'worn' => TRUE, 'worn_bulk_limit' => 2,
      'effect' => 'Required for Pick a Lock and Disable a Device actions. Broken picks replaced without Repair action.',
      'variants' => [
        'standard'     => ['price_cp' => 300,  'thievery_bonus' => 0],
        'infiltrator'  => ['price_cp' => 700,  'thievery_bonus' => 1, 'note' => '+1 item bonus to Thievery for locks/devices.'],
        'improvised'   => ['price_cp' => 0,    'thievery_bonus' => -2, 'note' => 'Improvised picks: –2 item penalty to Thievery.'],
      ],
    ],
    'torch' => [
      'id' => 'torch', 'name' => 'Torch',
      'price_cp' => 1, 'bulk' => 'L', 'level' => 0,
      'light' => ['bright_ft' => 20, 'dim_ft' => 20, 'duration_minutes' => 60],
      'improvised_weapon' => ['damage' => '1d4 B + 1 fire', 'penalty' => -2],
    ],
    'waterskin' => [
      'id' => 'waterskin', 'name' => 'Waterskin',
      'price_cp' => 5, 'bulk' => 'L', 'level' => 0,
    ],
  ];

  /**
   * Alchemical gear catalog — 1st-level access items (CRB Chapter 6).
   * consumable = TRUE for single-use items.
   */
  public const ALCHEMICAL_GEAR_CATALOG = [
    // Alchemical Bombs
    'alchemists-fire-lesser' => [
      'id' => 'alchemists-fire-lesser', 'name' => "Alchemist's Fire (Lesser)",
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'bomb', 'weapon_group' => 'bomb',
      'range' => 20, 'activation' => 'Strike',
      'damage' => '1d8 fire + 1 persistent fire', 'splash' => 1, 'splash_type' => 'fire',
    ],
    'acid-flask-lesser' => [
      'id' => 'acid-flask-lesser', 'name' => 'Acid Flask (Lesser)',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'bomb', 'weapon_group' => 'bomb',
      'range' => 20, 'activation' => 'Strike',
      'damage' => '1 acid + 1d6 persistent acid', 'splash' => 1, 'splash_type' => 'acid',
    ],
    'frost-vial-lesser' => [
      'id' => 'frost-vial-lesser', 'name' => 'Frost Vial (Lesser)',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'bomb', 'weapon_group' => 'bomb',
      'range' => 20, 'activation' => 'Strike',
      'damage' => '1d6 cold + 1 persistent cold', 'splash' => 1, 'splash_type' => 'cold',
    ],
    'thunderstone-lesser' => [
      'id' => 'thunderstone-lesser', 'name' => 'Thunderstone (Lesser)',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'bomb', 'weapon_group' => 'bomb',
      'range' => 20, 'activation' => 'Strike',
      'damage' => '1d4 sonic', 'splash' => 1, 'splash_type' => 'sonic',
      'effect_on_failure' => 'Target is deafened for 1 round.',
    ],
    'tanglefoot-bag-lesser' => [
      'id' => 'tanglefoot-bag-lesser', 'name' => 'Tanglefoot Bag (Lesser)',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'bomb', 'weapon_group' => 'bomb',
      'range' => 20, 'activation' => 'Strike',
      'effect_on_failure' => 'Target gains clumsy 1 for 1 minute.',
    ],
    'smokestick-lesser' => [
      'id' => 'smokestick-lesser', 'name' => 'Smokestick (Lesser)',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'bomb', 'weapon_group' => 'bomb',
      'range' => 20, 'activation' => 'Strike',
      'effect' => '10-ft radius smoke cloud for 1 minute; concealment within.',
    ],
    // Alchemical Tools/Elixirs
    'sunrod' => [
      'id' => 'sunrod', 'name' => 'Sunrod',
      'level' => 1, 'price_cp' => 30, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'alchemical-tool',
      'light' => ['bright_ft' => 20, 'dim_ft' => 20, 'duration_minutes' => 10],
    ],
    'elixir-of-life-minor' => [
      'id' => 'elixir-of-life-minor', 'name' => 'Elixir of Life (Minor)',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'elixir', 'activation' => 'Interact (drink)',
      'healing' => '1d6 HP',
    ],
    'antidote-lesser' => [
      'id' => 'antidote-lesser', 'name' => 'Antidote (Lesser)',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'elixir', 'activation' => 'Interact (drink)',
      'effect' => '+2 circumstance bonus to saves vs. poison for 1 hour.',
    ],
    'antiplague-lesser' => [
      'id' => 'antiplague-lesser', 'name' => 'Antiplague (Lesser)',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'elixir', 'activation' => 'Interact (drink)',
      'effect' => '+2 circumstance bonus to saves vs. disease for 1 hour.',
    ],
    'eagle-eye-elixir-lesser' => [
      'id' => 'eagle-eye-elixir-lesser', 'name' => 'Eagle Eye Elixir (Lesser)',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'elixir', 'activation' => 'Interact (drink)',
      'effect' => '+2 circumstance bonus to Perception checks for 1 minute.',
    ],
  ];

  /**
   * Magical gear catalog — 1st-level access items (CRB Chapter 6).
   */
  public const MAGICAL_GEAR_CATALOG = [
    'holy-water' => [
      'id' => 'holy-water', 'name' => 'Holy Water',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'consumable', 'weapon_group' => 'bomb',
      'range' => 20, 'activation' => 'Strike',
      'damage' => '1d6 spirit (undead/fiends)', 'splash' => 1,
    ],
    'unholy-water' => [
      'id' => 'unholy-water', 'name' => 'Unholy Water',
      'level' => 1, 'price_cp' => 300, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'consumable', 'weapon_group' => 'bomb',
      'range' => 20, 'activation' => 'Strike',
      'damage' => '1d6 spirit (celestials)', 'splash' => 1,
    ],
    'potion-of-healing-lesser' => [
      'id' => 'potion-of-healing-lesser', 'name' => 'Potion of Healing (Lesser)',
      'level' => 1, 'price_cp' => 400, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'potion', 'activation' => 'Interact (drink)',
      'healing' => '1d8 HP',
    ],
    'scroll-1st-level' => [
      'id' => 'scroll-1st-level', 'name' => 'Scroll (1st-Level Spell)',
      'level' => 1, 'price_cp' => 400, 'bulk' => 'L', 'rarity' => 'common',
      'consumable' => TRUE, 'type' => 'scroll',
      'note' => 'Contains a single 1st-level common spell. Activation: cast the contained spell.',
    ],
  ];

  // -------------------------------------------------------------------------
  // Chapter 6 Equipment — Helper Methods
  // -------------------------------------------------------------------------

  /**
   * Return the sell price in cp for an item.
   * Standard items sell for half price; exceptions sell at full price.
   *
   * @param int    $price_cp   Item purchase price in copper pieces.
   * @param string $item_type  Item type key (e.g. 'standard', 'coin', 'gem').
   */
  public static function itemSellPrice(int $price_cp, string $item_type = 'standard'): int {
    if (in_array($item_type, self::ITEM_SELL_EXCEPTIONS, TRUE)) {
      return $price_cp;
    }
    return (int) floor($price_cp / 2);
  }

  /**
   * Return bulk/price scaling multipliers for a given creature size.
   *
   * @param string $size   Size key: tiny, small, medium, large, huge, gargantuan.
   * @param string $field  'bulk_multiplier' or 'price_multiplier'.
   *
   * @return float  Multiplier value.
   */
  public static function sizeItemScaling(string $size, string $field = 'bulk_multiplier'): float {
    return (float) (self::SIZE_ITEM_SCALING[$size][$field] ?? 1.0);
  }

  /**
   * Determine if an item requires access grant based on its rarity.
   *
   * @param string $rarity  'common', 'uncommon', 'rare', or 'unique'.
   *
   * @return bool  TRUE if an explicit access grant is required.
   */
  public static function rarityRequiresAccess(string $rarity): bool {
    return (bool) (self::RARITY_RULES[$rarity]['requires_access'] ?? TRUE);
  }

  public static function getWeaponGroupOptions(): array {
    $groups = [];
    foreach (self::WEAPON_CATALOG as $weapon) {
      $group = strtolower(trim((string) ($weapon['weapon_group'] ?? $weapon['group'] ?? '')));
      if ($group !== '') {
        $groups[$group] = ucwords(str_replace(['-', '_'], ' ', $group));
      }
    }
    ksort($groups, SORT_STRING);
    return $groups;
  }

  /**
   * PF2e Barding catalog (CRB Chapter 6).
   * Barding is animal armor: no rune slots; Strength requirement applies.
   * Price and Bulk scale by mount size relative to Medium baseline.
   * Size multipliers: Small ×0.5, Medium ×1, Large ×2, Huge ×4.
   */
  public const BARDING_CATALOG = [
    'leather-barding' => [
      'id'         => 'leather-barding',
      'name'       => 'Leather Barding',
      'armor_type' => 'barding',
      'rune_slots' => 0,
      'ac_bonus'   => 1,
      'dex_cap'    => 4,
      'check_penalty' => 0,
      'strength'   => 10,
      'base_price_cp' => 200,   // 2 gp (Medium)
      'base_bulk'   => 1,
      'size_price_multipliers' => ['Small' => 0.5, 'Medium' => 1, 'Large' => 2, 'Huge' => 4],
    ],
    'hide-barding' => [
      'id'         => 'hide-barding',
      'name'       => 'Hide Barding',
      'armor_type' => 'barding',
      'rune_slots' => 0,
      'ac_bonus'   => 3,
      'dex_cap'    => 2,
      'check_penalty' => -2,
      'strength'   => 14,
      'base_price_cp' => 400,   // 4 gp (Medium)
      'base_bulk'   => 3,
      'size_price_multipliers' => ['Small' => 0.5, 'Medium' => 1, 'Large' => 2, 'Huge' => 4],
    ],
    'chain-barding' => [
      'id'         => 'chain-barding',
      'name'       => 'Chain Barding',
      'armor_type' => 'barding',
      'rune_slots' => 0,
      'ac_bonus'   => 4,
      'dex_cap'    => 1,
      'check_penalty' => -2,
      'strength'   => 16,
      'base_price_cp' => 6000,  // 60 gp (Medium)
      'base_bulk'   => 4,
      'size_price_multipliers' => ['Small' => 0.5, 'Medium' => 1, 'Large' => 2, 'Huge' => 4],
    ],
    'plate-barding' => [
      'id'         => 'plate-barding',
      'name'       => 'Plate Barding',
      'armor_type' => 'barding',
      'rune_slots' => 0,
      'ac_bonus'   => 6,
      'dex_cap'    => 0,
      'check_penalty' => -3,
      'strength'   => 18,
      'base_price_cp' => 150000, // 1500 gp (Medium)
      'base_bulk'   => 5,
      'size_price_multipliers' => ['Small' => 0.5, 'Medium' => 1, 'Large' => 2, 'Huge' => 4],
    ],
  ];

  /**
   * Calculate barding price in copper pieces for a given size.
   */

  public static function bardingPrice(string $barding_id, string $size = 'Medium'): int {
    $entry = self::BARDING_CATALOG[$barding_id] ?? NULL;
    if ($entry === NULL) {
      throw new \InvalidArgumentException("Unknown barding id: {$barding_id}");
    }
    $multiplier = $entry['size_price_multipliers'][$size] ?? 1;
    return (int) round($entry['base_price_cp'] * $multiplier);
  }

  /**
   * Rune system data: fundamental runes, property rune rules, etching/transfer rules.
   *
   * Structure:
   *   RUNE_SYSTEM['fundamental']['weapon'] — potency and striking runes
   *   RUNE_SYSTEM['fundamental']['armor']  — armor potency and resilient runes
   *   RUNE_SYSTEM['property_rules']        — slot limits, stacking, orphan behavior
   *   RUNE_SYSTEM['etching']               — Craft activity rules
   *   RUNE_SYSTEM['transfer']              — Transfer rules + upgrade pricing
   */
  public const RUNE_SYSTEM = [
    'fundamental' => [
      'weapon' => [
        'potency' => [
          ['id' => 'weapon-potency-1', 'name' => '+1 Weapon Potency', 'bonus' => 1, 'property_slots' => 1, 'level' => 2,  'price_gp' => 35],
          ['id' => 'weapon-potency-2', 'name' => '+2 Weapon Potency', 'bonus' => 2, 'property_slots' => 2, 'level' => 10, 'price_gp' => 935],
          ['id' => 'weapon-potency-3', 'name' => '+3 Weapon Potency', 'bonus' => 3, 'property_slots' => 3, 'level' => 16, 'price_gp' => 8935],
        ],
        'striking' => [
          ['id' => 'striking',         'name' => 'Striking',         'damage_dice' => 2, 'level' => 4,  'price_gp' => 65],
          ['id' => 'greater-striking', 'name' => 'Greater Striking', 'damage_dice' => 3, 'level' => 12, 'price_gp' => 1065],
          ['id' => 'major-striking',   'name' => 'Major Striking',   'damage_dice' => 4, 'level' => 19, 'price_gp' => 31065],
        ],
      ],
      'armor' => [
        'potency' => [
          ['id' => 'armor-potency-1', 'name' => '+1 Armor Potency', 'ac_bonus' => 1, 'property_slots' => 1, 'level' => 5,  'price_gp' => 160],
          ['id' => 'armor-potency-2', 'name' => '+2 Armor Potency', 'ac_bonus' => 2, 'property_slots' => 2, 'level' => 11, 'price_gp' => 1060],
          ['id' => 'armor-potency-3', 'name' => '+3 Armor Potency', 'ac_bonus' => 3, 'property_slots' => 3, 'level' => 18, 'price_gp' => 20560],
        ],
        'resilient' => [
          ['id' => 'resilient',         'name' => 'Resilient',         'save_bonus' => 1, 'level' => 8,  'price_gp' => 340],
          ['id' => 'greater-resilient', 'name' => 'Greater Resilient', 'save_bonus' => 2, 'level' => 14, 'price_gp' => 3440],
          ['id' => 'major-resilient',   'name' => 'Major Resilient',   'save_bonus' => 3, 'level' => 20, 'price_gp' => 49440],
        ],
      ],
    ],
    'property_rules' => [
      'slots_require_potency_rune'  => TRUE,
      'slots_without_potency'       => 0,
      'slots_equal_potency_value'   => TRUE,
      'specific_locked_max_slots'   => 0,
      'duplicate_property_rule'     => 'only_higher_level_applies',
      'energy_resistance_exception' => 'different_damage_types_all_apply',
      'orphaned_rune_behavior'      => 'dormant_until_compatible_potency_present',
    ],
    'etching' => [
      'activity'        => 'Craft (downtime)',
      'requires_feats'  => ['Magical Crafting'],
      'requires_formula' => TRUE,
      'requires_possession' => TRUE,
      'runes_per_activity' => 1,
    ],
    'transfer' => [
      'activity'           => 'Craft (Transfer Rune)',
      'dc'                 => 'rune level',
      'cost_pct_of_price'  => 10,
      'minimum_days'       => 1,
      'from_runestone_cost' => 0,
      'incompatible_result' => 'automatic critical failure (no cost charged)',
      'category_restriction' => 'fundamental <-> fundamental only; property <-> property only',
    ],
    'upgrade' => [
      'cost_formula' => '(new rune price) - (existing rune price)',
      'dc'           => 'new rune level',
    ],
  ];

  /**
   * Precious materials catalog: grades, Crafting skill requirements, Hardness/HP/BT,
   * and special properties per material.
   */
  public const PRECIOUS_MATERIALS = [
    'rules' => [
      'max_materials_per_item' => 1,
      'grades' => [
        'low'      => ['crafting_proficiency' => 'Expert',    'max_item_level' => 8,  'investment_pct' => 10],
        'standard' => ['crafting_proficiency' => 'Master',    'max_item_level' => 15, 'investment_pct' => 25],
        'high'     => ['crafting_proficiency' => 'Legendary', 'max_item_level' => NULL, 'investment_pct' => 100],
      ],
    ],
    'materials' => [
      'adamantine' => [
        'name' => 'Adamantine',
        'grades' => [
          'low'      => ['hardness' => 10, 'hp' => 40, 'bt' => 20],
          'standard' => ['hardness' => 14, 'hp' => 56, 'bt' => 28],
          'high'     => ['hardness' => 20, 'hp' => 80, 'bt' => 40],
        ],
        'special' => 'Bypasses all DR except epic; ignores Hardness of objects up to adamantine hardness rating.',
      ],
      'cold-iron' => [
        'name' => 'Cold Iron',
        'grades' => [
          'low'      => ['hardness' => 9,  'hp' => 36, 'bt' => 18],
          'standard' => ['hardness' => 12, 'hp' => 48, 'bt' => 24],
          'high'     => ['hardness' => 16, 'hp' => 64, 'bt' => 32],
        ],
        'special' => 'Deals additional damage to creatures with the fey trait; bypasses resistances of fey creatures.',
      ],
      'darkwood' => [
        'name' => 'Darkwood',
        'grades' => [
          'low'      => ['hardness' => 5, 'hp' => 20, 'bt' => 10],
          'standard' => ['hardness' => 7, 'hp' => 28, 'bt' => 14],
          'high'     => ['hardness' => 10, 'hp' => 40, 'bt' => 20],
        ],
        'special' => 'Counts as half Bulk (round up). Wooden items only.',
      ],
      'dragonhide' => [
        'name' => 'Dragonhide',
        'grades' => [
          'low'      => ['hardness' => 4,  'hp' => 16, 'bt' => 8],
          'standard' => ['hardness' => 7,  'hp' => 28, 'bt' => 14],
          'high'     => ['hardness' => 10, 'hp' => 40, 'bt' => 20],
        ],
        'special' => 'Grants resistance to the dragon type\'s damage. Shields and armor only.',
      ],
      'mithral' => [
        'name' => 'Mithral',
        'grades' => [
          'low'      => ['hardness' => 9,  'hp' => 36, 'bt' => 18],
          'standard' => ['hardness' => 12, 'hp' => 48, 'bt' => 24],
          'high'     => ['hardness' => 16, 'hp' => 64, 'bt' => 32],
        ],
        'special' => 'Reduces armor check penalty by 1 and armor\'s Strength requirement by 2. Counts as 1 Bulk lighter (minimum L).',
      ],
      'orichalcum' => [
        'name' => 'Orichalcum',
        'grades' => [
          'standard' => ['hardness' => 16, 'hp' => 64, 'bt' => 32],
          'high'     => ['hardness' => 20, 'hp' => 80, 'bt' => 40],
        ],
        'special' => 'Time-dilating. Once per day, the wielder can cast haste on themselves (spell level = 3) as a free action at the start of their turn.',
      ],
      'silver' => [
        'name' => 'Silver',
        'grades' => [
          'low'      => ['hardness' => 7,  'hp' => 28, 'bt' => 14],
          'standard' => ['hardness' => 10, 'hp' => 40, 'bt' => 20],
          'high'     => ['hardness' => 14, 'hp' => 56, 'bt' => 28],
        ],
        'special' => 'Bypasses resistances of creatures with the fiend trait and lycanthropes.',
      ],
      'steel' => [
        'name' => 'Steel (base)',
        'grades' => [
          'thin'     => ['hardness' => 5,  'hp' => 20, 'bt' => 10],
          'standard' => ['hardness' => 9,  'hp' => 36, 'bt' => 18],
          'structure' => ['hardness' => 9, 'hp' => 36, 'bt' => 18],
        ],
        'special' => NULL,
      ],
      'stone' => [
        'name' => 'Stone (base)',
        'grades' => [
          'thin'     => ['hardness' => 4,  'hp' => 16, 'bt' => 8],
          'standard' => ['hardness' => 7,  'hp' => 28, 'bt' => 14],
          'structure' => ['hardness' => 14, 'hp' => 56, 'bt' => 28],
        ],
        'special' => NULL,
      ],
      'wood' => [
        'name' => 'Wood (base)',
        'grades' => [
          'thin'      => ['hardness' => 3, 'hp' => 12, 'bt' => 6],
          'standard'  => ['hardness' => 5, 'hp' => 20, 'bt' => 10],
          'structure' => ['hardness' => 10, 'hp' => 40, 'bt' => 20],
        ],
        'special' => NULL,
      ],
    ],
  ];

  /**
   * PF2E starting equipment by class.
   * Each class entry lists the standard starting gear at level 1.
   * Items reference IDs from EquipmentCatalogService::CATALOG.
   */
  public const STARTING_EQUIPMENT = [
    'fighter' => [
      'weapons'  => ['longsword', 'dagger'],
      'armor'    => ['scale-mail'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'torch', 'flint-steel'],
      'currency' => ['gp' => 15],
      'note'     => 'Scale mail + longsword + dagger is the standard fighter kit.',
    ],
    'rogue' => [
      'weapons'  => ['shortsword', 'dagger', 'shortbow'],
      'armor'    => ['leather-armor'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'rope', 'waterskin'],
      'currency' => ['gp' => 15],
      'note'     => 'Light armor, quick weapons, climbing gear.',
    ],
    'wizard' => [
      'weapons'  => ['staff', 'dagger'],
      'armor'    => [],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'chalk', 'lantern-hooded', 'oil-pint'],
      'currency' => ['gp' => 15],
      'note'     => 'Wizards rely on spells; minimal mundane kit.',
    ],
    'cleric' => [
      'weapons'  => ['mace', 'dagger'],
      'armor'    => ['chain-shirt'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'torch', 'waterskin'],
      'currency' => ['gp' => 15],
      'note'     => 'Chain shirt and mace, standard healer loadout.',
    ],
    'ranger' => [
      'weapons'  => ['shortsword', 'dagger', 'longbow'],
      'armor'    => ['leather-armor'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'rope', 'flint-steel'],
      'currency' => ['gp' => 15],
      'note'     => 'Longbow + light melee; ranger wilderness kit.',
    ],
    'bard' => [
      'weapons'  => ['rapier', 'dagger'],
      'armor'    => ['leather-armor'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'chalk', 'waterskin'],
      'currency' => ['gp' => 15],
      'note'     => 'Rapier + leather for the performative combatant.',
    ],
    'barbarian' => [
      'weapons'  => ['greataxe', 'dagger'],
      'armor'    => ['hide-armor'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'torch', 'waterskin'],
      'currency' => ['gp' => 15],
      'note'     => 'Two-handed greataxe and hide armor.',
    ],
    'champion' => [
      'weapons'  => ['longsword', 'dagger'],
      'armor'    => ['breastplate'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'torch', 'flint-steel'],
      'currency' => ['gp' => 15],
      'note'     => 'Heavy warrior of faith; breastplate + longsword.',
    ],
    'druid' => [
      'weapons'  => ['staff', 'dagger'],
      'armor'    => ['hide-armor'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'rope', 'flint-steel'],
      'currency' => ['gp' => 15],
      'note'     => 'Nature magic; hide armor, simple weapons.',
    ],
    'monk' => [
      'weapons'  => ['dagger'],
      'armor'    => [],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'torch', 'waterskin'],
      'currency' => ['gp' => 15],
      'note'     => 'Unarmed combatant; no armor needed.',
    ],
    'sorcerer' => [
      'weapons'  => ['dagger'],
      'armor'    => [],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'chalk', 'lantern-hooded'],
      'currency' => ['gp' => 15],
      'note'     => 'Innate magic user; light travel kit.',
    ],
    'alchemist' => [
      'weapons'  => ['dagger', 'crossbow'],
      'armor'    => ['leather-armor'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'waterskin', 'flint-steel'],
      'currency' => ['gp' => 15],
      'note'     => 'Crossbow + dagger + leather for the field alchemist.',
    ],
    'investigator' => [
      'weapons'  => ['rapier', 'dagger'],
      'armor'    => ['studded-leather'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'chalk', 'lantern-hooded'],
      'currency' => ['gp' => 15],
      'note'     => 'Finesse + studded leather for the analytical combatant.',
    ],
    'oracle' => [
      'weapons'  => ['mace', 'dagger'],
      'armor'    => ['chain-shirt'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'torch', 'waterskin'],
      'currency' => ['gp' => 15],
      'note'     => 'Divine conduit; chain shirt and mace.',
    ],
    'swashbuckler' => [
      'weapons'  => ['rapier', 'dagger'],
      'armor'    => ['leather-armor'],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'rope', 'chalk'],
      'currency' => ['gp' => 15],
      'note'     => 'Finesse fighter; rapier and light armor.',
    ],
    'witch' => [
      'weapons'  => ['staff', 'dagger'],
      'armor'    => [],
      'gear'     => ['backpack', 'bedroll', 'rations-week', 'chalk', 'oil-pint'],
      'currency' => ['gp' => 15],
      'note'     => 'Patron spellcaster; minimal kit.',
    ],
  ];

  /**
   * Valid item types for filtering.
   */
  const VALID_TYPES = ['weapon', 'armor', 'shield', 'gear', 'alchemical', 'consumable', 'magic', 'snare'];

  /**
   * Valid source book values for filtering.
   * 'all' is a pseudo-value meaning no filter (return all source books).
   */
  const VALID_BOOKS = ['crb', 'apg', 'gmg', 'gng', 'som', 'all'];

  /**
   * Canonical PF2E equipment catalog.
   *
   * Weapons: 5 simple + 5 martial (plus longsword already in JSON catalog)
   * Armor: 3 light + 2 medium + 1 heavy
   * Shields: buckler, wooden shield, steel shield
   * Gear: 10 adventuring items
   *
   * Fields:
   *   id, name, type, category (weapon/armor subcategory), price_gp, bulk
   *   + weapon_stats: {category, group, damage_dice, damage_type, traits[]}
   *   + armor_stats:  {category, ac_bonus, max_dex, check_penalty, speed_penalty, str_req}
   */
  const CATALOG = [

    // =========================================================
    // SIMPLE WEAPONS
    // =========================================================
    'club' => [
      'id'       => 'club',
      'name'     => 'Club',
      'type'     => 'weapon',
      'price_gp' => 0,
      'bulk'     => '1',
      'hands'    => '1',
      'weapon_stats' => [
        'category'    => 'simple',
        'group'       => 'club',
        'damage_dice' => '1d6',
        'damage_type' => 'bludgeoning',
        'traits'      => ['thrown-10'],
      ],
    ],
    'dagger' => [
      'id'       => 'dagger',
      'name'     => 'Dagger',
      'type'     => 'weapon',
      'price_gp' => 0.2,
      'bulk'     => 'L',
      'hands'    => '1',
      'weapon_stats' => [
        'category'    => 'simple',
        'group'       => 'knife',
        'damage_dice' => '1d4',
        'damage_type' => 'piercing',
        'traits'      => ['agile', 'finesse', 'thrown-10', 'versatile S'],
      ],
    ],
    'spear' => [
      'id'       => 'spear',
      'name'     => 'Spear',
      'type'     => 'weapon',
      'price_gp' => 0.1,
      'bulk'     => '1',
      'hands'    => '1',
      'weapon_stats' => [
        'category'    => 'simple',
        'group'       => 'spear',
        'damage_dice' => '1d6',
        'damage_type' => 'piercing',
        'traits'      => ['thrown-20'],
      ],
    ],
    'staff' => [
      'id'       => 'staff',
      'name'     => 'Staff',
      'type'     => 'weapon',
      'price_gp' => 0,
      'bulk'     => '1',
      'hands'    => '1+',
      'weapon_stats' => [
        'category'    => 'simple',
        'group'       => 'club',
        'damage_dice' => '1d4',
        'damage_type' => 'bludgeoning',
        'traits'      => ['two-hand 1d8'],
      ],
    ],
    'crossbow' => [
      'id'       => 'crossbow',
      'name'     => 'Crossbow',
      'type'     => 'weapon',
      'price_gp' => 3,
      'bulk'     => '1',
      'hands'    => '2',
      'weapon_stats' => [
        'category'    => 'simple',
        'group'       => 'bow',
        'damage_dice' => '1d8',
        'damage_type' => 'piercing',
        'range'       => 120,
        'reload'      => '1',
        'traits'      => [],
      ],
    ],

    // =========================================================
    // MARTIAL WEAPONS
    // =========================================================
    'longsword' => [
      'id'       => 'longsword',
      'name'     => 'Longsword',
      'type'     => 'weapon',
      'price_gp' => 1,
      'bulk'     => '1',
      'hands'    => '1+',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'sword',
        'damage_dice' => '1d8',
        'damage_type' => 'slashing',
        'traits'      => ['versatile P'],
      ],
    ],
    'shortsword' => [
      'id'       => 'shortsword',
      'name'     => 'Shortsword',
      'type'     => 'weapon',
      'price_gp' => 0.9,
      'bulk'     => 'L',
      'hands'    => '1',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'sword',
        'damage_dice' => '1d6',
        'damage_type' => 'piercing',
        'traits'      => ['agile', 'finesse', 'versatile S'],
      ],
    ],
    'rapier' => [
      'id'       => 'rapier',
      'name'     => 'Rapier',
      'type'     => 'weapon',
      'price_gp' => 2,
      'bulk'     => '1',
      'hands'    => '1',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'sword',
        'damage_dice' => '1d6',
        'damage_type' => 'piercing',
        'traits'      => ['deadly 1d8', 'disarm', 'finesse'],
      ],
    ],
    'shortbow' => [
      'id'       => 'shortbow',
      'name'     => 'Shortbow',
      'type'     => 'weapon',
      'price_gp' => 3,
      'bulk'     => '1',
      'hands'    => '2',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'bow',
        'damage_dice' => '1d6',
        'damage_type' => 'piercing',
        'range'       => 60,
        'reload'      => '0',
        'traits'      => ['deadly 1d10'],
      ],
    ],
    'battleaxe' => [
      'id'       => 'battleaxe',
      'name'     => 'Battleaxe',
      'type'     => 'weapon',
      'price_gp' => 1,
      'bulk'     => '1',
      'hands'    => '1',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'axe',
        'damage_dice' => '1d8',
        'damage_type' => 'slashing',
        'traits'      => ['sweep'],
      ],
    ],
    'greataxe' => [
      'id'       => 'greataxe',
      'name'     => 'Greataxe',
      'type'     => 'weapon',
      'price_gp' => 2,
      'bulk'     => '2',
      'hands'    => '2',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'axe',
        'damage_dice' => '1d12',
        'damage_type' => 'slashing',
        'traits'      => ['sweep'],
      ],
    ],
    'longbow' => [
      'id'       => 'longbow',
      'name'     => 'Longbow',
      'type'     => 'weapon',
      'price_gp' => 6,
      'bulk'     => '2',
      'hands'    => '2',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'bow',
        'damage_dice' => '1d8',
        'damage_type' => 'piercing',
        'range'       => 100,
        'reload'      => '0',
        'traits'      => ['deadly 1d10', 'volley 30ft'],
      ],
    ],
    'mace' => [
      'id'       => 'mace',
      'name'     => 'Mace',
      'type'     => 'weapon',
      'price_gp' => 1,
      'bulk'     => '1',
      'hands'    => '1',
      'weapon_stats' => [
        'category'    => 'simple',
        'group'       => 'club',
        'damage_dice' => '1d6',
        'damage_type' => 'bludgeoning',
        'traits'      => ['shove'],
      ],
    ],

    // =========================================================
    // LIGHT ARMOR
    // =========================================================
    'leather-armor' => [
      'id'       => 'leather-armor',
      'name'     => 'Leather Armor',
      'type'     => 'armor',
      'price_gp' => 2,
      'bulk'     => '1',
      'armor_stats' => [
        'category'      => 'light',
        'ac_bonus'      => 1,
        'max_dex'       => 5,
        'check_penalty' => 0,
        'speed_penalty' => 0,
        'str_req'       => 0,
      ],
    ],
    'studded-leather' => [
      'id'       => 'studded-leather',
      'name'     => 'Studded Leather',
      'type'     => 'armor',
      'price_gp' => 3,
      'bulk'     => '1',
      'armor_stats' => [
        'category'      => 'light',
        'ac_bonus'      => 2,
        'max_dex'       => 3,
        'check_penalty' => 0,
        'speed_penalty' => 0,
        'str_req'       => 12,
      ],
    ],
    'chain-shirt' => [
      'id'       => 'chain-shirt',
      'name'     => 'Chain Shirt',
      'type'     => 'armor',
      'price_gp' => 5,
      'bulk'     => '1',
      'armor_stats' => [
        'category'      => 'light',
        'ac_bonus'      => 2,
        'max_dex'       => 3,
        'check_penalty' => 0,
        'speed_penalty' => 0,
        'str_req'       => 12,
      ],
    ],

    // =========================================================
    // MEDIUM ARMOR
    // =========================================================
    'scale-mail' => [
      'id'       => 'scale-mail',
      'name'     => 'Scale Mail',
      'type'     => 'armor',
      'price_gp' => 4,
      'bulk'     => '2',
      'armor_stats' => [
        'category'      => 'medium',
        'ac_bonus'      => 3,
        'max_dex'       => 2,
        'check_penalty' => -2,
        'speed_penalty' => -5,
        'str_req'       => 14,
      ],
    ],
    'breastplate' => [
      'id'       => 'breastplate',
      'name'     => 'Breastplate',
      'type'     => 'armor',
      'price_gp' => 8,
      'bulk'     => '2',
      'armor_stats' => [
        'category'      => 'medium',
        'ac_bonus'      => 4,
        'max_dex'       => 3,
        'check_penalty' => -2,
        'speed_penalty' => -5,
        'str_req'       => 16,
      ],
    ],
    'hide-armor' => [
      'id'       => 'hide-armor',
      'name'     => 'Hide Armor',
      'type'     => 'armor',
      'price_gp' => 2,
      'bulk'     => '2',
      'armor_stats' => [
        'category'      => 'medium',
        'ac_bonus'      => 3,
        'max_dex'       => 2,
        'check_penalty' => -2,
        'speed_penalty' => -5,
        'str_req'       => 14,
      ],
    ],

    // =========================================================
    // HEAVY ARMOR
    // =========================================================
    'full-plate' => [
      'id'       => 'full-plate',
      'name'     => 'Full Plate',
      'type'     => 'armor',
      'price_gp' => 30,
      'bulk'     => '4',
      'armor_stats' => [
        'category'      => 'heavy',
        'ac_bonus'      => 6,
        'max_dex'       => 0,
        'check_penalty' => -3,
        'speed_penalty' => -10,
        'str_req'       => 18,
      ],
    ],

    // =========================================================
    // SHIELDS
    // =========================================================
    'buckler' => [
      'id'       => 'buckler',
      'name'     => 'Buckler',
      'type'     => 'shield',
      'price_gp' => 1,
      'bulk'     => 'L',
      'shield_stats' => [
        'ac_bonus'  => 1,
        'hardness'  => 3,
        'hp'        => 6,
        'bt'        => 3,
      ],
    ],
    'wooden-shield' => [
      'id'       => 'wooden-shield',
      'name'     => 'Wooden Shield',
      'type'     => 'shield',
      'price_gp' => 1,
      'bulk'     => '1',
      'shield_stats' => [
        'ac_bonus'  => 2,
        'hardness'  => 3,
        'hp'        => 12,
        'bt'        => 6,
      ],
    ],
    'steel-shield' => [
      'id'       => 'steel-shield',
      'name'     => 'Steel Shield',
      'type'     => 'shield',
      'price_gp' => 2,
      'bulk'     => '1',
      'shield_stats' => [
        'ac_bonus'  => 2,
        'hardness'  => 5,
        'hp'        => 20,
        'bt'        => 10,
      ],
    ],

    // =========================================================
    // ADVENTURING GEAR
    // =========================================================
    'backpack' => [
      'id'       => 'backpack',
      'name'     => 'Backpack',
      'type'     => 'gear',
      'price_gp' => 0.1,
      'bulk'     => 'L',
      'description' => 'Worn on the back; holds up to 4 Bulk of gear. Reduces effective Bulk by 2 for carried items.',
    ],
    'bedroll' => [
      'id'       => 'bedroll',
      'name'     => 'Bedroll',
      'type'     => 'gear',
      'price_gp' => 0.02,
      'bulk'     => 'L',
      'description' => 'A cloth sleeping roll. Counts as adequate bedding for rest.',
    ],
    'rope' => [
      'id'       => 'rope',
      'name'     => 'Rope (50 ft.)',
      'type'     => 'gear',
      'price_gp' => 0.5,
      'bulk'     => 'L',
      'description' => '50 feet of hempen rope. Supports up to 500 lbs.',
    ],
    'torch' => [
      'id'       => 'torch',
      'name'     => 'Torch',
      'type'     => 'gear',
      'price_gp' => 0.01,
      'bulk'     => 'L',
      'description' => 'Burns for 1 hour; provides bright light in a 20-foot radius.',
    ],
    'rations-week' => [
      'id'       => 'rations-week',
      'name'     => 'Rations (1 week)',
      'type'     => 'gear',
      'price_gp' => 0.4,
      'bulk'     => 'L',
      'description' => 'One week of travel rations (hardtack, jerky, dried fruit).',
    ],
    'waterskin' => [
      'id'       => 'waterskin',
      'name'     => 'Waterskin',
      'type'     => 'gear',
      'price_gp' => 0.05,
      'bulk'     => 'L',
      'description' => 'Holds 1 gallon of liquid. Sufficient water for 1 day.',
    ],
    'chalk' => [
      'id'       => 'chalk',
      'name'     => 'Chalk (10 pieces)',
      'type'     => 'gear',
      'price_gp' => 0.01,
      'bulk'     => '-',
      'description' => '10 sticks of chalk for marking dungeon walls.',
    ],
    'flint-steel' => [
      'id'       => 'flint-steel',
      'name'     => 'Flint and Steel',
      'type'     => 'gear',
      'price_gp' => 0.05,
      'bulk'     => '-',
      'description' => 'Starts a fire in about 1 minute. No fuel included.',
    ],
    'lantern-hooded' => [
      'id'       => 'lantern-hooded',
      'name'     => 'Lantern (Hooded)',
      'type'     => 'gear',
      'price_gp' => 0.7,
      'bulk'     => 'L',
      'description' => 'Burns oil; bright light in 30-foot radius, low light 60 feet. Shutter reduces to dim.',
    ],
    'oil-pint' => [
      'id'       => 'oil-pint',
      'name'     => 'Oil (1 pint)',
      'type'     => 'gear',
      'price_gp' => 0.01,
      'bulk'     => 'L',
      'description' => 'Fuel for lanterns or torches; burns for 6 hours in a lantern.',
    ],

    // =========================================================
    // APG WEAPONS (Advanced Player's Guide)
    // =========================================================
    'sword-cane' => [
      'id'       => 'sword-cane',
      'name'     => 'Sword Cane',
      'type'     => 'weapon',
      'source_book' => 'apg',
      'price_gp' => 5,
      'bulk'     => '1',
      'hands'    => '1',
      'concealed_identity' => TRUE,
      'concealed_check'    => 'Exceptional Perception or Investigation check required to identify as weapon during social inspection.',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'sword',
        'damage_dice' => '1d6',
        'damage_type' => 'piercing',
        'traits'      => ['concealable', 'finesse'],
      ],
    ],
    'bola' => [
      'id'       => 'bola',
      'name'     => 'Bola',
      'type'     => 'weapon',
      'source_book' => 'apg',
      'price_gp' => 0.5,
      'bulk'     => 'L',
      'hands'    => '1',
      'on_hit_effect' => [
        'type'        => 'trip_attempt',
        'description' => 'On a successful hit, the attacker may attempt to Trip the target using standard Trip rules (Athletics vs. Reflex DC).',
      ],
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'sling',
        'damage_dice' => '1d6',
        'damage_type' => 'bludgeoning',
        'range'       => 20,
        'reload'      => '0',
        'traits'      => ['nonlethal', 'thrown-20'],
      ],
    ],
    'daikyu' => [
      'id'       => 'daikyu',
      'name'     => 'Daikyu',
      'type'     => 'weapon',
      'source_book' => 'apg',
      'price_gp' => 8,
      'bulk'     => '2',
      'hands'    => '2',
      'mounted_restriction' => [
        'rule'        => 'left_side_only',
        'description' => 'While mounted, can only fire from the left side. Firing from other positions is blocked.',
      ],
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'bow',
        'damage_dice' => '1d8',
        'damage_type' => 'piercing',
        'range'       => 80,
        'reload'      => '0',
        'traits'      => ['propulsive', 'unwieldy'],
      ],
    ],

    // =========================================================
    // APG ADVENTURING GEAR
    // =========================================================
    'detectives-kit' => [
      'id'       => 'detectives-kit',
      'name'     => "Detective's Kit",
      'type'     => 'gear',
      'source_book' => 'apg',
      'price_gp' => 10,
      'bulk'     => '1',
      'item_bonus' => [
        'value'    => 1,
        'applies_to' => ['Recall Knowledge', 'Seek', 'investigation checks', 'examination checks'],
        'type'     => 'item',
      ],
      'description' => "A collection of investigative tools granting a +1 item bonus to Recall Knowledge, Seek, and similar investigation/examination skill checks.",
    ],
    'dueling-cape' => [
      'id'       => 'dueling-cape',
      'name'     => 'Dueling Cape',
      'type'     => 'gear',
      'source_book' => 'apg',
      'price_gp' => 3,
      'bulk'     => 'L',
      'deploy_action' => 'Interact',
      'deployed_bonuses' => [
        ['stat' => 'AC',    'value' => 1, 'type' => 'item'],
        ['stat' => 'Feint', 'value' => 1, 'type' => 'item'],
      ],
      'description' => 'Requires an Interact action to deploy. While deployed, grants a +1 item bonus to AC and a +1 item bonus to Feint checks.',
    ],
    'net' => [
      'id'       => 'net',
      'name'     => 'Net',
      'type'     => 'gear',
      'source_book' => 'apg',
      'price_gp' => 0.2,
      'bulk'     => 'L',
      'modes' => [
        'rope_attached' => [
          'description' => 'Extends Grapple range to 10 feet.',
          'grapple_range' => 10,
        ],
        'thrown' => [
          'description'     => 'Ranged attack (range 10 ft). On a critical hit, target is immobilized.',
          'range'           => 10,
          'crit_effect'     => 'immobilized',
        ],
      ],
      'net_effects' => [
        'conditions'   => ['flat-footed'],
        'speed_penalty' => -10,
        'escape_dc'    => 16,
        'remove_action' => 'Interact (adjacent ally)',
      ],
      'description' => 'A weighted net. While a creature is netted: flat-footed, -10 ft Speed, Escape DC 16; adjacent ally can remove with an Interact action.',
    ],

    // =========================================================
    // APG ALCHEMICAL ITEMS
    // =========================================================
    'blight-bomb' => [
      'id'       => 'blight-bomb',
      'name'     => 'Blight Bomb',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 3,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'          => 'bomb',
        'damage_type'      => 'poison',
        'splash_damage'    => TRUE,
        'persistent_damage' => ['type' => 'poison'],
        'traits'           => ['alchemical', 'bomb', 'consumable', 'poison', 'splash'],
        'description'      => 'Deals poison damage + persistent poison damage + splash damage on hit. Three-component damage (direct, persistent, splash).',
      ],
    ],
    'dread-ampoule' => [
      'id'       => 'dread-ampoule',
      'name'     => 'Dread Ampoule',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 3,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'    => 'bomb',
        'on_hit'     => [
          'condition' => 'Enfeebled 2',
          'duration'  => "until start of thrower's next turn",
        ],
        'traits'     => ['alchemical', 'bomb', 'consumable', 'emotion', 'fear', 'mental', 'splash'],
        'description' => 'On a hit, target is Enfeebled 2 until the start of the thrower\'s next turn. Has fear and emotion traits.',
      ],
    ],
    'crystal-shards' => [
      'id'       => 'crystal-shards',
      'name'     => 'Crystal Shards',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 3,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'    => 'bomb',
        'splash_damage' => TRUE,
        'context_effects' => [
          'floor'    => 'Splash creates crystals acting as caltrops on the floor.',
          'vertical' => 'On vertical surfaces, crystals act as climbing handholds.',
        ],
        'traits'     => ['alchemical', 'bomb', 'consumable', 'splash'],
        'description' => 'Splash creates crystal debris. On floors: acts as caltrops. On vertical surfaces: acts as climbing handholds.',
      ],
    ],
    'focus-cathartic' => [
      'id'       => 'focus-cathartic',
      'name'     => 'Focus Cathartic',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 5,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'         => 'elixir',
        'counteract'      => TRUE,
        'counteracts'     => ['Confused', 'Stupefied'],
        'one_condition_per_use' => TRUE,
        'counteract_modifiers' => [
          ['item_level' => 2,  'modifier' => 6],
          ['item_level' => 4,  'modifier' => 8],
          ['item_level' => 12, 'modifier' => 19],
          ['item_level' => 18, 'modifier' => 28],
        ],
        'traits'          => ['alchemical', 'consumable', 'elixir', 'healing'],
        'description'     => 'Attempts to counteract the Confused or Stupefied condition (one condition per use). Counteract modifier scales by item level: +6 (L2), +8 (L4), +19 (L12), +28 (L18).',
      ],
    ],
    'sinew-shock-serum' => [
      'id'       => 'sinew-shock-serum',
      'name'     => 'Sinew-Shock Serum',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 5,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'         => 'elixir',
        'counteract'      => TRUE,
        'counteracts'     => ['Clumsy', 'Enfeebled'],
        'one_condition_per_use' => TRUE,
        'counteract_modifiers' => [
          ['item_level' => 2,  'modifier' => 6],
          ['item_level' => 4,  'modifier' => 8],
          ['item_level' => 12, 'modifier' => 19],
          ['item_level' => 18, 'modifier' => 28],
        ],
        'traits'          => ['alchemical', 'consumable', 'elixir', 'healing'],
        'description'     => 'Attempts to counteract the Clumsy or Enfeebled condition (one condition per use). Same counteract modifier scaling as Focus Cathartic.',
      ],
    ],
    'olfactory-obfuscator' => [
      'id'       => 'olfactory-obfuscator',
      'name'     => 'Olfactory Obfuscator',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 3,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'      => 'elixir',
        'effect'       => 'Suppresses scent-based detection. Grants concealment vs. creatures relying on precise scent.',
        'concealment_flag' => 'vs_precise_scent',
        'traits'       => ['alchemical', 'consumable', 'elixir'],
        'description'  => 'Suppresses the user\'s scent. Grants the concealed condition against creatures using precise scent for detection.',
      ],
    ],
    'leadenleg' => [
      'id'       => 'leadenleg',
      'name'     => 'Leadenleg',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 3,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'      => 'poison',
        'save'         => 'Fortitude',
        'on_failed_save' => 'Speed reduction (per item entry)',
        'speed_reduction_stored_per_item' => TRUE,
        'traits'       => ['alchemical', 'consumable', 'injury', 'poison'],
        'description'  => 'Reduces the target\'s Speed on a failed Fortitude save. Speed reduction amount is stored per item entry tier.',
      ],
    ],
    'cerulean-scourge' => [
      'id'       => 'cerulean-scourge',
      'name'     => 'Cerulean Scourge',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 50,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'    => 'poison',
        'affliction' => TRUE,
        'stages'     => [
          1 => ['description' => 'Stage 1: Initial damage and debilitation effect (see item entry for specifics).'],
          2 => ['description' => 'Stage 2: Escalating damage and worsening condition.'],
          3 => ['description' => 'Stage 3: Severe damage; may cause unconsciousness or death.'],
        ],
        'traits'     => ['alchemical', 'consumable', 'injury', 'poison'],
        'description' => 'A high-level 3-stage affliction poison with escalating damage per stage. Stage details stored per item entry.',
      ],
    ],
    'timeless-salts' => [
      'id'       => 'timeless-salts',
      'name'     => 'Timeless Salts',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 10,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'        => 'elixir',
        'effect'         => 'Prevents corpse decay for 1 week. Extends the viable magical revival window.',
        'revival_window_extension' => '1 week',
        'traits'         => ['alchemical', 'consumable', 'elixir'],
        'description'    => 'Applied to a corpse to prevent decomposition for 1 week. Extends the window during which magical revival (Raise Dead, etc.) is possible.',
      ],
    ],
    'universal-solvent' => [
      'id'       => 'universal-solvent',
      'name'     => 'Universal Solvent',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 7,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'               => 'elixir',
        'auto_counteract_sovereign_glue' => TRUE,
        'counteract_other_adhesives'     => TRUE,
        'traits'                => ['alchemical', 'consumable', 'elixir'],
        'description'           => 'Automatically counteracts sovereign glue. Uses a counteract check against other adhesives.',
      ],
    ],
    'forensic-dye' => [
      'id'       => 'forensic-dye',
      'name'     => 'Forensic Dye',
      'type'     => 'alchemical',
      'source_book' => 'apg',
      'price_gp' => 3,
      'bulk'     => 'L',
      'alchemical_stats' => [
        'subtype'           => 'elixir',
        'effect'            => 'Creates a tracking mark on the target. Improves Seek and Track checks against the marked creature.',
        'tracking_mark'     => TRUE,
        'seek_track_bonus'  => TRUE,
        'traits'            => ['alchemical', 'consumable', 'elixir'],
        'description'       => 'Applied to a target to create an invisible forensic mark. Grants bonuses to Seek and Track checks against the marked target.',
      ],
    ],

    // =========================================================
    // APG CONSUMABLE MAGIC ITEMS
    // =========================================================
    'candle-of-revealing' => [
      'id'       => 'candle-of-revealing',
      'name'     => 'Candle of Revealing',
      'type'     => 'consumable',
      'source_book' => 'apg',
      'price_gp' => 8,
      'bulk'     => 'L',
      'consumable_stats' => [
        'activation' => '1 action (Interact to light)',
        'area'       => '20-foot emanation',
        'effect'     => 'Removes the invisible condition from creatures in area; affected creatures become concealed (not observed). Does not grant full visibility.',
        'invisible_to_concealed' => TRUE,
        'traits'     => ['consumable', 'divination', 'magical'],
        'description' => 'A lit candle that removes the invisible condition from creatures within 20 feet, making them concealed rather than undetected.',
      ],
    ],
    'dust-of-corpse-animation' => [
      'id'       => 'dust-of-corpse-animation',
      'name'     => 'Dust of Corpse Animation',
      'type'     => 'consumable',
      'source_book' => 'apg',
      'price_gp' => 25,
      'bulk'     => 'L',
      'consumable_stats' => [
        'activation'  => '1 action (Interact)',
        'duration'    => '1 minute',
        'minions'     => 1,
        'max_minions_total' => 4,
        'cap_rule'    => 'Attempting to create a 5th minion fails (or destroys oldest if GM permits) when 4 are already active.',
        'traits'      => ['consumable', 'magical', 'necromancy'],
        'description' => 'Creates one temporary undead minion for 1 minute. Maximum 4 undead minions may be active at once (including this one).',
      ],
    ],
    'potion-of-retaliation' => [
      'id'       => 'potion-of-retaliation',
      'name'     => 'Potion of Retaliation',
      'type'     => 'consumable',
      'source_book' => 'apg',
      'price_gp' => 15,
      'bulk'     => 'L',
      'consumable_stats' => [
        'activation'       => '1 action (Interact)',
        'damage_type_at_craft' => TRUE,
        'aura_on_hit'      => TRUE,
        'aura_description' => 'When the holder is hit, deals the crafted damage type in a damaging aura.',
        'traits'           => ['consumable', 'evocation', 'magical', 'potion'],
        'description'      => 'The damage type must be specified when crafted. While active, deals that damage type in an aura each time the holder is hit.',
      ],
    ],
    'terrifying-ammunition' => [
      'id'       => 'terrifying-ammunition',
      'name'     => 'Terrifying Ammunition',
      'type'     => 'consumable',
      'source_book' => 'apg',
      'price_gp' => 10,
      'bulk'     => '-',
      'consumable_stats' => [
        'activation'     => 'Used as ammunition (1 action)',
        'save'           => 'Will',
        'on_failed_save' => 'Target cannot reduce the Frightened condition below 1 until spending a concentrate action.',
        'frightened_floor' => 1,
        'frightened_floor_break' => 'concentrate action',
        'traits'         => ['ammunition', 'consumable', 'emotion', 'fear', 'magical', 'mental'],
        'description'    => 'On a failed Will save, the target cannot reduce Frightened below 1 until they spend a concentrate action. Normal mental-condition recovery still applies to other conditions.',
      ],
    ],
    'oil-of-unlife' => [
      'id'       => 'oil-of-unlife',
      'name'     => 'Oil of Unlife',
      'type'     => 'consumable',
      'source_book' => 'apg',
      'price_gp' => 6,
      'bulk'     => 'L',
      'consumable_stats' => [
        'activation'      => '2 actions (Interact)',
        'target'          => 'undead creature',
        'effect'          => 'Applies negative healing to undead target (heals undead; does not deal damage to them).',
        'negative_healing' => TRUE,
        'heals_undead'    => TRUE,
        'traits'          => ['consumable', 'magical', 'necromancy', 'negative', 'oil'],
        'description'     => 'Applied to an undead creature, this oil grants negative healing — restoring HP to undead without harming them. Follows standard potion application rules.',
      ],
    ],

    // =========================================================
    // APG PERMANENT MAGIC ITEMS
    // =========================================================
    'glamorous-buckler' => [
      'id'       => 'glamorous-buckler',
      'name'     => 'Glamorous Buckler',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 160,
      'bulk'     => 'L',
      'magic_stats' => [
        'item_level'     => 8,
        'usage'          => 'held in 1 hand (shield)',
        'while_raised'   => '+1 item bonus to Feint checks',
        'activation'     => '1/day — on a successful Feint while shield is raised, target becomes dazzled.',
        'daily_limit'    => TRUE,
        'dazzle_on_feint_success' => TRUE,
        'traits'         => ['divination', 'illusion', 'invested', 'magical'],
        'description'    => 'A buckler with illusion magic. Grants a +1 item bonus to Feint while raised. Once per day, a successful Feint while raised causes the target to become dazzled.',
      ],
      'shield_stats' => [
        'ac_bonus'  => 1,
        'hardness'  => 3,
        'hp'        => 6,
        'bt'        => 3,
      ],
    ],
    'victory-plate' => [
      'id'       => 'victory-plate',
      'name'     => 'Victory Plate',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 700,
      'bulk'     => '4',
      'magic_stats' => [
        'item_level'       => 13,
        'usage'            => 'worn armor',
        'kill_tracking'    => TRUE,
        'kill_min_level'   => 'equal to plate level',
        'heraldic_info'    => TRUE,
        'activation'       => 'Grant resistance based on a trait of slain creatures. Kill log persists across sessions.',
        'resistance_from_kills' => TRUE,
        'traits'           => ['abjuration', 'invested', 'magical'],
        'description'      => 'Tracks kills of creatures at or above the plate\'s level. Records heraldic information. Activated to grant resistance based on a trait of creatures recorded in the kill log.',
      ],
      'armor_stats' => [
        'category'      => 'heavy',
        'ac_bonus'      => 6,
        'max_dex'       => 0,
        'check_penalty' => -3,
        'speed_penalty' => -10,
        'str_req'       => 18,
      ],
    ],
    'rope-of-climbing' => [
      'id'       => 'rope-of-climbing',
      'name'     => 'Rope of Climbing',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 180,
      'bulk'     => 'L',
      'magic_stats' => [
        'item_level' => 6,
        'usage'      => 'held in 1 hand',
        'activation' => 'Command word. Rope animates and follows commands: stop, fasten, detach, knot, unknot.',
        'commands'   => ['stop', 'fasten', 'detach', 'knot', 'unknot'],
        'animated'   => TRUE,
        'traits'     => ['conjuration', 'magical'],
        'description' => 'A 50-foot animated rope. Activates with a command word and follows spoken commands.',
      ],
    ],
    'slates-of-distant-letters' => [
      'id'       => 'slates-of-distant-letters',
      'name'     => 'Slates of Distant Letters',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 250,
      'bulk'     => 'L',
      'magic_stats' => [
        'item_level'       => 7,
        'usage'            => 'held in 1 hand',
        'crafted_as_pair'  => TRUE,
        'break_rule'       => 'Breaking one slate shatters both.',
        'words_per_use'    => 25,
        'frequency'        => '1/hour per slate',
        'traits'           => ['divination', 'magical', 'scrying'],
        'description'      => 'Must be crafted as a pair. Breaking one shatters both. Each activation transmits up to 25 words; each slate may only be activated once per hour.',
      ],
    ],
    'four-ways-dogslicer' => [
      'id'       => 'four-ways-dogslicer',
      'name'     => 'Four-Ways Dogslicer',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 400,
      'bulk'     => 'L',
      'magic_stats' => [
        'item_level'       => 9,
        'usage'            => 'held in 1 hand',
        'rune_slots'       => 3,
        'rune_swap_action' => '1-action Interact',
        'activation_cost'  => '1d6 damage of newly-activated rune type (paid by wielder)',
        'traits'           => ['evocation', 'magical'],
        'description'      => 'A goblin weapon with 3 property rune slots. Runes can be swapped via a 1-action Interact. Activating a different rune deals 1d6 damage of the newly-activated type to the wielder.',
      ],
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'sword',
        'damage_dice' => '1d6',
        'damage_type' => 'slashing',
        'traits'      => ['agile', 'backstabber', 'finesse'],
      ],
    ],
    'infiltrators-accessory' => [
      'id'       => 'infiltrators-accessory',
      'name'     => "Infiltrator's Accessory",
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 120,
      'bulk'     => 'L',
      'magic_stats' => [
        'item_level'         => 7,
        'usage'              => 'worn',
        'concealment_type'   => 'social_context',
        'magical_detection'  => FALSE,
        'description_note'   => 'Concealment is handled by social context rules, not magical detection evasion. Does not suppress magical detection.',
        'traits'             => ['illusion', 'invested', 'magical'],
        'description'        => "Grants concealment through social context manipulation (disguise/cover). Does not suppress magical detection (True Seeing, Detect Magic still function normally).",
      ],
    ],
    'winged-rune' => [
      'id'       => 'winged-rune',
      'name'     => 'Winged Rune',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 700,
      'bulk'     => '-',
      'magic_stats' => [
        'item_level'    => 13,
        'usage'         => 'etched onto footwear',
        'activation'    => 'Command word (1 action)',
        'fly_speed'     => TRUE,
        'duration'      => '5 minutes',
        'frequency'     => '1/hour',
        'dismissable'   => TRUE,
        'dismiss_note'  => 'Fly speed removed immediately on dismissal; normal falling rules apply if airborne.',
        'traits'        => ['magical', 'transmutation'],
        'description'   => 'Grants a fly Speed for 5 minutes, 1/hour. Can be dismissed early; if dismissed or expired while airborne, normal falling rules apply.',
      ],
    ],
    'wand-of-overflowing-life' => [
      'id'       => 'wand-of-overflowing-life',
      'name'     => 'Wand of Overflowing Life',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 500,
      'bulk'     => 'L',
      'magic_stats' => [
        'item_level'   => 10,
        'usage'        => 'held in 1 hand',
        'activation'   => 'Cast a spell (standard wand activation)',
        'bonus_effect' => 'After casting the wand\'s spell, the caster may use a free 1-action Heal targeting themselves.',
        'free_heal_self' => TRUE,
        'traits'       => ['healing', 'magical', 'necromancy', 'positive', 'wand'],
        'description'  => 'Standard wand spell activation. Bonus: after the wand spell resolves, the caster may use a free 1-action Heal targeting themselves.',
      ],
    ],
    'wand-of-the-snowfields' => [
      'id'       => 'wand-of-the-snowfields',
      'name'     => 'Wand of the Snowfields',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 500,
      'bulk'     => 'L',
      'magic_stats' => [
        'item_level'         => 10,
        'usage'              => 'held in 1 hand',
        'activation'         => 'Cast a spell (standard wand activation — Cone of Cold)',
        'terrain_effect'     => 'The cone of cold area becomes difficult terrain (environmental ice/snow) after the spell.',
        'difficult_terrain'  => TRUE,
        'traits'             => ['cold', 'evocation', 'magical', 'wand'],
        'description'        => 'Activates as a Cone of Cold wand. The affected area becomes environmental difficult terrain after the blast.',
      ],
    ],
    'urn-of-ashes' => [
      'id'       => 'urn-of-ashes',
      'name'     => 'Urn of Ashes',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 650,
      'bulk'     => 'L',
      'magic_stats' => [
        'item_level'         => 12,
        'usage'              => 'carried',
        'activation'         => 'Reaction (trigger: holder gains Doomed condition)',
        'effect'             => 'Reduces the Doomed value by 1 (to a minimum of 0).',
        'urn_doomed'         => TRUE,
        'urn_doomed_note'    => 'The urn itself accumulates a Doomed counter; once the urn reaches its cap, it provides no further protection.',
        'per_rest_limit'     => 1,
        'traits'             => ['abjuration', 'magical', 'necromancy'],
        'description'        => 'Reaction that reduces the holder\'s Doomed by 1. The urn accumulates its own doomed counter; only one doomed reduction per night\'s rest.',
      ],
    ],
    'rod-of-cancellation' => [
      'id'       => 'rod-of-cancellation',
      'name'     => 'Rod of Cancellation',
      'type'     => 'magic',
      'source_book' => 'apg',
      'price_gp' => 5000,
      'bulk'     => '1',
      'magic_stats' => [
        'item_level'          => 16,
        'usage'               => 'held in 1 hand',
        'activation'          => '2 actions (Interact)',
        'counteract'          => TRUE,
        'on_counteract_success' => 'Target magical effect or item is permanently canceled (not temporary; not counteractable by normal means).',
        'permanent_cancel'    => TRUE,
        'gm_flag'             => 'GM adjudication recommended for edge cases involving artifact-level or unique items.',
        'cooldown'            => '2d6 hours after activation (rolled after each use)',
        'traits'              => ['abjuration', 'magical'],
        'description'         => 'On a successful counteract check, permanently cancels the target magical effect or item. Not temporary. Cooldown: 2d6 hours after each activation.',
      ],
    ],

    // =========================================================
    // APG SNARES
    // =========================================================
    'engulfing-snare' => [
      'id'       => 'engulfing-snare',
      'name'     => 'Engulfing Snare',
      'type'     => 'snare',
      'source_book' => 'apg',
      'price_gp' => 50,
      'bulk'     => '2',
      'snare_stats' => [
        'trigger'        => 'A creature enters or passes through the snare\'s square.',
        'effect'         => 'Creature is immobilized inside a cage structure.',
        'condition'      => 'immobilized',
        'escape_dc'      => 31,
        'cage_hardness'  => 5,
        'cage_hp'        => 30,
        'destroy_to_free' => TRUE,
        'traits'         => ['mechanical', 'snare', 'trap'],
        'description'    => 'Creates a cage that immobilizes trapped creatures. Escape DC 31; cage has Hardness 5, HP 30. Destroying the cage also frees the creature.',
      ],
    ],
    'flare-snare' => [
      'id'       => 'flare-snare',
      'name'     => 'Flare Snare',
      'type'     => 'snare',
      'source_book' => 'apg',
      'price_gp' => 5,
      'bulk'     => 'L',
      'snare_stats' => [
        'trigger'     => 'A creature enters or passes through the snare\'s square.',
        'effect'      => 'Emits a bright flash of light. No damage dealt.',
        'damage'      => 0,
        'signal'      => TRUE,
        'light_area'  => 'bright light in a 20-foot burst',
        'uses'        => ['scouting', 'alarm configurations'],
        'traits'      => ['fire', 'light', 'mechanical', 'snare', 'trap'],
        'description' => 'A signal snare that emits bright light on activation. Deals no damage. Useful for scouting perimeters and alarm configurations.',
      ],
    ],

    // =========================================================
    // GUNS AND GEARS — FIREARMS (source_book: gng)
    //
    // Firearms use the shared weapon schema. Additional fields:
    //   reload: N  — actions required to reload; 0 = free (rare)
    //   misfire: N — misfire threshold; roll ≤ N on attack die = misfire
    //               (misfire = jam on crit fail, i.e., if the die shows ≤ N
    //               AND the attack is a critical failure, the weapon jams)
    //   combination_modes: present on combination weapons only;
    //               lists melee and ranged mode stat overrides
    //
    // Firearm state (reload_count, jammed, last_fired_at) is server-computed
    // by GunGearsController — not stored in this catalog.
    // =========================================================

    'flintlock-pistol' => [
      'id'          => 'flintlock-pistol',
      'name'        => 'Flintlock Pistol',
      'type'        => 'weapon',
      'source_book' => 'gng',
      'price_gp'    => 4,
      'bulk'        => 'L',
      'hands'       => '1',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'firearm',
        'damage_dice' => '1d4',
        'damage_type' => 'piercing',
        'range'       => 40,
        'reload'      => '1',
        'misfire'     => 1,
        'traits'      => ['concussive', 'fatal 1d8'],
      ],
    ],

    'flintlock-musket' => [
      'id'          => 'flintlock-musket',
      'name'        => 'Flintlock Musket',
      'type'        => 'weapon',
      'source_book' => 'gng',
      'price_gp'    => 6,
      'bulk'        => '2',
      'hands'       => '2',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'firearm',
        'damage_dice' => '1d6',
        'damage_type' => 'piercing',
        'range'       => 80,
        'reload'      => '1',
        'misfire'     => 1,
        'traits'      => ['concussive', 'fatal 1d12'],
      ],
    ],

    'pepperbox' => [
      'id'          => 'pepperbox',
      'name'        => 'Pepperbox',
      'type'        => 'weapon',
      'source_book' => 'gng',
      'price_gp'    => 8,
      'bulk'        => '1',
      'hands'       => '1',
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'firearm',
        'damage_dice' => '1d4',
        'damage_type' => 'piercing',
        'range'       => 30,
        // 6-shot cylinder; reload applies per cylinder, not per shot.
        'reload'      => '0',
        'cylinder_capacity' => 6,
        'cylinder_reload'   => '3',
        'misfire'     => 1,
        'traits'      => ['concussive', 'fatal 1d6', 'repeating'],
      ],
    ],

    'sword-pistol' => [
      'id'          => 'sword-pistol',
      'name'        => 'Sword Pistol',
      'type'        => 'weapon',
      'source_book' => 'gng',
      'price_gp'    => 10,
      'bulk'        => '1',
      'hands'       => '1',
      // Combination weapon: two modes. Server tracks active_mode.
      'combination'  => TRUE,
      'combination_modes' => [
        'melee' => [
          'mode_id'     => 'melee',
          'label'       => 'Sword Mode',
          'group'       => 'sword',
          'damage_dice' => '1d6',
          'damage_type' => 'slashing',
          'traits'      => ['versatile P'],
        ],
        'ranged' => [
          'mode_id'     => 'ranged',
          'label'       => 'Pistol Mode',
          'group'       => 'firearm',
          'damage_dice' => '1d4',
          'damage_type' => 'piercing',
          'range'       => 30,
          'reload'      => '1',
          'misfire'     => 1,
          'traits'      => ['concussive', 'fatal 1d6'],
        ],
      ],
      // Default mode used when no active_mode is tracked.
      'default_mode' => 'melee',
      // Shared weapon_stats mirrors the melee mode for catalog filtering.
      'weapon_stats' => [
        'category'    => 'martial',
        'group'       => 'sword',
        'damage_dice' => '1d6',
        'damage_type' => 'slashing',
        'traits'      => ['combination', 'versatile P'],
      ],
    ],
  ];

  /**
   * Return catalog items filtered by type.
   *
   * @param string|null $type  'weapon'|'armor'|'shield'|'gear'|NULL (all)
   *
   * @return array  Flat list of item arrays.
   */
  public function getByType(?string $type = NULL): array {
    if ($type === NULL) {
      return array_values(self::CATALOG);
    }
    return array_values(
      array_filter(self::CATALOG, static fn(array $item): bool => $item['type'] === $type)
    );
  }

  /**
   * Return catalog items filtered by source book.
   *
   * @param string $source_book  'crb'|'apg'|'gmg'|'all'
   *   'all' returns the entire catalog regardless of source.
   *   'crb' returns items without a source_book field (legacy CRB items).
   *
   * @return array  Flat list of item arrays.
   */
  public function getBySourceBook(string $source_book): array {
    if ($source_book === 'all') {
      return array_values(self::CATALOG);
    }
    return array_values(
      array_filter(
        self::CATALOG,
        fn(array $item): bool => $this->itemMatchesSourceBook($item, $source_book)
      )
    );
  }

  /**
   * Return catalog items filtered by both type and source book.
   *
   * @param string|null $type        Item type or NULL for all types.
   * @param string|null $source_book 'crb'|'apg'|'all'|NULL (all books).
   *
   * @return array  Flat list of item arrays.
   */
  public function getByCriteria(?string $type = NULL, ?string $source_book = NULL): array {
    $items = self::CATALOG;

    if ($type !== NULL) {
      $items = array_filter($items, static fn(array $item): bool => $item['type'] === $type);
    }

    if ($source_book !== NULL && $source_book !== 'all') {
      $items = array_filter(
        $items,
        fn(array $item): bool => $this->itemMatchesSourceBook($item, $source_book)
      );
    }

    return array_values($items);
  }

  /**
   * Determine whether an item belongs to a requested source book.
   */
  protected function itemMatchesSourceBook(array $item, string $source_book): bool {
    return ($item['source_book'] ?? 'crb') === $source_book;
  }

  /**
   * Return a single item by ID, or NULL.
   */
  public function getById(string $id): ?array {
    return self::CATALOG[$id] ?? NULL;
  }

  /**
   * Return armor stats for a given item ID, or NULL if not armor.
   */
  public function getArmorStats(string $id): ?array {
    $item = self::CATALOG[$id] ?? NULL;
    if ($item === NULL || $item['type'] !== 'armor') {
      return NULL;
    }
    return $item['armor_stats'] ?? NULL;
  }

}
