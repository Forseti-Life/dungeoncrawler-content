# H3 placement matrix, resolution reference and bounded queries

This is a deferred geometry-matrix proposal, not the current map-loading
contract. The map MVP uses the simple whole-scope request described in
`H3_SPATIAL_SCOPE_PROTOCOL.md`.

**Superseded in part:** The per-axial-cell polygon/matrix proposal below is
not the selected native-H3 map design. H3 indexes identify map hexes; the
existing sparse table remains a legacy mapping until explicitly reconciled.
See the [revised direction](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md).

Updated: 2026-12-03

Status: P3.1 specification. No runtime/schema migration or native installation
is implemented by this document. Read with the [delivery tracker](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md),
[audience/policy contract](H3_SPATIAL_POLICY_CONTRACT.md),
[coordinate](H3_SPATIAL_COORDINATE_CONTRACT.md),
[coverage](H3_SPATIAL_COVERAGE_CONTRACT.md) and
[mutation](H3_SPATIAL_MUTATION_CONTRACT.md) contracts.

## MX01 - One derived index; certified envelopes, not experimental filling

Select normalized shared geometry, object bindings and per-resolution
conversions, replacing the existing room-only sparse representation through
the existing publication/ledger service. The matrix is derived, never a new
placement owner, object identity registry or effect engine.

Qualification changed the proposed coverage mechanism. Pinned H3 4.6.0 uses
empirical factors for cell/descendant bounding boxes. Its overlap-bbox mode
passed the original bounded probes, but those samples do not establish our
required enclosure proof. See [native evidence](H3_SPATIAL_NATIVE_QUALIFICATION.md).
**Initial coverage is extent-backed for every geometry role**, not just large
objects. There is one mandatory envelope candidate query and one shared
post-filter; no experimental-fill coverage table, second query engine or
runtime error-triggered alternative is introduced.

H3 still provides point anchors, parent lineage, neighborhood enumeration
and boundaries. A current scope query covers one requested r11 chunk's
closed polygon; the desired group is the current cell plus actual neighbors.
Candidate geometry is selected by certified envelope intersection,
then filtered by geometry, context, vertical, temporal and audience policy.
The experimental fill APIs are qualification evidence, not required runtime
FFI additions for this design. A future cell-coverage optimization requires
a new measured/proven design decision, not an automatic switch at runtime.

Comparison:

- Extending `dungeoncrawler_content_h3_room_anchors` and
  `dungeoncrawler_content_h3_room_cells` literally would retain room-centric
  keys, multiply identical actor/host conversions and confuse source axial
  coordinates with complete runtime context.
- The selected normalized replacement shares owner geometry and all its
  conversions across legitimate bindings. Every extent is stored once;
  no res15 descendant explosion. Existing sparse tables and graph-only
  readiness are retired at cutover, not left as another active placement path.

## MX02 - Physical representation and keys

These are selected target table names/constraints, not executed DDL.
P8.1 supplies exact Drupal field declarations/update hooks and converts every
caller before activation. IDs below are internal unsigned 64-bit surrogates,
not replacements for domain IDs. Revision/sequence/generation fields are
nonnegative 64-bit counters; overflow is a hard contract failure.

All domain keys are byte-preserving, case-sensitive `varbinary(255)`.
Kind/role/component keys are ASCII with documented maxima 32/32/128 bytes.
Preflight rejects overlong existing keys; never truncate, hash into identity,
case-fold, or silently rekey them. H3 cell storage is 8-byte big-endian;
validate the semantic cell/resolution, not just its format. External cell
text is canonical lowercase hexadecimal.

1. **`dc_h3_context`** reconciles `dc_campaign_h3_projection_status`.
   Primary `context_id`; unique
   `(namespace_kind, namespace_key, dungeon_instance_key, level_instance_key)`.
   Namespace is typed `campaign` or `source_preview`: campaign key is its
   canonical numeric ID, preview key belongs to the existing editor/draft
   owner. Preview pins are never copied into runtime context.
   Store lifecycle epoch/status, active generation, publication sequence,
   frame ID/revision, canonical manifest and its SHA-256 integrity digest.
   Manifest fields: coordinate/geometry/predicate/native build versions,
   scope/anchor/lineage resolutions, required roles, budgets version and
   owner-publication contract version. Digests do not replace the full data.
   Readiness is `pending`, `ready` or `failed`, with explicit diagnostic
   context. A ready manifest certifies the complete context, not a launch slice.
