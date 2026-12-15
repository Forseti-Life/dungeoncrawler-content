const assert = require('assert');
const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
  path.join(__dirname, '../js/v2/editor/DungeonEditorShell.js'),
  'utf8',
);

assert(source.includes("this._dom.gmForm?.addEventListener('submit'"));
assert(source.includes("this._dom.gmSend?.addEventListener('click'"));
assert(source.includes("event.preventDefault();\n      this._submitGmMessage();"));
assert(source.includes("this._appendGmMessage('user', raw);"));
assert(source.includes("this._setGmState('Waiting on the Game Master Agent to respond…', 'info');"));
assert(source.includes("this._dom.gmSend.disabled = true;"));
assert(source.includes("this._submittingGm = false;"));
assert(source.includes("Enter a message before sending."));
assert(source.includes("if (this.draft?.status === 'published' || (!this.draft?.draft_id && this.model?.dungeon_id))"));
assert(source.includes('Waiting on the Game Master Agent to respond…'));
assert(source.includes('Game Master Agent response pending…'));
assert(source.includes("this._dom.gmPanel?.setAttribute('aria-busy', 'true')"));
assert(source.includes("this._clearGmPendingMessage();"));

console.log('dungeon GM composer contract passed');
