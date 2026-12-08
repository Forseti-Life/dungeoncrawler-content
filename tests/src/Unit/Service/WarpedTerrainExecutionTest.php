<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CombatCalculator;
use Drupal\dungeoncrawler_content\Service\CombatResolutionContractService;
use Drupal\dungeoncrawler_content\Service\ConditionManager;
use Drupal\dungeoncrawler_content\Service\EffectRollModifierService;
use Drupal\dungeoncrawler_content\Service\EncounterStateService;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\NumberGenerationService;
use Drupal\dungeoncrawler_content\Service\SpellEffectResolverService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group spell_effect
 */
class WarpedTerrainExecutionTest extends UnitTestCase {

  public function testIllusionBindsSpellDcAndDifficultTerrain(): void {
    $service = (new \ReflectionClass(
      SpellEffectResolverService::class
    ))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      SpellEffectResolverService::class,
      'materializeRuntimeMutation'
    );
    $mutation = $method->invoke(
      $service,
      [
        'kind' => 'effect_instance_upsert',
        'value_payload' => [
          'kind' => 'terrain_illusion',
          'sense' => 'sight',
          'difficult_terrain' => TRUE,
          'bind_spell_dc' => TRUE,
          'use_spell_dc_for_disbelief' => TRUE,
        ],
      ],
      [
        'spell_dc' => 24,
      ],
      'warped-terrain',
      1
    );
    $payload = $mutation['value_payload'];

    $this->assertSame(24, $payload['spell_dc']);
    $this->assertSame(24, $payload['disbelief_dc']);
    $this->assertTrue($payload['difficult_terrain']);
  }

  public function testThreeActionCastMaterializesFifteenFootBurst(): void {
    $executor = (new \ReflectionClass(
      EncounterActionExecutor::class
    ))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(
      EncounterActionExecutor::class,
      'materializeSpellAreaForRank'
    );

    $spell = $method->invoke(
      $executor,
      [
        'id' => 'warped-terrain',
        'area' => '5-foot burst',
        'area_options' => [
          'shape' => 'burst',
          'size_ft' => 5,
        ],
        'area_action_increment_ft' => 5,
      ],
      1,
      3
    );

    $this->assertSame(15, $spell['area_options']['size_ft']);
    $this->assertSame('15-foot burst', $spell['area']);
  }

}
