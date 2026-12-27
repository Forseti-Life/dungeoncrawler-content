/**
 * @file
 * Focused contract checks for the Storyline Builder Step 2 hierarchy.
 *
 * Run with: node tests/storyline_structure_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const css = fs.readFileSync(path.resolve(__dirname, '../css/gm-storyline-builder.css'), 'utf8');
const libraries = fs.readFileSync(path.resolve(__dirname, '../dungeoncrawler_content.libraries.yml'), 'utf8');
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

console.log('\n=== Storyline Step 2 hierarchy ===');

assert(
  script.includes("['Chapter', 'Scene', 'Quest goal', 'Way', 'Objective criteria', 'Branch / effects', 'Outcome / next']"),
  'the visible hierarchy follows the canonical storyline relationships',
);
assert(
  script.includes('data-scene-task-host')
    && script.includes('sceneHostForQuest')
    && script.includes('data-nested-quest-card')
    && script.includes('add-task-scene'),
  'quest goal cards are nested under their referenced scene',
);
assert(
  script.includes('structure.insertBefore(chapterSceneManagerEl, questOutline')
    && controller.includes('Step 2 · Story structure, goals, and outcomes')
    && controller.includes('Optional story framing · narrative beats')
    && controller.includes('Story Structure &amp; Flow'),
  'the hierarchy leads the page while narrative framing is secondary',
);
assert(
  script.includes("criteria.append(outlineEl('h6', '', 'Completion objectives'))")
    && script.includes("branch.append(outlineEl('h6', '', 'Branch / trigger and effects'))"),
  'each way presents objective criteria before branch and outcome controls',
);
assert(
  script.includes('Advanced raw story rows (IDs, conflicts, and relationships)')
    && script.includes('gm-storyline-wizard__raw-structure'),
  'raw collections remain available but no longer lead the main interface',
);
assert(
  css.includes('.gm-storyline-wizard__outline-card--nested')
    && css.includes('.gm-storyline-wizard__story-node--branch'),
  'the nested hierarchy has distinct goal, objective, and branch styling',
);
assert(
  /gm-storyline-builder:\s*\n\s+version: 20261228-story-hierarchy-1\b/.test(libraries),
  'the storyline builder assets use the hierarchy version',
);

process.exitCode = failed ? 1 : 0;
