<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Commands;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\dungeoncrawler_content\Service\Generation\ReadinessMetricsService;
use Drush\Commands\DrushCommands;

/**
 * Read-only readiness metrics for forward district operations.
 */
final class ReadinessMetricsCommands extends DrushCommands {

  public function __construct(
    private readonly ReadinessMetricsService $metrics,
    private readonly TimeInterface $time,
  ) {
    parent::__construct();
  }

  /**
   * Report forward-only district and encounter readiness metrics.
   *
   * @command dungeoncrawler_content:readiness-metrics
   * @option window Window such as 1h, 24h, or 7d.
   * @option cutover Inclusive Unix timestamp for new rows.
   * @option origin Optional R10 origin for ring-1 coverage.
   * @option level Signed level for ring-1 coverage.
   * @aliases dc:readiness-metrics
   */
  public function report(array $options = [
    'window' => '1h',
    'cutover' => 0,
    'origin' => '',
    'level' => 0,
  ]): int {
    $window = $this->parseWindow((string) ($options['window'] ?? '1h'));
    $cutover = max(0, (int) ($options['cutover'] ?? 0));
    $origin = trim((string) ($options['origin'] ?? ''));
    $summary = $this->metrics->summary(
      $cutover,
      $window,
      $origin !== '' ? $origin : NULL,
      (int) ($options['level'] ?? 0),
    );
    $summary['generated_at'] = $this->time->getCurrentTime();
    $this->io()->writeln(json_encode(
      $summary,
      JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ));
    return self::EXIT_SUCCESS;
  }

  private function parseWindow(string $window): int {
    $window = strtolower(trim($window));
    if (!preg_match('/^([1-9][0-9]*)([hd])$/D', $window, $matches)) {
      throw new \InvalidArgumentException('readiness_metrics_window_invalid');
    }
    $seconds = (int) $matches[1] * ($matches[2] === 'h' ? 3600 : 86400);
    if ($seconds > 30 * 86400) {
      throw new \InvalidArgumentException('readiness_metrics_window_too_large');
    }
    return $seconds;
  }

}
