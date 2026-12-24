/**
 * @file Camera pan/zoom/fit controller operating on MapScene.camera.
 *
 * Pure camera computations are exposed as compute* methods and exported
 * transform helpers; actions commit camera changes through MapSceneStore
 * using map-scene-patch-v1 set_camera patches with source "viewport".
 * No DOM events are bound here; viewport size comes from callbacks, a
 * viewport element, or scene.camera.viewport_size.
 */

import {
  cellKeyBounds,
  cellsBounds,
  fitBounds as computeFitBoundsResult,
} from './MapGeometry.js';
import { MapPatchBuilder } from './MapPatchBuilder.js';

const MIN_ZOOM = 0.01;
const MAX_ZOOM = 100;
const MIN_PADDING = 0;
const MAX_PADDING = 512;

function fail(message) {
  throw new Error(`MapViewportController: ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function assertFiniteNumber(value, label) {
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    fail(`${label} must be a finite number, got ${String(value)}`);
  }
}

function assertViewportSize(size, label = 'viewportSize') {
  if (!isPlainObject(size)) {
    fail(`${label} must be an object with width and height`);
  }
  assertFiniteNumber(size.width, `${label}.width`);
  assertFiniteNumber(size.height, `${label}.height`);
  if (size.width < 0 || size.height < 0) {
    fail(`${label} width and height must be >= 0, got ${size.width}x${size.height}`);
  }
  return { width: size.width, height: size.height };
}

function assertPositiveViewportSize(size, label = 'viewportSize') {
  const validated = assertViewportSize(size, label);
  if (validated.width <= 0 || validated.height <= 0) {
    fail(`${label} must be positive to fit camera, got ${validated.width}x${validated.height}`);
  }
  return validated;
}

function unrotateVector(x, y, rotationDegrees) {
  const rad = (rotationDegrees * Math.PI) / 180;
  const cos = Math.cos(rad);
  const sin = Math.sin(rad);
  return {
    x: x * cos - y * sin,
    y: x * sin + y * cos,
  };
}

function composeCamera(baseCamera, overrides) {
  const center = overrides.center !== undefined ? overrides.center : baseCamera.center;
  const focus = overrides.focus !== undefined ? overrides.focus : baseCamera.focus;
  return {
    focus: focus === null ? null : focus,
    center: center === null ? null : { x: center.x, y: center.y },
    zoom: overrides.zoom !== undefined ? overrides.zoom : baseCamera.zoom,
    rotation_degrees: overrides.rotation_degrees !== undefined
      ? overrides.rotation_degrees
      : baseCamera.rotation_degrees,
    fit_mode: overrides.fit_mode !== undefined ? overrides.fit_mode : baseCamera.fit_mode,
    padding: overrides.padding !== undefined ? overrides.padding : baseCamera.padding,
    viewport_size: overrides.viewport_size !== undefined
      ? { width: overrides.viewport_size.width, height: overrides.viewport_size.height }
      : {
        width: baseCamera.viewport_size.width,
        height: baseCamera.viewport_size.height,
      },
  };
}

/**
 * Convert a world point to viewport screen pixels.
 *
 * Transform convention: screen = rotate(world - camera.center, -rotation) *
 * zoom + viewport/2. rotation_degrees rotates the displayed world clockwise.
 *
 * @param {{x: number, y: number}} point World-space point.
 * @param {object} camera MapScene camera.
 * @param {{width: number, height: number}} [viewportSize] Defaults to camera.viewport_size.
 * @returns {{x: number, y: number}}
 */
export function worldToScreen(point, camera, viewportSize = null) {
  if (!isPlainObject(point)) {
    fail('worldToScreen requires a point object');
  }
  assertFiniteNumber(point.x, 'point.x');
  assertFiniteNumber(point.y, 'point.y');
  if (!isPlainObject(camera) || !isPlainObject(camera.center)) {
    fail('worldToScreen requires camera.center to be set');
  }
  const size = assertViewportSize(viewportSize || camera.viewport_size, 'viewportSize');
  const dx = point.x - camera.center.x;
  const dy = point.y - camera.center.y;
  const rad = (camera.rotation_degrees * Math.PI) / 180;
  const cos = Math.cos(rad);
  const sin = Math.sin(rad);
  return {
    x: (dx * cos + dy * sin) * camera.zoom + size.width / 2,
    y: (-dx * sin + dy * cos) * camera.zoom + size.height / 2,
  };
}

/**
 * Convert viewport screen pixels to a world point.
 *
 * @param {{x: number, y: number}} point Screen-space point in viewport pixels.
 * @param {object} camera MapScene camera.
 * @param {{width: number, height: number}} [viewportSize] Defaults to camera.viewport_size.
 * @returns {{x: number, y: number}}
 */
export function screenToWorld(point, camera, viewportSize = null) {
  if (!isPlainObject(point)) {
    fail('screenToWorld requires a point object');
  }
  assertFiniteNumber(point.x, 'point.x');
  assertFiniteNumber(point.y, 'point.y');
  if (!isPlainObject(camera) || !isPlainObject(camera.center)) {
    fail('screenToWorld requires camera.center to be set');
  }
  const size = assertViewportSize(viewportSize || camera.viewport_size, 'viewportSize');
  const ux = (point.x - size.width / 2) / camera.zoom;
  const uy = (point.y - size.height / 2) / camera.zoom;
  const world = unrotateVector(ux, uy, camera.rotation_degrees);
  return {
    x: camera.center.x + world.x,
    y: camera.center.y + world.y,
  };
}

/**
 * Compute the world-layer transform that makes a HexCanvas render a MapScene
 * camera. HexCanvas world layers are anchored at the viewport center, so:
 *   screen = layer.position + zoom * rotate(local, layer.rotation)
 * must equal worldToScreen(local, camera).
 *
 * @param {object} camera MapScene camera.
 * @param {{width: number, height: number}} viewportSize Positive renderer size.
 * @returns {{scale: number, rotation_radians: number, position: {x: number, y: number}, viewport_size: {width: number, height: number}}}
 */
export function computeHexCanvasTransform(camera, viewportSize) {
  if (!isPlainObject(camera) || !isPlainObject(camera.center)) {
    fail('computeHexCanvasTransform requires camera.center to be set');
  }
  assertFiniteNumber(camera.center.x, 'camera.center.x');
  assertFiniteNumber(camera.center.y, 'camera.center.y');
  assertFiniteNumber(camera.zoom, 'camera.zoom');
  if (camera.zoom <= 0) {
    fail(`camera.zoom must be > 0, got ${String(camera.zoom)}`);
  }
  assertFiniteNumber(camera.rotation_degrees, 'camera.rotation_degrees');
  const size = assertPositiveViewportSize(
    viewportSize || camera.viewport_size,
    'viewportSize',
  );
  const rad = (camera.rotation_degrees * Math.PI) / 180;
  const cos = Math.cos(rad);
  const sin = Math.sin(rad);
  const { x: cx, y: cy } = camera.center;
  return {
    scale: camera.zoom,
    rotation_radians: -rad,
    position: {
      x: size.width / 2 - camera.zoom * (cx * cos + cy * sin),
      y: size.height / 2 - camera.zoom * (-cx * sin + cy * cos),
    },
    viewport_size: size,
  };
}

/**
 * Apply a MapScene camera to a HexCanvas-like renderer.
 *
 * @param {{setWorldPosition: Function, setWorldScale: Function, setWorldRotation: Function, app?: {screen?: {width: number, height: number}}}} hexCanvas
 * @param {object} camera MapScene camera.
 * @param {{width: number, height: number}} [viewportSize] Defaults to hexCanvas.app.screen, then camera.viewport_size.
 * @returns {{scale: number, rotation_radians: number, position: {x: number, y: number}, viewport_size: {width: number, height: number}}}
 */
export function applyCameraToHexCanvas(hexCanvas, camera, viewportSize = null) {
  if (
    !hexCanvas
    || typeof hexCanvas.setWorldPosition !== 'function'
    || typeof hexCanvas.setWorldScale !== 'function'
    || typeof hexCanvas.setWorldRotation !== 'function'
  ) {
    fail('applyCameraToHexCanvas requires a canvas with setWorldPosition(), setWorldScale(), and setWorldRotation()');
  }
  let resolvedSize = viewportSize;
  if (resolvedSize === null && isPlainObject(hexCanvas.app) && isPlainObject(hexCanvas.app.screen)) {
    const screen = hexCanvas.app.screen;
    if (screen.width > 0 && screen.height > 0) {
      resolvedSize = { width: screen.width, height: screen.height };
    }
  }
  const transform = computeHexCanvasTransform(camera, resolvedSize);
  hexCanvas.setWorldRotation(transform.rotation_radians);
  hexCanvas.setWorldScale(transform.scale);
  hexCanvas.setWorldPosition(transform.position.x, transform.position.y);
  return transform;
}

/**
 * Pan, zoom, and fit controller bound to a MapSceneStore.
 */
export class MapViewportController {
  /**
   * @param {import('./MapSceneStore.js').MapSceneStore} store
   * @param {object} [options]
   * @param {() => {width: number, height: number}} [options.getViewportSize]
   * @param {{getBoundingClientRect?: Function, clientWidth?: number, clientHeight?: number}} [options.viewportElement]
   * @param {(h3Index: string) => {q: number, r: number}} [options.h3ToAxial] Required for H3 fit/focus.
   */
  constructor(store, options = {}) {
    if (!store || !store.scene || typeof store.applyPatch !== 'function') {
      fail('constructor requires a MapSceneStore');
    }
    if (!isPlainObject(options)) {
      fail('constructor options must be an object');
    }
    if (options.getViewportSize !== undefined && typeof options.getViewportSize !== 'function') {
      fail('options.getViewportSize must be a function');
    }
    if (options.h3ToAxial !== undefined && typeof options.h3ToAxial !== 'function') {
      fail('options.h3ToAxial must be a function');
    }
    this._store = store;
    this._getViewportSize = options.getViewportSize || null;
    this._viewportElement = options.viewportElement || null;
    this._h3ToAxial = options.h3ToAxial || null;
    this._lastFitCells = null;
  }

  /** @returns {import('./MapSceneStore.js').MapSceneStore} */
  get store() {
    return this._store;
  }

  /** @returns {Readonly<object>} Current scene camera. */
  getCamera() {
    return this._store.scene.camera;
  }

  /**
   * Resolve current viewport size from callback, element, or scene camera.
   *
   * @returns {{width: number, height: number}}
   */
  getViewportSize() {
    if (this._getViewportSize) {
      const size = this._getViewportSize();
      return assertViewportSize(size, 'getViewportSize() result');
    }
    if (this._viewportElement) {
      const element = this._viewportElement;
      if (typeof element.getBoundingClientRect === 'function') {
        const rect = element.getBoundingClientRect();
        if (!isPlainObject(rect)) {
          fail('viewportElement.getBoundingClientRect() must return a rect object');
        }
        return assertViewportSize(
          { width: rect.width, height: rect.height },
          'viewportElement rect',
        );
      }
      if (
        typeof element.clientWidth === 'number'
        && typeof element.clientHeight === 'number'
      ) {
        return assertViewportSize(
          { width: element.clientWidth, height: element.clientHeight },
          'viewportElement client size',
        );
      }
      fail('viewportElement must provide getBoundingClientRect() or clientWidth/clientHeight');
    }
    return assertViewportSize(this._store.scene.camera.viewport_size, 'camera.viewport_size');
  }

  _h3Options() {
    if (this._store.scene.coordinateSystem.domain === 'h3' && !this._h3ToAxial) {
      fail('H3 scene requires options.h3ToAxial for cell geometry/fit operations');
    }
    return this._h3ToAxial ? { h3ToAxial: this._h3ToAxial } : {};
  }

  _resolveViewportOverride(options) {
    if (options.viewportSize !== undefined) {
      return assertViewportSize(options.viewportSize, 'options.viewportSize');
    }
    return this.getViewportSize();
  }

  _validatePadding(padding) {
    assertFiniteNumber(padding, 'padding');
    if (padding < MIN_PADDING || padding > MAX_PADDING) {
      fail(`padding must be between ${MIN_PADDING} and ${MAX_PADDING}, got ${padding}`);
    }
    return padding;
  }

  _validateRotation(degrees) {
    assertFiniteNumber(degrees, 'rotation_degrees');
    if (degrees < -360 || degrees > 360) {
      fail(`rotation_degrees must be between -360 and 360, got ${degrees}`);
    }
    return degrees;
  }

  /**
   * Pure computation: pan camera by screen-space pixel deltas.
   *
   * Positive deltaX/deltaY move content with the pointer drag, shifting camera
   * center by the opposite world-space vector.
   *
   * @param {object} camera
   * @param {number} deltaX
   * @param {number} deltaY
   * @param {{width: number, height: number}} [viewportSize]
   * @returns {object} Next camera object (not applied).
   */
  computePanCamera(camera, deltaX, deltaY, viewportSize = null) {
    if (!isPlainObject(camera) || !isPlainObject(camera.center)) {
      fail('computePanCamera requires camera.center to be set');
    }
    assertFiniteNumber(deltaX, 'deltaX');
    assertFiniteNumber(deltaY, 'deltaY');
    const size = viewportSize
      ? assertViewportSize(viewportSize, 'viewportSize')
      : this.getViewportSize();
    const worldDelta = unrotateVector(deltaX, deltaY, camera.rotation_degrees);
    const center = {
      x: camera.center.x - worldDelta.x / camera.zoom,
      y: camera.center.y - worldDelta.y / camera.zoom,
    };
    return composeCamera(camera, {
      center,
      fit_mode: 'manual',
      viewport_size: size,
    });
  }

  /**
   * Pure computation: zoom camera by a multiplier, preserving an anchor point.
   *
   * @param {object} camera
   * @param {number} factor Multiplicative zoom factor (> 0).
   * @param {{x: number, y: number}|null} [anchor] Screen-space anchor; viewport center when null.
   * @param {{width: number, height: number}} [viewportSize]
   * @returns {object} Next camera object (not applied).
   */
  computeZoomCamera(camera, factor, anchor = null, viewportSize = null) {
    if (!isPlainObject(camera)) {
      fail('computeZoomCamera requires a camera object');
    }
    assertFiniteNumber(factor, 'zoom factor');
    if (factor <= 0) {
      fail(`zoom factor must be > 0, got ${factor}`);
    }
    const newZoom = camera.zoom * factor;
    if (newZoom < MIN_ZOOM || newZoom > MAX_ZOOM) {
      fail(
        `zoom ${newZoom} from factor ${factor} is outside contract range `
        + `[${MIN_ZOOM}, ${MAX_ZOOM}]`,
      );
    }
    const size = viewportSize
      ? assertViewportSize(viewportSize, 'viewportSize')
      : this.getViewportSize();
    let center = camera.center;
    if (anchor !== null && anchor !== undefined) {
      if (!isPlainObject(anchor)) {
        fail('zoom anchor must be an object with x and y');
      }
      assertFiniteNumber(anchor.x, 'anchor.x');
      assertFiniteNumber(anchor.y, 'anchor.y');
      if (!isPlainObject(camera.center)) {
        fail('computeZoomCamera with anchor requires camera.center to be set');
      }
      const worldAnchor = screenToWorld(anchor, camera, size);
      const offset = unrotateVector(
        (anchor.x - size.width / 2) / newZoom,
        (anchor.y - size.height / 2) / newZoom,
        camera.rotation_degrees,
      );
      center = {
        x: worldAnchor.x - offset.x,
        y: worldAnchor.y - offset.y,
      };
    }
    return composeCamera(camera, {
      center,
      zoom: newZoom,
      fit_mode: 'manual',
      viewport_size: size,
    });
  }

  /**
   * Pure computation: set camera rotation in degrees (manual mode).
   *
   * @param {object} camera
   * @param {number} degrees
   * @returns {object}
   */
  computeRotationCamera(camera, degrees) {
    if (!isPlainObject(camera)) {
      fail('computeRotationCamera requires a camera object');
    }
    const rotation = this._validateRotation(degrees);
    return composeCamera(camera, {
      rotation_degrees: rotation,
      fit_mode: 'manual',
    });
  }

  /**
   * Pure computation: fit scene or supplied bounds (fit_bounds mode).
   *
   * @param {object} [options]
   * @param {object} [options.bounds] Defaults to scene.bounds.
   * @param {number} [options.padding] Defaults to current camera.padding.
   * @param {number} [options.rotation_degrees] Defaults to current camera.rotation_degrees.
   * @param {string|null} [options.focus] Defaults to current camera.focus.
   * @param {{width: number, height: number}} [options.viewportSize]
   * @returns {object}
   */
  computeFitBoundsCamera(options = {}) {
    if (!isPlainObject(options)) {
      fail('computeFitBoundsCamera options must be an object');
    }
    const camera = this.getCamera();
    const bounds = options.bounds !== undefined ? options.bounds : this._store.scene.bounds;
    if (bounds === null || bounds === undefined) {
      fail('fit_bounds requires scene bounds, but scene.bounds is null');
    }
    const padding = this._validatePadding(
      options.padding !== undefined ? options.padding : camera.padding,
    );
    const rotation = this._validateRotation(
      options.rotation_degrees !== undefined
        ? options.rotation_degrees
        : camera.rotation_degrees,
    );
    const viewportSize = assertPositiveViewportSize(
      this._resolveViewportOverride(options),
      'viewportSize',
    );
    const fit = computeFitBoundsResult(
      bounds,
      viewportSize.width,
      viewportSize.height,
      padding,
      { rotation_degrees: rotation, minZoom: MIN_ZOOM, maxZoom: MAX_ZOOM },
    );
    return composeCamera(camera, {
      focus: options.focus !== undefined ? options.focus : camera.focus,
      center: fit.center,
      zoom: fit.zoom,
      rotation_degrees: rotation,
      fit_mode: 'fit_bounds',
      padding,
      viewport_size: viewportSize,
    });
  }

  /**
   * Pure computation: fit a set of scene cells (fit_cells mode).
   *
   * @param {string[]|null} [cellKeys] Defaults to all scene cells.
   * @param {object} [options]
   * @param {number} [options.padding]
   * @param {number} [options.rotation_degrees]
   * @param {string|null} [options.focus]
   * @param {{width: number, height: number}} [options.viewportSize]
   * @returns {object}
   */
  computeFitCellsCamera(cellKeys = null, options = {}) {
    if (!isPlainObject(options)) {
      fail('computeFitCellsCamera options must be an object');
    }
    const scene = this._store.scene;
    const keys = cellKeys === null || cellKeys === undefined
      ? scene.cells.map((cell) => cell.cell_key)
      : cellKeys;
    if (!Array.isArray(keys) || keys.length === 0) {
      fail('fit_cells requires a non-empty array of cell keys');
    }
    for (let i = 0; i < keys.length; i += 1) {
      if (typeof keys[i] !== 'string' || keys[i].length === 0) {
        fail(`fit_cells cellKeys[${i}] must be a non-empty string`);
      }
      if (!scene.cellsByKey.has(keys[i])) {
        fail(`fit_cells references unknown cell "${keys[i]}"`);
      }
    }
    const camera = this.getCamera();
    const coord = scene.coordinateSystem;
    const bounds = cellsBounds(keys, coord.hex_size, coord.orientation, this._h3Options());
    const padding = this._validatePadding(
      options.padding !== undefined ? options.padding : camera.padding,
    );
    const rotation = this._validateRotation(
      options.rotation_degrees !== undefined
        ? options.rotation_degrees
        : camera.rotation_degrees,
    );
    const viewportSize = assertPositiveViewportSize(
      this._resolveViewportOverride(options),
      'viewportSize',
    );
    const fit = computeFitBoundsResult(
      bounds,
      viewportSize.width,
      viewportSize.height,
      padding,
      { rotation_degrees: rotation, minZoom: MIN_ZOOM, maxZoom: MAX_ZOOM },
    );
    return composeCamera(camera, {
      focus: options.focus !== undefined ? options.focus : camera.focus,
      center: fit.center,
      zoom: fit.zoom,
      rotation_degrees: rotation,
      fit_mode: 'fit_cells',
      padding,
      viewport_size: viewportSize,
    });
  }

  /**
   * Pure computation: fit the focused cell (fit_active_cell mode).
   *
   * @param {object} [options]
   * @param {string|null} [options.focus] Defaults to current camera.focus.
   * @param {number} [options.padding]
   * @param {number} [options.rotation_degrees]
   * @param {{width: number, height: number}} [options.viewportSize]
   * @returns {object}
   */
  computeFitActiveCellCamera(options = {}) {
    if (!isPlainObject(options)) {
      fail('computeFitActiveCellCamera options must be an object');
    }
    const scene = this._store.scene;
    const camera = this.getCamera();
    const focus = options.focus !== undefined ? options.focus : camera.focus;
    if (focus === null || focus === undefined) {
      fail('fit_active_cell requires camera.focus to be set');
    }
    if (!scene.cellsByKey.has(focus)) {
      fail(`fit_active_cell focus "${focus}" is not a cell in scene`);
    }
    const coord = scene.coordinateSystem;
    const bounds = cellKeyBounds(
      focus,
      coord.hex_size,
      coord.orientation,
      this._h3Options(),
    );
    const padding = this._validatePadding(
      options.padding !== undefined ? options.padding : camera.padding,
    );
    const rotation = this._validateRotation(
      options.rotation_degrees !== undefined
        ? options.rotation_degrees
        : camera.rotation_degrees,
    );
    const viewportSize = assertPositiveViewportSize(
      this._resolveViewportOverride(options),
      'viewportSize',
    );
    const fit = computeFitBoundsResult(
      bounds,
      viewportSize.width,
      viewportSize.height,
      padding,
      { rotation_degrees: rotation, minZoom: MIN_ZOOM, maxZoom: MAX_ZOOM },
    );
    return composeCamera(camera, {
      focus,
      center: fit.center,
      zoom: fit.zoom,
      rotation_degrees: rotation,
      fit_mode: 'fit_active_cell',
      padding,
      viewport_size: viewportSize,
    });
  }

  /**
   * Commit a full camera object through a viewport set_camera patch.
   *
   * @param {object} camera
   * @returns {Readonly<object>} Applied camera from the store.
   */
  applyCamera(camera) {
    const builder = new MapPatchBuilder({
      sceneId: this._store.sceneId,
      baseRevision: this._store.revision,
      source: 'viewport',
    });
    builder.setCamera(camera);
    const result = this._store.applyPatch(builder.build());
    return result.scene.camera;
  }

  /**
   * Pan by screen-space pixel deltas.
   *
   * @param {number} deltaX
   * @param {number} deltaY
   * @returns {Readonly<object>} Applied camera.
   */
  panBy(deltaX, deltaY) {
    const next = this.computePanCamera(this.getCamera(), deltaX, deltaY);
    return this.applyCamera(next);
  }

  /**
   * Zoom by a multiplicative factor around an optional screen anchor.
   *
   * @param {number} factor
   * @param {{x: number, y: number}|null} [anchor]
   * @returns {Readonly<object>} Applied camera.
   */
  zoomBy(factor, anchor = null) {
    const next = this.computeZoomCamera(this.getCamera(), factor, anchor);
    return this.applyCamera(next);
  }

  /**
   * Set camera rotation in degrees.
   *
   * @param {number} degrees
   * @returns {Readonly<object>} Applied camera.
   */
  setRotation(degrees) {
    const next = this.computeRotationCamera(this.getCamera(), degrees);
    return this.applyCamera(next);
  }

  /**
   * Set camera padding (manual mode, preserving center/zoom).
   *
   * @param {number} padding
   * @returns {Readonly<object>} Applied camera.
   */
  setPadding(padding) {
    const validated = this._validatePadding(padding);
    const camera = this.getCamera();
    const next = composeCamera(camera, {
      padding: validated,
      fit_mode: 'manual',
    });
    return this.applyCamera(next);
  }

  /**
   * Fit the scene bounds or supplied bounds.
   *
   * @param {object} [options]
   * @returns {Readonly<object>} Applied camera.
   */
  fitBounds(options = {}) {
    const next = this.computeFitBoundsCamera(options);
    return this.applyCamera(next);
  }

  /**
   * Fit a set of scene cells.
   *
   * @param {string[]|null} [cellKeys]
   * @param {object} [options]
   * @returns {Readonly<object>} Applied camera.
   */
  fitCells(cellKeys = null, options = {}) {
    const scene = this._store.scene;
    const keys = cellKeys === null || cellKeys === undefined
      ? scene.cells.map((cell) => cell.cell_key)
      : cellKeys;
    const next = this.computeFitCellsCamera(keys, options);
    const applied = this.applyCamera(next);
    this._lastFitCells = keys.slice();
    return applied;
  }

  /**
   * Fit the focused cell.
   *
   * @param {object} [options]
   * @returns {Readonly<object>} Applied camera.
   */
  fitActiveCell(options = {}) {
    const next = this.computeFitActiveCellCamera(options);
    return this.applyCamera(next);
  }

  /**
   * Fit according to a map-scene fit mode.
   *
   * @param {'fit_bounds'|'fit_cells'|'fit_active_cell'|'manual'} mode
   * @param {object} [options]
   * @returns {Readonly<object>} Applied camera.
   */
  fit(mode, options = {}) {
    if (mode === 'fit_bounds') {
      return this.fitBounds(options);
    }
    if (mode === 'fit_cells') {
      const cells = options.cells !== undefined ? options.cells : null;
      const rest = { ...options };
      delete rest.cells;
      return this.fitCells(cells, rest);
    }
    if (mode === 'fit_active_cell') {
      return this.fitActiveCell(options);
    }
    if (mode === 'manual') {
      fail('fit("manual") is invalid; use applyCamera(), panBy(), zoomBy(), or setRotation()');
    }
    fail(`unsupported fit mode "${String(mode)}"`);
  }

  /**
   * Handle viewport resize, updating viewport_size and reapplying fit modes.
   *
   * @param {number} width
   * @param {number} height
   * @returns {Readonly<object>} Applied camera.
   */
  handleResize(width, height) {
    assertFiniteNumber(width, 'width');
    assertFiniteNumber(height, 'height');
    if (width < 0 || height < 0) {
      fail(`viewport size must be >= 0, got ${width}x${height}`);
    }
    const camera = this.getCamera();
    const viewportSize = { width, height };
    if (viewportSize.width <= 0 || viewportSize.height <= 0) {
      return this.applyCamera(composeCamera(camera, { viewport_size: viewportSize }));
    }
    if (camera.fit_mode === 'manual') {
      return this.applyCamera(composeCamera(camera, { viewport_size: viewportSize }));
    }
    if (camera.fit_mode === 'fit_bounds') {
      return this.fitBounds({ viewportSize });
    }
    if (camera.fit_mode === 'fit_cells') {
      const cells = this._lastFitCells || this._store.scene.cells.map((cell) => cell.cell_key);
      return this.fitCells(cells, { viewportSize });
    }
    if (camera.fit_mode === 'fit_active_cell') {
      return this.fitActiveCell({ viewportSize });
    }
    fail(`unsupported camera fit_mode "${String(camera.fit_mode)}"`);
  }
}
