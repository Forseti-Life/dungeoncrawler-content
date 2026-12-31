<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

use Drupal\Core\Database\Connection;

/**
 * Starts an on-demand district queue drain after the enclosing commit.
 */
final class DistrictQueueLauncher {

  private bool $scheduled = FALSE;

  public function __construct(
    private readonly Connection $database,
  ) {}

  public function launchAfterCommit(): void {
    if (getenv('DUNGEONCRAWLER_DISTRICT_DRAIN') === '1') {
      return;
    }
    if ($this->database->inTransaction()) {
      $this->database->transactionManager()->addPostTransactionCallback(
        function (bool $committed): void {
          if ($committed) {
            $this->schedule();
          }
        },
      );
      return;
    }
    $this->schedule();
  }

  private function schedule(): void {
    if ($this->scheduled) {
      return;
    }
    $this->scheduled = TRUE;
    register_shutdown_function($this->launch(...));
  }

  private function launch(): void {
    $script = dirname(__DIR__, 3) . '/scripts/run-district-queue-once.sh';
    if (!is_file($script) || !is_readable($script)) {
      throw new \RuntimeException('district_queue_launcher_script_unavailable');
    }
    $output = [];
    $status = 0;
    exec('/bin/bash ' . escapeshellarg($script) . ' </dev/null >/dev/null 2>&1 & echo $!', $output, $status);
    if ($status !== 0 || count($output) !== 1 || !ctype_digit($output[0]) || (int) $output[0] <= 0) {
      throw new \RuntimeException('district_queue_launcher_start_failed');
    }
  }

}
