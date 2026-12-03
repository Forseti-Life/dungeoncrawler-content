# H3 spatial mutation and invalidation contract

Updated: 2026-12-03. P2.4 specification complete; not implemented.

Depends on P1.2 and P2.1-P2.3 in the
[delivery plan](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md).
Uses the [identity](H3_SPATIAL_IDENTITY_CONTRACT.md),
[coordinate](H3_SPATIAL_COORDINATE_CONTRACT.md) and
[coverage](H3_SPATIAL_COVERAGE_CONTRACT.md) contracts. The
[audience/policy contract](H3_SPATIAL_POLICY_CONTRACT.md) resolves O11
knowledge audience and disclosure requirements.
Observed writers and indirect paths are in the
[mutation audit](H3_SPATIAL_MUTATION_AUDIT.md), especially A01-A07.

## Evidence that changes the publication design

- `H3ProjectionQueueService::enqueueHydrationJob`,
  `src/Service/H3ProjectionQueueService.php:40`, explicitly throws because
  asynchronous hydration is retired. `provisionLaunchSliceNow` at line 117
  invokes the existing worker-shaped implementation synchronously.
  However, `H3ProjectionHydrationQueueWorker::processItem`,
  `src/Plugin/QueueWorker/H3ProjectionHydrationQueueWorker.php:42`, remains
  registered with cron and delegates to that implementation. Disabled
  enqueue does not prove that no legacy job can execute or that the queue
  is empty. Its disposition is an explicit retirement requirement.
- `H3ProjectionLedgerService::areRoomsReady`,
  `src/Service/H3ProjectionLedgerService.php:173`, checks room/scope and two
  graph-version tokens. It does not certify actor/item/effect geometry,
  frame/index algorithm versions or inherited dependency closure.
- `GraphVersionService::resolveCampaignGraphVersion`,
  `src/Service/GraphVersionService.php:63`, hashes room/connection IDs and
  second-granularity `updated` values. It cannot certify every object
  mutation, and timestamps are not monotonic command revisions.
- `ActorCommandProcessor::execute`,
  `src/Service/Actor/ActorCommandProcessor.php:226`, already locks the actor,
  checks replay hashes, commits history/receipt and rolls back on failure.
  Prepared writes/creates at lines 64/82 do not yet define the reconciled
  spatial command. Preserve that authority rather than writing around it.
- `CampaignInitializationService::instantiatePublishedDungeonIntoCampaign`,
  `src/Service/CampaignInitializationService.php:553`, owns a projection
  transaction. `DungeonEditorService::publish`,
  `src/Service/DungeonEditorService.php:1719`, publishes connectors and
  sparse geometry together. Extend these boundaries rather than adding
  an after-save index repair.
- `InventoryManagementService::transferItemTransaction`,
  `src/Service/InventoryManagementService.php:954`, starts a transaction but
  creates a new `uniqid` per call. This is not a caller-stable replay key.
  `ContainerManagementService::destroyContainer`,
  `src/Service/ContainerManagementService.php:331`, directly manages its
  transaction/commit. Composition with a larger mutation needs explicit
  reconciliation, not an assumption that nested calls are atomic.
- `EffectInstanceService::listActiveTargetEffectInstances`,
  `src/Service/EffectInstanceService.php:307`, filters expiry by current
  wall time. Time can change eligibility without a database revision.
  `expireElapsedTargetEffects` at line 386 and turn/round advancement at
  line 409 are separate durable lifecycle mutations.
- `ObjectStateService`, `src/Service/ObjectStateService.php:18`, is a
  read gateway, not a universal mutation owner. The room materializer writes
  `dc_campaign_rooms.layout_data/contents_data` through
  `CanonicalRoomProjectionService::persistProjectedRoom`,
  `src/Service/Generation/CanonicalRoomProjectionService.php:101`.
  The hazard snapshot writer at
  `src/Controller/CampaignEntityController.php:668` currently persists a
  different payload lane. Neither observation establishes uniform runtime
  placed-object commands today.

These are source observations, not live-data or transaction fault-injection
results. The selected target below must be implemented and verified.

