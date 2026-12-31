/**
 * @file canvas/HexFogOfWar.js
 *
 * Renders vision radius and fog-of-war overlay on the hex grid.
 *
 * The fog overlay is a PIXI.Graphics in the fxContainer that darkens
 * any hex outside the selected entity's visible set.
 *
 * Visibility algorithm:
 *   1. Enumerate all hex tiles in hexContainer
 *   2. For each hex: compute hex-distance from actor origin
 *   3. If within visionRange AND has line-of-sight → visible
 *   4. Actor's own hex is always visible
 *
 * Vision range derivation (matches old hexmap):
 *   base=8 + clamp(floor(perception/4), -2, 2), clamped to [4, 12]
 *
 * Line-of-sight: delegated to the shell's single LOS rule (only hexes whose
 * projected objects carry blocks_sight=true — walls — block vision).
 *
 * Fog is always drawn from the launch player character (the viewer), not
 * the selected entity.
 *
 * Subscribes to bus events:
 *   entity:moved          — recalculate when the viewer moves
 *   canvas:grid-rendered  — recalculate after the hex grid is rebuilt
 *   room:changed          — recalculate for the new room
 *   room:entities-changed — recalculate when entities are (re)loaded
 *
 * Fires no bus events (rendering only).
 */

/* global PIXI */

/** Cube-coordinate distance */
function hexDistance(q1, r1, q2, r2) {
  return Math.max(Math.abs(q1 - q2), Math.abs(r1 - r2), Math.abs((q1 + r1) - (q2 + r2)));
}

export class HexFogOfWar {
  /**
   * @param {import('./HexCanvas').HexCanvas} hexCanvas
   * @param {import('../GameEventBus').GameEventBus} bus
   * @param {(fromQ:number, fromR:number, toQ:number, toR:number) => boolean} hasLineOfSight
   */
  constructor(hexCanvas, bus, hasLineOfSight, resolveViewer, resolveSightKeys = null) {
    if (typeof hasLineOfSight !== 'function' || typeof resolveViewer !== 'function') {
      throw new TypeError('HexFogOfWar requires the shell hasLineOfSight rule and viewer resolver.');
    }
    this.hexCanvas = hexCanvas;
    this.bus = bus;
    this._hasLineOfSight = hasLineOfSight;
    this._resolveViewer = resolveViewer;
    this._resolveSightKeys = typeof resolveSightKeys === 'function'
      ? resolveSightKeys
      : null;
    /** @type {PIXI.Graphics|null} Active fog overlay */
    this._fogOverlay = null;
    this._lastActorCellKey = '';
    this._unsubs = [];
    this._enabled = true;
  }

  init() {
    const refresh = () => this._refresh(this._resolveViewer());
    this._unsubs.push(
      this.bus.on('entity:moved', ({ entity } = {}) => {
        const viewer = this._resolveViewer();
        if (viewer && entity?.id === viewer.id) {
          this._refresh(viewer);
        }
      }),
      this.bus.on('canvas:actor-motion', ({ entity, q, r } = {}) => {
        const viewer = this._resolveViewer();
        if (!viewer
          || entity?.id !== viewer.id
          || !Number.isInteger(q)
          || !Number.isInteger(r)) {
          return;
        }
        const cellKey = `${q}:${r}`;
        if (cellKey === this._lastActorCellKey) {
          return;
        }
        this._lastActorCellKey = cellKey;
        this._refresh(viewer, { q, r });
      }),
      this.bus.on('canvas:grid-rendered', refresh),
      this.bus.on('room:changed', refresh),
      this.bus.on('room:entities-changed', refresh),
      this.bus.on('canvas:fog-toggled', ({ enabled } = {}) => {
        this._enabled = Boolean(enabled);
        if (!this._enabled) {
          this._clearFog();
          return;
        }
        refresh();
      })
    );
    refresh();
  }

  destroy() {
    this._clearFog();
    this._unsubs.forEach((fn) => fn());
    this._unsubs = [];
  }

  // ---------------------------------------------------------------------------
  // Private
  // ---------------------------------------------------------------------------

  /**
   * Recompute visible set for the given actor and render fog overlay.
   * If no viewer is loaded yet, fog is cleared.
   * @param {object|null} entity - ECS Entity
   * @private
   */
  _refresh(entity, positionOverride = null) {
    const fxContainer = this.hexCanvas?.fxContainer;
    const hexContainer = this.hexCanvas?.hexContainer;
    if (!fxContainer || !hexContainer || !window.PIXI) return;
    if (!this._enabled) {
      this._clearFog();
      return;
    }

    // No launch character loaded yet: nothing to see from.
    if (!entity) {
      this._clearFog();
      return;
    }

    const actorPos = positionOverride || entity.getComponent?.('PositionComponent');
    if (!actorPos) {
      this._clearFog();
      this._lastActorCellKey = `${actorPos.q}:${actorPos.r}`;
      return;
    }

    this._clearFog();

    const visibleSet = this._computeVisibleSet(entity, actorPos, hexContainer);
    const fogOverlay = this._buildFogOverlay(hexContainer, visibleSet);
    console.info('[HexFogOfWar] H14 visibility refreshed', {
      actorQ: actorPos.q,
      actorR: actorPos.r,
      renderedHexes: hexContainer.children.filter((hex) => hex?.hexData).length,
      visibleHexes: visibleSet.size,
      fullDistrictScope: this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope?.full_district === true,
    });

    fxContainer.addChild(fogOverlay);
    this._fogOverlay = fogOverlay;
  }

