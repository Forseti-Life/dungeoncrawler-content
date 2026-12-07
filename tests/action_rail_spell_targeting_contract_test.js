/**
 * @file
 * Contract test: spell action targeting wiring from rail -> encounter action.
 *
 * Run with:
 *   node tests/action_rail_spell_targeting_contract_test.js
 */

const fs = require('fs');
const path = require('path');

let passed = 0;
let failed = 0;

function assert(condition, message) {
  if (condition) {
    passed++;
    console.log(`  ✓ ${message}`);
  } else {
    failed++;
    console.error(`  ✗ ${message}`);
  }
}

const panelSource = fs.readFileSync(path.resolve(__dirname, '../js/v2/panels/ActionRailPanel.js'), 'utf8');
const encounterSystemSource = fs.readFileSync(path.resolve(__dirname, '../js/v2/systems/EncounterSystem.js'), 'utf8');
const hexmapSource = fs.readFileSync(path.resolve(__dirname, '../js/hexmap.js'), 'utf8');
const targetPickSource = fs.readFileSync(path.resolve(__dirname, '../js/v2/shell/GameShellTargetPickController.js'), 'utf8');

console.log('\n=== Action rail spell targeting contracts ===');

assert(
  panelSource.includes('resolveSpellTargetingMode(option = {}, metadata = {}) {')
    && panelSource.includes('isSpellTargetRequired(targeting = \'\') {')
    && panelSource.includes('isTargetingModeMapPickRequired(targeting = \'\') {')
    && panelSource.includes('const targeting = this.resolveSpellTargetingMode(option, metadata);')
    && panelSource.includes('const targetRequired = this.isSpellTargetRequired(targeting);')
    && panelSource.includes('const maxTargets = Number.isFinite(explicitMaxTargets) && explicitMaxTargets > 0')
    && panelSource.includes('targeting,')
    && panelSource.includes("targetRequired: targetRequired ? '1' : '0',")
    && panelSource.includes('minTargets: String(minTargets),')
    && panelSource.includes('maxTargets: String(Math.max(minTargets, maxTargets || 1)),'),
  'spell entries include canonical targeting metadata, required-target gate wiring, and target-count contract fields'
);

assert(
  encounterSystemSource.includes("targeting: String(button.dataset.targeting || 'contextual').trim().toLowerCase(),")
    && encounterSystemSource.includes("targetRequired: button.dataset.targetRequired === '1',")
    && encounterSystemSource.includes('const targets = this._resolveButtonTargets(context, button);')
    && encounterSystemSource.includes('const targetHex = this._resolveButtonTargetHex(context, button);')
    && encounterSystemSource.includes("this._appendChatLine('System', 'That spell requires a selected target on the map.', 'system');")
    && encounterSystemSource.includes('target_hex: targetHex || undefined,')
    && encounterSystemSource.includes('targets: targets.length > 0 ? targets : undefined,')
    && encounterSystemSource.includes("}, spellTargetRef ? { target: spellTargetRef } : {});")
    && encounterSystemSource.includes("...(spellTargetRef ? { target: spellTargetRef } : {}),"),
  'direct spell execution sends explicit coordinator target refs plus canonical targets[] and map hex payloads'
);

assert(
  panelSource.includes("const allowedDamageTypes = Array.from(new Set(")
    && panelSource.includes("entry?.allowed_types")
    && panelSource.includes('data-spell-damage-type')
    && panelSource.includes('controls: [damageTypeControl, effectStatControl, itemVariantControl, gmRuntimeInputControl, areaControl, directionControl, destinationControl].filter(Boolean).join(\'\'),'),
  'spells expose a required selector for catalog-defined runtime damage types'
);

assert(
  encounterSystemSource.includes("const selectedDamageType = String(damageTypeSelect?.value || '').trim().toLowerCase();")
    && encounterSystemSource.includes("this._appendChatLine('System', 'Choose a damage type before casting this spell.', 'system');")
    && encounterSystemSource.includes('spell_runtime_context: spellRuntimeContext,'),
  'direct spell execution validates and forwards the selected damage type'
);

assert(
  panelSource.includes('data-spell-area-shape')
    && encounterSystemSource.includes('const selectedAreaShape =')
    && encounterSystemSource.includes('area_shape: selectedAreaShape || undefined,')
    && panelSource.includes('data-spell-area-direction')
    && encounterSystemSource.includes('direction: selectedAreaDirection || undefined,'),
  'area-variant spells expose and submit explicit shape and direction selections'
);

assert(
  hexmapSource.includes("interactionType: 'clear_spell_terrain'")
    && hexmapSource.includes("definitionId: 'spell-scatter-scree'")
    && hexmapSource.includes('Cleared the scatter scree from this hex.'),
  'adjacent map interaction clears one active scatter scree hex through the server'
);

assert(
  panelSource.includes('data-spell-destination-q')
    && panelSource.includes('data-spell-destination-r')
    && encounterSystemSource.includes('destination_hex: { q: destinationQ, r: destinationR }'),
  'campaign item movement spells require and submit an explicit destination'
);

