const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const template = fs.readFileSync(
  path.join(root, 'templates/dungeon-editor.html.twig'),
  'utf8',
);
const shell = fs.readFileSync(
  path.join(root, 'js/v2/editor/DungeonEditorShell.js'),
  'utf8',
);
const authorTools = fs.readFileSync(
  path.join(root, 'templates/dungeon-editor-author-tools.html.twig'),
  'utf8',
);

assert(template.includes('<details class="room-editor__drawer-section">'));
assert(authorTools.includes('data-dungeon-editor-publish-version'));
assert(!authorTools.includes('{{ \'Version\'|t }}<input'));
assert(!authorTools.includes('Region id (auto if blank)'));
assert(authorTools.includes('Name (optional)'));
assert(!authorTools.includes('Drag a room on the canvas to move it.'));
assert(!authorTools.includes('Entry and exit name the two endpoints'));
assert(template.includes("{% include '@dungeoncrawler_content/dungeon-editor-author-tools.html.twig' %}"));
assert(!template.includes('data-dungeon-editor-author-drawer\n                 aria-label'));
assert(authorTools.includes('data-dungeon-editor-publish-status'));
assert(shell.includes('const requestedName = String(form.elements.name.value).trim();'));
assert(shell.includes('const name = requestedName || `Region ${(this.model.regions || []).length + 1}`;'));
assert(shell.includes("this._dom.publishVersion.value = this.publicationReadiness.suggested_version || '1.0.0';"));
assert(shell.includes("this._setPublishFeedback(`Publishing ${version}"));
assert(shell.includes("this._dom.authorDrawer.hidden = Boolean(this._dom.authorDrawerToggle) && !open;"));

console.log('dungeon drawer simplification contract passed');
