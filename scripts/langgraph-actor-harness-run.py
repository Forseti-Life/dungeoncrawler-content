#!/usr/bin/env python3
from __future__ import annotations

import argparse
import json
import os
import random
import subprocess
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, TypedDict

from langgraph.graph import END, START, StateGraph
from langgraph_actor_harness.scripted_sequence import load_scripted_testing_steps
from langgraph_actor_harness.island_scenario import QUEST_TEMPLATE as ISLAND_QUEST_TEMPLATE, run_island_scenario
from langgraph_actor_harness.security_boundary import (
    ALLOWED_ACTOR_RUNTIME_ENV_VARS,
    FORBIDDEN_ACTOR_RUNTIME_ENV_VARS,
    build_actor_runtime_env as build_actor_runtime_env_impl,
    enforce_actor_runtime_secret_boundary as enforce_actor_runtime_secret_boundary_impl,
)


REPO_ROOT = Path(__file__).resolve().parent.parent
ISSUE_LOG_DIR = REPO_ROOT / "tmp" / "langgraph-actor-harness" / "issues"
TRACE_LOG_DIR = REPO_ROOT / "tmp" / "langgraph-actor-harness" / "traces"

class HarnessState(TypedDict, total=False):
    flow_id: str
    campaign_id: int
    campaign_name: str
    owner_uid: int
    character_name: str
    character_id: int
    actor_id: str
    room_id: str
    started_quest_id: str
    turn_count: int
    max_turns: int
    snapshot: dict[str, Any]
    canonical_context: dict[str, Any]
    decision: dict[str, Any]
    last_result: dict[str, Any]
    run_status: str
    stop_reason: str
    correlation_id: str
    issue_key: str
    default_storyline_seed_checks: int
    gm_clue_requested: bool
    scriptedtesting_enabled: bool
    scriptedtesting_complete: bool
    scripted_step_index: int
    scripted_pending_step_id: str
    module_release_id: str
    phase: str
    workflow_id: str
    workflow_version: str
    workflow_bindings: list[dict[str, Any]]
    workflow_current_state: str
    workflow_variables: dict[str, Any]
    workflow_transition: dict[str, Any]
    pending_intent: dict[str, Any]
    pending_intent_reason: str
    last_event_cursor: int
    processed_event_ids: list[str]
    event_type: str
    event_parameters: dict[str, Any]
    runtime_event_cursor: int
    stance_summary: dict[str, Any]
    aggression_summary: dict[str, Any]
    disposition_summary: dict[str, Any]
    sensory_summary: dict[str, Any]
    condition_summary: dict[str, Any]
    verified_transition: dict[str, Any]
    workflow_state_before: str
    workflow_reconciled_this_run: bool
    workflow_new_trigger_accepted: bool


ACTION_PARAM_REQUIREMENTS: dict[str, tuple[str, ...]] = {
    "dismiss_spell": ("spell_id",),
    "transition": ("target_room_id",),
}
DEFAULT_STORYLINE_QUEST_ID = "automation_default_storyline"
DEFAULT_STORYLINE_OBJECTIVE_ID = "talk_to_eldric_for_storyline"
VEX_WORKFLOW_ID = "actor_vex_cloaked_observer"
VEX_WORKFLOW_VERSION = "1.0.0"
VEX_ACTOR_ID = "northpole_invisible_imp"
VEX_PARTNER_ID = "northpole_snow_elf_north"
SCRIPTED_TARGET_QUEST_TEMPLATES: tuple[str, ...] = (
    "tavern_storyline_leads",
    "gather_wine",
    "gather_torch_components",
    "collect_spellbooks",
    "follow_the_whispers",
    "recover_blackmail_ledger",
    "stabilize_arcane_resonance",
)
SCRIPTED_TESTING_STEPS: tuple[dict[str, Any], ...] = load_scripted_testing_steps(REPO_ROOT)


def is_non_empty_string(value: Any) -> bool:
    return isinstance(value, str) and value.strip() != ""


def to_int_or_default(value: Any, default: int = 0) -> int:
    if value is None or isinstance(value, bool):
        return default
    try:
        return int(value)
    except (TypeError, ValueError):
        return default


def summarize_available_action_contract(snapshot: dict[str, Any]) -> list[dict[str, Any]]:
    contract = extract_action_contract(snapshot)
    actions = contract.get("actions")
    if not isinstance(actions, list):
        return []

    summarized: list[dict[str, Any]] = []
    for action in actions:
        if not isinstance(action, dict) or not bool(action.get("available")):
            continue
        summarized.append(
            {
                "id": normalize_action_id(action.get("id")),
                "targeting": str(action.get("targeting") or "").strip(),
                "requires_turn": bool(action.get("requires_turn")),
            }
        )
    return [item for item in summarized if item["id"] != ""]


def summarize_visible_npcs(snapshot: dict[str, Any]) -> list[dict[str, str]]:
    visible_npcs = snapshot.get("visible_npcs")
    if not isinstance(visible_npcs, list):
        return []

    summarized: list[dict[str, str]] = []
    for npc in visible_npcs[:8]:
        if not isinstance(npc, dict):
            continue
        metadata = npc.get("state", {}).get("metadata", {}) if isinstance(npc.get("state"), dict) else {}
        summarized.append(
            {
                "id": str(npc.get("entity_instance_id") or npc.get("instance_id") or "").strip(),
                "name": str(metadata.get("display_name") or metadata.get("name") or "").strip(),
                "role": str(metadata.get("role") or "").strip(),
            }
        )
    return [npc for npc in summarized if npc["id"] != "" or npc["name"] != ""]


def summarize_connected_rooms(snapshot: dict[str, Any]) -> list[dict[str, str]]:
    connected_rooms = snapshot.get("connected_rooms")
    if not isinstance(connected_rooms, list):
        return []

    summarized: list[dict[str, str]] = []
    for room in connected_rooms[:8]:
        if not isinstance(room, dict):
            continue
        summarized.append(
            {
                "room_id": str(room.get("room_id") or "").strip(),
                "name": str(room.get("name") or "").strip(),
            }
        )
    return [room for room in summarized if room["room_id"] != ""]


def summarize_active_objective(snapshot: dict[str, Any]) -> dict[str, Any]:
    current = select_current_objective(snapshot)
    if not isinstance(current, dict):
        return {}
    objective = current.get("objective")
    if not isinstance(objective, dict):
        return {}
    return {
        "quest_id": str(current.get("quest_id") or "").strip(),
        "quest_name": str(current.get("quest_name") or "").strip(),
        "source_template_id": str(current.get("source_template_id") or "").strip(),
        "storyline_id": str(current.get("storyline_id") or "").strip(),
        "current_phase": to_int_or_default(current.get("current_phase")),
        "objective_id": str(objective.get("objective_id") or "").strip(),
        "type": str(objective.get("type") or "").strip(),
        "objective_action": str(objective.get("type") or "").strip(),
        "description": str(objective.get("description") or "").strip(),
        "next_step": str(objective.get("next_step") or "").strip(),
        "target": str(objective.get("target") or "").strip(),
        "location_id": str(objective.get("location_id") or "").strip(),
        "target_entity_instance_id": str(objective.get("target_entity_instance_id") or "").strip(),
        "target_display_name": str(objective.get("target_display_name") or "").strip(),
    }


def summarize_current_objective_list(value: Any) -> list[dict[str, Any]]:
    if isinstance(value, str):
        try:
            value = json.loads(value)
        except json.JSONDecodeError:
            return []
    if isinstance(value, dict):
        value = [value]
    if not isinstance(value, list):
        return []

    summarized: list[dict[str, Any]] = []
    for item in value:
        if not isinstance(item, dict):
            continue
        nested = item.get("objectives")
        if isinstance(nested, list):
            for objective in nested:
                if isinstance(objective, dict) and not bool(objective.get("completed")):
                    summarized.append(
                        {
                            "objective_id": str(objective.get("objective_id") or "").strip(),
                            "type": str(objective.get("type") or "").strip(),
                            "objective_action": str(objective.get("type") or "").strip(),
                            "description": str(objective.get("description") or "").strip(),
                            "next_step": str(objective.get("next_step") or "").strip(),
                            "target": str(objective.get("target") or "").strip(),
                            "location_id": str(objective.get("location_id") or "").strip(),
                            "target_entity_instance_id": str(objective.get("target_entity_instance_id") or "").strip(),
                            "target_display_name": str(objective.get("target_display_name") or "").strip(),
                        }
                    )
            continue
        if not bool(item.get("completed")):
            summarized.append(
                {
                    "objective_id": str(item.get("objective_id") or "").strip(),
                    "type": str(item.get("type") or "").strip(),
                    "objective_action": str(item.get("type") or "").strip(),
                    "description": str(item.get("description") or "").strip(),
                    "next_step": str(item.get("next_step") or "").strip(),
                    "target": str(item.get("target") or "").strip(),
                    "location_id": str(item.get("location_id") or "").strip(),
                    "target_entity_instance_id": str(item.get("target_entity_instance_id") or "").strip(),
                    "target_display_name": str(item.get("target_display_name") or "").strip(),
                }
            )
    return [item for item in summarized if item["objective_id"] != "" or item["description"] != ""]


def summarize_quest_context(snapshot: dict[str, Any]) -> list[dict[str, Any]]:
    quest_context = snapshot.get("quest_context")
    if not isinstance(quest_context, list):
        quest_context = snapshot.get("active_quests")
    if not isinstance(quest_context, list):
        return []

    summarized: list[dict[str, Any]] = []
    for quest in quest_context:
        if not isinstance(quest, dict):
            continue
        current_objectives = summarize_current_objective_list(quest.get("current_objectives"))
        if not current_objectives:
            current_objectives = summarize_current_objective_list(quest.get("objective_states"))
        if not current_objectives:
            current_objectives = summarize_current_objective_list(quest.get("generated_objectives"))
        summarized.append(
            {
                "quest_id": str(quest.get("quest_id") or "").strip(),
                "quest_name": str(quest.get("quest_name") or "").strip(),
                "source_template_id": str(quest.get("source_template_id") or "").strip(),
                "storyline_id": str(quest.get("storyline_id") or "").strip(),
                "status": str(quest.get("status") or "").strip(),
                "current_phase": to_int_or_default(quest.get("current_phase")),
                "location_id": str(quest.get("location_id") or "").strip(),
                "current_objectives": current_objectives,
            }
        )
    return [quest for quest in summarized if quest["quest_id"] != ""]


def summarize_storyline_context(snapshot: dict[str, Any]) -> list[dict[str, Any]]:
    storyline_context = snapshot.get("storyline_context")
    if not isinstance(storyline_context, list):
        storyline_context = snapshot.get("storylines")
    if not isinstance(storyline_context, list):
        return []

    summarized: list[dict[str, Any]] = []
    for storyline in storyline_context:
        if not isinstance(storyline, dict):
            continue
        summarized.append(
            {
                "storyline_id": str(storyline.get("storyline_id") or storyline.get("template_id") or "").strip(),
                "template_id": str(storyline.get("template_id") or "").strip(),
                "name": str(storyline.get("name") or "").strip(),
                "status": str(storyline.get("status") or "").strip(),
                "current_phase": to_int_or_default(storyline.get("current_phase")),
            }
        )
    return [storyline for storyline in summarized if storyline["storyline_id"] != ""]


def summarize_last_result_for_decider(last_result: Any) -> dict[str, Any]:
    if not isinstance(last_result, dict):
        return {}
    summary: dict[str, Any] = {}
    for key in ("success", "error", "status", "reason", "action", "phase"):
        if key in last_result:
            summary[key] = last_result[key]
    return summary


def truncate_text(value: Any, max_len: int = 220) -> str:
    text = str(value or "").strip()
    if len(text) <= max_len:
        return text
    return text[: max_len - 3] + "..."


def compact_quest_context_for_decider(quest_context: list[dict[str, Any]]) -> list[dict[str, Any]]:
    compacted: list[dict[str, Any]] = []
    for quest in quest_context[:4]:
        if not isinstance(quest, dict):
            continue
        objectives = quest.get("current_objectives")
        compact_objectives: list[dict[str, Any]] = []
        if isinstance(objectives, list):
            for objective in objectives[:2]:
                if not isinstance(objective, dict):
                    continue
                compact_objectives.append(
                    {
                        "objective_id": str(objective.get("objective_id") or "").strip(),
                        "objective_action": str(objective.get("objective_action") or objective.get("type") or "").strip(),
                        "next_step": truncate_text(objective.get("next_step") or objective.get("description") or "", 180),
                        "target": str(objective.get("target_entity_instance_id") or objective.get("target") or "").strip(),
                        "location_id": str(objective.get("location_id") or "").strip(),
                    }
                )
        compacted.append(
            {
                "quest_id": str(quest.get("quest_id") or "").strip(),
                "quest_name": truncate_text(quest.get("quest_name"), 120),
                "status": str(quest.get("status") or "").strip(),
                "current_phase": to_int_or_default(quest.get("current_phase")),
                "location_id": str(quest.get("location_id") or "").strip(),
                "current_objectives": compact_objectives,
            }
        )
    return compacted


