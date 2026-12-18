<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\dungeoncrawler_content\Service\AgentHarness\AgentHarnessManagementService;
use Drupal\dungeoncrawler_content\Service\ActorProcessFlowPlanner;
use Drupal\dungeoncrawler_content\Service\PlayerAgentEncounterPolicy;
use Drupal\dungeoncrawler_content\Service\PlayerAgentExplorationPolicy;
use Drupal\dungeoncrawler_content\Service\PlayerAgentHarnessService;
use Drupal\dungeoncrawler_content\Service\PlayerAgentProgressTracker;
use Drupal\dungeoncrawler_content\Service\PlayerAgentRuntimeAdapterInterface;
use Drupal\dungeoncrawler_content\Service\RoomChatService;
use Drupal\dungeoncrawler_content\Service\SessionService;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\PlayerAgentHarnessService
 * @group dungeoncrawler_content
 * @group ai
 */
class PlayerAgentHarnessServiceTest extends UnitTestCase {

  protected function setUp(): void {
    parent::setUp();

    $logger = $this->createMock(LoggerChannelInterface::class);
    $logger_factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $logger_factory->method('get')->willReturn($logger);

    $container = new ContainerBuilder();
    $container->set('logger.factory', $logger_factory);
    \Drupal::setContainer($container);
  }

  /**
   * @covers ::runSteps
   */
  public function testRunStepsRejectsLoopCountsAboveCutoff(): void {
    $adapter = $this->createMock(PlayerAgentRuntimeAdapterInterface::class);
    $adapter->expects($this->never())->method('buildSnapshot');
    $session_service = $this->createMock(SessionService::class);

    $harness = new PlayerAgentHarnessService(
      $adapter,
      new PlayerAgentExplorationPolicy(),
      new PlayerAgentEncounterPolicy(),
      new PlayerAgentProgressTracker($session_service)
    );

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('player_agent_step_limit_exceeded');
    $harness->runSteps(
      12,
      ['actor_id' => 'pc-1', 'character_id' => 77],
      AgentHarnessManagementService::MAX_PROCESSED_LOOP_COUNT + 1,
    );
  }

  /**
   * @covers ::runStep
   */
  public function testRunStepBuildsIntentAndUpdatesProgress(): void {
    $adapter = $this->createMock(PlayerAgentRuntimeAdapterInterface::class);
    $session_service = $this->createMock(SessionService::class);
    $session_service->method('getCampaignCharacterXp')->willReturn(450);

    $adapter->method('buildSnapshot')->willReturn([
      'success' => TRUE,
      'campaign_id' => 12,
      'phase' => 'exploration',
      'state_version' => 9,
      'event_cursor' => 4,
      'active_room_id' => 'room-a',
      'available_actions' => ['search', 'transition'],
      'visible_npcs' => [],
      'connected_rooms' => [['room_id' => 'room-b']],
      'game_state' => ['phase' => 'exploration'],
    ]);
    $adapter->expects($this->once())
      ->method('submitIntent')
      ->with(12, $this->callback(function (array $intent): bool {
        return $intent['type'] === 'search' && $intent['client_state_version'] === 9;
      }))
      ->willReturn([
        'success' => TRUE,
        'game_state' => ['phase' => 'exploration'],
        'events' => [],
      ]);

    $harness = new PlayerAgentHarnessService(
      $adapter,
      new PlayerAgentExplorationPolicy(),
      new PlayerAgentEncounterPolicy(),
      new PlayerAgentProgressTracker($session_service)
    );

    $result = $harness->runStep(12, ['actor_id' => 'pc-1', 'character_id' => 77], []);

    $this->assertTrue($result['success']);
    $this->assertSame('search', $result['decision']['intent']['type']);
    $this->assertSame(1, $result['run_state']['step_count']);
    $this->assertSame(450, $result['run_state']['progress']['campaign_xp_total']);
    $this->assertContains('room-a', $result['run_state']['memory']['visited_rooms']);
  }

