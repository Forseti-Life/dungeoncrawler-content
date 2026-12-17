/**
 * @file
 * Contract checks for Q12 ID hygiene and reference repair in the builder.
 *
 * Run with: node tests/storyline_draft_reference_repair_contract_test.js
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(path.resolve(__dirname, '../js/gm-storyline-builder.js'), 'utf8');
const controller = fs.readFileSync(path.resolve(__dirname, '../src/Controller/GmStorylineBuilderController.php'), 'utf8');

let failed = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
    return;
  }
  failed++;
  console.error(`  ✗ ${message}`);
}

function sliceBetween(start, end) {
  const from = script.indexOf(start);
  const to = script.indexOf(end, from + start.length);
  if (from === -1 || to === -1) {
    return '';
  }
  return script.slice(from, to);
}

console.log('\n=== Storyline draft reference repair contract ===');

const draftsSettings = (() => {
  const from = controller.indexOf("'drafts' => [");
  const to = controller.indexOf("'publish' => [", from);
  if (from === -1 || to === -1) return '';
  return controller.slice(from, to);
})();

assert(
  draftsSettings.includes("'renameIdentityUrlTemplate' => str_replace(")
    && draftsSettings.includes("dungeoncrawler_content.api.storyline_builder_draft_identity_rename")
    && draftsSettings.includes("'removeIdentityUrlTemplate' => str_replace(")
    && draftsSettings.includes("dungeoncrawler_content.api.storyline_builder_draft_identity_remove")
    && draftsSettings.includes("['draft_id' => '00000000-0000-4000-8000-000000000000']"),
  'builder draft settings expose rename and remove identity URL templates',
);

const postHelper = sliceBetween('async function postIdentityRequest(', 'function identityErrorDetail(');
assert(
  postHelper
    && postHelper.includes('draftsSettings[templateKey]')
    && postHelper.includes('if (!draftId)')
    && postHelper.includes('resolveDraftUrl(template, draftId)')
    && postHelper.includes('csrfToken = await fetchCsrfToken();')
    && postHelper.includes("method: 'POST'")
    && postHelper.includes("credentials: 'same-origin'")
    && postHelper.includes("'Content-Type': 'application/json'")
    && postHelper.includes("'X-CSRF-Token': csrfToken")
    && postHelper.includes('body: JSON.stringify(body)')
    && postHelper.includes("payload?.error?.code")
    && postHelper.includes("payload?.error?.findings")
    && postHelper.includes('return payload?.data || {};')
    && (postHelper.match(/fetch\(url,/g) || []).length === 1,
  'single authenticated JSON POST helper backs all identity repair requests',
);

const renameBlock = sliceBetween('async function renameDraftIdentity(', 'async function removeDraftIdentity(');
assert(
  renameBlock
    && renameBlock.includes('const reason = identityRepairBlockReason();')
    && renameBlock.includes("setDraftStatus(`Cannot rename identifier: ${reason}`);")
    && renameBlock.includes("window.prompt(`New ${cleanKind} ID`, suggested)")
    && renameBlock.includes("if (entered === null)")
    && renameBlock.includes('if (newId === cleanOld)')
    && renameBlock.includes("postIdentityRequest('renameIdentityUrlTemplate', {")
    && renameBlock.includes('expected_revision: draftRevision,')
    && renameBlock.includes('kind: cleanKind,')
    && renameBlock.includes('old_id: cleanOld,')
    && renameBlock.includes('new_id: newId,')
    && renameBlock.includes('await applySavedDraft(data.draft);')
    && renameBlock.includes("data.renamed && typeof data.renamed === 'object'")
    && renameBlock.includes("String(renamed.new_id || newId)")
    && renameBlock.includes("Number(data.referrers || 0)")
    && renameBlock.includes("Number(data.references_rewritten || 0)")
    && renameBlock.includes('rewrote ${rewritten} references across ${referrers} referrers')
    && renameBlock.includes("error?.code === 'storyline_draft_revision_conflict'")
    && renameBlock.includes('Reload the draft before trying again.')
    && renameBlock.includes('identityErrorDetail(error)')
    && !renameBlock.includes('fetch('),
  'rename prompts, posts expected revision and identifiers, applies the saved draft, and reports rewrite counts',
);

const removeBlock = sliceBetween('async function removeDraftIdentity(', 'function identityFieldTombstoneWarning(');
assert(
  removeBlock
    && removeBlock.includes('const reason = identityRepairBlockReason();')
    && removeBlock.includes("setDraftStatus(`Cannot remove identifier: ${reason}`);")
    && removeBlock.includes('tombstoned and cannot be reused')
    && removeBlock.includes("if (!window.confirm(")
    && removeBlock.includes("setDraftStatus('Identifier removal cancelled.');")
    && removeBlock.includes("let mode = '';")
    && removeBlock.includes("postIdentityRequest('removeIdentityUrlTemplate', {")
    && removeBlock.includes('expected_revision: draftRevision,')
    && removeBlock.includes('kind: cleanKind,')
    && removeBlock.includes('id: cleanId,')
    && removeBlock.includes('mode,')
    && removeBlock.includes("error?.code !== 'storyline_draft_delete_requires_unlink_resolution'")
    && removeBlock.includes("mode = 'unlink_and_delete';")
    && removeBlock.includes("mode = 'unlink_and_keep';")
    && removeBlock.includes("if (choice === null)")
    && removeBlock.includes('Identifier removal cancelled: no unlink resolution chosen.')
    && removeBlock.includes('await applySavedDraft(data.draft);')
    && removeBlock.includes("data.removed && typeof data.removed === 'object'")
    && removeBlock.includes("Number(data.referrers_unlinked || 0)")
    && removeBlock.includes("Array.isArray(data.tombstones) ? data.tombstones : []")
    && removeBlock.includes("Array.isArray(data.findings) ? data.findings : []")
    && removeBlock.includes('String(removed.mode || mode')
    && removeBlock.includes('Immediate findings:')
    && removeBlock.includes('identityErrorDetail(error)')
    && removeBlock.includes('Reload the draft before trying again.')
    && !removeBlock.includes('fetch(')
    && !/publish|canonical/i.test(renameBlock + removeBlock),
  'removal confirms tombstoning, resolves referrer conflicts with unlink modes, and surfaces counts, tombstones, and findings',
);

const guardBlock = sliceBetween('function identityRepairBlockReason()', 'function makeIdentityActionButton(');
assert(
  guardBlock
    && guardBlock.includes("if (!draftId) return 'Load or create a storyline draft first.';")
    && guardBlock.includes("if (!draftCanEdit) return 'Open the editable storyline working draft first.';")
    && guardBlock.includes("if (draftLifecycle !== 'editing')")
    && guardBlock.includes("if (draftDirty)")
    && guardBlock.includes("if (assistantBusy)")
    && guardBlock.includes('wizard.querySelectorAll(')
    && guardBlock.includes('[data-row-rename-identity]')
    && guardBlock.includes('[data-row-remove-identity]')
    && guardBlock.includes('[data-section-identity-rename]')
    && guardBlock.includes('[data-section-identity-remove]')
    && guardBlock.includes('button.disabled = reason !== \'\';')
    && guardBlock.includes('button.title = reason;'),
  'identity actions stay disabled with a reason until an editable, clean, idle draft is active',
);

const dirtyBlock = sliceBetween('function markDraftDirty()', 'function setPublishStatus(');
const busyBlock = sliceBetween('function setAssistantBusy(', 'function applyDraftOwnershipState(');
const ownershipBlock = sliceBetween('function applyDraftOwnershipState()', 'async function refreshDraftPicker(');
assert(
  dirtyBlock.includes('refreshIdentityActionAvailability();')
    && busyBlock.includes('refreshIdentityActionAvailability();')
    && busyBlock.includes('applyDraftOwnershipState();')
    && ownershipBlock.includes('refreshIdentityActionAvailability();'),
  'identity action availability refreshes on dirty, agent busy, and ownership changes',
);

const validationFinder = sliceBetween('function validationFindingsForStep(', 'function renderCurrentState(');
assert(
  validationFinder
    && validationFinder.includes('(stage.findings || []).forEach((finding) => {')
    && validationFinder.includes('findingsByMessage.set(finding.message, finding);')
    && validationFinder.includes('finding: findingsByMessage.get(String(message)) || null,')
    && validationFinder.includes('Array.from(new Map('),
  'validation messages carry their structured finding by exact message match',
);

const identityCodes = sliceBetween('const identityFindingCodes = new Set([', 'const identityRepairCollections = {');
const renderBlock = sliceBetween('function renderSectionValidation(', 'function pointerSegments(');
assert(
  identityCodes
    && identityCodes.includes("'draft_id_malformed',")
    && identityCodes.includes("'draft_id_reserved_word',")
    && identityCodes.includes("'draft_id_duplicate',")
    && identityCodes.includes("'draft_id_tombstoned',")
    && renderBlock
    && renderBlock.includes('identityFindingCodes.has(code)')
    && renderBlock.includes("makeIdentityActionButton('Rename…', 'data-section-identity-rename')")
    && renderBlock.includes("makeIdentityActionButton('Remove…', 'data-section-identity-remove')")
    && renderBlock.includes('renameDraftIdentity(kind, entityId, String(finding?.suggestion || \'\'))')
    && renderBlock.includes('removeDraftIdentity(kind, entityId)')
    && renderBlock.includes("code === 'orphan_reference'")
    && renderBlock.includes("finding?.path")
    && renderBlock.includes("makeUnlockedActionButton('Locate reference', 'data-section-orphan-locate')")
    && renderBlock.includes('locateReferenceTarget(pointer)')
    && renderBlock.includes("makeUnlockedActionButton('Clear reference', 'data-section-orphan-clear')")
    && renderBlock.includes('clearOrphanReference(pointer)')
    && renderBlock.includes('isScalarPointer(pointer)')
    && renderBlock.includes("label.textContent = severity === 'error' ? 'Error: ' : 'Warning: ';")
    && renderBlock.includes('Report to GM')
    && renderBlock.includes("wizard.querySelector('[data-step-panel=\"8\"]')")
    && renderBlock.includes('tombstoneSection.hidden = false;')
    && renderBlock.includes("tombstoneList.dataset.identityTombstones = '';")
    && renderBlock.includes('was deleted and cannot be reused.'),
  'validation panel renders identity rename/remove controls, orphan locate/clear controls, and tombstone awareness',
);

const orphanBlock = sliceBetween('function pointerSegments(', 'async function applySavedDraft(');
assert(
  orphanBlock
    && orphanBlock.includes("clean.slice(1).split('/')")
    && orphanBlock.includes("segment.replace(/~1/g, '/').replace(/~0/g, '~')")
    && orphanBlock.includes("segments[0] === 'process_flow' && segments[1] === 'chapters'")
    && orphanBlock.includes("segments[0] === 'process_flow' && segments[1] === 'scenes'")
    && orphanBlock.includes("segments[0] === 'process_flow' && segments[1] === 'journal_entries'")
    && orphanBlock.includes("segments[0] === 'process_flow' && segments[1] === 'conflicts'")
    && orphanBlock.includes("segments[0] === 'process_flow' && segments[1] === 'tasks' && segments[3] === 'approaches'")
    && orphanBlock.includes("segments[0] === 'process_flow' && segments[1] === 'objectives'")
    && orphanBlock.includes("segments[0] === 'process_flow' && segments[1] === 'branch_choices'")
    && orphanBlock.includes("segments[0] === 'objects' && segments[2] === 'generation_specs'")
    && orphanBlock.includes("items: 'item_entries'")
    && orphanBlock.includes("actors: 'actor_entries'")
    && orphanBlock.includes("rooms: 'room_entries'")
    && orphanBlock.includes("dungeons: 'dungeon_entries'")
    && orphanBlock.includes("segments[0] === 'objects' && segments[1] === 'institutions'")
    && orphanBlock.includes('activateStep(panel.dataset.stepPanel);')
    && orphanBlock.includes('target.row.setAttribute(\'data-identity-located\', \'\');')
    && orphanBlock.includes('target.field.value = \'\';')
    && orphanBlock.includes('markDraftDirty();')
    && orphanBlock.includes('cannot be cleared inline.'),
  'orphan JSON pointers locate the owning builder field and scalar references clear inline',
);

const collectionsMap = sliceBetween('const identityRepairCollections = {', 'function identityTombstones(');
assert(
  collectionsMap
    && collectionsMap.includes("chapters: { kind: 'chapter', field: 'chapter_id' }")
    && collectionsMap.includes("scenes: { kind: 'scene', field: 'scene_id' }")
    && collectionsMap.includes("task_entries: { kind: 'task', field: 'task_id' }")
    && collectionsMap.includes("approach_entries: { kind: 'approach', field: 'approach_id' }")
    && collectionsMap.includes("branch_choice_entries: { kind: 'choice', field: 'choice_id' }")
    && collectionsMap.includes("objective_entries: { kind: 'objective', field: 'objective_id' }")
    && collectionsMap.includes("item_entries: { kind: 'item', field: 'item_id' }"),
  'identity repair maps row collections to their identity kinds and identifier fields',
);

const addRowBlock = sliceBetween('function addCollectionRow(', 'function duplicateCollectionRow(');
assert(
  addRowBlock
    && addRowBlock.includes('const identitySpec = identityRepairCollections[collection];')
    && addRowBlock.includes("makeIdentityActionButton('Rename ID…', 'data-row-rename-identity', identitySpec.kind)")
    && addRowBlock.includes('rename.dataset.rowIdentityCollection = collection;')
    && addRowBlock.includes("makeIdentityActionButton('Remove ID…', 'data-row-remove-identity', identitySpec.kind)")
    && addRowBlock.includes('removeIdentity.dataset.rowIdentityCollection = collection;')
    && addRowBlock.includes('remove.before(moveUp, moveDown, duplicate, rename, removeIdentity);')
    && addRowBlock.includes("identityField.addEventListener('input', () => {")
    && addRowBlock.includes('identityFieldTombstoneWarning(identitySpec.kind, identityField.value)')
    && addRowBlock.includes('Tombstone warning:')
    && addRowBlock.includes('remove.before(moveUp, moveDown, duplicate);'),
  'identity-backed rows add per-row rename and remove controls with tombstone input warnings',
);

const rowDelegation = sliceBetween('const renameIdentityRow = target.closest(', 'const removeRow = target.closest(');
assert(
  rowDelegation
    && rowDelegation.includes("target.closest('[data-row-remove-identity]')")
    && rowDelegation.includes("trigger.getAttribute('data-row-identity-collection')")
    && rowDelegation.includes('const spec = identityRepairCollections[collection];')
    && rowDelegation.includes('const field = rowField(row, spec?.field || \'\');')
    && rowDelegation.includes('const id = String(field?.value || \'\').trim();')
    && rowDelegation.includes("'Enter an identifier before renaming it.'")
    && rowDelegation.includes("'Enter an identifier before removing it.'")
    && rowDelegation.includes('renameDraftIdentity(kind, id);')
    && rowDelegation.includes('removeDraftIdentity(kind, id);')
    && rowDelegation.includes('event.preventDefault();'),
  'row action click delegation routes per-row identity buttons through the shared repair helpers',
);

const applyBlock = sliceBetween('async function applySavedDraft(', 'async function postIdentityRequest(');
assert(
  applyBlock
    && applyBlock.includes('draftRevision = Number(draft.revision || 0);')
    && applyBlock.includes('viewedRevision = null;')
    && applyBlock.includes('draftCanEdit = draft.can_edit === true;')
    && applyBlock.includes('draftIsOwner = draft.is_owner === true;')
    && applyBlock.includes("draftLifecycle = String(draft.status || '');")
    && applyBlock.includes('draftTemplateId = String(draft.published_template_id || draft.source_template_id || \'\');')
    && applyBlock.includes('draftDirty = false;')
    && applyBlock.includes('applyDraftOwnershipState();')
    && applyBlock.includes('updateDraftUrl();')
    && applyBlock.includes('refreshStorylineImagePanel();')
    && applyBlock.includes('hydrateFromPayload(draft.payload || {});')
    && applyBlock.includes('renderCurrentState(draft.current_state, storylineStatusElements);')
    && applyBlock.includes('refreshPreview();')
    && applyBlock.includes('await refreshDraftPicker();')
    && applyBlock.includes('await refreshRevisionPicker();')
    && applyBlock.includes('return draft;'),
  'saved identity repair responses refresh revision, editability, payload, state, preview, and pickers',
);

assert(
  script.includes('let draftMetadata = {};')
    && script.includes("draftMetadata = payload.metadata && typeof payload.metadata === 'object' && !Array.isArray(payload.metadata)")
    && script.includes('...(Object.keys(draftMetadata).length ? { metadata: draftMetadata } : {}),')
    && script.includes("const raw = Array.isArray(draftMetadata?.tombstones) ? draftMetadata.tombstones : [];")
    && script.includes("draftMetadata = payload.metadata && typeof payload.metadata === 'object' && !Array.isArray(payload.metadata)\n            ? payload.metadata\n            : {};"),
  'draft metadata and tombstones survive hydrate and blueprint save round-trips',
);

const tombstoneWarning = sliceBetween('function identityFieldTombstoneWarning(', 'function renderWorldPlacementStatus(');
assert(
  tombstoneWarning
    && tombstoneWarning.includes('identityTombstones().find((tombstone) => tombstone.kind === kind && tombstone.id === clean)')
    && tombstoneWarning.includes('was deleted from this draft and cannot be reused.'),
  'typing a tombstoned identifier warns that the identifier cannot be reused',
);

assert(
  !script.includes('b67acd49-5283-48a5-886d-61f047140c79')
    && !/(renameIdentityUrlTemplate|removeIdentityUrlTemplate)[^\n]*(publish|canonical)/.test(script),
  'identity repair targets the draft identity routes only and never touches live draft data',
);

const allocatorBlock = sliceBetween('function sanitizeIdentifier(value)', 'Drupal.behaviors.gmStorylineBuilder');
assert(allocatorBlock, 'identifier sanitizer and allocator block is present');
if (allocatorBlock) {
  const { createIdentifierAllocator } = new Function(
    `${allocatorBlock}\nreturn { createIdentifierAllocator };`,
  )();
  const allocator = createIdentifierAllocator([]);
  const allocatorPattern = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
  const oneChar = allocator('X', 'item');
  const normalized = allocator('Bad__ID!!', 'item');
  const longBase = 'A'.repeat(200);
  const longFirst = allocator(longBase, 'item');
  const longSecond = allocator(longBase, 'item');
  assert(
    oneChar === 'item'
      && normalized === 'bad-id'
      && longFirst.length === 96
      && allocatorPattern.test(longFirst)
      && longSecond.length === 96
      && longSecond.endsWith('-2')
      && allocatorPattern.test(longSecond),
    'identifier allocator enforces pattern and 2-96 length bounds while deduping',
  );
}

process.exitCode = failed ? 1 : 0;
