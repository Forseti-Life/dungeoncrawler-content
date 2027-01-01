/**
 * @file
 * Focused tests for client-only H3 streaming UX:
 *  - status utils (states, preparing, plain dependency text, R10 distance, eviction rule)
 *  - GameShell strip/status/diagnostics/countdown/controls
 *  - HexCanvas render stats, post-swap eviction and overlay visibility
 *
 * Run with:
 *   node tests/h3_scope_streaming_ux_test.js
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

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
  if (start < 0) throw new Error(`Could not find method anchor: ${anchor}`);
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

function loadUtils() {
  const source = fs.readFileSync(
    path.resolve(__dirname, '../js/v2/utils/h3-scope-status-utils.js'),
    'utf8',
  );
  const sandbox = { window: {}, globalThis: {} };
  sandbox.window = sandbox;
  sandbox.globalThis = sandbox;
  const runnable = source.replace(/export\s+(const|function)/g, '$1');
  const anchor = runnable.indexOf('function classifyH3Scope');
  vm.createContext(sandbox);
  if (anchor >= 0) {
    const helpers = runnable.slice(0, anchor);
    const helperExports = ['H3_DISTRICT_STAGES', 'h3CanonicalActionLabel', 'h3StageProgressSummary', 'h3JourneyTuple', '_normalizeStages', '_normalizeEnvelope']
      .filter((name) => new RegExp(`(?:const|function)\\s+${name}\\b`).test(helpers))
      .map((name) => `Object.defineProperty(globalThis, '${name}', { value: ${name}, configurable: true, writable: true });`)
      .join('\n');
    vm.runInContext(`${helpers}\n${helperExports}`, sandbox);
    const rest = runnable.slice(anchor).replace(/^export\s*/gm, '');
    vm.runInContext(rest.replace(/\bexport\s+/g, ''), sandbox);
  } else {
    vm.runInContext(runnable, sandbox);
  }
  return sandbox.ForsetiH3ScopeStatusUtils;
}

function makeElement(tag = 'div') {
  return {
    tagName: tag.toUpperCase(),
    children: [],
    dataset: {},
    attributes: {},
    listeners: {},
    hidden: false,
    textContent: '',
    title: '',
    className: '',
    setAttribute(name, value) { this.attributes[name] = String(value); },
    addEventListener(name, fn) {
      this.listeners[name] = this.listeners[name] || [];
      this.listeners[name].push(fn);
    },
    removeEventListener(name, fn) {
      this.listeners[name] = (this.listeners[name] || []).filter((entry) => entry !== fn);
    },
    click() { (this.listeners.click || []).forEach((fn) => fn({ target: this })); },
    appendChild(child) { this.children.push(child); child.parent = this; return child; },
    querySelector(selector) { return this._query?.[selector] || null; },
  };
}

function makeStripDom() {
  const ids = {};
  const strip = makeElement('div');
  const parts = {
    '[data-h3-strip-summary]': makeElement('p'),
    '[data-h3-strip-progress]': makeElement('span'),
    '[data-h3-strip-list]': makeElement('div'),
    '[data-h3-strip-retry]': makeElement('button'),
    '[data-h3-strip-cancel]': makeElement('button'),
    '[data-h3-strip-dependency]': makeElement('p'),
    '[data-h3-strip-countdown]': makeElement('span'),
    '[data-h3-strip-diagnostics-toggle]': makeElement('button'),
  };
  strip._query = parts;
  ids['map-h3-nearby-status'] = strip;
  const panel = makeElement('div');
  panel.hidden = true;
  panel._query = {};
  ['r10', 'chunk', 'source', 'version', 'job', 'render', 'render-counts', 'evicted', 'journey'].forEach((key) => {
    panel._query[`[data-h3-diag="${key}"]`] = makeElement('code');
  });
  panel._query['[data-h3-events]'] = makeElement('ol');
  panel._query['[data-h3-journey-gap]'] = makeElement('p');
  ids['map-h3-diagnostics'] = panel;
  return { ids, strip, panel, parts };
}

