# H3 spatial coordinate and projection contract

**Superseded in part:** Native H3 indexes identify map hexes. The legacy
axial grid can map multiple centers to one H3 cell and cannot be silently
relabelled as a native grid. References below to source-cell UUIDs and the
five-foot axial grid as the permanent map are historical proposals. See the
[revised direction](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md).

Updated: 2026-12-04. P2.2 specification complete; runtime cutover is not
implemented. The shared H3 helper now provides the five-foot frame's
level-center projection with domain checking, but no runtime owner uses it.
It validates centers only, not full geometry or cross-context authorization.

Depends on P1.2 and P2.1 in the
[delivery plan](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md).
Uses [the identity contract](H3_SPATIAL_IDENTITY_CONTRACT.md);
extent/query semantics are in [the coverage contract](H3_SPATIAL_COVERAGE_CONTRACT.md).
Owner transactions, publication and dependent invalidation are specified in
[the mutation contract](H3_SPATIAL_MUTATION_CONTRACT.md).

## Evidence and authority decision

The three observed producers do not currently use one spatial frame:

- `DungeonEditorService::rebuildSparseH3Mappings`,
  `src/Service/DungeonEditorService.php:1949`, transforms room cells and
  recomputes dungeon-seeded H3.
- `CanonicalRoomProjectionService::buildPublishedCampaignSparseH3Room`,
  `src/Service/Generation/CanonicalRoomProjectionService.php:430`, transforms
  coordinates but retains source H3/latitude/longitude. Its
  `withAuthoritativeH3RoomHexes` lookup at line 371 is room-scoped, not
  fully dungeon/placement/frame-scoped.
- `ModuleConversionReleaseService::applyAuthoritativeRoomHexIndexes`,
  `src/Service/ModuleConversion/ModuleConversionReleaseService.php:2624`,
  uses the source room ID as projection seed.

`H3SpatialHelper::projectAxialHexToLatLng`,
`src/Support/H3SpatialHelper.php:127`, uses flat-top circumradius 2.2 meters,
giving adjacent centers approximately 3.810512 meters apart. Actual gameplay
uses five-foot steps: `MovementResolverService::calculateMovementCost`,
`src/Service/MovementResolverService.php:220`, and
`EffectAreaTargetResolverService::resolve`,
`src/Service/EffectAreaTargetResolverService.php:53` (feet divided by five).
The dungeon schema specifies flat-top orientation and `hex_size_ft=5` at
`config/schemas/canonical_dungeon_aggregate.schema.json:23`.

The original probe below gives two decisive counterexamples:

1. At five-foot center spacing, 441 tactical centers map to 198 res14 cells.
   One H3 address therefore cannot uniquely identify a tactical cell.
2. For 29 of those centers, the geometric res13 cell differs from the
   hierarchical parent of its res14 cell. Parent conversion is not a
   guaranteed geometric containment query.

These are finite counterexamples, not universal occupancy/distance bounds.
They are sufficient to reject H3-only tactical identity and parent-only
geographic scope membership.

### C01 - One placement authority; H3 is its derived spatial index

The owning room geometry defines each stable source `cell_id` and its local
axial position/terrain/elevation. The room instance binds that geometry to
one level placement transform. A tactical object's authoritative exact
placement is a reference to a runtime room-owned cell, using I03's immutable
room-birth/source-cell binding. Object identity is independent of this
mutable placement.

Resolve local q/r from the referenced cell and level q/r from the room
transform. Derive H3 from that geometry and the selected frame/version.
Object q/r, source H3, runtime H3 and latitude/longitude must not be separate
editable placement truths. Geometry owners still author coordinates; this
does not make every actor a coordinate owner.

Support many tactical cells and objects per H3 cell. Do not select the
first matching cell, assume H3 uniqueness, or reject legitimate collocated
objects merely because their H3 indexes match. Physical occupancy rules
remain the existing tactical rules, not H3 uniqueness constraints.

This explicitly supersedes the older placement proposal's H3-only room-cell
identity, actor/connector H3 references as sole authority, and res14-as-
gameplay-precision statements. Preserve its objective of one room-owned
placement path; replace its lossy key. P2.1's stable cell IDs and the
five-foot counterexample supply the reconciliation rationale.

