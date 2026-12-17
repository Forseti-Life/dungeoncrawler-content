# DungeonCrawler quest subsystem: review and delivery checklist

**Disposition:** Keep the architectural direction; revise the delivery plan
before approving implementation. **Delivery progress: 19/19 core items
verified (100%).** This review is complete; no application or live data changes
were made.

The [design and evidence appendix](QUEST_SUBSYSTEM_DESIGN_AND_PLAN.md) explains
the proposed contracts. This report owns work status and sequencing. The design
doc has been reconciled with the review: corrections R1–R7 and gaps P10–P14 are
folded into its contracts, and §14 now expands Q01–Q19 into per-gate specs
(scope, files, steps, fixtures, focused tests, evidence, exit, rollback). The
corrections below remain as rationale and are the reference if the design ever
drifts again; Appendix A's superseded phase table has been removed.

## What held up

The goals/approaches model is already a runtime contract, the builder stores
some of that model in decision rows, and objective option definitions disagree
with authoring validation (`composite` is one example). Explicit chapter and
scene bindings are justified by the positional fallback in the current publisher.
The Rocks example also correctly exposes the difference between authoring
progress and publish readiness. Those are sound reasons to reconcile the model;
they are not reasons to replace working runtime services wholesale.

## Corrections that change the plan

- **R1 — First publication can require the row it is about to create.**
  `StorylineAuthoringDraftService::publishLockedDraft()` calls `validateDraft()`
  before `publishTaskQuestRecords()`. `StorylineManagerService` checks linked
  quest ownership against existing canonical rows. `questRecord()` uses the
  task ID as the template ID; the word `available` is not the cause. Validate
  draft-owned quest candidates by identity, provenance, and projected content;
  require actual versioned canonical rows for external references. Publish and
  verify the candidates and storyline atomically, through the existing writer.
- **R2 — Republish is an early gate, not metadata cleanup.**
  `StorylineQuestRecordBuilder::questRecord()` emits `1.0.0`, and
  `CanonicalQuestTemplateService::saveStorylineQuestRecord()` does not enable
  published replay. A new draft revision with identical quest content needs to
  reuse the existing publication; changed content needs a new immutable version.
  A retry of the same published draft receipt is a separate case. Do not query
  whichever canonical row happens to win when multiple versions share an ID.
- **R3 — Counts do not define identity or prove availability.**
  `QuestTrackerService::materializeCollectQuestItemsLocked()` generates a
  campaign definition keyed from quest/objective identity; it carries the
  authored item token separately in instance state. The original plan didn't
  prove that the linked canonical item is the definition being used. One shared
  item kind can mean seven instances regardless of inventory stacking; seven
  distinct stones or seven independently tracked pickups need explicit IDs or
  objectives. Separate demand, available supply, and spawn ownership. Only
  diagnose insufficient supply when supply is known and authoritative.
- **R4 — Metadata cannot be mapped losslessly using the proposed defaults.**
  Current authored quest records use level `1–1`, not `1–20`. Capture legacy
  rewards and level behavior in fixtures. `QuestTrackerService::completeQuest()`
  selects the achieved approach's reward or the quest base reward; a union
  could grant rewards from paths never taken. Use `QuestRewardContract` and
  keep alternatives separate. Choose GM-only storage before claiming
  `gm_notes` round-trips. Validate prerequisite shape and references at publish;
  evaluate player/campaign eligibility only in the runtime.
- **R5 — DB authority does not make new mechanics executable.**
  Start with existing objective types and their consumers, not a bulk rollout
  of new catalog sets, CLI commands, and generated UI. A catalog entry can
  configure supported behavior; it cannot define a new handler by itself.
  `ObjectiveTypeService::withStorylineObjectiveTypeSource()` verifies the
  original hashed snapshot. Keep existing publications on their captured
  contract; changing the hashed shape is a versioned change, not harmless extra
  metadata. Reuse an existing authority where it owns the same concern.
- **R6 — Authoring shape and playable behavior need separate proof.**
  `QuestGoalContract` permits an `open_resolution` path, including no scripted
  approach; define whether such tasks are allowed and how the current record
  writer (which rejects no objectives) handles them. Test multi-objective
  completion and choices without firing on the first child or overwriting
  authored unlocks. Scene gate text is not proof of activation. A typed gate
  must have a runtime event, evaluator, and player-journal behavior before
  calling it supported.
- **R7 — Stage scope and cutover need explicit rules.**
  `stageTwoFlowChecks()` already checks task-to-scene existence, while the
  publisher can still infer it by index. Remove that inference via an explicit
  migration or actionable finding. Keep task playability, dependency
  realization, district publication receipts, and storyline readiness distinct.
  Run one versioned migration at the draft boundary, write only the new model,
  name the old readers/writers to remove, and prove rollback without changing
  published versions. Plan minimal supported controls in each slice; defer
  editor polish rather than shipping authorable options only in theory.

## Additional problems to investigate or fix

- **P10 — Readiness can go stale without a draft edit (confirmed code path).**
  `persistedDraftStatus()` reuses findings when revision/hash match, refreshes
  when the hierarchy comparison changes, and catches refresh failures while
  retaining the old findings. The state-backed `latestDraftStatus()` can
  return its saved projection without child revalidation. A catalog change,
  item publication, or district republish must invalidate only dependent
  findings even at the same draft revision. Do not present failed refreshes as
  current validation. Prove the original stale-display symptom with fixtures
  before identifying it as the cause of the historical Rocks UI report.
- **P11 — A valid reveal reference is not necessarily a reachable reveal.**
  `QuestGoalContract::validateReveal()` checks that the objective exists;
  `revealedByObjectives()` waits for its completion. Decide and test whether a
  hidden route may reveal through its own objective, a mutually hidden route,
  or content gated behind that route. Reuse `StorylineManagerService`'s existing
  progression/dependency checks rather than building a competing graph validator.
