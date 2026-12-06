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

  public function testStoredAttackTextCarriesModifierSources(): void {
    $reflection = new \ReflectionClass(CharacterViewController::class);
    $controller = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('normalizeAttackEntry');
    $context = [
      'basicInfo' => ['level' => 2],
      'abilities' => [
        'strength' => 10,
        'dexterity' => 16,
        'intelligence' => 18,
      ],
    ];
    $dagger = $method->invoke(
      $controller,
      'Dagger +6 (1d4+0 piercing, agile, finesse)',
      $context
    );
    $staff = $method->invoke(
      $controller,
      'Staff +5 (1d4 bludgeoning, two-hand d8)',
      $context
    );
    $arcane = $method->invoke(
      $controller,
      'Arcane Dart +7 (force)',
      $context
    );

    $this->assertSame(
      6,
      array_sum(array_column($dagger['breakdown'], 'value'))
    );
    $this->assertSame(
      5,
      array_sum(array_column($staff['breakdown'], 'value'))
    );
    $this->assertSame(
      7,
      array_sum(array_column($arcane['breakdown'], 'value'))
    );
    $this->assertContains(
      'Dexterity modifier',
      array_column($dagger['breakdown'], 'label')
    );
    $this->assertContains(
      'Item / stored adjustment',
      array_column($staff['breakdown'], 'label')
    );
    $this->assertTrue($arcane['damage_unrecorded']);
    $this->assertStringContainsString(
      'not recorded',
      $arcane['notes']
    );
  }

  public function testGeneralModifiersExposeAbilityProficiencyAndOther(): void {
    $reflection = new \ReflectionClass(CharacterViewController::class);
    $controller = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('buildModifierBreakdown');
    $parts = $method->invoke(
      $controller,
      11,
      'Wisdom',
      2,
      'Expert',
      2
    );
    $this->assertSame(
      11,
      array_sum(array_column($parts, 'value'))
    );
    $this->assertSame(
      ['Wisdom modifier', 'Expert proficiency', 'Item / other adjustments'],
      array_column($parts, 'label')
    );
  }

  public function testInventoryUsesCanonicalSlotAndActionContract(): void {
    $reflection = new \ReflectionClass(CharacterViewController::class);
    $controller = $reflection->newInstanceWithoutConstructor();
    $method = $reflection->getMethod('buildInventoryDisplayData');
    $result = $method->invoke($controller, [
      'carried' => [[
        'id' => 'dagger',
        'item_id' => 'dagger',
        'item_instance_id' => 'dagger-1',
        'name' => 'Dagger',
        'type' => 'weapon',
        'inventory_metadata' => [
          'equippable' => TRUE,
          'equip_slot' => 'held',
          'hand_slots_required' => 1,
        ],
      ]],
      'slotState' => ['main_hand' => NULL, 'off_hand' => NULL],
    ]);

    $this->assertCount(17, $result['slots']);
    $this->assertSame(
      ['main_hand', 'off_hand'],
      array_column(
        $result['items'][0]['compatible_slots'],
        'key'
      )
    );
    $this->assertSame(
      'weapon',
      $result['items'][0]['filter_category']
    );
  }

}
