# H3 spatial object register and discovery evidence

Updated: 2026-12-03

Tracker: [H3 resolution scope delivery plan](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md).

## Evidence boundary

Source inventory and observed writer/lifecycle classification. Paths are
relative to this module. Line references describe the working tree observed
on the date above; substantial unrelated edits already existed. No runtime
source, production rows, or deployment configuration was changed for this pass.

P1.2's producer/lifecycle/consumer dispositions are recorded in the mutation
audit; authorization/resolution policy and coordinate decisions remain P4/P2
contracts, not implemented behavior. An observed schema shape is not proof
every live record conforms to it.

Writer/lifecycle dispositions and remaining P1.2 obligations are recorded in
[the mutation audit](H3_SPATIAL_MUTATION_AUDIT.md). P1.3 measurements and the
reproducible original fixtures are in [the offline baseline](H3_SCOPE_BASELINE.md).
The completed identity/containment specification is in
[the identity contract](H3_SPATIAL_IDENTITY_CONTRACT.md).
Coordinate and extent decisions are specified, not implemented, in
[the coordinate contract](H3_SPATIAL_COORDINATE_CONTRACT.md) and
[the coverage contract](H3_SPATIAL_COVERAGE_CONTRACT.md).
The specified, not implemented, owner/publication/invalidation rules are in
[the mutation contract](H3_SPATIAL_MUTATION_CONTRACT.md).
The selected storage/reference/budget design and isolated qualification are
in [the matrix contract](H3_PLACEMENT_MATRIX_CONTRACT.md) and
[native/envelope evidence](H3_SPATIAL_NATIVE_QUALIFICATION.md).
Load eligibility and presentation removal are specified in
[the scope protocol](H3_SPATIAL_SCOPE_PROTOCOL.md) and
[the client lifecycle](H3_SPATIAL_CLIENT_LIFECYCLE.md). Player controls are
specified in [the UI contract](H3_SPATIAL_UI_CONTRACT.md).

## Runtime route

- `src/Controller/HexMapController.php:172` selects `hexmap_v2` and attaches
  the v2 library; the old `js/hexmap.deprecated.js` is not the only map consumer.
- `src/Controller/HexMapController.php:336` and
  `src/Controller/HexMapController.php:473` trim bootstrap data and visuals.
  `src/Controller/HexMapController.php:1461` requests room scope depth 1.
- `src/Service/RuntimeGraphAssemblerService.php:37` assembles runtime rooms;
  `src/Service/RuntimeGraphAssemblerService.php:181` filters topology by BFS.
- `src/Service/MapVisualStateProjector.php:38` projects topology, occupants,
  visibility and presentation; this is a migration boundary, not a new
  authoritative placement writer.
- `js/v2/GameShell.js:2271` fetches `/api/map/visual-state`;
  `js/v2/GameShell.js:2343` applies the bundle, replacing nonempty dungeon
  and visual payloads. Do not describe every current client path as additive.
- `js/v2/shell/GameShellProjectionHelpers.js:1230` builds room/map/level
  queries. `js/v2/canvas/HexCanvas.js:357` rebuilds room or aggregate
  geometry. `js/v2/canvas/HexTokenRenderer.js:127` and
  `js/v2/canvas/HexFogOfWar.js:84` provide cleanup seams.

## Object-contract entries

### O01 - Rooms, tactical cells, and terrain

- Source: `config/schemas/canonical_room_aggregate.schema.json:18`;
  per-cell terrain/elevation at
  `config/schemas/canonical_room_aggregate.schema.json:76`.
- Producer/storage: `src/Service/RoomEditorService.php:2796` reads published
  rooms; `src/Service/Generation/CanonicalRoomProjectionService.php:101`
  persists campaign room layouts and contents. Sparse H3 storage is declared
  at `dungeoncrawler_content.install:2648` and
  `dungeoncrawler_content.install:2674`.
- Spatial form: room extent and cell geometry; source axial coordinates,
  transformed level coordinates, H3 identity and elevation coexist.
- Consumer: visual projector and canvas runtime above.
- Open: ownership uniqueness, floor namespace, transform consistency, and
  terrain coverage across resolution boundaries (P2.2-P2.3).

### O02 - Dungeon room instances, regions, and district structure

- Source: `config/schemas/canonical_dungeon_aggregate.schema.json:65`
  defines placement UUID, pinned room version, origin and rotation.
  `config/schemas/canonical_dungeon_aggregate.schema.json:113` defines
  regions through placement IDs, including environmental effects.
- Producer: `src/Service/Generation/CanonicalRoomProjectionService.php:177`;
  transform core: `src/Geometry/RoomPlacementTransformer.php:86`.
- Spatial form: union of transformed room footprints. One room template
  can legitimately appear more than once.
- Open: source-room versus instance H3 frame and region geometry; do not
  conflate authored dungeon regions with already implemented world geography.

### O03 - Authored actors and runtime actors/participants/followers

