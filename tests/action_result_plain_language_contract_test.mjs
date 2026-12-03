import assert from 'node:assert/strict';
import {
  buildActionPreview,
  describeResolutionOutcome,
  getResolutionEnvelope,
} from '../js/v2/utils/action-result-utils.js';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const payload = {
  resolution_envelope: {
    contract_version: 'combat.resolution_envelope.v1',
    kind: 'combat_resolution_envelope',
    packets: [
      {
        contract_version: 'combat.damage_packet.v1',
        kind: 'damage_application',
        target_entity_ref: 'goblin-1',
        damage_type: 'fire',
        amount: 7,
        metadata: {
          original_amount: 12,
          resistance_applied: 5,
        },
      },
      {
        kind: 'state_effect_change',
        change_type: 'applied',
        effect_name: 'burning',
        target_entity_ref: 'goblin-1',
      },
    ],
    result: {
      degree: 'success',
      roll: 14,
      total: 22,
    },
  },
};

assert.ok(getResolutionEnvelope(payload));
const summary = describeResolutionOutcome(
  payload,
  { resolveTarget: () => 'Goblin' }
);
assert.match(summary, /success/);
assert.match(summary, /12 rolled to 7 fire applied to Goblin/);
assert.match(summary, /resistance 5/);
assert.match(summary, /burning on Goblin/);

const preview = buildActionPreview({
  dataset: {
    actionLabel: 'Cast Fireball',
    actionCost: '2',
    spellName: 'Fireball',
    targetName: 'Goblin',
    targeting: 'area_origin',
  },
});
assert.match(preview, /2 actions/);
assert.match(preview, /target Goblin/);
assert.match(preview, /area origin targeting/);

const here = path.dirname(fileURLToPath(import.meta.url));
const panel = fs.readFileSync(
  path.resolve(here, '../js/v2/panels/ActionRailPanel.js'),
  'utf8'
);
const chat = fs.readFileSync(
  path.resolve(here, '../js/v2/panels/ChatPanel.js'),
  'utf8'
);
assert.match(panel, /buildActionPreview/);
assert.match(panel, /actionRailConfirmed/);
assert.match(panel, /Select Confirm to execute once/);
assert.match(panel, /delete button\.dataset\.actionRailConfirmed/);
assert.match(chat, /describeResolutionOutcome/);
assert.match(chat, /includeEffects: false/);

console.log('Action result plain-language contract passed.');
