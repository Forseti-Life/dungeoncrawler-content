const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const shell = read('js/v2/editor/DungeonEditorShell.js');
const roomShell = read('js/v2/editor/RoomEditorShell.js');
const canvas = read('js/v2/canvas/HexCanvas.js');
const tool = read('src/Service/EditorGm/Tool/Dungeon/EditDistrictHexTool.php');
const dungeon = read('src/Service/DungeonEditorService.php');
const room = read('src/Service/RoomEditorService.php');
const css = read('css/editor-page.css');
const harness = read('src/Service/EditorGm/EditorGmHarnessService.php');
const hexCanvas = read('js/v2/canvas/HexCanvas.js');

assert(
  hexCanvas.includes('fence: { fillColor:')
    && hexCanvas.includes("terrainKey"),
  'Fence terrain is rendered by the shared hex canvas.',
);

assert(
  hexCanvas.includes('grass: { fillColor: 0x3f7d20, lineColor: 0xa3e635 }'),
  'Grass terrain is rendered by the shared hex canvas.',
);

assert(shell.includes("if (button === 2)"), 'right-clicked map hexes open a properties editor');
assert(tool.includes("'edit_district_hex'")
  && shell.includes('set_district_hex_properties'), 'the menu uses the canonical District GM hex-edit capability');
assert(shell.includes('_queueHexEdits(pending)')
  && shell.includes('this._hexSaveQueue.push(...queued)'),
  'the popup queues background saves before waiting for the server');
assert(shell.includes("const commands = batch.map")
  && shell.includes('_queueHexEdits(items)')
  && shell.includes('commands'),
  'district hex edits save directly and assume success');
assert(tool.includes("'set_district_hex_properties'"), 'hex edits are trusted district-draft commands');
assert(dungeon.includes("case 'set_district_hex_properties'"), 'the district authority owns hex override mutations');
assert(shell.includes("type === 'set_district_hex_properties'")
  && shell.includes('preserveViewport'), 'successful hex saves preserve the map viewport');
assert(dungeon.includes('district_hex_overrides'), 'hex properties stay in the editable district aggregate');
const projection = read('js/v2/editor/DungeonMapProjection.js');
assert(projection.includes('storyline-actor:')
  && projection.includes("family: 'actor'")
  && shell.includes('storyline_actors')
  && projection.indexOf("(model?.storyline_actors || []).forEach")
      > projection.indexOf("(model?.storyline_items || []).forEach"),
  'storyline actors are projected into district map actor objects');
assert(canvas.includes("family === 'actor'")
  && canvas.includes('object?.name'),
  'district map actor tokens display their actor names');
assert(shell.includes('Storyline actor')
  && shell.includes('set_storyline_actor_location')
  && dungeon.includes('set_storyline_actor_location')
  && dungeon.includes('storyline_actor_locations'), 'storyline actors use the same tactical hex placement flow as items');
assert(harness.includes("$definition->name !== 'edit_district_hex'"),
  'trusted hex draft edits do not rerun full district validation after every click');
assert(css.includes('.dungeon-editor__hex-menu'), 'the right-click editor has dedicated positioning and form styling');
assert(roomShell.includes("canvas:hex-contextmenu")
  && roomShell.includes("'set_hex_properties'")
  && roomShell.includes('_queueHexSave'),
  'Room Editor uses the same right-click, background-save, draft-only hex workflow');
assert(shell.includes("_openHexSelectionProperties(Array.from(gesture.selected.values())")
  && roomShell.includes("_openHexSelectionProperties(Array.from(gesture.selected.values())"),
  'left-drag selects multiple hexes in District and Room editors');
assert(shell.includes('renderer?.screen')
  && roomShell.includes('renderer?.screen'),
  'drag selection maps CSS pointer coordinates into the renderer screen scale');
assert(shell.includes("event.button === 0 ? 'select' : 'pan'")
  && roomShell.includes("event.button === 0 ? 'select' : 'pan'"),
  'right-click hold pans while left-click drag selects hexes');
assert(canvas.includes("button: event.data?.button ?? 0"), 'the map forwards the right mouse button to the editor');
assert(canvas.includes("canvas:hex-contextmenu"), 'the DOM contextmenu event is converted to a reliable hex event');
assert(shell.includes("addEventListener('contextmenu', this._contextMenu)")
  && shell.includes('this._pointerToAxial(event.clientX, event.clientY)'),
  'the District Editor owns a repeatable DOM-level right-click handler');

console.log('District hex properties contract passed.');
