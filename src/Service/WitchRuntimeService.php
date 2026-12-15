<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Witch patron, familiar, prepared spell, and hex state.
 */
final class WitchRuntimeService {

  /**
   * Witch hex focus spells and cantrips.
   * Hexes are focus spells (cost 1 FP). Hex cantrips are free (no FP cost).
   * Only one hex (regular or cantrip) may be cast per turn.
   */
  public const WITCH_HEXES = [
    'hex_cantrips' => [
      ['id' => 'evil-eye',         'name' => 'Evil Eye',         'traits' => ['Hex', 'Cantrip', 'Curse', 'Emotion', 'Fear', 'Mental', 'Occult'], 'free' => TRUE,
        'sustain' => TRUE, 'will_save_ends' => TRUE, 'one_hex_per_turn' => TRUE, 'auto_heighten' => 'half_level_rounded_up',
        'description' => 'Imposes a –2 status penalty to a target\'s AC (sustained). Ends early if the target succeeds at a Will save. Auto-heightens to half witch level rounded up.'],
      ['id' => 'nudge-fate',       'name' => 'Nudge Fate',       'traits' => ['Hex', 'Cantrip', 'Divination', 'Fortune', 'Occult'], 'free' => TRUE,
        'sustain' => TRUE, 'one_hex_per_turn' => TRUE, 'auto_heighten' => 'half_level_rounded_up',
        'description' => 'You subtly alter fate. One creature within 30 feet must reroll its next attack roll or saving throw and use the worse result (sustained).'],
      ['id' => 'stoke-the-heart',  'name' => 'Stoke the Heart',  'traits' => ['Hex', 'Cantrip', 'Divine', 'Emotion', 'Enchantment', 'Mental'], 'free' => TRUE,
        'sustain' => TRUE, 'one_hex_per_turn' => TRUE, 'auto_heighten' => 'half_level_rounded_up',
        'description' => 'You fill an ally with zeal. The target gains a +1 status bonus to attack rolls and weapon damage rolls (sustained up to 1 minute).'],
      ['id' => 'shroud-of-night',  'name' => 'Shroud of Night',  'traits' => ['Hex', 'Cantrip', 'Darkness', 'Occult'], 'free' => TRUE,
        'sustain' => TRUE, 'one_hex_per_turn' => TRUE, 'auto_heighten' => 'half_level_rounded_up',
        'description' => 'You create a cloak of darkness around a target (sustained). The target becomes concealed in dim light or darkness.'],
      ['id' => 'discern-secrets',  'name' => 'Discern Secrets',  'traits' => ['Hex', 'Cantrip', 'Arcane', 'Divination', 'Revelation'], 'free' => TRUE,
        'sustain' => TRUE, 'one_hex_per_turn' => TRUE, 'auto_heighten' => 'half_level_rounded_up',
        'description' => 'You reveal one hidden secret about a target creature or object within 30 feet (sustained).'],
      ['id' => 'wilding-word',     'name' => 'Wilding Word',     'traits' => ['Hex', 'Cantrip', 'Enchantment', 'Mental', 'Primal'], 'free' => TRUE,
        'sustain' => TRUE, 'one_hex_per_turn' => TRUE, 'auto_heighten' => 'half_level_rounded_up',
        'description' => 'You speak to animals or plants (sustained). They react favorably to you and may perform simple tasks.'],
      ['id' => 'clinging-ice',     'name' => 'Clinging Ice',     'traits' => ['Hex', 'Cantrip', 'Attack', 'Cold', 'Primal'], 'free' => TRUE,
        'sustain' => TRUE, 'one_hex_per_turn' => TRUE, 'auto_heighten' => 'half_level_rounded_up',
        'description' => 'Ice clings to a target on a spell attack, dealing 1d4 cold damage and imposing a –10-foot status penalty to Speed (sustained).'],
    ],
    'regular_hexes' => [
      ['id' => 'cackle',         'name' => 'Cackle',         'action_cost' => 1, 'traits' => ['Hex', 'Concentrate'], 'fp_cost' => 0, 'one_hex_per_turn' => TRUE,
        'requires_active_hex' => TRUE,
        'free_action_feat_required' => TRUE,
        'description' => 'You cackle to extend another active hex\'s duration by 1 round. Requires an active sustained hex — fails gracefully if none. This is a free action only when unlocked by a feat; system checks for feat before allowing free-action trigger.'],
      ['id' => 'phase-familiar', 'name' => 'Phase Familiar', 'action_cost' => 'reaction', 'trigger' => 'Familiar would take damage', 'traits' => ['Hex', 'Abjuration', 'Reaction'], 'fp_cost' => 1, 'one_hex_per_turn' => TRUE,
        'incorporeal_brief' => TRUE,
        'description' => 'Your familiar briefly becomes incorporeal, negating the triggering damage entirely. Incorporeal state is brief (one instance of damage negated); does not persist between uses.'],
      ['id' => 'veil-of-dreams',       'name' => 'Veil of Dreams',       'action_cost' => 2, 'traits' => ['Hex', 'Enchantment', 'Mental', 'Sleep'], 'fp_cost' => 1,  'lesson' => 'dreams', 'one_hex_per_turn' => TRUE,
        'description' => 'Target must succeed at a Will save or become drowsy (–2 status to Perception; critical failure: also slowed 1).'],
      ['id' => 'elemental-betrayal',   'name' => 'Elemental Betrayal',   'action_cost' => 2, 'traits' => ['Hex', 'Divination'], 'fp_cost' => 1,  'lesson' => 'elements', 'one_hex_per_turn' => TRUE,
        'description' => 'Target becomes vulnerable to a chosen element: next attack with that damage type gains +2 circumstance bonus to damage.'],
      ['id' => 'life-boost',           'name' => 'Life Boost',           'action_cost' => 1, 'traits' => ['Hex', 'Healing', 'Positive'], 'fp_cost' => 1,  'lesson' => 'life', 'one_hex_per_turn' => TRUE,
        'description' => 'You channel healing energy. Target regains 1d6+4 HP (scales with level).'],
      ['id' => 'blood-ward',           'name' => 'Blood Ward',           'action_cost' => 2, 'traits' => ['Hex', 'Abjuration'], 'fp_cost' => 1,  'lesson' => 'protection', 'one_hex_per_turn' => TRUE,
        'description' => 'You protect a target from a specific damage type. Target gains +1 circumstance bonus to AC and saves against the chosen damage type until your next turn.'],
      ['id' => 'needle-of-vengeance',  'name' => 'Needle of Vengeance',  'action_cost' => 1, 'traits' => ['Hex', 'Attack', 'Curse', 'Necromancy'], 'fp_cost' => 1,  'lesson' => 'vengeance', 'one_hex_per_turn' => TRUE,
        'description' => 'A psychic needle impales the target. If the target attacks your ally before your next turn, it takes 2d6 mental damage.'],
      ['id' => 'deceivers-cloak',      'name' => 'Deceiver\'s Cloak',    'action_cost' => 2, 'traits' => ['Hex', 'Illusion', 'Mental'], 'fp_cost' => 1,  'lesson' => 'mischief', 'one_hex_per_turn' => TRUE,
        'description' => 'The target appears as a different creature for the duration (Will save to see through). Lasts until the target attacks or casts.'],
      ['id' => 'malicious-shadow',     'name' => 'Malicious Shadow',     'action_cost' => 2, 'traits' => ['Hex', 'Attack', 'Shadow'], 'fp_cost' => 1,  'lesson' => 'shadow', 'one_hex_per_turn' => TRUE,
        'description' => 'Target\'s shadow becomes your weapon. Shadow attack deals 2d6 cold damage on a hit (spell attack roll).'],
      ['id' => 'personal-blizzard',    'name' => 'Personal Blizzard',    'action_cost' => 2, 'traits' => ['Hex', 'Cold', 'Evocation', 'Primal'], 'fp_cost' => 1,  'lesson' => 'snow', 'one_hex_per_turn' => TRUE,
        'description' => 'Blizzard surrounds target (Basic Reflex save for 4d6 cold). While sustained, target is buffeted (-2 penalty to ranged attacks).'],
      ['id' => 'curse-of-death',       'name' => 'Curse of Death',       'action_cost' => 2, 'traits' => ['Hex', 'Curse', 'Death', 'Necromancy'], 'fp_cost' => 1,  'lesson' => 'death', 'one_hex_per_turn' => TRUE,
        'description' => 'Target must succeed at a Fortitude save or gain the Doomed 1 condition. On a critical failure, Doomed 2 and a –1 status penalty to all saving throws.'],
      ['id' => 'restorative-moment',   'name' => 'Restorative Moment',   'action_cost' => 2, 'traits' => ['Hex', 'Healing', 'Positive', 'Primal'], 'fp_cost' => 1,  'lesson' => 'renewal', 'one_hex_per_turn' => TRUE,
        'description' => 'Touched target regains HP equal to twice your spellcasting modifier and is no longer Sickened 1.'],
    ],
  ];

