<?php

declare(strict_types=1);

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\dungeoncrawler_content\Service\EditorGm\EditorDraftStatusProjection;
use Drupal\dungeoncrawler_content\Service\EditorGm\ImageCheckProjection;
use Drupal\dungeoncrawler_content\Service\GeneratedImageRepository;
use Drupal\dungeoncrawler_content\Service\InstitutionLibraryService;
use Drupal\dungeoncrawler_content\Service\ObjectImageTargetResolver;
use Drupal\dungeoncrawler_content\Service\ObjectImageValidationService;
use Drupal\Tests\UnitTestCase;

/**
 * Covers the canonical IMG validation projection.
 *
 * @group dungeoncrawler_content
 */
class ImageCheckProjectionTest extends UnitTestCase {

  private function validation(Connection $database, array $images = []): ObjectImageValidationService {
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')
      ->willReturnCallback(static function (string $table, string $object_id) use ($images): array {
        return isset($images[$table . ':' . $object_id]) ? [['path' => $images[$table . ':' . $object_id]]] : [];
      });
    $repository->method('resolveClientUrl')
      ->willReturnCallback(static fn(array $row): ?string => $row['path'] ?? NULL);
    return new ObjectImageValidationService(
      $repository,
      new ObjectImageTargetResolver($database),
    );
  }

  private function database(bool $found_actor = FALSE): Connection {
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchField')->willReturn($found_actor ? 'actor-uuid' : NULL);
    $query = $this->createMock(SelectInterface::class);
    $query->method('fields')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('range')->willReturnSelf();
    $query->method('execute')->willReturn($statement);
    $database = $this->createMock(Connection::class);
    $database->method('select')->willReturn($query);
    return $database;
  }

  public function testSingleTargetPassBuildsCreativeCheck(): void {
    $validation = $this->validation($this->database(), [
      'dungeoncrawler_content_rooms:room_1' => '/images/room_1.png',
    ]);
    $check = ImageCheckProjection::evaluate('task', 'task_1', [
      ['type' => 'room', 'id' => 'room_1', 'role' => 'scene_room'],
    ], $validation);

    $this->assertNotNull($check);
    $this->assertSame('image:task:task_1', $check['check_id']);
    $this->assertSame('image', $check['check_type']);
    $this->assertSame('task', $check['object_type']);
    $this->assertSame('task_1', $check['object_id']);
    $this->assertSame('pass', $check['state']);
    $this->assertTrue($check['applicable']);
    $this->assertTrue($check['counts_toward_completion']);
    $this->assertFalse($check['blocks_publish']);
    $this->assertSame('object_image_validation', $check['source']);
    $this->assertSame('image_editor', $check['route']);
    $this->assertSame('creative', $check['resolution']);
    $this->assertNull($check['finding_code']);
    $this->assertArrayNotHasKey('canonical_source', $check['evidence']);
    $this->assertSame(1, $check['evidence']['checked']);
    $this->assertSame(1, $check['evidence']['passed']);
    $this->assertSame(0, $check['evidence']['warned']);
  }

  public function testMissingImageWarnsWithoutBlockingPublish(): void {
    $check = ImageCheckProjection::evaluate('actor', 'actor_1', [
      ['type' => 'actor', 'id' => 'actor_1'],
    ], $this->validation($this->database(TRUE)));

    $this->assertSame('image:actor:actor_1', $check['check_id']);
    $this->assertSame('warn', $check['state']);
    $this->assertTrue($check['counts_toward_completion']);
    $this->assertFalse($check['blocks_publish']);
    $this->assertSame('generated_image_missing', $check['finding_code']);
    $this->assertSame('image_editor', $check['route']);
    $this->assertStringContainsString('actor:actor_1', $check['detail']);
  }

  public function testMixedTargetsWarnAndAllPassPass(): void {
    $validation = $this->validation($this->database(), [
      'dungeoncrawler_content_rooms:room_1' => '/images/room_1.png',
    ]);
    $mixed = ImageCheckProjection::evaluate('objective', 'objective_1', [
      ['type' => 'room', 'id' => 'room_1'],
      ['type' => 'dungeon', 'id' => 'dungeon_1'],
    ], $validation);
    $this->assertSame('warn', $mixed['state']);
    $this->assertSame(2, $mixed['evidence']['checked']);
    $this->assertSame(1, $mixed['evidence']['passed']);
    $this->assertSame(1, $mixed['evidence']['warned']);
    $this->assertFalse($mixed['blocks_publish']);

    $passed = ImageCheckProjection::evaluate('objective', 'objective_1', [
      ['type' => 'room', 'id' => 'room_1'],
    ], $validation);
    $this->assertSame('pass', $passed['state']);
  }

  public function testNoTargetsIsNotApplicableAndExcludedFromDenominator(): void {
    $validation = $this->validation($this->database());
    $check = ImageCheckProjection::evaluate('task', 'abstract_task', [], $validation);

    $this->assertSame('image:task:abstract_task', $check['check_id']);
    $this->assertSame('na', $check['state']);
    $this->assertFalse($check['applicable']);
    $this->assertFalse($check['counts_toward_completion']);
    $this->assertFalse($check['blocks_publish']);
    $this->assertNull($check['finding_code']);
    $this->assertSame(100, EditorDraftStatusProjection::checkPercent([$check]));
    $this->assertSame(0, EditorDraftStatusProjection::checkCounts([$check])['total']);
  }

