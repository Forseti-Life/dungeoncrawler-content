# H3 spatial migration, retirement and cutover plan

Updated: 2026-12-03. P8.1 migration specification complete; no schema,
runtime, deployment or production-data changes have been made.

Depends on P1.2, P2.1-P2.4, P3.1 and P4.1 in the
[delivery plan](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md). This is the
implementation sequence and retirement contract for the
[placement matrix](H3_PLACEMENT_MATRIX_CONTRACT.md),
[mutation authority](H3_SPATIAL_MUTATION_CONTRACT.md),
[audience policy](H3_SPATIAL_POLICY_CONTRACT.md),
[identity](H3_SPATIAL_IDENTITY_CONTRACT.md),
[coordinate](H3_SPATIAL_COORDINATE_CONTRACT.md), and
[coverage](H3_SPATIAL_COVERAGE_CONTRACT.md) decisions.

## MG01 - Non-negotiable cutover rules

- One active source, owner and spatial publication path after activation.
  No dual reads/writes, old/new fallback, read-time repair, or async healing.
- Schema DDL and owner/index data publication are separate phases. MySQL DDL
  can implicitly commit; an application transaction cannot reverse a partly
  applied schema migration. Recovery for partial DDL is forward repair.
- All owner facts, spatial bindings/geometries/conversions/dependencies,
  context publication sequence, owner-specific command receipt and readiness
  transition for one logical change commit on one connection in one retained
  outer transaction.
- H3 matrix rows and the campaign runtime snapshot are derived. Never repair
  owner data by modifying a pinned canonical source version or guessing from
  a rounded H3 cell.
- Invalid/unbound records are reported and quarantined from scope/launch;
  never receive fabricated cell, room, level, context, identity or audience.
- Rollout is forward-only. Do not design a code/schema downgrade or backup
  restoration path for campaign-instance objects. Repair partial rollout only
  forward from authoritative owners and receipts; retain transactional
  atomicity for failed individual mutations.
- `dc_campaigns.campaign_data.authority.graph_source=campaign_tables` remains
  strict. Missing authority is legacy: archive/quarantine it; never synthesize
  authority to make it launchable.

## MG02 - Target physical schema

The six `dc_h3_*` tables below are the one normalized derived matrix. This
data dictionary refines MX02; fields marked `NOT NULL` have no implicit
success-shaped default. All counters and surrogate keys are unsigned 64-bit.
Every domain identity key is byte-preserving `VARBINARY`, not collated text.
All six tables use InnoDB. Named binary keys are ASCII where their value is
an enum; validate byte lengths before writing.

Drupal MySQL field recipes verified offline against the installed 11.4.11
driver, without opening a DB connection:

```php
['type' => 'blob', 'mysql_type' => 'VARBINARY(255)', 'not null' => TRUE]
['type' => 'blob', 'mysql_type' => 'BINARY(8)', 'not null' => FALSE]
['type' => 'int', 'size' => 'big', 'unsigned' => TRUE, 'not null' => TRUE]
['type' => 'float', 'size' => 'big', 'not null' => TRUE]
['type' => 'serial', 'size' => 'big', 'unsigned' => TRUE, 'not null' => TRUE]
```

`mysql_type` contains the complete binary type/length. The driver does not
append `length` to `BINARY`/`VARBINARY`; binary key indexes therefore retain
their full lengths and avoid the UTF-8 191-character prefix normalization.
Use `MEDIUMBLOB` for bounded canonical manifests/geometries/receipts and
explicit application byte caps from MX06. The recipes establish generated
field SQL only; actual MySQL version, DDL, binary comparison, index limits,
stored-double behavior, transaction isolation and concurrency remain isolated
same-engine acceptance gates.

