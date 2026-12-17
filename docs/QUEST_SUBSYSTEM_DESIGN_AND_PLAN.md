# Quest / Journal-Task Subsystem — Design & Implementation Plan

Status: **Draft for approval** (design only; no implementation started)

**Review disposition:** Revised for approval. §14 is the implementation
sequence. The [review and delivery checklist](QUEST_SUBSYSTEM_DELIVERY_CHECKLIST.md)
records findings, decisions, acceptance evidence, and progress. Update delivery
status there only. Recommendations are not approvals.

Scope: GM Storyline Builder quest, goal, approach, objective, task and journal/scene model in `dungeoncrawler_content`.
Companion docs: `STORYLINE_AUTHORING_PROCESS.md`, `docs/QUEST_GOALS_AND_APPROACHES_PLAN.md`, `docs/QUEST_FULFILLMENT_PROCESS_FLOW.md`, `docs/QUEST_FULFILLMENT_MVP_CONTRACTS.md`.

---

## 1. Purpose

The quest/journal-task subsystem is the part of the storyline authoring model that declares **what other objects a storyline requires** (actors, items, rooms, districts, institutions) and how play progresses through them. It is currently split across two overlapping models (legacy `objective_completion_criteria` and the newer goal/approach model), two option registries (schema enums vs `config/objective_type_options.json`), and loosely validated authoring fields. This document specifies:

1. **Canonical DB as the single system of truth** for every enumerated option, path, condition and effect type.
2. A **unified goal → approach → objective model** as the only authoring representation, mapped deterministically to the runtime/published shape.
3. A **full journal/chapter/scene model** replacing the flat `journal_entries` rows.
4. An explicit **quantity/dependency model** so required items/NPCs are counted and creatable.
5. **Quest metadata & publication tightening** — full scope of what is lost today and how it is fixed.
6. **ID hygiene and reference integrity** rules enforced at edit time and publish time.
7. A **Stage 2 validation catalogue** with error codes, severities and locations.
8. **Catalog ↔ builder parity** so every option/path exposed by the catalog is rendered by the builder and vice versa.
9. A **shelved authoring-UI gap plan** (Problem 2) kept ready for later scheduling.
10. **Additive opportunities** that go beyond fixing the identified problems.
11. A **phased implementation plan** with file targets, tests, migration and exit criteria.

Decisions already taken by the Board (encoded throughout):

| # | Problem | Decision |
|---|---|---|
| 1 | Dual objective model | Unify under goals/approaches model |
| 2 | Authoring UI gaps | Write plan, shelf for later |
| 3 | Stage 2 presence-only validation | Fix (structural validation) |
| 4 | Lossy/hardcoded publish metadata | Tighten; full scope explained (§8) |
| 5 | Objective quantity vs item spec | New validation check |
| 6 | ID hygiene / orphans | Fix |
| 7 | Journal/scene model | Full design (§6) |
| 8 | Schema/registry drift | Canonical DB is system of truth |
| 9 | Options/paths ↔ builder | Full parity design |
| O1–O9 | Opportunities | All accepted; genuine additions in §13 |

---

## 2. Guiding principles

1. **Canonical DB is authoritative.** Enumerated authoring options (objective types, trigger types, effect operations, visibility, prerequisite modes, quest types, reward types, scene trigger types, condition measures, statuses) live in canonical DB catalog tables. Files under `config/` are *seed* and *export* artifacts, never the runtime authority.
2. **One registry, many consumers.** One service (`CanonicalCatalogService`) feeds: JSON-schema catalog references, PHP validators, builder JS controls, GM agent tools, and runtime evaluators. Hardcoded enum lists in PHP/JS/schema are deleted.
3. **Draft vs published separation.** Drafts may use draft-scoped IDs and be freely reshaped; publication maps them deterministically to stable canonical IDs and immutable published versions. Published versions are never rewritten.
4. **Validate at edit time, gate at publish time.** Structural/ID errors are caught on save and in the builder immediately; publish runs the same rule set and blocks on errors only. Warnings never block publish.
5. **No silent loss.** Every authored field either maps to a publication column or is explicitly deprecated with a migration; nothing is silently dropped or replaced by hardcoded constants.
6. **Catalog-driven UI.** The builder does not hardcode option lists; controls are generated from catalog entry metadata (`control`, `allowed_values`, `required_fields`, `allow_custom`).

---

## 3. Architecture overview

```
                    ┌──────────────────────────────────────────┐
                    │        Canonical DB (system of truth)     │
                    │  dc_canonical_catalog_sets/_entries (new) │
                    │  dc_canonical_quests, dc_canonical_*_refs │
                    └───────────────┬──────────────────────────┘
                                    │ CanonicalCatalogService (cached)
        ┌───────────────┬───────────┼─────────────┬──────────────────┐
        ▼               ▼           ▼             ▼                  ▼
 JSON schema      PHP validators  Builder JS   GM agent tools   Runtime evaluators
 x-catalog-ref    StorylineAuthoring  (embedded   DescribeStoryline  ObjectiveTypeService
 (structure)      DraftService       catalog     AuthoringContract  QuestGoalContract
                  QuestGoalContract  bootstrap)  Tool               EffectDefinition...
                  StorylineQuestRecordBuilder
                  QuestValidatorService
```

Authoring pipeline after this design:

```
draft payload (process_flow.chapters/scenes/tasks[approaches[objectives]], objects)
   │  normalizeDraft()            — legacy alias migration, defaults
   │  validateDraft()             — schema + catalog + structural + ID rules
   ▼
persisted draft revision
   │  stageTwoFlowChecks()        — stage completeness + findings (jump links)
   ▼
publish
   │  StorylineQuestRecordBuilder — metadata, rewards, prerequisites, IDs
   │  buildQuestlineFromTaskRows  — runtime branch_choices/objectives (unchanged shape)
   │  applyCanonicalTemplateProcessFlowEdits — chapters → scenes → quest_ids/gates
   ▼
canonical published version (immutable)
   │  runtime: QuestTrackerService / StorylineManagerService
   ▼
journal display + quest play + objective refs tables
```

---

## 4. System of truth: canonical option catalog (Problems 8 & 9)

### 4.1 Data model

**Delivery boundary (R5, Q05):** Q1 migrates one existing slice —
`objective_types` plus its derived status modes — and reuses existing
authorities where they already own a concern (`QuestGoalContract` owns
visibility values, `QuestRewardContract` owns reward shapes,
`QuestValidatorService` owns prerequisite shapes). The two tables below are
the target model for that slice. The broader set roster in §4.2 is an
inventory of later rollout targets, **not** Q1 deliverables; each additional
set moves only when its consumers move with it (Q17). Do not bulk-create all
sets, all CLI commands, or all generated UI in Q1.

Two new canonical tables in `dungeoncrawler_content.install` (names follow existing `dc_canonical_*` convention):

**`dc_canonical_catalog_sets`**

| Column | Type | Notes |
|---|---|---|
| `set_key` | varchar(64) PK | e.g. `objective_types` |
| `set_version` | varchar(32) PK | semver, bumped on publish |
| `schema_version` | varchar(64) | payload schema version |
| `label` | varchar(255) | human name |
| `description` | text | |
| `source_hash` | varchar(64) | sha256 of canonical serialized entries |
| `is_current` | tinyint | 1 for exactly one version per set |
| `published_at` | int | |
| `published_by` | varchar(191) | actor |

**`dc_canonical_catalog_entries`**

| Column | Type | Notes |
|---|---|---|
| `set_key` | varchar(64) PK | |
| `set_version` | varchar(32) PK | |
| `entry_key` | varchar(128) PK | machine value used in payloads |
| `label` | varchar(255) | |
| `description` | text | player/GM-facing explanation |
| `sort_order` | int | |
| `status` | varchar(16) | `active` / `deprecated` / `retired` |
| `payload` | text (big) JSON | type-specific contract + UI metadata |
| `published_at` | int | |

Existing tables `dc_canonical_quests`, `dc_canonical_objective_*_refs` remain the published-object side; `dc_canonical_storyline_*` remains published storyline side. Objective type payloads absorb the current `config/objective_type_options.json` entries verbatim (`object_contract`, `status_check`, `default_completion_criteria`) so that file becomes a seed.

### 4.2 Catalog sets (rollout inventory)

Only the first row (and its derived status modes) is in Q5's slice. Rows below
it are later rollout candidates, listed so consumers and hardcoded copies are
inventoried; none is authorized for automatic exposure. Entries configure
behavior already implemented by a handler; they never add executable mechanics.
`quest_types` awaits D4, `scene_trigger_types` awaits D5, and `composite`
awaits D1 (see §4.4 and Q08).

| Set key | Entries | Consumers |
|---|---|---|
| `objective_types` | `collect`, `kill`, `investigate`, `interact`, `explore`, `escort`; **`composite`** excluded from new authoring until D1 and Q08 | schema ref, `ObjectiveTypeService`, `StateValidationService`, builder objective editor, runtime evaluator |
| `objective_status_modes` | from existing `status_check.mode` values | `ObjectiveTypeService`, progress evaluation |
| `approach_visibility` | `known`, `discoverable`, `secret` (reuse `QuestGoalContract::VISIBILITIES`, do not fork) | schema ref, builder, publish |
| `prerequisite_modes` | `any`, `all` | builder, publish, `QuestGoalContract` |
| `branch_trigger_types` | `player_choice`, `action`, `objective_result`, `skill_result`, `actor_state`, `environment_state`, `item_state`, `timer`, `gm_decision` | schema ref, builder, runtime branch resolver |
| `branch_trigger_interactions` | `other`, `attacked`, `killed` | schema ref, builder, runtime |
| `trigger_subject_types` | `institution`, `actor`, `task` | schema ref, builder, runtime |
| `trigger_measures` | `members_lost`, `dead`, `fled`, `lost`, `completed`, `failed`, `superseded` (payload: `allowed_subjects`, `requires_at_least`) | schema ref, builder, `StorylineAuthoringDraftService` state-condition validation |
| `branch_effect_operations` | `set`, `increment`, `decrement`, `add`, `remove` | schema ref, builder, runtime |
| `branch_storyline_effects` | `lock`, `resolve`, `redirect` | schema ref, builder, runtime |
| `task_statuses` | `locked`, `available`, `active`, `completed`, `failed`, `superseded` | builder, publish, runtime (also reserved ID words) |
| `scene_trigger_types` (new) | `storyline_entry`, `previous_scene_complete`, `task_completed`, `room_entered`, `player_choice`, `timer`, `gm_manual` | §6 |
| `quest_types` | six proposed labels (`module_story`, `main_quest`, `side_quest`, `faction_quest`, `exploration`, `investigation`) pending D4; a label is exposed only once its behavior is verified | §8 publish, runtime quest filters |
| `prerequisite_types` | reuse `QuestValidatorService` shapes today; catalog entry only when that service is migrated (`level_min`, `level_max`, `completed_quests`, `reputation`, `items`) | §8, `QuestValidatorService`, builder |
| `reward_types` | `xp`, `gold`, `items`, `reputation` | §8, `QuestHelperService`/tracker, builder |
| `story_impact_kinds` | enumerates the legacy hardcoded structure | §8 publish |
| `dramatic_functions` | seed list (`setup`, `inciting_incident`, `rising_action`, `complication`, `climax`, `resolution`, `interlude`) | §6 scene authoring |

Each entry `payload` may include UI metadata so the builder can render controls from the catalog:

```json
{
  "control": "select",
  "allow_custom": false,
  "requires_objective_fields": ["item"],
  "default_value": "known",
  "ui_group": "objective",
  "order": 10,
  "object_contract": { "required_fields": ["item"], "optional_fields": ["location"], "progress_fields": ["current"], "target_fields": ["required"] },
  "status_check": { "mode": "item_acquired", "metric": "count", "target_field": "required" }
}
```

### 4.3 Service, publication and compiled artifacts

New service `src/Service/CanonicalCatalogService.php`:

- `entries(string $setKey, bool $includeDeprecated = FALSE): array` — current published version, cached in `CacheBackend` with tag `canonical_catalog`.
- `entry(string $setKey, string $entryKey): ?array`, `hasEntry()`, `assertEntry()`.
- `all(): array` — full catalog bundle for builder bootstrap and GM tools.
- `publishSet(string $setKey, array $entries, AccountInterface $account): array` — validates entries against the set's payload schema, computes `source_hash`, inserts a new immutable version, flips `is_current` in a transaction.
- `diff(string $setKey, array $entries): array` — added/changed/retired entries, used by CLI and tests.

Seeds live in `config/catalog/<set_key>.json`. For Q1's slice, a single Drush
import command (`dc:catalog:import <set_key>`, reusing the existing Drush command
registration convention in the module; no new CLI framework) creates a new set
version only when the hash changes; export/diff/verify tooling is added only
when a second set or a CI need exists (Q17). `hook_update_N` in
`dungeoncrawler_content.install` creates the tables and imports the Q1 slice.

**Historical snapshot pins (R5):** `describeStorylineObjectiveTypeSource()`
hashes the captured snapshot and `withStorylineObjectiveTypeSource()` verifies
it. Do not add fields to, reformat, or otherwise mutate captured snapshot
bytes. `ObjectiveTypeService` reads the authoring catalog from
`CanonicalCatalogService` for draft authoring; published content continues to
read the captured snapshot exactly as written. If authoring metadata must
travel into an attestation, it uses a new versioned field/format with a new
digest, never a change to an existing hashed shape.

**Authoring authority:** PHP reads the current catalog from `CanonicalCatalogService` (DB). Published content continues to use its attested catalog snapshot. **Builder:** `GmStorylineBuilderController` embeds the authoring catalog in the page as `<script type="application/json" id="dc-authoring-catalog">`; the server validates submissions against the draft's selected version, not whatever options happen to be open in a browser tab. **Schema:** static schema files replace hardcoded enum arrays with a vendor-neutral marker:

```json
"type": "string",
"x-catalog-ref": "objective_types"
```

`StorylineAuthoringDraftService::validateDraft()` resolves every `x-catalog-ref` after JSON-schema validation and enforces membership against the DB catalog (including `status: active|deprecated` policy — deprecated allowed with warning, retired rejected). `StateValidationService::validateAgainstContract('objective_type_options')` resolves through the same service. `ObjectiveTypeService` uses the service as the authoring source instead of reading `config/objective_type_options.json` at line 423, while its published-snapshot reader stays unchanged (see historical pins above).

**Contract test** (`tests/src/Unit/Service/CanonicalCatalogParityTest.php` + JS test):

1. Every `x-catalog-ref` in a migrated schema resolves to an existing set.
2. Every imported slice set's seed file matches the current published DB version hash, and the captured snapshot format hashes identically to the pre-change fixture.
3. Every builder option list for a migrated field (`FIELD_COLLECTIONS`, selects, `renderQuestOutline` visibility list when migrated) is derived from the catalog — a static scan asserts no hardcoded literal lists remain for catalog-backed fields.
4. Every GM tool contract for the migrated slice (`DescribeStorylineAuthoringContractTool`) exposes exactly the catalog sets it references.
5. Runtime evaluator registry in `ObjectiveTypeService` covers every exposed `objective_types` entry and nothing else.

### 4.4 Resolving the known drift

- `composite` exists in `objective_type_options.json`/`ObjectiveTypeService` but not the draft schema enum. It stays unavailable for new authoring in Q1. If D1 is approved, Q08 selects one nested representation and exposes it only after child progress, ownership, dependency, and builder parity pass; if D1 is declined, Q08 removes it from new authoring options while preserving historical pins.
- `config/objective_type_options.json` becomes seed-only for the migrated slice; the file may be reduced to a pointer or removed after the first import update and consumer cutover.
- The two evaluator sources (authoring `ObjectiveTypeService` vs runtime evaluator registry) are reconciled for the migrated slice by making both resolve the exposed entries through the catalog service, with the parity test above.

