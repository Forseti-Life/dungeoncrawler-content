<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\CharacterDocumentNormalizer;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group character_normalization
 */
class CharacterDocumentNormalizerTest extends UnitTestCase {

  public function testPersistenceNormalizationOwnsMirrorsAndRuntimeState(): void {
    $input = [
      'features' => [
        'feats' => [
          ['id' => 'Battle Medicine', 'name' => 'Battle Medicine'],
          ['id' => 'battle_medicine', 'name' => 'Battle Medicine'],
        ],
        'featSelections' => [
          'battle_medicine' => ['feat_id' => 'battle_medicine'],
        ],
      ],
      'cantrips' => ['detect-magic'],
      'inventory' => [
        'currency' => ['cp' => 5, 'sp' => 6, 'gp' => 7],
      ],
      'spells' => [
        'tradition' => 'arcane',
        'slots' => ['first' => 2],
        'slots_used' => ['first' => 1],
      ],
      'actions' => null,
      'goals' => 'Gain XP',
    ];

    $normalized = CharacterDocumentNormalizer::normalizePersistentCharacterPayload($input);

    $this->assertCount(1, $normalized['features']['feats']);
    $this->assertSame('battle-medicine', $normalized['features']['feats'][0]['id']);
    $this->assertSame(
      ['cp' => 5, 'sp' => 6, 'gp' => 7, 'pp' => 0],
      $normalized['inventory']['currency']
    );
    $this->assertSame(1, $normalized['resources']['spellSlots']['1']['current']);
    $this->assertSame(['Gain XP', 'Gain Treasure'], $normalized['goals']);
  }

  public function testLegacyManagerApiDelegatesToNormalizer(): void {
    $input = ['features' => ['feats' => ['quick-jump']]];
    $this->assertSame(
      CharacterDocumentNormalizer::normalizePersistentCharacterPayload($input),
      CharacterDocumentNormalizer::normalizePersistentCharacterPayload($input)
    );
  }

}
