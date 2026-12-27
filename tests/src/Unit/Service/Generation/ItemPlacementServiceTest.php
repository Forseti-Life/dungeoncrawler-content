<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\Generation\DungeonRequiredDecisionPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\ItemCandidateResolver;
use Drupal\dungeoncrawler_content\Service\Generation\ItemLootPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\ItemPlacementService;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract tests for the DG-032 item placement service.
 */
#[Group('dungeoncrawler_content')]
final class ItemPlacementServiceTest extends UnitTestCase {

  private array $cells = [];

  private array $items = [];

  public function testPlanIsDeterministicAndHonorsPolicyAndCanonicalSelections(): void {
    $service = $this->service();
    $request = $this->request();
    $plan = $service->plan($request);

    $this->assertSame(ItemPlacementService::SCHEMA_VERSION, $plan['schema_version']);
    $this->assertSame(ItemPlacementService::BASIS, $plan['basis']);
    $this->assertSame('room-a', $plan['room_id']);
    $this->assertSame('dg032-seed-a', $plan['seed']);
    $this->assertSame('sewer', $plan['profile_id']);
    $this->assertSame('boss', $plan['room_role']);
    $this->assertSame(5, $plan['party_level']);
    $this->assertSame(14, $plan['r14_resolution']);
    $this->assertSame(ItemPlacementService::COLLISION_RULES, $plan['collision_rules']);
    $this->assertFalse($plan['evidence']['model_prompt_used']);
    $this->assertFalse($plan['evidence']['mutation_performed']);
    $this->assertFalse($plan['evidence']['placement_performed']);
    $this->assertFalse($plan['evidence']['inventory_table_writes']);

    $policy = $plan['policy'];
    $count = count($plan['placements']);
    $this->assertGreaterThanOrEqual($policy['item_count']['min'], $count);
    $this->assertLessThanOrEqual($policy['item_count']['max'], $count);
    $this->assertSame($count, $plan['evidence']['policy_placement_count']);
    $this->assertSame(0, $plan['evidence']['pending_generation_count']);
    $this->assertSame([], $plan['pending_generation']);
    $this->assertSame(8, $plan['evidence']['eligible_anchor_count']);
    $this->assertCount(8, $plan['anchor_candidates']);

    $room_hexes = [];
    foreach ($this->hexes(8) as $hex) {
      $room_hexes[$hex['q'] . ':' . $hex['r']] = $hex;
    }
    $seen_ids = [];
    $seen_anchors = [];
    $seen_r14 = [];
    foreach ($plan['placements'] as $placement) {
      $this->assertSame('room-placement-v1', $placement['schema_version']);
      $this->assertSame('planned', $placement['status']);
      $this->assertSame('room-a', $placement['room_id']);
      $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $placement['instance_id']);
      $this->assertSame(['family' => 'item'], ['family' => $placement['definition_ref']['family']]);
      $this->assertSame('1.0.0', $placement['definition_ref']['version']);
      $this->assertSame([['q' => 0, 'r' => 0]], $placement['footprint']);
      $this->assertSame([], $placement['state_defaults']);
      $this->assertSame([], $placement['overrides']);
      $this->assertSame(0, $placement['elevation_ft']);
      $this->assertGreaterThanOrEqual(0, $placement['facing']);
      $this->assertLessThanOrEqual(5, $placement['facing']);

      $key = $placement['anchor_hex']['q'] . ':' . $placement['anchor_hex']['r'];
      $this->assertArrayHasKey($key, $room_hexes);
      $this->assertSame($room_hexes[$key]['h3_index_res14'], $placement['h3_index_res14']);
      $this->assertNotContains($key, $seen_anchors);
      $this->assertNotContains($placement['h3_index_res14'], $seen_r14);
      $this->assertNotContains($placement['instance_id'], $seen_ids);
      $seen_anchors[] = $key;
      $seen_r14[] = $placement['h3_index_res14'];
      $seen_ids[] = $placement['instance_id'];

      $receipt = $placement['source_receipt'];
      $this->assertSame(ItemPlacementService::POLICY_SOURCE, $receipt['source']);
      $this->assertSame($policy, $receipt['policy']);
      $selection = $receipt['selection'];
      $this->assertContains($selection['rarity'], $policy['rarity_policy']['allowed']);
      $this->assertContains($selection['item_type'], $policy['category_policy']['allowed_types']);
      $this->assertNotContains($selection['item_type'], $policy['category_policy']['excluded_types']);
      $this->assertGreaterThanOrEqual($policy['item_level']['min'], $selection['level']);
      $this->assertLessThanOrEqual($policy['item_level']['max'], $selection['level']);
      $this->assertSame($selection['rarity'], $receipt['candidate']['criteria']['rarity']);
      $this->assertSame($selection['level'], $receipt['candidate']['criteria']['level']);
      $this->assertStringStartsWith('item-', $placement['definition_ref']['definition_id']);

      $candidate = $receipt['candidate'];
      $this->assertSame(ItemCandidateResolver::STATUS_CANONICAL, $candidate['status']);
      $this->assertSame($placement['definition_ref']['definition_id'], $candidate['selected']['definition_id']);
      $this->assertSame($placement['definition_ref']['version'], $candidate['selected']['version']);
    }

