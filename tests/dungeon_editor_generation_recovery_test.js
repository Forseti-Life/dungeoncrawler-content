const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { stripModuleSyntax } = require('./helpers/js-module');

globalThis.DungeonCrawlerPlacementTransform = {};
globalThis.window = {
  setInterval: globalThis.setInterval,
  clearInterval: globalThis.clearInterval,
};

const source = stripModuleSyntax(fs.readFileSync(
  path.resolve(__dirname, '../js/v2/editor/DungeonEditorShell.js'),
  'utf8',
));
const DungeonEditorShell = new Function(
  `${source}\nreturn DungeonEditorShell;`,
)();

function makeShell() {
  const shell = Object.create(DungeonEditorShell.prototype);
  shell.draft = null;
  shell.model = null;
  shell.settings = {};
  shell.urls = {};
  shell._draftLoadPromise = null;
  shell._busy = false;
  shell._waitingOnGenerator = false;
  shell._lastGmError = null;
  shell._gm = { context: {}, manifest: null };
  shell._dom = {
    generatePrompt: { value: 'A crypt with two rooms' },
    generateTheme: { value: 'crypt' },
    generateRoomCount: { value: '2' },
    generateSeed: { value: '' },
    generateOpenAbove: { checked: false },
    generateOpenBelow: { checked: false },
    dungeonSelect: { value: '' },
    reviewGeneratedPlanBtn: { hidden: false },
    generateStatus: { textContent: '', dataset: {}, hidden: true },
  };
  shell.busyStates = [];
  shell.messages = [];
  shell.statuses = [];
  shell._setBusy = (busy) => {
    shell.busyStates.push(busy);
    shell._busy = busy;
  };
  shell._setGmState = () => {};
  shell._setStatus = (message, level = 'info') => {
    shell.statuses.push({ message, level });
  };
  shell._appendGmMessage = (kind, message) => {
    shell.messages.push({ kind, message });
  };
  shell._waitForHexSaveQueue = async () => {};
  return shell;
}

function testGenerationReadinessUsesExistingProfileAndServerManifest() {
  const shell = makeShell();
  shell.urls.gm = '/api/editor/gm';
  shell._dom.generateTheme.selectedOptions = [{ textContent: 'Crypt' }];
  shell._dom.generateProfile = { textContent: '' };
  shell._dom.generateReadiness = { textContent: '', dataset: {} };
  shell._dom.generateBtn = { disabled: false, title: '' };
  shell._gm.manifest = { families: { planning: [{ name: 'generate_dungeon_layout' }] } };

  shell._renderGenerationReadiness();

  assert.equal(shell._dom.generateProfile.textContent, 'Selected profile: Crypt.');
  assert.equal(shell._dom.generateBtn.disabled, false);
  assert.match(shell._dom.generateReadiness.textContent, /server advertises/);
  assert.match(shell._dom.generateReadiness.textContent, /Provider readiness/);
  assert.match(shell._dom.generateReadiness.textContent, /Actor Editor/);

  shell._gm.manifest = { families: {} };
  shell._renderGenerationReadiness();
  assert.equal(shell._dom.generateBtn.disabled, true);
  assert.match(shell._dom.generateReadiness.textContent, /Dungeon Editor server/);
  assert.match(shell._dom.generateReadiness.textContent, /Actor Editor/);
  assert.match(shell._dom.generateReadiness.textContent, /provider/);

  shell._gm.manifest = { families: { planning: [{ name: 'generate_dungeon_layout' }] } };
  shell.urls.gm = '';
  shell._renderGenerationReadiness();
  assert.equal(shell._dom.generateBtn.disabled, true);
  assert.match(shell._dom.generateReadiness.textContent, /server endpoint is not configured/);
  assert.match(shell._dom.generateReadiness.textContent, /Actor Editor/);
  shell.urls.gm = '/api/editor/gm';
  shell._busy = true;
  shell._renderGenerationReadiness();
  assert.equal(shell._dom.generateBtn.disabled, true);
  assert.match(shell._dom.generateReadiness.textContent, /temporarily disabled/);
  shell._busy = false;
  shell._lastGmError = Object.assign(new Error('provider unavailable'), { code: 'generation_provider_unavailable' });
  shell._renderGenerationReadiness();
  assert.equal(shell._dom.generateBtn.disabled, false, 'provider failures remain retryable');
  assert.match(shell._dom.generateReadiness.textContent, /provider dependency failure/);
}