  /**
   * Remove the current fog overlay PIXI.Graphics.
   * @private
   */
  _clearFog() {
    const overlay = this._fogOverlay;
    this._fogOverlay = null;
    if (!overlay) return;
    if (!overlay.destroyed) {
      overlay.parent?.removeChild(overlay);
      overlay.destroy();
    }
  }

  /**
   * Build a PIXI.Graphics that darkens all non-visible hexes.
   * @param {PIXI.Container} hexContainer
   * @param {Set<string>} visibleSet - Set of "q_r" keys
   * @returns {PIXI.Graphics}
   * @private
   */
  _buildFogOverlay(hexContainer, visibleSet) {
    const hexCanvas = this.hexCanvas;
    const hexSize = hexCanvas.config.hexSize;
    const overlay = new PIXI.Graphics();
    overlay.interactive = false;
    overlay.eventMode = 'none';

    hexContainer.children.forEach((hex) => {
      const data = hex?.hexData;
      if (!data) return;
      if (visibleSet.has(`${data.q}_${data.r}`)) return;

      const pos = hexCanvas.hexVisualPosition(data.q, data.r, hexSize);
      overlay.beginFill(0x020617, 0.72);
      overlay.lineStyle(0, 0x000000, 0);
      for (let i = 0; i < 6; i++) {
        const angle = (Math.PI / 3) * i;
        const x = pos.x + hexSize * Math.cos(angle);
        const y = pos.y + hexSize * Math.sin(angle);
        i === 0 ? overlay.moveTo(x, y) : overlay.lineTo(x, y);
      }
      overlay.closePath();
      overlay.endFill();
    });

    return overlay;
  }

  /**
   * Compute the visible hex set for an entity using range + LOS.
   * @param {object} entity - ECS Entity
   * @param {object} actorPos - PositionComponent
   * @param {PIXI.Container} hexContainer
   * @returns {Set<string>} Set of "q_r" visible hex keys
   * @private
   */
  _computeVisibleSet(entity, actorPos, hexContainer) {
    const visible = new Set();
    const canonical = this._resolveSightKeys
      ? this._resolveSightKeys(entity)
      : null;
    const fullDistrictScope = this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope?.full_district === true;
    if (!fullDistrictScope && canonical && Array.isArray(canonical.sight_hex_keys)) {
      const h3Keys = new Set(canonical.sight_hex_keys.map((key) => String(key).trim().toLowerCase()).filter(Boolean));
      const legacyKeys = new Set(canonical.sight_hex_keys.map((key) => {
        const match = /^(-?\d+):(-?\d+)$/.exec(String(key).trim());
        return match ? `${match[1]}_${match[2]}` : '';
      }).filter(Boolean));
      hexContainer.children.forEach((hex) => {
        const data = hex?.hexData;
        if (!data) return;
        const h3 = String(data.h3_index_res14 || data.h3_index || data.hex_id || '').trim().toLowerCase();
        if ((h3 && h3Keys.has(h3)) || legacyKeys.has(`${data.q}_${data.r}`)) {
          visible.add(`${data.q}_${data.r}`);
        }
      });
      visible.add(`${actorPos.q}_${actorPos.r}`);
      return visible;
    }
    const range = this._getVisionRange(entity);

    hexContainer.children.forEach((hex) => {
      const data = hex?.hexData;
      if (!data) return;
      const dist = hexDistance(actorPos.q, actorPos.r, data.q, data.r);
      if (dist > range) return;
      if (this._hasLineOfSight(actorPos.q, actorPos.r, data.q, data.r)) {
        visible.add(`${data.q}_${data.r}`);
      }
    });

    // Actor's own hex is always visible
    visible.add(`${actorPos.q}_${actorPos.r}`);
    return visible;
  }

  /**
   * Return vision range for an entity.
   * base=8 + clamp(floor(perception/4), -2, 2), result in [4, 12].
   * @param {object} entity
   * @returns {number}
   * @private
   */
  _getVisionRange(entity) {
    const stats = entity?.getComponent?.('StatsComponent');
    const perception = Number(stats?.perception ?? 0);
    const derived = 8 + Math.max(-2, Math.min(2, Math.floor(perception / 4)));
    return Math.max(4, Math.min(12, derived));
  }
}
