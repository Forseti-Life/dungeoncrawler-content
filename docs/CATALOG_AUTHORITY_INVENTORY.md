# Catalog Authority Inventory (Q04)

Scope: objective-type options and their derived status modes, as the first
catalog slice for Q05–Q08. Every authority below is in
`/home/ubuntu/forseti.life/dungeoncrawler-content`.

Evidence is a read-only trace of current HEAD working tree (2026-12-16).
Line numbers identify the inspection point.

## 1. Authorities and owners

### A1. Seed options file

- **Path:** `config/objective_type_options.json`
  (`schema_version: objective-type-options-v1`).
- **Owns:** seven entries: `collect`, `kill`, `investigate`, `explore`,
  `escort`, `interact`, `composite`. Each entry carries:
  - `aliases`
  - `supports_children` (`escort` and `composite` are true)
  - `status_check` (`mode` count/flag/all_children, `metric`, target field
    names)
  - `object_contract` (required/optional/progress/target fields)
  - `default_completion_criteria` (`kind` count/flag/all_children plus
    defaults).
- **Readers:** `ObjectiveTypeService::loadObjectiveTypeRegistry()` at
  `src/Service/ObjectiveTypeService.php:414-430` (single direct reader).
- **Target:** Q05 import seed for `objective_types` and derived status modes.
  After import, this file becomes the import snapshot only; runtime authoring
  reads the catalog set. Keep the file only if `dc:catalog:import` needs a
  checked-in seed, or retire it once the catalog row is canonical.

### A2. Registry schema and contract validation

- **Paths:** `config/schemas/objective_type_options.schema.json`;
  `config/schemas/contract_registry.json:97-99` (contract
  `objective_type_options`).
- **Owns:** structural validation of A1.
- **Readers:** `StateValidationService::validateObjectiveTypeOptions()`
  (`src/Service/StateValidationService.php:4311-4315`), called from
  `ObjectiveTypeService::withStorylineObjectiveTypeSource()`
  (`src/Service/ObjectiveTypeService.php:51`) and from schema-contract
  audit paths (`StateValidationService.php:4314`).
- **Target:** Q05 validates imported entries against the same contract shape
  (or a catalog-entry contract) before insert. The contract registry entry
  stays as structural validation, not an option authority.

### A3. Draft authoring schema enum

- **Path:** `config/schemas/storyline_authoring_draft.schema.json:925-930`.
- **Owns:** the accepted `objective.type` enum for saved drafts:
  `collect`, `kill`, `investigate`, `interact`, `explore`, `escort`.
- **Readers:** draft save/validation in
  `StorylineAuthoringDraftService::validateDraft()` and the storyline
  builder's schema-driven validation. The builder JS itself contains no
  hardcoded objective-type list; it sends collected `objective_entries`
  rows (`js/gm-storyline-builder.js:406`, `:1625-1694`) and the server
  schema decides validity.
- **Target:** Q05 adds an `ObjectiveTypeAuthorityParityTest.php` parity test
  between this enum and the canonical catalog set so drift fails loudly.
  Q08 removes `composite` from authoring acceptance if D1 rejects it, or
  keeps it once qualified. Q06 updates the schema to the unified
  goal/approach/objective model; until then this enum remains a second
  authority and must stay parity-checked.

### A4. ObjectiveTypeService (live reader, pin writer, evaluator)

- **Path:** `src/Service/ObjectiveTypeService.php`.
- **Owns:**
  - loading A1 (`loadObjectiveTypeRegistry`, 414-430)
  - option/definition lookup with alias resolution
    (`getObjectiveTypeOptions` 61-65, `getObjectiveTypeDefinition` 70-90)
  - draft validation helpers (`validateObjectiveDefinition` 98-138,
    `validateObjectivePhases` 146-175, `assertObjectivePhases` 180-185)
  - legacy inference (`determineObjectiveType` 190-220: infers `composite`
    from children, and legacy aliases/signals `travel`→`explore`,
    `item`→`collect`, `destination`/`npc_id`→`escort`,
    `location`/`location_id`/`discovered`→`explore`,
    `target_count`→`investigate`, default `interact`)
  - nested objective extraction and target validation
    (`extractNestedObjectiveDefinitions` 225-238,
    `validateObjectiveResolutionTargets` 244-255; rejects
    `next_story_location`)
  - status-mode normalization/build/evaluation
    (`normalizeCompletionCriteria` 260-291,
    `buildDefaultCompletionCriteria` 296-322, `applyProgress` 327-352,
    `refreshCompletion` 357-382, `areObjectiveCollectionCompleted` 387-397)
  - storyline snapshot pin (`describeStorylineObjectiveTypeSource` 12-27,
    `withStorylineObjectiveTypeSource` 33-56, snapshot contract
    `storyline-objective-type-source-v1` with sha256 hash)
  - child lookup (`getObjectiveChildren` 402-409).
