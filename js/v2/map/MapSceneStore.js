/**
 * @file Single-source-of-truth store for a MapScene.
 *
 * Applies map-scene-patch-v1 documents atomically, rejects revision/scene
 * mismatches loudly, and emits explicit change events to subscribers.
 */

import {
  LAYER_CAPABILITY_BY_ID,
  MapScene,
  validateAssetRecord,
  validateCamera,
  validateCapabilities,
  validateSelection,
} from './MapScene.js';
import {
  PATCH_OPERATION_SOURCES,
  PATCH_SCHEMA_VERSION,
  PATCH_SOURCES,
  operationTargetKey,
} from './MapPatchBuilder.js';

/** Event type names emitted by MapSceneStore. */
export const STORE_EVENTS = Object.freeze({
  CHANGE: 'change',
  SELECTION_CHANGED: 'selection:changed',
  CAMERA_CHANGED: 'camera:changed',
  LAYER_VISIBILITY_CHANGED: 'layer:visibility:changed',
  CAPABILITIES_CHANGED: 'capabilities:changed',
  ASSET_CHANGED: 'asset:changed',
});

const PATCH_KEYS = Object.freeze([
  'schema_version',
  'scene_id',
  'base_revision',
  'source',
  'operations',
]);

const MAX_OPERATIONS = 500;

