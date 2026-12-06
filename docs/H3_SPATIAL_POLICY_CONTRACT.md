# H3 spatial audience, resolution and gameplay policy

Updated: 2026-12-03. P4.1 specification complete; policy consumers and
runtime behavior are not implemented.

Depends on P1.2 and P2.1-P2.3 in the
[delivery plan](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md). Read with the
[object register](H3_SPATIAL_OBJECT_REGISTER.md),
[identity](H3_SPATIAL_IDENTITY_CONTRACT.md),
[coordinate](H3_SPATIAL_COORDINATE_CONTRACT.md),
[coverage](H3_SPATIAL_COVERAGE_CONTRACT.md),
[mutation](H3_SPATIAL_MUTATION_CONTRACT.md), and
[matrix](H3_PLACEMENT_MATRIX_CONTRACT.md) contracts.

## PL01 - Audience and knowledge authority

Campaign membership is the access gate. `CampaignAuthorizationService`
currently grants equal campaign access/management capabilities to members;
player/GM mode is a UI preference, not an authorization boundary. Every map
scope authorizes the requester before querying, filtering, aggregating or
serializing spatial data. GM-only access must come from an explicit existing
owner capability, never from a mode string.

The current room-state owner persists `explored`, `visible_hex_ids` and
`explored_by_party` in campaign-room state. That is campaign-party-shared
knowledge, not per-user sight. `RoomStateService` has no runtime dungeon/
level-instance or audience key, and its room-state timestamp is not a
monotonic knowledge revision. Preserve party-shared semantics during the
first cutover; do not fabricate separate player views or claim individualized
vision. A later per-user audience requires an explicit audience-keyed owner
contract and migration.

Separate three concepts:

1. **Live visibility** is current party-visible geometry/facts as decided by
   the existing visibility/gameplay owners. It can authorize a live token.
2. **Discovery** says the party has previously learned a place or fact. It
   does not authorize current actor positions, mutable object state, or
   current effects there.
3. **Remembered observation** is an immutable last-observed snapshot of a
   display-safe identity, geometry and allowed descriptive fields, with its
   observation time and source revision. It remains at that observed location
   until the same knowledge owner records a newer observation. It is never
   refreshed from an off-scope live object. If a stable subject binding or
   prior observation is absent, show no remembered marker.

The first implementation extends the existing room/knowledge mutation
authority with typed audience/context/subject observations and a separate
knowledge revision. It must not store knowledge in `dc_h3_*` derived
membership tables or duplicate mutable object facts there. Physical schema
and rekeying from campaign-room identity to runtime context are P8.1 work.
Legacy `visible_hex_ids` / exploration fields must be explicitly classified
and migrated by that owner; an empty legacy list is not proof that all
geometry is visible.

`RecallKnowledgeService` outcomes and per-character exploration attempt
state are rules knowledge, not map discovery. They become a spatial marker
only through an explicit placed/remembered owner record; do not infer
coordinates from a learned subject.

## PL02 - Field-level disclosure and aggregation

Apply authorization, audience knowledge, detection and field policy to the
individual candidate set **before** aggregation. For any audience, hidden or
unauthorized objects must not affect returned counts, centroids, extents,
labels, cluster membership, image selection or cache validators. No hidden
object ID, exact anchor, bounding box, existence bit or stale live state may
be inferred from an aggregate. If eligible members cannot safely form an
aggregate, omit them rather than leak through the aggregate.

Live records include only currently eligible mutable fields. A remembered
record includes only the last observation's allowed fields and is clearly
non-actionable. Identity is stable only where the audience has learned that
identity; otherwise use no identity-bearing token. Persisted geometry and
gameplay truth do not become visible merely because they intersect the
requested H3 disk.

The current `RoomStateService::getState` skips its visible-cell filter when
the list is empty, while `MapVisualStateProjector` treats the active room as
visible/discovered in some empty-state cases. These legacy projection
behaviors are not permission rules and must not be copied into the scoped
API. Scope requests with no established visibility policy fail closed for
disclosure; they do not mean "all visible."

