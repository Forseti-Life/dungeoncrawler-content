# H3 resolution, object scope, and map lifecycle delivery plan

Updated: 2026-12-03

Status: P1 discovery, P2 contracts, P3.1 matrix, P4.1 policy and P8.1
migration specification complete; runtime implementation is gated.
Completed packages: 2/9. Completed leaf chunks: 10/22 (45% by chunk count,
not an effort estimate).

## Authority and boundaries

This is the delivery tracker for the player-selected H3 resolution and scope
effort. It extends, rather than replaces with a competing implementation,
[the existing placement reconciliation design](H3_PLACEMENT_TARGET_ARCHITECTURE_AND_RECONCILIATION_PLAN.md).
Current evidence, unresolved contracts, and validation observations live in
[the spatial object register](H3_SPATIAL_OBJECT_REGISTER.md).
Writer-audit dispositions live in [the mutation audit](H3_SPATIAL_MUTATION_AUDIT.md);
repeatable synthetic measurements live in [the offline baseline](H3_SCOPE_BASELINE.md).
The specified instance identity and containment rules are in
[the identity contract](H3_SPATIAL_IDENTITY_CONTRACT.md).
Placement authority, frames and units are in
[the coordinate contract](H3_SPATIAL_COORDINATE_CONTRACT.md); geometry roles,
candidate completeness and native capability gates are in
[the coverage contract](H3_SPATIAL_COVERAGE_CONTRACT.md).
Owner routing, publication transactions and invalidation are in
[the mutation contract](H3_SPATIAL_MUTATION_CONTRACT.md); audience,
remembered-knowledge and gameplay disclosure are in
[the policy contract](H3_SPATIAL_POLICY_CONTRACT.md).
Storage, numeric enclosures, resolutions and budgets are selected in
[the matrix contract](H3_PLACEMENT_MATRIX_CONTRACT.md), with
[isolated native/oracle evidence](H3_SPATIAL_NATIVE_QUALIFICATION.md).
Migration slices, physical field/key choices and cutover/retirement gates are
specified in
[the migration plan](H3_SPATIAL_MIGRATION_AND_CUTOVER_PLAN.md).

The user approved finalizing this plan and starting the work. The first
increment is documentation and read-only discovery. Do not edit runtime code,
run migrations, repair production rows, or deploy before the applicable
terminal contracts and validation cases below are resolved.

The older placement proposal is not evidence that a migration is unfinished:
actor and connector H3 fields already exist in source. Its startup repair and
fallback suggestions must not override current strict-contract rules.
Invalid placement must produce an explicit producer/consumer error, not a
fabricated coordinate or a success-shaped fallback.

## End goal and invariant decisions

G0: a player selects a supported H3 resolution and a bounded X-ring region
around their server-resolved actor. All eligible spatial objects load, render,
and unload according to policy without changing gameplay truth.

- Preserve one placement authority and one spatial indexing foundation.
- Keep authoring precision, display resolution, and gameplay scale distinct.
- Exact tactical entities reference stable room-owned cells. Owner geometry
  and the room transform derive coordinates/H3; res14 is not a unique cell ID
  or a gameplay metric. C01 explicitly supersedes the older H3-only proposal.
- A coarse-authored region has an extent, not an invented exact res14 point.
- Parent membership, geometric coverage, discovery, display, interaction, and
  simulation are different concepts.
- Server authorization precedes serialization and aggregation. Client fog is
  presentation, not an access boundary.
- A res14 index has coarser parents but no uniquely determined res15 child.
- H3 steps are not tactical steps. Do not infer game distance from ring count.
- Unloading client data never deletes persistent objects or stops simulation.
- Managed mutations publish owner facts, dependent memberships, readiness and
  receipts in one bounded synchronous transaction. Current async hydration
  enqueue is disabled; retire its remaining cron worker at cutover. Normal
  scope reads never repair or materialize placement.
- Use original project-authored fixtures and isolated functional validation.
  Do not default to a full regression run or production mutation.

## Work tracking contract

Each chunk has a stable ID, direct prerequisites, status, deliverable, edit
boundary, and validation IDs. Status is `planned`, `ready`, `in_progress`,
`blocked`, or `complete`. An ordinary unmet prerequisite means `planned`,
not an escalation. `blocked` requires a specific external obstacle.

`ready` requires completed prerequisites, resolved incoming contract decisions,
identified producer/consumer boundaries, and a runnable validation approach.
A specification chunk resolves its own named design questions; it need not
have its own deliverable written before it can become ready.
`complete` requires linked evidence satisfying acceptance, not just edits.

