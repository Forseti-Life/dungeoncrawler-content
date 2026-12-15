<?php

namespace Drupal\dungeoncrawler_content\Service;

use Drupal\Core\Database\Connection;

/**
 * Resolves PF2e animal companions as owner-linked NPC-style records.
 *
 * Companion ownership and selections are stored on the owning character's
 * library character_data, while the resolved runtime shape is exposed in the
 * same style as other NPC/ally payloads.
 */
class AnimalCompanionService {

  /**
   * PF2e Animal catalog (CRB Table 6-17).
   * Each entry has price_cp, rental_per_day_cp, and combat_trained flag.
   */
  public const ANIMAL_CATALOG = [
    'cat' => [
      'id'               => 'cat',
      'name'             => 'Cat',
      'price_cp'         => 100,    // 1 gp
      'rental_per_day_cp' => 10,   // 1 sp/day
      'combat_trained'   => FALSE,
    ],
    'dog' => [
      'id'               => 'dog',
      'name'             => 'Dog',
      'price_cp'         => 200,    // 2 gp
      'rental_per_day_cp' => 20,   // 2 sp/day
      'combat_trained'   => FALSE,
    ],
    'guard-dog' => [
      'id'               => 'guard-dog',
      'name'             => 'Guard Dog',
      'price_cp'         => 300,    // 3 gp
      'rental_per_day_cp' => 30,   // 3 sp/day
      'combat_trained'   => TRUE,
    ],
    'horse' => [
      'id'               => 'horse',
      'name'             => 'Horse',
      'price_cp'         => 2000,   // 20 gp
      'rental_per_day_cp' => 50,   // 5 sp/day
      'combat_trained'   => FALSE,
    ],
    'warhorse' => [
      'id'               => 'warhorse',
      'name'             => 'Warhorse',
      'price_cp'         => 7500,   // 75 gp
      'rental_per_day_cp' => 100,  // 1 gp/day
      'combat_trained'   => TRUE,
    ],
    'pony' => [
      'id'               => 'pony',
      'name'             => 'Pony',
      'price_cp'         => 200,    // 2 gp
      'rental_per_day_cp' => 20,   // 2 sp/day
      'combat_trained'   => FALSE,
    ],
    'riding-pony' => [
      'id'               => 'riding-pony',
      'name'             => 'Riding Pony',
      'price_cp'         => 400,    // 4 gp
      'rental_per_day_cp' => 40,   // 4 sp/day
      'combat_trained'   => FALSE,
    ],
    'mule' => [
      'id'               => 'mule',
      'name'             => 'Mule',
      'price_cp'         => 800,    // 8 gp
      'rental_per_day_cp' => 30,   // 3 sp/day
      'combat_trained'   => FALSE,
    ],
    'camel' => [
      'id'               => 'camel',
      'name'             => 'Camel',
      'price_cp'         => 3000,   // 30 gp
      'rental_per_day_cp' => 60,   // 6 sp/day
      'combat_trained'   => FALSE,
    ],
    'ox' => [
      'id'               => 'ox',
      'name'             => 'Ox',
      'price_cp'         => 1500,   // 15 gp
      'rental_per_day_cp' => 40,   // 4 sp/day
      'combat_trained'   => FALSE,
    ],
  ];

  /**
   * Non-combat-trained animal combat panic conditions (CRB Chapter 6).
   * Applied on combat_start when combat_trained = false.
   */
  public const ANIMAL_COMBAT_PANIC = [
    'condition'  => 'frightened',
    'value'      => 4,
    'fleeing'    => TRUE,
    'note'       => 'Non-combat-trained animals panic when combat begins (CRB p. 481).',
  ];

