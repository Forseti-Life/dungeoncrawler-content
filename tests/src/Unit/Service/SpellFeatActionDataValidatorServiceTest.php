<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Service;

use Drupal\dungeoncrawler_content\Service\ConditionReferenceValidatorService;
use Drupal\dungeoncrawler_content\Service\SkillReferenceValidatorService;
use Drupal\dungeoncrawler_content\Service\SpellFeatActionDataValidatorService;
use Drupal\dungeoncrawler_content\Service\ValidationProfileResolverService;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Service\SpellFeatActionDataValidatorService
 *
 * @group dungeoncrawler_content
 */
class SpellFeatActionDataValidatorServiceTest extends UnitTestCase {

  private function buildIntegratedValidator(): SpellFeatActionDataValidatorService {
    return new SpellFeatActionDataValidatorService(
      new SkillReferenceValidatorService(),
      new ConditionReferenceValidatorService(),
      new ValidationProfileResolverService()
    );
  }

  /**
   * @covers ::validateSpellDefinition
   */
  public function testValidateSpellDefinitionAcceptsCanonicalPayload(): void {
    $validator = $this->buildIntegratedValidator();
    $result = $validator->validateSpellDefinition([
      'id' => 'mage_armor',
      'name' => 'Mage Armor',
      'rank' => 1,
      'traditions' => ['arcane'],
      'description' => 'You ward yourself with magical armor.',
      'cast_actions' => '2_actions',
      'save_type' => 'none',
      'traits' => ['abjuration'],
      'conditions_caused' => ['none'],
    ]);

    $this->assertTrue($result['valid']);
    $this->assertSame([], $result['errors']);
  }

  /**
   * @covers ::validateSpellDefinition
   */
  public function testSpellDamageMayDeclareSpellcastingAbilityModifier(): void {
    $spell = [
      'id' => 'ember_dart',
      'name' => 'Ember Dart',
      'rank' => 0,
      'traditions' => ['primal'],
      'description' => 'A dart of embers deals 1d4 fire damage plus your spellcasting ability modifier.',
      'cast_actions' => '2_actions',
      'save_type' => 'basic_reflex',
      'traits' => ['cantrip', 'fire'],
      'conditions_caused' => ['none'],
      'damage' => [['formula' => '1d4', 'type' => 'fire', 'ability_modifier' => 'spellcasting']],
    ];
    $validator = $this->buildIntegratedValidator();
    $this->assertSame([], $validator->validateSpellDefinition($spell)['errors']);

    $spell['damage'][0]['ability_modifier'] = 'strength';
    $this->assertContains('Spell damage[0].ability_modifier must be "spellcasting" when provided.', $validator->validateSpellDefinition($spell)['errors']);

    // The modifier is declared, never written into the dice formula.
    $spell['damage'][0] = ['formula' => '1d4 + your spellcasting ability modifier', 'type' => 'fire'];
    $this->assertContains('Spell damage[0].formula is invalid.', $validator->validateSpellDefinition($spell)['errors']);
  }

  public function testSpellDefinitionValidatesSelectionAndMutationContracts(): void {
    $validator = $this->buildIntegratedValidator();
    $spell = [
      'id' => 'selective-storm',
      'name' => 'Selective Storm',
      'rank' => 3,
      'traditions' => ['arcane'],
      'description' => 'A selectable storm changes actors and hexes.',
      'cast_actions' => '2_actions',
      'save_type' => 'basic_reflex',
      'traits' => ['electricity'],
      'conditions_caused' => ['none'],
      'target_selection_policy' => [
        'mode' => 'choose_up_to',
        'maximum' => 3,
        'allowed_scopes' => ['participant', 'hex'],
      ],
      'mutations' => [[
        'kind' => 'terrain_overlay',
        'target_scopes' => ['hex'],
      ]],
    ];
    $this->assertTrue(
      $validator->validateSpellDefinition($spell)['valid']
    );
    $spell['target_selection_policy']['mode'] = 'pick-random';
    $spell['mutations'][0]['kind'] = 'rewrite-actor';
    $errors = $validator->validateSpellDefinition($spell)['errors'];
    $this->assertContains('Spell target selection mode is invalid.', $errors);
    $this->assertContains('Spell mutations[0].kind is invalid.', $errors);
  }

