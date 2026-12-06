<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Support;

/**
 * Accounts for exact-geometry work within one complete scope operation.
 */
final class H3PredicateBudget {

  public const MAX_PAIRS = 262144;

  /**
   * Pairs still available to the owning operation.
   */
  private int $remaining;

  public function __construct(int $limit = self::MAX_PAIRS) {
    if ($limit < 0 || $limit > self::MAX_PAIRS) {
      throw new \InvalidArgumentException('H3 predicate budget is outside the permitted range.');
    }
    $this->remaining = $limit;
  }

  /**
   * Check capacity without consuming it.
   */
  public function require(int $pairs): void {
    if ($pairs < 0) {
      throw new \InvalidArgumentException('H3 predicate work cannot be negative.');
    }
    if ($pairs > $this->remaining) {
      throw new \OutOfRangeException('H3 predicate work exceeds its operation budget.');
    }
  }

  /**
   * Reserve work before executing it.
   */
  public function reserve(int $pairs): void {
    $this->require($pairs);
    $this->remaining -= $pairs;
  }

  /**
   * Return the unused allowance for this operation.
   */
  public function remaining(): int {
    return $this->remaining;
  }

}