  /**
   * PF2e Animal Companions — species data, advancement tables, and command rules.
   *
   * Sources: CRB Chapter 3 (Animal Companion rules), p.214.
   *
   * Structure:
   *   ANIMAL_COMPANIONS['species'] — keyed by species id; each entry has:
   *     id, name, size, speed, senses, hp_per_level, ac, saves, attacks[], traits[]
   *   ANIMAL_COMPANIONS['advancement'] — young/mature/nimble/savage stat changes
   *   ANIMAL_COMPANIONS['command_rules'] — Command an Animal action rules
   *
   * Classes that grant animal companions: Ranger (L1), Druid (Order of the Animal),
   * Beastmaster Archetype.
   */
  public const ANIMAL_COMPANIONS = [

    // ── Command an Animal Rules ───────────────────────────────────────────────
    'command_rules' => [
      'action'          => 'Command an Animal',
      'action_cost'     => 1,
      'check'           => 'Nature',
      'dc_formula'      => 'DC 15, or the creature\'s Will DC if higher',
      'success_effect'  => 'Companion takes 2 actions on its turn.',
      'no_command_effect' => 'If Command an Animal is not used, the companion repeats the same Stride and/or Strike actions it took on its last turn.',
      'traits'          => ['Auditory', 'Concentrate'],
    ],

    // ── Advancement Levels ─────────────────────────────────────────────────────
    'advancement' => [
      'young' => [
        'label'       => 'Young',
        'description' => 'Starting level for all animal companions. Uses base species stats.',
        'hp_bonus'    => 0,
        'ac_bonus'    => 0,
        'attack_mod_bonus' => 0,
        'damage_bonus'     => 0,
        'save_bonus'       => 0,
      ],
      'mature' => [
        'label'       => 'Mature',
        'description' => 'Unlocked by class feature (Ranger L4 Animal Companion advancement, Druid L6, etc.).',
        'hp_bonus'    => 20,
        'ac_bonus'    => 2,
        'attack_mod_bonus' => 2,
        'damage_bonus'     => 2,
        'save_bonus'       => 2,
        'size_increase'    => TRUE,
        'size_increase_note' => 'Companion grows one size category (Tiny→Small, Small→Medium, Medium→Large, etc.).',
        'new_action' => [
          'id'          => 'companion-action',
          'name'        => 'Companion Action',
          'description' => 'Mature companions gain a special action unique to their species (e.g., Support benefit).',
        ],
      ],
      'nimble' => [
        'label'       => 'Nimble',
        'parent'      => 'mature',
        'description' => 'Specialization option at Mature level. Emphasizes speed and agility.',
        'hp_bonus'    => 30,
        'ac_bonus'    => 4,
        'attack_mod_bonus' => 2,
        'damage_bonus'     => 2,
        'save_bonus'       => 2,
        'speed_bonus'      => 10,
        'evasion'          => TRUE,
      ],
      'savage' => [
        'label'       => 'Savage',
        'parent'      => 'mature',
        'description' => 'Specialization option at Mature level. Emphasizes raw damage and ferocity.',
        'hp_bonus'    => 30,
        'ac_bonus'    => 2,
        'attack_mod_bonus' => 4,
        'damage_bonus'     => 6,
        'save_bonus'       => 2,
        'additional_attack' => TRUE,
        'additional_attack_note' => 'Savage companions gain one additional natural attack entry.',
      ],
    ],

    // ── Death / Unconscious Rules ──────────────────────────────────────────────
    'death_rules' => [
      'at_0_hp'         => 'Companion falls unconscious; does not die permanently.',
      'permanent_death'  => 'Companion dies permanently only if the character decides to let it die, or recovery checks fail over multiple days.',
      'recovery_note'    => 'Standard recovery checks apply while companion is unconscious. Character may attempt Medicine checks to stabilize.',
    ],

    // ── Species ───────────────────────────────────────────────────────────────
    'species' => [

      'bear' => [
        'id'    => 'bear',
        'name'  => 'Bear',
        'size'  => 'Medium',
        'speed' => ['walk' => 35],
        'senses' => ['low_light_vision', 'scent_30ft'],
        'hp_per_level'  => 8,
        'base_ac'       => 14,
        'base_saves'    => ['fortitude' => 6, 'reflex' => 4, 'will' => 2],
        'attacks' => [
          ['id' => 'jaws', 'name' => 'Jaws', 'type' => 'melee', 'damage' => '1d8', 'damage_type' => 'piercing', 'traits' => []],
          ['id' => 'claw', 'name' => 'Claw', 'type' => 'melee', 'damage' => '1d6', 'damage_type' => 'slashing', 'traits' => ['agile']],
        ],
        'traits' => ['Animal'],
        'support_benefit' => 'Bear your weight: until end of turn, the bear\'s Strikes deal an extra 1d8 bludgeoning damage against the target.',
      ],

      'bird' => [
        'id'    => 'bird',
        'name'  => 'Bird (Eagle/Hawk/Raven)',
        'size'  => 'Small',
        'speed' => ['walk' => 10, 'fly' => 40],
        'senses' => ['low_light_vision', 'vision_precise'],
        'hp_per_level'  => 4,
        'base_ac'       => 15,
        'base_saves'    => ['fortitude' => 4, 'reflex' => 7, 'will' => 4],
        'attacks' => [
          ['id' => 'talon', 'name' => 'Talon', 'type' => 'melee', 'damage' => '1d4', 'damage_type' => 'piercing', 'traits' => ['agile', 'finesse']],
          ['id' => 'beak', 'name' => 'Beak', 'type' => 'melee', 'damage' => '1d6', 'damage_type' => 'piercing', 'traits' => ['finesse']],
        ],
        'traits' => ['Animal'],
        'aerial_movement' => TRUE,
        'aerial_movement_note' => 'Aerial movement rules (elevation, plunging strike) apply when Bird uses fly speed in combat.',
        'support_benefit' => 'Distract prey: until end of turn, the target is flat-footed against the character\'s Strikes.',
      ],

      'cat' => [
        'id'    => 'cat',
        'name'  => 'Cat (Cheetah/Leopard/Lion)',
        'size'  => 'Small',
        'speed' => ['walk' => 40],
        'senses' => ['low_light_vision', 'scent_30ft'],
        'hp_per_level'  => 6,
        'base_ac'       => 14,
        'base_saves'    => ['fortitude' => 5, 'reflex' => 7, 'will' => 3],
        'attacks' => [
          ['id' => 'jaws', 'name' => 'Jaws', 'type' => 'melee', 'damage' => '1d6', 'damage_type' => 'piercing', 'traits' => ['finesse']],
          ['id' => 'claw', 'name' => 'Claw', 'type' => 'melee', 'damage' => '1d4', 'damage_type' => 'slashing', 'traits' => ['agile', 'finesse']],
        ],
        'traits' => ['Animal'],
        'support_benefit' => 'Pounce attack: if the character\'s Strike hits a target the cat has set up (flanking or charged), deal +1d4 precision damage until end of turn.',
      ],

      'wolf' => [
        'id'    => 'wolf',
        'name'  => 'Wolf',
        'size'  => 'Medium',
        'speed' => ['walk' => 35],
        'senses' => ['low_light_vision', 'scent_30ft'],
        'hp_per_level'  => 6,
        'base_ac'       => 14,
        'base_saves'    => ['fortitude' => 5, 'reflex' => 6, 'will' => 3],
        'attacks' => [
          ['id' => 'jaws', 'name' => 'Jaws', 'type' => 'melee', 'damage' => '1d8', 'damage_type' => 'piercing', 'traits' => ['trip']],
        ],
        'traits' => ['Animal'],
        'support_benefit' => 'Hamstring: if wolf\'s owner makes a Strike against the target this turn, the target is flat-footed and takes –10 foot penalty to all Speeds until start of its next turn.',
      ],

      'horse' => [
        'id'    => 'horse',
        'name'  => 'Horse',
        'size'  => 'Large',
        'speed' => ['walk' => 40],
        'senses' => ['low_light_vision', 'scent_30ft'],
        'hp_per_level'  => 8,
        'base_ac'       => 13,
        'base_saves'    => ['fortitude' => 6, 'reflex' => 5, 'will' => 3],
        'attacks' => [
          ['id' => 'hoof', 'name' => 'Hoof', 'type' => 'melee', 'damage' => '1d8', 'damage_type' => 'bludgeoning', 'traits' => []],
        ],
        'traits' => ['Animal'],
        'support_benefit' => 'Gallop: character may use Stride as a free action (once per turn) while mounted on the horse.',
      ],

      'snake' => [
        'id'    => 'snake',
        'name'  => 'Snake',
        'size'  => 'Medium',
        'speed' => ['walk' => 20, 'swim' => 20],
        'senses' => ['low_light_vision', 'scent_30ft', 'tremorsense_5ft'],
        'hp_per_level'  => 6,
        'base_ac'       => 14,
        'base_saves'    => ['fortitude' => 4, 'reflex' => 7, 'will' => 2],
        'attacks' => [
          ['id' => 'fangs', 'name' => 'Fangs', 'type' => 'melee', 'damage' => '1d6', 'damage_type' => 'piercing',
            'traits' => ['finesse'],
            'special' => 'On a critical hit, the target is poisoned (DC 14 Fortitude; 1d4 poison on failure, sickened 1 on crit fail).'],
        ],
        'traits' => ['Animal'],
        'support_benefit' => 'Constrict: if the snake\'s owner Grapples the target, the snake\'s Strikes deal an extra 1d6 bludgeoning damage until the end of the turn.',
      ],

      'ape' => [
        'id'    => 'ape',
        'name'  => 'Ape',
        'size'  => 'Large',
        'speed' => ['walk' => 25, 'climb' => 20],
        'senses' => ['low_light_vision'],
        'hp_per_level'  => 8,
        'base_ac'       => 13,
        'base_saves'    => ['fortitude' => 6, 'reflex' => 5, 'will' => 3],
        'attacks' => [
          ['id' => 'fist', 'name' => 'Fist', 'type' => 'melee', 'damage' => '1d6', 'damage_type' => 'bludgeoning',
            'traits' => ['agile', 'grapple']],
        ],
        'traits' => ['Animal'],
        'support_benefit' => 'Powerful throw: if the ape Grapples a target, the character gains a +2 circumstance bonus to attack rolls against that target until end of turn.',
      ],

      'crocodile' => [
        'id'    => 'crocodile',
        'name'  => 'Crocodile',
        'size'  => 'Medium',
        'speed' => ['walk' => 15, 'swim' => 25],
        'senses' => ['low_light_vision', 'scent_30ft'],
        'hp_per_level'  => 8,
        'base_ac'       => 15,
        'base_saves'    => ['fortitude' => 6, 'reflex' => 4, 'will' => 2],
        'attacks' => [
          ['id' => 'jaws', 'name' => 'Jaws', 'type' => 'melee', 'damage' => '1d10', 'damage_type' => 'piercing',
            'traits' => ['grab']],
        ],
        'traits' => ['Animal', 'Amphibious'],
        'support_benefit' => 'Death roll: if the crocodile has the target grabbed, the target takes 1d6 persistent bleed damage (DC 14 Reflex to negate) until end of turn.',
      ],

      'deer' => [
        'id'    => 'deer',
        'name'  => 'Deer (Elk)',
        'size'  => 'Large',
        'speed' => ['walk' => 50],
        'senses' => ['low_light_vision', 'scent_30ft'],
        'hp_per_level'  => 6,
        'base_ac'       => 13,
        'base_saves'    => ['fortitude' => 5, 'reflex' => 7, 'will' => 3],
        'attacks' => [
          ['id' => 'antler', 'name' => 'Antler', 'type' => 'melee', 'damage' => '1d8', 'damage_type' => 'piercing',
            'traits' => ['shove']],
          ['id' => 'hoof', 'name' => 'Hoof', 'type' => 'melee', 'damage' => '1d6', 'damage_type' => 'bludgeoning',
            'traits' => ['agile']],
        ],
        'traits' => ['Animal'],
        'mount_capable' => TRUE,
        'support_benefit' => 'Trample: if the deer Strides through a foe\'s space, that foe takes the deer\'s hoof Strike damage (no attack roll; DC 14 Reflex to halve).',
      ],

      'dog' => [
        'id'    => 'dog',
        'name'  => 'Dog',
        'size'  => 'Small',
        'speed' => ['walk' => 35],
        'senses' => ['low_light_vision', 'scent_30ft'],
        'hp_per_level'  => 6,
        'base_ac'       => 14,
        'base_saves'    => ['fortitude' => 5, 'reflex' => 7, 'will' => 3],
        'attacks' => [
          ['id' => 'jaws', 'name' => 'Jaws', 'type' => 'melee', 'damage' => '1d6', 'damage_type' => 'piercing',
            'traits' => ['trip']],
        ],
        'traits' => ['Animal'],
        'support_benefit' => 'Aid hunt: if the dog\'s owner is flanking the target with the dog, the target is flat-footed against all Strikes until end of turn.',
      ],

      'frog' => [
        'id'    => 'frog',
        'name'  => 'Frog',
        'size'  => 'Small',
        'speed' => ['walk' => 20, 'swim' => 25],
        'senses' => ['low_light_vision', 'scent_30ft'],
        'hp_per_level'  => 6,
        'base_ac'       => 13,
        'base_saves'    => ['fortitude' => 4, 'reflex' => 7, 'will' => 4],
        'attacks' => [
          ['id' => 'tongue', 'name' => 'Tongue', 'type' => 'melee', 'damage' => '1d4', 'damage_type' => 'bludgeoning',
            'traits' => ['agile', 'reach_10ft'],
            'special' => 'On a hit, the target is pulled 5 feet toward the frog (Shove; no action required).'],
          ['id' => 'jaws', 'name' => 'Jaws', 'type' => 'melee', 'damage' => '1d6', 'damage_type' => 'bludgeoning',
            'traits' => ['grab']],
        ],
        'traits' => ['Animal', 'Amphibious'],
        'support_benefit' => 'Slippery skin: until end of turn, the target is flat-footed against the character\'s Strikes and takes a –10-foot penalty to Speed (slowed by slick secretions).',
      ],

    ],

    // ── Companion Specializations ──────────────────────────────────────────────
    // Unlocked by class feat (Specialized Companion for Druid L10, Rangers at L14).
    // A companion may have only one specialization.
    'specializations' => [

      'bully' => [
        'id'          => 'bully',
        'name'        => 'Bully',
        'description' => 'Your companion excels at forcing foes around the battlefield.',
        'attack_mod_bonus'  => 2,
        'damage_bonus'      => 4,
        'granted_actions'   => [
          ['id' => 'advanced-maneuver', 'name' => 'Advanced Maneuver',
           'description' => 'Companion can use Shove and Trip even without the relevant attack trait; gains +2 circumstance bonus to those Athletics checks.'],
        ],
      ],

      'defender' => [
        'id'          => 'defender',
        'name'        => 'Defender',
        'description' => 'Your companion shields allies and draws enemy attention.',
        'ac_bonus'          => 2,
        'save_bonus'        => 1,
        'granted_actions'   => [
          ['id' => 'guardian-stance', 'name' => 'Guardian Stance',
           'description' => 'Companion can use Raise a Shield (even without a shield) to grant adjacent allies +1 circumstance bonus to AC until start of companion\'s next turn.'],
        ],
      ],

      'racer' => [
        'id'          => 'racer',
        'name'        => 'Racer',
        'description' => 'Your companion moves with exceptional speed and agility.',
        'speed_bonus'       => 10,
        'save_bonus'        => 2,
        'granted_actions'   => [
          ['id' => 'swift-strides', 'name' => 'Swift Strides',
           'description' => 'Companion may Stride twice with a single action once per round.'],
        ],
      ],

      'scout' => [
        'id'          => 'scout',
        'name'        => 'Scout',
        'description' => 'Your companion is trained to range ahead and alert you to danger.',
        'skill_bonuses'     => ['Perception' => 2, 'Stealth' => 2],
        'granted_actions'   => [
          ['id' => 'scout-ahead', 'name' => 'Scout Ahead',
           'description' => 'Companion may use Seek and Sneak without spending a Command an Animal action. If it spots a hidden creature, it signals the character (free action).'],
        ],
      ],

      'tracker' => [
        'id'          => 'tracker',
        'name'        => 'Tracker',
        'description' => 'Your companion excels at following prey and staying on the hunt.',
        'skill_bonuses'     => ['Survival' => 2, 'Perception' => 1],
        'granted_actions'   => [
          ['id' => 'mark-quarry', 'name' => 'Mark Quarry',
           'description' => 'Companion may designate one creature as its quarry (1 action). The character gains +1 circumstance bonus to Perception checks and attack rolls against that quarry. Ends if the quarry dies or the companion designates a new one.'],
        ],
      ],

      'auspice' => [
        'id' => 'auspice',
        'name' => 'Auspice',
        'description' => 'A celestial mount gains expert Religion, divine language, and enhanced mental traits.',
        'save_bonus' => 1,
        'skill_bonuses' => ['Religion' => 2],
        'mental_bonuses' => ['intelligence' => 2, 'wisdom' => 1],
        'granted_languages' => ['celestial'],
      ],

    ],

    // ── Mount Rules ────────────────────────────────────────────────────────────
    // Applies when a character rides a Large or larger animal companion as a mount.
    // Species eligible to serve as mounts: horse, deer (elk), ape (at Mature size).
    'mount_rules' => [
      'eligible_sizes'     => ['Large', 'Huge'],
      'eligible_species'   => ['horse', 'deer', 'ape'],
      'eligible_note'      => 'Ape becomes mount-eligible at Mature advancement (grows to Large).',
      'rider_actions'      => [
        'stride_mount' => [
          'id'          => 'stride-mount',
          'name'        => 'Stride (Mounted)',
          'action_cost' => 1,
          'description' => 'You command your mount to Stride. Both you and the mount move up to the mount\'s Speed. Costs 1 action (not Command an Animal).',
        ],
        'command_mount' => [
          'id'          => 'command-mount',
          'name'        => 'Command Mount',
          'action_cost' => 1,
          'description' => 'You direct your mount to take 2 actions (as Command an Animal, but DC is 5 lower while mounted because of the bond).',
          'dc_modifier' => -5,
        ],
      ],
      'mount_ac_note'      => 'While mounted, you gain the same AC bonus as your mount\'s barding (if equipped).',
      'falling_note'       => 'If your mount is knocked prone or reduced to 0 HP, you are thrown and take falling damage (10 ft. fall = 1d6 bludgeoning; DC 13 Acrobatics to land prone instead).',
      'barding_rules' => [
        'description'  => 'Barding is armor for animal companions serving as mounts.',
        'available'    => ['leather', 'hide', 'chain', 'scale', 'full-plate'],
        'ac_bonus_ref' => 'Same as equivalent light/medium/heavy armor AC bonus.',
        'weight_note'  => 'Barding counts as bulk carried by the companion (not the rider).',
      ],
    ],

  ];