1. **`dc_h3_context`**
   - `context_id BIGINT UNSIGNED AUTO_INCREMENT` primary key.
   - `namespace_kind VARBINARY(32) NOT NULL`;
     `namespace_key VARBINARY(255) NOT NULL`;
     `dungeon_instance_key VARBINARY(255) NOT NULL`;
     `level_instance_key VARBINARY(255) NOT NULL`.
   - Unique `(namespace_kind, namespace_key, dungeon_instance_key,
     level_instance_key)`.
   - `lifecycle_epoch`, `active_generation`, `publication_sequence`,
     `frame_revision`: unsigned BIGINT NOT NULL.
   - `frame_id VARBINARY(128) NOT NULL`;
     `readiness VARBINARY(16) NOT NULL`;
     `diagnostic_code VARBINARY(64) NOT NULL`;
     `manifest MEDIUMBLOB NOT NULL`; `manifest_sha256 BINARY(32) NOT NULL`.
   - `created`, `updated`: unsigned BIGINT NOT NULL. Index
     `(readiness, context_id)` and `(namespace_kind, namespace_key)`.
2. **`dc_h3_object`**
   - `object_id BIGINT UNSIGNED AUTO_INCREMENT` primary key;
     `context_id`, `generation`: unsigned BIGINT NOT NULL.
   - `object_kind VARBINARY(32) NOT NULL`;
     `instance_key VARBINARY(255) NOT NULL`;
     `owner_kind VARBINARY(32) NOT NULL`;
     `owner_key VARBINARY(255) NOT NULL`.
   - `owner_revision`, `placement_revision`, `dependency_revision`:
     unsigned BIGINT NOT NULL; `required_role_mask BIGINT UNSIGNED NOT NULL`.
   - Unique `(context_id, generation, object_kind, instance_key)`;
     index `(context_id, generation, owner_kind, owner_key)`.
   - A remembered observation uses its owner observation-row surrogate as
     `instance_key`; source identity and snapshot remain in the knowledge
     owner. It participates in the same derived query/index path.
3. **`dc_h3_geometry`**
   - `geometry_id BIGINT UNSIGNED AUTO_INCREMENT` primary key;
     `context_id`, `generation`: unsigned BIGINT NOT NULL.
   - `owner_kind VARBINARY(32) NOT NULL`;
     `owner_instance_key VARBINARY(255) NOT NULL`;
     `geometry_role VARBINARY(32) NOT NULL`;
     `component_key VARBINARY(128) NOT NULL`.
   - `geometry_revision`, `dependency_revision`: unsigned BIGINT NOT NULL.
   - `canonical_geometry MEDIUMBLOB NOT NULL`;
     `projected_geometry MEDIUMBLOB NOT NULL`;
     `min_lat`, `max_lat`, `min_lon`, `max_lon`: DOUBLE NOT NULL;
     `representative_x`, `representative_y`: nullable DOUBLE.
   - `source_version VARBINARY(255) NOT NULL`;
     `frame_id VARBINARY(128) NOT NULL`;
     `normalizer_version VARBINARY(64) NOT NULL`;
     `geometry_sha256 BINARY(32) NOT NULL`.
   - Unique `(context_id, generation, owner_kind, owner_instance_key,
     geometry_role, component_key)`. Add the two MX02 candidate indexes:
     `(context_id, generation, geometry_role, min_lat)` and
     `(context_id, generation, geometry_role, max_lat)`.
4. **`dc_h3_conversion`**
   - `geometry_id`, `context_id`, `generation`: unsigned BIGINT NOT NULL;
     `resolution TINYINT UNSIGNED NOT NULL`.
   - `anchor_cell BINARY(8) NULL`;
     `lineage_parent BINARY(8) NULL`;
     `lineage_base_resolution TINYINT UNSIGNED NULL`;
     `coverage_representation VARBINARY(16) NOT NULL`;
     `geometry_revision BIGINT UNSIGNED NOT NULL`;
     `converter_version VARBINARY(64) NOT NULL`.
   - Primary/unique `(geometry_id, resolution)`.
     Index `(context_id, generation, resolution, anchor_cell, geometry_id)`;
     a separate lineage lookup `(context_id, generation,
     lineage_base_resolution, lineage_parent)`.
   - Exactly sixteen rows per geometry, resolutions 0-15; NULL anchors are
     permitted only for point-free extents. Coverage is `extent`.
