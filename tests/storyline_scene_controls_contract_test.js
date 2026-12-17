/**
 * @file
 * Focused contract checks for Storyline Builder Q16 scene controls.
 *
 * Run with: node tests/storyline_scene_controls_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const css = fs.readFileSync(path.resolve(__dirname, '../css/gm-storyline-builder.css'), 'utf8');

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

console.log('\n=== Storyline Builder Q16 scene controls ===');

const managerBlock = sliceBetween(script, '// Q16 chapter and scene manager:', 'function renderQuestOutline()');
const outlineBlock = sliceBetween(script, 'function renderQuestOutline()', 'let questOutlineTimer = null;');
const triggerBlock = sliceBetween(managerBlock, 'const SCENE_TRIGGER_CHOICES = [', '];');

assert(managerBlock.includes("setAttribute('data-chapter-scene-manager', '')"), 'chapter/scene manager is mounted in the builder');
assert(
  managerBlock.includes('chapterRowsOf') && managerBlock.includes('sceneRowsOf'),
  'manager reads chapters and scenes from the row collections',
);

['add-chapter', 'rename-chapter', 'move-chapter-up', 'move-chapter-down', 'delete-chapter', 'reassign-delete', 'add-scene', 'move-scene-up', 'move-scene-down', 'delete-scene']
  .forEach((action) => {
    assert(managerBlock.includes(`'${action}'`), `manager supports chapter/scene action ${action}`);
  });

assert(
  managerBlock.includes("setAttribute('data-chapter-delete-blocked', '')"),
  'chapter delete is blocked with a visible notice while scenes remain',
);
assert(
  managerBlock.includes("setAttribute('data-manager-reassign', '')"),
  'blocked chapter delete offers a reassign target select',
);
assert(
  managerBlock.includes("setAttribute('data-scene-card', '')"),
  'scenes render as cards inside chapters',
);
assert(
  managerBlock.includes("setAttribute('data-scene-completeness', '')"),
  'each scene card renders a completeness summary',
);
assert(
  managerBlock.includes('tasks · ') && managerBlock.includes('playable'),
  'scene completeness reports hosted task and playable counts',
);
assert(
  managerBlock.includes("setAttribute('data-scene-annotations', '')")
    && managerBlock.includes("createElement('details')")
    && managerBlock.includes("createElement('summary')"),
  'narrative annotations render in a collapsible details block',
);
assert(
  managerBlock.includes("setAttribute('data-hosted-task', taskId)") && managerBlock.includes('openQuestCard(taskId)'),
  'hosted tasks link to their quest cards',
);

assert(
  triggerBlock.includes("'storyline_entry'") && triggerBlock.includes("'previous_scene_complete'"),
  'scene trigger selector exposes the two qualified trigger types',
);
assert(
  !/task_completed|room_entered|player_choice|level_reached|timer|manual/.test(triggerBlock),
  'scene trigger selector excludes unqualified trigger types',
);
assert(
  managerBlock.includes("setAttribute('data-trigger-condition', '')"),
  'trigger condition picker renders only when relevant',
);

assert(managerBlock.includes('hydrateFromPayload') || sliceBetween(script, 'function hydrateFromPayload(', 'async function refreshSceneReview(').includes('renderChapterSceneManager();'), 'hydrate triggers manager rendering');
assert(
  sliceBetween(script, 'function hydrateFromPayload(', 'async function refreshSceneReview(').includes('payloadFlow.journal_entries'),
  'hydration still accepts legacy journal_entries',
);

assert(outlineBlock.includes("setAttribute('data-quest-card', questId)"), 'quest cards carry task ids for hosted task links');
assert(outlineBlock.includes("setAttribute('data-task-scene-select', '')"), 'quest cards include a scene selector');
assert(outlineBlock.includes("createElement('optgroup')") && outlineBlock.includes('group.label'), 'quest scene selector groups scenes by chapter');
assert(outlineBlock.includes("setAttribute('data-create-scene-here', '')"), 'quest cards offer Create scene here');
assert(
  outlineBlock.includes("trigger: sceneRowsNow.length === 0 ? 'storyline_entry' : 'previous_scene_complete'"),
  'Create scene here seeds a valid qualified trigger',
);

assert(css.includes('.gm-storyline-wizard__chapter-manager'), 'chapter manager styles exist');
assert(css.includes('.gm-storyline-wizard__chapter-card'), 'chapter card styles exist');
assert(css.includes('.gm-storyline-wizard__scene-list'), 'scene list styles exist');
assert(css.includes('.gm-storyline-wizard__scene-card'), 'scene card styles exist');
assert(css.includes('.gm-storyline-wizard__scene-completeness'), 'scene completeness styles exist');
assert(css.includes('.gm-storyline-wizard__scene-annotations'), 'scene annotations styles exist');
assert(css.includes('.gm-storyline-wizard__scene-hosted'), 'scene hosted task styles exist');
assert(css.includes('.gm-storyline-wizard__manager-notice'), 'blocked delete notice styles exist');

process.exitCode = failed ? 1 : 0;
