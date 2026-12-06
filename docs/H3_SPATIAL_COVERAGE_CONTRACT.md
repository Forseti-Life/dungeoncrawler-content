# H3 spatial extent and complete-candidate contract

Updated: 2026-12-03. P2.3 specification complete; not implemented.

Depends on P2.2 in the
[delivery plan](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md).
Uses the [coordinate contract](H3_SPATIAL_COORDINATE_CONTRACT.md) and
[identity/containment contract](H3_SPATIAL_IDENTITY_CONTRACT.md).
P3.1's [matrix contract](H3_PLACEMENT_MATRIX_CONTRACT.md) refines G04-G06
to certified all-geometry envelopes after isolated native qualification.
Mutation/publication atomicity and temporal validity are specified in
[the mutation contract](H3_SPATIAL_MUTATION_CONTRACT.md).

## G01 - Placement anchor is not occupied or affected extent

Each spatial owner exposes its authoritative geometry plus typed derived
roles. One logical instance can have several roles without duplicate object
identity or another geometry owner:

- `anchor`: the declared representative point, if precision permits one.
- `occupied`: physical cells/polygon/edge/path used by the object's rules.
- `influence`: light, aura or zone impact, derived from the existing effect/
  light rules and its host, not from display resolution.
- `attachment`: inherited extent/alignment for an asset, contained object
  or target reference; not another independent point placement.

Matrix membership identifies geometry role and matching geometry/frame/
placement revisions. An `anchor` row alone cannot qualify an occupied or
influence query. The server applies the appropriate policy after candidate
discovery and before serialization. An off-screen emitter can affect loaded
cells without exposing its hidden identity or forcing its token to render.

O01 cells use full cell polygons; O02 rooms/regions use actual member-cell
unions or their authoritative area, including holes/disconnected parts.
O03 actors and O04 placed objects use their validated occupied footprints.
O05 contained items inherit hosts, while room-scoped items retain room
extent; neither receives a fabricated exact point.
O06 connectors use endpoints, ports and any explicitly modeled path.
O07 interactables and O08 hazards use their actual precision/trigger extent.
O09 effects and O10 lights distinguish attached versus detached geometry.
O11 knowledge/markers reference the permitted live or remembered geometry;
O12 assets use their aligned room/region extents.

Rendering bounds, physics occupancy and gameplay target areas need not be
identical. Name the queried role rather than forcing one polygon onto all
three. P4.1 owns eligibility/visibility and gameplay semantics, not the
matrix's geometric truth.

## G02 - Derive geometry through existing owners

Reuse `PlacementRules::placementHexes` and fixed-obstacle occupancy,
`src/Geometry/PlacementRules.php:87` and `:121`, plus
`RoomPlacementTransformer`. Apply placement-local facing/footprint offsets,
then the owning room's transform exactly once. Union resulting cells; do
not reduce a rotated building to its anchor or bounding-box center.

Represent a port as its cell/edge support. An unmodeled connector is
topological endpoints only: do not invent a straight physical corridor
between rooms or levels. A modeled path includes all segments and declared
width. Rendered stroke width is not automatically gameplay width.

Attached light/auras derive their geometry from the host's current placement
and existing rules; detached zones retain their own placement/expiry.
Do not silently assign a radius to generic lighting/environment entries.
Unspecified geometry must first be classified by the owning schema in
P4.1/P8.1 as non-geometric, room-wide, or invalid for a requested exact query.

Gameplay cell sets come from the existing area/line/movement services.
Use their full cell polygons for conservative loading extent, followed by
the existing exact gameplay target predicate. Do not create a second effect
engine based on H3 or Euclidean circles.

## G03 - Ring scope is a geometric region with explicit context

The initial browser query uses one requested r11 chunk, and its desired
group is the actor's current chunk plus actual radius-one neighbors as
specified in P9.1/SC04. The general disk construction below describes the
geometry primitive; it does not authorize the superseded selected-resolution
disk policy or a larger browser scope.

For accepted resolution r and bounded radius k, compute the actor's
geometric `anchor(r)` from C06 and obtain the complete `gridDisk` cell set,
using `maxGridDiskSize` for checked allocation sizing.
Do not substitute `gridDistance<=k`: distance can be unsupported around
pentagons/distortion or distant cells. Disk enumeration must validate native
errors, remove zero slots, deduplicate and enforce the agreed allocation/
request budget before publishing a response.

