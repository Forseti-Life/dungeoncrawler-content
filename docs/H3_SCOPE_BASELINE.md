# H3 scope: original offline baseline

Observed: 2026-12-03, PHP 8.3.36. P1.3 evidence for
[the delivery plan](H3_RESOLUTION_SCOPE_IMPLEMENTATION_PLAN.md).

## What this measures

Five original, synthetic visual-projector inputs exercise the existing
`MapVisualStateProjector`. These are not canonical publication-schema
fixtures, complete API responses or production campaigns. They contain no
third-party content. UUIDs are explicit, actors have neutral teams, and
H3 cells come from the original seed `h3-baseline` at resolution 14.

Each recipe uses one warm-up and 20 measured projections. Timings use
`hrtime`, nearest-rank p50/p95, and exclude fixture/H3 construction, JSON
encoding, Drupal, database/network, browser and texture/GPU work. JSON sizes
are uncompressed UTF-8 bytes with unescaped slashes and Unicode. Timing is
shared-host evidence, not a budget or production performance claim.

## Recipes and observations

- **small-room:** one 4x4 room, 2 props, 1 actor. Input 2,820 bytes; visual
  6,983 bytes; 16 cells; projection p50 0.0871 ms, p95 0.1038 ms.
- **repeated-rooms:** two 4x4 room instances, each with 2 props and 1 actor.
  The second instance is translated 20q using the existing transform core.
  Input 5,529 bytes; visual 13,073 bytes; 32 cells, 4 props, 2 actors;
  projection p50 0.1008 ms, p95 0.1350 ms.
- **multi-cell-building:** one 12x12 room, 1 prop, 1 actor, plus a 3x2
  obstacle footprint anchored at (4,4), rotation step 1. Input 16,808 bytes;
  visual 33,936 bytes; 144 cells, 6 flagged building cells; projection
  p50 0.5215 ms, p95 0.5870 ms.
- **dense-district:** one 48x48 room, 256 props, 96 actors. Input 333,616
  bytes; visual 726,784 bytes; 2,304 cells; projection p50 6.3573 ms,
  p95 10.6600 ms. This is a dense input, not a model of world geography.
- **mixed-effects:** one 8x8 room, 4 props, 4 actors, 3 room environmental
  entries and 2 embedded effects per actor. Input 10,568 bytes; visual
  22,560 bytes; 64 cells, 8 embedded actor effect entries retained;
  projection p50 0.1537 ms, p95 0.1679 ms.

The mixed-effects visual room shape contains zero serialized room
environmental entries. This identifies a projection/representation boundary
for P4.1; it does not prove environmental effects are unimplemented elsewhere.
No effect is executed by these fixtures. Props, occupants, footprint cells
and effects are separate counts, not additive totals of unique map objects.

## Identity and reproduction

Run from the module root, using the existing PHP FFI/libh3 configuration.
The following extracts only this document's PHP example and runs it from
standard input. It requires pure classes only, does not bootstrap Drupal,
and does not access the database or network or write persistent state.

```bash
awk '/^```php$/{emit=1;next} emit && /^```$/{emit=0;next} emit' \
  docs/H3_SCOPE_BASELINE.md | php
```

Changing the observed source or fixture representation can change hashes.
Report the new source fingerprint rather than rewriting the old observation.
Compare counts, sizes and hashes across reruns, not exact noisy timings.

SHA256 values, fixture then visual, in recipe order:

