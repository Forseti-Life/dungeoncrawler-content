import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { MovementSystem } from '../js/ecs/systems/MovementSystem.js';

const here = path.dirname(fileURLToPath(import.meta.url));
const gameShell = fs.readFileSync(path.join(here, '../js/v2/GameShell.js'), 'utf8');
const hexCanvas = fs.readFileSync(
  path.join(here, '../js/v2/canvas/HexCanvas.js'),
  'utf8',
);
const controller = fs.readFileSync(
  path.join(here, '../src/Controller/CampaignEntityController.php'),
  'utf8',
);
const resolveCellStart = gameShell.indexOf('  _resolveClientMovementCell(q, r) {');
const resolveCellEnd = gameShell.indexOf('\n  _buildClientMovementPath(', resolveCellStart);
const resolveClientMovementCell = new Function(
  `return ({${gameShell.slice(resolveCellStart, resolveCellEnd)}})._resolveClientMovementCell;`,
)();
const clientCellShell = {
  canvas: { app: { findHexByCoords: (q, r) => ({ roomHexData: clientCellShell.cells.get(`${q},${r}`) }) } },
  _resolveTargetH3ForCoords: () => '8e0000000000001',
  cells: new Map(),
};
clientCellShell.cells.set('0,0', { terrain_type: 'wall', objects: [] });
clientCellShell.cells.set('1,0', { terrain_type: 'normal', objects: [], movementObjects: [{ passable: false }] });
clientCellShell.cells.set('2,0', { terrain_type: 'mud', objects: [], elevation_ft: 7 });
assert.equal(resolveClientMovementCell.call(clientCellShell, 0, 0).passable, false);
assert.equal(resolveClientMovementCell.call(clientCellShell, 1, 0).passable, false);
assert.equal(resolveClientMovementCell.call(clientCellShell, 2, 0).movementCost, 2);
assert.equal(resolveClientMovementCell.call(clientCellShell, 2, 0).elevationFt, 7);
const levelMethodsStart = gameShell.indexOf('  _resolveSharedH14LevelCapability(');
const levelMethodsEnd = gameShell.indexOf('\n  async _switchSharedH14Level()', levelMethodsStart);
const LevelMethods = new Function(
  `return class {${gameShell.slice(levelMethodsStart, levelMethodsEnd)}};`,
)();
const levelButton = {
  hidden: true,
  disabled: true,
  textContent: '',
  title: '',
  setAttribute() {},
};
const previousDocument = globalThis.document;
globalThis.document = { getElementById: () => levelButton };
const levelMethods = LevelMethods.prototype;
const levelShell = {
  _syncSharedH14LevelButton: levelMethods._syncSharedH14LevelButton,
  mapVisualState: { map_meta: { h3_scope: { level_id: 0, h3_index_res14: '8e0000000000001' } } },
  launchCharacter: { placement: { h3_index_res14: '8e0000000000099' } },
  canvas: {
    app: {
      findHexByCoords: () => null,
    },
  },
  dungeonData: { navigation_capabilities: [] },
  _canonicalScope: {
    manifest: { actor_h3: '8e0000000000001' },
    activeProjections: {},
    cachedProjections: {
      cave: {
        runtime_dungeon_id: 'cave-map',
        world_id: 'world',
        level_id: -1,
        layout: { hexes: [{ h3_index_res14: '8e0000000000001' }] },
      },
      forest: {
        runtime_dungeon_id: 'forest-map',
        world_id: 'world',
        level_id: 0,
        layout: { hexes: [{ h3_index_res14: '8e0000000000001' }] },
      },
    },
  },
  resolveActiveRoomId: () => 'room-a',
  resolveNavigationCapabilities: () => levelShell.dungeonData.navigation_capabilities,
  findLaunchPlayerEntity: () => ({
    id: 'actor',
    getComponent: () => ({ q: 4, r: -3 }),
  }),
  getEntityInstanceRef: () => 'actor',
};
levelShell._resolveSharedH14LevelCapability = levelMethods._resolveSharedH14LevelCapability.bind(levelShell);
levelShell._syncSharedH14LevelButton();
assert.equal(levelButton.hidden, false);
assert.equal(levelButton.textContent, 'Switch to Lower Level');
levelShell.mapVisualState.map_meta.h3_scope.level_id = -1;
levelShell._syncSharedH14LevelButton();
assert.equal(levelButton.textContent, 'Switch to Upper Level');
globalThis.document = previousDocument;

const cellData = new Map([
  ['0,0', { passable: true, movementCost: 1, elevationFt: 0 }],
  ['1,0', { passable: false, movementCost: 1, elevationFt: 0 }],
  ['1,-1', { passable: true, movementCost: 1, elevationFt: 0 }],
  ['2,-1', { passable: true, movementCost: 1, elevationFt: 0 }],
  ['2,0', { passable: true, movementCost: 1, elevationFt: 0 }],
  ['1,1', { passable: true, movementCost: 1, elevationFt: 0 }],
]);
const system = new MovementSystem({
  getEntitiesWith: () => [],
});
system.setMovementGridResolver((q, r) => (
  cellData.get(`${q},${r}`) || null
));
const blockedWallPath = system.findPath(0, 0, 2, -1);
assert(blockedWallPath);
assert(!blockedWallPath.some(({ q, r }) => q === 1 && r === 0));
assert.equal(system.findPath(0, 0, 3, -1), null);
const elevationSystem = new MovementSystem({ getEntitiesWith: () => [] });
elevationSystem.setMovementGridResolver((q, r) => {
  if (q === 0 && r === 0) return { passable: true, elevationFt: 0 };
  if (q === 1 && r === 0) return { passable: true, elevationFt: 10 };
  return null;
});
assert.equal(elevationSystem.findPath(0, 0, 1, 0), null);
assert(gameShell.includes('path,'));
assert(gameShell.includes('client-path-ready'));
assert(gameShell.includes('level-transition-queued'));
assert(gameShell.includes('const levelCapability = explicitLevelCapability || null;'));
assert(gameShell.includes('movementObjects'));
assert(hexCanvas.includes('movementObjects: Array.isArray(hex.objects) ? [...hex.objects] : []'));
assert(controller.includes("['moveId', 'actorId', 'targetH3', 'path', 'destination']"));
assert(controller.includes('$data[\'path\']'));

console.log('client movement path authority test passed');
