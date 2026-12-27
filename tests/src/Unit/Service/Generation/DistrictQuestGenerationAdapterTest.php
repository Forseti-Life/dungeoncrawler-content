<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictQuestGenerationAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\ReceiptObjectBindingIndex;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the pure DG-034 receipt-to-quest-generation adapter.
 */
#[Group('dungeoncrawler_content')]
final class DistrictQuestGenerationAdapterTest extends UnitTestCase {

  public function testAdaptsBindingIndexToCanonicalGenerationInput(): void {
    $adapter = new DistrictQuestGenerationAdapter();
    $index = $this->index();
    $before = $index;
    $input = [
      'prompt' => 'Rescue the scout from the flooded shrine.',
      'name' => 'Flooded Shrine',
      'level_range' => '2-4',
      'tone' => 'grim mythic',
      'theme' => 'flooded ruin',
      'tags' => ['ruin', ' flood ', 'ruin', ''],
      'template_id' => 'flooded-shrine',
      'first_quest_id' => 'flooded-shrine-q1',
      'speaker_npc_id' => 'inst-a',
      'speaker_name' => 'Wolf Scout',
      'lead_location_id' => 'room-001',
      'seed' => 4242,
      'bootstrap' => TRUE,
      'room_ids' => ['room-001', 'room-002'],
      'item_ids' => ['item-inst-1'],
    ];

    $result = $adapter->adapt(7, $index, $input);

    $this->assertSame(DistrictQuestGenerationAdapter::SCHEMA_VERSION, $result['schema_version']);
    $this->assertSame('ready', $result['status']);
    $this->assertSame(7, $result['campaign_id']);
    $this->assertTrue($result['bootstrap']);
    $this->assertSame([], $result['unresolved']);
    $this->assertSame($before, $index);
    $this->assertSame($result, $adapter->adapt(7, $index, $input));

    $this->assertSame([
      'prompt' => 'Rescue the scout from the flooded shrine.',
      'name' => 'Flooded Shrine',
      'level_range' => '2-4',
      'tone' => 'grim mythic',
      'theme' => 'flooded ruin',
      'tags' => ['ruin', 'flood'],
      'entry_district_id' => 'district-abc',
      'speaker_npc_id' => 'inst-a',
      'lead_location_id' => 'room-001',
      'speaker_name' => 'Wolf Scout',
      'template_id' => 'flooded-shrine',
      'first_quest_id' => 'flooded-shrine-q1',
      'seed' => 4242,
    ], $result['request']);

    $this->assertSame('district', $result['bindings']['district']['kind']);
    $this->assertSame('district-abc', $result['bindings']['district']['id']);
    $this->assertSame('actor_placement', $result['bindings']['giver']['kind']);
    $this->assertSame('inst-a', $result['bindings']['giver']['id']);
    $this->assertSame('room_generation', $result['bindings']['location']['source']);
    $this->assertSame('room-001', $result['bindings']['location']['id']);
    foreach (['room-001', 'room-002', 'room-003'] as $room_id) {
      $this->assertArrayHasKey($room_id, $result['bindings']['rooms']);
    }
    $this->assertSame(['inst-a', 'inst-b'], array_keys($result['bindings']['actors']));
    $this->assertArrayNotHasKey('wolf', $result['bindings']['actors']);
    $this->assertSame(['item-inst-1', 'potion-heal'], array_keys($result['bindings']['items']));
    $this->assertSame(['room-001', 'room-002'], $result['bindings']['selected']['room_ids']);
    $this->assertSame(['item-inst-1'], $result['bindings']['selected']['item_ids']);

    $this->assertSame([
      'schema_version' => ReceiptObjectBindingIndex::SCHEMA_VERSION,
      'basis' => ReceiptObjectBindingIndex::BASIS,
      'receipt_id' => 'receipt-001',
      'district_id' => 'district-abc',
    ], $result['source']);
    $this->assertSame([
      'pure_adapter' => TRUE,
      'generation_invoked' => FALSE,
      'published' => FALSE,
      'database_mutated' => FALSE,
      'model_invoked' => FALSE,
    ], $result['evidence']);
  }

  public function testReportsExplicitUnresolvedGiverAndLocationWithoutInventingIds(): void {
    $adapter = new DistrictQuestGenerationAdapter();
    $index = $this->index();

    $result = $adapter->adapt(7, $index, ['prompt' => 'Find the missing courier.']);

    $this->assertSame('unresolved', $result['status']);
    $this->assertSame(['prompt' => 'Find the missing courier.', 'entry_district_id' => 'district-abc'], $result['request']);
    $this->assertArrayNotHasKey('speaker_npc_id', $result['request']);
    $this->assertArrayNotHasKey('lead_location_id', $result['request']);
    $this->assertNull($result['bindings']['giver']);
    $this->assertNull($result['bindings']['location']);
    $this->assertSame([
      [
        'field' => 'speaker_npc_id',
        'type' => 'actor',
        'id' => NULL,
        'reason' => 'binding_missing',
      ],
      [
        'field' => 'lead_location_id',
        'type' => 'room',
        'id' => NULL,
        'reason' => 'binding_missing',
      ],
    ], $result['unresolved']);
  }

