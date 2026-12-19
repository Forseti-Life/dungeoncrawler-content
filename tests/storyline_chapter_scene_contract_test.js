/**
 * @file
 * Focused contract checks for Storyline Builder chapter/scene collections.
 *
 * Run with: node tests/storyline_chapter_scene_contract_test.js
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

function sliceBetween(source, start, end) {
  const from = source.indexOf(start);
  if (from === -1) {
    return '';
  }
  const to = source.indexOf(end, from + start.length);
  return to === -1 ? '' : source.slice(from, to);
}

function fieldSet(markup) {
  return [...new Set([...markup.matchAll(/data-col-field="([^"]+)"/g)].map((match) => match[1]))].sort();
}

console.log('\n=== Storyline Builder chapter and scene collections ===');

const collectionsBlock = sliceBetween(script, 'const collections = {', 'const collectionIdentityFields = {');
const chapterKeys = [...collectionsBlock.matchAll(/chapters:\s*\[([^\]]*)\]/g)][0]?.[1] || '';
const sceneKeys = [...collectionsBlock.matchAll(/scenes:\s*\[([^\]]*)\]/g)][0]?.[1] || '';
const jsChapterKeys = [...chapterKeys.matchAll(/'([^']+)'/g)].map((match) => match[1]).sort();
const jsSceneKeys = [...sceneKeys.matchAll(/'([^']+)'/g)].map((match) => match[1]).sort();

assert(
  jsChapterKeys.join(',') === 'chapter_id,order,summary,themes,title',
  'chapter collection exposes the chapter fields',
);
assert(
  jsSceneKeys.includes('chapter_id')
    && jsSceneKeys.includes('scene_id')
    && jsSceneKeys.includes('entry_text')
    && jsSceneKeys.includes('trigger')
    && jsSceneKeys.includes('trigger_condition'),
  'scene collection exposes the scene fields and typed trigger staging fields',
);
assert(
  collectionsBlock.includes('chapters:') && collectionsBlock.includes('scenes:'),
  'builder collections config exposes chapters and scenes',
);
assert(
  !collectionsBlock.includes('journal_entries:'),
  'builder collections config no longer writes legacy journal_entries',
);

const identityMap = sliceBetween(script, 'const identityRepairCollections = {', 'function identityTombstones(');
assert(
  identityMap.includes("chapters: { kind: 'chapter', field: 'chapter_id' }")
    && identityMap.includes("scenes: { kind: 'scene', field: 'scene_id' }")
    && !identityMap.includes('journal_entries:'),
  'identity repair maps chapters and scenes to their schema kinds',
);

const headlines = sliceBetween(script, 'const collectionHeadlineContracts = {', 'function ');
assert(
  headlines.includes("chapters: { label: 'Chapter'")
    && headlines.includes("scenes: { label: 'Scene'")
    && !headlines.includes('journal_entries: {'),
  'headline contracts cover chapters and scenes',
);

const pointerBlock = sliceBetween(script, 'function findPointerTarget(', 'function ');
assert(
  pointerBlock.includes("segments[0] === 'process_flow' && segments[1] === 'chapters'")
    && pointerBlock.includes("segments[0] === 'process_flow' && segments[1] === 'scenes'")
    && pointerBlock.includes("segments[0] === 'process_flow' && segments[1] === 'journal_entries'"),
  'orphan pointer targeting resolves chapters, scenes, and the legacy journal_entries alias',
);

const buildBlock = sliceBetween(script, 'function buildBlueprint()', 'function refreshReferenceLists(');
assert(
  buildBlock.includes("listFromCollection('chapters', collections.chapters)")
    && buildBlock.includes("listFromCollection('scenes', collections.scenes)")
    && buildBlock.includes('chapters,\n              scenes,'),
  'blueprint emits chapters and scenes from the builder collections',
);
assert(
  !buildBlock.includes('journal_entries:') && !buildBlock.includes("['journal_entries'"),
  'blueprint no longer writes journal_entries',
);
assert(
  buildBlock.includes("'storyline_entry'") && buildBlock.includes("'previous_scene_complete'"),
  'blueprint emits only the qualified trigger pair',
);
assert(
  buildBlock.includes('trigger: {') && buildBlock.includes('condition') && !buildBlock.includes('trigger_condition:'),
  'blueprint preserves legacy trigger text as condition without leaking staging fields',
);
assert(
  buildBlock.includes('relationship_changes: resolvedRelationshipChanges'),
  'relationship changes remain scoped per scene id',
);

const sceneCountBlock = sliceBetween(script, 'const sceneCount = (blueprint.process_flow', 'if (sceneCount > 0');
assert(
  sceneCountBlock.includes('blueprint.process_flow?.scenes || []'),
  'scene count derives from process_flow.scenes',
);

const hydrateBlock = sliceBetween(script, 'function hydrateFromPayload(', 'async function refreshSceneReview(');
assert(
  hydrateBlock.includes('payloadFlow.chapters')
    && hydrateBlock.includes('payloadFlow.scenes')
    && hydrateBlock.includes('payloadFlow.journal_entries'),
  'hydration reads chapters/scenes and accepts legacy journal_entries payloads',
);
assert(
  hydrateBlock.includes("['chapters', chapterRows]")
    && hydrateBlock.includes("['scenes', sceneRows]"),
  'hydration maps chapters and scenes into builder collections',
);
assert(
  hydrateBlock.includes('trigger_condition: condition'),
  'hydration preserves legacy free-text triggers as a trigger condition',
);

const chapterTemplate = sliceBetween(controller, 'data-row-template="chapters"', '</template>');
const sceneTemplate = sliceBetween(controller, 'data-row-template="scenes"', '</template>');
assert(
  fieldSet(chapterTemplate).join(',') === jsChapterKeys.join(','),
  'controller chapter template fields match the JS chapter collection keys',
);
assert(
  fieldSet(sceneTemplate).join(',') === jsSceneKeys.join(','),
  'controller scene template fields match the JS scene collection keys',
);
assert(
  controller.includes('data-collection="chapters"')
    && controller.includes('data-collection="scenes"')
    && !controller.includes('data-collection="journal_entries"'),
  'controller markup renders chapters and scenes collections instead of legacy journal_entries',
);
assert(
  sceneTemplate.includes('value="storyline_entry"')
    && sceneTemplate.includes('value="previous_scene_complete"')
    && sceneTemplate.includes('Begin the storyline')
    && sceneTemplate.includes('Complete the previous scene'),
  'scene trigger select exposes only the qualified trigger pair with gate text',
);
assert(
  controller.includes("\$flow['scenes']")
    && controller.includes("\$flow['journal_entries']")
    && controller.includes('is_array(\$trigger_raw)'),
  'scene review reads scenes with legacy fallback and formats typed trigger objects safely',
);
assert(
  /gm-storyline-builder:\s*\n\s+version:\s+20261219-object-editor-cleanup-1\b/.test(libraries),
  'builder library version is bumped for Q16',
);

process.exitCode = failed ? 1 : 0;