### 4.5 Adding/changing options later

Catalog-only changes may add descriptive entries or configure behavior already supported by the deployed handlers. A new trigger, effect, reward, or objective mechanic requires an implemented handler and end-to-end coverage before the catalog may expose it. Changes to current catalog entries must not reinterpret a published version.

---

## 5. Unified goal / approach / objective model (Problem 1)

### 5.1 Target authoring shape

`process_flow` becomes:

```jsonc
{
  "chapters": [ /* §6 */ ],
  "scenes":    [ /* §6; replaces journal_entries */ ],
  "tasks": [
    {
      "task_id": "collect-the-rocks",
      "title": "Collect the rocks",
      "chapter_id": "chapter-1",
      "scene_id": "scene-1",
      "order": 10,
      "status": "available",
      "goal": { "goal_id": "goal-collect-rocks", "text": "Collect all 7 rocks", "completion": "any_approach" },
      "approaches": [
        {
          "approach_id": "approach-search-upper",
          "label": "Search the upper rooms",
          "visibility": "known",              // catalog: approach_visibility
          "objective_ids": ["obj-find-rock-upper"],
          "reveal_when": { "objective_id": "obj-find-rock-upper" }, // optional; structured
          "outcome_label": "The upper rooms are cleared",
          "rewards": { "xp": 20, "items": [{ "item_id": "item-rock", "quantity": 2 }] },
          "target_task_id": null, "target_scene_id": null, "terminal": false,
          "decision_choice_id": null           // optional link to a branch_choices decision (§5.3)
        }
      ],
      "gm_notes": "", "open_resolution": false,
      "unlocks_after": [], "unlocks_to": ["reach-the-cave"], "unlock_condition": "",
      "prerequisite_mode": "all",
      "quest_metadata": { /* §8 */ }
    }
  ],
  "objectives": [
    {
      "objective_id": "obj-find-rock-upper",
      "task_id": "collect-the-rocks",          // required; derived from owning approach, kept for runtime shape
      "description": "Find the rock in the upper rooms",
      "type": "collect",                        // catalog: objective_types
      "item": "item-a-collectible-rock-the-quest-requires-7",
      "required": 7,                            // normalized integer count (§7)
      "location_id": "", "target": "", ...      // type-specific fields per object_contract
    }
  ],
  "branch_choices": [ /* decisions only; may attach an approach_id and may carry effects */ ],
  "conflicts": [],
  "narrative_architecture": {}
}
```

Rules:

- **Every task has exactly one goal** (`goal` object; legacy scalar `goal_text` is read as `goal.text` during migration).
- **Scripted goals** complete when one approach's full criteria are satisfied. `open_resolution` is a reserved candidate field pending D5; it is not exposed in authoring unless D5 approves it. If approved, it is an explicit evidence-backed GM-only mode (not a goal with an accidentally empty objective list) and the canonical draft writer must gain a tested representation before the builder/tools expose it. The runtime already accepts it; authoring does not yet.
- **Every objective belongs to exactly one approach** through `approach.objective_ids`. `objective.task_id` must equal the owning approach's task (denormalized for the runtime shape; both are validated for equality). An objective referenced by zero approaches is an orphan error.
- **Objective ownership is single-source**: `approach.objective_ids` is the authoritative membership list. `objective.task_id` is derived/maintained by the builder, never hand-edited independently.
- **Legacy objectives without approaches** are migrated by wrapping them in a generated approach:
  `{ approach_id: "approach-<task_id>-primary", label: goal.text ?: "Main path", visibility: "known", objective_ids: [...] }`.
- **`objective_completion_criteria`** is removed from `required` in the schema and becomes a read-only legacy alias normalized on load to `process_flow.objectives`; saving writes only the new field. It stays readable for already-published versions (which are immutable).

### 5.2 Goals vs. choices vs. approaches

Today an approach is encoded inside `branch_choices[].approach` plus top-level `approach_*` fields, while `branch_choices` is also the decision/branch model. That conflates "ways to achieve the goal" with "decisions that change state". The unified design separates them:

- `task.approaches[]` is the canonical container for ways to achieve a task goal, including visibility, reveal, rewards, outcome label, redirect targets and terminal flag.
- `process_flow.branch_choices[]` remains the **decision** model (trigger + effects + optional target). A decision may reference an approach via `approach_id` and may carry `storyline` effects (`lock|resolve|redirect`) as today. Pure approaches need no trigger/effects.
- The bridge emits the approach block consumed by `QuestGoalContract::fromStorylineNode()` and `QuestTrackerService`. Preserve valid legacy behavior where equivalent, but do not use first-objective completion as a proxy for full approach completion or let choice projection overwrite authored unlocks. Remove redundant draft producers after migration; historical published readers are not a second draft-authoring path.

### 5.3 Builder representation (minimal, non-shelved part)

The quest outline (`renderQuestOutline`) already renders goals and "ways". This design changes its data source from `branch_choices` with `approach_*` fields to `task.approaches` + `process_flow.objectives`:

- Each task card shows Goal → Ways → Objectives.
- "Add a way" creates an approach; "Make this a way of achieving the goal" moves an objective into an approach.
- The raw `objective_entries` collection UI is replaced by objectives nested under their approach (the full inline editor polish is in the shelved UI plan §12; Q1 ships a functional structured editor, not raw JSON).
- Payload assembly writes `task.approaches`, `process_flow.objectives`, and only non-approach decisions in `branch_choices`.

### 5.4 Migration

- At the draft boundary, a versioned migration converts `objective_completion_criteria` to `objectives`, folds approach fields into `task.approaches`, and preserves actual decisions. An unambiguous legacy scripted task with no approaches gets one primary approach. Conflicting mixed shapes or ambiguous refs become actionable migration findings, not fallback reads.
- Q1 writes only the target quest shape and leaves the journal shape alone. Q2 changes quantity and metadata; Q3 separately migrates `journal_entries` to `chapters` and `scenes`. Use one payload version progression, including explicit recognition of the known legacy shape.
- Preserve pre-migration draft revision snapshots and rehearse restoring them with the compatible writer. Existing published versions and pins are untouched. Remove superseded draft readers/writers after all callers migrate.

---

## 6. Journal / chapter / scene model — full design (Problem 7)

### 6.1 Current state and gaps

- Scenes exist only as `process_flow.journal_entries[]` with required `chapter_id, scene_id, title, summary` and optional `order`, `trigger` (free string), `room_ids`, narrative annotations.
- No explicit chapter entities: `applyCanonicalTemplateProcessFlowEdits()` requires the published template to already have a chapter and falls back to the first existing chapter; unknown chapters throw `storyline_draft_unknown_chapter`. Builder defaults `chapter_id` to `${storylineId}-chapter`; publish synthesizes a chapter named "primary chapter".
- `order` and `trigger` are not populated by the builder, so scenes have no authored sequence and no typed entry condition.
- Tasks link to scenes through `task.scene_id`; at publish, `tasks_by_scene` derives `scene.quest_ids`. Stage 2 already checks that a task points to an authored scene, but the publication path still has a positional fallback and there is no ordering coherence between scene order and task unlock chains.
- Journal display uses raw IDs in places and gates are stored as string `gates[0].trigger` / `progression_gate`.

### 6.2 Target model

**Chapter** (`process_flow.chapters[]`):

| Field | Type | Rules |
|---|---|---|
| `chapter_id` | string | unique in draft; ID hygiene §9 |
| `order` | int | unique; 1-based preferred, gaps allowed |
| `title` | string | required; player-facing |
| `summary` | string | optional |
| `themes` | string[] | optional |

**Scene** (`process_flow.scenes[]`, replacing `journal_entries`):

| Field | Type | Rules |
|---|---|---|
| `scene_id` | string | unique in draft; ID hygiene |
| `chapter_id` | string | required; must reference an existing chapter |
| `order` | int | required; unique within chapter |
| `title` | string | required; player-facing name used in journal (no raw IDs) |
| `summary` | string | required; shown in journal |
| `entry_text` | string | optional long-form journal text (new; replaces nothing, adds missing narrative slot) |
| `trigger` | object | `{ type: catalog scene_trigger_types, ref_id: string?, condition: string? }` |
| `room_ids` | string[] | mapped to canonical room/asset references at publish |
| `character_ids` | string[] | referenced actors |
| `central_conflict` | string | existing annotation, retained |
| `dramatic_function` | string | catalog `dramatic_functions` |
| `themes` | string[] | |
| `foreshadows_scene_id` | string | must reference an existing scene, and must not create a cycle |
| `relationship_changes` | object[] | existing shape retained |
| `task_ids` | string[] | **derived** (tasks whose `scene_id` matches); the payload may send it, but the server recomputes it and validates it matches |

**Task ↔ scene**: `task.scene_id` remains the single source for task ownership. A scene may host any number of tasks. `scene.task_ids` exists only as a derived read model.

### 6.3 Ordering, triggers and gating

- **Scene order** is within a chapter (`order` unique per `chapter_id`). Chapter order defines chapter sequence in the journal. Trigger types below are candidates; expose only those with an approved event/evaluator and verified activation/replay behavior (D5).
- **Qualified triggers for Q3:** `storyline_entry` and `previous_scene_complete` only, assuming D5 approves that initial pair. Other candidate entries in `scene_trigger_types` are catalog-internal, not offered by the builder or accepted as new authoring until an approved runtime event/evaluator path exists. For reference, `task_completed`/`room_entered`/`player_choice` would require `ref_id`, `timer` a `condition`, and `gm_manual` nothing — all unexposed pending D5.
- **Default triggers** applied by the builder/normalizer using only qualified triggers:
  - First scene of the storyline: `storyline_entry`.
  - First scene of a later chapter: `previous_scene_complete` (all tasks in the last scene of the previous chapter complete) unless authored otherwise.
  - Subsequent scenes in a chapter: `previous_scene_complete`.
- **Gating vs triggers.** A scene trigger controls **when the scene becomes active (journal reveals it / quests unlock)**. The existing `gates[0].progression_gate` text is derived from the typed trigger for backward compatibility (`previous_scene_complete` → "Complete the previous scene"; `task_completed` → "Task <ref> completed"; etc.) and no longer authored as a free string.
- **Unlock coherence.** If task A `unlocks_to` task B and B is in an earlier scene (lower chapter order, or same chapter lower order), emit warning `task_unlock_scene_order_conflict`; if it is an error for the runtime (unlocks_after pointing backwards in scene order), see §10.
- **Reachability.** A scene unreachable from the storyline entry via ordered progression or unlock edges emits warning `scene_unreachable` (errors only when a published quest is unreachable, handled in Stage 2/publish gate).

### 6.4 Draft → published mapping

Publication (`applyCanonicalTemplateProcessFlowEdits` rewritten as `buildChaptersFromDraft()`):

```
draft.chapters[order] → template.chapters[] = {
  chapter_id, order, name: title, summary, themes,
  scenes: draft.scenes[order] mapped to {
     scene_id, name: title, summary, order,
     quest_ids: derived task_ids,
     asset_references: room_ids as {asset_type:'room', asset_id, asset_role:'scene-room', source_scope:'scene'},
     gates: [{ trigger: derived_gate_text, progression_gate: derived_gate_text, trigger_type, trigger_ref }],
     entry_text, character_ids, ...
  },
  quest_ids: union of scene quest_ids
}
```

- The builder no longer depends on pre-existing chapters in the template; chapters are created from `draft.chapters`. The "primary chapter" fallback survives only for legacy drafts with no `chapters` (migration synthesizes one chapter titled from the storyline).
- `scene_annotations` in `buildStorylineAnalysisMetadata()` reads `scenes` (with `journal_entries` alias).
- Quest tags keep `[module, storyline_id, chapter_id, scene_id]` so runtime grouping/filtering is unchanged.
- `dc_canonical_storyline_quests` already stores `chapter_id`/`scene_id`/`source_scope`; no schema change needed there.

### 6.5 Builder UI (Q3 deliverable)

Replace the flat "Scenes in order (N)" list with a chapter/scene manager:

- **Chapters**: ordered list with Add/Rename/Reorder/Delete. Delete blocked while it contains scenes unless reassigned.
- **Scenes** inside each chapter: card with order controls, title, summary, typed trigger selector (catalog `scene_trigger_types`), a ref picker shown when the trigger requires one, room bindings, narrative annotations (collapsible), and the list of hosted tasks with links to the task cards.
- **Task card**: shows its scene as a select grouped by chapter (plus "Create scene here").
- **Completeness per scene**: "2 tasks · 2 playable".
- Save payload writes `chapters`, `scenes`; hydration accepts `journal_entries` for legacy drafts.

This chapter/scene manager is **not** shelved — it is part of the core journal/scene deliverable (Q3, Q14–Q15). Only the deeper editor polish listed in §12 is shelved.

### 6.6 Validation rules

Covered in §10, codes prefixed `chapter_`/`scene_`/`task_scene_`.

### 6.7 Migration from `journal_entries`

Normalizer rule (idempotent):

1. If `chapters` is absent: create one chapter per distinct `chapter_id` found in `journal_entries`, in first-appearance order, titled from the existing template chapter name if available, else `"Chapter N"`. If `journal_entries` is empty, create a single chapter from the storyline title (keeps publish validation that requires ≥1 chapter satisfied for legacy drafts).
2. Convert each journal entry to a scene: `title`→`title`, `summary`→`summary`, `order`→int (index if missing), `trigger` string→`{type:'storyline_entry'|'previous_scene_complete', condition: text}` (first scene → `storyline_entry`, later scenes → `previous_scene_complete`; legacy free text is preserved in `condition` and surfaced as a warning when it does not match the derived gate text). This relies on D5 qualifying that pair; if D5 decides otherwise, Q14 ships only the qualified subset and blocks unqualified entries as migration findings.
3. Keep legacy fields `central_conflict`, `dramatic_function`, `themes`, `character_ids`, `foreshadows_scene_id`, `relationship_changes` as-is.
4. Set `schema_version = journal-model-v1`.

---

## 7. Quantity model & required object dependencies (Problem 5)

### 7.1 Problem

Live example: objective `collect-all-7-rocks` has `type: collect`, `required: "7"`, `item: ...rock-the-quest-requires-7`. The item generation spec has purpose "A collectible rock. The quest requires 7." but no quantity field. Authoring reports **1** pending item; runtime `materializeCollectQuestItemsForActivePhase` spawns `target_count` (7) instances of that one item definition. Stage 2 never compared the objective count to the item spec.

### 7.2 Model

- **Demand:** `required` is a positive integer for countable objectives.
  Convert recognized legacy integer strings once; reject malformed values or
  lossy coercions. Non-countable types do not take a count.
- **Identity:** Seven interchangeable rocks can mean one canonical definition
  and seven qualifying instances; seven distinct stones need separate
  identities. Stackability controls inventory behavior, not either count.
  Verify how campaign-generated definitions and instance content IDs relate
  to the canonical item before treating that dependency as realized.
- **Supply:** A declared provision is an authoritative count only when its
  source and owner are known. Distinguish unknown supply from an explicit
  shortfall; warn on unknown supply only when it prevents readiness assessment.
  Distinguish runtime spawns, authored placements, and other supported sources;
  avoid counting the same instance twice.
- **Reference linkage:** Use one typed dependency projection for stage checks,
  pending creation actions, and canonical reference output. Include whether
  concurrent objectives consume or share supply; mutually exclusive paths
  must not be summed by default.

### 7.3 Pending required-objects summary

Extend the existing uncommitted work (`draftHierarchyStatus()` dependency metadata + `objectEditors.itemCreate` prefill links) to operate on the unified model:

- Compute requirements across all tasks → approaches → objectives, plus rewards (`approach.rewards.items`) and `unlocks` targets.
- Group by typed requirement and source, recording the referenced identity,
  demand, known supply if any, the producer responsible for it, and which
  paths require it. Keep a draft spec distinct from a resolved canonical definition.
