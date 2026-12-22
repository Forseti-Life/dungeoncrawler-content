import assert from 'node:assert/strict';
import test from 'node:test';
import { DungeonEditorShell } from '../js/v2/editor/DungeonEditorShell.js';
import { HexCanvas } from '../js/v2/canvas/HexCanvas.js';
import { buildStorylinesByDistrict, districtHoverPosition, districtHoverRows, districtMapFit, projectDistrictGeometry } from '../js/district-world-map.js';

test('shared canvas draws and selects native geographic cell polygons', () => {
  const previous = globalThis.PIXI;
  const drawn = [];
  const emitted = [];
  class Graphics {
    beginFill() {}
    lineStyle() {}
    drawPolygon(points) { this.points = points; }
    endFill() {}
    addChild(child) { this.child = child; }
    on(name, callback) { this[name] = callback; }
  }
  globalThis.PIXI = { Graphics };
  try {
    const canvas = Object.create(HexCanvas.prototype);
    canvas.bus = { emit: (...args) => emitted.push(args) };
    canvas.config = { hexSize: 24 };
    canvas.hexContainer = { addChild: (shape) => drawn.push(shape) };
    canvas._renderGeographicCells([{ id: 'cell', center: [1, 1], vertices: [[1, 1], [2, 1], [1, 2]], fillColor: 1, selected: true }]);
    assert.deepEqual(drawn[0].points, [0, 0, 1, 0, 0, 1]);
    assert.deepEqual([drawn[0].x, drawn[0].y], [1, 1]);
    assert.equal(drawn[0].child.visible, false);
    drawn[0].pointerover();
    assert.equal(drawn[0].child.visible, true);
    drawn[0].pointerout();
    assert.equal(drawn[0].child.visible, false);
    drawn[0].pointerdown({});
    assert.deepEqual(emitted, [['canvas:geographic-cell-selected', { h3_cell: 'cell' }]]);
    assert.throws(() => canvas.setGeographicCells([{ id: 'cell', center: [0, 0], vertices: [[0, 0], [1, 0], [NaN, 1]] }]), /Invalid geographic/);
  } finally {
    globalThis.PIXI = previous;
  }
});

test('geographic tactical cells use shared terrain style and object indicators', () => {
  const canvas = Object.create(HexCanvas.prototype);
  const shapes = [];
  const indicators = [];
  canvas.config = { hexSize: 24 };
  canvas._createHex = (...args) => shapes.push(args);
  canvas._renderHexAttributeIndicators = (...args) => indicators.push(args);
  const roomHex = { terrain_type: 'snow', objects: [{ name: 'waypoint' }] };
  canvas._renderGeographicCells([
    { id: 'snow', center: [10, 10], vertices: [[0, 0], [20, 0], [10, 20]], roomHex: { terrain_type: 'snow' }, selected: true },
    { id: 'tactical', center: [10, 10], vertices: [[0, 0], [20, 0], [10, 20]], roomHex },
  ]);
  assert.equal(shapes[0][3].fillColor, 0xe9f3f8);
  assert.equal(shapes[0][3].lineColor, 0xbb4f11);
  assert.equal(indicators[1][2], roomHex);
  assert.deepEqual(indicators[1][0], { x: 10, y: 10 });
});

test('district map projects native polar and date-line vertices locally', () => {
  const radians = (degrees) => degrees * Math.PI / 180;
  const geometry = [{
    h3_cell: 'pole',
    center: { latitude: 89.99, longitude: 179.99 },
    boundary: [
      { latitude_radians: radians(89.98), longitude_radians: radians(179.9) },
      { latitude_radians: radians(89.99), longitude_radians: radians(-179.9) },
      { latitude_radians: radians(89.995), longitude_radians: radians(179.9) },
    ],
  }];
  const projected = projectDistrictGeometry(geometry);
  assert.equal(projected[0].h3_cell, 'pole');
  assert.ok(projected[0].vertices.flat().every(Number.isFinite));
  assert.ok(projected[0].vertices.flat().every((value) => Math.abs(value) < 0.001));
  assert.ok(Math.abs(projected[0].vertices[0][1] - projected[0].vertices[2][1]) > 0.0001);
});

