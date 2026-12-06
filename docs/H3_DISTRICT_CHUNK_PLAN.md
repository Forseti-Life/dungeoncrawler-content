# H3 district sizing and browser chunk plan

**Current district standard:** New districts use an H3 resolution 10 parent
and its resolution 14 tactical children (2,401 for an ordinary cell; 2,001
for a pentagon). R11 remains the browser loading unit; the existing R9
overview is a separate display grouping. Older references below to R9 as
the district size are superseded by this decision.

**Superseded in part:** Use native H3 hexes and indexes, not source-cell
UUIDs or the former per-axial-cell polygon/matrix design. Measurements below
describe the legacy axial-grid proposal, not native-H3 runtime performance.
See the [revised direction](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md).

Updated: 2026-12-04. The r9 district view and r11 browser chunks are
distinct. Canonical publication writes native r14 room-cell mappings, and
runtime scope reads the actor-centered r11 neighborhood. The r14 tactical
and r9 overview views and whole-scope refresh are implemented; cross-district
movement and forward Absalom migration remain open.
For the MVP, load and replace the whole current-plus-neighbors scope in one
request. Per-chunk queues, prefetch, retention, and revision handling are not
required. Assume placements are valid; do not add runtime placement
validation or data versioning. Campaign authorization and visibility still
apply. Older proposals and measurements below are historical wherever they
conflict with this simplified MVP.

The existing sparse H3 publication path now writes at most 64 cells per
insert statement inside one retained transaction. Standalone rebuild failure
restores the previous complete rows; a rebuild inside dungeon publication
remains subject to the enclosing publication rollback. This changes neither
the geographic frame nor the atomic mutation scope and is not the proposed
six-table index cutover.
The r9 parent is a derived display grouping, not a district publication
restriction. District cells may span r9 parents; no separate district-cell
ID or persisted binding is added.

Focused SQLite tests cover rotated coordinates, replacement isolation,
failure after an earlier room or insert batch, and outer rollback. A MySQL
check against connection-local temporary copies of the installed sparse
tables also passed replacement and outer rollback. An original 140-by-140
fixture wrote all 19,600 cells in 307 insert batches in 863.65 ms, with a
91 MiB PHP process peak. This single shared-host observation includes the
Drupal process but excludes full dungeon validation, connector publication,
the planned conversion/dependency index, concurrent readers/writers and
browser delivery. No persistent content/campaign rows were changed. It is
not evidence that the larger publication-budget conflict below is resolved.
An installed-libH3 `cellToChildrenSize` check measured 16,807 r14 descendants
for an ordinary r9 cell and 14,006 for an r9 pentagon. Both fit below the
existing 50,000-cell room cap. This validates the count ceiling only, not a
fully authored ground layout, database resource budget or browser payload.

The existing movement resolver now also accepts a prepared, complete
single-level owner scope and resolves a level-space destination to its
innermost nested room, then applies that room's existing terrain and fixed
obstacle rules in room-local coordinates; ambiguous room overlap is
an error. This is a preparatory owner API, not an enabled movement path:
the caller must supply an authorized level
scope, and exploration/combat persistence, cross-dungeon handoff and H3
chunk readiness are not yet integrated. It does not authorize or commit a move.
Focused movement and placement tests pass (51 tests, 5,453 assertions).
A single in-process original 140-by-140 ground fixture took 45 ms to prepare
and 78 ms for 100 checks of its last cell, with 14 MiB process peak. This
excludes database reads, nested-room composition, actor persistence,
concurrency and browser delivery; it is not a runtime latency guarantee.

The earlier standalone district validator and editor/publication single-parent
gate were removed. The native r14 mapping remains the placement source, and
r9 grouping is derived when displaying the map.

## Objective

District views group ground cells at **H3 r9**. The browser
load/unload unit is one **H3 r11 cell**, by the user's
explicit decision; a load chunk is not an authored district. The player's
display grouping is a separate choice: changing it must not redefine chunk
boundaries or gameplay rules. Five-foot tactical placement and r14 default
detail remain the gameplay standard. Other H3 resolutions provide logical
groupings, not separate placement authorities.

The existing authored district is a dungeon aggregate whose `kind` is
`district`. It can contain a street room and other rooms. The street
builder currently sizes a tactical hex disc from building count and spacing
(`src/Service/EditorGm/Tool/Dungeon/BuildDistrictStreetTool.php`). It does
not currently create a standard H3 district. Map design and runtime chunking
must reconcile with that existing owner, not create a competing district
authoring system.

Districts can span r9 cells; r9 is a display grouping rather than a
publication boundary. Absalom's city
street room must be explicitly redesigned and its building rooms assigned
among neighboring r9 districts. The earlier option to leave that single
oversized district as-is is superseded. Do not silently clip, move or invent
content: use explicit owner-managed authoring and provenance, and do not
modify existing campaign instances as part of this planning.

## Size candidates

The following uses published *average* H3 cell areas from MX04 and a
five-foot adjacent-center tactical grid. An ideal flat-top five-foot
tactical hex is approximately 2.011 m². Area ratios are rough comparisons,
not actual cell counts, exact bounds, payload sizes, or a claim that H3 and
tactical boundaries align.

| Candidate | Average H3 area | Approximate tactical-area equivalent |
|---|---:|---:|
| r9 | 105,333 m² | 52,368 tactical hex areas |
| r10 | 15,048 m² | 7,481 tactical hex areas |
| r11 | 2,150 m² | 1,069 tactical hex areas |
| r12 | 307 m² | 153 tactical hex areas |

**Historical district-size proposal: r9.** The current city proxy has 29 pinned
placements: one street ground and 28 other rooms. The street occupies 19,455
unique tactical cells.
At five-foot center spacing the ground's measured bounding extent is about
208 m by 253 m. Its tactical cells cover roughly 39,000 m². An r10 cell
averages only 15,048 m² and cannot contain that area.

A read-only probe applied the existing room placement transform and the
planned `local-flat-top-5ft-v1` projection. After translating the measured
footprint centroid to the center of the H3 r9 cell containing the synthetic
origin, all 136,185 sampled cell centers and vertices indexed to that one r9
cell. That particular H3 cell's measured area was 78,386 m². The same
centering at r10 touched seven H3 cells. This is finite evidence for a
well-aligned r9 layout, not a proof of polygon containment or a guarantee
for every H3 cell. H3 cells vary; this is historical measurement, not a
runtime validation requirement.

At the proxy's current placement in the planned fixed-origin frame, its
sampled street centers and vertices touch **three r9 cells**. Selecting r9
as a district standard does not imply the existing map already occupies one
r9 cell. Redesign it in one shared geographic frame; the earlier centered probe
is not permission to keep it as one room or silently reseed each district.

The current street-room schema permits at most 50,000 hexes, with a 10,000
limit for non-street rooms. Those limits are not performance guarantees.
An average r9 area corresponds to roughly 52,368 ideal tactical-hex
areas, so a fully populated r9 ground can exceed the current 50,000-cell
schema limit. Actual H3 areas and whole-cell boundary assignments vary:
this comparison does not establish a precise cell count or require every
district to be fully filled. Before claiming full-r9 authoring is supported,
measure supported cells/alignments and resolve the schema, publication and
resource limits together; do not silently omit ground or assume that
raising one limit resolves the others.
The existing synthetic 48-by-48 district baseline had 2,304 cells; it is
not an H3-shaped district or a browser measurement. In particular, MX06's
former 4,096-geometry query cap and 2 MiB response cap had not been shown to
support a full r9 district. The query geometry cap is now planned at 8,192;
the other caps remain unchanged. Re-measure rather than
assuming average area, schema limits, or this baseline establish capacity.

