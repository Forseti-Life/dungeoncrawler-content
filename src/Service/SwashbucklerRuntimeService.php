<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical Swashbuckler style, Panache, and finisher state.
 */
final class SwashbucklerRuntimeService {

  public const STYLES = [
    'battledancer' => [
      'skill' => 'Performance',
      'panache_actions' => ['perform', 'performance'],
      'bonus_feat' => 'fascinating-performance',
    ],
    'braggart' => [
      'skill' => 'Intimidation',
      'panache_actions' => ['demoralize'],
      'bonus_feat' => NULL,
    ],
    'fencer' => [
      'skill' => 'Deception',
      'panache_actions' => ['feint', 'create-a-diversion'],
      'bonus_feat' => NULL,
    ],
    'gymnast' => [
      'skill' => 'Athletics',
      'panache_actions' => ['disarm', 'grapple', 'shove', 'trip'],
      'bonus_feat' => NULL,
    ],
    'wit' => [
      'skill' => 'Diplomacy',
      'panache_actions' => ['bon-mot', 'one-for-all'],
      'bonus_feat' => 'bon-mot',
    ],
  ];

  public const EXEMPLARY_EFFECTS = [
    'battledancer' => ['type' => 'free_step'],
    'braggart' => ['type' => 'end_demoralize_immunity'],
    'fencer' => ['type' => 'flat_footed', 'duration' => 'until_your_next_turn'],
    'gymnast' => [
      'type' => 'conditional_damage_bonus',
      'condition' => ['grabbed', 'restrained', 'prone'],
      'value' => 'twice_weapon_damage_dice',
    ],
    'wit' => [
      'type' => 'attack_penalty',
      'value' => 2,
      'duration' => 'until_start_of_your_next_turn',
    ],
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
    $style = strtolower(trim((string) (
      $character_data['swashbuckler_state']['style']
      ?? $character_data['subclass']
      ?? $character_data['basicInfo']['subclass']
      ?? ''
    )));
    if ($style !== '' && !isset(self::STYLES[$style])) {
      throw new \RuntimeException("Unsupported Swashbuckler style '{$style}'.");
    }
    $character_data['swashbuckler_state'] = array_replace_recursive([
      'style' => $style,
      'panache' => FALSE,
      'finisher_attack_lock_round' => 0,
    ], is_array($character_data['swashbuckler_state'] ?? NULL)
      ? $character_data['swashbuckler_state']
      : []);
    return $character_data;
  }

  /**
   * Select the permanent level-one style and grant its training.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectStyle(array $character_data, string $style): array {
    $style = strtolower(trim($style));
    if (!isset(self::STYLES[$style])) {
      throw new \RuntimeException("Unsupported Swashbuckler style '{$style}'.");
    }
    $character_data = $this->initialize($character_data);
    $existing = (string) $character_data['swashbuckler_state']['style'];
    if ($existing !== '' && $existing !== $style) {
      throw new \RuntimeException(
        "Swashbuckler style '{$existing}' is permanent and cannot be changed to '{$style}'."
      );
    }
    $character_data['swashbuckler_state']['style'] = $style;
    $character_data['subclass'] = $style;
    $character_data['basicInfo']['subclass'] = $style;
    $skill = (string) self::STYLES[$style]['skill'];
    $character_data['trained_skills'] = array_values(array_unique(array_merge(
      (array) ($character_data['trained_skills'] ?? []),
      [$skill]
    )));
    $skills = is_array($character_data['skills'] ?? NULL)
      ? $character_data['skills']
      : [];
    $skill_found = FALSE;
    foreach ($skills as &$entry) {
      if (is_array($entry)
        && strcasecmp((string) ($entry['name'] ?? ''), $skill) === 0) {
        $entry['proficiency'] = 'trained';
        $skill_found = TRUE;
        break;
      }
    }
    unset($entry);
    if (!$skill_found) {
      $skills[] = ['name' => $skill, 'proficiency' => 'trained'];
    }
    $character_data['skills'] = $skills;

    $bonus_feat = self::STYLES[$style]['bonus_feat'];
    if ($bonus_feat !== NULL) {
      $character_data['features']['feats'] = is_array(
        $character_data['features']['feats'] ?? NULL
      ) ? $character_data['features']['feats'] : [];
      $feat_ids = array_map(
        'strval',
        array_column($character_data['features']['feats'], 'id')
      );
      if (!in_array($bonus_feat, $feat_ids, TRUE)) {
        $character_data['features']['feats'][] = [
          'id' => $bonus_feat,
          'name' => ucwords(str_replace('-', ' ', $bonus_feat)),
          'slot_type' => 'style',
          'gained_at_level' => 1,
        ];
      }
    }
    return $character_data;
  }

  /**
   * Earn Panache from the selected style's successful associated check.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function earnPanache(
    array $character_data,
    string $activity,
    string $degree = 'success'
  ): array {
    $character_data = $this->initialize($character_data);
    $style = (string) $character_data['swashbuckler_state']['style'];
    if ($style === '') {
      throw new \RuntimeException('Swashbuckler style must be selected before earning Panache.');
    }
    $activity = $this->normalizeActivity($activity);
    if (!in_array(
      $activity,
      array_map([$this, 'normalizeActivity'], self::STYLES[$style]['panache_actions']),
      TRUE
    )) {
      throw new \RuntimeException(
        "Activity '{$activity}' does not earn Panache for Swashbuckler style '{$style}'."
      );
    }
    if (in_array(strtolower($degree), ['success', 'critical_success'], TRUE)) {
      $character_data['swashbuckler_state']['panache'] = TRUE;
    }
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function canEarnPanache(array $character_data, string $activity): bool {
    $character_data = $this->initialize($character_data);
    $style = (string) $character_data['swashbuckler_state']['style'];
    return $style !== ''
      && in_array(
        $this->normalizeActivity($activity),
        array_map([$this, 'normalizeActivity'], self::STYLES[$style]['panache_actions']),
        TRUE
      );
  }

  /**
   * Grant Panache for a qualifying GM-adjudicated daring action.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function awardPanache(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data['swashbuckler_state']['panache'] = TRUE;
    return $character_data;
  }

  /**
   * Clear encounter-scoped Panache and action locks.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function endEncounter(array $character_data): array {
    $character_data = $this->initialize($character_data);
    $character_data['swashbuckler_state']['panache'] = FALSE;
    $character_data['swashbuckler_state']['finisher_attack_lock_round'] = 0;
    return $character_data;
  }

  /**
   * Consume Panache immediately and lock later Attack actions for this round.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $weapon
   *
   * @return array<string, mixed>
   */
  public function beginFinisher(
    array $character_data,
    array $weapon,
    int $round
  ): array {
    $character_data = $this->initialize($character_data);
    if (empty($character_data['swashbuckler_state']['panache'])) {
      throw new \RuntimeException('Finishers require Panache.');
    }
    if (!$this->qualifiesForPreciseStrike($weapon)) {
      throw new \RuntimeException(
        'Finisher requires an agile or finesse melee or unarmed weapon.'
      );
    }
    $character_data['swashbuckler_state']['panache'] = FALSE;
    $character_data['swashbuckler_state']['finisher_attack_lock_round'] = $round;
    return $character_data;
  }