2. **`dc_h3_object`** certifies a domain object's current derived binding.
   Primary internal ID; unique
   `(context_id, generation, object_kind, instance_key)`.
   Store owner locator, current owner revision, last placement revision,
   dependency manifest revision and required-role mask. No independently
   editable q/r, host, inventory quantity or effect duration.
   Unplaced/retired objects have no active spatial binding; their identity
   and receipt remain at their domain owner. A contained object shares its
   resolved host context and inherits only roles allowed by that owner.
   The owning command enforces one current context for an ordinary placed
   instance; this per-context key does not authorize duplicate placements.
   Typed connector endpoint bindings are the explicit multi-context case.
3. **`dc_h3_geometry`** stores normalized derived support once.
   Primary `geometry_id`; unique
   `(context_id, generation, owner_kind, owner_instance_key,
   geometry_role, component_key)`.
   Store last geometry/placement revision, dependency manifest revision,
   canonical metric geometry, projected interval representation, certified
   outer envelope, representative point if applicable, source/frame/
   normalizer versions and integrity digest.
   Geometry roles distinguish occupied, influence, anchor-only and attachment.
   Multipart/hole topology is retained. A label anchor never replaces area.
4. **`dc_h3_conversion`** is the handy placement-resolution matrix.
   Unique/primary `(geometry_id, resolution)`; matching context/generation.
   Store direct geometric anchor (nullable only if no representative point),
   optional lineage parent and its base resolution, and
   `coverage_representation=extent` with a reference to the same geometry.
   Keep conversion/geometry revision stamps. There are exactly 16 conversion
   rows per geometry with a known point, for resolutions 0 through 15;
   coverage eligibility is separately limited by the context manifest.
   A point-free extent has the same 16 rows with no fabricated anchor.
5. **`dc_h3_object_geometry`** links object/role/component to shared geometry.
   Unique `(object_id, role, component_key)`; all foreign references remain
   in the same context/generation. Cross-context connectors publish local
   object/geometry bindings per endpoint context. The far endpoint remains
   a domain connector reference, never a cross-context geometry join or
   recursive far-side load.
   Host-location inheritance does not give a contained item its host's
   occupied footprint or permission to expose the item.
6. **`dc_h3_dependency`** records complete revision dependencies.
   Unique `(context_id, generation, dependent_kind, dependent_id,
   dependency_context_id, dependency_kind, dependency_owner_kind,
   dependency_owner_key, dependency_component_key,
   dependency_revision_kind)`.
   Dependent kind is object or geometry. Store dependency context and
   expected revision kind/value; retain full owner references.
   Index reverse dependencies for room transforms, host chains,
   light/effect dependencies and topology/LOS changes.
   Domain history and command receipts remain at existing owners.

Required indexes:

- Context complete structured key and active readiness/generation.
- Object identity lookup above; owner locator/revision reconciliation.
- Geometry `(context_id, generation, geometry_role, min_lat)` plus
  `(context_id, generation, geometry_role, max_lat)`. Latitude/longitude
  bounds are native binary64 doubles with persisted bit-exact encodings
  for verification, never rounded decimal strings. Remaining bounds are
  residual closed comparisons. No unqualified GIS/R-tree optimization.
- Conversion `(context_id, generation, resolution, anchor_cell, geometry_id)`
  for direct anchor lookups; lineage has a distinct lookup/index and API.
- Object-geometry reverse `(geometry_id, object_id)`.
- Dependency reverse owner/component/revision and dependent lookup.

All joins assert matching context, generation and geometry/dependency stamps.
Many room cells/actors may share an H3 anchor. Neither H3 nor q/r is unique
object identity. Source preview certification stays separate from runtime.
Audience visibility and remembered observations are not matrix rows: first
filter geometry through the audience/knowledge owner in PL01-PL02, then
aggregate only the authorized set. Never let a hidden matrix row affect an
aggregate or expose a global matrix counter as an audience freshness token.

## MX03 - Numeric representation and enclosure proof

The existing geometry owners/transform helpers produce support; the index
normalizer does not implement a second footprint, movement or effect engine.
Canonical derived metric vertices are finite IEEE-754 binary64 values,
serialized as 16 lowercase hex digits of big-endian bits. Reject NaN,
infinities and negative zero (normalize zero at the producer boundary).
Preserve ordered rings/components and explicit hole roles. Record the
normalizer version; no decimal rounding or cross-browser recomputation
can certify server membership.

For polygonal support, interpret those binary64 metric vertices as exact
dyadic rationals and edges as closed straight segments. A native H3 boundary
is its returned 5-10 binary64 vertices with closed straight segments in
the selected local address plane, not an invented six-vertex regular hex
or a geodesic game-distance metric.

Projection multiplies x/y by the positive constant
`pi / (180 * 111320)` to obtain longitude/latitude radians.
Use rational outward intervals:

