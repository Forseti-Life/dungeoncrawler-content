/**
 * @file
 * Focused contract checks for user-facing storyline validation guidance.
 *
 * Run with: node tests/storyline_validation_guidance_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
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

console.log('\n=== Storyline validation guidance ===');

assert(
  script.includes('Choice "${choiceLabel}" is missing the objective that completes it.')
    && script.includes('set its trigger source to objective "${objectiveLabel}"'),
  'raw branch trigger failures are rendered with choice and objective names',
);
assert(
  script.includes('...linkedNames,')
    && script.includes('])].slice(0, 4);'),
  'district suggestions are bounded and prioritize linked districts',
);
assert(
  script.includes('This storyline already uses "${linkedNames[0]}". Link the scene to that district.'),
  'a single attached district becomes the direct next action',
);
assert(
  script.includes('const displayCurrent = current.replace(/^(?:Validation finding|Validation warning):'),
  'technical validation prefixes are hidden from the visible question text',
);
assert(
  script.includes('const supplementalCreative = creative.map(')
    && script.includes('Other input needed (@count)'),
  'the active finding is not repeated in the needs-input list',
);
assert(
  script.includes('let currentStorylinePayload = {}')
    && script.includes('currentStorylinePayload = payload')
    && script.includes('currentStorylinePayload.process_flow.branch_choices'),
  'guidance resolves names from the hydrated current storyline payload',
);
assert(
  script.includes('scene-location:${String(sceneName).trim().toLowerCase()}'),
  'raw and formatted scene-location findings share one deduplication key',
);
assert(
  script.includes('const creative = [...plan.creative].sort(')
    && script.includes('return Number(leftRaw) - Number(rightRaw);'),
  'friendly guidance wins over duplicate raw internal-ID wording',
);
assert(
  /gm-storyline-builder:\s*\n\s+version: 20261228-friendly-validation-1\b/.test(libraries),
  'the builder asset version is bumped for the guidance fix',
);

process.exitCode = failed ? 1 : 0;
