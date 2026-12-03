<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\EffectMutationContractService;
use Drupal\dungeoncrawler_content\Service\EncounterActionExecutor;
use Drupal\dungeoncrawler_content\Service\SpellDefinitionCompilerService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class SpellDefinitionCompilerServiceTest extends UnitTestCase {

  public function testCompilesAreaSpellAndSelectionIntoCommonRequest(): void {
    $compiler = new SpellDefinitionCompilerService(
      new EffectMutationContractService()
    );
    $request = $compiler->compile([
      'id' => 'fireburst',
      'area' => '30-foot burst',
      'requires_attack_roll' => FALSE,
      'save_type' => 'basic_reflex',
      'damage_roll_policy' => 'shared',
      'target_selection_policy' => [
        'mode' => 'choose_up_to',
        'minimum' => 1,
        'maximum' => 2,
      ],
      'damage' => [[
        'formula' => '6d6',
        'type' => 'fire',
      ]],
      'mutations' => [[
        'kind' => 'terrain_overlay',
        'overlay' => 'fire',
      ]],
    ], [
      'scope' => 'participant',
      'id' => 'caster-1',
      'participant_id' => 1,
    ], [
      [
        'scope' => 'participant',
        'id' => 'enemy-1',
        'participant_id' => 2,
      ],
      [
        'scope' => 'hex',
        'id' => '3:4',
      ],
    ], [
      'spell_dc' => 23,
    ]);
    $this->assertSame('area', $request['targeting']['mode']);
    $this->assertSame(
      'choose_up_to',
      $request['targeting']['selection_policy']['mode']
    );
    $this->assertSame('save', $request['check_plan']['kind']);
    $this->assertSame(
      'terrain_overlay',
      $request['effect_spec']['mutations'][0]['kind']
    );
  }

  public function testSelectableAreaSpellShapeUsesOneCanonicalTemplate(): void {
    $executor = (new \ReflectionClass(EncounterActionExecutor::class))
      ->newInstanceWithoutConstructor();
    $normalize = new \ReflectionMethod(
      $executor,
      'normalizeAreaTemplate'
    );
    $normalize->setAccessible(TRUE);
    $template = $normalize->invoke(
      $executor,
      ['area_shape' => 'cone'],
      ['area' => '60-foot line or 30-foot cone']
    );
    $this->assertSame('cone', $template['shape']);
    $this->assertSame(30, $template['size_ft']);

    $this->expectException(\RuntimeException::class);
    $normalize->invoke(
      $executor,
      [],
      ['area' => '60-foot line or 30-foot cone']
    );
  }

}