- Pending count semantics: "1 missing item definition × 7 required" instead of implying 7 separate definitions; distinct definitions count individually.
- Create links carry the requested identity, demand, purpose, and referring
  path. Creating a spec advances the dependency state; clear a finding only
  when the state required by that check is actually satisfied.
- The same projection feeds the Items and Actors Framework stages and the
  Stage 2 task findings. Their completion criteria remain distinct.

### 7.4 Non-item counts

`kill`/`investigate` counts (`required` > 1) are allowed only if the catalog object contract declares a count metric; for target-based types with a single canonical actor the count must be 1 unless the actor spec declares `quantity`/`squad` (new optional actor spec field `quantity`, same model). This keeps the rule uniform: **countable objective ↔ target definition count**.

---

## 8. Quest metadata & publication tightening — full scope (Problem 4)

### 8.1 What is lost today (full scope)

`StorylineQuestRecordBuilder::questRecord()` currently hardcodes/ignores:

| Field | Today | Consequence |
|---|---|---|
| `quest_type` | always `module_story` | Runtime filters/search by quest type are meaningless; side/faction quests cannot be expressed |
| `level_min` / `level_max` | always 1 / 1 | `QuestValidatorService` level prerequisite branch is never effective for builder quests |
| `estimated_duration_minutes` | always 20 | Scheduling/pacing data unusable |
| `prerequisites` | always `[]` | `QuestValidatorService::validatePrerequisites` exists and supports `level_min/max`, `completed_quests`, `reputation`, `items` — but is dead for authored quests |
| `tags` | module/storyline/chapter/scene only | No author tags |
| `base/quest rewards` | xp 60 hardcoded, gold via regex over text | Rewards not author-controlled; gold parsing fragile |
| `story_impact` | hardcoded structure | Authored story impact not represented |
| approach `rewards` | not in `generated_rewards`; applied only at runtime from `achieved_approach.rewards` when present | Published quest record under-declares its rewards; tools/UI can't show them |
| `unlocks_after`, `unlock_condition` | not published as prerequisites | Unlock logic only works through the storyline tasklist, not quest availability API |
| `gm_notes`, `open_resolution` | publish drops or partially maps | GM-only info lost on the canonical record |
| `objective_completion_criteria` | still validated/published but not authored anywhere | Legacy requirement causes false publish errors |

"The full scope" of Problem 4 is therefore **not** just one field: it is that the draft→quest record mapping is a hardcoded fixed template rather than a 1:1 mapping of authored quest metadata, prerequisites and rewards, so ~10 authored/publish-time concepts are silently replaced or dropped, and the runtime prerequisite machinery is inert.

### 8.2 Authored metadata model

**Storyline-level defaults** (`process_flow.quest_defaults`, new):

```jsonc
{
  "quest_type": "module_story",
  "level_min": 1, "level_max": 1,
  "estimated_duration_minutes": 20,
  "rewards": { "xp": 60, "gold": 0 },
  "story_impact": { "world_state_changes": [], "faction_standing_changes": [], "reputation_changes": [] }
}
```

The example preserves the legacy level band. Use fixtures to verify the rest
of the legacy mapping, including rewards derived from item specs, rather than
assuming these defaults produce identical records for existing drafts.

**Per-task overrides** (`task.quest_metadata`, optional; any key overrides the storyline default):

| Key | Type | Catalog/validation |
|---|---|---|
| `quest_type` | string | `quest_types` catalog |
| `level_min`, `level_max` | int 1–20 | min ≤ max |
| `estimated_duration_minutes` | int ≥1 | |
| `tags` | string[] | |
| `prerequisites` | object | keys from `prerequisite_types`: `level_min`, `level_max`, `completed_quests[]` (published quest/task IDs in this storyline or canonical), `reputation[]` `{faction,min}`, `items[]` `{item_id,quantity}` |
| `rewards` | object | `reward_types`: `xp`, `gold`, `items[]` `{item_id, quantity}`, `reputation[]` |
| `story_impact` | object | validates against `story_impact_kinds`, referencing storyline actors/factions/institutions |
| `gm_notes` | string | GM-only; authoritative value remains `task.gm_notes` in the draft, published to a new nullable `gm_notes` column on `dc_canonical_quests` (added in the Q11 update hook), excluded from `objectives_schema`, `generated_rewards`, player journal/progress projections and GM-agent public tool output unless the caller holds GM permission |
| `open_resolution` | bool | reserved candidate pending D5; not authored unless approved; maps to/from legacy string/bool when approved |

**Approach rewards** live on `approach.rewards` (same `rewards` structure; items must exist in draft specs or canonical catalog → pending requirement §7.3). Publication writes the task base `rewards` into `generated_rewards` and carries each approach's rewards only in its approach/choice block; the base reward is not merged with or unioned into approach rewards, and `completeQuest()` keeps selecting the achieved approach's reward or the base reward, exactly one, never a union.

### 8.3 Publication mapping

`StorylineQuestRecordBuilder::questRecord()` becomes a pure mapping:

```
quest_type          ← task.quest_metadata.quest_type ?? quest_defaults.quest_type
level_min/max       ← task.quest_metadata level (or quest_defaults)
estimated_duration  ← task.quest_metadata ?? quest_defaults
tags                ← [module, storyline_id, chapter_id, scene_id, ...task.tags]
prerequisites       ← task.quest_metadata.prerequisites ?? {}
                     { level_min, level_max, completed_quests, reputation, items }
generated_rewards   ← base quest rewards only; keep approach rewards separate
story_impact        ← task.quest_metadata.story_impact ?? quest_defaults.story_impact
gm_notes            ← task.gm_notes
```

The listed columns exist in `dc_canonical_quests` except `gm_notes`. Contract for `gm_notes` (chosen, no alternative path): Q11's update hook adds a nullable `gm_notes` text column to `dc_canonical_quests`, populated on publish from `task.gm_notes ?? ''`; it is versioned with the `(template_id, version)` row so republishing creates a new version's note. `StorylineQuestRecordBuilder::questRecord()` maps it directly; reader projections that are player-facing or exposed to non-GM callers omit the field. Legacy rows read as empty. Publish validates prerequisite structure and references; the campaign runtime evaluates eligibility against the player and campaign. Do not copy alternative approach rewards into `generated_rewards` or change the current selection rule implicitly.

### 8.4 Backward compatibility & defaults

- Legacy drafts without `quest_metadata`/`quest_defaults` publish through seeded defaults and get a warning `quest_metadata_default_used` (non-blocking) so authors know they are on defaults.
- **R4 fixture proof:** before asserting that seeded defaults reproduce legacy output, Q09/Q11 add fixtures capturing the current constants (version/schema, levels, duration, prerequisite/reward shape, inventory level band, gold extraction) and assert the new path equals them. If any seeded value differs, the default is corrected or the difference is called out explicitly; it is not waved through as "legacy".
- Published canonical versions are immutable; no republish is forced.
- `gold` regex extraction from text is removed from the publish path; `quest_defaults.rewards.gold` replaces it. Legacy published quests keep whatever they were published with.

### 8.5 Validation rules

`quest_metadata_*` codes in §10. Publish gate blocks on invalid catalog values, level bounds, unknown prerequisite/reward item refs, and prerequisite shapes not supported by `QuestValidatorService`.

---

## 9. ID hygiene & reference integrity (Problem 6)

### 9.1 ID format

- Proposed pattern: `^[a-z0-9]+(?:-[a-z0-9]+)*$` plus a 2–96 character length check for new task, objective, approach, decision, chapter, scene, and goal IDs. Verify composed IDs against consumer and storage limits before cutover.
- **Reserved words** (rejected as IDs): all `task_statuses` catalog values (`available`, `locked`, `active`, `completed`, `failed`, `superseded`), `true`, `false`, `null`, `none`, `all`, `any`, `primary`, `default`, `new`, `item`, `task`, `objective`, `scene`, `chapter`. Reserved list is stored in the catalog set `reserved_ids` so validation and builder share it.
- The Rocks draft uses `available` as both task ID and status. A draft-only rename may improve clarity, but it does not fix a missing canonical quest; reference classification and first-publication ordering must be handled independently.

### 9.2 Scoping & uniqueness

- Draft-scoped uniqueness enforced immediately on create/rename (builder + server `validateDraft()`):
  - `chapter_id` unique among chapters.
  - `scene_id` unique among scenes.
  - `task_id` unique among tasks.
  - `objective_id` unique among objectives (global within draft, because `approach.objective_ids`, `reveal_when.objective_id` and choice effects reference them).
  - `approach_id` unique among approaches (global within draft for stable references).
  - `decision_id` (`choice_id`) unique among branch choices.
  - `goal_id` unique among tasks (or use one goal per task keyed by task; goal_id optional, defaults `<task_id>-goal`).
- Generated defaults use the same allocator (`createIdentifierAllocator`), never bare random/blank.

### 9.3 Draft IDs vs published IDs

- Publication records the draft→published mapping in the published quest's `source_data` and `dc_canonical_storyline_quests` (`quest_template_id`, `chapter_id`, `scene_id`). Published quest template IDs are derived deterministically from the storyline template + draft task ID; the mapping is stored, not recomputed on read.
- **IDs are immutable once referenced**: once an ID is referenced by another object (objective referenced by an approach, task referenced by unlock/choice/target_task_id, scene referenced by task, actor referenced by objective/character_ids), renaming it must go through a **Rename** action that rewrites all references in the same transaction and returns the count of references updated. Otherwise rename is disabled with a tooltip listing referrers.
- Deleting a referenced object requires an explicit resolution: **Unlink and delete**, **Unlink and keep**, or **Cancel**, and orphan detection runs immediately afterward (`orphan_references` findings). The builder's "Unlink" action must never leave a dangling ID silently.
- IDs of deleted objects are not reused in a draft; the allocator keeps a per-draft tombstone set (stored with the draft metadata) to prevent accidental re-use that would revive stale references in old revisions.

### 9.4 Edit-time vs publish-time enforcement

- **Recommended policy pending D2:** distinguish two classes. (a) *Incomplete but well-formed authored content* (missing goal, empty approach, unresolved object dependency, unreferenced placeholder) may be autosaved; the builder flags it immediately on the affected card, `validateDraft()` returns the findings, and Stage completion/publish stays blocked. (b) *Malformed payloads or write conflicts* (invalid JSON shape against the schema, unknown fields, type errors, stale `revision`/conflict) are rejected at save with an inline error; the draft revision is not advanced and the caller must resolve. Do not record D2 as approved until the Board confirms; Q06/Q07 implement the recommended policy only after confirmation, and the server never silently drops the failing field.
- **Publish-time:** all edit-time rules + cross-object/canonical checks (canonical existence, quantity, metadata, prerequisites) must pass with zero errors. Warnings do not block and cannot be "accepted away" into hiding published errors (the existing accepted-warning model remains for warnings only).

---

## 10. Stage 2 validation framework (Problems 3, 5, 6, 7, 8)

### 10.1 Validator architecture

- **Single owner:** new service `QuestStructureValidatorService` holds the declarative rule list. It is the only place structural rules live; `StorylineAuthoringDraftService` injects it and never duplicates rules as inline methods. Each rule returns findings: `{ code, severity: error|warning|info, path, message, object_ref: {type,id}, actions?: [{label, action, payload}] }`.
- Rules resolve enums/contracts via `CanonicalCatalogService`.
- `StorylineAuthoringDraftService::stageTwoFlowChecks()` maps validator findings into the existing stage check rows and UI hint list; `draftHierarchyStatus()` and `validateDraft()` call the same validator and add only their own non-structural checks (revision freshness, publication state), so edit-time, Stage 2 and publish never disagree.
- Stage 2 completeness for a task = goal present + ≥1 approach + every approach ≥1 objective + all objectives valid contracts + all targets defined. A task cannot be "playable" otherwise; the stage percentage is computed from playable tasks, not presence of arrays. Exception only if D5 approves `open_resolution`: an evidence-backed open-resolution task counts as playable without scripted approaches, and the exception is encoded as one rule, not an empty-objective bypass.

### 10.2 Check catalogue

Existing checks retained (migrated to the unified model): `flow_scene_rows`, `flow_task_rows`, `flow_task_scene_links`, `flow_task_unlocks`, `flow_tasks_have_objectives`, `flow_objective_links`, `flow_objective_contracts`, `flow_objective_actions`, `flow_choice_contracts`, `flow_validation`, plus `authoredChoiceFindings` codes.

New/strengthened checks:

| Code | Severity | Rule |
|---|---|---|
| `task_goal_missing` | error | Task has objectives/approaches but no goal text |
| `task_goal_without_approach` | error | Task goal exists with zero approaches (no completion path) |
| `approach_without_objectives` | error | Approach has empty `objective_ids` |
| `approach_visibility_invalid` | error | Visibility not in catalog `approach_visibility` |
| `approach_objective_task_mismatch` | error | `approach.objective_ids` entry belongs to another task or is unknown |
| `approach_reveal_target_unknown` | error | `reveal_when.objective_id` or `touchpoint` ref does not resolve |
| `objective_orphan_task` | error | Objective `task_id` missing/unknown or not referenced by any approach |
| `objective_duplicate_id` | error | Duplicate objective ID (moved earlier: also edit-time) |
| `objective_type_invalid` | error | Type not in `objective_types` catalog (handles `composite` correctly) |
| `objective_contract_missing_field` | error | Missing field mandated by catalog `object_contract.required_fields` (e.g. `collect` needs `item`, `kill` needs `target`) |
| `objective_count_invalid` | error | Countable type without integer `required` ≥ 1 (or non-countable with count) |
| `objective_item_spec_missing` | error (with create action) | `collect` item not in draft generation specs or canonical catalog |
| `objective_item_quantity_unspecified` | warning | Unknown supply prevents readiness assessment |
| `objective_item_quantity_insufficient` | error | Known authoritative supply cannot satisfy required demand |
| `objective_actor_spec_missing` / `objective_location_spec_missing` | error (with create action) | Target actor/location/room not defined |
| `composite_children_invalid` | error | Composite has zero children or unknown child IDs / cycle |
| `chapter_duplicate_id` / `chapter_order_invalid` | error | Duplicate chapter ID; duplicate/invalid order |
| `chapter_without_scenes` | error | Chapter has no scenes |
| `scene_duplicate_id` / `scene_chapter_unknown` | error | |
| `scene_order_invalid` | error | Missing/duplicate order within chapter |
| `scene_trigger_invalid` | error | Trigger type not in `scene_trigger_types`; missing `ref_id`/`condition` when required |
| `scene_trigger_ref_unknown` | error | Trigger ref doesn't resolve (task/scene/room) |
| `scene_unreachable` | warning | No progression path from `storyline_entry` to this scene |
| `scene_foreshadow_cycle` | warning | Foreshadow chain cycles |
| `scene_name_missing` | error | Title/summary empty (player-facing text) |
| `task_scene_unknown` | error | `task.scene_id` missing or unknown (strengthens `flow_task_scene_links`) |
| `task_unlock_target_unknown` | error | `unlocks_to`/`unlocks_after` target unknown |
| `task_unlock_scene_order_conflict` | warning | Unlock points to a task in an earlier scene |
| `task_id_invalid` / `task_id_reserved` / `task_id_duplicate` | error | §9 |
| `orphan_reference` | error | Any stray ID after unlink/delete (covers choices, reveals, unlocks, rewards, scenes) |
| `choice_trigger_unparsed` | error | `trigger_when`/where not valid structured object (UI must never store `{unparsed}`) |
| `choice_effect_target_unknown` | error | Effect target task/scene/actor/state does not resolve (complements `choice_source_task_unknown`, `choice_state_subject_unknown`) |
| `branch_choice_duplicate_id` | error | Duplicate decision/choice ID |
| `quest_metadata_default_used` | warning | Task inherits storyline defaults silently (§8.4) |
| `quest_metadata_invalid` | error | Quest type/level/duration/prereq/reward/story-impact outside catalog or contract |
| `prerequisite_item_unknown` | error | Prerequisite/reward item ref not resolvable |
| `reward_item_spec_missing` | error (with create action) | Approach/base reward item not defined |
| `story_impact_target_unknown` | error | Story impact refers to unknown actor/institution/faction |
| `task_failure_strands_story` | warning | Existing, retained |
| `auto_complete_choice_generated` | info | Informational note that a synthetic completion path will be published |
| `choice_trigger_source_missing` | warning | A projected approach or branch choice has an empty trigger `source_id`; the runtime trigger cannot resolve a measurable source |
| `choice_clone_signature_risk` | warning | Two or more tasks author functionally identical approach choices (same label/trigger/target), matching the runtime `choice_cloned_across_tasks` signature |