Let S be the union of closed cell polygons described by those actual
boundaries, clipped to the permitted level/frame domain as appropriate.
Scope membership for a
geometry role means its support intersects S, not merely that the
object's anchor belongs to the disk. Boundary contact is included for
candidate/loading purposes; gameplay retains its own inclusion rule.

Apply context and vertical eligibility explicitly. H3 intersection is
two-dimensional and cannot authorize cross-floor interaction. A
cross-context connector does not load its far side recursively. Prefetch
and world/level traversal remain explicit P5/P7 policy.

## G04 - Selected conservative coverage primitive

Use the existing shared `H3SpatialHelper` boundary for all native additions.
The selected candidate primitive is now the four inclusive comparisons
between a certified geometry envelope and the complete requested disk's
envelope. **Every geometry participates**, not just large extents.
MX03 proves outward enclosure; MX05 specifies the mandatory single query.
Exact/interval-conservative post-filtering is mandatory.

P3.1 explicitly reopened the earlier experimental overlap selection.
The [pinned native qualification](H3_SPATIAL_NATIVE_QUALIFICATION.md)
passed original bounded fixtures but found empirical native bounding factors,
not the requested analytic enclosure proof. Experimental overlap-bbox is
therefore not a runtime correctness dependency or automatic alternate path.

Do NOT use ordinary `polygonToCells`: its center-containment rule can miss
a thin corridor, boundary-straddling object or small polygon whose area
contains no H3 center. Hierarchical parents of covered fine cells are also
not guaranteed geographic coverage at a coarser resolution.

