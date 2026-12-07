<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group bard
 */
class LingeringCompositionExecutionTest extends UnitTestCase {

  public function testPendingCastDefersFocusSpend(): void {
    $executor = $this->executor();
    $game_state = ['turn' => []];
    $method = new \ReflectionMethod(
      EncounterActionExecutor::class,
      'deferNextCastMetamagic'
    );
    $arguments = [
      'bard-1',
      [
        'id' => 'lingering_composition',
        'name' => 'Lingering Composition',
      ],
      ['required_class' => 'bard'],
      [
        'basicInfo' => ['class' => 'bard'],
        'resources' => ['focusPoints' => ['current' => 2]],
      ],
      &$game_state,
    ];
    $result = $method->invokeArgs($executor, $arguments);

    $this->assertTrue($result['cast']);
    $this->assertTrue($result['focus_point_deferred']);
    $this->assertSame(2, $result['focus_points_remaining']);
    $this->assertSame(
      'lingering_composition',
      $game_state['turn']['metamagic_pending']['bard-1']
    );
  }

  /**
   * @dataProvider outcomeProvider
   */
  public function testPerformanceOutcome(
    int $roll,
    string $degree,
    int $duration,
    bool $spend_focus_point
  ): void {
    $method = new \ReflectionMethod(
      EncounterActionExecutor::class,
      'resolveNextCastMetamagicCheck'
    );
    $result = $method->invoke(
      $this->executor(),
      $this->metamagicContract(),
      'lingering_composition',
      'performance',
      15,
      5,
      $roll
    );

    $this->assertSame($degree, $result['degree']);
    $this->assertSame($duration, $result['duration_rounds']);
    $this->assertSame($spend_focus_point, $result['spend_focus_point']);
  }

  public static function outcomeProvider(): array {
    return [
      'critical success' => [20, 'critical_success', 4, TRUE],
      'success' => [10, 'success', 3, TRUE],
      'failure' => [9, 'failure', 1, FALSE],
      'critical failure' => [1, 'critical_failure', 0, TRUE],
    ];
  }

  public function testOutcomeOverridesEveryMutationDuration(): void {
    $method = new \ReflectionMethod(
      EncounterActionExecutor::class,
      'materializeMetamagicDuration'
    );
    $spell = [
      'duration' => '1 round',
      'mutations' => [
        [
          'kind' => 'modifier_effect',
          'duration' => ['type' => 'rounds', 'remaining' => 1],
        ],
        [
          'kind' => 'modifier_effect',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 6],
        ],
      ],
    ];
    $spell = $method->invoke(
      $this->executor(),
      $spell,
      4
    );

    $this->assertSame('4 rounds', $spell['duration']);
    foreach ($spell['mutations'] as $mutation) {
      $this->assertSame(
        ['type' => 'rounds', 'remaining' => 4],
        $mutation['duration']
      );
    }
  }

  private function executor(): EncounterActionExecutor {
    $executor = (new \ReflectionClass(
      EncounterActionExecutor::class
    ))->newInstanceWithoutConstructor();
    $calculator = new \ReflectionProperty(
      EncounterActionExecutor::class,
      'combatCalculator'
    );
    $calculator->setValue($executor, new CombatCalculator());
    return $executor;
  }

  private function metamagicContract(): array {
    return [
      'outcomes' => [
        'critical_success' => [
          'duration_rounds' => 4,
          'spend_focus_point' => TRUE,
        ],
        'success' => [
          'duration_rounds' => 3,
          'spend_focus_point' => TRUE,
        ],
        'failure' => [
          'duration_rounds' => 1,
          'spend_focus_point' => FALSE,
        ],
        'critical_failure' => [
          'duration_rounds' => 0,
          'spend_focus_point' => TRUE,
        ],
      ],
    ];
  }

}
