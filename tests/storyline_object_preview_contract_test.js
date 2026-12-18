/**
 * @file
 * Focused contracts for Storyline actor portraits and room/dungeon previews.
 */

const fs = require('fs');
const path = require('path');

const graph = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-actor-graph.js'), 'utf8');
const builder = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const graphCss = fs.readFileSync(path.resolve(__dirname, '../css/gm-storyline-actor-graph.css'), 'utf8');
const builderCss = fs.readFileSync(path.resolve(__dirname, '../css/gm-storyline-builder.css'), 'utf8');
const dungeonShell = fs.readFileSync(path.resolve(__dirname, '../js/v2/editor/DungeonEditorShell.js'), 'utf8');
const chatClient = fs.readFileSync(path.resolve(__dirname, '../js/v2/editor/EditorGmChatClient.js'), 'utf8');

let failed = 0;
function assert(condition, message) {
  if (condition) console.log(`  ✓ ${message}`);
  else {
    failed++;
    console.error(`  ✗ ${message}`);
  }
}

console.log('\n=== Storyline object previews ===');
assert(
  chatClient.includes('const completed = await options.onApprove(proposal)')
    && chatClient.includes('item.remove()'),
  'approved editor proposals disappear after successful execution and do not look pending',
);
assert(
  graph.includes('actor.portrait_url')
    && graph.includes('Generate portrait')
    && graph.includes('Regenerate portrait')
    && graph.includes('portraitUrlTemplate'),
  'actor graph renders an existing portrait or placeholder and exposes generation',
);
assert(
  graph.includes('Waiting on image provider…')
    && graph.includes('Portrait generation failed:'),
  'portrait generation has explicit waiting and failure feedback',
);
assert(
  graphCss.includes('.actor-graph__portrait')
    && graphCss.includes('.actor-graph__node-portrait-placeholder'),
  'actor portraits use dedicated graph and panel styling',
);
assert(
  builder.includes("['actor_entries', 'dungeon_entries', 'room_entries', 'institution_entries', 'item_entries']")
    && builder.includes('gm-storyline-wizard__compact-object')
    && builder.includes('objectValidationPercent(kind, id)')
    && builder.includes('objectEditorTemplates[kind]'),
  'room and dungeon rows expose compact editor links plus validation percentages',
);
assert(
  builder.includes('refreshCompactObjectRows();')
    && builder.includes('refreshObjectEditorLinks();')
    && /refreshObjectLists: \(\) => \{[^}]*refreshObjectEditorLinks\(\);[^}]*\}/s.test(builder),
  'status refreshes re-render object editor rows and their validation/image badges',
);
assert(
  /function loadObjectImagePreview\(key\)/.test(builder)
    && builder.includes('loadObjectImagePreview(`item:${objectId}`)')
    && builder.includes('objectImagePreviewPromises'),
  'object previews share one cached image loader across compact rows and editor item badges',
);
assert(
  builder.includes("row.classList.add('gm-storyline-wizard__row--compact-object')")
    && builder.includes('Open ${compactLabel}')
    && builder.includes('`${compactPercent}%`')
    && builder.includes('gm-storyline-wizard__compact-object-preview')
    && builder.includes("unlink.textContent = 'Unlink'"),
  'actor, institution and item rows use the shared compact editor/status presentation',
);
assert(
  builder.includes('bindingValidationPercent(kind, id, row)')
    && builder.includes('binding_scene_id')
    && builder.includes('const displayName = `${name || fallback}${bindingContext'),
  'room rows represent each authored scene binding instead of deduplicating room objects',
);
assert(
  builderCss.includes('.gm-storyline-wizard__row--compact-object > :not')
    && builderCss.includes('.gm-storyline-wizard__outline-card > :not(header)')
    && builder.includes("outlineButton('Open quest editor'")
    && builder.includes("outlineButton('Unlink'"),
  'object rows and quest cards hide fields behind compact editor links',
);
assert(
  builder.includes('renderSectionValidation(status)')
    && builder.includes('gm-storyline-wizard__section-validation')
    && builder.includes("severity === 'error' ? 'Error: ' : 'Warning: '")
    && !builder.includes('data-step-tab-findings')
    && builder.includes("action.textContent = 'Report to GM'")
    && builder.includes("action.textContent = row.accepted ? 'Reopen warning' : 'Accept warning'"),
  'each authoring section lists its persisted validation errors and warnings',
);
assert(
  builder.includes('if (!unique.length) continue;')
    && !builder.includes('if (!unique.length) return;'),
  'validation sections keep rendering later stages when an earlier step has no findings',
);
assert(
  builder.includes("Primary district") && builder.includes("Optional district"),
  'district sidebar links distinguish the required primary site from optional neighbors',
);
assert(
  builderCss.includes('.gm-storyline-wizard__object-media')
    && builderCss.includes('.gm-storyline-wizard__object-preview'),
  'place previews and editor actions have dedicated responsive styling',
);
assert(
  dungeonShell.includes('function placementTint(index, count)')
    && dungeonShell.includes('tint: (index, count) => placementTint(index, count)')
    && dungeonShell.includes('placementTint(index, placements.length)'),
  'dungeon map and placement legend share a collision-free tint function',
);
assert(
  dungeonShell.includes('streetHexCount')
    && dungeonShell.includes('hexes · ${model.placements.length} rooms'),
  'District editor header reports the standard street hex count',
);
assert(
  dungeonShell.includes('findings: this._allFindings(status)')
    && dungeonShell.includes('onReportFinding:')
    && !fs.readFileSync(path.resolve(__dirname, '../templates/dungeon-editor.html.twig'), 'utf8').includes('toggle-author-drawer'),
  'District findings are stage-tab actions and manual Author Tools UI is hidden',
);
assert(
  fs.readFileSync(path.resolve(__dirname, '../src/Controller/GmStorylineBuilderController.php'), 'utf8').includes('data-step-panel="8"')
    && builder.includes('renderWorldPlacementStatus(status)')
    && builder.includes('world.districts')
    && builder.includes('gm-storyline-wizard__world-preview')
    && builder.includes('dungeonEditorHref(editorTemplate, districtId)'),
  'World Placement is an independent tab with canonical district mappings',
);

process.exitCode = failed ? 1 : 0;