- Source: `config/schemas/room_placement_instance.schema.json:15` allows
  actor/item/obstacle/trap/hazard placements.
  `config/schemas/entity_instance.schema.json:23` has a narrower runtime
  enum; players also arrive through runtime sync.
- Persistence: actor `position_h3` at
  `dungeoncrawler_content.install:1373`; runtime writer
  `src/Service/CampaignCharacterRuntimeSyncService.php:2037`.
- Other boundaries: `src/Service/CharacterStateService.php:1823` writes
  H3 with position; `src/Service/CampaignCharacterRuntimeResolverService.php:859`
  resolves placement; follower handling begins at
  `src/Service/CampaignCharacterRuntimeSyncService.php:2688`.
- Consumer: `src/Service/MapVisualStateProjector.php:1255` occupants;
  encounter participants are also effect candidates.
- Open: full writer closure and reference mappings. Consult
  `docs/ACTOR_AUTHORITY.md:50` and
  `tools/actor-authority/writer-register.json` before any actor edit.

### O04 - Placed items, props, furniture, buildings, and obstacles

- Source: `config/schemas/placeable_object_definition.schema.json:12`
  families; footprint at
  `config/schemas/placeable_object_definition.schema.json:17`;
  UUID/anchor/footprint/facing/elevation in
  `config/schemas/room_placement_instance.schema.json:7`.
- Producer: `src/Service/RoomEditorService.php:3171` bulk placement and
  `src/Service/RoomEditorService.php:3283` bulk movement;
  canonical campaign contents builder at
  `src/Service/Generation/CanonicalRoomProjectionService.php:576`.
- Consumer: `src/Service/MapVisualStateProjector.php:1066` authored objects;
  `src/Service/MapVisualStateProjector.php:1123` entity-derived objects.
- Open: legacy authored-object IDs, projected duplicate identity, per-cell
  footprint coverage, and region-versus-individual representations.

### O05 - Ground loot, carried inventory, containers, and quest collectibles

- Source/storage: inventory instances in `dc_campaign_item_instances`.
  `src/Service/InventoryManagementService.php:1489` and
  `src/Service/InventoryManagementService.php:1527` drop/pickup by room.
- Additional writers: `src/Service/InventoryManagementService.php:944`
  transaction transfer; `src/Service/ContainerManagementService.php:64`
  creates containers; `src/Service/ContainerManagementService.php:331`
  destroys them.
- Quest producer: `src/Service/QuestTrackerService.php:389` materializes
  collect-objective items with room location and quest metadata.
- Spatial form: exact placed objects, room-only records, or contained items;
  these must not all become independent point markers.
- Map projection now omits room-only entities and interactables without a
  tactical hex instead of defaulting them to axial `(0,0)`; partial or
  malformed anchors fail explicitly. This does not resolve inventory
  drop/pickup anchors, stack splits, container spills, identity during
  transfer, or quest-item placement.
- Open: drop anchor and precision, stack splits, container spills, identity
  during transfer, and quest-item placement; room membership alone does not
  identify a tactical hex.

### O06 - Ports, connectors, doors, and navigation endpoints

- Source: `config/schemas/canonical_room_aggregate.schema.json:90` entry
  ports and `config/schemas/canonical_dungeon_aggregate.schema.json:93`
  port links.
- Persistence: H3 endpoints at `dungeoncrawler_content.install:1063`;
  writer `src/Service/ConnectorDefinitionService.php:79`;
  endpoint validation/resolution begins at
  `src/Service/ConnectorDefinitionService.php:1220`.
- Consumer: `src/Service/RuntimeGraphAssemblerService.php:806`;
  visual normalization begins at
  `src/Service/MapVisualStateProjector.php:410`.
- Open: endpoints versus corridor/path extent; locked/secret/one-way state;
  cross-level traversal versus geometric proximity. Do not manufacture
  unsupported portal types from the current port-link enum.
- Reuse existing entrance/exit links and their endpoint anchors as navigation
  waypoints. They retain their owner identity and existing discovery policy;
  their H3 membership is derived. They are shortcuts, not prerequisites for
  walking between adjacent districts or between a room and its container.
  Cross-context quick travel remains unimplemented.

### O07 - Room-authored interactables

- Source: `config/schemas/room.schema.json:512`.
- Consumer: `src/Service/MapVisualStateProjector.php:326` accepts strings
  and structured entries and supplies coordinate defaults for some entries.
- Spatial form: mixed room-level descriptions and positioned interactables.
- Open: which producer supplies a stable ID and exact location; unpositioned
  text is not proof of a real object at axial zero.

### O08 - Traps and hazards

- Sources: canonical placement families at
  `config/schemas/room_placement_instance.schema.json:15`;
  runtime content references at
  `config/schemas/entity_instance.schema.json:34`.
- Producer: canonical campaign contents projection at
  `src/Service/Generation/CanonicalRoomProjectionService.php:576`.
- Consumers: `src/Service/MapVisualStateProjector.php:1631` categorizes
  hazards; mixed target selection at
  `src/Service/EffectAreaTargetResolverService.php:128`.
- Open: source shapes, activation/detection state, triggers, hidden
  footprints, and consistent identity across runtime representations.