### Historical smaller-chunk comparison

The user is open to splitting a city across smaller districts if it improves
chunking. A separate original synthetic 140-by-140 tactical grid was placed
in the planned local frame at axial `q,r = -70..69`; each of its 19,600
centers was indexed directly at r9 and r10. The probe also sampled 49 actor
cells at every pair from `-60,-40,-20,0,20,40,60` and counted neighboring
district borders within the planned 20-step tactical disk.

| Observation | r9 | r10 | r11 | r12 |
|---|---:|---:|---:|---:|
| District cells containing fixture centers | 3 | 9 | 37 | 203 |
| Largest number of fixture centers in one district | 8,421 | 5,584 | 803 | 118 |
| Sampled actor positions triggering any prefetch | 23 of 49 | 37 of 49 | 49 of 49 | 49 of 49 |
| Sum of qualifying neighbors over 49 samples | 27 | 62 | 207 | 294 |

The counts are for this finite rectangle and alignment, not an actual city
or a fully populated H3 district. In particular, the previous city proxy's
seven r10 cells came from a different centered footprint and must not be
presented as this probe's result. The largest r10 cell in this sample already
contained more than the then-proposed 4,096 geometry rows if each tactical cell is
represented by one matching geometry; boundary overlap and other objects
can add work. Smaller r10 chunks reduced the largest sample cell count, but
the fixed 20-hex threshold triggered more neighbors on these actor samples.
Neither observation establishes actual request throughput, encoded bytes,
memory, district population, or the best resolution for other alignments.

**Superseded recommendation: evaluate r11 as a smaller chunk.**
Its largest populated chunk in this sample was well below the then-proposed
4,096-center comparison, whereas r10's was not. R12 yielded still smaller individual chunks, but all
six neighbors qualified at every sampled position under the fixed 20-hex
trigger. At r11, three to six neighbors qualified per sample. Prefetching
is therefore still real work, and multiple individually small requests may
retain a large combined amount of data.

These are center counts, not measured envelope-candidate counts: full cell
footprints, overlapping buildings and effects, and other objects can add
work. The cap applies to each complete query; combined browser and server
resource limits also need measurement. Existing publication limits remain
separate and are not solved merely by selecting a smaller chunk. No
resolution should be described as guaranteed to fit until a complete query,
publication, and end-to-end browser run prove it.

The probe used the C04 five-foot axial projection, native point indexing,
radius-one neighbor enumeration and directed edge boundaries. It tested
closed tactical polygons in each radius-20 disk against directed boundary
segments using ordinary floating-point comparisons. The bounded result is
exploratory, not MX03-certified intersection or proof of exact edge/vertex
cases. Python 3.12.3 used the existing `libh3.so.1` with SHA-256
`8ec387882926914152862a4d264dd605be71d49d8694234de13ae638a119b6c7`.
No runtime code, campaign data, or fixture files were changed.

The user subsequently selected r11 for chunking and the current cell plus
all adjacent cells as the desired group. These 20-step trigger observations
remain historical comparisons, not the current loading rule.

### District-scale capacity evidence

The original offline baseline's dense fixture was rerun with its room
changed from 48 by 48 to **140 by 140 tactical cells**: 19,600 cells,
256 props and 96 actors. This is roughly the proxy's cell count, not the
proxy itself or an H3-shaped district. The current projector produced
4,499,395 bytes of uncompressed visual JSON, exceeding MX06's 2 MiB encoded
output cap. The prior 48-by-48 fixture produced 726,784 bytes. The larger
run measured projector-only p50 65.1099 ms and p95 100.7033 ms on the
shared host; it excluded Drupal, database, network, JSON encoding time,
browser rendering and assets. These are observations, not end-to-end
latency or future-protocol measurements.

The fixture's input SHA-256 was
`1916b595277c42ddf5df4fce362221e1a96b258b34f7ff25e3befd9970fe57a2`;
its visual output was
`989718ea57922c8239893091a5014fd6df9ecb2518b410559983f738ea62b210`.
It used PHP 8.3.36 and the same four source fingerprints and warm-up plus
20-sample method documented in [the offline baseline](H3_SCOPE_BASELINE.md).
The modified original fixture was generated in memory only:

```bash
awk '/^```php$/{emit=1;next} emit && /^```$/{emit=0;next} emit' \
  docs/H3_SCOPE_BASELINE.md |
  sed "s/'dense-district' => \[1, 48, 48,/'dense-district' => [1, 140, 140,/" |
  php
```

This demonstrates that sending the current projector's uncompressed visual
format as one district response would exceed the current output cap. It does
not prove that a new authorized, compact or paged representation has the
same size, that 19,600 generated cells fit an r9 boundary, or that browser
performance is acceptable.

The proposed per-cell geometry also creates a structural budget conflict:
if a district query must return 19,600 distinct tactical-cell geometries,
it exceeds MX06's newly selected 8,192 matching-geometry cap regardless of payload
compression. An initial publication changing one geometry per cell would
also exceed MX06's 256 changed-geometries cap, before considering dependent
rows. These are conditional consequences of the proposed representation,
not observed results from an unimplemented query or publication. Both the
query and owner publication design need measured revision before this scale
can be accepted; changing only the 2 MiB output cap cannot resolve them.

P9.1/P3/P5/P8 must choose and validate one coherent solution using original
district-shaped fixtures. Evaluate complete bounded work, including database
scans, revision consistency and browser memory. A compact encoding or
snapshot-bound transfer pages may reduce individual payloads, but neither
permits silently truncating a district, exposing hidden facts, publishing
partial domain mutations, or calling a partially received view complete.
Do not silently raise safety caps or introduce a competing query/placement
path. Record any new budgets and any necessary changes to the existing
owner/publication contract with evidence.

#### Breaking point: creating and rebuilding a district-sized room

The current MX02/MG03 design proposes one geometry per tactical cell and
sixteen conversion rows per geometry. MX06 limits one atomic publication to
256 changed geometries and 65,536 derived rows, while M05/MG01 require the
whole logical owner change and its index to commit atomically. MG03 M9 also
requires a complete context to be ready only after its full index is built.
With that per-cell representation, the observed 19,455-cell city proxy
would require at least 19,455 geometries and 311,280 conversion rows, before
bindings or other roles. Both publication limits are exceeded. This is
arithmetic from the proposed representation and measured proxy size, not
an observation of an implemented index or a conclusion about its actual
query cost. A smaller r11 read chunk does not solve creation, reflow, or
whole-context rebuilding.

This is a conditional conflict in the proposed generalized geometry matrix,
not a blocker for the native-H3 map MVP and not permission to change the
user's 8,192 query cap or silently split a room creation. The MVP retains the
existing sparse room-cell mapping described above; it does not create one
geometry plus sixteen conversion rows per tactical cell. Do not implement
these alternatives for map loading, r11 chunks, r9 grouping, or point-object
visibility. If a separately scoped future requirement reintroduces the
generalized matrix, P8.1 must revisit this conflict before that work starts.
For that future design only, compare these candidates using one owner and one
derived-index path:

