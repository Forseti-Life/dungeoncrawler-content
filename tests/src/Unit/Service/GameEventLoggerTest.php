<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\GameEventLogger;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;

/**
 * Tests GameEventLogger normalization and cursor behavior.
 *
 * @group dungeoncrawler_content
 * @group event_log
 */
class GameEventLoggerTest extends UnitTestCase {

  /**
   * Ensures next ID uses max existing ID and normalizes malformed payload data.
   */
  public function testLogEventsUsesMaxIdAndNormalizesData(): void {
    $logger = $this->buildLogger();
    $dungeon_data = [
      'event_log' => [
        ['id' => 3, 'type' => 'old'],
        ['id' => 10, 'type' => 'old'],
      ],
      'game_state' => [],
    ];

    $logged = $logger->logEvents($dungeon_data, [
      [
        'type' => 'strike',
        'phase' => 'encounter',
        'actor' => 123,
        'target' => 456,
        'data' => 'not-an-array',
      ],
    ]);

    $this->assertCount(1, $logged);
    $this->assertSame(11, $logged[0]['id']);
    $this->assertSame('123', $logged[0]['actor']);
    $this->assertSame('456', $logged[0]['target']);
    $this->assertSame([], $logged[0]['data']);
    $this->assertSame(11, $dungeon_data['game_state']['event_log_cursor']);
  }

  /**
   * Ensures malformed non-array events are skipped safely.
   */
  public function testLogEventsSkipsMalformedItems(): void {
    $logger = $this->buildLogger();
    $dungeon_data = [
      'event_log' => [],
      'game_state' => [],
    ];

    $logged = $logger->logEvents($dungeon_data, [
      'bad-event',
      ['type' => 'turn_start', 'phase' => 'encounter'],
    ]);

    $this->assertCount(1, $logged);
    $this->assertSame('turn_start', $logged[0]['type']);
    $this->assertSame(1, $dungeon_data['game_state']['event_log_cursor']);
  }

  public function testCommittedEventRequiresTransactionAndReturnsPersistentId(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_log} (id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, log_type TEXT, message TEXT, context TEXT, encounter_instance_id TEXT, room_id TEXT, created INTEGER)');
    $channel = $this->createMock(LoggerInterface::class);
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->with('dungeoncrawler')->willReturn($channel);
    $logger = new GameEventLogger($factory, $database);

    try {
      $logger->logCommittedEvent(7, GameEventLogger::buildEvent('actor_moved', 'campaign', 'actor-1', [
        'schema_version' => 'campaign-delta-v1',
        'idempotency_key' => 'move-1',
      ]));
      $this->fail('Committed event logging requires a transaction.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame('game_event_committed_transaction_required', $exception->getMessage());
    }

    $transaction = $database->startTransaction();
    $event = $logger->logCommittedEvent(7, GameEventLogger::buildEvent('actor_moved', 'campaign', 'actor-1', [
      'schema_version' => 'campaign-delta-v1',
      'idempotency_key' => 'move-1',
    ]));
    unset($transaction);

    $this->assertIsInt($event['id']);
    $this->assertSame($event, $logger->findCommittedEvent(7, 'move-1'));
  }

  /**
   * Builds a logger service with mocked Drupal logger dependencies.
   */
  protected function buildLogger(): GameEventLogger {
    $channel = $this->createMock(LoggerInterface::class);
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->with('dungeoncrawler')->willReturn($channel);

    return new GameEventLogger($factory);
  }

}