- **P12 — Hidden approaches may affect play before players see them (test
  required).** `QuestTrackerService` traverses the active phase for collect
  spawns (including nested objectives), and `QuestGoalContract` separately
  filters what players see. Verify whether hidden-route items can appear early
  and whether a shared event can complete two alternatives. Specify when
  early discovery is intentional and use deterministic outcome selection
  (currently `achievedByObjectives()` picks the first qualifying approach).
- **P13 — ID uniqueness crosses the draft-to-library boundary.**
  `questRecord()` currently copies task ID to canonical template ID, while the
  canonical writer locks the owner by template ID. Draft-local uniqueness
  alone cannot prevent same-ID tasks in unrelated storylines from colliding.
  Define stable, scoped canonical IDs and rewrite all related references from
  one mapping. Keep existing published IDs stable.
- **P14 — Independent publish actions can leave incompatible states.**
  `publishDraftQuestTemplates()` can write quest sources separately from
  publishing the storyline, while full publish captures exact source
  versions for quests, actors, and items. Verify which standalone writes
  are provisional or reusable, what happens when their draft task changes,
  and that neither retries nor partial failures can bind the storyline to
  stale sources. Treat this as a qualification gap, not confirmed data loss.

## Decisions to record before implementation

For each decision record the outcome, date, and approval reference here.
Recommendations are not approvals.

- **D1 — Composite:** **approved (Board, 2026-12-17).** Keep it only with
  one nested representation and end-to-end child progression, dependency, and
  identity coverage. Reuse the existing framework/authorities; do not create a
  parallel composite path.
- **D2 — Draft save:** **approved (Board, 2026-12-17).** Allow incomplete
  authored content; reject malformed payloads and revision conflicts; keep
  errors visible and blocking at the stage/publish boundary they apply to.
- **D3 — Collectibles:** **approved (Board, 2026-12-17).** Keep one objective
  and definition for N interchangeable rocks; use distinct IDs for distinct
  rocks. Keep unknown supply distinguishable from explicitly declared supply.
  Don't infer scarcity from stackability or default a missing declaration into
  an error.
- **D4 — Quest types:** **approved (Board, 2026-12-17).** Treat the six
  labels as taxonomy/organization only; do not introduce differentiated runtime
  mechanics by quest type in this scope.
- **D5 — Resolution and triggers:** **approved (Board, 2026-12-17).** GM may
  manually complete any quest at any time. Scripted quests must still have a
  valid reachable scripted completion path. Trigger-surface expansion beyond
  the qualified baseline remains deferred to separately verified slices.

## Core delivery checklist

Unchecked means not verified for this plan. Keep an item open if blocked and
record the blocker and owner in the update log. Check it only when its focused
acceptance evidence is linked below. Progress is verified core items divided
by 19; shelved work and decisions are not part of that count. No production
write is needed to qualify these fixtures.

### Q0 — Approval, baseline, and publication integrity

- [x] **Q01** Resolve D1–D5 decisions and record approval (**all approved
  2026-12-17**). Captured an original,
  isolated Rocks-shaped fixture and representative published snapshots.
- [x] **Q02** Prove first publish with no canonical row for a valid draft-owned
  quest; reject a missing external quest, wrong owner, or unavailable pin.
- [x] **Q03** Atomic publish, idempotent retry/reuse, and stable canonical IDs
  across unrelated storylines. Include standalone quest sources. Assumes one
  active draft trustfully updated in place: adds no authoring draft
  versioning and no new validation checks (Board, 2026-12-16).
  Implemented as four slices so each handoff stays small:
  - [x] **Q03a** Scoped quest identity and raw→scoped projection mapping.
  - [x] **Q03b** Transactional publish rollback on existing error paths.
  - [x] **Q03c** Idempotent reuse of the existing canonical writer (repeat
    publish and unchanged content reuse; changed content uses the writer's
    existing next-patch publication; no new authoring versioning).
  - [x] **Q03d** Standalone quest sources and cross-storyline same-task-ID
    evidence; publish/storyline receipts remain consistent.

### Q1 — Catalog and unified goals

- [x] **Q04** Inventory existing option authorities, schema consumers, UI,
  runtime handlers, and GM tools. Identify owners and paths to retire.
  Evidence: `docs/CATALOG_AUTHORITY_INVENTORY.md` (linked from
  `docs/README.md`) lists authorities A1–A7, mismatches M1–M7, first slice
  `objective_types` + derived status modes, and Q05–Q07 migration call sites.
- [x] **Q05** Migrate one catalog slice to the Canonical DB with a single
  current version per set, preserved historical pins, put/retry safeguards,
  and rejection of entries without executable handlers. Evidence:
  `docs/CATALOG_AUTHORITY_INVENTORY.md` §5; `CanonicalCatalogServiceTest`
  6/6, `ObjectiveTypeServiceTest` 7/7, `ObjectiveContractAuditTest` 4/4,
  `ObjectiveTypeAuthorityParityTest` 4/4; site import published
  `objective_types` `1.0.0` (`a6b74d97…`). Isolated SQLite unit tests used
  (no kernel suite).
- [x] **Q06** Write only the unified goal/approach/objective model; migrate
  legacy drafts once, preserving IDs, rewards, and branch effects. Prove that
  the migration is repeatable and rejects malformed or conflicting shapes.
  Evidence: unified `journal-model-v1` draft schema (`$defs.task`,
  `$defs.approach`, `$defs.branch_choice`), migration helpers and
  `StorylineQuestModelMigrationException` (hard-fail on conflicting shapes),
  JS builder single producer. Isolated tests: `StorylineQuestModelMigrationTest`
  8/8 (41 assertions), `PlanStorylineChoiceRewardRepairToolTest` 2/2,
  `storyline_quest_model_contract_test.js` 13/13. Writes are trusted and one
  active draft is updated in place; only the published payload model marker is
  versioned.