  /**
   * Whether another Attack action is allowed in the current round.
   *
   * @param array<string, mixed> $character_data
   */
  public function attackLocked(array $character_data, int $round): bool {
    $character_data = $this->initialize($character_data);
    return (int) $character_data['swashbuckler_state']['finisher_attack_lock_round']
      === $round;
  }

  /**
   * @param array<string, mixed> $weapon
   */
  public function qualifiesForPreciseStrike(array $weapon): bool {
    if (strtolower((string) ($weapon['type'] ?? 'melee')) !== 'melee'
      || !empty($weapon['is_ranged'])) {
      return FALSE;
    }
    $traits = array_map(
      'strtolower',
      array_map('strval', (array) ($weapon['traits'] ?? []))
    );
    return !empty($weapon['is_unarmed'])
      ? !empty($weapon['is_agile'])
        || !empty($weapon['is_finesse'])
        || in_array('agile', $traits, TRUE)
        || in_array('finesse', $traits, TRUE)
      : !empty($weapon['is_agile'])
        || !empty($weapon['is_finesse'])
        || in_array('agile', $traits, TRUE)
        || in_array('finesse', $traits, TRUE);
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function hasPanache(array $character_data): bool {
    $character_data = $this->initialize($character_data);
    return !empty($character_data['swashbuckler_state']['panache']);
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function preciseStrikeFlat(array $character_data): int {
    $level = $this->level($character_data);
    return $level >= 17 ? 6 : ($level >= 13 ? 5 : ($level >= 9 ? 4
      : ($level >= 5 ? 3 : 2)));
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function preciseStrikeFinisherDice(array $character_data): int {
    $level = $this->level($character_data);
    return $level >= 17 ? 6 : ($level >= 13 ? 5 : ($level >= 9 ? 4
      : ($level >= 5 ? 3 : 2)));
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function rollPreciseStrikeFinisher(array $character_data): int {
    $damage = 0;
    for ($index = 0; $index < $this->preciseStrikeFinisherDice($character_data); $index++) {
      $damage += $this->numberGeneration->rollPathfinderDie(6);
    }
    return $damage;
  }

  /**
   * Failure damage is half the flat Precise Strike value, without rolling.
   *
   * @param array<string, mixed> $character_data
   */
  public function confidentFinisherFailureDamage(array $character_data): int {
    return intdiv($this->preciseStrikeFlat($character_data), 2);
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function movementBonus(array $character_data): int {
    $level = $this->level($character_data);
    $panache = $this->hasPanache($character_data);
    if ($level < 3) {
      return $panache ? 5 : 0;
    }
    $bonus = $level >= 19 ? 30 : ($level >= 15 ? 25 : ($level >= 11 ? 20
      : ($level >= 7 ? 15 : 10)));
    return $panache ? $bonus : intdiv($bonus, 2) - (intdiv($bonus, 2) % 5);
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function panacheCheckBonus(array $character_data, string $activity): int {
    $character_data = $this->initialize($character_data);
    $style = (string) $character_data['swashbuckler_state']['style'];
    return $style !== ''
      && in_array(
        $this->normalizeActivity($activity),
        array_map([$this, 'normalizeActivity'], self::STYLES[$style]['panache_actions']),
        TRUE
      ) && !empty($character_data['swashbuckler_state']['panache'])
      ? 1
      : 0;
  }

  /**
   * Resolve Opportune Riposte eligibility.
   *
   * @param array<string, mixed> $character_data
   */
  public function canUseOpportuneRiposte(
    array $character_data,
    string $degree,
    bool $within_reach
  ): bool {
    return $this->level($character_data) >= 3
      && strtolower($degree) === 'critical_failure'
      && $within_reach;
  }

  /**
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function exemplaryFinisherEffect(array $character_data): array {
    $character_data = $this->initialize($character_data);
    if ($this->level($character_data) < 9) {
      return [];
    }
    $style = (string) $character_data['swashbuckler_state']['style'];
    return $style !== '' ? self::EXEMPLARY_EFFECTS[$style] : [];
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

  private function normalizeActivity(string $activity): string {
    return str_replace(
      ' ',
      '-',
      strtolower(trim($activity))
    );
  }

}
