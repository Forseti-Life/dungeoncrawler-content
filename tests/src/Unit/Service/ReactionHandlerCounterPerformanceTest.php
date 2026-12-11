<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\dungeoncrawler_content\Support\H3SpatialHelper;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 * @group reaction
 */
final class ReactionHandlerCounterPerformanceTest extends TestCase {

  public function testEligibleAllyGetsCounterPerformanceForAuditorySave(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'team' => 'foes',
        'reaction_available' => 1,
        'position_h3' => '8e754e64992d6df',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'team' => 'players',
        'reaction_available' => 1,
        'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 2)[1],
        'entity_ref' => '{"entity_id":"target"}',
      ], [
        'id' => 3,
        'entity_id' => 'bard',
        'name' => 'Bard',
        'team' => 'players',
        'reaction_available' => 1,
        'position_h3' => H3SpatialHelper::h3GridDisk('8e754e64992d6df', 1)[1],
        'entity_ref' => json_encode([
          'entity_id' => 'bard',
          'focus_spells' => ['counter_performance'],
          'performance_bonus' => 8,
        ]),
      ]],
    ]);
    $handler = new ReactionHandler(
      $this->createMock(Connection::class),
      $this->createMock(CombatCalculator::class),
      $this->createMock(HPManager::class),
      $store,
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ConditionManager::class)
    );

    $options = $handler->checkForReactions(9, [
      'type' => 'spell_save',
      'traits' => ['auditory', 'spell', 'save'],
      'actor_id' => 1,
      'target_id' => 2,
      'save_type' => 'will',
    ], 1);

    $this->assertCount(1, $options);
    $this->assertSame(
      'counter_performance',
      $options[0]['reaction_type']
    );
    $this->assertSame('will', $options[0]['save_type']);
  }

  public function testCounterPerformanceStoresOneUseReplacementRoll(): void {
    $stored_replacement = FALSE;
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
        'team' => 'players',
      ], [
        'id' => 3,
        'entity_id' => 'bard',
        'entity_ref' => json_encode([
          'entity_id' => 'bard',
          'focus_spells' => ['counter_performance'],
          'performance_bonus' => 8,
        ]),
        'team' => 'players',
      ]],
    ]);
    $store->expects($this->exactly(2))
      ->method('updateParticipant')
      ->willReturnCallback(
        static function (int $id, array $fields) use (&$stored_replacement): bool {
          if ($id === 2) {
            $entity = json_decode((string) $fields['entity_ref'], TRUE);
            $stored_replacement =
              ($entity['pending_saving_throw_replacement']['total'] ?? 0)
                === 16;
          }
          return TRUE;
        }
      );
    $store->expects($this->once())->method('logAction');
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->with(
      20,
      NULL,
      'counter_performance'
    )->willReturn(8);
    $handler = new ReactionHandler(
      $this->createMock(Connection::class),
      $this->createMock(CombatCalculator::class),
      $this->createMock(HPManager::class),
      $store,
      $numbers,
      $this->createMock(ConditionManager::class)
    );

    $result = $handler->executeReaction(
      3,
      'counter_performance',
      [
        'target_id' => 2,
        'target_entity_id' => 'target',
        'save_type' => 'will',
        'spell_id' => 'sonic_burst',
        'traits' => ['auditory'],
      ],
      9
    );

    $this->assertTrue($stored_replacement);
    $this->assertSame(16, $result['performance_total']);
    $this->assertSame('will', $result['save_type']);
  }

}
