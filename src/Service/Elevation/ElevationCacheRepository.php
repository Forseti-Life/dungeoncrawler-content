<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Elevation;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Persists and classifies cached R14 elevation samples.
 *
 * Cache rules:
 * - Keyed strictly by canonical lowercase H3 R14 index.
 * - Miss: no row or non-numeric elevation_meters.
 * - Fresh: numeric row with unknown timestamp (fetched_at <= 0, legacy rows)
 *   or age within TTL_SECONDS.
 * - Stale: numeric row with an explicit fetched_at older than TTL_SECONDS.
 *
 * This repository never calls an elevation provider; the caller owns the
 * provider boundary and writes normalized samples via store().
 */
final class ElevationCacheRepository {

  public const TABLE = 'dungeoncrawler_content_elevation_r14_lookup';
  public const TTL_SECONDS = 2592000;

  public const STATE_MISS = 'miss';
  public const STATE_FRESH = 'fresh';
  public const STATE_STALE = 'stale';

  public function __construct(
    private readonly Connection $database,
    private readonly int $ttlSeconds = self::TTL_SECONDS,
  ) {}

  /**
   * Load a cached sample for a single R14 H3 cell.
   *
   * @return array{h3_index_r14: string, elevation_meters: float, dataset: ?string, resolution_meters: ?float, vertical_datum: ?string, fetched_at: ?int}|null
   *   Normalized cache entry, or NULL on miss.
   */
  public function read(string $h3Index): ?array {
    $h3Index = $this->normalizeKey($h3Index);
    $row = $this->database->select(self::TABLE, 'e')
      ->fields('e', ['elevation_meters', 'dataset', 'resolution_meters', 'vertical_datum', 'fetched_at'])
      ->condition('h3_index_r14', $h3Index)
      ->range(0, 1)
      ->execute()
      ->fetchAssoc();
    if (!is_array($row) || !is_numeric($row['elevation_meters'] ?? NULL)) {
      return NULL;
    }
    return [
      'h3_index_r14' => $h3Index,
      'elevation_meters' => (float) $row['elevation_meters'],
      'dataset' => isset($row['dataset']) ? (string) $row['dataset'] : NULL,
      'resolution_meters' => isset($row['resolution_meters']) && is_numeric($row['resolution_meters'])
        ? (float) $row['resolution_meters']
        : NULL,
      'vertical_datum' => isset($row['vertical_datum']) ? (string) $row['vertical_datum'] : NULL,
      'fetched_at' => isset($row['fetched_at']) && is_numeric($row['fetched_at'])
        ? (int) $row['fetched_at']
        : NULL,
    ];
  }

  /**
   * Classify a cache entry as fresh, stale, or miss.
   *
   * @param array{h3_index_r14: string, elevation_meters: float, dataset: ?string, resolution_meters: ?float, vertical_datum: ?string, fetched_at: ?int}|null $entry
   *   Entry returned by read().
   */
  public function classify(?array $entry, ?int $now = NULL): string {
    if ($entry === NULL || !is_numeric($entry['elevation_meters'] ?? NULL)) {
      return self::STATE_MISS;
    }
    $fetchedAt = isset($entry['fetched_at']) && is_numeric($entry['fetched_at'])
      ? (int) $entry['fetched_at']
      : 0;
    if ($fetchedAt <= 0) {
      return self::STATE_FRESH;
    }
    $now ??= time();
    return ($now - $fetchedAt) <= $this->ttlSeconds
      ? self::STATE_FRESH
      : self::STATE_STALE;
  }

  /**
   * Store a normalized provider sample for its R14 cell.
   */
  public function store(ElevationPointResult $result, ?int $fetchedAt = NULL): void {
    $h3Index = $this->normalizeKey($result->h3Index);
    $this->database->merge(self::TABLE)
      ->keys(['h3_index_r14' => $h3Index])
      ->fields([
        'elevation_meters' => $result->elevationMeters,
        'dataset' => $result->dataset,
        'resolution_meters' => $result->resolutionMeters,
        'vertical_datum' => $result->verticalDatum ?? 'provider-native',
        'fetched_at' => $fetchedAt ?? time(),
      ])
      ->execute();
  }

  private function normalizeKey(string $h3Index): string {
    $h3Index = strtolower(trim($h3Index));
    if (H3SpatialHelper::h3CellResolution($h3Index) !== H3SpatialHelper::TACTICAL_RESOLUTION) {
      throw new \InvalidArgumentException('district_elevation_requires_r14');
    }
    return $h3Index;
  }

}
