/**
 * Focused regression for campaign-owned character creation.
 *
 * Run with:
 *   node tests/campaign_character_source_contract_test.js
 */

const fs = require('fs');
const path = require('path');

let passed = 0;
let failed = 0;

function assert(condition, message) {
  if (condition) {
    passed++;
    console.log(`  ✓ ${message}`);
  } else {
    failed++;
    console.error(`  ✗ ${message}`);
  }
}

const formSource = fs.readFileSync(
  path.resolve(__dirname, '../src/Form/CharacterCreationStepForm.php'),
  'utf8'
);
const controllerSource = fs.readFileSync(
  path.resolve(__dirname, '../src/Controller/CharacterCreationStepController.php'),
  'utf8'
);
const hardeningServiceSource = fs.readFileSync(
  path.resolve(__dirname, '../src/Service/CharacterWizardHardeningService.php'),
  'utf8'
);

console.log('\n=== Campaign character source contract ===');

assert(
  formSource.includes('initializeCampaignCharacter((int) $character_id, (int) $campaign_id);') &&
  controllerSource.includes('submitForm(CharacterCreationStepForm::class'),
  'Both character creation transports initialize the campaign-owned actor'
);

assert(
  hardeningServiceSource.includes('$this->runtimeResolver->initializeCampaignCharacter(') &&
  !hardeningServiceSource.includes("->insert('dc_campaign_characters')"),
  'Campaign completion does not create a canonical library copy'
);

console.log(`\nPassed: ${passed}`);
console.log(`Failed: ${failed}`);

if (failed > 0) {
  process.exit(1);
}
