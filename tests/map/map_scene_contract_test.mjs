/**
 * Contract tests for js/v2/map/MapScene.js (map-scene-v1 wrapper/validator).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
  LAYER_ORDER,
  MapScene,
  validateAssetRecord,
  validateCamera,
  validateCapabilities,
  validateSelection,
} from '../../js/v2/map/MapScene.js';
import { availableAsset, makeScene, missingAsset } from './fixtures.mjs';

function expectSceneError(scene, pattern) {
  assert.throws(() => new MapScene(scene), (error) => {
    assert.ok(error instanceof Error);
    assert.match(error.message, /^MapScene: /);
    assert.match(error.message, pattern);
    return true;
  });
}

test('accepts a minimal gameplay_map scene and exposes frozen snapshots', () => {
  const raw = makeScene();
  const scene = new MapScene(raw);
  assert.equal(scene.sceneId, 'scene:test-1');
  assert.equal(scene.revision, 1);
  assert.equal(scene.profile, 'gameplay_map');
  assert.equal(scene.layers.length, 10);
  assert.equal(scene.layersById.get('terrain').z_index, 10);
  assert.equal(scene.cellsByKey.get('axial:0,0').terrain_type, 'grass');
  assert.equal(scene.assetsByKey.get('terrain:grass').kind, 'terrain');
  assert.equal(scene.placementsById.get('obj-1').layer_id, 'objects');
  assert.ok(Object.isFrozen(scene.toJSON()));
  assert.ok(Object.isFrozen(scene.toJSON().cells));
  assert.ok(Object.isFrozen(scene.toJSON().cells[0]));
  raw.cells[0].terrain_type = 'lava';
  assert.equal(scene.cells[0].terrain_type, 'grass');
});

test('rejects wrong schema_version, revision, and unknown top-level keys', () => {
  expectSceneError(makeScene({ schema_version: 'map-scene-v2' }), /schema_version must be "map-scene-v1"/);
  expectSceneError(makeScene({ revision: -1 }), /scene\.revision must be >= 0/);
  expectSceneError(makeScene({ profile: 'space_map' }), /scene\.profile must be one of/);
  expectSceneError(makeScene({ extra: true }), /extra is not an allowed field/);
});

test('surface_binding.surface must match scene profile', () => {
  const scene = makeScene();
  scene.surface_binding = { ...scene.surface_binding, surface: 'world_map' };
  expectSceneError(scene, /must match scene\.profile "gameplay_map"/);
});

test('profile domain bindings are enforced', () => {
  const world = makeScene({ profile: 'world_map' });
  world.surface_binding = { surface: 'world_map', context_id: 'ctx-1', campaign_id: 7 };
  world.coordinate_system = { ...world.coordinate_system, domain: 'axial' };
  expectSceneError(world, /profile "world_map" does not support domain "axial"/);

  const room = makeScene({ profile: 'room_editor' });
  room.surface_binding = { surface: 'room_editor', context_id: 'ctx-1', campaign_id: 7 };
  room.coordinate_system = { ...room.coordinate_system, domain: 'h3' };
  expectSceneError(room, /profile "room_editor" does not support domain "h3"/);
});

test('capability profile constraints are enforced', () => {
  const room = makeScene({ profile: 'room_editor' });
  room.surface_binding = { surface: 'room_editor', context_id: 'ctx-1', campaign_id: 7 };
  room.assets.push(availableAsset('object:rock2', 'object'));
  assert.throws(
    () => validateCapabilities({ ...room.capabilities, tokens: true }, 'room_editor'),
    /profile "room_editor" requires tokens=false/,
  );
  assert.throws(
    () => validateCapabilities({ ...room.capabilities, edit: false }, 'room_editor'),
    /profile "room_editor" requires edit=true/,
  );
  assert.throws(
    () => validateCapabilities({ ...makeScene().capabilities, edit: true }, 'gameplay_map'),
    /profile "gameplay_map" requires edit=false/,
  );
  assert.throws(
    () => validateCapabilities({ ...makeScene().capabilities, pan: 'yes' }, 'gameplay_map'),
    /must be a boolean/,
  );
});

test('layer order, z_index, surface_scope, and asset_key coupling are enforced', () => {
  const reordered = makeScene();
  const first = reordered.layers[0];
  reordered.layers[0] = reordered.layers[1];
  reordered.layers[1] = first;
  expectSceneError(reordered, /must contain exactly the canonical layer order/);

  const badZ = makeScene();
  badZ.layers[1] = { ...badZ.layers[1], z_index: 99 };
  expectSceneError(badZ, /layer "terrain" requires z_index 10/);

  const badScope = makeScene();
  badScope.layers[9] = { ...badScope.layers[9], surface_scope: 'world' };
  expectSceneError(badScope, /layer "hud" requires surface_scope "screen"/);

  const gatedVisible = makeScene();
  gatedVisible.capabilities = { ...gatedVisible.capabilities, tokens: false };
  gatedVisible.layers = gatedVisible.layers.map((layer) => (
    layer.id === 'tokens' ? { ...layer, visible: true } : layer
  ));
  expectSceneError(gatedVisible, /layer "tokens" cannot be visible when capability "tokens" is false/);

  const terrainAsset = makeScene();
  terrainAsset.layers = terrainAsset.layers.map((layer) => (
    layer.id === 'terrain' ? { ...layer, asset_key: 'terrain:grass' } : layer
  ));
  expectSceneError(terrainAsset, /only source_art and overlays layers may reference an asset/);
});

test('axial and h3 cell refs must agree with cell_key', () => {
  const badAxial = makeScene();
  badAxial.cells[0] = {
    ...badAxial.cells[0],
    cell_key: 'axial:1,0',
  };
  expectSceneError(badAxial, /cell_key must equal "axial:0,0"/);

  const h3Scene = makeScene();
  h3Scene.coordinate_system = { ...h3Scene.coordinate_system, domain: 'h3' };
  const h3 = '8928308280fffff';
  h3Scene.cells = [{
    ...h3Scene.cells[0],
    cell_key: `h3:${h3}`,
    cell_ref: { domain: 'h3', h3 },
  }];
  h3Scene.placements = [];
  assert.equal(new MapScene(h3Scene).cells[0].cell_key, `h3:${h3}`);

  const badH3 = structuredClone(h3Scene);
  badH3.cells[0].cell_ref = { domain: 'h3', h3: 'NOTHEX' };
  expectSceneError(badH3, /must be a 15-character lowercase hex h3 index/);
});

test('cell terrain and source asset references are strictly validated', () => {
  const half = makeScene();
  half.cells[0] = { ...half.cells[0], terrain_asset_key: null };
  expectSceneError(half, /terrain_type and terrain_asset_key must either both be set or both be null/);

  const wrongKind = makeScene();
  wrongKind.cells[0] = { ...wrongKind.cells[0], terrain_asset_key: 'object:rock' };
  expectSceneError(wrongKind, /must have kind "terrain"/);

  const unknown = makeScene();
  unknown.cells[0] = { ...unknown.cells[0], terrain_asset_key: 'terrain:lava' };
  expectSceneError(unknown, /references unknown asset "terrain:lava"/);

  const notApplicable = makeScene();
  notApplicable.assets = notApplicable.assets.map((asset) => (
    asset.asset_key === 'terrain:grass'
      ? {
        ...asset,
        status: 'not_applicable',
        url: null,
        missing_reason: null,
        hash: null,
        width: null,
        height: null,
        mime_type: null,
      }
      : asset
  ));
  expectSceneError(notApplicable, /terrain cell cannot reference a not_applicable asset/);
});

test('cell tags and label limits are enforced', () => {
  const dup = makeScene();
  dup.cells[0] = { ...dup.cells[0], tags: ['snow', 'snow'] };
  expectSceneError(dup, /duplicates tag "snow"/);

  const tooMany = makeScene();
  tooMany.cells[0] = {
    ...tooMany.cells[0],
    tags: Array.from({ length: 17 }, (_, i) => `tag-${i}`),
  };
  expectSceneError(tooMany, /must be an array of at most 16 items/);
});

test('placement kind/layer/capability/asset semantics are enforced', () => {
  const wrongLayer = makeScene();
  wrongLayer.placements[0] = { ...wrongLayer.placements[0], layer_id: 'terrain' };
  expectSceneError(wrongLayer, /placement kind "object" must use layer "objects"/);

  const tokenGated = makeScene();
  tokenGated.capabilities = { ...tokenGated.capabilities, tokens: false };
  tokenGated.layers = tokenGated.layers.map((layer) => (
    layer.id === 'tokens' ? { ...layer, visible: false } : layer
  ));
  tokenGated.assets.push(availableAsset('token:hero', 'token'));
  tokenGated.placements.push({
    placement_id: 'tok-1',
    kind: 'token',
    object_ref: 'hero',
    cell_key: 'axial:0,0',
    position: null,
    layer_id: 'tokens',
    asset_key: 'token:hero',
    label: null,
    rotation_degrees: 0,
    scale: 1,
    z_order: 0,
    visible: false,
    interactive: false,
    hit_area: null,
  });
  expectSceneError(tokenGated, /placement kind "token" requires capability "tokens"/);

  const missingRef = makeScene();
  missingRef.placements[0] = { ...missingRef.placements[0], object_ref: null };
  expectSceneError(missingRef, /kind "object" requires object_ref/);

  const labelAsset = makeScene();
  labelAsset.placements.push({
    placement_id: 'lbl-1',
    kind: 'label',
    object_ref: null,
    cell_key: 'axial:0,0',
    position: null,
    layer_id: 'labels',
    asset_key: null,
    label: '',
    rotation_degrees: 0,
    scale: 1,
    z_order: 0,
    visible: true,
    interactive: false,
    hit_area: null,
  });
  expectSceneError(labelAsset, /label placements require a non-empty label/);

  const badHit = makeScene();
  badHit.placements[0] = { ...badHit.placements[0], hit_area: { shape: 'circle', width: 0, height: 0 } };
  expectSceneError(badHit, /width and height must be positive for interactive placements/);

  const nonInteractiveHit = makeScene();
  nonInteractiveHit.placements[0] = { ...nonInteractiveHit.placements[0], interactive: false };
  expectSceneError(nonInteractiveHit, /non-interactive placements must have null hit_area/);
});

test('placement geometry bounds are enforced', () => {
  const scale = makeScene();
  scale.placements[0] = { ...scale.placements[0], scale: 0 };
  expectSceneError(scale, /scale must be between 0.01 and 100/);

  const rotation = makeScene();
  rotation.placements[0] = { ...rotation.placements[0], rotation_degrees: 361 };
  expectSceneError(rotation, /rotation_degrees must be between -360 and 360/);

  const zOrder = makeScene();
  zOrder.placements[0] = { ...zOrder.placements[0], z_order: 10001 };
  expectSceneError(zOrder, /z_order must be <= 10000/);
});

test('asset records enforce prefix, status shapes, and hash format', () => {
  assert.throws(
    () => validateAssetRecord({ ...availableAsset('rock', 'object') }, 'asset'),
    /must be prefixed with "object:"/,
  );
  assert.throws(
    () => validateAssetRecord({ ...availableAsset('object:rock', 'object'), hash: 'XYZ' }, 'asset'),
    /64-character lowercase hex sha256/,
  );
  assert.throws(
    () => validateAssetRecord({
      ...availableAsset('object:rock', 'object'),
      status: 'missing',
      url: '/files/x.webp',
      missing_reason: 'file_missing',
    }, 'asset'),
    /must be null when status is missing/,
  );
  assert.throws(
    () => validateAssetRecord({
      ...availableAsset('object:rock', 'object'),
      status: 'missing',
      url: null,
      missing_reason: null,
      hash: null,
      width: null,
      height: null,
      mime_type: null,
    }, 'asset'),
    /missing_reason must be set when status is missing/,
  );
  assert.throws(
    () => validateAssetRecord(missingAsset('object:rock', 'object', 'bogus'), 'asset'),
    /missing_reason must be one of/,
  );
  assert.doesNotThrow(() => validateAssetRecord(missingAsset('object:rock', 'object'), 'asset'));
});

test('camera validation enforces ranges and fit prerequisites', () => {
  const base = makeScene().camera;
  assert.throws(
    () => validateCamera({ ...base, zoom: 0 }, { bounds: null, cellKeys: new Set() }),
    /camera\.zoom must be between 0.01 and 100/,
  );
  assert.throws(
    () => validateCamera({ ...base, padding: 513 }, { bounds: null, cellKeys: new Set() }),
    /camera\.padding must be between 0 and 512/,
  );
  assert.throws(
    () => validateCamera(
      { ...base, fit_mode: 'fit_bounds' },
      { bounds: null, cellKeys: new Set() },
    ),
    /fit_bounds requires scene bounds/,
  );
  assert.throws(
    () => validateCamera(
      { ...base, fit_mode: 'fit_active_cell' },
      { bounds: null, cellKeys: new Set() },
    ),
    /fit_active_cell requires camera focus/,
  );
  assert.throws(
    () => validateCamera(
      { ...base, focus: 'axial:9,9' },
      { bounds: null, cellKeys: new Set(['axial:0,0']) },
    ),
    /camera\.focus references unknown cell "axial:9,9"/,
  );
});

test('selection validation rejects duplicates and unknown references', () => {
  const context = {
    cellIndex: new Set(['axial:0,0']),
    placementIndex: new Set(['obj-1']),
  };
  const base = makeScene().selection;
  assert.throws(
    () => validateSelection({ ...base, selected_cell_keys: ['axial:0,0', 'axial:0,0'] }, context),
    /duplicates cell "axial:0,0"/,
  );
  assert.throws(
    () => validateSelection({ ...base, selected_cell_keys: ['axial:5,5'] }, context),
    /references unknown cell "axial:5,5"/,
  );
  assert.throws(
    () => validateSelection({ ...base, selected_placement_ids: ['ghost'] }, context),
    /references unknown placement "ghost"/,
  );
  assert.throws(
    () => validateSelection(
      { ...base, selected_cell_keys: Array.from({ length: 1001 }, (_, i) => `axial:${i},0`) },
      context,
    ),
    /must contain at most 1000 items/,
  );
});

test('layer order export matches canonical sequence', () => {
  assert.deepEqual([...LAYER_ORDER], [
    'source_art', 'terrain', 'district_cells', 'objects', 'grid',
    'labels', 'fog', 'tokens', 'overlays', 'hud',
  ]);
});
