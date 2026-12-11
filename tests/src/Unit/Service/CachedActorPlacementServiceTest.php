<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\ActorRuntimeStateStore;
use Drupal\dungeoncrawler_content\Service\CachedActorPlacementService;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 */
final class CachedActorPlacementServiceTest extends TestCase {

  public function testCachesAndRestoresOriginalPlacement(): void {
    $database = $this->database();
    $this->schema($database);
    $database->insert('dc_campaign_characters')->fields([
      'campaign_id' => 7,
      'instance_id' => 'pet-1',
      'position_h3' => 'hex',
      'position_world_id' => 'Forseti',
      'position_level_id' => 0,
      'is_active' => 1,
      'state_data' => '{"name":"Familiar"}',
    ])->execute();
    $database->insert('dc_campaign_actor_runtime_state')->fields([
      'campaign_id' => 7,
      'actor_instance_id' => 'pet-1',
      'entity_type' => 'npc',
      'entity_payload' => json_encode([
        'instance_id' => 'pet-1',
        'entity_type' => 'npc',
        'placement' => [
          'room_id' => 'room-a',
          'hex' => ['q' => 4, 'r' => 2],
        ],
      ], JSON_THROW_ON_ERROR),
    ])->execute();
    $database->insert('combat_encounters')->fields([
      'id' => 9,
      'campaign_id' => 7,
      'room_id' => 'room-a',
      'status' => 'active',
      'current_round' => 1,
      'turn_index' => 0,
      'created' => 1,
      'updated' => 1,
    ])->execute();
    $database->insert('combat_participants')->fields([
      'encounter_id' => 9,
      'entity_id' => 'pet-1',
      'entity_ref' => '{"instance_id":"pet-1"}',
      'name' => 'Familiar',
      'team' => 'player',
      'status' => 'active',
      'initiative' => 10,
      'actions_remaining' => 3,
      'position_h3' => 'hex',
      'created' => 1,
      'updated' => 1,
    ])->execute();
    $service = new CachedActorPlacementService(
      $database,
      new CombatEncounterStore($database),
      new ActorRuntimeStateStore($database)
    );

    $service->cache(
      7,
      9,
      'caster',
      'pet-1',
      'spell:pet_cache'
    );
    $cached = $database->select(
      'dc_campaign_characters',
      'c'
    )->fields('c')->condition('instance_id', 'pet-1')
      ->execute()->fetchAssoc();
    $this->assertSame(0, (int) $cached['is_active']);

    $result = $service->restore(
      7,
      9,
      'caster',
      'spell:pet_cache'
    );
    $this->assertSame(['pet-1'], $result['restored_actor_ids']);
    $restored = $database->select(
      'dc_campaign_characters',
      'c'
    )->fields('c')->condition('instance_id', 'pet-1')
      ->execute()->fetchAssoc();
    $this->assertSame('hex', $restored['position_h3']);
    $this->assertSame(1, (int) $restored['is_active']);
  }

  public function testActorRuntimeStoreUpdatesPlacementAfterMovement(): void {
    $database = $this->database();
    $this->schema($database);
    $database->insert('dc_campaign_actor_runtime_state')->fields([
      'campaign_id' => 7,
      'actor_instance_id' => 'player-1',
      'entity_type' => 'player_character',
      'entity_payload' => json_encode([
        'instance_id' => 'player-1',
        'entity_type' => 'player_character',
        'placement' => [
          'room_id' => 'room-a',
          'hex' => ['q' => 1, 'r' => 2],
          'h3_index_res14' => 'old-h3',
        ],
      ], JSON_THROW_ON_ERROR),
      'created' => 1,
      'updated' => 1,
    ])->execute();

    (new ActorRuntimeStateStore($database))->updateActorPlacement(7, 'player-1', [
      'room_id' => 'room-b',
      'h3_index_res14' => 'new-h3',
      'q' => 3,
      'r' => 4,
    ]);

    $row = $database->select('dc_campaign_actor_runtime_state', 'a')
      ->fields('a', ['room_id', 'entity_payload'])
      ->condition('campaign_id', 7)
      ->condition('actor_instance_id', 'player-1')
      ->execute()
      ->fetchAssoc();
    $payload = json_decode((string) $row['entity_payload'], TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('room-b', $row['room_id']);
    $this->assertSame('new-h3', $payload['placement']['h3_index_res14']);
    $this->assertSame(
      ['q' => 3, 'r' => 4, 'h3_index_res14' => 'new-h3'],
      $payload['placement']['hex'],
    );
    $this->assertSame(
      $payload['placement'],
      $payload['state']['placement'],
    );
  }

  private function database(): SqliteConnection {
    $options = ['database' => ':memory:'];
    return new SqliteConnection(
      SqliteConnection::open($options),
      $options
    );
  }

  private function schema(Connection $database): void {
    $database->query(
      'CREATE TABLE {dc_campaign_characters} ('
      . 'id INTEGER PRIMARY KEY AUTOINCREMENT, campaign_id INTEGER, '
      . 'instance_id TEXT, position_h3 TEXT, position_world_id TEXT, '
      . 'position_level_id INTEGER, is_active INTEGER, state_data TEXT, '
      . 'updated INTEGER, changed INTEGER)'
    );
    $database->query(
      'CREATE TABLE {dc_campaign_actor_runtime_state} ('
      . 'campaign_id INTEGER, actor_instance_id TEXT, '
      . 'entity_type TEXT, character_id INTEGER NULL, room_id TEXT NULL, '
      . 'entity_payload TEXT, created INTEGER, updated INTEGER, '
      . 'PRIMARY KEY (campaign_id, actor_instance_id))'
    );
    $database->query(
      'CREATE TABLE {combat_encounters} (id INTEGER PRIMARY KEY, '
      . 'campaign_id INTEGER, room_id TEXT, map_id TEXT NULL, '
      . 'status TEXT, current_round INTEGER, turn_index INTEGER, '
      . 'created INTEGER, updated INTEGER)'
    );
    $database->query(
      'CREATE TABLE {combat_participants} ('
      . 'id INTEGER PRIMARY KEY AUTOINCREMENT, encounter_id INTEGER, '
      . 'entity_id TEXT, entity_ref TEXT, name TEXT, team TEXT, '
      . 'status TEXT, initiative INTEGER, actions_remaining INTEGER, '
      . 'position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, created INTEGER, '
      . 'updated INTEGER)'
    );
    $database->query(
      'CREATE TABLE {combat_conditions} ('
      . 'id INTEGER PRIMARY KEY AUTOINCREMENT, participant_id INTEGER, '
      . 'encounter_id INTEGER, condition_type TEXT, '
      . 'removed_at_round INTEGER NULL)'
    );
  }

}
