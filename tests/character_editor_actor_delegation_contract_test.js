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

// Item and Institution GM delegation is wired from the Storyline and Dungeon GMs.
assert(parser.includes("'tool_name' => 'delegate_item_editor_task'"));
assert(parser.includes("'tool_name' => 'delegate_institution_editor_task'"));
assert(harness.includes('executeItemEditorDelegation'));
assert(harness.includes('executeInstitutionEditorDelegation'));

const itemTool = read('src/Service/EditorGm/Tool/Delegation/DelegateItemEditorTaskTool.php');
const institutionTool = read('src/Service/EditorGm/Tool/Delegation/DelegateInstitutionEditorTaskTool.php');
assert(itemTool.includes("'delegate_item_editor_task'"));
assert(institutionTool.includes("'delegate_institution_editor_task'"));
assert(read('src/Service/EditorGm/DungeonEditorGmSurface.php').includes('new DelegateItemEditorTaskTool()'));
assert(read('src/Service/EditorGm/StorylineBuilderGmSurface.php').includes('new DelegateInstitutionEditorTaskTool('));

console.log('character editor actor delegation contract passed');