```text
small-room
f8fa6de15e267f89d0f1f9e4442899a67700860300dc7ec666420555d4f8d50e
e2013a479cfd70a080933cb85aac8c1fefbef6c124d3a6ea2b7b9368490382e5
repeated-rooms
6751bcbc5c96ef03e0ba527d9b38584bafec5e61d4daabcbbe4a51426aedcd40
672d86a67ec8b7223bf7aa748d10a3b67d2a43e7e86ddb4e62bf944b35d44ad6
multi-cell-building
88314611863c2b5819c375462b502cd1912b517430d8bf1f5f102b603ef82c51
494b01139edab4d6324fe89e208c685f4ecb06d2b379eb3e1e6054a17a141113
dense-district
0bef04bf7dd70b13cf991cee226335cc158f978d147760fa49bf03b9ead1d168
4b43d738d48a0dadc2a1b383ba3e2f3fee7dfd4d45a7bc602ddfd431927e75eb
mixed-effects
45aa41b64c282eb017a9b1775315aab68543c8e0da3b7bee9680a901fb1c0b9e
45e8070309fbcf216c25eb1aaad9a6f72c2cde9a584db0b9b97e36f6abd2b81f
```

Observed source SHA256 values:

```text
src/Service/MapVisualStateProjector.php
994a6a53824b90cf65fab0b811c7665bd996496899ee0584e81ac33eacfa9ed5
src/Geometry/PlacementRules.php
f734e8927ddb60924dfb61c293ae2b17597e73c04c65d31e169d5041d3b900b7
src/Geometry/RoomPlacementTransformer.php
40c4460e96912293b1027b7bc97e6df3e51c5247e25bacd7a00578ebc5c77b83
src/Support/H3SpatialHelper.php
823f13adc05cde0a207495c99ddc1a508e21e9d8e177cd417fe601d6fe307e0e
```

### Executable fixture recipe

This documentation example invokes existing transform, H3 and projection
logic; it is not a second placement implementation or a product entry point.

