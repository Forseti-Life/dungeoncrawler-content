/**
 * Character progression UI wiring contract.
 *
 * Run with:
 *   node tests/character_progression_ui_workflow_contract_test.js
 */
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const read = (relative) => fs.readFileSync(
  path.resolve(__dirname, '..', relative),
  'utf8'
);
const sheet = read('js/character-sheet.js');
const routes = read('dungeoncrawler_content.routing.yml');
const template = read('templates/character-sheet.html.twig');
const leveling = read('src/Service/CharacterLevelingService.php');

assert.match(sheet, /choice\.type === 'branch_choice'/);
assert.match(sheet, /level-up\/branch-choice/);
assert.match(sheet, /choice\.branch_field/);
assert.match(sheet, /level-up\/skills/);
assert.match(sheet, /current_rank/);
assert.match(sheet, /next_rank/);
assert.match(sheet, /feat\.ui_schema/);
assert.match(sheet, /feat_params/);
assert.match(sheet, /data-dc-spell-management/);
assert.match(sheet, /spell-management/);
assert.match(sheet, /dc-sheet__spell-preparation-grid/);
assert.match(sheet, /dc-sheet__unknown-spells/);
assert.match(sheet, /Waiting on server to learn/);
assert.match(sheet, /pendingOldSpell/);
assert.match(
  sheet,
  /toggle\.textContent = prepared\s*\?\s*'Unprepare'\s*:\s*'Prepare'/
);
assert.doesNotMatch(
  sheet,
  /apply spell change|Apply spell change/
);
assert.match(routes, /level_up_skill_options/);
assert.match(routes, /character_spell_management/);
assert.match(template, /data-dc-spell-management/);
assert.match(leveling, /getSpellManagementState/);
assert.match(leveling, /submitSpellManagement/);
assert.match(leveling, /buildFeatUiSchema/);

console.log('Character progression UI workflow contract passed.');