async function testWaitsForLoadAndStartsEditableDraft() {
  let finishLoad;
  const pendingLoad = new Promise((resolve) => {
    finishLoad = resolve;
  });
  const shell = makeShell();
  shell._draftLoadPromise = pendingLoad;
  let ensureStarts = 0;
  let hexWaits = 0;
  let invokes = 0;
  shell._ensureMutableDraft = async () => {
    ensureStarts += 1;
    assert.equal(shell._busy, true, 'creating an editable draft owns the busy lock');
    shell.draft = {
      draft_id: 'editable-draft',
      dungeon_id: 'new-dungeon-5076d54e',
      status: 'active',
    };
    return shell.draft;
  };
  shell._waitForHexSaveQueue = async () => {
    hexWaits += 1;
    assert.equal(shell._busy, false, 'hex saves must drain before generation starts');
  };
  shell._invokeGmTool = async (tool, args, dryRun) => {
    invokes += 1;
    assert.equal(tool, 'generate_dungeon_layout');
    assert.equal(args.prompt, 'A crypt with two rooms');
    assert.equal(dryRun, false);
    assert.equal(shell.draft.draft_id, 'editable-draft');
    assert.equal(shell._busy, false);
    assert.equal(ensureStarts, 1);
    assert.equal(hexWaits, 1);
    // Simulate another editor operation claiming busy during refresh.
    shell._busy = true;
    return {
      command_plan: [{ command_type: 'add_room' }, { command_type: 'add_room' }],
      tool_result: { selected_rooms: ['crypt', 'crypt-2'] },
      validation: { findings: [] },
    };
  };

  const generation = shell._generateDungeonLayout();
  await Promise.resolve();
  assert.equal(ensureStarts, 0, 'generation must wait for the in-flight load');
  assert.equal(invokes, 0, 'generation must not invoke the tool before the load settles');

  shell.draft = {
    draft_id: null,
    dungeon_id: 'new-dungeon-5076d54e',
    status: 'published',
  };
  shell.model = { dungeon_id: 'new-dungeon-5076d54e' };
  finishLoad();
  const envelope = await generation;

  assert.ok(envelope);
  assert.equal(invokes, 1);
  assert.equal(ensureStarts, 1);
  assert.equal(hexWaits, 1);
  assert.equal(shell._draftLoadPromise, null);
  assert.equal(shell._waitingOnGenerator, false);
  assert.deepEqual(shell.busyStates, [true, false], 'generation must not release another operation busy lock');
  assert.equal(shell._busy, true);
  assert.equal(shell._dom.reviewGeneratedPlanBtn.hidden, false);
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'success');
  assert.match(shell._dom.generateStatus.textContent, /2 commands for 2 rooms\./);
  assert.match(shell._dom.generateStatus.textContent, /Nothing was applied yet\./);
}

async function testBusyRejectsWithoutClobberingLock() {
  const shell = makeShell();
  shell.draft = { draft_id: 'active-draft', status: 'active' };
  shell._busy = true;
  let sideEffects = 0;
  shell._ensureMutableDraft = async () => {
    sideEffects += 1;
  };
  shell._waitForHexSaveQueue = async () => {
    sideEffects += 1;
  };
  shell._invokeGmTool = async () => {
    sideEffects += 1;
    return {};
  };

  const result = await shell._generateDungeonLayout();

  assert.equal(result, null);
  assert.equal(sideEffects, 0);
  assert.equal(shell._busy, true);
  assert.deepEqual(shell.busyStates, [], 'busy rejection must not alter the existing lock');
  assert.equal(shell._waitingOnGenerator, false);
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'error');
  assert.match(shell._dom.generateStatus.textContent, /Another editor operation is still running/);
  assert.equal(shell._lastGmError?.message, shell._dom.generateStatus.textContent);
}