1. **Bounded shared geometry blocks.** Investigate indexing batches of
   owner cells as bounded geometry while retaining every cell's stable
   identity, independent terrain/knowledge and full polygon. Prove complete
   candidate and per-cell filtering across boundaries and holes, exact
   mutation invalidation, and no hidden-cell disclosure. Measure large room
   reflow, geometry size, binding count, predicate work and worst-case scan
   costs. A block cannot become a new placement authority.
2. **Private staged generation and atomic activation.** Investigate
   preparing an immutable owner/index generation through bounded
   transactions, then activating its complete verified manifest in one
   short owner-controlled commit. Prove captured source/version consistency,
   write fencing or conflict detection, crash/retry receipts, cancellation,
   cleanup, authorization, and prevention of partial reads or simulation.
   This would change the current no-staging M05/MX05/MG01 contract and is
   **not selected** by this document. It cannot be added as an asynchronous
   repair lane or a second live writer.
3. **Measured larger atomic budget.** Measure a complete district creation,
   reflow and rebuild on isolated original fixtures, including locks,
   transaction time, memory, log/rollback pressure and concurrency. A budget
   change requires recorded evidence and explicit acceptance; raising just the
   geometry count leaves the derived-row and byte caps in force.
4. **Explicit independent owner operations.** Use only if the existing
   authoring owner can define separate, genuinely valid atomic creations
   with honest per-operation results. This does not authorize splitting one
   indivisible room mutation, marking an incomplete context ready, or
   silently changing existing district placement.

Compare correctness, peak resource cost, normal small edits, failure/retry,
concurrent mutation and retirement of the current path. Select one supported
design and update MX02/MX05/MX06, M05/M09 and MG01/MG03 together, or record
why the size cannot be supported. District-scale implementation cannot be
declared ready based on the r11 read probe alone.

#### Bounded publication model and tradeoffs

A 19,455-cell original-number toy model was run using an in-memory SQLite
database, one derived geometry per cell, and sixteen dummy conversion rows
per geometry. It prepared **76 batches**, each with at most 256 geometries
and 4,096 conversion rows, without changing the active generation. A
changed dependency revision rejected the prepared generation; rebuilding
against the new revision required another 76 batches. A checked activation
then exposed the rebuilt generation and recorded one replay receipt.

This establishes only that partitioning those modeled rows and switching a
pointer can be expressed in a small sequential model. It does **not** prove
the domain owner can be switched atomically, that real dependency closure
fits, that batches meet the 8 MiB data cap, or that MySQL/Drupal isolation,
concurrency, memory, latency, authorization or cleanup is correct. The model
does not include other objects, gameplay, network or browser data. Its row
counts are not performance measurements.

The options have different consequences:

- Keeping per-cell rows and simply raising publication caps retains the
  simplest all-at-once transaction, but can hold locks and consume log,
  memory and rollback resources for the whole district. It requires actual
  measurements; the 8,192 geometry **query** cap is unrelated.
- Grouping cell geometries may reduce geometry/conversion row counts, but
  does not automatically reduce the number of affected cell objects,
  bindings or dependencies below their separate limits. It also must preserve
  independently addressable cells, partial knowledge, precise updates and
  complete candidate discovery. It is not yet a demonstrated solution.
- A private staged generation can bound preparation transactions while
  retaining a single atomic activation. However, the current room owner
  writes its live `dc_campaign_rooms` row and the current contracts do not
  provide a private versioned runtime owner; switching only an index pointer
  would expose mismatched owner facts. A correct design must include all
  relevant owner facts, referenced placements, dependencies, receipt and
  readiness in the same activation boundary, or prove that unchanged live
  facts still match the sealed index. It must not be a second live writer,
  read-time repair path, or client chunk load.
- Explicit independent owner commands work only for genuinely independent
  changes; splitting a single atomic creation/reflow merely to pass caps
  does not preserve the requested semantics.

The staged model is a **candidate**, not an accepted contract. In addition
to closure and resource measurement, its design must:

1. Capture and seal the exact source pins, context/frame, owner/dependency
   revisions, permissions, intended operation and complete manifest; every
   bounded batch is idempotent and invisible to normal reads and simulation.
2. Verify completeness and matching dependencies under the existing owner
   locks, then atomically activate matching owner and derived state with the
   owner receipt. A stale dependency is an explicit conflict: rebuild or
   revise through the owner; never relabel old output with a new revision.
3. Keep the prior complete generation authoritative while preparing; do not
   pause normal world simulation or hold an open transaction for the whole
   build. Define explicit behavior when frequent concurrent changes prevent
   activation, rather than retrying forever or silently using stale data.
4. Prove concurrent readers see either complete old or complete new owner
   and index state, including expiry and permission changes. A crashed or
   abandoned preparation never becomes ready; cleanup is bounded, explicit,
   owner-controlled and cannot remove a referenced generation.
5. Account for retained generations and peak storage, including active
   readers and abandoned candidates. Test duplicate/retried batches, failed
   activation, deletion during preparation, receipt replay and cross-owner
   changes on the supported MySQL/Drupal runtime.

If these properties cannot be supported with one owner/publication path,
reject this candidate; do not treat the toy result as authorization to
weaken the existing atomicity contract. The numeric publication limits may
be revised only after the actual operation is measured and accepted.

An r11 cell averages about 2,150 m², or about 1,069 tactical-hex areas.
This is not a guaranteed cell count: H3 sizes vary and intersecting footprints,
objects, effects and duplicate candidates add work. The group consists of the
current cell and actual adjacent cells—typically seven cells total, but six
for an H3 pentagon. Those are logical targets, not a promise that all chunks
are ready while requests are pending. Full r11 query, publication, transfer
and combined browser resource limits remain **unresolved**. One-at-a-time
neighboring loads bound concurrency, not total size or latency.

The existing H3 helper exposes native H3 resolution, hierarchy, boundary
vertices, and bounded disks at radius 0-16. The r11 current-plus-neighbors
policy uses that same disk operation: a normal cell returns seven cells;
a pentagon returns six. The current cell is first and neighbors have a
deterministic order. This does not make the display resolution or radius
player-selectable and does not fetch, authorize, compose or evict chunks;
those runtime paths remain unimplemented. Raw boundary vertices are in
radians; certified geometric predicates and full footprint checks remain
separate implementation requirements.

For the same original 19,600-cell synthetic rectangle and the same 49 actor
positions in the comparison above, a read-only r11 `gridDisk` probe counted
the fixture's tactical **centers** within each current-plus-neighbors group.
All 49 groups had seven H3 cells. The groups contained between 1,891 and
5,586 fixture centers, with a median of 4,170; 26 of 49 exceeded 4,096.
The largest individual populated r11 cell still contained 803 centers.

The 4,096 comparison above was the former planned geometry limit. The
user-selected limit is now **8,192 geometry rows per query**, not per retained
group. Conversely, the 803-center maximum does not prove a
chunk query fits: envelopes can return candidates outside the chunk, and
overlapping geometry and objects add rows. These finite counts exclude
payload bytes, browser rendering, hidden-data filtering and real district
content. Group-level memory and individual query limits both need focused
measurement; don't use the group sum to silently shrink the group.
The separate 8,192 resolved-binding, 4 MiB geometry-input, 2 MiB
encoded-output, predicate-work and publication caps have not changed; any
one may still reject a query or publication. Measure these independently.

