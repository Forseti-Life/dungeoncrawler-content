const fs = require('fs');
const path = require('path');
const assert = require('assert/strict');

const read = (relative) => fs.readFileSync(path.resolve(__dirname, '..', relative), 'utf8');

const stateService = read('src/Service/CharacterStateService.php');
const panel = read('js/v2/panels/CharacterPanel.js');
const liveTemplate = read('templates/hexmap-demo.html.twig');
const sheetTemplate = read('templates/character-sheet.html.twig');
const sheetJs = read('js/character-sheet.js');
const form = read('src/Form/CharacterCreationStepForm.php');
const validation = read('src/Service/CharacterCreationValidationService.php');

assert.match(stateService, /CharacterLevelingService::xpStatus/);
assert.match(stateService, /\['progressionStatus'\]/);
assert.match(panel, /characterLevelUpStatus/);
assert.match(liveTemplate, /char-level-up-status/);
assert.match(sheetTemplate, /data-dc-character-progression/);
assert.match(sheetJs, /\/level-up\/status/);
assert.match(sheetJs, /\/level-up\/ability-boosts/);
assert.match(sheetJs, /X-CSRF-Token/);
assert.match(validation, /experience_points/);
assert.doesNotMatch(
  form,
  /foreach \(array_merge\(\$report\['errors'\], \$report\['warnings'\]\)/
);

console.log('Character progression surface contract passed.');
