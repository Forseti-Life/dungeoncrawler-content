/**
 * @file HTTP client for GET /api/map/assets.
 *
 * Builds the shared asset catalog query (context, terrain_types, object_refs,
 * source_map), validates returned asset records, preserves explicit missing
 * statuses, and throws on non-OK HTTP responses.
 */

import { validateAssetRecord } from './MapScene.js';

/** Default GET endpoint for the shared map asset catalog. */
export const DEFAULT_ASSET_ENDPOINT = '/api/map/assets';
/** Allowed context query values for asset catalog requests. */
export const ASSET_CONTEXTS = Object.freeze(['room', 'dungeon', 'district', 'world']);

const QUERY_KEYS = Object.freeze(['context', 'terrain_types', 'object_refs', 'source_map']);

function fail(message) {
  throw new Error(`MapAssetClient: ${message}`);
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function normalizeStringList(value, name) {
  if (value === undefined || value === null) {
    return [];
  }
  if (!Array.isArray(value)) {
    fail(`${name} must be an array of strings`);
  }
  for (let i = 0; i < value.length; i += 1) {
    if (typeof value[i] !== 'string' || value[i].length === 0) {
      fail(`${name}[${i}] must be a non-empty string`);
    }
  }
  return value;
}

function normalizeQuery(query) {
  if (!isPlainObject(query)) {
    fail('query must be an object');
  }
  for (const key of Object.keys(query)) {
    if (!QUERY_KEYS.includes(key)) {
      fail(`query.${key} is not a supported parameter (${QUERY_KEYS.join(', ')})`);
    }
  }
  const { context } = query;
  if (!ASSET_CONTEXTS.includes(context)) {
    fail(`query.context "${String(context)}" must be one of ${ASSET_CONTEXTS.join(', ')}`);
  }
  const terrainTypes = normalizeStringList(query.terrain_types, 'query.terrain_types');
  const objectRefs = normalizeStringList(query.object_refs, 'query.object_refs');
  let sourceMap = null;
  if (query.source_map !== undefined && query.source_map !== null) {
    if (typeof query.source_map !== 'string' || query.source_map.length === 0) {
      fail('query.source_map must be a non-empty string when provided');
    }
    sourceMap = query.source_map;
  }
  return { context, terrainTypes, objectRefs, sourceMap };
}

/**
 * Extract a short readable body snippet from a failed HTTP response.
 *
 * @param {Response} response
 * @returns {Promise<string>}
 */
async function readErrorSnippet(response) {
  try {
    const text = await response.text();
    return text.length > 500 ? `${text.slice(0, 500)}...` : text;
  } catch (error) {
    return `<unreadable response body: ${error instanceof Error ? error.message : String(error)}>`;
  }
}

/**
 * GET client for the shared map asset catalog endpoint.
 */
export class MapAssetClient {
  /**
   * @param {object} [options]
   * @param {string} [options.endpoint='/api/map/assets']
   * @param {typeof fetch} [options.fetchImpl] Defaults to globalThis.fetch.
   * @param {object} [options.headers] Extra request headers.
   * @param {RequestCredentials} [options.credentials='include']
   */
  constructor(options = {}) {
    if (!isPlainObject(options)) {
      fail('constructor options must be an object');
    }
    const endpoint = options.endpoint === undefined ? DEFAULT_ASSET_ENDPOINT : options.endpoint;
    if (typeof endpoint !== 'string' || endpoint.length === 0) {
      fail('endpoint must be a non-empty string');
    }
    if (options.fetchImpl !== undefined && typeof options.fetchImpl !== 'function') {
      fail('fetchImpl must be a function');
    }
    if (options.headers !== undefined && !isPlainObject(options.headers)) {
      fail('headers must be a plain object');
    }
    const credentials = options.credentials === undefined ? 'include' : options.credentials;
    if (typeof credentials !== 'string' || credentials.length === 0) {
      fail('credentials must be a non-empty string');
    }
    this._endpoint = endpoint;
    this._fetchImpl = options.fetchImpl || null;
    this._headers = {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      ...(options.headers || {}),
    };
    this._credentials = credentials;
  }

  /** @returns {string} Configured endpoint path. */
  get endpoint() {
    return this._endpoint;
  }

  /**
   * Build the request URL for a map asset query.
   *
   * Arrays are serialized as comma-separated values:
   * `?context=room&terrain_types=grass,stone&object_refs=object:chair&source_map=...`
   *
   * @param {object} query
   * @returns {string}
   */
  buildUrl(query) {
    const normalized = normalizeQuery(query);
    const params = new URLSearchParams();
    params.set('context', normalized.context);
    if (normalized.terrainTypes.length > 0) {
      params.set('terrain_types', normalized.terrainTypes.join(','));
    }
    if (normalized.objectRefs.length > 0) {
      params.set('object_refs', normalized.objectRefs.join(','));
    }
    if (normalized.sourceMap !== null) {
      params.set('source_map', normalized.sourceMap);
    }
    const separator = this._endpoint.includes('?') ? '&' : '?';
    return `${this._endpoint}${separator}${params.toString()}`;
  }

  /**
   * Fetch map asset catalog records.
   *
   * Returns validated asset records unchanged; callers must inspect each
   * record's `status`, `url`, and `missing_reason`.
   *
   * @param {object} query
   * @param {('room'|'dungeon'|'district'|'world')} query.context
   * @param {string[]} [query.terrain_types]
   * @param {string[]} [query.object_refs]
   * @param {string} [query.source_map]
   * @param {{signal?: AbortSignal}} [requestOptions]
   * @returns {Promise<Array<object>>} Validated asset records.
   */
  async fetchAssets(query, requestOptions = {}) {
    if (!isPlainObject(requestOptions)) {
      fail('requestOptions must be an object');
    }
    const url = this.buildUrl(query);
    const fetchImpl = this._fetchImpl || globalThis.fetch;
    if (typeof fetchImpl !== 'function') {
      fail('no fetch implementation available; provide options.fetchImpl');
    }
    const init = {
      method: 'GET',
      headers: { ...this._headers },
      credentials: this._credentials,
    };
    if (requestOptions.signal !== undefined) {
      init.signal = requestOptions.signal;
    }
    let response;
    try {
      response = await fetchImpl(url, init);
    } catch (error) {
      const reason = error instanceof Error ? error.message : String(error);
      throw new Error(`MapAssetClient: request to ${url} failed: ${reason}`, { cause: error });
    }
    if (!response || typeof response.ok !== 'boolean') {
      fail(`fetch implementation returned an invalid response for ${url}`);
    }
    if (!response.ok) {
      const snippet = await readErrorSnippet(response);
      fail(
        `GET ${url} returned HTTP ${response.status} ${response.statusText || ''}`.trim()
        + (snippet ? ` body: ${snippet}` : ''),
      );
    }
    let payload;
    try {
      payload = await response.json();
    } catch (error) {
      const reason = error instanceof Error ? error.message : String(error);
      throw new Error(`MapAssetClient: GET ${url} returned invalid JSON: ${reason}`, { cause: error });
    }
    let records;
    if (Array.isArray(payload)) {
      records = payload;
    } else if (isPlainObject(payload) && Array.isArray(payload.assets)) {
      records = payload.assets;
    } else {
      fail(
        `GET ${url} response must be an array of asset records or an object with an "assets" array`,
      );
    }
    for (let i = 0; i < records.length; i += 1) {
      validateAssetRecord(records[i], `response.assets[${i}]`);
    }
    return records;
  }

  /**
   * Fetch assets for a set of terrain types in a context.
   *
   * @param {string[]} terrainTypes
   * @param {('room'|'dungeon'|'district'|'world')} context
   * @param {object} [requestOptions]
   * @returns {Promise<Array<object>>}
   */
  async getTerrainAssets(terrainTypes, context, requestOptions = {}) {
    return this.fetchAssets({ context, terrain_types: terrainTypes }, requestOptions);
  }
}
