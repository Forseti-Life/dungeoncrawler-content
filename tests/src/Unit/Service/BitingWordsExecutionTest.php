<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group spell_effect
 */
class BitingWordsExecutionTest extends UnitTestCase {

  public function testInitialAttackAndHeighteningUseSharedDamagePath(): void {
    $hit = $this->resolve(1, 'success');
    $critical = $this->resolve(1, 'critical_success');
    $heightened = $this->resolve(2, 'success');

    $this->assertSame(12, $hit['damage']);
    $this->assertSame(24, $critical['damage']);
    $this->assertSame(24, $heightened['damage']);
    $this->assertSame('sonic', $hit['damage_type']);
  }

  public function testRegistrationAllowsTwoFollowUpAttacksTotalingThree(): void {
    $executor = (new \ReflectionClass(
      EncounterActionExecutor::class
    ))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      EncounterActionExecutor::class,
      'registerSustainedSpell'
    );
    $state = ['round' => 4, 'spells' => ['sustained' => []]];
    $method->invokeArgs($executor, [
      &$state,
      'caster',
      [
        'id' => 'biting-words',
        'duration' => '1 minute',
        'repeat_action' => [
          'type' => 'spell_attack',
          'spell_id' => 'biting-words',
          'once_per_turn' => TRUE,
          'maximum_uses' => 2,
        ],
      ],
      1,
      [[
        'scope' => 'participant',
        'id' => 'caster',
        'entity_ref' => 'caster',
      ]],
      [],
    ]);
    $entry = $state['spells']['sustained']['caster']['biting-words'];

    $this->assertSame(2, $entry['repeat_uses_remaining']);
    $this->assertSame('spell_attack', $entry['repeat_action']['type']);
    $this->assertTrue($entry['repeat_action']['once_per_turn']);
    $this->assertNotNull($entry['expires_at']);
  }

  /**
   * @return array{damage:int,damage_type:string}
   */
  private function resolve(int $rank, string $degree): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'caster',
        'entity_ref' => '{"entity_id":"caster"}',
      ], [
        'id' => 2,
        'entity_id' => 'target',
        'entity_ref' => '{"entity_id":"target"}',
      ]],
    ]);
    $number = $this->createMock(NumberGenerationService::class);
    $number->method('rollPathfinderDie')
      ->willReturnCallback(
        static fn(int $sides): int => $sides
      );
    $service = new SpellEffectResolverService(
      $encounters,
      $number,
      $this->createMock(ConditionManager::class),
      new CombatResolutionContractService(),
      new EffectRollModifierService($number, new CombatCalculator())
    );
    $result = $service->resolveBatch(
      9,
      'caster',
      ['target'],
      [
        'id' => 'biting-words',
        'name' => 'Biting Words',
        'rank' => 1,
        'requires_attack_roll' => TRUE,
        'heightened_scaling' => [[
          'label' => '+1',
          'type' => 'step',
          'step' => 1,
          'text' => 'The damage increases by 2d6.',
        ]],
        'damage' => [[
          'formula' => '2d6',
          'type' => 'sonic',
          'persistent' => FALSE,
        ]],
      ],
      $rank,
      20,
      8,
      2,
      NULL,
      [
        'roll' => 20,
        'total' => 30,
        'degree' => $degree,
      ]
    );

    return [
      'damage' => (int) $result['target_results'][0]['damage'],
      'damage_type' => (string) (
        $result['damage_packets'][0]['damage_type'] ?? 'sonic'
      ),
    ];
  }

}
