<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Support;

/**
 * Accounts for all candidate and output work in one spatial scope request.
 *
 * A caller must share this instance across the complete single-chunk query,
 * including every geometry and predicate. It does not bound database scans.
 */
final class H3ScopeBudget {

  public const MAX_GEOMETRIES = 25000;
  public const MAX_BINDINGS = 25000;
  public const MAX_GEOMETRY_BYTES = 16777216;
  public const MAX_OUTPUT_BYTES = 16777216;

  /**
   * Accumulated work by category.
   *
   * @var array<string, int>
   */
  private array $used = [
    'geometries' => 0,
    'bindings' => 0,
    'geometry_bytes' => 0,
    'output_bytes' => 0,
  ];

  /**
   * The request-wide allowance for geometric predicate work.
   */
  private H3PredicateBudget $predicates;

  public function __construct() {
    $this->predicates = new H3PredicateBudget();
  }

  /**
   * Reserve all supplied categories atomically before accepting work.
   *
   * @throws \InvalidArgumentException
   *   A requested amount is negative.
   * @throws \OutOfRangeException
   *   The whole scope request exceeds a budget.
   */
  public function reserve(int $geometries = 0, int $bindings = 0, int $geometry_bytes = 0, int $output_bytes = 0): void {
    $requested = [
      'geometries' => $geometries,
      'bindings' => $bindings,
      'geometry_bytes' => $geometry_bytes,
      'output_bytes' => $output_bytes,
    ];
    $limits = [
      'geometries' => self::MAX_GEOMETRIES,
      'bindings' => self::MAX_BINDINGS,
      'geometry_bytes' => self::MAX_GEOMETRY_BYTES,
      'output_bytes' => self::MAX_OUTPUT_BYTES,
    ];
    foreach ($requested as $amount) {
      if ($amount < 0) {
        throw new \InvalidArgumentException('H3 spatial scope work cannot be negative.');
      }
    }
    foreach ($requested as $category => $amount) {
      if ($amount > $limits[$category] - $this->used[$category]) {
        throw new H3ScopeBudgetExceededException('H3 spatial scope exceeds its work budget.');
      }
    }
    foreach ($requested as $category => $amount) {
      $this->used[$category] += $amount;
    }
  }

  /**
   * Return the shared predicate budget; do not replace it between checks.
   */
  public function predicates(): H3PredicateBudget {
    return $this->predicates;
  }

}
