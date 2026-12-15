<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group character_canonicalization
 */
class CharacterCanonicalizerTest extends UnitTestCase {

  public function testCanonicalizerProjectsLegacyFlatPayload(): void {
    $canonicalizer = new CharacterCanonicalizer(
      $this->createMock(Connection::class)
    );

    $canonical = $canonicalizer->canonicalizeCharacterData([
      'name' => 'Scout',
      'ancestry' => 'Human',
      'class' => 'fighter',
      'level' => 1,
      'actions' => ['available_actions' => ['feat' => ['at_will' => []]]],
      'goals' => 'Protect the camp',
    ]);

    $this->assertSame('Scout', $canonical['name']);
    $this->assertSame('character-state-v1', $canonical['schema_version']);
    $this->assertSame('Human', $canonical['ancestry']);
    $this->assertContains('Protect the camp', $canonical['goals']);
    $this->assertArrayHasKey('feat', $canonical['actions']['availableActions']);
  }

}
