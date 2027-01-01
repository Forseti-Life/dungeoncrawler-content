/**
 * @file
 * Regression coverage for HexFogOfWar lifecycle state.
 *
 * Run with:
 *   node tests/hexmap_v2_fog_state_test.js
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

class TestBus {
  constructor() {
    this.handlers = new Map();
  }

  on(name, handler) {
    if (!this.handlers.has(name)) {
      this.handlers.set(name, []);
    }
    this.handlers.get(name).push(handler);
    return () => {
      const next = (this.handlers.get(name) || []).filter((candidate) => candidate !== handler);
      this.handlers.set(name, next);
    };
  }

  emit(name, payload) {
    (this.handlers.get(name) || []).forEach((handler) => handler(payload));
  }
}

function loadHexFogOfWar() {
  const sourcePath = path.resolve(__dirname, '../js/v2/canvas/HexFogOfWar.js');
  const source = fs.readFileSync(sourcePath, 'utf8').replace('export class HexFogOfWar', 'class HexFogOfWar');
  return new Function(`${source}\nreturn HexFogOfWar;`)();
}

const HexFogOfWar = loadHexFogOfWar();

console.log('\n=== Hexmap V2 fog state ===');

{
  const bus = new TestBus();
  const viewer = { id: 'player-1' };
  let currentViewer = null;
  const fog = new HexFogOfWar({}, bus, () => true, () => currentViewer);
  let clearCount = 0;

  fog._refresh = (entity) => {
    if (!entity) clearCount += 1;
  };
  fog._clearFog = () => {
    clearCount += 1;
  };

  fog.init();
  bus.emit('entity:selected', { entity: { id: 'player-1' } });
  bus.emit('room:changed');
  bus.emit('canvas:fog-toggled', { enabled: true });

  assert(clearCount >= 1, 'room changes clear fog when no viewer is available');

  const refreshed = [];
  currentViewer = viewer;
  fog._refresh = (entity, position) => {
    refreshed.push({ entity, position });
  };
  bus.emit('canvas:actor-motion', { entity: viewer, q: 3, r: 5 });
  bus.emit('canvas:actor-motion', { entity: viewer, q: 3, r: 5 });
  bus.emit('canvas:actor-motion', { entity: { id: 'obstacle-1' }, q: 4, r: 5 });
  assert(refreshed.length === 1
    && refreshed[0].entity === viewer
    && refreshed[0].position.q === 3
    && refreshed[0].position.r === 5,
  'LOS refresh follows the rendered player cell and ignores duplicates/static objects');

  bus.emit('canvas:movement-active', { entity: viewer, active: true });
  bus.emit('canvas:actor-motion', { entity: viewer, q: 3, r: 6 });
  bus.emit('entity:moved', { entity: viewer });
  assert(refreshed.length === 1, 'client path animation does not trigger full-map LOS rebuilds per step');

  bus.emit('canvas:movement-active', { entity: viewer, active: false });
  assert(refreshed.length === 2
    && refreshed[1].entity === viewer,
  'LOS refreshes once when client movement settles');
}

console.log(`\nPassed: ${passed}`);
console.log(`Failed: ${failed}`);

if (failed > 0) {
  process.exit(1);
}