    $this->assertSame($plan, $service->plan($request));

    $reversed = $request;
    $reversed['room']['hexes'] = array_reverse($reversed['room']['hexes']);
    $reversed['room']['placements'] = array_reverse($reversed['room']['placements']);
    $this->assertSame($plan, $service->plan($reversed));

    $other = $request;
    $other['seed'] = 'dg032-seed-b';
    $other_plan = $service->plan($other);
    $this->assertNotSame(
      array_column($plan['placements'], 'instance_id'),
      array_column($other_plan['placements'], 'instance_id')
    );
  }

  public function testFallbackGenerationIsExplicitAndBlocksPersistence(): void {
    $service = $this->service(items: []);
    $request = $this->request();
    $plan = $service->plan($request);

    $this->assertSame([], $plan['placements']);
    $this->assertGreaterThanOrEqual($plan['policy']['item_count']['min'], count($plan['pending_generation']));
    $this->assertSame(count($plan['pending_generation']), $plan['evidence']['pending_generation_count']);
    foreach ($plan['pending_generation'] as $pending) {
      $this->assertSame(ItemCandidateResolver::STATUS_FALLBACK_GENERATION, $pending['resolver_status']);
      $this->assertTrue($pending['fallback_generation']['required']);
      $this->assertSame(ItemCandidateResolver::FALLBACK_REASON_NO_MATCH, $pending['fallback_generation']['reason']);
      $this->assertSame('item_candidate_resolver', $pending['source_receipt']['source']);
      $this->assertSame('sewer', $pending['source_receipt']['policy']['profile_id']);
      $this->assertSame(ItemCandidateResolver::STATUS_FALLBACK_GENERATION, $pending['source_receipt']['candidate']['status']);
    }
    $this->assertFalse($plan['evidence']['inventory_table_writes']);

    $build = $this->createMock(CanonicalRoomBuildService::class);
    $build->expects($this->never())->method('placeRoomObjects');
    $with_build = $this->service($build);
    $this->expectException(\DomainException::class);
    $this->expectExceptionMessage('item_placement_pending_generation:' . count($plan['pending_generation']));
    $with_build->persist($plan, 'import', 'publish');
  }

  public function testCollisionRefusalsAreExplicitAndDoNotBecomeAnchors(): void {
    $cells = $this->cells(13);
    $hexes = [
      $this->hex(0, 0, $cells[0]),
      $this->hex(1, 0, $cells[1]),
      $this->hex(2, 0, $cells[2], 'wall'),
      $this->hex(3, 0, $cells[3]),
      $this->hex(4, 0, ''),
      $this->hex(5, 0, strtoupper($cells[5])),
      $this->hex(6, 0, H3SpatialHelper::latLngToH3Index(0.0, 0.0, 13)),
      $this->hex(7, 0, $cells[7]),
      $this->hex(8, 0, $cells[8]),
      $this->hex(9, 0, $cells[9]),
      $this->hex(10, 0, $cells[10]),
      $this->hex(11, 0, $cells[11]),
      $this->hex(12, 0, $cells[12]),
    ];
    $this->assertNotSame($cells[5], strtoupper($cells[5]));
    $room = $this->room($hexes);
    $room['entry_ports'] = [['hex' => ['q' => 0, 'r' => 0], 'edge' => 0]];
    $room['placements'] = [[
      'schema_version' => 'room-placement-v1',
      'instance_id' => '11111111-1111-4111-8111-111111111111',
      'definition_ref' => ['family' => 'object', 'definition_id' => 'barrel', 'version' => '1.0.0'],
      'room_id' => 'room-a',
      'anchor_hex' => ['q' => 3, 'r' => 0],
      'footprint' => [['q' => 0, 'r' => 0]],
      'facing' => 0,
      'elevation_ft' => 0,
    ]];

    $request = $this->request();
    $request['room'] = $room;
    $request['keep_clear'] = [['q' => 12, 'r' => 0]];
    $plan = $this->service()->plan($request);

    $refused = [];
    foreach ($plan['refused'] as $entry) {
      $refused[$entry['q']] = $entry;
    }
    $this->assertSame([
      'hex_kept_clear', 'port',
    ], [$refused[0]['reason'], $refused[0]['blocker']]);
    $this->assertSame(['hex_blocked_by_terrain', 'wall'], [$refused[2]['reason'], $refused[2]['blocker']]);
    $this->assertSame(['hex_occupied_by_placement', '11111111-1111-4111-8111-111111111111'], [$refused[3]['reason'], $refused[3]['blocker']]);
    $this->assertSame(['hex_missing_r14', ''], [$refused[4]['reason'], $refused[4]['blocker']]);
    $this->assertSame('hex_r14_invalid', $refused[5]['reason']);
    $this->assertSame('hex_r14_invalid', $refused[6]['reason']);
    $this->assertSame(5, $plan['evidence']['eligible_anchor_count']);
    $this->assertSame(['hex_kept_clear', 'caller'], [$refused[12]['reason'], $refused[12]['blocker']]);
    $this->assertSame(8, count($plan['refused']));

    $eligible = array_map(static fn(array $a): int => $a['q'], $plan['anchor_candidates']);
    sort($eligible);
    $this->assertSame([7, 8, 9, 10, 11], $eligible);
    foreach ($plan['placements'] as $placement) {
      $this->assertContains($placement['anchor_hex']['q'], [7, 8, 9, 10, 11]);
      $this->assertNotSame('11111111-1111-4111-8111-111111111111', $placement['instance_id']);
    }
  }

  public function testInsufficientAnchorsAndDuplicateR14AreRejected(): void {
    $cells = $this->cells(2);
    $request = $this->request();
    $request['room'] = $this->room([$this->hex(0, 0, $cells[0])]);
    try {
      $this->service()->plan($request);
      $this->fail('Expected insufficient anchors to throw.');
    }
    catch (\DomainException $e) {
      $this->assertSame('item_placement_insufficient_anchors', $e->getMessage());
    }

    $request['room'] = $this->room([
      $this->hex(0, 0, $cells[0]),
      $this->hex(1, 0, $cells[0]),
    ]);
    try {
      $this->service()->plan($request);
      $this->fail('Expected duplicate R14 to throw.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('item_placement_duplicate_r14:' . $cells[0], $e->getMessage());
    }
  }

  public function testInvalidRequestInputsAreRejected(): void {
    $cases = [
      'item_placement_seed_invalid' => static function (array $request): array {
        $request['seed'] = ' ';
        return $request;
      },
      'item_placement_room_required' => static function (array $request): array {
        unset($request['room']);
        return $request;
      },
      'item_placement_room_id_invalid' => static function (array $request): array {
        $request['room']['room_id'] = 'Room A';
        return $request;
      },
      'item_placement_room_hex_duplicate:0:0' => static function (array $request): array {
        $request['room']['hexes'][] = $request['room']['hexes'][0];
        return $request;
      },
    ];
    foreach ($cases as $expected => $mutate) {
      try {
        $this->service()->plan($mutate($this->request()));
        $this->fail('Expected ' . $expected);
      }
      catch (\InvalidArgumentException $e) {
        $this->assertSame($expected, $e->getMessage());
      }
    }
  }

  public function testStorylineOverlayClaimsExplicitAnchorAndReportsErrors(): void {
    $cells = $this->cells(8);
    $overlay = [
      'item_id' => 'story-item-1',
      'definition_ref' => ['family' => 'item', 'definition_id' => 'item-story-key', 'version' => '1.0.0'],
      'anchor_hex' => ['q' => 0, 'r' => 0],
      'storyline_location_h3' => $cells[0],
      'facing' => 2,
      'elevation_ft' => -5,
    ];
    $request = $this->request();
    $request['storyline_overlay'] = [$overlay];
    $plan = $this->service()->plan($request);

    $first = $plan['placements'][0];
    $this->assertSame('item-story-key', $first['definition_ref']['definition_id']);
    $this->assertSame(['q' => 0, 'r' => 0], $first['anchor_hex']);
    $this->assertSame($cells[0], $first['h3_index_res14']);
    $this->assertSame(2, $first['facing']);
    $this->assertSame(-5, $first['elevation_ft']);
    $this->assertSame(ItemPlacementService::OVERLAY_SOURCE, $first['source_receipt']['source']);
    $this->assertSame('story-item-1', $first['source_receipt']['item_id']);
    $this->assertSame($cells[0], $first['source_receipt']['storyline_location_h3']);
    $this->assertSame($cells[0], $first['source_receipt']['room_anchor_r14']);
    $this->assertSame(1, $plan['evidence']['overlay_placement_count']);
    for ($i = 1; $i < count($plan['placements']); $i++) {
      $this->assertNotSame('0:0', $plan['placements'][$i]['anchor_hex']['q'] . ':' . $plan['placements'][$i]['anchor_hex']['r']);
    }

    $errors = [
      'item_placement_storyline_location_mismatch:story-item-1' => static function (array $overlay) use ($cells): array {
        $overlay['storyline_location_h3'] = $cells[1];
        return $overlay;
      },
      'item_placement_storyline_anchor_refused:story-item-1:hex_not_in_room' => static function (array $overlay): array {
        $overlay['anchor_hex'] = ['q' => 99, 'r' => 0];
        return $overlay;
      },
      'item_placement_storyline_anchor_refused:story-item-1:hex_kept_clear:port' => static function (array $overlay): array {
        unset($overlay['storyline_location_h3']);
        $overlay['anchor_hex'] = ['q' => 4, 'r' => 0];
        return $overlay;
      },
    ];
    foreach ($errors as $expected => $mutate) {
      $bad = $this->request();
      if (str_contains($expected, 'hex_kept_clear')) {
        $bad['room']['exit_ports'] = [['hex' => ['q' => 4, 'r' => 0], 'edge' => 3]];
      }
      $bad['storyline_overlay'] = [$mutate($overlay)];
      try {
        $this->service()->plan($bad);
        $this->fail('Expected ' . $expected);
      }
      catch (\DomainException $e) {
        $this->assertSame($expected, $e->getMessage());
      }
    }

    $duplicate = $this->request();
    $duplicate['storyline_overlay'] = [$overlay, $overlay];
    try {
      $this->service()->plan($duplicate);
      $this->fail('Expected duplicate storyline item.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('item_placement_storyline_item_duplicate:story-item-1', $e->getMessage());
    }
  }

  public function testPersistenceDelegatesToCanonicalRoomBuildAndNeverWritesInventory(): void {
    $request = $this->request();
    $no_authority = $this->service();
    $plan = $no_authority->plan($request);
    $this->assertNotEmpty($plan['placements']);

    try {
      $no_authority->persist($plan, 'DG-032 import', 'Publish item placements.');
      $this->fail('Expected persistence to be unavailable.');
    }
    catch (\DomainException $e) {
      $this->assertSame('item_placement_persistence_unavailable', $e->getMessage());
    }

    $expected = [];
    foreach ($plan['placements'] as $placement) {
      $expected[] = [
        'definition_ref' => $placement['definition_ref'],
        'anchor_hex' => $placement['anchor_hex'],
        'facing' => $placement['facing'],
        'elevation_ft' => 0,
        'instance_id' => $placement['instance_id'],
      ];
    }
    $build = $this->createMock(CanonicalRoomBuildService::class);
    $build->expects($this->once())
      ->method('placeRoomObjects')
      ->with('room-a', $expected, 'DG-032 import', 'Publish item placements.')
      ->willReturn([
        'room_id' => 'room-a',
        'from_version' => '1.0.0',
        'version' => '1.1.0',
        'version_id' => 'ver-2',
        'placed' => count($expected),
      ]);
    $service = $this->service($build);
    $receipt = $service->persist($plan, 'DG-032 import', 'Publish item placements.');

    $this->assertSame(ItemPlacementService::PERSISTENCE_SCHEMA_VERSION, $receipt['schema_version']);
    $this->assertSame(ItemPlacementService::BASIS, $receipt['basis']);
    $this->assertSame('room-a', $receipt['room_id']);
    $this->assertSame('DG-032 import', $receipt['operation']);
    $this->assertSame('Publish item placements.', $receipt['publication_note']);
    $this->assertSame(ItemPlacementService::SCHEMA_VERSION, $receipt['plan']['schema_version']);
    $this->assertSame($plan['seed'], $receipt['plan']['seed']);
    $this->assertSame(hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR)), $receipt['plan']['checksum']);
    $this->assertCount(count($expected), $receipt['placements']);
    foreach ($receipt['placements'] as $index => $row) {
      $this->assertSame($plan['placements'][$index]['instance_id'], $row['instance_id']);
      $this->assertSame($plan['placements'][$index]['definition_ref'], $row['definition_ref']);
      $this->assertSame($plan['placements'][$index]['anchor_hex'], $row['anchor_hex']);
      $this->assertSame($plan['placements'][$index]['h3_index_res14'], $row['h3_index_res14']);
      $this->assertSame($plan['placements'][$index]['source_receipt'], $row['source_receipt']);
    }
    $this->assertSame([
      'room_id' => 'room-a',
      'from_version' => '1.0.0',
      'version' => '1.1.0',
      'version_id' => 'ver-2',
      'placed' => count($expected),
    ], $receipt['room_version']);
    $this->assertFalse($receipt['evidence']['model_prompt_used']);
    $this->assertTrue($receipt['evidence']['mutation_performed']);
    $this->assertTrue($receipt['evidence']['placement_performed']);
    $this->assertFalse($receipt['evidence']['inventory_table_writes']);
    $this->assertSame('canonical_room_projection_service', $receipt['evidence']['inventory_write_authority']);

    $empty = $plan;
    $empty['placements'] = [];
    $empty['pending_generation'] = [];
    $empty['room_id'] = 'room-empty';
    try {
      $service->persist($empty, 'op', 'note');
      $this->fail('Expected empty plan rejection.');
    }
    catch (\DomainException $e) {
      $this->assertSame('item_placement_plan_empty:room-empty', $e->getMessage());
    }
    try {
      $service->persist($plan, ' ', 'note');
      $this->fail('Expected operation rejection.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('item_placement_operation_invalid', $e->getMessage());
    }
    try {
      $service->persist($plan, 'op', ' ');
      $this->fail('Expected publication note rejection.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('item_placement_publication_note_invalid', $e->getMessage());
    }
  }

  private function service(?CanonicalRoomBuildService $build = NULL, ?array $items = NULL): ItemPlacementService {
    $items ??= $this->items();
    $definitions = $this->createMock(CanonicalDefinitionService::class);
    $definitions->method('publishedDefinitions')
      ->willReturnCallback(static function (string $family, array $criteria) use ($items): array {
        return $family === 'item' ? $items : [];
      });
    return new ItemPlacementService(new ItemLootPolicy(), new ItemCandidateResolver($definitions), $build);
  }

  private function request(): array {
    $decision = (new DungeonRequiredDecisionPolicy())->decide([
      'profile_id' => 'sewer',
      'story_demand' => ['decision' => 'required'],
    ]);
    return [
      'profile_id' => 'sewer',
      'decision_receipt' => $decision,
      'room_role' => 'boss',
      'party_level' => 5,
      'seed' => 'dg032-seed-a',
      'room' => $this->room($this->hexes(8)),
    ];
  }

  private function room(array $hexes): array {
    return [
      'room_id' => 'room-a',
      'hexes' => $hexes,
      'placements' => [],
      'entry_ports' => [],
      'exit_ports' => [],
    ];
  }

  private function hexes(int $count): array {
    $cells = $this->cells($count);
    $hexes = [];
    for ($i = 0; $i < $count; $i++) {
      $hexes[] = $this->hex($i, 0, $cells[$i]);
    }
    return $hexes;
  }

  private function hex(int $q, int $r, string $r14, string $terrain = 'floor'): array {
    return [
      'q' => $q,
      'r' => $r,
      'terrain_type' => $terrain,
      'elevation_ft' => 0,
      'h3_index_res14' => $r14,
    ];
  }

  private function cells(int $count): array {
    if ($this->cells === []) {
      $this->cells = H3SpatialHelper::h3GridDisk(
        H3SpatialHelper::latLngToH3Index(0.0, 0.0, 14),
        3
      );
    }
    $this->assertGreaterThanOrEqual($count, count($this->cells));
    return array_slice($this->cells, 0, $count);
  }

  private function items(): array {
    if ($this->items !== []) {
      return $this->items;
    }
    $items = [];
    foreach (['common', 'uncommon', 'rare', 'epic', 'legendary'] as $rarity) {
      for ($level = 3; $level <= 7; $level++) {
        $id = $rarity === 'rare' && $level === 5 ? 'item-canonical-me' : 'item-' . $rarity . '-' . $level;
        $items[] = [
          'family' => 'item',
          'definition_id' => $id,
          'version' => '1.0.0',
          'label' => 'DG-032 ' . $id,
          'level' => $level,
          'rarity' => $rarity,
          'tags' => ['sewer', 'healing'],
          'payload' => [
            'item_id' => $id,
            'name' => 'DG-032 ' . $id,
            'item_type' => 'held_item',
            'level' => $level,
            'rarity' => $rarity,
            'traits' => ['sewer', 'healing'],
            'schema_version' => '1.0.0',
          ],
        ];
      }
    }
    $this->items = $items;
    return $this->items;
  }

}
