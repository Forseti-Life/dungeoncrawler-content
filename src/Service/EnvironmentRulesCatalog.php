<?php

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical environmental, terrain, weather, and underwater rules.
 */
final class EnvironmentRulesCatalog {

  // =========================================================================
  // Environment & Terrain System (PF2e CRB Chapter 10)
  // =========================================================================

  /**
   * Environmental damage categories by severity tier.
   *
   * Each tier value is the damage dice/amount string per PF2e CRB Chapter 10.
   * Tiers are ordered: minor < moderate < major < massive.
   * Source: PF2e CRB Table 10-4 (Environmental Damage).
   *
   * @var array
   */
  public const ENVIRONMENTAL_DAMAGE_CATEGORIES = [
    'bludgeoning' => [
      'minor'    => '2d6',
      'moderate' => '4d8',
      'major'    => '6d12',
      'massive'  => '8d12',
    ],
    'falling' => [
      'minor'    => '1d6 per 10 ft',
      'moderate' => '2d6 per 10 ft (max 20d6)',
      'major'    => '20d6',
      'massive'  => '20d6 + additional effects',
    ],
    'fire' => [
      'minor'    => '2d4',
      'moderate' => '4d6',
      'major'    => '6d8',
      'massive'  => '8d10',
    ],
    'cold' => [
      'minor'    => '2d4',
      'moderate' => '4d6',
      'major'    => '6d8',
      'massive'  => '8d10',
    ],
    'electricity' => [
      'minor'    => '2d4',
      'moderate' => '4d6',
      'major'    => '6d8',
      'massive'  => '8d10',
    ],
    'acid' => [
      'minor'    => '2d4',
      'moderate' => '4d6',
      'major'    => '6d8',
      'massive'  => '8d10',
    ],
  ];

  /**
   * Terrain type catalog with movement and condition effects.
   *
   * Structure per entry:
   * - variants: keyed by variant name → { terrain_type, conditions[], cover?, notes? }
   *
   * terrain_type values: normal | difficult | greater_difficult | hazardous | impassable | uneven_ground
   * conditions: flat-footed, difficult, greater_difficult, uneven_ground, etc.
   *
   * Source: PF2e CRB Chapter 10, Terrain section.
   */
  public const TERRAIN_CATALOG = [
    'bog' => [
      'variants' => [
        'shallow' => [
          'terrain_type' => 'difficult',
          'conditions'   => ['difficult'],
        ],
        'deep' => [
          'terrain_type' => 'greater_difficult',
          'conditions'   => ['greater_difficult'],
        ],
        'magical' => [
          'terrain_type' => 'hazardous',
          'conditions'   => ['hazardous'],
        ],
      ],
    ],
    'ice' => [
      'variants' => [
        'standard' => [
          'terrain_type' => 'difficult',
          'conditions'   => ['uneven_ground', 'difficult'],
        ],
      ],
    ],
    'snow' => [
      'variants' => [
        'shallow' => [
          'terrain_type' => 'difficult',
          'conditions'   => ['difficult'],
        ],
        'packed' => [
          'terrain_type' => 'difficult',
          'conditions'   => ['difficult'],
        ],
        'loose_deep' => [
          'terrain_type' => 'greater_difficult',
          'conditions'   => ['greater_difficult', 'uneven_ground'],
        ],
      ],
    ],
    'sand' => [
      'variants' => [
        'packed' => [
          'terrain_type' => 'normal',
          'conditions'   => [],
        ],
        'loose_shallow' => [
          'terrain_type' => 'difficult',
          'conditions'   => ['difficult'],
        ],
        'loose_deep' => [
          'terrain_type' => 'uneven_ground',
          'conditions'   => ['uneven_ground'],
        ],
      ],
    ],
    'rubble' => [
      'variants' => [
        'standard' => [
          'terrain_type' => 'difficult',
          'conditions'   => ['difficult'],
        ],
        'dense' => [
          'terrain_type' => 'uneven_ground',
          'conditions'   => ['uneven_ground', 'difficult'],
        ],
      ],
    ],
    'undergrowth' => [
      'variants' => [
        'light' => [
          'terrain_type' => 'difficult',
          'conditions'   => ['difficult'],
          'cover'        => 'take_cover_allowed',
        ],
        'heavy' => [
          'terrain_type' => 'greater_difficult',
          'conditions'   => ['greater_difficult'],
          'cover'        => 'automatic_cover',
        ],
        'thorns' => [
          'terrain_type' => 'greater_difficult',
          'conditions'   => ['greater_difficult', 'hazardous'],
          'cover'        => 'automatic_cover',
        ],
      ],
    ],
    'slope' => [
      'variants' => [
        'gentle' => [
          'terrain_type' => 'normal',
          'conditions'   => [],
        ],
        'steep' => [
          'terrain_type' => 'requires_climb',
          'conditions'   => ['flat-footed'],
          'requires'     => 'Athletics (Climb)',
        ],
      ],
    ],
    'narrow_surface' => [
      'variants' => [
        'standard' => [
          'terrain_type' => 'normal',
          'conditions'   => ['flat-footed'],
          'requires'     => 'Acrobatics (Balance)',
          'fall_risk'    => [
            'trigger'   => 'hit_or_failed_save',
            'save'      => 'Reflex',
            'save_dc'   => 'Balance DC',
          ],
        ],
      ],
    ],
    'uneven_ground' => [
      'variants' => [
        'standard' => [
          'terrain_type' => 'uneven_ground',
          'conditions'   => ['flat-footed'],
          'requires'     => 'Acrobatics (Balance)',
          'fall_risk'    => [
            'trigger' => 'hit_or_failed_save',
            'save'    => 'Reflex',
          ],
        ],
      ],
    ],
  ];

