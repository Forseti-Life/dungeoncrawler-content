<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CanonicalDefinitionService;
use Drupal\dungeoncrawler_content\Service\Definition\DefinitionSchemaValidator;
use Drupal\dungeoncrawler_content\Service\DungeonEditorService;
use Drupal\dungeoncrawler_content\Service\RoomEditorService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 */
class EditorVersionSelectionTest extends UnitTestCase {

  public function testLatestAccessibleActiveDraftWinsAcrossEditors(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $db = new Connection(Connection::open($options), $options);
    foreach (['room', 'dungeon'] as $family) {
      $db->query("CREATE TABLE {dungeoncrawler_content_{$family}_editor_drafts}
        (id INTEGER PRIMARY KEY, draft_id TEXT, {$family}_id TEXT, base_version_id TEXT, revision INTEGER,
         status TEXT, {$family}_payload TEXT, created_by INTEGER, updated_by INTEGER, updated_at INTEGER)");
      foreach ([
        ['old-owned', 'active', 7, 10],
        ['newer-owned', 'active', 7, 10],
        ['new-other', 'active', 9, 20],
        ['closed-newest', 'published', 7, 30],
      ] as [$id, $status, $owner, $updated]) {
        $db->insert("dungeoncrawler_content_{$family}_editor_drafts")->fields([
          'draft_id' => $id, "{$family}_id" => 'original-object',
          'base_version_id' => 'publication', 'revision' => 1,
          'status' => $status, "{$family}_payload" => '{"name":"Original object"}',
          'created_by' => $owner, 'updated_by' => $owner, 'updated_at' => $updated,
        ])->execute();
      }
    }
    foreach ([FALSE => 'newer-owned', TRUE => 'new-other'] as $privileged => $expected) {
      $account = $this->createMock(AccountProxyInterface::class);
      $account->method('id')->willReturn(7);
      $account->method('hasPermission')->willReturn((bool) $privileged);
      $definitions = $this->createMock(CanonicalDefinitionService::class);
      $uuid = $this->createMock(UuidInterface::class);
      foreach ([
        new RoomEditorService($db, $account, $uuid, $definitions),
        new DungeonEditorService($db, $account, $uuid, new DefinitionSchemaValidator(), $definitions),
      ] as $editor) {
        $this->assertSame($expected, $editor->latestAccessibleDraftId('original-object'));
        $this->assertNull($editor->latestAccessibleDraftId('not-authored'));
      }
    }
  }

  public function testRoomOpenAndValidationUseTheSameSelectedDraft(): void {
    $editor = $this->getMockBuilder(RoomEditorService::class)->disableOriginalConstructor()
      ->onlyMethods(['latestAccessibleDraftId', 'getDraft', 'validateDraft', 'summarizeDraftState', 'publishedRoom'])
      ->getMock();
    $editor->method('latestAccessibleDraftId')->with('original-room')->willReturn('newest-draft');
    $draft = ['draft_id' => 'newest-draft', 'room' => ['name' => 'Current draft']];
    $editor->method('getDraft')->with('newest-draft')->willReturn($draft);
    $editor->method('validateDraft')->willReturn([
      'is_valid' => FALSE, 'counts' => ['error' => 1, 'warning' => 0],
      'findings' => [['code' => 'original-draft-error']],
    ]);
    $editor->method('summarizeDraftState')->willReturn(['completion_percent' => 60]);
    $editor->expects($this->never())->method('publishedRoom');
    $this->assertSame($draft, $editor->openRoom('original-room'));
    $status = $editor->validationStatus('original-room');
    $this->assertFalse($status['valid']);
    $this->assertSame('newest-draft', $status['draft_id']);
    $this->assertSame('active_draft', $status['source']);
  }

  public function testDungeonValidationDoesNotMaskAnInvalidDraftWithPublication(): void {
    $editor = $this->getMockBuilder(DungeonEditorService::class)->disableOriginalConstructor()
      ->onlyMethods(['latestAccessibleDraftId', 'getDraft', 'validateDraft', 'summarizeDraftState'])
      ->getMock();
    $editor->method('latestAccessibleDraftId')->with('original-dungeon')->willReturn('newest-draft');
    $editor->method('getDraft')->with('newest-draft')->willReturn(['dungeon' => ['name' => 'Draft dungeon']]);
    $editor->method('validateDraft')->willReturn([
      'is_valid' => FALSE, 'counts' => ['error' => 1, 'warning' => 0],
      'findings' => [['code' => 'original-draft-error']],
    ]);
    $editor->method('summarizeDraftState')->willReturn(['completion_percent' => 60]);
    $status = $editor->validationStatus('original-dungeon');
    $this->assertFalse($status['valid']);
    $this->assertSame('newest-draft', $status['draft_id']);
    $this->assertSame('active_draft', $status['source']);
  }

  public function testDungeonOpenUsesTheSameNewestDraftAsValidation(): void {
    $editor = $this->getMockBuilder(DungeonEditorService::class)->disableOriginalConstructor()
      ->onlyMethods(['latestAccessibleDraftId', 'syncPublishedRoomPins'])->getMock();
    $editor->expects($this->once())->method('latestAccessibleDraftId')
      ->with('original-dungeon')->willReturn('newest-draft');
    $draft = ['draft_id' => 'newest-draft', 'dungeon' => ['name' => 'Current draft']];
    $editor->expects($this->once())->method('syncPublishedRoomPins')
      ->with('newest-draft')->willReturn($draft);
    $this->assertSame($draft, $editor->openDungeon('original-dungeon'));
  }

  public function testDungeonWithoutDraftUsesCurrentPublication(): void {
    [, $editor] = $this->publishedDungeonFixture();
    $editor->method('latestAccessibleDraftId')->willReturn(NULL);
    $editor->expects($this->never())->method('getDraft');
    $status = $editor->validationStatus('original-dungeon');
    $this->assertSame('published', $status['source']);
    $this->assertSame('Current publication', $status['name']);
  }

  /**
   * Builds a database with two independently pinned dungeon versions.
   */
  private function publishedDungeonFixture(): array {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeons} (dungeon_id TEXT COLLATE NOCASE, published_version_id TEXT)');
    $db->query('CREATE TABLE {dungeoncrawler_content_dungeon_versions} (dungeon_id TEXT COLLATE NOCASE, version_id TEXT COLLATE NOCASE, published_at INTEGER, dungeon_payload TEXT, payload_hash TEXT)');
    $old = 'aaaaaaaa-0000-4000-8000-000000000001';
    $current = 'aaaaaaaa-0000-4000-8000-000000000002';
    $db->insert('dungeoncrawler_content_dungeons')->fields([
      'dungeon_id' => 'original-dungeon',
      'published_version_id' => $current,
    ])->execute();
    foreach ([$old => 'Old publication', $current => 'Current publication'] as $id => $name) {
      $payload = json_encode(['dungeon_id' => 'original-dungeon', 'name' => $name], JSON_THROW_ON_ERROR);
      $db->insert('dungeoncrawler_content_dungeon_versions')->fields([
        'dungeon_id' => 'original-dungeon',
        'version_id' => $id,
        'published_at' => 1,
        'dungeon_payload' => $payload,
        'payload_hash' => hash('sha256', $payload),
      ])->execute();
    }
    $editor = $this->getMockBuilder(DungeonEditorService::class)->setConstructorArgs([
      $db, $this->createMock(AccountProxyInterface::class), $this->createMock(UuidInterface::class),
      new DefinitionSchemaValidator(), $this->createMock(CanonicalDefinitionService::class),
    ])->onlyMethods(['latestAccessibleDraftId', 'validateAggregate', 'summarizeDraftState', 'getDraft'])->getMock();
    $editor->method('validateAggregate')->willReturn([
      'is_valid' => TRUE,
      'counts' => ['error' => 0, 'warning' => 0],
      'findings' => [],
    ]);
    $editor->method('summarizeDraftState')->willReturn(['completion_percent' => 100]);
    return [$db, $editor, $old, $current];
  }

