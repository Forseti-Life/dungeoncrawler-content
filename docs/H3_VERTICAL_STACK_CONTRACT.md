# H3 vertical stack contract

- Status: normative target architecture.
- Implementation plan: [H3_VERTICAL_STACK_IMPLEMENTATION_PLAN.md](H3_VERTICAL_STACK_IMPLEMENTATION_PLAN.md)
- Contract version: `h3-vertical-stack-v1`

This contract defines one vertical model for forest/cave layers, forest
canopies, tower floors, city floors, bridges, stairs, ramps, ladders,
elevators, drops, and other supported surfaces. It extends the native H3
district contracts; it does not create a second map, movement, or connector
authority.

## 1. Authority boundaries

1. Canonical H3 R10 district packages own geometry and vertical metadata.
2. The campaign actor and runtime owners remain authoritative for mutable
   actor placement, encounter state, and committed movement.
3. The existing map stack projects the accepted canonical surfaces. It does
   not infer support, create connections, or commit movement.
4. `ConnectorDefinitionService` remains the owner of persistent connectors.
5. The movement resolver consumes accepted geometry and connectors. It does
   not derive a new level transition from H3 proximity alone.
6. There must be one implementation path per capability. Forest, cave,
   canopy, tower, bridge, and drop consumers extend this contract rather than
   maintaining independent vertical-scope engines.

The producer and the compiled layer are distinct:

- A natural distributed surface such as forest, cave, or forest canopy may
  own a district-level generation profile.
- A bounded structure such as a tower is owned by the room/dungeon or
  structure generator and contributes one or more placements to a district
  layer.
- The canonical district layer compiles all accepted contributions into one
  authoritative H14 surface for that level. A tower floor is an overlay
  contribution, not a competing district identity.

## 2. Identity and stack model

Use the exact tuple below as the canonical layer identity:

```text
(world_id, level_id, district_h3_r10)
```

Use exact H3 R14 identity for tactical cells. **A shared H14** is a
canonically identified, usable standing point represented at the same H14
and world elevation in two or more accepted layer packages. Matching H14
strings alone do not qualify: a street and bridge deck at different heights
share a column, not a standing point. While the actor is on a shared standing
point, the client may select any accepted package that represents it without
a connector. The selected surface's movement rules still apply.

For each H14, the canonical vertical stack is an ordered set of optional
layer records:

```text
level_id
surface_kind
elevation_ft
ceiling_kind
ceiling_height_ft
passable
support_id
support_kind
vertical_openings
```

The stack is sparse. A district or structure may have level 0, level 2, and
no level 1 at a given H14. Missing intermediate layers are unavailable, not
implicitly generated.

The first rollout retains full R10 address coverage for published layers:
supported geometry, published `open_air`, and unloaded or unknown coverage
are distinct. Unknown does not establish a fall shaft or a walking surface.
Gameplay reads use one authorized campaign-pinned set of package revisions.

Within an H14 column, distinguish walking surfaces, solid height intervals,
enclosed clear space, and open air. A support relationship explains what
holds a surface up; an opening or connector explains how an actor can move
between surfaces. Neither relation follows automatically from the geometry.

Runtime actor placement remains:

```text
(world_id, level_id, h3_index_res14)
```

The client may cache all canonical metadata, but server gameplay state remains
authoritative.

## 3. Required layer metadata

Every layer-capable district publishes:

- `world_id`
- `level_id`
- `district_h3`
- `level_kind`: `terrain`, `cave`, `canopy`, `tower_floor`, `roof`, or another
  explicit supported kind
- `ceiling_kind`: `enclosed` or `open_sky`
- `ceiling_height_ft`
- `level_supports`: support requirements for the layer
- `vertical_openings`
- `district_elevation_profile`
- canonical `compiled_surface`

`ceiling_height_ft` is a physical vertical-volume bound, not a generic layer
separator:

- enclosed layers use the actual floor-to-ceiling clearance;
- open-sky layers use an explicit non-limiting bound and `ceiling_kind:
  open_sky`;
- level 0 forest currently uses `1000` with open-sky semantics.

Positive floors, canopies, and bridges must not reinterpret the level-0 sky
bound as a structural support.

## 4. Elevation semantics

1. `elevation_ft` is an integer within `-20..20` in the layer-local frame.
2. Whole-foot values are valid. Elevation is not quantized to 5-ft steps.
3. A same-level passable neighbor edge must satisfy the movement slope limit.
4. Physical comparison uses `world_floor_ft = layer_datum_ft + elevation_ft`
   in a common vertical reference, never `level_id` alone.