test('district overview fits all cells while centering the selected starting district', () => {
  const result = districtMapFit({ minX: 0, minY: 0, width: 300, height: 100 }, [30, 50], { width: 800, height: 600 }, 0.1, 8);
  assert.equal(result.x + 30 * result.scale, 400);
  assert.equal(result.y + 50 * result.scale, 300);
  assert.ok(result.x + 300 * result.scale < 800);
});

test('right dragging pans from any map target and blocks room/link gestures', () => {
  const editor = shell();
  const originalWindow = globalThis.window;
  const calls = [];
  globalThis.window = { addEventListener() {}, removeEventListener() {} };
  editor.hexCanvas = { panBy: (...args) => calls.push(args) };
  editor._dom.canvasContainer = { setAttribute() {}, removeAttribute() {} };
  const event = { button: 2, pointerId: 3, clientX: 100, clientY: 200, preventDefault() {}, stopPropagation() {} };
  try {
    editor._onMapPanStart({ ...event, button: 0 });
    assert.equal(editor._pan, undefined);
    editor._onMapPanStart(event);
    editor._onMapPanMove({ ...event, pointerId: 4, clientX: 500 });
    editor._onMapPanMove({ ...event, clientX: 130, clientY: 180 });
    assert.deepEqual(calls, [[30, -20]]);
    editor._linking = {};
    editor._linkToHex = () => assert.fail('Panning must not connect rooms');
    editor._handleHexClick(0, 0, 2);
    editor._onMapPanEnd({ ...event, pointerId: 4 });
    assert.ok(editor._pan);
    editor._onMapPanEnd(event);
    assert.equal(editor._pan, null);
  } finally {
    globalThis.window = originalWindow;
  }
});

test('left dragging moves buildings but never the district ground', () => {
  const editor = shell();
  editor._selectPlacement = (id) => { editor.selectedPlacementId = id; };
  editor._beginDrag = (drag) => { editor._drag = drag; };
  editor._handleHexClick(0, 0, 0, 20, 20);
  assert.equal(editor._drag.placementId, 'a');
  editor._drag = null;
  editor.model.kind = 'district';
  editor.model.placements[0].room.room_type = 'street';
  editor._handleHexClick(0, 0, 0, 20, 20);
  assert.equal(editor._drag, null);
  editor.model.placements[0].room.room_type = 'entrance';
  editor.model.placements[0].room.size_category = 'district';
  editor._handleHexClick(0, 0, 0, 20, 20);
  assert.equal(editor._drag, null);
});

test('new editor drafts request a district', async () => {
  const editor = shell();
  const requests = [];
  editor.urls = { create: '/districts', loadProgress: null };
  editor._setBusy = () => {};
  editor._setLoadState = () => {};
  editor._stopLoadProgress = () => {};
  editor._postJson = async (url, body) => {
    requests.push({ url, body });
    return { data: { draft_id: 'new-draft', status: 'active' } };
  };
  editor.refresh = async () => { editor.model = { name: 'District', revision: 1, placements: [], dungeon_id: 'district' }; };
  editor._refreshPlaceImage = async () => {};
  editor._loadDungeonHistory = async () => {};
  editor._showError = (error) => { throw error; };
  await editor._createOrLoadDraft(null);
  assert.deepEqual(requests, [{ url: '/districts', body: { kind: 'district' } }]);
});

test('wheel on the map zooms through the shared canvas and prevents page scroll', () => {
  const canvas = Object.create(HexCanvas.prototype);
  const listeners = {};
  const scales = [];
  canvas.app = {
    stage: { on() {} },
    view: { addEventListener: (name, handler) => { listeners[name] = handler; } },
  };
  canvas.config = { minZoom: 0.01, maxZoom: 4 };
  canvas.hexContainer = { scale: { x: 0.1 } };
  canvas.bus = { emit() {} };
  canvas.setWorldScale = (value) => { scales.push(value); canvas.hexContainer.scale.x = value; };
  canvas._setupPanZoom();
  let prevented = 0;
  listeners.wheel({ deltaY: -100, preventDefault() { prevented++; } });
  listeners.wheel({ deltaY: 100, preventDefault() { prevented++; } });
  assert.equal(prevented, 2);
  assert.ok(scales[0] > 0.1);
  assert.ok(scales[1] < scales[0]);
});

