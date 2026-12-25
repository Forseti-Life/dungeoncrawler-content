<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer;
use Drupal\dungeoncrawler_content\Service\CharacterBuilder;
use Drupal\dungeoncrawler_content\Service\CharacterCompletionService;
use Drupal\dungeoncrawler_content\Service\CharacterQuickPlayBuilder;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group character_builder
 */
class CharacterBuilderTest extends UnitTestCase {

  public function testBuilderCreatesCanonicalLevelOneDocument(): void {
    $document = (new CharacterBuilder())->buildCharacterJson(
      'Scout',
      'Human',
      'fighter'
    );

    $character = $document['character'];
    $this->assertSame('Scout', $character['name']);
    $this->assertSame(1, $character['level']);
    $this->assertSame(18, $character['hit_points']['max']);
    $this->assertSame('fighter', $character['class']['name']);
    $this->assertSame('Human', $character['ancestry']['name']);
    $this->assertSame(15, $character['equipment']['currency']['gold']);
  }

  public function testBuilderAppliesExplicitAbilityBoosts(): void {
    $document = (new CharacterBuilder())->buildCharacterJson(
      'Mage',
      'Human',
      'wizard',
      ['ability_boosts' => ['intelligence' => 4]]
    );

    $this->assertSame(
      14,
      $document['character']['ability_scores']['intelligence']['score']
    );
  }

  public function testBuilderOwnsCompletedStoredPayloadAssembly(): void {
    $quick_play = new CharacterQuickPlayBuilder();
    $canonicalizer = new CharacterCanonicalizer(
      $this->createMock(Connection::class),
      quickPlayBuilder: $quick_play
    );
    $builder = new CharacterBuilder(
      NULL,
      $canonicalizer,
      new CharacterCompletionService($canonicalizer, $quick_play)
    );

    $payload = $builder->buildStoredPayload(
      'Scout',
      'Human',
      'fighter',
      ['step' => 8, 'wizard_complete' => TRUE]
    );

    $this->assertSame('Scout', $payload['name']);
    $this->assertTrue((bool) $payload['wizard_complete']);
    $this->assertSame(8, $payload['step']);
    $this->assertArrayHasKey('inventory', $payload);
    $this->assertSame(
      'athletics',
      $payload['class_skill_choice']
    );
    $this->assertSame(
      'Expert',
      $payload['class_proficiencies']['martial_weapons']
    );
    $this->assertSame(
      'Trained',
      $payload['class_proficiencies']['class_dc']
    );
    $this->assertSame(
      ['reactive-strike', 'shield-block'],
      array_column($payload['features']['classFeatures'], 'id')
    );
    $this->assertNotContains(
      'Athletics',
      $payload['trained_skills']
    );
    $athletics = array_values(array_filter(
      $payload['skills'],
      static fn(array $skill): bool => strtolower((string) ($skill['name'] ?? '')) === 'athletics'
    ));
    $this->assertSame('trained', $athletics[0]['proficiency'] ?? NULL);
  }

}