### O09 - Effects, auras, zones, and environmental modifiers

- Storage/writer: `src/Service/EffectInstanceService.php:140` writes source,
  target scope/ID, campaign/encounter context and expiration policy into
  `dc_effect_instances`.
- Existing adapter scopes in `dungeoncrawler_content.services.yml:1285`
  through `dungeoncrawler_content.services.yml:1349`: participant, actor,
  item, object, hazard, hex, room and zone. Registry:
  `src/Service/EffectTargetAdapterRegistryService.php:36`.
- Geometry consumer: `src/Service/EffectAreaTargetResolverService.php:26`
  handles burst, emanation, cone and line; candidate collection at
  `src/Service/EffectAreaTargetResolverService.php:128`.
- Lifecycle: `src/Service/EffectLifecycleService.php:43`,
  `src/Service/EffectLifecycleService.php:64` and
  `src/Service/EffectLifecycleService.php:84`.
- Open: which effects inherit a host extent, which own geometry, how zone
  identity resolves to geometry, and cross-room/vertical candidate coverage.
  An adapter named "zone" is not proof of a complete zone placement model.

### O10 - Light sources and visibility-affecting terrain

- Source: `config/schemas/canonical_room_aggregate.schema.json:30`
  requires lighting/light_sources; entries are generic objects.
  Environmental effect entries are also generic objects at
  `config/schemas/canonical_room_aggregate.schema.json:42`.
- Projection: room lighting and cell overrides feed visual state;
  `src/Service/Generation/CanonicalRoomProjectionService.php:564`
  carries environmental effects in layout.
- Open: emitter ID/anchor/range/vertical contract, attached versus detached
  sources, and schema precision. Light impact may intersect the scope while
  its source anchor is outside.

### O11 - Fog, discovery, combat markers, and quest/location references

- State: `src/Service/RoomStateService.php:44` reads visible hexes and
  filters entities; `src/Service/RoomStateService.php:196` writes versioned
  room state. `src/Service/RoomRuntimeStateStore.php:31` stores durable
  gameplay state separately.
- Presentation: `js/v2/canvas/HexFogOfWar.js:99` derives a client fog overlay.
  Quest exit projection at `src/Service/MapVisualStateProjector.php:918`
  is covered by the projector's quest-destination tests.
- Spatial form: derived knowledge/markers or references to existing
  topology/actors, not automatically independent placement rows.
- Open: viewer-specific versus campaign-shared knowledge, live versus
  remembered data, marker identity, and filtering before aggregates.
  Resolved as a policy specification in `H3_SPATIAL_POLICY_CONTRACT.md`
  PL01-PL03: current knowledge is campaign-party-shared; remembered
  observations are separate snapshots, not live tracking. Runtime
  ownership/schema and cutover remain P8.1.

### O12 - Room backgrounds, source maps, and generated visual assets

- Source-map projection: `src/Service/MapVisualStateProjector.php:202`;
  validation near `src/Service/MapVisualStateProjector.php:1996`.
- Consumer: `js/v2/canvas/HexCanvas.js:473` and
  `js/v2/canvas/HexCanvas.js:525`; render-generation state and disposal must
  be included in the future scope lifecycle.
- Spatial form: assets attached to a room extent and alignment transform,
  not freestanding actors.
- Open: coarse-level asset eligibility, shared-resource ownership and
  off-scope asynchronous asset completion.

## Findings and newly identified dependencies

- F01: sparse schema defaults still say res13 while active projection
  declares res14. Evidence: `dungeoncrawler_content.install:2653`,
  `dungeoncrawler_content.install:2680`, and
  `src/Service/Generation/CanonicalRoomProjectionService.php:21`.
  Resolve in P2.2; source defaults do not prove live row resolutions.
- F02: H3 is described as authoritative but not schema-required in entity
  placement. Evidence: `config/schemas/entity_instance.schema.json:54`
  versus `config/schemas/entity_instance.schema.json:97`. P2.1/P8.1 must
  reconcile authoring/runtime schema boundaries, not tighten them blindly.
- F03: sparse campaign-room projection transforms q/r but retains input H3.
  Evidence: `src/Service/Generation/CanonicalRoomProjectionService.php:430`
  and E02 below. P2.2 must resolve the shared frame before the matrix drives
  neighboring-room loading.
- F04: authored hex-object IDs may depend on location and list order.
  Evidence: `src/Service/MapVisualStateProjector.php:1082`. P2.1 needs
  stable instance provenance before deltas or persistent selections.
- F05: interactable text/defaulted positions are mixed with exact objects.
  Evidence: `src/Service/MapVisualStateProjector.php:326`. P1.2/P2.1
  must classify and migrate producers; no synthetic zero-coordinate repair.
- F06: quest collectibles and drop/pickup APIs can specify only room
  location. Evidence: O05. Add explicit precision/placement requirements
  before indexing them as exact objects (P2.1, P3.3, V03, V15).