def compact_storyline_context_for_decider(storyline_context: list[dict[str, Any]]) -> list[dict[str, Any]]:
    compacted: list[dict[str, Any]] = []
    for storyline in storyline_context[:4]:
        if not isinstance(storyline, dict):
            continue
        compacted.append(
            {
                "storyline_id": str(storyline.get("storyline_id") or "").strip(),
                "name": truncate_text(storyline.get("name"), 120),
                "status": str(storyline.get("status") or "").strip(),
                "current_phase": to_int_or_default(storyline.get("current_phase")),
            }
        )
    return compacted


def actor_talked_to_other_actor(last_result: Any) -> bool:
    if not isinstance(last_result, dict):
        return False
    events = last_result.get("events")
    if not isinstance(events, list):
        return False
    for event in events:
        if not isinstance(event, dict):
            continue
        if str(event.get("type") or "").strip().lower() != "talk":
            continue
        actor = str(event.get("actor") or "").strip()
        target = str(event.get("target") or "").strip()
        if target != "" and target != actor:
            return True
    return False


def normalize_entity_ref_content_id(entity_ref: Any) -> str:
    if isinstance(entity_ref, dict):
        return normalize_action_id(entity_ref.get("content_id"))
    if isinstance(entity_ref, str):
        candidate = entity_ref.strip()
        if candidate.startswith("{") and candidate.endswith("}"):
            try:
                parsed = json.loads(candidate)
            except json.JSONDecodeError:
                parsed = None
            if isinstance(parsed, dict):
                return normalize_action_id(parsed.get("content_id"))
        return normalize_action_id(candidate)
    return ""


def resolve_visible_eldric(snapshot: dict[str, Any]) -> dict[str, Any] | None:
    visible_npcs = snapshot.get("visible_npcs")
    if not isinstance(visible_npcs, list):
        return None

    for npc in visible_npcs:
        if not isinstance(npc, dict):
            continue
        metadata = npc.get("state", {}).get("metadata", {}) if isinstance(npc.get("state"), dict) else {}
        display_name = normalize_action_id(metadata.get("display_name") or metadata.get("name"))
        content_id = normalize_entity_ref_content_id(npc.get("entity_ref"))
        entity_instance_id = str(npc.get("entity_instance_id") or npc.get("instance_id") or "").strip()
        if content_id == "tavern_keeper" or display_name == "eldric":
            return {
                "entity_instance_id": entity_instance_id,
                "display_name": str(metadata.get("display_name") or metadata.get("name") or "Eldric").strip() or "Eldric",
            }
    return None


def create_tool_decision(tool_name: str, tool_payload: dict[str, Any], reason: str) -> dict[str, Any]:
    return {
        "decision_type": "tool",
        "tool_name": normalize_action_id(tool_name),
        "tool_payload": tool_payload,
        "reason": str(reason or "").strip(),
    }


def create_stop_decision(reason: str) -> dict[str, Any]:
    return {
        "decision_type": "stop",
        "reason": str(reason or "").strip(),
    }


def stamp_decision_metadata(state: HarnessState, decision: dict[str, Any]) -> dict[str, Any]:
    stamped = dict(decision)
    context = state.get("canonical_context")
    context_id = ""
    if isinstance(context, dict):
        context_id = str(context.get("context_id") or "").strip()
    if context_id != "":
        stamped["context_id"] = context_id

    runtime_state_version = int(((state.get("snapshot") or {}).get("state_version")) or 0)
    if runtime_state_version > 0:
        stamped["runtime_state_version"] = runtime_state_version

    if str(stamped.get("decision_id") or "").strip() == "":
        correlation_id = str(state.get("correlation_id") or "run").strip() or "run"
        tool_part = normalize_action_id(stamped.get("tool_name") or stamped.get("decision_type") or "decision")
        stamped["decision_id"] = f"{correlation_id}:turn-{int(state.get('turn_count', 0)) + 1}:{tool_part}"
    return stamped


def build_non_stop_fallback_decision(state: HarnessState, snapshot: dict[str, Any], reason: str) -> dict[str, Any]:
    available_actions = extract_available_actions(snapshot)
    actor_id = str(state.get("actor_id") or "").strip()

    # Prefer safe progression/turn-closure actions. Keep talk as last resort.
    if "end_turn" in available_actions:
        return create_tool_decision(
            "end_turn",
            {
                "type": "end_turn",
                "actor": actor_id,
                "params": {"reason": f"fallback_after:{reason}"},
            },
            f"fallback_after:{reason}",
        )
    if "search" in available_actions:
        return create_tool_decision(
            "search",
            {
                "type": "search",
                "actor": actor_id,
                "params": {},
            },
            f"fallback_after:{reason}",
        )
    if "interact" in available_actions:
        return create_tool_decision(
            "interact",
            {
                "type": "interact",
                "actor": actor_id,
                "params": {},
            },
            f"fallback_after:{reason}",
        )
    if "delay" in available_actions:
        return create_tool_decision(
            "delay",
            {
                "type": "delay",
                "actor": actor_id,
                "params": {},
            },
            f"fallback_after:{reason}",
        )
    if "choose_not_to_act" in available_actions:
        return create_tool_decision(
            "choose_not_to_act",
            {
                "type": "choose_not_to_act",
                "actor": actor_id,
                "params": {"reason": f"fallback_after:{reason}"},
            },
            f"fallback_after:{reason}",
        )
    if "talk" in available_actions:
        return create_tool_decision(
            "talk",
            {
                "type": "talk",
                "actor": actor_id,
                "params": {"message": "I need a concrete next actionable step right now."},
            },
            f"fallback_after:{reason}",
        )
    if "transition" in available_actions:
        connected_rooms = snapshot.get("connected_rooms")
        if isinstance(connected_rooms, list) and connected_rooms:
            first = connected_rooms[0]
            if isinstance(first, dict):
                target_room_id = str(first.get("room_id") or "").strip()
                if target_room_id != "":
                    return create_tool_decision(
                        "transition",
                        {
                            "type": "transition",
                            "actor": actor_id,
                            "params": {"target_room_id": target_room_id},
                        },
                        f"fallback_after:{reason}",
                    )

    # If no gameplay action is available, keep a tool decision with end_turn-
    # shaped payload so contract validation surfaces the exact capability gap.
    return create_tool_decision(
        "end_turn",
        {
            "type": "end_turn",
            "actor": actor_id,
            "params": {"reason": f"fallback_after:{reason}"},
        },
        f"fallback_after:{reason}",
    )


def build_active_objective_interact_decision(state: HarnessState, current_objective: dict[str, Any] | None) -> dict[str, Any] | None:
    if not isinstance(current_objective, dict):
        return None
    objective = current_objective.get("objective")
    if not isinstance(objective, dict):
        return None

    objective_action = normalize_action_id(objective.get("type") or objective.get("objective_action"))
    if objective_action != "interact":
        return None

    target = (
        str(objective.get("target_entity_instance_id") or "").strip()
        or str(objective.get("target") or "").strip()
        or str(objective.get("target_display_name") or "").strip()
    )
    if target == "":
        return None

    target_name = str(objective.get("target_display_name") or objective.get("target") or "there").strip() or "there"
    objective_id = str(objective.get("objective_instance_id") or objective.get("objective_id") or "").strip()
    quest_id = str(current_objective.get("quest_instance_id") or current_objective.get("quest_id") or "").strip()
    objective_prompt = str(objective.get("next_step") or objective.get("description") or "").strip()
    if objective_prompt == "":
        objective_prompt = f"{target_name}, let's continue this objective."

    available_actions = extract_available_actions(state.get("snapshot") or {})
    if "talk" in available_actions:
        return create_tool_decision(
            "talk",
            {
                "type": "talk",
                "actor": state["actor_id"],
                "target": target,
                "params": {
                    "target": target,
                    "message": objective_prompt,
                    "objective_id": objective_id,
                    "quest_id": quest_id,
                },
            },
            "deterministic_active_objective_interact",
        )

    return create_tool_decision(
        "talk",
        {
            "type": "talk",
            "actor": state["actor_id"],
            "target": target,
            "params": {
                "target": target,
                "message": objective_prompt,
                "objective_id": objective_id,
                "quest_id": quest_id,
            },
        },
        "deterministic_active_objective_interact",
    )


def build_default_storyline_objective(snapshot: dict[str, Any]) -> dict[str, Any] | None:
    eldric = resolve_visible_eldric(snapshot)
    if eldric is None:
        return None
    return {
        "quest_id": DEFAULT_STORYLINE_QUEST_ID,
        "quest_instance_id": DEFAULT_STORYLINE_QUEST_ID,
        "quest_name": "Automation Storyline Bootstrap",
        "objective": {
            "objective_id": DEFAULT_STORYLINE_OBJECTIVE_ID,
            "objective_instance_id": DEFAULT_STORYLINE_OBJECTIVE_ID,
            "type": "interact",
            "description": "No open objectives remain; talk to Eldric to request a new storyline lead.",
            "next_step": "Talk to Eldric in the current room and ask for a storyline lead.",
            "target": "tavern_keeper",
            "location_id": str(snapshot.get("active_room_id") or "").strip(),
            "target_entity_instance_id": eldric.get("entity_instance_id", ""),
            "target_display_name": eldric.get("display_name", "Eldric"),
        },
    }


def normalize_decision_for_harness_actor(state: HarnessState, decision: dict[str, Any]) -> dict[str, Any]:
    normalized = dict(decision)
    reason = str(normalized.get("reason", "")).strip()
    actor_id = str(state.get("actor_id", "")).strip()

    decision_type = normalize_action_id(normalized.get("decision_type"))
    if decision_type in {"tool", "stop"}:
        if decision_type == "tool":
            tool_name = normalize_action_id(normalized.get("tool_name"))
            tool_payload = normalized.get("tool_payload")
            if not isinstance(tool_payload, dict):
                tool_payload = {}
            tool_payload = dict(tool_payload)
            if "actor" not in tool_payload:
                tool_payload["actor"] = actor_id
            normalized["tool_name"] = tool_name
            normalized["tool_payload"] = tool_payload
        normalized["decision_type"] = decision_type
        normalized["reason"] = reason
        return normalized

    return normalized


def build_random_navigation_exit_transition_payload(state: HarnessState) -> tuple[dict[str, Any] | None, str | None]:
    snapshot = state.get("snapshot") or {}
    connected_rooms = snapshot.get("connected_rooms")
    if not isinstance(connected_rooms, list):
        return None, "connected_rooms_missing"

    active_room_id = str(snapshot.get("active_room_id") or state.get("room_id") or "").strip()
    candidates: list[str] = []
    for room in connected_rooms:
        if not isinstance(room, dict):
            continue
        room_id = str(room.get("room_id") or "").strip()
        if room_id == "" or room_id == active_room_id:
            continue
        candidates.append(room_id)

    unique_candidates = sorted(set(candidates))
    if not unique_candidates:
        return None, "no_exit_candidates"

    return {
        "type": "transition",
        "actor": state["actor_id"],
        "params": {
            "target_room_id": random.choice(unique_candidates),
        },
    }, None


def summarize_issue_payload(issue_body: dict[str, Any]) -> dict[str, Any]:
    snapshot = issue_body.get("snapshot")
    canonical_context = issue_body.get("canonical_context")
    decision = issue_body.get("decision")
    last_result = issue_body.get("last_result")
    summary: dict[str, Any] = {
        "timestamp": issue_body.get("timestamp"),
        "correlation_id": issue_body.get("correlation_id"),
        "campaign_id": issue_body.get("campaign_id"),
        "character_name": issue_body.get("character_name"),
        "character_id": issue_body.get("character_id"),
        "actor_id": issue_body.get("actor_id"),
        "room_id": issue_body.get("room_id"),
        "stop_reason": issue_body.get("stop_reason"),
        "decision": decision,
        "last_result_summary": summarize_last_result_for_decider(last_result),
    }
    if isinstance(canonical_context, dict):
        summary["canonical_context"] = {
            "context_id": canonical_context.get("context_id"),
            "runtime_state_version": canonical_context.get("runtime_state_version"),
            "actor_state_version": canonical_context.get("actor_state_version"),
            "quest_state_version": canonical_context.get("quest_state_version"),
            "available_tools": canonical_context.get("available_tools"),
            "active_room_id": canonical_context.get("active_room_id"),
        }

    if isinstance(snapshot, dict):
        summary["active_objective"] = summarize_active_objective(snapshot)
        summary["quest_context"] = summarize_quest_context(snapshot)
        summary["storyline_context"] = summarize_storyline_context(snapshot)
        summary["available_actions"] = sorted(extract_available_actions(snapshot))
        summary["active_quest_count"] = (
            len(snapshot.get("active_quests")) if isinstance(snapshot.get("active_quests"), list) else 0
        )
    return summary