Official API semantics:
[H3 4.x region functions](https://h3geo.org/docs/api/regions/).
The page documents center-based ordinary filling, experimental overlap
modes, flags, radians and required allocation sizing. It is an API contract,
not evidence that the installed library implements every edge case.

Read-only inspection of the current installed `libh3.so.1` found
`cellToBoundary`, `cellToParent`, `gridDisk`, `isValidCell` and
`getResolution`, but neither experimental polygon symbol. The current PHP
FFI declaration exposes only point indexing and distance.
The original overlap capability gap remains an observation, but those
experimental APIs are no longer required runtime additions. P3.1 pins
native/ABI provenance; P8.1 owns controlled native/GMP rollout and actual
deployment verification. No library was installed/replaced.

Required shared operations: semantic cell validation, resolution,
point-to-cell, parent lineage, boundary and disk size/bounded disk.
Return native failures with producer/object/context/revision details.
Only add other native operations when a specified caller requires them.

## G05 - Completeness argument and geometric post-filtering

Coverage is the predicate that actual support g intersects the closed
requested disk S at resolution r. It need not be materialized as every
covered H3 cell. G04 queries certified envelopes for all g before filtering.
The enclosure contains complete support under MX03's numeric contract.

For point-only roles, `latLngToCell` provides the owning cell, but closed
boundary contact may also concern neighbors. Candidate discovery therefore
uses a conservative positive-area enclosure for point/edge/path roles,
including degenerate segments. MX03 specifies exact dyadic metric
representation, rational pi intervals,
directed strict-outward binary64 rounding and exact/interval-conservative
predicates; a guessed epsilon or fixed H3 ring count is not that proof.

Do the same for curved/continuous extents: use an analytically conservative
enclosure, not an inscribed circle approximation that drops the perimeter.
Union-of-tactical-cells supports use full cell geometry. Holes, multipart
areas, face-crossing boundaries and variable H3 boundary vertex counts must
survive normalization. Never assume a six-vertex boundary near pentagons or
icosahedral faces. Geographic frames additionally require certified
antimeridian/polar handling; the initial local affine frame does not cross
these seams. Unsupported frames cannot be advertised as supported.

Completeness proof under the selected enclosure/numeric preconditions:

1. If g intersects S, choose an intersection point p.
2. The certified envelope of g contains p.
3. The envelope of the complete disk boundary union S also contains p.
4. The four inclusive envelope comparisons therefore retrieve g.
5. Exact geometry-role/context/vertical predicates remove false positives;
   deduplication returns its logical identity once.

This argument is independent of object anchor location, H3 cell size,
pentagons, room count and disconnected components. It does not prove a
native implementation or the future PHP predicate correct. P3.1 supplies
the proof design and bounded independent evidence; PHP/GMP parity,
database round trips and runtime functional tests remain P3.2/V05 gates.

Use the same canonical geometry and boundary interpretation in coverage
and exact filtering. In the local affine frame, do not treat a transformed
straight line as a great-circle arc without a conservative enclosure/error
bound. For shared boundaries include contact consistently; any numerical
uncertainty must conservatively retain a candidate, not silently exclude it.
That is deliberate candidate overinclusion, not a gameplay success fallback.

## G06 - All extents avoid unbounded descendants

MX01/MX02 select one extent-backed representation for every geometry role:
store the geometry reference, role, revision, context and certified envelope
once, with direct resolution conversions, not all H3 descendants.
This is a derived index, not another placement authority.

Every query, count and aggregate uses MX05's mandatory all-geometry
envelope candidates. There is no initial cell-coverage table or optional
envelope arm that a caller can accidentally omit. MX06 budgets matching
geometries, bindings, predicate work and publication costs explicitly.
Owner-authored extent polygons stay polygons; changing display resolution
never enumerates all descendants as new placements. Other H3 resolutions
are derived logical groupings, not placement authorities.
Authorization/remembered-state projections still apply
before any public count, extent or serialized object is returned.

If either publication or a query cannot fit agreed budgets,
return an explicit budget/unsupported-scope result. P5.1 defines accepted
versus requested scope negotiation; never truncate, silently omit a role,
or claim an incomplete set is a complete snapshot.

## Terminal edit requirements

- **CV-E01:** Define role/precision/geometry contracts at the existing
  O01-O12 owners, including ports/paths, light/environment entries and asset
  attachments. Preserve host inheritance; no extra per-view placed copies.
- **CV-E02:** Extend the shared helper with MX-E02's validated bounded native
  operations/ABI. Implement MX03 geometry normalization/enclosures and GMP
  checks; experimental overlap filling is not a required runtime operation.
- **CV-E03:** Implement resolution-specific disk scope and complete envelope
  discovery through the matrix core, with roles, matching revisions and
  identity deduplication. Never use anchor-only/parent-only coverage.
- **CV-E04:** Implement all-geometry extent-backed representation and its
  mandatory candidate query; enforce MX06 budgets and transactional
  publication. Reuse existing readiness/publication infrastructure.
- **CV-E05:** Route occupied versus influence queries through existing
  gameplay/visibility owners. Include off-scope influence without exposing
  its hidden source. Invalidate host-dependent extents atomically (P2.4).
- **CV-E06:** Extend existing focused geometry/projection/effect suites with
  original fixtures and an independent bounded intersection oracle. Record
  candidate supersets and exact results separately; tests that merely call
  the same fill function twice are not completeness evidence.

## V05 acceptance cases and qualification boundary

These are required cases, not tests of implemented new behavior.

1. A rotated multi-cell building intersects the scope only at its furthest
   cell; it is retrieved once even while its anchor is outside.
2. Thin paths, zero-length segments, port edges and point roles lying on
   H3 edges/vertices remain candidates; exact inclusion follows G03/G05.
3. Terrain, room/region polygons, holes and disconnected components match
   an independent bounded oracle. A geometry wholly inside one H3 cell but
   containing no cell center is not lost.
4. An aura/light outside the display scope affects cells inside it; display
   resolution changes neither affected targets nor hidden-source disclosure.
5. Moving/rotating a host moves attached extents and contained descendants
   at one revision; detached zones remain fixed and expiry removes influence.
6. The C06 direct-cell/parent counterexample does not drop a coarse query
   candidate. An owner-authored extent remains its actual geometry.
7. Pentagon neighborhoods and face-crossing boundaries pass bounded oracle
   checks without fixed neighbor counts, distance assumptions or padding.
8. Supported geographic frames additionally pass antimeridian/polar cases;
   unqualified geographic frames are explicitly unavailable, not flattened.
9. Stacked levels never leak through equal H3 addresses; a cross-context
   connector does not recursively pull its far level into the scope.
10. Every extent, including large coarse areas, uses the mandatory envelope
    query and never expands into unbounded children.
11. Publication/query limits, required native failure/capability gaps, invalid
    polygons and unsupported precision/frame fail explicitly without
    publishing partial complete results.
12. Compare indexed discovery to a small independent exhaustive geometry
    oracle over original bounded fixtures at supported resolutions.
    Assert oracle hits are a subset of candidates, then exact hits match.
    Exercise envelope uncertainty and budget boundaries without native fill.

P2.3 closes the geometry contract and its conditional completeness argument.
P3.1 respecified G04-G06 with MX03's enclosure proof, selected budgets and
bounded isolated qualification. Neither specification claims PHP/runtime,
database isolation, workload or cutover acceptance has passed.
