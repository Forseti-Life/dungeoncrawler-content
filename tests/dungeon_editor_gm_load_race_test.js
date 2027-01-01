const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { stripModuleSyntax } = require('./helpers/js-module');

globalThis.DungeonCrawlerPlacementTransform = {};
globalThis.rememberEditorGmMessage = () => {};
const source = stripModuleSyntax(fs.readFileSync(
  path.resolve(__dirname, '../js/v2/editor/DungeonEditorShell.js'),
  'utf8',
));
const DungeonEditorShell = new Function(
  `${source}\nreturn DungeonEditorShell;`,
)();

async function run() {
  let finishLoad;
  const load = new Promise((resolve) => {
    finishLoad = resolve;
  });
  const messages = [];
  const requests = [];
  const shell = Object.create(DungeonEditorShell.prototype);
  shell.draft = null;
  shell.settings = {};
  shell._draftLoadPromise = load;
  shell._gmRefreshPromise = null;
  shell._gm = {
    context: {
      assistant: { natural_language_available: true },
    },
    manifest: null,
  };
  shell._dom = {
    gmInput: { value: 'What warning are you referring to?' },
    dungeonSelect: { value: '' },
    gmDryRun: { checked: false },
  };
  shell._setGmState = () => {};
  shell._setGmPendingMessage = () => {};
  shell._clearGmPendingMessage = () => {};
  shell._appendGmMessage = (kind, text) => messages.push({ kind, text });
  shell._parseGmMessage = (raw) => ({ kind: 'natural_language', utterance: raw });
  shell._sendGmRequest = async (intent) => requests.push(intent);

  const submission = shell._submitGmMessage();
  await Promise.resolve();
  assert.equal(requests.length, 0, 'the assistant must not inspect an ungrounded draft');
  assert.equal(
    messages.some(({ text }) => text === 'Load or create a dungeon before using the assistant.'),
    false,
    'a normal automatic load must not emit a false warning',
  );

  shell.draft = { draft_id: 'draft-after-load' };
  finishLoad();
  await submission;

  assert.deepEqual(requests, [{
    type: 'natural_language',
    utterance: 'What warning are you referring to?',
  }]);
  assert.equal(messages.length, 1);
  assert.equal(messages[0].kind, 'user');
  assert.equal(shell._dom.gmInput.value, '');

  messages.length = 0;
  requests.length = 0;
  shell._draftLoadPromise = null;
  shell.draft = {
    draft_id: null,
    dungeon_id: 'new-dungeon-6ee0555e',
    status: 'published',
  };
  shell.model = { dungeon_id: 'new-dungeon-6ee0555e' };
  shell._dom.gmInput.value = 'Add a northern entrance.';
  let draftStarts = 0;
  shell._ensureMutableDraft = async () => {
    draftStarts += 1;
    shell.draft = {
      draft_id: 'editable-from-published',
      dungeon_id: 'new-dungeon-6ee0555e',
      status: 'active',
    };
    return shell.draft;
  };

  await shell._submitGmMessage();
  assert.equal(draftStarts, 1);
  assert.equal(requests.length, 1);
  assert.equal(messages.some(({ text }) => (
    text === 'Load or create a dungeon before using the assistant.'
  )), false);

  messages.length = 0;
  requests.length = 0;
  shell._draftLoadPromise = null;
  shell.draft = null;
  shell.model = null;
  shell._dom.gmInput.value = 'Lets create a cottage in the woods district along a road';
  shell._dom.dungeonSelect.value = '';
  let newDraftStarts = 0;
  shell.newDungeon = async () => {
    newDraftStarts += 1;
    shell.draft = {
      draft_id: 'fresh-draft-from-create-intent',
      dungeon_id: 'new-dungeon-1',
      status: 'active',
    };
    return shell.draft;
  };

  await shell._submitGmMessage();
  assert.equal(newDraftStarts, 1);
  assert.equal(requests.length, 1);
  assert.equal(messages.some(({ text }) => (
    text === 'Load or create a dungeon before using the assistant.'
  )), false);

  const warningState = {
    draft_id: 'draft-after-load',
    revision: 7,
    completion_percent: 90,
    reviewable_warnings: {
      first: { accepted: false },
      second: { accepted: false },
    },
  };
  const decisions = [];
  const firstDecision = {};
  firstDecision.promise = new Promise((resolve) => {
    firstDecision.resolve = resolve;
  });
  const secondDecision = {};
  secondDecision.promise = new Promise((resolve) => {
    secondDecision.resolve = resolve;
  });
  shell.draft = {
    draft_id: 'draft-after-load',
    authoring_status: warningState,
  };
  shell._gm.context = { current_state: warningState };
  shell._warningQueue = [];
  shell._warningQueueActive = false;
  shell._warningNeedsRefresh = false;
  shell._pendingWarningIds = new Set();
  shell._busy = false;
  shell._dom = {};
  shell._setBusy = (busy) => { shell._busy = busy; };
  shell._renderGmContext = () => {};
  shell._setStatus = () => {};
  shell._showError = (error) => { throw error; };
  shell.container = { querySelector: () => ({ textContent: '' }) };
  shell._draftUrl = () => '/warning-decision';
  shell._postJson = (url, body) => {
    decisions.push({ url, body });
    return decisions.length === 1 ? firstDecision.promise : secondDecision.promise;
  };

  const acceptingFirst = shell._decideWarning('first', false, warningState);
  await Promise.resolve();
  await shell._decideWarning('second', false, warningState);

  const afterFirst = {
    ...warningState,
    completion_percent: 95,
    reviewable_warnings: {
      ...warningState.reviewable_warnings,
      first: { accepted: true },
    },
  };
  firstDecision.resolve({
    data: {
      saved: true,
      current_state: afterFirst,
      assistant_response: 'First warning accepted.',
    },
  });
  await Promise.resolve();
  await Promise.resolve();

  const afterSecond = {
    ...afterFirst,
    completion_percent: 100,
    reviewable_warnings: {
      ...afterFirst.reviewable_warnings,
      second: { accepted: true },
    },
  };
  secondDecision.resolve({
    data: {
      saved: true,
      current_state: afterSecond,
      assistant_response: 'Second warning accepted.',
    },
  });
  await acceptingFirst;
  await Promise.resolve();
  await Promise.resolve();

  assert.equal(decisions.length, 2);
  assert.deepEqual(decisions.map(({ body }) => body.warning_id), ['first', 'second']);
  assert.equal(shell._gm.context.current_state.completion_percent, 100);
  assert.equal(shell._warningQueue.length, 0);
  assert.equal(shell._pendingWarningIds.size, 0);
}

run().then(() => {
  console.log('Dungeon editor GM starts editable drafts, waits for loading, and saves warnings in background.');
}).catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
