<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatEncounterStore;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\HPManager;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ReactionHandler;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 */
final class ReactionHandlerDimTheLightTest extends TestCase {

  public function testSelfDarknessCastOffersAndExecutesDimTheLight(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 7,
        'entity_id' => 'sorcerer',
        'name' => 'Sorcerer',
        'reaction_available' => 1,
        'entity_ref' => json_encode([
          'instance_id' => 'sorcerer',
          'focus_spells' => ['dim_the_light'],
        ], JSON_THROW_ON_ERROR),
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
      'type' => 'cast_spell',
      'traits' => ['darkness', 'spell'],
      'actor_entity_id' => 'sorcerer',
    ], 7);
    $this->assertSame(
      'dim_the_light',
      $options[0]['reaction_type']
    );

    $store->expects($this->once())
      ->method('updateParticipant')
      ->with(7, ['reaction_available' => 0]);
    $store->expects($this->once())
      ->method('logAction');
    $result = $handler->executeReaction(
      7,
      'dim_the_light',
      [
        'actor_entity_id' => 'sorcerer',
        'actor_id' => 7,
      ],
      9
    );
    $this->assertSame('hide', $result['post_reaction_effects'][0]['effect']);
  }

  public function testGeniesVeilProtectsAttackedCreatureWithinThirtyFeet(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'attacker',
        'reaction_available' => 0,
        'position_q' => 0,
        'position_r' => 0,
      ], [
        'id' => 2,
        'entity_id' => 'defender',
        'reaction_available' => 0,
        'position_q' => 1,
        'position_r' => 0,
      ], [
        'id' => 3,
        'entity_id' => 'sorcerer',
        'name' => 'Sorcerer',
        'reaction_available' => 1,
        'position_q' => 4,
        'position_r' => 0,
        'entity_ref' => json_encode([
          'instance_id' => 'sorcerer',
          'focus_spells' => ['genies_veil'],
        ], JSON_THROW_ON_ERROR),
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
      'type' => 'strike',
      'traits' => ['attack'],
      'actor_id' => 1,
      'actor_entity_id' => 'attacker',
      'target_id' => 'defender',
    ], 1);
    $this->assertSame(
      'genies_veil',
      $options[0]['reaction_type']
    );
    $store->method('updateParticipant');
    $store->method('logAction');
    $result = $handler->executeReaction(
      3,
      'genies_veil',
      [
        'actor_entity_id' => 'attacker',
        'actor_id' => 1,
        'target_id' => 'defender',
      ],
      9
    );
    $this->assertSame(
      'concealed',
      $result['post_reaction_effects'][0]['condition']
    );
    $this->assertSame(
      'defender',
      $result['post_reaction_effects'][0]['target_entity_ref']
    );
  }

  public function testPhaseFamiliarProtectsOwnedFamiliarFromDamage(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'enemy',
        'position_q' => 0,
        'position_r' => 0,
      ], [
        'id' => 2,
        'entity_id' => 'familiar',
        'position_q' => 2,
        'position_r' => 0,
        'entity_ref' => json_encode([
          'owner_character_id' => 'witch',
          'traits' => ['familiar'],
        ], JSON_THROW_ON_ERROR),
      ], [
        'id' => 3,
        'entity_id' => 'witch',
        'name' => 'Witch',
        'reaction_available' => 1,
        'position_q' => 5,
        'position_r' => 0,
        'entity_ref' => json_encode([
          'character_id' => 'witch',
          'focus_spells' => ['phase_familiar'],
        ], JSON_THROW_ON_ERROR),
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
      'type' => 'damage',
      'traits' => ['damage'],
      'actor_id' => 1,
      'actor_entity_id' => 'enemy',
      'target_id' => 2,
      'damage' => 12,
    ], 1);
    $phase = array_values(array_filter(
      $options,
      static fn(array $option): bool =>
        $option['reaction_type'] === 'phase_familiar'
    ));
    $this->assertCount(1, $phase);
    $store->method('updateParticipant');
    $store->method('logAction');
    $result = $handler->executeReaction(
      3,
      'phase_familiar',
      [
        'target_id' => 2,
        'target_entity_id' => 'familiar',
        'damage' => 12,
      ],
      9
    );
    $this->assertSame(
      'damage_reduction',
      $result['post_reaction_effects'][0]['effect']
    );
    $this->assertTrue(
      $result['post_reaction_effects'][0]['precision_immune']
    );
  }

  public function testBloodVendettaOffersReactionForBleedingDamage(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'attacker',
        'position_q' => 0,
        'position_r' => 0,
      ], [
        'id' => 2,
        'entity_id' => 'oracle',
        'name' => 'Oracle',
        'reaction_available' => 1,
        'position_q' => 4,
        'position_r' => 0,
        'entity_ref' => json_encode([
          'known_spells' => ['blood_vendetta'],
        ], JSON_THROW_ON_ERROR),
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
      'type' => 'damage',
      'traits' => ['damage'],
      'actor_id' => 1,
      'actor_entity_id' => 'attacker',
      'target_id' => 2,
      'damage_type' => 'bleed',
      'damage' => 3,
    ], 1);
    $this->assertSame(
      'blood_vendetta',
      $options[0]['reaction_type']
    );
  }

  public function testHuntersLuckOffersPreRecallFortuneReaction(): void {
    $store = $this->createMock(CombatEncounterStore::class);
    $store->method('loadEncounter')->willReturn([
      'participants' => [[
        'id' => 3,
        'entity_id' => 'ranger',
        'name' => 'Ranger',
        'reaction_available' => 1,
        'entity_ref' => json_encode([
          'focus_spells' => ['hunters_luck'],
        ], JSON_THROW_ON_ERROR),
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
      'type' => 'recall_knowledge',
      'traits' => ['secret', 'concentrate'],
      'actor_id' => 3,
      'actor_entity_id' => 'ranger',
    ], 3);
    $this->assertSame(
      'hunters_luck',
      $options[0]['reaction_type']
    );
  }

}