Existing actor placement remains owned by the campaign actor row and its
typed command facade under `ACTOR_AUTHORITY.md`, including D22. Migrate its
placement reference through that authority. Do not add a competing spatial
actor writer or preserve the duplicate runtime-state placement overlay.

### C02 - Spatial context is mandatory and distinct from H3

Runtime level context is the structured tuple:

```text
(campaign_id, runtime_dungeon_instance_id, runtime_level_instance_id)
```

Bind these immutable instance IDs at the existing owning aggregate's
creation/materialization receipt, using I02. They are placement context,
not part of a movable object's identity. A level key must be unique within
its dungeon instance and stable across renaming/reordering. A published
one-level dungeon still needs an explicit runtime level binding.

Source previews use an explicitly different library context with the
source owner and pinned version; source preview H3 never becomes runtime
placement by copying it. Do not manufacture runtime level identity from
`depth`, a request's display label, or a potentially colliding generated
string. Existing `RuntimeCanonicalDungeonService::generateLevel`,
`src/Service/Generation/RuntimeCanonicalDungeonService.php:92`, generates
`level_<campaign>_<depth>`; bind/reconcile this value instead of assuming
it is globally instance-unique.

Every sparse lookup, matrix key, scope request/result and cache identity
includes the relevant context and projection revision. Same H3 text in
different contexts is not adjacency or shared ownership. Queries without
complete context fail with producer/consumer information.

Separate district dungeons may be explicitly bound to a shared geographic
frame and city, without merging their runtime identities. Such bindings
alone do not establish authorization, traversal, or a cross-context query.
The user requires neighboring district dungeons; the existing same-context
scope contract does not yet support their combined r11 neighborhood.
Implement authorized cross-context discovery and snapshots, plus an atomic
actor context handoff on ordinary legal movement, before claiming seamless
walking or prefetch across district boundaries. Waypoints and the existing
navigation methodology serve quick travel, not ordinary border crossing.

### C03 - Transform once, then project

The only integer room-to-level transform is
`RoomPlacementTransformer::toLevel`, with inverse `toRoomLocal` and
`toLevelPort`/`rotateEdge` for ports and edges:
`src/Geometry/RoomPlacementTransformer.php:85`, `:105`, `:161`.
Retain the JS mirror and shared fixture agreement; do not introduce another
rotation formula in H3 or matrix code.

Order:

```text
source cell geometry
  -> room placement rotation (0..5), then level translation
  -> level axial center/footprint
  -> frame's metric coordinates
  -> frame's H3-address projection
  -> per-resolution anchor/coverage memberships
```

Coordinates must declare local versus level frame. Migrate misleading
`source_q/source_r` uses rather than applying a transform twice or guessing
from field names. Moving/rotating an instance changes derived H3 and extent,
not its source cell IDs. Reflow invalidates all affected descendants under
one revision boundary (P2.4). Deleting a referenced cell requires an explicit
owner-command relocation/deletion decision; never choose a nearby cell.

### C04 - Five-foot tactical metric; versioned synthetic address projection

For the current flat-top tactical grid, define adjacent-center distance
`d=5 ft=1.524 m` and circumradius `a=d/sqrt(3)`, approximately
0.879881810245 meters. For transformed axial q/r:

```text
x_m = (sqrt(3) / 2) * d * q
y_m = d * (r + q / 2)
```

Physical footprint vertices use the same flat-top geometry and units.
Rendering pixel size is a view transform, not another physical metric.
Preserve tactical graph distances, movement costs, effect rounding and
line/area rules; neither Euclidean distance nor H3 distance replaces them.

Synthetic local frame algorithm `local-flat-top-5ft-v1` uses a fixed
address origin `(latitude=0, longitude=0)` within each isolated context:

```text
latitude_degrees  = y_m / 111320
longitude_degrees = x_m / 111320
```

This is an affine address mapping, NOT a claim of true WGS84 geography or
exact Earth-surface metric distances. Tactical distances are exact in the
local metric/graph, not in this spherical approximation. Initial supported
domain is `abs(x_m)<=10000` and `abs(y_m)<=10000`, including full extents,
not just anchors. This explicit local bound is not an implicit world map.
Out-of-domain geometry is rejected at authoring/materialization preflight;
it requires an explicitly supported frame/domain decision, not clamping,
hash reseeding or a runtime projection fallback.