## M01 - Domain owners own facts; one core publishes derived membership

Keep the existing actor, item, effect, room/editor, connector, knowledge and
resource authorities. The spatial publication collaborator validates their
typed change sets, computes dependency closure and derives the matrix.
It does not accept arbitrary table writes, decide game rules, allocate
replacement actor IDs or become a second command authority.

Extend/extract the synchronous core currently behind
`H3ProjectionQueueService::provisionLaunchSliceNow`; every managed owner
uses the same prepare/validate/publish implementation. Reconcile source
publication and runtime instance projection under their explicit contexts.
Do not copy the existing canonical-room lookup/copy algorithm into another
service: C01-C07 replace its invalid frame/identity assumptions.

Extract the synchronous method's implementation into that core and retire
the async worker/cron registration under P8.1; any retained legacy async
entry must reject invocation explicitly. Inspect/disposition pending legacy
items during migration rather than draining them into new live state or
assuming none exist. `enqueueHydrationJob` remains disabled. No eventual-
consistency mode may commit new live placement and promise to fix its index
later.

## M02 - Selected owner routing covers O01-O12

The following is target ownership, not a claim that the current APIs already
enforce it. P8.1 names exact command schemas and removal slices.

- **O01/O02:** Room/DungeonEditorService owns source geometry, placements,
  ports and regions through its existing revisioned command/publication
  flow. CampaignInitializationService owns materialization, calling the
  canonical projector and runtime owners in one creation operation.
  Runtime room/level instance changes use the campaign room/dungeon owning
  aggregate, not edits to pinned library versions or composed snapshots.
  Each materialized `dc_campaign_rooms.room_id` is a persisted runtime-room
  UUID; `source_room_id` and source placement/version remain provenance.
  Bind every room to its level context and stable owner-assigned cell IDs;
  source room/placement keys are never runtime lookup keys.
- **O03:** CharacterManager/ActorCommandProcessor owns actor creation,
  placement, teleport, archive and other instance changes. Movement rule
  services prepare validated intent; participant adapters and followers
  delegate to the actor authority. Encounter storage owns participation,
  initiative and combat state, not an independently movable copy of an
  actor. Reconcile the frozen actor writer set and D22 overlay retirement.
- **O04/O07/O08:** Extend the existing RoomStateService command boundary
  for non-actor, non-inventory placed-object instance mutations. The campaign
  room's `contents_data` holds each such instance's binding, placement and
  mutable object/hazard state once; its `layout_data` holds room/cell geometry
  and room-owned geometric components. Relocation between rooms transfers
  that one live entry, preserving its birth identity, in one operation.
  Move the shared campaign-room persistence boundary out of the projector
  as needed so materialization and runtime commands use one owner path.
  Visual buckets and dungeon snapshots are projections, not extra homes.
  HazardService remains the rule evaluator; it prepares state changes rather
  than persisting a second hazard truth in `dungeon_data.entities`.
- **O05:** InventoryManagementService owns item location/quantity and
  transfers; ContainerManagementService delegates item relocation/retirement
  to that same owning mutation, rather than committing children separately.
  Actor carrying/equipment effects use their existing authorities in the
  same encompassing operation where atomicity is required. Room contents
  can reference a live item but cannot retain a second mutable item record.
- **O06:** ConnectorDefinitionService owns canonical/campaign endpoint and
  path bindings. Door/runtime state is committed through that connector
  boundary into its designated existing state store. Room transforms change
  endpoint geometry under the room operation's transaction. No controller
  or runtime-state overlay independently edits endpoint placement.
- **O09:** EffectInstanceService owns effect identity, activation, refresh,
  duration and retirement; EffectLifecycleService and existing target
  adapters invoke it. Attached influence references the host. A detached
  zone's independent geometry is one room-owned `zone` instance; the effect
  references it instead of owning another copy of that geometry. A zone
  adapter name alone does not materialize a zone.
- **O10:** Room-owned light/environment components use the room aggregate;
  effect-owned influence uses EffectInstanceService. An independently
  instanced light has one room-owned identity/geometry entry. Select its
  semantic owner at creation; do not write matching light geometry to both
  the room and effect record. P4.1 resolves unspecified light/zone shapes.
