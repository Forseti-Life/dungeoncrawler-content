import importlib.util
import sys
import unittest
from pathlib import Path
from unittest.mock import patch


RUNNER_PATH = Path(__file__).resolve().parents[1] / "langgraph-actor-harness-run.py"
SPEC = importlib.util.spec_from_file_location("actor_harness_runner", RUNNER_PATH)
runner = importlib.util.module_from_spec(SPEC)
sys.modules[SPEC.name] = runner
SPEC.loader.exec_module(runner)


class VexLangGraphWorkflowTest(unittest.TestCase):
    def vex_state(self):
        actor_entity = {
            "entity_ref": {"content_id": runner.VEX_ACTOR_ID},
            "state": {
                "conditions": [
                    {
                        "condition_type": "invisible",
                        "source_spell_id": "invisibility",
                    }
                ]
            },
        }
        return {
            "campaign_id": 42,
            "actor_id": "vex-runtime",
            "flow_id": "actor_runtime_flow",
            "workflow_id": runner.VEX_WORKFLOW_ID,
            "workflow_version": runner.VEX_WORKFLOW_VERSION,
            "workflow_current_state": "observing_invisible",
            "workflow_variables": {},
            "processed_event_ids": [],
            "workflow_bindings": [
                {
                    "scope": "actor",
                    "scope_id": runner.VEX_ACTOR_ID,
                    "flow_id": runner.VEX_WORKFLOW_ID,
                    "flow_version": runner.VEX_WORKFLOW_VERSION,
                    "parameters": {
                        "partner_actor_id": runner.VEX_PARTNER_ID,
                        "threshold": 3,
                    },
                }
            ],
            "snapshot": {
                "phase": "exploration",
                "event_cursor": 0,
                "state_version": 7,
                "new_events": [],
                "actor_entity": actor_entity,
            },
            "run_status": "running",
            "turn_count": 0,
            "correlation_id": "vex-test",
        }

    def add_exchange(self, state, cursor):
        state = dict(state)
        state["event_type"] = "room_chat_completed_exchange"
        state["runtime_event_cursor"] = cursor
        state["event_parameters"] = {
            "event_id": f"exchange-{cursor}",
            "actor_id": runner.VEX_PARTNER_ID,
            "target_actor_id": "pc-1",
            "completed": True,
        }
        return runner.node_evaluate_triggers(state)

    def test_three_unique_exchanges_stage_once(self):
        state = self.vex_state()
        state = self.add_exchange(state, 1)
        state = self.add_exchange(state, 1)
        self.assertEqual(state["workflow_variables"]["completed_exchanges"], 1)
        state = self.add_exchange(state, 2)
        state = self.add_exchange(state, 3)

        self.assertEqual(state["workflow_variables"]["completed_exchanges"], 3)
        self.assertEqual(state["workflow_current_state"], "pending_reveal")

    def test_non_player_message_does_not_count_as_exchange(self):
        state = self.vex_state()
        state["event_type"] = "room_chat_completed_exchange"
        state["runtime_event_cursor"] = 1
        state["event_parameters"] = {
            "event_id": "gm-entry-message",
            "actor_id": runner.VEX_PARTNER_ID,
            "target_actor_id": "system",
            "completed": True,
        }

        state = runner.node_evaluate_triggers(state)

        self.assertEqual(state["workflow_variables"]["completed_exchanges"], 0)

    def test_incompatible_stance_defers_with_durable_reason(self):
        state = self.vex_state()
        state["workflow_current_state"] = "pending_reveal"
        state["stance_summary"] = {"behavioral_stance": {"stance": "self_preserve"}}
        state["snapshot"].update(
            {
                "phase": "encounter",
                "game_state": {"turn": {"entity": "vex-runtime"}},
                "available_actions": ["dismiss_spell"],
            }
        )

        state = runner.node_evaluate_stance_gate(state)

        self.assertEqual(state["pending_intent_reason"], "stance_deferred:self_preserve")
        self.assertNotIn("pending_intent", state)

    def test_deferred_initiative_turn_closes_canonically(self):
        state = self.vex_state()
        state["workflow_current_state"] = "pending_reveal"
        state["snapshot"].update(
            {
                "phase": "encounter",
                "game_state": {"turn": {"entity": "vex-runtime"}},
                "available_actions": ["end_turn"],
            }
        )
        state["stance_summary"] = {
            "behavioral_stance": {"stance": "self_preserve"}
        }
        state = runner.node_evaluate_stance_gate(state)
        state = runner.node_decide(state)

        self.assertEqual(state["decision"]["tool_name"], "end_turn")

    def test_compatible_stance_produces_canonical_dismissal(self):
        state = self.vex_state()
        state["workflow_current_state"] = "pending_reveal"
        state["stance_summary"] = {"behavioral_stance": {"stance": "observe"}}
        state["snapshot"].update(
            {
                "phase": "encounter",
                "game_state": {"turn": {"entity": "vex-runtime"}},
                "available_actions": ["dismiss_spell"],
            }
        )
        state = runner.node_evaluate_stance_gate(state)
        state = runner.node_decide(state)

        self.assertEqual(state["decision"]["tool_name"], "dismiss_spell")
        self.assertEqual(
            state["decision"]["tool_payload"]["params"]["spell_id"],
            "invisibility",
        )

    def test_action_submission_is_preceded_by_durable_checkpoint(self):
        state = self.vex_state()
        state["workflow_current_state"] = "reveal_requested"
        state["decision"] = {
            "decision_id": "decision-1",
            "tool_name": "dismiss_spell",
            "tool_payload": {
                "type": "dismiss_spell",
                "actor": "vex-runtime",
                "params": {"spell_id": "invisibility"},
            },
            "reason": "vex_cloaked_observer_reveal_gate",
        }
        state["snapshot"]["available_actions"] = ["dismiss_spell"]

        commands = []

        def execute(command):
            commands.append(command)
            if "dc:actor-harness-workflow-state" in command:
                return {}
            return {"success": True, "state_version": 8}

        with patch.object(runner, "run_json_command", side_effect=execute):
            state = runner.node_execute_action(state)

        self.assertEqual(len(commands), 2)
        self.assertIn("dc:actor-harness-workflow-state", commands[0])
        self.assertIn("dc:actor-harness-action", commands[1])
        self.assertTrue(state["last_result"]["success"])

    def test_success_commits_only_after_authoritative_verification(self):
        state = self.vex_state()
        state["workflow_current_state"] = "reveal_requested"
        state["decision"] = {
            "decision_id": "decision-1",
            "tool_name": "dismiss_spell",
        }
        state["last_result"] = {"success": True, "state_version": 8}
        refreshed = {
            "success": True,
            "phase": "encounter",
            "state_version": 8,
            "event_cursor": 3,
            "new_events": [],
            "actor_entity": {
                "entity_ref": {"content_id": runner.VEX_ACTOR_ID},
                "state": {"conditions": []},
            },
        }

        with patch.object(runner, "run_json_command", return_value=refreshed):
            state = runner.node_verify_authoritative_result(state)

        self.assertTrue(state["verified_transition"]["verified"])
        self.assertEqual(state["workflow_current_state"], "revealed")

        refreshed["actor_entity"]["state"]["conditions"] = [
            {"condition_type": "invisible"}
        ]
        state = self.vex_state()
        state["workflow_current_state"] = "reveal_requested"
        state["decision"] = {
            "decision_id": "decision-2",
            "tool_name": "dismiss_spell",
        }
        state["last_result"] = {"success": True, "state_version": 8}
        with patch.object(runner, "run_json_command", return_value=refreshed):
            state = runner.node_verify_authoritative_result(state)
        self.assertFalse(state["verified_transition"]["verified"])
        self.assertEqual(state["workflow_current_state"], "pending_reveal")

    def test_restart_reconciles_successful_prior_action_without_replay(self):
        state = self.vex_state()
        state["workflow_current_state"] = "reveal_requested"
        state["snapshot"]["actor_entity"]["state"]["conditions"] = []

        state = runner.node_evaluate_triggers(state)

        self.assertEqual(state["workflow_current_state"], "revealed")
        self.assertTrue(state["verified_transition"]["verified"])
        self.assertFalse(state["pending_intent"])

    def test_verified_reveal_closes_initiative_turn_without_speech(self):
        state = self.vex_state()
        state["workflow_current_state"] = "revealed"
        state["verified_transition"] = {"verified": True}
        state["snapshot"].update(
            {
                "phase": "encounter",
                "available_actions": ["end_turn"],
                "game_state": {"turn": {"entity": "vex-runtime"}},
            }
        )
        commands = []

        def execute(command):
            commands.append(command)
            if "dc:actor-harness-workflow-state" in command:
                return {}
            return {"success": True, "state_version": 9}

        with patch.object(runner, "run_json_command", side_effect=execute):
            state = runner.node_close_vex_turn(state)

        self.assertIn("dc:actor-harness-action", commands[-1])
        self.assertEqual(state["decision"]["tool_name"], "end_turn")
        self.assertNotEqual(state["decision"]["tool_name"], "talk")

    def test_replayed_revealed_event_is_noop(self):
        state = self.vex_state()
        state["workflow_current_state"] = "revealed"
        state["processed_event_ids"] = ["clean-vex-exchange-3"]
        state["snapshot"]["actor_entity"]["state"]["conditions"] = []
        state["snapshot"]["actor_entity"]["state"].pop("hidden", None)
        state["event_type"] = "room_chat_completed_exchange"
        state["runtime_event_cursor"] = 3
        state["event_parameters"] = {
            "event_id": "clean-vex-exchange-3",
            "actor_id": runner.VEX_PARTNER_ID,
            "target_actor_id": "character:7",
            "completed": True,
        }

        state = runner.node_evaluate_triggers(state)
        state = runner.node_decide(state)

        self.assertEqual(state["stop_reason"], "duplicate_or_noop_workflow_event")
        self.assertNotIn("decision", state)

    def test_hidden_actor_without_dismissible_condition_blocks_loudly(self):
        state = self.vex_state()
        state["snapshot"]["actor_entity"]["state"]["conditions"] = []
        state["snapshot"]["actor_entity"]["state"]["hidden"] = True

        state = runner.node_evaluate_triggers(state)

        self.assertEqual(state["run_status"], "blocked")
        self.assertEqual(state["stop_reason"], "vex_invisibility_contract_missing")


if __name__ == "__main__":
    unittest.main()
