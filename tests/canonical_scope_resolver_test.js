import assert from 'node:assert/strict';
import { CanonicalScopeResolver } from '../js/v2/scope/CanonicalScopeResolver.js';

class MemoryStorage {
  records = new Map();
  async get(key) {
    const record = this.records.get(key);
    return record ? { status: 'hit', record } : { status: 'miss' };
  }
  async put(record) {
    this.records.set(record.projection_key, record);
    return { status: 'stored' };
  }
  async touch() {}
  async delete(key) {
    this.records.delete(key);
  }
  async prune() {}
}

const activeEntry = {
  district_h3: '8a2a134d4d9ffff',
  level_id: 0,
  active: true,
  runtime_dungeon_id: 'active-runtime',
  source_dungeon_id: 'source-active',
  source_version_id: 'version-active',
  projection_schema_version: 'canonical-client-projection-v1',
  projection_key: 'key-active',
  expected_r14_count: 2401,
  anchor_offset_q: 0,
  anchor_offset_r: 0,
};
const cachedEntry = {
  ...activeEntry,
  district_h3: '8a2a1348936ffff',
  level_id: -1,
  active: false,
  runtime_dungeon_id: 'cached-runtime',
  source_dungeon_id: 'source-cached',
  source_version_id: 'version-cached',
  projection_key: 'key-cached',
};
const manifest = {
  actor_id: 'actor-1',
  actor_h3: '8e2a134d4d98007',
  world_id: 'Forseti',
  active_level_id: 0,
  origin_r10: activeEntry.district_h3,
  active_r14_count: 2401,
  cached_r14_count: 4802,
  districts: [activeEntry, cachedEntry],
};
let fetches = 0;
const fetchImpl = async (url) => {
  fetches += 1;
  if (String(url).includes('canonical-projection')) {
    const parsed = new URL(String(url), 'http://localhost');
    const key = parsed.searchParams.get('projection_key');
    const entry = key === activeEntry.projection_key ? activeEntry : cachedEntry;
    const payload = {
      schema_version: entry.projection_schema_version,
      projection_key: entry.projection_key,
      source_dungeon_id: entry.source_dungeon_id,
      source_version_id: entry.source_version_id,
      world_id: 'Forseti',
      level_id: entry.level_id,
      district_h3: entry.district_h3,
      surface_id: entry.runtime_dungeon_id,
      expected_r14_count: entry.expected_r14_count,
      layout: {
        hexes: [{
          h3_index_res14: '8e2a134d4d98007',
          q: 0,
          r: 0,
          canonical_q: 0,
          canonical_r: 0,
        }],
      },
    };
    const rawText = JSON.stringify(payload);
    return {
      ok: true,
      status: 200,
      headers: { get: () => '' },
      text: async () => rawText,
    };
  }
  throw new Error(`unexpected URL ${url}`);
};

const resolver = new CanonicalScopeResolver({ storage: new MemoryStorage(), fetchImpl });
resolver.manifest = manifest;
const cold = await resolver.resolveActiveScope({});
assert.equal(fetches, 2);
assert.equal(Object.keys(cold.activeProjections).length, 1);
assert.equal(Object.keys(cold.cachedProjections).length, 1);
assert.equal(cold.activeProjections[activeEntry.runtime_dungeon_id].layout.hexes[0].h3_tactical_q, 0);

const warm = await resolver.resolveActiveScope({});
assert.equal(fetches, 2);
assert.equal(warm.metrics.disk_hits, 2);
assert.equal(warm.metrics.http_fetches, 0);
assert.equal(warm.metrics.active_r14, 2401);
assert.equal(warm.metrics.cached_r14, 4802);

const merged = resolver.mergeBundle({
  launch_character: {
    instance_id: 'actor-1',
    placement: { h3_index_res14: 'stale-h3', room_id: 'stale-room' },
  },
  dungeon_payload: { entities: [{ instance_id: 'actor-1', placement: { h3_index_res14: 'stale-h3' } }] },
  map_visual_state: { map_meta: { h3_scope: {} }, topology: { rooms: {} }, occupants: { party: [{
    occupant_id: 'actor-1',
    room_id: 'stale-room',
    hex_id: 'stale-h3',
  }] } },
}, warm);
assert.equal(merged.launch_character.placement.h3_index_res14, manifest.actor_h3);
assert.equal(merged.dungeon_payload.entities[0].placement.h3_index_res14, manifest.actor_h3);
assert.equal(merged.map_visual_state.occupants.party[0].hex_id, manifest.actor_h3);
assert.equal(
  merged.map_visual_state.map_meta.h3_scope.full_district,
  true,
  'manifest hydration restores the district-ring LOS contract after lightweight bootstrap',
);
const viewed = resolver.mergeBundle({
  launch_context: {},
  dungeon_payload: { rooms: {
    'active-runtime': { room_id: 'active-runtime', hexes: [{ hex_id: 'stale-upper' }] },
  } },
  map_visual_state: {
    map_meta: { h3_scope: {} },
    topology: { rooms: {
      'active-runtime': {
        room_id: 'active-runtime',
        hexes: [{ hex_id: 'stale-upper', level_id: 0 }],
      },
    } },
    occupants: { party: [] },
  },
}, warm, { viewedLevelId: -1 });
assert.deepEqual(
  Object.keys(viewed.map_visual_state.topology.rooms).sort(),
  ['active-runtime', 'cached-runtime'],
  'view switches retain actor-level topology authority alongside the viewed-level room',
);
assert.equal(viewed.map_visual_state.topology.rooms['cached-runtime'].hexes[0].level_id, -1,
  'rendered room cells retain their canonical projection level');
assert.equal(viewed.map_visual_state.topology.hexes[0].level_id, -1);
assert.equal(viewed.map_visual_state.topology.hexes[0].room_id, 'cached-runtime');
assert.equal(viewed.dungeon_payload.active_room_id, 'active-runtime',
  'view selection must not replace the actor-centered active room');

let manifestFetches = 0;
const refreshResolver = new CanonicalScopeResolver({
  storage: new MemoryStorage(),
  fetchImpl: async (url) => {
    const parsed = new URL(String(url), 'http://localhost');
    assert.equal(parsed.searchParams.has('force_manifest'), false);
    assert.equal(parsed.pathname, '/api/map/scope-manifest');
    manifestFetches += 1;
    return {
      ok: true,
      status: 200,
      json: async () => ({
        manifest_version: `manifest-${manifestFetches}`,
        districts: [],
      }),
    };
  },
});
const initialScope = await refreshResolver.resolveActiveScope({});
const cachedScope = await refreshResolver.resolveActiveScope({});
const refreshedScope = await refreshResolver.resolveActiveScope({ force_manifest: true });
assert.equal(manifestFetches, 2);
assert.equal(initialScope.manifest.manifest_version, 'manifest-1');
assert.equal(cachedScope.manifest.manifest_version, 'manifest-1');
assert.equal(refreshedScope.manifest.manifest_version, 'manifest-2');

console.log('canonical_scope_resolver_test: ok');
