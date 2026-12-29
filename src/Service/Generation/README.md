# Generation Services

This directory contains generation coordination and district-generation
building blocks. The top-level generation services for campaigns, dungeons,
rooms and quests remain in `src/Service/`; this guide focuses on the
district-oriented pipeline and its boundaries.

## District pipeline

- `DistrictGenerationCoordinator` provides read-only preview/readiness and
  creates or resumes persisted generation receipts.
- `DistrictJobLedger` and the job executor/dispatcher track durable job state
  and route work to the appropriate executor. A transient ledger/queue lock
  contention raises `DistrictJobBusyException` (`district_job_busy` or
  `forest_cave_district_busy`), which is always a retryable in-progress state
  (message `District Generating — please wait.`) and is never persisted as
  `FAILED` or `BLOCKED`.
- `ForestCaveDistrictQueue` owns campaign-private forest/cave generation on the
  dedicated `dungeoncrawler_content.forest_cave_district` queue, including
  `enqueueInitial()`, `process()`, status reads, stale-pending recovery, and
  explicit `retryFailed()`.
- Authored canonical district copies load through
  `NativeH3DistrictLoader`'s queued authored-copy path
  (`dungeoncrawler_content.authored_district_copy` /
  `AuthoredDistrictCopyQueueWorker`): `materialize()` enqueues instead of
  copying inline, `processQueuedJob()` validates the source and dispatches with
  `defer_ready=TRUE`, and `drainPendingAuthoredCopies()` runs from `hook_cron()`
  as a lost-item safety net. Busy items are re-delivered with
  `DelayedRequeueException(5)` by the authored-copy, forest-cave, and adjacent-copy
  workers.
- `DistrictProfileRegistry` resolves validated profile options from the
  `district_profile` schema.
- `DistrictSurfaceCompiler` combines profile and geographic/elevation inputs
  into district generation artifacts.
- `DistrictGenerationPublishAdapter` delegates publication to
  `DungeonEditorService`, preserving the canonical editor publication boundary.

The geographic input contracts are documented in `config/schemas/README.md`.
H8 region lookup and R14 elevation sampling are separate inputs; see
`data/README.md` and `src/Service/Elevation/README.md`.

## Authority and persistence

Preview/readiness methods are read-only. Receipt creation/resumption and job
execution persist state, so they must not be presented as previews. Generated
artifacts are not published merely because compilation succeeded: publication
must pass through the editor adapter and its validation/authority checks.

Use the current service wiring, route definitions and schemas as the source of
truth for enabled executors and external entry points. A class in this
directory is not by itself evidence that a route or worker is deployed.

Focused generation tests are under `tests/src/Unit/Generation/`.