async function testFallbackLoadsSelectedDungeonThenStartsDraft() {
  const shell = makeShell();
  shell._dom.dungeonSelect.value = 'new-dungeon-fallback';
  let loadedId = null;
  let inspectedDraftId = null;
  let ensureStarts = 0;
  shell.loadDungeon = async (dungeonId) => {
    loadedId = dungeonId;
    shell.draft = {
      draft_id: null,
      dungeon_id: dungeonId,
      status: 'published',
    };
    shell.model = { dungeon_id: dungeonId };
  };
  shell._ensureMutableDraft = async () => {
    ensureStarts += 1;
    shell.draft = {
      draft_id: 'editable-from-fallback',
      dungeon_id: loadedId,
      status: 'active',
    };
    return shell.draft;
  };
  shell._invokeGmTool = async () => {
    inspectedDraftId = shell.draft.draft_id;
    return {
      command_plan: [],
      tool_result: { selected_rooms: [] },
      validation: { findings: [{ code: 'connectivity' }] },
    };
  };

  const envelope = await shell._generateDungeonLayout();

  assert.ok(envelope);
  assert.equal(loadedId, 'new-dungeon-fallback');
  assert.equal(ensureStarts, 1);
  assert.equal(inspectedDraftId, 'editable-from-fallback');
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'success');
  assert.match(shell._dom.generateStatus.textContent, /1 validation finding/);
}

async function testHexSaveFailureStopsGeneration() {
  const shell = makeShell();
  shell.draft = { draft_id: 'active-draft', status: 'active' };
  shell._waitForHexSaveQueue = async () => {
    throw new Error('still syncing');
  };
  let invokes = 0;
  shell._invokeGmTool = async () => {
    invokes += 1;
    return {};
  };

  const result = await shell._generateDungeonLayout();

  assert.equal(result, null);
  assert.equal(invokes, 0);
  assert.equal(shell._busy, false);
  assert.equal(shell._waitingOnGenerator, false);
  assert.equal(shell._dom.reviewGeneratedPlanBtn.hidden, true);
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'error');
  assert.match(shell._dom.generateStatus.textContent, /Pending hex edits could not be saved before generation: still syncing/);
}

async function testMissingGmEndpointReportsSpecificError() {
  const shell = makeShell();
  shell.draft = { draft_id: 'active-draft', status: 'active' };
  shell.urls = { gm: '' };
  shell._invokeGmTool = (tool, args, dryRun) => shell._sendGmRequest(
    { type: 'tool_call', tool_name: tool, arguments: args },
    dryRun,
    tool,
  );

  const result = await shell._generateDungeonLayout();

  assert.equal(result, null);
  assert.equal(shell._lastGmError?.message, 'Editor GM harness endpoint is not configured.');
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'error');
  assert.equal(shell._dom.generateStatus.textContent, 'Editor GM harness endpoint is not configured.');
  assert.notEqual(shell._dom.generateStatus.textContent, 'Dungeon generation failed.');
  assert.equal(shell.messages.length, 1);
  assert.equal(shell.messages[0].kind, 'error');
  assert.equal(shell.messages[0].message, 'Editor GM harness endpoint is not configured.');
}

async function testMissingDraftRejectedBeforeInvocation() {
  const shell = makeShell();
  let invokes = 0;
  shell._invokeGmTool = async () => {
    invokes += 1;
    return {};
  };

  const result = await shell._generateDungeonLayout();

  assert.equal(result, null);
  assert.equal(invokes, 0);
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'error');
  assert.equal(shell._dom.generateStatus.textContent, 'Load or create a dungeon before generating a layout.');
}