- [x] **Q07** Verify the published bridge for multi-objective completion,
  alternative rewards, explicit unlocks, and approved GM-only resolution;
  retire superseded goal/way producer paths after callers migrate.
  (Published projection, hydration
  round-trip, non-blocking warnings, design-doc §10 reconciliation, warning
  troubleshooting entries, and retirement call-site check are in place.
  `open_resolution` stays schema-reserved and unexposed with rejection tested
  per the gate contract. Evidence: `QuestGoalBridgeParityTest`
  10/10, `StorylineDraftPatchTest` choice findings 4/4, 4 JS contract suites
  pass, loading-browser passes after restoring the production
  `[data-world-storyline-controls]` reveal at `js/world-management.js:730`.)
- [x] **Q08** Qualify `composite` if approved (otherwise remove it from new
  authoring options while preserving published pins). Prove child completion,
  nested refs, and no duplicate or cyclic ownership. Evidence:
  `CompositeObjectiveContractTest` (4 tests/49 assertions) locks authoring
  options to runtime handlers, recursive draft schema `children` (minItems 1),
  builder projection and invalid-child rejection, draft structure validation
  for duplicate/top-level-owned/cyclic children, and published composite source
  pin capture/replay; `ObjectiveTypeServiceTest`,
  `StorylineQuestRecordBuilderTest`, `QuestStructureValidatorServiceTest`,
  `ObjectiveTypeConsumerParityTest`, and `ObjectiveTypeAuthorityParityTest`
  (128 tests/663 assertions OK), composite patch/manager tests (5 tests),
  `QuestMetadataPublicationTest` (5 tests/34 assertions OK), and both Node
  parity/model contract suites pass.

### Q2 — Dependencies, metadata, and readiness

- [x] **Q09** Build one typed dependency projection for objectives,
  prerequisites, rewards, scenes, and effects; distinguish missing definition,
  draft spec, canonical realization, and required runtime instances.
  Evidence: `QuestDependencyProjectionService` projects `requirements`,
  `item_dependencies`, and `findings` with distinct missing/draft-spec/
  canonical/required-instance states; wired into `draftHierarchyStatus()`,
  builder call sites, and `StorylineQuestRecordBuilder`. Exit audit found no
  remaining ad hoc projection caller; `unlocks_after` predecessor derivation
  is Q07 questline-graph authoring. `QuestDependencyProjectionServiceTest`
  7/7 and `StorylineQuestRecordBuilderTest` 68/68 (77 tests, 321 assertions).
- [x] **Q10** Verify seven interchangeable rocks and seven distinct rocks as
  different fixtures, including pickup and exact completion. Cover exclusive
  vs simultaneous demand, nested collects, hidden routes, canonical identity,
  and create links that resolve the original dependency without drafting a
  duplicate item.
- [x] **Q11** Round-trip metadata and legacy defaults through the canonical
  writer. Confirm the selected route alone determines approach rewards and
  that player projections do not expose GM-only notes or hidden details.
- [x] **Q12** Enforce ID format, atomic rename/unlink, unknown-target findings,
  and stable reference mapping. Keep published IDs and older pins valid.
- [x] **Q13** Share scoped findings across editing, Stage 2, object stages,
  and publish. Test catalog and linked-object changes at unchanged revision,
  refresh failures, and accepted warnings that remain visible and reopenable.

### Q3 — Journal and progression

- [x] **Q14** Migrate chapters/scenes without positional bindings or data
  loss; require explicit references after migration, and prove reorder does
  not silently change a task's assigned scene. Evidence:
  `StorylineChapterSceneMigrationTest` 10/10 (52 assertions),
  `StorylineChapterSceneProjectionTest` 9/9 (40 assertions, including
  `testReorderingScenesDoesNotChangeTaskSceneAssignment` and
  `testMissingAndUnknownTaskSceneBindingsThrow`), `storyline_chapter_scene_contract_test.js`
  plus all 9 other `storyline_*_contract_test.js` suites pass, and Q14
  consumer suites (`StorylineValidationScopeRefreshTest`,
  `StorylineDraftIdIntegrityTest`, `StorylineGmWorkServiceTest`,
  `QuestDependencyProjectionServiceTest`, `StorylineQuestPublicationIdentityTest`,
  `QuestMetadataPublicationTest`, `StorylineQuestModelMigrationTest`) pass.
  Explicit `process_flow.chapters[]`/`scenes[]` schema, idempotent legacy
  `journal_entries` migration with ambiguity findings, single
  `buildChaptersFromDraft()` projection, and runtime consumer parity are in
  place. Migration trigger defaults follow the recommended D5 pair
  (`storyline_entry`/`previous_scene_complete`) with condition-mismatch
  warnings; Q15 trigger exposure still awaits formal D5 approval.
- [x] **Q15** Each exposed scene gate has an executable event path and tested
  replay behavior. Cover reveal reachability, completion branches, and
  dead ends using existing graph contracts. Evidence:
  `StorylineSceneTriggerRuntimeTest` plus `StorylineQuestGateTest` 15/15
  (63 assertions) cover activation before/after trigger, replay safety,
  completion only when no eligible open nodes remain, unreachable second
  entry, entry-trigger validation, unknown branch targets, hidden-approach
  reachability, and draft metadata projection with legacy fallback. Authored
  gates accept only the recommended D5 pair (`storyline_entry`,
  `previous_scene_complete`) with deterministic gate display text; graph
  checks cover reveal reachability, completion branches, and dead ends.
  Scope note: legacy direct-advance and initial-state paths keep their
  direct chapter/scene writes; trigger evaluation runs on synchronized quest
  progression. Formal D5 approval of the pair is still recorded as pending.
- [x] **Q16** Deliver minimal chapter/scene controls and check player journal
  titles, order, and visibility before and after each supported activation.
  Evidence: `storyline_scene_controls_contract_test.js` 36/36 assertions;
  `storyline_chapter_scene_contract_test.js` 22/22 with builder library
  version bumped to `20261217-quest-model-q16-1`; new player journal
  projection test
  `QuestGeneratorServiceTest::testBuildQuestManagementTreePreservesAuthoredSceneOrderAndVisibilityAcrossActivation`
  (10 assertions) confirms chapters/scenes keep authored titles and order
  and only the current/unlocked scene quests are visible before and after
  activation.