- **O11:** Existing room/runtime/quest/encounter and campaign membership/
  authorization owners commit their state. PL01 preserves current
  campaign-party-shared knowledge; it does not invent per-user sight.
  Extend the existing knowledge owner with explicit context/audience/
  subject identity, a monotonic knowledge revision and separate immutable
  remembered observations. Derived markers reference the subject or
  observation, never move it. A genuinely standalone marker uses the
  room-owned placed-instance boundary, not a quest-row coordinate alias.
  Knowledge remains separate from room gameplay flags and placed-object
  facts. `dc_h3_*` stores no knowledge authority or remembered live object.
- **O12:** GeneratedImageRepository owns resource persistence/promotion/
  archival. The room aggregate owns map attachment/alignment geometry;
  resource links/provenance do not become another room transform authority.
  Resource completion alone cannot reset placement. Release of a client's
  last reference does not delete the persisted image.

RoomRuntimeStateStore retains its designated room gameplay flags, not
shadow copies of actor facts or the placed-object state assigned above.
Split whole-payload synchronization into typed owner mutations; a composed
graph cannot overwrite facts from another lane.

CampaignLifecycleService already owns archive/unarchive and launch guards,
`src/Service/CampaignLifecycleService.php:26`. Extend that existing owner
with reconciled deletion rather than inventing another campaign lifecycle.
M10 describes the lifecycle-wide transaction requirements.

## M03 - Typed changes distinguish geometry, topology, state and knowledge

Each owner supplies a validated change description containing:

```text
operation/command identity + authenticated/system principal
owner identity + expected owner revision + source pins where applicable
old/new location kind, cell/host/context binding and geometry-role changes
old/new lifecycle eligibility, topology or resource/knowledge changes
affected dependency references and pinned frame/index algorithm versions
```

Only the owner derives old values from locked rows. Caller-supplied "old H3",
changed-field declarations or a request's `json_fields` list are not proof.
The shared core compares canonical before/after managed facts and verifies
the owner's declared impact class. Unknown managed fields fail explicitly.

Classify changes as geometry/binding, topology, lifecycle/influence,
presentation/gameplay state, resource attachment, or knowledge/authorization;
one command may have several classes. A portrait/name/HP change ordinarily
does not rebuild occupied cells, but can invalidate a projected payload,
aggregation or targeting. Changing a door's passability can change LOS/
influence and graph traversal even when its endpoints do not move.
Changing only a label never authorizes skipping the owner's revision.

No-change commands preserve placement/index/context revisions and record
the existing owner's no-change receipt semantics. A successful command is
not proof that geometry changed; count real canonical differences.

## M04 - Revisions identify facts and complete publication, not wall time

Keep distinct logical stamps:

1. `owner_revision`: the existing aggregate revision, or a revision added
   under that owner where none exists. Preserve actor `version`/history.
2. `placement_revision`: the owner's last geometry/binding revision, plus
   referenced host/room/frame dependency versions as applicable. A state-only
   owner edit need not rebuild unchanged membership. Do not equate every
   current owner revision with the last geometry revision.
3. `context_publication_sequence`: a monotonic commit sequence for each C02
   context. Bump it for a committed change affecting its spatial query,
   topology, eligible influence or projected data. It certifies the complete
   corresponding publication, not an independent copy of placement facts.
4. Frame, coverage algorithm, supported-resolution manifest, policy/
   authorization and knowledge revisions remain explicitly identified.
   Knowledge revisions belong to their audience owner, not public aggregates.
   PL01 requires context/audience-addressable knowledge; P8.1 must migrate
   existing campaign-room keys and explicitly dispose of ambiguous records
   before scope API activation.