#### Exploratory envelope candidate count

For the same original 140-by-140 fixture and 49 sampled actor positions, a
read-only Python probe checked the proposed inclusive bounding-box candidate
comparisons for every distinct r11 chunk in the sampled groups. It modeled
one five-foot polygon envelope per tactical cell and used native r11
boundaries in the planned synthetic frame. It did not use the unimplemented
database index or the certified MX03 numerical implementation.

Across 50 distinct requested chunks, candidate counts ranged from **0 to
1,278**, with a median of **558.5**; none exceeded the planned 8,192
geometry-row query cap. Summing candidates separately across the seven
chunks in each sampled group produced 2,953 to 8,751 candidate occurrences
(median 6,320). Deduplicating tactical cells across those group candidates
gave 2,204 to 6,843 unique cells (median 4,751). These are envelope
candidates, not accepted or rendered objects; overlapping candidate sets
explain why the per-chunk sum is larger than the deduplicated count.

The fixture has no buildings, actors, effects, broad room extents or other
geometry roles. It does not measure bindings, SQL scans, serialization,
response bytes, memory, authorization or browser performance. Floating-point
envelopes are exploratory and do not certify boundary completeness. Thus the
result supports r11 as a candidate, but does not establish that real r11
chunks or the entire group fit any other budget.

Devil's advocate: serial loading can leave a newly approached neighbor
unready, especially after teleporting or moving quickly. Crossing a boundary
also changes several neighbors, so repeated crossings can cause fetch churn.
Keep still-adjacent chunks, prioritize the required current chunk, show
waiting/error states, and measure repeated crossing and dense-group memory.
An object's overlap can increase candidate work in multiple chunks; stable
identity prevents duplicate display but does not eliminate query cost.

## Historical district geometry and authoring proposal

The following is retained for background only, not as MVP requirements. In
particular, ignore its boundary-validation, revision and prefetch proposals.
A load chunk is identified by the full level
context, frame revision and canonical r11 cell, not by the cell alone.
Compute an actor's chunk directly from its authoritative tactical position
in that frame; do not infer it from an r14 parent. Neither the chunk nor the
r9 design grouping is a new owner of rooms, actors or other placed objects.

For chunk ownership, assign each tactical ground cell to the r11 cell
containing its projected center. Preserve the existing room-owned cell ID,
full five-foot geometry and placement transform. At an exact boundary, use
the pinned H3 point-indexing result consistently; boundary and numeric
behavior require focused verification. Ownership is for partitioning, not
permission to clip a tactical hex or replace gameplay adjacency. Nearby
rendering and coverage must account for whole cell geometry intersecting
the loaded area, including a cell whose center belongs to another chunk.
Deduplicate the shared cell by its existing identity. Outside accepted
coverage remains unloaded; presentation must not imply unknown content is
known merely because its geometry crosses an edge.

Use the existing street-room and dungeon authoring owners. Each district
has a stable owner-defined identity and a declared r9 cell in its shared
level frame. Assign each ground tactical cell to the r9 cell containing
its transformed center using direct point indexing; its complete five-foot
polygon remains unchanged and is discoverable where it intersects.
Consequently, a boundary cell can physically cross the H3 edge without
being split into two gameplay cells. This is center ownership, not a claim
that a tactical tessellation exactly follows H3 edges. Exact boundary
indexing, walkable adjacency and gap/overlap behavior need focused proof.
Each building room is assigned to one district; report full transformed
footprints crossing a district edge and retain one room identity. H3
membership does not itself permit overlap or grant a route.

The user selected **separate district dungeons**, superseding the earlier
one-level/multiple-street proposal. Each dungeon retains its own runtime
instance and level context and its assigned rooms. A street ground is optional.
Bind the districts explicitly to a shared geographic frame and to authorized
city membership. An H3 address alone does not authorize disclosure or
establish a shared runtime context. Cross-dungeon prefetch, composition,
movement and eviction require implementation; the current same-context scope
protocol does not provide them. Keep each object's original context and
identity in the composition. The existing room/dungeon owner remains the
sole authoring authority.

Walking across adjacent districts, and between a placed room and its
containing room, uses continuous tactical movement over authorized, ready and
actually walkable cells; it does not require an authored gateway, waypoint,
fast-travel action or loading screen.
The movement owner must atomically update the actor's room and district
context when the destination cell is accepted, without changing actor
identity or granting movement through blocked or unknown ground. Prefetch
neighbor chunks one at a time in the background. A required unready chunk
still waits without pausing unrelated simulation.

The existing entrance/exit links become **quick-travel waypoints**, not a
prerequisite for ordinary walking. Reuse their existing anchors, identities,
discovery and navigation/connector owners; do not build a second waypoint
system. Quick travel must still validate its destination and preserve actor
state. These links do not yet provide shared-frame cross-context travel.
Draft-only candidate exterior cells, obtained by transforming the named
rooms' `entry-1` ports and stepping across their entry edges, are:

- Tavern: `(-517, -771)`, central ground.
- Inner North Gate: `(-517, -886)`, central ground, although the gate room
  itself is assigned to the north district.
- Sewers & Cisterns: `(-589, -811)`, sewer ground.

These are inspection coordinates in the planned shared level frame, not
newly authored waypoints or durable room-local anchors. They lie on the connected
exterior component described below; neither legal access nor quick-travel
eligibility has been established. In particular, do not attach the gate's
exterior cell to the north ground merely because the gate room is there.

For Absalom, survey the current ground and all 28 other pinned room placements,
their versions, transforms, entrances, connectors and storyline references.
Plan neighboring r9 district bindings, replacement street geometry and an
explicit assignment for every building, preserving provenance and content.
Where a footprint or route cannot fit the chosen assignment, make an
explicit owner-authored reflow or geometry/connection change; do not silently
drop or duplicate a room. Publish new immutable versions and update
references through their existing owners. Existing campaign instances
require an explicit forward migration with validated identity, state,
inventory, actors, quest references and navigation; no campaign reset or
restoration is assumed. Do not equate an authored district ID with an r11
chunk ID.

### Absalom survey and candidate split

The previous city version was `708f5d8e-f15f-4afd-8e80-23e7c1786875`;
the current published version is `5db05a81-5e1d-41a0-9f7e-d5e871af100d`.
Three editor drafts contain the 28 other placements:
city `e05d8879-767b-4ca0-b173-e7e4bf1350a6` (26),
north `e1dac977-26a8-41ca-bf43-cc0a837c7bcb` (1), and
sewer `6442c0b2-15d8-4dfe-88c1-6580b2550164` (1), all at revision five
after attaching the replacement ground. All three are published.
The oversized street placement was removed from the city draft; its published
version is unchanged. This is not the finished split. A direct r9 center probe
in the planned, not yet implemented, five-foot frame identifies three
mutually adjacent candidate districts:

- `89754e64937ffff`: 17,686 ground centers, one connected component.
- `89754a914cbffff`: 1,022 ground centers, one connected component.
- `89754e64927ffff`: 747 ground centers, one connected component.

On the tactical grid, the large partition shares 143 and 200 neighbor edges
with the other two, which share one edge. These are geometric candidates,
not validated traversable routes. The two street objects both have centers
in the large partition and must retain their identities and state.

