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
- `ForestCaveDistrictQueue` owns forest/cave district work, including
  `enqueueInitial()`, `process()`, status reads, stale-pending recovery, and
  explicit `retryFailed()`. New district work is submitted to the shared
  `dungeoncrawler_content.district` queue.
- `ForestCaveCanonicalPublisher` publishes generated forest/cave candidates
  through the room and dungeon editor services before campaign copies or actor
  population are committed. Existing published tuples are reused.
- `ForestCaveDistrictProvisioner` adapts its district layout for
  `DistrictPopulationInterface`. `DistrictPopulationService` uses the shared
  actor candidate, placement, and instantiation pipeline, with the existing
  Forest/Cave rule and receipt storage. Site generation inside a district is
  separate and does not call this population service.
- Authored canonical district copies load through
  `NativeH3DistrictLoader`'s queued authored-copy path. `materialize()` enqueues
  instead of copying inline, and `processQueuedJob()` validates the source and
  dispatches with `defer_ready=TRUE`.
- `DistrictQueueSubmission` inserts work transactionally and schedules the
  one-shot launcher only after commit. `scripts/run-district-queue-once.sh`
  acquires an exclusive lock and runs `scripts/drain-district-queue.php`; the
  shared worker dispatches authored-copy, forest/cave, adjacent-copy, and
  campaign-initialization items to their existing handlers.
- Forest/cave campaign creation returns with initialization pending. The
  shared queue worker provisions its starting district, then persists the
  ready or failed phase; the campaign tavern route displays that state.
- Busy items are re-delivered with `DelayedRequeueException(5)` by their
  workers. The old dedicated forest/authored queue consumers and cron recovery
  paths remain until their existing queued items are migrated and cutover is
  explicitly completed.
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

## Future enhancement backlog

The following are roadmap items, not current behavior:

- **Conditional local terrain and obstacle transitions.** Support profile-level
  probabilities based on neighboring R14 cells, for example
  `P(tree | nearby trees, protected path, terrain)`, instead of selecting
  forest wall and grass cells only from global district percentages.
- **Cross-district R14 edge continuity.** Let same-level adjacent R10
  districts exchange matching edge constraints so terrain and biome patterns
  continue across a border. Current border handling validates/protects route
  endpoints; it does not inspect the neighboring district's edge terrain.
- **Tunable spatial distribution.** Expose a profile choice between clustered,
  dispersed, and mixed obstacle placement while retaining seeded
  reproducibility, global ratios, and passable connectivity.
- **Profile-aware obstacle semantics.** Materialize generated obstacle
  descriptions as canonical placeable definitions with renderable assets,
  instead of representing every blocked forest cell only as wall terrain.
- **Biome and elevation continuity.** Propagate compatible biome/elevation
  transitions across district edges without weakening the canonical R14
  identity, route, or level-transition contracts.
- **Parity and perceptual validation.** Add fixtures that verify deterministic
  output, connected passability, edge compatibility, and visibly meaningful
  seed variation, not just matching aggregate percentages or changed hashes.

Current forest generation uses global 20% wall/obstacle and 40% grass targets
plus seeded region selection. Its use of neighboring R14 cells is currently
topological: connectivity, protected routes, and transition endpoints. It is
not a conditional-neighbor biome model.