When a dependency is discovered:

1. Add a finding with source evidence to the register.
2. Add or refine a leaf chunk and its direct dependency edges below.
3. Update affected validation cases and downstream readiness.
4. Record the change in the progress log; reopen invalidated completions.

Do not silently expand a chunk or renumber existing IDs. Split new work into
new IDs. Source line numbers are discovery anchors, not immutable identities;
retain class/method names when updating evidence.

## Reverse dependency tree

Read this from the finished experience toward its prerequisites:

```text
G0: usable, correct multi-resolution map
  P0 implementation source/runtime gates <- canonical/live source reconciliation
    + approved H3/GMP provisioning
  P7 UI integration <- P6 client lifecycle <- P5 server scope
  P7 UI design <- P4 policies + P2 coordinate/identity contract
  P5 server scope <- P3 placement matrix + P4 policies + P1 baseline
  P3 placement matrix <- P2 coordinate/identity/coverage contract
  P3 indexing contract <- P2 mutation/invalidation authority
  P4 policies <- P1 object coverage + P2 coordinate/identity contract
  P2 contracts <- P1 source inventory and writer/lifecycle closure
  P8 migration plan <- P1 inventory + P2 contracts + P3 matrix selection
  P8 cutover acceptance <- P3 + P4 + P5 + P6 + P7
```

P8 planning is not a prerequisite of itself: P8.1 plans reconciliation before
implementation; P8.2 accepts the finished cutover.

## P0 - Runtime source and dependency gates

Package status: blocked.

### P0.1 - Reconcile the canonical and live implementation baseline

- Status: blocked.
- Depends on: none.
- Deliverable: establish the implementation baseline before runtime edits or
  deployment. Reconcile the tracked monorepo module with the module currently
  loaded from the public-checkout symlink; account for every relevant
  difference and preserve the public checkout's uncommitted changes. Confirm
  the accepted integration path before treating a monorepo deployment as safe.
- Boundary: read-only comparison until the release/source owner approves the
  reconciliation; no deploy, overwrite, reset, or unreviewed backport.
- Validation: V18.
- Blocker: the live public checkout and tracked monorepo source are not in
  parity. Several policy/map files differ, and some policy seams present in
  the live checkout do not exist in the monorepo module.

### P0.2 - Establish the H3/GMP runtime provisioning path

- Status: blocked.
- Depends on: P3.1, P8.1.
- Deliverable: obtain an approved, reproducible H3 artifact and GMP
  provisioning and forward-recovery path for both CLI PHP and web PHP, including ABI
  verification and runtime restart/reload requirements.
- Boundary: define and validate the path in isolation; do not install system
  dependencies on the shared site or trigger production deployment.
- Validation: V19.
- Blocker: GMP is absent from the active PHP runtime, and the inspected
  deployment workflow does not provision native libraries or PHP extensions.

## P1 - Object inventory and baseline

Package status: complete.

### P1.1 - Establish the source-backed discovery register

- Status: complete.
- Depends on: none.
- Deliverable: register O01-O12, findings F01-F11, current runtime entry
  points, and reproducible offline observations E01-E02.
- Boundary: documentation and read-only source/pure-function probes.
- Validation: V01 initial source coverage; E01 and E02 recorded in register.
- Evidence: `H3_SPATIAL_OBJECT_REGISTER.md`. This is an initial register,
  not a claim that every producer/write site has been audited.

### P1.2 - Close producer, lifecycle, and identity coverage

- Status: complete.
- Depends on: P1.1.
- Deliverable: for each O entry, enumerate create/move/rotate/resize/
  transfer/destroy/expire writers, storage, consumers, and identity provenance.
  Classify room-only and contained records explicitly. Review dynamic and
  indirect writers; do not treat a literal text search as completeness proof.
- Boundary: read-only audit; consult the existing actor writer register before
  proposing actor changes. Include import, generated content, quest loot,
  canonical publication, and campaign materialization.
- Validation: V01 closure. Every candidate is classified, deferred with an
  explicit owner/dependency, or excluded with a reason.
- Evidence: `H3_SPATIAL_MUTATION_AUDIT.md`, A01-A07, O01-O12 lifecycle/
  consumer closure and the exact 295-site/75-file literal appendix.
  Constant/dynamic/import/replay/overlay/historical paths are classified
  with downstream contract/migration owners and validation. Closure is of
  the observed producer classes, not proof every live row conforms or that
  a future writer cannot be added. New producers reopen V01 as appropriate.

### P1.3 - Establish scope and resource baselines

