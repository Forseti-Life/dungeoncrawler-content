<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service\Generation;

use Drupal\dungeoncrawler_content\Service\Generation\DistrictProfileRegistry;
use Drupal\dungeoncrawler_content\Service\Generation\DungeonRequiredDecisionPolicy;
use Drupal\dungeoncrawler_content\Service\Generation\RoomRoleAllocator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the pure DG-021 room-role allocator.
 */
#[Group('dungeoncrawler_content')]
final class RoomRoleAllocatorTest extends UnitTestCase {

  private DungeonRequiredDecisionPolicy $policy;
  private RoomRoleAllocator $allocator;

  protected function setUp(): void {
    parent::setUp();
    $this->policy = new DungeonRequiredDecisionPolicy();
    $this->allocator = new RoomRoleAllocator();
  }

  public function testAllProfilesAllocateWithinRangesAtSupportedCounts(): void {
    foreach (DistrictProfileRegistry::PROFILE_IDS as $profile_id) {
      $receipt = $this->policy->decide([
        'profile_id' => $profile_id,
        'level_id' => -1,
      ]);
      $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_REQUIRED, $receipt['decision'], $profile_id);

      foreach ([10, 20, RoomRoleAllocator::MAX_ROOM_COUNT] as $room_count) {
        $result = $this->allocator->allocate([
          'profile_id' => $profile_id,
          'room_count' => $room_count,
          'seed' => 7,
          'decision_receipt' => $receipt,
        ]);
        $label = $profile_id . ':' . $room_count;
        $this->assertSame(RoomRoleAllocator::SCHEMA_VERSION, $result['schema_version'], $label);
        $this->assertSame($profile_id, $result['profile_id'], $label);
        $this->assertSame($room_count, $result['room_count'], $label);
        $this->assertSame($room_count, count($result['rooms']), $label);
        $this->assertSame($room_count, array_sum($result['role_counts']), $label);
        $this->assertSame(RoomRoleAllocator::ROLE_ENTRY, $result['rooms'][0]['role'], $label);
        $this->assertSame(RoomRoleAllocator::ROLE_GOAL, $result['rooms'][$room_count - 1]['role'], $label);
        $this->assertSame(1, $result['role_counts'][RoomRoleAllocator::ROLE_ENTRY], $label);
        $this->assertSame(1, $result['role_counts'][RoomRoleAllocator::ROLE_GOAL], $label);
        $this->assertSame(1, $result['role_counts'][RoomRoleAllocator::ROLE_BOSS], $label);

        foreach (RoomRoleAllocator::ROLES as $role) {
          $this->assertGreaterThanOrEqual($result['role_ranges'][$role]['min'], $result['role_counts'][$role], $label . ':' . $role);
          $this->assertLessThanOrEqual($result['role_ranges'][$role]['max'], $result['role_counts'][$role], $label . ':' . $role);
          $this->assertGreaterThan(0, $result['role_counts'][$role], $label . ':' . $role);
        }

        $expected_counts = array_fill_keys(RoomRoleAllocator::ROLES, 0);
        foreach ($result['rooms'] as $index => $room) {
          $this->assertSame($index, $room['index'], $label);
          $this->assertContains($room['role'], RoomRoleAllocator::ROLES, $label);
          $expected_counts[$room['role']]++;
        }
        $this->assertSame($expected_counts, $result['role_counts'], $label);
        $this->assertFalse($result['evidence']['model_prompt_used'], $label);
        $this->assertFalse($result['evidence']['mutation_performed'], $label);
      }
    }
  }

  public function testOptionalReceiptAndProfileAliasAllocate(): void {
    $receipt = $this->policy->decide([
      'profile_id' => 'city',
      'story_demand' => ['decision' => 'optional'],
    ]);
    $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_OPTIONAL, $receipt['decision']);

    $result = $this->allocator->allocate([
      'profile_id' => 'urban',
      'room_count' => 12,
      'seed' => 11,
      'decision_receipt' => $receipt,
    ]);
    $this->assertSame('city', $result['profile_id']);
    $this->assertSame('optional', $result['decision']);
    $this->assertSame('city_center_cluster_v1', $result['layout_algorithm']);
    $this->assertSame(1, $result['role_counts'][RoomRoleAllocator::ROLE_BOSS]);
    $this->assertGreaterThanOrEqual(1, $result['role_counts'][RoomRoleAllocator::ROLE_SERVICE]);
    $this->assertSame(12, array_sum($result['role_counts']));
  }

  public function testSeedMakesAllocationDeterministicAndVaried(): void {
    $input = [
      'profile_id' => 'dungeon',
      'room_count' => 18,
      'seed' => 12345,
      'decision_receipt' => $this->policy->decide(['profile_id' => 'dungeon']),
    ];
    $first = $this->allocator->allocate($input);
    $second = $this->allocator->allocate($input);
    $this->assertSame($first, $second);

    $input['seed'] = 12346;
    $third = $this->allocator->allocate($input);
    $this->assertSame($first['room_count'], $third['room_count']);
    $this->assertSame($first['role_ranges'], $third['role_ranges']);
    $this->assertSame(array_sum($first['role_counts']), array_sum($third['role_counts']));
    $this->assertNotSame(
      array_column($first['rooms'], 'role'),
      array_column($third['rooms'], 'role')
    );
  }

  public function testNoneDecisionReceiptRejectsAllocation(): void {
    $receipt = $this->policy->decide([
      'profile_id' => 'dungeon',
      'story_demand' => ['decision' => 'none'],
    ]);
    $this->assertSame(DungeonRequiredDecisionPolicy::DECISION_NONE, $receipt['decision']);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('decision_receipt.decision is none');
    $this->allocator->allocate([
      'profile_id' => 'dungeon',
      'room_count' => 10,
      'decision_receipt' => $receipt,
    ]);
  }

  public function testDecisionReceiptProfileMismatchThrows(): void {
    $receipt = $this->policy->decide(['profile_id' => 'dungeon']);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage("does not match requested profile 'cave'");
    $this->allocator->allocate([
      'profile_id' => 'cave',
      'room_count' => 10,
      'decision_receipt' => $receipt,
    ]);
  }

  public function testInvalidInputsThrow(): void {
    $receipt = $this->policy->decide(['profile_id' => 'dungeon']);

    $cases = [
      'room_count must be an integer' => [
        'room_count' => 2,
        'decision_receipt' => $receipt,
      ],
      'decision_receipt is required' => [
        'profile_id' => 'dungeon',
        'room_count' => 10,
      ],
      'seed must be an integer' => [
        'profile_id' => 'dungeon',
        'room_count' => 10,
        'seed' => 'abc',
        'decision_receipt' => $receipt,
      ],
    ];
    foreach ($cases as $expected_message => $input) {
      if (!array_key_exists('profile_id', $input)) {
        $input['profile_id'] = 'dungeon';
      }
      if (!array_key_exists('room_count', $input)) {
        $input['room_count'] = 10;
      }
      try {
        $this->allocator->allocate($input);
        $this->fail('Expected InvalidArgumentException for: ' . $expected_message);
      }
      catch (\InvalidArgumentException $exception) {
        $this->assertStringContainsString($expected_message, $exception->getMessage());
      }
    }
  }

  public function testRequiredDecisionAtTooSmallRoomCountThrows(): void {
    $receipt = $this->policy->decide(['profile_id' => 'city', 'level_id' => -1]);
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('room_count 3 is outside the allowed range 4..30');
    $this->allocator->allocate([
      'profile_id' => 'city',
      'room_count' => 3,
      'decision_receipt' => $receipt,
    ]);
  }

  public function testAllocatorSourceContainsNoModelPromptOrMutationCalls(): void {
    $reflection = new \ReflectionClass(RoomRoleAllocator::class);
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
      'store', 'save', 'publish', 'createLocated', 'startTransaction', 'transaction',
      'commit', 'rollBack', 'insertBlock', 'generate', 'layout', 'prompt', 'chat',
    ];
    $pattern = '/->\s*(' . implode('|', $forbidden) . ')\s*\(/i';
    preg_match_all($pattern, $code, $matches);
    $this->assertSame([], $matches[0], 'Room role allocator must remain pure and must not call mutation, generation, or model-prompt methods.');
    $this->assertStringNotContainsString('DungeonEditorService', $code);
    $this->assertStringNotContainsString('http_client', $code);
    $this->assertStringNotContainsString('ai.provider', $code);
    $this->assertStringContainsString('DistrictProfileRegistry::resolve(', $code);
  }

}