Store publication/readiness metadata by reconciling the existing ledger/
projection foundation under [MX02](H3_PLACEMENT_MATRIX_CONTRACT.md).
The matrix selects six normalized derived tables and MX05's consistent
snapshot; P8.1 verifies actual storage/API support before implementation. Reuse
owner history/receipts rather than inventing a global actor/spatial journal.
Rebuilds retain geometry identity and use a new index-generation stamp only
when the algorithm/materialization changes; they do not simulate movement.
Full publication/dependency counters are server-internal. P4.1/P5.1 must
derive audience-safe wire freshness/notifications from authorized output;
exposing a global counter's changes can leak otherwise hidden activity.

Graph hashes remain topology/provenance metadata, not certification for
items/actors/effects. `updated` timestamps cannot serve as uniqueness,
compare-and-swap or cache invalidation authority. In particular,
`RoomStateService::setState`,
`src/Service/RoomStateService.php:196`, currently uses `updated` as its
expected version; migrate that managed state boundary to an owner revision
with explicit protocol/version changes, not a silent token reinterpretation.

Unrelated state edits may follow their existing command semantics; do not
globally change actor identity/narrative patch rebasing. New spatial intents
must validate the specific owner/geometry/context revisions they depend on.
A stale placement intent returns an explicit conflict, not an automatic
coordinate rebase, H3 lookup repair or hidden retry against changed facts.

## M05 - One bounded synchronous publication transaction

One logical atomic command has one outer database transaction on the same
connection for all participating owners, memberships, readiness and receipt.
The command entry owner coordinates existing collaborators; the spatial
core cannot commit an owner's facts on its own.

Sequence (the outer transaction object returned by Drupal is retained in the
owning command's local scope through its explicit commit/rollback; dropping
the handle early can end the transaction):

1. Validate/authenticate the typed command and its supported operation/
   frame/resolution requirements. Pure geometry preparation may run before
   locking only against a captured revision set that is revalidated below.
2. Acquire campaign lifecycle fences first, then context publication rows,
   then participating aggregate rows in deterministic structured-key order.
   Cross-context moves lock both old and new contexts; nested item operations
   lock all affected ownership roots. New context creation is serialized by
   its existing parent/lifecycle row and unique key.
3. Re-read all owners/host edges and required policy/dependency revisions.
   Recheck permissions and idempotent command identity under the locks.
   Re-enumerate dependency closure to detect concurrent attachment/transfer.
   Reject stale, cyclic, missing or cross-campaign bindings.
4. Compute the validated owner candidates and complete changed-role
   memberships using C/G contracts. Check native capability, geometry,
   descendant, allocation and transaction budgets before publishing writes.
5. In that transaction, write owner facts/revisions, participation/reference
   rebindings, new memberships/extent entries, obsolete-membership removal,
   context publication sequences, and exact readiness certification.
   Record the existing owner's receipt/history with matching results.
6. Verify affected-row/CAS counts, reference/quantity invariants and matching
   manifest revisions. Commit the outer transaction, then return success.
   Inner actor/editor/container helpers may not independently commit or
   announce external success before this boundary.

P8.1 must reconcile lock order with the actor processor's current actor-first
lock and verify actual Drupal transaction/nested-savepoint behavior. Simply
wrapping the current direct-commit container method is not acceptance.
The plan does not assert transaction isolation guarantees from code shape.

On any validation/native/storage/invariant error, roll back every managed
change in this atomic unit and propagate the failure with producer, owner,
context, command and revision details. Rollback-and-rethrow is not
swallow-and-log. Never mark partial rooms/roles as the completed command.

No live asynchronous staging path is introduced. If a valid operation
exceeds agreed synchronous budgets, return an explicit budget failure
without changing live facts. Existing authoring drafts can prepare work
before publication, but cannot expose a half-published runtime instance.
An explicitly partitioned bulk operation has individually identified atomic
commands and honest per-command results; never split an atomic request
silently or describe partial completion as complete.

## M06 - Dependency closure includes inherited and environmental changes

The publication core resolves dependencies from owning references under
M05's locks. It cannot trust only the directly edited object or client scope.
Update/remove every affected active membership across the supported
resolutions, including G06's extent-backed representation.

- Room/level transform or frame change: cells, member objects, actors on
  those cells, port/path endpoints, room-scoped objects, attached assets and
  host-dependent light/effects. Validate explicit external connector ends
  without recursively loading another level.