- Status: complete.
- Depends on: P1.1.
- Deliverable: original representative fixtures for small rooms, repeated
  room instances, multi-cell buildings, dense districts, and mixed effects;
  record payload size, object/cell counts, and measurement commands.
  Define client memory and latency measurement methodology before selecting
  budgets. Do not label synthetic results as production measurements.
- Boundary: offline fixtures/read-only instrumentation first. Any live
  measurement requiring hydration/writes needs a separate safe execution plan.
- Validation: V02 with fixture identity and repeatable observations.
- Evidence: `H3_SCOPE_BASELINE.md`, five original deterministic fixtures,
  measured counts/bytes and projection timing, source/output hashes, runnable
  documentation example, and client memory/latency measurement protocol.
  Browser measurements and numeric budgets remain P5/P6 acceptance work;
  no production performance claim is made.

## P2 - Coordinate, identity, and extent contract

Package status: complete.

### P2.1 - Specify stable spatial identities and containment

- Status: complete.
- Depends on: P1.2.
- Deliverable: template versus placed-instance identity; composite spatial
  namespace; actor/participant reference mapping; inventory containment and
  split-stack identity; no position/index-derived mutable-object identities.
- Boundary: contract first; list exact schema/writer/caller edits afterward.
- Validation: V03.
- Evidence: `H3_SPATIAL_IDENTITY_CONTRACT.md`, I01-I07, terminal edit
  requirements ID-E01-ID-E07 and twelve original V03 acceptance examples.
  This completes the specification, not implementation acceptance. Actor
  UUIDs, opaque item IDs, immutable source/runtime bindings and host chains
  are reconciled without a parallel identity registry.

### P2.2 - Resolve room transforms and the shared H3 frame

- Status: complete.
- Depends on: P1.2, P2.1.
- Deliverable: decide whether existing H3 denotes source-cell identity or
  level/world spatial location; specify placement-instance transformation,
  room reuse, floor/elevation, dungeon origins, and strategic/world linkage.
  Reconcile preserved-source-H3, dungeon-recomputed-H3 and source-room-seeded
  conversion H3 rather than indexing them blindly. Reuse
  `RoomPlacementTransformer`, not copied transform math.
- Boundary: coordinate decision and migration requirements before code.
- Validation: V04; resolve F01-F03, F09, F14, F18.
- Evidence: `H3_SPATIAL_COORDINATE_CONTRACT.md`, C01-C07,
  CO-E01-CO-E06 and twelve V04 cases. Original probe: 441 five-foot
  centers occupy 198 res14 cells; 29 direct-res13/parent-res14 differences;
  240 passing shared transform/port vectors. Resolves authority/frame design,
  not live migration or new runtime validation acceptance.

### P2.3 - Specify complete footprint coverage

- Status: complete.
- Depends on: P2.2.
- Deliverable: rules for point anchors, rotated footprints, cell areas,
  room/region extents, connector endpoints, and crossing paths. Prove a
  conservative candidate strategy with exact intersection filtering where
  necessary; no unproven fixed ring-padding heuristic.
- Boundary: geometry contract and finite proof/test cases.
- Validation: V05.
- Evidence: `H3_SPATIAL_COVERAGE_CONTRACT.md`, G01-G06, CV-E01-CV-E06
  and twelve V05 cases. Completeness argument covers anchor-outside
  footprints, role extents and extent-backed objects. P3.1 explicitly
  reopened/respecified G04-G06 after inspecting empirical native bounds:
  certified envelopes now cover every geometry, independent of experimental
  fill. MX03 supplies the enclosure argument and N04 bounded oracle evidence.
  PHP/GMP, database and runtime acceptance remain implementation gates.

### P2.4 - Specify mutation and invalidation authority

- Status: complete.
- Depends on: P1.2, P2.1, P2.2, P2.3.
- Deliverable: map each managed spatial mutation to one existing authority,
  revision boundary and dependent invalidations. Cover publication/import,
  read-time materialization, generic GM/admin writes, actor/participant
  movement, container descendants, stack splits, campaign deletion and
  room-instance transforms. Distinguish state-only updates from membership
  changes; state-only changes may still invalidate presentation or policy.
  Include coordinate/frame revisions, geometry roles, extent-backed
  representation changes and inherited occupied/influence extents.
- Decide which generic operations route through the managed core and which
  are rejected for managed fields. Do not repair stale indexes on a normal
  scope read or add independent actor writes beside the actor facade.
- Boundary: contract and exact caller/transaction edits only. Include crash,
  retry and concurrent mutation behavior before implementing indexing.
