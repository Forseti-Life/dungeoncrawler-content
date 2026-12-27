'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

const authorTools = read('templates/dungeon-editor-author-tools.html.twig');
const controller = read('src/Controller/DungeonEditorController.php');
const vocabulary = read('src/Service/Generation/GenerationVocabulary.php');
const tool = read('src/Service/EditorGm/Tool/Dungeon/GenerateDungeonLayoutTool.php');
const shell = read('js/v2/editor/DungeonEditorShell.js');

assert(
  !/<input\b[^>]*data-dungeon-editor-generation-theme/.test(authorTools),
  'Dungeon generation theme is no longer a free-text input.',
);
assert(
  authorTools.includes('<select id="dungeon-editor-generation-theme" data-dungeon-editor-generation-theme>'),
  'Dungeon generation theme renders a select dropdown.',
);
assert(
  authorTools.includes('{% for profile_id in generation_profiles|keys %}'),
  'Dungeon generation profile options come from the canonical profile registry.',
);
assert(
  controller.includes("'#generation_profiles' => DistrictProfileRegistry::profiles()"),
  'Dungeon editor passes canonical profiles to the template.',
);
['dungeon', 'cave', 'sewer', 'forest', 'ruins', 'crypt'].forEach((theme) => {
  assert(
    vocabulary.includes(`'${theme}'`),
    `Shared generation themes include ${theme}.`,
  );
});
assert(
  tool.includes('GenerationVocabulary::GENERATION_THEMES'),
  'Generate dungeon layout tool documents the shared generation themes.',
);
assert(authorTools.includes('data-dungeon-editor-generation-profile'));
assert(authorTools.includes('data-dungeon-editor-generation-readiness'));
assert(authorTools.includes('data-dungeon-editor-generation-dependencies'));
assert(authorTools.includes('Actor Editor') && authorTools.includes('Dungeon Editor server') && authorTools.includes('generation provider'));
assert(
  shell.includes("theme: String(this._dom.generateTheme?.value || '').trim()"),
  'Dungeon editor shell reads the selected generation profile.',
);
assert(shell.includes('_renderGenerationReadiness()'));
assert(shell.includes('_generationToolAvailable()'));
assert(
  shell.includes('toolArguments.theme = theme;'),
  'Storyline generation forwards the selected generation theme.',
);

assert(
  authorTools.includes('data-dungeon-editor-generation-open-above')
    && authorTools.includes('data-dungeon-editor-generation-open-below'),
  'Generate panel exposes adjacent-level opening controls.',
);
assert(
  shell.includes("toolArguments.level_openings = levelOpenings;"),
  'Storyline generation forwards requested adjacent level openings.',
);
assert(
  shell.includes('if (levelOpenings.length > 0 && !storylineDraftId)'),
  'Non-storyline generation refuses adjacent openings before invoking a tool.',
);

console.log('dungeon editor generation profile contract passed');