1. Obtain certified pi bounds from Machin's identity
   `pi = 16*atan(1/5) - 4*atan(1/239)`. Alternating-series partial sums and
   their next terms bracket each arctangent. The original probe's 80/24
   terms give a rational pi interval narrower than `1e-110`.
2. Compute the metric support's outer bounds exactly. Polygonal min/max
   occurs at vertices. Segment/point bounds include degeneracies. For a
   disk, exact center +/- radius is an outer box, not an inscribed polygon.
   Other curved shapes require an owner-supplied proven enclosure or its
   existing complete affected-cell union; unknown curve types are rejected.
3. Multiply bounds by the positive pi interval using signed rational
   interval arithmetic. Convert each lower/upper endpoint to a directed
   outward binary64 value. Compare its exact dyadic value with the rational
   endpoint and step with `nextafter` if needed, then step once more
   strictly outward. This also supplies positive area for points/edges.
   The extra step is a representable-number operation with a proven
   direction, not a guessed epsilon or an H3 ring buffer.
4. Assert finite ordered bounds and preserve them bit-for-bit in storage.
   Full source support, not expanded floating bounds, must satisfy C04's
   +/-10,000 m local domain. Expansion is not permission for out-of-domain
   source geometry.

Proof: exact metric support is inside its metric box; positive affine
projection preserves interval containment; the pi interval contains pi;
directed conversion expands the result. Thus every projected support point
is in its stored box. A requested disk's closed boundary union is inside
the min/max box of all its actual boundary vertices. If support intersects
that union, their boxes necessarily intersect in both axes. The four
inclusive comparisons therefore cannot discard the support. No H3 fill,
cell dimensions, hierarchical descendant bound or padding heuristic appears
in this completeness argument.

Select exact-rational/interval operations using PHP GMP inside the existing
shared geometry/index normalization boundary. GMP is arbitrary-precision
arithmetic used by this selected proof, not an H3 resolution or placement
format. Verify the capability in focused development tests (P0.2/V19).
Do not silently substitute an unproven float-only predicate if it is missing.
The stdlib-only Python `Fraction` probe validates the design independently;
it is not a second PHP runtime implementation.

Post-filter orientations/contact use exact dyadic arithmetic when inputs
are canonical address-plane vertices. Where pi projection or continuous
curves require intervals, refine certified bounds to decide disjointness.
Symbolic zero/closed contact is retained. An unresolved interval within
the predicate-work budget is explicitly `uncertain` and retained as a
loading candidate, never treated as certainly disjoint or as an authorized
gameplay hit. G05 permits this conservative numerical overinclusion.
Current gameplay effect owners still resolve affected cells/rules.
Unsupported geometry fails explicitly; arbitrary polygons are not silently
substituted for unrecognized curves.

## MX04 - Resolution reference and initial support

2026-12-04: district sizing and browser load units are specified by
`H3_DISTRICT_CHUNK_PLAN.md`. r9 remains the map-design target; r11 is the
browser chunk, distinct from the r14 gameplay/display default. The former per-display-resolution
disk and ring presets are superseded by P9.1's district-neighbor design.

