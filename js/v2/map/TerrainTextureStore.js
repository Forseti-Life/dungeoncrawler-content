/**
 * @file Terrain texture cache with explicit available/missing/loading state.
 *
 * Maps MapScene terrain types to validated terrain asset records and exposes
 * texture URLs for HexCanvas.setTerrainTextures(). Missing or failed terrain
 * assets are retained with an explicit missing_reason rather than dropped.
 */

import { MISSING_REASONS, validateAssetRecord } from './MapScene.js';

/** Allowed terrain texture cache statuses. */
export const TERRAIN_STATUSES = Object.freeze(['available', 'missing', 'loading']);

function fail(message) {
  throw new Error(`TerrainTextureStore: ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function makeState(fields) {
  return Object.freeze({
    terrain_type: fields.terrain_type,
    status: fields.status,
    asset_key: fields.asset_key === undefined ? null : fields.asset_key,
    url: fields.url === undefined ? null : fields.url,
    missing_reason: fields.missing_reason === undefined ? null : fields.missing_reason,
    asset_status: fields.asset_status === undefined ? null : fields.asset_status,
    detail: fields.detail === undefined ? null : fields.detail,
  });
}

function statesEqual(a, b) {
  if (!a || !b) {
    return false;
  }
  return a.status === b.status
    && a.asset_key === b.asset_key
    && a.url === b.url
    && a.missing_reason === b.missing_reason
    && a.asset_status === b.asset_status
    && a.detail === b.detail;
}

function deriveStateFromAsset(terrainType, assetKey, asset) {
  if (asset === undefined) {
    return makeState({
      terrain_type: terrainType,
      status: 'missing',
      asset_key: assetKey,
      missing_reason: 'unset',
      detail: `no asset record for terrain asset_key "${assetKey}"`,
    });
  }
  validateAssetRecord(asset, `terrain "${terrainType}" asset`);
  if (asset.kind !== 'terrain') {
    fail(
      `terrain "${terrainType}" references asset "${asset.asset_key}" of kind `
      + `"${asset.kind}", expected "terrain"`,
    );
  }
  if (asset.status === 'available') {
    return makeState({
      terrain_type: terrainType,
      status: 'available',
      asset_key: asset.asset_key,
      url: asset.url,
      asset_status: 'available',
    });
  }
  if (asset.status === 'missing') {
    return makeState({
      terrain_type: terrainType,
      status: 'missing',
      asset_key: asset.asset_key,
      missing_reason: asset.missing_reason,
      asset_status: 'missing',
      detail: `asset record reports missing_reason "${asset.missing_reason}"`,
    });
  }
  return makeState({
    terrain_type: terrainType,
    status: 'missing',
    asset_key: asset.asset_key,
    missing_reason: 'unsupported_type',
    asset_status: 'not_applicable',
    detail: 'asset record has status "not_applicable" for a terrain cell',
  });
}

/**
 * Caches terrain texture states keyed by terrain_type.
 */
export class TerrainTextureStore {
  constructor() {
    this._states = new Map();
    this._assetKeyByTerrain = new Map();
    this._terrainTypesByAssetKey = new Map();
    this._listeners = new Set();
  }

  /**
   * Subscribe to terrain state change events.
   *
   * Event shape: `{type: 'terrain:state', terrain_type, state, previous}` or
   * `{type: 'terrain:removed', terrain_type, previous}`.
   *
   * @param {(event: object) => void} listener
   * @returns {() => void} Unsubscribe function.
   */
  subscribe(listener) {
    if (typeof listener !== 'function') {
      fail('listener must be a function');
    }
    this._listeners.add(listener);
    return () => this._listeners.delete(listener);
  }

  _emit(event) {
    for (const listener of Array.from(this._listeners)) {
      try {
        listener(event);
      } catch (error) {
        console.error('TerrainTextureStore listener failed:', error);
      }
    }
  }

  _setState(terrainType, nextState) {
    const previous = this._states.get(terrainType) || null;
    if (statesEqual(previous, nextState)) {
      return;
    }
    this._states.set(terrainType, nextState);
    this._emit({
      type: 'terrain:state',
      terrain_type: terrainType,
      state: nextState,
      previous,
    });
  }

  /**
   * Synchronize terrain types from a MapScene or raw scene document.
   *
   * Cells with terrain_type must carry terrain_asset_key; conflicting asset
   * keys for one terrain type are rejected.
   *
   * @param {import('./MapScene.js').MapScene|object} scene
   * @returns {void}
   */
  syncFromScene(scene) {
    const raw = scene && typeof scene.toJSON === 'function' ? scene.toJSON() : scene;
    if (!isPlainObject(raw) || !Array.isArray(raw.cells) || !Array.isArray(raw.assets)) {
      fail('syncFromScene requires a MapScene or scene object with cells and assets arrays');
    }
    const assetIndex = new Map();
    for (const asset of raw.assets) {
      assetIndex.set(asset.asset_key, asset);
    }
    const nextAssetKeyByTerrain = new Map();
    for (let i = 0; i < raw.cells.length; i += 1) {
      const cell = raw.cells[i];
      const cellPath = `scene.cells[${i}]`;
      if (!isPlainObject(cell)) {
        fail(`${cellPath} must be an object`);
      }
      if (cell.terrain_type === null && cell.terrain_asset_key !== null) {
        fail(`${cellPath} has terrain_asset_key without terrain_type`);
      }
      if (cell.terrain_type === null) {
        continue;
      }
      if (typeof cell.terrain_type !== 'string' || cell.terrain_type.length === 0) {
        fail(`${cellPath}.terrain_type must be a non-empty string when set`);
      }
      if (typeof cell.terrain_asset_key !== 'string' || cell.terrain_asset_key.length === 0) {
        fail(
          `${cellPath} terrain "${cell.terrain_type}" is missing terrain_asset_key`,
        );
      }
      const existingKey = nextAssetKeyByTerrain.get(cell.terrain_type);
      if (existingKey !== undefined && existingKey !== cell.terrain_asset_key) {
        fail(
          `terrain type "${cell.terrain_type}" is bound to conflicting asset keys `
          + `"${existingKey}" and "${cell.terrain_asset_key}"`,
        );
      }
      nextAssetKeyByTerrain.set(cell.terrain_type, cell.terrain_asset_key);
    }

    this._assetKeyByTerrain = nextAssetKeyByTerrain;
    this._terrainTypesByAssetKey = new Map();
    for (const [terrainType, assetKey] of nextAssetKeyByTerrain.entries()) {
      if (!this._terrainTypesByAssetKey.has(assetKey)) {
        this._terrainTypesByAssetKey.set(assetKey, []);
      }
      this._terrainTypesByAssetKey.get(assetKey).push(terrainType);
    }

    for (const terrainType of Array.from(this._states.keys())) {
      if (!nextAssetKeyByTerrain.has(terrainType)) {
        const previous = this._states.get(terrainType);
        this._states.delete(terrainType);
        this._emit({ type: 'terrain:removed', terrain_type: terrainType, previous });
      }
    }

    for (const [terrainType, assetKey] of nextAssetKeyByTerrain.entries()) {
      const existing = this._states.get(terrainType) || null;
      if (
        existing
        && existing.status === 'loading'
        && existing.asset_key === assetKey
      ) {
        continue;
      }
      const next = deriveStateFromAsset(terrainType, assetKey, assetIndex.get(assetKey));
      this._setState(terrainType, next);
    }
  }

  /**
   * Apply a single updated terrain asset record (e.g. from a scene set_asset).
   *
   * @param {object} asset
   * @returns {void}
   */
  updateAsset(asset) {
    if (!isPlainObject(asset) || typeof asset.asset_key !== 'string') {
      fail('updateAsset requires an asset record with asset_key');
    }
    const terrainTypes = this._terrainTypesByAssetKey.get(asset.asset_key);
    if (!terrainTypes || terrainTypes.length === 0) {
      return;
    }
    for (const terrainType of terrainTypes) {
      const next = deriveStateFromAsset(terrainType, asset.asset_key, asset);
      this._setState(terrainType, next);
    }
  }

  /**
   * Mark terrain types as explicitly loading.
   *
   * @param {string|string[]} terrainTypes
   * @returns {void}
   */
  beginLoading(terrainTypes) {
    const list = Array.isArray(terrainTypes) ? terrainTypes : [terrainTypes];
    for (const terrainType of list) {
      if (!this._assetKeyByTerrain.has(terrainType)) {
        fail(`cannot mark unknown terrain type "${String(terrainType)}" as loading`);
      }
      const previous = this._states.get(terrainType) || null;
      this._setState(
        terrainType,
        makeState({
          terrain_type: terrainType,
          status: 'loading',
          asset_key: this._assetKeyByTerrain.get(terrainType),
          detail: previous && previous.url ? `reloading from ${previous.url}` : null,
        }),
      );
    }
  }

  /**
   * Record an explicit texture load failure for a terrain type.
   *
   * @param {string} terrainType
   * @param {string} [reason='load_failed']
   * @param {string} [detail='']
   * @returns {void}
   */
  reportLoadFailure(terrainType, reason = 'load_failed', detail = '') {
    if (!this._assetKeyByTerrain.has(terrainType)) {
      fail(`cannot record failure for unknown terrain type "${String(terrainType)}"`);
    }
    if (!MISSING_REASONS.includes(reason) || reason === 'unset') {
      fail(
        `reportLoadFailure reason "${String(reason)}" must be one of `
        + `${MISSING_REASONS.filter((item) => item !== 'unset').join(', ')}`,
      );
    }
    const previous = this._states.get(terrainType) || null;
    this._setState(
      terrainType,
      makeState({
        terrain_type: terrainType,
        status: 'missing',
        asset_key: this._assetKeyByTerrain.get(terrainType),
        missing_reason: reason,
        detail: detail || (previous && previous.url ? `failed to load ${previous.url}` : null),
      }),
    );
  }

  /**
   * @param {string} terrainType
   * @returns {Readonly<object>|undefined}
   */
  getState(terrainType) {
    return this._states.get(terrainType);
  }

  /**
   * @returns {Map<string, Readonly<object>>} Copy of all terrain states.
   */
  getStates() {
    return new Map(this._states);
  }

  /**
   * @returns {ReadonlyArray<object>} States whose status is "missing".
   */
  getMissingStates() {
    return Array.from(this._states.values()).filter((state) => state.status === 'missing');
  }

  /**
   * Get the texture URL for an available terrain type.
   *
   * @param {string} terrainType
   * @returns {string|null} URL when available, null otherwise.
   */
  getTextureUrl(terrainType) {
    const state = this._states.get(terrainType);
    if (!state) {
      fail(`unknown terrain type "${String(terrainType)}"`);
    }
    return state.status === 'available' ? state.url : null;
  }

  /**
   * Build the Map<terrain_type, url> expected by HexCanvas.setTerrainTextures().
   *
   * Only available entries are included; missing/loading states stay visible
   * via getStates()/getMissingStates().
   *
   * @returns {Map<string, string>}
   */
  getTextureMap() {
    const map = new Map();
    for (const state of this._states.values()) {
      if (state.status === 'available' && typeof state.url === 'string' && state.url.length > 0) {
        map.set(state.terrain_type, state.url);
      }
    }
    return map;
  }
}
