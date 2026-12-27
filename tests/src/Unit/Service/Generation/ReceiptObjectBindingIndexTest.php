<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\ReceiptObjectBindingIndex;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the pure DG-033 receipt-to-object binding index.
 */
#[Group('dungeoncrawler_content')]
final class ReceiptObjectBindingIndexTest extends UnitTestCase {

  private const ANCHOR_H14 = '8928308280fffff';
  private const ROOM_ARTIFACT = 'room-art-001';

  public function testBuildsAndResolvesAllBindingTypesDeterministically(): void {
    $service = new ReceiptObjectBindingIndex();
    $receipt = $this->receipt();
    $sources = $this->sources();
    $before = $receipt;

    $index = $service->build($receipt, $sources);

    $this->assertSame(ReceiptObjectBindingIndex::SCHEMA_VERSION, $index['schema_version']);
    $this->assertSame(ReceiptObjectBindingIndex::BASIS, $index['basis']);
    $this->assertSame('receipt-001', $index['receipt_id']);
    $this->assertSame('district-abc', $index['district_id']);
    $this->assertSame([
      'pure_binding_index' => TRUE,
      'database_mutated' => FALSE,
      'published' => FALSE,
      'model_invoked' => FALSE,
    ], $index['evidence']);
    $this->assertSame($before, $receipt);

    $district = $service->resolve($index, 'district', 'district-abc');
    $this->assertSame('district', $district['kind']);
    $this->assertSame('district_generation_receipt', $district['source']);
    $this->assertSame('Forseti', $district['details']['world_id']);
    $this->assertSame(0, $district['details']['level_id']);

    $dungeon = $service->resolve($index, 'dungeon', 'dungeon-001');
    $this->assertSame('dungeon_artifact', $dungeon['kind']);
    $this->assertSame('canonical_dungeon', $dungeon['details']['artifact_type']);
    $this->assertSame('dungeon', $service->resolve($index, 'dungeon', 'dungeon-plan-001')['kind']);
    $this->assertSame('dungeon_draft', $service->resolve($index, 'dungeon', 'draft-001')['kind']);

    $room = $service->resolve($index, 'room', 'room-001');
    $this->assertSame('room', $room['kind']);
    $this->assertSame('room_generation', $room['source']);
    $this->assertSame('roomv-001', $room['details']['version_id']);
    $this->assertSame('entry', $room['details']['role']);
    $this->assertSame(0, $room['details']['index']);
    $this->assertTrue($room['details']['reused']);
    $this->assertFalse($room['details']['generated']);

    $room_version = $service->resolve($index, 'room', 'roomv-001');
    $this->assertSame('room_version', $room_version['kind']);
    $this->assertSame('room-001', $room_version['details']['room_id']);

    $room_artifact = $service->resolve($index, 'room', self::ROOM_ARTIFACT);
    $this->assertSame('room_artifact', $room_artifact['kind']);
    $this->assertSame('child_artifact', $room_artifact['source']);

    $dungeon_room = $service->resolve($index, 'room', 'room-003');
    $this->assertSame('dungeon_receipt', $dungeon_room['source']);
    $this->assertSame('roomv-003', $dungeon_room['details']['version_id']);
    $this->assertSame('boss', $dungeon_room['details']['role']);

    $actor = $service->resolve($index, 'actor', 'inst-a');
    $this->assertSame('actor_placement', $actor['kind']);
    $this->assertSame('wolf', $actor['details']['actor_id']);
    $this->assertSame('89283082803ffff', $actor['details']['h3_index']);
    $actor_by_definition = $service->resolveAny($index, 'wolf');
    $this->assertSame('actor', $actor_by_definition['type']);
    $this->assertSame('actor_definition', $actor_by_definition['kind']);
    $this->assertSame('inst-a', $actor_by_definition['details']['instance_key']);

    $item = $service->resolve($index, 'item', 'item-inst-1');
    $this->assertSame('item_placement', $item['kind']);
    $this->assertSame('potion-heal', $item['details']['definition_id']);
    $this->assertSame('room-001', $item['details']['room_id']);
    $this->assertSame('89283082807ffff', $item['details']['h3_index_res14']);
    $this->assertSame(['q' => 1, 'r' => 2], $item['details']['anchor_hex']);
    $item_by_definition = $service->resolve($index, 'item', 'potion-heal');
    $this->assertSame('item_definition', $item_by_definition['kind']);
    $this->assertSame('item-inst-1', $item_by_definition['details']['instance_id']);

    $anchor = $service->resolve($index, 'h14', self::ANCHOR_H14);
    $this->assertSame('h14_cell', $anchor['kind']);
    $this->assertTrue($anchor['details']['anchor']);
    $this->assertSame(['district_preview', 'item_placements'], $anchor['details']['sources']);
    $this->assertSame([
      ['type' => 'item', 'id' => 'item-inst-2'],
    ], $anchor['details']['occupants']);

    $item_cell = $service->resolveAny($index, '89283082807ffff');
    $this->assertSame('h14', $item_cell['type']);
    $this->assertFalse($item_cell['details']['anchor']);
    $this->assertSame([['type' => 'item', 'id' => 'item-inst-1']], $item_cell['details']['occupants']);

    $explicit_cell = $service->resolve($index, 'h14', '89283082813ffff');
    $this->assertSame([
      ['type' => 'npc', 'id' => 'npc-9'],
    ], $explicit_cell['details']['occupants']);
    $this->assertSame(5, $index['counts']['h14']);
    $this->assertTrue($service->has($index, 'room', 'room-001'));
    $this->assertFalse($service->has($index, 'room', 'room-999'));

    $this->assertSame($index, $service->build($receipt, $sources));
  }