test('fullscreen includes the map wrapper and updates after browser exit', async () => {
  const editor = shell();
  const originalDocument = globalThis.document;
  const originalWindow = globalThis.window;
  let resized = 0;
  const attributes = {};
  globalThis.document = {
    fullscreenElement: null,
    async exitFullscreen() { this.fullscreenElement = null; },
  };
  globalThis.window = { requestAnimationFrame(callback) { callback(); } };
  editor.hexCanvas = { resizeToContainer() { resized++; } };
  editor._dom.mapView = { async requestFullscreen() { document.fullscreenElement = this; } };
  editor._dom.fullscreenButton = { setAttribute: (key, value) => { attributes[key] = value; } };
  try {
    await editor._runViewportAction('fullscreen');
    editor._syncFullscreen();
    assert.equal(document.fullscreenElement, editor._dom.mapView);
    assert.equal(attributes['aria-pressed'], 'true');
    assert.equal(editor._dom.fullscreenButton.textContent, 'Exit fullscreen');
    await editor._runViewportAction('fullscreen');
    editor._syncFullscreen();
    assert.equal(attributes['aria-pressed'], 'false');
    assert.equal(resized, 2);
    editor._dom.mapView.requestFullscreen = async () => { throw new Error('Permission denied'); };
    await editor._toggleFullscreen();
    assert.equal(editor.status.level, 'error');
    assert.match(editor.status.text, /Permission denied/);
  } finally {
    globalThis.document = originalDocument;
    globalThis.window = originalWindow;
  }
});

function placement(id, name, origin, ports) {
  return {
    placement_id: id,
    room_id: id,
    label: 'connector',
    origin,
    rotation_steps: 0,
    is_level_entrance: false,
    resolved: true,
    room: { name, hexes: [{ q: 0, r: 0 }, { q: 1, r: 0 }], ports },
  };
}

function shell() {
  const editor = Object.create(DungeonEditorShell.prototype);
  const commands = [];
  Object.assign(editor, {
    commands,
    model: {
      placements: [
        placement('a', 'Mill', { q: 0, r: 0 }, [{ port_id: 'out', kind: 'exit', q: 0, r: 0, edge: 0 }]),
        placement('b', 'Forge', { q: 20, r: -7 }, [
          { port_id: 'west', kind: 'entry', q: 0, r: 0, edge: 3 },
          { port_id: 'east', kind: 'entry', q: 1, r: 0, edge: 0 },
        ]),
      ],
      port_links: [],
      occupancy: { '0:0': ['a'], '1:0': ['a'], '20:-7': ['b'], '21:-7': ['b'] },
    },
    _linking: null,
    _lastLinkChoice: {},
    _dom: { inspectorBody: { scrollIntoView() {}, querySelector: (selector) => ({ value: { kind: 'door', direction: 'bidirectional', default_state: 'closed' }[selector.match(/"(\w+)"/)[1]] }) } },
    container: { setAttribute() {}, removeAttribute() {} },
    bus: { emit() {} },
    _emitMap() {},
    _renderSelection() {},
    _setAuthorDrawerOpen() {},
    _setStatus(text, level) { this.status = { text, level }; },
    _selectLink() {},
    applyCommand(type, payload) {
      commands.push({ type, payload });
      return Promise.resolve({ model: { port_links: [] } });
    },
  });
  return editor;
}