## PL03 - Resolution representation policy

Designated grouping views are display/index granularities inside one
explicit local level context, not world-map tiers. r14 tactical and r9
district are confirmed; P7.1 decides any other layers. The table below describes candidate resolution bands,
not a claim that every resolution in a band is selectable. They do not change game
distance, perception, targeting, object truth, or access. Representation
below is applied only after PL01/PL02 filtering. Aggregation produces
presentation only and never a new persistent spatial object.

| Family | r14-r15 (tactical detail) | r12-r13 (local overview) | r9-r11 (broad local view) |
|---|---|---|---|
| O01 room cells/terrain | Eligible cell terrain, elevation and known features | Merge eligible terrain into area classes; omit hidden cell detail | Known terrain/region classes and boundaries only |
| O02 rooms/regions | Known room/region extents and labels | Region/room outlines and labels | Known named regions and coarse extent |
| O03 actors/participants/followers | Individual authorized player-controlled actors and currently visible/detected others | Authorized player-controlled actors remain individual and topmost; other actors follow disclosure policy | Same player-actor priority; omit unauthorized hostile identities and counts |
| O04 props/buildings/obstacles | Individual eligible objects with authorized fields | Required eligible object/category summaries and landmarks | Required coarse summaries of eligible objects or known extents |
| O05 items/containers/collectibles | Individual known ground items; carried/contained items are not map tokens | Required eligible ground-item/cache summaries, without contents | Required eligible coarse item/cache summaries, without contents |
| O06 connectors/doors/ports | Known eligible endpoints and traversable/path detail | Simplified known connection | Known named connection only; never reveal secret/unknown links |
| O07 interactables | Individual only with stable identity and authorized location | Eligible thematic marker without hidden identity | Named known marker only |
| O08 traps/hazards | Individual only when detected/otherwise authorized | Known warning area, not hidden-hazard aggregate | Omit unless a known persistent public hazard area is authorized |
| O09 effects/auras/zones | Perceptible or explicitly disclosed active influence; attached aura follows host | Merge only eligible disclosed influence | Omit transient influence; persistent public zone may retain an extent |
| O10 lights/environment | Known lighting result and eligible local influence | Merge eligible illumination/environment areas | Broad known illumination/environment class; emitter identity stays separately gated |
| O11 discovery/quest/location markers | Known marker at its observed/authorized position | Merge eligible markers without counts or private quest detail | Known named area/reference only |
| O12 map imagery/assets | Use only an authorized aligned asset covering this scope | Use a matching coarse/overview representation when authored | Use a broad background only when its complete authorized extent is known |

These are disclosure defaults, not a promise that every family has current
data at every level. Omission is intentional when evidence, authorization,
identity, or a suitable aggregate is absent. Large-area intersection can
make an object eligible for loading but does not make its identity or detail
disclosable. H3 scope membership, geometry roles, and lineage remain distinct
from this representation policy.

Below resolution 14, summarize eligible finer-grid contents within each
coarse cell. Use geometry intersection, not just H3 parent membership:
the five-foot tactical grid is not identical to H3 r14, and a footprint can
cross an H3 boundary. Deduplicate each object within a cell; do not sum
duplicated geometry roles. An extent crossing cells can contribute to each
intersected cell, without implying multiple persistent objects.

Summaries of eligible placed objects and ground items are required at
coarser views, not optional or limited to landmarks. A summary can use an
appropriate eligible placed object or item's visual as its representative,
but it does not re-place it or make an aggregate an actionable instance.
Group using permitted family/category facts, choose representatives
deterministically from eligible members, and use only disclosable fields.
The existing placeable definition provides `family`, `category` and
`visual.sprite_id`; placement instances reference definitions and carry
an `instance_id`. Do not favor a quest landmark unless that fact is itself
authorized. Hidden, carried, contained, unknown or otherwise ineligible
objects cannot affect the summary.

If a group cannot be represented using authorized visual data, report the
missing presentation capability explicitly; do not silently discard eligible
objects or expose a hidden identity. A group with no eligible objects has
no marker. Do not display counts by default. Any future count must count
deduplicated eligible members only and be explicitly authorized.

