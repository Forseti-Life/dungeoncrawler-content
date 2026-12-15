<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Database\StatementInterface;
use Drupal\dungeoncrawler_content\Service\SpellCatalogService;
use Drupal\Tests\UnitTestCase;

/**
 * Unit tests for SpellCatalogService — Chapter 7 spellcasting rules.
 *
 * Covers:
 *   - Cantrip auto-heightening (AC-001)
 *   - Focus spell effective rank (AC-002)
 *   - Focus pool size capped at 3 (AC-003)
 *   - Heightened effects: specific-rank and cumulative-delta entries
 *   - Spontaneous caster heightening gate
 *   - Innate spell daily usage and reset
 *   - Cast time phase validation (Exploration-trait spells blocked in encounters)
 *   - Spell data model validation
 *
 * @group dungeoncrawler_content
 * @group spells
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\SpellCatalogService
 */
class SpellCatalogServiceTest extends UnitTestCase {

  private SpellCatalogService $service;

  protected function setUp(): void {
    parent::setUp();
    $this->service = new SpellCatalogService();
  }

  public function testLegacySpellCatalogsAreOwnedBySpellCatalogService(): void {
    $this->assertNotEmpty(SpellCatalogService::SPELLS);
    $this->assertNotEmpty(SpellCatalogService::RITUALS);
    $this->assertNotEmpty(SpellCatalogService::APG_SPELLS);
    $this->assertNotEmpty(SpellCatalogService::SOM_SPELLS);
  }

  public function testSpellSelectionAndResourceHelpersAreOwnedBySpellCatalogService(): void {
    $this->assertSame(
      'intelligence',
      SpellCatalogService::getClassSpellcastingAbility('wizard')
    );
    $payload = SpellCatalogService::buildSpellSelectionPayload(
      'wizard',
      'arcane',
      ['detect-magic'],
      ['magic-missile']
    );
    $this->assertSame(['detect-magic'], $payload['cantrips']);
    $this->assertSame(['magic-missile'], $payload['spells_first']);
    $normalized = SpellCatalogService::normalizeSpellcastingResources(
      ['slots' => ['first' => 2], 'slots_used' => ['first' => 1]],
      [],
      'wizard'
    );
    $this->assertSame(1, $normalized['resources']['spellSlots']['1']['current']);
    $this->assertSame(1, $normalized['spells']['slots_used']['first']);
  }

