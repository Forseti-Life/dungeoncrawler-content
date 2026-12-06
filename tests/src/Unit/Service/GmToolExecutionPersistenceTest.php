<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\dungeoncrawler_content\Service\CampaignAuthorizationService;
use Drupal\dungeoncrawler_content\Service\GameCoordinatorService;
use Drupal\dungeoncrawler_content\Service\GmToolExecutionService;
use Drupal\dungeoncrawler_content\Service\H3ProjectionQueueService;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use PHPUnit\Framework\TestCase;

/**
 * Tests dungeon persistence through GM tool execution.
 *
 * @group dungeoncrawler_content
 */
class GmToolExecutionPersistenceTest extends TestCase {

  /**
   * A GM room patch must not alter embedded numeric snapshot values.
   */
  public function testRoomMutationPreservesSnapshotNumericTypes(): void {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $db->query('CREATE TABLE {dc_campaign_dungeons} (id INTEGER PRIMARY KEY, campaign_id INTEGER, dungeon_id TEXT, dungeon_data TEXT, updated INTEGER)');
    $db->insert('dc_campaign_dungeons')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'dungeon_id' => 'dungeon',
      'dungeon_data' => '{"rooms":[{"room_id":"room","items":[{"definition_snapshot":{"payload":{"ratio":1.0,"count":1}}}]}]}',
      'updated' => 1,
    ])->execute();
    $queue = $this->createMock(H3ProjectionQueueService::class);
    $queue->expects($this->once())->method('provisionLaunchSliceNow')
      ->with(1, 'dungeon', ['room'])->willReturn([]);
    $service = new class(
      $db,
      $this->createMock(GameCoordinatorService::class),
      $this->createMock(AccountProxyInterface::class),
      $queue,
      $this->createMock(CampaignAuthorizationService::class),
    ) extends GmToolExecutionService {

      /**
       * Supplies a test principal without requiring authentication.
       */
      protected function assertGmAuthority(int $campaign_id, array $context): array {
        return [];
      }

      /**
       * Omits audit storage from this persistence fixture.
       */
      protected function recordMutationAudit(int $campaign_id, string $tool, string $operation, string $target_table, array $principal, string $ownership_domain, string $correlation_id, string $payload_hash, string $before_hash, string $after_hash): void {}

    };
    $result = $service->execute('modify_room_state', [
      'campaign_id' => 1,
      'ownership_domain' => 'dungeon_blob',
      'correlation_id' => 'test',
      'room_id' => 'room',
      'patch' => ['description' => 'Updated'],
    ]);
    $saved = json_decode($db->query('SELECT dungeon_data FROM {dc_campaign_dungeons} WHERE id = 1')->fetchField(), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertTrue($result['success']);
    $this->assertSame('Updated', $saved['rooms'][0]['description']);
    $this->assertSame(1.0, $saved['rooms'][0]['items'][0]['definition_snapshot']['payload']['ratio']);
    $this->assertSame(1, $saved['rooms'][0]['items'][0]['definition_snapshot']['payload']['count']);
  }

}