  public function __construct(protected readonly Connection $database) {}

  /**
   * Return the available companion species catalog.
   *
   * @return array<int,array<string,mixed>>
   *   Companion species definitions.
   */
  public function getSpeciesCatalog(): array {
    return array_values(AnimalCompanionService::ANIMAL_COMPANIONS['species'] ?? []);
  }

  /**
   * Return the active resolved companion for a character.
   */
  public function getCompanion(string $character_id): array {
    $record = $this->loadRecord($character_id);
    $char_data = json_decode($record->character_data ?? '', TRUE) ?? [];
    $companion = $this->resolveCompanionFromCharacterData($char_data, $character_id);

    if ($companion === NULL) {
      return ['success' => FALSE, 'error' => 'No animal companion found for this character.', 'code' => 404];
    }

    return [
      'success' => TRUE,
      'companion' => $companion,
      'species_catalog' => $this->getSpeciesCatalog(),
    ];
  }

  /**
   * Create or update the active companion selection for a character.
   *
   * @param string $character_id
   *   Owner character ID (library record, campaign_id = 0).
   * @param array $params
   *   Expected keys:
   *   - species_id: required companion species ID.
   *   - name: optional custom display name.
   */
  public function createCompanion(string $character_id, array $params): array {
    $record = $this->loadRecord($character_id);
    $char_data = json_decode($record->character_data ?? '', TRUE) ?? [];

    $base_feat_id = $this->resolveBaseCompanionFeatId($char_data);
    if ($base_feat_id === NULL) {
      return ['success' => FALSE, 'error' => 'Character does not currently qualify for an animal companion.', 'code' => 400];
    }

    $species_id = strtolower(trim((string) ($params['species_id'] ?? $params['selected_companion_species'] ?? '')));
    $species = $this->getSpeciesDefinition($species_id);
    if ($species === NULL) {
      return [
        'success' => FALSE,
        'error' => 'Invalid animal companion species. Use GET /api/character/{id}/animal-companion/catalog to inspect valid options.',
        'code' => 400,
      ];
    }

    $display_name = trim((string) ($params['name'] ?? $params['display_name'] ?? $species['name']));
    if ($display_name === '') {
      $display_name = (string) $species['name'];
    }

    $existing = is_array($char_data['animal_companion'] ?? NULL) ? $char_data['animal_companion'] : [];
    $resolved_existing = $this->resolveCompanionFromCharacterData($char_data, $character_id);
    $current_hp = $existing['current_hp'] ?? $resolved_existing['stats']['currentHp'] ?? NULL;
    $now = time();
    $bond_contract = FollowerSubsystemService::buildCreationBondContract(
      FollowerSubsystemService::FOLLOWER_KIND_ANIMAL_COMPANION,
      (int) $character_id
    );

    $char_data['animal_companion'] = array_replace($existing, [
      'companion_id' => $existing['companion_id'] ?? ($character_id . '_animal_companion'),
      'owner_character_id' => $character_id,
      'name' => $display_name,
      'species_id' => $species_id,
      'state' => 'active',
      'created_at' => (int) ($existing['created_at'] ?? $now),
      'updated_at' => $now,
      'bond_contract' => $bond_contract,
      'loyalty_profile' => (string) ($bond_contract['loyalty_profile'] ?? ''),
      'motivation_profile' => (string) ($bond_contract['motivation_profile'] ?? ''),
      'psychology_defaults' => is_array($bond_contract['psychology_defaults'] ?? NULL) ? $bond_contract['psychology_defaults'] : [],
    ]);

    $char_data['feat_selections'] = is_array($char_data['feat_selections'] ?? NULL) ? $char_data['feat_selections'] : [];
    $char_data['feat_selections'][$base_feat_id] = array_replace(
      is_array($char_data['feat_selections'][$base_feat_id] ?? NULL) ? $char_data['feat_selections'][$base_feat_id] : [],
      [
        'selected_companion_species' => $species_id,
        'species_id' => $species_id,
        'name' => $display_name,
      ]
    );

    $resolved = $this->resolveCompanionFromCharacterData($char_data, $character_id);
    if ($resolved !== NULL) {
      $char_data['animal_companion']['current_hp'] = max(0, min(
        $current_hp !== NULL ? (int) $current_hp : (int) ($resolved['stats']['maxHp'] ?? 0),
        (int) ($resolved['stats']['maxHp'] ?? 0)
      ));
      $resolved = $this->resolveCompanionFromCharacterData($char_data, $character_id);
    }

    $this->persistCharacterData($character_id, $char_data);

    return [
      'success' => TRUE,
      'companion' => $resolved,
    ];
  }

