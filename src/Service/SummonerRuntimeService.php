<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Summoner Eidolon, manifestation, evolution, and Act Together state.
 */
final class SummonerRuntimeService {

  /**
   * Eidolon rules and stat-block templates for the Summoner class.
   *
   * Each eidolon type entry defines:
   *  - base_stats: ability modifiers granted at level 1
   *  - size: default size
   *  - senses: default senses
   *  - movement: default movement modes
   *  - attacks: natural attack array (primary / secondary)
   *  - skills: trained skills
   *  - alignment_restriction: null if unrestricted
   *  - shared_hp_rule: description of how Summoner/Eidolon share HP
   *  - act_together_rule: description of the Act Together action
   *  - advancement: level-keyed bonuses applied automatically
   *  - evolutions: available evolution options by level bracket
   */
  public const EIDOLONS = [
    'shared_hp_rule' => 'The Summoner and Eidolon share one HP pool equal to the Summoner\'s maximum HP. When either takes damage the pool decreases; when either receives healing the pool increases. If the pool reaches 0 both fall unconscious.',
    'act_together_rule' => '1 action (Concentrate). You and your eidolon each take a single action; the eidolon\'s action is resolved first. The combined cost is 1 action from the summoner\'s 3-action economy.',
    'max_per_character' => 1,
    'binding_rule' => 'An Eidolon is permanently bound to its owning character_id and cannot be transferred or shared.',

    'types' => [

      'angel' => [
        'id'   => 'angel',
        'name' => 'Angelic Eidolon',
        'tradition'             => 'divine',
        'alignment_restriction' => 'good',
        'size'   => 'Medium',
        'senses' => ['darkvision'],
        'movement' => ['speed' => 25, 'fly' => 30],
        'base_stats' => ['str' => 4, 'dex' => 2, 'con' => 3, 'int' => 0, 'wis' => 2, 'cha' => 2],
        'attacks' => [
          ['type' => 'primary',   'name' => 'Radiant Strike', 'damage' => '1d6', 'damage_type' => 'good', 'traits' => ['Good', 'Magical']],
          ['type' => 'secondary', 'name' => 'Wing Buffet',    'damage' => '1d4', 'damage_type' => 'bludgeoning', 'traits' => ['Agile']],
        ],
        'skills' => ['Religion', 'Diplomacy'],
        'advancement' => [
          5  => ['resist_evil' => 5],
          11 => ['resist_evil' => 10, 'spirit_link_dc_bonus' => 2],
          17 => ['resist_evil' => 15, 'celestial_flight' => true],
        ],
        'evolutions' => [
          ['id' => 'glowing-aura',   'name' => 'Glowing Aura',   'level_req' => 4,  'benefit' => 'The eidolon sheds bright light in a 10-foot radius and dim light for the next 10 feet.'],
          ['id' => 'divine-smite',   'name' => 'Divine Smite',   'level_req' => 8,  'benefit' => 'Once per round, one of the eidolon\'s Strikes deals 2d6 extra good damage.'],
          ['id' => 'hallowed-form',  'name' => 'Hallowed Form',  'level_req' => 12, 'benefit' => 'The eidolon becomes immune to disease and the frightened condition.'],
        ],
      ],

      'demon' => [
        'id'   => 'demon',
        'name' => 'Demonic Eidolon',
        'tradition'             => 'divine',
        'alignment_restriction' => 'evil',
        'size'   => 'Medium',
        'senses' => ['darkvision'],
        'movement' => ['speed' => 25],
        'base_stats' => ['str' => 4, 'dex' => 2, 'con' => 4, 'int' => 0, 'wis' => 0, 'cha' => 2],
        'attacks' => [
          ['type' => 'primary',   'name' => 'Claws',       'damage' => '1d6', 'damage_type' => 'slashing', 'traits' => ['Agile', 'Magical']],
          ['type' => 'secondary', 'name' => 'Gore',        'damage' => '1d4', 'damage_type' => 'piercing',  'traits' => ['Magical']],
        ],
        'skills' => ['Intimidation', 'Athletics'],
        'advancement' => [
          5  => ['resist_good' => 5],
          11 => ['resist_good' => 10],
          17 => ['resist_good' => 15, 'corrupting_touch' => true],
        ],
        'evolutions' => [
          ['id' => 'fiendish-wings', 'name' => 'Fiendish Wings', 'level_req' => 4,  'benefit' => 'The eidolon gains a fly Speed of 30 feet.'],
          ['id' => 'venomous-bite',  'name' => 'Venomous Bite',  'level_req' => 8,  'benefit' => 'The eidolon\'s secondary attack gains the Poison trait and deals 1d4 persistent poison on a critical hit.'],
          ['id' => 'demonic-shell',  'name' => 'Demonic Shell',  'level_req' => 12, 'benefit' => 'The eidolon gains resistance 10 to fire and cold.'],
        ],
      ],

      'dragon' => [
        'id'   => 'dragon',
        'name' => 'Draconic Eidolon',
        'tradition'             => 'arcane',
        'alignment_restriction' => null,
        'size'   => 'Large',
        'senses' => ['darkvision', 'scent (imprecise, 30 feet)'],
        'movement' => ['speed' => 30, 'fly' => 40],
        'base_stats' => ['str' => 5, 'dex' => 1, 'con' => 4, 'int' => 0, 'wis' => 1, 'cha' => 0],
        'attacks' => [
          ['type' => 'primary',   'name' => 'Jaws',  'damage' => '1d8', 'damage_type' => 'piercing',    'traits' => ['Magical', 'Reach']],
          ['type' => 'secondary', 'name' => 'Claws', 'damage' => '1d6', 'damage_type' => 'slashing',    'traits' => ['Agile', 'Magical']],
        ],
        'skills' => ['Intimidation', 'Arcana'],
        'advancement' => [
          5  => ['draconic_resistance' => 5],
          11 => ['draconic_resistance' => 10, 'breath_weapon_dc_bonus' => 2],
          17 => ['draconic_resistance' => 15, 'frightful_presence' => true],
        ],
        'evolutions' => [
          ['id' => 'breath-weapon',  'name' => 'Breath Weapon',  'level_req' => 4,  'benefit' => 'Once per encounter the eidolon can exhale a 30-foot cone or 60-foot line dealing 6d6 damage of its type (basic Reflex vs. spell DC).'],
          ['id' => 'draconic-scales','name' => 'Draconic Scales', 'level_req' => 8,  'benefit' => 'The eidolon gains a +2 item bonus to AC from its hardened scales.'],
          ['id' => 'tail-sweep',     'name' => 'Tail Sweep',     'level_req' => 12, 'benefit' => 'The eidolon can use its tail as a third natural weapon (1d8 bludgeoning, Sweep trait).'],
        ],
      ],

      'fey' => [
        'id'   => 'fey',
        'name' => 'Fey Eidolon',
        'tradition'             => 'primal',
        'alignment_restriction' => null,
        'size'   => 'Medium',
        'senses' => ['low-light vision'],
        'movement' => ['speed' => 35],
        'base_stats' => ['str' => 2, 'dex' => 4, 'con' => 1, 'int' => 1, 'wis' => 2, 'cha' => 2],
        'attacks' => [
          ['type' => 'primary',   'name' => 'Thorned Vine', 'damage' => '1d6', 'damage_type' => 'piercing',    'traits' => ['Agile', 'Finesse', 'Magical']],
          ['type' => 'secondary', 'name' => 'Faerie Dust',  'damage' => '1d4', 'damage_type' => 'mental',      'traits' => ['Magical']],
        ],
        'skills' => ['Nature', 'Deception'],
        'advancement' => [
          5  => ['concealment_at_will' => true],
          11 => ['glamour_aura' => true],
          17 => ['primal_spell_dc_bonus' => 2, 'truespeech' => true],
        ],
        'evolutions' => [
          ['id' => 'fey-flight',    'name' => 'Fey Flight',    'level_req' => 4,  'benefit' => 'The eidolon gains a fly Speed of 30 feet.'],
          ['id' => 'glamour-veil',  'name' => 'Glamour Veil',  'level_req' => 8,  'benefit' => 'Once per day the eidolon can cast illusory disguise (heightened to 4th) as a primal innate spell.'],
          ['id' => 'verdant-burst', 'name' => 'Verdant Burst', 'level_req' => 12, 'benefit' => 'When the shared HP pool is restored to full, plants erupt in a 10-foot burst; difficult terrain for enemies for 1 minute.'],
        ],
      ],

      'plant' => [
        'id'   => 'plant',
        'name' => 'Plant Eidolon',
        'tradition'             => 'primal',
        'alignment_restriction' => null,
        'size'   => 'Large',
        'senses' => ['tremorsense (precise, 30 feet)'],
        'movement' => ['speed' => 25],
        'base_stats' => ['str' => 5, 'dex' => 0, 'con' => 5, 'int' => -1, 'wis' => 2, 'cha' => 1],
        'attacks' => [
          ['type' => 'primary',   'name' => 'Vine Lash',    'damage' => '1d8', 'damage_type' => 'slashing',    'traits' => ['Reach', 'Magical']],
          ['type' => 'secondary', 'name' => 'Thorny Grasp', 'damage' => '1d6', 'damage_type' => 'piercing',    'traits' => ['Grapple', 'Magical']],
        ],
        'skills' => ['Nature', 'Athletics'],
        'advancement' => [
          5  => ['fast_healing' => 3],
          11 => ['fast_healing' => 5, 'spore_cloud' => true],
          17 => ['fast_healing' => 8, 'regeneration' => 5],
        ],
        'evolutions' => [
          ['id' => 'barbed-vines',   'name' => 'Barbed Vines',   'level_req' => 4,  'benefit' => 'The eidolon\'s primary attack gains the Grab trait.'],
          ['id' => 'toxic-spores',   'name' => 'Toxic Spores',   'level_req' => 8,  'benefit' => 'Once per round the eidolon can emit a 10-foot poison cloud as a free action (Fortitude vs spell DC or sickened 1).'],
          ['id' => 'ironwood-shell', 'name' => 'Ironwood Shell', 'level_req' => 12, 'benefit' => 'The eidolon gains resistance 10 to physical damage except adamantine.'],
        ],
      ],

      'undead' => [
        'id'   => 'undead',
        'name' => 'Undead Eidolon',
        'tradition'             => 'occult',
        'alignment_restriction' => 'evil',
        'size'   => 'Medium',
        'senses' => ['darkvision'],
        'movement' => ['speed' => 25],
        'base_stats' => ['str' => 4, 'dex' => 2, 'con' => 3, 'int' => 0, 'wis' => 1, 'cha' => 2],
        'attacks' => [
          ['type' => 'primary',   'name' => 'Claw',           'damage' => '1d6', 'damage_type' => 'slashing',  'traits' => ['Agile', 'Magical']],
          ['type' => 'secondary', 'name' => 'Draining Touch', 'damage' => '1d4', 'damage_type' => 'negative',  'traits' => ['Magical']],
        ],
        'skills' => ['Intimidation', 'Occultism'],
        'advancement' => [
          5  => ['negative_healing' => true, 'undead_immunities' => ['death', 'disease', 'paralysis', 'poison', 'sleep']],
          11 => ['corporeal_denial' => true],
          17 => ['lifesense_30ft' => true],
        ],
        'evolutions' => [
          ['id' => 'ghostly-passage', 'name' => 'Ghostly Passage', 'level_req' => 4,  'benefit' => 'The eidolon can pass through solid objects (but not end its turn inside them).'],
          ['id' => 'terror-aura',     'name' => 'Terror Aura',     'level_req' => 8,  'benefit' => 'Enemies within 10 feet that can see the eidolon must succeed at a Will save (DC = spell DC) or become frightened 1 at the start of their turn.'],
          ['id' => 'soul-rend',       'name' => 'Soul Rend',       'level_req' => 12, 'benefit' => 'The eidolon\'s secondary attack ignores HP and deals spirit damage directly to the target\'s Vitality/Void threshold instead.'],
        ],
      ],

    ],
  ];

