<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Engine effects for class feats that use shared action and modifier contracts.
 *
 * FeatEffectManager applies an entry verbatim:
 * `actions` join available_actions (bucket at_will unless stated),
 * `metamagic` joins spell_augments, `modifiers` join conditional_modifiers,
 * `flags` set derived flags, `override` becomes the feat's feat_overrides
 * entry, `skills` and `lore` grant training, `note` is the sheet summary.
 */
final class ClassFeatEffects {

  public const EFFECTS = [
    'rage' => [
      'actions' => [
        [
          'id' => 'rage',
          'name' => 'Rage',
          'action_cost' => 1,
          'activity' => 'enter_rage',
          'traits' => ['Concentrate', 'Emotion', 'Mental'],
          'duration' => 60,
          'temporary_hp_formula' => 'level + constitution_modifier',
          'description' => 'Enter the shared Barbarian Rage state and apply Rage-owned temporary HP.',
        ],
      ],
      'note' => 'Rage is owned by the shared Rage runtime; feat consumers read its canonical state.',
    ],
    'moment-of-clarity' => [
      'actions' => [
        [
          'id' => 'moment-of-clarity',
          'name' => 'Moment of Clarity',
          'action_cost' => 1,
          'activity' => 'allow_concentrate_action_while_raging',
          'traits' => ['Concentrate', 'Rage'],
          'rage_concentrate_permission_duration' => 'end_of_turn',
        ],
      ],
      'note' => 'Moment of Clarity grants a turn-scoped concentrate exception through the Rage runtime.',
    ],
    'furious-finish' => [
      'actions' => [
        [
          'id' => 'furious-finish',
          'name' => 'Furious Finish',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Rage'],
          'requirements' => [
            'active_rage' => TRUE,
          ],
          'maximize_weapon_damage_dice' => TRUE,
          'end_rage_after_strike' => TRUE,
        ],
      ],
      'note' => 'Furious Finish uses the shared Strike route, then ends canonical Rage state.',
    ],
    'no-escape' => [
      'actions' => [
        [
          'id' => 'no-escape',
          'name' => 'No Escape',
          'action_cost' => 'reaction',
          'activity' => 'reaction_stride',
          'trigger' => 'adjacent_enemy_moves_away',
          'post_reaction_stride_maximum' => 'speed',
          'follow_target' => TRUE,
          'result' => 'stride_to_remain_adjacent',
        ],
      ],
      'note' => 'No Escape configures the shared reaction-window movement consumer.',
    ],
    'wounded-rage' => [
      'actions' => [
        [
          'id' => 'wounded-rage',
          'name' => 'Wounded Rage',
          'action_cost' => 'reaction',
          'activity' => 'enter_rage',
          'trigger' => 'you_take_damage',
          'frequency' => 'once_per_long_rest',
          'bucket' => 'per_long_rest',
        ],
      ],
      'note' => 'Wounded Rage enters canonical Rage from a damage reaction window.',
    ],
    'renewed-vigor' => [
      'actions' => [
        [
          'id' => 'renewed-vigor',
          'name' => 'Renewed Vigor',
          'action_cost' => 1,
          'activity' => 'gain_temporary_hp',
          'traits' => ['Concentrate', 'Rage'],
          'requirements' => ['active_rage' => TRUE],
          'temporary_hp_formula' => 'floor(level/2) + constitution_modifier',
          'duration' => 'until_rage_ends',
          'replaces_existing_rage_temporary_hp' => TRUE,
        ],
      ],
      'note' => 'Renewed Vigor replaces Rage-owned temporary HP through HPManager.',
    ],
    'shake-it-off' => [
      'actions' => [
        [
          'id' => 'shake-it-off',
          'name' => 'Shake It Off',
          'action_cost' => 1,
          'activity' => 'rage_condition_recovery',
          'traits' => ['Concentrate', 'Rage'],
          'condition_options' => ['frightened', 'sickened'],
          'frightened_reduction' => 1,
          'sickened_save' => 'fortitude',
        ],
      ],
      'note' => 'Shake It Off uses the shared condition lifecycle and save resolver.',
    ],
    'knockback' => [
      'actions' => [
        [
          'id' => 'knockback',
          'name' => 'Knockback',
          'action_cost' => 1,
          'activity' => 'shove',
          'traits' => ['Rage'],
          'requires_successful_strike_immediately_before' => TRUE,
        ],
      ],
      'note' => 'Knockback delegates to the shared Shove route.',
    ],
    'furious-grab' => [
      'actions' => [
        [
          'id' => 'furious-grab',
          'name' => 'Furious Grab',
          'action_cost' => 1,
          'activity' => 'grapple',
          'traits' => ['Rage'],
          'requires_successful_strike_immediately_before' => TRUE,
        ],
      ],
      'note' => 'Furious Grab delegates to the shared Grapple route.',
    ],
    'furious-sprint' => [
      'actions' => [
        [
          'id' => 'furious-sprint',
          'name' => 'Furious Sprint',
          'action_cost' => 2,
          'activity' => 'stride',
          'traits' => ['Rage'],
          'speed_multiplier' => 5,
          'straight_line' => TRUE,
        ],
      ],
      'note' => 'Furious Sprint uses the shared Stride route with a speed multiplier.',
    ],
    'terrifying-howl' => [
      'actions' => [
        [
          'id' => 'terrifying-howl',
          'name' => 'Terrifying Howl',
          'action_cost' => 1,
          'activity' => 'area_attack',
          'traits' => ['Auditory', 'Rage'],
          'requirements' => ['active_rage' => TRUE, 'feat' => 'intimidating-glare'],
          'area_options' => [
            ['shape' => 'emanation', 'size_ft' => 30],
          ],
          'target_filter' => 'enemies',
          'save' => 'will',
          'conditions_caused' => ['frightened'],
          'outcomes' => [
            'Failure' => 'frightened 1',
            'Critical Failure' => 'frightened 2',
          ],
        ],
      ],
      'note' => 'Terrifying Howl uses shared AOE targeting and condition/save resolution.',
    ],
    'spirits-interference' => [
      'actions' => [
        [
          'id' => 'spirits-interference',
          'name' => "Spirits' Interference",
          'action_cost' => 1,
          'activity' => 'rage_spirit_interference',
          'traits' => ['Divine', 'Necromancy', 'Rage'],
          'requirements' => ['active_rage' => TRUE, 'instinct' => 'spirit'],
          'duration' => 'until_rage_ends',
        ],
      ],
      'override' => [
        'modifies' => 'incoming_ranged_attack',
        'condition' => 'while_raging',
        'flat_check_dc' => 5,
      ],
      'note' => 'Spirits\' Interference adds a Rage-owned DC 5 flat check to incoming ranged attacks.',
    ],
    'animal-rage' => [
      'actions' => [
        [
          'id' => 'animal-rage',
          'name' => 'Animal Rage',
          'action_cost' => 1,
          'activity' => 'rage_battle_form',
          'traits' => ['Concentrate', 'Polymorph', 'Primal', 'Rage', 'Transmutation'],
          'requirements' => ['active_rage' => TRUE, 'instinct' => 'animal'],
          'form_reference' => 'animal_form_rank_3',
          'duration' => 'until_rage_ends',
          'retains_own_statistics' => TRUE,
          'retains_rage_effects' => TRUE,
        ],
      ],
      'note' => 'Animal Rage enters the shared Rage battle-form state without replacing Rage.',
    ],
    'share-rage' => [
      'actions' => [
        [
          'id' => 'share-rage',
          'name' => 'Share Rage',
          'action_cost' => 1,
          'activity' => 'share_rage',
          'traits' => ['Auditory', 'Visual'],
          'requirements' => ['active_rage' => TRUE],
          'target' => 'willing_ally',
          'range_feet' => 30,
          'usage_limit' => 'once_per_rage',
          'allow_concentrate' => TRUE,
        ],
      ],
      'note' => 'Share Rage projects the owner\'s Rage effects onto one willing ally.',
    ],
    'thrash' => [
      'actions' => [
        [
          'id' => 'thrash',
          'name' => 'Thrash',
          'action_cost' => 1,
          'activity' => 'save_damage',
          'traits' => ['Rage'],
          'requirements' => ['active_rage' => TRUE, 'target_condition' => 'grabbed'],
          'damage_formula' => 'strength_modifier_plus_weapon_specialization_plus_rage',
          'damage_type' => 'bludgeoning',
          'save' => 'basic_fortitude',
          'save_dc' => 'class_dc',
        ],
      ],
      'note' => 'Thrash uses the shared save/damage resolver against a grabbed foe.',
    ],
    'come-and-get-me' => [
      'actions' => [
        [
          'id' => 'come-and-get-me',
          'name' => 'Come and Get Me',
          'action_cost' => 1,
          'activity' => 'raging_challenge_stance',
          'traits' => ['Concentrate', 'Rage'],
          'ac_penalty' => -2,
          'state_key' => 'come_and_get_me',
          'duration' => 'until_rage_ends',
          'actor_is_flat_footed' => TRUE,
          'incoming_damage_bonus' => 2,
          'incoming_damage_bonus_type' => 'circumstance',
          'attacker_flat_footed_after_hit' => TRUE,
          'temporary_hp_on_returned_strike' => 'constitution_modifier',
          'critical_temporary_hp_multiplier' => 2,
        ],
      ],
      'note' => 'Come and Get Me stores a Rage-owned challenge stance consumed by shared reactions.',
    ],
    'great-cleave' => [
      'override' => [
        'modifies' => 'cleave',
        'cleave_can_chain_repeatedly' => TRUE,
        'chain_condition' => 'each_target_killed_or_knocked_out',
        'chain_target' => 'new_adjacent_foe',
      ],
      'note' => 'Great Cleave extends the shared Cleave reaction while each target drops.',
    ],
    'spirit-s-wrath' => [
      'actions' => [
        [
          'id' => 'spirit-s-wrath',
          'name' => "Spirit's Wrath",
          'action_cost' => 1,
          'activity' => 'ranged_strike',
          'traits' => ['Attack'],
          'requirements' => ['instinct' => 'spirit', 'active_rage' => FALSE],
          'range_feet' => 120,
          'weapon_type' => 'ranged',
          'attack_stat' => 'strength',
          'item_bonus' => 2,
          'damage_formula' => '4d8_plus_constitution',
          'damage_type' => 'spirit_damage_type',
          'multiple_attack_penalty_applies' => TRUE,
          'on_critical_success_conditions' => [
            ['condition' => 'frightened', 'value' => 1, 'duration' => ['type' => 'encounter', 'remaining' => NULL]],
          ],
        ],
      ],
      'note' => "Spirit's Wrath uses the shared ranged Strike and condition paths.",
    ],
    'titan-s-stature' => [
      'override' => [
        'modifies' => 'giant-s-stature',
        'size_override' => 'huge',
        'size_reach_bonus_ft' => 10,
        'clumsy_value' => 1,
      ],
      'note' => 'Titan\'s Stature upgrades the existing Giant\'s Stature size state.',
    ],
    'awesome-blow' => [
      'override' => [
        'modifies' => 'knockback',
        'use_athletics_save' => 'fortitude_dc',
        'on_critical_success' => [
          'forced_movement_feet' => 10,
          'prone' => TRUE,
        ],
        'on_success' => [
          'forced_movement_feet' => 5,
          'prone' => TRUE,
        ],
        'on_failure' => 'normal_knockback',
      ],
      'note' => 'Awesome Blow augments the shared Knockback/Shove resolution.',
    ],
    'vengeful-strike' => [
      'actions' => [
        [
          'id' => 'vengeful-strike',
          'name' => 'Vengeful Strike',
          'action_cost' => 'reaction',
          'activity' => 'melee_strike',
          'traits' => ['Rage'],
          'trigger' => 'creature_in_reach_succeeds_or_crits_against_you',
          'requirements' => ['rage_stance' => 'come_and_get_me'],
          'multiple_attack_penalty_applies' => FALSE,
        ],
      ],
      'note' => 'Vengeful Strike uses the shared Strike reaction path and Rage stance state.',
    ],
    'predator-s-pounce' => [
      'actions' => [
        [
          'id' => 'predator-s-pounce',
          'name' => 'Predator\'s Pounce',
          'action_cost' => 1,
          'activity' => 'movement_strike',
          'traits' => ['Flourish', 'Open', 'Rage'],
          'requirements' => [
            'instinct' => 'animal',
            'armor' => ['unarmored', 'light'],
          ],
        ],
      ],
      'note' => 'Predator\'s Pounce composes shared movement and Strike routes.',
    ],
    'giant-s-lunge' => [
      'override' => [
        'modifies' => 'strike',
        'condition' => 'while_raging',
        'reach_bonus_ft' => 10,
        'requires_instinct' => 'giant',
      ],
      'note' => 'Giant\'s Lunge configures the shared Strike reach resolver.',
    ],
    'giant-s-stature' => [
      'actions' => [
        [
          'id' => 'giant-s-stature',
          'name' => 'Giant\'s Stature',
          'action_cost' => 1,
          'activity' => 'rage_size_change',
          'traits' => ['Polymorph', 'Primal', 'Rage', 'Transmutation'],
          'requirements' => ['active_rage' => TRUE, 'instinct' => 'giant'],
          'size' => 'large',
          'clumsy_value' => 1,
          'duration' => 'until_rage_ends',
        ],
      ],
      'note' => 'Giant\'s Stature updates canonical Rage size/reach state.',
    ],
    'dragon-s-rage-wings' => [
      'actions' => [
        [
          'id' => 'dragon-s-rage-wings',
          'name' => 'Dragon\'s Rage Wings',
          'action_cost' => 1,
          'activity' => 'rage_movement_mode',
          'traits' => ['Morph', 'Primal', 'Rage', 'Transmutation'],
          'requirements' => ['active_rage' => TRUE, 'instinct' => 'dragon'],
          'movement_mode' => 'fly',
          'movement_speed_source' => 'land',
        ],
      ],
      'note' => 'Dragon\'s Rage Wings adds canonical Rage flight state.',
    ],
    'collateral-thrash' => [
      'override' => [
        'modifies' => 'thrash',
        'secondary_target' => 'adjacent_foe',
        'secondary_save' => 'basic_reflex',
        'secondary_save_dc' => 'class_dc',
      ],
      'note' => 'Collateral Thrash applies the shared Thrash damage packet to an adjacent foe.',
    ],
    'dragon-transformation' => [
      'actions' => [
        [
          'id' => 'dragon-transformation',
          'name' => 'Dragon Transformation',
          'action_cost' => 1,
          'activity' => 'rage_battle_form',
          'traits' => ['Concentrate', 'Polymorph', 'Primal', 'Rage', 'Transmutation'],
          'requirements' => ['active_rage' => TRUE, 'instinct' => 'dragon', 'feat' => 'dragon-s-rage-wings'],
          'form_reference' => 'dragon_form_rank_6',
          'duration' => 'until_rage_ends',
          'retains_own_armor_class_and_attack' => TRUE,
          'retains_rage_effects' => TRUE,
          'breath_save_dc' => 'class_dc',
          'level_18_fly_speed_bonus_ft' => 20,
          'level_18_damage_bonus' => 12,
          'level_18_breath_bonus' => 14,
        ],
      ],
      'note' => 'Dragon Transformation enters a Rage-owned dragon battle-form state.',
    ],
    'quaking-stomp' => [
      'actions' => [
        [
          'id' => 'quaking-stomp',
          'name' => 'Quaking Stomp',
          'action_cost' => 1,
          'activity' => 'area_attack',
          'traits' => ['Manipulate', 'Rage'],
          'requirements' => ['active_rage' => TRUE],
          'usage_limit' => 'once_per_ten_minutes',
          'area_options' => [
            ['shape' => 'emanation', 'size_ft' => 60],
          ],
          'target_filter' => 'all_creatures',
          'save' => 'reflex',
          'conditions_caused' => ['prone'],
          'outcomes' => [
            'Failure' => 'prone',
            'Critical Failure' => 'prone and difficult_terrain',
          ],
        ],
      ],
      'note' => 'Quaking Stomp delegates its earthquake template and save outcomes to the shared AOE consumer.',
    ],
    'reckless-abandon' => [
      'override' => [
        'modifies' => 'rage_turn_start',
        'activation' => 'half_hit_points_or_less',
        'attack_bonus' => 2,
        'attack_bonus_type' => 'circumstance',
        'armor_class_penalty' => -2,
        'saving_throw_penalty' => -1,
        'duration' => 'until_rage_ends_or_hp_above_half',
      ],
      'note' => 'Reckless Abandon projects a Rage turn-start state until the Barbarian recovers above half HP.',
    ],
    'perfect-clarity' => [
      'actions' => [
        [
          'id' => 'perfect-clarity',
          'name' => 'Perfect Clarity',
          'action_cost' => 'reaction',
          'activity' => 'fortune_reroll',
          'traits' => ['Concentrate', 'Fortune', 'Rage'],
          'trigger' => 'you_fail_or_critically_fail_attack_or_will_save',
          'requirements' => ['active_rage' => TRUE],
          'reroll_bonus' => 2,
          'use_better_result' => TRUE,
          'end_rage' => TRUE,
        ],
      ],
      'note' => 'Perfect Clarity uses the shared fortune reroll consumer and ends Rage afterward.',
    ],
    'contagious-rage' => [
      'override' => [
        'modifies' => 'share-rage',
        'usage_limit' => 'unlimited_per_rage',
        'remove_once_per_rage_requirement' => TRUE,
        'shared_benefits' => ['instinct_ability', 'weapon_specialization_instinct_bonus'],
        'requires_shared_anathema_acceptance' => TRUE,
      ],
      'note' => 'Contagious Rage extends the canonical Share Rage route and its projected benefits.',
    ],
    'vicious-evisceration' => [
      'actions' => [
        [
          'id' => 'vicious-evisceration',
          'name' => 'Vicious Evisceration',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'traits' => ['Rage'],
          'requirements' => ['active_rage' => TRUE, 'feat' => 'thrash'],
          'on_success_conditions' => [
            ['condition' => 'drained', 'value' => 1, 'duration' => ['type' => 'persistent']],
          ],
          'on_critical_success_conditions' => [
            ['condition' => 'drained', 'value' => 2, 'duration' => ['type' => 'persistent']],
          ],
        ],
      ],
      'note' => 'Vicious Evisceration uses the shared Strike and drained condition contracts.',
    ],
    'brutal-critical' => [
      'override' => [
        'modifies' => 'strike',
        'critical_extra_weapon_damage_dice' => 1,
        'critical_persistent_damage' => [
          'condition' => 'persistent_damage_bleed',
          'weapon_damage_dice_multiplier' => 2,
        ],
      ],
      'note' => 'Brutal Critical extends the shared critical damage and persistent bleed pipeline.',
    ],
    'dragon-s-rage-breath' => [
      'actions' => [
        [
          'id' => 'dragon-s-rage-breath',
          'name' => 'Dragon\'s Rage Breath',
          'action_cost' => 2,
          'activity' => 'area_attack',
          'traits' => ['Concentrate', 'Evocation', 'Rage'],
          'requirements' => [
            'active_rage' => TRUE,
            'instinct' => 'dragon',
            'once_per_rage' => TRUE,
          ],
          'area_options' => [
            ['shape' => 'cone', 'size_ft' => 30],
            ['shape' => 'line', 'size_ft' => 60],
          ],
          'target_filter' => 'enemies',
          'damage_formula' => 'level_d6',
          'damage_type_source' => 'dragon_instinct',
          'save' => 'basic_reflex',
          'save_dc' => 'class_dc',
        ],
      ],
      'note' => 'Dragon\'s Rage Breath uses the canonical AOE template, save, and damage pipeline.',
    ],
    'champion-cause' => [
      'flags' => [
        'requires_champion_cause' => TRUE,
        'champion_code_enforced' => TRUE,
      ],
      'note' => 'Champion Cause owns deity alignment, cause, tenets, code suspension, and the selected Champion reaction.',
    ],
    'champions-reaction' => [
      'actions' => [
        [
          'id' => 'champions-reaction',
          'name' => "Champion's Reaction",
          'action_cost' => 'reaction',
          'activity' => 'champion_reaction',
          'trigger' => 'enemy_harms_or_controls_ally_within_15_feet',
          'resistance_formula' => '2_plus_level',
          'cause_selected' => TRUE,
        ],
      ],
      'note' => 'Champion reactions share one trigger, damage-resistance, condition, movement, and Strike contract.',
    ],
    'lay-on-hands' => [
      'actions' => [
        [
          'id' => 'lay-on-hands',
          'name' => 'Lay on Hands',
          'action_cost' => 1,
          'activity' => 'devotion_healing',
          'focus_cost' => 1,
          'range' => 'touch',
          'healing_formula' => '6_plus_6_per_heightened_rank',
          'damage_undead_formula' => '1_plus_level',
          'save' => 'basic_fortitude',
          'target' => 'living_or_undead_creature',
        ],
      ],
      'override' => [
        'focus_pool_start' => 1,
        'refocus' => '10_minutes_prayer_or_deity_service',
        'auto_heighten_formula' => 'half_level_rounded_up',
        'spellcasting_ability' => 'charisma',
      ],
      'note' => 'Lay on Hands uses the canonical healing/damage and focus-spell resource consumers.',
    ],
    'divine-ally' => [
      'flags' => ['select_divine_ally' => TRUE],
      'note' => 'Divine Ally stores one permanent blade, shield, or steed selection.',
    ],
    'champion-weapon-expertise' => [
      'override' => [
        'proficiency_ranks' => ['simple_weapons' => 'expert', 'martial_weapons' => 'expert', 'unarmed' => 'expert'],
      ],
      'note' => 'Champion Weapon Expertise is consumed by canonical proficiency projection.',
    ],
    'champion-armor-expertise' => [
      'override' => [
        'proficiency_ranks' => ['unarmored' => 'expert', 'light_armor' => 'expert', 'medium_armor' => 'expert', 'heavy_armor' => 'expert'],
      ],
      'note' => 'Champion Armor Expertise is consumed by armor proficiency projection.',
    ],
    'weapon-specialization-champion' => [
      'override' => [
        'weapon_damage_bonus_formula' => 'expert_2_master_3_legendary_4',
      ],
      'note' => 'Champion Weapon Specialization uses the shared proficiency-rank damage formula.',
    ],
    'champion-expertise' => [
      'override' => [
        'proficiency_ranks' => ['class_dc' => 'expert', 'divine_spell_attack' => 'expert', 'divine_spell_dc' => 'expert'],
      ],
      'note' => 'Champion Expertise upgrades class DC and divine spell proficiency.',
    ],
    'divine-smite' => [
      'override' => [
        'modifies' => 'champions-reaction',
        'persistent_good_damage' => 'charisma_modifier',
      ],
      'note' => 'Divine Smite adds persistent good damage to a successful Champion reaction.',
    ],
    'juggernaut-champion' => [
      'override' => [
        'proficiency_ranks' => ['fortitude' => 'master'],
        'saving_throw_upgrade' => ['save' => 'fortitude', 'from' => 'success', 'to' => 'critical_success'],
      ],
      'note' => 'Champion Juggernaut uses the shared save proficiency and outcome upgrade paths.',
    ],
    'champion-reflex-expertise' => [
      'override' => ['proficiency_ranks' => ['reflex' => 'expert']],
      'note' => 'Champion Reflex Expertise is consumed by saving-throw projection.',
    ],
    'champion-perception-expertise' => [
      'override' => ['proficiency_ranks' => ['perception' => 'expert']],
      'note' => 'Champion Perception Expertise is consumed by sense/proficiency projection.',
    ],
    'divine-will' => [
      'override' => [
        'proficiency_ranks' => ['will' => 'master'],
        'saving_throw_upgrade' => ['save' => 'will', 'from' => 'success', 'to' => 'critical_success'],
      ],
      'note' => 'Divine Will uses the shared save proficiency and outcome upgrade paths.',
    ],
    'exalt' => [
      'override' => [
        'modifies' => 'champions-reaction',
        'allies_within_feet' => 15,
        'allied_retributive_strike_penalty' => -5,
        'glimpse_resistance_reduced_per_additional_ally' => 2,
        'allies_gain_free_step' => TRUE,
      ],
      'note' => 'Exalt extends the shared Champion reaction projection to nearby allies.',
    ],
    'champion-armor-mastery' => [
      'override' => [
        'proficiency_ranks' => ['unarmored' => 'master', 'light_armor' => 'master', 'medium_armor' => 'master', 'heavy_armor' => 'master'],
      ],
      'note' => 'Champion Armor Mastery is consumed by canonical armor proficiency.',
    ],
    'champion-weapon-mastery' => [
      'override' => [
        'proficiency_ranks' => ['simple_weapons' => 'master', 'martial_weapons' => 'master', 'unarmed' => 'master'],
      ],
      'note' => 'Champion Weapon Mastery is consumed by canonical weapon proficiency.',
    ],
    'greater-weapon-specialization-champion' => [
      'override' => [
        'weapon_damage_bonus_formula' => 'expert_4_master_6_legendary_8',
      ],
      'note' => 'Greater Champion Weapon Specialization uses the shared full-rank damage formula.',
    ],
    'champion-mastery' => [
      'override' => [
        'proficiency_ranks' => [
          'class_dc' => 'master',
          'divine_spell_attack' => 'master',
          'divine_spell_dc' => 'master',
          'unarmored' => 'legendary',
          'light_armor' => 'legendary',
          'medium_armor' => 'legendary',
          'heavy_armor' => 'legendary',
        ],
      ],
      'note' => 'Champion Mastery projects final class and armor proficiency ranks.',
    ],
    'heros-defiance' => [
      'actions' => [
        [
          'id' => 'heros-defiance',
          'name' => "Hero's Defiance",
          'activity' => 'heroic_survival',
          'action_cost' => 'free',
          'trigger' => 'reduced_to_zero_hp',
          'focus_cost' => 1,
          'survive_at_hp' => 1,
        ],
      ],
      'note' => 'Hero\'s Defiance uses the shared zero-HP and Focus Point lifecycle.',
    ],
    'deity-s-domain' => [
      'override' => [
        'focus_pool_bonus' => 1,
        'domain_spell_rank' => 'initial',
        'grant_type' => 'devotion_spell',
      ],
      'note' => 'Deity\'s Domain grants one selected domain spell and a Focus Point.',
    ],
    'desperate-prayer' => [
      'actions' => [
        [
          'id' => 'desperate-prayer',
          'name' => 'Desperate Prayer',
          'action_cost' => 'free',
          'bucket' => 'per_long_rest',
          'trigger' => 'turn_begins_with_empty_focus_pool',
          'max_uses' => 1,
          'effect' => 'recover_focus_points',
          'focus_points' => 1,
          'description' => 'Once per day, when your turn begins with no Focus Points, regain 1 Focus Point.',
        ],
      ],
      'note' => 'Desperate Prayer: Once per day, when your turn begins with no Focus Points, regain 1 Focus Point.',
    ],
    'ranged-reprisal' => [
      'override' => [
        'modifies' => 'retributive-strike',
        'allows_ranged_weapon' => TRUE,
        'step_into_reach_if_within_feet' => 5,
      ],
      'note' => 'Ranged Reprisal: You can make your Retributive Strike with a ranged weapon.',
    ],
    'unimpeded-step' => [
      'override' => [
        'modifies' => 'liberating-step',
        'ally_step_ignores' => ['difficult_terrain', 'greater_difficult_terrain', 'narrow_surfaces', 'uneven_ground'],
      ],
      'note' => 'Unimpeded Step: The movement an ally gains from your Liberating Step ignores difficult terrain, greater difficult terrain, narrow surfaces, and uneven ground.',
    ],
    'weight-of-guilt' => [
      'override' => [
        'modifies' => 'glimpse-of-redemption',
        'alternative_condition' => [
          'id' => 'stupefied',
          'value' => 2,
          'replaces' => 'enfeebled',
        ],
      ],
      'note' => 'Weight of Guilt: When a foe ignores your Glimpse of Redemption, you can make it stupefied 2 instead of enfeebled 2, for the same duration.',
    ],
    'divine-grace' => [
      'actions' => [
        [
          'id' => 'divine-grace',
          'name' => 'Divine Grace',
          'action_cost' => 'reaction',
          'activity' => 'reaction_save_bonus',
          'trigger' => 'you_attempt_save_against_spell',
          'save_bonus' => 2,
          'bonus_type' => 'circumstance',
        ],
      ],
      'note' => 'Divine Grace applies through the shared save modifier reaction window.',
    ],
    'dragonslayer-oath' => [
      'override' => [
        'oath' => TRUE,
        'target_trait' => 'dragon',
        'requires_tenet' => 'good',
        'champion_reaction_damage_bonus' => 4,
        'champion_reaction_damage_bonus_at_level_15' => 6,
        'champion_reaction_resistance' => '7_plus_level',
        'liberator_bonus_steps' => 4,
      ],
      'note' => 'Dragonslayer Oath enforces a single-Oath tenet and upgrades shared Champion reactions.',
    ],
    'fiendsbane-oath' => [
      'override' => [
        'oath' => TRUE,
        'target_trait' => 'fiend',
        'requires_tenet' => 'good',
        'champion_reaction_damage_bonus' => 4,
        'champion_reaction_damage_bonus_at_level_15' => 6,
        'champion_reaction_resistance' => '7_plus_level',
        'liberator_bonus_steps' => 4,
      ],
      'note' => 'Fiendsbane Oath applies the shared Champion reaction upgrades to fiends.',
    ],
    'shining-oath' => [
      'override' => [
        'oath' => TRUE,
        'target_trait' => 'undead',
        'requires_tenet' => 'good',
        'champion_reaction_damage_bonus' => 4,
        'champion_reaction_damage_bonus_at_level_15' => 6,
        'champion_reaction_resistance' => '7_plus_level',
        'liberator_bonus_steps' => 4,
      ],
      'note' => 'Shining Oath applies the shared Champion reaction upgrades to undead.',
    ],
    'vengeful-oath' => [
      'override' => [
        'oath' => TRUE,
        'requires_cause' => 'paladin',
        'modifies' => 'lay-on-hands',
        'allows_good_damage_against_witnessed_evil_actor' => TRUE,
      ],
      'note' => 'Vengeful Oath permits Lay on Hands damage against a witnessed evildoer.',
    ],
    'aura-of-courage' => [
      'override' => [
        'condition' => 'frightened',
        'self_value_reduction_on_gain' => 1,
        'allies_within_feet' => 15,
        'ally_value_reduction_at_turn_end' => 1,
      ],
      'note' => 'Aura of Courage uses the shared condition-value and ally aura lifecycle.',
    ],
    'divine-health' => [
      'override' => [
        'save_context' => 'disease',
        'save_bonus' => 1,
        'bonus_type' => 'status',
        'success_to_critical_success' => TRUE,
      ],
      'note' => 'Divine Health configures the shared saving-throw modifier and outcome upgrade path.',
    ],
    'mercy' => [
      'actions' => [
        [
          'id' => 'mercy',
          'name' => 'Mercy',
          'action_cost' => 1,
          'activity' => 'metamagic',
          'traits' => ['Concentrate', 'Metamagic'],
          'modifies' => 'lay-on-hands',
          'counteract_conditions' => ['fear', 'paralyzed'],
        ],
      ],
      'note' => 'Mercy augments the immediately following Lay on Hands through the shared metamagic route.',
    ],
    'litany-against-wrath' => [
      'override' => [
        'grant_devotion_spell' => 'litany-against-wrath',
        'focus_pool_bonus' => 1,
      ],
      'note' => 'Litany Against Wrath grants a devotion spell and Focus Point.',
    ],
    'loyal-warhorse' => [
      'override' => [
        'requires_divine_ally' => 'steed',
        'animal_companion_advancement' => 'mature',
        'compulsion_cannot_attack_owner' => TRUE,
      ],
      'note' => 'Loyal Warhorse upgrades the existing Steed Ally animal companion.',
    ],
    'smite-evil' => [
      'actions' => [
        [
          'id' => 'smite-evil',
          'name' => 'Smite Evil',
          'action_cost' => 1,
          'activity' => 'mark_enemy',
          'requirements' => ['divine_ally' => 'blade', 'visible_enemy' => TRUE],
          'duration' => 'until_start_of_next_turn',
          'damage_bonus' => 4,
          'damage_type' => 'good',
          'damage_bonus_at_master' => 6,
        ],
      ],
      'note' => 'Smite Evil marks a visible foe for shared Strike damage projection.',
    ],
    'advanced-deity-s-domain' => [
      'override' => [
        'requires_feat' => 'deity-s-domain',
        'domain_spell_rank' => 'advanced',
        'focus_pool_bonus' => 1,
      ],
      'note' => 'Advanced Deity\'s Domain grants an advanced domain devotion spell and Focus Point.',
    ],
    'greater-mercy' => [
      'override' => [
        'modifies' => 'mercy',
        'counteract_conditions' => ['blinded', 'deafened', 'sickened', 'slowed'],
      ],
      'note' => 'Greater Mercy extends the shared Mercy condition list.',
    ],
    'heal-mount' => [
      'override' => [
        'modifies' => 'lay-on-hands',
        'requires_divine_ally' => 'steed',
        'mount_healing_formula' => '10_plus_10_per_heightened_rank',
      ],
      'note' => 'Heal Mount specializes Lay on Hands for the Steed Ally.',
    ],
    'second-ally' => [
      'override' => [
        'additional_divine_ally_choices' => 1,
      ],
      'note' => 'Second Ally permits one additional permanent Divine Ally.',
    ],
    'sense-evil' => [
      'override' => [
        'sense' => 'evil_aura',
        'levels' => ['powerful', 'overwhelming'],
        'precision' => 'vague',
        'concealed_aura_contest' => ['deception', 'perception_dc'],
      ],
      'note' => 'Sense Evil projects a shared imprecise evil-aura sense contract.',
    ],
    'devoted-focus' => [
      'override' => [
        'refocus_minimum_spent' => 2,
        'refocus_recovery' => 2,
      ],
      'note' => 'Devoted Focus upgrades the canonical Refocus resource consumer.',
    ],
    'imposing-destrier' => [
      'override' => [
        'requires_divine_ally' => 'steed',
        'animal_companion_advancement_options' => ['nimble', 'savage'],
        'actions_without_command' => ['stride', 'strike'],
      ],
      'note' => 'Imposing Destrier advances and independently commands the Steed Ally.',
    ],
    'litany-against-sloth' => [
      'override' => [
        'grant_devotion_spell' => 'litany-against-sloth',
        'focus_pool_bonus' => 1,
      ],
      'note' => 'Litany Against Sloth grants a devotion spell and Focus Point.',
    ],
    'radiant-blade-spirit' => [
      'override' => [
        'requires_divine_ally' => 'blade',
        'property_runes_add' => ['flaming', 'anarchic', 'axiomatic', 'holy', 'unholy'],
      ],
      'note' => 'Radiant Blade Spirit extends the Blade Ally rune selection contract.',
    ],
    'shield-of-reckoning' => [
      'actions' => [
        [
          'id' => 'shield-of-reckoning',
          'name' => 'Shield of Reckoning',
          'action_cost' => 'reaction',
          'activity' => 'reaction_combination',
          'traits' => ['Flourish'],
          'trigger' => 'same_attack_triggers_shield_block_and_champion_reaction',
          'combines' => ['shield-block', 'champions-reaction'],
        ],
      ],
      'note' => 'Shield of Reckoning composes existing Shield Block and Champion reaction routes.',
    ],
    'affliction-mercy' => [
      'override' => [
        'modifies' => 'mercy',
        'counteract_conditions' => ['curse', 'disease', 'poison'],
      ],
      'note' => 'Affliction Mercy extends the shared Mercy counteract path.',
    ],
    'aura-of-faith' => [
      'override' => [
        'aura_radius_feet' => 15,
        'self_strike_damage' => ['amount' => 1, 'type' => 'good', 'target_trait' => 'evil'],
        'ally_first_hit_each_round' => ['amount' => 1, 'type' => 'good'],
      ],
      'note' => 'Aura of Faith configures shared per-round aligned aura damage.',
    ],
    'blade-of-justice' => [
      'actions' => [
        [
          'id' => 'blade-of-justice',
          'name' => 'Blade of Justice',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'traits' => ['Good'],
          'requirements' => ['witnessed_target_harm_ally_or_innocent' => TRUE],
          'extra_weapon_damage_dice_against_trait' => ['trait' => 'evil', 'dice' => 2],
          'convert_physical_damage_to' => 'good',
          'can_trigger_retributive_strike_effects' => TRUE,
        ],
      ],
      'note' => 'Blade of Justice reuses the shared Strike, damage-type, and reaction-effect contracts.',
    ],
    'champion-s-sacrifice' => [
      'override' => [
        'grant_devotion_spell' => 'champion-s-sacrifice',
        'focus_pool_bonus' => 1,
      ],
      'note' => 'Champion\'s Sacrifice grants a devotion spell and Focus Point.',
    ],
    'divine-wall' => [
      'override' => [
        'requires_raised_or_wielded_shield' => TRUE,
        'adjacent_enemy_terrain' => 'difficult',
      ],
      'note' => 'Divine Wall adds shield-owned difficult terrain to shared movement validation.',
    ],
    'lasting-doubt' => [
      'override' => [
        'modifies' => 'glimpse-of-redemption',
        'followup_condition' => 'enfeebled',
        'followup_value' => 1,
        'duration' => '1_minute',
        'weight_of_guilt_followup_condition' => 'stupefied',
      ],
      'note' => 'Lasting Doubt applies a reduced follow-up condition after Glimpse expires.',
    ],
    'liberating-stride' => [
      'override' => [
        'modifies' => 'liberating-step',
        'ally_movement' => 'stride',
        'maximum' => 'half_speed',
        'exalt_target_exception' => 'triggering_ally_only',
      ],
      'note' => 'Liberating Stride upgrades the shared Liberating Step movement effect.',
    ],
    'anchoring-aura' => [
      'override' => [
        'requires_oath' => 'fiendsbane-oath',
        'aura_radius_feet' => 15,
        'counteracts' => ['teleportation'],
        'target_trait' => 'fiend',
      ],
      'note' => 'Anchoring Aura adds fiend teleport counteraction to the shared aura/counteract path.',
    ],
    'aura-of-life' => [
      'override' => [
        'requires_oath' => 'shining-oath',
        'aura_radius_feet' => 15,
        'resistance' => ['negative' => 5],
        'saving_throw_bonus' => ['context' => 'necromancy', 'amount' => 1, 'type' => 'status'],
      ],
      'note' => 'Aura of Life shares negative resistance and necromancy save modifiers with allies.',
    ],
    'aura-of-righteousness' => [
      'override' => [
        'aura_radius_feet' => 15,
        'resistance' => ['evil' => 5],
      ],
      'note' => 'Aura of Righteousness shares evil resistance with nearby allies.',
    ],
    'aura-of-vengeance' => [
      'override' => [
        'modifies' => 'exalt',
        'requires_oath' => 'vengeful-oath',
        'allied_retributive_strike_penalty' => -2,
      ],
      'note' => 'Aura of Vengeance lowers Exalt\'s shared allied Retributive Strike penalty.',
    ],
    'divine-reflexes' => [
      'override' => [
        'modifies' => 'turn_actions',
        'source_feat' => 'divine-reflexes',
        'extra_actions' => 1,
        'extra_action_scope' => 'champions_reaction',
        'extra_reaction_scope' => 'champions-reaction',
        'expires' => 'end_of_turn',
      ],
      'note' => 'Divine Reflexes adds a Champion-reaction-only resource to the turn pool.',
    ],
    'litany-of-righteousness' => [
      'override' => [
        'grant_devotion_spell' => 'litany-of-righteousness',
        'focus_pool_bonus' => 1,
      ],
      'note' => 'Litany of Righteousness grants a devotion spell and Focus Point.',
    ],
    'wyrmbane-aura' => [
      'override' => [
        'requires_oath' => 'dragonslayer-oath',
        'aura_radius_feet' => 15,
        'resistance_types' => ['acid', 'cold', 'electricity', 'fire', 'poison'],
        'resistance_formula' => 'charisma_modifier',
        'dragon_breath_resistance_formula' => 'half_level',
      ],
      'note' => 'Wyrmbane Aura shares elemental and dragon-breath resistance through the aura engine.',
    ],
    'auspicious-mount' => [
      'override' => [
        'requires_divine_ally' => 'steed',
        'mount_fly_speed_equals_speed' => TRUE,
        'mount_hit_point_bonus' => 40,
        'mount_weakness' => ['evil' => 10],
        'mount_traits_add' => ['celestial'],
        'mount_senses_add' => ['darkvision'],
      ],
      'note' => 'Auspicious Mount advances the canonical Steed Ally projection.',
    ],
    'instrument-of-zeal' => [
      'override' => [
        'modifies' => ['blade-of-justice', 'retributive-strike'],
        'on_critical_success_extra_weapon_damage_dice' => 1,
        'on_critical_success_conditions' => [
          ['condition' => 'slowed', 'value' => 1, 'timing' => 'target_next_turn'],
        ],
      ],
      'note' => 'Instrument of Zeal augments shared critical-hit effects for zeal Strike sources.',
    ],
    'shield-of-grace' => [
      'override' => [
        'modifies' => 'shield-warden',
        'remaining_damage_split' => TRUE,
        'champion_share' => 0.5,
        'ally_share' => 0.5,
      ],
      'note' => 'Shield of Grace splits post-Block damage through the shared damage application consumer.',
    ],
    'celestial-form' => [
      'override' => [
        'fly_speed_equals_speed' => TRUE,
        'senses_add' => ['darkvision'],
        'traits_add' => ['celestial', 'servitor'],
      ],
      'note' => 'Celestial Form projects permanent movement, sense, and trait state.',
    ],
    'ultimate-mercy' => [
      'override' => [
        'modifies' => 'mercy',
        'lay_on_hands_resurrection' => TRUE,
        'maximum_death_since' => 'last_turn',
        'return_hp' => 1,
        'return_wounded' => 1,
        'blocked_death_traits' => ['death', 'disintegrate'],
      ],
      'note' => 'Ultimate Mercy augments Lay on Hands with the shared recovery lifecycle.',
    ],
    'celestial-mount' => [
      'override' => [
        'requires_divine_ally' => 'steed',
        'animal_companion_advancement' => 'specialized',
        'specialization_options' => ['auspice'],
      ],
      'note' => 'Celestial Mount advances the Steed Ally to a specialized companion.',
    ],
    'radiant-blade-master' => [
      'override' => [
        'requires_divine_ally' => 'blade',
        'property_runes_add' => ['dancing', 'greater-disrupting', 'keen'],
      ],
      'note' => 'Radiant Blade Master extends Blade Ally high-level rune selection.',
    ],
    'shield-paragon' => [
      'override' => [
        'requires_divine_ally' => 'shield',
        'always_raised' => TRUE,
        'health_multiplier' => 2,
        'broken_threshold_multiplier' => 2,
        'destroyed_returns_at_next_daily_preparation' => TRUE,
      ],
      'note' => 'Shield Paragon projects permanent raised-shield and shield lifecycle state.',
    ],
    'aggressive-block' => [
      'actions' => [
        [
          'id' => 'aggressive-block',
          'name' => 'Aggressive Block',
          'action_cost' => 'free',
          'activity' => 'reaction_followup',
          'trigger' => 'opponent_triggers_shield_block',
          'requirements' => [
            'opponent_maximum_size_delta' => 0,
          ],
          'choices' => [
            ['effect' => 'shove', 'distance_feet' => 5],
            ['effect' => 'condition', 'condition' => 'flat_footed', 'duration' => 'until_end_of_current_turn'],
          ],
          'description' => 'After Shield Block, force the triggering foe to accept a short shove or become flat-footed.',
        ],
      ],
      'note' => 'Aggressive Block uses the shared Shield Block, forced-movement, and condition contracts.',
    ],
    'guardian-s-deflection' => [
      'actions' => [
        [
          'id' => 'guardian-s-deflection',
          'name' => 'Guardian\'s Deflection',
          'action_cost' => 'reaction',
          'activity' => 'defend_ally',
          'trigger' => 'ally_in_reach_hit_by_attack',
          'requirements' => [
            'one_handed_melee_weapon' => TRUE,
            'free_hand' => TRUE,
          ],
          'ac_bonus' => 2,
          'ac_bonus_type' => 'circumstance',
          'only_when_degree_would_improve' => TRUE,
          'duration' => 'triggering_attack_only',
          'description' => 'Spend a reaction to improve an adjacent ally defense against one qualifying attack.',
        ],
      ],
      'note' => 'Guardian\'s Deflection uses the shared reaction and attack-degree contracts.',
    ],
    'reflexive-shield' => [
      'override' => [
        'modifies' => 'raise-shield',
        'shield_bonus_applies_to' => ['ac', 'reflex_saves'],
        'allows_shield_block_damage_source' => 'reflex_save',
        'requires_shield_block_ownership' => TRUE,
      ],
      'note' => 'Reflexive Shield extends the canonical raised-shield and Shield Block contracts.',
    ],
    'shield-warden' => [
      'override' => [
        'modifies' => 'shield-block',
        'can_block_for_adjacent_ally' => TRUE,
        'allows_adjacent_ally_target' => TRUE,
        'requires_divine_ally' => 'shield',
        'shield_hardness_source' => 'reactor',
        'remaining_damage_target' => 'protected_ally',
      ],
      'note' => 'Shield Warden reuses Shield Block with an adjacent-ally target.',
    ],
    'dueling-riposte' => [
      'actions' => [
        [
          'id' => 'dueling-riposte',
          'name' => 'Dueling Riposte',
          'action_cost' => 'reaction',
          'activity' => 'strike_or_disarm',
          'trigger' => 'creature_in_reach_critically_fails_melee_strike_against_you',
          'requirements' => [
            'active_stance' => 'dueling-parry',
          ],
          'allowed_followups' => ['strike', 'disarm'],
          'description' => 'Answer a qualifying critical failure in reach with a Strike or Disarm.',
        ],
      ],
      'note' => 'Dueling Riposte uses the shared reaction, Strike, and Disarm contracts.',
    ],
    'guiding-riposte' => [
      'override' => [
        'modifies' => 'dueling-riposte',
        'post_hit_forced_movement' => [
          'effect' => 'forced_movement',
          'maximum_feet' => 10,
          'destination_constraint' => 'within_source_reach',
          'action_cost' => 0,
        ],
      ],
      'note' => 'Guiding Riposte configures the shared post-reaction movement contract.',
    ],
    'mirror-shield' => [
      'actions' => [
        [
          'id' => 'mirror-shield',
          'name' => 'Mirror Shield',
          'action_cost' => 'reaction',
          'activity' => 'reflect_spell',
          'trigger' => 'opponent_critically_fails_spell_attack_vs_your_ac',
          'requirements' => [
            'shield_raised' => TRUE,
          ],
          'reflection_attack_type' => 'ranged',
          'description' => 'Reflect a critically failed spell attack back at its caster on a successful ranged attack.',
        ],
      ],
      'note' => 'Mirror Shield configures the canonical spell-reflection reaction packet.',
    ],
    'quick-shield-block' => [
      'override' => [
        'modifies' => 'turn_actions',
        'source_feat' => 'quick-shield-block',
        'extra_actions' => 1,
        'extra_action_scope' => 'shield_block',
        'expires' => 'end_of_turn',
        'extra_reaction_count' => 1,
        'extra_reaction_scope' => 'shield-block',
        'refresh' => 'turn_start',
      ],
      'note' => 'Quick Shield Block grants one restricted Shield Block reaction through the shared reaction economy.',
    ],
    'combat-reflexes' => [
      'override' => [
        'extra_reaction_count' => 1,
        'extra_reaction_scope' => 'attack-of-opportunity',
        'refresh' => 'turn_start',
      ],
      'note' => 'Combat Reflexes grants one restricted Attack of Opportunity reaction through the shared reaction economy.',
    ],
    'twin-riposte' => [
      'actions' => [
        [
          'id' => 'twin-riposte',
          'name' => 'Twin Riposte',
          'action_cost' => 'reaction',
          'activity' => 'strike_or_disarm',
          'trigger' => 'creature_in_reach_critically_fails_melee_strike_against_you',
          'requirements' => [
            'active_parry' => 'twin-parry',
          ],
          'allowed_followups' => ['strike', 'disarm'],
          'description' => 'Answer a qualifying critical failure in reach with a Strike or Disarm while Twin Parry applies.',
        ],
      ],
      'note' => 'Twin Riposte uses the shared reaction, Strike, and Disarm contracts.',
    ],
    'improved-dueling-riposte' => [
      'override' => [
        'modifies' => 'dueling-riposte',
        'extra_reaction_count' => 1,
        'extra_reaction_scope' => 'dueling-riposte',
        'active_parry_required' => FALSE,
        'refresh' => 'turn_start',
      ],
      'note' => 'Improved Dueling Riposte extends Dueling Riposte without duplicating its action.',
    ],
    'improved-twin-riposte' => [
      'override' => [
        'modifies' => 'twin-riposte',
        'extra_reaction_count' => 1,
        'extra_reaction_scope' => 'twin-riposte',
        'active_parry_required' => FALSE,
        'refresh' => 'turn_start',
        'optional_context' => 'hunted_prey',
      ],
      'note' => 'Improved Twin Riposte extends Twin Riposte without duplicating its action.',
    ],
    'improved-reflexive-shield' => [
      'override' => [
        'modifies' => 'reflexive-shield',
        'shield_block_applies_to_adjacent_allies' => TRUE,
        'damage_source_requirement' => 'same_reflex_save_effect',
      ],
      'note' => 'Improved Reflexive Shield extends the shared Reflexive Shield and Shield Block contracts to adjacent allies.',
    ],
    'boundless-reprisals' => [
      'override' => [
        'extra_reaction_count' => 1,
        'extra_reaction_scope' => 'fighter_feat_or_class_feature',
        'refresh' => 'enemy_turn_start',
        'expires' => 'end_of_enemy_turn',
      ],
      'note' => 'Boundless Reprisals grants one turn-scoped reaction through the shared reaction economy.',
    ],
    'combat-grab' => [
      'actions' => [
        [
          'id' => 'combat-grab',
          'name' => 'Combat Grab',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Press'],
          'requirements' => [
            'free_hand' => TRUE,
            'target_in_reach' => TRUE,
          ],
          'on_success_conditions' => [
            [
              'condition' => 'grabbed',
              'duration' => ['type' => 'until_escape_or_source_turn_end', 'remaining' => 1],
            ],
          ],
          'description' => 'Make a melee Strike and apply Grab after a successful hit until escape or the next source turn boundary.',
        ],
      ],
      'note' => 'Combat Grab reuses the shared Strike and grabbed-condition contracts.',
    ],
    'intimidating-strike' => [
      'actions' => [
        [
          'id' => 'intimidating-strike',
          'name' => 'Intimidating Strike',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'traits' => ['Emotion', 'Fear', 'Mental'],
          'on_success_conditions' => [
            [
              'condition' => 'frightened',
              'value' => 1,
              'duration' => ['type' => 'end_of_turn'],
            ],
          ],
          'on_critical_success_conditions' => [
            [
              'condition' => 'frightened',
              'value' => 2,
              'duration' => ['type' => 'end_of_turn'],
            ],
          ],
          'description' => 'Make a melee Strike and apply Frightened from the shared condition authority after a hit.',
        ],
      ],
      'note' => 'Intimidating Strike reuses the shared Strike and frightened-condition contracts.',
    ],
    'knockdown' => [
      'actions' => [
        [
          'id' => 'knockdown',
          'name' => 'Knockdown',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'traits' => ['Flourish'],
          'requirements' => [
            'skill' => ['Athletics' => 'trained'],
            'melee_weapon' => TRUE,
          ],
          'followup_action' => 'trip',
          'followup_uses_strike_map' => TRUE,
          'description' => 'Make a melee Strike followed by the shared Trip action while preserving the Strike MAP count.',
        ],
      ],
      'note' => 'Knockdown composes the shared Strike and Trip route instead of duplicating combat resolution.',
    ],
    'shatter-defenses' => [
      'actions' => [
        [
          'id' => 'shatter-defenses',
          'name' => 'Shatter Defenses',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Press'],
          'requirements' => [
            'target_condition' => 'frightened',
          ],
          'on_success_conditions' => [
            [
              'condition' => 'flat_footed',
              'duration' => ['type' => 'until_condition_ends', 'condition' => 'frightened'],
            ],
          ],
          'description' => 'Make a melee Strike against a frightened creature and apply Flat-Footed for the shared duration.',
        ],
      ],
      'note' => 'Shatter Defenses composes Strike, frightened-state lookup, and the canonical condition authority.',
    ],
    'brutish-shove' => [
      'actions' => [
        [
          'id' => 'brutish-shove',
          'name' => 'Brutish Shove',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Press'],
          'requirements' => [
            'two_handed_melee_weapon' => TRUE,
          ],
          'on_success_conditions' => [
            [
              'condition' => 'flat_footed',
              'duration' => ['type' => 'end_of_turn', 'remaining' => 1],
            ],
          ],
          'on_failure_conditions' => [
            [
              'condition' => 'flat_footed',
              'duration' => ['type' => 'end_of_turn', 'remaining' => 1],
            ],
          ],
          'followup_action' => 'shove',
          'followup_uses_strike_result' => TRUE,
          'followup_consumes_action' => FALSE,
          'description' => 'Make a melee Strike, apply Flat-Footed, and reuse the Shove route with the Strike outcome.',
        ],
      ],
      'note' => 'Brutish Shove composes shared Strike, Shove, and condition contracts.',
    ],
    'positioning-assault' => [
      'actions' => [
        [
          'id' => 'positioning-assault',
          'name' => 'Positioning Assault',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'traits' => ['Flourish'],
          'requirements' => [
            'two_handed_melee_weapon' => TRUE,
          ],
          'followup_action' => 'shove',
          'followup_uses_strike_result' => TRUE,
          'followup_consumes_action' => FALSE,
          'followup_success_distance_feet' => 5,
          'followup_critical_distance_feet' => 5,
          'description' => 'Make a melee Strike and reuse forced movement to reposition a hit target within reach.',
        ],
      ],
      'note' => 'Positioning Assault composes shared Strike and forced-movement contracts.',
    ],
    'disarming-twist' => [
      'actions' => [
        [
          'id' => 'disarming-twist',
          'name' => 'Disarming Twist',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Press'],
          'requirements' => [
            'one_handed_melee_weapon' => TRUE,
            'free_hand' => TRUE,
            'skill' => ['Athletics' => 'trained'],
          ],
          'followup_action' => 'disarm',
          'followup_uses_strike_result' => TRUE,
          'followup_consumes_action' => FALSE,
          'on_failure_conditions' => [
            [
              'condition' => 'flat_footed',
              'duration' => ['type' => 'end_of_turn', 'remaining' => 1],
            ],
          ],
          'description' => 'Make a melee Strike, reuse Disarm outcomes from the Strike, and apply Flat-Footed on failure.',
        ],
      ],
      'note' => 'Disarming Twist composes shared Strike, Disarm, and condition contracts.',
    ],
    'flinging-shove' => [
      'override' => [
        'modifies' => 'shove',
        'push_success_ft' => 10,
        'push_critical_ft' => 20,
        'failure_push_ft' => 5,
        'failure_push_source_action' => 'brutish-shove',
      ],
      'note' => 'Flinging Shove overrides shared Shove distance contracts without replacing Shove.',
    ],
    'improved-knockdown' => [
      'override' => [
        'modifies' => 'knockdown',
        'action_cost' => 1,
        'followup_forced_degree' => 'critical_success',
        'followup_consumes_action' => FALSE,
      ],
      'note' => 'Improved Knockdown converts the composed Trip follow-up into a no-extra-cost critical success.',
    ],
    'powerful-shove' => [
      'override' => [
        'modifies' => 'shove',
        'target_size_delta' => 2,
        'collision_damage' => 'strength_modifier',
      ],
      'note' => 'Powerful Shove extends the shared Shove size and collision contracts.',
    ],
    'advantageous-assault' => [
      'actions' => [
        [
          'id' => 'advantageous-assault',
          'name' => 'Advantageous Assault',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Press'],
          'requirements' => [
            'target_condition_any' => ['grabbed', 'prone', 'restrained'],
          ],
          'circumstance_damage_bonus' => 'weapon_dice_count',
          'two_handed_circumstance_damage_bonus' => 2,
          'on_failure_damage_mode' => 'weapon_dice_count',
          'description' => 'Make a Press Strike with circumstance damage tied to weapon dice and flat weapon-die-count damage on failure.',
        ],
      ],
      'note' => 'Advantageous Assault uses the shared Strike damage contract.',
    ],
    'certain-strike' => [
      'actions' => [
        [
          'id' => 'certain-strike',
          'name' => 'Certain Strike',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Press'],
          'on_failure_damage_mode' => 'fixed_addends',
          'description' => 'Make a Press Strike that retains only fixed damage addends on failure.',
        ],
      ],
      'note' => 'Certain Strike uses the shared Strike fixed-failure damage contract.',
    ],
    'brutal-finish' => [
      'actions' => [
        [
          'id' => 'brutal-finish',
          'name' => 'Brutal Finish',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Press'],
          'requirements' => [
            'two_handed_melee_weapon' => TRUE,
          ],
          'extra_weapon_damage_dice' => 1,
          'extra_weapon_damage_dice_at_level_18' => 2,
          'on_failure_damage_mode' => 'one_weapon_die',
          'ends_turn' => TRUE,
          'description' => 'Make a finishing Strike with an extra weapon die and one-weapon-die failure damage, then end the turn.',
        ],
      ],
      'note' => 'Brutal Finish uses the shared Strike damage and turn-end contracts.',
    ],
    'double-shot' => [
      'actions' => [
        [
          'id' => 'double-shot',
          'name' => 'Double Shot',
          'action_cost' => 2,
          'activity' => 'ranged_strike',
          'traits' => ['Flourish'],
          'requirements' => [
            'reload' => 0,
            'ranged_weapon' => TRUE,
          ],
          'strike_count' => 2,
          'attack_bonus_adjustment' => -2,
          'targets_must_differ' => TRUE,
          'shared_map_attack_number' => TRUE,
          'description' => 'Make two ranged Strikes at a shared starting MAP and a -2 attack adjustment against separate targets.',
        ],
      ],
      'note' => 'Double Shot uses the generic compound-Strike contract and shared action economy.',
    ],
    'assisting-shot' => [
      'actions' => [
        [
          'id' => 'assisting-shot',
          'name' => 'Assisting Shot',
          'action_cost' => 1,
          'activity' => 'ranged_strike',
          'traits' => ['Press'],
          'on_success_next_attack_bonus' => 1,
          'on_critical_success_next_attack_bonus' => 2,
          'next_attack_bonus_type' => 'circumstance',
          'description' => 'Make a ranged Press Strike and leave a one-use circumstance bonus for the next attack against the target.',
        ],
      ],
      'note' => 'Assisting Shot uses the shared Strike and temporary attack-bonus contracts.',
    ],
    'incredible-aim' => [
      'actions' => [
        [
          'id' => 'incredible-aim',
          'name' => 'Incredible Aim',
          'action_cost' => 2,
          'activity' => 'ranged_strike',
          'traits' => ['Concentrate'],
          'attack_bonus_adjustment' => 2,
          'ignore_concealed' => TRUE,
          'description' => 'Make a ranged Strike with a +2 circumstance bonus while ignoring concealment flat checks.',
        ],
      ],
      'note' => 'Incredible Aim uses the shared Strike attack-modifier and concealment contracts.',
    ],
    'incredible-ricochet' => [
      'actions' => [
        [
          'id' => 'incredible-ricochet',
          'name' => 'Incredible Ricochet',
          'action_cost' => 1,
          'activity' => 'ranged_strike',
          'traits' => ['Concentrate', 'Press'],
          'requires_target_attacked_this_turn' => TRUE,
          'ignore_concealed' => TRUE,
          'ignore_cover' => TRUE,
          'description' => 'Make a ranged Strike against a prior target this turn while ignoring concealment and cover.',
        ],
      ],
      'note' => 'Incredible Ricochet reuses the shared Strike attack-history, concealment, and cover contracts.',
    ],
    'impossible-volley' => [
      'actions' => [
        [
          'id' => 'impossible-volley',
          'name' => 'Impossible Volley',
          'action_cost' => 3,
          'activity' => 'ranged_strike',
          'traits' => ['Flourish', 'Open'],
          'requirements' => [
            'feat' => 'triple-shot',
            'weapon_traits' => ['volley'],
            'reload' => 0,
          ],
          'strike_count_mode' => 'target_count',
          'attack_bonus_adjustment' => -2,
          'shared_map_attack_number' => TRUE,
          'reuse_compound_damage_roll' => TRUE,
          'area_options' => [['shape' => 'burst', 'size_ft' => 10]],
          'target_filter' => 'enemies',
          'target_area' => '10_foot_burst_at_or_beyond_volley_range',
          'description' => 'Strike each selected enemy in the volley area at -2, using one shared damage roll and advancing MAP after all Strikes.',
        ],
      ],
      'note' => 'Impossible Volley extends the generic compound-Strike route with one damage roll across targets.',
    ],
    'swipe' => [
      'actions' => [
        [
          'id' => 'swipe',
          'name' => 'Swipe',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'traits' => ['Flourish'],
          'strike_count' => 2,
          'targets_must_differ' => TRUE,
          'shared_map_attack_number' => TRUE,
          'reuse_compound_damage_roll' => TRUE,
          'description' => 'Make one melee Strike against each of up to two adjacent foes using one damage roll.',
        ],
      ],
      'note' => 'Swipe reuses the shared compound-Strike and one-damage-roll contracts.',
    ],
    'whirlwind-strike' => [
      'actions' => [
        [
          'id' => 'whirlwind-strike',
          'name' => 'Whirlwind Strike',
          'action_cost' => 3,
          'activity' => 'melee_strike',
          'traits' => ['Flourish', 'Open'],
          'strike_count_mode' => 'target_count',
          'targets_must_differ' => TRUE,
          'shared_map_attack_number' => TRUE,
          'reuse_compound_damage_roll' => TRUE,
          'description' => 'Make one melee Strike against every selected enemy in reach using one shared damage roll.',
        ],
      ],
      'note' => 'Whirlwind Strike reuses compound-Strike routing and shared damage resolution.',
    ],
    'two-weapon-flurry' => [
      'actions' => [
        [
          'id' => 'two-weapon-flurry',
          'name' => 'Two-Weapon Flurry',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Flourish', 'Press'],
          'strike_count' => 2,
          'requires_two_weapons' => TRUE,
          'description' => 'Make one Strike with each of two wielded weapons through the shared compound route.',
        ],
      ],
      'note' => 'Two-Weapon Flurry reuses compound-Strike action economy with explicit weapon selection.',
    ],
    'guiding-finish' => [
      'actions' => [
        [
          'id' => 'guiding-finish',
          'name' => 'Guiding Finish',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Press'],
          'requirements' => [
            'one_handed_melee_weapon' => TRUE,
            'free_hand' => TRUE,
          ],
          'followup_action' => 'shove',
          'followup_uses_strike_result' => TRUE,
          'followup_consumes_action' => FALSE,
          'followup_success_distance_feet' => 10,
          'followup_critical_distance_feet' => 10,
          'followup_failure_distance_feet' => 5,
          'description' => 'Make a melee Strike and reuse forced movement to guide the target on success or failure.',
        ],
      ],
      'note' => 'Guiding Finish reuses the shared Strike and Shove forced-movement contracts.',
    ],
    'advanced-weapon-training' => [
      'override' => [
        'modifies' => 'weapon_proficiency',
        'advanced_weapons_use_group_selection' => TRUE,
        'selection_key' => 'weapon_group',
      ],
      'note' => 'Advanced Weapon Training selects one group and reuses the shared proficiency resolver.',
    ],
    'revealing-stab' => [
      'actions' => [
        [
          'id' => 'revealing-stab',
          'name' => 'Revealing Stab',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'requirements' => [
            'piercing_melee_weapon' => TRUE,
          ],
          'ignore_concealed' => TRUE,
          'hidden_flat_check_dc' => 5,
          'on_success_target_state' => [
            'lodged_weapon' => TRUE,
            'force_observed' => TRUE,
            'removal_interact_actions' => 2,
          ],
          'description' => 'Make a piercing Strike, bypassing concealment and lodging a weapon that reveals the target until removed.',
        ],
      ],
      'note' => 'Revealing Stab uses shared concealment and target-state update contracts.',
    ],
    'felling-strike' => [
      'actions' => [
        [
          'id' => 'felling-strike',
          'name' => 'Felling Strike',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'on_success_target_state' => [
            'requires_airborne' => TRUE,
            'forced_fall_distance_ft' => 120,
            'fall_damage' => FALSE,
          ],
          'on_critical_success_target_state' => [
            'disable_flight' => TRUE,
            'duration' => 'until_end_of_source_next_turn',
          ],
          'description' => 'Make a melee Strike that forces a flying target down and suppresses flight after a critical hit.',
        ],
      ],
      'note' => 'Felling Strike uses shared Strike outcomes and runtime movement-state updates.',
    ],
    'determination' => [
      'actions' => [
        [
          'id' => 'determination',
          'name' => 'Determination',
          'action_cost' => 1,
          'bucket' => 'per_long_rest',
          'activity' => 'condition_control',
          'frequency' => 'once_per_day',
          'requires_condition_row_id' => TRUE,
          'excludes_permanent_conditions' => TRUE,
          'counteract_rank_formula' => 'half_level',
          'description' => 'End one selected non-permanent condition through the canonical condition authority.',
        ],
      ],
      'resource' => [
        'bucket' => 'per_long_rest',
        'max_uses' => 1,
        'reset_on' => 'long_rest',
      ],
      'note' => 'Determination uses the shared condition lifecycle and feat-resource frequency contracts.',
    ],
    'desperate-finisher' => [
      'actions' => [
        [
          'id' => 'desperate-finisher',
          'name' => 'Desperate Finisher',
          'action_cost' => 'reaction',
          'activity' => 'reaction_press_followup',
          'trigger' => 'last_action_of_turn_completed',
          'requires_known_press_action' => TRUE,
          'forgo_reactions_until_next_turn' => TRUE,
          'description' => 'Spend the reaction to route a selected owned Press action after the final turn action.',
        ],
      ],
      'note' => 'Desperate Finisher delegates the selected Press action to the canonical feat route.',
    ],
    'lunge' => [
      'actions' => [
        [
          'id' => 'lunge',
          'name' => 'Lunge',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'requirements' => [
            'melee_weapon' => TRUE,
          ],
          'reach_bonus_ft' => 5,
          'allows_combat_maneuvers' => ['disarm', 'shove', 'trip'],
          'description' => 'Make a melee attack at five extra feet of reach or use the reach for a supported combat maneuver.',
        ],
      ],
      'note' => 'Lunge reuses the shared melee reach resolver.',
    ],
    'dual-handed-assault' => [
      'actions' => [
        [
          'id' => 'dual-handed-assault',
          'name' => 'Dual-Handed Assault',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'requirements' => [
            'one_handed_melee_weapon' => TRUE,
            'free_hand' => TRUE,
          ],
          'damage_die_step' => 1,
          'use_two_hand_trait' => TRUE,
          'two_hand_circumstance_damage_bonus' => 'weapon_dice_count',
          'description' => 'Make a two-handed Strike with the shared die-step or two-hand weapon contract.',
        ],
      ],
      'note' => 'Dual-Handed Assault uses the shared Strike damage-dice authority.',
    ],
    'dueling-parry' => [
      'actions' => [
        [
          'id' => 'dueling-parry',
          'name' => 'Dueling Parry',
          'action_cost' => 1,
          'activity' => 'active_defense',
          'requirements' => [
            'one_handed_melee_weapon' => TRUE,
            'free_hand' => TRUE,
          ],
          'defense_bonus' => 2,
          'defense_bonus_type' => 'circumstance',
          'duration' => 'until_start_of_next_turn',
          'description' => 'Gain a +2 circumstance defense bonus until the start of the next turn.',
        ],
      ],
      'note' => 'Dueling Parry uses the shared active-defense state and AC consumer.',
    ],
    'twin-parry' => [
      'actions' => [
        [
          'id' => 'twin-parry',
          'name' => 'Twin Parry',
          'action_cost' => 1,
          'activity' => 'active_defense',
          'requirements' => [
            'two_melee_weapons' => TRUE,
          ],
          'defense_bonus' => 1,
          'parry_weapon_defense_bonus' => 2,
          'defense_bonus_type' => 'circumstance',
          'duration' => 'until_start_of_next_turn',
          'description' => 'Gain a circumstance defense bonus while wielding two melee weapons, increasing with a parry weapon.',
        ],
      ],
      'note' => 'Twin Parry uses the shared active-defense state and AC consumer.',
    ],
    'shielded-stride' => [
      'actions' => [
        [
          'id' => 'shielded-stride',
          'name' => 'Shielded Stride',
          'action_cost' => 1,
          'activity' => 'stride',
          'requirements' => [
            'shield_raised' => TRUE,
          ],
          'stride_distance' => 'half_speed',
          'suppresses_movement_reactions' => TRUE,
          'description' => 'Stride at half Speed without triggering movement reactions while the shield is raised.',
        ],
      ],
      'note' => 'Shielded Stride uses the shared movement route with reaction suppression.',
    ],
    'quick-reversal' => [
      'actions' => [
        [
          'id' => 'quick-reversal',
          'name' => 'Quick Reversal',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'traits' => ['Flourish', 'Press'],
          'requirements' => [
            'flanked_by_multiple_enemies' => TRUE,
          ],
          'strike_count' => 2,
          'shared_map_attack_number' => TRUE,
          'targets_must_differ' => TRUE,
          'second_strike_map_increment' => 0,
          'description' => 'Make two melee Strikes against different flankers at the same starting MAP.',
        ],
      ],
      'note' => 'Quick Reversal reuses the generic compound-Strike route.',
    ],
    'spring-attack' => [
      'actions' => [
        [
          'id' => 'spring-attack',
          'name' => 'Spring Attack',
          'action_cost' => 1,
          'activity' => 'movement_strike',
          'traits' => ['Press'],
          'requirements' => [
            'starts_adjacent_to_enemy' => TRUE,
          ],
          'movement_distance' => 'speed',
          'must_end_in_melee_reach_of_different_enemy' => TRUE,
          'followup_strike' => TRUE,
          'description' => 'Stride up to Speed away from an adjacent foe, end near a different foe, and make one Strike.',
        ],
      ],
      'note' => 'Spring Attack composes shared movement and Strike routes.',
    ],
    'furious-focus' => [
      'override' => [
        'modifies' => 'power-attack',
        'map_attack_count' => 1,
        'requires_two_handed_weapon' => TRUE,
      ],
      'note' => 'Furious Focus overrides the Power Attack MAP count without duplicating the action.',
    ],
    'agile-grace' => [
      'override' => [
        'modifies' => 'strike',
        'agile_map_penalties' => [1 => 0, 2 => -3, 3 => -6],
        'requires_agile_weapon' => TRUE,
      ],
      'note' => 'Agile Grace replaces only the shared agile-weapon MAP table.',
    ],
    'blind-fight' => [
      'override' => [
        'modifies' => 'strike',
        'ignore_concealed' => TRUE,
        'hidden_flat_check_dc' => 5,
        'does_not_grant_flat_footed_to_hidden' => TRUE,
      ],
      'note' => 'Blind-Fight extends shared concealment and hidden-target Strike resolution.',
    ],
    'fearsome-brute' => [
      'override' => [
        'modifies' => 'strike',
        'frightened_damage_multiplier' => 2,
        'frightened_damage_multiplier_master_intimidation' => 3,
      ],
      'note' => 'Fearsome Brute adds condition-scaled damage through the shared Strike authority.',
    ],
    'savage-critical' => [
      'override' => [
        'modifies' => 'strike',
        'natural_19_critical_on_success' => TRUE,
        'requires_proficiency_rank' => 'legendary',
      ],
      'note' => 'Savage Critical extends the shared degree-of-success promotion contract.',
    ],
    'weapon-supremacy' => [
      'override' => [
        'modifies' => 'turn_actions',
        'source_feat' => 'weapon-supremacy',
        'extra_actions' => 1,
        'extra_action_scope' => 'strike',
        'expires' => 'end_of_turn',
      ],
      'note' => 'Weapon Supremacy grants one Strike-only restricted action from the shared turn pool.',
    ],
    'sudden-leap' => [
      'actions' => [
        [
          'id' => 'sudden-leap',
          'name' => 'Sudden Leap',
          'action_cost' => 2,
          'activity' => 'movement_strike',
          'jump_type' => 'long_jump',
          'maximum_distance' => 'twice_speed',
          'strike_mid_movement' => TRUE,
          'fall_damage_covered_by_jump_height' => TRUE,
          'description' => 'Leap using the shared jump rules, make one Strike during the leap, then land.',
        ],
      ],
      'note' => 'Sudden Leap composes shared jump movement and Strike routes once for all classes.',
    ],
    'triple-shot' => [
      'override' => [
        'modifies' => 'double-shot',
        'strike_count' => 3,
        'action_cost' => 3,
        'attack_bonus_adjustment' => -4,
        'targets_must_differ' => FALSE,
      ],
      'note' => 'Triple Shot upgrades the canonical Double Shot action without a duplicate Strike route.',
    ],
    'debilitating-shot' => [
      'actions' => [
        [
          'id' => 'debilitating-shot',
          'name' => 'Debilitating Shot',
          'action_cost' => 2,
          'activity' => 'ranged_strike',
          'traits' => ['Flourish'],
          'requirements' => [
            'ranged_weapon' => TRUE,
          ],
          'on_success_conditions' => [
            [
              'condition' => 'slowed',
              'value' => 1,
              'duration' => ['type' => 'until_end_of_target_next_turn', 'remaining' => 1],
            ],
          ],
          'description' => 'Make a ranged Strike and apply Slowed 1 after a successful hit.',
        ],
      ],
      'note' => 'Debilitating Shot uses the shared ranged Strike and condition contracts.',
    ],
    'disarming-stance' => [
      'actions' => [
        [
          'id' => 'disarming-stance',
          'name' => 'Disarming Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'one_handed_melee_weapon' => TRUE,
            'free_hand' => TRUE,
            'skill' => ['Athletics' => 'trained'],
          ],
          'effects' => [
            'disarm_check_bonus' => 1,
            'disarm_defense_reflex_dc_bonus' => 2,
            'disarm_maximum_size_delta' => 2,
            'bonus_type' => 'circumstance',
          ],
          'description' => 'Enter a stance that improves Disarm checks and Reflex DC against Disarm, including against creatures up to two sizes larger.',
        ],
      ],
      'note' => 'Disarming Stance uses the shared stance runtime and Disarm modifier contracts.',
    ],
    'mobile-shot-stance' => [
      'actions' => [
        [
          'id' => 'mobile-shot-stance',
          'name' => 'Mobile Shot Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'effects' => [
            'ranged_strikes_trigger_reactions' => FALSE,
            'ranged_attack_of_opportunity' => [
              'requires_attack_of_opportunity' => TRUE,
              'requires_loaded_weapon' => TRUE,
              'maximum_range_feet' => 5,
            ],
          ],
          'description' => 'Enter a stance that suppresses reactions to your ranged Strikes and permits a short-range loaded ranged attack of opportunity.',
        ],
      ],
      'note' => 'Mobile Shot Stance uses the shared stance and reaction-trigger contracts.',
    ],
    'disruptive-stance' => [
      'actions' => [
        [
          'id' => 'disruptive-stance',
          'name' => 'Disruptive Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'effects' => [
            'attack_of_opportunity_additional_triggers' => ['concentrate'],
            'attack_of_opportunity_disrupts_on' => ['success', 'critical_success'],
            'disrupted_traits' => ['concentrate', 'manipulate'],
          ],
          'description' => 'Enter a stance that expands Attack of Opportunity triggers and disrupts concentrate or manipulate actions on a hit.',
        ],
      ],
      'note' => 'Disruptive Stance uses the shared stance and Attack of Opportunity trigger contracts.',
    ],
    'dueling-dance' => [
      'actions' => [
        [
          'id' => 'dueling-dance',
          'name' => 'Dueling Dance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'one_handed_melee_weapon' => TRUE,
            'free_hand' => TRUE,
            'feat' => 'dueling-parry',
          ],
          'effects' => [
            'continuous_feat' => 'dueling-parry',
          ],
          'description' => 'Enter a stance that continuously applies Dueling Parry while its weapon requirements remain met.',
        ],
      ],
      'note' => 'Dueling Dance reuses the Dueling Parry effect instead of defining duplicate parry logic.',
    ],
    'lunging-stance' => [
      'actions' => [
        [
          'id' => 'lunging-stance',
          'name' => 'Lunging Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'melee_weapon' => TRUE,
            'feat' => ['attack-of-opportunity', 'lunge'],
          ],
          'effects' => [
            'attack_of_opportunity_reach_bonus_feet' => 5,
            'reach_reuses_action' => 'lunge',
          ],
          'description' => 'Enter a stance that lets Attack of Opportunity use the extended reach granted by Lunge.',
        ],
      ],
      'note' => 'Lunging Stance reuses the Lunge reach and Attack of Opportunity contracts.',
    ],
    'paragon-s-guard' => [
      'actions' => [
        [
          'id' => 'paragon-s-guard',
          'name' => 'Paragon\'s Guard',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'shield' => TRUE,
          ],
          'effects' => [
            'shield_raised' => TRUE,
            'requires_raise_shield_action' => FALSE,
          ],
          'description' => 'Enter a stance in which the wielded shield remains raised without a separate action.',
        ],
      ],
      'note' => 'Paragon\'s Guard reuses the shared raised-shield state while active.',
    ],
    'stance-savant' => [
      'actions' => [
        [
          'id' => 'stance-savant',
          'name' => 'Stance Savant',
          'action_cost' => 'free',
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'trigger' => 'roll_initiative',
          'stance_action_selection_required' => TRUE,
          'uses_selected_stance_action' => TRUE,
          'description' => 'On initiative, immediately enter a selected stance using its normal stance-action requirements.',
        ],
      ],
      'note' => 'Stance Savant uses the shared stance transition action and is keyed once for Fighter and Monk.',
    ],
    'graceful-poise' => [
      'actions' => [
        [
          'id' => 'graceful-poise',
          'name' => 'Graceful Poise',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'one_handed_melee_weapon' => TRUE,
            'free_hand' => TRUE,
            'feat' => 'double-slice',
          ],
          'effects' => [
            'modifies_action' => 'double-slice',
            'second_strike_weapon_trait' => 'agile',
            'map_attack_count' => 1,
          ],
          'description' => 'Enter a stance that reduces Double Slice map progression when its second Strike uses an agile weapon.',
        ],
      ],
      'note' => 'Graceful Poise reuses the Double Slice action with a stance-scoped MAP override.',
    ],
    'multishot-stance' => [
      'actions' => [
        [
          'id' => 'multishot-stance',
          'name' => 'Multishot Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'reload' => 0,
            'ranged_weapon' => TRUE,
            'feat' => 'triple-shot',
          ],
          'effects' => [
            'modifies_action' => 'double-shot',
            'attack_penalty_for_two_strikes' => -1,
            'attack_penalty_for_three_strikes' => -2,
            'ends_when_actor_moves' => TRUE,
          ],
          'description' => 'Enter a stance that lowers multishot penalties while the ranged weapon remains at its firing position.',
        ],
      ],
      'note' => 'Multishot Stance reuses the shared multi-Strike and movement termination contracts.',
    ],
    'twinned-defense' => [
      'actions' => [
        [
          'id' => 'twinned-defense',
          'name' => 'Twinned Defense',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'two_melee_weapons' => TRUE,
            'feat' => 'twin-parry',
          ],
          'effects' => [
            'continuous_feat' => 'twin-parry',
          ],
          'description' => 'Enter a stance that continuously applies Twin Parry while its weapon requirements remain met.',
        ],
      ],
      'note' => 'Twinned Defense reuses the Twin Parry effect instead of defining duplicate parry logic.',
    ],
    'crane-stance' => [
      'actions' => [
        [
          'id' => 'crane-stance',
          'name' => 'Crane Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'unarmored' => TRUE,
          ],
          'stance_strike' => [
            'id' => 'crane-wing',
            'damage' => '1d6',
            'damage_type' => 'bludgeoning',
            'group' => 'brawling',
            'traits' => ['agile', 'finesse', 'nonlethal', 'unarmed'],
          ],
          'effects' => [
            'ac_bonus' => 1,
            'ac_bonus_type' => 'circumstance',
            'only_stance_strikes' => TRUE,
            'jump_dc_reduction' => 5,
            'leap_bonus_horizontal_feet' => 5,
            'leap_bonus_vertical_feet' => 2,
          ],
          'description' => 'Enter a stance: +1 circumstance AC, crane wing Strikes only, easier jumps and longer Leaps.',
        ],
      ],
      'note' => 'Crane Stance: Enter a stance: +1 circumstance AC, crane wing Strikes only, easier jumps and longer Leaps.',
    ],
    'dragon-stance' => [
      'actions' => [
        [
          'id' => 'dragon-stance',
          'name' => 'Dragon Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'unarmored' => TRUE,
          ],
          'stance_strike' => [
            'id' => 'dragon-tail',
            'damage' => '1d10',
            'damage_type' => 'bludgeoning',
            'group' => 'brawling',
            'traits' => ['backswing', 'nonlethal', 'unarmed'],
          ],
          'effects' => [
            'stride_ignores_difficult_terrain_squares' => 1,
          ],
          'description' => 'Enter a stance: dragon tail Strikes (1d10) and ignore the first square of difficult terrain when Striding.',
        ],
      ],
      'note' => 'Dragon Stance: Enter a stance: dragon tail Strikes (1d10) and ignore the first square of difficult terrain when Striding.',
    ],
    'mountain-stance' => [
      'actions' => [
        [
          'id' => 'mountain-stance',
          'name' => 'Mountain Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'unarmored' => TRUE,
            'touching_ground' => TRUE,
          ],
          'stance_strike' => [
            'id' => 'falling-stone',
            'damage' => '1d8',
            'damage_type' => 'bludgeoning',
            'group' => 'brawling',
            'traits' => ['forceful', 'nonlethal', 'unarmed'],
          ],
          'effects' => [
            'ac_bonus' => 4,
            'ac_bonus_type' => 'item',
            'dexterity_cap' => 0,
            'shove_trip_defense_bonus' => 2,
            'speed_penalty_feet' => 5,
            'only_stance_strikes' => TRUE,
          ],
          'description' => 'Enter a stance: +4 item AC with a +0 Dexterity cap, +2 against Shove and Trip, -5 feet Speed, falling stone Strikes only.',
        ],
      ],
      'note' => 'Mountain Stance: Enter a stance: +4 item AC with a +0 Dexterity cap, +2 against Shove and Trip, -5 feet Speed, falling stone Strikes only.',
    ],
    'tiger-stance' => [
      'actions' => [
        [
          'id' => 'tiger-stance',
          'name' => 'Tiger Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'unarmored' => TRUE,
          ],
          'stance_strike' => [
            'id' => 'tiger-claw',
            'damage' => '1d8',
            'damage_type' => 'slashing',
            'group' => 'brawling',
            'traits' => ['agile', 'finesse', 'nonlethal', 'unarmed'],
          ],
          'effects' => [
            'critical_persistent_damage' => '1d4',
            'critical_persistent_damage_type' => 'bleed',
            'step_distance_feet' => 10,
            'step_requires_speed_feet' => 20,
          ],
          'description' => 'Enter a stance: tiger claw Strikes (1d8, 1d4 persistent bleed on a critical hit) and 10-foot Steps.',
        ],
      ],
      'note' => 'Tiger Stance: Enter a stance: tiger claw Strikes (1d8, 1d4 persistent bleed on a critical hit) and 10-foot Steps.',
    ],
    'wolf-stance' => [
      'actions' => [
        [
          'id' => 'wolf-stance',
          'name' => 'Wolf Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => [
            'unarmored' => TRUE,
          ],
          'stance_strike' => [
            'id' => 'wolf-jaw',
            'damage' => '1d8',
            'damage_type' => 'piercing',
            'group' => 'brawling',
            'traits' => ['agile', 'backstabber', 'finesse', 'nonlethal', 'unarmed'],
          ],
          'effects' => [
            'flanking_adds_trait' => 'trip',
          ],
          'description' => 'Enter a stance: wolf jaw Strikes (1d8) that gain trip while you flank the target.',
        ],
      ],
      'note' => 'Wolf Stance: Enter a stance: wolf jaw Strikes (1d8) that gain trip while you flank the target.',
    ],
    'ki-rush' => [
      'actions' => [
        [
          'id' => 'ki-rush',
          'name' => 'Ki Rush',
          'action_cost' => 1,
          'activity' => 'focus_spell',
          'focus_spell' => TRUE,
          'focus_cost' => 1,
          'spell_id' => 'ki-rush',
          'moves' => 2,
          'grants_condition' => 'concealed',
          'duration' => 'until_start_of_next_turn',
          'description' => 'Ki spell (1 Focus Point): Stride or Step twice and become concealed until the start of your next turn.',
        ],
      ],
      'override' => [
        'grants_focus_spell' => 'ki-rush',
        'focus_pool_points' => 1,
      ],
      'note' => 'Ki Rush: Ki spell (1 Focus Point): Stride or Step twice and become concealed until the start of your next turn.',
    ],
    'ki-strike' => [
      'actions' => [
        [
          'id' => 'ki-strike',
          'name' => 'Ki Strike',
          'action_cost' => 1,
          'activity' => 'focus_spell',
          'focus_spell' => TRUE,
          'focus_cost' => 1,
          'spell_id' => 'ki-strike',
          'attack_bonus' => 1,
          'attack_bonus_type' => 'status',
          'extra_damage' => '1d6',
          'extra_damage_types' => ['force', 'lawful', 'negative', 'positive'],
          'description' => 'Ki spell (1 Focus Point): make an unarmed Strike or Flurry of Blows with a +1 status bonus to attack and 1d6 extra damage.',
        ],
      ],
      'override' => [
        'grants_focus_spell' => 'ki-strike',
        'focus_pool_points' => 1,
      ],
      'note' => 'Ki Strike: Ki spell (1 Focus Point): make an unarmed Strike or Flurry of Blows with a +1 status bonus to attack and 1d6 extra damage.',
    ],
    'monastic-weaponry' => [
      'override' => [
        'trained_weapon_trait' => 'monk',
        'weapon_categories' => ['simple', 'martial'],
        'proficiency_follows' => 'unarmed',
        'monk_weapons_count_as_unarmed_for_monk_abilities' => TRUE,
        'grants_access_to_uncommon_monk_weapons' => TRUE,
      ],
      'note' => 'Monastic Weaponry: You are trained in simple and martial weapons that have the monk trait, and you gain access to uncommon monk weapons.',
    ],
    'monk-unarmed-fist' => [
      'override' => [
        'unarmed_damage_dice' => '1d6',
        'unarmed_traits' => ['agile', 'finesse', 'nonlethal', 'unarmed'],
        'no_lethal_unarmed_penalty' => TRUE,
      ],
      'note' => 'Powerful Fist upgrades the shared monk unarmed attack profile.',
    ],
    'flurry-of-blows' => [
      'actions' => [
        [
          'id' => 'flurry-of-blows',
          'name' => 'Flurry of Blows',
          'action_cost' => 1,
          'activity' => 'compound_unarmed_strike',
          'traits' => ['Flourish', 'Monk'],
          'strike_count' => 2,
          'requires_unarmed' => TRUE,
          'map_increases_between_strikes' => TRUE,
          'combine_same_target_damage' => TRUE,
          'frequency' => 'once_per_turn',
        ],
      ],
      'note' => 'Flurry of Blows composes two shared unarmed Strikes without a second action.',
    ],
    'monk-mystic-strikes' => [
      'override' => ['unarmed_attacks_magical' => TRUE],
      'note' => 'Mystic Strikes marks monk unarmed attacks as magical.',
    ],
    'monk-incredible-movement' => [
      'override' => ['unarmored_speed_bonus' => 10],
      'note' => 'Incredible Movement projects the shared unarmored Speed bonus.',
    ],
    'expert-strikes' => [
      'override' => [
        'proficiency_ranks' => ['simple_weapons' => 'expert', 'unarmed' => 'expert'],
      ],
      'note' => 'Expert Strikes projects canonical weapon proficiency.',
    ],
    'monk-path-to-perfection' => [
      'override' => [
        'select_save_path' => TRUE,
        'target_rank' => 'master',
        'success_to_critical_success' => TRUE,
      ],
      'note' => 'Path to Perfection stores a canonical Master save path.',
    ],
    'weapon-specialization-monk' => [
      'override' => ['weapon_damage_bonus_formula' => 'expert_2_master_3_legendary_4'],
      'note' => 'Monk Weapon Specialization uses the shared proficiency-rank damage formula.',
    ],
    'monk-metal-strikes' => [
      'override' => ['unarmed_materials' => ['cold_iron', 'silver']],
      'note' => 'Metal Strikes adds cold iron and silver material qualities to unarmed attacks.',
    ],
    'monk-expertise' => [
      'override' => [
        'proficiency_ranks' => ['class_dc' => 'expert', 'ki_spell_attack' => 'expert', 'ki_spell_dc' => 'expert'],
      ],
      'note' => 'Monk Expertise upgrades class DC and Ki spell proficiency.',
    ],
    'monk-second-path' => [
      'override' => [
        'select_second_save_path' => TRUE,
        'target_rank' => 'master',
        'success_to_critical_success' => TRUE,
      ],
      'note' => 'Second Path to Perfection stores the second canonical save path.',
    ],
    'monk-graceful-mastery' => [
      'override' => ['proficiency_ranks' => ['unarmored' => 'master']],
      'note' => 'Graceful Mastery raises unarmored defense.',
    ],
    'monk-master-strikes' => [
      'override' => [
        'proficiency_ranks' => ['simple_weapons' => 'master', 'unarmed' => 'master'],
      ],
      'note' => 'Master Strikes upgrades simple and unarmed weapon proficiency.',
    ],
    'greater-weapon-specialization-monk' => [
      'override' => ['weapon_damage_bonus_formula' => 'expert_4_master_6_legendary_8'],
      'note' => 'Greater Monk Weapon Specialization uses full proficiency rank.',
    ],
    'monk-third-path' => [
      'override' => [
        'select_legendary_save_path' => TRUE,
        'target_rank' => 'legendary',
        'critical_failure_to_failure' => TRUE,
        'damage_failure_half' => TRUE,
      ],
      'note' => 'Third Path to Perfection upgrades one selected save to Legendary.',
    ],
    'monk-adamantine-strikes' => [
      'override' => ['unarmed_materials' => ['adamantine']],
      'note' => 'Adamantine Strikes adds the adamantine material quality.',
    ],
    'monk-graceful-legend' => [
      'override' => ['proficiency_ranks' => ['unarmored' => 'legendary']],
      'note' => 'Graceful Legend raises unarmored defense to Legendary.',
    ],
    'monk-mastery' => [
      'override' => [
        'proficiency_ranks' => ['class_dc' => 'master', 'ki_spell_attack' => 'master', 'ki_spell_dc' => 'master'],
      ],
      'note' => 'Monk Mastery raises class DC and Ki spell proficiency.',
    ],
    'monk-perfected-form' => [
      'override' => [
        'first_unarmed_strike_minimum_roll' => 10,
        'frequency' => 'once_per_turn',
      ],
      'note' => 'Perfected Form uses a shared minimum-roll fortune modifier.',
    ],
    'brawling-focus' => [
      'override' => [
        'critical_specialization' => 'brawling',
        'applies_to_monastic_weaponry' => TRUE,
      ],
      'note' => 'Brawling Focus uses the shared critical-specialization consumer.',
    ],
    'crushing-grab' => [
      'override' => [
        'modifies' => 'grapple',
        'on_success_damage_formula' => 'strength_modifier',
        'damage_type' => 'bludgeoning',
        'nonlethal_allowed' => TRUE,
      ],
      'note' => 'Crushing Grab augments the shared Grapple success path.',
    ],
    'dancing-leaf' => [
      'override' => [
        'jump_distance_bonus_feet' => 5,
        'suppress_wall_fall_distance_while_jumping' => TRUE,
      ],
      'note' => 'Dancing Leaf adds shared jump distance and fall-damage state.',
    ],
    'elemental-fist' => [
      'override' => [
        'modifies' => 'ki-strike',
        'extra_damage_types' => ['electricity', 'bludgeoning', 'fire', 'cold'],
        'damage_traits' => ['electricity', 'earth', 'fire', 'cold'],
      ],
      'note' => 'Elemental Fist extends the existing Ki Strike damage selection.',
    ],
    'stunning-fist' => [
      'override' => [
        'modifies' => 'flurry-of-blows',
        'same_target_two_hits_required' => TRUE,
        'save' => 'fortitude',
        'on_failure_conditions' => [['condition' => 'stunned', 'value' => 1]],
        'on_critical_failure_conditions' => [['condition' => 'stunned', 'value' => 3]],
        'incapacitation' => TRUE,
      ],
      'note' => 'Stunning Fist adds shared save/condition effects after a two-hit Flurry.',
    ],
    'deflect-arrow' => [
      'actions' => [
        [
          'id' => 'deflect-arrow',
          'name' => 'Deflect Arrow',
          'action_cost' => 'reaction',
          'activity' => 'incoming_attack_ac_bonus',
          'trigger' => 'targeted_by_physical_ranged_attack',
          'requirements' => ['aware' => TRUE, 'not_flat_footed' => TRUE, 'free_hand' => TRUE],
          'ac_bonus' => 4,
          'deflect_on_miss' => TRUE,
        ],
      ],
      'note' => 'Deflect Arrow uses the shared reaction defense bonus path.',
    ],
    'flurry-of-maneuvers' => [
      'override' => [
        'modifies' => 'flurry-of-blows',
        'strike_replacements' => ['grapple', 'shove', 'trip'],
      ],
      'note' => 'Flurry of Maneuvers allows each shared Flurry strike to resolve as Athletics.',
    ],
    'flying-kick' => [
      'actions' => [
        [
          'id' => 'flying-kick',
          'name' => 'Flying Kick',
          'action_cost' => 2,
          'activity' => 'movement_strike',
          'traits' => ['Monk'],
          'movement_types' => ['jump', 'high_jump', 'long_jump'],
          'requires_unarmed' => TRUE,
          'fall_after_strike' => TRUE,
        ],
      ],
      'note' => 'Flying Kick composes shared jump movement and unarmed Strike.',
    ],
    'guarded-movement' => [
      'override' => [
        'ac_bonus_against_move_reactions' => 4,
        'bonus_type' => 'circumstance',
      ],
      'note' => 'Guarded Movement configures shared movement-reaction defense.',
    ],
    'stand-still' => [
      'actions' => [
        [
          'id' => 'stand-still',
          'name' => 'Stand Still',
          'action_cost' => 'reaction',
          'activity' => 'melee_strike',
          'trigger' => 'enemy_within_reach_uses_move_or_leaves',
          'disrupts_move_on_critical_success' => TRUE,
          'multiple_attack_penalty_applies' => TRUE,
        ],
      ],
      'note' => 'Stand Still uses the shared reaction Strike and movement-disruption path.',
    ],
    'wholeness-of-body' => [
      'override' => [
        'grants_ki_spell' => 'wholeness-of-body',
        'focus_pool_bonus' => 1,
      ],
      'note' => 'Wholeness of Body grants a Ki spell and Focus Point.',
    ],
    'abundant-step' => [
      'override' => ['grants_ki_spell' => 'abundant-step', 'focus_pool_bonus' => 1],
      'note' => 'Abundant Step grants a Ki teleport spell and Focus Point.',
    ],
    'crane-flutter' => [
      'actions' => [
        [
          'id' => 'crane-flutter',
          'name' => 'Crane Flutter',
          'action_cost' => 'reaction',
          'activity' => 'reaction_attack_bonus_and_strike',
          'trigger' => 'targeted_by_visible_melee_attack',
          'requirements' => ['active_stance' => 'crane-stance'],
          'ac_bonus' => 3,
          'on_attack_miss_strike' => 'crane-wing',
          'followup_attack_penalty' => -2,
        ],
      ],
      'note' => 'Crane Flutter extends Crane Stance through the shared reaction-defense and Strike consumers.',
    ],
    'dragon-roar' => [
      'actions' => [
        [
          'id' => 'dragon-roar',
          'name' => 'Dragon Roar',
          'action_cost' => 1,
          'activity' => 'area_attack',
          'traits' => ['Auditory', 'Emotion', 'Fear', 'Mental'],
          'requirements' => ['active_stance' => 'dragon-stance'],
          'area_options' => [['shape' => 'emanation', 'size_ft' => 15]],
          'target_filter' => 'enemies',
          'save' => 'will',
          'conditions_caused' => ['frightened'],
          'outcomes' => ['Failure' => 'frightened 1', 'Critical Failure' => 'frightened 2'],
          'frequency' => 'recharge_1d4_rounds',
        ],
      ],
      'note' => 'Dragon Roar uses shared emanation, save, fear, and recharge state.',
    ],
    'ki-blast' => [
      'override' => ['grants_ki_spell' => 'ki-blast', 'focus_pool_bonus' => 1],
      'note' => 'Ki Blast grants a force-cone Ki spell and Focus Point.',
    ],
    'mountain-stronghold' => [
      'actions' => [
        [
          'id' => 'mountain-stronghold',
          'name' => 'Mountain Stronghold',
          'action_cost' => 1,
          'activity' => 'active_defense',
          'requirements' => ['active_stance' => 'mountain-stance'],
          'defense_bonus' => 2,
          'defense_bonus_type' => 'circumstance',
          'duration' => 'until_start_of_next_turn',
          'dexterity_cap' => 1,
        ],
      ],
      'note' => 'Mountain Stronghold composes active defense with Mountain Stance state.',
    ],
    'tiger-slash' => [
      'actions' => [
        [
          'id' => 'tiger-slash',
          'name' => 'Tiger Slash',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'requirements' => ['active_stance' => 'tiger-stance'],
          'extra_weapon_damage_dice' => 2,
          'extra_weapon_damage_dice_at_level_14' => 3,
          'followup_action' => 'shove',
          'followup_success_distance_feet' => 5,
          'followup_critical_distance_feet' => 5,
          'critical_persistent_bleed_formula' => 'strength_modifier',
        ],
      ],
      'note' => 'Tiger Slash uses shared stance Strike, extra-die, Shove, and persistent-damage paths.',
    ],
    'water-step' => [
      'override' => [
        'movement_surfaces' => ['liquid', 'unsupported'],
        'must_continue_moving' => TRUE,
      ],
      'note' => 'Water Step adds temporary supported surfaces to shared movement validation.',
    ],
    'whirling-throw' => [
      'actions' => [
        [
          'id' => 'whirling-throw',
          'name' => 'Whirling Throw',
          'action_cost' => 1,
          'activity' => 'athletics_throw',
          'requirements' => ['target_condition' => 'grabbed_or_restrained'],
          'distance_formula' => '10_plus_5_per_strength_modifier',
          'damage_formula' => 'strength_modifier_plus_1d6_per_10_feet',
          'save_opposed' => 'fortitude',
          'on_critical_success_target_state' => ['prone' => TRUE],
        ],
      ],
      'note' => 'Whirling Throw composes Grapple state, forced movement, and shared damage.',
    ],
    'wolf-drag' => [
      'actions' => [
        [
          'id' => 'wolf-drag',
          'name' => 'Wolf Drag',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'requirements' => ['active_stance' => 'wolf-stance'],
          'stance_strike_traits_add' => ['fatal_d12'],
          'on_success_target_state' => ['prone' => TRUE],
        ],
      ],
      'note' => 'Wolf Drag uses the shared stance Strike and prone target-state consumer.',
    ],
    'arrow-snatching' => [
      'override' => [
        'modifies' => 'deflect-arrow',
        'on_deflection_ranged_strike' => TRUE,
        'uses_projectile_range_and_effects' => TRUE,
      ],
      'note' => 'Arrow Snatching converts Deflect Arrow into a shared reaction ranged Strike.',
    ],
    'ironblood-stance' => [
      'actions' => [
        [
          'id' => 'ironblood-stance',
          'name' => 'Ironblood Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => ['unarmored' => TRUE],
          'stance_strike' => [
            'id' => 'iron-sweep',
            'damage' => '1d8',
            'damage_type' => 'bludgeoning',
            'group' => 'brawling',
            'traits' => ['nonlethal', 'parry', 'sweep', 'unarmed'],
          ],
          'effects' => [
            'all_damage_resistance' => 2,
            'resistance_level_scaling' => [12 => 3, 16 => 4, 20 => 5],
          ],
        ],
      ],
      'note' => 'Ironblood Stance uses the shared stance attack and resistance projection.',
    ],
    'mixed-maneuver' => [
      'actions' => [
        [
          'id' => 'mixed-maneuver',
          'name' => 'Mixed Maneuver',
          'action_cost' => 2,
          'activity' => 'compound_athletics',
          'maneuvers' => ['grapple', 'shove', 'trip'],
          'maneuver_count' => 2,
          'map_after_compound' => TRUE,
          'targets_must_differ_allowed' => TRUE,
        ],
      ],
      'note' => 'Mixed Maneuver composes two shared Athletics action consumers.',
    ],
    'tangled-forest-stance' => [
      'actions' => [
        [
          'id' => 'tangled-forest-stance',
          'name' => 'Tangled Forest Stance',
          'action_cost' => 1,
          'activity' => 'enter_stance',
          'stance' => TRUE,
          'requirements' => ['unarmored' => TRUE],
          'stance_strike' => [
            'id' => 'lashing-branch',
            'damage' => '1d8',
            'damage_type' => 'slashing',
            'group' => 'brawling',
            'traits' => ['agile', 'finesse', 'nonlethal', 'unarmed'],
          ],
          'effects' => [
            'movement_exit_check' => 'reflex_or_acrobatics_or_athletics_vs_class_dc',
            'failure_condition' => 'immobilized_for_current_action',
          ],
        ],
      ],
      'note' => 'Tangled Forest Stance projects reach control through the shared movement trigger consumer.',
    ],
    'wall-run' => [
      'actions' => [
        [
          'id' => 'wall-run',
          'name' => 'Wall Run',
          'action_cost' => 1,
          'activity' => 'stride',
          'speed_multiplier' => 1,
          'allows_vertical_surfaces' => TRUE,
          'must_land_before_next_action' => TRUE,
        ],
      ],
      'note' => 'Wall Run uses shared Stride with canonical vertical-surface support.',
    ],
    'wild-winds-initiate' => [
      'override' => [
        'grants_ki_spell' => 'wild-winds-stance',
        'focus_pool_bonus' => 1,
      ],
      'note' => 'Wild Winds Initiate grants a Ki stance spell and Focus Point.',
    ],
    'knockback-strike' => [
      'actions' => [
        [
          'id' => 'knockback-strike',
          'name' => 'Knockback Strike',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'traits' => ['Concentrate'],
          'requires_unarmed' => TRUE,
          'followup_action' => 'shove',
          'followup_success_distance_feet' => 5,
          'followup_critical_distance_feet' => 10,
          'followup_uses_strike_map' => TRUE,
          'followup_does_not_increase_map' => TRUE,
        ],
      ],
      'note' => 'Knockback Strike composes an unarmed Strike and shared Shove.',
    ],
    'sleeper-hold' => [
      'actions' => [
        [
          'id' => 'sleeper-hold',
          'name' => 'Sleeper Hold',
          'action_cost' => 1,
          'activity' => 'grapple',
          'traits' => ['Incapacitation'],
          'requirements' => ['target_condition' => 'grabbed_or_restrained'],
          'alternate_outcomes' => [
            'critical_success' => ['condition' => 'unconscious', 'duration' => '1_minute'],
            'success' => ['condition' => 'clumsy', 'value' => 1, 'duration' => 'until_end_of_next_turn'],
          ],
        ],
      ],
      'note' => 'Sleeper Hold uses the shared Grapple degree and incapacitation consumers.',
    ],
    'wind-jump' => [
      'override' => ['grants_ki_spell' => 'wind-jump', 'focus_pool_bonus' => 1],
      'note' => 'Wind Jump grants a Ki mobility spell and Focus Point.',
    ],
    'winding-flow' => [
      'actions' => [
        [
          'id' => 'winding-flow',
          'name' => 'Winding Flow',
          'action_cost' => 1,
          'activity' => 'compound_movement',
          'allowed_movement' => ['stand', 'step', 'stride'],
          'movement_count' => 2,
          'no_repeats' => TRUE,
          'frequency' => 'once_per_round',
        ],
      ],
      'note' => 'Winding Flow composes two shared movement actions without repeats.',
    ],
    'diamond-soul' => [
      'override' => [
        'saving_throw_bonus' => ['context' => 'magic', 'amount' => 1, 'type' => 'status'],
      ],
      'note' => 'Diamond Soul configures shared magical saving-throw modifiers.',
    ],
    'disrupt-ki' => [
      'actions' => [
        [
          'id' => 'disrupt-ki',
          'name' => 'Disrupt Ki',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'traits' => ['Negative'],
          'requires_unarmed' => TRUE,
          'target_type' => 'living',
          'on_success_conditions' => [
            ['condition' => 'persistent_damage_negative', 'value_formula' => '2d6'],
            ['condition' => 'enfeebled', 'value' => 1, 'duration' => 'until_persistent_ends'],
          ],
          'level_18_persistent_formula' => '3d6',
        ],
      ],
      'note' => 'Disrupt Ki uses shared Strike and persistent/condition lifecycles.',
    ],
    'improved-knockback' => [
      'override' => [
        'modifies' => 'shove',
        'push_success_bonus_feet' => 5,
        'push_critical_bonus_feet' => 5,
        'collision_damage_formula' => '6_plus_strength_modifier',
        'legendary_collision_damage_formula' => '8_plus_strength_modifier',
      ],
      'note' => 'Improved Knockback extends shared Shove distance and collision damage.',
    ],
    'meditative-focus' => [
      'override' => [
        'refocus_minimum_spent' => 2,
        'refocus_recovery' => 2,
      ],
      'note' => 'Meditative Focus upgrades canonical Ki Refocus.',
    ],
    'ironblood-surge' => [
      'actions' => [
        [
          'id' => 'ironblood-surge',
          'name' => 'Ironblood Surge',
          'action_cost' => 1,
          'activity' => 'active_defense',
          'requirements' => ['active_stance' => 'ironblood-stance'],
          'defense_bonus' => 1,
          'defense_bonus_type' => 'circumstance',
          'resistance_formula' => 'strength_modifier',
          'duration' => 'until_start_of_next_turn',
        ],
      ],
      'note' => 'Ironblood Surge composes active defense with Ironblood resistance.',
    ],
    'mountain-quake' => [
      'actions' => [
        [
          'id' => 'mountain-quake',
          'name' => 'Mountain Quake',
          'action_cost' => 1,
          'activity' => 'area_attack',
          'requirements' => ['active_stance' => 'mountain-stance'],
          'area_options' => [['shape' => 'emanation', 'size_ft' => 20]],
          'target_filter' => 'grounded_creatures',
          'damage_formula' => 'strength_modifier',
          'save' => 'basic_fortitude',
          'save_dc' => 'class_dc',
          'conditions_caused' => ['prone'],
          'outcomes' => ['Failure' => 'prone', 'Critical Failure' => 'prone'],
          'frequency' => 'recharge_1d4_rounds',
        ],
      ],
      'note' => 'Mountain Quake uses the shared area, save, condition, and recharge consumers.',
    ],
    'tangled-forest-rake' => [
      'actions' => [
        [
          'id' => 'tangled-forest-rake',
          'name' => 'Tangled Forest Rake',
          'action_cost' => 1,
          'activity' => 'melee_strike',
          'requirements' => ['active_stance' => 'tangled-forest-stance'],
          'followup_action' => 'shove',
          'followup_success_distance_feet' => 5,
          'followup_critical_distance_feet' => 5,
          'destination_within_reach' => TRUE,
        ],
      ],
      'note' => 'Tangled Forest Rake adds shared forced movement to a stance Strike.',
    ],
    'timeless-body' => [
      'override' => [
        'cease_aging' => TRUE,
        'saving_throw_bonus' => ['contexts' => ['poison', 'disease'], 'amount' => 2, 'type' => 'status'],
        'poison_resistance_formula' => 'half_level',
      ],
      'note' => 'Timeless Body projects aging, save, and resistance state.',
    ],
    'tongue-of-sun-and-moon' => [
      'override' => ['understands_all_spoken_languages' => TRUE],
      'note' => 'Tongue of Sun and Moon updates shared language capability projection.',
    ],
    'wild-winds-gust' => [
      'actions' => [
        [
          'id' => 'wild-winds-gust',
          'name' => 'Wild Winds Gust',
          'action_cost' => 2,
          'activity' => 'melee_strike_area',
          'traits' => ['Air', 'Concentrate', 'Evocation', 'Manipulate'],
          'requirements' => ['active_stance' => 'wild-winds-stance'],
          'area_options' => [
            ['shape' => 'cone', 'size_ft' => 30],
            ['shape' => 'line', 'size_ft' => 60],
          ],
          'strike_count_mode' => 'target_count',
          'same_attack_penalty_pool' => TRUE,
        ],
      ],
      'note' => 'Wild Winds Gust applies shared stance Strike resolution to one canonical area target set.',
    ],
    'enlightened-presence' => [
      'override' => [
        'aura_radius_feet' => 15,
        'saving_throw_bonus' => ['save' => 'will', 'context' => 'mental', 'amount' => 2, 'type' => 'status'],
        'includes_self' => TRUE,
      ],
      'note' => 'Enlightened Presence projects a shared 15-foot aura save bonus.',
    ],
    'master-of-many-styles' => [
      'actions' => [
        [
          'id' => 'master-of-many-styles',
          'name' => 'Master of Many Styles',
          'action_cost' => 'free',
          'activity' => 'turn_start_stance',
          'trigger' => 'your_turn_begins',
          'enters_stance' => TRUE,
        ],
      ],
      'note' => 'Master of Many Styles uses the shared turn-start stance transition.',
    ],
    'quivering-palm' => [
      'override' => ['grants_ki_spell' => 'quivering-palm', 'focus_pool_bonus' => 1],
      'note' => 'Quivering Palm grants the Ki spell and Focus Point.',
    ],
    'shattering-strike' => [
      'actions' => [
        [
          'id' => 'shattering-strike',
          'name' => 'Shattering Strike',
          'action_cost' => 2,
          'activity' => 'melee_strike',
          'requires_unarmed' => TRUE,
          'bypass_all_resistance' => TRUE,
          'hardness_multiplier' => 0.5,
        ],
      ],
      'note' => 'Shattering Strike uses shared Strike resistance and Hardness consumers.',
    ],
    'diamond-fists' => [
      'override' => [
        'unarmed_traits_add' => ['forceful'],
        'forceful_unarmed_damage_die_step' => TRUE,
      ],
      'note' => 'Diamond Fists upgrades shared unarmed trait and die-step projection.',
    ],
    'empty-body' => [
      'override' => ['grants_ki_spell' => 'empty-body', 'focus_pool_bonus' => 1],
      'note' => 'Empty Body grants the Ki spell and Focus Point.',
    ],
    'meditative-wellspring' => [
      'override' => ['refocus_minimum_spent' => 3, 'refocus_recovery' => 3],
      'note' => 'Meditative Wellspring upgrades canonical Ki Refocus.',
    ],
    'swift-river' => [
      'actions' => [
        [
          'id' => 'swift-river',
          'name' => 'Swift River',
          'action_cost' => 'free',
          'activity' => 'condition_recovery',
          'trigger' => 'your_turn_ends_with_movement_impairment',
          'recover_condition_options' => ['speed_penalty', 'immobilized', 'slowed'],
          'remove_count' => 1,
        ],
      ],
      'note' => 'Swift River removes one movement impairment through the shared condition lifecycle.',
    ],
    'enduring-quickness' => [
      'override' => [
        'permanent_quickened' => TRUE,
        'quickened_action_scope' => ['stride', 'leap', 'jump'],
      ],
      'note' => 'Enduring Quickness adds a restricted permanent quickened action pool.',
    ],
    'fuse-stance' => [
      'override' => [
        'modifies' => 'stance',
        'max_active_stances' => 2,
        'requirements' => ['owned_stances_minimum' => 2],
      ],
      'note' => 'Fuse Stance permits two canonical stance effects through the shared stance store.',
    ],
    'impossible-technique' => [
      'actions' => [
        [
          'id' => 'impossible-technique',
          'name' => 'Impossible Technique',
          'action_cost' => 'reaction',
          'activity' => 'fortune_reroll',
          'traits' => ['Fortune'],
          'trigger' => 'enemy_attack_hits_you_or_you_fail_save',
          'requirements' => ['armored' => FALSE, 'fatigued' => FALSE],
          'attack_reroll' => 'lower',
          'save_reroll' => 'higher',
        ],
      ],
      'note' => 'Impossible Technique uses the shared fortune reroll consumer for attacks and saves.',
    ],
    'hunt-prey' => [
      'actions' => [[
        'id' => 'hunt-prey',
        'name' => 'Hunt Prey',
        'action_cost' => 1,
        'activity' => 'hunt_prey',
        'traits' => ['Concentrate', 'Ranger'],
        'maximum_prey' => 1,
        'seek_recall_knowledge_bonus' => 2,
        'track_bonus' => 2,
        'ignore_hunted_prey_concealment' => TRUE,
        'duration' => 'until_daily_preparation',
      ]],
      'note' => 'Hunt Prey owns one canonical prey-state target set.',
    ],
    'hunters-edge' => [
      'flags' => ['select_hunters_edge' => TRUE],
      'note' => 'Hunter\'s Edge stores one permanent Flurry, Precision, or Outwit branch.',
    ],
    'iron-will-ranger' => [
      'override' => ['proficiency_ranks' => ['will' => 'expert']],
      'note' => 'Ranger Iron Will raises Will proficiency.',
    ],
    'ranger-weapon-expertise' => [
      'override' => [
        'proficiency_ranks' => ['simple_weapons' => 'expert', 'martial_weapons' => 'expert', 'unarmed' => 'expert'],
      ],
      'note' => 'Ranger Weapon Expertise uses shared proficiency projection.',
    ],
    'evasion-ranger' => [
      'override' => [
        'proficiency_ranks' => ['reflex' => 'master'],
        'saving_throw_upgrade' => ['save' => 'reflex', 'from' => 'success', 'to' => 'critical_success'],
      ],
      'note' => 'Ranger Evasion uses shared save outcome upgrades.',
    ],
    'ranger-expertise' => [
      'override' => [
        'proficiency_ranks' => ['perception' => 'master', 'class_dc' => 'expert'],
      ],
      'note' => 'Ranger Expertise/Vigilant Senses projects progression ranks.',
    ],
    'weapon-specialization-ranger' => [
      'override' => ['weapon_damage_bonus_formula' => 'expert_2_master_3_legendary_4'],
      'note' => 'Ranger Weapon Specialization uses the shared rank formula.',
    ],
    'nature-s-edge' => [
      'override' => [
        'flat_footed_in_natural_difficult_terrain' => TRUE,
        'flat_footed_in_created_difficult_terrain' => TRUE,
      ],
      'note' => "Nature's Edge uses shared terrain/tactical attack modifiers.",
    ],
    'juggernaut-ranger' => [
      'override' => [
        'proficiency_ranks' => ['fortitude' => 'master'],
        'saving_throw_upgrade' => ['save' => 'fortitude', 'from' => 'success', 'to' => 'critical_success'],
      ],
      'note' => 'Ranger Juggernaut uses shared save upgrades.',
    ],
    'medium-armor-expertise-ranger' => [
      'override' => [
        'proficiency_ranks' => ['light_armor' => 'expert', 'medium_armor' => 'expert', 'unarmored' => 'expert'],
      ],
      'note' => 'Ranger Medium Armor Expertise uses shared armor proficiency.',
    ],
    'wild-stride' => [
      'override' => ['ignore_nonmagical_difficult_terrain' => TRUE],
      'note' => 'Wild Stride configures shared movement terrain policy.',
    ],
    'ranger-weapon-mastery' => [
      'override' => [
        'proficiency_ranks' => ['simple_weapons' => 'master', 'martial_weapons' => 'master', 'unarmed' => 'master'],
      ],
      'note' => 'Ranger Weapon Mastery uses shared weapon proficiency.',
    ],
    'greater-weapon-specialization-ranger' => [
      'override' => ['weapon_damage_bonus_formula' => 'expert_4_master_6_legendary_8'],
      'note' => 'Ranger Greater Weapon Specialization uses full rank damage.',
    ],
    'improved-evasion-ranger' => [
      'override' => [
        'proficiency_ranks' => ['reflex' => 'legendary'],
        'critical_failure_to_failure' => TRUE,
        'damage_failure_half' => TRUE,
      ],
      'note' => 'Improved Evasion configures shared Reflex outcomes.',
    ],
    'incredible-senses-ranger' => [
      'override' => ['proficiency_ranks' => ['perception' => 'legendary']],
      'note' => 'Incredible Senses upgrades Perception.',
    ],
    'masterful-hunter' => [
      'override' => [
        'proficiency_ranks' => ['class_dc' => 'master'],
        'ignore_second_third_range_penalties' => TRUE,
        'master_seek_tracking_bonus' => 4,
      ],
      'note' => 'Masterful Hunter upgrades shared range and Hunt Prey state.',
    ],
    'second-skin' => [
      'override' => [
        'proficiency_ranks' => ['light_armor' => 'master', 'medium_armor' => 'master', 'unarmored' => 'master'],
        'rest_in_light_medium_armor' => TRUE,
      ],
      'note' => 'Second Skin upgrades Ranger armor proficiency.',
    ],
    'swift-prey-free' => [
      'override' => [
        'hunt_prey_first_action_free' => TRUE,
      ],
      'note' => 'Swift Prey removes the first-action cost from Hunt Prey.',
    ],
    'animal-companion' => [
      'actions' => [[
        'id' => 'animal-companion',
        'name' => 'Animal Companion',
        'action_cost' => 'feature',
        'activity' => 'animal_companion',
        'companion_stage' => 'young',
        'inherits_hunt_prey' => TRUE,
        'inherits_hunters_edge' => TRUE,
      ]],
      'note' => 'Animal Companion uses the shared companion authority and inherits Hunt Prey/edge state.',
    ],
    'crossbow-ace' => [
      'override' => [
        'modifies' => 'crossbow_strike',
        'next_hunt_prey_or_reload_strike_bonus' => 2,
        'simple_crossbow_die_step' => TRUE,
      ],
      'note' => 'Crossbow Ace augments shared reload and ranged Strike consumers.',
    ],
    'hunted-shot' => [
      'actions' => [[
        'id' => 'hunted-shot',
        'name' => 'Hunted Shot',
        'action_cost' => 1,
        'activity' => 'compound_ranged_strike',
        'traits' => ['Flourish', 'Ranger'],
        'strike_count' => 2,
        'requires_hunted_prey' => TRUE,
        'requires_reload_zero' => TRUE,
        'map_increases_between_strikes' => TRUE,
        'combine_same_target_damage' => TRUE,
      ]],
      'note' => 'Hunted Shot composes two shared ranged Strikes.',
    ],
    'monster-hunter' => [
      'override' => [
        'hunt_prey_recall_knowledge' => TRUE,
        'on_critical_success_next_ally_attack_bonus' => 1,
        'usage_limit' => 'once_per_day_per_creature',
      ],
      'note' => 'Monster Hunter augments Hunt Prey with shared Recall Knowledge effects.',
    ],
    'twin-takedown' => [
      'actions' => [[
        'id' => 'twin-takedown',
        'name' => 'Twin Takedown',
        'action_cost' => 1,
        'activity' => 'compound_melee_strike',
        'traits' => ['Flourish', 'Ranger'],
        'strike_count' => 2,
        'requires_hunted_prey' => TRUE,
        'requires_two_melee_weapons' => TRUE,
        'combine_same_target_damage' => TRUE,
      ]],
      'note' => 'Twin Takedown composes two shared melee weapon Strikes.',
    ],
    'favored-terrain' => [
      'override' => [
        'favored_terrain_selection' => TRUE,
        'ignore_natural_difficult_terrain' => TRUE,
      ],
      'note' => 'Favored Terrain configures shared terrain movement.',
    ],
    'hunter-s-aim' => [
      'actions' => [[
        'id' => 'hunter-s-aim',
        'name' => "Hunter's Aim",
        'action_cost' => 2,
        'activity' => 'ranged_strike',
        'traits' => ['Concentrate', 'Ranger'],
        'requires_hunted_prey' => TRUE,
        'attack_bonus_adjustment' => 2,
        'ignore_concealed' => TRUE,
      ]],
      'note' => "Hunter's Aim uses the shared ranged Strike consumer.",
    ],
    'monster-warden' => [
      'override' => [
        'modifies' => 'monster-hunter',
        'next_save_bonus' => 1,
        'next_ac_bonus' => 1,
      ],
      'note' => 'Monster Warden extends Monster Hunter defenses.',
    ],
    'quick-draw' => [
      'actions' => [[
        'id' => 'quick-draw',
        'name' => 'Quick Draw',
        'action_cost' => 1,
        'activity' => 'draw_and_strike',
      ]],
      'note' => 'Quick Draw composes shared Interact and Strike.',
    ],
    'wild-empathy' => [
      'override' => [
        'diplomacy_can_target_animals' => TRUE,
        'animal_requests' => TRUE,
      ],
      'note' => 'Wild Empathy extends shared Diplomacy targeting.',
    ],
    'companion-s-cry' => [
      'actions' => [[
        'id' => 'companion-s-cry',
        'name' => "Companion's Cry",
        'action_cost' => 2,
        'activity' => 'command_companion',
        'companion_bonus_actions' => 1,
        'requires_hunted_prey' => FALSE,
      ]],
      'note' => "Companion's Cry extends the shared animal companion action pool.",
    ],
    'disrupt-prey' => [
      'actions' => [[
        'id' => 'disrupt-prey',
        'name' => 'Disrupt Prey',
        'action_cost' => 'reaction',
        'activity' => 'melee_strike',
        'trigger' => 'hunted_prey_in_reach_manipulates_moves_or_leaves',
        'disrupts_trigger_on_critical_success' => TRUE,
      ]],
      'note' => 'Disrupt Prey uses shared reaction Strike and action disruption.',
    ],
    'far-shot' => [
      'override' => ['range_increment_multiplier' => 2],
      'note' => 'Far Shot doubles shared weapon range increments.',
    ],
    'favored-enemy' => [
      'override' => [
        'initiative_free_hunt_prey_traits' => [],
        'selection_required' => TRUE,
      ],
      'note' => 'Favored Enemy configures initiative-time Hunt Prey.',
    ],
    'running-reload' => [
      'actions' => [[
        'id' => 'running-reload',
        'name' => 'Running Reload',
        'action_cost' => 1,
        'activity' => 'move_and_reload',
        'movement' => ['stride', 'step', 'sneak'],
      ]],
      'note' => 'Running Reload composes shared movement and reload.',
    ],
    'scout-s-warning' => [
      'actions' => [[
        'id' => 'scout-s-warning',
        'name' => "Scout's Warning",
        'action_cost' => 'free',
        'activity' => 'initiative_bonus',
        'trigger' => 'initiative_roll',
        'ally_bonus' => 1,
        'bonus_type' => 'circumstance',
      ]],
      'note' => "Scout's Warning projects a shared initiative bonus.",
    ],
    'snare-specialist' => [
      'override' => [
        'snare_formula_counts' => ['expert' => 3, 'master' => 6, 'legendary' => 9],
        'daily_snare_counts' => ['expert' => 4, 'master' => 6, 'legendary' => 8],
        'craft_interact_actions' => 3,
      ],
      'note' => 'Snare Specialist uses shared crafting formula and daily prep resources.',
    ],
    'mature-animal-companion' => [
      'override' => [
        'animal_companion_stage' => 'mature',
        'autonomous_actions' => ['stride_toward_prey', 'strike_prey'],
        'autonomous_actions_per_turn' => 1,
      ],
      'note' => 'Mature Animal Companion upgrades the shared companion stage.',
    ],
    'quick-snares' => [
      'override' => [
        'craft_snare_interact_actions' => 3,
        'does_not_require_preparation' => TRUE,
      ],
      'note' => 'Quick Snares reuses shared snare crafting.',
    ],
    'skirmish-strike' => [
      'actions' => [[
        'id' => 'skirmish-strike',
        'name' => 'Skirmish Strike',
        'action_cost' => 1,
        'activity' => 'movement_strike',
        'traits' => ['Flourish'],
        'movement_modes' => ['step_before', 'step_after'],
        'optional_post_movement' => TRUE,
      ]],
      'note' => 'Skirmish Strike composes one shared Step and Strike.',
    ],
    'snap-shot' => [
      'override' => [
        'melee_reaction_can_use_ranged' => TRUE,
        'target_constraint' => 'adjacent',
      ],
      'note' => 'Snap Shot changes shared reaction Strike weapon mode for adjacent targets.',
    ],
    'swift-tracker' => [
      'override' => [
        'track_at_full_speed' => TRUE,
        'master_track_without_hourly_check' => TRUE,
        'legendary_track_parallel_exploration' => TRUE,
      ],
      'note' => 'Swift Tracker configures exploration tracking cadence.',
    ],
    'deadly-aim' => [
      'actions' => [[
        'id' => 'deadly-aim',
        'name' => 'Deadly Aim',
        'action_cost' => 1,
        'activity' => 'ranged_strike',
        'traits' => ['Open'],
        'requires_hunted_prey' => TRUE,
        'attack_bonus_adjustment' => -2,
        'circumstance_damage_bonus_at_levels' => [8 => 4, 11 => 6, 15 => 8],
      ]],
      'note' => 'Deadly Aim uses shared ranged Strike with level-scaled damage.',
    ],
    'hazard-finder' => [
      'override' => [
        'hazard_find_bonus' => 1,
        'hazard_save_bonus' => 1,
        'hazard_ac_bonus' => 1,
        'find_without_search' => TRUE,
      ],
      'note' => 'Hazard Finder configures hazard awareness and defense.',
    ],
    'powerful-snares' => [
      'override' => [
        'snare_dc_formula' => 'max_snare_or_class_dc',
      ],
      'note' => 'Powerful Snares reuses shared hazard/snare DC resolution.',
    ],
    'terrain-master' => [
      'override' => [
        'temporary_favored_terrain_after_minutes' => 60,
        'temporary_expires_after' => 'day_away',
      ],
      'note' => 'Terrain Master adds temporary favored-terrain state.',
    ],
    'warden-s-boon' => [
      'actions' => [[
        'id' => 'warden-s-boon',
        'name' => "Warden's Boon",
        'action_cost' => 1,
        'activity' => 'share_prey_benefits',
        'duration' => 'until_end_of_ally_next_turn',
      ]],
      'note' => "Warden's Boon shares one current prey/edge benefit.",
    ],
    'camouflage' => [
      'override' => [
        'natural_terrain_hide_without_cover' => TRUE,
        'natural_terrain_sneak_without_concealment' => TRUE,
      ],
      'note' => 'Camouflage extends shared Hide/Sneak validation.',
    ],
    'incredible-companion' => [
      'override' => [
        'animal_companion_stage_options' => ['nimble', 'savage'],
      ],
      'note' => 'Incredible Companion advances the shared companion stage.',
    ],
    'master-monster-hunter' => [
      'override' => [
        'monster_hunter_recall_knowledge_skill' => 'nature',
        'monster_hunter_success_degree' => ['success', 'critical_success'],
      ],
      'note' => 'Master Monster Hunter broadens the shared Monster Hunter consumer.',
    ],
    'penetrating-shot' => [
      'actions' => [[
        'id' => 'penetrating-shot',
        'name' => 'Penetrating Shot',
        'action_cost' => 2,
        'activity' => 'compound_ranged_strike',
        'traits' => ['Open'],
        'strike_count' => 2,
        'target_count' => 2,
        'target_roles' => ['cover_provider', 'hunted_prey'],
        'ignore_lesser_cover' => TRUE,
        'reuse_damage_roll' => TRUE,
      ]],
      'note' => 'Penetrating Shot uses one shared ranged Strike damage roll across two targets.',
    ],
    'warden-s-step' => [
      'override' => [
        'avoid_notice_shares_natural_terrain_benefit' => TRUE,
        'ally_selection' => TRUE,
      ],
      'note' => "Warden's Step shares natural-terrain stealth benefits.",
    ],
    'distracting-shot' => [
      'override' => [
        'ranged_critical_or_two_hits_on_prey' => TRUE,
        'target_condition' => 'flat_footed',
        'duration' => 'until_start_of_next_turn',
      ],
      'note' => 'Distracting Shot projects shared flat-footed target state.',
    ],
    'double-prey' => [
      'override' => ['modifies' => 'hunt-prey', 'maximum_prey' => 2],
      'note' => 'Double Prey expands the canonical prey set.',
    ],
    'lightning-snares' => [
      'override' => [
        'modifies' => 'quick-snares',
        'one_minute_snare_interact_actions' => 1,
      ],
      'note' => 'Lightning Snares shortens shared snare crafting.',
    ],
    'second-sting' => [
      'actions' => [[
        'id' => 'second-sting',
        'name' => 'Second Sting',
        'action_cost' => 1,
        'activity' => 'melee_strike',
        'traits' => ['Press'],
        'requirements' => ['two_melee_weapons' => TRUE, 'hunted_prey' => TRUE],
        'on_failure_damage_mode' => 'fixed_addends',
      ]],
      'note' => 'Second Sting uses a shared dual-weapon failure damage mode.',
    ],
    'side-by-side' => [
      'override' => [
        'companion_flanking_rule' => 'ranger_and_companion_adjacent_to_foe',
      ],
      'note' => 'Side by Side projects companion-supported flanking.',
    ],
    'sense-the-unseen' => [
      'actions' => [[
        'id' => 'sense-the-unseen',
        'name' => 'Sense the Unseen',
        'action_cost' => 'reaction',
        'activity' => 'detection_outcome_upgrade',
        'trigger' => 'failed_seek_check',
        'undetected_becomes' => 'hidden',
      ]],
      'note' => 'Sense the Unseen upgrades shared Seek detection state.',
    ],
    'shared-prey' => [
      'override' => [
        'modifies' => 'hunt-prey',
        'share_edge_to_one_ally' => TRUE,
        'duration' => 'until_next_hunt_prey',
      ],
      'note' => 'Shared Prey projects persistent one-ally Hunt Prey benefits.',
    ],
    'stealthy-companion' => [
      'override' => [
        'companion_camouflage' => TRUE,
        'ambusher_stealth_rank' => 'master',
        'specialized_ambusher_stealth_rank' => 'legendary',
      ],
      'note' => 'Stealthy Companion advances shared companion stealth.',
    ],
    'targeting-shot' => [
      'actions' => [[
        'id' => 'targeting-shot',
        'name' => 'Targeting Shot',
        'action_cost' => 1,
        'activity' => 'ranged_strike',
        'traits' => ['Concentrate', 'Press'],
        'requires_hunted_prey' => TRUE,
        'ignore_concealed' => TRUE,
        'ignore_cover' => TRUE,
      ]],
      'note' => 'Targeting Shot uses shared ranged visibility and cover bypass.',
    ],
    'warden-s-guidance' => [
      'override' => [
        'allied_seek_failure_upgrade' => 'success',
        'requires_observed_prey' => TRUE,
      ],
      'note' => "Warden's Guidance upgrades allies' shared Seek outcome.",
    ],
    'greater-distracting-shot' => [
      'override' => [
        'modifies' => 'distracting-shot',
        'hit_duration' => 'until_start_of_next_turn',
        'critical_or_two_hits_duration' => 'until_end_of_next_turn',
      ],
      'note' => 'Greater Distracting Shot extends flat-footed duration.',
    ],
    'legendary-monster-hunter' => [
      'override' => [
        'modifies' => 'master-monster-hunter',
        'bonus_increase' => 2,
      ],
      'note' => 'Legendary Monster Hunter raises shared Monster Hunter bonuses.',
    ],
    'specialized-companion' => [
      'override' => [
        'animal_companion_specialization' => TRUE,
        'selection_count' => 1,
      ],
      'note' => 'Specialized Companion unlocks shared companion specialization selection.',
    ],
    'ubiquitous-snares' => [
      'override' => [
        'modifies' => 'snare-specialist',
        'daily_prepared_multiplier' => 2,
      ],
      'note' => 'Ubiquitous Snares doubles the shared snare resource.',
    ],
    'impossible-flurry' => [
      'actions' => [[
        'id' => 'impossible-flurry',
        'name' => 'Impossible Flurry',
        'action_cost' => 3,
        'activity' => 'compound_melee_strike',
        'traits' => ['Flourish', 'Open'],
        'strike_count' => 6,
        'requires_two_melee_weapons' => TRUE,
        'map_attack_number_floor' => 3,
        'alternating_weapons' => TRUE,
      ]],
      'note' => 'Impossible Flurry uses the shared compound Strike consumer at maximum MAP.',
    ],
    'manifold-edge' => [
      'override' => [
        'modifies' => 'hunt-prey',
        'can_select_alternate_edge_per_prey' => TRUE,
        'forgo_masterful_edge_upgrade' => TRUE,
      ],
      'note' => 'Manifold Edge adds per-Hunt Prey edge selection.',
    ],
    'masterful-companion' => [
      'override' => [
        'companion_hunters_edge_upgrade' => TRUE,
        'requires_masterful_hunter' => TRUE,
      ],
      'note' => 'Masterful Companion projects masterful edge state to the companion.',
    ],
    'perfect-shot' => [
      'actions' => [[
        'id' => 'perfect-shot',
        'name' => 'Perfect Shot',
        'action_cost' => 3,
        'activity' => 'ranged_strike',
        'traits' => ['Flourish'],
        'requires_hunted_prey' => TRUE,
        'requires_loaded_reload_one_or_more' => TRUE,
        'maximize_weapon_damage_dice_on_hit' => TRUE,
        'ends_turn' => TRUE,
      ]],
      'note' => 'Perfect Shot uses shared ranged maximum-damage and end-turn consumers.',
    ],
    'shadow-hunter' => [
      'override' => [
        'natural_terrain_concealment' => TRUE,
        'except_target' => 'hunted_prey',
      ],
      'note' => 'Shadow Hunter configures shared natural-terrain concealment.',
    ],
    'legendary-shot' => [
      'override' => [
        'ignore_range_penalty_up_to_increments' => 5,
        'requires_hunted_prey' => TRUE,
        'requires_weapon_rank' => 'master',
      ],
      'note' => 'Legendary Shot extends prey range-penalty suppression.',
    ],
    'to-the-ends-of-the-earth' => [
      'override' => [
        'hunt_prey_tracking_range_feet' => 100,
        'exact_location_tracking' => TRUE,
        'legendary_nature_tracks_teleportation_and_planar_travel' => TRUE,
      ],
      'note' => 'To the Ends of the Earth extends shared tracking persistence.',
    ],
    'triple-threat' => [
      'override' => [
        'modifies' => 'shared-prey',
        'maximum_prey' => 3,
        'maximum_share_configurations' => ['3_prey', '2_prey_1_ally', '1_prey_2_allies'],
      ],
      'note' => 'Triple Threat expands shared prey and ally benefit slots.',
    ],
    'ultimate-skirmisher' => [
      'override' => [
        'ignore_difficult_terrain' => TRUE,
        'ignore_greater_difficult_terrain' => TRUE,
        'ignore_hazardous_terrain' => TRUE,
        'does_not_trigger_movement_hazards' => TRUE,
      ],
      'note' => 'Ultimate Skirmisher configures shared terrain and hazard movement policy.',
    ],
    'rogue-racket' => [
      'flags' => ['requires_rogue_racket' => TRUE, 'racket_key_ability_branch' => TRUE],
      'note' => 'Rogue Racket stores one permanent racket branch.',
    ],
    'sneak-attack' => [
      'override' => [
        'precision_damage_formula_by_level' => [1 => '1d6', 5 => '2d6', 11 => '3d6', 17 => '4d6'],
        'requires_flat_footed' => TRUE,
      ],
      'note' => 'Sneak Attack uses the shared Strike precision-damage consumer.',
    ],
    'surprise-attack' => [
      'override' => [
        'initiative_skills' => ['deception', 'stealth'],
        'target_not_acted_this_combat' => TRUE,
        'round' => 1,
      ],
      'note' => 'Surprise Attack projects first-round flat-footed state.',
    ],
    'deny-advantage' => [
      'override' => [
        'prevents_flat_footed_from' => ['hidden', 'undetected', 'flanking', 'surprise_attack'],
        'maximum_attacker_relative_level' => 0,
        'allies_can_still_flank' => TRUE,
      ],
      'note' => 'Deny Advantage configures shared defense-state projection.',
    ],
    'rogue-weapon-expertise' => [
      'override' => [
        'proficiency_ranks' => [
          'simple_weapons' => 'expert', 'unarmed' => 'expert', 'rapier' => 'expert',
          'sap' => 'expert', 'shortbow' => 'expert', 'shortsword' => 'expert',
        ],
        'flat_footed_critical_specialization' => TRUE,
      ],
      'note' => 'Weapon Tricks uses shared proficiency and critical specialization.',
    ],
    'evasion' => [
      'override' => [
        'proficiency_ranks' => ['reflex' => 'master'],
        'saving_throw_upgrade' => ['save' => 'reflex', 'from' => 'success', 'to' => 'critical_success'],
      ],
      'note' => 'Rogue Evasion uses shared Reflex outcomes.',
    ],
    'vigilant-senses-rogue' => [
      'override' => ['proficiency_ranks' => ['perception' => 'master']],
      'note' => 'Vigilant Senses raises Rogue Perception.',
    ],
    'weapon-specialization-rogue' => [
      'override' => ['weapon_damage_bonus_formula' => 'expert_2_master_3_legendary_4'],
      'note' => 'Rogue Weapon Specialization uses shared rank damage.',
    ],
    'debilitating-strike' => [
      'actions' => [[
        'id' => 'debilitating-strike',
        'name' => 'Debilitating Strike',
        'action_cost' => 'free',
        'activity' => 'select_debilitation',
        'trigger' => 'strike_hits_flat_footed_and_deals_damage',
        'options' => [
          ['condition' => 'speed_penalty', 'value' => 10, 'type' => 'status'],
          ['condition' => 'enfeebled', 'value' => 1],
        ],
        'duration' => 'until_end_of_target_next_turn',
      ]],
      'note' => 'Debilitating Strike stores one mutually exclusive shared debilitation.',
    ],
    'great-fortitude-rogue' => [
      'override' => ['proficiency_ranks' => ['fortitude' => 'expert']],
      'note' => 'Rogue Great Fortitude raises Fortitude.',
    ],
    'rogue-expertise' => [
      'override' => ['proficiency_ranks' => ['class_dc' => 'expert']],
      'note' => 'Rogue Expertise raises class DC.',
    ],
    'improved-evasion-rogue' => [
      'override' => [
        'proficiency_ranks' => ['reflex' => 'legendary'],
        'critical_failure_to_failure' => TRUE,
        'damage_failure_half' => TRUE,
      ],
      'note' => 'Improved Evasion configures Reflex failure handling.',
    ],
    'incredible-senses-rogue' => [
      'override' => ['proficiency_ranks' => ['perception' => 'legendary']],
      'note' => 'Incredible Senses raises Rogue Perception.',
    ],
    'light-armor-expertise-rogue' => [
      'override' => [
        'proficiency_ranks' => ['light_armor' => 'expert', 'unarmored' => 'expert'],
      ],
      'note' => 'Rogue Light Armor Expertise uses shared armor proficiency.',
    ],
    'master-tricks' => [
      'override' => [
        'proficiency_ranks' => [
          'simple_weapons' => 'master', 'unarmed' => 'master', 'rapier' => 'master',
          'sap' => 'master', 'shortbow' => 'master', 'shortsword' => 'master',
        ],
      ],
      'note' => 'Master Tricks raises all Rogue weapon profiles.',
    ],
    'double-debilitation' => [
      'override' => ['modifies' => 'debilitating-strike', 'maximum_simultaneous_debilitations' => 2],
      'note' => 'Double Debilitation permits two linked shared effects.',
    ],
    'greater-weapon-specialization-rogue' => [
      'override' => ['weapon_damage_bonus_formula' => 'expert_4_master_6_legendary_8'],
      'note' => 'Greater Rogue Weapon Specialization uses full rank damage.',
    ],
    'slippery-mind' => [
      'override' => [
        'proficiency_ranks' => ['will' => 'master'],
        'saving_throw_upgrade' => ['save' => 'will', 'from' => 'success', 'to' => 'critical_success'],
      ],
      'note' => 'Slippery Mind uses shared Will outcomes.',
    ],
    'light-armor-mastery-rogue' => [
      'override' => [
        'proficiency_ranks' => ['light_armor' => 'master', 'unarmored' => 'master'],
      ],
      'note' => 'Rogue Light Armor Mastery raises armor proficiency.',
    ],
    'master-strike' => [
      'actions' => [[
        'id' => 'master-strike',
        'name' => 'Master Strike',
        'action_cost' => 'free',
        'activity' => 'post_strike_save',
        'trigger' => 'strike_hits_flat_footed_and_deals_sneak_attack',
        'save' => 'fortitude',
        'save_dc' => 'class_dc',
        'traits' => ['Incapacitation'],
        'outcomes' => [
          'Success' => 'enfeebled 2 until end of target next turn',
          'Failure' => 'paralyzed for 4 rounds',
          'Critical Failure' => 'paralyzed for 4 rounds and unconscious for 2 hours or slain',
        ],
      ]],
      'note' => 'Master Strike uses shared post-hit save and condition consumers.',
    ],
    'nimble-dodge' => [
      'actions' => [[
        'id' => 'nimble-dodge',
        'name' => 'Nimble Dodge',
        'action_cost' => 'reaction',
        'activity' => 'incoming_attack_ac_bonus',
        'trigger' => 'creature_targets_you_with_attack',
        'requirements' => ['encumbered' => FALSE, 'can_see_attacker' => TRUE],
        'ac_bonus' => 2,
        'duration' => 'triggering_attack_only',
        'restore_damage_if_negated' => TRUE,
      ]],
      'note' => 'Nimble Dodge uses the shared reaction defense consumer.',
    ],
    'trap-finder' => [
      'modifiers' => [
        ['type' => 'perception', 'target' => 'find_traps', 'bonus' => 1],
        ['type' => 'ac', 'target' => 'attacks_by_traps', 'bonus' => 1],
        ['type' => 'saving_throw', 'target' => 'effects_from_traps', 'bonus' => 1],
      ],
      'override' => [
        'trap_detection_bonus' => 1,
        'trap_ac_and_save_bonus' => 1,
        'detect_traps_without_search' => TRUE,
        'master_thievery_legendary_traps' => TRUE,
        'master_bonus' => 2,
        'can_find_legendary_traps' => TRUE,
        'disable_device_critical_failure_does_not_trigger_trap' => TRUE,
      ],
      'note' => 'Trap Finder configures shared hazard/trap awareness and defense.',
    ],
    'twin-feint' => [
      'actions' => [[
        'id' => 'twin-feint',
        'name' => 'Twin Feint',
        'action_cost' => 2,
        'activity' => 'compound_melee_strike',
        'strike_count' => 2,
        'requires_two_melee_weapons' => TRUE,
        'requires_same_target' => TRUE,
        'same_target_required' => TRUE,
        'second_attack_target_flat_footed' => TRUE,
        'second_strike_target_flat_footed' => TRUE,
      ]],
      'note' => 'Twin Feint composes shared Strike and flat-footed state.',
    ],
    'you-re-next' => [
      'actions' => [[
        'id' => 'you-re-next',
        'name' => "You're Next",
        'action_cost' => 'reaction',
        'activity' => 'reaction_demoralize',
        'traits' => ['Emotion', 'Fear', 'Mental'],
        'trigger' => 'you_reduce_creature_to_zero_hp',
        'requirements' => ['skill' => 'intimidation', 'rank' => 'trained'],
        'skill_bonus' => 2,
        'legendary_action_cost' => 'free',
        'target_requirements' => [
          'can_see_you' => TRUE,
          'must_perceive_defeated_creature' => TRUE,
        ],
        'ignore_normal_demoralize_range_limit' => TRUE,
      ]],
      'note' => "You're Next uses shared Demoralize and reaction execution.",
    ],
    'brutal-beating' => [
      'override' => [
        'requires_racket' => 'ruffian',
        'on_critical_hit_condition' => ['condition' => 'frightened', 'value' => 1],
      ],
      'note' => 'Brutal Beating augments Ruffian critical hits.',
    ],
    'distracting-feint' => [
      'override' => [
        'requires_racket' => 'scoundrel',
        'flat_footed_from_feint_adds' => [
          'perception_penalty' => -2,
          'reflex_penalty' => -2,
        ],
      ],
      'note' => 'Distracting Feint extends shared Feint target state.',
    ],
    'minor-magic' => [
      'override' => [
        'cantrip_count' => 2,
        'select_tradition' => TRUE,
        'casting_ability' => 'charisma',
        'spell_attack_and_dc_rank' => 'trained',
      ],
      'note' => 'Minor Magic projects shared innate cantrip spellcasting.',
    ],
    'mobility' => [
      'override' => [
        'movement_reaction_immunity_maximum' => 'half_speed',
        'movement_types' => ['land', 'climb', 'fly', 'swim'],
      ],
      'note' => 'Mobility suppresses movement reactions within half Speed.',
    ],
    'unbalancing-blow' => [
      'override' => [
        'requires_racket' => 'thief',
        'on_critical_hit_flat_footed_duration' => 'until_end_of_next_turn',
      ],
      'note' => 'Unbalancing Blow extends Thief critical-hit target state.',
    ],
    'battle-assessment' => [
      'actions' => [[
        'id' => 'battle-assessment',
        'name' => 'Battle Assessment',
        'action_cost' => 1,
        'activity' => 'secret_recall_assessment',
        'traits' => ['Secret'],
        'opposed_to' => ['deception', 'stealth'],
        'critical_success_details' => 2,
        'success_details' => 1,
      ]],
      'note' => 'Battle Assessment uses shared secret perception and information outcomes.',
    ],
    'dread-striker' => [
      'override' => [
        'frightened_target_flat_footed' => TRUE,
      ],
      'note' => 'Dread Striker treats frightened targets as flat-footed.',
    ],
    'magical-trickster' => [
      'override' => [
        'spell_attack_sneak_attack' => TRUE,
        'once_per_target_per_spell' => TRUE,
      ],
      'note' => 'Magical Trickster applies Sneak Attack through shared spell-attack damage.',
    ],
    'poison-weapon' => [
      'actions' => [[
        'id' => 'poison-weapon',
        'name' => 'Poison Weapon',
        'action_cost' => 1,
        'activity' => 'poison_weapon',
        'traits' => ['Manipulate'],
        'weapon_traits' => ['piercing', 'slashing'],
        'next_hit_applies_poison' => TRUE,
        'daily_simple_poison_count_formula' => 'rogue_level',
      ]],
      'note' => 'Poison Weapon uses shared item-affliction state and next-hit consumption.',
    ],
    'reactive-pursuit' => [
      'actions' => [[
        'id' => 'reactive-pursuit',
        'name' => 'Reactive Pursuit',
        'action_cost' => 'reaction',
        'activity' => 'reaction_stride',
        'trigger' => 'adjacent_enemy_moves_away',
        'post_reaction_stride_maximum' => 'speed',
        'follow_target' => TRUE,
        'suppress_target_reactions' => TRUE,
      ]],
      'note' => 'Reactive Pursuit uses shared reaction movement.',
    ],
    'sabotage' => [
      'actions' => [[
        'id' => 'sabotage',
        'name' => 'Sabotage',
        'action_cost' => 1,
        'activity' => 'athletics_or_thievery_object_damage',
        'traits' => ['Incapacitation'],
        'skill' => 'thievery',
        'defense' => 'reflex_dc',
        'damage_formula_by_degree' => [
          'critical_success' => '4_times_proficiency_bonus',
          'success' => '2_times_proficiency_bonus',
        ],
        'respects_broken_threshold' => TRUE,
      ]],
      'note' => 'Sabotage composes Thievery degree and object damage.',
    ],
    'gang-up' => [
      'override' => [
        'melee_flanking_if_ally_and_rogue_in_reach' => TRUE,
      ],
      'note' => 'Gang Up extends shared flanking threat geometry.',
    ],
    'light-step' => [
      'override' => [
        'ignore_difficult_terrain_on_stride_or_step' => TRUE,
      ],
      'note' => 'Light Step configures shared movement terrain.',
    ],
    'twist-the-knife' => [
      'actions' => [[
        'id' => 'twist-the-knife',
        'name' => 'Twist the Knife',
        'action_cost' => 1,
        'activity' => 'sneak_attack_persistent_damage',
        'requires_previous_sneak_attack' => TRUE,
        'persistent_damage_formula' => 'sneak_attack_dice_count',
        'damage_type' => 'bleed',
      ]],
      'note' => 'Twist the Knife uses prior shared Sneak Attack state.',
    ],
    'delay-trap' => [
      'actions' => [[
        'id' => 'delay-trap',
        'name' => 'Delay Trap',
        'action_cost' => 'reaction',
        'activity' => 'disable_trap_reaction',
        'trigger' => 'trap_within_reach_is_triggered',
        'skill' => 'thievery',
        'dc_bonus' => 5,
        'outcomes' => [
          'critical_success' => 'prevent_or_delay_until_source_choice',
          'success' => 'prevent_or_delay_until_end_of_next_turn',
          'critical_failure' => 'flat_footed_until_start_of_next_turn',
        ],
      ]],
      'note' => 'Delay Trap uses the shared hazard-disable and reaction consumers.',
    ],
    'improved-poison-weapon' => [
      'override' => [
        'modifies' => 'poison-weapon',
        'simple_poison_damage' => '2d4',
        'not_wasted_on_critical_failure' => TRUE,
      ],
      'note' => 'Improved Poison Weapon upgrades shared poison resources.',
    ],
    'nimble-roll' => [
      'override' => [
        'modifies' => 'nimble-dodge',
        'also_triggers_on_reflex_save' => TRUE,
        'save_bonus' => 2,
        'post_avoid_stride_feet' => 10,
      ],
      'note' => 'Nimble Roll extends Nimble Dodge defense and movement.',
    ],
    'opportune-backstab' => [
      'actions' => [[
        'id' => 'opportune-backstab',
        'name' => 'Opportune Backstab',
        'action_cost' => 'reaction',
        'activity' => 'melee_strike',
        'trigger' => 'creature_in_reach_hit_by_ally_melee_attack',
      ]],
      'note' => 'Opportune Backstab uses shared reaction Strike execution.',
    ],
    'sidestep' => [
      'actions' => [[
        'id' => 'sidestep',
        'name' => 'Sidestep',
        'action_cost' => 'reaction',
        'activity' => 'redirect_attack',
        'trigger' => 'attack_targeting_you_fails_or_critically_fails',
        'redirect_to' => 'adjacent_creature',
        'attacker_rerolls' => TRUE,
      ]],
      'note' => 'Sidestep redirects the shared attack-resolution target.',
    ],
    'sly-striker' => [
      'override' => [
        'requires_sneak_attack' => TRUE,
        'non_flat_footed_precision_dice' => 1,
        'precision_dice_at_level_14' => 2,
      ],
      'note' => 'Sly Striker adjusts shared Sneak Attack eligibility/damage.',
    ],
    'precise-debilitations' => [
      'override' => [
        'modifies' => 'debilitating-strike',
        'requires_racket' => 'thief',
        'additional_options' => [
          ['effect' => 'precision_damage', 'value' => '2d6'],
          ['condition' => 'flat_footed'],
        ],
      ],
      'note' => 'Precise Debilitations extends shared Thief debilitation choices.',
    ],
    'sneak-savant' => [
      'override' => [
        'modifies' => 'sneak',
        'failure_becomes' => 'success',
        'critical_failure_preserved' => TRUE,
      ],
      'note' => 'Sneak Savant upgrades shared Stealth outcome handling.',
    ],
    'tactical-debilitations' => [
      'override' => [
        'modifies' => 'debilitating-strike',
        'requires_racket' => 'scoundrel',
        'additional_options' => [
          ['effect' => 'cannot_use_reactions'],
          ['effect' => 'cannot_flank_or_contribute_to_flanking'],
        ],
      ],
      'note' => 'Tactical Debilitations extends shared Scoundrel choices.',
    ],
    'vicious-debilitations' => [
      'override' => [
        'modifies' => 'debilitating-strike',
        'requires_racket' => 'ruffian',
        'additional_options' => [
          ['effect' => 'weakness', 'value' => 5, 'types' => ['bludgeoning', 'piercing', 'slashing']],
          ['condition' => 'clumsy', 'value' => 1],
        ],
      ],
      'note' => 'Vicious Debilitations extends shared Ruffian choices.',
    ],
    'critical-debilitation' => [
      'override' => [
        'modifies' => 'debilitating-strike',
        'trigger' => 'critical_hit_with_debilitating_strike',
        'traits' => ['Incapacitation'],
        'save' => 'fortitude',
        'save_dc' => 'class_dc',
        'outcomes' => [
          'Success' => 'slowed 1 until end of next turn',
          'Failure' => 'slowed 2 until end of next turn',
          'Critical Failure' => 'paralyzed until end of next turn',
        ],
      ],
      'note' => 'Critical Debilitation adds shared save/condition effects.',
    ],
    'fantastic-leap' => [
      'actions' => [[
        'id' => 'fantastic-leap',
        'name' => 'Fantastic Leap',
        'action_cost' => 2,
        'activity' => 'movement_strike',
        'movement_types' => ['high_jump', 'long_jump'],
        'fall_after_strike' => TRUE,
      ]],
      'note' => 'Fantastic Leap composes shared jump and Strike.',
    ],
    'felling-shot' => [
      'actions' => [[
        'id' => 'felling-shot',
        'name' => 'Felling Shot',
        'action_cost' => 2,
        'activity' => 'ranged_strike',
        'requires_flat_footed_target' => TRUE,
        'on_hit_save' => 'reflex',
        'outcomes' => [
          'Failure' => 'forced_fall_120_no_damage',
          'Critical Failure' => 'cannot_fly_jump_or_levitate_until_end_next_turn',
        ],
      ]],
      'note' => 'Felling Shot uses shared ranged Strike and forced-flight state.',
    ],
    'reactive-interference' => [
      'actions' => [[
        'id' => 'reactive-interference',
        'name' => 'Reactive Interference',
        'action_cost' => 'reaction',
        'activity' => 'reaction_interference',
        'trigger' => 'adjacent_enemy_begins_reaction',
        'automatic_disrupt_if_relative_level' => TRUE,
        'higher_level_attack_vs_ac' => TRUE,
      ]],
      'note' => 'Reactive Interference uses shared reaction interruption.',
    ],
    'spring-from-the-shadows' => [
      'actions' => [[
        'id' => 'spring-from-the-shadows',
        'name' => 'Spring from the Shadows',
        'action_cost' => 1,
        'activity' => 'movement_strike',
        'traits' => ['Flourish'],
        'requirements' => ['target_hidden_or_undetected_from' => TRUE],
        'remain_hidden_until_after_strike' => TRUE,
      ]],
      'note' => 'Spring from the Shadows composes movement, detection state, and Strike.',
    ],
    'defensive-roll' => [
      'actions' => [[
        'id' => 'defensive-roll',
        'name' => 'Defensive Roll',
        'action_cost' => 'free',
        'activity' => 'damage_reduction',
        'trigger' => 'physical_attack_would_reduce_to_zero_hp',
        'frequency' => 'once_per_ten_minutes',
        'damage_multiplier' => 0.5,
      ]],
      'note' => 'Defensive Roll uses the shared damage-packet reaction path.',
    ],
    'instant-opening' => [
      'actions' => [[
        'id' => 'instant-opening',
        'name' => 'Instant Opening',
        'action_cost' => 1,
        'activity' => 'mark_flat_footed',
        'traits' => ['Concentrate'],
        'range_feet' => 30,
        'duration' => 'until_end_of_next_turn',
      ]],
      'note' => 'Instant Opening applies shared flat-footed target state.',
    ],
    'leave-an-opening' => [
      'override' => [
        'on_melee_critical_flat_footed_target' => TRUE,
        'grants_ally_attack_of_opportunity' => TRUE,
        'ally_choice' => TRUE,
      ],
      'note' => 'Leave an Opening opens the shared ally Attack of Opportunity reaction.',
    ],
    'blank-slate' => [
      'override' => [
        'detection_counteract_minimum_level' => 10,
        'requires_skill' => 'deception',
        'requires_rank' => 'legendary',
      ],
      'note' => 'Blank Slate projects counteract-resistant detection state.',
    ],
    'cloud-step' => [
      'override' => [
        'stride_surfaces' => ['water', 'air', 'weight_limited'],
        'checks_at' => 'end_of_turn',
      ],
      'note' => 'Cloud Step extends shared stride surfaces.',
    ],
    'cognitive-loophole' => [
      'actions' => [[
        'id' => 'cognitive-loophole',
        'name' => 'Cognitive Loophole',
        'action_cost' => 'reaction',
        'activity' => 'condition_suppression',
        'trigger' => 'your_turn_ends_while_non_critical_failed_mental_save',
        'suppress_until' => 'end_of_next_turn',
        'once_per_effect' => TRUE,
      ]],
      'note' => 'Cognitive Loophole suppresses a shared mental-effect instance.',
    ],
    'dispelling-slice' => [
      'actions' => [[
        'id' => 'dispelling-slice',
        'name' => 'Dispelling Slice',
        'action_cost' => 2,
        'activity' => 'melee_strike',
        'requires_flat_footed_target' => TRUE,
        'on_sneak_attack_counteract' => TRUE,
        'counteract_level_formula' => 'half_level_rounded_up',
        'counteract_modifier' => 'class_dc_minus_10',
      ]],
      'note' => 'Dispelling Slice composes Sneak Attack with shared counteract.',
    ],
    'perfect-distraction' => [
      'actions' => [[
        'id' => 'perfect-distraction',
        'name' => 'Perfect Distraction',
        'action_cost' => 1,
        'activity' => 'create_decoy',
        'requirements' => ['sneak' => TRUE],
        'decoy_duration' => 'until_concentration_ends',
        'recharge_minutes' => 10,
      ]],
      'note' => 'Perfect Distraction uses shared decoy/detection projection.',
    ],
    'implausible-infiltration' => [
      'actions' => [[
        'id' => 'implausible-infiltration',
        'name' => 'Implausible Infiltration',
        'action_cost' => 2,
        'activity' => 'phase_movement',
        'traits' => ['Magical', 'Move'],
        'maximum_thickness_feet' => 10,
        'blocked_by_metal' => TRUE,
      ]],
      'note' => 'Implausible Infiltration uses shared special movement surfaces.',
    ],
    'powerful-sneak' => [
      'override' => [
        'modifies' => 'sneak-attack',
        'requires_strength_modifier_strike' => TRUE,
        'precision_damage_becomes_weapon_type' => TRUE,
      ],
      'note' => 'Powerful Sneak changes shared Sneak Attack damage ownership.',
    ],
    'trickster-s-ace' => [
      'actions' => [[
        'id' => 'trickster-s-ace',
        'name' => "Trickster's Ace",
        'action_cost' => 'reaction',
        'activity' => 'prepared_spell_reaction',
        'traits' => ['Concentrate'],
        'maximum_spell_rank' => 4,
        'target_only_self' => TRUE,
        'maximum_cast_time_minutes' => 10,
        'once_per_daily_preparation' => TRUE,
      ]],
      'note' => "Trickster's Ace stores and executes a shared prepared spell reaction.",
    ],
    'hidden-paragon' => [
      'actions' => [[
        'id' => 'hidden-paragon',
        'name' => 'Hidden Paragon',
        'action_cost' => 'reaction',
        'activity' => 'invisibility_state',
        'trigger' => 'become_hidden_from_all_or_undetected',
        'frequency' => 'once_per_hour',
        'duration' => '1_minute',
        'hostile_actions_do_not_end' => TRUE,
      ]],
      'note' => 'Hidden Paragon uses shared visibility/invisibility state.',
    ],
    'impossible-striker' => [
      'override' => [
        'modifies' => 'sly-striker',
        'full_sneak_attack_without_flat_footed' => TRUE,
      ],
      'note' => 'Impossible Striker extends shared Sneak Attack eligibility.',
    ],
    'reactive-distraction' => [
      'actions' => [[
        'id' => 'reactive-distraction',
        'name' => 'Reactive Distraction',
        'action_cost' => 'reaction',
        'activity' => 'redirect_to_decoy',
        'traits' => ['Concentrate', 'Manipulate'],
        'requirements' => ['perfect_distraction_ready' => TRUE],
        'trigger' => 'would_be_hit_or_targeted_or_in_area',
      ]],
      'note' => 'Reactive Distraction redirects an incoming effect to shared decoy state.',
    ],
    'trap-finder-investigator' => [
      'modifiers' => [
        [
          'type' => 'perception',
          'target' => 'find_traps',
          'bonus' => 1,
          'bonus_type' => 'circumstance',
          'source' => 'Trap Finder',
        ],
        [
          'type' => 'ac',
          'target' => 'attacks_by_traps',
          'bonus' => 1,
          'bonus_type' => 'circumstance',
          'source' => 'Trap Finder',
        ],
        [
          'type' => 'saving_throw',
          'target' => 'effects_from_traps',
          'bonus' => 1,
          'bonus_type' => 'circumstance',
          'source' => 'Trap Finder',
        ],
      ],
      'override' => [
        'finds_traps_without_searching' => TRUE,
        'can_disable_traps_requiring_rank' => 'master',
      ],
      'note' => 'Trap Finder: You gain a +1 circumstance bonus to Perception checks to find traps, to AC against attacks made by traps, and to saves against traps.',
    ],
    'flexible-studies' => [
      'override' => [
        'daily_preparation_temporary_trained_skills' => 1,
        'counts_for_prerequisites' => FALSE,
      ],
      'note' => 'Flexible Studies: During your daily preparations, choose one skill.',
    ],
    'known-weaknesses' => [
      'override' => [
        'modifies' => 'devise-a-stratagem',
        'free_recall_knowledge' => TRUE,
        'critical_success_attack_bonus' => 1,
        'critical_success_ally_next_attack_bonus' => 1,
        'bonus_type' => 'circumstance',
      ],
      'note' => 'Known Weaknesses: When you Devise a Stratagem, you can also Recall Knowledge as part of the action.',
    ],
    'takedown-expert' => [
      'override' => [
        'modifies' => 'devise-a-stratagem',
        'adds_weapon_group' => 'club',
        'weapon_hands' => 1,
        'qualifies_for_strategic_strike' => TRUE,
      ],
      'flags' => [
        'nonlethal_strikes_without_penalty' => TRUE,
      ],
      'note' => 'Takedown Expert: When you Devise a Stratagem you can use Intelligence for the attack roll with a club-group weapon held in one hand, and those Strikes qualify for strategic strike.',
    ],
    'thats-odd' => [
      'override' => [
        'on_enter_new_location' => 'reveal_one_anomaly',
        'reveals_creatures' => FALSE,
      ],
      'note' => 'That\'s Odd: When you enter a new location, you immediately notice one thing that is out of the ordinary, if anything is.',
    ],
    'underworld-investigator' => [
      'lore' => ['Underworld Lore'],
      'override' => [
        'pursue_a_lead_bonus_applies_to' => ['Thievery'],
      ],
      'note' => 'Underworld Investigator: You are trained in Underworld Lore.',
    ],
    'nimble-dodge-swashbuckler' => [
      'actions' => [
        [
          'id' => 'nimble-dodge-swashbuckler',
          'name' => 'Nimble Dodge',
          'action_cost' => 'reaction',
          'trigger' => 'creature_targets_you_with_attack',
          'requirements' => [
            'can_see_attacker' => TRUE,
            'not_encumbered' => TRUE,
          ],
          'activity' => 'active_defense',
          'defense_bonus' => 2,
          'defense_bonus_type' => 'circumstance',
          'bonus_type' => 'circumstance',
          'ac_bonus' => 2,
          'duration' => 'triggering_attack_only',
          'description' => 'Trigger: a creature you can see targets you with an attack. Gain a +2 circumstance bonus to AC against it.',
        ],
      ],
      'note' => 'Nimble Dodge: Trigger: a creature you can see targets you with an attack. Gain a +2 circumstance bonus to AC against it.',
    ],
    'you-re-next-swashbuckler' => [
      'actions' => [
        [
          'id' => 'you-re-next-swashbuckler',
          'name' => 'You\'re Next',
          'action_cost' => 'reaction',
          'trigger' => 'you_reduce_enemy_to_0_hp',
          'activity' => 'demoralize',
          'skill' => 'Intimidation',
          'check_bonus' => 2,
          'bonus_type' => 'circumstance',
          'description' => 'Trigger: you reduce an enemy to 0 Hit Points. Demoralize another creature with a +2 circumstance bonus.',
        ],
      ],
      'note' => 'You\'re Next: Trigger: you reduce an enemy to 0 Hit Points. Demoralize another creature with a +2 circumstance bonus.',
    ],
    'buckler-expertise' => [
      'override' => [
        'modifies' => 'raise-a-shield',
        'shield' => 'buckler',
        'ac_bonus' => 2,
      ],
      'note' => 'Buckler Expertise: When you Raise a Shield with a buckler, its circumstance bonus to AC is +2 instead of +1.',
    ],
    'disarming-flair' => [
      'override' => [
        'modifies' => 'disarm',
        'success_duration' => 'end_of_your_next_turn',
        'target_can_interact_to_end' => TRUE,
        'grants_panache_for_style' => 'gymnast',
      ],
      'note' => 'Disarming Flair: When you succeed at an Athletics check to Disarm, the resulting bonus and penalty last until the end of your next turn instead of the start of the target\'s next turn.',
    ],
    'dueling-parry-swashbuckler' => [
      'actions' => [
        [
          'id' => 'dueling-parry-swashbuckler',
          'name' => 'Dueling Parry',
          'action_cost' => 1,
          'requirements' => [
            'single_one_handed_melee_weapon' => TRUE,
            'other_hand_free' => TRUE,
          ],
          'activity' => 'active_defense',
          'defense_bonus' => 2,
          'defense_bonus_type' => 'circumstance',
          'bonus_type' => 'circumstance',
          'ac_bonus' => 2,
          'duration' => 'until_start_of_next_turn',
          'description' => 'Gain a +2 circumstance bonus to AC until the start of your next turn while wielding one one-handed melee weapon with a free hand.',
        ],
      ],
      'note' => 'Dueling Parry: Gain a +2 circumstance bonus to AC until the start of your next turn while wielding one one-handed melee weapon with a free hand.',
    ],
    'goading-feint' => [
      'override' => [
        'modifies' => 'feint',
        'optional' => TRUE,
        'success' => [
          'target_attack_penalty_against_you' => 2,
          'applies_to' => 'next_attack',
        ],
        'critical_success' => [
          'target_attack_penalty_against_you' => 2,
          'applies_to' => 'all_attacks',
        ],
        'duration' => 'end_of_target_next_turn',
        'bonus_type' => 'circumstance',
      ],
      'note' => 'Goading Feint: When you Feint, you can replace the normal results.',
    ],
    'one-for-all' => [
      'actions' => [
        [
          'id' => 'one-for-all',
          'name' => 'One for All',
          'action_cost' => 1,
          'activity' => 'prepare_aid',
          'range_feet' => 30,
          'aid_skill' => 'Diplomacy',
          'grants_panache_for_style' => 'wit',
          'panache_dc' => 'very_hard_for_level',
          'description' => 'Prepare to Aid an ally within 30 feet; you can roll Diplomacy for that Aid.',
        ],
      ],
      'note' => 'One for All: Prepare to Aid an ally within 30 feet; you can roll Diplomacy for that Aid.',
    ],
    'blast-lock' => [
      'actions' => [
        [
          'id' => 'blast-lock',
          'name' => 'Blast Lock',
          'action_cost' => 1,
          'activity' => 'attack_vs_lock_dc',
          'requirements' => [
            'loaded_firearm' => TRUE,
          ],
          'range_feet' => 10,
          'outcomes' => [
            'critical_success' => [
              'lock_successes' => 2,
            ],
            'success' => [
              'lock_successes' => 1,
            ],
            'failure' => [
              'future_attempt_penalty' => 2,
            ],
            'critical_failure' => [
              'future_attempt_penalty' => 4,
            ],
          ],
          'description' => 'Shoot a lock within 10 feet: attack roll against the Pick a Lock DC.',
        ],
      ],
      'note' => 'Blast Lock: Shoot a lock within 10 feet: attack roll against the Pick a Lock DC.',
    ],
    'cover-fire' => [
      'actions' => [
        [
          'id' => 'cover-fire',
          'name' => 'Cover Fire',
          'action_cost' => 1,
          'activity' => 'ranged_strike',
          'frequency' => 'once_per_round',
          'requirements' => [
            'loaded_firearm_or_crossbow' => TRUE,
          ],
          'target_ducks' => [
            'ac_bonus' => 2,
            'ac_bonus_with_cover' => 4,
            'ranged_attack_penalty' => 2,
            'penalty_duration' => 'end_of_target_next_turn',
          ],
          'target_stands' => [
            'attack_bonus' => 1,
          ],
          'bonus_type' => 'circumstance',
          'description' => 'Firearm or crossbow Strike; the target ducks (+2 AC, or +4 with cover, then -2 to ranged attacks) or you gain +1 to hit.',
        ],
      ],
      'note' => 'Cover Fire: Firearm or crossbow Strike; the target ducks (+2 AC, or +4 with cover, then -2 to ranged attacks) or you gain +1 to hit.',
    ],
    'crossbow-crack-shot' => [
      'override' => [
        'trigger' => 'first_crossbow_reload_each_round',
        'next_strike_range_increment_bonus_feet' => 10,
        'next_strike_precision_damage_per_die' => 1,
        'backstabber_flat_footed_precision_damage_per_die' => 2,
      ],
      'note' => 'Crossbow Crack Shot: The first time each round you Interact to reload a crossbow you wield, your next Strike with it gains 10 feet of range increment and deals 1 extra precision damage per weapon damage die.',
    ],
    'dual-weapon-reload-gunslinger' => [
      'flags' => [
        'reload_one_handed_ranged_without_free_hand_when_dual_wielding' => TRUE,
      ],
      'note' => 'Dual-Weapon Reload: While you wield two one-handed weapons, one in each hand, you do not need a free hand to reload a one-handed ranged weapon you are wielding.',
    ],
    'hit-the-dirt' => [
      'actions' => [
        [
          'id' => 'hit-the-dirt',
          'name' => 'Hit the Dirt!',
          'action_cost' => 'reaction',
          'trigger' => 'creature_attempts_ranged_strike_against_you',
          'requirements' => [
            'can_see_attacker' => TRUE,
          ],
          'activity' => 'leap',
          'bonus_type' => 'circumstance',
          'ac_bonus' => 2,
          'duration' => 'triggering_attack_only',
          'self_condition_after' => 'prone',
          'description' => 'Trigger: a visible creature makes a ranged Strike against you. Leap, gain +2 circumstance AC against it, and land prone.',
        ],
      ],
      'note' => 'Hit the Dirt!: Trigger: a visible creature makes a ranged Strike against you. Leap, gain +2 circumstance AC against it, and land prone.',
    ],
    'munitions-crafter' => [
      'skills' => ['Crafting'],
      'override' => [
        'grants_feat' => 'alchemical-crafting',
        'bonus_formulas' => 4,
        'bonus_formula_level' => 1,
        'infused_reagents_per_day' => 'level',
        'advanced_alchemy_level' => 1,
        'reagents_limited_to' => ['bomb', 'alchemical_ammunition'],
        'level_0_ammunition_per_batch' => 10,
      ],
      'note' => 'Munitions Crafter: You are trained in Crafting and gain Alchemical Crafting with four additional 1st-level alchemical formulas.',
    ],
    'sword-and-pistol' => [
      'override' => [
        'ranged_hit_in_reach' => [
          'target_flat_footed_to_next_one_handed_melee_attack' => TRUE,
        ],
        'melee_hit' => [
          'next_one_handed_ranged_strike_does_not_trigger_ranged_reactions' => TRUE,
        ],
        'duration' => 'end_of_your_next_turn',
      ],
      'note' => 'Sword and Pistol: When you hit an enemy within your reach with a one-handed firearm or crossbow, it is flat-footed against your next melee attack with a one-handed melee weapon.',
    ],
    'built-in-tools' => [
      'override' => [
        'innovation_tool_sets' => 2,
        'innovation_tool_bulk_limit' => 2,
        'tools_count_as_worn' => TRUE,
      ],
      'note' => 'Built-In Tools: Up to two sets of tools you own, totaling 2 Bulk or less, become part of your innovation without adding to its Bulk.',
    ],
    'explosive-leap' => [
      'actions' => [
        [
          'id' => 'explosive-leap',
          'name' => 'Explosive Leap',
          'action_cost' => 1,
          'activity' => 'jump',
          'unstable' => TRUE,
          'distance_feet' => 30,
          'must_land_on_solid_ground' => TRUE,
          'description' => 'Unstable: jump up to 30 feet in any direction.',
        ],
      ],
      'note' => 'Explosive Leap: Unstable: jump up to 30 feet in any direction.',
    ],
    'haphazard-repair' => [
      'actions' => [
        [
          'id' => 'haphazard-repair',
          'name' => 'Haphazard Repair',
          'action_cost' => 1,
          'activity' => 'repair',
          'unstable' => TRUE,
          'target' => 'innovation',
          'requirements' => [
            'adjacent_to_innovation' => TRUE,
            'repair_kit' => TRUE,
          ],
          'description' => 'Unstable: Repair your innovation in a single action.',
        ],
      ],
      'note' => 'Haphazard Repair: Unstable: Repair your innovation in a single action.',
    ],
    'tamper' => [
      'actions' => [
        [
          'id' => 'tamper',
          'name' => 'Tamper',
          'action_cost' => 1,
          'activity' => 'skill_check',
          'skill' => 'Crafting',
          'against' => 'reflex_dc',
          'requirements' => [
            'free_hand' => TRUE,
            'target_in_reach' => TRUE,
          ],
          'weapon_effect' => [
            'attack_penalty' => 2,
            'damage_penalty' => 2,
          ],
          'armor_effect' => [
            'condition' => 'flat-footed',
            'speed_penalty_feet' => 10,
          ],
          'outcomes' => [
            'critical_success' => [
              'duration' => 'until_target_interacts',
            ],
            'success' => [
              'duration' => 'start_of_your_next_turn',
            ],
            'critical_failure' => [
              'self_fire_damage' => 'level',
            ],
          ],
          'description' => 'Crafting against Reflex DC to hinder an adjacent enemy\'s weapon or armor.',
        ],
      ],
      'note' => 'Tamper: Crafting against Reflex DC to hinder an adjacent enemy\'s weapon or armor.',
    ],
    'reach-spell-oracle' => [
      'metamagic' => [
        [
          'id' => 'reach-spell-oracle',
          'name' => 'Reach Spell',
          'description' => 'Increase the range of your next spell by 30 feet, or change touch range to 30 feet.',
          'range_bonus_feet' => 30,
          'touch_range_to_feet' => 30,
          'applies_to_next_spell_only' => TRUE,
        ],
      ],
      'actions' => [
        [
          'id' => 'reach-spell-oracle',
          'name' => 'Reach Spell',
          'action_cost' => 1,
          'activity' => 'metamagic',
          'applies_to_next_spell_only' => TRUE,
          'description' => 'Metamagic: increase the range of your next spell by 30 feet, or extend touch range to 30 feet.',
        ],
      ],
      'note' => 'Reach Spell: extend the range of your next spell by 30 feet.',
    ],
    'widen-spell-oracle' => [
      'metamagic' => [
        [
          'id' => 'widen-spell-oracle',
          'name' => 'Widen Spell',
          'description' => 'Increase the area of your next qualifying burst, cone, or line spell.',
          'eligible_shapes' => ['burst', 'cone', 'line'],
          'applies_to_next_spell_only' => TRUE,
          'excludes_duration_spells' => TRUE,
          'burst_minimum_radius_feet' => 10,
          'burst_radius_bonus_feet' => 5,
          'short_cone_or_line_threshold_feet' => 15,
          'short_cone_or_line_bonus_feet' => 5,
          'long_cone_or_line_bonus_feet' => 10,
        ],
      ],
      'actions' => [
        [
          'id' => 'widen-spell-oracle',
          'name' => 'Widen Spell',
          'action_cost' => 1,
          'activity' => 'metamagic',
          'applies_to_next_spell_only' => TRUE,
          'description' => 'Metamagic: widen the area of your next qualifying burst, cone, or line spell.',
        ],
      ],
      'note' => 'Widen Spell: enlarge the area of your next burst, cone, or line spell.',
    ],
    'glean-lore' => [
      'actions' => [
        [
          'id' => 'glean-lore',
          'name' => 'Glean Lore',
          'action_cost' => 1,
          'activity' => 'recall_knowledge',
          'skill' => 'Religion',
          'secret' => TRUE,
          'outcomes' => [
            'critical_success' => 'correct',
            'success' => 'correct_and_erroneous',
            'failure' => 'erroneous',
            'critical_failure' => 'two_erroneous',
          ],
          'description' => 'Secret Religion check to draw lore or a clue from the divine.',
        ],
      ],
      'note' => 'Glean Lore: Secret Religion check to draw lore or a clue from the divine.',
    ],
    'cackle' => [
      'actions' => [
        [
          'id' => 'cackle',
          'name' => 'Cackle',
          'action_cost' => 'free',
          'activity' => 'sustain_a_spell',
          'focus_spell' => TRUE,
          'focus_cost' => 1,
          'spell_id' => 'cackle',
          'description' => 'Hex (1 Focus Point): Sustain one of your active spells.',
        ],
      ],
      'override' => [
        'grants_focus_spell' => 'cackle',
        'focus_pool_points' => 1,
      ],
      'note' => 'Cackle: Hex (1 Focus Point): Sustain one of your active spells.',
    ],
    'cauldron' => [
      'override' => [
        'can_craft' => ['oil', 'potion'],
        'bonus_formulas' => 4,
        'bonus_formula_level' => 1,
        'formula_every_levels' => 2,
        'formula_from_level' => 4,
        'familiar_can_store_formulas' => TRUE,
        'oil_potion_batch_size' => 6,
      ],
      'note' => 'Cauldron: You can Craft oils and potions and learn the formulas for four common 1st-level oils or potions.',
    ],
    'counterspell-witch' => [
      'actions' => [
        [
          'id' => 'counterspell-witch',
          'name' => 'Counterspell',
          'action_cost' => 'reaction',
          'trigger' => 'creature_casts_spell_you_have_prepared',
          'requirements' => [
            'can_see_spell_manifestations' => TRUE,
            'prepared_same_spell' => TRUE,
          ],
          'expends_prepared_spell_slot' => TRUE,
          'effect' => 'attempt_counteract',
          'description' => 'Trigger: a creature casts a spell you have prepared. Expend your preparation of it and attempt to counteract.',
        ],
      ],
      'note' => 'Counterspell: Trigger: a creature casts a spell you have prepared. Expend your preparation of it and attempt to counteract.',
    ],
    'reach-spell-witch' => [
      'metamagic' => [
        [
          'id' => 'reach-spell-witch',
          'name' => 'Reach Spell',
          'description' => 'Increase the range of your next spell by 30 feet, or change touch range to 30 feet.',
          'range_bonus_feet' => 30,
          'touch_range_to_feet' => 30,
          'applies_to_next_spell_only' => TRUE,
        ],
      ],
      'actions' => [
        [
          'id' => 'reach-spell-witch',
          'name' => 'Reach Spell',
          'action_cost' => 1,
          'activity' => 'metamagic',
          'applies_to_next_spell_only' => TRUE,
          'description' => 'Metamagic: increase the range of your next spell by 30 feet, or extend touch range to 30 feet.',
        ],
      ],
      'note' => 'Reach Spell: extend the range of your next spell by 30 feet.',
    ],
    'widen-spell-witch' => [
      'metamagic' => [
        [
          'id' => 'widen-spell-witch',
          'name' => 'Widen Spell',
          'description' => 'Increase the area of your next qualifying burst, cone, or line spell.',
          'eligible_shapes' => ['burst', 'cone', 'line'],
          'applies_to_next_spell_only' => TRUE,
          'excludes_duration_spells' => TRUE,
          'burst_minimum_radius_feet' => 10,
          'burst_radius_bonus_feet' => 5,
          'short_cone_or_line_threshold_feet' => 15,
          'short_cone_or_line_bonus_feet' => 5,
          'long_cone_or_line_bonus_feet' => 10,
        ],
      ],
      'actions' => [
        [
          'id' => 'widen-spell-witch',
          'name' => 'Widen Spell',
          'action_cost' => 1,
          'activity' => 'metamagic',
          'applies_to_next_spell_only' => TRUE,
          'description' => 'Metamagic: widen the area of your next qualifying burst, cone, or line spell.',
        ],
      ],
      'note' => 'Widen Spell: enlarge the area of your next burst, cone, or line spell.',
    ],
    'raise-a-tome' => [
      'actions' => [
        [
          'id' => 'raise-a-tome',
          'name' => 'Raise a Tome',
          'action_cost' => 1,
          'activity' => 'active_defense',
          'defense_bonus' => 2,
          'defense_bonus_type' => 'circumstance',
          'requirements' => [
            'holding_book' => TRUE,
          ],
          'bonus_type' => 'circumstance',
          'ac_bonus' => 2,
          'recall_knowledge_identify_bonus' => 1,
          'duration' => 'until_start_of_next_turn',
          'counts_as_raised_shield' => TRUE,
          'shield_block_statistics' => [
            'hardness' => 3,
            'hp' => 12,
            'broken_threshold' => 6,
          ],
          'description' => 'Raise a held book: +2 circumstance AC and +1 to identify creatures until the start of your next turn.',
        ],
      ],
      'note' => 'Raise a Tome: Raise a held book: +2 circumstance AC and +1 to identify creatures until the start of your next turn.',
    ],
    'arcane-fists' => [
      'override' => [
        'fist_damage_die' => '1d6',
        'unarmed_attacks_trait' => 'arcane',
        'unarmed_attacks_magical' => TRUE,
        'brawling_critical_specialization_from_level' => 5,
        'critical_specialization_dc' => 'spell_dc',
      ],
      'flags' => [
        'lethal_unarmed_without_penalty' => TRUE,
      ],
      'note' => 'Arcane Fists: Your fist deals 1d6 damage instead of 1d4, and you take no penalty for making lethal attacks with unarmed attacks.',
    ],
    'expanded-senses' => [
      'override' => [
        'eidolon_senses' => [
          [
            'id' => 'low-light-vision',
          ],
          [
            'id' => 'darkvision',
          ],
          [
            'id' => 'scent',
            'acuity' => 'imprecise',
            'range_feet' => 30,
          ],
        ],
      ],
      'note' => 'Expanded Senses: Your eidolon gains low-light vision, darkvision, and scent as an imprecise sense out to 30 feet.',
    ],
    'extend-boost' => [
      'actions' => [
        [
          'id' => 'extend-boost',
          'name' => 'Extend Boost',
          'action_cost' => 1,
          'activity' => 'metamagic',
          'focus_spell' => TRUE,
          'focus_cost' => 1,
          'spell_id' => 'extend-boost',
          'applies_to' => ['boost-eidolon', 'reinforce-eidolon'],
          'description' => 'Link spell (1 Focus Point): lengthen your next boost eidolon or reinforce eidolon.',
        ],
      ],
      'override' => [
        'grants_focus_spell' => 'extend-boost',
        'focus_pool_points' => 1,
      ],
      'note' => 'Extend Boost: Link spell (1 Focus Point): lengthen your next boost eidolon or reinforce eidolon.',
    ],
    'unfetter-eidolon' => [
      'actions' => [
        [
          'id' => 'unfetter-eidolon',
          'name' => 'Unfetter Eidolon',
          'action_cost' => 1,
          'activity' => 'focus_spell',
          'focus_spell' => TRUE,
          'focus_cost' => 1,
          'spell_id' => 'unfetter-eidolon',
          'removes_eidolon_distance_limit' => TRUE,
          'duration' => '1_minute',
          'description' => 'Link spell (1 Focus Point): your eidolon can travel beyond its usual distance from you.',
        ],
      ],
      'override' => [
        'grants_focus_spell' => 'unfetter-eidolon',
        'focus_pool_points' => 1,
      ],
      'note' => 'Unfetter Eidolon: Link spell (1 Focus Point): your eidolon can travel beyond its usual distance from you.',
    ],
    'meld-into-eidolon' => [
      'actions' => [
        [
          'id' => 'meld-into-eidolon',
          'name' => 'Meld into Eidolon',
          'action_cost' => 3,
          'activity' => 'manifest_eidolon',
          'melded' => TRUE,
          'summoner_cannot_act' => TRUE,
          'summoner_cannot_be_targeted' => TRUE,
          'on_zero_hp' => 'unmanifest_summoner_unconscious_dying',
          'description' => 'Manifest your eidolon by merging with it; you act only through it.',
        ],
      ],
      'note' => 'Meld into Eidolon: Manifest your eidolon by merging with it; you act only through it.',
    ],
    'channel-smite' => [
      'flags' => ['channel_smite_available' => TRUE],
      'actions' => [[
        'id' => 'channel-smite',
        'name' => 'Channel Smite',
        'action_cost' => 2,
        'activity' => 'melee_strike_plus_divine_font',
        'requires_hit' => TRUE,
        'expends_resource' => 'divine_font_slot',
        'spell_damage_applies_without_spell_attack_roll' => TRUE,
        'use_higher_of_weapon_or_spell_dc' => TRUE,
        'traits' => ['Divine', 'Cleric'],
      ]],
    ],
    'raise-symbol' => [
      'actions' => [[
        'id' => 'raise-symbol',
        'name' => 'Raise Symbol',
        'action_cost' => 1,
        'activity' => 'raise_religious_symbol',
        'duration' => ['type' => 'turns', 'remaining' => 1],
        'stats' => ['spell_attack', 'save_vs_opposed_alignment'],
        'value' => 2,
        'modifier_type' => 'circumstance',
        'spell_attack_roll_bonus' => 2,
        'spell_attack_roll_bonus_type' => 'circumstance',
        'save_bonus_against_opposed_alignment_spells' => 2,
        'save_bonus_type' => 'circumstance',
      ]],
    ],
    'align-armament' => [
      'actions' => [[
        'id' => 'align-armament',
        'name' => 'Align Armament',
        'action_cost' => 1,
        'activity' => 'imbue_weapon_alignment',
        'duration' => '1_minute',
        'stats' => ['damage'],
        'value' => '1d6_alignment_damage',
        'modifier_type' => 'untyped',
        'extra_damage' => '1d6',
      ]],
    ],
  ];

}
