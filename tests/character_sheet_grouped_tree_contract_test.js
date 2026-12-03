const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

const root = path.resolve(__dirname, '..');
const source = fs.readFileSync(
  path.join(root, 'js/character-sheet.js'),
  'utf8'
);
const template = fs.readFileSync(
  path.join(root, 'templates/character-sheet.html.twig'),
  'utf8'
);

assert.match(source, /function groupFeatCards/);
assert.match(source, /parentCard\.appendChild|group\.appendChild\(childCard\)/);
assert.match(source, /actionableDescendant/);
assert.match(source, /Starts a skill tree · View/);
assert.match(source, /Solo Skill/);
assert.match(template, /data-dc-sheet-feat/);
assert.match(template, /dc-sheet__expandable-description/);
const spellSection = template.slice(
  template.indexOf('{# Spellcasting #}'),
  template.indexOf('{# Conditions #}')
);
const featSection = template.slice(
  template.indexOf('{# Feats #}'),
  template.indexOf('{# Spellcasting #}')
);
assert.doesNotMatch(spellSection, /Metamagic Feats/);
assert.match(featSection, /Metamagic Feats/);
assert.match(template, /<h2[^>]*>Features<\/h2>/);
assert.doesNotMatch(template, /<h2[^>]*>Class Features<\/h2>/);
assert.match(source, /dc-sheet__progression-level--active/);
assert.match(source, /'Completed'/);

console.log('Character sheet grouped-tree contract passed.');
