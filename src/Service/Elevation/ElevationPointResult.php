<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Elevation;

/**
 * Immutable normalized elevation sample for one canonical H3 cell.
 */
final class ElevationPointResult {

  public function __construct(
    public readonly string $h3Index,
    public readonly float $elevationMeters,
    public readonly string $source,
    public readonly string $dataset,
    public readonly float $resolutionMeters,
    public readonly ?string $verticalDatum = NULL,
  ) {}

  /**
   * Return the normalized cache representation of the sample.
   *
   * @return array{h3_index: string, elevation_meters: float, source: string, dataset: string, resolution_meters: float, vertical_datum: ?string}
   */
  public function toArray(): array {
    return [
      'h3_index' => $this->h3Index,
      'elevation_meters' => $this->elevationMeters,
      'source' => $this->source,
      'dataset' => $this->dataset,
      'resolution_meters' => $this->resolutionMeters,
      'vertical_datum' => $this->verticalDatum,
    ];
  }

}