Do not round projected points to eight decimal places before indexing.
[MX03](H3_PLACEMENT_MATRIX_CONTRACT.md) specifies canonical binary64 bits,
exact dyadic metric interpretation, certified rational pi intervals and
directed outward bounds for predicates. Persist algorithm/revision so a
later change cannot silently reuse old memberships. PHP/GMP parity and
stored-double round trips remain implementation/deployment gates.
Repeated computation in the pinned implementation must be deterministic.

Unrelated level contexts may intentionally share address coordinates.
Context isolation, not a hash's accidental geographic separation, makes
them distinct. Within one level, all rooms share the same frame and their
actual placement transforms. Retire current source-room/dungeon CRC seeds
from active derived placement after migration.

### C05 - Floors and strategic/world linkage are explicit

H3 is two-dimensional. A level's `depth` is ordering/metadata, not a metric
z coordinate. Cell `elevation_ft` is local to that level's vertical datum;
actor/attachment height is an explicit offset when its owner supports it.
Do not infer vertical separation from depth or flatten stacked levels into
one H3 scope.

Generated campaign district surfaces make H14 `elevation_ft` canonical once
materialized. A later district conforms only its own candidate passable
frontier to adjacent committed canon on the same world and `level_id`;
existing canon is never rewritten by neighbor generation. Elevation
differences are not inherently discontinuities: a passable-to-passable
ground edge must be traversable under the movement contract, while an
impassable cliff, wall, or chasm may retain any valid local elevation
difference. Legal stairs/connectors are authored locked transitions.

Unbound or vertically distinct levels stay isolated. Explicitly bound,
coplanar district contexts in one authorized city are an exception: their
current-plus-neighbor r11 scope is shared, without merging owner identities.
A connector may reference endpoints in two distinct contexts without asserting geometric adjacency.
Cross-level range, light or effects require an explicit vertical/portal
policy in P4.1 and actual datum relationships where metric comparison is
required. Without them, the operation is unsupported, not zero-height.

A strategic/world map is an explicitly bound world context with its own
geometry and declared geographic or synthetic frame. Its link to a dungeon
or region records the target instance, entry/extent reference and supported
transform/datum relationship. Do not derive a world location from current
near-equatorial hashes. Display-resolution switching within a context is
not permission to enter another level/world context. P7.1 must expose those
as distinct navigation choices and P8.1 must classify legacy unlinked data.

The same shared projection/indexing core handles supported frame kinds;
world linkage does not authorize a second projection pipeline or an
automatic runtime fallback. Unsupported frame kinds fail explicitly.

### C06 - Anchor precision, geometric membership and lineage differ

For an exact tactical placement, the cell center is its declared
representative point; the object's occupied extent remains independently
defined. Compute the geometric anchor at requested resolution r directly:

```text
anchor(r) = latLngToCell(project(representative_point), r)
```

This works at native resolutions 0..15, subject to the supported set/budgets
chosen by P3.1. Computing res15 from that known representative point is not
claiming sub-tactical placement precision. Preserve the location's precision
metadata and exact occupied extent.

`cellToParent(anchor(14), r)` is hierarchical lineage, useful for reference
tables/grouping, but is not necessarily `anchor(r)`. Keep lineage separate
from geographic membership. No arbitrary res15 child can be inferred when
only an opaque res14 cell is known.

For an area-authored object, the source geometry may be one or more H3 cell
polygons at its authored resolution, or another validated extent. Preserve
that extent at every display level. A label/summary point is not an exact
placement or gameplay target. A finer view queries the actual area; it does
not choose a child as the object's location or expand all descendants.

Room-scoped, contained and unplaced records retain I04-I06 precision.
Resolve inherited host placement without adding independent coordinates;
room-only data uses a room extent, never an invented cell. Asset alignment
and markers retain their actual attachment/extent semantics.

### C07 - Migration is explicit and validates collisions without guessing

Preflight must classify every legacy placement as uniquely bound to known
geometry, explicitly area/room/host-scoped, unplaced, or invalid/ambiguous.
H3-only tactical records with several matching cells are ambiguous unless
independent owner provenance resolves exactly one. A stale/conflicting q/r
and H3 pair is not repaired by silently preferring either value.

Known geometry may be assigned persistent cell IDs; this allocates identity,
not position. Preserve source pins and old/new binding evidence in the
existing migration/receipt mechanism. Recompute new projection/membership
revisions from the validated authority. Do not mix old and new frames in
one successful scope response.

