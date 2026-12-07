<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\CombatEffectModifierService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EffectLifecycleService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\HexUtilityService;
use Drupal\dungeoncrawler_content\Service\MovementResolverService;
use Drupal\dungeoncrawler_content\Service\SensoryPerceptionService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group condition_effect
 */
class AdaptSelfExecutionTest extends UnitTestCase {

  /**
   * @dataProvider optionProvider
   */
  public function testSelectedAdaptationAppliesCorrectDuration(
    string $option,
    int $duration_seconds
  ): void {
    $result = $this->resolver()->resolveBatch(
      9,
      'cleric',
      [],
      $this->spell(),
      1,
      15,
      0,
      2,
      NULL,
      NULL,
      ['adapt_self_option' => $option]
    );

    $mutations = $result['target_results'][0]['mutations'];
    $condition = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'condition_apply'
    ))[0];
    $adjudication = array_values(array_filter(
      $mutations,
      static fn(array $mutation): bool =>
        ($mutation['kind'] ?? '') === 'gm_adjudication'
    ))[0];

    $this->assertSame('adapt_self', $condition['condition']);
    $this->assertSame(
      $duration_seconds,
      $condition['duration']['seconds']
    );
    $this->assertSame(
      $option,
      $condition['value_payload']['adaptation']
    );
    $this->assertSame(
      'adapt_self_cosmetic',
      $adjudication['value_payload']['adjudication_type']
    );
  }

  public static function optionProvider(): array {
    return [
      'swim' => ['swim', 60],
      'water breathing' => ['water_breathing', 60],
      'darkvision' => ['darkvision', 60],
      'severe heat' => ['severe_heat', 600],
      'severe cold' => ['severe_cold', 600],
    ];
  }

  public function testMissingAdaptationChoiceIsRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage(
      "Spell 'adapt_self' requires runtime input 'adapt_self_option'."
    );
    $this->resolver()->resolveBatch(
      9,
      'cleric',
      [],
      $this->spell(),
      1,
      15,
      0,
      2
    );
  }

  public function testConditionFeedsSwimmingAndDarkvisionConsumers(): void {
    $effects = $this->environmentEffects([
      'cleric' => ['swim', 'darkvision'],
    ]);
    $movement = new MovementResolverService(
      new HexUtilityService(),
      NULL,
      $effects
    );
    $participant = [
      'id' => 1,
      'entity_id' => 'cleric',
      'speed' => 25,
      'entity_ref' => '{"entity_id":"cleric","speed":25}',
    ];

    $this->assertSame(10, $movement->getCreatureSpeed(
      $participant,
      'swim'
    ));
    $this->assertFalse(
      $movement->getAquaticModifiers(
        $participant,
        ['is_underwater' => TRUE]
      )['flat_footed']
    );

    $sensory = new SensoryPerceptionService($effects);
    $context = $sensory->resolveCheckContext(
      [
        'entity_id' => 'cleric',
        'position' => ['q' => 0, 'r' => 0],
      ],
      [
        'entity_id' => 'target',
        'position' => ['q' => 1, 'r' => 0],
      ],
      [
        'sense' => 'vision',
        'light_level' => 'dark',
      ]
    );
    $this->assertTrue($context['available']);
  }

  private function environmentEffects(
    array $adaptations
  ): CombatEffectModifierService {
    $lifecycle = $this->createMock(EffectLifecycleService::class);
    $lifecycle->method('activeTargetEffects')
      ->willReturnCallback(
        static function (string $scope, string $target) use (
          $adaptations
        ): array {
          return array_map(
            static fn(string $adaptation): array => [
              'value_payload' => [
                'kind' => 'environmental_adaptation',
                'adaptation' => $adaptation,
              ],
            ],
            (array) ($adaptations[$target] ?? [])
          );
        }
      );
    $number = new NumberGenerationService();
    return new CombatEffectModifierService(
      $lifecycle,
      new EffectRollModifierService($number, new CombatCalculator())
    );
  }

  private function resolver(): SpellEffectResolverService {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ]],
    ]);
    $number = new NumberGenerationService();
    return new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
  }

  private function spell(): array {
    $document = json_decode(
      (string) file_get_contents(
        dirname(__DIR__, 4)
        . '/content/intermediary/'
        . 'divine_mysteries_spells_intermediary.json'
      ),
      TRUE,
      512,
      JSON_THROW_ON_ERROR
    );
    foreach ((array) ($document['records'] ?? []) as $record) {
      if (($record['content_id'] ?? '') === 'adapt_self') {
        return $record['schema_data'];
      }
    }
    throw new \RuntimeException('Adapt Self contract is unavailable.');
  }

}
