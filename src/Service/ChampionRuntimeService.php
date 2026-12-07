<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Canonical state and policy authority for Champion causes and reactions.
 */
final class ChampionRuntimeService {

  public const CAUSES = [
    'paladin' => [
      'alignment' => 'Lawful Good',
      'reaction_id' => 'retributive-strike',
    ],
    'redeemer' => [
      'alignment' => 'Neutral Good',
      'reaction_id' => 'glimpse-of-redemption',
    ],
    'liberator' => [
      'alignment' => 'Chaotic Good',
      'reaction_id' => 'liberating-step',
    ],
  ];

  public function __construct(
    private readonly FocusSpellRuntimeService $focus =
      new FocusSpellRuntimeService()
  ) {}

  /**
   * Initialize Champion-owned cause, devotion, and code state.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $context
   *
   * @return array<string, mixed>
   */
  public function initialize(array $character_data, array $context = []): array {
    $cause = strtolower(trim((string) (
      $context['cause']
      ?? $character_data['subclass']
      ?? $character_data['champion_cause']
      ?? ''
    )));
    if (!isset(self::CAUSES[$cause])) {
      throw new \RuntimeException("Unsupported Champion cause '{$cause}'.");
    }
    $alignment = trim((string) (
      $context['alignment']
      ?? $character_data['alignment']
      ?? $character_data['basicInfo']['alignment']
      ?? $character_data['personality']['alignment']
      ?? ''
    ));
    $expected_alignment = self::CAUSES[$cause]['alignment'];
    if ($alignment !== '' && strcasecmp($alignment, $expected_alignment) !== 0) {
      throw new \RuntimeException(sprintf(
        '%s requires %s alignment.',
        ucfirst($cause),
        $expected_alignment
      ));
    }
    $level = max(1, (int) (
      $context['level']
      ?? $character_data['level']
      ?? $character_data['basicInfo']['level']
      ?? 1
    ));
    $character_data['champion_state'] = [
      'cause' => $cause,
      'deity' => trim((string) (
        $context['deity']
        ?? $character_data['deity']
        ?? $character_data['basicInfo']['deity']
        ?? $character_data['personality']['deity']
        ?? ''
      )),
      'alignment' => $alignment !== '' ? $alignment : $expected_alignment,
      'reaction_id' => self::CAUSES[$cause]['reaction_id'],
      'reaction_resistance' => 2 + $level,
      'code_suspended' => FALSE,
      'divine_allies' => [],
      'focus_pool' => [
        'current' => 0,
        'maximum' => 0,
      ],
      'devotion_spells' => [],
      'oaths' => [],
    ];
    $character_data = $this->focus->grant(
      $character_data,
      ['lay-on-hands'],
      'champion',
      'champion:cause',
      TRUE,
      TRUE
    );
    return $character_data;
  }