  /**
   * Select a specialization for a specialized companion feat owner.
   */
  public function selectSpecialization(string $character_id, string $specialization_id): array {
    $record = $this->loadRecord($character_id);
    $char_data = json_decode($record->character_data ?? '', TRUE) ?? [];

    if (!$this->hasFeat($char_data, 'specialized-companion-druid')
      && !$this->hasFeat($char_data, 'celestial-mount')
      && !$this->hasFeat($char_data, 'specialized-companion')) {
      return ['success' => FALSE, 'error' => 'Character does not currently qualify for companion specialization.', 'code' => 400];
    }
    if (!$this->hasFeat($char_data, 'mature-animal-companion-druid')
      && !$this->hasFeat($char_data, 'imposing-destrier')
      && !$this->hasFeat($char_data, 'mature-animal-companion')) {
      return ['success' => FALSE, 'error' => 'Companion must be mature before selecting a specialization.', 'code' => 400];
    }

    $companion = $this->resolveCompanionFromCharacterData($char_data, $character_id);
    if ($companion === NULL) {
      return ['success' => FALSE, 'error' => 'Create an animal companion before selecting a specialization.', 'code' => 409];
    }

    $specialization_id = strtolower(trim($specialization_id));
    $specialization = AnimalCompanionService::ANIMAL_COMPANIONS['specializations'][$specialization_id] ?? NULL;
    if (!is_array($specialization)) {
      return ['success' => FALSE, 'error' => 'Invalid animal companion specialization.', 'code' => 400];
    }

    $char_data['feat_selections'] = is_array($char_data['feat_selections'] ?? NULL) ? $char_data['feat_selections'] : [];
    $specialization_feat = $this->hasFeat($char_data, 'celestial-mount')
      ? 'celestial-mount'
      : ($this->hasFeat($char_data, 'specialized-companion')
        ? 'specialized-companion'
        : 'specialized-companion-druid');
    $char_data['feat_selections'][$specialization_feat] = array_replace(
      is_array($char_data['feat_selections'][$specialization_feat] ?? NULL)
        ? $char_data['feat_selections'][$specialization_feat]
        : [],
      [
        'selected_specialization' => $specialization_id,
        'specialization' => $specialization_id,
      ]
    );

    $resolved = $this->resolveCompanionFromCharacterData($char_data, $character_id);
    if ($resolved !== NULL) {
      $char_data['animal_companion']['current_hp'] = min(
        (int) ($char_data['animal_companion']['current_hp'] ?? $resolved['stats']['maxHp'] ?? 0),
        (int) ($resolved['stats']['maxHp'] ?? 0)
      );
      $char_data['animal_companion']['updated_at'] = time();
      $resolved = $this->resolveCompanionFromCharacterData($char_data, $character_id);
    }

    $this->persistCharacterData($character_id, $char_data);

    return [
      'success' => TRUE,
      'companion' => $resolved,
    ];
  }

