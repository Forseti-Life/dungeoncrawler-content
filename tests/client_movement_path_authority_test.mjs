import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { MovementSystem } from '../js/ecs/systems/MovementSystem.js';
import { _resolveEntityPositionForViewedLevel } from '../js/v2/shell/GameShellProjectionHelpers.js';
import { HexTokenRenderer } from '../js/v2/canvas/HexTokenRenderer.js';
const { MovementSystem: AggregateMovementSystem } = await import('../js/ecs/index.js?v=20261231-surface-walking-3');
assert.equal(typeof AggregateMovementSystem.prototype.setSurfaceGraphResolver, 'function',
  'the ECS aggregate must export the surface-aware movement system');

const previousWindow = globalThis.window;
let animationFrame = null;
globalThis.window = {
  requestAnimationFrame(callback) {
    animationFrame = callback;
    return 1;
  },
  cancelAnimationFrame() {},
};
const animationEvents = [];
const pathRenderer = new HexTokenRenderer({
  config: { hexSize: 30 },
  hexVisualPosition: (q, r) => ({ x: q * 52, y: r * 60 }),
  pixelToVisualAxial: (x, y) => ({ q: Math.round(x / 52), r: Math.round(y / 60) }),
}, {
  emit: (name, payload) => animationEvents.push({ name, payload }),
}, {
  pathSpeedPixelsPerSecond: 1000,
});
const pathEntity = {
  id: 'path-actor',
  getComponent: () => ({ entityType: 'player_character' }),
};
const pathToken = {
  x: 0,
  y: 0,
  _baseX: 0,
  _baseY: 0,
  _entityType: 'player_character',
  parent: { sortChildren() {} },
};
pathRenderer._tokens.set('path-actor', pathToken);
const pathFinished = pathRenderer.animatePath(pathEntity, [
  { q: 1, r: 0, h3: 'one' },
  { q: 2, r: 0, h3: 'two' },
]);
const pathMotion = pathRenderer._motions.get('path-actor');
animationFrame(pathMotion.lastTime + pathMotion.totalLength);
await pathFinished;
assert.equal(animationEvents.filter((event) => event.name === 'canvas:actor-motion').length, 1,
  'one animation pass crosses the full loaded path without per-hex tween restarts');
assert.deepEqual(
  { x: pathToken.x, y: pathToken.y },
  { x: 104, y: 0 },
  'the renderer lands at the final path H14 exactly',
);
const cancellablePath = pathRenderer.animatePath(pathEntity, [
  { q: 3, r: 0, h3: 'three' },
]);
assert.equal(pathRenderer.cancelMotion(pathEntity), true,
  'a timed-out path animation can release its movement waiters');
await cancellablePath;
assert.equal(pathRenderer._motions.size, 0,
  'cancelling the stale animation clears the renderer lock');
globalThis.window = previousWindow;

const sharedActor = { placement: { level_id: 0 } };
const sharedPosition = _resolveEntityPositionForViewedLevel(
  sharedActor,
  { q: 1, r: 2 },
  { q: 10, r: 20 },
  '8e0000000000001',
  -1,
  0,
  new Set(['8e0000000000001']),
);
assert.deepEqual(sharedPosition, { q: 10, r: 20 },
  'an actor on a shared H14 renders in the matching off-level projection');
