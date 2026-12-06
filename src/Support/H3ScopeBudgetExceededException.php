<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Support;

/**
 * Signals that a complete native H3 scope cannot fit its admission budget.
 */
final class H3ScopeBudgetExceededException extends \OutOfRangeException {}
