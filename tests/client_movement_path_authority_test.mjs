import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { MovementSystem } from '../js/ecs/systems/MovementSystem.js';
const { MovementSystem: AggregateMovementSystem } = await import('../js/ecs/index.js?v=20261231-surface-walking-3');
assert.equal(typeof AggregateMovementSystem.prototype.setSurfaceGraphResolver, 'function',
  'the ECS aggregate must export the surface-aware movement system');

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
const normalizeCellStart = gameShell.indexOf('  _normalizeMovementCell(cell, q, r) {');
const normalizeCellEnd = gameShell.indexOf('\n  _movementSurfaceCell(', normalizeCellStart);
const resolveClientMovementCell = new Function(
  `const shell = {${gameShell.slice(normalizeCellStart, normalizeCellEnd)}, ${gameShell.slice(resolveCellStart, resolveCellEnd)}};
   return function(q, r) {
     return shell._resolveClientMovementCell.call({ ...this, _normalizeMovementCell: shell._normalizeMovementCell }, q, r);
   };`,
)();
const clientCellShell = {
  canvas: { app: { findHexByCoords: (q, r) => ({ roomHexData: clientCellShell.cells.get(`${q},${r}`) }) } },
  _resolveTargetH3ForCoords: () => '8e0000000000001',
  cells: new Map(),
};
clientCellShell.cells.set('0,0', { terrain_type: 'wall', objects: [] });
clientCellShell.cells.set('0,1', { terrain_type: 'wall', passable: true, objects: [] });
clientCellShell.cells.set('1,0', { terrain_type: 'normal', objects: [], movementObjects: [{ passable: false }] });
clientCellShell.cells.set('2,0', { terrain_type: 'mud', objects: [], elevation_ft: 7 });
assert.equal(resolveClientMovementCell.call(clientCellShell, 0, 0).passable, false);
assert.equal(resolveClientMovementCell.call(clientCellShell, 0, 1).passable, false,
  'stale passable=true data cannot make wall terrain walkable');
