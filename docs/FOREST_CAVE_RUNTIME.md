# Generated forest campaign runtime

Read the cross-layer requirements in
[H3_VERTICAL_STACK_CONTRACT.md](H3_VERTICAL_STACK_CONTRACT.md). This runtime
document covers the implemented forest/cave profile; the stack contract is the
source for canopy, tower, bridge, support, and future positive-level work.

The campaign creation form offers an opt-in generated forest. It requires an
explicit world ID, lowercase H3 resolution 10 starting cell, seed, and party
level (1–30). The equivalent `CampaignInitializationService::initializeCampaign`
source is:

```php
[
  'kind' => 'forest_cave',
  'world_id' => $world_id,
  'district_h3' => $district_h3,
  'seed' => $seed,
  'party_level' => $party_level,
  'population_rule' => ForestCaveDistrictQueue::POPULATION_RULE,
]
```

The source snapshot is campaign-owned; it is not published to the shared
authored dungeon library. The existing district copy service projects the compiled surface into campaign
tables. Initial readiness and confirmed movement flow through
`DistrictPredictivePrefetchService`, which schedules two native R10 rings.
The queue consumer processes each item without recursively expanding more
neighbors.
Job status is available through `ForestCaveDistrictQueue::status()`. Cron
recovers stale pending queue insertions; failed jobs remain explicitly failed.
Canonical failures retain bounded JSON `{code, findings}` in `last_error`.
After resolving the cause, explicitly call
`ForestCaveDistrictQueue::retryFailed($campaign_id, $world_id, $level_id, $district_r10)`.
Only failed jobs are eligible; the saved request, seed and population policy
remain unchanged and the retry is enqueued on the dedicated core worker.

The Forest/Cave provisioner calls `DistrictPopulationInterface::populate(...)`
through `dungeoncrawler_content.district_population`. The previous
`dungeoncrawler_content.forest_cave_population` service ID is an alias for the
same instance. The service uses the shared
`ActorCandidateResolver` -> `ActorPlacementPlanner` ->
`ActorInstantiationService` pipeline. It never invokes a text or image model.
The seeded candidate receipt, placement plan, instantiation receipt, and
canonical-reuse metrics are stored in `dc_forest_cave_population`. Missing
canonical coverage records a `canonical_coverage_missing` warning and an empty
population; catalog enrichment is an operator/background concern.

Catalog gaps are filled forward through an operator lane:

```sh
drush dc:canonical-actor-coverage --profile=forest --level=1 --owner=1
drush dc:canonical-actor-coverage --profile=cave --level=1 --owner=1
```

The command publishes one eligible actor version and portrait before it becomes
selectable. It is never called by district generation.

The deployed queue wrapper needs no model credential. It acquires a short-lived
scheduler lock and launches `DC_DISTRICT_CONSUMERS` one-item queue consumers
(default 6), preserving DatabaseQueue FIFO claim order while allowing unrelated
districts to execute in parallel.

```sh
/bin/bash /home/ubuntu/forseti.life/dungeoncrawler-content/scripts/run-forest-cave-queue.sh
```

The installed managed schedule runs both queue wrappers every five minutes and
tags their output for syslog:

```cron
*/5 * * * * /home/ubuntu/forseti.life/dungeoncrawler-content/scripts/run-authored-copy-queue.sh 2>&1 | logger -t dungeoncrawler_authored_copy_queue
*/5 * * * * /home/ubuntu/forseti.life/dungeoncrawler-content/scripts/run-forest-cave-queue.sh 2>&1 | logger -t dungeoncrawler_forest_cave_queue
```

The wrapper executes Drush only; generation, readiness, diagnostics, and retry
remain owned by the existing core worker. The underlying consumers are:

```sh
drush queue:run dungeoncrawler_content.forest_cave_district --time-limit=50 --items-limit=1 --lease-time=120
drush queue:run dungeoncrawler_content.authored_district_copy --time-limit=50 --lease-time=120
```

Both wrappers use `flock` for scheduling overlap protection. The forest wrapper
holds that lock only for the dispatch tick while independent consumers process.

## Missing districts, authored-copy queue, and move gate