  /**
   * Resolve the active companion into an NPC-style runtime payload.
   */
  public function resolveCompanionFromCharacterData(array $char_data, string $character_id): ?array {
    if ($this->resolveBaseCompanionFeatId($char_data) === NULL) {
      return NULL;
    }

    $species_id = $this->resolveSelectedSpeciesId($char_data);
    if ($species_id === NULL) {
      return NULL;
    }

    $species = $this->getSpeciesDefinition($species_id);
    if ($species === NULL) {
      return NULL;
    }

    $companion_data = is_array($char_data['animal_companion'] ?? NULL) ? $char_data['animal_companion'] : [];
    $stage = $this->resolveStage($char_data);
    $specialization_id = $this->resolveSelectedSpecializationId($char_data);
    $specialization = $specialization_id !== NULL
      ? (AnimalCompanionService::ANIMAL_COMPANIONS['specializations'][$specialization_id] ?? NULL)
      : NULL;

    $owner_level = max(1, (int) (
      $char_data['basicInfo']['level']
      ?? $char_data['level']
      ?? 1
    ));

    $stats = $this->buildResolvedStats($species, $owner_level, $stage, is_array($specialization) ? $specialization : NULL);
    $traits = array_map('strval', $species['traits'] ?? []);
    $senses = array_values($species['senses'] ?? []);
    $weaknesses = [];
    if ($this->hasFeat($char_data, 'auspicious-mount')) {
      $stats['maxHp'] += 40;
      $stats['fly_speed'] = (int) ($stats['speed'] ?? 25);
      $traits[] = 'Celestial';
      $senses[] = 'darkvision';
      $weaknesses['evil'] = 10;
    }
    $current_hp = (int) ($companion_data['current_hp'] ?? $stats['maxHp']);
    $stats['currentHp'] = max(0, min($current_hp, $stats['maxHp']));

    $display_name = $this->resolveSelectedCompanionName($char_data, (string) ($companion_data['name'] ?? ''));
    if ($display_name === '') {
      $display_name = (string) $species['name'];
    }

    $stage_definition = AnimalCompanionService::ANIMAL_COMPANIONS['advancement'][$stage] ?? [];

    return [
      'companion_id' => $companion_data['companion_id'] ?? ($character_id . '_animal_companion'),
      'owner_character_id' => $character_id,
      'name' => $display_name,
      'species_id' => $species_id,
      'species' => $species,
      'stage' => $stage,
      'stage_label' => (string) ($stage_definition['label'] ?? ucfirst($stage)),
      'specialization' => $specialization_id,
      'specialization_definition' => is_array($specialization) ? $specialization : NULL,
      'traits' => array_values(array_unique(array_merge(
        $traits,
        ['Animal Companion']
      ))),
      'senses' => array_values(array_unique($senses)),
      'attacks' => array_values($species['attacks'] ?? []),
      'support_benefit' => $species['support_benefit'] ?? '',
      'stats' => $stats,
      'movement_speed' => (int) ($stats['speed'] ?? 25),
      'weaknesses' => $weaknesses,
      'actions_per_turn' => 2,
      'hunted_prey' => array_values((array) (
        $char_data['ranger_state']['prey'] ?? []
      )),
      'hunters_edge' => (string) (
        $char_data['ranger_state']['edge'] ?? ''
      ),
      'team' => 'ally',
      'metadata' => [
        'role' => 'animal_companion',
        'type' => 'npc',
        'body_shape' => CharacterEquipmentSlotHelper::resolveBodyShapeFromSpecies($species),
      ],
    ];
  }