The existing `continuation_replaced_by_choices`, `approach_rewards_invalid`, `choice_outcome_repeated` remain. `choice_trigger_source_missing` and `choice_clone_signature_risk` are emitted from `authoredChoiceFindings()` as non-blocking projection warnings; writes are not rejected for them.

### 10.3 Publish gate policy

- **Errors** block the stage that owns the finding and, for publication errors, storyline publication. A Stage 2 quest error does not invalidate a district's independently verified publication receipt. Errors can never be accepted.
- **Warnings** are visible, can be accepted/acknowledged, and do not block publish. Accepted warnings remain reopenable (existing behavior).
- Stage 2 check rows show counts by severity and jump links (`object_ref` + optional action payload) to the exact builder field or create-link.

### 10.4 UI representation

- Per task card: goal/approach/objective completeness badge and inline error list.
- Stage 2 panel: grouped findings (Tasks, Scenes, Objectives & Objects, Choices, Metadata) with "Fix" links; pending required objects list with create actions.
- No raw IDs displayed as names: resolve title/label, show ID only in tooltip/copy control.

---

## 11. Catalog ↔ builder parity (Problem 9)

Full parity means for every choice the player/author can make, the catalog entry and builder control are the same list, and the catalog entry's `payload` describes the control:

1. **Single source:** builder options come from the embedded catalog JSON (DB). JS never declares option lists. PHP validators never declare option lists.
2. **Generated controls:** builder helper `renderCatalogControl(setKey, path, value, options)` reads `payload.control` (`select`, `multiselect`, `toggle`, `number`, `text`), `allowed_values`, `default_value`, `ui_group`, `requires_fields`. Used for: task status, approach visibility, prerequisite mode, trigger type, trigger measure (filtered by `allowed_subjects`), effect operation, storyline effect, objective type, quest type, reward type, scene trigger type, dramatic function.
3. **Dependent fields:** objective type change shows only fields required/allowed by that entry's `object_contract` (e.g. `collect` → item + required; `kill` → target + required; `explore` → location; `interact` → target + `requires_check`), matching `ObjectiveTypeService`'s `required_fields`/`optional_fields`.
4. **Paths inventory parity test:** a test enumerates every authoring path (`process_flow.*`, `objects.*`, `branch_choices.*`) whose values are catalog-backed; for each it asserts a builder control exists, a validator rule exists, and the catalog set exists.
5. **GM tools parity:** `DescribeStorylineAuthoringContractTool` returns the same sets (fetched from `CanonicalCatalogService`) so agent-authored drafts use identical options.
6. **Retired/deprecated entries:** retired entries are rejected; deprecated entries are hidden from new controls but displayed/preserved when editing existing objects, with a warning.

---

## 12. Shelved plan: authoring UI gap plan (Problem 2)

Status: **design captured, intentionally NOT scheduled** in the main implementation gates. Scope to pick up later:

1. **Inline goal/approach/objective editor** on quest cards, replacing `objective_entries` raw collection (Q1 ships a minimal structured version; the shelved plan is the polished editing UX: inline add/edit/reorder, per-type forms, validation hints, keyboard flow).
2. **Structured trigger & effects editor** replacing raw JSON text fields and brittle `JSON.parse` / `'true'` handling: typed trigger builder (type, interaction, source picker, condition builder for `when`), effect editor (actor/environment/storyline sections with target pickers), no freeform JSON exposed; legacy raw JSON kept read-only for compatibility.
3. **Approach rewards editor** with item picker + quantity, xp/gold/reputation (pairing with §8).
4. **Expose hidden/unwired fields:** `unlocks_after`, `unlock_condition`, `prerequisite_mode`, `visibility`, `terminal`, `target_scene_id` with proper semantics instead of hidden defaults.
5. **Per-goal "at least one way" completeness UI** with guided "Add a way"/"Make this a way" flow and coverage summary.
6. **`reveal_when` structured editor** (never store `{unparsed}`): choose objective/touchpoint picker.
7. **Quest metadata editor** (type, level band, duration, prerequisites builder, rewards, story impact).
8. **Journal/scene authoring polish:** rich text `entry_text`, preview of the player-facing journal, foreshadowing picker.
9. **Accessibility & plain-language messages:** every validation code has a human sentence, field anchor and resolution action; keyboard navigable; contrast/shift-tab behavior audited.

Each item can become its own ticket; design notes above are sufficient to implement without re-discovery.

---

## 13. Additive opportunities (beyond fixing problems)

These are new capabilities, not restatements of the problems (the 9 original opportunities largely overlapped the 9 problems; this list is the added value). They are numbered **O1–O10** here; the checklist adds **O11–O14** as further opportunities. All are shelved except the pieces explicitly pulled into gates: O10's typed readiness/finding projection is core to Q13 (the full UI/CLI checklist product stays shelved).

1. **Quest blueprint library (canonical, parameterized).** Canonical DB-stored quest patterns ("Collect N of X", "Defeat <boss>", "Investigate <lead> then choose <approach>", "Escort <npc> to <place>") that expand into tasks, approaches, objectives, scenes and required object specs with placeholders. Authors instantiate from a gallery; GM agents can instantiate from the same catalog. Reduces blank-page authoring and keeps patterns validated.
2. **Quest playthrough simulator.** A headless service that walks the draft/published questline graph (scenes, tasks, unlocks, approaches, objectives, triggers, conditions, rewards) and simulates every approach path: verifies reachability, completion, reward grantability, item materialization counts (e.g. 7 rocks), unlock ordering and dead ends. Surfaced as "Test run" in Stage 2 with a per-path report. Catches the exact class of bugs that came up (inconsistent unlock order, unreachable scene, quantity mismatch).
3. **Dependency graph + impact analysis.** Derive a graph from draft plus published canonical refs (`dc_canonical_objective_*_refs`): storyline → chapters → scenes → tasks → approaches → objectives → actors/items/rooms/districts. Uses: (a) visual graph export (JSON + SVG/Mermaid); (b) "what breaks if I retire/delete X" — integrates `CanonicalDefinitionService` lifecycle/quarantine/retired lists to list affected storylines/quests before a canonical object changes.
4. **Canonical quest template reuse across storylines.** Published canonical quests (with metadata §8) become selectable building blocks: "Add existing quest" in the builder, storing a version pin (`dc_canonical_storyline_quests`) and merging prerequisites. Turns one-off quests into a reusable library and exercises the canonical DB as truth.
5. **Authoring contract supply for GM agents.** Export a complete machine-readable authoring contract (catalog sets + schema + builder operations + validation codes) via a Drush command and a tool, so agent-authored drafts and human UI share one contract; add a conformance test that samples generated agent operations against `validateDraft()`.
6. **Authoring/publish telemetry & validation analytics.** Record validation findings at draft save/publish (code, count, stage) to identify the most common authoring failures; expose a summary to guide UI investment. Purely anonymized counts.
7. **Draft semantic diff & rollback.** Content-hash + semantic diff between draft revisions ("added approach, changed quest_type, removed scene") rather than raw JSON diff; preview impact of publishing a draft against the currently published version; one-click rollback to a prior revision.
8. **Player-facing text quality linter.** Checks that player-facing strings (`goal.text`, `approach.label`, `objective.next_step`, scene title/summary/entry_text) exist and contain no raw IDs/placeholders, flags weak/differs-from-canonical names, and can auto-suggest a `next_step` from the objective type payload. Improves the journal and quest log without changing mechanics.
9. **Runtime stall feedback into authoring.** Aggregate `QuestTrackerService` progress events to show authors e.g. "participants frequently stall at objective X" on the task card. Closes the loop between authored difficulty and actual play.
10. **Publish readiness checklist API.** A single `GET`-style service output per draft (`ready: bool`, grouped errors/warnings with actions, counts, estimated fixes) consumed by the UI, GM tools and CLI — one canonical answer to "can I publish and what's left", replacing scattered status checks.

Prioritization suggestion for later scheduling: #2 (simulator) and #1 (blueprints) highest value; #3 (impact analysis) and #4 (reuse) leverage the canonical DB directly; the rest are incremental.

---

## 14. Implementation plan

Q01–Q19 are the implementable gates; each records its acceptance evidence in
the [delivery checklist](QUEST_SUBSYSTEM_DELIVERY_CHECKLIST.md). Gates run in
order Q0 → Q1 → Q2 → Q3 → Q4. Q02–Q03 are the publication-integrity slice and
may run alongside Q04–Q05 after Q01, but Q1's schema and goal-model writes do
not start until Q02–Q03 pass. Steps marked "if D5 approves" or "if D1
approves" are conditional; until the decision is recorded, the gate delivers
only the non-D-dependent portion and leaves the option unexposed.

**How a gate is done**

- Scope and files are fixed by the gate; new services named here are the
  single owner for their concern. Do not add a parallel helper or second
  writer "for now".
- Only files touched by the gate are changed. Existing uncommitted working
  tree changes (pending-item create links, actor tooling, unrelated edits)
  are not reverted, committed, or folded in unless the gate names them.
- Fixtures are original, project-authored content; do not copy live Rocks
  draft records or third-party IP. No gate writes to the live draft or the
  symlinked production runtime.
- Focused tests only (see §Cross-cutting test strategy). Run from
  `/var/www/html/dungeoncrawler`:
  - PHPUnit unit: `./vendor/bin/phpunit -c web/modules/custom/dungeoncrawler_content/phpunit.xml --filter <TestClass>`
  - PHPUnit kernel/functional tests need an isolated `SIMPLETEST_DB` (a
    scratch test database, never the site DB).
  - Node contract test: `node web/modules/custom/dungeoncrawler_content/tests/<name>.js`
  - JS fixture files for builder contract tests live alongside the existing
    `tests/*_contract_test.js` files; use original fixture data.
- Before editing, confirm expected test names. If an existing fixture or
  helper already covers a case, extend it instead of creating a duplicate.
- Record in the checklist: date, gate ID, focused command(s) + result,
  evidence path/link, and any deviation. Check a box only when its acceptance
  evidence exists and passes.
- **Done:** gate exit criteria pass, checklist updated, no other gate's
  behavior changed, and removal/rollback notes below are accurate.

### Q0 — Approval, baseline, and publication integrity (Q01–Q03)

#### Q01 — Decisions, baseline fixtures, published snapshots

- **Owner/files:** checklist decisions section; new fixture directory
  `tests/fixtures/quest_subsystem/` (JSON fixtures + `README.md` with capture
  command and hashes). No application code changes.
- **Depends:** none.
- **Steps:**
  1. Record D1–D5 decisions (approve, reject, or amend) with date and
     approver in the checklist. Do not infer approval from silence.
  2. Capture pre-change published snapshots used by later pins: objective-type
     option snapshot hash (from `ObjectiveTypeService` / captured snapshot
     mechanism) and representative `dc_canonical_quests` rows; store expected
     format/hash in the fixture README. Use read-only Drush on the site DB;
     store hashes and row copies without secrets or live player data.
  3. Author an original Rocks-shaped draft fixture under
     `tests/fixtures/quest_subsystem/rocks-shaped.json`: one task
     `task_id: "available"`, one goal "Collect all 7 rocks", one legacy
     collect objective requiring 7, one approach-less objective set, one item
     generation-spec token with no quantity/stackability, one journal entry.
     It is a synthetic equivalent of the reported shape, not a live export.
  4. Record baseline focused test results (read-only) for
     `ObjectiveTypeServiceTest`, `ObjectiveContractAuditTest`,
     `StorylineQuestRecordBuilderTest`, `StorylineQuestGateTest`.
- **Migration/fixtures:** fixtures directory only; no schema or DB migration.
- **Focused tests:** the four baseline commands above, run unchanged.
  Include result lines in evidence.
- **Evidence:** decisions recorded; fixture paths + hashes in README; baseline
  test output.
- **Exit:** D1–D5 recorded; fixtures exist and are referenced by later gates;
  existing baseline tests pass without modification.
- **Rollback:** delete the fixture directory and unrecord decisions; nothing
  runtime touched.

#### Q02 — First publish, ownership, and external references

- **Owner/files:** `src/Service/StorylineAuthoringDraftService.php`
  (`validateDraft()`, pending-dependency classifier around line 1586,
  `publishLockedDraft()`, `publishTaskQuestRecords()`),
  `src/Service/StorylineManagerService.php` (linked quest ownership
  ~8755–8825), `src/Service/StorylineQuestRecordBuilder.php` (projected
  candidate validation), `src/Service/CanonicalQuestTemplateService.php`
  (owner-aware writer). New kernel test
  `tests/src/Kernel/StorylinePublicationIntegrityTest.php`.
- **Depends:** Q01 fixtures and D decisions.
- **Steps:**
  1. Classify each linked quest reference by provenance: draft-owned
     candidate (no canonical row yet, projected from this draft) vs external
     pinned canonical quest (requires existing row with matching owner and
     pinned version).
  2. Stop requiring an existing canonical row for draft-owned candidates;
     validate their projected records (identity, owner, objective contracts,
     metadata) before insert. Keep the existing failure for missing external
     quests, wrong owner, and unavailable pins.
  3. Publish quest candidates and the storyline through the owner-aware
     writer instead of a pre-insert ownership lookup. Remove the replaced
     check; do not keep both paths.
- **Fixtures/tests:** isolated kernel test with Rocks-shaped valid draft plus
  four cases: missing external quest, wrong owner, unavailable pin, valid
  draft-owned quest. Assert DB rows after publish.
- **Evidence:** kernel test command + pass output; checklist Q02 checked.
- **Exit:** checklist Q02 acceptance passes; renaming `available` is never
  treated as the fix.
- **Rollback:** revert the code changes; no schema change in this gate.

#### Q03 — Atomic publish, retry, reuse, and stable IDs

Q03 is split into four slices. Each slice changes one concern, has its own
focused test set, and must be green before the next starts. The kernel suite
is unavailable in this environment (`phpunit.xml` has no kernel dir and no
`SIMPLETEST_DB`); the cases below run as isolated SQLite unit tests using
the real `CanonicalQuestTemplateService` writer instead of a new kernel test.
That deviation is recorded in the checklist update log.

**Authoring model (Board, 2026-12-16):** the storyline builder has one active
draft that is trustfully updated/modified in place. Q03 adds **no** authoring
draft-versioning system and **no** new validation checks. Version receipts
and published rows in `CanonicalQuestTemplateService` already exist; Q03
only makes the publish path use them atomically, idempotently, and with
scoped identities. Existing validation stages stay exactly as they are.

##### Q03a — Scoped quest identity and projection mapping

- **Owner/files:** `StorylineQuestRecordBuilder.php`,
  `StorylineAuthoringDraftService.php` (draft source, template definition,
  questline, linked-quest sync, publish/capture projections, pending
  publication), `tests/src/Unit/Service/StorylineQuestRecordBuilderTest.php`,
  `StorylineDraftPatchTest.php`, new
  `tests/src/Unit/Service/StorylineQuestPublicationIdentityTest.php`.
