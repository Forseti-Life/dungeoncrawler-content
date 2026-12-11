# H3 resolution, object scope, and map lifecycle delivery plan

## Actor and H3 authority cutover (2026-12-06)

**Status:** Planning and implementation are paused for a cleanup exercise.
This section supersedes conflicting actor, room-authority, campaign migration,
hash and validation proposals elsewhere in this plan and its linked historical
contracts. The cutover is not complete.

### Intended authority

- The canonical actor library is the one authority for canonical actors and
  their mapped H3 locations. Its current and previous published actor versions
  and storyline-specific actor drafts are the permitted actor authoring
  history. Do not introduce hashes or extra actor versioning or validation
  layers; reconcile existing storyline references before removing old history.
- Rooms are construction tools. At publication, their contents and geometry
  are flattened into canonical H3 locations. Room groups and local
  coordinates may support editing or presentation, but are not a competing
  runtime location authority.
- A campaign has one live instantiation of a canonical actor. Its current
  location and state belong to that instance, independently of the canonical
  starting location. Encounter participant references, projections and caches
  must not become separate actor or location authorities.
- H3 cells identify locations, not object identities. Multiple objects can
  occupy a cell; footprints can cover multiple cells. Retain the campaign,
  map and level context needed to distinguish overlapping spaces. Never infer
  actor identity from display names or by rewriting canonical IDs.
- Existing R14 tactical and R9 overview views are presentation groupings;
  R11 current-plus-neighbor loading is independent of the selected view.
  An R10 cell is the standard new district footprint. Display resolution does
  not create another object placement or change skills and gameplay rules.

### Objects and context in scope

The [spatial object register](H3_SPATIAL_OBJECT_REGISTER.md) contains the
detailed inventory. Its older room-ownership and versioning proposals are
historical wherever they conflict with the direction above.

- **Actors:** PCs, NPCs, creatures, followers and summons; canonical library
  placement and a single live campaign actor position, with encounter
  participants referencing that actor.
- **Map geometry:** terrain, elevation and environmental features on the
  flattened surface; district/region extents and construction-room grouping.
- **Placed objects:** buildings, furniture, props and obstacles, including
  anchors, facing and multi-cell footprints.
- **Items and containers:** ground items and quest collectibles have map
  positions when placed; carried or contained items follow their owner and
  are not separate map tokens.
- **Navigation:** doors, ports and connectors retain endpoints, traversal
  rules and discovery state.
- **Interactables:** positioned interactive objects use their locations;
  unpositioned descriptions do not acquire invented map points.
- **Traps and hazards:** spatial coverage and trigger state are scoped without
  revealing undetected hazards.
- **Effects, auras and zones:** attached effects follow their host; independent
  effects use their own locations or areas. Effects that reach into scope must
  not be missed merely because their source is outside it.
- **Lighting and environmental effects:** scope their spatial influence without
  exposing hidden emitters.
- **Fog, discovery and quest markers:** authorized knowledge and references
  to existing objects or areas, not independent placement authorities.
- **Map imagery:** backgrounds and generated assets follow their authorized
  extent and presentation lifecycle.

### Proposed cutover order

1. Reconcile canonical actor placement with the library authority and publish
   flattened district H3 surfaces. Build canonical spatial indexes from that
   published surface, not separately reconstructed construction rooms.
2. Consolidate campaign actor creation and reuse around canonical identity.
   Remove campaign-instance versions, hashes and source-binding machinery,
   while retaining authorization, locking and gameplay rules. Reconcile
   storyline actor drafts and older references with the permitted authoring
   history; do not prune references blindly.
3. Cut over actor location reads and writes together across map scope,
   movement, combat and other mutation paths. Use the campaign actor's H3
   position as authority; derive necessary local presentation coordinates.
   Resolve map-context and overlapping-location ambiguity explicitly.
4. Route every placeable family above through its existing owner and the same
   spatial authority. Reconcile anchors, footprints, containment, effects,
   visibility and navigation; do not add a competing placement path.
5. Load the actor-centered R11 neighborhood and its eligible objects. Replace
   the presentation as scope changes; unloading presentation or cache data
   must not delete campaign state. Apply the R14/R9 display and disclosure
   rules without changing placement or gameplay.
6. Review all affected creation, movement, loading and authorization paths.
   Automated summon authorization remains unresolved and must not be bypassed.
   Existing campaigns do not need repair or migration. Do not run tests during
   this work unless the user changes that instruction; behavioral verification
   remains for the validation handoff.

**Known incomplete seam:** An unwired H3 reverse lookup has been added in the
working tree. Its uniqueness and map-context assumptions need review before
use. Runtime scope and movement still derive position from room coordinates;
the H3-first runtime cutover has not happened.

**World Editor direction (2026-12-06):** H3 is an immutable geolocation grid:
indexes, boundaries and geographic positions do not move. Districts and
objects are assigned to existing cells, not the reverse. R10 is the district
management level, and R14 is the tactical level. In the World Editor,
R0–R10 indicate whether their H3 hierarchy includes a visible district;
R11–R13 are not world-editor storage or display levels. Existing R11 runtime
chunking is separate and has not been removed. R14 cell rows indicate use
by canonical district content, including terrain and placed objects. Placed
objects reference the native R14 index rather than being stored as the cell
indicator itself. Preserve distinct object identity and multi-cell footprints;
an H3 index is a location, not a unique object ID. Do not migrate existing
campaigns.

The current room-cell projection contains terrain cells and is the existing
R14 map-cell index. The World Editor resolves published object details through
that index; it does not yet include unpublished draft changes. R0–R10 district
inclusion is currently derived from district indexes, not stored in the
room-cell table. Reconcile placement owners, publication atomicity, revisions,
shared rooms and all readers before changing that index. Do not introduce a
second competing map-cell index or interpret terrain-only rows as evidence of
placed objects.

**District-size decision:** The standard new district footprint is an R10
H3 cell's R14 children, not the earlier R9 sizing proposal. R11 is still the
browser loading resolution; R9 is an existing overview display. Historical
R9 district-size references below are superseded.

Updated: 2026-12-04

**Current simplification:** Assume placed map data is valid; do not add
runtime placement validation or separate H3 data versioning. Existing
canonical content versions still identify the source to instantiate. Retain campaign
authorization and visibility filtering. Old packages, validation catalogue
entries and progress notes below are historical where they contradict this
direction or the whole-scope MVP described here.

**District source:** Load an existing canonical district version into a
campaign-specific instance using the existing canonical instantiation path.
Reuse that campaign instance on later visits. If no canonical district exists,
it is the edge of the map; do not generate one. Use the existing Absalom
districts for testing. Cross-district loading has an isolated implementation;
its live integration and cross-district movement are still open.

**Direction change:** Map hexes are to be native H3 cells, identified by
their H3 indexes, not by newly invented source-cell UUIDs. The older
five-foot axial-cell and polygon/matrix designs below are historical
proposals where they conflict with this direction, not implementation
requirements. Their completion counts no longer measure the revised work.
Keep existing actor and object identities and campaign/level context.

Canonical dungeon publication now maps each placed tactical room cell to a
native r14 H3 index in the existing sparse room-cell table, retaining its
transformed level coordinates and derived r11 chunk. Published cells are not
identified by invented source-cell UUIDs. Actor-centered r11 current-plus-
neighbors scope, r14 tactical/r9 district views, exact-cell/visibility
filtering and movement-triggered authoritative refresh are implemented.
Cross-district movement and forward migration of legacy placements remain
open. The MVP client uses whole-scope replacement on chunk crossings. Migrate
content only through a new draft based on the latest draft or published
version; do not modify historical drafts.