Viewing the map never independently generates content. For an initialized
generated world, the two-ring predictive planner prepares adjacent generated
districts automatically under the campaign's original generation consent. The
initial district schedules ring 1 and ring 2 before the campaign is ready. The
manual path remains for destinations outside that consent or after an explicit
retry. When a missing level-0 destination is in range, the scope status reports
`generation_required: true`,
`generation_available: true`, `targetH3` (a representative R14 cell),
`source_mode: generated`, `generation_path: forest_level0`, and an unavailable
`provisional_cost`. The map-status strip shows a `Generate…` button and the
action log/chat shows a Generate choice prompt. Both call
`POST .../district/generate` with `{targetH3, acknowledge: true}` after explicit
approval. Missing destinations on other levels or while the actor is in an
active encounter report `generation_available: false`.

The generate endpoint is idempotent: a repeated request while generation is
active, or a transient ledger/queue lock contention, returns `202` with
`{success: true, queued: true}`. Busy-token exceptions
(`DistrictJobBusyException`: `district_job_busy`, `forest_cave_district_busy`)
are treated as retryable in-progress states and are never persisted as `FAILED`
or `BLOCKED`. Queue workers (`ForestCaveDistrictQueueWorker`,
`AuthoredDistrictCopyQueueWorker`, `AdjacentDistrictCopyQueueWorker`) convert a
busy exception into `DelayedRequeueException` with a 5-second delay so core
queue processing re-delivers the item instead of failing it.

Canonical authored districts that are missing from a campaign are copied
through `NativeH3DistrictLoader::materialize()` as a `PENDING` job enqueued on
`dungeoncrawler_content.authored_district_copy` (`AuthoredDistrictCopyQueueWorker`).
`NativeH3DistrictLoader::processQueuedJob()` validates the canonical source and
dispatches the copy with `defer_ready=TRUE`; the later materialization pass
indexes and connectorizes it before marking the job ready.
`hook_cron()` runs `NativeH3DistrictLoader::drainPendingAuthoredCopies()` as a
safety net for pending rows whose queue item was lost. The legacy adjacent-copy
queue remains a separate compatibility path.

While a destination district is loading or generating, the move endpoint
rejects native `targetH3` movement with retryable `503`:
`code: district_generating` with `error: District Generating — please wait.`
when a job is active, or `code: district_loading` otherwise, both carrying
`Retry-After`, `retryAfter`, `retryCursor`, and the district envelope. Failed
destinations return `503` `district_failed`; blocked destinations return `409`
`district_blocked`; missing destinations return `404` `district_missing`;
unsupported vertical/out-of-neighborhood destinations return `409`
`district_not_applicable_vertical` or `district_not_applicable`. The map UI
treats `district_loading` and `district_generating` as loading rather than a
gameplay error, shows the please-wait message, and retries after the advertised
delay.

Selected vertical transitions materialize both adjacent signed levels and
their populations in the same transaction. Level zero is forest and any nonzero
signed level is cave, so a district can open upward to `level_id + 1` or
downward to `level_id - 1`; a vertical component may span both directions across
zero. Each opening uses one shared variable-length profile on both layers,
protected in both campaign-private source snapshots. The path length is selected
between 5 and 20 cells by the canonical forest/cave profile: the upper layer
descends `0` to `-20` ft and the matching lower layer ascends `+20` to `0` ft,
with no adjacent H14 edge changing by more than 5 ft. Generated transition cells retain their normal forest or cave terrain;
transition metadata and elevation overrides, rather than `stairs` terrain,
identify the path. Profiles interpolate the 20-ft delta across the actual
5–20-cell path in whole-foot values; the terminal path cell is the shared H3
transfer point.

`ConnectorDefinitionService` checks both snapshots and runtime mappings before
projecting reciprocal `one_way` connectors with kind `elevation_transition`.
Native movement resolves the matching passable connector at that terminal,
enforces its `allowed_movement_modes`, and records the connector identity and
transition kind in the destination. Horizontal district movement needs no
connector. Generated vertical components are bounded to 32 districts and
provisioned in descending level order.

Automatic prompt processing uses the managed five-minute wrapper schedules
above, preserving all other cron entries. The forest queue worker has no cron
annotation; the managed wrapper is its sole scheduler. Generated enqueue and
stale-job recovery use only the dedicated forest queue; authored canonical
copies use the dedicated authored-copy queue; the legacy adjacent-copy queue
remains a separate compatibility path.
