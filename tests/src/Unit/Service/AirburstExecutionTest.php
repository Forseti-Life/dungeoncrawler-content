<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group mixed_scope_aoe
 */
class AirburstExecutionTest extends UnitTestCase {

  public function testFailurePenalizesReactionsAndPushesCreature(): void {
    $result = $this->resolver(10)->resolveBatch(
      9,
      'caster',
      ['target'],
      $this->spell(),
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      $this->runtime()
    );

    $mutations = $result['target_results'][0]['mutations'];
    $modifier = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'modifier_effect'
    ))[0];
    $movement = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'forced_movement'
    ))[0];

    $this->assertSame(['reaction'], $modifier['value_payload']['stats']);
    $this->assertSame(-2, $modifier['value_payload']['value']);
    $this->assertSame(
      ['q' => 2, 'r' => 0],
      $movement['to']
    );
  }

  public function testUnattendedItemIsPushedWithoutACreatureSave(): void {
    $result = $this->resolver(1)->resolveBatch(
      9,
      'caster',
      [[
        'scope' => 'item',
        'id' => 'crate',
        'hex' => ['q' => 1, 'r' => 0],
      ]],
      $this->spell(),
      1,
      15,
      0,
      1,
      NULL,
      NULL,
      $this->runtime()
    );

    $target = $result['target_results'][0];
    $movement = $target['mutations'][0];
    $this->assertSame('automatic', $target['degree']);
    $this->assertSame('forced_movement', $movement['kind']);
    $this->assertSame(1, $movement['max_bulk']);
    $this->assertSame(
      ['q' => 2, 'r' => 0],
      $movement['to']
    );
  }

  public function testRankFourExtendsAreaAndPushDistance(): void {
    $spell = $this->spell();
    $this->assertSame(5, $spell['area_options'][0]['size_ft']);
    $override = $spell['area_rank_overrides'][0];
    $this->assertSame(4, $override['minimum_rank']);
    $this->assertSame(10, $override['area_options'][0]['size_ft']);
    $item_push = array_values(array_filter(
      $spell['mutations'],
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'forced_movement'
        && in_array('item', (array) ($mutation['target_scopes'] ?? []), TRUE)
    ))[0];
    $this->assertSame(
      10,
      $item_push['rank_overrides'][0]['distance_ft']
    );
  }

  public function testReactionPenaltyAppliesToPerformanceCheck(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->willReturnCallback(
        static function (string $scope, string $target): array {
          if ($target !== 'bard') {
            return [];
          }
          return [[
            'definition_id' => 'spell-airburst-reaction-penalty',
            'value_payload' => [
              'kind' => 'modifier_effect',
              'stats' => ['reaction'],
              'value' => -2,
              'modifier_type' => 'status',
            ],
          ]];
        }
      );
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->with(
      20,
      NULL,
      'counter_performance'
    )->willReturn(8);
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
          'performance_bonus' => 8,
        ], JSON_THROW_ON_ERROR),
        'team' => 'players',
      ]],
    ]);
    $effects = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );
    $handler = new ReactionHandler(
      $this->createMock(Connection::class),
      $this->createMock(CombatCalculator::class),
      $this->createMock(HPManager::class),
      $store,
      $number,
      $this->createMock(ConditionManager::class),
      NULL,
      NULL,
      NULL,
      $effects
    );

    $result = $handler->executeReaction(
      3,
      'counter_performance',
      [
        'target_id' => 2,
        'target_entity_id' => 'target',
        'save_type' => 'will',
        'spell_id' => 'sonic_burst',
      ],
      9
    );

    $this->assertSame(14, $result['performance_total']);
  }

  private function resolver(int $roll): SpellEffectResolverService {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'team' => 'players',
        'position_q' => 0,
        'position_r' => 0,
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'team' => 'foes',
        'position_q' => 1,
        'position_r' => 0,
        'entity_ref' => '{"entity_id":"target","fortitude_save":0}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')->willReturn($roll);
    return new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator()),
      NULL,
      NULL,
      new MovementResolverService(new HexUtilityService())
    );
  }

  private function runtime(): array {
    return [
      'dungeon_data' => [
        'active_room_id' => 'room-1',
        'rooms' => [
          'room-1' => [
            'hexes' => [
              ['q' => 0, 'r' => 0, 'terrain_type' => 'stone_floor'],
              ['q' => 1, 'r' => 0, 'terrain_type' => 'stone_floor'],
              ['q' => 2, 'r' => 0, 'terrain_type' => 'stone_floor'],
            ],
          ],
        ],
      ],
      'destination_room_id' => 'room-1',
    ];
  }

  private function spell(): array {
    $document = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4)
        . '/content/intermediary/'
        . 'additional_authority_spells_intermediary.json'
      ),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    foreach ((array) ($document['records'] ?? []) as $record) {
      if (($record['content_id'] ?? '') === 'airburst') {
        return $record['schema_data'];
      }
    }
    throw new \RuntimeException('Airburst contract is unavailable.');
  }

}
