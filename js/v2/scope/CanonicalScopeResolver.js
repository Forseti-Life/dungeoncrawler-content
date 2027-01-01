import { CanonicalPackageStorage } from '../cache/CanonicalPackageStorage.js';

function clone(value) {
  return typeof structuredClone === 'function'
    ? structuredClone(value)
    : JSON.parse(JSON.stringify(value));
}

function now() {
  return globalThis.performance?.now?.() ?? Date.now();
}

export class CanonicalScopeResolver {
  constructor({ storage = null, fetchImpl = null } = {}) {
    this.storage = storage || new CanonicalPackageStorage();
    this.fetch = fetchImpl || globalThis.fetch?.bind(globalThis);
    this.manifest = null;
  }

  async resolveManifest(query = {}) {
    if (typeof this.fetch !== 'function') {
      throw new Error('CanonicalScopeResolver: fetch is unavailable.');
    }
    const params = new URLSearchParams(query);
    const response = await this.fetch(`/api/map/scope-manifest?${params.toString()}`, {
      method: 'GET',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'include',
    });
    const payload = await response.json().catch(() => ({}));
    if (!response.ok || !Array.isArray(payload?.districts)) {
      const error = new Error(payload?.message || payload?.error || 'Unable to load canonical scope manifest.');
      error.status = response.status;
      error.code = payload?.error || 'scope_manifest_failed';
      error.payload = payload;
      throw error;
    }
    this.manifest = payload;
    return payload;
  }