async function testSendGmRequestPrechecksRecordLastError() {
  const shell = makeShell();

  shell.draft = null;
  shell.urls = { gm: '/gm' };
  let result = await shell._sendGmRequest({ type: 'natural_language', utterance: 'Build a crypt' }, false, 'assistant');
  assert.equal(result, null);
  assert.equal(shell._lastGmError?.message, 'Load or create a dungeon before using the assistant.');

  shell.draft = { draft_id: 'active-draft', status: 'active' };
  shell.urls = { gm: '' };
  result = await shell._sendGmRequest({ type: 'tool_call', tool_name: 'generate_dungeon_layout' }, false, 'generate_dungeon_layout');
  assert.equal(result, null);
  assert.equal(shell._lastGmError?.message, 'Editor GM harness endpoint is not configured.');

  shell.urls = { gm: '/gm' };
  shell._busy = true;
  result = await shell._sendGmRequest({ type: 'tool_call', tool_name: 'generate_dungeon_layout' }, false, 'generate_dungeon_layout');
  assert.equal(result, null);
  assert.equal(shell._lastGmError?.message, 'Another request is still running.');
  assert.equal(shell._busy, true);
  assert.deepEqual(shell.messages.map(({ kind, message }) => ({ kind, message })), [
    { kind: 'error', message: 'Load or create a dungeon before using the assistant.' },
    { kind: 'error', message: 'Editor GM harness endpoint is not configured.' },
    { kind: 'error', message: 'Another request is still running.' },
  ]);
}

async function testStorylineGenerationBuildsRoomsThenLaysOut() {
  const shell = makeShell();
  shell.settings.selectedStorylineDraftId = '18e7292a-5d21-48d1-b2b3-c4b52ec27345';
  shell._dom.generatePrompt.value = '';
  shell.draft = { draft_id: 'story-draft', status: 'active', revision: 3 };
  const calls = [];
  shell._invokeGmTool = async (tool, args, dryRun) => {
    calls.push({ tool, args, dryRun, revision: shell.draft.revision });
    if (calls.length === 1) {
      return {
        tool_result: {
          state: 'building_rooms',
          rooms_built_now: ['ltba-vault-entry', 'ltba-grandmas-house-parlor'],
          rooms_waiting: ['ltba-tomb-hazard-room'],
          next_step: '1 of 3 rooms still to build. Continue building the site.',
        },
      };
    }
    shell.draft.revision = 9;
    return {
      tool_result: {
        state: 'laid_out',
        revision: 9,
        final_revision: 9,
        placed_rooms: 3,
        is_valid: true,
        next_step: 'Every room in the story is placed and passes publication checks. Review the layout, then publish.',
      },
      validation: { findings: [] },
    };
  };

  const envelope = await shell._generateDungeonLayout();

  assert.ok(envelope);
  assert.equal(calls.length, 2, 'storyline generation continues until rooms are laid out');
  for (const call of calls) {
    assert.equal(call.tool, 'build_site_from_story_brief');
    assert.equal(call.dryRun, false);
    assert.equal(call.args.storyline_draft_id, '18e7292a-5d21-48d1-b2b3-c4b52ec27345');
    assert.equal(call.args.expected_revision, 3);
    assert.equal(call.args.theme, 'crypt', 'storyline generation forwards the selected generation theme');
  }
  assert.equal(shell._dom.reviewGeneratedPlanBtn.hidden, true, 'applied storyline layouts do not offer a pending plan review');
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'success');
  assert.match(shell._dom.generateStatus.textContent, /Story site laid out in \d+s: 3 rooms placed\. Publication checks pass\./);
  assert.match(shell._dom.generateStatus.textContent, /Review the layout, then publish\./);
  assert.equal(shell._waitingOnGenerator, false);
}

async function testStorylineGenerationReportsValidationFindings() {
  const shell = makeShell();
  shell.settings.selectedStorylineDraftId = '18e7292a-5d21-48d1-b2b3-c4b52ec27345';
  shell.draft = { draft_id: 'story-draft', status: 'active', revision: 2 };
  shell._invokeGmTool = async () => ({
    tool_result: {
      state: 'laid_out',
      final_revision: 5,
      placed_rooms: 2,
      is_valid: false,
      next_step: 'The site is laid out. Address the validation findings before publishing.',
    },
    validation: { findings: [{ code: 'district_surface_not_published' }] },
  });

  const envelope = await shell._generateDungeonLayout();

  assert.ok(envelope);
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'success');
  assert.match(shell._dom.generateStatus.textContent, /2 rooms placed\. 1 validation finding requires review\./);
  assert.match(shell._dom.generateStatus.textContent, /Address the validation findings before publishing\./);
}

