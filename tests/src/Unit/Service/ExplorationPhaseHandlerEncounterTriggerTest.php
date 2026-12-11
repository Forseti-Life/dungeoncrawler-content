<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\dungeoncrawler_content\Service\AiGmService;
use Drupal\dungeoncrawler_content\Service\CharacterStateService;
use Drupal\dungeoncrawler_content\Service\DungeonStateService;
use Drupal\dungeoncrawler_content\Service\ExplorationPhaseHandler;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\RoomChatService;
use Drupal\dungeoncrawler_content\Service\DungeonPayloadStatePersistenceService;
use Drupal\dungeoncrawler_content\Service\StorylineQuestLifecycleService;
use Drupal\Tests\UnitTestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests hostile encounter trigger classification in exploration mode.
 *
 * @group dungeoncrawler_content
 * @group exploration
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\ExplorationPhaseHandler
 */
class ExplorationPhaseHandlerEncounterTriggerTest extends UnitTestCase {

  /**
   * Neutral NPCs do not seed hostile encounters.
   *
   * @covers ::isHostileEncounterEntity
   */
  public function testNeutralNpcDoesNotSeedEncounter(): void {
    $handler = $this->buildHandler();

    $this->assertFalse($handler->exposedIsHostileEncounterEntity([
      'entity_type' => 'npc',
      'entity_ref' => ['content_type' => 'npc', 'content_id' => 'tavern_keeper'],
      'state' => ['metadata' => ['team' => 'neutral']],
    ]));
  }

  /**
   * Explicit hostile enemies still seed encounters.
   *
   * @covers ::isHostileEncounterEntity
   */
  public function testHostileNpcStillSeedsEncounter(): void {
    $handler = $this->buildHandler();

    $this->assertTrue($handler->exposedIsHostileEncounterEntity([
      'entity_type' => 'npc',
      'entity_ref' => ['content_type' => 'npc', 'content_id' => 'bandit'],
      'state' => ['metadata' => ['team' => 'hostile']],
    ]));
  }

  /**
   * Movement into sensory range queues an encounter contact.
   */
  public function testMovementIntoActorSensoryRangeQueuesEncounterContact(): void {
    $handler = $this->buildHandler();
    $actor = [
      'entity_instance_id' => 'pc-1',
      'entity_type' => 'pc',
      'stats' => ['perception' => 4],
      'sensory' => [
        'vision' => ['precision' => 'precise', 'range_ft' => 0],
      ],
      'placement' => ['room_id' => 'room-1', 'hex' => ['q' => 0, 'r' => 0]],
    ];
    $dungeon = [
      'active_room_id' => 'room-1',
      'rooms' => [[
        'room_id' => 'room-1',
        'lighting' => ['level' => 'bright'],
        'gameplay_state' => ['search_dc' => 15],
      ]],
      'entities' => [
        $actor,
        [
          'entity_instance_id' => 'npc-1',
          'entity_type' => 'npc',
          'name' => 'Tansy',
          'placement' => ['room_id' => 'room-1', 'hex' => ['q' => 6, 'r' => 0]],
          'state' => ['metadata' => ['team' => 'neutral']],
        ],
      ],
    ];

    $events = $handler->exposedResolveMovementSensoryEvents(
      'pc-1',
      $actor,
      ['q' => 13, 'r' => 0],
      ['q' => 6, 'r' => 0],
      $dungeon,
      ['phase' => 'exploration'],
    );

    $this->assertCount(1, $events['encounter_contacts']);
    $this->assertSame('npc-1', $events['encounter_contacts'][0]['entity_ref']);
  }

  /**
   * Entering range of a hidden object automatically reveals it at passive Perception.
   */
  public function testMovementIntoObjectSensoryRangeRunsAutomaticSearch(): void {
    $handler = $this->buildHandler();
    $actor = [
      'entity_instance_id' => 'pc-1',
      'entity_type' => 'pc',
      'stats' => ['perception' => 10],
      'placement' => ['room_id' => 'room-1', 'hex' => ['q' => 0, 'r' => 0]],
    ];
    $dungeon = [
      'active_room_id' => 'room-1',
      'rooms' => [[
        'room_id' => 'room-1',
        'lighting' => ['level' => 'bright'],
        'gameplay_state' => ['search_dc' => 15],
      ]],
      'entities' => [
        $actor,
        [
          'entity_instance_id' => 'object-1',
          'entity_type' => 'item',
          'name' => 'Hidden Ledger',
          'hidden' => TRUE,
          'placement' => ['room_id' => 'room-1', 'hex' => ['q' => 6, 'r' => 0]],
        ],
      ],
    ];

    $events = $handler->exposedResolveMovementSensoryEvents(
      'pc-1',
      $actor,
      ['q' => 13, 'r' => 0],
      ['q' => 6, 'r' => 0],
      $dungeon,
      ['phase' => 'exploration'],
    );

    $this->assertSame('object-1', $events['discoveries'][0]['instance_id'] ?? NULL);
  }

  /**
   * Builds an ExplorationPhaseHandler test double exposing encounter checks.
   */
  private function buildHandler(): ExplorationPhaseHandler {
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($this->createMock(LoggerInterface::class));
    $roller = $this->createMock(NumberGenerationService::class);
    $roller->method('rollPathfinderDie')->willReturn(15);

    return new class(
      $this->createMock(Connection::class),
      $logger_factory,
      $this->createMock(RoomChatService::class),
      $this->createMock(DungeonStateService::class),
      $this->createMock(CharacterStateService::class),
      $roller,
      $this->createMock(AiGmService::class),
      $this->createMock(StorylineQuestLifecycleService::class),
      $this->createMock(DungeonPayloadStatePersistenceService::class)
    ) extends ExplorationPhaseHandler {
      public function exposedIsHostileEncounterEntity(array $entity): bool {
        return $this->isHostileEncounterEntity($entity);
      }

      public function exposedResolveMovementSensoryEvents(
        string $actor_id,
        array $actor,
        array $from_hex,
        array $to_hex,
        array &$dungeon_data,
        array $game_state,
      ): array {
        return $this->resolveMovementSensoryEvents(
          $actor_id,
          $actor,
          $from_hex,
          $to_hex,
          $dungeon_data,
          $game_state,
        );
      }
    };
  }

}
