# H3 spatial mutation and invalidation audit

Observed: 2026-12-03. Status: P1.2 discovery complete for this source snapshot.
Implementation and migration obligations below are not completed work.

Tracker: [delivery plan](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md).
Families: [O01-O12 register](H3_SPATIAL_OBJECT_REGISTER.md).
P2.4 now specifies target owner routing and invalidation in
[the mutation contract](H3_SPATIAL_MUTATION_CONTRACT.md), M01-M10.
The source observations below are retained; they are not claims that those
target owners or transactions are already reconciled.

## Evidence and limits

A first read-only PHP-token scan inspected 811 non-test source files, finding 289
literal write sites in 72 files across 30 selected stores. It recognized
insert/update/delete/merge/upsert/truncate calls with literal first arguments.
It did not infer receivers or resolve constants, dynamic tables, raw SQL,
embedded JSON mutations or indirect calls. These counts describe the observed
dirty worktree, not a complete or current production writer catalogue.

The existing actor scanner was also run, without modifying its authority
register:

```bash
php tools/actor-authority/inventory.php --findings
```

It scanned 1,222 files including tests. Filtering out `tests/` yielded 365
write candidates in 121 files: 183 literal, 57 dynamic-table, 3 raw-SQL,
1 dynamic-SQL and 121 generic mutation-entry findings. Many generic calls
are filesystem/cache/domain operations. This is a different scope from the
289-site scan: do not sum them or treat the actor register's reviewed
111-file/324-site snapshot as the current worktree inventory.

Session scan files are working evidence, not durable dependencies of the
plan. The source anchors and downstream obligations below are the durable
audit record. P1.2 closure must retain exact dispositions, not just totals.

The closure refresh expanded the selected stores from 30 to 37, adding actor/
campaign runtime overlays, encounter instances/templates, room templates,
connector snapshots and storyline versions. It inspected 813 non-test files
and found 295 literal sites in 75 files. The six added literal sites are the
two room-template seed writes and the actor overlay, campaign state,
encounter-template and encounter-status writes. Other observed line changes
were unrelated concurrent edits; the checkout is shared, not a frozen build.
The exact literal-site snapshot is retained in the appendix below.

Closure means every identified producer class is classified or assigned a
specific downstream contract/migration owner with validation. It does not
prove that a literal scan discovers every future writer, validate live rows,
or approve adding a new actor writer. Generic target sets are deliberately
treated as open-ended managed writes, not as evidence of absent producers.

## Confirmed producer and lifecycle boundaries

### Publication, room materialization and H3 projection: O01/O02/O04/O07/O08/O10

- `src/Service/DungeonEditorService.php:1949`,
  `rebuildSparseH3Mappings`: transforms geometry then recomputes H3 and
  replaces sparse rows. The stored room key is the source room; placement
  identity is metadata. P2.1/P2.2 must decide the instance namespace.
- `src/Service/Generation/CanonicalRoomProjectionService.php:371`,
  `withAuthoritativeH3RoomHexes`: room-key lookup without a dungeon filter.
  At `src/Service/Generation/CanonicalRoomProjectionService.php:430`,
  transformed q/r retain source H3 instead. Reconcile these two meanings
  before deriving multi-resolution memberships (P2.2, V04).
- Sparse anchor/cell writes were found in five owning paths:
  `src/Controller/HexMapController.php:4056`,
  `src/Service/CampaignInitializationService.php:2415`,
  `src/Service/DungeonEditorService.php:1955`,
  `src/Service/Generation/CanonicalRoomProjectionService.php:286`,
  `src/Service/H3ProjectionQueueService.php:363`.
  Existing synchronous provisioning/ledger ownership must be reconciled,
  not duplicated. `enqueueHydrationJob` is disabled; see M01 and F25.
- Campaign-room writes also occur in
  `src/Controller/HexMapController.php:4732` (`loadRoomContentsData`),
  `src/Controller/RoomGeneratorController.php:345` (`regenerateRoom`),
  `src/Service/Generation/CanonicalRoomProjectionService.php:132`,
  `src/Service/MapGeneratorService.php:1416`, and
  `src/Service/StorylineCampaignAttachmentService.php:1628`.
  An apparent read can materialize content. P2.4/P8.1 must account for
  hydration, regeneration and gateway overlays, not only editor saves.
- The 23 literal campaign-dungeon writes include snapshots, state updates
  and generation. A write to a geometry-bearing JSON column is a candidate,
  not proof the placement changed. For example,
  `src/Service/DungeonPayloadStatePersistenceService.php:35`
  (`mutateByRowId`) normalizes runtime state; classify its callers by fields.

