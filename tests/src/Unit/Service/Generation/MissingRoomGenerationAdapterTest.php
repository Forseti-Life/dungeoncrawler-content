<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\CanonicalGenerationException;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\Generation\MissingRoomGenerationAdapter;
use Drupal\dungeoncrawler_content\Service\Generation\RoomRoleAllocator;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeCanonicalContentResolver;
use Drupal\dungeoncrawler_content\Service\Generation\RuntimeGenerationException;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the DG-022 missing-room generation adapter.
 */
#[Group('dungeoncrawler_content')]
final class MissingRoomGenerationAdapterTest extends UnitTestCase {

  public function testPublishedRoomIsReusedWithoutGeneration(): void {
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->expects($this->once())
      ->method('selectPublishedRoom')
      ->with($this->callback(static function (array $criteria): bool {
        return $criteria['size_category'] === 'small'
          && $criteria['room_type'] === 'vault'
          && $criteria['terrain_type'] === 'stone_floor'
          && $criteria['min_entry_ports'] === 1
          && $criteria['min_exit_ports'] === 1
          && is_int($criteria['seed']);
      }))
      ->willReturn([
        'room_version_id' => 'version-published-1',
        'room_payload' => ['room_id' => 'published-room-1', 'name' => 'Published Vault'],
        'room_id' => 'published-room-1',
        'version' => 'v1',
        'row' => ['version_id' => 'version-published-1', 'room_id' => 'published-room-1', 'version' => 'v1'],
        'selection' => ['criteria' => [], 'score' => 10, 'matched_tags' => []],
      ]);
    $build = $this->createMock(CanonicalRoomBuildService::class);
    $build->expects($this->never())->method('generateForRuntime');

    $adapter = new MissingRoomGenerationAdapter($resolver, $build);
    $resolved = $adapter->resolveRoom([
      'profile_id' => 'crypt',
      'role' => RoomRoleAllocator::ROLE_LOOT,
      'index' => 2,
      'seed' => 99,
    ]);

    $this->assertTrue($resolved['reused']);
    $this->assertFalse($resolved['generated']);
    $this->assertSame('version-published-1', $resolved['room_version_id']);
    $this->assertTrue($resolved['selection']['reused']);
    $this->assertFalse($resolved['selection']['generated']);
    $this->assertSame('loot', $resolved['selection']['role']);
    $this->assertSame(2, $resolved['selection']['index']);
  }

  public function testMissingRoomIsGeneratedThroughCanonicalBuildAuthority(): void {
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->expects($this->once())
      ->method('selectPublishedRoom')
      ->willThrowException(new RuntimeGenerationException('runtime_selection_failed', [[
        'code' => 'runtime_selection_failed',
        'pointer' => '/criteria',
        'message' => 'No published room matched.',
        'severity' => 'error',
      ]]));
    $captured = [];
    $build = $this->createMock(CanonicalRoomBuildService::class);
    $build->expects($this->once())
      ->method('generateForRuntime')
      ->willReturnCallback(static function (array $arguments, ?string $room_id, ?int $exit_ports, ?callable $metadata) use (&$captured): array {
        $captured = [
          'arguments' => $arguments,
          'room_id' => $room_id,
          'exit_ports' => $exit_ports,
          'metadata' => $metadata(['room_id' => 'runtime-boss-1', 'metadata' => [
            'generated_by' => ['origin' => 'test'],
            'tags' => ['existing'],
          ]]),
        ];
        return [
          'published' => NULL,
          'room' => ['room_id' => 'runtime-boss-1', 'metadata' => $captured['metadata']['metadata']],
          'version' => 'runtime',
          'runtime_room_id' => 'runtime-boss-1',
        ];
      });

    $adapter = new MissingRoomGenerationAdapter($resolver, $build);
    $resolved = $adapter->resolveRoom([
      'profile_id' => 'crypt',
      'role' => RoomRoleAllocator::ROLE_BOSS,
      'index' => 3,
      'seed' => 1234,
      'level' => 7,
    ]);

    $this->assertFalse($resolved['reused']);
    $this->assertTrue($resolved['generated']);
    $this->assertSame('runtime-runtime-boss-1', $resolved['room_version_id']);
    $this->assertSame('runtime-boss-1', $resolved['room_id']);
    $this->assertSame('runtime', $resolved['version']);
    $this->assertSame('runtime-runtime-boss-1', $resolved['row']['version_id']);
    $this->assertTrue($resolved['selection']['generated']);
    $this->assertSame('boss_chamber', $resolved['selection']['criteria']['room_type']);
    $this->assertSame('large', $resolved['selection']['criteria']['size_category']);
    $this->assertSame('crypt', $captured['arguments']['theme']);
    $this->assertSame('boss_chamber', $captured['arguments']['room_type']);
    $this->assertSame('large', $captured['arguments']['size_category']);
    $this->assertSame(7, $captured['arguments']['level']);
    $this->assertSame(1234, $captured['arguments']['seed']);
    $this->assertStringContainsString('crypt', $captured['arguments']['prompt']);
    $this->assertStringContainsString('boss', $captured['arguments']['prompt']);
    $this->assertNull($captured['room_id']);
    $this->assertNull($captured['exit_ports']);
    $this->assertSame('test', $captured['metadata']['metadata']['generated_by']['origin']);
    $this->assertSame('missing_room_generation_adapter', $captured['metadata']['metadata']['generated_by']['source']);
    $this->assertTrue($captured['metadata']['metadata']['runtime_generated']);
    $this->assertContains('existing', $captured['metadata']['metadata']['tags']);
    $this->assertContains('crypt', $captured['metadata']['metadata']['tags']);
    $this->assertContains('missing_room_generated', $captured['metadata']['metadata']['tags']);
  }

