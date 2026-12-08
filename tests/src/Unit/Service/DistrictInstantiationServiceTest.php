<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\EditorGm\DistrictInstantiationService;
use Drupal\dungeoncrawler_content\Service\StorylineAuthoringDraftService;
use Drupal\Tests\UnitTestCase;

/**
 * Tests atomic creation and storyline attachment for located districts.
 *
 * @group dungeoncrawler_content
 */
final class DistrictInstantiationServiceTest extends UnitTestCase {

  public function testCreatesAtFreeWorldLayerCellAndAttachesStoryline(): void {
    $connection = $this->createMock(Connection::class);
    $connection->method('startTransaction')->willReturn(new \stdClass());
    $dungeons = $this->createMock(DungeonEditorService::class);
    $dungeons->expects($this->once())
      ->method('createLocatedDistrictDraft')
      ->with('8a0326233ab7fff', 'northpole', 'NorthPole Cave', 'Forseti', -1)
      ->willReturn([
        'draft_id' => 'district-draft',
        'dungeon' => ['dungeon_id' => 'northpole-cave-level-minus-one', 'name' => 'NorthPole Cave'],
      ]);
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->expects($this->once())
      ->method('planDraftOperations')
      ->with('story-draft', 4, $this->callback(static function (array $operations): bool {
        return $operations[0]['type'] === 'append'
          && $operations[0]['path'] === '/objects/dungeons/generation_specs'
          && $operations[0]['value']['chapter_id'] === 'chapter-northpole'
          && $operations[0]['value']['purpose'] === 'Subterranean cave district';
      }))
      ->willReturn(['has_changes' => TRUE]);
    $storylines->expects($this->once())
      ->method('applyDraftOperations')
      ->with(
        'story-draft',
        4,
        'district-create-operation-id',
        [[
          'type' => 'append',
          'path' => '/objects/dungeons/generation_specs',
          'value' => [
            'dungeon_id' => 'northpole-cave-level-minus-one',
            'chapter_id' => 'chapter-northpole',
            'purpose' => 'Subterranean cave district',
          ],
        ]],
      )
      ->willReturn(['result_revision' => 5]);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturnOnConsecutiveCalls('preflight-id', 'operation-id');
    $service = new DistrictInstantiationService($connection, $dungeons, $storylines, $uuid);

    $result = $service->createAndAttach(
      '8a0326233ab7fff',
      'northpole',
      'NorthPole Cave',
      'Forseti',
      -1,
      'story-draft',
      4,
      'chapter-northpole',
      'Subterranean cave district',
    );

    $this->assertSame('northpole-cave-level-minus-one', $result['district']['dungeon_id']);
    $this->assertSame(-1, $result['district']['level_id']);
    $this->assertFalse($result['district']['published']);
    $this->assertSame(5, $result['storyline']['result_revision']);
  }

  public function testRollsBackDistrictCreationWhenStorylineAttachmentFails(): void {
    $transaction = new class() {
      public bool $rolled_back = FALSE;

      public function rollBack(): void {
        $this->rolled_back = TRUE;
      }
    };
    $connection = $this->createMock(Connection::class);
    $connection->method('startTransaction')->willReturn($transaction);
    $dungeons = $this->createMock(DungeonEditorService::class);
    $dungeons->method('createLocatedDistrictDraft')->willReturn([
      'draft_id' => 'district-draft',
      'dungeon' => ['dungeon_id' => 'new-district'],
    ]);
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->method('planDraftOperations')->willReturn(['has_changes' => TRUE]);
    $storylines->method('applyDraftOperations')->willThrowException(new \DomainException('storyline_draft_revision_conflict'));
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturnOnConsecutiveCalls('preflight-id', 'operation-id');
    $service = new DistrictInstantiationService($connection, $dungeons, $storylines, $uuid);

    try {
      $service->createAndAttach('8a0326233ab7fff', 'northpole', 'Cave', 'Forseti', -1, 'story', 2, 'chapter', 'Cave');
      $this->fail('A failed storyline attachment must roll back the district creation.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_draft_revision_conflict', $exception->getMessage());
    }
    $this->assertTrue($transaction->rolled_back);
  }

}
