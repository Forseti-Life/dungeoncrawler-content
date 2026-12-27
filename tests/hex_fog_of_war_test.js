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
});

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
fog._clearFog();
fog._clearFog();
assert.strictEqual(removeCount, 1, 'fog overlay is detached exactly once');
assert.strictEqual(destroyCount, 1, 'fog overlay is destroyed exactly once');

console.log('Hex fog canonical sight-key authority passed.');