Twenty-three of the 28 other rooms have all sampled centers in the large
partition. Five have centers in more than one: Docks / Caravan Shipyards,
Embassy Row, Inner North Gate, Public Sanatorium / Infirmary, and Sewers &
Cisterns. By majority, the north gate belongs to `89754a914cbffff`, the
sewers to `89754e64927ffff`, and the other 26 rooms to the large cell. Those
assignments are now present in the drafts. Five rooms were moved 4-7 tactical
steps; all 28 rooms' sampled centers and vertices now index to their assigned
r9 cells in the planned frame. This finite probe is not a proof of complete
polygon containment, an implemented frame binding, or an accepted layout.
Preserve the nested cellar and verify entrances, exact geometry, ground and
actual routes. Additional redistribution may be required to make meaningful
districts.

Three replacement street-ground rooms are published at version 1.0.0 and
placed in the corresponding district drafts:

- Central `62a6cfb7-113e-4de5-984e-78be81d1f669`, revision 4:
  17,686 hexes, version `87da4564-81a0-4dc8-9499-5157331bd781`.
- North `fa07bc79-8e7a-4cfc-9c47-7944ab8f1d07`, revision 2:
  1,022 hexes, version `e4dedf5e-7b21-4830-95e1-4b28ff62ea17`.
- Sewer `15602961-a08f-4db5-8a94-9d148e0d8ca4`, revision 2:
  753 hexes, version `e4153f3c-ced9-45f5-99bb-05e74e5ed327`.

The new north dungeon version is `084ba45a-328f-43c1-ba46-bb7ce8d32db4`;
the new sewer version is `861716ae-8099-48bc-b5c4-17aa565dd28d`;
the central version is `5db05a81-5e1d-41a0-9f7e-d5e871af100d`.
All currently use the existing legacy dungeon-seeded r14 projections;
none is a shared-frame H3 district or supports seamless walking yet.

The sewer draft adds six cells to the original 747-center partition to
cover its reflowed room. The central draft retains the two street object
instance IDs `bee4ad55-6e82-482c-9aee-c9e6da042e36` and
`9cceb199-a7ee-436c-84cf-37624a74f702`. A read-only preflight found each
assigned room covered by its proposed ground with at least one entry on it.
It did not establish actual walkable routes or exact H3 containment.
Another read-only check directly indexed every saved ground center with native
H3 in the planned five-foot frame. All 19,461 centers mapped to their proposed
r9 cells, with no duplicated tactical centers across the three drafts. It
found 143 central-north, 200 central-sewer and one north-sewer tactical
neighbor edges before excluding obstacles. These center and edge checks do
not validate full polygons, terrain, permissions or runtime crossing.

A second read-only, conservative exterior-connectivity probe excluded all
28 room footprints and both ground-object footprints, then flood-filled
the remaining non-impassable ground in the planned common tactical frame.
It found one component of 14,531 cells (12,884 central, 958 north and 689
sewer), with 141 central-north, 195 central-sewer and one north-sewer
remaining neighbor edges. Every room, including the nested cellar, had an
entry whose immediately outside cell was in that component. This is a
geometric lower-bound probe: it treats every overlay and object as solid,
and does not exercise room interiors, elevation, dynamic state, port
traversal, permissions, chunk readiness or the actor handoff. The single
north-sewer edge in particular needs runtime verification, not an assumption
of a usable crossing.

The original city version has no explicit port links, nine archived campaign
dungeon bindings, and at least three editable storyline parents. Starter campaign
initialization also names the old city and street directly. Without grounds
attached the three dungeon drafts had 75 publication errors: 50 unlinked
exits and 25 unreachable placements. A non-publishing aggregate preflight
using synthetic ground placements and draft room payloads returned zero
errors after the nesting projection/validation changes: central had three
street-edge and two storyline-room warnings; north and sewer each had one
street-edge and one missing-generated-image warning. This exercised the current
editor's geometry and storyline checks, but deliberately substituted draft
payloads and skipped publication status for those synthetic versions. It is
not publication validation, H3 compliance, or proof of walkability.
The ground drafts independently passed the room owner's current
publication-profile validation before publication, with image warnings and,
for north and sewer, empty-placement warnings. After attachment, all three
district drafts pass the current editor publication profile, which does not
validate shared-frame H3 compliance or runtime movement.
Introduction to Game Mechanics was edited from its published version in new
draft `b261cab8-dc6b-4dc4-96ea-1f29bcbf4b31` and published at revision 2.
Its scene, objective, choice, room and institution references now name
`absalom-central-district-ground`, and the publication keeps the original
storyline and seven quest IDs. The owner's publication validation passed.
Older drafts remain untouched, including the derivative
`63f5ca10-f052-4fec-b025-cdb9c3a7fc05`, which has a different storyline ID
and cannot publish its copied quests under that identity. Little Trouble
still names the old street. Remaining storyline and campaign references need
coordinated migration; do not modify older drafts.

Storyline room-binding validation still blocks a room absent from its
declared published dungeon. Its finding and the shared GM site-topology
guidance no longer prescribe a travel hub for every separate site. The
guidance explicitly identifies seamless cross-district walking and waypoint
support as unimplemented; it does not weaken existing publication checks.

Placing a replacement room requires a published immutable room version.
The original street and city version remain in published history; campaigns
were not changed. Resolve actual routes, the H3 index design, references and
forward migration before declaring the district cutover complete.

### Editor and storyline validation changes

The existing validation owner is `DungeonEditorService::validateAggregate`
and its `levelGeometry`/`inspectDistrict` path. Today it emits
`district_street_ambiguous` when there is more than one street, and its
street-access and edge checks apply when a street is present. A district
no longer requires a street; streetless districts use the existing nested-room
and explicit-link connectivity rules. `BuildDistrictStreetTool`
sizes a tactical disc by building count, while `ResizeRoomTool` and
`DungeonValidationTroubleshootingGuide` suggest growing that street.
Those are current source facts, not r9 validation.

P9.2 must reconcile those existing authorities and all their callers:

- Extend the existing schema/version and authoring commands to record
  the r9 and shared-frame binding for each separate district dungeon.
  Validate at most one optional street and an r9 binding per district, stable
  membership, transformed cell-center ownership, actual footprint overlap,
  street access, supported frame, walkable border continuity and valid
  quick-travel waypoints without weakening ordinary
  building-overlap, port, reachability or room-publication checks.
- Diagnose missing/duplicate bindings, wrong-resolution or invalid H3,
  mismatched frame, out-of-district ground, ambiguous building assignment,
  disconnected routes and unsupported geometry with actionable subjects.
  Add explicit finding codes/routes to the closed
  `dungeon_editor_validation_result.schema.json` contract. Editing can
  report incomplete bindings while authors work; publication must reject
  incomplete or incorrect required bindings. Invalid H3/native/geometry
  remains an explicit error, never a successful skipped check.
- Update district inspection, build, resize, reflow, placement, terrain and
  navigation tools and GM troubleshooting so they use the same r9-aware
  owner checks. Do not suggest indefinitely enlarging one street beyond its
  district. Keep bulk authoring on the existing GM-agent controls.
