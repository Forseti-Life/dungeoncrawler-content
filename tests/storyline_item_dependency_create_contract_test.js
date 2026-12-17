/**
 * @file
 * Focused contract checks for Q10 item dependency create links.
 *
 * Run with: node tests/storyline_item_dependency_create_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

function sliceBetween(source, start, end) {
  const from = source.indexOf(start);
  if (from === -1) {
    return '';
  }
  const to = source.indexOf(end, from + start.length);
  return to === -1 ? '' : source.slice(from, to);
}

const helperBlock = sliceBetween(
  script,
  '        const itemCreateContext =',
  '        function refreshStorylineImagePanel()',
);
const helpers = new Function(
  'objectEditorTemplates',
  'draftId',
  'window',
  `${helperBlock}\nreturn { itemCreateHref, itemHasCanonicalRealization };`,
)({ itemCreate: '/definition/create/item' }, 'draft-123', {
  location: { origin: 'https://example.test', pathname: '/game-master/storyline-builder' },
});

const createAction = {
  action: 'create_item',
  item_id: 'rock-a',
  identity: 'interchangeable',
  demand: 7,
  purpose: 'Rocks for the bridge',
  task_id: 'task-bridge',
  objective_id: 'obj-collect',
  referring_path: '/process_flow/quests/0/tasks/1/objectives/0',
  required_by: [
    { item: 'rock-a', task_id: 'task-bridge', objective_id: 'obj-collect', required: 7, source: 'objective' },
    { task_id: 'task-quest', objective_id: '', required: '', source: 'quest' },
  ],
};
const dependencyRow = {
  item_id: 'rock-a',
  purpose: '',
  identity: 'interchangeable',
  demand: 7,
  dependent: true,
  required_by: createAction.required_by,
  create_action: createAction,
};

console.log('\n=== Storyline item dependency create links ===');

assert(
  helperBlock.includes('const itemHasCanonicalRealization = (row) =>')
    && helpers.itemHasCanonicalRealization({ canonical_state: 'canonical_realization' })
    && helpers.itemHasCanonicalRealization({ canonical_item: { item_id: 'rock-a', valid: true } })
    && helpers.itemHasCanonicalRealization({ missing_definition: false })
    && !helpers.itemHasCanonicalRealization({ canonical_state: 'missing_definition' })
    && !helpers.itemHasCanonicalRealization({ draft_spec_present: true, missing_definition: false })
    && !helpers.itemHasCanonicalRealization(null),
  'canonical realization is distinguished from missing or draft-only item specs',
);

const prefilled = new URL(helpers.itemCreateHref(
  'rock-a',
  '',
  '',
  'quest-1',
  true,
  dependencyRow,
));
assert(
  prefilled.searchParams.get('item_id') === 'rock-a'
    && prefilled.searchParams.get('name') === 'Rocks for the bridge'
    && prefilled.searchParams.get('description') === 'Rocks for the bridge'
    && prefilled.searchParams.get('item_type') === 'quest_item',
  'create links prefill the missing dependency name and purpose from create_action when the row purpose is blank',
);

assert(
  prefilled.searchParams.get('identity') === 'interchangeable'
    && prefilled.searchParams.get('demand') === '7'
    && prefilled.searchParams.get('task_id') === 'task-bridge'
    && prefilled.searchParams.get('objective_id') === 'obj-collect'
    && prefilled.searchParams.get('referring_path') === '/process_flow/quests/0/tasks/1/objectives/0'
    && prefilled.searchParams.get('required_by') === 'task-bridge:obj-collect,task-quest',
  'create links carry dependency identity, demand, objective, path, task, and required-by context',
);

const destination = new URL(prefilled.searchParams.get('destination'), 'https://example.test');
assert(
  destination.pathname === '/game-master/storyline-builder'
    && destination.searchParams.get('draft_id') === 'draft-123'
    && destination.searchParams.get('objective_id') === 'obj-collect'
    && destination.searchParams.get('task_id') === 'task-bridge'
    && destination.searchParams.get('referring_path') === '/process_flow/quests/0/tasks/1/objectives/0',
  'create links resolve back to the original objective in the draft after saving',
);

const rowPurposeWins = new URL(helpers.itemCreateHref(
  'rock-a',
  'Bridge Rock',
  'Row purpose wins',
  '',
  true,
  dependencyRow,
));
assert(
  rowPurposeWins.searchParams.get('description') === 'Row purpose wins'
    && rowPurposeWins.searchParams.get('name') === 'Bridge Rock',
  'row purpose and name remain authoritative when present',
);

const directAction = new URL(helpers.itemCreateHref('rock-a', '', '', '', true, createAction));
assert(
  directAction.searchParams.get('identity') === 'interchangeable'
    && directAction.searchParams.get('demand') === '7'
    && directAction.searchParams.get('objective_id') === 'obj-collect',
  'create links accept a bare create_action payload as well as a hierarchy row',
);

const refreshBlock = sliceBetween(script, 'const pendingItemDependency = (id) => {', 'const itemCreateAvailable = (id)');
assert(
  refreshBlock.includes('itemHasCanonicalRealization(row)')
    && refreshBlock.includes("action.action || '') === 'create_item'"),
  'pending dependency detection reads create_action and ignores already-resolved items',
);

const renderBlock = sliceBetween(
  script,
  "if (object.kind === 'item' && (isDraftScopedObjectId(object.id) || pendingItemIds.has(object.id))) {",
  'const link = document.createElement(\'a\');',
);
assert(
  renderBlock.includes('const itemRow = itemRows.get(object.id);')
    && renderBlock.includes('if (!itemHasCanonicalRealization(itemRow)) {')
    && renderBlock.includes('itemCreateHref(object.id, object.name, object.purpose, object.questId, true, itemRow)'),
  'canonical realization suppresses create links and pending placeholders in favor of the normal item link',
);

assert(
  (script.match(/editor-page__linked-create/g) || []).length === 1
    && (script.match(/const createHref = dependency/g) || []).length === 1
    && script.includes('pendingItemDependency(object.id) && itemCreateAvailable(object.id)'),
  'one reconciled item create-link path remains with no duplicate create route',
);

process.exitCode = failed ? 1 : 0;
