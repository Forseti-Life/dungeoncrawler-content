const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const shell = fs.readFileSync(
  path.join(root, 'js/v2/editor/DungeonEditorShell.js'),
  'utf8',
);
const template = [
  'templates/dungeon-editor.html.twig',
  'templates/dungeon-editor-author-tools.html.twig',
].map((file) => fs.readFileSync(path.join(root, file), 'utf8')).join('\n');

assert(template.includes('data-dungeon-editor-generation-status'));
assert(template.includes('role="status" aria-live="polite"'));
assert(template.includes('data-dungeon-editor-action="review-generated-plan"'));
assert(shell.includes("this._setGenerationFeedback('Selecting published rooms and checking connections…', 'info');"));
assert(shell.includes('Generating the dungeon plan… ${elapsed}s elapsed.'));
assert(shell.includes('Nothing was applied yet.'));
assert(shell.includes("this._setGenerationFeedback(message, 'error');"));
assert(shell.includes("this._dom.gmPlan?.scrollIntoView({ behavior: 'smooth', block: 'center' });"));

console.log('dungeon generation feedback contract passed');