### Actors and encounter participants: O03

- The literal scan found 79 campaign-character and 21 participant writes.
  The actor-specific scan additionally reports raw SQL; its authority
  boundary remains authoritative. No new actor writers are authorized here.
- `src/Service/CharacterStateService.php:1800` computes position/H3 and
  updates runtime/library state. Movement integration must preserve the
  existing actor command facade, not attach a second index writer beside it.
- `src/Service/Actor/ActorCommandProcessor.php:64` and
  `src/Service/Actor/ActorCommandProcessor.php:82` declare prepared write/
  create fields including some room/q/r fields but not `position_h3`.
  P2.4/P8.1 must reconcile movement/H3 revisions with this frozen authority.
- `src/Service/CombatEncounterStore.php:163`, `saveParticipants`, deletes
  and reinserts rows. Participant database IDs are not durable map object
  IDs. P2.1 must specify actor/entity plus encounter references.
- `src/Service/ParticipantEffectTargetAdapter.php:160` forces movement via
  participant q/r updates. P2.4/V17 must include effect-driven movement and
  synchronization with the authoritative actor placement.

### Inventory, ground placement and contained objects: O04/O05

- There are 22 literal campaign-item write candidates. Principal owners are
  `InventoryManagementService`, `ContainerManagementService`, quest
  materialization, initialization, room seeding and item-effect adaptation.
- `src/Service/InventoryManagementService.php:2575`,
  `applyTransferMutation`: a full transfer keeps identity; a partial transfer
  decrements the source and creates another instance. Room destinations
  need not contain an exact tactical anchor. P2.1/V03 must distinguish
  ownership, identity and placement precision.
- `src/Service/ContainerManagementService.php:331`, `destroyContainer`,
  relocates children then deletes the host. P2.4/V17 must invalidate
  inherited descendant placement, not only the container's own membership.
- `src/Controller/HexMapController.php:4979` seeds item instances while
  loading room contents. `src/Service/QuestTrackerService.php:465` and
  `src/Service/ExplorationPhaseHandler.php:3311` materialize/transfer quest
  collectibles. These use the same eventual placement authority; quest
  references do not imply an additional visible marker or exact point.

### Connectors, effects, knowledge and assets: O06/O09/O10/O11/O12

- Five campaign and seven canonical connector literal writes were found;
  room ports and dungeon port links also live in aggregate JSON. Separate
  endpoint geometry/transform invalidation from open/locked/secret state
  and navigation eligibility (P2.3/P2.4/P4.1).
- All 11 literal `dc_effect_instances` writes are in
  `src/Service/EffectInstanceService.php:140` and its lifecycle methods.
  Expiry/duration changes affect derived visibility and active membership.
  Host-attached versus independent geometry still requires P2.3/P4.1.
- `src/Service/ActiveEffectStoreService.php` projects character impacts into
  `dc_active_effects`; this is not automatically a second placed effect.
  Conditions likewise change gameplay/presentation rather than inherently
  creating a point object.
- Versioned room state, runtime room state and connection state have
  separate stores (O11). Knowledge invalidation is viewer/policy work,
  not permission to move or delete the underlying spatial object.
- `src/Service/GeneratedImageRepository.php:111`,
  `src/Service/GeneratedImageRepository.php:184` and
  `src/Service/GeneratedImageRepository.php:430` persist images and links.
  Its dynamic-looking deletes at
  `src/Service/GeneratedImageRepository.php:413` and
  `src/Service/GeneratedImageRepository.php:497` use the filesystem receiver,
  not arbitrary database tables. Asset/link revisions still affect O12
  client resources and source-map eligibility (P6.1/P6.2).
- `dungeoncrawler_content.install:2497` and
  `dungeoncrawler_content.install:3587` define location payload/registry
  records without dedicated tactical coordinates. A location reference is
  not independently placeable until its geometry authority is resolved.

## Generic paths: explicit reconciliation obligations

- `src/Form/DungeonCrawlerTableRowEditForm.php:210` (`submitForm`) updates a
  selected table; `src/Form/DungeonCrawlerTableRowEditForm.php:307` permits
  module-prefixed names. P2.4 must route managed spatial edits through the
  owner or reject them. Prefix permission is not index consistency.
- `src/Service/GmToolExecutionService.php:770`,
  `applyCampaignTablePatch`, performs dynamic insert/merge/update/delete.
  P2.4 must cover each typed tool caller and changed field. Its query
  allowlist is not a mutation or invalidation contract.
