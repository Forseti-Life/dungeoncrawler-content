<?php

namespace Drupal\Tests\dungeoncrawler_content\Unit\Form;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Schema;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\dungeoncrawler_content\Form\CharacterCreationStepForm;
use Drupal\dungeoncrawler_content\Service\AbilityScoreTracker;
use Drupal\dungeoncrawler_content\Service\CampaignCharacterRuntimeResolverService;
use Drupal\dungeoncrawler_content\Service\CampaignSubjectRegistryService;
use Drupal\dungeoncrawler_content\Service\Actor\ActorCommandProcessor;
use Drupal\dungeoncrawler_content\Service\CharacterCanonicalizer;
use Drupal\dungeoncrawler_content\Service\DeityService;
use Drupal\dungeoncrawler_content\Service\CharacterCreationGmService;
use Drupal\dungeoncrawler_content\Service\CharacterCreationValidationService;
use Drupal\dungeoncrawler_content\Service\Validation\CharacterCreationInput;
use Drupal\dungeoncrawler_content\Service\CharacterRepository;
use Drupal\dungeoncrawler_content\Service\CharacterPortraitGenerationService;
use Drupal\dungeoncrawler_content\Service\CharacterWizardHardeningService;
use Drupal\dungeoncrawler_content\Service\FactionGenerationService;
use Drupal\dungeoncrawler_content\Service\FeatLibraryService;
use Drupal\dungeoncrawler_content\Service\ImageGenerationIntegrationService;
use Drupal\dungeoncrawler_content\Service\InstitutionMembershipService;
use Drupal\dungeoncrawler_content\Service\InstitutionNormalizationService;
use Drupal\dungeoncrawler_content\Service\SchemaLoader;
use Drupal\dungeoncrawler_content\Service\SpellCatalogService;
use Drupal\sqlite\Driver\Database\sqlite\Connection as SqliteConnection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\Tests\UnitTestCase;

class CharacterManager {
  public function getSpellsByTradition(string $tradition, int $rank): array { return []; }
  public function resolveClassTradition(string $class, array $character_data = []): ?string { return NULL; }
  public function getDeityDomainsForInput(string $input): array { return []; }
  public function loadCharacter(int $id): ?object { return NULL; }
  public function extractHotColumnsFromData(array $data): array { return []; }
  public function canonicalizeCharacterData(array $data): array { return $data; }
  public function commitPreparedActorWrite(string $uuid, int $version, string $type, array $fields): array { return []; }
  public function createPreparedActor(string $type, array $fields): array { return []; }
}

/**
 * @group dungeoncrawler_content
 * @group feats
 * @coversDefaultClass \Drupal\dungeoncrawler_content\Form\CharacterCreationStepForm
 */
class CharacterCreationStepFormTest extends UnitTestCase {

  public function testMastermindSkillChoiceIsOfferedWithoutClassFeatOptions(): void {
    $feat_library = $this->createMock(FeatLibraryService::class);
    $feat_library->method('getClassFeats')->willReturn([]);
    $this->buildFormObject(
      $this->createMock(CharacterManager::class),
      $feat_library
    );
    $rules = \Drupal::service(
      'dungeoncrawler_content.character_creation_validation'
    );
    $input = (new CharacterCreationInput([
      'class' => 'rogue',
      'subclass' => 'mastermind-racket',
    ]))->set('step', 4);
    $form = [];

    $rules->buildStep4Fields($form, $input, $input->characterData(), []);

    $choice = $form['class_dynamic']['feat_selections']
      ['mastermind-racket']['selected_skill'];
    $this->assertSame('select', $choice['#type']);
    $this->assertSame(
      ['arcana', 'nature', 'occultism', 'religion'],
      array_keys($choice['#options'])
    );
    $choices = [];
    $cards = [];
    $extract_choices = new \ReflectionMethod(
      $rules,
      'validateFieldDefinitions'
    );
    $extract_choices->invokeArgs(
      $rules,
      [$form, $input, [], FALSE, &$choices, &$cards]
    );
    $this->assertSame(
      ['arcana', 'nature', 'occultism', 'religion'],
      array_keys(
        $choices[
          'feat_selections][mastermind-racket][selected_skill'
        ]['options']
      )
    );
  }

