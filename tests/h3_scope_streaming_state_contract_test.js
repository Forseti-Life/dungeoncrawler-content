/**
 * @file
 * Focused tests for FLOW 3 client H3 streaming scope state.
 *
 * Run with:
 *   node tests/h3_scope_streaming_state_contract_test.js
 */

const fs = require('fs');
const path = require('path');
const { pathToFileURL } = require('url');

let passed = 0;
let failed = 0;

function assert(condition, message) {
  if (condition) {
    passed += 1;
    console.log(`  ✓ ${message}`);
  } else {
    failed += 1;
    console.error(`  ✗ ${message}`);
  }
}

function extractMethod(source, anchor, name) {
  const start = source.indexOf(anchor);
  if (start < 0) {
    throw new Error(`Could not find method anchor: ${anchor}`);
  }
  let signatureDepth = 0;
  let signatureEnd = -1;
  for (let index = start; index < source.length; index += 1) {
    if (source[index] === '(') signatureDepth += 1;
    if (source[index] === ')') {
      signatureDepth -= 1;
      if (signatureDepth === 0) {
        signatureEnd = index;
        break;
      }
    }
  }
  const bodyStart = source.indexOf('{', signatureEnd + 1);
  let depth = 0;
  for (let index = bodyStart; index < source.length; index += 1) {
    if (source[index] === '{') depth += 1;
    if (source[index] === '}') {
      depth -= 1;
      if (depth === 0) {
        const header = source.slice(start, bodyStart).trim();
        const argsStart = header.indexOf('(');
        const argsEnd = header.lastIndexOf(')');
        const args = header.slice(argsStart + 1, argsEnd);
        const asyncPrefix = header.startsWith('async ') ? 'async ' : '';
        return `${asyncPrefix}function ${name}(${args}) ${source.slice(bodyStart, index + 1)}`;
      }
    }
  }
  throw new Error(`Could not find method end: ${anchor}`);
}

function makeStatusEl() {
  return { textContent: '', dataset: {} };
}

function makeShell(overrides = {}) {
  const chats = [];
  const emitted = [];
  const self = {
    _h3ScopeStatus: null,
    _h3ScopePollTimer: null,
    _h3LastRuntimeQuery: { character_id: 'c1' },
    _h3ScopeStatusKey: '',
    _nativeScopeRefreshPending: false,
    _h3ForceRefresh: false,
    mapVisualState: { id: 'old-map' },
    mapController: { id: 'old-controller', dispose() { this.disposed = true; } },
    container: { querySelector: (sel) => { if (sel !== '[data-status="map-resolution"]') return null; return self._statusEl; } },
    bus: { emit: (name, detail) => { emitted.push({ name, detail }); if (name === 'chat:system-message') chats.push({ role: detail?.kind, text: detail?.text }); } },
    _lastVisualStateJson: 'old',
    _chats: chats,
    _emitted: emitted,
    _statusEl: makeStatusEl(),
    _addChatMessage(role, text) { chats.push({ role, text }); },
    _promptUndefinedDistrict(scope) { this._prompted = scope; },
    _setNativeScopeRefreshPending(pending, message = '') {
      this._nativeScopeRefreshPending = pending;
      this._pendingMessage = message;
    },
    ...overrides,
  };
  return self;
}

function loadShellMethods(methods) {
  const source = fs.readFileSync(path.resolve(__dirname, '../js/v2/GameShell.js'), 'utf8');
  const parts = methods.map(([anchor, name]) => extractMethod(source, anchor, name));
  // eslint-disable-next-line no-new-func
  return new Function(`${parts.join('\n')}\nreturn { ${methods.map(([, name]) => name).join(', ')} };`)();
}