- `src/Service/TemplateImportService.php:465` merges dynamic template tables;
  `src/Service/TemplateImportService.php:555` and
  `src/Service/TemplateImportService.php:571` replace canonical data;
  `src/Service/TemplateImportService.php:921` rebuilds objective references.
  A04 classifies the open-ended table ingress and callers; P2.4 must distinguish
  definition/reference changes from instantiated placement invalidation.
- `src/Controller/CampaignController.php:1934` and
  `src/Form/CampaignDeleteForm.php:226` delete campaign-scoped tables.
  P2.4/P8.1 must include complete index-namespace cleanup and retry behavior.
- `src/Service/RoomLibraryService.php:24` uses
  `dungeoncrawler_content_room_templates` through a constant, including
  writes at `src/Service/RoomLibraryService.php:138` and
  `src/Service/RoomLibraryService.php:471`. These were outside the literal
  scan. A01 classifies the observed consumers and the P8.1 retirement gate.
- `src/Service/DungeonConnectorSnapshotStorage.php:12` and
  `src/Service/DungeonConnectorSnapshotStorage.php:28` persist immutable
  versioned connector snapshots. A02 traces replay/materialization;
  a published snapshot is not itself a new live connector instance.

## Reviewed false positives and non-placement boundaries

- `src/Service/CampaignMembershipService.php:144` and
  `src/Service/CampaignMembershipService.php:169` call a domain `insert`
  method; the database writes manage membership/default actor binding,
  not physical position. Retain authorization invalidation in P5/P6.
- `src/Service/StateManager.php:446` deletes a cache entry, not a table.
  Actual participant/condition restoration elsewhere in that class remains
  a gameplay mutation candidate; do not exclude the whole service.
- `src/Service/StorylinePublicationStorage.php:12` and
  `src/Service/StorylinePublicationStorage.php:33` store content-addressed
  definitions, not an independently placed map object. Downstream campaign
  materialization is still in scope.
- `src/Service/GmReferenceService.php:85` edits reference content, not a
  placement row. Reference-derived markers must resolve existing identities.
- `src/Service/VertexImageGenerationService.php:336` updates prompt-cache
  status via a dynamic table helper; do not treat it as actor movement.
  Successful generated asset persistence is accounted for under O12.
- `src/Service/EditorGm/EditorWarningReview.php:65` and
  `src/Service/EditorGm/StorylineGmWorkService.php:183` delete key/value review
  decisions and job bookkeeping. These are not geometry deletions. The
  latter's actual draft-edit dispatch is classified in A03.
- `src/Controller/GmRunningGuideController.php:111` delegates a reference
  upsert to `GmReferenceService`, not to a positioned object writer.
  `src/Service/DeityService.php:579` calls its domain upsert for seed catalog
  definitions, not campaign actor movement.
- `src/Service/FactionGenerationService.php:283` delegates institution
  manifest persistence to `InstitutionLibraryService`.
  `src/Service/InstitutionLibraryService.php:136` likewise calls a domain
  upsert; `src/Service/InstitutionReviewDecisionService.php:78` stores a
  review decision. These do not independently place a faction/institution
  on the map. Any instantiated location still requires a placement owner.
- `src/Service/NpcSheetGenerationService.php:710` defines the dynamic
  registry table map used by its insert/merge loop. Those calls write
  definition registries; its separate campaign-character update at
  `src/Service/NpcSheetGenerationService.php:651` remains an O03
  presentation/gameplay-state candidate, not an excluded whole service.
- `src/Service/ModuleConversion/NodeLevelDbPackReader.php:61` calls its
  `truncate` text helper to bound error output, not a SQL truncate.
- `src/Service/CanonicalPublicationReplayTrait.php:73` completes a draft's
  published status/reference. Publication geometry and replay materialization
  must be traced at their owning services rather than counting this status
  update as another placement core.

## Closed indirect traces and their dispositions

### A01 - Room templates are definitions, not another runtime placement store

`src/Service/ContentSeederService.php:239` and
`src/Service/ContentSeederService.php:243` replace/insert room-template
definitions. `RoomLibraryService` additionally writes through `static::TABLE`
at `src/Service/RoomLibraryService.php:138`,
`src/Service/RoomLibraryService.php:448`,
`src/Service/RoomLibraryService.php:471` and
`src/Service/RoomLibraryService.php:491`.
Its `instantiateTemplate` at `src/Service/RoomLibraryService.php:298` composes
a room and increments usage; it is not itself campaign placement persistence.

