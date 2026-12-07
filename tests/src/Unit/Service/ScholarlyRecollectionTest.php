<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use Drupal\dungeoncrawler_content\Service\SpellCatalogService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group reaction_spell
 */
class ScholarlyRecollectionTest extends UnitTestCase {

  /**
   * @dataProvider triggeringActionProvider
   */
  public function testReactionIsOfferedOnlyForOwnKnowledgeChecks(
    string $action_type
  ): void {
    $handler = $this->handler();
    $options = $handler->checkForReactions(5, [
      'type' => $action_type,
      'actor_id' => 10,
      'actor_entity_id' => 'cleric',
    ], 10);

    $this->assertCount(1, $options);
    $this->assertSame(
      'scholarly-recollection',
      $options[0]['reaction_type']
    );
  }

  public static function triggeringActionProvider(): array {
    return [
      'Recall Knowledge' => ['recall_knowledge'],
      'Seek' => ['perception_check'],
    ];
  }

  public function testReactionCastsAndQueuesFortuneForTriggeringCheck(): void {
    $handler = $this->handler();
    $store = $this->store();
    $store->method('updateParticipant')->willReturn(TRUE);
    $handler = $this->handler($store);
    $result = $handler->executeReaction(
      10,
      'scholarly-recollection',
      [
        'type' => 'recall_knowledge',
        'actor_id' => 10,
        'actor_entity_id' => 'cleric',
      ],
      5
    );

    $this->assertSame(
      'cast_reaction_spell',
      $result['post_reaction_effects'][0]['effect']
    );
    $fortune = $result['post_reaction_effects'][1];
    $this->assertSame('pending_roll_fortune', $fortune['effect']);
    $this->assertSame('cleric', $fortune['actor_entity_ref']);
    $this->assertSame('recall_knowledge', $fortune['check_kind']);
  }

  private function handler(
    ?CombatEncounterStore $store = NULL
  ): ReactionHandler {
    $catalog = $this->createMock(SpellCatalogService::class);
    $catalog->method('getSpell')->willReturnCallback(
      static fn(string $id): ?array =>
        str_replace(['-', '_'], '', strtolower($id))
          === 'scholarlyrecollection'
          ? [
            'id' => 'scholarly-recollection',
            'reaction' => [
              'trigger_actions' => [
                'recall_knowledge',
                'perception_check',
              ],
              'target' => 'self',
              'pending_fortune' => [
                'check_kind_from_trigger' => TRUE,
              ],
            ],
          ]
          : NULL
    );
    return new ReactionHandler(
      $this->createMock(Connection::class),
      $this->createMock(CombatCalculator::class),
      $this->createMock(HPManager::class),
      $store ?? $this->store(),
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

  private function store(): CombatEncounterStore {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 10,
        'entity_id' => 'cleric',
        'team' => 'players',
        'reaction_available' => 1,
        'position_q' => 0,
        'position_r' => 0,
        'entity_ref' => json_encode([
          'entity_id' => 'cleric',
          'focus_spells' => ['scholarly-recollection'],
        ], JSON_THROW_ON_ERROR),
      ]],
    ]);
    $store->method('logAction')->willReturn(1);
    return $store;
  }

}
