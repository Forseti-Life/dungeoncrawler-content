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
class WildMorphExecutionTest extends UnitTestCase {

  public function testSelectedMorphConditionsExposeNamedCapabilities(): void {
    $result = $this->resolve(1, ['untamed-form']);
    $payload = $result['target_results'][0]['mutations'][0]
      ['value_payload'];

    $this->assertSame(['Untamed Form'], $payload['condition_names']);
    $this->assertSame(
      'untamed-claws',
      $payload['attack_profiles'][0]['id']
    );
    $this->assertSame(
      '1d6',
      $payload['attack_profiles'][0]['damage']
    );
    $this->assertStringContainsString(
      'Untamed claws',
      $payload['stock_phrases'][0]
    );
  }

  public function testRankSixCombinesPersistentAttackAndReachChoices(): void {
    $result = $this->resolve(
      6,
      ['insect-shape', 'plant-shape']
    );
    $payload = $result['target_results'][0]['mutations'][0]
      ['value_payload'];

    $this->assertCount(2, $payload['condition_names']);
    $this->assertSame(10, $payload['unarmed_reach_ft']);
    $this->assertSame(15, $payload['weapon_reach_ft']);
    $this->assertSame(
      ['formula' => '2d6', 'damage_type' => 'poison'],
      $payload['attack_profiles'][0]['persistent_on_hit']
    );
  }

  public function testRankLimitsNumberOfSelections(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->resolve(1, ['untamed-form', 'plant-shape']);
  }

  /**
   * @param array<int, string> $choices
   *
   * @return array<string, mixed>
   */
  private function resolve(int $rank, array $choices): array {
    $encounters = $this->createMock(EncounterStateService::class);
    $encounters->method('getState')->willReturn([
      'participants' => [[
        'id' => 1,
        'entity_id' => 'druid',
        'entity_ref' => '{"entity_id":"druid"}',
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

    return $service->resolveBatch(
      9,
      'druid',
      ['druid'],
      [
        'id' => 'wild-morph',
        'name' => 'Wild Morph',
        'rank' => 1,
        'mutations' => [[
          'kind' => 'effect_instance_upsert',
          'target_scopes' => ['participant'],
          'definition_id' => 'spell-wild-morph',
          'duration' => ['type' => 'fixed_seconds', 'seconds' => 60],
          'value_payload' => [
            'kind' => 'temporary_grant_set',
            'runtime_selection_input' => 'wild_morph_choices',
            'morph_options' => [
              'untamed-form' => [
                'condition_name' => 'Untamed Form',
                'stock_phrase' => 'Untamed claws lengthen.',
                'attack_profile' => [
                  'id' => 'untamed-claws',
                  'damage' => '1d6',
                  'damage_type' => 'slashing',
                ],
                'rank_6_persistent_damage' => [
                  'formula' => '2d6',
                  'damage_type' => 'bleed',
                ],
              ],
              'insect-shape' => [
                'condition_name' => 'Insect Shape',
                'stock_phrase' => 'Untamed jaws form.',
                'attack_profile' => [
                  'id' => 'untamed-jaws',
                  'damage' => '1d8',
                  'damage_type' => 'piercing',
                ],
                'rank_6_persistent_damage' => [
                  'formula' => '2d6',
                  'damage_type' => 'poison',
                ],
              ],
              'plant-shape' => [
                'condition_name' => 'Plant Shape',
                'stock_phrase' => 'Vines extend.',
                'unarmed_reach_ft' => 10,
                'weapon_reach_ft' => 15,
              ],
            ],
          ],
        ]],
      ],
      $rank,
      15,
      0,
      1,
      NULL,
      NULL,
      [
        'wild_morph_choices' => $choices,
        'eligible_morph_options' => [
          'untamed-form',
          'insect-shape',
          'plant-shape',
        ],
      ]
    );
  }

}