5. Existing generated forest/cave stair runs use the established physical
   relationship `20 * level_id + local_elevation_ft`; support-specific
   layers may define a structure datum instead.
6. Use the shared standing-point definition in section 2 for view handoff.
   Neither structural support nor geographic overlap establishes eligibility
   by itself.

## 5. Horizontal boundary controls

For every generated R10, validate all six R10 directions:

```text
N, NE, SE, S, SW, NW
```

The generator must:

1. match exact R14 H3 border identities;
2. prevent duplicate district ownership of one H14 tuple;
3. require passable-to-passable continuity when a route is intended;
4. preserve an impassable cliff, wall, water, or open-air boundary when no
   route exists;
5. reconcile editable boundary elevations and hard-fail locked conflicts;
6. validate bridges or supported connections separately from ordinary ground;
7. never rewrite already committed neighboring canon.

Missing neighbors are represented as missing/loading/blocked/queued states.
They are never treated as empty walkable space.

## 6. Vertical clearance controls

For overlapping enclosed volumes:

```text
upper_world_floor - upper_slab_thickness_ft
  - (lower_world_floor + lower_clear_height_ft)
  >= profile_minimum_free_gap_ft
```

Enclosed `ceiling_height_ft` measures clear height, not slab thickness.
The generated forest/cave profile keeps a 5-ft minimum free-gap rule.
Tower profiles validate actual slab thickness and an explicitly configured
minimum free gap, which may be 0. A slab occupies physical volume below the
upper walking surface; it is not itself usable clearance. Reconcile editable
floors only; a locked, impossible, or malformed overlap is a publication
error.

Only the verified cells of a paired opening are exempt from enclosed-volume
clearance for that layer pair. A shared H14 is a view/planning handoff point,
not a clearance exemption by itself.

For open sky, clearance is not inferred from `ceiling_height_ft`. Positive
layers require a `support_id` and an explicit support envelope.

## 7. Vertical transition paths

Supported transition kinds are:

- stairs;
- ramp;
- ladder;
- elevator;
- climb route;
- fall-only opening.

A transition contract contains:

- `transition_id`;
- `support_id`, when support-owned;
- `from_level_id` and `to_level_id`;
- ordered `path_h14`;
- `width_h14`;
- `upper`/`lower` direction;
- per-cell `elevation_ft`;
- `transfer_h3`;
- `allowed_movement_modes`;
- fall/guard/load metadata, where applicable.

Normative transition invariants:

1. Generated forest/cave stair runs share an ordered path of 5–20 unique,
   adjacent H14s and transfer at its terminal H14. Stair and ramp profiles
   use whole-foot elevations and respect the movement slope limit.
2. Ladders, climb routes and elevators can use a single H14 column, but
   require explicit supported stops and permitted directions.
3. Fall openings are directed and have no reciprocal-path requirement.
   The landing resolver checks the supported stack and obstructions.
4. Explicit connectors are required for stair, ladder, elevator, rope, and
   similar authored traversal. A canonical shared H14 may instead be used for
   a client-side planning-surface switch and a subsequent ordinary move into
   that selected surface.
5. A locked transition path cannot be silently rebuilt or flattened.

For surface paths the width may be greater than one H14. The path is an ordered
centerline; `width_h14` stores deterministic perpendicular offsets. Every
offset must be a valid, indexed H14.

## 8. Forest and cave

### Level 0 forest

- R10 surface is canonical forest ground.
- Ordinary level 0 is `ceiling_kind: open_sky`.
- Trees are canonical placed supports, not implicit district geometry.
- Generated missing R10s may create a level 0 / lower-level paired component.
- A cave actor may request generation of the paired forest/cave R10; the
  generator normalizes the request to the paired component.

### Negative cave levels

- Each cave layer is a sparse/roomed canonical surface at level `< 0`.
- A cave layer has an explicit enclosed-volume bound.
- Same-level R10 boundaries use ordinary passable/impassable continuity.
- A cave layer may extend only where its support/generation policy permits.
- A cave/forest shared H14 allows the client to select the other accepted
  planning surface. Authored stairs/ladders/elevators that represent a
  separate traversal mode continue to use the explicit connector contract.

## 9. Forest canopy

