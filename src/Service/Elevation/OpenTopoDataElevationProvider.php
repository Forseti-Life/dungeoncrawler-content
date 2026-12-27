<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Elevation;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;

/**
 * Fetches elevation samples from the public OpenTopoData API.
 */
final class OpenTopoDataElevationProvider implements ElevationProviderInterface {

  private const PUBLIC_DATASET_URL = 'https://api.opentopodata.org/v1';
  private const US_BOUNDS = ['west' => -125.0, 'east' => -66.0, 'south' => 24.0, 'north' => 50.0];
  public const MAX_BATCH_SIZE = 100;
  public const MAX_ATTEMPTS = 4;
  private const REQUEST_TIMEOUT_SECONDS = 30;
  private const CONNECT_TIMEOUT_SECONDS = 10;

  private readonly OpenTopoDataRequestPacer $pacer;

  public function __construct(
    private readonly ClientInterface $httpClient,
    ?OpenTopoDataRequestPacer $pacer = NULL,
  ) {
    $this->pacer = $pacer ?? new OpenTopoDataRequestPacer();
  }

  public function source(): string {
    return 'opentopodata';
  }

  public function datasetForPoint(float $latitude, float $longitude): string {
    if ($latitude >= self::US_BOUNDS['south']
      && $latitude <= self::US_BOUNDS['north']
      && $longitude >= self::US_BOUNDS['west']
      && $longitude <= self::US_BOUNDS['east']) {
      return 'ned10m';
    }
    if ($latitude >= 34.0 && $latitude <= 72.0
      && $longitude >= -25.0 && $longitude <= 45.0) {
      return 'eudem25m';
    }
    return 'mapzen';
  }

  public function resolutionMeters(string $dataset): float {
    return match ($dataset) {
      'ned10m' => 10.0,
      'eudem25m' => 25.0,
      'mapzen' => 30.0,
      default => 30.0,
    };
  }

  public function fetchElevations(array $h3_indexes, string $dataset): array {
    if (count($h3_indexes) > self::MAX_BATCH_SIZE) {
      throw new \InvalidArgumentException('district_elevation_provider_batch_too_large');
    }
    if ($h3_indexes === []) {
      return [];
    }
    $points = [];
    foreach ($h3_indexes as $h3_index) {
      $points[$h3_index] = H3SpatialHelper::h3CellCenter($h3_index);
    }
    $locations = [];
    foreach ($points as $point) {
      $locations[] = sprintf('%.8f,%.8f', $point['latitude'], $point['longitude']);
    }
    $response = $this->request($dataset, $locations);
    $payload = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    $results = is_array($payload['results'] ?? NULL) ? $payload['results'] : [];
    if (count($results) !== count($h3_indexes)) {
      throw new \RuntimeException('district_elevation_provider_response_count_mismatch');
    }
    $resolution = $this->resolutionMeters($dataset);
    $normalized = [];
    foreach ($h3_indexes as $index => $h3_index) {
      $elevation = $results[$index]['elevation'] ?? NULL;
      if (!is_numeric($elevation)) {
        throw new \RuntimeException('district_elevation_provider_missing_value:' . $h3_index);
      }
      $normalized[$h3_index] = new ElevationPointResult(
        $h3_index,
        (float) $elevation,
        $this->source(),
        $dataset,
        $resolution,
        'provider-native',
      );
    }
    return $normalized;
  }

  /**
   * Fetch one batch response with pacing and bounded transient retries.
   *
   * @param list<string> $locations
   */
  private function request(string $dataset, array $locations): ResponseInterface {
    $url = self::PUBLIC_DATASET_URL . '/' . $dataset;
    $options = [
      'query' => [
        'locations' => implode('|', $locations),
        'interpolation' => 'cubic',
      ],
      'timeout' => self::REQUEST_TIMEOUT_SECONDS,
      'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
    ];
    for ($attempt = 1; ; $attempt++) {
      $this->pacer->waitForRequestSlot();
      try {
        $response = $this->httpClient->request('GET', $url, $options);
      }
      catch (\Throwable $exception) {
        if ($attempt < self::MAX_ATTEMPTS && $this->isTransientException($exception)) {
          $this->pacer->backoff($attempt);
          continue;
        }
        throw new \RuntimeException(
          'district_elevation_provider_request_failed:' . $exception->getMessage(),
          0,
          $exception,
        );
      }
      $status = $response->getStatusCode();
      if ($status === 200) {
        return $response;
      }
      if ($attempt < self::MAX_ATTEMPTS && $this->isTransientStatus($status)) {
        $this->pacer->backoff($attempt, $this->retryAfterSeconds($response->getHeaderLine('Retry-After')));
        continue;
      }
      throw new \RuntimeException('district_elevation_provider_http_' . $status);
    }
  }

  private function isTransientStatus(int $status): bool {
    return $status === 429 || ($status >= 500 && $status <= 599);
  }

  private function isTransientException(\Throwable $exception): bool {
    if ($exception instanceof RequestException && $exception->getResponse() !== NULL) {
      return $this->isTransientStatus($exception->getResponse()->getStatusCode());
    }
    return TRUE;
  }

  private function retryAfterSeconds(string $value): ?float {
    $value = trim($value);
    if ($value === '') {
      return NULL;
    }
    if (is_numeric($value)) {
      return max(0.0, (float) $value);
    }
    $timestamp = strtotime($value);
    if ($timestamp === FALSE) {
      return NULL;
    }
    return max(0.0, (float) ($timestamp - time()));
  }

}
