'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

const roomService = read('src/Service/RoomEditorService.php');
const dungeonService = read('src/Service/DungeonEditorService.php');
const controller = read('src/Controller/RoomEditorController.php');
const shell = read('js/v2/editor/RoomEditorShell.js');
const dungeonShell = read('js/v2/editor/DungeonEditorShell.js');
const roomTemplate = read('templates/room-editor.html.twig');
const projection = read('js/v2/editor/DungeonMapProjection.js');
const entry = read('js/room-editor.js');
const statusCard = read('js/v2/editor/EditorDraftStatusCard.js');
const terrainTypes = read('js/v2/editor/terrainTypes.js');

assert(
  terrainTypes.includes("'fence'")
    && roomService.includes("'fence'")
    && read('config/schemas/canonical_room_aggregate.schema.json').includes('"fence"'),
  'Fence is a canonical room terrain type.',
);

assert(
  terrainTypes.includes("'grass'")
    && roomService.includes("'grass'")
    && read('config/schemas/canonical_room_aggregate.schema.json').includes('"grass"')
    && read('config/schemas/room.schema.json').includes('"grass"')
    && read('src/Service/Generation/GenerationVocabulary.php').includes("'grass'")
    && read('src/Service/ModuleConversion/ModuleSceneHexTraceService.php').includes("'grass'"),
  'Grass is a canonical terrain type across editor, validation, generation, conversion, and schemas.',
);

assert(roomService.includes("['district_drafts'] ="), 'street room drafts expose editable parent district drafts');
assert(dungeonService.includes('districtDraftsForRoom'), 'district draft discovery is owned by DungeonEditorService');
assert(
  roomTemplate.includes('{% block header_actions %}')
    && roomTemplate.includes('data-room-editor-action="new-room"')
    && roomTemplate.indexOf('data-room-editor-action="new-room"') < roomTemplate.indexOf('{% block gm %}'),
  'Room Editor exposes New Room as a page-header action before the GM and map',
);
assert(
  roomTemplate.includes('data-room-editor-action="trim-to-room"')
    && shell.includes("this._sendCommand('trim_to_room', {})"),
  'Room Editor can trim a district-sized template down to its authored room',
);
assert(controller.includes('dungeonDescribe') && controller.includes('dungeonCommand'), 'Room Editor uses the existing Dungeon Editor read and command APIs');
assert(shell.includes('restore_published_base'), 'untouched stale street drafts restore the dungeon-pinned room version');
assert(shell.includes("this.bus.emit('map:changed'"), 'district rooms are projected onto the Room Editor canvas');
assert(shell.includes('projectDungeonMap(') && dungeonShell.includes('projectDungeonMap('), 'Dungeon and Room editors share one map projection');
assert(projection.includes('coordinateSpec') && projection.includes('basePlacementId'), 'the shared projection supports room-local district composition');
assert(shell.includes("this._sendDistrictCommand(\n      'move_room_placement'"), 'district rooms move through the Dungeon Editor command authority');
assert(shell.includes("this._sendDistrictCommand(\n      'rotate_room_placement'"), 'district rooms rotate through the Dungeon Editor command authority');
assert(shell.includes('placement.placement_id !== context.streetPlacement.placement_id'), 'the street ground placement is excluded from the district room list');
assert(shell.includes('_renderDraftStatus') && statusCard.includes('options.districtRooms'), 'district rooms are included in the Placed in this room status list');
assert(statusCard.includes('District room ·') && statusCard.includes('/dungeoncrawler/room-editor/'), 'district room rows link to their individual Room Editors');
assert(shell.includes('Loading district room placements…'), 'room readiness remains loading until district placements finish loading');
assert(/RoomEditorShell\.js\?v=[^']+/.test(entry), 'the Room Editor entry point busts the district-composition module cache');

console.log('=== Room Editor district composition ===\nAll district composition contract assertions passed.');