- `StorylineAuthoringDraftService::validateDraft` already consumes dungeon
  hierarchy status via `DungeonEditorService::validationStatus`; preserve
  that path. Surface the underlying district finding and owning dungeon/
  district/room in storyline validation and guidance rather than merely
  returning a generic invalid-dungeon percentage. Update the shared
  `CanonicalSiteTopologyContract`, storyline bindings and navigation
  guidance to describe separate district dungeons and continuous walking,
  while checking real terrain and access rather than treating H3 adjacency
  as proof of walkability. Do not implement a second
  storyline-only spatial validator.
- Verify focused existing dungeon editor, storyline validation/guidance,
  authoring and navigation suites using original fixtures: two neighboring
  valid districts; wrong r9 assignment; duplicate/missing ground; a crossing
  full cell; isolated building; broken inter-district route; and storyline
  propagation of a district failure. Include unchanged non-district cases.

### Placeable families across chunks

The [object register](H3_SPATIAL_OBJECT_REGISTER.md) and
[coverage contract](H3_SPATIAL_COVERAGE_CONTRACT.md) remain the authorities
for family ownership and geometry. R11 is a query and lifecycle grouping,
not another saved copy of the object. These planned rules apply regardless
of the selected display grouping:

- **O01 terrain and cells:** use each room-owned tactical cell's full
  transformed polygon, stable cell identity and center-based partition.
  An intersecting neighbor discovers the same cell without splitting it.
- **O02 rooms, regions and district structure:** discover the actual
  transformed room or region extent, including holes and separate pieces.
  A room may span chunks; its template, placement instance and authored
  district identity do not become chunk IDs.
- **O03 actors and followers:** retain the actor owner's single placement;
  include its authorized occupied footprint wherever it intersects. The
  player-controlled actor remains individual and topmost when authorized.
- **O04 props, furniture, buildings and obstacles:** query the full rotated
  footprint, not just its anchor. A building spanning chunks is one instance;
  moving or rotating it updates derived coverage through its owner.
- **O05 items, containers and collectibles:** exact ground placements use
  their actual precision; room-only items retain room extent and do not get
  invented point positions. Carried and contained items are not independent
  map tokens; transfers and spills remain with the inventory owner.
- **O06 connectors, ports and doors:** use authorized local endpoints and
  any actually modeled path/extent. A cross-level endpoint is not a request
  to recursively load another level, and an unmodeled corridor is not drawn.
- **O07 interactables:** use a stable, actually positioned instance or its
  specified room-level extent. Descriptive text without a position does not
  become a token at a fabricated coordinate.
- **O08 traps and hazards:** use existing trigger or occupied extent for
  eligibility, but reveal only detected or otherwise authorized information.
  A hidden trap does not alter a visible summary or leak through chunk state.
- **O09 effects, auras and zones:** use the effect owner's actual influence
  extent and expiry. An effect can affect a loaded chunk even if its host is
  outside it; unloading presentation does not stop or change the effect.
- **O10 lights and environment:** use existing supported source/influence or
  room-wide semantics, not an invented radius. Apply eligible illumination
  without disclosing a hidden emitter. Unclassified generic source geometry
  requires an explicit owner contract, not an assumed location.
- **O11 knowledge, fog and markers:** use authorized known or remembered
  geometry. Unknown accepted coverage is grey; unloaded coverage is not
  explored. A remembered marker does not track the live object.
- **O12 imagery and assets:** use authorized room/region alignment and
  extent. A shared asset stays alive while any retained chunk uses it;
  loading its chunk never grants permission to show hidden map content.

On chunk composition, deduplicate domain instances and room cells by their
stable identities, while retaining distinct geometry roles such as occupied
footprint and influence. Remove a presentation or release an asset only
after its last authorized retained reference disappears. Mutation, transfer,
expiry, permission and knowledge changes invalidate relevant bindings and
summaries; chunk eviction never writes to the domain owner. Candidate geometry
overlap alone does not grant authorization or identify a tactical target.

These are specification rules, not claims that the current room-only item,
generic light, or zone schemas already supply every required geometry or
identity. Owner-contract and migration work must resolve those gaps without
inventing data.

### Item placement precision and chunk loading

The current `InventoryManagementService::dropItemInRoom`
(`src/Service/InventoryManagementService.php:1550`) transfers an item to a
room; it does not receive a tactical-cell position. The selected handling
for that existing precision is:

1. A room-scoped item's effective support is its owning runtime room's
   transformed extent, not the room origin, the player's current cell or a
   guessed r14/r11 point. Its candidate geometry can intersect several
   r11 chunks; each finds the same campaign-scoped item identity.
2. Before serializing any item information, apply the existing knowledge,
   visibility and item-field policy. Room intersection alone does not reveal
   the item, its identity, quantity or container contents. An authorized
   room-only item can be described as belonging to the known room area; it
   must not appear as a ground token or location-specific marker.
3. If an owner command explicitly supplies and validates a tactical cell,
   an item may acquire an exact ground placement and participate in
   individual map tokens and coarse summaries according to that precision.
   The command must use the existing inventory authority. A room-only drop,
   spill, migration or display switch does not silently acquire a point.
4. Pickup, full transfer, stack split and container spill follow I06 through
   the inventory/container owners. Invalidate affected spatial bindings and
   accepted views in the same owner publication boundary. A picked-up item
   ceases to be an independent ground representation, not a deleted item.
   An unload never performs a pickup, transfer or domain mutation.
5. Deduplicate the same room-scoped item across intersecting chunks before
   any permitted room-level list or summary. Do not duplicate its quantity
   or invent an r11-specific copy. Gameplay pickup/interaction requires the
   existing owner's rules and sufficient actual placement precision;
   membership of a loaded chunk is not range or reach permission.

For a future exact drop, the existing inventory owner receives a typed
intent with campaign, authorized actor/source owner, item instance,
quantity, destination runtime room and stable room-owned cell, expected
owner/context revisions, and caller-stable command identity. Validate the
item's source ownership and quantity, destination's room/context/cell
binding, relevant existing drop/reach rules, permission and current
revisions before mutation. The owner resolves geometry through the existing
room transform, not a client-provided H3 or pixel coordinate. In one owner
transaction, transfer/split under I06, publish the resulting location and
dependent index changes, and record the idempotent result. Replays return
the same resulting identity; stale, invalid or unauthorized intent fails
without changing quantity or placement. The existing room-only drop keeps
its current precision unless this explicit command is used.

The transport and exact method signature, owner transaction changes and
applicable existing reach semantics remain implementation work; this does
not assert the current room-drop API already supports exact placement.

### Light and effect influence across chunks

The current room schema has a room lighting level, but `light_sources` and
`environmental_effects` entries are generic objects
(`config/schemas/canonical_room_aggregate.schema.json:30`). The current
visual projector derives room lighting and per-cell overrides
(`src/Service/MapVisualStateProjector.php:146`). Those facts do not establish
an anchor, radius or complete geometry for every light or effect.

Use the following owner and precision rules:

1. Room-wide lighting is associated with the owning room's actual transformed
   extent; a per-cell override follows that cell. Neither requires inventing
   a light-emitter point or inferring illumination outside the room.
2. A positioned light or effect with explicitly supported influence uses its
   owner-provided anchor, shape, range and host relationship. Its influence
   geometry—not just the source anchor—can make it a candidate for an r11
   chunk. Moving an attached host updates derived influence through the
   owning mutation; a detached source retains its own placement.
