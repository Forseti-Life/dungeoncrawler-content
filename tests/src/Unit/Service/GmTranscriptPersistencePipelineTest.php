<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\AiSessionManager;
use Drupal\dungeoncrawler_content\Service\GmSubsystem\GmTranscriptPersistencePipeline;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use PHPUnit\Framework\TestCase;

/**
 * GM transcript persistence preserves existing dungeon data.
 *
 * @group dungeoncrawler_content
 */
class GmTranscriptPersistencePipelineTest extends TestCase {

  /**
   * Checks that saving a reply preserves snapshot values and types.
   */
  public function testReplyPreservesCapturedNumericTypes(): void {
    [$service, $db, $sessions] = $this->fixture();
    $sessions->expects($this->exactly(2))->method('appendMessage');
    $result = $this->persist($service, $this->payload());
    $saved = json_decode($db->query('SELECT dungeon_data FROM {dc_campaign_maps}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $snapshot = $saved['rooms'][0]['items'][0]['definition_snapshot']['payload'];
    $this->assertSame(1.0, $snapshot['ratio']);
    $this->assertSame(1, $snapshot['count']);
    $this->assertSame('Welcome.', $saved['rooms'][0]['chat'][0]['message']);
    $this->assertSame(1, $result['gm_message']['sequence_index']);
    $this->assertSame(
      'room-chat-sensory-scope-v1',
      $result['gm_message']['sensory_scope']['schema_version']
    );
  }

  /**
   * Invalid input must not write a reply or session messages.
   */
  public function testInvalidEncodingDoesNotPersistOrAppendMessages(): void {
    [$service, $db, $sessions] = $this->fixture();
    $sessions->expects($this->never())->method('appendMessage');
    $payload = $this->payload();
    $payload['invalid'] = "\xff";
    try {
      $this->persist($service, $payload);
      $this->fail('Invalid dungeon JSON must fail before persistence.');
    }
    catch (\JsonException $exception) {
      $this->assertNotSame('', $exception->getMessage());
    }
    $this->assertSame('{}', $db->query('SELECT dungeon_data FROM {dc_campaign_maps}')->fetchField());
  }

  /**
   * Creates the transcript persistence fixture.
   */
  private function fixture(): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    $db->insert('dc_campaign_maps')->fields([
      'campaign_id' => 1,
      'dungeon_id' => 'dungeon',
      'dungeon_data' => '{}',
    ])->execute();
    $sessions = $this->createMock(AiSessionManager::class);
    return [new GmTranscriptPersistencePipeline($db, $sessions), $db, $sessions];
  }

  /**
   * Creates a dungeon containing a numeric snapshot.
   */
  private function payload(): array {
    return [
      'rooms' => [[
        'chat' => [],
        'items' => [['definition_snapshot' => ['payload' => ['ratio' => 1.0, 'count' => 1]]]],
      ],
      ],
    ];
  }

  /**
   * Persists a representative GM reply.
   */
  private function persist(GmTranscriptPersistencePipeline $service, array $payload): array {
    return $service->persistVisibleReply(
      1, 'dungeon', 'room', 0, $payload, [[
        'message' => 'Hello',
        'type' => 'player',
        'sensory_scope' => [
          'schema_version' => 'room-chat-sensory-scope-v1',
          'delivery' => 'physical',
          'audience_actor_ids' => ['pc-1'],
          'audience_character_ids' => [42],
        ],
      ]], 'session',
      'Welcome.', 'Welcome.', [], [], [], FALSE, 10,
      static fn(): array => [], static function (): void {},
    );
  }

}
