const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const statusCard = fs.readFileSync(
  path.join(root, 'js/v2/editor/EditorDraftStatusCard.js'),
  'utf8',
);
const shell = fs.readFileSync(
  path.join(root, 'js/v2/editor/DungeonEditorShell.js'),
  'utf8',
);

assert(shell.includes('_roomLinksForFinding(finding)'));
assert(shell.includes('const placements = Array.isArray(this.model?.placements)'));
assert(shell.includes('this._roomEditorHref(roomId)'));
assert(shell.includes('roomLinksForFinding: (finding) => this._roomLinksForFinding(finding)'));
assert(statusCard.includes('options.roomLinksForFinding(finding)'));
assert(statusCard.includes('Open ${room.label || room.room_id || \'room\'} in Room Editor'));
assert(shell.includes('link.target = \'_blank\';'));

console.log('district room finding links contract passed');
