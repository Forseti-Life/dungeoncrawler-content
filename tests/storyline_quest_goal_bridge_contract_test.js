/**
 * @file
 * Contract checks for the builder side of the quest goal bridge (Q07).
 *
 * Run with: node tests/storyline_quest_goal_bridge_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const controller = fs.readFileSync(path.resolve(__dirname, '../src/Controller/GmStorylineBuilderController.php'), 'utf8');

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

function sliceBetween(start, end) {
  const from = script.indexOf(start);
  const to = script.indexOf(end, from + start.length);
  if (from === -1 || to === -1) {
    return '';
  }
  return script.slice(from, to);
}

function controllerTemplate(collection) {
  const match = controller.match(new RegExp(`<template data-row-template="${collection}">([\\s\\S]*?)</template>`));
  return match ? match[1] : '';
}

console.log('\n=== Storyline Builder quest goal bridge contract ===');

assert(
  script.includes("const { goal_id: goalId, goal_text: goalText, gm_notes: gmNotes, unlocks_to: leadsTo, prerequisite_mode: rejoin, ...rest } = task;")
    && script.includes("...(String(leadsTo || '').trim() ? { unlocks_to: String(leadsTo).split(',').map((id) => id.trim()).filter(Boolean) } : {}),")
    && script.includes('...(goalText ? {')
    && script.includes('goal_id: goalId || `goal-${taskId}`,')
    && script.includes('text: goalText,')
    && script.includes("completion: 'any_approach',")
    && script.includes('approaches: [],')
    && !script.includes('unlock_condition')
    && !/\.unlocks_to\s*=/.test(script),
  'task rows emit authored goal, authored unlocks_to only, and an empty approaches list without synthesizing unlock_condition',
);

const approachFilter = sliceBetween(
  'approachEntries\n            .filter(',
  '.forEach(({ item: approach, row }) => {',
);
assert(
  approachFilter
    && [
      'approach_id',
      'task_id',
      'label',
      'visibility',
      'outcome_label',
      'reveal_when',
      'objective_ids',
      'reward_xp',
      'reward_gold',
      'target_task_id',
      'target_scene_id',
      'decision_choice_id',
    ].every((key) => approachFilter.includes(`'${key}',`))
    && approachFilter.includes("approach[key] !== ''")
    && script.includes('const task = taskById.get(approach.task_id);')
    && script.includes('if (!task) {\n                return;\n              }')
    && script.includes('approachIdFor(approach.label || `${task.task_id}-way`, `${task.task_id}-way`);'),
  'approach rows are emitted only when non-blank and owned by an existing quest task',
);

const emittedBlock = sliceBetween('const emitted = {', 'resolvedApproaches.push({');
assert(
  emittedBlock
    && [
      'approach_id,',
      'label: approach.label,',
      'visibility: approach.visibility,',
      'outcome_label: approach.outcome_label,',
      'objective_ids: objectiveIds,',
      '...(revealWhen ? { reveal_when: revealWhen } : {}),',
      '...(rewards ? { rewards } : {}),',
      'target_task_id: approach.target_task_id,',
      'target_scene_id: approach.target_scene_id,',
      "terminal: approach.terminal === 'true',",
      'decision_choice_id: approach.decision_choice_id || null,',
    ].every((line) => emittedBlock.includes(line)),
  'emitted ways carry label, visibility, outcome_label, objective_ids, targets, terminal, decision_choice_id, and optional reveal/rewards',
);

const rewardsBlock = sliceBetween(
  'const savedRewards = rowSource.get(row)?.rewards;',
  'const revealText = String(approach.reveal_when || \'\').trim();',
);
assert(
  rewardsBlock
    && rewardsBlock.includes('rewards = { ...(savedRewards || {}) };')
    && rewardsBlock.includes('rewards.xp = Number(approach.reward_xp);')
    && rewardsBlock.includes('delete rewards.xp;')
    && rewardsBlock.includes('rewards.gold = Number(approach.reward_gold);')
    && rewardsBlock.includes('delete rewards.gold;')
    && rewardsBlock.includes("if (!Object.hasOwn(rewards, 'items')) {")
    && rewardsBlock.includes('rewards.items = [];')
    && !rewardsBlock.includes('reduce(')
    && !rewardsBlock.includes('resolvedApproaches'),
  'each way builds its own rewards from its own row without unioning rewards across ways',
);

const claimBlock = sliceBetween(
  'resolvedApproaches.forEach((entry) => {\n            if (!entry.stagedId) {',
  'const objectiveOwner = new Map();',
);
assert(
  claimBlock
    && claimBlock.includes('objective.staged_approach_id === entry.stagedId')
    && claimBlock.includes('!entry.objectiveIds.includes(objective.objective_id)')
    && claimBlock.includes('entry.objectiveIds.push(objective.objective_id);'),
  'staged objectives are claimed by exactly the way that created them without duplicate ids',
);

const objectiveBlock = sliceBetween('const objectiveOwner = new Map();', 'const approachById = new Map(');
assert(
  objectiveBlock
    && objectiveBlock.includes('if (!objectiveOwner.has(objectiveId)) {')
    && objectiveBlock.includes('objectiveOwner.set(objectiveId, entry.task.task_id);')
    && objectiveBlock.includes('const { staged_approach_id: stagedApproachId, ...fields } = objective;')
    && objectiveBlock.includes("task_id: objectiveOwner.get(objective.objective_id) || fields.task_id || '',")
    && objectiveBlock.includes("if (row.type === '') {")
    && objectiveBlock.includes('delete row.type;')
    && objectiveBlock.includes('entry.task.approaches.push(entry.approach);'),
  'flat objectives resolve task_id from their claiming way first, keep explicit task_id otherwise, and strip staging fields',
);

const linkBlock = sliceBetween('const approachById = new Map(', 'return {\n            schema_version');
assert(
  script.includes('...(choice.approach_id ? { approach_id: choice.approach_id } : {}),')
    && linkBlock
    && linkBlock.includes('approachById.forEach((approach) => {')
    && linkBlock.includes('const linkedChoice = approach.decision_choice_id')
    && linkBlock.includes('? choiceById.get(approach.decision_choice_id)')
    && linkBlock.includes('if (linkedChoice && !linkedChoice.approach_id) {')
    && linkBlock.includes('linkedChoice.approach_id = approach.approach_id;')
    && linkBlock.includes('branchChoices.forEach((choice) => {')
    && linkBlock.includes('const linkedApproach = choice.approach_id')
    && linkBlock.includes('? approachById.get(choice.approach_id)')
    && linkBlock.includes('if (linkedApproach && !linkedApproach.decision_choice_id) {')
    && linkBlock.includes('linkedApproach.decision_choice_id = choice.choice_id;'),
  'decision rows link via approach_id and the builder resolves the way/choice link in both directions',
);

assert(
  script.includes("const linkedChoice = choiceRows.find((row) => rowValue(row, 'choice_id') === linkedChoiceId);")
    && script.includes("} else if (rowValue(linkedChoice, 'approach_id') !== wayId) {")
    && script.includes("const linkedWay = ways.find((row) => rowValue(row, 'approach_id') === approachId);")
    && script.includes("} else if (rowValue(linkedWay, 'decision_choice_id') !== rowValue(choiceRow, 'choice_id')) {")
    && script.includes("if (linkedChoice) setRowValue(linkedChoice, 'approach_id', '');")
    && script.includes("setRowValue(wayRow, 'decision_choice_id', '');"),
  'quest outline flags one-sided decision links and unlink clears both sides',
);

assert(
  script.includes('const objectiveList = Array.isArray(payload?.process_flow?.objectives)')
    && script.includes('(Array.isArray(task?.approaches) ? task.approaches : []).forEach((approach) => {')
    && script.includes('(Array.isArray(task?.approaches) ? task.approaches : []).map((approach) => ({')
    && script.includes('decision_choice_id: approach?.decision_choice_id || \'\',')
    && script.includes('approach_id: choice?.approach_id || \'\',')
    && script.includes('approach_id: objectiveApproach.get(objective?.objective_id || \'\') || \'\',')
    && script.includes('unlocks_to: Array.isArray(task?.unlocks_to) ? task.unlocks_to.join(\', \') : (task?.unlocks_to || \'\'),'),
  'hydration reads ways, decision links, objectives, and authored unlocks from the unified payload only',
);

const schemaCount = (script.match(/schema_version: 'journal-model-v1'/g) || []).length;
const completionCount = (script.match(/completion: 'any_approach'/g) || []).length;
const pushApproachIndex = script.indexOf('entry.task.approaches.push(entry.approach);');
const approachMapIndex = script.indexOf('const approachById = new Map(');
const forwardLinkIndex = script.indexOf('const linkedChoice = approach.decision_choice_id');
const reverseLinkIndex = script.indexOf('const linkedApproach = choice.approach_id');
assert(
  schemaCount === 1
    && completionCount === 1
    && script.includes('objectives,\n              conflicts:')
    && pushApproachIndex > -1
    && approachMapIndex > pushApproachIndex
    && forwardLinkIndex > approachMapIndex
    && reverseLinkIndex > forwardLinkIndex,
  'payload shape is deterministic: single journal-model-v1 producer, flat objectives in process_flow, ways attached before link resolution',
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
    'unlock_condition',
  ].every((legacyKey) => !script.includes(legacyKey) && !controller.includes(legacyKey)),
  'builder and controller contain no legacy quest goal or approach writers',
);

assert(
  controllerTemplate('approach_entries').includes('<input type="hidden" data-col-field="decision_choice_id">')
    && controllerTemplate('approach_entries').includes('<input type="hidden" data-col-field="terminal">')
    && controllerTemplate('approach_entries').includes('<input type="hidden" data-col-field="target_scene_id">')
    && controllerTemplate('approach_entries').includes('<input type="hidden" data-col-field="task_id">')
    && controllerTemplate('branch_choice_entries').includes('<input type="hidden" data-col-field="approach_id">')
    && controller.includes('A way links to a decision choice only when both point at each other.')
    && controller.includes('Each way belongs to one quest'),
  'controller exposes the hidden way/choice bridge fields and states the mutual link contract',
);

process.exitCode = failed ? 1 : 0;