  public function testResolveRoomsReusesFirstThenGeneratesMissingDeterministically(): void {
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $calls = 0;
    $resolver->expects($this->exactly(4))
      ->method('selectPublishedRoom')
      ->willReturnCallback(static function (array $criteria) use (&$calls): array {
        $calls++;
        if ($calls % 2 === 1) {
          return [
            'room_version_id' => 'version-entry',
            'room_payload' => ['room_id' => 'published-entry'],
            'room_id' => 'published-entry',
            'version' => 'v1',
            'row' => ['version_id' => 'version-entry', 'room_id' => 'published-entry', 'version' => 'v1'],
            'selection' => ['criteria' => $criteria, 'score' => 5, 'matched_tags' => []],
          ];
        }
        throw new RuntimeGenerationException('runtime_selection_failed');
      });
    $generated_arguments = [];
    $build = $this->createMock(CanonicalRoomBuildService::class);
    $build->expects($this->exactly(2))
      ->method('generateForRuntime')
      ->willReturnCallback(static function (array $arguments) use (&$generated_arguments): array {
        $generated_arguments[] = $arguments;
        return [
          'published' => NULL,
          'room' => ['room_id' => 'generated-goal'],
          'version' => 'runtime',
          'runtime_room_id' => 'generated-goal',
        ];
      });

    $allocation = [
      'profile_id' => 'urban',
      'dungeon_type' => 'city',
      'seed' => 4242,
      'rooms' => [
        ['index' => 0, 'role' => RoomRoleAllocator::ROLE_ENTRY],
        ['index' => 1, 'role' => RoomRoleAllocator::ROLE_GOAL],
      ],
    ];
    $adapter = new MissingRoomGenerationAdapter($resolver, $build);
    $receipt = $adapter->resolveRooms($allocation);

    $this->assertSame(MissingRoomGenerationAdapter::SCHEMA_VERSION, $receipt['schema_version']);
    $this->assertSame('city', $receipt['profile_id']);
    $this->assertSame(2, $receipt['room_count']);
    $this->assertSame(1, $receipt['reused_count']);
    $this->assertSame(1, $receipt['generated_count']);
    $this->assertFalse($receipt['evidence']['district_mutated']);
    $this->assertTrue($receipt['rooms'][0]['reused']);
    $this->assertFalse($receipt['rooms'][0]['generated']);
    $this->assertSame('version-entry', $receipt['rooms'][0]['room_version']['room_version_id']);
    $this->assertFalse($receipt['rooms'][1]['reused']);
    $this->assertTrue($receipt['rooms'][1]['generated']);
    $this->assertSame('runtime-generated-goal', $receipt['rooms'][1]['room_version']['room_version_id']);
    $this->assertSame('city', $generated_arguments[0]['theme']);
    $this->assertSame('exit', $generated_arguments[0]['room_type']);
    $this->assertSame($receipt['rooms'][1]['seed'], $generated_arguments[0]['seed']);
    $this->assertGreaterThanOrEqual(0, $generated_arguments[0]['seed']);
    $this->assertLessThanOrEqual(RoomRoleAllocator::MAX_SEED, $generated_arguments[0]['seed']);
    $this->assertNotSame($receipt['rooms'][0]['seed'], $receipt['rooms'][1]['seed']);

    $second = $adapter->resolveRooms($allocation);
    $this->assertCount(2, $generated_arguments);
    $this->assertSame($generated_arguments[0], $generated_arguments[1]);
    $this->assertSame($receipt['rooms'][0]['seed'], $second['rooms'][0]['seed']);
    $this->assertSame($receipt['rooms'][1]['seed'], $second['rooms'][1]['seed']);
  }