  /**
   * Resolve current available specialization catalog for the character.
   */
  public function getAvailableSpecializations(string $character_id): array {
    $record = $this->loadRecord($character_id);
    $char_data = json_decode($record->character_data ?? '', TRUE) ?? [];
    if (!$this->hasFeat($char_data, 'specialized-companion-druid')
      && !$this->hasFeat($char_data, 'celestial-mount')
      && !$this->hasFeat($char_data, 'specialized-companion')) {
      return [];
    }

    return array_values(AnimalCompanionService::ANIMAL_COMPANIONS['specializations'] ?? []);
  }

  /**
   * Determine whether the character currently qualifies for base companion use.
   */
  private function resolveBaseCompanionFeatId(array $char_data): ?string {
    foreach (['animal-companion', 'animal-companion-druid'] as $feat_id) {
      if ($this->hasFeat($char_data, $feat_id)) {
        return $feat_id;
      }
    }

    $class_name = strtolower(trim((string) ($char_data['class'] ?? $char_data['basicInfo']['class'] ?? '')));
    $subclass = strtolower(trim((string) ($char_data['subclass'] ?? $char_data['basicInfo']['subclass'] ?? '')));
    if ($class_name === 'druid' && $subclass === 'animal') {
      return 'animal-companion-druid';
    }
    $divine_allies = (array) (
      $char_data['champion_state']['divine_allies']
      ?? (isset($char_data['divine_ally']) ? [$char_data['divine_ally']] : [])
    );
    if ($class_name === 'champion' && in_array('steed', $divine_allies, TRUE)) {
      return 'divine-ally';
    }

    return NULL;
  }