assert.equal(resolveClientMovementCell.call(clientCellShell, 1, 0).passable, false);
assert.equal(resolveClientMovementCell.call(clientCellShell, 2, 0).movementCost, 2);
assert.equal(resolveClientMovementCell.call(clientCellShell, 2, 0).elevationFt, 7);
const levelMethodsStart = gameShell.indexOf('  _resolveSharedH14LevelCapability(');
const levelMethodsEnd = gameShell.indexOf('\n  async _generateClosestUngeneratedDistrict()', levelMethodsStart);
const moveStart = gameShell.indexOf('  async moveEntityWithinRoom(');
const moveEnd = gameShell.indexOf('\n  async handleMapActorDrop(', moveStart);
const LevelMethods = new Function(
  `const _getEntityDisplayName = () => 'Player';
   return class {
     ${gameShell.slice(levelMethodsStart, levelMethodsEnd)}
     ${gameShell.slice(moveStart, moveEnd)}
   };`,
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
assert.equal(levelButton.textContent, 'View Lower Level');
const h3 = levelShell._canonicalScope.manifest.actor_h3;
levelShell._canonicalScope.manifest.world_id = 'world';
const scope = levelShell.mapVisualState.map_meta.h3_scope;
scope.dungeon_id = 'forest-map';
levelShell.resolveActiveRoomId = () => scope.dungeon_id;
levelShell.canvas.app.findHexByCoords = () => ({
  roomHexData: { hex_id: '8e0000000000099', is_visible: true },
});
Object.assign(levelShell, {
  resolveCampaignId: () => 1,
  getEntityH3: () => h3,
  getEntityCharacterId: () => 1,
  _setMovementPlanningFeedback() {},
  _buildClientMovementPath() { assert.fail('a shared H14 switch is not a planar move'); },
  applyLocalEntityPlacement() { assert.fail('do not place the actor on the old layer'); },
  syncCoordinatorStateFromServer: async (roomId) => assert.equal(roomId, scope.dungeon_id),
  _switchSharedH14Level: levelMethods._switchSharedH14Level,
  moveEntityWithinRoom: levelMethods.moveEntityWithinRoom,
});
const previousFetch = globalThis.fetch;
const requests = [];
let planarMove = false;
try {
  globalThis.fetch = async (_url, options) => {
    const body = JSON.parse(options.body);
    requests.push(body);
    assert.equal(levelButton.disabled, true);
    const levelId = body.destination?.levelId ?? scope.level_id;
    return {
      ok: true, status: 200,
      json: async () => ({ success: true, data: {
        moveId: body.moveId, actorId: body.actorId, requestedTargetH3: body.targetH3,
        targetH3: body.targetH3, path: body.path, worldId: 'world', levelId,
        mapId: levelId === 0 ? 'forest-map' : 'cave-map',
      } }),
    };
  };
  levelShell.loadRuntimeStateBundle = async (query) => {
    scope.level_id = query.dungeon_level_id;
    scope.dungeon_id = query.map_id;
    levelShell._syncSharedH14LevelButton();
    assert.equal(levelButton.disabled, true);
  };
  const switchPathGuard = levelShell._buildClientMovementPath;
  const switchPlacementGuard = levelShell.applyLocalEntityPlacement;
  levelShell._buildClientMovementPath = () => ({
    path: [h3],
    pathSteps: [{ h14: h3, levelId: scope.level_id, worldId: 'world' }],
  });
  levelShell.canvas.app.findHexByH3 = () => ({
    roomHexData: { q: 4, r: -3, room_id: scope.dungeon_id },
  });
  levelShell.applyLocalEntityPlacement = (_entity, roomId) => {
    planarMove = true;
    assert.equal(roomId, 'forest-map');
  };
  levelShell._onNativeActorMovement = () => {};
  assert.equal(await levelShell.moveEntityWithinRoom(
    levelShell.findLaunchPlayerEntity(), 'forest-map', 4, -3, { hex_id: h3 },
  ), true);
  assert.equal(planarMove, true);
  assert.equal(requests.length, 1, 'walking onto a shared H14 does not queue a level switch');
  assert.equal(requests.shift().destination, undefined);
  const middleH3 = '8e0000000000002';
  const finalH3 = '8e0000000000003';
  const renderedPath = new Map([
    [h3, { q: 4, r: -3 }],
    [middleH3, { q: 5, r: -3 }],
    [finalH3, { q: 5, r: -2 }],
  ]);
  const placements = [];
  levelShell._buildClientMovementPath = () => ({
    path: [h3, middleH3, finalH3],
    pathSteps: [h3, middleH3, finalH3].map((stepH3) => ({
      h14: stepH3,
      levelId: 0,
      worldId: 'world',
    })),
  });
  levelShell.canvas.app.findHexByH3 = (stepH3) => {
    const position = renderedPath.get(String(stepH3).trim().toLowerCase());
    return position ? {
      hexData: position,
      roomHexData: { ...position, room_id: scope.dungeon_id },
    } : null;
  };
  levelShell.applyLocalEntityPlacement = (_entity, _roomId, _q, _r, stepH3) => {
    placements.push(String(stepH3));
  };
  levelShell.canvas.tokens = { waitForMotion: async () => {} };
  assert.equal(await levelShell.moveEntityWithinRoom(
    levelShell.findLaunchPlayerEntity(),
    'forest-map',
    5,
    -2,
    { hex_id: finalH3 },
  ), true);
  assert.deepEqual(
    placements,
    [h3, middleH3, finalH3],
    'optimistic movement follows every generated client path H14 in order',
  );
  assert.equal(requests.length, 1);
  requests.shift();
  levelShell._buildClientMovementPath = switchPathGuard;
  levelShell.applyLocalEntityPlacement = switchPlacementGuard;
  const viewedLevels = [];
  levelShell._applyViewedLevel = () => {
    viewedLevels.push(levelShell._viewedLevelId);
    return true;
  };
  assert.equal(await levelShell._switchSharedH14Level(), true);
  assert.equal(levelButton.textContent, 'View Upper Level');
  assert.equal(levelButton.disabled, false);
  assert.equal(await levelShell._switchSharedH14Level(), true);
  assert.equal(levelButton.textContent, 'View Lower Level');
  assert.equal(levelButton.disabled, false);
  assert.deepEqual(viewedLevels, [-1, 0]);
  assert.equal(requests.length, 0, 'Set Level changes the view without posting movement');
} finally {
  globalThis.document = previousDocument;
  globalThis.fetch = previousFetch;
}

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
const surfaceSystem = new MovementSystem({ getEntitiesWith: () => [] });
const surfaceNodes = new Map([
  ['0:8e0000000000001', { h14: '8e0000000000001', levelId: 0, q: 0, r: 0, elevationFt: 0 }],
  ['-1:8e0000000000002', { h14: '8e0000000000002', levelId: -1, q: 1, r: 0, elevationFt: 5 }],
  ['0:8e0000000000002', { h14: '8e0000000000002', levelId: 0, q: 1, r: 0, elevationFt: 20 }],
]);
surfaceSystem.setSurfaceGraphResolver({
  key: (node) => `${node.levelId}:${node.h14}`,
  neighbors: (node) => Array.from(surfaceNodes.values()).filter((candidate) => (
    candidate.h14 !== node.h14
    && surfaceSystem.hexDistance(node.q, node.r, candidate.q, candidate.r) === 1
  )),
  cell: (node) => ({ elevationFt: node.elevationFt }),
  cost: (node) => node.levelId === 0 && node.h14 === '8e0000000000002' ? Infinity : 1,
  heuristic: (node, end) => surfaceSystem.hexDistance(node.q, node.r, end.q, end.r),
});
const surfacePath = surfaceSystem.findSurfacePath(
  surfaceNodes.get('0:8e0000000000001'),
  surfaceNodes.get('-1:8e0000000000002'),
);
assert.deepEqual(surfacePath?.map(({ h14, levelId }) => `${levelId}:${h14}`), [
  '0:8e0000000000001',
  '-1:8e0000000000002',
]);

const surfaceNeighborStart = gameShell.indexOf('  _movementSurfaceNeighbors(node, destination = null) {');
const surfaceNeighborEnd = gameShell.indexOf('\n  _resolveClientMovementCell(', surfaceNeighborStart);
const targetResolverStart = gameShell.indexOf('  _movementSurfaceForTarget(targetH3, targetHex = null) {');
const targetResolverEnd = gameShell.indexOf('\n  _normalizeMovementCell(', targetResolverStart);
const SurfacePlanner = new Function(
  `return class {
    ${gameShell.slice(targetResolverStart, targetResolverEnd)}
    ${gameShell.slice(surfaceNeighborStart, surfaceNeighborEnd)}
  };`,
)();
const makeSurfaceNode = (h14, levelId, q, r, passable = true) => ({
  h14,
  worldId: 'world',
  surfaceId: 'surface',
  levelId,
  q,
  r,
  cell: { passable, elevationFt: 0 },
});
const sharedStart0 = makeSurfaceNode('8e-start', 0, 0, 0);
const sharedStart1 = makeSurfaceNode('8e-start', -1, 0, 0);
const lowerMiddle = makeSurfaceNode('8e-middle', -1, 1, 0);
const sharedTarget0 = makeSurfaceNode('8e-target', 0, 2, 0);
const sharedTarget1 = makeSurfaceNode('8e-target', -1, 2, 0);
const planner = new SurfacePlanner();
planner.movementSystem = new MovementSystem({ getEntitiesWith: () => [] });
planner.mapVisualState = { map_meta: { h3_scope: { level_id: 0 } } };
planner.resolveActiveRoomId = () => 'surface';
planner._movementSurfaceCell = (node) => node.cell;
planner._movementSurfaceIndex = {
  byCoord: new Map([
    ['0:0', [sharedStart0, sharedStart1]],
    ['1:0', [lowerMiddle]],
    ['2:0', [sharedTarget0, sharedTarget1]],
  ]),
  byH14: new Map([
    ['8e-start', [sharedStart0, sharedStart1]],
    ['8e-middle', [lowerMiddle]],
    ['8e-target', [sharedTarget0, sharedTarget1]],
  ]),
};
const lowerTarget = planner._movementSurfaceForTarget(
  '8e-target',
  { level_id: -1, room_id: 'surface' },
);
const sharedSystem = new MovementSystem({ getEntitiesWith: () => [] });
sharedSystem.setSurfaceGraphResolver({
  key: (node) => `${node.levelId}:${node.h14}`,
  neighbors: (node, end) => planner._movementSurfaceNeighbors(node, end),
  cell: (node) => node.cell,
  cost: (node) => node.cell.passable ? 1 : Infinity,
  heuristic: (node, end) => sharedSystem.hexDistance(node.q, node.r, end.q, end.r),
});
assert.deepEqual(
  sharedSystem.findSurfacePath(sharedStart0, lowerTarget)
    ?.map(({ h14, levelId }) => `${levelId}:${h14}`),
  [
    '0:8e-start',
    '-1:8e-start',
    '-1:8e-middle',
    '-1:8e-target',
  ],
  'shared R14 cells permit an explicitly lower-level destination route',
);

const blockedWall0 = makeSurfaceNode('8e-wall', 0, 1, 0, false);
const unrelatedLower0 = makeSurfaceNode('8e-wall', -1, 1, 0);
const blockedTarget = makeSurfaceNode('8e-blocked-target', 0, 2, 0);
planner._movementSurfaceIndex = {
  byCoord: new Map([
    ['0:0', [sharedStart0]],
    ['1:0', [blockedWall0, unrelatedLower0]],
    ['2:0', [blockedTarget]],
  ]),
  byH14: new Map([
    ['8e-start', [sharedStart0]],
    ['8e-wall', [blockedWall0, unrelatedLower0]],
    ['8e-blocked-target', [blockedTarget]],
  ]),
};
assert.equal(
  sharedSystem.findSurfacePath(sharedStart0, blockedTarget),
  null,
  'shared alternate-level cells cannot detour a same-level route around a wall',
);
const elevationSystem = new MovementSystem({ getEntitiesWith: () => [] });
elevationSystem.setMovementGridResolver((q, r) => {
  if (q === 0 && r === 0) return { passable: true, elevationFt: 0 };
  if (q === 1 && r === 0) return { passable: true, elevationFt: 10 };
  return null;
});
assert.equal(elevationSystem.findPath(0, 0, 1, 0), null);
assert(gameShell.includes('path,'));
assert(gameShell.includes('client-path-ready'));
assert(gameShell.includes('const levelCapability = explicitLevelCapability || null;'));
assert(gameShell.includes('movementObjects'));
assert(hexCanvas.includes('movementObjects: Array.isArray(hex.objects) ? [...hex.objects] : []'));
assert(controller.includes("['moveId', 'actorId', 'targetH3', 'path', 'path_steps', 'destination']"));
assert(controller.includes('$data[\'path\']'));

console.log('client movement path authority test passed');
