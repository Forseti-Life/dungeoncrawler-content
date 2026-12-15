<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer;
use Drupal\dungeoncrawler_content\Service\CharacterCompletionService;
use Drupal\dungeoncrawler_content\Service\CharacterQuickPlayBuilder;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group character_completion
 */
class CharacterCompletionServiceTest extends UnitTestCase {

  public function testCompletionServiceFillsMissingCharacterDefaults(): void {
    $builder = new CharacterQuickPlayBuilder();
    $service = new CharacterCompletionService(
      new CharacterCanonicalizer(
        $this->createMock(Connection::class),
        quickPlayBuilder: $builder
      ),
      $builder
    );

    $completed = $service->completeCharacterData([
      'name' => 'Scout',
      'ancestry' => 'Human',
      'class' => 'fighter',
      'wizard_complete' => TRUE,
    ]);

    $this->assertSame('Scout', $completed['name']);
    $this->assertSame('fighter', $completed['class']);
    $this->assertNotSame('', $completed['heritage']);
    $this->assertNotSame('', $completed['class_feat']);
    $this->assertNotEmpty($completed['inventory']['carried']);
    $this->assertContains('Gain XP', $completed['goals']);
  }

}