Scoped topology now retains visible neighboring rooms and clips cells and
visibility IDs to the delivered scope. Entities and navigation entries from
outside scoped rooms are excluded from the native payload. Published dungeon
projection initializes room items through the inventory owner, assigning each
placement a separate campaign instance. Existing seeded rooms are not reset.
Neighboring authored items are read through the item-state owner and the room
state owner, without backfilling or writing those rooms during map rendering.
Collected and hidden items remain absent, and the client retains the live item
identity and collectible state. New projected rooms seed at creation in the
shared room projector; a seed failure rolls back room creation. Reprojection
preserves existing fog and cleared state and does not reseed items. An
unmarked legacy room with existing instances retains them and is marked.
An unmarked empty legacy room with authored items now fails explicitly instead
of restoring items that may already have been collected. Its initialization
history must be resolved before that room can load. Dropped items without a map
position are not projected. Neighboring actors are projected as read-only map
markers from campaign rows and active combat positions, filtered by observer
visibility, room fog and the indexed scope. They do not enter the actor roster.
Outside combat, the read is limited to scoped rooms; during combat it reads
campaign actor rows to reconcile encounter aliases and authoritative positions.
It does not write actor state. Cross-district movement and live campaign
verification remain open.

The obsolete asynchronous H3 hydration worker is no longer discoverable.
A cached worker definition fails without processing or deleting queued items;
synchronous launch-slice provisioning remains in place. No cache rebuild has
been performed. The configured legacy queue was empty when last inspected.

## Delivery order

H3 map loading and movement are the priority. Complete the native map path,
district association, canonical district instantiation and campaign reuse,
cross-district scope and movement, safe room-item initialization, and Absalom
verification before resuming standalone storyline application. Work on
storyline or inventory only when it is a direct prerequisite for those map
deliverables; do not broaden the map milestone to require unrelated storyline
features.

The current map stopping point is not a completed rollout: cross-district
movement, existing-campaign migration and live campaign verification remain
open. Do not infer district association from proximity,
names or travel links. Missing canonical coverage is the map edge.

## Seamless rooms and perception-driven combat

Rooms are placed content and geometry on the continuous map, not movement or
combat boundaries. Place them using the existing canonical and campaign owners;
assume placements are valid. A room needs no transition, gateway or encounter
trigger simply to connect it to its surrounding district. Existing walls, doors,
terrain and actor/object placement still govern play.

1. Make standard movement resolve the actor's destination in the shared H3
   scope, using campaign-owned room-cell mappings for local coordinates.
   Persist the actor's position and owning room without invoking room exit or
   entry lifecycle. Load and unload map scope independently of gameplay.
2. Replace room-entry hostility bootstrap with checks based on nearby actors'
   actual positions, perception and directed stance/disposition, using the
   existing sensing, actor and combat authorities. Evaluate when movement or
   relevant actor/world state changes, not when a room or chunk loads. Sensing
   range and detection state, rather than display resolution or room identity,
   determine awareness. Preserve stealth and actor choices; an explicit attack
   can initiate combat independently.
3. Keep an existing encounter running across room and district boundaries.
   Resolve participants and their positions in the shared frame, and include
   other actors when the combat authority determines they engage. End combat
   for gameplay reasons, not because a participant crosses a room boundary.
4. Remove or migrate the room-based combat-start and exit paths for this map
   through the existing encounter owner; do not leave a competing trigger.
   Preserve existing campaign state, authorization, fog and quick-travel
   behavior. Missing canonical district coverage remains the map edge.
5. Exercise room-to-district and district-to-district movement, sensing and
   stance, stealth, explicit attacks and ongoing combat with isolated tests,
   followed by a safe live campaign check. Do not enable neighboring hex
   interaction before movement and combat state are ready.

## Follow-on storyline application

Apply the validated canonical storyline object list through the existing
campaign, actor, inventory, room and placement owners. New placements use
their authored target or the nearest available hex using the existing
footprint and occupancy rules; keep reused objects' positions and played
state. A room-only reference does not supply a hex to invent. H3 remains
consistent with the resulting placement. Do not introduce a competing
collision framework, runtime placement validator or campaign versioning.
Actors use the actor harness; quests and tasks remain storyline-scoped.

Remaining work, after the H3 map milestone except for direct prerequisites:

1. Connect the existing placement and occupancy authorities to storyline
   application, including authored footprints, H3 and active combat.
2. Merge missing room objects into played rooms without resetting fog,
   cleared state, collected or moved items, or existing content. Use the
   same placement and inventory owners.
3. Finish transactional one-time actor inventory initialization, source and
   runtime actor identity reconciliation, pinned actor composition and
   additive attributes without recreating removed items.
4. Once those paths work, simplify unnecessary application gates while
   retaining campaign authorization and existing publication contracts.
5. Verify the integrated H3 and storyline paths with isolated tests and a
   safe live check before Sol handoff. Include new and reused objects,
   occupied and full rooms, reapplication, transfers, authorization and
   rollback. Resolve or document the known storyline-manager and room-chat
   test failures; no live storyline application has yet been verified.

Actor inventory initialization remains incomplete. An empty inventory without
an initialization marker does not establish whether items were never seeded
or were already removed. Resolve new-actor initialization, historical
ambiguity and source/runtime aliases through the inventory owner without
recreating played items. Character inventory row reads now restrict owner
location types so a room or container with the same reference is not
mistaken for the character's inventory.

P0.1 is excluded from scope.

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
The broader geometry-matrix proposal, numeric enclosures and budgets are
documented in
[the matrix contract](H3_PLACEMENT_MATRIX_CONTRACT.md), with
[isolated native/oracle evidence](H3_SPATIAL_NATIVE_QUALIFICATION.md); these
are deferred beyond the map MVP unless a concrete requirement reopens them.
Migration slices and cutover gates for that proposal are in
[the migration plan](H3_SPATIAL_MIGRATION_AND_CUTOVER_PLAN.md).
The simple whole-scope load/unload contract is in
[the scope protocol](H3_SPATIAL_SCOPE_PROTOCOL.md); client replacement is
in [the client lifecycle](H3_SPATIAL_CLIENT_LIFECYCLE.md); player and
authoring controls are in [the UI contract](H3_SPATIAL_UI_CONTRACT.md).
[District sizing and chunking](H3_DISTRICT_CHUNK_PLAN.md) is the central
design requirement and supersedes older selected-display-resolution scope
rules until those contracts are reconciled.
This effort addresses the H3 map and its implementation, not repository
layout, deployment or infrastructure. Development proceeds forward only.
Planning precedes implementation; validate changed behavior with focused
tests as its implementation is developed.

## MVP publication boundary

For the native-H3 map MVP, keep the existing sparse room-cell mapping as the
only map-cell index: each tactical cell carries its native r14 H3 identity,
while r11 chunk membership and r9 district grouping are derived from it.
Continue using the owning room/object data for point placement and the
existing gameplay authorities for skills and effects. Do not add a second
per-cell geometry index, sixteen conversion rows per cell, or polygon
coverage machinery to deliver map loading, resolution selection, or
point-object visibility. The broader matrix/coverage/cutover documents are
deferred proposals for a separately scoped future need; their publication
caps do not block this MVP. Do not change any cap or claim database/browser
capacity beyond the focused evidence recorded in the district plan.

The older placement proposal is not evidence that a migration is unfinished:
actor and connector H3 fields already exist in source. Its startup repair and
fallback suggestions must not override current strict-contract rules.
Use the existing placement owner without adding map-load validators or
fabricating coordinates.

## End goal and invariant decisions

G0: author every district-sized ground room at r9, redesign Absalom into
neighboring districts, and load/unload r11 chunks around the player in the browser. The player selects a
designated grouping view; its display resolution does not redefine the
district chunk or gameplay truth.

- Preserve one placement authority and one spatial indexing foundation.
- Standard gameplay and precise placement remain on the existing five-foot
  tactical grid, with r14 as the default H3 index/display reference. Do not
  generalize the rules engine to arbitrary H3 resolutions. Other resolutions
  are logical groupings for indexing or presentation, not separate object
  placement authorities or gameplay grids.
- The player may select only deliberately defined grouping views, not every
  resolution H3 can index. The initial selector offers r14 tactical and r9
  district; r11 is the load chunk, not automatically a selectable view.
  Additional groupings require a later explicit representation decision.
- Exact tactical entities reference stable room-owned cells. Owner geometry
  and the room transform derive coordinates/H3; res14 is not a unique cell ID
  or a gameplay metric. C01 explicitly supersedes the older H3-only proposal.
