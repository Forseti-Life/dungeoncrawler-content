/**
 * @file
 * Focused contract checks for the unified quest model in Storyline Builder.
 *
 * Run with: node tests/storyline_quest_model_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const controller = fs.readFileSync(path.resolve(__dirname, '../src/Controller/GmStorylineBuilderController.php'), 'utf8');
const libraries = fs.readFileSync(path.resolve(__dirname, '../dungeoncrawler_content.libraries.yml'), 'utf8');

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

function jsCollectionKeys(collection) {
  const match = script.match(new RegExp(`${collection}: \\[([^\\]]+)\\]`));
  return match ? [...match[1].matchAll(/'([^']+)'/g)].map((item) => item[1]) : [];
}

function controllerTemplate(collection) {
  const match = controller.match(new RegExp(`<template data-row-template="${collection}">([\\s\\S]*?)</template>`));
  return match ? match[1] : '';
}

function controllerTemplateFields(collection) {
  return [...controllerTemplate(collection).matchAll(/data-col-field="([^"]+)"/g)].map((item) => item[1]);
}

function hasSameMembers(left, right) {
  return left.length === right.length && left.every((value) => right.includes(value));
}

console.log('\n=== Storyline Builder unified quest model ===');

assert(
  script.includes('function parseApproachReveal(text)')
    && script.includes('function formatApproachReveal(reveal)')
    && script.includes('function createIdentifierAllocator(existing = [])')
    && script.includes('parseApproachReveal(revealText)')
    && script.includes('formatApproachReveal(approach?.reveal_when)'),
  'builder has unified approach helpers for discovery reveals and identifier allocation',
);

assert(
  hasSameMembers(jsCollectionKeys('task_entries'), ['task_id', 'goal_id', 'chapter_id', 'scene_id', 'status', 'goal_text', 'gm_notes', 'unlocks_to', 'prerequisite_mode'])
    && !jsCollectionKeys('task_entries').includes('open_resolution'),
  'task collection stages goal fields and drops legacy open_resolution',
);

assert(
  hasSameMembers(jsCollectionKeys('approach_entries'), ['approach_id', 'task_id', 'label', 'visibility', 'outcome_label', 'reveal_when', 'objective_ids', 'reward_xp', 'reward_gold', 'target_task_id', 'target_scene_id', 'terminal', 'decision_choice_id']),
  'approach collection stages every unified way field without legacy approach_* inputs',
);

assert(
  jsCollectionKeys('branch_choice_entries').includes('approach_id')
    && jsCollectionKeys('objective_entries').includes('approach_id')
    && jsCollectionKeys('objective_entries').includes('location_id'),
  'choices and objectives stage cross-links and explicit location ids',
);

assert(
  ['task_entries', 'approach_entries', 'branch_choice_entries', 'objective_entries'].every((collection) => {
    const jsKeys = jsCollectionKeys(collection);
    const templateFields = controllerTemplateFields(collection);
    return jsKeys.length > 0
      && templateFields.length > 0
      && jsKeys.every((key) => templateFields.includes(key))
      && templateFields.every((key) => jsKeys.includes(key));
  }),
  'controller row templates match builder collection fields exactly',
);

assert(
  controller.includes('data-collection="approach_entries"')
    && controller.includes('data-rows="approach_entries"')
    && controller.includes('data-row-template="approach_entries"')
    && controller.includes('data-add-row="approach_entries"')
    && controllerTemplate('task_entries').includes('<input type="hidden" data-col-field="goal_id">')
    && controllerTemplate('branch_choice_entries').includes('<input type="hidden" data-col-field="approach_id">')
    && controllerTemplate('objective_entries').includes('<input type="hidden" data-col-field="location_id">')
    && controllerTemplate('objective_entries').includes('<input type="hidden" data-col-field="approach_id">'),
  'controller renders the unified approach collection and hidden cross-link fields',
);

assert(
  [
    'open_resolution',
    'objective_completion_criteria',
    'approach_visibility',
    'approach_outcome_label',
    'approach_reveal',
    'approach_objective_ids',
    'approach_reward_xp',
    'approach_reward_gold',
    'legacyToCollection',
    'parseLegacyDelimitedRows',
  ].every((legacyKey) => !script.includes(legacyKey) && !controller.includes(legacyKey)),
  'builder and controller contain no legacy quest-model read or write paths',
);

assert(
  [
    '{$trigger_type_options}',
    '{$trigger_interaction_options}',
    '{$environment_target_type_options}',
    '{$storyline_target_type_options}',
    '{$storyline_operation_options}',
    '{$actor_interaction_options}',
  ].every((placeholder) => controller.includes(placeholder)),
  'controller choice and effect option placeholders remain intact',
);

assert(
  script.includes("schema_version: 'journal-model-v1'")
    && script.includes("completion: 'any_approach'")
    && script.includes('approaches: [],')
    && script.includes('objective_ids: objectiveIds,')
    && script.includes('const objectiveIds = parseCommaList(approach.objective_ids);')
    && script.includes('rewards.xp = Number(approach.reward_xp);')
    && script.includes('rewards.gold = Number(approach.reward_gold);')
    && script.includes('decision_choice_id: approach.decision_choice_id || null,')
    && script.includes('...(choice.approach_id ? { approach_id: choice.approach_id } : {}),')
    && script.includes('...(String(choice.trigger_when || \'\').trim() ? { when: JSON.parse(choice.trigger_when) } : {}),')
    && script.includes('const { staged_approach_id: stagedApproachId, ...fields } = objective;')
    && script.includes("task_id: objectiveOwner.get(objective.objective_id) || fields.task_id || '',")
    && script.includes('              objectives,'),
  'builder emits only the unified journal-model-v1 quest, way and objective shape',
);

assert(
  script.includes('const objectiveList = Array.isArray(payload?.process_flow?.objectives)')
    && script.includes('(Array.isArray(task?.approaches) ? task.approaches : []).forEach((approach) => {')
    && script.includes('goal_id: task?.goal?.goal_id || \'\',')
    && script.includes('goal_text: task?.goal?.text || \'\',')
    && script.includes('(Array.isArray(task?.approaches) ? task.approaches : []).map((approach) => ({')
    && script.includes('reveal_when: formatApproachReveal(approach?.reveal_when),')
    && script.includes('reward_xp: String(approach?.rewards?.xp ?? \'\'),')
    && script.includes('reward_gold: String(approach?.rewards?.gold ?? \'\'),')
    && script.includes('trigger_when: choice?.trigger?.when ? JSON.stringify(choice.trigger.when) : \'\',')
    && script.includes('approach_id: objectiveApproach.get(objective?.objective_id || \'\') || \'\',')
    && script.includes("} else if (collection !== 'approach_entries') {"),
  'builder hydrates quests, ways, objectives and choices from the unified payload only',
);

assert(
  script.includes("const approachRows = outlineRows('approach_entries');")
    && script.includes("const objectiveRows = outlineRows('objective_entries');")
    && script.includes("'This goal has no way of achieving it. Add a way.'")
    && script.includes("'Players start with no known way forward. Make one way known.'")
    && script.includes("'This quest has no objectives. Add at least one objective in the Objectives list.'")
    && script.includes('objective:ID or event:TYPE:REF')
    && script.includes("outlineButton('Add a way'")
    && script.includes("outlineButton('Make this a way of achieving the goal'"),
  'quest outline reviews goals, ways, objectives and ways-of-achieving conversions',
);

assert(
  script.includes("['task_entries', 'approach_entries', 'objective_entries', 'branch_choice_entries', 'branch_actor_effect_entries', 'branch_environment_effect_entries', 'branch_storyline_effect_entries'].forEach((collection) => {")
    && script.includes('new MutationObserver(scheduleQuestOutline).observe(target, { childList: true });')
    && script.includes("wizard.addEventListener('change', scheduleQuestOutline);"),
  'quest outline stays synchronized with unified collection edits',
);

assert(
  /gm-storyline-builder:\s*\n\s+version:\s+20261223-placement-validation-prompts-1\b/.test(libraries),
  'builder asset version reflects the unified quest model rewrite',
);

process.exitCode = failed ? 1 : 0;
