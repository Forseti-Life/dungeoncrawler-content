/**
 * @file
 * Focused contract checks for blank Storyline Builder collection rows.
 *
 * Run with: node tests/storyline_blank_placeholder_contract_test.js
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const libraries = fs.readFileSync(path.resolve(__dirname, '../dungeoncrawler_content.libraries.yml'), 'utf8');

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

function extractFunction(name, nextName) {
  const start = script.indexOf(`function ${name}(`);
  const end = script.indexOf(`function ${nextName}(`, start);
  if (start === -1 || end === -1) {
    throw new Error(`Unable to extract ${name}`);
  }
  return script.slice(start, end);
}

const entriesSource = extractFunction('entriesFromCollection', 'listFromCollection');
const rowSource = new WeakMap();
const makeField = (value, autoDerived = false) => ({
  value,
  dataset: autoDerived ? { autoDerived: 'true' } : {},
});
const makeRow = (values, autoDerivedKeys = []) => {
  const fields = new Map(Object.entries(values).map(([key, value]) => [
    key,
    makeField(value, autoDerivedKeys.includes(key)),
  ]));
  return {
    querySelector(selector) {
      return fields.get(selector.match(/"([^"]+)"/)?.[1]) || null;
    },
  };
};
const templateValues = {
  task_id: '',
  status: 'available',
  assignment_mode: 'available',
  prerequisite_mode: 'any',
  goal_text: '',
};
const keys = Object.keys(templateValues);
const templateRow = makeRow(templateValues);
let rows = [];
const sandbox = {
  wizard: {
    querySelectorAll() {
      return rows;
    },
    querySelector() {
      return { content: { querySelector: () => templateRow } };
    },
  },
  rowSource,
  fieldValue(field) {
    return field?.value || '';
  },
};
vm.createContext(sandbox);
vm.runInContext(`${entriesSource}\nthis.entriesFromCollection = entriesFromCollection;`, sandbox);

console.log('\n=== Storyline Builder blank placeholder contract ===');

const blankRow = makeRow(templateValues);
rowSource.set(blankRow, {});
rows = [blankRow];
assert(
  sandbox.entriesFromCollection('task_entries', keys).length === 0,
  'a hydrated blank row with select defaults is omitted',
);

const derivedBlankRow = makeRow({ ...templateValues, task_id: 'storyline-task' }, ['task_id']);
rowSource.set(derivedBlankRow, {});
rows = [derivedBlankRow];
assert(
  sandbox.entriesFromCollection('task_entries', keys).length === 0,
  'an auto-derived identity does not make a blank row authored',
);

const savedRow = makeRow(templateValues);
rowSource.set(savedRow, { task_id: 'saved-task' });
rows = [savedRow];
assert(
  sandbox.entriesFromCollection('task_entries', keys).length === 1,
  'a row loaded from saved content is retained',
);

const editedRow = makeRow({ ...templateValues, goal_text: 'Recover the charter' });
rowSource.set(editedRow, {});
rows = [editedRow];
assert(
  sandbox.entriesFromCollection('task_entries', keys).length === 1,
  'editing a blank placeholder row makes it authored',
);

assert(
  /gm-storyline-builder:\s*\n\s+version: 20261228-blank-placeholder-fix-1\b/.test(libraries),
  'the builder asset version is bumped for the placeholder fix',
);

process.exitCode = failed ? 1 : 0;
