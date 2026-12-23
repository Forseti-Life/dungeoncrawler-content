import assert from 'node:assert/strict';
import test from 'node:test';
import { DungeonEditorShell } from '../js/v2/editor/DungeonEditorShell.js';

function shell() {
  const editor = Object.create(DungeonEditorShell.prototype);
  Object.assign(editor, {
    container: null,
    bus: { emit() {} },
    urls: {
      draft: '/drafts/{draft_id}',
      describeCommand: '/drafts/{draft_id}/describe',
      publishReadiness: '/drafts/{draft_id}/publish-readiness',
      command: '/drafts/{draft_id}/commands',
    },
    draft: null,
    model: null,
    _dom: {},
    _history: [],
    _redoStack: [],
    _hexSaveQueue: [],
    _hexSaveRunning: false,
    _hexSaveTraceTargets: new Map(),
    _districtContext: null,
    _districtContextKey: '',
    _districtContextRequest: 0,
    _districtContextLoading: false,
    _districtContextError: '',
    _districtContextVisible: null,
    _warningQueue: [],
    _pendingWarningIds: new Set(),
    publicationReadiness: null,
    selectedPlacementId: null,
    selectedLinkId: null,
    selectedRegionId: null,
    _linking: null,
    _gmRefreshPromise: null,
  });
  editor._hexSaveTrace = () => {};
  editor._draftUrl = (kind) => `/drafts/${editor.draft.draft_id}/${kind}`;
  return editor;
}

test('a new draft at revision 0 is accepted after a higher-revision draft', async () => {
  const editor = shell();
  const oldModel = {
    draft_id: 'draft-a',
    revision: 9,
    placements: [],
    occupancy: {},
    port_links: [],
  };
  const newModel = {
    draft_id: 'draft-b',
    revision: 0,
    placements: [],
    occupancy: {},
    port_links: [],
  };
  editor.model = oldModel;
  editor.draft = { draft_id: 'draft-b', status: 'active' };
  editor._hexSaveQueue.push({ args: { placement_id: 'p1', q: 0, r: 0 }, attempts: 1 });
  editor._hexSaveTraceTargets.set('p1:0:0', { placementId: 'p1', q: 0, r: 0 });
  editor.selectedPlacementId = 'old-placement';
  let installed = null;
  editor._getJson = async () => ({ data: newModel });
  editor._logHexReadModel = () => {};
  editor._overlayPendingHexEdits = () => {};
  editor._setModel = (model) => { installed = model; };

  await editor.refresh();

  assert.equal(installed, newModel);
  assert.equal(editor.model, oldModel, 'stub setModel does not assign editor.model');
  assert.equal(editor._hexSaveQueue.length, 0);
  assert.equal(editor._hexSaveTraceTargets.size, 0);
  assert.equal(editor.selectedPlacementId, null);
});

test('a late describe response from a previous draft is ignored', async () => {
  const editor = shell();
  const currentModel = { draft_id: 'draft-b', revision: 0, placements: [] };
  editor.model = currentModel;
  editor.draft = { draft_id: 'draft-a', status: 'active' };
  let resolveRequest;
  editor._getJson = () => new Promise((resolve) => { resolveRequest = resolve; });
  editor._logHexReadModel = () => {};
  editor._overlayPendingHexEdits = () => {};
  let setModelCalls = 0;
  editor._setModel = () => { setModelCalls += 1; };

  const pending = editor.refresh();
  editor.draft = { draft_id: 'draft-b', status: 'active' };
  resolveRequest({ data: { draft_id: 'draft-a', revision: 10, placements: [] } });
  await pending;

  assert.equal(setModelCalls, 0);
  assert.equal(editor.model, currentModel);
});

test('a describe response whose draft id does not match the request is ignored', async () => {
  const editor = shell();
  const currentModel = { draft_id: 'draft-a', revision: 4, placements: [] };
  editor.model = currentModel;
  editor.draft = { draft_id: 'draft-a', status: 'active' };
  editor._getJson = async () => ({ data: { draft_id: 'draft-b', revision: 0, placements: [] } });
  editor._logHexReadModel = () => {};
  editor._overlayPendingHexEdits = () => {};
  let setModelCalls = 0;
  editor._setModel = () => { setModelCalls += 1; };

  await editor.refresh();

  assert.equal(setModelCalls, 0);
  assert.equal(editor.model, currentModel);
});

test('a queued hex save aborts instead of posting to a newly selected draft', async () => {
  const editor = shell();
  editor.draft = { draft_id: 'draft-a', status: 'active' };
  editor.model = { draft_id: 'draft-a', revision: 9, placements: [] };
  editor._hexSaveQueue.push({
    args: { placement_id: 'p1', q: 0, r: 0, elevation_ft: 5 },
    axial: '0,0',
    attempts: 1,
  });
  editor._ensureMutableDraft = async () => {
    editor.draft = { draft_id: 'draft-b', status: 'active' };
    editor.model = { draft_id: 'draft-b', revision: 0, placements: [] };
    return editor.draft;
  };
  let postCalls = 0;
  editor._postJson = async () => { postCalls += 1; return { data: {} }; };
  editor._clearTraceTargetsForBatch = () => {};
  editor._setStatus = () => {};
  editor._appendGmMessage = () => {};

  await editor._drainHexSaveQueue();

  assert.equal(postCalls, 0);
  assert.equal(editor._hexSaveRunning, false);
});
