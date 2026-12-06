<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\TurnActionPoolService;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 * @group action-economy
 */
class TurnActionPoolServiceTest extends TestCase {

  public function testBuildsStrikeOnlyWeaponSupremacyPoolFromOverrides(): void {
    $pools = TurnActionPoolService::buildRestrictedPools([
      'weapon-supremacy' => [
        'modifies' => 'turn_actions',
        'source_feat' => 'weapon-supremacy',
        'extra_actions' => 1,
        'extra_action_scope' => 'strike',
        'expires' => 'end_of_turn',
      ],
    ]);

    $this->assertSame('strike', $pools[0]['allowed_scope']);
    $this->assertSame(1, $pools[0]['remaining']);
  }

  public function testSpendsOrdinaryActionsBeforeCompatibleRestrictedPool(): void {
    $turn = [
      'actions_remaining' => 1,
      'restricted_action_pools' => [[
        'source_id' => 'weapon-supremacy',
        'allowed_scope' => 'strike',
        'remaining' => 1,
      ]],
    ];

    $this->assertTrue(TurnActionPoolService::spend($turn, 'stride'));
    $this->assertSame(0, $turn['actions_remaining']);
    $this->assertSame(1, $turn['restricted_action_pools'][0]['remaining']);

    $this->assertTrue(TurnActionPoolService::spend($turn, 'strike'));
    $this->assertSame(0, $turn['actions_remaining']);
    $this->assertSame(0, $turn['restricted_action_pools'][0]['remaining']);
  }

  public function testRestrictedPoolRejectsIncompatibleAction(): void {
    $turn = [
      'actions_remaining' => 0,
      'restricted_action_pools' => [[
        'source_id' => 'weapon-supremacy',
        'allowed_scope' => 'strike',
        'remaining' => 1,
      ]],
    ];

    $this->assertFalse(TurnActionPoolService::spend($turn, 'cast_spell'));
    $this->assertSame(1, $turn['restricted_action_pools'][0]['remaining']);
  }

  public function testOneRestrictedPoolSupportsOneOfSeveralScopes(): void {
    $turn = [
      'actions_remaining' => 0,
      'restricted_action_pools' => [[
        'source_id' => 'spell-allegro',
        'allowed_scopes' => ['strike', 'stride', 'step'],
        'remaining' => 1,
      ]],
    ];

    $this->assertTrue(TurnActionPoolService::canSpend(
      $turn,
      'stride'
    ));
    $this->assertTrue(TurnActionPoolService::spend(
      $turn,
      'step'
    ));
    $this->assertFalse(TurnActionPoolService::canSpend(
      $turn,
      'strike'
    ));
  }

}
