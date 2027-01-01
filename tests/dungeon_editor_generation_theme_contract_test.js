'use strict';

const assert = require('assert');
const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

const template = read('templates/dungeon-editor.html.twig');
const controller = read('src/Controller/DungeonEditorController.php');
const module = read('dungeoncrawler_content.module');
const vocabulary = read('src/Service/Generation/GenerationVocabulary.php');
const tool = read('src/Service/EditorGm/Tool/Dungeon/GenerateDungeonLayoutTool.php');
const shell = read('js/v2/editor/DungeonEditorShell.js');
const syntax = spawnSync(
  process.execPath,
  ['--experimental-default-type=module', '--check', path.join(root, 'js/v2/editor/DungeonEditorShell.js')],
  { encoding: 'utf8' },
);
assert.strictEqual(
  syntax.status,
  0,
  `DungeonEditorShell.js must parse as a browser module:\n${syntax.stderr}`,
);

assert(
  !/<input\b[^>]*data-dungeon-editor-generation-theme/.test(template),
  'Dungeon generation theme is no longer a free-text input.',
);
assert(
  template.includes('<select id="dungeon-editor-generation-theme" data-dungeon-editor-generation-theme>'),
  'Dungeon generation theme renders a select dropdown.',
);
assert(
  template.includes('{% for profile_id, profile in generation_profiles %}'),
  'Dungeon generation profile options come from the canonical profile registry.',
);
assert(template.includes("profile.implementation_status != 'implemented'"));
assert(
  controller.includes("'#generation_profiles' => DistrictProfileRegistry::profiles()"),
  'Dungeon editor passes canonical profiles to the template.',
);
assert(
  module.includes("'generation_profiles' => [],"),
  'The dungeon_editor theme hook exposes the canonical profile variable.',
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
assert(template.includes('data-dungeon-editor-generation-profile'));
assert(template.includes('data-dungeon-editor-generation-readiness'));
assert(template.includes('data-dungeon-editor-generation-dependencies'));
assert(template.includes('Actor Editor') && template.includes('Dungeon Editor server') && template.includes('generation provider'));
assert(
  shell.includes("theme: String(this._dom.generateTheme?.value || '').trim()"),
  'Dungeon editor shell reads the selected generation profile.',
);
assert(shell.includes('_renderGenerationReadiness()'));
assert(shell.includes('_generationToolAvailable()'));
assert(shell.includes("'generate_site'"));
assert(!shell.includes("this._buildStorylineSite"));
assert(shell.includes('_syncGenerationControls()'));
assert(shell.includes('data-dungeon-editor-generation-room-count-field'));
assert(shell.includes('data-dungeon-editor-generation-seed-field'));
assert(
  shell.includes('toolArguments.theme = theme;'),
  'Storyline generation forwards the selected generation theme.',
);

assert(
  template.includes('data-dungeon-editor-generation-open-above')
    && template.includes('data-dungeon-editor-generation-open-below'),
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
assert(shell.includes("prompt: String(this._dom.generatePrompt"));

console.log('dungeon editor generation profile contract passed');