- **Depends:** Q02.
- **Rules:**
  1. One shared helper
     `StorylineQuestRecordBuilder::scopedQuestId(string $storyline_id,
     string $task_id): string` derives the canonical quest template ID from
     the storyline template ID plus raw task identity, never display text.
     It is deterministic, immutable, unique across storylines, ≤100 chars,
     and matches `^[a-z0-9][a-z0-9_-]{0,99}$`; empty identity throws
     `InvalidArgumentException('storyline_quest_record_identity_required')`.
     Hash suffix guards sanitization collisions and truncation.
  2. Raw task IDs stay the authoring/validation identity for payload
     rows, objectives, branch choices, reward matching, and error text.
     Only projected canonical outputs use scoped IDs: quest record
     `template_id`; `metadata.draft_owned_quest_ids`; chapter/scene
     `quest_ids`; `questline` node/primary/ordered/unlocks/choice target
     IDs; `linked_quests` keys; `quest_source_captures`;
     `publishDraftQuestTemplates`/`recordDraftQuestSource` receipts.
  3. `buildQuestlineFromTaskRows()` and
     `synchronizeLinkedQuestsWithTasks()` take the storyline template ID and
     map raw task IDs to scoped IDs in one place. `synchronizeLinkedQuests`
     preserves external links and migrates a legacy raw self-link entry to
     the scoped key rather than leaving a duplicate.
  4. `draftPendingPublication()` and the `validateDraft()` pending filter
     match owned quests by scoped ID/message while keeping raw task input.
- **Focused tests:** scoped ID determinism/format/length/empty-identity;
  scoped template_id from `questRecord()`; questline/scene/linked-quest
  mapping; legacy raw link migration; pending-publication message matching;
  two storylines with the same `task_id` produce different IDs. Update
  existing raw-ID assertions in the two test files.
- **Exit:** all focused tests pass; no publish behavior changed yet.
- **Rollback:** revert the helper and mapping edits; no schema change.

##### Q03b — Transactional publish rollback

- **Owner/files:** `StorylineAuthoringDraftService.php` publish path,
  `CanonicalQuestTemplateService.php` transaction guards,
  `tests/src/Unit/Service/StorylineDraftPatchTest.php`.
- **Depends:** Q03a.
- **Rules:** Quest candidate writes/publications, storyline template
  publish, and draft status update run in one transaction. Any failure
  from the existing error paths (invalid objective, writer/owner error,
  receipt mismatch, conflict) rolls back all of: draft status/receipt,
  canonical quest rows, publication/source-history rows, and canonical
  storyline row. No new validation rules are introduced.
- **Focused tests:** rollback assertions after failure at objective
  validation, quest publication, and storyline save; standalone quest
  publish rollback leaves no partial quest rows.
- **Exit:** rollback tests pass with row-count assertions.
- **Rollback:** revert code/tests; no schema change.

##### Q03c — Idempotent reuse of existing canonical writer

- **Owner/files:** `CanonicalQuestTemplateService.php` (one owner-aware
  publish-or-reuse method), `StorylineAuthoringDraftService.php`
  `publishTaskQuestRecords()`, `tests/src/Unit/Service/StorylineDraftPatchTest.php`.
- **Depends:** Q03b.
- **Rules:**
  1. Exact repeat of the same publish reuses the existing receipt/result
     without inserting a duplicate publication or bumping versions.
  2. Republishing unchanged content reuses the latest published canonical
     row and version from the existing writer; no new canonical row or
     version bump.
  3. Republishing changed content reuses the existing canonical writer's
     next-patch publication path without rewriting an immutable published
     row. This is the existing canonical quest template versioning, not a
     new authoring draft-versioning system.
  4. `create_only` existing-row receipts include complete version/source
     fields; receipt validation still hard-fails on mismatch.
  5. Keep one writer path; no second publish implementation.
- **Focused tests:** same-receipt retry, unchanged reuse (assert version and
  row counts), changed version (assert new patch and prior version
  intact), repeat changed publish idempotent.
- **Exit:** focused tests pass; no duplicate rows or unintended bumps.
- **Rollback:** revert new helper and call-site edits; document any schema
  change (none expected).

##### Q03d — Standalone quest sources and cross-storyline evidence

- **Owner/files:** `StorylineAuthoringDraftService.php`
  (`publishDraftQuestTemplates`, `recordDraftQuestSource`,
  `questSourceCaptures`, `recordDraftQuestSource` tests),
  `StorylineQuestPublicationIdentityTest.php`,
  `docs/QUEST_SUBSYSTEM_DELIVERY_CHECKLIST.md` update log.
- **Depends:** Q03c.
- **Rules:** Standalone task publishing and source recording stage through
  the same scoped ID/writer, return scoped receipts, are atomic on failure,
  and do not claim storyline publication. Two unrelated storylines with the
  same raw task ID publish distinct canonical quests without owner or
  publication collision.
- **Focused tests:** standalone `publishDraftQuestTemplates` create/replay
  and `recordDraftQuestSource` with scoped ID; two-storyline same-task-ID
  publish through real writer with distinct rows/owners.
- **Exit:** all six Q03 acceptance cases pass; IDs asserted; checklist Q03
  evidence and update log recorded.
- **Rollback:** revert code/tests; document any schema drop (none expected).

### Q1 — Catalog and unified goals (Q04–Q08)

#### Q04 — Catalog authority inventory

- **Owner/files:** new `docs/CATALOG_AUTHORITY_INVENTORY.md` (linked from
  `docs/README.md`); read-only inspection of `ObjectiveTypeService.php`,
  `config/objective_type_options.json`, `config/schemas/storyline_authoring_draft.schema.json`,
  `js/gm-storyline-builder.js` (`renderQuestOutline()`), GM tools, and
  runtime evaluator handlers.
- **Depends:** Q01.
- **Steps:**
  1. For each objective-type option authority record: path, what it owns,
     who reads it, and its target as canonical-catalog consumer or retired
     path.
  2. List every enabled-by-one-authority-only mismatch (e.g. `composite`)
     and the handler/router path each type needs.
  3. Choose the first migration slice (`objective_types` + derived status
     modes) and name every call site to migrate or retire in Q05–Q07.
- **Focused tests:** none required; optionally add a failing parity test in
  Q05. Evidence is the inventory doc plus review.
- **Exit:** inventory complete for the slice; every authority has an owner
  and a retirement or migration step.
- **Rollback:** delete the doc and README link.

#### Q05 — One catalog slice in the Canonical DB

- **Owner/files:** `dungeoncrawler_content.install` (new
  `dc_canonical_catalog_sets` / `dc_canonical_catalog_entries` tables per
  §4.2), new `src/Service/CanonicalCatalogService.php`, new
  `src/Commands/CatalogCommands.php` with `dc:catalog:import <set_key>`,
  existing `ObjectiveTypeService.php` reader split (authoring reads catalog,
  published replay reads snapshot), new unit test
  `tests/src/Unit/Service/CanonicalCatalogServiceTest.php`, new kernel test
  `tests/src/Kernel/CanonicalCatalogImportTest.php`, new PHP parity test
  `tests/src/Unit/Service/ObjectiveTypeAuthorityParityTest.php`.
- **Depends:** Q04 inventory; Q01 snapshot hashes.
- **Steps:**
  1. Add tables with `set_key` + `set_version` keys and single-current-version
     constraint.
  2. Seed the `objective_types` slice (and derived status modes) from the
     approved source; store a versioned snapshot hash. Import writes a new
     version only when content changes (put/retry is a no-op for identical
     content) and preserves old versions for historical pins.
  3. Reject an entry whose `handler` is not in the executable handler map;
     the import fails loudly with the entry key.
  4. Switch authoring readers (schema generation, builder options, validation
     enum) to the catalog; leave published replay reading its historical
     snapshot. Retire the replaced JSON authority read for authoring, keeping
     the snapshot fixture for historical pins.
  5. Confirm the historical snapshot format hashes identically to Q01's
     pre-change fixture.
- **Focused tests:** the two new tests plus
  `ObjectiveTypeServiceTest` (updated for reader split) and
  `tests/src/Unit/Service/ObjectiveContractAuditTest.php`.
- **Evidence:** import command output, migration hook, test passes; checklist
  Q05 checked.
- **Exit:** one current version per set; retry safe; historical pins
  preserved; handler-less entry rejected; authoring parity test passes.
- **Rollback:** disable the authoring read switch (revert code); tables can
  remain unused, or drop them in a documented follow-up update hook.

#### Q06 — Unified goal/approach/objective authoring model

- **Owner/files:** `storyline_authoring_draft.schema.json`,
  `StorylineAuthoringDraftService.php` (normalizer/migration + save
  validation), builder payload assembly in `js/gm-storyline-builder.js`,
  new unit test `tests/src/Unit/Service/StorylineQuestModelMigrationTest.php`,
  new JS contract test `tests/storyline_quest_model_contract_test.js`.
- **Depends:** Q05 (catalog enum) and D2.
- **Steps:**
  1. Add `goal`, `approaches[]`, and approach-owned objective membership to
     the draft schema; mark legacy `objective_entries` and approach-bearing
     `branch_choices` as read-only legacy input.
  2. Write one idempotent, versioned draft migration: wrap legacy objectives
     in a primary approach, preserve objective/task IDs, rewards, and
     non-approach branch effects; report ambiguous/conflicting shapes.
  3. Reject malformed payloads and conflicting mixed shapes (e.g. both
     unified and legacy definitions disagreeing) loudly; apply the D2
     save policy for incomplete-but-well-formed content only after recorded.
  4. Remove legacy writers so only the unified model is saved going forward.
- **Fixtures/tests:** legacy single-objective, multi-objective with approach
  choices, non-approach branch decisions, malformed mixed shape, malformed
  schema case; assert repeat migration is byte-identical and IDs/rewards are
  preserved.
- **Evidence:** test commands + passes; checklist Q06 checked.
- **Exit:** only unified model writable; migration repeatable; conflicts
  rejected.
- **Rollback:** keep drafts on `schema_version`; migration is additive on
  read, code revert leaves stored draft data intact.

#### Q07 — Published bridge and retirement of old goal/way producers

- **Owner/files:** `StorylineAuthoringDraftService.php`
  (`buildQuestlineFromTaskRows()` ~6449 and the unlock overwrite ~6555),
  `QuestGoalContract.php`, `QuestTrackerService.php` if a verified gap
  requires it, builder JS; new unit test
  `tests/src/Unit/Service/QuestGoalBridgeParityTest.php`; JS contract
  `tests/storyline_quest_goal_bridge_contract_test.js`.
- **Depends:** Q06; D5 if GM-only resolution is in scope.
- **Steps:**
  1. Project unified model into the existing `QuestGoalContract` /
     `QuestTrackerService` published shape without changing runtime shape.
  2. Stop overwriting authored `unlocks_to`/`unlock_condition` with the
     synthesized player-choice bridge.
  3. Ensure every objective in an approach must complete before that
     approach resolves; each approach keeps its own rewards; no union.
  4. Remove superseded goal/way producer paths once all callers write the
     unified model.
  5. If D5 approved, add the tested GM-only `open_resolution` representation;
     otherwise keep it unexposed and test rejection.
- **Fixtures/tests:** multi-objective approach fixture, alternative-reward
  fixture, explicit-unlock fixture, D5 conditional fixture.
- **Evidence:** test passes; checklist Q07 checked.
- **Exit:** bridges preserve unlocks and rewards; multi-objective completion
  correct; D5 behavior as decided.
- **Rollback:** revert bridge and JS; runtime services untouched unless a
  tested gap was fixed (revert that change separately with its test).

#### Q08 — Composite objective qualification

- **Owner/files:** `ObjectiveTypeService.php`,
  `config/schemas/storyline_authoring_draft.schema.json`,
  `StorylineQuestRecordBuilder.php` (`rowErrors()` allowed list),
  `ObjectiveTypeService` handler map/authoring option list, builder JS
  options, new unit test
  `tests/src/Unit/Service/CompositeObjectiveContractTest.php`.
- **Depends:** D1 and Q05.
- **Steps:**
  - **If D1 approves:** wire any missing authoring option/validator/rowErrors
    for `composite` only after verifying nested child completion, nested refs,
    and rejection of duplicate or cyclic child ownership; add these tests.
  - **If D1 rejects:** remove `composite` from new authoring options across
    schema enum, PHP option list, and builder JS; keep runtime handler and
    published pins replayable; assert a draft cannot select it.
- **Evidence:** test passes; D1 decision linked; checklist Q08 checked.
- **Exit:** authoring options match the supported handler set; published
  composite pins still replay.
- **Rollback:** revert option/schema edits; published handlers remain.

### Q2 — Dependencies, metadata, and readiness (Q09–Q13)

#### Q09 — Typed dependency projection

- **Owner/files:** new `src/Service/QuestDependencyProjectionService.php`;
  callers `StorylineAuthoringDraftService::draftHierarchyStatus()` (~2791)
  and object-stage metadata, `StorylineQuestRecordBuilder.php`
  (prerequisites/rewards), GM tools, new unit test
  `tests/src/Unit/Service/QuestDependencyProjectionServiceTest.php`.
- **Depends:** Q06 (unified model).
- **Steps:**
  1. Project typed requirements from objectives, prerequisites, rewards,
     scenes, and effects.
  2. Distinguish missing definition, draft spec present, canonical
     realization, and required runtime instances (count/quantity).
  3. Replace ad hoc dependency derivation in `draftHierarchyStatus()` and
     other readers with the projection; remove duplicates.
- **Fixtures/tests:** Rocks-shaped item dependency (spec only, canonical
  missing), existing canonical item, NPC/room/district/quest dependencies.
- **Evidence:** test passes; callers switched (search confirms old
  derivation removed); checklist Q09 checked.
- **Exit:** one projection used by all callers; four states distinct.
- **Rollback:** revert service and caller changes together.

#### Q10 — Collectible semantics and create links

- **Owner/files:** `QuestTrackerService.php`
  (`materializeCollectQuestItemsLocked()`, `achievedByObjectives()`),
  `QuestDependencyProjectionService.php`, builder object-stage create links
  in `js/gm-storyline-builder.js` and pending-item create work, new unit test
  `tests/src/Unit/Service/QuestCollectDependencyTest.php`, JS contract
  `tests/storyline_item_dependency_create_contract_test.js`.
- **Depends:** Q09, D3.
- **Steps:**
  1. Apply D3's collectible identity rule: interchangeable count vs distinct
     item identity, with supply required (canonical definition/spec) and
     runtime spawning kept explicit.
  2. Implement exclusive vs simultaneous demand, nested collects, hidden
     route spawning rules, and exact-completion checks in tests first.
  3. Make create links open the create form pre-filled for the actual missing
     dependency and resolve back to the original objective/reward; never
     create a duplicate item for an already-resolved dependency. Reconcile
     with existing uncommitted create-link work rather than adding a second
     path.
- **Fixtures/tests:** seven interchangeable rocks, seven distinct rocks,
  mixed, hidden route, nested collect, create-link resolution.
- **Evidence:** test passes; checklist Q10 checked.
- **Exit:** distinct fixtures behave differently as authored; no duplicate
  create path remains.
- **Rollback:** revert tracker/builder changes; fixture tests document
  semantics.

#### Q11 — Metadata, rewards, and GM-only notes

- **Owner/files:** `dungeoncrawler_content.install` (`gm_notes` column on
  `dc_canonical_quests`), `StorylineQuestRecordBuilder.php` (`objective()`
  ~59, `rowErrors()` ~141, `questRecord()` ~209),
  `QuestRewardContract.php`, `QuestTrackerService::completeQuest()`,
  player journal/progress projections and controller; extend
  `StorylineQuestRecordBuilderTest.php`, new kernel test
  `tests/src/Kernel/QuestMetadataPublicationTest.php`, new unit test
  `tests/src/Unit/Service/QuestPlayerProjectionPrivacyTest.php`.
