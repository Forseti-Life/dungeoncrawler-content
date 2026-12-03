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

}