function fail(message) {
  throw new Error(`MapSceneStore: ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function cloneJson(value, path = 'value') {
  if (value === null || typeof value !== 'object') {
    if (value === undefined || typeof value === 'function' || typeof value === 'symbol') {
      fail(`${path} contains non-serializable value of type ${typeof value}`);
    }
    return value;
  }
  if (Array.isArray(value)) {
    return value.map((item, index) => cloneJson(item, `${path}[${index}]`));
  }
  const clone = {};
  for (const [key, item] of Object.entries(value)) {
    clone[key] = cloneJson(item, `${path}.${key}`);
  }
  return clone;
}

function assertExactKeys(value, keys, path) {
  const expected = new Set(keys);
  for (const key of Object.keys(value)) {
    if (!expected.has(key)) {
      fail(`${path}.${key} is not an allowed field`);
    }
  }
  for (const key of keys) {
    if (!Object.prototype.hasOwnProperty.call(value, key)) {
      fail(`${path}.${key} is required`);
    }
  }
}

function validatePatchEnvelope(patch, sceneId, currentRevision) {
  if (!isPlainObject(patch)) {
    fail('patch must be an object');
  }
  assertExactKeys(patch, PATCH_KEYS, 'patch');
  if (patch.schema_version !== PATCH_SCHEMA_VERSION) {
    fail(`patch.schema_version must be "${PATCH_SCHEMA_VERSION}", got "${String(patch.schema_version)}"`);
  }
  if (patch.scene_id !== sceneId) {
    fail(`patch.scene_id "${String(patch.scene_id)}" does not match scene "${sceneId}"`);
  }
  if (!Number.isInteger(patch.base_revision) || patch.base_revision < 0) {
    fail(`patch.base_revision must be an integer >= 0, got ${String(patch.base_revision)}`);
  }
  if (patch.base_revision !== currentRevision) {
    fail(
      `revision mismatch for scene "${sceneId}": store revision is ${currentRevision} `
      + `but patch base_revision is ${patch.base_revision}`,
    );
  }
  if (!PATCH_SOURCES.includes(patch.source)) {
    fail(`patch.source "${String(patch.source)}" must be one of ${PATCH_SOURCES.join(', ')}`);
  }
  if (!Array.isArray(patch.operations) || patch.operations.length === 0) {
    fail('patch.operations must be a non-empty array');
  }
  if (patch.operations.length > MAX_OPERATIONS) {
    fail(`patch.operations exceeds maximum of ${MAX_OPERATIONS}`);
  }
}

function validateOperation(operation, source, path) {
  if (!isPlainObject(operation)) {
    fail(`${path} must be an object`);
  }
  const op = operation.op;
  if (typeof op !== 'string' || !Object.prototype.hasOwnProperty.call(PATCH_OPERATION_SOURCES, op)) {
    fail(`${path}.op has unsupported value "${String(op)}"`);
  }
  const allowedSources = PATCH_OPERATION_SOURCES[op];
  if (!allowedSources.includes(source)) {
    fail(
      `${path}.op "${op}" is not allowed for source "${source}" `
      + `(allowed: ${allowedSources.join(', ')})`,
    );
  }
  if (op === 'set_selection') {
    assertExactKeys(operation, ['op', 'selection'], path);
  } else if (op === 'set_camera') {
    assertExactKeys(operation, ['op', 'camera'], path);
  } else if (op === 'set_layer_visibility') {
    assertExactKeys(operation, ['op', 'layer_id', 'visible'], path);
    if (typeof operation.layer_id !== 'string' || operation.layer_id.length === 0) {
      fail(`${path}.layer_id must be a non-empty string`);
    }
    if (typeof operation.visible !== 'boolean') {
      fail(`${path}.visible must be a boolean`);
    }
  } else if (op === 'set_capabilities') {
    assertExactKeys(operation, ['op', 'capabilities'], path);
  } else if (op === 'set_asset') {
    assertExactKeys(operation, ['op', 'asset'], path);
  }
}

function cellKeySet(scene) {
  return new Set(scene.cells.map((cell) => cell.cell_key));
}

function placementIdSet(scene) {
  return new Set(scene.placements.map((placement) => placement.placement_id));
}

function applySetSelection(scene, operation, path) {
  const selection = operation.selection;
  if (!isPlainObject(selection)) {
    fail(`${path}.selection must be an object`);
  }
  validateSelection(
    selection,
    { cellIndex: new Set(scene.cells.map((cell) => cell.cell_key)), placementIndex: new Set(scene.placements.map((placement) => placement.placement_id)) },
    `${path}.selection`,
  );
  return { scene: { ...scene, selection: cloneJson(selection, `${path}.selection`) }, event: {
    type: STORE_EVENTS.SELECTION_CHANGED,
    selection,
  } };
}

function applySetCamera(scene, operation, path) {
  const camera = operation.camera;
  if (!isPlainObject(camera)) {
    fail(`${path}.camera must be an object`);
  }
  validateCamera(
    camera,
    { bounds: scene.bounds, cellKeys: cellKeySet(scene) },
    `${path}.camera`,
  );
  return { scene: { ...scene, camera: cloneJson(camera, `${path}.camera`) }, event: {
    type: STORE_EVENTS.CAMERA_CHANGED,
    camera,
  } };
}

function applySetLayerVisibility(scene, operation, path) {
  const index = scene.layers.findIndex((layer) => layer.id === operation.layer_id);
  if (index === -1) {
    fail(`${path}.layer_id references unknown layer "${operation.layer_id}"`);
  }
  const layer = scene.layers[index];
  const capabilityKey = LAYER_CAPABILITY_BY_ID[layer.id];
  if (operation.visible === true && capabilityKey && scene.capabilities[capabilityKey] !== true) {
    fail(
      `${path} cannot make layer "${layer.id}" visible while capability `
      + `"${capabilityKey}" is false`,
    );
  }
  const layers = scene.layers.slice();
  layers[index] = { ...layer, visible: operation.visible };
  return { scene: { ...scene, layers }, event: {
    type: STORE_EVENTS.LAYER_VISIBILITY_CHANGED,
    layer_id: layer.id,
    visible: operation.visible,
  } };
}

function applySetCapabilities(scene, operation, path) {
  const capabilities = operation.capabilities;
  if (!isPlainObject(capabilities)) {
    fail(`${path}.capabilities must be an object`);
  }
  validateCapabilities(capabilities, scene.profile, `${path}.capabilities`);
  for (const layer of scene.layers) {
    const capabilityKey = LAYER_CAPABILITY_BY_ID[layer.id];
    if (capabilityKey && layer.visible && capabilities[capabilityKey] !== true) {
      fail(
        `${path}.capabilities disables "${capabilityKey}" while layer "${layer.id}" is visible`,
      );
    }
  }
  return { scene: { ...scene, capabilities: cloneJson(capabilities, `${path}.capabilities`) }, event: {
    type: STORE_EVENTS.CAPABILITIES_CHANGED,
    capabilities,
  } };
}

function applySetAsset(scene, operation, path) {
  const asset = operation.asset;
  if (!isPlainObject(asset)) {
    fail(`${path}.asset must be an object`);
  }
  validateAssetRecord(asset, `${path}.asset`);
  const index = scene.assets.findIndex((item) => item.asset_key === asset.asset_key);
  if (index === -1) {
    fail(`${path}.asset.asset_key "${asset.asset_key}" does not exist in scene assets`);
  }
  const previous = scene.assets[index];
  if (asset.kind !== previous.kind) {
    fail(
      `${path}.asset "${asset.asset_key}" cannot change kind from `
      + `"${previous.kind}" to "${asset.kind}"`,
    );
  }
  if (asset.variant !== previous.variant) {
    fail(
      `${path}.asset "${asset.asset_key}" cannot change variant from `
      + `${JSON.stringify(previous.variant)} to ${JSON.stringify(asset.variant)}`,
    );
  }
  const assets = scene.assets.slice();
  assets[index] = cloneJson(asset, `${path}.asset`);
  return { scene: { ...scene, assets }, event: {
    type: STORE_EVENTS.ASSET_CHANGED,
    asset,
    previous,
  } };
}

function applyOperation(scene, operation, source, path) {
  validateOperation(operation, source, path);
  if (operation.op === 'set_selection') {
    return applySetSelection(scene, operation, path);
  }
  if (operation.op === 'set_camera') {
    return applySetCamera(scene, operation, path);
  }
  if (operation.op === 'set_layer_visibility') {
    return applySetLayerVisibility(scene, operation, path);
  }
  if (operation.op === 'set_capabilities') {
    return applySetCapabilities(scene, operation, path);
  }
  if (operation.op === 'set_asset') {
    return applySetAsset(scene, operation, path);
  }
  fail(`${path}.op "${operation.op}" is not implemented`);
}

/**
 * Holds the current immutable MapScene and applies validated patches.
 */
export class MapSceneStore {
  /**
   * @param {MapScene|object} initialScene MapScene instance or raw map-scene-v1 document.
   */
  constructor(initialScene) {
    if (initialScene instanceof MapScene) {
      this._scene = initialScene;
    } else {
      this._scene = new MapScene(initialScene);
    }
    this._listeners = new Map();
    this._globalListeners = new Set();
  }

  /** @returns {MapScene} Current immutable scene wrapper. */
  get scene() {
    return this._scene;
  }

  /** @returns {number} Current scene revision. */
  get revision() {
    return this._scene.revision;
  }

  /** @returns {string} */
  get sceneId() {
    return this._scene.sceneId;
  }

  /**
   * Subscribe to a specific event type.
   *
   * @param {string} type Event type, e.g. "change" or "camera:changed".
   * @param {(event: object) => void} listener
   * @returns {() => void} Unsubscribe function.
   */
  on(type, listener) {
    if (typeof type !== 'string' || type.length === 0) {
      fail('event type must be a non-empty string');
    }
    if (typeof listener !== 'function') {
      fail('listener must be a function');
    }
    if (!this._listeners.has(type)) {
      this._listeners.set(type, new Set());
    }
    const set = this._listeners.get(type);
    set.add(listener);
    return () => set.delete(listener);
  }

  /**
   * Subscribe to every emitted event.
   *
   * @param {(event: object) => void} listener
   * @returns {() => void} Unsubscribe function.
   */
  subscribe(listener) {
    if (typeof listener !== 'function') {
      fail('listener must be a function');
    }
    this._globalListeners.add(listener);
    return () => this._globalListeners.delete(listener);
  }

  _emit(event) {
    const typed = this._listeners.get(event.type);
    if (typed) {
      for (const listener of Array.from(typed)) {
        try {
          listener(event);
        } catch (error) {
          console.error(`MapSceneStore listener for "${event.type}" failed:`, error);
        }
      }
    }
    for (const listener of Array.from(this._globalListeners)) {
      try {
        listener(event);
      } catch (error) {
        console.error(`MapSceneStore global listener failed for "${event.type}":`, error);
      }
    }
  }

  /**
   * Apply a map-scene-patch-v1 document atomically.
   *
   * @param {object} patch
   * @returns {{scene: MapScene, revision: number, events: Array<object>}} Applied result.
   */
  applyPatch(patch) {
    validatePatchEnvelope(patch, this._scene.sceneId, this._scene.revision);
    let working = cloneJson(this._scene.toJSON(), 'scene');
    const targets = new Set();
    const opEvents = [];
    for (let i = 0; i < patch.operations.length; i += 1) {
      const operation = patch.operations[i];
      const path = `patch.operations[${i}]`;
      validateOperation(operation, patch.source, path);
      const targetKey = operationTargetKey(operation);
      if (targets.has(targetKey)) {
        fail(`duplicate operation target "${targetKey}" in one patch`);
      }
      targets.add(targetKey);
      const applied = applyOperation(working, operation, patch.source, path);
      working = applied.scene;
      opEvents.push(applied.event);
    }
    working.revision = this._scene.revision + 1;
    const nextScene = new MapScene(working);
    this._scene = nextScene;
    const envelope = {
      type: STORE_EVENTS.CHANGE,
      scene: nextScene,
      revision: nextScene.revision,
      patch,
      events: opEvents,
    };
    for (const event of opEvents) {
      this._emit({
        ...event,
        scene: nextScene,
        revision: nextScene.revision,
        patch,
      });
    }
    this._emit(envelope);
    return { scene: nextScene, revision: nextScene.revision, events: opEvents };
  }
}
