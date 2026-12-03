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

The supported r9-r15 resolutions are display/index granularities inside one
explicit local level context, not world-map tiers. They do not change game
distance, perception, targeting, object truth, or access. Representation
below is applied only after PL01/PL02 filtering. Aggregation produces
presentation only and never a new persistent spatial object.

| Family | r14-r15 (tactical detail) | r12-r13 (local overview) | r9-r11 (broad local view) |
|---|---|---|---|
| O01 room cells/terrain | Eligible cell terrain, elevation and known features | Merge eligible terrain into area classes; omit hidden cell detail | Known terrain/region classes and boundaries only |
| O02 rooms/regions | Known room/region extents and labels | Region/room outlines and labels | Known named regions and coarse extent |
| O03 actors/participants/followers | Individual currently visible/detected actors; own party members subject to policy | Collapse own party to one non-counting party marker; omit hostiles | Same party marker; omit hostile identities and counts |
| O04 props/buildings/obstacles | Individual eligible objects with authorized fields | Eligible significant landmarks or grouped visual mass, no count | Named known landmarks/extents; omit small props |
| O05 items/containers/collectibles | Individual known ground items; carried/contained items are not map tokens | One known cache/quest marker without item count or contents | Omit unless a known public quest/landmark reference permits a label |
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
- Display scope and loaded client entities do not limit effect targeting,
  movement, visibility checks, or simulation. Existing tactical-area,
  LOS/LOE, target-filter, adapter-capability and expiry rules run against
  their complete authoritative candidates at every selected display
  resolution. Changing r9-r15 cannot change legal targets or check outcomes.
- Light sources have an anchor and a separate influence extent. An emitter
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
- Equivalent action/effect/LOS inputs produce the same result at r9 and r15,
  including a valid target outside the rendered/requested map disk.
- Effect expiry and audience changes invalidate authorized presentation
  without requiring a spatial geometry revision; unloaded client data never
  stops simulation or destroys knowledge.

These cases are acceptance requirements, not currently executed tests.
