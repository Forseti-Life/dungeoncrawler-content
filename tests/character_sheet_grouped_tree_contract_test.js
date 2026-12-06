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
const characterViewController = fs.readFileSync(
  path.join(root, 'src/Controller/CharacterViewController.php'),
  'utf8'
);
const progressionTool = fs.readFileSync(
  path.join(
    root,
    'src/Service/EditorGm/Tool/Character/CharacterProgressionTool.php'
  ),
  'utf8'
);

assert.match(source, /function groupFeatCards/);
assert.match(source, /parentCard\.appendChild|group\.appendChild\(childCard\)/);
assert.match(source, /actionableDescendant/);
assert.match(source, /Starts a skill tree · View/);
assert.match(source, /Solo Skill/);
assert.match(template, /data-dc-sheet-feat/);
assert.match(template, /dc-sheet__expandable-description/);
assert.match(template, /dc-sheet__sensory-profile/);
assert.match(template, /perception\.sensory\.speaking_ranges_ft\.whisper/);
assert.match(
  characterViewController,
  /actorProfile\([\s\S]*record->instance_id/
);
assert.match(template, /inventory-panel--sheet/);
assert.match(template, /data-dc-sheet-inventory/);
assert.match(template, /data-dc-inventory-action/);
assert.match(source, /\/api\/inventory\/character\//);
assert.match(template, /inventory-panel__currency/);
assert.match(template, /inventory-panel__slot-grid/);
assert.match(template, /hexmap-quest-journal--sheet/);
assert.match(template, /quest-tree-node/);
assert.match(template, /data-character-gm-chat/);
assert.match(template, /Ask the Game Master Agent/);
assert.match(template, /characterSheetGmInput/);
assert.match(characterViewController, /dungeoncrawlerCharacterGm/);
assert.match(
  characterViewController,
  /character-creation-gm-chat/
);
assert.match(
  progressionTool,
  /get_character_progression_status/
);
assert.match(
  progressionTool,
  /begin_character_level_up/
);
assert.doesNotMatch(template, /dc-sheet__build-summary/);
assert.match(template, /dc-sheet__build-details/);
assert.doesNotMatch(template, /dc-sheet__build-feat-list/);
assert.match(template, /dc-sheet__follower-grid/);
assert.match(template, /dc-sheet__follower-card/);
assert.match(template, /dc-character-card__main-link/);
assert.match(template, /dc-sheet__relationships/);
assert.match(template, /dc-sheet__relationship-name/);
assert.match(template, /dc-sheet__relationship-meta/);
assert.match(template, /actor-graph__canvas/);
assert.match(template, /actor-graph__svg/);
assert.match(template, /actor-graph__node/);
assert.match(template, /actor-graph__link/);
assert.doesNotMatch(template, /dc-sheet__relationship-table/);
const deityActor = JSON.parse(fs.readFileSync(
  path.join(root, 'characters/thoth.json'),
  'utf8'
));
assert.equal(deityActor.actor_type, 'deity');
assert.equal(deityActor.name, 'Thoth');
assert.equal(deityActor.deity_definition.deity_id, 'thoth');
assert.equal(deityActor.instance_id, undefined);
assert.equal(
  deityActor.portrait,
  '/modules/custom/dungeoncrawler_content/assets/deity-thoth.svg'
);
assert.ok(fs.existsSync(
  path.join(root, 'assets/deity-thoth.svg')
));
assert.doesNotMatch(
  template,
  /institution_sentiment.*actor-graph__canvas/
);
const spellResourceGrid = template.slice(
  template.indexOf('dc-sheet__spell-resource-grid'),
  template.indexOf('data-dc-spell-known-block')
);
assert.doesNotMatch(
  spellResourceGrid,
  /dc-sheet__resource-card[\s\S]*?dc-sheet__resource-label[\s\S]*?<\/strong>(?![\s\S]*?dc-sheet__expandable-description)/
);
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
assert.match(template, /<h3[^>]*>Features<\/h3>/);
assert.doesNotMatch(template, /<h2[^>]*>Features<\/h2>/);
assert.doesNotMatch(template, /<h2[^>]*>Class Features<\/h2>/);
assert.match(source, /dc-sheet__progression-level--active/);
assert.match(source, /'Completed'/);

console.log('Character sheet grouped-tree contract passed.');