  /**
   * @dataProvider equipmentWrites
   */
  /**
   * A failed gear batch restores the previously persisted instances.
   */
  public function testEquipmentReplacementRollsBackOnFailure(): void {
    $options = ['database' => ':memory:'];
    $database = new SqliteConnection(SqliteConnection::open($options), $options);
    $database->query('CREATE TABLE {dc_campaign_characters} (id INTEGER PRIMARY KEY, campaign_id INTEGER, state_data TEXT)');
    $database->query('CREATE TABLE {dc_campaign_item_instances} (campaign_id INTEGER, item_instance_id TEXT, item_id TEXT, location_type TEXT, location_ref TEXT, quantity INTEGER, state_data TEXT, created INTEGER, updated INTEGER, UNIQUE(campaign_id, item_instance_id))');
    $database->query('CREATE TABLE {dc_campaign_content_registry} (campaign_id INTEGER, content_type TEXT, content_id TEXT, source_content_id TEXT, source_version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, created INTEGER, updated INTEGER, PRIMARY KEY (campaign_id, content_type, content_id))');
    $database->query('CREATE TABLE {dungeoncrawler_content_registry} (content_type TEXT, content_id TEXT, version TEXT, name TEXT, level INTEGER, rarity TEXT, tags TEXT, schema_data TEXT, source_file TEXT)');
    $database->insert('dungeoncrawler_content_registry')->fields([
      'content_type' => 'item', 'content_id' => 'new', 'version' => '1.0.0',
      'name' => 'New', 'schema_data' => '{"item_type":"gear"}',
      'source_file' => 'definition_editor',
    ])->execute();
    $database->insert('dc_campaign_characters')->fields(['id' => 1, 'campaign_id' => 1, 'state_data' => '{}'])->execute();
    $database->insert('dc_campaign_item_instances')->fields([
      'campaign_id' => 1,
      'item_instance_id' => 'existing',
      'item_id' => 'old',
      'location_type' => 'character_inventory',
      'location_ref' => '1',
      'quantity' => 1,
      'state_data' => '{}',
      'created' => 1,
      'updated' => 1,
    ])->execute();
    $form = (new \ReflectionClass(CharacterCreationStepForm::class))->newInstanceWithoutConstructor();
    (new \ReflectionProperty(CharacterCreationStepForm::class, 'database'))->setValue($form, $database);
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(100);
    (new \ReflectionProperty(CharacterCreationStepForm::class, 'time'))->setValue($form, $time);
    try {
      (new \ReflectionMethod($form, 'createCampaignItemInstances'))
        ->invoke($form, 1, 1, [['id' => 'new'], ['id' => 'new']]);
      $this->fail('Duplicate starting gear must fail.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('UNIQUE constraint failed', $exception->getMessage());
    }
    $rows = $database->select('dc_campaign_item_instances', 'i')->fields('i')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertCount(1, $rows);
    $this->assertSame('existing', $rows[0]['item_instance_id']);
    $this->assertFalse($database->inTransaction());
  }

  /**
   * @covers ::buildAdaptedCantripSelectionSection
   */
  public function testAdaptedCantripSelectionIncludesNativeTradition(): void {
    $character_manager = $this->createMock(CharacterManager::class);
    $character_manager->method('getSpellsByTradition')
      ->with('arcane', 0)
      ->willReturn([
        [
          'id' => 'detect-magic',
          'name' => 'Detect Magic',
          'description' => 'Sense whether magic is nearby.',
          'school' => 'divination',
        ],
      ]);

    $form = $this->buildFormObject($character_manager);
    $form_state = (new FormState())->setValues([
      'feat_selections' => [
        'adapted-cantrip' => [
          'selected_tradition' => 'arcane',
        ],
      ],
    ]);
    $form_array = [];

    $method = new \ReflectionMethod($form, 'buildAdaptedCantripSelectionSection');
    $method->setAccessible(TRUE);
    $character_data = [];
    $arguments = [&$form_array, $form_state, $character_data, 'arcane'];
    $method->invokeArgs($form, $arguments);

    $options = $form_array['class_dynamic']['feat_selections']['adapted-cantrip']['selected_tradition']['#options'];
    $this->assertArrayHasKey('arcane', $options);
    $this->assertSame('Arcane', $options['arcane']);
    $this->assertArrayHasKey('selected_cantrip', $form_array['class_dynamic']['feat_selections']['adapted-cantrip']);
    $this->assertArrayNotHasKey('reference', $form_array['class_dynamic']['feat_selections']['adapted-cantrip']);
  }

  /**
   * @covers ::validateAdaptedCantripSelection
   */
  public function testAdaptedCantripValidationAllowsNativeTraditionSelection(): void {
    $character_manager = $this->createMock(CharacterManager::class);
    $character_manager->method('resolveClassTradition')
      ->with('wizard', ['class' => 'wizard'])
      ->willReturn('arcane');
    $character_manager->method('getSpellsByTradition')
      ->with('arcane', 0)
      ->willReturn([
        ['id' => 'detect-magic'],
      ]);

    $form = $this->buildFormObject($character_manager);
    $form_state = (new FormState())->setValues([
      'feat_selections' => [
        'adapted-cantrip' => [
          'selected_tradition' => 'arcane',
          'selected_cantrip' => 'detect-magic',
        ],
      ],
    ]);

    $input = new CharacterCreationInput($form_state->getValues());
    \Drupal::service('dungeoncrawler_content.character_creation_validation')->validateAdaptedCantripSelection($input, ['class' => 'wizard']);

    $this->assertSame([], $input->getErrors());
  }

  /**
   * @covers ::buildQuickPlayButton
   */
  public function testBuildQuickPlayButtonUsesDedicatedQuickPlayRoute(): void {
    $form = $this->buildFormObject($this->createMock(CharacterManager::class));

    $method = new \ReflectionMethod($form, 'buildQuickPlayButton');
    $method->setAccessible(TRUE);
    $button = $method->invoke($form);

    $this->assertSame('link', $button['#type']);
    $this->assertSame('I Just Want to Play', (string) $button['#title']);
    $this->assertSame('dungeoncrawler_content.campaign_quick_play_character', $button['#url']->getRouteName());
  }

  /**
   * @covers ::buildStep7Fields
   */
  public function testBuildStep7FieldsFallsBackToGmEquipmentIds(): void {
    $form = $this->buildFormObject($this->createMock(CharacterManager::class));
    $form_state = new FormState();
    $form_array = [];
    $character_data = [
      'strength' => 10,
      'inventory' => [
        'carried' => [
          ['id' => 'leather'],
        ],
      ],
      'gm_equipment_ids' => ['staff', 'leather'],
    ];

    $method = new \ReflectionMethod($form, 'buildStep7Fields');
    $method->setAccessible(TRUE);
    $arguments = [&$form_array, $form_state, $character_data, []];
    $method->invokeArgs($form, $arguments);

    $this->assertContains('staff', $form_array['equipment_weapons']['weapons']['#default_value']);
    $this->assertContains('leather', $form_array['equipment_armor']['armor']['#default_value']);
  }

  /**
   * @covers ::buildStep7Fields
   */
  public function testBuildStep7FieldsAddsClassDefaultLoadoutPreset(): void {
    $form = $this->buildFormObject($this->createMock(CharacterManager::class));
    $form_state = new FormState();
    $form_array = [];
    $character_data = [
      'class' => 'fighter',
      'strength' => 16,
      'inventory' => ['carried' => []],
      'gm_equipment_ids' => [],
    ];

    $method = new \ReflectionMethod($form, 'buildStep7Fields');
    $method->setAccessible(TRUE);
    $arguments = [&$form_array, $form_state, $character_data, []];
    $method->invokeArgs($form, $arguments);

    $this->assertArrayHasKey('class_default_loadout', $form_array);
    $apply = $form_array['class_default_loadout']['actions']['apply'];
    $this->assertSame('html_tag', $apply['#type']);
    $this->assertSame('button', $apply['#attributes']['type']);
    $this->assertSame('fighter_default', $apply['#attributes']['data-step7-loadout-apply']);

    $presets = $form_array['#attached']['drupalSettings']['characterStep7']['presets'] ?? [];
    $this->assertArrayHasKey('fighter_default', $presets);
    $this->assertContains('longsword', $presets['fighter_default']['ids']);
    $this->assertContains('chain_mail', $presets['fighter_default']['ids']);
    $this->assertContains('wooden_shield', $presets['fighter_default']['ids']);
  }

  /**
   * @covers ::validateGeneralTrainingSelection
   */
  public function testValidateGeneralTrainingSelectionAcceptsCanonicalFeatLibraryChoice(): void {
    $feat_library = $this->createMock(FeatLibraryService::class);
    $feat_library->expects($this->once())
      ->method('getGeneralFeats')
      ->willReturn([
        ['id' => 'toughness', 'name' => 'Toughness'],
      ]);

    $form = $this->buildFormObject($this->createMock(CharacterManager::class), $feat_library);
    $form_state = (new FormState())->setValues([
      'feat_selections' => [
        'general-training' => [
          'bonus_general_feat' => 'toughness',
        ],
      ],
    ]);

    $input = new CharacterCreationInput($form_state->getValues());
    \Drupal::service('dungeoncrawler_content.character_creation_validation')->validateGeneralTrainingSelection($input);

    $this->assertSame([], $input->getErrors());
  }

  /**
   * @covers ::validateNaturalAmbitionSelection
   */
  public function testValidateNaturalAmbitionSelectionAcceptsCanonicalFeatLibraryChoice(): void {
    $feat_library = $this->createMock(FeatLibraryService::class);
    $feat_library->expects($this->once())
      ->method('getClassFeats')
      ->with('fighter')
      ->willReturn([
        ['id' => 'power-attack', 'name' => 'Power Attack'],
      ]);

    $form = $this->buildFormObject($this->createMock(CharacterManager::class), $feat_library);
    $form_state = (new FormState())->setValues([
      'feat_selections' => [
        'natural-ambition' => [
          'bonus_class_feat' => 'power-attack',
        ],
      ],
    ]);

    $input = new CharacterCreationInput($form_state->getValues());
    \Drupal::service('dungeoncrawler_content.character_creation_validation')->validateNaturalAmbitionSelection($input, 'fighter');

    $this->assertSame([], $input->getErrors());
  }

  /**
   * @covers ::buildStep6Fields
   */
  public function testBuildStep6FieldsAddsStructuredCampaignAffiliationSelectors(): void {
    $feat_library = $this->createMock(FeatLibraryService::class);
    $feat_library->method('getGeneralFeats')->willReturn([]);
    $database = $this->buildSubjectRegistryDatabaseMock(TRUE, [
      [
        'campaign_id' => 70,
        'subject_kind' => 'institution',
        'subject_domain' => 'settlement',
        'subject_id' => 'institution_settlement_fordwatch',
        'display_name' => 'Fordwatch',
      ],
      [
        'campaign_id' => 70,
        'subject_kind' => 'institution',
        'subject_domain' => 'security',
        'subject_id' => 'institution_security_city-watch',
        'display_name' => 'City Watch',
      ],
    ]);

    $form = $this->buildFormObject(
      $this->createMock(CharacterManager::class),
      $feat_library,
      $database
    );
    $form_state = new FormState();
    $form_state->set('campaign_id', 70);
    $form_array = [];
    $character_data = [
      'class' => 'fighter',
      'intelligence' => 10,
      'home_settlement_ref' => 'institution_settlement_fordwatch',
      'security_affiliation_refs' => ['institution_security_city-watch'],
    ];

    $method = new \ReflectionMethod($form, 'buildStep6Fields');
    $method->setAccessible(TRUE);
    $method->invokeArgs($form, [&$form_array, $form_state, $character_data, []]);

    $this->assertArrayHasKey('structured_affiliations', $form_array);
    $this->assertSame('institution_settlement_fordwatch', $form_array['structured_affiliations']['home_settlement_ref']['#default_value']);
    $this->assertArrayHasKey('institution_settlement_fordwatch', $form_array['structured_affiliations']['home_settlement_ref']['#options']);
    $this->assertArrayHasKey('__create__', $form_array['structured_affiliations']['home_settlement_ref']['#options']);
    $this->assertTrue($form_array['structured_affiliations']['security_affiliation_refs']['#multiple']);
    $this->assertContains('institution_security_city-watch', $form_array['structured_affiliations']['security_affiliation_refs']['#default_value']);
    $this->assertArrayHasKey('home_settlement_ref__create_details', $form_array['structured_affiliations']);
    $this->assertArrayHasKey('home_settlement_ref__create_labels', $form_array['structured_affiliations']['home_settlement_ref__create_details']);
  }

  /**
   * @covers ::buildStep3Fields
   */
  public function testBuildStep3FieldsRequiresBackgroundBeforeShowingBoostSelector(): void {
    $form = $this->buildFormObject($this->createMock(CharacterManager::class));
    $form_state = new FormState();
    $form_array = [];
    $character_data = [
      'background' => '',
      'background_boosts' => [],
    ];

    $method = new \ReflectionMethod($form, 'buildStep3Fields');
    $method->setAccessible(TRUE);
    $method->invokeArgs($form, [&$form_array, $form_state, $character_data, []]);

    $this->assertArrayHasKey('background_dynamic', $form_array);
    $this->assertArrayHasKey('background_boosts_pending', $form_array['background_dynamic']);
    $this->assertArrayHasKey('background_boosts', $form_array['background_dynamic']);
    $this->assertArrayNotHasKey('background_boosts_selector', $form_array['background_dynamic']);
  }

  /**
   * @covers ::validateForm
   */
  public function testValidateFormRejectsStructuredAffiliationInWrongDomain(): void {
    $database = $this->buildSubjectRegistryDatabaseMock(TRUE, [
      [
        'campaign_id' => 70,
        'subject_kind' => 'institution',
        'subject_domain' => 'family',
        'subject_id' => 'institution_family_house-briar',
        'display_name' => 'House Briar',
      ],
    ]);

    $form = $this->buildFormObject(
      $this->createMock(CharacterManager::class),
      $this->buildGeneralFeatLibraryMock(),
      $database
    );
    $form_state = (new FormState())->setValues([
      'alignment' => 'NG',
      'general_feat' => 'toughness',
      'security_affiliation_refs' => ['institution_family_house-briar'],
    ]);
    $form_state->set('step', 6);
    $form_state->set('campaign_id', 70);
    $form_state->set('character_id', 0);

    $input = new CharacterCreationInput($form_state->getValues());
    \Drupal::service('dungeoncrawler_content.character_creation_validation')->validateStructuredAffiliationSelections($input, 70);

    $this->assertArrayHasKey('security_affiliation_refs', $input->getErrors());
  }

  /**
   * @covers ::validateForm
   */
  public function testValidateFormRejectsDuplicateStructuredAffiliationCreation(): void {
    $database = $this->buildSubjectRegistryDatabaseMock(TRUE, [
      [
        'campaign_id' => 70,
        'subject_kind' => 'institution',
        'subject_domain' => 'settlement',
        'subject_id' => 'institution_settlement_fordwatch',
        'display_name' => 'Fordwatch',
        'normalized_label' => 'fordwatch',
      ],
    ]);

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);

    $form = $this->buildFormObject(
      $this->createMock(CharacterManager::class),
      $this->buildGeneralFeatLibraryMock(),
      $database,
      70,
      $registry
    );
    $form_state = (new FormState())->setValues([
      'alignment' => 'NG',
      'general_feat' => 'toughness',
      'home_settlement_ref' => '__create__',
      'home_settlement_ref__create_labels' => 'Fordwatch',
    ]);
    $form_state->set('step', 6);
    $form_state->set('campaign_id', 70);
    $form_state->set('character_id', 0);

    $input = new CharacterCreationInput($form_state->getValues());
    \Drupal::service('dungeoncrawler_content.character_creation_validation')->validateStructuredAffiliationSelections($input, 70);

    $this->assertArrayHasKey('home_settlement_ref__create_labels', $input->getErrors());
  }