- **Depends:** Q09, Q03, D5 if `open_resolution` mapped.
- **Steps:**
  1. Add `gm_notes` column + `questRecord()` mapping; exclude it from
     `objectives_schema`, rewards, player projections, and non-GM tool
     output.
  2. Capture legacy constants in fixtures (R4) and assert seeded defaults
     reproduce them; fix or document any difference.
  3. Verify base vs approach reward selection remains route-only; remove
     gold text regex from the publish path, keep legacy rows unchanged.
  4. Validate prerequisites against `QuestValidatorService` shapes; publish
     rejects unsupported shapes.
- **Fixtures/tests:** round-trip metadata, default-only legacy draft,
  alternate-approach reward, player projection privacy, hidden-details
  fixture.
- **Evidence:** test passes; checklist Q11 checked.
- **Exit:** metadata round-trips; hidden data not leaked; defaults proven.
- **Rollback:** revert code; column drop in documented update hook if
  unused.

#### Q12 — ID hygiene and reference integrity

- **Owner/files:** ID allocator/normalizer and rename/unlink operations in
  `StorylineAuthoringDraftService.php` / controller endpoints; schema ID
  patterns; new unit test
  `tests/src/Unit/Service/StorylineDraftIdIntegrityTest.php`; JS contract
  `tests/storyline_draft_reference_repair_contract_test.js`.
- **Depends:** Q06.
- **Steps:**
  1. Enforce documented ID format on create/rename.
  2. Implement atomic rename rewriting all references in one transaction and
     reporting count; block rename when unreconciled referrers remain.
  3. Implement unlink-and-delete / unlink-and-keep / cancel with immediate
     orphan findings; add tombstone set preventing ID reuse.
  4. Record unknown-target findings instead of silently dropping references;
     keep published IDs and older pins valid.
- **Fixtures/tests:** rename with multiple referrers, delete referenced,
  tombstones, malformed ID, unknown target.
- **Evidence:** test passes; checklist Q12 checked.
- **Exit:** no dangling references; renames atomic; old pins unaffected.
- **Rollback:** revert code; draft data remains valid.

#### Q13 — One scoped findings path

- **Owner/files:** new `src/Service/QuestStructureValidatorService.php`
  (sole structural rule owner), `StorylineAuthoringDraftService.php`
  (`validateDraft()` ~1351, `persistedDraftStatus()` ~1774,
  `stageTwoFlowChecks()` ~3217, `draftHierarchyStatus()` ~2791),
  accepted-warning handling, builder JS finding rendering, GM tools; new
  unit tests `tests/src/Unit/Service/QuestStructureValidatorServiceTest.php`,
  `tests/src/Unit/Service/StorylineValidationScopeRefreshTest.php`, JS
  contract `tests/storyline_validation_scope_contract_test.js`.
- **Depends:** Q09, Q05, Q03 (versions must be stable enough to bind), D2
  recorded policy.
- **Steps:**
  1. Move structural rules into `QuestStructureValidatorService` returning
     scoped findings; `validateDraft()`, Stage 2, object stages, and publish
     call it. `draftHierarchyStatus()` adds only non-structural checks.
  2. Bind findings to catalog set version and linked source versions as well
     as draft revision/content hash, so canonical changes invalidate cached
     findings at unchanged draft revision.
  3. Remove stale-findings retention: refresh failure surfaces as visible
     error, not the previous findings.
  4. Apply D2 save policy for incomplete content; keep accepted warnings
     visible and reopenable; publish blocks on errors only.
  5. Compute Stage 2 completeness from playable tasks per §10.1.
- **Fixtures/tests:** same draft with changed canonical catalog/linked
  object, refresh failure, accepted warning visibility, Stage 2 vs edit
  agreement, Rocks-shaped incomplete task.
- **Evidence:** all three test commands pass; checklist Q13 checked.
- **Exit:** one rule source, scoped cache, visible failures, matching
  verdicts across edit/Stage 2/publish.
- **Rollback:** revert validator wiring in one change; keep tests to show
  removed behavior.

### Q3 — Journal and progression (Q14–Q16)

#### Q14 — Chapters, scenes, and explicit task bindings

- **Owner/files:** `storyline_authoring_draft.schema.json`,
  `StorylineAuthoringDraftService.php` (`buildTemplateDefinitionFromDraftPayload()`,
  `applyCanonicalTemplateProcessFlowEdits()`, positional fallback ~5727),
  new `buildChaptersFromDraft()` as the single chapter/scene projection,
  builder JS; new unit test
  `tests/src/Unit/Service/StorylineChapterSceneMigrationTest.php`, JS
  contract `tests/storyline_chapter_scene_contract_test.js`.
- **Depends:** Q06, D5 for trigger pair.
- **Steps:**
  1. Add explicit chapters/scenes to the draft model; idempotent migration
     from `journal_entries` naming ambiguous bindings instead of guessing.
  2. Remove positional `scene_id` fallback and both-paths divergence; both
     publishing paths call `buildChaptersFromDraft()`.
  3. Require explicit task↔scene references after migration; verify reorder
     never silently reassigns a task's scene.
- **Fixtures/tests:** single-chapter draft, multi-chapter draft, ambiguous
  binding, reorder test, legacy `journal_entries` hydration.
- **Evidence:** test passes; checklist Q14 checked.
- **Exit:** no positional bindings; deterministic projection; reorder safe.
- **Rollback:** revert code; migrated drafts keep explicit data.

#### Q15 — Executable scene triggers and reachability

- **Owner/files:** scene trigger schema and gate derivation in
  `StorylineAuthoringDraftService.php` (`buildStorylineAnalysisMetadata()`,
  `buildTemplateDefinitionFromDraftPayload()`), `StorylineManagerService.php`
  reachability/cycle checks (~6293–6353, ~7337), runtime event handling for
  qualified triggers, extend `StorylineQuestGateTest.php`, new unit test
  `tests/src/Unit/Service/StorylineSceneTriggerRuntimeTest.php`.
- **Depends:** Q14, D5.
- **Steps:**
  1. Expose only D5-qualified triggers (`storyline_entry`,
     `previous_scene_complete`); derive `gates[].progression_gate` text
     deterministically as display projection only.
  2. Verify each exposed trigger has a real runtime event path and tested
     replay behavior; unexposed candidate types remain rejected in authoring.
  3. Extend graph checks for hidden-route reachability, completion branches,
     and dead ends.
- **Fixtures/tests:** scene activation before/after trigger, replay,
  unreachable scene, dead end, hidden route.
- **Evidence:** test passes; checklist Q15 checked.
- **Exit:** every exposed gate executable and replay-tested.
- **Rollback:** revert trigger exposure; migrated scene data preserved.

#### Q16 — Minimal chapter/scene controls

