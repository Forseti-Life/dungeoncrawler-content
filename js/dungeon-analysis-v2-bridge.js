/**
 * @file ES module bridge for the Dungeon Analysis map canary.
 *
 * Replaces the legacy direct HexCanvas controller with the shared map stack:
 * AnalysisMapSurfaceAdapter -> MapController -> MapSceneStore/MapViewportController
 * -> MapInteractionRouter, while HexCanvas remains the renderer and receives
 * camera transforms through its external viewport setters.
 */

import { GameEventBus } from './v2/GameEventBus.js';
import { HexCanvas } from './v2/canvas/HexCanvas.js?v=20261227-movement-overlay-dispose-1';
import {
  ANALYSIS_DEFAULT_HEX_SIZE,
  ANALYSIS_DEFAULT_VIEWPORT,
  AnalysisMapSurfaceAdapter,
} from './v2/map/AnalysisMapSurfaceAdapter.js';
import { MapAssetClient } from './v2/map/MapAssetClient.js';
import { MapController } from './v2/map/MapController.js?v=20261225-gate7-1';
import { STORE_EVENTS } from './v2/map/MapSceneStore.js';

const MIN_ZOOM = 0.01;
const MAX_ZOOM = 100;
const DEFAULT_WHEEL_SENSITIVITY = 0.0015;
const MAX_ROOM_ID_LENGTH = 200;
const ZOOM_IN_FACTOR = 1.16;

