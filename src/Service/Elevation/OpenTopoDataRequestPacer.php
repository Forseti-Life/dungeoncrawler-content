<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Elevation;

/**
 * Enforces request pacing and bounded retry backoff for OpenTopoData calls.
 */
final class OpenTopoDataRequestPacer {

  public const MIN_REQUEST_INTERVAL_SECONDS = 1.0;
  private const BASE_BACKOFF_SECONDS = 1.0;
  private const MAX_BACKOFF_SECONDS = 8.0;
  private const MAX_RETRY_AFTER_SECONDS = 30.0;

  private ?float $lastRequestStartedAt = NULL;

  /**
   * @param ?\Closure(): float $clock
   *   Optional monotonic timestamp source, in seconds.
   * @param ?\Closure(float): void $sleeper
   *   Optional sleep implementation receiving seconds.
   */
  public function __construct(
    private readonly ?\Closure $clock = NULL,
    private readonly ?\Closure $sleeper = NULL,
  ) {}

  /**
   * Wait until at least one second has elapsed since the previous request.
   */
  public function waitForRequestSlot(): void {
    $now = $this->now();
    if ($this->lastRequestStartedAt !== NULL) {
      $elapsed = $now - $this->lastRequestStartedAt;
      $remaining = self::MIN_REQUEST_INTERVAL_SECONDS - $elapsed;
      if ($remaining > 0.0) {
        $this->sleep($remaining);
        $now = $this->now();
      }
    }
    $this->lastRequestStartedAt = $now;
  }

  /**
   * Sleep before retrying a failed attempt using exponential backoff.
   *
   * @param int $failedAttempt
   *   1-based number of the attempt that just failed.
   * @param ?float $retryAfterSeconds
   *   Optional server-requested delay from Retry-After.
   */
  public function backoff(int $failedAttempt, ?float $retryAfterSeconds = NULL): void {
    $exponent = max(0, $failedAttempt - 1);
    $delay = min(self::MAX_BACKOFF_SECONDS, self::BASE_BACKOFF_SECONDS * (2 ** $exponent));
    if ($retryAfterSeconds !== NULL && $retryAfterSeconds > $delay) {
      $delay = min(self::MAX_RETRY_AFTER_SECONDS, $retryAfterSeconds);
    }
    if ($delay > 0.0) {
      $this->sleep($delay);
    }
  }

  private function now(): float {
    if ($this->clock !== NULL) {
      return (float) ($this->clock)();
    }
    return microtime(TRUE);
  }

  private function sleep(float $seconds): void {
    if ($this->sleeper !== NULL) {
      ($this->sleeper)($seconds);
      return;
    }
    usleep((int) ceil($seconds * 1_000_000));
  }

}