5. **`dc_h3_object_geometry`**
   - `object_id`, `geometry_id`, `context_id`, `generation`: unsigned BIGINT
     NOT NULL; `role VARBINARY(32) NOT NULL`;
     `component_key VARBINARY(128) NOT NULL`.
   - Unique `(object_id, role, component_key)`; reverse index
     `(geometry_id, object_id)`.
6. **`dc_h3_dependency`**
   - `dependency_id BIGINT UNSIGNED AUTO_INCREMENT` primary key;
     `context_id`, `generation`, `dependent_id`: unsigned BIGINT NOT NULL.
   - `dependent_kind`, `dependency_kind`, `dependency_owner_kind`,
     `dependency_revision_kind`: `VARBINARY(32) NOT NULL`.
   - `dependency_context_id BIGINT UNSIGNED NOT NULL`;
     `dependency_owner_key VARBINARY(255) NOT NULL`;
     `dependency_component_key VARBINARY(128) NOT NULL`;
     `expected_revision BIGINT UNSIGNED NOT NULL`.
   - Unique `(context_id, generation, dependent_kind, dependent_id,
     dependency_context_id, dependency_kind, dependency_owner_kind, dependency_owner_key,
     dependency_component_key, dependency_revision_kind)`.
     Reverse index `(context_id, generation, dependency_owner_kind,
     dependency_owner_key, dependency_component_key, expected_revision)`.

The added `dependency_owner_kind`, `dependency_context_id` and
`dependency_revision_kind` prevent distinct
context/revision dependencies from collapsing. Retain the full byte key;
never use a digest as identity.

**Referential integrity:** installed Drupal MySQL `createTableSql` emits
fields, primary/unique keys and indexes; it does not emit SQL foreign-key
constraints from schema metadata. Select no assumed database FK/cascade for
this design. The single publication owner validates every typed reference
and same-context/generation join under the transaction; deletion removes
dependents explicitly. V16 requires orphan/cross-context/cross-generation
queries and concurrent delete/move tests on the deployed engine. Do not rely
on implicit cascades.

### Owner tables and revision fields

These are source-of-truth storage, not extra spatial-index tables:

- **Runtime room instances:** retain `dc_campaign_rooms` as the one live
  room-object owner, but change `room_id` from source placement ID to a
  persisted runtime-room UUID. Preserve authored template identity in
  `source_room_id`; add `source_placement_id VARBINARY(255)`,
  `source_room_version VARBINARY(255)`, `context_id BIGINT UNSIGNED`,
  `layout_revision BIGINT UNSIGNED`, and `contents_revision BIGINT UNSIGNED`.
  The existing `(campaign_id, room_id)` uniqueness remains: the new UUID
  distinguishes repeated instances without making source room IDs unique.
  `layout_data` owns cell geometry/room components once; `contents_data`
  owns each non-actor/non-item runtime placed instance once. Change all
  callers to resolve by runtime UUID/context; source IDs alone are not lookup
  keys after cutover.
- **Room runtime state:** add `context_id BIGINT UNSIGNED` and
  `state_revision BIGINT UNSIGNED` to `dc_campaign_room_states`; its
  `(campaign_id, room_id)` key now references the runtime UUID. `updated`
  remains audit time only, not a version/CAS token. Move party visibility,
  discovery and remembered observations to the knowledge owner below;
  retain cleared/looted/disarmed and other assigned gameplay flags here.
- **Audience knowledge:** `dc_campaign_spatial_knowledge_state` is owned
  through the existing RoomState/knowledge command boundary. Fields:
  BIGINT unsigned auto-increment `id`; `campaign_id INT UNSIGNED`; unsigned
  BIGINT `context_id`; `audience_kind VARBINARY(32)`; `audience_key
  VARBINARY(255)`; `knowledge_revision BIGINT UNSIGNED`; and
  `updated BIGINT UNSIGNED NOT NULL`.
  Unique `(campaign_id, context_id, audience_kind, audience_key)`.
  `dc_campaign_spatial_knowledge` stores one current subject observation:
  BIGINT unsigned auto-increment `id`; `campaign_id INT UNSIGNED` and
  `context_id BIGINT UNSIGNED`;
  audience kind/key as above; `subject_kind VARBINARY(32)`;
  `subject_key VARBINARY(255)`; `observation_revision BIGINT UNSIGNED`;
  `observed_at BIGINT UNSIGNED`; `observation_kind VARBINARY(16)`;
  `snapshot_fields MEDIUMBLOB NOT NULL`;
  nullable `snapshot_geometry MEDIUMBLOB` and nullable `snapshot_sha256
  BINARY(32)`. Unique
  `(campaign_id, context_id, audience_kind, audience_key, subject_kind,
  subject_key)`, plus reverse subject/context lookup. The first audience is
  `campaign_party` keyed by canonical campaign ID. Geometry is inserted/
  updated/deleted through the same six-table matrix in the same transaction;
  it never follows live source movement without a new observation.