function fail(message) {
  throw new Error(`DungeonAnalysisHexCanvasBridge: ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function clampZoom(value) {
  return Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, value));
}

function safeZoomFactor(currentZoom, nextZoom) {
  let factor = nextZoom / currentZoom;
  if (currentZoom * factor > MAX_ZOOM) {
    factor = (nextZoom * (1 - 1e-12)) / currentZoom;
  } else if (currentZoom * factor < MIN_ZOOM) {
    factor = (nextZoom * (1 + 1e-12)) / currentZoom;
  }
  return factor;
}

export class DungeonAnalysisHexCanvasBridge {
  constructor(container, options = {}) {
    if (!isPlainObject(options)) {
      fail('options must be an object');
    }
    if (
      options.fetchImpl !== undefined
      && typeof options.fetchImpl !== 'function'
    ) {
      fail('options.fetchImpl must be a function');
    }
    if (
      options.assetEndpoint !== undefined
      && (typeof options.assetEndpoint !== 'string' || options.assetEndpoint.length === 0)
    ) {
      fail('options.assetEndpoint must be a non-empty string');
    }
    if (
      options.canvasFactory !== undefined
      && typeof options.canvasFactory !== 'function'
    ) {
      fail('options.canvasFactory must be a function');
    }
    if (
      options.assetClient !== undefined
      && (options.assetClient === null || typeof options.assetClient.fetchAssets !== 'function')
    ) {
      fail('options.assetClient must provide fetchAssets()');
    }
    if (
      options.onRenderError !== undefined
      && typeof options.onRenderError !== 'function'
    ) {
      fail('options.onRenderError must be a function');
    }
    const wheelSensitivity = options.wheelSensitivity === undefined
      ? DEFAULT_WHEEL_SENSITIVITY
      : options.wheelSensitivity;
    if (
      typeof wheelSensitivity !== 'number'
      || !Number.isFinite(wheelSensitivity)
      || wheelSensitivity <= 0
    ) {
      fail(`options.wheelSensitivity must be a finite number > 0, got ${wheelSensitivity}`);
    }

    this.container = container;
    this.options = { ...options };
    this._wheelSensitivity = wheelSensitivity;
    this._destroyed = false;
    this._resizing = false;
    this._resizeObserver = null;
    this._onResize = null;
    this._domBindings = [];
    this._renderEpoch = 0;
    this._renderChain = Promise.resolve();
    this._lastRenderTask = Promise.resolve(null);
    this._lastRenderError = null;
    this._zoom = 1;
    this._lastViewportSize = null;
    this._pointerDownPrimary = false;
    this._controller = null;
    this._initialized = false;
    this._unsubscribeCamera = null;
    this._disposedControllers = new WeakSet();

    this.bus = new GameEventBus();
    this.currentRoom = null;
    this.currentRoomId = '';
    this.hoverHandler = null;
    this._unbinds = [];

    const canvasFactory = typeof options.canvasFactory === 'function'
      ? options.canvasFactory
      : (host, bus, config) => new HexCanvas(host, bus, config);
    if (typeof options.canvasFactory !== 'function') {
      const pixi = typeof globalThis.window !== 'undefined' ? globalThis.window.PIXI : null;
      if (!pixi) {
        fail('PIXI must be loaded before creating the analysis bridge canvas');
      }
    }
    const canvasConfig = {
      hexSize: ANALYSIS_DEFAULT_HEX_SIZE,
      gridWidth: 40,
      gridHeight: 40,
      minZoom: MIN_ZOOM,
      maxZoom: MAX_ZOOM,
      showCoordinates: false,
      showGrid: true,
      showHexIndicators: true,
      backgroundColor: 0x111827,
      stagePanEnabled: false,
      wheelZoomEnabled: false,
    };
    this.canvas = canvasFactory(container, this.bus, canvasConfig);
    if (!this.canvas || typeof this.canvas.init !== 'function') {
      fail('canvasFactory must return a canvas with init()');
    }
    this.canvas.init();
    if (!this.canvas.app) {
      fail('HexCanvas failed to initialize (no PIXI application)');
    }
    if (typeof this.canvas.setPanEnabled === 'function') {
      this.canvas.setPanEnabled(false);
    }

    if (options.assetClient !== undefined) {
      this._assetClient = options.assetClient;
    } else {
      const clientOptions = {};
      if (options.fetchImpl !== undefined) {
        clientOptions.fetchImpl = options.fetchImpl;
      }
      if (options.assetEndpoint !== undefined) {
        clientOptions.endpoint = options.assetEndpoint;
      }
      this._assetClient = new MapAssetClient(clientOptions);
    }

    this._unbinds.push(this.bus.on('canvas:hex-hovered', (payload) => {
      if (!this.hoverHandler) return;
      const q = Number(payload?.q);
      const r = Number(payload?.r);
      this.hoverHandler(this.buildHexDetailPayload(q, r));
    }));
    this._unbinds.push(this.bus.on('canvas:hex-out', () => {
      if (!this.hoverHandler) return;
      this.hoverHandler(null);
    }));

    this._bindDomEvents();
    this._bindResize();
  }

  setHoverHandler(handler) {
    this.hoverHandler = typeof handler === 'function' ? handler : null;
  }

  renderRoom(room) {
    if (this._destroyed) {
      fail('renderRoom() called after destroy()');
    }
    const normalizedRoom = isPlainObject(room) ? room : {};
    this.currentRoom = normalizedRoom;
    this.currentRoomId = String(normalizedRoom.room_id || 'analysis_room').trim() || 'analysis_room';
    if (this.bus) {
      this.bus.emit('room:changed', { roomId: this.currentRoomId, room: normalizedRoom });
    }
    const token = ++this._renderEpoch;
    this._lastRenderTask = this._enqueueRender(normalizedRoom, token);
    return undefined;
  }

  renderRoomAsync(room) {
    this.renderRoom(room);
    return this._lastRenderTask;
  }

  zoomIn() {
    return this.scaleBy(ZOOM_IN_FACTOR);
  }

  zoomOut() {
    return this.scaleBy(1 / ZOOM_IN_FACTOR);
  }

  scaleBy(multiplier) {
    if (typeof multiplier !== 'number' || !Number.isFinite(multiplier) || multiplier <= 0) {
      fail(`scaleBy() requires a finite multiplier > 0, got ${multiplier}`);
    }
    const controller = this._activeController();
    if (!controller) return this.getZoom();
    const camera = controller.getStore().scene.camera;
    const nextZoom = clampZoom(camera.zoom * multiplier);
    if (nextZoom !== camera.zoom) {
      controller.getViewport().applyCamera({
        ...camera,
        zoom: nextZoom,
        fit_mode: 'manual',
      });
    }
    this._syncCameraFromStore(controller);
    return this.getZoom();
  }

  fit(minScaleFloor = null) {
    const controller = this._activeController();
    if (!controller) return;
    const viewport = controller.getViewport();
    const scene = controller.getStore().scene;
    if (scene.bounds) {
      viewport.fitBounds({ padding: 0, rotation_degrees: 0 });
    } else {
      viewport.applyCamera(this._manualCamera(1));
    }
    const floor = Number(minScaleFloor);
    if (Number.isFinite(floor)) {
      const clamped = clampZoom(floor);
      const camera = controller.getStore().scene.camera;
      if (clamped > camera.zoom) {
        viewport.applyCamera({
          ...camera,
          zoom: clamped,
          fit_mode: 'manual',
        });
      }
    }
    this._syncCameraFromStore(controller);
  }

  reset() {
    const controller = this._activeController();
    if (!controller) return;
    controller.getViewport().applyCamera(this._manualCamera(1));
    this._syncCameraFromStore(controller);
  }

  getZoom() {
    return Number.isFinite(this._zoom) ? this._zoom : 1;
  }

  destroy() {
    if (this._destroyed) return;
    this._destroyed = true;
    this._renderEpoch += 1;
    this._initialized = false;
    this._unbindDomEvents();
    this._teardownResize();
    for (const unsubscribe of this._unbinds) {
      if (typeof unsubscribe === 'function') unsubscribe();
    }
    this._unbinds = [];
    this.hoverHandler = null;

    const controller = this._controller;
    const unsubscribeCamera = this._unsubscribeCamera;
    this._controller = null;
    this._unsubscribeCamera = null;
    if (typeof unsubscribeCamera === 'function') unsubscribeCamera();
    if (controller) {
      this._disposeControllerOnce(controller).catch((error) => {
        console.error('DungeonAnalysisHexCanvasBridge: controller dispose failed during destroy:', error);
      });
    } else if (this.canvas && typeof this.canvas.destroy === 'function') {
      this.canvas.destroy();
    }

    this.canvas = null;
    if (this.bus && typeof this.bus.destroy === 'function') {
      this.bus.destroy();
    }
    this.bus = null;
    this.currentRoom = null;
    this.currentRoomId = '';
    this._zoom = 1;
    this._lastViewportSize = null;
    this._renderChain = Promise.resolve();
  }

  buildHexDetailPayload(q, r) {
    const qNum = Number(q);
    const rNum = Number(r);
    if (!Number.isFinite(qNum) || !Number.isFinite(rNum)) {
      return null;
    }
    const hexes = Array.isArray(this.currentRoom?.hexes) ? this.currentRoom.hexes : [];
    const roomHex = hexes.find(
      (entry) => Number(entry?.q) === qNum && Number(entry?.r) === rNum,
    );
    const objects = Array.isArray(roomHex?.objects) ? roomHex.objects : [];
    const objectLabels = [];
    const entityLabels = [];
    for (const entry of objects) {
      const label = String(entry?.label || entry?.name || '').trim();
      if (!label) continue;
      objectLabels.push(label);
      const category = String(entry?.category || '').toLowerCase();
      if (category.includes('npc')
        || category.includes('actor')
        || category.includes('creature')
        || category.includes('player')
        || category.includes('entity')) {
        entityLabels.push(label);
      }
    }
    const windowRef = typeof globalThis.window !== 'undefined' ? globalThis.window : null;
    const summarizeHexObjects = windowRef
      && windowRef.DCHexmapRenderContract
      && typeof windowRef.DCHexmapRenderContract.summarizeHexObjects === 'function'
      ? windowRef.DCHexmapRenderContract.summarizeHexObjects
      : null;
    const summary = summarizeHexObjects
      ? summarizeHexObjects(objects, roomHex || {})
      : {
        exits: 0,
        actors: 0,
        items: 0,
        hazards: 0,
      };
    const elevationRaw = Number(roomHex?.elevation_ft);
    return {
      roomLabel: String(roomHex?.analysis_room_label || this.currentRoom?.name || this.currentRoomId || 'Unknown Room'),
      roomId: String(roomHex?.analysis_room_id || this.currentRoomId || 'unknown_room'),
      hexDesignation: String(roomHex?.hex_id || `${qNum}:${rNum}`),
      q: qNum,
      r: rNum,
      latitude: roomHex && roomHex.analysis_center_latitude != null
        ? String(roomHex.analysis_center_latitude)
        : 'NA',
      longitude: roomHex && roomHex.analysis_center_longitude != null
        ? String(roomHex.analysis_center_longitude)
        : 'NA',
      role: String(roomHex?.analysis_role || 'NA'),
      terrain: String(roomHex?.terrain_type || 'unknown'),
      lighting: String(roomHex?.lighting || 'unknown'),
      elevationFt: Number.isFinite(elevationRaw) ? String(Math.round(elevationRaw)) : 'NA',
      passability: String(roomHex?.analysis_passability || 'unknown'),
      connection: String(roomHex?.analysis_connection || 'none'),
      objects: objectLabels.length ? objectLabels.join(', ') : 'None',
      entities: entityLabels.length ? entityLabels.join(', ') : 'None',
      exits: Number(summary?.exits || 0),
      actors: Number(summary?.actors || 0),
      items: Number(summary?.items || 0),
      hazards: Number(summary?.hazards || 0),
      roomContract: String(roomHex?.analysis_room_contract || 'E:0 A:0 I:0 H:0'),
      hexContract: String(
        roomHex?.analysis_hex_contract
        || `E:${Number(summary?.exits || 0)} A:${Number(summary?.actors || 0)} I:${Number(summary?.items || 0)} H:${Number(summary?.hazards || 0)}`,
      ),
    };
  }

  _enqueueRender(room, token) {
    const task = this._renderChain.then(() => this._renderRoomScene(room, token));
    this._renderChain = task.catch(() => {});
    task.catch((error) => this._reportRenderError(error, token));
    return task;
  }

  _reportRenderError(error, token) {
    if (this._destroyed || token !== this._renderEpoch) return;
    this._lastRenderError = error;
    console.error('DungeonAnalysisHexCanvasBridge: render failed:', error);
    if (typeof this.options.onRenderError === 'function') {
      try {
        this.options.onRenderError(error);
      } catch (handlerError) {
        console.error('DungeonAnalysisHexCanvasBridge: onRenderError handler failed:', handlerError);
      }
    }
    if (this.bus) {
      this.bus.emit('canvas:render-error', {
        error: error instanceof Error ? error.message : String(error),
      });
    }
  }

  async _renderRoomScene(room, token) {
    if (this._destroyed || token !== this._renderEpoch) return null;
    await this._disposeActiveController();
    if (this._destroyed || token !== this._renderEpoch) return null;

    const adapter = new AnalysisMapSurfaceAdapter();
    const controller = new MapController(adapter, this._buildControllerOptions());
    let localUnsubscribe = null;
    try {
      const viewportSize = this._getViewportSize();
      const boundedRoomId = this._boundedRoomId(this.currentRoomId);
      const settings = {
        canvasRoom: { ...room, room_id: boundedRoomId },
        hexSize: this._hexSize(),
        viewportWidth: viewportSize.width,
        viewportHeight: viewportSize.height,
      };
      await controller.init(this.container, settings);
      if (this._destroyed || token !== this._renderEpoch) {
        await this._disposeControllerOnce(controller);
        return null;
      }
      const store = controller.getStore();
      localUnsubscribe = store.on(STORE_EVENTS.CAMERA_CHANGED, (event) => {
        if (this._controller !== controller) return;
        this._applyCameraState(event.camera);
      });
      this._controller = controller;
      this._initialized = true;
      this._unsubscribeCamera = localUnsubscribe;

      await controller.refreshAssets();
      if (this._destroyed || token !== this._renderEpoch) {
        await this._releaseController(controller, localUnsubscribe);
        return null;
      }
      await controller.applyTerrainTextures(this.canvas);
      if (this._destroyed || token !== this._renderEpoch) {
        await this._releaseController(controller, localUnsubscribe);
        return null;
      }
      const floor = Number(this.options.initialFitZoomFloor);
      if (Number.isFinite(floor)) {
        const camera = store.scene.camera;
        const clamped = clampZoom(floor);
        if (clamped > camera.zoom) {
          controller.getViewport().applyCamera({
            ...camera,
            zoom: clamped,
            fit_mode: 'manual',
          });
        }
      }
      if (this._destroyed || token !== this._renderEpoch) {
        await this._releaseController(controller, localUnsubscribe);
        return null;
      }
      this._applyCameraState(store.scene.camera);
      this._lastViewportSize = this._readContainerSize();
      this._lastRenderError = null;
      return { scene: store.scene, controller };
    } catch (error) {
      if (this._controller === controller) {
        const activeUnsubscribe = this._unsubscribeCamera;
        this._controller = null;
        this._initialized = false;
        this._unsubscribeCamera = null;
        if (typeof activeUnsubscribe === 'function') activeUnsubscribe();
      }
      if (typeof localUnsubscribe === 'function') {
        try { localUnsubscribe(); } catch { /* already released */ }
      }
      try {
        await this._disposeControllerOnce(controller);
      } catch (disposeError) {
        console.error('DungeonAnalysisHexCanvasBridge: controller cleanup after render failure failed:', disposeError);
      }
      throw error;
    }
  }

  _buildControllerOptions() {
    return {
      assetClient: this._assetClient,
      assetContext: 'dungeon',
      viewportElement: this.container,
      getViewportSize: () => this._getViewportSize(),
      wheelSensitivity: this._wheelSensitivity,
      canvasBus: this.bus,
      canvasFactory: () => this.canvas,
    };
  }

  async _disposeActiveController() {
    const controller = this._controller;
    const unsubscribe = this._unsubscribeCamera;
    this._controller = null;
    this._initialized = false;
    this._unsubscribeCamera = null;
    if (typeof unsubscribe === 'function') unsubscribe();
    if (controller) await this._disposeControllerOnce(controller);
  }

  async _releaseController(controller, localUnsubscribe) {
    if (this._controller === controller) {
      const unsubscribe = this._unsubscribeCamera;
      this._controller = null;
      this._initialized = false;
      this._unsubscribeCamera = null;
      if (typeof unsubscribe === 'function') unsubscribe();
    } else if (typeof localUnsubscribe === 'function') {
      localUnsubscribe();
    }
    await this._disposeControllerOnce(controller);
  }

  async _disposeControllerOnce(controller) {
    if (!controller || this._disposedControllers.has(controller)) return;
    this._disposedControllers.add(controller);
    if (controller.state === 'initialized') {
      await controller.dispose();
    }
  }

  _activeController() {
    if (this._destroyed || !this._initialized || !this._controller) return null;
    return this._controller;
  }

  _boundedRoomId(roomId) {
    const raw = String(roomId || '').trim() || 'analysis_room';
    return raw.slice(0, MAX_ROOM_ID_LENGTH) || 'analysis_room';
  }

  _hexSize() {
    const size = Number(this.canvas?.config?.hexSize);
    return Number.isFinite(size) && size > 0 ? size : ANALYSIS_DEFAULT_HEX_SIZE;
  }

  _readContainerSize() {
    const el = this.container;
    if (!el) {
      return { width: ANALYSIS_DEFAULT_VIEWPORT.width, height: ANALYSIS_DEFAULT_VIEWPORT.height };
    }
    let width = Number.NaN;
    let height = Number.NaN;
    if (typeof el.getBoundingClientRect === 'function') {
      const rect = el.getBoundingClientRect();
      if (rect && typeof rect === 'object') {
        width = Number(rect.width);
        height = Number(rect.height);
      }
    }
    if ((!Number.isFinite(width) || width <= 0) && typeof el.clientWidth === 'number') {
      width = el.clientWidth;
    }
    if ((!Number.isFinite(height) || height <= 0) && typeof el.clientHeight === 'number') {
      height = el.clientHeight;
    }
    if (!Number.isFinite(width) || width <= 0) width = ANALYSIS_DEFAULT_VIEWPORT.width;
    if (!Number.isFinite(height) || height <= 0) height = ANALYSIS_DEFAULT_VIEWPORT.height;
    return { width: Math.max(1, width), height: Math.max(1, height) };
  }

  _getViewportSize() {
    const screen = this.canvas?.app?.screen;
    if (screen
      && Number.isFinite(screen.width)
      && Number.isFinite(screen.height)
      && screen.width > 0
      && screen.height > 0) {
      return { width: screen.width, height: screen.height };
    }
    return this._readContainerSize();
  }

  _manualCamera(zoom) {
    return {
      focus: null,
      center: { x: 0, y: 0 },
      zoom,
      rotation_degrees: 0,
      fit_mode: 'manual',
      padding: 0,
      viewport_size: this._getViewportSize(),
    };
  }

  _syncCameraFromStore(controller) {
    const camera = controller.getStore().scene.camera;
    this._applyCameraState(camera);
  }

  _applyCameraState(camera) {
    if (this._destroyed || !camera) return;
    const zoom = Number(camera.zoom);
    const centerX = Number(camera.center?.x);
    const centerY = Number(camera.center?.y);
    const rotationDegrees = Number(camera.rotation_degrees ?? 0);
    if (!Number.isFinite(zoom)
      || !Number.isFinite(centerX)
      || !Number.isFinite(centerY)
      || !Number.isFinite(rotationDegrees)) {
      fail('scene camera contains non-finite values');
    }
    const previousZoom = this._zoom;
    this._zoom = zoom;
    const size = this._getViewportSize();
    const radians = (rotationDegrees * Math.PI) / 180;
    const cos = Math.cos(radians);
    const sin = Math.sin(radians);
    const layerX = size.width / 2 - zoom * (cos * centerX + sin * centerY);
    const layerY = size.height / 2 - zoom * (-sin * centerX + cos * centerY);
    const canvas = this.canvas;
    if (canvas) {
      if (typeof canvas.setWorldRotation === 'function') {
        canvas.setWorldRotation(-radians);
      }
      if (typeof canvas.setWorldScale === 'function') {
        canvas.setWorldScale(zoom);
      }
      if (typeof canvas.setWorldPosition === 'function') {
        canvas.setWorldPosition(layerX, layerY);
      }
    }
    if (zoom !== previousZoom && this.bus) {
      this.bus.emit('canvas:zoom-changed', { scale: zoom });
    }
  }

  _bindDomEvents() {
    const container = this.container;
    if (!container || typeof container.addEventListener !== 'function') return;
    const add = (type, handler, options = false) => {
      container.addEventListener(type, handler, options);
      this._domBindings.push({ type, handler, options });
    };

    const pointFromEvent = (event) => {
      const clientX = Number(event?.clientX);
      const clientY = Number(event?.clientY);
      if (!Number.isFinite(clientX) || !Number.isFinite(clientY)) return null;
      let left = 0;
      let top = 0;
      if (typeof container.getBoundingClientRect === 'function') {
        const rect = container.getBoundingClientRect();
        if (rect && typeof rect === 'object') {
          left = Number(rect.left) || 0;
          top = Number(rect.top) || 0;
        }
      }
      return { x: clientX - left, y: clientY - top };
    };

    add('pointerdown', (event) => {
      const controller = this._activeController();
      if (!controller) return;
      const point = pointFromEvent(event);
      if (!point) return;
      const button = Number.isInteger(event.button) ? event.button : 0;
      const result = controller.getInteraction().handlePointerDown(point, { button });
      this._pointerDownPrimary = Boolean(result?.dragging) && button === 0;
    });

    add('pointermove', (event) => {
      const controller = this._activeController();
      if (!controller) return;
      const point = pointFromEvent(event);
      if (!point) return;
      controller.getInteraction().handlePointerMove(point);
    });

    add('pointerup', (event) => {
      const controller = this._activeController();
      const wasPrimary = this._pointerDownPrimary;
      this._pointerDownPrimary = false;
      if (!controller) return;
      const point = pointFromEvent(event);
      if (!point) return;
      const result = controller.getInteraction().handlePointerUp(point);
      if (wasPrimary && !result?.dragged) {
        const additive = Boolean(event.shiftKey || event.metaKey || event.ctrlKey);
        controller.getInteraction().handleClick(point, { additive });
      }
    });

    const handleLeave = () => {
      this._pointerDownPrimary = false;
      const controller = this._activeController();
      if (!controller) return;
      controller.getInteraction().handlePointerLeave();
    };
    add('pointerleave', handleLeave);
    add('pointercancel', handleLeave);

    add('wheel', (event) => {
      if (typeof event.preventDefault === 'function') event.preventDefault();
      const controller = this._activeController();
      if (!controller) return;
      const point = pointFromEvent(event);
      if (!point) return;
      const deltaY = Number(event.deltaY);
      if (!Number.isFinite(deltaY) || deltaY === 0) return;
      const camera = controller.getStore().scene.camera;
      const currentZoom = Number(camera.zoom);
      const nextZoom = clampZoom(currentZoom * Math.exp(-deltaY * this._wheelSensitivity));
      if (!Number.isFinite(nextZoom) || nextZoom === currentZoom) return;
      const factor = safeZoomFactor(currentZoom, nextZoom);
      controller.getViewport().zoomBy(factor, point);
    }, { passive: false });
  }

  _unbindDomEvents() {
    const container = this.container;
    if (container && typeof container.removeEventListener === 'function') {
      for (const binding of this._domBindings) {
        container.removeEventListener(binding.type, binding.handler, binding.options);
      }
    }
    this._domBindings = [];
    this._pointerDownPrimary = false;
  }

  _bindResize() {
    if (this._destroyed) return;
    this._onResize = () => this._handleContainerResize();
    if (typeof globalThis.ResizeObserver === 'function') {
      this._resizeObserver = new globalThis.ResizeObserver(this._onResize);
      this._resizeObserver.observe(this.container);
    } else if (typeof globalThis.window !== 'undefined'
      && typeof globalThis.window.addEventListener === 'function') {
      globalThis.window.addEventListener('resize', this._onResize);
    }
  }

  _teardownResize() {
    if (this._resizeObserver) {
      try { this._resizeObserver.disconnect(); } catch { /* noop */ }
      this._resizeObserver = null;
    }
    if (this._onResize
      && typeof globalThis.window !== 'undefined'
      && typeof globalThis.window.removeEventListener === 'function') {
      globalThis.window.removeEventListener('resize', this._onResize);
    }
    this._onResize = null;
  }

  _handleContainerResize() {
    if (this._destroyed || this._resizing) return;
    const controller = this._activeController();
    if (!controller || !this.canvas) return;
    const containerSize = this._readContainerSize();
    const last = this._lastViewportSize;
    if (last && containerSize.width === last.width && containerSize.height === last.height) {
      return;
    }
    this._resizing = true;
    try {
      if (typeof this.canvas.resizeToContainer === 'function') {
        this.canvas.resizeToContainer();
      }
      const nextSize = this._readContainerSize();
      this._lastViewportSize = nextSize;
      controller.getViewport().handleResize(nextSize.width, nextSize.height);
      this._applyCameraState(controller.getStore().scene.camera);
    } finally {
      this._resizing = false;
    }
  }
}

const bridgeApi = {
  createRenderer(container, options = {}) {
    return new DungeonAnalysisHexCanvasBridge(container, options);
  },
};

if (typeof globalThis.window !== 'undefined') {
  globalThis.window.DCAnalysisV2Bridge = bridgeApi;
  globalThis.window.DCAnalysisV2BridgeReady = Promise.resolve(bridgeApi);
}