- **Readers/callers:**
  - `QuestGeneratorService` (`describeStorylineObjectiveTypeSource` 129,
    `getObjectiveTypeOptions` 1281-1285, `assertObjectivePhases` 2052,
    `determineObjectiveType` 2157/2949,
    `extractNestedObjectiveDefinitions` 3003,
    `normalizeCompletionCriteria` 3010,
    `buildDefaultCompletionCriteria` 3017)
  - `QuestTrackerService` (`applyProgress` 3598, `refreshCompletion` 3707,
    `normalizeCompletionCriteria` 3788; direct `target_count` handling at
    437/646/3060, target match 2713)
  - `StorylineAuthoringDraftService` (required dependency 148; source
    capture 1318-1325; validation 3515-3517; publish builder 5797-5800)
  - `StorylineQuestRecordBuilder` (definition lookup 105 and 151)
  - `StorylineGenerationService` (`assertObjectivePhases` 2001)
  - `StorylineManagerService` (task/objective validation 1801-2013,
    control chain 6794-7085, builder use 6955/7677)
  - `StorylineObjectManifestService` (pin emitted with manifest, 317)
  - `StorylineQuestGate`-adjacent tests and `StateValidationService`.
- **Target:** Q05 split this class: authoring path reads the canonical
  catalog set through `CanonicalCatalogService`; published replay path reads
  the pinned storyline snapshot only. Remove the empty-registry fallback
  (`loadObjectiveTypeRegistry` 423-430 returns an empty registry when the
  file is missing) and the silent fallback in `normalizeCompletionCriteria`
  (unknown kind falls back to the default) as hard failures with
  producer/consumer context. Legacy `determineObjectiveType` inference is
  retired after Q06 migration when every authoring row carries an explicit
  type.

### A5. StorylineQuestRecordBuilder field contract

- **Path:** `src/Service/StorylineQuestRecordBuilder.php`.
- **Owns:**
  - `TARGET_FIELDS` 18-25: allowed draft target fields per type and the
    canonical fields each fills:
    `collect` (item, location), `kill` (target, location),
    `investigate` (target, location), `interact` (target, location),
    `explore` (location), `escort` (destination, location).
    `composite` is absent.
  - `REQUIRED_CHECKS = ['request']` 32 (only valid for `interact`).
  - `rowErrors()` 137-208 uses `TARGET_FIELDS`, `REQUIRED_CHECKS`, and the
    registry definition (`default_completion_criteria.kind`, metric,
    required/target count rules) to reject malformed draft rows.
  - `objective()` 60-125 copies the row fields into canonical objective
    fields using the registry definition's default completion criteria.
  - `hasExpressibleType()`, `scopedQuestId()`, `questRecord()`.
- **Readers:** `StorylineAuthoringDraftService::buildCampaignDraftSource()`
  (1325), `publishTaskQuestRecords()` (5800), validation
  (`StorylineAuthoringDraftService.php:3517`), `StorylineManagerService`
  (`6955`, `7677`), tests.
- **Target:** Q05/Q06 derives target-field acceptance and required checks
  from the canonical catalog entry instead of these constants. Q07 verifies
  the published bridge uses the catalog contract. Until then this is an
  independent authority and can drift (see M1/M2).

### A6. Builder and other UI validation views

- **Paths:** `js/gm-storyline-builder.js`:
  - no hardcoded option list found; objective rows are generic fields
    (`objective_entries` key list at 406), sent at 1625-1694, and
    rendered/validated from server schema.
  - `renderQuestOutline()` 3759 onward renders goal/approach/objective
    card fields, not objective-type options.
  - touchpoint parser at 1536 accepts `event:TYPE:REF` by free text.
- **Other UIs:**
  - `src/Controller/StorylineExplorerPageController.php:3370-3375`
    hardcodes display verbs incl. `composite`.
  - `src/Controller/QuestGeneratorController.php:167,261` serves
    `objective_options` from `QuestGeneratorService`.
- **Target:** Q05/Q06 serve authoring options from the catalog through
  existing endpoints; Q08 qualifies or removes `composite` labels. No
  hardcoded list in builder JS to retire; keep it schema-driven. The
  explorer verb map and generator display copy are display-only and migrate
  to catalog labels in Q06/Q07.

### A7. Runtime handlers and type lists

- **Evaluator path:** `ObjectiveTypeService::applyProgress`/`refreshCompletion`
  dispatch on `status_check.mode` and `completion_criteria.kind`
  (`count`, `flag`, `all_children`), not on a type switch. Consumed by
  `QuestTrackerService` (3598/3707/3788).
