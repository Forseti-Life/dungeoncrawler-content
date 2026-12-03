<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatEngine;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group combat
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\CombatEngine
 */
class CombatEngineTest extends UnitTestCase {

  /**
   * @covers ::decodeParticipantEntityRef
   */
  public function testDecodeParticipantEntityRefDecodesValidJson(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'decodeParticipantEntityRef');
    $method->setAccessible(TRUE);

    $decoded = $method->invoke($service, [
      'entity_ref' => '{"entity_id":"pc-42","detection_states":{"npc-9":"hidden"}}',
    ]);

    $this->assertSame('pc-42', $decoded['entity_id']);
    $this->assertSame('hidden', $decoded['detection_states']['npc-9']);
  }

  /**
   * @covers ::decodeParticipantEntityRef
   */
  public function testDecodeParticipantEntityRefReturnsEmptyArrayWhenUnset(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'decodeParticipantEntityRef');
    $method->setAccessible(TRUE);

    $this->assertSame([], $method->invoke($service, []));
    $this->assertSame([], $method->invoke($service, ['entity_ref' => '']));
  }

  /**
   * @covers ::decodeParticipantEntityRef
   */
  public function testDecodeParticipantEntityRefReturnsNullOnInvalidJson(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'decodeParticipantEntityRef');
    $method->setAccessible(TRUE);

    $this->assertNull($method->invoke($service, ['entity_ref' => '{invalid-json']));
  }

  /**
   * @covers ::resolveStrikeFailureDamage
   */
  public function testResolveStrikeFailureDamageUsesSharedModes(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $number_generation = $this->createMock(NumberGenerationService::class);
    $number_generation->method('rollPathfinderDie')->with(8)->willReturn(6);
    $property = new \ReflectionProperty(CombatEngine::class, 'numberGeneration');
    $property->setValue($service, $number_generation);
    $method = new \ReflectionMethod($service, 'resolveStrikeFailureDamage');
    $method->setAccessible(TRUE);

    $this->assertSame(2, $method->invoke($service, '2d8+3', 'weapon_dice_count'));
    $this->assertSame(3, $method->invoke($service, '2d8+3', 'fixed_addends'));
    $this->assertSame(6, $method->invoke($service, '2d8+3', 'one_weapon_die'));
    $this->assertSame(0, $method->invoke($service, '2d8+3', ''));
  }

  /**
   * @covers ::consumeTemporaryAttackBonus
   */
  public function testConsumeTemporaryAttackBonusUsesHighestAndExpiresNextRound(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'consumeTemporaryAttackBonus');
    $method->setAccessible(TRUE);
    $state = [
      'temporary_attack_bonuses' => [
        ['bonus' => 1, 'bonus_type' => 'circumstance', 'created_round' => 4],
        ['bonus' => 2, 'bonus_type' => 'circumstance', 'created_round' => 4],
      ],
    ];

    $this->assertSame(2, $method->invokeArgs($service, [&$state, 4]));
    $this->assertSame([], $state['temporary_attack_bonuses']);

    $expired = ['temporary_attack_bonuses' => [
      ['bonus' => 2, 'created_round' => 4],
    ]];
    $this->assertSame(0, $method->invokeArgs($service, [&$expired, 5]));
  }

  public function testResolveRageArmorClassPenaltyUsesCanonicalState(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'resolveRageArmorClassPenalty');
    $method->setAccessible(TRUE);

    $this->assertSame(-1, $method->invoke($service, ['rage_state' => ['active' => TRUE]]));
    $this->assertSame(0, $method->invoke($service, ['rage_state' => ['active' => FALSE]]));
    $this->assertSame(-3, $method->invoke($service, [
      'rage_state' => [
        'active' => TRUE,
        'come_and_get_me' => TRUE,
        'come_and_get_me_ac_penalty' => -2,
      ],
    ]));
  }

  public function testResolveCriticalWeaponExtraDamageUsesWeaponDie(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $number_generation = $this->createMock(NumberGenerationService::class);
    $number_generation->method('rollPathfinderDie')->with(8)->willReturn(7);
    $property = new \ReflectionProperty(CombatEngine::class, 'numberGeneration');
    $property->setValue($service, $number_generation);
    $method = new \ReflectionMethod($service, 'resolveCriticalWeaponExtraDamage');
    $method->setAccessible(TRUE);

    $this->assertSame(14, $method->invoke($service, '1d8+4', 2));
  }

  public function testBrutalCriticalResolvesPersistentBleedMutation(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $number_generation = $this->createMock(NumberGenerationService::class);
    $number_generation->method('rollPathfinderDie')->with(8)->willReturn(5);
    $number_property = new \ReflectionProperty(CombatEngine::class, 'numberGeneration');
    $number_property->setValue($service, $number_generation);
    $condition_property = new \ReflectionProperty(
      CombatEngine::class,
      'conditionManager'
    );
    $condition_property->setValue(
      $service,
      $this->createMock(ConditionManager::class)
    );
    $method = new \ReflectionMethod($service, 'resolveCriticalPersistentDamage');
    $method->setAccessible(TRUE);

    $mutation = $method->invoke($service, 99, [
      'damage_dice' => '1d8+4',
      'critical_persistent_damage' => [
        'condition' => 'persistent_damage_bleed',
        'weapon_damage_dice_multiplier' => 2,
      ],
    ], 44);

    $this->assertSame('persistent_damage', $mutation['kind']);
    $this->assertSame(10, $mutation['amount']);
  }

  /**
   * @covers ::resolveActiveDefenseBonus
   */
  public function testResolveActiveDefenseBonusUsesHighestSameRoundBonus(): void {
    $service = (new \ReflectionClass(CombatEngine::class))
      ->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod($service, 'resolveActiveDefenseBonus');
    $method->setAccessible(TRUE);
    $state = ['active_defense_bonuses' => [
      ['bonus' => 2, 'created_round' => 4],
      ['bonus' => 1, 'created_round' => 4],
      ['bonus' => 4, 'created_round' => 3],
    ]];

    $this->assertSame(2, $method->invoke($service, $state, 4));
    $this->assertSame(0, $method->invoke($service, $state, 5));
  }

}