  /**
   * @covers ::validateForm
   */
  public function testValidateFormDoesNotRequireCreateLabelsWhenCreateSentinelIsSelectedAlone(): void {
    $database = $this->buildSubjectRegistryDatabaseMock(TRUE, []);
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->method('isSubjectRegistryReady')->willReturn(TRUE);

    $form = $this->buildFormObject(
      $this->createMock(CharacterManager::class),
      $this->buildGeneralFeatLibraryMock(),
      $database,
      70,
      $registry
    );
    $form_state = (new FormState())->setValues([
      'alignment' => 'NG',
      'general_feat' => 'toughness',
      'home_settlement_ref' => '__create__',
      'government_ref' => '__create__',
      'security_affiliation_refs' => ['__create__'],
      'home_settlement_ref__create_labels' => '',
      'government_ref__create_labels' => '',
      'security_affiliation_refs__create_labels' => '',
    ]);
    $form_state->set('step', 6);
    $form_state->set('campaign_id', 70);
    $form_state->set('character_id', 0);

    $input = new CharacterCreationInput($form_state->getValues());
    \Drupal::service('dungeoncrawler_content.character_creation_validation')->validateStructuredAffiliationSelections($input, 70);

    $this->assertArrayNotHasKey('home_settlement_ref__create_labels', $input->getErrors());
    $this->assertArrayNotHasKey('government_ref__create_labels', $input->getErrors());
    $this->assertArrayNotHasKey('security_affiliation_refs__create_labels', $input->getErrors());
  }