  /**
   * @covers ::getSpell
   * @covers ::getRegistryCatalog
   * @covers ::fetchRegistrySpellRows
   */
  public function testGetSpellFailsWhenRegistryIsUnavailable(): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Spell registry database connection is unavailable.');
    $this->service->getSpell('message');
  }

  /**
   * @covers ::getSpellsByTradition
   * @covers ::getRegistryCatalog
   * @covers ::scoreRegistrySpellRecord
   */
  public function testGetSpellsByTraditionDeduplicatesAndSortsCanonicalRows(): void {
    $statement = $this->createMock(StatementInterface::class);
    $statement->method('fetchAll')->willReturn([
      (object) [
        'content_id' => 'shield',
        'name' => 'Shield',
        'level' => 0,
        'tags' => '["arcane","divine","occult"]',
        'schema_data' => json_encode([
          'id' => 'shield',
          'name' => 'Shield',
          'rank' => 0,
          'school' => 'abjuration',
          'rarity' => 'common',
          'traditions' => ['arcane', 'divine', 'occult'],
          'description_snippet' => 'A shield of magical force',
        ]),
      ],
      (object) [
        'content_id' => 'detect_magic',
        'name' => 'Detect Magic',
        'level' => 0,
        'tags' => '["arcane","divine","occult","primal"]',
        'schema_data' => json_encode([
          'id' => 'detect_magic',
          'name' => 'Detect Magic',
          'rank' => 0,
          'school' => 'divination',
          'rarity' => 'common',
          'traditions' => ['arcane', 'divine', 'occult', 'primal'],
          'description_snippet' => 'Sense whether',
        ]),
      ],
      (object) [
        'content_id' => 'detect-magic',
        'name' => 'Detect Magic',
        'level' => 0,
        'tags' => '["arcane","divine","occult","primal"]',
        'schema_data' => json_encode([
          'id' => 'detect-magic',
          'name' => 'Detect Magic',
          'rank' => 0,
          'school' => 'divination',
          'rarity' => 'common',
          'traditions' => ['arcane', 'divine', 'occult', 'primal'],
          'description' => 'Sense whether magic is nearby and determine the strength of the aura.',
          'description_snippet' => 'Sense whether',
        ]),
      ],
    ]);

    $query = $this->createMock(SelectInterface::class);
    $query->method('fields')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('execute')->willReturn($statement);

    $schema = $this->getMockBuilder(\stdClass::class)
      ->addMethods(['tableExists'])
      ->getMock();
    $schema->method('tableExists')->with('dungeoncrawler_content_registry')->willReturn(TRUE);

    $database = $this->createMock(Connection::class);
    $database->method('schema')->willReturn($schema);
    $database->method('select')->with('dungeoncrawler_content_registry', 'r')->willReturn($query);

    $service = new SpellCatalogService($database);
    $spells = $service->getSpellsByTradition('arcane', 0);

    $this->assertSame(['detect-magic', 'shield'], array_column($spells, 'id'));
    $this->assertSame('description', $spells[0]['description_source']);
    $this->assertSame(
      'Sense whether magic is nearby and determine the strength of the aura.',
      $spells[0]['description']
    );
  }

  /**
   * @covers ::buildRegistrySpellRecord
   * @covers ::normalizeSpellRecord
   */
  public function testBuildRegistrySpellRecordTreatsFragmentAsSnippetFallback(): void {
    $service = new class extends SpellCatalogService {

      public function __construct() {}

      public function buildRecordForTest(object $row): ?array {
        $record = $this->buildRegistrySpellRecord($row);
        return $record === NULL ? NULL : $this->normalizeSpellRecord($record);
      }

    };

    $record = $service->buildRecordForTest((object) [
      'content_id' => 'detect-magic',
      'name' => 'Detect Magic',
      'level' => 0,
      'tags' => '["arcane","divine","occult","primal"]',
      'schema_data' => json_encode([
        'id' => 'detect-magic',
        'name' => 'Detect Magic',
        'rank' => 0,
        'spell_type' => 'cantrip',
        'school' => 'divination',
        'rarity' => 'common',
        'traditions' => ['arcane', 'divine', 'occult', 'primal'],
        'description' => 'Sense whether',
        'description_snippet' => 'Sense whether',
      ]),
    ]);

    $this->assertNotNull($record);
    $this->assertSame('Sense whether', $record['description']);
    $this->assertSame('description_snippet', $record['description_source']);
  }

  /**
   * @covers ::buildRegistrySpellRecord
   * @covers ::normalizeSpellRecord
   */
  public function testBuildRegistrySpellRecordAppendsOutcomeSummary(): void {
    $service = new class extends SpellCatalogService {

      public function __construct() {}

      public function buildRecordForTest(object $row): ?array {
        $record = $this->buildRegistrySpellRecord($row);
        return $record === NULL ? NULL : $this->normalizeSpellRecord($record);
      }

    };

    $record = $service->buildRecordForTest((object) [
      'content_id' => 'tanglefoot',
      'name' => 'Tanglefoot',
      'level' => 0,
      'tags' => '["arcane","primal","cantrip","attack","conjuration"]',
      'schema_data' => json_encode([
        'id' => 'tanglefoot',
        'name' => 'Tanglefoot',
        'rank' => 0,
        'spell_type' => 'cantrip',
        'school' => 'conjuration',
        'rarity' => 'common',
        'traditions' => ['arcane', 'primal'],
        'description' => 'A vine covered in sticky sap appears from thin air, flicking from your hand and lashing itself to the target. Attempt a spell attack against the target.',
        'effects' => [
          'outcomes' => [
            'Critical Success' => 'The target gains the immobilized condition and takes a -10-foot circumstance penalty to its Speeds for 1 round.',
            'Success' => 'The target takes a -10-foot circumstance penalty to its Speeds for 1 round.',
          ],
        ],
      ]),
    ]);

    $this->assertNotNull($record);
    $this->assertStringContainsString('Critical Success:', $record['description']);
    $this->assertStringContainsString('Success: The target takes a -10-foot circumstance penalty', $record['description']);
  }

  // -------------------------------------------------------------------------
  // Cantrip auto-heightening
  // -------------------------------------------------------------------------

  /**
   * @covers ::computeCantripEffectiveRank
   */
  public function testCantripEffectiveRankLevel1(): void {
    $this->assertSame(1, $this->service->computeCantripEffectiveRank(1));
  }

  /**
   * @covers ::computeCantripEffectiveRank
   */
  public function testCantripEffectiveRankLevel5(): void {
    // ceil(5/2) = 3
    $this->assertSame(3, $this->service->computeCantripEffectiveRank(5));
  }

  /**
   * @covers ::computeCantripEffectiveRank
   */
  public function testCantripEffectiveRankLevel10(): void {
    // ceil(10/2) = 5
    $this->assertSame(5, $this->service->computeCantripEffectiveRank(10));
  }

  /**
   * @covers ::computeCantripEffectiveRank
   */
  public function testCantripEffectiveRankLevel20(): void {
    // ceil(20/2) = 10 (maximum)
    $this->assertSame(10, $this->service->computeCantripEffectiveRank(20));
  }

  /**
   * @covers ::computeCantripEffectiveRank
   */
  public function testCantripEffectiveRankClampsBelow1(): void {
    $this->assertSame(1, $this->service->computeCantripEffectiveRank(0));
  }

  // -------------------------------------------------------------------------
  // Focus spell effective rank (same formula as cantrips)
  // -------------------------------------------------------------------------

  /**
   * @covers ::computeFocusSpellEffectiveRank
   */
  public function testFocusSpellEffectiveRankMatchesCantripFormula(): void {
    for ($level = 1; $level <= 20; $level++) {
      $expected = (int) ceil($level / 2);
      $this->assertSame(
        $expected,
        $this->service->computeFocusSpellEffectiveRank($level),
        "Focus spell rank mismatch at character level {$level}."
      );
    }
  }

  // -------------------------------------------------------------------------
  // Focus pool size (hard cap = 3)
  // -------------------------------------------------------------------------

  /**
   * @covers ::computeFocusPoolSize
   */
  public function testFocusPoolSizeCapAt3(): void {
    $this->assertSame(3, $this->service->computeFocusPoolSize([
      'focus_pool_size' => 99,
    ]));
  }

  /**
   * @covers ::computeFocusPoolSize
   */
  public function testFocusPoolSizeFromExplicitValue(): void {
    $this->assertSame(2, $this->service->computeFocusPoolSize([
      'focus_pool_size' => 2,
    ]));
  }

  /**
   * @covers ::computeFocusPoolSize
   */
  public function testFocusPoolSizeFromSourcesArray(): void {
    $this->assertSame(2, $this->service->computeFocusPoolSize([
      'focus_sources' => ['wild_shape', 'domain_spell'],
    ]));
  }

  /**
   * @covers ::computeFocusPoolSize
   */
  public function testFocusPoolSizeFrom4SourcesCapAt3(): void {
    $this->assertSame(3, $this->service->computeFocusPoolSize([
      'focus_sources' => ['a', 'b', 'c', 'd'],
    ]));
  }

  /**
   * @covers ::computeFocusPoolSize
   */
  public function testFocusPoolSizeZeroWhenEmpty(): void {
    $this->assertSame(0, $this->service->computeFocusPoolSize([]));
  }

  // -------------------------------------------------------------------------
  // Heightened effects
  // -------------------------------------------------------------------------

  /**
   * @covers ::computeHeightenedEffect
   */
  public function testHeightenedEffectAtBaseRankNoChange(): void {
    $spell = [
      'id'       => 'fireball',
      'name'     => 'Fireball',
      'rank'     => 3,
      'effect_text' => 'You deal 6d6 fire damage.',
      'heightened_entries' => [
        ['type' => 'specific', 'rank' => 5, 'additional_text' => 'Damage increases by 2d6.'],
      ],
    ];

    $result = $this->service->computeHeightenedEffect($spell, 3);

    $this->assertSame([], $result['heightened_applied']);
    $this->assertStringNotContainsString('increases by', $result['effect_text']);
  }

  /**
   * @covers ::computeHeightenedEffect
   */
  public function testHeightenedEffectSpecificRankApplied(): void {
    $spell = [
      'id'       => 'fireball',
      'name'     => 'Fireball',
      'rank'     => 3,
      'effect_text' => 'You deal 6d6 fire damage.',
      'heightened_entries' => [
        [
          'type'            => 'specific',
          'rank'            => 5,
          'additional_text' => 'Damage increases by 2d6.',
          'modified_fields' => ['damage' => '10d6'],
        ],
      ],
    ];

    $result = $this->service->computeHeightenedEffect($spell, 5);

    $this->assertCount(1, $result['heightened_applied']);
    $this->assertStringContainsString('increases by 2d6', $result['effect_text']);
    $this->assertSame('10d6', $result['damage']);
    $this->assertSame(5, $result['cast_rank']);
  }

  /**
   * @covers ::computeHeightenedEffect
   */
  public function testHeightenedEffectCumulativeAppliedOnce(): void {
    $spell = [
      'id'       => 'magic_missile',
      'name'     => 'Magic Missile',
      'rank'     => 1,
      'effect_text' => 'You fire one missile for 1d4+1 force.',
      'heightened_entries' => [
        [
          'type'            => 'cumulative',
          'rank_delta'      => 2,
          'additional_text' => 'Fire one additional missile.',
        ],
      ],
    ];

    // Cast at rank 3: base=1, delta=2 → floor((3-1)/2) = 1 step
    $result = $this->service->computeHeightenedEffect($spell, 3);

    $this->assertCount(1, $result['heightened_applied']);
    $this->assertStringContainsString('one additional missile', $result['effect_text']);
  }

  /**
   * @covers ::computeHeightenedEffect
   */
  public function testHeightenedEffectCumulativeAppliedTwice(): void {
    $spell = [
      'id'       => 'magic_missile',
      'name'     => 'Magic Missile',
      'rank'     => 1,
      'effect_text' => 'You fire one missile.',
      'heightened_entries' => [
        [
          'type'            => 'cumulative',
          'rank_delta'      => 2,
          'additional_text' => ' Additional missile.',
        ],
      ],
    ];

    // Cast at rank 5: floor((5-1)/2) = 2 steps
    $result = $this->service->computeHeightenedEffect($spell, 5);

    $this->assertCount(2, $result['heightened_applied']);
    // effect_text should have the additional text appended twice
    $this->assertSame(2, substr_count($result['effect_text'], 'Additional missile.'));
  }

  // -------------------------------------------------------------------------
  // Spontaneous caster heightening gate
  // -------------------------------------------------------------------------

  /**
   * @covers ::canHeightenSpontaneous
   */
  public function testPreparedCasterCanAlwaysHeighten(): void {
    $result = $this->service->canHeightenSpontaneous(
      ['casting_type' => 'prepared'],
      'fireball',
      7
    );

    $this->assertTrue($result['can_heighten']);
  }

  /**
   * @covers ::canHeightenSpontaneous
   */
  public function testSpontaneousCasterCanHeightenViaRepertoire(): void {
    $result = $this->service->canHeightenSpontaneous(
      [
        'casting_type'    => 'spontaneous',
        'spell_repertoire' => ['5' => ['fireball', 'lightning_bolt']],
      ],
      'fireball',
      5
    );

    $this->assertTrue($result['can_heighten']);
    $this->assertStringContainsString('known at the target rank', $result['reason']);
  }

  /**
   * @covers ::canHeightenSpontaneous
   */
  public function testSpontaneousCasterCanHeightenViaSignatureSpell(): void {
    $result = $this->service->canHeightenSpontaneous(
      [
        'casting_type'    => 'spontaneous',
        'signature_spells' => ['fireball'],
        'spell_repertoire' => [],
      ],
      'fireball',
      9
    );

    $this->assertTrue($result['can_heighten']);
    $this->assertStringContainsString('Signature spell', $result['reason']);
  }

  /**
   * @covers ::canHeightenSpontaneous
   */
  public function testSpontaneousCasterBlockedWithoutRepertoireOrSignature(): void {
    $result = $this->service->canHeightenSpontaneous(
      [
        'casting_type'    => 'spontaneous',
        'signature_spells' => [],
        'spell_repertoire' => ['3' => ['fireball']],  // only known at 3
      ],
      'fireball',
      5
    );

    $this->assertFalse($result['can_heighten']);
    $this->assertStringContainsString('cannot heighten', $result['reason']);
  }

  // -------------------------------------------------------------------------
  // Innate spell daily usage
  // -------------------------------------------------------------------------

  /**
   * @covers ::validateInnateSpellUse
   */
  public function testInnateCantripsAreUnlimited(): void {
    $entity = [
      'innate_spells' => [
        'detect_magic' => ['is_cantrip' => TRUE, 'used_today' => TRUE],
      ],
    ];

    $result = $this->service->validateInnateSpellUse($entity, 'detect_magic');
    $this->assertTrue($result['can_use']);
    $this->assertStringContainsString('unlimited', $result['reason']);
  }

  /**
   * @covers ::validateInnateSpellUse
   */
  public function testInnateNonCantripBlockedAfterUse(): void {
    $entity = [
      'innate_spells' => [
        'invisibility' => ['is_cantrip' => FALSE, 'used_today' => TRUE],
      ],
    ];

    $result = $this->service->validateInnateSpellUse($entity, 'invisibility');
    $this->assertFalse($result['can_use']);
    $this->assertStringContainsString('already used today', $result['reason']);
  }

  /**
   * @covers ::validateInnateSpellUse
   */
  public function testInnateNonCantripAllowedWhenNotUsed(): void {
    $entity = [
      'innate_spells' => [
        'invisibility' => ['is_cantrip' => FALSE, 'used_today' => FALSE],
      ],
    ];

    $result = $this->service->validateInnateSpellUse($entity, 'invisibility');
    $this->assertTrue($result['can_use']);
  }

  /**
   * @covers ::validateInnateSpellUse
   */
  public function testInnateSpellNotOnCharacterReturnsFailure(): void {
    $result = $this->service->validateInnateSpellUse([], 'fireball');
    $this->assertFalse($result['can_use']);
  }

  /**
   * @covers ::markInnateSpellUsed
   * @covers ::resetInnateSpells
   */
  public function testInnateSpellMarkAndReset(): void {
    $entity = [
      'innate_spells' => [
        'invisibility' => ['is_cantrip' => FALSE, 'used_today' => FALSE],
      ],
    ];

    $this->service->markInnateSpellUsed($entity, 'invisibility');
    $this->assertTrue($entity['innate_spells']['invisibility']['used_today']);

    $this->service->resetInnateSpells($entity);
    $this->assertFalse($entity['innate_spells']['invisibility']['used_today']);
  }

  /**
   * @covers ::resetInnateSpells
   */
  public function testResetInnateSpellsLeavesCantripsAlone(): void {
    $entity = [
      'innate_spells' => [
        'detect_magic' => ['is_cantrip' => TRUE, 'used_today' => TRUE],
        'invisibility'  => ['is_cantrip' => FALSE, 'used_today' => TRUE],
      ],
    ];

    $this->service->resetInnateSpells($entity);

    // Non-cantrip should be reset.
    $this->assertFalse($entity['innate_spells']['invisibility']['used_today']);
    // Cantrip's used_today flag is left unchanged.
    $this->assertTrue($entity['innate_spells']['detect_magic']['used_today']);
  }

  // -------------------------------------------------------------------------
  // Cast time phase validation
  // -------------------------------------------------------------------------

  /**
   * @covers ::validateCastTimeForPhase
   */
  public function testEncounterBlocksLongCastTimes(): void {
    foreach (['one_minute', 'ten_minutes', 'one_hour'] as $cast_time) {
      $result = $this->service->validateCastTimeForPhase($cast_time, 'encounter');
      $this->assertFalse($result['valid'], "Expected '{$cast_time}' to be blocked in encounter phase.");
      $this->assertStringContainsString('Exploration trait', $result['error']);
    }
  }

  /**
   * @covers ::validateCastTimeForPhase
   */
  public function testEncounterAllowsShortCastTimes(): void {
    foreach (['1 action', '2 actions', '3 actions', 'reaction', 'free action'] as $cast_time) {
      $result = $this->service->validateCastTimeForPhase($cast_time, 'encounter');
      $this->assertTrue($result['valid'], "Expected '{$cast_time}' to be allowed in encounter phase.");
    }
  }

  /**
   * @covers ::validateCastTimeForPhase
   */
  public function testExplorationAllowsLongCastTimes(): void {
    $result = $this->service->validateCastTimeForPhase('ten_minutes', 'exploration');
    $this->assertTrue($result['valid']);
    $this->assertNull($result['error']);
  }

  // -------------------------------------------------------------------------
  // Spell data model validation
  // -------------------------------------------------------------------------

  /**
   * @covers ::validateSpellData
   */
  public function testValidateSpellDataPassesForWellFormedSpell(): void {
    $spell = [
      'id'         => 'fireball',
      'name'       => 'Fireball',
      'rank'       => 3,
      'traditions' => ['arcane', 'primal'],
      'school'     => 'evocation',
    ];

    $errors = $this->service->validateSpellData($spell);
    $this->assertEmpty($errors);
  }

  /**
   * @covers ::validateSpellData
   */
  public function testValidateSpellDataRejectsMissingId(): void {
    $errors = $this->service->validateSpellData([
      'name' => 'Fireball',
      'rank' => 3,
    ]);

    $this->assertNotEmpty($errors);
    $this->assertStringContainsString('id', $errors[0]);
  }

  /**
   * @covers ::validateSpellData
   */
  public function testValidateSpellDataRejectsInvalidTradition(): void {
    $errors = $this->service->validateSpellData([
      'id'         => 'fireball',
      'name'       => 'Fireball',
      'rank'       => 3,
      'traditions' => ['arcane', 'shadow'],  // shadow is not valid
    ]);

    $this->assertNotEmpty($errors);
    $found = array_filter($errors, fn($e) => str_contains($e, 'shadow'));
    $this->assertNotEmpty($found);
  }

  /**
   * @covers ::validateSpellData
   */
  public function testValidateSpellDataRejectsInvalidSchool(): void {
    $errors = $this->service->validateSpellData([
      'id'     => 'fireball',
      'name'   => 'Fireball',
      'rank'   => 3,
      'school' => 'pyromancy',  // not a valid school
    ]);

    $this->assertNotEmpty($errors);
    $found = array_filter($errors, fn($e) => str_contains($e, 'school'));
    $this->assertNotEmpty($found);
  }

  /**
   * @covers ::validateSpellData
   */
  public function testValidateSpellDataAllowsChoiceBasedSaveTypes(): void {
    $errors = $this->service->validateSpellData([
      'id' => 'shadow-blast',
      'name' => 'Shadow Blast',
      'rank' => 5,
      'traditions' => ['arcane', 'occult', 'divine'],
      'save_type' => 'basic_reflex_or_will_choice',
    ]);

    $this->assertEmpty($errors);
  }

  /**
   * @covers ::validateSpellData
   */
  public function testValidateSpellDataAllowsNaSaveType(): void {
    $errors = $this->service->validateSpellData([
      'id' => 'angelic-wings',
      'name' => 'Angelic Wings',
      'rank' => 3,
      'traditions' => ['divine'],
      'save_type' => 'NA',
    ]);

    $this->assertEmpty($errors);
  }

  /**
   * @covers ::loadRegistryCatalog
   * @covers ::fetchRegistrySpellRows
   * @covers ::buildRegistrySpellRecord
   * @covers ::getRegistryCatalog
   * @covers ::getSpell
   */
  public function testRegistrySpellRowsProvideCanonicalSpellLookups(): void {
    $service = new TestableSpellCatalogService([
      (object) [
        'content_id' => 'message',
        'name' => 'Message',
        'level' => 0,
        'tags' => json_encode(['arcane', 'occult']),
        'schema_data' => json_encode([
          'id' => 'message',
          'name' => 'Message',
          'rank' => 0,
          'school' => 'illusion',
          'traditions' => ['arcane', 'occult'],
          'description' => 'Registry-backed message spell.',
          'cast_actions' => '1_action',
        ]),
      ],
    ]);

    $spell = $service->getSpell('message');

    $this->assertNotNull($spell);
    $this->assertSame('Registry-backed message spell.', $spell['description']);
    $this->assertSame('1_action', $spell['cast_actions']);
    $this->assertTrue($spell['is_cantrip']);
  }

  /**
   * @covers ::loadRegistryCatalog
   * @covers ::buildRegistrySpellRecord
   * @covers ::getSpell
   */
  public function testRegistrySpellRowsSupportUnderscoreLookups(): void {
    $service = new TestableSpellCatalogService([
      (object) [
        'content_id' => 'shadow-blast',
        'name' => 'Shadow Blast',
        'level' => 5,
        'tags' => json_encode(['arcane', 'occult', 'divine']),
        'schema_data' => json_encode([
          'id' => 'shadow-blast',
          'name' => 'Shadow Blast',
          'rank' => 5,
          'school' => 'evocation',
          'traditions' => ['arcane', 'occult', 'divine'],
          'save_type' => 'basic_reflex_or_will_choice',
        ]),
      ],
    ]);

    $spell = $service->getSpell('shadow_blast');

    $this->assertNotNull($spell);
    $this->assertSame('shadow-blast', $spell['id']);
    $this->assertSame('basic_reflex_or_will_choice', $spell['save_type']);
  }

  /**
   * @covers ::getSpells
   * @covers ::getRegistryCatalog
   */
  public function testGetSpellsFailsWhenRegistryIsEmpty(): void {
    $service = new TestableSpellCatalogService([]);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Spell registry contains no spell records.');
    $service->getSpells();
  }

  /**
   * @covers ::getSpells
   * @covers ::getRegistryCatalog
   */
  public function testGetSpellsSupportsSpellTypeFilter(): void {
    $service = new TestableSpellCatalogService([
      (object) [
        'content_id' => 'message',
        'name' => 'Message',
        'level' => 0,
        'tags' => json_encode(['arcane', 'occult']),
        'schema_data' => json_encode([
          'id' => 'message',
          'name' => 'Message',
          'rank' => 0,
          'spell_type' => 'cantrip',
          'school' => 'illusion',
          'traditions' => ['arcane', 'occult'],
        ]),
      ],
      (object) [
        'content_id' => 'hymn_of_healing',
        'name' => 'Hymn of Healing',
        'level' => 1,
        'tags' => json_encode(['occult', 'focus']),
        'schema_data' => json_encode([
          'id' => 'hymn_of_healing',
          'name' => 'Hymn of Healing',
          'rank' => 1,
          'spell_type' => 'focus',
          'school' => 'enchantment',
          'traditions' => ['occult'],
          'focus_class' => 'bard',
        ]),
      ],
    ]);

    $focus = $service->getSpells(['spell_type' => 'focus']);

    $this->assertCount(1, $focus);
    $this->assertSame('hymn-of-healing', $focus[0]['id']);
    $this->assertSame('focus', $focus[0]['spell_type']);
  }

}

class TestableSpellCatalogService extends SpellCatalogService {

  /**
   * @param array<int, object> $registryRows
   *   Registry rows to expose to the service.
   */
  public function __construct(private array $registryRows = []) {
    parent::__construct();
  }

  protected function fetchRegistrySpellRows(): array {
    return $this->registryRows;
  }

}