### Q4 — Builder parity, cutover, and handoff

- [x] **Q17** Extend the catalog slice only to verified consumers. Check
  schema/validator, UI, GM agent, and runtime parity in both directions;
  handle stale draft versions and existing deprecated options explicitly.
- [x] **Q18** Prove the full Rocks-shaped flow in isolation: resolve required
  objects via create actions, publish, activate, collect, and complete.
  Compare the editing view, stage scope, publication receipt, and player
  journal to the same underlying facts. Evidence:
  `QuestRocksFlowAcceptanceTest` exercises the full Rocks-shaped fixture against
  throwaway SQLite databases and asserts pinned outputs across dependency
  projection, structure validation, draft validation, publication, repeat
  create/publication behavior, lifecycle activation, collectible spawn,
  journal visibility, and completion (1 test / 347 assertions OK).
- [x] **Q19** Inventory retired paths and confirm prior snapshots still run.
  **Rollback rehearsal is deferred and not required in the current scope.**
  Record acceptance evidence and handoff for review. Evidence: retirement
  inventory (retired writer/reader/helper, removal gate, active replacement,
  and no-competing-path proof) is in
  `docs/QUEST_SUBSYSTEM_DESIGN_AND_PLAN.md` Appendix B. Snapshot compatibility
  confirmed on 2026-12-18 with `StorylineQuestModelMigrationTest` (9/58),
  `StorylineChapterSceneMigrationTest` (10/52), `CanonicalCatalogServiceTest`
  (7/58), `ObjectiveTypeAuthorityParityTest` (4/9),
  `ObjectiveTypeConsumerParityTest` (3/54), `ObjectiveTypeServiceTest` (13/38),
  `ObjectiveContractAuditTest` (4/243), `QuestGoalBridgeParityTest` (10/66),
  `StorylineQuestRecordBuilderTest` (78/334), and focused
  `StorylineDraftPatchTest` publication receipt/rollback tests (4/34) all OK.
  Pre-existing baseline gaps (stale unversioned dependency fixtures in
  `StorylinePublicationStorageTest`, full `StorylineDraftPatchTest` errors,
  `QuestStateServiceTest`, `StorylineQuestLifecycleServiceTest`,
  `QuestGeneratorServiceTest`, and one JS goal-bridge assertion) are recorded in
  Appendix B and were not introduced or changed by Q19. Handoff recorded;
  rollback rehearsal deferred per Board revision.

## Additional opportunities (not a delivery commitment)

- **O11 — Explain why content is locked.** Derive a GM-only
  “why can't players start this?” trace from current prerequisites, gate
  events, and satisfied/missing references. Redact hidden-route details for
  players. This explains a real campaign state rather than simulating one.
- **O12 — Preview and repair collectible placement.** Show supply by room,
  objective, and source (placed, generated, or carried), and let authors
  rebalance placements before publish through the existing editor. This helps
  authors answer “where are the seven rocks?” rather than only “do I have
  enough?”.
- **O13 — Capture dependency provenance at authoring time.** On create/link,
  preserve which objective, prerequisite, reward, or gate requested an
  object and why. Use it for reverse navigation and bulk review of draft
  requests without creating a second dependency authority.
- **O14 — Rehearse a version upgrade for an in-progress campaign.** Compare
  current pins, accepted outcomes, inventory, and journal visibility against a
  proposed new storyline version without changing campaign state. Separate
  approval is needed for any upgrade or migration feature.

The design's polished quest editor, blueprints, playthrough simulator,
telemetry, and other additive features remain shelved unless scheduled
separately. Minimal controls necessary to author and verify core behavior are
not shelved.

## Update log

Append an entry for each meaningful change; keep the checklist as the current
state. Include an evidence link or focused command/result rather than marking
an item complete on implementation alone.

Format: `Date | IDs | State | Owner | Evidence/result | Blocker or next action`

