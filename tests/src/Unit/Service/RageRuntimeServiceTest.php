<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\RageRuntimeService;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 * @group barbarian
 */
class RageRuntimeServiceTest extends TestCase {

  public function testEnterRageOwnsTemporaryHpAndRejectsDuplicateOrCooldown(): void {
    $service = new RageRuntimeService();
    $character = [
      'class' => 'barbarian',
      'level' => 5,
      'abilities' => ['constitution' => 16],
      'resources' => ['hitPoints' => ['temporary' => 2]],
      'instinct' => 'dragon',
    ];

    $raging = $service->enterRage($character, ['now' => 100, 'round' => 3]);
    $this->assertTrue($raging['rage_state']['active']);
    $this->assertSame(8, $raging['rage_state']['temp_hp_granted']);
    $this->assertSame(8, $raging['rage_state']['temp_hp_floor']);
    $this->assertSame(160, $raging['rage_state']['expires_at']);
    $this->assertSame(13, $raging['rage_state']['expires_round']);
    $this->assertSame(2, $raging['rage_state']['temp_hp_before']);

    try {
      $service->enterRage($raging, ['now' => 101]);
      $this->fail('Duplicate Rage should fail.');
    }
    catch (\RuntimeException $exception) {
      $this->assertStringContainsString('already active', $exception->getMessage());
    }

    $ended = $service->endRage($raging, ['now' => 120, 'round' => 4]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('cooling down');
    $service->enterRage($ended, ['now' => 121]);
  }

  public function testRageDamageUsesInstinctSpecializationAndAgileHalving(): void {
    $service = new RageRuntimeService();
    $base = [
      'class' => 'barbarian',
      'level' => 15,
      'abilities' => ['constitution' => 10],
    ];

    $giant = $service->enterRage($base + ['instinct' => 'giant'], [
      'now' => 10,
      'instinct' => 'giant',
    ]);
    $this->assertSame(18, $service->resolveDamageBonus($giant, ['is_oversized' => TRUE], 15));
    $this->assertSame(2, $service->resolveDamageBonus($giant, ['is_oversized' => FALSE], 15));
    $this->assertSame(9, $service->resolveDamageBonus(
      $giant,
      ['is_oversized' => TRUE, 'traits' => ['Agile']],
      15
    ));
  }

  public function testQuickRageRequiresOneCompletedRoundOutsideRage(): void {
    $service = new RageRuntimeService();
    $raging = $service->enterRage([
      'class' => 'barbarian',
      'level' => 17,
      'abilities' => ['constitution' => 10],
      'instinct' => 'fury',
    ], ['now' => 10, 'round' => 3]);
    $ended = $service->endRage($raging, [
      'now' => 20,
      'round' => 3,
      'quick_rage' => TRUE,
    ]);

    $this->assertSame(4, $ended['rage_state']['quick_rage_ready_round']);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('full turn');
    $service->enterRage($ended, [
      'now' => 21,
      'round' => 3,
      'quick_rage' => TRUE,
    ]);
  }

  public function testExpireIfNeededEndsRageAtDurationBoundary(): void {
    $service = new RageRuntimeService();
    $raging = $service->enterRage([
      'class' => 'barbarian',
      'level' => 4,
      'abilities' => ['constitution' => 10],
      'instinct' => 'animal',
    ], ['now' => 100, 'round' => 1]);

    $still_raging = $service->expireIfNeeded($raging, 159, 1);
    $this->assertTrue($service->isActive($still_raging));
    $expired = $service->expireIfNeeded($raging, 160, 2, FALSE, 0);
    $this->assertFalse($service->isActive($expired));
    $this->assertSame(220, $expired['rage_state']['cooldown_until']);
    $this->assertSame(0, $expired['rage_state']['temp_hp_after']);
  }

  public function testRageExpiresAtTenEncounterRoundsWithoutWaitingWallClock(): void {
    $service = new RageRuntimeService();
    $raging = $service->enterRage([
      'class' => 'barbarian',
      'level' => 4,
      'abilities' => ['constitution' => 10],
      'instinct' => 'animal',
    ], ['now' => 100, 'round' => 2]);

    $this->assertTrue($service->isActive($service->expireIfNeeded($raging, 110, 11)));
    $this->assertFalse($service->isActive($service->expireIfNeeded($raging, 110, 12)));
  }

  public function testRagingResistanceStartsAtLevelNine(): void {
    $service = new RageRuntimeService();
    $character = [
      'class' => 'barbarian',
      'level' => 8,
      'abilities' => ['constitution' => 10],
      'instinct' => 'animal',
    ];
    $raging = $service->enterRage($character, ['now' => 10]);
    $this->assertSame([], $service->projectActiveModifiers($raging)['resistances']);

    $raging['level'] = 9;
    $this->assertSame(
      ['piercing', 'slashing'],
      $service->projectActiveModifiers($raging)['resistances']
    );
  }

  public function testRageStoresSizeAndMovementModeForSharedConsumers(): void {
    $service = new RageRuntimeService();
    $raging = $service->enterRage([
      'class' => 'barbarian',
      'level' => 12,
      'abilities' => ['constitution' => 10],
      'instinct' => 'giant',
    ], ['now' => 10]);
    $sized = $service->applySizeOverride($raging, 'large', 1);
    $this->assertSame('large', $sized['rage_state']['size_override']);
    $this->assertSame(1, $sized['rage_state']['clumsy_value']);

    $flying = $service->enterRage([
      'class' => 'barbarian',
      'level' => 12,
      'abilities' => ['constitution' => 10],
      'instinct' => 'dragon',
    ], ['now' => 10]);
    $flying = $service->applyMovementMode($flying, 'fly', 'land');
    $this->assertSame('land', $flying['rage_state']['movement_modes']['fly']);
  }

  public function testSecondWindAllowsOneExtraRageAndMarksFatigueOnEnd(): void {
    $service = new RageRuntimeService();
    $first = $service->enterRage([
      'class' => 'barbarian',
      'level' => 2,
      'abilities' => ['constitution' => 10],
      'instinct' => 'fury',
    ], ['now' => 10]);
    $ended_first = $service->endRage($first, ['now' => 20]);
    $second = $service->enterRage($ended_first, [
      'now' => 21,
      'second_wind' => TRUE,
    ]);
    $this->assertSame(2, $second['rage_state']['rage_count_since_long_rest']);
    $this->assertTrue($second['rage_state']['fatigued_after_end']);
    $ended_second = $service->endRage($second, ['now' => 30]);
    $this->assertTrue($ended_second['rage_state']['fatigued_applied']);
  }

  public function testApexOfFuryRemovesRageCooldown(): void {
    $service = new RageRuntimeService();
    $first = $service->enterRage([
      'class' => 'barbarian',
      'level' => 20,
      'abilities' => ['constitution' => 10],
      'instinct' => 'fury',
    ], ['now' => 10]);
    $ended = $service->endRage($first, ['now' => 20]);
    $again = $service->enterRage($ended, [
      'now' => 21,
      'apex_of_fury' => TRUE,
    ]);
    $this->assertTrue($service->isActive($again));
  }

  public function testRageBlocksConcentrateUnlessRageTraitOrSeek(): void {
    $service = new RageRuntimeService();
    $raging = $service->enterRage([
      'class' => 'barbarian',
      'level' => 1,
      'abilities' => ['constitution' => 10],
      'instinct' => 'fury',
    ], ['now' => 10]);

    $this->assertTrue($service->permitsAction($raging, ['Rage', 'Concentrate']));
    $this->assertTrue($service->permitsAction($raging, ['Concentrate'], 'seek'));
    $this->assertFalse($service->permitsAction($raging, ['Concentrate'], 'cast_spell'));
    $this->assertTrue($service->permitsAction($raging, ['Manipulate'], 'interact'));
  }

  public function testMomentOfClarityPermissionAndInstinctDamageSelection(): void {
    $service = new RageRuntimeService();
    $raging = $service->enterRage([
      'class' => 'barbarian',
      'level' => 1,
      'abilities' => ['constitution' => 10],
      'instinct' => 'spirit',
      'encounter_round' => 4,
    ], ['now' => 10]);
    $raging = $service->permitConcentrateUntilTurnEnd($raging, 4);
    $this->assertTrue($service->permitsAction($raging, ['Concentrate'], 'cast_spell'));

    $selected = $service->selectDamageType($raging, 'negative');
    $this->assertSame('negative', $selected['rage_state']['spirit_damage_type']);
    $this->expectException(\RuntimeException::class);
    $service->selectDamageType($raging, 'fire');
  }

  public function testRageRequiresBarbarianAndValidInstinct(): void {
    $service = new RageRuntimeService();

    $this->expectException(\RuntimeException::class);
    $service->enterRage([], [
      'class' => 'fighter',
      'instinct' => 'fury',
      'now' => 10,
    ]);
  }

  public function testRageBattleFormsAndChallengeStateRemainOwnedByRage(): void {
    $service = new RageRuntimeService();
    $animal = $service->enterRage([
      'class' => 'barbarian',
      'level' => 8,
      'instinct' => 'animal',
      'abilities' => ['constitution' => 14],
    ], ['now' => 10]);
    $animal = $service->applyBattleForm($animal, [
      'id' => 'animal-rage',
      'name' => 'Animal Rage',
      'requirements' => ['instinct' => 'animal'],
      'form_reference' => 'animal_form_rank_3',
      'retains_rage_effects' => TRUE,
    ]);
    $this->assertSame('animal_form_rank_3', $animal['rage_state']['battle_form']['form_reference']);

    $challenged = $service->activateChallengeStance($animal, [
      'ac_penalty' => -2,
      'actor_is_flat_footed' => TRUE,
      'incoming_damage_bonus' => 2,
    ], 3);
    $challenged = $service->recordChallengeAttacker($challenged, 'enemy-1', 3);
    $this->assertTrue($challenged['rage_state']['come_and_get_me']);
    $this->assertSame(4, $challenged['rage_state']['come_and_get_me_attackers']['enemy-1']['expires_round']);
    $this->assertSame(2, $challenged['rage_state']['come_and_get_me_incoming_damage_bonus']);
  }

  public function testShareRageLimitsUsageAndProjectsInstinctBenefits(): void {
    $service = new RageRuntimeService();
    $owner = $service->enterRage([
      'class' => 'barbarian',
      'level' => 20,
      'instinct' => 'dragon',
      'abilities' => ['constitution' => 16],
    ], ['now' => 10]);
    $shared = $service->shareRage($owner, ['id' => 'ally'], [
      'owner_id' => 'barbarian',
      'usage_limit' => 'once_per_rage',
    ]);
    $this->assertSame('dragon', $shared['ally']['shared_rage_state']['instinct']);
    $this->assertSame(16, $shared['ally']['shared_rage_state']['damage_bonus']);
    $this->assertTrue($shared['ally']['shared_rage_state']['allows_concentrate']);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('already been used');
    $service->shareRage($shared['owner'], ['id' => 'ally-2'], [
      'usage_limit' => 'once_per_rage',
    ]);
  }

  public function testContagiousRageAllowsRepeatedSharedRage(): void {
    $service = new RageRuntimeService();
    $owner = $service->enterRage([
      'class' => 'barbarian',
      'level' => 20,
      'instinct' => 'spirit',
      'abilities' => ['constitution' => 14],
    ], ['now' => 10]);
    $first = $service->shareRage($owner, ['id' => 'ally-1'], [
      'usage_limit' => 'unlimited_per_rage',
    ]);
    $second = $service->shareRage($first['owner'], ['id' => 'ally-2'], [
      'usage_limit' => 'unlimited_per_rage',
      'shared_benefits' => ['instinct_ability', 'weapon_specialization_instinct_bonus'],
    ]);
    $this->assertSame(2, $second['owner']['rage_state']['share_rage_uses']);
    $this->assertSame(
      ['instinct_ability', 'weapon_specialization_instinct_bonus'],
      $second['ally']['shared_rage_state']['shared_benefits']
    );
  }

  public function testRecklessAbandonAndPerfectClarityConsumeRageState(): void {
    $service = new RageRuntimeService();
    $raging = $service->enterRage([
      'class' => 'barbarian',
      'level' => 18,
      'instinct' => 'fury',
      'abilities' => ['constitution' => 16],
    ], ['now' => 10, 'round' => 4]);
    $reckless = $service->applyTurnStartState($raging, [
      'modifies' => 'rage_turn_start',
      'attack_bonus' => 2,
      'armor_class_penalty' => -2,
      'saving_throw_penalty' => -1,
    ], 20, 50);
    $this->assertSame(
      2,
      $reckless['rage_state']['turn_start_states']['rage_turn_start']['attack_bonus']
    );
    $recovered = $service->applyTurnStartState($reckless, [
      'modifies' => 'rage_turn_start',
    ], 26, 50);
    $this->assertArrayNotHasKey('rage_turn_start', $recovered['rage_state']['turn_start_states']);

    $clarity = $service->resolveFortuneReroll(
      $raging,
      4,
      15,
      8,
      ['reroll_bonus' => 2, 'now' => 20, 'round' => 5]
    );
    $this->assertSame(25, $clarity['selected_total']);
    $this->assertFalse($clarity['character_data']['rage_state']['active']);
  }

}