  /**
   * @covers ::runStep
   */
  public function testRunStepOverridesRestWithFallbackAnalysisDecision(): void {
    $adapter = $this->createMock(PlayerAgentRuntimeAdapterInterface::class);
    $session_service = $this->createMock(SessionService::class);
    $session_service->method('getCampaignCharacterXp')->willReturn(450);
    $room_chat = $this->createMock(RoomChatService::class);

    $adapter->method('buildSnapshot')->willReturn([
      'success' => TRUE,
      'campaign_id' => 12,
      'actor_id' => 'pc-1',
      'phase' => 'exploration',
      'state_version' => 9,
      'event_cursor' => 4,
      'active_room_id' => 'room-a',
      'available_actions' => ['rest', 'search'],
      'visible_npcs' => [],
      'connected_rooms' => [],
      'game_state' => ['phase' => 'exploration'],
    ]);
    $room_chat->expects($this->once())
      ->method('suggestPlayerAutomationFallbackDecision')
      ->with(12, 'room-a', 77, $this->isType('array'), $this->isType('array'))
      ->willReturn([
        'type' => 'intent',
        'reason' => 'Search instead of resting again.',
        'intent' => [
          'type' => 'search',
          'actor' => 'pc-1',
          'params' => [
            'automation_goal' => 'rest_loop_recovery',
          ],
        ],
        'decision_meta' => [
          'stage' => 'rest_loop_llm_recovery',
          'priority' => 15,
        ],
      ]);
    $adapter->expects($this->once())
      ->method('submitIntent')
      ->with(12, $this->callback(function (array $intent): bool {
        return $intent['type'] === 'search' && $intent['client_state_version'] === 9;
      }))
      ->willReturn([
        'success' => TRUE,
        'game_state' => ['phase' => 'exploration'],
        'events' => [],
      ]);

    $harness = new PlayerAgentHarnessService(
      $adapter,
      new PlayerAgentExplorationPolicy(),
      new PlayerAgentEncounterPolicy(),
      new PlayerAgentProgressTracker($session_service),
      $room_chat
    );

    $result = $harness->runStep(12, ['actor_id' => 'pc-1', 'character_id' => 77], [
      'memory' => [
        'searched_rooms' => ['room-a'],
      ],
    ]);

    $this->assertTrue($result['success']);
    $this->assertSame('search', $result['decision']['intent']['type']);
    $this->assertSame('rest_loop_llm_recovery', $result['decision']['decision_meta']['stage']);
  }

  /**
   * @covers ::runStep
   */
  public function testRunStepStopsAutomationWhenFallbackStillRecommendsRest(): void {
    $adapter = $this->createMock(PlayerAgentRuntimeAdapterInterface::class);
    $session_service = $this->createMock(SessionService::class);
    $session_service->method('getCampaignCharacterXp')->willReturn(450);
    $room_chat = $this->createMock(RoomChatService::class);

    $adapter->method('buildSnapshot')->willReturn([
      'success' => TRUE,
      'campaign_id' => 12,
      'actor_id' => 'pc-1',
      'phase' => 'exploration',
      'state_version' => 9,
      'event_cursor' => 4,
      'active_room_id' => 'room-a',
      'available_actions' => ['rest', 'search'],
      'visible_npcs' => [],
      'connected_rooms' => [],
      'game_state' => ['phase' => 'exploration'],
    ]);
    $room_chat->expects($this->once())
      ->method('suggestPlayerAutomationFallbackDecision')
      ->willReturn([
        'type' => 'stop',
        'reason' => 'The best choice is still to rest, so automation should pause.',
        'decision_meta' => [
          'stage' => 'rest_analysis_stop',
          'priority' => 14,
        ],
      ]);
    $adapter->expects($this->never())->method('submitIntent');

    $harness = new PlayerAgentHarnessService(
      $adapter,
      new PlayerAgentExplorationPolicy(),
      new PlayerAgentEncounterPolicy(),
      new PlayerAgentProgressTracker($session_service),
      $room_chat
    );

    $result = $harness->runStep(12, ['actor_id' => 'pc-1', 'character_id' => 77], [
      'memory' => [
        'searched_rooms' => ['room-a'],
      ],
    ]);

    $this->assertTrue($result['success']);
    $this->assertSame('stop', $result['decision']['type']);
    $this->assertSame('The best choice is still to rest, so automation should pause.', $result['stop_reason']);
  }