3. Use the existing effect/area and visibility authorities for rules,
   affected cells, duration, and line-of-effect or obstruction decisions.
   Chunk intersection discovers candidates; it does not itself prove a
   gameplay hit, reveal an emitter, or limit server simulation to loaded
   chunks. An off-group source may affect a loaded chunk if the authoritative
   influence intersects it and the rules permit it.
4. A detached zone uses the one room-owned zone geometry specified in M02,
   referenced by its effect owner. An attached aura follows its host; it is
   not a duplicate independently placed aura. No cross-level influence is
   inferred solely from H3 adjacency.
5. Generic legacy light or environment entries without enough information to
   choose their semantic scope remain an explicit owner-classification and
   migration issue. Do not silently interpret an unknown entry as a
   point, room-wide influence or arbitrary radius, and do not fabricate a
   successful complete query if required geometry is unresolved.
6. Apply audience, visibility and knowledge policies before returning
   presentation. Eligible illumination or visible influence can be shown
   without serializing an undisclosed source's identity, anchor or geometry.
   Unknown map areas stay fog grey; hidden source changes must not leak via
   public summary data or validators when the authorized presentation is
   unchanged. A change to actually visible illumination can of course change
   that authorized presentation without revealing the source.

Movement, reflow, effect refresh/expiry and relevant room or knowledge
changes invalidate affected influence and accepted chunks through their
existing owners. Removing a chunk releases client presentation only; it does
not expire a light, zone or effect. Typed owner schemas, candidate
completeness and temporal invalidation remain implementation and focused
validation work, not capabilities claimed for the present projector.

## MVP browser loading and eviction

The existing visual-state request loads the actor's current r11 chunk and all
actual neighbors in one response. On an r11 crossing, request the new group
and replace the displayed map. Replacement unloads objects outside the new
response. r14 and r9 change presentation, not chunk scope. Keep the existing
server authorization and placement ownership.

Do not add per-chunk requests, a prefetch queue, client chunk retention, or
snapshot/revision handling for the MVP.

## Deferred browser per-chunk proposal

The load unit is the r11 chunk, not a single tactical hex or an authored
district. Resolve the actor's current chunk from the actor's authoritative
position, in the correct campaign/level context.
Use H3 boundaries and geometry intersection for objects that cross a
chunk edge; a building, light or effect is not discarded merely because
its anchor lies outside the cell. Give shared objects stable identities
and deduplicate them across loaded chunks.

Load the actor's current r11 chunk as required, then queue every actual
adjacent r11 chunk immediately, regardless of distance to the border. This
replaces the earlier 20-tactical-hex trigger. "Middle" means the current
cell is the topological center of the group, not that the player is at its
geometric center. Neighbor loads run asynchronously in the background:
the player can use accepted coverage and take otherwise-authorized actions
without waiting for the entire neighbor group.

H3 pentagons and boundary geometry must not be assumed to have six equal
sides. Deduplicate requests and queue all neighbors, but load **only one
adjacent r11 chunk at a time**. The required
current chunk takes priority over queued prefetches; if an in-flight prefetch
would delay a newly required current chunk, cancel or suspend it safely.
Only request/retain information the campaign audience is authorized to
receive; an unexplored area is
still grey, not newly revealed by prefetch. A prefetched chunk is not an
actionable display snapshot until its authorization and current presentation
are accepted.

On chunk crossing, promote a valid prefetched chunk or request the new
chunk if it is not ready. Show an explicit server-waiting state as needed;
retain existing content only while authorized and within the current or
adjacent chunks, then atomically reconcile. Unload a chunk as soon as
it is neither the actor's current r11 chunk nor an actual neighbor sharing
its border. Cancel or discard its queued and in-flight work, remove its
chunk presentation and cache, and prevent late responses from restoring it.
Retain all authorized adjacent chunks while adjacent; capacity pressure is
an explicit incomplete/loading or resource-error state, not permission to
silently shrink the desired group or truncate the required current chunk.

For player-controlled movement, if the next step requires a chunk that is
not yet loaded and accepted, pause that movement at the last accepted
position and prioritize the required chunk. A multi-hex command waits before
submission if its required path coverage is unready; it is not split into
independently committed actions. Show "Waiting on server: loading
the next map chunk." When it is ready, revalidate the movement against current
actor, turn, rules, context and authorization before continuing. A failed
load shows an error; it never becomes a successful empty chunk or advances
the actor. Loading one missing destination does not require waiting for
every other neighbor, but all coverage required for that action must be ready.

This is a client readiness gate on player-controlled movement, not an H3
gameplay obstacle or a replacement for server movement authority. It does
not stop world simulation or delay unrelated actors. If a server-authorized
teleport or other authoritative movement has already occurred, do not undo
it: show a waiting state at the new authoritative position while its chunk
loads. Rendering and map generation readiness are separate concerns and
must not be treated as proof that a data chunk loaded successfully.

Dispose textures/listeners and shared object presentation only when no
retained consumer uses them. Do not delete world objects, stop simulation,
disclose unknown content, or turn a failed request into an empty chunk.
Cancel or discard obsolete prefetch responses when their actor, chunk,
audience, presentation or knowledge context is no longer valid. Re-entry
may reuse a retained chunk only after confirming that context is still valid.

Apply party knowledge and map grants per eligible region. Unexplored portions
remain grey even inside a loaded chunk. Player-controlled actors remain
above terrain and summaries. A selected coarse grouping summarizes authorized
objects from their existing placements; it does not create separate
resolution-specific placed objects.

### Historical border threshold investigation

The former 20-step trigger and the predicate below are superseded by loading
all adjacent r11 chunks. They are retained as exploratory evidence only and
are not required by the current loading policy.

For the former proposal, obtain the actual adjacent
neighbors and their shared boundary geometry in the same frame. Evaluate
each shared border independently; at corners, multiple neighbors can
qualify. Define the tactical distance to a border as the minimum axial-grid
step distance from the actor's tactical cell to a full tactical cell polygon
that intersects that shared border. The grid for this calculation is the
level's conceptual five-foot grid, including positions without authored
ground; obstacles do not lengthen this proximity measure. A cell touching the
border has distance zero. This does not change movement rules or equate
spherical H3 distance with tactical distance.

The former bounded proposal at threshold 20 was:

1. Resolve the actor's authoritative level axial cell and enumerate the
   conceptual tactical disk at radius 20 using the existing
   `HexShapes::disk` and its matching axial distance. The disk has 1,261
   unique cells, including 120 at exactly 20 steps; it does not depend on
   which cells contain authored ground.
2. Obtain the actor chunk's actual H3 neighbors and the directed boundary
   for each neighbor through the shared H3 helper. Use the complete returned
   boundary, including any intermediate vertices, rather than assuming a
   regular six-sided shape or matching separately rounded vertex strings.
   The helper does not expose these operations yet. Use a stable undirected
   key derived from the two canonical district IDs; query both edge directions
   and reverse one for comparison. Do not require bit-identical returned
   coordinates: the probe below found a mismatch. Validate segment
   correspondence and use certified conservative bounds enclosing both
   representations. A candidate touching an uncertainty region remains a
   prefetch candidate with an explicit diagnostic. If correspondence or
   enclosure cannot be established, fail explicitly rather than choosing an
   arbitrary edge or declaring it distant.