  public function testRejectsMissingTargets(): void {
    $service = new ReceiptObjectBindingIndex();
    $index = $service->build($this->receipt(), $this->sources());

    $this->assertThrows(
      static fn() => $service->resolve($index, 'actor', 'missing-actor'),
      \DomainException::class,
      'object_binding_target_missing:actor:missing-actor',
    );
    $this->assertThrows(
      static fn() => $service->resolve($index, 'h14', '892830828fffffff'),
      \DomainException::class,
      'object_binding_target_missing:h14:892830828fffffff',
    );
    $this->assertThrows(
      static fn() => $service->resolveAny($index, 'missing-any'),
      \DomainException::class,
      'object_binding_target_missing:*:missing-any',
    );
  }

  public function testRejectsAmbiguousTargets(): void {
    $service = new ReceiptObjectBindingIndex();
    $receipt = $this->receipt();
    $receipt['receipt']['child_artifacts'][] = [
      'artifact_id' => self::ROOM_ARTIFACT,
      'artifact_type' => 'room_version',
      'artifact_version' => '3',
      'status' => 'ready',
    ];
    $index = $service->build($receipt, [
      'actor_placements' => [
        'placements' => [
          ['instance_key' => 'inst-a', 'actor_id' => 'wolf', 'version' => '1.0', 'level' => 1, 'h3_index' => '89283082803ffff'],
          ['instance_key' => 'inst-b', 'actor_id' => 'wolf', 'version' => '1.0', 'level' => 1, 'h3_index' => '8928308280bffff'],
          ['instance_key' => 'solo', 'actor_id' => 'solo', 'version' => '1.0', 'level' => 1, 'h3_index' => '8928308281bffff'],
        ],
      ],
      'item_placements' => [
        'placements' => [
          ['instance_id' => 'item-inst-1', 'definition_ref' => ['definition_id' => 'potion-heal', 'version' => '1'], 'room_id' => 'room-001', 'h3_index_res14' => '89283082807ffff'],
          ['instance_id' => 'item-inst-2', 'definition_ref' => ['definition_id' => 'potion-heal', 'version' => '1'], 'room_id' => 'room-002', 'h3_index_res14' => '89283082813ffff'],
        ],
      ],
      'room_generation' => [
        'rooms' => [
          ['index' => 0, 'role' => 'entry', 'room_version' => ['room_id' => 'room-001', 'room_version_id' => 'roomv-001', 'version' => '1']],
          ['index' => 1, 'role' => 'entry', 'room_version' => ['room_id' => 'room-001', 'room_version_id' => 'roomv-001b', 'version' => '1']],
        ],
      ],
    ]);

    $this->assertThrows(
      static fn() => $service->resolve($index, 'actor', 'wolf'),
      \DomainException::class,
      'object_binding_target_ambiguous:actor:wolf',
    );
    $this->assertThrows(
      static fn() => $service->resolveAny($index, 'wolf'),
      \DomainException::class,
      'object_binding_target_ambiguous:*:wolf:actor',
    );
    $this->assertThrows(
      static fn() => $service->resolve($index, 'item', 'potion-heal'),
      \DomainException::class,
      'object_binding_target_ambiguous:item:potion-heal',
    );
    $this->assertThrows(
      static fn() => $service->resolve($index, 'room', self::ROOM_ARTIFACT),
      \DomainException::class,
      'object_binding_target_ambiguous:room:' . self::ROOM_ARTIFACT,
    );
    $this->assertThrows(
      static fn() => $service->resolveAny($index, 'room-001'),
      \DomainException::class,
      'object_binding_target_ambiguous:*:room-001:room',
    );

    $this->assertSame('inst-a', $service->resolve($index, 'actor', 'inst-a')['id']);
    $this->assertSame('solo', $service->resolve($index, 'actor', 'solo')['id']);
  }