The observed production source references to the injected `RoomLibraryService`
in `RoomGeneratorService` are its declaration, constructor and assignment,
not calls to template instantiation. This bounded source observation does not
prove service-locator/dynamic external callers impossible. The template table
also participates in image lookup at
`src/Service/StorylinePlaceImageService.php:187`.

Disposition: definition/library and O12 resource lane. P8.1 must reconcile
any retained entry point into canonical publication and reject unsupported
placement writes through it. Do not populate runtime matrix rows for catalog
records, and do not silently make `instantiateTemplate` a second live writer.
Validation: V01 call-site trace, V16 retirement.

### A02 - Publication snapshots feed the existing materializer

Dungeon publication records immutable connector rows at
`src/Service/DungeonEditorService.php:1871`, then replaces projected canonical
connectors and rebuilds sparse mappings. Room publication writes its immutable
version and the derived legacy layout/contents at
`src/Service/RoomEditorService.php:1412` and
`src/Service/RoomEditorService.php:1440`. Replay calls
`CanonicalPublicationReplayTrait`; the trait completes draft status and
returns the existing publication, rather than authoring new geometry.

`src/Service/StorylineDungeonManifestService.php:23` resolves exact pins and
connector snapshots. `src/Service/CampaignInitializationService.php:553`
selects current versus exact-published source, loads the pinned snapshot for
the exact path, then calls canonical room projection, connector seeding,
dungeon persistence and sparse mapping inside the projection transaction.
`StorylinePublicationStorage` and `StorylineDependencyResolver` supply
definition/dependency pins, not freestanding placed storyline objects.

Disposition: snapshots retain source identity/version; each campaign
materialization owns distinct live identities. P2.1, P2.2 and P2.4 specify
bindings, coordinate meaning and revision publication. P8.1 must include
replay and historical version consumers. Validation: V03, V04, V07, V16/V17.

### A03 - Editor jobs and module releases terminate at editor publication

`src/Service/EditorGm/StorylineGmWorkService.php:373` applies draft operations;
`src/Service/StorylineAuthoringDraftService.php:2841` saves draft revisions
and validates references. Job bookkeeping is not another spatial store.
Storyline realization/materialization remains a separate known caller of
the existing runtime owners in the literal-site appendix.

`src/Service/ModuleConversion/ModuleConversionReleaseService.php:2101`
dispatches room/dungeon/definition commands to their existing authorities.
Room work calls `RoomEditorService::applyCommand` and `publish` at
`src/Service/ModuleConversion/ModuleConversionReleaseService.php:2586`;
dungeon work places rooms then calls `DungeonEditorService::publish` at
`src/Service/ModuleConversion/ModuleConversionReleaseService.php:2759`.
Release-row updates and registry receipts are definitions/bookkeeping;
discarding prepared drafts is authoring cleanup, not despawning live rooms.

One additional coordinate producer is explicit:
`src/Service/ModuleConversion/ModuleConversionReleaseService.php:2624`,
`applyAuthoritativeRoomHexIndexes`, derives H3 using the source room ID as
seed and writes through room terrain commands. This differs from the dungeon
seed used elsewhere. P2.2 must reconcile it with F03/F09/F14 rather than
preserving a third meaning of H3. Validation: V04 and V16.

Disposition: do not add conversion/job-specific indexing implementations.
P2.4 owns managed publication invalidation; P8.1 owns caller migration.

### A04 - Imports are an open-ended authoring ingress

`src/Form/DungeonCrawlerTemplateImportForm.php:71` calls `importTemplates`.
The three public import entry points at
`src/Service/TemplateImportService.php:41`,
`src/Service/TemplateImportService.php:86` and
`src/Service/TemplateImportService.php:112` converge on dynamic table import
and `synchronizeCanonicalContracts`. The all-template path takes table names
from directories; the selected-file path accepts a table/file map. Therefore
there is no justified closed spatial-table allowlist to infer from callers.

Canonical synchronization explicitly rebuilds quest/location/objective
reference tables at `src/Service/TemplateImportService.php:498`; actor
definitions are expressly excluded from that rebuild. Fields are normalized
against table columns, not against a shared placement/index revision contract.

Disposition: P2.4 must route managed definition/geometry/ownership fields
through their owning commands or reject the operation. This covers nested
`layout_data`, `contents_data`, `dungeon_data`, placement metadata and location
payloads, not just columns named `position`. Ordinary catalog/reference
changes do not create extra map identities. P8.1 owns canonical rebuild and
pinned-instance compatibility. Validation: V01, V07, V16, V17.