  /**
   * Summoner focus spells, granted by the class and evolutions.
   * Structure mirrors BARD_FOCUS_SPELLS.
   */
  public const SUMMONER_FOCUS_SPELLS = [
    ['id' => 'boost-eidolon', 'name' => 'Boost Eidolon', 'level' => 1, 'school' => 'Evocation', 'cast' => '1 action',
      'traditions' => ['varies'], 'traits' => ['Evocation', 'Summoner'],
      'description' => 'You channel energy into your eidolon. Until the end of your next turn, your eidolon\'s Strikes deal 2 extra damage per die.'],
    ['id' => 'reinforce-eidolon-focus', 'name' => 'Reinforce Eidolon', 'level' => 1, 'school' => 'Abjuration', 'cast' => '1 action',
      'traditions' => ['varies'], 'traits' => ['Abjuration', 'Summoner'],
      'description' => 'You strengthen your eidolon\'s spiritual body. Your eidolon gains a +2 status bonus to AC until the start of your next turn.'],
    ['id' => 'weaken-eidolon', 'name' => 'Weaken the Bound (Dismiss)', 'level' => 1, 'school' => 'Abjuration', 'cast' => '2 actions',
      'traditions' => ['varies'], 'traits' => ['Abjuration', 'Summoner'],
      'description' => 'You begin the process of dismissing your eidolon. The eidolon immediately ends combat until recalled. Healing and damage to the eidolon still affect the summoner\'s shared HP pool.'],
  ];

