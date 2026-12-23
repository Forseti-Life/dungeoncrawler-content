/**
 * Contract tests for MapPatchBuilder.js and MapSceneStore.js.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  PATCH_SCHEMA_VERSION,
  MapPatchBuilder,
  operationTargetKey,
} from '../../js/v2/map/MapPatchBuilder.js';
import {
  STORE_EVENTS,
  MapSceneStore,
} from '../../js/v2/map/MapSceneStore.js';
import { availableAsset, makeScene, missingAsset } from './fixtures.mjs';

function builder(source = 'interaction', baseRevision = 1) {
  return new MapPatchBuilder({ sceneId: 'scene:test-1', baseRevision, source });
}

test('builder validates constructor inputs', () => {
  assert.throws(() => new MapPatchBuilder({ sceneId: '', baseRevision: 1, source: 'interaction' }), /MapPatchBuilder: sceneId must be a non-empty string/);
  assert.throws(() => new MapPatchBuilder({ sceneId: 's', baseRevision: -1, source: 'interaction' }), /baseRevision must be an integer >= 0/);
  assert.throws(() => new MapPatchBuilder({ sceneId: 's', baseRevision: 1, source: 'nope' }), /source "nope" must be one of/);
});

test('builder enforces operation source permissions', () => {
  assert.throws(
    () => builder('viewport').setSelection(makeScene().selection),
    /operation "set_selection" is not allowed for source "viewport" \(allowed: interaction, surface\)/,
  );
  assert.throws(
    () => builder('interaction').setCapabilities(makeScene().capabilities),
    /operation "set_capabilities" is not allowed for source "interaction" \(allowed: surface\)/,
  );
  assert.throws(
    () => builder('surface').setAsset(availableAsset('object:rock', 'object')),
    /operation "set_asset" is not allowed for source "surface" \(allowed: asset_loader\)/,
  );
});

test('builder rejects unknown ops, bad shapes, duplicates, and non-serializable values', () => {
  assert.throws(() => builder().addOperation({ op: 'bogus' }), /op has unsupported value "bogus"/);
  assert.throws(() => builder().setLayerVisibility('terrain', 'yes'), /visible must be a boolean/);
  assert.throws(() => builder().addOperation({ op: 'set_camera' }), /operation\.camera is required/);
  assert.throws(
    () => builder().addOperation({ op: 'set_camera', camera: {}, extra: 1 }),
    /operation\.extra is not an allowed field/,
  );
  assert.throws(
    () => builder().setCamera({ ...makeScene().camera, fn: () => {} }),
    /contains non-serializable value of type function/,
  );
  const b = builder();
  b.setLayerVisibility('grid', false);
  assert.throws(() => b.setLayerVisibility('grid', true), /duplicate operation target "set_layer_visibility:grid" in one patch/);
});

test('builder rejects duplicate asset targets per asset_key', () => {
  const b = builder('asset_loader');
  b.setAsset(missingAsset('object:rock', 'object'));
  assert.throws(
    () => b.setAsset(availableAsset('object:rock', 'object')),
    /duplicate operation target "set_asset:asset:object:rock" in one patch/,
  );
  assert.equal(operationTargetKey({ op: 'set_selection' }), 'set_selection');
  assert.throws(() => operationTargetKey({ op: 'set_asset', asset: {} }), /requires an asset object with asset_key/);
});

test('builder advances base revision only forward and limits operation count', () => {
  const b = builder('surface', 1);
  b.advanceBaseRevision(3);
  assert.equal(b.baseRevision, 3);
  assert.throws(() => b.advanceBaseRevision(2), /baseRevision cannot move backwards: current=3, requested=2/);
  assert.throws(() => b.advanceBaseRevision(1.5), /advanceBaseRevision requires an integer >= 0/);
  assert.throws(() => builder().build(), /cannot build a patch with no operations/);

  const many = builder('surface');
  for (let i = 0; i < 500; i += 1) {
    many.setLayerVisibility(`layer-${i}`, i % 2 === 0);
  }
  assert.throws(() => many.setLayerVisibility('layer-500', true), /operation limit of 500 exceeded/);
});

test('builder build returns cloned map-scene-patch-v1 envelope', () => {
  const b = builder('surface', 4);
  const capabilities = { ...makeScene().capabilities, pan: false };
  b.setCapabilities(capabilities);
  const patch = b.build();
  assert.equal(patch.schema_version, PATCH_SCHEMA_VERSION);
  assert.equal(patch.scene_id, 'scene:test-1');
  assert.equal(patch.base_revision, 4);
  assert.equal(patch.source, 'surface');
  assert.equal(patch.operations.length, 1);
  capabilities.pan = true;
  assert.equal(patch.operations[0].capabilities.pan, false);
});

test('store applies layers visibility patch atomically and emits typed then global events', () => {
  const store = new MapSceneStore(makeScene());
  const events = [];
  const unsub = store.subscribe((event) => events.push(event.type));
  const patch = builder('interaction')
    .setLayerVisibility('fog', false)
    .setSelection({
      selected_cell_keys: ['axial:0,0'],
      selected_placement_ids: [],
      hovered_cell_key: null,
      hovered_placement_id: null,
    })
    .build();
  const result = store.applyPatch(patch);
  assert.equal(result.revision, 2);
  assert.equal(result.events.length, 2);
  assert.deepEqual(events, [
    STORE_EVENTS.LAYER_VISIBILITY_CHANGED,
    STORE_EVENTS.SELECTION_CHANGED,
    STORE_EVENTS.CHANGE,
  ]);
  assert.equal(store.scene.layersById.get('fog').visible, false);
  assert.deepEqual(store.scene.selection.selected_cell_keys, ['axial:0,0']);
  unsub();
});

test('store rejects mismatched scene, revision, and invalid envelopes', () => {
  const store = new MapSceneStore(makeScene());
  const patch = builder().setLayerVisibility('grid', false).build();
  assert.throws(() => store.applyPatch({ ...patch, scene_id: 'scene:other' }), /patch\.scene_id "scene:other" does not match scene "scene:test-1"/);
  assert.throws(() => store.applyPatch({ ...patch, base_revision: 0 }), /revision mismatch for scene "scene:test-1": store revision is 1 but patch base_revision is 0/);
  assert.throws(() => store.applyPatch({ ...patch, schema_version: 'map-scene-patch-v2' }), /map-scene-patch-v1/);
  assert.throws(() => store.applyPatch({ ...patch, operations: [] }), /patch\.operations must be a non-empty array/);
});

test('store enforces patch source permissions and duplicate targets independently', () => {
  const store = new MapSceneStore(makeScene());
  const selection = makeScene().selection;
  const forbidden = {
    schema_version: PATCH_SCHEMA_VERSION,
    scene_id: 'scene:test-1',
    base_revision: 1,
    source: 'viewport',
    operations: [{ op: 'set_selection', selection }],
  };
  assert.throws(() => store.applyPatch(forbidden), /patch\.operations\[0\]\.op "set_selection" is not allowed for source "viewport"/);
  const dup = {
    schema_version: PATCH_SCHEMA_VERSION,
    scene_id: 'scene:test-1',
    base_revision: 1,
    source: 'surface',
    operations: [
      { op: 'set_layer_visibility', layer_id: 'grid', visible: false },
      { op: 'set_layer_visibility', layer_id: 'grid', visible: true },
    ],
  };
  assert.throws(() => store.applyPatch(dup), /duplicate operation target "set_layer_visibility:grid" in one patch/);
});

test('store layer visibility and capability gating hard-fail', () => {
  const store = new MapSceneStore(makeScene());
  const unknown = builder('surface')
    .setLayerVisibility('ghost', true)
    .build();
  assert.throws(() => store.applyPatch(unknown), /references unknown layer "ghost"/);

  const gameplay = new MapSceneStore(makeScene());
  const showSource = builder('surface').setLayerVisibility('source_art', true).build();
  assert.throws(() => gameplay.applyPatch(showSource), /cannot make layer "source_art" visible while capability "source_art" is false/);

  const disableVisible = builder('surface')
    .setCapabilities({ ...makeScene().capabilities, overlays: false })
    .build();
  assert.throws(() => new MapSceneStore(makeScene()).applyPatch(disableVisible), /capabilities disables "overlays" while layer "overlays" is visible/);
});

test('store asset updates validate kind/variant immutability and emit previous', () => {
  const store = new MapSceneStore(makeScene());
  const seen = [];
  store.on(STORE_EVENTS.ASSET_CHANGED, (event) => seen.push(event));
  const updated = availableAsset('terrain:grass', 'terrain', { url: '/files/new-grass.webp' });
  store.applyPatch(builder('asset_loader').setAsset(updated).build());
  assert.equal(store.scene.assetsByKey.get('terrain:grass').url, '/files/new-grass.webp');
  assert.equal(seen.length, 1);
  assert.equal(seen[0].previous.url, '/files/terrain-grass.webp');

  const kindChange = builder('asset_loader')
    .setAsset(availableAsset('terrain:grass', 'terrain', { kind: 'object' }))
    .build();
  assert.throws(() => new MapSceneStore(makeScene()).applyPatch(kindChange), /must be prefixed with "object:"/);

  const variantChange = builder('asset_loader')
    .setAsset(availableAsset('terrain:grass', 'terrain', { variant: 'snowy' }))
    .build();
  assert.throws(() => new MapSceneStore(makeScene()).applyPatch(variantChange), /cannot change variant from null to "snowy"/);

  const unknownKey = builder('asset_loader')
    .setAsset(missingAsset('object:ghost', 'object'))
    .build();
  assert.throws(() => new MapSceneStore(makeScene()).applyPatch(unknownKey), /does not exist in scene assets/);
});

test('store does not mutate state when a later operation fails', () => {
  const store = new MapSceneStore(makeScene());
  const patch = {
    schema_version: PATCH_SCHEMA_VERSION,
    scene_id: 'scene:test-1',
    base_revision: 1,
    source: 'surface',
    operations: [
      { op: 'set_layer_visibility', layer_id: 'grid', visible: false },
      { op: 'set_layer_visibility', layer_id: 'ghost', visible: true },
    ],
  };
  assert.throws(() => store.applyPatch(patch), /unknown layer "ghost"/);
  assert.equal(store.revision, 1);
  assert.equal(store.scene.layersById.get('grid').visible, true);
});

test('store subscription validation and listener error isolation', () => {
  const store = new MapSceneStore(makeScene());
  assert.throws(() => store.on('', () => {}), /event type must be a non-empty string/);
  assert.throws(() => store.on('change', 'nope'), /listener must be a function/);
  const errors = [];
  const original = console.error;
  console.error = (...args) => errors.push(args);
  try {
    store.subscribe(() => { throw new Error('boom'); });
    const patch = builder('surface').setLayerVisibility('grid', false).build();
    assert.doesNotThrow(() => store.applyPatch(patch));
    assert.equal(store.scene.layersById.get('grid').visible, false);
    assert.ok(errors.length >= 1);
  } finally {
    console.error = original;
  }
});