### A05 - GM patches have twelve typed callers, not typed spatial fields

`src/Service/GmToolExecutionService.php:252` through
`src/Service/GmToolExecutionService.php:479` dispatch twelve mutation tools:
character instances; room state/rooms; quest progress/quests; storylines;
relationships; item instances; settings/flags; setting variables;
connections/locations; storyline artifacts; quest artifacts; encounters.

`applyCampaignTablePatch` at
`src/Service/GmToolExecutionService.php:791` supports insert/upsert/delete/
update and caller-supplied `fields`, `keys`, `where` and `json_fields`.
The selected target tables include geometry, ownership and knowledge stores.
Campaign predicates and audit hashes are not placement revision maintenance.

Disposition: P2.4 must reject or delegate managed fields, including nested
JSON and deletion. State-only patches still notify the relevant P4/P5 policy/
knowledge consumers. Apply the same rule to the generic table-row admin form,
without proliferating tool-specific spatial logic. Validation: V07, V08, V17.

### A06 - Runtime overlays and snapshots need reconciliation, not indexing twice

`src/Service/ActorRuntimeStateStore.php:97` writes full entity payloads keyed
by campaign and actor-instance reference. These payloads are read for actor
room resolution at `src/Service/CoordinatorRuntimeReadService.php:203` and
by bootstrap/coordinator/encounter consumers. They are a real existing lane,
not a hypothetical future cache.

The actor contract in `docs/ACTOR_AUTHORITY.md:87` assigns actor instance
state/placement to the campaign actor row and retires actor facts from this
overlay. P2.1/P2.4/P8.1 must migrate these consumers under that existing
decision. Do not use the spatial matrix to arbitrate competing actor truths.

`DungeonPayloadStatePersistenceService` explicitly strips embedded rooms,
connections and entities when normalizing persisted snapshots at
`src/Service/DungeonPayloadStatePersistenceService.php:217`. Its
`mutateStateBy*` wrappers are used for bootstrap state, active navigation
pointers and exploration snapshots. `CampaignRuntimeStateStore` persists
campaign game-state revisions, not freestanding placed game-state objects.
`StateManager::restoreStateSnapshot` restores participant combat stats and
conditions at `src/Service/StateManager.php:283`, not participant q/r.
Conditions can still change targeting/presentation.

Disposition: actor overlays -> existing actor authority (P8.1); geometry/
hazard-bearing direct snapshot writes -> P2.4 reconciliation; runtime/
knowledge state -> P4.1/P5.1 revision contracts. The direct hazard snapshot
writer `src/Controller/CampaignEntityController.php:669` cannot be assumed
equivalent to the normalizing snapshot helper. Validation: V03, V07-V10, V17.

### A07 - Historical hooks and deletion are bounded migration obligations

The install hooks below are install/update-time producers, not normal scope
reads. No hook was executed, and no assertion is made that any hook has run
against the current database.

- `dungeoncrawler_content.install:4803` / 10190 and
  `dungeoncrawler_content.install:4928` / 10192: room version backfill/
  historical normalization. P8.1/V16 must validate resulting source versions.
- `dungeoncrawler_content.install:6264` / 10221 and
  `dungeoncrawler_content.install:7474` / 10237: gateways, connector projection
  and campaign topology. P2.2/P2.4/P8.1 own frame and topology reconciliation.
- `dungeoncrawler_content.install:6730` / 10225: actor UUID/history schema.
  10226 is an archived actor classification correction; 10233 changes actor
  metadata/home references; 10235/10236 affect portraits/image versions.
  These belong to actor/resource migration lanes, not extra placed objects.
- `dungeoncrawler_content.install:6906` / 10241 uses a variable table to
  enforce room draft ownership. Other dynamic install table/schema operations
  are migration-only obligations, never permitted normal map-read repairs.
- Actor scanner raw SQL at `dungeoncrawler_content.install:4573` and
  `dungeoncrawler_content.install:6748` alters actor schema. Its report at
  `dungeoncrawler_content.install:6841` names an actor table read by an
  `INSERT ... SELECT` whose target is campaign membership, not actor placement.

Disposition: P8.1 must include historical persisted shapes and the correct
schema-update ordering in the isolated migration preflight. Do not replay old
repair hooks as a general compatibility strategy. Campaign deletion's
dynamic enumeration must also remove managed memberships/receipts under its
namespace; actor preservation must not retain an orphan spatial membership.
Validation: V07, V16, V17.

## Lifecycle and consumer closure by family

