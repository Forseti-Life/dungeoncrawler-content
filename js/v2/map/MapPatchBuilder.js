/**
 * @file Builder for map-scene-patch-v1 documents.
 *
 * Enforces allowed patch sources per operation, duplicate-target rejection,
 * and monotonic base_revision tracking. Does not apply patches; use
 * MapSceneStore.applyPatch().
 */

/** Canonical map-scene-patch-v1 schema version string. */
export const PATCH_SCHEMA_VERSION = 'map-scene-patch-v1';
/** Allowed patch source values. */
export const PATCH_SOURCES = Object.freeze(['interaction', 'viewport', 'asset_loader', 'surface']);
/** Allowed patch sources per operation type. */
export const PATCH_OPERATION_SOURCES = Object.freeze({
  set_selection: Object.freeze(['interaction', 'surface']),
  set_camera: Object.freeze(['viewport', 'interaction', 'surface']),
  set_layer_visibility: Object.freeze(['interaction', 'surface']),
  set_capabilities: Object.freeze(['surface']),
  set_asset: Object.freeze(['asset_loader']),
});

const MAX_OPERATIONS = 500;

function fail(message) {
  throw new Error(`MapPatchBuilder: ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function cloneValue(value, path) {
  if (value === null || typeof value !== 'object') {
    if (value === undefined || typeof value === 'function' || typeof value === 'symbol') {
      fail(`${path} contains non-serializable value of type ${typeof value}`);
    }
    return value;
  }
  if (Array.isArray(value)) {
    return value.map((item, index) => cloneValue(item, `${path}[${index}]`));
  }
  const clone = {};
  for (const [key, item] of Object.entries(value)) {
    clone[key] = cloneValue(item, `${path}.${key}`);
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

/**
 * Compute the duplicate-target key for an operation.
 *
 * @param {{op: string, layer_id?: string, asset?: {asset_key: string}}} operation
 * @returns {string}
 */
export function operationTargetKey(operation) {
  if (!isPlainObject(operation)) {
    fail('operation must be an object');
  }
  if (operation.op === 'set_layer_visibility') {
    if (typeof operation.layer_id !== 'string' || operation.layer_id.length === 0) {
      fail('set_layer_visibility requires a non-empty layer_id');
    }
    return `set_layer_visibility:${operation.layer_id}`;
  }
  if (operation.op === 'set_asset') {
    if (!isPlainObject(operation.asset) || typeof operation.asset.asset_key !== 'string') {
      fail('set_asset requires an asset object with asset_key');
    }
    return `set_asset:asset:${operation.asset.asset_key}`;
  }
  return String(operation.op);
}

function validateOperationShape(operation, path = 'operation') {
  if (!isPlainObject(operation)) {
    fail(`${path} must be an object`);
  }
  const op = operation.op;
  if (typeof op !== 'string' || !Object.prototype.hasOwnProperty.call(PATCH_OPERATION_SOURCES, op)) {
    fail(`${path}.op has unsupported value "${String(op)}"`);
  }
  if (op === 'set_selection') {
    assertExactKeys(operation, ['op', 'selection'], path);
    if (!isPlainObject(operation.selection)) {
      fail(`${path}.selection must be an object`);
    }
    return;
  }
  if (op === 'set_camera') {
    assertExactKeys(operation, ['op', 'camera'], path);
    if (!isPlainObject(operation.camera)) {
      fail(`${path}.camera must be an object`);
    }
    return;
  }
  if (op === 'set_layer_visibility') {
    assertExactKeys(operation, ['op', 'layer_id', 'visible'], path);
    if (typeof operation.layer_id !== 'string' || operation.layer_id.length === 0) {
      fail(`${path}.layer_id must be a non-empty string`);
    }
    if (typeof operation.visible !== 'boolean') {
      fail(`${path}.visible must be a boolean`);
    }
    return;
  }
  if (op === 'set_capabilities') {
    assertExactKeys(operation, ['op', 'capabilities'], path);
    if (!isPlainObject(operation.capabilities)) {
      fail(`${path}.capabilities must be an object`);
    }
    return;
  }
  if (op === 'set_asset') {
    assertExactKeys(operation, ['op', 'asset'], path);
    if (!isPlainObject(operation.asset)) {
      fail(`${path}.asset must be an object`);
    }
    if (typeof operation.asset.asset_key !== 'string' || operation.asset.asset_key.length === 0) {
      fail(`${path}.asset.asset_key must be a non-empty string`);
    }
    return;
  }
  fail(`${path}.op is not implemented: "${op}"`);
}

/**
 * Builds a single map-scene-patch-v1 document.
 */
export class MapPatchBuilder {
  /**
   * @param {{sceneId: string, baseRevision: number, source: string}} options
   */
  constructor(options = {}) {
    if (!isPlainObject(options)) {
      fail('constructor options must be an object');
    }
    const { sceneId, baseRevision, source } = options;
    if (typeof sceneId !== 'string' || sceneId.length === 0) {
      fail('sceneId must be a non-empty string');
    }
    if (!Number.isInteger(baseRevision) || baseRevision < 0) {
      fail(`baseRevision must be an integer >= 0, got ${String(baseRevision)}`);
    }
    if (!PATCH_SOURCES.includes(source)) {
      fail(`source "${String(source)}" must be one of ${PATCH_SOURCES.join(', ')}`);
    }
    this._sceneId = sceneId;
    this._baseRevision = baseRevision;
    this._source = source;
    this._operations = [];
    this._targets = new Set();
  }

  /** @returns {string} */
  get sceneId() {
    return this._sceneId;
  }

  /** @returns {number} */
  get baseRevision() {
    return this._baseRevision;
  }

  /** @returns {string} */
  get source() {
    return this._source;
  }

  /** @returns {number} */
  get operationCount() {
    return this._operations.length;
  }

  /**
   * Advance base_revision to a newer scene revision. Never moves backwards.
   *
   * @param {number} revision
   * @returns {this}
   */
  advanceBaseRevision(revision) {
    if (!Number.isInteger(revision) || revision < 0) {
      fail(`advanceBaseRevision requires an integer >= 0, got ${String(revision)}`);
    }
    if (revision < this._baseRevision) {
      fail(
        `baseRevision cannot move backwards: current=${this._baseRevision}, requested=${revision}`,
      );
    }
    this._baseRevision = revision;
    return this;
  }

  /**
   * Add a pre-built operation.
   *
   * @param {object} operation
   * @returns {this}
   */
  addOperation(operation) {
    if (this._operations.length >= MAX_OPERATIONS) {
      fail(`operation limit of ${MAX_OPERATIONS} exceeded`);
    }
    validateOperationShape(operation);
    const allowedSources = PATCH_OPERATION_SOURCES[operation.op];
    if (!allowedSources.includes(this._source)) {
      fail(
        `operation "${operation.op}" is not allowed for source "${this._source}" `
        + `(allowed: ${allowedSources.join(', ')})`,
      );
    }
    const cloned = cloneValue(operation, 'operation');
    const targetKey = operationTargetKey(cloned);
    if (this._targets.has(targetKey)) {
      fail(`duplicate operation target "${targetKey}" in one patch`);
    }
    this._targets.add(targetKey);
    this._operations.push(cloned);
    return this;
  }

  /**
   * @param {object} selection
   * @returns {this}
   */
  setSelection(selection) {
    return this.addOperation({ op: 'set_selection', selection });
  }

  /**
   * @param {object} camera
   * @returns {this}
   */
  setCamera(camera) {
    return this.addOperation({ op: 'set_camera', camera });
  }

  /**
   * @param {string} layerId
   * @param {boolean} visible
   * @returns {this}
   */
  setLayerVisibility(layerId, visible) {
    return this.addOperation({ op: 'set_layer_visibility', layer_id: layerId, visible });
  }

  /**
   * @param {object} capabilities
   * @returns {this}
   */
  setCapabilities(capabilities) {
    return this.addOperation({ op: 'set_capabilities', capabilities });
  }

  /**
   * @param {object} asset
   * @returns {this}
   */
  setAsset(asset) {
    return this.addOperation({ op: 'set_asset', asset });
  }

  /**
   * Build a map-scene-patch-v1 document.
   *
   * @returns {{schema_version: string, scene_id: string, base_revision: number, source: string, operations: Array<object>}}
   */
  build() {
    if (this._operations.length === 0) {
      fail('cannot build a patch with no operations');
    }
    return {
      schema_version: PATCH_SCHEMA_VERSION,
      scene_id: this._sceneId,
      base_revision: this._baseRevision,
      source: this._source,
      operations: cloneValue(this._operations, 'operations'),
    };
  }
}
