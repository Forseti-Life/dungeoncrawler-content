/**
 * @file Abstract MapSurfaceAdapter contract shared by gameplay, room editor,
 * dungeon editor, and world map surfaces.
 *
 * Lifecycle contract:
 * 1. mount(host, settings) binds the adapter to its host and configuration.
 * 2. loadScene() returns a raw map-scene-v1 document for the bound surface.
 * 3. dispatchIntent(intent) handles surface-specific commands that are not
 *    generic map interactions (paint terrain, move token, place object, ...).
 * 4. teardown() releases listeners, DOM, and surface resources.
 *
 * MapController.init() calls mount() then loadScene(); dispose() calls
 * teardown(). Adapters must not silently recover from invalid settings or
 * missing backend data; failures must surface as explicit errors.
 */

/** Surface names mapped to their MapScene profile values. */
export const SURFACE_PROFILES = Object.freeze({
  gameplay: 'gameplay_map',
  room_editor: 'room_editor',
  dungeon_editor: 'dungeon_editor',
  world: 'world_map',
});

function fail(message) {
  throw new Error(`MapSurfaceAdapter: ${message}`);
}

/**
 * Abstract base class for surface adapters.
 *
 * Subclasses must override all lifecycle methods. Calling any base method
 * raises an explicit unsupported-operation error named after the subclass.
 */
export class MapSurfaceAdapter {
  constructor() {
    if (new.target === MapSurfaceAdapter) {
      fail('abstract base class cannot be instantiated directly; extend MapSurfaceAdapter');
    }
  }

  /** @returns {string} Subclass adapter name for error context. */
  get _adapterName() {
    return this.constructor && this.constructor.name
      ? this.constructor.name
      : 'MapSurfaceAdapter';
  }

  _unsupported(operation, detail = '') {
    const suffix = detail ? ` (${detail})` : '';
    throw new Error(
      `${this._adapterName}: ${operation} is not implemented${suffix}; `
      + 'subclasses must override the lifecycle method explicitly',
    );
  }

  /**
   * Bind the adapter to a host element/container and settings.
   *
   * @param {*} host DOM element or host handle provided by MapController.init().
   * @param {object} settings Adapter-specific mount settings.
   * @returns {void|Promise<void>}
   */
  mount(host, settings) {
    this._unsupported('mount(host, settings)');
  }

  /**
   * Load and return the raw map-scene-v1 document for this surface.
   *
   * @returns {object|Promise<object>} Raw map-scene-v1 JSON document.
   */
  loadScene() {
    this._unsupported('loadScene()');
  }

  /**
   * Dispatch a surface-specific intent that is not a generic map interaction.
   *
   * @param {object} intent Surface-defined intent payload.
   * @returns {*|Promise<*>}
   */
  dispatchIntent(intent) {
    this._unsupported('dispatchIntent(intent)');
  }

  /**
   * Release all listeners, DOM, and surface resources.
   *
   * @returns {void|Promise<void>}
   */
  teardown() {
    this._unsupported('teardown()');
  }
}
