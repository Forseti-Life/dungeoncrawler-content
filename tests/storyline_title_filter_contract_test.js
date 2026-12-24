/**
 * @file
 * Contract coverage for the title filter on storyline lists.
 *
 * Run with:
 *   node tests/storyline_title_filter_contract_test.js
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

let passed = 0;
let failed = 0;

function assert(condition, message) {
  if (condition) {
    passed++;
    console.log(`  ✓ ${message}`);
  } else {
    failed++;
    console.error(`  ✗ ${message}`);
  }
}

const root = path.resolve(__dirname, '..');
const template = fs.readFileSync(path.join(root, 'templates/storyline-management-list.html.twig'), 'utf8');
const css = fs.readFileSync(path.join(root, 'css/character-sheet.css'), 'utf8');
const controller = fs.readFileSync(path.join(root, 'src/Controller/StorylineManagementController.php'), 'utf8');
const script = fs.readFileSync(path.join(root, 'js/character-sheet.js'), 'utf8');

console.log('\n=== Storyline library title filter contract ===');

assert(template.includes('data-dc-storyline-filter-form'), 'library template exposes a filter form root');
assert(template.includes('data-dc-storyline-filter-input'), 'library template includes a filter input hook');
assert(template.includes('data-dc-storyline-filter-empty'), 'library template includes an empty-state hook');
assert(template.includes('data-dc-storyline-option'), 'storyline cards are filterable options');
assert(template.includes('data-dc-storyline-name="{{ storyline.name|lower }}"'), 'storyline cards carry a lowercased title');
assert(template.includes('Filter storylines by title'), 'filter labels the title field plainly');
assert(/\.dc-character-card\[hidden\]\s*\{\s*display:\s*none;\s*\}/.test(css), 'CSS lets the hidden attribute hide cards that use display:flex');
assert(controller.includes("'dungeoncrawler_content/character-sheet'"), 'storyline library page attaches the character-sheet library that ships the filter behavior');

// Execute the real Drupal behavior against a small fake form.
let form;
global.Drupal = { behaviors: {}, t: (value) => value };
global.once = () => (form ? [form] : []);
vm.runInThisContext(script, { filename: 'js/character-sheet.js' });
assert(global.Drupal.behaviors.dcStorylineNameFilter, 'dcStorylineNameFilter behavior is registered');

const inputListeners = [];
const input = {
  value: '',
  addEventListener(event, listener) {
    if (event === 'input') {
      inputListeners.push(listener);
    }
  },
};
const makeOption = (name) => ({
  hidden: false,
  getAttribute(attribute) {
    return attribute === 'data-dc-storyline-name' ? name : null;
  },
});
const options = [makeOption('the clan\'s blight'), makeOption('pickup rocks')];
const emptyState = { hidden: true };
form = {
  querySelector(selector) {
    if (selector === '[data-dc-storyline-filter-input]') return input;
    if (selector === '[data-dc-storyline-filter-empty]') return emptyState;
    return null;
  },
  querySelectorAll(selector) {
    return selector === '[data-dc-storyline-option]' ? options : [];
  },
};
global.Drupal.behaviors.dcStorylineNameFilter.attach({});
assert(inputListeners.length === 1, 'behavior listens for input events');
assert(options.every((option) => option.hidden === false), 'initial state shows all storylines');
assert(emptyState.hidden === true, 'empty state starts hidden');

input.value = 'ROCK';
inputListeners[0]();
assert(options[0].hidden === true, 'non-matching storyline is hidden');
assert(options[1].hidden === false, 'matching storyline stays visible');
assert(emptyState.hidden === true, 'empty state stays hidden while matches exist');

input.value = 'missing';
inputListeners[0]();
assert(options.every((option) => option.hidden === true), 'all storylines hide when nothing matches');
assert(emptyState.hidden === false, 'empty state appears when nothing matches');

input.value = '';
inputListeners[0]();
assert(options.every((option) => option.hidden === false), 'clearing the query restores all storylines');
assert(emptyState.hidden === true, 'empty state hides again after clearing');

console.log(`\nPassed: ${passed}`);
console.log(`Failed: ${failed}`);
if (failed > 0) {
  process.exit(1);
}
