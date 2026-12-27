/**
 * @file
 * Focused lifecycle checks for the district world map canvas.
 *
 * Run with: node tests/district_world_map_lifecycle_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/district-world-map.js'), 'utf8');
const entrypoint = fs.readFileSync(path.resolve(__dirname, '../js/world-management.js'), 'utf8');
const adapter = fs.readFileSync(path.resolve(__dirname, '../js/v2/map/WorldSurfaceAdapter.js'), 'utf8');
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

console.log('\n=== District world map canvas lifecycle ===');

const render = sliceBetween(script, 'export function renderDistrictMap(', 'export function destroyDistrictMap(');
assert(
  render.includes('const host = state.host;'),
  'subsequent renders resolve the existing host from map state',
);

const point = sliceBetween(script, 'const pointForEvent =', 'const cellForEvent =');
assert(
  point.includes("const app = canvas.app;")
    && point.includes('!app?.view || !app?.screen')
    && point.includes('!rect.width || !rect.height'),
  'pointer projection exits while the canvas view is unavailable',
);

const fit = sliceBetween(script, 'const fit =', 'state.fit = fit;');
assert(
  fit.includes('!app?.screen') && fit.includes('state.pendingFit = true'),
  'fit waits for a ready canvas instead of dereferencing its screen',
);

const sync = sliceBetween(script, 'function syncWorldScene(', 'function buildHoverSections(');
assert(
  sync.includes('state.mapController = null;')
    && sync.includes('state.canvas = null;')
    && sync.includes('state.canvas = controller.getCanvas();')
    && sync.includes('if (state.pendingFit) state.fit?.();'),
  'scene replacement clears the old canvas until the replacement initializes',
);

const destroy = sliceBetween(script, 'export function destroyDistrictMap(', '\n}');
assert(
  destroy.includes('state.mapController = null;') && destroy.includes('state.canvas = null;'),
  'destroy clears both controller and canvas references',
);

assert(
  adapter.includes('center: cameraCenter,')
    && adapter.includes('const cameraCenter = {'),
  'world scenes provide the camera center required by HexCanvas',
);

assert(
  entrypoint.includes("district-world-map.js?v=20261227-movement-overlay-dispose-1"),
  'the transitive module import uses the new asset version',
);
assert(
  /world-management:\s*\n\s+version: 20261227-movement-overlay-dispose-1\b/.test(libraries),
  'the world-management library version is bumped',
);

process.exitCode = failed ? 1 : 0;