  /**
   * Door intents must use the authorized profile's actor.
   *
   * @covers ::runStep
   */
  public function testDoorIntentMustUseProfileActor(): void {
    foreach (['pc-1' => TRUE, 'pc-2' => FALSE] as $intent_actor => $allowed) {
      $adapter = $this->createMock(PlayerAgentRuntimeAdapterInterface::class);
      $adapter->method('buildSnapshot')->willReturn([
        'success' => TRUE, 'phase' => 'encounter', 'state_version' => 1,
        'game_state' => ['phase' => 'encounter'],
      ]);
      $adapter->expects($allowed ? $this->once() : $this->never())
        ->method('submitIntent')->willReturn(['success' => TRUE]);
      $session = $this->createMock(SessionService::class);
      $planner = $this->getMockBuilder(ActorProcessFlowPlanner::class)
        ->disableOriginalConstructor()->onlyMethods(['planDecision'])->getMock();
      $planner->method('planDecision')->willReturn([
        'type' => 'intent',
        'intent' => [
          'type' => 'interact', 'actor' => $intent_actor,
          'params' => ['interaction_type' => 'open_door'],
        ],
      ]);
      $harness = new PlayerAgentHarnessService(
        $adapter, new PlayerAgentExplorationPolicy(), new PlayerAgentEncounterPolicy(),
        new PlayerAgentProgressTracker($session), NULL, $planner
      );
      $result = $harness->runStep(12, ['actor_id' => 'pc-1', 'character_id' => 77], []);
      $this->assertSame($allowed, $result['success']);
      if (!$allowed) {
        $this->assertSame('Player agent door intent actor does not match its profile.', $result['error']);
      }
    }
  }

  /**
   * @covers ::runStep
   */
  public function testRunStepUsesDeterministicProcessFlowPlannerBeforePolicyFallback(): void {
    $adapter = $this->createMock(PlayerAgentRuntimeAdapterInterface::class);
    $session_service = $this->createMock(SessionService::class);
    $session_service->method('getCampaignCharacterXp')->willReturn(450);
    $planner = $this->getMockBuilder(ActorProcessFlowPlanner::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['planDecision'])
      ->getMock();

    $adapter->method('buildSnapshot')->willReturn([
      'success' => TRUE,
      'campaign_id' => 12,
      'phase' => 'encounter',
      'state_version' => 9,
      'active_room_id' => 'room-a',
      'available_actions' => ['talk', 'end_turn'],
      'visible_npcs' => [],
      'hostile_targets' => [],
      'game_state' => ['phase' => 'encounter', 'turn' => ['entity' => 'pc-1']],
    ]);
    $planner->expects($this->once())
      ->method('planDecision')
      ->with(
        $this->arrayHasKey('actor_id'),
        $this->arrayHasKey('phase'),
        $this->isType('array'),
        ['planner_mode' => 'harness']
      )
      ->willReturn([
        'type' => 'intent',
        'reason' => 'Planner selected a deterministic warning line.',
        'intent' => [
          'type' => 'talk',
          'actor' => 'pc-1',
          'params' => ['message' => 'Hold the line!'],
        ],
      ]);
    $adapter->expects($this->once())
      ->method('submitIntent')
      ->with(12, $this->callback(function (array $intent): bool {
        return $intent['type'] === 'talk'
          && $intent['params']['message'] === 'Hold the line!'
          && $intent['client_state_version'] === 9;
      }))
      ->willReturn([
        'success' => TRUE,
        'game_state' => ['phase' => 'encounter'],
        'events' => [],
      ]);

    $harness = new PlayerAgentHarnessService(
      $adapter,
      new PlayerAgentExplorationPolicy(),
      new PlayerAgentEncounterPolicy(),
      new PlayerAgentProgressTracker($session_service),
      NULL,
      $planner
    );

    $result = $harness->runStep(12, ['actor_id' => 'pc-1', 'character_id' => 77], []);

    $this->assertTrue($result['success']);
    $this->assertSame('talk', $result['decision']['intent']['type']);
    $this->assertSame('Hold the line!', $result['decision']['intent']['params']['message']);
  }

}
