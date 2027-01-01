'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const sourcePath = path.resolve(__dirname, '../js/v2/canvas/HexFogOfWar.js');
let source = fs.readFileSync(sourcePath, 'utf8');
source = source.replace(/^\/\* global PIXI \*\//m, '');
source = source.replace(/^export\s+/gm, '');
const HexFogOfWar = new Function(`${source}\nreturn HexFogOfWar;`)();

const fog = Object.create(HexFogOfWar.prototype);
fog._resolveSightKeys = () => ({
  level_id: 0,
  sight_hex_keys: ['h3-sight', '1:0'],
  hearing_hex_keys: ['0:0', '1:0', '2:0', '3:0'],
  scent_hex_keys: ['0:0', '1:0'],
  sensory_config: {
    hearing: { range_ft: 15 },
    scent: { range_ft: 5 },
  },
});
fog._resolveSensoryArea = fog._resolveSightKeys;
fog._hasLineOfSight = (fromQ, fromR, toQ, toR) => toQ <= 2 || toQ === 20;

const hexContainer = {
  children: [
    { hexData: { q: 0, r: 0, h3_index_res14: 'h3-origin' } },
    { hexData: { q: 1, r: 0, h3_index_res14: 'h3-sight' } },
    { hexData: { q: 2, r: 0, h3_index_res14: 'h3-hidden' } },
    { hexData: { q: 20, r: 0, h3_index_res14: 'h3-boundary' } },
    { hexData: { q: 21, r: 0, h3_index_res14: 'h3-outside' } },
  ],
};

const visible = fog._computeVisibleSet(
  { id: 'viewer' },
  { q: 0, r: 0 },
  hexContainer,
);

assert(visible.has('0_0'), 'origin is always visible');
assert(visible.has('1_0'), 'unobstructed client LOS reveals a nearby hex');
assert(visible.has('2_0'), 'client LOS does not depend on server sight-key selection');
assert(visible.has('20_0'), 'the 100 foot boundary is currently visible');
assert(!visible.has('21_0'), 'client LOS never extends beyond 100 feet');

const sensory = fog._computeSensorySets({ id: 'viewer' }, { q: 0, r: 0 }, {
  children: [
    { hexData: { q: 0, r: 0, h3_index_res14: 'h3-origin' } },
    { hexData: { q: 1, r: 0, h3_index_res14: 'h3-sight' } },
    { hexData: { q: 2, r: 0, h3_index_res14: 'h3-hidden' } },
    { hexData: { q: 3, r: 0, h3_index_res14: 'h3-blocked' } },
  ],
});
assert.deepStrictEqual([...sensory.hearing], ['0_0', '1_0', '2_0'],
  'hearing fills its flood range through the shared LOS rule');
assert.deepStrictEqual([...sensory.scent], ['0_0', '1_0'],
  'scent fills its flood range through the shared LOS rule');
assert.deepStrictEqual([...sensory.overlap], ['0_0', '1_0'],
  'hearing and scent overlap is tracked for a distinct blue tint');
assert(!sensory.hearing.has('3_0'), 'sense ranges stop behind an LOS blocker');

fog._resolveRenderedActorPosition = (entity, fallback) => (
  entity?.placement?.h3Index === 'h3-origin' ? { q: 100, r: 20 } : fallback
);
const staleEntity = {
  placement: { h3Index: 'h3-origin' },
  getComponent(name) {
    return name === 'PositionComponent' ? { q: -1, r: 0 } : { perception: 0 };
  },
};
assert.deepStrictEqual(
  fog._resolveActorPosition(staleEntity),
  { q: 100, r: 20 },
  'grid refreshes resolve the actor H14 into the current rendered frame',
);
const exploredHex = { hexData: { q: 4, r: -3 }, roomHexData: {} };
fog.hexCanvas = { hexContainer: { children: [exploredHex] } };
fog._activeDiscovered = new Set([fog._explorationKey(exploredHex)]);
fog._calculating = false;
assert.strictEqual(fog.isExploredAtHex(4, -3), true, 'explored H14 cells remain valid click targets');
assert.strictEqual(fog.isExploredAtHex(5, -3), false, 'unexplored H14 cells cannot become waypoints');
fog._calculating = true;
assert.strictEqual(fog.isExploredAtHex(4, -3), true,
  'the last completed exploration state remains interactive while LOS recalculates');
const staleDiscoveryFog = new HexFogOfWar(
  { currentMapVisualState: { map_meta: { h3_scope: { level_id: 0 } } } },
  { on: () => () => {} },
  () => true,
  () => null,
);
const staleDiscoveryHex = {
  hexData: { q: 1, r: 0 },
  roomHexData: { q: 1, r: 0, h3_index_res14: 'stale-discovered', is_discovered: true },
};
const validatedDiscovery = staleDiscoveryFog._resolveDiscoveredHexes(
  { id: 'viewer' },
  new Set(),
  { children: [staleDiscoveryHex] },
);
assert(!validatedDiscovery.has(staleDiscoveryFog._explorationKey(staleDiscoveryHex)),
  'server discovery flags alone cannot bypass current wall-filtered LOS');
assert.deepStrictEqual(
  fog._resolveActorPosition(staleEntity, { q: 102, r: 20 }),
  { q: 102, r: 20 },
  'animation refreshes keep explicit rendered step coordinates',
);
fog.hexCanvas = {
  currentMapVisualState: {
    map_meta: { h3_scope: { full_district: true, level_id: 0, viewed_level_id: 0 } },
  },
};
fog._hasLineOfSight = () => true;
const reanchoredVisible = fog._computeVisibleSet(staleEntity, { q: 100, r: 20 }, {
  children: [
    { hexData: { q: 100, r: 20, h3_index_res14: 'h3-origin' } },
    { hexData: { q: 101, r: 20, h3_index_res14: 'h3-near' } },
    { hexData: { q: 109, r: 20, h3_index_res14: 'h3-outside' } },
  ],
});
assert(reanchoredVisible.has('100_20') && reanchoredVisible.has('101_20'),
  'full-district visibility is centered on the rendered actor H14');
assert(reanchoredVisible.has('109_20'),
  'visibility continues to far loaded H14 cells within the 100 foot cap');

const sharedVerticalHex = {
  hexData: { q: 1, r: 0 },
  roomHexData: { h3_index_res14: 'shared-vertical-h14', level_id: 0 },
};
fog.hexCanvas = { currentMapVisualState: { map_meta: { h3_scope: { viewed_level_id: 0 } } } };
const upperExplorationKey = fog._explorationKey(sharedVerticalHex);
sharedVerticalHex.roomHexData.level_id = -1;
fog.hexCanvas.currentMapVisualState.map_meta.h3_scope.viewed_level_id = -1;
const lowerExplorationKey = fog._explorationKey(sharedVerticalHex);
assert(
  upperExplorationKey !== lowerExplorationKey
    && upperExplorationKey === '0:shared-vertical-h14'
    && lowerExplorationKey === '-1:shared-vertical-h14',
  'exploration memory is partitioned by vertical level for the same H14',
);

const addedOverlays = [];
const offLevelFog = Object.create(HexFogOfWar.prototype);
offLevelFog._enabled = true;
offLevelFog._fogOverlay = null;
offLevelFog._sensoryOverlay = null;
offLevelFog._resolveRenderedActorPosition = () => null;
offLevelFog.hexCanvas = {
  currentMapVisualState: { map_meta: { h3_scope: { full_district: true } } },
  hexContainer: { children: [{ hexData: { q: 1, r: 0 } }, { hexData: { q: 2, r: 0 } }] },
  fxContainer: { addChild: (overlay) => addedOverlays.push(overlay) },
};
offLevelFog._buildFogOverlay = (_container, set) => ({ visible: set });
offLevelFog._buildUnexploredOverlay = () => ({ unexplored: true });
const previousWindow = global.window;
global.window = { PIXI: {} };
offLevelFog._refresh({
  getComponent: () => ({ q: 0, r: 0 }),
});
global.window = previousWindow;
assert.strictEqual(addedOverlays.length, 2, 'off-level view renders fog and unexplored overlays');
assert.strictEqual(addedOverlays[0].visible.size, 0, 'off-level fog covers every hex on the viewed level');
assert.strictEqual(addedOverlays[1].unexplored, true, 'off-level unexplored overlay is rendered above fog');

const sharedOffLevelAdded = [];
const sharedOffLevelHex = {
  hexData: { q: 1, r: 0, h3_index_res14: 'shared-lower' },
  roomHexData: { q: 1, r: 0, h3_index_res14: 'shared-lower', level_id: -1 },
};
const sharedOffLevelFog = new HexFogOfWar(
  {
    currentMapVisualState: {
      map_meta: { h3_scope: { full_district: true, level_id: 0, viewed_level_id: -1 } },
    },
    hexContainer: { children: [sharedOffLevelHex] },
    fxContainer: { addChild: (overlay) => sharedOffLevelAdded.push(overlay) },
  },
  { on: () => () => {}, emit() {} },
  () => assert.fail('off-level shared H14 must not calculate lower-level LOS'),
  () => null,
  null,
  null,
  () => ({ q: 1, r: 0, actorLevelOnView: false }),
);
sharedOffLevelFog._enabled = true;
sharedOffLevelFog._resolveDiscoveredHexes = (_entity, visible) => {
  assert.strictEqual(visible.size, 0, 'an off-level shared token does not discover lower-level H14s');
  return new Set(['0:shared-lower']);
};
let sharedActorVisible = null;
let sharedUnexploredVisible = null;
sharedOffLevelFog._buildFogOverlay = (_container, visible) => {
  sharedActorVisible = visible;
  return { kind: 'fog' };
};
sharedOffLevelFog._buildUnexploredOverlay = (_container, discovered, visible) => {
  assert(!discovered.has('-1:shared-lower'),
    'upper-level discovery is not copied to the lower-level shared H14');
  sharedUnexploredVisible = visible;
  return { kind: 'unexplored' };
};
global.window = { PIXI: {} };
sharedOffLevelFog._refresh({
  getComponent: () => ({ q: 1, r: 0 }),
});
global.window = previousWindow;
assert(sharedActorVisible?.has('1_0') && sharedUnexploredVisible?.has('1_0'),
  'the shared actor token remains visible without revealing surrounding lower-level hexes');
assert.strictEqual(sharedOffLevelAdded.length, 2,
  'the off-level shared actor view renders only fog and unexplored overlays');
assert(source.includes('dc:explored-h14:${viewerId}:level:${levelId}'),
  'exploration storage is identified directly by viewer and signed level');

fog.hexCanvas = {
  currentMapVisualState: {
    map_meta: { h3_scope: { level_id: 0, viewed_level_id: -1, full_district: true } },
  },
};
fog._resolveSightKeys = () => ({
  level_id: 0,
  sight_hex_keys: ['0:0', '1:0'],
});
fog._resolveSensoryArea = () => ({
  level_id: 0,
  sensory_config: {
    hearing: { range_ft: 5 },
    scent: { range_ft: 5 },
  },
});
const levelScopedVisible = fog._computeVisibleSet(
  { id: 'viewer' },
  { q: 0, r: 0 },
  {
    children: [
      { hexData: { q: 0, r: 0 } },
      { hexData: { q: 1, r: 0 } },
    ],
  },
);
assert.deepStrictEqual(
  [...levelScopedVisible],
  ['0_0', '1_0'],
  'client LOS recalculates from the shared rendered H14 on the active level',
);
const levelScopedSensory = fog._computeSensorySets(
  { id: 'viewer' },
  { q: 0, r: 0 },
  { children: [{ hexData: { q: 1, r: 0 } }] },
);
assert(
  levelScopedSensory.hearing.size === 0
    && levelScopedSensory.scent.size === 0
    && levelScopedSensory.overlap.size === 0,
  'hearing and scent scopes do not bleed into another viewed level',
);

const calculationEvents = [];
const scheduledFog = Object.create(HexFogOfWar.prototype);
scheduledFog.bus = { emit: (name, detail) => calculationEvents.push({ name, detail }) };
scheduledFog._refreshGeneration = 0;
scheduledFog._refreshAnimationFrame = null;
scheduledFog._refreshTimeout = null;
scheduledFog._calculating = false;
let frameCallback = null;
let timerCallback = null;
const previousRequestAnimationFrame = global.requestAnimationFrame;
const previousCancelAnimationFrame = global.cancelAnimationFrame;
const previousSetTimeout = global.setTimeout;
const previousClearTimeout = global.clearTimeout;
global.requestAnimationFrame = (callback) => {
  frameCallback = callback;
  return 12;
};
global.cancelAnimationFrame = () => {};
global.setTimeout = (callback) => {
  timerCallback = callback;
  return 13;
};
global.clearTimeout = () => {};
let scheduledRefreshes = 0;
scheduledFog._refresh = () => {
  scheduledRefreshes += 1;
  scheduledFog._setCalculating(false);
};
scheduledFog._scheduleRefresh({ id: 'viewer' });
assert.strictEqual(calculationEvents.at(-1).detail.active, true,
  'LOS calculation status appears before the expensive refresh runs');
assert.strictEqual(scheduledRefreshes, 0, 'LOS calculation waits for the initial status paint');
timerCallback();
assert.strictEqual(scheduledRefreshes, 1, 'LOS calculation runs once after the paint boundary');
assert.strictEqual(calculationEvents.at(-1).detail.active, false,
  'LOS calculation status clears when the refresh completes');
global.requestAnimationFrame = previousRequestAnimationFrame;
global.cancelAnimationFrame = previousCancelAnimationFrame;
global.setTimeout = previousSetTimeout;
global.clearTimeout = previousClearTimeout;

const fills = [];
const previousPixi = global.PIXI;
global.PIXI = {
  Container: class {
    constructor() {
      this.children = [];
      this.destroyed = false;
    }
    addChild(child) { this.children.push(child); child.parent = this; }
    removeChild(child) {
      this.children = this.children.filter((candidate) => candidate !== child);
      child.parent = null;
    }
    destroy() { this.destroyed = true; }
  },
  Graphics: class {
    beginFill(color, alpha) { fills.push([color, alpha]); }
    lineStyle() {}
    moveTo() {}
    lineTo() {}
    closePath() {}
    endFill() {}
    addChild() {}
    destroy() { this.destroyed = true; }
  },
};
fog.hexCanvas = {
  config: { hexSize: 20 },
  hexVisualPosition: (q, r) => ({ x: q * 20, y: r * 20 }),
};
fog._buildSensoryOverlay({
  children: [
    { hexData: { q: 0, r: 0 } },
    { hexData: { q: 1, r: 0 } },
    { hexData: { q: 2, r: 0 } },
  ],
}, {
  hearing: new Set(['0_0', '1_0', '2_0']),
  scent: new Set(['0_0', '1_0']),
  overlap: new Set(['0_0', '1_0']),
});
global.PIXI = previousPixi;
assert.deepStrictEqual(fills.map(([color]) => color), [0x93c5fd, 0x93c5fd, 0xfde68a],
  'sensory overlay paints overlap/scent blue and hearing-only light yellow');

const movementListeners = {};
const movementRefreshes = [];
const deferredFog = Object.create(HexFogOfWar.prototype);
deferredFog._movementActive = false;
deferredFog._unsubs = [];
deferredFog._enabled = true;
deferredFog._lastActorCellKey = '';
deferredFog._deferredRefreshViewer = null;
deferredFog._deferredRefreshTimer = null;
deferredFog._resolveViewer = () => ({ id: 'viewer' });
deferredFog.bus = {
  on(name, callback) {
    movementListeners[name] = callback;
    return () => {};
  },
};
deferredFog._scheduleRefresh = (entity) => movementRefreshes.push(entity);
const previousMovementSetTimeout = global.setTimeout;
const previousMovementClearTimeout = global.clearTimeout;
global.setTimeout = () => 42;
global.clearTimeout = () => {};
deferredFog.init();
movementRefreshes.length = 0;
movementListeners['canvas:movement-active']({ entity: { id: 'viewer' }, active: true });
movementListeners['canvas:grid-rendered']();
assert.strictEqual(movementRefreshes.length, 0, 'in-flight level swaps do not calculate LOS');
movementListeners['canvas:movement-active']({
  entity: { id: 'viewer' },
  active: false,
  deferRefresh: true,
});
movementListeners['canvas:grid-rendered']();
assert.strictEqual(movementRefreshes.length, 1, 'the final grid refresh produces one LOS calculation');
movementRefreshes.length = 0;
movementListeners['canvas:viewed-level-changed']();
assert.strictEqual(
  movementRefreshes.length,
  1,
  'view-only level changes refresh LOS even without an actor movement event',
);
movementRefreshes.length = 0;
movementListeners['canvas:movement-active']({ entity: { id: 'viewer' }, active: true });
movementListeners['canvas:viewed-level-changed']();
movementListeners['canvas:movement-active']({
  entity: { id: 'viewer' },
  active: false,
  deferRefresh: true,
});
assert.strictEqual(
  movementRefreshes.length,
  2,
  'a level change refreshes immediately and again when movement reaches its endpoint',
);
global.setTimeout = previousMovementSetTimeout;
global.clearTimeout = previousMovementClearTimeout;

global.PIXI = {
  Container: class {
    constructor() {
      this.children = [];
      this.destroyed = false;
    }
    addChild(child) { this.children.push(child); child.parent = this; }
    removeChild(child) {
      this.children = this.children.filter((candidate) => candidate !== child);
      child.parent = null;
    }
    destroy() { this.destroyed = true; }
  },
  Graphics: class {
    beginFill(color, alpha) { fills.push(['unexplored', color, alpha]); }
    lineStyle() {}
    moveTo() {}
    lineTo() {}
    closePath() {}
    endFill() {}
    addChild() {}
    destroy() { this.destroyed = true; }
  },
};
fog._buildUnexploredOverlay({
  children: [
    { hexData: { q: 0, r: 0, h3_index_res14: 'seen' } },
    { hexData: { q: 1, r: 0, h3_index_res14: 'unseen' } },
  ],
}, new Set(['seen']));
global.PIXI = previousPixi;
assert(
  fills.some((fill) => fill[0] === 'unexplored' && fill[1] === 0x000000 && fill[2] === 1),
  'unexplored H14 cells receive an opaque black overlay',
);

let removeCount = 0;
let destroyCount = 0;
fog._fogOverlay = {
  destroyed: false,
  parent: { removeChild: () => { removeCount++; } },
  destroy() {
    destroyCount++;
    this.destroyed = true;
  },
};
fog._sensoryOverlay = {
  destroyed: false,
  parent: { removeChild: () => { removeCount++; } },
  destroy() {
    destroyCount++;
    this.destroyed = true;
  },
};
fog._clearFog();
fog._clearFog();
assert.strictEqual(removeCount, 2, 'fog and sensory overlays are detached exactly once');
assert.strictEqual(destroyCount, 2, 'fog and sensory overlays are destroyed exactly once');

const gameShellSource = fs.readFileSync(
  path.resolve(__dirname, '../js/v2/GameShell.js'),
  'utf8',
);
const lineOfSightStart = gameShellSource.indexOf('  hasLineOfSight(fromQ, fromR, toQ, toR) {');
const lineOfSightEnd = gameShellSource.indexOf('  getHostileTargets(actor) {', lineOfSightStart);
const lineOfSightSource = gameShellSource.slice(lineOfSightStart, lineOfSightEnd);
assert(
  lineOfSightStart >= 0
    && lineOfSightEnd > lineOfSightStart
    && !lineOfSightSource.includes('findLaunchPlayerEntity')
    && !lineOfSightSource.includes('findHexByH3'),
  'full-district LOS uses the resolved origin once instead of re-finding the actor for every ray',
);

let candidateRangeCalls = 0;
fog.hexCanvas = {
  currentMapVisualState: {
    map_meta: { h3_scope: { level_id: 0, viewed_level_id: 0 } },
  },
  getRenderedHexesInRange(q, r, radius) {
    candidateRangeCalls += 1;
    assert.deepStrictEqual([q, r, radius], [0, 0, 20],
      'visibility requests only the 20-hex indexed neighborhood');
    return [
      { hexData: { q: 0, r: 0 } },
      { hexData: { q: 20, r: 0 } },
    ];
  },
};
fog._lineOfSightCache = new Map();
fog._hasLineOfSight = () => true;
const indexedVisible = fog._computeVisibleSet(
  { id: 'viewer' },
  { q: 0, r: 0 },
  { children: Array.from({ length: 2401 }, (_, index) => ({
    hexData: { q: index, r: 50 },
  })) },
);
assert.strictEqual(candidateRangeCalls, 1, 'LOS candidates come from one coordinate-index query');
assert.deepStrictEqual([...indexedVisible], ['0_0', '20_0'],
  'the LOS pass does not scan rendered children outside its indexed range');

let overlayDraws = 0;
global.PIXI = {
  Container: class {
    constructor() {
      this.children = [];
    }
    addChild(child) { this.children.push(child); child.parent = this; }
    removeChild(child) {
      this.children = this.children.filter((candidate) => candidate !== child);
      child.parent = null;
    }
  },
  Graphics: class {
    beginFill() { overlayDraws += 1; }
    lineStyle() {}
    moveTo() {}
    lineTo() {}
    closePath() {}
    endFill() {}
    destroy() { this.destroyed = true; }
  },
};
const persistentFog = new HexFogOfWar(
  {
    _sourceMapSerial: 4,
    config: { hexSize: 20 },
    hexVisualPosition: (q, r) => ({ x: q * 20, y: r * 20 }),
  },
  { on: () => () => {} },
  () => true,
  () => null,
);
const overlayHexContainer = {
  children: [
    { hexData: { q: 0, r: 0 } },
    { hexData: { q: 1, r: 0 } },
  ],
};
const firstOverlay = persistentFog._buildFogOverlay(overlayHexContainer, new Set());
persistentFog._fogOverlay = firstOverlay;
const secondOverlay = persistentFog._buildFogOverlay(
  overlayHexContainer,
  new Set(['0_0']),
);
assert.strictEqual(secondOverlay, firstOverlay, 'fog refresh reuses the persistent overlay container');
assert.strictEqual(secondOverlay._hexGraphics.size, 1,
  'fog delta patch removes only the newly visible hex');
assert.strictEqual(overlayDraws, 2,
  'unchanged fog hex graphics are not redrawn on the next refresh');
global.PIXI = previousPixi;

const initialCoverEvents = [];
global.PIXI = {
  Container: class {
    constructor() {
      this.children = [];
      this.destroyed = false;
    }
    addChild(child) { this.children.push(child); child.parent = this; }
    removeChild(child) {
      this.children = this.children.filter((candidate) => candidate !== child);
      child.parent = null;
    }
  },
  Graphics: class {
    beginFill(color) { initialCoverEvents.push(color === 0x000000 ? 'cover' : 'paint'); }
    lineStyle() {}
    moveTo() {}
    lineTo() {}
    closePath() {}
    endFill() {}
    destroy() { this.destroyed = true; }
  },
};
const initialFxContainer = {
  children: [],
  addChild(child) { this.children.push(child); child.parent = this; },
  removeChild(child) {
    this.children = this.children.filter((candidate) => candidate !== child);
    child.parent = null;
  },
  getChildIndex(child) { return this.children.indexOf(child); },
  setChildIndex(child, index) {
    this.children = this.children.filter((candidate) => candidate !== child);
    this.children.splice(index, 0, child);
  },
};
const initialCoverFog = new HexFogOfWar(
  {
    _sourceMapSerial: 8,
    config: { hexSize: 20 },
    hexVisualPosition: (q, r) => ({ x: q * 20, y: r * 20 }),
    hexContainer: {
      children: [
        { hexData: { q: 0, r: 0 } },
        { hexData: { q: 1, r: 0 } },
      ],
    },
    fxContainer: initialFxContainer,
  },
  { on: () => () => {} },
  () => true,
  () => ({ id: 'viewer' }),
);
initialCoverFog._scheduleRefresh = () => initialCoverEvents.push('schedule');
const previousInitialWindow = global.window;
global.window = { PIXI: global.PIXI };
initialCoverFog.init();
global.window = previousInitialWindow;
global.PIXI = previousPixi;
assert.deepStrictEqual(
  initialCoverEvents,
  ['cover', 'cover', 'schedule'],
  'initialization draws the full opaque unexplored layer before scheduling LOS',
);
assert.strictEqual(
  initialCoverFog._unexploredOverlay?._hexGraphics?.size,
  2,
  'initialization covers every rendered hex synchronously',
);

console.log('Hex fog canonical sight and sensory range authority passed.');
