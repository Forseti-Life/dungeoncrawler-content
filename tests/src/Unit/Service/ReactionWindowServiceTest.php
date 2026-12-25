<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EncounterReactionActorProcessFlow;
use Drupal\dungeoncrawler_content\Service\ReactionWindowService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandlerRouteExecutionCorePartATrait;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 * @group reaction
 */
class ReactionWindowServiceTest extends TestCase {

  public function testWindowProjectsOnlyContextValidActorOptionsAndDecline(): void {
    $service = new ReactionWindowService();
    $state = ['campaign_id' => 7];

    $window = $service->open(
      $state,
      ['window_id' => 'window-1', 'type' => 'spell_attack'],
      [
        'defender-a' => [
          ['id' => 'mirror-shield', 'reaction_type' => 'mirror-shield', 'label' => 'Mirror Shield'],
        ],
      ],
      7
    );

    $this->assertNotNull($window);
    $context = $service->actorContext($state, 'defender-a');
    $this->assertSame('window-1', $context['window_id']);
    $this->assertSame('mirror-shield', $context['reaction_options'][0]['id']);
    $this->assertTrue($context['decline_available']);
    $this->assertNull($service->actorContext($state, 'bystander'));
  }

  public function testDetectAndOpenGroupsCanonicalMatcherResultsByActor(): void {
    $handler = $this->createMock(ReactionHandler::class);
    $handler->expects($this->once())
      ->method('checkForReactions')
      ->with(44, ['type' => 'stride', 'traits' => ['move']], 77)
      ->willReturn([[
        'participant_id' => 88,
        'participant_entity_id' => 'defender',
        'participant_name' => 'Defender',
        'reaction_type' => 'reactive_strike',
        'trigger_match' => ['move'],
      ]]);
    $service = new ReactionWindowService(NULL, $handler);
    $state = [];

    $window = $service->detectAndOpen(
      $state,
      44,
      77,
      ['type' => 'stride', 'traits' => ['move']]
    );

    $this->assertNotNull($window);
    $this->assertSame(88, $window['actors']['defender']['participant_id']);
    $this->assertSame('reactive_strike', $window['actors']['defender']['options'][0]['id']);
    $this->assertSame(
      'Reactive Strike',
      $window['actors']['defender']['options'][0]['label']
    );
  }

  public function testWindowRejectsIneligibleChoiceAndClosesAfterAllActorsResolve(): void {
    $service = new ReactionWindowService();
    $state = [];
    $service->open(
      $state,
      ['window_id' => 'window-2', 'type' => 'strike'],
      [
        'defender-a' => [['id' => 'shield-block']],
        'defender-b' => [['id' => 'reactive-strike']],
      ]
    );

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('not eligible');
    $service->submitDecision($state, 'window-2', 'defender-a', ['choice_id' => 'mirror-shield']);
  }

  public function testReadyToFinalizeAfterReactAndDecline(): void {
    $service = new ReactionWindowService();
    $state = [];
    $service->open(
      $state,
      ['window_id' => 'window-3', 'type' => 'move'],
      [
        'defender-a' => [['id' => 'reactive-strike']],
        'defender-b' => [['id' => 'reactive-shield']],
      ]
    );

    $service->submitDecision($state, 'window-3', 'defender-a', ['choice_id' => 'reactive-strike']);
    $service->submitDecision($state, 'window-3', 'defender-b', ['decline' => TRUE]);

    $this->assertSame('ready_to_finalize', $state['reaction_window']['status']);
    $service->close($state, 'window-3');
    $this->assertSame('closed', $state['reaction_window']['status']);
  }

  public function testReactionFlowRunsForOffTurnEligibleActor(): void {
    $flow = new EncounterReactionActorProcessFlow();
    $profile = ['actor_id' => 'defender-a'];
    $snapshot = [
      'game_state' => ['turn' => ['entity' => 'attacker']],
      'reaction_window' => [
        'status' => 'pending',
        'window_id' => 'window-4',
        'reaction_options' => [['id' => 'shield-block', 'priority' => 10]],
      ],
    ];

    $this->assertTrue($flow->supports($profile, $snapshot, []));
    $decision = $flow->decide($profile, $snapshot, []);
    $this->assertSame('reaction', $decision['intent']['type']);
    $this->assertSame('window-4', $decision['intent']['params']['window_id']);
    $this->assertSame('shield-block', $decision['intent']['params']['choice_id']);
  }

  public function testReactDecisionExecutesCanonicalReactionAndReturnsResumeAfterLastActor(): void {
    $handler = $this->createMock(ReactionHandler::class);
    $handler->expects($this->once())
      ->method('executeReaction')
      ->with(77, 'reactive-strike', ['type' => 'move'], 44)
      ->willReturn(['type' => 'reactive_strike', 'degree' => 'success']);
    $service = new ReactionWindowService(NULL, $handler);
    $state = [];
    $service->open($state, [
      'window_id' => 'window-5',
      'encounter_id' => 44,
      'action' => ['type' => 'move'],
      'resume' => ['type' => 'stride'],
    ], [
      'defender' => [[
        'id' => 'reactive-strike',
        'participant_id' => 77,
      ]],
    ]);
    $service->submitDecision(
      $state,
      'window-5',
      'defender',
      ['choice_id' => 'reactive-strike']
    );

    $result = $service->resolveDecision($state, 'window-5', 'defender');

    $this->assertSame('success', $result['degree']);
    $this->assertSame('closed', $state['reaction_window']['status']);
    $this->assertSame('stride', $state['reaction_window']['trigger']['resume']['type']);
  }