async function testStorylineGenerationForwardsAdjacentLevelOpenings() {
  const shell = makeShell();
  shell.settings.selectedStorylineDraftId = '18e7292a-5d21-48d1-b2b3-c4b52ec27345';
  shell._dom.generateOpenAbove.checked = true;
  shell.draft = { draft_id: 'story-draft', status: 'active', revision: 3 };
  const calls = [];
  shell._invokeGmTool = async (tool, args) => {
    calls.push({ tool, args });
    return {
      tool_result: {
        state: 'laid_out',
        final_revision: 12,
        placed_rooms: 2,
        is_valid: true,
        level_openings: {
          requested: ['above'],
          transitions: [{
            direction: 'above',
            target_level_id: 1,
            created: true,
            other_district_draft_id: 'upper-draft',
          }],
        },
      },
      validation: { findings: [] },
    };
  };

  const envelope = await shell._generateDungeonLayout();

  assert.ok(envelope);
  assert.equal(calls.length, 1);
  assert.equal(calls[0].tool, 'build_site_from_story_brief');
  assert.deepEqual(calls[0].args.level_openings, ['above']);
  assert.match(shell._dom.generateStatus.textContent, /Adjacent openings: above level 1 \(created\)\./);
}

async function testNonStorylineGenerationRejectsAdjacentOpenings() {
  const shell = makeShell();
  shell._dom.generateOpenBelow.checked = true;
  shell.draft = { draft_id: 'editable-draft', status: 'active', revision: 3 };
  let invokes = 0;
  shell._invokeGmTool = async () => {
    invokes += 1;
    return {};
  };

  const result = await shell._generateDungeonLayout();

  assert.equal(result, null);
  assert.equal(invokes, 0, 'unsupported opening requests never reach the generator');
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'error');
  assert.match(shell._dom.generateStatus.textContent, /require a storyline-linked dungeon site/);
  assert.equal(shell._waitingOnGenerator, false);
  assert.equal(shell._busy, false);
}

async function testStorylineGenerationSurfacesToolFailure() {
  const shell = makeShell();
  shell.settings.selectedStorylineDraftId = '18e7292a-5d21-48d1-b2b3-c4b52ec27345';
  shell.draft = { draft_id: 'story-draft', status: 'active', revision: 4 };
  shell._invokeGmTool = async () => {
    shell._lastGmError = new Error('story_room_missing');
    return null;
  };

  const result = await shell._generateDungeonLayout();

  assert.equal(result, null);
  assert.equal(shell._dom.generateStatus.dataset.statusLevel, 'error');
  assert.equal(shell._dom.generateStatus.textContent, 'story_room_missing');
  assert.equal(shell._waitingOnGenerator, false);
  assert.equal(shell._busy, false);
}

async function run() {
  testGenerationReadinessUsesExistingProfileAndServerManifest();
  await testWaitsForLoadAndStartsEditableDraft();
  await testBusyRejectsWithoutClobberingLock();
  await testFallbackLoadsSelectedDungeonThenStartsDraft();
  await testHexSaveFailureStopsGeneration();
  await testMissingGmEndpointReportsSpecificError();
  await testMissingDraftRejectedBeforeInvocation();
  await testSendGmRequestPrechecksRecordLastError();
  await testStorylineGenerationBuildsRoomsThenLaysOut();
  await testStorylineGenerationReportsValidationFindings();
  await testStorylineGenerationSurfacesToolFailure();
}

run().then(() => {
  console.log('Dungeon editor generation waits for loads, converts drafts, drains saves, and reports specific failures.');
}).catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