  /**
   * Temperature effect tiers.
   *
   * Each tier defines damage and applicable conditions.
   * Source: PF2e CRB Chapter 10, Temperature section.
   */
  public const TEMPERATURE_EFFECTS = [
    'mild_cold' => [
      'damage'     => NULL,
      'conditions' => [],
      'notes'      => 'No mechanical effect; discomfort only.',
    ],
    'severe_cold' => [
      'damage'     => ['amount' => '2d6', 'type' => 'cold', 'frequency' => 'per hour without protection'],
      'conditions' => ['fatigued risk'],
      'notes'      => 'Without cold-weather gear or magical protection.',
    ],
    'extreme_cold' => [
      'damage'     => ['amount' => '4d6', 'type' => 'cold', 'frequency' => 'per 10 minutes'],
      'conditions' => ['fatigued', 'clumsy 1'],
      'notes'      => 'Immediate effect; requires magical protection or cold immunity.',
    ],
    'mild_heat' => [
      'damage'     => NULL,
      'conditions' => [],
      'notes'      => 'No mechanical effect; discomfort only.',
    ],
    'severe_heat' => [
      'damage'     => ['amount' => '2d6', 'type' => 'fire', 'frequency' => 'per hour without protection'],
      'conditions' => ['fatigued risk'],
      'notes'      => 'Without heat-weather gear or magical protection.',
    ],
    'extreme_heat' => [
      'damage'     => ['amount' => '4d6', 'type' => 'fire', 'frequency' => 'per 10 minutes'],
      'conditions' => ['fatigued', 'clumsy 1'],
      'notes'      => 'Immediate effect; requires magical protection or fire immunity.',
    ],
  ];

  /**
   * Collapse and burial mechanics.
   *
   * Source: PF2e CRB Chapter 10, Avalanches, Collapses, and Burial.
   */
  public const COLLAPSE_BURIAL = [
    'avalanche' => [
      'damage_tier' => 'major_bludgeoning',
      'save' => [
        'type'         => 'Reflex',
        'success'      => 'half_damage',
        'crit_success' => 'no_burial',
        'failure'      => 'full_damage_and_buried',
      ],
    ],
    'burial' => [
      'conditions'        => ['restrained'],
      'damage_per_minute' => 'minor_bludgeoning',
      'cold_damage'       => 'possible (cold environment only)',
      'suffocation_save'  => 'Fortitude',
      'suffocation' => [
        'save_required_each_round' => TRUE,
        'fail_result'              => 'advance_suffocation',
      ],
    ],
    'rescue_digging' => [
      'base_rate' => [
        'area'         => '5x5',
        'time_minutes' => 4,
      ],
      'crit_success_time'  => 2,
      'no_tools_modifier'  => 0.5,
      'skill'              => 'Athletics',
    ],
    'collapse' => [
      'damage_tier'      => 'major_bludgeoning',
      'burial'           => TRUE,
      'spread_condition' => 'structural_integrity_failed',
      'notes'            => 'Does not spread unless structural integrity failed.',
    ],
  ];