def normalize_action_id(value: Any) -> str:
    return str(value or "").strip().lower()


def extract_available_actions(snapshot: dict[str, Any]) -> set[str]:
    raw = snapshot.get("available_actions")
    if isinstance(raw, list):
        return {normalize_action_id(item) for item in raw if normalize_action_id(item)}
    if isinstance(raw, dict):
        nested = raw.get("available_actions")
        if isinstance(nested, list):
            return {normalize_action_id(item) for item in nested if normalize_action_id(item)}
    return set()


def extract_action_contract(snapshot: dict[str, Any]) -> dict[str, Any]:
    contract = snapshot.get("action_contract")
    if isinstance(contract, dict):
        return contract
    available_actions = snapshot.get("available_actions")
    if isinstance(available_actions, dict):
        nested_contract = available_actions.get("action_contract")
        if isinstance(nested_contract, dict):
            return nested_contract
    return {}


def extract_social_progression(snapshot: dict[str, Any]) -> dict[str, Any]:
    social = snapshot.get("social_progression")
    if isinstance(social, dict):
        return social
    return {}


def exhausted_lead_sources(snapshot: dict[str, Any]) -> set[str]:
    social = extract_social_progression(snapshot)
    raw = social.get("exhausted_lead_sources")
    if not isinstance(raw, list):
        return set()
    return {
        str(item).strip()
        for item in raw
        if str(item).strip() != ""
    }


def is_actor_exhausted_for_lead_seek(snapshot: dict[str, Any], actor_id: str) -> bool:
    actor_id = str(actor_id or "").strip()
    if actor_id == "":
        return False
    return actor_id in exhausted_lead_sources(snapshot)


def is_lead_seek_talk_params(params: dict[str, Any]) -> bool:
    objective_id = str(params.get("objective_id") or "").strip()
    quest_id = str(params.get("quest_id") or "").strip()
    if objective_id != "" or quest_id != "":
        return False
    message = str(params.get("message") or "").strip().lower()
    if message == "":
        return False
    turn_in_markers = (
        "turning them in",
        "turning this in",
        "turn this in",
        "i found the requested items",
        "objective complete",
        "quest complete",
    )
    if any(marker in message for marker in turn_in_markers):
        return False
    lead_markers = (
        "rumor",
        "rumour",
        "lead",
        "job",
        "work",
        "danger",
        "clue",
        "what should i do next",
        "what should i tackle",
        "where should i start",
        "additional work",
        "urgent problem",
        "storyline lead",
        "what next",
    )
    return any(marker in message for marker in lead_markers)


def extract_canonical_active_objectives(snapshot: dict[str, Any]) -> list[dict[str, Any]]:
    active_quests = snapshot.get("active_quests")
    if not isinstance(active_quests, list):
        return []

    normalized: list[dict[str, Any]] = []
    for quest in active_quests:
        if not isinstance(quest, dict):
            continue
        quest_instance_id = str(quest.get("quest_instance_id") or quest.get("quest_id") or "").strip()
        source_template_id = str(quest.get("source_template_id") or "").strip()
        storyline_id = str(quest.get("storyline_id") or "").strip()
        current_objectives = quest.get("current_objectives")
        if not isinstance(current_objectives, list):
            continue
        for objective in current_objectives:
            if not isinstance(objective, dict):
                continue
            if bool(objective.get("completed")):
                continue
            normalized.append(
                {
                    "quest_instance_id": quest_instance_id,
                    "objective_instance_id": str(objective.get("objective_instance_id") or objective.get("objective_id") or "").strip(),
                    "objective_type": normalize_action_id(objective.get("objective_action") or objective.get("type")),
                    "status": str(objective.get("status") or "").strip(),
                    "priority": objective.get("priority"),
                    "target_actor_id": str(objective.get("target_actor_id") or "").strip(),
                    "target_entity_id": str(
                        objective.get("target_entity_instance_id")
                        or objective.get("target_entity_id")
                        or objective.get("target")
                        or ""
                    ).strip(),
                    "destination_room_id": str(
                        objective.get("destination_room_id")
                        or objective.get("destination_id")
                        or objective.get("location_id")
                        or ""
                    ).strip(),
                    "required_tool_types": objective.get("required_tool_types") if isinstance(objective.get("required_tool_types"), list) else [],
                    "completion_conditions": objective.get("completion_conditions") if isinstance(objective.get("completion_conditions"), dict) else {},
                    "source_template_id": source_template_id,
                    "storyline_id": storyline_id,
                }
            )
    return normalized


def build_canonical_context(state: HarnessState, snapshot: dict[str, Any]) -> dict[str, Any]:
    turn_index = int(state.get("turn_count", 0))
    correlation_id = str(state.get("correlation_id", "run")).strip() or "run"
    context_id = f"{correlation_id}:turn-{turn_index}"
    available_tools = sorted(extract_available_actions(snapshot))
    deterministic_wayfinding = snapshot.get("deterministic_wayfinding")
    if not isinstance(deterministic_wayfinding, dict):
        deterministic_wayfinding = {}

    return {
        "context_id": context_id,
        "campaign_id": int(state.get("campaign_id", 0)),
        "actor_id": str(state.get("actor_id", "")),
        "character_id": int(state.get("character_id", 0)),
        "runtime_state_version": int(snapshot.get("state_version", 1)),
        "actor_state_version": int(snapshot.get("state_version", 1)),
        "quest_state_version": int(snapshot.get("state_version", 1)),
        "phase": str(snapshot.get("phase", "")),
        "active_room_id": str(snapshot.get("active_room_id") or state.get("room_id") or ""),
        "active_objective": summarize_active_objective(snapshot),
        "active_objectives": extract_canonical_active_objectives(snapshot),
        "available_tools": available_tools,
        "tool_contract": extract_action_contract(snapshot),
        "navigation_capabilities": snapshot.get("connected_rooms") if isinstance(snapshot.get("connected_rooms"), list) else [],
        "route_plan_hints": {
            "deterministic_wayfinding": deterministic_wayfinding,
        },
        "recent_events": snapshot.get("new_events") if isinstance(snapshot.get("new_events"), list) else [],
    }


def validate_canonical_context_contract(state: HarnessState) -> str | None:
    context = state.get("canonical_context")
    if not isinstance(context, dict):
        return "canonical_context_missing"
    if str(context.get("context_id") or "").strip() == "":
        return "context_id_required"
    if str(context.get("actor_id") or "").strip() == "":
        return "actor_id_required"
    if int(context.get("runtime_state_version") or 0) <= 0:
        return "runtime_state_version_required"
    if not isinstance(context.get("available_tools"), list):
        return "available_tools_required"
    if not isinstance(context.get("active_objectives"), list):
        return "active_objectives_required"
    return None


def validate_current_objective_contract(current_objective: dict[str, Any]) -> str | None:
    objective = current_objective.get("objective")
    if not isinstance(objective, dict):
        return "objective_missing"
    objective_id = str(objective.get("objective_instance_id") or objective.get("objective_id") or "").strip()
    quest_id = str(current_objective.get("quest_instance_id") or current_objective.get("quest_id") or "").strip()
    if objective_id == "":
        return "objective_instance_id_required"
    if quest_id == "":
        return "quest_instance_id_required"

    objective_action = normalize_action_id(objective.get("type") or objective.get("objective_action"))
    if objective_action == "interact":
        target = str(
            objective.get("target_entity_instance_id")
            or objective.get("target_entity_id")
            or objective.get("target_actor_id")
            or objective.get("target")
            or ""
        ).strip()
        if target == "":
            return "interact_target_required"
    return None


def validate_tool_decision_contract(state: HarnessState, decision: dict[str, Any]) -> str | None:
    decision_type = normalize_action_id(decision.get("decision_type"))
    if decision_type == "":
        return "decision_type_required"
    if decision_type == "stop":
        return None
    if decision_type != "tool":
        return f"decision_type_invalid:{decision_type}"

    tool_name = normalize_action_id(decision.get("tool_name"))
    if tool_name == "":
        return "tool_name_required"

    intent = decision.get("tool_payload")
    if not isinstance(intent, dict):
        return "tool_payload_missing_or_non_object"

    action_type = normalize_action_id(intent.get("type"))
    if action_type == "":
        return "tool_payload_type_required"
    if tool_name != action_type:
        return f"tool_name_type_mismatch:{tool_name}:{action_type}"

    params = intent.get("params")
    if not isinstance(params, dict):
        return "tool_payload_params_not_object"

    actor = str(intent.get("actor", "")).strip()
    if actor != "" and actor != str(state.get("actor_id", "")):
        return "tool_payload_actor_mismatch"

    # Deterministic transition is harness-authored and may not appear in phase
    # handler availability; validate it minimally but do not require allowlisting.
    if str(decision.get("reason", "")) == "deterministic_wayfinding_transition":
        return None

    snapshot = state.get("snapshot") or {}
    available_actions = extract_available_actions(snapshot)
    if available_actions and action_type not in available_actions:
        return f"action_not_available:{action_type}"

    contract = extract_action_contract(snapshot)
    contract_actions = contract.get("actions")
    if isinstance(contract_actions, list):
        matching = [
            item for item in contract_actions
            if isinstance(item, dict) and normalize_action_id(item.get("id")) == action_type
        ]
        if matching:
            if not bool(matching[0].get("available")):
                return f"action_marked_unavailable_by_contract:{action_type}"
        else:
            return f"action_missing_from_contract:{action_type}"

    for required_param in ACTION_PARAM_REQUIREMENTS.get(action_type, ()):
        if not is_non_empty_string(params.get(required_param)):
            return f"tool_payload_params_missing_{required_param}"

    if action_type == "transition":
        target_room_id = str(params.get("target_room_id") or "").strip()
        active_room_id = str(snapshot.get("active_room_id") or state.get("room_id") or "").strip()
        if target_room_id != "" and target_room_id == active_room_id:
            return "tool_payload_transition_target_same_room"

    if action_type == "talk":
        if not is_non_empty_string(params.get("message")):
            return "tool_payload_params_missing_talk_message"
        target = str(intent.get("target") or params.get("target") or "").strip()
        if (
            target != ""
            and is_lead_seek_talk_params(params)
            and is_actor_exhausted_for_lead_seek(snapshot, target)
        ):
            return f"talk_target_exhausted_for_lead_seeking:{target}"

    return None


def now_iso() -> str:
    return datetime.now(timezone.utc).isoformat().replace("+00:00", "Z")


def drush_bin() -> str:
    candidate = Path("/var/www/html/dungeoncrawler/vendor/bin/drush")
    if not candidate.exists():
        raise RuntimeError("Expected drush at /var/www/html/dungeoncrawler/vendor/bin/drush.")
    return str(candidate)


def run_json_command(args: list[str]) -> dict[str, Any]:
    proc = subprocess.run(
        args,
        cwd="/var/www/html/dungeoncrawler",
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        text=True,
        env=build_actor_runtime_env(),
    )
    output = (proc.stdout or "").strip()
    if proc.returncode != 0:
        raise RuntimeError(f"Command failed (rc={proc.returncode}): {' '.join(args)}\n{output}")
    if output == "":
        raise RuntimeError(f"Command returned empty output: {' '.join(args)}")
    payload = parse_json_object_from_mixed_output(output, args)
    if not isinstance(payload, dict):
        raise RuntimeError(f"Command returned non-object JSON: {' '.join(args)}")
    return payload


def parse_json_object_from_mixed_output(output: str, args: list[str]) -> dict[str, Any]:
    """
    Parse a JSON object from command output that may include warning lines.

    Drush can prepend warning lines before emitting JSON payloads. We hard-fail
    if no valid JSON object can be recovered.
    """
    try:
        parsed = json.loads(output)
        if isinstance(parsed, dict):
            return parsed
    except json.JSONDecodeError:
        pass

    for index, ch in enumerate(output):
        if ch != "{":
            continue
        candidate = output[index:].strip()
        try:
            parsed = json.loads(candidate)
        except json.JSONDecodeError:
            continue
        if isinstance(parsed, dict):
            return parsed

    raise RuntimeError(f"Command did not return valid JSON object: {' '.join(args)}\n{output}")


def hq_repo_root() -> Path:
    root_override = (os.environ.get("COPILOT_HQ_ROOT") or "").strip()
    root = Path(root_override) if root_override else Path("/home/ubuntu/forseti.life/copilot-hq")
    if not root.exists():
        raise RuntimeError(f"COPILOT_HQ_ROOT does not exist: {root}")
    return root


def resolve_decider_backend() -> str:
    backend = (
        os.environ.get("HARNESS_LLM_BACKEND")
        or os.environ.get("HQ_AGENTIC_BACKEND")
        or "local-server"
    ).strip().lower()
    if backend != "local-server":
        raise RuntimeError(
            f"Invalid harness decider backend '{backend}'. "
            "Expected local-server to match org-standard methodology."
        )
    return backend