- An owner-authored region retains its actual extent, not an invented exact
  tactical point or a second H3-resolution-specific placement.
- Parent membership, geometric coverage, discovery, display, interaction, and
  simulation are different concepts.
- Server authorization precedes serialization and aggregation. Client fog is
  presentation, not an access boundary.
- A res14 index has coarser parents but no uniquely determined res15 child.
- H3 steps are not tactical steps. Do not infer game distance from ring count.
- Unloading client data never deletes persistent objects or stops simulation.
- Managed mutations publish owner facts and dependent memberships through
  their existing synchronous owners. Async hydration enqueue and worker
  discovery are disabled. Scope loading instantiates matching canonical
  districts when needed; it does not repair existing placements.
- Use original project-authored fixtures and isolated functional validation.
  Do not default to a full regression run or production mutation.

## Work tracking contract

Each chunk has a stable ID, direct prerequisites, status, deliverable, edit
boundary, and validation IDs. Status is `planned`, `ready`, `in_progress`,
`blocked`, `complete`, or `out_of_scope`. An ordinary unmet prerequisite means `planned`,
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
  P0.2 H3 and numeric capability verification <- P3.1
  P9 district sizing + chunk contract <- P1 baseline + P3 matrix
  P9 authoring validation <- P9 district contract + P3 placement implementation
  P9 Absalom redesign <- P9 authoring validation
  P7 UI integration <- P6 client lifecycle <- P5 server scope + P7.1 layers
  P7 UI design <- P9 district contract + P4 policies + P2 identity/coordinates
  P5 server scope <- P9 district contract + P3 matrix + P4 policies + P1 baseline
  P3 placement matrix <- P2 coordinate/identity/coverage contract
  P3 indexing contract <- P2 mutation/invalidation authority
  P4 policies <- P1 object coverage + P2 coordinate/identity contract
  P2 contracts <- P1 source inventory and writer/lifecycle closure
  P8 migration plan <- P9 publication solution + P1 inventory + P2 contracts + P3 matrix selection
  P8 cutover acceptance <- P3 + P4 + P5 + P6 + P7 + P9 authoring/redesign