  public function testRejectsUnresolvedAndAmbiguousExplicitReferences(): void {
    $adapter = new DistrictQuestGenerationAdapter();
    $index = $this->index();

    $this->assertThrows(
      static fn() => $adapter->adapt(7, $index, [
        'prompt' => 'Find the courier.',
        'speaker_npc_id' => 'missing-actor',
        'lead_location_id' => 'room-001',
      ]),
      \DomainException::class,
      'quest_generation_reference_unresolved:actor:missing-actor',
    );
    $this->assertThrows(
      static fn() => $adapter->adapt(7, $index, [
        'prompt' => 'Find the courier.',
        'speaker_npc_id' => 'wolf',
        'lead_location_id' => 'room-001',
      ]),
      \DomainException::class,
      'quest_generation_reference_unresolved:actor:wolf',
    );
    $this->assertThrows(
      static fn() => $adapter->adapt(7, $index, [
        'prompt' => 'Find the courier.',
        'speaker_npc_id' => 'inst-a',
        'lead_location_id' => 'room-999',
      ]),
      \DomainException::class,
      'quest_generation_reference_unresolved:room:room-999',
    );
    $this->assertThrows(
      static fn() => $adapter->adapt(7, $index, [
        'prompt' => 'Find the courier.',
        'speaker_npc_id' => 'inst-a',
        'lead_location_id' => 'room-001',
        'item_ids' => ['item-missing'],
      ]),
      \DomainException::class,
      'quest_generation_reference_unresolved:item:item-missing',
    );

    $this->assertThrows(
      static fn() => $adapter->adapt(7, $index, []),
      \InvalidArgumentException::class,
      'quest_generation_prompt_required',
    );
    $this->assertThrows(
      static fn() => $adapter->adapt(0, $index, ['prompt' => 'Find the courier.']),
      \InvalidArgumentException::class,
      'quest_generation_campaign_invalid',
    );
    $this->assertThrows(
      static fn() => $adapter->adapt(7, ['schema_version' => 'unknown'], ['prompt' => 'Find the courier.']),
      \InvalidArgumentException::class,
      'quest_generation_binding_index_invalid',
    );
  }

  private function assertThrows(callable $callback, string $class, string $message): void {
    try {
      $callback();
      $this->fail('Expected ' . $class . ' with message ' . $message);
    }
    catch (\Throwable $e) {
      $this->assertSame($class, $e::class);
      $this->assertSame($message, $e->getMessage());
    }
  }

  /**
   * @return array<string,mixed>
   */
  private function index(): array {
    $service = new ReceiptObjectBindingIndex();
    return $service->build([
      'receipt' => [
        'schema_version' => 'district-generation-receipt-v1',
        'receipt_id' => 'receipt-001',
        'district_id' => 'district-abc',
        'world_id' => 'Forseti',
        'level_id' => 0,
        'profile_id' => 'forest_cave',
      ],
    ], $this->sources());
  }

  /**
   * @return array<string,mixed>
   */
  private function sources(): array {
    return [
      'room_generation' => [
        'rooms' => [
          [
            'index' => 0,
            'role' => 'entry',
            'reused' => TRUE,
            'generated' => FALSE,
            'room_version' => [
              'room_id' => 'room-001',
              'room_version_id' => 'roomv-001',
              'version' => '3',
            ],
          ],
          [
            'index' => 1,
            'role' => 'loot',
            'reused' => FALSE,
            'generated' => TRUE,
            'room_version' => [
              'room_id' => 'room-002',
              'room_version_id' => 'runtime-room-002',
              'version' => '1',
            ],
          ],
        ],
      ],
      'dungeon_receipt' => [
        'mode' => 'simulated',
        'draft_id' => 'draft-001',
        'dungeon_id' => 'dungeon-plan-001',
        'room_versions' => [
          ['room_id' => 'room-003', 'version_id' => 'roomv-003', 'version' => NULL, 'role' => 'boss'],
        ],
      ],
      'actor_placements' => [
        'placements' => [
          [
            'instance_key' => 'inst-a',
            'actor_id' => 'wolf',
            'version' => '1.0',
            'level' => 1,
            'h3_index' => '89283082803ffff',
          ],
          [
            'instance_key' => 'inst-b',
            'actor_id' => 'wolf',
            'version' => '1.0',
            'level' => 1,
            'h3_index' => '8928308280bffff',
          ],
        ],
      ],
      'item_placements' => [
        'placements' => [
          [
            'schema_version' => 'room-placement-v1',
            'instance_id' => 'item-inst-1',
            'definition_ref' => ['family' => 'item', 'definition_id' => 'potion-heal', 'version' => '1'],
            'room_id' => 'room-001',
            'anchor_hex' => ['q' => 1, 'r' => 2],
            'h3_index_res14' => '89283082807ffff',
            'status' => 'planned',
          ],
        ],
      ],
    ];
  }

}
