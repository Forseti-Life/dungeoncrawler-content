/**
 * Contract tests for js/v2/map/MapViewportController.js and
 * js/v2/map/MapInteractionRouter.js.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
  MapViewportController,
  applyCameraToHexCanvas,
  computeHexCanvasTransform,
  screenToWorld,
  worldToScreen,
} from '../../js/v2/map/MapViewportController.js';
import { MapInteractionRouter } from '../../js/v2/map/MapInteractionRouter.js';
import { MapScene } from '../../js/v2/map/MapScene.js';
import { MapSceneStore } from '../../js/v2/map/MapSceneStore.js';
import { axialToPixel } from '../../js/v2/map/MapGeometry.js';
import { makeScene } from './fixtures.mjs';

const EPS = 1e-9;

function approx(actual, expected, tolerance = 1e-6) {
  assert.ok(
    Math.abs(actual - expected) <= tolerance,
    `expected ${actual} to be within ${tolerance} of ${expected}`,
  );
}

function storeFor(overrides = {}) {
  return new MapSceneStore(makeScene(overrides));
}

function placement(overrides = {}) {
  return {
    placement_id: 'place-1',
    kind: 'object',
    object_ref: 'rock',
    cell_key: 'axial:0,0',
    position: null,
    layer_id: 'objects',
    asset_key: 'object:rock',
    label: null,
    rotation_degrees: 0,
    scale: 1,
    z_order: 0,
    visible: true,
    interactive: true,
    hit_area: { shape: 'circle', width: 32, height: 32 },
    ...overrides,
  };
}

function h3Store() {
  const h3 = '0'.repeat(15);
  return new MapSceneStore(makeScene({
    profile: 'world_map',
    surface_binding: { surface: 'world_map', context_id: 'ctx-1', campaign_id: 7 },
    coordinate_system: {
      domain: 'h3',
      orientation: 'pointy_top',
      hex_size: 32,
      width: null,
      height: null,
    },
    cells: [{
      cell_key: `h3:${h3}`,
      cell_ref: { domain: 'h3', h3 },
      terrain_type: 'grass',
      terrain_asset_key: 'terrain:grass',
      source_asset_key: null,
      label: null,
      visible: true,
      tags: [],
    }],
    placements: [],
  }));
}

test('worldToScreen and screenToWorld round-trip with rotation and zoom', () => {
  const camera = {
    focus: null,
    center: { x: 12, y: -8 },
    zoom: 1.5,
    rotation_degrees: 37,
    fit_mode: 'manual',
    padding: 0,
    viewport_size: { width: 800, height: 600 },
  };
  const screen = worldToScreen({ x: 40, y: 25 }, camera);
  const back = screenToWorld(screen, camera);
  approx(back.x, 40);
  approx(back.y, 25);

  const rotated = {
    ...camera, center: { x: 0, y: 0 }, zoom: 1, rotation_degrees: 90,
  };
  const expected = worldToScreen({ x: 10, y: 0 }, rotated);
  approx(expected.x, 400);
  approx(expected.y, 290);

  assert.throws(
    () => worldToScreen(null, camera),
    /MapViewportController: worldToScreen requires a point object/,
  );
  assert.throws(
    () => worldToScreen({ x: 0, y: 0 }, { ...camera, center: null }),
    /MapViewportController: worldToScreen requires camera\.center to be set/,
  );
  assert.throws(
    () => screenToWorld({ x: 'a', y: 0 }, camera),
    /MapViewportController: point\.x must be a finite number/,
  );
});

test('viewport controller validates constructor and resolves viewport size', () => {
  assert.throws(
    () => new MapViewportController({}),
    /MapViewportController: constructor requires a MapSceneStore/,
  );
  const store = storeFor();
  assert.throws(
    () => new MapViewportController(store, { getViewportSize: 5 }),
    /MapViewportController: options\.getViewportSize must be a function/,
  );
  assert.throws(
    () => new MapViewportController(store, { h3ToAxial: 'x' }),
    /MapViewportController: options\.h3ToAxial must be a function/,
  );

  const fallback = new MapViewportController(store);
  assert.deepEqual(fallback.getViewportSize(), { width: 800, height: 600 });

  const callback = new MapViewportController(store, {
    getViewportSize: () => ({ width: 320, height: 240 }),
  });
  assert.deepEqual(callback.getViewportSize(), { width: 320, height: 240 });

  const elementRect = new MapViewportController(store, {
    viewportElement: { getBoundingClientRect: () => ({ width: 500, height: 400 }) },
  });
  assert.deepEqual(elementRect.getViewportSize(), { width: 500, height: 400 });

  const elementClient = new MapViewportController(store, {
    viewportElement: { clientWidth: 640, clientHeight: 480 },
  });
  assert.deepEqual(elementClient.getViewportSize(), { width: 640, height: 480 });

  const badElement = new MapViewportController(store, {
    viewportElement: {},
  });
  assert.throws(
    () => badElement.getViewportSize(),
    /viewportElement must provide getBoundingClientRect\(\) or clientWidth\/clientHeight/,
  );
});

test('pan, zoom, and rotation computations and applied patches', () => {
  const store = storeFor();
  const viewport = new MapViewportController(store);
  const camera = viewport.getCamera();

  const panned = viewport.computePanCamera(camera, 20, -10, { width: 800, height: 600 });
  assert.deepEqual(panned.center, { x: -20, y: 10 });
  assert.equal(panned.fit_mode, 'manual');
  assert.deepEqual(panned.viewport_size, { width: 800, height: 600 });

  const zoomed = viewport.computeZoomCamera(camera, 2, { x: 400, y: 300 });
  assert.equal(zoomed.zoom, 2);
  assert.deepEqual(zoomed.center, { x: 0, y: 0 });

  assert.throws(
    () => viewport.computeZoomCamera(camera, 0),
    /MapViewportController: zoom factor must be > 0, got 0/,
  );
  assert.throws(
    () => viewport.computeZoomCamera(camera, 1000),
    /zoom 1000 from factor 1000 is outside contract range \[0\.01, 100\]/,
  );
  assert.throws(
    () => viewport.computeZoomCamera(camera, 2, { x: 'a', y: 0 }),
    /anchor\.x must be a finite number/,
  );

  const rotated = viewport.setRotation(45);
  assert.equal(rotated.rotation_degrees, 45);
  assert.equal(rotated.fit_mode, 'manual');
  assert.throws(
    () => viewport.computeRotationCamera(camera, 400),
    /rotation_degrees must be between -360 and 360, got 400/,
  );

  viewport.setRotation(0);
  const beforeRevision = store.revision;
  const appliedPan = viewport.panBy(10, 0);
  assert.equal(store.revision, beforeRevision + 1);
  assert.equal(appliedPan.center.x, -10);

  const appliedZoom = viewport.zoomBy(2);
  assert.equal(appliedZoom.zoom, 2);
  approx(appliedZoom.center.x, -10);

  const padded = viewport.setPadding(12);
  assert.equal(padded.padding, 12);
  assert.equal(padded.fit_mode, 'manual');
  assert.throws(
    () => viewport.setPadding(600),
    /MapViewportController: padding must be between 0 and 512, got 600/,
  );
});

test('fit modes enforce bounds, cells, focus, and manual rejection', () => {
  const noBounds = new MapViewportController(storeFor());
  assert.throws(
    () => noBounds.fitBounds(),
    /MapViewportController: fit_bounds requires scene bounds, but scene\.bounds is null/,
  );

  const store = storeFor({
    bounds: { min_x: -64, min_y: -64, max_x: 64, max_y: 64 },
  });
  const viewport = new MapViewportController(store);

  const fitted = viewport.fitBounds();
  assert.equal(fitted.fit_mode, 'fit_bounds');
  assert.deepEqual(fitted.center, { x: 0, y: 0 });
  assert.ok(fitted.zoom > 0 && fitted.zoom <= 100);

  assert.throws(
    () => viewport.fitBounds({ padding: 600 }),
    /padding must be between 0 and 512, got 600/,
  );
  assert.throws(
    () => viewport.fitBounds({ rotation_degrees: 400 }),
    /rotation_degrees must be between -360 and 360, got 400/,
  );
  assert.throws(
    () => viewport.fitBounds({ viewportSize: { width: 0, height: 600 } }),
    /viewportSize must be positive to fit camera, got 0x600/,
  );

  const fittedCells = viewport.fitCells(['axial:0,0']);
  assert.equal(fittedCells.fit_mode, 'fit_cells');
  assert.throws(
    () => viewport.fitCells(['axial:9,9']),
    /MapViewportController: fit_cells references unknown cell "axial:9,9"/,
  );
  assert.throws(
    () => viewport.fitCells([]),
    /MapViewportController: fit_cells requires a non-empty array of cell keys/,
  );

  assert.throws(
    () => viewport.fitActiveCell(),
    /MapViewportController: fit_active_cell requires camera\.focus to be set/,
  );

  const focusedStore = storeFor({
    bounds: { min_x: -64, min_y: -64, max_x: 64, max_y: 64 },
    camera: {
      focus: 'axial:0,0',
      center: { x: 0, y: 0 },
      zoom: 1,
      rotation_degrees: 0,
      fit_mode: 'manual',
      padding: 0,
      viewport_size: { width: 800, height: 600 },
    },
  });
  const focusedViewport = new MapViewportController(focusedStore);
  const active = focusedViewport.fitActiveCell();
  assert.equal(active.fit_mode, 'fit_active_cell');
  assert.equal(active.focus, 'axial:0,0');

  const viaMode = focusedViewport.fit('fit_cells', { cells: ['axial:0,0'] });
  assert.equal(viaMode.fit_mode, 'fit_cells');

  assert.throws(
    () => focusedViewport.fit('manual'),
    /MapViewportController: fit\("manual"\) is invalid; use applyCamera\(\), panBy\(\), zoomBy\(\), or setRotation\(\)/,
  );
  assert.throws(
    () => focusedViewport.fit('bogus'),
    /MapViewportController: unsupported fit mode "bogus"/,
  );
});

test('handleResize validates sizes, short-circuits zero viewport, and reapplies fit', () => {
  const store = storeFor({
    bounds: { min_x: -64, min_y: -64, max_x: 64, max_y: 64 },
  });
  const viewport = new MapViewportController(store);

  const resized = viewport.handleResize(640, 480);
  assert.deepEqual(resized.viewport_size, { width: 640, height: 480 });

  const zero = viewport.handleResize(0, 480);
  assert.deepEqual(zero.viewport_size, { width: 0, height: 480 });

  assert.throws(
    () => viewport.handleResize(-1, 480),
    /MapViewportController: viewport size must be >= 0, got -1x480/,
  );
  assert.throws(
    () => viewport.handleResize(NaN, 480),
    /MapViewportController: width must be a finite number/,
  );

  viewport.fitBounds({ viewportSize: { width: 800, height: 600 } });
  const refit = viewport.handleResize(400, 300);
  assert.equal(refit.fit_mode, 'fit_bounds');
  assert.deepEqual(refit.viewport_size, { width: 400, height: 300 });
  assert.ok(refit.zoom < 100);

  viewport.fitCells(['axial:0,0'], { viewportSize: { width: 800, height: 600 } });
  const refitCells = viewport.handleResize(200, 200);
  assert.equal(refitCells.fit_mode, 'fit_cells');
  assert.deepEqual(refitCells.viewport_size, { width: 200, height: 200 });
});

test('H3 scenes require explicit conversion callbacks', () => {
  const store = h3Store();
  const viewport = new MapViewportController(store);
  assert.throws(
    () => viewport.fitCells(),
    /MapViewportController: H3 scene requires options\.h3ToAxial for cell geometry\/fit operations/,
  );
  const router = new MapInteractionRouter(store);
  assert.throws(
    () => router.hitTestWorldCell({ x: 0, y: 0 }),
    /MapInteractionRouter: H3 hit testing requires options\.axialToH3/,
  );

  const converted = new MapViewportController(store, {
    h3ToAxial: () => ({ q: 0, r: 0 }),
  });
  const fitted = converted.fitCells();
  assert.equal(fitted.fit_mode, 'fit_cells');
});

test('router constructor validation and hit testing precedence', () => {
  const store = storeFor({
    placements: [
      placement({ placement_id: 'obj-low', z_order: 0 }),
      placement({ placement_id: 'obj-high', z_order: 5 }),
      placement({
        placement_id: 'lbl-1',
        kind: 'label',
        object_ref: null,
        layer_id: 'labels',
        asset_key: null,
        label: 'Keep',
        z_order: 0,
      }),
      placement({
        placement_id: 'mkr-1',
        kind: 'marker',
        object_ref: null,
        layer_id: 'overlays',
        asset_key: null,
        z_order: 0,
        position: { x: 0, y: 0 },
      }),
    ],
  });

  assert.throws(
    () => new MapInteractionRouter({}),
    /MapInteractionRouter: constructor requires a MapSceneStore/,
  );
  assert.throws(
    () => new MapInteractionRouter(store, { wheelSensitivity: 0 }),
    /options\.wheelSensitivity must be a finite number > 0, got 0/,
  );

  const router = new MapInteractionRouter(store);
  const top = router.hitTestWorld({ x: 0, y: 0 });
  assert.equal(top.placement.placement_id, 'mkr-1');
  assert.equal(top.cell.cell_key, 'axial:0,0');

  const noTop = storeFor({
    placements: [
      placement({ placement_id: 'obj-low', z_order: 0 }),
      placement({ placement_id: 'obj-high', z_order: 5 }),
    ],
  });
  const noTopRouter = new MapInteractionRouter(noTop);
  assert.equal(
    noTopRouter.hitTestWorld({ x: 0, y: 0 }).placement.placement_id,
    'obj-high',
  );

  const hiddenStore = storeFor({
    placements: [
      placement({ placement_id: 'hidden', visible: false }),
    ],
  });
  const hiddenRouter = new MapInteractionRouter(hiddenStore);
  assert.equal(hiddenRouter.hitTestWorld({ x: 0, y: 0 }).placement, null);

  const layers = makeScene().layers.map((layer) => (
    layer.id === 'objects' ? { ...layer, interactive: false } : layer
  ));
  const raw = makeScene();
  raw.layers = layers;
  const nonInteractiveStore = new MapSceneStore(new MapScene(raw));
  const nonInteractiveRouter = new MapInteractionRouter(nonInteractiveStore);
  assert.equal(nonInteractiveRouter.hitTestWorld({ x: 0, y: 0 }).placement, null);

  const screenHit = router.hitTest({ x: 400, y: 300 });
  assert.deepEqual(screenHit.screen, { x: 400, y: 300 });
  approx(screenHit.world.x, 0);
  approx(screenHit.world.y, 0);
  assert.equal(screenHit.placement.placement_id, 'mkr-1');
});

test('hit areas honor shape, rotation, scale, and cell anchors', () => {
  const rotatedRect = storeFor({
    placements: [placement({
      placement_id: 'rect-1',
      position: { x: 0, y: 0 },
      cell_key: null,
      rotation_degrees: 90,
      hit_area: { shape: 'rect', width: 40, height: 20 },
    })],
  });
  const rectRouter = new MapInteractionRouter(rotatedRect);
  assert.equal(
    rectRouter.hitTestWorld({ x: 0, y: 15 }).placement.placement_id,
    'rect-1',
  );
  assert.equal(rectRouter.hitTestWorld({ x: 15, y: 0 }).placement, null);

  const scaledCircle = storeFor({
    placements: [placement({
      placement_id: 'circle-1',
      position: { x: 0, y: 0 },
      cell_key: null,
      scale: 2,
      hit_area: { shape: 'circle', width: 32, height: 32 },
    })],
  });
  const circleRouter = new MapInteractionRouter(scaledCircle);
  assert.equal(
    circleRouter.hitTestWorld({ x: 30, y: 0 }).placement.placement_id,
    'circle-1',
  );
  assert.equal(circleRouter.hitTestWorld({ x: 35, y: 0 }).placement, null);

  const hexStore = storeFor({
    placements: [placement({
      placement_id: 'hex-1',
      position: { x: 0, y: 0 },
      cell_key: null,
      hit_area: { shape: 'hex', width: 64, height: 64 },
    })],
  });
  const hexRouter = new MapInteractionRouter(hexStore);
  assert.equal(
    hexRouter.hitTestWorld({ x: 0, y: 32 }).placement.placement_id,
    'hex-1',
  );
  assert.equal(hexRouter.hitTestWorld({ x: 32, y: 32 }).placement, null);

  const cellAnchor = storeFor({
    placements: [placement({
      placement_id: 'anchor-1',
      cell_key: 'axial:0,0',
      position: null,
      hit_area: { shape: 'circle', width: 32, height: 32 },
    })],
  });
  const anchorRouter = new MapInteractionRouter(cellAnchor);
  const center = axialToPixel(0, 0, 32, 'pointy_top');
  assert.equal(
    anchorRouter.hitTestWorld(center).placement.placement_id,
    'anchor-1',
  );
});

test('click, additive selection, hover, and clear lifecycle', () => {
  const store = storeFor();
  const router = new MapInteractionRouter(store);

  const clicked = router.handleClick({ x: 400, y: 300 });
  assert.equal(clicked.changed, true);
  assert.deepEqual(clicked.selection.selected_placement_ids, ['obj-1']);
  assert.deepEqual(clicked.selection.selected_cell_keys, []);

  const additiveOff = router.handleClick({ x: 400, y: 300 }, { additive: true });
  assert.deepEqual(additiveOff.selection.selected_placement_ids, []);

  const cellSelect = router.selectCell('axial:0,0');
  assert.deepEqual(cellSelect.selected_cell_keys, ['axial:0,0']);
  const cellAdd = router.selectCell('axial:0,0', { additive: true });
  assert.deepEqual(cellAdd.selected_cell_keys, []);

  const placementSelect = router.selectPlacement('obj-1');
  assert.deepEqual(placementSelect.selected_placement_ids, ['obj-1']);
  assert.deepEqual(placementSelect.selected_cell_keys, []);

  const cleared = router.clearSelection();
  assert.deepEqual(cleared.selected_placement_ids, []);

  const hovered = router.hoverAt({ x: 400, y: 300 });
  assert.equal(hovered.selection.hovered_cell_key, 'axial:0,0');
  assert.equal(hovered.selection.hovered_placement_id, 'obj-1');
  assert.equal(hovered.changed, true);

  const clearedHover = router.clearHover();
  assert.equal(clearedHover.selection.hovered_cell_key, null);
  assert.equal(clearedHover.selection.hovered_placement_id, null);

  const emptyClick = router.handleClick({ x: 10, y: 10 });
  assert.equal(emptyClick.hit.cell, null);
  assert.deepEqual(emptyClick.selection.selected_placement_ids, []);

  assert.throws(
    () => router.selectCell('axial:9,9'),
    /MapInteractionRouter: selectCell references unknown cell "axial:9,9"/,
  );
  assert.throws(
    () => router.selectPlacement('missing'),
    /MapInteractionRouter: selectPlacement references unknown placement "missing"/,
  );
  assert.throws(
    () => router.selectPlacement('obj-1', { additive: 'yes' }),
    /MapInteractionRouter: options\.additive must be a boolean/,
  );
});

test('pointer drag, wheel zoom, and capability gates', () => {
  const store = storeFor();
  const viewport = new MapViewportController(store);
  const router = new MapInteractionRouter(store, { viewportController: viewport });

  assert.deepEqual(router.handlePointerDown({ x: 400, y: 300 }), { dragging: true });
  assert.equal(router.getDragState().active, true);

  const moved = router.handlePointerMove({ x: 410, y: 300 });
  assert.equal(moved.type, 'pan');
  assert.equal(moved.moved, true);
  approx(moved.camera.center.x, -10);

  const up = router.handlePointerUp({ x: 410, y: 300 });
  assert.deepEqual(up, { type: 'pointerup', dragged: true });
  assert.equal(router.getDragState().active, false);

  const nonPrimary = router.handlePointerDown({ x: 0, y: 0 }, { button: 2 });
  assert.deepEqual(nonPrimary, { dragging: false, reason: 'non_primary_button' });

  const sensitivity = 0.0015;
  const before = store.revision;
  const wheel = router.handleWheel({ x: 400, y: 300 }, 200);
  assert.equal(wheel.changed, true);
  assert.equal(store.revision, before + 1);
  approx(wheel.camera.zoom, Math.exp(-200 * sensitivity));

  const wheelZero = router.handleWheel({ x: 400, y: 300 }, 0);
  assert.equal(wheelZero.changed, false);
  assert.equal(store.revision, before + 1);

  const pending = router.handlePointerDown({ x: 100, y: 100 });
  assert.equal(pending.dragging, true);
  const leave = router.handlePointerLeave();
  assert.equal(leave.type, 'pointerleave');
  assert.equal(router.getDragState().active, false);

  const noPanStore = storeFor({ capabilities: { pan: false } });
  const noPanRouter = new MapInteractionRouter(noPanStore, {
    viewportController: new MapViewportController(noPanStore),
  });
  assert.deepEqual(
    noPanRouter.handlePointerDown({ x: 0, y: 0 }),
    { dragging: false, reason: 'capability_disabled' },
  );
  assert.throws(
    () => noPanRouter.panBy(10, 0),
    /MapInteractionRouter: pan is disabled by scene capabilities/,
  );

  const noZoomStore = storeFor({ capabilities: { zoom: false } });
  const noZoomRouter = new MapInteractionRouter(noZoomStore, {
    viewportController: new MapViewportController(noZoomStore),
  });
  assert.throws(
    () => noZoomRouter.zoomBy(2),
    /MapInteractionRouter: zoom is disabled by scene capabilities/,
  );
  assert.throws(
    () => noZoomRouter.handleWheel({ x: 0, y: 0 }, 100),
    /MapInteractionRouter: zoom is disabled by scene capabilities/,
  );
});

test('drag pan without a viewport controller fails loudly', () => {
  const store = storeFor();
  const router = new MapInteractionRouter(store);
  router.handlePointerDown({ x: 10, y: 10 });
  assert.throws(
    () => router.handlePointerMove({ x: 20, y: 10 }),
    /MapInteractionRouter: pan drag requires options\.viewportController/,
  );
  assert.throws(
    () => router.panBy(1, 1),
    /MapInteractionRouter: panBy requires options\.viewportController/,
  );
  assert.equal(EPS > 0, true);
});

test('applyCameraToHexCanvas matches worldToScreen for arbitrary cameras', () => {
  const viewport = { width: 800, height: 600 };
  const cameras = [
    { center: { x: 0, y: 0 }, zoom: 1, rotation_degrees: 0 },
    { center: { x: 12, y: -8 }, zoom: 1.5, rotation_degrees: 37 },
    { center: { x: -140, y: 260 }, zoom: 0.4, rotation_degrees: -125 },
    { center: { x: 5, y: 5 }, zoom: 3.25, rotation_degrees: 180 },
  ];
  for (const camera of cameras) {
    const state = { x: 0, y: 0, scale: 1, rotation: 0, calls: [] };
    const fakeCanvas = {
      app: { screen: viewport },
      setWorldPosition(x, y) {
        state.x = x;
        state.y = y;
        state.calls.push('position');
      },
      setWorldScale(scale) {
        state.scale = scale;
        state.calls.push('scale');
      },
      setWorldRotation(rotation) {
        state.rotation = rotation;
        state.calls.push('rotation');
      },
    };
    const transform = applyCameraToHexCanvas(fakeCanvas, camera);
    assert.deepEqual(state.calls, ['rotation', 'scale', 'position']);
    assert.equal(transform.scale, camera.zoom);
    for (const local of [{ x: 0, y: 0 }, { x: 100, y: -40 }, { x: -75, y: 120 }]) {
      const expected = worldToScreen(local, camera, viewport);
      const cos = Math.cos(state.rotation);
      const sin = Math.sin(state.rotation);
      const rendered = {
        x: state.x + state.scale * (local.x * cos - local.y * sin),
        y: state.y + state.scale * (local.x * sin + local.y * cos),
      };
      approx(rendered.x, expected.x);
      approx(rendered.y, expected.y);
    }
  }
});

test('applyCameraToHexCanvas resolves viewport and validates inputs', () => {
  const camera = {
    center: { x: 12, y: -8 },
    zoom: 1.5,
    rotation_degrees: 37,
    viewport_size: { width: 640, height: 480 },
  };
  assert.equal(
    computeHexCanvasTransform(camera).viewport_size.width,
    640,
  );
  const fakeCanvas = {
    app: { screen: { width: 1024, height: 768 } },
    setWorldPosition() {},
    setWorldScale() {},
    setWorldRotation() {},
  };
  assert.equal(applyCameraToHexCanvas(fakeCanvas, camera).viewport_size.width, 1024);
  assert.equal(
    applyCameraToHexCanvas(fakeCanvas, camera, { width: 200, height: 100 }).viewport_size.height,
    100,
  );
  assert.throws(
    () => applyCameraToHexCanvas(null, camera),
    /MapViewportController: applyCameraToHexCanvas requires a canvas with setWorldPosition\(\), setWorldScale\(\), and setWorldRotation\(\)/,
  );
  assert.throws(
    () => computeHexCanvasTransform({ ...camera, zoom: 0 }),
    /MapViewportController: camera\.zoom must be > 0/,
  );
  assert.throws(
    () => computeHexCanvasTransform({ zoom: 1, rotation_degrees: 0 }),
    /MapViewportController: computeHexCanvasTransform requires camera\.center to be set/,
  );
});