test('dungeon load progress reports actual completed hexes and resets when unknown', () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const label = { textContent: '' };
  const state = { dataset: {} };
  const attributes = {};
  const progress = {
    setAttribute(name, value) { attributes[name] = value; },
    removeAttribute(name) { delete attributes[name]; if (name === 'value') delete this.value; },
  };
  editor.container = {
    querySelector(selector) {
      return {
        '[data-dungeon-editor-load-state]': state,
        '[data-dungeon-editor-load-label]': label,
        '[data-dungeon-editor-load-progress]': progress,
      }[selector];
    },
  };
  editor._setLoadState('Mapping', 'loading', { completed: 25, total: 100 });
  assert.equal(progress.max, 100);
  assert.equal(progress.value, 25);
  assert.equal(attributes['aria-valuetext'], '25 of 100 hexes');
  editor._setLoadState('Waiting on server', 'loading');
  assert.equal(progress.value, undefined);
  assert.equal(attributes['aria-valuetext'], undefined);
  assert.equal(label.textContent, 'Waiting on server');
  assert.equal(state.dataset.loadState, 'loading');
});

test('load tokens are added only to the requested URL', () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  assert.equal(editor._loadUrl('/draft?profile=editing', 'abc'), '/draft?profile=editing&load_token=abc');
  assert.equal(editor._loadUrl('/draft', null), '/draft');
});

test('polling displays server-reported geometry progress and stops', async () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const observed = [];
  editor.urls = { loadProgress: '/rooms' };
  editor._setLoadState = (...args) => observed.push(args);
  const originalFetch = globalThis.fetch;
  const requests = [];
  globalThis.fetch = async (url) => {
    requests.push(url);
    return {
      ok: true,
      json: async () => ({ data: { phase: 'mapping', completed: 25, total: 100, rooms: 3 } }),
    };
  };
  try {
    editor._startLoadProgress('test-token');
    await new Promise((resolve) => setTimeout(resolve, 160));
    editor._stopLoadProgress();
    assert.deepEqual(requests, ['/rooms?load_progress_token=test-token']);
    assert.match(observed[0][0], /Mapping 25 of 100 hexes \(25%\) across 3 rooms/);
    assert.deepEqual(observed[0][2], { phase: 'mapping', completed: 25, total: 100, rooms: 3 });
    assert.equal(editor._loadProgressRun, null);
  } finally {
    editor._stopLoadProgress();
    globalThis.fetch = originalFetch;
  }
});

test('new links default to open bidirectional travel', () => {
  const editor = new DungeonEditorShell({}, {});
  assert.deepEqual(editor._lastLinkChoice, {
    direction: 'bidirectional',
    default_state: 'open',
  });
});

test('room editor links carry their dungeon parent', () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  editor.urls = { roomEditor: '/room-editor/{room_id}' };
  editor.model = { dungeon_id: 'sunken-cistern' };
  editor.settings = {};
  assert.equal(
    editor._roomEditorHref('flooded-room'),
    '/room-editor/flooded-room?dungeon_id=sunken-cistern',
  );
  editor.settings.selectedStorylineDraftId = 'storyline-123';
  assert.equal(
    editor._roomEditorHref('flooded-room'),
    '/room-editor/flooded-room?dungeon_id=sunken-cistern&storyline_draft_id=storyline-123',
  );
});

test('published image loads without a draft and generation starts an editable draft', async () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const requests = [];
  Object.assign(editor, {
    draft: { dungeon_id: 'city', status: 'published' },
    model: { dungeon_id: 'city' },
    urls: { objectImage: '/objects/{kind}/{object_id}', placeImage: '/drafts/{draft_id}/image' },
    _dom: { placeStatus: {}, placeImage: {}, placeImageTrigger: {}, placePlaceholder: {}, placeImageBtn: {} },
    _setBusy(value) { this._busy = value; },
    _renderPlaceImageVersions() {},
    async _getJson(url) { requests.push(['GET', url]); return { data: { preview_url: '/old.png', versions: [] } }; },
    async _ensureMutableDraft() {
      requests.push(['CREATE']);
      this.draft = { draft_id: 'draft-1', dungeon_id: 'city', status: 'active' };
      return this.draft;
    },
    async _postJson(url) { requests.push(['POST', url]); return { data: { preview_url: '/new.png', versions: [] } }; },
  });
  await editor._refreshPlaceImage();
  assert.deepEqual(requests, [['GET', '/objects/dungeon/city']]);
  assert.equal(editor._dom.placeImage.src, '/old.png');
  await editor._refreshPlaceImage(true);
  assert.deepEqual(requests.slice(1), [['CREATE'], ['POST', '/drafts/draft-1/image']]);
  assert.equal(editor._dom.placeImage.src, '/new.png');
  assert.equal(editor._dom.placeStatus.textContent, 'Dungeon image generated and saved.');
  assert.equal(editor._busy, false);
});

