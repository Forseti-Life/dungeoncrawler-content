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
class SweetDreamExecutionTest extends UnitTestCase {

  public function testDreamChoicesMaterializeExactDelayedBonuses(): void {
    $choices = [
      'intelligence_skill' => [[
        'skill:arcana',
        'skill:crafting',
        'skill:occultism',
        'skill:society',
      ], 1],
      'charisma_skill' => [[
        'skill:deception',
        'skill:diplomacy',
        'skill:intimidation',
        'skill:performance',
      ], 1],
      'speed' => [['speed'], 5],
    ];
    foreach ($choices as $choice => [$stats, $value]) {
      $result = $this->resolve($choice);
      $mutations = $result['target_results'][0]['mutations'];
      $unconscious = array_values(array_filter(
        $mutations,
        static fn(array $mutation): bool =>
          ($mutation['condition'] ?? '') === 'unconscious'
      ))[0];
      $benefit = array_values(array_filter(
        $mutations,
        static fn(array $mutation): bool =>
          ($mutation['definition_id'] ?? '')
            === 'spell-sweet-dream-benefit'
      ))[0];

      $this->assertSame(600, $unconscious['duration']['seconds']);
      $this->assertSame($stats, $benefit['value_payload']['stats']);
      $this->assertSame($value, $benefit['value_payload']['value']);
      $this->assertSame(
        60,
        $benefit['application_policy']['activation_delay']['seconds']
      );
      $this->assertSame(
        ['unconscious'],
        $benefit['application_policy']['activation_delay']
          ['requires_target_conditions']
      );
    }
  }

  public function testDreamMechanicalChoiceIsRequired(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage(
      "Spell 'sweet-dream' requires an allowed effect stat."
    );
    $this->resolve(NULL);
  }

  /**
   * @return array<string, mixed>
   */
  private function resolve(?string $choice): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'cleric',
        'entity_ref' => '{"entity_id":"cleric"}',
      ], [
        'id' => 2,
        'entity_id' => 'ally',
        'entity_ref' => '{"entity_id":"ally"}',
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
    $contract = [
      'id' => 'sweet-dream',
      'name' => 'Sweet Dream',
      'rank' => 1,
      'spell_type' => 'focus',
      'duration' => '10 minutes',
      'mutations' => [[
        'kind' => 'condition_apply',
        'target_scopes' => ['participant'],
        'condition' => 'unconscious',
        'value' => 0,
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 600],
      ], [
        'kind' => 'effect_instance_upsert',
        'target_scopes' => ['participant'],
        'definition_id' => 'spell-sweet-dream-benefit',
        'duration' => ['type' => 'fixed_seconds', 'seconds' => 600],
        'application_policy' => [
          'replace_source_definition' => TRUE,
          'activation_delay' => [
            'seconds' => 60,
            'requires_target_conditions' => ['unconscious'],
            'on_requirement_break' => 'cancel',
          ],
        ],
        'value_payload' => [
          'kind' => 'modifier_effect',
          'stats' => [],
          'allowed_stats' => [
            'intelligence_skill',
            'charisma_skill',
            'speed',
          ],
          'values_by_stat' => [
            'intelligence_skill' => 1,
            'charisma_skill' => 1,
            'speed' => 5,
          ],
          'modifier_type' => 'status',
        ],
      ]],
    ];
    $context = $choice === NULL ? [] : ['effect_stat' => $choice];

    return $service->resolveBatch(
      9,
      'cleric',
      ['ally'],
      $contract,
      1,
      15,
      0,
      3,
      NULL,
      NULL,
      $context
    );
  }

}