async function main() {
  const utils = loadUtils();
  console.log('\n=== H3 streaming UX utils ===');

  assert(['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing', 'ready', 'blocked', 'failed', 'not_applicable'].every((s) => utils.H3_SCOPE_STATUSES.includes(s)),
  'all requested server district stages covered');
  assert(['discover', 'queued', 'loading', 'copying', 'indexed', 'connectorizing'].every(utils.isH3PreparingStatus)
    && !utils.isH3PreparingStatus('ready') && !utils.isH3PreparingStatus('failed'),
  'all preparation stages remain pending');
  assert(/server/i.test(utils.explainH3ScopeDependency('loading')) && /server/i.test(utils.explainH3ScopeDependency('failed')),
  'dependency explanation is plain and names the server');
  assert(utils.h3ScopeStatusLabel('not_applicable') === 'N/A', 'vertical not_applicable labelled N/A');
  assert(utils.h3R10Distance('a', 'a', () => 9) === 0, 'R10 distance zero for same district');
  assert(utils.h3R10Distance('a', 'b', () => 4) === 4, 'R10 distance delegates to injected distanceFn');
  assert(utils.h3R10Distance('a', 'b', null) === null, 'R10 distance unknown without distanceFn');
  assert(utils.shouldEvictH3District('far', ['center'], () => 2) === true, 'beyond R10+1 evicted');
  assert(utils.shouldEvictH3District('near', ['center'], () => 1) === false, 'within R10+1 retained');
  assert(utils.shouldEvictH3District('center', ['center'], () => 99) === false, 'active district never evicted');
  assert(utils.shouldEvictH3District('far', ['center'], null) === false, 'no distanceFn => never evict');
  assert(utils.shouldEvictH3District('far', ['center'], () => 2.5, 2) === true, 'explicit margin honored');

  {
    const detailed = utils.classifyH3ScopeDetailed([{
      map_meta: {
        h3_scope: {
          streaming_status: {
            'r10-a': { status: 'ready', source_id: 'src-1', source_version_id: 'v3', job_key: 'job-1' },
            'r10-b': { status: 'loading', retry_after: 3 },
            'r10-c': { status: 'missing' },
            'r10-d': { status: 'not_applicable', is_vertical: true },
            'r10-e': { status: 'failed', message: 'boom' },
            'r10-f': { status: 'connectorizing', retryAfter: 4 },
          },
        },
      },
    }]);
    assert(detailed.status === 'connectorizing' && detailed.retryAfter === 4, 'active stage status and supplied retry interval retained');
    assert(detailed.districtStates.length === 6, 'all district stages collected');
    const byId = Object.fromEntries(detailed.districtStates.map((entry) => [entry.district, entry]));
    assert(byId['r10-a'].source === 'src-1' && byId['r10-a'].version === 'v3' && byId['r10-a'].job === 'job-1', 'diagnostics fields extracted from scope envelope');
    assert(byId['r10-f'].status === 'connectorizing' && byId['r10-f'].retryAfter === 4, 'new stage and retry data retained per R10');
    assert(byId['r10-d'].status === 'not_applicable' && byId['r10-d'].vertical === true, 'vertical N/A preserved as not_applicable');
    assert(utils.classifyH3Scope(['not_applicable']).status === 'not_applicable', 'string not_applicable classified');
    assert(utils.classifyDistrictMoveFailure({ code: 'district_queued', district: { h3_r10: 'r10-b' } }).status === 'queued', 'district_queued move failure normalized');
    assert(utils.classifyDistrictMoveFailure({ code: 'district_generating', district: { h3_r10: 'r10-g' } }).status === 'loading', 'district_generating move failure normalized as loading');
    const verticalFailure = utils.classifyDistrictMoveFailure({ code: 'district_not_applicable_vertical', vertical: true, district: { h3_r10: 'r10-d', status: 'not_applicable', stages: [{ stage: 'ready', state: 'pending' }] } });
    assert(verticalFailure.status === 'not_applicable' && verticalFailure.vertical === true && verticalFailure.is_vertical === true && verticalFailure.stages.length === 1, 'explicit vertical failure propagates vertical flag and stages');
    const plainNaFailure = utils.classifyDistrictMoveFailure({ code: 'district_not_applicable', district: { h3_r10: 'r10-e' } });
    assert(plainNaFailure.status === 'not_applicable' && !plainNaFailure.vertical && !plainNaFailure.is_vertical, 'vertical flag is not inferred for plain not-applicable failure');
    const labelCases = {
      generating: utils.h3CanonicalActionLabel({ status: 'queued', raw: { canonical_package_action: 'generating_canonical', source_mode: 'generated' } }),
      loading: utils.h3CanonicalActionLabel({ status: 'loading', raw: { canonical_package_action: 'loading_existing_canonical', source_mode: 'canonical_existing' } }),
      authoredReady: utils.h3CanonicalActionLabel({ status: 'ready', raw: { canonical_package_action: 'loading_existing_canonical', source_mode: 'authored_storyline' } }),
      missing: utils.h3CanonicalActionLabel({ status: 'queued', raw: {} }),
    };
    assert(labelCases.generating.explicit === true && labelCases.generating.label === 'Generating canonical district', 'explicit generating label from canonical_package_action');
    assert(labelCases.loading.explicit === true && /Loading existing canonical/.test(labelCases.loading.label), 'explicit loading label from canonical_package_action');
    assert(labelCases.authoredReady.explicit === true && /ready \(existing canonical package\)/.test(labelCases.authoredReady.label), 'explicit ready-existing label from canonical_package_action');
    assert(labelCases.missing.explicit === false && labelCases.missing.gap === 'canonical_package_action', 'missing canonical action reported as contract gap, not inferred');
    assert(utils.h3CanonicalActionLabel({ status: 'missing', canonical_package_action: 'generation_required' }).label === 'Waiting for generation approval', 'diagnostics report approval rather than loading');
    const stageSummary = utils.h3StageProgressSummary({ status: 'loading', raw: { stage: 'copying', stages: [{ stage: 'discover', state: 'completed' }, { stage: 'queued', state: 'completed' }, { stage: 'copying', state: 'current' }, { stage: 'indexed', state: 'pending' }] } });
    assert(stageSummary.gap === false && stageSummary.current === 'copying' && stageSummary.text.includes('Stage: copying (3/4)') && stageSummary.text.includes('copying: current'), 'stage summary reports current stage and completed count');
    assert(utils.h3StageProgressSummary({ status: 'ready', raw: {} }).gap === true, 'missing stage list reported as contract gap');
    assert(utils.h3JourneyTuple({ name: 'N', provenance: 'P', stage: 'S', realizedRooms: 1, realizedCells: 2, renderedRooms: 3, renderedCells: 4, retry: 'R', event: 'E' }) === 'N · P · S · 1 · 2 · 3 · 4 · R · E', 'journey tuple is exactly nine fields');
  }

  console.log('\n=== District generation approval ===');
  const approvalSource = fs.readFileSync(path.resolve(__dirname, '../js/v2/GameShell.js'), 'utf8');
  const prompt = new Function(`${extractMethod(approvalSource, '_promptUndefinedDistrict(scope = null) {', 'prompt')} return prompt;`)();
  const events = [];
  const statuses = [];
  const requests = [];
  const previousFetch = global.fetch;
  global.fetch = async (url, options) => {
    requests.push({ url, options });
    return { ok: true, json: async () => ({ success: true, district: { status: 'loading', h3_r10: 'r10', retryAfter: 2 } }) };
  };
  const approvalShell = { bus: { emit: (name, value) => events.push({ name, value }) }, resolveCampaignId: () => 7,
    _applyH3ScopeStatus: (value) => statuses.push(value),
    _districtDirectionLabel: () => 'N' };
  const missing = { status: 'missing', actorId: 'actor-1', targetH3: 'target', district: { generation_required: true, q: 0, r: -1, provisional_cost: { label: 'Cost is not yet available' } } };
  prompt.call(approvalShell, { ...missing, district: { generation_required: false } });
  assert(events.length === 0, 'no approval prompt without generation requirement');
  prompt.call(approvalShell, { ...missing, status: 'not_applicable' });
  assert(events.length === 0, 'vertical N/A never prompts');
  prompt.call(approvalShell, { ...missing, district: { generation_required: true, generation_available: false } });
  assert(events.length === 0, 'unsupported generation never prompts');
  prompt.call(approvalShell, missing);
  assert(events[0].value.choices.map((choice) => choice.label).join(',') === 'Generate N,Cancel', 'prompt offers directional Generate and Cancel');
  await events[0].value.onChoice('cancel');
  assert(requests.length === 0, 'cancel never queues generation');
  prompt.call(approvalShell, missing);
  await events[1].value.onChoice('generate');
  assert(requests.length === 1 && requests[0].url.endsWith('/entity/actor-1/district/generate')
    && JSON.parse(requests[0].options.body).acknowledge === true, 'Generate posts explicit acknowledgment');
  assert(statuses[0]?.status === 'loading' && statuses[0]?.district?.h3_r10 === 'r10', 'generation displays waiting diagnostics');
  global.fetch = previousFetch;

  console.log('\n=== GameShell streaming strip ===');

  const shellSource = fs.readFileSync(path.resolve(__dirname, '../js/v2/GameShell.js'), 'utf8');
  assert(
    shellSource.includes('this._actorMovesPending?.has?.(actorId)')
      && shellSource.includes('applyAuthoritativeMovementDelta(delta = {})'),
    'incoming movement delta does not rewind an actor whose client path is still animating'
  );
  assert(
    shellSource.includes('if (actorRef === selectedActorRef)')
      && shellSource.includes('selectedActorRef = String('),
    'coordinator snapshots do not overwrite the selected client actor placement'
  );
  assert(
    !shellSource.includes('Planning movement with the server…')
      && !shellSource.includes('hexmap-canvas-wrapper--planning-move'),
    'client-authoritative movement has no planning spinner or server-wait overlay'
  );
  const fetchBridgeSource = fs.readFileSync(
    path.resolve(__dirname, '../js/v2/shell/GameShellFetchBridge.js'),
    'utf8',
  );
  assert(fetchBridgeSource.includes("shell.activeGameShellTab === 'view'"),
    'five-second room-view retry runs only while the view tab is active');
  const hexCanvasSource = fs.readFileSync(
    path.resolve(__dirname, '../js/v2/canvas/HexCanvas.js'),
    'utf8',
  );
  assert(hexCanvasSource.includes('lineColor: 0x64748b,\n      lineAlpha: 0.85'),
    'undiscovered full-scope H14 hexes retain a visible uniform outline');
  assert(hexCanvasSource.includes('this._renderedTacticalCells.set(positionKey, roomHex)'),
    'all full-scope H14 hexes are indexed for cross-district LOS');
  assert(hexCanvasSource.includes('getTacticalRoomHex(q, r)')
    && hexCanvasSource.includes('full_district === true')
    && hexCanvasSource.includes('layer.visible = false'),
    'full-ring tactical view uses H14 LOS cells and hides district seam outlines');
  assert(shellSource.includes("canvas?.currentMapVisualState?.map_meta?.h3_scope?.full_district === true")
    && shellSource.includes('Math.abs(elevation - previousElevation) > 10'),
    'cross-district LOS uses the unified H14 graph and elevation blockers');
  assert(hexCanvasSource.includes('interactivePassiveScope'),
    'adjacent H14 cells retain exploration interaction');
  assert(shellSource.includes("(hex?.is_visible !== false || roomHex?.h3_scope_passive === true)"),
    'server-authoritative passive scope cells can be movement targets despite fog');
  assert(shellSource.includes('renderedHex?.hexData?.q ?? stepData?.q')
    && shellSource.includes('renderedHex?.hexData?.q ?? finalData?.q'),
    'cross-district movement animation uses rendered tactical coordinates, not room-local coordinates');
  assert(shellSource.includes('this.canvas?.tokens?.getRenderedPosition?.(player)')
    && shellSource.includes("this._actorMovesPending?.size > 0"),
    'active movement camera follow anchors to the rendered token instead of snapping to the logical H14');
  assert(shellSource.includes('resolveLosActorPosition')
    && shellSource.includes('actorLevelOnView: false')
    && shellSource.includes('resolveLosActorPosition,'),
    'off-level shared token projection is separated from the LOS origin resolver');
  assert(shellSource.includes('this.canvas?.tokens?.animatePath')
    && shellSource.includes('optimistic-path-segment-complete'),
    'same-level movement submits one continuous renderer path segment');
  assert(shellSource.includes('  _applyViewedLevel() {')
    && shellSource.includes('return this._applyCachedViewedLevel(merged);')
    && !shellSource.slice(
      shellSource.indexOf('  _applyViewedLevel() {'),
      shellSource.indexOf('  _applyCachedViewedLevel(merged) {'),
    ).includes('applyRuntimeStateBundle(merged)'),
    'view-only level switches replace the scene without rebuilding actor entities or tokens');
  const cachedViewStart = shellSource.indexOf('  _applyCachedViewedLevel(merged) {');
  const cachedViewEnd = shellSource.indexOf('  _resolveSharedVerticalH14s()', cachedViewStart);
  const cachedViewSource = shellSource.slice(cachedViewStart, cachedViewEnd);
  assert(cachedViewSource.includes('hexCanvas.setScene({')
    && !cachedViewSource.includes('setViewport')
    && !cachedViewSource.includes('room:entities-changed')
    && !cachedViewSource.includes('_syncGameplayMapScene'),
    'view-only scene swaps preserve the current camera, token layer, and actor runtime');
  assert(cachedViewSource.includes("this.bus?.emit?.('canvas:viewed-level-changed'"),
    'view-only scene swaps explicitly invalidate LOS for the new viewed level');
  assert(shellSource.includes('canvas.findHexByH3?.(actorH3)')
    && shellSource.includes('if (!hex && canvas.currentMapVisualState?.map_meta?.h3_scope?.full_district === true)'),
    'player focus anchors to the rendered actor H14 across view-level switches');
  assert(shellSource.includes("this.bus.on('canvas:grid-rendered'")
    && shellSource.includes('if (this._followPlayer) this._focusPlayer();'),
    'player focus is reapplied after the newly viewed grid finishes rendering');
  assert(shellSource.includes("this.bus.on('canvas:hex-contextmenu'")
    && shellSource.includes('this._showHexContextMenuForHex(Number(q), Number(r)'),
    'native right-click events open the gameplay hex action menu');
  const { HexCanvas: RuntimeHexCanvas } = await import('../js/v2/canvas/HexCanvas.js');
  const contextMenuEvents = [];
  const contextCanvas = new RuntimeHexCanvas(null, {
    emit: (name, payload) => contextMenuEvents.push({ name, payload }),
  });
  const canvasView = {
    contains: () => false,
    getBoundingClientRect: () => ({ left: 10, top: 20, width: 200, height: 100 }),
  };
  contextCanvas.app = {
    view: canvasView,
    renderer: { screen: { width: 400, height: 200 } },
  };
  contextCanvas.globalToAxial = (x, y) => ({ q: Math.round(x / 20), r: Math.round(y / 20) });
  let prevented = false;
  const handled = contextCanvas._handleContextMenuEvent({
    target: canvasView,
    clientX: 60,
    clientY: 70,
    preventDefault: () => { prevented = true; },
  });
  assert(handled && prevented
    && contextMenuEvents[0]?.name === 'canvas:hex-contextmenu'
    && contextMenuEvents[0]?.payload?.q === 5
    && contextMenuEvents[0]?.payload?.r === 5,
  'native DOM contextmenu is converted to one pixel-accurate gameplay event');
  const { StatusPanel } = await import('../js/v2/panels/StatusPanel.js');
  const losStatus = Object.create(StatusPanel.prototype);
  losStatus._initialLoadPending = true;
  losStatus._initialCanonicalReady = false;
  losStatus._initialLosComplete = false;
  losStatus._losCalculationActive = false;
  losStatus._el = {
    losCalculating: { hidden: true, dataset: {} },
  };
  losStatus.showLosCalculation(false);
  assert(!losStatus._el.losCalculating.hidden,
  'initial campaign loading keeps the LOS graphic visible before the first calculation');
  assert(losStatus._el.losCalculating.dataset.mode === 'cover',
  'initial campaign loading selects the full-canvas black cover mode');
  losStatus.showLosCalculation(true);
  assert(!losStatus._el.losCalculating.hidden
    && losStatus._el.losCalculating.dataset.active === 'true'
    && losStatus._el.losCalculating.dataset.mode === 'cover',
  'LOS calculation activates the non-blocking canvas status');
  losStatus.showInitialLoadReady();
  losStatus.showLosCalculation(false);
  assert(losStatus._el.losCalculating.hidden
    && losStatus._el.losCalculating.dataset.active === 'false',
  'LOS calculation status clears when visibility work completes');
  losStatus.showLosCalculation(true);
  assert(losStatus._el.losCalculating.hidden
    && losStatus._el.losCalculating.dataset.active === 'false',
  'post-movement LOS recalculation keeps the graphic hidden');
  losStatus._initialLoadPending = true;
  losStatus._initialCanonicalReady = false;
  losStatus._initialLosComplete = false;
  losStatus._losCalculationActive = false;
  losStatus.showLosCalculation(false);
  losStatus.showInitialLoadReady();
  assert(losStatus._el.losCalculating.hidden,
  'the initial campaign graphic clears after canonical load and LOS readiness');
  const losTemplate = fs.readFileSync(path.resolve(__dirname, '../templates/hexmap-v2.html.twig'), 'utf8');
  const losCss = fs.readFileSync(path.resolve(__dirname, '../css/hexmap.css'), 'utf8');
  assert(losTemplate.includes('data-status="los-calculating"')
    && losTemplate.includes('data-mode="cover"')
    && losTemplate.includes('Loading campaign, hex logic, images, and line of sight')
    && losCss.includes('.hexmap-los-calculating[data-mode="cover"]')
    && losCss.includes('background: #000')
    && losCss.includes('../images/hexmap/los-calculating.gif'),
  'initial LOS status covers the map in black and uses the animated GIF');
  assert(shellSource.includes('_rejectInvalidWaypoint')
    && shellSource.includes("bus?.emit?.('map:invalid-waypoint'")
    && fs.readFileSync(path.resolve(__dirname, '../js/v2/canvas/HexCanvas.js'), 'utf8')
      .includes('showInvalidWaypoint(q, r)'),
  'invalid waypoints emit a dedicated event and draw a red X marker');
  const { HexFogOfWar } = await import('../js/v2/canvas/HexFogOfWar.js');
  const chunkedFog = new HexFogOfWar(
    {
      currentMapVisualState: {
        map_meta: { h3_scope: { full_district: true, level_id: 0, viewed_level_id: 0 } },
      },
    },
    { on: () => () => {}, emit() {} },
    () => true,
    () => null,
  );
  chunkedFog._refreshGeneration = 9;
  chunkedFog._resolveSightKeys = () => ({
    level_id: 0,
    sight_hex_keys: Array.from({ length: 513 }, (_, index) => `${index}:0`),
  });
  const chunkedVisible = await chunkedFog._computeVisibleSetAsync(
    { id: 'viewer' },
    { q: 0, r: 0 },
    { children: Array.from({ length: 513 }, (_, index) => ({
      hexData: { q: index, r: 0 },
    })) },
    9,
  );
  assert(chunkedVisible?.size === 21
    && chunkedVisible.has('20_0')
    && !chunkedVisible.has('21_0'),
  'full-district LOS yields between batches without blocking the campaign UI');
  chunkedFog._resolveSightKeys = () => ({ level_id: 0, sight_hex_keys: ['1:0'] });
  const sourceCoordinateVisible = await chunkedFog._computeVisibleSetAsync(
    { id: 'viewer' },
    { q: 0, r: 0 },
    { children: [{
      hexData: { q: 100, r: 20, h3_index_res14: 'rendered-h14' },
      roomHexData: { q: 1, r: 0, hex_id: 'rendered-h14' },
    }] },
    9,
  );
  assert(sourceCoordinateVisible?.has('100_20') === false,
  'client LOS uses rendered tactical coordinates instead of server source coordinates');
  chunkedFog._resolveSightKeys = () => ({ level_id: 0, sight_hex_keys: ['shared-h14'] });
  const sharedUpper = await chunkedFog._computeVisibleSetAsync(
    { id: 'viewer' },
    { q: 0, r: 0 },
    { children: [{ hexData: { q: 7, r: 3, h3_index_res14: 'shared-h14' } }] },
    9,
  );
  const sharedLower = await chunkedFog._computeVisibleSetAsync(
    { id: 'viewer' },
    { q: 0, r: 0 },
    { children: [{ hexData: { q: 7, r: 3, h3_index_res14: 'shared-h14' } }] },
    9,
  );
  assert(sharedUpper?.has('7_3') && sharedLower?.has('7_3'),
  'a shared H14 remains visible when the viewed level changes');
  assert(shellSource.includes('if (this._actorMovesPending?.size > 0)')
    && shellSource.includes('deferRefresh: Boolean('),
  'cross-level view swaps preserve the moving token and defer the final LOS pass');
  const { HexTokenRenderer } = await import('../js/v2/canvas/HexTokenRenderer.js');
  const tokenListeners = {};
  const movementTokenRenderer = new HexTokenRenderer({}, {
    on(name, callback) {
      tokenListeners[name] = callback;
      return () => {};
    },
  });
  let tokenClears = 0;
  let tokenRebuilds = 0;
  movementTokenRenderer._clearAll = () => { tokenClears += 1; };
  movementTokenRenderer._rebuildAll = () => { tokenRebuilds += 1; };
  movementTokenRenderer.init();
  tokenListeners['canvas:movement-active']({ active: true });
  tokenListeners['room:changed']({});
  tokenListeners['room:entities-changed']({ entities: [] });
  assert(tokenClears === 0 && tokenRebuilds === 0,
  'cached-level view swaps retain the actor token during path animation');
  tokenListeners['canvas:movement-active']({ active: false });
  tokenListeners['room:changed']({});
  assert(tokenClears === 1, 'a normal room transition still clears stale tokens');
  assert(shellSource.includes('const gridRendered = this._waitForCanvasGridRender()')
    && shellSource.includes('await gridRendered;'),
    'cross-level movement waits for the selected level grid before resolving its next H14');
  assert(shellSource.includes('this.mapController = controller;')
    && shellSource.includes('this._focusPlayer(this._pendingFocusH3 || \'\')')
    && shellSource.includes("this._pendingFocusH3 = '';"),
    'player focus runs after the replacement map controller becomes authoritative');
  assert(shellSource.includes('this._pendingFocusH3 = h3;')
    && shellSource.includes('this._focusPlayer(h3);'),
    'view-level switching retains the pre-switch actor H14 as the focus target');
  assert(shellSource.includes("console.info('[GameShell] H3 scope delivered'")
    && shellSource.includes("this.bus?.emit?.('map:h3-scope-delivery'"),
    'client logs origin, district, room, and H14 delivery totals');
  assert(shellSource.includes('this._reportH3ScopeDelivery?.(visualState);')
    && !shellSource.includes("roomHex?.h3_scope_passive && (this._targetPickSession || this.isLiveCombatEncounterActive())"),
    'initial delivery is logged and live combat does not reject passive H10 cells');
  assert(hexCanvasSource.includes("console.info('[HexCanvas] H3 tactical scope rendered'")
    && hexCanvasSource.includes('batchedHexCount'),
    'canvas logs individual and batched tactical H14 render totals');
  assert(shellSource.includes('.filter((envelope) => blockingEnvelope(envelope))'),
    'bundle readiness considers only blocking origin envelopes');
  assert(shellSource.includes("scope.full_district === true || scope.scope_mode === 'district_ring'"),
    'full district scope refresh no longer follows r11 chunk changes');
  assert(shellSource.includes("if (key && !merged.has(key)) merged.set(key, entry);"),
    'single district updates preserve prior ring rows');
  const shellMethodNames = [
    ['_isH3ScopePreparing() {', 'isH3ScopePreparing'],
    ['_h3ScopeStatusText(status) {', 'h3ScopeStatusText'],
    ['_startH3RetryCountdown(seconds = 2) {', 'startH3RetryCountdown'],
    ['_stopH3RetryCountdown({ keepText = false } = {}) {', 'stopH3RetryCountdown'],
    ['_renderH3ScopeStrip(status = null, districtStates = null) {', 'renderH3ScopeStrip'],
    ['_openH3ScopeInspect(district = null, status = null) {', 'openH3ScopeInspect'],
    ['_updateH3ScopeDiagnostics(status = null, scope = null) {', 'updateH3ScopeDiagnostics'],
    ['_bindH3ScopeStripControls() {', 'bindH3ScopeStripControls'],
    ['_promptMissingDistrictFromScope(normalized = null, districtRows = null) {', 'promptMissingDistrictFromScope'],
    ['_closestUngeneratedDistrict() {', 'closestUngeneratedDistrict'],
    ['_applyH3ScopeStatus(status) {', 'applyH3ScopeStatus'],
    ['_recordH3StageEvent(event = {}) {', 'recordH3StageEvent'],
    ['_renderH3JourneyProgress(scope = null) {', 'renderH3JourneyProgress'],
  ];
  const shellFactory = new Function(`
    const h3CanonicalActionLabel = (...args) => globalThis.ForsetiH3ScopeStatusUtils.h3CanonicalActionLabel(...args);
    const h3StageProgressSummary = (...args) => globalThis.ForsetiH3ScopeStatusUtils.h3StageProgressSummary(...args);
    const h3JourneyTuple = (...args) => globalThis.ForsetiH3ScopeStatusUtils.h3JourneyTuple(...args);
    ${shellMethodNames.map(([anchor, name]) => extractMethod(shellSource, anchor, name).replace(/\bdocument\./g, 'global.document.')).join('\n')}
    return { ${shellMethodNames.map(([, name]) => name).join(', ')} };
  `);

  const { ids, strip, panel, parts } = makeStripDom();
  const chat = [];
  const cleared = [];
  const polled = [];
  const retried = [];
  const fakeDocument = {
    getElementById: (id) => ids[id] || null,
    createElement: (tag) => makeElement(tag),
    querySelector: (selector) => (selector === '[data-h3-diag="r10"]' ? (panel._query[selector] || null) : null),
  };
  global.document = fakeDocument;
  global.__testDocument = fakeDocument;
  globalThis.ForsetiH3ScopeStatusUtils = loadUtils();
  global.setInterval = (fn) => { const id = { fn }; return id; };
  global.clearInterval = () => {};
  const shellMethods = shellFactory();
  const shell = {
    _h3ScopeStatus: { status: 'loading', message: 'chunk loading', retryAfter: 2 },
    _h3ScopeStatusKey: 'loading:r10-b',
    _h3VisitedR10s: new Set(),
    _h3ExpectedR10s: null,
    _nativeScopeDestroyed: false,
    _h3LastRuntimeQuery: { map_id: 'map-1' },
    _domUnsubs: [],
    mapVisualState: { map_meta: { h3_scope: { district_r10: 'r10-a', h3_chunk_res11: 'chunk-1', source_id: 'src-1', source_version_id: 'v3', job_key: 'job-1' } } },
    canvas: {
      getRenderStats: () => ({ districtCount: 2, hexCount: 19, chunkCount: 3, evictedCount: 1, renderedRoomCount: 4, renderedByDistrict: { 'r10-a': { roomCount: 2, cellCount: 7 } } }),
    },
    bus: { emit: (name, payload) => chat.push({ name, payload }) },
    _clearH3ScopePoll: () => cleared.push('poll'),
    _scheduleH3ScopePoll: (ms) => polled.push(ms),
    _promptUndefinedDistrict: (payload) => retried.push(payload),
    loadRuntimeStateBundle: async (query) => retried.push(query),
    _h3ScopeRetryTimer: null,
    _h3ScopePollTimer: null,
  };
  shellMethodNames.forEach(([, name]) => {
    const method = `_${name}`;
    shell[method] = shellMethods[name].bind(shell);
  });
  shell._showH3ScopeStatus = () => {};

  assert(shell._isH3ScopePreparing() === true, 'shell reports preparing while loading');
  shell._h3DistrictStates = [{
    status: 'missing',
    generation_required: true,
    q: 1,
    r: 0,
    raw: {
      status: 'missing',
      generation_required: true,
      target_h3: '8e2a134d4d9945f',
      q: 1,
      r: 0,
    },
  }];
  assert(
    shell._closestUngeneratedDistrict()?.targetH3 === '8e2a134d4d9945f',
    'ungenerated adjacent district is selectable when availability is omitted and target uses snake case',
  );

  const statusRows = [
    { district: 'r10-a', status: 'ready', raw: { name: 'North Keep', h3_r10: 'r10-a', status: 'ready', source_id: 'src-1', stage: 'ready', stages: [{ stage: 'discover', state: 'completed' }, { stage: 'queued', state: 'completed' }, { stage: 'copying', state: 'completed' }, { stage: 'indexed', state: 'completed' }, { stage: 'connectorizing', state: 'completed' }, { stage: 'ready', state: 'completed' }], canonical_source_kind: 'storyline-authored', generation_path: 'storyline_attachment', canonical_source_reason: 'Authored for this region', storyline_attachment_ids: ['attachment-7'], storyline_attachment_labels: ['North chapter'], realized_rooms: 2, realized_cells: 7, retryable: false, retryAfter: null } },
    { district: 'r10-b', status: 'loading', raw: { name: 'South Vale', h3_r10: 'r10-b', status: 'loading', source_id: 'src-2', canonical_source_kind: 'generation', generation_path: 'terrain-profile', canonical_source_reason: 'Generated by the canonical profile', realized_rooms: 3, realized_cells: 9, retryable: true, retryAfter: 2 } },
    { district: 'r10-d', status: 'not_applicable', raw: { h3_r10: 'r10-d', status: 'not_applicable', is_vertical: true } },
  ];
  shell._renderH3ScopeStrip({ status: 'loading', retryAfter: 2 }, statusRows);
  assert(strip.dataset.state === 'loading', 'strip reflects loading state');
  assert(parts['[data-h3-strip-summary]'].textContent.toLowerCase().includes('loading'), 'strip summary explains loading');
  assert(parts['[data-h3-strip-list]'].children.length === 3, 'one chip per district state');
  const rowText = (node) => `${node.textContent || ''} ${(node.children || []).map(rowText).join(' ')}`;
  const renderedRows = parts['[data-h3-strip-list]'].children;
  assert(rowText(renderedRows[2]).includes('N/A (vertical)'), 'N/A state uses explicit vertical provenance');
  assert(rowText(renderedRows[0]).includes('Storyline-authored canonical district')
    && rowText(renderedRows[0]).includes('attachment-7') && rowText(renderedRows[0]).includes('North chapter'),
  'storyline canonical owner and attachment provenance shown without changing owner identity');
  assert(rowText(renderedRows[0]).includes('Realized rooms/cells: 2 / 7')
    && rowText(renderedRows[0]).includes('Rendered rooms/cells: 2 / 7'), 'realized server counts separated from rendered counts');
  assert(rowText(renderedRows[1]).includes('Loading canonical district')
    && rowText(renderedRows[1]).includes('Generation path: terrain-profile'), 'loading stage and canonical generation path both displayed');
  assert(rowText(renderedRows[2]).includes('Server contract gap: missing name, source_id, canonical_source_kind'), 'missing per-R10 server fields reported explicitly');
  assert(rowText(renderedRows[0]).includes('Stage: ready (6/6): discover: completed · queued: completed · copying: completed · indexed: completed · connectorizing: completed · ready: completed'), 'explicit server stages summary rendered per row');
  const tupleNode = renderedRows[0].children.find((child) => child.attributes?.class === 'hexmap-h3-strip__details hexmap-h3-strip__tuple' || String(child.className || '').includes('__tuple'));
  assert(tupleNode && tupleNode.textContent.split(' · ').length === 9
    && tupleNode.textContent.startsWith('North Keep · Storyline-authored canonical district (explicit server action missing) · ready · 2 · 7 · 2 · 7 · not available · '), 'nine-tuple journey line rendered from server fields');
  const inspectButton = renderedRows[0].children.find((child) => child.attributes?.['data-h3-strip-inspect'] !== undefined);
  assert(inspectButton && inspectButton.textContent === 'Inspect', 'row renders an Inspect control');
  assert(renderedRows[0].children[0].children[0].attributes['aria-hidden'] === 'true'
    && rowText(renderedRows[0]).includes('Ready'), 'icon is decorative while the state remains accessible as text');
  shell._renderH3ScopeStrip({ status: 'queued' }, [
    { district: 'r10-c', status: 'queued', raw: { h3_r10: 'r10-c', status: 'queued', canonical_source_kind: 'generation', generation_path: 'canonical-profile', source_id: 'src-2' } },
    { district: 'r10-x', status: 'queued', raw: { h3_r10: 'r10-x', status: 'queued', canonical_package_action: 'generating_canonical', source_mode: 'generated' } },
    { district: 'r10-y', status: 'loading', raw: { h3_r10: 'r10-y', status: 'loading', canonical_action: 'load_existing_canonical', canonical_package_action: 'loading_existing_canonical', source_mode: 'canonical_existing' } },
    { district: 'r10-z', status: 'not_applicable', raw: { h3_r10: 'r10-z', status: 'not_applicable' } },
  ]);
  shell.launchCharacter = { instanceId: 'actor-1' };
  shell._renderH3ScopeStrip({ status: 'ready' }, [
    { district: 'r10-m', status: 'missing', raw: { h3_r10: 'r10-m', status: 'missing', generation_required: true, generation_available: true, targetH3: '8a2a134d4d9ffff' } },
    { district: 'r10-n', status: 'not_applicable', raw: { h3_r10: 'r10-n', status: 'not_applicable', is_vertical: true } },
  ]);
  const missingRows = parts['[data-h3-strip-list]'].children;
  const generateButton = missingRows[0].children.find((child) => child.attributes?.['data-h3-strip-generate']);
  assert(generateButton?.textContent === 'Generate…' && generateButton.disabled === false
    && generateButton.attributes['data-h3-strip-generate'] === '8a2a134d4d9ffff'
    && !missingRows[1].children.some((child) => child.attributes?.['data-h3-strip-generate']),
  'missing district has an explicit generation control using the r14 target; vertical N/A does not');
  generateButton.click();
  assert(retried.at(-1)?.actorId === 'actor-1' && retried.at(-1)?.targetH3 === '8a2a134d4d9ffff',
    'district control opens approval for the selected actor and r14 target');
  shell._renderH3ScopeStrip({ status: 'ready' }, [
    { district: 'r10-u', status: 'missing', raw: { h3_r10: 'r10-u', status: 'missing', generation_required: true, generation_available: false, targetH3: '8a2a134d4d9fffe' } },
    { district: 'r10-t', status: 'missing', raw: { h3_r10: 'r10-t', status: 'missing', generation_required: true, generation_available: true } },
  ]);
  const blockedRows = parts['[data-h3-strip-list]'].children;
  const blockedGenerate = blockedRows[0].children.find((child) => child.attributes?.['data-h3-strip-generate']);
  assert(blockedGenerate?.disabled === true
    && rowText(blockedRows[0]).includes('Generate unavailable')
    && rowText(blockedRows[0]).includes('level 0'),
  'unavailable generation renders a disabled control with a visible explanation');
  const noTargetGenerate = blockedRows[1].children.find((child) => child.attributes?.['data-h3-strip-generate']);
  assert(noTargetGenerate?.disabled === true
    && rowText(blockedRows[1]).includes('waiting on the server generation target'),
  'missing r14 target disables generation with a visible waiting explanation');
  shell._renderH3ScopeStrip({ status: 'queued' }, [
    { district: 'r10-c', status: 'queued', raw: { h3_r10: 'r10-c', status: 'queued', canonical_source_kind: 'generation', generation_path: 'canonical-profile', source_id: 'src-2' } },
    { district: 'r10-x', status: 'queued', raw: { h3_r10: 'r10-x', status: 'queued', canonical_package_action: 'generating_canonical', source_mode: 'generated' } },
    { district: 'r10-y', status: 'loading', raw: { h3_r10: 'r10-y', status: 'loading', canonical_action: 'load_existing_canonical', canonical_package_action: 'loading_existing_canonical', source_mode: 'canonical_existing' } },
    { district: 'r10-z', status: 'not_applicable', raw: { h3_r10: 'r10-z', status: 'not_applicable' } },
  ]);
  const queuedRows = parts['[data-h3-strip-list]'].children;
  assert(rowText(queuedRows[0]).includes('Generating canonical district'), 'generation provenance has explicit canonical-generation label');
  assert(rowText(queuedRows[1]).includes('Generating canonical district'), 'explicit canonical_package_action generating_canonical yields generating label');
  assert(rowText(queuedRows[2]).includes('Loading existing canonical district'), 'explicit canonical_package_action loading_existing_canonical yields loading-existing label');
  const naWithoutFlag = rowText(queuedRows[3]);
  assert(!naWithoutFlag.includes('N/A (vertical)') && naWithoutFlag.includes('Server contract gap'), 'vertical is not inferred when the server omits the explicit flag');
  panel.hidden = true;
  panel._query['[data-h3-diag="r10"]'].textContent = '';
  const inspectTarget = queuedRows[0].children.find((child) => child.attributes?.['data-h3-strip-inspect'] !== undefined);
  panel.hidden = true;
  panel._query['[data-h3-diag="r10"]'].textContent = '';
  shell._updateH3ScopeDiagnostics = (state) => { if (state?.districtStates) panel._query['[data-h3-diag="r10"]'].textContent = state.districtStates[0]?.district || ''; };
  inspectTarget.listeners.click[0]({ preventDefault() {}, stopPropagation() {} });
  shell._updateH3ScopeDiagnostics = shellMethods.updateH3ScopeDiagnostics.bind(shell);
  assert(panel.hidden === false && panel._query['[data-h3-diag="r10"]'].textContent === 'r10-c', 'row Inspect opens diagnostics for that district');
  assert(parts['[data-h3-strip-dependency]'].hidden === false
    && /server/i.test(parts['[data-h3-strip-dependency]'].textContent),
  'plain dependency explanation for disabled controls');
  assert(parts['[data-h3-strip-cancel]'].hidden === false && parts['[data-h3-strip-retry]'].hidden === true, 'counting hides retry, shows cancel');

  panel.hidden = false;
  shell._updateH3ScopeDiagnostics({ status: 'loading', source: 'src-1', version: 'v3', job: 'job-1', districtStates: [{ district: 'r10-a', status: 'ready' }] }, shell.mapVisualState.map_meta.h3_scope);
  assert(panel._query['[data-h3-diag="r10"]'].textContent === 'r10-a', 'diagnostics show R10');
  assert(panel._query['[data-h3-diag="source"]'].textContent === 'src-1', 'diagnostics show source');
  assert(panel._query['[data-h3-diag="job"]'].textContent === 'job-1', 'diagnostics show job');
  assert(panel._query['[data-h3-diag="render"]'].textContent === '2 districts / 19 cells / 3 chunks', 'diagnostics show render counts');
  assert(panel._query['[data-h3-diag="evicted"]'].textContent === '1 · R10 +1 ring threshold', 'diagnostics show +1 ring eviction threshold');
  const districtR10s = Array.from({ length: 9 }, (_, index) => `r10-${index + 1}`);
  shell._recordH3StageEvent({ type: 'scope-swap', fromR10: 'r10-0', toR10: 'r10-1', districtR10s, raw: { secret: true } });
  shell._recordH3StageEvent({ type: 'renderer-unload', cells: 4, chunks: ['chunk-old'], districts: ['r10-z'] });
  assert(panel._query['[data-h3-events]'].children.length === 2
    && rowText(panel._query['[data-h3-events]'].children[0]).includes('Renderer unload')
    && rowText(panel._query['[data-h3-events]'].children[1]).includes('Scope swap')
    && !panel._query['[data-h3-events]'].children.some((node) => rowText(node).includes('secret')), 'recent bus-driven events show scope swap and renderer unload without raw payloads');
  ['r10-2', 'r10-3', 'r10-4'].forEach((toR10) => shell._recordH3StageEvent({ type: 'scope-swap', fromR10: 'previous', toR10, districtR10s }));
  assert(panel._query['[data-h3-diag="journey"]'].textContent === 'Visited 4/9 R10 scopes this session'
    && parts['[data-h3-strip-progress]'].textContent === 'Visited 4/9 R10 scopes this session', 'nine-district journey progress counts unique committed visits');
  shell._h3ExpectedR10s = null;
  shell._renderH3JourneyProgress({});
  assert(panel._query['[data-h3-journey-gap]'].hidden === false
    && panel._query['[data-h3-journey-gap]'].textContent.includes('district_r10s'), 'missing visit denominator is reported as a server contract gap');

  shell._applyH3ScopeStatus({ status: 'queued', retryAfter: 1, h3_r10: 'r10-b' });
  assert(chat.some((entry) => entry.name === 'map:h3-scope-status' && entry.payload.status === 'queued'), 'status emitted to bus');
  assert(chat.some((entry) => entry.name === 'map:h3-stage-event' && entry.payload.type === 'district-stage' && !entry.payload.raw), 'district stage event emitted as selected fields rather than raw JSON');
  assert(polled.length === 1 && polled[0] === 1000, 'queued schedules poll with retry countdown');
  const countdown = parts['[data-h3-strip-countdown]'];
  assert(countdown.hidden === false && countdown.textContent === 'Retrying in 1s', 'retry countdown rendered');
  shell._stopH3RetryCountdown();
  shell._applyH3ScopeStatus({ status: 'discover', h3_r10: 'r10-x', retryable: true });
  assert(countdown.textContent.includes('server retryAfter missing'), 'client retry fallback is labeled when the server omits retryAfter');
  shell._stopH3RetryCountdown();

  shell._applyH3ScopeStatus({ status: 'failed', message: 'prep crashed', retryable: true });
  assert(parts['[data-h3-strip-retry]'].hidden === false, 'failed shows retry action');
  assert(parts['[data-h3-strip-dependency]'].textContent.includes('current map remains available'), 'failed explains the current map remains available');
  shell._applyH3ScopeStatus({
    status: 'failed',
    message: 'ring generation failed',
    retryable: true,
    h3_r10: 'r10-ring',
    blocking: false,
  });
  assert(shell._h3ScopeStatus === null
    && chat.at(-1)?.payload?.text?.includes('Nearby districts remain available'),
  'non-blocking ring failure does not pause the origin map');
  shell._applyH3ScopeStatus({
    status: 'loading',
    h3_r10: 'r10-ring',
    blocking: false,
    retryAfter: 2,
  });
  assert(shell._h3ScopeStatus === null, 'non-blocking ring loading does not become global scope readiness');

  shell._applyH3ScopeStatus({ status: 'missing', h3_r10: 'r10-c' });
  assert(retried.some((entry) => entry?.status === 'missing'), 'missing prompts generation (server-only path)');

  shell._applyH3ScopeStatus({ status: 'not_applicable', message: 'Vertical shaft' });
  assert(/vertical/i.test(parts['[data-h3-strip-summary]'].textContent), 'vertical N/A shown plainly');
  assert(parts['[data-h3-strip-dependency]'].hidden === true, 'vertical N/A explains no dependency wait');

  shell._applyH3ScopeStatus({ status: 'ready' });
  assert(shell._h3ScopeStatus === null && strip.dataset.state === 'ready', 'ready clears preparing state');
  assert(parts['[data-h3-strip-dependency]'].hidden === true, 'dependency text hidden when ready');

  shell._bindH3ScopeStripControls();
  panel.hidden = true;
  parts['[data-h3-strip-diagnostics-toggle]'].click();
  assert(panel.hidden === false && parts['[data-h3-strip-diagnostics-toggle]'].attributes['aria-expanded'] === 'true', 'diagnostics toggle opens panel');
  parts['[data-h3-strip-retry]'].click();
  await new Promise((resolve) => setImmediate(resolve));
  assert(retried.some((entry) => entry?.map_id === 'map-1'), 'retry action reloads runtime bundle');
  shell._h3ScopeStatus = { status: 'loading', retryAfter: 2 };
  parts['[data-h3-strip-cancel]'].click();
  assert(shell._h3ScopeStatusKey === '' && cleared.length >= 2, 'cancel clears poll and status key');
  shell._stopH3RetryCountdown();
  assert(countdown.hidden === true, 'countdown cleared by stop');
  shell._domUnsubs.forEach((fn) => fn());

  console.log('\n=== HexCanvas streaming renderer ===');

  global.PIXI = { Graphics: class { lineStyle() {} moveTo() {} lineTo() {} endFill() {} drawRoundedRect() {} }, Text: class { constructor(text) { this.text = text; } anchor = { set() {} } } };
  global.window = { ForsetiH3ScopeStatusUtils: utils };
  const canvasSource = fs.readFileSync(path.resolve(__dirname, '../js/v2/canvas/HexCanvas.js'), 'utf8');
  const HexCanvas = new Function(`
    const globalThis = window;
    ${canvasSource.replace('export class HexCanvas', 'class HexCanvas')}
    return HexCanvas;
  `)();
  const neighborhoodCanvas = Object.create(HexCanvas.prototype);
  neighborhoodCanvas._renderedHexByPosition = new Map();
  for (let q = -25; q <= 25; q += 1) {
    for (let r = -25; r <= 25; r += 1) {
      neighborhoodCanvas._renderedHexByPosition.set(`${q}:${r}`, { hexData: { q, r } });
    }
  }
  const neighborhood = neighborhoodCanvas.getRenderedHexesInRange(0, 0, 20);
  assert(
    neighborhood.length === 1261
      && neighborhood.every(({ hexData }) => (
        Math.max(
          Math.abs(hexData.q),
          Math.abs(hexData.r),
          Math.abs(hexData.q + hexData.r),
        ) <= 20
      )),
    '20-hex tactical lookup returns exactly the axial neighborhood from the coordinate index',
  );

  const makeHex = (district, chunk) => ({
    roomHexData: { h3_r10: district, h3_chunk_res11: chunk, room_id: `room-${district}` },
    parent: null,
    destroyed: false,
    destroy() { this.destroyed = true; },
  });
  const container = (children = []) => ({
    children: [...children],
    addChild(child) { this.children.push(child); child.parent = this; },
    removeChild(child) { this.children = this.children.filter((entry) => entry !== child); },
  });

  const evictionEvents = [];
  const canvas = Object.create(HexCanvas.prototype);
  const active = [makeHex('r10-a', 'chunk-1'), makeHex('r10-a', 'chunk-1'), makeHex('r10-b', 'chunk-2')];
  const leavingNear = makeHex('r10-b', 'chunk-2');
  const leavingFar = makeHex('r10-z', 'chunk-9');
  canvas.hexContainer = container(active);
  canvas._fadeOutContainer = container([leavingNear, leavingFar]);
  canvas.currentMapVisualState = { map_meta: { h3_scope: { district_r10: 'r10-a', h3_chunk_res11: 'chunk-1' } } };
  canvas._h3LeavingDistricts = new Map([['r10-b', [leavingNear]], ['r10-z', [leavingFar]]]);
  canvas._h3EvictedDistrictMemory = new Map();
  canvas._h3EvictedCount = 0;
  canvas._h3DistanceFn = (a, b) => {
    const dist = { 'r10-a': 0, 'r10-b': 1, 'r10-z': 6 };
    return Math.abs((dist[a] ?? 0) - (dist[b] ?? 0));
  };
  canvas._cancelHexFade = () => {};
  canvas.bus = { emit: (name, payload) => { if (name === 'map:h3-stage-event') evictionEvents.push(payload); } };

  const stats = canvas.getRenderStats();
  assert(stats.districtCount === 2 && stats.hexCount === 3 && stats.chunkCount === 2, 'render stats count districts/hexes/chunks');
  assert(stats.scopeR10 === 'r10-a' && stats.scopeChunk === 'chunk-1', 'render stats expose scope R10/chunk');
  assert(stats.renderedRoomCount === 2 && stats.renderedByDistrict['r10-a'].roomCount === 1
    && stats.renderedByDistrict['r10-a'].cellCount === 2, 'renderer exposes per-R10 room and cell counts');

  canvas._evictFarH3DistrictsAfterSwap();
  assert(leavingFar.destroyed === true && canvas._fadeOutContainer.children.includes(leavingNear), 'far district evicted, near district retained (R10+1)');
  assert(active.every((hex) => !hex.destroyed && hex.roomHexData.h3_r10), 'persistent/active hex data never deleted');
  const evictedIds = canvas.getRenderStats().evictedDistricts || [];
  assert(evictedIds.join(',') === 'r10-z' && canvas.getRenderStats().evictedCount >= 1, 'eviction count tracked for diagnostics');
  assert(evictionEvents.some((event) => event.reason === 'outside_plus_1_r14_scope' && event.districts.includes('r10-z')), 'far-district renderer unload reports the R10+1 eviction reason');

  const canvas2 = Object.create(HexCanvas.prototype);
  const hexB = makeHex('r10-z', 'chunk-9');
  canvas2.hexContainer = container([makeHex('r10-a', 'chunk-1')]);
  canvas2._fadeOutContainer = container([hexB]);
  canvas2.currentMapVisualState = canvas.currentMapVisualState;
  canvas2._h3LeavingDistricts = new Map([['r10-z', [hexB]]]);
  canvas2._h3EvictedDistrictMemory = new Map();
  canvas2._h3EvictedCount = 0;
  canvas2._h3DistanceFn = null;
  canvas2._cancelHexFade = () => {};
  canvas2._evictFarH3DistrictsAfterSwap();
  assert(hexB.destroyed === false, 'without distance function no district is evicted');

  const canvas3 = Object.create(HexCanvas.prototype);
  const layer = { children: [], removed: 0, addChild(child) { this.children.push(child); }, removeChildren() { const c = this.children; this.children = []; this.removed += 1; return c; } };
  canvas3._h3DistrictLayer = layer;
  canvas3.hexContainer = container([makeHex('r10-a', 'chunk-1')]);
  canvas3._drawHexPath = () => {};
  canvas3.axialToPixel = (q, r) => ({ x: q * 10, y: r * 10 });
  canvas3._h3ScopeStatus = { status: 'loading' };
  canvas3._syncH3DistrictOverlay();
  assert(layer.children.length === 0, 'district overlay hidden while scope is preparing');
  canvas3._h3ScopeStatus = null;
  canvas3._h3RenderedDistricts = new Map([['r10-a', [makeHex('r10-a', 'chunk-1')]]]);
  canvas3._syncH3DistrictOverlay();
  assert(layer.children.length > 0 && canvas3._h3DistrictStatusLabel('not_applicable') === 'N/A', 'district outlines drawn when ready with plain status labels');
  canvas3.currentMapVisualState = { map_meta: { h3_scope: { full_district: true } } };
  canvas3._syncH3DistrictOverlay();
  assert(layer.visible === false, 'full-ring tactical view has no district boundary line');
  canvas3._h3ScopeStatus = {
    status: 'ready',
    districtStates: [
      { district: 'r10-missing', status: 'missing', q: 1, r: 0 },
      { district: 'r10-loading', status: 'loading', q: 0, r: 1 },
    ],
  };
  canvas3._syncH3DistrictOverlay();
  assert(layer.visible === true && layer.children.length > 0,
    'full-ring tactical view shows missing and generating district markers without ready seams');

  const canvas4 = Object.create(HexCanvas.prototype);
  canvas4.objectContainer = { visible: true };
  canvas4.fxContainer = { visible: true };
  canvas4.uiContainer = { visible: true };
  canvas4.interactionContainer = { visible: true };
  canvas4.hexContainer = container([makeHex('r10-a', 'chunk-1')]);
  canvas4.hexContainer.visible = true;
  canvas4.nativeScopeRefreshPending = false;
  canvas4._h3DistrictLayer = layer;
  canvas4._syncH3DistrictOverlay = () => {};
  canvas4.setSceneRefreshPending(true);
  assert(canvas4.hexContainer.visible === true && canvas4.objectContainer.visible === true
    && canvas4.interactionContainer.visible === true, 'pending refresh keeps the current map and interactions visible');
  canvas4.setSceneRefreshPending(false);
  assert(canvas4.objectContainer.visible === true, 'overlays restored after swap');

  console.log(`\nPassed: ${passed}\nFailed: ${failed}`);
  process.exit(failed > 0 ? 1 : 0);
}

main().catch((error) => { console.error(error); process.exit(1); });