  public function testPostReactionMovementPacketUsesExistingStrideConsumer(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 1, 'entity_id' => 'reactor', 'position_h3' => '8e754e64992d6df'],
        ['id' => 2, 'entity_id' => 'target', 'position_h3' => '8e754e64992d6df'],
      ],
    ]);
    $movement = $this->createMock(MovementResolverService::class);
    $movement->method('distanceFeet')->willReturn(5);
    $movement->method('resolveCreatureReachFeet')->willReturn(5);
    $movement->method('isWithinReach')->willReturn(TRUE);
    $handler = new class($store, $movement) {
      use EncounterPhaseHandlerRouteExecutionCorePartATrait {
        applyPostReactionEffects as public applyEffects;
      }
      public bool $strideCalled = FALSE;
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public MovementResolverService $movementResolver
      ) {}
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
      protected function resolveH3PresentationHex(array $dungeon_data, string $h3): array {
        return ['q' => 0, 'r' => 0];
      }
      protected function processStride(
        int $encounter_id,
        string $actor_id,
        array $params,
        array &$game_state,
        array &$dungeon_data,
        ?int $campaign_id = NULL
      ): array {
        $this->strideCalled = TRUE;
        if (($params['action_cost'] ?? NULL) !== 0) {
          throw new \RuntimeException('Post-reaction movement spent an action.');
        }
        return ['stride' => TRUE, 'to_hex' => $params['to_hex']];
      }
    };
    $state = ['campaign_id' => 7];
    $dungeon = [
      'active_room_id' => 'room',
      'rooms' => [[
        'hexes' => [[
          'h3_index_res14' => '8e754e64992d6df',
          'q' => 0,
          'r' => 0,
        ]],
      ]],
    ];
    $results = $handler->applyEffects([
      'post_reaction_effects' => [[
        'effect' => 'forced_movement',
        'source_entity_ref' => 'reactor',
        'target_entity_ref' => 'target',
        'maximum_feet' => 10,
        'destination_constraint' => 'within_source_reach',
        'action_cost' => 0,
      ]],
    ], [
      'encounter_id' => 44,
      'reaction_to_hex' => [
        'q' => 0,
        'r' => 1,
        'target_h3' => '8e754e64992d6df',
      ],
      '_dungeon_data' => $dungeon,
      '_reaction_trigger' => ['campaign_id' => 7],
    ], $state);

    $this->assertTrue($handler->strideCalled);
    $this->assertTrue($results[0]['stride']);
  }

  public function testNoEscapeReactionUsesActorSpeedNotFixedDistance(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [
        ['id' => 1, 'entity_id' => 'reactor', 'position_h3' => '8e754e64992d6df'],
        ['id' => 2, 'entity_id' => 'target', 'position_h3' => '8e754e64992d6df'],
      ],
    ]);
    $movement = $this->createMock(MovementResolverService::class);
    $movement->method('distanceFeet')->willReturn(20);
    $movement->method('getCreatureSpeed')->willReturn(25);
    $handler = new class($store, $movement) {
      use EncounterPhaseHandlerRouteExecutionCorePartATrait {
        applyPostReactionEffects as public applyEffects;
      }
      public bool $strideCalled = FALSE;
      public function __construct(
        public CombatEncounterStore $encounterStore,
        public MovementResolverService $movementResolver
      ) {}
      protected function findEncounterParticipantByEntityId(array $encounter, string $entity_id): ?array {
        foreach ($encounter['participants'] as $participant) {
          if (($participant['entity_id'] ?? '') === $entity_id) {
            return $participant;
          }
        }
        return NULL;
      }
      protected function resolveH3PresentationHex(array $dungeon_data, string $h3): array {
        return ['q' => 0, 'r' => 0];
      }
      protected function processStride(
        int $encounter_id,
        string $actor_id,
        array $params,
        array &$game_state,
        array &$dungeon_data,
        ?int $campaign_id = NULL
      ): array {
        $this->strideCalled = TRUE;
        return ['stride' => TRUE, 'distance_ft' => $params['distance_ft']];
      }
    };
    $state = ['campaign_id' => 7];
    $dungeon = [
      'rooms' => [[
        'hexes' => [[
          'h3_index_res14' => '8e754e64992d6df',
          'q' => 0,
          'r' => 0,
        ]],
      ]],
    ];
    $results = $handler->applyEffects([
      'post_reaction_effects' => [[
        'effect' => 'forced_movement',
        'source_entity_ref' => 'reactor',
        'target_entity_ref' => 'reactor',
        'maximum_feet' => 5,
        'maximum_mode' => 'speed',
        'destination_constraint' => 'speed_destination',
        'action_cost' => 0,
      ]],
    ], [
      'encounter_id' => 44,
      'reaction_to_hex' => ['q' => 4, 'r' => 0],
      '_dungeon_data' => $dungeon,
    ], $state);
    $this->assertTrue($handler->strideCalled);
    $this->assertSame(20, $results[0]['distance_ft']);
  }

}
