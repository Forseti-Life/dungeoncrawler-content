<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\DungeonStateService;
use Drupal\dungeoncrawler_content\Service\StateValidationService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Exercises dungeon state persistence against stored dungeon data.
 *
 * @group dungeoncrawler_content
 */
class DungeonStatePersistenceIntegrityTest extends TestCase {

  /**
   * Saving state preserves embedded snapshot numeric types and room chat.
   */
  public function testStateSavePreservesStoredSnapshotAndChat(): void {
    [$service, $db] = $this->fixture('{"rooms":[{"chat":[{"message":"Hello"}],"items":[{"definition_snapshot":{"payload":{"ratio":1.0,"count":1}}}]}],"state_meta":{"version":1}}');
    $result = $service->setState('dungeon', ['rooms_explored' => 1], 1, 1);
    $saved = json_decode($db->query('SELECT dungeon_data FROM {dc_campaign_dungeons}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(2, $result['version']);
    $this->assertSame('Hello', $saved['rooms'][0]['chat'][0]['message']);
    $this->assertSame(1.0, $saved['rooms'][0]['items'][0]['definition_snapshot']['payload']['ratio']);
    $this->assertSame(1, $saved['rooms'][0]['items'][0]['definition_snapshot']['payload']['count']);
  }

  /**
   * Invalid stored data must not be replaced by a success-shaped empty object.
   *
   * @dataProvider invalidPayloads
   */
  public function testInvalidStoredPayloadFailsWithoutMutation(string $payload): void {
    [$service, $db] = $this->fixture($payload);
    try {
      $service->setState('dungeon', ['rooms_explored' => 1], NULL, 1);
      $this->fail('Invalid stored dungeon data must not be overwritten.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('dungeon_state_payload_invalid:1:dungeon', $exception->getMessage());
    }
    $this->assertSame($payload, $db->query('SELECT dungeon_data FROM {dc_campaign_dungeons}')->fetchField());
  }

  /**
   * Stored dungeon payloads must be valid JSON objects.
   */
  public static function invalidPayloads(): array {
    return [['{'], ['null'], ['[]']];
  }

  /**
   * Invalid JSON in a new state cannot be written.
   */
  public function testInvalidStateEncodingFailsWithoutMutation(): void {
    $payload = '{"state_meta":{"version":1}}';
    [$service, $db] = $this->fixture($payload);
    try {
      $service->setState('dungeon', ['dungeonId' => "\xff"], 1, 1);
      $this->fail('Invalid state must not be written.');
    }
    catch (\JsonException $exception) {
      $this->assertNotSame('', $exception->getMessage());
    }
    $this->assertSame($payload, $db->query('SELECT dungeon_data FROM {dc_campaign_dungeons}')->fetchField());
  }

  /**
   * Creates the stored dungeon and the state authority.
   */
  private function fixture(string $payload): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_dungeons} (campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, created INTEGER, updated INTEGER, name TEXT, description TEXT, theme TEXT)');
    $db->insert('dc_campaign_dungeons')->fields([
      'campaign_id' => 1,
      'dungeon_id' => 'dungeon',
      'dungeon_data' => $payload,
      'created' => 1,
      'updated' => 1,
      'name' => 'Dungeon',
      'description' => '',
      'theme' => '',
    ])->execute();
    $logger = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger->method('get')->willReturn(new NullLogger());
    $validation = $this->createMock(StateValidationService::class);
    $validation->method('normalizeDungeonState')->willReturnArgument(0);
    $validation->method('validateDungeonState')->willReturn(['valid' => TRUE]);
    return [new DungeonStateService($db, $logger, $validation), $db];
  }

}