- Validation: V07, V17; trace every disposition in the mutation audit.
- Evidence: `H3_SPATIAL_MUTATION_CONTRACT.md`, M01-M10,
  MU-E01-MU-E09 and twenty original V07/V17 acceptance scenarios. Covers
  O01-O12 and audit A01-A07, domain-owned receipts, synchronous outer
  transactions, lifecycle fencing, complete dependent invalidation and
  temporal expiry. Current enqueue is explicitly disabled but its cron worker
  remains registered; retire/disposition legacy delivery under P8.1 rather
  than assume no queued items exist. No new async index repair path is
  proposed. Specification only; actual transaction/
  concurrency behavior and owner migrations remain implementation gates.

## P3 - Resolution reference and placement matrix

Package status: in_progress.

### P3.1 - Specify the matrix and resolution reference

- Status: complete.
- Depends on: P2.1, P2.2, P2.3, P2.4.
- Deliverable: logical matrix fields, uniqueness/query indexes, supported
  resolutions, approximate size references, permitted precision, and
  per-level bounded ring presets. Evaluate extending existing sparse storage
  versus normalized cell-resolution mapping plus object memberships. Select
  one design; do not create an alternate placement store. Specify required
  additions to the existing H3 helper: validated resolution/parent operations,
  bounded grid coverage and the selected geometry-coverage operations.
  Inspect/pin the native ABI in isolation and prove numerical
  enclosures/predicates under G04/G05. Select allocation/publication/query budgets
  and supported frame/resolution combinations, including extent-backed cost.
  Select physical owner/publication/dependency manifest and revision storage
  under M04/M09; include role completeness, host reuse and synchronous
  mutation costs, not just point-parent conversion rows.
- Validation: V06.
- Evidence: `H3_PLACEMENT_MATRIX_CONTRACT.md`, MX01-MX06,
  MX-E01-MX-E06 and twelve V06 cases; `H3_SPATIAL_NATIVE_QUALIFICATION.md`,
  N01-N05 and the original isolated qualification test.
  Selected normalized six-table replacement, direct r0-r15 conversions,
  initial selectable local scopes r9-r15, explicit safety caps and
  snapshot/publication rules. Experimental H3 fill passed bounded samples
  but uses empirical bounds; certified envelopes for all geometry remove
  it from the completeness dependency. No new runtime H3 bridge/library,
  schema migration, GMP installation or deployment was performed.

Logical membership fields: object instance ID, placement revision, spatial
context, H3 resolution, optional geometric anchor and separate lineage,
geometry role and coverage representation (`extent`), with matching
owner/dependency, index-generation and context-publication manifest stamps.
A revision must identify the matching transform, geometry, and indexing
algorithm version. Deduplicate results by object identity.

Geometric anchors at every resolution use the known representative point.
H3 parents provide separate lineage, not guaranteed geometric containment.
Coverage compares geometry with the selected resolution's complete disk
under G04/G05. Every geometry participates in the mandatory envelope query.
Keep object presentation policy out of membership truth. A shared default
cell may reuse conversion rows instead of repeating all conversions per actor.
Large coarse areas must not eagerly expand into enormous descendant sets.

### P3.2 - Implement placement indexing and lifecycle updates

- Status: blocked.
- Depends on: P0.1, P0.2, P3.1, P4.1, P8.1.
- Deliverable: one producer path for membership updates on creation, movement,
  rotation, resizing, transfer, expiry, deletion, and room transform changes.
  Atomically publish matching placement/index revisions; define concurrent
  readers, stale revision rejection, idempotency, and rebuild behavior.
  Implement M01-M10 through existing owners and synchronous provisioning;
  actor movement and generic mutation cannot bypass their domain authority.
- Validation: V06, V07.
- Blocker: the canonical monorepo workspace is safe to edit in isolation, but
  it is not reconciled with the module currently loaded from the public
  checkout (P0.1), and the native H3/GMP runtime path is not provisioned
  (P0.2). Do not start runtime implementation or deploy until both gates pass.

### P3.3 - Validate and backfill the index

- Status: planned.
- Depends on: P3.2.
- Deliverable: non-mutating preflight, explicit invalid-record report,
  deterministic migration, reconciliation checks, and schema/update hooks.
  No invented placement for unresolved room-only records.
- Validation: V07, V16 on isolated data.

## P4 - Object, knowledge, and gameplay policy

Package status: in_progress.

### P4.1 - Specify per-family policies and action envelopes

