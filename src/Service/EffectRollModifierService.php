<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service;

/**
 * Resolves rolls and typed modifiers into reproducible effect-check traces.
 */
final class EffectRollModifierService {

  public function __construct(
    private readonly NumberGenerationService $numbers,
    private readonly CombatCalculator $calculator
  ) {}

  /**
   * Apply one set of modifiers with PF2e typed non-stacking.
   *
   * @param array<int, array<string, mixed>> $modifiers
   *
   * @return array{
   *   value:int,
   *   applied:array<int,array<string,mixed>>,
   *   ignored:array<int,array<string,mixed>>
   * }
   */
  public function applyModifiers(int $base, array $modifiers): array {
    $typed_bonuses = [];
    $typed_penalties = [];
    $untyped = [];
    foreach ($modifiers as $modifier) {
      if (!is_array($modifier)
        || !array_key_exists('value', $modifier)) {
        throw new \InvalidArgumentException(
          'Each effect modifier requires an explicit numeric value.'
        );
      }
      $modifier['value'] = (int) $modifier['value'];
      $modifier['type'] = strtolower(trim((string) (
        $modifier['type'] ?? 'untyped'
      )));
      $modifier['source'] = trim((string) (
        $modifier['source'] ?? 'unknown'
      ));
      if ($modifier['value'] > 0) {
        if ($modifier['type'] === 'untyped') {
          $untyped[] = $modifier;
        }
        else {
          $typed_bonuses[$modifier['type']][] = $modifier;
        }
      }
      elseif ($modifier['value'] < 0) {
        if ($modifier['type'] === 'untyped') {
          $untyped[] = $modifier;
        }
        else {
          $typed_penalties[$modifier['type']][] = $modifier;
        }
      }
    }

    $value = $base;
    $applied = [];
    $ignored = [];
    foreach ($typed_bonuses as $type => $candidates) {
      usort(
        $candidates,
        static fn(array $left, array $right): int =>
          $right['value'] <=> $left['value']
      );
      $winner = array_shift($candidates);
      $value += (int) $winner['value'];
      $applied[] = $winner;
      foreach ($candidates as $ignored_modifier) {
        $ignored_modifier['ignored_reason'] = 'lower_same_type_bonus';
        $ignored[] = $ignored_modifier;
      }
    }
    foreach ($typed_penalties as $type => $candidates) {
      usort(
        $candidates,
        static fn(array $left, array $right): int =>
          $left['value'] <=> $right['value']
      );
      $winner = array_shift($candidates);
      $value += (int) $winner['value'];
      $applied[] = $winner;
      foreach ($candidates as $ignored_modifier) {
        $ignored_modifier['ignored_reason'] = 'lesser_same_type_penalty';
        $ignored[] = $ignored_modifier;
      }
    }
    foreach ($untyped as $modifier) {
      $value += (int) $modifier['value'];
      $applied[] = $modifier;
    }
    return [
      'value' => $value,
      'applied' => $applied,
      'ignored' => $ignored,
    ];
  }

  /**
   * Resolve one check and preserve its dice/modifier trace.
   *
   * @param array<int, array<string, mixed>> $modifiers
   *
   * @return array<string, mixed>
   */
  public function resolveCheck(
    int $base,
    int $dc,
    array $modifiers = [],
    ?int $forced_roll = NULL,
    array $roll_options = []
  ): array {
    if ($forced_roll === NULL
      && is_numeric($roll_options['forced_roll'] ?? NULL)) {
      $forced_roll = (int) $roll_options['forced_roll'];
    }
    $modifier = $this->applyModifiers($base, $modifiers);
    $dice = $this->resolveD20($roll_options, $forced_roll);
    $roll = (int) $dice['natural_roll'];
    $rolls = (array) $dice['natural_rolls'];
    $total = $roll + (int) $modifier['value'];
    return [
      ...$dice,
      'natural_roll' => $roll,
      'base_modifier' => $base,
      'modifier_total' => (int) $modifier['value'],
      'total' => $total,
      'dc' => $dc,
      'degree' => $this->calculator->calculateDegreeOfSuccess(
        $total,
        $dc,
        $roll
      ),
      'applied_modifiers' => $modifier['applied'],
      'ignored_modifiers' => $modifier['ignored'],
    ];
  }

  /**
   * Resolve one d20 under canonical fortune/misfortune policy.
   *
   * @param array<string, mixed> $roll_options
   *
   * @return array<string, mixed>
   */
  public function resolveD20(
    array $roll_options = [],
    ?int $forced_roll = NULL
  ): array {
    $rolls = [];
    if ($forced_roll !== NULL) {
      $roll = max(1, min(20, $forced_roll));
      $rolls[] = $roll;
    }
    else {
      $fortune = !empty($roll_options['fortune']);
      $misfortune = !empty($roll_options['misfortune']);
      if (($fortune && $misfortune) || (!$fortune && !$misfortune)) {
        $rolls[] = $this->numbers->rollPathfinderDie(20);
      }
      else {
        $rolls[] = $this->numbers->rollPathfinderDie(20);
        $rolls[] = $this->numbers->rollPathfinderDie(20);
      }
      $roll = $fortune && !$misfortune
        ? max($rolls)
        : min($rolls);
    }
    return [
      'natural_roll' => $roll,
      'natural_rolls' => $rolls,
      'fortune' => !empty($roll_options['fortune']),
      'misfortune' => !empty($roll_options['misfortune']),
      'fortune_misfortune_cancelled' => !empty(
        $roll_options['fortune_misfortune_cancelled']
      ),
    ];
  }

  /**
   * Roll a supported arithmetic dice expression.
   *
   * @return array{formula:string,rolls:array<int,int>,modifier:int,total:int}
   */
  public function rollFormula(
    string $formula,
    ?array $forced_roll = NULL
  ): array {
    $formula = str_replace(' ', '', strtolower(trim($formula)));
    if (preg_match('/^(?<count>\d+)d(?<size>\d+)(?<modifier>[+-]\d+)?$/', $formula, $match) !== 1) {
      throw new \InvalidArgumentException(
        "Unsupported effect dice formula '{$formula}'."
      );
    }
    $count = (int) $match['count'];
    $size = (int) $match['size'];
    if ($count <= 0 || $size <= 0) {
      throw new \InvalidArgumentException(
        "Effect dice formula '{$formula}' must have positive dice."
      );
    }
    $rolls = [];
    for ($index = 0; $index < $count; $index++) {
      $rolls[] = is_array($forced_roll)
        && array_key_exists($index, $forced_roll)
        ? max(1, min($size, (int) $forced_roll[$index]))
        : $this->numbers->rollPathfinderDie($size);
    }
    $modifier = (int) ($match['modifier'] ?? 0);
    return [
      'formula' => $formula,
      'rolls' => $rolls,
      'modifier' => $modifier,
      'total' => array_sum($rolls) + $modifier,
    ];
  }

}