  /**
   * Wind strength tiers and their mechanical effects.
   *
   * Source: PF2e CRB Chapter 10, Wind section.
   */
  public const WIND_EFFECTS = [
    'light' => [
      'auditory_perception_penalty' => -1,
      'ranged_attack_penalty'       => -1,
      'ranged_attacks_impossible'   => FALSE,
      'flying' => [
        'against_wind'         => 'normal',
        'requires'             => NULL,
        'crit_fail'            => NULL,
      ],
      'ground_movement' => [
        'requires'     => NULL,
        'crit_fail'    => [],
        'small_penalty' => 0,
        'tiny_penalty'  => -1,
      ],
    ],
    'moderate' => [
      'auditory_perception_penalty' => -2,
      'ranged_attack_penalty'       => -2,
      'ranged_attacks_impossible'   => FALSE,
      'flying' => [
        'against_wind' => 'difficult_terrain',
        'requires'     => 'Maneuver_in_Flight',
        'crit_fail'    => 'blown_away',
      ],
      'ground_movement' => [
        'requires'      => NULL,
        'crit_fail'     => [],
        'small_penalty' => -1,
        'tiny_penalty'  => -2,
      ],
    ],
    'strong' => [
      'auditory_perception_penalty' => -4,
      'ranged_attack_penalty'       => -4,
      'ranged_attacks_impossible'   => FALSE,
      'flying' => [
        'against_wind' => 'greater_difficult_terrain',
        'requires'     => 'Maneuver_in_Flight',
        'crit_fail'    => 'blown_away',
      ],
      'ground_movement' => [
        'requires'      => 'Athletics',
        'crit_fail'     => ['knocked_back', 'prone'],
        'small_penalty' => -1,
        'tiny_penalty'  => -2,
      ],
    ],
    'powerful' => [
      'auditory_perception_penalty' => -4,
      'ranged_attack_penalty'       => -4,
      'ranged_attacks_impossible'   => TRUE,
      'flying' => [
        'against_wind' => 'greater_difficult_terrain',
        'requires'     => 'Maneuver_in_Flight',
        'crit_fail'    => 'blown_away',
      ],
      'ground_movement' => [
        'requires'      => 'Athletics',
        'crit_fail'     => ['knocked_back', 'prone'],
        'small_penalty' => -1,
        'tiny_penalty'  => -2,
      ],
    ],
  ];

  /**
   * Underwater visibility and current rules.
   *
   * Source: PF2e CRB Chapter 10, Underwater section.
   */
  public const UNDERWATER_RULES = [
    'visibility' => [
      'clear'  => ['max_ft' => 240, 'min_ft' => 60],
      'murky'  => ['max_ft' => 60,  'min_ft' => 10],
    ],
    'swimming_against_current' => [
      'slow'  => ['speed_threshold_ft' => 15, 'terrain_type' => 'difficult'],
      'fast'  => ['speed_threshold_ft' => NULL, 'terrain_type' => 'greater_difficult'],
    ],
    'current_displacement' => [
      'timing'    => 'end_of_turn',
      'direction' => 'current_direction',
      'distance'  => 'current_speed',
    ],
  ];

  /**
   * Get terrain classification for a given terrain type and variant.
   *
   * @param string $type
   *   Terrain type key (e.g., 'bog', 'rubble', 'snow').
   * @param string $variant
   *   Variant key (e.g., 'shallow', 'dense', 'packed').
   *
   * @return array|null
   *   Terrain entry array (terrain_type, conditions, etc.) or NULL if not found.
   */
  public static function terrainClassification(string $type, string $variant): ?array {
    return self::TERRAIN_CATALOG[$type]['variants'][$variant] ?? NULL;
  }

