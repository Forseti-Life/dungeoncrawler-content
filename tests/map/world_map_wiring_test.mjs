/**
 * Wiring tests for the world map surface through shared map services.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
  buildStorylinesByDistrict,
  buildWorldSurfaceMountSettings,
} from '../../js/district-world-map.js';
import { MapController } from '../../js/v2/map/MapController.js?v=20261225-world-map-v2-1';
import { WorldSurfaceAdapter } from '../../js/v2/map/WorldSurfaceAdapter.js';

const H3_A = '8928308280fffff';
const H3_B = '8928308280ffff0';
const H3_C = '8928308280fffe1';
const H3_D = '8928308280fffe2';

function cell(h3, latitude, longitude) {
  return {
    h3_cell: h3,
    center: { latitude, longitude },
    boundary: [
      { latitude_radians: latitude * Math.PI / 180, longitude_radians: longitude * Math.PI / 180 },
      { latitude_radians: latitude * Math.PI / 180 + 0.001, longitude_radians: longitude * Math.PI / 180 + 0.001 },
    ],
  };
}

function renderInputs() {
  const geometry = [cell(H3_A, 10, 20), cell(H3_B, 11, 21)];
  const exploreGeometry = [cell(H3_B, 11, 21), cell(H3_C, 12, 22)];
  const storylinesByDistrict = buildStorylinesByDistrict([
    { draft_id: 'story-one', title: 'Story One', district_ids: ['district-alpha', 'district-beta'] },
    { draft_id: 'story-two', title: 'Story Two', district_ids: ['district-alpha'] },
  ]);
  const districtGroups = [
    { h3_cell: H3_A, district_h3_cell: H3_B, dungeon_id: 'district-alpha', name: 'Alpha', map_context_id: 'absalom', world_id: 'Forseti', level_id: 0 },
    { h3_cell: H3_D, district_h3_cell: H3_D, dungeon_id: 'district-missing', name: 'Missing', map_context_id: 'absalom', world_id: 'Forseti', level_id: 0 },
  ];
  return { geometry, exploreGeometry, storylinesByDistrict, districtGroups };
}

test('builds world mount settings from geometry, districts, and storylines', () => {
  const settings = buildWorldSurfaceMountSettings({
    ...renderInputs(),
    worldId: ' Forseti ',
    campaignId: 7,
    viewportWidth: 1024,
    viewportHeight: 768,
  });

  assert.equal(settings.contextId, 'Forseti');
  assert.equal(settings.campaignId, 7);
  assert.equal(settings.viewportWidth, 1024);
  assert.equal(settings.viewportHeight, 768);
  assert.equal(settings.world.world_id, 'Forseti');
  assert.equal(settings.world.campaign_id, 7);

  const features = settings.world.resolutions['14'].features;
  assert.deepEqual(features.map((feature) => feature.properties.h3_index), [H3_A, H3_B, H3_C]);
  assert.deepEqual(features[0].properties.center, { latitude: 10, longitude: 20 });
  assert.equal(features[0].properties.count, 2);
  assert.equal(features[1].properties.count, 0);
  assert.equal(features[2].properties.count, 0);

  assert.deepEqual(settings.world.districts, [
    { dungeon_id: 'district-alpha', name: 'Alpha', latitude: 11, longitude: 21 },
  ]);
});

test('omits non-positive viewport sizes and defaults world context', () => {
  const settings = buildWorldSurfaceMountSettings({
    geometry: [cell(H3_A, 10, 20)],
    worldId: '   ',
    campaignId: -5,
    viewportWidth: 0,
    viewportHeight: Number.NaN,
  });

  assert.equal(settings.contextId, 'world');
  assert.equal(settings.campaignId, 0);
  assert.equal('viewportWidth' in settings, false);
  assert.equal('viewportHeight' in settings, false);
  assert.deepEqual(settings.world.districts, []);
});

test('omits density and district markers for cells without finite centers', () => {
  const inputs = renderInputs();
  const settings = buildWorldSurfaceMountSettings({
    ...inputs,
    geometry: [{ h3_cell: H3_A }, ...inputs.geometry.filter((cell) => cell.h3_cell !== H3_A)],
    worldId: 'Forseti',
  });

  const features = settings.world.resolutions['14'].features;
  assert.equal(features[0].properties.h3_index, H3_A);
  assert.equal(features[0].properties.count, 0);
  assert.equal('center' in features[0].properties, false);
  assert.deepEqual(settings.world.districts.map((district) => district.dungeon_id), ['district-alpha']);
});

test('mount settings initialize a world MapController scene', async () => {
  const settings = buildWorldSurfaceMountSettings({
    ...renderInputs(),
    worldId: 'Forseti',
    viewportWidth: 800,
    viewportHeight: 600,
  });
  const controller = new MapController(new WorldSurfaceAdapter(), {
    getViewportSize: () => ({ width: 800, height: 600 }),
  });
  const host = { getBoundingClientRect: () => ({ width: 800, height: 600 }) };

  await controller.init(host, { ...settings, revision: 3 });

  assert.equal(controller.state, 'initialized');
  const scene = controller.getScene();
  assert.equal(scene.sceneId, 'world:Forseti');
  assert.equal(scene.revision, 3);
  assert.deepEqual(scene.placements.map((placement) => placement.placement_id).sort(), [
    `marker:density:${H3_A}`,
    'marker:district:district-alpha',
  ].sort());
  await controller.dispose();
  assert.equal(controller.state, 'disposed');
});

test('world map render wires the shared controller without removing pure helpers', () => {
  const source = readFileSync(new URL('../../js/district-world-map.js', import.meta.url), 'utf8');
  assert.match(source, /import \{ MapController \} from '\.\/v2\/map\/MapController\.js\?v=20261225-world-map-v2-1';/);
  assert.match(source, /import \{ WorldSurfaceAdapter \} from '\.\/v2\/map\/WorldSurfaceAdapter\.js\?v=20261225-world-map-v2-1';/);
  assert.match(source, /export function buildWorldSurfaceMountSettings\(/);
  assert.match(source, /syncWorldScene\(state, container, worldSettings\);/);
  assert.match(source, /const worldSettings = buildWorldSurfaceMountSettings\(\{/);
  assert.match(source, /worldId,\s+campaignId,/);
  assert.match(source, /const controller = new MapController\(new WorldSurfaceAdapter\(\)\);/);
  assert.match(source, /controller\.init\(state\.host, \{/);
  assert.match(source, /disposeWorldController\(controller, '\[district-world-map\] map scene dispose failed'\);/);
  assert.match(source, /export function destroyDistrictMap\(container\) \{[\s\S]*disposeWorldController\(controller,/);
});

test('world-management passes the world identity with a versioned import and library bumps', () => {
  const worldManagement = readFileSync(new URL('../../js/world-management.js', import.meta.url), 'utf8');
  assert.match(worldManagement, /from '\.\/district-world-map\.js\?v=20261225-world-map-v2-1';/);
  assert.match(worldManagement, /worldId: find\('id'\)\.value\.trim\(\) \|\| contextInput\.value\.trim\(\),/);
  const libraries = readFileSync(new URL('../../dungeoncrawler_content.libraries.yml', import.meta.url), 'utf8');
  assert.match(libraries, /district-world-map:\n {2}version: 20261225-world-map-v2-1/);
  assert.match(libraries, /world-management:\n {2}version: 20261225-world-map-v2-1/);
});