  public function testRejectsInvalidInputsAndIgnoresUnknownSources(): void {
    $service = new ReceiptObjectBindingIndex();
    $receipt = $this->receipt();

    $this->assertThrows(
      static fn() => $service->build([]),
      \InvalidArgumentException::class,
      'district_generation_receipt_invalid',
    );
    $this->assertThrows(
      static fn() => $service->build(['receipt' => ['schema_version' => 'district-generation-receipt-v1']]),
      \InvalidArgumentException::class,
      'district_generation_receipt_invalid',
    );
    $this->assertThrows(
      static fn() => $service->build($receipt, ['h14_cells' => [123]]),
      \InvalidArgumentException::class,
      'object_binding_h14_cells_source_invalid:0',
    );
    $this->assertThrows(
      static fn() => $service->build($receipt, ['item_placements' => ['placements' => [['room_id' => 'room-001']]]]),
      \InvalidArgumentException::class,
      'object_binding_item_invalid:0',
    );
    $index = $service->build($receipt, ['unrelated_source' => 'ignored']);
    $this->assertSame('district-abc', $index['district_id']);
    $this->assertThrows(
      static fn() => $service->resolve($index, 'object', 'anything'),
      \InvalidArgumentException::class,
      'object_binding_type_invalid:object',
    );
  }

  private function assertThrows(callable $callback, string $class, string $message): void {
    $exception = NULL;
    try {
      $callback();
    }
    catch (\Throwable $e) {
      $exception = $e;
    }
    $this->assertInstanceOf($class, $exception, 'Expected ' . $class . ' with message ' . $message);
    $this->assertSame($message, $exception->getMessage());
  }

