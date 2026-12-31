/**
 * @file Orchestrator tying map core modules to a MapSurfaceAdapter.
 *
 * Owns the MapSceneStore, MapAssetClient, TerrainTextureStore,
 * MapViewportController, and MapInteractionRouter for one mounted surface.
 * Surface adapters provide the scene document and surface-specific intents.
 */

import { MapScene } from './MapScene.js';
import { MapSceneStore, STORE_EVENTS } from './MapSceneStore.js';
import { MapPatchBuilder } from './MapPatchBuilder.js';
import { ASSET_CONTEXTS, MapAssetClient } from './MapAssetClient.js';
import { TerrainTextureStore } from './TerrainTextureStore.js';
import * as MapGeometry from './MapGeometry.js';
import {
  MapViewportController,
  applyCameraToHexCanvas,
} from './MapViewportController.js?v=20261231-r14-scope-zoom-clamp-1';
import { MapInteractionRouter } from './MapInteractionRouter.js?v=20261231-r14-scope-zoom-clamp-1';
import { MapSurfaceAdapter } from './MapSurfaceAdapter.js';

/** Default profile-to-asset-context mapping used by refreshAssets(). */
export const ASSET_CONTEXT_BY_PROFILE = Object.freeze({
  room_editor: 'room',
  dungeon_editor: 'dungeon',
  world_map: 'world',
});