const unsharedPosition = _resolveEntityPositionForViewedLevel(
  sharedActor,
  { q: 1, r: 2 },
  { q: 10, r: 20 },
  '8e0000000000099',
  -1,
  0,
  new Set(['8e0000000000001']),
);
assert.equal(unsharedPosition, null,
  'an actor on an unshared H14 does not render on another level');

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
const resolveCellEnd = gameShell.indexOf('\n  _facingForMovementDelta(', resolveCellStart);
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
const viewedLevelStart = gameShell.indexOf('  _applyViewedLevel() {');
const viewedLevelEnd = gameShell.indexOf('\n  _applyCachedViewedLevel(merged) {', viewedLevelStart);
const applyViewedLevel = new Function(
  `const shell = {${gameShell.slice(viewedLevelStart, viewedLevelEnd)}}; return shell._applyViewedLevel;`,
)();
let cachedViewApplies = 0;
const viewOnlyShell = {
  _runtimeBundlePayload: { marker: 'runtime' },
  _canonicalScope: { marker: 'scope' },
  _viewedLevelId: -1,
  canonicalScopeResolver: {
    mergeBundle: () => ({ map_visual_state: { marker: 'lower' } }),
  },
  _applyCachedViewedLevel(bundle) {
    cachedViewApplies += 1;
    assert.equal(bundle.map_visual_state.marker, 'lower');
    return true;
  },
  applyRuntimeStateBundle() {
    assert.fail('a view-only level switch must not rehydrate actor state');
  },
};
assert.equal(applyViewedLevel.call(viewOnlyShell), true);
assert.equal(cachedViewApplies, 1,
  'view-only level switching replaces only the rendered scene');
