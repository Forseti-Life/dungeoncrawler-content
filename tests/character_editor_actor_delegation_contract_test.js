const assert = require('assert');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const parser = read('src/Service/EditorGm/EditorGmIntentParser.php');
const harness = read('src/Service/EditorGm/EditorGmHarnessService.php');
const characterTool = read('src/Service/EditorGm/Tool/Character/CompleteDelegatedActorTool.php');

assert(parser.includes("array_values(array_unique(array_map("));
assert(parser.includes("'tool_name' => 'delegate_character_editor_task'"));
assert(parser.includes("'tool_name' => 'complete_delegated_actor'"));
assert(parser.includes('authorization_evidence'));
assert(harness.includes('executeCharacterEditorDelegation'));
assert(harness.includes("'delegated_context' => $delegated_context"));
assert(harness.includes("publishedRoomVersionId($room_id)"));
assert(characterTool.includes('generatePortrait('));
assert(characterTool.includes('attachCharacterSheet('));
assert(characterTool.includes('placement_target'));

console.log('character editor actor delegation contract passed');