  /**
   * Get underwater visibility in feet for a given water clarity.
   *
   * @param string $clarity
   *   'clear' or 'murky'.
   * @param string $bound
   *   'max_ft' (default) or 'min_ft'.
   *
   * @return int|null
   *   Visibility in feet, or NULL if clarity not found.
   */
  public static function underwaterVisibility(string $clarity, string $bound = 'max_ft'): ?int {
    return self::UNDERWATER_RULES['visibility'][$clarity][$bound] ?? NULL;
  }
  /**
   * Tactical grid rules for PF2e combat.
   *
   * Structure:
   *   TACTICAL_GRID['grid']         — square size, coordinate model, creature sizing
   *   TACTICAL_GRID['movement']     — Stride action, difficult terrain, AoO trigger
   *   TACTICAL_GRID['reach']        — melee reach by weapon type
   *   TACTICAL_GRID['areas_of_effect'] — burst, cone, line templates
   *   TACTICAL_GRID['flanking']     — flanking positions and benefit
   *   TACTICAL_GRID['cover']        — cover degrees and AC/Reflex bonuses
   *   TACTICAL_GRID['terrain']      — difficult and hazardous terrain rules
   */
  public const TACTICAL_GRID = [
    'grid' => [
      'square_size_ft'          => 5,
      'coordinate_model'        => 'row_column',
      'position_field'          => ['row' => 'int', 'column' => 'int'],
      'multi_square_creatures'  => [
        'rule'  => 'all occupied squares tracked',
        'sizes' => [
          'Tiny'       => ['squares' => 1, 'note' => 'shares square with others'],
          'Small'      => ['squares' => 1],
          'Medium'     => ['squares' => 1],
          'Large'      => ['squares' => 4, 'footprint' => '2x2'],
          'Huge'       => ['squares' => 9, 'footprint' => '3x3'],
          'Gargantuan' => ['squares' => 16, 'footprint' => '4x4'],
        ],
      ],
    ],
    'movement' => [
      'stride' => [
        'action_cost'              => 1,
        'distance_per_increment'   => 5,
        'max_distance'             => 'creature Speed',
        'difficult_terrain_cost'   => '2 feet of movement per 5-foot square',
        'aoo_trigger'              => 'leaving a square threatened by an enemy with Attack of Opportunity reaction',
      ],
    ],
    'reach' => [
      'standard_melee'    => ['ft' => 5,  'squares' => 1, 'note' => 'adjacent square'],
      'reach_weapon'      => ['ft' => 10, 'squares' => 2, 'note' => '2 squares distance (not diagonal)'],
      'primary_square_rule' => 'use primary square of creature for flanking position checks',
    ],
    'areas_of_effect' => [
      'burst' => [
        'shape'        => 'radius from origin point',
        'measurement'  => 'squares within burst radius measured from origin',
        'origin'       => 'intersection of 4 squares or center of single square',
      ],
      'cone' => [
        'shape'        => '90-degree wedge from caster square',
        'direction'    => 'chosen at casting',
        'measurement'  => 'squares within cone length from caster',
      ],
      'line' => [
        'shape'        => 'straight path from caster in chosen direction',
        'measurement'  => 'each square along the line checked for occupants',
        'width'        => '5 ft (1 square) unless otherwise specified',
      ],
    ],
    'flanking' => [
      'condition'    => 'two allies on directly opposite sides of creature (same row or column center)',
      'benefit_type' => 'circumstance',
      'benefit'      => '+2 to attack rolls for both flanking attackers',
      'size_rule'    => 'use primary square of each creature for position determination',
    ],
    'cover' => [
      'standard' => [
        'source'    => 'creature or terrain feature between attacker and target',
        'ac_bonus'  => 2,
        'reflex_bonus' => 2,
        'type'      => 'circumstance',
      ],
      'greater' => [
        'source'    => 'solid wall or equivalent blocking most of target',
        'ac_bonus'  => 4,
        'reflex_bonus' => 4,
        'type'      => 'circumstance',
      ],
      'prone_interaction' => 'Prone creature gains cover against ranged attacks from sources more than 5 ft away',
    ],
    'terrain' => [
      'difficult' => [
        'cost'   => '2 feet of movement per 5-foot square (costs double movement)',
        'effect' => 'none beyond movement cost',
      ],
      'hazardous' => [
        'cost'   => 'standard movement cost',
        'effect' => 'terrain damage triggered on entry',
        'damage' => 'defined per terrain instance',
      ],
    ],
  ];

}