  /**
   * Select one permanent Divine Ally unless Second Ally was taken.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectDivineAlly(array $character_data, string $ally, bool $allow_second = FALSE): array {
    $this->requireState($character_data);
    $ally = strtolower(trim($ally));
    if (!in_array($ally, ['blade', 'shield', 'steed'], TRUE)) {
      throw new \RuntimeException("Unsupported Divine Ally '{$ally}'.");
    }
    $allies = array_values((array) (
      $character_data['champion_state']['divine_allies'] ?? []
    ));
    if (in_array($ally, $allies, TRUE)) {
      throw new \RuntimeException("Divine Ally '{$ally}' is already selected.");
    }
    if ($allies !== [] && !$allow_second) {
      throw new \RuntimeException('The Champion already selected a Divine Ally.');
    }
    $allies[] = $ally;
    $character_data['champion_state']['divine_allies'] = $allies;
    return $character_data;
  }

  /**
   * Suspend or restore deity-derived benefits according to the Champion code.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function violateCode(array $character_data, string $reason): array {
    $this->requireState($character_data);
    $character_data['champion_state']['code_suspended'] = TRUE;
    $character_data['champion_state']['code_violation_reason'] = $reason;
    $character_data = $this->focus->suspend(
      $character_data,
      TRUE,
      'Champion code violation suspends Focus Points until atonement'
    );
    return $character_data;
  }

  /**
   * Restore Champion powers after an atone ritual.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function atone(array $character_data): array {
    $this->requireState($character_data);
    $character_data['champion_state']['code_suspended'] = FALSE;
    $character_data = $this->focus->suspend(
      $character_data,
      FALSE
    );
    unset(
      $character_data['champion_state']['code_violation_reason'],
      $character_data['champion_state']['focus_pool_before_suspension']
    );
    return $character_data;
  }

  /**
   * Grant and fund a devotion spell without exceeding the three-point cap.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function grantDevotionSpell(
    array $character_data,
    string $spell_id,
    bool $increase_focus_pool = TRUE
  ): array {
    $this->requireState($character_data);
    $spell_id = strtolower(trim($spell_id));
    if ($spell_id === '') {
      throw new \RuntimeException('Devotion spell ID is required.');
    }
    return $this->focus->grant(
      $character_data,
      [$spell_id],
      'champion',
      'champion:' . $spell_id,
      $increase_focus_pool,
      TRUE
    );
  }

  /**
   * Spend one Focus Point for an owned devotion spell.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function spendFocusPoint(array $character_data, string $spell_id): array {
    $this->requireUsableState($character_data);
    return $this->focus->spend(
      $character_data,
      $spell_id
    )['state'];
  }

  /**
   * Recover Focus Points during a ten-minute prayer/service Refocus.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function refocus(array $character_data, bool $devoted_focus = FALSE): array {
    $this->requireUsableState($character_data);
    $spent = (int) (
      $character_data['focus_state']['spent_since_refocus']
      ?? $character_data['champion_state']['focus_points_spent_since_refocus']
      ?? 0
    );
    $recovery = $devoted_focus && $spent >= 2 ? 2 : 1;
    return $this->focus->refocus($character_data, $recovery);
  }

  /**
   * Resolve one canonical Champion reaction result.
   *
   * @param array<string, mixed> $character_data
   * @param array<string, mixed> $trigger
   *
   * @return array<string, mixed>
   */
  public function resolveReaction(array $character_data, array $trigger): array {
    $this->requireUsableState($character_data);
    $state = $character_data['champion_state'];
    $reaction_id = (string) $state['reaction_id'];
    $level = max(1, (int) (
      $character_data['level']
      ?? $character_data['basicInfo']['level']
      ?? 1
    ));
    $resistance = 2 + $level;
    $incoming_damage = max(0, (int) ($trigger['damage'] ?? 0));

    return match ($reaction_id) {
      'retributive-strike' => [
        'reaction_id' => $reaction_id,
        'ally_damage_prevented' => min($incoming_damage, $resistance),
        'resistance' => $resistance,
        'strike_target_id' => (string) ($trigger['actor_entity_id'] ?? ''),
        'strike_allowed' => !empty($trigger['enemy_in_reach']),
      ],
      'glimpse-of-redemption' => [
        'reaction_id' => $reaction_id,
        'choice' => (string) ($trigger['redemption_choice'] ?? 'resist_and_enfeeble'),
        'ally_damage_prevented' => strtolower((string) (
          $trigger['redemption_choice'] ?? 'resist_and_enfeeble'
        )) === 'refuse_damage'
          ? $incoming_damage
          : min($incoming_damage, $resistance),
        'resistance' => $resistance,
        'enemy_conditions' => strtolower((string) (
          $trigger['redemption_choice'] ?? 'resist_and_enfeeble'
        )) === 'refuse_damage'
          ? []
          : [[
              'condition' => !empty($trigger['weight_of_guilt'])
                ? 'stupefied'
                : 'enfeebled',
              'value' => 2,
              'duration' => 'end_of_enemy_next_turn',
            ]],
      ],
      'liberating-step' => [
        'reaction_id' => $reaction_id,
        'ally_damage_prevented' => min($incoming_damage, $resistance),
        'resistance' => $resistance,
        'free_escape_attempt' => !empty($trigger['ally_grabbed_or_restrained']),
        'free_step' => TRUE,
        'movement_ignores' => (array) ($trigger['movement_ignores'] ?? []),
      ],
    };
  }

  /**
   * Add a single Oath feat tenet while preserving the Oath uniqueness rule.
   *
   * @param array<string, mixed> $character_data
   *
   * @return array<string, mixed>
   */
  public function selectOath(array $character_data, string $oath_id): array {
    $this->requireState($character_data);
    $oaths = array_values((array) ($character_data['champion_state']['oaths'] ?? []));
    if ($oaths !== [] && !in_array($oath_id, $oaths, TRUE)) {
      throw new \RuntimeException('A Champion can have only one Oath feat.');
    }
    if (!in_array($oath_id, $oaths, TRUE)) {
      $oaths[] = $oath_id;
    }
    $character_data['champion_state']['oaths'] = $oaths;
    return $character_data;
  }

  /**
   * @param array<string, mixed> $character_data
   */
  public function isSuspended(array $character_data): bool {
    return !empty($character_data['champion_state']['code_suspended']);
  }

  /**
   * @param array<string, mixed> $character_data
   */
  private function requireState(array $character_data): void {
    if (!is_array($character_data['champion_state'] ?? NULL)) {
      throw new \RuntimeException('Champion runtime state is unavailable.');
    }
  }

  /**
   * @param array<string, mixed> $character_data
   */
  private function requireUsableState(array $character_data): void {
    $this->requireState($character_data);
    if ($this->isSuspended($character_data)) {
      throw new \RuntimeException('Champion code violation suspends divine powers until atonement.');
    }
  }

}
