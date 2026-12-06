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
const hexmapController = read('src/Controller/HexMapController.php');
const levelUpUi = read('js/v2/utils/level-up-ui-utils.js');
const chatPanel = read('js/v2/panels/ChatPanel.js');
const roomViewPanel = read('js/v2/panels/RoomViewPanel.js');
const actionRailPanel = read('js/v2/panels/ActionRailPanel.js');

assert.match(stateService, /CharacterLevelingService::xpStatus/);
assert.match(stateService, /\['progressionStatus'\]/);
assert.match(panel, /characterLevelUpStatus/);
assert.match(liveTemplate, /char-level-up-status/);
assert.match(sheetTemplate, /data-dc-character-progression/);
assert.match(sheetJs, /\/level-up\/status/);
assert.match(sheetJs, /\/level-up\/ability-boosts/);
assert.match(sheetJs, /X-CSRF-Token/);
assert.match(validation, /experience_points/);
assert.match(
  hexmapController,
  /\$sheet_character_id = \(int\) \(\$record\['id'\] \?\? \$character_id\)/
);
assert.match(levelUpUi, /campaign_id=\$\{normalizedCampaignId\}/);
assert.match(chatPanel, /payload\?\.sheetHref/);
assert.match(roomViewPanel, /levelUpSheetHref\(/);
assert.match(actionRailPanel, /levelUpSheetHref\(/);
assert.doesNotMatch(
  form,
  /foreach \(array_merge\(\$report\['errors'\], \$report\['warnings'\]\)/
);

console.log('Character progression surface contract passed.');