- **Type-switched producers/validators:**
  - `QuestGeneratorService` objective field mapping: 1056-1079,
    1103-1125, 2169-2250, description text 2308-2314, 4525-4527.
  - `StorylineAuthoringDraftService::buildExecutionPreview` target anchor
    fields 3536-3538.
  - `StorylineGenerationService.php:678` player interaction list.
  - `StorylineManagerService.php:1806`, `:1958`, `:7317` player
    interaction lists (six types, no `composite`).
  - `StorylineExplorerPageController.php:2308` same six-type list;
    display verbs 3370-3375; anchor fields 3480-3490.
  - `QuestTouchpointService.php:387` and `:591` carry/pass
    `objective_type` in touchpoint payloads.
  - `RoomChatServiceQuestUpdateAndDiagnosticsTrait.php:503-527` special-cases
    `interact` for `direct_npc_dialogue` matching, then forwards the type.
  - `ActorAutoplayCoordinator.php:367`, `EncounterPhaseHandlerRouteExecutionSupportTrait.php:1395`,
    `ExplorationPhaseHandler.php:470`, `js/v2/panels/ChatPanel.js:3534`
    handle `interact` action paths (not option authorities; runtime action
    handlers keyed by type).
- **Target:** Q05 registers the handler identity for each status mode
  (`count`, `flag`, `all_children`) and rejects catalog entries with no
  executable handler at import. Q07 consolidates the runtime evaluator and
  published bridge on catalog/registry definitions. Type-switched helper
  lists are migrated to read catalog options; `composite`/`all_children`
  stays replayable via pinned snapshots.

## 2. Mismatches enabled by one authority only

- **M1 — `composite` exists in A1/A4/A7 but not in A3/A5/A6 lists.**
  `config/objective_type_options.json` defines `composite` with mode
  `all_children`, and `ObjectiveTypeService` evaluates it; but
  `storyline_authoring_draft.schema.json:925-930` rejects it, and
  `StorylineQuestRecordBuilder::TARGET_FIELDS` excludes it, so a draft row
  can pass neither save nor publish. `StorylineExplorerPageController` still
  labels `composite`. Composite lives only in runtime/legacy validators.
- **M2 — Target field lists differ.** `StorylineQuestRecordBuilder:18-25`
  maps `location` to `['location','location_id']`, while
  `StorylineAuthoringDraftService:3536-3538` accepts `collect` with `item`,
  `target`, `location_id`, `location` and other types with different
  combinations; the config `object_contract` declares its own required and
  optional fields. A draft accepted by one can be rejected by the other.
- **M3 — Six-type interaction lists exclude `composite`.** Four call sites
  (`StorylineGenerationService:678`, `StorylineManagerService:1806/1958/7317`,
  `StorylineExplorerPageController:2308`) duplicate the six playable types
  and can drift from A1 and A3.
- **M4 — Legacy inference and silent fallbacks in A4.** `determineObjectiveType`
  infers types from old field shapes (190-220); `normalizeCompletionCriteria`
  falls back to defaults for unknown kinds (260-291); the missing-file
  branch returns an empty registry (423-430). These mask contract errors and
  are two paths for the same rules.
- **M5 — History pin path vs live config path.** `describeStorylineObjectiveTypeSource`
  pins A1 into storyline metadata, while every reader can also fall back to
  live `config` loading. Replay must be able to rely on the pinned snapshot;
  currently only source-capture consumers use it.
- **M6 — Display copy duplicated.** Explorer verbs/descriptions and generator
  text are hardcoded and not derived from catalog labels; adding/renaming a
  type requires changing each path.
- **M7 — Draft schema enum is a second durable copy.** Even if all PHP reads
  the catalog, save-time draft validation in the schema still names the six
  types independently.

## 3. First migration slice (Q05–Q07)

Slice: **`objective_types` + derived status modes**. Each catalog entry
carries: `type_key`, `label`, `description`, `aliases`,
`supports_children`, `target_fields`/`object_contract`, `requires_checks`,
`status_check` (`mode`, `metric`, `target_field`), and
`default_completion_criteria`. Derived status modes are the
`status_check.mode` / `default_completion_criteria.kind` set:
`count`, `flag`, `all_children`; each must have a registered runtime handler
(`ObjectiveTypeService::applyProgress`/`refreshCompletion` branches).

Call sites to migrate or retire:

- **Q05 (catalog + import):**
  - `dungeoncrawler_content.install`: add `dc_canonical_catalog_sets` and
    `dc_canonical_catalog_entries`; `CanonicalCatalogService.php`;
    `CatalogCommands.php` `dc:catalog:import <set_key>`.
  - Import A1 into `objective_types`; validate contract (A2), handler
    registration, single current version.
  - `ObjectiveTypeService` reader split: authoring/catalog lookup reads
    `CanonicalCatalogService`; published replay uses pinned snapshot
    `storyline-objective-type-source-v1`. Retire the direct
    `config/objective_type_options.json` read at 414-430 and its
    empty-registry fallback.
  - Add `ObjectiveTypeAuthorityParityTest.php` (A3 enum ↔ catalog set) and
    parity for A5 `TARGET_FIELDS`/`REQUIRED_CHECKS` until Q06 migrates them.
  - Keep `dungeoncrawler_content_schema()`/install updates aligned with the
    existing schema pattern.
