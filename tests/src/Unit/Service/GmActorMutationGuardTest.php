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
 * Exercises generic GM mutation guards with actual campaign rows.
 *
 * @group dungeoncrawler_content
 */
class GmActorMutationGuardTest extends TestCase {

  /**
   * Generic tools cannot mutate uncomposed inputs.
   *
   * @dataProvider guardedTools
   */
  public function testGenericToolsRejectBoundActors(string $tool, array $payload): void {
    [$service, $db] = $this->fixture();
    $this->bindActor($db);
    $before = $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 1')->fetchField();
    try {
      $service->execute($tool, $payload + ['campaign_id' => 1, 'correlation_id' => 'test']);
      $this->fail('A generic tool must not mutate uncomposed actor inputs.');
    }
    catch (\LogicException $exception) {
      $this->assertSame('storyline_actor_inventory_composition_unavailable:1', $exception->getMessage());
    }
    $this->assertFalse($db->inTransaction());
    $this->assertSame($before, $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 1')->fetchField());
    $this->assertSame('original', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 1')->fetchField());
  }

  /**
   * Generic tools and equivalent indirect patch paths.
   */
  public static function guardedTools(): array {
    return [
      ['modify_campaign_character_instance', [
        'ownership_domain' => 'normalized_tables',
        'where' => ['id' => 1],
        'fields' => ['name' => 'changed'],
      ],
      ],
      ['modify_campaign_item_instances', [
        'ownership_domain' => 'normalized_tables',
        'where' => ['id' => 1],
        'fields' => ['name' => 'changed'],
      ],
      ],
      ['modify_campaign_room_state', [
        'ownership_domain' => 'normalized_tables',
        'where' => ['id' => 1],
        'fields' => ['name' => 'changed'],
      ],
      ],
      ['query_campaign_database', [
        'ownership_domain' => 'normalized_tables',
        'target_table' => 'dc_campaign_characters',
        'filters' => ['id' => 1],
      ],
      ],
      ['query_campaign_database', [
        'ownership_domain' => 'normalized_tables',
        'target_table' => ' dc_campaign_characters ',
        'filters' => ['id' => 1],
      ],
      ],
      ['query_campaign_database', [
        'ownership_domain' => 'normalized_tables',
        'target_table' => 'dc_campaign_item_instances',
        'filters' => ['id' => 1],
      ],
      ],
      ['query_campaign_database', [
        'ownership_domain' => 'normalized_tables',
        'target_table' => 'dc_campaign_districts',
        'filters' => ['id' => 1],
      ],
      ],
      ['modify_actor_state', [
        'ownership_domain' => 'dungeon_blob',
        'actor_id' => 'actor',
        'patch' => ['name' => 'changed'],
      ],
      ],
      ['modify_inventory', ['ownership_domain' => 'dungeon_blob', 'actor_id' => 'actor', 'inventory' => []]],
      ['modify_room_state', ['ownership_domain' => 'dungeon_blob', 'room_id' => 'room', 'patch' => ['items' => []]]],
      ['modify_dungeon_state', ['ownership_domain' => 'dungeon_blob', 'patch' => ['entities' => []]]],
      ['modify_dungeon_state', ['ownership_domain' => 'dungeon_blob', 'patch' => ['hex_map' => ['rooms' => []]]]],
      ['modify_world_flag', ['ownership_domain' => 'dungeon_blob', 'flag_path' => ' . rooms.0.items', 'value' => []]],
      ['modify_world_flag', ['ownership_domain' => 'dungeon_blob', 'flag_path' => 'hex_map.rooms', 'value' => []]],
    ];
  }

  /**
   * A marker without a binding remains a blocking integrity failure.
   */
  public function testOrphanedMarkerBlocksMutation(): void {
    [$service, $db] = $this->fixture();
    $db->update('dc_campaign_characters')->fields(['state_data' => '{"storyline_actor_source_hash":"forged"}'])
      ->condition('id', 1)->execute();
    $this->expectExceptionMessage('storyline_actor_inventory_composition_unavailable:1');
    $service->execute('modify_inventory', [
      'campaign_id' => 1,
      'correlation_id' => 'test',
      'ownership_domain' => 'dungeon_blob',
      'actor_id' => 'actor',
      'inventory' => [],
    ]);
  }

  /**
   * Source markers cannot be injected into raw writes.
   *
   * @dataProvider markerWrites
   */
  public function testGenericCharacterWritesCannotCreateMarker(string $part, mixed $state): void {
    [$service, $db] = $this->fixture();
    try {
      $service->execute('modify_campaign_character_instance', [
        'campaign_id' => 1,
        'correlation_id' => 'test',
        'ownership_domain' => 'normalized_tables',
        'where' => ['id' => 1],
        'fields' => ['name' => 'changed'],
        $part => ['STATE_DATA' => $state],
      ]);
      $this->fail('Raw writes cannot forge a source binding marker.');
    }
    catch (\DomainException $exception) {
      $this->assertSame('storyline_actor_binding_marker_write_forbidden', $exception->getMessage());
    }
    $this->assertSame('{}', $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 1')->fetchField());
  }

  /**
   * Both raw and structured marker inputs must be rejected.
   */
  public static function markerWrites(): array {
    return [
      ['fields', ['storyline_actor_source_hash' => str_repeat('a', 64)]],
      ['fields', '{"storyline_actor_source_hash":"forged"}'],
      ['keys', ['storyline_actor_source_hash' => 'forged']],
    ];
  }

  /**
   * Unbound campaigns continue to use their existing generic mutation path.
   */
  public function testUnboundCampaignRemainsEditableEvenWhenAnotherIsBound(): void {
    [$service, $db] = $this->fixture();
    $this->bindActor($db);
    $db->insert('dc_campaign_characters')->fields([
      'id' => 2,
      'campaign_id' => 2,
      'name' => 'original',
      'state_data' => '{}',
    ])->execute();
    $result = $service->execute('modify_campaign_character_instance', [
      'campaign_id' => 2,
      'correlation_id' => 'test',
      'ownership_domain' => 'normalized_tables',
      'where' => ['id' => 2],
      'fields' => ['name' => 'changed'],
    ]);
    $this->assertTrue($result['success']);
    $this->assertSame('changed', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 2')->fetchField());
    $this->assertSame('original', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 1')->fetchField());
  }

  /**
   * Legacy campaigns without the binding table retain their existing path.
   */
  public function testLegacyCampaignWithoutBindingStorageRemainsEditable(): void {
    [$service, $db] = $this->fixture();
    $db->schema()->dropTable('dc_storyline_actor_source_bindings');
    $service->execute('modify_campaign_character_instance', [
      'campaign_id' => 1,
      'correlation_id' => 'test',
      'ownership_domain' => 'normalized_tables',
      'where' => ['id' => 1],
      'fields' => ['name' => 'changed'],
    ]);
    $this->assertSame('changed', $db->query('SELECT name FROM {dc_campaign_characters} WHERE id = 1')->fetchField());
  }

  /**
   * Legacy character queries still return their normal result.
   */
  public function testUnboundCharacterQueryStillWorks(): void {
    [$service] = $this->fixture();
    $result = $service->execute('query_campaign_database', [
      'campaign_id' => 1,
      'correlation_id' => 'test',
      'ownership_domain' => 'normalized_tables',
      'target_table' => 'dc_campaign_characters',
      'filters' => ['id' => 1],
      'fields' => ['id', 'name'],
    ]);
    $this->assertSame('original', $result['rows'][0]['name']);
  }

  /**
   * Malformed raw character state is rejected before mutation.
   */
  public function testMalformedIncomingStateCannotBypassMarkerCheck(): void {
    [$service, $db] = $this->fixture();
    try {
      $service->execute('modify_campaign_character_instance', [
        'campaign_id' => 1,
        'correlation_id' => 'test',
        'ownership_domain' => 'normalized_tables',
        'where' => ['id' => 1],
        'fields' => ['state_data' => '{"broken"'],
      ]);
      $this->fail('Malformed character state must not be written.');
    }
    catch (\UnexpectedValueException $exception) {
      $this->assertSame('storyline_actor_binding_marker_data_invalid', $exception->getMessage());
    }
    $this->assertSame('{}', $db->query('SELECT state_data FROM {dc_campaign_characters} WHERE id = 1')->fetchField());
  }

  /**
   * An orphaned durable binding must not be silently ignored.
   */
  public function testOrphanedBindingFailsClosed(): void {
    [$service, $db] = $this->fixture();
    $this->bindActor($db);
    $db->delete('dc_campaign_characters')->condition('id', 1)->execute();
    $this->expectExceptionMessage('storyline_actor_binding_actor_missing:1');
    $service->execute('modify_inventory', [
      'campaign_id' => 1,
      'correlation_id' => 'test',
      'ownership_domain' => 'dungeon_blob',
      'actor_id' => 'actor',
      'inventory' => [],
    ]);
  }

  /**
   * Creates the isolated campaign and GM service.
   */
  private function fixture(): array {
    $options = ['database' => ':memory:'];
    $db = new Connection(Connection::open($options), $options);
    $db->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, uuid TEXT, instance_id TEXT, source_character_id INTEGER, name TEXT, state_data TEXT)');
    $db->query('CREATE TABLE {dc_storyline_actor_source_bindings} (campaign_character_id INTEGER PRIMARY KEY, actor_uuid TEXT, campaign_id INTEGER, instance_id TEXT, actor_id TEXT, source_character_id INTEGER, source_hash TEXT)');
    $db->insert('dc_campaign_characters')->fields([
      'id' => 1,
      'campaign_id' => 1,
      'uuid' => '11111111-1111-1111-1111-111111111111',
      'instance_id' => 'actor',
      'source_character_id' => 10,
      'name' => 'original',
      'state_data' => '{}',
    ])->execute();
    $service = new class(
      $db,
      $this->createMock(GameCoordinatorService::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(H3ProjectionQueueService::class),
      $this->createMock(CampaignAuthorizationService::class),
    ) extends GmToolExecutionService {

      /**
       * Supplies a test principal without requiring authentication.
       */
      protected function assertGmAuthority(int $campaign_id, array $context): array {
        return [];
      }

      /**
       * Omits audit storage from this isolated fixture.
       */
      protected function recordMutationAudit(int $campaign_id, string $tool, string $operation, string $target_table, array $principal, string $ownership_domain, string $correlation_id, string $payload_hash, string $before_hash, string $after_hash): void {}

    };
    return [$service, $db];
  }

  /**
   * Creates a valid durable binding without relying on a mutable marker.
   */
  private function bindActor(Connection $db): void {
    $db->insert('dc_storyline_actor_source_bindings')->fields([
      'campaign_character_id' => 1,
      'actor_uuid' => '11111111-1111-1111-1111-111111111111',
      'campaign_id' => 1,
      'instance_id' => 'actor',
      'actor_id' => 'actor',
      'source_character_id' => 10,
      'source_hash' => str_repeat('a', 64),
    ])->execute();
  }

}