- Object/actor/item movement, facing, size or footprint: its occupied/
  rendering support and attached influence; recursively inherited contained
  descendants retain their direct host edges and stable identities.
- Attach/detach/transfer/split: old and new hosts, ownership roots, spatial
  contexts, quantity/lineage, target references and dependent influence.
  Full transfer retains identity; partial transfer allocates one destination
  identity through the item owner and replay receipt.
- Container destruction: move direct children to an explicit destination
  and precision, preserve nested parent edges, then retire the host.
  Publish effective descendant location changes together; room-only spill
  does not invent an exact anchor.
- Terrain, obstacle, door or light state: invalidate affected LOS, navigation,
  trigger/lighting and derived influence through existing rule services.
  A stationary emitter can have changed influence when an obstacle changes.
  A radius/bounds limit is valid only when proven by that rule's dependency
  contract; otherwise recompute all relevant dependencies in the context
  or reject the operation's budget, not skip distant dependents.
- Retirement/removal: remove its active roles and invalidate referencing
  effects, markers, attachments and gameplay targets according to their
  existing lifecycle rules. Hidden/disabled/defeated does not imply deletion.
  Effect sources disappearing do not automatically end detached effects;
  their declared lifecycle decides.

The index may share host/geometry conversion rows, but must publish a
complete matching dependency manifest. It cannot retain stale child rows
and quietly drop them as a substitute for complete publication.
Dependency references are derived/index metadata, never a new source of
actor ownership, room containment or effect rules.

## M07 - Replays, concurrent changes and crashes have explicit outcomes

Reuse actor command receipts, editor command logs/publication replay and
campaign initialization operation identities. Extend the item/effect/room/
connector/lifecycle owners with durable caller-stable command receipts where
missing. Such receipts belong to those domain operations; do not store actor
receipts in a second spatial command store.

Bind a receipt key to the principal/authority, target namespace and canonical
intent hash. Same key/same intent returns the committed result and generated
IDs without reapplying quantities, effects or epoch increments. Reusing the
key for another target, quantity, host, geometry or expected intent is an
explicit conflict. Recheck access before exposing a receipt.

Before commit, any process death/failure leaves no committed owner/index
change. After commit but before the response, a retry returns the original
committed receipt. A rolled-back attempt has no success receipt; a fresh
explicit attempt may retry the same uncommitted intent under owner policy,
but no automatic conflict/deadlock retry is authorized here.

Concurrent move versus pickup, host movement versus transfer, room reflow
versus actor movement, effect refresh versus expiry and campaign deletion
versus materialization must serialize or reject one stale intent. Locks and
CAS cover the full read/dependency set, not just the final object's row.
Do not rely on a process-local lock, TTL lease, cache eviction, event delivery
or wall-clock timestamp for durable transaction correctness.

After-commit cache invalidation/publication notifications are hints, not the
only freshness mechanism. Cache keys and scope reads validate authoritative
revision tuples; a missed notification cannot authorize a stale action.
Use existing logging/event mechanisms for diagnostics. A notification
failure cannot falsely claim the already committed command rolled back;
its replay still reports the committed result.

External generation/file work is not a database transaction participant.
Prepare and validate the completed pinned resource before binding it;
publish its attachment/alignment and revision under M05. Do not generate
images or make external calls while holding publication locks. A failed
binding does not authorize deleting a shared blob; the existing resource
owner handles unlinked-resource lifecycle independently.

## M08 - Generic writes and apparent reads cannot bypass owners

For managed tables/JSON aggregates, generic GM/admin insert/upsert/delete or
whole-row replacement is rejected before mutation. Named GM tools translate
supported intent to typed owner commands, preserving agent plain-language
responses. A payload containing both managed and ordinary fields cannot
apply the ordinary fields and then reject the rest.

Generic updates are permitted only for an explicitly classified non-managed
field set, after canonical before/after validation through that owner.
Unknown fields and opaque/nested managed JSON are rejected. Table prefixes,
SQL column existence, query allowlists, `json_fields`, caller labels and
administrative permission do not waive this rule.