  /**
   * @covers ::resolveStructuredAffiliationCreations
   */
  public function testResolveStructuredAffiliationCreationsAppendsCreatedSubjectIds(): void {
    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->expects($this->once())
      ->method('resolveOrCreateInstitutionSubject')
      ->with(
        70,
        $this->callback(static function (array $input): bool {
          return ($input['domain'] ?? '') === 'settlement'
            && ($input['display_name'] ?? '') === 'Moon Harbor'
            && ($input['metadata']['created_via'] ?? '') === 'character_creation_step6';
        })
      )
      ->willReturn([
        'subject_id' => 'institution_settlement_moon-harbor',
      ]);

    $form = $this->buildFormObject(
      $this->createMock(CharacterManager::class),
      $this->createMock(FeatLibraryService::class),
      $this->buildSubjectRegistryDatabaseMock(FALSE),
      70,
      $registry
    );
    $form_state = (new FormState())->setValues([
      'home_settlement_ref' => '__create__',
      'home_settlement_ref__create_labels' => 'Moon Harbor',
      'home_settlement_ref__create_note' => 'Authored during character setup',
    ]);
    $character_data = [];

    $method = new \ReflectionMethod($form, 'resolveStructuredAffiliationCreations');
    $method->setAccessible(TRUE);
    $method->invokeArgs($form, [$form_state, &$character_data, 70, 0]);

    $this->assertSame('institution_settlement_moon-harbor', $character_data['home_settlement_ref']);
  }

