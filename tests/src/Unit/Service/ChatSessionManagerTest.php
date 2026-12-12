<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\ChatSessionManager;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group chat
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\ChatSessionManager
 */
class ChatSessionManagerTest extends UnitTestCase {

  /**
   * @covers ::normalizeMessageRow
   */
  public function testNormalizeMessageRowDecodesJsonAndCastsIds(): void {
    $service = (new \ReflectionClass(ChatSessionManager::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'normalizeMessageRow');
    $method->setAccessible(TRUE);

    $row = $method->invoke($service, [
      'id' => '42',
      'session_id' => '9',
      'metadata' => '{"event":"room_enter"}',
      'feed_targets' => '[1,2]',
      'message' => 'Hello',
    ]);

    $this->assertSame(42, $row['id']);
    $this->assertSame(9, $row['session_id']);
    $this->assertSame(['event' => 'room_enter'], $row['metadata']);
    $this->assertSame([1, 2], $row['feed_targets']);
    $this->assertSame('Hello', $row['message']);
  }

  /**
   * @covers ::normalizeMessageRow
   */
  public function testNormalizeMessageRowFallsBackToEmptyArraysOnInvalidJson(): void {
    $service = (new \ReflectionClass(ChatSessionManager::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'normalizeMessageRow');
    $method->setAccessible(TRUE);

    $row = $method->invoke($service, [
      'metadata' => 'not-json',
      'feed_targets' => '',
    ]);

    $this->assertSame(0, $row['id']);
    $this->assertSame(0, $row['session_id']);
    $this->assertSame([], $row['metadata']);
    $this->assertSame([], $row['feed_targets']);
  }

  public function testPostMessageWritesOneCanonicalRowWithoutFeedCopies(): void {
    $options = ['database' => ':memory:', 'prefix' => ''];
    $database = new SqliteConnection(
      SqliteConnection::open($options),
      $options,
    );
    $database->query('CREATE TABLE {dc_chat_sessions} (id INTEGER PRIMARY KEY, message_count INTEGER, last_message_at INTEGER, updated INTEGER)');
    $database->query('CREATE TABLE {dc_chat_messages} (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER, campaign_id INTEGER, speaker TEXT, speaker_type TEXT, speaker_ref TEXT, message TEXT, message_type TEXT, visibility TEXT, metadata TEXT, feed_targets TEXT, source_message_id INTEGER, created INTEGER)');
    $database->insert('dc_chat_sessions')->fields([
      'id' => 9,
      'message_count' => 0,
      'last_message_at' => 0,
      'updated' => 0,
    ])->execute();
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn($this->createMock(\Psr\Log\LoggerInterface::class));
    $service = new ChatSessionManager($database, $logger);

    $service->postMessage(
      9,
      7,
      'Narrator',
      'narrator',
      'Narrator',
      'The scene is active.',
      'scene_beat',
      'public',
      [],
      TRUE,
    );

    $rows = $database->select('dc_chat_messages', 'm')
      ->fields('m', ['feed_targets', 'source_message_id'])
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $rows);
    $this->assertSame('[]', $rows[0]['feed_targets']);
  }

}
