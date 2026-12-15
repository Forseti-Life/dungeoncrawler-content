const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const dungeon = fs.readFileSync(
  path.join(root, 'js/v2/editor/DungeonEditorShell.js'),
  'utf8',
);
const room = fs.readFileSync(
  path.join(root, 'js/v2/editor/RoomEditorShell.js'),
  'utf8',
);

assert(dungeon.includes('if (event.button === 0 && this._movablePlacementAt(axial))'));
assert(dungeon.includes('_movablePlacementAt(axial)'));
assert(dungeon.includes('!this._isDistrictGround(placement.placement_id)'));
assert(room.includes('if (event.button === 0 && this._hexHasInteractiveContent(axial.q, axial.r))'));
assert(dungeon.includes('step: targets.map((target) => target.axial)'));
assert(room.includes('step: targets.map((target) => target.axial)'));

console.log('district pointer interaction contract passed');
