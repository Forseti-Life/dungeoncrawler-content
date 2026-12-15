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

assert(shell.includes("if (button === 2)"), 'right-clicked map hexes open a properties editor');
assert(shell.includes("'edit_district_hex'"), 'the menu uses the canonical District GM hex-edit capability');
assert(shell.includes('pending.forEach(({ args, axial }) => this._queueHexEdit(args, axial))')
  && shell.includes('this._hexSaveQueue.push({ args, axial, attempts: 0 })'),
  'the popup queues background saves before waiting for the server');
assert(shell.includes('expected_revision: Number(this.model?.revision')
  && shell.includes("this._lastGmError?.code === 'district_draft_revision_conflict'"),
  'queued edits refresh and retry once with the latest district revision');
assert(tool.includes("'set_district_hex_properties'"), 'hex edits are trusted district-draft commands');
assert(dungeon.includes("case 'set_district_hex_properties'"), 'the district authority owns hex override mutations');
assert(dungeon.includes('district_hex_overrides'), 'hex properties stay in the editable district aggregate');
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