  /**
   * @covers ::saveCharacter
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('wizardCompletionStates')]
  public function testSaveCharacterSyncsCampaignMembershipsForCampaignBoundRecord(int $campaign_id, bool $complete): void {
    $schema_data = [
      'name' => 'Meris',
      'level' => 1,
      'step' => 8,
      'wizard_complete' => $complete,
      'class' => 'wizard',
      'government_ref' => 'institution_government_free-city',
      'position' => ['q' => 0, 'r' => 0, 'room_id' => ''],
    ];
    $character_manager = $this->createMock(CharacterManager::class);
    $character_manager->expects($this->once())
      ->method('canonicalizeCharacterData')
      ->with($this->callback(static fn(array $input): bool =>
        ($input['wizard_complete'] ?? NULL) === $complete
        && ($input['wizard']['wizard_complete'] ?? NULL) === $complete
        && ($input['step'] ?? NULL) === 8))
      ->willReturnArgument(0);
    $character_manager->expects($this->once())
      ->method('extractHotColumnsFromData')
      ->with($this->callback(static function (array $input): bool {
        return ($input['name'] ?? NULL) === 'Meris'
          && ($input['government_ref'] ?? NULL) === 'institution_government_free-city'
          && isset($input['created_at'], $input['updated_at']);
      }))
      ->willReturn([
        'hp_current' => 12,
        'hp_max' => 12,
        'armor_class' => 16,
      ]);
    $character_manager->expects($this->once())
      ->method('loadCharacter')
      ->with(77)
      ->willReturn((object) [
        'id' => 77,
        'uuid' => 'pc-uuid',
        'campaign_id' => $campaign_id,
        'character_id' => $campaign_id > 0 ? 12 : 0,
        'instance_id' => 'pc-meris-77',
        'lifecycle_state' => $campaign_id > 0 ? 'campaign_runtime' : 'draft_library',
      ]);

    $database = $this->createMock(Connection::class);
    $database->method('startTransaction')->willReturn(new class() {
      public function rollBack(): void {}
    });
    $database->expects($this->never())->method('update');
    $written_fields = [];
    $character_manager->expects($this->once())->method('commitPreparedActorWrite')
      ->willReturnCallback(static function (string $uuid, int $version, string $type, array $fields) use (&$written_fields): array {
        $written_fields = $fields;
        return ['committed' => TRUE];
      });

    $institution_membership = $this->createMock(InstitutionMembershipService::class);
    $institution_membership->expects($campaign_id > 0 ? $this->once() : $this->never())
      ->method('syncCampaignCharacterMemberships')
      ->with(
        $campaign_id,
        'pc-meris-77',
        $this->callback(static function (array $input): bool {
          return ($input['name'] ?? NULL) === 'Meris'
            && ($input['government_ref'] ?? NULL) === 'institution_government_free-city'
            && isset($input['created_at'], $input['updated_at']);
        })
      );

    $form = $this->buildFormObject(
      $character_manager,
      $this->createMock(FeatLibraryService::class),
      $database,
      $campaign_id,
      $this->createMock(CampaignSubjectRegistryService::class),
      new InstitutionNormalizationService(),
      $this->createMock(FactionGenerationService::class),
      $institution_membership
    );

    $method = new \ReflectionMethod($form, 'saveCharacter');
    $method->setAccessible(TRUE);

    $saved_character_id = $method->invoke($form, 77, $schema_data, 4, $campaign_id);

    $this->assertSame(77, $saved_character_id);
    $this->assertSame($complete ? 1 : 0, $written_fields['status']);
    $this->assertSame(
      $campaign_id > 0
        ? 'campaign_runtime'
        : ($complete ? 'ready_library' : 'draft_library'),
      $written_fields['lifecycle_state']
    );
    $persisted = json_decode($written_fields['character_data'], TRUE);
    $this->assertSame($complete, $persisted['wizard_complete']);
    $this->assertSame($complete, $persisted['wizard']['wizard_complete']);
  }

  public static function wizardCompletionStates(): array {
    return [
      'campaign review' => [70, FALSE],
      'campaign complete' => [70, TRUE],
      'library review' => [0, FALSE],
      'library complete' => [0, TRUE],
    ];
  }

  /**
   * @covers ::saveCharacter
   */
  public function testSaveCharacterResolvesStructuredAffiliationsInsideTransaction(): void {
    $order = [];
    $character_manager = $this->createMock(CharacterManager::class);
    $character_manager->expects($this->once())
      ->method('canonicalizeCharacterData')
      ->with($this->callback(static function (array $input): bool {
        return ($input['home_settlement_ref'] ?? NULL) === 'institution_settlement_moon-harbor';
      }))
      ->willReturnCallback(static fn(array $input): array => $input);
    $character_manager->expects($this->once())
      ->method('extractHotColumnsFromData')
      ->willReturn([
        'hp_current' => 12,
        'hp_max' => 12,
        'armor_class' => 16,
      ]);
    $character_manager->expects($this->once())
      ->method('loadCharacter')
      ->with(77)
      ->willReturn((object) [
        'uuid' => 'pc-uuid',
        'campaign_id' => 70,
        'instance_id' => 'pc-meris-77',
        'lifecycle_state' => 'campaign_runtime',
      ]);

    $database = $this->createMock(Connection::class);
    $database->expects($this->once())
      ->method('startTransaction')
      ->willReturnCallback(static function () use (&$order) {
        $order[] = 'transaction';
        return new class() {
          public function rollBack(): void {}
        };
      });
    $character_manager->expects($this->once())->method('commitPreparedActorWrite');

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->expects($this->once())
      ->method('resolveOrCreateInstitutionSubject')
      ->willReturnCallback(static function (int $campaign_id, array $request) use (&$order): array {
        $order[] = 'resolve';
        return ['subject_id' => 'institution_settlement_moon-harbor'];
      });

    $form = $this->buildFormObject(
      $character_manager,
      $this->createMock(FeatLibraryService::class),
      $database,
      70,
      $registry,
      new InstitutionNormalizationService(),
      $this->createMock(FactionGenerationService::class),
      $this->createMock(InstitutionMembershipService::class)
    );

    $form_state = (new FormState())->setValues([
      'home_settlement_ref' => '__create__',
      'home_settlement_ref__create_labels' => 'Moon Harbor',
    ]);
    $character_data = [
      'name' => 'Meris',
      'level' => 1,
      'step' => 6,
      'position' => ['q' => 0, 'r' => 0, 'room_id' => ''],
    ];

    $method = new \ReflectionMethod($form, 'saveCharacter');
    $method->setAccessible(TRUE);
    $method->invoke($form, 77, $character_data, 4, 70, $form_state, 6);

    $this->assertSame(['transaction', 'resolve'], array_slice($order, 0, 2));
  }