- Status: complete.
- Depends on: P1.2, P2.1, P2.2, P2.3.
- Deliverable: individual/aggregate/omitted representation per supported
  level; live versus remembered knowledge; field-level permissions; target
  eligibility; lights, terrain, hazards, effects and auras; rules-scale
  actions distinct from display scale. Trace all existing effect scopes.
  Resolve generic light/environment geometry through its owner; define
  vertical/portal policy without inventing level datums or a second engine.
- Validation: V08, V09.
- Evidence: `H3_SPATIAL_POLICY_CONTRACT.md`, PL01-PL05. Selects current
  campaign-party-shared discovery, separate non-actionable remembered
  snapshots, authorization before aggregation, O01-O12 representation
  defaults, all eight effect scopes and resolution-invariant gameplay.
  Current empty-visibility projection behavior is explicitly not adopted as
  a scope permission. Contract cases are specified; runtime acceptance remains
  P4.2/P5.2 work.

### P4.2 - Reconcile policy consumers

- Status: blocked.
- Depends on: P0.1, P4.1, P3.1, P8.1.
- Deliverable: one policy core consumed by projection, targeting, actor
  context, and authorized aggregates; retain existing effect authority.
  Broad server simulation candidates are not serialized player knowledge.
- Validation: V08, V09.

## P5 - Server scope and consistency

Package status: planned.

### P5.1 - Specify the versioned scope protocol

- Status: planned.
- Depends on: P3.1, P4.1, P1.3.
- Deliverable: server actor binding; requested versus accepted scope; snapshot
  identity, request generation, graph/placement/policy/knowledge revisions;
  consistency boundary; completeness and budget responses; permitted deltas
  and removals. Decide replacement versus incremental semantics explicitly.
- Validation: V10, V11.

### P5.2 - Implement scope queries and migrate callers

- Status: planned.
- Depends on: P5.1, P3.3, P4.2, P8.1.
- Deliverable: H3 candidates plus authoritative filters, with display,
  prefetch, interaction and simulation purposes sharing the same foundation.
  Migrate room-depth bootstrap/navigation and dependent AI/chat context
  without sending private simulation data to clients.
- Validation: V05, V08-V11.

## P6 - Client scope lifecycle

Package status: planned.

### P6.1 - Specify reconciliation and resource ownership

- Status: planned.
- Depends on: P5.1, P1.3.
- Deliverable: atomic view replacement, stale-request cancellation/discard,
  selection references, bounded retention/prefetch, authorization revocation,
  and ownership of entities, textures, subscriptions, timers and requests.
  Transport failures remain explicit; contract violations never become
  successful empty scopes. Retained stale content is non-actionable.
- Validation: V12, V13.

### P6.2 - Implement reconciliation and eviction

- Status: planned.
- Depends on: P6.1, P5.2.
- Deliverable: migrate the actual v2 shell/canvas path; dispose unreferenced
  resources without destroying shared assets; respond to movement, teleport,
  floor/instance transfer, object mutation and policy/knowledge changes.
- Validation: V12, V13.

## P7 - Resolution UI and placement workflows

Package status: planned.

### P7.1 - Specify player and authoring behavior

- Status: planned.
- Depends on: P2.1, P2.2, P3.1, P4.1.
- Deliverable: named levels, accepted ring count and approximate coverage,
  separation from pixel zoom, selection/drill-in, loading/stale/error states,
  allowed presets, and precise versus area placement. Distinguish resolution
  changes within a context from explicit floor/world-context navigation;
  synthetic tactical addresses are not world positions.
- Proposed initial behavior: actor-centered scope; panning does not expand
  it; changing levels uses a visible per-level ring preset, not an invisible
  promise of constant physical range. Confirm in the workflow specification.
- Agent and editor placement use the same validated core. Do not add manual
  bulk-placement UI; existing GM agent controls remain the authoring surface
  for bulk/area operations.
- Validation: V14, V15.

### P7.2 - Implement controls and integration

- Status: planned.
- Depends on: P7.1, P6.2.
- Deliverable: accessible controls, explicit waiting dependencies, safe
  selection/action behavior, and placement preview/validation.
  Bump affected ES-module import versions up the existing import chain.
- Validation: V12, V14, V15.

## P8 - Reconciliation and rollout

Package status: in_progress.

### P8.1 - Name migration slices and retirement gates