Operations not independently applicable to a family are stated explicitly.
This is the discovery classification; future rules are in P2/P4/P8, not
claims about current uniform implementation.

- **O01:** room/cell create, terrain replacement, room reflow and removal
  originate in room/dungeon editors, generation, import and materialization.
  Room rotation/translation belongs to its placed instance. Terrain is
  room-local cell geometry, not an inventory transfer/stack/expiry object.
  Sparse H3, visual projection, movement and targeting consume it.
  P2.2/P2.3/P2.4 + V04/V05/V07 own transforms, coverage and revisions.
- **O02:** room-instance creation/removal/transforms and region membership
  changes originate in dungeon aggregate publication and campaign projection.
  Source versions and pinned snapshots are not live room instances. Graph
  assembly/navigation/scope consume runtime rooms. Cross-dungeon relocation
  is a context mutation, not template identity. No item-style stack semantics.
  P2.1/P2.2/P2.4 + V03/V04/V17 own namespace/replay/deletion.
- **O03:** create/materialize, move/teleport, followers, despawn/archive and
  effect movement cross actor rows, runtime overlays and participants.
  Stat/portrait/level changes are not automatically placement changes.
  Carrying/following is not identity inheritance. Actor authority owns
  commands; projection, encounters, actor context and targets consume them.
  P2.1/P2.4/P8.1 + V03/V07/V17 own bindings and overlay retirement.
- **O04:** canonical UUID placements and runtime entity/hex-object
  representations cover create/move/rotate/resize/destroy; definition edits
  are versioned, not automatic live-instance replacement. Movable items
  crossing into inventory join O05 without becoming a second object.
  Rendering, collision and targeting consume the same footprint/reference.
  P2.1/P2.3/P2.4 + V03/V05/V17 own deduplication and mutation.
- **O05:** materialize, pickup/drop, full/partial transfer, split, consume/
  delete and container destruction use item writers. A container is an item;
  its children inherit location, not identity. Current room-only destinations
  are not exact anchors. Inventory/loot/quest/effect adapters consume rows.
  Nested ownership, container-as-kind versus `location_type=container`
  ambiguity and campaign predicates need P2.1/P2.4/P8.1, V03/V17.
- **O06:** ports/links are authored with rooms/dungeons, projected to
  canonical/campaign connectors and mutated through connector/runtime state
  owners. Room transforms move endpoints; door state does not create another
  connector. Destruction/removal is topology invalidation, not item expiry.
  Navigation, room graph, secret-exit knowledge and visuals consume them.
  P2.1/P2.3/P2.4/P4.1 + V03/V05/V08/V17 own the distinctions.
- **O07:** interactables arrive through contents publication/import/
  generation and shared JSON/table ingress. Structured positioned entries
  and room-level strings must be classified separately. Move/rotate/resize/
  delete only applies to entries owning geometry; no implicit item stack.
  Projection/interactions consume them. P2.1/P8.1 + V03/V15 must require
  producer IDs and classify unpositioned descriptions.
- **O08:** traps/hazards use canonical placement UUIDs, campaign contents
  and entity/snapshot state. Activation, detection, disarming and damage
  differ from geometry movement/removal; destroyed does not imply forgetting.
  Trigger evaluation, targeting and authorized rendering consume them.
  P2.1/P2.3/P2.4/P4.1 + V05/V08/V09/V17 cover independent/hosted extents.
- **O09:** effect creation/refresh/expiry/duration uses EffectInstanceService;
  object/hazard/hex/room/zone adapters share ScopedEffectTargetAdapter at
  `src/Service/ScopedEffectTargetAdapter.php:29`. Item and participant
  adapters have separate target mutations, already inventoried. Conditions
  and impact projections are state lanes. Hosts move extents; detached
  zones need their own geometry owner. No independent placement is inferred
  from an adapter name. P2.1/P2.3/P4.1 + V03/V05/V09 own reference/extent rules.
- **O10:** authored room/cell light/environment entries are in room payloads;
  attached emitters and effects inherit host placement. Edits, host movement,
  radius/shape changes, deactivation/expiry and deletion invalidate impact.
  No independent light inventory writer is inferred. LOS/lighting and
  effect/visual consumers need P2.1/P2.3/P4.1, V05/V08/V09/V15.
- **O11:** room/runtime/quest/location/combat state creates discovery and
  reference-derived markers, not another copy of placement authority.
  Reveal/revoke, active-pointer change, expiry and referenced-object removal
  invalidate authorized presentation; moving a marker must not move its
  subject. A standalone authored marker would require an explicit placed
  identity, not a fabricated live-reference location.
  P2.1/P4.1/P5.1 + V03/V08/V10 own viewer and reference semantics.