  /**
   * @covers ::saveCharacter
   */
  public function testSaveCharacterUsesStoredCampaignForStructuredAffiliations(): void {
    $character_manager = $this->createMock(CharacterManager::class);
    $character_manager->method('canonicalizeCharacterData')
      ->willReturnCallback(static fn(array $input): array => $input);
    $character_manager->method('extractHotColumnsFromData')
      ->willReturn([
        'hp_current' => 12,
        'hp_max' => 12,
        'armor_class' => 16,
      ]);
    $character_manager->expects($this->once())
      ->method('loadCharacter')
      ->with(77)
      ->willReturn((object) [
        'uuid' => 'pc-uuid',
        'campaign_id' => 70,
        'instance_id' => 'pc-meris-77',
        'lifecycle_state' => 'campaign_runtime',
      ]);

    $database = $this->createMock(Connection::class);
    $database->method('startTransaction')->willReturn(new class() {
      public function rollBack(): void {}
    });
    $character_manager->expects($this->once())->method('commitPreparedActorWrite');

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->expects($this->once())
      ->method('resolveOrCreateInstitutionSubject')
      ->with(
        70,
        $this->callback(static function (array $request): bool {
          return ($request['display_name'] ?? NULL) === 'Moon Harbor'
            && ($request['metadata']['created_by_character_id'] ?? NULL) === 77;
        })
      )
      ->willReturn(['subject_id' => 'institution_settlement_moon-harbor']);

    $form = $this->buildFormObject(
      $character_manager,
      $this->createMock(FeatLibraryService::class),
      $database,
      12,
      $registry,
      new InstitutionNormalizationService(),
      $this->createMock(FactionGenerationService::class),
      $this->createMock(InstitutionMembershipService::class)
    );

    $form_state = (new FormState())->setValues([
      'home_settlement_ref' => '__create__',
      'home_settlement_ref__create_labels' => 'Moon Harbor',
    ]);

    $method = new \ReflectionMethod($form, 'saveCharacter');
    $method->setAccessible(TRUE);
    $method->invoke($form, 77, [
      'name' => 'Meris',
      'level' => 1,
      'step' => 6,
      'position' => ['q' => 0, 'r' => 0, 'room_id' => ''],
    ], 4, 12, $form_state, 6);
  }

  /**
   * @covers ::saveCharacter
   */
  public function testSaveCharacterRejectsMovingLibraryDraftIntoCampaign(): void {
    $character_manager = $this->createMock(CharacterManager::class);
    $character_manager->method('canonicalizeCharacterData')
      ->willReturnCallback(static fn(array $input): array => $input);
    $character_manager->method('extractHotColumnsFromData')
      ->willReturn([
        'hp_current' => 12,
        'hp_max' => 12,
        'armor_class' => 16,
      ]);
    $character_manager->expects($this->once())
      ->method('loadCharacter')
      ->with(77)
      ->willReturn((object) [
        'campaign_id' => 0,
        'instance_id' => 'pc-meris-77',
      ]);

    $database = $this->createMock(Connection::class);
    $database->expects($this->never())->method('startTransaction');

    $registry = $this->createMock(CampaignSubjectRegistryService::class);
    $registry->expects($this->never())->method('resolveOrCreateInstitutionSubject');

    $form = $this->buildFormObject(
      $character_manager,
      $this->createMock(FeatLibraryService::class),
      $database,
      70,
      $registry,
      new InstitutionNormalizationService(),
      $this->createMock(FactionGenerationService::class),
      $this->createMock(InstitutionMembershipService::class)
    );

    $form_state = (new FormState())->setValues([
      'home_settlement_ref' => '__create__',
      'home_settlement_ref__create_labels' => 'Moon Harbor',
    ]);

    $method = new \ReflectionMethod($form, 'saveCharacter');
    $method->setAccessible(TRUE);
    $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
    $method->invoke($form, 77, [
      'name' => 'Meris',
      'level' => 1,
      'step' => 6,
      'position' => ['q' => 0, 'r' => 0, 'room_id' => ''],
    ], 4, 70, $form_state, 6);

  }

  /**
   * @covers ::resolveSaveCharacterContext
   */
  public function testResolveSaveCharacterContextPrefersStoredCampaignBinding(): void {
    $character_manager = $this->createMock(CharacterManager::class);
    $character_manager->expects($this->once())
      ->method('loadCharacter')
      ->with(77)
      ->willReturn((object) [
        'campaign_id' => 70,
        'instance_id' => 'pc-meris-77',
      ]);

    $form = $this->buildFormObject($character_manager, NULL, NULL, 12);
    $method = new \ReflectionMethod($form, 'resolveSaveCharacterContext');
    $method->setAccessible(TRUE);

    $context = $method->invoke($form, 77, 12);

    $this->assertSame(70, $context['resolved_campaign_id']);
    $this->assertSame('pc-meris-77', $context['instance_id']);
    $this->assertNotNull($context['existing_record']);
  }

  /**
   * @covers ::resolveSaveCharacterContext
   */
  public function testResolveSaveCharacterContextUsesRequestedCampaignForNewRecord(): void {
    $character_manager = $this->createMock(CharacterManager::class);
    $character_manager->expects($this->never())
      ->method('loadCharacter');

    $form = $this->buildFormObject($character_manager, NULL, NULL, 12);
    $method = new \ReflectionMethod($form, 'resolveSaveCharacterContext');
    $method->setAccessible(TRUE);

    $context = $method->invoke($form, NULL, 12);

    $this->assertSame(12, $context['resolved_campaign_id']);
    $this->assertSame('', $context['instance_id']);
    $this->assertNull($context['existing_record']);
  }

  /**
   * @covers ::resolveEffectiveCampaignId
   */
  public function testResolveEffectiveCampaignIdPrefersStoredBinding(): void {
    $form = $this->buildFormObject($this->createMock(CharacterManager::class), NULL, NULL, 12);
    $method = new \ReflectionMethod($form, 'resolveEffectiveCampaignId');
    $method->setAccessible(TRUE);

    $resolved = $method->invoke($form, (object) ['campaign_id' => 70], 12);

    $this->assertSame(70, $resolved);
  }

  /**
   * @covers ::resolveEffectiveCampaignId
   */
  public function testResolveEffectiveCampaignIdRejectsCampaignForLibraryDraft(): void {
    $form = $this->buildFormObject($this->createMock(CharacterManager::class), NULL, NULL, 12);
    $method = new \ReflectionMethod($form, 'resolveEffectiveCampaignId');
    $method->setAccessible(TRUE);

    $this->expectException(\Symfony\Component\HttpKernel\Exception\BadRequestHttpException::class);
    $method->invoke($form, (object) ['campaign_id' => 0], 12);
  }

