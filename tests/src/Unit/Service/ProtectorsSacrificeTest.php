<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\CanonicalProjectionService;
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
class ProtectorsSacrificeTest extends UnitTestCase {

  public function testReactionOfferedWhenAllyTakesDamageWithinRange(): void {
    $store = $this->store();
    $handler = $this->reactionHandler($store);

    $options = $handler->checkForReactions(9, [
      'type' => 'damage',
      'target_entity_id' => 'ally',
      'damage' => 8,
      'damage_type' => 'slashing',
    ], 30);

    $this->assertCount(1, $options);
    $this->assertSame('protectors-sacrifice', $options[0]['reaction_type']);
  }

  public function testReactionBuildsCanonicalCastAndDamageRedirect(): void {
    $store = $this->store();
    $handler = $this->reactionHandler($store);
    $store->method('updateParticipant')->willReturn(TRUE);
    $store->method('logAction')->willReturn(1);

    $result = $handler->executeReaction(
      10,
      'protectors-sacrifice',
      [
        'type' => 'damage',
        'target_entity_id' => 'ally',
        'damage' => 8,
        'damage_type' => 'slashing',
      ],
      9
    );

    $this->assertSame('cast_reaction_spell', $result['post_reaction_effects'][0]['effect']);
    $redirect = $result['post_reaction_effects'][1];
    $this->assertSame('damage_redirect', $redirect['effect']);
    $this->assertSame('ally', $redirect['target_entity_ref']);
    $this->assertSame('cleric', $redirect['redirect_to_entity_ref']);
    $this->assertSame(8, $redirect['damage']);
    $this->assertTrue($redirect['bypass_resistance']);
  }

  public function testRedirectHealsAllyAndDamagesReactorWithoutResistance(): void {
    $store = $this->store();
    $hp = $this->createMock(HPManager::class);
    $hp->expects($this->once())
      ->method('applyHealing')
      ->with(20, 6, $this->isType('array'), 9)
      ->willReturn(['final_healing' => 6]);
    $hp->expects($this->once())
      ->method('applyDamage')
      ->with(
        10,
        6,
        'slashing',
        $this->callback(
          static fn(array $source): bool =>
            !empty($source['bypass_all_resistance'])
        ),
        9,
        FALSE,
        FALSE
      )
      ->willReturn(['final_damage' => 6]);
    $handler = $this->getMockBuilder(EncounterPhaseHandler::class)
      ->disableOriginalConstructor()
      ->onlyMethods(['processCastSpell'])
      ->getMock();
    $handler->method('processCastSpell')->willReturn([
      'cast' => TRUE,
      'cast_at_level' => 2,
      'spell_level' => 1,
    ]);
    (new \ReflectionProperty(
      EncounterPhaseHandler::class,
      'encounterStore'
    ))->setValue($handler, $store);
    (new \ReflectionProperty(
      EncounterPhaseHandler::class,
      'hpManager'
    ))->setValue($handler, $hp);
    $projection = $this->createMock(CanonicalProjectionService::class);
    $projection->method('findEncounterParticipantByEntityId')
      ->willReturnCallback(
        static function (array $encounter, string $entity_id): ?array {
          foreach ((array) ($encounter['participants'] ?? []) as $participant) {
            if ((string) ($participant['entity_id'] ?? '') === $entity_id) {
              return $participant;
            }
          }
          return NULL;
        }
      );
    (new \ReflectionProperty(
      EncounterPhaseHandler::class,
      'canonicalProjectionService'
    ))->setValue($handler, $projection);
    $method = new \ReflectionMethod(
      EncounterPhaseHandler::class,
      'applyPostReactionEffects'
    );
    $game_state = ['encounter_id' => 9];
    $trigger = [
      'encounter_id' => 9,
      'action' => [
        'dungeon_data' => [],
      ],
    ];
    $arguments = [
      [
        'post_reaction_effects' => [
          [
            'effect' => 'cast_reaction_spell',
            'spell_id' => 'protectors-sacrifice',
            'target_entity_ref' => 'ally',
          ],
          [
            'effect' => 'damage_redirect',
            'target_entity_ref' => 'ally',
            'redirect_to_entity_ref' => 'cleric',
            'amount' => 3,
            'per_rank_amount' => 3,
            'bypass_resistance' => TRUE,
            'damage' => 8,
            'damage_type' => 'slashing',
            'spell_id' => 'protectors-sacrifice',
          ],
        ],
      ],
      [
        '_reaction_trigger' => $trigger,
        'reaction_actor_id' => 'cleric',
      ],
      &$game_state,
    ];
    $results = $method->invokeArgs($handler, $arguments);

    $this->assertSame('damage_redirect', $results[1]['effect']);
  }

  private function reactionHandler(
    CombatEncounterStore $store
  ): ReactionHandler {
    $catalog = $this->createMock(SpellCatalogService::class);
    $catalog->method('getSpell')->willReturnCallback(
      static fn(string $id): ?array =>
        str_replace(['-', '_'], '', strtolower($id))
          === 'protectorssacrifice'
          ? [
            'id' => 'protectors-sacrifice',
            'reaction' => [
              'trigger_action' => 'damage',
              'target' => 'damaged_ally',
              'range_ft' => 30,
              'requires_ally_target' => TRUE,
              'damage_redirect' => [
                'base_amount' => 3,
                'per_rank_amount' => 3,
                'bypass_resistance' => TRUE,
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

  private function store(): CombatEncounterStore {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 30,
        'entity_id' => 'attacker',
        'team' => 'foes',
        'position_q' => 3,
        'position_r' => 0,
        'reaction_available' => 1,
        'entity_ref' => '{"entity_id":"attacker"}',
      ], [
        'id' => 20,
        'entity_id' => 'ally',
        'team' => 'players',
        'position_q' => 1,
        'position_r' => 0,
        'reaction_available' => 1,
        'entity_ref' => '{"entity_id":"ally"}',
      ], [
        'id' => 10,
        'entity_id' => 'cleric',
        'team' => 'players',
        'position_q' => 0,
        'position_r' => 0,
        'reaction_available' => 1,
        'entity_ref' => json_encode([
          'entity_id' => 'cleric',
          'focus_spells' => ['protectors-sacrifice'],
        ], JSON_THROW_ON_ERROR),
      ]],
    ]);
    return $store;
  }

}
