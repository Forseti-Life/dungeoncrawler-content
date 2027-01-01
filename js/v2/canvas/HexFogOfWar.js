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
 * Sensory overlays use the server-provided hearing and scent range profiles
 * and apply the same line-of-sight rule before drawing a subtle tint.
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
  constructor(
    hexCanvas,
    bus,
    hasLineOfSight,
    resolveViewer,
    resolveSightKeys = null,
    resolveSensoryArea = null,
    resolveRenderedActorPosition = null,
  ) {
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
    this._resolveSensoryArea = typeof resolveSensoryArea === 'function'
      ? resolveSensoryArea
      : this._resolveSightKeys;
    this._resolveRenderedActorPosition = typeof resolveRenderedActorPosition === 'function'
      ? resolveRenderedActorPosition
      : null;
    /** @type {PIXI.Graphics|null} Active fog overlay */
    this._fogOverlay = null;
    /** @type {PIXI.Graphics|null} Active hearing/scent overlay */
    this._sensoryOverlay = null;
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

    const actorPos = this._resolveActorPosition(entity, positionOverride);
    if (!actorPos) {
      this._clearFog();
      return;
    }

    this._clearFog();

    const visibleSet = this._computeVisibleSet(entity, actorPos, hexContainer);
    const fogOverlay = this._buildFogOverlay(hexContainer, visibleSet);
    const sensorySets = this._computeSensorySets(entity, actorPos, hexContainer);
    const sensoryOverlay = this._buildSensoryOverlay(hexContainer, sensorySets);
    console.info('[HexFogOfWar] H14 visibility refreshed', {
      actorQ: actorPos.q,
      actorR: actorPos.r,
      renderedHexes: hexContainer.children.filter((hex) => hex?.hexData).length,
      visibleHexes: visibleSet.size,
      hearingHexes: sensorySets.hearing.size,
      scentHexes: sensorySets.scent.size,
      fullDistrictScope: this.hexCanvas?.currentMapVisualState?.map_meta?.h3_scope?.full_district === true,
    });

    fxContainer.addChild(fogOverlay);
    fxContainer.addChild(sensoryOverlay);
    this._fogOverlay = fogOverlay;
    this._sensoryOverlay = sensoryOverlay;
  }

  _resolveActorPosition(entity, positionOverride = null) {
    if (positionOverride) {
      return this._assertPosition(positionOverride);
    }
    const fallback = entity?.getComponent?.('PositionComponent') || null;
    const resolved = this._resolveRenderedActorPosition
      ? this._resolveRenderedActorPosition(entity, fallback)
      : fallback;
    return resolved ? this._assertPosition(resolved) : null;
  }

  _assertPosition(position) {
    const q = Number(position?.q);
    const r = Number(position?.r);
    if (!Number.isSafeInteger(q) || !Number.isSafeInteger(r)) {
      throw new TypeError('[HexFogOfWar] viewer position requires safe integer q/r coordinates.');
    }
    return { q, r };
  }

  /**
   * Remove the current fog overlay PIXI.Graphics.
   * @private
   */
  _clearFog() {
    this._destroyOverlay(this._fogOverlay);
    this._destroyOverlay(this._sensoryOverlay);
    this._fogOverlay = null;
    this._sensoryOverlay = null;
  }

  _destroyOverlay(overlay) {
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

  _buildSensoryOverlay(hexContainer, sets) {
    const overlay = new PIXI.Graphics();
    overlay.interactive = false;
    overlay.eventMode = 'none';
    const colors = {
      hearing: 0xfde68a,
      scent: 0x93c5fd,
      overlap: 0x93c5fd,
    };
    const alphas = {
      hearing: 0.055,
      scent: 0.055,
      overlap: 0.075,
    };

    for (const child of hexContainer.children) {
      const data = child?.hexData;
      if (!data) continue;
      const key = `${data.q}_${data.r}`;
      const kind = sets.overlap.has(key)
        ? 'overlap'
        : (sets.hearing.has(key) ? 'hearing' : (sets.scent.has(key) ? 'scent' : null));
      if (!kind) continue;
      this._fillHex(overlay, data.q, data.r, colors[kind], alphas[kind]);
    }
    return overlay;
  }

  _fillHex(graphics, q, r, color, alpha) {
    const hexCanvas = this.hexCanvas;
    const hexSize = hexCanvas.config.hexSize;
    const pos = hexCanvas.hexVisualPosition(q, r, hexSize);
    graphics.beginFill(color, alpha);
    graphics.lineStyle(0, 0x000000, 0);
    for (let index = 0; index < 6; index += 1) {
      const angle = (Math.PI / 3) * index;
      const x = pos.x + hexSize * Math.cos(angle);
      const y = pos.y + hexSize * Math.sin(angle);
      index === 0 ? graphics.moveTo(x, y) : graphics.lineTo(x, y);
    }
    graphics.closePath();
    graphics.endFill();
  }

  _computeSensorySets(entity, actorPos, hexContainer) {
    const area = this._resolveSensoryArea
      ? this._resolveSensoryArea(entity)
      : null;
    const hearing = this._computeSenseSet(
      area,
      'hearing',
      'hearing_hex_keys',
      actorPos,
      hexContainer,
    );
    const scent = this._computeSenseSet(
      area,
      'scent',
      'scent_hex_keys',
      actorPos,
      hexContainer,
    );
    const overlap = new Set([...hearing].filter((key) => scent.has(key)));
    return { hearing, scent, overlap };
  }

  _computeSenseSet(area, sense, keyField, actorPos, hexContainer) {
    const result = new Set();
    const rangeFeet = Number(area?.sensory_config?.[sense]?.range_ft);
    const rangeHexes = Number.isFinite(rangeFeet)
      ? Math.max(0, Math.floor(rangeFeet / 5))
      : null;
    const h3Keys = new Set((Array.isArray(area?.[keyField]) ? area[keyField] : [])
      .map((key) => String(key).trim().toLowerCase())
      .filter(Boolean));
    const legacyKeys = new Set((Array.isArray(area?.[keyField]) ? area[keyField] : [])
      .map((key) => {
        const match = /^(-?\d+):(-?\d+)$/.exec(String(key).trim());
        return match ? `${match[1]}_${match[2]}` : '';
      })
      .filter(Boolean));

    for (const child of hexContainer.children) {
      const data = child?.hexData;
      if (!data) continue;
      const key = `${data.q}_${data.r}`;
      const h3 = String(data.h3_index_res14 || data.h3_index || data.hex_id || '')
        .trim()
        .toLowerCase();
      const inRange = rangeHexes !== null
        ? hexDistance(actorPos.q, actorPos.r, data.q, data.r) <= rangeHexes
        : (h3Keys.has(h3) || legacyKeys.has(key));
      if (inRange && this._hasLineOfSight(actorPos.q, actorPos.r, data.q, data.r)) {
        result.add(key);
      }
    }
    return result;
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