- **Actors:** D22 remains authoritative: the campaign actor row's existing
  placement columns are the only placement home. Add typed
  `spatial_context_id BIGINT UNSIGNED`, `placement_room_id VARBINARY(100)`,
  `placement_cell_id VARBINARY(255)` (all nullable together for unplaced),
  and `placement_revision BIGINT UNSIGNED NOT NULL`. Preserve the existing
  actor `version`, history and `dc_actor_command_receipts`; no new actor
  writer or spatial journal. Remove position H3 as authority and retire
  persisted q/r aliases after every read/write caller has migrated; compute
  tactical coordinates from the stable room-cell binding through the shared
  owner geometry. Actor movement continues exclusively through
  CharacterManager/ActorCommandProcessor. Update writer register and field
  map in the same change that changes the existing writer; keep the writer
  set frozen and pass `ActorWriteAuthorityGuardTest`.
- **Other owners:** add `owner_revision` and `placement_revision` to
  `dc_campaign_item_instances`; `owner_revision` to `dc_effect_instances`
  and `dc_campaign_connections`; add `layout_revision`/`contents_revision`
  as above. Room-owned placements carry stable instance IDs and typed cell/
  extent references inside the owning room aggregate. Containers mutate all
  children through InventoryManagementService. Detached zone geometry stays
  room-owned; effect rows reference it.

Where an owner has no stable command receipt, add a receipt table under that
owner, not a generic spatial journal. Required missing receipt homes are
`dc_campaign_room_instance_receipts`,
`dc_campaign_item_instance_receipts`,
`dc_campaign_effect_receipts`,
`dc_campaign_connector_receipts`, and
`dc_campaign_knowledge_receipts`. Each uses an unsigned BIGINT surrogate, unsigned campaign/principal IDs,
`owner_kind VARBINARY(32)`, byte-exact `owner_key VARBINARY(255)`,
`command_id VARBINARY(255)`, `command_kind VARBINARY(64)`,
`request_sha256 BINARY(32)`, owner revision, bounded
`MEDIUMBLOB` result and creation time; unique `(campaign_id, principal_uid,
command_id)`. Existing actor/editor receipt authorities remain their only
homes. Replays with equal request hash return the committed receipt; reuse
with different input is a hard conflict. Retention is durable for the domain
identity lifetime; no pruning of receipts that can still be retried.

The installed Drupal schema recipes and source establish type generation,
not whether these exact tables fit the target database version/index limits.
The isolated MySQL migration test must create them, inspect actual columns,
collations/engines/index lengths and exercise exact binary equality before
P8.1 physical schema acceptance.

## MG03 - Ordered migration and caller slices

Each numbered slice is a hard gate. A later slice cannot activate while an
earlier validation or data classification is unresolved.

1. **M0 - Safe execution and dependency manifest.** Identify a non-served
   implementation checkout and the site's approved release/deployment
   mechanism. Pin the H3 4.6.0 source/ABI/library hashes from
   `H3_SPATIAL_NATIVE_QUALIFICATION.md`; provision one explicit native path
   and PHP GMP (and FFI where enabled) for CLI and web PHP. Declare
   `ext-gmp`/`ext-ffi` requirements, check `extension_loaded('gmp')`, FFI
   policy, ABI and library hash in both SAPIs. No SONAME search, package
   substitution, native-error fallback or production installation during
   qualification. This host has no GMP and no module-level deployment path
   was found; do not activate until the external deployment owner names and
   proves these steps.