  /**
   * Tests that a pinned status does not follow drafts or newer publications.
   */
  public function testExactDungeonStatusIgnoresDraftAndCurrentVersion(): void {
    [, $editor, $old] = $this->publishedDungeonFixture();
    $editor->expects($this->never())->method('latestAccessibleDraftId');
    $editor->expects($this->never())->method('getDraft');
    $status = $editor->validationStatusForPublishedVersion('original-dungeon', $old);
    $this->assertSame('pinned_version', $status['source']);
    $this->assertSame($old, $status['version_id']);
    $this->assertSame('Old publication', $status['name']);
  }

  /**
   * Tests integrity, publication state and exact identity checks.
   */
  public function testExactDungeonStatusRejectsDamagedOrAmbiguousPins(): void {
    foreach (['tampered', 'unpublished', 'version_case', 'dungeon_case', 'duplicate', 'payload_identity', 'missing'] as $case) {
      [$db, $editor, $old] = $this->publishedDungeonFixture();
      $dungeon_id = 'original-dungeon';
      $version_id = $old;
      if ($case === 'tampered') {
        $db->update('dungeoncrawler_content_dungeon_versions')->fields(['dungeon_payload' => '{}'])->condition('version_id', $old)->execute();
      }
      elseif ($case === 'unpublished') {
        $db->update('dungeoncrawler_content_dungeon_versions')->fields(['published_at' => 0])->condition('version_id', $old)->execute();
      }
      elseif ($case === 'version_case') {
        $version_id = strtoupper($old);
      }
      elseif ($case === 'dungeon_case') {
        $db->update('dungeoncrawler_content_dungeons')->fields(['dungeon_id' => 'Original-dungeon'])->condition('dungeon_id', $dungeon_id)->execute();
      }
      elseif ($case === 'duplicate') {
        $db->query('INSERT INTO {dungeoncrawler_content_dungeon_versions} SELECT * FROM {dungeoncrawler_content_dungeon_versions} WHERE version_id = :version', [':version' => $old]);
      }
      elseif ($case === 'payload_identity') {
        $payload = '{"dungeon_id":"other"}';
        $db->update('dungeoncrawler_content_dungeon_versions')->fields([
          'dungeon_payload' => $payload,
          'payload_hash' => hash('sha256', $payload),
        ])->condition('version_id', $old)->execute();
      }
      else {
        $version_id = 'bbbbbbbb-0000-4000-8000-000000000001';
      }
      try {
        $editor->validationStatusForPublishedVersion($dungeon_id, $version_id);
        $this->fail("Expected {$case} to be rejected.");
      }
      catch (\RuntimeException $exception) {
        $this->assertStringStartsWith('published_dungeon_', $exception->getMessage(), $case);
      }
    }
  }