def enforce_actor_runtime_secret_boundary() -> None:
    enforce_actor_runtime_secret_boundary_impl()


def build_actor_runtime_env() -> dict[str, str]:
    return build_actor_runtime_env_impl()


def call_routed_decider(state: HarnessState) -> dict[str, Any]:
    hq_root = hq_repo_root()
    wrapper_path = hq_root / "llm" / "genai_wrapper.py"
    if not wrapper_path.exists():
        raise RuntimeError(f"GenAI wrapper not found: {wrapper_path}")

    wrapper_python = hq_root / "llm" / ".venv" / "bin" / "python3"
    python_bin = str(wrapper_python if wrapper_python.exists() else Path(sys.executable or "python3"))
    backend = resolve_decider_backend()
    model_id = (os.environ.get("HARNESS_LLM_MODEL_ID") or "").strip()
    timeout_sec = max(30, int(os.environ.get("HARNESS_DECIDER_TIMEOUT_SEC") or "120"))

    snapshot = state.get("snapshot") or {}
    canonical_context = state.get("canonical_context") if isinstance(state.get("canonical_context"), dict) else {}
    available_actions = sorted(extract_available_actions(snapshot))
    available_action_contract = summarize_available_action_contract(snapshot)
    active_objective = summarize_active_objective(snapshot)
    quest_context = compact_quest_context_for_decider(summarize_quest_context(snapshot))
    storyline_context = compact_storyline_context_for_decider(summarize_storyline_context(snapshot))
    # Manual operator analysis helper:
    # scripts/campaign-analysis.py collects campaign logs, chat, quests, storylines,
    # watchdog rows, and harness artifacts into one RCA bundle.
    # This is documented here for humans only and is not passed to the decider runtime.
    visible_npcs = summarize_visible_npcs(snapshot)
    connected_rooms = summarize_connected_rooms(snapshot)
    social_progression = extract_social_progression(snapshot)

    system_prompt = (
        "You are controlling Burasco in DungeonCrawler. "
        "Choose exactly one next move to progress active quest objectives. "
        "You must return strict JSON object only (no markdown, no prose). "
        "Required output keys: decision_type and reason. "
        "decision_type must be one of: tool, stop. "
        "If decision_type=tool, required keys are tool_name and tool_payload. "
        "tool_payload must be an object with keys type, params, actor. "
        "tool_name must exactly match tool_payload.type. "
        "For type=transition, params.target_room_id is required. "
        "For type=talk, params.message is required. "
        "Never choose a lead-seeking talk action targeting an exhausted lead source from social_progression.exhausted_lead_sources. "
        "If no legal action is appropriate, return decision_type=stop with a concrete reason. "
        "Do not include any keys other than decision_type, tool_name, tool_payload, and reason. "
        "Prefer the active quest_context and storyline_context fields when choosing the next move. "
        "Valid tool example: "
        "{\"decision_type\":\"tool\",\"tool_name\":\"search\",\"reason\":\"Need to inspect room for quest items.\","
        "\"tool_payload\":{\"type\":\"search\",\"params\":{},\"actor\":\"<actor_id>\"}} "
        "Valid stop example: "
        "{\"decision_type\":\"stop\",\"reason\":\"no_legal_action\"}"
    )
    user_prompt = {
        "campaign_id": state.get("campaign_id"),
        "character_name": state.get("character_name"),
        "character_id": state.get("character_id"),
        "actor_id": state.get("actor_id"),
        "room_id": snapshot.get("active_room_id") or state.get("room_id"),
        "phase": snapshot.get("phase"),
        "active_objective": active_objective,
        "quest_context": quest_context,
        "storyline_context": storyline_context,
        "visible_npcs": visible_npcs,
        "connected_rooms": connected_rooms,
        "social_progression": {
            "policy_version": social_progression.get("policy_version"),
            "room_id": social_progression.get("room_id"),
            "lead_seek_counts": social_progression.get("lead_seek_counts", {}),
            "exhausted_lead_sources": sorted(exhausted_lead_sources(snapshot)),
        },
        "available_actions": available_actions,
        "available_action_contract": available_action_contract,
        "canonical_context": {
            "context_id": canonical_context.get("context_id"),
            "runtime_state_version": canonical_context.get("runtime_state_version"),
            "active_room_id": canonical_context.get("active_room_id"),
            "available_tools": canonical_context.get("available_tools"),
            "active_objective_count": len(canonical_context.get("active_objectives", []))
            if isinstance(canonical_context.get("active_objectives"), list)
            else 0,
        },
        "last_result_summary": summarize_last_result_for_decider(state.get("last_result", {})),
        "contract_requirements": {
            "preferred_decision_type_values": ["tool", "stop"],
            "required_tool_payload_keys_for_tool_decision": ["type", "params", "actor"],
            "required_transition_params": ["target_room_id"],
            "required_talk_payload_any_of": ["message", "target", "target_id", "entity_id", "entity_ref"],
        },
    }

    max_attempts = max(1, min(3, int(os.environ.get("HARNESS_DECIDER_MAX_ATTEMPTS") or "2")))
    session_id = (
        f"dungeoncrawler-actor-harness-{state.get('campaign_id', 0)}-"
        f"{state.get('correlation_id', 'run')}"
    )
    max_tokens = str(max(256, int(os.environ.get("HARNESS_DECIDER_MAX_TOKENS") or "800")))
    last_error = "Decision must provide canonical decision_type=tool|stop payload."

    for attempt in range(1, max_attempts + 1):
        retry_clause = ""
        if attempt > 1:
            retry_clause = (
                "\n\nRETRY_CONTRACT_NOTICE:\n"
                "Your previous response violated the canonical contract. "
                f"Failure detail: {last_error}. "
                "Return one strict JSON object only with canonical keys."
            )
        prompt = (
            "SYSTEM:\n"
            f"{system_prompt}\n\n"
            "USER_CONTEXT_JSON:\n"
            f"{json.dumps(user_prompt, ensure_ascii=False)}"
            f"{retry_clause}"
        )
        command = [
            python_bin,
            str(wrapper_path),
            "--backend",
            backend,
            "--session",
            session_id,
            "--agent-id",
            "dungeoncrawler-actor-harness",
            "--source",
            "scripts/langgraph-actor-harness-run.py",
            "--operation",
            "actor_harness_decide",
            "--timeout-sec",
            str(timeout_sec),
            "--max-tokens",
            max_tokens,
            "--no-history",
            "--prompt",
            prompt,
        ]
        if model_id:
            command.extend(["--model-id", model_id])

        proc = subprocess.run(
            command,
            cwd=str(hq_root),
            stdout=subprocess.PIPE,
            stderr=subprocess.STDOUT,
            text=True,
            env=build_actor_runtime_env(),
        )
        output = (proc.stdout or "").strip()
        if proc.returncode != 0:
            raise RuntimeError(f"Decider command failed (rc={proc.returncode}): {' '.join(command)}\n{output}")
        if output == "":
            last_error = "Decider command returned empty output."
            continue

        try:
            decision = parse_json_object_from_mixed_output(output, command)
        except RuntimeError as exc:
            last_error = str(exc).strip()
            continue
        if not isinstance(decision, dict):
            last_error = "Decider response was not a JSON object."
            continue

        decision_type = normalize_action_id(decision.get("decision_type"))
        if decision_type not in {"tool", "stop"}:
            last_error = (
                "Decision must provide canonical decision_type=tool|stop payload. "
                f"Observed keys: {','.join(sorted(decision.keys())) or '<none>'}"
            )
            continue
        if decision_type == "tool":
            tool_name = normalize_action_id(decision.get("tool_name"))
            tool_payload = decision.get("tool_payload")
            if tool_name == "":
                last_error = "Decision decision_type=tool requires tool_name."
                continue
            if not isinstance(tool_payload, dict):
                last_error = "Decision decision_type=tool requires tool_payload object."
                continue
            if normalize_action_id(tool_payload.get("type")) == "":
                last_error = "Decision decision_type=tool requires tool_payload.type."
                continue
        decision["decision_type"] = decision_type
        decision["reason"] = str(decision.get("reason", "")).strip()
        return decision

    raise RuntimeError(last_error)


def workflow_actor_refs(state: HarnessState, snapshot: dict[str, Any]) -> set[str]:
    refs = {normalize_action_id(state.get("actor_id"))}
    actor_entity = snapshot.get("actor_entity")
    if not isinstance(actor_entity, dict):
        return {ref for ref in refs if ref}

    def collect(value: Any, key: str = "") -> None:
        if isinstance(value, dict):
            for child_key, child in value.items():
                collect(child, str(child_key))
            return
        if isinstance(value, list):
            for child in value:
                collect(child, key)
            return
        if key not in {
            "actor_id",
            "actor_instance_id",
            "entity_instance_id",
            "canonical_actor_id",
            "source_canonical_actor_id",
            "content_id",
        }:
            return
        normalized = normalize_entity_ref_content_id(value)
        if normalized:
            refs.add(normalized)

    collect(actor_entity)
    return {ref for ref in refs if ref}


def workflow_has_condition(snapshot: dict[str, Any], condition_ids: set[str]) -> bool:
    actor_entity = snapshot.get("actor_entity")
    if not isinstance(actor_entity, dict):
        return False

    def matches(value: Any) -> bool:
        if isinstance(value, dict):
            values = {
                normalize_action_id(value.get("id")),
                normalize_action_id(value.get("condition_type")),
                normalize_action_id(value.get("source_spell_id")),
                normalize_action_id(value.get("name")),
            }
            if values & condition_ids:
                return True
            return any(matches(child) for child in value.values())
        if isinstance(value, list):
            return any(matches(child) for child in value)
        return False

    state_value = actor_entity.get("state")
    conditions = state_value.get("conditions", []) if isinstance(state_value, dict) else []
    return matches(conditions)


def workflow_has_hidden_override(snapshot: dict[str, Any]) -> bool:
    actor_entity = snapshot.get("actor_entity")
    if not isinstance(actor_entity, dict):
        return False
    state_value = actor_entity.get("state")
    if not isinstance(state_value, dict):
        return False
    metadata = state_value.get("metadata")
    return bool(state_value.get("hidden")) or (
        isinstance(metadata, dict) and bool(metadata.get("hidden"))
    )


def resolve_registered_actor_bindings(state: HarnessState, snapshot: dict[str, Any]) -> list[dict[str, Any]]:
    bindings = snapshot.get("actor_workflow_bindings")
    if not isinstance(bindings, list):
        return []
    actor_refs = workflow_actor_refs(state, snapshot)
    roles = set()
    actor_entity = snapshot.get("actor_entity")
    if isinstance(actor_entity, dict):
        for path in (
            actor_entity,
            actor_entity.get("metadata") if isinstance(actor_entity.get("metadata"), dict) else {},
            actor_entity.get("state", {}).get("metadata", {}) if isinstance(actor_entity.get("state"), dict) else {},
        ):
            if not isinstance(path, dict):
                continue
            for key in ("role", "roles", "archetype", "archetypes", "ancestry", "class"):
                value = path.get(key)
                values = value if isinstance(value, list) else [value]
                roles.update(normalize_action_id(item) for item in values if normalize_action_id(item))

    actor_binding = next(
        (
            binding
            for binding in bindings
            if isinstance(binding, dict)
            and normalize_action_id(binding.get("scope")) == "actor"
            and normalize_action_id(binding.get("scope_id")) in actor_refs
        ),
        None,
    )
    if isinstance(actor_binding, dict):
        parameters = actor_binding.get("parameters")
        if isinstance(parameters, dict):
            role = normalize_action_id(parameters.get("role"))
            if role:
                roles.add(role)

    phase = normalize_action_id(snapshot.get("phase") or state.get("phase"))
    resolved: list[dict[str, Any]] = []
    scope_rank = {
        "global": 0,
        "ancestry": 10,
        "class": 20,
        "role": 30,
        "archetype": 40,
        "actor": 50,
        "instance": 60,
    }
    for binding in bindings:
        if not isinstance(binding, dict) or not bool(binding.get("enabled", True)):
            continue
        scope = normalize_action_id(binding.get("scope"))
        scope_id = normalize_action_id(binding.get("scope_id"))
        binding_phase = normalize_action_id(binding.get("phase") or "any")
        if binding_phase not in {"", "any", phase}:
            continue
        if scope == "global":
            matches = scope_id in {"", "*"}
        elif scope in {"actor", "instance"}:
            matches = scope_id in actor_refs
        elif scope == "role":
            matches = scope_id in roles
        else:
            matches = scope_id in roles
        if not matches:
            continue
        normalized_binding = dict(binding)
        normalized_binding["scope_rank"] = scope_rank.get(scope, 100)
        resolved.append(normalized_binding)

    resolved.sort(key=lambda binding: (int(binding.get("scope_rank", 100)), int(binding.get("priority", 0))))
    replacements: dict[str, dict[str, Any]] = {}
    for binding in resolved:
        if normalize_action_id(binding.get("integration_mode")) != "replacement":
            continue
        group = str(binding.get("exclusive_group") or "").strip()
        if group == "":
            group = normalize_action_id(binding.get("flow_id"))
        if group in replacements and replacements[group].get("flow_id") != binding.get("flow_id"):
            raise RuntimeError(f"workflow_binding_replacement_conflict:{group}")
        replacements[group] = binding
    return resolved


