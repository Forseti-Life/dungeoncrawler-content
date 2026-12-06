import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(
  path.dirname(fileURLToPath(import.meta.url)),
  '..'
);
const source = fs.readFileSync(
  path.join(
    root,
    'js/v2/utils/action-result-utils.js'
  ),
  'utf8'
);
const module = await import(
  'data:text/javascript;base64,'
  + Buffer.from(source).toString('base64')
);

const text = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'state_effect_change',
        effect_name: 'light',
        target_entity_ref: 'item-lantern',
        change_type: 'apply',
      }],
    },
  },
});

assert.equal(text, 'Effects: light on item-lantern.');

const sigil = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'state_effect_change',
        effect_name: 'sigil',
        target_entity_ref: 'target-creature',
        change_type: 'apply',
      }],
    },
  },
});

assert.equal(sigil, 'Effects: sigil on target-creature.');

const shield = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'state_effect_change',
        effect_name: 'shield',
        target_entity_ref: 'caster',
        change_type: 'apply',
      }],
    },
  },
});

assert.equal(shield, 'Effects: shield on caster.');

const acid = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'damage_application',
        amount: 7,
        damage_type: 'acid',
        target_entity_ref: 'defender',
      }, {
        kind: 'state_effect_change',
        effect_name: 'persistent_damage_acid',
        target_entity_ref: 'defender',
        change_type: 'apply',
      }],
    },
  },
});

assert.equal(
  acid,
  '7 acid applied to defender. Effects: persistent damage acid on defender.'
);

const telekineticProjectile = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'damage_application',
        amount: 8,
        damage_type: 'piercing',
        target_entity_ref: 'defender',
      }],
    },
  },
});

assert.equal(
  telekineticProjectile,
  '8 piercing applied to defender.'
);

const message = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'state_effect_change',
        effect_name: 'message channel',
        target_entity_ref: 'target',
        change_type: 'apply',
      }],
    },
  },
});
assert.equal(message, 'Effects: message channel on target.');

const frostbite = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'state_effect_change',
        effect_name: 'ray of frost slow',
        target_entity_ref: 'defender',
        change_type: 'apply',
      }],
    },
  },
});
assert.equal(
  frostbite,
  'Effects: ray of frost slow on defender.'
);
const ignition = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'damage_application',
        amount: 16,
        damage_type: 'fire',
        target_entity_ref: 'defender',
      }, {
        kind: 'state_effect_change',
        effect_name: 'persistent_damage_fire',
        target_entity_ref: 'defender',
        change_type: 'apply',
      }],
    },
  },
});
assert.equal(
  ignition,
  '16 fire applied to defender. Effects: persistent damage fire on defender.'
);
const electricArc = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'damage_application',
        amount: 16,
        damage_type: 'electricity',
        target_entity_ref: 'defender-one',
      }, {
        kind: 'damage_application',
        amount: 4,
        damage_type: 'electricity',
        target_entity_ref: 'defender-two',
      }],
    },
  },
});
assert.equal(
  electricArc,
  '16 electricity applied to defender-one. 4 electricity applied to defender-two.'
);
const daze = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'damage_application',
        amount: 8,
        damage_type: 'mental',
        target_entity_ref: 'defender',
      }, {
        kind: 'state_effect_change',
        effect_name: 'stunned',
        target_entity_ref: 'defender',
        change_type: 'apply',
      }],
    },
  },
});
assert.equal(
  daze,
  '8 mental applied to defender. Effects: stunned on defender.'
);
const stabilize = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'state_effect_change',
        effect_name: 'dying',
        target_entity_ref: 'defender',
        change_type: 'removed',
      }],
    },
  },
});
assert.equal(stabilize, 'Effects removed: dying on defender.');
const vitalityLash = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'damage_application',
        amount: 20,
        damage_type: 'vitality',
        target_entity_ref: 'skeleton',
      }, {
        kind: 'state_effect_change',
        effect_name: 'enfeebled',
        target_entity_ref: 'skeleton',
        change_type: 'apply',
      }],
    },
  },
});
assert.equal(
  vitalityLash,
  '20 vitality applied to skeleton. Effects: enfeebled on skeleton.'
);
const tangleVine = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'state_effect_change',
        effect_name: 'immobilized',
        target_entity_ref: 'defender',
        change_type: 'apply',
      }, {
        kind: 'state_effect_change',
        effect_name: 'tanglefoot speed penalty',
        target_entity_ref: 'defender',
        change_type: 'apply',
      }],
    },
  },
});
assert.equal(
  tangleVine,
  'Effects: immobilized on defender, tanglefoot speed penalty on defender.'
);
const hauntingHymn = module.describeResolutionOutcome({
  result: {
    resolution_envelope: {
      contract_version: 'combat.resolution_envelope.v1',
      kind: 'combat_resolution_envelope',
      packets: [{
        kind: 'damage_application',
        amount: 8,
        damage_type: 'sonic',
        target_entity_ref: 'listener',
      }, {
        kind: 'state_effect_change',
        effect_name: 'deafened',
        target_entity_ref: 'listener',
        change_type: 'apply',
      }],
    },
  },
});
assert.equal(
  hauntingHymn,
  '8 sonic applied to listener. Effects: deafened on listener.'
);
console.log('Cantrip spell UI result contracts passed.');
