/**
 * @file Routes pointer, click, hover, wheel, and selection intent into
 * MapPatchBuilder / MapSceneStore using scene capabilities, layer visibility,
 * and placement hit_area definitions.
 *
 * Surface-specific editing commands (move token, paint terrain, place object,
 * etc.) are intentionally not owned here; surfaces dispatch those themselves.
 */

import { LAYER_CAPABILITY_BY_ID } from './MapScene.js';
import { MapPatchBuilder } from './MapPatchBuilder.js';
import {
  axialCellKey,
  axialToPixel,
  h3CellKey,
  pixelToAxial,
  resolveCellAxial,
} from './MapGeometry.js';
import { screenToWorld } from './MapViewportController.js?v=20261231-r14-scope-zoom-clamp-1';

function fail(message) {
  throw new Error(`MapInteractionRouter: ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function assertPoint(point, label = 'point') {
  if (!isPlainObject(point)) {
    fail(`${label} must be an object with x and y`);
  }
  if (typeof point.x !== 'number' || !Number.isFinite(point.x)) {
    fail(`${label}.x must be a finite number, got ${String(point.x)}`);
  }
  if (typeof point.y !== 'number' || !Number.isFinite(point.y)) {
    fail(`${label}.y must be a finite number, got ${String(point.y)}`);
  }
  return { x: point.x, y: point.y };
}

function assertFiniteNumber(value, label) {
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    fail(`${label} must be a finite number, got ${String(value)}`);
  }
}

function arraysEqual(a, b) {
  if (a.length !== b.length) {
    return false;
  }
  for (let i = 0; i < a.length; i += 1) {
    if (a[i] !== b[i]) {
      return false;
    }
  }
  return true;
}

/**
 * Pointer/click/hover/selection router bound to a MapSceneStore.
 */
export class MapInteractionRouter {
  /**
   * @param {import('./MapSceneStore.js').MapSceneStore} store
   * @param {object} [options]
   * @param {import('./MapViewportController.js').MapViewportController} [options.viewportController]
   *   Required for pan drag and wheel zoom.
   * @param {() => {width: number, height: number}} [options.getViewportSize]
   * @param {(h3Index: string) => {q: number, r: number}} [options.h3ToAxial]
   *   Required for H3 scenes with placement cell anchors.
   * @param {(axial: {q: number, r: number}) => string} [options.axialToH3]
   *   Required for H3 hit testing; returns a 15-char H3 index or h3: cell key.
   * @param {number} [options.wheelSensitivity=0.0015]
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
    if (options.axialToH3 !== undefined && typeof options.axialToH3 !== 'function') {
      fail('options.axialToH3 must be a function');
    }
    const sensitivity = options.wheelSensitivity !== undefined
      ? options.wheelSensitivity
      : 0.0015;
    if (typeof sensitivity !== 'number' || !Number.isFinite(sensitivity) || sensitivity <= 0) {
      fail(`options.wheelSensitivity must be a finite number > 0, got ${String(sensitivity)}`);
    }
    this._store = store;
    this._viewportController = options.viewportController || null;
    this._getViewportSize = options.getViewportSize || null;
    this._h3ToAxial = options.h3ToAxial || null;
    this._axialToH3 = options.axialToH3 || null;
    this._wheelSensitivity = sensitivity;
    this._drag = { active: false, moved: false, lastPoint: null };
  }

  /** @returns {import('./MapSceneStore.js').MapSceneStore} */
  get store() {
    return this._store;
  }

  /** @returns {{active: boolean, moved: boolean, lastPoint: {x: number, y: number}|null}} */
  getDragState() {
    return {
      active: this._drag.active,
      moved: this._drag.moved,
      lastPoint: this._drag.lastPoint
        ? { x: this._drag.lastPoint.x, y: this._drag.lastPoint.y }
        : null,
    };
  }

  _cellOptions() {
    if (this._store.scene.coordinateSystem.domain === 'h3' && !this._h3ToAxial) {
      fail('H3 scene requires options.h3ToAxial for cell geometry');
    }
    return this._h3ToAxial ? { h3ToAxial: this._h3ToAxial } : {};
  }

  _resolveViewportSize() {
    if (this._viewportController) {
      return this._viewportController.getViewportSize();
    }
    if (this._getViewportSize) {
      const size = this._getViewportSize();
      if (!isPlainObject(size)) {
        fail('getViewportSize() must return an object with width and height');
      }
      assertFiniteNumber(size.width, 'viewportSize.width');
      assertFiniteNumber(size.height, 'viewportSize.height');
      if (size.width < 0 || size.height < 0) {
        fail(`viewportSize must be >= 0, got ${size.width}x${size.height}`);
      }
      return { width: size.width, height: size.height };
    }
    const size = this._store.scene.camera.viewport_size;
    assertFiniteNumber(size.width, 'camera.viewport_size.width');
    assertFiniteNumber(size.height, 'camera.viewport_size.height');
    return { width: size.width, height: size.height };
  }

  _requireViewportController(operation) {
    if (!this._viewportController) {
      fail(`${operation} requires options.viewportController`);
    }
    return this._viewportController;
  }

  _placementAnchor(placement) {
    if (placement.position !== null && placement.position !== undefined) {
      return { x: placement.position.x, y: placement.position.y };
    }
    if (placement.cell_key !== null && placement.cell_key !== undefined) {
      const scene = this._store.scene;
      const cell = scene.getCell(placement.cell_key);
      const axial = resolveCellAxial({ cell_key: cell.cell_key }, this._cellOptions());
      const coord = scene.coordinateSystem;
      return axialToPixel(axial.q, axial.r, coord.hex_size, coord.orientation);
    }
    fail(`placement "${placement.placement_id}" has neither position nor cell_key`);
  }

  _hitAreaContains(placement, worldPoint) {
    if (placement.hit_area === null || placement.hit_area === undefined) {
      fail(`placement "${placement.placement_id}" is interactive but has no hit_area`);
    }
    const hitArea = placement.hit_area;
    const shape = hitArea.shape;
    if (shape !== 'circle' && shape !== 'rect' && shape !== 'hex') {
      fail(`placement "${placement.placement_id}" has unsupported hit_area shape "${String(shape)}"`);
    }
    const width = hitArea.width;
    const height = hitArea.height;
    if (
      typeof width !== 'number' || !Number.isFinite(width) || width < 0
      || typeof height !== 'number' || !Number.isFinite(height) || height < 0
    ) {
      fail(`placement "${placement.placement_id}" has invalid hit_area dimensions`);
    }
    if (width === 0 || height === 0) {
      return false;
    }
    const scale = placement.scale;
    if (typeof scale !== 'number' || !Number.isFinite(scale) || scale <= 0) {
      fail(`placement "${placement.placement_id}" has invalid scale ${String(scale)}`);
    }
    const rotation = placement.rotation_degrees;
    if (typeof rotation !== 'number' || !Number.isFinite(rotation)) {
      fail(`placement "${placement.placement_id}" has invalid rotation_degrees`);
    }
    const anchor = this._placementAnchor(placement);
    const dx = worldPoint.x - anchor.x;
    const dy = worldPoint.y - anchor.y;
    const rad = (rotation * Math.PI) / 180;
    const cos = Math.cos(rad);
    const sin = Math.sin(rad);
    const localX = (dx * cos + dy * sin) / scale;
    const localY = (-dx * sin + dy * cos) / scale;
    const halfWidth = width / 2;
    const halfHeight = height / 2;
    if (shape === 'circle') {
      const nx = localX / halfWidth;
      const ny = localY / halfHeight;
      return nx * nx + ny * ny <= 1;
    }
    if (shape === 'rect') {
      return Math.abs(localX) <= halfWidth && Math.abs(localY) <= halfHeight;
    }
    const orientation = this._store.scene.coordinateSystem.orientation;
    const u = localX / halfWidth;
    const v = localY / halfHeight;
    if (orientation === 'pointy_top') {
      return Math.abs(v) + 0.5 * Math.abs(u) <= 1 && Math.abs(u) <= 1;
    }
    return Math.abs(u) + 0.5 * Math.abs(v) <= 1 && Math.abs(v) <= 1;
  }

  _isPlacementInteractive(placement) {
    if (placement.visible !== true || placement.interactive !== true) {
      return false;
    }
    const scene = this._store.scene;
    const layer = scene.getLayer(placement.layer_id);
    if (!layer) {
      throw new Error(
        `MapInteractionRouter: placement "${placement.placement_id}" references unknown layer `
        + `"${placement.layer_id}"`,
      );
    }
    if (!layer.visible || !layer.interactive) {
      return false;
    }
    const capabilityKey = LAYER_CAPABILITY_BY_ID[layer.id];
    if (capabilityKey && scene.capabilities[capabilityKey] !== true) {
      return false;
    }
    return true;
  }

  /**
   * Hit test placements at a world point, topmost layer/z_order first.
   *
   * @param {{x: number, y: number}} worldPoint
   * @returns {{placement: Readonly<object>|null, layer: Readonly<object>|null}}
   */
  hitTestWorldPlacements(worldPoint) {
    const point = assertPoint(worldPoint, 'worldPoint');
    const scene = this._store.scene;
    const layersById = new Map(scene.layers.map((layer) => [layer.id, layer]));
    const candidates = [];
    for (const placement of scene.placements) {
      if (!this._isPlacementInteractive(placement)) {
        continue;
      }
      const layer = layersById.get(placement.layer_id);
      if (!layer) {
        fail(`placement "${placement.placement_id}" references unknown layer "${placement.layer_id}"`);
      }
      candidates.push({ placement, layer });
    }
    candidates.sort((a, b) => {
      if (b.layer.z_index !== a.layer.z_index) {
        return b.layer.z_index - a.layer.z_index;
      }
      if (b.placement.z_order !== a.placement.z_order) {
        return b.placement.z_order - a.placement.z_order;
      }
      return a.placement.placement_id.localeCompare(b.placement.placement_id);
    });
    for (const candidate of candidates) {
      if (this._hitAreaContains(candidate.placement, point)) {
        return { placement: candidate.placement, layer: candidate.layer };
      }
    }
    return { placement: null, layer: null };
  }

  /**
   * Hit test the scene cell at a world point.
   *
   * @param {{x: number, y: number}} worldPoint
   * @returns {Readonly<object>|null} Scene cell or null when no cell exists there.
   */
  hitTestWorldCell(worldPoint) {
    const point = assertPoint(worldPoint, 'worldPoint');
    const scene = this._store.scene;
    const coord = scene.coordinateSystem;
    const axial = pixelToAxial(point.x, point.y, coord.hex_size, coord.orientation);
    let cellKey;
    if (coord.domain === 'axial') {
      cellKey = axialCellKey(axial.q, axial.r);
    } else if (coord.domain === 'h3') {
      if (!this._axialToH3) {
        fail('H3 hit testing requires options.axialToH3');
      }
      const mapped = this._axialToH3(axial);
      if (typeof mapped !== 'string' || mapped.length === 0) {
        fail('options.axialToH3 must return an H3 index or h3: cell key string');
      }
      cellKey = mapped.startsWith('h3:') ? mapped : h3CellKey(mapped);
    } else {
      fail(`unsupported coordinate domain "${String(coord.domain)}"`);
    }
    return scene.cellsByKey.get(cellKey) || null;
  }

  /**
   * Hit test placements and cell at a world point.
   *
   * @param {{x: number, y: number}} worldPoint
   * @returns {{world: {x: number, y: number}, cell: Readonly<object>|null, placement: Readonly<object>|null, layer: Readonly<object>|null}}
   */
  hitTestWorld(worldPoint) {
    const point = assertPoint(worldPoint, 'worldPoint');
    const { placement, layer } = this.hitTestWorldPlacements(point);
    const cell = this.hitTestWorldCell(point);
    return { world: point, cell, placement, layer };
  }

  /**
   * Hit test screen-space viewport pixels.
   *
   * @param {{x: number, y: number}} screenPoint
   * @returns {{screen: {x: number, y: number}, world: {x: number, y: number}, cell: Readonly<object>|null, placement: Readonly<object>|null, layer: Readonly<object>|null}}
   */
  hitTest(screenPoint) {
    const point = assertPoint(screenPoint);
    const camera = this._store.scene.camera;
    const viewportSize = this._resolveViewportSize();
    const world = screenToWorld(point, camera, viewportSize);
    const hit = this.hitTestWorld(world);
    return { screen: point, ...hit };
  }

  _selectionEquals(current, next) {
    return arraysEqual(current.selected_cell_keys, next.selected_cell_keys)
      && arraysEqual(current.selected_placement_ids, next.selected_placement_ids)
      && current.hovered_cell_key === next.hovered_cell_key
      && current.hovered_placement_id === next.hovered_placement_id;
  }

  _applySelectionFields(fields) {
    const current = this._store.scene.selection;
    const next = {
      selected_cell_keys: fields.selected_cell_keys !== undefined
        ? [...fields.selected_cell_keys]
        : [...current.selected_cell_keys],
      selected_placement_ids: fields.selected_placement_ids !== undefined
        ? [...fields.selected_placement_ids]
        : [...current.selected_placement_ids],
      hovered_cell_key: fields.hovered_cell_key !== undefined
        ? fields.hovered_cell_key
        : current.hovered_cell_key,
      hovered_placement_id: fields.hovered_placement_id !== undefined
        ? fields.hovered_placement_id
        : current.hovered_placement_id,
    };
    if (this._selectionEquals(current, next)) {
      return { selection: current, changed: false };
    }
    const builder = new MapPatchBuilder({
      sceneId: this._store.sceneId,
      baseRevision: this._store.revision,
      source: 'interaction',
    });
    builder.setSelection(next);
    const result = this._store.applyPatch(builder.build());
    return { selection: result.scene.selection, changed: true };
  }

  _assertAdditiveOptions(options) {
    if (!isPlainObject(options)) {
      fail('selection options must be an object');
    }
    if (options.additive !== undefined && typeof options.additive !== 'boolean') {
      fail('options.additive must be a boolean');
    }
    return options.additive === true;
  }

  _selectCellInternal(cellKey, additive) {
    const scene = this._store.scene;
    if (typeof cellKey !== 'string' || cellKey.length === 0) {
      fail('selectCell requires a non-empty cell key');
    }
    if (!scene.cellsByKey.has(cellKey)) {
      fail(`selectCell references unknown cell "${cellKey}"`);
    }
    const current = scene.selection;
    let selectedCellKeys;
    let selectedPlacementIds;
    if (additive) {
      selectedCellKeys = current.selected_cell_keys.includes(cellKey)
        ? current.selected_cell_keys.filter((key) => key !== cellKey)
        : [...current.selected_cell_keys, cellKey];
      selectedPlacementIds = [...current.selected_placement_ids];
    } else {
      selectedCellKeys = [cellKey];
      selectedPlacementIds = [];
    }
    return this._applySelectionFields({
      selected_cell_keys: selectedCellKeys,
      selected_placement_ids: selectedPlacementIds,
    });
  }

  _selectPlacementInternal(placementId, additive) {
    const scene = this._store.scene;
    if (typeof placementId !== 'string' || placementId.length === 0) {
      fail('selectPlacement requires a non-empty placement id');
    }
    if (!scene.placementsById.has(placementId)) {
      fail(`selectPlacement references unknown placement "${placementId}"`);
    }
    const current = scene.selection;
    let selectedCellKeys;
    let selectedPlacementIds;
    if (additive) {
      selectedCellKeys = [...current.selected_cell_keys];
      selectedPlacementIds = current.selected_placement_ids.includes(placementId)
        ? current.selected_placement_ids.filter((id) => id !== placementId)
        : [...current.selected_placement_ids, placementId];
    } else {
      selectedCellKeys = [];
      selectedPlacementIds = [placementId];
    }
    return this._applySelectionFields({
      selected_cell_keys: selectedCellKeys,
      selected_placement_ids: selectedPlacementIds,
    });
  }

  /**
   * Select a cell (clears placement selection unless additive).
   *
   * @param {string} cellKey
   * @param {{additive?: boolean}} [options]
   * @returns {Readonly<object>} Applied selection.
   */
  selectCell(cellKey, options = {}) {
    const additive = this._assertAdditiveOptions(options);
    return this._selectCellInternal(cellKey, additive).selection;
  }

  /**
   * Select a placement (clears cell selection unless additive).
   *
   * @param {string} placementId
   * @param {{additive?: boolean}} [options]
   * @returns {Readonly<object>} Applied selection.
   */
  selectPlacement(placementId, options = {}) {
    const additive = this._assertAdditiveOptions(options);
    return this._selectPlacementInternal(placementId, additive).selection;
  }

  /**
   * Clear selected cells and placements, preserving hover unless requested.
   *
   * @param {{clearHover?: boolean}} [options]
   * @returns {Readonly<object>} Applied selection.
   */
  clearSelection(options = {}) {
    if (!isPlainObject(options)) {
      fail('clearSelection options must be an object');
    }
    if (options.clearHover !== undefined && typeof options.clearHover !== 'boolean') {
      fail('options.clearHover must be a boolean');
    }
    const fields = { selected_cell_keys: [], selected_placement_ids: [] };
    if (options.clearHover === true) {
      fields.hovered_cell_key = null;
      fields.hovered_placement_id = null;
    }
    return this._applySelectionFields(fields).selection;
  }

  /**
   * Update hovered refs for a screen point.
   *
   * @param {{x: number, y: number}} point
   * @returns {{hit: object, selection: Readonly<object>, changed: boolean}}
   */
  hoverAt(point) {
    const hit = this.hitTest(point);
    const applied = this._applySelectionFields({
      hovered_cell_key: hit.cell ? hit.cell.cell_key : null,
      hovered_placement_id: hit.placement ? hit.placement.placement_id : null,
    });
    return { hit, selection: applied.selection, changed: applied.changed };
  }

  /**
   * Clear hovered cell and placement refs.
   *
   * @returns {{selection: Readonly<object>, changed: boolean}}
   */
  clearHover() {
    const applied = this._applySelectionFields({
      hovered_cell_key: null,
      hovered_placement_id: null,
    });
    return { selection: applied.selection, changed: applied.changed };
  }

  /**
   * Begin pointer interaction; starts pan drag tracking when pan capability is enabled.
   *
   * @param {{x: number, y: number}} point
   * @param {{button?: number}} [options]
   * @returns {{dragging: boolean, reason?: string}}
   */
  handlePointerDown(point, options = {}) {
    const p = assertPoint(point);
    if (!isPlainObject(options)) {
      fail('handlePointerDown options must be an object');
    }
    const button = options.button !== undefined ? options.button : 0;
    if (typeof button !== 'number' || !Number.isInteger(button) || button < 0) {
      fail(`options.button must be a non-negative integer, got ${String(button)}`);
    }
    if (button !== 0) {
      this._drag = { active: false, moved: false, lastPoint: null };
      return { dragging: false, reason: 'non_primary_button' };
    }
    if (this._store.scene.capabilities.pan !== true) {
      this._drag = { active: false, moved: false, lastPoint: null };
      return { dragging: false, reason: 'capability_disabled' };
    }
    this._drag = { active: true, moved: false, lastPoint: p };
    return { dragging: true };
  }

  /**
   * Handle pointer movement: drag-pan when dragging, otherwise update hover.
   *
   * @param {{x: number, y: number}} point
   * @returns {object} Pan result {type:'pan', moved, camera} or hover result {type:'hover', hit, selection, changed}.
   */
  handlePointerMove(point) {
    const p = assertPoint(point);
    if (this._drag.active) {
      const viewport = this._requireViewportController('pan drag');
      const deltaX = p.x - this._drag.lastPoint.x;
      const deltaY = p.y - this._drag.lastPoint.y;
      this._drag.lastPoint = p;
      if (deltaX === 0 && deltaY === 0) {
        return { type: 'pan', moved: false, camera: this._store.scene.camera };
      }
      this._drag.moved = true;
      const camera = viewport.panBy(deltaX, deltaY);
      return { type: 'pan', moved: true, camera };
    }
    const hover = this.hoverAt(p);
    return {
      type: 'hover',
      hit: hover.hit,
      selection: hover.selection,
      changed: hover.changed,
    };
  }

  /**
   * End pointer interaction.
   *
   * @param {{x: number, y: number}} [point]
   * @returns {{type: 'pointerup', dragged: boolean}}
   */
  handlePointerUp(point) {
    if (point !== undefined) {
      assertPoint(point);
    }
    const dragged = this._drag.active && this._drag.moved;
    this._drag = { active: false, moved: false, lastPoint: null };
    return { type: 'pointerup', dragged };
  }

  /**
   * Handle pointer leaving the viewport: cancels drag and clears hover.
   *
   * @returns {{type: 'pointerleave', selection: Readonly<object>, changed: boolean}}
   */
  handlePointerLeave() {
    this._drag = { active: false, moved: false, lastPoint: null };
    const hover = this.clearHover();
    return { type: 'pointerleave', selection: hover.selection, changed: hover.changed };
  }

  /**
   * Handle click selection using placement hit_area then cell hit test.
   *
   * Non-additive clicks replace selection; additive clicks toggle the clicked
   * target and preserve selections of the other kind.
   *
   * @param {{x: number, y: number}} point
   * @param {{additive?: boolean}} [options]
   * @returns {{hit: object, selection: Readonly<object>, changed: boolean}}
   */
  handleClick(point, options = {}) {
    const additive = this._assertAdditiveOptions(options);
    const hit = this.hitTest(point);
    if (hit.placement) {
      const applied = this._selectPlacementInternal(hit.placement.placement_id, additive);
      return { hit, selection: applied.selection, changed: applied.changed };
    }
    if (hit.cell) {
      const applied = this._selectCellInternal(hit.cell.cell_key, additive);
      return { hit, selection: applied.selection, changed: applied.changed };
    }
    if (additive) {
      return { hit, selection: this._store.scene.selection, changed: false };
    }
    const applied = this._applySelectionFields({
      selected_cell_keys: [],
      selected_placement_ids: [],
    });
    return { hit, selection: applied.selection, changed: applied.changed };
  }

  /**
   * Pan by screen-space pixel deltas when pan capability is enabled.
   *
   * @param {number} deltaX
   * @param {number} deltaY
   * @returns {Readonly<object>} Applied camera.
   */
  panBy(deltaX, deltaY) {
    if (this._store.scene.capabilities.pan !== true) {
      fail('pan is disabled by scene capabilities');
    }
    const viewport = this._requireViewportController('panBy');
    return viewport.panBy(deltaX, deltaY);
  }

  /**
   * Zoom around a screen anchor when zoom capability is enabled.
   *
   * @param {number} factor
   * @param {{x: number, y: number}|null} [anchor]
   * @returns {Readonly<object>} Applied camera.
   */
  zoomBy(factor, anchor = null) {
    if (this._store.scene.capabilities.zoom !== true) {
      fail('zoom is disabled by scene capabilities');
    }
    const viewport = this._requireViewportController('zoomBy');
    return viewport.zoomBy(factor, anchor);
  }

  /**
   * Handle wheel zoom around the pointer position when zoom capability is enabled.
   *
   * @param {{x: number, y: number}} point
   * @param {number} deltaY Wheel delta; positive zooms out.
   * @returns {{camera: Readonly<object>, changed: boolean}}
   */
  handleWheel(point, deltaY) {
    const p = assertPoint(point);
    assertFiniteNumber(deltaY, 'deltaY');
    if (this._store.scene.capabilities.zoom !== true) {
      fail('zoom is disabled by scene capabilities');
    }
    if (deltaY === 0) {
      return { camera: this._store.scene.camera, changed: false };
    }
    const viewport = this._requireViewportController('handleWheel');
    const factor = Math.exp(-deltaY * this._wheelSensitivity);
    const previousZoom = Number(viewport.getCamera().zoom);
    const camera = viewport.zoomBy(factor, p);
    return { camera, changed: Number(camera.zoom) !== previousZoom };
  }
}