- F07: projection readiness infrastructure already exists. Evidence:
  `src/Service/H3ProjectionLedgerService.php:27` uses campaign/dungeon/
  graph-version keys; `src/Service/H3ProjectionQueueService.php:117`
  provisions the launch slice. Reuse/reconcile readiness; do not introduce
  another H3 hydration queue without retiring the existing responsibility.
- F08: the actual effect scope set exceeds actors. Evidence: O09 and its
  room/zone/hex adapters. P4.1 must cover all adapter scopes and avoid
  turning every effect record into its own point placement.
- F09: projection uses a dungeon-hashed origin and a 2.2-meter axial sizing
  constant, while dungeon authoring specifies five-foot tactical hexes.
  Evidence: `src/Support/H3SpatialHelper.php:13`,
  `src/Support/H3SpatialHelper.php:127`, and
  `config/schemas/canonical_dungeon_aggregate.schema.json:23`.
  P2.2 must specify unit/frame semantics and strategic-world linkage;
  approximate H3 dimensions cannot silently become game distances.
- F10: gameplay v2 replaces runtime bundles and has its own canvas/fog
  lifecycle. Evidence: runtime route above. P6 migration must target v2;
  old-client additive behavior cannot be treated as the whole current system.
- F11: the shared H3 helper's FFI declaration currently exposes only
  `latLngToCell` and `gridDistance`, not parent, disk or polygon coverage
  operations. Evidence: `src/Support/H3SpatialHelper.php:39`. P3.1 must
  specify the required extension to this shared boundary, including input
  validation and native error handling; do not introduce a parallel H3 bridge.
- F12: admin/GM generic table mutation, import, campaign deletion and
  read-time materialization can bypass a placement-only hook. Evidence:
  generic paths and hydration writers in `H3_SPATIAL_MUTATION_AUDIT.md`.
  New P2.4/V17 requires one mutation/invalidation authority before indexing.
- F13: participant persistence deletes/recreates rows, while full item
  transfers preserve identity and partial transfers create another instance.
  Container destruction relocates descendants. Evidence: actor/inventory
  sections of the mutation audit. P2.1/P2.4/V03/V17 must cover logical
  identity and inherited placement, not only direct point updates.
- F14: publication paths disagree about transformed-instance H3: dungeon
  editor rebuilding recomputes it, while campaign sparse-room projection
  retains source H3. Evidence: mutation audit publication section and E02.
  This strengthens F03; P2.2 must reconcile the existing paths before
  matrix backfill. Neither path is declared authoritative by this audit.
- F15: campaign room materialization uses source `placement_id` as runtime
  `room_id` and rejects an existing campaign key. Contents retain source
  object `instance_id`. Evidence:
  `src/Service/Generation/CanonicalRoomProjectionService.php:195` and
  `src/Service/Generation/CanonicalRoomProjectionService.php:613`.
  Repeated instantiation of the same dungeon cannot rely on these source
  IDs alone. P2.1 I02/I03 specifies immutable runtime bindings; P8.1/ID-E01
  implements them, with V03 repeated-room/dungeon and replay cases.
- F16: visual actor deduplication prefixes identity with current room and
  may use source/owner rather than instance references. Evidence:
  `src/Service/MapVisualStateProjector.php:1568`. I01/I03/I07 requires a
  stable actor reference across movement; ID-E02/ID-E06 and V03/V12 must
  migrate roster/token/selection together rather than only adding a matrix ID.
- F17: `ActorRuntimeStateStore` persists full entity/placement overlays,
  and coordinator/bootstrap consumers read them. Evidence:
  `src/Service/ActorRuntimeStateStore.php:97`,
  `src/Service/CoordinatorRuntimeReadService.php:203`, and audit A06.
  The existing actor contract's D22 retires duplicate actor facts from this
  lane. P2.4/P8.1 must honor that decision before spatial consumers cut over;
  the matrix cannot become a third source of actor truth.
- F18: conversion authors H3 using the source room ID as projection seed.
  Evidence:
  `src/Service/ModuleConversion/ModuleConversionReleaseService.php:2624`.
  Reconcile this producer with dungeon-seeded and preserved-H3 paths in
  P2.2/V04; do not make a conversion-specific spatial index.
- F19: container rows use `location_type=container` both around container
  creation and child ownership; some mutations predicate only on item ID
  despite campaign-scoped uniqueness. Evidence:
  `src/Service/ContainerManagementService.php:104`,
  `src/Service/ContainerManagementService.php:345`,
  `src/Service/InventoryManagementService.php:2615`,
  `dungeoncrawler_content.install:1857`. I05/I06 specifies one typed host
  edge and campaign-bound operations; ID-E04/P2.4/P8.1 + V03/V17 covers
  ambiguity, cross-campaign duplicates, cycles and inherited placement.
- F20: missing connector IDs are derived from dungeon/room endpoints and
  kind, collapsing same-kind parallel links and changing on endpoint edits.
  Evidence: `src/Service/ConnectorDefinitionService.php:786`.
  I03/ID-E05 requires persisted creation identity, not rederivation on edit.
  P8.1 and V03 must preserve existing unambiguous IDs and reject ambiguous
  legacy bindings rather than blindly rekey all connectors.
