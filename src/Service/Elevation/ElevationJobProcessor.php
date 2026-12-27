<?php

declare(strict_types=1);

namespace Drupal\dungeoncrawler_content\Service\Elevation;

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

/**
 * Claims and processes one elevation job exactly once.
 */
final class ElevationJobProcessor {

  private const PROVIDER_BATCH_SIZE = 100;

  public function __construct(
    private readonly ElevationJobLedger $ledger,
    private readonly ElevationCacheRepository $cache,
    private readonly ElevationProviderInterface $provider,
  ) {}

  /**
   * Claim a pending job and resolve its R14 district cells in batches.
   *
   * @return array{processed:bool,status:string|null,result_ref:string|null,error:string|null,cells?:int}
   *   Processing outcome. Missing and already-terminal jobs are skipped
   *   without provider calls; busy claims propagate as an exception.
   */
  public function processOnce(array $request): array {
    try {
      $this->ledger->markRunning($request);
    }
    catch (\RuntimeException $exception) {
      $code = $exception->getMessage();
      if ($code === 'elevation_job_missing' || $code === 'elevation_job_transition_invalid') {
        $job = $this->statusOrNull($request);
        return [
          'processed' => FALSE,
          'status' => $job['status'] ?? NULL,
          'result_ref' => $job['result_ref'] ?? NULL,
          'error' => $job['last_error'] ?? NULL,
        ];
      }
      throw $exception;
    }

    try {
      $cells = $this->districtCells((string) $request['district_h3']);
      $resolved = $this->resolveCells($cells);
      if (count($resolved) !== count($cells)) {
        throw new \RuntimeException('district_elevation_incomplete');
      }
      $result_ref = 'district-elevation:' . $request['district_h3'];
      $this->ledger->markReady($request, $result_ref);
      return [
        'processed' => TRUE,
        'status' => ElevationJobLedger::STATUS_READY,
        'result_ref' => $result_ref,
        'error' => NULL,
        'cells' => count($cells),
      ];
    }
    catch (\Throwable $exception) {
      try {
        $this->ledger->markFailed($request, $this->failureDiagnostic($exception));
      }
      catch (\Throwable) {
        // Preserve the original resolution failure.
      }
      throw $exception;
    }
  }

  /**
   * Enumerate the canonical R14 cells for a district's R10 center anchor.
   *
   * @return list<string>
   */
  private function districtCells(string $district_h3): array {
    $center = H3SpatialHelper::h3CellCenter($district_h3);
    $anchor = H3SpatialHelper::latLngToH3Index(
      (float) $center['latitude'],
      (float) $center['longitude'],
      H3SpatialHelper::TACTICAL_RESOLUTION,
    );
    if (H3SpatialHelper::h3CellParent($anchor, H3SpatialHelper::DISTRICT_RESOLUTION) !== $district_h3) {
      throw new \DomainException('district_cell_center_parent_mismatch');
    }
    return H3SpatialHelper::districtTacticalCells($anchor);
  }

  /**
   * Resolve cell elevations, serving fresh cache and batching provider calls.
   *
   * @param list<string> $cells
   *
   * @return array<string,float>
   */
  private function resolveCells(array $cells): array {
    $resolved = [];
    foreach (array_chunk($cells, self::PROVIDER_BATCH_SIZE) as $batch) {
      $missing = [];
      foreach ($batch as $cell) {
        $entry = $this->cache->read($cell);
        if ($this->cache->classify($entry) === ElevationCacheRepository::STATE_FRESH) {
          $resolved[$cell] = (float) $entry['elevation_meters'];
        }
        else {
          $missing[] = $cell;
        }
      }
      if ($missing === []) {
        continue;
      }

      $first = H3SpatialHelper::h3CellCenter($missing[0]);
      $dataset = $this->provider->datasetForPoint(
        (float) $first['latitude'],
        (float) $first['longitude'],
      );
      $points = $this->provider->fetchElevations($missing, $dataset);
      foreach ($missing as $cell) {
        $point = $points[$cell] ?? NULL;
        if (!$point instanceof ElevationPointResult) {
          throw new \RuntimeException('district_elevation_provider_missing_value:' . $cell);
        }
        $this->cache->store($point);
        $resolved[$cell] = $point->elevationMeters;
      }
    }
    return $resolved;
  }

  private function statusOrNull(array $request): ?array {
    try {
      return $this->ledger->status(
        (int) $request['campaign_id'],
        (string) $request['world_id'],
        (int) $request['level_id'],
        (string) $request['district_h3'],
      );
    }
    catch (\Throwable) {
      return NULL;
    }
  }

  private function failureDiagnostic(\Throwable $exception): string {
    $message = trim($exception->getMessage());
    if ($message === '') {
      $message = $exception::class;
    }
    $diagnostic = trim(mb_strcut($message, 0, 1000, 'UTF-8'));
    return $diagnostic === '' ? 'district_elevation_failed' : $diagnostic;
  }

}
