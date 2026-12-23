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

test('refresh syncs draft status and publication fields from the describe model', async () => {
  const editor = shell();
  editor.draft = {
    draft_id: 'draft-a',
    status: 'active',
    revision: 11,
    base_version_id: 'base-uuid',
    published_version_id: null,
  };
  editor.model = { draft_id: 'draft-a', revision: 11, placements: [] };
  editor._getJson = async () => ({
    data: {
      draft_id: 'draft-a',
      status: 'published',
      revision: 12,
      base_version_id: 'base-uuid',
      published_version_id: 'published-uuid',
      placements: [],
    },
  });
  editor._logHexReadModel = () => {};
  editor._overlayPendingHexEdits = () => {};
  editor._setModel = () => {};

  await editor.refresh();

  assert.equal(editor.draft.status, 'published');
  assert.equal(editor.draft.revision, 12);
  assert.equal(editor.draft.base_version_id, 'base-uuid');
  assert.equal(editor.draft.published_version_id, 'published-uuid');
});

test('a non-active conflict refreshes, clears newer queued hex edits, and does not retry', async () => {
  const editor = shell();
  editor.draft = { draft_id: 'draft-a', status: 'active', revision: 11, base_version_id: 'base-uuid' };
  editor.model = { draft_id: 'draft-a', revision: 11, placements: [] };
  editor._hexSaveQueue.push({
    args: { placement_id: 'p1', q: 0, r: 0, terrain_type: 'grass' },
    axial: '0,0',
    attempts: 1,
  });
  editor._ensureMutableDraft = async () => editor.draft;
  editor._postJson = async () => {
    editor._hexSaveQueue.push({
      args: { placement_id: 'p1', q: 1, r: 0, terrain_type: 'grass' },
      axial: '1,0',
      attempts: 1,
    });
    const error = new Error('Dungeon Editor domain rejection: dungeon_draft_not_active');
    error.status = 409;
    error.code = 'dungeon_draft_not_active';
    throw error;
  };
  let refreshCalls = 0;
  editor.refresh = async () => {
    refreshCalls += 1;
    editor.draft = { ...editor.draft, status: 'published', revision: 12, published_version_id: 'published-uuid' };
    editor.model = { ...editor.model, revision: 12 };
  };
  const statuses = [];
  const gmMessages = [];
  editor._setStatus = (message, level) => statuses.push({ message, level });
  editor._appendGmMessage = (level, message) => gmMessages.push({ level, message });

  await editor._drainHexSaveQueue();

  assert.equal(refreshCalls, 1);
  assert.equal(editor.draft.status, 'published');
  assert.equal(editor._hexSaveQueue.length, 0);
  assert.equal(editor._hexSaveRunning, false);
  assert.equal(statuses.length, 1);
  assert.equal(statuses[0].level, 'error');
  assert.match(statuses[0].message, /already been published and is no longer editable/);
  assert.match(statuses[0].message, /1 queued hex edit discarded/);
  assert.deepEqual(gmMessages, [{ level: 'error', message: statuses[0].message }]);
});

test('applyCommand refreshes on a draft-state conflict instead of showing a raw error', async () => {
  const editor = shell();
  editor.draft = { draft_id: 'draft-a', status: 'active', revision: 11 };
  editor.model = { draft_id: 'draft-a', revision: 11, placements: [] };
  editor._ensureMutableDraft = async () => editor.draft;
  editor._postJson = async () => {
    const error = new Error('Base version conflict');
    error.status = 409;
    error.code = 'base_version_conflict';
    throw error;
  };
  let refreshCalls = 0;
  editor.refresh = async () => {
    refreshCalls += 1;
    editor.draft = { ...editor.draft, revision: 12 };
  };
  let rawErrors = 0;
  editor._showError = () => { rawErrors += 1; };
  editor._emitMap = () => {};
  editor._setBusy = () => {};
  editor._updateHistoryButtons = () => {};
  let status = null;
  editor._setStatus = (message, level) => { status = { message, level }; };

  const result = await editor.applyCommand('set_district_hex_properties', {});

  assert.equal(result, null);
  assert.equal(refreshCalls, 1);
  assert.equal(rawErrors, 0);
  assert.equal(status.level, 'error');
  assert.match(status.message, /published dungeon changed since this draft was opened/);
});

test('publish refuses a draft that is already published without posting', async () => {
  const editor = shell();
  editor.draft = { draft_id: 'draft-a', status: 'published', revision: 12 };
  editor.model = { draft_id: 'draft-a', revision: 12, placements: [] };
  editor.publicationReadiness = { ready: true };
  editor._dom = { publishVersion: { value: '1.0.3' } };
  let postCalls = 0;
  editor._postJson = async () => { postCalls += 1; return { data: {} }; };
  let feedback = null;
  let status = null;
  editor._setPublishFeedback = (message, level) => { feedback = { message, level }; };
  editor._setStatus = (message, level) => { status = { message, level }; };
  editor._showError = () => { throw new Error('raw error should not be shown'); };
  editor._setBusy = () => {};
  editor.refreshPublicationReadiness = async () => {};

  const result = await editor.publish();

  assert.equal(result, null);
  assert.equal(postCalls, 0);
  assert.equal(feedback.level, 'error');
  assert.match(feedback.message, /already been published and is no longer editable/);
  assert.deepEqual(status, feedback);
});

test('publish conflict refreshes and reports a plain-English error without a raw error banner', async () => {
  const editor = shell();
  editor.draft = { draft_id: 'draft-a', status: 'active', revision: 11, base_version_id: 'base-uuid' };
  editor.model = { draft_id: 'draft-a', revision: 11, placements: [] };
  editor.publicationReadiness = { ready: true };
  editor._dom = {
    publishVersion: { value: '1.0.3' },
    publishButton: { textContent: '' },
    publishNote: { value: '' },
  };
  editor._postJson = async () => {
    const error = new Error('Base version conflict');
    error.status = 409;
    error.code = 'base_version_conflict';
    throw error;
  };
  let refreshCalls = 0;
  editor.refresh = async () => {
    refreshCalls += 1;
    editor.draft = { ...editor.draft, status: 'published', revision: 12 };
    editor.model = { ...editor.model, revision: 12 };
  };
  let rawErrors = 0;
  editor._showError = () => { rawErrors += 1; };
  editor._setBusy = () => {};
  editor._setPublishFeedback = (message, level) => { editor._feedback = { message, level }; };
  editor._setStatus = (message, level) => { editor._status = { message, level }; };
  let readinessRefreshes = 0;
  editor.refreshPublicationReadiness = async () => { readinessRefreshes += 1; };

  const result = await editor.publish();

  assert.equal(result, null);
  assert.equal(refreshCalls, 1);
  assert.equal(rawErrors, 0);
  assert.equal(readinessRefreshes, 1);
  assert.equal(editor._feedback.level, 'error');
  assert.match(editor._feedback.message, /published dungeon changed since this draft was opened/);
  assert.deepEqual(editor._status, editor._feedback);
});