Res13 storage defaults versus active res14 are migrated explicitly.
Res14 may remain the default reference/index level, but no uniqueness or
gameplay semantics depend on it. Replace unconditional res15 rejection where
it conflicts with the supported new contract, rather than weakening
validation globally. Room separation is validated in actual geometry, not
by an arbitrary minimum number of res14 steps.

## Terminal edit requirements

These are implementation leaves for P3/P8, not changes made by this document.

- **CO-E01:** Extend existing geometry owners/schemas and runtime materializer
  bindings with stable cell references, explicit local/level coordinate
  semantics, level context, frame algorithm/version/domain and precision.
  Bind source/runtime cells under ID-E01, without another identity registry.
- **CO-E02:** Reconcile `H3SpatialHelper`, dungeon editor rebuild, canonical
  room projection and module conversion onto one geometry-to-frame core.
  Remove source-H3 copying, room-only sparse lookups, CRC origins and the
  2.2-meter placement sizing from the migrated path. Reuse integer transforms.
- **CO-E03:** Migrate actor placement through its existing command/validation
  authority; update `CharacterStateService`, campaign runtime sync, and
  participant/effect movement consumers. Remove H3-to-first-cell selection
  and capped sparse enumeration as placement resolution. In particular,
  `CampaignCharacterRuntimeSyncService::resolveRoomHexPlacementFromSparseStorage`,
  `src/Service/CampaignCharacterRuntimeSyncService.php:2483`, currently
  limits rows to 256 and can select a first available/first row.
- **CO-E04:** Migrate `ConnectorDefinitionService` endpoints/ports to
  context-bound cell references, keeping stable connector IDs. Its
  `lookupRoomHexH3IndexRes14`,
  `src/Service/ConnectorDefinitionService.php:1250`, currently picks one
  room/q/r row without complete dungeon/placement/frame scope. Keep
  cross-context topology explicit; derive endpoint H3 for display/index use.
- **CO-E05:** Reconcile sparse schema defaults/constraints, generation and
  `StateValidationService` checks, projector payloads and v2 consumers.
  `src/Service/StateValidationService.php:3173` rejects res15;
  line 3210 applies H3 room-anchor spacing. Replace these assumptions with
  explicit default/supported resolutions and geometry validation. Add
  context/revision to existing readiness ledger/synchronous provision keys;
  async enqueue is currently disabled (M01), not an available repair path.
- **CO-E06:** P8.1 specifies non-mutating classification, old/new binding
  manifests, isolated migration order, caller retirement and cutover checks.
  P2.4 specifies revision/invalidation transactions, including room reflow
  and contained descendants. No automatic normal-read repair is permitted.

## V04 acceptance cases

The probe below runs only existing transform/native operations; the new
contract's behavior still requires focused implementation tests.

1. All shared transform vectors round-trip and rotate port edges correctly;
   the PHP/JS mirrors agree. Negative coordinates and all six rotations work.
2. Repeated rooms at distinct level origins have transformed geometry/H3;
   they do not retain copied source H3. Transform changes preserve cell IDs.
3. Distinct dungeon/level instances cannot cross-load, even with identical
   H3/axial addresses; incomplete context is rejected.
4. Every tactical neighbor has metric center separation 1.524 meters before
   address projection; gameplay still charges its existing five-foot cost.
5. Several tactical cells sharing one res14 cell retain distinct identities
   and placements. H3-only ambiguous legacy actor/port placement is reported.
6. Geometric anchor(r) is computed from the point, not blindly from parent
   lineage. The documented direct13/parent14 counterexample stays covered.
7. Known tactical representative points can index res15 without changing
   precision; an opaque res14-only record cannot invent a child.
8. Coarse areas, room-only objects and contained items preserve their extent
   or inherited precision instead of becoming fake point placements.
9. Depth/elevation do not implicitly merge floors. Cross-level topology
   works without a fabricated metric z; unsupported metric comparison fails.
10. Synthetic hashes are not world positions. World navigation requires the
    explicit binding and supported frame/datum policy.
11. Non-finite/out-of-domain geometry, invalid H3, unsupported resolution,
    stale frame and contradictory authority fail with owner/consumer context.
12. Actor/connector callers resolve stable cells without first-row, 256-row
    or duplicate-H3 ambiguity; old and new frame revisions never mix.

