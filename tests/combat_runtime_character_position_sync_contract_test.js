/**
 * @file
 * Contract test: combat movement writes through to dc_campaign_characters.
 *
 * Run with:
 *   node tests/combat_runtime_character_position_sync_contract_test.js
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

const source = fs.readFileSync(path.resolve(__dirname, '../src/Service/EncounterActionExecutor.php'), 'utf8');

console.log('\n=== Combat runtime character position sync contracts ===');

assert(
  source.includes('syncCampaignCharacterPlacement(')
    && source.includes("$this->syncCampaignCharacterPlacement(")
    && source.includes("->condition('instance_id', $actor_id)"),
  'combat movement invokes campaign-character placement synchronization keyed by actor instance id'
);

assert(
  source.includes("'position_h3' => $h3")
    && source.includes("'position_world_id'")
    && source.includes("'position_level_id'")
    && source.includes("$state_data['placement']"),
  'dc_campaign_characters H3 tuple and state_data placement are updated together'
);

console.log('\n=======================================================');
console.log(`Passed: ${passed}`);
console.log(`Failed: ${failed}`);
if (failed > 0) {
  console.error('SOME TESTS FAILED');
  process.exit(1);
}
console.log('ALL TESTS PASSED');
