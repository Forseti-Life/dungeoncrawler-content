<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Elevation;

/**
 * Resolves ground elevation samples for canonical H3 cells.
 */
interface ElevationProviderInterface {

  /**
   * Return the provider identifier stored with elevation samples.
   */
  public function source(): string;

  /**
   * Select the provider dataset for a geographic point.
   */
  public function datasetForPoint(float $latitude, float $longitude): string;

  /**
   * Return the horizontal resolution, in meters, for a dataset.
   */
  public function resolutionMeters(string $dataset): float;

  /**
   * Fetch elevation samples for one caller-sized batch of H3 cells.
   *
   * @param list<string> $h3_indexes
   *   Canonical H3 indexes.
   * @param string $dataset
   *   Dataset previously returned by datasetForPoint().
   *
   * @return array<string, \Drupal\dungeoncrawler_content\Service\Elevation\ElevationPointResult>
   *   Samples keyed by canonical H3 index.
   */
  public function fetchElevations(array $h3_indexes, string $dataset): array;

}
