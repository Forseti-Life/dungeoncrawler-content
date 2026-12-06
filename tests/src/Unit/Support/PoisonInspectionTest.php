<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Support;

use Drupal\dungeoncrawler_content\Support\PoisonInspection;
use PHPUnit\Framework\TestCase;

/**
 * @group dungeoncrawler_content
 */
class PoisonInspectionTest extends TestCase {

  public function testDetectsCanonicalPoisonWithoutExposingTypesByDefault(): void {
    $result = PoisonInspection::inspect([
      'conditions' => [[
        'condition_type' => 'persistent_damage_poison',
      ]],
      'traits' => ['venomous'],
    ], FALSE);

    $this->assertTrue($result['poisonous']);
    $this->assertSame([], $result['poison_types']);
  }

  public function testExposesPoisonTypesForHeightenedInspection(): void {
    $result = PoisonInspection::inspect([
      'item_id' => 'poisonous_cloak',
      'poisons' => ['wyvern venom', 'deathcap'],
    ], TRUE);

    $this->assertTrue($result['poisonous']);
    $this->assertContains('wyvern venom', $result['poison_types']);
    $this->assertContains('poisonous_cloak', $result['poison_types']);
  }

  public function testCleanStateIsNotPoisonous(): void {
    $this->assertFalse(
      PoisonInspection::inspect([
        'conditions' => [['condition_type' => 'sickened']],
        'traits' => ['animal'],
      ], TRUE)['poisonous']
    );
  }

}