test('draft image generation reports provider failures and releases the editor', async () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  Object.assign(editor, {
    draft: { draft_id: 'draft-1', dungeon_id: 'city', status: 'active' },
    urls: { placeImage: '/drafts/{draft_id}/image' },
    _dom: { placeStatus: {}, placeImageBtn: {} },
    _setBusy(value) { this._busy = value; },
    async _postJson() { throw new Error('Provider unavailable'); },
  });
  await editor._refreshPlaceImage(true);
  assert.match(editor._dom.placeStatus.textContent, /Provider unavailable/);
  assert.equal(editor._busy, false);
});

test('a published dungeon forks an editable draft before its next command', async () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const requests = [];
  Object.assign(editor, {
    draft: { draft_id: 'published-draft', status: 'published', dungeon_id: 'city' },
    model: { dungeon_id: 'city', revision: 12 },
    urls: { create: '/create', command: '/drafts/{draft_id}/commands' },
    _dom: {},
    _history: ['old-command'],
    _redoStack: ['old-redo'],
    _setBusy(value) { this._busy = value; },
    _setStatus() {},
    _updateHistoryButtons() {},
    _setModel(model) { this.model = model; },
    async refresh() { this.model = { dungeon_id: 'city', revision: 0 }; },
    async _postJson(url, body) {
      requests.push([url, body]);
      if (url === '/create') return { data: { draft_id: 'new-draft', dungeon_id: 'city', status: 'active' } };
      return { data: { draft: this.draft, model: { dungeon_id: 'city', revision: 1 }, result_revision: 1 } };
    },
  });
  await editor.applyCommand('set_dungeon_metadata', { changes: { description: 'Updated' } });
  assert.equal(requests[0][0], '/create');
  assert.deepEqual(requests[0][1], { dungeon_id: 'city' });
  assert.equal(requests[1][0], '/drafts/new-draft/commands');
  assert.equal(requests[1][1].expected_revision, 0);
  assert.deepEqual(requests[1][1].payload, { changes: { description: 'Updated' } });
  assert.equal(editor._history.length, 1);
  assert.deepEqual(editor._redoStack, []);
});

test('history opens a selected draft or the specified current publication', async () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const calls = [];
  editor.draft = { dungeon_id: 'city' };
  editor._dom = { historySelect: { value: 'draft:draft-1' } };
  editor._createOrLoadDraft = async (...args) => { calls.push(args); };
  await editor._loadHistorySelection();
  editor._dom.historySelect.value = 'published_version:version-1';
  await editor._loadHistorySelection();
  assert.deepEqual(calls, [
    ['city', 'draft-1'],
    ['city', null, 'version-1'],
  ]);
});

test('a late readiness response cannot re-enable publishing after publication', async () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  let resolve;
  Object.assign(editor, {
    draft: { draft_id: 'draft-1', status: 'active' },
    model: { revision: 3 },
    urls: { publishReadiness: '/drafts/{draft_id}/ready' },
    publicationReadiness: null,
    _renderPublicationReadiness() {},
    _getJson: () => new Promise((done) => { resolve = done; }),
  });
  const pending = editor.refreshPublicationReadiness();
  editor.draft.status = 'published';
  resolve({ data: { ready: true } });
  await pending;
  assert.equal(editor.publicationReadiness, null);
});

