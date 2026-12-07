<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EncounterPhaseHandler;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\dungeoncrawler_content\Service\SpellCatalogService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group reaction_spell
 */
class ReactionHandlerLosePathTest extends UnitTestCase {

  public function testKnownReactionSpellIsOfferedOnStrideWithinRange(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->with(7)->willReturn($this->encounter());
    $handler = $this->handler($store);

    $options = $handler->checkForReactions(
      7,
      ['type' => 'stride', 'traits' => ['move']],
      20
    );

    $this->assertCount(1, $options);
    $this->assertSame('lose-the-path', $options[0]['reaction_type']);
    $this->assertSame('mover', $options[0]['participant_name']);
    $this->assertSame(
      [['name' => 'lose_path_destination_hex', 'type' => 'hex']],
      $options[0]['required_parameters']
    );
  }

  public function testReactionSpellUsesSharedPostCastPath(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->expects($this->once())->method('updateParticipant')
      ->with(10, ['reaction_available' => 0]);
    $store->expects($this->once())->method('logAction');
    $handler = $this->handler($store);

    $result = $handler->executeReaction(
      10,
      'lose-the-path',
      [
        'actor_id' => 20,
        'actor_entity_id' => 'moving-creature',
        'reaction_parameters' => [
          'lose_path_destination_hex' => ['q' => 2, 'r' => 0],
        ],
      ],
      7
    );

    $this->assertSame('lose-the-path', $result['spell_id']);
    $this->assertSame(
      'cast_reaction_spell',
      $result['post_reaction_effects'][0]['effect']
    );
    $this->assertSame(
      'moving-creature',
      $result['post_reaction_effects'][0]['target_entity_ref']
    );
    $this->assertSame(
      ['q' => 2, 'r' => 0],
      $result['post_reaction_effects'][0]['reaction_parameters']['lose_path_destination_hex']
    );
  }

  public function testReactionSpellOutcomesModifyResumedStride(): void {
    $method = new \ReflectionMethod(
      EncounterPhaseHandler::class,
      'applyReactionSpellResumeOutcomes'
    );
    $handler = (new \ReflectionClass(
      EncounterPhaseHandler::class
    ))->newInstanceWithoutConstructor();
    $resume = [
      'type' => 'stride',
      'params' => ['to_hex' => ['q' => 1, 'r' => 0]],
    ];
    $result = [
      'cast' => TRUE,
      'effect_contract' => [
        'reaction' => [
          'resume_outcomes' => [
            'critical_failure' => [
              'all_squares_difficult_terrain' => TRUE,
              'destination_parameter' => 'lose_path_destination_hex',
            ],
          ],
        ],
      ],
      'target_results' => [['degree' => 'critical_failure']],
      'reaction_parameters' => [
        'lose_path_destination_hex' => ['q' => 2, 'r' => 1],
      ],
    ];

    $resume = $method->invoke(
      $handler,
      $resume,
      [$result],
      []
    );

    $this->assertTrue(
      $resume['params']['all_squares_difficult_terrain']
    );
    $this->assertSame(
      ['q' => 2, 'r' => 1],
      $resume['params']['to_hex']
    );
  }

  private function handler(CombatEncounterStore $store): ReactionHandler {
    $catalog = $this->createMock(SpellCatalogService::class);
    $catalog->method('getSpell')->willReturnCallback(
      static fn(string $id): ?array =>
        str_replace(['-', '_'], '', strtolower($id)) === 'losethepath'
          ? [
            'id' => 'lose-the-path',
            'name' => 'Lose the Path',
            'reaction' => [
              'trigger_action' => 'stride',
              'target' => 'triggering_actor',
              'range_ft' => 60,
              'resume_outcomes' => [
                'critical_failure' => [
                  'destination_parameter' =>
                    'lose_path_destination_hex',
                ],
              ],
            ],
          ]
          : NULL
    );
    return new ReactionHandler(
      $this->createMock(Connection::class),
      $this->createMock(CombatCalculator::class),
      $this->createMock(HPManager::class),
      $store,
      $this->createMock(NumberGenerationService::class),
      $this->createMock(ConditionManager::class),
      NULL,
      NULL,
      NULL,
      NULL,
      NULL,
      $catalog
    );
  }

  private function encounter(): array {
    return [
      'participants' => [
        [
          'id' => 20,
          'entity_id' => 'moving-creature',
          'name' => 'Target',
          'position_q' => 2,
          'position_r' => 0,
          'reaction_available' => 1,
          'entity_ref' => '{"team":"enemy"}',
        ],
        [
          'id' => 10,
          'entity_id' => 'caster',
          'name' => 'mover',
          'position_q' => 0,
          'position_r' => 0,
          'reaction_available' => 1,
          'entity_ref' => json_encode([
            'team' => 'players',
            'known_spells' => ['lose-the-path'],
          ], JSON_THROW_ON_ERROR),
        ],
      ],
    ];
  }

}