const moveStart = gameShell.indexOf('  async moveEntityWithinRoom(');
const moveEnd = gameShell.indexOf('\n  async handleMapActorDrop(', moveStart);
const LevelMethods = new Function(
  `const _getEntityDisplayName = () => 'Player';
   return class {
     ${gameShell.slice(levelMethodsStart, levelMethodsEnd)}
     ${gameShell.slice(moveStart, moveEnd)}
   };`,
)();
const lowerLevelButton = {
  hidden: true,
  disabled: true,
  textContent: '',
  title: '',
  setAttribute() {},
};
const upperLevelButton = {
  hidden: true,
  disabled: true,
  textContent: '',
  title: '',
  setAttribute() {},
};
const previousDocument = globalThis.document;
globalThis.document = {
  getElementById: (id) => ({
    'switch-map-level-lower': lowerLevelButton,
    'switch-map-level-upper': upperLevelButton,
  }[id] || null),
};
const levelMethods = LevelMethods.prototype;
const levelShell = {
  _syncSharedH14LevelButton: levelMethods._syncSharedH14LevelButton,
  mapVisualState: { map_meta: { h3_scope: { level_id: 0, h3_index_res14: '8e0000000000001' } } },
  launchCharacter: { placement: { h3_index_res14: '8e0000000000099' } },
  canvas: {
    app: {
      findHexByCoords: () => null,
    },
    fog: {
      isExploredAtHex: () => true,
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
levelShell._waitForCanvasGridRender = levelMethods._waitForCanvasGridRender.bind(levelShell);
levelShell._syncSharedH14LevelButton();
assert.equal(lowerLevelButton.hidden, false);
assert.equal(upperLevelButton.hidden, true);
assert.equal(lowerLevelButton.textContent, 'View Lower Level');
const h3 = levelShell._canonicalScope.manifest.actor_h3;
assert.equal(
  levelShell._resolveSharedH14LevelCapability(4, -3, 'missing-shared-h14', 'lower'),
  null,
  'a lower level is not offered when the actor H14 is absent from its projection',
);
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
  _isExploredWaypoint: () => true,
  _rejectInvalidWaypoint() {},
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
    assert.equal(lowerLevelButton.disabled, true);
    assert.equal(upperLevelButton.disabled, true);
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
    assert.equal(lowerLevelButton.disabled, true);
    assert.equal(upperLevelButton.disabled, true);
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
  assert.deepEqual(
    requests.shift().destination,
    { worldId: 'world', levelId: 0 },
    'missing client canonical tuple falls back to a server-resolved destination',
  );
  const middleH3 = '8e0000000000002';
  const finalH3 = '8e0000000000003';
  const renderedPath = new Map([
    [h3, { q: 4, r: -3 }],
    [middleH3, { q: 5, r: -3 }],
    [finalH3, { q: 5, r: -2 }],
  ]);
  const placements = [];
  levelShell.getEntityH3 = () => placements.at(-1) || h3;
  const automaticViewLevels = [];
  levelShell._viewedLevelId = 0;
  levelShell._applyViewedLevel = () => {
    automaticViewLevels.push(levelShell._viewedLevelId);
    return true;
  };
  levelShell._buildClientMovementPath = () => ({
    path: [h3, middleH3, middleH3, finalH3],
    pathSteps: [h3, middleH3, middleH3, finalH3].map((stepH3, index) => ({
      h14: stepH3,
      levelId: index < 2 ? 0 : -1,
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
  const sharedHexLevelChanges = [];
  levelShell.applyLocalEntityPlacement = (_entity, _roomId, _q, _r, stepH3, options = {}) => {
    if (placements.at(-1) === stepH3
      && Number.isInteger(options.levelId)
      && Number(levelShell._viewedLevelId) !== Number(options.levelId)) {
      sharedHexLevelChanges.push({ h3: String(stepH3), levelId: options.levelId });
      return;
    }
    placements.push(String(stepH3));
  };
  levelShell.canvas.tokens = {
    waitForMotion: async () => {},
    animatePath: async (_entity, path) => {
      levelShell.animatedSegments.push(path.map((step) => step.h3));
    },
  };
  levelShell.animatedSegments = [];
  let backgroundSyncCalls = 0;
  levelShell.syncCoordinatorStateFromServer = () => {
    backgroundSyncCalls += 1;
    return new Promise(() => {});
  };
  assert.equal(await levelShell.moveEntityWithinRoom(
    levelShell.findLaunchPlayerEntity(),
    'forest-map',
    5,
    -2,
    { hex_id: finalH3 },
  ), true);
  assert.deepEqual(
    placements,
    [middleH3, finalH3],
    'optimistic movement animates to the shared H14, switches levels, and continues the normal path',
  );
  assert.deepEqual(
    levelShell.animatedSegments,
    [[h3, middleH3], [middleH3, finalH3]],
    'the renderer receives one continuous path per viewed level',
  );
  assert.deepEqual(
    automaticViewLevels,
    [-1],
    'optimistic cross-level movement follows path level changes before resolving rendered cells',
  );
  assert.deepEqual(
    sharedHexLevelChanges,
    [{ h3: middleH3, levelId: -1 }],
    'the actor changes local level at the already-animated shared H14 before the map view switches',
  );
  assert.equal(requests.length, 1);
  assert.equal(
    backgroundSyncCalls,
    0,
    'client-authoritative movement commits without a server validation round trip',
  );
  requests.shift();
  levelShell._viewedLevelId = 0;
  levelShell.getEntityH3 = () => h3;
  levelShell._buildClientMovementPath = switchPathGuard;
  levelShell.applyLocalEntityPlacement = switchPlacementGuard;
  const viewedLevels = [];
  levelShell._applyViewedLevel = () => {
    viewedLevels.push(levelShell._viewedLevelId);
    return true;
  };
  assert.equal(await levelShell._switchSharedH14Level('lower'), true);
  assert.equal(lowerLevelButton.hidden, true);
  assert.equal(upperLevelButton.hidden, false);
  assert.equal(upperLevelButton.textContent, 'View Upper Level');
  assert.equal(upperLevelButton.disabled, false);
  assert.equal(await levelShell._switchSharedH14Level('upper'), true);
  assert.equal(lowerLevelButton.hidden, false);
  assert.equal(lowerLevelButton.textContent, 'View Lower Level');
  assert.equal(lowerLevelButton.disabled, false);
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
const sharedTransitionStart = gameShell.indexOf('  _isSharedLevelTransition(source, candidate) {');
const sharedTransitionEnd = gameShell.indexOf('\n  _movementSurfaceNeighbors(', sharedTransitionStart);
const targetResolverStart = gameShell.indexOf('  _movementSurfaceForTarget(targetH3, targetHex = null) {');
const targetResolverEnd = gameShell.indexOf('\n  _normalizeMovementCell(', targetResolverStart);
const SurfacePlanner = new Function(
  `return class {
    ${gameShell.slice(targetResolverStart, targetResolverEnd)}
    ${gameShell.slice(sharedTransitionStart, sharedTransitionEnd)}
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

const upperBoundary = makeSurfaceNode('8e-boundary', 0, 1, 0);
const lowerBoundary = makeSurfaceNode('8e-boundary', -1, 1, 0);
upperBoundary.cell.elevationFt = -20;
lowerBoundary.cell.elevationFt = 0;
assert.deepEqual(
  planner._movementSurfaceNeighbors(sharedStart0, upperBoundary).map(({ h14 }) => h14),
  [],
  'same-level planner does not treat the level boundary as an ordinary neighbor',
);
planner._movementSurfaceIndex = {
  byCoord: new Map([
    ['0:0', [sharedStart0, sharedStart1]],
    ['1:0', [upperBoundary, lowerBoundary]],
  ]),
  byH14: new Map([
    ['8e-start', [sharedStart0, sharedStart1]],
    ['8e-boundary', [upperBoundary, lowerBoundary]],
  ]),
};
assert(
  planner._movementSurfaceNeighbors(upperBoundary, lowerBoundary).includes(lowerBoundary),
  '-20 ft to 0 ft at a shared R14 is a valid cross-level transition',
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

const buildPathStart = gameShell.indexOf('  _buildClientMovementPath(entity, targetQ, targetR, targetH3, targetHex = null) {');
const buildPathEnd = gameShell.indexOf('\n  async moveEntityWithinRoom(', buildPathStart);
const facingHelpersStart = resolveCellEnd;
const facingHelpersEnd = buildPathStart;
const ClientPathBuilder = new Function(
  `return class {
    ${gameShell.slice(facingHelpersStart, facingHelpersEnd)}
    ${gameShell.slice(sharedTransitionStart, sharedTransitionEnd)}
    ${gameShell.slice(buildPathStart, buildPathEnd)}
  };`,
)();
const pathBuilder = new ClientPathBuilder();
const nearUpper = makeSurfaceNode('8e-near', 0, 1, 0);
const nearLower = makeSurfaceNode('8e-near', -1, 1, 0);
const farUpper = makeSurfaceNode('8e-far', 0, 3, 0);
const farLower = makeSurfaceNode('8e-far', -1, 3, 0);
const segmentedLowerTarget = makeSurfaceNode('8e-lower-target', -1, 2, 0);
const routeCalls = [];
pathBuilder._actorMovementSurfaceNode = () => sharedStart0;
pathBuilder._movementSurfaceForTarget = () => segmentedLowerTarget;
pathBuilder._movementSurfaceCell = (node) => node.cell;
pathBuilder._movementSurfaceIndex = {
  byH14: new Map([
    ['8e-start', [sharedStart0]],
    ['8e-near', [nearUpper, nearLower]],
    ['8e-far', [farUpper, farLower]],
    ['8e-lower-target', [segmentedLowerTarget]],
  ]),
};
pathBuilder.movementSystem = {
  hexDistance(q1, r1, q2, r2) {
    return Math.max(Math.abs(q1 - q2), Math.abs(r1 - r2), Math.abs((q1 + r1) - (q2 + r2)));
  },
  findPath: () => assert.fail('canonical surface routing should not fall back to q/r'),
  findSurfacePath(from, to) {
    routeCalls.push([from.levelId, from.h14, to.levelId, to.h14]);
    if (from === sharedStart0 && to === nearUpper) return [sharedStart0, nearUpper];
    if (from === sharedStart0 && to === farUpper) return [sharedStart0, nearUpper, farUpper];
    if (from === nearLower && to === segmentedLowerTarget) return [nearLower, segmentedLowerTarget];
    return null;
  },
};
const segmentedRoute = pathBuilder._buildClientMovementPath(
  { getComponent: () => ({ q: 0, r: 0 }) },
  3,
  0,
  segmentedLowerTarget.h14,
  { level_id: -1 },
);
assert.deepEqual(
  segmentedRoute.pathSteps.map(({ levelId, h14 }) => `${levelId}:${h14}`),
  ['0:8e-start', '0:8e-near', '-1:8e-near', '-1:8e-lower-target'],
  'cross-level planning reaches the closest shared H14 before routing to the lower target',
);
assert.deepEqual(
  routeCalls.at(-1),
  [-1, '8e-near', -1, '8e-lower-target'],
  'target-level path calculation starts from the shared H14 on that level',
);
assert.deepEqual(
  [segmentedRoute.pathSteps.at(-1).facing, segmentedRoute.pathSteps.at(-1).orientation],
  [2, 'se'],
  'movement updates facing from the final adjacent path step',
);

const boundaryStart = makeSurfaceNode('8e-boundary-start', 0, 0, 0);
const boundaryUpper = makeSurfaceNode('8e-boundary-end', 0, 1, 0);
const boundaryLower = makeSurfaceNode('8e-boundary-end', -1, 1, 0);
boundaryUpper.cell.elevationFt = -20;
boundaryLower.cell.elevationFt = 0;
pathBuilder._actorMovementSurfaceNode = () => boundaryStart;
pathBuilder._movementSurfaceForTarget = () => boundaryUpper;
pathBuilder._movementSurfaceIndex = {
  byH14: new Map([
    ['8e-boundary-start', [boundaryStart]],
    ['8e-boundary-end', [boundaryUpper, boundaryLower]],
  ]),
};
pathBuilder.movementSystem = {
  hexDistance(q1, r1, q2, r2) {
    return Math.max(Math.abs(q1 - q2), Math.abs(r1 - r2), Math.abs((q1 + r1) - (q2 + r2)));
  },
  findPath: () => assert.fail('canonical boundary routing should not fall back to q/r'),
  findSurfacePath(from, to) {
    assert.equal(from, boundaryStart);
    assert.equal(to, boundaryUpper);
    return [boundaryStart, boundaryUpper];
  },
};
const boundaryRoute = pathBuilder._buildClientMovementPath(
  { getComponent: () => ({ q: 0, r: 0 }) },
  1,
  0,
  boundaryUpper.h14,
  { level_id: 0 },
);
assert.deepEqual(
  boundaryRoute.pathSteps.map(({ levelId, h14 }) => `${levelId}:${h14}`),
  ['0:8e-boundary-start', '0:8e-boundary-end', '-1:8e-boundary-end'],
  'reaching -20 ft at a shared H14 appends the lower-level view transition',
);
assert.deepEqual(
  boundaryRoute.destination,
  {
    worldId: 'world',
    levelId: -1,
    dungeonId: 'surface',
    roomId: 'surface',
    q: 1,
    r: 0,
  },
  'cross-level movement sends the destination tuple already loaded on the client',
);

const orientStart = gameShell.indexOf('  _resolveHexOrientOption(q, r) {');
const orientEnd = gameShell.indexOf('\n  async _executeHexOrientation(', orientStart);
const OrientResolver = new Function(
  `return class {
    ${gameShell.slice(facingHelpersStart, facingHelpersEnd)}
    ${gameShell.slice(orientStart, orientEnd)}
  };`,
)();
const orientResolver = new OrientResolver();
const orientActor = {
  placement: { level_id: 0 },
  getComponent: () => ({ q: 0, r: 0 }),
};
orientResolver._getStateValue = () => orientActor;
orientResolver.canMoveEntityOnMap = () => true;
orientResolver.canDragEntityOnMap = () => true;
orientResolver.findLaunchPlayerEntity = () => orientActor;
orientResolver.mapVisualState = { map_meta: { h3_scope: { level_id: 0, viewed_level_id: 0 } } };
assert.deepEqual(
  [
    [0, -1],
    [1, -1],
    [1, 0],
    [0, 1],
    [-1, 1],
    [-1, 0],
  ].map(([q, r]) => orientResolver._resolveHexOrientOption(q, r).orientation),
  ['n', 'ne', 'se', 's', 'sw', 'nw'],
  'Orient accepts all six adjacent H14 directions without consulting terrain passability',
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
assert(controller.includes("['moveId', 'actorId', 'targetH3', 'path', 'path_steps', 'destination', 'facing', 'orientation']"));
assert(controller.includes('$data[\'path\']'));
assert(gameShell.includes("action === 'orient'")
  && gameShell.includes('Orient ${orient.orientation.toUpperCase() || \'\'}'),
  'right-click menu exposes Orient for adjacent hex selection');

console.log('client movement path authority test passed');