- **Q06 (unified authoring model):** migrate draft schema enum (A3) and
  `StorylineQuestRecordBuilder::TARGET_FIELDS`
  (A5), `StorylineAuthoringDraftService:3536-3538` anchor fields, and
  `determineObjectiveType` inference (A4) to the catalog contract. Retire
  the legacy inference only after a one-time draft migration proves no row
  relies on it. Update explorer/generator labels and six-type lists (M3/M6)
  to catalog labels/options.
- **Q07 (published bridge):** verify runtime evaluator and published bridge
  use catalog/pinned definitions for multi-objective completion;
  consolidate `ObjectiveTypeService` handler dispatch with
  `QuestTrackerService`; keep pinned-snapshot replay for published
  campaigns; remove superseded goal/way producers after callers migrate.
- **Q08 (composite qualification):** depends on D1 and Q05. If D1 approves
  nested representation, add `composite` to A3/A5 and catalog authoring
  options with nested refs and cycle/duplicate ownership tests; if D1
  rejects, remove it from new authoring options while preserving pinned
  snapshots and runtime replay.

## 4. Open decisions and constraints

- **D1:** composite nested representation (gates Q06/Q08). Until decided,
  preserve `composite` handling only in runtime replay paths; do not add new
  authoring acceptance.
- **D2:** draft save allows incomplete, rejects malformed/revision conflicts
  (Q06 migration).
- **D3:** collectible identity semantics (Q09–Q10).
- **D4:** six quest-type labels only after this inventory (Q04 evidence
  above: the six-type lists exist; label source is now listed).
- **D5:** GM-only completion record evidence (Q07).
- Constraint: one draft trustfully updated in place; no new authoring
  versioning or validation checks beyond this migration.


## 5. Q05 implementation record

- **Catalog storage:** `dc_canonical_catalog_sets` (PK `set_key` +
  `set_version`, `is_current`) and `dc_canonical_catalog_entries` (PK
  `set_key` + `set_version` + `entry_key`), schema helper
  `_dungeoncrawler_content_canonical_catalog_schema()` and update
  `dungeoncrawler_content_update_10290()` in
  `dungeoncrawler_content.install`.
- **Catalog service:** `CanonicalCatalogService` owns set publishing,
  validation, handler checks (`count`, `flag`, `all_children`), canonical
  SHA-256 hashing, unchanged-publish no-op, version patch bumps, atomic
  deactivate/insert, cache tag `canonical_catalog`, and seed import from
  `config/catalog/<set>.json`. Drush entry point:
  `dc:catalog:import objective_types` (`CatalogCommands`).
- **Seed:** `config/catalog/objective_types.json`
  (`schema_version: objective-type-options-v1`, 7 entries: collect, kill,
  investigate, explore, escort, interact, composite; composite deprecated).
- **Runtime reader:** `ObjectiveTypeService` now requires
  `CanonicalCatalogService` (`objective_type_canonical_catalog_missing` when
  absent). Authoring publishes a captured snapshot via
  `withStorylineObjectiveTypeSource()`; published replay reads that pinned
  snapshot, not the live catalog. The direct
  `config/objective_type_options.json` read and empty-registry fallback in
  `ObjectiveTypeService` are retired.
- **Authoring guard:** `StorylineAuthoringDraftService` hard-fails
  `storyline_objective_type_service_missing` when objective type service is
  absent.
- **Tests:** `CanonicalCatalogServiceTest` 6/6, 33 assertions;
  `ObjectiveTypeServiceTest` 7/7, 22 assertions;
  `ObjectiveContractAuditTest` 4/4, 243 assertions;
  `ObjectiveTypeAuthorityParityTest` 4/4, 9 assertions (recorded snapshot
  hash `460a12e681d01a9e921f8e6a61d33ad4adbcc63f4aa3cba7a1a1c01a19bd35a8`).
  Isolated SQLite unit tests stand in for the unavailable kernel suite.
- **Site verification:** catalog tables created on the dungeoncrawler site
  DB; `dc:catalog:import objective_types` published set version `1.0.0`
  with `source_hash` `a6b74d97626e334a04abd466e5469acbdbb16daf5467f6b95c703341892ec62c`
  and `is_current = 1`. Update `10289` remains pending and was not run.
- **Deferred:** Q06 migrates draft schema enum, builder target fields, anchor
  fields, inference, and six-type lists. Q07 bridges runtime evaluator and
  consolidates handler dispatch. Q08 waits on D1 for `composite`.