- F21: at five-foot tactical center spacing, multiple tactical cells share
  one res14 cell. E04's 441 centers occupy 198 res14 cells. C01 explicitly
  supersedes H3-only tactical identity with stable room-owned cell references;
  CO-E01/CO-E03/CO-E04 and P8.1 own migration, with V04 ambiguity cases.
- F22: geometric cell membership at a coarser resolution can differ from
  hierarchical parent lineage. E04 observed 29 direct13/parent14 differences.
  C06 requires point-derived anchors and G04/G05 direct-resolution coverage;
  P3.1/P3.2 + V04-V06 must not use parent-only geographic queries.
- F23: current installed native library lacks the experimental overlap APIs
  originally selected by G04; ordinary center filling remains insufficient
  for complete footprint discovery. E05 records that historical capability
  gap. P3.1 qualification E06 found empirical native bounding factors and
  respecified G04-G06 to certified envelopes for all geometry. Experimental
  fill is no longer required runtime capability; MX02/MX03/MX05 define
  matrix/enclosure/query truth and P8.1 owns native/GMP rollout.
  No native upgrade or new runtime FFI bridge was performed.
- F24: some placement lookups select an H3/axial match without complete
  instance/frame context; actor sparse resolution also caps enumeration at
  256 rows and can return a first cell. Evidence:
  `src/Service/CampaignCharacterRuntimeSyncService.php:2483` and
  `src/Service/ConnectorDefinitionService.php:1250`.
  C02/C07 and CO-E03/CO-E04 require explicit cell/context bindings and
  ambiguity rejection. V04/V16 must cover duplicate H3 and repeated levels;
  a first-row result is not migration evidence.
- F25: enqueue is explicitly disabled and the queue-named service provisions
  launch scopes synchronously, but its cron worker remains registered.
  Evidence:
  `src/Service/H3ProjectionQueueService.php:40` and
  `src/Service/H3ProjectionQueueService.php:117`,
  `src/Plugin/QueueWorker/H3ProjectionHydrationQueueWorker.php:42`.
  M01/M05/M08 and MU-E01/MU-E06 retain one synchronous mutation-time core
  and write-free normal scope reads. P8.1 retires the worker and dispositions
  pending legacy items; disabled enqueue is not proof the queue is empty.
- F26: readiness currently checks graph/room tokens, while graph versions
  hash room/connection timestamps and do not certify every actor/item/effect.
  Room state also uses a second-granularity expected timestamp. Evidence:
  `src/Service/H3ProjectionLedgerService.php:173`,
  `src/Service/GraphVersionService.php:63`,
  `src/Service/RoomStateService.php:196`.
  M04/M09 and MU-E01/MU-E07 require complete revision/manifest identity;
  P3.1/P5.1/P8.1 select physical/isolation/wire contracts, with V07/V17.
- F27: current transfer IDs are generated per call, and container destruction
  commits through its own transaction boundary. These do not prove stable
  replay or composition with actor/effect/index publication. Evidence:
  `src/Service/InventoryManagementService.php:954` and
  `src/Service/ContainerManagementService.php:331`.
  M05/M07 and MU-E03/MU-E04/MU-E09 require verified outer transactions,
  locking, receipts and failure/retry cases before index implementation.
- F28: absolute effect expiry changes eligibility as time advances, even
  without a database revision. Evidence:
  `src/Service/EffectInstanceService.php:307`, `:386`, `:409`.
  M09/MU-E05/MU-E07 requires one evaluation time, expiry-aware cache validity
  and owner-governed duration events; P4/P5 and V07/V09/V17 must cover it.
- F29: the unified ObjectStateService is a read gateway, not a universal
  placed-object writer; materialized room contents and direct hazard
  snapshots currently occupy different lanes. Evidence:
  `src/Service/ObjectStateService.php:18`,
  `src/Service/Generation/CanonicalRoomProjectionService.php:101`,
  `src/Controller/CampaignEntityController.php:668`.
  M02/M08 and MU-E02/MU-E06 select the existing room command boundary and
  one room-owned instance home for non-actor/non-item placement/state,
  retiring the competing mutable hazard snapshot. This is target ownership,
  not a claim that the new commands exist.
- F30: pinned H3 4.6.0's `polyfill.c:32-49` explicitly derives cell/child
  bounding factors empirically. Passing bounded overlap tests is not our
  analytic enclosure proof. E06 and the pinned upstream link record this;
  G04-G06/MX01-MX03 select one certified-envelope index for every geometry,
  with direct H3 anchor conversions and no descendant coverage explosion.
- F31: native insufficient-output failure can leave partially written
  buffers. E06 observed `E_MEMORY_BOUNDS=14` with nonzero output. MX-E02
  must discard all native output on any failure, never publish partial data.
- F32: certified normalization/predicates require exact rational/interval
  arithmetic; PHP GMP is absent on this host. MX03 selects GMP at the
  existing shared boundary, not a parallel geometry/effect engine.
  P8.1 must declare/provision it and prove stored-double/isolation behavior
  before activation. No extension was installed during qualification.
