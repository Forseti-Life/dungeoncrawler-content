/**
 * @file
 * Focused contract checks for movement-overlay disposal.
 *
 * Run with: node tests/hexcanvas_movement_overlay_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const canvas = fs.readFileSync(path.join(root, 'js/v2/canvas/HexCanvas.js'), 'utf8');
const files = [
  'js/dungeon-analysis-v2-bridge.js',
  'js/district-world-map.js',
  'js/v2/editor/DungeonEditorShell.js',
  'js/v2/editor/RoomEditorShell.js',
  'js/v2/GameShell.js',
];

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

console.log('\n=== HexCanvas movement overlay lifecycle ===');

const start = canvas.indexOf('clearMovementBandOverlay()');
const end = canvas.indexOf('renderMovementBandOverlay(', start);
const clear = canvas.slice(start, end);
assert(
  clear.includes('const overlay = this._movementBandOverlay;')
    && clear.includes('this._movementBandOverlay = null;'),
  'the overlay reference is detached before any teardown side effects',
);
assert(
  clear.includes('overlay.parent && !overlay.parent.destroyed')
    && clear.includes('!overlay.destroyed && overlay.geometry'),
  'teardown skips parents and graphics already disposed by a canvas rerender',
);
files.forEach((file) => {
  const source = fs.readFileSync(path.join(root, file), 'utf8');
  assert(
    source.includes('HexCanvas.js?v=20261227-movement-overlay-dispose-1'),
    `${file} uses the updated HexCanvas asset version`,
  );
});

process.exitCode = failed ? 1 : 0;