- **O12:** image/link/gallery writers create/promote/archive/discard
  resources. Room/source-map attachment and alignment define spatial extent;
  moving a room changes alignment revision, not image identity. Asset
  unloading is reference release, never persisted image deletion. Canvas
  and async loaders consume the resources. P2.1/P6.1/P8.1 + V03/V12/V13
  own attachments, shared assets and stale completion.

## P2.4 reconciliation dispositions

The [mutation contract](H3_SPATIAL_MUTATION_CONTRACT.md) assigns:

- A01-A03: M02/M05/M08, source publication versus pinned runtime instances;
  existing materialization/publication transactions and command journals.
- A04-A05: M03/M08, typed owner commands or pre-mutation rejection of managed
  fields/deletion, including unknown/nested JSON and all twelve GM families.
- A06: M02/M04/M08/M09, single homes for actor/placed-object facts,
  projection-only snapshots, monotonic publication and temporal validity.
- A07: M05/M07/M10, isolated migration entry points and campaign lifecycle
  fencing/cleanup, preserving actor-authority and explicit receipt rules.

New source details refine already classified paths rather than changing the
295-site appendix into a new inventory snapshot:

- `src/Service/H3ProjectionQueueService.php:40` disables async enqueue;
  line 117 provisions synchronously. M01 retains one core, not queue repair.
  The cron-registered worker still delegates at
  `src/Plugin/QueueWorker/H3ProjectionHydrationQueueWorker.php:42`;
  P8.1 must retire it and disposition pending legacy items explicitly.
- `src/Service/GraphVersionService.php:63` hashes room/connection timestamps;
  `src/Service/RoomStateService.php:196` uses `updated` as an expected version.
  M04/M09 requires stronger managed revision/readiness identity.
- `src/Service/InventoryManagementService.php:954` generates a per-call
  transfer ID; `src/Service/ContainerManagementService.php:331` manages its
  own transaction/commit. M05/M07 requires verified outer composition and
  caller-stable replay, not an assumption of current atomic/idempotent behavior.
- `src/Service/EffectInstanceService.php:307` filters absolute expiry at
  read time; lines 386/409 perform durable expiry/duration mutations.
  M09 distinguishes temporal eligibility from database publication.
- `src/Service/CampaignLifecycleService.php:26` already owns archive/launch;
  M10 extends that owner to reconcile current form/controller deletion,
  rather than creating another lifecycle implementation.

## Exact literal-site appendix

Snapshot format: `relative file | comma-separated 1-based source lines`.
There are 295 sites in 75 files. Lines are discovery anchors; use the
class/method descriptions above when concurrent work shifts them. Constant
and dynamic sites A01-A07 supplement this appendix and are not included in
its literal count.

Disposition lanes apply to every site, not just headline writers:
actor rows/overlays -> existing actor authority and P8.1;
geometry/placement/host ownership -> P2.1/P2.2/P2.4;
effects/state/knowledge -> P4.1/P5.1;
assets -> P6.1; historical/definition/snapshot/import -> P8.1.
Mixed methods must classify changed fields in P2.4 rather than treating an
entire JSON row as geometry or harmless state. All lanes carry V01/V16,
with geometry/ownership also V03/V07/V17 and private state V08/V09.