2. **M1 - Isolated, read-only preflight.** Restore a privacy-safe data
   snapshot into the same MySQL major/minor, SQL mode, collation, PHP ABI and
   Drupal versions used for acceptance. Report row totals/hashes, duplicates,
   missing campaign authority, source pins, source cell ambiguity, exact/
   area/room-only/contained/unplaced locations, overlength or case-colliding
   identities, missing contexts, stale actor overlays, queue contents,
   receipt gaps and all budget maxima. The preflight does not change rows or
   infer repair. Classifications: safely convertible; owner decision needed;
   permanently unplaced/archived; invalid and quarantined. No campaign starts
   until every required runtime object has one unambiguous owner binding.
3. **M2 - Expand DDL only.** Allocate unused update-hook numbers after a
   fresh shared-checkout scan; implement named logical phases, not a reserved
   number. Create the six matrix tables, audience-knowledge tables, receipt
   tables and owner revision/context columns. Add new indexes before any
   large write. DDL runs outside domain publication transactions; verify each
   object after a partial failure and resume explicitly. No old columns/tables
   are dropped in this phase.
4. **M3 - Version source identity and instance bindings.** Extend canonical
   room/cell/placement validators with stable owner-allocated `cell_id` and
   explicit source version. Publish a new immutable source version; never
   edit a pinned historical version in place. Upgrade each campaign
   materialization with persisted runtime-room UUID, dungeon/level context,
   source placement key and old/new source-pin receipt. Generate all H3
   anchors/lineage from validated cell geometry; opaque H3 or axial match
   cannot resolve ambiguous identity. Existing source IDs remain provenance,
   never runtime placement identity.
5. **M4 - One owner publication core.** Extract the synchronous
   `H3ProjectionQueueService::provisionLaunchSliceNow` path into
   `H3SpatialPublicationService` (`dungeoncrawler_content.h3_spatial_publication`).
   It prepares typed changes, normalizes certified envelopes/16 conversions,
   computes dependency closure and persists all six tables/readiness through
   the existing projection-ledger/context repository. Evolve the existing
   `H3SpatialHelper` as the only configured H3 FFI bridge. Use GMP at the
   shared exact-rational boundary. No second H3 bridge, index engine, effect
   engine or generic actor writer.
6. **M5 - Domain mutation ownership and transactions.** Preserve D22's actor
   row and facade; add cell/context validation to the existing actor command
   prepared fields/receipt and retire overlay actor placement in the same
   guarded slice. Add owner revisions and replay receipts to the room,
   knowledge, item/container, connector and effect authorities. Compose
   child transfers under one outer InventoryManagementService command.
   Remove `ContainerManagementService::destroyContainer`'s discarded
   transaction object/direct independent commit; enforce campaign predicates
   on child reads/writes. Extend CampaignLifecycleService's existing archive/
   delete transaction and context fencing. No module adds an alternate writer.
7. **M6 - One globally ordered atomic publication.** Spatial mutations lock
   lifecycle fence, contexts in numeric order, then all owner aggregates in
   deterministic binary-key order. Spatial actor commands acquire context
   fences before the actor row inside ActorCommandProcessor; narrative-only
   commands retain existing semantics. Keep the Drupal transaction object in
   a local variable until the outer owner commits/rolls back; inner services
   neither drop it nor call connection-wide commit. All nested owners share
   the same connection. For scope reads, set and verify REPEATABLE READ before
   the transaction snapshot, use one connection/snapshot and no mixed
   current locking reads. Prove the supported Drupal 10.3 and 11.4 APIs;
   unsupported isolation or transaction composition is a hard release gate.
