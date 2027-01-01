/**
 * @file
 * Regression coverage for HexInputHandler's event enrichment.
 *
 * Run with:
 *   node tests/hexmap_v2_input_handler_test.js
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
    this.events = [];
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
    this.events.push({ name, payload });
    (this.handlers.get(name) || []).forEach((handler) => handler(payload));
  }
}

function loadHexInputHandler() {
  const sourcePath = path.resolve(__dirname, '../js/v2/canvas/HexInputHandler.js');
  const source = fs.readFileSync(sourcePath, 'utf8').replace('export class HexInputHandler', 'class HexInputHandler');
  return new Function(`${source}\nreturn HexInputHandler;`)();
}

function makeEntity(id, q, r, entityType = null) {
  return {
    id,
    getComponent(name) {
      if (name === 'PositionComponent') {
        return { q, r };
      }
      if (name === 'IdentityComponent') {
        return entityType ? { entityType } : null;
      }
      if (name === 'RenderComponent') {
        return entityType ? { objectCategory: entityType } : null;
      }
      return null;
    },
  };
}

const HexInputHandler = loadHexInputHandler();

console.log('\n=== Hexmap V2 input handler ===');

{
  const bus = new TestBus();
  const handler = new HexInputHandler({}, bus);
  handler.init();
  const roomHex = { h3_scope_passive: true, objects: [{ category: 'door' }] };
  bus.emit('canvas:hex-clicked', { q: 4, r: 5, button: 0, roomHex });
  assert(bus.events.some((event) => event.name === 'hex:door-clicked' && event.payload.roomHex === roomHex),
    'routes neighboring doors without treating their coordinates as active-room selections');
  assert(!bus.events.some((event) => event.name === 'hex:clicked'),
    'neighboring door clicks do not emit an active-room selection');
}

{
  const bus = new TestBus();
  const entity = makeEntity('player-1', 2, 3, 'player_character');
  const hexCanvas = {
    objectContainer: {
      children: [
        { dcEntity: entity },
        { dcEntity: makeEntity('npc-off-hex', 9, 9, 'npc') },
      ],
    },
  };

  const handler = new HexInputHandler(hexCanvas, bus);
  handler.init();

  bus.emit('canvas:hex-hovered', { q: 2, r: 3 });
  bus.emit('canvas:hex-clicked', { q: 2, r: 3, button: 0 });
  bus.emit('canvas:hex-out', { q: 2, r: 3 });

  const hovered = bus.events.find((event) => event.name === 'hex:hovered');
  const clicked = bus.events.find((event) => event.name === 'hex:clicked');
  const out = bus.events.find((event) => event.name === 'hex:out');

  assert(Array.isArray(hovered?.payload?.entities) && hovered.payload.entities.length === 1, 'enriches hover events with entities at the target hex');
  assert(clicked?.payload?.entities?.[0] === entity && clicked?.payload?.button === 0, 'enriches click events with entity payloads and preserves button information');
  assert(out?.payload?.q === 2 && out?.payload?.r === 3, 're-emits hex-out events for higher-level consumers');
}

{
  const bus = new TestBus();
  const pc = makeEntity('pc-1', 5, 6, 'player_character');
  const item = makeEntity('item-1', 5, 6, 'item');
  const obstacle = makeEntity('rock-1', 5, 6, 'obstacle');
  const hexCanvas = {
    objectContainer: {
      children: [
        { dcEntity: item },
        { dcEntity: obstacle },
        { dcEntity: pc },
      ],
    },
  };

  const handler = new HexInputHandler(hexCanvas, bus);
  handler.init();

  bus.emit('canvas:hex-hovered', { q: 5, r: 6 });
  bus.emit('canvas:hex-clicked', { q: 5, r: 6, button: 0 });

  const hovered = bus.events.find((event) => event.name === 'hex:hovered');
  const clicked = bus.events.find((event) => event.name === 'hex:clicked');

  assert(hovered?.payload?.entities?.length === 3, 'hover payload preserves full stacked entity list');
  assert(clicked?.payload?.entities?.length === 1 && clicked.payload.entities[0] === pc, 'click payload selects only the top (character) entity');
}

{
  const bus = new TestBus();
  const staleSourceEntity = makeEntity('player-1', 2, 3, 'player_character');
  const hexCanvas = {
    objectContainer: {
      children: [{ dcEntity: staleSourceEntity }],
    },
  };
  const renderedQueries = [];
  const handler = new HexInputHandler(hexCanvas, bus, (q, r) => {
    renderedQueries.push([q, r]);
    return [];
  });
  handler.init();

  bus.emit('canvas:hex-clicked', { q: 2, r: 3, button: 0 });
  const clicked = bus.events.find((event) => event.name === 'hex:clicked');
  assert(
    renderedQueries.length === 1
      && renderedQueries[0][0] === 2
      && renderedQueries[0][1] === 3,
    'input consults the rendered tactical entity index for the clicked hex',
  );
  assert(
    Array.isArray(clicked?.payload?.entities) && clicked.payload.entities.length === 0,
    'rendered tactical lookup ignores stale source coordinates on the actor token',
  );
}

console.log(`\nPassed: ${passed}`);
console.log(`Failed: ${failed}`);

if (failed > 0) {
  process.exit(1);
}