Concrete ingress includes `GmToolExecutionService::applyCampaignTablePatch`,
`src/Service/GmToolExecutionService.php:791`, and
`DungeonCrawlerTableRowEditForm::submitForm`,
`src/Form/DungeonCrawlerTableRowEditForm.php:210`.
P8.1 must classify all twelve GM caller families from audit A05.

Imports route source geometry/definitions through editor/definition commands
and publication, or reject unsupported managed targets. Directory/table-map
ingress cannot directly replace live campaign facts. Source publication does
not mutate pinned instances; an explicit upgrade/reflow command is required.
Imports/hooks do not get a parallel index writer or implicit read-time repair.

Move current read-triggered seeding/materialization and sparse copying to
explicit launch/creation/expansion commands. Those commands can be invoked
by the existing coordinator at the mutation boundary, but a normal scope
read never writes owners, supplies missing positions or provisions indexes.
An unready context yields an explicit readiness failure, not an empty
successful scope or an asynchronous repair request.

Snapshot helpers must reject managed placement/ownership changes and use
owner-revision/CAS rules for their permitted state. Composed room/entity/
connection JSON cannot restore old placement after a concurrent command.
Keep `DungeonPayloadStatePersistenceService` projection-only normalization;
retire direct geometry/hazard-bearing snapshot persistence after migrating
its facts to M02's owners. No new mutation provider is added to the read-only
ObjectStateService registry.

## M09 - Readiness, scope and time must identify the same evaluated state

Extend the existing ledger's certification with C02 level context, owner/
placement dependency manifest, context publication sequence, frame/coverage
algorithm versions and complete supported-resolution/geometry-role coverage.
`launch_slice` or graph hashes alone cannot certify everything requested.
An `already_ready` fast path compares this complete identity and supports
expiry/activity evaluation; it cannot bypass a changed actor/host/frame.

A scope uses a bounded consistent database snapshot of owners, active
membership/extent entries and readiness metadata, plus its policy/knowledge
revision set. P3.1/P5.1 specify the supported isolation/read protocol and
linearization boundary; P8.1 verifies it against the deployed storage engine.
A current object with missing/mismatched required membership is a contract
failure, not an object to silently omit. Unpublished/stale generations are
never queried as current. Derived-index rebuilds are explicit owner/
maintenance operations using the same publication core, not normal reads.

Evaluate absolute-time expiry through the existing effect owner at one
captured authoritative evaluation time per scope/action. Include that time
and the earliest relevant expiry boundary in server-side snapshot/cache validity.
At `expires<=evaluation_time`, influence is inactive even if maintenance has
not yet persisted `is_active=0`. Never refresh cache freshness solely from
database revisions when wall time can change the answer.
Hidden effect expiry/deadlines are not public scope fields or client refresh
hints; P4.1/P5.1 must keep wire validity metadata audience-safe as well.

It is safe for an expired effect's geometric candidate to remain a
conservative superset until its owner performs retirement; exact temporal
filtering is mandatory and it is not serialized as active influence.
Explicit expiry/trigger/duration writes still use M05, update active-role
publication and cannot silently leave cached active effect projections.
Combat event/turn identity, not display resolution or repeated reads,
governs round/turn decrements. A duration event replay decrements once.
Do not invent conversion between wall time and game rounds.

Knowledge/revocation changes invalidate the appropriate audience epochs/
projections without updating physical placement or leaking changed hidden
counts. P4/P5 owns authorized field sets and action envelopes; this contract
ensures its mutations are not invisible to freshness checks.

## M10 - Archive and delete fence the namespace without erasing by unload

CampaignLifecycleService's existing archive/launch authority remains the
gate. Archive changes eligibility/authorization epochs, not object position;
unarchive must certify supported canonical authority and current projection
versions before launch. No implicit upgrade of a legacy archived campaign.

Reconcile controller, form and bulk campaign deletion into that existing
lifecycle owner. Concrete duplicate entry points include
`CampaignController::permanentlyDeleteCampaignById`,
`src/Controller/CampaignController.php:1848`, and
`CampaignDeleteForm::submitForm`,
`src/Form/CampaignDeleteForm.php:139`.