test('stage navigation opens and focuses the corresponding authoring section', () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const calls = [];
  const section = {
    hasAttribute: () => false,
    setAttribute: (...args) => calls.push(['attribute', ...args]),
    scrollIntoView: () => calls.push(['scroll']),
    focus: () => calls.push(['focus']),
  };
  editor.container = { querySelector(selector) { calls.push(['query', selector]); return section; } };
  editor._setAuthorDrawerOpen = (open) => calls.push(['drawer', open]);
  editor._openAuthoringStage(4);
  assert.deepEqual(calls, [
    ['query', '[data-dungeon-editor-contents]'], ['drawer', true], ['scroll'],
    ['attribute', 'tabindex', '-1'], ['focus'],
  ]);
});

test('stage rows become native buttons that open the selected stage', () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const calls = [];
  const row = {
    className: 'character-setup-page__tab editor-page__stage is-active',
    classList: { contains: (name) => name === 'is-active' },
    children: [],
    childNodes: [{ textContent: 'Identity' }],
    firstChild: null,
    hasAttribute: () => true,
    getAttribute: () => 'step',
    removeAttribute: () => {},
    insertBefore(button) { this.button = button; },
  };
  const oldDocument = globalThis.document;
  globalThis.document = {
    createElement() {
      return {
        style: {},
        setAttribute(name, value) { this[name] = value; },
        append() {},
        addEventListener(name, callback) { this[name] = callback; },
      };
    },
  };
  editor.container = { querySelector: () => ({ children: [row] }) };
  editor._openAuthoringStage = (stage) => calls.push(stage);
  try {
    editor._makeStagesInteractive({ stages: [{ stage: 1 }] });
    assert.equal(row.button.type, 'button');
    assert.equal(row.button['aria-current'], 'step');
    row.button.click();
    assert.deepEqual(calls, [1]);
  } finally {
    globalThis.document = oldDocument;
  }
});

test('description is displayed and metadata edits issue the existing command', async () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const listeners = {};
  const field = {
    value: '',
    getAttribute: () => 'description',
    closest() { return this; },
  };
  editor.model = { description: 'A rainy city' };
  editor._dom = {
    description: {}, editDescription: {},
    metadataForm: {
      querySelectorAll: () => [field],
      addEventListener: (type, handler) => { listeners[type] = handler; },
    },
  };
  const originalDocument = globalThis.document;
  globalThis.document = { addEventListener() {} };
  const commands = [];
  editor.applyCommand = async (type, payload) => { commands.push([type, payload]); return {}; };
  try {
    editor._renderMetadataForm();
    assert.equal(editor._dom.description.textContent, 'A rainy city');
    assert.equal(field.value, 'A rainy city');
    editor._bindAuthoringEvents();
    field.value = 'A sunny city';
    listeners.change({ target: field });
    await Promise.resolve();
    assert.deepEqual(commands, [['set_dungeon_metadata', { changes: { description: 'A sunny city' } }]]);
  } finally {
    globalThis.document = originalDocument;
  }
});

test('shared map context uses the existing dungeon metadata command', async () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const listeners = {};
  const field = {
    getAttribute: () => 'map_context_id',
    closest() { return this; },
  };
  editor.model = { metadata: { map_context_id: 'world-a' } };
  editor._dom = {
    metadataForm: {
      querySelectorAll: () => [field],
      addEventListener: (type, handler) => { listeners[type] = handler; },
    },
  };
  const originalDocument = globalThis.document;
  globalThis.document = { addEventListener() {} };
  const commands = [];
  editor.applyCommand = async (type, payload) => { commands.push([type, payload]); return {}; };
  try {
    editor._renderMetadataForm();
    assert.equal(field.value, 'world-a');
    editor._bindAuthoringEvents();
    listeners.change({ target: field });
    assert.equal(commands.length, 0);
    field.value = 'world-b';
    listeners.change({ target: field });
    await Promise.resolve();
    assert.deepEqual(commands, [['set_dungeon_metadata', { changes: { metadata: { map_context_id: 'world-b' } } }]]);
    field.value = '';
    listeners.change({ target: field });
    await Promise.resolve();
    assert.deepEqual(commands[1], ['set_dungeon_metadata', { changes: { metadata: { map_context_id: '' } } }]);
  } finally {
    globalThis.document = originalDocument;
  }
});

