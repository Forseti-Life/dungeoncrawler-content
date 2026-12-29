# Dungeon Crawler Content Docs Index

This folder contains active implementation and contract docs used by the module runtime.

For a directory-by-directory README index and subsystem, harness and tool
entry points, see the [README and subsystem finder](../README_INDEX.md).

## Current State (2026-06-24)

- Room chat is the authoritative ingress for GM-driven state mutation.
- Quest surfacing and activation are wired to canonical quest rows and validated quest update payloads.
- Quest start materializes collect-objective room items immediately.
- Hexmap v2 runtime uses the server-backed quest journal refresh path and stabilized active-room resolution.
- Canonical storyline template storage authority is `dc_canonical_storylines` (no legacy dual-table reads/writes).
- Canonical dungeon/room location indexing for storyline validation is DB-backed (`dungeoncrawler_content_dungeons`, `dungeoncrawler_content_rooms`), not JSON-file sourced.
- Storyline AI generation paths hard-fail on model errors when AI mode is active (no implicit fallback recovery).
- Contract-critical quest-to-storyline sync failures are surfaced as hard failures.
- Starter-room and room-authored NPC `quest_id` references are prevalidated against `dc_canonical_quests`; missing canonical template references now fail fast as integrity violations.
- Quests generated with `initial_status=offered` are normalized to `active` at materialization time so surfaced quests are immediately progressable.

## Validation Boundary (Authoritative)

Use this boundary when troubleshooting validation defects:

| Subsystem | Primary ownership | Primary interfaces |
|---|---|---|
| Campaign runtime quest-state validation | Live campaign quest progression and touchpoint handling | `/api/campaign/{campaign_id}/quest-touchpoints`, `/api/campaign/{campaign_id}/quest-confirmations`, `QuestTouchpointService`, `QuestTrackerService` |
| Canonical library validator | Canonical storyline/quest structure and contract correctness | `StorylineManagerService::validateStorylineEndToEndContract()`, Storyline Explorer diagnostic stages |

Never treat these as one subsystem: runtime progression validation is for active campaign state, while canonical validation is for library/template integrity.

## Documents in This Folder

- **[H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md)**
  Dependency-tracked multi-resolution map scope plan, placement matrix,
  implementation gates, and per-chunk validation requirements.

- **[H3_SPATIAL_OBJECT_REGISTER.md](H3_SPATIAL_OBJECT_REGISTER.md)**
  Source-backed spatial object inventory, unresolved placement contracts,
  and read-only discovery evidence for the H3 scope plan.

- **[H3_SPATIAL_MUTATION_AUDIT.md](H3_SPATIAL_MUTATION_AUDIT.md)**
  Observed writer/lifecycle classification, exact-site snapshot, generic
  mutation obligations and downstream reconciliation gates.

- **[H3_SPATIAL_IDENTITY_CONTRACT.md](H3_SPATIAL_IDENTITY_CONTRACT.md)**
  Stable source/runtime identities, containment and transfer decisions,
  terminal edit requirements and focused acceptance examples.

- **[H3_SPATIAL_COORDINATE_CONTRACT.md](H3_SPATIAL_COORDINATE_CONTRACT.md)**
  Reconciled cell authority, five-foot units, instance frames and vertical/
  world linkage; reproducible H3 collision and hierarchy counterexamples.

- **[H3_SPATIAL_COVERAGE_CONTRACT.md](H3_SPATIAL_COVERAGE_CONTRACT.md)**
  Occupied/influence extents, complete-candidate argument, large-area
  representation and certified-envelope discovery requirements.

- **[H3_SPATIAL_MUTATION_CONTRACT.md](H3_SPATIAL_MUTATION_CONTRACT.md)**
  Domain mutation owners, synchronous atomic publication, dependent
  invalidation, replay/concurrency, temporal validity and lifecycle fencing.

- **[H3_PLACEMENT_MATRIX_CONTRACT.md](H3_PLACEMENT_MATRIX_CONTRACT.md)**
  Selected normalized matrix, all-resolution conversions, certified
  envelope discovery, scope presets, budgets and transaction requirements.

- **[H3_SPATIAL_POLICY_CONTRACT.md](H3_SPATIAL_POLICY_CONTRACT.md)**
  Campaign-party knowledge, remembered observations, O01-O12
  resolution-specific disclosure, effect policy and gameplay invariants.

- **[H3_SPATIAL_MIGRATION_AND_CUTOVER_PLAN.md](H3_SPATIAL_MIGRATION_AND_CUTOVER_PLAN.md)**
  Physical schema targets, owner/caller migration order, invalid-data
  disposition, deployment requirements and retirement gates.

- **[H3_SPATIAL_NATIVE_QUALIFICATION.md](H3_SPATIAL_NATIVE_QUALIFICATION.md)**
  Pinned isolated H3 build/ABI, independent original geometry probes and
  why experimental native fill is not the completeness boundary.

- **[H3_SCOPE_BASELINE.md](H3_SCOPE_BASELINE.md)**
  Original offline projection fixtures, repeatable measurements and the
  client resource-measurement protocol.

- **[H3_SPATIAL_UI_CONTRACT.md](H3_SPATIAL_UI_CONTRACT.md)**
  Resolution selection, placement workflow, loading/error behavior and the
  queued missing-district generation UI contract.

- **[FOREST_CAVE_RUNTIME.md](FOREST_CAVE_RUNTIME.md)**
  Generated forest/cave campaign runtime, queue workers, cron wrappers,
  busy/retry semantics and the missing-district move gate.

- **CANONICAL_ACTION_EXECUTOR_REGISTRY.md**  
  Canonical action execution registry and contract boundaries.

- **QUEST_FULFILLMENT_PROCESS_FLOW.md**  
  End-to-end quest fulfillment and touchpoint flow.

- **QUEST_FULFILLMENT_MVP_CONTRACTS.md**  
  Quest fulfillment payload contracts and decision model.

- **[Quest subsystem design](QUEST_SUBSYSTEM_DESIGN_AND_PLAN.md)**
  Proposed goal, approach, objective, and journal authoring contracts.

- **[Quest subsystem review and delivery checklist](QUEST_SUBSYSTEM_DELIVERY_CHECKLIST.md)**
  Code-grounded review, decisions, phase gates, and implementation evidence.

- **[Catalog authority inventory](CATALOG_AUTHORITY_INVENTORY.md)**
  Objective-type authorities, consumers, mismatches, and first migration
  slice.

- **FEAT_EFFECT_AUDIT.md**  
  Feat implementation coverage and effect-audit status.

- **FEAT_IMPLEMENTATION_REVIEW.md**  
  Feat implementation review notes and integration details.

- **INVENTORY_CAPACITY_RULES.md**  
  Entity inventory capacity rules and constraints.

- **INVENTORY_REFACTORING_COMPLETE.md**  
  Inventory refactor integration summary.

- **CONTAINER_SYSTEM_INTEGRATION.md**  
  Container behavior and integration model.

- **STANDARD_DUNGEON_TILES.md**  
  Canonical dungeon tile definitions and usage.

- **ACTOR_HARNESS_SECURITY_BOUNDARY.md**  
  Authoritative capability boundary for actor harness runtime security hardening.

## Related Top-Level Architecture Docs

- `../README.md`
- `../GAMEPLAY_ORCHESTRATION_ARCHITECTURE.md`
- `../CHAT_AND_NARRATION_ARCHITECTURE.md`
- `../DETERMINISTIC_GM_ORCHESTRATION_ARCHITECTURE.md`
- `../HEXMAP_ARCHITECTURE.md`