8. **M7 - Migrate all producer/consumer callers.** Move these existing queue
   service callers to the one publication/context API: GmToolExecutionService,
   EncounterNavigationTransitionCoordinatorTrait, EncounterPhaseHandler,
   QuestGeneratorService, NavigationTransitionPipeline,
   CampaignInitializationService, LocationGenerationController and
   HexMapController; migrate the registered worker/plugin and queue service
   together. Update direct H3 helper callers in DungeonEditorService,
   ModuleConversionReleaseService, ConnectorProjectionService,
   CanonicalRoomProjectionService, CampaignInitializationService,
   StateValidationService, RoomEditorService and MapGeneratorService to use
   the single validated bridge/owner APIs. Migrate actor location consumers,
   inventory/container, connector, effect/zone, room/light/knowledge and
   generated-image attachment callers under their existing owners.
9. **M8 - Migrate map read and policy path.** HexMapController and
   MapVisualStateProjector become write-free scope consumers. Retire
   `loadAuthoritativeSparseH3Payload`,
   `ensureSparseH3CoverageForDungeonRooms`,
   `reconcilePlacementSurfaceWithAuthoritativeH3`, first-match/256-row
   placement lookup, graph-only readiness, source-H3 copy, CRC/2.2m
   projection and map-read provisioning. Apply authorization/knowledge and
   PL01-PL05 before serialization or aggregation. Migrate actor/action scope
   and AreaResolver/EffectAreaTargetResolver callers to complete server-owned
   candidates; display resolution/ring never constrains simulation. Migrate
   v2 client as a later P6/P7 dependency, not as migration authority.
10. **M9 - Backfill and verify in bounded context transactions.** Quiesce
    app writes for the cutover snapshot. Process contexts in sorted key order;
    each transaction creates runtime bindings, owners' revisions/receipts,
    geometry, all sixteen conversions, object/role links, full dependency
    closure, and final manifest/readiness. Use the same producer normalizer
    and transaction core as live writes. Each batch is independently
    idempotent and receipt-backed; never mark partial contexts ready.
    Compare authoritative source counts/digests and matrix invariants after
    each batch. Run the full isolated candidate/oracle, failure/retry,
    concurrency, audience and MySQL numeric/isolation suite before activation.
11. **M10 - Single-path activation and queue disposition.** With writers
    quiesced, verify every launchable context is ready and every unresolved
    campaign is explicitly archived/quarantined. Deploy one code path and
    switch the service registration/readers atomically as one release.
    Remove the queue worker annotation/plugin and old service registration
    in that same cutover. Inspect the legacy queue backend read-only after
    worker removal; export identifiers/reasons to the migration audit, then
    quarantine or delete pending jobs explicitly. Never replay a queued
    legacy job through new publication and never assume the queue is empty.
12. **M11 - Retire old schema after acceptance.** Once V16 and release
    evidence pass, remove old sparse anchor/cell tables, projection status
    storage superseded by `dc_h3_context`, old q/r/H3 placement aliases,
    obsolete readiness methods and worker code in a later DDL phase.
    Preserve only a read-only external backup/audit where required; no active
    old reader/writer remains. Dropping old schema is DDL, never part of the
    owner/index transaction.

### Mutation, snapshot and receipt gates

- A placement transaction retains one outer Drupal transaction handle.
  MySQL DDL never participates. Transaction wrappers must remain alive through
  the owner commit; verify root/nested commit and rollback behavior against
  the installed Drupal transaction manager and the module's minimum Drupal
  10.3 version.
- Container destruction, full/partial stack split, cross-context transfer,
  room rotation/reflow, connector movement, effect attach/detach/expiry,
  audience observation and campaign deletion each have owner-specific
  injected-failure and retry cases. No owner fact may commit without its
  derived index/revision/receipt, or vice versa.
- Concurrent actor move, room transform and lifecycle delete must obey the
  same global order; preserve actor command IDs/hashes and narrative rebasing.
  A stale spatial intent rejects with conflict, not silent rebase.
- Knowledge transactions update the audience revision and observation plus
  its derived remembered geometry atomically. Live unseen owner movement must
  not touch the remembered snapshot/revision.
- Absolute expiry uses one captured transaction time and invalidates
  audience-visible effects even without owner mutation. Scope cache validity
  ends at the earliest eligible expiry.
- REPEATABLE READ acceptance uses the same server-engine connection for
  context manifest, geometry candidates, policy, knowledge, owner filtering
  and publication token. Test phantom inserts/deletes and a concurrent
  move under isolation; SQLite or separate query snapshots are not evidence.