async function main() {
  const utils = await import(pathToFileURL(path.resolve(__dirname, '../js/v2/utils/h3-scope-status-utils.js')).href);

  console.log('classifyH3Scope');
  assert(utils.classifyH3Scope(null).status === 'ready', 'absent scope defaults to ready');
  assert(utils.classifyH3Scope({ status: 'ready' }).status === 'ready', 'explicit ready');
  const loading = utils.classifyH3Scope({ streaming_status: { 'r10:1': { status: 'loading', retryAfter: 2, message: 'Loading district' } } });
  assert(loading.status === 'loading' && loading.retryAfter === 2 && loading.retryable === true, 'streaming_status loading with retryAfter');
  assert(utils.classifyH3Scope({ streaming_status: { 'r10:2': { status: 'loading' } } }).retryAfter === null, 'missing server retryAfter is not invented');
  const chunkLoading = utils.classifyH3Scope({ chunk_status: { 'r11:1': { districts: [{ status: 'loading' }] } } });
  assert(chunkLoading.status === 'loading', 'chunk_status loading detected');
  assert(utils.classifyH3Scope({ streaming_status: { a: { status: 'failed', message: 'boom' } } }).status === 'failed', 'failed detected');
  const blocked = utils.classifyH3Scope({ h3_scope: { status: 'blocked', message: 'nope' } });
  assert(blocked.status === 'blocked' && blocked.message === 'nope', 'blocked envelope');
  const missing = utils.classifyH3Scope({ h3_scope: { status: 'missing', message: 'No canonical district package exists for this district.' } });
  assert(missing.status === 'missing' && missing.retryable === false, 'missing is not retryable');
  const priority = utils.classifyH3Scope({
    streaming_status: {
      a: { status: 'missing' },
      b: { status: 'loading' },
      c: { status: 'failed' },
    },
  });
  assert(priority.status === 'loading', 'loading takes priority over failed/missing');
  const failure = utils.classifyDistrictMoveFailure({
    success: false,
    code: 'district_loading',
    error: 'The destination district is loading. Try this move again shortly.',
    retryable: true,
    retryAfter: 2,
  });
  assert(failure && failure.status === 'loading' && failure.retryAfter === 2, 'district_loading mapped to loading');
  assert(utils.classifyDistrictMoveFailure({ code: 'district_blocked' }).status === 'blocked', 'district_blocked mapped to blocked');
  assert(utils.classifyDistrictMoveFailure({ code: 'district_missing' }).status === 'missing', 'district_missing mapped to missing');
  assert(utils.classifyDistrictMoveFailure({ code: 'something_else' }) === null, 'unknown move failure ignored');

  const shellA = loadShellMethods([
    ['_applyH3ScopeStatus(status) {', 'applyH3ScopeStatus'],
    ['_showH3ScopeStatus(status) {', 'showH3ScopeStatus'],
    ['_h3ScopeStatusText(status) {', 'h3ScopeStatusText'],
    ['_clearH3ScopePoll() {', 'clearH3ScopePoll'],
    ['_scheduleH3ScopePoll(delayMs = 2000) {', 'scheduleH3ScopePoll'],
    ['_isH3ScopeLoading() {', 'isH3ScopeLoading'],
    ['_h3ScopeWaitingMessage(status = null) {', 'h3ScopeWaitingMessage'],
  ]);

  console.log('_applyH3ScopeStatus');
  Object.keys(shellA).forEach((k) => { shellA['_' + k] = shellA[k]; });
  const bind = (shell) => Object.assign(shell, shellA);
  shellA._scheduleH3ScopePoll = function (delayMs) { this._scheduledPollMs = delayMs; };
  shellA._clearH3ScopePoll = function () { this._clearedPoll = true; };
  const loadingShell = bind(makeShell());
  loadingShell._applyH3ScopeStatus({ status: 'loading', message: 'Loading district', retryAfter: 3, source: 's', version: 4, job: 'j' });
  assert(loadingShell._h3ScopeStatus.status === 'loading', 'status stored');
  assert(loadingShell._isH3ScopeLoading() === true, 'loading predicate true');
  assert(loadingShell._scheduledPollMs === 3000, 'poll scheduled using retryAfter seconds');
  assert(loadingShell._chats.length === 1 && loadingShell._chats[0].role === 'info', 'loading posts info chat with waiting explanation');
  assert(loadingShell._statusEl.textContent.length > 0 && loadingShell._statusEl.dataset.statusState === 'loading', 'visible loading status text');

  const failedShell = bind(makeShell());
  failedShell._applyH3ScopeStatus({ status: 'failed', message: 'District failed' });
  assert(failedShell._statusEl.dataset.statusState === 'failed', 'failed status shown visibly');
  assert(failedShell._chats[0].role === 'error' && !failedShell._prompted, 'failed posts error without generation prompt');
  assert(failedShell._clearedPoll === true, 'failed clears poll');

  const blockedShell = bind(makeShell());
  blockedShell._applyH3ScopeStatus({ status: 'blocked', message: 'District blocked' });
  assert(blockedShell._chats[0].role === 'error' && !blockedShell._prompted, 'blocked posts error without prompt');

  const missingShell = bind(makeShell());
  missingShell._applyH3ScopeStatus({ status: 'missing', message: 'No canonical district package exists for this district.' });
  assert(missingShell._prompted && missingShell._prompted.status === 'missing', 'missing prompts district generation');
  assert(missingShell._chats.length === 0, 'missing prompt does not post error chat');

  const readyShell = bind(makeShell());
  readyShell._applyH3ScopeStatus({ status: 'loading' });
  readyShell._applyH3ScopeStatus({ status: 'ready' });
  assert((readyShell._h3ScopeStatus?.status || 'ready') === 'ready' && readyShell._clearedPoll === true && readyShell._h3ScopeStatusKey === '', 'ready clears loading state and poll');
  assert(readyShell._statusEl.dataset.statusState === '', 'ready resets status marker');

  console.log('applyRuntimeStateBundle scope mapping');
  {
    const applyMethods = loadShellMethods([
      ['applyRuntimeStateBundle(bundle = {}) {', 'applyRuntimeStateBundle'],
    ]);
    const makeApplyShell = () => {
      const applied = [];
      const self = makeShell({
        applyRuntimeStateBundle: applyMethods.applyRuntimeStateBundle,
        _applyH3ScopeStatus(status) { applied.push(status); },
        _h3ScopeStatus: null,
        _h3ScopeStatusKey: '',
        _renderH3ScopeStrip() {},
        _updateH3ScopeDiagnostics() {},
        _showH3ScopeStatus() {},
        _clearH3ScopePoll() {},
        _stopH3RetryCountdown() {},
        _syncActiveRoomAuthorityFromRuntimePayload() {},
        _emitInitialRoomState() {},
        _syncActiveRoomEntities() {},
        _syncGameplayMapScene() {},
        _loadChatHistory() {},
        _loadRoomView() {},
        _addChatMessage() {},
        _h3Applied: applied,
      });
      return self;
    };
    const bundleFor = (streamingStatus, extraScope = {}) => ({
      success: true,
      map_visual_state: {
        map_meta: {
          h3_scope: {
            district_r10: 'r10-a',
            h3_chunk_res11: 'chunk-1',
            streaming_status: streamingStatus,
            ...extraScope,
          },
        },
      },
    });

    const loadingShell = makeApplyShell();
    loadingShell.applyRuntimeStateBundle(bundleFor({
      'r10-b': { status: 'loading', h3_r10: 'r10-b', source_id: 'src-2', stage: 'copying', stages: [{ stage: 'copying', state: 'current' }], canonical_package_action: 'loading_existing_canonical', realized_room_count: 4, realized_cell_count: 11 },
      'r10-c': { status: 'queued', h3_r10: 'r10-c' },
    }));
    const loadingStatus = loadingShell._h3Applied[0];
    assert(loadingStatus && loadingStatus.status === 'loading', 'bundle streaming status applied');
    assert(loadingStatus.retryAfter === null && loadingStatus.retryable === null, 'absent retryAfter/retryable stay null instead of invented');
    assert(loadingStatus.vertical === false && loadingStatus.is_vertical === undefined, 'vertical is not inferred when server omits explicit flag');
    assert(loadingStatus.stage === 'copying' && loadingStatus.stages.length === 1 && loadingStatus.canonical_package_action === 'loading_existing_canonical', 'stage/stages/canonical action passed through');
    const loadingDistrict = loadingStatus.districtStates.find((entry) => entry.district === 'r10-b');
    assert(loadingDistrict.realized_rooms === 4 && loadingDistrict.realized_cells === 11 && loadingDistrict.stage === 'copying', 'realized count aliases and stage retained per district');
    assert(loadingStatus.districtStates.find((entry) => entry.district === 'r10-c').retryable === null, 'per-district retryable stays null when not supplied');

    const failedShell = makeApplyShell();
    failedShell.applyRuntimeStateBundle(bundleFor({ 'r10-b': { status: 'loading' }, 'r10-c': { status: 'failed', h3_r10: 'r10-c' } }));
    assert(failedShell._h3Applied[0].status === 'loading', 'loading remains the active scope status while other districts are failed');

    const readyShell = makeApplyShell();
    readyShell.applyRuntimeStateBundle(bundleFor({ 'r10-d': { status: 'not_applicable', h3_r10: 'r10-d', vertical: true, is_vertical: true } }));
    assert(readyShell._h3Applied.length === 0, 'all not_applicable is treated as ready scope');

    const missingNeighbor = makeApplyShell();
    missingNeighbor.applyRuntimeStateBundle(bundleFor({ 'r10-b': { status: 'missing', h3_r10: 'r10-b', generation_required: true } }));
    assert(missingNeighbor._h3Applied.length === 0 && !missingNeighbor._nativeScopeRefreshPending, 'unapproved missing neighbor does not freeze current map');
  }

  console.log('GameShell source contracts');
  const source = fs.readFileSync(path.resolve(__dirname, '../js/v2/GameShell.js'), 'utf8');
  const bindKeydown = extractMethod(source, "_bindMapControls() {", 'bindMapControls');
  assert(!/cannot move here|outside every district/i.test(bindKeydown), 'no absent-hex outside-every-district inference in keydown handling');
  assert(!/promptUndefinedDistrict/.test(bindKeydown), 'keydown never prompts simply because hex is absent');
  assert(/_movePlayerToHex\(q, r, hex\?\.roomHexData \?\? null\)/.test(bindKeydown), 'keydown always submits H3 move');
  const moveHex = extractMethod(source, '_movePlayerToHex(q, r, roomHex = null) {', 'movePlayerToHex');
  assert(/_isH3ScopeLoading\?\.\(\)/.test(moveHex), 'move path pauses while scope is loading');
  const promptFn = source.slice(source.indexOf('_promptUndefinedDistrict('), source.indexOf('_promptUndefinedDistrict(') + 900);
  assert(/scope\?\.status !== 'missing'/.test(promptFn), 'generation prompt is restricted to missing');
  const applyBundle = extractMethod(source, 'applyRuntimeStateBundle(bundle = {}) {', 'applyRuntimeStateBundle');
  assert(applyBundle.includes('_applyH3ScopeStatus'), 'streaming status applied from runtime bundle');
  assert(/return;\s*$/m.test(applyBundle), 'non-ready bundle returns without replacing mapVisualState');
  const syncScene = extractMethod(source, 'async _syncGameplayMapScene() {', 'syncGameplayMapScene');
  assert(syncScene.includes('commitSceneSwap') && syncScene.includes('stagedCanvas'), 'scene swap is staged and committed atomically');
  assert(syncScene.includes("type: 'scope-swap'") && syncScene.includes("'map:h3-stage-event'"), 'committed scope swaps produce bus-driven stage events');
  assert(!/_disposeMapController\(\);[\s\S]{0,60}init/.test(syncScene.split('commitSceneSwap')[0]), 'previous controller not disposed before new init succeeds');

  console.log('HexCanvas stale chunk unload');
  const canvasSource = fs.readFileSync(path.resolve(__dirname, '../js/v2/canvas/HexCanvas.js'), 'utf8');
  const canvasMethods = new Function(`${extractMethod(canvasSource, '_unloadStaleChunks() {', 'unloadStaleChunks')}\nreturn { unloadStaleChunks };`)();
  const destroyed = [];
  const makeHex = (chunk) => ({
    roomHexData: chunk ? { h3_chunk_res11: chunk } : {},
    destroy(opts) { destroyed.push({ chunk, opts }); },
  });
  const activeHex = makeHex('chunk-active');
  const staleHex = makeHex('chunk-stale');
  const unchunkedHex = makeHex(null);
  const fadeChildren = [staleHex, unchunkedHex];
  const canvas = {
    ...canvasMethods,
    currentMapVisualState: { map_meta: { h3_scope: { h3_chunk_res11: 'chunk-active' } } },
    hexContainer: { children: [activeHex] },
    _fadeOutContainer: {
      children: fadeChildren,
      removeChild(hex) { const i = fadeChildren.indexOf(hex); if (i >= 0) fadeChildren.splice(i, 1); },
    },
    _hexFades: new Set(),
    _cancelHexFade() {},
    _stopHexFades() {},
  };
  canvas.unloadStaleChunks();
  assert(destroyed.length === 1 && destroyed[0].chunk === 'chunk-stale', 'only stale-chunk faded hexes are destroyed');
  assert(fadeChildren.length === 1 && fadeChildren[0] === unchunkedHex, 'hexes without chunk metadata are kept');
  assert(staleHex.roomHexData.h3_chunk_res11 === 'chunk-stale', 'renderer unload does not mutate roomHexData');

  console.log('Entry version + PHP untouched');
  const entry = fs.readFileSync(path.resolve(__dirname, '../js/hexmap-v2.js'), 'utf8');
  assert(entry.includes('GameShell.js?v=20261227-district-approval-1') && entry.includes("HEXMAP_V2_ENTRY_VERSION = '20261227-district-approval-1'"), 'entry query cache bumped');

  console.log(`\n${passed} passed, ${failed} failed`);
  process.exit(failed > 0 ? 1 : 0);
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
