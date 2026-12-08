<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorCanonicalGenerationPlanService;
use Drupal\dungeoncrawler_content\Service\Generation\CanonicalRoomBuildService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests paired stair publication transaction behavior.
 *
 * @group dungeoncrawler_content
 */
final class CanonicalPairedSlopeSetTest extends UnitTestCase {

  public function testPairedProfilesPublishTogether(): void {
    $connection = $this->createMock(Connection::class);
    $connection->method('startTransaction')->willReturn(new \stdClass());
    $service = $this->service($connection);
    $service->expects($this->exactly(2))
      ->method('createSlopeSet')
      ->willReturnOnConsecutiveCalls(
        ['version_id' => 'upper-version'],
        ['version_id' => 'lower-version'],
      );

    $result = $service->createPairedSlopeSets(
      'upper-room',
      [['q' => 0, 'r' => 0, 'elevation_ft' => 0]],
      'lower-room',
      [['q' => 0, 'r' => 0, 'elevation_ft' => 20]],
      'paired',
    );

    $this->assertSame('upper-version', $result['upper']['version_id']);
    $this->assertSame('lower-version', $result['lower']['version_id']);
  }

  public function testSecondProfileFailureRollsBackFirstPublication(): void {
    $transaction = new class() {
      public bool $rolled_back = FALSE;

      public function rollBack(): void {
        $this->rolled_back = TRUE;
      }
    };
    $connection = $this->createMock(Connection::class);
    $connection->method('startTransaction')->willReturn($transaction);
    $service = $this->service($connection);
    $service->expects($this->exactly(2))
      ->method('createSlopeSet')
      ->willReturnCallback(static function (string $room_id): array {
        if ($room_id === 'lower-room') {
          throw new \DomainException('lower_profile_invalid');
        }
        return ['version_id' => 'upper-version'];
      });

    try {
      $service->createPairedSlopeSets(
        'upper-room',
        [['q' => 0, 'r' => 0, 'elevation_ft' => 0]],
        'lower-room',
        [['q' => 0, 'r' => 0, 'elevation_ft' => 20]],
        'paired',
      );
      $this->fail('A failed lower profile must roll back the upper profile.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('lower_profile_invalid', $exception->getMessage());
    }
    $this->assertTrue($transaction->rolled_back);
  }

  private function service(Connection $connection): CanonicalRoomBuildService {
    return $this->getMockBuilder(CanonicalRoomBuildService::class)
      ->setConstructorArgs([
        $this->createMock(RoomEditorService::class),
        $this->createMock(EditorCanonicalGenerationPlanService::class),
        $this->createMock(CanonicalDefinitionService::class),
        $this->createMock(UuidInterface::class),
        $connection,
      ])
      ->onlyMethods(['createSlopeSet'])
      ->getMock();
  }

}
