<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CharacterLevelingService;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group progression_ui
 */
class CharacterProgressionUiContractTest extends UnitTestCase {

  public function testParameterizedFeatsExposeServerOwnedSchemas(): void {
    $service = new CharacterLevelingService(
      $this->createMock(Connection::class)
    );
    $method = new \ReflectionMethod($service, 'buildFeatUiSchema');
    $assurance = $method->invoke(
      $service,
      'assurance',
      ['basicInfo' => ['class' => 'fighter']]
    );
    $this->assertSame('skill', $assurance[0]['name']);
    $this->assertGreaterThan(0, count($assurance[0]['options']));

    $cantrips = $method->invoke(
      $service,
      'cantrip-expansion-wizard',
      ['basicInfo' => ['class' => 'wizard']]
    );
    $this->assertSame('multi_select', $cantrips[0]['type']);
    $this->assertSame(2, $cantrips[0]['min']);
    $this->assertSame(2, $cantrips[0]['max']);
  }

  public function testSpellManagementHelpersKeepCanonicalMirrorsTogether(): void {
    $service = new CharacterLevelingService(
      $this->createMock(Connection::class)
    );
    $add = new \ReflectionMethod($service, 'addManagedSpell');
    $remove = new \ReflectionMethod($service, 'removeManagedSpell');
    $character = [
      'basicInfo' => ['class' => 'sorcerer'],
      'sorcerer_state' => ['repertoire' => []],
      'spells' => ['spell_repertoire' => []],
    ];
    $add->invokeArgs(
      $service,
      [&$character, 'sorcerer', 1, 'magic-missile']
    );
    $this->assertContains(
      'magic-missile',
      $character['sorcerer_state']['repertoire']
    );
    $this->assertContains(
      'magic-missile',
      $character['spells']['spell_repertoire']['first']
    );
    $remove->invokeArgs(
      $service,
      [&$character, 'sorcerer', 'magic-missile']
    );
    $this->assertNotContains(
      'magic-missile',
      $character['sorcerer_state']['repertoire']
    );
    $this->assertNotContains(
      'magic-missile',
      $character['spells']['spell_repertoire']['first']
    );
  }

  public function testRankedSpellNormalizationUsesCanonicalRankKeys(): void {
    $service = new CharacterLevelingService(
      $this->createMock(Connection::class)
    );
    $method = new \ReflectionMethod(
      $service,
      'normalizeRankedSpellCollection'
    );
    $ranked = $method->invoke($service, [
      1 => [['id' => 'heal']],
      '3' => ['fireball'],
    ]);
    $this->assertSame(['heal'], $ranked['first']);
    $this->assertSame(['fireball'], $ranked['third']);
  }

}