test('smaller room may be placed fully inside a larger room', () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  editor.model = {
    placements: [{
      placement_id: 'outer',
      resolved: true,
      origin: { q: 0, r: 0 },
      rotation_steps: 0,
      room: { hexes: [{ q: 0, r: 0 }, { q: 1, r: 0 }, { q: 0, r: 1 }] },
    }],
    occupancy: {
      '0:0': ['outer'],
      '1:0': ['outer'],
      '0:1': ['outer'],
    },
  };
  const nested = editor._ghostFor({
    kind: 'place',
    footprint: [{ q: 0, r: 0 }, { q: 1, r: 0 }],
    rotation: 0,
  }, { q: 0, r: 0 });
  const partial = editor._ghostFor({
    kind: 'place',
    footprint: [{ q: 1, r: 0 }, { q: 2, r: 0 }],
    rotation: 0,
  }, { q: 0, r: 0 });
  assert.equal(nested.valid, true);
  assert.equal(partial.valid, false);
});

test('viewport buttons use shared canvas zoom, pan and fit actions', () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const calls = [];
  editor.hexCanvas = {
    zoomBy(value) { calls.push(['zoom', value]); },
    panBy(x, y) { calls.push(['pan', x, y]); },
  };
  editor._fitMapToView = () => calls.push(['fit']);

  editor._runViewportAction('zoom-out');
  editor._runViewportAction('pan-down');
  editor._runViewportAction('recenter');

  assert.deepEqual(calls, [
    ['zoom', 1 / 1.2],
    ['pan', 0, 72],
    ['fit'],
  ]);
});

test('dungeon loading state reports failures clearly', () => {
  const editor = Object.create(DungeonEditorShell.prototype);
  const state = { dataset: {} };
  const label = { textContent: '' };
  editor.container = {
    querySelector(selector) {
      if (selector.includes('load-label')) return label;
      if (selector.includes('load-state')) return state;
      return null;
    },
  };
  editor._setLoadState('Dungeon load failed.', 'error');
  assert.equal(state.dataset.loadState, 'error');
  assert.equal(label.textContent, 'Dungeon load failed.');
});

test('rooms that are far apart can be connected from either end', () => {
  const editor = shell();
  editor._handlePortClick({ placementId: 'b', portId: 'west', button: 0 });
  assert.deepEqual([...editor._linking.legal], ['a:out']);
  editor._handlePortClick({ placementId: 'a', portId: 'out', button: 0 });
  editor._runLinkAction('link-create');
  assert.deepEqual(editor.commands, [{
    type: 'link_ports',
    payload: {
      from: { placement_id: 'a', port_id: 'out' },
      to: { placement_id: 'b', port_id: 'west' },
      kind: 'door',
      direction: 'bidirectional',
      default_state: 'closed',
    },
  }]);
});

test('dropping on a room picks its nearest free port; dropping elsewhere does not', () => {
  const editor = shell();
  editor._handlePortClick({ placementId: 'a', portId: 'out', button: 0 });
  assert.equal(editor._linkToHex(1, 0), false, 'own room is not a target');
  assert.equal(editor._linkToHex(50, 50), false, 'empty space is not a target');
  assert.equal(editor._linking.to, null);
  assert.equal(editor._linkToHex(21, -7), true);
  assert.equal(editor._linking.to.key, 'b:east');
});

test('an exit that already has a link is not offered again', () => {
  const editor = shell();
  editor.model.port_links = [{ link_id: 'l1', from: { placement_id: 'a', port_id: 'out' }, to: { placement_id: 'b', port_id: 'west' } }];
  editor._handlePortClick({ placementId: 'b', portId: 'east', button: 0 });
  assert.equal(editor._linking.legal.size, 0);
  assert.equal(editor.status.level, 'warning');
});