- Status: complete.
- Depends on: P1.2, P2.1, P2.2, P2.3, P2.4, P3.1, P4.1.
- Deliverable: exact owning schemas, storage, service registrations, writers,
  callers and test seams for each change; actor writer-authority constraints;
  invalid-data disposition; isolated migration verification and retirement
  of superseded logic. Include CO-E01-CO-E06/CV-E01-CV-E06/MU-E01-MU-E09,
  native/GMP dependency rollout, frame/domain/level bindings, actual transaction/
  savepoint/lock behavior, receipt retention, and PL01's audience/context
  knowledge owner and remembered-data disposition. Depends on P3.1's physical
  matrix/manifest/native selection and P4.1's audience/data contract to name
  exact schema changes. Finalize
  before implementation starts; do not install a new native library on the
  shared site to qualify a planning assumption.
- Validation: V01 traceability and V16 migration plan review.
- Evidence: `H3_SPATIAL_MIGRATION_AND_CUTOVER_PLAN.md`, MG01-MG05,
  exact six-table and owner schema targets, ordered M0-M11, invalid-data/
  receipt/forward-repair disposition and isolated gates. Source trace confirms
  installed MySQL implicit-DDL commits, absent SQL foreign-key generation,
  and transaction-object lifetime requirements. P8.1 is complete as a
  specification; native/GMP provisioning remains a non-bypassable P3.2/P8.2
  execution gate. The source workspace is confirmed; production cutover still
  requires reconciling its live module symlink with the monorepo deploy path.

### P8.2 - Execute cutover and acceptance

- Status: planned.
- Depends on: P0.1, P0.2, P3.3, P4.2, P5.2, P6.2, P7.2, P8.1.
- Deliverable: focused verification evidence, measured budgets, integrity
  report, forward-only rollout/repair procedure, and required owning-team release
  approval. No automatic production writes or release from this tracker.
- Validation: V16 plus relevant V01-V15 and V17. Reopen dependent chunks if a gate
  fails. Completion means one supported implementation path remains.

## Validation catalogue

These are planned cases, not claims that tests already exist or passed.
Use existing focused suites where applicable; extend only changed behavior.

- V01: producer/storage/consumer/lifecycle closure for every O entry; compare
  actor changes with `tools/actor-authority/writer-register.json`.
- V02: labeled original fixtures and repeatable payload/cell/object/latency/
  memory baselines; agree numeric budgets before implementing dense scopes.
- V03: stable IDs across movement/reorder; repeated template instances remain
  distinct, including repeated dungeon materialization in one campaign;
  participant-row replacement preserves logical identity; pickup/drop/stack
  split/container transfer have one owner, retry conserves quantity and
  campaign-bound ownership chains reject cycles. Use the twelve acceptance
  examples in `H3_SPATIAL_IDENTITY_CONTRACT.md`.
- V04: transform round trips, rotated/repeated rooms, distinct levels and
  instances, placement frame versus source H3, and physical-unit semantics.
  Use the twelve coordinate-contract cases; distinguish the executed
  counterexample/transform probe from pending new-runtime acceptance.
- V05: anchor outside but footprint inside; boundary-crossing terrain/effect/
  path; H3 pentagons and hierarchy/geometric differences; no missed candidates.
  Use the twelve coverage-contract cases, including certified all-geometry
  envelopes, closed contacts and native-fill-independent discovery.
- V06: coarser parents, native anchors, unsupported finer precision, multi-cell
  deduplication, approximate reference sizes, bounded large-area handling.
  Use MX01-MX06/MX-E01-MX-E06 and the twelve matrix-contract cases.
  N01-N05 records finite native/oracle evidence, not PHP/database acceptance.
- V07: mutation and index atomicity, concurrent revisions, idempotent rebuild,
  stale rows, deletion/expiry, room reflow and transform invalidation.
  Use the twenty mutation-contract V07/V17 scenarios, including crash before/
  after outer commit, native failure, missed notifications and same-second
  changes; specification completeness is not executed concurrency evidence.
- V08: authorization before serialization/aggregation; no hidden count or
  centroid leak; remembered positions do not track live movement.
- V09: identical skill/action/effect outcomes at all display levels; targets
  outside display; moving auras, detached zones, expiry, vertical semantics.
- V10: complete snapshots and valid deltas; version gaps/out-of-order updates
  fail explicitly without replacing the view with false success.
- V11: bounded dense scopes, accepted versus requested radius, no silent
  truncation, cross-instance isolation, permitted adjacent prefetch.
- V12: rapid switching, movement during fetch, teleport, reconnect, failed
  fetch, destroyed shell, revoked access, and superseded responses.
- V13: repeated movement/switching has bounded entities, assets, listeners,
  timers, retained scopes and in-flight work; shared resources remain valid.