function fail(message) {
  throw new Error(`MapController: ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function normalizeStringList(value, name) {
  if (!Array.isArray(value)) {
    fail(`${name} must be an array of non-empty strings`);
  }
  for (let i = 0; i < value.length; i += 1) {
    if (typeof value[i] !== 'string' || value[i].length === 0) {
      fail(`${name}[${i}] must be a non-empty string`);
    }
  }
  return value.slice();
}

function collectTerrainTypes(scene) {
  const types = new Set();
  for (const cell of scene.cells) {
    if (cell.terrain_type !== null) {
      types.add(cell.terrain_type);
    }
  }
  return Array.from(types).sort();
}

function collectObjectRefs(scene) {
  const refs = new Set();
  for (const placement of scene.placements) {
    if (placement.object_ref !== null) {
      refs.add(placement.object_ref);
    }
  }
  return Array.from(refs).sort();
}

/**
 * Coordinates the shared map modules around one MapSurfaceAdapter.
 */
export class MapController {
  /**
   * @param {MapSurfaceAdapter} adapter Concrete surface adapter subclass.
   * @param {object} [options]
   * @param {MapAssetClient} [options.assetClient] Defaults to new MapAssetClient().
   * @param {TerrainTextureStore} [options.textureStore] Defaults to a new store.
   * @param {('room'|'dungeon'|'district'|'world')} [options.assetContext]
   *   Overrides profile-derived asset catalog context.
   * @param {(scene: import('./MapScene.js').MapScene) => string} [options.resolveAssetContext]
   *   Dynamic alternative to options.assetContext.
   * @param {string} [options.sourceMap] Static source_map query value.
   * @param {(scene: import('./MapScene.js').MapScene) => string|null|undefined} [options.resolveSourceMap]
   *   Dynamic alternative to options.sourceMap.
   * @param {(scene: import('./MapScene.js').MapScene) => string[]} [options.resolveTerrainTypes]
   *   Overrides scene-derived terrain_types.
   * @param {(scene: import('./MapScene.js').MapScene) => string[]} [options.resolveObjectRefs]
   *   Overrides scene-derived object_refs.
   * @param {() => {width: number, height: number}} [options.getViewportSize]
   * @param {*} [options.viewportElement] Defaults to host when it looks like an element.
   * @param {(h3Index: string) => {q: number, r: number}} [options.h3ToAxial]
   *   Required for H3 scene cell geometry/fit operations.
   * @param {(axial: {q: number, r: number}) => string} [options.axialToH3]
   *   Required for H3 scene hit testing.
   * @param {number} [options.wheelSensitivity=0.0015]
   */
  constructor(adapter, options = {}) {
    if (!(adapter instanceof MapSurfaceAdapter)) {
      fail('adapter must be an instance of MapSurfaceAdapter');
    }
    if (!isPlainObject(options)) {
      fail('constructor options must be an object');
    }
    const assetClient = options.assetClient === undefined
      ? new MapAssetClient()
      : options.assetClient;
    // Accept structurally compatible clients: ES module query-string cache
    // busting gives the same source a distinct class identity per URL.
    if (
      assetClient === null
      || typeof assetClient !== 'object'
      || typeof assetClient.fetchAssets !== 'function'
    ) {
      fail('options.assetClient must be a MapAssetClient instance');
    }
    const textureStore = options.textureStore === undefined
      ? new TerrainTextureStore()
      : options.textureStore;
    if (!(textureStore instanceof TerrainTextureStore)) {
      fail('options.textureStore must be a TerrainTextureStore instance');
    }
    if (options.assetContext !== undefined) {
      if (!ASSET_CONTEXTS.includes(options.assetContext)) {
        fail(
          `options.assetContext "${String(options.assetContext)}" must be one of `
          + `${ASSET_CONTEXTS.join(', ')}`,
        );
      }
      if (options.resolveAssetContext !== undefined) {
        fail('options.assetContext and options.resolveAssetContext cannot both be set');
      }
    }
    if (
      options.resolveAssetContext !== undefined
      && typeof options.resolveAssetContext !== 'function'
    ) {
      fail('options.resolveAssetContext must be a function');
    }
    if (options.sourceMap !== undefined) {
      if (typeof options.sourceMap !== 'string' || options.sourceMap.length === 0) {
        fail('options.sourceMap must be a non-empty string when provided');
      }
      if (options.resolveSourceMap !== undefined) {
        fail('options.sourceMap and options.resolveSourceMap cannot both be set');
      }
    }
    for (const key of ['resolveSourceMap', 'resolveTerrainTypes', 'resolveObjectRefs']) {
      if (options[key] !== undefined && typeof options[key] !== 'function') {
        fail(`options.${key} must be a function`);
      }
    }
    for (const key of ['getViewportSize', 'h3ToAxial', 'axialToH3']) {
      if (options[key] !== undefined && typeof options[key] !== 'function') {
        fail(`options.${key} must be a function`);
      }
    }
    if (
      options.wheelSensitivity !== undefined
      && (
        typeof options.wheelSensitivity !== 'number'
        || !Number.isFinite(options.wheelSensitivity)
        || options.wheelSensitivity <= 0
      )
    ) {
      fail('options.wheelSensitivity must be a finite number > 0');
    }
    if (
      options.canvasFactory !== undefined
      && typeof options.canvasFactory !== 'function'
    ) {
      fail('options.canvasFactory must be a function');
    }
    if (
      options.canvasOptions !== undefined
      && !isPlainObject(options.canvasOptions)
    ) {
      fail('options.canvasOptions must be an object');
    }
    if (
      options.rendererPayload !== undefined
      && !isPlainObject(options.rendererPayload)
    ) {
      fail('options.rendererPayload must be an object');
    }
    if (
      options.canvasBus !== undefined
      && (
        !options.canvasBus
        || typeof options.canvasBus.on !== 'function'
        || typeof options.canvasBus.emit !== 'function'
      )
    ) {
      fail('options.canvasBus must provide on() and emit()');
    }
    this._adapter = adapter;
    this._assetClient = assetClient;
    this._textureStore = textureStore;
    this._options = { ...options };
    this._state = 'idle';
    this._store = null;
    this._viewport = null;
    this._interaction = null;
    this._unsubscribeAsset = null;
    this._unsubscribeScene = null;
    this._canvas = null;
    this._assetRequestSeq = 0;
  }

  /** @returns {'idle'|'initialized'|'disposed'} Current controller lifecycle state. */
  get state() {
    return this._state;
  }

  _requireInitialized(method) {
    if (this._state === 'disposed') {
      fail(`${method}() called after dispose()`);
    }
    if (this._state !== 'initialized') {
      fail(`${method}() requires init() first`);
    }
  }

  /**
   * Mount the adapter, load and normalize its scene, and wire controllers.
   *
   * @param {*} host DOM element or host handle passed to adapter.mount().
   * @param {object} [settings] Adapter-specific mount settings.
   * @returns {Promise<import('./MapScene.js').MapScene>} Loaded immutable scene.
   */
  async init(host, settings = {}) {
    if (this._state === 'disposed') {
      fail('init() called after dispose()');
    }
    if (this._state === 'initialized') {
      fail('init() called more than once');
    }
    if (host === undefined || host === null) {
      fail('init(host, settings) requires a host');
    }
    if (!isPlainObject(settings)) {
      fail('init(host, settings) settings must be an object');
    }
    const options = this._options;
    let mounted = false;
    let unsubscribeAsset = null;
    let unsubscribeScene = null;
    let canvas = null;
    try {
      await this._adapter.mount(host, settings);
      mounted = true;
      const rawScene = await this._adapter.loadScene();
      const scene = new MapScene(rawScene);
      const store = new MapSceneStore(scene);

      const viewportOptions = {};
      if (options.getViewportSize !== undefined) {
        viewportOptions.getViewportSize = options.getViewportSize;
      }
      if (options.h3ToAxial !== undefined) {
        viewportOptions.h3ToAxial = options.h3ToAxial;
      }
      let viewportElement = null;
      if (options.viewportElement !== undefined) {
        viewportElement = options.viewportElement;
      } else if (
        host
        && (
          typeof host.getBoundingClientRect === 'function'
          || typeof host.clientWidth === 'number'
        )
      ) {
        viewportElement = host;
      }
      if (viewportElement !== null) {
        viewportOptions.viewportElement = viewportElement;
      }
      const viewport = new MapViewportController(store, viewportOptions);

      let routerGetViewportSize = options.getViewportSize;
      if (routerGetViewportSize === undefined && viewportElement !== null) {
        routerGetViewportSize = () => viewport.getViewportSize();
      }
      const interactionOptions = { viewportController: viewport };
      if (routerGetViewportSize !== undefined) {
        interactionOptions.getViewportSize = routerGetViewportSize;
      }
      if (options.h3ToAxial !== undefined) {
        interactionOptions.h3ToAxial = options.h3ToAxial;
      }
      if (options.axialToH3 !== undefined) {
        interactionOptions.axialToH3 = options.axialToH3;
      }
      if (options.wheelSensitivity !== undefined) {
        interactionOptions.wheelSensitivity = options.wheelSensitivity;
      }
      const interaction = new MapInteractionRouter(store, interactionOptions);

      this._textureStore.syncFromScene(scene);
      unsubscribeAsset = store.on(STORE_EVENTS.ASSET_CHANGED, (event) => {
        this._textureStore.updateAsset(event.asset);
      });
      unsubscribeScene = store.on(STORE_EVENTS.CHANGE, (event) => {
        if (!this._canvas) return;
        if (typeof this._canvas.applyPatch === 'function') {
          this._canvas.applyPatch(event.patch, event.scene);
        } else if (typeof this._canvas.setScene === 'function') {
          this._canvas.setScene({
            scene: event.scene,
            renderer: this._options.rendererPayload,
          });
        }
      });

      if (options.canvasFactory !== undefined) {
        canvas = options.canvasFactory(
          host,
          options.canvasBus,
          options.canvasOptions || {},
        );
        if (!canvas || typeof canvas !== 'object') {
          fail('options.canvasFactory must return a canvas object');
        }
        if (!canvas.app && typeof canvas.init === 'function') {
          canvas.init();
        }
        if (typeof canvas.setScene === 'function') {
          canvas.setScene({
            scene,
            renderer: options.rendererPayload,
          });
        }
        if (typeof canvas.setViewport === 'function') {
          const size = canvas.app?.screen?.width > 0
            ? { width: canvas.app.screen.width, height: canvas.app.screen.height }
            : scene.camera.viewport_size;
          canvas.setViewport(scene.camera, size);
        } else if (
          typeof canvas.setWorldPosition === 'function'
          && typeof canvas.setWorldScale === 'function'
          && typeof canvas.setWorldRotation === 'function'
        ) {
          applyCameraToHexCanvas(canvas, scene.camera);
        }
      }

      this._store = store;
      this._viewport = viewport;
      this._interaction = interaction;
      this._unsubscribeAsset = unsubscribeAsset;
      this._unsubscribeScene = unsubscribeScene;
      this._canvas = canvas;
      this._state = 'initialized';
      return scene;
    } catch (error) {
      if (unsubscribeScene) {
        unsubscribeScene();
      }
      if (unsubscribeAsset) {
        unsubscribeAsset();
      }
      if (canvas && typeof canvas.destroy === 'function') {
        try {
          canvas.destroy();
        } catch (canvasError) {
          console.error('MapController: canvas destroy after init failure failed:', canvasError);
        }
      }
      if (mounted) {
        try {
          await this._adapter.teardown();
        } catch (teardownError) {
          console.error('MapController: adapter teardown after init failure failed:', teardownError);
        }
      }
      throw error;
    }
  }

  /**
   * Build the GET /api/map/assets query for the current scene.
   *
   * @returns {{context: string, terrain_types: string[], object_refs: string[], source_map?: string}}
   */
  _buildAssetQuery() {
    const scene = this._store.scene;
    const context = this._resolveAssetContext(scene);
    const terrainTypes = this._resolveTerrainTypes(scene);
    const objectRefs = this._resolveObjectRefs(scene);
    const sourceMap = this._resolveSourceMap(scene);
    const query = {
      context,
      terrain_types: terrainTypes,
      object_refs: objectRefs,
    };
    if (sourceMap !== null) {
      query.source_map = sourceMap;
    }
    return query;
  }

  _resolveAssetContext(scene) {
    let context;
    if (this._options.assetContext !== undefined) {
      context = this._options.assetContext;
    } else if (this._options.resolveAssetContext !== undefined) {
      context = this._options.resolveAssetContext(scene);
    } else {
      context = ASSET_CONTEXT_BY_PROFILE[scene.profile];
      if (context === undefined) {
        fail(
          `refreshAssets() requires options.assetContext or options.resolveAssetContext `
          + `for profile "${scene.profile}" (contexts: ${ASSET_CONTEXTS.join(', ')})`,
        );
      }
    }
    if (!ASSET_CONTEXTS.includes(context)) {
      fail(
        `resolved asset context "${String(context)}" must be one of `
        + `${ASSET_CONTEXTS.join(', ')}`,
      );
    }
    return context;
  }

  _resolveTerrainTypes(scene) {
    if (this._options.resolveTerrainTypes !== undefined) {
      return normalizeStringList(
        this._options.resolveTerrainTypes(scene),
        'resolveTerrainTypes(scene) result',
      );
    }
    return collectTerrainTypes(scene);
  }

  _resolveObjectRefs(scene) {
    if (this._options.resolveObjectRefs !== undefined) {
      return normalizeStringList(
        this._options.resolveObjectRefs(scene),
        'resolveObjectRefs(scene) result',
      );
    }
    return collectObjectRefs(scene);
  }

  _resolveSourceMap(scene) {
    let sourceMap;
    if (this._options.sourceMap !== undefined) {
      sourceMap = this._options.sourceMap;
    } else if (this._options.resolveSourceMap !== undefined) {
      sourceMap = this._options.resolveSourceMap(scene);
    } else {
      return null;
    }
    if (sourceMap === undefined || sourceMap === null) {
      return null;
    }
    if (typeof sourceMap !== 'string' || sourceMap.length === 0) {
      fail('resolved source_map must be a non-empty string or null');
    }
    return sourceMap;
  }

  _assertTerrainTypesBound(scene, terrainTypes) {
    const bound = new Set(collectTerrainTypes(scene));
    for (const asset of scene.assets) {
      if (asset.kind === 'terrain' && asset.asset_key.startsWith('terrain:')) {
        bound.add(asset.asset_key.slice('terrain:'.length));
      }
    }
    for (const terrainType of terrainTypes) {
      if (!bound.has(terrainType)) {
        fail(
          `terrain type "${terrainType}" is not bound to any cell or terrain asset in the `
          + `current scene`,
        );
      }
    }
  }

  _markTerrainLoadFailures(terrainTypes, error) {
    const detail = error instanceof Error ? error.message : String(error);
    for (const terrainType of terrainTypes) {
      const state = this._textureStore.getState(terrainType);
      if (state && state.status === 'loading') {
        this._textureStore.reportLoadFailure(
          terrainType,
          'load_failed',
          `asset refresh failed: ${detail}`,
        );
      }
    }
  }

  /**
   * Fetch the asset catalog for the current scene and apply records to the store.
   *
   * Only records whose asset_key already exists in the scene are applied
   * (map-scene-patch-v1 set_asset cannot add assets); unmatched keys are
   * returned explicitly. HTTP/contract failures throw after marking affected
   * terrain states as missing with missing_reason "load_failed".
   *
   * @param {{signal?: AbortSignal}} [requestOptions]
   * @returns {Promise<{
   *   query: object,
   *   records: Array<object>,
   *   appliedKeys: string[],
   *   unmatchedKeys: string[],
   *   scene: import('./MapScene.js').MapScene,
   *   revision: number,
   * }>}
   */
  async refreshAssets(requestOptions = {}) {
    this._requireInitialized('refreshAssets');
    if (!isPlainObject(requestOptions)) {
      fail('refreshAssets requestOptions must be an object');
    }
    const query = this._buildAssetQuery();
    const terrainTypes = query.terrain_types;
    this._assertTerrainTypesBound(this._store.scene, terrainTypes);
    const requestSeq = ++this._assetRequestSeq;
    if (terrainTypes.length > 0) {
      this._textureStore.beginLoading(terrainTypes);
    }
    let records;
    try {
      records = await this._assetClient.fetchAssets(query, requestOptions);
    } catch (error) {
      if (requestSeq === this._assetRequestSeq && this._state === 'initialized') {
        this._markTerrainLoadFailures(terrainTypes, error);
      }
      throw error;
    }
    if (requestSeq !== this._assetRequestSeq || this._state !== 'initialized') {
      return {
        query,
        records,
        appliedKeys: [],
        unmatchedKeys: [],
        stale: true,
        scene: this._store ? this._store.scene : null,
        revision: this._store ? this._store.revision : 0,
      };
    }
    const current = this._store.scene;
    const knownKeys = new Set(current.assets.map((asset) => asset.asset_key));
    const appliedKeys = [];
    const unmatchedKeys = [];
    const recordsByKey = new Map();
    for (const record of records) {
      if (knownKeys.has(record.asset_key)) {
        if (recordsByKey.has(record.asset_key)) {
          const error = new Error(
            `MapController: asset catalog returned duplicate record for asset_key `
            + `"${record.asset_key}"`,
          );
          if (requestSeq === this._assetRequestSeq && this._state === 'initialized') {
            this._markTerrainLoadFailures(terrainTypes, error);
          }
          throw error;
        }
        recordsByKey.set(record.asset_key, record);
        appliedKeys.push(record.asset_key);
      } else {
        unmatchedKeys.push(record.asset_key);
      }
    }
    try {
      if (recordsByKey.size > 0) {
        const builder = new MapPatchBuilder({
          sceneId: current.sceneId,
          baseRevision: current.revision,
          source: 'asset_loader',
        });
        for (const record of recordsByKey.values()) {
          builder.setAsset(record);
        }
        this._store.applyPatch(builder.build());
      }
    } catch (error) {
      if (requestSeq === this._assetRequestSeq && this._state === 'initialized') {
        this._markTerrainLoadFailures(terrainTypes, error);
      }
      throw error;
    }
    for (const terrainType of terrainTypes) {
      const state = this._textureStore.getState(terrainType);
      if (state && state.status === 'loading') {
        this._textureStore.reportLoadFailure(
          terrainType,
          'load_failed',
          'asset catalog response did not resolve this terrain asset',
        );
      }
    }
    return {
      query,
      records,
      appliedKeys,
      unmatchedKeys,
      scene: this._store.scene,
      revision: this._store.revision,
    };
  }

  /**
   * Push currently available terrain texture URLs into a HexCanvas instance.
   *
   * @param {{setTerrainTextures: Function}} hexCanvas
   * @returns {*} HexCanvas.setTerrainTextures() return value.
   */
  applyTerrainTextures(hexCanvas) {
    this._requireInitialized('applyTerrainTextures');
    if (!hexCanvas || typeof hexCanvas.setTerrainTextures !== 'function') {
      fail('applyTerrainTextures requires a HexCanvas with setTerrainTextures()');
    }
    return hexCanvas.setTerrainTextures(this._textureStore.getTextureMap());
  }

  /** @returns {MapSurfaceAdapter} */
  getAdapter() {
    return this._adapter;
  }

  /** @returns {MapSceneStore} */
  getStore() {
    this._requireInitialized('getStore');
    return this._store;
  }

  /** @returns {import('./MapScene.js').MapScene} */
  getScene() {
    this._requireInitialized('getScene');
    return this._store.scene;
  }

  /** @returns {TerrainTextureStore} */
  getTextureStore() {
    this._requireInitialized('getTextureStore');
    return this._textureStore;
  }

  /** @returns {MapViewportController} */
  getViewport() {
    this._requireInitialized('getViewport');
    return this._viewport;
  }

  /** @returns {MapInteractionRouter} */
  getInteraction() {
    this._requireInitialized('getInteraction');
    return this._interaction;
  }

  /** @returns {*} Controller-owned HexCanvas, or null when canvas ownership is disabled. */
  getCanvas() {
    this._requireInitialized('getCanvas');
    return this._canvas;
  }

  /** @returns {MapAssetClient} */
  getAssetClient() {
    return this._assetClient;
  }

  /** @returns {typeof MapGeometry} Shared geometry helper module namespace. */
  getGeometry() {
    return MapGeometry;
  }

  /**
   * Release store subscriptions and tear down the surface adapter.
   *
   * @returns {Promise<void>}
   */
  async dispose() {
    if (this._state === 'disposed') {
      fail('dispose() called more than once');
    }
    if (this._state !== 'initialized') {
      fail('dispose() requires init() first');
    }
    this._assetRequestSeq += 1;
    if (this._unsubscribeAsset) {
      this._unsubscribeAsset();
      this._unsubscribeAsset = null;
    }
    if (this._unsubscribeScene) {
      this._unsubscribeScene();
      this._unsubscribeScene = null;
    }
    if (this._canvas && typeof this._canvas.destroy === 'function') {
      this._canvas.destroy();
    }
    this._canvas = null;
    let teardownError = null;
    try {
      await this._adapter.teardown();
    } catch (error) {
      teardownError = error;
    }
    this._store = null;
    this._viewport = null;
    this._interaction = null;
    this._state = 'disposed';
    if (teardownError !== null) {
      const reason = teardownError instanceof Error
        ? teardownError.message
        : String(teardownError);
      throw new Error(`MapController: adapter teardown failed: ${reason}`, { cause: teardownError });
    }
  }
}
