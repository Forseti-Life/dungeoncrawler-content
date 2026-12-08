<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\dungeoncrawler_content\Service\ActorLangGraphRuntimeRequestService;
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
    $database = $this->createMock(Connection::class);
    $query = $this->createMock(SelectInterface::class);
    $statement = $this->createMock(StatementInterface::class);
    $query->method('fields')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('execute')->willReturn($statement);
    $statement->method('fetchAll')->willReturn([
      [
        'actor_instance_id' => 'vex-runtime',
        'entity_payload' => json_encode([
          'entity_ref' => ['content_id' => 'northpole_invisible_imp'],
        ]),
      ],
    ]);
    $database->method('select')->willReturn($query);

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
    $database = $this->createMock(Connection::class);
    $query = $this->createMock(SelectInterface::class);
    $statement = $this->createMock(StatementInterface::class);
    $query->method('fields')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('execute')->willReturn($statement);
    $statement->method('fetchAll')->willReturn([[
      'actor_instance_id' => 'vex-runtime',
      'entity_payload' => json_encode([
        'entity_ref' => ['content_id' => 'northpole_invisible_imp'],
      ]),
    ]]);
    $database->method('select')->willReturn($query);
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

}