## Original reproducible coordinate probe

Run the following PHP from this module's root, e.g. pipe the code block to
`php`. It reads source/fixtures and calls the existing native H3 library;
there is no Drupal bootstrap, database, network or persistent write.
The tiny extra FFI declaration is probe-only introspection of parent
conversion, not an additional runtime H3 bridge.

```php
<?php
declare(strict_types=1);

$root = getcwd();
require $root . '/src/Support/H3SpatialHelper.php';
require $root . '/src/Geometry/RoomPlacementTransformer.php';

use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;

$native = FFI::cdef(
  'typedef unsigned long long H3Index;
   int cellToParent(H3Index cell, int res, H3Index *out);',
  'libh3.so.1'
);
$origin = ['latitude' => 0.000421, 'longitude' => 0.000870];
$groups = [];
$lineageDifferences = [];
for ($q = -10; $q <= 10; $q++) {
  for ($r = -10; $r <= 10; $r++) {
    $x = sqrt(3) / 2 * 1.524 * $q;
    $y = 1.524 * ($r + $q / 2);
    $lat = $origin['latitude'] + $y / 111320;
    $lng = $origin['longitude'] + $x / (111320 * cos(deg2rad($origin['latitude'])));
    $h14 = H3SpatialHelper::latLngToH3Index($lat, $lng, 14);
    $groups[$h14][] = [$q, $r];
    $parent = $native->new('H3Index[1]');
    $error = $native->cellToParent(intval($h14, 16), 13, $parent);
    if ($error !== 0) {
      throw new RuntimeException("cellToParent failed: $error");
    }
    $parent13 = dechex((int) $parent[0]);
    $direct13 = H3SpatialHelper::latLngToH3Index($lat, $lng, 13);
    if ($parent13 !== $direct13) {
      $lineageDifferences[] = compact('q', 'r', 'h14', 'parent13', 'direct13');
    }
  }
}
$collisions = array_filter($groups, static fn(array $cells): bool => count($cells) > 1);
if ($collisions === [] || $lineageDifferences === []) {
  throw new RuntimeException('Expected original collision and hierarchy counterexamples.');
}
$vectors = json_decode(
  file_get_contents($root . '/config/schemas/fixtures/placement_transform_vectors.json'),
  true, 512, JSON_THROW_ON_ERROR
);
foreach ($vectors['cases'] as $case) {
  $level = RoomPlacementTransformer::toLevel($case['hex'], $case['placement']);
  $local = RoomPlacementTransformer::toRoomLocal($level, $case['placement']);
  $port = RoomPlacementTransformer::toLevelPort($case['hex'], $case['edge'], $case['placement']);
  if ($level !== $case['expected_level'] || $local !== $case['hex']
    || ['q' => $port['q'], 'r' => $port['r']] !== $case['expected_level']
    || $port['edge'] !== $case['expected_edge']) {
    throw new RuntimeException('Shared transform fixture failed.');
  }
}
$collisionH3 = array_key_first($collisions);
echo json_encode([
  'sample_cells' => 441,
  'legacy_center_spacing_m' => sqrt(3) * H3SpatialHelper::H3_HEX_SIZE_METERS,
  'tactical_center_spacing_m' => 1.524,
  'tactical_circumradius_m' => 1.524 / sqrt(3),
  'res14_distinct_cells_at_tactical_scale' => count($groups),
  'res14_collision_groups' => count($collisions),
  'collision_example' => ['h3' => $collisionH3, 'axial' => $collisions[$collisionH3]],
  'direct13_differs_from_parent14_count' => count($lineageDifferences),
  'hierarchy_example' => $lineageDifferences[0],
  'transform_round_trips_and_ports' => count($vectors['cases']),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
```

Observed with PHP 8.3.36 and the current installed `libh3.so.1`:
441 centers, 198 distinct res14 cells, 148 collision groups, 29 hierarchy
differences and 240 passing transform round-trip/port vectors.
Res14 `8e754e64d2dc587` contains centers `(-10,-9)`, `(-9,-10)`,
`(-9,-9)`. At `(-10,-2)`, res14 `8e754e64d2d12af` has res13 parent
`8d754e64d2d12bf`, while direct point indexing gives `8d754e64d2d123f`.

The legacy seed is retained only to reproduce the counterexamples, not as
the new frame's origin. No new projection path was installed or exercised.