def node_load_workflow_state(state: HarnessState) -> HarnessState:
    if int(state.get("campaign_id", 0)) <= 0:
        return dict(state)
    command = [
        drush_bin(),
        "dc:actor-harness-workflow-state",
        str(state["campaign_id"]),
        state["actor_id"],
        f"--flow-id={state.get('flow_id') or 'actor_runtime_flow'}",
    ]
    payload = run_json_command(command)
    summary = payload.get("summary") if isinstance(payload.get("summary"), dict) else {}
    next_state: HarnessState = dict(state)
    if summary:
        workflow_id = str(summary.get("workflow_id") or "").strip()
        if workflow_id:
            next_state["workflow_id"] = workflow_id
        next_state["workflow_version"] = str(summary.get("workflow_version") or "").strip()
        next_state["workflow_current_state"] = str(
            summary.get("workflow_current_state") or summary.get("active_flow") or ""
        ).strip()
        next_state["workflow_state_before"] = next_state["workflow_current_state"]
        variables = summary.get("workflow_variables")
        next_state["workflow_variables"] = dict(variables) if isinstance(variables, dict) else {}
        next_state["last_event_cursor"] = to_int_or_default(summary.get("last_event_cursor"))
        processed = summary.get("processed_event_ids")
        next_state["processed_event_ids"] = (
            [str(item) for item in processed if str(item).strip()] if isinstance(processed, list) else []
        )
    return next_state


def node_bootstrap(state: HarnessState) -> HarnessState:
    if state.get("campaign_id", 0) > 0:
        return state

    command = [
        drush_bin(),
        "dc:actor-harness-bootstrap",
        f"--character-name={state['character_name']}",
        f"--campaign-name={state['campaign_name']}",
    ]
    owner_uid = int(state.get("owner_uid", 0))
    if owner_uid > 0:
        command.append(f"--uid={owner_uid}")
    if state.get("module_release_id"):
        command.extend([
            f"--module-release-id={state['module_release_id']}",
            f"--quest-template-id={ISLAND_QUEST_TEMPLATE}",
        ])
    payload = run_json_command(command)

    next_state: HarnessState = dict(state)
    next_state["campaign_id"] = int(payload["campaign_id"])
    next_state["character_id"] = int(payload["character_id"])
    next_state["actor_id"] = str(payload["actor_id"])
    next_state["room_id"] = str(payload["room_id"])
    next_state["started_quest_id"] = str(payload.get("started_quest_id", ""))
    next_state["run_status"] = "running"
    next_state["turn_count"] = 0
    return next_state


def node_snapshot(state: HarnessState) -> HarnessState:
    command = [
        drush_bin(),
        "dc:actor-harness-snapshot",
        str(state["campaign_id"]),
        state["actor_id"],
    ]
    if int(state.get("character_id", 0)) > 0:
        command.append(f"--character-id={state['character_id']}")
    if int(state.get("last_event_cursor", 0)) > 0:
        command.append(f"--event-cursor={int(state['last_event_cursor'])}")
    payload = run_json_command(command)
    next_state: HarnessState = dict(state)
    next_state["snapshot"] = payload
    next_state["room_id"] = str(payload.get("active_room_id") or state["room_id"])
    next_state["canonical_context"] = build_canonical_context(next_state, payload)
    return next_state


def node_resolve_actor_workflows(state: HarnessState) -> HarnessState:
    snapshot = state.get("snapshot") or {}
    bindings = resolve_registered_actor_bindings(state, snapshot)
    next_state: HarnessState = dict(state)
    next_state["workflow_bindings"] = bindings
    if VEX_ACTOR_ID in workflow_actor_refs(state, snapshot) and not any(
        normalize_action_id(binding.get("flow_id")) == VEX_WORKFLOW_ID
        for binding in bindings
    ):
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = "vex_actor_workflow_binding_missing"
        return next_state
    next_state["phase"] = str(snapshot.get("phase") or "")
    actor_entity = snapshot.get("actor_entity")
    if isinstance(actor_entity, dict):
        next_state["stance_summary"] = (
            dict(actor_entity.get("stance_summary"))
            if isinstance(actor_entity.get("stance_summary"), dict)
            else {}
        )
        next_state["aggression_summary"] = (
            dict(actor_entity.get("aggression_summary"))
            if isinstance(actor_entity.get("aggression_summary"), dict)
            else {}
        )
        next_state["disposition_summary"] = (
            dict(actor_entity.get("disposition_summary"))
            if isinstance(actor_entity.get("disposition_summary"), dict)
            else {}
        )
        resolved_context = actor_entity.get("resolved_actor_context")
        if isinstance(resolved_context, dict):
            if not next_state["stance_summary"] and isinstance(resolved_context.get("stance"), dict):
                next_state["stance_summary"] = dict(resolved_context["stance"])
            if not next_state["aggression_summary"] and isinstance(resolved_context.get("aggression"), dict):
                next_state["aggression_summary"] = dict(resolved_context["aggression"])
            if not next_state["disposition_summary"] and isinstance(resolved_context.get("disposition"), dict):
                next_state["disposition_summary"] = dict(resolved_context["disposition"])
    if bindings:
        highest = bindings[-1]
        workflow_id = normalize_action_id(highest.get("flow_id"))
        if workflow_id:
            next_state["workflow_id"] = workflow_id
        next_state["workflow_version"] = str(highest.get("flow_version") or "").strip()
    return next_state


def vex_binding_parameters(state: HarnessState) -> dict[str, Any] | None:
    if state.get("workflow_id") != VEX_WORKFLOW_ID:
        return None
    for binding in reversed(state.get("workflow_bindings") or []):
        if normalize_action_id(binding.get("flow_id")) == VEX_WORKFLOW_ID:
            parameters = binding.get("parameters")
            return dict(parameters) if isinstance(parameters, dict) else {}
    return None


def completed_vex_exchange_event(event: dict[str, Any], partner_id: str) -> bool:
    event_type = normalize_action_id(event.get("event_type") or event.get("type"))
    if not any(token in event_type for token in ("chat", "talk", "dialogue", "exchange")):
        return False
    payload = event.get("payload") if isinstance(event.get("payload"), dict) else event
    actor_ref = normalize_action_id(
        payload.get("actor_id")
        or payload.get("actor")
        or payload.get("speaker_id")
        or payload.get("speaker")
    )
    target_ref = normalize_action_id(payload.get("target") or payload.get("target_actor_id"))
    completed = payload.get("completed")
    if "completed" in payload and not bool(completed):
        return False
    valid_player_target = (
        target_ref.startswith("character:")
        or target_ref.startswith("pc-")
    )
    return (
        actor_ref == normalize_action_id(partner_id)
        and valid_player_target
    )


def node_evaluate_triggers(state: HarnessState) -> HarnessState:
    next_state: HarnessState = dict(state)
    if str(next_state.get("run_status", "")).strip().lower() == "blocked":
        return next_state
    parameters = vex_binding_parameters(next_state)
    if parameters is None:
        next_state["run_status"] = "running"
        return next_state

    snapshot = next_state.get("snapshot") or {}
    current_state = str(next_state.get("workflow_current_state") or "").strip()
    invisible = workflow_has_condition(snapshot, {"invisible", "invisibility"})
    hidden = workflow_has_hidden_override(snapshot)
    if hidden and not invisible and current_state not in {"revealed", "reveal_requested"}:
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = "vex_invisibility_contract_missing"
        next_state["workflow_current_state"] = current_state or "observing_invisible"
        return next_state
    if not current_state:
        current_state = "observing_invisible" if invisible else "revealed"
    if not invisible and current_state not in {"revealed", "reveal_requested"}:
        current_state = "revealed"
        next_state["workflow_reconciled_this_run"] = True
        next_state["pending_intent"] = {}
        next_state["verified_transition"] = {
            "verified": True,
            "reason": "authoritative_visibility_reconciled",
        }
    if current_state == "reveal_requested":
        if invisible or hidden:
            current_state = "pending_reveal"
            next_state["pending_intent_reason"] = "reconcile_reveal_request_before_retry"
            next_state["verified_transition"] = {
                "verified": False,
                "reason": "prior_action_not_authoritatively_verified",
            }
        else:
            current_state = "revealed"
            next_state["workflow_reconciled_this_run"] = True
            next_state["pending_intent_reason"] = ""
            next_state["pending_intent"] = {}
            next_state["verified_transition"] = {
                "verified": True,
                "reason": "authoritative_result_reconciled_after_restart",
            }
    next_state["workflow_current_state"] = current_state
    next_state.setdefault("workflow_state_before", current_state)

    variables = dict(next_state.get("workflow_variables") or {})
    completed_count = to_int_or_default(variables.get("completed_exchanges"))
    processed_ids = list(next_state.get("processed_event_ids") or [])
    processed_set = set(processed_ids)
    previous_cursor = int(next_state.get("last_event_cursor", 0))
    events = snapshot.get("new_events") if isinstance(snapshot.get("new_events"), list) else []
    partner_id = normalize_action_id(parameters.get("partner_actor_id") or VEX_PARTNER_ID)

    event_type = str(next_state.get("event_type") or "").strip()
    event_parameters = next_state.get("event_parameters") or {}
    if event_type:
        synthetic_event = {
            "type": event_type,
            "event_id": f"runtime-request:{int(next_state.get('runtime_event_cursor', 0))}:{event_type}",
            **dict(event_parameters),
            "_runtime_trigger": True,
        }
        events = [synthetic_event, *events]

    threshold = max(1, to_int_or_default(parameters.get("threshold"), 3))
    for event in events:
        if not isinstance(event, dict):
            continue
        event_id = str(event.get("event_id") or event.get("id") or "").strip()
        if event_id == "":
            event_id = json.dumps(event, sort_keys=True, separators=(",", ":"))
        if event_id in processed_set:
            continue
        processed_set.add(event_id)
        processed_ids.append(event_id)
        if bool(event.get("_runtime_trigger")):
            next_state["workflow_new_trigger_accepted"] = True
        if completed_vex_exchange_event(event, partner_id):
            completed_count += 1

    variables["completed_exchanges"] = completed_count
    variables["threshold"] = threshold
    next_state["workflow_variables"] = variables
    next_state["processed_event_ids"] = processed_ids[-500:]
    next_state["last_event_cursor"] = max(
        to_int_or_default(snapshot.get("event_cursor"), previous_cursor),
        int(next_state.get("runtime_event_cursor", 0)),
    )
    if current_state == "observing_invisible" and completed_count >= threshold:
        next_state["workflow_current_state"] = "pending_reveal"
        next_state["pending_intent_reason"] = "completed_exchange_threshold_reached"
    return next_state


def node_evaluate_stance_gate(state: HarnessState) -> HarnessState:
    next_state: HarnessState = dict(state)
    if str(next_state.get("run_status", "")).strip().lower() == "blocked":
        return next_state
    if vex_binding_parameters(next_state) is None:
        return next_state
    if next_state.get("workflow_current_state") != "pending_reveal":
        return next_state

    snapshot = next_state.get("snapshot") or {}
    game_state = snapshot.get("game_state") if isinstance(snapshot.get("game_state"), dict) else {}
    turn = game_state.get("turn") if isinstance(game_state.get("turn"), dict) else {}
    turn_actor = normalize_action_id(turn.get("entity") or turn.get("actor_id"))
    actor_refs = workflow_actor_refs(next_state, snapshot)
    phase = normalize_action_id(snapshot.get("phase") or next_state.get("phase"))
    if phase != "encounter" or turn_actor not in actor_refs:
        next_state["pending_intent_reason"] = "waiting_for_vex_initiative_turn"
        return next_state

    stance_summary = next_state.get("stance_summary") or {}
    behavioral_stance = (
        stance_summary.get("behavioral_stance")
        if isinstance(stance_summary.get("behavioral_stance"), dict)
        else {}
    )
    stance = normalize_action_id(behavioral_stance.get("stance"))
    compatible_stances = {"observe", "engage_dialogue", "deescalate", "warn"}
    if stance not in compatible_stances:
        next_state["pending_intent_reason"] = f"stance_deferred:{stance or 'missing'}"
        return next_state
    available_actions = extract_available_actions(snapshot)
    if "dismiss_spell" not in available_actions:
        next_state["pending_intent_reason"] = "dismiss_spell_unavailable"
        return next_state

    next_state["pending_intent"] = {
        "type": "dismiss_spell",
        "actor": state["actor_id"],
        "params": {"spell_id": "invisibility"},
    }
    next_state["pending_intent_reason"] = "stance_gate_approved"
    next_state["workflow_current_state"] = "reveal_requested"
    return next_state