test('a click selects a room and never moves it, even if the map shifts under the pointer', () => {
  globalThis.window = { removeEventListener() {} };
  const editor = shell();
  Object.assign(editor, {
    hexCanvas: null,
    _selectPlacement(id) { this.selected = id; },
    _pointerToAxial: () => ({ q: 5, r: 5 }),
    _drag: { kind: 'move', placementId: 'a', origin: { q: 0, r: 0 }, rotation: 0, anchor: { q: 0, r: 0 }, startClient: { x: 100, y: 100 } },
  });
  editor._onDragEnd({ type: 'pointerup', clientX: 101, clientY: 102 });
  assert.equal(editor.selected, 'a');
  assert.deepEqual(editor.commands, []);
});


test('district hover storyline index groups drafts under published titles across all linked districts', () => {
  const index = buildStorylinesByDistrict([
    { selector_type: 'template', template_id: 'story-a', title: 'Published A', district_ids: ['d1', 'd2'] },
    { selector_type: 'draft', draft_id: 'draft-a', storyline_id: 'story-a', title: 'Draft A', district_ids: ['d2', 'd3'] },
    { selector_type: 'draft', draft_id: 'draft-b', source_template_id: 'story-b', storyline_id: 'renamed-b', title: 'Draft B', district_ids: ['d3'] },
    { selector_type: 'template', template_id: 'story-b', title: 'Published B', district_ids: ['d2'] },
    { selector_type: 'draft', draft_id: 'draft-c', storyline_id: 'story-c', title: 'Unpublished C', district_ids: ['d1', 'd1', ''] },
    { selector_type: 'draft', draft_id: 'draft-copy', title: 'Copy C', district_ids: ['d1'] },
    { selector_type: 'draft', draft_id: 'invalid', title: 'No districts', district_ids: 'd1' },
    null,
  ]);
  assert.deepEqual(index.get('d1'), ['Published A', 'Unpublished C', 'Copy C']);
  assert.deepEqual(index.get('d2'), ['Published A', 'Published B']);
  assert.deepEqual(index.get('d3'), ['Published A', 'Published B']);
  assert.deepEqual(buildStorylinesByDistrict(null).size, 0);
});

test('district hover follows the cursor and flips away from viewport edges', () => {
  assert.deepEqual(districtHoverPosition(100, 120, 200, 80, 1024, 768), { left: 116, top: 136 });
  assert.deepEqual(districtHoverPosition(1000, 740, 200, 80, 1024, 768), { left: 784, top: 644 });
  assert.deepEqual(districtHoverPosition(5, 5, 200, 80, 180, 60), { left: 10, top: 10 });
});

test('district hover rows include district names and linked storylines without duplicates', () => {
  const storylines = new Map([
    ['d1', ['Story A', 'Story A', '', 'Story B']],
    ['d3', ['Story C']],
  ]);
  const rows = districtHoverRows([
    { dungeon_id: 'd1', name: 'Sluicewarden Guild', map_context_id: 'Tal' },
    { dungeon_id: 'd1', name: 'Sluicewarden Guild', map_context_id: 'Tal' },
    { dungeon_id: 'd2', name: 'No Storyline', map_context_id: 'Tal' },
    { dungeon_id: 'd3', name: 'Object Linked', map_context_id: '' },
  ], storylines);
  assert.deepEqual(rows, [
    { name: 'Sluicewarden Guild', context: 'Tal', storylines: ['Story A', 'Story B'] },
    { name: 'No Storyline', context: 'Tal', storylines: [] },
    { name: 'Object Linked', context: '', storylines: ['Story C'] },
  ]);
  assert.deepEqual(
    districtHoverRows([{ dungeon_id: 'd3', name: 'Object Linked' }], { d3: ['Story C'] }),
    [{ name: 'Object Linked', context: '', storylines: ['Story C'] }],
  );
  assert.deepEqual(districtHoverRows(null, storylines), []);
});
