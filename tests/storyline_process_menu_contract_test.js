/**
 * @file
 * Focused contract checks for the combined Storyline process/state menu.
 *
 * Run with: node tests/storyline_process_menu_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const controller = fs.readFileSync(
  path.resolve(__dirname, '../src/Controller/GmStorylineBuilderController.php'),
  'utf8',
);
const draftController = fs.readFileSync(
  path.resolve(__dirname, '../src/Controller/StorylineAuthoringDraftController.php'),
  'utf8',
);
const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const stylesheet = fs.readFileSync(path.resolve(__dirname, '../css/gm-storyline-builder.css'), 'utf8');
const editorStylesheet = fs.readFileSync(path.resolve(__dirname, '../css/editor-page.css'), 'utf8');
const routing = fs.readFileSync(path.resolve(__dirname, '../dungeoncrawler_content.routing.yml'), 'utf8');
const institutionEditor = fs.readFileSync(path.resolve(__dirname, '../js/institution-editor.js'), 'utf8');

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

console.log('\n=== Storyline process and state menu ===');
assert(
  controller.includes("'{% block stages %}' . self::STATUS_CARD_MARKUP . self::STAGE_TABS_MARKUP")
    && controller.includes("'{% block state %}{% endblock %}'"),
  'current state and process tabs occupy the same sidebar card',
);
assert(
  controller.includes('gm-storyline-status--menu')
    && !controller.includes('character-setup-page__sidebar-card gm-storyline-status'),
  'the compact state summary does not introduce a second sidebar card',
);
assert(
  controller.includes('<strong>Recommended Content</strong>')
    && controller.includes('data-storyline-status-pending')
    && script.includes('dataset.deferContentId = check.id')
    && script.includes("className = 'btn btn-sm gm-storyline-status__defer'")
    && script.includes('recommendedDisabledReason')
    && script.includes('deferred_check_ids: checkIds')
    && draftController.includes("is_array($body['deferred_check_ids'] ?? NULL)")
    && draftController.includes('deferProgressChecks(')
    && script.includes("resolveDraftUrl(draftsSettings.saveUrlTemplate, draftId)")
    && script.includes("method: 'POST'")
    && script.includes('button.disabled = false')
    && script.includes('processRecommendedDeferQueue')
    && !script.includes('response.status === 409')
    && !script.includes('Revision conflict')
    && script.includes('recommendedDeferQueue.length'),
  'recommended content exposes last-write-wins defer actions',
);
assert(
  script.includes('pending_publication')
    && script.includes('No draft objects are pending publication.'),
  'new draft objects are listed separately from validation warnings',
);
assert(
  script.includes("if (object.kind === 'item' && (isDraftScopedObjectId(object.id) || pendingItemIds.has(object.id)))")
    && script.includes("pending.className = 'editor-page__linked-pending'")
    && script.includes('Item: ${object.label} — pending publication')
    && editorStylesheet.includes('.editor-page__linked-pending'),
  'pending items without a quest/task dependency stay unlinked before publication',
);
assert(
  script.includes('const pendingItemDependency = (id) =>')
    && script.includes('const createHref = dependency')
    && script.includes("create.className = 'editor-page__linked-create'")
    && script.includes('Item: ${object.name || object.label} — create canonical item')
    && script.includes("url.searchParams.set('item_id', String(id))")
    && script.includes("url.searchParams.set('name'")
    && script.includes("url.searchParams.set('description', cleanPurpose)")
    && script.includes("url.searchParams.set('destination'")
    && script.includes('objectEditorTemplates.itemCreate')
    && controller.includes("'itemCreate' => $this->createUrlTemplate(")
    && editorStylesheet.includes('.editor-page__linked-create'),
  'pending items required by tasks or quests link to a prefilled canonical item creation form',
);
assert(
  script.includes("status.setAttribute('data-step-tab-status', '')")
    && script.includes('tab.classList.toggle(\'is-complete\', complete)')
    && script.includes('Stage ${currentStage} of 8')
    && !script.includes('data-step-tab-findings')
    && script.includes('Complete'),
  'each process menu item reflects its completion state without duplicating reviewable warnings',
);
assert(
  draftController.includes("$draft['current_state'] = $this->drafts->persistedDraftStatus((string) $draft['draft_id'])")
    && script.includes('renderCurrentState(draft.current_state, storylineStatusElements)'),
  'the normal draft load hydrates status even when the GM assistant is read-only',
);
assert(
  script.includes("cache: 'no-store', signal: AbortSignal.timeout(60000)")
    && script.includes('async function refreshCurrentDraftState()')
    && script.includes("window.addEventListener('focus', refreshStatusOnReturn)")
    && script.includes("document.addEventListener('visibilitychange'")
    && script.includes('draftDirty || assistantBusy || storylineLoading'),
  'returning to the builder refreshes the stored draft status when no local edits are pending',
);
assert(
  stylesheet.includes('.gm-storyline-status--menu')
    && stylesheet.includes('.character-setup-page__tab-status')
    && stylesheet.includes('.character-setup-page__tab.is-complete')
    && stylesheet.includes('.gm-storyline-status__recommendation')
    && script.includes("districtHeading.textContent = `Rooms in ${object.label}`")
    && script.includes("Storyline rooms in ${districtName}")
    && script.includes("Other rooms in ${districtName}")
    && script.includes("unplacedHeading.textContent = 'Unplaced storyline rooms'")
    && script.includes('data-storyline-district-rooms')
    && script.includes("addDistrictLink.textContent = 'Add district'")
    && script.includes('destination.searchParams.set')
    && stylesheet.includes('.gm-storyline-step__district-rooms')
    && stylesheet.includes('grid-column: 1 / -1')
    && script.includes('payload.process_flow.narrative_architecture.deferred_checks = deferred')
    && !script.includes("tool_name: 'apply_storyline_draft_operations'"),
  'combined state summary and per-step status have distinct menu styling',
);

assert(
  script.includes('const expandedDistrictRoomLists = new Set()')
    && script.includes("const roomsDetails = document.createElement('details')")
    && script.includes("roomsDetails.className = 'gm-storyline-step__district-rooms-details'")
    && script.includes('roomsDetails.open = expandedDistrictRoomLists.has(object.id)')
    && script.includes("const districtHeading = document.createElement('summary')")
    && script.includes('roomsDetails.append(districtHeading, rooms)')
    && script.includes('expandedDistrictRoomLists.add(object.id)')
    && script.includes('expandedDistrictRoomLists.delete(object.id)')
    && stylesheet.includes('.gm-storyline-step__district-rooms-details')
    && stylesheet.includes('cursor: pointer'),
  'district room lists start collapsed and preserve open state across sidebar refreshes',
);

assert(
  !controller.includes('data-add-row="dungeon_entries"')
    && script.includes("addDistrictLink.textContent = 'Add district'"),
  'step 5 relies on the existing Add district link instead of a duplicate button',
);

assert(
  routing.includes('/game-master/storyline-builder/institution/{institution_id}')
    && controller.includes('institutionEditor(Request $request, string $institution_id)')
    && institutionEditor.includes('institution-editor-form')
    && institutionEditor.includes('institution-generate-image'),
  'institutions have a dedicated editor with metadata, stances and image controls',
);

assert(
  script.includes('Edit institution:')
    && script.includes('/game-master/storyline-builder/institution/${encodeURIComponent(institution.institution_id)}?draft_id='),
  'left-hand institution links open the dedicated institution editor',
);

assert(
  script.includes('/game-master/storyline-builder/institution/${encodeURIComponent(id)}?draft_id=${encodeURIComponent(draftId)}'),
  'institution compact links open the dedicated institution editor',
);

process.exitCode = failed ? 1 : 0;
