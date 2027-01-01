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
  sight_hex_keys: ['h3-sight', '1:0'],
  hearing_hex_keys: ['0:0', '1:0', '2:0', '3:0'],
  scent_hex_keys: ['0:0', '1:0'],
  sensory_config: {
    hearing: { range_ft: 15 },
    scent: { range_ft: 5 },
  },
});
fog._resolveSensoryArea = fog._resolveSightKeys;
fog._hasLineOfSight = (fromQ, fromR, toQ, toR) => toQ <= 2;

const hexContainer = {
  children: [
    { hexData: { q: 0, r: 0, h3_index_res14: 'h3-origin' } },
    { hexData: { q: 1, r: 0, h3_index_res14: 'h3-sight' } },
    { hexData: { q: 2, r: 0, h3_index_res14: 'h3-hidden' } },
  ],
};

const visible = fog._computeVisibleSet(
  { id: 'viewer' },
  { q: 0, r: 0 },
  hexContainer,
);

assert(visible.has('0_0'), 'origin is always visible');
assert(visible.has('1_0'), 'canonical H3 or q:r sight key reveals a hex');
assert(!visible.has('2_0'), 'uncanonical hex remains fogged');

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
assert.deepStrictEqual(
  fog._resolveActorPosition(staleEntity, { q: 102, r: 20 }),
  { q: 102, r: 20 },
  'animation refreshes keep explicit rendered step coordinates',
);
fog.hexCanvas = {
  currentMapVisualState: { map_meta: { h3_scope: { full_district: true } } },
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
assert(!reanchoredVisible.has('109_20'),
  'rendered-frame range still limits visibility after reanchoring');

const fills = [];
const previousPixi = global.PIXI;
global.PIXI = {
  Graphics: class {
    beginFill(color, alpha) { fills.push([color, alpha]); }
    lineStyle() {}
    moveTo() {}
    lineTo() {}
    closePath() {}
    endFill() {}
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

console.log('Hex fog canonical sight and sensory range authority passed.');