  async resolveProjection(entry, query = {}) {
    const storage = await this.storage.get(entry.projection_key);
    if (storage.status === 'hit' && storage.record) {
      const valid = await this.validateProjection(
        storage.record.projection,
        entry,
        storage.record.raw_text,
        storage.record.wire_sha256,
      );
      if (valid) {
        await this.storage.touch(storage.record);
        return {
          projection: storage.record.projection,
          entry,
          cache: 'hit',
          bytes: Number(storage.record.byte_size || 0),
        };
      }
      await this.storage.delete(entry.projection_key);
    }
    const params = new URLSearchParams(query);
    params.set('district_h3', entry.district_h3);
    params.set('source_dungeon_id', entry.source_dungeon_id);
    params.set('source_version_id', entry.source_version_id);
    params.set('projection_key', entry.projection_key);
    params.set('projection_schema_version', entry.projection_schema_version);
    const response = await this.fetch(`/api/map/canonical-projection?${params.toString()}`, {
      method: 'GET',
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
      },
      credentials: 'include',
    });
    if (response.status === 409) {
      const stale = new Error('Canonical projection version changed.');
      stale.code = 'canonical_projection_version_changed';
      stale.status = 409;
      throw stale;
    }
    const rawText = await response.text();
    const projection = JSON.parse(rawText || '{}');
    if (!response.ok || !projection?.projection_key) {
      const error = new Error(projection?.message || projection?.error || 'Unable to load canonical projection.');
      error.status = response.status;
      error.code = projection?.error || 'canonical_projection_failed';
      throw error;
    }
    const wireSha256 = String(response.headers?.get?.('X-Canonical-Projection-Sha256') || '');
    if (!await this.validateProjection(projection, entry, rawText, wireSha256)) {
      throw new Error('canonical_projection_contract_invalid');
    }
    const encoded = new TextEncoder().encode(JSON.stringify(projection));
    await this.storage.put({
      projection_key: entry.projection_key,
      schema_version: entry.projection_schema_version,
      source_dungeon_id: entry.source_dungeon_id,
      source_version_id: entry.source_version_id,
      world_id: projection.world_id,
      level_id: projection.level_id,
      district_h3: entry.district_h3,
      projection_sha256: projection.projection_sha256,
      projection,
      raw_text: rawText,
      wire_sha256: wireSha256,
      byte_size: encoded.byteLength,
    });
    return {
      projection,
      entry,
      cache: 'miss',
      bytes: encoded.byteLength,
    };
  }

  async validateProjection(projection, entry, rawText = '', wireSha256 = '') {
    if (!projection || projection.projection_key !== entry.projection_key
      || projection.schema_version !== entry.projection_schema_version
      || projection.source_dungeon_id !== entry.source_dungeon_id
      || projection.source_version_id !== entry.source_version_id
      || Number(projection.level_id) !== Number(entry.level_id)
      || String(projection.district_h3 || '').toLowerCase() !== String(entry.district_h3).toLowerCase()
      || Number(projection.expected_r14_count) !== Number(entry.expected_r14_count)) {
      return false;
    }
    if (!rawText || !wireSha256 || !globalThis.crypto?.subtle) return !wireSha256;
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(rawText));
    const localHash = Array.from(new Uint8Array(digest))
      .map((byte) => byte.toString(16).padStart(2, '0'))
      .join('');
    return localHash === wireSha256;
  }

  async resolveActiveScope(query = {}) {
    const { force_manifest: forceManifest = false, ...manifestQuery } = query;
    const scopeStartedAt = now();
    const manifestStartedAt = now();
    const manifest = forceManifest
      ? await this.resolveManifest(manifestQuery)
      : (this.manifest || await this.resolveManifest(manifestQuery));
    const manifestMs = now() - manifestStartedAt;
    const projectionsStartedAt = now();
    const projectionResults = await Promise.all(
      manifest.districts.map((entry) => this.resolveProjection(entry, query)),
    );
    const projectionsMs = now() - projectionsStartedAt;
    const active = {};
    const cached = {};
    for (const result of projectionResults) {
      const value = this.projectForManifestEntry(result.projection, result.entry);
      const key = String(result.entry.runtime_dungeon_id || result.entry.projection_key);
      if (result.entry.active === true) active[key] = value;
      else cached[key] = value;
    }
    await this.storage.prune({
      keepKeys: manifest.districts.map((entry) => entry.projection_key),
    });
    return {
      manifest,
      activeProjections: active,
      cachedProjections: cached,
      metrics: projectionResults.reduce((metrics, result) => {
        metrics.manifest_bytes = Number(manifest.__bytes || metrics.manifest_bytes || 0);
        if (result.cache === 'hit') {
          metrics.disk_hits += 1;
          metrics.canonical_disk_bytes += result.bytes;
        } else {
          metrics.http_fetches += 1;
          metrics.canonical_bytes_transfer += result.bytes;
        }
        return metrics;
      }, {
        manifest_bytes: 0,
        canonical_bytes_transfer: 0,
        canonical_disk_bytes: 0,
        disk_hits: 0,
        http_fetches: 0,
        active_r14: Number(manifest.active_r14_count || 0),
        cached_r14: Number(manifest.cached_r14_count || 0),
        manifest_ms: Number(manifestMs.toFixed(2)),
        projections_ms: Number(projectionsMs.toFixed(2)),
        total_ms: Number((now() - scopeStartedAt).toFixed(2)),
      }),
    };
  }

  mergeBundle(bundle = {}, canonicalScope = {}, options = {}) {
    const next = clone(bundle);
    const active = canonicalScope?.activeProjections || {};
    const cached = canonicalScope?.cachedProjections || {};
    const viewedLevel = Number(options.viewedLevelId);
    const projections = Number.isInteger(viewedLevel)
      ? Object.fromEntries(Object.entries({ ...cached, ...active })
        .filter(([, projection]) => Number(projection?.level_id) === viewedLevel))
      : active;
    const previousDungeonRooms = next?.dungeon_payload?.rooms && typeof next.dungeon_payload.rooms === 'object'
      ? next.dungeon_payload.rooms
      : {};
    const previousVisualRooms = next?.map_visual_state?.topology?.rooms
      && typeof next.map_visual_state.topology.rooms === 'object'
      ? next.map_visual_state.topology.rooms
      : {};
    const dungeonRooms = previousDungeonRooms;
    const visualRooms = previousVisualRooms;
    const selectedDistrictHexes = [];
    for (const projection of Object.values(projections)) {
      const roomId = String(projection?.runtime_dungeon_id || projection?.surface_id || '').trim();
      if (!roomId || !projection?.layout || !Array.isArray(projection.layout.hexes)) {
        throw new Error('canonical_scope_runtime_merge_invalid');
      }
      const mutableVisualRoom = previousVisualRooms[roomId] || {};
      visualRooms[roomId] = {
        ...mutableVisualRoom,
        room_id: roomId,
        name: String(mutableVisualRoom.name || projection.name || roomId),
        title: String(mutableVisualRoom.title || projection.name || roomId),
        description: String(mutableVisualRoom.description || projection.description || ''),
        metadata: projection.metadata || mutableVisualRoom.metadata || {},
        hexes: projection.layout.hexes.map((hex) => ({
          ...hex,
          hex_id: String(hex.h3_index_res14 || hex.hex_id || '').toLowerCase(),
          room_id: roomId,
          level_id: Number(projection.level_id),
          h3_tactical_q: Number(hex.h3_tactical_q),
          h3_tactical_r: Number(hex.h3_tactical_r),
        })),
      };
      for (const hex of visualRooms[roomId].hexes) {
        selectedDistrictHexes.push({
          ...hex,
          level_id: Number(projection.level_id),
        });
      }
      const mutableDungeonRoom = previousDungeonRooms[roomId] || {};
      dungeonRooms[roomId] = {
        ...mutableDungeonRoom,
        room_id: roomId,
        name: String(mutableDungeonRoom.name || projection.name || roomId),
        description: String(mutableDungeonRoom.description || projection.description || ''),
        metadata: projection.metadata || mutableDungeonRoom.metadata || {},
        hexes: visualRooms[roomId].hexes,
      };
    }
    const manifest = canonicalScope?.manifest || {};
    const activeActorR10 = String(manifest.origin_r10 || '').trim().toLowerCase();
    const activeActorEntry = (manifest.districts || []).find(
      (entry) => entry?.active === true && String(entry?.district_h3 || '').toLowerCase() === activeActorR10,
    ) || (manifest.districts || []).find((entry) => entry?.active === true);
    const activeRoomId = String(activeActorEntry?.runtime_dungeon_id || '').trim();
    const activeActorH3 = String(manifest.actor_h3 || '').trim().toLowerCase();
    next.dungeon_payload ||= {};
    next.dungeon_payload.rooms = dungeonRooms;
    if (activeRoomId) {
      next.dungeon_payload.map_id = activeRoomId;
      next.dungeon_payload.dungeon_id = activeRoomId;
      next.dungeon_payload.active_room_id = activeRoomId;
      next.dungeon_payload.current_room_id = activeRoomId;
    }
    const actorId = String(manifest.actor_id || '').trim();
    if (actorId && activeActorH3) {
      for (const entity of (Array.isArray(next?.dungeon_payload?.entities) ? next.dungeon_payload.entities : [])) {
        const entityId = String(entity?.instance_id || entity?.instanceId || entity?.id || '').trim();
        if (entityId !== actorId) continue;
        entity.placement ||= {};
        entity.placement.room_id = activeRoomId;
        entity.placement.h3_index_res14 = activeActorH3;
        entity.placement.h3Index = activeActorH3;
      }
      for (const entity of (Array.isArray(next?.map_visual_state?.occupants?.party) ? next.map_visual_state.occupants.party : [])) {
        const entityId = String(entity?.occupant_id || entity?.instance_id || entity?.actor_id || '').trim();
        if (entityId !== actorId) continue;
        entity.room_id = activeRoomId;
        entity.hex_id = activeActorH3;
        entity.h3_index_res14 = activeActorH3;
      }
      if (next?.launch_character
        && String(next.launch_character.instance_id || next.launch_character.instanceId || '') === actorId) {
        next.launch_character.placement ||= {};
        next.launch_character.placement.room_id = activeRoomId;
        next.launch_character.placement.h3_index_res14 = activeActorH3;
        next.launch_character.placement.h3Index = activeActorH3;
      }
    }
    next.map_visual_state ||= {};
    next.map_visual_state.topology ||= {};
    next.map_visual_state.topology.rooms = visualRooms;
    next.map_visual_state.topology.hexes = selectedDistrictHexes;
    const scope = next?.map_visual_state?.map_meta?.h3_scope;
    if (activeRoomId) {
      next.map_visual_state.map_meta ||= {};
      next.map_visual_state.map_meta.active_room_id = activeRoomId;
      next.map_visual_state.map_meta.map_id = activeRoomId;
    }
    if (scope) {
      const viewedProjection = Object.values(projections)[0] || null;
      if (viewedProjection) {
        scope.viewed_level_id = Number(viewedProjection.level_id);
        scope.viewed_room_id = String(viewedProjection.runtime_dungeon_id || viewedProjection.surface_id || '');
      }
      if (activeRoomId) {
        scope.dungeon_id = activeRoomId;
        scope.room_id = activeRoomId;
      }
      scope.full_district = true;
      scope.scope_mode = 'district_ring';
      if (activeActorH3) {
        scope.h3_index_res14 = activeActorH3;
      }
      scope.world_id = String(manifest.world_id || scope.world_id || '');
      scope.level_id = Number(manifest.active_level_id ?? scope.level_id ?? 0);
      scope.district_r10 = activeActorR10 || scope.district_r10;
      scope.r14_hex_count = Number(canonicalScope?.manifest?.active_r14_count || 0);
      scope.cached_r14_hex_count = Number(canonicalScope?.manifest?.cached_r14_count || 0);
      scope.district_load_decisions = canonicalScope?.manifest?.districts || [];
    }
    return next;
  }

  projectForManifestEntry(projection, entry) {
    const value = clone(projection);
    const hexes = Array.isArray(value?.layout?.hexes) ? value.layout.hexes : [];
    value.layout.hexes = hexes.map((hex) => ({
      ...hex,
      h3_tactical_q: Number(entry.anchor_offset_q || 0) + Number(hex.canonical_q || 0),
      h3_tactical_r: Number(entry.anchor_offset_r || 0) + Number(hex.canonical_r || 0),
      room_id: entry.runtime_dungeon_id || value.surface_id || '',
    }));
    value.runtime_dungeon_id = entry.runtime_dungeon_id || null;
    return value;
  }
}
