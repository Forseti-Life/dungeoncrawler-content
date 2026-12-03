<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Rogue racket, Sneak Attack, Surprise Attack, and debilitation state.
 */
final class RogueRuntimeService {

  public const RACKETS = [
    'ruffian',
    'scoundrel',
    'thief',
    'eldritch-trickster-racket',
    'mastermind-racket',
  ];

  public function __construct(
    private readonly NumberGenerationService $numberGeneration = new NumberGenerationService()
  ) {}

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data): array {
    $racket = strtolower(trim((string) (
      $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? $character_data['rogue_state']['racket']
      ?? ''
    )));
    if ($racket !== '' && !in_array($racket, self::RACKETS, TRUE)) {
      throw new \RuntimeException("Unsupported Rogue racket '{$racket}'.");
    }
    $character_data['rogue_state'] = array_replace_recursive([
      'racket' => $racket,
      'debilitations' => [],
      'surprise_attack_targets' => [],
      'flat_footed_targets' => [],
    ], is_array($character_data['rogue_state'] ?? NULL)
      ? $character_data['rogue_state']
      : []);
    return $character_data;
  }

  /**
   * Select the permanent Rogue racket.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectRacket(array $character_data, string $racket): array {
    $racket = strtolower(trim($racket));
    if (!in_array($racket, self::RACKETS, TRUE)) {
      throw new \RuntimeException("Unsupported Rogue racket '{$racket}'.");
    }
    $character_data = $this->initialize($character_data);
    $character_data['rogue_state']['racket'] = $racket;
    $character_data['subclass'] = $racket;
    $character_data['basicInfo']['subclass'] = $racket;
    return $character_data;
  }

  /**
   * Record first-round Surprise Attack eligibility for initiative.
   *
   * @param array<string, mixed> $character_data
   * @param array<int, string> $target_ids
   *
   * @return array<string, mixed>
   */
  public function setSurpriseAttackTargets(
    array $character_data,
    array $target_ids,
    int $round
  ): array {
    $character_data = $this->initialize($character_data);
    $character_data['rogue_state']['surprise_attack_targets'] =
      array_values(array_unique(array_map('strval', $target_ids)));
    $character_data['rogue_state']['surprise_attack_round'] = $round;
    return $character_data;
  }

  /**
   * Whether a Rogue weapon/profile qualifies for Sneak Attack.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $weapon
   */
  public function qualifiesForSneakAttack(
    array $character_data,
    array $weapon
  ): bool {
    $character_data = $this->initialize($character_data);
    $racket = (string) $character_data['rogue_state']['racket'];
    $traits = array_map(
      'strtolower',
      array_map('strval', (array) ($weapon['traits'] ?? []))
    );
    $category = strtolower((string) ($weapon['category'] ?? ''));
    $type = strtolower((string) ($weapon['type'] ?? 'melee'));
    if ($type === 'ranged' && empty($weapon['is_thrown'])) {
      return TRUE;
    }
    if ($racket === 'ruffian' && $category === 'simple') {
      return TRUE;
    }
    if (!empty($weapon['is_thrown'])
      && !in_array('agile', $traits, TRUE)
      && !in_array('finesse', $traits, TRUE)) {
      return FALSE;
    }
    return in_array('agile', $traits, TRUE)
      || in_array('finesse', $traits, TRUE)
      || !empty($weapon['is_unarmed']);
  }

  /**
   * Resolve Sneak Attack precision damage for a successful Strike.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $weapon
   *
   * @return int
   */
  public function resolveSneakAttack(
    array $character_data,
    string $target_id,
    array $weapon,
    bool $target_flat_footed,
    bool $target_immune_to_precision = FALSE,
    bool $powerful_sneak = FALSE
  ): int {
    if (($target_immune_to_precision && !$powerful_sneak)
      || !$this->qualifiesForSneakAttack($character_data, $weapon)) {
      return 0;
    }
    $level = max(1, (int) (
      $character_data['basicInfo']['level']
      ?? $character_data['level']
      ?? 1
    ));
    $dice = $level >= 17 ? 4 : ($level >= 11 ? 3 : ($level >= 5 ? 2 : 1));
    $sly = !empty(
      $character_data['features']['featEffects']['feat_overrides']['sly-striker']
    );
    if (!$target_flat_footed && $sly) {
      $dice = $level >= 14 ? 2 : 1;
    }
    $impossible = !empty(
      $character_data['features']['featEffects']['feat_overrides']['impossible-striker']
    );
    if (!$target_flat_footed && !$impossible && !$sly) {
      return 0;
    }
    if ($powerful_sneak) {
      return $dice * 6;
    }
    $damage = 0;
    for ($index = 0; $index < $dice; $index++) {
      $damage += $this->numberGeneration->rollPathfinderDie(6);
    }
    return $damage;
  }

  /**
   * Apply one or more mutually exclusive debilitation effects.
   *
   * @param array<string, mixed> $character_data
   * @param array<int, array<string, mixed>|string> $choices
   *
   * @return array<string, mixed>
   */
  public function applyDebilitation(
    array $character_data,
    string $target_id,
    array $choices,
    int $round
  ): array {
    $character_data = $this->initialize($character_data);
    $double = !empty(
      $character_data['features']['classFeatures']
    ) && in_array(
      'double-debilitation',
      array_map(
        static fn($feature): string => strtolower((string) (
          is_array($feature)
            ? ($feature['id'] ?? $feature['name'] ?? '')
            : $feature
        )),
        (array) $character_data['features']['classFeatures']
      ),
      TRUE
    );
    $limit = $double ? 2 : 1;
    $normalized = [];
    foreach (array_slice($choices, 0, $limit) as $choice) {
      if (is_string($choice)) {
        $choice = ['condition' => $choice, 'value' => 1];
      }
      if (!is_array($choice) || trim((string) ($choice['condition'] ?? '')) === '') {
        continue;
      }
      $normalized[] = [
        'condition' => strtolower((string) $choice['condition']),
        'value' => (int) ($choice['value'] ?? 1),
        'duration' => (string) (
          $choice['duration'] ?? 'until_start_of_source_next_turn'
        ),
        'applied_round' => $round,
      ];
    }
    $character_data['rogue_state']['debilitations'][$target_id] = $normalized;
    return $character_data;
  }

  /**
   * Resolve Thief DEX-to-damage for a qualifying finesse melee weapon.
   */
  public function resolveThiefDamageModifier(
    array $character_data,
    array $weapon,
    int $strength_modifier,
    int $dexterity_modifier
  ): int {
    $character_data = $this->initialize($character_data);
    $traits = array_map(
      'strtolower',
      array_map('strval', (array) ($weapon['traits'] ?? []))
    );
    if (($character_data['rogue_state']['racket'] ?? '') === 'thief'
      && in_array('finesse', $traits, TRUE)
      && strtolower((string) ($weapon['type'] ?? 'melee')) === 'melee') {
      return $dexterity_modifier;
    }
    return $strength_modifier;
  }

}
