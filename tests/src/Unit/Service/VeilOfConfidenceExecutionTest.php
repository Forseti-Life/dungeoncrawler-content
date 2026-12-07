<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\UnifiedStateEffectEngine;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group condition_effect
 */
class VeilOfConfidenceExecutionTest extends UnitTestCase {

  public function testIncomingFearIsReducedAndCriticalFailureReverses(): void {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->with('participant', 'cleric')
      ->willReturn([[
        'definition_id' => 'spell-veil-of-confidence',
        'value_payload' => [
          'kind' => 'condition_value_adjustment',
          'condition' => 'frightened',
          'delta' => -1,
          'degree_adjustments' => [
            'critical_failure' => [
              'delta' => 1,
              'expire_effect' => TRUE,
            ],
          ],
        ],
      ]]);
    $lifecycle->expects($this->once())
      ->method('expireTargetEffectDefinition')
      ->with(
        'participant',
        'cleric',
        'spell-veil-of-confidence'
      )
      ->willReturn(1);
    $service = new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService(
        new NumberGenerationService(),
        new CombatCalculator()
      )
    );

    $success = $service->resolveIncomingCondition(
      'cleric',
      'frightened',
      2,
      'success'
    );
    $critical_failure = $service->resolveIncomingCondition(
      'cleric',
      'frightened',
      2,
      'critical_failure'
    );

    $this->assertSame(1, $success['value']);
    $this->assertSame(3, $critical_failure['value']);
    $this->assertSame(
      ['spell-veil-of-confidence'],
      $critical_failure['expired']
    );
  }

  public function testCastReducesExistingFrightenedByOne(): void {
    $conditions = $this->createMock(ConditionManager::class);
    $conditions->method('getConditionValue')
      ->with(10, 'frightened', 4)
      ->willReturn(3);
    $conditions->expects($this->once())
      ->method('setConditionValueExact')
      ->with(
        10,
        'frightened',
        2,
        NULL,
        'spell:veil-of-confidence',
        4
      );
    $engine = new UnifiedStateEffectEngine(
      new CombatResolutionContractService(),
      $conditions
    );

    $result = $engine->applyConditionMutation(
      10,
      [
        'kind' => 'condition_adjust',
        'condition' => 'frightened',
        'value' => -1,
      ],
      [
        'encounter_id' => 4,
        'action_id' => 'spell:veil-of-confidence',
        'target' => [
          'scope' => 'participant',
          'id' => 'cleric',
          'participant_id' => 10,
        ],
      ]
    );

    $this->assertSame(3, $result['before']);
    $this->assertSame(2, $result['value']);
  }

  public function testCanonicalContractContainsBothVeilMutations(): void {
    $document = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4)
        . '/content/intermediary/core_rulebook_spells_intermediary.json'
      ),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    $contract = NULL;
    foreach ((array) ($document['records'] ?? []) as $record) {
      if (($record['content_id'] ?? '') === 'veil_of_confidence') {
        $contract = $record['schema_data'] ?? NULL;
        break;
      }
    }

    $this->assertSame(
      ['condition_adjust', 'effect_instance_upsert'],
      array_column($contract['mutations'], 'kind')
    );
    $payload = $contract['mutations'][1]['value_payload'];
    $this->assertSame('frightened', $payload['condition']);
    $this->assertSame(-1, $payload['delta']);
    $this->assertTrue(
      $payload['degree_adjustments']['critical_failure']['expire_effect']
    );
  }

}