```

P8 planning is not a prerequisite of itself: P8.1 plans reconciliation before
implementation; P8.2 accepts the finished cutover.

## P0 - Runtime capability

Package status: planned.

### P0.1 - Repository layout reconciliation

- Status: out_of_scope.
- Depends on: none.
- Disposition: repository layout and deployment are outside this effort by
  user direction. Not a prerequisite for H3 planning or implementation.
- Validation: V18 retired from this effort.

### P0.2 - Verify H3 and numeric capabilities

- Status: planned.
- Depends on: P3.1.
- Deliverable: exercise the selected H3 operations and the exact arithmetic
  required by MX03 in the development runtime, with ABI and numeric checks.
  GMP is the currently selected arbitrary-precision arithmetic mechanism,
  not a map-resolution or object-storage requirement.
- Boundary: H3 and numeric behavior only. This does not investigate
  repository layout or deployment and does not require rollback planning.
- Validation: V19.
- Evidence: `H3_SPATIAL_NATIVE_QUALIFICATION.md` supplies isolated native
  evidence; PHP and application acceptance are future focused checks.
  This is implementation verification, not a gate on continuing the plan.
- 2026-12-04: focused PHPUnit coverage now exercises indexing, resolution,
  parent conversion, boundary output and radius-zero disks at every H3
  resolution (0-15) against the installed libh3 FFI. Initial exact-arithmetic
  primitives now cover canonical binary64 encoding, exact dyadic conversion
  and orientation without floating determinant underflow/overflow. Numeric
  checks passed with a privately extracted GMP extension loaded only into
  the qualification PHP process; the ordinary runtime explicitly rejects
  missing GMP. The shared PHP configuration was not changed. Certified Machin
  pi intervals, strict directed binary64 rounding and metric-box envelopes
  now match independent Fraction/nextafter vectors, including signed
  subnormal/zero boundaries. The default pi interval brackets a separate
  Chudnovsky reference and has width below `1e-110`. Exact closed-edge contact
  and bounded affine-in-pi metric/native edge classification are implemented;
  unresolved signs explicitly retain `uncertain`. A 512-pair independent
  Fraction oracle comparison agrees, and focused native/arithmetic tests
  pass. Whole-support normalization/filtering, aggregate query-work accounting
  and runtime rollout remain open; these primitives are not yet a live
  scope-query path. See N02's arithmetic qualification evidence.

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
  temporal expiry. Enqueue and worker discovery are disabled; a cached worker
  fails without consuming old queue items. No new async index repair path is
  proposed. Specification only; actual transaction/
  concurrency behavior and owner migrations remain implementation gates.

## P3 - Resolution reference and placement matrix

Package status: in_progress.

### P3.1 - Specify the matrix and resolution reference

- Status: complete.
- Depends on: P2.1, P2.2, P2.3, P2.4.
- Deliverable: logical matrix fields, uniqueness/query indexes, supported
  resolutions, approximate size references, permitted precision, and
  per-level bounded ring presets (superseded for loading by P9.1's r11
  chunk policy). Evaluate extending existing sparse storage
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
  candidate local scope ranges, safety caps and
snapshot/publication rules describe the broader geometry-matrix proposal,
not MVP storage. For the map MVP, existing sparse native-H3 mapping remains
the only cell-index path; the six-table replacement and extent conversions
are deferred. Experimental H3 fill passed bounded samples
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

- Status: planned.
- Depends on: P3.1, P4.1, P7.1, P8.1, P9.1.
- Deliverable: one producer path for membership updates on creation, movement,
  rotation, resizing, transfer, expiry, deletion, and room transform changes.
  Atomically publish matching placement/index revisions; define concurrent
  readers, stale revision rejection, idempotency, and rebuild behavior.
  Implement M01-M10 through existing owners and synchronous provisioning;
  actor movement and generic mutation cannot bypass their domain authority.
- Validation: V06, V07.
- P0.2's H3/numeric checks are required for acceptance, not before starting
  implementation.
- Preparatory implementation: the existing `H3SpatialHelper` exposes native
  H3 resolution, lineage parent, unrounded boundary vertices and bounded
  radius 0-16 grid disks. Its r11 current-plus-neighbors policy delegates to
  that same native disk operation, including pentagons. Lineage is separate
  from direct geometric indexing. These helpers are not a scope query,
  loading lifecycle, authorization, or completion of this chunk; its
  prerequisites and acceptance remain open.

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

- Status: planned.
- Depends on: P4.1, P3.1, P7.1, P8.1.
- Deliverable: connect authorized map presentation and summaries to the
  existing policy/knowledge owners. Keep targeting, skills, movement, and
  effects on their existing standard tactical rules and authorities. Do not
  build a rules engine for other display resolutions. Broad server
  simulation candidates are not serialized player knowledge.
- Validation: V08, V09.

## P5 - Server scope and consistency

Package status: complete.

### P5.1 - Specify the actor-centered scope request

- Status: complete.
- Depends on: P3.1, P4.1, P1.3.
- Deliverable: use the existing server-resolved actor position to load the
  current r11 chunk and its actual neighbors. Return one complete response for
  the selected display resolution. Keep existing campaign authorization.
- Do not add snapshot IDs, client/server revision tokens, delta protocols,
  per-chunk receipts, or a new client-side validation layer.
- Validation: focused query and map-refresh tests only.
- Evidence: `H3_SPATIAL_SCOPE_PROTOCOL.md`.

### P5.2 - Implement scope queries and migrate callers

- Status: complete.
- Depends on: P5.1, P3.3.
- Deliverable: return the complete authorized current-plus-neighbors map
  through the existing visual-state endpoint. Keep other game and AI data
  paths unchanged.
- Validation: focused scope-query and map-refresh tests.
- Evidence: the current `/api/map/visual-state` path resolves the actor's
  current r11 chunk and actual neighbors through `NativeH3ScopeService`, and
  now bounds indexed room-cell rows and reserves
  the encoded complete client response against the same request budget. A
  focused database-backed service test confirms current and adjacent r11 cells
  are returned while a distant chunk is excluded. The room-authority lookup
  is also limit-plus-one bounded and reserves returned binding rows against
  the shared request budget. This remains one whole-neighborhood read over the
  room-depth bootstrap. A read-only MySQL `EXPLAIN`
  using the current query shape selected `room_cell_unique` by its
  `dungeon_id` prefix rather than the available chunk index (estimated 402
  rows, 5% filtered). Added the schema/update-hook definition for a composite
  `(dungeon_id, h3_chunk_res11, cell_role, h3_resolution)` index so the
  candidate lookup uses the chunk and row filters together; the migration
  has not been applied to the site database.

## P6 - Client scope lifecycle

Package status: complete.

### P6.1 - Specify whole-scope replacement

- Status: complete.
- Depends on: P5.1, P1.3.
- Deliverable: when the actor changes r11 chunks, request the complete new
  current-plus-neighbors scope and replace the old map. The old map is unloaded
  by replacement; do not retain or reconcile individual chunks.
- Do not add chunk caches, snapshot IDs, revision matching, deltas, or a
  per-chunk prefetch queue.
- Evidence: `H3_SPATIAL_CLIENT_LIFECYCLE.md`.

### P6.2 - Implement whole-scope refresh

- Status: complete.
- Depends on: P6.1, P5.2.
- Deliverable: use the existing v2 shell/canvas path to refresh and replace the
  complete actor-centered map scope when movement changes its r11 chunk.
- Validation: focused movement-refresh and rendering tests.
- Evidence: cross-r11 movement now clears stale map/token presentation, cancels
  target selection and gates map movement/targeting while one complete
  actor-centered response is loaded. Apply that response as the new map.
  Focused refresh, canvas and movement projection tests cover this path.
  Selective retention, per-chunk prefetch and data revision handling are out
  of scope.

## P7 - Resolution UI and placement workflows

Package status: in_progress.

### P7.1 - Specify player and authoring behavior

- Status: planned.
- Depends on: P2.1, P2.2, P3.1, P4.1, P9.1.
- Deliverable: named layers and accepted chunk coverage, separation from
  pixel zoom, selection/drill-in, loading/stale/error states,
  allowed presets, and precise versus area placement. Decide which logical
  grouping views are selectable and how each displays all object families
  from their existing authoritative geometry.
  Distinguish resolution
  changes within a context from explicit floor/world-context navigation;
  synthetic tactical addresses are not world positions.
- Confirmed: actor-centered chunk scope; panning and changing display
  layers do not change r11 boundaries or the current-plus-adjacent group.
- Agent and editor placement use the same validated core. Do not add manual
  bulk-placement UI; existing GM agent controls remain the authoring surface
  for bulk/area operations.
- Validation: V14, V15.
- Evidence: `H3_SPATIAL_UI_CONTRACT.md`, UI01-UI06 and UI-E01-UI-E06.
  Only designated grouping views are selectable. The initial views are r14
  tactical and r9 district; additional views require a separate decision.
  Gameplay stays on the standard tactical grid.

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

- Status: planned.
- Depends on: P1.2, P2.1, P2.2, P2.3, P2.4, P3.1, P4.1, P9.1.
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
  and transaction-object lifetime requirements. The six-table migration and
  F44 conflict are deferred beyond the map MVP; they do not gate the existing
  sparse-H3 path. Reopen this cutover plan only if a concrete future requirement
  selects that matrix. Numeric/runtime verification for the selected MVP path
  remains acceptance work. Repository layout is outside this effort.

### P8.2 - Execute cutover and acceptance

- Status: planned.
- Depends on: P0.2, P3.3, P4.2, P5.2, P6.2, P7.2, P8.1, P9.2, P9.3.
- Deliverable: focused verification evidence, measured budgets, integrity
  report, forward-only rollout/repair procedure, and required owning-team release
  approval. No automatic production writes or release from this tracker.
- Validation: V16 plus relevant V01-V15 and V17. Reopen dependent chunks if a gate
  fails. Completion means one supported implementation path remains.

## P9 - District size and browser chunks

Package status: in_progress.

### P9.1 - Specify standard district sizing and chunk lifecycle

- Status: in_progress.
- Depends on: P1.3, P3.1.
- Deliverable: r9 district display and r11 browser load/unload chunks;
  shared frame and existing authored-district mapping, with one whole
  current-plus-neighbors request on chunk
  changes, replacing the old map within the existing server response budget.
  Redesign the current Absalom street room
  into separate neighboring r9 district dungeons and assign its rooms
  explicitly in a shared geographic frame. Do not silently relocate content.
- Boundary: planning and focused read-only or original-fixture measurements;
  preserve standard tactical gameplay and forward-only work.
- Validation: V20.
- Evidence: `H3_DISTRICT_CHUNK_PLAN.md`. District resolution is selected;
  proposed center-based ground partitioning, shared-context identity,
  owner-managed authoring and measurement criteria are documented.
  Installed libh3 confirms at most 16,807 r14 descendants for an ordinary r9
  cell (14,006 for a pentagon), below the existing 50,000-cell room cap. This
  is only a count check. Full-ground publication, cross-dungeon composition
  and movement, and measured browser/resource limits remain open. No new
  boundary validator is required.

### P9.2 - Reconcile district and storyline authoring

- Status: in_progress.
- Depends on: P9.1, P3.2.
- Deliverable: keep existing dungeon, room, navigation and storyline owners.
  Use the shared native H3 level space to place district rooms. Keep a street
  optional. Rooms are placed geometry, not movement gateways: district
  publication must not require port-link graph reachability from the entrance
  merely to permit walking. Retain the entrance needed for campaign start,
  existing authored quick-travel links, and physical walls and doors.
  Reconcile the editor findings, checklist and GM topology guidance together
  when the continuous movement path is ready; until then the current
  publication checks still apply and must not be represented as removed.
- Do not add H3-specific district-boundary validation or a separate district
  identifier. r9 is a display grouping, not a publication restriction.
- Evidence: optional-street authoring and connector projection exist. The
  extra single-r9-parent editor/publication gate has been removed. Cross-
  dungeon mapping and movement remain open. A native scope can compose
  campaign districts sharing an explicitly authored `metadata.map_context_id`.
  Instantiate existing canonical districts through
  `CampaignInitializationService::instantiatePublishedDungeonIntoCampaign`
  and reuse their campaign instances. The existing cross-dungeon connector
  identifies a travel link, not shared city membership; ordinary walking does
  not require a connector or gateway.
  Existing terrain, doors and other movement rules still apply.
- The loader discovers published district cells indexed by r11 chunk and locks
  the campaign row before reusing or creating instances. Persisted district
  projections through the campaign writer now take the same lock, and room
  conflict reads are current locking reads. The map loader and campaign
  settings use the campaign initializer's shared district reuse path; ordinary
  dungeons still create separate instances. Storyline attachment and generated
  projection use the lower-level writer with explicit runtime IDs and retain
  their own contracts. SQLite tests do not establish MySQL concurrency.
- The Dungeon Editor metadata form and GM planning tool now set the shared
  map context through the existing `set_dungeon_metadata` draft command.
  Matching nonempty values associate districts; a blank value leaves a map
  independent. Publish through the normal owner-managed workflow.
- An isolated actor-scope test now uses the real campaign writer and room
  projector with synthetic districts, then assembles the scoped runtime
  graph. It checks creation, scoped H3 mappings, reuse with cleared state
  preserved, and rollback after a failed dungeon write. Canonical source
  resolution and connector authority are mocked; real cross-district
  movement and live integration remain unverified.
- Movement remains room-local: encounter stride checks the active-room scope
  and participant occupancy in `EncounterActionExecutor`, while room
  transitions go through `EncounterNavigationTransitionCoordinatorTrait`.
  The free actor move in `CampaignEntityController` persists native positions
  and resolves hazards from the dungeon owning the destination cell, rather
  than the latest campaign dungeon. An isolated two-district test covers this;
  it does not enable cross-district movement. Extend the existing standard hex
  movement path across both district boundaries and room-to-surrounding-
  district boundaries. To the player this is one continuous map: no transition
  action, gateway, room exit/entry lifecycle or encounter restart; only normal
  scope loading and unloading in the UI. Respect existing terrain, doors,
  occupancy, visibility and combat rules. Reconcile room-local coordinates,
  destination ownership and combat participants with the actor's position;
  do not make passive neighboring cells interactive before that path is ready.
  The existing movement resolver now accepts a prepared shared-level scope
  for passability, terrain and cost queries, reusing the owning room's rules.
  Focused tests cover a rotated room boundary, blocked cells and terrain effects.
  This is groundwork only: neither free movement nor combat stride uses that
  scope yet, and it does not establish a safe path through intervening hexes.
  Runtime room payloads have local cells while indexed `source_q`/`source_r`
  supply level positions; bridge these using campaign-owned mappings.
  `NativeRoomPositionResolver::resolveWithDungeon()` now returns the indexed
  level coordinates alongside the H3 cell and owning campaign dungeon;
  an isolated rotated-room projection test covers the local-to-level result.
  Actor-centered native scopes also expose that indexed level position, including
  the current room-local combat position. Movement callers have not yet been
  changed to consume it, and combat still assumes a single encounter room.
  Native scoped cells now retain their campaign dungeon identity, and the
  prepared movement destination returns that identity and its r14 cell with
  the owning room and local hex. An isolated cross-district projection covers
  the destination mapping; it does not persist or authorize movement.
  The existing movement resolver can now cost a proposed adjacent-cell path
  step by step, with a mandatory caller-supplied edge rule; focused tests cover
  terrain, movement budgets, walls, missing cells and rejected edges. This is
  not yet called by movement. The caller must supply authoritative dynamic
  occupancy, visibility and physical door/barrier rules, process any
  intervening gameplay effects, and persist the actual destination atomically.
  The room editor currently treats authored ports as doorways through room
  boundaries, and campaign layouts retain their local edge and exit state.
  Reconcile that physical information with open boundaries and live door state
  before supplying the edge rule: neither allowing every room boundary nor
  requiring a navigation connector for every crossing preserves both open
  terrain and real walls/doors. Walking through an opening is still an ordinary
  hex move, not a room-transition action.
  An isolated synthetic campaign projection also exercises path costing over
  the indexed boundary into a neighboring district with an injected edge rule;
  that rule is only a test stub, not production movement authorization.
  Coordinate an exclusive window before changing combat movement. Coordinator
  mutation reads currently assemble the active dungeon's one-hop graph, not
  the actor's H3 scope. Navigation persists `state.active` and a dungeon
  snapshot, while runtime bootstrap reads `init.runtime_dungeon_id`; reconcile
  runtime state with the actual position through the standard movement owner,
  not navigation transitions. Do not copy a neighboring room into the origin
  dungeon's membership. Native map reads now follow an authorized actor to its
  owning dungeon when a stale requested dungeon has the same explicitly
  authored `map_context_id`, and build the graph and launch context from that
  dungeon. They reject unrelated contexts and do not support cross-dungeon
  combat or an explicit mismatched room request. Coordinator reads and
  mutations still require reconciliation. New native campaign rooms also retain
  their published placement origin and rotation for resolving physical port
  edges. `NativeRoomPositionResolver::resolveLevelPlacement()` uses that
  campaign-owned transform or reconstructs it from two distinct local-to-level
  cell mappings. A legacy single-cell room without the stored transform fails
  explicitly because its rotation is ambiguous; do not assume current
  publication geometry. This resolves the transform, not live door identity
  or movement permission.
  `CampaignCharacterRuntimeSyncService` can force the preferred actor into the
  active room and persist an entry-hex choice if its
  recorded room differs. Native map and coordinator reads now reject attempted
  relocation of an already placed player, NPC or follower instead of writing
  the substitute room or hex. Cold room-scene bootstrap and room-scene
  turn-advance hydration also use this guard, as does runtime-ready
  rehydration when runtime stores are incomplete. This is a safety gate, not
  seamless movement: stale coordinator context can make reads fail and must be
  reconciled to the actor's actual room and dungeon. Explicit startup and
  navigation retain their existing placement behavior. Room-scene hydration still needs
  actor-centered context reconciliation. For native rooms, sync
  now resolves missing or clipped room-local placements and sparse entry cells
  through the campaign-owned layout and H3 identity rather than treating the
  index's level coordinates as local coordinates. An isolated SQLite test
  covers a rotated room, a clipped payload, entry and legacy coordinates;
  this does not change preferred-actor room selection. Follower
  sync traditionally binds followers to their owner's room. In exploration,
  guarded native reads now retain a follower's independently persisted room and
  position and update any existing in-memory projection without moving it.
  Scoped neighboring map markers remain governed by visibility and fog.
  Encounter reads still use the relocation guard; cross-room encounter
  authority is not reconciled. Follower lookup now carries
  the persisted H3 position so local `(0,0)` remains a valid placement and
  stale state data cannot override it. It also reads the same authoritative
  location reference used for other actors instead of relying on a stale
  canonical H3 placement. This does not resolve cross-room
  follower relocation. Followers are standard actors, not a separate
  harness: in exploration, use a deterministic, no-LLM shortcut to move a
  follower toward its owner when more than 30 feet away, through the same
  authoritative movement and gameplay rules. Thirty feet is six standard
  five-foot hex steps, measured in the shared tactical frame, not H3 rings.
  A blocked or unreachable route must not teleport the follower or change its
  placement on a read. In an encounter, do not apply the shortcut or force
  the follower beside its owner; the normal actor harness decides and acts.
  Use the existing `PlayerSetupService` marching layout as the formation
  reference/default, including the saved party and selected escorts; use its
  camping layout for an explicitly established campsite. These setup layouts
  are relative arrangements, not live map coordinates: translate them in the
  actor's shared tactical frame and resolve actual moves through the movement
  owner rather than copying positions or teleporting. A saved formation does
  not itself authorize automatic movement of another player's actor.
  Preserve the 30-foot
  following constraint and normal movement rules when a formation cannot be
  maintained. The existing `arrangeEncounter()` applies setup coordinates to
  specially marked encounter rooms; reconcile that behavior separately so
  continuous-map encounter initiation keeps participants' actual positions.
  Reconcile the existing owner-bound sync and explicit travel behavior with
  these distinctions. Verify within-range/no-op, out-of-range movement,
  obstacles and unreachable paths, room and district boundaries, and
  exploration-to-encounter handoff without an LLM exploration call, including
  saved marching and camping arrangements and selected escorts.
  Bootstrap requires a player
  in its active room, and read-time graph construction uses the initialized
  dungeon, so changing only the sync room selection is insufficient. Preserve
  intentional startup and quick-travel placement while reconciling these
  consumers. Leaving a room must not end combat as a victory.
  The full sync test file's existing statement mocks reject legacy PDO fetch
  modes under the installed Drupal version. With compatible statement mocks,
  two NPC identity/portrait expectations still fail identically against the
  repository baseline; resolve those separately rather than hiding them.
- Combat initiation is not yet perception-driven: room entry and startup
  bootstrap, as well as room-scene turn checks, can start combat from same-room
  hostility without checking whether the actors detect each other.
  `SensoryPerceptionService` and `ActorStanceResolverService` already provide
  sensing and behavioral stance authorities but are not wired into that
  bootstrap. Reconcile initiation with nearby actors' detection and stance
  through the existing combat authority, including explicit attacks and stealth.
  Loading or crossing a room or district boundary must not itself start or end
  combat; negative disposition alone need not mean an actor chooses to attack.
- The three Absalom districts were republished through the existing dungeon
  editor using new drafts, with `map_context_id` set to `absalom`. Their
  current published versions are city 1.0.5, north 1.0.1 and sewer 1.0.1.
  Their 22,486, 1,086 and 817 room cells respectively have native H3
  projections and r11 chunk indexes. The preceding owner-managed dry run
  rolled back, and the published counts and context were verified after the
  coordinated commit. City and north share five indexed chunks, city and
  sewer share six, and north and sewer share one. A read-only check of their
  common district-frame coordinates found respectively 143, 200 and 1 adjacent
  cell pairs and no shared r14 cells across those district pairs. These are
  discovery and geometry evidence, not movement permission or visibility.
  Missing canonical coverage is the map edge; do not generate it.
- Publishing a context does not update existing campaign dungeon snapshots:
  the scope reads the copied campaign metadata. Existing instances need an
  owner-managed, state-preserving context and geometry migration or a new
  campaign before this association can work; do not overwrite played rooms
  to apply it. The nine existing city campaign bindings are archived and were
  not modified by publication. Their snapshots do not contain the new context
  or a top-level pinned source version; migration must use their actual owned
  layouts and any available source records rather than assume the redesigned
  publication is identical.
- The Slice 6 source guards for connector H3 projection now match the native
  projection path. Two unrelated historical source guards still fail: frozen
  navigation hashes and the old campaign-writer allowlist. Reconcile those
  with their owners before handoff.
- Absalom test evidence: the three published districts produced 31 rooms and
  24,389 H3 cells in one isolated in-memory campaign. Their 31 canonical
  connectors resolve to projected room cells. Native current-plus-neighbors
  groups measured at most 3,711, 828 and 622 room-cell rows respectively,
  below the existing 8,192-row scope budget. These are isolated projection
  checks, not a live cross-district movement or browser test.

### P9.3 - Redesign Absalom into neighboring districts

- Status: in_progress.
- Depends on: P9.2.
- Deliverable: inventory the current city ground, 28 other pinned placements,
  connectors, storyline references and campaign bindings; create owner-managed
  existing content-owner publication assigning all rooms across neighboring
  dungeons. Enable seamless walking via authorized shared-frame chunks,
  reuse existing entrance/exit links as quick-travel waypoints,
  and reconcile storyline references; plan explicit
  forward migration of any existing campaign instances, preserving owned
  state and identity where applicable. No silent loss, reset or restoration.
- Validation: V21 and V20 using original fixture tests plus an explicit,
  owner-reviewed Absalom layout/assignment and navigation preflight.
- Evidence: three district drafts retain all 28 other placements; the oversized
  street is removed from the city draft. The editor now permits streetless
  districts. Five boundary-crossing rooms were reflowed; their sampled centers
  and vertices fit their candidate cells. The three replacement ground rooms
  are published and attached to the drafts. The initial dungeon publications
  used the legacy projection; their current versions use native H3, as recorded
  above. The original city remains in immutable version history. Read-only validation
  and conservative exterior connectivity probes are recorded in the district
  plan. A new edit of the published Introduction storyline now references the
  central ground and is published with the original storyline and quest IDs;
  older drafts remain unchanged. Exact geometry, existing-campaign migration,
  full storyline migration, shared-context movement and
  shared-frame quick travel remains incomplete.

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
- V09: standard tactical-grid skill/action/effect behavior remains correct
  when the map displays another resolution; no new per-resolution gameplay
  engine. Include targets outside display, moving auras, detached zones,
  expiry and vertical semantics.
- V10: the existing map request returns the whole authorized current-plus-
  neighbors scope and replaces the previous display.
- V11: supported r9/r14 requests stay within the server response budget.
- V12: movement across an r11 boundary reloads the whole scope; failed loads
  show an error and keep map actions paused.
- V13: not required for the whole-scope replacement MVP.
- V14: keyboard access, level versus pixel zoom, displayed scope, preserved
  selection/drill-in, unavailable/stale/error explanations, GM/player limits.
- V15: placed objects appear at their existing anchors, including rotated
  rooms, and leave the display when their scope unloads.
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
- V18: retired as outside this effort.
- V19: verify the selected H3 ABI and exact numeric behavior in the
  development runtime, including uint64/index and geometry round trips and
  explicit failure when a required capability is unavailable.
- V20: verify the selected r9 district grouping and r11 current-plus-neighbors
  response against representative map data. On a chunk crossing, the new
  response replaces the old map. Measure response size with the existing
  budget; defer per-chunk loading and client-retention work.
- V21: exercise district authoring, storyline references, legal border
  walking and quick-travel waypoints using the existing owners. Do not add
  district-cell or placement validation.

Existing focused seams include `RoomPlacementTransformerTest`,
`CanonicalRoomProjectionServiceTest`, `CanonicalRoomProjectionSnapshotTest`,
`MapVisualStateProjectorTest`, `HexMapControllerVisualStatePayloadTest`,
`EffectAreaTargetResolverServiceTest`, and `EffectLifecycleServiceTest`.
Their presence is not coverage of the proposed behaviors.

## Full-plan planning pass: decisions and remaining gates

This pass reviews every package once; it is not implementation acceptance.
The [district plan](H3_DISTRICT_CHUNK_PLAN.md) owns the detailed new r9
district and Absalom/editor requirements.

- **P0:** Verify the pinned H3 ABI, numeric operations and PHP/GMP in an
  isolated supported runtime; the missing capability is not a planning or
  repository-layout prerequisite. V19 remains unexecuted.
- **P1:** O01-O12, lifecycle owners and original offline baselines are
  inventoried. Extend fixture coverage for separate district dungeons and
  mixed hidden, room-scoped, attached and crossing objects; don't treat
  synthetic counts as production performance.
- **P2:** Stable owner IDs, room-cell precision, shared level frame and
  full geometry remain authoritative. New r9 district membership must be a
  derived grouping in that frame. Test seams, boundary cells, repeated
  rooms and reflow without replacing the tactical grid or inventing points.
- **P3:** For the MVP, use the existing sparse native-H3 room-cell mapping;
  derive r11 chunks and r9 grouping from those H3 cells. The broader
  certified-envelope matrix and direct geometric conversions are deferred
  and are not required for map loading or point-object visibility. F44's
  publication conflict applies only if that future matrix is reconsidered.
  Keep all existing caps unchanged.
- **P4:** Preserve party knowledge, field filtering, remembered state and
  existing tactical skills/effects. Room-wide versus positioned lights,
  detached zones, moving hosts and undisclosed off-chunk emitters have
  explicit target rules; legacy generic entries still need owner
  classification and migration.
- **P5:** Return the actor's current r11 chunk and actual neighbors together
  through the existing authorized visual-state request.
- **P6:** On a chunk crossing, replace the whole map with the new response.
  Do not add a per-chunk queue, prefetch, or retained-chunk composition.
- **P7:** Initial selector is r14 tactical and r9 district; changing it
  does not alter loading, target rules or object placement. Coarse summaries
  use only accepted, authorized known coverage. Unknown is fog grey;
  unloaded is distinct. Editor/GM authoring uses existing owners.
- **P8:** The six-table matrix cutover is deferred outside this MVP. Keep the
  current sparse H3 mapping as the single map-index path; any later migration
  requires explicit scope, owner mapping, and forward-only state preservation.
  No deployment, repository-layout change, campaign reset or restoration is
  part of this planning.
- **P9:** Use r9 for the district view. Rework Absalom's oversized
  ground into separate neighboring district dungeons, assign all rooms
  and reconcile navigation/storyline references. A street is optional; shared-frame
  and cross-dungeon editor/schema/storyline requirements remain open under P9.2;
  the actual owner-reviewed redesign is P9.3.

For the MVP, use the existing sparse-H3 publication and scoped read path,
existing response budget, and forward-only content changes. The generalized
geometry matrix and browser stress/acceptance protocol are deferred.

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
- 2026-12-03: specified P7.1, P5.1 and P6.1. Player-selected r9-r15 and
  matrix k presets are presentation controls; objects are not stored per
  display resolution; skills stay resolution-invariant. Load is an
  actor-centered disk plus certified envelope, replacement by default.
  Unload removes client presentation only. Added F40-F41 so combat
  resolution envelopes and the room-depth cache are not reused as scope.
  Thirteen of twenty-two leaves complete (59%). No runtime edits.
- 2026-12-04: unexplored campaign hexes with no granted map paint as fog
  grey. Known hexes are not that grey.
- 2026-12-04: coarse views below res14 summarize authorized finer objects
  using appropriate eligible placed objects. Counts are not displayed by
  default; terrain paints below summaries and authorized player-controlled
  actors remain individual and topmost.
- 2026-12-03: measured P0.1 and specified P0.2 without installing or
  deploying. Loaded baseline is the public checkout (3,591 files). The
  monorepo module copy has 782 files, 298 byte differences, and lacks the
  v2/H3 owners. System libh3 is 4.1.0; the helper loads that soname with a
  non-matching `int` H3Error cdef. Thirteen of twenty-two leaves remain
  complete (59%). Both gates stay blocked.
- This earlier gate is superseded by the 2026-12-04 scope direction below.
- 2026-12-04: reconciled PL03, UI, scope and lifecycle contracts with the
  actor-layer and unknown-fog decisions. Corrected the earlier claim that
  a five-foot tactical hex is the same thing as an H3 r14 hex: r14 is an
  existing index/anchor, not a one-to-one tactical cell. Added explicit
  boundary-crossing, partial-knowledge, privacy and revocation cases.
  Specification refinement only; the count remains 13 of 22 (59%).
- 2026-12-04: corrected the P0.1 deployment hazard after a live-path dry run
  and isolated rsync fixture: current flags replace the destination module
  symlink with a directory; they do not follow it into the public checkout.
  No production deployment or filesystem change was performed.
- 2026-12-04: user excluded repository layout and deployment from this
  effort, identified the environment as development, and reaffirmed
  forward-only work. P0.1/V18 are out of scope, not implementation gates.
  P0.2 remains focused H3/numeric capability acceptance; P3.2 and P4.2 are
  ready. Thirteen of 21 in-scope leaves are complete (62%).
- 2026-12-04: user clarified that standard-resolution tactical gameplay
  remains the expected rules model; generalized multi-resolution gameplay
  is not required. Coarse summaries and bounded load/unload are required,
  not optional polish. Preserve player-actor priority and fog rules.
- 2026-12-04: user clarified that players select only designated placeable
  layers, not every H3 resolution. Reopened P7.1 to decide the non-r14 layer
  set and layer-specific placement. P3.2, P4.2 and P5.2 depend on that
  layer specification. Twelve of 21 in-scope leaves complete (57%); this
  is a planning revision, not a loss of implemented work.
- 2026-12-04: the primary objective is standard district map sizing and
  browser district chunks. Read-only city measurements found 19,455 unique
  tactical cells; their centers and vertices fit one centered r9 cell, while
  an r10 cell is too small. Select r9 as the default district standard,
  subject to exact boundary validation and explicit shared-frame alignment.
  Added P9.1/V20 and reopened P5.1/P6.1 for district chunking. Ten of 22
  in-scope leaves complete (45%). No runtime changes.
- 2026-12-04: confirmed that entering an X-tactical-hex border zone triggers
  prefetch of the corresponding adjacent r9 district. This preliminary
  threshold and retention proposal is superseded by the 20-hex and
  adjacency-based decisions below.
- 2026-12-04: specified proposed ground-cell ownership, cross-border
  geometry, existing district authoring ownership and focused measurement
  criteria. P9.1 remains in progress pending boundary and capacity evidence;
  the completion count remains 10 of 22 (45%).
- 2026-12-04: selected prefetch at 20 tactical hexes from a shared border
  and unload when the district is neither current nor adjacent. Predicate,
  resource bounds and sufficiency of the lead time still need validation.
- 2026-12-04: refined district request eligibility, coherent composition,
  cross-chunk summary deduplication and immediate out-of-adjacency eviction.
  P5.1, P6.1 and P7.1 remain open; the count remains 10 of 22 (45%).
- 2026-12-04: bounded the proposed border predicate to the existing tactical
  radius-20 disk and actual H3 shared boundaries. A focused helper probe
  verified the 1,261-cell enumeration on two centers; directed-boundary ABI
  and intersection validation remain open. No runtime changes.
- 2026-12-04: read-only native topology probe covered the r9 origin and all
  12 r9 pentagons. One directed edge differed from its reverse by a tiny
  coordinate amount; the plan requires conservative handling, not bitwise
  equality or a guessed epsilon. ABI and numeric proof remain open.
- 2026-12-04: reran the original dense projector fixture at 19,600 cells;
  its 4,499,395-byte uncompressed visual output exceeds the existing 2 MiB
  cap. The proposed per-cell geometry also conditionally exceeds existing
  query and publication caps at this scale. P9.1 remains in progress; the
  measurement does not establish a new budget or future wire size.
- 2026-12-04: clarified that other H3 resolutions are logical groupings,
  not independent placement layers. Preserve existing point and area owners;
  groupings derive from their geometry. The user is open to r10 districts,
  subject to chunking evidence; r9 is not changed by this clarification.
- 2026-12-04: a finite original 19,600-cell synthetic comparison showed r10
  reduced the largest populated chunk (5,584 versus 8,421 centers), while
  the 20-hex trigger qualified more neighbors (62 versus 27 across 49 actor
  samples). This exploratory float probe does not establish a final district
  resolution or validate runtime budgets. Count remains 10 of 22 (45%).
- 2026-12-04: extended the same comparison to r11 and r12. The largest
  populated r11 cell held 803 fixture centers, with three to six adjacent
  prefetches qualifying at sampled positions. Recommend evaluating r11 as a
  smaller district, while retaining r9 as the last selected standard until
  complete query, publication and browser measurements support the change.
- 2026-12-04: the user selected r6 for browser chunking, with adjacent r6
  chunks loaded one at a time and unloaded once no longer adjacent. The
  20-tactical-hex prefetch trigger remains. The r9 map-design target is
  separate. This decision was based on a 4k/four-million misunderstanding
  and is superseded by the r11 decision below.
- 2026-12-04: selected r11 chunks and the current cell plus all actual
  adjacent cells as the desired group, loading neighbors one at a time and
  unloading nonadjacent cells. This supersedes the 20-hex trigger. R11
  capacity and combined-group resource budgets remain unverified.
- 2026-12-04: player movement waits for an unready destination chunk;
  rendering and generation delays are separate concerns. Server-authorized
  movement and world simulation retain their existing authority.
- 2026-12-04: in the original 19,600-center synthetic fixture, 49 r11
  current-plus-neighbor groups held 1,891-5,586 fixture centers, median
  4,170. The then-proposed 4,096 geometry budget was per query, not per group; actual
  envelope candidates and retained browser resources remain to be measured.
- 2026-12-04: user selected an 8,192 per-query geometry-candidate cap in
  place of the unmeasured 4,096 safety choice. Other budgets remain unchanged;
  performance and complete r11 query acceptance require focused measurement.
  This is a planning change, not a runtime limit update.
- 2026-12-04: exploratory envelope probe over the original 19,600-cell
  rectangle and 49 r11 groups found at most 1,278 tactical-cell candidates
  in an individual chunk. This excludes other geometry roles and does not
  measure the unimplemented SQL query or browser. P9.1 remains in progress;
  count remains 10 of 22 (45%).
- 2026-12-04: clarified per-chunk queue states, ready-subset composition,
  movement cancellation, crossing eviction and visible waiting/error states.
  The current ready chunk need not wait for all adjacent loads. These are
  specification refinements; reopened chunks remain open.
- 2026-12-04: specified partial r9 summaries over authorized known areas of
  accepted r11 chunks, including recomputation on load/unload, deduplication
  and distinction between fog and unloaded coverage. No runtime changes.
- 2026-12-04: adjacent r11 chunk loading is asynchronous and non-blocking
  after the current chunk is ready. Only movement needing an unready chunk
  waits; generation/rendering are separate concerns.
- 2026-12-04: traced current map movement entry points and specified a
  shared pre-submit readiness gate. Multi-hex actions must not be split or
  duplicated; submitted timeouts require authoritative reconciliation.
  No runtime changes; movement integration remains implementation work.
- 2026-12-04: reconciled O01-O12 owner, precision and cross-chunk behavior
  explicitly with r11 loading; unresolved item, light and zone geometry
  remains owner-contract work. No runtime changes.
- 2026-12-04: specified room-only item chunk eligibility, disclosure,
  deduplication and explicit exact-cell placement through the inventory
  owner. Existing room drops remain room-scoped; command/transaction
  implementation remains open.
- 2026-12-04: specified room-wide and per-cell light precision, off-chunk
  influence discovery and source disclosure, attached versus detached
  effects, and explicit handling of unclassified generic source geometry.
  Owner schemas and temporal invalidation still require implementation.
- 2026-12-04: reviewed the full P0-P9 plan. Found F44: under the proposed
  per-cell representation the 19,455-cell proxy exceeds both publication
  caps; r11 read chunks cannot solve it. Reopened P8.1 pending P9.1, specified
  comparison alternatives, a coherent-composition verification contract,
  and explicit handling of movement routes outside the allowed group.
- 2026-12-04: ran a sequential in-memory staging model with 19,455 synthetic
  cells and 16 dummy conversion rows each. It used 76 bounded batches,
  rejected a stale candidate and activated a rebuilt candidate with a replay
  receipt. Documented its limitations, including mutable runtime owner
  facts, complete dependencies and real database concurrency. No candidate
  is selected or implementation accepted from this model.
- 2026-12-04: the user required all district-sized rooms at r9 and a complete
  Absalom street redesign distributing rooms across neighboring districts.
  Selected the initial one-level/multiple-district model for planning; added
  P9.2/P9.3 and V21 for existing editor/storyline validators, authoring and
  the redesign. Nine of 24 in-scope leaves are complete (38%); the increase
  in denominator and reopening are planning scope corrections, not lost code.
- 2026-12-04: user clarified that each district is a separate dungeon. The
  earlier one-level/multiple-street proposal is superseded. Created an
  unchanged city draft and measured three connected candidate partitions;
  cross-dungeon scope/navigation and five crossing rooms remain unresolved.
- 2026-12-04: user removed the mandatory street requirement. Updated the
  existing editor, projection and authoring guidance, removed the street
  from the city draft, assigned all 28 rooms across three unpublished
  drafts and reflowed five rooms. Exact boundary, connectivity, storyline,
  placed street-object disposition and runtime migration are still open.
- 2026-12-04: ordinary movement crosses adjacent authorized district dungeons
  through the shared r11 spatial scope, not dungeon gateways. The existing
  navigation methodology is for quick travel; later clarified to reuse the
  existing entrance/exit links as waypoints. Shared-frame capabilities remain
  unimplemented.
- 2026-12-04: published a fresh edit of Introduction against central ground,
  retaining the storyline and quest identities. Prior drafts were not edited.
  Other storyline references, the spatial index and cross-district movement
  remain open; the planning completion count is unchanged.
- 2026-12-04: added the five-foot local-frame center projection to the existing
  H3 helper, with domain checks and direct-index regression examples. It is
  not connected to runtime, does not certify full extents, and does not change
  readiness or the planning completion count.
- 2026-12-04: reuse existing entrance/exit links as quick-travel waypoints;
  ordinary movement is also continuous between a placed room and its containing
  room, without a navigation action. A containment helper selects the innermost
  placement at a level hex and rejects ambiguous overlaps; it does not authorize
  or perform movement. Both capabilities require the future composed runtime.
- 2026-12-04: a focused SQLite acceptance test rebuilt a synthetic 19,455-cell
  dense axial grid through the existing canonical sparse H3 mapper; all rows
  and distinct native H3 IDs survived its 64-row insert batching, and existing
  tests cover rollback/outer-transaction behavior. This does not measure
  district publication on MySQL or resolve the separate proposed geometry-index
  caps/design. No publication architecture was selected.
- 2026-12-04: a synthetic 140-by-140 comparison found that direct r9 indexing
  from the proposed five-foot frame disagreed with the published r14 parent
  at 11,974 of 19,600 cells. Updated the preparatory district validator to use
  canonical publication's r14 projection and runtime's r9 parent operation.
  The editor's single-parent preflight now uses that same operation. Focused
  tests pass; persistent bindings and publication of redesigned content remain
  open. No mapping or published content changed.
- 2026-12-04: canonical sparse publication now rejects district dungeon
  replacements whose placed room cells span multiple native r9 parents.
  This gate was subsequently removed under the simpler map direction.
- 2026-12-04: Storyline validation tests now exercise DungeonEditorService
  owner-error propagation through the validation stage and editor status
  projection, excluding owner warnings while retaining the blocking summary
  and both actionable routes. GM guidance preserves the source route while
  directing dungeon-owned findings to the Dungeon Editor. Site-binding tests
  verify two separate district room contracts and reject an incorrect
  cross-site binding. Focused Storyline suites pass; full publication and
  GM-guidance acceptance remain open.
- 2026-12-04: the native scope's campaign-room authority lookup now uses
  limit-plus-one retrieval and charges returned room bindings to the shared
  request budget. A duplicate-authority fixture over the cap fails explicitly
  without returning partial scope. A read-only MySQL query plan selected the
  room-cell unique index by dungeon ID, so a composite chunk/role/resolution
  index and its schema update were added; the site database was not changed.
- 2026-12-04: simplified the map MVP to one actor-centered current-plus-
  neighbors response and whole-scope replacement on an r11 crossing. Removed
  client per-response scope validation and deferred snapshot/revision tokens,
  deltas, per-chunk receipts, caching and prefetch. P5/P6 now describe this
  smaller scope; cross-district movement and forward legacy migration remain
  separate work.
- 2026-12-04: removed the new single-r9-parent district editor/publication
  gate and its standalone validator. Existing room layout and authorization
  rules remain; r9 does not limit where a district can publish cells.
- Current direction: a hex is the container for the current state and position
  of everything placed on it. A door is an object on a hex; clicking it toggles
  passability. Movement uses loaded hex positions and state in the shared
  district frame. Rooms and districts are not movement boundaries; loading a
  district does not trigger a transition or restart an encounter. Use one
  movement path for exploration and encounters, with the appropriate rules for
  each phase. Districts and chunks only scope loading and unloading.
- This is not yet implemented end to end. Actors and encounter participants
  currently persist room-local coordinates, exploration has a separate
  snapshot-only move, and campaign room layouts own authored hex objects.
  Reconcile these into the hex-state authority before enabling neighboring
  cells. The current tavern layout has no authored door object, so it must be
  placed through the standard object authoring/materialization path. Do not
  mutate the user's test campaign.
- Noncombat campaign-entity moves now use a server-planned route through the
  loaded native scope. It combines blockers from overlapping hex records,
  checks active actor occupancy by H3 cell, and uses an actor-centered H3 frame
  across district-local coordinate systems. The tactical map consumes that
  same H3 frame instead of treating district-local coordinates as global.
  The client applies the server's returned placement. A synthetic database
  test exercises the real scope and neighboring district frames; this is not
  a live campaign validation.
  Neighboring-cell UI, visibility authorization, encounter and exploration
  movement cutover, and followers remain unfinished. Direct door actions and
  player-agent steps check the selected playable actor, and automated door
  intents must use that actor. Door actions still require end-to-end transaction
  verification. Door reach now uses H3 distance across districts. Canonical
  visibility IDs are normalized consistently for map and movement checks,
  but opening a door still does not reveal neighboring hexes.
- Door actions now also require the target hex to be visible under the same
  room visibility policy used by map projection. An isolated database test
  exercises a closed door blocking a shared-hex route and the real door
  mutation opening that route; shared visibility and browser movement remain
  unfinished. Visible neighboring door objects can be clicked without enabling
  movement or target selection on their otherwise passive hexes.
- Noncombat movement also accepts a target H3 cell directly. The server plans
  the route and resolves the owning room and local position; the existing
  visibility check still applies. The client uses this contract for visible
  active-room hexes; neighboring-cell interaction remains disabled.
- Door changes and native movement acquire active actor locks in the same
  order before locking hex state. This does not yet establish lock ordering
  for all encounter and follower mutation paths.
- Exploration drag movement can submit a visible rendered neighboring H3 cell
  to the existing server route planner. Hidden or unloaded cells cannot be
  submitted, and the server still authorizes the destination and resolves the
  actor's stored placement. Combat remains on the room-local stride path.
  Opening a door does not yet reveal district cells, so this alone does not
  complete leaving a previously hidden area; follower movement, common
  visibility, combat cutover and live-campaign verification remain open.