  public function __construct(
    private readonly FocusSpellRuntimeService $focus =
      new FocusSpellRuntimeService()
  ) {}

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $patron = strtolower(trim((string) (
      $character_data['witch_state']['patron']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($patron !== ''
      && !isset(CharacterRulesCatalog::WITCH_PATRONS[$patron])) {
      throw new \RuntimeException("Unsupported Witch patron '{$patron}'.");
    }
    $character_data['witch_state'] = array_replace_recursive([
      'patron' => $patron,
      'tradition' => '',
      'patron_skill' => '',
      'hex_cantrip' => NULL,
      'hexes' => [],
      'hex_cast_round' => 0,
      'familiar' => [
        'alive' => TRUE,
        'name' => '',
        'abilities' => [],
        'spells' => [],
      ],
    ], is_array($character_data['witch_state'] ?? NULL)
      ? $character_data['witch_state']
      : []);
    return $this->focus->initialize($character_data);
  }

  /**
   * Select permanent patron and grant its skill, hex, and familiar spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectPatron(
    array $character_data,
    string $patron
  ): array {
    $patron = strtolower(trim($patron));
    $definition = CharacterRulesCatalog::WITCH_PATRONS[$patron] ?? NULL;
    if (!is_array($definition)) {
      throw new \RuntimeException("Unsupported Witch patron '{$patron}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['witch_state']['patron'];
    if ($existing !== '' && $existing !== $patron) {
      throw new \RuntimeException(
        "Witch patron '{$existing}' cannot be changed to '{$patron}'."
      );
    }
    $character_data['witch_state']['patron'] = $patron;
    $character_data['witch_state']['tradition'] =
      (string) $definition['tradition'];
    $character_data['witch_state']['patron_skill'] =
      (string) $definition['patron_skill'];
    $character_data['witch_state']['hex_cantrip'] =
      (string) $definition['hex_cantrip'];
    $character_data['subclass'] = $patron;
    $character_data['basicInfo']['subclass'] = $patron;
    $character_data['trained_skills'] = array_values(array_unique(
      array_merge(
        (array) ($character_data['trained_skills'] ?? []),
        [(string) $definition['patron_skill']]
      )
    ));
    $spells = (array) (
      $character_data['witch_state']['familiar']['spells'] ?? []
    );
    $spells[] = (string) $definition['granted_spell'];
    $character_data['witch_state']['familiar']['spells'] =
      array_values(array_unique($spells));
    $character_data = $this->focus->grant(
      $character_data,
      [(string) $definition['hex_cantrip']],
      'focus',
      'witch:' . $patron,
      FALSE,
      TRUE
    );
    return $this->focus->ensurePool(
      $character_data,
      1,
      'witch:base',
      TRUE
    );
  }

  /**
   * Add one hex and an associated familiar spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function addLesson(
    array $character_data,
    string $lesson,
    string $hex,
    string $spell
  ): array {
    $character_data = $this->initialize($character_data);
    $lesson = strtolower(trim($lesson));
    $hex = strtolower(trim($hex));
    $spell = strtolower(trim($spell));
    if ($lesson === '' || $hex === '' || $spell === '') {
      throw new \InvalidArgumentException(
        'Witch lesson requires lesson, hex, and familiar spell.'
      );
    }
    $hexes = (array) $character_data['witch_state']['hexes'];
    $hexes[] = ['lesson' => $lesson, 'id' => $hex, 'spell' => $spell];
    $character_data['witch_state']['hexes'] = array_values($hexes);
    $spells = (array) (
      $character_data['witch_state']['familiar']['spells'] ?? []
    );
    $spells[] = $spell;
    $character_data['witch_state']['familiar']['spells'] =
      array_values(array_unique($spells));
    return $this->focus->grant(
      $character_data,
      [$hex],
      'focus',
      'witch:lesson:' . $lesson,
      TRUE,
      TRUE
    );
  }

  /**
   * Cast a hex, enforcing one hex per turn and focus cost.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function castHex(
    array $character_data,
    string $hex,
    int $round,
    bool $cantrip = FALSE
  ): array {
    $character_data = $this->initialize($character_data);
    if ((int) $character_data['witch_state']['hex_cast_round'] === $round) {
      throw new \RuntimeException(
        'Only one hex may be cast per turn.'
      );
    }
    if (!$cantrip) {
      $character_data = $this->focus->spend(
        $character_data,
        strtolower(trim($hex))
      )['state'];
    }
    $character_data['witch_state']['hex_cast_round'] = $round;
    $character_data['witch_state']['last_hex'] = strtolower(trim($hex));
    return $character_data;
  }

  /**
   * Replace a dead familiar while retaining the complete spell list.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function replaceFamiliar(
    array $character_data,
    string $name
  ): array {
    $character_data = $this->initialize($character_data);
    $spells = array_values((array) (
      $character_data['witch_state']['familiar']['spells'] ?? []
    ));
    $character_data['witch_state']['familiar'] = [
      'alive' => TRUE,
      'name' => trim($name),
      'abilities' => (array) (
        $character_data['witch_state']['familiar']['abilities'] ?? []
      ),
      'spells' => $spells,
    ];
    return $character_data;
  }

  /**
   * Learn spells into the familiar without replacing its repository.
   *
   * @param array<string, mixed> $character_data
   * @param array<int, string> $spell_ids
   *
   * @return array<string, mixed>
   */
  public function learnSpells(
    array $character_data,
    array $spell_ids
  ): array {
    $character_data = $this->initialize($character_data);
    $spells = array_merge(
      (array) (
        $character_data['witch_state']['familiar']['spells'] ?? []
      ),
      array_map('strtolower', array_map('strval', $spell_ids))
    );
    $character_data['witch_state']['familiar']['spells'] =
      array_values(array_unique(array_filter($spells)));
    return $character_data;
  }

}