  /**
   * Resolve stored species selection from canonical selection locations.
   */
  private function resolveSelectedSpeciesId(array $char_data): ?string {
    $companion = is_array($char_data['animal_companion'] ?? NULL) ? $char_data['animal_companion'] : [];
    foreach ([
      $companion['species_id'] ?? NULL,
      $char_data['feat_selections']['animal-companion']['selected_companion_species'] ?? NULL,
      $char_data['feat_selections']['animal-companion']['species_id'] ?? NULL,
      $char_data['feat_selections']['animal-companion-druid']['selected_companion_species'] ?? NULL,
      $char_data['feat_selections']['animal-companion-druid']['species_id'] ?? NULL,
      $char_data['feat_selections']['divine-ally']['selected_companion_species'] ?? NULL,
      $char_data['feat_selections']['divine-ally']['species_id'] ?? NULL,
    ] as $candidate) {
      if (is_string($candidate) && trim($candidate) !== '') {
        return strtolower(trim($candidate));
      }
    }
    return NULL;
  }

  /**
   * Resolve stored specialization selection.
   */
  private function resolveSelectedSpecializationId(array $char_data): ?string {
    foreach ([
      $char_data['feat_selections']['specialized-companion-druid']['selected_specialization'] ?? NULL,
      $char_data['feat_selections']['specialized-companion-druid']['specialization'] ?? NULL,
      $char_data['feat_selections']['specialized-companion']['selected_specialization'] ?? NULL,
      $char_data['feat_selections']['specialized-companion']['specialization'] ?? NULL,
      $char_data['feat_selections']['celestial-mount']['selected_specialization'] ?? NULL,
      $char_data['feat_selections']['celestial-mount']['specialization'] ?? NULL,
    ] as $candidate) {
      if (is_string($candidate) && trim($candidate) !== '') {
        return strtolower(trim($candidate));
      }
    }
    foreach (($char_data['features']['feats'] ?? []) as $feat) {
      if (($feat['id'] ?? '') === 'specialized-companion') {
        $candidate = $feat['feat_params']['specialization']
          ?? $feat['feat_params']['selected_specialization']
          ?? NULL;
        if (is_string($candidate) && trim($candidate) !== '') {
          return strtolower(trim($candidate));
        }
      }
    }
    return NULL;
  }

  /**
   * Resolve the stored display name from canonical companion selection locations.
   */
  private function resolveSelectedCompanionName(array $char_data, string $fallback = ''): string {
    foreach ([
      $fallback,
      $char_data['feat_selections']['animal-companion']['name'] ?? NULL,
      $char_data['feat_selections']['animal-companion']['display_name'] ?? NULL,
      $char_data['feat_selections']['animal-companion-druid']['name'] ?? NULL,
      $char_data['feat_selections']['animal-companion-druid']['display_name'] ?? NULL,
      $char_data['feat_selections']['divine-ally']['name'] ?? NULL,
      $char_data['feat_selections']['divine-ally']['display_name'] ?? NULL,
    ] as $candidate) {
      if (is_string($candidate) && trim($candidate) !== '') {
        return trim($candidate);
      }
    }

    return '';
  }