Official [H3 resolution statistics](https://h3geo.org/docs/core-library/restable/)
give these approximate average hexagon areas and edge lengths. They are
not tactical range conversions, minimum/maximum dimensions or enclosure
bounds. Fine edge lengths are extrapolated; pentagons and locations differ.
Cell count at resolution r is `2 + 120*7^r`, including twelve pentagons.

| r | Average area, m2 | Average edge, m |
|---|---:|---:|
| 0 | 4357449416078.392 | 1281256.011 |
| 1 | 609788441794.134 | 483056.8391 |
| 2 | 86801780398.997 | 182512.9565 |
| 3 | 12393434655.088 | 68979.22179 |
| 4 | 1770347654.491 | 26071.75968 |
| 5 | 252903858.182 | 9854.090990 |
| 6 | 36129062.164 | 3724.532667 |
| 7 | 5161293.360 | 1406.475763 |
| 8 | 737327.598 | 531.414010 |
| 9 | 105332.513 | 200.786148 |
| 10 | 15047.502 | 75.863783 |
| 11 | 2149.643 | 28.663897 |
| 12 | 307.092 | 10.830188 |
| 13 | 43.870 | 4.092010 |
| 14 | 6.267 | 1.546100 |
| 15 | 0.895 | 0.584169 |

`local-flat-top-5ft-v1`:

- Reference/known-point anchors: r0-r15. Direct indexing at each resolution.
- Lineage from default r14: parents r0-r14, NULL at r15. A known point can
  have a direct r15 anchor; an opaque r14-only value cannot invent a child.
- A player-selectable view must be a designated grouping, not merely a
  resolution that can be indexed. r14 tactical and r9 district are selected;
  the initial selector exposes only these two views. Other resolutions are
  logical groupings of existing placements, not independent placement layers.
  Geographic frames/seams/poles and actual world linkage are not
  qualified. These conversions do not themselves enable world views.
- Candidate radius bounds for planning: r9-r11 k0-k4, r12-r13 k0-k8,
  r14 k0-k16, r15 k0-k16. Only selected grouping views get UI controls
  and approved defaults; bounds do not make a resolution selectable.
- Initial map display is r14. The simple MVP loads the current r11 chunk and
  all neighbors in one whole-scope request. This does not redefine placement
  precision.
  An owner-authored polygon keeps its geometry at every view.
  P4.1 selects display/aggregate/action policy, not the conversion table.

These are geometry reference values, not map request parameters. The MVP uses
the server's existing whole-scope response and output budget; it does not add
resolution-specific load radii or request-version negotiation.

## MX05 - Query, consistency and completeness

P9.1/P5.1 must adapt this query from a display-resolution disk to the selected
r11 chunks. Its geometry-completeness and snapshot requirements are
retained; no claim is made that the current per-query caps fit a district.
The [district plan](H3_DISTRICT_CHUNK_PLAN.md) records district-scale
projector evidence and the conditional per-cell query/publication budget
conflict; these are unresolved, not authorization to raise caps.

In one read-only REPEATABLE READ database transaction on the same connection:

1. Establish one consistent snapshot before reading the active manifest.
   Read the context lifecycle/readiness, generation and publication sequence,
   policy/knowledge revisions and one authoritative evaluation time.
   Do not rely on autocommit or mix current locking reads into this snapshot.
2. Resolve the controlled actor through its owner in that snapshot.
   Validate context/frame and the requested r11 chunk against the actor's
   current cell and actual radius-one gridDisk neighbors. Ignore native zero
   slots only after success; enforce allocation limits before native
   allocation. Read the complete requested chunk boundary.
3. Form scope envelope S from that chunk's boundary vertices. Retrieve **every**
   matching role geometry in the context/generation with:

   ```text
   geometry.min_lat <= S.max_lat AND geometry.max_lat >= S.min_lat
   AND geometry.min_lng <= S.max_lng AND geometry.max_lng >= S.min_lng
   ```

   All geometries participate. An object's anchor being outside is irrelevant.
   No H3-parent/anchor join or experimental filling can omit the envelope arm.
4. Resolve bindings/dependencies and domain facts, requiring matching
   revisions. Apply complete support-versus-chunk geometry tests, vertical/
   temporal eligibility, authorization/knowledge and field policy before
   public counts, aggregates or serialization. Deduplicate logical identity.
5. Finish a complete budgeted result or return an explicit failure.
   Never return a successful partial set. P5.1 specifies snapshot/removal/
   audience-safe wire tokens, including race/revocation response rules.

Require transactional storage and a verified consistent-snapshot mechanism
on the deployed database engine. P8.1 must test Drupal's transaction API/
isolation before activation; no claim is made from API shape alone.
Domain/index writers use M05, deterministic locks, complete dependency
closure and one outer commit. Replace all old-generation rows under a
locked context manifest in the same bounded publication transaction.
A generation rebuild replaces the context's old-generation rows and active
manifest atomically. Ordinary mutations keep the generation and advance the
publication sequence. Rebuilds exceeding the transaction budget fail unchanged;
there is no live asynchronous staging/generation repair.

Old snapshots may finish coherently against their captured generation;
P5.1 must ensure newer revocation/generation supersedes them at delivery.
Readiness mismatch is an explicit contract error, never a skipped object.

## MX06 - Initial hard safety budgets

These are admission caps, not production throughput claims. The shared
`H3ScopeBudget` now accounts for the four query counts/byte limits and
provides a shared predicate-pair budget. `NativeH3ScopeService` now applies
limit-plus-one retrieval to indexed room-cell rows and reserves their row,
metadata-byte work before returning its scope. The controller applies the
encoded-output cap to the complete native response using the same request
budget. Polygon candidates and exact predicates are not yet integrated, and
the current database index bounds returned rows but not all scan work. Other
callers must enforce limit-plus-one retrieval and reserve their actual work
before returning a result. Publication, per-geometry and database-scan limits
are not implemented by that budget. The initial 4,096 geometry-row cap was a conservative
design choice, not an H3, database or measured hardware limit. The user
selected 8,192 geometry rows per query. P3.2/P5/P6/P8.2 must measure
functional/latency/memory costs before acceptance and record the selected
limits in the budget/manifest version.

- Scope radius <=16: `maxGridDiskSize` bound <=817, hard allocation cap
  1,024 uint64 slots = 8,192 bytes, plus boundary buffers.
- One geometry: <=4,096 vertices over <=64 rings/components.
  Canonical geometry/interval data <=256 KiB. No output-sized descendant
  allocation; each geometry has 16 small conversion rows, one envelope.
- One query: <=8,192 envelope-matching geometry rows, <=8,192 resolved
  bindings, <=262,144 geometry-edge/scope-edge predicate pairs,
  <=4 MiB canonical geometry input and <=2 MiB authorized encoded output.
  Predicate refinement: at most 160 arctangent terms per comparison;
  uncertainty is retained, subject to all overall budgets.
- One publication: <=256 affected objects and <=256 changed geometries,
  <=65,536 inserted/updated/deleted derived rows including dependency/
  conversion/binding removals, <=8 MiB prepared derived data.
  Count the complete host/room/environment closure, not just direct edits.
- Query bounds use server-internal limit-plus-one checks and bounded batches.
  A public error never reveals hidden object counts/expiry/work details.
  Database execution time and scanned-row behavior remain measured release
  gates; LIMIT is not proof of bounded underlying scan cost.
- Campaign deletion/reflow/materialization use the same preflight caps.
  Oversized atomic operations fail unchanged. Only explicit owner-approved
  partitioned commands with honest per-command results may split work.
  Client unload performs no domain/index deletion.

Selected scope maxima have a proved allocation bound. Other numeric caps
are operator safety choices pending workload measurement, not deductions
from E03's existing projector or the small native qualification sample.
The envelope-only representation trades candidate precision for provable
completeness. Dense/outsize contexts can be explicitly unavailable rather
than return incomplete maps; do not promise unconstrained city-scale loads.

## Terminal edit requirements and V06 acceptance

- **MX-E01:** Reconcile the six tables and old sparse/room ledger retirement
  in `dungeoncrawler_content.install` and existing ledger/provisioning owners.
  Preserve domain identity and perform non-mutating preflight first.
- **MX-E02:** Extend `H3SpatialHelper` with semantic cell/resolution,
  parent, boundary, bounded disk and pinned ABI capability validation.
  No new H3 bridge and no runtime experimental-fill requirement.
- **MX-E03:** Implement shared geometry normalization/enclosure/predicates,
  GMP capability validation and canonical serialization; reuse C03/G01
  producers, preserve holes/components and hard-fail unsupported shapes.
- **MX-E04:** Reconcile all owner mutations with M01-M10; publish geometry,
  conversions, dependencies and readiness atomically. Share legitimate
  host/cell conversions; do not persist contained fake positions.
- **MX-E05:** Implement MX05's mandatory all-geometry envelope query,
  consistent snapshot, exact/conservative post-filter, complete-role
  validation and bounded result; no anchor-only candidate path.
- **MX-E06:** Add focused isolated migration, database numeric/isolation,
  mutation, budget, geometric and runtime query cases at existing seams.

Required acceptance, with executed probes distinguished from future runtime:

1. One known default point maps directly to all 16 resolutions; lineage
   remains separate and cannot manufacture opaque finer placement.
2. Multiple tactical cells/actors sharing H3 remain distinct; legitimate
   shared geometry has one set of conversions.
3. Every O01-O12 spatial role binds to its owner/context/generation;
   inherited/nonspatial roles cannot fabricate geometry.
4. Tiny/edge/vertex/zero-length/rotated/hole/multipart supports match the
   bounded oracle; enclosure candidates remain complete with native fill
   entirely absent. Executed finite qualification is linked above.
5. Pi intervals, signed projection, zero/subnormal outward expansion and
   +/-10 km corners retain containment. PHP/GMP parity remains MX-E03 work.
6. Curved owner support uses a proven enclosure/complete affected-cell
   union; unresolved numeric contact retains a loading candidate, not a hit.
7. Unsupported resolution/frame/precision/shape and nonfinite/oversize
   input fail explicitly; no rounding, world inference or automatic shrink.
8. Size references remain approximate; ring counts use native bounds.
9. Missing role/revision/context/generation causes failure, not omission.
10. Concurrent move/reflow/transfer/read/rebuild sees one coherent
    publication; owner facts, readiness and index cannot mix generations.
11. Candidate/binding/predicate/payload/transaction caps fail without
    partial success or partial publication; counts remain audience-safe.
12. Cutover leaves one active core and no room-only reader/cron repair lane;
    native/GMP capability satisfies the focused runtime checks.