- F33: current discovery/visibility is campaign-room shared, not
  audience/context addressed. `RoomStateService::getState/setState`
  (`src/Service/RoomStateService.php:44,196`) stores visible hex IDs and
  exploration in room fog state; `CampaignAuthorizationService`
  (`src/Service/CampaignAuthorizationService.php:23,30,61`) grants equal
  member capabilities and treats mode as a preference. These fields do not
  establish per-user sight or remembered-object snapshots. PL01 preserves
  campaign-party semantics and requires typed context/audience knowledge
  revisions under the existing owner; P8.1 must migrate keys/data and retire
  ambiguous legacy state rather than invent individualized knowledge.
- F34: current empty-visibility projection is not a fail-closed scope policy.
  `RoomStateService::getState` only filters layout/objects when the visible
  list is nonempty and applies separate detected/hidden checks;
  `MapVisualStateProjector::normalizeRoomState` defaults active-room
  discovery/visibility (`src/Service/MapVisualStateProjector.php:285`).
  PL02 requires authorization and audience filtering before aggregation, with
  empty/unknown visibility never interpreted as permission to disclose all
  geometry. P4.2/P5.2 must replace this legacy assumption.
- F35: runtime room-instance identity must replace source placement identity
  in campaign storage. `dc_campaign_rooms` currently has unique
  `(campaign_id,room_id)` and canonical projection materializes source
  `placement_id` as `room_id` (`src/Service/Generation/CanonicalRoomProjectionService.php:195,613`).
  P8.1 assigns each runtime room a persisted UUID, keeps source room/
  placement/version provenance separately, and adds a level context; every
  lookup must migrate to the runtime binding before repeated-instance
  scopes are enabled.
- F36: migration DDL and data publication cannot share a rollback promise.
  Installed Drupal 11.4.11 evidence is in
  `/var/www/html/dungeoncrawler/web/core/modules/mysql/src/Driver/Database/mysql/TransactionManager.php`,
  `.../mysql/Schema.php::createTableSql`, and
  `/var/www/html/dungeoncrawler/web/core/lib/Drupal/Core/Database/Transaction.php`:
  DDL commits implicitly, schema table creation does not emit SQL foreign-key
  constraints, and root transaction lifetime is tied to the transaction
  object's destructor. `ContainerManagementService::destroyContainer` drops
  its handle before child writes (`src/Service/ContainerManagementService.php:331`).
  P8.1 separates schema expansion, explicitly validates references and
  retains outer transaction handles; acceptance must be repeated for the
  supported Drupal 10.3 and 11.4 runtimes.
- F37-F39 and F42-F43 include historical infrastructure observations, not
  H3 implementation prerequisites. Repository layout and deployment are out
  of scope under the user's 2026-12-04 direction. Numeric H3 capability is
  retained only as focused implementation acceptance work.
- F37: a safe implementation workspace exists at the tracked
  monorepo-owned `sites/dungeoncrawler/web/modules/custom/dungeoncrawler_content`;
  the target module path is clean and is not the path loaded by Drupal
  directly. The live module path is a symlink to the public checkout.
  `.github/workflows/deploy.yml` rsyncs the monorepo module source to the
  production modules directory and then runs Drupal updates/cache rebuilds.
  This resolves the source-edit workspace question, not release safety: no
  deployment was triggered, and the symlink/dirty public checkout must be
  reconciled before any production deployment.
- F38: module deployment does not provision the selected native H3 artifact
  or PHP GMP. The inspected workflow conditionally installs Composer
  dependencies and runs Drupal updates/cache rebuilds; it contains no PHP
  extension/native-library installation or PHP-FPM restart step. The active
  PHP GMP absence was observed at the time. This historical deployment
  observation is not an implementation gate.
- F39: the non-served monorepo workspace and production-loaded module are not
  at the same implementation baseline. The live module symlink resolves to
  `/home/ubuntu/forseti.life/dungeoncrawler-content`, while the monorepo source
  is `copilot-hq/sites/dungeoncrawler/web/modules/custom/dungeoncrawler_content`.
  Read-only comparison found different `RoomStateService.php` and
  `HexMapController.php` contents; the public checkout also contains
  `MapVisualStateProjector.php`, `CampaignAuthorizationService.php`,
  `EffectAreaTargetResolverService.php` and a projector test absent from the
  monorepo module. The public checkout has extensive uncommitted changes.
  Since `deploy.yml` rsyncs monorepo sources to the live modules destination,
  The former P0.1 prerequisite is superseded and outside this effort.
  No deploy was triggered.
- F40: `combat.resolution_envelope.v1` in `GameShell.js` is combat movement
  resolution, not an H3 display level. `canvas:zoom-changed` is camera scale.
  P7.1 must not bind either control to scope requests. The hidden HUD zoom
  span is not the resolution selector.
