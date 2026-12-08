<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group spell_effect
 */
class SynchronizeExecutionTest extends UnitTestCase {

  public function testSelectedTimestampBindsExactTimedMarkerToEachTarget(): void {
    $expiry = time() + 3600;
    $result = $this->resolve($expiry);

    $this->assertCount(2, $result['target_results']);
    foreach ($result['target_results'] as $target) {
      $mutation = $target['mutations'][0];
      $this->assertSame($expiry, $mutation['expires_at']);
      $this->assertSame(
        86400,
        $mutation['duration']['seconds']
      );
      $this->assertSame(
        'timed_marker',
        $mutation['value_payload']['kind']
      );
      $this->assertSame(
        3,
        $mutation['value_payload']['flash_count']
      );
      $this->assertSame(
        'second',
        $mutation['value_payload']['precision']
      );
    }
  }

  public function testSelectedTimestampIsRequired(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage(
      "Spell 'synchronize' requires numeric runtime input 'synchronize_at'."
    );
    $this->resolve(NULL);
  }

  /**
   * @return array<string, mixed>
   */
  private function resolve(?int $expiry): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally-one',
        'entity_ref' => '{"entity_id":"ally-one"}',
      ], [
        'id' => 3,
        'entity_id' => 'ally-two',
        'entity_ref' => '{"entity_id":"ally-two"}',
      ]],
    ]);
    $number = new NumberGenerationService();
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $context = $expiry === NULL ? [] : ['synchronize_at' => $expiry];

    return $service->resolveBatch(
      9,
      'caster',
      ['ally-one', 'ally-two'],
      [
        'id' => 'synchronize',
        'name' => 'Synchronize',
        'rank' => 1,
        'duration' => '24 hours',
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-synchronize-sigil',
          'effect_name' => 'Synchronize sigil',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 86400],
          'runtime_bindings' => [
            'expires_at' => 'synchronize_at',
          ],
          'application_policy' => [
            'replace_target_definition' => TRUE,
          ],
          'value_payload' => [
            'kind' => 'timed_marker',
            'flash_count' => 3,
            'visibility' => 'dim',
            'precision' => 'second',
          ],
        ]],
      ],
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      $context
    );
  }

}
