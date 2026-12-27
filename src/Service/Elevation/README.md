# Elevation Services

This directory implements the cached elevation provider, job ledger and job
processor used by district generation. The district elevation profile service
and Drupal queue worker live outside this directory. Region classification is
handled separately by `GeographicRegionResolver`; see `data/README.md`.

## Components

- `ElevationProviderInterface` defines the provider contract;
  `OpenTopoDataElevationProvider` calls the public OpenTopoData API, selecting
  NED10m for the configured US bounds, Eudem25m for the configured Europe
  bounds, and Mapzen elsewhere. Requests are batched, paced and retried for
  bounded transient failures.
- `ElevationCacheRepository` stores R14 elevation results. Cache entries
  expire after 30 days; entries without a fetch timestamp are treated as fresh
  for compatibility.
- `ElevationJobLedger` records job state, and `ElevationJobProcessor`
  claims and processes one ledger-backed job at a time.

`src/Service/DistrictElevationService.php` resolves the district's R14 cells,
uses the cache/provider, and builds the elevation profile. It uses five-foot
relative steps centered on the district median, clamps relative values to -20
through +20 feet, retains sampled absolute elevations in meters, and leaves
authored elevation overrides untouched.

`src/Plugin/QueueWorker/DistrictElevationQueueWorker.php` enqueues and
processes district elevation work through Drupal's queue system, then
synchronizes the job result with the generation receipt. It currently resolves
elevations through `DistrictElevationService`; it is distinct from the
ledger-backed `ElevationJobProcessor` service.

## Operational boundary

Queue work is asynchronous and provider-backed; a successful enqueue is not a
completed elevation result. Inspect job status/readiness before relying on
elevation-dependent generation. Provider/cache failures should remain visible
to the job caller rather than being interpreted as valid elevation data.

Focused provider, cache, ledger and processor tests live under
`tests/src/Unit/Service/Elevation/`. The queue worker test is
`tests/src/Unit/Generation/DistrictElevationQueueWorkerTest.php`.
