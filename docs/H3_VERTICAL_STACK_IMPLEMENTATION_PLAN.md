# H3 vertical stack implementation plan

- Status: proposed implementation plan.
- Contract: [H3_VERTICAL_STACK_CONTRACT.md](H3_VERTICAL_STACK_CONTRACT.md)
- Plan version: `h3-vertical-stack-implementation-v5`

## Purpose

Implement one vertical spatial model for:

- forest and cave districts;
- forest canopy;
- tower and building floors;
- bridges and skybridges;
- stairs, ramps, ladders, elevators, climb routes, and drops;
- future supported positive and negative layers.

The implementation extends the native H3 district, room/dungeon, connector,
scope, and movement owners. It does not add a second map model or a separate
vertical movement engine.

## Delivery rules

1. Exact H3 identity is mandatory at every boundary.
2. Canonical package metadata owns immutable support and geometry facts.
3. Campaign runtime owners own mutable actor, encounter, and connector state.
4. An eligible [shared standing point](H3_VERTICAL_STACK_CONTRACT.md#2-identity-and-stack-model)
   allows a client-side planning-surface handoff. It is not a general
   movement edge and never bypasses the selected surface's movement rules.
5. Every upper layer depends on an explicit support receipt from the layer
   below.
6. Read-only indexing and validation precede generation and gameplay writes.
7. No fallback creates a support, floor, connector, bridge, or landing.
8. A locked or stale dependent package blocks publication until reconciled.
9. Each phase lands through the smallest functional, isolated test set.
10. No full regression suite is run unless explicitly requested.

## Reuse map

### Existing owners to reuse

| Concern | Existing owner |
|---|---|
| Canonical layer compilation | `DistrictSurfaceCompiler` |
| Canonical district validation | `DistrictCompileValidationService` |
| Room geometry and interior authoring | `RoomEditorService` |
| Dungeon/structure placement and compilation | `DungeonEditorService` |
| Published district loading/copying | `PublishedDistrictCopyService` |
| Campaign native H3 scope | `NativeH3ScopeService` |
| District movement planning | `NativeHexMovementService` / `MovementResolverService` |
| Connector identity and persistence | `ConnectorDefinitionService` |
| Vertical transition profile | `DistrictTransitionRules` |
| Same-level boundary elevation | `DistrictElevationEdgeReconciler` |
| Client scope loading and layer switch | `GameShell` / `CanonicalScopeResolver` |
| Canonical room projection | `CanonicalRoomProjectionService` |
| Generated forest/cave districts | `ForestCaveDistrictProvisioner` |

### Existing contracts to extend

- `canonical_dungeon_aggregate.schema.json`
- `canonical_room_aggregate.schema.json`
- district generation profile/receipt schemas
- `vertical_transitions` on canonical district metadata
- campaign connection rows and H3 endpoint fields
- compiled district surface facts
- H3 scope manifest entries and client projection metadata

### New capability owners

| Component | Responsibility |
|---|---|
| `VerticalSupportResolverService` | Resolves a support at exact H14/level and proves that a layer may exist |
| `VerticalStackIndexService` | Read-only index of optional layer/support/opening records by exact H14 |
| `SupportDependencyReceiptService` | Pins generated upper packages to lower-layer, structure, and connector versions |
| `CanopyDistrictGenerator` | Builds sparse canopy surfaces from canonical tree supports |
| `TowerFloorCompiler` | Converts room/dungeon tower-floor placements into supported layer contributions |
| `BridgeConnectorCompiler` | Validates bridge endpoints, width, elevation, crossings, and R10 boundaries |
| `FallLandingResolver` | Resolves exact supported landing H14, level, and drop distance |
| `PositiveLevelGenerationPolicy` | Profiles `canopy`, `tower_floor`, `roof`, and future positive layers without treating all nonzero levels as caves |

These are read/validation/compiler owners. They do not replace the actor,
movement, room, dungeon, connector, or runtime placement authorities.

## Phase 0 - Contract and schema freeze

### Deliverables

1. Add `ceiling_kind` to canonical layer metadata:
   - `enclosed`
   - `open_sky`
2. Add shared support schemas:
   - `vertical_support-v1`
   - `vertical_stack_h14-v1`
   - `vertical_dependency_receipt-v1`
   - `bridge_connector-v1`
   - `fall_opening-v1`
3. Extend `canonical_dungeon_aggregate.schema.json` metadata with:
   - `level_kind`
   - `ceiling_kind`
   - `level_supports`
   - `support_receipts`
   - `vertical_openings`
   - `dependency_receipts`
4. Extend district generation receipts with:
   - profile kind;
   - source level and support IDs;
   - open-air coverage;
   - dependent floor/layer counts.
5. Add a normative PHP/JS schema parity test for each new contract.
6. Freeze the height datum, coverage states, and bridge seam ownership in
   WP0.3 before implementing a new profile.

### Required support receipt

```json
{
  "schema_version": "vertical-support-v1",
  "support_id": "tree-or-structure-id",
  "support_kind": "tree",
  "source_version_id": "source-version-id",
  "world_id": "Forseti",
  "district_h3": "8a...",
  "h14": "8e...",
  "support_level_id": 0,
  "base_elevation_ft": 0,
  "supported_level_id": 1,
  "surface_elevation_ft": 12,
  "ceiling_height_ft": 15,
  "allowed_movement_modes": ["climb"]
}
```

### Gate

- Schemas validate examples for cave, open-sky forest, canopy, tower floor,
  bridge, and fall opening.
- No runtime behavior changes.
- The clearance and bridge seam fixtures in WP0.3 are specified and agreed.

## Phase 1 - Read-only vertical stack index

### Deliverables

1. Implement `VerticalStackIndexService`.
2. Read canonical packages and scope projections only; perform no generation
   and no mutation.
3. Index records by:

   ```text
   world_id
   level_id
   district_h3
   h14
   support_id
   ```

4. Return:
   - available levels;
   - surface kind/passability;
   - elevation and ceiling;
   - support IDs;
   - explicit vertical openings;
   - dependency/version state;
   - lower and upper landing candidates.
5. Extend scope diagnostics, not the gameplay authority, with a compact
   stack summary.

### Service methods

```php
stackAtH14(StackReadContext $context, string $h14): array
supportsAt(StackReadContext $context, int $level_id, string $h14): array
openingsAt(StackReadContext $context, int $level_id, string $h14): array
landingCandidatesBelow(StackReadContext $context, int $level_id, string $h14): array
```

### Gate

- Exact H14 is stable across levels.
- Missing levels remain explicit.
- No q/r equality is accepted as cross-level identity.
- The stack index does not infer a movement edge from equal H14 strings. It
  reports packages available for client-side planning-surface selection.
- Campaign reads use one authorized pinned revision set. Read-only queries
  report missing coverage; the existing materialization flow can add newly
  published coverage without changing prior pins. Authoring reads use an
  explicitly selected publication or candidate set, not campaign state.

## Phase 2 - Support and ceiling semantics

### Deliverables

1. Implement `VerticalSupportResolverService`.
2. Extend `DistrictProfileRegistry` with explicit profile IDs:
   - `forest_floor`
   - `cave`
   - `forest_canopy`
   - `tower_floor`
   - `roof`
   - `bridge_surface`
3. Add `ceiling_kind` semantics:
   - `enclosed`: `ceiling_height_ft` is a physical bound;
   - `open_sky`: no structural upper volume is inferred.
4. Extend `DistrictCompileValidationService` to validate:
   - support IDs and source versions;
   - support footprint membership;
   - required lower-level support;
   - open-air cells outside supports;
   - unsupported floating cells;
   - duplicate or ambiguous support ownership.

### Elevation rules

For enclosed overlapping volumes:

```text
world_floor = layer_datum_ft + local_elevation_ft
upper_world_floor - (lower_world_floor + lower_clear_height_ft)
  - upper_slab_thickness_ft
  >= profile_minimum_free_gap_ft
```

For open sky:

- no clearance is inferred from the sky bound;
- positive layers require explicit tree/tower/structure support;
- the support's actual height supplies the layer elevation.
- Preserve the 5-ft free-gap game rule for enclosed forest/cave pairs. For
  tower floors, validate actual slab thickness and the profile's explicitly
  configured minimum free gap; the initial tower profile may set that gap to
  0. Do not apply a blanket 5-ft requirement to towers. The slab occupies
  volume below the upper walking surface and therefore reduces the actual
  free gap.
  `ceiling_height_ft` on an enclosed layer is clear height above its floor.
  See WP0.3 for fixtures and WP2.2 for the existing generator correction.

### Gate

- Existing forest/cave tests remain green.
- Open-sky level 0 is accepted explicitly.
- Positive layer without support fails publication.

## Phase 3 - Tower floor compilation

### Deliverables

1. Implement `TowerFloorCompiler` as a contribution compiler, not a new
   district authority.
2. Feed tower room/dungeon placements into `DistrictSurfaceCompiler`.
3. Compile one positive-level district package from all tower contributions
   plus explicit `open_air`.
4. Store tower source room/dungeon version IDs in the support/dependency
   receipt.
5. Validate exact tower floor footprint and interior room graph.
6. Detect ambiguous overlaps between tower structures and reject unless an
   explicit grade/seam rule exists.

### Floor contract

```text
floor_base_elevation_ft =
  ground_base_elevation_ft
  + cumulative floor heights below
  + cumulative slab thickness below
```

The tower placement owns interior walls, doors, rooms, stairs, elevators, and
balconies. The district compiler owns merged H14 ownership and the open-air
outside the tower footprint.

For each tower cell, add its room-local elevation to its tower floor base
in world feet, then subtract the receiving district layer's datum to derive
the compiled local elevation. Two towers on the same `level_id` may stand
at different heights. If either height is unrepresentable in the receiving
frame, block publication with a diagnostic; do not flatten, round away, or
clamp the difference to fit.

### Generation order

```text
base structure at level 0
  -> supported floor 1
  -> supported floor 2
  -> supported floor n
  -> roof/exterior connectors
```

### Gate

- A two-tower district compiles one canonical positive-level surface.
- A missing lower floor blocks every upper floor.
- Changing a support marks all transitive dependents stale for new
  activation; existing campaigns retain their coherent pinned stack.
- Overlapping tower footprints fail unless explicitly merged.

## Phase 4 - Shared-surface handoff and authored traversal

### Deliverables

1. Complete WP4.0 shared-H14 planning-surface handoff.
2. Extend `ConnectorDefinitionService` contracts for:
   - stairs;
   - ramp;
   - ladder;
   - climb;
   - elevator;
   - fall-only opening.
3. Keep the 5–20 H14 shared profile for generated forest/cave stair runs.
   Validate other stairs/ramps against their spans and slopes, and vertical
   shafts against explicit floor stops. Fall-only openings are directed
   landing queries, not stair paths.
4. Require explicit `support_id` when an authored connector belongs to a tree,
   tower, bridge, or other structure.
5. For authored connector traversal only:
   - complete current-level path;
   - commit connector transition;
   - reload exact destination level.

### Gate

- Eligible shared standing points allow view-only handoff with no connector.
  Coincident H14 addresses at different heights do not qualify.
- WP4.0 passes its one-move/rejection/supersession/shared-point tests.
- Authored stair/ladder/elevator connectors pass round-trip and path rules.
- Width offsets are unique, contiguous, and level-valid.

## Phase 5 - Bridge compiler

### Deliverables

1. Implement `BridgeConnectorCompiler`.
2. Compile an ordered centerline and deterministic width offsets.
3. Resolve both endpoints to exact supported H14s at one level.
4. Validate whole-foot elevation interpolation and slope.
5. Validate R10 border agreement when the bridge crosses districts.
6. Publish a bridge contribution as supported same-level surface over
   `open_air`.
7. Detect duplicate/grade collisions.

### Bridge generation rules

- A bridge does not create ordinary ground or support another vertical layer.
- A bridge does not exist without both endpoint supports.
- H14s below and beside the bridge remain open air.
- Changing either endpoint, floor elevation, or support invalidates the
  bridge package.

### Gate

- Single-level bridge movement works.
- Cross-R10 bridge movement uses exact shared H14 agreement.
- Missing endpoint support hard-fails generation.
- Two bridges at the same H14 require an explicit grade rule.

## Phase 6 - Canopy generation

### Deliverables

1. Implement `CanopyDistrictGenerator`.
2. Convert canonical forest tree supports into sparse positive-level H14
   cells.
3. Generate:
   - trunk/shared H14s;
   - branch surfaces;
   - climb/ladder/elevator openings;
   - branch bridges;
   - unsupported `open_air`.
4. Add explicit +1/+2/+3 dependency receipts to the tree support.
5. Restrict canopy movement to canonical branch H14s.

### Canopy elevation

```text
canopy_surface_elevation_ft =
  supporting_ground_elevation_ft + published tree support height
```

No arbitrary layer offset is permitted.

### Gate

- A tree without support metadata creates no canopy.
- Missing intermediate support prevents higher canopy.
- Open-air geographic adjacency is not traversable.
- A trunk at different standing heights requires the authored climb
  capability. A co-elevated shared standing point uses WP4.0 instead.

## Phase 7 - Fall and obstruction resolution

### Deliverables

1. Implement `FallLandingResolver`.
2. Resolve candidate landings by exact H3 stack and line of fall.
3. Detect intermediate canopy, bridge, floor, wall, roof, and open-air cells.
4. Return:
   - landing H14;
   - landing level;
   - `drop_ft`;
   - obstruction/failure;
   - permitted connector transition, if any.
5. Keep damage/gameplay application in the existing combat/movement owner.

### Gate

- A level-3 fall resolves deterministically to a supported landing.
- Equal H3 without a valid landing does not produce a teleport/fallback.
- Guarded/protected openings remain blocked or explicitly overridden.
- Existing bridge and open-air presentation can display the fall risk without
  becoming gameplay authority.

## Phase 8 - Editor, diagnostics, and rollout

### Deliverables

1. Add read-only stack diagnostics to the dungeon editor.
2. Show support source, level stack, ceiling/open-sky kind, elevation,
   dependency state, and connector IDs at an H14.
3. Add authoring controls for:
   - tower base and floor count;
   - tree support/climb points;
   - bridge endpoints/width;
   - fall-only openings.
4. Add feature flags:
   - `vertical_stack_index`
   - `tower_floor_generation`
   - `bridge_generation`
   - `canopy_generation`
   - `fall_resolution`
5. Follow the single delivery and enable order under **Dependency graph
   and rollout order**.

### Rollout gate

- No enabled feature writes to campaign state before isolated schema,
  compile, connector, scope, and runtime tests pass.
- A single live campaign verifies one forest, one cave, one tower stack,
  one bridge, and one drop.

## Data and migration strategy

1. Canonical package metadata remains the source of truth.
2. Runtime support/stack rows, if needed, are derived indexes only.
3. Do not copy support state into a second mutable owner table.
4. Existing canonical packages without support fields retain their existing
   behavior. They do not qualify as support for new positive layers until
   explicitly republished with support facts.
5. Add normalized metadata at the next publication/re-generation; do not
   rewrite historical published versions.
6. Existing campaign districts are not bulk-migrated. A new explicit publish
   or regeneration produces the upgraded contract.
7. An intent to enter a missing district uses the existing generation and
   publication flow. Once ready, the campaign loads a copy of that published version;
   this adds coverage and does not replace an already pinned district.
   There is no move/revision conflict to coordinate in that flow. A route
   cannot use missing geometry; plan the remaining route on the client
   once the exact district copy is available.
8. Replacing an already pinned district in a running campaign is not part
   of this rollout. If introduced later, make it an explicit atomic operation
   through existing owners. Block replacement when an occupied surface has
   no valid placement. Do not add a per-move revision handshake for ordinary
   generation or loading.

## API and projection changes

Prefer extending existing runtime scope payloads:

```json
{
  "h3_scope": {
    "level_id": 1,
    "vertical_stack": {
      "schema_version": "vertical-stack-h14-v1",
      "support_profiles": [],
      "available_levels": [],
      "shared_openings": []
    }
  }
}
```

Do not add a second client bootstrap path. `CanonicalScopeResolver` remains
the scope owner and receives the compact stack summary with the manifest.

## Test matrix

| Area | Required isolated coverage |
|---|---|
| Schemas | valid/invalid support, ceiling, dependency, bridge, fall |
| Stack index | exact H14, sparse missing levels, stale versions |
| Cave | 0/-1, -1/-2, transition paths, pair generation |
| Canopy | no support, one-level support, multi-level support, open air |
| Tower | floor dependency, multiple towers, stale upper floor, overlap |
| Bridge | endpoint support, width, slope, R10 boundary, grade collision |
| Elevation | whole-foot interpolation, 5-ft clearance, locked conflicts |
| Connectors | shared path, reciprocal endpoints, climb/elevator/drop |
| Runtime | view-only handoff; one move to selected layer; rejection and supersession preserve placement |
| Client | stack display, level control, generation/fall feedback |

Use functional isolated tests for each touched component. Run broader suites
only for required phase gates or explicit request.

## Acceptance criteria

The implementation is complete when:

1. One H3 stack contract covers cave, canopy, tower, bridge, stair, and fall.
2. Exact H14 identity is used for every support and connector.
3. Six-direction generation and positive/negative vertical checks pass from
   the same validation owner.
4. Open-sky, enclosed, and structure-derived layers are explicit and distinct.
5. Tower floors compile through existing room/dungeon/district owners.
6. Bridges and fall openings are explicit supported connectors.
7. Dependent upper packages invalidate on lower support changes.
8. Shared-point selection changes only the client view and pathfinding
   surface. One accepted ordinary move commits the selected level;
   authored connectors retain their separate traversal rules.
9. No competing vertical map, connector, movement, or support authority exists.
10. One live forest/cave/tower/bridge/drop scenario passes after isolated
    validation.

## Implementation stop conditions

Stop and resolve the contract before implementation if:

- a new subsystem duplicates `DistrictSurfaceCompiler`,
  `ConnectorDefinitionService`, or campaign actor placement;
- a positive layer has no explicit lower support;
- a bridge or transition endpoint cannot be represented by canonical H14;
- a proposed migration rewrites historical published versions;
- the client is asked to commit support or movement truth;
- open sky is being treated as structural ceiling support.

## Explicit work packages

The following work packages are the execution-level expansion of the phases
above. A work package is complete only when its code, schema, tests, and
documented contract all land together.

### WP0.1 - Canonical layer metadata

**Extend**

- `config/schemas/canonical_dungeon_aggregate.schema.json`
- `config/schemas/district_profile.schema.json`
- `config/schemas/district_generation_receipt.schema.json`
- `src/Service/Generation/DistrictProfileRegistry.php`
- `src/Service/Generation/ForestCaveDistrictProvisioner.php`

**Add**

- metadata concepts:
  - `level_kind`
  - `ceiling_kind`
  - `level_supports`
  - `support_receipts`
  - `dependency_receipts`
  - `vertical_openings`
- schema examples for:
  - open-sky forest;
  - enclosed cave;
  - sparse canopy;
  - tower floor;
  - roof.

**Rules**

- Level 0 forest declares `ceiling_kind: open_sky`; 1,000 ft is not treated as
  a roof or positive-level support.
- Negative cave layers declare `ceiling_kind: enclosed`.
- Positive forest canopy/tower layers require explicit support receipts.
- Existing historical packages remain valid only under a legacy profile that
  cannot originate a dependent positive layer.

**Tests**

- schema unit tests for each level kind;
- invalid mixed open-sky/structural-support cases;
- no implicit profile fallback for unsupported nonzero layers.

**Exit**

- Canonical packages can name the vertical semantics of a level without
  changing runtime behavior.

### WP0.2 - Support, stack, dependency, bridge, and fall schemas

**Add**

- `config/schemas/vertical_support.schema.json`
- `config/schemas/vertical_stack_h14.schema.json`
- `config/schemas/vertical_dependency_receipt.schema.json`
- `config/schemas/bridge_connector.schema.json`
- `config/schemas/fall_opening.schema.json`

**Rules**

- All objects use lowercase canonical R14 H14 strings.
- All level IDs are signed integers.
- Every dependency receipt pins the source version and H14/support identity.
- `support_kind` is closed per profile and extensible only by a schema/version
  change.
- Bridge and fall schemas require exact endpoint H14s and level IDs.

**Tests**

- PHP and JS schema parity fixtures;
- duplicate support ID;
- missing endpoint;
- invalid H3;
- stale source version;
- unsupported `support_kind`.

**Exit**

- All later code consumes validated contracts; no ad hoc associative arrays
  become owner shapes.

### WP0.3 - Height, coverage, and seam fixtures

- **Height:** publish an explicit `layer_datum_ft` in the common world
  reference frame. Existing forest/cave stair profiles use the documented
  20-ft datum spacing. Towers derive the datum from the base plus cumulative
  clear heights and slab thicknesses; canopy uses measured support height.
  Do not derive a new layer's absolute height from its level ID.
- **Clearance fixture (feet):** upper world floor `0`, lower datum `-20`,
  lower clear height `15`, required free gap `5`. With no modeled upper
  slab (`0`), lower local floor `0` passes at equality; `+1` and `+10` fail.
  With a `2`-ft upper slab, `-2` passes at equality and `-1` fails. Test each
  side as the candidate, open sky, and a paired connector whose two local
  elevations resolve to the same physical height. Exempt only the verified
  opening and its pair.
- **Coverage:** retain complete R10 address coverage for the first release to
  preserve the copy/index contract. Distinguish supported geometry (which
  may be impassable), published `open_air`, and unloaded/unknown data.
  Unknown is neither a walkable cell nor a known fall shaft.
- **Section through an H14:** describe walkable surfaces by world elevation,
  solid structure by occupied height interval, and enclosed clear space
  separately from open air. A cell can have a floor and a solid slab without
  making the slab navigable. Start with whole-foot heights and simple
  intervals, not a 3D physics or structural simulation. Pin these facts in
  the same canonical packages; the stack index only projects them.
- **Bridge seam:** each R10 owns only its own H14s. Pin disjoint segments
  to one bridge ID and revision. Assert matching crossing edges, width and
  a consistent elevation profile; reject duplicate ownership, an incomplete
  pair, or incompatible revisions.
- **Tower/bridge/street fixture:** model a street below an elevated bridge
  deck at the same H14, a neighboring open-air column, and a guarded roof
  edge. Put two towers with different bases and floor spacing in the same
  district and level, and connect unequal-height landings with a sloped deck.
  Verify that compilation preserves both world heights and rejects an
  unrepresentable height. Include separate clear room height and slab
  thickness. Verify the section and separate support/navigation
  facts in WP1–WP5; exercise the first intersected surface and obstructions
  in WP7. This complements, rather than replaces, the first forest/cave gate.

**Exit:** fixtures document the invariants independently of renderer and
generation behavior; WP2.2 must pass them before new layer generation.

### WP1.1 - Vertical stack index

**Add**

- `src/Service/Generation/VerticalStackIndexService.php`

**Read from**

- canonical district packages;
- compiled district surfaces;
- canonical room projection;
- scope manifest decisions;
- published connector receipts.

**Do not write**

- actor placement;
- campaign connector state;
- canonical package state;
- room/dungeon state.

**Index keys**

```text
world_id
level_id
district_h3
h14
support_id
```

**Methods**

```php
stackAtH14(StackReadContext $context, string $h14): array
supportsAt(StackReadContext $context, int $level_id, string $h14): array
openingsAt(StackReadContext $context, int $level_id, string $h14): array
landingCandidatesBelow(StackReadContext $context, int $level_id, string $h14): array
```

`StackReadContext` is a proposed typed input: world plus an explicit source
revision set, campaign-bound and authorized for gameplay reads. Derive this
index from existing canonical surfaces and H3 indexes; do not introduce a
second geometry store or fetch neighbors for an exact district read.

**Tests**

- sparse 0/+2 stack;
- no inferred level +1;
- exact H3 equality;
- multiple supports on one H14;
- missing/stale source package;
- no mutation on read.

**Exit**

- Any consumer can read a deterministic vertical stack without reconstructing
  package internals.

### WP1.2 - Scope projection extension

**Extend**

- `src/Service/NativeH3ScopeService.php`
- `src/Service/CanonicalRoomProjectionService.php`
- `src/Service/MapVisualStateProjector.php`
- `src/Controller/HexMapController.php`
- `js/v2/scope/CanonicalScopeResolver.js`

**Add to the existing scope payload**

```json
{
  "vertical_stack": {
    "schema_version": "vertical-stack-h14-v1",
    "available_levels": [],
    "support_profiles": [],
    "shared_openings": [],
    "dependency_status": "ready"
  }
}
```

**Rules**

- Extend the current runtime bundle; do not create a parallel scope endpoint.
- Preserve exact canonical IDs.
- Omit mutable actor/gameplay state from the stack.

**Tests**

- projection includes only the accepted scope;
- loading a newly published neighbor extends coverage without changing
  existing campaign pins;
- client cache retains canonical stack metadata;
- two campaigns with different pins never share a mutable or stale summary;
- no behavior switch is enabled in this phase.

**Exit**

- Client and server consume the same compact stack contract.

### WP2.1 - Vertical support resolver

**Add**

- `src/Service/VerticalSupportResolverService.php`

**Resolve**

- support owner and source version;
- supported lower/upper level;
- support footprint H14s;
- support and destination elevations;
- allowed movement/transition modes;
- stale or missing dependencies.

**Extend**

- `DistrictProfileRegistry` with `profile_kind`;
- `DistrictCompileValidationService` with support checks.

**Rules**

- Same H14 plus no support is not sufficient.
- For the first release, require committed support immediately below tower
  floor cells. Keep support references independent of cell ownership so
  explicit lateral support (such as a cantilever or branch) can be added
  later. Never infer support merely from matching H14s or adjacent levels.
- One H14 may have multiple supports only when their ownership and grade are
  explicitly disambiguated.

**Tests**

- tree support;
- tower structural support;
- missing lower layer;
- duplicate support conflict;
- stale source receipt;
- unsupported positive layer.

**Exit**

- Generation has one authoritative yes/no source for positive-layer support.

### WP2.2 - Open-sky and enclosed-volume validation

**Extend**

- `DungeonEditorService`
- `RoomEditorService`
- `DistrictCompileValidationService`
- `PublishedDistrictCopyService`
- canonical dungeon/room validators.

**Rules**

- `open_sky` does not act as a physical ceiling.
- Enclosed layers retain floor-to-ceiling clearance.
- Positive layer generation may not infer support from a large sky ceiling.
- Only verified paired transition H14s are exempt from ordinary clearance.
- Replace the current cave generation bounds in
  `ForestCaveDistrictProvisioner::planVerticalElevationSeparation()` with
  the common-datum rule. The current method remains wrong for world/slab
  separation and continues to skip positive pairs. Solve lower and upper
  constraints together, reject empty intervals or locked conflicts, and
  recheck clearance and same-level edge continuity after compilation,
  before publication.

**Tests**

- level 0 forest with `ceiling_kind: open_sky`;
- enclosed cave/tower overlap;
- the WP0.3 exact-boundary, over-limit, and thicker-slab cases;
- locked transition H14;
- impossible/invalid support envelope.

**Exit**

- The 1,000-ft forest ceiling can never be mistaken for a tower/canopy
  support.

### WP3.1 - Tower floor contributions

**Add**

- `src/Service/Generation/TowerFloorCompiler.php`

**Reuse**

- `RoomEditorService`
- `DungeonEditorService`
- `DistrictSurfaceCompiler`
- `CanonicalRoomProjectionService`
- existing room placement/version ownership.

**Input**

- tower structure receipt;
- source room/dungeon versions;
- placement origin/rotation;
- floor index;
- lower-level support receipt.

**Output**

- a level-scoped surface contribution:
  - floor H14s;
  - wall/door/stair terrain;
  - open-air exterior;
  - source placement refs;
  - floor/dependency metadata.

**Rules**

- Tower floors are contributions, not district identities.
- Multiple towers may compile into one positive-level district package.
- Ambiguous footprint overlap is rejected.
- A floor cannot float across unsupported H14s.
- Publish clear room height and slab thickness separately. Validate the
  actual occupied interval and support reference; defer cantilevers until
  lateral support is explicitly modeled and tested.

**Tests**

- one tower, one floor;
- multiple floors;
- two towers in one district;
- overlap rejection;
- lower-floor missing;
- room/dungeon version stale.

**Exit**

- Tower interiors compile through existing room/dungeon ownership into one
  canonical layer.

### WP3.2 - Tower dependency invalidation

**Add**

- `src/Service/Generation/SupportDependencyReceiptService.php`

**Pins**

- lower-level package version;
- tower structure/room versions;
- connector versions;
- support IDs and H14s.

**Behavior**

- Track transitive dependencies across floors, openings, canopy and bridge
  segments. Mark affected revisions ineligible for **new activation**, not
  invalid for an already pinned campaign.
- Do not rewrite historical published versions.
- Republish dependents in dependency order. Materialize new coverage as a
  compatible set without repinning existing districts. In-place replacement
  of a live campaign's pinned set is deferred; do not add that write path here.

**Tests**

- lower floor republish;
- stair source change;
- bridge endpoint change;
- unchanged support reuse;
- stale package rejection on new activation;
- lower-floor change invalidates upper floors and attached bridges transitively;
- republishing and attaching new coverage do not change existing pins.

**Exit**

- No new activation can mix revisions; existing pinned campaigns remain playable.

### WP4.0 - Shared-H14 planning-surface handoff

WP4.0 formalizes the intended client-side behavior:

- The stack index reports accepted packages that represent the actor's
  canonical shared standing point: exact H14, same world elevation, usable
  on both surfaces. A street and a bridge deck in the same H14 column at
  different heights are not eligible.
- The map toolbar switches the rendered package and planning/pathfinding
  surface without moving the actor or calling a movement endpoint. View
  selection does not change the actor's current level or persist placement.
- A preview does not discover cells or retarget interactions or combat.
  Generate Districts eligibility, target scope, and submission use the
  committed actor location, never the selected planning surface.
- The shared H14 is mapped into the selected package and remains the path
  origin.
- A click on that selected surface runs the client pathfinder against that
  package's canonical cells.
- The current `_resolveSharedH14LevelCapability()` H14-only test is replaced
  by the stack index's standing-point result.
- The existing move request carries the trusted path and destination layer.
- The server commits through the ordinary move and runtime delta. The actor's
  committed placement does not change until acceptance. Selecting another
  view does not cancel a move the server already accepted. Serialize pending
  moves per actor, and do not let an older response replace a newer accepted
  placement or restore a superseded view selection.
- Replace the current toolbar-triggered move and queued auto-descent in
  `GameShell` with view-only selection and one ordinary destination move.
  Do not retain the old two-step path as a fallback.

Authored stairs, ladders, elevators, ropes, and similar objects remain
explicit traversal connectors because they are objects/modes with interaction
and destination rules. They are not required for a shared-H14 planning
handoff.

**Exit:** an isolated forest/cave fixture proves view-only switching without
a movement request, planning on either surface, and exactly one ordinary
commit for an accepted move. Test rejection and supersession, immediate
switch-back while stationary, and denial away from the shared point followed
by successful switching after returning. In the tower/bridge/street fixture,
verify that coincident H14 addresses at different heights cannot hand off.
Verify that preview and switch-back leave discovery, interaction/combat
context, and generation eligibility unchanged.

### WP4.1 - Shared transition connector extensions

**Extend**

- `ConnectorDefinitionService`
- `DistrictTransitionRules`
- `MovementResolverService`
- `NativeHexMovementService`
- canonical dungeon and connection validation.

**Support**

- stairs;
- ramps;
- ladders;
- climb routes;
- elevators;
- fall-only openings.

**Connector fields**

- exact from/to H14 and level;
- shared path/width;
- support ID;
- allowed movement modes;
- elevation profile;
- transfer H14;
- guard/load/fall metadata.

**Tests**

- 5–20 H14 generated forest/cave stair paths; compact shafts with explicit
  stops; directed falls without reciprocal endpoints;
- whole-foot interpolation;
- width offsets;
- missing reciprocal endpoint;
- for authored connectors, approach completes before transition commit.
- shared-point view and ordinary-move behavior is covered in WP4.0.

**Exit**

- One connector owner handles every supported vertical transition kind.

### WP4.2 - Tower stair/elevator overlays

**Add**

- tower vertical-transition compilation through the tower floor contribution.

**Rules**

- Each supported floor repeats the same exact stair/elevator H14 stack.
- Elevator/lift openings may use a compact H14 path while preserving explicit
  floor endpoints.
- A stair path remains continuous on every participating floor.

**Tests**

- 1→2→3 floors;
- missing middle floor;
- inconsistent shared H14;
- floor-height change;
- stale upper connector.

**Exit**

- Tower vertical movement is represented by the shared transition contract,
  not special map logic.

### WP5.1 - Bridge connector compiler

**Add**

- `src/Service/Generation/BridgeConnectorCompiler.php`

**Input**

- source/destination supports;
- same level;
- endpoint world elevations (different heights within the same level are
  permitted when the deck profile meets the movement slope limit);
- centerline;
- width;
- grade/guard/load policy.

**Output**

- bridge H14 cells;
- exact border segments;
- connector receipt;
- fall openings;
- dependency receipt.

**Tests**

- one-R10 bridge;
- cross-R10 bridge;
- variable width;
- missing endpoint;
- slope limit;
- unequal-height landings with a traversable grade, and a steeper rejected deck;
- duplicate grade/collision;
- endpoint movement after regeneration.

**Exit**

- Bridges are compiled same-level support connectors, not ground or floors.

### WP5.2 - Bridge R10 agreement

**Extend**

- `DistrictCompileValidationService`
- `NativeH3ScopeService`
- `PublishedDistrictCopyService`

**Rules**

- Each R10 publishes only its own H14 segment. Both segments agree on the
  crossing edges, width and whole-foot height profile, under the same bridge
  ID and pinned revision. Neighboring elevations must meet the slope limit.
- Adopt both segments as a compatible set; never expose a partial bridge.
  Changing one side requires reconciling its dependent segment before new
  activation, without rewriting the existing pinned publication.

**Tests**

- six-direction crossing;
- stale opposite segment;
- mismatched width;
- mismatched grade;
- supported endpoint disappearance.

**Exit**

- A bridge cannot be one-sided across an R10 boundary.

### WP6.1 - Forest tree support publication

**Extend**

- placeable/canonical definition projection for tree supports;
- forest generation obstacle receipts.

**Support fields**

- trunk footprint;
- support H14;
- tree height;
- canopy elevation;
- branch reach;
- maximum supported level;
- climb mode.

**Tests**

- supported and unsupported tree;
- stale tree replacement;
- multiple tree footprints;
- invalid canopy height.

**Exit**

- Forest generation exposes explicit canopy supports without making every
  tree-cluster cell a canopy.

### WP6.2 - Canopy district generation

**Add**

- `src/Service/Generation/CanopyDistrictGenerator.php`

**Rules**

- Generate sparse +1/+2/+3 cells from canonical tree supports.
- Mark unsupported H14s `open_air`.
- Generate trunk/climb connectors and branch bridges.
- Require lower-level support for every higher component.
- Reconcile branch edges in six directions.

**Tests**

- one supported +1 cell;
- missing +1 support for +2;
- branch crossing;
- open-air adjacency not traversable;
- support regeneration invalidates canopy.

**Exit**

- Canopy exists as a sparse canonical district profile over explicit tree
  supports.

### WP7.1 - Fall landing resolver

**Add**

- `src/Service/FallLandingResolver.php`

**Resolve from**

- vertical stack index;
- canonical openings;
- bridge/roof/balcony edges;
- passability/support metadata.

**Return**

```php
[
  'landing_h14' => '...',
  'landing_level_id' => 0,
  'drop_ft' => 30,
  'obstructed' => false,
  'obstruction' => null,
]
```

**Tests**

- ground landing;
- intermediate floor interception;
- bridge obstruction;
- missing landing;
- guarded opening;
- same H3 stack with no support.

**Exit**

- Exact stack landing is deterministic without mutating placement.

### WP7.2 - Gameplay fall integration

**Extend**

- movement/action owner;
- combat resolution owner;
- actor state persistence.

**Rules**

- Landing resolution happens before position commit. Walk the fall line in
  physical height order: the first intersected surface either provides a
  valid landing or obstructs the fall. Do not skip a solid obstruction to
  reach a passable floor below it, or treat unloaded coverage as air.
- Reuse `MovementResolverService::calculateFallDamage()` and the existing
  actor/combat owners; the new resolver only finds the landing, drop and
  obstructions.
- A failed landing does not teleport or silently reposition the actor.

**Tests**

- valid fall;
- blocked fall;
- encounter fall;
- survival/death handoff through existing state owners.

**Exit**

- Drops are gameplay actions, not display-only transitions.

### WP8.1 - Editor diagnostics

**Extend**

- dungeon editor status and H14 inspector;
- room inspector for support/ceiling metadata;
- existing GM tooling.

**Show**

- current H14 stack;
- level/support identity;
- ceiling kind/height;
- dependency state;
- shared openings;
- bridge path;
- fall landing.

**Rules**

- Diagnostics never become write authority.
- The editor invokes existing room/dungeon commands for changes.

**Tests**

- correct source labels;
- stale dependent display;
- no raw JSON in user-facing messages.

**Exit**

- A GM can inspect why a level, bridge, or landing is valid/invalid without
  querying the database manually.

### WP8.2 - Feature-gated rollout

**Flags**

- `vertical_stack_index`
- `tower_floor_generation`
- `bridge_generation`
- `canopy_generation`
- `fall_resolution`

**Enable order:** follow **Dependency graph and rollout order** below.

**Exit**

- One live campaign passes:
  - forest/cave;
  - one tower with 3 floors;
  - one skybridge;
  - one level-3 fall;
  - one tree canopy.

## Dependency graph and rollout order

1. **WP0:** contracts, geometry and compatibility fixtures.
2. **WP1:** pinned read-only stack. Enable diagnostics as each read surface
   is ready; WP8.1 can proceed in parallel once its inputs stabilize.
3. **WP2:** support and common-datum clearance. Build the first tower
   contribution (WP3.1) behind a flag once these checks pass; implement
   revision-set activation and invalidation (WP3.2) before enabling writes.
4. **WP4:** pass shared-H14 planning-surface handoff (WP4.0), while explicit
   stair/ladder/elevator traversal remains an object/connector concern.
5. **WP5:** enable bridge seams only with compatible pinned segments.
6. **WP6:** enable canopy using the support, climb and bridge contracts
   already delivered by WP2, WP4 and WP5.
7. **WP7:** enable fall landing and gameplay only after stack and opening
   conformance; until then open air is not a normal movement destination.
8. **WP8.2:** complete rollout verification in a designated test campaign.

## Change control

- Changing the contract version requires schema and producer/consumer updates.
- Adding a profile does not require a new subsystem if it uses the same
  support/stack/connector owners.
- Removing or replacing a current owner requires explicit migration and
  retirement of the old path.
- No phase may land with a silent legacy fallback.