Canopy is a sparse positive-level stack supported by trees. It is not a copy
of the forest surface and does not use the 1,000-ft open-sky bound as a
structural floor.

A canopy support publishes:

```text
support_id
support_kind: tree
footprint_h14
ground_h14
base_elevation_ft
canopy_elevation_ft
height_ft
climbable
branch_reach_h14
maximum_level
```

Generation rules:

1. Level +1 cells exist only where a level-0 support owns that H14 or a
   connected branch extends from one.
2. Unsupported H14s on the canopy layer are `open_air` and nonpassable.
3. Connected branch cells must be supported on both ends and satisfy the
   same-level movement slope limit.
4. A trunk H14 is shared by the involved layers and carries explicit climb or
   ladder behavior.
5. A canopy actor may move to neighboring canopy H14s only where branches are
   canonical. Open-air geographic adjacency is not a movement path.
6. A level +2/+3 canopy layer depends on the support published at the level
   below. It is not inferred from a tree height alone.

## 10. Tower floors

Towers use `support_kind: tower`. A tower is a structure-owned room/dungeon
generation result, not a new natural district type. Its level-0 base and each
upper floor are authored/generated placements that compile into the owning
district layer.

Multiple tower structures may contribute to the same positive-level district
package. Their footprints must not overlap ambiguously; skybridges and
connectors are separate contributions.

A level-0 tower object publishes:

```text
structure_id
footprint_h14
base_elevation_ft
floor_count
floor_heights_ft
slab_thickness_ft
stair_h14_path
entry_h14s
```

For each floor:

```text
floor_base_elevation_ft =
  ground_base_elevation
  + cumulative prior floor heights
  + cumulative slab thickness
```

Generation rules:

1. The first release requires committed tower support at the same H14 on
   level n-1. Keep the support reference explicit so later cantilevers can
   reference validated lateral support without changing H14 identity.
2. H14s inside the footprint are floor, wall, door, stair, or other tower
   terrain.
3. H14s outside the footprint are `open_air` and cannot be treated as city
   ground.
4. Stair/elevator H14s repeat across the exact supported floor stack.
5. A regenerated lower floor invalidates transitive dependents for new
   activation. Existing campaigns retain their pinned revision set until a
   compatible replacement can be adopted safely.
6. A tower floor cannot float across a missing support, unsupported H3, or
   unmaterialized lower level.

This design supports arbitrary floor counts without introducing a new
coordinate system.

Convert each tower cell from its floor base plus local elevation into world
feet, then into the receiving district's local datum. The same `level_id`
does not imply equal world heights for different towers. Reject a height the
receiving layer cannot represent rather than clamping or flattening it.

For tower generation, the canonical relationship is:

```text
district layer n
  <- compiled tower floor placement(s)
  <- source room/dungeon versions
  <- support validation against district layer n-1
```

The tower placement owns its interior room graph, doors, walls, and local
floor metadata. The district layer owns the merged H14 surface, cross-tower
navigation, open-air exterior, and canonical level identity.

## 11. Bridges and skybridges

Bridges are same-level connectors with a supported path, not ground
generation.

Required bridge fields:

```text
connector_kind: bridge
structure_id
from_support_h14
to_support_h14
level_id
centerline_h14
width_h14
surface_height_ft
guarded
load_class
fall_openings
```

Generation rules:

1. Both endpoints must be supported at the bridge level.
2. The centerline and width offsets are exact canonical H14s.
3. Endpoints on the same level may have different world elevations.
   Interpolate the deck in whole feet and enforce the movement slope limit.
4. Unsupported H14s below or beside the bridge remain `open_air`.
5. R10 crossings use disjoint, singly owned H14 segments under one bridge
   ID and revision. Both sides agree on crossing edges, width and elevations;
   the complete compatible set activates before traversal.
6. Two bridges may overlap only with an explicit grade/overlap rule.
7. A bridge at one level does not create support on another level.

## 12. Drops, cliffs, and fall resolution

A vertical fall opening contains:

```text
origin_h14
origin_level_id
candidate_landings
drop_ft
requires_connector
guarded
```

Resolution rules:

1. Query the exact H3 stack and line of fall.
2. Resolve the first intersected surface in physical height order. It may
   provide a supported landing or block the fall; never skip an obstruction.
3. Respect explicit protected openings and intermediate obstructions.
4. Do not silently land on a lower H3 merely because it has the same
   geographic identity.