All mutation/publication entry points acquire/recheck the campaign lifecycle
fence, so deletion cannot race a late owner write or resurrect memberships.
Delete the namespace's cell/extent memberships, dependency manifests,
readiness/status, runtime state and owned records in the same declared atomic
unit. Required managed stores cannot be silently skipped as optional tables.
If cleanup exceeds its bounded transaction, fail unchanged; staged deletion
would require an explicit future contract, not an invented background queue.

PC preservation uses the actor authority and existing explicit campaign-to-
library transition policy. Remove campaign placement/host/participation and
index bindings; do not leave a preserved actor indexed in a deleted campaign
or treat preservation as ordinary cross-campaign movement. Reference/asset
cleanup cannot delete shared library definitions or image resources.
Preserve the roster outcome while satisfying I01/I03's explicit destination
identity/binding and lineage rules; ambiguity blocks deletion rather than
silently rebinding a live campaign reference into the library namespace.

A minimal authenticated deletion receipt must survive outside the removed
live namespace under the lifecycle owner, so response loss/retry cannot
re-run preservation or resurrect the campaign. P8.1 specifies its physical
retention/cleanup mechanism alongside other owner receipts; it is not a
remaining searchable spatial namespace or a global identity alias.
Pure client unloading never invokes these mutations.

## Terminal edit requirements

- **MU-E01:** Add typed managed-change/owner adapters and revision metadata
  to the existing synchronous publication core/ledger. Move/reconcile the
  old room-copy implementation and synchronous worker-shaped caller; keep
  async enqueue disabled, retire the registered cron worker and disposition
  pending legacy items. Specify the exact manifest schema in P3.1, not a
  parallel queue.
- **MU-E02:** Extend campaign room/runtime commands through RoomStateService;
  make canonical materialization use that one persistence boundary. Assign
  placed-object/hazard/light/zone facts as M02 specifies, preserve source
  pins and retire duplicated mutable instance entries/snapshot writes.
- **MU-E03:** Route actor movement/materialization, followers, forced effect
  movement and participation replacement through CharacterManager's typed
  authority. Preserve actor receipt/history semantics and I04 references;
  reconcile actor-first locking, prepared columns and overlay retirement.
  Remove registered old writers only in their actual migration slices.
- **MU-E04:** Compose InventoryManagementService and ContainerManagementService
  under one outer transfer/spill command. Add caller-stable replay identity,
  campaign-bound predicates and full host/dependency locking. Preserve stack
  conservation/lineage; no inner direct commit or source/destination aliases.
- **MU-E05:** Integrate connector state/endpoint, room reflow, terrain/LOS
  influence, effect refresh/expiry/duration and resource attachment owners.
  Publish complete dependency closure, role removals and representation
  changes; time-aware effect eligibility stays in the existing effect core.
- **MU-E06:** Route/reject all A01-A07 generic/import/hook/snapshot paths;
  make normal scope reads write-free. Update GM/admin tools and existing
  coordinator launch/expansion callers without a new bulk-placement UI.
- **MU-E07:** Add authoritative revision/CAS and cache identity at the
  designated state/knowledge/resource owners. Preserve separate owner,
  placement, publication, policy/knowledge and temporal validity; reconcile
  `GraphVersionService`/timestamp assumptions without making it an object
  authority. P5.1 defines wire compatibility and scope isolation.
- **MU-E08:** Extend CampaignLifecycleService for unified bounded deletion,
  namespace fencing, actor preservation and surviving lifecycle receipts.
  Reconcile form/controller/bulk callers and required-store cleanup.
- **MU-E09:** Add isolated fault/concurrency/replay tests at these owner
  transaction seams; verify actual database locking/savepoint behavior,
  receipts, readiness and candidate completeness, not just successful writes.
  Production mutations/full regression are not authorized by this document.

## V07/V17 acceptance scenarios

These original cases specify required functional evidence. No new runtime
implementation, concurrency test or fault injection was executed here.