  public function testWarningCountsTowardCompletionAndNeverRoundsToHundred(): void {
    $validation = $this->validation($this->database(), [
      'dungeoncrawler_content_rooms:room_1' => '/images/room_1.png',
    ]);
    $pass = ImageCheckProjection::evaluate('task', 'task_1', [
      ['type' => 'room', 'id' => 'room_1'],
    ], $validation);
    $warn = ImageCheckProjection::evaluate('task', 'task_2', [
      ['type' => 'dungeon', 'id' => 'dungeon_1'],
    ], $validation);

    $this->assertSame(0, EditorDraftStatusProjection::checkPercent([$warn]));
    $this->assertSame(50, EditorDraftStatusProjection::checkPercent([$pass, $warn]));
    $this->assertSame(2, EditorDraftStatusProjection::checkCounts([$pass, $warn])['total']);
  }

  public function testDuplicateTargetsAreCheckedOnce(): void {
    $validation = $this->validation($this->database(), [
      'dungeoncrawler_content_rooms:room_1' => '/images/room_1.png',
    ]);
    $check = ImageCheckProjection::evaluate('task', 'task_1', [
      ['type' => 'room', 'id' => 'room_1', 'role' => 'scene_room'],
      ['type' => 'room', 'id' => 'room_1', 'role' => 'objective_anchor'],
      'room:room_1',
    ], $validation);

    $this->assertSame(1, $check['evidence']['checked']);
    $this->assertCount(1, $check['evidence']['targets']);
    $this->assertSame('scene_room', $check['evidence']['targets'][0]['role']);
  }

  public function testCanonicalMissingTargetIsOwnedByCanonicalCheck(): void {
    $database = $this->database(FALSE);
    $validation = $this->validation($database);

    $actor = ImageCheckProjection::evaluate('actor', 'draft_actor', [
      ['type' => 'actor', 'id' => 'draft_actor'],
    ], $validation);
    $this->assertSame('na', $actor['state']);
    $this->assertFalse($actor['counts_toward_completion']);
    $this->assertSame('canonical_target_missing', $actor['evidence']['targets'][0]['reason']);

    $task = ImageCheckProjection::evaluate('task', 'task_1', [
      ['type' => 'actor', 'id' => 'missing_actor'],
    ], $validation);
    $this->assertSame('warn', $task['state']);
    $this->assertTrue($task['counts_toward_completion']);
    $this->assertFalse($task['blocks_publish']);
  }

  public function testInstitutionTargetPassAndWarn(): void {
    $library = $this->createMock(InstitutionLibraryService::class);
    $library->method('loadByReference')->with('inst_1')->willReturn(['canonicalSlug' => 'iron-guild']);
    $library->method('loadRow')->with('iron-guild')->willReturn(['id' => 55]);
    $resolver = new ObjectImageTargetResolver($this->createMock(Connection::class), $library);

    $rows = [];
    $repository = $this->createMock(GeneratedImageRepository::class);
    $repository->method('loadImagesForObject')
      ->willReturnCallback(static function (string $table, string $object_id, mixed $campaign, mixed $slot, mixed $variant) use (&$rows): array {
        return $table === InstitutionLibraryService::TABLE && $object_id === '55'
          && $slot === 'emblem' && $variant === 'original' ? $rows : [];
      });
    $repository->method('resolveClientUrl')->willReturn('/images/emblem.png');
    $validation = new ObjectImageValidationService($repository, $resolver);

    $rows = [['id' => 1]];
    $pass = ImageCheckProjection::evaluateTarget('institution', 'inst_1', 'institution', 'inst_1', $validation);
    $this->assertSame('image:institution:inst_1', $pass['check_id']);
    $this->assertSame('pass', $pass['state']);

    $rows = [];
    $warn = ImageCheckProjection::evaluateTarget('institution', 'inst_1', 'institution', 'inst_1', $validation);
    $this->assertSame('warn', $warn['state']);
    $this->assertFalse($warn['blocks_publish']);
  }

  public function testUnavailableTargetServiceIsNotApplicableInsteadOfThrowing(): void {
    $validation = $this->validation($this->createMock(Connection::class));
    $check = ImageCheckProjection::evaluate('objective', 'objective_1', [
      ['type' => 'institution', 'id' => 'inst_1'],
    ], $validation);

    $this->assertSame('na', $check['state']);
    $this->assertFalse($check['counts_toward_completion']);
    $this->assertSame('na', $check['evidence']['targets'][0]['state']);
  }

  public function testNoServiceOrSubjectReturnsNull(): void {
    $validation = $this->validation($this->database());
    $this->assertNull(ImageCheckProjection::evaluate('task', 'task_1', [], NULL));
    $this->assertNull(ImageCheckProjection::evaluate('task', '', [], $validation));
    $this->assertNull(ImageCheckProjection::evaluateTarget('actor', 'actor_1', 'actor', 'actor_1', NULL));
    $this->assertNull(ImageCheckProjection::evaluateTarget('actor', 'actor_1', 'actor', '', $validation));
  }

  public function testInvalidSubjectIsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    ImageCheckProjection::evaluate('room', 'room_1', [], $this->validation($this->database()));
  }

}