3. Project the candidate full tactical cell polygons and each shared
   boundary into the same declared address frame. Apply MX03's closed
   polygon/segment intersection and conservative numerical rules. Schedule
   that neighbor if any candidate touches its boundary; include edge and
   vertex contact. An unresolved numeric interval is surfaced as uncertain
   and retained as a prefetch candidate, not treated as definitely outside.
   Geometry or native errors are explicit failures, not empty neighbor lists.
4. An optimization is acceptable only if it preserves this complete
   predicate and the results for each neighbor. It cannot replace tactical
   distance with H3 grid distance or an unproven distance approximation.

This enumeration is complete for the defined threshold: if a border-touching
tactical cell is at most 20 axial steps away, it is in the disk; if no disk
cell touches, no such cell qualifies. This is a bounded-work argument, not
proof that the boundary projection and numeric predicates have passed their
implementation gates. MX03 defines returned H3 vertices and straight
segments in the local address plane; use that versioned contract, not an
assumption about spherical distance. Honor the supported frame/domain and
make unsupported geometry or native errors explicit.

Focused read-only evidence: `HexShapes::disk` and `HexShapes::distance`
returned 1,261 unique cells with 120 at distance 20 for both `(0, 0)` and
`(127, -93)`. This confirms the existing enumeration on those inputs; it is
not a border-intersection or performance measurement. The installed H3
library exposes `gridDisk`, `cellsToDirectedEdge` and
`directedEdgeToBoundary` symbols, but symbol presence alone does not verify
their ABI or the shared helper's support.

A separate read-only native probe compared the r9 cell at the synthetic
origin and all 12 r9 pentagons, a topology stress sample that is not limited
to the supported local frame. It examined 66 directed neighbor edges: the
origin cell had six neighbors and each pentagon had five; 60 edges included
an intermediate vertex. Each directed edge matched its own cell's returned
boundary in this sample. In one pentagon case the reversed edge differed in
one intermediate longitude by about `1.39e-17` radians, despite matching
vertex counts. These are sample observations, not a universal bound or ABI
qualification. Never use bitwise forward/reverse equality as a correctness
precondition or invent an epsilon from this one discrepancy.

For the current policy, desired adjacency is recomputed on authoritative
movement, teleport, context or permission changes. Queue each neighbor once and
process adjacent chunks serially; drop
obsolete queued work and cancel or disregard stale in-flight work. Bound
concurrency, retained chunks, and bytes, and ensure the required current
district has priority. Failed prefetch is visible as a load issue when it
becomes needed, never as an empty or explored district. Accepted display
composition must deduplicate shared identities across all accepted chunks;
prefetch alone cannot grant interaction authority.

Measure with original fixtures in the supported frame, including sparse and
dense districts, realistic ground, overlaid buildings, actors, effects,
fog and border-crossing geometry. Record complete response size and
geometry count, server query and serialization time, network latency,
client decode/render time, peak retained memory, and repeated-crossing
behavior. Measure whether serial loading keeps pace with supported actor
movement speeds; establish byte and time budgets from the same measurements.
Validate slower
loads and rapid movement with a waiting state rather than promising prefetch
always finishes before crossing. MX06 limits remain in force until revised
with evidence, and no response may silently truncate.

## Decisions and evidence needed

1. Validate r9 district layouts and document the per-context alignment needed
   for new authoring and the explicit Absalom redesign.
2. Define how district ground follows a real H3 boundary and how tactical
   cells on that boundary are assigned without holes, double ownership or
   distorted gameplay positions.
3. Implement and validate explicit shared-frame bindings between distinct
   district contexts, stable district identity, boundary-crossing representation and forward
   disposition of existing variable-sized authored districts.
4. Keep the existing whole-scope request as the MVP load/unload path. Defer
   per-chunk requests, neighbor queues, retention and cache ownership.
5. Measure the full current-plus-neighbors response including original ground, buildings,
   objects, actors, fog, network payload, browser memory and load latency.
   Record per-query envelope candidates separately from total retained group
   resources. Revise MX06 budgets if needed; never silently truncate a district.
6. Finalize which logical grouping views are selectable and how each displays
   the existing object families. Indexing alone does not enable a view.
7. Keep the existing sparse native-H3 mapping as the only publication path for
   the MVP. The generalized geometry-matrix publication conflict above is
   deferred; do not add a second index or raise its caps for map loading.
8. Reconcile all district and storyline validation/authoring surfaces, and
   validate the Absalom district assignments, routes and state-preserving
   forward migration without silently changing existing campaign state.
9. Decide whether full r9 ground coverage is required. The native r9-to-r14
   descendant count fits the 50,000-cell room cap, but complete ground
   authoring, publication cost and resource limits remain to be validated.
   A partially authored district must not be represented as complete ground.

District size and browser chunk acceptance require these results. Existing
H3 conversion and geometry contracts remain building blocks, not proof the
district-size design is complete.

## Deferred border and lifecycle cases

- These cases are not MVP requirements. On initial load and after crossing,
  queue every actual neighbor, even when
  the player is far from its border; pentagons must not assume six neighbors.
- Load adjacent chunks one at a time; completion of one permits the next.
  An H3 error is not reported as a successful empty neighbor set.
- At an exact border, resolve ownership deterministically; crossing before
  prefetch completes shows an explicit waiting state, and a failed request
  does not masquerade as an empty district.
- A player movement step into an unloaded chunk waits without advancing;
  success revalidates the step, while failure leaves an explicit error and
  the last accepted position. A server-authorized teleport is not undone.
- An unrelated missing neighbor does not block movement into a ready chunk,
  and client waiting does not stop server simulation or other actors.
- A loaded chunk stays eligible while adjacent. When it ceases to be adjacent, unload it and
  cancel or discard outstanding requests. Re-entry after eviction reloads.
  Shared assets remain while referenced; no case deletes domain data, and
  stale responses cannot restore obsolete content.
- An unknown adjacent chunk remains fog grey, and an object spanning
  both loaded chunks renders once by stable identity.
- A rotated multi-cell building, a crossing ground item, a connector endpoint
  and an attached aura each follow their own existing owner and coverage
  role. Evicting one chunk leaves shared presentations and simulation intact.
- A room-only item and unpositioned interactable never gain an invented
  tactical point; an off-chunk hidden light can affect allowed illumination
  without revealing its source.
- An authorized room-only item in a room spanning two loaded chunks appears
  once at room precision, not as two ground tokens. Unloading either chunk
  does not alter its owner; pickup removes its ground presentation and a
  later explicit exact-cell drop restores it at the supplied position.
- A partial stack transfer and container spill preserve I06 identity and
  precision, and a hidden room-only item affects no visible summary.
- A room-wide light affects only its actual room extent; a per-cell override
  follows its tactical cell. An off-group hidden source with supported
  influence affects an eligible loaded chunk without exposing its identity.
- Moving an aura host or expiring a zone updates all affected chunk
  presentations without duplicating effects or stopping server simulation.
  An unclassified generic source is an explicit contract error rather than
  an invented radius or empty success.
- A ground cell centered across an edge but intersecting accepted coverage
  has one identity and complete geometry; no ownership seam clips gameplay
  or exposes unauthorized terrain.
- Distinct contexts with the same r11 address do not share chunks or content;
  room rotation, movement and transformed footprints are indexed correctly.
- Requesting a dense chunk that exceeds a budget reports an explicit failure
  rather than silently dropping cells or objects.
