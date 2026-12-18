# GM Agent LangGraph Rollout Plan

**Status:** Proposed for implementation  
**Goal:** One shared LangGraph control plane for all GM agents, with
agent-specific subgraphs and zero competing execution paths.

## 1) GM agent inventory to include

### A. Top-level GM harness agents

1. `editor_gm`
   - Service: `EditorGmHarnessService`
   - Agent id: `editor_gm`
   - Scope: draft/suite/definition authoring flows

2. `runtime_gm_actor`
   - Service: `GmActorHarnessService`
   - Agent id: `runtime_gm_actor`
   - Scope: live campaign room-turn orchestration

3. `foundry_gm`
   - Service: `FoundryGmHarness`
   - Agent id: `foundry_gm`
   - Scope: Foundry operation selection/execution with strict tool contracts

### B. Editor GM surfaces (must be represented as distinct subgraphs)

1. `storyline_builder` (`StorylineBuilderGmSurface`)
2. `dungeon_editor` (`DungeonEditorGmSurface`)
3. `room_editor` (`RoomEditorGmSurface`)
4. `character_creation` (`CharacterCreationGmSurface`)
5. `definition_editor` (`DefinitionEditorGmSurface`)
6. `editor_suite` (`EditorSuiteGmSurface`)

## 2) Shared graph contract (all GM agents)

All GM harnesses execute through one shared graph runtime:

1. `ingest_request`
2. `resolve_agent_surface`
3. `load_grounded_context`
4. `parse_intent`
5. `contract_gate` (schema/permissions/required args)
6. `build_execution_plan` (deterministic-first)
7. `execute_step`
8. `validate_outcome`
9. `remediate_or_clarify`
10. `finalize_response`

Hard rule: no bypass path around this graph for supported GM requests.

## 3) Agent-specific process flows (subgraphs)

### `editor_gm::storyline_builder`

Flow:
1. Load draft + validation snapshot.
2. Route to status/plan/apply/publish family.
3. If mutation, compile draft ops/work batches.
4. Apply revision-safe operations.
5. Re-validate quest/objective/item/scene/placement dependencies.
6. Auto-loop remediation for fixable findings.
7. Return plain-language status + next actionable step.

Required invariants:
- Actor attachment may be deferred (warning path), not hard-blocking by default.
- Item/task/objective/location dependency chain is strict.
- User-facing output uses labels, not raw IDs.

### `editor_gm::dungeon_editor`

Flow:
1. Load dungeon draft and readiness/validation state.
2. Plan dungeon command batches (district layout, links, transitions).
3. Preview command plan and risk findings.
4. Apply commands through editor authority.
5. Validate topology/publication readiness.
6. Loop to resolve blocking findings, then publish when requested.

### `editor_gm::room_editor`

Flow:
1. Load room draft + placement context.
2. Plan room commands (geometry/object/ports/terrain edits).
3. Preview/apply commands.
4. Validate draft (editing/preview/publication profile).
5. Loop remediation until blocking issues clear.
6. Publish when requested.

### `editor_gm::character_creation`

Flow:
1. Load character draft + progression state.
2. Plan/apply draft updates.
3. Validate step contracts.
4. Process progression actions (level-up starts/updates).
5. Return clear next-step guidance.

### `editor_gm::definition_editor`

Flow:
1. Load canonical definition scope.
2. Validate schema and contracts.
3. Plan patch/update/create.
4. Apply definition change.
5. Re-validate and summarize compatibility impact.

### `editor_gm::editor_suite`

Flow:
1. Build org-wide editor summary context.
2. List attention items/recent drafts.
3. Route user to correct editor surface.
4. Never mutate directly (read/routing only).

### `runtime_gm_actor`

Flow:
1. Prepare room turn context.
2. Classify intent and route family.
3. Deterministic short-path when available.
4. If needed, run guarded model invocation + reality check.
5. Execute validated state mutations/tools.
6. Finalize turn transcript + side effects.

### `foundry_gm`

Flow:
1. Parse request into one explicit tool call.
2. Enforce schema + bounded parameters.
3. Execute exactly supported operation(s).
4. Return concise confirmation and constraints.

## 4) LangGraph state model (minimum)

Common state fields:
- `agent_id`, `surface_id`, `request_id`, `profile`
- `intent`, `tool_context`, `grounded_snapshot`
- `execution_plan`, `current_step`, `step_results`
- `validation_findings`, `blocking_findings`, `warning_findings`
- `remediation_attempts`, `approval_required`, `approved`
- `response_payload`, `plain_language_summary`

Storyline extension fields:
- `draft_id`, `revision`, `quest_graph`, `placement_graph`
- `dependency_violations`, `autofix_batches`

## 5) Rollout phases

### Phase 1: Shared engine extraction
- Extract graph runtime wrapper into shared GM orchestration service.
- Route existing harness calls through graph entry node.
- Preserve current tool contracts.

### Phase 2: Editor surfaces onboarding
- Add subgraphs for all 6 editor surfaces.
- Keep each surface authority unchanged; only orchestration path changes.
- Add parity tests to prove no tool capability regression.

### Phase 3: Runtime and Foundry onboarding
- Add `runtime_gm_actor` and `foundry_gm` subgraphs.
- Preserve deterministic-first and safety gates.

### Phase 4: Hard default and old-path removal
- Make graph orchestration the only active path.
- Remove duplicate orchestration branches in harness services.

## 6) Acceptance criteria

1. Every GM request enters exactly one shared graph path.
2. All six editor surfaces execute through dedicated subgraphs.
3. Runtime GM turn flow remains deterministic-first with existing safeguards.
4. Foundry GM keeps strict one-tool bounded operation behavior.
5. Storyline remediation can clear fixable findings without exposing IDs.
6. User responses stay plain-language and actionable.

