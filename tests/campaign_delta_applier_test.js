import assert from 'node:assert/strict';
import { CampaignDeltaApplier } from '../js/game-coordinator/CampaignDeltaApplier.js';
import { RuntimeStateStore } from '../js/game-coordinator/RuntimeStateStore.js';

const store = new RuntimeStateStore();
const applied = [];
const event = {
  id: 44,
  data: {
    schema_version: 'campaign-delta-v1',
    delta_type: 'actor_move',
    idempotency_key: 'move-1',
    actor_id: 'actor-1',
    from_h3: '8e2a134d4d9802f',
    to_h3: '8e2a134d4d98007',
    world_id: 'Forseti',
    level_id: 0,
    dungeon_id: 'district-1',
    local_hex: { q: 1, r: 0 },
    path: ['8e2a134d4d9802f', '8e2a134d4d98007'],
    state_revision: 100,
  },
};

const first = await CampaignDeltaApplier.apply(store, event, {
  applyActorMove: async (delta) => applied.push(delta),
});
assert.equal(first.applied, true);
assert.equal(store.getAppliedRevision('actor-1'), 100);
assert.equal(store.getAppliedEventCursor(), 44);
assert.equal(applied.length, 1);

const duplicate = await CampaignDeltaApplier.apply(store, event, {
  applyActorMove: async (delta) => applied.push(delta),
});
assert.equal(duplicate.applied, false);
assert.equal(duplicate.reason, 'duplicate_revision');
assert.equal(applied.length, 1);

console.log('campaign_delta_applier_test: ok');