def node_decide(state: HarnessState) -> HarnessState:
    if (
        vex_binding_parameters(state) is not None
        and (
            state.get("workflow_current_state") != "revealed"
            or bool(state.get("workflow_reconciled_this_run"))
        )
    ):
        pending_intent = state.get("pending_intent")
        if isinstance(pending_intent, dict):
            next_state: HarnessState = dict(state)
            decision = stamp_decision_metadata(
                state,
                create_tool_decision(
                    "dismiss_spell",
                    dict(pending_intent),
                    "vex_cloaked_observer_reveal_gate",
                ),
            )
            contract_error = validate_tool_decision_contract(state, decision)
            if contract_error is not None:
                next_state["run_status"] = "blocked"
                next_state["stop_reason"] = f"invalid_vex_reveal_decision:{contract_error}"
                return next_state
            next_state["decision"] = decision
            return next_state
        snapshot = state.get("snapshot") or {}
        game_state = snapshot.get("game_state") if isinstance(snapshot.get("game_state"), dict) else {}
        turn = game_state.get("turn") if isinstance(game_state.get("turn"), dict) else {}
        turn_actor = normalize_action_id(turn.get("entity") or turn.get("actor_id"))
        if (
            normalize_action_id(snapshot.get("phase") or state.get("phase")) == "encounter"
            and turn_actor in workflow_actor_refs(state, snapshot)
        ):
            if "end_turn" not in extract_available_actions(snapshot):
                next_state = dict(state)
                next_state["run_status"] = "blocked"
                next_state["stop_reason"] = "hidden_observer_end_turn_unavailable"
                return next_state
            next_state = dict(state)
            next_state["decision"] = stamp_decision_metadata(
                state,
                create_tool_decision(
                    "end_turn",
                    {
                        "type": "end_turn",
                        "actor": state["actor_id"],
                        "params": {"reason": "hidden_observer_turn_deferred"},
                    },
                    "hidden_observer_turn_deferred",
                ),
            )
            return next_state
        next_state = dict(state)
        next_state["run_status"] = "completed"
        next_state["stop_reason"] = (
            "vex_hidden_observation_no_action"
            if state.get("workflow_current_state") != "revealed"
            else "vex_revealed_no_action"
        )
        return next_state
    if (
        vex_binding_parameters(state) is not None
        and state.get("workflow_current_state") == "revealed"
        and not bool(state.get("workflow_new_trigger_accepted"))
    ):
        next_state = dict(state)
        next_state["run_status"] = "completed"
        next_state["stop_reason"] = "duplicate_or_noop_workflow_event"
        return next_state

    snapshot = state.get("snapshot") or {}
    context_error = validate_canonical_context_contract(state)
    if context_error is not None:
        next_state: HarnessState = dict(state)
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = f"invalid_context:{context_error}"
        return next_state
    current_objective = select_current_objective(snapshot)
    if isinstance(current_objective, dict):
        objective_error = validate_current_objective_contract(current_objective)
        if objective_error is not None:
            next_state: HarnessState = dict(state)
            next_state["run_status"] = "blocked"
            next_state["stop_reason"] = f"invalid_objective_contract:{objective_error}"
            return next_state
    seed_checks = int(state.get("default_storyline_seed_checks", -1))
    if (
        isinstance(current_objective, dict)
        and str(current_objective.get("quest_id")) == DEFAULT_STORYLINE_QUEST_ID
    ):
        available_actions = extract_available_actions(snapshot)
        if seed_checks >= 2:
            next_state: HarnessState = dict(state)
            next_state["run_status"] = "blocked"
            next_state["stop_reason"] = "default_storyline_seed_unresolved"
            return next_state
        if seed_checks == 1:
            if "end_turn" in available_actions:
                next_state: HarnessState = dict(state)
                next_state["decision"] = stamp_decision_metadata(state, create_tool_decision(
                    "end_turn",
                    {
                        "type": "end_turn",
                        "actor": state["actor_id"],
                        "params": {
                            "reason": "Awaiting storyline lead after seeded Eldric prompt.",
                        },
                    },
                    "deterministic_default_storyline_seed_end_turn",
                ))
                next_state["default_storyline_seed_checks"] = 2
                return next_state
            next_state = dict(state)
            next_state["run_status"] = "blocked"
            next_state["stop_reason"] = "default_storyline_seed_unresolved"
            return next_state
        objective = current_objective.get("objective") if isinstance(current_objective.get("objective"), dict) else {}
        target_name = str(objective.get("target_display_name") or "Eldric").strip() or "Eldric"
        target_entity_instance_id = str(objective.get("target_entity_instance_id") or "npc_tavern_keeper").strip()
        if is_actor_exhausted_for_lead_seek(snapshot, target_entity_instance_id):
            next_state: HarnessState = dict(state)
            next_state["decision"] = stamp_decision_metadata(
                state,
                build_non_stop_fallback_decision(state, snapshot, f"lead_source_exhausted:{target_entity_instance_id}")
            )
            return next_state
        next_state: HarnessState = dict(state)
        next_state["decision"] = stamp_decision_metadata(state, create_tool_decision(
            "talk",
            {
                "type": "talk",
                "actor": state["actor_id"],
                "target": target_entity_instance_id,
                "params": {
                    "message": (
                        f"{target_name}, I heard you know about work or danger in this tavern. "
                        "Do you have a storyline lead for me to follow?"
                    ),
                    "objective_id": DEFAULT_STORYLINE_OBJECTIVE_ID,
                },
            },
            "deterministic_default_storyline_seed",
        ))
        next_state["default_storyline_seed_checks"] = 0
        return next_state

    wayfinding = snapshot.get("deterministic_wayfinding")
    if isinstance(wayfinding, dict):
        if bool(wayfinding.get("available")):
            target_room_id = str(wayfinding.get("target_room_id", "")).strip()
            if target_room_id == "":
                raise RuntimeError("deterministic_wayfinding.available=true but target_room_id is empty.")
            decision = {
                "decision_type": "tool",
                "tool_name": "transition",
                "reason": "deterministic_wayfinding_transition",
                "tool_payload": {
                    "type": "transition",
                    "actor": state["actor_id"],
                    "params": {
                        "target_room_id": target_room_id,
                        "quest_id": str(wayfinding.get("quest_id", "")),
                        "objective_id": str(wayfinding.get("objective_id", "")),
                    },
                },
            }
            next_state: HarnessState = dict(state)
            next_state["decision"] = stamp_decision_metadata(state, decision)
            return next_state

        # Hard-fail instead of falling back to non-deterministic routing when a
        # destination objective exists in a different room but no canonical
        # navigation capability resolves.
        if str(wayfinding.get("reason", "")) == "no_available_quest_destination_capability":
            destination = str(wayfinding.get("destination", "")).strip()
            active_room_id = str(snapshot.get("active_room_id") or state.get("room_id") or "").strip()
            if destination == "" or destination == active_room_id:
                # Objective destination is local to the active room; let normal
                # decisioning resolve the in-room action (talk/interact/etc).
                pass
            else:
                next_state: HarnessState = dict(state)
                next_state["run_status"] = "blocked"
                next_state["stop_reason"] = f"objective_wayfinding_unresolved:{destination}"
                return next_state

    objective_decision = None
    if current_objective is not None:
        objective_decision = build_active_objective_interact_decision(state, current_objective)
    if objective_decision is not None:
        next_state: HarnessState = dict(state)
        next_state["decision"] = stamp_decision_metadata(state, objective_decision)
        return next_state

    if actor_talked_to_other_actor(state.get("last_result")) and not bool(state.get("gm_clue_requested")):
        clue_target = str((state.get("last_result") or {}).get("target") or "").strip()
        if clue_target != "" and is_actor_exhausted_for_lead_seek(snapshot, clue_target):
            next_state = dict(state)
            next_state["decision"] = stamp_decision_metadata(
                state,
                build_non_stop_fallback_decision(state, snapshot, f"lead_source_exhausted:{clue_target}")
            )
            return next_state
        next_state: HarnessState = dict(state)
        next_state["decision"] = stamp_decision_metadata(state, create_tool_decision(
            "talk",
            {
                "type": "talk",
                "actor": state["actor_id"],
                "params": {
                    "message": (
                        "Game Master, based on the conversations I just had, give me concrete clues and the single best "
                        "next actionable step to progress my active objective."
                    )
                },
            },
            "deterministic_gm_clue_request_after_actor_talk",
        ))
        next_state["gm_clue_requested"] = True
        return next_state

    deterministic_actor_decision = snapshot.get("deterministic_actor_decision")
    if isinstance(deterministic_actor_decision, dict):
        contract_error = validate_tool_decision_contract(state, deterministic_actor_decision)
        if contract_error is not None:
            next_state = dict(state)
            next_state["run_status"] = "blocked"
            next_state["stop_reason"] = f"invalid_deterministic_actor_decision_contract:{contract_error}"
            return next_state
        next_state = dict(state)
        next_state["decision"] = stamp_decision_metadata(state, deterministic_actor_decision)
        return next_state

    try:
        decision = normalize_decision_for_harness_actor(state, call_routed_decider(state))
    except RuntimeError as exc:
        next_state = dict(state)
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = f"invalid_decider_response:{str(exc).strip()}"
        next_state["last_result"] = {
            "success": False,
            "error": str(exc),
        }
        return next_state
    contract_error = validate_tool_decision_contract(state, decision)
    if contract_error is not None:
        next_state = dict(state)
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = f"invalid_tool_decision_contract:{contract_error}"
        return next_state
    if normalize_action_id(decision.get("decision_type")) == "stop":
        next_state = dict(state)
        next_state["run_status"] = "completed"
        next_state["stop_reason"] = str(decision.get("reason") or "decider_stop")
        next_state["decision"] = stamp_decision_metadata(state, decision)
        return next_state
    next_state: HarnessState = dict(state)
    next_state["decision"] = stamp_decision_metadata(state, decision)
    return next_state


def node_scriptedtesting(state: HarnessState) -> HarnessState:
    next_state: HarnessState = dict(state)
    if not bool(state.get("scriptedtesting_enabled", True)):
        next_state["scriptedtesting_complete"] = True
        next_state.pop("scripted_pending_step_id", None)
        return next_state
    if bool(state.get("scriptedtesting_complete", False)):
        next_state.pop("scripted_pending_step_id", None)
        return next_state

    step_index = int(state.get("scripted_step_index", 0))
    pending_step_id = str(state.get("scripted_pending_step_id", "")).strip()
    last_result = state.get("last_result")
    if pending_step_id != "":
        if not isinstance(last_result, dict) or not bool(last_result.get("success", True)):
            next_state["run_status"] = "blocked"
            next_state["stop_reason"] = f"scriptedtesting_step_failed:{pending_step_id}"
            return next_state
        step_index += 1
        next_state["scripted_step_index"] = step_index
        next_state["scripted_pending_step_id"] = ""

    if step_index >= len(SCRIPTED_TESTING_STEPS):
        next_state["scriptedtesting_complete"] = True
        next_state.pop("scripted_pending_step_id", None)
        return next_state

    step = SCRIPTED_TESTING_STEPS[step_index]
    step_id = str(step.get("id") or f"step_{step_index}").strip() or f"step_{step_index}"
    step_type = normalize_action_id(step.get("step_type"))
    tool_name = normalize_action_id(step.get("tool_name"))
    tool_payload = step.get("tool_payload")

    if step_type == "random_navigation_exit_transition":
        tool_name = "transition"
        tool_payload, payload_error = build_random_navigation_exit_transition_payload(state)
        if payload_error is not None or not isinstance(tool_payload, dict):
            next_state["run_status"] = "blocked"
            next_state["stop_reason"] = f"scriptedtesting_random_navigation_failed:{step_id}:{payload_error or 'payload_missing'}"
            return next_state

    if tool_name == "" or not isinstance(tool_payload, dict) or normalize_action_id(tool_payload.get("type")) == "":
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = f"scriptedtesting_invalid_step:{step_id}"
        return next_state
    next_state["decision"] = stamp_decision_metadata(state, create_tool_decision(tool_name, dict(tool_payload), f"scriptedtesting:{step_id}"))
    next_state["scripted_pending_step_id"] = step_id
    return next_state


