<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\ActorLangGraphRuntimeRequestService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group actor-langgraph
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\ActorLangGraphRuntimeRequestService
 */
class ActorLangGraphRuntimeRequestServiceTest extends UnitTestCase {

  /**
   * @covers ::enqueueCompletedRoomExchange
   */
  public function testOnlySensoryAudienceReceivesObserverRequest(): void {
    $database = $this->database([
      'instance_id' => 'vex-runtime',
      'state_data' => json_encode([
        'entity_ref' => ['content_id' => 'northpole_invisible_imp'],
      ]),
    ]);

    $registry = new class {

      public function getFlow(string $flow_id): ?array {
        return ['id' => $flow_id, 'label' => 'Actor Runtime Flow'];
      }

      public function allFlows(): array {
        return [[
          'id' => 'actor_vex_cloaked_observer',
          'workflow_bindings' => [[
            'scope' => 'actor',
            'scope_id' => 'northpole_invisible_imp',
            'flow_id' => 'actor_vex_cloaked_observer',
            'enabled' => TRUE,
            'parameters' => [
              'partner_actor_id' => 'northpole_snow_elf_north',
            ],
          ]],
        ]];
      }

    };
    $control_plane = new class {

      public array $requests = [];

      public function submitRuntimeRequest(
        array $flow,
        string $subsection,
        string $actor,
        array $values
      ): array {
        $record = $values + ['flow_id' => $flow['id'], 'request_id' => 'runtime-1'];
        $this->requests[] = $record;
        return $record;
      }

    };
    $service = new ActorLangGraphRuntimeRequestService(
      $database,
      $control_plane,
      $registry
    );

    $outside_scope = $service->enqueueCompletedRoomExchange(
      42,
      'northpole_arrival',
      'northpole_snow_elf_north',
      'character:7',
      [
        'event_id' => 'outside-scope',
        'sensory_scope' => [
          'audience_actor_ids' => ['another-actor'],
        ],
      ]
    );
    $this->assertSame([], $outside_scope);

    $inside_scope = $service->enqueueCompletedRoomExchange(
      42,
      'northpole_arrival',
      'northpole_snow_elf_north',
      'character:7',
      [
        'event_id' => 'inside-scope',
        'sensory_scope' => [
          'audience_actor_ids' => ['vex-runtime'],
        ],
      ]
    );
    $this->assertCount(1, $inside_scope);
    $this->assertSame('vex-runtime', $inside_scope[0]['actor_id']);
    $this->assertSame('inside-scope', $inside_scope[0]['event_id']);
    $this->assertSame('room_chat_completed_exchange', $inside_scope[0]['event_type']);
  }

  /**
   * @covers ::enqueueCompletedRoomExchange
   */
  public function testOwnedVexRoomFailsClosedWithoutRuntimeControlPlane(): void {
    $database = $this->database([
      'instance_id' => 'vex-runtime',
      'state_data' => json_encode([
        'entity_ref' => ['content_id' => 'northpole_invisible_imp'],
      ]),
    ]);
    $service = new ActorLangGraphRuntimeRequestService($database);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage(
      'actor_runtime_control_plane_unavailable:northpole_invisible_imp'
    );
    $service->enqueueCompletedRoomExchange(
      42,
      'northpole_arrival',
      'northpole_snow_elf_north',
      'character:7',
      []
    );
  }

  private function database(array $actor): Connection {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (instance_id TEXT, campaign_id INTEGER, is_active INTEGER, position_h3 TEXT, position_world_id TEXT, position_level_id INTEGER, state_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_maps} (campaign_id INTEGER, dungeon_id TEXT, world_id TEXT, level_id INTEGER)');
    $database->query('CREATE TABLE {dungeoncrawler_content_h3_room_cells} (dungeon_id TEXT, room_id TEXT, h3_index TEXT, h3_resolution INTEGER, source_q INTEGER, source_r INTEGER, cell_role TEXT)');
    $database->insert('dc_campaign_maps')->fields([
      'campaign_id' => 42,
      'dungeon_id' => 'district-a',
      'world_id' => 'world-a',
      'level_id' => 0,
    ])->execute();
    $database->insert('dungeoncrawler_content_h3_room_cells')->fields([
      'dungeon_id' => 'district-a',
      'room_id' => 'northpole_arrival',
      'h3_index' => '8e754e64b8ae8df',
      'h3_resolution' => 14,
      'source_q' => 0,
      'source_r' => 0,
      'cell_role' => 'room_hex',
    ])->execute();
    $database->insert('dc_campaign_characters')->fields($actor + [
      'campaign_id' => 42,
      'is_active' => 1,
      'position_h3' => '8e754e64b8ae8df',
      'position_world_id' => 'world-a',
      'position_level_id' => 0,
    ])->execute();
    return $database;
  }

}