  /**
   * @covers ::loadCharacterData
   */
  public function testLoadCharacterDataPrefersCanonicalTopLevelPayloadOverStaleWizardDraft(): void {
    $record = (object) [
      'uid' => 0,
      'character_data' => json_encode([
        'basicInfo' => [
          'name' => 'Burasco',
          'level' => 1,
          'experiencePoints' => 0,
          'ancestry' => 'human',
          'heritage' => 'versatile',
          'background' => 'scholar',
          'class' => 'wizard',
          'appearance' => 'Hooded cloak',
          'personality' => '',
          'backstory' => '',
        ],
        'resources' => [
          'hitPoints' => ['current' => 8, 'max' => 8, 'temporary' => 0],
          'heroPoints' => ['current' => 1, 'max' => 3],
        ],
        'defenses' => [
          'armorClass' => 10,
          'fortitude' => 3,
          'reflex' => 3,
          'will' => 3,
        ],
        'step' => 8,
        'wizard' => [
          'step' => 2,
          'ancestry' => '',
          'background' => '',
          'class' => '',
        ],
      ], JSON_PRETTY_PRINT),
    ];

    $current_user = $this->createMock(AccountProxyInterface::class);
    $current_user->method('id')->willReturn(0);

    $character_manager = $this->createMock(CharacterManager::class);
    $character_manager->method('loadCharacter')
      ->with(1016)
      ->willReturn($record);
    $character_manager->method('canonicalizeCharacterData')
      ->willReturnCallback(static function (array $data): array {
        $basic = $data['basicInfo'] ?? [];
        return $data + [
          'name' => $basic['name'] ?? '',
          'level' => $basic['level'] ?? 1,
          'experience_points' => $basic['experiencePoints'] ?? 0,
          'ancestry' => $basic['ancestry'] ?? '',
          'heritage' => $basic['heritage'] ?? '',
          'background' => $basic['background'] ?? '',
          'class' => $basic['class'] ?? '',
        ];
      });

    $form = $this->buildFormObject($character_manager);
    $ref = new \ReflectionProperty($form, 'currentUser');
    $ref->setValue($form, $current_user);

    $method = new \ReflectionMethod($form, 'loadCharacterData');
    $method->setAccessible(TRUE);
    $loaded = $method->invoke($form, 1016);

    $this->assertSame('human', $loaded['ancestry']);
    $this->assertSame('scholar', $loaded['background']);
    $this->assertSame('wizard', $loaded['class']);
    $this->assertSame(8, $loaded['step']);
  }

  /**
   * @covers ::syncWizardDraftFromCharacterData
   */
  public function testSyncWizardDraftRebuildsMirrorFromCanonicalPayload(): void {
    $form = $this->buildFormObject($this->createMock(CharacterManager::class));
    $method = new \ReflectionMethod($form, 'syncWizardDraftFromCharacterData');
    $method->setAccessible(TRUE);

    $character_data = [
      'name' => 'Burasco',
      'step' => 8,
      'ancestry' => 'human',
      'class' => 'wizard',
      'basicInfo' => [
        'name' => 'Stale Nested Name',
      ],
      'resources' => [
        'hitPoints' => ['current' => 1, 'max' => 1, 'temporary' => 0],
      ],
      'defenses' => [
        'armorClass' => 11,
      ],
      'wizard' => [
        'name' => 'Stale Nested Name',
        'step' => 2,
        'stale_only' => 'should be dropped',
      ],
    ];

    $result = $method->invoke($form, $character_data);

    $this->assertSame('Burasco', $result['wizard']['name']);
    $this->assertSame(8, $result['wizard']['step']);
    $this->assertSame('human', $result['wizard']['ancestry']);
    $this->assertArrayNotHasKey('stale_only', $result['wizard']);
  }

  private function buildFormObject(CharacterManager $character_manager, ?FeatLibraryService $feat_library = NULL, ?Connection $database = NULL, int $campaign_id = 70, ?CampaignSubjectRegistryService $campaign_subject_registry = NULL, ?InstitutionNormalizationService $institution_normalization = NULL, ?FactionGenerationService $faction_generation = NULL, ?InstitutionMembershipService $institution_membership = NULL, ?CampaignCharacterRuntimeResolverService $runtime_resolver = NULL, ?TimeInterface $time = NULL, ?UuidInterface $uuid = NULL): CharacterCreationStepForm {
    $database ??= $this->buildSubjectRegistryDatabaseMock(FALSE);
    $campaign_subject_registry ??= $this->createMock(CampaignSubjectRegistryService::class);
    $institution_normalization ??= new InstitutionNormalizationService();
    $faction_generation ??= $this->createMock(FactionGenerationService::class);
    $institution_membership ??= $this->createMock(InstitutionMembershipService::class);
    $runtime_resolver ??= $this->createMock(CampaignCharacterRuntimeResolverService::class);
    $ability_score_tracker = $this->createMock(AbilityScoreTracker::class);
    $ability_score_tracker->method('calculateAbilityScores')->willReturn([
      'scores' => [
        'strength' => 10,
        'dexterity' => 10,
        'constitution' => 10,
        'intelligence' => 10,
        'wisdom' => 10,
        'charisma' => 10,
      ],
      'modifiers' => [
        'strength' => 0,
        'dexterity' => 0,
        'constitution' => 0,
        'intelligence' => 0,
        'wisdom' => 0,
        'charisma' => 0,
      ],
      'sources' => [],
    ]);
    $time ??= $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1700000000);
    $uuid ??= $this->createMock(UuidInterface::class);
    $current_user = $this->createMock(AccountProxyInterface::class);

    $wizard_hardening = new CharacterWizardHardeningService(
      $database,
      $runtime_resolver,
      $time,
      $uuid,
      $current_user,
    );

    $request_stack = new RequestStack();
    $request_stack->push(Request::create('/charactersetup', 'GET', ['campaign_id' => $campaign_id]));
    $container = new ContainerBuilder();
    $container->set('request_stack', $request_stack);
    $feat_library ??= $this->createMock(FeatLibraryService::class);
    $schema_loader = $this->createMock(SchemaLoader::class);
    $image_generation = $this->createMock(ImageGenerationIntegrationService::class);
    $validation_spell_catalog = $this->createMock(SpellCatalogService::class);
    $validation_spell_catalog->method('getSpellsByTradition')
      ->willReturnCallback(fn(...$args) => $character_manager->getSpellsByTradition(...$args));
    $validation_deity_catalog = $this->createMock(DeityService::class);
    $validation_deity_catalog->method('getDomainsForInput')
      ->willReturnCallback(fn(string $input) => $character_manager->getDeityDomainsForInput($input));
    $rules = new CharacterCreationValidationService(
      $validation_spell_catalog, $validation_deity_catalog,
      $schema_loader, $database, $ability_score_tracker,
      $image_generation, $feat_library, $campaign_subject_registry,
      $institution_normalization, $faction_generation,
    );
    $rules->setStringTranslation($this->getStringTranslationStub());
    $container->set('dungeoncrawler_content.character_creation_validation', $rules);
    \Drupal::setContainer($container);