  /**
   * @covers ::validateSpellDefinition
   */
  public function testValidateSpellDefinitionRejectsUnsafeOrIncompletePayload(): void {
    $validator = $this->buildIntegratedValidator();
    $result = $validator->validateSpellDefinition([
      'id' => '',
      'name' => '',
      'rank' => 99,
      'traditions' => ['invalid'],
      'description' => '<script>alert(1)</script>',
      'cast_actions' => '4_actions',
    ]);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
    $this->assertStringContainsString('Spell id is required.', implode('; ', $result['errors']));
    $this->assertStringContainsString('unsafe text content', implode('; ', $result['errors']));
  }

  /**
   * @covers ::validateFeatDefinition
   */
  public function testValidateFeatDefinitionAcceptsCanonicalPayload(): void {
    $validator = $this->buildIntegratedValidator();
    $result = $validator->validateFeatDefinition([
      'id' => 'toughness',
      'name' => 'Toughness',
      'level' => 1,
      'type' => 'general',
      'benefit' => 'Increase your maximum Hit Points.',
      'skill' => 'athletics',
      'traits' => ['general'],
      'effects' => [['kind' => 'hp_bonus', 'value' => 1]],
    ]);

    $this->assertTrue($result['valid']);
    $this->assertSame([], $result['errors']);
  }

  /**
   * @covers ::validateFeatDefinition
   */
  public function testValidateFeatDefinitionRejectsIncompletePayload(): void {
    $validator = $this->buildIntegratedValidator();
    $result = $validator->validateFeatDefinition([
      'id' => '',
      'name' => '',
      'level' => 0,
      'type' => 'unknown',
      'benefit' => '<script>bad</script>',
    ]);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
    $this->assertStringContainsString('Feat type is invalid.', implode('; ', $result['errors']));
  }

  /**
   * @covers ::validateActionDefinition
   */
  public function testValidateActionDefinitionAcceptsCanonicalPayload(): void {
    $validator = $this->buildIntegratedValidator();
    $result = $validator->validateActionDefinition('cast_spell', [
      'label' => 'Cast spell',
      'validator' => 'GameplayActionProcessor::validateCharacterActionResources',
      'executor' => 'GameplayActionProcessor::applyCharacterStateChanges',
      'scope' => 'character',
      'status' => 'active',
    ]);

    $this->assertTrue($result['valid']);
    $this->assertSame([], $result['errors']);
  }

  /**
   * @covers ::validateActionDefinition
   */
  public function testValidateActionDefinitionRejectsUnsafeCallable(): void {
    $validator = $this->buildIntegratedValidator();
    $result = $validator->validateActionDefinition('bad action', [
      'label' => 'Bad',
      'validator' => 'GameplayActionProcessor->validate',
      'executor' => 'GameplayActionProcessor::run;rm -rf /',
      'scope' => 'mixed scope',
      'status' => 'mystery',
    ]);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
    $this->assertStringContainsString('safe Service::method reference', implode('; ', $result['errors']));
  }

  /**
   * @covers ::validateSpellDefinition
   */
  public function testValidateSpellDefinitionRejectsUnknownConditionReference(): void {
    $validator = $this->buildIntegratedValidator();
    $result = $validator->validateSpellDefinition([
      'id' => 'test_spell',
      'name' => 'Test Spell',
      'rank' => 1,
      'traditions' => ['arcane'],
      'description' => 'Test.',
      'cast_actions' => '2_actions',
      'conditions_caused' => ['unknown_condition'],
    ]);

    $this->assertFalse($result['valid']);
    $this->assertStringContainsString('unknown condition', implode('; ', $result['errors']));
  }

  /**
   * @covers ::validateFeatDefinition
   */
  public function testValidateFeatDefinitionRejectsUnknownSkillReference(): void {
    $validator = $this->buildIntegratedValidator();
    $result = $validator->validateFeatDefinition([
      'id' => 'test_feat',
      'name' => 'Test Feat',
      'level' => 1,
      'type' => 'general',
      'benefit' => 'Benefit.',
      'skill' => 'woodworking',
    ]);

    $this->assertFalse($result['valid']);
    $this->assertStringContainsString('unknown canonical skill', implode('; ', $result['errors']));
  }

  /**
   * @covers ::validateSpellDefinition
   */
  public function testValidateSpellDefinitionRejectsIntermediaryOnlyFieldInCanonicalProfile(): void {
    $validator = $this->buildIntegratedValidator();
    $result = $validator->validateSpellDefinition([
      'id' => 'test_spell',
      'name' => 'Test Spell',
      'rank' => 1,
      'traditions' => ['arcane'],
      'description' => 'Test.',
      'cast_actions' => '2_actions',
      'source_book' => 'crb',
    ], 'canonical_registry');

    $this->assertFalse($result['valid']);
    $this->assertStringContainsString('intermediary-only', implode('; ', $result['errors']));
  }

}
