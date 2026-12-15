<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Oracle mystery, revelation, curse, and repertoire state.
 */
final class OracleRuntimeService {

  /**
   * Oracle mysteries with curse progressions and revelation focus spells (APG).
   *
   * Each mystery defines:
   *   - initial_revelation: rank-1 focus spell (cursed; cost 1 FP)
   *   - advanced_revelation: rank-3 focus spell (cursed; cost 1 FP)
   *   - greater_revelation: rank-7 focus spell (cursed; cost 1 FP)
   *   - curse_stages: 4 stages (basic/minor/moderate/major) — unique per mystery
   *
   * All revelation spells have the Cursebound trait; casting one advances the
   * curse stage tracker. The curse is unique to each mystery (not a shared condition).
   */
  public const ORACLE_MYSTERIES = [
    'ancestors' => [
      'id'          => 'ancestors',
      'name'        => 'Ancestors',
      'tradition'   => 'divine',
      'initial_revelation' => [
        'id' => 'ancestral-touch', 'name' => 'Ancestral Touch',
        'traits' => ['Cursebound', 'Divine', 'Necromancy', 'Revelation'],
        'description' => 'You touch a creature, channeling an ancestor\'s power: deal 1d4 negative damage and impose –1 status penalty to saves (Will negates). Scales with heightening.',
      ],
      'advanced_revelation' => [
        'id' => 'ancestral-defense', 'name' => 'Ancestral Defense',
        'traits' => ['Cursebound', 'Divine', 'Necromancy', 'Revelation'],
        'description' => 'You draw the protection of an ancestor. Target gains resistance 5 to all damage for 1 round.',
      ],
      'greater_revelation' => [
        'id' => 'ancestral-form', 'name' => 'Ancestral Form',
        'traits' => ['Cursebound', 'Divine', 'Morph', 'Necromancy', 'Revelation', 'Transmutation'],
        'description' => 'You briefly manifest in ancestral form, gaining the incorporeal trait, fly speed 30 ft, and +2 status to AC for 1 round.',
      ],
      'curse_stages' => [
        'basic'    => 'Your ancestors whisper constantly. –1 status to Perception checks.',
        'minor'    => 'Ancestors grow insistent. –1 status to initiative rolls and –1 to skill checks until end of next turn each time you cast a spell.',
        'moderate' => 'Ancestors overwhelm your senses. Fatigued condition while this stage persists.',
        'major'    => 'Ancestors take partial control. After each spell, roll 1d4: 1–2 you are stunned 1; 3–4 you act normally.',
      ],
    ],
    'battle' => [
      'id'          => 'battle',
      'name'        => 'Battle',
      'tradition'   => 'divine',
      'initial_revelation' => [
        'id' => 'battlefield-persistence', 'name' => 'Battlefield Persistence',
        'traits' => ['Cursebound', 'Divine', 'Revelation', 'Transmutation'],
        'description' => 'You stand firm against blows. You gain resistance 2 to all physical damage until the start of your next turn. Scales with heightening.',
      ],
      'advanced_revelation' => [
        'id' => 'weapon-surge', 'name' => 'Weapon Surge',
        'traits' => ['Cursebound', 'Divine', 'Revelation', 'Transmutation'],
        'description' => 'One weapon you hold becomes a +1 striking weapon for 1 minute.',
      ],
      'greater_revelation' => [
        'id' => 'divine-immolation', 'name' => 'Divine Immolation',
        'traits' => ['Cursebound', 'Divine', 'Revelation', 'Transmutation'],
        'description' => 'You are suffused with divine combat energy. Gain the effects of haste and +2 status to weapon damage rolls for 1 minute.',
      ],
      'curse_stages' => [
        'basic'    => 'The battle calls to you. –1 status to Stealth checks and Diplomacy checks.',
        'minor'    => 'You hear clashing blades. Must succeed at a DC 14 flat check or become distracted when using Recall Knowledge.',
        'moderate' => 'The battle rage seizes you. At the start of each turn, you must use a Strike or Stride toward the nearest foe.',
        'major'    => 'Battle fully possesses you. You are quickened but must use the extra action to Strike; you can\'t voluntarily retreat.',
      ],
    ],
    'bones' => [
      'id'          => 'bones',
      'name'        => 'Bones',
      'tradition'   => 'divine',
      'initial_revelation' => [
        'id' => 'soul-siphon', 'name' => 'Soul Siphon',
        'traits' => ['Cursebound', 'Divine', 'Necromancy', 'Revelation'],
        'description' => 'Deal 1d6 negative damage to a target within 30 feet (Fortitude halves). You regain HP equal to half the damage dealt.',
      ],
      'advanced_revelation' => [
        'id' => 'death-s-call', 'name' => 'Death\'s Call',
        'traits' => ['Cursebound', 'Death', 'Divine', 'Necromancy', 'Revelation'],
        'description' => 'Target must succeed at a Fortitude save or gain the Doomed 1 condition for 1 minute (critical failure: Doomed 2).',
      ],
      'greater_revelation' => [
        'id' => 'undying-form', 'name' => 'Undying Form',
        'traits' => ['Cursebound', 'Divine', 'Necromancy', 'Revelation'],
        'description' => 'You temporarily assume a deathly form. Gain negative healing, resistance 10 to negative damage, and immunity to the paralyzed condition for 1 minute.',
      ],
      'curse_stages' => [
        'basic'    => 'Death lingers about you. Living creatures adjacent to you take –1 circumstance penalty to saves vs. fear.',
        'minor'    => 'Your flesh grows pallid and cold. –2 circumstance penalty to Deception and Diplomacy checks with living creatures.',
        'moderate' => 'Half your face becomes skeletal. Allies must succeed at a DC 10 flat check or become frightened 1 when they first see you each combat.',
        'major'    => 'You oscillate between life and unlife. At the start of each turn roll 1d6: on 1–2, take 1d6 negative damage; on 3–6, regain 1d6 HP.',
      ],
    ],
    'cosmos' => [
      'id'          => 'cosmos',
      'name'        => 'Cosmos',
      'tradition'   => 'divine',
      'initial_revelation' => [
        'id' => 'spray-of-stars', 'name' => 'Spray of Stars',
        'traits' => ['Cursebound', 'Divine', 'Evocation', 'Fire', 'Light', 'Revelation'],
        'description' => 'You spray a burst of starlight in a 15-foot cone. Each creature takes 1d4 fire damage (Basic Reflex). Scales with heightening.',
      ],
      'advanced_revelation' => [
        'id' => 'interstellar-void', 'name' => 'Interstellar Void',
        'traits' => ['Cursebound', 'Cold', 'Divine', 'Evocation', 'Revelation'],
        'description' => 'The void between stars tears at a target. Deal 2d6 cold damage (Fortitude halves) and impose the slowed 1 condition on a critical failure.',
      ],
      'greater_revelation' => [
        'id' => 'moonlight-bridge', 'name' => 'Moonlight Bridge',
        'traits' => ['Cursebound', 'Conjuration', 'Divine', 'Light', 'Revelation', 'Teleportation'],
        'description' => 'You create a shimmering bridge of moonlight (30 ft, 5 ft wide) for 1 minute. Creatures on it gain a fly speed of 30 ft and are concealed from darkness-based attacks.',
      ],
      'curse_stages' => [
        'basic'    => 'Stars appear around your head. You gain a +1 status bonus to Astronomy-related Recall Knowledge but –1 to Intimidation.',
        'minor'    => 'Your eyes shine like stars. You are dazzled in bright light; you gain low-light vision in dim light.',
        'moderate' => 'Cosmic energy consumes your attention. –2 status penalty to Perception checks for creatures within 30 ft.',
        'major'    => 'The cosmos speaks through you. At the start of your turn roll 1d6: 1–3 you are blinded for 1 round; 4–6 you gain +2 status to spell attack rolls for 1 round.',
      ],
    ],
    'flames' => [
      'id'          => 'flames',
      'name'        => 'Flames',
      'tradition'   => 'divine',
      'initial_revelation' => [
        'id' => 'incendiary-aura', 'name' => 'Incendiary Aura',
        'traits' => ['Cursebound', 'Divine', 'Evocation', 'Fire', 'Revelation'],
        'description' => 'You emit a 10-foot aura of flame until the start of your next turn. Creatures that enter or start their turn in the aura take 1d6 fire damage (Basic Reflex).',
      ],
      'advanced_revelation' => [
        'id' => 'whirling-flames', 'name' => 'Whirling Flames',
        'traits' => ['Cursebound', 'Divine', 'Evocation', 'Fire', 'Revelation'],
        'description' => 'Flames swirl around you in a 15-ft burst. Each creature in the area takes 2d6 fire damage (Basic Reflex); on a critical failure, target also catches fire (persistent fire 1d4).',
      ],
      'greater_revelation' => [
        'id' => 'flames-oracle-form', 'name' => 'Form of the Flames',
        'traits' => ['Cursebound', 'Divine', 'Evocation', 'Fire', 'Morph', 'Revelation', 'Transmutation'],
        'description' => 'You temporarily become a being of fire. Gain immunity to fire, fire resistance 15, and deal 2d6 fire splash damage to adjacent creatures hit by your Strikes for 1 minute.',
      ],
      'curse_stages' => [
        'basic'    => 'Flames flicker around your hands. +1 status to fire damage but –1 AC against cold attacks.',
        'minor'    => 'Fire crackles in your eyes. Gain fire resistance 5 but cold damage you take is increased by 2.',
        'moderate' => 'You emit smoke and heat. Creatures adjacent to you must succeed at a DC 12 flat check or become sickened 1 from smoke.',
        'major'    => 'You are partially aflame. At the start of each turn, adjacent creatures take 1d6 fire damage (no save); you also take 1d6 fire damage.',
      ],
    ],
    'life' => [
      'id'          => 'life',
      'name'        => 'Life',
      'tradition'   => 'divine',
      'initial_revelation' => [
        'id' => 'life-link', 'name' => 'Life Link',
        'traits' => ['Cursebound', 'Divine', 'Healing', 'Necromancy', 'Positive', 'Revelation'],
        'description' => 'Form a temporary life-link with a willing creature within 30 ft. While the link persists, when that creature would die, you can spend a reaction to transfer the killing blow\'s damage to yourself.',
      ],
      'advanced_revelation' => [
        'id' => 'delay-affliction', 'name' => 'Delay Affliction',
        'traits' => ['Cursebound', 'Divine', 'Healing', 'Necromancy', 'Revelation'],
        'description' => 'Touch a creature afflicted with a disease or poison. Suspend the affliction for 1 day (does not progress, does not recover naturally).',
      ],
      'greater_revelation' => [
        'id' => 'life-oracle-font', 'name' => 'Heaven\'s Thunder',
        'traits' => ['Cursebound', 'Divine', 'Healing', 'Necromancy', 'Positive', 'Revelation'],
        'description' => 'Release a torrent of life energy in a 30-foot burst. Living allies regain 4d6+10 HP; undead in the area take 4d6+10 positive damage (Basic Fortitude).',
      ],
      'curse_stages' => [
        'basic'    => 'Life force bleeds from you. You gain a +2 status bonus to Healing skill checks but –1 HP per minute of combat.',
        'minor'    => 'Your healing overflows. Each time you restore HP to another creature, you take 1 persistent bleed damage.',
        'moderate' => 'You are suffused with life. At the start of each turn, you automatically attempt to counteract any disease or poison on yourself (counteract level = half your level).',
        'major'    => 'You are overwhelmed by life energy. At the start of each turn, roll 1d4: on 1, take 2d6 positive damage (yes, too much life hurts); on 2–4, regain 1d6 HP.',
      ],
    ],
    'lore' => [
      'id'          => 'lore',
      'name'        => 'Lore',
      'tradition'   => 'divine',
      'initial_revelation' => [
        'id' => 'brain-drain', 'name' => 'Brain Drain',
        'traits' => ['Cursebound', 'Divine', 'Divination', 'Mental', 'Revelation'],
        'description' => 'Force a creature to share its knowledge. Target takes 1d6 mental damage (Will halves) and you learn a piece of knowledge it holds (GM adjudicates).',
      ],
      'advanced_revelation' => [
        'id' => 'the-lore-oracle-sight', 'name' => 'Ancestral Clairvoyance',
        'traits' => ['Cursebound', 'Detection', 'Divine', 'Divination', 'Revelation'],
        'description' => 'Your senses extend. You gain tremorsense 15 ft, darkvision, and +2 to all Perception checks for 1 minute.',
      ],
      'greater_revelation' => [
        'id' => 'dread-secret', 'name' => 'Dread Secret',
        'traits' => ['Cursebound', 'Divine', 'Divination', 'Emotion', 'Fear', 'Mental', 'Revelation'],
        'description' => 'You tear a terrible secret from the universe and speak it aloud. All creatures within 60 ft that can hear you must succeed at a Will save or become frightened 2 (critical failure: frightened 4 + fleeing for 1 round).',
      ],
      'curse_stages' => [
        'basic'    => 'Forbidden knowledge intrudes. +2 status to Recall Knowledge checks; –1 penalty to Will saves vs. mental effects.',
        'minor'    => 'Whispers fill your head. –2 status penalty to Perception; +2 status to all Recall Knowledge checks.',
        'moderate' => 'Lore overwhelms you. At the start of each turn, roll 1d6: on 1–2, you are confused until the start of your next turn.',
        'major'    => 'You know too much. At the start of each turn, you must succeed at a DC 20 Will save or share one of your active secrets with the GM (mechanic: GM may reveal a held piece of info to foes for 1 round).',
      ],
    ],
    'tempest' => [
      'id'          => 'tempest',
      'name'        => 'Tempest',
      'tradition'   => 'divine',
      'initial_revelation' => [
        'id' => 'tempest-touch', 'name' => 'Tempest Touch',
        'traits' => ['Cursebound', 'Divine', 'Electricity', 'Revelation', 'Transmutation'],
        'description' => 'Your touch crackles with lightning. Deal 1d4 electricity damage + 1d4 sonic damage (Basic Fortitude) to a touched target. Scales with heightening.',
      ],
      'advanced_revelation' => [
        'id' => 'lightning-form', 'name' => 'Lightning Form',
        'traits' => ['Cursebound', 'Divine', 'Electricity', 'Morph', 'Revelation', 'Transmutation'],
        'description' => 'Partially transform into lightning. Gain electricity resistance 10, a 10-ft-wide line of electricity (1d6 per 2 levels) as a free action once per turn, and fly speed 30 ft for 1 minute.',
      ],
      'greater_revelation' => [
        'id' => 'tempest-form', 'name' => 'Form of the Tempest',
        'traits' => ['Cursebound', 'Divine', 'Electricity', 'Morph', 'Revelation', 'Sonic', 'Transmutation'],
        'description' => 'Fully become a storm. Gain immunity to electricity and sonic, Fly speed 60 ft, and when hit by a melee attack the attacker takes 1d12 electricity damage (no save) for 1 minute.',
      ],
      'curse_stages' => [
        'basic'    => 'Static crackles from your hair. +1 status to electricity spell damage; –1 status to Stealth and Thievery checks.',
        'minor'    => 'Wind roars around you. Ranged attacks against you take a –1 circumstance penalty; ranged attacks you make take a –1 circumstance penalty.',
        'moderate' => 'Lightning dances across your skin. Creatures that hit you with a metal weapon take 1d6 electricity damage (no save).',
        'major'    => 'You become a storm. At the start of each turn, roll 1d4: on 1–2, a random creature within 30 ft takes 2d6 electricity damage; on 3–4, you gain +2 status to spell attack rolls for 1 round.',
      ],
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
    $mystery = strtolower(trim((string) (
      $character_data['oracle_state']['mystery']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($mystery !== ''
      && !isset(self::ORACLE_MYSTERIES[$mystery])) {
      throw new \RuntimeException(
        "Unsupported Oracle mystery '{$mystery}'."
      );
    }
    $character_data['oracle_state'] = array_replace_recursive([
      'mystery' => $mystery,
      'curse_stage' => 'basic',
      'revelations' => [],
      'repertoire' => [],
      'signature_spells' => [],
      'curse_suspended' => FALSE,
    ], is_array($character_data['oracle_state'] ?? NULL)
      ? $character_data['oracle_state']
      : []);
    return $character_data;
  }

  /**
   * Select permanent mystery and grant its initial revelation.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectMystery(
    array $character_data,
    string $mystery,
    ?string $domain_spell = NULL
  ): array {
    $mystery = strtolower(trim($mystery));
    $definition = self::ORACLE_MYSTERIES[$mystery] ?? NULL;
    if (!is_array($definition)) {
      throw new \RuntimeException(
        "Unsupported Oracle mystery '{$mystery}'."
      );
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['oracle_state']['mystery'];
    if ($existing !== '' && $existing !== $mystery) {
      throw new \RuntimeException(
        "Oracle mystery '{$existing}' cannot be changed to '{$mystery}'."
      );
    }
    $character_data['oracle_state']['mystery'] = $mystery;
    $character_data['subclass'] = $mystery;
    $character_data['basicInfo']['subclass'] = $mystery;
    $initial = strtolower((string) (
      $definition['initial_revelation']['id'] ?? ''
    ));
    $character_data['oracle_state']['revelations'] =
      array_values(array_unique(array_filter(array_merge(
        (array) $character_data['oracle_state']['revelations'],
        [$initial, strtolower(trim((string) $domain_spell))]
      ))));
    $character_data = $this->focus->grant(
      $character_data,
      array_filter([
        $initial,
        strtolower(trim((string) $domain_spell)),
      ]),
      'oracle',
      'oracle:' . $mystery,
      FALSE,
      TRUE
    );
    return $this->focus->ensurePool(
      $character_data,
      2,
      'oracle:' . $mystery,
      TRUE
    );
  }

  /**
   * Grant the mystery revelation unlocked by a feature or level milestone.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function grantMysteryRevelation(
    array $character_data,
    string $tier
  ): array {
    $character_data = $this->initialize($character_data);
    $mystery = (string) $character_data['oracle_state']['mystery'];
    $definition = self::ORACLE_MYSTERIES[$mystery] ?? NULL;
    $tier = strtolower(trim($tier));
    $key = match ($tier) {
      'initial', 'advanced', 'greater' => $tier . '_revelation',
      default => throw new \InvalidArgumentException(
        "Unsupported Oracle revelation tier '{$tier}'."
      ),
    };
    if (!is_array($definition)) {
      throw new \RuntimeException(
        "Oracle mystery '{$mystery}' is not selected."
      );
    }
    $revelation = strtolower((string) ($definition[$key]['id'] ?? ''));
    if ($revelation === '') {
      throw new \RuntimeException(
        "Oracle mystery '{$mystery}' has no {$tier} revelation."
      );
    }
    return $this->focus->grant(
      $character_data,
      [$revelation],
      'oracle',
      'oracle:' . $revelation,
      FALSE,
      TRUE
    );
  }

  /**
   * Advance curse when casting a Cursebound revelation.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function castRevelation(
    array $character_data,
    string $revelation
  ): array {
    $character_data = $this->initialize($character_data);
    $revelation = strtolower(trim($revelation));
    $character_data = $this->focus->spend(
      $character_data,
      $revelation
    )['state'];
    $stage = (string) $character_data['oracle_state']['curse_stage'];
    $stages = $this->curseStages($character_data);
    $index = array_search($stage, $stages, TRUE);
    if ($index === FALSE || $stage === 'overwhelmed') {
      throw new \RuntimeException(
        'Oracle cannot cast revelations while overwhelmed.'
      );
    }
    $character_data['oracle_state']['curse_stage'] =
      $stages[$index + 1];
    return $character_data;
  }

  /**
   * Refocus: restore one Focus Point and reduce moderate/overwhelmed to minor.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function refocus(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data = $this->focus->refocus($character_data, 1);
    if (in_array(
      $character_data['oracle_state']['curse_stage'],
      ['moderate', 'major', 'extreme', 'overwhelmed'],
      TRUE
    )) {
      $character_data['oracle_state']['curse_stage'] = 'minor';
    }
    return $character_data;
  }

  /**
   * Daily preparation resets curse to basic.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function dailyReset(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data['oracle_state']['curse_stage'] = 'basic';
    return $this->focus->restore($character_data);
  }

  /**
   * Select a repertoire spell for Oracle signature spell heightening.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectSignatureSpell(
    array $character_data,
    int $rank,
    string $spell_id
  ): array {
    $character_data = $this->initialize($character_data);
    $spell_id = strtolower(trim($spell_id));
    if (!in_array(
      $spell_id,
      (array) $character_data['oracle_state']['repertoire'],
      TRUE
    )) {
      throw new \RuntimeException(
        "Oracle signature spell '{$spell_id}' is not in the repertoire."
      );
    }
    $character_data['oracle_state']['signature_spells'][(string) max(
      1,
      $rank
    )] = $spell_id;
    return $character_data;
  }

  /**
   * Add a signature repertoire spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function addRepertoireSpell(
    array $character_data,
    string $spell_id
  ): array {
    $character_data = $this->initialize($character_data);
    $spell_id = strtolower(trim($spell_id));
    if ($spell_id !== '') {
      $character_data['oracle_state']['repertoire'] =
        array_values(array_unique(array_merge(
          (array) $character_data['oracle_state']['repertoire'],
          [$spell_id]
        )));
    }
    return $character_data;
  }

  /**
   * Curse states available at the character's current level.
   *
   * @param array<string, mixed> $character_data
   *
   * @return list<string>
   */
  private function curseStages(array $character_data): array {
    $level = (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    );
    $stages = ['basic', 'minor', 'moderate'];
    if ($level >= 11) {
      $stages[] = 'major';
    }
    if ($level >= 15) {
      $stages[] = 'extreme';
    }
    $stages[] = 'overwhelmed';
    return $stages;
  }

}
