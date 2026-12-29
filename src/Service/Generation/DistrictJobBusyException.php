<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Generation;

/**
 * Transient lock-contention signal for district job/queue mutations.
 *
 * The underlying locks have a finite TTL and acquisition is non-blocking, so
 * a busy signal means "another worker holds this job right now", not a
 * contract violation. Callers must surface it as retryable/in-progress state
 * and never convert it into a permanent FAILED/BLOCKED job row.
 */
final class DistrictJobBusyException extends \RuntimeException {

  public const LEDGER_TOKEN = 'district_job_busy';

  public const QUEUE_TOKEN = 'forest_cave_district_busy';

  public const MESSAGE = 'District Generating — please wait.';

  public static function fromToken(string $token = self::LEDGER_TOKEN): self {
    return new self($token);
  }

  public static function isBusy(mixed $exception): bool {
    if ($exception instanceof self) {
      return TRUE;
    }
    if ($exception instanceof \Throwable) {
      $message = trim($exception->getMessage());
      return $message === self::LEDGER_TOKEN || $message === self::QUEUE_TOKEN;
    }
    if (is_string($exception)) {
      $message = trim($exception);
      return $message === self::LEDGER_TOKEN || $message === self::QUEUE_TOKEN;
    }
    return FALSE;
  }

}