  /**
   * Resolve active stage from owned feats.
   */
  private function resolveStage(array $char_data): string {
    if ($this->hasFeat($char_data, 'celestial-mount')) {
      return 'mature';
    }
    if ($this->hasFeat($char_data, 'imposing-destrier')) {
      foreach ($char_data['features']['feats'] ?? [] as $feat) {
        if (($feat['id'] ?? '') !== 'imposing-destrier') {
          continue;
        }
        $selected = strtolower((string) (
          $feat['feat_params']['advancement']
          ?? $feat['feat_params']['specialization']
          ?? ''
        ));
        if (in_array($selected, ['nimble', 'savage'], TRUE)) {
          return $selected;
        }
      }
      return 'mature';
    }
    if ($this->hasFeat($char_data, 'loyal-warhorse')) {
      return 'mature';
    }
    if ($this->hasFeat($char_data, 'incredible-companion')) {
      foreach ($char_data['features']['feats'] ?? [] as $feat) {
        if (($feat['id'] ?? '') === 'incredible-companion') {
          $stage = strtolower((string) (
            $feat['feat_params']['advancement']
            ?? $feat['feat_params']['specialization']
            ?? 'mature'
          ));
          if (in_array($stage, ['nimble', 'savage'], TRUE)) {
            return $stage;
          }
        }
      }
      return 'mature';
    }
    if ($this->hasFeat($char_data, 'mature-animal-companion')
      || $this->hasFeat($char_data, 'specialized-companion')) {
      return 'mature';
    }
    if ($this->hasFeat($char_data, 'specialized-companion-druid') || $this->hasFeat($char_data, 'mature-animal-companion-druid')) {
      return 'mature';
    }
    return 'young';
  }

  /**
   * Check whether a feat is currently owned.
   */
  private function hasFeat(array $char_data, string $feat_id): bool {
    $target_feat_id = $this->normalizeFeatId($feat_id);
    foreach (($char_data['features']['feats'] ?? $char_data['feats'] ?? []) as $feat) {
      if (is_array($feat) && $this->normalizeFeatId((string) ($feat['id'] ?? '')) === $target_feat_id) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Normalize feat IDs across legacy underscore and current hyphen storage.
   */
  private function normalizeFeatId(string $feat_id): string {
    return strtolower(str_replace('_', '-', trim($feat_id)));
  }

  /**
   * Build resolved companion stats from species + advancement.
   */
  private function buildResolvedStats(array $species, int $owner_level, string $stage, ?array $specialization = NULL): array {
    $base_speed = (int) (($species['speed']['walk'] ?? 25));
    $stage_definition = AnimalCompanionService::ANIMAL_COMPANIONS['advancement'][$stage] ?? [];

    $size = (string) ($species['size'] ?? 'Medium');
    if (!empty($stage_definition['size_increase'])) {
      $size = $this->increaseSize($size);
    }

    $speed_bonus = (int) ($stage_definition['speed_bonus'] ?? 0);
    $hp_bonus = (int) ($stage_definition['hp_bonus'] ?? 0);
    $ac_bonus = (int) ($stage_definition['ac_bonus'] ?? 0);
    $save_bonus = (int) ($stage_definition['save_bonus'] ?? 0);
    $attack_bonus = (int) ($stage_definition['attack_mod_bonus'] ?? 0);

    if (is_array($specialization)) {
      $hp_bonus += (int) ($specialization['hp_bonus'] ?? 0);
      $ac_bonus += (int) ($specialization['ac_bonus'] ?? 0);
      $save_bonus += (int) ($specialization['save_bonus'] ?? 0);
      $attack_bonus += (int) ($specialization['attack_mod_bonus'] ?? 0);
      $speed_bonus += (int) ($specialization['speed_bonus'] ?? 0);
    }

    $max_hp = max(1, ((int) ($species['hp_per_level'] ?? 6) * $owner_level) + $hp_bonus);
    $ac = max(10, (int) ($species['base_ac'] ?? 10) + $ac_bonus);
    $perception = max(
      (int) ($species['base_saves']['will'] ?? 0),
      (int) ($species['base_saves']['reflex'] ?? 0),
      (int) ($species['base_saves']['fortitude'] ?? 0)
    ) + $save_bonus;

    return [
      'maxHp' => $max_hp,
      'currentHp' => $max_hp,
      'ac' => $ac,
      'perception' => $perception,
      'speed' => $base_speed + $speed_bonus,
      'initiative_bonus' => $perception,
      'attack_bonus' => max(0, $owner_level + $attack_bonus),
      'size' => $size,
      'owner_level' => $owner_level,
    ];
  }

  /**
   * Get a single species definition.
   */
  private function getSpeciesDefinition(string $species_id): ?array {
    $species = AnimalCompanionService::ANIMAL_COMPANIONS['species'][$species_id] ?? NULL;
    return is_array($species) ? $species : NULL;
  }

  /**
   * Increase size by one PF2e step.
   */
  private function increaseSize(string $size): string {
    $order = ['Tiny', 'Small', 'Medium', 'Large', 'Huge', 'Gargantuan'];
    $index = array_search($size, $order, TRUE);
    if ($index === FALSE) {
      return $size;
    }
    return $order[min($index + 1, count($order) - 1)];
  }

  /**
   * Load character record from dc_campaign_characters (library slot, campaign_id = 0).
   *
   * @throws \InvalidArgumentException
   */
  private function loadRecord(string $character_id): object {
    $record = $this->database->select('dc_campaign_characters', 'c')
      ->fields('c')
      ->condition('id', $character_id)
      ->condition('campaign_id', 0)
      ->execute()
      ->fetchObject();

    if (!$record) {
      throw new \InvalidArgumentException("Character not found: {$character_id}", 404);
    }

    return $record;
  }

  /**
   * Persist character_data back to the database.
   */
  private function persistCharacterData(string $character_id, array $char_data): void {
    $char_data = CharacterDocumentNormalizer::normalizePersistentCharacterPayload($char_data);
    $this->database->update('dc_campaign_characters')
      ->fields([
        'character_data' => json_encode($char_data),
        'changed' => time(),
      ])
      ->condition('id', $character_id)
      ->condition('campaign_id', 0)
      ->execute();
  }

}
