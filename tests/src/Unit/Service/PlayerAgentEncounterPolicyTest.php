<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Tests\UnitTestCase;
use Drupal\dungeoncrawler_content\Service\PlayerAgentEncounterPolicy;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\PlayerAgentEncounterPolicy
 * @group dungeoncrawler_content
 * @group ai
 * @group combat
 */
class PlayerAgentEncounterPolicyTest extends UnitTestCase {

  protected PlayerAgentEncounterPolicy $policy;

  protected function setUp(): void {
    parent::setUp();
    $this->policy = new PlayerAgentEncounterPolicy();
  }

  /**
   * @covers ::chooseAction
   */
  public function testChooseActionWaitsWhenItIsNotActorsTurn(): void {
    $decision = $this->policy->chooseAction(
      ['actor_id' => 'pc-1'],
      [
        'game_state' => ['turn' => ['entity' => 'npc-1']],
        'available_actions' => ['strike', 'end_turn'],
      ],
      []
    );

    $this->assertSame('wait', $decision['type']);
  }

  /**
   * @covers ::chooseAction
   */
  public function testChooseActionUsesReactionWindowWhileOffTurn(): void {
    $decision = $this->policy->chooseAction(
      ['actor_id' => 'pc-1'],
      [
        'game_state' => ['turn' => ['entity' => 'npc-1']],
        'available_actions' => [],
        'reaction_window' => [
          'status' => 'pending',
          'window_id' => 'window-1',
          'reaction_options' => [
            ['id' => 'mirror-shield', 'priority' => 10],
          ],
        ],
      ],
      []
    );

    $this->assertSame('intent', $decision['type']);
    $this->assertSame('reaction', $decision['intent']['type']);
    $this->assertSame('mirror-shield', $decision['intent']['params']['choice_id']);
    $this->assertSame('window-1', $decision['intent']['params']['window_id']);
  }

  /**
   * @covers ::chooseAction
   */
  public function testChooseActionUsesConfiguredWeaponAgainstHostileTarget(): void {
    $decision = $this->policy->chooseAction(
      [
        'actor_id' => 'pc-1',
        'combat_loadout' => [
          'weapon' => [
            'attack_bonus' => 8,
            'damage_dice' => '1d8+4',
            'damage_type' => 'slashing',
          ],
        ],
      ],
      [
        'game_state' => ['turn' => ['entity' => 'pc-1'], 'encounter_id' => 44],
        'available_actions' => ['strike', 'end_turn'],
        'hostile_targets' => [
          ['entity_id' => 'npc-2', 'team' => 'hostile'],
        ],
      ],
      []
    );

    $this->assertSame('intent', $decision['type']);
    $this->assertSame('strike', $decision['intent']['type']);
    $this->assertSame('npc-2', $decision['intent']['target']);
    $this->assertSame('1d8+4', $decision['intent']['params']['weapon']['damage_dice']);
  }

  /**
   * @covers ::chooseAction
   */
  public function testChooseActionFallsBackToEndTurnWithoutWeapon(): void {
    $decision = $this->policy->chooseAction(
      ['actor_id' => 'pc-1'],
      [
        'game_state' => ['turn' => ['entity' => 'pc-1'], 'encounter_id' => 44],
        'available_actions' => ['strike', 'end_turn'],
        'hostile_targets' => [
          ['entity_id' => 'npc-2', 'team' => 'hostile'],
        ],
      ],
      []
    );

    $this->assertSame('intent', $decision['type']);
    $this->assertSame('end_turn', $decision['intent']['type']);
  }

  /**
   * @covers ::chooseAction
   */
  public function testChooseActionPrefersExplicitNoActionWhenAvailable(): void {
    $decision = $this->policy->chooseAction(
      ['actor_id' => 'pc-1'],
      [
        'game_state' => ['turn' => ['entity' => 'pc-1'], 'encounter_id' => NULL],
        'available_actions' => ['talk', 'choose_not_to_act', 'end_turn'],
        'hostile_targets' => [],
      ],
      []
    );

    $this->assertSame('intent', $decision['type']);
    $this->assertSame('choose_not_to_act', $decision['intent']['type']);
    $this->assertSame('Player agent found no configured legal action.', $decision['intent']['params']['reason']);
  }

}
