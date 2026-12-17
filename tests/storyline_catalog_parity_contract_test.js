/**
 * @file
 * Q17 contract checks: objective-type consumers match catalog inventory.
 *
 * Run with: node tests/storyline_catalog_parity_contract_test.js
 */

const fs = require('fs');
const path = require('path');

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

function read(rel) {
  return fs.readFileSync(path.resolve(__dirname, '..', rel), 'utf8');
}

console.log('\n=== Storyline catalog parity contract ===');

const seed = JSON.parse(read('config/catalog/objective_types.json'));
const legacy = JSON.parse(read('config/objective_type_options.json'));
const schema = JSON.parse(read('config/schemas/storyline_authoring_draft.schema.json'));
const service = read('src/Service/ObjectiveTypeService.php');
const catalog = read('src/Service/CanonicalCatalogService.php');
const builder = read('src/Service/StorylineQuestRecordBuilder.php');
const generation = read('src/Service/StorylineGenerationService.php');
const manager = read('src/Service/StorylineManagerService.php');
const explorer = read('src/Controller/StorylineExplorerPageController.php');
const generator = read('src/Service/QuestGeneratorService.php');
const generatorController = read('src/Controller/QuestGeneratorController.php');
const gmTool = read('src/Service/EditorGm/Tool/Storyline/DescribeStorylineAuthoringContractTool.php');
const builderJs = read('js/gm-storyline-builder.js');
const libraries = read('dungeoncrawler_content.libraries.yml');

const active = seed.entries.filter((e) => e.status === 'active').map((e) => e.payload.type);
const deprecated = seed.entries.filter((e) => e.status === 'deprecated').map((e) => e.payload.type);
const allTypes = seed.entries.map((e) => e.payload.type);
const schemaTypes = schema.$defs.objective.properties.type.enum;
const legacyTypes = legacy.objective_options.map((o) => o.type);

assert(active.includes('composite') === false, 'catalog marks composite outside active authoring types');
assert(deprecated.includes('composite'), 'catalog explicitly marks composite deprecated');
assert(
  JSON.stringify([...active].sort()) === JSON.stringify([...schemaTypes].sort()),
  'draft schema objective.type enum equals catalog active types',
);
assert(schemaTypes.includes('composite') === false, 'draft schema does not silently accept deprecated composite');
assert(
  JSON.stringify([...allTypes].sort()) === JSON.stringify([...legacyTypes].sort()),
  'legacy objective options match full catalog type inventory',
);

const handlerKinds = new Set(seed.entries.map((e) => e.payload.handler));
assert(
  [...handlerKinds].every((h) => ['count', 'flag', 'all_children'].includes(h)),
  'catalog handlers are from the known completion handler set',
);
assert(
  seed.entries.every((e) => e.payload.status_check && e.payload.status_check.mode === e.payload.handler),
  'status_check mode matches runtime handler for every catalog entry',
);

assert(
  service.includes('function getAuthoringObjectiveTypeSlugs(')
    && service.includes('function getObjectiveTypeOptionsWithMetadata(')
    && service.includes('function getPlayerInteractionTypes(')
    && service.includes('function getSupportsChildrenTypes(')
    && service.includes('function getCompletionKinds(')
    && service.includes('function getStrictActorTargetTypes(')
    && service.includes('function getAnchoredTargetTypes(')
    && service.includes('function getObjectiveTypeHandlerMap('),
  'ObjectiveTypeService derives consumer classifications from the catalog',
);
assert(
  service.includes('function describeObjectiveTypeCatalogStaleness(')
    && service.includes("'remapped' => FALSE")
    && service.includes('function readObjectiveTypeCatalogVersion('),
  'ObjectiveTypeService reports staleness explicitly and reads historical versions without remap',
);
assert(
  catalog.includes('function setVersion(')
    && catalog.includes('function entriesForVersion(')
    && catalog.includes('canonical_catalog_set_version_missing:'),
  'CanonicalCatalogService provides exact historical version reads',
);

assert(
  builder.includes('getAuthoringObjectiveTypeSlugs()')
    && builder.includes('isObjectiveTypeDeprecated(')
    && builder.includes('getObjectiveTypeCatalog'),
  'storyline record builder derives expressible types and deprecated handling from catalog',
);
assert(
  !builder.includes("private const TARGET_FIELDS = [\n    'collect'")
    || builder.includes('AUTHORING_TYPE_ORDER'),
  'builder does not duplicate an independent objective type inventory',
);

for (const [name, source] of [
  ['StorylineGenerationService', generation],
  ['StorylineManagerService', manager],
  ['StorylineExplorerPageController', explorer],
]) {
  assert(
    source.includes('getPlayerInteractionTypes()')
      && source.includes('getSupportsChildrenTypes(')
      && source.includes('getCompletionKinds()'),
    `${name} derives interaction, children, and completion kinds from ObjectiveTypeService`,
  );
  assert(
    source.includes('getStrictActorTargetTypes()')
      && source.includes('getAnchoredTargetTypes()'),
    `${name} derives strict and anchored actor target types from ObjectiveTypeService`,
  );
  assert(
    !source.includes("['interact', 'collect', 'explore', 'escort', 'investigate', 'kill']"),
    `${name} has no duplicated hardcoded player-interaction type list`,
  );
  assert(
    !source.includes("['composite', 'escort']"),
    `${name} has no duplicated hardcoded supports-children type list`,
  );
}

assert(
  generator.includes('getObjectiveTypeOptions()')
    && generatorController.includes("'objective_options' => $this->questGenerator->getObjectiveTypeOptions()"),
  'quest generator and controller serve catalog objective options',
);
assert(
  gmTool.includes("'objective_type_options'")
    && gmTool.includes("'objective_type_authoring_allowed'")
    && gmTool.includes("'objective_type_deprecated'")
    && gmTool.includes("'objective_type_handlers'")
    && gmTool.includes("'objective_type_completion_kinds'")
    && gmTool.includes("'objective_type_catalog'"),
  'GM authoring contract tool exposes catalog options, statuses, handlers, and provenance',
);

const objectiveEntryFieldsMatch = builderJs.includes('objective_entries')
  && !/objective_type_options\s*:\s*\[/.test(builderJs)
  && !/objectiveTypeOptions\s*=\s*\[/.test(builderJs);
assert(objectiveEntryFieldsMatch, 'storyline builder JS has no hardcoded objective type option list');
assert(
  /gm-storyline-builder:\s*\n\s*version:\s*\d{8}-[a-z0-9-]+/.test(libraries),
  'storyline builder JS library carries a cache-busting version',
);

process.exitCode = failed ? 1 : 0;