  public function __construct(
    private readonly FocusSpellRuntimeService $focus =
      new FocusSpellRuntimeService()
  ) {}

  /**
   * Resolve the canonical eidolon type from any stored shape.
   *
   * @param array<string, mixed> $character_data
   */
  public static function resolveEidolonType(array $character_data): string {
    return strtolower(trim((string) (
      $character_data['som_state']['eidolon']['type']
      ?? $character_data['eidolon_type']
      ?? $character_data['class_data']['eidolon_type']
      ?? $character_data['class_data']['subtype']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? $character_data['eidolon']['type']
      ?? ''
    )));
  }

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $type = self::resolveEidolonType($character_data);
    if ($type !== '' && !isset(self::EIDOLONS['types'][$type])) {
      throw new \RuntimeException("Unsupported Summoner eidolon '{$type}'.");
    }
    $character_data['som_state'] = is_array(
      $character_data['som_state'] ?? NULL
    ) ? $character_data['som_state'] : [];
    $existing = is_array($character_data['som_state']['eidolon'] ?? NULL)
      ? $character_data['som_state']['eidolon']
      : [];
    $character_data['som_state']['eidolon'] = array_replace_recursive([
      'type' => $type,
      'name' => $type !== ''
        ? (string) self::EIDOLONS['types'][$type]['name']
        : 'Eidolon',
      'size' => $type !== ''
        ? (string) (self::EIDOLONS['types'][$type]['size'] ?? '')
        : '',
      'manifested' => TRUE,
      'dismissed' => FALSE,
      'melded' => FALSE,
      'unfettered_round' => NULL,
      'unfetter_expires_round' => 0,
      'evolutions' => [],
      'level' => $this->level($character_data),
    ], $existing);
    $character_data['som_state']['eidolon']['level'] = $this->level(
      $character_data
    );
    return $this->focus->initialize($character_data);
  }

  /**
   * Select the permanent eidolon type.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectEidolon(array $character_data, string $type): array {
    $type = strtolower(trim($type));
    $template = self::EIDOLONS['types'][$type] ?? NULL;
    if (!is_array($template)) {
      throw new \RuntimeException("Unsupported Summoner eidolon '{$type}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) (
      $character_data['som_state']['eidolon']['type'] ?? ''
    );
    if ($existing !== '' && $existing !== $type) {
      throw new \RuntimeException(
        "Summoner eidolon '{$existing}' is permanent and cannot be changed to '{$type}'."
      );
    }
    $alignment = strtolower(trim((string) (
      $character_data['basicInfo']['alignment']
      ?? $character_data['alignment']
      ?? ''
    )));
    $restriction = strtolower((string) (
      $template['alignment_restriction'] ?? ''
    ));
    if ($restriction !== '' && !str_contains($alignment, $restriction)) {
      throw new \RuntimeException(
        "Eidolon '{$type}' requires a {$restriction} alignment."
      );
    }
    $character_data['som_state']['eidolon'] = array_replace_recursive(
      $character_data['som_state']['eidolon'],
      [
        'type' => $type,
        'name' => (string) $template['name'],
        'size' => (string) ($template['size'] ?? ''),
        'base_stats' => (array) ($template['base_stats'] ?? []),
        'movement' => (array) ($template['movement'] ?? []),
        'attacks' => (array) ($template['attacks'] ?? []),
        'senses' => (array) ($template['senses'] ?? []),
        'skills' => (array) ($template['skills'] ?? []),
        'tradition' => (string) ($template['tradition'] ?? ''),
      ]
    );
    $character_data['eidolon_type'] = $type;
    $character_data['subclass'] = $type;
    $character_data['basicInfo']['subclass'] = $type;
    $character_data['som_state']['tradition'] =
      (string) $template['tradition'];
    return $character_data;
  }

  /**
   * Manifest, dismiss, or merge with the eidolon.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function manifest(
    array $character_data,
    bool $melded = FALSE
  ): array {
    $character_data = $this->initialize($character_data);
    $character_data['som_state']['eidolon']['manifested'] = TRUE;
    $character_data['som_state']['eidolon']['dismissed'] = FALSE;
    $character_data['som_state']['eidolon']['melded'] = $melded;
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function dismiss(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data['som_state']['eidolon']['manifested'] = FALSE;
    $character_data['som_state']['eidolon']['dismissed'] = TRUE;
    $character_data['som_state']['eidolon']['melded'] = FALSE;
    return $character_data;
  }

  /**
   * Grant a valid evolution from the selected eidolon template.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function addEvolution(
    array $character_data,
    string $evolution_id
  ): array {
    $character_data = $this->initialize($character_data);
    $type = (string) $character_data['som_state']['eidolon']['type'];
    $available = self::EIDOLONS['types'][$type]['evolutions'] ?? [];
    $evolution = NULL;
    foreach ($available as $candidate) {
      if (($candidate['id'] ?? '') === $evolution_id) {
        $evolution = $candidate;
        break;
      }
    }
    if (!is_array($evolution)
      || (int) ($evolution['level_req'] ?? 1) > $this->level($character_data)) {
      throw new \RuntimeException(
        "Evolution '{$evolution_id}' is not available for this eidolon and level."
      );
    }
    $ids = array_column(
      (array) $character_data['som_state']['eidolon']['evolutions'],
      'id'
    );
    if (!in_array($evolution_id, $ids, TRUE)) {
      $character_data['som_state']['eidolon']['evolutions'][] = $evolution;
    }
    return $character_data;
  }

  /**
   * Build the canonical Act Together action packet.
   *
   * @param array<string, mixed> $summoner_action
   * @param array<string, mixed> $eidolon_action
   *
   * @return array<string, mixed>
   */
  public function actTogether(
    array $summoner_action,
    array $eidolon_action
  ): array {
    return [
      'action_cost' => 1,
      'execution_order' => ['eidolon', 'summoner'],
      'eidolon_action' => $eidolon_action,
      'summoner_action' => $summoner_action,
    ];
  }

  /**
   * Let the eidolon travel beyond the Summoner for one minute.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function unfetter(array $character_data, int $round): array {
    $character_data = $this->initialize($character_data);
    $character_data['som_state']['eidolon']['unfettered_round'] = $round;
    $character_data['som_state']['eidolon']['unfetter_expires_round'] =
      max(0, $round) + 10;
    return $character_data;
  }

  /**
   * Resolve the eidolon distance limit at movement or expiry time.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array{
   *   state:array<string,mixed>,
   *   allowed:bool,
   *   unfetter_active:bool,
   *   expired:bool,
   *   unmanifested:bool
   * }
   */
  public function resolveEidolonDistance(
    array $character_data,
    int $round,
    int $distance_ft
  ): array {
    $character_data = $this->initialize($character_data);
    $expires_round = max(0, (int) (
      $character_data['som_state']['eidolon']['unfetter_expires_round']
      ?? 0
    ));
    $active = $expires_round > $round;
    $expired = $expires_round > 0 && !$active;
    $distance_ft = max(0, $distance_ft);
    $unmanifested = FALSE;
    if ($expired) {
      $character_data['som_state']['eidolon']['unfettered_round'] = NULL;
      $character_data['som_state']['eidolon']['unfetter_expires_round'] = 0;
      if ($distance_ft > 100
        && !empty(
          $character_data['som_state']['eidolon']['manifested']
        )) {
        $character_data = $this->dismiss($character_data);
        $unmanifested = TRUE;
      }
    }
    return [
      'state' => $character_data,
      'allowed' => $active
        || (!$unmanifested && $distance_ft <= 100),
      'unfetter_active' => $active,
      'expired' => $expired,
      'unmanifested' => $unmanifested,
    ];
  }

  /**
   * Expand eidolon senses from the approved feat.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function expandSenses(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $senses = (array) $character_data['som_state']['eidolon']['senses'];
    foreach (['low-light-vision', 'darkvision', 'scent'] as $sense) {
      if (!in_array($sense, $senses, TRUE)) {
        $senses[] = $sense;
      }
    }
    $character_data['som_state']['eidolon']['senses'] = $senses;
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   */
  private function level(array $character_data): int {
    return max(1, (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    ));
  }

}