```text
dungeoncrawler_content.install | 4834,4854,4870,4954,4962,4971,6303,6327,6734,6775,7289,7358,7390,7454,7460,7497,7502,7562
src/Commands/InitialGameContentCommands.php | 239,244,395,423,439,506
src/Commands/RuntimeIdentityBackfillCommands.php | 108
src/Controller/CampaignController.php | 1436,1886,2002,2067
src/Controller/CampaignEntityController.php | 172,354,417,478,669
src/Controller/CharacterApiController.php | 203
src/Controller/CharacterViewController.php | 2206,2269
src/Controller/DungeonGeneratorController.php | 470
src/Controller/HexMapController.php | 4056,4083,4601,4732,4979,4996
src/Controller/LocationGenerationController.php | 638
src/Controller/RoomGeneratorController.php | 345,350
src/Form/CampaignDeleteForm.php | 184,280
src/Form/CharacterCreationStepForm.php | 2048,2193,2212
src/Service/ActiveEffectStoreService.php | 88,120
src/Service/Actor/ActorCommandProcessor.php | 274,294,383,463
src/Service/ActorRuntimeStateStore.php | 97
src/Service/AnimalCompanionService.php | 557
src/Service/CampaignCharacterRuntimeResolverService.php | 311,317,325,669,677,741,1102,1203
src/Service/CampaignCharacterRuntimeSyncService.php | 1254,1398,1423,1685,1764,1804,1844,2025,2055,3134,3325
src/Service/CampaignContentService.php | 175
src/Service/CampaignInitializationService.php | 1231,1775,2069,2415,2418,2473,2539,3126,3198,3294,3601,3683,3706
src/Service/CampaignRuntimeStateStore.php | 114
src/Service/CharacterLevelingService.php | 746,1849,1938,2161
src/Service/CharacterManager.php | 8773,9356,11805
src/Service/CharacterPortraitGenerationService.php | 276,375
src/Service/CharacterStateService.php | 1812,1834,1905
src/Service/CharacterWizardHardeningService.php | 115
src/Service/CombatEncounterStore.php | 39,54,148,168,175,201,233,293,318
src/Service/CombatEngine.php | 692,1031,2870
src/Service/ConditionManager.php | 273,287,337,358,368,407,491,498,548,555,648,693,703,719,925
src/Service/ConnectionRuntimeStateStore.php | 59
src/Service/ConnectorDefinitionService.php | 92,97,172,415,421
src/Service/ContainerManagementService.php | 104,226,270,345,356
src/Service/ContentSeederService.php | 239,243,535,538,543,549
src/Service/CraftingService.php | 749
src/Service/DowntimePhaseHandler.php | 1285,1520,1635,2591
src/Service/DungeonCache.php | 190,211,230
src/Service/DungeonEditorService.php | 507,740,1176,1769,1855,1873,1877,1883,1897,1955,1958,2026,2044
src/Service/DungeonPayloadStatePersistenceService.php | 81
src/Service/DungeonSnapshotRefresherService.php | 56
src/Service/DungeonStateService.php | 139,152
src/Service/EffectInstanceService.php | 112,123,267,275,289,359,387,437,458,564,606
src/Service/EncounterActionExecutor.php | 1184
src/Service/EncounterNavigationTransitionCoordinatorTrait.php | 875
src/Service/EncounterPhaseHandlerRouteExecutionSupportTrait.php | 4326
src/Service/ExplorationPhaseHandler.php | 3311,4817
src/Service/FamiliarService.php | 731
src/Service/GameplayActionProcessor.php | 1354
src/Service/GeneratedImageRepository.php | 111,178,184,269,342,355,430,496
src/Service/Generation/CanonicalRoomProjectionService.php | 132,155,286,289,316,342
src/Service/GmSubsystem/GmTranscriptPersistencePipeline.php | 92
src/Service/GmToolExecutionService.php | 1289
src/Service/H3ProjectionQueueService.php | 363,390
src/Service/HPManager.php | 178,232,273,338,376,455,483,555,604,710,744,863
src/Service/InstitutionLibraryService.php | 430
src/Service/InstitutionReviewApplicationService.php | 166
src/Service/InventoryManagementService.php | 353,565,574,749,842,1339,1347,1621,1846,2303,2339,2615,2627
src/Service/ItemEffectTargetAdapter.php | 158
src/Service/MapGeneratorService.php | 262,420,1416,1778,1785
src/Service/ModuleConversion/ModuleConversionReleaseService.php | 1465
src/Service/NpcPsychologyService.php | 1936,2055
src/Service/NpcService.php | 162,349,379,453,676,813,865
src/Service/NpcSheetGenerationService.php | 651
src/Service/QuestGeneratorService.php | 4631,4661
src/Service/QuestTrackerService.php | 465
src/Service/ReactionHandler.php | 2256
src/Service/RoomEditorService.php | 289,615,741,1412,1440,1450
src/Service/RoomRuntimeStateStore.php | 65
src/Service/RoomStateService.php | 236,248
src/Service/RoomViewImageService.php | 598,657,694,1974
src/Service/StateManager.php | 87,270,283,303,312
src/Service/StorylineCampaignAttachmentService.php | 1628
src/Service/StorylineManagerService.php | 3990,8882,8896,8913,8937,8960,8985,9011
src/Service/StorylineRealizationService.php | 573,866,882,942,971,1048
src/Service/TemplateImportService.php | 207,967
```

P1.2 closes the observed producer/lifecycle/consumer classification, not the
subsequent coordinate, coverage, policy or schema decisions. Newly discovered
writers reopen V01 and affected completions. No runtime source, database,
actor writer register or release configuration was changed for this audit.
