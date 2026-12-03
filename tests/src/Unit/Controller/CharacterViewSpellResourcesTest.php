<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Controller;

use Drupal\dungeoncrawler_content\Controller\CharacterViewController;
use Drupal\Tests\UnitTestCase;

/**
 * @group dungeoncrawler_content
 * @group character_sheet
 */
class CharacterViewSpellResourcesTest extends UnitTestCase {

  public function testSpellResourceSummaryPromotesKnownPreparedAndSlots(): void {
    $reflection = new \ReflectionClass(CharacterViewController::class);
    $controller = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('buildSpellsDisplayData');
    $result = $method->invoke($controller, [
      'spells' => [
        'tradition' => 'arcane',
        'casting_type' => 'prepared',
        'spellbook_size' => 12,
        'cantrips' => [],
        'first_level' => [],
        'spell_repertoire' => [],
        'prepared_spells' => [
          'first' => ['magic-missile', 'mage-armor'],
        ],
        'signature_spells' => [
          'first' => ['magic-missile'],
        ],
        'slots' => ['first' => 4],
        'slots_used' => ['first' => 2],
      ],
      'resources' => [
        'spellSlots' => [
          '1' => ['current' => 2, 'max' => 4],
        ],
        'focusPoints' => ['current' => 1, 'max' => 1],
      ],
    ]);

    $summary = $result['resource_summary'];
    $this->assertSame(2, $summary['prepared_count']);
    $this->assertSame(1, $summary['signature_count']);
    $this->assertSame(12, $summary['spellbook_size']);
    $this->assertSame(1, $summary['focus_current']);
    $this->assertSame(1, $summary['focus_max']);
    $this->assertSame(2, $summary['slots'][0]['current']);
    $this->assertSame(4, $summary['slots'][0]['max']);
  }

}