assert(
  panelSource.includes('data-spell-effect-stat')
    && panelSource.includes('allowedEffectStats')
    && encounterSystemSource.includes('effect_stat: selectedEffectStat,'),
  'one-use check effects require and submit a selected check scope'
);

assert(
  panelSource.includes('data-spell-item-variant')
    && panelSource.includes('allowed_item_variants')
    && encounterSystemSource.includes('item_variant: selectedItemVariant,')
    && encounterSystemSource.includes('Choose an instrument before casting this spell.'),
  'transient item spells require and submit a catalog-defined item variant'
);

assert(
  panelSource.includes('data-spell-gm-input')
    && panelSource.includes('gmRuntimeInputs')
      && panelSource.includes('metadata?.runtime_inputs')
      && panelSource.includes('Number(input.minimum_rank || 0) <= effectiveRank')
    && panelSource.includes("input.inputType === 'checkbox'")
    && panelSource.includes("input.inputType === 'select'")
    && encounterSystemSource.includes("dataset?.spellGmInput")
    && encounterSystemSource.includes("input?.type === 'checkbox'")
    && encounterSystemSource.includes('[key]: value,'),
  'spells use reusable runtime and GM-adjudication input controls'
);

assert(
  panelSource.includes('sustained.gm_runtime_inputs')
    && panelSource.includes('data-spell-gm-input')
    && encounterSystemSource.includes(
      'spell_runtime_context: spellRuntimeContext'
    ),
  'sustained GM-mode spells require and submit a mode on every Sustain'
);

assert(
  panelSource.includes("execute: 'repeat_aoe_action'")
    && panelSource.includes("'release'")
    && panelSource.includes("'stand'")
    && panelSource.includes("'drop_prone'")
    && panelSource.includes("'hold_position'")
    && panelSource.includes("'actor_decision_accept'")
    && panelSource.includes("'actor_decision_refuse'")
    && encounterSystemSource.includes('executeDirectRelease')
    && encounterSystemSource.includes('executeDirectStand')
    && encounterSystemSource.includes('executeDirectDropProne')
    && encounterSystemSource.includes('executeDirectHoldPosition')
    && encounterSystemSource.includes('executeDirectLeap')
    && encounterSystemSource.includes('executeDirectActorDecisionAccept')
    && encounterSystemSource.includes('executeDirectActorDecisionRefuse'),
  'actor harness primitives are exposed for controlled and task-decision execution'
);

assert(
  panelSource.includes("execute: 'sustain_spell'")
    && panelSource.includes('sustained.sustain_repeat')
    && panelSource.includes("execute: 'repeat_aoe_action'")
    && panelSource.includes("execute: 'dismiss_spell'")
    && encounterSystemSource.includes('async executeDirectSustainSpell(button)')
    && encounterSystemSource.includes('async executeDirectRepeatAoeAction(button)')
    && encounterSystemSource.includes('async executeDirectDismissSpell(button)')
    && encounterSystemSource.includes(`'repeat_aoe_action',
        context.actorRef,`)
    && encounterSystemSource.includes(`'sustain_spell',
        context.actorRef,`),
  'active spells expose canonical Sustain, repeat-area, and Dismiss actions'
);

assert(
  panelSource.includes('const sustainRequired = sustained.sustain_required !== false;')
    && panelSource.includes('const sustainEntry = sustainRequired ?')
    && panelSource.includes('if (sustainEntry) {'),
  'dismissible-only spells expose Dismiss without a Sustain action'
);

assert(
  panelSource.includes('share_infectious_enthusiasm')
    && encounterSystemSource.includes('executeDirectShareInfectiousEnthusiasm')
    && panelSource.includes('execute: executeKey || actionId'),
  'observed ally effects expose a direct one-action claim route'
);

assert(
  encounterSystemSource.includes("const spellTargetHex = payload.targeting === 'self_area'")
    && encounterSystemSource.includes('target_hex: spellTargetHex || undefined,'),
  'self-centered area spells do not inherit a stale selected map hex'
);

assert(
  panelSource.includes('targetRolesJson: targetRoles.length > 0')
    && targetPickSource.includes('resolveCurrentTargetRole(session = null)')
    && targetPickSource.includes('target_role: nextRole ?')
    && targetPickSource.includes("String(role.id || '').trim().toLowerCase()"),
  'relationship spells select and submit explicit ally/enemy target roles'
);

assert(
  panelSource.includes("metadata?.completion_policy")
    && panelSource.includes('targetPolicy.rank_overrides')
    && panelSource.includes('rankedTargetPolicy.maximum')
    && targetPickSource.includes("String(session?.completionPolicy || '') === 'manual'")
    && targetPickSource.includes('completeTargetPickSession(q = null, r = null)')
    && targetPickSource.includes('Finish selection'),
  'ranked up-to or unlimited target spells use explicit Finish selection'
);

console.log('\n============================================');
console.log(`Passed: ${passed}`);
console.log(`Failed: ${failed}`);
if (failed > 0) {
  console.error('SOME TESTS FAILED');
  process.exit(1);
}
console.log('ALL TESTS PASSED');
