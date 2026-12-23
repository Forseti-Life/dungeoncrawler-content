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

  public function testAttachesExistingDistrictWithChapterFallback(): void {
    $dungeons = $this->createMock(DungeonEditorService::class);
    $dungeons->method('listDungeons')->willReturn([[
      'dungeon_id' => 'northpole-cave',
      'name' => 'NorthPole Cave',
      'publication_status' => 'published',
      'kind' => 'district',
    ]]);
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->method('getDraft')->with('story-draft')->willReturn([
      'status' => 'editing',
      'revision' => 7,
      'payload' => [
        'storyline_id' => 'story-northpole',
        'process_flow' => [
          'scenes' => [['scene_id' => 'scene-1', 'chapter_id' => 'chapter-northpole']],
        ],
      ],
    ]);
    $storylines->expects($this->once())
      ->method('planDraftOperations')
      ->with('story-draft', 7, [[
        'type' => 'append',
        'path' => '/objects/dungeons/generation_specs',
        'value' => [
          'dungeon_id' => 'northpole-cave',
          'chapter_id' => 'chapter-northpole',
        ],
      ]])
      ->willReturn(['has_changes' => TRUE, 'result_revision' => 7]);
    $storylines->expects($this->once())
      ->method('applyDraftOperations')
      ->with(
        'story-draft',
        7,
        'district-attach-operation-id',
        [[
          'type' => 'append',
          'path' => '/objects/dungeons/generation_specs',
          'value' => [
            'dungeon_id' => 'northpole-cave',
            'chapter_id' => 'chapter-northpole',
          ],
        ]],
      )
      ->willReturn(['result_revision' => 8]);
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturn('operation-id');
    $connection = $this->createMock(Connection::class);
    $service = new DistrictInstantiationService($connection, $dungeons, $storylines, $uuid);

    $result = $service->attachExistingDistrict('northpole-cave', 'story-draft');

    $this->assertSame('northpole-cave', $result['district']['dungeon_id']);
    $this->assertTrue($result['district']['published']);
    $this->assertSame('chapter-northpole', $result['storyline']['chapter_id']);
    $this->assertSame(8, $result['storyline']['result_revision']);
    $this->assertSame('district-attach-operation-id', $result['storyline']['operation_id']);
    $this->assertFalse($result['storyline']['already_present']);
  }

  public function testAttachingExistingDistrictAlreadyPresentIsANoOp(): void {
    $dungeons = $this->createMock(DungeonEditorService::class);
    $dungeons->method('listDungeons')->willReturn([[
      'dungeon_id' => 'northpole-cave',
      'name' => 'NorthPole Cave',
      'publication_status' => 'published',
      'kind' => 'district',
    ]]);
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $storylines->method('getDraft')->willReturn([
      'status' => 'editing',
      'revision' => 4,
      'payload' => [
        'storyline_id' => 'story',
        'process_flow' => ['chapters' => [['chapter_id' => 'chapter-1']]],
      ],
    ]);
    $storylines->method('planDraftOperations')->willReturn([
      'has_changes' => FALSE,
      'result_revision' => 4,
    ]);
    $storylines->expects($this->never())->method('applyDraftOperations');
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->expects($this->never())->method('generate');
    $service = new DistrictInstantiationService(
      $this->createMock(Connection::class),
      $dungeons,
      $storylines,
      $uuid,
    );

    $result = $service->attachExistingDistrict('northpole-cave', 'story-draft');

    $this->assertSame(4, $result['storyline']['result_revision']);
    $this->assertNull($result['storyline']['operation_id']);
    $this->assertTrue($result['storyline']['already_present']);
  }

  public function testAttachExistingDistrictRejectsUnknownDistrict(): void {
    $dungeons = $this->createMock(DungeonEditorService::class);
    $dungeons->method('listDungeons')->willReturn([[
      'dungeon_id' => 'non-district-room',
      'construction' => ['kind' => 'dungeon'],
      'kind' => 'dungeon',
    ]]);
    $storylines = $this->createMock(StorylineAuthoringDraftService::class);
    $service = new DistrictInstantiationService(
      $this->createMock(Connection::class),
      $dungeons,
      $storylines,
      $this->createMock(UuidInterface::class),
    );

    $this->expectException(\OutOfBoundsException::class);
    $this->expectExceptionMessage('district_not_found');
    $service->attachExistingDistrict('northpole-cave', 'story-draft');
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
    $storylines->method('applyDraftOperations')->willThrowException(new \DomainException('storyline_draft_not_editable'));
    $uuid = $this->createMock(UuidInterface::class);
    $uuid->method('generate')->willReturnOnConsecutiveCalls('preflight-id', 'operation-id');
    $service = new DistrictInstantiationService($connection, $dungeons, $storylines, $uuid);

    try {
      $service->createAndAttach('8a0326233ab7fff', 'northpole', 'Cave', 'Forseti', -1, 'story', 2, 'chapter', 'Cave');
      $this->fail('A failed storyline attachment must roll back the district creation.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_draft_not_editable', $exception->getMessage());
    }
    $this->assertTrue($transaction->rolled_back);
  }

}
