<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Geometry;

use Drupal\dungeoncrawler_content\Support\H3ScopeBudget;
use PHPUnit\Framework\TestCase;

/**
 * Tests request-wide spatial scope admission.
 *
 * @group dungeoncrawler_content
 */
final class H3ScopeBudgetTest extends TestCase {

  /**
   * Tests cumulative work reaches the exact limits but cannot exceed them.
   */
  public function testCumulativeLimits(): void {
    $budget = new H3ScopeBudget();
    $budget->reserve(4096, 4096, 2097152, 1048576);
    $budget->reserve(4096, 4096, 2097152, 1048576);
    foreach ([[1, 0, 0, 0], [0, 1, 0, 0], [0, 0, 1, 0], [0, 0, 0, 1]] as $work) {
      try {
        $budget->reserve(...$work);
        $this->fail('A complete scope request must not exceed any limit.');
      }
      catch (\OutOfRangeException $exception) {
        $this->assertSame('H3 spatial scope exceeds its work budget.', $exception->getMessage());
      }
    }
  }

  /**
   * Tests failed mixed reservations do not consume other categories.
   */
  public function testFailedReservationsAreAtomic(): void {
    $budget = new H3ScopeBudget();
    foreach ([
      [1, 8193, 0, 0],
      [1, 0, -1, 0],
      [1, 0, 0, PHP_INT_MAX],
    ] as $work) {
      try {
        $budget->reserve(...$work);
        $this->fail('Invalid work must not be reserved.');
      }
      catch (\InvalidArgumentException | \OutOfRangeException $exception) {
        $this->assertStringContainsString('H3 spatial scope', $exception->getMessage());
      }
    }
    $budget->reserve(8192, 8192, 4194304, 2097152);
    $this->addToAssertionCount(1);
  }

  /**
   * Tests the operation has one shared geometric predicate allowance.
   */
  public function testPredicateAllowanceIsSharedAcrossCallers(): void {
    $budget = new H3ScopeBudget();
    $budget->predicates()->reserve(262143);
    $budget->predicates()->reserve(1);
    $this->expectException(\OutOfRangeException::class);
    $budget->predicates()->reserve(1);
  }

}
