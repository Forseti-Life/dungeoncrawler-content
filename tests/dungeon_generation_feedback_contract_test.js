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
assert(template.includes('data-dungeon-editor-action="regenerate-district-ground"'));
assert(template.includes('data-dungeon-editor-regeneration-overlay'));
assert(template.includes('data-dungeon-editor-ground-options'));
assert(template.includes('data-dungeon-editor-site-options'));
assert(template.includes('data-dungeon-editor-ground-wall-percent'));
assert(template.includes('data-dungeon-editor-ground-grass-percent'));
assert(template.includes('data-dungeon-editor-ground-cave-summary'));
assert(template.includes('data-dungeon-editor-ground-route-summary'));
assert(shell.includes("this._setGenerationFeedback('Selecting published rooms and checking connections…', 'info');"));
assert(shell.includes('Generating the dungeon plan… ${elapsed}s elapsed.'));
assert(shell.includes("'generate_site'"));
assert(!shell.includes("this._buildStorylineSite"));
assert(shell.includes("this._setGenerationFeedback(message, 'error');"));
assert(shell.includes("this._dom.gmPlan?.scrollIntoView({ behavior: 'smooth', block: 'center' });"));
assert(shell.includes("'regenerate_district_ground'"));
assert(shell.includes('await this.refresh();'));
const regenerateMethod = shell.slice(
  shell.indexOf('async _regenerateDistrictGround()'),
  shell.indexOf('async _generateDungeonLayout()'),
);
assert(!regenerateMethod.includes('this._setBusy(true);'));
assert(shell.includes('const representedHexes = new Set();'));
assert(shell.includes('const uncoveredBaseHexes = this.model.base_hexes.filter'));
assert(regenerateMethod.includes("stage: 'gm-tool-request'"));
assert(regenerateMethod.includes("stage: 'refresh-complete'"));
assert(regenerateMethod.includes('await this.refresh({ preserveViewport: true });'));
assert(!regenerateMethod.includes("this.urls.draft"));
assert(regenerateMethod.includes('this._setRegenerationOverlay(true);'));
assert(regenerateMethod.includes('this._setRegenerationOverlay(false);'));
assert(regenerateMethod.includes('wall_percent: wallPercent'));

console.log('dungeon generation feedback contract passed');