def node_execute_action(state: HarnessState) -> HarnessState:
    decision = state["decision"]
    decision = stamp_decision_metadata(state, decision)
    intent = dict(decision["tool_payload"])
    intent["decision_id"] = str(decision.get("decision_id") or "")
    intent["actor_id"] = state["actor_id"]
    if int(state.get("character_id", 0)) > 0:
        params = intent.get("params")
        if not isinstance(params, dict):
            params = {}
        params["character_id"] = int(state["character_id"])
        intent["params"] = params
    intent["client_state_version"] = (
        intent.get("client_state_version")
        or (((state.get("snapshot") or {}).get("state_version")) or 1)
    )
    if vex_binding_parameters(state) is not None:
        state = node_commit_workflow_transition(state)

    command = [
        drush_bin(),
        "dc:actor-harness-action",
        str(state["campaign_id"]),
        f"--payload={json.dumps(intent, separators=(',', ':'))}",
    ]
    try:
        result = run_json_command(command)
    except RuntimeError as exc:
        next_state: HarnessState = dict(state)
        next_state["turn_count"] = int(state.get("turn_count", 0)) + 1
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = f"action_execution_failed:{str(exc).strip()}"
        next_state["last_result"] = {
            "success": False,
            "error": str(exc),
        }
        return next_state

    previous_state_version = int(((state.get("snapshot") or {}).get("state_version")) or 0)
    decision_id = str(decision.get("decision_id") or "").strip()
    next_state_version = int(
        result.get("state_version")
        or ((result.get("game_state") or {}).get("state_version") if isinstance(result.get("game_state"), dict) else 0)
        or ((result.get("result") or {}).get("state_version") if isinstance(result.get("result"), dict) else 0)
        or 0
    )
    if bool(result.get("success")) and previous_state_version > 0 and next_state_version <= 0:
        next_state: HarnessState = dict(state)
        next_state["turn_count"] = int(state.get("turn_count", 0)) + 1
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = "invalid_persistence:missing_state_version_after_success"
        next_state["last_result"] = {
            "success": False,
            "error": "Execution success response did not include a resolvable state_version.",
            "decision_id": decision_id,
            "result": result,
        }
        return next_state
    if bool(result.get("success")) and previous_state_version > 0 and next_state_version > 0 and next_state_version < previous_state_version:
        next_state: HarnessState = dict(state)
        next_state["turn_count"] = int(state.get("turn_count", 0)) + 1
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = (
            f"invalid_persistence:state_version_regressed:{previous_state_version}->{next_state_version}"
        )
        next_state["last_result"] = {
            "success": False,
            "error": "Execution result regressed runtime state version.",
            "result": result,
        }
        return next_state

    next_state: HarnessState = dict(state)
    next_state["turn_count"] = int(state.get("turn_count", 0)) + 1
    normalized_result = dict(result)
    if decision_id != "":
        normalized_result["decision_id"] = decision_id
    if next_state_version > 0:
        normalized_result["runtime_state_version_after"] = next_state_version
    if previous_state_version > 0:
        normalized_result["runtime_state_version_before"] = previous_state_version
    next_state["last_result"] = normalized_result
    return next_state


def node_verify_authoritative_result(state: HarnessState) -> HarnessState:
    next_state: HarnessState = dict(state)
    if vex_binding_parameters(next_state) is None:
        return next_state
    decision = next_state.get("decision") or {}
    if normalize_action_id(decision.get("tool_name")) != "dismiss_spell":
        return next_state

    result = next_state.get("last_result")
    if not isinstance(result, dict) or not bool(result.get("success")):
        next_state["workflow_current_state"] = "pending_reveal"
        next_state["verified_transition"] = {
            "verified": False,
            "reason": "canonical_action_failed",
            "action_success": False,
            "action_error": str(result.get("error") or "")[:1000]
            if isinstance(result, dict)
            else "missing_action_result",
        }
        next_state["pending_intent"] = {}
        return next_state

    command = [
        drush_bin(),
        "dc:actor-harness-snapshot",
        str(next_state["campaign_id"]),
        str(next_state["actor_id"]),
        f"--event-cursor={int(next_state.get('last_event_cursor', 0))}",
    ]
    if int(next_state.get("character_id", 0)) > 0:
        command.append(f"--character-id={next_state['character_id']}")
    refreshed = run_json_command(command)
    previous_version = int((state.get("snapshot") or {}).get("state_version") or 0)
    refreshed_version = int(refreshed.get("state_version") or 0)
    invisible = workflow_has_condition(refreshed, {"invisible", "invisibility"})
    hidden = workflow_has_hidden_override(refreshed)
    verified = not invisible and not hidden and refreshed_version >= previous_version
    next_state["snapshot"] = refreshed
    next_state["verified_transition"] = {
        "verified": verified,
        "reason": (
            "invisibility_absent_after_dismissal"
            if verified
            else (
                "authoritative_invisibility_still_present"
                if invisible
                else "authoritative_hidden_override_still_present"
            )
        ),
        "state_version_before": previous_version,
        "state_version_after": refreshed_version,
        "action_success": bool(result.get("success")),
    }
    if verified:
        next_state["workflow_current_state"] = "revealed"
        next_state["pending_intent"] = {}
        next_state["pending_intent_reason"] = ""
    else:
        next_state["workflow_current_state"] = "pending_reveal"
        next_state["pending_intent"] = {}
        next_state["pending_intent_reason"] = "verification_failed"
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = "vex_reveal_verification_failed"
    return next_state


def node_commit_workflow_transition(state: HarnessState) -> HarnessState:
    next_state: HarnessState = dict(state)
    if vex_binding_parameters(next_state) is None:
        return next_state

    workflow_id = str(next_state.get("workflow_id") or VEX_WORKFLOW_ID)
    stance_summary = state.get("stance_summary") or {}
    behavioral_stance = (
        stance_summary.get("behavioral_stance")
        if isinstance(stance_summary.get("behavioral_stance"), dict)
        else {}
    )
    aggression_summary = next_state.get("aggression_summary") or {}
    disposition_summary = next_state.get("disposition_summary") or {}
    verified_transition = next_state.get("verified_transition") or {}
    compact_verification = {
        key: value
        for key, value in verified_transition.items()
        if key
        in {
            "verified",
            "reason",
            "state_version_before",
            "state_version_after",
            "action_success",
            "action_error",
        }
    }
    compact_stance = {
        "behavioral_stance": {
            key: value
            for key, value in behavioral_stance.items()
            if key in {"stance", "confidence", "reason"}
        }
    }
    compact_aggression = {
        key: value
        for key, value in aggression_summary.items()
        if key in {"state", "entry_authorized", "entry_blockers", "reason"}
    }
    compact_disposition = {
        key: value
        for key, value in disposition_summary.items()
        if key in {"label", "score", "source", "effective_label", "effective_score"}
    }
    workflow_state = {
        "flow_id": str(next_state.get("flow_id") or "actor_runtime_flow"),
        "workflow_id": workflow_id,
        "workflow_version": str(next_state.get("workflow_version") or VEX_WORKFLOW_VERSION),
        "workflow_current_state": str(next_state.get("workflow_current_state") or ""),
        "workflow_variables": dict(next_state.get("workflow_variables") or {}),
        "last_event_cursor": int(next_state.get("last_event_cursor", 0)),
        "processed_event_ids": list(next_state.get("processed_event_ids") or []),
        "pending_intent_reason": str(next_state.get("pending_intent_reason") or ""),
        "stance_summary": compact_stance,
        "aggression_summary": compact_aggression,
        "disposition_summary": compact_disposition,
        "verified_transition": compact_verification,
        "decision_id": str((next_state.get("decision") or {}).get("decision_id") or ""),
    }
    transition = {
        "event_type": (
            "actor_workflow_transition_verified"
            if bool(next_state.get("verified_transition", {}).get("verified"))
            else "actor_workflow_checkpoint"
        ),
        "flow_id": workflow_id,
        "from_state": str(next_state.get("workflow_state_before") or ""),
        "to_state": str(next_state.get("workflow_current_state") or ""),
        "trigger": str(next_state.get("event_type") or "actor_runtime_evaluation"),
        "event_cursor": int(next_state.get("last_event_cursor", 0)),
        "summary": {
            "stance_summary": compact_stance,
            "pending_intent_reason": str(next_state.get("pending_intent_reason") or ""),
            "decision_id": str((next_state.get("decision") or {}).get("decision_id") or ""),
            "verified_transition": compact_verification,
        },
    }
    command = [
        drush_bin(),
        "dc:actor-harness-workflow-state",
        str(next_state["campaign_id"]),
        str(next_state["actor_id"]),
        f"--flow-id={next_state.get('flow_id') or 'actor_runtime_flow'}",
        f"--payload={json.dumps(workflow_state, separators=(',', ':'))}",
        f"--event={json.dumps(transition, separators=(',', ':'))}",
    ]
    run_json_command(command)
    next_state["workflow_transition"] = transition
    next_state["workflow_state_before"] = str(next_state.get("workflow_current_state") or "")
    return next_state


def node_close_vex_turn(state: HarnessState) -> HarnessState:
    snapshot = state.get("snapshot") or {}
    game_state = snapshot.get("game_state") if isinstance(snapshot.get("game_state"), dict) else {}
    turn = game_state.get("turn") if isinstance(game_state.get("turn"), dict) else {}
    if normalize_action_id(turn.get("entity") or turn.get("actor_id")) not in workflow_actor_refs(state, snapshot):
        return dict(state)
    if "end_turn" not in extract_available_actions(snapshot):
        next_state: HarnessState = dict(state)
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = "vex_revealed_turn_close_unavailable"
        return next_state

    next_state = dict(state)
    next_state["decision"] = stamp_decision_metadata(
        state,
        create_tool_decision(
            "end_turn",
            {
                "type": "end_turn",
                "actor": state["actor_id"],
                "params": {"reason": "reveal_verified_close_turn"},
            },
            "reveal_verified_close_turn",
        ),
    )
    return node_execute_action(next_state)


def select_current_objective(snapshot: dict[str, Any]) -> dict[str, Any] | None:
    def normalize_objective_list(value: Any) -> list[dict[str, Any]]:
        if isinstance(value, str):
            try:
                value = json.loads(value)
            except json.JSONDecodeError:
                return []
        if isinstance(value, dict):
            value = [value]
        if not isinstance(value, list):
            return []

        normalized: list[dict[str, Any]] = []
        for item in value:
            if not isinstance(item, dict):
                continue
            # Phase-bucket shape: {"phase":1,"objectives":[...]}
            nested = item.get("objectives")
            if isinstance(nested, list):
                for objective in nested:
                    if isinstance(objective, dict):
                        normalized.append(objective)
                continue
            normalized.append(item)
        return normalized

    active_quests = snapshot.get("active_quests") or []
    for quest in active_quests:
        if not isinstance(quest, dict):
            continue
        # Standardize on current_objectives as the authoritative runtime objective feed.
        objective_candidates = normalize_objective_list(quest.get("current_objectives"))

        for objective in objective_candidates:
            if bool(objective.get("completed")):
                continue
            return {
                "quest_id": quest.get("quest_id"),
                "quest_instance_id": quest.get("quest_instance_id") or quest.get("quest_id"),
                "quest_name": quest.get("quest_name"),
                "objective": objective,
            }
    return build_default_storyline_objective(snapshot)


def validate_scripted_target_state(snapshot: dict[str, Any]) -> tuple[bool, str]:
    quest_context = snapshot.get("quest_context")
    if not isinstance(quest_context, list):
        return False, "scripted_target_state_missing_quest_context"

    quest_by_template: dict[str, dict[str, Any]] = {}
    for quest in quest_context:
        if not isinstance(quest, dict):
            continue
        template_id = str(quest.get("source_template_id") or "").strip()
        if template_id in SCRIPTED_TARGET_QUEST_TEMPLATES and template_id not in quest_by_template:
            quest_by_template[template_id] = quest

    missing_templates = [template_id for template_id in SCRIPTED_TARGET_QUEST_TEMPLATES if template_id not in quest_by_template]
    if missing_templates:
        return False, f"scripted_target_state_missing_quests:{','.join(missing_templates)}"

    incomplete_templates: list[str] = []
    for template_id in SCRIPTED_TARGET_QUEST_TEMPLATES:
        quest = quest_by_template[template_id]
        status = str(quest.get("status") or "").strip().lower()
        completed_at = quest.get("completed_at")
        if status != "completed" or not completed_at:
            incomplete_templates.append(template_id)

    if incomplete_templates:
        return False, f"scripted_target_state_incomplete:{','.join(incomplete_templates)}"

    return True, "scripted_target_state_complete"


def has_unresolved_active_quest(snapshot: dict[str, Any]) -> bool:
    active_quests = snapshot.get("active_quests") or []
    if not isinstance(active_quests, list):
        return False
    for quest in active_quests:
        if not isinstance(quest, dict):
            continue
        status = str(quest.get("status") or "").strip().lower()
        if status in {"active", "ready_for_turn_in"}:
            return True
    return False