- V14: keyboard access, level versus pixel zoom, displayed scope, preserved
  selection/drill-in, unavailable/stale/error explanations, GM/player limits.
- V15: precise placement requires precision; area placement retains extent;
  rotated footprint preview matches server; invalid placement is rejected.
- V16: isolated preflight/backfill/cutover, all callers migrated, old logic
  retired, forward-only recovery and data disposition explicit, release
  evidence recorded. No reverse migration or backup restoration of
  campaign-instance objects is required.
- V17: generic GM/admin and import mutations cannot bypass managed revisions;
  participant delete/reinsert preserves logical actor identity; full versus
  partial stack transfers and container destruction invalidate descendants;
  campaign deletion removes its index namespace; read-time materialization
  cannot publish unmatched placement/index revisions. Exercise failures and
  retries through the same authority, not a compensating scope-read repair.
  Cover disabled enqueue, typed room/object authority, lifecycle fences and
  clock-only expiry without assuming a graph hash certifies all object state.
- V18: compare the production-loaded public checkout with the tracked
  monorepo module; every changed/missing policy or map seam is dispositioned,
  and the accepted source/integration path is recorded without overwriting
  uncommitted changes.
- V19: verify the approved pinned H3 ABI and GMP behavior under both CLI and
  web PHP, including exact uint64/index and geometry numeric round trips,
  restart/reload behavior, forward repair, and an isolated failure-path check.

Existing focused seams include `RoomPlacementTransformerTest`,
`CanonicalRoomProjectionServiceTest`, `CanonicalRoomProjectionSnapshotTest`,
`MapVisualStateProjectorTest`, `HexMapControllerVisualStatePayloadTest`,
`EffectAreaTargetResolverServiceTest`, and `EffectLifecycleServiceTest`.
Their presence is not coverage of the proposed behaviors.

## Progress log and next executable chunk

- 2026-12-03: finalized P1-P8 structure and 19 leaf chunks. Added V01-V16
  and source-backed register. P1.1 complete; no runtime edits.
- 2026-12-03: identified F03 (transformed instances retain source H3), F06
  (room-only items), F08 (room/zone/hex effect scopes), and F09 (synthetic
  geographic frame) as prerequisites, not post-UI cleanup.
- 2026-12-03: checked dependency IDs, prerequisite readiness, graph acyclicity,
  validation catalogue, local document links and source-reference locations.
  These documentation checks do not constitute implementation acceptance.
- 2026-12-03: P1.3 complete with durable original fixtures and reproducible
  offline measurements. P1.2 remains in_progress with bounded remaining
  obligations recorded in `H3_SPATIAL_MUTATION_AUDIT.md`.
- 2026-12-03: added P2.4 and V17 after identifying generic mutation,
  hydration, container-child and participant replacement dependencies.
  P3.1 and P8.1 now require P2.4. The denominator is now 20 leaves: 2 complete.
- 2026-12-03: reran the baseline directly from its documented PHP recipe;
  all five fixture/output hashes, sizes and counts matched the original
  observation. Checked the 20-leaf dependency graph and prerequisite states,
  V01-V17, source-reference locations and document links. These are discovery
  checks, not runtime implementation acceptance.
- 2026-12-03: closed P1.2's indirect/constant/import/GM/historical traces
  (audit A01-A07), added the exact 295-site snapshot and O01-O12 lifecycle/
  consumer dispositions. P1 complete; unresolved implementation contracts
  retain named P2/P4/P8 owners and validation.
- 2026-12-03: specified P2.1, I01-I07, ID-E01-ID-E07 and twelve V03
  acceptance examples. Added F15-F20 for source/runtime identity collisions,
  room-prefixed actor IDs, runtime overlays, conversion H3 seeding, container
  ownership ambiguity and derived connector IDs. Four of twenty leaves
  complete; P2.2 ready. No runtime, schema or production-data changes.
- 2026-12-03: specified P2.2 C01-C07 and P2.3 G01-G06 with twelve
  acceptance cases each and six terminal edit requirements each. E04 proves
  res14 cannot uniquely identify five-foot tactical cells and parent lineage
  differs from direct geometric indexing. E05 identifies absent native
  overlap APIs; P3.1 must qualify a pinned capability and numerical
  enclosures before indexing. Explicitly superseded older H3-only authority.
- 2026-12-03: added actual contract dependencies P2.2<-P2.1,
  P2.4<-P2.3, P4.1<-P2.3 and P8.1<-P2.3. Six of twenty leaves complete;
  P2.4 and P4.1 ready. All completions here are specifications/discovery;
  no runtime, schemas, dependency installations or production data changed.