```php
<?php
declare(strict_types=1);

$root = getcwd();
require $root . '/src/Geometry/RoomPlacementTransformer.php';
require $root . '/src/Geometry/PlacementRules.php';
require $root . '/src/Support/H3SpatialHelper.php';
require $root . '/src/Service/MapVisualStateProjector.php';

use Drupal\dungeoncrawler_content\Geometry\RoomPlacementTransformer;
use Drupal\dungeoncrawler_content\Service\MapVisualStateProjector;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;

function baselineUuid(int $n): string {
  return sprintf('00000000-0000-4000-8000-%012d', $n);
}

function baselineFixture(array $recipe): array {
  $rooms = [];
  $entities = [];
  for ($roomIndex = 0; $roomIndex < $recipe['rooms']; $roomIndex++) {
    $roomId = 'baseline-room-' . $roomIndex;
    $hexes = [];
    for ($q = 0; $q < $recipe['width']; $q++) {
      for ($r = 0; $r < $recipe['height']; $r++) {
        $level = RoomPlacementTransformer::toLevel(
          ['q' => $q, 'r' => $r],
          ['origin' => ['q' => $roomIndex * 20, 'r' => 0], 'rotation_steps' => 0]
        );
        $latLng = H3SpatialHelper::projectAxialHexToLatLng('h3-baseline', $level['q'], $level['r']);
        $hexes[] = [
          'q' => $level['q'], 'r' => $level['r'],
          'terrain_type' => 'stone_floor', 'elevation_ft' => 0,
          'h3_index_res14' => H3SpatialHelper::latLngToH3Index($latLng['latitude'], $latLng['longitude'], 14),
          'objects' => [],
        ];
      }
    }
    for ($i = 0; $i < $recipe['props_per_room']; $i++) {
      $offset = intdiv($i * count($hexes), $recipe['props_per_room']);
      $hexes[$offset]['objects'][] = [
        'object_id' => 'baseline-prop',
        'object_instance_id' => baselineUuid(10000 + $roomIndex * 1000 + $i),
        'label' => 'Original baseline prop', 'category' => 'prop',
        'passable' => true, 'blocks_movement' => false,
      ];
    }
    $room = [
      'room_id' => $roomId, 'source_room_id' => 'baseline-template',
      'name' => 'Original baseline room', 'hexes' => $hexes,
      'lighting' => ['level' => 'bright_light', 'light_sources' => []],
      'gameplay_state' => ['explored' => true], 'environmental_effects' => [],
    ];
    if ($recipe['building']) {
      $footprint = [];
      for ($q = 0; $q < 3; $q++) {
        for ($r = 0; $r < 2; $r++) {
          $footprint[] = ['q' => $q, 'r' => $r];
        }
      }
      $room['obstacles'] = [[
        'instance_id' => baselineUuid(50000 + $roomIndex),
        'position' => ['q' => 4, 'r' => 4], 'orientation' => 1,
        'footprint' => $footprint,
        'definition_snapshot' => ['payload' => [
          'movable' => false, 'movement' => ['blocks_movement' => true],
        ]],
      ]];
    }
    if ($recipe['mixed_effects']) {
      for ($i = 0; $i < 3; $i++) {
        $room['environmental_effects'][] = [
          'instance_id' => baselineUuid(60000 + $i),
          'name' => 'Original baseline environment',
          'scope' => 'room', 'target_id' => $roomId,
        ];
      }
    }
    $rooms[$roomId] = $room;
    for ($i = 0; $i < $recipe['actors_per_room']; $i++) {
      $hex = $hexes[intdiv($i * count($hexes), $recipe['actors_per_room'])];
      $effects = [];
      if ($recipe['mixed_effects']) {
        for ($e = 0; $e < 2; $e++) {
          $effects[] = [
            'instance_id' => baselineUuid(70000 + $i * 10 + $e),
            'definition_id' => 'baseline-effect',
          ];
        }
      }
      $entities[] = [
        'entity_instance_id' => baselineUuid(1000 + $roomIndex * 100 + $i),
        'entity_type' => 'npc',
        'entity_ref' => ['content_id' => 'baseline-actor', 'content_type' => 'npc'],
        'placement' => [
          'room_id' => $roomId,
          'hex' => ['q' => $hex['q'], 'r' => $hex['r']],
          'h3_index_res14' => $hex['h3_index_res14'],
        ],
        'state' => [
          'active' => true, 'hidden' => false, 'effects' => $effects,
          'metadata' => ['name' => 'Original baseline actor', 'team' => 'neutral'],
        ],
      ];
    }
  }
  return [
    'map_id' => 'baseline-map', 'level_id' => 'baseline-level',
    'active_room_id' => 'baseline-room-0', 'rooms' => $rooms,
    'entities' => $entities, 'connections' => [],
  ];
}

$recipes = [
  'small-room' => [1, 4, 4, 2, 1, false, false],
  'repeated-rooms' => [2, 4, 4, 2, 1, false, false],
  'multi-cell-building' => [1, 12, 12, 1, 1, true, false],
  'dense-district' => [1, 48, 48, 256, 96, false, false],
  'mixed-effects' => [1, 8, 8, 4, 4, false, true],
];
$keys = ['rooms', 'width', 'height', 'props_per_room', 'actors_per_room', 'building', 'mixed_effects'];
$projector = new MapVisualStateProjector();
$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
$results = [];
foreach ($recipes as $name => $values) {
  $recipe = array_combine($keys, $values);
  $fixture = baselineFixture($recipe);
  $inputJson = json_encode($fixture, $flags);
  $samples = [];
  $expectedHash = null;
  for ($iteration = 0; $iteration < 21; $iteration++) {
    $start = hrtime(true);
    $output = $projector->project($fixture);
    $duration = (hrtime(true) - $start) / 1000000;
    $outputJson = json_encode($output, $flags);
    $hash = hash('sha256', $outputJson);
    if ($expectedHash !== null && $hash !== $expectedHash) {
      throw new RuntimeException('Nondeterministic projection: ' . $name);
    }
    $expectedHash = $hash;
    if ($iteration > 0) {
      $samples[] = $duration;
    }
  }
  sort($samples);
  $outputHexes = 0;
  $outputProps = 0;
  $buildingCells = 0;
  $roomEnvironment = 0;
  foreach ($output['topology']['rooms'] as $room) {
    $outputHexes += count($room['hexes']);
    $roomEnvironment += count($room['environmental_effects'] ?? []);
    foreach ($room['hexes'] as $hex) {
      $outputProps += count($hex['objects']);
      $buildingCells += (int) $hex['building_footprint'];
    }
  }
  $occupants = array_merge($output['occupants']['party'], $output['occupants']['entities']);
  $retainedEffects = array_sum(array_map(
    static fn (array $occupant): int => count($occupant['state']['effects']), $occupants
  ));
  if ($outputHexes !== $recipe['rooms'] * $recipe['width'] * $recipe['height']
    || $outputProps !== $recipe['rooms'] * $recipe['props_per_room']
    || count($occupants) !== $recipe['rooms'] * $recipe['actors_per_room']
    || $buildingCells !== ($recipe['building'] ? 6 : 0)) {
    throw new RuntimeException('Projection count mismatch: ' . $name);
  }
  $results[$name] = [
    'fixture_sha256' => hash('sha256', $inputJson), 'visual_sha256' => $expectedHash,
    'input_json_bytes' => strlen($inputJson), 'visual_json_bytes' => strlen($outputJson),
    'hexes' => $outputHexes, 'authored_prop_instances' => $outputProps,
    'occupants' => count($occupants), 'building_footprint_cells' => $buildingCells,
    'serialized_room_environment_entries' => $roomEnvironment,
    'embedded_occupant_effect_entries' => $retainedEffects,
    'projection_ms_p50' => round($samples[9], 4),
    'projection_ms_p95' => round($samples[18], 4),
  ];
}
$sources = [];
foreach ([
  'src/Service/MapVisualStateProjector.php', 'src/Geometry/PlacementRules.php',
  'src/Geometry/RoomPlacementTransformer.php', 'src/Support/H3SpatialHelper.php',
] as $path) {
  $sources[$path] = hash_file('sha256', $root . '/' . $path);
}
echo json_encode([
  'php_version' => PHP_VERSION, 'source_sha256' => $sources, 'results' => $results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
```