def node_assess(state: HarnessState) -> HarnessState:
    status = str(state.get("run_status", "")).strip().lower()
    if status in {"blocked", "completed"}:
        next_state: HarnessState = dict(state)
        if vex_binding_parameters(next_state) is not None:
            next_state["run_status"] = status
        return next_state
    if vex_binding_parameters(state) is not None:
        next_state = dict(state)
        next_state["run_status"] = "completed"
        next_state["stop_reason"] = "actor_runtime_workflow_evaluation_complete"
        return next_state

    next_state: HarnessState = dict(state)
    snapshot = state.get("snapshot") or {}
    last_result = state.get("last_result")
    if isinstance(last_result, dict) and "success" in last_result and not bool(last_result.get("success")):
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = "invalid_execution:unsuccessful_tool_result"
        return next_state
    active_quests = snapshot.get("active_quests") or []
    if not isinstance(active_quests, list):
        raise RuntimeError("Snapshot active_quests is not a list.")

    current_objective = select_current_objective(snapshot)
    if (
        isinstance(current_objective, dict)
        and str(current_objective.get("quest_id")) == DEFAULT_STORYLINE_QUEST_ID
        and bool(state.get("scriptedtesting_complete", False))
        and not has_unresolved_active_quest(snapshot)
    ):
        current_objective = None

    if current_objective is None:
        if bool(state.get("scriptedtesting_complete", False)):
            target_state_complete, target_state_reason = validate_scripted_target_state(snapshot)
            if target_state_complete:
                next_state["run_status"] = "completed"
                next_state["stop_reason"] = target_state_reason
                return next_state
            next_state["run_status"] = "blocked"
            next_state["stop_reason"] = target_state_reason
            return next_state
        if bool(state.get("scriptedtesting_enabled", True)):
            next_state["run_status"] = "running"
            return next_state
        if has_unresolved_active_quest(snapshot):
            next_state["run_status"] = "blocked"
            next_state["stop_reason"] = "active_quest_missing_objectives"
            return next_state
        next_state["run_status"] = "completed"
        next_state["stop_reason"] = "no_open_objectives"
        return next_state

    if str(current_objective.get("quest_id")) == DEFAULT_STORYLINE_QUEST_ID:
        if int(state.get("default_storyline_seed_checks", -1)) == 0 and int(state.get("turn_count", 0)) > 0:
            # Allow one snapshot refresh after deterministic seed before unresolved stop.
            next_state["default_storyline_seed_checks"] = 1
            next_state["run_status"] = "running"
            return next_state
    else:
        next_state["default_storyline_seed_checks"] = -1

    if int(state.get("turn_count", 0)) >= int(state.get("max_turns", 0)):
        next_state["run_status"] = "blocked"
        next_state["stop_reason"] = "max_turns_reached"
        return next_state

    next_state["run_status"] = "running"
    return next_state


def node_notify_and_log_issue(state: HarnessState) -> HarnessState:
    issue_key = state["issue_key"]
    correlation_id = state["correlation_id"]
    reason = state.get("stop_reason", "unknown")
    snapshot = state.get("snapshot") or {}
    canonical_context = state.get("canonical_context") or {}
    decision = state.get("decision") or {}
    last_result = state.get("last_result") or {}

    issue_title = f"Actor harness blocked: {reason}"
    issue_body = {
        "timestamp": now_iso(),
        "correlation_id": correlation_id,
        "campaign_id": state.get("campaign_id"),
        "character_name": state.get("character_name"),
        "character_id": state.get("character_id"),
        "actor_id": state.get("actor_id"),
        "room_id": state.get("room_id"),
        "stop_reason": reason,
        "decision": decision,
        "last_result": last_result,
        "snapshot": snapshot,
        "canonical_context": canonical_context,
    }
    issue_summary = summarize_issue_payload(issue_body)

    ISSUE_LOG_DIR.mkdir(parents=True, exist_ok=True)
    issue_path = ISSUE_LOG_DIR / f"{issue_key}.json"
    issue_path.write_text(json.dumps(issue_body, indent=2) + "\n", encoding="utf-8")

    issue_summary_path = ISSUE_LOG_DIR / f"{issue_key}.summary.json"
    issue_summary_path.write_text(json.dumps(issue_summary, indent=2) + "\n", encoding="utf-8")

    next_state: HarnessState = dict(state)
    next_state["last_result"] = {
        "issue_title": issue_title,
        "issue_summary": issue_summary,
        "issue_path": str(issue_path),
        "issue_summary_path": str(issue_summary_path),
    }
    next_state["run_status"] = "blocked"
    return next_state


def route_after_decision(state: HarnessState) -> str:
    status = str(state.get("run_status", "")).strip().lower()
    if status == "blocked":
        return "notify_and_log_issue"
    if status == "completed":
        return "commit_workflow_transition" if vex_binding_parameters(state) is not None else END

    decision_type = normalize_action_id((state.get("decision") or {}).get("decision_type"))
    if decision_type == "tool":
        return "execute_action"
    return "assess"


def route_after_scriptedtesting(state: HarnessState) -> str:
    status = str(state.get("run_status", ""))
    if status == "blocked":
        return "notify_and_log_issue"
    if bool(state.get("scriptedtesting_complete", False)):
        return "decide"
    decision_type = normalize_action_id((state.get("decision") or {}).get("decision_type"))
    if decision_type == "tool":
        return "execute_action"
    return "notify_and_log_issue"


def route_after_assess(state: HarnessState) -> str:
    status = str(state.get("run_status", ""))
    if status == "running":
        return "snapshot"
    if status == "completed":
        return END
    return "notify_and_log_issue"


def build_graph():
    graph = StateGraph(HarnessState)
    graph.add_node("bootstrap", node_bootstrap)
    graph.add_node("load_workflow_state", node_load_workflow_state)
    graph.add_node("snapshot", node_snapshot)
    graph.add_node("resolve_actor_workflows", node_resolve_actor_workflows)
    graph.add_node("evaluate_triggers", node_evaluate_triggers)
    graph.add_node("evaluate_stance_gate", node_evaluate_stance_gate)
    graph.add_node("scriptedtesting", node_scriptedtesting)
    graph.add_node("decide", node_decide)
    graph.add_node("execute_action", node_execute_action)
    graph.add_node("verify_authoritative_result", node_verify_authoritative_result)
    graph.add_node("commit_workflow_transition", node_commit_workflow_transition)
    graph.add_node("close_vex_turn", node_close_vex_turn)
    graph.add_node("assess", node_assess)
    graph.add_node("notify_and_log_issue", node_notify_and_log_issue)

    graph.add_edge(START, "bootstrap")
    graph.add_edge("bootstrap", "load_workflow_state")
    graph.add_edge("load_workflow_state", "snapshot")
    graph.add_edge("snapshot", "resolve_actor_workflows")
    graph.add_edge("resolve_actor_workflows", "evaluate_triggers")
    graph.add_edge("evaluate_triggers", "evaluate_stance_gate")
    graph.add_edge("evaluate_stance_gate", "scriptedtesting")
    graph.add_conditional_edges("scriptedtesting", route_after_scriptedtesting)
    graph.add_conditional_edges("decide", route_after_decision)
    graph.add_edge("execute_action", "verify_authoritative_result")
    graph.add_edge("verify_authoritative_result", "commit_workflow_transition")
    graph.add_conditional_edges(
        "commit_workflow_transition",
        lambda graph_state: (
            "close_vex_turn"
            if str(graph_state.get("run_status", "")).strip().lower() == "blocked"
            else (
                "close_vex_turn"
                if bool(graph_state.get("verified_transition", {}).get("verified"))
                and normalize_action_id((graph_state.get("decision") or {}).get("tool_name")) == "dismiss_spell"
                else "assess"
            )
        ),
    )
    graph.add_conditional_edges(
        "close_vex_turn",
        lambda graph_state: "notify_and_log_issue"
        if str(graph_state.get("run_status", "")).strip().lower() == "blocked"
        else "assess",
    )
    graph.add_conditional_edges("assess", route_after_assess)
    graph.add_edge("notify_and_log_issue", END)
    return graph.compile()


def main() -> int:
    parser = argparse.ArgumentParser(description="Run LangGraph actor harness for Burasco quest play.")
    parser.add_argument("--character-name", default="Burasco")
    parser.add_argument("--uid", type=int, default=int(os.environ.get("HARNESS_OWNER_UID") or "0"), help="Owner UID for bootstrap campaign/character resolution.")
    parser.add_argument("--campaign-name", default=f"Burasco LangGraph Run {datetime.now(timezone.utc).strftime('%Y%m%d-%H%M%S')}")
    parser.add_argument("--max-turns", type=int, default=80)
    parser.add_argument("--campaign-id", type=int, default=0, help="Optional existing campaign id.")
    parser.add_argument("--character-id", type=int, default=0, help="Required if --campaign-id is set.")
    parser.add_argument("--actor-id", default="", help="Required if --campaign-id is set.")
    parser.add_argument("--flow-id", default="actor_runtime_flow", help="Registered actor LangGraph process flow.")
    parser.add_argument("--room-id", default="", help="Required if --campaign-id is set.")
    parser.add_argument("--event-type", default="", help="Runtime trigger event type.")
    parser.add_argument("--event-cursor", type=int, default=0, help="Runtime trigger event cursor.")
    parser.add_argument("--event-parameters", default="{}", help="Runtime trigger event parameters as a JSON object.")
    parser.add_argument("--skip-scriptedtesting", action="store_true", help="Skip scripted testing pre-routine and start autonomous harness immediately.")
    parser.add_argument("--scenario", choices=("default", "island"), default="default", help="Select the Burasco testing scenario.")
    parser.add_argument("--module-release-id", default="", help="Pinned published Island module release (required for --scenario=island).")
    args = parser.parse_args()
    enforce_actor_runtime_secret_boundary()

    if args.campaign_id > 0:
        if args.actor_id.strip() == "" or args.room_id.strip() == "":
            raise RuntimeError("--campaign-id requires --actor-id and --room-id.")
    elif args.uid <= 0:
        raise RuntimeError("Bootstrap mode requires --uid (or HARNESS_OWNER_UID).")
    if args.scenario == "island" and not args.module_release_id.strip():
        raise RuntimeError("Island scenario requires --module-release-id.")
    if args.scenario != "island" and args.module_release_id.strip():
        raise RuntimeError("--module-release-id requires --scenario=island.")
    try:
        event_parameters = json.loads(args.event_parameters)
    except json.JSONDecodeError as exc:
        raise RuntimeError(f"--event-parameters must be valid JSON: {exc}") from exc
    if not isinstance(event_parameters, dict):
        raise RuntimeError("--event-parameters must be a JSON object.")

    now_stamp = datetime.now(timezone.utc).strftime("%Y%m%d%H%M%S%f")
    correlation_id = f"langgraph-harness-{now_stamp}"
    issue_key = f"harness-{now_stamp}"
    initial_state: HarnessState = {
        "flow_id": args.flow_id.strip() or "actor_runtime_flow",
        "campaign_id": int(args.campaign_id),
        "campaign_name": args.campaign_name.strip(),
        "owner_uid": int(args.uid),
        "character_name": args.character_name.strip(),
        "character_id": int(args.character_id),
        "actor_id": args.actor_id.strip(),
        "room_id": args.room_id.strip(),
        "turn_count": 0,
        "max_turns": max(1, int(args.max_turns)),
        "run_status": "running",
        "correlation_id": correlation_id,
        "issue_key": issue_key,
        "scriptedtesting_enabled": not bool(args.skip_scriptedtesting),
        "scriptedtesting_complete": bool(args.skip_scriptedtesting),
        "scripted_step_index": 0,
        "scripted_pending_step_id": "",
        "module_release_id": args.module_release_id.strip(),
        "event_type": args.event_type.strip(),
        "event_parameters": event_parameters,
        "runtime_event_cursor": max(0, int(args.event_cursor)),
        "last_event_cursor": max(0, int(args.event_cursor)),
    }
    if initial_state["character_name"] == "":
        raise RuntimeError("--character-name cannot be empty.")
    if initial_state["campaign_name"] == "" and initial_state["campaign_id"] <= 0:
        raise RuntimeError("--campaign-name cannot be empty when creating a new campaign.")

    if args.scenario == "island":
        bootstrapped = node_bootstrap(initial_state)
        progress_state = bootstrapped

        def record_island_progress(updated: dict[str, Any]) -> None:
            nonlocal progress_state
            progress_state = updated

        try:
            final_state = run_island_scenario(
                bootstrapped, node_snapshot, node_execute_action, create_tool_decision,
                validate_tool_decision_contract, record_island_progress
            )
        except RuntimeError as exc:
            final_state = dict(progress_state)
            final_state["run_status"] = "blocked"
            final_state["stop_reason"] = str(exc)
    else:
        graph = build_graph()
        final_state = graph.invoke(initial_state)
    TRACE_LOG_DIR.mkdir(parents=True, exist_ok=True)
    trace_path = TRACE_LOG_DIR / f"{correlation_id}.json"
    trace_path.write_text(json.dumps(final_state, indent=2) + "\n", encoding="utf-8")
    print(json.dumps({"status": final_state.get("run_status"), "trace_path": str(trace_path), "state": final_state}, indent=2))
    return 0 if final_state.get("run_status") == "completed" else 1


if __name__ == "__main__":
    raise SystemExit(main())
