const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const service = read('src/Service/DungeonEditorService.php');
const template = read('templates/editor-page-shell.html.twig');
const dungeonTemplate = read('templates/dungeon-editor.html.twig');
const statusCard = read('js/v2/editor/EditorDraftStatusCard.js');
const shell = read('js/v2/editor/DungeonEditorShell.js');
const world = read('js/world-management.js');
const worldTemplate = read('templates/world-editor.html.twig');

assert(service.includes("relationship' => 'border'"), 'district status includes H3 border targets');
assert(service.includes("relationship' => 'level'"), 'district status includes vertical targets');
assert(template.includes('data-editor-status-adjoining'), 'the district sidebar renders adjoining targets');
assert(template.includes('not separate canonical storage'), 'the sidebar identifies rooms as editor groupings');
assert(!statusCard.includes('adjoining_action'), 'district navigation links carry location only, not implicit actions');
assert(statusCard.includes('row.exists ? `Open ${name}`'), 'existing districts open by name');
assert(statusCard.includes('Create district ${relationship}'), 'missing districts expose create links');
assert(statusCard.includes('row.direction'), 'border links use compass directions');
assert(shell.includes('worldEditorUrl: this.urls.worldEditor'), 'the district shell supplies the world workflow URL');
assert(shell.includes('districtEditorUrl: this.urls.districtEditor')
  && shell.includes('attachDistrictUrl')
  && shell.includes('onAttachDistrict: async (row, destination) =>')
  && shell.includes('window.location.assign(destination)'),
  'the district shell supplies the direct editor workflow and auto-attach handler');
assert(statusCard.includes('options.districtEditorUrl')
  && statusCard.includes('options.onAttachDistrict(row, url.toString())')
  && statusCard.includes('event.preventDefault()'),
  'existing adjoining links attach to the active storyline and open the target District Editor');
assert(statusCard.includes('options.worldEditorUrl'),
  'missing adjoining districts still use the World Editor create flow');
assert(world.includes("find('create').addEventListener('click'"), 'the World Editor mutates only from the add-district button');
assert(!world.includes('find(\'create\').click();'), 'the World Editor never programmatically clicks the add-district button during startup');
assert(worldTemplate.indexOf('data-world-create') < worldTemplate.indexOf('<section class="world-editor__map"'),
  'the add-to-storyline block is immediately before the map block');
assert(worldTemplate.indexOf('<section class="world-editor__cell">') < worldTemplate.indexOf('<div data-world-map>'),
  'the selected-cell district list is rendered above the map canvas');
assert(worldTemplate.includes('Add district to storyline'), 'the World Editor exposes one primary storyline action');
assert(worldTemplate.includes('type="number" step="1" min="-1000" max="1000" value="0" data-world-level'),
  'the World Editor exposes a signed integer level field bounded from -1000 to 1000');
assert(dungeonTemplate.includes('data-dungeon-editor-district-tuple')
  && dungeonTemplate.includes('District tuple'),
  'district metadata replaces dungeon depth fields with a tuple readout');
assert(world.includes("find('level').addEventListener('change'")
  && world.includes('levelId < -1000 || levelId > 1000')
  && world.includes('run(() => load())'),
  'changing a valid level reloads the World Editor map');
assert(!worldTemplate.includes('data-world-name')
  && worldTemplate.match(/data-world-create/g).length === 1,
  'the World Editor has one action button and no district-name input');
assert(!world.includes("button.textContent = 'Add to storyline'"),
  'selected-cell district rows are informational rather than duplicate action controls');
const existingBranch = world.slice(world.indexOf('if (existingDistrict)'), world.indexOf('if (!name)'));
assert(existingBranch.includes("attachExistingDistrictAndNavigate(existingDistrict, 'district')")
  && world.includes('const attachExistingDistrictAndNavigate')
  && world.includes('window.location.assign(url)'),
  'existing districts attach and open the District Editor');
assert(world.includes("attachExistingDistrictAndNavigate(existingDistrict, 'district')"),
  'adjoining links attach an existing district and open its exact District Editor');
assert(world.includes('district.h3_cell === cell\n            && district.map_context_id === mapContext'),
  'existing-district attachment requires the exact map-context/world/level H3 tuple');
assert(world.includes('district.h3_cell === selected\n            && district.map_context_id === contextInput.value.trim()'),
  'selected-cell rendering does not report an occupied district from another map context');
assert(shell.includes("this.model?.kind === 'district'")
  && shell.includes('this.model.base_hexes'),
  'right-click H3 editing remains available on a blank district wall');

console.log('District adjoining navigation contract passed.');