## MG04 - Invalid-data and forward-repair disposition

| Legacy condition | Required disposition |
|---|---|
| Stable source cell and immutable source pin resolve uniquely | Create a versioned source/instance binding and derive all indexes |
| Source pin missing/changed, but owner can prove one exact historical version | Owner-reviewed repin receipt; preserve original provenance |
| Room-only item/interactable or multiple matching cells | Keep room-only/unplaced, exclude exact tactical queries, require owner placement command; never choose first cell |
| Opaque H3 only, duplicate H3/cell candidates, or H3 collision | Preserve source bytes as audit; no inferred cell or finer child |
| Missing level/dungeon/runtime room identity or unsupported vertical datum | Quarantine context/object; no cross-level/default-zero projection |
| Invalid/overlong/case-colliding key, malformed geometry, nonfinite coordinate, unsupported curve | Report producer/object key and reject/quarantine; no truncate/hash/float fallback |
| Containment cycle, cross-campaign host, unresolved split lineage | Reject transfer; preserve authoritative inventory row and require owner repair |
| Missing/legacy campaign authority marker | Archive/quarantine; never synthesize `graph_source` |
| Legacy async queue item | Record metadata, quarantine/delete only under explicit owner-approved disposition; never execute |
| Stale derived sparse row or incomplete old readiness token | Ignore as authority; rebuild only from validated owners in the cutover migration |

No reverse migration, code downgrade, or backup restoration of
campaign-instance objects is required or supported. Forward repair uses
authoritative owner records and receipts. No dual read/write bridge or
old-semantics fallback is introduced. Transaction rollback for a failed
individual command remains required to preserve atomicity.

## MG05 - Acceptance, deployment blocker and completion boundary

Focused, isolated gates:

- **Schema/driver:** exact Drupal-generated field SQL, six matrix and owner
  table creation on the same supported MySQL versions; inspect actual InnoDB,
  binary equality, full composite indexes and BINARY(8)/BINARY(32) round trips.
- **Native/GMP:** pinned source/library ABI/hash and function contracts;
  PHP/GMP rational oracle; CLI and web SAPI load the same explicit artifact;
  failure is fatal before any scope/mutation.
- **Domain owners:** `ActorWriteAuthorityGuardTest`,
  `RoomPlacementTransformerTest`, canonical projection and snapshot tests,
  `EffectAreaTargetResolverServiceTest`, `EffectLifecycleServiceTest`,
  `MapVisualStateProjectorTest`, `HexMapControllerVisualStatePayloadTest`,
  plus focused owner receipts/transactions tests.
- **Atomicity/isolation:** MySQL fault injection at each write boundary,
  exact replay, two concurrent same/different commands, nested Drupal
  transaction lifetime, REPEATABLE READ consistency, no orphan/cross-context
  joins, container child campaign predicates and no DDL-in-DML assumptions.
- **Cutover:** read-only preflight report, all-campaign owner/matrix
  reconciliation, invalid/quarantined records, pending queue disposition,
  actor register/field-map guard, all old caller removals, one service route,
  readiness and deletion fence.

Two real blockers remain before runtime implementation/cutover:

1. The tracked monorepo module is a non-served implementation workspace, but
   it is not at the same baseline as the public checkout currently loaded by
   Drupal. Reconcile the relevant source changes and preserve its uncommitted
   work before runtime implementation or deployment.
2. The active PHP installation lacks GMP, and the deployment workflow does
   not provision the pinned native H3 artifact or PHP extension. Define and
   validate an approved forward provisioning/repair path for PHP CLI and web
   SAPI. Do not guess or install on the shared site.

These are specific source/release gates, not permission to invent an
infrastructure path. P8.1 is complete as a forward-only migration/cutover
specification: the source-baseline and site-specific artifact requirements
are recorded as non-bypassable gates, not guessed. P8.2 and runtime
implementation remain blocked until the source baseline and isolated
same-engine environment are verified. No migration, DDL, production read,
runtime edit, branch, worktree, commit or deployment was performed to create
this plan.