  public function testPublishedSelectionIntegrityFailureHardFails(): void {
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->expects($this->once())
      ->method('selectPublishedRoom')
      ->willThrowException(new RuntimeGenerationException('campaign_source_room_payload_integrity_invalid'));
    $build = $this->createMock(CanonicalRoomBuildService::class);
    $build->expects($this->never())->method('generateForRuntime');

    $adapter = new MissingRoomGenerationAdapter($resolver, $build);
    $this->expectException(RuntimeGenerationException::class);
    $this->expectExceptionMessage('campaign_source_room_payload_integrity_invalid');
    $adapter->resolveRoom([
      'profile_id' => 'crypt',
      'role' => RoomRoleAllocator::ROLE_ENTRY,
      'seed' => 1,
    ]);
  }

  public function testGenerationFailureHardFailsWithoutFallback(): void {
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->expects($this->once())
      ->method('selectPublishedRoom')
      ->willThrowException(new RuntimeGenerationException('runtime_selection_failed'));
    $build = $this->createMock(CanonicalRoomBuildService::class);
    $build->expects($this->once())
      ->method('generateForRuntime')
      ->willThrowException(new CanonicalGenerationException('generation_model_failed', [[
        'code' => 'generation_model_failed',
        'pointer' => '/generation',
        'message' => 'Model failed.',
        'severity' => 'error',
      ]], 503));

    $adapter = new MissingRoomGenerationAdapter($resolver, $build);
    try {
      $adapter->resolveRoom([
        'profile_id' => 'crypt',
        'role' => RoomRoleAllocator::ROLE_ENTRY,
        'seed' => 1,
      ]);
      $this->fail('Expected generation failure to hard-fail.');
    }
    catch (RuntimeGenerationException $e) {
      $this->assertSame('missing_room_generation_failed', $e->getMessage());
      $this->assertSame(503, $e->httpStatus());
      $this->assertSame('generation_model_failed', $e->getFindings()[0]['code']);
      $this->assertInstanceOf(CanonicalGenerationException::class, $e->getPrevious());
    }
  }

  public function testInvalidRoomRequestThrowsInvalidArgumentException(): void {
    $resolver = $this->createMock(RuntimeCanonicalContentResolver::class);
    $resolver->expects($this->never())->method('selectPublishedRoom');
    $build = $this->createMock(CanonicalRoomBuildService::class);
    $build->expects($this->never())->method('generateForRuntime');
    $adapter = new MissingRoomGenerationAdapter($resolver, $build);

    try {
      $adapter->resolveRoom(['profile_id' => 'crypt', 'role' => 'not-a-role', 'seed' => 1]);
      $this->fail('Expected invalid role to be rejected.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertSame('missing_room_generation_role_invalid', $e->getMessage());
    }

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('missing_room_generation_seed_invalid');
    $adapter->resolveRoom(['profile_id' => 'crypt', 'role' => RoomRoleAllocator::ROLE_ENTRY, 'seed' => -1]);
  }

  public function testAdapterNeverMutatesDistrictOrPublishesCanonicalRooms(): void {
    $reflection = new \ReflectionClass(MissingRoomGenerationAdapter::class);
    $source = (string) file_get_contents((string) $reflection->getFileName());
    $code = '';
    foreach (token_get_all($source) as $token) {
      if (is_array($token)) {
        if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE)) {
          continue;
        }
        $code .= $token[1];
      }
      else {
        $code .= $token;
      }
    }

    $forbidden = [
      'insert', 'update', 'delete', 'truncate', 'merge', 'upsert', 'select', 'query',
      'store', 'save', 'publish', 'build', 'createLocated', 'startTransaction',
      'transaction', 'commit', 'rollBack', 'acquire', 'release',
    ];
    preg_match_all('/->\s*(' . implode('|', $forbidden) . ')\s*\(/i', $code, $matches);
    $this->assertSame([], $matches[0], 'Adapter must not mutate districts or publish canonical rooms.');
    $this->assertStringNotContainsString('DistrictGenerationCoordinator', $code);
    $this->assertStringNotContainsString('DungeonEditorService', $code);
    $this->assertStringNotContainsString('EntityTypeManagerInterface', $code);
    $this->assertStringContainsString('->selectPublishedRoom(', $code);
    $this->assertStringContainsString('->generateForRuntime(', $code);
  }

}
