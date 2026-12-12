<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\GmSubsystem\GmTranscriptPersistencePipeline;
use Drupal\dungeoncrawler_content\Service\RoomRuntimeStateStore;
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
    [$service, $db] = $this->fixture();
    $result = $this->persist($service, $this->payload());
    $saved = json_decode($db->query('SELECT room_state FROM {dc_campaign_room_runtime_state}')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $snapshot = $saved['items'][0]['definition_snapshot']['payload'];
    $this->assertSame(1.0, $snapshot['ratio']);
    $this->assertSame(1, $snapshot['count']);
    $this->assertSame('Welcome.', $saved['chat'][0]['message']);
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
    [$service, $db] = $this->fixture();
    $payload = $this->payload();
    $payload['invalid'] = "\xff";
    try {
      $this->persist($service, $payload);
      $this->fail('Invalid dungeon JSON must fail before persistence.');
    }
    catch (\JsonException $exception) {
      $this->assertNotSame('', $exception->getMessage());
    }
    $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM {dc_campaign_room_runtime_state}')->fetchField());
  }

  /**
   * Creates the transcript persistence fixture.
   */
  private function fixture(): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_room_runtime_state} (campaign_id INTEGER, room_id TEXT, room_state TEXT, created INTEGER, updated INTEGER)');
    return [new GmTranscriptPersistencePipeline(new RoomRuntimeStateStore($db)), $db];
  }

  /**
   * Creates a dungeon containing a numeric snapshot.
   */
  private function payload(): array {
    return [
      'rooms' => [[
        'room_id' => 'room',
        'gameplay_state' => [
          'items' => [['definition_snapshot' => ['payload' => ['ratio' => 1.0, 'count' => 1]]]],
        ],
        'chat' => [],
      ],
      ],
    ];
  }

  /**
   * Persists a representative GM reply.
   */
  private function persist(GmTranscriptPersistencePipeline $service, array $payload): array {
    return $service->persistVisibleReply(
      1, 'room', 0, $payload, [[
        'message' => 'Hello',
        'type' => 'player',
        'sensory_scope' => [
          'schema_version' => 'room-chat-sensory-scope-v1',
          'delivery' => 'physical',
          'audience_actor_ids' => ['pc-1'],
          'audience_character_ids' => [42],
        ],
      ]],
      'Welcome.', [], [], [], FALSE, 10,
      static fn(): array => [],
    );
  }

}