- **Owner/files:** `js/gm-storyline-builder.js` (replace flat "Scenes in
  order" list), builder CSS, controller save/hydration paths if needed; new
  JS contract `tests/storyline_scene_controls_contract_test.js`.
- **Depends:** Q14, Q15.
- **Steps:**
  1. Implement Add/Rename/Reorder/Delete for chapters and scenes, task scene
     select grouped by chapter, "Create scene here", and per-scene
     completeness summary.
  2. Hydration accepts `journal_entries` for legacy drafts and writes
     `chapters`/`scenes`.
  3. Check player journal titles, order, and visibility before and after
     each supported activation.
- **Focused tests:** JS contract; corresponding PHP projection test if
  changed.
- **Evidence:** test passes; checklist Q16 checked.
- **Exit:** controls round-trip and player journal matches authored order and
  visibility.
- **Rollback:** revert JS/CSS only; saved v2 data remains valid.

### Q4 — Builder parity, cutover, and handoff (Q17–Q19)

#### Q17 — Catalog slice parity across consumers

- **Owner/files:** `ObjectiveTypeService.php`, schema/validator,
  `js/gm-storyline-builder.js`, GM agent tools, runtime handler map, new
  parity test `tests/src/Unit/Service/ObjectiveTypeConsumerParityTest.php`,
  JS contract `tests/storyline_catalog_parity_contract_test.js`.
- **Depends:** Q05, Q13; D4 recorded for quest-type labels; also gate for
  any second catalog slice (only after its consumers move with it).
- **Steps:**
  1. Compare schema enum, validator allowed list, UI options, GM tool
     options, and runtime handlers against the catalog-supported path
     inventory in both directions.
  2. Handle stale draft catalog versions and deprecated values explicitly
     (read old version or flag; never silently remap).
- **Focused tests:** parity tests for both directions and stale version.
- **Evidence:** pass output; checklist Q17 checked.
- **Exit:** no consumer advertises unsupported values or hides supported ones.
- **Rollback:** revert the newly extended slice; Q1 slice remains.

#### Q18 — Isolated end-to-end Rocks-shaped flow

- **Owner/files:** new isolated acceptance script/test under `tests/`
  (project-authored, Rocks-shaped fixture from Q01) using an isolated
  `SIMPLETEST_DB` or scratch site copy; no live draft writes.
- **Depends:** Q10, Q11, Q16, Q17.
- **Steps:**
  1. Author storyline with missing rock item, use create action to resolve
     the dependency without duplicating it, complete the 7-rock objective
     paths, publish.
  2. Activate and complete as a player; record journal visibility before and
     after activation.
  3. Compare editing view, stage scope, publication receipt, and player
     journal against the same underlying facts.
- **Evidence:** test/script output; checklist Q18 checked.
- **Exit:** full flow passes in isolation; receipts and journal agree.
- **Rollback:** none needed (test-only); scratch DB discarded.

#### Q19 — Retired paths, rollback rehearsal, and handoff

- **Owner/files:** `docs/QUEST_SUBSYSTEM_DESIGN_AND_PLAN.md` retirement
  inventory, checklist; rollback rehearsal notes.
- **Depends:** Q17, Q18.
- **Steps:**
  1. List every retired writer/reader/helper with the gate that removed it;
     confirm no competing path remains.
  2. Rehearse draft rollback in isolation using prior snapshot fixtures;
     confirm prior published pins still run and published data is not
     rewritten.
  3. Record acceptance evidence links and a handoff summary in the checklist.
- **Evidence:** retirement list, rollback rehearsal result, checklist update.
- **Exit:** one active path per concern; historical pins intact; review-ready
  evidence.
- **Rollback:** n/a (documentation and rehearsal only).

The polished editor (§12) and additive opportunities (§13 and the checklist)
remain shelved unless approved and scheduled separately. Minimal controls
required to author and qualify the core behavior ship with each slice.

### Cross-cutting test strategy

- Use focused PHPUnit and JS checks for touched contracts, isolated
  publication fixtures, and player/runtime acceptance at the slice boundary.
- Use historical snapshots to prove old pins still run; prove behavioral
  parity where promised, not byte equality for deliberately changed drafts.
- Do not use the live draft or symlinked production runtime for a write
  rehearsal. Any later production exercise is separate from these gates.

### Risks & mitigations

| Risk | Mitigation |
|---|---|
| Draft schema/format change breaks existing drafts | Normalizer on load/save with idempotent migration; legacy fields accepted; fixtures from current drafts |
| Runtime shape change breaks `QuestGoalContract`/`QuestTrackerService` | Q1 keeps the published runtime shape unchanged via the emit bridge; runtime cleanup deferred to Q4 |
| Validation strictness blocks previously publishable drafts | Severity starts conservative where uncertain; new errors documented in troubleshooting config (`config/storyline_validation_troubleshooting.json`); Board can downgrade specific codes |
| Builder JS rewrite regressions | Contract tests + keeping hydration two-way (legacy + v2) |
| Catalog publish drift | Hash checks, `dc:catalog:verify` in CI, parity tests |
| Uncommitted parallel work in the working tree | Work in isolated, scoped diffs; never revert/commit unrelated files |

### Open decisions for the Board

Use D1–D5 in the [delivery checklist](QUEST_SUBSYSTEM_DELIVERY_CHECKLIST.md#decisions-to-record-before-implementation).
Those decisions cover composite, incomplete drafts, collectible semantics,
initial quest categories, and resolution/trigger policy. Record the approval
or exceptions there before dispatching Q0.

---

## 15. Approval and delivery tracking

Use the [review and delivery checklist](QUEST_SUBSYSTEM_DELIVERY_CHECKLIST.md)
to record decisions, verification evidence, and implementation progress.

---

## Appendix A — Code-grounded detailed walkthrough

This appendix records the concrete evidence behind Sections 4–14: what the live draft contains today, exactly which code paths consume it, where each gap is in the source, and the precise before/after shapes each gate introduces. Line numbers refer to the working tree at time of writing.

### A.1 Live draft trace (`b67acd49-5283-48a5-886d-61f047140c79`)

Database state (`dungeoncrawler_content_storyline_authoring_drafts`):

| Column | Value |
|---|---|
| `status` | `editing` |
| `revision` | `24` |
| `published_template_id` | *(empty)* |
| `published_at` / `publication_receipt` | *(empty)* |
| `active_storyline_key` | `69faa46a9132d826ade564e50c1052be8f49c6d1b65657679d88aa81616bcb93` |
| `last_validation_run.validation.valid` | `false` (revision 24) |

Publication-profile errors recorded in `last_validation_run`:

1. `Storyline level range is required.`
2. `Linked quest 'available' is missing from canonical quest templates.`
3. `Progression connector 'new-dungeon-9e418a48-bootstrap-handoff' references unknown NPC source 'tavern_keeper'.`
4. `[DCV_NAV_CONNECTOR_SOURCE_INVALID] progression_connectors[0]: source_type/source_id 'npc:tavern_keeper' does not resolve to a canonical/anchored source.`

Canonical tables at time of query: 7 `dc_canonical_storylines` rows, none for this draft; 0 `dc_canonical_storylines`/`dc_canonical_quests` rows for this storyline id or title "Rocks"; 0 `dc_canonical_storyline_quests` rows overall; 174 `dc_canonical_quest_source_versions` and 62 `dc_canonical_quest_publications` for the seeded templates (`ltba-*`, `tok-*`, etc.).

Consequences this evidence establishes:

- Stage completeness percentages are computed from authoring-stage checks, independent of publication-profile validity. A stage can read 100% while the publication profile has 4 blocking errors. §10 makes this explicit: Stage 2 completeness is derived from playable tasks and the same findings shown at the top of the builder; the publish button's preflight and the stage score share one validator.
- The linked-quest error names `'available'` because that is the task ID used as a quest template ID. The status has the same spelling but is not used in the canonical lookup. Draft validation runs before `publishTaskQuestRecords()`; a new draft-owned quest and an unresolved external quest must be distinguished there.
- No canonical storyline or quest row exists yet, so every metadata loss described in §8 is still latent rather than irreversible. First successful publish is the point where the hardcoded values would become the published contract — fixing `questRecord()` before that publish is simplest.

Payload contents (`draft_payload.process_flow`):

```json
{
  "journal_entries": [{
    "chapter_id": "storyline-chapter",
    "title": "Opening scene",
    "summary": "collect all the rocks in the only scene",
    "scene_id": "draft-b67acd49-...-scene-opening-scene"
  }],
  "tasks": [{
    "task_id": "available",
    "chapter_id": "storyline-chapter",
    "scene_id": "draft-b67acd49-...-scene-opening-scene",
    "status": "available",
    "goal_text": "Collect all 7 rocks"
  }],
  "objective_completion_criteria": [{
    "objective_id": "draft-b67acd49-...-objective-collect-all-7-rocks",
    "task_id": "available",
    "type": "collect",
    "item": "draft-b67acd49-...-item-a-collectible-rock-the-quest-requires-7",
    "required": "7",
    "description": "Collect all 7 rocks",
    "next_step": "Collect all 7 rocks and hold them in the player inventory."
  }],
  "branch_choices": [],
  "conflicts": [],
  "narrative_architecture": {}
}
```

Item spec (`objects.items.generation_specs[0]`): `item_id` matching the objective's `item`, `purpose: "A collectible rock. The quest requires 7."`, `acquisition: "Found while exploring the story locations."`, `chapter_id`, `scene_id`, `quest_id: "available"`. No `quantity`, no `stackable`.

Top-level `draft_payload` has no `canonical_template` key, so `buildTemplateDefinitionFromDraftPayload()` takes the fresh-build branch, not `applyDraftEditsToCanonicalTemplate()`.

### A.2 Current code path, step by step

**Step 1 — builder JS collections.** `js/gm-storyline-builder.js` lines ~398–428 define the editable collections and their identity keys. For this draft the relevant rows are: `journal_entries` (identity key `scene_id`), `task_entries` (`task_id`), `objective_entries` (`objective_id`), `item_entries` (`item_id`). `branch_choice_entries` is empty. `renderQuestOutline()` (3754–3970) computes ways from `branch_choice_entries` rows carrying a non-empty `approach_visibility`; because there are none, the quest card shows a goal with no ways and no approach UI state.

**Step 2 — save / validate.** `saveDraft()` (4028) persists the payload; `validateDraft()` (1351) runs schema + semantic validation. For the current draft the schema accepts `required: "7"` because the objective schema types `required` loosely; `task_id: "available"` is accepted because `task_id` has no pattern; `goal_text` exists but no approach rows are required.

**Step 3 — Stage 2 checks.** `stageTwoFlowChecks()` (3217–3565) runs only when at least one of scenes/tasks/objectives/choices is non-empty. On this draft the checks that actually run are:

| Check | What it verifies here | Result |
|---|---|---|
| `flow_scene_rows` | scene id/chapter/title/summary present | pass (1 scene) |
| `flow_task_rows` | task_id unique, chapter_id/scene_id present | pass |
| `flow_task_scene_links` | task.scene_id in scene ids | pass |
| `flow_tasks_have_objectives` | ≥1 objective with matching `task_id` | pass (does **not** check goal_text, approaches, or that all objectives are claimed) |
| `flow_objective_links` | unique objective_id, known task_id | pass |
| `flow_objective_contracts` | description present + `rowErrors()` empty | pass; `is_numeric("7") && (int)"7" >= 1` is true |
| `flow_objective_actions` | anchor fields + next_step present | pass |
| `flow_choice_contracts` | branch choices | **skipped** — `branch_choices` is empty, so `approach`, `reveal_when` and choice triggers are unvalidated |
| `flow_validation` | folds progression-stage findings | depends on accepted warnings |

So the "100% · Complete" on Stage 2 means these seven presence/shape checks passed. It does not mean the task has an approach model, that `required` is an integer, that 7 rock item definitions exist, or that the publication profile is valid.

**Step 4 — publish.** `publishDraft()` (5395) → `publishTaskQuestTemplates()` (5414) → `publishTaskQuestRecords()` (5634–5667):

- `publishTaskQuestRecords()` groups `objective_completion_criteria` by `task_id`; calls `StorylineQuestRecordBuilder::questRecord($task, $rows, $payload, $storyline_id)` (line 209); calls `CanonicalQuestTemplateService::saveStorylineQuestRecord()` (1020) → `writeQuestRecord()`; on full publish also `publishStorylineQuestVersion()`.
- Then the storyline template is built by `buildTemplateDefinitionFromDraftPayload()` (5668), which for a fresh draft creates chapters from distinct `journal_entry.chapter_id` values, scenes from `journal_entries`, contacts from actors, etc.
- `buildQuestlineFromTaskRows()` (6449–6596) builds `quest_nodes[]`. For this draft the node would be:
  ```json
  {
    "quest_id": "available",
    "chapter_id": "storyline-chapter",
    "scene_id": "...-scene-opening-scene",
    "status": "available",
    "goal": {"goal_text": "Collect all 7 rocks", "gm_notes": null, "open_resolution": false},
    "choices": [{
      "decision_id": "decision-complete-available",
      "choice_id": "choice-complete-available",
      "label": "Collect all 7 rocks",
      "trigger": {"type": "objective_result", "condition": "completed", "interaction": "complete", "source_id": "...-objective-collect-all-7-rocks"},
      "effects": {"summary": "Collect all 7 rocks", "actors": [], "environment": [], "storyline": []},
      "target_quest_id": "",
      "target_scene_id": "",
      "terminal": true,
      "approach": {
        "visibility": "known",
        "outcome_label": "Collect all 7 rocks",
        "objective_ids": ["...-objective-collect-all-7-rocks"]
      }
    }],
    "unlocks_after": [],
    "unlocks_to": [],
    "unlock_condition": "player_choice",
    "prerequisite_mode": "any"
  }
  ```
- Note the original quirk in `buildQuestlineFromTaskRows()` lines 6546–6557: for any node that ends up with choices, `unlocks_to` was recomputed from non-terminal choice targets and `unlock_condition` was forced to `player_choice`, discarding authored `task.unlocks_to` and `task.unlock_condition`. For this single-node draft the result was equivalent (terminal), but for multi-task authored graphs it silently overrode author intent. Q07 enforces the runtime invariant in the bridge: `unlocks_to` equals the exact sorted unique non-terminal choice target set for nodes with choices; `unlocks_after` is derived from predecessor `unlocks_to`; `unlock_condition` defaults to `player_choice` only when authored empty, and to `complete_previous_quest`/`initially_available` when the node has no choices or unlocks; simple nodes with no choices chain to the next node. Projection warnings (`choice_trigger_source_missing`, `choice_clone_signature_risk`) surface hazards without blocking saves.

**Step 5 — canonical quest record.** `questRecord()` (lines 209–272) emits:

| Field | Current value | Hardcoded? |
|---|---|---|
| `template_id` | task_id (`available`) | authored |
| `version` | `'1.0.0'` | **hardcoded** (line 247) |
| `name` | `goal_text` or humanized task_id | authored |
| `description` | `goal_text` or joined descriptions | authored |
| `quest_type` | `'module_story'` | **hardcoded** (250) |
| `level_min` / `level_max` | `1` / `1` | **hardcoded** (252–253) |
| `prerequisites` | `[]` | **hardcoded** (255) |
| `estimated_duration_minutes` | `20` | **hardcoded** (254) |
| `tags` | `['module', storyline_id, chapter_id, scene_id]` | **hardcoded shape** |
| `objectives_schema` | `objectivePhases($rows)` | authored, with raw `target_count` |
| `rewards_schema` | `{xp: 60, gold: <regex from reward/purpose>, items: [...]}` | **xp hardcoded**, gold regex |
| `story_impact` | `{storyline_id, chapter_id, scene_id}` | **hardcoded shape** |
| `goal` / `approaches` | **not emitted** | lost on publish; only present in storyline `quest_nodes` |

`objectives_schema` detail (from `objective()` ~63): `criteria.target_count = $row['required'] ?? NULL` and `objective.target_count` copied raw. With `required: "7"` the canonical JSON stores a string. `QuestTrackerService::materializeCollectQuestItemsLocked()` (399) later casts `max(1, (int) target_count)`, so runtime survives, but schema/contract comparisons and UI display of target_count are inconsistent.

`StorylineQuestRecordBuilder::TARGET_FIELDS` (lines ~17–24) maps type → allowed target field groups: collect, kill, investigate, interact, explore, escort. `composite` (present in `config/objective_type_options.json`) is absent from `TARGET_FIELDS`, from `rowErrors()`'s "Allowed:" error list, from schema `objective.type` enum, and from `flow_objective_actions` anchor map. So a composite objective saved in the builder passes catalog lookup but fails `flow_objective_contracts` and would fail publish.

**Step 6 — canonical DB.** `dc_canonical_quests` DDL confirms columns exist for every metadata field in §8 (`quest_type varchar(50)`, `level_min/level_max int`, `estimated_duration_minutes int NULL`, `prerequisites text`, `rewards_schema text`, `story_impact text`, `tags text`, `objectives_schema longtext`, unique `(template_id, version)`). No schema change is needed for metadata; only `questRecord()` and schema `task.quest_metadata` change.

**Step 7 — runtime.** Storyline template `quest_nodes` are read by `QuestGoalContract::fromStorylineNode()` (203): approaches come from node `choices[]` that carry an `approach`; `approach_id = choice_id`; `branch = {decision_id, choice_id}`; it throws `quest_goal_approach_without_goal` if any approach exists without `node.goal`. `QuestGoalContract::validate()` (57) enforces: non-empty goal_text; approach ids unique and ≠ `other`; label + outcome_label; visibility ∈ `[known, discoverable, secret]`; discoverable needs valid `reveal_when`; each objective claimed by at most one approach; either `open_resolution` or at least one approach and at least one `known` approach. The auto-complete bridge choice above supplies `visibility: known` and `outcome_label`, so a zero-approach task still validates at runtime — which is why the current model "works" while the author sees no ways. `QuestTrackerService` materializes one item definition per collect objective and spawns `target_count` instances, and `completeQuest()` throws `quest_goal_unresolved` until the goal has a resolved approach.

### A.3 Catalog sets and their current seed sources

| Catalog set | Current source of truth today | Hardcoded copy that must be deleted |
|---|---|---|
| `objective_types` (+ `composite`, aliases, contracts, status_check) | `config/objective_type_options.json` | schema `objective.type` enum; `TARGET_FIELDS`; `rowErrors()` "Allowed:"; `flow_objective_actions` anchor map; JS objective type `<select>` |
| `objective_status_modes` (count/flag/all_children) | derived from `objective_type_options.json` | scattered `in_array($kind, ...)` checks |
| `approach_visibility` | `QuestGoalContract::VISIBILITIES` | JS `visibilityChoices` array; schema enum |
| `prerequisite_modes` (`any`,`all`) | schema enum | `buildQuestlineFromTaskRows` ternary |
| `task_statuses` | implicit: default `'available'` (schema allows any string) | `buildQuestlineFromTaskRows` `?: 'available'`; `draftHierarchyStatus`; JS status control |
| `branch_trigger_types` (9) | schema enum + `stageTwoFlowChecks` `$trigger_types` | JS trigger `<select>` |
| `branch_trigger_interactions` | schema enum + `$when_*` logic | JS |
| `branch_trigger_subject_types` (`institution`,`actor`,`task`) | schema enum + `stageTwoFlowChecks` `$when_subjects` | JS |
| `branch_trigger_measures` (`members_lost`,`dead`,`fled`,`lost`,`completed`,`failed`,`superseded`) | schema enum + `$when_measures` | JS |
| `branch_effect_operations` (`unlock`,`lock`,`reveal`,`conceal`,`redirect`,`escalate`,`resolve`,`set`) | schema enum | JS operation `<select>` |
| `branch_storyline_target_types` (`task`,`scene`,`conflict`,`chapter`,`storyline`) | schema enum | JS |
| `branch_actor_effect_interactions` (`other`,`attacked`,`killed`) | schema enum | JS |
| `scene_trigger_types` | **none** — `journal_entry.trigger` is a free string (`flow_scene_rows` requires non-empty) | builder text input; `buildTemplateDefinitionFromDraftPayload` copies the string into `gates[].trigger` and `gates[].progression_gate` |
| `quest_types` (6) | `'module_story'` hardcoded in `questRecord` | `questRecord` line 250 |
| `prerequisite_types` (`level_min`,`level_max`,`completed_quests`,`reputation`,`items`) | `QuestValidatorService::validatePrerequisites` key checks | schema (none today) |
| `reward_types` (`xp`,`gold`,`items`,`reputation`) | `QuestRewardContract` + schema | JS reward inputs |
| `story_impact_kinds` | `story_impact = {storyline_id, chapter_id, scene_id}` hardcoded | `questRecord` |
| `dramatic_functions` | schema `journal_entry.dramatic_function` free string | builder text input |
| `reserved_ids` | none | Rocks uses `available` as a task ID; reserving it is a separate policy choice |

Proposed seeds live in `config/catalog/<set_key>.json`; the canonical DB holds versioned rows. `ObjectiveTypeService` uses the catalog for authoring and keeps the existing snapshot reader for published content. Adding a catalog version inside the hashed snapshot changes its bytes and digest; preserve existing pins as written and introduce a versioned attestation format only if needed.

### A.4 Unified model — before/after for the live draft

Before (today):

```json
{
  "tasks": [{"task_id":"available","chapter_id":"storyline-chapter","scene_id":"...-scene-opening-scene","status":"available","goal_text":"Collect all 7 rocks"}],
  "objective_completion_criteria": [{"objective_id":"...-objective-collect-all-7-rocks","task_id":"available","type":"collect","item":"...-item-a-collectible-rock-the-quest-requires-7","required":"7","description":"Collect all 7 rocks","next_step":"..."}],
  "branch_choices": []
}
```

After (§5 target shape):

```json
{
  "chapters": [{
    "chapter_id": "storyline-chapter",
    "title": "Opening scene",
    "scenes": [{
      "scene_id": "...-scene-opening-scene",
      "title": "Opening scene",
      "summary": "collect all the rocks in the only scene",
      "order": 0,
      "trigger": {"type": "manual", "ref_id": "", "condition": ""},
      "room_ids": []
    }]
  }],
  "tasks": [{
    "task_id": "task-available",
    "title": "Collect all 7 rocks",
    "chapter_id": "storyline-chapter",
    "scene_id": "...-scene-opening-scene",
    "order": 0,
    "status": "available",
    "goal": {"goal_id": "goal-task-available", "text": "Collect all 7 rocks", "completion": "any_approach"},
    "approaches": [{
      "approach_id": "approach-task-available-primary",
      "label": "Collect all 7 rocks",
      "visibility": "known",
      "objective_ids": ["...-objective-collect-all-7-rocks"],
      "reveal_when": null,
      "outcome_label": "Collect all 7 rocks",
      "rewards": null,
      "target_task_id": "",
      "target_scene_id": "",
      "terminal": true,
      "decision_choice_id": null
    }],
    "quest_metadata": {},
    "gm_notes": null,
    "open_resolution": false,
    "unlocks_after": [],
    "unlocks_to": [],
    "unlock_condition": "",
    "prerequisite_mode": "any"
  }],
  "objectives": [{
    "objective_id": "...-objective-collect-all-7-rocks",
    "task_id": "task-available",
    "description": "Collect all 7 rocks",
    "type": "collect",
    "item": "...-item-a-collectible-rock-the-quest-requires-7",
    "required": 7,
    "next_step": "Collect all 7 rocks and hold them in the player inventory."
  }],
  "branch_choices": []
}
```

Migration rules (§5.4): legacy drafts with `objective_completion_criteria` are normalized on load — each orphan objective is wrapped in `approach-<task_id>-primary`; `objective_completion_criteria` is removed from schema `required` and retained as a read-only legacy alias for one release; `task_id` `available` is rewritten to `task-available` with every referencing `task_id`/`unlocks_*`/objective link updated in the same migration.

Publication bridge (§5.2): `approaches[]` map 1:1 onto `branch_choices[]` at build time. Real decisions stay in `branch_choices` (optionally linked via `approach_id`); synthetic auto-complete choices are emitted only for tasks whose approaches have no explicit decision, producing exactly the `choices[].approach` shape `QuestGoalContract::fromStorylineNode()` already consumes. Runtime shapes and `QuestGoalContract` do not change.

`StorylineQuestRecordBuilder` changes: `TARGET_FIELDS` and `rowErrors()` read the allowed target fields from the catalog's `object_contract` instead of the hardcoded map; `composite` accepted; `required` cast to int in `objective()`; `catalog` type check replaces the hardcoded `kind` expectation.

### A.5 Rocks quantity and canonical identity

The captured draft supplies demand (`required: "7"`) and an item token, but
does not declare supply. Migrate the count to integer `7`, not the supply to
`1`. The tracker presently generates campaign-local collectible definitions
and uses the authored token in instance state. Q2 must test that the item
created from the dependency link is the identity resolved by the objective
and that exactly seven qualifying pickups complete it. Include a second
fixture where each stone has a distinct identity. Do not copy the spawn model
to actor objectives without verifying the actor authority and runtime owners.

### A.6 Publication metadata mechanics

Today `questRecord()` writes version `1.0.0` for every task. The draft path
calls `saveStorylineQuestRecord()` without enabling published replay.
`writeQuestRecord()` rejects an already published `(template_id, version)`
before comparing content on that path. The delivery checklist therefore
requires explicit reuse of unchanged quest publications and allocation of new
versions for changed content before starting the model migration.

`questRecord()` should map `task.quest_metadata` and `quest_defaults` to the
record without making a second copy of inherited values in the draft. Capture
legacy rewards before removing text extraction. Publish preflight validates
prerequisite shape and references; `QuestValidatorService::validatePrerequisites()`
checks level, completed quests, reputation, and items against campaign data at
runtime.

### A.7 Journal/chapter/scene mechanics

Current gaps and exact locations:

- Schema `process_flow` requires `journal_entries`, `tasks`, `objective_completion_criteria`, `conflicts`, `narrative_architecture`; chapters and scenes exist only inside the publication template, not in the draft. Q3 promotes `chapters[]` (with nested or sibling `scenes[]`) to the authoring model and keeps `journal_entries` as a legacy alias during migration.
- Schema `journal_entry` has `additionalProperties: false` and no `foreshadowing_note`; `buildStorylineAnalysisMetadata()` reads `row.foreshadowing_note` (through the canonical scene annotation mapping) and always gets an empty string. Q3 either adds `foreshadowing_note` or moves it to `foreshadowing[]`.
- `journal_entry.trigger` is a plain string. `buildTemplateDefinitionFromDraftPayload()` copies it into both `gates[].trigger` and `gates[].progression_gate`. Q3 makes it `{type, ref_id, condition}` with `type` from `scene_trigger_types`, and generates `gates[].progression_gate` deterministically.
- `buildTemplateDefinitionFromDraftPayload()` line 5727: `$scene_id = trim((string) ($task['scene_id'] ?? $journal[$task_index]['scene_id'] ?? ''));` — tasks without `scene_id` fall back to the journal entry at the same *array index*. Reordering tasks or missing a task silently binds it to the wrong scene. Same positional fallback exists in `applyCanonicalTemplateProcessFlowEdits()`. `task.scene_id` becomes required in schema (§6.3) and the fallback is deleted.
- `js/gm-storyline-builder.js` `collectionIdentityFields` uses `'scene_id'` as the identity key for `journal_entries` (because the collection is scene-shaped) while the collection is named journal entries. Q3 renames the collection to `scenes` with identity `scene_id` and keeps `journal_entries` as hydration alias.
- Chapter derivation today: distinct `journal_entry.chapter_id` in first-seen order, `name = ucwords(chapter_id with -/_ → space)`, `summary = payload.description`, and if no journal entries exist, one synthetic chapter `Primary chapter` plus synthetic scene `Opening Scene`. Q3 introduces explicit chapter rows (`chapter_id`, `title`, `summary`, `order`, `entry_text`) and `buildChaptersFromDraft()` replacing `applyCanonicalTemplateProcessFlowEdits()`; the synthetic fallback applies only to pre-migration legacy drafts.
- Migration marker: `draft_payload.schema_version = journal-model-v1`, applied idempotently on load; legacy drafts round-trip (read legacy → author in v1 → publish v1) with no data loss. One active draft is updated in place; writes are trusted; only this published-payload model marker is versioned, not every edit.

### A.8 ID hygiene mechanics

Observed live: `task_id: "available"` equals a status word, and canonical lookup of the quest ID reports a missing row. These are separate issues. Proposed ID rules (§9):

- New IDs use the §9.1 pattern and length check; published IDs are not rewritten.
- Reserved words = `task_statuses` catalog values + `{true,false,null,none,all,any,primary,default,new,item,task,objective,scene,chapter}` from the `reserved_ids` catalog set; validation error `id_reserved_word` with a suggested alternative (`task-available`).
- Uniqueness within type per draft; cross-references resolve only within the same draft; ID immutable once referenced by a published artifact.
- Builder Rename rewrites all references in one transaction; Delete offers Unlink-and-delete / Unlink-and-keep / Cancel; per-draft tombstone set marks deleted IDs so stale references surface as `orphan_reference` rather than re-resolving to a new row with the same ID.
- Edit-time: invalid IDs allowed to autosave as warnings/errors with inline fix, but block stage completion and publish.
- Migration: rewrite `available` → `task-available` across live drafts' `task_id`, objective `task_id`, branch `source_task_id`/`target_task_id`, `unlocks_*`, and item `quest_id`.

### A.9 Delivery gates

See §14 and the [core delivery checklist](QUEST_SUBSYSTEM_DELIVERY_CHECKLIST.md#core-delivery-checklist).
For rollback, qualify restoration of a pre-migration draft revision with the
compatible writer before promoting either draft model change. Do not roll back
by rewriting published rows, changing pins, or keeping a second active writer.

### A.10 Consolidated risk register (evidence-backed)

1. **Raw `target_count` string** — live draft `required: "7"` flows into canonical `objectives_schema` uncast (`objective()` ~line 100). Runtime casts; contracts/UI may not.
2. **Version `1.0.0` + publish immutability** — the draft writer's fixed version can collide with an already published version. The writer used by that path rejects an existing publication even on unchanged input; verify no-op and changed-content publication separately.
3. **Positional scene fallback** — `StorylineAuthoringDraftService.php:5727` and the parallel line in `applyCanonicalTemplateProcessFlowEdits()`; silently misbinds tasks.
4. **`foreshadowing_note` schema mismatch** — read by `buildStorylineAnalysisMetadata()`, rejected by `journal_entry` schema `additionalProperties: false`.
5. **`unlocks_to`/`unlock_condition` overwrite** — lines 6546–6557 discard authored values when a node has choices.
6. **`questRecord()` omits goal/approaches** — goal/approaches only reach runtime through storyline `quest_nodes`; any consumer reading `dc_canonical_quests.objectives_schema`/`story_impact` loses them.
7. **Hardcoded JS lists** — `visibilityChoices`, trigger/effect selects, status options duplicate schema/PHP/catalog and already drift (e.g. composite present in PHP registry, absent in schema enum and `TARGET_FIELDS`).
8. **`composite` excluded in four places** — schema `objective.type` enum, `TARGET_FIELDS`, `rowErrors()` allowed list, `flow_objective_actions` anchor map (decision 1).
9. **Task/item `quest_id`/`scene_id` coupling** — scene `quest_ids` derived from item specs with `quest_id` + `scene_id` (`buildTemplateDefinitionFromDraftPayload`) means renaming a task desynchronizes item-derived scene links.
10. **Stage score vs publishability** — the recorded Rocks snapshot had completed authoring stages but failed publication. Reuse scoped findings without conflating task playability, district receipts, and storyline readiness.
11. **No canonical row for Rocks at the time of the trace** — use a Rocks-shaped isolated first-publication fixture in Q0 rather than publishing the live draft to discover pipeline failures.

## Appendix B — Q19 retirement inventory and snapshot compatibility

Completed 2026-12-18 under the Board-revised Q19 scope (rollback
functionality/rehearsal explicitly deferred). The inventory below records each
retired quest-subsystem path, the gate that removed it, its active replacement,
and the evidence that no competing active writer remains. Deliberate read-only
legacy fallbacks are marked and listed in the handoff caveat.

| Retired path | Kind | Gate / removal mechanism | Active replacement | Evidence no competing active path remains |
|---|---|---|---|---|
| Direct read of `config/objective_type_options.json` in `ObjectiveTypeService` | Reader | Q05/Q17: authoring reads now use the canonical catalog; repository grep for `objective_type_options.json` finds no runtime reader/writer | `ObjectiveTypeService::loadObjectiveTypeRegistry()` reads `CanonicalCatalogService` set `objective_types`; missing catalog throws `objective_type_canonical_catalog_missing` | `ObjectiveTypeAuthorityParityTest` (missing-catalog hard fail and captured-pin replay), `ObjectiveTypeConsumerParityTest`; legacy file remains only as an explicit parity fixture |
| Empty-registry fallback in `ObjectiveTypeService` | Reader/helper | Q17: catalog authority only; historical reads require an explicit set version via `CanonicalCatalogService::setVersion()` / `entriesForVersion()` and fail with `canonical_catalog_set_version_missing` | Catalog tables + seed `config/catalog/objective_types.json`; update hook `dungeoncrawler_content_update_10290()` | `CanonicalCatalogServiceTest`, `ObjectiveTypeConsumerParityTest` |
| Live objective-type inference `determineObjectiveType()` | Helper | Q17: no longer an authoring authority; retained only for generated-content compatibility and deterministic fallback | Catalog entries plus pinned source replay via `describeStorylineObjectiveTypeSource()` / `withStorylineObjectiveTypeSource()` | `ObjectiveTypeServiceTest`, `ObjectiveTypeAuthorityParityTest` |
| Legacy quest-model writers of `task.goal_text`, `objective_completion_criteria`, `objective_entries` | Writer | Q06/Q12: removed from authored output; load-time migration `StorylineAuthoringDraftService::migrateQuestModelPayload()` rewrites keys to the unified model, stamps `journal-model-v1`, and rejects conflicting dual shapes | Unified `task.goal`, `task.approaches`, `branch_choices`, `objectives`; builder stages `goal_text` only as row input and emits `task.goal` | `StorylineQuestModelMigrationTest` (fixture migration, idempotency, reserved-id rewrite, conflict rejection), `QuestRocksFlowAcceptanceTest`; schema retains only a compatibility alias for legacy drafts |
| Legacy goal/way read fallbacks (`goal_text`, `ground_text`, `objective_completion_criteria`) | Reader/helper (compatibility) | Read-only compatibility during migration; no active writer remains. Locations include `StorylineAuthoringDraftService`, `StorylineManagerService`, `QuestStructureValidatorService`, `QuestDependencyProjectionService`, `ObjectVersionComparisonService`, and `StorylineDraftIdIntegrityService` | Canonical unified model and immutable `StorylinePublicationStorage` snapshots | Migration idempotency and conflict tests prove migration owns conversion; no active writer of these fields found by call-site review |
| `journal_entries` as authored/edit source | Reader fallback | Q14: read-only migration fallback via `StorylineAuthoringDraftService::migrateChapterScenePayload()`; single publisher `buildChaptersFromDraft()`; validator projection uses explicit chapter/scene rows when present | Explicit `process_flow.chapters` / `process_flow.scenes` | `StorylineChapterSceneMigrationTest` (legacy migration, idempotency, conflict findings); no positional fallback in the publish path |
| Player-choice bridge overwriting authored unlocks | Writer | Q07 complete: authored `unlocks_to` preserved; publish bridge derives runtime shape without replacing authored unlocks | `QuestGoalContract` runtime bridge (retained `goal.goal_text` is intentional published runtime shape, not a retired authoring path) | `QuestGoalBridgeParityTest`, `storyline_quest_goal_bridge_contract_test.js` |
| Gold-text regex extraction during publish | Helper/writer | Q11: removed from the publish path; rewards come from authored `quest_defaults.rewards` (`gold` default `0`, `xp` default `60`); no gold regex remains in quest services | Authored `quest_metadata` / `quest_defaults`; GM-only `gm_notes` column via update `dungeoncrawler_content_update_10292()` | Q11 checklist evidence, `StorylineQuestRecordBuilderTest` (seeded defaults and `quest_metadata_default_used`) |
| Reserved task identifier `available` | Data/ID path | Q12: `migrateReservedTaskIdentifier()` rewrites `available` → `task-available` in task IDs, unlocks, objectives, choices, effects, and item specs; reserved ID seed update `dungeoncrawler_content_update_10291()` | Catalog set `reserved_ids` and scoped task IDs | `StorylineQuestModelMigrationTest::testReservedLegacyTaskIdentifierRewritesEveryReference()` |
| `open_resolution` authoring exposure | Unsupported option | Unexposed from builder task staging; retained only in contract checks | Explicit approaches only | `storyline_quest_model_contract_test.js` asserts absence from builder authoring surface |

### Snapshot compatibility confirmation

`dc_canonical_storyline_versions` snapshots are immutable. The load path
(`StorylinePublicationStorage::load()`, `loadVersion()`,
`loadLatestPublished()`, and `assertValidMetadata()`) validates identity,
metadata, version, and sha256 without rewriting stored `template_data`; legacy
unversioned rows are ignored for latest-version resolution. Recorded runs on
2026-12-18:

- `StorylineQuestModelMigrationTest` — 9 tests / 58 assertions OK.
- `StorylineChapterSceneMigrationTest` — 10 tests / 52 assertions OK.
- `CanonicalCatalogServiceTest` — 7 tests / 58 assertions OK.
- `ObjectiveTypeAuthorityParityTest` — 4 tests / 9 assertions OK.
- `ObjectiveTypeConsumerParityTest` — 3 tests / 54 assertions OK.
- `ObjectiveTypeServiceTest` — 13 tests / 38 assertions OK.
- `ObjectiveContractAuditTest` — 4 tests / 243 assertions OK.
- `QuestGoalBridgeParityTest` — 10 tests / 66 assertions OK.
- `StorylineQuestRecordBuilderTest` — 78 tests / 334 assertions OK.
- `StorylineDraftPatchTest` focused publication receipt/rollback tests — 4
  tests / 34 assertions OK (legacy receipt replay, incomplete-receipt rollback,
  standalone quest publish rollback, real transactional source capture).
- `storyline_quest_model_contract_test.js` — PASS. The sibling
  `storyline_quest_goal_bridge_contract_test.js` retains one pre-existing
  failing assertion (flat objective `task_id` ownership); unrelated to Q19.

Pre-existing snapshot-suite caveat: `StorylinePublicationStorageTest` reports
61 passing of 69 tests with 2 errors and 6 failures, all in dependency-graph
cases that publish unversioned fixtures and expect `loadLatestPublished()` to
resolve them. Those expectations conflict with the deliberate behavior that
`loadLatestPublished()` ignores legacy unversioned rows (introduced in commit
`fa7326f0fa4`). The snapshot load/immutability/versioned-pin tests pass; the
stale dependency fixtures are recorded here as a pre-existing baseline gap and
were not changed under Q19's documentation scope. Likewise, the baseline
failures recorded in the checklist for `QuestStateServiceTest`,
`StorylineQuestLifecycleServiceTest`, `QuestGeneratorServiceTest`, and the
full `StorylineDraftPatchTest` suite predate Q19 and remain outside this gate.

### Q19 handoff

- Scope: retired-path inventory complete; prior publication snapshots/pins
  remain immutable and loadable; rollback rehearsal deferred per the Board's
  2026-12-17 scope revision.
- Deliberate compatibility follow-up (optional, post-migration only): read-only
  legacy fallbacks in `StorylineManagerService`,
  `QuestStructureValidatorService`, `QuestDependencyProjectionService`,
  `ObjectVersionComparisonService`, and `StorylineDraftIdIntegrityService` are
  retained for migration/validation compatibility. They are not competing
  active writers. Remove only if the Board later approves a cleanup pass.
- `QuestGoalContract` / `QuestTrackerService` `goal.goal_text` is the retained
  runtime bridge from Q07, not a retired authoring path.
- Review evidence: this appendix plus
  `docs/QUEST_SUBSYSTEM_DELIVERY_CHECKLIST.md` Q19 row, evidence log, and Q18
  acceptance test.
