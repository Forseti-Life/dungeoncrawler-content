<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\ParticipantEffectTargetAdapter;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\UnifiedDamageEngine;
use Drupal\dungeoncrawler_content\Service\UnifiedStateEffectEngine;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class ParticipantEffectTargetAdapterMovementTest extends UnitTestCase {

  public function testAppliesCanonicalForcedMovementDestination(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->expects($this->once())
      ->method('updateParticipant')
      ->with(22, [
        'position_q' => 4,
        'position_r' => -1,
      ]);
    $adapter = new ParticipantEffectTargetAdapter(
      $store,
      $this->createMock(UnifiedDamageEngine::class),
      $this->createMock(UnifiedStateEffectEngine::class)
    );

    $result = $adapter->applyMutation([
      'scope' => 'participant',
      'id' => 'defender',
      'participant_id' => 22,
    ], [
      'kind' => 'forced_movement',
      'to' => ['q' => 4, 'r' => -1],
      'distance_ft' => 10,
      'actual_distance_ft' => 10,
      'direction' => 'away_from_source',
    ], [
      'encounter_id' => 9,
    ]);

    $this->assertSame('forced_movement', $result['kind']);
    $this->assertSame(['q' => 4, 'r' => -1], $result['to']);
  }

  public function testMovementMutationUsesSpeedAndIgnoresTerrainPenalties(): void {
    $participant = [
      'id' => 22,
      'position_q' => 0,
      'position_r' => 0,
      'entity_ref' => '{"entity_id":"cleric"}',
    ];
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [$participant],
    ]);
    $store->expects($this->once())
      ->method('updateParticipant')
      ->with(22, ['position_q' => 5, 'position_r' => 0]);
    $movement = $this->createMock(MovementResolverService::class);
    $movement->method('buildMovementScope')->willReturn([]);
    $movement->method('isPassable')->willReturn(TRUE);
    $movement->expects($this->once())
      ->method('getCreatureSpeed')
      ->with($participant, 'land', TRUE)
      ->willReturn(25);
    $movement->expects($this->once())
      ->method('calculateMovementCost')
      ->with(
        ['q' => 0, 'r' => 0],
        ['q' => 5, 'r' => 0],
        $this->callback(static fn(array $scope): bool =>
          !empty($scope['ignore_difficult_terrain'])
        ),
        0,
        'land'
      )
      ->willReturn(['cost' => 25]);
    $adapter = new ParticipantEffectTargetAdapter(
      $store,
      $this->createMock(UnifiedDamageEngine::class),
      $this->createMock(UnifiedStateEffectEngine::class),
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      $movement
    );

    $result = $adapter->applyMutation([
      'scope' => 'participant',
      'id' => 'cleric',
      'participant_id' => 22,
    ], [
      'kind' => 'movement',
      'to' => ['q' => 5, 'r' => 0],
      'movement_type' => 'land',
      'use_actor_speed_as_max_distance' => TRUE,
      'ignore_difficult_terrain' => TRUE,
      'ignore_speed_penalties' => TRUE,
    ], [
      'encounter_id' => 9,
      'runtime_context' => [
        'dungeon_data' => ['hexes' => []],
      ],
    ]);

    $this->assertSame('movement', $result['kind']);
  }

  public function testInspectsPoisonConditionWithoutMutation(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->expects($this->never())->method('updateParticipant');
    $adapter = new ParticipantEffectTargetAdapter(
      $store,
      $this->createMock(UnifiedDamageEngine::class),
      $this->createMock(UnifiedStateEffectEngine::class)
    );

    $result = $adapter->applyMutation([
      'scope' => 'participant',
      'id' => 'defender',
      'participant_id' => 22,
      'entity_ref' => json_encode([
        'conditions' => [[
          'condition_type' => 'poisoned',
          'poison_type' => 'deathcap',
        ]],
      ], JSON_THROW_ON_ERROR),
    ], [
      'kind' => 'inspect',
      'inspection_type' => 'poison',
      'include_details' => TRUE,
    ], [
      'encounter_id' => 9,
    ]);

    $this->assertTrue($result['poisonous']);
    $this->assertContains('deathcap', $result['poison_types']);
    $this->assertSame(22, $result['participant_id']);
  }

}