5. Return `drop_ft`, landing H14, level, obstruction reason, and whether the
   fall was blocked or converted into a permitted connector transition.
6. Bridges, balconies, rooftops, and canopy edges may declare fall-only
   openings without making the opening a normal movement connector.

## 13. Generation dependency order

For a base-ground feature:

```text
level 0 support
  -> supported positive/negative level
  -> same-level connectors
  -> vertical connectors
  -> campaign runtime copy
  -> population
```

For a tower:

```text
level 0 tower base
  -> level 1 floor
  -> level 2 floor
  -> level 3 floor/roof
  -> skybridges and external connectors
```

For a forest canopy:

```text
forest floor and tree supports
  -> lower-branch layer
  -> crown layer
  -> branch bridges
  -> climb/fall connectors
```

Every dependent package pins the source versions it consumes. A lower-layer
or endpoint change invalidates transitive dependents for new activation.
Adding a newly published district fills missing campaign coverage without
replacing existing pins. Republishing canon does not switch a running
campaign to the new versions. In-place replacement is outside this rollout;
any future replacement must be explicit, atomic, and blocked if an occupied
surface has no valid destination.

## 14. Validation and failure contract

Generation and publication must fail loudly on:

- missing support at a required H3;
- duplicate or ambiguous support ownership;
- missing exact H14 on the adjacent layer;
- unsupported floating surface;
- R10/H14 ownership overlap;
- same-level boundary discontinuity;
- vertical clearance violation;
- transition path mismatch;
- duplicate bridge grade;
- missing connector endpoint;
- ceiling/support metadata mismatch;
- stale dependent package;
- fall landing with no supported resolution.

Do not silently:

- clamp a locked elevation;
- infer a connector from equal H3 strings;
- promote open air to ground;
- generate a missing intermediate floor;
- preserve a stale dependent package;
- use q/r equality across different level frames.

## 15. Runtime and client behavior

1. The client receives canonical immutable stack metadata and may cache it.
2. At an eligible shared standing point (section 2), the client may select
   any accepted package that represents that point without committing an
   actor move.
3. The selected package becomes the planning/pathfinding surface. The actor
   remains anchored at the shared H14 until a destination move is accepted.
4. The client submits the planned path and destination layer as one ordinary
   authoritative move request.
5. The server trusts the client-planned path and persists the accepted
   placement through the ordinary move and runtime delta. Rejection leaves
   placement unchanged; stale responses must not overwrite a newer
   accepted result. View selection does not undo a committed move.
6. After commit, the actor-centered scope reloads the destination layer.
   Switching back without moving works while the actor is on the shared
   standing point. After leaving it, the actor must reach a standing point
   shared with the other surface before switching back.
7. Authored stairs/ladders/elevators remain explicit traversal modes when the
   feature is represented by an object/connector rather than a shared
   planning surface.
8. Preview changes only the view and planning surface. It does not reveal
   unexplored fog or change interaction or combat targeting. Generation
   eligibility and requests use the actor's committed location and level;
   cave requests may target the paired forest/cave component when supported.

## 16. Required schema concepts

The implementation may use multiple schema documents, but the concepts below
must have one canonical representation:

```text
layer_identity
ceiling_contract
support_contract
vertical_stack_h14
vertical_transition
bridge_connector
fall_opening
dependency_receipt
```

Do not create separate forest-only, cave-only, tower-only, and bridge-only
copies of the same identity or connector rules. Profile-specific fields live
inside the shared contract.

## 17. Conformance coverage

Focused tests must cover:

1. six same-level R10 directions;
2. exact H14 border identity and elevation continuity;
3. level 0/-1, -1/-2, and supported positive-level pairs;
4. enclosed versus open-sky ceiling behavior;
5. 5–20 H14 transition paths with whole-foot interpolation;
6. tree/canopy support and absence;
7. tower dependency and floor regeneration invalidation;
8. bridge width, endpoint support, and R10 crossing;
9. fall landing and obstruction;
10. stale/dependent package rejection;
11. view-only handoff at an eligible shared standing point, with no connector
    or movement request; reject same-column street/deck overlap;
12. one ordinary move commits the selected layer; rejected and superseded
    moves preserve placement; return switching works only at a shared point.
    Explicit connector traversal keeps its own approach and commit order;
13. identical canonical metadata on server and client.

## 18. Current implementation status

Already implemented:

- six-direction same-level district reconciliation;
- exact H14 canonical publication and boundary indexing;
- forest/cave paired generation;
- whole-foot 5–20 H14 authored transition paths;
- connector validation for paired layers;
- prototype cave/forest layer switching; the toolbar currently moves the actor
  and auto-descent queues a second move. WP4.0 replaces both;
- a generation-time clearance check for the negative stack; its bounds
  still need the common-datum/slab correction in implementation-plan WP2.2;
- prototype `_switchSharedH14Level()` movement and `_resolveSharedH14LevelCapability()`
  H14-only selection; WP4.0 replaces them.

Required follow-up work:

- allow cave actors to request the paired forest/cave generation component;
- define `ceiling_kind` for open-sky level 0;
- validate general positive-level support with the stack model;
- add tree/canopy support receipts;
- add tower floor support/dependency receipts;
- add bridge connector validation and sparse open-air surfaces;
- implement fall landing and drop resolution;
- invalidate dependent upper layers on lower-layer republishing;
- formalize and test shared-H14 planning-surface handoff (WP4.0).

## 19. Reuse and build inventory

### Reuse without a new domain owner

- `DistrictSurfaceCompiler`: compiles a dungeon's room placements into one
  authoritative H14 layer. Tower/canopy placements become inputs to this
  compiler.
- `DungeonEditorService` and `RoomEditorService`: own source room graphs,
  placements, walls, doors, and interior floor geometry.
- `CanonicalRoomProjectionService`: projects canonical room content into the
  runtime district representation.
- `ConnectorDefinitionService`: already recognizes `bridge`, `stairs`,
  `elevation_transition`, and `one_way_drop` connector kinds. Extend its
  contracts rather than adding another connector registry.
- `NativeH3ScopeService`: owns exact H3 layer scope, neighboring R10 loading,
  and district readiness.
- `DistrictCompileValidationService`: is the publication gate for surfaces,
  transitions, passability, elevation, and ownership.
- `DistrictElevationEdgeReconciler`: reconciles same-level R10 boundaries in
  whole-foot elevations.
- `DistrictTransitionRules`: owns shared-path elevation interpolation and
  transition path bounds.
- Existing schemas already contain `open_air`, `bridge`, `stairs`,
  `one_way_drop`, `ceiling_height_ft`, signed `level_id`, and room/dungeon
  placements.

### Extend existing components

- Add `ceiling_kind` to layer metadata and preserve `ceiling_height_ft`.
- Extend the canonical dungeon aggregate with support/dependency receipt
  concepts.
- Extend district compilation to merge supported sparse surfaces and
  structure-owned placements, with explicit open-air defaults outside
  supports.
- Extend connector validation with bridge endpoint support, width,
  elevation, grade, and load class.
- Extend scope resolution so positive levels are loaded only through an
  explicit support receipt.
- Extend the map layer projection with bridge/fall/support presentation
  without changing domain authority.

### Build new components

1. **Vertical support resolver**
   - Resolves the support at exact H14/level.
   - Answers whether a positive or negative layer may exist.
   - Owns tree, tower, building, cliff, and other support identities.
2. **Vertical stack index**
   - Indexes optional supported layer records by exact H14.
   - Reads canonical packages and connector receipts; it does not mutate
     geometry.
3. **Canopy district generator**
   - Derives sparse positive layers from canonical tree supports.
   - Publishes branches, trunks, climb points, open air, and canopy connectors.
4. **Tower floor overlay generator**
   - Generates/places bounded room floors and interior graphs through existing
     room/dungeon generation owners.
   - Emits supported tower-floor contributions to the district compiler.
5. **Bridge connector compiler**
   - Validates endpoints, centerline, width offsets, elevation, crossings,
     and R10 boundary agreement.
6. **Fall resolver**
   - Resolves the nearest supported landing in the exact H3 stack and returns
     deterministic drop height and obstruction/failure context.
7. **Support dependency receipt**
   - Pins each generated upper package to lower-layer, structure, and
     connector source versions.
   - Marks dependents stale when support changes.
8. **Positive-level generation policy**
   - Replaces generic nonzero-level assumptions with explicit profiles:
     `cave`, `canopy`, `tower_floor`, `roof`, and future enclosed floors.

## 20. Recommended build order

Use the [implementation plan](H3_VERTICAL_STACK_IMPLEMENTATION_PLAN.md#dependency-graph-and-rollout-order)
as the single delivery and rollout order.