  /**
   * @return array<string, mixed>
   */
  private function receipt(): array {
    return [
      'receipt' => [
        'schema_version' => 'district-generation-receipt-v1',
        'receipt_id' => 'receipt-001',
        'generated_at' => '2026-01-02T03:04:05Z',
        'campaign_id' => '7',
        'district_id' => 'district-abc',
        'world_id' => 'Forseti',
        'level_id' => 0,
        'profile_id' => 'forest_cave',
        'h3_r8' => '882a134d45fffff',
        'h3_r10' => '8a2a134d4477fff',
        'seed_domains' => [],
        'source_versions' => [],
        'elevation_state' => ['status' => 'ready'],
        'child_artifacts' => [
          [
            'artifact_id' => 'dungeon-001',
            'artifact_type' => 'canonical_dungeon',
            'artifact_version' => '1',
            'status' => 'ready',
            'uri' => 'public://generated/dungeon-001.json',
            'checksum' => str_repeat('a', 64),
          ],
          [
            'artifact_id' => self::ROOM_ARTIFACT,
            'artifact_type' => 'room_version',
            'artifact_version' => '2',
            'status' => 'ready',
          ],
          [
            'artifact_id' => 'district-map-001',
            'artifact_type' => 'district_map',
            'artifact_version' => '1',
            'status' => 'ready',
          ],
        ],
        'validation' => ['status' => 'passed', 'valid' => TRUE],
        'readiness' => ['status' => 'ready', 'ready' => TRUE, 'blockers' => []],
        'metadata' => ['tags' => [], 'provenance' => [], 'catalog_version' => '1'],
      ],
      'preview' => [
        'district_id' => 'district-abc',
        'h3_anchor_r14' => self::ANCHOR_H14,
      ],
    ];
  }

  /**
   * @return array<string, mixed>
   */
  private function sources(): array {
    return [
      'room_generation' => [
        'schema_version' => 'missing-room-generation-v1',
        'rooms' => [
          [
            'index' => 0,
            'role' => 'entry',
            'seed' => 101,
            'reused' => TRUE,
            'generated' => FALSE,
            'room_version' => [
              'room_id' => 'room-001',
              'room_version_id' => 'roomv-001',
              'version' => '3',
              'selection' => ['role' => 'entry', 'index' => 0, 'reused' => TRUE, 'generated' => FALSE],
              'reused' => TRUE,
              'generated' => FALSE,
            ],
          ],
          [
            'index' => 1,
            'role' => 'loot',
            'seed' => 102,
            'reused' => FALSE,
            'generated' => TRUE,
            'room_version' => [
              'room_id' => 'room-002',
              'room_version_id' => 'runtime-room-002',
              'version' => '1',
              'selection' => ['role' => 'loot', 'index' => 1, 'reused' => FALSE, 'generated' => TRUE],
              'reused' => FALSE,
              'generated' => TRUE,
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
        'schema_version' => 'actor-placement-plan-v1',
        'placements' => [
          [
            'instance_key' => 'inst-a',
            'actor_id' => 'wolf',
            'version' => '1.0',
            'level' => 1,
            'name' => 'Wolf',
            'description' => 'A wolf.',
            'h3_index' => '89283082803ffff',
          ],
          [
            'instance_key' => 'inst-b',
            'actor_id' => 'goblin',
            'version' => '1.0',
            'level' => 1,
            'name' => 'Goblin',
            'description' => 'A goblin.',
            'h3_index' => '8928308280bffff',
          ],
        ],
      ],
      'item_placements' => [
        'schema_version' => 'item-placement-plan-v1',
        'room_id' => 'room-001',
        'placements' => [
          [
            'schema_version' => 'room-placement-v1',
            'instance_id' => 'item-inst-1',
            'definition_ref' => ['family' => 'item', 'definition_id' => 'potion-heal', 'version' => '1'],
            'room_id' => 'room-001',
            'anchor_hex' => ['q' => 1, 'r' => 2],
            'h3_index_res14' => '89283082807ffff',
            'status' => 'planned',
            'source_receipt' => 'receipt-001',
          ],
          [
            'schema_version' => 'room-placement-v1',
            'instance_id' => 'item-inst-2',
            'definition_ref' => ['family' => 'item', 'definition_id' => 'rope', 'version' => '1'],
            'room_id' => 'room-002',
            'anchor_hex' => ['q' => 0, 'r' => 0],
            'h3_index_res14' => self::ANCHOR_H14,
            'status' => 'planned',
          ],
        ],
      ],
      'h14_cells' => [
        ['h3_index_r14' => '89283082813ffff', 'occupant_type' => 'npc', 'occupant_id' => 'npc-9'],
      ],
    ];
  }

}