- 2026-12-03: executed the coordinate recipe from the persisted document;
  counterexamples and all 240 transform/port vectors reproduced. Checked
  contract IDs/cases, local links/source locations, whitespace and the
  20-leaf dependency DAG/status consistency. These checks do not qualify
  the missing native overlap capability or accept the future runtime index.
- 2026-12-03: specified P2.4 M01-M10, MU-E01-MU-E09 and twenty original
  V07/V17 scenarios. Added F25-F29: disabled async enqueue, insufficient
  graph/timestamp certification, transaction/replay composition, clock-driven
  expiry and room-owned placed-object/hazard reconciliation. P2 complete
  as specifications; seven of twenty leaves complete. No runtime edits.
- 2026-12-03: added P8.1<-P3.1: exact migration schemas/retirement slices
  require the physical matrix/manifest and native ABI selection. P3.1 and
  P4.1 are ready; P8.1 remains planned, not implementation-ready merely
  because the P2 contracts are written.
- 2026-12-03: checked seven contract/register/audit documents, 39 local
  links, 267 source locations, all O01-O12 owner routes, M01-M10,
  MU-E01-MU-E09 and twenty V07/V17 scenarios. The 20-leaf dependency DAG
  remains acyclic with consistent prerequisite states and seven completions.
  These documentation/source checks do not prove transaction isolation,
  concurrency behavior, empty legacy queues or runtime index acceptance.
- 2026-12-03: completed P3.1 matrix/reference, physical manifest/dependency
  keys, numeric enclosure proof and bounded isolated native qualification.
  Native source uses empirical box factors: reopened/respecified G04-G06
  to one mandatory certified-envelope query for every geometry. No native
  fill completeness claim or extra active indexing path remains.
  Eight of twenty leaves complete (40% by chunk count); P8.1 now ready.
  The original qualification test extends isolated functional evidence only;
  no runtime source, production database or native dependency was changed.
- 2026-12-03: reproduced the persisted qualification output and checked eleven
  documents, 66 local links, 220 distinct source locations, all six matrix
  table/terminal requirement definitions, sixteen reference rows and the
  20-leaf dependency DAG. The focused probe passed 9,223 envelope/oracle SQL
  comparisons and 267 bit-exact in-memory SQLite round trips. These do not
  establish PHP/GMP or deployed-database behavior. The live native hash
  remained unchanged; existing unrelated worktree edits were preserved.
- 2026-12-03: traced P4.1 policy owners. Current discovery is campaign-room
  shared, authorization treats campaign members equally, and map projection's
  empty-visibility behavior is unsuitable as a scoped permission. Added
  PL01-PL05 for audience, remembered observations, O01-O12 representation,
  all effect scopes and display-independent gameplay. P4.1 complete as a
  specification; nine of twenty chunks complete (45%). Added P4.1
  prerequisites to P3.2 and P8.1; no runtime or production changes.
- 2026-12-03: traced and specified P8.1 target schemas and M0-M11 migration
  order. Refined dependency identity to include dependent and dependency
  contexts plus revision kind; specified audience-owned remembered snapshots
  indexed through the same derived matrix. MySQL implicit DDL commits,
  schema-driver FK behavior and dropped Drupal transaction handles are
  explicit gates. P8.1 is complete as a specification; ten of twenty chunks
  complete (50%). No migration/runtime operation was performed.
- 2026-12-03: confirmed the tracked monorepo module path is a safe, non-served
  implementation workspace and clean for the target module. The live Drupal
  module path resolves to the public checkout, while `deploy.yml` rsyncs the
  monorepo source to that production destination. No workflow was triggered.
  Then compared the runtime policy seams: RoomStateService and HexMapController
  differ; MapVisualStateProjector, CampaignAuthorizationService,
  EffectAreaTargetResolverService and a projector test present in the public
  checkout are absent from the monorepo module. Added F39, P0.1/P0.2, V18/V19
  and the newly required gates. Ten of twenty-two leaves complete (45% by
  chunk count); no runtime or deployment operation was performed.
- Next: resolve the canonical/live source discrepancy without discarding
  uncommitted work, and establish approved H3/GMP provisioning for CLI and
  web PHP. Only then resume runtime implementation with isolated V18/V19
  evidence, followed by PHP/GMP numeric round trips, exact MySQL DDL,
  transaction and snapshot acceptance.
  No runtime edits are authorized by specification completion alone;
  P8.1 and the applicable implementation gates must still be satisfied.