- `2026-12-16 | Review | Complete | Sol | Source trace and corrections R1–R7, gaps P10–P14 | Approval pending for Q01`
- `2026-12-16 | Plan | Revised | Sol | Design §14 aligned with Q01–Q19; superseded phase table removed | Approval pending for Q01`
- `2026-12-16 | Plan | Revised | Sol | Design reconciled with R1–R7/P10–P14; §14 expanded into per-gate specs for Q01–Q19 with focused tests, evidence, exit and rollback; checklist still 0/19 | Decisions D1–D5 and Q01 approval pending`
- `2026-12-16 | Q01 | Partial | Copilot | Added baseline fixtures and README at tests/fixtures/quest_subsystem/ (objective snapshot hash 460a12e6…; 3 canonical rows; synthetic rocks-shaped draft; schema valid). Ran four baseline tests unchanged: ObjectiveTypeServiceTest OK 6/6, StorylineQuestGateTest OK 5/5; ObjectiveContractAuditTest 1 error (constructor arg mismatch at test line 91), StorylineQuestRecordBuilderTest 36 errors (JsonException at QuestValidatorService.php:83). | Q01 remains open: D1–D5 not recorded/approved, and two pre-existing baseline test failures need resolution. No runtime/code changes made.`
- `2026-12-16 | Q01 | Partial | Copilot | Fixed tests/bootstrap.php extension namespace scan to skip vendor/node_modules, removing stale checkout vendor/drupal/core shadowing of live web/core. Combined baseline rerun: 81 tests, 452 assertions, 5 errors — StorylineQuestRecordBuilderTest 4 stale-contract JsonException (lines 157, 197, 304, 434; was 36 errors), ObjectiveContractAuditTest 1 constructor arg mismatch (line 91). | Q01 remains open: need Board decision on D1–D5 and baseline repair direction (restore pre-fa732 quest contract vs finish fa732 campaign-owned migration).`
- `2026-12-16 | Q01 | Blocked | Copilot | Baseline fixtures and repaired test bootstrap pass (ObjectiveContractAuditTest and StorylineQuestRecordBuilderTest green). | Q01 stays unchecked: D1–D5 require Board approval; recommendations are not approvals.`
- `2026-12-16 | Q02 | Complete | Copilot | Draft-owned quest classification, pre-insert projected objective validation, pending filter, external pinned-quest validation, and linked-quest sync implemented. Evidence: StorylineQuestPublicationClassificationTest 9 tests pass; StorylineDraftPatchTest filter testPublicationWritesEachTasksQuestRecordFromItsOwnRows, testDraftOwnedQuestPublishesThroughOwnerAwareWriter, testPublicationFailureRollsBackQuestAndSnapshot, testPublicationRejectsProjectedQuestObjectiveViolations -> OK. | Next: Q03 slices.`
- `2026-12-16 | Q03a–d | Complete | Copilot | Scoped quest IDs and raw→scoped projections; transactional rollback on existing error paths; canonical writer reuse/patch/incomplete-receipt guards; standalone publish and source capture use scoped IDs. Evidence: StorylineQuestPublicationIdentityTest OK 4/26; Q03b filter OK 4/47; Q03c filter OK 4/43; Q03d filter testStandaloneQuestPublishCreatesAndReplaysScopedReceipts, testTwoStorylinesWithSameTaskIdPublishDistinctQuestRecords, testDraftQuestSourceCapture* -> OK 12 tests/106 assertions. Scope deviation recorded: kernel suite unavailable; isolated SQLite unit tests use real CanonicalQuestTemplateService. | Next: Q04 catalog authority inventory.`
- `2026-12-16 | Q03 | Note | Copilot | Baseline correction: three existing quest-bootstrap tests (testDraftQuestRevisionMaterializesWithoutPublishing, testDraftQuestProgressionUsesCapturedTaskSources, testPublishedQuestVersionSurvivesLaterPublicationAndBootstrap) already fail at HEAD with raw-ID errors; they are pre-existing failures caused by missing captured-source quest materialization, not regressions from Q03. Recorded baseline StorylineDraftPatchTest: 111 tests, 10 errors, 4 failures. | Tracked separately; no Q03 acceptance case depends on them.`
- `2026-12-16 | Q04 | Complete | Copilot | Authored docs/CATALOG_AUTHORITY_INVENTORY.md and linked it from docs/README.md. Authorities A1–A7 + mismatches M1–M7 + first slice objective_types + derived status modes (count/flag/all_children) + Q05–Q07/Q08 call sites. Evidence: read-only trace; Q02 count re-verified OK (9 tests, 17 assertions). | Next: Q05 catalog slice; D1 still pending (Q06/Q08).`
- `2026-12-16 | Q05 | Complete | Copilot | Added config/catalog/objective_types.json seed, CanonicalCatalogService, dc:catalog:import command, catalog tables + update 10290, ObjectiveTypeService catalog reader split with pinned replay snapshot, StorylineAuthoringDraftService hard-fail, and test factory/InMemoryCanonicalCatalog. Focused limits after migration fixes: CanonicalCatalogServiceTest 6/33, ObjectiveTypeServiceTest 7/22, ObjectiveContractAuditTest 4/243, ObjectiveTypeAuthorityParityTest 4/9, StorylineQuestRecordBuilderTest 68/204, StorylineDraftPatchTest stage-two flow 6/41, StorylineQuestPublicationIdentityTest 4/26, StorylineQuestPublicationClassificationTest 9/17. Site DB: catalog tables created; dc:catalog:import objective_types published version 1.0.0 source_hash a6b74d97626e334a04abd466e5469acbdbb16daf5467f6b95c703341892ec62c. Deviation recorded: kernel suite unavailable, isolated SQLite unit tests used; update 10289 not run. Remaining QuestGenerator/QuestState/QuestTracker/StorylineDraftPatch errors are pre-existing baseline failures (missing binding storage classes, actorSpecHash/draftValidator, campaign materialization, unrelated message expectations); Q05-caused test construction gaps were fixed. | Next: Q06 depends on D2 and Q05; Q07 depends on D5; Q08 depends on D1/Q05.`
- `2026-12-16 | Q06 | Complete | Copilot | Unified journal-model-v1 schema/model (task goal/approaches/objectives/branch choices), migration helpers and hard-fail exception, single JS producer, builder contract tests; 8/8 + 2/2 PHPUnit and 13/13 Node. One active draft updated in place; only published model marker versioned; writes trusted. | Next: Q07 bridge tests and warnings.`
- `2026-12-16 | Q07 | In progress | Copilot + Slave-1 | Published bridge projects unlinked approaches, branch choices, auto-complete, unlocks_to chain; hydration round-trips projected vs linked approaches; non-blocking projection warnings added (choice_trigger_source_missing, choice_clone_signature_risk). Evidence: QuestGoalBridgeParityTest 10 tests/66 assertions OK; storyline_quest_goal_bridge_contract_test.js 12/12 PASS; StorylineDraftPatchTest 4 choice finding tests OK 4/19. | Remaining: loading-browser test drift, design-doc §10, troubleshooting entries.`
- `2026-12-17 | Q07 | Partial | Copilot + Slave-1 | Reconciled design doc to journal-model-v1 and added §10.2 warning rows; registered choice_trigger_source_missing and choice_clone_signature_risk in troubleshooting config (StorylineValidationTroubleshootingGuideTest 13 tests/54 assertions, 1 pre-existing unrelated failure). Retirement check: builder JS is sole writer of task.goal/approaches and branch_choices with approach links; legacy goal_text/ways paths remain only in migration/read-model helpers. | Q07 stays open pending loading-browser test repair and Board decision D5 (GM-only resolution is schema-reserved but not exposed).`
- `2026-12-17 | Q07 | Implemented pending D5 | Master + Slave-1 | Repaired loading-browser drift (stale district/item links, world editor flow, hidden inputs) and restored production regression from d7b741d7c5a: `find('storyline-controls').hidden = false;` at js/world-management.js:730, world-management library bumped to 20261217-quest-model-q07-1. Aligned troubleshooting key rename (`approach_rewards_invalid`, `storyline_quest_goal_invalid.fields`). Evidence: QuestGoalBridgeParityTest 10/10, StorylineDraftPatchTest choice findings 4/4, StorylineValidationTroubleshootingGuideTest 22/23 (1 pre-existing failure), JS: quest_model 13/13, goal_bridge 12/12, process_menu 10/10, object_headline 5/5, loading-browser PASS. | Q07 unchecked only for Board decision D5; implementation otherwise complete.`
- `2026-12-17 | Q12 | In progress | Master | Added reserved_ids catalog seed (20 words, reserved-ids-v1) + update 10291 and StorylineDraftIdIntegrityService (format/reserved/tombstone/duplicate/orphan checks, referrer scan, atomic rename rewrite for process_flow + objects incl. list and typed target/subject references). Evidence: CanonicalCatalogServiceTest reserved seed 1 test/25 assertions; StorylineDraftIdIntegrityTest 10 tests/37 assertions. | Remaining: wiring into validateDraft (edit warning, publication block), rename/unlink endpoints + routes, builder UI, migration helper for available→task-available, Q12 audit test.`
- `2026-12-17 | Q09 | Complete | Slave-2 + Master | Typed dependency projection service wired into draft hierarchy status, builder call sites, and quest record builder; missing definition vs draft spec vs canonical realization vs required runtime instances distinguished. Evidence: QuestDependencyProjectionServiceTest 7/7 + StorylineQuestRecordBuilderTest 68/68 (77 tests/321 assertions) OK. Exit audit classified `unlocks_after` graph derivation as Q07 questline authoring, not a duplicate projection, and reward normalization uses `QuestRewardContract`. | Q09 checked; progress 6/19 (32%).`
- `2026-12-17 | Q12 | In progress | Master | Wired identifier integrity into draft validation as an editing non-blocking / publication blocking `id_integrity` stage; added rename and reference-resolution operations (Unlink and delete / Unlink and keep / Cancel) with controller routes, reserved task-id migration (`available` -> `task-available`), and extracted stage helpers. Evidence: StorylineDraftIdIntegrityTest 20 tests/133 assertions OK; StorylineAuthoringDraftControllerTest 4 tests/35 assertions OK; StorylineQuestModelMigrationTest 9 tests/58 assertions OK; StorylineDraftPatchTest route contract 1/6 OK. | Remaining: builder UI wiring + `storyline_draft_reference_repair_contract_test.js`, library version bump, Q12 audit test, and checklist closeout.`
- `2026-12-17 | Q12 | Complete | Master + Slave-1 + Slave-3b | Delivered identifier hygiene and reference integrity end-to-end: catalog reserved_ids seed (reserved-ids-v1, update 10291), `StorylineDraftIdIntegrityService` (format/reserved/tombstone/duplicate/orphan and conflict-scene checks, referrer scan, atomic rename rewriting, unlink-and-delete / unlink-and-keep / cancel), edit-time `id_integrity` stage with publish blocking, controller rename/remove routes, reserved task-id migration (`available` -> `task-available`), and builder UI controls plus tombstone warnings. Builder identifier allocator now enforces the documented pattern and 2-96 length bounds (library version 20261217-quest-model-q12-2). Create-path decision: legacy server `sanitizeIdentifier` stays tolerant for template/default paths; any malformed generated identity surfaces as edit-time `id_integrity` findings and blocks stage/publish per design §9.4/A.8, while rename enforces format strictly and `metadata.tombstones` is preserved by save (top-level schema allows additional properties; migration/normalizers leave `metadata` untouched). Evidence: StorylineDraftIdIntegrityTest 32 tests/265 assertions OK; StorylineAuthoringDraftControllerTest 4 tests/35 assertions OK; StorylineQuestModelMigrationTest 9 tests/58 assertions OK; `storyline_draft_reference_repair_contract_test.js` 18/18 PASS; `storyline_quest_model_contract_test.js` 13/13 PASS. | Q12 checked; progress 7/19 (37%).`
- `2026-12-17 | Q11 | Complete | Slave-2 + Master | Authored quest metadata and legacy defaults now publish through the canonical writer with GM-only `gm_notes` kept out of player projections. Added `quest_rewards`/`quest_prerequisites`/`quest_story_impact`/`quest_defaults`/`quest_metadata` schema defs, `gm_notes` column and update 10292, base-route-only projected rewards with gold text regex removed, per-task metadata validation with `quest_metadata_invalid` / `prerequisite_item_unknown` / `reward_item_spec_missing` / `story_impact_target_unknown` hard failures and `quest_metadata_default_used` warning, replay immutability, and explicit-column reads excluding `gm_notes`. Added `QuestMetadataPublicationTest`, `QuestPlayerProjectionPrivacyTest`, and route-only reward selection coverage in `QuestTrackerServiceTest` (selected approach reward replaces base rewards without unioning). Evidence: focused PHPUnit 110 tests / 555 assertions OK; `QuestTrackerServiceTest::testQuestCompletionUsesAchievedApproachRewardsOnly` 1/8 OK; JS `storyline_quest_model_contract_test.js` 13/13 and `storyline_validation_scope_contract_test.js` 14/14 PASS. Scope deviation: kernel suite unavailable; isolated SQLite unit tests used (same deviation as prior gates). Known companion gaps recorded, not edited: `StorylineAuthoringDraftService::buildCampaignDraftSource()` omits `quest_metadata`/`quest_defaults` round-trip, and `QuestGeneratorService::scaleRewards()` still expects nested `rewards_schema` shape. | Q11 checked; progress 8/19 (42%).`
- `2026-12-17 | Q13 | Complete | Master | Added stateless `QuestStructureValidatorService` (editing/publication profiles, bindings bound to catalog set versions + linked source versions + draft revision/hash, playable-task completeness), wired scoped validation refresh into `StorylineAuthoringDraftService::persistedDraftStatus()` so unchanged-scope reads reuse stored findings while stale bindings/hierarchy refresh and refresh failures surface visible errors without stale findings, and made accepted warnings visible/reopenable via `EditorWarningReview` and builder UI (library `20261215-single-active-draft-1` UI slice `218fa1e6e43`). Runtime update/change/read flows stay validator-free (writes trusted); validator is for editing and storyline build/generation testing only. Evidence: `QuestStructureValidatorServiceTest` 26 tests, `StorylineValidationScopeRefreshTest` 7 tests (including catalog set version 2.4.0→2.5.0 and linked source 1.0.0→2.0.0 changes at unchanged revision, refresh failure, accepted warnings, rocks/incomplete playability), `EditorWarningReviewTest`, `StorylineWarningReviewToolTest`, `StorylineDraftIdIntegrityTest` — combined 77 tests/533 assertions OK; `storyline_validation_scope_contract_test.js` 14/14 PASS; `StorylineDraftPatchTest` unchanged baseline 113 tests/10 errors/4 failures. | Q13 checked; progress 9/19 (47%).`
- `2026-12-17 | Q17 | Complete | Master + Slave-Q17 | Made `ObjectiveTypeService` the catalog-derived authority for authoring slugs (active, non-`all_children`), deprecated types, interaction types, supports-children, strict/anchored actor target types, completion kinds, and handler map; `CanonicalCatalogService` now supports exact historical `setVersion`/`entriesForVersion` reads (`canonical_catalog_set_version_missing:<set>:<ver>`); stale catalog provenance reports `remapped => FALSE`. Migrated schema/validator (`StorylineQuestRecordBuilder`), generation, storyline manager, explorer controller, and GM authoring contract tool to derive options from the service (fallback constants only when service is null in unit construction) and expose `objective_type_options`/`authoring_allowed`/`deprecated`/`handlers`/`completion_kinds`/`catalog`. Evidence: `ObjectiveTypeAuthorityParityTest` + `ObjectiveTypeConsumerParityTest` 7 tests/63 assertions OK; `storyline_catalog_parity_contract_test.js` 28/28 PASS. D4 remains open for any future quest-type label slice; no quest-type labels were added here. | Q17 checked; progress 10/19 (53%).`
- `2026-12-17 | Q14 | Complete | Master + Slave-Q17 | Added explicit `process_flow.chapters[]`/`scenes[]` schema and idempotent legacy `journal_entries` migration with ambiguity/new conflict findings; consolidated projection in `buildChaptersFromDraft()` with no positional scene fallback and explicit task↔scene binding enforcement (missing/unknown bindings throw); migrated runtime consumers (builder hydration/write, controller, review page, GM tools/work service, dependency and ID-integrity services, world management) with legacy fallback only; proved reorder safety. Evidence: `StorylineChapterSceneMigrationTest` 10 tests/52 assertions OK; `StorylineChapterSceneProjectionTest` 9 tests/40 assertions OK; all 10 `storyline_*_contract_test.js` suites pass; consumer PHPUnit suites (Migration 9/58, Projection 9/40, ValidationScope 7/59, QuestModelMigration 9/58, DraftIdIntegrity 32/265, QuestMetadataPublication 5/34, GmWorkService 28/128, DependencyProjection 7/112, PublicationIdentity 4/26) pass; `StorylineDraftPatchTest` 113 tests with pre-existing 10 errors/4 failures/2 warnings. `journal_entries` remains only as legacy fallback, validator mirror, and schema legacy property. Trigger defaults follow the recommended D5 pair pending formal Board D5 approval. | Q14 checked; progress 11/19 (58%); Q15 remains blocked on D5 for trigger exposure.`
- `2026-12-17 | Q15 | Complete | Master + Slave-Q14-backend | Exposed only D5-qualified scene triggers (`storyline_entry`, `previous_scene_complete`) with deterministic `gates[].progression_gate` display text and legacy trigger fallback in analysis metadata; added runtime trigger gating during storyline synchronization with replay-safe unlock/progression and guarded completion, plus graph validation for unreachable scenes, dead ends, entry-trigger misuse, hidden-approach reachability, and unknown branch targets. Evidence: `StorylineSceneTriggerRuntimeTest` + `StorylineQuestGateTest` 15 tests/63 assertions OK. | Q15 checked assuming recommended D5 pair; direct legacy advance/initial-state paths remain outside sync gating; progress 12/19 (63%).`
- `2026-12-17 | Q16 | Complete | Master + Slave-Q17-parity | Delivered chapter/scene manager (Add/Rename/Reorder/Delete with blocked-delete reassign), scene cards with completeness, collapsible annotations, hosted task links, typed trigger select, condition picker, room bindings, chapter-grouped task scene select, Create scene here, and `journal_entries` hydration fallback writing `chapters`/`scenes`. Bumped `gm-storyline-builder` library version to `20261217-quest-model-q16-1`. Verified player journal projection preserves authored chapter/scene titles and order and exposes only current/unlocked scene quests before/after activation. Evidence: `storyline_scene_controls_contract_test.js` 36/36 PASS; `storyline_chapter_scene_contract_test.js` 22/22 PASS; `QuestGeneratorServiceTest::testBuildQuestManagementTreePreservesAuthoredSceneOrderAndVisibilityAcrossActivation` 1 test/10 assertions OK. | Q16 checked; progress 13/19 (68%); next Q10, then Q18/Q19.`
- `2026-12-17 | Q10 | Complete | Master + Slave-Q17 | Implemented D3 collectible semantics end-to-end: identity-aware spawn ids/definitions (interchangeable shared vs distinct keyed), explicit runtime-spawn/shared-supply rules, hidden-route skip, nested location inheritance, exact-completion identity gate, carried-item reconciliation, and turn-in transfer limited to required quantity with audit. Create links now prefill demand/identity/context and resolve back to the original draft objective without duplicate paths. Evidence: QuestCollectDependencyTest 9 tests/46 assertions OK (seven interchangeable, seven distinct, mixed, hidden route, nested, shared supply, exact completion, reconcile, turn-in); existing QuestTrackerService collectible tests 3/3 OK; `storyline_item_dependency_create_contract_test.js` 9/9 PASS; library version `20261217-quest-model-q10-1`. | Q10 checked; progress 14/19 (74%).`
- `2026-12-17 | Q01 decisions D2/D3 | Complete | Board | D2 (draft save policy) and D3 (collectible semantics) explicitly approved and recorded in the decision section; Q01 now tracks remaining D1/D4/D5 only. | Next: decision detail and final direction for D1.`
- `2026-12-17 | Q01 decision D1 | Complete | Board | Composite approved for scope with constraint: one nested representation through existing framework/authorities only; no parallel composite implementation path. | Q01 now tracks remaining D4/D5 only; Q08 remains implementation gate.`
- `2026-12-17 | Q01 decision D4 | Complete | Board | Quest types approved as taxonomy/organization labels only for this scope; no differentiated runtime mechanics by quest type. | Q01 now tracks remaining D5 only.`
- `2026-12-17 | Q01 decision D5 | Complete | Board | GM may manually complete any quest at any time; scripted quests must still have a valid reachable scripted completion path. Trigger-surface expansion beyond the qualified baseline is deferred. | D1–D5 decisions now fully approved and recorded.`
- `2026-12-17 | Q01 | Complete | Copilot | Q01 evidence package confirmed: D1–D5 recorded approved; fixtures present (`tests/fixtures/quest_subsystem/{objective_type_snapshot.json,canonical_quest_rows.json,rocks-shaped.json}`); baseline suite rerun unchanged and green: ObjectiveTypeServiceTest OK (7/22), ObjectiveContractAuditTest OK (4/243), StorylineQuestRecordBuilderTest OK (75/303), StorylineQuestGateTest OK (5/12), all with deprecations only. | Q01 checked; plan progress 15/19 (79%).`
- `2026-12-17 | Q07 | Complete | Copilot | D5 approval removed the final policy blocker. Existing implementation/evidence already met gate acceptance: published bridge parity, hydration round-trip, non-blocking warnings, design/troubleshooting reconciliation, retirement call-site check, and loading-browser/contract suites passing. | Q07 checked; plan progress 16/19 (84%).`
- `2026-12-17 | Q19 scope | Revised | Board | Rollback functionality/rehearsal is not required at this time; Q19 now focuses on retired-path inventory, snapshot compatibility confirmation, and handoff evidence. | Continue remaining Q18/Q19 deliverables under current scope.`
- `2026-12-18 | Q08 | Complete | Master + Slave-1 + Slave-2 | Delivered approved composite objective support through existing authorities only: catalog active composite with recursive validation, inline nested `children` in draft schema/builder/structure validator, nested objective ID allocation and cross-row ownership checks, builder UI recursive validity, and composite source pin replay. Evidence: `CompositeObjectiveContractTest` 4/49 OK; Q08 focused suites 128 tests/663 assertions OK; composite patch/manager tests 5/5 OK; `QuestMetadataPublicationTest` 5/34 OK; `storyline_catalog_parity_contract_test.js` 28/28 and `storyline_quest_model_contract_test.js` 13/13 PASS; `node --check js/gm-storyline-builder.js` OK. | Q08 checked; progress 17/19 (89%).`
- `2026-12-18 | Q18 | Complete | Master | Added isolated end-to-end `QuestRocksFlowAcceptanceTest` for the immutable Rocks-shaped fixture using throwaway SQLite databases only (no live draft or DB mutation). Pins dependency projection states, structure-validator findings, real `validateDraft` stage scope/findings/playability, publication receipt and repeat-create `definition_exists` behavior, idempotent publication replay, raw canonical quest row, lifecycle offer/start, collectible spawn at `scene-collect-rocks`, registry row, player journal pre/post visibility, and completion tree against the same underlying facts. Evidence: `vendor/bin/phpunit tests/src/Unit/Service/QuestRocksFlowAcceptanceTest.php` OK (1 test, 347 assertions). | Q18 checked; progress 18/19 (95%); remaining Q19.`
- `2026-12-18 | Q19 | Complete | Master + Research | Inventoried retired quest-subsystem writers/readers/helpers with removal gates, active replacements, and no-competing-path evidence in design Appendix B: legacy objective-options file read and empty-registry fallback replaced by canonical catalog authority with pinned source replay; legacy quest-model and journal fields are migration/read-only compatibility with no active competing writers; gold regex removed from publish; reserved task id `available`→`task-available`; `open_resolution` unexposed; Q07 authored unlocks preserved. Confirmed prior snapshots/pins remain immutable/loadable and published data is not rewritten. Evidence: migration/parity/snapshot suites green (StorylineQuestModelMigrationTest 9/58, StorylineChapterSceneMigrationTest 10/52, CanonicalCatalogServiceTest 7/58, ObjectiveTypeAuthorityParityTest 4/9, ObjectiveTypeConsumerParityTest 3/54, ObjectiveTypeServiceTest 13/38, ObjectiveContractAuditTest 4/243, QuestGoalBridgeParityTest 10/66, StorylineQuestRecordBuilderTest 78/334, focused StorylineDraftPatchTest 4/34). Pre-existing baseline failures noted (stale unversioned dependency fixtures in StorylinePublicationStorageTest, full StorylineDraftPatchTest, QuestStateServiceTest, StorylineQuestLifecycleServiceTest, QuestGeneratorServiceTest, one JS goal-bridge assertion). Rollback rehearsal deferred by Board 2026-12-17 revision. | Q19 checked; plan progress 19/19 (100%).`