- F41: native map loading and room-scene image loading are separate paths.
  `GameShell.loadRuntimeStateBundle` requests `/api/map/visual-state` with a
  `display_resolution`; `HexMapController` resolves the authorized actor's
  native H3 scope and passes it to `RuntimeGraphAssemblerService`. The
  `room_scope_depth => 1` option is still supplied, but the assembler uses
  `h3_scope` to select native-scope rooms and cells. Separately,
  `GameShellFetchBridge.loadRoomView` requests the room's `view-image`, with a
  campaign/room cache key; that image cache is not the H3 map cache and cannot
  satisfy an H3 resolution, actor, chunk, or snapshot change. There is no
  per-chunk H3 cache or selective eviction: an r11 crossing clears the entire
  prior display while the replacement loads. See
  `H3_SPATIAL_CLIENT_LIFECYCLE.md`.
- F42: the loaded module and the monorepo module copy are not peers.
  Read-only counts: 3,591 vs 782 files, 298 differing, 2,831 loaded-only,
  22 monorepo-only, as observed on 2026-12-03. With no `--keep-dirlinks`,
  deploy rsync would replace the live module symlink with an incomplete
  directory, not overwrite the checkout through it. A dry run and isolated
  fixture establish the symlink behavior. Disposition:
  `H3_SOURCE_PARITY_DISPOSITION.md`. No production copy or deploy.
- F43: system libh3 is 4.1.0 on the soname `H3SpatialHelper` already loads.
  Its header uses `uint32_t H3Error`; the helper cdef says `int`. CLI FFI is
  loaded and CLI GMP is not. Apache is mod_php, not php-fpm. The
  `h3-geolocation` tree is an unrelated Python pipeline. Path:
  `H3_RUNTIME_PROVISIONING_PLAN.md`. No package or library was installed.
- F44: the proposed generalized matrix conflicts with its own atomic
  publication budgets if it stores one geometry per tactical cell. The
  measured proxy has 19,455 unique cells (`H3_DISTRICT_CHUNK_PLAN.md`); the
  matrix specifies sixteen conversion rows per geometry and caps one
  publication at 256 changed geometries and 65,536 derived rows. This
  conditional arithmetic does not apply to the MVP's existing sparse native
  H3 cell mapping, which remains the only map-cell index. The geometry matrix
  and its cutover are deferred; this conflict is not a P9.1/P8.1 MVP blocker.
  The arithmetic is not an implementation or runtime measurement.
- F45: the district editor now permits zero or one street and rejects
  multiple street placements in `DungeonEditorService::validateAggregate`.
  District troubleshooting still suggests growing one street
  (`src/Service/EditorGm/DungeonValidationTroubleshootingGuide.php`), while
  `StorylineAuthoringDraftService::validateDraft` consumes dungeon hierarchy
  validation (`src/Service/StorylineAuthoringDraftService.php:1316,2382`).
  P9.2 must reconcile these existing authorities for separate r9 district
  dungeons and propagate actionable spatial findings; P9.3 covers Absalom's
  redesign. H3-aware validation is not yet implemented.

## Offline validation observations

E01-E05 exercised existing code without Drupal bootstrap, network requests
or application-database access. E06 downloads only the public H3 dependency
for an isolated build and uses an in-memory SQLite geometry table. None
accesses Drupal data, changes production rows or installs native libraries.
These are bounded observations, not proof of the complete runtime model.

### E01 - Axial neighbors versus H3 steps

- Require `src/Support/H3SpatialHelper.php` in PHP with existing FFI/libh3.
- Dungeon seed: original synthetic string `scope-probe`.
- For q and r in [-4, 4], project with `projectAxialHexToLatLng`, then call
  `latLngToH3Index(..., 14)`.
- Compare each cell with offsets (1,0), (0,1), (1,-1) using `h3GridDistance`.
  Neighbor endpoints can be one cell outside the 81-origin sample.
- Observed: 81 distinct res14 cells for 81 origins. Of 243 adjacent tactical
  pairs, 63 were H3 distance 1 and 180 were H3 distance 2.
- Conclusion: tactical neighbors are not necessarily H3 neighbors.
  This does not prove a universal maximum distance or collision-free mapping.

### E02 - Repeated-room source H3 survives translation

- Require H3 helper, `RoomPlacementTransformer`, and
  `Generation/CanonicalRoomProjectionService`; instantiate the latter
  without database dependencies.
- Input room: one hex at (0,0), using E01's generated res14 index for (0,0).
- Call `buildPublishedCampaignSparseH3Room` for `placement-a` at origin
  (0,0), rotation 0, and `placement-b` at origin (100,0), rotation 0.
- Observed output q/r: (0,0) and (100,0). Both retain identical
  `h3_index_res14` value `8e754e64d2d1aaf`.
- Conclusion: these source H3 values alone cannot distinguish the two
  transformed locations in a common level-distance query. This does not
  claim a particular production campaign is affected or prescribe a repair.

### E03 - Offline projection and resource baseline