## Client resource and end-to-end latency protocol

P1.3 defines this protocol; it does not claim browser measurements were run.
P5.1/P6.1 must bind it to the accepted scope protocol and choose numeric
budgets before dense-scope implementation acceptance.

1. Use an isolated authorized campaign seeded with original fixtures. Fix
   browser/version, viewport, hardware, viewer permissions and asset set;
   record source and placement/policy revisions. Obtain a server snapshot
   without permitting uncontrolled production hydration.
2. Record cold and warm runs separately. Measure actor movement and resolution
   switching at each supported preset, then repeat a fixed 100-step
   movement/switch cycle. Include delayed/out-of-order requests, teleport,
   instance/floor transfer, hidden objects and permission revocation.
3. Measure request bytes (wire and decoded), server duration, parse/project/
   reconcile duration, first accepted frame and first actionable frame.
   Correlate request generation/snapshot IDs; superseded responses must not
   count as successes. Record completeness and explicit budget rejection.
4. Count retained scopes, entities, geometry, textures, image requests,
   listeners, timers, subscriptions and in-flight work before/after each
   cycle. Capture JS heap after comparable idle/GC conditions where available;
   distinguish heap from texture/GPU estimates and renderer resource counts.
   Do not use a heap proxy as proof shared GPU assets were freed.
5. Demonstrate a retention plateau under the specified cache limit, disposal
   on shell destruction, no resurrection from stale image/network completion
   and safe shared-asset references. Verify off-screen persistence/simulation
   still exists and reveal no private counts or remembered live positions.
6. Publish raw sample counts, p50/p95, peak/steady resource counts and source/
   fixture identities. Agree numeric payload, latency, radius and retention
   budgets using these results. A synthetic projector timing cannot set
   whole-client budgets by itself.