  /**
   * Tests shared room loading rejects bad pins for both editors.
   */
  public function testPublishedRoomLoadingRejectsDamagedOrAmbiguousPins(): void {
    foreach (['valid', 'missing', 'tampered', 'unpublished', 'version_case', 'duplicate', 'payload_identity'] as $case) {
      $options = ['database' => ':memory:', 'prefix' => ''];
      $db = new Connection(Connection::open($options), $options);
      $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT COLLATE NOCASE, room_id TEXT, published_at INTEGER, room_payload TEXT, payload_hash TEXT)');
      $version = 'aaaaaaaa-0000-4000-8000-000000000001';
      $payload = '{"room_id":"room","name":"Published"}';
      $db->insert('dungeoncrawler_content_room_versions')->fields([
        'version_id' => $version,
        'room_id' => 'room',
        'published_at' => 1,
        'room_payload' => $payload,
        'payload_hash' => hash('sha256', $payload),
      ])->execute();
      $requested = $version;
      if ($case === 'missing') {
        $requested = 'bbbbbbbb-0000-4000-8000-000000000001';
      }
      elseif ($case === 'version_case') {
        $requested = strtoupper($version);
      }
      elseif ($case === 'tampered') {
        $db->update('dungeoncrawler_content_room_versions')->fields(['room_payload' => '{}'])->execute();
      }
      elseif ($case === 'unpublished') {
        $db->update('dungeoncrawler_content_room_versions')->fields(['published_at' => 0])->execute();
      }
      elseif ($case === 'duplicate') {
        $db->query('INSERT INTO {dungeoncrawler_content_room_versions} SELECT * FROM {dungeoncrawler_content_room_versions}');
      }
      elseif ($case === 'payload_identity') {
        $bad_payload = '{"room_id":"other"}';
        $db->update('dungeoncrawler_content_room_versions')->fields([
          'room_payload' => $bad_payload,
          'payload_hash' => hash('sha256', $bad_payload),
        ])->execute();
      }
      $account = $this->createMock(AccountProxyInterface::class);
      $uuid = $this->createMock(UuidInterface::class);
      $definitions = $this->createMock(CanonicalDefinitionService::class);
      $room_editor = new RoomEditorService($db, $account, $uuid, $definitions);
      $dungeon_editor = new DungeonEditorService($db, $account, $uuid, new DefinitionSchemaValidator(), $definitions);
      foreach ([
        static fn() => $room_editor->publishedVersionPayload($requested),
        static fn() => $dungeon_editor->roomVersion($requested),
      ] as $load) {
        if ($case === 'valid') {
          $this->assertSame('room', $load()['room_id']);
        }
        elseif ($case === 'missing') {
          $this->assertNull($load());
        }
        else {
          try {
            $load();
            $this->fail("Expected {$case} to be rejected.");
          }
          catch (\RuntimeException $exception) {
            $this->assertStringStartsWith('published_room_', $exception->getMessage(), $case);
          }
        }
      }
    }
  }

  /**
   * A published room status cannot use another room's exact version.
   */
  public function testRoomPinnedStatusRejectsWrongRoom(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT, room_id TEXT, published_at INTEGER, room_payload TEXT, payload_hash TEXT)');
    $version = 'aaaaaaaa-0000-4000-8000-000000000001';
    $payload = '{"room_id":"other-room"}';
    $db->insert('dungeoncrawler_content_room_versions')->fields([
      'version_id' => $version,
      'room_id' => 'other-room',
      'published_at' => 1,
      'room_payload' => $payload,
      'payload_hash' => hash('sha256', $payload),
    ])->execute();
    $editor = new RoomEditorService(
      $db,
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(UuidInterface::class),
      $this->createMock(CanonicalDefinitionService::class),
    );
    $this->expectExceptionMessage('room_version_identity_mismatch');
    $editor->validationStatusForPublishedVersion('room', $version);
  }

  /**
   * Current room pointers must resolve to the exact room and version.
   */
  public function testPublishedRoomRejectsInvalidCurrentPointers(): void {
    foreach (['valid', 'no_publication', 'wrong_room', 'missing_version', 'room_case', 'duplicate'] as $case) {
      $options = ['database' => ':memory:', 'prefix' => ''];
      $db = new Connection(Connection::open($options), $options);
      $db->query('CREATE TABLE {dungeoncrawler_content_rooms} (room_id TEXT COLLATE NOCASE, published_version_id TEXT)');
      $db->query('CREATE TABLE {dungeoncrawler_content_room_versions} (version_id TEXT, room_id TEXT, published_at INTEGER, room_payload TEXT, payload_hash TEXT)');
      $version = 'aaaaaaaa-0000-4000-8000-000000000001';
      $db->insert('dungeoncrawler_content_rooms')->fields([
        'room_id' => $case === 'room_case' ? 'Room' : 'room',
        'published_version_id' => $case === 'no_publication' ? NULL : $version,
      ])->execute();
      if ($case === 'duplicate') {
        $db->query('INSERT INTO {dungeoncrawler_content_rooms} SELECT * FROM {dungeoncrawler_content_rooms}');
      }
      if ($case !== 'missing_version') {
        $source_room = $case === 'wrong_room' ? 'other' : 'room';
        $payload = json_encode(['room_id' => $source_room], JSON_THROW_ON_ERROR);
        $db->insert('dungeoncrawler_content_room_versions')->fields([
          'version_id' => $version,
          'room_id' => $source_room,
          'published_at' => 1,
          'room_payload' => $payload,
          'payload_hash' => hash('sha256', $payload),
        ])->execute();
      }
      $editor = new RoomEditorService(
        $db,
        $this->createMock(AccountProxyInterface::class),
        $this->createMock(UuidInterface::class),
        $this->createMock(CanonicalDefinitionService::class),
      );
      if ($case === 'valid') {
        $this->assertSame('room', $editor->publishedRoom('room')['room_id']);
      }
      elseif ($case === 'no_publication') {
        $this->assertNull($editor->publishedRoom('room'));
      }
      else {
        try {
          $editor->publishedRoom('room');
          $this->fail("Expected {$case} to be rejected.");
        }
        catch (\RuntimeException $exception) {
          $this->assertStringStartsWith('published_room_', $exception->getMessage(), $case);
        }
      }
    }
  }

  public function testRoomValidationUsesPublicationWhenNoDraftExists(): void {
    $editor = $this->getMockBuilder(RoomEditorService::class)->disableOriginalConstructor()
      ->onlyMethods(['latestAccessibleDraftId', 'publishedRoom', 'validatePublishedPayload', 'summarizeDraftState', 'getDraft'])
      ->getMock();
    $editor->method('latestAccessibleDraftId')->with('original-room')->willReturn(NULL);
    $editor->expects($this->never())->method('getDraft');
    $editor->expects($this->once())->method('publishedRoom')->with('original-room')
      ->willReturn(['name' => 'Current publication']);
    $editor->method('validatePublishedPayload')->willReturn([
      'is_valid' => TRUE, 'counts' => ['error' => 0, 'warning' => 0], 'findings' => [],
    ]);
    $editor->method('summarizeDraftState')->willReturn(['completion_percent' => 100]);
    $status = $editor->validationStatus('original-room');
    $this->assertSame('published', $status['source']);
    $this->assertTrue($status['valid']);
    $this->assertSame('Current publication', $status['name']);
  }

}
