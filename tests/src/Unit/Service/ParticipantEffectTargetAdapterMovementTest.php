<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\ParticipantEffectTargetAdapter;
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