Paint order inside that coarse cell is fixed:

1. Terrain is the bottom layer. Merge only authorized, known terrain; a
   dominant class is a presentation choice, not a claim that all terrain
   in the coarse cell is that class.
2. Eligible summarized objects and items sit above terrain. Hidden and
   undetected members cannot change the marker or its selection.
3. Authorized player-controlled actors are the top map-content layer. Draw
   each individually, including when several occupy the same coarse cell.
   Do not fold them into a party marker or other summary.

A campaign hex that the party has not explored, and for which no map has
been granted, is unknown. Unknown is fog grey, not a terrain class or a
summary. Do not infer contents from a neighbor, coarse parent or unloaded
object. Map grants disclose only their explicitly authorized area and fields;
they do not automatically reveal inhabitants, traps or current mutable
state. Exploration discloses what the knowledge owner actually recorded.
Known but not currently visible uses only permitted remembered information,
not a fresh live view. A map grant need not provide an object observation.
At a coarse level, retain the unknown part as grey and summarize only the
known, authorized part. Fog cannot disclose hidden room outlines, terrain,
object bounds or counts. Authorized player actors remain above the map
content; their visibility is subject to the actor and audience policy.

### Coarse groups spanning r11 chunks

A displayed r9 cell can overlap several r11 chunks, and those H3
resolutions are not exact geometric subdivisions. Treat the displayed
coarse cell as the intersection of its actual boundary with the accepted
ready chunk coverage, then apply audience and knowledge policy. Summarize
only eligible facts in that intersection, deduplicating identities across
chunks before selecting a representative. Do not fetch or infer the rest of
the r9 cell merely to complete the summary, and do not claim a partial
summary represents the entire r9 cell.

Within accepted coverage, known portions may show authorized terrain and
summaries; unknown portions remain fog grey. Outside accepted coverage is
unloaded, not known empty or fog. Clip terrain classes and extent
presentation to the authorized known portion of the accepted scope; a
summary marker must not suggest knowledge outside that portion. Player
actors remain individual and above those map-content layers where their
existing policy authorizes them.

When an adjacent chunk becomes ready, is evicted, or changes knowledge,
recompute affected summaries from a consistent accepted composition and
replace them atomically. No aggregate is actionable as an individual
object. An overlap cannot double-count or duplicate its representative, and
hidden members cannot influence its appearance. If consistent recomputation
is unavailable, keep only still-authorized accepted presentation marked
stale and surface the waiting or error state rather than mixing revisions.

### Worked examples for implementation

These are planned examples, not claims about existing behavior:

- **A furnished room at r14:** two authorized player-controlled actors,
  a table, and a chest use their existing tactical placements. A hidden trap
  is not serialized. Terrain is below the visible objects and both actors.
- **The same area at a designated coarser layer:** known terrain is summarized; an appropriate
  eligible placed object may represent the table/chest group. Both authorized
  player-controlled actors stay separate and above the summary. The
  representative is not a new game object or a target for the entire group.
- **Partially mapped coarse cell:** an authorized map reveals only part of
  the cell. The known part can show the map's permitted terrain; the remaining
  area is grey. The map alone does not disclose live actors, hidden traps or
  chest contents. A later exploration update reveals only newly known facts.
- **Boundary-crossing footprint:** a building intersects two coarse cells.
  It can contribute to each cell's presentation, but is one domain object
  and is deduplicated within each cell. Its anchor outside the scope does not
  exclude the part that intersects it.
- **Partially loaded r9 view:** one r9 cell intersects two r11 chunks, only
  one of which is ready. Summarize eligible contents within the ready chunk's
  known area; show its unexplored portion as grey and the other chunk as
  unloaded. When that chunk is accepted, recompute from both without
  duplicating a building that crosses their shared boundary.
- **Moving away or switching levels:** a successful replacement removes
  presentation no longer in scope. It does not delete the chest or stop a
  persistent effect. A failed request does not masquerade as an empty map.

## PL04 - Effects, perception, and action envelopes

