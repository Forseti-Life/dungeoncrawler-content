'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const dungeonShell = read('js/v2/editor/DungeonEditorShell.js');
const statusCard = read('js/v2/editor/EditorDraftStatusCard.js');
const storyline = read('js/gm-storyline-builder.js');
const dungeonSurface = read('src/Service/EditorGm/DungeonEditorGmSurface.php');
const storylineSurface = read('src/Service/EditorGm/StorylineBuilderGmSurface.php');
const harness = read('src/Service/EditorGm/EditorGmHarnessService.php');
const roomChildTool = read('src/Service/EditorGm/Tool/Dungeon/RevalidateChildRoomsTool.php');
const roomShell = read('js/v2/editor/RoomEditorShell.js');
const canvas = read('js/v2/canvas/HexCanvas.js');
const objectPanel = read('js/object-image-panel.js');

assert(dungeonSurface.includes('RevalidateChildRoomsTool'), 'Dungeon GM registers child room validation');
assert(storylineSurface.includes('RevalidateChildDungeonsTool'), 'Storyline GM registers child dungeon validation');
assert(dungeonShell.includes('revalidate_child_rooms'), 'Dungeon sidebar revalidates rooms through the GM tool');
assert(statusCard.includes('Revalidate') && statusCard.includes('onRevalidate'), 'linked room rows expose a revalidation button');
assert(statusCard.includes('(status.dungeons || [])') && statusCard.includes('(status.storylines || [])'), 'compact first-paint status projections may omit relation arrays');
assert(statusCard.includes("row.source === 'pinned_version'") && statusCard.includes('pinned version'), 'dungeon shortcuts label the frozen version used by the placement');
assert(roomShell.includes('definition_snapshot?.placeable?.visual'), 'placed objects resolve imagery from their immutable placement snapshots');
assert(roomShell.includes('_loadTerrainTextures') && canvas.includes('setTerrainTextures') && objectPanel.includes('dungeoncrawler:object-image-change'), 'generated terrain tiles are loaded into the canvas after lookup or generation');
assert(storyline.includes('revalidate_child_dungeons'), 'Storyline linked dungeon rows expose child revalidation');
assert(storyline.includes('Validating…'), 'Storyline revalidation has visible waiting feedback');
assert(!roomChildTool.includes('RoomEditorService'), 'Dungeon tool delegates validation instead of reaching the Room authority');
assert(harness.includes('executeChildValidation'), 'Harness executes lower-tier validation through the child surface');
assert(harness.includes('validationForRoom') && harness.includes('validationForDungeon'), 'Harness calls each owning child agent surface');
assert(roomShell.includes("this._getJson(openUrl)") && roomShell.includes('_ensureMutableDraft'), 'opening a published room is read-only until the first edit');
assert(dungeonShell.includes('this.urls.open') && dungeonShell.includes('_ensureMutableDraft()'), 'opening a published dungeon is read-only until the first edit');
assert(roomShell.includes('draft.authoring_status') && roomShell.includes('this.draft?.authoring_status'), 'read-only rooms retain their own authoring status after bootstrap context');
assert(dungeonShell.includes('current_state.rooms =') && dungeonShell.includes('this._renderGmContext()'), 'revalidation replaces the visible dungeon room row from the child result');
assert(roomShell.includes('scope: !this.draft?.draft_id') && roomShell.includes("searchParams.set('room_id', roomId)"), 'read-only room identity reaches the GM bootstrap and execute requests');
assert(harness.includes('assistant_response') && harness.includes('Invalid rooms:'), 'room validation returns an author-facing confirmation summary');
assert(harness.includes('Invalid dungeons:'), 'dungeon validation returns an author-facing confirmation summary');
assert(statusCard.includes('completion_percent') && statusCard.includes('Valid ·'), 'linked child rows distinguish validity from authoring completion');

console.log('=== Child validation controls ===\nAll child validation contract assertions passed.');
