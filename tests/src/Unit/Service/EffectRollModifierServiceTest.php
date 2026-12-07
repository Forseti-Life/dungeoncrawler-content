<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class EffectRollModifierServiceTest extends UnitTestCase {

  public function testRollOptionsCanSupplyStoredD20WithoutRerolling(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->expects($this->never())->method('rollPathfinderDie');
    $service = new EffectRollModifierService(
      $numbers,
      new CombatCalculator()
    );

    $check = $service->resolveCheck(
      4,
      20,
      [],
      NULL,
      ['forced_roll' => 17]
    );

    $this->assertSame(17, $check['natural_roll']);
    $this->assertSame(21, $check['total']);
  }

  public function testModifiersUseOneTypedStackingPolicy(): void {
    $service = new EffectRollModifierService(
      new NumberGenerationService(),
      new CombatCalculator()
    );
    $result = $service->applyModifiers(5, [
      ['source' => 'status-a', 'type' => 'status', 'value' => 2],
      ['source' => 'status-b', 'type' => 'status', 'value' => 3],
      ['source' => 'circumstance', 'type' => 'circumstance', 'value' => 1],
      ['source' => 'penalty-a', 'type' => 'status', 'value' => -1],
      ['source' => 'penalty-b', 'type' => 'status', 'value' => -2],
      ['source' => 'untyped', 'type' => 'untyped', 'value' => 4],
    ]);
    $this->assertSame(11, $result['value']);
    $this->assertCount(4, $result['applied']);
    $this->assertCount(2, $result['ignored']);
  }

  public function testCheckAndDamageRollsPreserveTrace(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->method('rollPathfinderDie')->willReturnCallback(
      static fn(int $size): int => $size === 20 ? 15 : 4
    );
    $service = new EffectRollModifierService(
      $numbers,
      new CombatCalculator()
    );
    $check = $service->resolveCheck(
      7,
      20,
      [['source' => 'circumstance', 'type' => 'circumstance', 'value' => 2]]
    );
    $this->assertSame(24, $check['total']);
    $this->assertSame('success', $check['degree']);
    $damage = $service->rollFormula('2d6+3');
    $this->assertSame([4, 4], $damage['rolls']);
    $this->assertSame(11, $damage['total']);
  }

  public function testFortuneAndMisfortuneCancelToOneRoll(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->expects($this->once())
      ->method('rollPathfinderDie')
      ->with(20)
      ->willReturn(8);
    $service = new EffectRollModifierService(
      $numbers,
      new CombatCalculator()
    );

    $check = $service->resolveCheck(
      5,
      13,
      [],
      NULL,
      ['fortune' => TRUE, 'misfortune' => TRUE]
    );

    $this->assertSame([8], $check['natural_rolls']);
    $this->assertSame(8, $check['natural_roll']);
    $this->assertSame(13, $check['total']);
  }

  public function testMisfortuneAloneUsesLowerOfTwoRolls(): void {
    $numbers = $this->createMock(NumberGenerationService::class);
    $numbers->expects($this->exactly(2))
      ->method('rollPathfinderDie')
      ->willReturnOnConsecutiveCalls(17, 6);
    $service = new EffectRollModifierService(
      $numbers,
      new CombatCalculator()
    );

    $check = $service->resolveCheck(
      5,
      13,
      [],
      NULL,
      ['misfortune' => TRUE]
    );

    $this->assertSame([17, 6], $check['natural_rolls']);
    $this->assertSame(6, $check['natural_roll']);
    $this->assertSame(11, $check['total']);
  }

}