    $character_repository = $this->createMock(CharacterRepository::class);
    $character_repository->method('loadCharacter')
      ->willReturnCallback(fn(int $id) => $character_manager->loadCharacter($id));
    $character_repository->method('extractHotColumnsFromData')
      ->willReturnCallback(fn(array $data) => $character_manager->extractHotColumnsFromData($data));
    $character_canonicalizer = $this->createMock(CharacterCanonicalizer::class);
    $character_canonicalizer->method('canonicalizeCharacterData')
      ->willReturnCallback(fn(array $data) => $character_manager->canonicalizeCharacterData($data));
    $actor_commands = $this->createMock(ActorCommandProcessor::class);
    $actor_commands->method('commitPrepared')
      ->willReturnCallback(fn(string $uuid, int $revision, string $type, array $fields) =>
        ['committed' => $character_manager->commitPreparedActorWrite($uuid, $revision, $type, $fields), 'actor_row_id' => 0]
      );
    $actor_commands->method('createPrepared')
      ->willReturnCallback(fn(string $type, array $fields) =>
        $character_manager->createPreparedActor($type, $fields)
      );

    $form = new CharacterCreationStepForm(
      $character_repository,
      $character_canonicalizer,
      $this->createMock(SpellCatalogService::class),
      $actor_commands,
      $schema_loader,
      $database,
      $uuid,
      $current_user,
      $this->createMock(DateFormatterInterface::class),
      $time,
      $this->createMock(CharacterPortraitGenerationService::class),
      $ability_score_tracker,
      $image_generation,
      $this->createMock(CharacterCreationGmService::class),
      $feat_library,
      $this->createMock(CsrfTokenGenerator::class),
      $campaign_subject_registry,
      $institution_membership,
      $institution_normalization,
      $faction_generation,
      $runtime_resolver,
      $wizard_hardening,
    );

    $form->setStringTranslation($this->getStringTranslationStub());

    return $form;
  }

  private function buildGeneralFeatLibraryMock(): FeatLibraryService {
    $feat_library = $this->createMock(FeatLibraryService::class);
    $feat_library->method('getGeneralFeats')->willReturn([
      ['id' => 'toughness', 'name' => 'Toughness'],
    ]);
    return $feat_library;
  }

  private function buildSubjectRegistryDatabaseMock(bool $table_exists, array $rows = []): Connection {
    $database = $this->createMock(Connection::class);
    $schema = $this->createMock(Schema::class);
    $schema->method('tableExists')->willReturnCallback(static function (string $table) use ($table_exists): bool {
      return $table === 'dc_campaign_subject_registry' ? $table_exists : FALSE;
    });
    $database->method('schema')->willReturn($schema);

    $database->method('select')
      ->willReturnCallback(static function (string $table, string $alias) use ($table_exists, $rows): object {
        if ($table === 'dungeoncrawler_content_registry') {
          $items = [
            ['id' => 'staff', 'name' => 'Staff', 'type' => 'weapon', 'tags' => ['weapon'], 'price' => ['gp' => 0.2]],
            ['id' => 'longsword', 'name' => 'Longsword', 'type' => 'weapon', 'tags' => ['weapon'], 'price' => ['gp' => 1]],
            ['id' => 'leather', 'name' => 'Leather Armor', 'type' => 'armor', 'tags' => ['armor'], 'price' => ['gp' => 2]],
            ['id' => 'chain_mail', 'name' => 'Chain Mail', 'type' => 'armor', 'tags' => ['armor'], 'price' => ['gp' => 6]],
            ['id' => 'wooden_shield', 'name' => 'Wooden Shield', 'type' => 'shield', 'tags' => ['shield'], 'price' => ['gp' => 1]],
          ];
          $rows = array_map(static fn(array $item): object => (object) [
            'content_id' => $item['id'],
            'name' => $item['name'],
            'tags' => json_encode($item['tags'], JSON_THROW_ON_ERROR),
            'schema_data' => json_encode([
              'item_type' => $item['type'],
              'price' => $item['price'],
            ], JSON_THROW_ON_ERROR),
          ], $items);
        }
        elseif (!$table_exists) {
          $rows = [];
        }

        return new class($rows) {
            private array $conditions = [];

            public function __construct(private array $rows) {}

            public function fields(string $table_alias, array $fields = []): static {
              return $this;
            }

            public function condition(string $field, mixed $value, ?string $operator = NULL): static {
              $this->conditions[] = [$field, $value, $operator];
              return $this;
            }

            public function orderBy(string $field, string $direction = 'ASC'): static {
              return $this;
            }

            public function execute(): object {
              $rows = $this->rows;
              if ($rows !== [] && is_object($rows[0])) {
                return new class($rows) implements \IteratorAggregate {
                  public function __construct(private array $rows) {}

                  public function fetchAll(int $mode): array {
                    return $this->rows;
                  }

                  public function getIterator(): \Traversable {
                    return new \ArrayIterator($this->rows);
                  }
                };
              }
              foreach ($this->conditions as [$field, $value, $operator]) {
                $rows = array_values(array_filter($rows, static function (array $row) use ($field, $value, $operator): bool {
                  $candidate = $row[$field] ?? NULL;
                  if ($operator === 'IN' && is_array($value)) {
                    return in_array($candidate, $value, TRUE);
                  }
                  return $candidate === $value;
                }));
              }

              usort($rows, static function (array $left, array $right): int {
                $left_key = ($left['subject_domain'] ?? '') . ':' . ($left['display_name'] ?? '');
                $right_key = ($right['subject_domain'] ?? '') . ':' . ($right['display_name'] ?? '');
                return strcmp($left_key, $right_key);
              });

              return new class($rows) implements \IteratorAggregate {
                public function __construct(private array $rows) {}

                public function fetchAll(int $mode): array {
                  return $this->rows;
                }

                public function getIterator(): \Traversable {
                  return new \ArrayIterator($this->rows);
                }
              };
            }
          };
      });

    return $database;
  }

}