1. Actor moves with a carried nested container, equipped light and attached
   aura. All changed effective extents publish together; IDs/direct host
   edges survive and no carried item becomes a duplicate ground object.
2. Force movement through the participant effect adapter updates the one
   actor placement and matching participant reference/projection. Initiative
   reorder/delete-reinsert does not create another actor membership.
3. Room reflow races an actor move. One commits against matching dependency
   revisions; the other conflicts or is explicitly reissued, never double-
   transforms coordinates or restores an old snapshot.
4. Door/terrain changes alter stationary light/LOS impact. Relevant influence
   and navigation invalidate without pretending emitter anchors moved.
5. A cross-context teleport removes old memberships and publishes new
   memberships/host influence in one commit; a reader cannot observe neither
   or both as the current complete placement in the same snapshot.
6. Full transfer retains identity; split allocates one new destination
   instance. Response loss and retry preserve quantities, IDs, lineage and
   context publication sequences exactly once.
7. Container destruction relocates direct children, keeps nested edges,
   retains room-only precision and retires the host. A failure at any child/
   effect/index/receipt step leaves the original owner/quantity graph intact.
8. Concurrent pickup/transfer/host movement serializes or conflicts without
   cross-campaign changes, orphan hosts, cycles or lost descendants.
9. Refresh versus expiry uses existing effect semantics and stable identity;
   repeating a turn-duration event cannot decrement twice.
10. Advance a fixed scope evaluation clock past effect expiry without a
    database write. Cached active influence is no longer valid; ordinary
    scope reads perform no expiry write or gameplay duration decrement.
11. Change a portrait/name/state flag: payload revisions invalidate where
    relevant, unchanged occupied coverage is reused, and no-change command
    replay does not fake movement or advance publication repeatedly.
12. Inject failures after owner write, after one membership role, during
    extent replacement, before readiness and before receipt.
    No partial atomic unit is committed or reported ready.
13. Kill the worker-shaped synchronous operation before/after outer commit;
    respectively observe rollback/no success receipt or replay of exactly
    one committed result. An inner container commit cannot escape rollback.
14. Apply GM/admin insert/delete and nested/mixed JSON patches to managed
    data: they route to typed commands or fail before any mutation, including
    "ordinary" fields in a rejected mixed payload. Cover all twelve GM tool
    families, not only character tools.
15. Import/publish a new definition or replay publication: pinned live
    instances do not change; an explicit supported instance upgrade uses
    its owner, dependency closure and matching projection publication.
16. Call normal scope/ObjectState reads on an unready or inconsistent
    context: explicit failure and zero managed writes, not a successful empty
    scope, first-cell repair or queued hydration. Retired async worker
    invocation cannot write new state; pending legacy items have a recorded
    migration disposition, not an assumed empty queue.
17. Change actor/host/frame/algorithm while graph hashes stay unchanged:
    `already_ready` and cache identities do not incorrectly accept old
    coverage. Two changes in one wall-clock second remain distinguishable.
18. Miss/delay an after-commit cache notification: revision validation rejects
    stale action/cached membership. No second placement authority is consulted
    and no committed command is falsely reported rolled back. Public tokens/
    refresh hints do not reveal private publication counters or hidden expiry.
19. Delete/archive races materialization/movement. Lifecycle fencing prevents
    late publication; deletion retry does not repeat PC preservation. Shared
    assets survive, required namespace entries do not, and legacy archived
    campaigns cannot regain runtime access through an index rebuild.
20. A large operation exceeds its preflight budget or loses required native
    capability. No owner/index change occurs; explicit partitioning has
    honest per-command outcomes and never truncates the dependency closure.

## Downstream gates

P2.4 completes owner routing, publication and invalidation decisions only.
P3.1 has selected physical matrix/manifest storage, budgets, native ABI
provenance and the certified-envelope proof in MX01-MX06/N01-N05.
Experimental fill is not a completeness dependency. P8.1 depends on that selection
as well as P2 to name executable schema/writer/caller retirement slices.
P4.1 independently resolves per-family visibility and gameplay policy.
No runtime edits, dependency installs, migration or deployment were performed.
