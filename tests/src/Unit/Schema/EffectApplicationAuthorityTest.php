<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Schema;

use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group effect_framework
 */
class EffectApplicationAuthorityTest extends UnitTestCase {

  public function testCanonicalActionProducersDoNotMutateHpOrConditionsDirectly(): void {
    $root = dirname(__DIR__, 4);
    $files = [
      'src/Service/SpellEffectResolverService.php',
      'src/Service/CombatEngine.php',
      'src/Service/ReactionHandler.php',
      'src/Service/EncounterPhaseHandlerRouteExecutionCorePartATrait.php',
      'src/Service/EncounterPhaseHandlerRouteExecutionCorePartBTrait.php',
      'src/Service/EncounterPhaseHandlerRouteExecutionSupportTrait.php',
    ];
    foreach ($files as $file) {
      $source = (string) file_get_contents($root . '/' . $file);
      $this->assertStringNotContainsString(
        'conditionManager->applyCondition',
        $source,
        $file
      );
      $this->assertStringNotContainsString(
        'hpManager->applyDamage',
        $source,
        $file
      );
      $this->assertStringNotContainsString(
        'hpManager->applyHealing',
        $source,
        $file
      );
    }
  }

  public function testLegacyActionProcessorStrikeAndSpellPathsAreDisabled(): void {
    $source = (string) file_get_contents(
      dirname(__DIR__, 4) . '/src/Service/ActionProcessor.php'
    );
    $this->assertStringContainsString(
      'Legacy ActionProcessor strike path is disabled',
      $source
    );
    $this->assertStringContainsString(
      'Legacy ActionProcessor spell path is disabled',
      $source
    );
  }

}