[Baseline recipes, hashes, measurements and reproduction](H3_SCOPE_BASELINE.md)
cover small/repeated rooms, a rotated multi-cell building, dense district
and mixed effects. This exercises the current pure visual projector, not
scope API behavior, browser resource ownership or effect execution.

### E04 - Five-foot cell collisions, geometric lineage and transforms

The full original runnable PHP recipe is in
[the coordinate contract](H3_SPATIAL_COORDINATE_CONTRACT.md).
It uses the existing helper/native library and shared transform fixtures
without Drupal, database, network or persistent writes.

- Flat-top circumradius 2.2 meters means adjacent-center spacing
  3.810511776652 meters, not the gameplay step of 1.524 meters.
- A 21-by-21 original tactical sample at five-foot center spacing occupies
  198 res14 cells, with 148 collision groups. Three centers `(-10,-9)`,
  `(-9,-10)`, `(-9,-9)` share `8e754e64d2dc587`.
- Direct res13 point indexing differs from parent-of-res14 for 29 centers.
  At `(-10,-2)`: res14 `8e754e64d2d12af`, parent `8d754e64d2d12bf`,
  direct res13 `8d754e64d2d123f`.
- All 240 existing shared transform vectors passed forward/inverse and
  rotated-port checks.

These are counterexamples to uniqueness/parent-containment assumptions,
not a density bound, world-location claim, proof of new projection behavior
or acceptance of the future index.

### E05 - Native coverage capability gap

Read-only command on the current host:

```bash
nm -D /lib/x86_64-linux-gnu/libh3.so.1 |
  grep -E ' (cellToBoundary|cellToParent|gridDisk|isValidCell|getResolution|polygonToCellsExperimental|maxPolygonToCellsSizeExperimental)$'
```

The first five symbols were exported; neither experimental polygon symbol
was present. The existing PHP helper declares only point indexing/distance.
[Official H3 region API semantics](https://h3geo.org/docs/api/regions/)
distinguish ordinary center-fill from experimental overlap/overlap-bbox.
This was the original G04 selection. P3.1/E06 respecified it to certified
all-geometry envelopes; the missing experimental exports are not now a
runtime prerequisite and are not grounds for center-fill substitution.

### E06 - Pinned native and certified-envelope qualification

[Full provenance, ABI, commands, findings and limits](H3_SPATIAL_NATIVE_QUALIFICATION.md)
and the original durable test record an isolated official H3 4.6.0 build.
The live native library hash was unchanged.

- 232 geometry fixtures across 29 contexts plus 35 local-domain cases.
- 9,223 bounded oracle cell/support pairs; no missing envelope candidates
  or observed native flag-3 sample misses; 29 center-fill counterexamples.
- Boundary sizes 5, 6, 7, 8 and 10; exact-rational contact/hole oracle.
- Seven signed projection interval cases, including zero and +/-10 km;
  strict outward expansion and certified pi bounds.
- 9,223 in-memory SQL envelope comparisons and 267 bit-exact SQLite
  envelope round trips, not deployed-database qualification.
- Empirical native bounding factors prompted explicit G04-G06 refinement,
  not a fabricated global native proof or runtime error-triggered alternative.
- Native error checks and a 5,411,854-slot estimate without allocating that
  output demonstrate bounds/error obligations, not production capacity.

This is finite offline evidence plus MX03's enclosure argument, not PHP/GMP,
deployed-database, workload or cutover acceptance.

## P1.2 closure checklist

- [x] Enumerate exact write sites, dynamic/indirect obligations and consumers
  for each O entry, including imports and generated-content writers.
- [x] Map entity, actor, participant, item and placement IDs without conflating
  shared templates and campaign instances.
- [x] Trace move/rotate/reflow/transfer/destroy/expire events for host and
  dependent footprints, zones, assets and knowledge.
- [x] Classify room-only items/interactables and missing required anchors.
- [x] Define whether a candidate is exact placement, coarse extent, inherited
  location, derived presentation, or explicitly out of scope.
- [x] Classify identified producer classes or assign explicit downstream
  contract/migration owners and validation before marking P1 complete.

Evidence: mutation audit A01-A07, its exact-site appendix and O01-O12 lifecycle
dispositions; identity contract I01-I07/ID-E01-ID-E07. These checked discovery
items do not assert migrations, runtime tests or live-row repairs completed.

## First edit requirements identified, not authorized or implemented

- P2/P8: resolve the coordinate frame in the existing projection core before
  matrix backfill or neighboring-room queries.
- P2/P8: align exact runtime placement validation with the schema boundary.
- P2: remove dependence on mutable position/list-derived instance identity
  at its originating producer, not with a second renderer identity scheme.
- P2/P3: define exact versus room-only placement at inventory/quest writers.
- P4/P5: integrate existing effect adapters and knowledge authority rather
  than duplicate targeting or trust client fog.
- P6/P7: extend v2 bundle/canvas lifecycles and import versioning when those
  chunks become ready; do not retrofit only the old `hexmap.js`.
- P2.4/P3/P8: reconcile all managed mutation paths and inherited invalidation
  before enabling the derived matrix. Read-time repair is not a substitute.