- Keep all eight current effect adapter scopes: participant, actor, item,
  object, hazard, hex, room and zone. Their existing registry and
  `EffectInstanceService` remain the effect/lifecycle authority. An adapter
  scope does not itself prove a map location or independent geometry.
- Attached aura/influence inherits the host's context and only the host
  location/roles allowed by policy. It is not a second placed object.
  Detached zone geometry is one room-owned zone; effects reference it.
- Keep occupied, influence, anchor-only and attachment roles distinct.
  `EffectAreaTargetResolverService` remains on the authorized gameplay
  candidate path while callers migrate to shared complete geometry
  candidates. Do not copy its legacy payload coordinate aliases into the
  matrix or define a second area/effect engine.
- Gameplay and precise placement use the existing standard five-foot
  tactical grid and its owners, with r14 as the default H3 index reference.
  Do not implement separate skill, movement, target or effect rules for
  r9-r15. Display scope and loaded client entities do not limit the existing
  gameplay authority; an action resolves against its authoritative tactical
  data, not an aggregated overview marker.
- Explicitly positioned light sources have an owner-defined anchor and a
  separate supported influence extent. Room-wide lighting is associated
  with its actual room extent; unclassified generic entries do not acquire
  an invented anchor or range. An emitter
  can affect the requested scope when its anchor is outside it. Display the
  resulting eligible illumination, not an undisclosed emitter identity.
  Light, LOS, portals and effects do not cross runtime level contexts merely
  because H3 cells are nearby. Cross-level influence requires an explicit
  existing gameplay/connector rule and compatible level datum.
- Elevation remains local to its declared level frame. Unknown or
  incompatible vertical datum is not treated as equal elevation. H3 ring
  distance is never substituted for game distance or line of effect.

## PL05 - Owner and validation requirements

The existing domain owners stay authoritative: authorization/membership,
room and knowledge state, actors/participants, inventory, effects, room
objects/hazards, connectors and generated assets. The scope/policy core
consumes typed owner results. It does not own visibility rules, mutable
objects, effect outcomes, or generic knowledge facts.

P8.1 must migrate knowledge into a context- and audience-addressable form
under its existing owner, with monotonic knowledge revisions, explicit
legacy disposition, and no competing campaign-room versus context authority.
The six `dc_h3_*` tables remain derived geometry/binding/conversion only.
Audience-specific policy revisions are evaluated after authorization and
must not expose hidden global publication counters.

Focused acceptance cases for V08/V09:

- A nonmember is denied before geometry scans or aggregate construction;
  player/GM mode alone changes no permission.
- Empty visibility, unknown identity and undetected trap/hazard produce no
  live token and do not influence any returned aggregate.
- A remembered item/actor remains at its captured location and fields after
  the live object moves, changes or leaves scope; only a new observation
  changes that memory.
- Hidden objects, hidden connector links, undiscovered quest references and
  private fields do not affect counts, extents, centroids, labels or cache
  validators.
- Each family follows PL03 at all enabled resolutions; unsupported aggregate
  input is explicitly omitted/rejected rather than replaced by a fabricated
  point or success-shaped empty result.
- At each designated coarse layer, several authorized player-controlled
  actors sharing one cell remain individually visible above terrain and
  summaries.
- A mixed known/unknown coarse cell keeps its unknown portion grey; a map
  grant reveals only its permitted area and fields, never an undetected trap.
- An object whose footprint crosses a cell boundary participates in each
  intersected scope without duplicate counts within either cell. Removing
  a hidden object cannot alter any authorized summary.
- A skill, effect or LOS check uses standard tactical data while a coarse
  overview is displayed, including a valid target outside the rendered disk.
  No alternate-resolution gameplay rules are required.
- Eligible ground items and placed objects receive summaries at coarse
  resolutions, including when no landmark or quest marker is present.
- Effect expiry and audience changes invalidate authorized presentation
  without requiring a spatial geometry revision; unloaded client data never
  stops simulation or destroys knowledge.

These cases are acceptance requirements, not currently executed tests.
