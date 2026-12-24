/**
 * Contract tests for js/dungeon-analysis-v2-bridge.js.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { DungeonAnalysisHexCanvasBridge } from '../../js/dungeon-analysis-v2-bridge.js';
import { GameEventBus } from '../../js/v2/GameEventBus.js';
import { axialToPixel } from '../../js/v2/map/MapGeometry.js';
import { worldToScreen } from '../../js/v2/map/MapViewportController.js';
import { availableAsset } from './fixtures.mjs';

function containerElement({ width = 800, height = 600, left = 0, top = 0 } = {}) {
  const listeners = new Map();
  return {
    rect: { width, height, left, top },
    removed: [],
    getBoundingClientRect() { return { ...this.rect }; },
    addEventListener(type, handler, options = false) {
      const list = listeners.get(type) || [];
      list.push({ handler, options });
      listeners.set(type, list);
    },
    removeEventListener(type, handler, options = false) {
      const list = listeners.get(type) || [];
      const next = list.filter((item) => item.handler !== handler || item.options !== options);
      if (next.length !== list.length) this.removed.push(type);
      listeners.set(type, next);
    },
    dispatch(type, event = {}) {
      for (const { handler } of [...(listeners.get(type) || [])]) {
        handler(event);
      }
    },
    listenerCount() {
      let count = 0;
      for (const list of listeners.values()) count += list.length;
      return count;
    },
    listenerTypes() {
      return [...listeners.entries()].filter(([, list]) => list.length > 0).map(([type]) => type);
    },
  };
}

function assertPlainRange(value, min, max, label) {
  assert.ok(Number.isFinite(value), `${label} must be finite`);
  assert.ok(value >= min && value <= max, `${label} ${value} outside [${min}, ${max}]`);
}

function createHarness({ container = containerElement(), initialFitZoomFloor } = {}) {
  const calls = {
    init: 0,
    setPanEnabled: [],
    setWorldRotation: [],
    setWorldScale: [],
    setWorldPosition: [],
    resizeToContainer: 0,
    setTerrainTextures: [],
    destroy: 0,
  };
  const fetchCalls = [];
  let canvas = null;
  const canvasFactory = (host, bus, config) => {
    assert.ok(bus instanceof GameEventBus, 'canvasFactory receives GameEventBus');
    canvas = {
      config: { ...config },
      app: null,
      calls,
      init() {
        calls.init += 1;
        const rect = host.rect || { width: 800, height: 600 };
        this.app = { screen: { width: rect.width, height: rect.height } };
      },
      setPanEnabled(enabled) { calls.setPanEnabled.push(enabled); },
      setWorldRotation(radians) { calls.setWorldRotation.push(radians); },
      setWorldScale(scale) { calls.setWorldScale.push(scale); },
      setWorldPosition(x, y) { calls.setWorldPosition.push({ x, y }); },
      resizeToContainer() {
        calls.resizeToContainer += 1;
        if (host.rect) {
          this.app.screen = { width: host.rect.width, height: host.rect.height };
        }
      },
      async setTerrainTextures(textures) {
        calls.setTerrainTextures.push(textures);
      },
      destroy() { calls.destroy += 1; },
    };
    return canvas;
  };
  const fetchImpl = async (url, init) => {
    fetchCalls.push({ url, init });
    const parsed = new URL(url, 'http://localhost');
    const terrainTypes = (parsed.searchParams.get('terrain_types') || '').split(',').filter(Boolean);
    const objectRefs = (parsed.searchParams.get('object_refs') || '').split(',').filter(Boolean);
    const assets = [
      ...terrainTypes.map((terrain) => availableAsset(
        `terrain:${terrain}`,
        'terrain',
        { variant: 'original' },
      )),
      ...objectRefs.map((ref) => {
        const [targetType, objectId] = ref.split(':');
        const kind = targetType === 'actor' ? 'token' : 'object';
        return availableAsset(`${kind}:${targetType}:${objectId}`, kind, { variant: 'original' });
      }),
    ];
    return {
      ok: true,
      status: 200,
      statusText: 'OK',
      async json() { return { assets }; },
      async text() { return JSON.stringify({ assets }); },
    };
  };
  const options = {
    canvasFactory,
    fetchImpl,
    assetEndpoint: '/api/map/assets',
  };
  if (initialFitZoomFloor !== undefined) {
    options.initialFitZoomFloor = initialFitZoomFloor;
  }
  const bridge = new DungeonAnalysisHexCanvasBridge(container, options);
  return {
    bridge,
    container,
    calls,
    fetchCalls,
    getCanvas: () => canvas,
  };
}

function analysisRoom(overrides = {}) {
  return {
    room_id: 'analysis_test-dungeon_room-1',
    name: 'Test Dungeon (Dungeon Analysis Map)',
    subtitle: 'H3 11 • 2 rooms',
    hexes: [
      {
        q: 0,
        r: 0,
        hex_id: 'test-dungeon:room-1:11:0:0',
        terrain_type: 'Grass',
        is_visible: true,
        objects: [
          { category: 'hazard', label: 'Lava vent' },
          { category: 'item', label: 'Relic' },
          { category: 'npc', label: 'Goblin scout', passable: true, blocks_movement: false },
          {
            category: 'obstacle',
            label: 'Blocking obstacle',
            passable: false,
            blocks_movement: true,
          },
          { category: 'exit', label: 'Exit' },
          { category: 'feature', label: 'Feature' },
        ],
      },
      {
        q: 1,
        r: 0,
        hex_id: 'test-dungeon:room-1:11:1:0',
        terrain_type: 'unknown',
        is_visible: false,
        objects: [],
      },
    ],
    ...overrides,
  };
}

function worldPointFromLayerTransform(calls, point) {
  const radians = calls.setWorldRotation[calls.setWorldRotation.length - 1];
  const scale = calls.setWorldScale[calls.setWorldScale.length - 1];
  const position = calls.setWorldPosition[calls.setWorldPosition.length - 1];
  const cos = Math.cos(radians);
  const sin = Math.sin(radians);
  return {
    x: position.x + scale * (point.x * cos - point.y * sin),
    y: position.y + scale * (point.x * sin + point.y * cos),
  };
}

test('bridge builds analysis scene, fetches assets with dungeon context, and pushes textures', async () => {
  const { bridge, calls, fetchCalls } = createHarness();
  const roomEvents = [];
  const zoomEvents = [];
  bridge.bus.on('room:changed', (event) => roomEvents.push(event));
  bridge.bus.on('canvas:zoom-changed', (event) => zoomEvents.push(event));

  const rendered = await bridge.renderRoomAsync(analysisRoom());
  assert.ok(rendered && rendered.controller);
  assert.equal(calls.init, 1);
  assert.deepEqual(calls.setPanEnabled, [false]);
  assert.equal(roomEvents.length, 1);
  assert.equal(roomEvents[0].roomId, 'analysis_test-dungeon_room-1');
  assert.equal(roomEvents[0].room.room_id, 'analysis_test-dungeon_room-1');

  const scene = rendered.controller.getScene();
  assert.equal(scene.profile, 'gameplay_map');
  assert.equal(scene.surfaceBinding.context_id, 'analysis_test-dungeon_room-1');
  assert.equal(scene.coordinateSystem.hex_size, 22);
  assert.ok(scene.bounds);

  assert.equal(fetchCalls.length, 1);
  const parsed = new URL(fetchCalls[0].url, 'http://localhost');
  assert.equal(fetchCalls[0].url.startsWith('/api/map/assets?'), true);
  assert.equal(parsed.searchParams.get('context'), 'dungeon');
  assert.equal(parsed.searchParams.get('terrain_types'), 'grass,unknown');
  assert.equal(
    parsed.searchParams.get('object_refs'),
    'actor:cell_0_0_2_npc,hazard:cell_0_0_0_hazard,item:cell_0_0_1_item,obstacle:cell_0_0_3_obstacle',
  );
  assert.match(fetchCalls[0].url, /terrain_types=grass%2Cunknown/);

  assert.equal(calls.setTerrainTextures.length, 1);
  const textures = calls.setTerrainTextures[0];
  assert.ok(textures instanceof Map);
  assert.equal(textures.get('grass'), '/files/terrain-grass.webp');
  assert.equal(textures.get('unknown'), '/files/terrain-unknown.webp');
  assert.equal(textures.size, 2);

  assertEqualCameraTransform(bridge, rendered.controller, calls);
  assert.ok(zoomEvents.length >= 1);
  assert.equal(zoomEvents[zoomEvents.length - 1].scale, bridge.getZoom());
  assert.equal(bridge.getZoom(), scene.camera.zoom);
});

function assertEqualCameraTransform(bridge, controller, calls) {
  const scene = controller.getScene();
  const camera = scene.camera;
  const viewport = bridge.canvas.app.screen;
  const point = axialToPixel(0, 0, 22, 'flat_top');
  const expected = worldToScreen(point, camera, viewport);
  const actual = worldPointFromLayerTransform(calls, point);
  assert.ok(Math.abs(actual.x - expected.x) < 1e-6, `x ${actual.x} != ${expected.x}`);
  assert.ok(Math.abs(actual.y - expected.y) < 1e-6, `y ${actual.y} != ${expected.y}`);
}

test('bridge camera transforms follow rotated and panned store cameras', async () => {
  const { bridge, calls } = createHarness();
  const rendered = await bridge.renderRoomAsync(analysisRoom());
  const controller = rendered.controller;
  const viewport = controller.getViewport();

  viewport.panBy(40, -25);
  assertEqualCameraTransform(bridge, controller, calls);

  viewport.setRotation(37);
  const rotated = controller.getScene().camera;
  assert.equal(rotated.rotation_degrees, 37);
  const radians = calls.setWorldRotation[calls.setWorldRotation.length - 1];
  assert.ok(Math.abs(radians - (-37 * Math.PI / 180)) < 1e-12);
  const point = axialToPixel(1, 0, 22, 'flat_top');
  const expected = worldToScreen(point, rotated, bridge.canvas.app.screen);
  const actual = worldPointFromLayerTransform(calls, point);
  assert.ok(Math.abs(actual.x - expected.x) < 1e-6);
  assert.ok(Math.abs(actual.y - expected.y) < 1e-6);
});

test('bridge zoom and fit actions clamp zoom and sync canvas transforms', async () => {
  const { bridge, calls } = createHarness();
  assert.equal(bridge.getZoom(), 1);
  assert.equal(bridge.zoomIn(), 1);
  await bridge.renderRoomAsync(analysisRoom());
  const controller = bridge._controller;
  const initial = controller.getScene().camera;

  const zoomIn = bridge.zoomIn();
  assert.ok(zoomIn > initial.zoom);
  assert.ok(Math.abs(zoomIn - Math.min(100, initial.zoom * 1.16)) < 1e-9);
  const zoomOut = bridge.zoomOut();
  assert.ok(Math.abs(zoomOut - initial.zoom) < 1e-9);

  assert.equal(bridge.scaleBy(1e6), 100);
  assertPlainRange(bridge.getZoom(), 0.01, 100, 'zoom');
  assert.equal(bridge.scaleBy(1e-9), 0.01);
  assert.equal(bridge.getZoom(), 0.01);
  assert.throws(() => bridge.scaleBy(0), /multiplier > 0/);
  assert.throws(() => bridge.scaleBy(Number.NaN), /multiplier > 0/);

  bridge.fit();
  const fitted = controller.getScene().camera;
  assert.equal(fitted.fit_mode, 'fit_bounds');
  assert.ok(Math.abs(fitted.zoom - initial.zoom) < 1e-9);
  assert.ok(Math.abs(bridge.getZoom() - fitted.zoom) < 1e-9);

  bridge.fit(50);
  const floored = controller.getScene().camera;
  assert.equal(floored.zoom, 50);
  assert.equal(floored.fit_mode, 'manual');
  assert.equal(bridge.getZoom(), 50);

  bridge.reset();
  const reset = controller.getScene().camera;
  assert.equal(reset.zoom, 1);
  assert.deepEqual(reset.center, { x: 0, y: 0 });
  assert.equal(reset.rotation_degrees, 0);
  assert.equal(reset.fit_mode, 'manual');
  assert.equal(bridge.getZoom(), 1);
  assertEqualCameraTransform(bridge, controller, calls);
});

test('bridge empty room renders manual camera and fit() resets to origin', async () => {
  const { bridge } = createHarness();
  const rendered = await bridge.renderRoomAsync(analysisRoom({ hexes: [] }));
  const camera = rendered.controller.getScene().camera;
  assert.equal(rendered.controller.getScene().bounds, null);
  assert.equal(camera.fit_mode, 'manual');
  assert.equal(camera.zoom, 1);
  assert.equal(bridge.getZoom(), 1);
  bridge.scaleBy(2);
  assert.equal(bridge.getZoom(), 2);
  bridge.fit();
  assert.equal(bridge.getZoom(), 1);
});

test('bridge applies initialFitZoomFloor when larger than fit zoom', async () => {
  const room = analysisRoom({
    hexes: [
      { q: 0, r: 0, terrain_type: 'grass', objects: [] },
      { q: 40, r: 0, terrain_type: 'grass', objects: [] },
    ],
  });
  const baseline = createHarness();
  const baselineRender = await baseline.bridge.renderRoomAsync(room);
  const fitZoom = baselineRender.controller.getScene().camera.zoom;
  assert.ok(fitZoom < 1, `expected distant cells to fit below zoom 1, got ${fitZoom}`);

  const { bridge } = createHarness({ initialFitZoomFloor: 2 });
  const rendered = await bridge.renderRoomAsync(room);
  const camera = rendered.controller.getScene().camera;
  assert.equal(camera.zoom, 2);
  assert.equal(camera.fit_mode, 'manual');
  assert.equal(bridge.getZoom(), 2);
});

test('bridge hover payload matches legacy detail shape and forwards bus events', async () => {
  const { bridge } = createHarness();
  const hex = {
    q: 0,
    r: 0,
    hex_id: 'hx-0-0',
    terrain_type: 'Grass',
    lighting: 'dim',
    elevation_ft: 12.6,
    is_visible: true,
    objects: [
      { category: 'npc', label: 'Goblin scout' },
      { category: 'item', label: 'Relic' },
    ],
    analysis_room_label: 'Room A',
    analysis_room_id: 'room-1',
    analysis_center_latitude: 12.345,
    analysis_center_longitude: -45.6,
    analysis_role: 'entry',
    analysis_passability: 'passable',
    analysis_connection: 'stair',
    analysis_room_contract: 'E:1 A:1 I:1 H:0',
    analysis_hex_contract: 'E:0 A:1 I:1 H:0',
  };
  const room = analysisRoom({ hexes: [hex] });
  await bridge.renderRoomAsync(room);

  const details = [];
  bridge.setHoverHandler((detail) => details.push(detail));
  bridge.bus.emit('canvas:hex-hovered', { q: 0, r: 0 });
  bridge.bus.emit('canvas:hex-hovered', { q: 9, r: 9 });
  bridge.bus.emit('canvas:hex-out', { q: 0, r: 0 });

  assert.equal(details.length, 3);
  assert.deepEqual(details[0], {
    roomLabel: 'Room A',
    roomId: 'room-1',
    hexDesignation: 'hx-0-0',
    q: 0,
    r: 0,
    latitude: '12.345',
    longitude: '-45.6',
    role: 'entry',
    terrain: 'Grass',
    lighting: 'dim',
    elevationFt: '13',
    passability: 'passable',
    connection: 'stair',
    objects: 'Goblin scout, Relic',
    entities: 'Goblin scout',
    exits: 0,
    actors: 0,
    items: 0,
    hazards: 0,
    roomContract: 'E:1 A:1 I:1 H:0',
    hexContract: 'E:0 A:1 I:1 H:0',
  });
  assert.equal(details[1].roomLabel, 'Test Dungeon (Dungeon Analysis Map)');
  assert.equal(details[1].hexDesignation, '9:9');
  assert.equal(details[1].latitude, 'NA');
  assert.equal(details[1].terrain, 'unknown');
  assert.equal(details[1].objects, 'None');
  assert.equal(details[1].entities, 'None');
  assert.equal(details[1].elevationFt, 'NA');
  assert.equal(details[1].hexContract, 'E:0 A:0 I:0 H:0');
  assert.equal(details[2], null);

  assert.equal(bridge.buildHexDetailPayload(Number.NaN, 0), null);
});

test('bridge uses DCHexmapRenderContract summary when available', async () => {
  const { bridge } = createHarness();
  const room = analysisRoom({ hexes: [{ q: 0, r: 0, terrain_type: 'grass', objects: [] }] });
  await bridge.renderRoomAsync(room);
  const previousWindow = globalThis.window;
  try {
    globalThis.window = {
      DCHexmapRenderContract: {
        summarizeHexObjects: () => ({ exits: 1, actors: 2, items: 3, hazards: 4 }),
      },
    };
    const detail = bridge.buildHexDetailPayload(0, 0);
    assert.equal(detail.exits, 1);
    assert.equal(detail.actors, 2);
    assert.equal(detail.items, 3);
    assert.equal(detail.hazards, 4);
    assert.equal(detail.hexContract, 'E:1 A:2 I:3 H:4');
  } finally {
    if (previousWindow === undefined) delete globalThis.window;
    else globalThis.window = previousWindow;
  }
  bridge.destroy();
});

test('bridge truncates oversized room_id before adapter validation', async () => {
  const { bridge } = createHarness();
  const roomId = `analysis_${'x'.repeat(240)}`;
  const rendered = await bridge.renderRoomAsync(analysisRoom({ room_id: roomId }));
  const scene = rendered.controller.getScene();
  assert.equal(scene.surfaceBinding.context_id.length, 200);
  assert.equal(scene.surfaceBinding.context_id, roomId.slice(0, 200));
  assert.ok(scene.sceneId.length <= 200);
  assert.match(scene.sceneId, /^[A-Za-z0-9][A-Za-z0-9:._-]*$/);
});

test('bridge disposes prior controller on repeated renders and cancels stale renders', async () => {
  const { bridge, fetchCalls } = createHarness();
  const first = await bridge.renderRoomAsync(analysisRoom());
  const firstController = first.controller;
  const secondRoom = analysisRoom({ room_id: 'analysis_room-2' });
  const second = await bridge.renderRoomAsync(secondRoom);
  assert.equal(firstController.state, 'disposed');
  assert.equal(second.controller.state, 'initialized');
  assert.equal(second.controller.getScene().surfaceBinding.context_id, 'analysis_room-2');
  assert.equal(fetchCalls.length, 2);

  const stale = bridge.renderRoomAsync(analysisRoom({ room_id: 'stale-room' }));
  const fresh = bridge.renderRoomAsync(analysisRoom({ room_id: 'fresh-room' }));
  assert.equal(await stale, null);
  const freshResult = await fresh;
  assert.equal(freshResult.controller.getScene().surfaceBinding.context_id, 'fresh-room');
  assert.equal(fetchCalls.length, 3);
});

test('bridge reports render failures loudly and recovers on next render', async () => {
  const { bridge, fetchCalls } = createHarness();
  const errors = [];
  const events = [];
  bridge.options.onRenderError = (error) => errors.push(error);
  bridge.bus.on('canvas:render-error', (event) => events.push(event));

  const badRoom = analysisRoom({
    hexes: [{ q: 0, r: 0, terrain_type: 'bad terrain!', objects: [] }],
  });
  await assert.rejects(bridge.renderRoomAsync(badRoom), /terrain_type/);
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(errors.length, 1);
  assert.match(errors[0].message, /terrain_type/);
  assert.equal(events.length, 1);
  assert.match(events[0].error, /terrain_type/);
  assert.equal(bridge._controller, null);
  assert.equal(bridge._initialized, false);
  assert.equal(fetchCalls.length, 0);

  const recovered = await bridge.renderRoomAsync(analysisRoom());
  assert.equal(recovered.controller.state, 'initialized');
  assert.equal(fetchCalls.length, 1);
});

test('bridge pointer, click, drag, leave, and wheel events drive shared controllers', async () => {
  const { bridge, container, calls } = createHarness();
  const rendered = await bridge.renderRoomAsync(analysisRoom());
  const controller = rendered.controller;
  const viewport = controller.getViewport();
  const interaction = controller.getInteraction();
  const cellCenter = worldToScreen(
    axialToPixel(0, 0, 22, 'flat_top'),
    controller.getScene().camera,
    bridge.canvas.app.screen,
  );
  const pointer = { clientX: cellCenter.x, clientY: cellCenter.y, button: 0 };

  container.dispatch('pointerdown', pointer);
  container.dispatch('pointerup', pointer);
  let selection = controller.getStore().scene.selection;
  const selected = selection.selected_placement_ids.length + selection.selected_cell_keys.length;
  assert.equal(selected, 1, 'click selects one hit placement or cell');

  const cameraBeforeDrag = controller.getScene().camera;
  container.dispatch('pointerdown', pointer);
  container.dispatch('pointermove', { clientX: cellCenter.x + 30, clientY: cellCenter.y + 12 });
  container.dispatch('pointerup', { clientX: cellCenter.x + 30, clientY: cellCenter.y + 12 });
  const cameraAfterDrag = controller.getScene().camera;
  assert.notDeepEqual(cameraAfterDrag.center, cameraBeforeDrag.center);
  assert.deepEqual(controller.getStore().scene.selection, selection, 'drag does not click');

  container.dispatch('pointerdown', { clientX: 1, clientY: 1, button: 0 });
  container.dispatch('pointerup', { clientX: 1, clientY: 1, button: 0 });
  selection = controller.getStore().scene.selection;
  assert.equal(selection.selected_placement_ids.length, 0);
  assert.equal(selection.selected_cell_keys.length, 0);

  container.dispatch('pointerdown', { clientX: cellCenter.x, clientY: cellCenter.y, button: 2 });
  container.dispatch('pointerup', { clientX: cellCenter.x, clientY: cellCenter.y, button: 2 });
  assert.equal(controller.getStore().scene.selection.selected_placement_ids.length, 0);

  container.dispatch('pointerdown', pointer);
  container.dispatch('pointermove', { clientX: cellCenter.x + 5, clientY: cellCenter.y });
  container.dispatch('pointerleave', {});
  container.dispatch('pointerup', { clientX: cellCenter.x + 5, clientY: cellCenter.y });
  assert.equal(controller.getStore().scene.selection.selected_placement_ids.length, 0);

  const beforeWheel = controller.getScene().camera;
  let prevented = 0;
  container.dispatch('wheel', {
    clientX: cellCenter.x,
    clientY: cellCenter.y,
    deltaY: -100,
    preventDefault() { prevented += 1; },
  });
  assert.equal(prevented, 1);
  const afterWheel = controller.getScene().camera;
  assert.ok(afterWheel.zoom > beforeWheel.zoom);
  assert.equal(controller.getStore().scene.capabilities.zoom, true);
  assert.ok(viewport);
  assert.equal(typeof interaction.handleWheel, 'function');
  assertEqualCameraTransform(bridge, controller, calls);
});

test('bridge wheel events clamp at zoom bounds without throwing', async () => {
  const { bridge, container } = createHarness();
  await bridge.renderRoomAsync(analysisRoom());
  const controller = bridge._controller;
  bridge.scaleBy(1e6);
  assert.equal(controller.getScene().camera.zoom, 100);

  const events = [];
  const dispatchWheel = (deltaY) => container.dispatch('wheel', {
    clientX: 400,
    clientY: 300,
    deltaY,
    preventDefault() { events.push(deltaY); },
  });
  dispatchWheel(-10000);
  assert.equal(controller.getScene().camera.zoom, 100);
  dispatchWheel(10000);
  assert.ok(Math.abs(controller.getScene().camera.zoom - 0.01) < 1e-9);
  dispatchWheel(10000);
  assert.equal(controller.getScene().camera.zoom, 0.01);
  dispatchWheel(0);
  dispatchWheel(Number.NaN);
  assert.equal(controller.getScene().camera.zoom, 0.01);
  assert.equal(events.length, 5, 'wheel default is always suppressed');
});

test('bridge resize updates viewport and disconnects observer on destroy', async () => {
  const observed = [];
  const previousObserver = globalThis.ResizeObserver;
  globalThis.ResizeObserver = class {
    constructor(callback) {
      this.callback = callback;
      this.disconnected = false;
      observed.push(this);
    }
    observe(element) { this.element = element; }
    disconnect() { this.disconnected = true; }
  };
  try {
    const container = containerElement({ width: 800, height: 600 });
    const { bridge, calls } = createHarness({ container });
    const rendered = await bridge.renderRoomAsync(analysisRoom());
    const controller = rendered.controller;
    assert.equal(observed.length, 1);
    assert.equal(observed[0].element, container);
    assert.equal(calls.resizeToContainer, 0);

    container.rect.width = 900;
    container.rect.height = 500;
    observed[0].callback();
    assert.equal(calls.resizeToContainer, 1);
    assert.deepEqual(controller.getScene().camera.viewport_size, { width: 900, height: 500 });
    assert.deepEqual(bridge.canvas.app.screen, { width: 900, height: 500 });
    assertEqualCameraTransform(bridge, controller, calls);

    observed[0].callback();
    assert.equal(calls.resizeToContainer, 1, 'unchanged size is a no-op');

    bridge.destroy();
    assert.equal(observed[0].disconnected, true);
  } finally {
    if (previousObserver === undefined) delete globalThis.ResizeObserver;
    else globalThis.ResizeObserver = previousObserver;
  }
});

test('bridge destroy removes DOM listeners, is idempotent, and blocks renders', async () => {
  const { bridge, container, calls } = createHarness();
  const rendered = await bridge.renderRoomAsync(analysisRoom());
  const controller = rendered.controller;
  const types = container.listenerTypes().sort();
  assert.deepEqual(types, [
    'pointercancel', 'pointerdown', 'pointerleave', 'pointermove', 'pointerup', 'wheel',
  ]);
  assert.ok(container.listenerCount() >= 6);

  bridge.destroy();
  assert.equal(container.listenerCount(), 0);
  assert.deepEqual([...new Set(container.removed)].sort(), types);
  assert.equal(calls.destroy, 1);
  await new Promise((resolve) => setTimeout(resolve, 0));
  assert.equal(controller.state, 'disposed');
  bridge.destroy();
  assert.equal(calls.destroy, 1);
  assert.throws(() => bridge.renderRoom({}), /after destroy/);
  assert.equal(bridge.getZoom(), 1);
  assert.equal(bridge.zoomIn(), 1);
  assert.equal(bridge.fit(), undefined);
  assert.equal(bridge.reset(), undefined);
});

test('bridge destroy during queued render resolves stale render to null', async () => {
  const { bridge, calls } = createHarness();
  const pending = bridge.renderRoomAsync(analysisRoom());
  bridge.destroy();
  assert.equal(await pending, null);
  assert.equal(calls.setTerrainTextures.length, 0);
  assert.equal(calls.destroy, 1);
});

test('bridge constructor validates options loudly', () => {
  const container = containerElement();
  assert.throws(
    () => new DungeonAnalysisHexCanvasBridge(container, { fetchImpl: 'nope' }),
    /options\.fetchImpl must be a function/,
  );
  assert.throws(
    () => new DungeonAnalysisHexCanvasBridge(container, { assetEndpoint: '' }),
    /options\.assetEndpoint must be a non-empty string/,
  );
  assert.throws(
    () => new DungeonAnalysisHexCanvasBridge(container, { canvasFactory: 'nope' }),
    /options\.canvasFactory must be a function/,
  );
  assert.throws(
    () => new DungeonAnalysisHexCanvasBridge(container, { canvasFactory: () => ({}), fetchImpl: () => {} }),
    /canvas with init\(\)/,
  );
  assert.throws(
    () => new DungeonAnalysisHexCanvasBridge(container, {
      canvasFactory: () => ({ init() {}, app: null }),
      fetchImpl: () => {},
    }),
    /HexCanvas failed to initialize/,
  );
  assert.throws(
    () => new DungeonAnalysisHexCanvasBridge(container, { wheelSensitivity: 0 }),
    /options\.wheelSensitivity must be a finite number > 0/,
  );
  assert.throws(
    () => new DungeonAnalysisHexCanvasBridge(container, { assetClient: {} }),
    /options\.assetClient must provide fetchAssets/,
  );
  assert.throws(
    () => new DungeonAnalysisHexCanvasBridge(container, { onRenderError: 'nope' }),
    /options\.onRenderError must be a function/,
  );
  assert.throws(
    () => new DungeonAnalysisHexCanvasBridge(container, {}),
    /PIXI must be loaded/,
  );
});
