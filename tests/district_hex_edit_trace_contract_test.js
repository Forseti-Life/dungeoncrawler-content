const assert = require('assert');
const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
  path.join(__dirname, '../js/v2/editor/DungeonEditorShell.js'),
  'utf8',
);

[
  'selection-submit',
  'queue-add',
  'request-start',
  'request-result',
  'request-finished',
  'optimistic-map-update',
  'pending-local-overlay',
  'refresh-stale-ignored',
  'refresh-start',
  'refresh-received',
  'read-model-projected',
  'map-projected',
  'canvas-grid-rendered',
].forEach((stage) => {
  assert(source.includes(`'${stage}'`), `${stage} trace is missing`);
});
assert(source.includes("console.info('[DungeonEditorShell:hex-edit]'"));
assert(source.includes('expectedRevision'));
assert(source.includes('currentModelRevision'));
assert(source.includes('matched'));
assert(source.includes("this._invokeGmTool('apply_dungeon_commands'"));
assert(source.includes('this._applyOptimisticHexEdits(queued);'));
assert(source.includes('this._hexSaveQueue.push(...queued);'));
assert(source.includes("}, false, true);"));
assert(source.includes('if (background) {'));
assert(source.includes('await this._waitForHexSaveQueue();'));
assert(source.includes('incomingRevision < localRevision'));
assert(source.includes('this._overlayPendingHexEdits(response.data);'));

console.log('district hex edit trace contract passed');
