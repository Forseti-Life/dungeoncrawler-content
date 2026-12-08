# Actor LangGraph Workflow MVP Plan

## Status

- Planning: complete.
- Framework implementation: 100% (functional bridge, registry, composition,
  checkpointing, and runtime request paths implemented).
- Vex workflow implementation: 100% (observer trigger, stance gate, canonical
  dismissal, verification, and restart reconciliation implemented).
- Focused tests: passing (11 Python workflow tests and 36 PHP actor-runtime
  tests).
- Live rollout gate: passed on rollback campaign 1256. The clone was seeded from
  the existing authored scenario with a canonical dismissible invisibility
  condition, completed exactly three player/Lysa exchanges, dismissed on Vex's
  compatible initiative turn, verified state version `8 -> 9`, removed both the
  condition and persisted hidden placement override, advanced the turn, and
  replayed the reveal event as a no-op. The campaign and temporary artifacts
  were removed after validation. Existing campaign 1247 remains intentionally
  unreconciled.
- Baseline capabilities already present:
  - local LangGraph actor runner and Drush snapshot/action bridge;
  - `drupal-langgraph` process-flow registry, run requests, observability, and
    release lifecycle;
  - canonical actor action availability and `GameCoordinator` execution;
  - actor process-flow state persistence;
  - Vex self-applied, dismissible `invisible` condition and canonical
    `dismiss_spell` action.

This plan extends the existing LangGraph control plane. It does not introduce
a second workflow registry, a second checkpoint system, or a parallel PHP
state-machine evaluator.

## Objective

Build one LangGraph actor-runtime flow that can compose global, ancestry,
class, role, archetype, actor, and campaign-instance behavior. Vex is the
first workflow fixture:

```text
invisible observer
  -> observe completed player/Lysa exchanges
  -> accrue pending reveal intent
  -> evaluate existing stance, aggression, disposition, sensory, and turn context
  -> execute dismiss_spell(invisibility)
  -> commit revealed state
  -> resume normal actor behavior
```

Exploration events produce and update pending intent. Encounter initiative
turns arbitrate whether that intent executes now, waits, or is cancelled.

## Non-goals

- Replacing `ActorProcessFlowInterface` during the MVP.
- Replacing `GameCoordinatorService` or actor action authorities.
- Allowing LangGraph to write HP, conditions, placement, inventory, or chat
  directly.
- Making prompt prose the source of reveal or condition changes.
- Adding another process-flow or workflow registry.
- Rebuilding stance, aggression, disposition, or sneak behavior in LangGraph.

## Existing authority and integration points

The implementation uses:

- `drupal_langgraph.process_flow_registry` for flow identity, metadata,
  versions, validation, visualization, run, observe, and release state.
- `scripts/langgraph-actor-harness-run.py` for the local LangGraph graph.
- `dc:actor-harness-snapshot` to load canonical actor/runtime context.
- `dc:actor-harness-action` to submit intents to the canonical runtime adapter.
- `ProcessFlowStateStoreService` / `dc_process_flow_state` for durable actor
  workflow state.
- `ControlPlaneArtifactService` and the canonical
  `copilot-hq/scripts/process-langgraph-runtime-requests.py` worker for queued
  runtime requests. The DungeonCrawler script path is only a forwarding
  adapter and contains no executor logic.
- `ActorActionAvailabilityService` and `ActorDecisionValidatorService` for
  legal actions and decision validation.
- the existing stance, aggression, disposition, sensory, stealth/invisibility,
  condition, and initiative systems as authoritative graph inputs.

## Target graph

Extend the current actor graph:

```text
bootstrap
  -> snapshot
  -> resolve_actor_workflows
  -> evaluate_triggers
  -> evaluate_stance_gate
  -> decide
  -> validate_decision
  -> execute_action
  -> verify_authoritative_result
  -> commit_workflow_transition
  -> assess
```

No node mutates DungeonCrawler state outside the canonical Drush/action
bridge. Nodes may read authoritative snapshots, evaluate graph state, and
propose one canonical action intent.

## Graph state

Extend the existing `HarnessState` with:

```text
campaign_id
actor_id
character_id
room_id
phase
workflow_id
workflow_version
workflow_bindings
workflow_current_state
workflow_variables
trigger_counts
pending_intent
pending_intent_reason
last_event_cursor
stance_summary
aggression_summary
disposition_summary
sensory_summary
condition_summary
available_actions
action_contract
decision
last_action_result
verified_transition
thread_id
checkpoint_id
```

The thread ID is stable:

```text
campaign_id + actor_ref + workflow_id
```

## Process-flow registry model

Register reusable child/subgraphs in the existing LangGraph registry:

```text
actor_runtime_flow
global_actor_guards
ancestry_fiend_workflows
role_observer_workflows
actor_vex_cloaked_observer
```

Bindings use registry flow metadata:

```text
scope: global | ancestry | class | role | archetype | actor | instance
scope_id
flow_id
flow_version
phase: exploration | encounter | chat | any
priority
exclusive_group
integration_mode: guard | contribution | replacement | sequence
parameters
enabled
```

Composition order:

```text
global guards
  -> ancestry nodes
  -> class / role nodes
  -> archetype nodes
  -> actor-specific nodes
  -> campaign-instance parameter overrides
```

Existing PHP process flows become deterministic nodes/adapters during
cutover. They must not continue making independent production decisions in
parallel with LangGraph.

## Vex workflow definition

```text
flow: actor.vex.cloaked_observer
entry: observing_invisible

observing_invisible
  - on completed player/Lysa exchange:
      increment completed_exchanges
  - if completed_exchanges >= threshold:
      state -> pending_reveal

pending_reveal
  - evaluate on Vex's initiative turn
  - read stance, aggression, disposition, sensory, and condition context
  - if reveal is compatible:
      intent: dismiss_spell(invisibility)
      state -> reveal_requested
  - otherwise:
      persist defer reason and remain pending_reveal

reveal_requested
  - after successful canonical action receipt:
      verify invisible condition absent
      emit actor_revealed
      state -> revealed
  - after failure:
      state -> pending_reveal

revealed
  - normal chat / encounter actor selection resumes
  - next eligible evaluation may produce normal dialogue or action
```

Default threshold: 3 completed player/Lysa exchanges. A completed exchange is
one eligible player message to Lysa plus the resulting Lysa response.

## Exploration and encounter responsibilities

### Exploration / room context

Exploration is an event-ingestion and intent-staging phase:

- observe eligible room chat and sensory audience events;
- count completed player/Lysa exchanges;
- keep Vex silent while `invisible` is active;
- write `pending_reveal` when the threshold is reached;
- do not bypass action or turn authority.

### Encounter / initiative turn

The initiative turn is the execution gate:

- LangGraph resumes Vex’s graph from persisted state;
- reads the existing stance, aggression, disposition, sensory, condition, and
  action-availability context;
- decides whether `dismiss_spell` executes now or is deferred;
- submits the canonical action intent;
- verifies the condition removal from the authoritative post-action snapshot;
- commits `revealed` only after verification.

LangGraph owns transition orchestration. The stance/attitude/sneak system owns
behavioral suitability and may cause a reveal candidate to wait.

## Persistence and checkpoints

Use the existing `dc_process_flow_state` path for latest actor workflow
business state. Add a native local LangGraph checkpointer for resumable graph
execution; the existing artifact replay path remains the control-plane audit
surface.

The state transition commit occurs only after:

1. action validation succeeds;
2. `GameCoordinator` reports success;
3. state version advances;
4. the expected condition/actor mutation is verified.

Every transition records:

```text
flow_id and version
actor_ref
campaign_id
event_cursor
from_state / to_state
trigger
stance snapshot
decision id
action receipt
verification result
```

## Runtime request integration

Extend the canonical `copilot-hq` worker with an actor-runtime executor.
Runtime events write a request through the existing control-plane artifact
service:

```text
flow_id: actor_runtime_flow
actor_id
campaign_id
room_id
event_cursor
event_type
parameters
```

The worker launches the local actor LangGraph graph and records status,
trace, result, and failure artifacts through the existing request lifecycle.

## Cutover from existing process flows

### Stage A: adapter

Keep existing PHP process flows available, but expose them to LangGraph as
deterministic candidate nodes. No production lane may run both the PHP
planner and LangGraph planner for the same decision.

### Stage B: Vex vertical slice

Vex uses only LangGraph for:

- exchange counting;
- reveal threshold;
- stance gate;
- dismiss intent;
- verified state transition.

### Stage C: NPC integration

Route:

- room-chat NPC evaluation;
- encounter NPC autoplay;
- player automation;
- GM actor automation;

through the same actor-runtime graph, with mode-specific subgraphs.

### Stage D: retire parallel selection

Once parity gates pass, remove direct production use of
`ActorProcessFlowPlanner` for decision selection. Its existing flows remain
available as graph nodes/adapters until migrated.

## Testable gates

### Gate 0 — Baseline and bridge

Pass when:

- [x] `dc:actor-harness-snapshot` works for PC and NPC actor IDs.
- [x] `dc:actor-harness-action` accepts a canonical `dismiss_spell` payload.
- [x] the runner receives actor, room, phase, conditions, visible entities,
      sensory context, stance, action availability, and state version.
- [x] no LangGraph node writes DungeonCrawler state directly.

### Gate 1 — Registry and graph validation

Pass when:

- [x] `actor_runtime_flow`, global guard, observer-role, and Vex actor flows
      exist in `drupal_langgraph.process_flow_registry`.
- [x] every flow passes the existing LangGraph console structure validation.
- [x] graph IDs, versions, entry points, transitions, and tools are stable.
- [x] unsupported tools/actions fail validation before runtime.

### Gate 2 — Layer composition

Pass when:

- [x] Vex resolves global, role, actor, and optional higher-scope bindings in a
      deterministic order.
- [x] the compiled trace shows exactly which binding supplied each guard,
      trigger, and transition.
- [x] conflicting replacements fail with one explicit error.
- [x] contribution/sequence bindings preserve lower-layer behavior.

### Gate 3 — Checkpoint and replay

Pass when:

- [x] durable `dc_process_flow_state` checkpoints protect action submission
      and reconcile an authoritative result after worker restart.
- [x] the same event cursor cannot increment Vex's exchange count twice.
- [x] replay after a successful dismissal does not submit another dismissal.
- [x] a failed action remains in `pending_reveal` with a durable failure reason.

Post-MVP hardening: add an optional native LangGraph checkpointer for
node-by-node replay in addition to the authoritative business checkpoint.

### Gate 4 — Exploration observation

Pass when:

- [x] Vex cannot answer while invisible, including direct address.
- [x] Vex hears only exchanges inside sensory scope.
- [x] one completed player/Lysa exchange increments once.
- [x] incomplete, GM-only, out-of-scope, or unrelated NPC exchanges do not
      increment.
- [x] three completed exchanges produce exactly one pending reveal intent.

### Gate 5 — Encounter stance arbitration

Pass when:

- [x] the reveal candidate is evaluated on Vex's initiative turn.
- [x] stance/aggression/disposition are loaded from the existing authorities.
- [x] compatible stance executes or authorizes `dismiss_spell`.
- [x] incompatible/cautious stance defers with a persisted reason.
- [x] LangGraph never invents its own stance or replaces the sneak system.

### Gate 6 — Canonical execution

Pass when:

- [x] `dismiss_spell` is the only action submitted for the reveal transition.
- [x] action availability and decision validation accept the action.
- [x] the action removes Vex's exact self-applied invisibility condition.
- [x] the graph verifies condition absence from the authoritative post-action
      snapshot before committing `revealed`.
- [x] action failure leaves Vex invisible and uncommitted.

### Gate 7 — Post-reveal behavior

Pass when:

- [x] Vex is not allowed to speak in the same graph turn as the dismissal.
- [x] a later eligible evaluation permits normal chat/action selection.
- [x] sensory range still governs whether Vex can hear/respond.
- [x] no `hidden` placement override reappears on reload/projection.

### Gate 8 — Runtime integration

Pass when:

- [x] room chat and encounter events enqueue actor-runtime requests through
      the existing control-plane worker.
- [x] request, accepted, running, completed, and failed states are observable.
- [x] trace output links trigger event, graph state, decision ID, action
      receipt, and verified mutation.
- [x] worker restart/retry is idempotent.

### Gate 9 — Parity and rollback

Pass when:

- [x] existing actors with no workflow binding behave unchanged.
- [ ] fighter/commoner/player process-flow fixtures still produce equivalent
      decisions through the LangGraph adapter.
- [x] Vex full integration passes on a rollback campaign.
- [ ] LangGraph failure leaves the actor in the prior authoritative state and
      falls back only to explicitly configured policy, never prompt prose.

## MVP definition of done

The MVP is complete only when:

- Vex's reveal sequence is a registered, versioned LangGraph flow;
- the flow is composed from shared visibility/observer behavior plus
  actor-specific Vex behavior;
- exploration supplies the trigger state;
- encounter initiative evaluates the existing stance/sneak context;
- LangGraph submits one canonical `dismiss_spell` action;
- verified success commits `revealed`;
- a later turn/chat evaluation can allow normal Vex participation;
- replay, retry, failure, visibility, and sensory behavior are covered;
- no parallel PHP workflow evaluator owns the same decision;
- the full transition is observable in the existing LangGraph console and
  control-plane artifacts.
